# Held receptions and configurable deduplication — design

Status: built, 2026-12-01 (Fluxx 2.2.0, Tollbooth 1.3.0, switchyard-ui 1.6.0); decided (with the user: the state is `held`, `max_hold` is one hour by default, a lock conflict
tries again after 30 seconds), not yet built. Tollbooth holds a reception whose handling is refused for now (a Fluxx
run already running on the same object), instead of failing it, and lets each source choose how it deduplicates.
Fluxx's lock conflict says when to try again.

Read with [tollbooth-inbound.md](tollbooth-inbound.md) and [quotas.md](quotas.md) (the `RetryLaterFailure` contract).

## Why

A host (the Sipperec connector) moves its HubSpot webhooks to a Tollbooth source. Two needs come out of it:

- **The same content arrives again, legitimately.** A HubSpot workflow posts `{"siret": "…", "id": "…"}` each time an
  organisation must be enriched again, and `{"id": …, "object_type_id": …}` each time a contact changes. Today a
  reception is a `duplicate` when *any* earlier reception of its source has the same fingerprint or external id, for
  the whole retention (90 days by default): the second change of a contact would never be handled, and the sender,
  answered 200 `duplicate: true`, would not send it again.
- **Handling must wait for a run in progress on the same object.** The workflow such a webhook starts is locked per
  business key (`lock_partition: <hubspot id>:<siret>`). A second reception for the same key while the first run is
  going makes `FluxxEngine::run()` throw `WorkflowExecutionLockConflict`. Under Tollbooth the reception becomes
  `failed` and spends Messenger's retries, the retries may run out while the run is still going, and the screen says
  "failed" where the truth is "waiting for run X".

## What already exists

- **switchyard-contracts 1.5** has `Failure\RetryLaterFailure extends CategorizedFailure` (`retryAt()`, `reason()`),
  `@experimental`. Signalbox's held calls implement it; Fluxx's runtime waits on it inside a step
  (`FluxxRuntime`, `StepHeldException`, `WorkflowStepRun::markHeld()`).
- **Fluxx**: `WorkflowExecutionLockConflict` (`workflowCode()`, `lockKey()`, `activeRunId()`) is thrown by
  `WorkflowExecutionLockManager::acquire()` when another run holds the lock and the lock is not stale. Fluxx's own
  commands and relaunch controllers catch it to say "already running".
- **Tollbooth**: `ReceptionHandling::handle()` runs the source's handler or starts its workflow; any throwable other
  than `UnreadableReception` makes the reception `failed` (rethrown under Messenger, so its retry strategy applies).
  `DoctrineReceptionStore::original()` decides duplicates: same source, any state but `duplicate` and `rejected`,
  same fingerprint, or same external id when there is one; no time bound.
- The word **waiting** is taken in Tollbooth: the `received` receptions of a `pull` source waiting to be read
  (`ReceptionStoreInterface::waiting()`, the health finding of the same name). The new state is therefore **held**,
  the word Signalbox (held calls) and Fluxx (`markHeld`) already use for "not now, at that time".

## 1. Fluxx: a lock conflict says when to try again

`WorkflowExecutionLockConflict` implements `RetryLaterFailure`:

- `retryAt()`: now plus `fluxx.runtime.defaults.lock_conflict_retry_seconds` (new key, 30 by default). Not the end of
  the active run, which nobody knows; a stale lock is already recovered by `acquire()` itself, so a conflict always
  means a live run.
- `reason()`: `run <active run id> is running on <lock key>`, worded for people, in English like every reason of the
  contract.
- `isBusinessFailure()`: false.
- The class keeps its name, its accessors and its message: Fluxx's commands and controllers that catch it are
  unchanged.

Effects:

- **Any product that starts a workflow** reads "try again at" without knowing Fluxx: Tollbooth (section 2), and
  later Headway if it learns the contract (it does not today: an execution that meets a locked workflow still fails,
  as now).
- **A step that starts another run** (a run started from inside a step) and meets the lock now **waits** (`markHeld`,
  no retry counted) instead of failing: `FluxxRuntime` already treats a `RetryLaterFailure` in the chain that way.
  It is a change of behaviour, for the better, stated in the upgrade notes.

Version: Fluxx 2.2.0 (new configuration key, a public class implementing a new interface). No schema change.

As built (Fluxx 2.2.0, after review): the conflict does not wait when the lock belongs to the run whose step starts
the new run or to one of its ancestors (followed through `fluxx:step:` causes; the synchronous engine now records its
current step too), since that run waits for the step and would never release its lock. A step waits for another
run's lock at most `lock_conflict_max_wait_seconds` (1800 by default), then the conflict is an error again.

## 2. Tollbooth: held receptions

When handling a reception throws a `RetryLaterFailure` (the throwable or one of its previous), from the host handler
or from starting the source's workflow:

