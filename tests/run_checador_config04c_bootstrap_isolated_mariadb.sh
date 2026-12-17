#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PODMAN_BIN="${PODMAN_BIN:-podman}"
DB_IMAGE="docker.io/library/mariadb:11.8.8"
PHP_IMAGE="localhost/portal3-auth03-php83-test:20261214"
OWNER_UID="$(id -u)"
DB_NAME="checador-config04c-db-$$"
PHP_NAME="checador-config04c-php-$$"
WORK="$(mktemp -d /tmp/checador-config04c-test-XXXXXXXX)"
chmod 700 "$WORK"
DB_PASSWORD="$(openssl rand -hex 24)"
KEEP_FAILURE=0

cleanup() {
  local status=$?
  "$PODMAN_BIN" rm -f "$PHP_NAME" "$DB_NAME" >/dev/null 2>&1 || true
  if (( status == 0 )); then
    if [[ "$WORK" =~ ^/tmp/checador-config04c-test-[A-Za-z0-9]+$ \
      && "$(realpath "$WORK")" == "$WORK" && "$(stat -c %u "$WORK")" == "$OWNER_UID" ]]; then
      rm -rf -- "$WORK"
    fi
  else
    chmod 700 "$WORK" 2>/dev/null || true
    echo "ISOLATED_DIAGNOSTICS_RETAINED=$WORK" >&2
  fi
  return "$status"
}
trap cleanup EXIT INT TERM
trap 'rc=$?; echo "FAILED_COMMAND: $BASH_COMMAND (exit $rc)" >&2; exit "$rc"' ERR

for command in "$PODMAN_BIN" openssl sha256sum; do
  command -v "$command" >/dev/null || { echo "Missing command: $command" >&2; exit 2; }
done
[[ "$($PODMAN_BIN info --format '{{.Host.Security.Rootless}}')" == true ]] || { echo 'Rootless Podman is required.' >&2; exit 3; }
"$PODMAN_BIN" image exists "$DB_IMAGE"
"$PODMAN_BIN" image exists "$PHP_IMAGE"

echo 'TEST_TARGET=isolated MariaDB 11.8.8; network namespace disabled externally'
"$PODMAN_BIN" run --detach --name "$DB_NAME" --network=none --hostname=fedora \
  --label io.portal3.checador-config04c-isolated=yes \
  --env MARIADB_ROOT_PASSWORD="$DB_PASSWORD" --env MARIADB_ROOT_HOST=% \
  --env MARIADB_DATABASE=bd_admongas "$DB_IMAGE" --bind-address=127.0.0.1 >/dev/null

ready=0
for _ in $(seq 1 180); do
  if "$PODMAN_BIN" exec --env MYSQL_PWD="$DB_PASSWORD" "$DB_NAME" mariadb \
    --no-defaults --protocol=TCP -h 127.0.0.1 -uroot -N -B \
    -e "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='bd_admongas'" >/dev/null 2>&1; then
    ready=1; break
  fi
  sleep 0.25
done
[[ "$ready" == 1 ]] || { "$PODMAN_BIN" logs --tail 60 "$DB_NAME" >&2; exit 4; }
identity="$("$PODMAN_BIN" exec --env MYSQL_PWD="$DB_PASSWORD" "$DB_NAME" mariadb \
  --no-defaults --protocol=TCP -h 127.0.0.1 -uroot -N -B -e 'SELECT @@hostname,VERSION(),@@skip_networking')"
[[ "$identity" == fedora$'\t'11.8.8-MariaDB* ]] || { echo 'Wrong isolated MariaDB identity.' >&2; exit 5; }
[[ "$($PODMAN_BIN inspect --format '{{.HostConfig.NetworkMode}}' "$DB_NAME")" == none ]]
[[ "$($PODMAN_BIN inspect --format '{{ index .Config.Labels "io.portal3.checador-config04c-isolated" }}' "$DB_NAME")" == yes ]]

"$PODMAN_BIN" exec --env MYSQL_PWD="$DB_PASSWORD" "$DB_NAME" mariadb \
  --no-defaults --protocol=TCP -h 127.0.0.1 -uroot -e \
  "CREATE USER 'config04c_fixture'@'127.0.0.1' IDENTIFIED BY '${DB_PASSWORD}'; GRANT ALL PRIVILEGES ON bd_admongas.* TO 'config04c_fixture'@'127.0.0.1';"

"$PODMAN_BIN" exec -i --env MYSQL_PWD="$DB_PASSWORD" "$DB_NAME" mariadb \
  --no-defaults --protocol=TCP -h 127.0.0.1 -uroot bd_admongas \
  < "$ROOT/database/migrations/2026_12_16_000001_create_portal3_acl_bootstrap_audit.sql"

