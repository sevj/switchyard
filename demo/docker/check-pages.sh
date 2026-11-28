#!/bin/sh
# Logs in and requests every back-office page of both products, then prints the status of each.
# Run from demo/: sh docker/check-pages.sh (needs curl, and the demo running on localhost:8090).
set -u
BASE=${BASE:-http://localhost:8090}
JAR=$(mktemp)
FAILED=0

psql() { docker compose exec -T postgres psql -U demo -d switchyard -At -c "$1"; }

token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/fluxx/login" | sed -n 's/.*name="_csrf_token" value="\([^"]*\)".*/\1/p')
curl -s -o /dev/null -c "$JAR" -b "$JAR" --data-urlencode "_username=admin@demo.test" --data-urlencode "_password=switchyard" --data-urlencode "_csrf_token=$token" "$BASE/fluxx/login"

check() {
    status=$(curl -s -o /dev/null -w '%{http_code}' -c "$JAR" -b "$JAR" "$BASE$1")
    if [ "$status" != "200" ]; then FAILED=$((FAILED + 1)); fi
    echo "$status $1"
}

check /
for path in /fluxx/workflow /fluxx/runs /fluxx/runs/poll /fluxx/runs/active /fluxx/runs/active/poll \
    /fluxx/statistics "/fluxx/statistics?range=week" "/fluxx/statistics?workflow=catalog_sync&range=year" \
    /fluxx/runtime /fluxx/runtime/snapshot /fluxx/health /fluxx/users /fluxx/users/new /fluxx/users/1/edit \
    "/fluxx/configuration?tab=runtime" "/fluxx/configuration?tab=daily_recap" \
    /fluxx/assets/workflow-index.css /fluxx/assets/logo.png /fluxx/assets/favicon.png /fluxx/assets/scripts/run-catalog.js; do
    check "$path"
done

for workflow in $(psql "SELECT DISTINCT workflow_name FROM fluxx_workflow_run ORDER BY 1"); do
    check "/fluxx/workflow/$workflow"
    for tab in steps executions statistics; do check "/fluxx/workflow/$workflow/tab/$tab"; done
    for run in $(psql "SELECT run_id FROM fluxx_workflow_run WHERE workflow_name = '$workflow' ORDER BY created_at DESC LIMIT 2"); do
        check "/fluxx/workflow/$workflow/run/$run"
        check "/fluxx/workflow/$workflow/run/$run?tab=report"
        for step in $(psql "SELECT DISTINCT s.step_name FROM fluxx_workflow_step_run s JOIN fluxx_workflow_run r ON r.id = s.workflow_run_id WHERE r.run_id = '$run' LIMIT 4"); do
            check "/fluxx/workflow/$workflow/run/$run/step/$step"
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

rm -f "$JAR"
echo "$FAILED page(s) did not answer as expected."
[ "$FAILED" = 0 ]
