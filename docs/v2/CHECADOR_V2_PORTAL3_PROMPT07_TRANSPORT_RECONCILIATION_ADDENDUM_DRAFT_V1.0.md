# CHECADOR V2 — Portal3 integración y transporte, addendum propuesto V1.0

**Estado:** BORRADOR PARA DECISIÓN DEL PROPIETARIO  
**Fecha:** 2026-12-07  
**Base:** API `8526e970a43230b9602958778ddc293800c52a74`; Portal3 `83178a653e06aac72f628b7e6ad966e675a1c322`; Architecture Freeze SHA-256 `87bf3e714f7358cbdace5c4f099573d77d9ecb9033328c706df5c5295304fd85`.

Este documento no cambia contratos FROZEN, API, Lector, base de datos, permisos efectivos ni transporte activo. Su aprobación formal es requisito para activar el alcance que aquí se propone.

## 1. Transporte y propiedad

El flujo operativo acordado es Lector → API/Motor → MariaDB → Portal3. Portal3 presenta proyecciones persistidas mediante conexiones SQL institucionales expresamente autorizadas. La excepción ya aprobada para el lector C01 no se extiende automáticamente a resultados administrativos, ACL o nuevos escritores.

| Clase | Propuesta | Dueño |
|---|---|---|
| Lectura de resultados persistidos | SELECT de evaluación administrativa vigente, incidencias ligadas, revisión vigente, aplicación vigente, versión/reglas M11, retardo objetivo, duración persistida y estados provisional/definitivo. Filas y filtros quedan limitados a jornadas dentro del alcance local ya autorizado. | API/Motor escribe e interpreta; Portal3 lee/presenta. Requiere aprobación de este addendum y permisos SQL SELECT. |
| Escrituras administrativas Portal3 | M06: altas/versiones, autorizaciones, rechazos y revocaciones append-only, con referencia M11, control de actor, alcance, transacción, idempotencia y readback, según el slice M06 publicado. | Portal3, sólo para operaciones M06 ya aprobadas. |
| Escrituras exclusivas API/Motor | Evaluación de jornada y confirmación humana FALTA en `op_rh_v2_evaluaciones_administrativas`; no hacer INSERT/UPDATE desde Portal3. | API/Motor. |
| Transferencia de escritor | Cambiar `POST /api/v2/attendance-policies` (y cualquier escritor de jornada/FALTA/descanso que se pretenda trasladar) para que deje de aceptar la operación, con corte coordinado, antes de autorizar un escritor SQL Portal3. | Requiere decisión versionada del propietario; no se habilita aquí. |

## 2. Proyección SQL diaria y semanal propuesta

Consumir la misma proyección SQL en `ChecadorJourneySqlReadService`, una vez por jornada, tanto en asistencia diaria como en la vista semanal. No invocar API HTTP, no derivar duración/horas ni modificar J1/J2/Level2/raw punches. La fila vigente de evaluación se selecciona por jornada y cálculo actual, ordenando `revision_numero DESC, id DESC`. El resultado de aplicación sólo se presenta si la evaluación actual enlaza `op_rh_v2_evaluaciones_incidencias` con una aplicación `APPLIED`, su revisión actual coincide con la revisión del maestro y la atribución/referencia de política satisface el contrato aprobado. `ACTIVE` en el maestro por sí solo no autoriza efecto.

Tablas y relaciones mínimas identificadas en API publicado:

- `op_rh_v2_jornadas_programadas` → revisión actual de `op_rh_v2_pareos_jornada` → `op_rh_v2_calculos_jornada` actual.
- Evaluación: `op_rh_v2_evaluaciones_administrativas.id_jornada_programada` y `id_calculo_jornada`; campos `estado_evaluacion`, `estado_revision_humana`, `revision_numero`, `segundos_trabajados_totales`/referencia al cálculo, `id_politica_m11` y campos B01 de actor/motivo.
- Enlace de aplicación: `op_rh_v2_evaluaciones_incidencias.id_evaluacion_administrativa`, `id_incidencia_aplicacion` → `op_rh_v2_incidencias_aplicaciones.id`, `id_incidencia_revision`, `id_jornada_programada`, `fecha_jornada_local`, `estado_aplicacion`.
- Revisión: `op_rh_v2_incidencias_revisiones.id`, `id_incidencia_maestro`, `revision_numero`, `estado_revision`, actor aprobador y `id_politica_m11`.
- Maestro: `op_rh_v2_incidencias_maestro.id`, trabajador/localidad, tipo, alcance, periodo, `estado_actual` y `revision_actual`.
- Regla aplicada: `op_rh_v2_attendance_policy_versions.id`, `policy_version`, vigencia y `incidence_authorization_rules_json`.
- Jornada P2: `op_rh_v2_calculos_jornada.segundos_trabajados_totales`, estado/revisión vigente y relaciones existentes a segmentos/deltas; no convertir `NULL` a cero.

Forma candidata de la consulta central (SQL ilustrativo para validar en esquema aislado; no activar antes de aprobar SELECT y confirmar columnas exactas del destino):

