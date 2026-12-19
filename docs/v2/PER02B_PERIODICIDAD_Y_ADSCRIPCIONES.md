# PER-02B — Periodicidad inicial y adscripción: propuesta local

Este documento acompaña la migración no ejecutada de `op_rh_checador_periodicidad_version`.
La periodicidad de localidades existentes queda pendiente de aprobación administrativa y
fecha de corte. La instalación no incluye `INSERT` iniciales.

## Clasificación propuesta desde la regla heredada

El catálogo local no tiene columna de estado ni un tipo institucional normalizado. “Existe;
estado no modelado” informa únicamente que la fila apareció en `op_rh_localidades`; no
equivale a afirmar que esté activa. El tipo ordinario/especial es una lectura de trabajo por
nombre y uso del ID, no un dato persistido ni una validación de Nómina. La columna heredada
reproduce el comportamiento del código: solo `[1, 2, 3, 4, 5, 9, 14]` es semanal; todos los
demás IDs caen en quincenal, incluso las localidades que se proponen excluir. “Propuesta”
mantiene separada la clasificación efectiva del código de una decisión administrativa.

| ID | Localidad local | Estado del catálogo | Tipo propuesto | Cadencia heredada por código | Cadencia propuesta | Confirmación requerida |
|---:|---|---|---|---|---|---|
| 1 | Interlomas | Existe; estado no modelado | Ordinaria, estación | Semanal | Semanal | Confirmar clasificación y fecha de corte |
| 2 | Palo Solo | Existe; estado no modelado | Ordinaria, estación | Semanal | Semanal | Confirmar clasificación y fecha de corte |
| 3 | San Agustín | Existe; estado no modelado | Ordinaria, estación | Semanal | Semanal | Confirmar clasificación y fecha de corte |
| 4 | Gasomira | Existe; estado no modelado | Ordinaria, estación | Semanal | Semanal | Confirmar clasificación y fecha de corte |
| 5 | Valle de Guadalupe | Existe; estado no modelado | Ordinaria, estación | Semanal | Semanal | Confirmar clasificación y fecha de corte |
| 6 | Esmegas | Existe; estado no modelado | Ordinaria, estación | Quincenal | Quincenal candidata | Confirmar periodicidad y fecha |
| 7 | Xochimilco | Existe; estado no modelado | Ordinaria, estación | Quincenal | Quincenal candidata | Confirmar periodicidad y fecha |
| 8 | Comodines | Existe; estado no modelado | Especial | Quincenal | Excluir de inicialización | Revisión explícita requerida |
| 9 | Autolavado | Existe; estado no modelado | Ordinaria, unidad operativa | Semanal | Semanal | Confirmar clasificación y fecha de corte |
| 10 | Directivos | Existe; estado no modelado | Especial, corporativa | Quincenal | Quincenal candidata | Revisión y confirmación explícitas |
| 11 | Dirección de Operaciones | Existe; estado no modelado | Especial, departamento | Quincenal | Quincenal candidata | Confirmar periodicidad y fecha |
| 12 | Servicio Profesionales Operación Servicio y Mantenimiento de Personal | Existe; estado no modelado | Especial, departamento | Quincenal | Quincenal candidata | Confirmar periodicidad y fecha |
| 13 | Departamento Gestión | Existe; estado no modelado | Especial, departamento | Quincenal | Quincenal candidata | Confirmar periodicidad y fecha |
| 14 | Bosque Real | Existe; estado no modelado | Ordinaria, estación | Semanal | Semanal | Confirmar clasificación y fecha de corte |
| 15 | Departamento Mantenimiento | Existe; estado no modelado | Especial, departamento | Quincenal | Quincenal candidata | Confirmar periodicidad y fecha |
| 16 | Departamento Sistemas | Existe; estado no modelado | Especial, departamento | Quincenal | Quincenal candidata | Confirmar periodicidad y fecha |
| 17 | Almacén | Existe; estado no modelado | Especial, unidad administrativa | Quincenal | Quincenal candidata | Confirmar periodicidad y fecha |
| 18 | Departamento Jurídico | Existe; estado no modelado | Especial, departamento | Quincenal | Quincenal candidata | Confirmar periodicidad y fecha |
| 19 | BANCAMIFEL, Fideicomiso 2176/2016 | Existe; estado no modelado | Especial, financiera | Quincenal | Excluir de inicialización | Revisión explícita requerida |
| 20 | Departamento de almacén | Existe; estado no modelado | Especial, departamento | Quincenal | Quincenal candidata | Confirmar periodicidad y fecha |
| 21 | Departamento de importación | Existe; estado no modelado | Especial, departamento | Quincenal | Quincenal candidata | Confirmar periodicidad y fecha |
| 22 | Comercializadora | Existe; estado no modelado | Especial, corporativa | Quincenal | Quincenal candidata | Confirmar periodicidad y fecha |
| 23 | Quitarga | Existe; estado no modelado | Especial, requiere identificar uso | Quincenal | Excluir de inicialización | Revisión explícita requerida |
| 999 | ESTACION DEMO E2E AUTH4 | Existe; estado no modelado | Especial, demostración | Quincenal | Excluir; demo | No es clasificación operativa |

