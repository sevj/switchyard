<?php

declare(strict_types=1);

namespace Switchyard\Demo;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Fluxx\FluxxBundle;
use Fluxx\Workflow\Message\BuildRunReportMessage;
use Fluxx\Workflow\Message\RunWorkflowStepMessage;
use Fluxx\Workflow\WorkflowInterface;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Switchyard\Kit\SwitchyardKitBundle;
use Switchyard\Ui\SwitchyardUiBundle;
use Flagman\FlagmanBundle;
use Headway\HeadwayBundle;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Signalbox\SignalboxBundle;

use AsyncAws\S3\S3Client;
use League\Flysystem\AsyncAwsS3\AsyncAwsS3Adapter;
use League\Flysystem\PhpseclibV3\SftpAdapter;
use League\Flysystem\PhpseclibV3\SftpConnectionProvider;
use Tollbooth\Inbound\Messenger\HandleReception;
use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use Tollbooth\TollboothBundle;

/**
 * One host application with both products, configured as the products' READMEs ask a host to do it.
 * One login, the suite's own users (switchyard-kit), covers every back office.
 */
final class DemoKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * Services are listed one by one: on a Windows bind mount, Symfony's glob discovery can skip classes.
     */
    private const array SERVICES = [
        Store::class,
        Controller\HomeController::class,
        Command\SetupCommand::class,
        Command\LaunchCommand::class,
        Command\TrafficCommand::class,
        Workflow\CatalogSyncWorkflow::class,
        Workflow\SnowballWorkflow::class,
        Workflow\FailingPagesWorkflow::class,
        Workflow\StockFeedWorkflow::class,
        Api\Catalog\ListProducts::class,
        Api\Catalog\GetProduct::class,
        Api\Catalog\CreateOrder::class,
        Api\Catalog\GetOrder::class,
        Api\Catalog\SalesReport::class,
        Api\Catalog\RequestStockSync::class,
        Api\Partner\ListStock::class,
        Api\Partner\UpdateStock::class,
        Outbound\FakeCrm::class,
        Outbound\CrmCallsCommand::class,
        Outbound\CarrierDropCommand::class,
    ];

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new SecurityBundle();
        yield new TwigBundle();
        yield new DoctrineBundle();
        yield new FluxxBundle();
        yield new SwitchyardUiBundle();
        yield new SwitchyardKitBundle();
        yield new TollboothBundle();
        yield new HeadwayBundle();
        yield new FlagmanBundle();
        yield new SignalboxBundle();
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__);
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/switchyard-demo/cache/'.$this->environment;
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir().'/switchyard-demo/log';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'switchyard-demo',
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
            'session' => ['handler_id' => null, 'cookie_secure' => 'auto', 'cookie_samesite' => 'lax'],
            'csrf_protection' => true,
            'serializer' => ['enabled' => true],
            'validation' => ['enabled' => true],
            'property_info' => ['enabled' => true],
            'router' => ['utf8' => true, 'default_uri' => 'http://localhost:8090'],
            'lock' => 'redis://redis:6379',
            'mailer' => ['dsn' => '%env(MAILER_DSN)%'],
            'http_client' => [
            ],
            'messenger' => [
                'transports' => [
                    'fluxx' => [
                        'dsn' => '%env(MESSENGER_TRANSPORT_FLUXX_DSN)%',
                        'retry_strategy' => ['max_retries' => 3, 'multiplier' => 2],
                    ],
                    // Headway's job runs, read by the headway-jobs worker.
                    'headway_jobs' => '%env(MESSENGER_TRANSPORT_HEADWAY_DSN)%',
                    // What Tollbooth received, handled after the partner got its answer (inbound-worker).
                    'tollbooth_inbound' => [
                        'dsn' => '%env(MESSENGER_TRANSPORT_INBOUND_DSN)%',
                        'retry_strategy' => ['max_retries' => 2, 'delay' => 5000],
                    ],
                ],
                'routing' => [
                    RunWorkflowStepMessage::class => 'fluxx',
                    BuildRunReportMessage::class => 'fluxx',
                    HandleReception::class => 'tollbooth_inbound',
                ],
            ],
        ]);

        $container->extension('doctrine', [
            'dbal' => ['url' => '%env(DATABASE_URL)%'],
            'orm' => ['naming_strategy' => 'doctrine.orm.naming_strategy.underscore_number_aware'],
        ]);

        $container->extension('security', [
            'firewalls' => [
                'probes' => ['pattern' => '^/_tollbooth/(health/(live|ready)|docs|openapi)', 'security' => false],
                'api' => ['pattern' => '^/api', 'security' => false],
                'backoffice' => [
                    'pattern' => '^/(fluxx|switchyard|_tollbooth)',
                    'provider' => 'switchyard_users',
                    'form_login' => [
                        'login_path' => 'switchyard_login',
                        'check_path' => 'switchyard_login',
                        'default_target_path' => 'switchyard_home',
                        'enable_csrf' => true,
                    ],
                    'logout' => ['path' => 'switchyard_logout', 'target' => '/'],
                ],
            ],
            'access_control' => [
                ['path' => '^/switchyard/login', 'roles' => 'PUBLIC_ACCESS'],
                // For monitoring tools: the token protects it, not the login.
                ['path' => '^/switchyard/health\.json', 'roles' => 'PUBLIC_ACCESS'],
                ['path' => '^/switchyard/fluxx/login', 'roles' => 'PUBLIC_ACCESS'],
                // The login page is anonymous: the products' asset routes (and switchyard-ui's) must be public.
                ['path' => '^/switchyard/(fluxx|tollbooth|headway|flagman|signalbox)/assets', 'roles' => 'PUBLIC_ACCESS'],
                // Flagman's acknowledge link in an alert mail is signed and asks for a click.
                ['path' => '^/switchyard/flagman/acknowledge/', 'roles' => 'PUBLIC_ACCESS'],
                ['path' => '^/switchyard/users', 'roles' => 'ROLE_SWITCHYARD_ADMIN'],
                ['path' => '^/switchyard/fluxx', 'roles' => 'ROLE_FLUXX_VIEWER'],
                ['path' => '^/(switchyard/tollbooth|_tollbooth)', 'roles' => 'ROLE_TOLLBOOTH_VIEWER'],
                ['path' => '^/switchyard/headway', 'roles' => 'ROLE_HEADWAY_VIEWER'],
                ['path' => '^/switchyard/flagman', 'roles' => 'ROLE_FLAGMAN_VIEWER'],
                ['path' => '^/switchyard/signalbox', 'roles' => 'ROLE_SIGNALBOX_VIEWER'],
                ['path' => '^/switchyard', 'roles' => 'ROLE_USER'],
                // Fluxx's old URLs, kept for their redirects to /switchyard/fluxx.
                ['path' => '^/fluxx/login', 'roles' => 'PUBLIC_ACCESS'],
                ['path' => '^/fluxx', 'roles' => 'ROLE_FLUXX_USER'],
            ],
        ]);

        $container->extension('switchyard', [
            'security' => ['enabled' => true],
            'health' => ['token' => '%env(SWITCHYARD_HEALTH_TOKEN)%'],
            // Who the partners are; each product adds what it knows about them on /switchyard/partners.
            'partners' => [
                'carrier' => [
                    'name' => 'Carrier Express',
                    'owner' => 'admin@demo.test',
                    'contacts' => [
                        ['name' => 'IT desk', 'email' => 'it@carrier.example', 'role' => 'technical'],
                        ['name' => 'Night shift', 'phone' => '+33 1 23 45 67 89', 'role' => 'on-call'],
                    ],
                    'links' => ['status' => 'https://status.carrier.example', 'SFTP guide' => 'https://docs.carrier.example/sftp'],
                    'notes' => 'Order files go to /outbox every 5 minutes; an ack file per order file comes back in /inbox.',
                ],
                'supplier' => [
                    'name' => 'Supplier & Co',
                    'contacts' => [['name' => 'Sales', 'email' => 'sales@supplier.example', 'role' => 'business']],
                ],
                'paybox' => ['name' => 'Paybox payments', 'links' => ['dashboard' => 'https://dashboard.paybox.example']],
            ],
            // What is edited from the screens is kept here, on top of the configuration.
            'partner_storage' => ['enabled' => true],
        ]);

        // Headway runs the products' maintenance tasks and the jobs on Fluxx's workflows: no crontab.
        $container->extension('headway', ['connection' => 'default']);

        // Flagman turns the products' signals into alerts; the demo sends no mail (MAILER_DSN is null).
        $container->extension('flagman', ['sender' => 'alerts@demo.test']);

        // Signalbox watches the demo's calls to a fake CRM it serves itself under /fake/crm: one-minute
        // OAuth2 tokens, tokens revoked early, refused contacts, HTML error pages, slow answers.
        $container->extension('signalbox', [
            // The demo's cache.app lives on a volume every container mounts: shared.
            'token_cache_shared' => true,
            // Order files dropped at the fake carrier (demo:carrier-drop, every 5 minutes through Headway).
            'files' => [
                'carrier' => ['storage' => 'demo.carrier_storage', 'keep' => true, 'expires_at' => '2027-01-15'],
            ],
            'partners' => [
                'crm' => [
                    'base_uri' => 'http://web:8000/fake/crm/',
                    'timeout' => 2,
                    'auth' => [
                        'type' => 'client_credentials',
                        'token_url' => 'http://web:8000/fake/crm/oauth/token',
                        'client_id' => Outbound\FakeCrm::CLIENT_ID,
                        'client_secret' => Outbound\FakeCrm::CLIENT_SECRET,
                        'renew_before' => 10,
                    ],
                    'log' => ['bodies' => 'failures'],
                ],
                // The demo's own partner API (served by Tollbooth), called by the catalog_sync workflow:
                // its calls name the Fluxx step that made them.
                'partner_api' => [
                    'base_uri' => 'http://web:8000/api/partner/',
                    'timeout' => 5,
                    'auth' => ['type' => 'api_key', 'name' => 'X-Api-Key', 'value' => DemoKeys::key('fluxx-sync')],
                ],
            ],
        ]);

        $container->extension('fluxx', [
            'runtime' => ['transport_name' => 'fluxx'],
        ]);

        $container->extension('tollbooth', [
            'path_prefix' => '/api',
            // The suite's roles decide: viewers read, operators manage API keys, suite admins edit plans.
            'dashboard' => ['access' => 'roles'],
            'auth' => [
                'default' => ['api_key'],
                'api_keys' => DemoKeys::config(),
                // Keys created from the dashboard live in the database, next to the ones above.
                'doctrine_keys' => ['enabled' => true],
            ],
            'groups' => [
                'catalog' => [
                    'namespace' => 'Switchyard\\Demo\\Api\\Catalog',
                    'prefix' => '/catalog',
                    'output' => ['case' => 'snake_case'],
                ],
                'partner' => [
                    'namespace' => 'Switchyard\\Demo\\Api\\Partner',
                    'prefix' => '/partner',
                    'output' => ['case' => 'snake_case'],
                    'rate_limits' => ['3000/hour'],
                ],
            ],
            'rate_limit' => [
                // Plans edited from the dashboard live in the database; the ones below stay read-only.
                'doctrine_plans' => ['enabled' => true],
                'plans' => [
                    'free' => ['burst' => '5/10 seconds', 'minute' => '20/minute'],
                    'pro' => ['burst' => '50/10 seconds', 'minute' => '300/minute'],
                    'partner' => ['burst' => '200/10 seconds', 'minute' => '1000/minute'],
                ],
                'default_plan' => 'free',
                'anonymous_plan' => 'free',
            ],
            'monitoring' => ['enabled' => true, 'connection' => 'default'],
            'docs' => ['title' => 'Switchyard demo API', 'version' => '1.0.0'],
            'health' => ['token' => 'demo'],
            // What partners send outside the API, played by demo:partners (the "partners" service).
            'inbound' => [
                'enabled' => true,
                'local_directory' => '/cache/inbound',
                'sources' => [
                    // A payment provider's webhooks, signed like Stripe's.
                    'payments' => [
                        'channel' => 'webhook',
                        'partner' => 'paybox',
                        'path' => '/hooks/payments',
                        'verify' => ['type' => 'hmac', 'header' => 'Pay-Signature', 'secret' => '%env(PAYMENTS_WEBHOOK_SECRET)%', 'scheme' => 'timestamped'],
                        'event_id' => 'id',
                        'expect' => ['every' => '10 minutes'],
                        'handler' => Inbound\PaymentEventsHandler::class,
                    ],
                    // The carrier answers each order file Signalbox drops in /outbox with an ack file in /inbox.
                    'carrier_acks' => [
                        'channel' => 'files',
                        'partner' => 'carrier',
                        'storage' => 'demo.carrier_storage',
                        'path' => '/inbox',
                        'pattern' => 'ack-*.csv',
                        'stable_for' => '10 seconds',
                        'after' => ['move_to' => '/inbox/done'],
                        'poll_every' => '1 minute',
                        // An ack for each order file, and orders leave every 5 minutes.
                        'expect' => ['every' => '15 minutes'],
                        'credentials_expire_at' => '2027-01-15',
                        'handler' => Inbound\CarrierAckHandler::class,
                        // ack-orders-….csv answers orders-….csv: one outcome per order, which Signalbox attaches to the drop.
                        'outcomes' => ['reference' => '/^ack-(?<reference>.+)$/', 'reader' => Inbound\CarrierAckReader::class],
                    ],
                    // The supplier exports its stock to its bucket; we delete what we read.
                    'stock_feed' => [
                        'channel' => 'files',
                        'partner' => 'supplier',
                        'storage' => 'demo.supplier_bucket',
                        'path' => '/feed',
                        'pattern' => 'stock-*.json',
                        'stable_for' => '5 seconds',
                        'after' => 'delete',
                        'poll_every' => '2 minutes',
                        'retention' => ['content' => '7 days'],
                        // A Fluxx workflow, not a handler: its run has the reception as its cause.
                        'workflow' => 'stock_feed_import',
                        // The supplier exports at least every 2 hours, at :00 (cron schedule).
                        'expect' => ['schedule' => '0 */2 * * *', 'grace' => '15 minutes'],
                    ],
                    // The supplier's price lists, CSV attachments to prices@us.test.
                    'price_lists' => [
                        'channel' => 'mailbox',
                        'partner' => 'supplier',
                        'mailbox' => '%env(SUPPLIER_IMAP_DSN)%',
                        'from' => ['*@supplier.example'],
                        'subject' => '/^price list/i',
                        'attachments' => '*.csv',
                        'after' => ['move_to' => 'Processed'],
                        'poll_every' => '2 minutes',
                        'expect' => ['every' => '30 minutes'],
                        'handler' => Inbound\PriceListHandler::class,
                    ],
                ],
            ],
        ]);

        $services = $container->services()->defaults()->autowire()->autoconfigure();
        $services->instanceof(WorkflowInterface::class)->tag('fluxx.workflow');

        foreach (self::SERVICES as $class) {
            $services->set($class)->public();
        }

        // The fake carrier's SFTP server: Signalbox drops orders in /outbox, Tollbooth reads acks in /inbox.
        $services->set('demo.carrier_storage', Filesystem::class)
            ->args([inline_service(SftpAdapter::class)->args([
                inline_service(SftpConnectionProvider::class)->factory([SftpConnectionProvider::class, 'fromArray'])->args([[
                    'host' => 'sftp',
                    'username' => 'carrier',
                    'password' => '%env(CARRIER_SFTP_PASSWORD)%',
                    'timeout' => 5,
                ]]),
                '/',
            ])]);

        // The supplier's bucket (S3 API).
        $services->set('demo.s3', S3Client::class)
            ->args([['endpoint' => 'http://s3:8333', 'pathStyleEndpoint' => true, 'region' => 'us-east-1', 'accessKeyId' => 'demo', 'accessKeySecret' => 'demo']]);
        $services->set('demo.supplier_bucket', Filesystem::class)
            ->args([inline_service(AsyncAwsS3Adapter::class)->args([service('demo.s3'), Inbound\PartnersCommand::BUCKET])]);

        foreach ([Inbound\PaymentEventsHandler::class, Inbound\CarrierAckHandler::class, Inbound\CarrierAckReader::class, Inbound\PriceListHandler::class] as $handler) {
            $services->set($handler);
        }
        $services->set(Inbound\PartnersCommand::class)
            ->args([
                service('http_client'),
                service('demo.carrier_storage'),
                service('demo.supplier_bucket'),
                service('demo.s3'),
                'http://web:8000/hooks/payments',
                '%env(PAYMENTS_WEBHOOK_SECRET)%',
                'smtp://mail:3025',
            ]);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import($this->getProjectDir().'/vendor/sevj/fluxx/config/routes.yaml');
        $routes->import('.', 'tollbooth');
        $routes->import('.', 'switchyard');
        $routes->import('@HeadwayBundle/config/routes.php');
        $routes->import('@FlagmanBundle/config/routes.php');
        $routes->import('@SignalboxBundle/config/routes.php');
        $routes->add('demo_home', '/')->controller(Controller\HomeController::class);
        $routes->add('fake_crm_token', '/fake/crm/oauth/token')->controller([Outbound\FakeCrm::class, 'token'])->methods(['POST']);
        $routes->add('fake_crm_contact', '/fake/crm/contacts/{id}')->controller([Outbound\FakeCrm::class, 'contact'])->methods(['GET']);
        $routes->add('fake_crm_contacts', '/fake/crm/contacts')->controller([Outbound\FakeCrm::class, 'createContact'])->methods(['POST']);
    }
}
