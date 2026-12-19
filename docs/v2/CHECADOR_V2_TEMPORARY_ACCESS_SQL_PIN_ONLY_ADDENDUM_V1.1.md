# Checador V2 — Addendum contractual M08: administración SQL y PIN-only V1.1

**Estado:** RATIFICADO POR EL PROPIETARIO; publicación y corte coordinado pendientes.
**Versión:** V1.1.
**Fecha de ratificación:** 2026-12-02.
**Ámbito exclusivo:** operaciones administrativas de Acceso Temporal M08 en Portal3.
**Contratos históricos:** se conservan sin edición; este addendum establece la excepción M08 indicada abajo.

## Aprobación expresa del propietario

> “Autorizo la arquitectura SQL definitiva de M08, la conciliación contractual y la custodia protegida compartida de las claves HMAC de búsqueda entre Portal3 y API. Continuemos con la publicación y preparación del corte coordinado.”

La aprobación autoriza la arquitectura M08 descrita aquí, su conciliación contractual y la preparación de publicación/corte. No acredita cambios remotos en Plesk, custodia ya configurada, despliegue ni ejecución del corte.

## 1. Arquitectura y autoridad por operación

MariaDB es la fuente compartida de estado persistido. El navegador sólo se comunica con Portal3.

| Operación | Autoridad de escritura/decisión | Transporte y límite |
| --- | --- | --- |
| Emitir PIN directo `MANAGER_DIRECT` | Portal3 | SQL mediante la conexión institucional habitual; sin HTTP a API para emitir. Persiste hash bcrypt y digest de búsqueda HMAC V1.1. |
| Autorizar solicitudes pendientes `LECTOR_REQUEST` o `LEGACY_V1` | Portal3 | SQL transaccional; revalida actor, permisos, estación, identidad, estado, vigencia, capacidad y origen. La autorización no cambia el origen. |
| Rechazar solicitudes y cancelar solicitudes o PIN autorizados | Portal3 | SQL transaccional, actualización condicional, auditoría y lectura posterior. No cancela una autorización ya consumida. |
| Consultar cola e historial administrativo M08 | Portal3 | SQL autorizado y limitado por la estación/localidad del usuario; no expone hash, HMAC ni PIN recuperable. |
| Crear solicitud originada por el Lector | API | Device Auth, identidad y dispositivo conforme al contrato actual. El selector humano no bloquea este flujo. |
| Validar y consumir PIN; registrar intentos y aplicar uso único | API | PIN-only V1.1 verifica estación/dispositivo, vigencia y hash; consume atómicamente. El Lector conserva el flujo existente. |
| Marcaciones y operaciones propias del Lector | API/Lector conforme a sus contratos | Sin cambios en API, Lector ni sus responsabilidades. |
| Operaciones `BIOMETRIC_ALERT` | API | Excluidas de la escritura SQL de Portal3 y de esta release. La emisión por alertas permanece deshabilitada. |

El selector ya existente `CHECADOR_M08_HUMAN_WRITER` mantiene un solo escritor administrativo humano: `API` o `PORTAL3`. Un valor no reconocido falla cerrado. El modo API se conserva hasta el corte coordinado. En modo Portal3, los errores SQL no disparan fallback HTTP ni una segunda emisión.

La emisión, autorización, rechazo y cancelación de esta release no llaman a API por HTTP. El contrato de solicitudes y validación del Lector sigue vigente y no se modifica.

## 2. Conciliación contractual versionada

Este addendum no edita ni borra los documentos congelados. Suscribe la excepción específica de M08 con autorización del propietario registrada arriba.

### P3-G V1.0

Se sustituye **únicamente para las operaciones M08 enumeradas en §1** la instrucción de P3-G V1.0 §12.1: “All P3-G operations require a dedicated, authenticated server-to-server boundary (`Portal3 backend → API only`)”. Para ese ámbito M08, Portal3 backend usa SQL autorizado contra MariaDB.

