# Trackwalker — design

Status: draft, 2026-12-11. Trackwalker checks the **host application's security**: whether its
dependencies carry known vulnerabilities or have fallen behind, and, in development only, whether its
pages resist the usual attacks. Product id `trackwalker`, Composer names `sevj/trackwalker` and
`sevj/trackwalker-probe`, namespaces `Trackwalker\` and `Trackwalker\Probe\` (section 14).

Read with [suite.md](suite.md) (kit, extension points, conventions), [flagman.md](flagman.md)
(signals), [headway.md](headway.md) (recurring tasks) and [docs/storage.md](../storage.md).

## 1. Why

A Symfony application learns about a vulnerable dependency when someone runs `composer audit` by
hand, and about a missing access check or an injectable parameter when a pentest finds it, months
later, or when an attacker does. Hosted scanners (Snyk, Dependabot, commercial DAST) answer part of
it, but they live outside the application: they do not know which version is actually deployed, nor
its routes, its firewalls and its roles.

Trackwalker answers it **inside the application**, with no external service besides the public
advisory databases:

- **in production**, every day: what is installed, what is vulnerable, what is behind, whether PHP
  and Symfony are still supported;
- **in development**, on demand: a campaign that walks every route as every role and tries the
  usual attacks, with the application's own kernel, so it sees what an outside scanner cannot (the SQL
  a request ran, the rows it wrote) and leaves the development database as it was.

It is generic (decided with the user on 2026-12-11): nothing in it knows a given host. What a host
can add (test users, sample values, routes to leave out) is configuration, never required.

## 2. Two packages (decided 2026-12-11)

| Package | Installed with | Runs in | Holds |
|---|---|---|---|
| `sevj/trackwalker` | `require` | every environment, prod included | the product: dependency audit, findings, screens, health, signals, digest, CLI |
| `sevj/trackwalker-probe` | `require-dev` | `dev` and `test` only | the attack engine: route walker, identities, checks, payloads, isolation |

- **The attack code never reaches production.** `composer install --no-dev` leaves the probe out of
  the image; a configuration mistake has nothing to turn on. A single package with a prod guard was
  considered and rejected: the payloads and the "log in as anyone" code would still ship.
- The probe requires `sevj/trackwalker` and adds to it: its campaigns, checks and screens appear in
  Trackwalker's back office when it is installed. Without it, Trackwalker shows the dependency audit
  only and says how to add the probe.
- Both packages share one **finding** model (section 4), so one screen lists an advisory and an
  injectable parameter the same way.
- The probe registers its bundle for `dev` and `test` in `bundles.php` (Flex recipe), **and** refuses
  to run when `kernel.environment` is `prod` or `kernel.debug` is false, **and** only ever sends
  requests into the application's own kernel (section 6.2). Three guards, each enough on its own.

## 3. Scope

**V1**:

1. **Dependency audit** (section 5): Composer packages actually installed, importmap and npm
   packages, PHP and Symfony support; known advisories, available updates, abandoned packages.
2. **Probe campaigns** (section 6): route inventory, access matrix per identity, CSRF, injections
   (SQL, XSS, template), open redirects, insecure cookies and missing security headers, IDOR between
   two users.
3. **Findings** with states, acceptance and a shared baseline (section 7).
4. **Outputs**: health, Flagman signals, digest section, attention items, CLI exit codes for CI
   (section 8).
5. **Screens**: overview, dependencies, campaigns, campaign detail, finding detail (section 10).

**Later**: import of an external scanner's report (OWASP ZAP JSON) into the same findings; an HTTP
mode against a local base URL for what only the web server shows (TLS, server banners, files served
outside Symfony); Docker image scanning through Trivy's report; mass assignment and path traversal
checks; comparison between two campaigns.

**Non-goals**:

- **not a pentest**: it finds the usual, mechanical mistakes. Business logic flaws, chained attacks
  and anything that needs judgment stay with a human tester;
- **never pointed at another application or a remote host**: the probe attacks its own kernel only;
- no exploitation: a finding proves a weakness (a marker reached the SQL text unescaped), it never
  extracts data with it;
- one application at a time, like every Switchyard product.

## 4. Model

- **Scan**: one run of one kind, `audit` or `probe`: start, end, status (`running`, `completed`,
  `incomplete`, `failed`), what it covered (packages, routes, identities, checks), counts by
  severity. A scan that could not reach a source is `incomplete`, never `completed` (section 5.3).
- **Package**: one dependency seen by an audit: ecosystem (`composer`, `importmap`, `npm`,
  `platform`), name, installed version, direct or transitive, dev or not, latest version, abandoned
  (and its replacement), source of the information.
- **Finding**: one weakness: source (`audit` or `probe`), check (`advisory`, `abandoned`,
  `outdated`, `eol`, `csrf`, `sql_injection`…), severity (`critical`, `high`, `medium`, `low`,
  `info`), subject (a package and version, or a route, method, parameter and identity), title,
  evidence (section 6.7), remediation, references (CVE, GHSA, CWE), first seen, last seen, state.
- **Fingerprint**: a stable hash of check + subject (never of the evidence), so the same weakness
  found by the next scan is the same finding, and its state (accepted, false positive) carries over.

## 5. Dependency audit (`sevj/trackwalker`)

### 5.1 Inventory

- **Composer**: what is installed, from `Composer\InstalledVersions` (the `vendor/composer/installed.php`
  the autoloader reads), not from `composer.lock`. In production that is exactly what was deployed,
  dev packages excluded; in development it includes them, marked as dev.
- **importmap**: the entries of `importmap.php` with their pinned versions, when symfony/asset-mapper
  is installed.
- **npm**: `package-lock.json` when it is present in the project directory (often development only).
- **platform**: PHP's version, Symfony's (`Kernel::VERSION`), and the loaded PHP extensions with
  their versions, for the record.
- Packages that do not come from Packagist (a `vcs` repository, like the suite's own) are **checked
  through their repository** (decided 2026-12-11, section 5.2): their source URL comes from
  `vendor/composer/installed.json`. A `path` package, or one whose host is not supported or gave no
  answer, is listed as **not checked**, with the reason; the screen never shows it as clean.

### 5.2 Sources

| Question | Source |
|---|---|
| Composer advisories | Packagist's security advisories API (GitHub Advisory Database and FriendsOfPHP), the one `composer audit` uses, batched |
| Composer latest version, abandoned | Packagist's package metadata (`p2`) |
| importmap and npm advisories | npm's bulk advisories endpoint, the one `importmap:audit` uses |
| importmap and npm latest version | npm registry metadata |
| `vcs` packages: latest version | the repository's tags through its host's API (GitHub, GitLab, self-hosted GitLab included), the highest tag that parses as a version |
| `vcs` packages: advisories | the repository's own published security advisories (GitHub repository advisories), when the host has them |
| PHP support | php.net's `releases/states.php` (JSON): per branch, `active_support_end` and `security_support_end` |
| Symfony support | symfony.com's `releases/<branch>.json`: `eom` (end of maintenance) and `eol`, month and year only, read as the last day of the month |
| fallback for both | endoflife.date's API (`/api/v1/products/php/`, `/api/v1/products/symfony/`): `eoasFrom` and `eolFrom`, full dates |

Support sources (checked 2026-12-11): the projects' own files first, endoflife.date when one does not
answer or cannot be read. The last good answer is cached; a source whose shape changed leaves the
dates as they were and makes the audit `incomplete`, as an unreachable one does. symfony.com's
`releases.json` lists the maintained branches but carries no dates, so it is not used.
Matching an advisory to an installed version uses `composer/semver` for Composer constraints; npm's
bulk endpoint already answers for the versions it is given.

### 5.3 Calls out

- A product never depends on another one (suite.md 4.2), so Trackwalker calls through an
  `HttpClientInterface` service the host chooses (`trackwalker.http_client`, default `http_client`).
  A host that runs Signalbox points it at a partner client and gets the quotas, the log and the
  links; gproject will.
- Repository hosts take a token per host (`audit.repositories`), read from the environment: needed
  for private repositories, and it raises GitHub's rate limit for public ones. The token only needs
  read access to tags and advisories. Without one, public repositories are still read, within the
  anonymous rate limit.
- One call per batch of packages, a timeout per call, metadata cached for a day (Packagist's and
  npm's latest versions do not need fresher).
- A source that does not answer makes the scan `incomplete`: the packages it should have covered keep
  their previous result, marked with the date it comes from. An unreachable source never turns
  findings into "fixed".

### 5.4 Severity

| Finding | Severity |
|---|---|
| advisory | the advisory's own (critical, high, medium, low); unknown → medium |
| PHP or Symfony branch past its end of life (no security fixes) | high |
| PHP or Symfony branch past its active support, or end of life within 90 days | low |
| abandoned package | low (medium when it also has an advisory, which is then the advisory's) |
| a newer major / minor / patch release | info, grouped per package, never one finding per version; a major behind stays info (decided 2026-12-11) |

Info findings stay out of the overview's counts and list: they are read on the dependencies screen
(decided 2026-12-11).

Dev packages get the same severity, shown as dev, and can be left out of health and signals
(`audit.include_dev`, off by default in prod since they are not installed there).

### 5.5 When it runs

- `trackwalker:audit` runs it. Registered with Headway through `RecurringTaskProviderInterface`
  (daily, default 06:00 in the host's timezone) when Headway is installed, else run by cron.
- An operator can also run it from the overview, in production too (decided 2026-12-11), for when an
  advisory has just been published.
- Also after a deploy, when the installed versions changed since the last audit: a cheap check at the
  first request or command (hash of `installed.php`) queues an audit instead of waiting for the next
  day.
- In CI: `trackwalker:audit --fail-on=high --format=json` exits non-zero when a finding at or above
  the level is open and not accepted. No database needed in this mode (`--no-store`).

### 5.6 What to do about it

Every dependency finding carries its remediation: the version that fixes it, the command
(`composer update vendor/package --with-dependencies`, `bin/console importmap:update name`), and
whether that update crosses a major version. When nothing fixes it yet, it says so.

## 6. Probe campaigns (`sevj/trackwalker-probe`, development only)

### 6.1 Campaign

A campaign is a probe scan: chosen checks, identities, routes (all by default), and a budget (request
count and duration). It is started from the screen or with `trackwalker:probe`, and runs in a console
process (the command, or a Messenger worker when the screen starts it), never inside a web request.

### 6.2 Requests go through the kernel

- The probe boots a second instance of the application's kernel class (same environment, same
  compiled container, a fresh instance so its services do not share state with the command's) and
  hands it `Request` objects, as `KernelBrowser` does, resetting services between requests. A kernel
  whose constructor is not `(string $environment, bool $debug)` gives a factory
  (`kernel_factory`). Checked on gproject (2026-12-11): a standard `MicroKernelTrait` kernel, nothing
  to declare. No socket, no web server, no
  remote host: the probe cannot be aimed anywhere else.
- Seeing the application from inside gives it what an outside scanner lacks: the whole route
  collection, the security configuration, the SQL each request ran and the rows it wrote. The checks
  below rely on it.
- What only the web server produces (TLS, `Server` banners, files served outside Symfony such as a
  forgotten `/.env`) is out of reach in V1; the later HTTP mode covers it (section 3).

### 6.3 Isolation

The probe attacks a development application whose data the developer wants to keep. During a
campaign, and only then:

- **database**: each probe request runs in a transaction rolled back after it (a DBAL middleware on
  the host's connections, as dama/doctrine-test-bundle does); nested transactions become savepoints;
- **Messenger**: dispatched messages are kept in memory and counted, never sent to a transport;
- **mailer and notifier**: messages are dropped and counted;
- **HTTP client**: outgoing calls are refused with a recorded attempt (an attack that makes the
  application call outside is itself worth a finding);
- these switches are decorators the probe registers in `dev` and `test`; they do nothing outside a
  campaign.

What it cannot undo: files written by the application, cache pools, Redis or other stores used
directly, sessions in an external store, other database connections. Routes known to do such things
are left out by configuration (`exclude`), and the campaign screen lists what a campaign could not
isolate (writes outside DBAL that it saw, such as cache pool saves).

Always left out: the profiler and web debug toolbar, logout routes (they would end the identity's
session), and the suite's own pages unless `include_suite` is set.

### 6.4 Route inventory and values

- Every route of the router, with its methods. A route parameter gets a value from, in order: the
  host's `SampleValueProviderInterface` (optional), the values seen in links and forms while walking
  (an id met in `/orders/42` is reused for `{id}`), the route's defaults, and a value generated from
  its requirement (`\d+` → `1`).
- The walk starts from the home page and the routes without parameters, follows links and reads forms
  (fields, hidden fields, CSRF field name) for each identity.
- A route that never got a value is reported in the campaign as **not reached**, never as safe.

### 6.5 Identities

- `anonymous` always.
- Others from configuration: a name, a user identifier loaded through the firewall's user provider,
  and the firewall: the probe logs it in the way `KernelBrowser::loginUser()` does. No password, no
  login form.
- A **stateless** firewall has no session to log into: the identity gives the headers its
  authenticator reads instead (`headers: { Authorization: 'Bearer %env(…)%' }`), and the probe sends
  them on that firewall's routes. gproject needs both: `main` through its user provider (it has
  `loadUserByIdentifier`), the companion API's `qrt_api` firewall through a personal token.
- Two users of the same role (`identities.<name>.peer`) are needed for the IDOR check; without them
  that check is skipped and the campaign says why.

### 6.6 Checks (V1)

Each check is a tagged service implementing `ProbeCheckInterface` (name, applicable routes, run). A
host can add its own, the suite's rule that the code declares.

| Check | How | Severity |
|---|---|---|
| `access` | every route × every identity; the **access matrix** (status per cell) is the campaign's main result; a route that answers 2xx to `anonymous` while the firewall's access map or an `#[IsGranted]` says otherwise is a finding; the rest of the matrix is compared to the baseline (section 7) | high |
| `access_writes` | an identity's request to a route it should not use **wrote rows** (seen by the DBAL middleware), whatever the status code | critical |
| `csrf` | a `POST`, `PUT`, `PATCH` or `DELETE` sent with a valid session but no CSRF token (or a wrong one) that wrote rows | high |
| `sql_injection` | a marker sent in a query, route or form parameter reaches the **text** of an executed SQL statement instead of its parameters, or makes the driver report a syntax error | critical |
| `xss` | a marker with HTML special characters comes back unescaped in an HTML response | high |
| `template_injection` | an expression marker (`{{7*7}}` with a random operand) comes back evaluated | critical |
| `open_redirect` | a URL parameter sent as an external address comes back as the `Location` of a redirect | medium |
| `idor` | an object id met while walking as one user, replayed as the peer user, answers 2xx with the same content | medium (needs review) |
| `cookies` | session and remember-me cookies without `HttpOnly`, `SameSite`, or `Secure` when the request is HTTPS | medium |
| `headers` | HTML responses without `Content-Security-Policy`, `X-Content-Type-Options`, `Referrer-Policy`, or a frame policy | low |
| `errors` | a request that ends in a 500 is listed (it may hide a weakness); not a finding by itself | info |

