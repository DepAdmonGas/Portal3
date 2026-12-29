# PROD-SYS-04 — diagnóstico de inicialización y bloqueos

**Estado:** preparación local para revisión. No autoriza ni realizó escrituras productivas.

La comparación de regresiones y el estado de compatibilidad de esta entrega quedaron actualizados en [PROD_SYS_04_FIX01_VALIDATION.md](PROD_SYS_04_FIX01_VALIDATION.md). La corrida de base de SYS04 cargó clases del candidato desde un enlace a `vendor`. FIX01 repitió la comparación con dependencias independientes y verificó PHP 8.3.38 y MariaDB 10.11.19.

## Addendum de evidencia — PROD-SYS-04-FIX01

Este addendum conserva el diagnóstico histórico que sigue abajo, pero sustituye sus conclusiones sobre la línea base y los diez fallos. La matriz, los comandos y resultados reproducibles están en [PROD_SYS_04_FIX01_VALIDATION.md](PROD_SYS_04_FIX01_VALIDATION.md).

| Evidencia | Suite institucional | Access Foundation | M11 puestos |
| --- | ---: | ---: | ---: |
| Base aislada, árbol igual al FIX04 publicado | 493/0/0 | 90/0 | 7/1 |
| Candidato SYS04 recibido antes de FIX01 | 525/10/0 | 81/9 | 7/1 |
| Candidato corregido FIX01 | 535/0/0 | 91/0 | 9/0 |

Los nueve casos Access Foundation fallidos eran regresiones del candidato SYS03, no fallos históricos de la base. La comparación anterior estaba contaminada porque el árbol extraído de base resolvía clases desde `vendor` del candidato mediante un enlace simbólico. Con árboles y dependencias independientes, seis fallos corresponden al alcance excesivo del nuevo requisito temporal de Sistemas sobre permisos de puestos preexistentes; los otros tres corresponden a sustituir el autorizador de horarios del flujo de asistencia remota por el de entrada administrativa multiestación. FIX01 separó esos contextos, mantuvo las guardas de vigencia y alcance, y pasó la suite.

La incidencia M11-PUESTOS fue distinta: el código ya no mostraba el identificador de diagnóstico al usuario, conforme al cierre UX-01, mientras una aserción antigua exigía esa mención en JavaScript. FIX01 actualizó solo esa expectativa y mantiene la comprobación del identificador en servidor, junto con autorización, CSRF, persistencia, rollback y auditoría. La base y el candidato previo registraban 7/1; FIX01 pasó 9/0.

La compatibilidad local aislada quedó verificada con PHP 8.3.38 y MariaDB 10.11.19; la diferencia de empaquetado de MariaDB se documenta en el informe FIX01. Esto no verifica el estado productivo de Esmegas. Sus dependencias de datos y configuración (ACL y administrador independiente, selector y alcance, zona autoritativa, adscripción/padrón, política y dispositivo) permanecen pendientes. El bootstrap administrativo no se ejecutó y no se concedieron permisos productivos.

## Integridad del candidato

- Base autorizada: `0c9014a3b0a9f7f8e9dddf03b982914189cfe034`.
- Rama aislada: `codex/prod-sys-02`.
- Se conservaron las implementaciones y archivos locales de PROD-SYS-02/03.
- El repositorio original permanece en `517f4fb54810a49d9c126bc499467bdfa80357f6` con sus 104 entradas locales.
- No se creó commit ni se modificó producción, API, Lector, Journey o una base operativa.

## PROD-SYS-04A — ACL inicial de Sistemas

### Contrato identificado

El ACL general de Portal3 usa `modulos`, `roles_modulos` y `usuarios_modulos`. `ModuloService::getPermiso()` aplica la concesión individual como prioridad sobre el puesto. El módulo que protege el panel es `configuracion-checador-capacidades`; su ruta institucional es `/configuracion/checador/permisos-capacidades`.

La entrada de Sistemas y las capacidades operativas son capas distintas:

1. `ChecadorPermissionGrantAdminService::actorAccess()` valida el ACL general del panel, la cuenta activa y el alcance completo del selector Checador. En contexto `SYSTEMS`, el ACL de lectura permite consultar el panel y el de edición permite mantener su catálogo; no concede una capacidad de asistencia.
2. `op_rh_v2_permission_grants` contiene las decisiones efectivas de capacidades por usuario o puesto, con concesión/denegación y vigencia. `ChecadorV2PermissionService` las resuelve; el panel registra cambios en `op_rh_v2_m11_configuration_audit`.
3. El servicio de grants prohíbe autoasignación y expansiones de privilegios del actor. Las revocaciones y cambios se realizan desde la interfaz institucional y conservan auditoría.
4. Para la entrada multiestación se necesita `checador.sistemas.consultar`, una localidad activa dentro del selector Checador y una lista multiestación explícita. La pertenencia a Sistemas por sí sola no abre el Checador.

### Diagnóstico productivo preparado

`PROD_SYS_04_READ_ONLY_PREFLIGHT.sql` contiene consultas agregadas de solo lectura. Informa identidad de destino, objetos presentes, estado del ACL general, cantidad de administradores independientes candidatos, alcance explícito, conteos de grants de entrada y dependencias de Esmegas. No imprime identificadores o nombres de empleados, cuentas, estaciones ni credenciales.

La cantidad de administradores candidatos no sustituye `actorAccess()` ni prueba que una cuenta tenga el alcance territorial completo. El propietario debe revisar esa condición mediante la interfaz autorizada. Detener el resto del preflight si la primera fila no corresponde a `admongas_portal`, MariaDB `10.11.19-MariaDB-0+deb12u1`, hostname `82e9a5d.online-server.cloud` y server ID `1`, o si falta un objeto requerido.

### Bootstrap inicial

No hay una decisión verificada que confirme que exista actualmente un administrador independiente en producción; la consulta preparada aún no se ha ejecutado allí.

Ya existe en este candidato `ChecadorSystemsCapabilityBootstrapService`, pero su guardia exige exclusivamente la base local `bd_admongas`, hostname `fedora` y MariaDB `11.8.8`. Inserta un ACL de puesto para administrar el panel y una auditoría local. No es un mecanismo productivo y no debe relajarse ni reutilizarse en Plesk. Además, conceder edición del panel a todos los miembros activos del puesto Sistemas requiere una decisión expresa sobre ese alcance.

Si el preflight no encuentra un administrador independiente, el bootstrap queda bloqueado. Hace falta designar y autorizar una identidad administradora distinta del destino, definir si el primer ACL será individual o por puesto, fijar alcance y vencimiento y aprobar el registro auditable de esa excepción. No se añadió un camino CLI/SQL que omita el ACL, no se hizo autoasignación y no se habilitó un bypass.

## PROD-SYS-04B — zonas horarias

| Fuente | Función observada | Lectores | Escritura / UI |
| --- | --- | --- | --- |
| `op_rh_v2_localidades_zonas_horarias` (`id_localidad`, `timezone_iana`, `valido_desde`, `valido_hasta`) | Fuente V2 que los lectores Portal3 consultan para fechas locales, programación y vigencias; los intervalos se resuelven con inicio inclusivo y fin exclusivo, y se requiere exactamente una zona IANA aplicable. API conserva la propiedad de la fuente de configuración V2. | Servicios de asistencia, horarios, política, incidencias, reportes y Journey. | No existe una pantalla Portal3 comprobada para publicar sus versiones. No se añadió writer ni se alteró API/Journey. |
| `op_rh_localidad_timezone_version` (`workplace_id`, `valid_from_utc`, `recorded_at_utc`, `supersedes_id`, etc.) | Tabla distinta, definida por `scripts/migrate_workplace_timezone_versions.php` como migración local/demo. La clase de modelo existe, pero no se encontró un consumidor de aplicación que la use como autoridad de producción. | No se encontró lectura operativa de aplicación en este checkout. | La migración solo permite aplicar contra host local/demo. No sincroniza con la fuente V2 y no es una interfaz de producción. |

