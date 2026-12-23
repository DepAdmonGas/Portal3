# CHECADOR-CONFIG-02B-CLOSEOUT

**Fecha:** 15 de diciembre de 2026

**Resultado:** migraciones y ensayos preparados; respaldo e instalación reales no ejecutados.

Línea base local comprobada: Portal3 `work` HEAD = `origin/work` `eabe2a7930e65511c1eb4b53cf530cf6009885b7`; API `work` HEAD = `origin/work` `4a21f8dedeae36d62bf858899f349f535ff6d4bb`. No se hizo `fetch`; no hubo staging.

Este cierre complementa [la reconciliación inicial](/home/silvinol/Proyectos/Portal3/docs/v2/CHECADOR_CONFIG02B_LOCAL_SCHEMA_RECONCILIATION_20261215.md). Preserva los cambios locales de ambos worktrees. No se modificaron servicios productivos, `.env`, J1/J2, Level 1/2, Lector ni Architecture Freeze.

## Propietario de las estructuras

Las tablas de grants y auditoría M11 nacen en las migraciones API; API es la fuente canónica de ambas reconciliaciones. Se creó un solo DDL por estructura en `portal-api-v.1.0.1/migraciones/v2`; no se duplicaron migraciones en Portal3.

| Estructura | Repositorio propietario | Fuente base |
|---|---|---|
| `op_rh_v2_permission_grants` y vigencias UTC | API | `2026_11_02_000001_create_v2_shift_scheduling_permission_grants.sql` |
| `op_rh_v2_m11_configuration_audit.permission_change_json` | API | `2026_11_03_000004_m11_complete_configuration.sql`; extensión basada en la propuesta Portal3 existente |
| `op_rh_checador_periodicidad_version` (PER02B) | Portal3 | Configuración de periodicidad propia de Portal3 |
| `op_rh_v2_turnos_confirmaciones_periodo` (ROL05) | Portal3 | Confirmación administrativa de roles de Portal3 |
| Persistencia de responsabilidades y evidencia M06 | API | Servicio de responsabilidad/autorización y DDL M06 |

## Manifiesto exacto de migraciones

Los SHA corresponden a los archivos presentes en los worktrees, no a una afirmación de publicación. Los estados Git se tomaron sin staging ni actualización remota.

