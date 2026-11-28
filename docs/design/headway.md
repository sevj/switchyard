# Headway — design

Status: draft, 2026-11-28. Headway is the suite's scheduler: it runs recurring jobs, records them and
shows the timetable. Product id `headway`, Composer name `sevj/headway`, namespace `Headway\`
(section 13). "Scheduler" in this document means Symfony's Scheduler component, which Headway is
built on.

Read with [suite.md](suite.md) (kit, extension points, conventions; phase 6 in 7.8),
[signalbox.md](signalbox.md) and [flagman.md](flagman.md).

## 1. Why

Every application has recurring work: imports at night, exports every hour, pruning, recaps,
synchronisations. Today it lives in one of these places:

- a **crontab on a server**: outside the application, invisible from the back office, lost when the
  server is rebuilt, and silent when a job fails or never starts;
- **Symfony Scheduler** (`#[AsCronTask]`, `#[AsPeriodicTask]`, `RecurringMessage`): in the code and
  versioned, but with no history, no screen, no manual trigger, no warning when a run is missed, and
  little control over overlapping runs.

The suite's own products need it too. Fluxx alone asks its hosts to cron `fluxx:prune:runs`,
`fluxx:prune:payloads`, `fluxx:runtime:self-heal`, `fluxx:workflow:daily-recap` and
`fluxx:observer:push`. Signalbox (`signalbox:calls:prune`) and Flagman (`flagman:evaluate`, every
minute) add theirs.

The product keeps the timetable: it runs recurring jobs on **Symfony Scheduler**, records every
execution, shows the timetable and the history, warns when a run fails, is missed or lasts too
long, and lets an operator run or pause a job.

## 2. Scope

**V1**:

1. Jobs from three sources (section 4): the host's code, the suite's products, and the screens
   (schedulable targets such as Fluxx workflows).
2. Execution on Symfony Scheduler and Messenger. Every run is recorded: scheduled time, start, end,
   status, duration, output, error, trigger.
3. Policies per job: overlap (skip, wait, allow), maximum duration, missed-run handling, timezone.
4. Detection: failed, missed, overlapping and too-long runs. Shown on screen, sent to the health
   checks and to Flagman as signals.
5. Screens: jobs, job detail, executions, today's timeline. Actions: run now, pause and resume, edit
   a job defined from the screens.
6. First cross-product flow: Headway → Fluxx (suite.md 3.5), with links both ways.

**Later**: dependencies between jobs ("B after A succeeded"), calendars (business days, holidays),
parameters asked at "run now", retries with backoff, HTTP jobs through Signalbox, live output.

**Non-goals**:

