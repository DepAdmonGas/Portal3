#!/usr/bin/env sh
set -eu

repo="$(CDPATH= cd -- "$(dirname "$0")/.." && pwd)"
temp_dir="$(mktemp -d)"
week_file="$temp_dir/weeks.jsonl"
detail_file="$temp_dir/details.jsonl"
page_name="as01-weekly-dom-regression-$$.html"
public_page="$repo/public/$page_name"
chrome_profile="$temp_dir/chrome-profile"
chrome_output="$temp_dir/chrome-dom.html"
server_log="$temp_dir/php-server.log"
server_pid=''
port="$(php -r 'echo random_int(30000, 59000);')"
cleanup() {
    if [ -n "$server_pid" ]; then kill "$server_pid" 2>/dev/null || true; fi
    rm -f "$public_page"
    rm -rf "$temp_dir"
}
trap cleanup EXIT HUP INT TERM

weeks='2026-11-30 2026-12-07 2026-12-14 2026-12-21 2026-12-28 2027-01-04 2027-01-11 2027-01-18 2027-01-25 2027-02-01 2027-02-08 2027-02-15 2027-02-22 2027-03-01 2027-03-08 2027-03-15'
for week in $weeks; do
    json="$(AS01_EMIT_WEEKLY_JSON=1 AS01_WEEK_START="$week" php "$repo/tests/checador_as01_controller_runtime_regression.php" | sed -n 's/^AS01_WEEKLY_JSON=//p')"
    if [ -z "$json" ]; then echo "Sin respuesta PHP para semana $week" >&2; exit 1; fi
    printf '%s|%s\n' "$week" "$json" >> "$week_file"
done

for scenario_position in 'none 6' 'active 6' 'pending 6' 'rejected 6' 'revoked 6' 'active 13' 'pending 13'; do
    set -- $scenario_position
    scenario="$1"
    position_id="$2"
    json="$(AS01_EMIT_DETAIL_JSON="$scenario" AS01_DETAIL_DATE=2026-12-07 AS01_POSITION_ID="$position_id" php "$repo/tests/checador_as01_controller_runtime_regression.php" | sed -n 's/^AS01_CONTROLLER_JSON=//p')"
    if [ -z "$json" ]; then echo "Sin respuesta de detalle para $scenario, puesto $position_id" >&2; exit 1; fi
    printf '%s|%s|%s\n' "$scenario" "$position_id" "$json" >> "$detail_file"
done

php "$repo/tests/checador_weekly_attendance_dom_fixture.php" "$week_file" "$detail_file" "$repo/tests/checador_weekly_attendance_dom_regression.js" "$port" > "$public_page"
php -S "127.0.0.1:$port" -t "$repo/public" > "$server_log" 2>&1 &
server_pid=$!
server_ready=0
for attempt in 1 2 3 4 5 6 7 8 9 10; do
    if curl --silent --fail "http://127.0.0.1:$port/$page_name" >/dev/null; then server_ready=1; break; fi
    sleep 1
done
if [ "$server_ready" -ne 1 ]; then cat "$server_log" >&2; exit 1; fi
if ! timeout 30s google-chrome --headless=new --no-sandbox --disable-gpu --disable-dev-shm-usage --allow-file-access-from-files \
    --user-data-dir="$chrome_profile" --virtual-time-budget=10000 --dump-dom "http://127.0.0.1:$port/$page_name" > "$chrome_output" 2> "$temp_dir/chrome.log"; then
    rg -o 'AS01_DOM_RESULT:[^<]+' "$chrome_output" >&2 || true
    tail -n 16 "$temp_dir/chrome.log" >&2
    tail -n 20 "$server_log" >&2
    exit 1
fi
if ! grep -q '<pre id="as01-test-result"[^>]*>AS01_DOM_RESULT: PASS' "$chrome_output"; then
    cat "$temp_dir/chrome.log" >&2
    tail -n 20 "$server_log" >&2
    rg -o 'AS01_DOM_RESULT:[^<]+' "$chrome_output" >&2 || true
    head -c 2500 "$chrome_output" >&2 || true
    tail -c 2500 "$chrome_output" >&2 || true
    exit 1
fi
rg -o '<pre id="as01-test-result"[^>]*>AS01_DOM_RESULT: PASS[^<]+' "$chrome_output" | sed 's/^.*>//'
