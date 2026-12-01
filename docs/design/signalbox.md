# Signalbox — design

Status: draft, 2026-11-28. Signalbox is the suite's product for **everything that goes out** of the
application: first the calls it makes to partner systems, then (V2) the messages it sends and the
files it drops at partners (section 11). Product id `signalbox`, Composer name `sevj/signalbox`,
namespace `Signalbox\` (section 12).

Decided 2026-11-28: Tollbooth handles everything that comes in (APIs, webhooks, files, mailboxes,
[tollbooth-inbound.md](tollbooth-inbound.md)), Signalbox everything that goes out. When a partner
answers a send later, Tollbooth receives the answer and Signalbox attaches it to the send, through
the contracts (section 11.3).

Read with [suite.md](suite.md): this product follows the suite's kit, extension points and
conventions (sections 2 to 5 there) and only describes what is its own.

## 1. Why

Tollbooth guards what comes **into** the application. Nothing covers what goes **out**: the calls the
application makes to partner systems (CRMs, ERPs, carriers, payment, public APIs).

Today, on our projects, each partner gets a hand-written HTTP client or a vendor SDK. Every client
re-implements the same transport concerns, differently and partly:

- **expiring tokens**: tokens requested on every call, or expiring in the middle of a batch; workers
  renewing at the same time and invalidating each other's token; an API key that expires on a date
  someone knew about once;
- **badly surfaced errors**: "HTTP/1.1 400 Bad Request returned for https://…" with the partner's
  explanation lost in the response body; errors swallowed by an SDK; no way to see after the fact
  what failed, how often, and for which run.

The product puts one layer **under** those clients, at the HTTP transport, so every partner gets the
same authentication handling, error reporting, call log and screens, without rewriting the clients.

## 2. Scope

**V1**, driven by the two pains above:

1. Partners declared in configuration; one decorated HTTP client per partner.
2. Authentication: static credentials, OAuth2 client credentials, custom token providers; cached,
   renewed before expiry, renewed once on a 401, one renewal at a time across workers.
3. Errors: the partner's message and code extracted from the response, one exception type,
   classification (network, auth, quota, partner failure, rejected, unexpected response).
4. Call log with secrets redacted, bodies off by default; correlation with Fluxx runs.
5. Screens: partners, partner detail, problems (grouped errors), calls. Health checks.

**V2**, beyond HTTP calls (section 11): messages (mails through Mailer, SMS and chat through
Notifier), files dropped at partners (Flysystem), and deferred outcomes reported by Tollbooth.

**Later**: refresh tokens with human consent (authorization code, "reconnect" flow), outgoing rate
limits matching the partner's quotas, circuit breaker, Guzzle middleware, manual replay of safe
calls, private-key JWT client authentication, mTLS certificate expiry.

**Non-goals**:

- not an SDK generator and not a mapping layer: request building and response mapping stay in the
  host's clients;
- not a network proxy or an egress gateway: everything runs in the application process;
- not a secret vault: secrets come from environment variables or Symfony secrets, as today;
- no dependency on Tollbooth (shared needs go to the kit or the contracts, suite.md 2.3 and 3).

## 3. How it plugs in

A **partner** is a named external system with a base URI, an authentication, timeouts and an error
format. For each partner the product registers a service implementing Symfony's
`HttpClientInterface`, built as a chain of decorators around the host's `http_client`:

```
host client code / SDK
  → correlation   (adds the cause reference and a request id header)
  → error mapping (turns failures into PartnerCallFailed, extracts the partner's message)
  → call log      (records every attempt, whatever the caller does with the response)
  → auth          (adds credentials, renews the token, replays once on 401)
  → http_client   (the host's, with its own options)
```

Three ways in, from the host's side:

| Host code today | Change |
|---|---|
| Own client on Symfony HttpClient | inject the partner client: `#[Target('signalbox.partner.salesforce')] HttpClientInterface $http` (or an autowiring alias per partner) |
| SDK accepting a PSR-18 client | pass `new Psr18Client($partnerClient)` (the product also registers one PSR-18 service per partner) |
| SDK bound to Guzzle | later: a Guzzle middleware doing the same work |

SDKs that open their own connections (raw curl, sockets) stay out of reach. The docs say so.

Symfony's HttpClient responses are lazy: an error surfaces only when the caller reads the status or
the content, and a response never read throws in its destructor. The call log and the error mapping
therefore hook on the response's completion, not on the caller's reads, so a failure is recorded even
if the client code ignores it.

## 4. Configuration

```yaml
signalbox:
  partners:
    salesforce:
      base_uri: '%env(SALESFORCE_URL)%'
      timeout: 10                        # seconds, also max_duration if set
      auth:
        type: client_credentials
        token_url: '%env(SALESFORCE_TOKEN_URL)%'
        client_id: '%env(SALESFORCE_CLIENT_ID)%'
        client_secret: '%env(SALESFORCE_CLIENT_SECRET)%'
        scopes: [api]
        client_auth: body                # body | basic
        extra: { audience: 'https://…' } # resource, audience…
        default_ttl: 3600                # when the server sends no expires_in
        token_path: access_token         # for servers that use another field
        renew_before: 60                 # seconds before expiry
        failure_ttl: 10                  # after a failed token request, calls fail at once this long
      errors:
        message: [error_description, errors.0.message, message]  # first path found wins
        code: [error, errors.0.errorCode]
      log:
        bodies: false                    # default; true | failures; truncated, redacted
        redact: [password, client_secret, '*token*']

    carrier:
      base_uri: '%env(CARRIER_URL)%'
      auth:
        type: api_key
        in: header                       # header | query
        name: X-Api-Key
        value: '%env(CARRIER_API_KEY)%'
        expires_at: '2027-03-31'         # optional: health warnings before that date

    legacy_erp:
      base_uri: '%env(ERP_URL)%'
      auth:
        type: provider
        service: App\Erp\ErpTokenProvider  # implements TokenProviderInterface
```

Static types in V1: `api_key`, `bearer`, `basic`. Each partner may also set default headers and any
HttpClient option (proxy, verify_peer…), passed through to the scoped client.

## 5. Authentication

### 5.1 Token lifecycle (client credentials and providers)

- **Cache**: tokens live in a cache pool (`signalbox.token_cache`, default `cache.app`). Several
  workers or servers need a **shared** pool (Redis, database); the docs say so, and a health check
  warns when the configured pool is local to the machine (filesystem, APCu, array).
- **Renewal before expiry**: a token is renewed when it is within `renew_before` seconds of its
  expiry, never after it failed.
- **One renewal at a time**: renewal takes a Symfony Lock per partner; other processes wait for the
  new token instead of requesting their own. This matters for partners that revoke the previous
  token when they issue a new one.
- **401 replay**: on a 401 from the partner (not from the token endpoint), the token is dropped,
  renewed, and the request replayed **once**. Only when the body can be sent again (string, array,
  JSON); streamed bodies are not replayed and fail as `auth`. A second 401 means the credentials are
  refused: the partner's auth state becomes "refused" and a health check turns critical.
- **Token endpoint failures** are classified like any call (section 6) and logged as calls of the
  partner, with the secrets redacted.

### 5.2 Custom providers

```php
interface TokenProviderInterface
{
    /** Fetches a new token from the partner. Called under the partner's lock. */
    public function fetch(HttpClientInterface $http): AccessToken;
}

final readonly class AccessToken
{
    public function __construct(
        public string $value,
        public ?\DateTimeImmutable $expiresAt = null,
        public string $header = 'Authorization',
        public string $format = 'Bearer %s',
    ) {}
}
```

The provider only says how to obtain a token (a login endpoint, a signed request…). Cache, renewal,
lock, 401 replay, logging and the auth state on screen come from the product. `$http` is the
partner's client without the auth decorator, so the login call is logged too.

### 5.3 Auth state

Per partner: `ok`, `renewal_failed` (last renewal attempt failed, the current token still works),
`refused` (credentials rejected), `expiring` (static credential within 30 days of `expires_at`),
`expired`, `unknown` (no call yet). Shown on the partners screen and fed to the health checks.

## 6. Errors

### 6.1 Classification

| Category | When | Fluxx category |
|---|---|---|
| `network` | DNS, connection refused, TLS, timeout | technical |
| `auth` | 401 after replay, 403, token endpoint refused | technical |
| `quota` | 429 | technical |
| `partner_failure` | 5xx | technical |
| `rejected` | other 4xx: the partner refused the content | business |
| `unexpected_response` | 2xx the caller could not decode (invalid JSON, missing field), reported by the caller through `PartnerCallFailed::unexpected()` | technical |

### 6.2 The exception

`PartnerCallFailed` (public API) carries the partner, the category, the method, the URL (query
secrets redacted), the status, the partner's message and code (extracted with the `errors` paths, or
a custom `ErrorExtractorInterface` per partner), an excerpt of the body (truncated, redacted), the
duration, the number of attempts and the call id in the log. Its message reads, for example:
`salesforce rejected POST /services/data/v61.0/sobjects/Contact (400 INVALID_EMAIL_ADDRESS): Email: invalid email address`.

When the caller uses the response the usual way (`toArray()`, `getContent()`), Symfony's
`HttpExceptionInterface` is still what it catches: `PartnerCallFailed` implements those interfaces
(client, server, transport), so existing `catch` blocks keep working.

### 6.3 Link with Fluxx's categories

Fluxx already splits errors into technical and business (`business_exception_classes`). To avoid a
dependency between the two products, `sevj/switchyard-contracts` gets a small interface:

```php
interface CategorizedFailure
{
    public function isBusinessFailure(): bool;
}
```

`PartnerCallFailed` implements it; Fluxx reads it when it classifies a step error. A `rejected`
partner call then stops retries in Fluxx without any configuration, and a timeout is retried.

### 6.4 Problems

Calls that fail the same way are grouped into a **problem**: same partner, category, status, partner
error code and endpoint template (`/contacts/{id}`, ids replaced by placeholders). A problem shows
its count, first and last occurrence, the last message, the affected Fluxx runs, and its state (open,
resolved when no failure was seen for a configurable time). This is what the operator reads instead
of hundreds of log lines.

## 7. Call log

- **What is stored for every attempt**: partner, method, endpoint template and full path (query
  secrets redacted), status, category, partner error code and message, duration, attempt number,
  request and response sizes, request id, cause reference (section 8), timestamps.
- **Bodies**: not stored by default; `log.bodies: failures` stores them for failed calls only,
  truncated (default 16 KB) and redacted. Headers are stored without `Authorization`, cookies and
  any configured secret header.
- **Volume**: a busy partner makes many calls. Failed calls are always kept one by one; successful
  calls are kept one by one for a short retention (default 24 h) and also counted per partner,
  endpoint and minute, so charts and rates survive the pruning. `signalbox:calls:prune` runs from the
  Headway or a cron. Retentions are configurable.
- **Storage**: Doctrine tables `signalbox_call`, `signalbox_call_minute`, `signalbox_problem`,
  `signalbox_partner_state` (PostgreSQL first, MySQL and SQLite through Doctrine, suite.md 4.4).
  Writes are buffered and flushed at the end of the request or message, never in the caller's
  transaction.

## 8. Correlation

- The product reads the current **cause** from the contracts' correlation service (suite.md 3.5).
  When a Fluxx step runs, Fluxx sets the cause to its step run (`fluxx:step_run:…`); every call made
  during the step is recorded with it. This needs a small change in Fluxx (set and clear the cause
  around step execution).
- The step run page in Fluxx then lists its outbound calls and open problems; the call and problem
  pages link back to the run.
- Sends are also grouped by their **unit of work** (the run a step belongs to): [caused-work.md](caused-work.md).
- Each request carries a request id header (`X-Request-Id` by default, configurable or off), so a
  call can be found in the partner's own logs.

## 9. Screens

Built on the kit (shell, panels, tables, status badges, live refresh). Permissions follow suite.md
5.4: `signalbox.partner.view`, `signalbox.partner.operate`.

Mockup (2026-11-29): https://claude.ai/artifact/Pez3GXFYL85Bk4jJsKGwxY (partners, partner, problems,
problem, calls, call). On the live screens, every product named (a call's cause, "what called", the
filters, the affected runs) shows its mark with `sy_product()`, as everywhere in the suite; the
mockup leaves them out. Confirmations use the suite's `sy-dialog`, never the browser's.

