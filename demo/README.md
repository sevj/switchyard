# Switchyard demo host: Ember Roastery

One Symfony application with every Switchyard product installed side by side, as a host would install
them, with workers, live API traffic, partners that send and receive things, and a timetable. It is the
reference for the screenshots of the suite and the place to try the products together. It is not a
package.

## The story

**Ember Roastery** is an independent coffee roaster that sells online, to people (bags and subscriptions)
and wholesale to cafés. Everything the demo shows is part of that one business:

| Who | What they do with the roastery | Seen in |
| --- | --- | --- |
| The online shop, the phone app | Browse the coffees, place orders | Tollbooth, API `shop` |
| The cafés' portal | Reads what can be ordered wholesale | Tollbooth, API `wholesale` |
| The roastery's ERP | Reads the sales, asks for a wholesale sync after a roast | Tollbooth → Fluxx |
| **Paynest** (payments) | Tells the shop how each order's payment went (webhooks) | Tollbooth inbound, Flagman |
| **Parcelway** (carrier) | Picks up the shipment files on its SFTP server, answers with an ack file | Signalbox → Tollbooth inbound |
| **Northdock Logistics** (warehouse) | Drops a stock count in its bucket; it becomes the shop's stock | Tollbooth inbound → Fluxx |
| **Verdant Imports** (green coffee) | Mails its offers; exports its lots on request | Tollbooth inbound → Fluxx |
| **Loopline** (CRM) | Gets the new customers, knows their loyalty tier | Signalbox |
| The mailing platform | Gets the newsletter subscribers, refuses a bad address one run in eight | Fluxx |

The range: 16 coffees (single origins, blends, decaf) in 250 g and 1 kg bags, and 4 brewing tools, by SKU
(`ER-GUJI-250`, `ER-HOUS-1K`, `ER-DRIP-01`…), in `src/Catalog.php`.

## Run it

Requirements: Docker, and an SSH key that can read the `github.com/sevj/*` repositories (the
dependencies come from them over SSH; your `~/.ssh` is mounted read-only into the install container
only).

```
cd demo
docker compose up -d          # first start: builds the image and installs the dependencies (a few minutes)
```

Then open http://localhost:8090 and log in with `admin@demo.test` / `switchyard`. The same login opens
every back office under http://localhost:8090/switchyard. `viewer@demo.test` / `switchyard` reads
every product without their admin screens and actions. The API documentation is public:
http://localhost:8090/_tollbooth/docs/shop.

To run a second copy next to the first one: `DEMO_PORT=8092 DEMO_TESTTRACK_PORT=8102 docker compose -p ember up -d`.

```
docker compose logs -f launcher traffic partners   # what the demo is doing
docker compose down                                # stop; the data stays in the volumes
docker compose down -v                             # stop and delete everything (database, vendor, cache)
```

## What runs

