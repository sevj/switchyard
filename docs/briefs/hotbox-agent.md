# Brief: build Hotbox (Switchyard's load monitoring product)

You build **Hotbox**, the seventh product of the Switchyard suite: it measures how the **host
application** behaves under load (response times, memory, SQL per route), always on in production,
with sampled details of the calls worth looking at. It measures the host's own routes, never the
suite's pages. The user (French-speaking; code, docs and commits in English; always talk to the user
in French) asked for it on 2026-12-05. The session that wrote this brief is the orchestrator: report
to it and to the user.

## Read first

- `dev/switchyard/docs/design/hotbox.md` (branch `docs/hotbox`, worktree
  `dev/hotbox-docs/switchyard`): the design. Sections 3, 6, 7 and 8 hold the user's decisions of
  2026-12-05; settle its open questions (section 14) with the user before coding what depends on
  them.
- `dev/switchyard/docs/design/suite.md`: the suite's conventions, above all 2.6 to 2.8, 3 (extension
  points), 4 (naming, URLs `/switchyard/hotbox/...`), 5.4 (permissions) and 6 (repositories, CI,
  releases). `docs/storage.md` for the tables, `docs/design/links.md` for links.
- `dev/switchyard/docs/design/flagman.md` section 4 and `sevj/switchyard-contracts` (`Signal\*`):
  the signals Hotbox emits.
- Headway (`dev/headway`, its `AGENTS.md`, README and skill) is the model to copy: a product built
  on the kit from its first line.
- switchyard-ui `docs/components.html` (v1.7.1): the components. Charts exist (`sy_sparkline`,
  `sy-chart`, `sy-bars`); a component that is missing is proposed on a switchyard-ui branch, never
  written as product CSS.

## How to work

- New repository `dev/hotbox`, `sevj/hotbox`, MIT, PHP 8.4, Symfony 7.4 and 8.x, `Hotbox\`
  namespace, everything it puts in the host prefixed `hotbox`. Requires the published kit (^1.8),
  ui (^1.7) and contracts (^1.6). Copy Headway's layout: `AGENTS.md` (the suite's template) with
  `CLAUDE.md` = `@AGENTS.md`, `compose.yaml` with the sources copied into a Docker volume (bind
  mounts break service discovery under Windows), vendor and caches in volumes, containers capped at
  2 CPUs (the user works at the same time); `composer qa` (php-cs-fixer `@Symfony`, PHPStan max,
  Deptrac, PHPUnit), the shared CI. Headless screenshot port: 9485.
- **Check the name first** (hotbox.md 13): Packagist and GitHub homonyms. Report before creating
  anything if `sevj/hotbox` is taken or a known PHP tool uses the name.
- Git over SSH only. The GitHub repository is created only once the user agrees. One feature per
  branch. **No merge to main, no tag, no release without the user's explicit go.**
- **A red QA is fixed at once**, even when it was red before you. Read the tool's exit code, not the
  tail of its output.
- **The overhead budget is a test** (hotbox.md 9), not a promise: write the benchmark in step 1.
- **Never store the host's data** (hotbox.md 7): tests prove that a query with literals and
  parameters leaves no value in any table.
- Every visible string in English and French. Statuses map to the suite's tones, never to colours.
  Shortcuts shown: `Ctrl K` and `/`, never `⌘`. Confirmations through the kit's dialog, never
  native `alert`/`confirm`.
- **Screens follow the mockup** that agent H makes on 2026-12-05 from switchyard-ui; do not code a
  screen before the user has validated it.
- Products and shared packages (kit, ui, contracts, Fluxx, Tollbooth…) are not yours: propose
  changes on a branch in a worktree and ask the orchestrator.
- Real host before any release: a sandbox Symfony application first, then the demo
  (`dev/switchyard/demo`, http://localhost:8090) through the orchestrator. `dev/datacenter` is a
  good real host with real traffic but the user watches it: ask before touching it. Never copy files
  into a running demo's vendor. Do not touch `dev/kino`. Ask the user before starting more than 2
  agents.

## First milestone

hotbox.md 15.1: request listener, DBAL middleware with normalization, `hotbox_hit`, rollup and
pruning, the overhead benchmark, checked in a sandbox Symfony application. Report to the orchestrator
and the user in French with what was measured on a real request.
