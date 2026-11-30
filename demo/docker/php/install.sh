#!/bin/sh
# Installs the demo's dependencies, then prepares the database. Run by the "init" service on every
# `docker compose up`: both steps do nothing when there is nothing to do.
set -e

# Fluxx and Tollbooth come from their GitHub repositories over SSH. The host's ~/.ssh is mounted
# read-only at /ssh; ssh refuses keys readable by others, so they are copied with strict modes.
if [ -d /ssh ]; then
    mkdir -p /root/.ssh
    cp /ssh/id_* /root/.ssh/ 2>/dev/null || true
    chmod 700 /root/.ssh
    chmod 600 /root/.ssh/id_* 2>/dev/null || true
    ssh-keyscan -t ed25519,rsa github.com >> /root/.ssh/known_hosts 2>/dev/null
fi

if [ ! -f vendor/autoload.php ] || [ composer.json -nt vendor/autoload.php ] || [ composer.lock -nt vendor/autoload.php ]; then
    composer install --no-interaction --no-progress --prefer-dist
fi

php bin/console cache:clear --no-warmup -q
php bin/console tollbooth:api-key:setup -q
php bin/console tollbooth:plan:setup -q
php bin/console headway:setup -q
php bin/console demo:setup

# Headway runs Ember Roastery's timetable, as a host would schedule it ("create or change": safe to rerun).
# Each job is named after what it runs.
php bin/console headway:schedule wholesale_stock_sync fluxx.workflow.wholesale_stock_sync "2 minutes" -q
php bin/console headway:schedule newsletter_export fluxx.workflow.newsletter_export "4 minutes" -q
php bin/console headway:schedule green_lots_import fluxx.workflow.green_lots_import "7 minutes" -q
# Fluxx reads the green coffee offers Tollbooth received by mail (source "pull: true") in batches.
php bin/console headway:schedule green_offers_import fluxx.workflow.green_offers_import "10 minutes" -q
# Signalbox: the new customers go to Loopline, the CRM, every 2 minutes.
php bin/console headway:schedule crm_sync app.command.demo:crm-sync "2 minutes" -q
# Signalbox: the last orders go to Parcelway as a shipment file every 5 minutes.
php bin/console headway:schedule shipments app.command.demo:shipments "5 minutes" -q

# One key stored in the database, so the dashboard's rotate and revoke actions have something to act on.
if php bin/console dbal:run-sql "SELECT 1 FROM tollbooth_api_key WHERE name = 'reporting-tool'" | grep -q 'empty result set'; then
    php bin/console tollbooth:api-key:generate reporting-tool --plan=pro --store -q
fi

# Flagman: its tables, then three rules to start with ("--if-missing": safe to rerun). Headway runs its
# evaluation every minute through the recurring task contract.
php bin/console flagman:setup -q
php bin/console signalbox:setup -q
# Tollbooth inbound: its tables, then Northdock's bucket the fake warehouse writes to. Headway polls the
# sources through the recurring task contract.
php bin/console tollbooth:inbound:setup -q
php bin/console switchyard:partner:setup -q
php bin/console demo:partners --setup -q
php bin/console flagman:rule:create switchyard.health.check "Suite health" --severity=critical --role=suite_admin --filter=status=critical --if-missing -q
php bin/console flagman:rule:create fluxx.run.failed "Workflow failures" --role=fluxx:operator --if-missing -q
php bin/console flagman:rule:create tollbooth.inbound.failed "Paynest events not handled" --role=tollbooth:operator --filter=source=payments --if-missing -q
