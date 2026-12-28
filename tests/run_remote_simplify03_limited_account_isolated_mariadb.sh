#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PODMAN_BIN="${PODMAN_BIN:-podman}"
PHP_IMAGE="${REMOTE_SIMPLIFY03_PHP_IMAGE:-localhost/portal3-auth03-php83-test:20261214}"
OWNER_UID="$(id -u)"
WORK="$(mktemp -d /tmp/remote-simplify03-db-XXXXXXXX)"
chmod 700 "$WORK"
DB_PASSWORD="$(openssl rand -hex 24)"
DB_NAME="remote-simplify03-$$-$RANDOM"
SUCCESS=0

cleanup() {
  local status=$?
  "$PODMAN_BIN" rm -f "$DB_NAME" >/dev/null 2>&1 || true
  if [[ "$SUCCESS" == 1 && "$WORK" =~ ^/tmp/remote-simplify03-db-[A-Za-z0-9]+$ \
    && "$(realpath "$WORK")" == "$WORK" && "$(stat -c %u "$WORK")" == "$OWNER_UID" ]]; then
    rm -rf -- "$WORK"
  else
    echo "ISOLATED_DIAGNOSTICS_RETAINED=$WORK" >&2
  fi
  return "$status"
}
trap cleanup EXIT INT TERM
trap 'rc=$?; echo "FAILED_COMMAND: $BASH_COMMAND (exit $rc)" >&2; exit "$rc"' ERR

for command in "$PODMAN_BIN" openssl sha256sum; do
  command -v "$command" >/dev/null || { echo "Missing required command: $command" >&2; exit 2; }
done
[[ "$("$PODMAN_BIN" info --format '{{.Host.Security.Rootless}}')" == true ]] || {
  echo 'Rootless Podman is required.' >&2; exit 3;
}

DB_IMAGES="${REMOTE_SIMPLIFY03_DB_IMAGES:-docker.io/library/mariadb:10.11.19 docker.io/library/mariadb:11.8.8}"
read -r -a IMAGES <<< "$DB_IMAGES"
"$PODMAN_BIN" image exists "$PHP_IMAGE" || { echo "Required isolated PHP image is not cached: $PHP_IMAGE" >&2; exit 4; }

for image in "${IMAGES[@]}"; do
  "$PODMAN_BIN" image exists "$image" || { echo "Required isolated database image is not cached: $image" >&2; exit 5; }
  "$PODMAN_BIN" run --detach --name "$DB_NAME" --network=none --hostname=remote-simplify03-test \
    --label io.portal3.remote-simplify03-isolated=yes \
    --env MARIADB_ROOT_PASSWORD="$DB_PASSWORD" --env MARIADB_DATABASE=remote_simplify03_test \
    "$image" --bind-address=127.0.0.1 >/dev/null

  ready=0
  for _ in $(seq 1 180); do
    if "$PODMAN_BIN" exec --env MYSQL_PWD="$DB_PASSWORD" "$DB_NAME" mariadb \
      --no-defaults --protocol=TCP -h127.0.0.1 -uroot -N -B -e 'SELECT 1' >/dev/null 2>&1; then
      ready=1; break
    fi
    sleep 0.25
  done
  [[ "$ready" == 1 ]] || { "$PODMAN_BIN" logs --tail 60 "$DB_NAME" >"$WORK/${image##*/}.startup.log" 2>&1; exit 6; }
  identity="$("$PODMAN_BIN" exec --env MYSQL_PWD="$DB_PASSWORD" "$DB_NAME" mariadb \
    --no-defaults --protocol=TCP -h127.0.0.1 -uroot -N -B -e 'SELECT @@hostname,VERSION(),@@skip_networking')"
  [[ "$identity" == remote-simplify03-test$'\t'*MariaDB* ]] || { echo 'Wrong isolated database identity.' >&2; exit 7; }
  [[ "$("$PODMAN_BIN" inspect --format '{{.HostConfig.NetworkMode}}' "$DB_NAME")" == none ]]
  [[ "$("$PODMAN_BIN" inspect --format '{{ index .Config.Labels "io.portal3.remote-simplify03-isolated" }}' "$DB_NAME")" == yes ]]
  echo "ISOLATED_DATABASE=$image"
  echo "ISOLATED_DATABASE_IDENTITY=$identity"

  db() {
    "$PODMAN_BIN" exec -i --env MYSQL_PWD="$DB_PASSWORD" "$DB_NAME" mariadb \
      --no-defaults --protocol=TCP -h127.0.0.1 -uroot -D remote_simplify03_test "$@"
  }

  db < "$ROOT/tests/fixtures/remote_simplify03_limited_account_base_schema.sql"
  db < "$ROOT/database/migrations/2026_12_17_000001_create_op_rh_v2_portal_worker_identity.sql"
  db < "$ROOT/database/migrations/2026_12_18_000002_create_op_rh_v2_portal_limited_accounts.sql" \
    >"$WORK/${image##*/}.migration-first.log" 2>&1
  db < "$ROOT/database/migrations/2026_12_18_000002_create_op_rh_v2_portal_limited_accounts.sql" \
    >"$WORK/${image##*/}.migration-repeat.log" 2>&1
  echo 'MIGRATION_FIRST_AND_REPEAT=PASS'

  [[ "$(db -N -B -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('op_rh_v2_portal_limited_account','op_rh_v2_portal_limited_account_audit') AND ENGINE='InnoDB'")" == 2 ]]
  [[ "$(db -N -B -e "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME LIKE 'trg_remote03_limited_%'")" == 7 ]]
  [[ "$(db -N -B -e "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_usuarios' AND COLUMN_NAME='portal_access_profile' AND IS_NULLABLE='NO' AND COLUMN_DEFAULT IS NOT NULL")" == 1 ]]
  [[ "$(db -N -B -e "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_usuarios' AND COLUMN_NAME='fecha_nacimiento' AND IS_NULLABLE='YES'")" == 1 ]]
  echo 'MIGRATION_OBJECTS=PASS (2 InnoDB tables, 7 triggers, profile marker, nullable birth date)'

  php_result="$WORK/${image##*/}.php-test.log"
  expected_version="${image##*:}"
  if ! "$PODMAN_BIN" run --rm --network="container:$DB_NAME" --volume "$ROOT:/portal3:ro" \
    --env REMOTE_SIMPLIFY03_DB_PASSWORD="$DB_PASSWORD" \
    --env REMOTE_SIMPLIFY03_EXPECTED_VERSION="$expected_version" \
    --entrypoint php "$PHP_IMAGE" /portal3/tests/remote_simplify03_limited_account_db_regression.php \
    >"$php_result" 2>&1; then
    cat "$php_result" >&2
    exit 8
  fi
  cat "$php_result"
  echo "MARIADB_RESULT=$image PASS"
  "$PODMAN_BIN" rm -f "$DB_NAME" >/dev/null
  DB_NAME="remote-simplify03-$$-$RANDOM"
done

SUCCESS=1
echo 'REMOTE_SIMPLIFY03_ISOLATED_MARIADB_RESULT=PASS'
