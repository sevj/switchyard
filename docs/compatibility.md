# Compatibility

What each release of the Switchyard packages needs (suite.md 6.3). Every package needs PHP 8.4 or later
and runs on Symfony 7.4 and 8.x. Update this table with each release that changes a range.

## Shared packages

| Package | Version | Needs | Promise |
| --- | --- | --- | --- |
| switchyard-ui | 1.0 | — | stable: the README's *Versioning* section |
| switchyard-kit | 1.0 | switchyard-ui ^1.0 | stable: the README's *Versioning* section, [UPGRADE-1.0](https://github.com/sevj/switchyard-kit/blob/main/UPGRADE-1.0.md) from 0.x |
| switchyard-contracts | 1.0 | — | stable, except the `Signal` namespace, experimental until Flagman is stable |

## Products

| Product | Version | switchyard-kit | switchyard-ui | switchyard-contracts (optional) |
| --- | --- | --- | --- | --- |
| Fluxx | 2.3 | ^1.0 | ^1.0 | ^1.0: Headway schedules, links with Tollbooth calls, alerts in Flagman |
| Fluxx | 2.1, 2.2 | ^0.3.3 | ^0.1.4 | ^0.2 (2.2: links with Tollbooth calls) |
| Fluxx | 2.0 | ^0.3 | ^0.1.4 | ^0.1 |
| Tollbooth | 0.29 | ^1.0 | ^1.0 | ^1.0: links with Fluxx runs |
| Tollbooth | 0.27, 0.28 | ^0.3 | ^0.1.8 | ^0.2 (0.28) |
| Headway | 0.5 | ^1.0 | ^1.0 | ^0.1 to ^1.0 (required) |
| Headway | 0.4 | ^0.2 or ^0.3 | ^0.1.8 | ^0.1 (0.4.1: up to ^0.3) |
| Flagman | 0.2 | ^1.0 | ^1.0 | ^0.3 or ^1.0 (required) |

The demo host (`demo/`) always runs the latest release of each: its `composer.lock` is the set
tested together.

## Moving a host to the 1.0 packages

Update every product at once: Fluxx 2.3, Tollbooth 0.29, Headway 0.5 and Flagman 0.2 need the kit and the
UI 1.0, and the 0.x products need the kit 0.3. A host that wrote code against the kit's users moves to
`UserManager` (UPGRADE-1.0 in switchyard-kit); a host with its own access rules keeps each product's
`/switchyard/<product>/assets` path public, since the login page loads them before anyone signs in.
