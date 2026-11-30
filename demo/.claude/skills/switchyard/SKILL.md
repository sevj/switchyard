---
name: switchyard
description: Install, configure and wire the Switchyard suite in a Symfony application - Fluxx (workflows), Tollbooth (inbound APIs, webhooks, files, mails), Signalbox (outbound partner calls, mails, files), Headway (scheduler), Flagman (alerts) and their shared back office, switchyard-kit. Use it whenever the task adds one of these products to an application, sets up the /switchyard back office, its login, users or roles, creates or updates their database tables (switchyard:setup), sets up their Messenger workers or recurring tasks, or makes two products work together (a Headway job that starts a Fluxx workflow, Fluxx reading what Tollbooth received, Flagman alerting on another product). Use it too when composer.json requires a sevj/* package and something about installing, upgrading, securing, deploying or monitoring it is asked, even if the product is not named.
---

# Switchyard

Switchyard is a suite of Symfony bundles for the operations layer of an application. Each product installs on its own and works with the others when they are there:

| Product | Package, bundle | Does | Its own skill |
| --- | --- | --- | --- |
| Tollbooth | `sevj/tollbooth`, `Tollbooth\TollboothBundle` | Inbound: attribute-declared APIs (keys, quotas, OpenAPI, monitoring) and what partners send outside them (webhooks, files, mails) | `tollbooth` |
| Fluxx | `sevj/fluxx`, `Fluxx\FluxxBundle` | Workflows between systems: steps run by Messenger workers on Redis, every run recorded, relaunched from the screens | `fluxx` |
| Signalbox | `sevj/signalbox`, `Signalbox\SignalboxBundle` | Outbound: partner HTTP clients (tokens, quotas, errors in the partner's words), mails and messages, files, answers that come later | `signalbox` |
| Headway | `sevj/headway`, `Headway\HeadwayBundle` | Scheduler: recurring jobs on Symfony Scheduler, recorded and watched; runs the other products' maintenance | `headway` |
| Flagman | `sevj/flagman`, `Flagman\FlagmanBundle` | Alerts: rules on what the products report, grouped alerts, acknowledgement, silences, channels | `flagman` |

Every product brings `sevj/switchyard-kit` (the back office under `/switchyard`: shell, suite pages, users, partners, `switchyard:setup`) and `sevj/switchyard-ui` (the look). `sevj/switchyard-contracts` holds the interfaces that let products work together.

This skill covers what all products share: installing, routing, securing, creating the tables, running the workers, and wiring products together. Writing a workflow, declaring an endpoint, configuring a partner or an alert rule belongs to the product's own skill: read it once the product is installed (`.claude/skills/<product>/SKILL.md`, put there by `bin/console switchyard:skills:install`).

## Before changing anything

Find out what is there, so you extend the application instead of fighting it:

- `composer.json`: which `sevj/*` packages are required, and whether `repositories` already lists them.
- `config/bundles.php`: which bundles are registered, and in what order.
- `config/packages/security.yaml`: the firewalls, and whether one already covers `/switchyard`.
- `config/packages/messenger.yaml`: the transports, and whether Redis is available (Fluxx needs it).
- `bin/console list switchyard` (if the kit is installed): which product commands exist.

Each product needs PHP 8.4+, Symfony 7.4 or 8.x. Fluxx, Headway, Flagman and Signalbox need a Doctrine database; Tollbooth only for the features that keep data. Fluxx needs Redis and the `redis` PHP extension.

## Installing products

Follow these steps in order; `references/install.md` has the complete configuration for each one, product by product. Do every step for every product you add: a product whose step is missing fails in a way that is hard to trace back (a 404, an empty menu, steps that never run).

1. **Composer repositories.** The packages are not on Packagist. Composer only reads `repositories` from the root `composer.json`, never from a dependency's, so declare every `sevj/*` package the application will get, including the ones that come as dependencies (kit, ui, contracts). Use `"no-api": true` so Composer clones over git and needs no GitHub token. Then `composer require sevj/<product>`, without a version constraint unless the user gives one.
2. **Bundles.** With Symfony Flex, `composer require` adds each bundle to `config/bundles.php`; without Flex, add them yourself. Either way, check the file: `SwitchyardUiBundle` before `SwitchyardKitBundle`, and DoctrineBundle, TwigBundle and SecurityBundle present when the products need them. The packages have no Flex recipe, so no configuration file is created for them: you write each one.
3. **Configuration.** Each product's minimal configuration is in `references/install.md`. Put secrets and DSNs in environment variables.
4. **Routes.** One import for the kit (`type: switchyard`) and one per product. Import each exactly once and add no `prefix:`: the products place their screens under `/switchyard/<product>` themselves. With Fluxx 2.7 and older, also replace a `resource: routing.controllers` import in `config/routes.yaml` (the Symfony 7.3+ skeleton's) by `resource: ../src/Controller/`, `type: attribute`: it loaded Fluxx's controllers again, without their prefix.
5. **Security.** The products register no firewall: the application owns it. One firewall covering `^/switchyard` (and `^/_tollbooth` with Tollbooth), the suite's login, and one `access_control` line per product with its viewer role; the assets and the login stay public. See *Security* below.
6. **Tables.** `bin/console switchyard:setup` creates or updates the tables of every installed product and of the kit (`--dump-sql` prints the SQL for a Doctrine migration, `--check` exits 1 when a product is behind, for CI and deploys). Run it again after every product upgrade: it converts existing rows when a version changes a column.
7. **Workers and recurring tasks.** See *Running it* below.
8. **Users.** With the suite's login: `bin/console switchyard:user:create admin@example.com --suite-admin --password=…` (without `--password` the command asks for it, which a non-interactive shell cannot answer). Other users get an access per product: `--access fluxx=operator --access headway=viewer`.
9. **Skills.** `bin/console switchyard:skills:install` copies each installed product's skill into `.claude/skills/`. Add it to Composer's `post-install-cmd` and `post-update-cmd` scripts so the skills follow the installed versions.
10. **Check it works** (below) before saying it is done.

## Security

The kit can keep the suite's users (`switchyard.security.enabled: true`, table `switchyard_user`): one login and one user screen for every product. Fluxx turns them on by itself unless `fluxx.security.enabled: false`, so with Fluxx installed the suite's users are on whether or not the application asked. If the application already has its own users, keep them: set `fluxx.security.enabled: false`, leave `switchyard.security` off, and grant the suite roles from the application's own provider.

Roles, product by product: `ROLE_<PRODUCT>_VIEWER` reads the screens, `ROLE_<PRODUCT>_OPERATOR` acts (relaunch, run now, acknowledge, renew a token…), `ROLE_SWITCHYARD_ADMIN` administers the suite. A suite user gets these roles from the access set on `/switchyard/users` (a suite admin gets every product's viewer and operator roles too), plus `ROLE_USER`.

```yaml
# config/packages/security.yaml (the suite's own users)
security:
    firewalls:
        switchyard:
            pattern: ^/(switchyard|_tollbooth)
            provider: switchyard_users
            form_login:
                login_path: switchyard_login
                check_path: switchyard_login
                default_target_path: switchyard_home
                enable_csrf: true
            logout:
                path: switchyard_logout
    access_control:
        - { path: ^/switchyard/login, roles: PUBLIC_ACCESS }
        - { path: ^/switchyard/(fluxx|tollbooth|headway|flagman|signalbox)/assets, roles: PUBLIC_ACCESS }
        - { path: ^/switchyard/health\.json, roles: PUBLIC_ACCESS }                 # monitoring: its token protects it
        - { path: ^/_tollbooth/health/(live|ready)$, roles: PUBLIC_ACCESS }          # load balancer probes
        - { path: ^/switchyard/users, roles: ROLE_SWITCHYARD_ADMIN }
        - { path: ^/switchyard/fluxx, roles: ROLE_FLUXX_VIEWER }
        - { path: ^/(switchyard/tollbooth|_tollbooth), roles: ROLE_TOLLBOOTH_VIEWER }
        - { path: ^/switchyard/headway, roles: ROLE_HEADWAY_VIEWER }
        - { path: ^/switchyard/flagman, roles: ROLE_FLAGMAN_VIEWER }
        - { path: ^/switchyard/signalbox, roles: ROLE_SIGNALBOX_VIEWER }
        - { path: ^/switchyard, roles: ROLE_USER }
```

Keep only the lines of the installed products, but list every installed product in the assets line: the shared look's files (the login page's included) are served under one product's prefix, whichever registered them last. The order matters: Symfony uses the first `access_control` rule that matches, so the public paths come first and `^/switchyard` last. One more public path with Flagman: `^/switchyard/flagman/acknowledge/` (the signed link in alert mails). Tollbooth's API itself (`tollbooth.path_prefix`, `/api` for instance) is not behind this firewall: Tollbooth authenticates API callers with its own keys.

**With the application's own users**, nothing grants the suite roles by itself: `ROLE_SWITCHYARD_ADMIN` alone opens no product, and an in-memory or entity user may have no `ROLE_USER`. Map the application's roles in `role_hierarchy`, and use `IS_AUTHENTICATED_FULLY` for the last rule:

```yaml
security:
    role_hierarchy:
        ROLE_ADMIN: [ROLE_SWITCHYARD_ADMIN, ROLE_FLAGMAN_OPERATOR, ROLE_SIGNALBOX_OPERATOR]   # one operator role per installed product
        ROLE_FLAGMAN_OPERATOR: [ROLE_FLAGMAN_VIEWER]
        ROLE_SIGNALBOX_OPERATOR: [ROLE_SIGNALBOX_VIEWER]
        ROLE_SUPPORT: [ROLE_FLAGMAN_VIEWER]
    access_control:
        # … the public paths and one line per product, as above, then:
        - { path: ^/switchyard, roles: IS_AUTHENTICATED_FULLY }
```

The application's firewall (form login, http_basic…) only has to cover `^/switchyard` too.

## Running it

What has to run besides the web server, by product:

| Product | Messenger transport (host declares it) | Worker | Recurring tasks |
| --- | --- | --- | --- |
| Fluxx | `fluxx`, a Redis DSN in `MESSENGER_TRANSPORT_FLUXX_DSN` | `messenger:consume fluxx` (several for throughput) | self-heal every 5 min, prune runs and payloads nightly |
| Headway | `headway_jobs` (any Messenger DSN) | `messenger:consume scheduler_headway` (one, it decides what is due) and `messenger:consume headway_jobs` (runs the jobs) | its own detection and pruning |
| Tollbooth inbound | `tollbooth_inbound` (optional: without it, handling runs in the request) | `messenger:consume tollbooth_inbound` | polling each files or mailbox source, nightly prune |
| Signalbox | none | none | `signalbox:maintain` every 5 min |
| Flagman | none required | none | `flagman:evaluate` every minute, `flagman:prune` nightly |

**With Headway installed, the recurring tasks of every product run by themselves**: each product hands them to Headway through switchyard-contracts, and they show on Headway's screens with their history. Write no crontab for them. Without Headway, schedule each command in the table with cron. If the application has its own Symfony schedules (`#[AsCronTask]`, `scheduler_default`), the scheduler worker consumes them too: `messenger:consume scheduler_default scheduler_headway`.

With several servers, everything that remembers something is shared: the database, the Redis of the transports, the cache pool Headway and Signalbox keep their state in (`cache.app` or the pool they are given), the lock store (`framework.lock`), the sessions, and the storage of what Tollbooth received (`tollbooth.inbound`: by default a local directory, which only one machine has and a deploy may wipe; give it an S3 or a shared volume). Run exactly one Headway scheduler worker for the whole installation.

Run workers under a supervisor (systemd, Supervisor, a container per worker) with `--time-limit` and `--memory-limit`, and restart them on deploy so they run the new code.

## Making products work together

Most of the wiring is automatic once both products are installed, as long as `sevj/switchyard-contracts` is there (Headway, Flagman and Signalbox require it; with only Fluxx and Tollbooth, require it explicitly). `references/wiring.md` lists every pair: what happens by itself, what to configure, and how to check it. The ones asked most:

- **Run a Fluxx workflow on a schedule**: a Headway job on the target `fluxx.workflow.<code>`, in `headway.schedule` or with `headway:schedule`. List what can be scheduled with `headway:targets`.
- **Start a workflow from what a partner sent**: a Tollbooth inbound source with `workflow: <code>` (one run per reception), or `pull: true` and a workflow that reads the source in batches.
- **Alert someone when a workflow fails**: install Flagman; failed runs are reported already. Create the rule on `/switchyard/flagman/rules` or with `flagman:rule:create`.
- **A workflow step that calls a partner**: inject the Signalbox client in the step; a quota reached makes the step wait instead of failing.

## Check that it works

Run these and read the output; do not call the job done on a guess.

```
bin/console cache:clear                      # the container builds: every bundle and its configuration is accepted
bin/console debug:router | grep -E 'switchyard|fluxx|tollbooth|headway|flagman|signalbox'
bin/console switchyard:setup --check         # exit code 0: every table is up to date
bin/console messenger:stats                  # the transports answer
```

Then open `/switchyard` signed in as a suite admin: the general page lists every installed product, and its health block shows what is wrong (a worker not running, a schedule never started, a table behind). `/switchyard/health.json` gives the same as JSON for monitoring, with a token.

## Mistakes that cost time

- **Only the product's repository declared in `composer.json`.** Composer then fails on `sevj/switchyard-kit` or `sevj/switchyard-contracts`: declare every `sevj/*` repository.
- **A `prefix:` on a product's route import.** The screens then live where the menu does not link. Configure Tollbooth's API prefix with `tollbooth.path_prefix`, never with a route prefix.
- **A product's `access_control` line after `^/switchyard`.** It is never reached: the generic rule wins.
- **The assets behind the login.** The login page renders without its style or script: keep `^/switchyard/<product>/assets` public.
- **Fluxx on a non-Redis transport.** Fluxx's runtime screens and its self-heal read Redis streams: use a `redis://` DSN.
- **`doctrine:migrations:diff` or `doctrine:schema:update` on the products' tables.** Both see the `headway_*`, `flagman_*`, `signalbox_*`, `tollbooth_*` and `switchyard_*` tables (and Fluxx's, through the ORM) as unknown and propose to drop them. Set the `schema_filter` of `references/install.md` (*Doctrine*) as soon as a product is installed; `switchyard:setup` manages those tables.
- **A worker started before `switchyard:setup`, or not restarted after a deploy.** It runs old code against the new tables.
- **Cron entries next to Headway.** The same task then runs twice; let Headway run the products' tasks.
