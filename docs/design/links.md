# Links — every exchange between the products and the partners is declared

Status: draft, the user's decisions of 2026-11-30 in section 9. Read with [suite.md](suite.md), [tollbooth-inbound.md](tollbooth-inbound.md)
and [inbound-pull.md](inbound-pull.md).

## 1. Why

Switchyard watches the exchanges of an application: what comes in, what is processed, what goes out, on
what schedule, and who is told when it breaks. Today each product knows its own half of an exchange.
Nobody can answer: *what feeds what, and is it flowing?*

- A Tollbooth source knows the workflow it starts. The workflow doesn't know where its data comes from.
- A Signalbox client knows its partner. It doesn't know which workflow calls it, until a call is recorded.
- A Headway job knows its target. Fluxx doesn't know who starts its workflows.

The suite's overview should be the map of these exchanges: the **yard plan**. Its tracks are the links the
application really has, not a drawing.

**Principle (the user, 2026-11-30): the code declares its links.** It is the purpose of the suite: an
exchange that isn't declared can't be watched. So:

- Declaring is the rule, not an escape hatch.
- The suite's building blocks declare for the developer. A developer who uses them writes nothing more.
- When code makes an exchange itself, it declares it with an attribute.
- Traffic seen but not declared is an anomaly. It is signalled, drawn, and reported by a check.

## 2. The model

```php
namespace Switchyard\Contracts\Link;

/** One end of a link: an object of a product, a partner, or a system of the host. */
final readonly class LinkEnd
{
    public static function object(ObjectReference $reference): self; // tollbooth:source:warehouse_stock
    public static function partner(string $partnerKey): self;        // PartnerKey rules: parcelway
    public static function system(string $systemKey): self;          // a host system: roastery_erp
}

enum LinkKind: string
{
    case Delivers  = 'delivers';  // a partner sends to a source (webhook, file, mail) or calls an API
    case Starts    = 'starts';    // a source starts a workflow per reception (push)
    case Reads     = 'reads';     // a workflow takes a source's receptions in batches (pull)
    case Schedules = 'schedules'; // a Headway job launches a target
    case Calls     = 'calls';     // code calls a client (Signalbox) or an API
    case Sends     = 'sends';     // a client or a file channel sends to a partner
    case Answers   = 'answers';   // a source hands outcomes back to the drops they answer (Signalbox)
    case Watches   = 'watches';   // a Flagman rule watches a product's signal
}

final readonly class Link
{
    public function __construct(
        public LinkEnd $from,
        public LinkEnd $to,
        public LinkKind $kind,
        public string $declaredBy, // the product, or "host" for an attribute in the host's code
        public ?string $label = null,
    ) {}

    public function key(): string; // from|kind|to: the same link declared twice counts once
}

/** Each product: the links it knows from its configuration and from its building blocks. */
interface LinkProviderInterface
{
    /** @return iterable<Link> */
    public function links(): iterable;
}
```

Every `LinkEnd::object()` resolves to a page through the existing `ObjectReferenceResolverInterface`. A click
on a link always lands on the real object.

### The state of a link

The map must show whether a link flows, not only that it exists. A second interface, implemented by the
products that see traffic:

```php
/** What a product saw going through its links. */
interface LinkActivityProviderInterface
{
    /** @return iterable<LinkActivity> keyed by Link::key() */
    public function activity(\DateTimeImmutable $since): iterable;
}

final readonly class LinkActivity
{
    public function __construct(
        public Link $link,             // as seen: from the recorded cause, to the called object
        public int $count,
        public int $failed,
        public ?\DateTimeImmutable $lastAt,
        public ?\DateTimeImmutable $lastFailedAt,
    ) {}
}
```

The kit puts both together, with the overall state taking the worst of the per-link states:

| Declared | Seen | State on the map |
|---|---|---|
| yes | yes, last one fine | flowing |
| yes | yes, last one failed | blocked (red) |
| yes | not since the window | quiet (dimmed), with "last seen …" |
| no | yes | **undeclared** (red dashed): an anomaly |

## 3. Who declares what

### From the configuration (nothing to write)

| Product | Configuration | Link |
|---|---|---|
| Tollbooth | a source with `partner:` | partner → source, `delivers` |
| Tollbooth | a source with `workflow:` | source → `fluxx:workflow:…`, `starts` |
| Tollbooth | a source with `outcomes:` | source → `signalbox`, `answers` |
| Tollbooth | an API consumer with `partner:` (key to add, see section 7) | partner → `tollbooth:api:…`, `delivers` |
| Signalbox | a client `partners.<key>` | `signalbox:client:<key>` → partner, `sends` |
| Signalbox | a file channel `files.<key>` | `signalbox:channel:<key>` → partner, `sends` |
| Headway | a job and its target | `headway:job:…` → target, `schedules` |
| Flagman | a rule on a signal | `flagman:rule:…` → the signal's product, `watches` |

### From the building blocks (nothing to write either)

