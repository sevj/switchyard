---
name: flagman
description: Alert people about what goes wrong in a Symfony application with Flagman (sevj/flagman) - failed or stuck Fluxx runs, failed or missed Headway jobs, API error rates in Tollbooth, partner failures in Signalbox, critical health checks, or the application's own events and conditions. Use it whenever the task is to get notified (email, Slack, Teams, a webhook) when something fails, to create or tune alert rules, thresholds, recipients or silences, to make the application emit its own alerts, or to find out why an alert did or did not fire - even if Flagman is not named, as long as composer.json requires sevj/flagman. For installing Flagman itself (routes, security, evaluation schedule), read the switchyard skill.
---

# Flagman

Flagman turns what the Switchyard products and the application report into alerts sent to people. Products report **signals**; **rules** (stored in the database, edited on `/switchyard/flagman/rules`) decide which signals become an alert, how serious, and who is told; an **alert** groups the occurrences of one problem, can be acknowledged and silenced, and resolves itself when the problem is gone.

Installing it is in the `switchyard` skill: the routes, the firewall (keep `^/switchyard/flagman/acknowledge/` public: the signed link in alert mails), Symfony Mailer, `framework.router.default_uri` for the links, and `flagman:evaluate` every minute (Headway runs it by itself). This skill is about rules, channels and signals.

**Nothing is alerted until a rule exists.** A fresh install sends nothing, whatever fails.

## Signals: events and states

| Kind | What it is | Example | A rule says |
| --- | --- | --- | --- |
| event | something that happened, once | a run failed | "N events in M minutes" (`--count`, `--window`) |
| state | a condition true right now, asked about every minute | no live worker; an error rate of 12 % | "true for M minutes" (`--duration`), "above X" (`--threshold`, for a measure) |

The alert types the products declare (the rules screen lists them with their filters and suggests rules):

| Type | Kind | From |
| --- | --- | --- |
| `fluxx.run.failed`, `fluxx.run.partially_failed` | event | Fluxx, filterable by workflow and trigger |
| `fluxx.run.stuck`, `fluxx.worker.none` | state | Fluxx |
| `headway.job.failed`, `headway.job.missed`, `headway.job.too_long` | event | Headway |
| `tollbooth.api.errors` (%), `tollbooth.api.latency` (ms), `tollbooth.api.quota` | state with a measure | Tollbooth, by API and endpoint, or by consumer |
| `signalbox.problem.opened` | event | Signalbox, by partner and category |
| `signalbox.partner.failure_rate` (%), `signalbox.partner.credentials` | state | Signalbox, by partner |
| `switchyard.health.check` | state | any product's critical health check, with no code |
| `switchyard.link.undeclared` | state | traffic between products nobody declared |

Read the exact list of an installation from the rules screen; a product adds its types only when installed.

## Rules

Create them on the screen, or from a script (deploy, fixtures):

```
bin/console flagman:rule:create fluxx.run.failed "Failed imports" \
    --filter workflow=catalog_import --role fluxx:operator --channel ops_slack --if-missing
bin/console flagman:rule:create tollbooth.api.errors "API errors" \
    --threshold 5 --duration 10 --severity critical --role suite_admin --if-missing
bin/console flagman:rule:create headway.job.missed "Missed jobs" --role headway:operator --email oncall@acme.test --if-missing
```

- **Recipients**: roles (`suite_admin`, `<product>:viewer`, `<product>:operator`: the users who have that access), free addresses (`--email`), configured channels (`--channel`). Combine them.
- **Severity**: `info`, `warning`, `critical`; the type suggests one. A user's preferences (on `/switchyard/me/notifications`: minimum severity, muted products) never hold back a critical alert.
- **Grouping**: one alert per subject by default, the subject being what the type reports on (for `fluxx.run.failed`, the workflow; for `tollbooth.api.errors`, the endpoint). Further occurrences join the open alert (its `occurrences` count) without sending again: people get one notification per episode, not per failure. `--grouped` makes one alert for the whole rule.
- **Resolution**: an event alert resolves itself after `--window` minutes without a new event (60 by default), a state alert as soon as the state is gone; `notify_resolved` on the rule tells the recipients. A short `--window` makes a new alert, and a new notification, for each failure after a quiet spell.
- `--if-missing` makes the command safe to run at every deploy.

