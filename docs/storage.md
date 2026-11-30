# Storage

How the Switchyard products keep their data in the application's database. Decided on 2026-11-30
([storage plan](storage-plan-2026-11-30.md)); Fluxx's columns are the reference.

## Which products need a database

| Product | Database | Without it |
| --- | --- | --- |
| Fluxx | required (Doctrine ORM) | — : runs, steps and payloads are the product |
| Tollbooth | optional, per feature | API keys and plans come from the configuration, quota counters live in the cache pool, no call monitoring, no inbound module |
| Headway | required (DBAL) | — : the execution history is the product |
| Flagman | required (DBAL) | — : rules, alerts and their state are the product |
| Signalbox | required (DBAL) | — : the send log is the product |
| switchyard-kit | for the suite's users and the edited partners, when they are on | users and partners come from the configuration |

## Installing and updating the tables

One command for every installed product, the kit's own tables included:

```
bin/console switchyard:setup               # create or update, then a summary per product
bin/console switchyard:setup --dump-sql    # the SQL only, to paste into a migration
bin/console switchyard:setup --check       # exit code 1 when a product is behind: CI, deploy
bin/console switchyard:setup --product=flagman
```

Each product's own command (`headway:setup`, `flagman:setup`…) stays and does the same for that product
alone. The suite's health page shows a "Database tables" warning while a product is behind.

## Column conventions

| Data | Column type | Notes |
| --- | --- | --- |
| A point in time | `utc_datetime_immutable` (PostgreSQL `timestamp`, MySQL `datetime`, SQLite text) | written and read in UTC whatever PHP's time zone; the type comes with switchyard-kit |
| Structured data | `json` | never JSON in a `text` column |
| A flag | `boolean` | never `smallint` |
| A link inside a product | the parent's key, with a foreign key | a purge by age deletes children before parents; never a foreign key across products |
| An id | the product's choice | integers, UUIDs and strings all fine: nothing joins across products by id |

Exception: Tollbooth's per-minute buckets keep an integer `minute`, a key and not a time.

## Configuration every product offers

- `connection`: the DBAL connection, `default` unless set (Fluxx: the entity manager's).
- `table_prefix`: the product's prefix (`fluxx_`, `tollbooth_`, `headway_`, `flagman_`, `signalbox_`).

## For a product

Extend `Switchyard\Kit\Schema\DbalSchemaProvider` (switchyard-kit README, *Database tables*): describe the
tables as they should be in this version; put any conversion of existing rows in an `UpgradeStep`, named
after the version that needs it, with its SQL for PostgreSQL, MySQL and SQLite. A step runs once per
database and is recorded in `switchyard_schema_version`.

Breaking for anyone reading the tables directly: say so in the CHANGELOG, in a minor version for 0.x
products.
