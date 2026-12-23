# M06 — Persistencia de responsabilidades por localidad AUTH-02B

**Estado:** candidato local AUTH-02B; implementación aislada, sin activación operativa.
**Aprobación funcional:** decisiones AUTH-01/AUTH-02 expresamente aprobadas por el propietario.
**Compatibilidad:** complementa M06 ACL V1.1; no modifica su matriz activa ni habilita AUTH-03.
**Architecture Freeze V1.0, API runtime, Lector, J1/J2 y M11:** sin cambios.

## 1. Alcance

La configuración se almacena por localidad canónica `op_rh_localidades.id`, acción y, opcionalmente, tipo de incidencia. Las cinco acciones son `CREATE`, `REVISE`, `APPROVE`, `REJECT` y `REVOKE`. Cada versión publicada es un snapshot completo que debe incluir las cinco reglas generales; las reglas por tipo son opcionales y prevalecen sobre la general en ese snapshot.

`CONFIGURE` sólo autoriza administrar la configuración. No concede ninguna acción operativa. Una selección nunca sustituye el grant efectivo de la capacidad correspondiente, la cuenta activa, el acceso institucional o el alcance de localidad. AUTH-02B persiste y lee configuración; la decisión integrada de permiso y su transición M06 siguen reservadas a AUTH-02C/AUTH-03.

## 2. Modalidades

- `POSITION`: basta coincidencia con cualquiera de los puestos seleccionados.
- `USER`: basta coincidencia con cualquiera de las cuentas seleccionadas.
- `POSITION_AND_USER`: se requiere simultáneamente una coincidencia de puesto y una de usuario.
- Cada conjunto que la modalidad requiere debe ser no vacío. Las selecciones duplicadas, inactivas o inexistentes se rechazan; una cuenta conserva un único puesto vigente. No se crean múltiples puestos para una cuenta.
- El permiso efectivo institucional y el alcance de la localidad se vuelven a comprobar al ejecutar la operación. La selección de un suplente conserva exactamente esos controles.

## 3. Vigencia, precedencia y transición explícita

Las fechas son UTC y forman intervalos semiabiertos. Una versión puede declarar `effective_until_utc`; cuando no lo hace, su final se deriva del inicio de la siguiente versión. La fecha efectiva final es el menor entre la fecha declarada y el inicio de la siguiente versión. No se actualiza ni cierra una versión anterior. Las publicaciones deben ser estrictamente posteriores al inicio anterior y no pueden comenzar antes de su fecha final declarada.

Una versión futura no sustituye la vigente antes de su inicio. Al llegar al final exclusivo declarado sin una sucesora vigente, la localidad queda `EXPIRED` y no se aplica fallback. Una regla específica de la versión efectiva prevalece sobre la general. Si la específica existe pero está mal formada o sus conjuntos son inválidos, la configuración se marca inválida y no se permite fallback. Para volver expresamente a la regla general se publica una nueva versión completa que omite esa regla específica. Las vigencias publicadas no se editan retroactivamente.

Una localidad sin versión publicada se identifica como `NOT_MIGRATED`; AUTH-02B no aplica ni combina ACL. AUTH-02C deberá conservar exactamente el fallback M06 ACL V1.1 sólo en ese estado. Una localidad que haya publicado el modelo nuevo nunca debe volver automáticamente a V1.1 si falla su configuración o almacenamiento.

## 4. Publicación y concurrencia

Cada localidad tiene una fila de control estable bloqueada con `SELECT ... FOR UPDATE`, incluida la primera publicación. Dentro de una sola transacción se valida la versión esperada, actor activo, grant `INCIDENCE_CONFIGURE`, alcance, idempotencia, selección y conjunto completo; se insertan borrador, reglas, selecciones y evidencia; se publica el borrador y se actualiza el puntero. Cualquier error revierte todas las escrituras.

La primera versión debe traer las cinco reglas generales. No se insertan grants ni configuraciones reales automáticamente. Los triggers impiden mutar o borrar versiones publicadas, sus reglas, selecciones y evidencia. La transición `DRAFT → PUBLISHED` es la única actualización permitida al encabezado y se rechaza si falta cualquiera de las cinco reglas generales, una selección compatible o evidencia de publicación.

## 5. Procedencia preparatoria para AUTH-03

La migración reserva referencias nullable desde las revisiones M06 hacia la versión de responsabilidad y la evidencia de autorización. También incorpora una tabla de evidencia y enlaces `REQUEST`/`RESULT`. La evidencia registra actor, puesto vigente, capability, grant efectivo y snapshot de sus valores, localidad, snapshot de alcance, política M11, modalidad, nota independiente, hash de idempotencia e instante UTC. No guarda tokens, credenciales ni secretos. Las revisiones históricas quedan `NULL`; no se rellenan ni reescriben.

Los snapshots documentales permiten reconstruir qué valores comprobó Portal3, pero no se denominan criptográficamente inmutables ni sustituyen la bitácora institucional. Los registros nuevos quedan protegidos contra UPDATE/DELETE mediante triggers y relacionan los objetos institucionales por FK donde existe catálogo canónico.

## 6. Propiedad de migración y no duplicación

El API repository es el propietario único del DDL compartido `op_rh_v2_*`, incluidas las nuevas tablas y las tres referencias nullable en `op_rh_v2_incidencias_revisiones`. Portal3 es el propietario del servicio de persistencia y su contrato de operación. La migración única está en `migraciones/v2/2026_12_11_000001_create_m06_station_responsibility_persistence.sql` del API; no se replica en `database/migrations` de Portal3. AUTH-02B-FIX-01 autorizó expresamente esta excepción limitada. La migración no se aplica a bases institucionales.

El catálogo de puestos acreditado por el modelo Portal3 es `op_rh_puestos.id` (`INT(11)` signed); usuarios y localidades son `tb_usuarios.id` y `op_rh_localidades.id` (`INT(11)` signed). Grants, políticas M11, revisiones y versiones usan `BIGINT UNSIGNED`. Las FKs de la migración respetan esos tipos. No hay FK desde el registro legado a un puesto si el esquema no la posee; la selección nueva sí enlaza el catálogo `op_rh_puestos`.

## 7. No activación

No se ejecutó migración institucional ni se crearon grants, filas de control, versiones, reglas, selecciones, configuraciones de Interlomas ni procedencias históricas. No abre endpoints y no modifica las operaciones de `ChecadorAccessService`, `ChecadorAdministrativeIncidenceSqlService` ni `AdministrativeEvaluationService`. AUTH-02C debe integrar el resolvedor fail-closed; AUTH-03 debe consumir la procedencia dentro de cada operación M06 antes de activar el modelo nuevo.