- not a distributed job system (no cluster leader election beyond Symfony's lock, no sharding);
- not a workflow engine: chains of steps belong to Fluxx; a job starts one thing;
- not a way to run arbitrary shell or console commands typed in the browser (section 4.3).

## 3. How it runs

```
Symfony Scheduler: the host's schedules, decorated (3.1), plus Headway's own `headway`
  → scheduler worker: messenger:consume scheduler_default scheduler_headway (decides what is due)
  → RunJob in a RedispatchMessage, to the job transport (headway_jobs)    (does the work)
  → job worker: runs the command, message or target, records the execution
```

- **The scheduler worker never runs the work itself.** It only dispatches a `RunJob` message, so a
  long job never delays the others. Jobs run on an ordinary Messenger transport (`headway_jobs`
  by default), consumed by the host's workers.
- **One scheduler worker at a time.** Symfony Scheduler's lock (`->lock()`) prevents duplicates when
  several servers run the worker. The product requires a shared lock store and a shared cache for
  the schedule's state, and a health check says so when they are missing.
- **State and missed runs.** The schedules are stateful (`->stateful()`), so after a restart Symfony
  knows the last run. The product decides per job whether a run missed while the worker was down is
  caught up or skipped (section 5).
- **Heartbeat.** The scheduler worker writes a heartbeat every tick. If it stops, every job is
  missed: that is the first health check (critical).

### 3.1 Spike results (2026-11-28)

Spike on Symfony 7.4.25 and PHP 8.4: a small kernel with a host command
(`#[AsCommand]` + `#[AsPeriodicTask]`), a host service with two methods (`#[AsPeriodicTask]`, and
`#[AsCronTask]` with `transports:`), a Doctrine transport `headway_jobs` on SQLite, a flock lock store
and a filesystem cache, all shared between containers. Runs: one scheduler worker and two job
workers; scheduler worker stopped for 20 seconds; two scheduler workers with and without a lock, the
first one killed. Symfony 8 is left to the CI matrix.

**What holds**

- **Decorating the host's schedule providers works, with no change to the host's code.** A compiler
  pass that runs after Symfony's `AddScheduleMessengerPass` decorates every service tagged
  `scheduler.schedule_provider` (`scheduler.provider.default` built from the attributes, and the
  host's own `#[AsSchedule]` providers). The decorator returns a new `Schedule` with the same
  triggers (jitter included), whose messages are `RunJob`. The undecorated provider stays reachable
  by the job worker. `debug:scheduler` lists the decorated jobs.
- **The host keeps its worker command.** The host's schedule keeps its transport
  (`scheduler_default`), so a host that already runs `messenger:consume scheduler_default` changes
  nothing. Headway's own schedule (product tasks, screen jobs) adds `scheduler_headway`; one process
  can consume both (`messenger:consume scheduler_default scheduler_headway`).
- **Stable job ids come from the message**, not from Symfony's recurring message id (a hash that
  includes the trigger, so it changes with the schedule): `command:<input>` for a command
  (`command:app:import --source=erp`), `service:<service id>::<method>` for a service method, the
  message class plus Symfony's static provider id otherwise. Changing a task's arguments therefore
  changes its id; the host can pin an id (an optional attribute, to design).
- **Running the host's message on the job worker**: the handler finds the host's recurring message by
  job id, asks it for its messages with a context rebuilt from the scheduled time, and dispatches
  each on the bus with a `ReceivedStamp`, so it is handled synchronously in the job worker, inside
  Headway's recording. A `RedispatchMessage` (the `transports:` option) is unwrapped.
- **Output and errors**: a command gives back a `RunCommandContext` (output and exit code). A failing
  command gives a `HandlerFailedException` wrapping `RunCommandFailedException`, whose context still
  holds the output. A service method returns its result. All of it fits the execution record.
- **Overlap across workers**: a lock per job (`headway.job.<id>`) held by two job workers gave
  `skipped_overlap` as expected.
- **Missed runs**: with `stateful()`, a scheduler worker that restarts replays every occurrence
  missed while it was down, one by one, each with its own `triggeredAt` and `nextTriggerAt`. That is
  enough for the per-job policies (section 5) in Headway's message provider: `skip` records the
  occurrence as missed, `run_once` dispatches only the last missed one (the one whose next
  occurrence is still in the future) and records the others, `run_all` dispatches them all as
  `catch_up`.
- **Lock across scheduler workers**: with a shared lock and shared state, only one worker
  dispatched. When it was killed, the second one took over within a second, with no duplicate and no
  gap.

**What the spike changes in the design**

1. **`RunJob` is sent inside a `RedispatchMessage`.** A message yielded by a schedule is handled
   inside the scheduler worker: it carries a `ReceivedStamp`, so Messenger routing never applies.
   Routing `RunJob` to `headway_jobs` is not enough; without the redispatch the scheduler worker
   ran the job itself.
2. **Host schedules are decorated in place**, not copied into Headway's own schedule (section 3
   diagram): one Symfony schedule per host schedule plus `headway`, all consumed by the scheduler
   worker. The heartbeat and the lock are per schedule. `host_schedules` (section 10) becomes
   the list of host schedules Headway takes over, `all` by default.
3. **The host's `transports:` option is kept**: when a task names transports, its `RunJob` goes there
   instead of `headway_jobs`, so a host that sent a heavy task to its own queue keeps it there.
4. **Symfony's scheduler events change meaning for the host.** They fire twice:
   - on the scheduler worker, for the `RedispatchMessage`, where `PostRunEvent` means "sent", not
     "done";
   - on the job worker, for `RunJob`, because the `ScheduledStamp` travels with the envelope.

   In both cases `getMessage()` is no longer the host's message. Headway records from its own
   handler and does not rely on these events. The README must warn hosts that listen to them
   (upgrade note), and Headway can re-dispatch its own events (`JobStarted`, `JobFinished`) for them.
5. **Headway never uses `processOnlyLastMissedRun()`**: it applies to a whole schedule and hides the
   missed occurrences, which Headway must see to record them. The per-job policy replaces it.
