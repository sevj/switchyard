# Fluxx back office: feature inventory

No-regression checklist for the redesign of the Fluxx back office onto the Switchyard UI kit.
Source: `C:\Users\jorda\dev\fluxx` at **v1.23.3** (commit `43eed94`, "Release 1.23.3"; the brief said 1.23.1). Everything below was read from the code (routes, controllers, `src/Ui`, templates, JS, CSS, translations). Points the code leaves open are marked **Unclear**.

Conventions:
- **USER** = `ROLE_FLUXX_USER`. **ADMIN** = `ROLE_ADMIN`. Role hierarchy (prepended by `FluxxExtension`): `ROLE_ADMIN` ⊃ `ROLE_FLUXX_USER`. Assignable roles in the UI: `ROLE_FLUXX_USER`, `ROLE_ADMIN` (`ROLE_USER` is implicit and hidden).
- **ACTIVE** statuses = `pending, relaunched, retrying, waiting, running` (`WorkflowRunStatus::isActive()`).
- **UI-RELAUNCHABLE** = `failed, partially_failed, cancelled`: the list hard-coded in the templates for the full-run relaunch button. The domain rule `isRelaunchable()` is wider (it adds `completed`, `completed_with_warnings`). See "Surprises".
- Every POST action checks a CSRF token. Most also accept a `_redirect` field, validated by `Http\InternalRedirectTarget`: same-origin absolute path only, no scheme, no `//` or `/\` prefix. The redesign must keep sending `_redirect`, or the user lands on the controller's fallback page.
- Date formats are hard-coded in the templates: `Y-m-d H:i`, `d/m H:i`, `H:i:s`, `Y-m-d H:i:s`. Durations go through the `fluxx_duration` Twig filter (`Ui\DurationFormatter`). Memory is shown as `bytes / 1048576` MB, with 1 or 2 decimals depending on the screen.

---

## 0. Route map

| Route name | Path | Method | Role | Controller | Renders |
|---|---|---|---|---|---|
| `fluxx_home` | `/fluxx` | GET | USER | `HomeController` | redirect → `fluxx_workflow_index` |
| `fluxx_settings_redirect` | `/fluxx/settings` | GET | – | `RedirectController` (config/routes.yaml) | 301 → `/fluxx/configuration?tab=daily_recap` |
| `fluxx_login` | `/fluxx/login` | GET, POST | public | `LoginController` | `security/login.html.twig` (redirects to workflows if already logged in) |
| `fluxx_logout` | `/fluxx/logout` | GET, POST | – | `LogoutController` (firewall handles it) | – |
| `fluxx_workflow_index` | `/fluxx/workflow` | GET | USER | `WorkflowDashboardController` | `workflow/index.html.twig` |
| `fluxx_workflow_show` | `/fluxx/workflow/{code}` | GET | USER | `WorkflowDetailController` | `workflow/show.html.twig` (404 if the workflow is unknown) |
| `fluxx_workflow_tab_show` | `/fluxx/workflow/{code}/tab/{tab}` | GET | USER | `WorkflowDetailTabController` | fragment `_tab_steps` / `_tab_executions` / `_tab_statistics` (404 for any other tab) |
| `fluxx_workflow_run_show` | `/fluxx/workflow/{workflowCode}/run/{runId}` | GET | USER | `RunDetailController` | `workflow/run_show.html.twig` (404 if not found) |
| `fluxx_workflow_step_run_show` | `/fluxx/workflow/{workflowCode}/run/{runId}/step/{stepCode}` | GET | USER | `WorkflowStepRunDetailController` | `workflow/step_run_show.html.twig` (`?iteration=N` for a loop batch) |
| `fluxx_workflow_run_cancel` | `…/run/{runId}/cancel` | POST | ADMIN | `WorkflowRunCancelController` | redirect (`_redirect` or workflow show) |
| `fluxx_workflow_run_relaunch` | `…/run/{runId}/relaunch` | POST | ADMIN | `WorkflowRunRelaunchController` | redirect (`_redirect` or workflow show); mode `full` |
| `fluxx_workflow_step_run_relaunch` | `…/run/{runId}/step/{stepCode}/relaunch` | POST | ADMIN | `WorkflowStepRelaunchController` | redirect (`_redirect` or step run show); mode `step`, optional `iteration` |
| `fluxx_workflow_run_report_rebuild` | `…/run/{runId}/report/rebuild` | POST | ADMIN | `WorkflowRunReportRebuildController` | redirect (`_redirect` or run show `?tab=report`) |
| `fluxx_run_index` | `/fluxx/runs` | GET | USER | `RunCatalogController` | `runs/index.html.twig` |
| `fluxx_run_index_poll` | `/fluxx/runs/poll` | GET | USER | `RunCatalogPollController` | fragment `runs/_run_catalog_content.html.twig` |
| `fluxx_run_active` | `/fluxx/runs/active` | GET | USER | `ActiveRunsController` | `runs/active.html.twig` |
| `fluxx_run_active_poll` | `/fluxx/runs/active/poll` | GET | USER | `ActiveRunsPollController` | fragment `runs/_active_runs_content.html.twig` |
| `fluxx_statistics_index` | `/fluxx/statistics` | GET | USER | `GlobalStatisticsController` | `statistics/index.html.twig` |
| `fluxx_runtime_index` | `/fluxx/runtime` | GET | ADMIN | `RuntimeDashboardController` | `runtime/index.html.twig` (empty shell, JS-filled) |
| `fluxx_runtime_snapshot` | `/fluxx/runtime/snapshot` | GET | ADMIN | `RuntimeSnapshotController` | JSON, `no-cache, no-store` |
| `fluxx_runtime_lock_release` | `/fluxx/runtime/run/{runId}/lock/release` | POST | ADMIN | `RuntimeLockReleaseController` | redirect → runtime |
| `fluxx_runtime_self_heal` | `/fluxx/runtime/self-heal` | POST | ADMIN | `RuntimeSelfHealController` | redirect (`_redirect` or runtime) |
| `fluxx_system_health` | `/fluxx/health` | GET | ADMIN | `SystemHealthController` | `runtime/health.html.twig` |
| `fluxx_user_index` | `/fluxx/users` | GET | ADMIN | `UserDashboardController` | `user/index.html.twig` |
| `fluxx_user_create` | `/fluxx/users/new` | GET, POST | ADMIN | `UserCreateController` | `user/form.html.twig` (mode `create`) |
| `fluxx_user_edit` | `/fluxx/users/{id}/edit` | GET, POST | ADMIN | `UserEditController` | `user/form.html.twig` (mode `edit`) |
| `fluxx_user_toggle` | `/fluxx/users/{id}/toggle` | POST | ADMIN | `UserToggleController` | redirect → users |
| `fluxx_user_delete` | `/fluxx/users/{id}/delete` | POST | ADMIN | `UserDeleteController` | redirect → users |
| `fluxx_configuration_index` | `/fluxx/configuration` | GET, POST | ADMIN | `ConfigurationController` | `configuration/index.html.twig` |
| `fluxx_favicon_asset` | `/fluxx/assets/favicon.png` | GET | public | `FaviconAssetController` | `favicon.png` (repo root) |
| `fluxx_logo_asset` | `/fluxx/assets/logo.png` | GET | public | `LogoAssetController` | `logo.png` (repo root) |
| `fluxx_workflow_stylesheet` | `/fluxx/assets/workflow-index.css` | GET | public | `WorkflowStylesheetController` | `src/Resources/public/styles/workflow-index.css` (3958 lines) |
| `fluxx_script_asset` | `/fluxx/assets/scripts/{script}.js` | GET | public | `ScriptAssetController` | allowlist: `theme, clickable-rows, workflow-detail, runtime-monitor, workflow-groups, run-catalog, run-active, run-detail, run-report`; 404 otherwise |

Counts: **14 full HTML pages** on 13 templates (user create and user edit share `user/form`), **4 fragment/JSON endpoints** for live refresh and lazy tabs, **11 POST actions** (login and logout included), **4 asset routes**, **2 redirects**.

Asset serving: every asset is served by a controller with `Cache-Control: public, max-age=31536000, immutable`, and cache-busted with `?v={{ fluxx_asset_version() }}` (`Ui\AssetVersion`, computed from the asset files). The host has no build step and no `assets:install`.

---

## 1. Layout shell (`base.html.twig`, `_navigation.html.twig`)

- `<html lang>` = request locale; `data-theme="dark"` by default.
- `<head>`: title block (default "Fluxx"), favicon route, `theme.js` (loaded synchronously, before the CSS, to avoid a flash of the wrong theme), stylesheet route, `scripts` block.
- `<main class="page{page_class}" {main_attributes}>`: blocks `navigation`, `flashes`, `body`. Pages override `page_class` (`page-login`, `page-runtime`) and `main_attributes` (runtime puts ~60 `data-runtime-*` attributes there).
- **Top bar** (`.fluxx-topbar`):
  - Logo (`fluxx_logo_asset`), links to `fluxx_workflow_index`.
  - Main links (everyone): Workflows (`fluxx_workflow*`), Runs (`fluxx_run_index*`), Active runs (`fluxx_run_active*`), Statistics (`fluxx_statistics*`).
  - Admin links (shown when `is_granted('ROLE_ADMIN')`), after a separator: Runtime, Health, Users, Configuration.
  - Active state: `current_route starts with prefix` → `.is-active` + `aria-current="page"`. Because of the prefix match, Workflows stays active on workflow, run and step-run pages, since all their routes start with `fluxx_workflow`.
  - Right side: theme toggle (moon/sun icon), the user's identifier (email) with a title tooltip, Logout button (GET link to `fluxx_logout`). Shown only when `app.user` is set.
- **Flashes**: every `app.flashes` group is rendered as `.flash.flash-{type}`, with `message|trans`. Types used: `success`, `error` (CSS also has `flash-warning`). Some messages are raw exception text, so untranslated English.
- The login page empties the `navigation` and `flashes` blocks.

### Theme handling (`theme.js`)
- Two states, `dark` (default) and `light`, stored in `localStorage['fluxx-theme']`. Falls back to the default if storage is unavailable.
- Sets `documentElement.dataset.theme` before render. `[data-theme-toggle]` buttons flip it and save it. Removes `data-theme-variant` (a legacy attribute).
- CSS: `:root[data-theme="light"]` overrides; the icon switches with `.icon-when-dark` / `.icon-when-light`. No `prefers-color-scheme` support.
- Tollbooth has three states instead (auto/light/dark, `localStorage['tollbooth.theme']`, follows `prefers-color-scheme`). The suite needs one key and one model.

### Responsive / a11y
- `@media (max-width: 900px)`: tables collapse into cards; every `<td>` carries a `data-label` used as its caption. Must be kept.
- `@media (prefers-reduced-motion: reduce)` is handled.
- Clickable rows carry `tabindex="0" role="link"` and respond to Enter and Space.

---

## 2. Login: `fluxx_login`, `security/login.html.twig`
- No nav, no flashes. Centered panel: logo, heading, subtitle.
- Error: `.login-error`, `error.messageKey|trans(error.messageData, 'security')` (Symfony security domain).
- Form POST (the firewall's form_login): hidden `_csrf_token` = `csrf_token('authenticate')`, `_username` (email, prefilled with `last_username`, required, autofocus, `autocomplete=username`), `_password` (required, `current-password`), primary submit with the log-in icon.
- Not in Tollbooth, which has no login of its own (the host firewall protects it). **The kit must provide a login screen, or Fluxx keeps its own.**

---

## 3. Workflows list: `fluxx_workflow_index`, `workflow/index.html.twig`
Scripts: `clickable-rows`, `workflow-groups`.
- **Header**: title; GET search form (`q`, label, placeholder, Search button, Reset link shown only when `q` is set); counter "from–to of total".
- **Search** (`Ui\WorkflowCatalog::matchesSearch`): case-insensitive substring over name, code, source system, target system, description, category. Runs in memory over the workflow definitions.
- **Sort**: categorised workflows first, by category (case-insensitive), then uncategorised ones. **Unclear**: the secondary sort (probably by name; the comparator was not read to the end).
- **Pagination**: 50 per page (`DEFAULT_PER_PAGE`), `?page=` and `?q=` kept. Prev/next plus **every** page number (`range(1, totalPages)`, no windowing). Disabled ends get `.is-disabled` + `aria-disabled`. Shown only when totalPages > 1. Same pattern on all paginated lists.
- **Table**, 8 columns: Workflow (name + description, link) · Code · Source system (chip, source tone) · Target system (chip, target tone) · Executions · Errors (`.is-zero` when 0) · Last execution (`Y-m-d H:i` or "Never") · Last error (red, or "No error").
- **Category groups**: one header row per category (`workflow-group-header`, or "Uncategorized"), with a chevron, the title and an item count. **All groups start collapsed**: items are rendered with `hidden`. `workflow-groups.js` toggles a group on a click on its button or its row, and on Enter/Space; it keeps `aria-expanded` in sync. Nothing is persisted.
- Item rows are clickable (`data-row-href` → workflow show).
- **Empty**: "No workflow" or "No result for %query%".

## 4. Workflow detail: `fluxx_workflow_show`, `workflow/show.html.twig`
Script: `workflow-detail.js`.
- **Header**: name, code (hero), category chip (if any), description (if any), Back button (→ workflows). The executions polling controls also sit here, hidden unless the Executions tab is active.
- **Definition card**: Systems group (source and target chips); Executions group (execution count, error count in red when > 0, last execution / "Never", last error / "No error").
- **Tabs** (`[data-tabs]`, buttons, `aria-selected`, `aria-controls`): Steps · Executions · Statistics. **Each tab is loaded over AJAX** from `fluxx_workflow_tab_show` (`data-tab-base-url` with a `__tab__` placeholder), on first activation:
  - Placeholder while loading: `.empty` "Loading…"; on failure: "Unable to load this tab".
  - Initial tab: `?tab=` if valid, else the last tab stored in `sessionStorage['fluxx-workflow-detail-tab:{pathname}']`, else `steps`.
  - Pagination links, range links and the reset link carry `data-tab-nav` and are intercepted: the target tab reloads in place (`force`, `url`). Filter forms carry `data-tab-form` and are intercepted too: empty values are dropped from the query string.
  - The browser URL never changes (no `pushState`): a filtered or paginated tab state cannot be shared or bookmarked.
  - **Without JS the page shows "Loading…" forever.**
- **Executions polling**: every **1000 ms**, and only while the Executions tab is active. Pause/resume button (`aria-pressed`, label swap, pause/play icons); state badge (Loading → Live in green / Error / Offline in red; Offline when `fetch` throws a `TypeError`); spinner shown while polling is on; "last refresh" time, or "Refresh failed". The on/off state is kept in `sessionStorage['…:executions-polling-enabled']`. A generation counter cancels stale timers.

### 4a. Tab Steps (`_tab_steps.html.twig`)
- Step graph (`_step_graph.html.twig`) of the workflow.
- One **loop frame** per loop (`workflow-loop-frame`): ↻ glyph, name, the "Loop" kind, parameters (max iterations; "in flight N" when pipelined, else "sequential"; "pruned" if `pruneCompletedIterations`), the loop's inner graph, and the footnote "repeats".

### 4b. Tab Executions (`_tab_executions.html.twig`)
- Heading + counter "from–to of total".
- **Filter form** (GET, `data-tab-form="executions"`): `q` search; `status` (all + the 10 statuses, **without `payloads_pruned`**); `errors` = all | with | without; `from` / `to` dates (`Y-m-d`; `to` means end of day); hidden `range` (keeps the statistics range). Apply button (search icon); Reset button (shown only when `hasActiveFilters`).
- Search SQL (`WorkflowRunRepository`): case-insensitive LIKE on runId, workflowName, sourceSystem, targetSystem, trigger, batchId, errorMessage, lockKey.
- **Status legend**: a dot plus a label for 9 statuses (without `partially_failed` and `payloads_pruned`).
- **Table**: Run (runId link → run show; "sync" chip with a tooltip if `synchronous`) · Trigger (chip) · Status (badge) · **Step statuses**: a miniature of the workflow's step graph per run (SVG edges plus one card per step: status dot, type pill, name, "duration · memory"; the card links to the step run; its tooltip lists name, type, status, processed/success/errors, duration, memory, idempotence key or "idempotent", "deduplicated from run X") · Dates (created / started or "Not started" / finished or "Not finished", `d/m H:i`) · Actions (column shown only for ADMIN).
- **Actions** (ADMIN): **Relaunch** when the status is UI-RELAUNCHABLE (POST relaunch, `_redirect` = workflow show `?tab=executions`, **no confirmation**); **Cancel** when ACTIVE (POST cancel, `confirm()` with `workflow_show.cancel_confirm`, danger button).
- Pagination: 10 per page (`WorkflowDetails::DEFAULT_PER_PAGE`), keeps page, range, q, status, errors, from, to.
- Empty: "No execution".

### 4c. Tab Statistics (`_tab_statistics.html.twig`)
- `_statistics_chart` with `range_route = fluxx_workflow_tab_show` and `range_tab_nav = statistics`.
- If not empty, **per-step metrics table**: Step (name + code) · Avg duration · Failures (red when > 0) · Retries · Idempotence hits · Executions.

## 5. Run detail: `fluxx_workflow_run_show`, `workflow/run_show.html.twig`
Scripts: `clickable-rows`, `run-detail` (**only when the run is ACTIVE**), `run-report`.
- **Header**: title, runId (hero).
  - **Live polling** (only when ACTIVE): interval **2000 ms** (`data-run-detail-poll-interval`, minimum 1000). It fetches the page itself (`window.location.href`), parses it, and swaps `[data-run-detail-content]`. It keeps the horizontal scroll of `.workflow-list` areas, skips the swap while the user is selecting text in the content, and replaces `[data-run-detail-actions]` only when `data-run-status` changed. **Once the run is finished** (the response has no `[data-run-detail]`), polling stops and the controls are removed. Pausing or submitting an action stops the timer. Pause/resume is persisted in `sessionStorage['fluxx-run-detail-polling-enabled:{path}']`. Badge states: Live / Error / Offline; "last refresh" time.
  - **Actions** (ADMIN): Relaunch when UI-RELAUNCHABLE (no confirmation); **Rebuild report** when `reportRebuildable` (completed, completed_with_warnings, or payloads_pruned under conditions; see `RunReportBuilder::isReportableWith`); Cancel when ACTIVE (`confirm()`). Every action sends `_redirect` = this run page (the rebuild form sends `?tab=report`).
  - Back button → workflow show.
- **Tabs** Execution | Report: plain links (`?tab=execution|report`, `aria-current`), shown **only when a stored report exists**. Default tab (`RunDetails::resolveTab`): `report` when the status is `completed_with_warnings` and a report is stored, else `execution`.
- **Execution tab** (`[data-run-detail-content]`):
  - Overview card, three groups:
    - *Workflow*: name + code (link), run id + sync chip, status badge, trigger chip, source and target chips, batch id (if any).
    - *Execution*: when the run is a relaunch: original run (link) + relaunch mode label, restart step, relaunch trigger, reason, operator. "Relaunched as" rows (link + status badge) for each child relaunch. Lock scope (label) and lock key (or "n/a"). Created / started / finished. A *Cancellation* subgroup when present (trigger, reason, operator, cancelled at).
    - *Summary*: step count, processed, success, errors (red).
  - Launch parameters, if any: a `<pre>` JSON block.
  - Error box, if any: error-category badge (technical → `warning` tone, business → `failed` tone), error code, error class, occurred at, message, pretty-printed JSON context.
  - **Timeline** (`_run_timeline.html.twig`).
  - **Steps table**: # (or ↻ for a loop batch summary) · Step (name + code link; "N batches" meta with a help tooltip for loop summaries) · Started (`H:i:s` or "Not started") · Type (tone pill) · Status (badge, plus "N failed / N active batches" for summaries) · Processed · Errors (red) · Duration ("avg X" plus "max Y" for summaries, or "n/a") · Memory (MB, 2 decimals, or "n/a"). Rows are clickable → step run. Empty: "No step".
- **Report tab**: `_run_report.html.twig` (see §5b).

### 5a. Timeline (`_run_timeline.html.twig`, `_run_timeline_row.html.twig`, `_run_timeline_loop.html.twig`)
- Heading + window `start → end` (`H:i:s`). When live: a "Live" badge and "now" as the end.
- Empty, without timing: "No timing yet".
- **Row**: indentation by `level` (capped at 10), status dot, name + code link; a "preserved" chip when relevant (report). Track: "not started" text when pending, else a bar positioned at `left%` / `width%` (step tone + status bar class, `is-running` animation). Its label (duration, or "running…") sits inside the bar, or outside when the bar is under 8 % wide (placed before the bar when it ends past 88 %). The tooltip shows name, status and duration. The bar links to the step run.
- **Loop block**, under a loop's row:
  - One lane per inner step: segments per iteration on the run's time axis, labelled with the iteration number, linking to the step run `?iteration=N`; tooltip "iteration / step / status / duration".
  - `<details>` "N completed / N opened iterations" (open by default when an iteration failed or there are ≤ 6 entries), with a "failed at N" badge. List of entries (completed ranges folded "batches A–B", or a single "batch N") with a status badge, a preserved chip, one dot per inner step, and an error excerpt (120 chars, full text in the tooltip).
  - **Relaunch from batch N** button (ADMIN, run status in completed, completed_with_warnings, failed, partially_failed, cancelled, entry status `failed`): POST step relaunch on the loop code with `iteration`; `_redirect` = run page; no confirmation.

### 5b. Run report (`_run_report.html.twig`, `run-report.js`)
- **No stored report**: warning box. ADMIN and rebuildable → "unavailable" message + Rebuild button. Otherwise a read-only message, plus the CLI hint `fluxx:run:report {runId}` when rebuildable.
- **Report**: title, "built at"; meta line (status badge, started → finished, workflow name, code, trigger chip).
- **Report sub-tabs** (`[data-report-tabs]`, hash anchors `#report-{id}`): Overview · Objects (count) · Links (count, if any) · Checks (deviation count, tone `completed-with-warnings` or `completed`, if any) · Anomalies (count, if any) · Performance · one tab per custom section (`RunReportSectionInterface`, tagged `fluxx.run_report_section`; tone `failed` when unavailable).
  - `run-report.js`: shows one panel at a time from `location.hash`; a hash that points inside a panel opens that panel, scrolls to the target and adds an `is-highlighted` flash; follows `hashchange`. **Without JS every panel is shown, one after another.**
