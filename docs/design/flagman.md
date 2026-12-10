# Flagman — design

Status: draft, 2026-11-28. Flagman is the suite's alerting product: it turns what the other products
detect into alerts sent to people. Product id `flagman`, Composer name `sevj/flagman`, namespace
`Flagman\` (section 12).

Read with [suite.md](suite.md) (kit, extension points, conventions) and
[signalbox.md](signalbox.md).

## 1. Why

Every Switchyard product already knows when something goes wrong: Fluxx sees failed and stuck runs,
Tollbooth sees error rates and quotas, Headway sees missed jobs, Signalbox sees refused
credentials and failing partners, and the kit gathers health checks. But the suite only works when
someone **looks**: nobody is told until they open a screen, or until a customer calls.

This product turns what the products detect into **alerts sent to people**, with the rules,
grouping, silences and resolution that keep alerts useful instead of noisy. It gains value with
every product installed next to it.

## 2. Scope

**V1**:

1. Signals from the products through `sevj/switchyard-contracts`: events and states (section 4).
2. Rules: a signal type, filters, a condition, a severity, recipients.
3. Alerts: one open alert per problem, grouped occurrences, acknowledgement, silences, automatic
   resolution.
4. Channels through Symfony Notifier: email, Slack, Microsoft Teams, generic webhook.
5. Screens: alerts, alert detail, rules, silences, channels. Health of the alerting itself.

**Next**: digests, recurring emails that sum up a period across the installed products; they replace
Fluxx's daily recap (section 11).

**Later**: reminders for alerts left open, quiet hours, escalation, on-call rotations, SMS.

**Non-goals**:

- not an incident management tool (no post-mortems, no status page, no paging service);
- not metrics or APM: no time series database, no log-based alerting; it alerts on what the
  products detect;
- **one application at a time**: alerts live in each application. Fluxx Observer stays an aggregator
  of Fluxx instances and is not part of this design.

## 3. Model

- **Signal**: something a product reports. An **event** (a run failed) or a **state** (a partner's
  credentials are refused, a health check is critical).
- **Alert type**: a kind of signal a product can emit, declared in its catalog (`fluxx.run.failed`).
- **Rule**: which signals become alerts, under which condition, with which severity, for whom.
- **Alert**: an open problem produced by a rule, identified by a key (the rule plus the subject:
  "workflow `orders_sync` fails"). It collects occurrences until it is resolved.
- **Notification**: a message sent on a channel because an alert opened, got worse or was resolved.

Alert lifecycle: `open` → (`acknowledged`) → `resolved`. A silence suppresses notifications without
changing the lifecycle.

## 4. Signals (contracts)

The products never depend on this package. They emit signals through interfaces and value objects in
`sevj/switchyard-contracts`. When Flagman is not installed, nothing listens and the cost
is a dispatched event nobody handles.

```php
// An event: something happened.
final readonly class SignalEvent
{
    public function __construct(
        public string $type,                 // 'fluxx.run.failed'
        public ObjectReference $subject,     // fluxx:run:01JD… (suite.md 3.5)
        public string $message,              // one line, already in English
        public array $attributes = [],       // filterable: ['workflow' => 'orders_sync', 'category' => 'business']
        public ?\DateTimeImmutable $occurredAt = null,
    ) {}
}

// A state: something is in a bad condition now; asked again at every evaluation.
interface SignalStateProviderInterface
{
    /** @return iterable<SignalState> the states that are not ok right now */
    public function badStates(): iterable;
}

