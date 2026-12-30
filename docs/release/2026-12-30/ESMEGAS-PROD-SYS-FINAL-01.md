# Esmegas · acceso de Sistemas al Checador

> Referencia histórica del candidato inicial. Para el despliegue vigente, usar [FINAL-04](ESMEGAS-PROD-SYS-FINAL-04.md).

Fecha de revisión 30 de diciembre de 2026. Candidato sobre `main` de GitHub `ef0b0c124ae19ddb20111f5763309fcbf78405b0`. El SHA indicado como última referencia productiva, `67ed45858d7c8dd9eb5bbd139b8f4d7bb3faf170`, es un antecesor a seis commits. Confirmar el SHA desplegado en Plesk antes de la publicación manual. `origin/work` también resuelve a `ef0b0c124` en GitHub. El checkout `work` local sigue en `517f4fb54810a49d9c126bc499467bdfa80357f6`, con su desarrollo local preservado.

## ROOT_CAUSE_REMOTE_403

La ruta autenticada existe en `main`. `pageContext()` llega al 403 cuando falla la capacidad efectiva, los ACL de Configuración y RH/Checador, el alcance de estación o la zona horaria. El Home y el menú reutilizan ese contexto. La portada interna de Sistemas tenía además una omisión independiente: no agregaba la tarjeta remota en `buildSystemsModuleNavigation()`. El repositorio demuestra la cadena de gates y las pruebas reproducen el 403 sin la capacidad. El primer gate que falla para 496 en producción debe verificarse allí con el preflight y la sesión del operador.

## ROOT_CAUSE_M11_ACCESS

M11 separa consulta, edición de versiones y edición de reglas de autorización. Falta una capacidad de consulta con vigencia cuando Regla de asistencia no aparece para Sistemas. La primera versión exigía las capacidades de edición ordinaria. El catálogo no tenía una capacidad limitada al alta inicial.

## ROOT_CAUSE_SYSTEMS_EFFECTIVE_PERMISSIONS

SYS-05 separó la entrada institucional (RH/Checador y Multiestación explícita) de las capacidades. SYS-07 conserva el acceso al contenedor; las tarjetas consultan sus propios gates. SYS-07A alinea la vigencia del formulario y el administrador de grants. Las correcciones remotas posteriores reutilizan el directorio y su alcance; la capacidad remota anterior también permite actos laborales. Un acceso al panel con permisos para terceros no implica concesiones para el operador. El panel de preparación liga zona, padrón, adscripciones y periodicidad a lectura de programación; puede mostrar «Sin permiso» aun si el dato existe. «Pendiente» en capacidades indica que no se resolvió una capacidad efectiva para los componentes mostrados. No se puede completar el estado de huellas, última comunicación o procesamiento a partir de esa pantalla.

## LOCAL_PRODUCTION_PARITY

El candidato conserva las diferencias publicadas de `main` con respecto a `work`; no importa el autorizador de departamento de la copia local, que puede tomar todas las localidades configuradas. El esquema, la versión ejecutada y los permisos de la conexión desplegada se validan por separado. PHP 8.3.38 y MariaDB 10.11.19 se ensayaron en contenedores locales aislados usando datos sintéticos.

## REMOTE_ATTENDANCE_RESULT

`checador.asistencia.remota.configuracion_tecnica` es temporal, individual y exclusiva de Sistemas 25. Exige ACL institucional vigente y cruza el alcance efectivo con las estaciones físicas explícitas del usuario, traducidas por `numlista` único a localidad canónica. Reutiliza la ruta remota, el padrón canónico, las operaciones de identidad existentes y los triggers REMOTE-03. La evidencia JSON en el evento conserva la capacidad que autorizó el vínculo. Permite consultar horarios si existe el grant individual de lectura de programación. La capacidad técnica no habilita directorio global, autorización laboral remota, revocación laboral, adscripción ni modalidad de captura. Las facultades previas concedidas independientemente conservan sus gates. Cada persona administra la vinculación Telegram en su propio Perfil; el módulo muestra su estado. No se enviaron mensajes.

## M11_INITIALIZATION_RESULT

`checador.configuracion.asistencia.inicializar` exige usuario individual de Sistemas 25, edición institucional RH/Checador, estación física en la lista individual y lectura M11 efectiva. La página usa SQL canónico para Sistemas. La interfaz no precarga valores iniciales. El mismo escritor M11 serializa por localidad, verifica que no exista ninguna versión sin filtrar por fecha, y registra la política con sus cinco decisiones en una sola transacción. Guarda actor, localidad, vigencia y motivo en auditoría M11 y confirma ambos registros mediante readback. Un segundo intento devuelve 409, incluso si usa la misma clave. Un fallo de auditoría revierte la política.