```sql
SELECT j.id AS journey_id, c.id AS calculation_id,
       e.id AS evaluation_id, e.revision_numero AS evaluation_revision,
       e.estado_evaluacion, e.estado_revision_humana,
       c.estado_calculo, c.segundos_trabajados_totales,
       pol.id AS policy_id, pol.policy_version,
       pol.incidence_authorization_rules_json,
       ia.id AS application_id, ia.estado_aplicacion,
       ir.id AS incidence_revision_id, ir.revision_numero AS incidence_revision,
       ir.estado_revision, im.tipo_incidencia, im.estado_actual, im.revision_actual
FROM op_rh_v2_jornadas_programadas j
JOIN op_rh_v2_pareos_jornada p ON p.id_jornada_programada=j.id
 AND p.revision_numero=(SELECT MAX(p2.revision_numero)
   FROM op_rh_v2_pareos_jornada p2 WHERE p2.id_jornada_programada=j.id)
JOIN op_rh_v2_calculos_jornada c ON c.id_pareo_jornada=p.id
 AND c.revision_numero=(SELECT MAX(c2.revision_numero)
   FROM op_rh_v2_calculos_jornada c2 WHERE c2.id_pareo_jornada=p.id)
LEFT JOIN op_rh_v2_evaluaciones_administrativas e ON e.id=(
 SELECT e2.id FROM op_rh_v2_evaluaciones_administrativas e2
 WHERE e2.id_jornada_programada=j.id AND e2.id_calculo_jornada=c.id
 ORDER BY e2.revision_numero DESC,e2.id DESC LIMIT 1)
LEFT JOIN op_rh_v2_attendance_policy_versions pol ON pol.id=e.id_politica_m11
LEFT JOIN op_rh_v2_evaluaciones_incidencias ei ON ei.id_evaluacion_administrativa=e.id
LEFT JOIN op_rh_v2_incidencias_aplicaciones ia ON ia.id=ei.id_incidencia_aplicacion
 AND ia.id_jornada_programada=j.id AND ia.fecha_jornada_local=j.fecha_jornada_local
LEFT JOIN op_rh_v2_incidencias_revisiones ir ON ir.id=ia.id_incidencia_revision
LEFT JOIN op_rh_v2_incidencias_maestro im ON im.id=ir.id_incidencia_maestro
WHERE j.id_estacion=:authorized_workplace_id
 AND j.fecha_jornada_local BETWEEN :start_date AND :end_date
 AND (:worker_id IS NULL OR j.id_personal=:worker_id)
ORDER BY j.fecha_jornada_local,j.id_personal,j.id;
```

El adaptador sólo debe transportar estados/valores persistidos, conservar historial y distinguir `schema_unavailable`, `sql_unavailable`, ausencia de evaluación y evaluación sin incidencias. Retardo autorizado, salida anticipada y comisión salen del estado administrativo aplicado en evaluación más evidencia vigente y procedencia requerida, no de un recálculo Portal3. Las horas son únicamente los segundos persistidos por P2. La ampliación semanal reutiliza exactamente este lector y no suma o recalcula jornadas en Portal3.

## 3. M11: escritor único y corte necesario

La UI preparada muestra las seis reglas desde `AttendancePolicyVersion` SQL y queda de sólo lectura. Las claves solicitadas `checador.configuracion.leer`, `checador.configuracion.retardo_incidencias.editar` y `checador.configuracion.incidencias_autorizacion.editar` requieren verificación/alta efectiva; la migración API publicada sólo concede la última a puesto 13. No se infiere autorización a partir del puesto por sí solo.

La versión candidata no crea una segunda escritura. Hoy el escritor canónico es API `POST /api/v2/attendance-policies`; el endpoint acepta versión prospectiva, concurrencia, idempotencia, auditoría/readback. Para transferirlo a Portal3, el propietario debe aprobar en una versión contractual: (1) deshabilitar ese POST en API y devolver error estable sin persistir; (2) documentar un único servicio SQL Portal3 con transacción, locking/concurrencia optimista, validación de las seis reglas y vigencia local prospectiva; (3) idempotencia por localidad/actor/clave, auditoría inmutable y lectura de readback; (4) compatibilidad y plan de corte coordinado, sin dos escritores activos. Hasta entonces, la UI de reglas es sólo lectura y no inicializa políticas reales.

## 4. FALTA, descanso y permisos

B01 conserva actor usuario/puesto, motivo humano e idempotencia hash en la evaluación. La confirmación final de FALTA sigue siendo exclusiva de API/Motor; la migración B01 no concede escritura SQL a Portal3 ni crea una categoría M06. Sin endpoint o addendum SQL aprobado para solicitar/revisar, Portal3 no escribirá evaluación ni ofrecerá una confirmación que simule éxito. Encargado puede consultar; Dirección necesita identidad activa, ACL efectiva, alcance, motivo, idempotencia e historial en el propietario autorizado.

La migración API 000003 concede la clave específica de excepción retrospectiva a Dirección, pero no transfiere la escritura del horario al SQL Portal3. La programación ordinaria existente se conserva. No se habilita excepción retrospectiva desde Portal3 hasta aprobar la fuente de escritura, precondición de versión, motivo y auditoría. Descanso trabajado requiere además una operación diferenciada que no equivale a cambiar retrospectivamente el horario ni a autorizar marcaciones.

## 5. Decisión única solicitada

**Aprobar o rechazar en un acto versionado** (a) SELECT Portal3 de la proyección de §2 sobre las tablas/columnas enumeradas, con SELECT únicamente y alcance por localidad; y (b) el corte futuro del escritor M11 conforme a §3. Para FALTA y excepción retrospectiva, indicar expresamente si se mantiene la propiedad API/Motor o se autoriza una transferencia separada; no se incluye transferencia implícita. La aprobación debe precisar permisos SQL mínimos y vigencia del contrato. Mientras no se apruebe, M11 permanece de sólo lectura en UI y no se activa proyección administrativa nueva, FALTA ni escritor de descanso.
