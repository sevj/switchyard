# Switchyard — design

Status: draft for discussion, every section written. Open questions close sections 2, 3, 5 and 6;
decisions taken with the user are marked as such. Companion file: [fluxx-ui-inventory.md](fluxx-ui-inventory.md).

## 1. Why Switchyard exists

### 1.1 The problem

A Symfony application rarely lives alone. It sits between other systems (ERP, PIM, CRM, carriers,
partners) and a good part of its work happens with nobody in front of a screen:

- **data moves between systems**: imports, exports, synchronisations that must be reliable,
  replayable and observable;
- **other systems call it**: partners and front ends use an API that needs keys, quotas, versions and
  a clear view of breaking changes;
- **work runs on a clock**: crons and recurring jobs that must run once, on time, and say so when
  they don't.

On every project this layer is rebuilt by hand, or handed to external tools (integration SaaS, API
gateways, a crontab on a server). Hand-made code is rewritten each time and is rarely observable.
External tools live outside the application: their own console, their own users, no knowledge of the
application's code or data.

### 1.2 The thesis

These needs are one layer: **the operations layer of the application**, the work it does without a
user. That layer deserves to be treated as a whole:

- **embedded** in the application, as Symfony bundles, on the application's own database and
  Messenger transports;
- **observable and controllable** from one back office, by the people who watch production;
- **written once**, with the same conventions, instead of once per project.

The name is the metaphor: a switchyard is where trains are sorted and sent on their way, on a
timetable, through controlled gates. Fluxx routes the flows, Tollbooth guards the gate, Headway keeps
the timetable, Signalbox controls the departures, Flagman raises the alarm.

### 1.3 The products

| Product | Role | Status |
|---|---|---|
| Fluxx | Workflows that move data between systems: a DAG of steps over Messenger, loops, polling, relaunch | Released (2.3) |
| Tollbooth | Everything that comes in. Today API management: endpoints, consumers, keys, plans and quotas, request log, changes. After 1.0, an inbound module: webhooks, files, mailboxes ([tollbooth-inbound.md](tollbooth-inbound.md)) | Released (0.29) |
| Headway (`sevj/headway`) | Recurring jobs and crons: definitions, history, missed and overlapping runs, manual trigger ([headway.md](headway.md)) | Released (0.5) |
| Signalbox (`sevj/signalbox`) | Everything that goes out. V1: calls to partner systems, a decorated HTTP client per partner, tokens, partner errors extracted and classified, call log, links to Fluxx runs. V2: messages, files, deferred outcomes ([signalbox.md](signalbox.md)) | Planned, not built yet |
| Flagman (`sevj/flagman`) | Alerts: products emit events and states through the contracts; rules, grouping, acknowledgement, silences, automatic resolution, channels through Symfony Notifier ([flagman.md](flagman.md)) | Released (0.2) |

A new product joins the suite when it belongs to the operations layer. Back-office features that
don't (content editing, generic admin screens) stay out.

**In and out (decided 2026-11-28).** Tollbooth handles everything that comes into the application,
Signalbox everything that goes out, whatever the channel (HTTP, mail, files). When a partner answers
a send later (a delivery report, an acknowledgement file), Tollbooth receives the answer and
publishes a deferred outcome through the contracts; Signalbox attaches it to its send. File
exchanges ("Freight") are therefore not a product of their own: inbound files are Tollbooth's,
outbound files Signalbox's. Ideas looked at and left out the same day: a Messenger console (Fluxx
already shows its transports and workers), data consistency checks.

### 1.4 Why a suite and not separate packages

1. **One experience for the people who watch production.** The same statuses, colours, search,
   health page and live refresh in every product. Moving from a run to an API consumer to a cron job
   does not mean learning a new screen.
2. **One set of conventions for the developer.** Configuration, routes, translations, security and
   assets work the same way everywhere. Installing the second product takes minutes because the first
   one taught everything.
3. **Shared work is done once.** Design, layout, health checks, live refresh, users and permissions
   are built in one place and every product gets them. Without that, the two current UIs keep drifting
   apart: they already have different layouts (top bar vs sidebar), two stylesheets and two health
   pages.
4. **Products together show what none shows alone.** A partner call received by Tollbooth starts a
   Fluxx workflow; a scheduled job starts another one at 06:00 and its failure shows on the same
   health page as the API's error rate. Following a piece of data from the gate to its destination
   is only possible when the products know about each other.

### 1.5 Who it is for

- **First**: our own projects and the company's projects. Their needs decide the roadmap.
- **Then**: anyone. Every product is MIT and published on Packagist. So nothing in the suite may
  assume one company's stack, naming or infrastructure, and public APIs follow semantic versioning
  from the first release of each package.

### 1.6 Non-goals

- **No forced coupling.** Each product installs and works alone. The shared kit comes in as a
  dependency, the other products never do.
- **Not a framework.** The kit only serves the suite's products; it is not a general UI library for
  host applications.
- **Not an admin generator.** No EasyAdmin-style CRUD screens for the host's entities.
- **Not a SaaS.** Everything runs inside the host application, on its database, behind its
  firewall.

### 1.7 Proving it

kino is the pilot host: the first application to install more than one Switchyard product. The suite
is worth it if, on kino:

- Fluxx and Tollbooth share one look, the suite bar (launcher, search, health, user) and one health
  page, while each keeps its own menu;
- installing the second product needs no new layout, assets or security work in the host;
- at least one flow crosses products and can be followed end to end (for example an API call that
  starts a workflow run, linked both ways).

## 2. The shared kit

### 2.1 The packages

The shared layer is split in two (decided), so that what only draws pages never drags in what
needs a database:

| Package | Bundle | Holds | Dependencies |
|---|---|---|---|
| `sevj/switchyard-ui` | `Switchyard\Ui\SwitchyardUiBundle` | presentation only: tokens, themes, stylesheet, fonts, icons, Twig building blocks, script, asset serving, formatting helpers, locale, signed forms, the email layout | Twig, Translation, HttpKernel |
| `sevj/switchyard-kit` | `Switchyard\Kit\SwitchyardKitBundle` | the suite: shell and suite bar, product / navigation / search / health providers, suite pages, permissions voter, optional user management | `switchyard-ui`; Security; Doctrine only when user management is on (suggested, not required) |

