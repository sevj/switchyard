# Switchyard storage plan — 2026-11-30

Read from the demo database (`demo-postgres-1`, PostgreSQL 17.12, 44 tables) and from the products' code
(fluxx `feature/fluxx-screens`, tollbooth `feature/suite-roles` + `feature/inbound`, headway / flagman /
signalbox `main`). Nothing here is merged or released before the user's go-ahead: one branch per repo,
`feature/storage`.

## 1. What differs today

| | Fluxx | Tollbooth | Headway | Flagman | Signalbox |
|---|---|---|---|---|---|
| Access | Doctrine ORM | DBAL | DBAL | DBAL | DBAL |
| Database | required | optional, per feature | required | required | required |
| Times | `timestamp` (no zone) | `bigint` epoch seconds | `varchar` `Y-m-d H:i:s` UTC | same | `varchar` `Y-m-d H:i:s.v` UTC |
| Structured data | `json` | `text` | `text` | `text` | `text` |
| Booleans | `boolean` | `smallint` | `boolean` | `boolean` | `boolean` |
| Foreign keys | yes | none | none | none | none |
| Create / update tables | SQL file per version (PostgreSQL only), else `doctrine:schema:update --dump-sql` | `tollbooth:api-key:setup`, `tollbooth:plan:setup`, `tollbooth:monitoring:setup` (+ inbound) | `headway:setup` | `flagman:setup` | `signalbox:setup` |
| `connection` option | no (default entity manager) | yes | yes | yes | yes |
| `table_prefix` option | no | yes | yes | yes | no |

Kept as they are, on purpose:

- **Fluxx keeps the ORM.** 17 classes use the entity manager; rewriting the storage of the most mature
  product buys little. What changes is how it is installed and configured (§3).
- **Only Tollbooth's database stays optional.** It is an API layer that works from configuration alone;
  monitoring costs one write per request. For the four others the stored state is the product
  (runs, executions, alerts, send log). The suite docs say so in one line per product (§5).
- **Ids stay as they are** (integers, UUIDs, strings). Nothing reads across products by id.

## 2. Storage convention

Written in `switchyard/docs/storage.md`, checked by one test per repo that reads the product's schema
definition (no database needed):

1. **Times: Fluxx's way.** DBAL type `datetime_immutable` (PostgreSQL `timestamp`, MySQL `datetime`,
   SQLite text: DBAL does the translation, so portability is kept), **always converted to UTC before
   writing and read as UTC**, whatever the PHP time zone. Fluxx today writes in the PHP default zone
   (UTC in the demo through `php.ini`, not enforced by Fluxx): its fix is a UTC conversion in its
   entities or a `utc_datetime_immutable` type shared by the kit, no schema change and no 3.0. Rows
   written before the fix by a host not in UTC stay in that host's zone (CHANGELOG note).
   Signalbox relies on milliseconds to order sends within a second: it orders by insertion instead,
   to check on its branch. Exception: Tollbooth's `minute` bucket keys stay integers (keys, not times).
2. **Structured columns**: DBAL type `json`.
3. **Flags**: DBAL type `boolean`.
4. **Links inside a product**: a foreign key whenever the parent row is not purged before the child.
   Where it is (purges by age), the purge deletes children first. Never across products.
5. **Tables**: one prefix per product, configurable through `table_prefix`; the connection through
   `connection`.

## 3. One install for the whole suite: `switchyard:setup`

The kit (already required by every product) gets:

```php
namespace Switchyard\Kit\Schema;

/** Tagged `switchyard.schema` automatically. */
interface SchemaProviderInterface
{
    /** The product id, as ProductInterface::id(). */
    public function product(): string;

    /** The SQL that would bring the product's tables to the current version, in order. Empty when up to date. */
    public function pendingSql(): array;

    /** Runs pendingSql() and records the version reached. */
    public function apply(): void;
}
```

and the command:

```
bin/console switchyard:setup              # every installed product, then a summary
bin/console switchyard:setup --dump-sql   # the SQL only, to paste into a migration
bin/console switchyard:setup --product=flagman
bin/console switchyard:setup --check      # exit code 1 when a product is behind (CI, deploy)
```

```
Product    Tables  State
Kit        2       up to date
Fluxx      10      2 changes
Tollbooth  8       up to date   (monitoring, api keys, plans, inbound)
Headway    4       up to date
Flagman    9       1 change
Signalbox  6       up to date
```

Rules:

- **Two layers per provider.** A list of ordered, named upgrade steps (data conversions such as
  epoch or `varchar` → `timestamptz`: the comparator cannot know how to convert the existing values), then the schema
  diff from the comparator for everything else. Steps already applied are recorded in
  `switchyard_schema_version` (product, step, applied_at), so replaying is safe.
- **Only installed products**: a product that is not in the bundle list has no provider, so nothing runs.
- **Tollbooth** contributes only the features that are enabled (monitoring, `doctrine_keys`,
  `doctrine_plans`, inbound). Its three commands stay, as aliases of `--product=tollbooth`.
- **Fluxx** gets a provider built on the ORM `SchemaTool`, limited to Fluxx's entities, so MySQL and
  SQLite get the same path as PostgreSQL. `migrations/*.sql` become upgrade steps; the files stay for one
  minor version for people who apply them by hand.
- **Each product's own `xxx:setup` stays** and calls its provider: nothing breaks for a host that uses
  only one product.
- **Health**: the kit's health report gains a check "schema behind" per product (Tollbooth's
  `SchemaDrift` moves into the kit), so the suite health page and Flagman see a forgotten setup.

## 4. Work per repo (branch `feature/storage`)

| Order | Repo | Work |
|---|---|---|
| 1 | switchyard-kit | `SchemaProviderInterface`, `switchyard:setup`, `switchyard_schema_version`, health check; kit's user and partner tables as the first provider |
| 2 | switchyard (docs) | `storage.md` (convention), database line per product in the suite README |
| 3 | headway, flagman | provider; `varchar` times → `timestamp` (UTC), `text` JSON → `json`; foreign keys (Flagman: alert → rule, entry/delivery → alert; Headway: none, jobs can live in code) |
| 4 | signalbox | provider; `table_prefix` option; times, JSON; foreign keys message/file/outcome → send, send → problem |
| 5 | tollbooth | provider per feature; epoch → `timestamp` (UTC, except `minute` keys), `smallint` flags → `boolean`, `text` JSON → `json`; foreign keys inbound attempt → reception |
| 6 | fluxx | provider on `SchemaTool`; times converted to UTC before writing (no schema change); `connection` / `entity_manager` and `table_prefix` options |
| 7 | demo | `composer.json` on the branches, one `switchyard:setup` in the entrypoint instead of the per-product commands, page-by-page check |

Each product's upgrade is one upgrade step, so an existing install moves with a single
`switchyard:setup`. Breaking for anyone reading the tables directly: noted in each CHANGELOG, next minor
version for the 0.x products. Fluxx's schema does not change: a minor version.

## 5. Decisions

1. 2026-11-30: Fluxx is the reference for column types (dates, JSON, booleans, foreign keys). Its only
   change is writing times in UTC whatever the PHP time zone.
2. 2026-11-30: `switchyard:setup` goes in the kit, on a branch; release after the user's go-ahead.
