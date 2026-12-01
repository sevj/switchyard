# Tollbooth inbound — design

Status: draft, 2026-11-28; open questions settled with the user on 2026-11-29 (section 13), shared
partner record added (section 15). A **module of Tollbooth**, not a new product: everything that reaches the
application from outside without being a call to one of its APIs. It replaces the "Freight" product
idea (file exchanges), folded into Tollbooth when the suite settled who handles what (suite.md 1.3).

Read with [suite.md](suite.md) for the kit, extension points and conventions, and with
[signalbox.md](signalbox.md) section 11 for the outbound side and the deferred outcomes.

## 1. Why

Tollbooth guards the application's APIs. A lot of what partners send never goes through them:

- **webhooks**: a payment provider, a carrier, an e-signature service or a mail provider pushes
  events to a URL of ours;
- **files**: a partner drops a CSV on its SFTP every morning, an ERP exports to an S3 bucket, a
  supplier writes into a folder we expose;
- **mails**: a supplier sends its price list as an attachment to a shared mailbox (later, section 7).

On our projects these are hand-written each time (a controller, a cron that lists a folder) and
they share the same failures:

- **they break silently**: the file was not dropped this morning, the webhook stopped after the
  partner rotated its secret, and nobody notices until a customer does;
- **duplicates**: a webhook delivered twice, a file read twice, processed twice;
- **the original is lost**: once handled, nobody can look at what was received, or handle it again
  after a fix;
- **no thread**: nothing says which workflow a file started, or which file a broken import came from.

## 2. The split between the products (decided 2026-11-28)

| | Inbound | Outbound |
|---|---|---|
| HTTP | **Tollbooth**: API calls, webhooks | **Signalbox**: calls, and the HTTP APIs of mail/SMS providers |
| Not HTTP | **Tollbooth inbound**: files, mailboxes | **Signalbox**: files dropped at partners, mails through SMTP |

Tollbooth is the gate for everything that comes in, Signalbox for everything that goes out. When a
partner answers a send later (a delivery report, an acknowledgement file), Tollbooth receives the
answer and publishes a **deferred outcome** through the contracts; Signalbox, if installed, attaches
it to its send (section 9).

## 3. Scope

**V1 of the module**, shipped in a Tollbooth 0.x minor, **before Tollbooth 1.0** (decided 2026-11-29:
the module is off by default, so it does not change the API side that 1.0 will freeze):

1. Sources declared in configuration; one **reception** per item received, with its raw content kept.
2. Webhooks: endpoint, signature check, deduplication, quick acknowledgement, asynchronous handling.
3. Files through Flysystem: polling a partner's SFTP server or S3 bucket, watching a drop folder of ours.
4. Mailboxes over IMAP (section 7): each mail is a reception, its attachments its files.
5. Expectations: "at least one event every 6 h", "a file every weekday by 8:00".
6. Handling by a host handler or a Fluxx workflow, replay from the kept original.
7. Deferred outcomes published for Signalbox.
8. Screens, health checks, signals for Flagman.
9. The shared partner record (section 15), with Tollbooth's section on it.

**Later**: content checks before handling (CSV header, JSON schema), PGP decryption of files, push
from the partner into our own SFTP server.

**Non-goals**:

- not a parser or a mapping layer: reading the CSV or the event is the handler's job (or Fluxx's);
- not an SFTP server and not a file transfer tool: the module reads storages the host already has;
- no scheduler: polling runs from Headway, or from a command in a host cron when Headway is absent;
- no dependency on Signalbox, Fluxx, Headway or Flagman: each link goes through the contracts.

## 4. Concepts

- **Source**: a named origin with a channel (`webhook`, `files`, later `mailbox`), a way to check the
  sender, an expectation, and a handler. Its key is the **partner key**: the same key names the same
  partner in Signalbox (`carrier`, `brevo`), so outcomes find their send without a mapping table.
- **Reception**: one received item: a webhook event, a file, later a mail. It records the source,
  the received time, the external id (event id, file name), the fingerprint, the size, the
  verification result, the raw content (in the inbound storage, section 8.3) and what handled it.
- **States** of a reception:

| State | Meaning |
|---|---|
| `received` | stored, waiting for its handler (Messenger) |
| `handled` | the handler succeeded |
| `failed` | the handler threw; can be replayed |
| `quarantined` | the handler declared the content unreadable (`UnreadableReception`); waits for a person |
| `held` | its handling was refused for now (`RetryLaterFailure`: a run already running on the same object); handled again at `held_until`, failed after the source's `max_hold` ([inbound-held.md](inbound-held.md)) |
| `duplicate` | same external id or fingerprint as an earlier reception (the source's `deduplicate` rule, [inbound-held.md](inbound-held.md)); kept for the record, not handled |
| `rejected` | refused at the gate: bad signature, unknown sender, too large; never handled |

## 5. Configuration

```yaml
tollbooth:
  inbound:
    enabled: true                       # off by default: nothing changes for API-only hosts
    storage: tollbooth.inbound.storage  # Flysystem storage holding the raw contents
    retention: { content: 30 days, receptions: 90 days }

    sources:
      stripe:
        channel: webhook
        path: /hooks/stripe             # under Tollbooth's route loader, outside API groups
        verify:
          type: hmac
          header: Stripe-Signature
          secret: '%env(STRIPE_WEBHOOK_SECRET)%'
          scheme: stripe                # built-in schemes: plain, stripe-like timestamped
          tolerance: 300
        event_id: id                    # JSON path used for deduplication
        deduplicate: { by: either, within: ~ }   # either | external_id | content | none (inbound-held.md)
        max_hold: 1 hour                # a held reception fails after this (inbound-held.md)
        expect: { at_least_one_every: 6 hours }
        handler: App\Billing\StripeEventHandler

      brevo:
        channel: webhook
        path: /hooks/brevo
        verify: { type: request_parser, parser: mailer.webhook.request_parser.brevo }
        outcomes: mailer                # delivery reports become deferred outcomes (section 9)

      carrier:
        channel: files
        storage: carrier.sftp           # Flysystem storage declared by the host
        path: /out
        pattern: 'orders_*.csv'
        stable_for: 60 seconds          # skip files still being written
        after: { move_to: /archive }    # move_to | delete | leave (then known by fingerprint)
        expect: { schedule: '0 8 * * 1-5', grace: 30 minutes }
        workflow: carrier_orders_import # or handler:
        outcomes:
          pattern: '*.ack'              # acknowledgement files answer our sends
          reference: '{basename}'       # the name of the file we sent
        credentials_expire_at: '2027-03-31'
```

## 6. Channels

### 6.1 Webhooks

- **Endpoint**: one route per source, registered by Tollbooth's route loader outside the API groups
  (no envelope, no consumer, no OpenAPI document). The request still goes through Tollbooth's call
  collection, so latency and status codes show on the Requests screen under `inbound:<source>`.
- **Verification**, in order: optional IP allow list, then one of
  - `hmac`: header, secret, algorithm, optional timestamp and tolerance (replays refused);
  - `request_parser`: any Symfony Webhook `RequestParserInterface`, which already covers the mail
    and SMS providers Symfony supports (signature and payload decoding come for free);
  - `provider`: a host service implementing `InboundVerifierInterface`.
  A failed check stores a `rejected` reception (headers and size only, not the body) and answers
  401/403.
- **Quick acknowledgement**: the raw body is stored, the reception created, the handling dispatched
  on Messenger, and the partner gets its 2xx right away. A duplicate also gets a 2xx (partners
  retry until they do) but is not handled again.
- Optional per source: a maximum body size, a rate limit reusing Tollbooth's limiters.

### 6.2 Files

- **Storages** come from Flysystem (`league/flysystem-bundle`, a suggested dependency): SFTP, S3,
  local or any adapter. The host declares each storage once; Signalbox can write to the same one
  (signalbox.md 11.2). Credentials stay in the host's configuration.
- **Polling**: `tollbooth:inbound:poll [source]`, also exposed as a recurring task through the
  contracts' `RecurringTaskProviderInterface`, so Headway runs it on the source's own frequency
  (default every 5 minutes) and shows its history. One poll at a time per source (Symfony Lock).
- **A poll**: list files matching the pattern; skip files changed less than `stable_for` ago; skip
  files already known (path, size and modification time, then a SHA-256 of the content); copy the
  file into the inbound storage, streamed, never loaded in memory; apply `after`; create the
  reception and dispatch its handling.
- **Drop folders of ours** are the same thing on a storage the host owns (a bucket, a local folder
  the partner writes to through the host's own SFTP server).
- **Credentials that expire** (SSH keys, SFTP passwords, access keys given by the partner):
  `credentials_expire_at` feeds a health check, as Signalbox does for static credentials.

## 7. Mailboxes (V1 since 2026-11-29)

Each mail in a watched IMAP folder becomes a reception; its attachments are its files. Filters on
the sender and the subject; the sender allow list is the only verification and the docs say how weak
it is. After handling, the mail is moved to a folder or flagged. Polled like file sources (Headway or
`tollbooth:inbound:poll`), deduplicated on the `Message-ID` then on the fingerprint.

```yaml
      supplier_prices:
        channel: mailbox
        mailbox: { dsn: '%env(SUPPLIER_IMAP_DSN)%', folder: INBOX }   # imaps://user:pass@host:993
        from: ['*@supplier.example']
        subject: '/price list/i'
        attachments: '*.csv'            # only those become content; the mail itself is kept too
        after: { move_to: Processed }   # move_to | flag | delete
        handler: App\Purchasing\PriceListHandler
```

**IMAP library** (checked 2026-11-29), behind a `MailboxReaderInterface` so it can change:

- `ext-imap` left PHP's core in 8.4 (PECL only), so nothing that needs it can be the default;
- `ddeboer/imap` 1.24 needs `ext-imap` and PHP 8.5+;
- `webklex/php-imap` 6.2 is pure PHP but pulls `nesbot/carbon` and `illuminate/pagination`, and its last
  release is from April 2025.

To settle in the spike: an adapter on `webklex/php-imap` as a suggested dependency, or a small IMAP
reader of our own limited to what the module needs (LIST, SELECT, SEARCH, FETCH BODYSTRUCTURE/parts,
MOVE/STORE) over a TLS stream.

## 8. Handling

### 8.1 Handlers

Two ways, one per source:

- **A host handler**: a service implementing `InboundHandlerInterface::handle(Reception $reception)`.
  `Reception` gives the metadata and a stream on the raw content. Throwing `UnreadableReception`
  quarantines it; a `RetryLaterFailure` (switchyard-contracts) holds it until the time it gives
  ([inbound-held.md](inbound-held.md)); any other exception marks it `failed` and Messenger's retry applies.
- **A Fluxx workflow**: started with the trigger `tollbooth` and the reception as its cause
  (`tollbooth:reception:<id>`). The workflow reads the content through the reference. Fluxx's run
  links back to the reception, and the reception shows the run.

### 8.2 Replay

Any `failed` or `quarantined` reception, and a `handled` one if the operator insists (strong
confirmation), can be handled again from its kept original. Replay of several receptions at once
from a filtered list, with the kit's confirmations. Each replay is a new attempt on the same
reception, listed in its history.

### 8.3 Storage and retention

Where the raw contents go is chosen per source since Tollbooth 1.5 (decided 2026-12-01, asked by the Sipperec
connector, whose webhooks lost their contents with each rebuilt container): `contents: filesystem` (the default
below) or `contents: database`, a table next to the receptions for small payloads such as webhooks. A content's path
carries a `database:` prefix when it is in the database, so a source can switch without losing what it kept.

Raw contents live in the inbound storage (a Flysystem storage, a local folder by default);
receptions in Doctrine tables `tollbooth_inbound_reception`, `tollbooth_inbound_attempt`,
`tollbooth_inbound_source_state`. Contents are pruned after `retention.content`, metadata after
`retention.receptions`, by a recurring task. Webhook headers are kept without secrets
(`Authorization`, signature headers, configured ones).

## 9. Deferred outcomes

Some receptions answer a send of ours: a mail provider reporting "delivered" or "bounced", a partner
calling back "order processed" after a 202, an acknowledgement file next to the file we dropped.
Tollbooth publishes them; Signalbox attaches them to the send. Neither depends on the other.

### 9.1 The contract

Proposed for `sevj/switchyard-contracts`, namespace `Switchyard\Contracts\Outcome`, `@experimental`
like `Signal` until Signalbox ships on it. Added when the first product needs it, not before.

```php
/** A partner reports, after the fact, what became of something we sent it. */
final readonly class DeferredOutcome
{
    public function __construct(
        public string $partner,            // the partner key, the same in Tollbooth and Signalbox
        public string $reference,          // what the partner calls our send: a message id, a job id, a file name
        public OutcomeStatus $status,
        public ?string $reason = null,     // one line for people: "mailbox does not exist"
        public ?string $code = null,       // the partner's code: "hard_bounce", "INVALID_ADDRESS"
        public ?ObjectReference $evidence = null, // the reception that carried it: tollbooth:reception:01JE…
        public ?\DateTimeImmutable $occurredAt = null,
    ) {}
}

enum OutcomeStatus: string
{
    case Progress = 'progress';   // still on its way: opened, in transit, deferred by the receiving server
    case Succeeded = 'succeeded'; // delivered, processed, accepted by the partner's business rules
    case Failed = 'failed';       // bounced, refused, rejected by the partner
}
```

It is dispatched through the host's event dispatcher, like `SignalEvent`: nobody listens when
Signalbox is not installed.

### 9.2 Who produces it

- `outcomes: mailer` on a webhook source: Symfony's `MailerDeliveryEvent` and `SmsEvent` remote
  events are mapped to outcomes (delivered → succeeded, bounce → failed with the reason…), the
  reference being the provider's message id.
- `outcomes: { pattern, reference }` on a file source: matching files are receptions answering a
  file we sent; an optional handler decides succeeded or failed from their content.
- `outcomes: { status: …, reference: … }` with JSON paths on a generic webhook source.
- The host itself, from its own handler, when the mapping needs code.

## 10. Correlation and signals

- Cause reference `tollbooth:reception:<id>` for what a reception starts (Fluxx runs, outcomes); the
  reference resolver links it to the reception page.
- Signals for Flagman, declared through `AlertTypeProviderInterface`:
  `tollbooth.inbound.missing` (expectation missed), `tollbooth.inbound.rejected` (verification
  failures over a threshold), `tollbooth.inbound.failed` (handler failures),
  `tollbooth.inbound.quarantined`.

## 11. Screens

An **Inbound** section in Tollbooth's menu, only when the module is enabled. Permissions:
`tollbooth.inbound.view`, `tollbooth.inbound.operate` (replay, release from quarantine, poll now).

- **Sources**: one row per source: channel, last reception, next expected one, state (on time, late,
  missing), receptions and failures over 24 h, credentials expiry. Worst first.
- **Source detail**: configuration summary without secrets, expectation timeline (expected vs
  received, a missed day stands out), recent receptions, poll history. Action: **Poll now**.
- **Receptions**: the log, filtered by source, state, period and cause; bulk replay.
- **Reception detail**: metadata, verification result, raw content viewer (JSON pretty-printed, CSV
  as a table preview, download), attempts, what it started (Fluxx runs, outcomes and their sends in
  Signalbox), **Replay**, **Release from quarantine**.

## 12. Health checks

- expectation missed: warning when late, critical after the grace;
- verification failures over the last hour above a threshold (a rotated secret, critical);
- handler failures, quarantine not empty (warning);
- poll not run for three periods, storage unreachable (critical);
- credentials expiring within 30 days (warning), 7 days or expired (critical);
- content pruning late (warning).

## 13. Decisions (2026-11-29, with the user)

- **Channels**: webhooks, SFTP, S3 and mailboxes, all in the V1. No real partner case to start from:
  the demo gets its own fake partners (an SFTP server, a MinIO bucket, an IMAP mailbox, a webhook
  sender).
- **Handlers**: both. A source names a host `handler:` or a Fluxx `workflow:`; Fluxx is never required.
- **Retention**: configurable globally and per source (`retention: { content, receptions }` on the
  source overrides the module's). Defaults stay 30 days of content, 90 days of receptions; the docs tell
  hosts receiving personal data to shorten the content one.
- **Shared partner record**: built in the V1, see section 15.
- **Timing**: before Tollbooth 1.0, in a 0.x minor.

## 14. First steps

1. Spike in the demo: one webhook source with HMAC, one SFTP source, one S3 source and one mailbox,
   end to end with a host handler and a Fluxx workflow, duplicates and a missed expectation. It also
   settles the IMAP library (section 7).
2. The partner record interfaces (section 15), reviewed with Signalbox before contracts and kit change.
3. The V1 in the order of section 3.

## 15. Shared partner record (decided 2026-11-29, interfaces to review)

The same partner exists in several products: API consumers and inbound sources in Tollbooth, partner
clients in Signalbox. Today each product shows its own technical view and nobody knows who to call.
The suite gets **one page per partner**, keyed by the **partner key** (the same key in every product,
already required for deferred outcomes).

**Identity**, in the kit: a name, an owner on our side (a suite user), contacts (name, email, phone,
role such as technical, business, on-call), notes and links (status page, docs, ticket queue).
Decided: declared in configuration **and** editable from the screens.

```yaml
switchyard:
  partners:
    carrier:
      name: Carrier Express
      owner: ops@ourcompany.test
      contacts:
        - { name: Jane Roe, email: it@carrier.example, role: technical }
      links: { status: 'https://status.carrier.example' }
```

- Configuration gives the initial values; an edit from the screens is stored in the kit's
  `switchyard_partner` table and wins field by field. The page marks fields that differ from the
  configuration and offers "back to the configuration value".
- A partner can be created from the screens only, too; a partner that appears in a product's
  configuration (a Tollbooth source, a Signalbox partner) gets a page even with no identity yet,
  named after its key.
- Editing needs `ROLE_SWITCHYARD_ADMIN` or the operator level on at least one product that knows the
  partner; viewing needs viewer access to one of them. Edits record who and when.

**Sections**, through switchyard-contracts (`Switchyard\Contracts\Partner`, `@experimental` like
`Signal`), so products add to the page without depending on the kit:

```php
interface PartnerSectionProviderInterface
{
    /** The product this section belongs to: "tollbooth", "signalbox". */
    public function product(): string;

    /** @return iterable<string> the partner keys this product knows, from its configuration or data */
    public function partnerKeys(): iterable;

    /** What this product knows about the partner, or null when it does not know it. */
    public function section(string $partnerKey): ?PartnerSection;
}

final readonly class PartnerSection
{
    /**
     * @param list<PartnerFact> $facts   label/value lines, already translated, at most about 6
     * @param list<PartnerIssue> $issues what needs attention: expiring credentials, a missed file…
     * @param list<int>|null $trend      optional small series (calls per 5 min over an hour), drawn as a sparkline
     */
    public function __construct(
        public string $title,           // "Inbound", "API consumers", "Outbound calls"
        public PartnerTone $tone,       // ok | warning | critical | neutral: worst of the section
        public array $facts = [],
        public array $issues = [],
        public ?string $url = null,     // the product's own page for this partner
        public ?array $trend = null,
    ) {}
}

final readonly class PartnerIssue
{
    public function __construct(
        public string $message,         // "crm rejects contacts, 23 times"
        public PartnerTone $tone,
        public ?string $url = null,
        public ?\DateTimeImmutable $since = null, // shown as "since 21:40" or "3 h"
    ) {}
}
```

Rules written in the contract (reviewed with Signalbox, 2026-11-29):

- **Partner keys** are lower-case slugs `[a-z][a-z0-9_-]*`, so they work in URLs and `ObjectReference`
  ids. A product's own name for the partner can differ: Signalbox adds an optional
  `signalbox.partners.<name>.partner_key` (default: the name), Tollbooth the same on consumers and
  sources.
- `partnerKeys()` lists only the keys the product knows (its configuration, a `DISTINCT` query at
  most); the kit never asks a product about a foreign key.
- `section()` must be fast: no remote call, a few queries, about 6 facts, so the page stays quick with
  five products.

- Tollbooth contributes "API consumers" (keys, plan, last call, error rate, expiring keys) and
  "Inbound" (sources, last reception, expectation state, credentials expiry); a consumer gets an
  optional `partner` key, a source's key is its partner key.
- Signalbox contributes "Outbound calls" (credentials state, failure rate, open problems, link to its
  partner page).
- The kit's pages: `/switchyard/partners` (name, products that know it, worst tone, owner) and
  `/switchyard/partners/{key}`; partners in the Ctrl K search. Deprecations and Sunset in Tollbooth can
  later notify the technical contacts.