| Orden | Ruta completa | SHA-256 | Dependencias / postcondición | Git / repositorio |
|---:|---|---|---|---|
| 1 | `/home/silvinol/Proyectos/portal-api-v.1.0.1/migraciones/v2/2026_11_30_000001_add_v2_temporary_access_punch_binding.sql` | `e48f548321013d5817b0f1b455570bfd42708bca33e41c15422b6c7a56549181` | Solicitudes temporales base; agrega dos columnas de vinculación. | Rastreada y limpia en API `HEAD`/`origin/work`; propietario API. Estado local de esquema `PENDING` por ausencia de ambas columnas. |
| 2 | `/home/silvinol/Proyectos/portal-api-v.1.0.1/migraciones/v2/2026_11_30_000002_temporary_access_dual_origin_v11.sql` | `d5cd56b127e021a6a2c7067ef0f3f1d1b60e79e76cde1e1f5becb6e12ddb2e26` | Orden 1; agrega origen/HMAC, cuatro tablas temporales y estados legacy conservadores. | Rastreada y limpia en API `HEAD`/`origin/work`; propietario API. `PENDING` en el esquema leído. |
| 3 | `/home/silvinol/Proyectos/portal-api-v.1.0.1/migraciones/v2/2026_12_03_000001_add_m11_temporal_attendance_status.sql` | `4553451e50873d35a483d9ec6d5857a614c490c35653a6613788e2823c63f4b7` | Políticas y evaluaciones base; agrega dos columnas a cada tabla. | Rastreada y limpia en API `HEAD`/`origin/work`; propietario API. `PENDING`. |
| 4 | `/home/silvinol/Proyectos/portal-api-v.1.0.1/migraciones/v2/2026_12_07_000001_add_incidence_authorization_policy_provenance.sql` | `4d0878cce700deacb68f112a477b0d7adbabde0af638da39797a9edcdee406a3` | Después de base de incidencias/M11; agrega reglas JSON y procedencia de política a revisiones. | Rastreada y limpia en API `HEAD`/`origin/work`; propietario API. `PENDING`. |
| 5 | `/home/silvinol/Proyectos/portal-api-v.1.0.1/migraciones/v2/2026_12_11_000001_create_m06_station_responsibility_persistence.sql` | `b2c5af4fdc2d030355ce51270febe3ea8d6348b7d44e27a6ab7d89472052631a` | Después de las tablas de incidencia y procedencia 12/07; crea 8 tablas M06 y 3 columnas de procedencia. No crea grants ni activa localidades. | Sin seguimiento; candidato local API, no está en `HEAD`/`origin/work`. Propietario API. Revisión expresa necesaria. |
| 6 | `/home/silvinol/Proyectos/portal-api-v.1.0.1/migraciones/v2/2026_12_15_000001_reconcile_permission_grant_validity.sql` | `42c1a29dae959edda1afd1288787cfeaa2c157e36f428f9f12357f69ed90181c` | Requiere tabla base de grants. Acepta ambos campos ausentes o ambos exactos; agrega `DATETIME(6) NULL`; no escribe grants. | Nuevo, sin seguimiento; propietario API. En `bd_admongas` será no-op porque ambas columnas ya están correctas. |
| 7 | `/home/silvinol/Proyectos/portal-api-v.1.0.1/migraciones/v2/2026_12_15_000002_reconcile_m11_permission_change_audit_json.sql` | `48742ccf22fbe21d3496d5b811326dab75e79fe88f4cb99fa0d5739bb64d987a` | Requiere tabla de auditoría base. Reconcilia `permission_change_json JSON NULL` y exige exactamente el check `JSON_VALID(permission_change_json)`; no escribe auditoría. Reutiliza el contrato de la propuesta M11 existente. | Nuevo, sin seguimiento; propietario API. En `bd_admongas` será no-op porque columna/check ya existen. |
| Local ya instalada | `/home/silvinol/Proyectos/Portal3/database/migrations/2026_12_09_000001_create_op_rh_checador_periodicidad_version.sql` | `44224af6cff897b1c981f8d950d52a138d7d29a209938037520da4e803e5473e` | Localidades y usuarios; historial PER02B. Postcondición local: InnoDB, tres triggers, cero filas. | Sin seguimiento en Portal3; no volver a ejecutar ni sembrar versiones. |
| Local ya instalada | `/home/silvinol/Proyectos/Portal3/database/migrations/2026_12_10_000001_create_op_rh_v2_turnos_confirmaciones_periodo.sql` | `123e737b0a47d85b2b182b30dc2ffae1eb6447a1977049dd8d8d6c3b323bcc32` | Localidades/usuarios y contrato de confirmación ROL05. Postcondición local: FKs, checks, tres triggers, cero filas. | Rastreada y limpia en Portal3 `HEAD`/`origin/work`; ya publicada. No volver a ejecutar ni crear confirmaciones sintéticas. |

Las migraciones 1–4 de API se encontraron pendientes en la instancia local leída. Los objetos base de grants, M11 y accesos temporales ya están presentes, pero no existe evidencia de un ledger que confirme su historia. Las dos migraciones de reconciliación son independientes después de sus tablas base y se ubican al final del orden versionado. Las columnas verificadas en `bd_admongas` cumplen la postcondición; la ejecución que se autorice allí no debe cambiar filas.

## Certificación focalizada

Runner permanente: [run_checador_config02b_schema_reconciliation.sh](/home/silvinol/Proyectos/Portal3/tests/run_checador_config02b_schema_reconciliation.sh).

| Matriz | MariaDB 10.11.19 | MariaDB 11.8.8 |
|---|---:|---:|
| Grant validity: esquema ausente, agrega ambos `DATETIME(6) NULL` | PASS | PASS |
| Grant validity: forma exacta, no-op | PASS | PASS |
| Grant validity: una columna presente (parcial), rechazo sin cambio | PASS | PASS |
| Grant validity: tipos incompatibles, rechazo sin cambio | PASS | PASS |
| Repetición segura; hash de dos grants sintéticos sin cambios; fechas nuevas `NULL` | PASS | PASS |
| Auditoría M11: columna ausente, agrega JSON nullable + `JSON_VALID` | PASS | PASS |
| Auditoría M11: forma correcta, no-op; repetición segura | PASS | PASS |
| Auditoría M11: columna sin check (parcial), rechazo sin cambio | PASS | PASS |
| Auditoría M11: tipo incompatible, rechazo sin cambio | PASS | PASS |
| Hash de fila histórica sintética antes/después; JSON válido se acepta e inválido se rechaza | PASS | PASS |
| Check JSON débil/permisivo que contiene `JSON_VALID(...)` pero permite un texto inválido | PASS (rechazado sin DDL) | PASS (rechazado sin DDL) |
| Secuencia previa de temporales/M11/M06, FKs, triggers, defaults y hashes sintéticos | PASS | PASS |

El runner generó el snapshot de 21 tablas y ocho triggers dentro de `START TRANSACTION READ ONLY`; copió cero filas de `bd_admongas`. Filas usadas para pruebas fueron sintéticas en contenedores locales con puerto ligado a loopback; los contenedores y snapshot temporal se borraron. No se ejecutó ningún DDL en `bd_admongas`.