IDs, nombres y tipos SQL se consultaron en el MariaDB local el 9 de diciembre de 2026.
No se consultaron remuneraciones ni marcaciones. La regla de código solo reconoce como
semanales los IDs 1, 2, 3, 4, 5, 9 y 14; no confirma que todas las demás localidades
deban administrativamente ser quincenales.

La propuesta no insertará ningún periodo hasta que el propietario confirme la periodicidad
por localidad y una fecha de entrada en vigor compatible con cada calendario. `Comodines`
(8), la localidad financiera (19), `Quitarga` (23) y la estación demo (999) no se
inicializan por inferencia. Las localidades 6 y 7 son candidatas quincenales, no una
decisión confirmada.

## Compatibilidad y vigencia

- Hasta que exista tabla, el resolvedor conserva la regla heredada solo para IDs conocidos
  del catálogo de corte, con procedencia `legacy_compatibility`.
- Con la tabla instalada, una localidad sin versión vigente conserva la compatibilidad
  heredada únicamente si era conocida en ese corte y no está excluida. Cualquier localidad
  posterior queda `Sin configurar`.
- Cada nueva versión tiene `vigencia_desde`; su fin exclusivo se deriva de la siguiente
  versión de esa localidad. Las filas son inmutables y se agregan en cadena.
- No hay registros iniciales hasta que el propietario confirme la periodicidad y el corte.
- Los periodos anteriores al corte mantienen el resolvedor heredado conocido; las nuevas
  versiones solo rigen desde sus fechas aprobadas.
- Semanal conserva el calendario jueves–miércoles y numeración heredada. Quincenal conserva
  1–15 y 16–fin de mes y numeración 1–24.
- Un cambio se admite solo cuando el nuevo inicio coincide con un límite de ambos ciclos.
  No se generan periodos puente automáticamente.
- REP-01 y NOM-01 conservan modos semanales, quincenales, mensuales y personalizados. Solo
  `auto_payroll` sigue la configuración vigente de la localidad; los modos semanal y
  quincenal explícitos resuelven su calendario solicitado sin tomar prestada la cadencia de
  una localidad de referencia. El módulo Recibos de Nómina no cambia.

## SQL de inicialización de periodicidad (plantilla, no ejecutar)

La instalación no incluye filas iniciales. El siguiente SQL inserta una sola versión
inicial por ejecución; debe repetirse únicamente para cada localidad y periodicidad que el
propietario confirme. Mantener todos los valores `NULL` deja el `INSERT` en cero filas.
Verificar manualmente que el responsable existe, está activo y cuenta con acceso institucional
antes de completar el parámetro. La UI aplica esas comprobaciones en el servidor; una
ejecución SQL directa no las sustituye.

