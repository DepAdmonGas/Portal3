# CHECADOR V2 — M06 FUNCTIONAL CAPABILITY ACL RECONCILIATION ADDENDUM V1.1

**Estado:** APROBADO POR EL PROPIETARIO PARA PORTAL3 M06  
**Aprobación:** instrucción expresa del propietario del 2026-12-07.  
**Ámbito:** autorización funcional de Incidencias M06 en Portal3.  
**Contratos relacionados:** P3-G V1.0 §11.2; `CHECADOR_V2_M06_FUNCTIONAL_CAPABILITY_ACL_RECONCILIATION_ADDENDUM_V1.0.md`; `CHECADOR_V2_M06_PORTAL3_SQL_FULL_LIFECYCLE_ADDENDUM_V1.0.md` §4.  
**Freeze:** no modifica Architecture Freeze V1.0, J1, J2, API, Lector ni MariaDB.

## 1. Decisión y precedencia

Esta versión amplía la reconciliación funcional M06 aprobada en V1.0. Para M06 en Portal3, las capacidades de ciclo de vida se autorizan por puesto institucional y por el acceso/scope canónico existente de Checador. No requieren los módulos físicos `checador-v2-incidencias-resolucion` ni `checador-v2-incidencias-autorizacion`.

Esta decisión sustituye únicamente para M06 en Portal3 las referencias a esos grants físicos de P3-G §11.2 y de M06 SQL Full Lifecycle V1.0 §4. Los contratos históricos permanecen intactos como evidencia. No altera permisos generales de Recursos Humanos, el resolver global de permisos ni la autorización de otros módulos.

## 2. Matriz de capacidades

| Capacidad | Puestos autorizados | Alcance |
|---|---|---|
| `READ` | 6 Encargado, 13 Dirección | Localidad permitida por el acceso existente a Checador. |
| `CREATE` | 6 Encargado | M11 decide si el registro queda directo o pendiente de autorización. |
| `CREATE_REVISION` | 6 Encargado | Corregir datos mediante una nueva revisión; no concede autorización final. |
| `RESOLVE` | 6 Encargado | Registrar una resolución para revisión; no concede autorización final. |
| `AUTHORIZE` | 13 Dirección de Operaciones | Solo estados y transiciones autorizados por M06/M11. |
| `REJECT` | 13 Dirección de Operaciones | Solo estados y transiciones autorizados por M06/M11. |
| `REVOKE` | 13 Dirección de Operaciones | Revocar/cancelar solo estados y transiciones autorizados por M06/M11. |

Encargado no puede autorizar, rechazar ni revocar. Dirección no puede registrar, corregir ni resolver incidencias mediante estas capacidades M06.

## 3. Validación obligatoria en servidor

Cada lectura o mutación M06 vuelve a comprobar:

- Sesión autenticada y usuario institucional activo (`estatus = 0`).
- Acceso institucional existente a Recursos Humanos/Checador, sin utilizar `recursos-humanos.editar` como permiso de M06.
- Puesto institucional exacto conforme a §2; no se confía en el nombre visible ni en valores enviados por el navegador.
- Localidad canónica incluida en el alcance que resuelve el servicio institucional de Checador.
- CSRF para mutaciones, revisión esperada, estado y transición válida, actor, motivo/evidencia conforme a la operación, reglas contra autoautorización, transacción, historial append-only y lectura posterior.
- Regla M11 efectiva para el tipo y periodo. Una regla configurada como pendiente requiere decisión separada de Dirección. Un JSON histórico `NULL` mantiene el tratamiento conservador definido en el contrato M06; nunca concede autorización directa.

La interfaz obtiene sus acciones de la misma autorización funcional del servidor. Un POST directo repite todas las comprobaciones; ocultar o alterar controles del navegador no cambia la capacidad.

## 4. Persistencia y límites

La persistencia M06 y sus transiciones no cambian. Portal3 conserva el escritor SQL ya aprobado, revisiones append-only, auditoría, idempotencia y readback. Esta addenda no autoriza tablas, migraciones, grants, filas ACL, módulos de permisos, escrituras en evaluaciones del motor, marcaciones, cambios API/Lector ni otros escritores.

## 5. Conciliación de V1.0

V1.0 permanece inmutable. En M06, su §4 se amplía: las autorizaciones funcionales descritas en §2 de esta versión reemplazan la exigencia de namespaces físicos para `RESOLVE`, `AUTHORIZE`, `REJECT` y `REVOKE`. Las condiciones de identidad activa, acceso institucional, localidad canónica y validación del servidor de V1.0 continúan vigentes.