- Every product requires `switchyard-kit`, which brings `switchyard-ui`. Installing one product
  alone brings both, and the host has nothing to add.
- `switchyard-ui` knows nothing about products, the suite or users: it can be tested, versioned and
  screenshot on its own, and a product's screens depend on it for everything they draw.
- User management needs Doctrine; Tollbooth today only suggests Doctrine. So the kit turns user
  management on only when Doctrine is installed and `switchyard.security.enabled` is set, and says
  what is missing otherwise (4.4).
- The rest of this section says "the kit" for both packages where the split does not matter; the
  table above says where each piece lives.

It starts from Tollbooth's dashboard, the most recent design: its stylesheet, script, fonts, asset
serving, locale handling and shell are moved into the kit, then generalised.

The kit inherits Tollbooth's delivery rules: server-rendered Twig, **no build step, no CDN, no
AssetMapper or Encore required in the host**, fonts shipped with the package, English and French.

### 2.2 What the kit contains

**Design tokens.** CSS custom properties for the dark, light and automatic themes: surfaces, lines,
text levels, accent, the status tones (ok, warning, bad, info, neutral, running, waiting), tints,
fonts (Inter and JetBrains Mono, woff2 with their OFL licences), spacing. Source of truth today:
the `:root` blocks of Tollbooth's `dashboard.css`.

