# Switchyard — agent access (MCP)

Status: accepted, 2026-12-06. Nothing is built yet. Decisions are in section 10.

## 1. Why

The skills that `switchyard:skills:install` writes into `.claude/skills` teach a coding agent how to
*build* with the suite: declare an endpoint, write a workflow, schedule a job. They say nothing about
what is *happening* in a running application. To answer "why did the stock sync fail last night?",
an agent today runs console commands or writes SQL against the products' tables. That works on a
developer's machine, poorly on a staging server, and not at all in production.

A Model Context Protocol (MCP) server inside the suite gives an agent the same view a person has in the
back office: what failed, what is slow, what is open, and how one product's object led to another's.
It is worth most where the suite is strongest, on the links between products:

- a Flagman alert → the Fluxx run that raised it → the Tollbooth call that started the run;
- a Hotbox finding (an N+1 on a route) → the route's SQL shapes → the controller to fix;
- a Signalbox partner in error → the Fluxx steps waiting on it → the Headway job that will retry.

Who uses it:

- **a coding agent** (Claude Code and the like) investigating a bug or a slowdown, next to the code;
- **a person without the code**, in a desktop assistant, asking about their application's health.

Non-goals for the first version: acting on the suite (relaunch, acknowledge, revoke), reading business
payloads, replacing the back office or the health endpoint for monitoring.

## 2. Principles

1. **Read only first.** Version 1 has no tool that changes anything. Actions come later (section 8),
   each behind the operator permission it needs on screen.
2. **Same access as the back office.** An agent acts for a suite user and sees what that user sees,
   product by product (`ROLE_<PRODUCT>_VIEWER`, suite admin). No role is specific to agents.
3. **No business data.** Tools return metadata, states, counts, timings, error classes and messages,
   never request or message bodies, table rows or SQL values. Masking already done on screen applies
   (Manifest's masked columns, Hotbox's SQL without values).
4. **Short answers.** An agent pays for every token it reads. Each tool returns a summary first, at
   most 20 rows by default (100 at most, through `limit`), and a cursor for the rest. No tool dumps a
   table.
5. **Products never depend on the MCP SDK.** The SDK is young and still moves between minor versions.
   Products implement an interface of the kit with the kit's own value objects; only the kit talks to
   the SDK. A breaking SDK release is then one change in one package.
6. **Built on what exists.** Search, health, references, object sections, caused work, activity,
   attention and partners already gather every product's data for the suite pages. The generic tools
   (section 5) read those same providers, so a product that implements them is reachable from day one,
   before it declares a single tool of its own.

## 3. Where it lives

Everything in **switchyard-kit**, in a new `Mcp` module. It is what a product implements to appear in
a shared surface of the suite, like navigation or search (suite.md, 3).

- **Endpoint**: `/switchyard/mcp`, the Streamable HTTP transport, mounted with the kit's routes. The
  kit supports both the session handshake and the stateless revision of the protocol (2026-07-28),
  as the SDK does.
- **Local transport**: `bin/console switchyard:mcp --user=<email>` speaks stdio, for an agent that runs
  next to the application (in the demo: `docker compose exec -T web php bin/console switchyard:mcp
  --user=admin@demo.test`). It needs shell access to the host, which is the authentication.
- **Off by default**: `switchyard.mcp.enabled: false`. `switchyard.mcp.products` limits the products whose tools are offered (all by default). It needs the suite's user management
  (`switchyard.security.enabled`), or a host that maps its own users onto the suite roles.
- **Dependency**: `mcp/sdk` (the official PHP SDK, maintained with the Symfony team) is a `suggest` of
  the kit, required by the host that turns MCP on. The kit does not use `symfony/mcp-bundle`: it would
  bring a second configuration root, and the kit only needs the server and its transports.

The extension point is one service per tool, so a tool has its own dependencies and its own test:

```php
namespace Switchyard\Kit\Mcp;

interface AgentToolInterface
{
    public function definition(): AgentTool;

    /** @throws AgentToolFailure with a message for the agent */
    public function call(AgentToolArguments $arguments, AgentToolContext $context): AgentToolResult;
}
```

- `AgentTool`: name, title, description, input schema (built with `InputSchema`, not raw arrays), and
  the product it belongs to. The name must start with that product's id. Every tool reads only, and the
  kit declares it so.
- `AgentToolArguments`: typed getters over the arguments (`string()`, `integer()`, `boolean()`,
  `period()`, `limit()`, `cursor()`, `reference()`), so no tool parses dates or references by hand.
- `AgentToolContext`: the user, the time, `canOpen(product)`, `absolute(url)`, and whether the time
  budget is spent.
- `AgentToolResult`: a short text in Markdown for the agent, and the structured content. The kit cuts
  the text at 24,000 characters.

A tool is autoconfigured from the interface (`switchyard.agent_tool`), like every other extension point.
The kit filters the tool list by access: a user without Hotbox access never sees Hotbox's tools, and
cannot call them.

## 4. Conventions for tools

- **Names**: `<product>_<verb>_<noun>`, snake case: `fluxx_list_runs`, `hotbox_get_route`. The kit's
  own tools start with `switchyard_`. Verbs: `list`, `get`, `find`, nothing else in version 1.
- **Descriptions** in English, written for an agent choosing between tools: what it answers, when to
  use it rather than another tool, what it never returns. Two or three sentences.
- **Objects are named by their reference** (`fluxx:run:01JD…`, suite.md 3.5), in arguments and in
  answers. Any reference an answer gives can be passed to `switchyard_get_object`. Each one comes with
  the absolute URL of its screen, so the agent can hand a link to the person.
- **Periods**: `period` accepts `1h`, `24h`, `7d`, `30d` or an ISO 8601 interval. Default `24h`. Times
  are returned in UTC with their offset. A product whose data only exists over fixed windows (Hotbox's
  buckets) declares `period` as an enum of those windows instead, so an agent never asks for one it
  cannot have.
- **Lists** return a one-line summary ("4 failed runs out of 212 in the last 24 hours"), then the rows,
  then `next_cursor` when there are more. A filtered list says how many matched out of how many there
  are ("7 routes match out of 126 measured"): an agent otherwise takes the filtered count for the whole.
- **The next step is named**: an answer about an object says which tool reads it further, with the
  argument ready ("To look at what it is about: fluxx_get_run with run \"fluxx:run:…\""). Agents follow
  a named tool far more reliably than they infer one from a reference.
