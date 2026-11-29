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

# Headway starts the demo workflows, as a host would schedule them ("create or change": safe to rerun).
php bin/console headway:schedule catalog_sync_2min fluxx.workflow.catalog_sync "2 minutes" -q
php bin/console headway:schedule contacts_export_4min fluxx.workflow.failing_pages "4 minutes" -q
php bin/console headway:schedule media_import_7min fluxx.workflow.snowball "7 minutes" -q
# Fluxx reads the price lists Tollbooth received (source "pull: true") in batches.
php bin/console headway:schedule price_lists_10min fluxx.workflow.price_lists_import "10 minutes" -q
# Signalbox: calls to the fake CRM every 2 minutes, so the outbound log and its problems fill up.
php bin/console headway:schedule crm_calls_2min app.command.demo:crm-calls "2 minutes" -q
# Signalbox: an order file dropped at the fake carrier every 5 minutes.
php bin/console headway:schedule carrier_drop_5min app.command.demo:carrier-drop "5 minutes" -q

# One key stored in the database, so the dashboard's rotate and revoke actions have something to act on.
if php bin/console dbal:run-sql "SELECT 1 FROM tollbooth_api_key WHERE name = 'reporting-tool'" | grep -q 'empty result set'; then
    php bin/console tollbooth:api-key:generate reporting-tool --plan=pro --store -q
fi

# Flagman: its tables, then two rules to start with ("--if-missing": safe to rerun). Headway runs its
# evaluation every minute through the recurring task contract.
php bin/console flagman:setup -q
php bin/console signalbox:setup -q
# Tollbooth inbound: its tables, then the supplier's bucket the fake partners write to. Headway polls the
# sources through the recurring task contract.
php bin/console tollbooth:inbound:setup -q
php bin/console switchyard:partner:setup -q
php bin/console demo:partners --setup -q
php bin/console flagman:rule:create switchyard.health.check "Suite health" --severity=critical --role=suite_admin --filter=status=critical --if-missing -q
php bin/console flagman:rule:create fluxx.run.failed "Workflow failures" --role=fluxx:operator --if-missing -q