**Base stylesheet.** Reset, typography and the building blocks below. Every class carries the `sy-`
prefix and the whole sheet sits in a `@layer switchyard`, so it neither leaks into the host's pages
nor fights with its CSS (Tollbooth's current `.btn`, `.panel` and `.nav` would).

**Building blocks** (Twig templates and macros under `@SwitchyardKit/components/`):

| Family | Blocks |
|---|---|
| Page | page head (title, subtitle, actions), breadcrumbs, notice and flash messages, empty state |
| Containers | panel with header, columns, tabs (with URL hash) |
| Figures | KPI tile (value, unit, delta, sparkline), stat strip, progress / quota bar, sparkline |
| Lists | data table (grid rows, header, sortable column, row link, highlighted row, group header, footer and pagination), key–value list |
| Status | status badge and dot with one tone vocabulary; each product maps its own statuses to tones (`running` → running, `partially_failed` → warning…) |
| Controls | buttons (default, primary, danger, small), segmented control, filter chips, search field, confirm-and-post action button (CSRF token, confirm text) |
| Forms | field, input, select, textarea, checkbox, field error, form actions |
| Content | code block, tag, chip, icon macro (one shared icon set) |
| Live | polling indicator (loading, live, paused, error, offline, last refresh), pause / resume button |
| Lazy content | tab or panel loaded from a fragment URL, with a no-JS fallback link and its state in the URL |
| Access | login page, user area in the shell (identity, log out) |

Gaps found by the Fluxx inventory ([fluxx-ui-inventory.md](fluxx-ui-inventory.md), §20): Tollbooth
has no styled HTML table, no mobile card mode for tables, no numbered pagination, no full
status-badge palette, no step-type tones, no login or user area, no lazy tabs, no polling indicator
and no icon macro. The kit adds them; the table above already lists them.

**Shell.** `@SwitchyardKit/shell.html.twig`, the layout every product page extends. **Each product
stays its own application** (decided): the shell gives every product the same layout, but for
itself, not a shared back office that products live inside.

- side menu of the current product only: its mark and name, its sections, the theme switch, its
  version and Symfony's;
- top bar with breadcrumbs, the product's search, its toolbar block and the kernel environment;
- **suite bar**, a thin strip above the page, shown **only when two products or more are
  installed**: product launcher, search across the suite (`⌘K`), suite health state, user menu.
  With one product installed, nothing says "Switchyard": the product looks complete on its own;
- blocks for title, breadcrumbs, toolbar, body and page scripts;
- `Cache-Control: no-store` and `noindex` on every page.

**Suite pages.** The kit serves a few pages of its own, under `/switchyard`, in the same shell with
the Switchyard mark: suite health (3.4) and users (section 5). They are reached from the suite bar
(health state, user menu) and from the products' own health and user entries; they are not part of
any product's menu. With one product installed, they show inside that product instead.

**Script.** One small ES module, no build: theme choice, search focus (`Ctrl+K` / `⌘K`), tabs, copy
to clipboard, confirmations, and a generic **live refresh**: fetch a fragment URL every N
milliseconds, swap it in, pause and resume, show live / error / offline. Today Fluxx has five
copies of that loop (run catalog, run detail, active runs, runtime, workflow detail) and Tollbooth
one more (request tail).

**Asset serving.** One controller and a registry: the kit and each product register a public
directory under a name, and `sy_asset('fluxx', 'scripts/run-report.js')` returns a URL versioned by
content hash, served with long-lived caching. It generalises Tollbooth's `Assets` and replaces
Fluxx's per-file asset controllers.

**Twig helpers.** Locale-aware number, percent, duration and "time ago" formatting, sparkline data,
JSON display; today these are Tollbooth's `tb_*` functions.

**Locale.** One setting for every product (`en`, `fr`, or the browser's choice), from Tollbooth's
locale listener. Kit strings use the `switchyard` translation domain; products keep their own.

### 2.3 What stays in each product

- Screens, controllers, routes and their translations.
- **Domain blocks**, restyled with the kit's tokens and building blocks:
  - Fluxx: step graph, run timeline (loops and batches), run report and its rebuild, step payloads
    and manual retry, runtime monitor, statistics charts;
  - Tollbooth: resource map, request pipeline and timing, model diagram, request tail, key issuing.
- Product scripts for those blocks (they use the kit's script for everything generic).
- Security rules, until section 5 decides otherwise.

**Promotion rule.** A block moves into the kit when a second product needs it, or when it belongs to
the shell. Charts are the first candidate: Fluxx's statistics chart and Tollbooth's traffic chart
do the same job.

### 2.4 Constraints

- **Version floor**: the UI package and the kit follow the suite's floor (4.3: PHP 8.4,
  Symfony 7.4).
- **Accessible in both themes**: text contrast AA, keyboard navigation, real buttons and links,
  `prefers-color-scheme` respected in automatic mode.
- **Visual stability**: a minor release of the kit must not change a product's screens unexpectedly.
  The kit's CI renders reference pages of each product and compares screenshots.
- **No product knowledge**: the kit never imports a product class; products depend on the kit, never
  the reverse.

### 2.5 Themes

No free customisation: a host cannot set its own colours, fonts or logo. Instead the kit ships a
**small set of built-in themes**:

- a theme is a named set of token values, each with a dark and a light variant (the automatic mode
  follows the system between the two);
- the user picks a theme and a mode in the side menu; the choice is kept in the browser and applies
  to every product;
- the host can set the default theme in configuration (`switchyard.theme`), nothing more;
- every theme passes the same checks: AA contrast in both variants, status tones that stay
  distinguishable from the accent and from each other, the same reference screenshots in CI;
- status meanings never change between themes: ok stays green-ish, bad red-ish, waiting violet-ish;
  a theme changes surfaces, lines, text and accent, and only adjusts status tones for contrast.

The default theme is today's Tollbooth palette (warm graphite, amber accent). The rest of the list
is open (2.9).

### 2.6 Decisions

- Building blocks are **plain Twig** templates and macros, no Symfony UX Twig Components: no new
  dependency for hosts.
- **Two packages**: `switchyard-ui` for presentation, `switchyard-kit` for the suite (2.1).
- **Every shared component behaves the same in every product**: confirmations, buttons, tables,
  filters, pagination, tabs, live refresh, empty states, flash messages. A product never ships its own
  variant of a component the UI package has; if it needs a variation, the UI package gains it.
- **Confirmations have three levels**, chosen per action by how hard it is to undo:
  - none: harmless or easy to undo (open, filter, pause the refresh);
  - confirm: a dialog with the action's name and its effect (cancel a run, relaunch a run, revoke
    a key, release a lock, disable a user);
  - strong: the dialog requires an explicit acknowledgement (a checkbox, or typing the name for
    deletions) and can take a reason (relaunch a step or a batch, delete a user, delete a plan).

  All of them are the UI package's confirm-and-post button: no inline `onclick`, CSP-friendly,
  working without JavaScript through a confirmation page.
- **No host customisation**, a few built-in themes instead (2.5).

### 2.7 Component catalogue

The components are drawn and validated in a catalogue page before they are coded:
[ui-catalog.html](ui-catalog.html) (published as a claude.ai artifact for review). Its stylesheet is
the first draft of `switchyard-ui`'s stylesheet: same `sy-` classes, same tokens, same layer.

Decided with the user on that page (2026-11-28):

- **Status tones**: eight tones for the whole suite (ok, running, waiting, warning, bad, neutral,
  info, off). A product maps its statuses to tones and never picks a colour. A partial outcome is the
  striped variant of its tone.
- **Fluxx run statuses**: pending → neutral, relaunched → info, retrying → warning, waiting → waiting,
  running → running, completed → ok, completed_with_warnings → ok striped, partially_failed → bad
  striped, failed → bad, cancelled → off.
- **Step types keep colours**, Fluxx's current ones adjusted to both themes: read cyan, transform
  violet, splitter amber, write green, linker pink, check blue, join neutral, plus loop (teal,
  striped) and poll (violet outline); a host's own step type keeps its declared hex. A step type is a
  lower-case tinted pill, a status an upper-case badge, so the shared hues are not confused.
- **Confirmations**: the confirm and strong levels of 2.6 as listed there; the one visible change for
  Fluxx users is that relaunching a whole run now asks for confirmation.
- **Shortcuts**: `Ctrl K` searches the whole suite, `/` filters the current page. Only `Ctrl K` is
  shown (users are on PC and Linux); `⌘ K` also works on a Mac.
- **Theme choice** sits in the user menu of the suite bar when there is one, in the foot of the side
  menu otherwise.
- **Tables turn into cards** below 560 px of table width, in every product (container query, not
  the screen width).
- **Form fields use the mono face**, like every value the suite shows.

### 2.8 Suite pages (decided 2026-11-28)

Drawn in `docs/design/suite-pages.html` (seven screens, demo data, Headway as a third product) and
reviewed by the user. The URLs follow 4.5.

- **Home**: `/switchyard` exists and is where a user lands after logging in. It shows what needs
  attention, worst first, one card per installed product, and the suite's recent activity.
- **Side menu of the kit's pages**: lists the suite pages and also the installed products.
- **Search (Ctrl K)**: results grouped by product and type. Each product filters its own results by
  the user's roles; users appear in the results for suite admins only; a product that does not answer
  within its time budget is left out of the results rather than slowing them down.
- **Users**: access is given per user and per product (5.4).
- **My account**: every user changes their own name, password, language and theme.
- **Product cards on the home page**: each product chooses its card's figures and lines through a
  summary provider of the kit; the kit does not impose them.
- **`/switchyard/health.json`**: answers with a token, for monitoring tools that cannot log in, as
  Tollbooth's `health.json` does; it is not behind the login.
- **"Needs attention"** (decided 2026-11-28): the warning and critical health checks only, for now
  (switchyard-kit 0.3). A product's own items (failures in a row, missed runs, keys about to expire)
  would come through an `AttentionProviderInterface`, which the kit can add later without changing
  the existing providers.

### 2.9 Open questions

- Which themes besides the default, and how many (three or four at most, so each one stays
  checked)?
- Does the automatic dark/light mode stay the default, or does the host's default theme also fix the
  mode?

## 3. Extension points

The kit never knows which products exist. Each product declares what it brings through tagged
services (autoconfigured from interfaces), and the kit assembles them. Every product keeps its own
back office; with several products, the suite bar and the suite pages connect them (2.2).

Two homes for interfaces, with one rule:

- **in the kit** (`Switchyard\Kit\…`): what a product implements to appear in the shared back office
  (product, navigation, search, health);
- **in `sevj/switchyard-contracts`**: what lets two products work together (links between objects,
  correlation, schedulable targets). Interfaces and value objects only, no dependency, no service. A
  product can implement or call a contract without the other product being installed.

### 3.1 Product

`ProductInterface`, one per product: id (`fluxx`), name, version, mark (the small logo), base path,
home route, translation domain, and a one-line live summary for the launcher ("3 runs in
progress", "1 breaking change"). The kit uses it for the launcher, the side menu header and footer,
page titles and asset registration.

### 3.2 Navigation

`NavigationProviderInterface` returns the product's menu sections and items: label, route, icon (from
the kit's icon set), visibility (role, enabled module), and an optional counter with a tone
(Tollbooth's breaking changes in red, Fluxx's active runs in the accent colour).

- A screen whose module is off disappears from the menu, as in Tollbooth today.
- **Counters are lazy and cheap.** The shell runs on every page: counters are computed once per
  request, cached for a few seconds, and each provider has a query budget (target: the whole shell
  adds at most a handful of queries).
- **A menu only lists its own product.** Moving to another product goes through the launcher of the
  suite bar, which opens that product's home with its own menu. Suite-wide pages (health, users)
  live in the suite bar, never in a product's menu.

### 3.3 Search

`SearchProviderInterface::search(query, limit)` returns results: type, label, secondary line, status
tone, URL.

- `Ctrl+K` / `⌘K` opens one search across every installed product (or the current product's only,
  when it is alone), served as JSON by a kit route.
  Each provider gets a limit and a time budget; a slow provider is dropped from the answer, not
  waited for.
- Fluxx: workflows by name or code, runs by id. Tollbooth: endpoints, consumers, models, keys by
  prefix. Headway: jobs.
- The current in-page filter of Tollbooth's lists stays: typing in a list page still filters its rows.

### 3.4 Health

`HealthCheckProviderInterface` returns checks: id, label, status (ok, info, warning, critical),
detail, optional link to the screen that explains it.

- One **suite health page** (a suite page, 2.2) gathers every product's checks, grouped by product,
  worst first.
- One **machine-readable endpoint** for monitoring: JSON, HTTP 503 when a check is critical
  (Tollbooth's health endpoint already works this way and becomes the model).
- The suite bar shows one state for the whole suite; each product's menu footer keeps its own state
  (today Tollbooth shows its collector, Fluxx its workers).
- Each product keeps its health screen in its own menu, showing its own checks, with a link to the
  suite page when other products are installed.
- Fluxx Observer, which already gathers the health and runs of several applications, should read
  this same report so it covers every Switchyard product, not only Fluxx. To be detailed with
  Fluxx Observer's own design.

### 3.5 Links between products

The value of the suite (1.4, point 4) depends on following an object from one product to another.

- **Object references** (contracts): an object is named by a product, a type and an id
  (`tollbooth:request:01JD…`, `fluxx:run:01JD…`). Each product registers a resolver that turns its
  references into a URL and a short label. Another product can then show a link without knowing
  routes, and shows nothing when the target product is not installed.
- **Correlation** (contracts): a product that starts work in another one passes along a reference to
  what caused it. Fluxx already records a `trigger` string on each run (`manual`, `cli`, `ui`…); it
  gains an optional cause reference, shown on the run page as "started by" with its link, and the
  cause's page lists what it started.
- **Caused work** (contracts): what a unit of work (a run, an API call, a job execution) caused, as facts and
  as a section of its page, and the suite's activity page built on them: [caused-work.md](caused-work.md).
- **Schedulable targets** (contracts): Headway lists what can be scheduled through providers.
  Fluxx exposes each workflow as a target; Headway starts it with the trigger `headway` (not
  `scheduler`, a name Symfony already uses) and the job execution as cause. Fluxx's runs then link
  back to the job, and the job's history links to the runs.
- **Other contracts** planned by the product drafts, one line each:
  - `RecurringTaskProviderInterface`: the products' maintenance tasks, which Headway runs instead of
    host crons ([headway.md](headway.md) 4.2);
  - `CategorizedFailure`: lets Fluxx classify a partner error as business or technical
    ([signalbox.md](signalbox.md) 6.3);
  - `RetryLaterFailure` (a `CategorizedFailure`): "not now, at that time". Signalbox's held calls and Fluxx's
    lock conflict raise it; Fluxx's steps and Tollbooth's receptions wait on it instead of failing
    ([quotas.md](quotas.md), [inbound-held.md](inbound-held.md));
  - `SignalEvent`, `SignalStateProviderInterface`, `AlertTypeProviderInterface`: the signals products
    emit for Flagman, with no dependency on it ([flagman.md](flagman.md) 4);
  - `DeferredOutcome`: a partner's later answer to a send, published by Tollbooth and attached to
    the send by Signalbox ([tollbooth-inbound.md](tollbooth-inbound.md) 9, [signalbox.md](signalbox.md)
    11.3). Added to the contracts when the first of the two ships on it.

First cross-product flows to build, in this order: Headway → Fluxx (first case, it comes with
Headway), then Tollbooth → Fluxx (an API call that starts a workflow).

### 3.6 Open questions

- Should the suite have a home page (overview of every product: summaries, health, active work), or
  does the launcher open the last product used?
- Search permissions: each provider filters its own results by role, or the kit filters on the
  result URLs' access rules?

## 4. Conventions

### 4.1 Where the products stand today

| | Fluxx | Tollbooth | Suite rule |
|---|---|---|---|
| Composer name | `sevj/fluxx` | `tollbooth/tollbooth-bundle` | `sevj/<product>` |
| Licence | `proprietary` in composer.json | MIT | MIT everywhere |
| PHP namespace | `Fluxx\` | `Tollbooth\` | `<Product>\` (unchanged) |
| Config root | `fluxx:` | `tollbooth:` | `<product>:`, suite settings under `switchyard:` |
| Back office path | `/fluxx` | `/_tollbooth` | `/switchyard/<product>` by default, configurable (4.5) |
| Route names | `fluxx_*` | `tollbooth_*`, `tollbooth_dashboard_*` | `<product>_*` (4.5) |
| Twig namespace | `@Fluxx` | `@TollboothDashboard` | `@<Product>`, kit `@SwitchyardKit` |
| Translation domain | `fluxx` (en, fr) | `tollbooth` (en, fr) | `<product>`, kit `switchyard`; en and fr required |
| Database tables | `fluxx_*` | `tollbooth_*` | `<product>_*` |
| PHP / Symfony | ^8.3 / ^7.3 or ^8.0 (before 1.24) | >=8.4 / ^7.4 or ^8.0 (before 0.26) | one shared floor: PHP 8.4, Symfony 7.4 (4.3) |
| Quality tools | PHPUnit only | PHPUnit, PHPStan, PHP-CS-Fixer, Deptrac | Tollbooth's set and config everywhere |
| CI | none in the repository | none in the repository | one shared workflow (section 6) |

Two of these are fixes, not just conventions (decided): Fluxx's `proprietary` licence is a leftover
and becomes MIT (1.5), and Tollbooth's Composer name moves to the `sevj` vendor (`sevj/tollbooth`,
matching its repository `github.com/sevj/tollbooth`). Neither package is on Packagist yet, so only
the hosts' `require` lines change.

### 4.2 Naming rules

- Product ids are one lower-case word (`fluxx`, `tollbooth`), used in every prefix above.
- Everything a product puts in the host is prefixed by its id: services, parameters, routes, tables,
  Messenger transports, cache pools, console commands (`fluxx:…`), log channels.
- The kit and the contracts use `switchyard` / `sy-` and nothing else.
- Code, comments, docs and commit messages are in English; every UI string goes through translations
  in English and French.

### 4.3 Supported versions

- **One floor for the whole suite**, raised together: **PHP 8.4** and **Symfony 7.4 LTS**, plus
  Symfony 8 (decided).
  - Why 8.4 and not 8.3: Fluxx already needed PHP 8.4 in practice, since every DoctrineBundle version
    it accepts (3.2 and later) requires it; no known Fluxx host runs PHP 8.3 (the hosts seen run 8.4
    and 8.5).
  - The UI package, the kit and the contracts support that floor, since every product requires them.
  - Fluxx: Symfony 7.3 → 7.4 LTS and `"php": "^8.4"` (1.24).
  - Tollbooth 0.26 accepts PHP 8.3 (it was lowered before this was known; its tests pass on 8.3).
    Its next minor goes back to 8.4 with the rest of the suite.
- The floor rises only with a minor release of every product at once, announced in the changelogs.

### 4.4 Behaviour every product follows

- **Off by default where it costs**: a module that needs tables, workers or a firewall does nothing
  until configured, and says what is missing (Tollbooth turns screens off; Fluxx's health page
  lists what is wrong).
- **Upgrades documented**: SQL for every schema change (PostgreSQL first, MySQL and SQLite through
  Doctrine), in the changelog and the README upgrade section, as Fluxx does today.
- **Changelog** in the Keep a Changelog format, one per product.
- **No host assumptions**: no company name, URL or infrastructure in code, docs or defaults.

### 4.5 URLs (decided)

Every back office of the suite lives under one prefix, so a host protects the whole suite with one
firewall pattern and one access rule, which goes with the single login (5.2).

- **Prefix**: `/switchyard` by default. The kit's own pages (suite home, health, users) are
  `/switchyard`, `/switchyard/health`, `/switchyard/users`; each product is `/switchyard/<product>`.
  Each product's path stays configurable (`tollbooth.dashboard.path`, `fluxx.path`…); the kit will
  expose the prefix so products default to `<prefix>/<product>`.
- **Shape**: `/switchyard/<product>[/<scope>]/<screen>[/<id>][/<action>]`.
  - `<scope>` comes first when the product's screens all belong to one: Tollbooth's API group
    (`/switchyard/tollbooth/shop/endpoints/get_order`). Fluxx has none
    (`/switchyard/fluxx/workflows/catalog_sync`, `/switchyard/fluxx/runs/1234`).
  - Screens are plural nouns for collections (`endpoints`, `runs`, `consumers`); actions are verbs
    (`relaunch`, `rotate`) and accept only `POST`.
  - The same screen has the same name in every product: `health`, `configuration`, `users`
    (kit only), `assets/{package}/{file}` (switchyard-ui's route).
  - Exports keep the page's path with an extension: `map.mmd`, `requests.ndjson`, `{model}.svg`.
- **Not back office, not under the prefix**: what other tools call keeps its own path: Tollbooth's
  API, its public documentation (`/_tollbooth/docs`) and the health probes
  (`/_tollbooth/health/live|ready`).
- **Moving**: a product that changes its URLs answers the old ones with a permanent redirect (query
  string kept) for at least one minor version, and its changelog says what to change in the firewall.
  Tollbooth did it in 0.27 (`/_tollbooth/{screen}/{group}` → `/switchyard/tollbooth/{group}/{screen}`);
  Fluxx does it with its redesign (phase 3).
- **Route names**: `<product>_<screen>[_<detail>]`. Tollbooth keeps `tollbooth_dashboard_*`, since its
  API endpoints already use `tollbooth_<name>` and a screen name could collide with an endpoint's.

### 4.6 Route zones (decided 2026-12-06)

Every route says which functional area of the application it belongs to, so a tool that lists the
application's routes (Hotbox first) can sort them without the host declaring anything for the suite.

- **Two route defaults**: `_zone`, the area (`Switchyard`, `API`, `Shop`), and optionally `_subzone`,
  a part of it (`Fluxx`, `shop`, `Orders`). Two levels, never more. A route without `_zone` is
  unclassified.
- **Every product declares its own routes** on the imports of its routes file, or in its route loader:
  `_zone: Switchyard`, `_subzone: <Product>` (`Fluxx`, `Tollbooth`, `Signalbox`, `Headway`,
  `Flagman`, `Hotbox`). The kit's own pages (home, users, search…) carry `_zone: Switchyard` alone.
- **What a product generates for the host stays the host's**: Tollbooth's endpoints are the
  application's API, `_zone: API` with the endpoint's group as `_subzone`; the webhooks it receives are
  `API` › `Webhooks`. Only Tollbooth's own pages, documentation and probes are `Switchyard` ›
  `Tollbooth`.
- **The host declares its own** the same way, on the import of its routes; a route's own defaults
  can set its `_subzone`:

  ```yaml
  # config/routes/admin.yaml
  admin:
      resource: ../src/Controller/Admin/
      type: attribute
      defaults: { _zone: 'Back office', _subzone: Users }
  ```

- The names are shown as they are written: a product writes its own name, a host writes its zones in
  the language its team reads.

## 5. Security and users

### 5.1 Today

- **Fluxx** ships optional user management, on by default (`fluxx.security.enabled: true`): a
  `Fluxx\Entity\User` entity (`fluxx_user` table), a user provider, a password hasher, a login form,
  user screens, and the hierarchy `ROLE_ADMIN → ROLE_FLUXX_USER`. The host declares the firewall and
  the access rules. Admin actions (relaunch, cancel, users) check the generic `ROLE_ADMIN`.
- **Tollbooth** protects nothing: the host's firewall must cover `/_tollbooth`, and a health finding
  warns when it does not. Its forms are signed (HMAC of action and subject with `kernel.secret`,
  tied to the session when there is one, plus `Sec-Fetch-Site` and `Origin` checks).

### 5.2 Decision: optional user management in the kit

Fluxx's user management moves into the kit and becomes the suite's: **one login and one user screen
for every installed product**.

- `switchyard.security.enabled` turns it on. When it is off, the host's own provider and firewall
  are used and the suite only checks permissions (5.4).
- The firewall stays the host's, as today in Fluxx: the kit registers the provider, the hasher, the
  login and logout routes and the user screens, never a firewall or access rules. The docs give a
  ready-to-copy `security.yaml` covering every product's path.
- One login page for the suite; after login the user lands on the page they asked for.
- The user menu (identity, log out) sits in the suite bar, or in the product's menu footer when
  the product is alone.
- The "back office outside any firewall" health finding moves from Tollbooth to the kit and checks
  every product's path.

### 5.3 Moving Fluxx's users without breaking hosts

- The kit's user table is `switchyard_user`. An upgrade script copies `fluxx_user` into it,
  password hashes included, so nobody has to reset a password.
- Fluxx's next minor release keeps `fluxx.security.enabled` working: when it is on (the current
  default), Fluxx turns `switchyard.security.enabled` on and logs a deprecation asking to set the
  suite key instead. The Fluxx key is removed in the next major.
- Fluxx's login and user routes redirect to the kit's for one minor release.
- The kit's own default is **off** (4.4: nothing that needs a table runs until asked); hosts get it
  on only through Fluxx's compatibility path or their own configuration.

### 5.4 Permissions

Products stop checking generic roles. Each action checks a **permission** (`fluxx.run.relaunch`,
`fluxx.user.manage`, `tollbooth.key.revoke`…) through a voter, and the voter grants permissions from
roles:

| Role | Grants |
|---|---|
| `ROLE_<PRODUCT>_VIEWER` | read every screen of the product |
| `ROLE_<PRODUCT>_OPERATOR` | viewer + operational actions (relaunch, cancel, retry, release a lock; issue, rotate, revoke a key) |
| `ROLE_SWITCHYARD_ADMIN` | everything in every product, its configuration included, plus users and the suite pages |

- **Decided (2026-11-28)**: two levels per product, viewer and operator, plus the suite admin. There is
  no per-product admin role for now: configuring a product (Fluxx's runtime settings and users,
  Tollbooth's rate limit plans) is the suite admin's. A per-product admin can be added later without
  breaking anyone, as a role between operator and suite admin.
- The user screen gives each user, product by product, no access, viewer or operator, and a suite
  admin switch (mockup: `docs/design/suite-pages.html`, screens 4 and 5).
- In host-managed mode the host maps its own roles onto these (role hierarchy), as the docs show.
- **Compatibility**: Fluxx's `ROLE_ADMIN` keeps granting Fluxx admin until the next major, behind a
  setting that is on by default and logs a deprecation. After that, an application admin is not a
  Fluxx admin unless the host says so.
- **Tollbooth**: its screens and actions get the same checks, but only once the host opts in (a
  setting, or the suite's user management being on). Without it, Tollbooth behaves as today, so no
  host loses access to its dashboard on upgrade.

### 5.4.1 As built (switchyard-kit 0.2)

- Optional: `switchyard.security.enabled` (off by default; the kit's configuration root is now
  `switchyard`). Table `switchyard_user` through DBAL (no ORM needed), user provider
  `switchyard_users` with its password hasher, both added only when enabled.
- Per product: none, viewer (`ROLE_<P>_VIEWER`) or operator (adds `ROLE_<P>_OPERATOR`). A suite admin
  gets `ROLE_SWITCHYARD_ADMIN` plus operator in every installed product. Everyone gets `ROLE_USER`.
- Pages under `/switchyard`: login and logout, users (list, create, edit, disable, delete with the email
  typed in), and my account (name, password, language). The last active suite admin cannot be removed
  or demoted; nobody can disable or delete their own account.
- Commands `switchyard:user:setup [--dump-sql]` and `switchyard:user:create email [--suite-admin]
  [--access product=level]`.
- The firewall and `access_control` stay the host's. No role hierarchy to the host's `ROLE_ADMIN`:
  during the transition Fluxx accepts `ROLE_ADMIN` or `ROLE_SWITCHYARD_ADMIN` itself, and maps
  `ROLE_FLUXX_VIEWER` to `ROLE_FLUXX_USER`.
- The login page is anonymous, and its stylesheet and scripts come from switchyard-ui's asset route,
  mounted under a product's prefix (in the demo, `/switchyard/tollbooth/assets`). So the host makes the
  products' asset paths public, before any rule that needs a role:
  `- { path: ^/switchyard/(fluxx|tollbooth)/assets, roles: PUBLIC_ACCESS }`. Without it, the login page
  shows unstyled.
- The user's language (My account) is kept in the session and applied by switchyard-ui 0.1.4's
  `LocalePreferenceInterface` to every page whose route prefix is registered (`switchyard_`, `fluxx_`,
  `tollbooth_dashboard`).
- Fluxx's users move with a Fluxx minor: copied on their first login (hash included) and by
  `fluxx:user:migrate`; Fluxx's `ROLE_ADMIN` users become suite admins (decided 2026-11-28: they are
  usually the same people). Email change, password reset by email and personal API tokens are out of
  scope.

### 5.5 Forms

One protection for every product's forms: **Tollbooth's signed forms move into the kit** and Fluxx
uses them instead of Symfony CSRF tokens. They need no extra component and no session, and they add
the `Sec-Fetch-Site` and `Origin` checks. The kit's confirm-and-post button (2.2) carries the token.

### 5.6 Open questions

- Should the user screen also allow API-style access for the suite (personal tokens for scripts),
  or is that out of scope for now? Proposal: out of scope.
- Password reset by e-mail: the kit has the mailer only if the host does. Proposal: an admin sets a
  new password, as in Fluxx today; reset by e-mail later.

## 6. Repositories, releases and CI

### 6.1 Today

- `github.com/sevj/fluxx` (v1.24.0), `github.com/sevj/tollbooth` (v0.26.1) and
  `github.com/sevj/switchyard`. **All repositories are public** (decided).
- Neither product is on Packagist yet: hosts install them from the Git repositories.
- Both run the shared CI (6.4) since 2026-11-28. Before that, Fluxx was tested by hand in throwaway
  containers; Tollbooth has a Docker Compose setup (PHP, PostgreSQL) and a demo application.

### 6.2 Repositories

One repository per package, as today:

| Repository | Content |
|---|---|
| `sevj/switchyard` | this design, the suite docs, the demo host (6.5), the shared CI workflow (6.4) |
| `sevj/switchyard-ui` | the UI bundle (presentation) |
| `sevj/switchyard-kit` | the kit bundle (suite) |
| `sevj/switchyard-contracts` | the contracts |
| `sevj/fluxx`, `sevj/tollbooth`, `sevj/headway`, later `sevj/signalbox` and `sevj/flagman` | the products |

A monorepo split into read-only repositories (the Symfony model) is the fallback if changes across
the kit and the products become frequent and painful. Not before.

### 6.3 Versions and compatibility

- **Semantic versioning per package**, independent numbers: Fluxx stays 1.x, Tollbooth 0.x until it
  declares its API stable.
- **UI and kit**: versioned separately. 0.x while Tollbooth and Fluxx moved onto them, 1.0 since
  2026-11-28, once every product ran on them (production use of the 1.0 is still to come).
  Products require a caret range (`^1.2`). A kit breaking change is a kit major, released only with a
  minor or major of every product that adapts to it.
- **Contracts**: 1.0 since 2026-11-28, with the first cross-product flow (a Tollbooth call starting a
  Fluxx run), then additive changes only; the `Signal` namespace stays experimental until Flagman is
  stable.
- **Compatibility table** in the suite docs ([compatibility.md](../compatibility.md)): each product version, the kit and contracts ranges it
  needs, its PHP and Symfony range.
- **Packagist**: every package is published there once it is MIT and its first suite release is
  out (Fluxx after the licence change, Tollbooth after the rename). Until then, Git repositories.

### 6.4 CI

GitHub Actions. The `sevj/switchyard` repository holds one reusable workflow that every package
calls, so the checks are the same everywhere:

- PHP 8.4 to the latest PHP, Symfony 7.4 and 8.x, lowest and highest dependencies;
- PHPUnit, PHPStan, PHP-CS-Fixer, Deptrac (4.1);
- integration services when a package needs them: PostgreSQL (and MySQL, SQLite where supported),
  Redis for Fluxx;
- Twig lint, and an en/fr translation parity check (every key in both languages);
- **downstream check in the kit**: before a kit release, the Fluxx and Tollbooth test suites run
  against the kit's branch;
- **screenshots in the kit** (2.4): the demo host renders reference pages of every product in every
  theme, compared with the accepted images.

The workflow is `.github/workflows/php-package.yml`; a package calls it from its own `ci.yml` with
`uses: sevj/switchyard/.github/workflows/php-package.yml@main`. Today it runs:

- a quality job on PHP 8.4 with the highest dependencies: the `cs`, `stan` and `deptrac` Composer
  scripts;
- the tests on PHP 8.4 and 8.5, each with the lowest dependencies (Symfony 7.4) and the highest
  (Symfony 8.x), with an optional PostgreSQL 17 service.

Still to add: Twig lint, the translation parity check, the downstream check and the screenshots
(they come with the kit). The repositories are public, so Actions minutes are free and the whole
matrix runs on every push and pull request.

### 6.5 Demo host

A Symfony application in `sevj/switchyard` that installs every product, with Docker Compose (PHP,
PostgreSQL, Redis, Messenger workers, Headway) and demo data: workflows that run, an API with
consumers and traffic, scheduled jobs. It replaces the throwaway host rebuilt by hand for each Fluxx
check and Tollbooth's separate demo. It is used for:

- the manual check before every release (6.6);
- the kit's screenshots;
- showing the suite to someone in five minutes.

**In place** (first version, `demo/`, see its README):

- **Install**: `docker compose up -d` installs Fluxx and Tollbooth from their Git repositories over
  SSH (Fluxx 1.24, Tollbooth 0.26, Symfony 8.2, pinned by `composer.lock`), prepares the database and
  starts everything on http://localhost:8090.
- **Services**: PHP 8.4, PostgreSQL 17, Redis 7, two Fluxx workers, and a launcher that starts the
  workflows on a timetable until Headway exists. A traffic generator calls the API about once a
  second. Every service has a CPU cap.
- **One login**: Fluxx's users and one firewall cover both back offices, as section 5 plans for the
  kit.
- **Demo data**:
  - three workflows: a stock sync that calls Tollbooth's partner API, the first cross-product
    flow; a loop that fails every other run, to relaunch; a poll step followed by a loop that
    refills itself;
  - an API in two groups, with four consumers on three plans; its traffic gives 401, 404, 409,
    422, 429 and 503 answers.
- **Check**: `docker/check-pages.sh` logs in and requests every page of both back offices
  (72 pages, all 200 on first delivery).

Not yet: Headway and its scheduled jobs (the launcher stands in), and the products on the kit.

### 6.6 Releasing a package

1. Changelog entry and, for a schema change, the upgrade SQL and README section (4.4).
2. CI green on the tag's commit.
3. **Run it for real** on the demo host, with workers, and open every page the release touches,
   while work is in progress (an active run, live traffic): HTTP 200, nothing in the logs. A green
   test suite is not this check.
4. The release note says what was checked by hand and what is only covered by tests.
5. Tag, push, update the compatibility table when ranges change.

### 6.7 Open questions

- When does Tollbooth go 1.0: with its move onto the kit, or later?

## 7. Migration plan

Order: prerequisites, the kit extracted from Tollbooth with no visual change, the kit completed for
Fluxx, Fluxx screen by screen, the suite features, the pilot on kino, then Headway. Each phase
ends with something that runs in production.

### 7.1 Rules for the Fluxx redesign

Decided with the user:
  - **No feature is lost.** Every page, action, filter, live refresh and piece of information of
    today's UI is still there after the redesign. A feature inventory of the current UI is the
    checklist for each migrated screen.
  - **Fluxx keeps its own blocks.** The step graph, the run timeline, the run report, payload and
    retry screens, runtime and statistics stay Fluxx components. They are restyled with the kit's
    tokens and building blocks, not replaced by Tollbooth's screens.
  - **The goal is a shared look, not identical screens.** Fluxx looks like it belongs with
    Tollbooth; its pages keep the shape its features need.
  - The Fluxx × Tollbooth mockup (claude.ai artifact) is a direction for the look only, not a
    specification: it leaves out features (relaunch modes, report rebuild, step payloads, users,
    configuration) that must stay.
  - The checklist is [fluxx-ui-inventory.md](fluxx-ui-inventory.md) (Fluxx 1.23.3: 14 pages,
    4 fragment or JSON endpoints, 11 POST actions, 5 live pages).
  - Riskiest screens, to migrate last and with the most care: Runtime (built entirely in JavaScript
    from a JSON snapshot), then workflow detail (tabs loaded over AJAX), then run detail (live
    refresh that stops when the run ends, keeps the scroll and never swaps during a text
    selection).
  - Behaviour kept as it is unless decided otherwise: relaunch rules per screen (a full run only
    when failed, partially failed or cancelled; a step or a loop batch also when completed).
  - Confirmations become consistent (decided, 2.6): today cancel asks, full relaunch and self-heal
    do not, step relaunch uses a required checkbox. Each Fluxx action gets its level (none, confirm,
    strong); the changes are listed in the release's changelog. Every confirmation that exists today
    stays at least as strong.
  - The same goes for every other shared component: Fluxx's tables, filters, pagination, tabs and
    live refresh become the UI package's, with the behaviour the inventory lists kept or improved.

### 7.2 Phase 0: prerequisites

Small, independent changes, each released on its own:

- Fluxx: licence MIT; Symfony floor 7.4; PHPStan, PHP-CS-Fixer and Deptrac added (with a baseline
  for what exists).
- Tollbooth: Composer name `sevj/tollbooth` (done in 0.26.0).
- `sevj/switchyard`: the shared CI workflow, called by Fluxx and Tollbooth.
- Demo host, first version: today's Fluxx and Tollbooth installed side by side, with workers and
  demo data. It is the reference for the screenshots of the next phases.

Done when both products are green in CI and run on the demo host.

### 7.3 Phase 1: UI and kit 0.1, extracted from Tollbooth

- Move into `sevj/switchyard-ui`: tokens and stylesheet (prefixed `sy-`, in `@layer switchyard`),
  fonts, icons, the script, asset serving, Twig helpers, locale, signed forms, the building blocks
  Tollbooth already has.
- Move into `sevj/switchyard-kit`: the shell, the product and navigation providers.
- Tollbooth's next minor uses both for all of its dashboard.
- **No visual change**: screenshots of every Tollbooth screen, both themes, before and after, on the
  demo host, must match.

Done when Tollbooth on the kit is released and its screenshots are unchanged.

### 7.4 Phase 2: kit 0.2, ready for Fluxx

- **Look first**: the mockup gains the screens it lacks (workflow detail with its step graph,
  statistics, step run detail, runtime, users, login) and is validated before code.
- Building blocks from the inventory's gaps (2.2): HTML table with mobile cards, numbered
  pagination, full status palette, step-type tones, lazy panels, polling indicator, icons, login
  page and user area.
- Security (section 5): users moved from Fluxx, permissions voter, compatibility paths.

Done when the kit's blocks are covered by its own reference page and screenshots.

### 7.5 Phase 3: Fluxx on the kit, screen by screen

Work on one branch, released as **one Fluxx minor** at the end, so production never shows a mix of
old and new screens. Pre-releases (`1.x.0-beta.N`) let kino follow along.

Order, from the least to the most risky:

1. shell, navigation, login, user area;
2. workflows list, runs catalog, active runs;
3. statistics, users and user form, configuration;
4. system health (Fluxx's own checks, linked to the suite health page);
5. step run detail, run detail;
6. workflow detail (tabs);
7. runtime.

For each screen: every item of its inventory section checked, before and after screenshots, live
behaviour checked with work in progress, both languages, both themes. The old stylesheet and
scripts are deleted only when no screen uses them.

Done when Fluxx's release passes the release check (6.6) on every page.

### 7.6 Phase 4: suite features

- Suite bar (launcher, `⌘K` search across products, health state, user menu), suite health page
  and its JSON endpoint.
- Kit 1.0.

Done when the demo host shows one back office for both products.

### 7.7 Phase 5: pilot on kino

- kino installs both products on the kit (coordinated with whoever maintains kino's integration).
- Success criteria from 1.7: one look, the suite bar and one health page; the second product needed no
  layout, asset or security work in kino; one cross-product flow followed end to end.

### 7.8 Phase 6: Headway

- Built on the kit from its first line, no migration needed ([headway.md](headway.md)).
- First cross-product flow: Headway → Fluxx (3.5), with contracts 1.0.
- Then Tollbooth → Fluxx.
- Packagist publication of every package (6.3).

Signalbox and Flagman come after Headway, in an order still to decide.

### 7.9 Risks

- **Fluxx is in production**: the one-branch, one-release approach and the compatibility paths
  (5.3, 5.4) keep hosts working; the betas give kino time to report problems.
- **Tollbooth drifting while the kit is extracted**: phase 1 is short and blocks other Tollbooth UI
  work until it ships.
- **Runtime and workflow detail** carry the most behaviour in JavaScript: they come last, when the
  kit's live and lazy blocks are proven on simpler screens.
- **Scope creep**: no new feature in phases 1 and 3. Ideas found along the way go in a list for
  after.
