# Compatibility

What each release of the Switchyard packages needs (suite.md 6.3). Every package needs PHP 8.4 or later
and runs on Symfony 7.4 and 8.x. Update this table with each release that changes a range.

## Shared packages

| Package | Version | Needs | Promise |
| --- | --- | --- | --- |
| switchyard-ui | 1.7 | — | stable; `sy_section()`, `sy_tone()` and `data-refresh-keep` are new |
| switchyard-ui | 1.6 | — | stable; `.sy-notice.waiting` is new |
| switchyard-ui | 1.4 | — | stable: the README's *Versioning* section |
| switchyard-kit | 1.7.2 | as 1.7 | stable; the language is in the user menu, also for a host with its own users |
| switchyard-kit | 1.7.1 | as 1.7 | stable; the suite's pages read far fewer queries, with the products' releases that need it below |
| switchyard-kit | 1.7 | switchyard-ui ^1.7; switchyard-contracts ^1.6 for the suite's links, partners, what an object started and caused | stable; two products reporting the same link's activity are counted once (the widest) |
| switchyard-kit | 1.6 | switchyard-ui ^1.7; switchyard-contracts ^1.6 for the suite's links, partners, what an object started and caused | stable; the activity page, `PagedActivityProviderInterface`, `sy_object()` and `\|sy_products` are new |
| switchyard-kit | 1.5 | switchyard-ui ^1.4; switchyard-contracts ^1.5 for the suite's links, partners and what an object started | stable; `sy_caused()` and `CausedListProviderInterface` are new |
| switchyard-kit | 1.4 | switchyard-ui ^1.4; switchyard-contracts ^1.5 for the suite's links and partners | stable; `switchyard:setup`, the general page and the yard plan's badges are new |
| switchyard-contracts | 1.6 | — | stable, except what is marked `@experimental` (as 1.5, and `CausedFact`, `ObjectSection` and its parts) |
| switchyard-contracts | 1.5 | — | stable, except what is marked `@experimental` (`Link`, `TargetFinished`, `RetryLaterFailure`, the `Signal` namespace) |
| switchyard-ui | 1.0 | — | stable: the README's *Versioning* section |
| switchyard-kit | 1.0 | switchyard-ui ^1.0 | stable: the README's *Versioning* section, [UPGRADE-1.0](https://github.com/sevj/switchyard-kit/blob/main/UPGRADE-1.0.md) from 0.x |
| switchyard-contracts | 1.0 | — | stable, except the `Signal` namespace, experimental until Flagman is stable |

## Products