| Block | Declares |
|---|---|
| Fluxx step "read a Tollbooth source" (pull) | `fluxx:workflow:…` → `tollbooth:source:…`, `reads` |
| Fluxx step "call a partner" (new, section 5) | `fluxx:workflow:…` → `signalbox:client:…`, `calls` |
| Fluxx step "drop a file" (new, section 5) | `fluxx:workflow:…` → `signalbox:channel:…`, `calls` |

Fluxx reads the step definitions of each workflow when the container is built. A workflow's links are
known without running it.

### From the code (one attribute)

When a step, a handler or a command makes an exchange itself (injects a Signalbox client, an HTTP client,
a storage), it says so:

```php
#[Link(to: 'signalbox:client:loopline', kind: LinkKind::Calls)]
final class PushContactsStep implements StepInterface { … }
```

- On a Fluxx step class, the link starts from every workflow that uses the step.
- On a Tollbooth handler, it starts from the source the handler serves.
- On a command run by Headway, it starts from the job.

A compiler pass in the kit collects the attributes. Nothing is read at run time.

### The host's own systems (decided 2026-11-30)

The code also talks to things the suite does not know: the ERP's database, a shared folder, the
accounting tool. The host names them as **systems**, so the map draws each one as its own station instead
of one "application" block:

```yaml
switchyard:
    systems:
        roastery_erp: { name: 'Roastery ERP', kind: database }
        accounting:   { name: 'Accounting', kind: service }
```

An attribute then points at it: `#[Link(to: 'system:roastery_erp', kind: LinkKind::Calls)]` on the step
that writes there. An end `system:x` that is not declared fails `switchyard:links:check`. A system
is drawn on the side its links come from: a system that only receives is drawn with the outbound
partners.

## 4. Undeclared traffic

Signalbox already records every call with its cause, through `CurrentCauseProviderInterface`: the Fluxx
run and step that made it. Tollbooth records the consumer of every API call and the source of every
reception. With the declarations, the kit compares:

- **Seen, not declared**:
  - the kit raises the signal `switchyard.link.undeclared` (Flagman can alert on it);
  - the map draws a red dashed track;
  - the health page lists it with the object that made the call.
- **Declared, never seen**: nothing is raised by default; the map dims the track, and a quiet link is not an
  error (a monthly export).

Before production, `bin/console switchyard:links:check` lists the links and fails when:

- a Signalbox client, a file channel or a source is linked to nothing (a dead end);
- a declared end does not resolve (a workflow or source renamed without its declaration);
- with `--strict`, traffic in the window was undeclared.

The kit also ships a PHPUnit trait for hosts, `AssertsLinks`, so the same checks run in CI.

## 5. Helpers to add, so declaring is free

- **Fluxx, step "call a partner"**: a step type that takes a Signalbox client key and an operation. The
  step's code gets the client, already authenticated and recorded. This is what `wholesale_stock_sync` and
  the CRM sync do by hand today.
- **Fluxx, step "drop a file"**: the same, for a Signalbox file channel.
- **Tollbooth**: `partner:` on API consumers. Today a consumer is not tied to a partner, so a call can't be
  drawn from its partner.
- **Kit**: the `#[Link]` attribute, its compiler pass, `switchyard:links:check`, `AssertsLinks`.

## 6. The yard plan (kit, `/switchyard`)

- **Stations**: the products installed, at fixed places that follow the flow:
  - inbound partners on the left, then Tollbooth, Fluxx and Signalbox;
  - outbound partners on the right;
  - Headway above Fluxx, Flagman below.
  A product that is not installed is not drawn.
- **Tracks**: one per pair of ends at the station level (partner ↔ product, product ↔ product), with:
  - the number of links it carries;
  - its worst state;
  - moving trains when traffic was seen in the last minutes.