- **Partners**: one row per partner: auth state, calls and error rate over the last hour (sparkline),
  p95 latency, open problems, last failure. Sorted worst first.
- **Partner detail**: configuration summary (base URI, auth type, timeouts, body logging; never the
  secrets), token state (last renewal, expiry, last renewal error), traffic chart (calls, failures by
  category), open problems, recent calls. Actions (operator): **Test connection** (renew the token
  and call an optional `health_path`), **Renew token now**.
- **Problems**: the grouped errors across partners, open first, with filters (partner, category,
  state); detail with occurrences, last bodies when stored, affected runs.
- **Calls**: the log, filtered by partner, status, category, period and cause; call detail with
  attempts, timings, headers and bodies when stored.

## 10. Health checks

Through the kit's `HealthCheckProviderInterface` (suite.md 3.4):

- credentials refused (critical) or token renewal failing (warning) per partner;
- static credential expiring within 30 days (warning), 7 days (critical), or expired (critical);
- failure rate over the last 15 minutes above a threshold (warning, critical), per partner;
- token cache pool local to the machine while several workers run (warning);
- call log pruning not run for more than two retention periods (warning).

## 11. Beyond calls (V2)

Signalbox covers everything the application sends out. A mail provider, an SMS gateway or a
partner's SFTP is a **partner** like the others: the same partner key, credentials that expire,
classified errors, a log, a health. V1 stays on HTTP calls; this section is the V2.