| Product | Version | switchyard-kit | switchyard-ui | switchyard-contracts (optional) |
| --- | --- | --- | --- | --- |
| Fluxx | 2.4.1 | ^1.7.1 | ^1.7 | ^1.6 (older ones conflict): as 2.4, in fewer queries |
| Fluxx | 2.4 | ^1.7 | ^1.7 | ^1.6 (older ones conflict): as 2.3, what started the runs counted on the `starts` links |
| Fluxx | 2.3 | ^1.6 | ^1.7 | ^1.6 (older ones conflict): as 2.2, a run's unit of work, state, sections and activity; run `switchyard:setup` for two new indexes |
| Fluxx | 2.2 | ^1.5 | ^1.4 | ^1.5: as 2.1, and a lock conflict is a `RetryLaterFailure` |
| Fluxx | 2.1 | ^1.5 | ^1.4 | ^1.5: as 2.0, and what a run and its steps started |
| Fluxx | 2.0 | ^1.4 | ^1.4 | ^1.5: Headway schedules and is told when a run ends, links, alerts, Signalbox quotas |
| Tollbooth | 1.7.2 | ^1.7.1 | ^1.7 | ^1.6: as 1.7, in fewer queries |
| Tollbooth | 1.7 | ^1.6 | ^1.7 | ^1.6: as 1.6, a reception or an API call brings what it started back to its source or API |
| Tollbooth | 1.6 | ^1.6 | ^1.7 | ^1.6: as 1.5, what a call or a reception started shown with each product's mark |
| Tollbooth | 1.5 | ^1.5 | ^1.6 | ^1.5: as 1.4, contents kept in the database per source; run `switchyard:setup` for the new table |
| Tollbooth | 1.4 | ^1.5 | ^1.6 | ^1.5: as 1.3, the inbound pages follow the receptions live |
| Tollbooth | 1.3 | ^1.5 | ^1.6 | ^1.5: as 1.2, receptions held on a `RetryLaterFailure`; run `switchyard:setup` for three new columns |
| Tollbooth | 1.2 | ^1.5 | ^1.4 | ^1.5: as 1.1, what a call started read through the kit |
| Tollbooth | 1.0, 1.1 | ^1.4 | ^1.4 | ^1.5: links, inbound deferred outcomes |
| Headway | 1.2.1 | ^1.7.1 | ^1.7 | ^1.6 (required): as 1.2, in fewer queries |
| Headway | 1.2 | ^1.6 | ^1.7 | ^1.6 (required): executions as activity subjects, other products shown with their marks |
| Headway | 1.1 | ^1.5 | ^1.4 | ^1.5 (required) |
| Headway | 1.0 | ^1.4 | ^1.4 | ^1.5 (required) |
| Signalbox | 1.3.1 | ^1.7.1 | ^1.7 | ^1.6 (required): as 1.3, in fewer queries |
| Signalbox | 1.3 | ^1.6 | ^1.7 | ^1.6 (required): sends grouped by unit of work, partner calls on other products' pages; run `switchyard:setup` for the `work` column |
| Signalbox | 1.1 | ^1.5 | ^1.4 | ^1.5 (required) |
| Signalbox | 1.0 | ^1.4 | ^1.4 | ^1.5 (required) |
| Flagman | 1.3.2 | ^1.7.1 | ^1.7 | ^1.6 (required): as 1.3, in fewer queries, and "My notifications" opens without the suite's users |
| Flagman | 1.3 | ^1.6 | ^1.7 | ^1.6 (required): alerts on the suite's activity, products named with their marks |
| Flagman | 1.2 | ^1.4 | ^1.4 | ^1.5 (required); run `switchyard:setup` for two new indexes |
| Flagman | 1.0, 1.1 | ^1.4 | ^1.4 | ^1.5 (required) |
| Tollbooth | 0.29 | ^1.0 | ^1.0 | ^1.0: links with Fluxx runs |
| Tollbooth | 0.27, 0.28 | ^0.3 | ^0.1.8 | ^0.2 (0.28) |
| Headway | 0.5 | ^1.0 | ^1.0 | ^0.1 to ^1.0 (required) |
| Headway | 0.4 | ^0.2 or ^0.3 | ^0.1.8 | ^0.1 (0.4.1: up to ^0.3) |
| Flagman | 0.2 | ^1.0 | ^1.0 | ^0.3 or ^1.0 (required) |

Fluxx 2.0 gathers what was first published as 2.0.0 to 2.7.0: those tags were replaced by the one 2.0.0, so a
host pinned to one of them moves to ^2.0.

The demo host (`demo/`) always runs the latest release of each: its `composer.lock` is the set
tested together.

## Moving a host to the releases of 2026-11-30

Update every package at once (the products need the kit 1.4, the UI 1.4 and the contracts 1.5), then run
`bin/console switchyard:setup` once: it converts each product's tables to the suite's column types (dates,
JSON, booleans, foreign keys) and records what it did; `--dump-sql` gives the SQL for a migration instead.
A host that reads the products' tables directly reads each product's upgrade notes first.

## Moving a host to the 1.0 packages

Update every product at once: Fluxx 2.3, Tollbooth 0.29, Headway 0.5 and Flagman 0.2 need the kit and the
UI 1.0, and the 0.x products need the kit 0.3. A host that wrote code against the kit's users moves to
`UserManager` (UPGRADE-1.0 in switchyard-kit); a host with its own access rules keeps each product's
`/switchyard/<product>/assets` path public, since the login page loads them before anyone signs in.