- **A click on a track** opens the list of its real links ("warehouse_stock → warehouse_stock_import ·
  starts · last 14:31"), each with a link to its object.
- **Level of detail (decided 2026-11-30)**:
  - **Products by default**: one station per product, one track per pair. It stays readable with any
    number of links.
  - **A click on a station unfolds it in place**: Tollbooth opens into its sources and APIs, each with
    its own tracks, while the rest stays folded. The detail is where one looks.
  - **Small suites open unfolded**: with 15 links or fewer, every station starts open.
  - **On a partner's page**, the map is always at the object level: it only holds that partner's links.
- **The sentence** above the map follows the home pages:
  - "Everything flows." when all is well;
  - "One track blocked." when a link failed, naming the link, with one button to its object;
  - an undeclared link counts as a problem.
- **Partners**: more than 6 on one side fold into "+ 9 partners". The partner's page shows its own map: the
  same tracks, filtered on that partner.

## 7. The demo after the Ember Roastery data (agent D, feature/links)

The links the demo has, all declared (`switchyard:links:check --strict` passes; the anomaly shows in the kit's
tests and with `--strict`, not in the demo, which shows the good practice):

| From | Kind | To | Declared by |
|---|---|---|---|
| partner:paynest | delivers | tollbooth:source:payments | Tollbooth (source `partner`) |
| partner:parcelway | delivers | tollbooth:source:carrier_acks | Tollbooth |
| partner:northdock | delivers | tollbooth:source:warehouse_stock | Tollbooth |
| partner:verdant | delivers | tollbooth:source:green_offers | Tollbooth |
| tollbooth:source:warehouse_stock | starts | fluxx:workflow:warehouse_stock_import | Tollbooth (`workflow`) |
| fluxx:workflow:green_offers_import | reads | tollbooth:source:green_offers | Fluxx (pull step) |
| tollbooth:source:carrier_acks | answers | signalbox:channel:parcelway | Tollbooth (`outcomes`) |
| signalbox:channel:parcelway | sends | partner:parcelway | Signalbox |
| signalbox:client:loopline | sends | partner:loopline | Signalbox |
| signalbox:client:wholesale_portal | sends | tollbooth:api:wholesale | Signalbox (client `target`: the demo calls its own API) |
| fluxx:workflow:wholesale_stock_sync | calls | signalbox:client:wholesale_portal | Fluxx (`PartnerCallStep`) |
| fluxx:workflow:newsletter_export | calls | signalbox:client:mailcrest | Fluxx (`PartnerCallStep`) |
| signalbox:client:mailcrest | sends | partner:mailcrest | Signalbox |
| headway:job:config:crm_sync | calls | signalbox:client:loopline | host (`#[Link]` on `CrmSyncCommand`, from the job that runs it) |
| headway:job:config:shipments | calls | signalbox:channel:parcelway | host (`#[Link]` on `ShipmentsCommand`) |
| tollbooth:api:wholesale | starts | fluxx:workflow:wholesale_stock_sync | host (`#[Link]` with `from` on the endpoint `RequestStockSync`) |
| headway:job:config:* | schedules | fluxx:workflow:* | Headway (`headway.schedule`) |
| headway:job:task:<product>.* | schedules | product:<product> | Headway (the products' maintenance) |
| flagman:rule:* | watches | product:switchyard, product:fluxx, tollbooth:source:payments | Flagman (a filter on one source gives the object) |
| system:web_shop, system:mobile_app, system:roastery_erp | delivers | tollbooth:api:shop (and wholesale for the ERP) | Tollbooth (consumer `system`) |
| partner:cafes | delivers | tollbooth:api:shop, tollbooth:api:wholesale | Tollbooth (consumer `partner`) |

The newsletter goes to Mailcrest, the mailing platform, not to the CRM: the CRM is fed by the `demo:crm-sync`
command that Headway runs. Like every outbound call of the demo, it goes through Signalbox (client `mailcrest`): a
refusal from Mailcrest shows in Signalbox, not only as a failed run in Fluxx. The shop, the app and the ERP are the roastery's own systems (`switchyard.systems`),
the cafés a partner.

### What the implementation added to this note

- **`LinkEndType::Product`** (`product:fluxx`): an end that is a whole product, for a rule that watches a
  product's signals or a source whose outcomes answer Signalbox mails. When a precise object is known, the object
  is used. `product:switchyard` is the suite itself (the health rule).
- **`Attribute\Link`** lives in its own namespace (the value object is also `Link`); `kind` defaults to `calls`,
  and an optional `from` starts the link from a given end (a controller, an endpoint).
- **System keys** follow the partner key rules.
- **Convention**: a Signalbox file channel carries the key of its partner, so a Tollbooth source with file
  outcomes answers `signalbox:channel:<partner>`.
- **Tollbooth consumers**: `partner` or `system`, and `apis` (the groups it calls, all by default).
- **Signalbox clients**: `target`, an end the calls go to when it is not a partner (`tollbooth:api:wholesale`).
- **Kit**: `LinkOriginProviderInterface` (the product that runs a class gives the start of its `#[Link]`: Fluxx
  the workflows using a step, Tollbooth the sources a handler serves, Headway the jobs running a command) and
  `LinkCauseResolverInterface` (traffic recorded with a run as its cause counts for its workflow or job).
- **Resolving ends** (`tollbooth:source`, `signalbox:client`…) does not check who is looking, so
  `switchyard:links:check` works from the console; the page the link leads to still checks access.
- Fluxx reads the step definitions when the links are asked for, not when the container is built: a workflow's
  definition needs its services. Nothing is run.

## 8. Order of work

1. **switchyard-contracts**: the `Link` namespace (`@experimental`, like Partner).
2. **Kit**:
   - the registry that collects providers and attributes;
   - `switchyard:links:check` and `AssertsLinks`;
   - the undeclared signal;
   - the yard plan on `/switchyard`.
3. **Products**, each one a `LinkProviderInterface`:
   - Tollbooth, which also gets `partner:` on consumers and a `LinkActivityProviderInterface`;
   - Signalbox, with activity;
   - Headway and Flagman;
   - Fluxx, with its steps and the two new step types.
4. **Demo**: on top of agent D's data, the two missing declarations, and check-pages on the map.

Nothing is merged or released without the user's go.

## 9. Decisions (the user, 2026-11-30)

1. An undeclared link is drawn and signalled; the build fails on it only with `--strict`, never by default.
2. The host declares its own systems (section 3): cleaner than one "application" block.
3. Products by default, a station unfolds to its objects on a click, small suites open unfolded, the
   partner's page at the object level (section 6).
