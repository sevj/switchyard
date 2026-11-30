# Inbound pull — a Fluxx step that reads a Tollbooth source

Status: validated by the user on 2026-11-29 (section 8). Read with
[tollbooth-inbound.md](tollbooth-inbound.md) (sections 4, 8 and 13) and [suite.md](suite.md).

## 1. Why

Today a source hands each reception over as it arrives (**push**): a host `handler:` runs, or the source's
`workflow:` starts one Fluxx run per reception, through the schedulable-target contract
(`SuiteWorkflowStarter`). It suits webhooks and rare, large files. It fits less well:

- **many small receptions** (a stock file every minute, one mail per order): one run each, hundreds of runs
  a day, in parallel and in no particular order;
- **processing in batches** (an ERP that wants one import of the hour's files, not sixty);
- **reading the workflow**: the source says which workflow it starts, the workflow does not say where its
  data comes from;
- **the outcome**: a reception is `handled` as soon as its run is *started*. If the run then fails,
  Tollbooth still shows the reception as handled, and a replay has to start from Fluxx.

The proposal adds **pull**: a workflow, scheduled by Headway like any other, starts with a step that
takes the receptions waiting on a source, and the reception's state follows the run's outcome.

What stays with Tollbooth in both modes: fetching (SFTP, S3, IMAP, webhooks), waiting for a file to be
stable, deduplication, keeping the original, quarantine of unreadable items, replay, expectations and
the source's health. A Fluxx step never connects to an SFTP or a mailbox itself.

## 2. The two modes

| | Push (today) | Pull (proposed) |
|---|---|---|
| Who decides when | the arrival | the workflow's schedule (Headway job, or a run started by hand) |
| Runs | one per reception | one per batch |
| Order | none (runs in parallel) | `receivedAt`, oldest first |
| Reception state | `handled` when the run starts | `handled` or `failed` when the run ends |
| Configured on | the source (`workflow:`) | the source (`pull: true`) and the workflow's step |
| Suits | webhooks, rare files, low latency | frequent small items, batch imports |

A source is one or the other: `handler:`, `workflow:` or `pull: true`, exactly one (with or without
`outcomes:`, as today).

## 3. The contract (switchyard-contracts 1.4, namespace `Inbound`)

So that Fluxx does not depend on Tollbooth, as for schedulable targets:

```php
namespace Switchyard\Contracts\Inbound;

interface ReceptionFeedInterface
{
    /** The pull sources this product offers: name, partner, channel, label. @return list<FeedSource> */
    public function sources(): array;

    /**
     * Takes up to $limit receptions waiting on $source, oldest first, for $consumer (the run's reference)
     * until $leaseUntil. Taken receptions are no longer offered to anyone else until released.
     *
     * @return list<FeedItem>
     */
    public function claim(string $source, ObjectReference $consumer, int $limit, \DateTimeImmutable $leaseUntil): array;

    /** The content of a taken reception, as a stream (files can be large). @return resource */
    public function open(string $receptionId);

    /** One taken reception failed (unreadable, refused by the workflow): failed now, with its reason. */
    public function fail(ObjectReference $consumer, string $receptionId, string $reason): void;

    /**
     * The consumer is done: every reception it still holds is handled ($succeeded) or failed with $reason.
     * Called once, at the run's end; the receptions failed one by one stay failed.
     */
    public function finish(ObjectReference $consumer, bool $succeeded, ?string $reason = null): void;

    /** The consumer gives the receptions back untouched (its run was cancelled): they wait again. */
    public function release(ObjectReference $consumer): void;
}
```

`FeedItem`: `id`, `source`, `receivedAt`, `externalId`, `contentType`, `size`, `metadata` (file path,
sender, subject…), and `reference` (`tollbooth:reception:<id>`, for correlation). No content in the item:
it is read with `open()`, so a batch of large files does not sit in memory.

## 4. Tollbooth

- Configuration: `pull: true` on a files or mailbox source (on a webhook source too, for events to batch).
  The source keeps `poll_every`, `expect`, `retention` and `outcomes` as they are.
- A new state, `claimed`, with the consumer's reference and the lease's end. `received` → `claimed` →
  `handled` | `failed`. A lease that ends without `finish()` (a worker killed mid-run) puts the reception
  back to `received`; the next claim takes it again.
- Replay of a `failed` (or `handled`) pull reception = back to `received`: the next run takes it. The
  screens say "waiting for the next run of <workflow>" instead of starting anything.
- Outcomes (`outcomes:`) are published at `finish()`, for the handled receptions only.
- Health: a new finding when the oldest waiting reception of a pull source is older than a threshold
  (default: three times the source's `poll_every`, at least 1 hour): "12 receptions waiting for 3 h:
  is the workflow scheduled?". The expectations (`expect:`) do not change: they look at receptions.
- `ReceptionFeed` implements the contract; registered only when switchyard-contracts ^1.4 is installed.
- Points to cover in the module as it stands (feature/ajustements c77c8c2, from the agent holding it):
  - sources also come from `#[Webhook]` (`WebhookPass` → `SourceRegistry`, normalised through
    `InboundConfiguration`): `pull` goes into the configuration tree, so the attribute gets it too;
  - the tree requires `handler`, `workflow` or `outcomes`: `pull: true` becomes a fourth accepted case,
    exclusive with `handler` and `workflow`;
  - `claimed` in the `Pruner` (never purge the content of a reception under lease), in
    `ReceptionState::canReplay()`, in the dashboard counters (`InboundBoard`, the "to replay" figures) and
    in the Flagman signals (failed, quarantined): a claimed reception is neither;
  - webhook calls are in the monitoring (group `@webhooks`): a claimed reception is not a call, keep the
    two apart on the screens.

## 5. Fluxx

- A ready-made step, `InboundReceptionsStep` (type `read`), configured with the source and a batch size:

  ```php
  new S('read_feed', 'Read the stock feeds', WorkflowStepType::Read,
      new InboundReceptionsStep(source: 'stock_feed', limit: 100)),
  ```

  It claims for the run (`fluxx:run:<id>`), lease = the run's maximum duration or 1 hour, and returns one
  record per reception: `reception` (id), `source`, `receivedAt`, `metadata`, `reference`. A following
  step reads the content with `InboundReceptions::open($record)` (a small helper over the contract).
- Nothing waiting: the step returns no record and the run ends `succeeded` with "0 reception" in its
  report. Option `skip_when_empty` (default true) so that an empty run is not counted in the statistics.
- Per reception (decision 2): Fluxx counts the records in error but does not keep which ones, so a step
  says it itself: `InboundReceptions::reject($record, $reason)` calls `fail()` at once, and the rest of
  the batch goes on.
- At the run's end (decision 1), a listener on the run's terminal status (as `RunSignals` does for the
  signals, after the flush) calls `finish()` for every source the run claimed from: `completed` and
  `completed_with_warnings` → succeeded; `failed` and `partially_failed` → failed with the run's error
  (the receptions a step rejected are already failed); `cancelled` → `release()`. A relaunch of the run
  claims nothing again: the receptions to retry are replayed from Tollbooth, and the next run takes them.
- The run's cause stays the one that started it (Headway, a person); each record carries its reception's
  reference, so the run page lists the receptions it read and Tollbooth's reception page links to the run.
- Validation at boot: the step names a source no installed product offers → a clear error, as for an
  unknown workflow target today.

## 6. Headway

Nothing new: the workflow is a schedulable target (`fluxx.workflow.<code>`), scheduled from the screens
("every 10 minutes") or from code. The pull source's health tells when nobody schedules it.

## 7. Demo

Keep `stock_feed` in push (the example of one run per file) and move `price_lists` (CSV attachments to
prices@us.test) to pull, with a `price_lists_import` workflow scheduled every 10 minutes by Headway, so the
demo shows both modes side by side.

## 8. Decisions (2026-11-29, with the user)

1. **Settled at the run's end**: a failed run leaves its receptions failed and replayable.
2. **Partial failures per reception**: the receptions whose records failed are failed, the others handled.
3. **The option is `pull: true`**, next to `handler:` and `workflow:`.
4. **Webhooks too.** The partner still pushes the event to Tollbooth, which records it at once (receiving
   does not change); `pull` is only about how a workflow consumes what Tollbooth recorded: in batches,
   for events that come in numbers and need no immediate reaction. Push stays the default.
5. **Split**: the agent holding Tollbooth does switchyard-contracts 1.4 and Tollbooth; agent J does Fluxx
   and the demo. Contracts first, so Fluxx builds on the real interface.
