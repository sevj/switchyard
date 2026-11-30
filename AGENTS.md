# Switchyard

The suite's home: its design, its conventions, the compatibility table, a demo host and the CI every package calls. The packages live in their own repositories, cloned side by side (`../fluxx`, `../tollbooth`…).

This file guides an agent that works on the suite's documents and demo, or that needs the map of the suite before working on a package. Each package has its own `AGENTS.md` for developing it, and its `README.md` for using it.

## The packages

| Repository | What it is | Default branch | Depends on |
| --- | --- | --- | --- |
| `fluxx` | Workflows between systems: steps, retries, loops, polling, run history (Doctrine ORM, Messenger on Redis) | `master` | kit, ui; contracts (optional) |
| `tollbooth` | Inbound: attribute-declared APIs (auth, quotas, OpenAPI, monitoring, contract changes) and what partners send outside them (webhooks, files, mails) | `master` | kit, ui; contracts (optional) |
| `signalbox` | Outbound: partner calls (tokens, quotas, errors), mails and messages, files, answers that come later, one send log | `main` | kit, ui, contracts |
| `headway` | Scheduler: recurring jobs on Symfony Scheduler and Messenger, recorded and watched | `main` | kit, ui, contracts |
| `flagman` | Alerts: rules, grouped alerts, acknowledgement, silences, channels | `main` | kit, ui, contracts |
| `switchyard-kit` | The shared back office: shell, suite pages, users, partners, links, health, `switchyard:setup` | `main` | ui; contracts (optional) |
| `switchyard-ui` | The shared look: CSS, script, icons, Twig helpers, palettes | `main` | — |
| `switchyard-contracts` | Interfaces and value objects that let products work together, no dependency | `main` | — |

The order the suite shows them in: tollbooth, fluxx, signalbox, headway, flagman (what comes in, what handles it, what goes out, what keeps time, what warns).

## Where things go

- A product never depends on another product. What two products share goes in switchyard-contracts; what a product implements to appear in the back office, in switchyard-kit; what it draws with, in switchyard-ui. A building block a second product needs moves down to the shared package.
- The suite's conventions are written once, here: `docs/design/suite.md` (extension points, roles, screens, naming), `docs/storage.md` (databases and columns), `docs/design/ui-catalog.html` and `suite-pages.html` (the components and the suite's pages). A package's `AGENTS.md` repeats only what an agent needs while coding.
- One design document per product or cross-product feature in `docs/design/`, written before the feature and updated when a decision changes it. Read the relevant section before starting a feature in any package.
- `docs/compatibility.md` says which versions go together; update it with each release that changes a range.
- Dated documents (`docs/audit-*.md`, `docs/*-plan-*.md`) record a review or a plan as it was on that day; they are not kept up to date.

## Workflow

- Default branch: `main`. One change per branch, cut from it: `feature/<name>`, `fix/<name>`. Never commit on the default branch.
- A branch is merged with `git merge --no-ff`. Merging into the default branch and pushing it are asked to the user first. Feature branches can be pushed.
- Git over SSH only (`git@github.com:sevj/switchyard.git`).
- Commit messages in English, imperative mood, one concern per commit.
- Documents in English. Write for the reader who has to act on them: what to do, in full sentences, no notes to self.

## Running things

PHP is not installed on the host: everything runs in Docker, capped at 2 CPUs. `vendor/` and the caches live in Docker volumes, never on the Windows bind mount: it is slow, and it makes Symfony's glob discovery skip classes in kernel tests (false "Cannot autowire" failures). Read the exit code of a command itself, never through a pipe.

- `demo/` is a host application with every product installed; `demo/README.md` says how to run it and what it shows.
- `.github/workflows/php-package.yml` is the CI every package calls: cs, PHPStan and deptrac on PHP 8.4, PHPUnit on PHP 8.4 and 8.5.

## Every package shares

- PHP 8.4 or later, Symfony 7.4 and 8.x. `declare(strict_types=1)`, `final` classes, `readonly` wherever possible, php-cs-fixer `@Symfony`, PHPStan at level max, deptrac for module boundaries, `composer qa` for all of them.
- Semantic Versioning, `CHANGELOG.md` in Keep a Changelog 1.1.0 with *Upgrade notes* for the host, a tag `vX.Y.Z` per release. The packages are not on Packagist: hosts declare each repository (`vcs`, `"no-api": true`). A branch that needs an unreleased version of another package declares that package's branch in its `composer.json` (`dev-<branch> as <version>`), so `composer install` works from a fresh clone.
- Everything in English in code; every visible string in English and French.