- the reception becomes **`held`**, with `held_until` (the failure's `retryAt()`), `held_reason` (its `reason()`) and
  `held_since` (the first time it was held, kept across holds);
- the attempt is recorded in its history with the state `held` and the reason; it is **not** a failure: Messenger's
  retry strategy is not used (the exception is not rethrown), and no failure signal is emitted;
- it is handled again once `held_until` has passed, by a recurring task `tollbooth:inbound:resume` (Headway product
  task, every minute) that hands the due held receptions to their handling. Not a delayed Messenger message: where
  `HandleReception` is routed synchronously, it would be handled at once and loop on the same refusal. A held
  reception therefore goes on up to a minute after its time;
- a source bounds the wait: `max_hold` (`1 hour` by default). A reception due again after `held_since + max_hold` is
  not held any more but **`failed`**, with the reason (`held for more than 1 hour: run … is running on …`); the failure
  signal goes out (an alerting product can warn), and the reception can be replayed as any failed one.

Held receptions on the same object are not ordered among themselves: each tries again at its time, and the workflow's
lock lets one through at a time. That is enough for "handle every notification once the previous run is done"; strict
ordering is not a goal.

Screens: the state `held` in the receptions list and on a reception's page, with the tone *waiting* (the notice
`.sy-notice.waiting`, switchyard-ui 1.6), the reason and "tries again at 14:32 (held since 14:20)". The page shows a held reception's history like any other.

Health: a finding when a source has receptions held for more than half its `max_hold` (warning), so a stuck run shows
before the receptions fail.

`ReceptionState::Held` can be replayed by an operator (it is then handled at once). A held reception is never
pruned before it ends.

## 3. Tollbooth: deduplication per source

```yaml
tollbooth:
  inbound:
    sources:
      hubspot:
        channel: webhook
        path: /api/webhook
        deduplicate:
          by: none          # either (default) | external_id | content | none
          within: ~         # a duration ("10 minutes"): compare with recent receptions only; empty: the whole retention
```

| `by` | A reception is a duplicate when an earlier one of the source has |
| --- | --- |
| `either` (default) | the same external id or the same fingerprint: today's rule |
| `external_id` | the same external id (event id, file name, Message-ID); a reception without one is never a duplicate |
| `content` | the same fingerprint |
| `none` | nothing: every reception is handled |

- `within` bounds the comparison to the receptions received since now minus that duration. It absorbs a sender's
  immediate retries without refusing a real resend days later.
- Earlier receptions in `duplicate` or `rejected` never count, as today.
- The defaults keep today's behaviour exactly: no host changes by upgrading.
- Configuration errors, at container build: `by: external_id` on a webhook source without `event_id` (it would never
  find a duplicate, which is `none` said in a misleading way); `within` that is not a positive duration.
- The answer to the sender does not change: 202 for a new reception, 200 `duplicate: true` for a duplicate.
- The query keeps using the source and fingerprint index; with `within`, the bound is on `received_at`, which the
  receptions table indexes per source (to check at build: add `(source, received_at)` if missing, through
  `switchyard:setup`).

Version: Tollbooth 1.3.0, with the held state, its three columns (`held_until`, `held_reason`, `held_since`, added
by `switchyard:setup`) and the resume task.

## 4. The connector that asked for it

For reference, not part of the products: the Sipperec connector replaces its `/api/webhook` controller with a source
`hubspot` on the same path:

- `verify: { type: provider }` with a host `InboundVerifierInterface` accepting either of its two senders (a shared
  secret header for HubSpot workflows, the v3 signature for CRM subscriptions);
- `handler:` its current dispatching (INSEE enrichment, notifications to Eogile), unchanged, starting the workflows
  as today and letting `WorkflowExecutionLockConflict` through;
- `deduplicate: { by: none }`: a duplicate costs nothing there, a dropped notification is lost;
- `max_hold` left at one hour, Messenger's retry strategy on `tollbooth_inbound` for real failures (Eogile down).

## Order of work

1. Fluxx 2.2.0: `WorkflowExecutionLockConflict` implements `RetryLaterFailure`, the retry delay key, tests (a
   conflict seen from a step waits; commands still say "already running"), changelog.
2. Tollbooth 1.3.0: `deduplicate`, then the held state, `max_hold`, the resume task, screens, health, tests on
   PostgreSQL, changelog; the demo gets a source that meets a locked workflow.
3. `docs/compatibility.md`: Fluxx 2.2 and Tollbooth 1.3 rows.
4. The connector's branch (section 4).

## Open questions

- Should `tollbooth:inbound:resume` also wake held receptions as soon as the run they wait for ends (Fluxx dispatches
  `TargetFinished`)? Not in this version: the reason carries the run id as text only, and a 30-second retry is enough.
