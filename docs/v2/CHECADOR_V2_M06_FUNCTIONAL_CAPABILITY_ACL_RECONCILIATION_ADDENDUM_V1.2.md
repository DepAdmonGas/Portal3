# CHECADOR V2 — M06 FUNCTIONAL CAPABILITY ACL RECONCILIATION ADDENDUM V1.2

**Estado:** Implementación propuesta en Portal3 local para validación funcional del propietario. No publicada ni desplegada.  
**Ámbito:** elegibilidad funcional de M06 en Portal3, con acceso efectivo, alcance canónico y autorización de responsabilidad.  
**Precedencia:** conserva V1.1 como contrato histórico. Esta versión sustituye únicamente la matriz de M06 en Portal3 cuando el código que la implementa sea aceptado y publicado.  
**Límites:** no modifica Architecture Freeze V1.0, API, Lector, J1, J2, M11, persistencia, ACL institucional ni datos.

## 1. Matriz de elegibilidad

La elegibilidad por puesto define qué concesiones M06 puede recibir un principal. No crea concesiones, no sustituye el acceso institucional a Recursos Humanos/Checador y no otorga alcance geográfico.

| Capacidad M06 | Asistente Administrativo (7) | Encargado (6) | Dirección de Operaciones (13) |
|---|---:|---:|---:|
| Consultar incidencias | Sí | Sí | Sí |
| Crear incidencias | Sí | Sí | No |
| Corregir incidencias | Sí | Sí | No |
| Autorizar incidencias | No | Sí | Sí |
| Rechazar incidencias | No | Sí | Sí |
| Revocar incidencias | No | Sí | Sí |
| Configurar responsabilidades | No | No | Sí |
| Configurar política de autorización M11 | No | No | Sí |

La capacidad histórica `RESOLVE` de V1.1 permanece disponible únicamente en la ruta heredada no migrada y se limita al puesto 6 con concesión efectiva de corregir incidencias. En localidades con responsabilidades versionadas, `RESOLVE` sigue rechazado por no formar parte del contrato nuevo.

Las capacidades de aprobar, rechazar y revocar requieren la concesión M06 efectiva correspondiente y una responsabilidad efectiva aplicable a localidad, tipo y vigencia cuando el modelo versionado esté activo. M11 determina si una incidencia se aplica directamente o requiere autorización. Una modalidad de aplicación directa permitida por M11 no fabrica una segunda aprobación.

El resolvedor M06 verifica la elegibilidad del puesto antes de considerar la concesión o la regla publicada. Una regla configurada o un grant histórico residual no puede habilitar una acción que la matriz excluye.

## 2. Resolución efectiva y herencia

Las capacidades se resuelven con `ChecadorV2PermissionService`, incluyendo concesión por puesto, excepción individual, precedencia de denegación, vigencia UTC y cierre ante esquema o consulta no verificables. La interfaz administrativa solo muestra elegibilidad; no concede permisos por aparecer en el catálogo.

La lectura también requiere la capacidad efectiva `checador.incidencias.leer`. Las operaciones de crear, corregir y transición exigen además su capacidad efectiva específica. Una concesión por puesto se hereda conforme al modelo existente, y una excepción individual continúa prevaleciendo.

## 3. Alcance de localidad

Cada lectura y escritura vuelve a resolver en servidor la sesión activa, la ACL institucional de Recursos Humanos/Checador y la localidad canónica. La concesión funcional M06 no agrega filas de ACL, no cambia adscripciones y no amplía el alcance a estaciones adicionales.

Para el puesto 7 sin fila activa en `tb_multiestacion_puesto`, el resolver existente limita la estación a `tb_usuarios.id_gas`, si su mapeo es único, está permitido por la configuración activa de Checador y la ACL explícita de submódulo autoriza a ese principal. Si falta esa ACL, la operación se deniega. No se interpreta la falta de fila como alcance global ni se crea una asignación automáticamente.

## 4. Compatibilidad AUTH-02C

La ruta heredada solo se usa cuando el resolvedor de responsabilidades devuelve exactamente `NOT_MIGRATED`. En ese caso se aplican la misma matriz de puestos, la ACL institucional y de localidad, y las concesiones efectivas con vigencia para lectura y acción. Una concesión ausente, denegada, futura, vencida o no verificable produce denegación. No se recurre al fallback por esquema parcial, configuración inválida, vencida, futura o indisponible.

La acción histórica `RESOLVE` de V1.1 se conserva exclusivamente por esta ruta heredada: únicamente puesto 6, con concesión efectiva de lectura y corrección y alcance Checador vigente. Una localidad con configuración versionada efectiva continúa rechazando `RESOLVE`.

En localidades migradas se requieren tanto la capacidad M06 efectiva como la responsabilidad M06 efectiva. El fallback heredado no elimina esta exigencia ni convierte una concesión en responsabilidad.

## 5. Separación de responsabilidades y conservación

Se conserva la prevención de autoaprobación del solicitante, el actor real de cada revisión, el control de CSRF, la transacción, el historial append-only, la idempotencia, el readback y los controles de estado existentes. Autorizar una incidencia no altera las marcaciones biométricas originales.

V1.1 permanece intacta como evidencia histórica. Esta V1.2 no autoriza concesiones automáticas, cambios en grants existentes, alteraciones de ACL, migraciones, escritura en API/Plesk ni activación institucional.
