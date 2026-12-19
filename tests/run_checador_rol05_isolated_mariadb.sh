#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
IMAGE="${ROL05_MARIADB_IMAGE:-mariadb:10.11.19}"
PORT="$(shuf -i 33101-33999 -n 1)"
NAME="checador-rol05-$(printf '%x' "$RANDOM")-$$"

cleanup() {
  local status=$?
  podman stop "$NAME" >/dev/null 2>&1 || true
  if [[ $status -ne 0 ]]; then
    podman logs "$NAME" >&2 2>/dev/null || true
  fi
}
trap cleanup EXIT

podman run --detach --rm --name "$NAME" \
  --publish "127.0.0.1:${PORT}:3306" \
  --env MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1 \
  --env MARIADB_ROOT_HOST='%' \
  --env MARIADB_DATABASE=checador_rol05_isolated \
  "$IMAGE" --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci >/dev/null

for _ in $(seq 1 100); do
  if mariadb-admin --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot ping >/dev/null 2>&1; then break; fi
  sleep 0.2
done
mariadb-admin --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot ping >/dev/null

mariadb --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot checador_rol05_isolated <<'SQL'
CREATE TABLE op_rh_localidades (
    id INT(11) NOT NULL AUTO_INCREMENT,
    localidad VARCHAR(100) NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE tb_usuarios (
    id INT(11) NOT NULL AUTO_INCREMENT,
    estatus TINYINT NOT NULL,
    id_puesto INT(11) NOT NULL,
    nombre VARCHAR(150) NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL

mariadb --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot checador_rol05_isolated \
  < "$ROOT/database/migrations/2026_12_10_000001_create_op_rh_v2_turnos_confirmaciones_periodo.sql"

export APP_ENV=test
export CHECADOR_ADVANCED_DEMO_ENABLED=0
export CHECADOR_ROL05_ISOLATED_MARIADB=1
export DB_CONNECTION=mysql
export DB_HOST=127.0.0.1
export DB_PORT="$PORT"
export DB_DATABASE=checador_rol05_isolated
export DB_USERNAME=root
export DB_PASSWORD=''
php "$ROOT/tests/checador_rol05_period_review_mariadb_regression.php"
