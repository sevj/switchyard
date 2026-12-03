# Testtrack — design

Status: decided, 2026-12-03 (section 13); built and in the demo in place of `FakeCrm`, not released (section 15). Mockup of the two main screens, validated:
[testtrack-screens.html](testtrack-screens.html).

Testtrack plays the APIs an application calls, during development and in tests. It **keeps what it is
sent**: a contact created by one call is found, changed and listed by the next ones. Its data can be
looked at before and after running a script, compared, and put back.

It is a development tool, not a product of the suite: installed with `require-dev`, absent from the
launcher, the navigation and production. Proposed Composer name `sevj/testtrack`, namespace `Testtrack\`.

## 1. Why

- Many partners have no sandbox, or one shared by everybody and often broken.
- A canned answer (WireMock, `MockHttpClient`) says nothing about a sequence of calls: whether the second
  import updates or duplicates, whether the link points to the company just created.
- Failures are hard to get on demand. The worst one cannot be shown without memory: the partner **saved** the
  object, its answer got lost, and the retry creates a duplicate.
- The demo already has three hand-written fakes (`FakeCrm`, `FakeMailcrest`, `FakeWholesalePortal`). They fail
  at random, and two of them keep little or nothing.

Existing tools: WireMock has scenarios (steps), not data. Mockoon has CRUD routes over data in memory, but a
partner's own rules have to fit in its templates. If canned answers are enough for a project, use one of them.

## 2. Scope

**V1**

1. The engine: HTTP server, storage, CRUD, authentication, journal, faults.
2. API definitions written in PHP, in a project or in a package.
3. Seed, reset, snapshot, compare, restore.
4. Screens: Data, Compare, Calls, Faults. The same actions from the command line.
5. A PHPUnit helper running the same definitions in the test's process.
6. Loopline (the demo's `FakeCrm`), then the demo's other two fakes, to validate the engine.

**Later**: webhooks sent after a change, to exercise Tollbooth; recording a real API to prepare a definition;
importing paths from OpenAPI; data that becomes searchable late; partial success of batches.

**Non-goals**

- Complete copies of public APIs. A definition covers the calls a project makes and grows with them.
- Replacing acceptance tests on the partner's own sandbox.
- SFTP, buckets and mailboxes: real servers in Docker already do that well (the demo has them).
- Mocking the application's own Tollbooth APIs for a front end: a different tool, from their OpenAPI.

## 3. The rule that keeps it small

**Testtrack never invents an answer.** A call the definition does not cover gets a 501 that says so:

```json
{
  "title": "Not simulated",
  "status": 501,
  "detail": "hubspot: POST /crm/v3/objects/contacts/batch/create is not simulated. Add it to App\\Tests\\Api\\HubSpotApi."
}
```

So does a search operator or a filter a handler does not know. The Calls screen lists these calls apart: it is
the list of what to add next. An exception in a handler answers 500 with the header `Testtrack-Error: 1`, so it
is never mistaken for a simulated failure.

## 4. Running it

Testtrack is its own small application, started next to the project's, in its own process:

```
vendor/bin/testtrack serve            # http://127.0.0.1:8100, screens under /_testtrack
```

A separate process means real timeouts and real connections, no deadlock when the application calls itself on
a one-worker server, and no dependency on the project's framework. It listens on 127.0.0.1 unless `--host` says
otherwise (needed in a container).

`testtrack.php`, at the project's root, names the APIs:

```php
return static function (Testtrack $testtrack): void {
    $testtrack->api('hubspot', new HubSpotApi(contactProperties: ['loyalty_tier']));
    $testtrack->api('loopline', new LooplineApi());
};
```

Each API answers at two addresses:

| Address | For |
|---|---|
| `http://hubspot.localhost:8100/crm/v3/…` | clients that call absolute paths: a path prefix in `base_uri` is dropped by URL resolution |
| `http://localhost:8100/hubspot/crm/v3/…` | clients whose base URL can hold a prefix |

In Docker, the first form is a network alias per API (`hubspot.testtrack`). The first label of the host name is
looked up first, then the first path segment.

The project only changes its URLs in `.env.dev`. With Signalbox that is the partner's `base_uri` and
`token_url`; nothing else changes, so tokens, quotas, the log and problems all go through the real code.

## 5. API definitions

```php
interface ApiDefinition
{
    public function define(Api $api): void;
}
```

