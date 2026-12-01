---
name: tollbooth
description: Build and run a Symfony application's APIs and inbound flows with Tollbooth (sevj/tollbooth) - attribute-declared endpoints with typed inputs and outputs, API keys, scopes, JWT or session users, rate limit plans, OpenAPI documentation, call monitoring, contract changes and deprecations, and the webhooks, files (SFTP, buckets) and mails partners send outside the API. Use it whenever the task is to add or change an API endpoint, secure an API, give a client a key or a plan, document an API, version or deprecate endpoints, receive a webhook (payments, carriers…), poll a partner's SFTP, bucket or mailbox, replay a received file, or find out why API calls fail or get 429 - even if Tollbooth is not named, as long as composer.json requires sevj/tollbooth. For installing Tollbooth itself (routes, security, tables), read the switchyard skill.
---

# Tollbooth

Tollbooth turns attribute-declared endpoint classes into a complete API (routing, hydration and validation, output conventions, authentication, rate limiting, OpenAPI, monitoring, health, contract diffs), and receives what partners send outside the API (webhooks, files, mails) with the same care: verified, kept, handled, replayable. The operator screens live under `/switchyard/tollbooth`.

Installing it is in the `switchyard` skill (routes `type: tollbooth`, `tollbooth.path_prefix`, the firewall, `switchyard:setup`). The complete reference ships in the package: `vendor/sevj/tollbooth/docs/` (`endpoints.md`, `http-contract.md`, `configuration.md`, `authentication.md`, `rate-limiting.md`, `monitoring.md`, `inbound.md`, `contract-changes.md`, and `agents.md`). Read the relevant page before relying on an option this skill does not show; do not guess one.

## Endpoints

One endpoint is one `final` invokable class with `#[Endpoint(method, path)]`. The path is relative: Tollbooth prefixes it with `tollbooth.path_prefix` and the group's prefix (configured under `tollbooth.groups`, by namespace), so do not repeat them.

```php
namespace App\Api;

use App\Api\Model\CreateNoteInput;
use App\Api\Model\NoteView;
use Tollbooth\Core\Attribute\Body;
use Tollbooth\Core\Attribute\Endpoint;

#[Endpoint('POST', '/notes', status: 201)]
final readonly class CreateNote
{
    public function __construct(private NoteService $notes) {}

    public function __invoke(#[Body] CreateNoteInput $input): NoteView
    {
        return NoteView::from($this->notes->create($input->title, $input->body));
    }
}
```

```php
final readonly class CreateNoteInput
{
    public function __construct(
        #[Assert\NotBlank] #[Assert\Length(max: 120)] public string $title = '',
        #[Assert\Length(max: 2000)] public string $body = '',
    ) {}
}
```

The rules that keep an API correct, and why:

1. **Inputs are typed.** Route parameters bind by name; `#[Query]` reads one query parameter into a typed argument (a default or a nullable type makes it optional, otherwise a missing value answers 400); `#[Body]` deserializes and validates the JSON body into a DTO with Validator constraints. A bad input then answers 400 or 422 with the field errors, and the OpenAPI document describes it. Do not read `$request->toArray()` in a new endpoint.
2. **Outputs are typed.** Return an object, a list or an array; Tollbooth serializes it with the group's envelope and field case and documents it from the PHP types. Write `list<OrderView>` in the docblock for lists. Returning a Symfony `Response` bypasses all of it: keep that for binary downloads and legacy formats.
3. **Errors are exceptions.** Throw Symfony's HTTP exceptions (`NotFoundHttpException`, `ConflictHttpException`…): under the API prefix they become RFC 9457 `application/problem+json`. Never build error JSON by hand.
4. **Authentication is declared.** Endpoints require an API key (`X-Api-Key`) unless the group or `#[Auth(...)]` says otherwise; `#[PublicEndpoint]` opens one; `#[Scope('orders:write')]` adds required scopes. With the `user` or `jwt` methods, the application's Symfony firewall authenticates and Tollbooth reads the consumer from it. Take the caller as a `Tollbooth\Auth\Consumer` argument when the handler needs it.
5. **Handlers stay thin.** The class maps the input to a service call and the result to a view; business logic lives in services.
6. **A public contract changes by deprecation.** Renaming a field, removing an endpoint or tightening a rule breaks clients: mark the old endpoint `#[DeprecatedEndpoint(since: '2027-01-01', sunset: '2027-07-01')]`, ship the replacement, remove after the sunset. Save a snapshot at each release (`tollbooth:contract:snapshot <version>`) and run `tollbooth:diff <version> --fail-on=breaking` before the next one.

Moving an existing JSON API onto Tollbooth without breaking its clients is a guide of its own: `docs/guides/migrating-symfony-controllers.md`.

## Keys, scopes and plans

- A key opens one API (one group). `bin/console tollbooth:api-key:generate <consumer> --api=<group>` prints a key and the configuration to paste under `tollbooth.auth.api_keys`; with `auth.doctrine_keys` on, add `--store` to save it in the database instead (it is then managed from the screens too). Keys are stored hashed and shown once: hand it to the client right away.
- Plans (`tollbooth.rate_limit.plans`): named limits (`'100/10 seconds'`, `'5000/day'`), a `default_plan`, an `anonymous_plan`; a key names its plan. Every response of a limited endpoint carries `RateLimit-Policy` and `RateLimit`; a 429 adds `Retry-After`. With several servers, set `rate_limit.redis` (counters on Redis, no lock), or share `rate_limit.cache_pool` and the lock store.

## Receiving what partners send (inbound)