```sql
SET @approved_locality_id := NULL;       -- ID existente y aprobado
SET @approved_cadence := NULL;           -- SEMANAL o QUINCENAL, aprobado
SET @approved_effective_from := NULL;    -- DATE aprobado; no inferir ni retrotraer
SET @approved_actor_id := NULL;          -- tb_usuarios.id aprobado
SET @approved_reason := NULL;            -- motivo institucional aprobado

START TRANSACTION;

INSERT INTO op_rh_checador_periodicidad_version
    (localidad_id, revision_no, periodicidad, vigencia_desde, supersedes_id,
     responsable_usuario_id, registrada_en_utc, motivo,
     idempotency_key_sha256, payload_fingerprint)
SELECT l.id, 1, @approved_cadence, @approved_effective_from, NULL,
       u.id, UTC_TIMESTAMP(6), @approved_reason,
       SHA2(CONCAT('PER02C-INITIAL|', l.id, '|', @approved_cadence, '|',
           @approved_effective_from, '|', u.id, '|', CHAR_LENGTH(@approved_reason),
           ':', @approved_reason), 256),
       SHA2(CONCAT('PER02C-PAYLOAD|', l.id, '|', @approved_cadence, '|',
           @approved_effective_from, '|', u.id, '|', CHAR_LENGTH(@approved_reason),
           ':', @approved_reason), 256)
FROM op_rh_localidades l
JOIN tb_usuarios u ON u.id = @approved_actor_id
WHERE l.id = @approved_locality_id
  AND @approved_locality_id IS NOT NULL
  AND @approved_cadence IN ('SEMANAL', 'QUINCENAL')
  AND @approved_effective_from IS NOT NULL
  AND @approved_actor_id IS NOT NULL
  AND NULLIF(TRIM(@approved_reason), '') IS NOT NULL
  AND ((@approved_cadence = 'SEMANAL'
        AND DAYOFWEEK(@approved_effective_from) = 5)
    OR (@approved_cadence = 'QUINCENAL'
        AND DAYOFMONTH(@approved_effective_from) IN (1, 16)))
  AND NOT EXISTS (
      SELECT 1 FROM op_rh_checador_periodicidad_version existing
      WHERE existing.localidad_id = l.id
  );

SELECT ROW_COUNT() AS inserted_rows;
SELECT localidad_id, revision_no, periodicidad, vigencia_desde,
       responsable_usuario_id, registrada_en_utc, motivo
FROM op_rh_checador_periodicidad_version
WHERE localidad_id = @approved_locality_id
ORDER BY revision_no;

-- Verificar 1 inserted_rows y la fila exacta aprobada antes de decidir.
-- COMMIT;   -- únicamente después de revisión y aprobación
-- ROLLBACK; -- opción segura mientras se revisa el resultado
```

El hash `PER02C-INITIAL` identifica el origen del seed manual; no es una petición generada
por la UI. Para cualquier cambio o alta administrativa posterior, usar la pantalla, que
aplica autorización, bloqueo por localidad, revisión esperada, idempotencia de solicitud y
lectura posterior. No inicializar en lote las localidades quincenales candidatas.

## Adscripciones: dry-run y flujo futuro

La tabla `op_rh_personal_localidad_version` es la fuente de membresía histórica; la cobertura
temporal de `op_rh_v2_worker_workplace_coverage_versions` no la sustituye. El dry-run de
solo lectura se ejecuta mediante `tests/checador_per02b_membership_dry_run.sql`.

El dry-run local real, agregado y sin escrituras, se recalculó el 9 de diciembre de 2026
(corte UTC: `2026-12-10 01:58:06.373567`) siguiendo la semántica de `supersedes_id` del
resolvedor canónico. Detectó 281 personas activas, ninguna sin localidad canónica única,
195 activas sin historial, cero trabajadores con múltiples raíces efectivas y una
discrepancia entre el `id_estacion` actual y la raíz efectiva de su historial. La consulta
anterior contaba filas abiertas sin excluir las que ya habían sido sustituidas; por eso
presentó esa discrepancia como dos adscripciones efectivas.

