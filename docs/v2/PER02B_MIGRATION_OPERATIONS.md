# PER-02B — operación de migración (propuesta, no ejecutar en producción)

## Archivos y alcance

- DDL completo: `database/migrations/2026_12_09_000001_create_op_rh_checador_periodicidad_version.sql`.
- Prueba desechable MariaDB: `tests/run_checador_per02b_migration_isolated_mariadb.sh`.
- La migración crea solamente `op_rh_checador_periodicidad_version` y tres triggers. No
  crea filas, permisos, índices sobre tablas ajenas ni datos iniciales.
- No se ejecutó contra `bd_admongas`, PREPROD ni MariaDB institucional.

## Contrato de persistencia

El MariaDB local reportó `op_rh_localidades.id INT(11)` y `tb_usuarios.id INT(11)`, ambos
firmados. La migración usa `localidad_id INT` y `responsable_usuario_id INT` firmados, y
`supersedes_id BIGINT UNSIGNED` igual que la PK propia. InnoDB aplica las referencias
restrictivas.

| Requisito | Control |
|---|---|
| Una versión por localidad y vigencia | `UNIQUE(localidad_id, vigencia_desde)` |
| Una revisión por localidad | `UNIQUE(localidad_id, revision_no)` |
| Un sucesor por antecedente | `UNIQUE(supersedes_id)` |
| Antecedente de la misma localidad | FK compuesta `(supersedes_id, localidad_id)` → `(id, localidad_id)` |
| Revisión consecutiva y fecha creciente | Trigger `trg_checador_periodicidad_validate_insert` |
| Historial inmutable | Triggers que rechazan `UPDATE` y `DELETE` |
| Reintento | Clave idempotente SHA-256 única y fingerprint del contenido |
| Escrituras concurrentes | `appendConfiguration()` bloquea la fila padre de localidad con `FOR UPDATE`, comprueba la revisión esperada, inserta y lee de vuelta dentro de una transacción |
| Responsable, motivo y fecha | Usuario responsable, texto de motivo y fecha UTC con microsegundos en cada versión |

El historial versionado es el registro auditable de esta configuración. En el checkout no
se encontró un escritor institucional genérico adicional para este tipo de configuración;
no se inventa ni se crea una segunda bitácora. Los mecanismos existentes de horarios M03
siguen independientes.

## Preflight de solo lectura antes de una futura instalación

Ejecutar en la instancia objetivo y revisar que los tipos reales coincidan con los campos
de referencia de la migración:

```sql
SELECT VERSION() AS mariadb_version;

SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_KEY
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND ((TABLE_NAME = 'op_rh_localidades' AND COLUMN_NAME = 'id')
    OR (TABLE_NAME = 'tb_usuarios' AND COLUMN_NAME = 'id'))
ORDER BY TABLE_NAME;

SELECT TABLE_NAME, ENGINE
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('op_rh_localidades', 'tb_usuarios');

SELECT COUNT(*) AS already_exists
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'op_rh_checador_periodicidad_version';
```

Detenerse si la tabla existe con un esquema diferente, si las tablas referidas no son
InnoDB o si los tipos firmados no coinciden. No aplicar este DDL sobre un esquema que solo
se parezca al local.

## Aplicación futura

Después de autorización institucional y respaldo conforme al procedimiento del propietario,
ejecutar el archivo DDL exacto con el cliente MariaDB contra la base destino. La aplicación
debe correr como una sola operación controlada y comprobar el resultado inmediatamente.
No copiar el SQL desde este documento: el archivo de migración es la fuente canónica.

MariaDB confirma implícitamente el DDL. Si falla la creación de un trigger después de crear
la tabla u otro trigger, no hay rollback transaccional del archivo completo. Detenerse,
capturar `SHOW CREATE TABLE` y el inventario de triggers y pedir revisión; no volver a correr
el archivo a ciegas ni borrar objetos para “limpiar”. La migración es de instalación única:
una repetición se rechaza porque los objetos ya existen. Esa falla deliberada no debe cambiar
la tabla instalada, los tres triggers ni las filas.

## Verificación posterior de solo lectura

```sql
SELECT COUNT(*) AS seeded_rows
FROM op_rh_checador_periodicidad_version;

SELECT TRIGGER_NAME, ACTION_TIMING, EVENT_MANIPULATION
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA = DATABASE()
  AND EVENT_OBJECT_TABLE = 'op_rh_checador_periodicidad_version'
ORDER BY TRIGGER_NAME;

SELECT localidad_id, revision_no, periodicidad, vigencia_desde,
       supersedes_id, responsable_usuario_id, registrada_en_utc, motivo
FROM op_rh_checador_periodicidad_version
ORDER BY localidad_id, revision_no;

SELECT c.id, c.localidad_id, c.revision_no, c.supersedes_id
FROM op_rh_checador_periodicidad_version c
LEFT JOIN op_rh_checador_periodicidad_version p
  ON p.id = c.supersedes_id AND p.localidad_id = c.localidad_id
WHERE (c.revision_no = 1 AND c.supersedes_id IS NOT NULL)
   OR (c.revision_no > 1 AND (p.id IS NULL OR p.revision_no + 1 <> c.revision_no
       OR p.vigencia_desde >= c.vigencia_desde));
```

