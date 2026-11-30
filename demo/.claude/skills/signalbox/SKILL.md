---
name: signalbox
description: Call partners' APIs, send mails and messages, and drop files at partners from a Symfony application with Signalbox (sevj/signalbox), which renews tokens in time, respects quotas, tells errors in the partner's words and logs every send. Use it whenever the task is to integrate a third-party REST API (CRM, ERP, carrier, payment provider), configure OAuth2 client credentials, an API key or a bearer token for an outgoing call, respect a partner's rate limit, handle a partner's errors or 429, drop a file on a partner's SFTP or bucket, follow mails, bounces and blocked addresses, attach a partner's later answer to what was sent, or find out why calls to a partner fail - even if Signalbox is not named, as long as composer.json requires sevj/signalbox. For installing Signalbox itself (routes, security, maintenance schedule), read the switchyard skill.
---

# Signalbox

Signalbox watches everything an application sends out. Each partner declared in its configuration becomes a Symfony HttpClient that adds the credentials (renewing tokens before they expire, one process at a time), holds calls over the partner's quotas, turns error responses into exceptions in the partner's own words, and logs every call; mails and messages sent through Mailer and Notifier, and files dropped through a partner's Flysystem storage, are logged the same way. The back office (`/switchyard/signalbox`) shows partners, problems (failures grouped by kind) and every send.

Installing it is in the `switchyard` skill (routes, firewall, `signalbox:maintain` every 5 minutes, done by Headway when installed). This skill is about declaring partners and using them.

## A partner

```yaml
# config/packages/signalbox.yaml
signalbox:
    partners:
        crm:
            base_uri: '%env(CRM_URL)%'            # https://api.crm.example/v2/
            timeout: 10
            paths: ['POST /contacts', 'GET /contacts/{id}', 'PUT /contacts/{id}']   # group calls and problems by endpoint
            limits: ['60/minute', '10000/day']    # the partner's quotas
            health_path: me                        # what "Test the connection" calls
            auth:
                type: client_credentials           # none, api_key, bearer, basic, client_credentials, provider
                token_url: '%env(CRM_TOKEN_URL)%'
                client_id: '%env(CRM_CLIENT_ID)%'
                client_secret: '%env(CRM_CLIENT_SECRET)%'
                scopes: [contacts.write]
            log:
                bodies: failures                   # none (default), failures or all
```

A token is renewed `renew_before` seconds (60 by default) before it expires, and lives `default_ttl` seconds when the partner gives no `expires_in`. With short-lived tokens (60 s), lower `renew_before` (10), or a new token is fetched before every call: the partner's token calls show in the sends.

Other `auth` types: `api_key` (`name`, `value`, `in: header|query`), `bearer` (`token`), `basic` (`username`, `password`), `provider` (`service`: your `Signalbox\Auth\TokenProviderInterface` for anything else). Put every secret in an environment variable. Set `expires_at` on static credentials so the health checks warn before they expire.

Use it by injecting `HttpClientInterface` with the partner's name in the argument: `$crmClient` for `crm`.

```php
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class ContactExporter
{
    public function __construct(private HttpClientInterface $crmClient) {}

    public function export(Customer $customer): string
    {
        return $this->crmClient->request('POST', 'contacts', ['json' => ['email' => $customer->email]])->toArray()['id'];
    }
}
```

Relative paths resolve against `base_uri`: keep its trailing slash and write paths without a leading one. Everything HttpClient does works (streaming, `json`, `query`, async responses); Signalbox only adds to it.

## Errors

Reading a failed response (`getContent()`, `toArray()`, `getHeaders()`) throws a `Signalbox\Error\PartnerCallFailed` subclass, which still implements HttpClient's exception interfaces, so existing `catch (ClientExceptionInterface)` keeps working. Its message is the partner's own: `crm rejected POST /contacts (400 INVALID_EMAIL_ADDRESS): Email: invalid`. Its public properties say what happened: `partner`, `category`, `status`, `partnerMessage`, `partnerCode`, `sendId`.

| `category` | Means | Sending again |
| --- | --- | --- |
| `network` | no answer, timeout | may work |
| `auth` | credentials refused, even after a new token | not until the credentials are fixed |
| `quota` | over a limit, or the partner said to wait | after `retryAt()` |
| `partner_failure` | 5xx | may work |
| `rejected` | 4xx: the partner refused this content | never: `isBusinessFailure()` is true |
| `unexpected_response` | an answer the code could not use | depends |

Signalbox never retries by itself; the only replay is one after a 401, with a new token. Retrying is the caller's job: in a Fluxx step, Fluxx does it from these categories (a `rejected` call stops the retries; a quota makes the step wait until `retryAt()` without counting a retry). Elsewhere, decide from `category` and `isBusinessFailure()`, and wait on switchyard-contracts' `RetryLaterFailure`, which covers a quota reached and a partner's 429 or 503 alike:

```php
use Signalbox\Error\PartnerCallFailed;
use Switchyard\Contracts\Failure\RetryLaterFailure;

foreach ($customers as $customer) {
    while (true) {
        try {
            $this->exporter->export($customer);
            break;
        } catch (RetryLaterFailure $wait) {          // held: the partner was not called
            sleep(max(1, $wait->retryAt()->getTimestamp() - time()));
        } catch (PartnerCallFailed $failure) {
            if (!$failure->isBusinessFailure()) {
                throw $failure;                          // network, 5xx: let the caller decide
            }
            $output->writeln($failure->getMessage());   // rejected: the partner's own words, never retried
            break;
        }
    }
}
```

When the partner's error JSON hides its message somewhere unusual, point to it: `errors: { message: ['fault.detail'], code: ['fault.code'] }` (dot paths, tried before the usual ones).

## Quotas

With `limits`, a call over a limit is **held**, at `request()` already: the partner is not called, the send is logged as held, and `PartnerQuotaReached` is thrown with `retryAt()` (when it can go) and `reason()`. A partner's own 429, a 503 with `Retry-After`, or `X-RateLimit-Remaining: 0` throw `PartnerAskedToWait` or `PartnerBusy` and hold the next calls until then. The counters live in `rate_limit.cache_pool` (`cache.app` by default): with several servers or workers, give it a shared pool (Redis), or each process counts on its own and the partner sees the sum.

## Tags and causes

Every send records its cause by itself when it runs inside another Switchyard product (the Tollbooth API call being served, the Fluxx step, the Headway job). Add your own tags to find sends later (by order, by customer): inject `Signalbox\Context\SendContext` and wrap the work, or tag one request.

```php
$this->sendContext->tagged(['order' => $order->number], fn () => $this->crmClient->request('POST', 'orders', ['json' => $payload])->toArray());
$this->crmClient->request('GET', "contacts/{$id}", ['signalbox_tags' => ['customer' => $id]]);
```

## Mails and messages

Mails sent through Symfony Mailer, SMS and chat through Symfony Notifier are logged with no change to the code: recipients, subject, template, attachments, and a timeline (queued, sent, failed, held). Mails to a blocked address (hard bounce, spam complaint, or blocked on the "Blocked addresses" screen) are held before the provider. `messages.bodies: true` keeps the rendered body `body_days` days; `messages.mask_recipients` (`viewers` by default) masks addresses on the screens.

## Files at partners

```yaml
signalbox:
    files:
        carrier:
            storage: app.carrier_storage     # the partner's Flysystem storage service (SFTP, S3…)
            expires_at: '2027-02-01'         # its SSH key or password: the health warns 30 days before
            answer_within: '15 minutes'      # when the partner acknowledges a file, by then
            keep: true                       # a copy of each file written (2 MB at most), keep_days days
```

Inject `League\Flysystem\FilesystemOperator $carrierFiles` (the name, then `Files`). Writes, moves, copies and deletions are logged with path, size and SHA-256; reads are not. A failure is logged and classified, then Flysystem's own exception is thrown again, so `catch (UnableToWriteFile)` keeps working.

## Answers that come later

A partner often answers after the send: a delivery report or a bounce for a mail, an acknowledgement file for a dropped file. Whatever receives it (Tollbooth's inbound sources, configured with `outcomes`, or the application's own code) dispatches switchyard-contracts' `Outcome\DeferredOutcome` with the partner's key and the reference of the send (the dropped file's basename, the mail's Message-ID, the call's request id). Signalbox attaches it to the send, marks messages delivered or bounced, blocks an address after a permanent failure, and counts refusals as problems. A file with `answer_within` and no answer by then shows as late. The `switchyard` skill's wiring reference has the Tollbooth side.

## Partners across the suite

The partner's name is its key in the suite; set `partner_key` when the suite knows it under another key (a CRM's API and its SFTP drop share one key). `/switchyard/partners/<key>` then shows Signalbox's outbound section next to the other products'.

## Check that it works

```
bin/console debug:autowiring HttpClientInterface    # crmClient is listed
bin/console signalbox:maintain                      # resolves quiet problems, prunes the log
```

Then use "Test the connection" on `/switchyard/signalbox/partners/<name>` (it renews the token and calls `health_path`), make one real call, and find it under the partner's sends with its status and duration. When calls fail, the partner's **Problems** say since when, how often and with which partner message; `auth` problems usually mean expired or wrong credentials, `quota` problems that `limits` are lower than the traffic or the counters are not shared.

## Mistakes that cost time

- **Building a `HttpClient` by hand for a partner** next to Signalbox: those calls are neither authenticated nor logged. Inject the partner's client.
- **Retrying in a loop around a partner call**: a `rejected` call fails again, and retries burn the quota. Let Fluxx's policy or the category decide.
- **A local `cache.app` with several servers**: tokens are renewed by each server, and quotas are counted per server.
- **A leading slash in a relative path** (`'/contacts'`): it drops the path part of `base_uri`.