| Service | Role |
| --- | --- |
| `init` | Installs the dependencies when `composer.json` or `composer.lock` changed, prepares the database (`demo:setup`, then each product's setup), declares the Flagman rules, then exits. Every other service waits for it |
| `web` | PHP's built-in server on port 8090 (4 workers) |
| `testtrack` | Plays Loopline, the CRM, and remembers its contacts (`src/Simulated`, `testtrack.php`). Its screens, without login, on this machine only: http://localhost:8100/_testtrack (`DEMO_TESTTRACK_PORT` to change the port). Installed from `../../testtrack`, cloned next to the switchyard repository |
| `worker1`, `worker2` | Fluxx's Messenger workers, each with its own consumer name in the Redis stream |
| `headway-scheduler`, `headway-jobs` | Headway: sends each job's runs when due, then runs them |
| `inbound-worker` | Tollbooth inbound: handles what the partners sent, after they got their answer |
| `traffic` | `demo:traffic`: about one API call per second from the shop, the app, the cafés' portal and the ERP |
| `partners` | `demo:partners`: plays Paynest, Parcelway, Northdock and Verdant Imports |
| `launcher` | `demo:launch`: makes the mailing platform refuse the newsletter export one run in eight |
| `sftp`, `s3`, `mail` | Parcelway's SFTP server, Northdock's bucket, the roastery's mailbox `green@ember.test` |
| `postgres`, `redis` | PostgreSQL 17 (database `switchyard`) and Redis 7 (transports, locks) |

Every service has a CPU cap (`cpus:` in `compose.yaml`); together they use a few percent of a CPU at
rest.

## The timetable (Headway)

Declared in `DemoKernel` (`headway.schedule`), like a host would: the jobs show under "Declared in the code or the
configuration" with the id `config:<name>`. Each job is named after what it runs.

| Job | Every | Runs | Shows |
| --- | --- | --- | --- |
| `wholesale_stock_sync` | 2 min | Fluxx workflow | The cross-product flow: Fluxx reads the shop's stock and publishes it to the cafés' wholesale portal (a fake partner under `/fake/wholesale-portal`), through the Signalbox client `wholesale_portal` and its quota of 100 calls per 5 minutes. The portal refuses one call in 25 (503), which shows in the run report's anomalies, and a check step compares both sides, so runs often end `completed_with_warnings` |
| `newsletter_export` | 4 min | Fluxx workflow | A loop of 6 pages of subscribers; one run in eight the mailing platform refuses page 3 (business error): a failed run and a failed batch to relaunch from the back office |
| `green_lots_import` | 7 min | Fluxx workflow | Asks Verdant Imports for its lots and polls until the export is ready, then a loop whose batches discover more lots (3 in flight, an idle driver, the lot and its producer written in parallel and joined, an ordered link step) |
| `green_offers_import` | 10 min | Fluxx workflow | Reads in a batch the offers Tollbooth received by mail (source `green_offers`, `pull: true`); an offer with the wrong separator is rejected on its own |
| `crm_sync` | 2 min | `demo:crm-sync` | Sends new customers to Loopline through Signalbox: one-minute OAuth2 tokens and refused addresses, then every 4 minutes a fault Testtrack is asked for (`docker/testtrack.sh`): a token revoked early, an HTML error page, a slow answer, a failure, a lost answer |
| `shipments` | 5 min | `demo:shipments` | Drops the orders of the last 5 minutes at Parcelway as a shipment file, through Signalbox; Parcelway's ack file comes back through Tollbooth and its outcomes attach to the drop |

One more workflow has no job: `warehouse_stock_import` is started by Tollbooth for each stock count
Northdock drops (source `warehouse_stock`); the run's cause is the reception. A count is cut short one
time in eight (a failed run), and sometimes lists a discontinued bag (a rejected record).

## What comes in (Tollbooth inbound)

| Source | Channel | From | Then |
| --- | --- | --- | --- |
| `payments` | webhook `/hooks/paynest`, signed | Paynest | `PaymentEventsHandler`; an event about an order the shop does not have yet fails, to replay. Duplicates are recognised, a signature with a rotated secret is refused |
| `carrier_acks` | files, Parcelway's SFTP `/inbox` | Parcelway | `CarrierAckHandler`, and one outcome per order for Signalbox; one ack in twenty is garbled |
| `warehouse_stock` | files, Northdock's bucket `/stock` | Northdock | the `warehouse_stock_import` workflow |
| `green_offers` | mailbox `green@ember.test` | Verdant Imports | the `green_offers_import` workflow, in batches; the spam in the mailbox is filtered out |

## Alerts (Flagman)

Three rules: the suite's health when critical (suite admins), failed workflows (Fluxx operators), and
Paynest events the shop could not handle (Tollbooth operators). The demo sends no mail.

## The API (Tollbooth)

Two groups under `/api`, authenticated with `X-Api-Key`:

| Group | Endpoints | Consumers |
| --- | --- | --- |
| `shop` (`/api/shop`) | `GET /products`, `GET /products/{sku}`, `POST /orders`, `GET /orders/{id}`, `GET /reports/sales` (slow, own limit of 20/minute) | `web-shop` (plan pro), `mobile-app` (plan free: its bursts get 429s), `cafe-portal-shop` (pro), `roastery-erp-shop` (partner), `reporting-tool` (pro) |
| `wholesale` (`/api/wholesale`) | `GET /stock`, `POST /stock-syncs` (starts Fluxx's wholesale_stock_sync: the run's "Started by" opens the call, and the call lists the run under "Started") | `cafe-portal-wholesale` (pro), `roastery-erp-wholesale` (partner) |

A key opens one API: on the other one it is refused with a 403 ("This key gives access to the API shop,
not to wholesale."). The cafés' portal and the roastery's ERP call both APIs, so each has two keys.

An eighth key, `reporting-tool` (shop), is stored in the database by `install.sh`, so the rotate and
revoke actions have something to act on. The others are derived from the consumer names
(`src/DemoKeys.php`):

| Consumer | API | Key |
| --- | --- | --- |
| web-shop | shop | `tb_live_webshop00001_webshopEmber2026webshopEmber2026` |
| mobile-app | shop | `tb_live_mobileapp001_mobileappEmber2026mobileappEmber` |
| cafe-portal-shop | shop | `tb_live_cafeportal02_cafeportalshopEmber2026cafeporta` |
| cafe-portal-wholesale | wholesale | `tb_live_cafeportal01_cafeportalwholesaleEmber2026cafe` |
| roastery-erp-shop | shop | `tb_live_roasteryerp1_roasteryerpshopEmber2026roastery` (expires on 2027-01-15) |
| roastery-erp-wholesale | wholesale | `tb_live_roasteryerp2_roasteryerpwholesaleEmber2026roa` (expires on 2027-01-15) |

```
curl -H "X-Api-Key: tb_live_webshop00001_webshopEmber2026webshopEmber2026" http://localhost:8090/api/shop/products/ER-GUJI-250
curl -H "X-Api-Key: tb_live_webshop00001_webshopEmber2026webshopEmber2026" -H "Content-Type: application/json" \
     -d '{"sku": "ER-HOUS-1K", "quantity": 2}' http://localhost:8090/api/shop/orders
curl -X POST -H "X-Api-Key: tb_live_roasteryerp2_roasteryerpwholesaleEmber2026roa" http://localhost:8090/api/wholesale/stock-syncs
curl -H "X-Api-Key: tb_live_webshop00001_webshopEmber2026webshopEmber2026" http://localhost:8090/api/wholesale/stock   # 403: that key opens shop only
```

## Commands

```
docker compose run --rm php php bin/console demo:setup            # create what is missing (run by init)
docker compose run --rm php php bin/console demo:traffic --rate=5 --duration=60
docker compose run --rm php php bin/console demo:partners --once  # one round of every partner
docker compose run --rm php php bin/console demo:shipments        # a shipment file now
docker compose run --rm php php bin/console headway:list
sh docker/check-pages.sh                                          # log in and request every back-office page
```

`check-pages.sh` runs on the host (it needs `curl`): it logs in, requests every page of every back
office, including each workflow, its tabs, its latest runs and their steps, each Headway job, the Flagman
rules and alerts, the Signalbox screens and every Tollbooth screen, and prints the ones that do not answer
as expected. For a second copy: `BASE=http://localhost:8092 COMPOSE_PROJECT_NAME=ember sh docker/check-pages.sh`.

## Notes

- **Prod-like mode.** The app runs with `DEMO_ENV=demo`, without debug, like prod but with Testtrack in the back office: debug mode is slow in Docker on Windows. After
  changing code, restart the services (`docker compose restart`); `init` clears the cache on every `up`.
  Set `DEMO_ENV=dev` and `DEMO_DEBUG=1` on a service to debug.
- **Volumes, not bind mounts, for vendor and cache.** Only the demo's own code is bind-mounted.
  `vendor/` and the cache live in Docker volumes: going through the Windows bind mount is slow, and
  Symfony's glob service discovery can skip classes there. For the same reason the demo lists its
  services one by one in `src/DemoKernel.php`.
- **Versions.** `composer.lock` pins what was tested; `docs/compatibility.md` says which versions go
  together. Run `composer update "sevj/*"` in the `php` service (with the SSH mount, as `init` does) to
  take new ones.
- **One login.** The suite's users (switchyard-kit) sign in once for every product, through one firewall
  for `/switchyard` (plus `/fluxx` and `/_tollbooth` for the old URLs, which redirect). Each user is a
  viewer or an operator per product, or a suite admin.
- **Partners.** Who Parcelway, Northdock, Verdant Imports, Paynest and Loopline are (contacts, links,
  notes) is configured once under `switchyard.partners` and shown on `/switchyard/partners`, where each
  product adds what it knows about them.