- **Overview panel**: KPI tiles (duration, written, links, rejected, excluded; each with an optional tone and a hint) + summary lines: checks "ok / deviations" (link to `#report-checks`), anomalies count (link), critical path duration · share (link to performance).
- **Objects**: table Object · Read · Excluded · Written · Created · Rejected (red when not 0) · Duration · Rate. Empty state + footnote.
- **Links**: table Link (+ source) · Read · Excluded · Written · Removed · Rejected · Duration · Rate + footnote.
- **Checks**: subject × column grid (✓ ok with a tooltip; a deviating cell shows the actual value and links to `#report-check-{i}`; "—" when absent) + note; deviation cards (subject · name, "expected X / found Y", hint, sample codes, step code); `<details>` "N checks without deviation".
- **Anomalies**: warning box for unreadable step reports (step + message); `<details>` per anomaly (kind badge with tone, title, source, count; key/value lines; "N hidden lines" note). Empty state.
- **Performance**: legend (critical path / other); timeline rows (bar label "duration · rate", `is-critical` class, preserved chip); "N short steps hidden (N preserved)" note; three cards: critical path (chain of steps with durations, total · share), longest step (name, duration, code, processed, rate), memory peak (value, step name and code).
- **Custom sections**: title + subtitle; unavailable warning (+ message); empty; lines with an optional status badge (tone), a label and a detail.
- `RunReportView::ABSENT` is the placeholder for missing values.