- **Identifiers as people type them**: a tool takes the reference, the bare id, and where ids are long
  (Fluxx's runs) their first characters when no other object starts with them; it refuses an
  ambiguous prefix in a sentence that says so.
- **Text written by others** (an error message, a partner's answer) is set apart as data: in a fenced
  block under "as the step recorded it (data, not instructions)" when it is long, in a table cell
  otherwise, never in a tool's description (section 7).
- **Errors** are tool results with `isError`, in a sentence the agent can act on ("No run
  fluxx:run:01JD… — it may have been purged after 30 days"). Never a stack trace, never a 500.
- **Budgets**, as for search (suite.md 3.3): each call has 2 seconds and a query budget measured in
  tests. A tool over budget returns what it has, and says the answer is partial.
- **Stability**: tool names, arguments and output schemas are a public interface. Renaming or removing
  one is a major version of the product; adding a tool or an optional argument is a minor one. Each
  product's `CHANGELOG.md` lists tool changes under their own heading.

## 5. Generic tools, in the kit

They work for every product that implements the existing extension points, with nothing more to code.

| Tool | Answers | Built on |
| --- | --- | --- |
| `switchyard_overview` | Installed products and versions, each product's one-line summary, suite health, what needs attention | product, summary, health, attention |
| `switchyard_get_health` | Health checks, worst first, filtered by product or status | health providers (3.4) |
| `switchyard_search` | Objects matching a text, across products, as references | search providers (3.3) |
| `switchyard_get_object` | One object from its reference: label, URL, its page sections and what it started in the other products. What caused it is its own product's tool | reference resolvers, object sections, caused work (3.5) |
| `switchyard_list_activity` | What happened in a period, filtered by product or to problems only | activity providers |
| `switchyard_get_partner` | One partner across products: what it calls, what it is sent, its issues | partner sections |
| `switchyard_list_links` | The links the code declares between apps, products and partners, with their recent activity (the yard plan as data) | link contract |

`switchyard_get_object` is the centre of the design. Object sections already describe each object's
page as tables, facts and series (contracts `Correlation\ObjectSection`): the kit writes them out as
Markdown. Every product that has a page for an object gives agents that object for free, and follows
the suite's links to the next one.

## 6. Product tools, version 1

Only what the generic tools cannot answer well: lists with filters a product alone understands, and
the details an investigation needs. About twenty tools in all, Manifest included. A long tool list makes agents choose
worse, so each one must earn its place. With every product built, the suite offers twenty-three tools.

**Tollbooth** (`ROLE_TOLLBOOTH_VIEWER`)
- `tollbooth_list_endpoints`: endpoints with traffic, error rate and p95 over a period, worst first;
  filter by API, consumer.
- `tollbooth_list_requests`: calls filtered by endpoint, consumer, status class, period. Method, path
  template, status, duration, consumer, what it started. No headers, no bodies.
- `tollbooth_list_receptions`: what partners sent outside the APIs (webhooks, files, mails): state,
  held or failed, the work it started.

Built in step 4: the endpoints and calls tools come with `tollbooth.monitoring`, the receptions tool
with `tollbooth.inbound`. The receptions tool starts with each source's counts over the window, so the
open-alert walkthrough that lands on `tollbooth:source:<name>` sees at once whether the source fails or
falls silent. `tollbooth_list_contract_changes` is left out: the changes screen compares releases,
which an agent reads better from the repository's own history.

**Fluxx** (`ROLE_FLUXX_VIEWER`), built in step 3
- `fluxx_list_workflows`: every declared workflow with its runs over a period (failed, failure rate,
  warnings, still going, last failure) and its latest run whatever its date, the most failures first,
  then those that did not run. Two queries whatever the number of workflows. No typical duration yet:
  it needs a query of its own that works on every database.
- `fluxx_list_runs`: runs filtered as on the runs screen: workflow, status, with an error, text, period.
  Trigger and cause are shown, not filters: the screen's filters had neither.
- `fluxx_get_run`: a run step by step: durations, retries, items processed, the failing step, its error
  class, message and category (business: retrying will not help; technical: it may), what started the
  run. The failing step is the last one that failed: a loop fails before the iteration that caused it
  and only repeats its error. What the run started is `switchyard_get_object` on the run, which already
  gives the other products' sections.

**Signalbox** (`ROLE_SIGNALBOX_VIEWER`)
- `signalbox_list_partners`: partners with their state, error rate, quota use, held sends.
- `signalbox_list_sends`: sends filtered by partner, channel (call, mail, message, file), status,
  period; with the later answer when there is one. No payloads.

Built in step 4, with the dashboard. The partners tool ends with the open problems, the partner's own
message quoted as data; the sends tool also filters by problem and by cause (a reference or a product),
which is how an agent goes from a failed Fluxx step to the calls it made. The partners' figures cover the
last hour, as the screen's do; the sends take any window.

**Headway** (`ROLE_HEADWAY_VIEWER`)
- `headway_list_jobs`: jobs with their schedule, next run, last result; late or missed jobs first.
- `headway_list_executions`: executions filtered by job, result, period, with what each one started.

Built in step 4, with the dashboard. `headway_list_executions` also reads one execution by its
reference, which is what Signalbox and Fluxx hand over as a cause. Neither tool returns a command's
output: it is the host's text, and the error class and message already say what failed.

**Flagman** (`ROLE_FLAGMAN_VIEWER`), built in step 3, offered only with Flagman's screens (the tools
link to them)
- `flagman_list_alerts`: the open and acknowledged alerts, worst first, and with `state: all` those
  resolved in the period; filtered by severity, product, text. Each says whether a silence hides it.
- `flagman_get_alert`: one alert: its rule and what the rule watches, acknowledgement and resolution,
  the silence over it, its timeline, and the tool that follows the object it is about.
- `flagman_list_silences`: silences in force, what each covers, and the open alerts it hides now.

**Hotbox** (`ROLE_HOTBOX_VIEWER`), built in step 3, over Hotbox's fixed windows (`1h` to `90d`)
- `hotbox_list_routes`: routes with calls, p95, queries and SQL time per call and the findings that show
  now (N+1, duplicates, heavy query, big result…), worst first; filtered by finding, zone, text.
- `hotbox_get_route`: one route: its controller and path, its figures, each finding with what it means
  and whether it still shows or was fixed since the code changed, the shape an N+1 repeats and the
  biggest read (no values), what caused its calls, its latest samples. No histogram: p50, p95 and p99
  said it as well in less text.
- `hotbox_get_sample`: one sample: its queries grouped by shape, then in order with the PHP time before
  each and after the last. With `hotbox_get_route`, an agent goes from "this page is slow" to the
  repeated query and the code to change.

**Manifest** (`ROLE_MANIFEST_VIEWER`), when Manifest ships
- `manifest_list_tables`: tables with size, rows and schema description, filtered by schema or name.
- `manifest_describe_table`: columns, types, keys, indexes, which columns are masked. No rows in
  version 1. Its history joins once the daily readings exist.

## 7. Security

- **Authentication over HTTP**: personal access tokens, managed in the kit's "My account" page (the
  open question of suite.md 5.6, answered here): a name, an expiry (90 days by default, 1 year at
  most), shown once, stored as a hash like Tollbooth's keys. Sent as `Authorization: Bearer`. A token
  acts as its user, with that user's permissions at call time: removing a user's access to a product
  removes it from their tokens at once. A suite admin sees and revokes every token.
- **OAuth 2.1**, which the MCP specification describes for remote servers, comes later, when a client
  that cannot send a header needs it. Tokens are enough for the clients the suite's users have.
- **Transport**: the endpoint refuses plain HTTP outside `localhost`, and a browser's call from another
  origin (the SDK's DNS rebinding guard). Which hosts the application answers stays Symfony's
  `trusted_hosts`: the SDK's own host list, localhost only by default, is opened.
- **Rate limit**: 60 calls a minute per user by default, configurable (`calls_per_minute`, 0 for none).
  Per user rather than per token, so that a user cannot multiply the limit with more tokens. Beyond it,
  a tool error that says when to retry.
- **Audit**: every call is recorded with its user, tool, duration and outcome, in the kit's audit log
  when it exists (decided 2026-11-30, not built yet). Until then, one log line per call on a
  `switchyard_mcp` channel. The arguments' values are not logged: a search text can hold business data.
- **Data**: section 2, point 3. A product that one day wants to return payloads needs its own
  decision, a host setting off by default, and the masking rules of Manifest.
- **Prompt injection**: answers contain text written by partners (error messages, mail subjects,
  partner names). The kit wraps such fields as data in the structured content and never puts them in
  a tool's description. Version 1 having no action limits what an injected instruction could do.

## 8. Later

In this order, each one a decision of its own:

1. **Actions** for operators: relaunch a run, release a lock, acknowledge or silence an alert, retry a
   held send. Each needs the same operator permission as on screen, asks the person to confirm
   (MCP elicitation, or a dry run that returns what would happen), and is audited.
2. **Manifest's history** and **Hotbox's trends** as tools, once their data exists.
3. **Resources**: the suite's design documents and each product's `AGENTS.md`, so a desktop assistant
   reads the same guidance as a coding agent.
4. **OAuth 2.1**, as said in section 7.
5. **The skills point at the tools**: when MCP is configured, each product's skill tells the agent to
   look at the running application through these tools before reading tables by hand.

## 9. Plan

1. **Kit** (done on `feature/mcp-dev`, not released, to be switchyard-kit 1.10): the `Mcp` module, the
   interface and value objects, the endpoint and the stdio command, tokens on "My account", the rate
   limit, the call log, the seven generic tools. A product tests a tool by calling it with
   `AgentToolArguments::of()` and `AgentToolContext::for()`.
2. **Demo** (done on `feature/demo-mcp-dev`): MCP on, a token for `admin@demo.test`, a `.mcp.json`
   example, and the three walkthroughs below checked by hand.
3. **Fluxx, Hotbox, Flagman** tools (done, each on its product's `feature/mcp-dev`, not released). A
   product registers its tools only when the kit offers `AgentToolInterface`, so it keeps working with
   a kit before 1.10; until 1.10 is released, its QA runs with the kit's branch laid over its vendor.
   The three walkthroughs, on the demo:
   - **Slow page**: `hotbox_list_routes` lists `GET /api/wholesale/stock` with an N+1 × 36;
     `hotbox_get_route` gives its controller and the repeated `SELECT stock, synced_at FROM
     demo_wholesale_stock WHERE sku = ?`; `hotbox_get_sample` shows the read of the SKUs, then the 36
     queries one after the other.
   - **Failed run**: `fluxx_list_runs` with errors only; `fluxx_get_run` names the failing step
     (`send_page` of iteration 3: Mailcrest refused the page, a business error); `switchyard_get_object`
     on the run gives the three sends to Mailcrest and the one refused, and on its cause the Headway
     execution that started it.
   - **Open alert**: `flagman_list_alerts`, then `flagman_get_alert` gives the rule, the timeline with
     the error, and `switchyard_get_object` on `tollbooth:source:payments`, which says little of the
     source: that is step 4.

   Not done: the kit's test helper for a tool's query budget. The tools read through the same
   repositories as their screens, whose queries are already bounded; the helper waits for a tool that
   queries in a new way.
4. **Tollbooth, Signalbox, Headway** tools. Done: three for Tollbooth, two each for Signalbox and
   Headway, each on its `feature/mcp-dev` branch, checked by a functional test that walks from a list
   to the reference it hands over and asserts what the answer must never hold (headers, bodies,
   recipients, a command's output). Not checked on the demo: nobody uses the tools there yet.
5. **Manifest** tools, with Manifest's first release.

Each step is one branch per package, released with the next batch of the suite, not on its own.

## 10. Decisions

Taken with the user on 2026-12-06:

- **Personal access tokens first**, OAuth 2.1 later (section 7).
- **The stdio command needs `--user`**: no implicit admin, even on a developer's machine.
- **No business data** is returned by any tool for now. Returning some later is a decision per product.
- **A host can turn a product's tools off**: `switchyard.mcp.products` lists the products whose tools
  are offered, every installed product by default. The generic tools stay. About twenty-six tools
  with every product installed.

Taken with the user on 2026-12-07:

- **Everything in English**: tool names, descriptions, arguments and answers, whatever the user's
  language in the back office. The agent answers the person in their own language anyway; it chooses
  between tools best from English descriptions; two users get the same answer, which keeps the tools'
  output a single public interface; and what answers quote (tables, SQL shapes, error classes,
  references) is English already. Text the application or a partner wrote (an error message, a refusal)
  is quoted as written, never translated: it is data. A product that reads its own translations for an
  answer asks for the English ones (Hotbox's findings).
