# PROD-SYS-02 — acceso de consulta multiestación

Estado: candidato local para revisión. Este documento no autoriza cambios en producción ni en sus datos.

## Contrato de acceso implementado

La nueva capacidad canónica es `checador.sistemas.consultar`. Está registrada en el catálogo efectivo de `ChecadorV2PermissionService` y en el panel institucional de permisos y capacidades; su concesión se evalúa con vigencia UTC. El catálogo la limita al puesto canónico de Departamento Sistemas (`tb_puestos.id = 25`). La cuenta debe estar activa y conservar ese puesto activo.

El alcance de lectura exige simultáneamente:

1. La concesión efectiva de `checador.sistemas.consultar` con inicio UTC explícito (y término UTC cuando sea temporal; un grant permanente conserva su inicio). Grants heredados sin inicio explícito no habilitan la entrada.
2. El submódulo Checador activo bajo Recursos Humanos.
3. Un único `tb_modulos_config` activo para Checador, tipo `stations_and_departments`, espacio `localidades`, `allow_all = 0` y listas positivas no vacías para estaciones y localidades.
4. Una lista multiestación explícita: si existe una sola fila activa para el usuario, se usa esa fila; si no existe, se usa una sola fila activa del puesto. Fila múltiple, lista vacía, valor comodín o lista mal formada deniegan el acceso.
5. La intersección entre estaciones de la lista del selector, estaciones de la lista multiestación, estaciones activas y localidades declaradas en el selector.
6. Mapeo único de estación a localidad RH por `numlista`; la localidad solicitada se vuelve a comprobar en el servidor.

La tarjeta de Home abre la ruta existente `/departamento-operativo/recursos-humanos/checador`. `checador.sistemas.consultar` por sí sola ofrece **Asistencia del día** en solo lectura. Las pantallas técnicas adicionales aparecen solo al resolver su capacidad específica vigente; ningún permiso de entrada se convierte en escritura. No se concede el ACL general de Recursos Humanos, y el resolvedor común `ChecadorAccessService::authorize()` conserva sus reglas para las rutas operativas y de escritura. Las rutas de jornadas, incidencias y PIN temporal se deniegan a Sistemas incluso si se solicitan directamente. M06, M11, asistencia remota y Mi asistencia mantienen autorización propia.

## Aprovisionamiento productivo propuesto

El orden siguiente es idempotente: en cada paso se lee primero el estado actual y se modifica solo mediante la interfaz institucional existente. No se han ejecutado estos pasos.

1. **Verificar el selector del Checador.** Una persona con acceso administrativo vigente abre `Configuración → Administración → Selectores` (`/configuracion/administracion/selectores`). Verifica la configuración activa de Checador, la selección explícita de estaciones y localidades, la relación canónica por `numlista` y `allow_all` desactivado. Esmegas debe existir en ambas listas con sus registros activos. Si falta, el responsable autorizado debe corregirlo en esa pantalla y confirmar la lectura posterior.
2. **Definir el alcance multiestación.** Una persona autorizada abre `Configuración → Administración → Multiestación` (`/configuracion/administracion/multiestacion`). Asigna al puesto Sistemas (25) solo las estaciones aprobadas, o configura una asignación explícita de usuario si el alcance debe ser más estrecho. No usar `*`, listas vacías ni herencia irrestricta. Leer nuevamente la asignación guardada.
3. **Asegurar administración del panel.** Una persona independiente con autoridad vigente en el ACL general de Portal3 asigna, por el editor institucional de permisos, lectura y edición de `configuracion-checador-capacidades` a la cuenta administradora designada. La pertenencia a Sistemas no otorga esta clave. El actor debe poder leer el panel y el alcance configurado completo; el servicio niega la administración si falta cualquiera de esas condiciones. Si no hay responsable que ya pueda conceder este ACL, detenerse y completar la designación institucional antes de continuar. No usar `ChecadorSystemsCapabilityBootstrapService` ni SQL.
4. **Conceder solo la nueva capacidad.** El administrador designado abre **Configuración → Permisos y capacidades del Checador** (`/configuracion/checador/permisos-capacidades`), elige **Puestos → Departamento Sistemas (25)** y concede únicamente `checador.sistemas.consultar`, con motivo y vigencia aprobados. El panel conserva el historial en `op_rh_v2_m11_configuration_audit`. No debe hacerlo el actor que sea titular del puesto objetivo; la protección existente bloquea la autoasignación directa e indirecta.
5. **Leer de vuelta y validar.** El administrador confirma en el panel que existe una sola concesión vigente para el puesto 25 y revisa su evento de auditoría. La persona del puesto Sistemas inicia sesión con su identidad propia: Home debe mostrar una sola tarjeta Checador; desde ella debe poder abrir Asistencia del día solo para las localidades que resulten de la intersección. Una URL manipulada para estación/localidad fuera del alcance debe ser denegada. En este paso inicial no se habilitan horarios, configuración de lectores, PIN, incidencias ni operaciones de escritura; cada función técnica posterior necesita su grant individual y vigente.