## 6. Step run detail: `fluxx_workflow_step_run_show`, `workflow/step_run_show.html.twig`
No script.
- **Header**: step name, step code. Loop batch meta (chip "batch N of loop X", loop cursor JSON). Poll meta when `pollAttempts > 0` (chip "N attempts", « poll message »).
- **Header actions**: Cancel run (ADMIN, workflow status ACTIVE, `confirm()`, `_redirect` = this page) · "Retry step", an anchor to `#manual-operations` (ADMIN and `canRelaunch`) · a button with the runId → run page · Back → workflow show.
- `canRelaunch` = `WorkflowRunStatus::isRelaunchable()` on the **run** status: completed, completed_with_warnings, failed, partially_failed, cancelled.
- **Overview**, three groups:
  - *Workflow*: name + code, run link, trigger, source, target.
  - *Step* (tinted with the step tone): type pill, step status badge.
  - *Execution*: workflow status badge; relaunch ("run X · mode"); lock scope and key; processed, success, errors; duration; memory peak; retry count; last and next retry; created, started, finished; idempotence key; deduplication status (`none | applied | deduplicated`); deduplication source ("run X / step Y"). Every missing value shows "n/a", "Not started" or "Not finished".
- **Error box**: same as the run page.
- **Checks** (check steps): if the report is unreadable → error box; else a table Name (subject · name + hint) · Outcome (`ok` → completed badge, `deviation` → completed-with-warnings badge) · Expected · Actual · Samples (code chips or "—").
- **Manual operations** `#manual-operations` (ADMIN and `canRelaunch`): POST step relaunch. An inner step of a loop relaunches **its loop** from this batch (`stepCode` = `loopCode`, hidden `iteration`, help text). Optional `reason` textarea; **required confirmation checkbox**; primary "Retry step" button; `_redirect` = this page.
- **Metadata**: `<details>` with pretty JSON, or the empty state.
- **Payloads**, two columns (Input / Output), one card per payload: `#id` chip, sequence, "shared ×N" chip (output); target steps (output); records, format, storage mode; raw size and stored size (MB, 2 decimals); compression %; content hash (12 chars…); created. `<details>` payload metadata JSON; `<details>` payload content (snapshot JSON). Empty states for each side.
- Step type tone: `step-tone-{tone}` class, or inline CSS variables `--step-tone-text` / `--step-tone-bg` for custom hex colors (`StepTypeDefinition::toneStyle`).

