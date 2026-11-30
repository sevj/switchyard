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
for path in /switchyard/fluxx /switchyard/fluxx/workflows /switchyard/fluxx/runs /switchyard/fluxx/runs/poll /switchyard/fluxx/runs/active /switchyard/fluxx/runs/active/poll \
    /switchyard/fluxx/statistics "/switchyard/fluxx/statistics?range=week" "/switchyard/fluxx/statistics?workflow=wholesale_stock_sync&range=year" \
    /switchyard/fluxx/assets/workflow-index.css /switchyard/fluxx/assets/logo.png /switchyard/fluxx/assets/favicon.svg /switchyard/fluxx/assets/scripts/run-catalog.js; do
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

# Headway: its screens, and one page per job.
for path in /switchyard/headway/ /switchyard/headway/jobs /switchyard/headway/today /switchyard/headway/executions /switchyard/headway/jobs/new; do
    check "$path"
done
for job in $(docker compose exec -T web php bin/console headway:list 2>/dev/null | grep -oE "(config|screen):[a-z0-9_]*"); do
    check "/switchyard/headway/jobs/$job"
done
# Flagman: its screens and My notifications.
for path in /switchyard/flagman/ /switchyard/flagman/alerts /switchyard/flagman/rules /switchyard/flagman/rules/new /switchyard/flagman/silences /switchyard/flagman/channels /switchyard/me/notifications; do
    check "$path"
done
# Flagman: each rule with its two tabs, and the last alerts.
for rule in $(psql "SELECT id FROM flagman_rule ORDER BY id LIMIT 4"); do check "/switchyard/flagman/rules/$rule"; check "/switchyard/flagman/rules/$rule/alerts"; done
for alert in $(psql "SELECT id FROM flagman_alert ORDER BY id DESC LIMIT 2"); do check "/switchyard/flagman/alerts/$alert"; done
# Signalbox: its screens, one problem and one send.
for path in /switchyard/signalbox/ /switchyard/signalbox/outbound /switchyard/signalbox/outbound/parcelway /switchyard/signalbox/partners /switchyard/signalbox/partners/loopline /switchyard/signalbox/callers /switchyard/signalbox/problems "/switchyard/signalbox/problems?state=resolved" /switchyard/signalbox/sends "/switchyard/signalbox/sends?result=failed&period=7d" /switchyard/signalbox/blocked "/switchyard/signalbox/sends?channel=mail" "/switchyard/signalbox/sends?channel=file"; do
    check "$path"
done
for problem in $(psql "SELECT id FROM signalbox_problem ORDER BY last_seen DESC LIMIT 2"); do check "/switchyard/signalbox/problems/$problem"; done
for send in $(psql "SELECT id FROM signalbox_send ORDER BY sent_at DESC LIMIT 2"); do check "/switchyard/signalbox/sends/$send"; done

# Tollbooth: the APIs, the screens of each API, then the screens that belong to no API.
check /switchyard/tollbooth
check /switchyard/tollbooth/apis
for group in shop wholesale; do
    for screen in map endpoints requests changes configuration; do
        check "/switchyard/tollbooth/apis/$group/$screen"
    done
    check "/switchyard/tollbooth/consumers?api=$group"
    check "/_tollbooth/docs/$group"
done
for screen in consumers configuration; do
    check "/switchyard/tollbooth/$screen"
done
# The suite's partner pages: the list, each partner, the edit form.
for path in partners partners/parcelway partners/northdock partners/verdant partners/paynest partners/loopline partners/mailcrest partners/cafes partners/parcelway/edit partners/new; do
    check "/switchyard/$path"
done
# Tollbooth inbound: the sources, each source, the log, and the last reception of each source.
for path in inbound inbound/receptions 'inbound/receptions?state=replay' inbound/sources/payments inbound/sources/carrier_acks inbound/sources/warehouse_stock inbound/sources/green_offers; do
    check "/switchyard/tollbooth/$path"
done
for reception in $(psql "SELECT DISTINCT ON (source) id FROM tollbooth_inbound_reception ORDER BY source, received_at DESC"); do
    check "/switchyard/tollbooth/inbound/receptions/$reception"