Antes de que se apruebe la inicialización, `seeded_rows` debe ser cero y no debe haber
versiones iniciales. Los nombres de triggers y la cadena deben coincidir; la última
consulta debe devolver cero filas.

## Inicialización administrativa posterior

No hay `INSERT` en la migración. La matriz de localidades y la propuesta de adscripción
están en `PER02B_PERIODICIDAD_Y_ADSCRIPCIONES.md`, con periodicidades candidatas separadas
de las decisiones aprobadas. Se requieren confirmaciones distintas para periodicidad,
fecha de vigencia y corte de adscripción. No asignar una quincena a una localidad recién
creada.

## Pruebas aisladas disponibles

El runner `tests/run_checador_per02b_migration_isolated_mariadb.sh` usa un datadir/socket
únicos debajo de `/tmp`, inicia MariaDB con `--skip-networking`, crea únicamente tablas
padre desechables con claves firmadas y elimina ese datadir al salir. También prueba la
escritura concurrente y la transacción del servicio de configuración contra esa misma base,
sin tocar la configuración de conexión de Portal3.

En este checkout el runner se ejecutó realmente con MariaDB `11.8.8-MariaDB` y PHP CLI
`8.5.13`. Comprobó:

- creación de la tabla y sus claves foráneas;
- tres FKs, seis índices únicos contando la PK y tres triggers;
- cadena válida de dos versiones;
- rechazo de antecedente de otra localidad;
- rechazo de salto de revisión;
- rechazo de actualización y borrado;
- rechazo de dos versiones con igual vigencia para una localidad.
- rechazo de revisión duplicada y clave idempotente duplicada;
- un segundo intento de instalación falla de forma segura y conserva tabla, triggers y cero
  filas, lo que verifica instalación única segura, no idempotencia de reejecución exitosa;
- dos escrituras concurrentes con revisión esperada cero producen una fila y una respuesta
  `stale_revision`;
- un trigger temporal de falla fuerza el rollback del append y no agrega una revisión.

MariaDB `10.11` no está instalado ni hay una imagen local verificada disponible en el
entorno de ejecución. No se declara compatibilidad real con `10.11` a partir de `11.8.8`.
Antes de instalar, ejecutar el mismo runner en un entorno que tenga MariaDB 10.11 en `PATH`;
el runtime efectivo se imprime al final:

```bash
cd /home/silvinol/Proyectos/Portal3
mariadbd --version
PHP_BIN=php bash tests/run_checador_per02b_migration_isolated_mariadb.sh
```

Para lint y pruebas PHP, repetir con los intérpretes realmente instalados, en vez de cambiar
la versión predeterminada del sistema:

```bash
cd /home/silvinol/Proyectos/Portal3
for php_bin in php8.2 php8.3 php8.4; do
  "$php_bin" -v
  "$php_bin" -l app/Services/ChecadorPayrollPeriodConfigurationService.php
  PHP_BIN="$php_bin" bash tests/run_checador_per02b_migration_isolated_mariadb.sh
done
```

El runner invoca el binario indicado por `PHP_BIN`; las herramientas MariaDB (`mariadbd`,
`mariadb-install-db`, `mariadb-admin` y `mariadb`) se resuelven desde el `PATH` activo. Si la
salida de `mariadbd --version` no contiene `10.11`, esa ejecución no valida el objetivo
10.11 y debe detenerse antes de reportar resultado.

## Reversión no destructiva

Si la interfaz o el resolvedor causan problemas después de una futura instalación,
deshabilitar temporalmente las rutas de configuración y el acceso de lectura a esa tabla
mediante una corrección de código aprobada. Conservar intactas la tabla y todas sus filas.
No se propone `DROP`, truncado ni borrado automático: las versiones son evidencia histórica.
La eliminación solo podría evaluarse en otra intervención, con aprobación expresa,
respaldo verificado y confirmación de que no existen filas ni referencias.

## Seguridad del servidor

La UI propuesta comprueba en cada GET/POST usuario institucional activo, puesto 13,
acceso Checador, alcance de localidad y CSRF. La configuración de periodos no introduce
filas ACL ni cambia los permisos de Recursos Humanos. La falta de tabla permite solo la
compatibilidad histórica de localidades conocidas; localidades nuevas quedan sin
configurar y no generan fechas ni resultados hasta contar con una periodicidad vigente.