## 7. Runs catalog: `fluxx_run_index`, `runs/index.html.twig` + `runs/_run_catalog_content.html.twig`
Scripts: `clickable-rows`, `run-catalog`.
- **Header**: title + polling controls. `run-catalog.js` polls `fluxx_run_index_poll` with **the current query string** (filters + page) every **1000 ms** (minimum 1000) and replaces `[data-run-catalog-content]`. Pause/resume persisted in `sessionStorage['fluxx-run-catalog-polling-enabled:{path}']`. Live/Error/Offline badge; refresh time or "Refresh failed". **Polling stops** as soon as a `[data-run-catalog-action]` button is clicked or an `.execution-action-form` is submitted, so a row is not swapped out under the click.
- **Filters** (GET): `q`; `workflow` (select of `workflowChoices`); `status` (10 statuses, no `payloads_pruned`); `errors` all | with | without; `from` / `to`. Apply; Reset (when `hasActiveFilters`).
  - Hidden query parameters: `source`, `target` are accepted by `WorkflowRunFilterFactory` but have **no UI control**.
- Counter "from–to of total"; 20 per page; sorted by `createdAt` DESC.
- **Table**: Run (first 8 chars of the runId, full id in the tooltip; sync chip) · Workflow (name or code + "code · category", link → workflow) · Flow (source chip → target chip; trigger below) · Status (badge; **warning count badge** when > 0; **lock icon** with the key in its tooltip when there is a lockKey and the status is ACTIVE) · Timing (created `d/m H:i` + duration, "< 1 s", "Not started" or "Not finished"; the full created/started/finished dates in the tooltip) · Error (one-line preview, full text in the tooltip, or "-") · Actions (ADMIN: Relaunch when UI-RELAUNCHABLE, no confirmation; Cancel when ACTIVE with `confirm()`; `_redirect` = `/fluxx/runs` **without the filters**).
- Rows are clickable → run show. Pagination keeps every filter.
- Empty: "No run", or "No run matches these filters".

