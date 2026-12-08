# Hotbox — design

Status: draft, 2026-12-05. Hotbox measures how the **host application** behaves under load: response
times, memory and SQL of every route, with sampled details of the calls worth looking at. Product id
`hotbox`, Composer name `sevj/hotbox`, namespace `Hotbox\` (section 13).

Read with [suite.md](suite.md) (kit, extension points, conventions), [flagman.md](flagman.md)
(signals) and [links.md](links.md).

## 1. Why

The Symfony profiler answers "why is this request slow?" on a developer's machine. In production,
nobody knows which routes got slower since last week, which ones run 300 queries, or which ones eat
memory until a customer complains. Hosted APM tools (Blackfire, Tideways, New Relic, Sentry
Performance) answer it, but they are paid services that take the data out of the application.

Hotbox answers it **inside the application**, always on, with no external service: which routes are
hot, why (SQL, memory, plain time), and since when. It is a lighter cousin of a profiler: it does
not trace PHP functions.

## 2. What is measured: the host, not the suite

Hotbox measures the **host application's own code**: its routes and controllers, and the SQL they
run. Two kinds of requests are left out by default, each with its own switch (decided with the user
on 2026-12-05, section 12):

- **the suite's pages** (`ignore.suite`): the kit's pages and every product's screens
  (`/switchyard/*`). A test or demo application turns the switch off to measure them too;
- **API calls another product already records** (`ignore.api_calls`): a request for which a
  `CurrentCauseProviderInterface` answers, such as a Tollbooth API call, is measured by that
  product. Hotbox does not measure it twice, and depends on no product to tell.

The Symfony profiler and web debug toolbar routes are always left out.

When other products are installed they add context, never scope: a sample served through Tollbooth
carries the API call that caused it (section 5.3), so "this consumer's calls are slow" is one click
away. Those are bonuses: Hotbox alone, in a Symfony application with nothing else from the suite,
is complete.

## 3. Scope

**V1** (decided with the user on 2026-12-05):

1. **HTTP requests**: every main request of the host, per route.
2. **SQL through Doctrine DBAL**: number of queries and SQL time per request, and the repetitions
   that reveal an N+1.
3. **Aggregates for every request**, plus **detailed samples** of a fraction of them and of every
   request worth looking at (section 6).
4. **Thresholds per route** feeding the suite's health and Flagman's signals (section 8).
5. **Screens**: overview, routes, route detail, sample detail (section 10).

**Later**: outgoing HTTP calls (HttpClient), Messenger handlers and console commands, measured like
routes; comparison with an earlier period on every screen; deploy markers.

**Non-goals**:

- not a profiler: no PHP call stacks, no function timings, no flame graphs;
- not a log or error tracker: a 500 is counted and sampled, its exception message is not stored;
- **no values from the host's data**: SQL is kept without its parameters, URLs without their query
  string, no user identity (section 7);
- one application at a time, like every Switchyard product: no aggregation across applications.

## 4. Model

- **Endpoint**: what is measured, one per route and HTTP method (`GET app_order_show`). Requests
  without a route (404 before routing) are grouped in one `(unmatched)` endpoint.
- **Hit**: the measures of one request: start, endpoint, wall time, peak memory, status code, SQL
  count, SQL time, highest repetition count of one normalized query.
- **Bucket**: the aggregate of an endpoint over a minute or an hour: count, errors (5xx), a latency
  histogram (section 5.4), sum and max of memory, SQL count and SQL time, N+1 count.
- **Sample**: one request kept in detail: the hit plus its SQL timeline (section 6).

## 5. Collection

### 5.1 Request

- A `kernel.request` listener (main request only, high priority) starts a clock (`hrtime`) and
  resets the per-request state. Sub-requests are part of their main request.
- `kernel.terminate` closes the measure: wall time until the response was built, peak memory
  (`memory_get_peak_usage(true)`), status, endpoint. Under PHP-FPM, `kernel.terminate` runs after
  the response is sent, so writing costs the visitor nothing; the docs say so, and say that other
  runtimes pay for the write in the response time.
- Long-running runtimes (FrankenPHP worker mode, RoadRunner): the per-request state implements
  `ResetInterface`; peak memory is measured relatively to the start of the request
  (`memory_reset_peak_usage()`), else the first request's peak would stick forever.

### 5.2 SQL

- A **DBAL middleware** on the connections the host chooses (default: all) wraps the driver and
  records, for each query, its normalized text, start offset and duration. Normalization replaces
  every literal left in the SQL text (numbers, quoted strings, `IN (...)` lists) by `?`, so two
  queries that differ only by their values are the same query, and no value is ever kept.
- **N+1**: a request where one normalized query runs at least `n_plus_one_threshold` times (default
  10) is flagged; the count and the query are kept.
- Hotbox's own writes (section 7) never count: the middleware ignores them.

### 5.3 Cause

When a provider of `Switchyard\Contracts\Correlation\CurrentCauseProviderInterface` answers during
the request (Tollbooth: the API call being served), the sample keeps that `ObjectReference` and the
route detail can group by it. Nothing else is read from other products.

### 5.4 Percentiles

Percentiles must merge across minutes and routes, so buckets store a **latency histogram** with
fixed bounds (log scale, about 1.25× per step, from 1 ms to 60 s: around 50 counters). p50, p95
and p99 are read from the histogram, exact to one step; a bucket of a minute and a bucket of an hour
add up counter by counter. The bounds are part of the storage format: changing them is a
conversion step (`UpgradeStep`).

## 6. Samples

A request is kept in detail when:

- it is drawn at random (`sample_rate`, default 1 %);
- **or** it is slow: above its endpoint's p95 threshold (section 8), or above `slow_threshold`
  (default 1 s) when there is none;
- **or** it is an N+1 (section 5.2), a 5xx, or above the memory threshold.

To keep a storm from filling the tables, at most `samples_per_minute` (default 5) samples are kept
per endpoint and per minute, and `samples_per_minute_total` (default 100) for the application; the
reason a sample was kept is stored with it.

A sample holds: endpoint, method, status, time, wall time, peak memory, cause (5.3), the reason it
was kept, and its **SQL timeline**: each query's normalized text (cut at 2 KB), start offset and
duration, in order, capped at 500 queries (the overflow is counted, not stored).

## 7. Storage

- Tables in the host's database through Doctrine DBAL, with the suite's options (`connection`,
  `table_prefix`) and installed by `switchyard:setup` (kit `SchemaProviderInterface`, see
  docs/storage.md): `hotbox_hit`, `hotbox_minute`, `hotbox_hour`, `hotbox_sample`,
  `hotbox_sample_query`.
- **Write path**: one `INSERT` into `hotbox_hit` per request at `kernel.terminate`, plus the sample
  rows when one is kept. Writing never breaks the host: any failure is caught, counted and dropped
  (section 9).
- **Rollup** (`hotbox:rollup`, every minute): folds the hits of finished minutes into
  `hotbox_minute`, deletes them, and folds finished hours into `hotbox_hour`. Registered with
  Headway through `RecurringTaskProviderInterface` when it is installed, else run by cron.
- **Retention** (decided 2026-12-05, configurable): samples **48 hours**, minute buckets **7 days**,
  hour buckets **90 days**. Hits live only until their minute is rolled up. Pruning runs with the
  rollup.
- **What is never stored** (decided 2026-12-05): SQL parameters or literals, query strings, request
  or response bodies, headers, cookies, user identity, exception messages. The route name and method
  identify the endpoint; the path itself is not kept.

## 8. Thresholds

- **Global defaults** in configuration: p95 warning 1 s / critical 3 s; SQL per request warning 50;
  N+1 warning; peak memory warning at 50 % of `memory_limit`.
- **Per route**, declared in code next to the controller, following the suite's rule that the code
  declares: `#[Hotbox\Threshold(p95: 300, queries: 20)]` on the controller or action, or in
  configuration by route name for routes the host does not own. `#[Hotbox\Ignore]` (or a list of
  route patterns) excludes a route.
- **Evaluation** over a sliding window (default 15 minutes) and only with enough traffic (default
  at least 20 hits in the window), so one slow request at night does not turn the health red.
- **Outputs**:
  - **health** (kit `HealthCheckProviderInterface`): an endpoint over its critical threshold makes
    Hotbox critical, over a warning makes it warning, with the endpoints listed in the details;
  - **signals** (contracts `SignalStateProviderInterface` and `AlertTypeProviderInterface`): state
    types with a measure, `hotbox.endpoint.latency` (p95), `hotbox.endpoint.queries`,
    `hotbox.endpoint.memory`, and the plain state `hotbox.endpoint.n_plus_one`, the endpoint as
    subject. Flagman, when installed, alerts on them with its own rules;
  - **attention** (kit `AttentionProviderInterface`): the hottest endpoints on the suite's general
    page.

## 9. Overhead and who watches the watcher

- **Budget**: under 0.5 ms and under 100 KB of memory per request outside sampled ones, measured by
  a benchmark test in the package's CI on a request running 50 queries. A release that breaks the
  budget does not ship.
- Health checks of Hotbox itself: the rollup has not run for 5 minutes (critical); writes dropped in
  the last hour (warning, with the count); hits waiting for rollup above a limit (warning).
- A kill switch: `hotbox.enabled` (env), so an operator can turn it off without a deploy.

## 10. Screens

Built on the kit and switchyard-ui (`sy-*` classes, `sy_sparkline`, `sy-chart`, `sy-bars`); every
visible string in English and French. Permissions: `hotbox.view`, `hotbox.admin` (purge data). A
period picker on every screen: last hour, 24 hours, 7 days (minute buckets), 30 and 90 days (hour
buckets).

- **Overview**: requests per minute, p95, error rate and peak memory over the period; the endpoints
  above a threshold; the hottest endpoints (most total time: count × average); recent N+1.
- **Endpoints**: sortable table: calls, p50 / p95 / p99, average SQL count and SQL time, max memory,
  errors, a sparkline of p95 and its trend against the previous period of the same length.
- **Endpoint detail**: latency percentiles, throughput, SQL and memory over time; its threshold and
  where it comes from (attribute, configuration, default); its slowest samples; its N+1 queries;
  its causes when other products gave some.
- **Sample detail**: the request's time line with the SQL timeline on it, repetitions grouped ("this
  query ran 84 times, 412 ms in total"), memory, status, why it was kept, its cause with a link.

## 11. Links

Hotbox observes the host; it carries nothing between products and declares no `Link`.
`switchyard:links:check --strict` stays green with it installed.

## 12. Configuration (sketch)

```yaml
hotbox:
    enabled: '%env(bool:HOTBOX_ENABLED)%'
    connection: default
    table_prefix: ''
    sample_rate: 0.01
    slow_threshold: 1000          # ms
    n_plus_one_threshold: 10
    samples_per_minute: 5
    samples_per_minute_total: 100
    retention: { samples: 48h, minutes: 7d, hours: 90d }
    thresholds:
        default: { p95_warning: 1000, p95_critical: 3000, queries_warning: 50, memory_warning: 50% }
        routes:
            app_export_csv: { p95_warning: 10000 }
    ignore:
        suite: true                   # the suite's pages, /switchyard/*
        api_calls: true               # requests a suite product already records (Tollbooth API calls)
        routes: []                    # route name patterns; _profiler and _wdt are always ignored
    connections: ~                    # DBAL connections to watch, all by default
```

## 13. Name

**Hotbox**, chosen on 2026-12-05: the trackside detector that spots overheating axle boxes as
trains roll past, before the axle breaks. Hotbox spots the routes that run hot before the
application breaks. It completes the metaphor: Fluxx routes the flows, Tollbooth guards the gate,
Headway keeps the timetable, Signalbox controls the departures, Flagman raises the alarm, Hotbox
watches the axles.

Constraints: one lower-case word usable as a prefix (suite.md 4.2), no clash with Symfony vocabulary
("profiler", "stopwatch" are Symfony's). **Homonyms to check before creating the repository**
(Packagist `sevj/hotbox`, GitHub, other PHP packages). Other candidate: Dynamometer (the car that
measures a train's performance), longer.

## 14. Open questions

Settled with the user on 2026-12-05:

- **Thresholds from the screens**: no, attribute and configuration only in V1.
- **Histogram bounds**: about 50 log-scale counters, stored sparse (only the non-zero ones).
- **Write path**: one `INSERT` per request; counting in APCu stays a later option for a host with
  heavy traffic.
- **Endpoint key**: route + method. Tollbooth API calls are not measured by default (section 2).

## 15. First steps

1. Measures and storage: request listener, DBAL middleware with normalization, `hotbox_hit`,
   rollup and pruning, the overhead benchmark. Checked in a sandbox Symfony application.
2. Samples with their SQL timeline, N+1 detection.
3. Thresholds (attribute, configuration), health, signals, attention.
4. The four screens, from the validated mockup.
