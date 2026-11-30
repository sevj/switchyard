# Making the Switchyard products work together

Products never depend on each other. They meet through `sevj/switchyard-contracts` (interfaces both sides implement) and through the kit (the back office, the partners, the health). So most of the wiring below happens by itself once both products are installed with the contracts; the *Configure* column says what is left to you, *Check* how to see that it works.

Install `sevj/switchyard-contracts` when the products you have do not bring it (Headway, Flagman and Signalbox require it; Fluxx and Tollbooth only suggest it).

## Contents

- Headway with any product: maintenance tasks, scheduling
- Fluxx and Tollbooth
- Fluxx and Signalbox
- Signalbox and Tollbooth
- Flagman with any product
- Partners across products
- The links between products (yard plan)

## Headway with any product

**Maintenance tasks, automatic.** Each product hands its recurring tasks to Headway, which runs, records and watches them. Do not cron them as well: they would run twice.

| Product | Tasks Headway runs |
| --- | --- |
| Fluxx | `fluxx:runtime:self-heal` every 5 minutes; `fluxx:prune:runs`, `fluxx:prune:payloads` nightly; `fluxx:observer:push` when an Observer is configured |
| Tollbooth | `tollbooth:inbound:poll <source>` for each polled source, at its `poll_every`; `tollbooth:inbound:prune` nightly |
| Signalbox | `signalbox:maintain` every 5 minutes |
| Flagman | `flagman:evaluate` every minute; `flagman:prune` nightly |

Turn one off or change its schedule under `headway.product_tasks`. Check: `bin/console headway:list` lists them, and `/switchyard/headway` shows their last runs.

**Scheduling what a product exposes.** `bin/console headway:targets` lists what can be scheduled: every Fluxx workflow (`fluxx.workflow.<code>`), and every application command marked `#[Headway\Attribute\AsSchedulableCommand]` (`app.command.<command name>`). Schedule one in configuration (read-only on the screens):

```yaml
headway:
    schedule:
        catalog_sync:
            target: fluxx.workflow.catalog_sync
            schedule: '10 minutes'           # or a cron expression
            parameters: { channel: shop }    # the target's parameters, when it has some
            overlap: skip                    # skip, wait or allow a run while the last one is going
```

or from the command line (editable on the screens): `bin/console headway:schedule catalog_sync fluxx.workflow.catalog_sync "10 minutes" --param=channel=shop`. A Headway execution that started a Fluxx run lasts until the run ends and takes its outcome; the run's page shows the execution that started it.

## Fluxx and Tollbooth

**An API call that starts a workflow** is linked to its run with nothing to configure (Tollbooth monitoring on): the call's detail lists the runs it started, the run shows the call as its cause.

**A partner's file, mail or webhook that starts a workflow.** Two ways, chosen per inbound source:

- One run per reception: `workflow: <code>` on the source instead of a `handler`. The run has the reception as its cause.

  ```yaml
  tollbooth:
      inbound:
          enabled: true
          sources:
              warehouse_stock:
                  channel: files
                  partner: warehouse
                  storage: app.warehouse_storage    # a Flysystem filesystem service
                  path: /stock
                  pattern: 'stock-*.json'
                  poll_every: '2 minutes'
                  workflow: warehouse_stock_import
  ```

- In batches: `pull: true` on the source, and a workflow that reads it with `Fluxx\Switchyard\Inbound\InboundReceptions::read('<source>', limit: 100, lease: '1 hour')` in its read step. Nothing reads a pull source by itself: schedule that workflow (Headway). The `fluxx` skill shows the step.

Check: the reception's page in Tollbooth links to the run; `/switchyard/fluxx` shows the run with its cause.

## Fluxx and Signalbox

A workflow step that calls a partner through a Signalbox client (`HttpClientInterface $crmClient`):

- The send log records the step as the cause of each call.
- A partner quota reached (Signalbox `limits`, or the partner's own 429 or `Retry-After`) makes the step **wait** until the time it says, without counting a retry: the run shows as waiting, not failed.
- A partner refusing the content (a business failure) stops the step's retries at once; a network or server failure lets Fluxx's retry policy try again.

Nothing to configure beyond the partner in `signalbox.partners`. Check: `/switchyard/signalbox` lists the calls with their step, and a run held by a quota shows as waiting in Fluxx.

## Signalbox and Tollbooth

**Answers that come later.** A partner acknowledges a file Signalbox dropped with a file or a webhook Tollbooth receives: declare on the inbound source how to find which send it answers, and Signalbox attaches the outcome (delivered, rejected) to that send.

```yaml
tollbooth:
    inbound:
        sources:
            carrier_acks:
                channel: files
                partner: carrier
                storage: app.carrier_storage
                path: /inbox
                pattern: 'ack-*.csv'
                handler: App\Inbound\CarrierAckHandler
                outcomes:
                    reference: '/^ack-(?<reference>.+)$/'     # the file name gives the reference of the send
                    reader: App\Inbound\CarrierAckReader      # one outcome per line, if the file holds several
signalbox:
    files:
        carrier:
            storage: app.carrier_storage
            answer_within: '15 minutes'                       # a drop without answer by then is flagged
```

Check: a send's page in Signalbox shows the outcome; the partner page shows both products' sections.

## Flagman with any product

- Every product reports what can go wrong (Fluxx: a run failed or partly failed, no live worker; Tollbooth: an endpoint's error rate; and so on). The rules screen (`/switchyard/flagman/rules`) suggests rules for the installed products; nothing is alerted until a rule exists.
- Every product's health checks are a source too: a critical check of any product can alert, with no code.
- Create a rule from a script: `bin/console flagman:rule:create <alert type> <name> --role suite_admin --if-missing` (recipients by access: `suite_admin`, `<product>:viewer`, `<product>:operator`; `flagman:rule:create --help` lists the filters, windows and thresholds).
- An application emits its own signals through switchyard-contracts' `Signal` interfaces: dispatch a `SignalEvent`, or implement `SignalStateProviderInterface` for a condition to ask every minute, and `AlertTypeProviderInterface` to describe what it emits.

Check: `bin/console flagman:channel:test email:you@example.com`, then trigger the condition and watch `/switchyard/flagman/alerts`.

## Partners across products

A partner has one key in the whole suite. Declare it once under `switchyard.partners` (name, owner, contacts, links) and use the same key in each product: `partner:` on a Tollbooth inbound source, the partner's name (or `partner_key:`) in Signalbox. `/switchyard/partners/<key>` then shows what every product knows about it: API consumers, inbound sources, outbound calls, problems.

## The links between products (yard plan)

The products declare the links they use (a source that starts a workflow, a step that calls a partner…). `/switchyard/yard` draws them as a plan, with the blocked ones and the traffic nobody declared. The application declares its own systems the suite does not know under `switchyard.systems` (an ERP database, a shared folder), so they appear as stations. Check: `bin/console switchyard:links:check` lists the links and fails on a dead end (`--strict`: on undeclared traffic too).
