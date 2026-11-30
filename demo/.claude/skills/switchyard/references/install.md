# Installing the Switchyard products

The complete setup, product by product. Read the *Common* part, then the part of each product you install. Every block was checked against the products' code; when a key is not shown here, `bin/console config:dump-reference <bundle>` (`fluxx`, `tollbooth`, `headway`, `flagman`, `signalbox`, `switchyard`) prints the full, current configuration tree with its defaults and comments. Read it rather than guessing a key.

## Contents

- Common: Composer, bundles, Doctrine, the kit
- Fluxx
- Tollbooth
- Headway
- Flagman
- Signalbox
- Upgrading

## Common

### Composer

Declare every `sevj/*` repository the application will get, dependencies included: Composer reads `repositories` only from the root `composer.json`.

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/sevj/switchyard-ui", "no-api": true },
        { "type": "vcs", "url": "https://github.com/sevj/switchyard-kit", "no-api": true },
        { "type": "vcs", "url": "https://github.com/sevj/switchyard-contracts", "no-api": true },
        { "type": "vcs", "url": "https://github.com/sevj/fluxx", "no-api": true },
        { "type": "vcs", "url": "https://github.com/sevj/tollbooth", "no-api": true },
        { "type": "vcs", "url": "https://github.com/sevj/headway", "no-api": true },
        { "type": "vcs", "url": "https://github.com/sevj/flagman", "no-api": true },
        { "type": "vcs", "url": "https://github.com/sevj/signalbox", "no-api": true }
    ]
}
```

Keep the products you install (the first three always). Then `composer require sevj/<product> ...`. With only Fluxx and Tollbooth, also `composer require sevj/switchyard-contracts` to get their links and Headway's scheduling (the other products require it themselves).

The products need, depending on which: `doctrine/doctrine-bundle` (and `doctrine/orm` for Fluxx), `symfony/twig-bundle`, `symfony/security-bundle`, `symfony/messenger`, `symfony/mailer` (Flagman), `symfony/redis-messenger` and the `redis` extension (Fluxx). Composer installs what each product requires; register the bundles that come with them.

### Bundles

With Symfony Flex, `composer require` adds each bundle to `config/bundles.php` by itself; check the result against this list (without Flex, write it), in this order:

```php
return [
    Symfony\Bundle\FrameworkBundle\FrameworkBundle::class => ['all' => true],
    Symfony\Bundle\TwigBundle\TwigBundle::class => ['all' => true],
    Symfony\Bundle\SecurityBundle\SecurityBundle::class => ['all' => true],
    Doctrine\Bundle\DoctrineBundle\DoctrineBundle::class => ['all' => true],
    Switchyard\Ui\SwitchyardUiBundle::class => ['all' => true],
    Switchyard\Kit\SwitchyardKitBundle::class => ['all' => true],
    Tollbooth\TollboothBundle::class => ['all' => true],
    Fluxx\FluxxBundle::class => ['all' => true],
    Signalbox\SignalboxBundle::class => ['all' => true],
    Headway\HeadwayBundle::class => ['all' => true],
    Flagman\FlagmanBundle::class => ['all' => true],
];
```

### Doctrine

One connection is enough for every product, with `DATABASE_URL` in `.env.local`. With Fluxx (`symfony/orm-pack`), the `doctrine.yaml` the Flex recipe writes works as it is. Without Fluxx and without `doctrine/orm` in the application, remove the recipe's `orm:` section: it makes `cache:clear` fail when the ORM is not installed. Each DBAL product takes a `connection` option (default `default`) and a `table_prefix`; Fluxx takes `entity_manager` and `table_prefix`, and adds its entity mapping by itself.

Tables: `bin/console switchyard:setup` (all products), or `<product>:setup` for one. For a project that keeps its schema in Doctrine migrations, put the output of `switchyard:setup --dump-sql` in a migration, and keep the Switchyard tables out of `doctrine:migrations:diff` with a schema filter so the next diff does not try to drop them (`switchyard:setup` ignores this filter for its own tables; with an older switchyard-kit, pass the filter to the diff instead: `doctrine:migrations:diff --filter-expression='~^(?!(switchyard|fluxx|tollbooth|headway|flagman|signalbox)_)~'`):

```yaml
doctrine:
    dbal:
        schema_filter: ~^(?!(switchyard|fluxx|tollbooth|headway|flagman|signalbox)_)~