Si la pantalla no presenta las claves o registros esperados, o el selector y la lista multiestación no coinciden, detenerse. No reparar desde CLI, SQL o bootstrap local. Registrar qué pantalla y condición faltaron para que el responsable autorizado resuelva la precondición y repetir la lectura posterior.

## PROD-SYS-03 — administración técnica por capacidad específica

El directorio de Sistemas conserva `checador.sistemas.consultar` como capacidad de entrada y consulta. Cada opción técnica vuelve a validar en el servidor una concesión individual de usuario con inicio UTC explícito y vigente, la identidad activa, la estación permitida por el selector y la intersección multiestación. Un término nulo solo representa una concesión permanente cuyo inicio fue registrado. Los grants de puesto 25 del catálogo son de usuario individual; el acceso de entrada no sustituye los grants de operación.

Las claves reutilizadas son `checador.programacion.leer`, `checador.programacion.editar`, `checador.plantillas.administrar`, `checador.configuracion.leer`, `checador.configuracion.lectores.leer`, `checador.configuracion.lectores.editar`, `checador-v2-dispositivos.leer`, `checador.dispositivos.vincular` y `checador.dispositivos.biometria.administrar`. Se registran con vigencia y el panel institucional conserva anti-autoasignación e historial. No se incorporan concesiones automáticas.

La programación exige grants separados de lectura y edición. La lectura de la política laboral no otorga escritura. Sistemas no recibe grants para cambiar reglas laborales de asistencia, aprobar incidencias, emitir PIN temporal, modificar puestos ni cambiar marcaciones originales. La vinculación de dispositivo exige lectura de dispositivos y los dos grants de vinculación y administración de su autorización biométrica.

El grant `checador.dispositivos.biometria.administrar` gobierna la autorización biométrica del dispositivo y no crea una inscripción de huella de trabajador. El enrolamiento de huellas y la telemetría de última comunicación siguen sin una interfaz/contrato de Portal3 comprobado y permanecen bloqueados para PROD-SYS-04; no se cambia API ni Lector. La lectura existente de inventario conserva `completeness=UNKNOWN` cuando no tiene telemetría persistida autorizada.

### Primer aprovisionamiento auditado

No hay bootstrap que conceda permisos a Sistemas desde su propio usuario. Una persona administradora independiente, con ACL general vigente para el panel y el alcance Checador completo, debe realizar la primera configuración por la interfaz institucional:

1. **Preflight de alcance y principal.** Revisar el selector Checador activo y el alcance multiestación explícito, sin `allow_all`, comodines ni listas vacías; comprobar Esmegas en ambos lados del cruce estación/localidad. Verificar por lectura que la cuenta y el puesto destino estén activos, y que el alcance seleccionado por estación corresponda a una localidad canónica.
2. **Preflight del administrador independiente.** Iniciar sesión con una identidad distinta al usuario y al puesto objetivo. Confirmar en **Configuración → Permisos y capacidades del Checador** que el ACL general independiente da lectura y edición, el alcance Checador configurado está completo, y el esquema de grants, vigencias y auditoría está listo. Si alguno falla, detenerse.
3. **Concesión idempotente.** Abrir **Usuarios** y seleccionar la cuenta existente designada de Sistemas. Primero leer el estado efectivo. Si la misma clave ya tiene el mismo estado y la misma ventana aprobada, no volver a escribirla. Si no existe, crearla desde el panel; para reemplazar una decisión existente, usar la acción institucional de edición, denegación, revocación o herencia. No insertar una fila paralela ni cambiar otra capacidad como parte del mismo paso. Conceder únicamente `checador.sistemas.consultar` y las capacidades técnicas que hayan sido autorizadas una por una, con motivo concreto y fechas UTC; no asignar un paquete de permisos.
4. **Postflight y auditoría.** Leer de vuelta desde el panel la identidad destino, clave, decisión efectiva, ventana y alcance. Confirmar un solo grant aplicable, que el evento identifica al administrador independiente como actor y que conserva antes/después y motivo. Repetir la lectura después de una segunda consulta debe devolver el mismo estado sin crear otra auditoría. La protección de anti-autoasignación y el índice único de la tabla deben permanecer activos.
5. **Validación de uso.** La persona de Sistemas inicia sesión con su propia cuenta. Home y el directorio del Checador deben mostrar solo las secciones cuyas capacidades individuales estén vigentes. Probar lectura y alcance antes de usar cualquier acción técnica. Cada POST vuelve a validar el usuario activo, la capacidad exacta, su vigencia, estación y localidad.

El ACL `configuracion-checador-capacidades` es una autorización distinta de `checador.sistemas.consultar`: no se deriva del puesto Sistemas ni permite omitir las comprobaciones del servicio de grants. No conceder `checador.configuracion.retardo_incidencias.editar`, facultades M06, PIN temporal, vínculo de identidad de trabajador ni ACL general de Recursos Humanos para habilitar las tareas técnicas.

Este procedimiento es propuesta para revisión; no se ejecutó ni alteró ACL, grants, usuarios, estaciones o datos productivos. Si no existe un administrador independiente con esas facultades, la designación institucional debe resolverse antes de intentar el bootstrap. No usar SQL, scripts de seed, constantes personales o datos de desarrollo.

### Límites de inicialización de Esmegas

La fase deja disponible lo que ya tiene contrato y UI de Portal3: consulta de política, catálogo y programación con permisos independientes, perfiles técnicos del lector, inventario y ciclo Portal3 de tokens de vinculación. No inicializa zona horaria, adscripción laboral, periodicidad, política de asistencia ni horario; no inventa vigencias históricas ni copia datos de otra localidad. No concede capacidades al Encargado. La inicialización de padrones, zona horaria autoritativa y la primera política laboral requieren el procedimiento o contrato institucional faltante y se mantienen para PROD-SYS-04.

## Entrega a PROD-SYS-03

Esta fase no configura Esmegas para operación laboral y no concede capacidades al Encargado. Antes de implementar escritura se deben cerrar estos puntos:

- Reconciliar `op_rh_v2_localidades_zonas_horarias` con `op_rh_localidad_timezone_version`; no crear una tercera fuente ni agregar un escritor hasta aprobar la precedencia institucional.
- Usar `op_rh_personal_localidad_version` como fuente canónica de adscripción e implementar la inicialización colectiva con historial y lectura de vuelta.
- Definir y aprobar periodicidad, primera política de asistencia y sus vigencias antes de activar la programación.
- Acordar registro, vinculación y activación del lector por el procedimiento vigente, sin modificar evidencia ni activar dispositivos durante el bootstrap.
- Identificar las capacidades existentes para huellas y PIN temporal y separar administración técnica de autorización laboral.
- Aprobar las capacidades mínimas del Encargado por función y localidad; no heredarle acceso de Sistemas.

## Evidencia de verificación local PROD-SYS-03

La integración automatizada de PROD-SYS-03 usa datos sintéticos en una MariaDB local desechable 11.8.8, con TCP deshabilitado y socket bajo `/tmp`; la base sintética se crea con nombre aleatorio y se elimina al terminar la prueba. No accede a una base operativa, Plesk, API ni Journey. El host no tiene un ejecutable PHP 8.3 disponible: las pruebas PHP locales corrieron con 8.5.13 y esto no demuestra compatibilidad con PHP 8.3 productivo. Las pruebas manuales en Chrome, la validación con PHP 8.3 y toda operación productiva permanecen pendientes para la revisión del propietario.
