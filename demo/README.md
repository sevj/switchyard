# Switchyard demo host

One Symfony application with **Fluxx** and **Tollbooth** installed side by side, as a host would install
them, with workers, live API traffic and workflows on a timetable. It is the reference for the
screenshots of the suite's redesign (see `docs/design/suite.md`, 6.5) and the place to try the
products together. It is not a package.

## Run it

Requirements: Docker, and an SSH key that can read `github.com/sevj/fluxx`, `github.com/sevj/tollbooth`
and `github.com/sevj/switchyard-ui`
(the dependencies come from those repositories over SSH; your `~/.ssh` is mounted read-only into the
install container only).

```
cd demo
docker compose up -d          # first start: builds the image and installs the dependencies (a few minutes)
```

Then open http://localhost:8090 and log in with `admin@demo.test` / `switchyard`. The same login
opens both back offices:

| | URL |
| --- | --- |
| Home | http://localhost:8090 |
| Fluxx | http://localhost:8090/switchyard/fluxx (old `/fluxx/...` URLs redirect) |
| Tollbooth | http://localhost:8090/switchyard/tollbooth (old `/_tollbooth/...` URLs redirect) |
| API documentation (public) | http://localhost:8090/_tollbooth/docs/catalog |

`viewer@demo.test` / `switchyard` is a Fluxx user without admin rights (no relaunch, cancel, runtime,
users or configuration; no Tollbooth).

```
docker compose logs -f launcher traffic     # what the demo is doing
docker compose down                         # stop; the data stays in the volumes
docker compose down -v                      # stop and delete everything (database, vendor, cache)
```

## What runs

| Service | Role |
| --- | --- |
| `init` | Installs the dependencies when `composer.json` or `composer.lock` changed, then runs `demo:setup` (creates what is missing), then exits. Every other service waits for it |
| `web` | PHP's built-in server on port 8090 (4 workers) |
| `worker1`, `worker2` | Fluxx's Messenger workers, each with its own consumer name in the Redis stream |
| `launcher` | `demo:launch`: flips the failing export and restocks the catalog every 5 minutes (Headway starts the workflows) |
| `traffic` | `demo:traffic`: about one API call per second from the demo consumers |
| `postgres`, `redis` | PostgreSQL 17 (database `switchyard`) and Redis 7 (Fluxx's transport, locks) |

Every service has a CPU cap (`cpus:` in `compose.yaml`); together they use a few percent of a CPU at
rest.

## The workflows

| Workflow | Every | Shows |
| --- | --- | --- |
| `catalog_sync` | 2 min | The cross-product flow: Fluxx reads the catalog stock and pushes it to the partner API that Tollbooth serves (consumer `fluxx-sync`). The partner refuses one call in 25 (503), which shows in the run report's anomalies, and a check step compares both sides, so runs often end `completed_with_warnings` |
| `failing_pages` | 4 min | A loop of 6 pages; every other run, page 3 is refused (business error): a failed run and a failed batch to relaunch from the back office |
| `snowball` | 7 min | A poll step, then a loop whose batches refill its own queue (3 in flight, an idle driver, two parallel writes joined, an ordered link step) |

## The API

Two groups under `/api`, authenticated with `X-Api-Key`:

| Group | Endpoints | Consumers |
| --- | --- | --- |
| `catalog` (`/api/catalog`) | `GET /products`, `GET /products/{id}`, `POST /orders`, `GET /orders/{id}`, `GET /reports/sales` (slow, own limit of 20/minute), `POST /stock-syncs` (starts Fluxx's catalog_sync: the run's "Started by" opens the call, and the call lists the run under "Started") | `web-shop` (plan pro), `mobile-app` (plan free: its bursts get 429s), `erp-connector` (plan partner) |
| `partner` (`/api/partner`) | `GET /stock`, `PUT /stock/{productId}` | `fluxx-sync` (Fluxx's catalog_sync), `erp-connector` |

Keys (derived from the consumer names, see `src/DemoKeys.php`):

| Consumer | Key |
| --- | --- |
| web-shop | `tb_live_webshop00001_webshopDemo2026webshopDemo2026we` |
| mobile-app | `tb_live_mobileapp001_mobileappDemo2026mobileappDemo20` |
| erp-connector | `tb_live_erpconnect01_erpconnectorDemo2026erpconnector` |
| fluxx-sync | `tb_live_fluxxsync001_fluxxsyncDemo2026fluxxsyncDemo20` |

```
curl -H "X-Api-Key: tb_live_webshop00001_webshopDemo2026webshopDemo2026we" http://localhost:8090/api/catalog/products/p_001
curl -H "X-Api-Key: tb_live_webshop00001_webshopDemo2026webshopDemo2026we" -H "Content-Type: application/json" \
     -d '{"product_id": "p_002", "quantity": 2}' http://localhost:8090/api/catalog/orders
curl -X POST -H "X-Api-Key: tb_live_erpconnect01_erpconnectorDemo2026erpconnector" http://localhost:8090/api/catalog/stock-syncs
```

## Commands

```
docker compose run --rm php php bin/console demo:setup           # create what is missing (run by init)
docker compose run --rm php php bin/console demo:launch --once   # start every workflow now
docker compose run --rm php php bin/console demo:traffic --rate=5 --duration=60
docker compose run --rm php php bin/console fluxx:runtime:inspect
docker compose run --rm php php bin/console tollbooth:health
sh docker/check-pages.sh                                         # log in and request every back-office page
```

`check-pages.sh` runs on the host (it needs `curl`): it logs in, requests every page of both back
offices, including each workflow, its tabs, its latest runs and their steps, and every Tollbooth
screen, and prints the ones that do not answer 200.

## Notes

- **Prod mode.** The app runs with `DEMO_ENV=prod`, as Tollbooth's demo does: debug mode is slow in
  Docker on Windows. After changing code, restart the services (`docker compose restart`); `init`
  clears the cache on every `up`. Set `DEMO_ENV=dev` and `DEMO_DEBUG=1` on a service to debug.
- **Volumes, not bind mounts, for vendor and cache.** Only the demo's own code is bind-mounted.
  `vendor/` and the cache live in Docker volumes: going through the Windows bind mount is slow, and
  Symfony's glob service discovery can skip classes there. For the same reason the demo lists its
  services one by one in `src/DemoKernel.php`.
- **Versions.** Every Switchyard package comes from a release: Fluxx ^2.3.1, Tollbooth ^0.29.1, Headway ^0.5,
  switchyard-kit ^1.1, switchyard-ui ^1.2, switchyard-contracts ^1.0 and Flagman ^0.2.2. `composer.json` allows
  Symfony 7.4 and 8; `composer.lock` pins what was tested. Run `composer update "sevj/*"` in the `php`
  service (with the SSH mount, as `init` does) to take new releases.
- **One login.** The suite's users (switchyard-kit) sign in once for every product, through one firewall
  for `/switchyard` (plus `/fluxx` and `/_tollbooth` for the old URLs, which redirect). Each user is a viewer
  or an operator per product, or a suite admin (suite.md, section 5); the users and My account are under
  `/switchyard/users` and `/switchyard/account`.
- **Headway** schedules the workflows (`install.sh` declares the three jobs) and Fluxx's maintenance tasks;
  the `launcher` service only keeps the failing export flipping and restocks the catalog. Signalbox and
  Flagman are not built yet.
