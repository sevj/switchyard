# What Hotbox found in the suite (2026-12-06)

## Progress

Queries per call measured by Hotbox (`hotbox_minute`):
- **Before** covers the three hours before the first fix reached :8090 (2026-12-06 01:19 UTC).
- **After** counts only the calls that follow the schema check's first pass after a `cache:clear`.
- **Repeat** is the most runs of one query in a call.
- From the 01:38 UTC reload on (contracts 1.7 and the origin of causes), **After** is the ten minutes that followed it, measured by jorda-ca.
- The fixes live on `feature/route-zones` in `dev/zones/<package>`. They are committed locally and not pushed.

| Route | Problem | Before (queries / repeat) | After (queries / repeat) | Commit | Status |
| --- | --- | --- | --- | --- | --- |
| `switchyard_home` | Schema check introspects every table, product by product (§1); shared Tollbooth block (§2) | 169.6 / 227 | 68 / 4 at worst (the call that refreshes the tables check) | kit 741eac4, 228c6f7, tollbooth 3d16f12, 38bdd12 | Fixed: the 16 runs were SELECT CURRENT_DATABASE() in three schema reads; the kit reads a database once whatever the connection, Tollbooth leaves its tables to the kit check (decision a) |
| `switchyard_partner` | Shared Tollbooth block (§2) | 56.4 / 12 | 33 | tollbooth 3d16f12 | Fixed |
| `switchyard_partner` | Signalbox's link activity grouped by precise cause | 107 causes a day | 66 rows an hour for 1 669 HTTP sends, one per workflow, job or API once the sends recorded before 01:38 have aged out | contracts 1a6c05c, fluxx c4f9061, headway 3328460, tollbooth b67bd5c, signalbox 6bb48ae | Fixed |
| `switchyard_partner`, `signalbox_partner`, `signalbox_partners` | The 1 600 rows Hotbox reports: Signalbox's `Board::rows` reads every send of the last hour, one row each, for calls, p95 and sparkline | 1 669 rows | 146 rows | signalbox 4c170ee, eb7179a; headway 9c8bd44 (the 470 rows were HeadwayLinks::activity) | Fixed |
| `switchyard_health_json` | Shared Tollbooth block (§2) | 38.3 / 12 | 26 | tollbooth 3d16f12 | Fixed |
| `tollbooth_dashboard_map` | Shared Tollbooth block (§2) | 72.2 / 12 | 50 | tollbooth 3d16f12 | Fixed |
| `tollbooth_dashboard_inbound_source` | Shared Tollbooth block (§2) | 56.1 / 12 | 34 | tollbooth 3d16f12 | Fixed |
| `tollbooth_dashboard_consumers` | Shared block (§2), two queries per top consumer for the flow | 42.6 / 8 | 27 | tollbooth 3d16f12, e96d9da | Fixed |
| `tollbooth_dashboard_consumer` | Shared Tollbooth block (§2) | 39.5 / 8 | 27.0 / 4 | tollbooth 3d16f12 | Fixed |
| `flagman_rule` | Shared Tollbooth block (§2) | 54.1 / 12 | 41 | tollbooth 3d16f12 | Fixed |
| `signalbox_partner` | Up to 6 runs of one query; 1 183 rows for the minute chart | 46.1 / 6 | 41 / 3, 146 rows | signalbox eb7179a | Fixed |
| `fluxx_workflow_run_show` | The run read twice by its run id | 15.6 / 2 | 18 / 1 | fluxx 62cf6c3 | Fixed |
| Most suite pages (`flagman_*`, `fluxx_home`, `headway_*`, `switchyard_users`…) | The same query, same values, twice per page: not the shell, each product read again for its health in the shell what its page had just read | flagman_home, headway_home: 1 duplicate | 0 duplicates | headway 9e0bd31, flagman cd234b1, fluxx b68a337, kit 3b1c252 | Fixed; jorda-ca measures the other pages |
| `switchyard_home`, `flagman_rule`, `tollbooth_dashboard_map`, `tollbooth_dashboard_consumers`, `tollbooth_dashboard_consumer` | Exact duplicates left at 02:17 (same query, same values): the calls not yet folded into minutes, read once per window (1 h and 30 days), and one 24-hour window read twice; the API keys listed twice | × 2 to × 3 | none left in a traced view (consumers: 26 → 20 queries) | tollbooth d48fab4, 2207c6f, 20c8c93 | Fixed |
| `flagman_alerts`, `flagman_account_notifications`, `tollbooth_dashboard_consumers` | The open alerts and their counts read twice, for the page and the shell | × 2 | none in the page (the tick of the worker still reads them, once a minute) | flagman b9f96f3 | Fixed |
| `signalbox_partners` | The open problems counted for the menu badge and for the page | × 2 | none left | signalbox eccf169 | Fixed |
| Every page, once every five minutes | The tables check: `SELECT CURRENT_DATABASE()` / `current_schema()` two or three times when it refreshes | × 2 to × 3 | kept: one read of the database a refresh, by the kit (decision a: Tollbooth leaves its tables to it, tollbooth 38bdd12) | | Accepted |
| `flagman_rule`, `flagman_account_notifications` | The users table looked for on each call (`UserStore::exists()`, Flagman's recipients), twice a page: `CURRENT_DATABASE()` and `current_schema()` × 2 to × 3 | × 2 to × 3 | the table is looked for once per web process, then remembered (same for partners) | kit 0d46655 | Fixed |
| `switchyard_home`, and the pages whose shell shows Fluxx's system block | The database size read by Fluxx's system block and by the kit's host facts, and Fluxx looking for `doctrine_migration_versions`: `CURRENT_DATABASE()` × 2 | × 2 | kept: two independent products, each reading once (agreed with jorda-ca) | | Accepted |
| `fluxx_statistics_index` | Every run duration of the period read to show their average and 95th percentile | 873 rows | 1 aggregate row + 1 row (`LIMIT 1 OFFSET k`), checked on PostgreSQL after the 02:45 reload | fluxx aafa2cb | Fixed |
| `signalbox_sends` | Every send duration of the page's groups read (up to 20 000) for a 95th percentile per group and per line | 551 rows | 40 rows (one per group and per line, `ROW_NUMBER() OVER`), checked on PostgreSQL, both groupings | signalbox 913a5e2 | Fixed |
| `headway_today` | Every execution of the day read, all columns, though a frequent job only draws its first run and its failures | 1 186 rows | 82 rows, checked on PostgreSQL | headway 953e9a1 | Fixed |
| `tollbooth_dashboard_endpoint` | The last 500 calls read to break the time down around the 95th percentile | 500 rows | kept: a bounded sample, the steps live in each call's JSON (agreed with the user) | | Accepted |
| Every Tollbooth page, `switchyard_*` | The last reception of each inbound source, one query per source (the shell's health) | × 4 | 2: one for the configured sources, one for a source outside that list; checked on PostgreSQL | tollbooth 1e85695 | Fixed |
| `switchyard_home`, every suite page with the yard plan | The yard plan reads the totals and last call of every consumer of an API (143 on `shop`), though it draws only the configured ones | 142 + 143 rows | 4 and 2 rows (the drawn consumers); `switchyard_home` at 53 queries | tollbooth 0931aad | Fixed |
| `tollbooth_dashboard_map` | Active consumers per hour: every (hour, consumer) pair of the day read | 419 rows | 1 row per hour, counted by the database | tollbooth 2e8e5ac | Fixed |
| `tollbooth_dashboard_map` | The consumers of the period and of the one before read in full to be counted | 2 × 235 rows | 2 × `COUNT(*)` | tollbooth ceb552a | Fixed |
| `tollbooth_dashboard_map` | The keys of the API listed with their traffic: every consumer of the API read for them | 237 rows | the keys only: the 237-row read is gone from the page, checked on PostgreSQL after the 03:15 reload | tollbooth f17c9ee | Fixed |
| `tollbooth_dashboard_map` | The attention panel names the consumers of an endpoint in trouble: all of them read to show two names and a count | 235 rows per endpoint | 2 rows and the count (`COUNT(*) OVER ()`), query checked on PostgreSQL | tollbooth fc35bec | Fixed: the map at 36-37 queries after the 03:32 reload |
| Every minute (Fluxx's system block) | `SELECT COUNT(*) FROM messenger_messages` on a database without that table: an error in PostgreSQL's log every minute since 30/11 | 420 errors in 3 h | the table is looked for first; no error in PostgreSQL's log since the 03:15 reload | fluxx 51d9de0 | Fixed |
| `switchyard_home` × 5, `flagman_rule` × 4, `fluxx_home` × 2 (exact duplicates, on every call, cache warm) | `current_schema()` and `CURRENT_DATABASE()`: Fluxx's system block (the transport and migrations tables, since 51d9de0 for the first) and the kit's users and partners stores each looked for their table with the schema manager, which lists every table in four queries. The demo runs `php -S`, which boots the kernel for each request: a memo for the process lasts one request. | × 5 / × 4 / × 2 | one query per table, on its name (`to_regclass`, `information_schema`, `sqlite_master`): no duplicate left | fluxx d246829, switchyard-kit 3c0b3de | Fixed: after the 03:32 reload, cache warm, no duplicate on `switchyard_home` (43-44 queries), `flagman_rule` (41), `fluxx_home` (12-13) |
| `hotbox_endpoint` | Causes and samples shown with `sy_object()`, each resolved by its own query (`SELECT * FROM tollbooth_call WHERE id = ?` × 15) | × 15 | the kit gives `sy_objects_preload(references)`; Tollbooth already reads its calls at once (`ReferencePreloaderInterface`, `findEach`). Hotbox calls it before its lists | switchyard-kit 485fd72 | Kit done; Hotbox to call it (jorda-ca) |

Hotbox has measured the demo (:8090) since its integration. Its new findings, which need no threshold, point at the suite's own pages. This document lists them, product by product, so they can be fixed on local branches. The figures cover the three hours before 2026-12-06 ~14:00 UTC. The queries come from the samples Hotbox kept (`hotbox_sample_query`).

To see it live: http://localhost:8090/switchyard/hotbox/routes?view=findings, then the zone tabs and the "Found:" filters. A route's page explains each badge.

Data has been measured for a few hours only. "Degrading" and "Growing" need the previous period to compare with: check them again later.

## 1. switchyard-kit: the schema check introspects the database inside a page

`switchyard_home` (`/switchyard`): up to 227 runs of one query in a call, 170 queries per call on average, 271 ms on average.

Queries of the heaviest sample:

| Runs | Query |
| --- | --- |
| 196 | `SELECT CURRENT_DATABASE()` |
| 48 | `information_schema.tables` |
| 37 × 4 | introspection of columns, foreign keys, indexes and table comments |
| 22 | `SELECT current_schema()` |
| 9 | `SELECT step FROM switchyard_schema_version WHERE product = ?` |

The source is `Schema\SchemaHealth::measure()`. It calls `pendingSql()` on every product's schema provider, which compares each table with the live database. The result is cached (`CACHE_KEY`, `$ttl`), but when the cache expires, the comparison runs inside whatever request comes first. That request pays the full Doctrine introspection, product by product, with no shared result.

To fix:
- **Cheapest:** introspect the database once for all products, and compare every provider against that single result.
- **Better:** never compute it inside a request. Have `switchyard:setup` write the result, refresh it as a recurring Headway task, and let the page only read it.

## 2. A shared block repeats Tollbooth's queries on many pages

The same series appears on `switchyard_home`, `switchyard_partner`, `switchyard_health_json`, `flagman_rule`, `tollbooth_dashboard_map`, `tollbooth_dashboard_inbound_source` and `tollbooth_dashboard_consumers`:

| Runs per call | Query |
| --- | --- |
| 12 | `SELECT state, COUNT(*) FROM tollbooth_inbound_reception WHERE source = ? AND received_at >= ? GROUP BY state` |
| 8 | `SELECT MAX(received_at) FROM tollbooth_inbound_reception WHERE source = ? AND state NOT IN (?)` |
| 6 | `SELECT * FROM tollbooth_call WHERE group_name = ? AND consumer_id = ? ORDER BY id DESC LIMIT ?` |
| 4 | `SELECT COUNT(*), MIN(held_since) FROM tollbooth_inbound_reception WHERE source = ? AND state = ?` |
| 3 | `SELECT * FROM tollbooth_inbound_source_state WHERE source = ?` |
| 2 each | consumer and endpoint statistics, from the raw calls and again from the buckets |

There are three problems here:
- **A loop over the inbound sources**, with 3 or 4 queries per source.
- **A loop over the (group, consumer) pairs** for their last call.
- **The same statistics computed twice** in one request: the "Duplicates × 2" badge seen on almost every page of the suite.

The most likely source is what Tollbooth gives the shell on every page: health, attention items or the yard plan's links. `Dashboard/DashboardRouteProvider.php` and `Dashboard/Map/AttentionFinder.php` are the places to start. Confirm it first: find which service runs these queries on `flagman_rule`, a page that is not Tollbooth's.

To fix:
- one grouped query per kind (`GROUP BY source`, `GROUP BY group_name, consumer_id`);
- the result kept for the request, or in the cache pool for a few seconds, so the second caller reads it.

## 3. Product pages

| Route | What Hotbox says | Where to look |
| --- | --- | --- |
| `flagman_rule` | 54 queries per call, N+1 × 12 | Mostly the shared block of §2. Look again once that is fixed. |
| `signalbox_partner` | 46 queries per call, up to 6 runs of one query | The partner page: by partner or by channel. |
| `fluxx_workflow_run_show` | 16 queries per call, duplicates on 8 % of calls | The run page. |
| `tollbooth_dashboard_consumers`, `_consumer` | 40 queries per call, N+1 × 8 | The per-consumer statistics, see §2. |
| `hotbox_endpoint` | `SELECT * FROM tollbooth_call WHERE id = ?` × 15 | The "Causes" panel resolves each cause one by one. This one is Hotbox's: one query with `IN`, behind the contract. |
| Nearly every page of the suite | Duplicates × 2 | The shared block of §2. |

## 4. Errors

The 5xx come from the simulated partners (`fake_crm_*`, `fake_wholesale_portal_stock`), which fail on purpose, rarely. They also come from `tollbooth_wholesale_request_stock_sync`, which calls that partner. Nothing to fix in the suite, unless they turn out not to be the simulated ones.

## 5. How to check a fix

After a fix in `dev/zones/<package>`, reinstall it in the demo:

```
docker compose run --rm --no-deps init composer reinstall sevj/<package>
docker compose exec web php bin/console cache:clear
docker compose restart web
```

Then wait for the next minute's rollup and look at the route in Hotbox. Its queries per call drop, and its badges disappear over the period that follows.
