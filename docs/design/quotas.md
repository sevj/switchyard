# Quotas — design

Status: decided, 2026-11-30, not yet built. Signalbox respects a partner's quotas before it calls it, and Fluxx
waits for them instead of failing. Mockup: fourth row of the suite canvas, screens SbApi and FxQuota.

Read with [signalbox.md](signalbox.md) and [fluxx-ui-inventory.md](fluxx-ui-inventory.md).

## What already exists

- **Fluxx defers a step.** A throwable implementing `WorkflowDeferralInterface` (`deferredUntil()`) makes
  `WorkflowRetryScheduler::scheduleDeferral()` plan the step again at that time, without counting a retry.
  `WorkflowStepRun::markWaiting()` shows a step as **Waiting** ("Attente prévue") with a message and its next
  attempt.
- **Fluxx's Runtime lists rate limiters.** `RateLimiterSnapshotProvider` reads every service tagged
  `rate_limiter` (attribute `name`): a Symfony limiter declared by any bundle shows there with no code.
- **Signalbox's failures cross products through switchyard-contracts.** `PartnerCallFailed` implements
  `CategorizedFailure`, which Fluxx reads without knowing Signalbox. `Category::Quota` exists.

## Decisions

### Signalbox

1. **Configuration.** `partners.<client>.limits: ['60/minute', '10000/day']`, the syntax of Tollbooth's limits
   (the parser is copied: Signalbox does not depend on Tollbooth). An invalid limit stops the build.
   `signalbox.rate_limit.cache_pool`, `cache.app` by default.
2. **Limiters.** Each limit is a Symfony `RateLimiterFactory`, clock-aligned fixed window like Tollbooth's,
   named `signalbox.<client>.<window>` and tagged `rate_limiter` with `owner: signalbox`. Fluxx's Runtime lists
   them as they are.
3. **Before sending.** `PartnerTransport::request()` consumes one token on each limiter of the client. When one
   refuses, no HTTP call is made: a send is recorded with `Category::Quota` and the outcome **held**, and
   `PartnerQuotaReached` is thrown (a `PartnerCallFailed`, not a business failure) with `retryAt()`, the latest
   `getRetryAfter()` of the refusing limiters.
4. **The partner's signals.** On 429 and 503, `Retry-After` (seconds or HTTP date); on any response,
   `X-RateLimit-Remaining` / `X-RateLimit-Reset` and the IETF draft's `RateLimit-*`. When the partner says
   "0 left" or answers 429, Signalbox stores a block in the cache until its reset time: the next sends are held
   without reaching the partner, and throw the same exception with the partner's time.
5. **Screens.** A client's page shows its quotas (used, limit, reset) and a block learned from the partner; the
   sends list filters the held sends; Signalbox's block of the suite's general page has a fact per limited client.
6. **Health.** A warning, not a build failure, when the limiters' cache pool is not shared between servers:
   each server would then count on its own.

### The contract (switchyard-contracts 1.5)

`Switchyard\Contracts\Failure\RetryLaterFailure extends CategorizedFailure`, `@experimental` like `Link`:

```php
interface RetryLaterFailure extends CategorizedFailure
{
    public function retryAt(): \DateTimeImmutable;

    /** Why, already worded for people: "loopline quota (60/minute)". */
    public function reason(): string;
}
```

Signalbox's `PartnerQuotaReached` implements it; Fluxx reads it without knowing Signalbox. Pushed on
`feature/ajustements` of switchyard-contracts.

### Fluxx

1. **A refusal waits.** `FluxxRuntime` treats a `RetryLaterFailure` (the throwable or one of its previous) like a
   `WorkflowDeferralInterface`. The step shows **Waiting until 14:32**, its reason as message, through a new
   `WorkflowStepRun::markHeld(until, reason)`: status Waiting, next attempt `until`, and neither `retryCount`
   nor `pollAttempts` counted. A quota wait does not use up the retry policy. No new status, no migration.
2. **`rateLimiter:` on a step.** `WorkflowStepDefinition` gets `rateLimiter` (a name or a list), read from the
   `rate_limiter` locator. Before the step's work, and for a loop or a chunked step before each iteration, the
   engine checks the limiter; refused, the step waits as above until `getRetryAfter()`.
3. **No double counting.** A limiter tagged `owner: signalbox` belongs to Signalbox, which consumes a token when
   it sends: Fluxx only **checks** it (`consume(0)`, remaining tokens), and waits when it is at 0. A limiter of
   the application (no owner) is **consumed** by Fluxx, one token per run of the step or per iteration. Nothing
   is listed by hand: the tag attribute decides.
4. **`PartnerCallStep`** declares the limiters of its client (`signalbox.<client>.*`) by default, so Fluxx checks
   them before starting the work and does not stop halfway through a chunk; `RetryLaterFailure` stays the safety
   net when the partner itself says no.
5. **Visibility.** On the yard plan, the track from a step to a Signalbox client shows the quota used and how many
   steps are waiting; the Runtime (FxQuota) shows the limiters (already automatic) and the steps waiting on a
   quota with their resume time.

### Interrupted chunks

A chunk the partner stops halfway (a 429 Signalbox did not see coming) resumes from the loop cursor when the
step is idempotent; otherwise it follows today's retry behaviour. Documented as such, not changed.

## Order of work

1. switchyard-contracts 1.5: `RetryLaterFailure`.
2. Signalbox: limits, limiters, holding before sending, the partner's signals, screens, health.
3. Fluxx: `markHeld`, the `RetryLaterFailure` adapter, `rateLimiter:`, the owner rule, `PartnerCallStep`'s
   default limiters, Runtime and yard plan.
4. The demo: a limited client (`loopline`, 60/minute) whose bursts wait.

Not started before `feature/links` is merged into `feature/ajustements`.