Partners' webhooks, files and mails become **receptions**: verified at the gate, kept (to replay them), then handed to a handler or a Fluxx workflow. Turn it on with `tollbooth.inbound.enabled: true`, one source per partner channel. It needs `doctrine/dbal` (receptions are stored), `league/flysystem` (contents are kept as files, and files are read through a storage; not needed when every source keeps its contents in the database and none reads files) and, to handle receptions in a worker, `symfony/messenger`. Full reference: `docs/inbound.md`.

A webhook, declared on its handler (its route is the `path`, outside the API groups):

```php
use Tollbooth\Inbound\Attribute\Webhook;
use Tollbooth\Inbound\{InboundHandlerInterface, Reception, ReceptionContent, UnreadableReception};

#[Webhook('/hooks/payments', partner: 'paybox', eventId: 'id',
    verify: ['type' => 'hmac', 'header' => 'Pay-Signature', 'secret' => '%env(PAYMENTS_WEBHOOK_SECRET)%'])]
final readonly class PaymentEventsHandler implements InboundHandlerInterface
{
    public function handle(Reception $reception, ReceptionContent $content): void
    {
        $event = json_decode($content->contents(), true, flags: \JSON_THROW_ON_ERROR);
        // … idempotent: a partner may send the same event twice; eventId already drops exact duplicates
    }
}
```

Match `verify` to how the partner signs, from its documentation; a mismatch refuses every legitimate event with 401. The defaults sign the raw body with HMAC-SHA256, hex-encoded (`scheme: plain`). Otherwise set `algorithm` (`sha256`, `sha512`, `sha1`), `encoding` (`hex`, `base64`), `prefix` (`sha256=` when the header carries one), and `scheme: timestamped` for Stripe-style headers (`t=…,v1=…`, signing `timestamp.body`, with a `tolerance` in seconds). `expect: '6 hours'` makes the health warn when nothing came for that long: set it only from the partner's real rhythm.

Files and mailboxes are configured per environment (storage, credentials, rhythm):

```yaml
tollbooth:
    inbound:
        enabled: true
        storage: app.inbound_storage          # where raw contents are kept: shared storage with several machines
        sources:
            carrier_acks:
                channel: files
                partner: carrier
                storage: app.carrier_sftp      # a Flysystem FilesystemOperator service
                path: /inbox
                pattern: 'ack-*.csv'
                stable_for: 60 seconds         # do not read a file still being written
                after: { move_to: /inbox/done }
                poll_every: 5 minutes
                expect: { every: 1 hour }      # no file for longer: a health warning
                handler: App\Shipping\CarrierAckHandler
```

- Instead of `handler`, `workflow: <code>` starts a Fluxx run per reception, and `pull: true` lets a Fluxx workflow read the source in batches (the `fluxx` and `switchyard` skills show both).
- Throw `UnreadableReception` for content that will never be readable (quarantined, waits for a person); any other exception fails the reception, retried by Messenger when `Tollbooth\Inbound\Messenger\HandleReception` is routed to a transport (do it: the partner then gets its 202 at once).
- Polling runs through Headway when installed, otherwise cron `tollbooth:inbound:poll` at the sources' rhythm.
- Replay a failed or quarantined reception once the handler is fixed: `tollbooth:inbound:replay <id>`, or from its page.
- `outcomes` on a source turns acknowledgements into answers attached to what Signalbox sent (`switchyard` skill, wiring).
- **Where contents are kept**, per source: `contents: filesystem` (default: `inbound.storage`, a local folder when empty, lost when a container is rebuilt) or `contents: database` (table `tollbooth_inbound_content`, for small payloads such as webhooks: backed up and shared with the receptions). Choose `database` for webhook-only sources when no shared storage exists; keep `filesystem` with a shared storage (S3) for files and attachments.
- **Duplicates**, per source: `deduplicate: { by: either | external_id | content | none, within: '10 minutes' }`. The default (`either`, the whole retention) drops a reception with the same event id or the same content as an earlier one: use `by: none` when identical messages are separate events (a "this record changed" notification sent at each change), `within` to absorb a sender's immediate retries only.
- **Held receptions**: a handler (or the workflow a source starts) that throws switchyard-contracts' `RetryLaterFailure`, such as Fluxx's lock conflict when a run already goes on the same object, holds the reception instead of failing it. `tollbooth:inbound:resume` (Headway, every minute) hands it back once its time has come; past the source's `max_hold` (`1 hour` by default) it fails. Let such exceptions through rather than catching them.

## Check it works

```
bin/console debug:router | grep tollbooth_              # the endpoints, with their full paths
bin/console tollbooth:openapi:export <group>            # the contract is what you meant
bin/console tollbooth:diff <snapshot> --fail-on=breaking
bin/console tollbooth:health                            # storage, probes, firewall coverage
curl -i -H 'X-Api-Key: …' https://…/api/…               # a real call; then find it on /switchyard/tollbooth
```

The documentation UI is at `/_tollbooth/docs/<group>`, the OpenAPI document at `/_tollbooth/openapi/<group>.json`; probes for load balancers at `/_tollbooth/health/live` and `/ready` (keep them outside the login).

When calls fail, the endpoint's page on `/switchyard/tollbooth` shows the error rate, the latency and the latest calls with their problem detail; 401 means no or a bad key for the group's methods, 403 a missing scope, 429 the consumer's plan (its page shows which limiter).

## Mistakes that cost time

- **A `prefix:` on the routes import** instead of `tollbooth.path_prefix`: the API answers, but errors are no longer problem details and the `/_tollbooth` pages move.
- **Several actions in one controller class**: not supported; one class per endpoint.
- **A route prefix repeated in `#[Endpoint]`**: the path becomes `/api/v1/api/v1/…`.
- **Request bodies or secrets in logs**: Tollbooth never stores bodies and redacts secret headers; do not undo that in a listener.
- **A webhook handler that is not idempotent**: partners retry; one event must be safe to handle twice.
