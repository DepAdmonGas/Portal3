# Checador V2 — M01 lectura canónica M11 V1.0

**Estado:** APROBADO POR EL PROPIETARIO PARA IMPLEMENTACIÓN EN PORTAL3
**Aprobación expresa:** 2026-12-04, instrucción `M01-CANONICAL-M11-READ-APPROVAL-AND-IMPLEMENTATION`
**Ámbito:** lectura de puntualidad M11 persistida para M01 Asistencia del día
**Escritura, evaluación, cálculo y cambios de datos:** NO AUTORIZADOS

## 1. Autorización y conciliación

Se autoriza a Portal3 M01 a leer los resultados M11 mediante consultas SQL parametrizadas y de solo lectura en la conexión institucional existente `default`, dentro de los perfiles de destino y preflight ya aprobados para M01. Esta autorización específica complementa `CHECADOR_V2_M01_SQL_DAILY_ATTENDANCE_READ_ADDENDUM_V1.0_PROPOSAL.md` para la proyección M11; no amplía lectores compartidos, no habilita otros módulos o entornos y no autoriza escritura, DDL, migración, grants, cambios en API/Lector, PREPROD ni despliegue.

Para esta lectura acotada, la presente adenda concilia P3-G §12.1 y P3-H §4 en cuanto al transporte: Portal3 puede leer directamente las proyecciones M11 descritas aquí, sin una nueva llamada Portal3 → API V2. API conserva la ingesta, clasificación, persistencia y propiedad de los resultados. `CHECADOR_V2_M11_AUTOMATIC_LATENESS_ADDENDUM_V1.0.md` §6 es la autoridad para la consulta y el alias canónicos. Architecture Freeze V1.0, J1, J2, P3-G y P3-H permanecen inalterados como documentos; esta excepción sólo cubre la lectura/presentación M01 definida en esta adenda.

## 2. Datos y proyección autorizados

Portal3 podrá consultar, por la identidad, estación y fecha laboral ya autorizadas en M01, las filas persistidas que relacionan:

- `op_rh_v2_jornadas_programadas`;
- la última revisión J1 en `op_rh_v2_pareos_jornada`;
- el J2 vigente en `op_rh_v2_calculos_jornada` y su segmento de llegada en `op_rh_v2_calculos_segmentos`;
- la evaluación administrativa vigente en `op_rh_v2_evaluaciones_administrativas`;
- la política M11 referenciada en `op_rh_v2_attendance_policy_versions`;
- la marcación de entrada referenciada en `op_rh_v2_marcaciones_crudas`.

Se utilizará la proyección canónica completa de M11 Automatic Lateness Addendum V1.0 §6, incluido su `CASE` para `indicacion_retardo_provisional`. Portal3 presenta los campos persistidos y ese alias; no recalcula delta, tolerancia, política, retardo, clasificación de eventos ni estados de jornada. Debe validar identidad de trabajador/localidad/fecha y coincidencia de la revisión J1, cálculo J2 y evaluación. Sólo se presenta la evaluación más reciente que referencia el J2 vigente de la J1 vigente. Evaluación ausente, obsoleta, duplicada o inconsistente no equivale a puntualidad.

La consulta de campos de una justificación sólo podrá informar `Retardo justificado` cuando el enlace, estado `ACTIVE`, revisión vigente, aprobación y aplicación persistidos cumplan el M11 §6 y la categoría tenga efecto reconocido por el contrato M06 vigente. Esta adenda no añade autoridad ni efecto a `AUTHORIZED_LATENESS` ni a ninguna otra categoría M06; si su validez contractual no puede verificarse, no se presenta como justificación.

## 3. Identidad, permisos y errores

Cada lectura revalida en servidor la sesión activa, el permiso efectivo M01, el alcance de estación/localidad canónica, la identidad del trabajador y la fecha laboral. `tb_estaciones.id`, `numlista` y `op_rh_localidades.id` permanecen identificadores distintos; el mapeo debe ser único. Las consultas son `SELECT` parametrizados por la conexión `default`, sujetas al preflight institucional y a los límites de destino ya definidos para M01. El navegador no accede a SQL.

Error SQL, esquema no disponible, permiso denegado, estación fuera de alcance, identidad dudosa, mapeo ambiguo, asociación J1/J2/evaluación inválida o lectura incompleta se conservan como error, no disponible o revisión según corresponda. Ninguno se transforma en resultado vacío confirmado ni puntualidad.

## 4. Precedencia de presentación M01

- `PROVISIONAL` con alias canónico `POSIBLE_RETARDO` se presenta como estado principal “Posible retardo” aunque la salida esté pendiente o J1/J2 indiquen sincronización incompleta ordinaria. Sigue siendo provisional y no se presenta como `RETARDO`.
- `PROVISIONAL` con `SIN_POSIBLE_RETARDO` no se presenta como retardo; conserva el resultado de asistencia existente.
- `RETARDO` persistido se presenta como “Retardo”; sólo se presenta como “Retardo justificado” si cumple §2.
- Conflicto de identidad, pareo/entrada ambigua, error crítico de sincronización, evaluación administrativa confirmada y los demás estados protegidos por P3-H conservan precedencia sobre la puntualidad.
- No se cambia la acción existente “Registrar incidencia”, su ACL, sus permisos efectivos, ni su precarga. Esta adenda no impone autorización obligatoria de Dirección ni altera las responsabilidades M06 aprobadas separadamente.

No se agregan columnas, controles, textos técnicos, mensajes de estado, dependencias ni procesos. La presentación conserva el diseño actual y no altera marcaciones ni resultados persistidos.

## 5. Verificación

La implementación M01 debe validarse con fixtures aislados de lectura SQL y renderizado HTTP para el caso provisional `POSIBLE_RETARDO`, retardo confirmado, salida pendiente/registrada, dentro de tolerancia, entrada ambigua, error crítico, FALTA confirmada, justificación contractualmente válida, evaluación obsoleta, referencias inconsistentes/duplicadas, estación fuera de alcance, permiso M01 denegado y conservación de la acción de incidencias. Los fixtures no acreditan lectura real en Plesk ni preproducción.