done
for path in apis/shop/endpoints/list_products apis/shop/endpoints/create_order apis/wholesale/endpoints/list_stock \
    consumers/webshop00001 consumers/cafeportal01 consumers/cafeportal02 consumers/roasteryerp2 consumers/mobileapp001 \
    "consumers?api=shop" "consumers?api=wholesale" consumers/keys/new apis/shop/models/ProductView; do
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
redirect /_tollbooth/endpoints/shop /switchyard/tollbooth/apis/shop/endpoints
redirect /_tollbooth/status/wholesale /switchyard/tollbooth/health  # which sends on to /switchyard#tollbooth
redirect '/_tollbooth/requests/shop?status=4xx' '/switchyard/tollbooth/apis/shop/requests?status=4xx'
# Tollbooth 0.32 put every screen under the API of a selector.
redirect /switchyard/tollbooth/shop/endpoints/list_products /switchyard/tollbooth/apis/shop/endpoints/list_products
redirect /switchyard/tollbooth/wholesale/consumers/cafeportal01 /switchyard/tollbooth/consumers/cafeportal01
redirect '/switchyard/tollbooth/shop/inbound/receptions?state=replay' '/switchyard/tollbooth/inbound/receptions?state=replay'
redirect /fluxx/workflow /switchyard/fluxx/workflows
redirect /fluxx/workflow/wholesale_stock_sync /switchyard/fluxx/workflows/wholesale_stock_sync
redirect '/fluxx/runs?status=failed&page=2' '/switchyard/fluxx/runs?page=2&status=failed'  # the query string is kept, normalised

expect() {
    status=$(curl -s -o /dev/null -w '%{http_code}' -c "$JAR" -b "$JAR" "$BASE$2")
    if [ "$status" != "$1" ]; then FAILED=$((FAILED + 1)); fi
    echo "$status $2 ($WHO, expected $1)"
}
WHO=admin

# The suite's own pages (switchyard-kit).
for path in /switchyard /switchyard/yard "/switchyard/yard?open=tollbooth" "/switchyard/yard?open=tollbooth,fluxx" "/switchyard/search?q=wholesale" "/switchyard/search?q=wholesale&format=json" \
    /switchyard/users /switchyard/users/new "/switchyard/users?q=viewer" /switchyard/account; do
    check "$path"
done
for id in $(psql "SELECT id FROM switchyard_user ORDER BY id"); do
    check "/switchyard/users/$id"
    check "/switchyard/users/$id/delete"
done
redirect /switchyard/login /switchyard 302  # logged in, with several products: the overview

# health.json is for monitoring tools: no login, a token; 503 only when a check is critical.
health=$(curl -s -o /dev/null -w "%{http_code}" "$BASE/switchyard/health.json")
if [ "$health" != 401 ]; then FAILED=$((FAILED + 1)); fi
echo "$health /switchyard/health.json (no token, expected 401)"
health=$(curl -s -o /dev/null -w "%{http_code}" -H "Authorization: Bearer demo-health-token" "$BASE/switchyard/health.json")
if [ "$health" != 200 ] && [ "$health" != 503 ]; then FAILED=$((FAILED + 1)); fi
echo "$health /switchyard/health.json (token, expected 200 or 503)"

# Fluxx's admin screens: a suite admin gets them (FLUXX_ADMIN).
for path in /switchyard/fluxx/runtime /switchyard/fluxx/runtime/snapshot \
    "/switchyard/fluxx/configuration?tab=runtime" "/switchyard/fluxx/configuration?tab=daily_recap"; do
    check "$path"
done

# Fluxx 2.1 hands its users over to the suite: its old user screens redirect to the suite's.
redirect /switchyard/fluxx/users /switchyard/users
redirect /switchyard/fluxx/users/new /switchyard/users

# The key and plan actions, on the pages that carry them. The stored key comes from install.sh.
KEY=$(psql "SELECT id FROM tollbooth_api_key WHERE name = 'reporting-tool'")
actions() {
    curl -s -c "$JAR" -b "$JAR" "$BASE/switchyard/tollbooth/consumers/$KEY" "$BASE/switchyard/tollbooth/consumers" "$BASE/switchyard/tollbooth/configuration" \
        | grep -Eo '(action|href)="[^"]*/(rotate|revoke|plan|keys/new|plans/new|delete)"' | sed 's/.*\///; s/"$//' | sort -u | tr '\n' ' '
}
buttons=$(actions)
if [ "$buttons" != "new plan revoke rotate " ]; then FAILED=$((FAILED + 1)); fi
echo "key and plan buttons for the admin: $buttons(expected new plan revoke rotate)"

