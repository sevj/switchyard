# Loop output — design

Status: decided 2026-12-01 with the user (a Fluxx evolution rather than recomputing, before the loop, what the loop
will do), to build in Fluxx 2.3.0.

A loop can name one of its inner steps as its **output**: the records that step produces in every batch add up, and
the steps after the loop read them with `reads`, as they read any ancestor.

## Why

The Sipperec connector moves the contact side of `efficy_sync` into a loop over contact keys (connector,
`docs/efficy-sync-loop.md`), so that no step holds 30,000 contacts and 35,000 functions at once. Three steps after
the loop need what the batches did:

- the final check compares the records the run handled and wrote with what HubSpot holds, and lists HubSpot records
  this import did not handle;
- the contact ↔ contact links need the HubSpot id of both contacts, which may be written in two different batches;
- a last pass on emails settles those a batch could not set because HubSpot gave them to a contact of another batch.

Today nothing leaves a loop: a step outside it cannot read an inner step (`reads` refuses the loop: "produces no
records"), and the terminal inner step stores no output at all, having no step after it. The alternative was to work
out before the loop the keys the batches would produce: the same rules written twice (the function transform splits
one Efficy row into several HubSpot records), and a check that compares against a guess instead of against what the
run did. Any loop that wants a summary or a check after its batches meets the same wall.

## The API

```php
WorkflowStepDefinition::loop(
    code: 'efficy_contacts',
    name: 'Contact batches',
    dependsOn: ['efficy_contact_plan'],
    maxIterations: 200,
    maxInFlight: 2,
    pruneCompletedIterations: true,
    output: 'efficy_contact_batch_summary',   // an inner step; its records are the loop's output
    steps: [...],
),

new WorkflowStepDefinition('efficy_sync_verify', ..., dependsOn: ['efficy_contacts'], reads: ['efficy_contacts']),
```

```php
$keys = $input->recordsFromAncestor('efficy_contacts');   // the summary records of every batch, batch 1 first
```

- `output` names an inner step of the loop, at any place in it (the terminal step or not). A name that is not an inner
  step of that loop is refused when the definition is built.
- `reads` may name a loop that declares an output; a loop without one is still refused, with a message that points to
  `output`.
- The steps right after the loop do not receive the output as their direct input: they read it, explicitly. A step
  that does not need it loads nothing.
- The output holds what the batches produced, so it should stay small: a summary (keys, ids, flags), not the data
  itself, or the step reading it loads it all again, which the loop was meant to avoid. The README says so.

## Storage

- When the output step of batch N completes, its records are stored as one payload whose source is the **loop's own
  step run** (created when the loop starts, and the source of nothing else), whose target is the **loop's code**, and
  whose sequence is **N**. A payload already stored for batch N is replaced first: a batch run again (resume, relaunch
  from a batch) leaves one output per batch.
- Reading the loop takes that step run's payloads aimed at the loop, by sequence: batch 1 first, whatever the order
  the batches finished in.
- `pruneCompletedIterations` deletes the payloads aimed at inner steps only: the output stays.
- Relaunch:
  - loop preserved, a step after it relaunched: the step runs of the loop are cloned, and its output payloads are
    cloned with them as any read ancestor's output (`cloneReadPayloads`, unchanged: the loop's payloads are aimed at
    the loop, which is in the reader's lineage);
  - loop relaunched or resumed from batch N: the output of batches 1 to N-1 is cloned onto the new loop step run;
    batches N and after store theirs again.
- No schema change: payloads already have a source step run, a target name and a sequence.

## Out of scope

- An output made of several inner steps: one is enough (a step can merge what it needs, `reads` included).
- Passing the output as direct input to the steps after the loop.
- Showing the output on the screens beyond what a read ancestor already shows (the workflow page lists `reads`).

## Order of work

1. Fluxx 2.3.0: `output` on `WorkflowStepDefinition::loop()` and `WorkflowLoopConfiguration`, definition checks,
   storage in `FluxxRuntime`, reading, relaunch from a batch; tests on SQLite and PostgreSQL (output in batch order
   with batches finishing out of order, pruning keeps it, resume and relaunch from a batch give one output per batch,
   a relaunched reader after a preserved loop); README *Loops*; changelog.
2. `docs/compatibility.md`: the Fluxx 2.3 row.
3. The connector's loop (its own design).