```

### The kit

```yaml
# config/routes/switchyard.yaml
switchyard:
    resource: .
    type: switchyard
```

```yaml
# config/packages/switchyard.yaml
switchyard:
    security:
        enabled: true                                  # the suite's users; Fluxx turns it on by itself
    health:
        token: '%env(SWITCHYARD_HEALTH_TOKEN)%'        # /switchyard/health.json, for monitoring tools
    partners:                                          # optional: who the partners are, shared by every product
        carrier:
            name: 'Carrier Express'
            owner: 'ops@example.com'
            contacts:
                - { name: 'Integration desk', email: 'it@carrier.example', role: technical }
    partner_storage:
        enabled: true                                  # partners also editable from /switchyard/partners
```

The kit's pages: `/switchyard` (the general page: every product's health and what needs someone), `/switchyard/search`, `/switchyard/partners`, `/switchyard/yard` (the links between products and partners), `/switchyard/users` (suite admins). The firewall and `access_control` are in SKILL.md.

## Fluxx

Workflows between systems. Steps run as Messenger messages on a Redis transport.

```yaml
# config/packages/messenger.yaml
framework:
    messenger:
        transports:
            fluxx:
                dsn: '%env(MESSENGER_TRANSPORT_FLUXX_DSN)%'   # redis://redis:6379/fluxx/fluxx/<consumer>
                retry_strategy: { max_retries: 3, multiplier: 2 }
        routing:
            Fluxx\Workflow\Message\RunWorkflowStepMessage: fluxx
            Fluxx\Workflow\Message\BuildRunReportMessage: fluxx
```

- The transport must be named `fluxx` (or `fluxx.runtime.transport_name`) and its DSN must be in `MESSENGER_TRANSPORT_FLUXX_DSN`: Fluxx reads that variable to inspect the Redis streams. The DSN's path is `/<stream>/<group>/<consumer>`: give each worker its own consumer name.
- Route both messages: Fluxx dispatches them without naming a transport, so without the routing every step runs synchronously, inside the web request that started the run.
- The transport's `retry_strategy` only redelivers a message lost by a crashed worker; Fluxx's own retry policy decides whether a failed step is tried again.

```yaml
# config/routes/fluxx.yaml
fluxx:
    resource: '@FluxxBundle/config/routes.yaml'
```

Fluxx 2.7 and older: import `'../../vendor/sevj/fluxx/config/routes.yaml'` instead (`@FluxxBundle` pointed at `src/`), replace a `resource: routing.controllers` import in `config/routes.yaml` by `resource: ../src/Controller/` with `type: attribute` (it loaded Fluxx's controllers again at `/`), and tag the workflows with `_instanceof` (below). Check with `bin/console debug:router fluxx_home`: the path is `/switchyard/fluxx`.

Workflows are services implementing `Fluxx\Workflow\WorkflowInterface`, tagged `fluxx.workflow` by autoconfiguration (Fluxx 2.7 and older: `_instanceof: { Fluxx\Workflow\WorkflowInterface: { tags: [fluxx.workflow] } }` in `services.yaml`). Writing them is the `fluxx` skill's subject.

Worker: `bin/console messenger:consume fluxx --time-limit=3600 --memory-limit=256M`, as many as the throughput needs. Without Headway, cron `fluxx:runtime:self-heal` every 5 minutes, `fluxx:prune:runs` and `fluxx:prune:payloads` nightly.

Security: `fluxx.security.enabled` (default `true`) turns the suite's users on. Set it to `false` when the application keeps its own users and grants `ROLE_FLUXX_VIEWER`, `ROLE_FLUXX_OPERATOR` or `ROLE_SWITCHYARD_ADMIN` itself.

## Tollbooth

APIs declared with attributes, and what partners send outside them.

```yaml
# config/routes/tollbooth.yaml
tollbooth:
    resource: .
    type: tollbooth
```

```yaml
# config/packages/tollbooth.yaml
tollbooth:
    path_prefix: /api                # the API's prefix: never a prefix on the route import
    groups:
        public:
            namespace: 'App\Api'      # the endpoint classes of this group
            prefix: /v1
    auth:
        default: [api_key]
        doctrine_keys: { enabled: true }         # keys created from the screens, in the database
    rate_limit:
        cache_pool: cache.app                   # a pool shared by every server (Redis) with several servers
    monitoring:
        enabled: true                            # every call recorded, in the database
    dashboard:
        access: roles                            # the suite's roles decide who sees what