## Respaldo completo y restauración aislada

Script preparado: [checador_config02b_backup_restore_verify.sh](/home/silvinol/Proyectos/Portal3/scripts/checador_config02b_backup_restore_verify.sh). **No se ejecutó**. Requiere aprobación explícita como argumento y verifica el destino registrado (`bd_admongas`, host `fedora`, MariaDB 11.8.8) antes de crear el dump.

Comando exacto que el propietario puede ejecutar para autorizar el respaldo local y la copia a una instancia desechable para restauración/verificación:

```bash
cd /home/silvinol/Proyectos/Portal3
bash scripts/checador_config02b_backup_restore_verify.sh \
  --owner-approved-full-local-backup-and-isolated-restore
```

Si el preflight detecta tablas no InnoDB, el script se detiene antes del dump. Sólo con ventana de mantenimiento y aprobación explícita del lock global se reintenta agregando `--owner-approved-global-lock`.

El script crea el dump de tablas/datos/triggers/rutinas/eventos, protege directorio/archivo (`0700`/`0600`), calcula SHA-256, restaura exclusivamente en MariaDB 11.8.8 aislado sin red y compara: conteos exactos por tabla, hash del esquema (`--no-data`), hash determinista del contenido y `mariadb-check` sobre grants/auditoría/incidencias. El backup queda retenido; sólo se elimina el datadir temporal. No instala migraciones. No imprimir credenciales ni payloads.

La preparación del respaldo **no equivale a ejecutarlo**. No se creó el dump y no se transfirieron datos a un contenedor. El script verifica que el directorio de respaldo sea privado, propiedad del usuario actual y no un enlace simbólico; el restore usa `--network=none` y no comparte el namespace PID del host. Si el usuario de origen resulta ser `dev@localhost`, sólo se usaría como lector local para copia si sus credenciales permiten el dump; el script no lo usa para DDL. La instalación debe usar una identidad de migración separada y aprobada, nunca `dev@localhost`.

## Secuencia de instalación local propuesta

No fue ejecutada. Requiere aprobación independiente del respaldo y de la instalación.

1. **Preflight:** ejecutar con el archivo de cliente `0600` de una cuenta de migración dedicada, nunca `dev@localhost`:
   ```bash
   mariadb --defaults-extra-file="$MIGRATION_CNF" --database=bd_admongas --batch --raw \
     -e 'SELECT DATABASE(), CURRENT_USER(), VERSION(), @@hostname, @@port, @@socket, @@read_only; SHOW GRANTS;'
   ```
   Detenerse salvo que la base/host sean `bd_admongas`/`fedora`, la versión sea `11.8.8-MariaDB`, `read_only=0`, y `CURRENT_USER()` sea la identidad aprobada. Revisar `SHOW GRANTS`: no debe incluir `GRANT OPTION`; deben estar limitados los permisos DDL necesarios. No usar la conexión Portal3/`dev@localhost` para migrar.
2. **Backup:** ejecutar el comando de la sección anterior y revisar que checksum, restore aislado, conteos, DDL y fingerprints sean PASS. Si hay motor no transaccional, obtener aprobación de mantenimiento/lock global o detenerse.
3. **Manifiesto:** comprobar SHA-256 de cada archivo contra la tabla anterior, y verificar los HEAD y worktrees. No ejecutar candidatos que hayan cambiado de hash. Ejemplo para el par de reconciliación:
   ```bash
   sha256sum \
     /home/silvinol/Proyectos/portal-api-v.1.0.1/migraciones/v2/2026_12_15_000001_reconcile_permission_grant_validity.sql \
     /home/silvinol/Proyectos/portal-api-v.1.0.1/migraciones/v2/2026_12_15_000002_reconcile_m11_permission_change_audit_json.sql
   ```
