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
php bin/console demo:setup

# One key stored in the database, so the dashboard's rotate and revoke actions have something to act on.
if php bin/console dbal:run-sql "SELECT 1 FROM tollbooth_api_key WHERE name = 'reporting-tool'" | grep -q 'empty result set'; then
    php bin/console tollbooth:api-key:generate reporting-tool --plan=pro --store -q
fi
