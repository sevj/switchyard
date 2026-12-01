# Caused work — what a run, an API call or a job caused, read in one place

Status: decided, 2026-12-01 (section 9), not yet built. Mockup:
https://claude.ai/artifact/XVdv15XuukoJCq9uUr8kGE (Signalbox sends, variant B; Fluxx run page; suite activity).

Read with [suite.md](suite.md) 2.8 and 3.5, [signalbox.md](signalbox.md) 7 to 9, and [links.md](links.md).

## 1. Why

A Fluxx run of a real host (Sipperec's `efficy_sync`) makes about a thousand HubSpot calls and two hundred Efficy
calls. Signalbox records every one with its cause, the step that made it, so the information is there. It is not
readable:

- Signalbox's **Sends** page shows one call per row, newest first. A run fills pages of nearly identical rows; a
  failing step is lost among them.
- **Callers** adds the calls up per workflow and partner over 24 hours. It says how much a workflow calls a
  partner, not what one run did.
- Fluxx's **run page** lists the calls a step caused one by one, as links. Nobody reads a thousand links.
- The suite's **home** shows recent activity in a few lines per product. A live feed of everything that happens
  would be drowned by the calls.

What people want to know is at the scale of the work, not of the call: *run 412 made 1 166 calls, 12 waited for
HubSpot's quota, none failed*. This document groups what a unit of work caused, in each product, without a
product depending on another.

## 2. The unit of work

Signalbox records the **cause** of a send: the object of another product that was running when it was made. For
Fluxx it is the step (`fluxx:step:{runId}/{stepCode}`, `Fluxx\Switchyard\StepCause`), for Tollbooth the API call
being served, for Headway the job execution.

The cause is the right detail but the wrong group. A step is part of a run, and the run is what people follow.
Each product calls this larger object the **unit of work**:

| Product | Cause | Unit of work |
| --- | --- | --- |
| Fluxx | the step: `fluxx:step:412/hubspot_company_write` | the run: `fluxx:run:412` |
| Tollbooth | the API call: `tollbooth:call:01JD…` | the same call |
| Headway | the job execution: `headway:execution:01JD…` | the same execution |
| none | no cause | no unit of work |

A run that a Headway job started is still its own unit of work: the run page already shows what started it
("started by", suite.md 3.5), so the chain is followed by links, not folded into one group.

**Signalbox never cuts another product's id** (proposed, to confirm). The run is visible inside the step's id today, but its format
belongs to Fluxx and may change. The product that names the cause also names its unit of work.

## 3. Contracts (switchyard-contracts 1.6)

### 3.1 The current unit of work

```php
namespace Switchyard\Contracts\Correlation;

/**
 * Implemented next to CurrentCauseProviderInterface by a product whose causes are part of something larger:
 * Fluxx's step is part of its run. Asked to the same provider that gave the cause, so both always agree.
 */
interface CurrentWorkProviderInterface
{
    /** The unit of work the current cause belongs to, null when there is no current cause. */
    public function currentWork(): ?ObjectReference;
}
```

A new interface rather than a method added to `CurrentCauseProviderInterface`, so existing providers keep
working. A provider that does not implement it has a unit of work equal to its cause: Tollbooth and Headway need
no change.

### 3.2 What an object caused, in a few facts

```php
namespace Switchyard\Contracts\Correlation;

/** One short fact about what an object caused, already translated: "hubspot 952 calls", "12 held by the quota". */
final readonly class CausedFact
{
    public function __construct(
        public string $text,
        public Tone $tone = Tone::Neutral, // Reference\Tone, section 3.4
        public ?string $url = null,        // the product's page that lists them
    ) {}
}

/** Tagged switchyard.caused_facts_provider. Fast: a few indexed queries, no remote call. */
interface CausedFactsProviderInterface
{
    public function product(): string;

    /** @return list<CausedFact> at most four, the worst first; empty when this product knows nothing of it */
    public function factsFor(ObjectReference $work): array;
}
```

The suite's activity feed (section 6) shows them as chips under a unit of work. Any page may show them.

### 3.3 A product's section on another product's object

```php
namespace Switchyard\Contracts\Correlation;

/**
 * One product's part of another product's object page: Signalbox's "Partner calls" on a Fluxx run.
 * Tagged switchyard.object_section_provider. Same rules as PartnerSectionProviderInterface: fast, no remote call.
 *
 * @experimental
 */
interface ObjectSectionProviderInterface
{
    public function product(): string;

    public function section(ObjectReference $object): ?ObjectSection;
}

final readonly class ObjectSection
{
    /**
     * @param string            $title    already translated: "Partner calls"
     * @param int|null          $count    shown next to the title in the tab: 1 166
     * @param list<SectionCard> $cards    one per partner: title, subtitle, SectionFacts, a SectionSeries whose
     *                                    points have a highlighted part (the held calls)
     * @param SectionTable|null $table    SectionColumns (label, numeric) and SectionRows of SectionCells (text,
     *                                    url, tone); each row has one cell per column, checked when built
     * @param string|null       $url      the product's own page with everything: the sends of the run
     * @param string|null       $urlLabel "All 1 166 sends in Signalbox"
     */
    public function __construct(
        public string $title,
        public Tone $tone = Tone::Neutral,
        public ?int $count = null,
        public array $cards = [],
        public ?SectionTable $table = null,
        public ?string $url = null,
        public ?string $urlLabel = null,
    ) {}
}
```

The section is data, never HTML: the page that shows it draws it with switchyard-ui, so every section looks the
same in every product, as the partner page already does with `PartnerSection`.

### 3.4 The state of a referenced object

`ResolvedReference` gains an optional `?ReferenceState $state`, last in the constructor: a short translated label
and a `Reference\Tone` (`neutral`, `ok`, `running`, `warning`, `bad`), like a run's status badge. The same enum
colours the caused facts and the object sections: it lives in `Reference`, which depends on nothing, so
`Correlation` can use it. A resolver that gives none is shown as
today. Fluxx's resolver gives the run's status, so Signalbox writes `efficy_sync #412 · running` with the running
tone, and the label follows the run as the page refreshes.

## 4. Signalbox (1.3)

### 4.1 Recording the unit of work

- `signalbox_send` gains a nullable `work` column, `VARCHAR(255)` like `cause`, with an index on `(work, sent_at)`.
  `switchyard:setup` adds both; nothing is backfilled.
- `CurrentCause` keeps the provider that answered: when it implements `CurrentWorkProviderInterface`, `work` is
  its answer; otherwise `work` is the cause.
- Sends recorded before the upgrade have no `work`. They are grouped by their cause (`COALESCE(work, cause)`): an
  old run shows one group per step until retention removes it.

### 4.2 Sends, grouped by cause (variant B of the mockup)

The page stays about **calls**: the user chose variant B because, in variant A, a row about the run made the page
look like Fluxx (decision 1). A row tells how many calls, to whom, and how they ended; the unit of work is what
caused them, written small with its product's mark.

- A selector **group by: cause | endpoint | none**, kept in the URL (`group=`). `cause` is the default; `none` is
  today's list, whose cause column then names the unit of work before the step.
- **Grouped by cause**, one row per unit of work over the period and filters, the latest call first:
  - the number of calls and the partners with their share (`1 166 calls · hubspot 952 · efficy 214`);
  - "caused by", the product's mark (`sy_product()`), the reference's label from its resolver
    (`efficy_sync #412`) and its state with its tone (`running`, section 3.4);
  - the outcome as one bar: answered, held by the quota, failed, with the three counts;
  - failure rate, p95, time of the last call and the span (`10:02 → 15:04`).
  - Sends without a cause form one last group, "No cause recorded".
- **Unfolded**, one line per request: partner, method and endpoint, the template Signalbox already records (`PATCH /crm/v3/objects/companies/{id}`),
  the step as a subtitle, the answers grouped by status (`200 × 409`, `held × 9`, `429 × 3`), the last error in
  the partner's words when there is one, p95, and a link to those sends (`?work=…&endpoint=…`, the list).
- **Grouped by endpoint**: the same rows with the two levels swapped: a request first, unfolded by unit of work.
- A group with failures carries the bad row tint, like a failing partner on Partners.
- Groups are paginated by 25. The counts come from one `GROUP BY COALESCE(work, cause), partner, method,
  endpoint, status` over the period, on the existing `sent_at` index; a held call is one whose category is
  `quota` and error code `held` (`Send::isHeld()`). The p95 is computed as on Partners, in PHP from the sorted
  durations, read in one query for the groups of the page only. The unit of work's labels are resolved once per
  page.

### 4.3 Live refresh keeps the open groups

The page is live (Signalbox 1.2). A refresh replaces the list, and with it which groups are unfolded. The groups
are `<details data-refresh-keep="{work}">`; switchyard-ui (1.7) reopens after a refresh every `details` whose
`data-refresh-keep` was open before it. It is a generic attribute of the live refresh, for every product.

### 4.4 Providers

- `CausedFactsProviderInterface`: for a unit of work, the calls per partner (`hubspot 952 calls`), the held calls
  (warning), the failures with the most frequent status (`3 failures · 429`, bad) and an open problem it caused
  (bad), the worst first, at most four, each linking to the grouped sends filtered on that unit of work.
- `ObjectSectionProviderInterface`: for a unit of work, the **Partner calls** section: one card per partner
  (calls, failures, held, p95 over the run, a series of calls per 30 seconds with the held ones highlighted, the
  partner's host and quota as subtitle) and a table by cause then partner (calls, failures, held, p95, "N sends →").
  The same section serves Fluxx runs, Tollbooth calls and Headway executions with no code of their own.

## 5. Fluxx (2.3)

- `StepCause` implements `CurrentWorkProviderInterface`: `fluxx:run:{runId}`.
- The run page shows one tab per `ObjectSection` the other products give for `fluxx:run:{runId}`, after its own
  tabs, titled with the section's title and count: **Partner calls 1 166** when Signalbox is installed, nothing
  otherwise (contracts stay optional). The tab draws the cards and table with switchyard-ui, and the section's
  `url` as "All 1 166 sends in Signalbox →".
- A step's row in the run keeps its current link to its sends; the list of caused sends per step goes away, the
  table of the section replaces it.
- Fluxx's activity entries (section 6) give their run as subject.

## 6. The suite's activity page (switchyard-kit 1.6)

The home page keeps its short feed, with a **See all** link to a new page, **Activity**, at
`/switchyard/activity`.

- Live (`sy_live()`), newest first, filtered by product and by "needs attention only" (the warning and bad
  tones), paginated with a "before" cursor.
- **A unit of work is one line**, with what it caused as chips under it: the `CausedFact`s every provider gives
  for the entry's subject, each provider within a time budget like the suite search (left out when late).
- **What a line caused is folded into it.** An entry whose `causedBy` is the subject of another entry of the same
  page is not shown alone: Signalbox's "problem opened" during run 409 becomes a chip of run 409's line.
- **Single calls never appear**: they stay in Signalbox.

Changes to the kit's activity contract, all optional for providers:

- `ActivityEntry` gains `?ObjectReference $subject` (what the line is about) and `?ObjectReference $causedBy`
  (what it belongs to), last in the constructor.
- A new `PagedActivityProviderInterface::page(?\DateTimeImmutable $before, int $limit)`. A provider that only
  implements `recent()` shows on the first page only.

What each product puts in the feed:

| Product | Lines | Subject | Caused by |
| --- | --- | --- | --- |
| Fluxx | a run started, finished, failed, cancelled; a running run is one line updated in place | the run | its cause (job, API call) |
| Headway | an execution started a target, missed, failed | the execution | — |
| Signalbox | a problem opened, resolved | the problem | the unit of work of its first send |
| Flagman | an alert fired, resolved | the alert | — (decision 6) |
| Tollbooth | the calls of one endpoint and client per day, one line updated in place | the endpoint | — |

## 7. Order of delivery

Each step is released before the next one needs it.

1. **switchyard-contracts 1.6**: `CurrentWorkProviderInterface`, `CausedFact`, `Reference\Tone`,
   `CausedFactsProviderInterface`, `ObjectSectionProviderInterface` and its value objects, the optional state of
   `ResolvedReference`.
2. **switchyard-ui 1.7**: `data-refresh-keep` on `details`; the drawing of an `ObjectSection` (cards, series with
   highlighted points, table) as a Twig macro, used by Fluxx and any other page.
3. **Fluxx 2.3**: the unit of work of a step and its cause provider's priority above Tollbooth's (decision 4);
   the run's state in its resolver; the run page tabs from object sections.
4. **Signalbox 1.3**: the `work` column; Sends grouped by cause and by endpoint; the facts and section providers.
5. **switchyard-kit 1.6**: the Activity page, the paged provider, subjects, folding and chips.
6. **Headway, Flagman, Tollbooth**: subjects and causes on their activity entries (minor versions).
7. **Hosts**: `composer update` and `switchyard:setup`; nothing to write.

Steps 3 to 5 can be built in parallel once 1 and 2 are out.

## 8. Open questions

None at the moment: the three of the first draft are decided (section 9, decisions 4 to 6).

## 9. Decisions

1. (2026-12-01) Signalbox's Sends page groups by cause with the calls as subject: variant B of the mockup. The
   run-first variant A is rejected: "on ne sent pas qu'on est sur Signalbox".
2. (2026-12-01) Fluxx's run page shows Signalbox's figures in a **Partner calls** tab: kept as drawn.
3. (2026-12-01) The suite gets an **Activity** page where a unit of work is one line with what it caused as
   chips: kept as drawn.
4. (2026-12-01) **Nested causes: the step wins.** When a workflow runs while Tollbooth serves an API call, both
   products give a cause. Fluxx's cause provider is registered with a higher priority than Tollbooth's, so the
   sends are grouped under the run; the run already links to the API call that started it ("started by").
5. (2026-12-01) **The run's state shows on the Sends row** ("running", "failed"): `ResolvedReference` gains an
   optional state, section 3.4.
6. (2026-12-01) **Flagman's alerts are not folded into a run for now.** An alert stays on its own line of the
   activity page; folding it waits until signals name their object.
