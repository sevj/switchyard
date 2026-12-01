# Activity of the links that start a workflow — design note

Status: decided and built, 2026-12-01: switchyard-kit 1.7, Fluxx 2.4, Tollbooth 1.7.

**Decision (the user, 2026-12-01): the widest across products.** The registry adds up what one product reports for a
link and takes the widest of the products' counts across them (the latest times of both). Fluxx reports `starts`
from its runs' causes, except the runs Headway scheduled (counted by Headway on its `schedules` link) and the runs
another run started; Tollbooth resolves `tollbooth:reception:<id>` to its source and `tollbooth:call:<id>` to its
API.

## The problem

A Tollbooth source handled by a host handler that starts a Fluxx run itself (the Sipperec connector's `hubspot`
source: its handler calls `FluxxEngine::run()` for the INSEE enrichment) declares its link with a `#[Link]`:
`tollbooth:source:hubspot → fluxx:workflow:insee_organisation_webhook` (`starts`). That link stays **quiet** on the
links screen forever, whatever goes through it:

- Tollbooth reports a `starts` activity only for a source configured with `workflow:` (`TollboothLinks::sourceActivity`),
  the only case where it starts the run itself and knows it;
- Fluxx reports no link activity at all (`FluxxLinks` declares links and resolves `fluxx:run`/`fluxx:step` causes,
  but is not a `LinkActivityProviderInterface`).

The run knows what started it: its `cause` (`tollbooth:reception:<id>` for the connector's handler, and for runs
Tollbooth starts itself).

## The pieces

1. **Fluxx reports `starts` activity from its runs**: per workflow and cause, the runs created in the window, those
   that failed, the last ones. The activity's origin is the cause end (`tollbooth:reception:<id>`); the kit's
   registry turns it into the declared end through the cause resolvers, as it does for Signalbox calls caused by
   `fluxx:run:<id>`.
2. **Tollbooth resolves its receptions as causes**: `tollbooth:reception:<id>` → `tollbooth:source:<name>`
   (`LinkCauseResolverInterface`), as Fluxx resolves its runs.
3. **No double count**: the registry adds up the activities reported for one link. For a `workflow:` source, Tollbooth
   (from its receptions) and Fluxx (from its runs) would both report the same traffic. Options:
   - the registry adds up within a product and takes the largest across products (two products observing the same
     traffic), a kit change;
   - Tollbooth stops reporting `starts` and keeps only what Fluxx cannot see (a reception that failed before any run
     started), reported as a failure on the same link;
   - Fluxx skips the runs whose cause a product already reports, which couples it to Tollbooth.

## Cost to keep in mind

Each run has its own cause, so the registry resolves one cause per run of the window (one lookup each), as it already
does for Signalbox calls. Fine at the connector's volume (a few hundred webhooks a day); to measure before calling it
done for busier hosts, and possibly to batch in the resolver interface.