"$PODMAN_BIN" exec -i --env MYSQL_PWD="$DB_PASSWORD" "$DB_NAME" mariadb \
  --no-defaults --protocol=TCP -h 127.0.0.1 -uroot bd_admongas <<'SQL'
CREATE TABLE tb_puestos (
  id INT NOT NULL PRIMARY KEY,
  tipo_puesto VARCHAR(128) NOT NULL,
  estatus TINYINT NOT NULL DEFAULT 0
) ENGINE=InnoDB;
CREATE TABLE tb_usuarios (
  id INT NOT NULL PRIMARY KEY,
  id_puesto INT NOT NULL,
  estatus TINYINT NOT NULL DEFAULT 0
) ENGINE=InnoDB;
CREATE TABLE modulos (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(160) NOT NULL,
  clave VARCHAR(128) NOT NULL,
  ruta VARCHAR(255) NOT NULL,
  icono VARCHAR(100) NOT NULL,
  activo TINYINT NOT NULL DEFAULT 1
) ENGINE=InnoDB;
CREATE TABLE roles_modulos (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  puesto_id INT NOT NULL,
  modulo_id INT NOT NULL,
  leer TINYINT NOT NULL,
  crear TINYINT NOT NULL,
  editar TINYINT NOT NULL,
  eliminar TINYINT NOT NULL,
  descargar TINYINT NOT NULL
) ENGINE=InnoDB;
CREATE TABLE usuarios_modulos (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  usuario_id INT NOT NULL,
  modulo_id INT NOT NULL,
  leer TINYINT NOT NULL,
  crear TINYINT NOT NULL,
  editar TINYINT NOT NULL,
  eliminar TINYINT NOT NULL,
  descargar TINYINT NOT NULL
) ENGINE=InnoDB;
CREATE TABLE op_rh_v2_permission_grants (
  id INT NOT NULL PRIMARY KEY,
  permission_key VARCHAR(128) NOT NULL,
  principal_id INT NOT NULL
) ENGINE=InnoDB;
CREATE TABLE config04c_trigger_effects (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  source_table VARCHAR(32) NOT NULL
) ENGINE=InnoDB;
DELIMITER $$
CREATE TRIGGER config04c_module_effect AFTER INSERT ON modulos FOR EACH ROW
BEGIN INSERT INTO config04c_trigger_effects(source_table) VALUES ('modulos'); END$$
CREATE TRIGGER config04c_role_effect AFTER INSERT ON roles_modulos FOR EACH ROW
BEGIN INSERT INTO config04c_trigger_effects(source_table) VALUES ('roles_modulos'); END$$
DELIMITER ;
INSERT INTO tb_puestos(id,tipo_puesto,estatus) VALUES (25,'Departamento Sistemas',0);
INSERT INTO tb_usuarios(id,id_puesto,estatus) VALUES (496,25,0),(497,25,0),(520,25,0);
INSERT INTO op_rh_v2_permission_grants(id,permission_key,principal_id) VALUES (9001,'fixture.existing',9001);
SQL

"$PODMAN_BIN" run --detach --name "$PHP_NAME" --network="container:$DB_NAME" \
  --label io.portal3.checador-config04c-isolated=yes \
  --entrypoint sh "$PHP_IMAGE" -c 'while :; do sleep 3600; done' >/dev/null
"$PODMAN_BIN" exec "$PHP_NAME" mkdir -p /portal3
"$PODMAN_BIN" cp "$ROOT/vendor" "$PHP_NAME:/portal3/vendor"
"$PODMAN_BIN" exec "$PHP_NAME" mkdir -p /portal3/app/Services /portal3/app/Models /portal3/app/Helpers /portal3/routes /portal3/tests
for file in app/Services/ChecadorSystemsCapabilityBootstrapService.php app/Services/ChecadorPermissionGrantAdminService.php app/Services/ModuloService.php app/Models/Modulo.php app/Models/Usuario.php app/Models/Puestos.php app/Helpers/helpers.php routes/web.php tests/checador_config04c_bootstrap_isolated_mariadb.php; do
  "$PODMAN_BIN" cp "$ROOT/$file" "$PHP_NAME:/portal3/$file"
done

echo "PHP_VERSION=$($PODMAN_BIN exec "$PHP_NAME" php -r 'echo PHP_VERSION;')"
"$PODMAN_BIN" exec --env CONFIG04C_DB_USER=config04c_fixture --env CONFIG04C_DB_PASSWORD="$DB_PASSWORD" \
  "$PHP_NAME" php /portal3/tests/checador_config04c_bootstrap_isolated_mariadb.php run
echo 'ISOLATED_BOOTSTRAP_TESTS=PASS'
