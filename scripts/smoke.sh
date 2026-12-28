#!/usr/bin/env bash
# Checks the promises through a running API. Usage: scripts/smoke.sh [base URL]
# Needs bash, curl and jq, and the sweeper must be running. CI runs it against the Docker stack.
set -euo pipefail

api="${1:-http://127.0.0.1:8305}/api"
run="smoke-$RANDOM-$(date +%s)"
answers=$(mktemp -d)
trap 'rm -rf "$answers"' EXIT

post() { # path, idempotency key, body
  curl -sS --max-time 60 -X POST "$api/$1" -H "Idempotency-Key: $run-$2" -H "Content-Type: application/json" -d "$3"
}
get() { curl -fsS --max-time 60 "$api/$1"; }
cart() { # SKU and quantity, for each line
  local lines=()
  while [ $# -gt 0 ]; do lines+=("{\"sku\": \"$run-$1\", \"quantity\": $2}"); shift 2; done
  local IFS=,
  echo "{\"lines\": [${lines[*]}], \"hold_seconds\": ${HOLD:-600}}"
}
expect() { # description, expected, actual
  if [ "$2" != "$3" ]; then echo "FAILED: $1: expected $2, got $3"; exit 1; fi
  echo "ok: $1"
}
statuses() { cat "$answers/$1"-* | jq -r .status | sort | uniq -c | awk '{print $2 "=" $1}' | paste -sd' ' -; }

for sku in lamp:10 a:100 b:100; do
  post skus "add-$sku" "{\"code\": \"$run-${sku%:*}\", \"name\": \"Smoke test\", \"on_hand\": ${sku#*:}}" > /dev/null
done

for i in $(seq 40); do post reservations "buyer-$i" "$(cart lamp 1)" > "$answers/buyer-$i" & done
wait
expect "40 buyers for 10 lamps: 10 hold one, 30 are refused" "409=30 held=10" "$(statuses buyer)"

for i in $(seq 20); do
  post reservations "ab-$i" "$(cart a 1 b 1)" > "$answers/cart-ab-$i" &
  post reservations "ba-$i" "$(cart b 1 a 1)" > "$answers/cart-ba-$i" &
done
wait
expect "40 carts in opposite order all succeed" "held=40" "$(statuses cart)"

for i in $(seq 10); do post reservations same "$(cart a 5)" > "$answers/same-$i" & done
wait
expect "one request sent ten times is one reservation" 1 "$(cat "$answers"/same-* | jq -r .id | sort -u | wc -l | tr -d ' ')"
expect "and it holds 5 units once" 45 "$(get "skus/$run-a" | jq .reserved)"

id=$(jq -r 'select(.status == "held") | .id' "$answers"/buyer-* | head -n 1)
for i in $(seq 5); do
  post "reservations/$id/confirm" "pay-$i" '{}' > /dev/null &
  post "reservations/$id/release" "none" '{}' > /dev/null &
done
wait
ended=$(get "reservations/$id" | jq -r .status)
expect "payments and releases at once end a reservation one way" yes "$([[ $ended =~ ^(sold|released)$ ]] && echo yes)"
expect "and 9 lamps are still held" 9 "$(get "skus/$run-lamp" | jq .reserved)"

post reservations short "$(HOLD=2 cart b 7)" > /dev/null
for _ in $(seq 60); do
  [ "$(get "skus/$run-b" | jq .reserved)" = 40 ] && break
  sleep 1
done
expect "the sweeper gives an expired hold back" 40 "$(get "skus/$run-b" | jq .reserved)"
expect "every counter matches the ledger" true "$(get audit | jq .balanced)"