Choose thresholds that mean someone must act: an alert people learn to ignore is worse than none. Prefer a `--duration` on states (a 10-minute error rate, not one bad minute) and `--count` on events that happen in bursts.

## Channels

Email goes through Symfony Mailer to the recipients' addresses. Chat and webhooks are declared in configuration, their secrets in the environment:

```yaml
flagman:
    sender: 'alerts@acme.test'
    channels:
        ops_slack: '%env(FLAGMAN_SLACK_DSN)%'     # slack://TOKEN@default?channel=alerts   (symfony/slack-notifier)
        ops_teams: '%env(FLAGMAN_TEAMS_DSN)%'     # microsoftteams://…                     (symfony/microsoft-teams-notifier)
        pager: '%env(FLAGMAN_PAGER_URL)%'          # https://…: a JSON POST                 (symfony/http-client)
```

Test each one before relying on it: `bin/console flagman:channel:test ops_slack`, `bin/console flagman:channel:test email:you@acme.test`. A failed send is tried again 1, 5 and 15 minutes later by `flagman:evaluate`, then recorded as failed; the channels page and the suite health show a channel whose sends fail.

## The application's own signals

The application reports through switchyard-contracts' `Signal` interfaces, never through Flagman's classes: the code keeps working if Flagman is removed. Services implementing the interfaces are picked up by autoconfiguration.

Describe what it can report, so the rules screen offers it:

```php
use Switchyard\Contracts\Signal\{AlertAttribute, AlertType, AlertTypeProviderInterface, Measure, Severity, SignalKind};

final class BillingAlertTypes implements AlertTypeProviderInterface
{
    public function alertTypes(): array
    {
        return [
            new AlertType('app.invoice.rejected', SignalKind::Event, 'Invoice rejected by the tax portal', 'messages',
                [new AlertAttribute('country', 'Country')], suggestedSeverity: Severity::Warning),
            new AlertType('app.invoices.backlog', SignalKind::State, 'Invoices waiting to be sent', 'messages',
                measure: new Measure('invoices', true, 100.0)),
        ];
    }
}
```

The id is `<prefix>.<object>.<what>`, stable (rules point at it); the label is a translation key of the given domain, or plain text.

An event: dispatch it on the event dispatcher where it happens.

```php
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Signal\SignalEvent;

$this->dispatcher->dispatch(new SignalEvent(
    'app.invoice.rejected',
    new ObjectReference('app', 'invoice', (string) $invoice->id),   // what it is about: groups the alert
    sprintf('Invoice %s rejected: %s', $invoice->number, $reason),
    ['country' => $invoice->country],                               // what rules filter on
));
```

A state: implement `SignalStateProviderInterface::states()`, asked about once a minute by `flagman:evaluate`; yield a `SignalState` for each subject in the condition (with `value:` for a measure), nothing when all is well. Keep it cheap: it runs every minute.

Route `Flagman\Evaluation\EvaluateSignal` to an async Messenger transport when events are dispatched from requests, so a request never waits for the rules and the sending.

## Check that an alert works

1. The rule exists: `/switchyard/flagman/rules`.
2. The channel works: `flagman:channel:test`.
3. Trigger the condition for real (fail a run, stop a worker), then `bin/console flagman:evaluate` and look at `/switchyard/flagman/alerts`: the alert, its timeline, its deliveries.

For a Fluxx workflow scheduled by Headway, alert on `fluxx.run.failed` (it names the workflow and the run's error) rather than `headway.job.failed`: the Headway execution of a workflow target fails along with the run but carries no error of its own, and both rules would open two alerts for one problem.

When an expected alert did not come: no rule, or its filter does not match the signal's attributes; a silence covers it; the recipient's preferences hold back a non-critical alert; the channel's sends fail (channels page); for a state, `flagman:evaluate` does not run (no Headway, no cron), or the `--duration` has not elapsed yet.

## Operating alerts

Acknowledge an alert (someone is on it; it stays open, with a note) or resolve it on its page; silence a rule or an alert for a planned intervention instead of deleting the rule. Resolved alerts are kept `flagman.retention` days (`flagman:prune` runs nightly through Headway). Permissions: `ROLE_FLAGMAN_VIEWER` reads, `ROLE_FLAGMAN_OPERATOR` acknowledges, resolves and silences, `ROLE_SWITCHYARD_ADMIN` edits rules.