| Localidad actual | Activos | Sin historial | Sin raíz efectiva | Raíces múltiples | No coincide con `id_estacion` |
|---|---:|---:|---:|---:|---:|
| Interlomas | 47 | 0 | 0 | 0 | 1 |
| Palo Solo | 21 | 0 | 0 | 0 | 0 |
| San Agustín | 26 | 26 | 26 | 0 | 0 |
| Gasomira | 28 | 28 | 28 | 0 | 0 |
| Valle de Guadalupe | 21 | 21 | 21 | 0 | 0 |
| Esmegas | 42 | 42 | 42 | 0 | 0 |
| Xochimilco | 35 | 35 | 35 | 0 | 0 |
| Autolavado | 18 | 0 | 0 | 0 | 0 |
| Dirección de Operaciones | 9 | 9 | 9 | 0 | 0 |
| Departamento Gestión | 5 | 5 | 5 | 0 | 0 |
| Bosque Real | 23 | 23 | 23 | 0 | 0 |
| Departamento Mantenimiento | 3 | 3 | 3 | 0 | 0 |
| Departamento Sistemas | 1 | 1 | 1 | 0 | 0 |
| Departamento Jurídico | 1 | 1 | 1 | 0 | 0 |
| Estación demo 999 | 1 | 1 | 1 | 0 | 0 |

### Hallazgo de adscripción: Interlomas

El colaborador interno `worker_id=1009` tiene `op_rh_personal.id_estacion=1` (Interlomas).
Su historial contiene:

| Versión | Localidad | Vigencia UTC | Registrada UTC | `recorded_by` | `supersedes_id` |
|---:|---|---|---|---:|---:|
| 6 | Interlomas (1) | Desde `2026-11-04 23:48:33.964012`; sin fin | `2026-11-04 23:48:33.964058` | 19 | NULL |
| 71 | Autolavado (9) | Desde `2026-11-06 06:00:00.000000`; sin fin | `2026-11-06 17:17:28.000000` | NULL | 6 |

El resolvedor devuelve `RESOLVED_SINGLE` con la versión 71 en Autolavado; la versión 6
está sustituida y no es una segunda raíz vigente. El motivo de la versión 71 dice
“Membresía QA autorizada para pruebas funcionales de M03 en Autolavado”. Por tanto, el
hallazgo confirmado es un registro QA que quedó como raíz efectiva y no coincide con el
`id_estacion` actual de Interlomas, no dos membresías efectivas simultáneas. La fila QA no
tiene `recorded_by`; el registro no permite atribuirla a una cuenta.

No modificar ni borrar las versiones 6 o 71. La corrección propuesta es confirmar que la
prueba M03 ya terminó y que Interlomas es la adscripción efectiva aprobada; después, usar
una intervención append-only autorizada que sustituya la raíz QA, con fecha efectiva y
responsable aprobados, y volver a ejecutar el resolvedor y el dry-run. No deducir esos
valores de las fechas QA.

La propuesta de inicialización por adscripción debe limitarse a personas activas con
`estado=1`, sin ninguna versión histórica, localidad canónica única y no demo. Las personas
que ya tienen historia o conflicto quedan fuera del `INSERT` y requieren conciliación
manual. El corte de vigencia y el responsable siguen pendientes de aprobación; no se
infieren fechas anteriores.

Plantilla de SQL propuesta, no ejecutada. En el esquema local la tabla usa `worker_id INT`,
`workplace_id INT`, `valid_from_utc DATETIME(6)`, `recorded_at_utc DATETIME(6)`, `recorded_by
INT`, `reason VARCHAR(500)` y `supersedes_id INT UNSIGNED`. Los `NULL` hacen que la plantilla
sea un no-op hasta que se reemplacen por valores aprobados. Debe ejecutarse en la misma
transacción institucional que se autorice y solo después de revisar el conteo previo:

```sql
SET @approved_cutover_utc = NULL; -- fecha y hora aprobadas expresamente
SET @approved_actor_id = NULL;    -- usuario institucional autorizado
SET @approved_reason = NULL;      -- motivo aprobado

START TRANSACTION;

INSERT INTO op_rh_personal_localidad_version
    (worker_id, workplace_id, valid_from_utc, valid_to_utc,
     recorded_at_utc, recorded_by, reason, supersedes_id)
SELECT p.id, p.id_estacion, @approved_cutover_utc, NULL,
       UTC_TIMESTAMP(6), @approved_actor_id, @approved_reason, NULL
FROM op_rh_personal p
JOIN op_rh_localidades l ON l.id = p.id_estacion
WHERE @approved_cutover_utc IS NOT NULL
  AND @approved_actor_id IS NOT NULL
  AND NULLIF(TRIM(@approved_reason), '') IS NOT NULL
  AND p.estado = 1
  AND p.id_estacion NOT IN (8, 19, 23, 999)
  AND NOT EXISTS (
      SELECT 1 FROM op_rh_personal_localidad_version h WHERE h.worker_id = p.id
  )
  AND (SELECT COUNT(*) FROM op_rh_localidades x WHERE x.id = p.id_estacion) = 1;

-- Revisar el conteo y confirmar solo después de comparar con el dry-run aprobado.
-- COMMIT; -- aprobación requerida
-- ROLLBACK; -- conservar como opción mientras se revisan resultados
```

Esta plantilla no resuelve trabajadores con una raíz de historial distinta de
`op_rh_personal.id_estacion`, no toca las localidades especiales 8/19/23 ni la demo 999,
no altera historial existente y no registra cobertura temporal. Altas, traslados y bajas deben seguir
escribiendo la nueva versión en la misma transacción del flujo institucional que las
autoriza; eso requiere una fase independiente.

### Flujos institucionales auditados (solo lectura)

- `ControlDocumentosPersonalService::addPersonal()` crea `op_rh_personal`, agrega una
  versión canónica mediante `WorkerWorkplaceAssignmentVersionService` y verifica su
  lectura dentro de la transacción de alta.
- `FormatosService::aplicarAltaPersonal()` crea personal y el registro de acceso, pero no
  agrega una versión a `op_rh_personal_localidad_version`.
- `FormatosService::aplicarReestructuracionPersonal()` cambia `op_rh_personal.id_estacion`
  directamente, sin una versión de adscripción.
- `ControlDocumentosPersonalService::editPersonal()` también actualiza `id_estacion`
  directamente; no cierra ni agrega versiones de adscripción.
- `FormatosService::aplicarBajaPersonal()`,
  `ControlDocumentosPersonalService::deletePersonal()` y
  `ListaNegraService::agregar()` marcan la persona inactiva, pero no cierran una versión
  vigente de adscripción. `addBajaPersonal()` registra el trámite; su aprobación operativa
  debe revisarse junto con `aplicarBajaPersonal()` antes de diseñar el cierre histórico.
- No se encontró una operación de reactivación en estos flujos: `aplicarAltaPersonal()` crea
  otra fila activa y no agrega historial; `editPersonal()` no modifica el estado, pero sí
  puede cambiar la localidad directamente.

Por tanto, no se puede afirmar que el historial se mantenga en todas las altas, traslados y
bajas. La futura integración debe cubrir los flujos autorizados anteriores en su misma
transacción, definir la fecha efectiva de cada movimiento y preservar el historial ya
existente. Esta auditoría no modifica esos módulos.

## MariaDB y reversión

La migración usa `INT` firmado en sus referencias a `op_rh_localidades.id` y `tb_usuarios.id`,
según el esquema local observado. Se probó en MariaDB local 11.8.8. MariaDB 10.11 no está
instalado ni disponible como imagen local verificada; antes de cualquier despliegue se debe
ejecutar la prueba aislada indicada en `PER02B_MIGRATION_OPERATIONS.md` con esa versión.
La reversión conserva filas: deshabilitar rutas/código primero. Solo se permite eliminar
tabla y triggers si una consulta confirma cero registros y hay autorización expresa.

El esquema, las consultas de instalación/verificación y la prueba MariaDB desechable se
documentan en [PER02B_MIGRATION_OPERATIONS.md](PER02B_MIGRATION_OPERATIONS.md). La tabla
periodo no contiene `INSERT` de clasificación; el archivo SQL de inicialización queda
separado del archivo de migración y pendiente de aprobación administrativa.
