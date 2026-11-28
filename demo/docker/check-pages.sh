#!/bin/sh
# Logs in and requests every back-office page of both products, then prints the status of each.
# Run from demo/: sh docker/check-pages.sh (needs curl, and the demo running on localhost:8090).
set -u
BASE=${BASE:-http://localhost:8090}
JAR=$(mktemp)
FAILED=0

psql() { docker compose exec -T postgres psql -U demo -d switchyard -At -c "$1"; }

login() {
    : > "$JAR"
    token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/switchyard/login" | sed -n 's/.*name="_csrf_token" value="\([^"]*\)".*/\1/p')
    curl -s -o /dev/null -c "$JAR" -b "$JAR" --data-urlencode "_username=$1" --data-urlencode "_password=switchyard" --data-urlencode "_csrf_token=$token" "$BASE/switchyard/login"
}

login admin@demo.test

check() {
    status=$(curl -s -o /dev/null -w '%{http_code}' -c "$JAR" -b "$JAR" "$BASE$1")
    if [ "$status" != "200" ]; then FAILED=$((FAILED + 1)); fi
    echo "$status $1"
}

check /
for path in /switchyard/fluxx/workflows /switchyard/fluxx/runs /switchyard/fluxx/runs/poll /switchyard/fluxx/runs/active /switchyard/fluxx/runs/active/poll \
    /switchyard/fluxx/statistics "/switchyard/fluxx/statistics?range=week" "/switchyard/fluxx/statistics?workflow=catalog_sync&range=year" \
    /switchyard/fluxx/assets/workflow-index.css /switchyard/fluxx/assets/logo.png /switchyard/fluxx/assets/favicon.png /switchyard/fluxx/assets/scripts/run-catalog.js; do
    check "$path"
done

for workflow in $(psql "SELECT DISTINCT workflow_name FROM fluxx_workflow_run ORDER BY 1"); do
    check "/switchyard/fluxx/workflows/$workflow"
    for tab in steps executions statistics; do check "/switchyard/fluxx/workflows/$workflow/tab/$tab"; done
    for run in $(psql "SELECT run_id FROM fluxx_workflow_run WHERE workflow_name = '$workflow' ORDER BY created_at DESC LIMIT 2"); do
        check "/switchyard/fluxx/workflows/$workflow/runs/$run"
        check "/switchyard/fluxx/workflows/$workflow/runs/$run?tab=report"
        for step in $(psql "SELECT DISTINCT s.step_name FROM fluxx_workflow_step_run s JOIN fluxx_workflow_run r ON r.id = s.workflow_run_id WHERE r.run_id = '$run' LIMIT 4"); do
            check "/switchyard/fluxx/workflows/$workflow/runs/$run/steps/$step"
        done
    done
done

for group in catalog partner; do
    for screen in map endpoints requests consumers changes health configuration; do
        check "/switchyard/tollbooth/$group/$screen"
    done
    check "/_tollbooth/docs/$group"
done
for path in catalog/endpoints/list_products catalog/endpoints/create_order partner/endpoints/update_stock \
    catalog/consumers/webshop00001 partner/consumers/fluxxsync001 catalog/consumers/mobileapp001 catalog/models/ProductView; do
    check "/switchyard/tollbooth/$path"
done

# Old URLs answer a permanent redirect to the new ones for one minor version.
redirect() {
    answer=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -c "$JAR" -b "$JAR" "$BASE$1")
    if [ "$answer" != "${3:-301} $BASE$2" ]; then FAILED=$((FAILED + 1)); fi
    echo "$answer ← $1"
}
# The old home redirects to the new one, which sends on to the first group's map.
redirect /_tollbooth /switchyard/tollbooth
redirect /_tollbooth/endpoints/catalog /switchyard/tollbooth/catalog/endpoints
redirect /_tollbooth/status/partner /switchyard/tollbooth/partner/health
redirect '/_tollbooth/requests/catalog?status=4xx' '/switchyard/tollbooth/catalog/requests?status=4xx'
redirect /fluxx/workflow /switchyard/fluxx/workflows
redirect /fluxx/workflow/catalog_sync /switchyard/fluxx/workflows/catalog_sync
redirect '/fluxx/runs?status=failed&page=2' '/switchyard/fluxx/runs?page=2&status=failed'  # the query string is kept, normalised

expect() {
    status=$(curl -s -o /dev/null -w '%{http_code}' -c "$JAR" -b "$JAR" "$BASE$2")
    if [ "$status" != "$1" ]; then FAILED=$((FAILED + 1)); fi
    echo "$status $2 ($WHO, expected $1)"
}
WHO=admin

# The suite's own pages (switchyard-kit).
for path in /switchyard/users /switchyard/users/new "/switchyard/users?q=viewer" /switchyard/account; do
    check "$path"
done
for id in $(psql "SELECT id FROM switchyard_user ORDER BY id"); do
    check "/switchyard/users/$id"
    check "/switchyard/users/$id/delete"
done
redirect /switchyard/login /switchyard/fluxx 302  # logged in: the first product's home

# Fluxx's admin screens check ROLE_ADMIN, which a suite admin doesn't have: 403 until Fluxx's
# compatibility minor accepts ROLE_SWITCHYARD_ADMIN too. Then they go back to the 200 list above.
for path in /switchyard/fluxx/runtime /switchyard/fluxx/runtime/snapshot /switchyard/fluxx/health /switchyard/fluxx/users /switchyard/fluxx/users/new \
    "/switchyard/fluxx/configuration?tab=runtime" "/switchyard/fluxx/configuration?tab=daily_recap"; do
    expect 403 "$path"
done

# A Fluxx viewer reaches Fluxx, without its admin screens, and neither Tollbooth nor the users.
WHO=viewer
login viewer@demo.test
expect 200 /switchyard/fluxx/workflows
expect 200 /switchyard/fluxx/runs
expect 403 /switchyard/fluxx/runtime
expect 403 /switchyard/fluxx/users
expect 403 /switchyard/tollbooth/catalog/map
expect 403 /switchyard/users
expect 200 /switchyard/account
# The launcher's links only, not the user menu's.
links=$(curl -s -c "$JAR" -b "$JAR" "$BASE/switchyard/fluxx/workflows" | grep -o '<a href="[^"]*" role="menuitem"' | grep -Ev '/switchyard/(account|logout)"' | sed 's/<a href="\([^"]*\)".*/\1/' | tr '\n' ' ')
if [ "$links" != "/switchyard/fluxx " ]; then FAILED=$((FAILED + 1)); fi
echo "launcher for the viewer: $links(expected /switchyard/fluxx only)"

rm -f "$JAR"
echo "$FAILED page(s) did not answer as expected."
[ "$FAILED" = 0 ]
