#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PODMAN_BIN="${PODMAN_BIN:-podman}"
OWNER_UID="$(id -u)"
WORK="$(mktemp -d /tmp/remote-simplify04-test-XXXXXXXX)"
chmod 700 "$WORK"
DB_PASSWORD="$(openssl rand -hex 24)"
CONTAINER=""
SUCCESS=0

cleanup() {
  local status=$?
  if [[ -n "$CONTAINER" ]]; then "$PODMAN_BIN" rm -f "$CONTAINER" >/dev/null 2>&1 || true; fi
  if [[ "$SUCCESS" == 1 && "$WORK" =~ ^/tmp/remote-simplify04-test-[A-Za-z0-9]+$ \
    && "$(realpath "$WORK")" == "$WORK" && "$(stat -c %u "$WORK")" == "$OWNER_UID" ]]; then
    rm -rf -- "$WORK"
  else
    echo "SANITIZED_DIAGNOSTICS=$WORK" >&2
  fi
  return "$status"
}
trap cleanup EXIT INT TERM
trap 'rc=$?; echo "FAILED_COMMAND: $BASH_COMMAND (exit $rc)" >&2; exit "$rc"' ERR

for command in "$PODMAN_BIN" openssl php; do
  command -v "$command" >/dev/null || { echo "Missing command: $command" >&2; exit 2; }
done
[[ "$("$PODMAN_BIN" info --format '{{.Host.Security.Rootless}}')" == true ]] || {
  echo 'Rootless Podman is required.' >&2
  exit 3
}
php -m | rg -qi '^pdo_mysql$' || { echo 'Host PHP pdo_mysql extension is required.' >&2; exit 4; }

DB_IMAGES="${REMOTE_S04_DB_IMAGES:-docker.io/library/mariadb:10.11.19 docker.io/library/mariadb:11.8.8}"
read -r -a IMAGES <<< "$DB_IMAGES"

for image in "${IMAGES[@]}"; do
  "$PODMAN_BIN" image exists "$image" || { echo "Required isolated image is not cached: $image" >&2; exit 5; }
  CONTAINER="remote-s04-$$-$RANDOM"
  "$PODMAN_BIN" run --detach --name "$CONTAINER" --hostname remote-s04-test --publish 127.0.0.1::3306 \
    --label io.portal3.remote-simplify04-isolated=yes \
    --env MARIADB_ROOT_PASSWORD="$DB_PASSWORD" --env MARIADB_ROOT_HOST=% \
    --env MARIADB_DATABASE=remote_simplify04_test "$image" --bind-address=0.0.0.0 >/dev/null

  published="$($PODMAN_BIN port "$CONTAINER" 3306/tcp | sed -n 's/.*:\([0-9][0-9]*\)$/\1/p' | head -n 1)"
  [[ "$published" =~ ^[0-9]{1,5}$ ]] || { echo 'Could not resolve loopback-only test port.' >&2; exit 6; }

  ready=0
  for _ in $(seq 1 180); do
    if "$PODMAN_BIN" exec --env MYSQL_PWD="$DB_PASSWORD" "$CONTAINER" mariadb \
      --no-defaults --protocol=TCP -h127.0.0.1 -uroot -N -B -e 'SELECT 1' >/dev/null 2>&1; then
      ready=1
      break
    fi
    sleep 0.25
  done
  [[ "$ready" == 1 ]] || { "$PODMAN_BIN" logs --tail 50 "$CONTAINER" > "$WORK/startup.log" 2>&1; exit 7; }

  identity="$("$PODMAN_BIN" exec --env MYSQL_PWD="$DB_PASSWORD" "$CONTAINER" mariadb \
    --no-defaults --protocol=TCP -h127.0.0.1 -uroot -N -B \
    -e 'SELECT @@hostname, VERSION(), DATABASE()')"
  [[ "$identity" == *MariaDB* ]] || { echo 'Wrong disposable MariaDB identity.' >&2; exit 8; }
  [[ "$("$PODMAN_BIN" inspect --format '{{.HostConfig.NetworkMode}}' "$CONTAINER")" != host ]]
  [[ "$("$PODMAN_BIN" inspect --format '{{ index .Config.Labels "io.portal3.remote-simplify04-isolated" }}' "$CONTAINER")" == yes ]]
  echo "ISOLATED_DB_IMAGE=$image"
  echo "ISOLATED_DB_IDENTITY=$identity"
  echo "ISOLATED_DB_HOST=127.0.0.1:$published"

  "$PODMAN_BIN" exec -i --env MYSQL_PWD="$DB_PASSWORD" "$CONTAINER" mariadb \
    --no-defaults --protocol=TCP -h127.0.0.1 -uroot -D remote_simplify04_test \
    < "$ROOT/tests/fixtures/remote_simplify04_bridge_base_schema.sql"

  DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT="$published" DB_DATABASE=remote_simplify04_test \
    DB_USERNAME=root DB_PASSWORD="$DB_PASSWORD" APP_ENV=local \
    php "$ROOT/tests/remote_simplify04_bridge_mariadb_regression.php" \
    > "$WORK/${image##*/}.test.log" 2>&1 || { cat "$WORK/${image##*/}.test.log" >&2; exit 9; }
  cat "$WORK/${image##*/}.test.log"
  [[ "$(tail -n 1 "$WORK/${image##*/}.test.log")" == "SUMMARY 10 PASS / 0 FAIL" ]] || exit 10

  "$PODMAN_BIN" rm -f "$CONTAINER" >/dev/null
  CONTAINER=""
done

SUCCESS=1
echo 'REMOTE_SIMPLIFY04_BRIDGE_MARIADB=PASS'