6. **Shared state is required, not advised.** Without state, a restarted or new worker starts from
   "now" and the runs missed meanwhile are invisible. With a lock but no state, a takeover resets the
   checkpoint the same way. Without a lock, the shared state alone avoided duplicates in the spike, but
   only by timing: two workers read and write the checkpoint with no protection. Health checks
   (section 9): no state store (critical), no lock (warning), a lock store local to one server
   (flock, semaphore) (info, since Headway cannot know how many servers run the worker).
7. **Missed occurrences are grouped.** After a long outage a frequent job replays every occurrence
   (a week of an every-minute job is about 10,000). Headway records one `missed` execution per job
   and outage, with the count and the first and last missed times, not one row each.
8. **Lock TTLs**: the per-job overlap lock must outlive the run. With an expiring store (Redis,
   database), the job worker refreshes it while the run lasts, or its TTL is the job's maximum
   duration. The `wait` overlap policy re-sends `RunJob` with a `DelayStamp` instead of blocking a
   worker.
9. **Latency is fine for minute schedules**: the scheduler worker polls every second
   (`--sleep`), so a run is sent up to a second late, and the Doctrine transport adds 0.1 to
   0.7 seconds before the job worker starts it. The execution keeps both the scheduled time and the
   start time.

## 4. Where jobs come from

### 4.1 The host's code

This is **the main path** (decided 2026-11-28). Our projects run crontabs on servers today and will
move their jobs to Symfony's `#[AsCronTask]` anyway. The move can happen before Headway exists: the
Symfony schedules work alone, and Headway then picks them up without changing them.

The jobs the host already declares stay where they are:
- `#[AsCronTask]` and `#[AsPeriodicTask]` on commands or handlers;
- its own `ScheduleProviderInterface`.

The product reads those schedules, gives each job a stable id (from its attribute, or one the host
sets), and records its runs. Nothing moves out of the code, and the host's cron definitions stay
versioned.

The screens show these jobs read-only for their timing: their schedule is changed in the code. They
can still be **run now** and **paused**; a pause is stored in the database and applies until resumed.

### 4.2 The suite's products

Each product declares its **maintenance tasks** through the contracts, with a recommended schedule:

```php
interface RecurringTaskProviderInterface
{
    /** @return list<RecurringTask> id, label key, command or message, default schedule, enabled by default */
    public function recurringTasks(): array;
}
```

- Fluxx: prune runs and payloads (daily), self-heal (every 5 minutes), daily recap (at the
  configured hour), Observer push (when configured).
- Signalbox: prune the call log (daily). Flagman: evaluate (every minute).

With Headway installed, they run without the host writing any cron. The host can change their
schedule or turn them off from the screens. Without Headway, each product's docs keep telling
the host what to cron, as today.

### 4.3 The screens: schedulable targets

Operators create jobs from the screens, but only on **targets** that a product or the host exposes
through the contracts (suite.md 3.5):

```php
interface SchedulableTargetProviderInterface
{
    /** @return list<SchedulableTarget> id, label, parameters it accepts, permission needed */
    public function targets(): array;

    public function start(string $targetId, array $parameters, ObjectReference $cause): ?ObjectReference;
}
```

- Fluxx exposes every workflow, with its launch parameters. Headway starts it with the
  trigger `headway` and the execution as cause. The returned run reference links the execution to
  the run.
- The host exposes its own targets, for example a few console commands it marks as safe to schedule
  (`#[AsSchedulableCommand]`, with the options an operator may set). An operator never types a
  command line.
- A job from the screens stores a target, parameters, a schedule (a cron expression or an interval)
  and its policies (section 5).

## 5. Policies per job

| Policy | Values | Default |
|---|---|---|
| Overlap | `skip` (do not start while the previous run is still going), `wait` (start after it), `allow` | `skip` |
| Missed runs (the scheduler worker was down) | `skip`, `run_once` (one run for all the missed ones), `run_all` | `run_once` |
| Maximum duration | a duration: past it the run is flagged "too long"; optionally stopped when the job supports it | none |
| Timezone | an IANA zone; daylight saving time follows Symfony's cron rules | the host's default |
| Jitter | a random delay up to N seconds, to spread jobs set at the same minute | 0 |
| Environments | the kernel environments where the job runs | all |

Overlap uses a lock per job, so it holds across workers and servers. A skipped run is recorded as
`skipped_overlap`, not silently dropped.

## 6. Executions