### 11.1 Messages

Mails through Symfony Mailer, SMS and chat messages through Notifier.

- **Capture**: listeners on Mailer's and Notifier's message events (before sending, sent, failed).
  The host keeps calling `$mailer->send()` or `$notifier->send()`; nothing to change in its code.
  This also covers SMTP, which does not go through HttpClient. Providers reached through their HTTP
  API are not logged twice: the provider's HTTP calls are attached to the message.
- **What is stored per message**: partner (the transport, `brevo`, `smtp`), channel (mail, sms,
  chat), recipients, subject, the Twig template when there is one, size and attachments (names and
  sizes), the provider's message id, the cause (suite.md 3.5), and its timeline.
- **Statuses**: `queued` → `sent` (accepted by the provider) → `delivered`, `bounced` (hard or
  soft), `complained` (marked as spam), or `failed` before the provider accepted it. Without
  deferred outcomes (section 11.3) a message stops at `sent`.
- **Personal data**: bodies are not stored by default; `messages.bodies: true` keeps them for a short
  retention (default 7 days), to show the message as rendered. Recipients can be masked on screen for
  viewers. Retention is stricter than for calls and set apart.
- **Blocked addresses**: a hard bounce or a complaint blocks the address; the before-sending listener
  drops blocked recipients and records it, so the provider's reputation is not burnt. Operators
  unblock an address from the screen.
