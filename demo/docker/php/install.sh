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
# Every product's tables at once, converted to the suite's column types when they come from an older version.
php bin/console switchyard:setup -q
php bin/console demo:setup
# The coding agent skills of the installed packages, in .claude/skills.
php bin/console switchyard:skills:install -q

# Ember Roastery's timetable is declared in DemoKernel (headway.schedule). A demo installed before that
# created the same jobs from the console: remove them, or each would run twice.
for job in wholesale_stock_sync newsletter_export green_lots_import green_offers_import crm_sync shipments; do
    php bin/console headway:unschedule "$job" -q 2>/dev/null || true
done

# One key stored in the database, so the dashboard's rotate and revoke actions have something to act on.
if php bin/console dbal:run-sql "SELECT 1 FROM tollbooth_api_key WHERE name = 'reporting-tool'" | grep -q 'empty result set'; then
    php bin/console tollbooth:api-key:generate reporting-tool --api=shop --plan=pro --store -q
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