Every run is recorded (`headway_execution`):
- what: job, scheduled time, trigger (`schedule`, `manual` with the operator, `catch_up`);
- how it went: start, end, duration, status, worker and host;
- what it produced: the last lines of its output (commands: the end of stdout and stderr,
  truncated; handlers: nothing unless they write to the execution's log), and the error with its
  class and message;
- links: the reference of what it started (a Fluxx run).

Statuses: `scheduled`, `running`, `succeeded`, `failed`, `skipped_overlap`, `missed`, `too_long`
(running past its maximum), `cancelled`.

A **missed** run is detected by comparing what the schedule expected with what was recorded. A run
expected more than a grace period ago (default 2 minutes) with no execution is missed. This also
covers a scheduler worker that stopped, and a `RunJob` message stuck in a transport with no worker.

Retention: executions pruned after a configurable period (default 30 days, failures 90 days), by the
product's own maintenance task.

## 7. Links with the other products

- **Fluxx**: the first cross-product flow of the suite (suite.md 7.8). A workflow scheduled from the
  screens starts with the trigger `headway`. Its run page shows "started by" with the job and
  execution link; the execution links to the run. When the run fails, the execution reports it
  (status `failed`, the run's error), so the timetable shows a broken night import even though the
  job itself only started it.
- **Flagman**: events `job failed`, `run missed`, `overlap skipped`; state `run too long`, `scheduler
  worker stopped`. Flagman's own evaluation tick runs from Headway when it is installed.
- **Signalbox**: later, HTTP jobs ("call this partner endpoint every hour") go through it.
- **Kit**: health checks, search (jobs by name), navigation counter (failed or missed runs today).

## 8. Screens

Built on the kit. Permissions (suite.md 5.4): `headway.view`, `headway.operate` (run now,
pause, resume, cancel), `headway.admin` (create and edit jobs, change product task schedules).

- **Jobs**: one row per job:
  - name and source (code, product, screens);
  - schedule in words ("every day at 06:00", "every 5 minutes"), next run;
  - last run status and duration, a strip of the last 20 runs;
  - paused flag.

  Filters by source, product, status. Sorted with failing and missed jobs first.
- **Job detail**:
  - definition (schedule, timezone, policies, target and parameters) and the next 10 run times;
  - history with duration and status, linked runs;
  - actions: run now, pause and resume, edit (jobs from the screens and product tasks).
- **Executions**: every run across jobs, filtered by status, job and period. Execution detail with
  output, error and links.
- **Today**: a timeline of the day (past runs as bars, next runs as marks), to see what runs at
  night and what overlaps. It reuses the kit's timeline once Fluxx's run timeline is promoted
  there (suite.md 2.3).

### 8.1 Mockup and decisions (2026-11-28)

The screens are drawn in `docs/mockup/screens.html` of the headway repository (built by
`docs/mockup/build.py`), on switchyard-ui's real stylesheet and icons inside the kit's shell, with
demo data matching [suite-pages.html](suite-pages.html). The user approved the mockup and its
proposals:

- **Menu**: Jobs · Today · Executions · Health. URLs: `/switchyard/headway/jobs`, `jobs/{id}`,
  `jobs/new`, `today`, `executions`, `executions/{id}`, `health`.
- **Jobs**: failing and missed jobs first, then by next run. The schedule is shown in words with
  the cron expression or interval below it. The strip shows the last 20 runs.
- **Job detail**: a job from the code shows its definition read-only, with a line saying it
  changes in the code. The internal job id (`command:…`, `service:…`) is shown in the definition.
  A bar chart of the last 30 durations sits above the history, with the maximum duration at the
  top.
- **Run now** has no confirmation: it does what the schedule would do anyway. Pause and resume have
  none either (easy to undo, suite.md 2.6).
- **Schedule a target** (`jobs/new`): cron or interval, with a preview of the next 10 runs. Creating
  and editing jobs is the suite admin's (suite.md 5.4, no per-product admin).
- **A job on a Fluxx workflow** lasts as long as the run it started: the execution stays `running`
  until the run ends, and a failed run fails the execution (section 7).
- **Executions**: live refresh. A switch, on by default, hides the successful runs of jobs that run
  every 5 minutes or more often (a 2-minute job makes 720 rows a day).
- **Execution detail**: scheduled time and start time (to see lag), duration, exit code, the
  error, and the last 50 lines of output. This answers the output question of section 14.
- **Today**: yesterday, today and tomorrow. Jobs that run every 5 minutes or more often are drawn as
  a band, with their failures still shown as bars. Headway draws its own timeline first and moves
  to the kit's when Fluxx's is promoted.
- **Two new switchyard-ui components** come out of the mockup: the run strip and the day timeline
  (`hw-` styles in the mockup). They are proposed to switchyard-ui before the screens are built,
  since a product never ships its own variant of a shared component (suite.md 2.6).
- **Statuses → tones**:

  | Status | Tone |
  |---|---|
  | `succeeded` | ok |
  | `failed` | bad |
  | `running` | running |
  | `scheduled` | neutral |
  | `missed` | warning |
  | `too_long` | warning, striped |
  | `skipped_overlap` | info (the policy did its job) |
  | `cancelled` | off |
  | paused job | off |

## 9. Health checks

- scheduler worker not running: no heartbeat for 2 ticks (critical);
- jobs waiting in the job transport with no consumer (critical);
- lock store or schedule state not shared while several workers run (warning);
- failed or missed runs in the last 24 hours (warning; Flagman rules can be stricter);
- a job paused for more than 7 days (info).

## 10. Configuration

```yaml
headway:
  transport: headway_jobs          # where RunJob messages go
  timezone: Europe/Paris           # default for jobs without their own
  missed_run_grace: 120            # seconds
  output_lines: 50
  retention: { executions: 30, failures: 90 }   # days
  host_schedules: all              # host Symfony schedules Headway takes over (4.1, 3.1), or a list
```

Product tasks, screen jobs, pauses and overrides are stored in the database: tables `headway_job`,
`headway_override`, `headway_execution`, `headway_heartbeat`.

## 11. Commands

- `headway:list`: jobs, next runs, last status.
- `headway:run <job>`: run now, recorded as manual (operator = CLI user).
- `headway:pause <job>` / `headway:resume <job>`.
- `headway:next <job> --count=10`: the next run times, to check a cron expression.

## 12. Migration from crontab

The README gives the path for each case:
- a crontab line running a console command: either mark the command `#[AsSchedulableCommand]` and
  create the job from the screens, or add `#[AsCronTask]` in the code;
- an existing `#[AsCronTask]`: nothing to do, it appears in the jobs screen;
- Fluxx's documented crons: delete them, the product tasks replace them.

## 13. Name

**Headway**, chosen on 2026-11-28: the railway term for the time between two trains on a line, the
interval of a recurring job. It completes the metaphor: Fluxx routes the flows, Tollbooth guards the
gate, Headway keeps the timetable, Signalbox controls the departures, Flagman raises the alarm.

It avoids `scheduler`, which Symfony already uses for its component and transports
(`scheduler_default`). Headway's own schedule is named `headway`, so its Symfony transport is
`scheduler_headway`.

Homonyms checked on 2026-11-28: `sevj/headway` is free and nothing uses the name in PHP. The largest
homonym is headwaymaps/headway, a maps server (Rust, 3k stars), in another field.

Other candidates considered:
- Stationmaster: free, but long as a prefix.
- Timetable: set aside because of pg_timetable, a PostgreSQL job scheduler (1.4k stars), in our
  field.
- Timekeeper: generic, several small packages use it.

Suite.md 3.5 names the Fluxx trigger `scheduler`; this document uses the product id `headway`
instead, to align when suite.md is updated.

## 14. Open questions

- Decided 2026-11-28: Headway reads the host's existing Symfony schedules (4.1). Our projects move
  from crontabs to `#[AsCronTask]` first.
- Decided 2026-11-28 (8.1): the last 50 lines of output are kept, no full log per execution.
- **Stopping a too-long run**: flag only, or stop it when possible (commands receive a signal,
  Fluxx runs are cancelled)?
- **Parameters at "run now"** (undecided): an operator reruns an import for a given date. V1 runs
  without parameters, but the `RunJob` message and the execution record carry a parameters field
  from the start, so the feature can come later without a schema change.
- **Dependencies between jobs**: really later, or does a common case need them now?

## 15. First steps

1. **Spike** on Symfony Scheduler: done on 2026-11-28, results in 3.1.
2. List the recurring jobs of our current projects (crontabs and Symfony schedules) to check the
   policies and the migration path against real cases.
3. Contracts for recurring tasks and schedulable targets, then Fluxx as the first target and the
   first product with recurring tasks.
4. Then the V1 in the order of section 2.