P3-G V1.0 §12.2, §12.3 y el resto del contrato continúan aplicando a P3-G y a sus operaciones de incidencias/evaluación. No se autorizan llamadas desde navegador, Device Auth administrativo, cambios de ACL, ni se amplía este transporte a otros módulos. `CHECADOR_V2_ARCHITECTURE_FREEZE_V1.0.md`, los contratos de API/Lector, J1/J2 y el addendum ACL permanecen sin modificación.

### Addendum SQL M08 V1.0

Se preserva [`TEMPORARY_ACCESS_PORTAL3_SQL_AUTHORITY_ADDENDUM_V1.0.md`](TEMPORARY_ACCESS_PORTAL3_SQL_AUTHORITY_ADDENDUM_V1.0.md) como registro histórico. V1.1 sustituye solamente sus cláusulas incompatibles o marcadas como propuesta/pregunta pendiente:

| Cláusula V1.0 | Sustitución aplicable en V1.1 |
| --- | --- |
| §1, “propone transferir” y “no cambia el contrato congelado” respecto de la autoridad M08 | La transferencia de operaciones humanas M08 queda ratificada por esta aprobación; sólo se establece la excepción enumerada en §1. Las condiciones de no desplegar/no cortar sin la preparación coordinada siguen vigentes. |
| §3, autoridad Portal3 “después del corte” y responsabilidades API descritas como propuesta | La autoridad funcional queda ratificada; el modo operativo sigue API hasta corte. El reparto final por operación es la tabla de §1. |
| §5, “No hace falta secreto HMAC compartido para validar el PIN” | Se requiere compartir de manera protegida las claves de búsqueda PIN-only identificadas en §3 para emitir en Portal3 y validar en API. |
| §6, permisos “mínimos propuestos” y afirmación de que Portal3 no requiere `INSERT` en solicitudes | Se sustituye por la evidencia del propietario descrita en §4. Codex no ejecuta ni solicita GRANT/REVOKE. |
| §7, secuencia propuesta de preparación/corte | Se sustituye por la secuencia de §5. Sigue prohibido operar dos escritores humanos en paralelo; el corte aún no se ejecutó. |
| §9, preguntas de aprobación antes de implementar | La implementación local y su interoperabilidad quedan completadas según §6. Verificación operativa de Plesk, publicación y corte permanecen pendientes. |
| §10, estado de “preparación local” | Se sustituye por el estado ratificado de este documento; los contratos base e históricos citados allí permanecen preservados. |

Las cláusulas V1.0 no listadas permanecen como contexto histórico cuando no contradicen este addendum; los controles de transacción, estado terminal, expiración, concurrencia, auditoría, idempotencia y uso único siguen aplicando.

## 3. Custodia protegida de claves

El propietario autoriza compartir protegidamente, entre Portal3 y API, exclusivamente las claves del lookup PIN-only:

- `CHECADOR_TEMPORARY_PIN_LOOKUP_ACTIVE_KEY_ID`
- `CHECADOR_TEMPORARY_PIN_LOOKUP_HMAC_KEY_RING`

Sus valores no pertenecen al repositorio, logs, comandos de publicación, auditorías ni este documento. Se configurarán posteriormente en los pools autorizados de Plesk y se compararán sin revelarlos. No se generan, rotan, copian ni consultan aquí secretos reales.

Las claves `CHECADOR_TEMPORARY_PIN_ATTEMPT_ACTIVE_KEY_ID` y `CHECADOR_TEMPORARY_PIN_ATTEMPT_HMAC_KEY_RING`, y el registro de intentos, permanecen exclusivamente bajo API. No se copian a Portal3. Los identificadores y anillos de otros propósitos tampoco se comparten por esta autorización.

## 4. Evidencia de entorno aportada por el propietario

Los siguientes datos son **información del propietario**, no resultados verificados remotamente por Codex. La persistencia de variables personalizadas de los pools aún no está acreditada.