// The catalog: what a product can emit, for the rule editor.
interface AlertTypeProviderInterface
{
    /** @return list<AlertType> id, label key, kind (event|state), filterable attributes and their choices, default severity */
    public function alertTypes(): array;
}
```

- Events go through the host's PSR-14 event dispatcher. Flagman's listener stores them and hands
  them to Messenger, so a product's request or worker is never slowed by rule evaluation or sending.
- The kit's health checks (suite.md 3.4) are a state source by default: any critical check can
  alert without a product writing anything more.

### 4.1 What each product emits

| Product | Events | States |
|---|---|---|
| Fluxx | run failed, partially failed; check deviations in a run report; loop iteration failed | run stuck or orphaned; workflow not started for longer than expected; no live worker; backlog above threshold |
| Tollbooth | breaking change detected at deploy | 5xx rate or p95 latency above threshold on an endpoint; consumer near its quota or often throttled; API key expiring; back office outside a firewall |
| Headway | job failed; run missed; overlapping run skipped | job running longer than its maximum |
| Signalbox | problem opened (new kind of partner failure) | credentials refused; token renewal failing; static credential expiring; partner failure rate above threshold |
| Kit | — | any critical health check |

Each product adds these in its own release, behind the contracts. Fluxx's existing health checks and
daily recap give it most of its list already.

## 5. Rules

A rule has:

- an **alert type**, and **filters** on its attributes (workflow in `[orders_sync, stock]`,
  partner = `salesforce`, category = `business`);
- a **condition**:
  - event types: at least N events within a window ("3 failures in 1 hour"; N = 1 by default);
  - state types: the state lasts at least a duration ("refused for 5 minutes"; 0 by default);
- a **severity**: `info`, `warning`, `critical`;
- a **grouping**: by subject (one alert per workflow, per partner…), or one alert for the whole rule;
- **recipients**, any mix of:
  - **users** of the kit (suite.md 5.2), reached at their account's email;
  - **email addresses**, for people without a back-office account (a partner's support, a shared
    mailbox);
  - **channels** (section 7): a Teams or Slack channel, a webhook.

**Where rules live** (decided 2026-11-28): **in the database**, created and edited from the screens,
so operators adapt them without a deploy. No rules in configuration.

**Defaults**: each product ships sensible default rules (any critical health check → critical, to the
suite admins). They are inserted as ordinary rules on install (a command, also run by the upgrade
notes), so they can be edited or disabled like the others; a product's later releases add new
defaults without touching the ones already there.

## 6. Alerts and notifications

- **One open alert per key.** New matching signals add occurrences (count, first and last seen,
  last message); they do not send new notifications.
- **Notifications are sent** when an alert opens, when its severity rises, and when it is resolved
  ("back to normal after 42 min").
- **Resolution**:
  - state alerts resolve themselves when the state is ok again;
  - event alerts resolve themselves after a quiet period without new events (default: the rule's
    window), or by hand.
- **Acknowledge**: "I'm on it", with who and when, shown on the alert and in its later notifications.
- **Silences**: by rule, by alert key or for everything, until a date, with a reason (maintenance,
  known incident). Silenced alerts still open and resolve; they only send nothing.
- **Content of a notification**: severity, product, title, subject with an absolute link (router
  `default_uri` required, checked by a health check), first and last seen, count, last message, and
  a link to acknowledge.

## 7. Channels

- Built on **Symfony Notifier**: email (Mailer), chat transports (Slack, Microsoft Teams, Google
  Chat…), plus a generic **webhook** channel (JSON POST). When Signalbox is installed, the webhook
  channel goes through it and gets its retries and call log; there is no dependency.
- **Channels are declared in configuration**, each with a name and a Notifier DSN from the
  environment (`teams_ops: '%env(FLAGMAN_TEAMS_OPS_DSN)%'`): their URLs and tokens are secrets and
  stay out of the database, as in Signalbox. Rules pick channels by name; the screens list them and
  offer **Send a test**. Adding a channel is a configuration change; choosing who gets what is not.
- **Users and email addresses** are chosen in the rule itself, from the screens. Emails go through
  the host's Mailer.
- **Per-user preferences** (decided 2026-11-28), in a "My notifications" page reached from the
  user area of the kit's shell. They apply whenever a rule targets that user:
  - **minimum severity**: everything, warning and above, or critical only. Critical alerts cannot be
    muted, so a user never silences what the rule author considered urgent;
  - **muted products**: skip non-critical alerts from a product (a Tollbooth operator who does not
    want Fluxx warnings);
  - **delivery**: email to their account (default). Later: a direct chat message (a Slack member id
    or a Teams user stored in their preferences), once a direct-message channel exists.
  A rule still sends to its channels and free addresses regardless of user preferences.
- A failed send is retried, then recorded on the alert ("Slack delivery failed") and reported by a
  health check.

## 8. Evaluation

- **On each event**: a Messenger message evaluates the event rules that match its type, opens or
  updates alerts and queues notifications.
- **Every minute**, a tick evaluates state providers and time-based conditions: windows, durations,
  quiet periods, automatic resolution. Triggered by Headway when installed, else by a
  cron or worker running `flagman:evaluate`.
- **Storage**: Doctrine tables `flagman_event` (pruned after the longest window), `flagman_rule`,
  `flagman_alert`, `flagman_occurrence`, `flagman_notification`, `flagman_silence`.

## 9. Who watches the watcher

The alert system can fail too. Its own health checks:

- the tick has not run for 5 minutes (critical);
- a channel failed its last sends (warning);
- `default_uri` is missing, so links in notifications cannot be built (warning).

They show on the suite health page, whose JSON endpoint (HTTP 503 when critical, suite.md 3.4) is
what an external uptime monitor should poll. That external check is the last line of defence, and
the docs say so.

## 10. Screens

Built on the kit. Permissions: `flagman.view`, `flagman.operate` (acknowledge, resolve, silence),
`flagman.admin` (rules, channels).

- **Alerts**: open alerts first, by severity, then recent resolved ones; filters by product,
  severity, state, rule. The kit's side menu shows a counter of open critical alerts.
- **Alert detail**: subject and link, occurrences timeline, notifications sent (channel, recipient,
  status), acknowledge, resolve and silence actions.
- **Rules**: list with their last alert; create and edit with the alert type catalog (filters offer
  real choices: workflows, partners, endpoints).
- **Silences**: active and past, create, end now.
- **Channels**: configured channels, last delivery status, Send a test.
- **Digests**: list with their schedule and last send; create and edit with the sections the
  installed products offer, a preview of the next email, and Send now to oneself.

## 11. Digests

Decided 2026-12-10: the suite's recurring summaries are Flagman's, not the kit's nor each product's.
Flagman already has what a summary needs (recipients, user preferences, Mailer, the delivery log and
its retries, a tick run every minute, screens under `/switchyard/flagman`); the kit sends nothing and
a product never knows the others. Fluxx's daily recap is replaced by them.

### 11.1 Model

A **digest** is a recurring email that sums up a period across the installed products. Like rules,
digests live **in the database** and are created and edited from the screens. A digest has:

- a **name**, used as the email's title ("Morning report");
- a **schedule**: daily at a time, or weekly on a day at a time, in a timezone (the host's by
  default). The period it covers is the one since the previous due time: the last 24 hours, or the
  last 7 days;
- **sections**, chosen and ordered from those the installed products offer (11.2);
- **recipients**: users, roles and email addresses, as in a rule (section 5). Channels come later;
- **send when empty**: off by default. When off, a digest whose sections have nothing to say is not
  sent.

### 11.2 Sections (contracts)

Each product offers its sections through `sevj/switchyard-contracts`, the same way it emits signals:
the product never depends on Flagman, and Flagman picks the providers up by autoconfiguration.

```php
interface DigestSectionProviderInterface
{
    /** @return list<DigestSectionType> id prefixed by the product ("fluxx.runs"), label key, description key */
    public function digestSectionTypes(): array;

