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
        Controller\HeroController::class,
        Command\SetupCommand::class,
        Command\LaunchCommand::class,
        Command\TrafficCommand::class,
        Workflow\WholesaleStockSyncWorkflow::class,
        Workflow\GreenLotsImportWorkflow::class,
        Workflow\NewsletterExportWorkflow::class,
        Workflow\WarehouseStockImportWorkflow::class,
        Workflow\GreenOffersImportWorkflow::class,
        Api\Shop\ListProducts::class,
        Api\Shop\GetProduct::class,
        Api\Shop\CreateOrder::class,
        Api\Shop\GetOrder::class,
        Api\Shop\SalesReport::class,
        Api\Wholesale\RequestStockSync::class,
        Api\Wholesale\ListStock::class,
        Outbound\FakeCrm::class,
        Outbound\FakeMailcrest::class,
        Outbound\FakeWholesalePortal::class,
        Outbound\CrmSyncCommand::class,
        Outbound\ShipmentsCommand::class,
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
            // Signalbox's quota counters: in Redis, shared by the web server and every worker.
            'cache' => ['pools' => ['cache.quotas' => ['adapter' => 'cache.adapter.redis', 'provider' => 'redis://redis:6379']]],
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
                'parcelway' => [
                    'name' => 'Parcelway',
                    'owner' => 'admin@demo.test',
                    'contacts' => [
                        ['name' => 'Integration desk', 'email' => 'integration@parcelway.example', 'role' => 'technical'],
                        ['name' => 'Night hub', 'phone' => '+33 4 72 00 00 00', 'role' => 'on-call'],
                    ],
                    'links' => ['status' => 'https://status.parcelway.example', 'SFTP guide' => 'https://docs.parcelway.example/sftp'],
                    'notes' => 'The carrier. Shipment files go to /outbox every 5 minutes; an ack file per shipment file comes back in /inbox.',
                ],
                'northdock' => [
                    'name' => 'Northdock Logistics',
                    'contacts' => [['name' => 'Lyon warehouse', 'email' => 'lyon@northdock.example', 'role' => 'business']],
                    'notes' => 'The warehouse that stores and packs the bags. Drops a stock count in its bucket every 2 hours at least.',
                ],
                'verdant' => [
                    'name' => 'Verdant Imports',
                    'contacts' => [['name' => 'Green coffee desk', 'email' => 'offers@verdant.example', 'role' => 'business']],
                    'notes' => 'The green coffee importer. Mails its offers to green@ember.test and exports its lots on request.',
                ],
                'paynest' => ['name' => 'Paynest', 'links' => ['dashboard' => 'https://dashboard.paynest.example'], 'notes' => 'The payment provider of the shop.'],
                'loopline' => ['name' => 'Loopline CRM', 'links' => ['API docs' => 'https://developer.loopline.example'], 'notes' => 'The CRM: customers and their loyalty tier.'],
                'mailcrest' => ['name' => 'Mailcrest', 'links' => ['dashboard' => 'https://app.mailcrest.example'], 'notes' => 'The mailing platform: the newsletter subscribers go there.'],
                'cafes' => ['name' => 'Partner cafés', 'notes' => 'The cafés that buy wholesale, through their ordering portal.'],
            ],
            // The roastery's own systems, drawn as stations on the yard plan: they call the API like partners do.
            'systems' => [
                'web_shop' => ['name' => 'Online shop', 'kind' => 'service'],
                'mobile_app' => ['name' => 'Phone app', 'kind' => 'service'],
                'roastery_erp' => ['name' => 'Roastery ERP', 'kind' => 'service'],
            ],
            // What is edited from the screens is kept here, on top of the configuration.
            'partner_storage' => ['enabled' => true],
        ]);

        // Headway runs the products' maintenance tasks and Ember Roastery's timetable: no crontab. The
        // timetable is declared here, like a host would: each job is named after what it runs.
        $container->extension('headway', [
            'connection' => 'default',
            'schedule' => [
                'wholesale_stock_sync' => ['target' => 'fluxx.workflow.wholesale_stock_sync', 'schedule' => '2 minutes'],
                'newsletter_export' => ['target' => 'fluxx.workflow.newsletter_export', 'schedule' => '4 minutes'],
                'green_lots_import' => ['target' => 'fluxx.workflow.green_lots_import', 'schedule' => '7 minutes'],
                // Fluxx reads the green coffee offers Tollbooth received by mail (source "pull: true") in batches.
                'green_offers_import' => ['target' => 'fluxx.workflow.green_offers_import', 'schedule' => '10 minutes'],
                // Signalbox: the new customers go to Loopline, the CRM.
                'crm_sync' => ['target' => 'app.command.demo:crm-sync', 'schedule' => '2 minutes'],
                // Signalbox: the last orders go to Parcelway as a shipment file.
                'shipments' => ['target' => 'app.command.demo:shipments', 'schedule' => '5 minutes'],
            ],
        ]);

        // Flagman turns the products' signals into alerts; the demo sends no mail (MAILER_DSN is null).
        $container->extension('flagman', ['sender' => 'alerts@ember.test']);

        // Signalbox watches the shop's calls to Loopline, a fake CRM the demo serves itself under /fake/crm:
        // one-minute OAuth2 tokens, tokens revoked early, refused contacts, HTML error pages, slow answers.
        $container->extension('signalbox', [
            // The demo's cache.app lives on a volume every container mounts: shared.
            'token_cache_shared' => true,
            'rate_limit' => ['cache_pool' => 'cache.quotas'],
            // Shipment files dropped at Parcelway (demo:shipments, every 5 minutes through Headway).
            'files' => [
                'parcelway' => ['storage' => 'demo.carrier_storage', 'keep' => true, 'expires_at' => '2027-01-15', 'answer_within' => '15 minutes'],
            ],
            'partners' => [
                'loopline' => [
                    'base_uri' => 'http://web:8000/fake/crm/',
                    'timeout' => 2,
                    // The endpoints it calls: each call and its problems are grouped under one of them.
                    'paths' => ['POST /contacts', 'GET /contacts/{id}', 'POST /oauth/token'],
                    // Its quota: a call over it is held, and the Fluxx step that makes it waits.
                    'limits' => ['60/minute'],
                    'auth' => [
                        'type' => 'client_credentials',
                        'token_url' => 'http://web:8000/fake/crm/oauth/token',
                        'client_id' => Outbound\FakeCrm::CLIENT_ID,
                        'client_secret' => Outbound\FakeCrm::CLIENT_SECRET,
                        'renew_before' => 10,
                    ],
                    'log' => ['bodies' => 'failures'],
                ],
                // Mailcrest, the mailing platform (a fake the demo serves under /fake/mailcrest), called by the
                // newsletter_export workflow: page 3 is refused one run in eight.
                'mailcrest' => [
                    'base_uri' => 'http://web:8000/fake/mailcrest/',
                    'timeout' => 5,
                    'auth' => ['type' => 'api_key', 'name' => 'X-Mailcrest-Key', 'value' => Outbound\FakeMailcrest::API_KEY],
                    'log' => ['bodies' => 'failures'],
                ],
                // The cafés' wholesale portal (a fake the demo serves under /fake/wholesale-portal), called by
                // the wholesale_stock_sync workflow: its calls name the Fluxx step that made them.
                'wholesale_portal' => [
                    'base_uri' => 'http://web:8000/fake/wholesale-portal/',
                    'partner_key' => 'cafes',
                    'timeout' => 5,
                    'paths' => ['PUT /stock/{sku}'],
                    // 36 PUTs a run, a run every 2 minutes: about one run in three goes over and waits, as
                    // "waiting" in Fluxx, until the window frees calls, then publishes again.
                    'limits' => ['100/5 minutes'],
                    'auth' => ['type' => 'api_key', 'name' => 'X-Portal-Key', 'value' => Outbound\FakeWholesalePortal::API_KEY],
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
                // What the shop and the app call: the coffees, the orders, the sales.
                'shop' => [
                    'namespace' => 'Switchyard\\Demo\\Api\\Shop',
                    'prefix' => '/shop',
                    'output' => ['case' => 'snake_case'],
                ],
                // What the cafés' portal and the wholesale sync call: the stock open to wholesale orders.
                'wholesale' => [
                    'namespace' => 'Switchyard\\Demo\\Api\\Wholesale',
                    'prefix' => '/wholesale',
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
            'docs' => ['title' => 'Ember Roastery API', 'version' => '1.0.0'],
            'health' => ['token' => 'demo'],
            // What the partners send outside the API, played by demo:partners (the "partners" service).
            'inbound' => [
                'enabled' => true,
                'local_directory' => '/cache/inbound',
                'sources' => [
                    // Paynest's payment webhooks are declared with #[Webhook] on Inbound\PaymentEventsHandler.
                    // Parcelway answers each shipment file Signalbox drops in /outbox with an ack file in /inbox.
                    'carrier_acks' => [
                        'channel' => 'files',
                        'partner' => 'parcelway',
                        'storage' => 'demo.carrier_storage',
                        'path' => '/inbox',
                        'pattern' => 'ack-*.csv',
                        'stable_for' => '10 seconds',
                        'after' => ['move_to' => '/inbox/done'],
                        'poll_every' => '1 minute',
                        // An ack for each shipment file, and shipments leave every 5 minutes.
                        'expect' => ['every' => '15 minutes'],
                        'credentials_expire_at' => '2027-01-15',
                        'handler' => Inbound\CarrierAckHandler::class,
                        // ack-shipments-….csv answers shipments-….csv: one outcome per order, which Signalbox attaches to the drop.
                        'outcomes' => ['reference' => '/^ack-(?<reference>.+)$/', 'reader' => Inbound\CarrierAckReader::class],
                    ],
                    // Northdock drops its stock counts in its bucket; we delete what we read.
                    'warehouse_stock' => [
                        'channel' => 'files',
                        'partner' => 'northdock',
                        'storage' => 'demo.warehouse_bucket',
                        'path' => '/stock',
                        'pattern' => 'stock-*.json',
                        'stable_for' => '5 seconds',
                        'after' => 'delete',
                        'poll_every' => '2 minutes',
                        'retention' => ['content' => '7 days'],
                        // A Fluxx workflow, not a handler: its run has the reception as its cause.
                        'workflow' => 'warehouse_stock_import',
                        // The warehouse counts at least every 2 hours, at :00 (cron schedule).
                        'expect' => ['schedule' => '0 */2 * * *', 'grace' => '15 minutes'],
                    ],
                    // Verdant Imports' green coffee offers, CSV attachments to green@ember.test.
                    'green_offers' => [
                        'channel' => 'mailbox',
                        'partner' => 'verdant',
                        'mailbox' => '%env(GREEN_IMAP_DSN)%',
                        'from' => ['*@verdant.example'],
                        'subject' => '/^green coffee offer/i',
                        'attachments' => '*.csv',
                        'after' => ['move_to' => 'Processed'],
                        'poll_every' => '2 minutes',
                        'expect' => ['every' => '30 minutes'],
                        // Read in batches by the green_offers_import workflow, which Headway runs every 10 minutes.
                        'pull' => true,
                    ],
                ],
            ],
        ]);

        $services = $container->services()->defaults()->autowire()->autoconfigure();
        $services->instanceof(WorkflowInterface::class)->tag('fluxx.workflow');

        foreach (self::SERVICES as $class) {
            $services->set($class)->public();
        }

        // Parcelway's SFTP server: Signalbox drops shipments in /outbox, Tollbooth reads acks in /inbox.
        $services->set('demo.carrier_storage', Filesystem::class)
            ->args([inline_service(SftpAdapter::class)->args([
                inline_service(SftpConnectionProvider::class)->factory([SftpConnectionProvider::class, 'fromArray'])->args([[
                    'host' => 'sftp',
                    'username' => 'ember',
                    'password' => '%env(CARRIER_SFTP_PASSWORD)%',
                    'timeout' => 5,
                ]]),
                '/',
            ])]);

        // Northdock's bucket (S3 API).
        $services->set('demo.s3', S3Client::class)
            ->args([['endpoint' => 'http://s3:8333', 'pathStyleEndpoint' => true, 'region' => 'us-east-1', 'accessKeyId' => 'demo', 'accessKeySecret' => 'demo']]);
        $services->set('demo.warehouse_bucket', Filesystem::class)
            ->args([inline_service(AsyncAwsS3Adapter::class)->args([service('demo.s3'), Inbound\PartnersCommand::BUCKET])]);

        foreach ([Inbound\PaymentEventsHandler::class, Inbound\CarrierAckHandler::class, Inbound\CarrierAckReader::class] as $handler) {
            $services->set($handler);
        }
        $services->set(Inbound\PartnersCommand::class)
            ->args([
                service('http_client'),
                service('demo.carrier_storage'),
                service('demo.warehouse_bucket'),
                service('demo.s3'),
                'http://web:8000/hooks/paynest',
                '%env(PAYMENTS_WEBHOOK_SECRET)%',
                'smtp://mail:3025',
                service(Store::class),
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
        $routes->add('demo_hero', '/hero/{lang}')->controller(Controller\HeroController::class)
            ->defaults(['lang' => null])->requirements(['lang' => implode('|', Controller\HeroController::LANGUAGES)]);
        $routes->add('fake_crm_token', '/fake/crm/oauth/token')->controller([Outbound\FakeCrm::class, 'token'])->methods(['POST']);
        $routes->add('fake_crm_contact', '/fake/crm/contacts/{id}')->controller([Outbound\FakeCrm::class, 'contact'])->methods(['GET']);
        $routes->add('fake_crm_contacts', '/fake/crm/contacts')->controller([Outbound\FakeCrm::class, 'createContact'])->methods(['POST']);
        $routes->add('fake_mailcrest_subscribers', '/fake/mailcrest/lists/newsletter/subscribers')->controller([Outbound\FakeMailcrest::class, 'subscribers'])->methods(['POST']);
        $routes->add('fake_wholesale_portal_stock', '/fake/wholesale-portal/stock/{sku}')->controller([Outbound\FakeWholesalePortal::class, 'stock'])->methods(['PUT']);
    }
}