4. **Base ya satisfecha:** no volver a ejecutar 10/01, 10/07/000003–000004, 11/02/000001, 11/03/000001 ni 11/03/000004; incluyen `CREATE`/`INSERT IGNORE` y ya tienen postcondiciones locales. PER02B/ROL05 también ya existen localmente con cero filas; no repetir sus DDL.
5. **DDL API pendientes, uno por uno y en orden:** 11/30/000001 → 11/30/000002 → 12/03/000001 → 12/07/000001 → M06 12/11 (sólo después de que el propietario revise el hash del candidato sin seguimiento) → 12/15/000001 → 12/15/000002. Los dos últimos deben ser no-op en la base observada. Al ejecutar el archivo, seleccionar `bd_admongas` con la opción `--database`; utilizar `mariadb --defaults-extra-file="$MIGRATION_CNF" --database=bd_admongas < archivo.sql`, con un archivo de cliente separado, de modo `0600`, para la identidad de migración aprobada. No poner secretos en comandos.
6. **Postflight:** ejecutar el SQL read-only del informe CONFIG-02B y estas comprobaciones de las dos reconciliaciones:
   ```sql
   SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, DATETIME_PRECISION
   FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND (
     (TABLE_NAME='op_rh_v2_permission_grants' AND COLUMN_NAME IN ('valid_from_utc','valid_until_utc'))
     OR (TABLE_NAME='op_rh_v2_m11_configuration_audit' AND COLUMN_NAME='permission_change_json')
   ) ORDER BY TABLE_NAME, ORDINAL_POSITION;

   SELECT tc.TABLE_NAME, cc.CHECK_CLAUSE
   FROM information_schema.TABLE_CONSTRAINTS tc
   JOIN information_schema.CHECK_CONSTRAINTS cc
     ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME
   WHERE tc.CONSTRAINT_SCHEMA=DATABASE() AND tc.TABLE_NAME='op_rh_v2_m11_configuration_audit'
     AND tc.CONSTRAINT_TYPE='CHECK';

   SELECT COUNT(*) AS grants FROM op_rh_v2_permission_grants;
   SELECT COUNT(*) AS audit_rows FROM op_rh_v2_m11_configuration_audit;
   ```
   Confirmar precisión `6`, nullability/defaults, check exacto, conteos comparados con los anotados en preflight y respaldo íntegro, y cero grants/activaciones/versiones M06 sembradas.
7. **Recuperación:** cualquier error detiene la secuencia. Guardar `SHOW CREATE TABLE`, `SHOW CREATE PROCEDURE` del helper si quedó tras un rechazo, estado de migración y logs sanitizados. No continuar ni aplicar rollback SQL/DROP. El DDL MariaDB hace commit implícito. Mantener columnas aditivas; corregir únicamente con nueva migración aprobada. Una restauración sobre `bd_admongas` requiere aprobación y procedimiento de recuperación aparte; este script restaura sólo en un contenedor desechable.

### Criterios de detención

- identidad SQL, host, base o versión no coinciden;
- falta el backup íntegro restaurado/verificado;
- cuenta de migración no está aprobada o posee `GRANT OPTION`;
- cualquiera de las dos columnas de vigencia está presente sólo parcialmente o con tipo/precisión/nullability distintos;
- `permission_change_json` carece del check, su tipo/collation no coincide o existe una instalación parcial;
- cualquier archivo candidato no coincide en SHA, M06 continúa sin autorización explícita del propietario, o una migración produce error;
- filas/grants/auditorías cambian durante una reconciliación.

## Archivos y estado

- **Portal3 creados:** este informe y `scripts/checador_config02b_backup_restore_verify.sh`.
- **Portal3 actualizado:** `tests/run_checador_config02b_schema_reconciliation.sh` con matriz ausente/correcto/parcial/incompatible para las dos reconciliaciones.
- **API creados:** las dos migraciones de reconciliación arriba; se actualizó el changelog API con el contrato exacto del check JSON.
- **Preservados:** los demás cambios preexistentes de Portal3 y API.
- No hubo staging, commit, push, despliegue, respaldo real ni escrituras en `bd_admongas` o Plesk.

**READY_FOR_OWNER_BACKUP_APPROVAL: YES** — artefacto y comando preparados, no ejecutados.
**READY_FOR_OWNER_LOCAL_MIGRATION_APPROVAL: YES WITH GATES** — la secuencia está preparada; no aplicar hasta que el propietario apruebe y verifique backup/restore aislado, identidad SQL, manifiestos y revisión explícita del candidato M06.
**READY_FOR_INSTITUTIONAL_ACTIVATION: NO.**

## SHA-256 de artefactos preparados

| Archivo | SHA-256 |
|---|---|
| `tests/run_checador_config02b_schema_reconciliation.sh` | `417db71b8932ca426a28be7b0d85f37372359935188e0135bf5f79b101eeb6b3` |
| `scripts/checador_config02b_backup_restore_verify.sh` | `081fb856c0e92b2ada1abcd90243d626efc6b386dea90d5240224aef9762e82e` |
| API `2026_12_15_000001_reconcile_permission_grant_validity.sql` | `42c1a29dae959edda1afd1288787cfeaa2c157e36f428f9f12357f69ed90181c` |
| API `2026_12_15_000002_reconcile_m11_permission_change_audit_json.sql` | `48742ccf22fbe21d3496d5b811326dab75e79fe88f4cb99fa0d5739bb64d987a` |