What is common is declared; what is peculiar is a PHP class. There is no YAML form: rules would turn it into a
language.

| Declared with | Gives |
|---|---|
| `$api->auth(...)` | credentials checked before any route: `Auth::bearer()`, `apiKey()`, `basic()`, `clientCredentials()` |
| `$api->format(...)` | how the API wraps a record, a page and an error (`ApiFormat`) |
| `$api->resource($name, $path)` | a collection; `->crud()`, `->only('create', 'get')`, `->unique()`, `->required()`, `->check()`, `->ids()` |
| `$api->route($method, $path, $handler)` | any other call; the handler gets the request, the path's parameters and the `Database` |
| `$api->seed($name, $callback)` | a named data set |

`ApiFormat` has four methods: `read(Request): array` (the fields sent), `record(Record): array`,
`page(Page): array` and `error(ApiError): Response`. A `Record` holds its fields, plus the `id`, `createdAt` and
`updatedAt` the engine sets.

Where definitions live:

- an in-house CRM: in the project, `tests/Api/`;
- a public API: in the first project that needs it, then in its own package (`sevj/testtrack-hubspot`) when a
  second project does;
- a project extends a shared definition by composition: its own class calls `(new HubSpotApi())->define($api)`,
  then adds or replaces routes. The last declaration of a route wins.

### 5.1 HubSpot

Contacts and companies, search by equality, default associations.

```php
final readonly class HubSpotApi implements ApiDefinition
{
    private const array CONTACT = ['email', 'firstname', 'lastname', 'phone'];
    private const array COMPANY = ['name', 'domain'];

    /** @param list<string> $contactProperties the account's custom properties */
    public function __construct(private array $contactProperties = [])
    {
    }

    public function define(Api $api): void
    {
        $api->auth(Auth::bearer());
        $api->format(new HubSpotFormat());

        $api->resource('contacts', '/crm/v3/objects/contacts')
            ->crud(update: 'PATCH')
            ->ids(Ids::sequence(1001))
            ->check(self::known([...self::CONTACT, ...$this->contactProperties]))
            ->unique('email', static fn (Record $existing): ApiError => new ApiError(409, 'CONFLICT', "Contact already exists. Existing ID: {$existing->id}"));

        $api->resource('companies', '/crm/v3/objects/companies')
            ->crud(update: 'PATCH')
            ->ids(Ids::sequence(2001))
            ->check(self::known(self::COMPANY));

        $api->route('POST', '/crm/v3/objects/{type}/search', new SearchObjects());
        $api->route('PUT', '/crm/v4/objects/{from}/{fromId}/associations/default/{to}/{toId}', new Associate());
    }

    /** @param list<string> $names */
    private static function known(array $names): \Closure
    {
        return static function (array $fields) use ($names): void {
            if ([] !== $unknown = array_diff(array_keys($fields), $names)) {
                throw new ApiError(400, 'VALIDATION_ERROR', 'Property values were not valid: '.implode(', ', $unknown));
            }
        };
    }
}

final class HubSpotFormat implements ApiFormat
{
    public function read(Request $request): array
    {
        return $request->toArray()['properties'] ?? [];
    }

    public function record(Record $record): array
    {
        return [
            'id' => $record->id,
            'properties' => $record->fields,
            'createdAt' => $record->createdAt->format(\DATE_RFC3339_EXTENDED),
            'updatedAt' => $record->updatedAt->format(\DATE_RFC3339_EXTENDED),
            'archived' => false,
        ];
    }

    public function page(Page $page): array
    {
        $body = ['results' => array_map($this->record(...), $page->records)];

        return null === $page->next ? $body : $body + ['paging' => ['next' => ['after' => $page->next]]];
    }

    public function error(ApiError $error): Response
    {
        return new JsonResponse(['status' => 'error', 'message' => $error->getMessage(), 'category' => $error->code(), 'correlationId' => Uuid::v4()->toString()], $error->status);
    }
}

final class SearchObjects
{
    public function __invoke(string $type, Request $request, Database $db, ApiFormat $format): Response
    {
        $search = $request->toArray();
        $groups = $search['filterGroups'] ?? [];
        if (\count($groups) > 1) {
            throw new NotSimulated('search with several filterGroups');
        }

        $query = $db->records($type)->query();
        foreach ($groups[0]['filters'] ?? [] as $filter) {
            if ('EQ' !== $filter['operator']) {
                throw new NotSimulated("search operator {$filter['operator']}");
            }
            $query = $query->where($filter['propertyName'], $filter['value']);
        }

        return new JsonResponse(['total' => $query->count()] + $format->page($query->page($search['limit'] ?? 10, $search['after'] ?? null)));
    }
}

final class Associate
{
    public function __invoke(string $from, string $fromId, string $to, string $toId, Database $db): Response
    {
        $db->records($from)->get($fromId);   // an unknown id answers the API's 404
        $db->records($to)->get($toId);
        $db->records('associations')->put("$from:$fromId-$to:$toId", ['from' => "$from/$fromId", 'to' => "$to/$toId"]);

        return new JsonResponse(['status' => 'COMPLETE']);
    }
}
```

