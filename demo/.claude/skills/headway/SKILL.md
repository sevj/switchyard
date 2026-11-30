---
name: headway
description: Schedule and watch recurring jobs in a Symfony application with Headway (sevj/headway), on top of Symfony Scheduler and Messenger. Use it whenever the task is to run something on a schedule (every N minutes, nightly, a cron expression), replace a crontab, schedule a console command or a Fluxx workflow, make a scheduled command configurable from the back office, set overlap or missed-run behaviour, find out why a scheduled job did not run or failed, or pause, run now or check a job - even if Headway is not named, as long as composer.json requires sevj/headway. For installing Headway itself (transport, workers, routes, security), read the switchyard skill.
---

# Headway

Headway runs an application's recurring jobs on Symfony Scheduler and records each run (who started it, when, how long, output, error) so the back office (`/switchyard/headway`) and the alerts can say what ran, what failed and what never started. It does not replace Symfony Scheduler: it takes over the application's schedules as they are declared, and adds jobs on *targets* that operators can create from the screens.

Installing it (the `headway_jobs` transport, the two workers, the routes) is in the `switchyard` skill. This skill is about scheduling things and keeping them healthy.

## How a run happens

1. The scheduler worker (`messenger:consume scheduler_headway`, plus `scheduler_default` when the application has its own Symfony schedules) decides what is due, under a lock, and sends a `RunJob` message to the `headway_jobs` transport. It does no work itself.
2. A job worker (`messenger:consume headway_jobs`) runs the job and records the execution.

So a job that "does not run" is almost always one of: no scheduler worker, no job worker, or two scheduler workers fighting over a lock that is not shared. `bin/console headway:health` and the Health screen say which.

## Three ways to schedule something

Pick by who decides the schedule.

**1. The developer, in code: Symfony's own attributes.** Headway reads them as they are; there is nothing Headway-specific to write.

```php
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

#[AsCommand('app:import-prices')]
#[AsCronTask('0 6 * * *', arguments: '--source=erp')]
final class ImportPricesCommand extends Command { /* … */ }
```

The hour of a cron expression is read in PHP's default time zone (UTC on most servers): give the attribute its zone, `#[AsCronTask('0 3 * * *', timezone: 'Europe/Paris')]`. `#[AsPeriodicTask(frequency: '15 minutes')]` for an interval. On a service rather than a command: `#[AsCronTask('*/5 * * * *', method: 'refresh')]` on the class. The job's id comes from what it runs (`command:app:import-prices --source=erp`, `service:<service id>::refresh`): `headway:list` shows it, and policies are keyed by it.

**2. The developer, in configuration, for a target** (a Fluxx workflow, a marked command): `headway.schedule`, read-only on the screens.

```yaml
headway:
    schedule:
        catalog_sync:                                 # the job's name; its id is config:catalog_sync
            target: fluxx.workflow.catalog_sync        # bin/console headway:targets lists them
            schedule: '10 minutes'                     # an interval, or a cron expression
            parameters: { channel: shop }              # the target's parameters
            overlap: skip
            timezone: Europe/Paris                     # cron expressions are read in this zone
```

**3. An operator, on the screens** (or `headway:schedule`): jobs on targets, created, changed, paused and deleted without a deploy. For a command to be offered there, mark it, listing only the options an operator may set:

```php
use Headway\Attribute\AsSchedulableCommand;

#[AsCommand('app:reindex')]
#[AsSchedulableCommand(label: 'Reindex the search', options: [
    'index' => ['choices' => ['products', 'orders'], 'required' => true],
    'full' => ['type' => 'boolean'],
    'since' => ['type' => 'date'],
])]
final class ReindexCommand extends Command { /* … */ }
```

It becomes the target `app.command.app:reindex`. From the command line: `bin/console headway:schedule nightly_reindex app.command.app:reindex "0 2 * * *" --param=index=products`.

Prefer 1 for what is part of the application's logic, 2 for workflows the application always runs, 3 for what operators tune. Never put the same work in two of them, or in Headway and a crontab: it would run twice.

## Policies: what happens when things overlap or are missed

