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
    token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/switchyard/fluxx/login" | sed -n 's/.*name="_csrf_token" value="\([^"]*\)".*/\1/p')
    curl -s -o /dev/null -c "$JAR" -b "$JAR" --data-urlencode "_username=$1" --data-urlencode "_password=switchyard" --data-urlencode "_csrf_token=$token" "$BASE/switchyard/fluxx/login"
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
    /switchyard/fluxx/runtime /switchyard/fluxx/runtime/snapshot /switchyard/fluxx/health /switchyard/fluxx/users /switchyard/fluxx/users/new /switchyard/fluxx/users/1/edit \
    "/switchyard/fluxx/configuration?tab=runtime" "/switchyard/fluxx/configuration?tab=daily_recap" \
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
# The old home redirects straight to the first group's map, with a temporary redirect.
redirect /_tollbooth /switchyard/tollbooth/catalog/map 302
redirect /_tollbooth/endpoints/catalog /switchyard/tollbooth/catalog/endpoints
redirect /_tollbooth/status/partner /switchyard/tollbooth/partner/health
redirect '/_tollbooth/requests/catalog?status=4xx' '/switchyard/tollbooth/catalog/requests?status=4xx'
redirect /fluxx/workflow /switchyard/fluxx/workflows
redirect /fluxx/workflow/catalog_sync /switchyard/fluxx/workflows/catalog_sync
redirect '/fluxx/runs?status=failed&page=2' '/switchyard/fluxx/runs?page=2&status=failed'  # the query string is kept, normalised

# A Fluxx viewer reaches Fluxx, without its admin screens, and not Tollbooth.
expect() {
    status=$(curl -s -o /dev/null -w '%{http_code}' -c "$JAR" -b "$JAR" "$BASE$2")
    if [ "$status" != "$1" ]; then FAILED=$((FAILED + 1)); fi
    echo "$status $2 (viewer, expected $1)"
}
login viewer@demo.test
expect 200 /switchyard/fluxx/workflows
expect 200 /switchyard/fluxx/runs
expect 403 /switchyard/fluxx/runtime
expect 403 /switchyard/fluxx/users
expect 403 /switchyard/tollbooth/catalog/map
links=$(curl -s -c "$JAR" -b "$JAR" "$BASE/switchyard/fluxx/workflows" | grep -o '<a href="[^"]*" role="menuitem"' | sed 's/<a href="\([^"]*\)".*/\1/' | tr '\n' ' ')
if [ "$links" != "/switchyard/fluxx " ]; then FAILED=$((FAILED + 1)); fi
echo "launcher for the viewer: $links(expected /switchyard/fluxx only)"

rm -f "$JAR"
echo "$FAILED page(s) did not answer as expected."
[ "$FAILED" = 0 ]