Before this is built, every answer is compared with a HubSpot test account, not with this document:

- the 409 and its `Existing ID` message come from developers' reports, which also show another category
  (`OBJECT_ALREADY_EXISTS`);
- the 400 also carries details per property (`PROPERTY_DOESNT_EXIST`), whose exact shape is to be recorded;
- the association's answer above is a placeholder;
- HubSpot now documents dated paths (`/crm/objects/2026-03/…`) next to `/crm/v3/…`: the definition follows the
  version the project calls.

### 5.2 Loopline, the demo's CRM

Very different on purpose: OAuth2 tokens that live a minute, each one revoking the previous; errors in a list;
no pagination and no update.

```php
final class LooplineApi implements ApiDefinition
{
    public function define(Api $api): void
    {
        $api->auth(Auth::clientCredentials(
            tokenPath: '/oauth/token',
            clientId: 'ember-shop',
            clientSecret: 'ember-shop-secret',
            ttl: 60,
            onlyLatest: true,
        ));
        $api->format(new LooplineFormat());

        $api->resource('contacts', '/contacts')
            ->only('create', 'get')
            ->ids(Ids::random('003', 12))
            ->check(static function (array $fields): void {
                $email = $fields['Email'] ?? '';
                if (!filter_var($email, \FILTER_VALIDATE_EMAIL)) {
                    throw new ApiError(400, 'INVALID_EMAIL_ADDRESS', "Email: invalid email address: $email", ['Email']);
                }
            });
    }
}

final class LooplineFormat implements ApiFormat
{
    public function read(Request $request): array
    {
        return $request->toArray();
    }

    public function record(Record $record): array
    {
        return ['Id' => $record->id] + $record->fields;
    }

    public function created(Record $record): array
    {
        return ['id' => $record->id, 'success' => true];
    }

    public function page(Page $page): array
    {
        return array_map($this->record(...), $page->records);
    }

    public function error(ApiError $error): Response
    {
        if (401 === $error->status) {
            return new JsonResponse(['error' => 'invalid_token', 'error_description' => 'Session expired or invalid'], 401);
        }

        return new JsonResponse([['message' => $error->getMessage(), 'errorCode' => $error->code(), 'fields' => $error->fields]], $error->status);
    }
}
```

What writing both showed: Loopline answers a creation with something else than the record. So `created()` is an
optional method of a format (interface `CreatedFormat`), used instead of `record()` when it exists. The random
failures of `FakeCrm` are gone from the definition: they become faults (section 8).

## 6. Storage and journal

One SQLite file per API in `var/testtrack/`, in WAL mode. Records are JSON documents: no schema, no migration.

| Table | Holds |
|---|---|
| `record` | resource, id, fields (JSON), created and updated at |
| `state` | id sequences, issued tokens |
| `call` | method, path, request, response, status, duration, fault applied, simulated or not |
| `change` | the record, its fields before and after, and what changed it: a call, a seed, or someone on the screens |
| `fault` | the active faults and how many times they still apply |

- **Every write goes through the engine**, which records the change with its origin. Handlers never get the
  connection. Compare, the history of a record and "what did this call do" all come from that.
- A call is one transaction: refused or failed, it leaves no record behind. The call itself is logged apart.
- Waiting (a slow answer) happens outside the transaction, or one slow call would block all the others.
- `Authorization`, cookies and client secrets are masked in `call`. Bodies are kept whole, since reading them is the
  point: do not load real personal data. The last 1 000 calls are kept.

## 7. Before, after, again

