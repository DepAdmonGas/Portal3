#!/usr/bin/env sh
set -eu

response_file="$(mktemp)"
trap 'rm -f "$response_file"' EXIT HUP INT TERM

for scenario_position in 'none 6' 'active 6' 'pending 6' 'active 13' 'pending 13'; do
    set -- $scenario_position
    scenario="$1"
    position_id="$2"
    generated_json="$(AS01_EMIT_DETAIL_JSON="$scenario" AS01_POSITION_ID="$position_id" php "$(dirname "$0")/checador_as01_controller_runtime_regression.php" | sed -n 's/^AS01_CONTROLLER_JSON=//p')"
    if [ -z "$generated_json" ]; then
        echo "No se recibió JSON del controlador para $scenario, puesto $position_id" >&2
        exit 1
    fi
    printf '%s|%s|%s\n' "$scenario" "$position_id" "$generated_json" >> "$response_file"
done

AS01_CONTROLLER_JSON_FILE="$response_file" node "$(dirname "$0")/checador_weekly_attendance_modal_regression.js"