La transferencia de escritor se rige por el addendum coordinado Prompt 08 §2. Exige ambas banderas M11 en Portal3 y un único escritor activo. La operación crea configuración M11, no toma decisiones sobre incidencias concretas bajo P3-G §12.1. Las reglas ordinarias de Dirección conservan sus ACL.

## CAPABILITY_PROVISIONING_PROCEDURE

1. Una persona independiente, autorizada para administrar grants y con acceso completo al selector institucional, inicia sesión con su propia cuenta. En las pruebas de rol esa persona fue Dirección. La cuenta 496 no puede aprovisionarse.
2. Ejecutar el preflight adjunto con una cuenta de diagnóstico de solo lectura. Comprobar primero que sea `admongas_portal` y MariaDB 10.11.19. Confirmar una cuenta estándar y activa del puesto 25, un mapeo 6 → 6, una zona IANA aplicable, la lista individual y los grants existentes. Verificar en Portal3 que RH/Checador y Configuración den acceso efectivo al operador, incluidas sus denegaciones individuales. Un administrador institucional de Multiestación, si resulta necesario y está autorizado, configura la lista individual de 496 mediante `/configuracion/administracion/multiestacion`. Para el alta exclusiva de Esmegas se requiere que 6 sea la única estación de esa lista. Si la lista activa incluye otras estaciones que deban conservarse o la cuenta tiene una concesión laboral remota efectiva previa, solicitar una decisión del propietario antes de modificarla. Ambas capacidades nuevas requieren una única estación en la lista individual.
3. Desde el rol independiente, abrir `/departamento-operativo/recursos-humanos/checador/configuracion/permisos-capacidades/usuarios/496`. Conservar `USER / 496` en cada operación. Conceder solamente las capacidades que no estén ya vigentes, con inicio aprobado en hora local, fin exclusivo aprobado y motivo institucional. El panel muestra el estado actual y el servicio valida el token de concurrencia, registra al responsable y confirma el dato persistido. La repetición del procedimiento es una consulta cuando ya coincide la concesión.

| Capacidad | Uso |
| --- | --- |
| `checador.asistencia.remota.configuracion_tecnica` | Entrada y vínculos técnicos en Esmegas |
| `checador.configuracion.leer` | Consulta M11 y readback |
| `checador.configuracion.asistencia.inicializar` | Una primera versión con política y reglas |
| `checador.programacion.leer` | Consulta de horarios y de las fuentes del panel de preparación |

4. Repetir el preflight. Confirmar las filas individuales, vigencias y auditoría del administrador. Comprobar con la sesión 496 la localidad permitida y la ausencia de permisos de edición posterior, autorización laboral remota o decisiones de incidencias. Usar la vista del Encargado para probar consulta y la cuenta de Dirección para confirmar sus funciones.
5. Reversión de acceso. El mismo administrador independiente revoca en el panel las concesiones nuevas o deja vencer su vigencia. Si un grant reemplazó una decisión previa, recuperar su valor a partir de la evidencia anterior con el mismo flujo. Revalidar la entrada denegada o de consulta, según las concesiones restantes. La revocación del grant conserva historia. Una política inicial guardada permanece en M11; cualquier corrección posterior corresponde a una nueva vigencia autorizada de Dirección.

## NAVIGATION_RESULT

La portada de Checador muestra Asistencia del día y Asistencia remota bajo Operación. Configuración reúne reglas, horarios y turnos, periodos, lectores y permisos según accesos vigentes. Los botones conservan los destinos existentes y la estación de sesión o el parámetro de localidad que admite la ruta remota. Configuración general enlaza al mismo contenedor y panel institucional. Planeación de cobertura conserva su acceso existente para Dirección.

## FILES_MODIFIED

La lista verificable se obtiene con `git apply --stat ESMEGAS-PROD-SYS-FINAL-01.patch`. El cambio abarca los controladores de Checador y del flujo remoto, resolución de permisos y alcance, escritores M11 e identidad remota, las vistas y JavaScript institucionales, las pruebas autenticadas y el preflight.

## MIGRATIONS_REQUIRED

Ninguna nueva. Verificar los contratos existentes de vigencia `DATETIME(6)`, auditoría JSON, índices únicos de M11, columnas de clasificación, REMOTE-03/04 y las tablas SQL de lectura. Si faltan, identificar el DDL institucional autorizado y aprobar su instalación por separado. No habilitar la escritura M11 con corte sin confirmar ni aplicar una reconciliación de esquema por inferencia.