- **Screens**: a **Messages** tab (filter by recipient, template, status, period, cause: "the
  customer says they got nothing" answered in seconds), message detail (rendered HTML when kept,
  headers, timeline, **Resend**), templates (volume and failure rate per template), blocked
  addresses.
- **Health**: bounce rate over a threshold per partner, no message sent for a long time while the
  usual volume is high, no outcome received from a provider that normally reports them.

### 11.2 Files

Files dropped at partners: an order file on a carrier's SFTP, an export to an ERP's bucket.

- **Storages** come from Flysystem (`league/flysystem-bundle`, suggested): the host declares each
  storage once, and the same storage can be read by Tollbooth inbound when the partner answers on it.
- **How it plugs in**: as for HTTP clients, a decorator around the host's Flysystem storage per
  partner (`signalbox.files.carrier`, implementing `FilesystemOperator`). Writes, moves and deletes
  are logged; failures are classified (network, auth, permission, no space, rejected) and thrown
  as `PartnerCallFailed` with the partner's message when there is one.
- **What is stored per file**: partner, path, size, SHA-256, duration, attempts, cause, outcome.
  The content itself is not kept by default (`files.keep: true` keeps a copy for a retention).
- **Credentials that expire** (SSH keys, passwords, access keys): `expires_at` on the partner, the
  same health check as static HTTP credentials.