```
testtrack seed hubspot customers         # load a named data set
testtrack snapshot "before import"       # every API, or --api=hubspot
bin/console app:import                   # the project's script
testtrack diff "before import"
testtrack restore "before import"        # and run the script again
testtrack reset hubspot                  # empty
```

```
hubspot · since "before import"          14 calls, 4 of them changed something
~ contacts      1001  phone: 0102030405 → 0611223344
+ contacts      1005  marie@exemple.fr
+ companies     2003  Exemple SAS
+ associations        contacts/1005 → companies/2003
```

- A snapshot is kept in the API's own database, taken in one transaction: consistent while calls come in, and the same
  in memory.
- The diff compares the two **states**, then names the calls that led there from the journal. A record created
  then deleted in between is not a difference. A write that changes no field is not one either.
- Restoring puts back records and state, id sequences included: the same script run again gets the same
  sequential ids. It keeps the calls and the faults. Issued tokens go back too, so a client holding a newer one
  gets a 401 and renews it.
- `testtrack diff --exit-code` exits with 1 when something changed: run an import twice, and the second diff must be
  empty.

## 8. Faults

Triggered on demand, never at random, for a number of calls, on an API or one of its routes:

```
testtrack fail loopline 503 --times=3
testtrack fail hubspot lost-answer --on="POST /crm/v3/objects/contacts"
testtrack fail hubspot --clear
```

| Fault | What happens | Data written |
|---|---|---|
| a status (`500`, `503`…) | the API's error format | no |
| `html` | a proxy's HTML error page instead of JSON | no |
| `rate-limited` | 429 with `Retry-After` | no |
| `revoke-tokens` | the issued tokens stop working, once | no |
| `slow` | the answer comes after `--seconds` | yes |
| `lost-answer` | the call is handled, then the client gets no usable answer | **yes** |

`lost-answer` waits longer than the client's timeout, or cuts the body short. Whether PHP's built-in server can cut
the connection cleanly is checked in the spike (section 12); if it cannot, waiting is enough.

In the suite, this shows on demand Fluxx waiting until `Retry-After`, Signalbox grouping a problem, and Flagman
alerting on it.

## 9. Screens

Served by Testtrack under `/_testtrack`, with switchyard-ui, without switchyard-kit: no login, no suite bar.

| Screen | Shows | Actions |
|---|---|---|
| **Data** (mockup 1) | the records of each resource; one record's fields, and its history | add, edit, delete, seed, reset |
| **Compare** (mockup 2) | what changed since a snapshot, field by field, with the call that did it | snapshot, restore |
| Calls | requests and answers, the records each touched, the calls not simulated | copy as cURL |
| Faults | the active faults and what is left of them | start, stop |

Data and Compare are validated on the mockup before they are built; Calls and Faults get theirs afterwards. An edit
from the screens goes through the same checks as a call, unless "skip the API's checks" is ticked, to prepare a
broken state.

## 10. In PHPUnit

The engine turns a request into a response, so tests need no server: the helper gives an `HttpClientInterface` that
calls it directly, on a database in memory, new for each test.

```php
public function testImportingTwiceChangesNothing(): void
{
    $hubspot = Testtrack::inMemory(new HubSpotApi())->seed('customers');
    $import = new ContactImport($hubspot->client());

    $import->run();
    $after = $hubspot->snapshot();
    $import->run();

    self::assertTrue($hubspot->diff($after)->isEmpty());
}

public function testALostAnswerDoesNotDuplicateTheContact(): void
{
    $hubspot = Testtrack::inMemory(new HubSpotApi());
    $hubspot->fail(Fault::lostAnswer(), on: 'POST /crm/v3/objects/contacts');

    (new ContactImport($hubspot->client()))->run();

    self::assertCount(1, $hubspot->records('contacts'));
}
```

`slow` and `lost-answer` throw Symfony's `TimeoutException` at once instead of waiting. A call that is not simulated
fails the test with its message.

## 11. Staying faithful

A mock that drifts from the real API reassures wrongly. Each shared definition ships scenarios (create, create again,
read, search) that run against the definition in CI, and against a real test account by hand or on a schedule, when
its credentials are set. They compare statuses and the shape of bodies, not ids or dates. A scenario only deletes
what it created.

An in-house API without a sandbox cannot be checked like this: its definition says in its docblock what it was
written from (documentation, recorded answers) and when.