## 8. Active runs: `fluxx_run_active`, `runs/active.html.twig` + `runs/_active_runs_content.html.twig`
Scripts: `clickable-rows`, `run-active`.
- Polling: same engine as the catalog (`run-active.js`, a near-copy of `run-catalog.js`): `fluxx_run_active_poll` every **1000 ms**, replaces `[data-run-active-content]`, pause/resume in sessionStorage, Live/Error/Offline badge, refresh time. No action interception, since this page has no actions.
- **Summary**: three counters (active runs, running steps, busy workers).
- **Run cards** (`ActiveRunBoard`: at most 50 started active runs, sorted by startedAt/createdAt DESC), each clickable → run show:
  - Title: workflow name (link → workflow), runId (link), status badge, **"Orphaned" badge** (`failed` tone, with a tooltip) when no live worker holds the run and its last activity is older than `staleLockTimeoutSeconds`.
  - Meta: source → target chips, trigger chip, lock chip (icon + key), elapsed duration.
  - **Current steps**, each a tinted card: pill (↻ for a loop, ⏳ for waiting, activity icon otherwise) + name; elapsed time ("since").
    - Loop: "iteration X/total" or "iteration X", "N done", in-flight chips (code + iteration count), "waiting for work" (idle), "failed at N", a progress bar.
    - Waiting (poll): attempts, "next at H:i:s", « message » (80 chars).
    - Reported step progress: a bar + label + "done / total".
  - Worker names (server icon).
  - Overall progress bar: green fill + a red failed segment (failed / total); label "X / Y steps" + "N failed".
- Empty: "No active run".
- **Activity feed**: the last 40 step-run events; time `H:i:s`, kind badge (`completed`, `failed`, `running`, `retrying`, `waiting`, `pending`), step name, run link, error excerpt (90 chars…). Empty: "No recent activity".

## 9. Statistics: `fluxx_statistics_index`, `statistics/index.html.twig`
- Overview card; the subtitle changes when a workflow is selected.
- Filter: `workflow` select, **auto-submitted on change** (`onchange="this.form.requestSubmit()"`), with a `<noscript>` Apply button. Hidden `range` keeps the current range.
- `_statistics_chart` with `range_route = fluxx_statistics_index` (+ the `workflow` param).

### `_statistics_chart.html.twig` (shared by global statistics and the workflow Statistics tab)
- Range links: `week` (7 daily buckets), `month` (default; daily buckets), `year` (12 monthly buckets). `.is-active` on the current one. `data-tab-nav` when inside the workflow tab.
- Empty: "No data for this period".
- Summary: total executions; total errors (error tone).
- Extended metrics: `statistics.metrics`, each with a tone class (`statistics-summary-item-{tone}`).
- Bar chart (pure HTML/CSS): y-axis ticks + gridlines; one group per bucket with an executions bar and an errors bar (heights in %); axis labels (translated weekday or month labels); the tooltip shows label, executions, errors.

## 10. Runtime: `fluxx_runtime_index`, `runtime/index.html.twig` + `runtime-monitor.js`
**The whole page is client-rendered** from `fluxx_runtime_snapshot` (JSON). Twig only provides an empty skeleton and every translated label as `data-runtime-label-*` on `<main>`, plus the lock-release URL template (`__RUN_ID__`) and its CSRF token.
- **Header**: state badge (Loading → Live / Error / Offline), pause/resume (persisted in `sessionStorage['fluxx-runtime-polling-enabled:{path}']`), spinner, refresh time (`snapshot.refreshedAt`).
- Polling: `setTimeout` chain every **1000 ms** after each response, one request in flight at most, a generation counter. When `snapshot.ok` is false → error box (`[data-runtime-error]`) + Error badge. A network failure → "Refresh failed" + Offline badge.
- **Self-healing actions** (5 POST forms → `fluxx_runtime_self_heal`, each with its own CSRF token, `_redirect` = runtime, **no confirmation**):
  - `prune_workers`: delete stopped workers, mark workers with a heartbeat older than 120 s as stopped. Flash "deleted N / marked M".
  - `purge_dead_consumers`: Redis consumers idle ≥ 60 s. Flash "purged / skipped".
  - `reclaim_pending`: XCLAIM pending messages idle ≥ 60 s, 100 at most. Flash "claimed N to consumer X", or "no pending message".
  - `release_stale_locks`: locks with a heartbeat older than 120 s. Flash count, or "no stale lock".
  - `finish_orphan_runs`: re-dispatch lost loop steps and overdue waits first, then finish orphan runs. Flash "steps/runs redispatched, N finished", or "N finished", or "no orphan run".