```

- The screens live under `/switchyard/tollbooth` (old `/_tollbooth` addresses redirect there); the API itself stays outside the back office's firewall, Tollbooth authenticates its callers.
- Probes for load balancers: `/_tollbooth/health/live` and `/_tollbooth/health/ready`; keep them reachable without a login.
- Inbound (webhooks, files, mails) is `tollbooth.inbound`, with one source per partner channel. What it receives is kept (to replay it) in a local directory by default: with several machines or deploys that replace the release directory, give it shared storage (S3, a shared volume); route `Tollbooth\Inbound\Messenger\HandleReception` to a `tollbooth_inbound` transport so handling happens in a worker, not while the partner waits.

Endpoints, keys, plans and inbound sources are the `tollbooth` skill's subject; its `docs/` folder (`vendor/sevj/tollbooth/docs/`) documents every key.

## Headway

Recurring jobs, recorded and watched.

```yaml
# config/packages/messenger.yaml
framework:
    messenger:
        transports:
            headway_jobs: '%env(MESSENGER_TRANSPORT_HEADWAY_DSN)%'
```

```yaml
# config/routes/headway.yaml
headway:
    resource: '@HeadwayBundle/config/routes.php'
```

```yaml
# config/packages/headway.yaml
headway:
    schedule:                                              # jobs declared in code, by name
        nightly_export:
            target: fluxx.workflow.nightly_export          # see bin/console headway:targets
            schedule: '0 2 * * *'                          # cron, or "15 minutes"
```

Workers: `messenger:consume scheduler_headway` (exactly one: it decides what is due; add `scheduler_default` when the application has its own Symfony schedules) and `messenger:consume headway_jobs` (runs the jobs, as many as needed).

With several servers, Headway's cache pool (where each schedule stopped, `cache.app` by default) and the lock store (`framework.lock`) must be shared, for instance Redis: otherwise a restarted worker forgets missed runs, and two schedulers may start the same run.

## Flagman

Alerts on what the products report.

```yaml
# config/routes/flagman.yaml
flagman:
    resource: '@FlagmanBundle/config/routes.php'
```

```yaml
# config/packages/flagman.yaml
flagman:
    sender: 'alerts@example.com'
    channels:                                            # chat and webhook channels rules may send to
        ops_slack: '%env(FLAGMAN_SLACK_DSN)%'            # slack://TOKEN@default?channel=alerts (symfony/slack-notifier)
```

- Mails go through Symfony Mailer: configure `framework.mailer.dsn`. Set `framework.router.default_uri` to the public address, or the links in alerts point nowhere.
- Without Headway, cron `flagman:evaluate` every minute and `flagman:prune` nightly.
- Optionally route `Flagman\Evaluation\EvaluateSignal` to an async transport, so code that emits a signal never waits for the rules.
- Nothing is alerted until a rule exists: rules are created on `/switchyard/flagman/rules` (the screen suggests rules for the installed products) or with `flagman:rule:create`.

## Signalbox

Everything the application sends out.

```yaml
# config/routes/signalbox.yaml
signalbox:
    resource: '@SignalboxBundle/config/routes.php'
```

```yaml
# config/packages/signalbox.yaml
signalbox:
    rate_limit:
        cache_pool: cache.app                  # shared by every server and worker with several of them
    partners:
        crm:
            base_uri: '%env(CRM_URL)%'
            timeout: 10
            auth:
                type: client_credentials
                token_url: '%env(CRM_TOKEN_URL)%'
                client_id: '%env(CRM_CLIENT_ID)%'
                client_secret: '%env(CRM_CLIENT_SECRET)%'
```

Each partner becomes an HTTP client to inject by name: `HttpClientInterface $crmClient`. Mails sent through Symfony Mailer are logged without any change to the code. Without Headway, cron `signalbox:maintain` every 5 minutes. Partners, quotas, files and messages are the `signalbox` skill's subject.

## Upgrading

1. `composer update sevj/*`.
2. Read each product's `CHANGELOG.md`, *Upgrade notes* (`vendor/sevj/<product>/CHANGELOG.md`).
3. Stop the workers, `bin/console switchyard:setup` (or apply its `--dump-sql` in a migration), `cache:clear`, start the workers.
4. `bin/console switchyard:skills:install`, so the skills match the new versions.