No se selecciona la segunda tabla como respaldo ni se copia su historial a V2. La zona guardada en una política M11 es parte de esa versión, no reemplaza la resolución actual de zona por localidad. Como las fechas laborales, jornadas nocturnas, programación y Journey dependen de sus propios contratos, publicar una nueva zona o armonizar proyecciones requiere acuerdo del owner de la fuente y de Journey. Esmegas no recibe una zona supuesta. No se reinterpretan marcaciones históricas.

**Resultado:** no existe UI de configuración segura disponible para Esmegas en Portal3. Queda pendiente un contrato de escritura V2, fecha efectiva, auditoría, propietario y revisión del efecto entre componentes.

## PROD-SYS-04C — padrón y adscripción canónica

`op_rh_personal` conserva la ficha vigente del trabajador y su `id_estacion` actual. La pertenencia histórica/effective-dated que usa Checador se resuelve desde `op_rh_personal_localidad_version` con `WorkerWorkplaceAssignmentResolver`; no se infiere el pasado de `id_estacion`.

Existe el escritor append-only `WorkerWorkplaceAssignmentVersionService::appendVersion()`. Serializa por trabajador, conserva historial, valida la localidad y rechaza intervalos superpuestos. No aplica autorización por sí solo. El único caller de negocio encontrado en este ámbito es `ChecadorRemoteAttendanceService::confirmWorkplaceAssignment()`: deriva la localidad del `id_estacion` RH actual, solo acepta una persona sin historial efectivo y escribe desde el instante actual dentro del flujo de vinculación de asistencia remota. No es un inicializador colectivo, no acepta una fecha de corte aprobada y no ofrece preview/historial de lote.

No se encontró una capacidad ni una interfaz institucional que autorice un administrador a asignar de forma colectiva el padrón de una estación. Reusar directamente el writer de bajo nivel desde una pantalla dejaría sin contrato de autorización, revisión y separación de responsabilidades. La UI de inicialización solicitada queda bloqueada; no se añadieron escrituras.

Antes de esa UI se necesita una decisión institucional sobre quién puede inicializar el padrón, qué fecha efectiva futura o actual puede elegir, qué fuente de personal activo se valida y quién revisa inconsistencias. Los registros con historia, cruces, sustituciones o intervalos solapados deben quedar fuera del lote para conciliación explícita. No usar datos de `tests/checador_per02b_membership_dry_run.sql` como evidencia productiva.

## PROD-SYS-04D — periodicidad y primera política de asistencia

### Periodicidad

`ChecadorPayrollPeriodConfigurationService` conserva versiones en `op_rh_checador_periodicidad_version`. La lectura por fecha distingue `configured`, `history_invalid`, `unconfigured` y `legacy_compatibility`. El fallback de compatibilidad heredada no prueba que exista una versión institucional aprobada. La escritura agrega una versión, valida idempotencia, revisión, límite de periodo y fecha efectiva prospectiva. La autorización actual de configuración está restringida al puesto Dirección de Operaciones (`13`) y al alcance Checador. No hay una fase persistida de borrador técnico y aprobación laboral separadas; Systems no puede preparar/publicar por este contrato.

### Primera política M11

La escritura actual es una versión fechada directamente en `op_rh_v2_attendance_policy_versions`, con evento en `op_rh_v2_m11_configuration_audit`. El gate de escritura requiere las dos banderas operativas ya existentes y que no sea modo demo. La edición de reglas de autorización exige además la autorización separada de Dirección; no se encontró flujo de borrador/publicación con dos actores.

El validador requiere, sin asignar valores automáticos:

- tolerancia al retardo: entero entre 0 y 120 minutos;
- plazo de incidencias: entero entre 0 y 30 días;
- umbral de posible ausencia: entero mayor que la tolerancia y hasta 1440 minutos;
- clasificación completa: `early_entry_allowed_minutes` 0–10, `duplicate_punch_window_minutes` 1–10 y `exit_priority_window_minutes` 30–120;
- cinco decisiones booleanas: `AUTHORIZED_LATENESS`, `AUTHORIZED_EARLY_DEPARTURE`, `VACATION`, `PERMISSION` y `DISABILITY`;
- zona IANA resuelta de la fuente vigente y fecha efectiva local futura.

Los rangos son límites técnicos del validador, no valores laborales aprobados. Antes de publicar se necesita aprobación laboral de cada valor, fecha efectiva y regla. El permiso base es `checador.configuracion.retardo_incidencias.editar`; para las reglas rige además `checador.configuracion.incidencias_autorizacion.editar`, limitada a Dirección. Sistemas no recibe esas facultades. No se creó una política productiva.

## PROD-SYS-04E — estado de configuración

Se añadió a la vista institucional de Configuración un resumen de consulta. Usa los datos ya leídos y permisos efectivos de la cuenta actual; no agrega consultas, rutas ni acciones. Muestra estados `Configurado`, `Pendiente`, `Inconsistente`, `No verificable` y `No aplica`.

La estación y el mapeo se marcan configurados solo cuando la estación seleccionada aparece en el alcance autorizado y el servicio de lectura resolvió una localidad. La política se resume solo con la versión que el lector reconoce como vigente. Una plantilla se marca configurada únicamente si la lectura completa confirma al menos una plantilla activa con sus segmentos; plantillas inactivas quedan pendientes y plantillas activas incompletas quedan inconsistentes. Un dispositivo requiere identificador, UUID, nombre y estado persistido conocidos; vinculación y autorización biométrica se muestran por separado y no afirman comunicación del lector. Perfiles activos solo se cuentan después de que el lector descifra y valida su usuario. La sección deja como **No verificable** la zona actual, padrón, adscripciones, periodicidad, programación de todas las personas, permisos de otro Encargado, enrolamiento de huellas y procesamiento/última comunicación porque la vista no tiene evidencia suficiente para esas afirmaciones.

La sección no muestra porcentaje, no presenta un estado general “lista para operar” y no ofrece acciones duplicadas. Las acciones institucionales existentes siguen sujetas a sus controles actuales.

## PROD-SYS-04F — ciclo de lector y huellas

| Fase | Contrato observado en Portal3 | Límite |
| --- | --- | --- |
| Registro/lectura | `ChecadorDeviceLinkSqlService::readForWorkplace()` consulta `op_rh_v2_dispositivos` dentro de la estación permitida. | Portal3 no crea un lector ficticio. |
| Perfil técnico | `checador.configuracion.lectores.leer` y `.editar` para `op_rh_localidades_perfil`; los secretos de conexión no se leen de vuelta. | No equivale a enrolamiento de huella ni activa el dispositivo. |
| Vinculación | `checador.dispositivos.vincular` emite token de un solo uso y revoca tokens pendientes; credencial activa y auditoría son estados separados. | API/Lector consume el token; Portal3 no cambia su cliente. |
| Autorización biométrica del dispositivo | `checador.dispositivos.biometria.administrar`, exige lectura del dispositivo y el grant de vinculación. | Solo autoriza el dispositivo; no registra huellas de empleados. |
| Activación | El servicio de lectura presenta el `estado` persistido; no se halló una acción Portal3 para activar el dispositivo. | La activación y su protocolo requieren owner API/Lector. |
| Enrolamiento/actualización de huella | No se encontró clave de permiso Checador ni ruta Portal3 para enrolar/actualizar huellas. | Requiere procedimiento de API/Lector y autorización laboral; fuera de esta fase. |
| Sincronización/telemetría | La vista actual informa completitud `UNKNOWN` y no cuenta con una fuente verificable de última comunicación. | No presentar estado operativo confirmado. |
| Revocación | El servicio existente revoca token, autorización biométrica o vínculo, registra auditoría e invalida PIN/sesiones administrativas asociadas. | Solo ejecutable con permisos vigentes y estación autorizada. |