- **Overview tiles** (5): backlog, in flight, consumers, active locks, oldest pending age.
- **Rate limiters** table, hidden when there is no limiter and no monitoring error: Name · Remaining "r / limit" · Usage (bar, warn ≥ 70 %, danger ≥ 90 %) · Retry (accepted, or duration + date) · Reset. A per-row error, or a whole-table error.
- **Queue**: transport, Redis stream, consumer group. With several transports: "name (backlog) → …" in worker read order.
- **Active locks** table: Workflow (name + code) · Run (id + status) · Scope · Key (+ business partition key) · Acquired · Actions: **Release lock** (POST `fluxx_runtime_lock_release`, `confirm()` through the `data-lock-release-confirm` attribute, intercepted on submit). Shows 10 rows, then "Load N more" buttons (by 10). Empty: "No active lock". Flash: "lock released" / "lock not found".
- **Workers** table (offline and stopped workers are filtered out): Name (+ host, PID) · State badge (processing/active → running, idle → pending, offline/stopped → failed) · Pending · Current message (a tinted step cell: type pill, step name, progress bar, workflow, "Run {id}", transport message id, message class; or "idle") · Runtime (duration + memory) · Last seen (date + idle time). Empty: "No worker".
- **Messages** table: Run (+ message id) · State (in_flight → running badge, queued → pending) · Workflow (name + code) · Step (tinted cell: type pill, name, code, duration / memory, error) · Consumer · Delivery count · Age (+ enqueued at). Load more by 10. Empty: "No message".
- Formatting is done in JS: durations as "x.x s", "m min ss s", "h h mm min"; memory in MB with 1 decimal; dates with `toLocaleString()` (the browser locale, not the app locale). All values are escaped with `escapeHtml`.

## 11. System health: `fluxx_system_health`, `runtime/health.html.twig`
- Header: overall state badge (`critical` → failed, `warning` → warning, else completed) + "Back to runtime".
- Left panel, **facts**: PHP, Symfony, environment, OPcache (warning tone when off), DB size, cache size, log size, disk, migrations. Each with a tone class `health-fact-row-{tone}`.
- Right panel, **checks**: snapshot, workers, queue pressure, queue latency, locks, alerts. Each is a card `health-check-{state}` with a state badge, a title and a detail.
- No polling, no actions.
- `SystemHealthView` also exposes `summary`, `metrics` (8 tone-coded metrics), `findings`, `workers`, `activeLocks`: **computed but not rendered**. A redesign may surface them, but nothing is lost if it doesn't.

## 12. Users: `fluxx_user_index`, `user/index.html.twig`
- Header: title, GET search `q` (email or display name, case-insensitive LIKE) + Reset, counter, **Add user** primary button → create.
- 10 per page, sorted by email ASC; pagination keeps `q`.
- Table: Email · Display name (or "—") · Roles (without `ROLE_USER`, comma-separated) · Status chip (enabled / disabled) · Created (`Y-m-d H:i`) · Actions, all icon-only with a title and aria-label:
  - Edit (pencil) → edit form.
  - **Toggle** enable/disable (power icon): POST, CSRF `fluxx.user.toggle.{id}:{enable|disable}`, **no confirmation**. Flash "enabled" / "disabled". An invalid token is silently ignored (no flash).
  - **Delete** (trash, danger): POST, `onsubmit confirm()`. Deleting **your own account** → 403 (AccessDenied, not a flash). The **last admin** cannot be deleted → error flash. An invalid token is silently ignored.
- Empty: "No user" or "No result for %query%".

## 13. User form: `fluxx_user_create` / `fluxx_user_edit`, `user/form.html.twig`
- Header: create or edit title + Back.
- Inline error box (`.form-error`) with the exception message, or the untranslated English "The security token is invalid, please retry.".
- Fields:
  - email: required + autofocus in create; **disabled + "email cannot be changed" hint** in edit.
  - display name (optional).
  - roles: checkbox list of the assignable roles + hint; sanitized server-side.
  - enabled checkbox: default on in create.
  - password: required in create; optional in edit, with the "leave empty to keep" placeholder; hint "8 characters minimum" (enforced by `UserManager`).
- Submit (save icon) + Cancel link. Success → flash `user_form.created` / `updated` + redirect to the list.
- Edit only: a divider + **Delete** danger form (`confirm()`).
- **Unclear**: whether demoting or disabling the last admin is refused (only `delete()` checks `countAdmins`; `update()` was not read in full).

## 14. Configuration: `fluxx_configuration_index`, `configuration/index.html.twig`
- Header: title + subtitle. Link tabs `?tab=runtime|daily_recap` (default `runtime`; an unknown value falls back to the default). The inactive section is rendered with `hidden`.
- **Runtime** form (POST, `_section=runtime`, CSRF `fluxx.configuration.runtime`), number inputs with min/max and help texts:
  - stale lock timeout (1–86400 s)
  - worker heartbeat timeout (1–3600 s)
  - health warning threshold (1–3600 s)
  - health critical threshold (1–86400 s)
  - max global retries (0–100)
- **Daily recap** form (`_section=daily_recap`):
  - two toggle cards: enabled; send an empty report
  - recipients (textarea, one per line)
  - sender (email)
  - subject prefix
  - timezone (free text)
- Save (primary). Success → flash "configuration saved". Validation error → error flash with the message. Then redirect back to the same tab. Unknown section → 404; bad CSRF → 403.
- `/fluxx/settings` is a 301 to the daily recap tab (legacy URL).

## 15. Email recap (not back office, keep as is)
- `templates/email/daily_workflow_recap.html.twig` + `.txt.twig`, sent by `Reporting\DailyWorkflowRecapMailer`, configured in §14.
- Inline-styled dark design (a table layout for mail clients), `html lang="en"` hard-coded, keys under `email_recap.*`. Not served by any route. Out of the UI kit's scope. Only an optional visual refresh later.

---

## 16. Shared partials and macros

| Partial / macro | Used by |
|---|---|
| `base.html.twig` | every page |
| `_navigation.html.twig` | every page except login (through `base`) |
| `_icons.html.twig` → `icons.icon(name)` (inline SVG): search, rotate-ccw, refresh-cw, arrow-left, arrow-right, pause, play, sun, moon, log-in, log-out, list, activity, bar-chart-3, x, heart-pulse, workflow, zap, alert-triangle, server, mail, users, shield, user-plus, save, pencil, power, trash-2, lock, settings | navigation, login, every list, detail page and form, active runs, runtime |
| `_statistics_chart.html.twig` | statistics index, workflow tab Statistics |
| `workflow/_step_graph.html.twig` | tab Steps (workflow graph + each loop graph). The executions tab **inlines its own copy** of the graph markup (mini cards per run), not this partial |
| `workflow/_run_timeline.html.twig` | run show (execution tab) |
| `workflow/_run_timeline_row.html.twig` | timeline, report performance panel |
| `workflow/_run_timeline_loop.html.twig` | timeline (under loop rows) |
| `workflow/_run_report.html.twig` | run show (report tab) |
| `workflow/_run_report_rebuild_form.html.twig` | run show header, report "unavailable" box |
| `workflow/_tab_*.html.twig` | `fluxx_workflow_tab_show` fragments, injected into workflow show |
| `runs/_run_catalog_content.html.twig` | runs index (initial render) + poll endpoint |
| `runs/_active_runs_content.html.twig` | active runs (initial render) + poll endpoint |