- **Screens**: files appear in the partner detail and in a **Files** filter of the log.

### 11.3 Deferred outcomes

Many sends only get their real answer later: a mail delivered or bounced, a 202 followed by
"order processed", an acknowledgement file next to the file we dropped.

- **When sending**, Signalbox records the **reference** the partner will use to answer: the
  provider's message id for messages, the file name for files, and for calls a value read from the
  response (`outcomes.reference: job.id`, a JSON path) or the request id header.
- **Tollbooth receives the answer** (a webhook, an acknowledgement file) and dispatches the
  contracts' `DeferredOutcome` event: partner key, reference, status (progress, succeeded, failed),
  reason, partner code and the reception as evidence ([tollbooth-inbound.md](tollbooth-inbound.md)
  section 9). The host can also dispatch it from its own code.
- **Signalbox listens**, finds the send by partner and reference, adds the outcome to its timeline
  and links to the reception. A failed outcome counts as a failure of the partner (problems, health,
  a `signalbox.send.failed` signal for Flagman).
- **Optional expectation** per partner: `outcomes.expect_within: 2 hours`; a send still without
  outcome after that becomes `no_outcome` and shows in the problems.
- **Without Tollbooth**, statuses stop at "accepted by the partner", unless the host dispatches
  `DeferredOutcome` itself. The docs say so; Signalbox has no webhook receiver of its own.

## 12. Name

**Signalbox**, chosen on 2026-11-28. The signal box authorises departures and knows which line is
down, as the product does for calls to partners (an open circuit breaker is a red signal). It
completes the metaphor: Fluxx routes the flows, Tollbooth guards the gate, Headway keeps the
timetable, Signalbox controls the departures.

Constraints it meets: one lower-case word usable as a prefix (suite.md 4.2), no clash with Symfony
vocabulary (unlike "dispatcher", "client", "messenger").

Homonyms checked on 2026-11-28:
- Packagist: no `signalbox` package; `sevj/signalbox` is free.
- GitHub: only small repositories, none in PHP. The largest are `cfreeman/signalbox` (Go, 25 stars)
  and `dwmkerr/signalbox` (TypeScript, 22 stars).
- Elsewhere: openSignalBox (a railway signalling simulator), keybuk/SignalBox (model railway
  control), `signalbox` on PyPI (an app for clinical studies), and Signalbox Technologies (a
  company). None of them is in our field.

Other candidates considered: Waybill, Coupler, Railhead, Pantograph, Interchange.

## 13. Decisions and open questions

Decided with the user on 2026-11-29:

- **One credential per partner** in V1. Several credentials for one partner (a carrier account per
  shop) are rare on our projects: the auth layer keeps a credential key internally so a tenant can be
  added later, without building it now.
- **No retries in Signalbox**: it records and reports a failure; retrying is left to the callers and
  to Fluxx (step retries). The only replay is the one after a 401 and a token renewal, which is
  authentication, not a retry. The `retry` decorator and its configuration are dropped from V1.
- **Bodies are not logged by default** (`log.bodies: false`, like Tollbooth); a partner turns on
  `failures` or `true`.
- **Spike on a fake partner in the demo**: OAuth2 client credentials with short-lived tokens, tokens
  revoked early (401), and badly shaped errors, rather than a real partner of a project.
- **Shared parts stay in Signalbox** until a second use appears (suite.md 2.3 promotion rule), even
  where they look like Tollbooth's monitoring.
- **Screens are drawn on a mockup first**, validated before they are built.
- **One log for every send**: a single send log with a channel column (`http`, `mail`, `sms`,
  `chat`, `file`), and one side table per channel for what is its own (recipients and template for
  a message, path and checksum for a file). Partners, problems, health and causes stay shared. The V1
  stores HTTP calls in it already, so V2 adds channels without a migration of the log; the Calls
  screen becomes **Sends**, filtered by channel.