| Componente / preproducción | Evidencia proporcionada |
| --- | --- |
| Base | `bd_admongas_v2_preprod`. |
| Portal3 | Usuario `user_preprod@localhost`; el propietario reporta `ALL PRIVILEGES` sobre la base mediante patrón escapado y `WITH GRANT OPTION` existente, sin grants adicionales requeridos; PHP 8.3; `CHECADOR_M08_HUMAN_WRITER=API`; `CHECADOR_TEMPORARY_ACCESS_POSTS_ENABLED=1`; claves de búsqueda todavía no configuradas en el pool. |
| API | Usuario `checador_v2_runtime@localhost`; privilegios específicos por tabla y `USAGE` global reportados; PHP 8.4; `CHECADOR_TEMPORARY_DIRECT_ENABLED=1`; `CHECADOR_TEMPORARY_PIN_ONLY_ENABLED=1`; `CHECADOR_TEMPORARY_ALERTS_ENABLED=0`; anillos e identificadores HMAC de búsqueda e intentos presentes en el pool; `CHECADOR_M08_HUMAN_WRITER` no declarado en el archivo del pool. |
| Alertas | El propietario reporta 0 abiertas, 0 vigentes y 0 vencidas sin cerrar. Codex no consultó la base remota. Confirmar nuevamente durante el preflight del corte. |

No se consultaron secretos reales ni se realizaron lecturas remotas, cambios de configuración, DDL, `GRANT` o `REVOKE`.

## 5. Configuración y procedimiento del corte

Valores exactos después del corte:

| Runtime | Variable | Valor posterior al corte |
| --- | --- | --- |
| API | `CHECADOR_M08_HUMAN_WRITER` | `PORTAL3` |
| Portal3 | `CHECADOR_M08_HUMAN_WRITER` | `PORTAL3` |
| API | `CHECADOR_TEMPORARY_PIN_ONLY_ENABLED` | `1` |
| API | `CHECADOR_TEMPORARY_ALERTS_ENABLED` | `0` |
| Portal3 | `CHECADOR_TEMPORARY_ACCESS_POSTS_ENABLED` | `0` explícito; no afecta las mutaciones SQL del escritor `PORTAL3` y mantiene cerradas las operaciones M08 heredadas por HTTP. |

Se conserva el valor existente `CHECADOR_TEMPORARY_DIRECT_ENABLED=1` en API; el selector de escritor cierra allí las mutaciones humanas ordinarias. No se cambia la configuración ni la autoridad API de `BIOMETRIC_ALERT`; sus alertas permanecen deshabilitadas para esta release.

Antes del corte, configurar las dos claves de búsqueda autorizadas en Portal3 usando custodia protegida; confirmar sin mostrar valores que ID/anillo sean compatibles con API y cubran los PIN vigentes. Verificar por el propietario la base/esquema, la conexión, permisos efectivos ya existentes, variables persistentes en cada pool, equivalencia de ACL/alcance y cero alertas abiertas. No ejecutar GRANT/REVOKE.

Secuencia coordinada, aún no ejecutada:

1. Publicar y desplegar el candidato aprobado en Portal3; mantener Portal3 en `CHECADOR_M08_HUMAN_WRITER=API` y conservar la operación vigente hasta la ventana autorizada. No hacer cambios al API ni al Lector.
2. En la ventana, pausar las acciones humanas de Acceso Temporal y drenar solicitudes administrativas en curso. Mantener operativos los flujos de solicitud y validación del Lector.
3. En todas las instancias API, establecer `CHECADOR_M08_HUMAN_WRITER=PORTAL3` y drenar procesos. Verificar que sus rutas de autorizar, emisión directa, rechazar y cancelar no muten y respondan `503 ADMINISTRATIVE_WRITER_UNAVAILABLE`. Verificar por separado que creación de solicitudes del Lector y validación/consumo PIN-only siguen disponibles.
4. Sólo tras confirmar el cierre homogéneo del escritor API, establecer en todas las instancias Portal3 `CHECADOR_M08_HUMAN_WRITER=PORTAL3` y `CHECADOR_TEMPORARY_ACCESS_POSTS_ENABLED=0`.
5. Confirmar emisión SQL sin HTTP, autorización, rechazo, cancelación, historial, PIN-only validado y consumido una sola vez, y lectura posterior correcta. Mantener `PIN_ONLY=1`, alertas en `0` y revisar que no haya dos escritores humanos.
6. Reabrir las operaciones humanas tras el readback y la conciliación. Mantener alertas deshabilitadas; las operaciones `BIOMETRIC_ALERT` no se migran a Portal3.

