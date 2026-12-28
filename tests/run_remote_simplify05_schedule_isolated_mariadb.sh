#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PODMAN_BIN="${PODMAN_BIN:-podman}"
PHP_BIN="${PHP_BIN:-php}"
OWNER_UID="$(id -u)"
WORK="$(mktemp -d /tmp/remote-simplify05-test-XXXXXXXX)"
chmod 700 "$WORK"
DB_PASSWORD="$(openssl rand -hex 24)"
CONTAINER=""
SUCCESS=0

cleanup() {
  local status=$?
  if [[ -n "$CONTAINER" ]]; then "$PODMAN_BIN" rm -f "$CONTAINER" >/dev/null 2>&1 || true; fi
  if [[ "$SUCCESS" == 1 && "$WORK" =~ ^/tmp/remote-simplify05-test-[A-Za-z0-9]+$ \
    && "$(realpath "$WORK")" == "$WORK" && "$(stat -c %u "$WORK")" == "$OWNER_UID" ]]; then
    rm -rf -- "$WORK"
  else
    echo "SANITIZED_DIAGNOSTICS=$WORK" >&2
  fi
  return "$status"
}
trap cleanup EXIT INT TERM
trap 'rc=$?; echo "FAILED_COMMAND: $BASH_COMMAND (exit $rc)" >&2; exit "$rc"' ERR

for command in "$PODMAN_BIN" "$PHP_BIN" openssl; do
  command -v "$command" >/dev/null || { echo "Missing command: $command" >&2; exit 2; }
done
"$PHP_BIN" -m | rg -qi '^pdo_mysql$' || { echo 'Host PHP pdo_mysql extension is required.' >&2; exit 3; }
[[ "$("$PODMAN_BIN" info --format '{{.Host.Security.Rootless}}')" == true ]] || {
  echo 'Rootless Podman is required; this runner never uses Podman as root.' >&2; exit 4;
}

images=(docker.io/library/mariadb:10.11.19 docker.io/library/mariadb:11.8.8)
for image in "${images[@]}"; do
  "$PODMAN_BIN" image exists "$image" || { echo "Required isolated MariaDB image is not cached: $image" >&2; exit 5; }
  CONTAINER="remote-s05-$$-$RANDOM"
  db="remote_s05_${RANDOM}_${RANDOM}"
  "$PODMAN_BIN" run --detach --name "$CONTAINER" --hostname remote-s05-isolated --publish 127.0.0.1::3306 \
    --label io.portal3.remote-simplify05-isolated=yes \
    --env MARIADB_ROOT_PASSWORD="$DB_PASSWORD" --env MARIADB_ROOT_HOST=% --env MARIADB_DATABASE="$db" \
    "$image" --bind-address=0.0.0.0 >/dev/null
  [[ "$("$PODMAN_BIN" inspect --format '{{.HostConfig.NetworkMode}}' "$CONTAINER")" != host ]]
  [[ "$("$PODMAN_BIN" inspect --format '{{ index .Config.Labels "io.portal3.remote-simplify05-isolated" }}' "$CONTAINER")" == yes ]]
  published="$("$PODMAN_BIN" port "$CONTAINER" 3306/tcp | sed -n 's/.*:\([0-9][0-9]*\)$/\1/p' | head -n 1)"
  [[ "$published" =~ ^[0-9]{1,5}$ ]] || { echo 'Could not resolve the loopback-only isolated DB port.' >&2; exit 6; }

  ready=0
  for _ in $(seq 1 180); do
    if "$PODMAN_BIN" exec --env MYSQL_PWD="$DB_PASSWORD" "$CONTAINER" mariadb \
      --no-defaults --protocol=TCP -h127.0.0.1 -uroot -N -B -e 'SELECT 1' >/dev/null 2>&1; then ready=1; break; fi
    sleep 0.25
  done
  [[ "$ready" == 1 ]] || { "$PODMAN_BIN" logs --tail 50 "$CONTAINER" > "$WORK/startup.log" 2>&1; chmod 600 "$WORK/startup.log"; exit 7; }
  identity="$("$PODMAN_BIN" exec --env MYSQL_PWD="$DB_PASSWORD" "$CONTAINER" mariadb \
    --no-defaults --protocol=TCP -h127.0.0.1 -uroot -N -B -e 'SELECT @@hostname, VERSION(), DATABASE()')"
  [[ "$identity" == *MariaDB* ]] || { echo 'Unexpected isolated database identity.' >&2; exit 8; }
  echo "ISOLATED_MARIADB=$image IDENTITY=$identity"

  "$PODMAN_BIN" exec -i --env MYSQL_PWD="$DB_PASSWORD" "$CONTAINER" mariadb \
    --no-defaults --protocol=TCP -h127.0.0.1 -uroot -D "$db" < "$ROOT/tests/fixtures/remote_simplify05_schedule_base_schema.sql"
  test_log="$WORK/${image##*/}.test.log"
  if ! DB_HOST=127.0.0.1 DB_PORT="$published" DB_DATABASE="$db" DB_USERNAME=root DB_PASSWORD="$DB_PASSWORD" \
    APP_ENV=testing CHECADOR_ADVANCED_DEMO_ENABLED=0 "$PHP_BIN" "$ROOT/tests/remote_simplify05_schedule_mariadb_regression.php" \
    > "$test_log" 2>&1; then
    cat "$test_log" >&2; chmod 600 "$test_log"; exit 9
  fi
  cat "$test_log"
  [[ "$(tail -n 1 "$test_log")" == 'SUMMARY 12 PASS / 0 FAIL' ]] || { chmod 600 "$test_log"; exit 10; }

  "$PODMAN_BIN" rm -f "$CONTAINER" >/dev/null
  CONTAINER=""
done

SUCCESS=1
echo 'REMOTE_SIMPLIFY05_MARIADB_PERSISTENCE=PASS'