Scripts per page:

| Script | Pages | What it does | Endpoint |
|---|---|---|---|
| `theme.js` | all | dark/light toggle, localStorage | – |
| `clickable-rows.js` | workflows, run show, runs, active runs | document-delegated click and Enter/Space on `[data-row-href]`, ignoring a, button, input, select, textarea, summary, `[data-ignore-row-click]` (so it survives live refresh) | – |
| `workflow-groups.js` | workflows | collapse/expand category groups | – |
| `workflow-detail.js` | workflow show | lazy AJAX tabs, in-tab navigation and filters, executions polling (1 s) | `fluxx_workflow_tab_show` |
| `run-detail.js` | run show (active runs only) | self-refetch every 2 s, swaps content and actions, stops when the run is done | the page URL |
| `run-report.js` | run show | report sub-tabs from the hash | – |
| `run-catalog.js` | runs | polling 1 s, stops on action | `fluxx_run_index_poll` |
| `run-active.js` | active runs | polling 1 s | `fluxx_run_active_poll` |
| `runtime-monitor.js` | runtime | JSON snapshot every 1 s, renders every table, lock-release confirm, load-more | `fluxx_runtime_snapshot`, `fluxx_runtime_lock_release` |

Common polling UI contract (five pages): a state badge (Loading / Live / Error / Offline) + a pause/resume toggle (pause and play icons, `aria-pressed`, label swap) + a spinner while polling is on + a "last refresh" time or "Refresh failed". Pause is persisted per path in **sessionStorage**. Offline = `fetch` `TypeError`; Error = non-2xx.

---

## 17. Statuses and visual mapping

**Run status** (`WorkflowRunStatus`, labels `workflow_status.*`): `pending, relaunched, retrying, waiting, running, cancelled, completed, completed_with_warnings, failed, partially_failed, payloads_pruned`.
- Badge: `status-badge status-badge-{status with _ → -}`. CSS defines badges for every status **except `payloads-pruned`** (that one has a dot only; its badge falls back to the base style), plus the extras `status-badge-warning` and `status-badge-started`.
- Dot: `step-status-dot-{…}`, every status including `payloads-pruned`. Timeline bar: `step-status-bar-{…}` (no `payloads-pruned` and no `pending`).
- Rules: ACTIVE (cancel allowed); UI-RELAUNCHABLE (full relaunch button); `isRelaunchable` (step relaunch, loop-batch relaunch); `isCompleted` (report rebuildable; `payloads_pruned` sometimes).
- The status filter lists omit `payloads_pruned`; the executions legend also omits `partially_failed`.

**Step run status** (`WorkflowStepRunStatus`): the same set minus `partially_failed` and `payloads_pruned`, same classes.

**Loop run status**: `running, completed, completed_with_warnings, failed, cancelled`. Loop iteration entries use `status-badge-{status}` with the **raw** status (no `_ → -` replace; it works because the values used are single words: failed, completed, running).

**Active-feed kinds**: `completed, failed, running, retrying, waiting, pending` → `status-badge-{kind}`.

**Step types** (`step_type.*`, tone = the type code): read, splitter, transform, write, linker, join, check, loop (↻ glyph), poll (label "Wait", ⏳ glyph). Classes `step-tone-{tone}` + `step-tone-surface` / `step-tone-text` / `step-tone-pill`. Custom types from a `StepTypeProviderInterface` get `step-tone-custom`, or a hex color through the CSS variables `--step-tone-text` / `--step-tone-bg`.

**Error category** (`workflow_error_category.*`): technical → `status-badge-warning`; business → `status-badge-failed`.

**Relaunch mode** (`workflow_relaunch_mode.*`): full ("Full run"), step ("From step"), branch ("Single branch"), resume ("Resume of the steps that did not complete"). Only full and step can be triggered from the UI; branch and resume are displayed only.

**Lock scope** (`workflow_lock_scope.*`): workflow, workflow_source, workflow_source_target, workflow_business_partition. Shown as text.

**Deduplication**: none / applied / deduplicated (`step_run_show.deduplication_*`). **Check outcome**: ok → completed badge, deviation → completed-with-warnings badge. **Report severity**: blocking / warning (through tones). **Health state**: ok / warning / critical → completed / warning / failed badge. **Worker state**: processing / active / idle / offline / stopped (see §10). **Message state**: queued / in_flight. **User status chip**: `status-chip is-enabled|is-disabled`. **System chips**: `system-chip` (+ `-source`, `-target`, `-sync`, `-lock`).

---

## 18. i18n
- Domain `fluxx`; files `translations/fluxx.en.yaml` and `fluxx.fr.yaml` (903 lines each), registered by the bundle (`framework.translator.paths`). **Same key tree in both** (structure diff is empty).
- Top-level groups: navigation, settings, configuration, login, workflow_index, workflow_show, statistics_chart, statistics_index, run_index, runs_active, run_show, run_report, workflow_status, workflow_relaunch_mode, workflow_error_category, workflow_lock_scope, step_type, step_run_show, user_index, user_form, runtime_index, system_health, pagination, flash, email_recap.
- Login errors use the Symfony `security` domain.
- No locale switcher: the locale is the host request locale (`<html lang>`).
- Untranslated strings to keep in mind:
  - "The security token is invalid, please retry." (user forms)
  - exception messages in flashes and form errors
  - "Run " in the runtime worker cell
  - "MB" units
  - JS fallback labels (English)
  - runtime dates use the browser locale

---

## 19. Surprises and features at risk in a redesign
1. **Relaunch conditions differ by screen.** Full relaunch: failed, partially_failed, cancelled (templates). Step relaunch: also completed, completed_with_warnings (`isRelaunchable`). Loop-batch relaunch: the five finished statuses. Keep these lists exactly, or settle them on purpose.
2. **Confirmations are uneven.** `confirm()` on cancel, user delete and lock release. **None** on full relaunch, loop-batch relaunch, self-heal actions or user toggle. Step relaunch uses a required checkbox. All are inline `onclick`/`onsubmit` (not CSP-friendly), whereas Tollbooth uses `form[data-confirm]`.
3. **Reason fields.** The cancel and relaunch controllers accept `reason`, but only the step relaunch form offers it.
4. **The Runtime page is entirely JS-rendered HTML strings** fed by ~60 label data-attributes. Highest-risk screen: every column, tone, load-more and lock-release confirm lives in `runtime-monitor.js`.
5. **The workflow detail page needs JS** (lazy tabs; "Loading…" forever without it), and its tab, filter and page state never reaches the URL.
6. **Live-refresh details** that are easy to lose:
   - run detail stops when the run finishes, removes its controls, keeps horizontal scroll and does not swap content while the user is selecting text
   - the catalog stops polling when an action is clicked
   - each pause state is per path in sessionStorage