PIN administrativo separado: `checador.admin_pin.emitir` y `checador.admin_pin.revocar`, ambos limitados al Encargado autorizado. No se concede PIN a Sistemas ni se confunde con la autorización biométrica.

## PROD-SYS-04G — V8C15

V8C15 era un fallo de expectativa de prueba, no una regresión del candidato. En el commit base y el candidato, `scheduleHistory()` ya entrega filtros a la vista únicamente si `readOnlyNavigation()` restauró un token de sesión. La ruta usa POST con CSRF para guardar filtros, redirige a GET con un token aleatorio y valida token, usuario, ruta y antigüedad antes de restaurarlos. El método de render vuelve a validar estación y permiso de lectura de horarios. La expectativa vieja pedía pasar `$query` solo por el método HTTP POST, anterior al contrato PRG actual.

Se cambió únicamente esa expectativa y se agregaron comprobaciones de comportamiento para restauración, vínculo a actor/ruta, expiración y descarte de localidad o parámetros arbitrarios. Se conservan los controles de lectura de programación y alcance de estación. No se cambiaron URLs para volver a poner IDs de persona o estación.

## PROD-SYS-04H — runtimes

El host tiene PHP `8.5.13`, MariaDB client/server `11.8.8` y Podman, pero no tiene `php8.3` ni MariaDB `10.11.19` instalados. `podman info` está bloqueado al intentar escribir bajo `/run/user/1000/libpod` (filesystem de solo lectura); no se modificó seguridad del sistema. No se usó PHP 8.5 ni MariaDB 11.8 como sustituto de la compatibilidad productiva.

Procedimiento reproducible pendiente para un runner efímero de CI o una VM descartable:

1. Fijar PHP `8.3.38`, extensiones PDO/MySQLi necesarias y MariaDB Server `10.11.19`; imprimir las versiones al inicio. No usar un servicio ya instalado ni exponer el servidor a la red.
2. Usar una carpeta privada de ejecución bajo `/tmp/prod-sys02-mariadb-<run-id>/` para el datadir y socket. Iniciar MariaDB con TCP deshabilitado (`skip_networking=ON`) y un schema sintético aleatorio. Confirmar por la misma conexión `VERSION()`, `@@skip_networking`, socket y `@@datadir` antes de correr pruebas.
3. Ejecutar solo desde este worktree candidato. Mantener `DB_DATABASE=codex_synthetic_no_db` y `DB_HOST=192.0.2.123` para las pruebas de render que deben omitir la rama `.env`; las suites SQLite usan bases en memoria. El test `checador_systems_admin_read_mariadb_regression.php` exige `PROD_SYS_02_TEST_SOCKET` bajo el prefijo privado y vuelve a comprobar que `skip_networking` está activo.
4. Ejecutar la suite institucional y las regresiones focalizadas enumeradas abajo. Para `checador_m11_sql_writer_mariadb_test.php`, proporcionar únicamente la guarda de aislamiento ya aprobada con `CHECADOR_API_TEST_GUARD` y la identidad de schema temporal; si esa guarda no está disponible, dejar el caso bloqueado. No omitir ni relajar sus comprobaciones.
5. Cerrar el runner efímero al finalizar y conservar como evidencia solo versiones, identidad sintética y resúmenes de resultados; nunca conservar credenciales ni fixture personal.

Comandos desde el checkout aislado:

```sh
php -v
mariadb --version
env DB_DATABASE=codex_synthetic_no_db DB_HOST=192.0.2.123 php tests/run_security_suite.php
php tests/checador_historical_schedule_validity_regression.php
php tests/checador_payroll_period_configuration_regression.php
php tests/checador_m11_attendance_policy_write_regression.php
php tests/checador_m11_device_link_sql_regression.php
php tests/checador_systems_admin_read_regression.php
php tests/checador_systems_technical_admin_regression.php
env DB_DATABASE=codex_synthetic_no_db DB_HOST=192.0.2.123 php tests/checador_ux01_final_cleanup_regression.php
```