- **Tags on a send**: the host can tag what it sends (a customer id, an order number) through a small
  context API, around a block of code (`$signalbox->tagged(['order' => '10482'], fn () => …)`) or on
  one request (an HttpClient option `signalbox_tags`). Tags are stored with the send, searchable in
  the Sends screen and in the suite search (Ctrl K: "order 10482" finds its calls, mails and files).
  Keys are free, values are short strings; a configurable list of keys can be masked like secrets.
- **Recipients masked for viewers: configurable**, per partner and globally
  (`messages.mask_recipients: viewers | nobody | everyone`, default `viewers`): viewers see
  `j.d•••@exemple.fr`, operators see the full address. Bodies, when kept, follow the same rule.
  Retention of message bodies stays 7 days by default, configurable.

Nothing is left open; new questions go here.

## 14. First steps

1. **Mockup** of the screens (section 9), validated by the user.
2. **Spike** on a fake partner in the demo (section 13): a client-credentials partner whose tokens
   expire quickly; check the 401 replay, the error extraction and the call log against its failures.
3. Then the V1 in the order of section 2: auth, errors, log, correlation with Fluxx, screens, health.

## 15. Spike findings (2026-11-29)

Run in the demo (branch `spike/signalbox` of this repository) against a fake CRM served by the demo
itself: OAuth2 client credentials with one-minute tokens, each new token revoking the previous one,
5 % of calls revoking the token early, 10 % of token requests answering 503 with an HTML page,
contacts refused with a list of errors, 500 HTML pages, answers slower than the client's timeout.
The package code is the start of `sevj/signalbox` (branch `feature/partner-client`), not throwaway.

What held:

- **One decorator does it all**: an `AsyncDecoratorTrait` client (`PartnerTransport`) adds the
  credentials and the request id, sees the 401 in the first chunk, drops the token, renews it and
  calls `AsyncContext::replaceRequest()`: the caller only sees the replayed response. The chain of
  section 3 is one class, not five.
- **Logging on completion** works for responses nobody reads: the passthru runs on the last chunk,
  or from the response's destructor. Error bodies are read (up to 64 KB) whatever `log.bodies` says,
  only to extract the message.
- **The lock**: two workers calling at the same instant, cache emptied, five rounds: one token
  request per round. When the token endpoint fails, the waiting worker tries again after the lock
  instead of failing too.
- **Extraction**: the partner's message and code came out of a JSON list of errors
  (`[{"message", "errorCode"}]`), an OAuth error (`error`, `error_description`) and an HTML page
  (its `<title>`), with no per-partner configuration.
- **Exceptions**: `PartnerClientFailed`, `PartnerServerFailed`, `PartnerRedirectionFailed` and
  `PartnerTransportFailed` extend `PartnerCallFailed` and implement HttpClient's interfaces, so
  `catch (ClientExceptionInterface)` still works. Message example:
  `crm rejected POST /fake/crm/contacts (400 INVALID_EMAIL_ADDRESS): Email: invalid email address: jean.dupont@exemple`.
- **Log**: one row per call in `signalbox_send` (with the `channel` column), endpoint templates
  (`/contacts/{id}`), token endpoint calls logged as calls of the partner, secrets masked.

What changes in the design:

- `PartnerCallFailed` is the base class, thrown as one of four subclasses (one interface each): a
  single class cannot implement both the client and the server interfaces without breaking existing
  `catch` blocks.
- A response destroyed unread still throws Symfony's own exception from its destructor (the log has
  the partner's message, the exception does not). Acceptable: the caller ignored the response.
- When the token endpoint is down and no token is cached, every call tries to renew, one at a time.
  Decided with the user (2026-11-29): a failed token request with no working token left is
  remembered for `auth.failure_ttl` seconds (default 10, 0 to turn it off); meanwhile calls fail at
  once as `auth` failures instead of each asking the token endpoint in turn. Not a retry: the
  opposite. Built in `feature/partner-client`.