Markers are random per campaign and per parameter, so a hit names the parameter that caused it. The
SQL check never sends destructive payloads: seeing the marker in the SQL text proves the injection.

### 6.7 Evidence

A probe finding keeps what reproduces it: identity, method, path, the parameter and payload, the
response status and an excerpt around the marker, the SQL statement that carried it (cut at 2 KB),
and a ready-to-run reproduction (an HTTP request snippet). Cookies, tokens and `Authorization`
headers are never stored; the identity's name stands for them.

## 7. Findings, states and the baseline

- States: `open`, `fixed` (not found by the last complete scan of its kind that covered its subject),
  `accepted` (a reason and an expiry date, required, at most 90 days; back to `open` when it expires,
  or when a newer advisory hits the same package),
  `false_positive` (a reason). Accepting or marking false positive is a confirm-level action with a
  reason (suite.md 2.6).
- **Where states live** (decided 2026-12-11, as in the rest of the suite): in the database when there
  is one, set from the screens. Without a database, Trackwalker works like Tollbooth without one
  (storage.md): the audit runs from the CLI and the health, nothing is kept between runs, and
  accepted findings come from configuration (`trackwalker.accepted`: fingerprint or advisory id,
  reason, expiry).
- **Audit findings** concern one deployed application: their states are that deployment's.
- **Probe findings** concern code that every developer runs. Their states and the expected access
  matrix are kept in the development database like the rest, and can be **exported to a baseline
  file** committed with the project (`trackwalker:probe --update-baseline`, like PHPStan's baseline)
  so a teammate's campaign starts from the same expectations; a campaign imports the file when its
  database has no state yet for a finding. Accepting a probe finding is two steps (decided
  2026-12-11): the screen writes it to the database, "Update the baseline" writes the file.
- A probe finding whose subject was not reached by a campaign (route not reached, check skipped)
  keeps its state; only a campaign that covered it can mark it fixed.

## 8. Outputs

- **Health** (kit `HealthCheckProviderInterface`, prod and dev): an open critical advisory or an
  end-of-life branch makes Trackwalker critical; an open high one makes it warning; no complete audit
  for 48 hours makes it warning. Probe findings do not change the health: they are a development
  tool's results.
- **Signals** (contracts `SignalStateProviderInterface`, `AlertTypeProviderInterface`), from the audit
  only: `trackwalker.advisory` (subject: the package, measure: the highest severity) and
  `trackwalker.eol` (subject: PHP or Symfony). Flagman, when installed, alerts on them with its rules.
- **Digest**: a section listing new advisories since the last digest, still-open critical and high
  ones, and the support dates coming up.
- **Attention** (kit `AttentionProviderInterface`): open critical and high advisories.
- **CLI**: `--fail-on=<severity>` on both commands, for CI; `--format=json` for other tools.

## 9. Storage

- Tables in the host's database through Doctrine DBAL, with the suite's options (`connection`,
  `table_prefix`), installed by `switchyard:setup` (kit `SchemaProviderInterface`):
  `trackwalker_scan`, `trackwalker_package` (inventory per audit scan), `trackwalker_finding`,
  `trackwalker_finding_scan` (which scans saw which finding), and, from the probe,
  `trackwalker_probe_cell` (the access matrix) and `trackwalker_evidence`. The probe declares its two
  tables through its own schema provider, so a production database never has them.
- The probe writes its results through a connection that is not wrapped in the rollback (section
  6.3), after each request's transaction is closed.
- **Retention** (configurable): audit scans and their inventory 90 days; fixed findings 90 days after
  they were fixed; open, accepted and false positive findings as long as they last; probe campaigns
  the last 20.
- **Never stored**: response bodies beyond the evidence excerpt, cookies, tokens, passwords,
  `Authorization` headers, environment values.

## 10. Screens

Drawn in [trackwalker-screens.html](trackwalker-screens.html) (six screens, demo data from the sample shop), to be reviewed before coding.

Built on the kit and switchyard-ui (`sy-*` classes, tones, never colours); every string in English
and French. Roles: `ROLE_TRACKWALKER_VIEWER`, `ROLE_TRACKWALKER_OPERATOR` (accept a finding, start an
audit or a campaign), plus `ROLE_SWITCHYARD_ADMIN`.

Menu (decided 2026-12-11): overview, dependencies, findings, campaigns (with the probe), health.

- **Overview**: open findings by severity, worst first (info left out); last audit and its state; PHP
  and Symfony support dates; "Run the audit now" for operators; last campaign (when the probe is
  installed) with its changes against the baseline. Without the probe, a one-line notice that can be
  folded says how to add it.
- **Dependencies**: one row per package, in groups (vulnerable, behind or abandoned, up to date, not
  checked), sortable inside each: ecosystem, installed, latest, how far behind (patch, minor, major),
  advisories, abandoned, dev; filters by those.
- **Findings**: every finding of both sources, with the accepted and false positive ones, filtered
  by state, severity, source and check.
- **Campaigns** (probe): list with coverage (routes reached / total, identities, checks) and counts;
  "Start a campaign" with its options, run in a Messenger worker; the CLI does the same.
- **Campaign detail** (probe): the access matrix first (routes × identities, tones by status,
  differences from the baseline highlighted; by default only the routes with a finding or a change,
  with a "whole matrix" switch), then findings grouped by check, routes not reached and why, what
  could not be isolated.
- **Finding detail**: everything of section 4 and 6.7, its history across scans, the remediation, and
  the accept / false positive actions.

## 11. Links

Findings are referenced as `trackwalker:finding:<id>` and scans as `trackwalker:scan:<id>`, with a
resolver, so Flagman's alerts and Headway's job history link to them. Trackwalker calls out through
the host's client: when that is a Signalbox partner, the link is the host's to declare, as for any
partner call.

## 12. Configuration (sketch)

```yaml
trackwalker:
    connection: default
    table_prefix: ''
    http_client: http_client          # gproject: a Signalbox partner client
    audit:
        schedule: '0 6 * * *'
        include_dev: false             # true by default outside prod
        ecosystems: [composer, importmap, npm, platform]
        eol_warning: 90d
        repositories:                  # vcs packages, read through their host's API
            github.com: { token: '%env(TRACKWALKER_GITHUB_TOKEN)%' }
            gitlab.example.com: { type: gitlab, token: '%env(TRACKWALKER_GITLAB_TOKEN)%' }
    accepted: []                       # only without a database: [{ id: GHSA-…, reason: …, until: 2027-03-01 }]
    retention: { scans: 90d, fixed: 90d, campaigns: 20 }

# config/packages/dev/trackwalker_probe.yaml (dev and test only)
trackwalker_probe:
    identities:
        member: { user: 'member@example.test', firewall: main, peer: 'member2@example.test' }
        admin:  { user: 'admin@example.test',  firewall: main }
    checks: ~                          # all by default
    exclude: ['app_export_*']          # routes with side effects outside DBAL
    include_suite: false
    budget: { requests: 5000, duration: 15m }
    baseline: '%kernel.project_dir%/trackwalker-baseline.yaml'
```

## 13. Commands

- `trackwalker:audit [--fail-on=<severity>] [--format=txt|json] [--no-store]`
- `trackwalker:probe [--checks=…] [--identity=…] [--route=…] [--budget=…] [--fail-on=<severity>]
  [--update-baseline] [--format=txt|json]` (probe package; refuses to run in `prod` or without debug)
- `trackwalker:setup` (and `switchyard:setup`), `trackwalker:prune`, the latter registered with
  Headway.

## 14. Name

**Trackwalker**, proposed on 2026-12-11: the railway worker who walks the line on foot to find
cracked rails and loose bolts before a train finds them. Trackwalker walks the application's routes
and dependencies looking for the weaknesses before an attacker does. Fluxx routes the flows,
Tollbooth guards the gate, Headway keeps the timetable, Signalbox controls the departures, Flagman
raises the alarm, Hotbox watches the axles, Trackwalker inspects the track.

Constraints: one lower-case word (suite.md 4.2), no clash with Symfony vocabulary ("security",
"firewall", "voter" are Symfony's). Confirmed by the user on 2026-12-11. Homonyms to check before
creating the repositories (Packagist, GitHub).

## 15. Open questions

Settled with the user on 2026-12-11:

- **Packages outside Packagist**: checked through their repository's API with a token per host
  (sections 5.1 to 5.3).
- **Second kernel**: a fresh instance of the host's kernel class; gproject's needs nothing
  (section 6.2). To be confirmed by running it, with the demo host too.
- **Where states live**: the database when there is one, configuration otherwise (section 7).
- **Name**: Trackwalker (section 14).
- **PHP and Symfony support sources**: the projects' own files, endoflife.date as fallback (section 5.2).
- **Screens** (reviewed on the mockup): the menu, groups and filters of section 10; "Run the audit
  now" in production; info findings on the dependencies screen only; a major behind stays info;
  campaigns started from the screen too; the last 20 campaigns kept; accepting a probe finding in two
  steps.

- **Accepting**: the end date is required, at most 90 days; any Trackwalker operator can accept, the
  reason and the author are recorded.
- **Baseline**: one file, written in a stable order (by check, then fingerprint) so that two branches
  rarely touch the same lines. Split per check later if conflicts get in the way.

Nothing is left open.

## 16. First steps

1. `sevj/trackwalker`: inventory, Packagist and npm sources, findings and their states, `trackwalker:audit`
   with `--fail-on`, storage. Checked on gproject (which has Composer and importmap) behind a Signalbox
   partner.
2. Health, signals, digest section, attention; the overview, dependencies and finding screens.
3. `sevj/trackwalker-probe`: second kernel, isolation decorators and the rollback middleware, route
   inventory and walk, identities; the `access` and `access_writes` checks and the matrix screen.
4. The injection, CSRF, redirect, cookie and header checks; the baseline file.
5. IDOR, then the later items of section 3.