Set per job, under `headway.jobs` keyed by the job's id (or on the job for 2 and 3), with defaults under `headway.defaults`:

| Policy | Values | Choose |
| --- | --- | --- |
| `overlap` | `skip` (default: no new run while one is going), `wait` (sent again 30 s later), `allow` | `skip` for imports and syncs; `allow` only for work that is safe in parallel |
| `missed` | runs missed while the scheduler was down: `skip`, `run_once` (default: the last one), `run_all` | `run_all` only when each run matters on its own (a daily report per day) |
| `max_duration` | seconds; a run past it is flagged `too_long` (not stopped) | about twice the normal duration, so the alert means something |
| `jitter` | a random delay up to N seconds | jobs that all start at :00 and hit the same API |
| `environments` | the kernel environments it runs in | `[prod]` for jobs that must not run on staging |

```yaml
headway:
    jobs:
        'command:app:import-prices --source=erp': { overlap: wait, max_duration: 600, jitter: 30, environments: [prod] }
    job_ids:                                   # keep the history when the arguments change
        'command:app:import-prices --source=erp': nightly_prices
```

A job's id changes with its arguments, and its history starts again; pin it with `job_ids` before changing arguments.

## The products' maintenance

Fluxx, Tollbooth, Signalbox and Flagman hand their recurring tasks to Headway by themselves (self-heal, pruning, polling, alert evaluation): they appear in `headway:list` as `task:<id>`. Write no crontab for them. Turn one off or move it under `headway.product_tasks` (`'fluxx.observer_push': { enabled: true, schedule: '*/10 * * * *' }`).

## Check and operate

```
bin/console headway:list                 # every job: schedule, source, next run, last status
bin/console headway:next <job> --count=5 # when it will run
bin/console headway:run <job>            # run now, recorded as a manual run (needs the job worker)
bin/console headway:pause <job>          # its scheduled runs are skipped until headway:resume
bin/console headway:health               # exit code 1 when a check is critical
```

After adding a job, check that `headway:list` shows it with the expected next run (`headway:next` gives the times in the job's zone; *last run* is shown in UTC), then run it with `headway:run` and read its status in `headway:list` or on `/switchyard/headway`. `headway:run` records a `manual` run: it proves the job works, not that the schedule fires. To see the scheduler start it without waiting for 3 a.m., on a development machine set the schedule to `* * * * *` for a minute, watch an execution with the trigger `schedule` appear, and set it back. A running scheduler worker picks up a new or changed job within seconds; a job added in code or configuration needs the workers restarted (they run the code they started with).

When a job did not run or failed, read `/switchyard/headway` (the job's page has its executions with output and error), then:

| Symptom | Cause |
| --- | --- |
| Every job is *missed* | no scheduler worker running (health: critical) |
| Runs *waiting* longer than the grace period | no job worker on `headway_jobs` |
| `skipped_overlap` | the previous run was still going (`overlap: skip`): the job is longer than its interval |
| Missed or doubled runs after a restart, several servers | the state pool (`cache.app`) or the lock store is local to each host: share them (Redis) |
| A job in `headway:list` but never run | paused, or limited by `environments` |
| A `#[AsCronTask]` not in `headway:list` | the class is not a registered service, or the scheduler worker does not consume `scheduler_default` |

## Mistakes that cost time

- **Two scheduler workers** reading the same schedule, without a shared lock: every run is sent twice. Run exactly one, and share the lock store.
- **Heavy work in the scheduler worker.** It must only decide; the work happens in the job worker. Do not consume `headway_jobs` and `scheduler_headway` in the same process when jobs are long.
- **Cron expressions in UTC by accident.** They are read in the job's zone (`timezone:` on `#[AsCronTask]`, `timezone` in `headway.schedule`), else PHP's default: set it when the hour matters. `headway.jobs` policies have no zone.
- **A local lock store.** The `symfony/lock` recipe writes `LOCK_DSN=flock`, local to one machine: with several servers set it to the shared Redis (`LOCK_DSN=redis://…`).
- **Changing a job's arguments** without `job_ids`: the history and the policies keyed by the old id are lost.