    /** What happened during the period, in $locale; null when there is nothing to say. Local queries only. */
    public function digestSection(string $type, DigestPeriod $period, string $locale): ?DigestSection;
}
```

`DigestSection` is drawn from the building blocks the object sections already use (`SectionFact`,
`SectionCard`, `SectionTable`, `Tone`): a title, a tone (the worst of the section), a few figures, an
optional table of what needs a look, and an absolute link to the product's own screen. Flagman draws
every section with the same email components, so they look alike whichever product gives them.

| Product | Sections |
|---|---|
| Flagman | alerts opened, resolved and still open during the period (shipped); later, the health checks that are not ok |
| Fluxx | runs by status, failed runs, runs with warnings, durations (what the daily recap shows today) |
| Tollbooth | traffic, error rate and slowest endpoints, consumers throttled or near their quota, contract changes |
| Signalbox | calls and failures by partner, problems opened, credentials refused or expiring |
| Headway | jobs failed, missed or skipped |

Each product adds its sections in its own release, behind the contracts.

### 11.3 Sending

- The tick (section 8) sends the digests that are due. A digest missed while the tick was down is
  sent once when it runs again, covering its normal period; missed periods are not sent one by one.
- Each recipient gets their own email, in their locale. Sends are recorded in the delivery log,
  retried and reported like alert notifications (section 7).
- User preferences: muted products drop their sections from that user's copy. Minimum severity does
  not apply.
- Storage: a `flagman_digest` table, and a reference to the digest on the deliveries, whose time is the due time:
  a retry rebuilds the same period.
- "Send it to me" sends the latest period to oneself; it is recorded as a test and does not count as the
  digest's send.

### 11.4 Fluxx's daily recap

Once a Flagman release sends digests and a Fluxx release offers its sections, Fluxx's daily recap
(`fluxx:workflow:daily-recap`, the "Daily recap" tab of its configuration screen) is deprecated in a
Fluxx minor release and removed in the next major, following suite.md 4.4. The deprecation notes say
how to create the equivalent digest: daily, with Fluxx's sections, to the same recipients.

### 11.5 Emails look like the suite

Alert notifications and digests use one email layout from `sevj/switchyard-ui`, in the suite's dark
theme with its amber accent. Email clients ignore stylesheets and custom properties, so the layout
writes the token values inline, takes the tones of the screens (ok, warning, bad, info, neutral) and
falls back to the system fonts when Inter and JetBrains Mono are missing. Products give it their
content; they never style an email themselves.

## 12. Name

**Flagman**, chosen on 2026-11-28: the railway worker who waves a flag to warn trains of danger on
the line, before they reach it. It completes the metaphor: Fluxx routes the flows, Tollbooth guards
the gate, Headway keeps the timetable, Signalbox controls the departures, Flagman raises the
alarm.

Constraints it meets: one lower-case word usable as a prefix (suite.md 4.2), no clash with Symfony
vocabulary ("notifier", "semaphore" and "messenger" are Symfony components), no confusion with
Signalbox.

Homonyms checked on 2026-11-28: `sevj/flagman` is free and no PHP package uses the name; on GitHub
only tiny unrelated repositories (a few stars).

Other candidates considered: Wigwag and Linesman (free). Lantern, Whistle and Klaxon were set aside
because of existing tools in our field or very popular homonyms: Laravel observability packages
named Lantern, the avwo/whistle debugging proxy, and the Klaxon alerting tool by The Marshall
Project.

## 13. Open questions

- Decided 2026-11-28: rules in the database (section 5); recipients are users, email addresses and
  channels (sections 5 and 7).
- **Channels from the screens**: is adding a channel through configuration enough, or should
  operators be able to add a Teams or Slack channel from the UI (its secret then stored encrypted)?
- Decided 2026-11-28: users have their own preferences (section 7).
- **Default rules**: which ones per product, and are they on by default?
- **Thresholds in states** (Tollbooth's error rate, Signalbox's failure rate): fixed by the product,
  or set in the rule?
- **Escalation**: is "notify someone else if nobody acknowledged within N minutes" needed in V1?
- Decided 2026-12-10: digests are Flagman's and replace Fluxx's daily recap (section 11).
- **Leaving a digest**: can a user stop receiving a digest from "My notifications", or only its
  author remove them?
- **Digests on channels**: should a digest also go to a chat channel, in a short form?

## 14. First steps

1. Define the contracts (section 4) with the kit's health checks as the first state source.
2. Fluxx emits its events (run failed, partially failed) and states (stuck run, no worker): the
   first real use, on kino.
3. Rules, alerts, email and Slack channels, the alerts screen; then the other products' signals.