Las pruebas MariaDB de M06/M11 y SYS02/SYS03 deben usar únicamente una instancia desechable 10.11.19 con socket/puerto privado del runner. No ejecutar pruebas que carguen `.env` productivo. El runner y su imagen no se crearon ni descargaron aquí; por ello PHP 8.3 y MariaDB 10.11 permanecen pendientes. La suite PHP 8.5 ejecutada en esta máquina no certifica compatibilidad productiva.

## Secuencia de Esmegas — después de decisiones y aprobación

1. Ejecutar el preflight de solo lectura y confirmar la identidad del servidor.
2. Verificar el selector, mapeo estación-localidad y alcance multiestación de Sistemas por interfaces institucionales.
3. Confirmar si existe un administrador independiente con ACL y alcance completos. Si no existe, detenerse y aprobar un mecanismo de break-glass con identidad, duración, alcance y auditoría definidos.
4. Con autorización independiente, conceder solo `checador.sistemas.consultar` al principal aprobado. Habilitar capacidades técnicas por usuario, estación, vigencia y motivo, una por una; no conceder reglas laborales, aprobación M06/M11 ni permiso de otro Encargado.
5. Obtener decisión de owner sobre zona V2 y el escritor/interfaz autorizado; no cambiar la zona de Esmegas aún.
6. Obtener decisión sobre inicialización de adscripciones: actores autorizados, fecha efectiva, fuente del padrón y tratamiento de filas con historia o conflicto.
7. Dirección aprueba periodicidad y valores M11 efectivos, con fecha y auditoría; Systems no publica decisiones laborales.
8. El responsable técnico del lector valida registro, perfil, credenciales, vínculo y autorización biométrica en ese orden. Activación, enrolamiento y telemetría permanecen en el procedimiento aprobado de API/Lector.
9. Después de resolver bloqueos, volver a consultar el resumen de estado y realizar validación visual en Chrome por el propietario.

## Pendientes de revisión

- No se confirmó el estado real de ACL, grants, alcance, zona, padrón, periodicidad, política ni lector de Esmegas en producción; no se consultaron bases productivas.
- No existe todavía un bootstrap productivo autorizado para el primer administrador.
- Faltan contratos de escritura para zona V2 e inicialización colectiva de adscripciones, y una decisión de preparación/aprobación para periodicidad/M11.
- Falta validar el cambio visual en Chrome.
- Falta ejecutar el conjunto en PHP 8.3.38/MariaDB 10.11.19.
- En el host aislado PHP 8.5.13, la suite institucional reportó **525 PASS / 10 FAIL / 0 SKIPPED**. Nueve fallos de `checador_access_foundation_regression.php` (tres de alcance M03/Autolavado, tres de autorización de vínculo de dispositivos, tres de alcance de horarios para puesto 25) se reprodujeron también en el árbol limpio del commit base. El fallo restante es `modal selection, Axios payload, DataTables update, and reload projection preserve create/edit behavior` en `checador_m11_position_write_regression.php`; también se reprodujo en el commit base. No se debilitaron ni reescribieron esas expectativas.
- Regresiones focalizadas: V8C15 **39/0**; UX de configuración **24/0**; M06 ciclo **38/0** y administración de grants **50/0**; SYS02 lectura **21/0**; SYS03 **20/0**. La prueba SYS02 contra MariaDB y las pruebas SQL que exigen una instancia 10.11.19 siguen pendientes del runner aislado.
- M11 focalizado: política **22/0**, historial **13/0**, preparación de reglas **10/0**, periodicidad **19/0** y servicio de periodicidad **31/0**, enlace de dispositivos **12/0**; edición de catálogo de puestos permanece en **7/1**, con el mismo fallo del commit base.
- No se ejecutó una migración productiva, no se modificaron ACL ni datos, y no se creó un commit.