## 12. Building it

1. **Mockup** validated (Data, Compare): done, 2026-12-03.
2. **Spike**: server, storage, faults and Loopline: done, 2026-12-03 (section 14).
3. Seeds, snapshot, diff, restore, the screens, the PHPUnit helper.
4. **The demo**: Testtrack in place of `FakeCrm`, then of the other two fakes.

**When to stop**: if a definition needs more than about 300 lines for a project's usual calls, the engine does too little
or the idea does not hold.

## 13. Decisions

1. (2026-12-03) The name is Testtrack. It is also the former name of a commercial issue tracker, which does not matter
   for a development tool of our own.
2. (2026-12-03) It runs in its own process (section 4), not as a bundle inside the application it is testing.
3. (2026-12-03) The Data and Compare screens are built as drawn in the mockup.

4. (2026-12-03) The package is finished and integrated in the demo first. No client project is part of this work; the
   HubSpot definition of section 5.1 is an illustration.

Still open: whether snapshots stay in `var/` only, with named seeds in Git for what a team shares (proposed).

## 14. Results of the spike (2026-12-03)

Repository `testtrack`, local for now: the server, the storage, the journal, client credentials, the faults and
Loopline (81 lines with its format). Tested over HTTP, then with Signalbox's real client.

- Both addresses work, host name and path prefix.
- 200 calls sent in parallel on 8 workers are all kept. Writing transactions start with `BEGIN IMMEDIATE`.
- `lost-answer` works with PHP's built-in server: it announces a longer body than it sends. The client gets the status,
  then a transport error; the record is saved. A slow call does not block the others.
- Signalbox replays once after `revoke-tokens`, and tells a 400, a 503, a 429 and an HTML page in its own words.
- Signalbox words a lost answer as "could not be reached … (201)", although the partner was reached and may have saved:
  its message should say so.
- The class is named `Collection`: `resource` is a type name in PHP.
- A handler gets `(Request, Database, array $parameters)`; injecting named arguments, as in section 5.1, was not needed.

## 15. Built (2026-12-03)

Seeds, snapshots, comparison, restoration, the four screens and the PHPUnit helper (`Testing\SimulatedApi`, named
`Testtrack::inMemory()` in section 10). Calls and Faults were built without a mockup, with the same components.

In the demo, Testtrack plays Loopline (`demo/src/Simulated`), in its own service. `docker/testtrack.sh` asks for a fault
every 4 minutes, so the demo still shows problems. A contact sent again is updated: Loopline knows it by its email.

The other two fakes stay for now:

- `FakeWholesalePortal` writes the stock the demo's own wholesale API reads, in the shop's database: it is part of the
  application, not only a partner;
- `FakeMailcrest` refuses a page when `demo:launch` says so, through the shop's database: it would become a fault.

Left to do: the repository on GitHub, so that the demo no longer installs it from a clone next to this one (`path`
repository and mount in `compose.yaml`); its CI, `CHANGELOG.md` and `AGENTS.md`; a first release; its line in the
`AGENTS.md` of this repository.

## 16. On trial: a product of the suite, for development

Not decided. On its own branches: `feature/suite-product` (testtrack) and `feature/demo-testtrack-product` (here).

- An optional bundle, `Testtrack\Bridge\TesttrackBundle`, adds Testtrack to the launcher and shows its screens under
  `/switchyard/testtrack`, in the suite's shell. The simulated APIs stay in their own process.
- The bundle asks Testtrack for each page's content over HTTP (header `Testtrack-Embed`) and draws the shell around it:
  one set of templates for both, and the menu's counters come with the page.
- It refuses the `prod` environment. The demo therefore runs with `DEMO_ENV=demo`.
- A "devmode" badge follows its name in the launcher and in its menu: the bundle's product implements switchyard-kit's
  `DevelopmentProductInterface` (kit branch `feature/development-products`, to be released as 1.8.0).
- Viewers read; changing the data takes `ROLE_TESTTRACK_OPERATOR` or `ROLE_SWITCHYARD_ADMIN`.

If it is kept, still to do: the screens in French; a "simulated" badge on Signalbox's partners; a link from a send to the
call Testtrack received, by its `X-Request-Id`; what a Fluxx run changed at the partner. The last one needs thought: the
contracts ask a section provider for no remote call, and this one would make one.