`CHECADOR_TEMPORARY_ACCESS_POSTS_ENABLED` es un gate de las rutas HTTP administrativas heredadas de Portal3, separado del selector SQL. Con el escritor `PORTAL3`, Portal3 llama al servicio SQL; fijarlo en `0` evita que un camino de API quede habilitado por accidente. No apagar el PIN-only del API: el validador y consumo siguen bajo su autoridad.

## 6. Baseline funcional local

Resultado aprobado previo a este addendum: PIN-SQL-01B, PIN-SQL-02, PIN-SQL-03/04, PIN-SQL-05 y PIN-SQL-05B; **205 comprobaciones PASS, 0 FAIL** en la ejecución final reportada. Incluye el emisor Portal3 y el validador real API con la misma MariaDB aislada, emisión sin HTTP, validación y consumo de un solo uso, rechazos de reutilización, cobertura/estación/permisos, capacidad, colisiones, concurrencia e idempotencia.

Esta tarea sólo formaliza el contrato. No cambió el código funcional desde esa ejecución aprobada y no repitió las 205 comprobaciones. Estos resultados no acreditan Plesk, secretos reales, grants remotos, despliegue, navegador ni corte operativo.

La revisión del código API confirma que `TemporaryAccessV2Service::humanWriterDenial()` se aplica a autorización, emisión directa, rechazo y cancelación humanas; `CHECADOR_M08_HUMAN_WRITER=PORTAL3` deniega esas mutaciones con `503 ADMINISTRATIVE_WRITER_UNAVAILABLE`. `createRequest()` del Lector no usa ese bloqueo. `validatePin()` aplica por separado `CHECADOR_TEMPORARY_PIN_ONLY_ENABLED`, verifica el PIN y consume mediante transición condicional de `AUTHORIZED` a `USED` con `successful_validation_uuid`; el selector de escritor humano no apaga esa validación/consumo. Evidencia de pruebas existentes en el checkout del API: `tests/v2_temporary_access_human_writer_gate_tests.php`, `tests/v2_temporary_access_validation_guard_tests.php` y `tests/v2_temporary_access_direct_pin_validation_http_tests.php`. No se ejecutaron de nuevo en este cierre; la interoperabilidad local ya forma parte del baseline de 205 comprobaciones.

## 7. Reversión coordinada

No hacer rollback sobre la marcha ni habilitar ambos escritores. Pausar las acciones humanas y drenar las transacciones; luego:

1. En todas las instancias Portal3, establecer `CHECADOR_M08_HUMAN_WRITER=API` mientras `CHECADOR_TEMPORARY_ACCESS_POSTS_ENABLED=0` para cerrar mutaciones Portal3 durante el cambio.
2. En todas las instancias API, restaurar `CHECADOR_M08_HUMAN_WRITER=API` y confirmar el escritor API.
3. Sólo tras confirmar API, restaurar `CHECADOR_TEMPORARY_ACCESS_POSTS_ENABLED=1` en Portal3 y verificar que el modo Portal3 es API.
4. Reconciliar los registros y estados persistidos mediante lectura; no borrar solicitudes, hashes ni historial. Reabrir operaciones tras confirmar un único escritor.

Conservar la compatibilidad de claves de búsqueda hasta que no existan PIN vigentes emitidos con esas claves. No alterar el PIN-only ni la autoridad de consumo API durante la reversión.

## 8. Estado operativo y referencias

La publicación y el corte no se ejecutaron. Antes de considerar el corte: el propietario debe configurar protegidamente las claves de lookup en Portal3, acreditar la persistencia efectiva de variables personalizadas y verificar los valores/alcance en todos los pools; debe confirmar de nuevo alertas abiertas en cero y programar la ventana coordinada. La configuración reportada actualmente conserva API como escritor de Portal3 (`API`, gate HTTP `1`); la variable del selector API no está declarada en el archivo de pool reportado y por tanto conserva el default API hasta cambiarse.

El P3-04 de trabajo se convirtió en este addendum final; no se conserva una segunda copia borrador. El Addendum SQL M08 V1.0 y los freezes/contracts previos permanecen como historial versionado.