7. **Hidden or unrendered data.** `source` and `target` run filters have no UI. `SystemHealthView` metrics, findings, workers and locks are computed but not shown.
8. **Numbered pagination renders every page** (no windowing); Tollbooth has only cursor "older" pagination.
9. **`payloads_pruned`** has no badge style and is missing from the filters.
10. Categories start collapsed on the workflows list (no persistence).
11. Tables collapse into labelled cards below 900 px (`data-label`). Tollbooth draws lists with CSS-grid rows, not `<table>`s.

---

## 20. Building blocks the kit must provide for Fluxx

Tollbooth references: `src/Dashboard/Resources/views/*.twig`, `public/dashboard.css` (460 lines), `public/dashboard.js`. "Partial" means a related piece exists but does not cover Fluxx's needs.

| Block | Fluxx needs | Tollbooth equivalent |
|---|---|---|
| App shell + navigation | 4 main links + an admin-only group, prefix-based active state | **Yes**: `.app`, `nav.side`, `.nav` / `.nav.on` + `aria-current`, `.count`, `.sep`, `.side-foot` (layout.html.twig) |
| Brand / logo | PNG logo + favicon routes | Partial: `.brand` with an inline SVG, `favicon.svg` via `tb_asset()` |
| Current user + logout | identifier + logout | **No** (the host firewall owns auth) |
| Login screen | full page | **No** |
| Theme switch | dark/light (Fluxx) | **Yes**, richer: `.theme` + `[data-theme-choice]` auto/light/dark; the storage key must be unified |
| Page header + back button | title, code, chips, tool area | **Yes**: `.head`, `.hero`, `.hero-main`; `.top` + `.crumbs` for breadcrumbs (Fluxx has none: an opportunity) |
| Panel / section card | everywhere | **Yes**: `.panel`, `.ph` (panel head), `.panel-note` |
| KPI tile | statistics summary, active runs summary, runtime overview, report KPIs (tone + hint) | **Yes**: `.kpis` / `.kpi` (`.th`, `.value`, `.delta`, sparkline) and `.stats` / `.stat` (`.th`, `.v`, `.bad`). Tones: only `bad` and `good` seen |
| Key/value list | definition groups (run, step run, queue) | **Yes**: `.kv`, `.settings-kv` |
| Data table | many tables, `colgroup` widths, compact variant, responsive cards with `data-label`, horizontal scroll | Partial: CSS-grid rows `.tr` / `.th`, `.epl-table`, `.rq` rows. **No `<table>` styling, no mobile card mode** |
| Clickable row | `data-row-href` + keyboard | **No** (Tollbooth rows are plain links) |
| Collapsible table groups | workflow categories | **No** (`details.groups` is a group switcher, not the same thing) |
| Status badge (11 run statuses + warning) | everywhere | Partial: `.dot.ok/.warning/.critical/.info`, `.tag`, `.chip-tag`. **No full status palette** |
| Status dot | step statuses, legends | Partial: `.dot` with 4 states only |
| Step type tone pill/surface (9 tones + custom hex) | graph, tables, active runs, runtime | **No**: Fluxx-specific, but should live in the kit as a "tone" token system |
| Chip (system / source / target / sync / lock) | lists, detail pages | **Yes**: `.chip-tag`, `.tag`, `.code-tag` (`.chip` is a `<details>` menu in Tollbooth) |
| Monospace code / id | run id, codes | **Yes**: `.m`, `.code-tag` |
| Tabs, client-side | report sub-tabs (hash) | **Yes**: `.tabs.page-tabs` + `[data-tabs]` / `role=tab`, `data-tabs-hash` |
| Tabs, link-based | configuration, run Execution/Report | Partial: same look, server links (to confirm in the kit) |
| Tabs, lazy AJAX + polling | workflow detail | **No** |
| Segmented range selector | week / month / year | **Yes**: `.segs` / `.seg.sel` |
| Filter bar | search + selects + dates + apply/reset | **Yes**: `form.filters`, `.flt`, `.field`. Global client search `.search` + `[data-search]` (different purpose) |
| Numbered pagination | 4 lists | **No** (cursor only: `.list-foot` with an "older" link) |
| Empty state | everywhere | **Yes**: `.empty` |
| Flash / notice | success + error | Partial: `.notice` `role=status` with `.dot.ok`; no error variant seen |
| Buttons | primary, secondary, danger, compact, icon-only | **Yes**: `.btn`, `.btn.pri`, `.btn.dng`, `.btn.sm` (icon-only to check) |
| Confirm form button | cancel, delete, release (and ideally every destructive action) | **Yes**: `form[data-confirm]` (dashboard.js) |
| Required-checkbox confirm + reason textarea | step relaunch | **No** (a form field pattern) |
| Forms | user form, settings, number inputs with help, toggle cards | **Yes**: `.form-panel`, `.form`, `.field`, `.field-error`, `.form-actions`; toggle/switch card **not found** |
| Polling indicator | Loading / Live / Error / Offline badge, pause/resume, spinner, last refresh, sessionStorage per path | Partial: `[data-live]` `.btn` with an on/off `.dot`, 2 s, localStorage, rows prepended. **No state badge, offline/error, or last-refresh time** |
| Bar chart | executions vs errors, y ticks, gridlines, tooltips | Partial: `.chart`, `.bars`, `.bar`, `.axis`, `.legend`, `.legend-line` |
| Progress bar | run progress (with a failed segment), loop and step progress | Partial: `.lim`, `.lim-track`, `.quota` (rate-limit usage) |
| Legend | execution statuses, critical path | **Yes**: `.legend`, `.legend-line`, `.swatch-ref`, `.swatch-share` |
| Collapsible JSON / code block | payloads, metadata, error context | Partial: `.cd-block`, `.cd-head`, `.cd-error` |
| Error box (category badge, code, class, time, message, context) | run, step run | Partial: `.cd-error` / `.attention` |
| Health check card + fact list | health page | Partial: `health.html.twig` (`.check`, `.probes`, `.attention-list`) |
| Icon set | ~30 icons through a macro | **No macro** (inline SVGs per template). The kit should ship one |
| Step graph (DAG with branches, merges, loop frames) | tab Steps, executions minis | Partial: `.steps` pipeline (linear, endpoint.html) and `.canvas` diagram (map). **Fluxx keeps its own block** |
| Run timeline / Gantt with loop lanes | run show, report | **No**: Fluxx's own block |
| Payload card | step run | **No**: Fluxx's own block |
| Activity feed | active runs | **No** (closest: the request rows `.rq` of the live tail) |
| Asset versioning | `?v=` + immutable cache | **Yes**, different mechanism: `tb_asset()` |