## HTTP_TEST_RESULTS

Ejecutar desde el árbol del candidato, con los runtimes exactos y los servicios aislados:

```sh
bash tests/run_checador_systems_http_compatibility.sh 1
bash tests/run_checador_systems_http_compatibility.sh 0
```

El candidato pasó **57 de 57** comprobaciones HTTP y de persistencia en la suite nueva, y **110 de 110** en la regresión remota previa. El preflight SQL de solo lectura también se ejecutó contra el esquema aislado. La prueba nueva ejercita sesión 496, admin independiente, Encargado, ACL y tarjetas, alcance, directorio, vínculos de cuenta, historial, denegaciones por acción, CSRF, primera política, auditoría, colisión y rollback. Usa dos sesiones autenticadas distintas para las solicitudes simultáneas. La configuración de Telegram conserva el vínculo sintético del fixture.

## SECURITY_TEST_RESULTS

403 por falta de capacidad, localidad fuera de alcance, autoasignación y actos laborales pedidos al grant técnico. El M11 nuevo devuelve 422 ante reglas incompletas y 409 si existe una versión histórica o programada. El fallo inducido de auditoría deja la tabla de políticas vacía. El readback confirma una versión y un evento tras solicitudes concurrentes.

## REGRESSION_RESULTS

| Regresión en PHP 8.3.38 | Resultado |
| --- | --- |
| Política M11, historial, preparación, lectores y puestos | 67/67 |
| PIN administrativo | 14/14 |
| Administración de grants | 55/55 |
| Administración técnica | 24/24 |
| Validez histórica de horarios y escritor M04 | 69/69 |
| Access Foundation | 91/92 en el candidato y en main. La expectativa histórica de PIN por edición de estación falla en ambos. |
| V8M Configuración | 58/59 en el candidato y en main. Una expectativa textual de M04 no coincide con el autorizador actual de main; el flujo HTTP M04 sí pasa. |
| UX-01 Final | La expectativa del menú compacto del editor de periodicidad falla en el candidato y en main. |

La regresión HTTP conservó los roles de Encargado y Dirección y verificó la creación M04 y la programación bajo sus gates. También pasaron las dos pruebas JavaScript M11 ejecutadas con Node. La validación visual interactiva en Chrome corresponde a la aceptación manual.

## MANUAL_PRODUCTION_STEPS

1. Confirmar versión desplegada y revisar el parche sobre un checkout limpio de la revisión base. Usar `git apply --check ESMEGAS-PROD-SYS-FINAL-01.patch`. El usuario realiza personalmente la publicación y el despliegue.
2. Desde una sesión administrativa de solo lectura autorizada, ejecutar `mariadb --database=admongas_portal --batch < ESMEGAS-PROD-SYS-FINAL-01-preflight.sql` y revisar el resultado antes y después del aprovisionamiento. Usar las opciones de conexión ya administradas institucionalmente. Probar el usuario y el alcance en el panel después de desplegar, sin alterar otras estaciones.
3. Confirmar la transferencia del escritor M11 por la evidencia aprobada del propietario API/Motor. Validar `CHECADOR_M11_API_WRITER_CUT_CONFIRMED=1` y `CHECADOR_M11_SQL_WRITER_ENABLED=1` en el proceso web desplegado conforme al procedimiento institucional, y que demo esté cerrado.
4. Solicitar y registrar la aprobación de los valores reales con el responsable laboral: fecha de vigencia futura en America/Mexico_City, tolerancia de retardo, plazo de incidencias, umbral de posible falta, parámetros de entrada anticipada, duplicados y salida prioritaria, las cinco decisiones de autorización y el motivo. La fecha operativa informada no sustituye su aprobación. Entrar como 496 a Reglas de asistencia y confirmar explícitamente los valores en el formulario, después releer la próxima versión y la auditoría.
5. Validar el acceso remoto y la asociación de un expediente autorizado únicamente si corresponde al plan operativo. Cada persona completa Telegram desde Perfil. La autorización laboral remota sigue su flujo independiente. No enviar pruebas reales de Telegram durante la aceptación técnica.

## REMAINING_BLOCKERS

Preflight de producción, SHA de Plesk, elección del administrador independiente, alcance individual de 496, vigencias y valores laborales aprobados. Sigue pendiente la vinculación física del lector maestro; las pruebas no acreditan operación en sitio.

## READY_FOR_PUBLICATION

Parche verificado contra los archivos exactos de main. Listo para revisión y publicación manual cuando el propietario confirme los prerrequisitos productivos. La primera política de Esmegas y su puesta en operación siguen pendientes.