# A viewer of Fluxx and Tollbooth reads both, without their admin screens and actions, and not the users.
WHO=viewer
login viewer@demo.test
expect 200 /switchyard/fluxx/workflows
expect 200 /switchyard/fluxx/runs
expect 403 /switchyard/fluxx/runtime
redirect /switchyard/fluxx/users /switchyard/users
expect 403 /switchyard/users
expect 200 /switchyard/account
# A Headway viewer reads every screen, without creating jobs.
expect 200 /switchyard/headway/
expect 200 /switchyard/headway/jobs
expect 200 /switchyard/headway/today
expect 403 /switchyard/headway/jobs/new
# A Flagman viewer reads the alerts and the rules, and has their own notification settings.
expect 200 /switchyard/flagman/alerts
expect 200 /switchyard/flagman/
expect 200 /switchyard/flagman/rules
expect 200 /switchyard/me/notifications
expect 200 /switchyard
expect 301 /switchyard/health
# A Tollbooth viewer reads every screen, without the key and plan actions.
expect 200 /switchyard/tollbooth/apis/shop/map
expect 200 /switchyard/tollbooth/consumers/webshop00001
expect 200 /switchyard/tollbooth/configuration
expect 403 /switchyard/tollbooth/consumers/keys/new
expect 403 /switchyard/tollbooth/configuration/plans/new
post() {
    status=$(curl -s -o /dev/null -w '%{http_code}' -c "$JAR" -b "$JAR" -X POST "$BASE$2")
    if [ "$status" != "$1" ]; then FAILED=$((FAILED + 1)); fi
    echo "$status POST $2 ($WHO, expected $1)"
}
for action in rotate plan revoke; do post 403 "/switchyard/tollbooth/consumers/$KEY/$action"; done
buttons=$(actions)
if [ -n "$buttons" ]; then FAILED=$((FAILED + 1)); fi
echo "key and plan buttons for the viewer: ${buttons:-none} (expected none)"
# The launcher's links only, not the user menu's.
links=$(curl -s -c "$JAR" -b "$JAR" "$BASE/switchyard/fluxx/workflows" | grep -o '<a href="[^"]*" role="menuitem"' | grep -Ev '/switchyard/(account|logout|me/[a-z_-]+)"' | sed 's/<a href="\([^"]*\)".*/\1/' | tr '\n' ' ')
if [ "$links" != "/switchyard/tollbooth /switchyard/fluxx /switchyard/headway/ /switchyard/flagman/ " ]; then FAILED=$((FAILED + 1)); fi
echo "launcher for the viewer: $links(expected /switchyard/tollbooth /switchyard/fluxx /switchyard/headway/ /switchyard/flagman/)"

# The yard plan: the overview draws it, and every link of the demo is declared (switchyard:links:check --strict
# fails on traffic of the last hour that no code declares).
login admin@demo.test
yard=$(curl -s -c "$JAR" -b "$JAR" "$BASE/switchyard/yard")
for needle in 'class="yd-map"' 'Roastery ERP' 'Mailcrest'; do
    if ! printf '%s' "$yard" | grep -q "$needle"; then FAILED=$((FAILED + 1)); echo "missing on the yard plan: $needle"; fi
done
# The general page: the sentence, a block per product (the former health pages), the line for monitoring
# tools; the old health page redirects there.
general=$(curl -s -c "$JAR" -b "$JAR" "$BASE/switchyard")
for needle in 'class="gp-hello"' 'id="produits"' 'id="tollbooth"' 'id="fluxx"' 'id="signalbox"' 'id="headway"' 'id="flagman"' '/switchyard/health.json'; do
    if ! printf '%s' "$general" | grep -q "$needle"; then FAILED=$((FAILED + 1)); echo "missing on the general page: $needle"; fi
done
redirect /switchyard/health '/switchyard#produits'
# Each product's former health page sends on to its block of the general page.
for product in tollbooth fluxx signalbox headway flagman; do
    redirect "/switchyard/$product/health" "/switchyard#$product"
done
# Each linked object's page shows its tracks; a linked step of a workflow carries a chip to what it reaches.
tracks() {
    page=$(curl -s -c "$JAR" -b "$JAR" "$BASE$1")
    for needle in 'id="sy-links-title"' "$2"; do
        if ! printf '%s' "$page" | grep -q "$needle"; then FAILED=$((FAILED + 1)); echo "missing on $1: $needle"; fi
    done
}
steps=$(curl -s -c "$JAR" -b "$JAR" "$BASE/switchyard/fluxx/workflows/green_offers_import/tab/steps")
if ! printf '%s' "$steps" | grep -q 'fx-node-links'; then FAILED=$((FAILED + 1)); echo "missing on the steps of green_offers_import: the chip of the reading step"; fi
tracks /switchyard/fluxx/workflows/green_offers_import 'green_offers'
tracks /switchyard/tollbooth/inbound/sources/warehouse_stock 'warehouse_stock_import'
tracks /switchyard/tollbooth/inbound/sources/payments 'Paynest'
tracks /switchyard/tollbooth/apis/wholesale/map 'wholesale_stock_sync'
tracks /switchyard/signalbox/partners/wholesale_portal 'wholesale_stock_sync'
tracks /switchyard/signalbox/partners/loopline 'crm_sync'
tracks /switchyard/headway/jobs/config:green_offers_import 'green_offers_import'
tracks /switchyard/flagman/rules/3 'payments'
if docker compose exec -T web php bin/console switchyard:links:check --strict > /dev/null 2>&1; then
    echo "switchyard:links:check --strict: ok"
else
    FAILED=$((FAILED + 1))
    docker compose exec -T web php bin/console switchyard:links:check --strict | tail -15
fi

rm -f "$JAR"
echo "$FAILED page(s) did not answer as expected."
[ "$FAILED" = 0 ]
