# M06 AUTH-02D — Publicación segura de responsabilidades

Estado: implementación local en revisión; sin rutas, operaciones M06 ni activación institucional.

## Contrato

`ChecadorStationIncidenceResponsibilityPublicationService::publish()` es la entrada de aplicación para publicar una versión completa. La identidad se obtiene de `Auth`, la hora de registro se captura una vez en UTC y la fecha de vigencia es el único tiempo que puede proporcionar el llamador.

La publicación exige usuario activo, acceso Checador, localidad canónica en el alcance del actor y el grant efectivo `checador.incidencias.configurar`, con precedencia individual, denegaciones y vigencia temporal. Los grants de configuración y operación siguen siendo independientes. La selección de puesto o persona no concede grants.

Cada regla debe tener al menos un responsable activo, en alcance y con la capacidad efectiva correspondiente al inicio de vigencia. En modalidad combinada, el usuario debe ocupar uno de los puestos seleccionados. La auditoría distingue elegibilidad actual, grant futuro efectivo al inicio y causas de inelegibilidad; una localidad con reglas generales incompletas o sin responsable efectivo no se activa.

Antes de persistir, el resolvedor compara las cinco acciones por los seis tipos contra el snapshot candidato. Se evalúan el inicio y los límites conocidos de vigencia de grants del actor, además del instante de publicación cuando esté dentro del intervalo. Cualquier transición `DENY → ALLOW` para el actor cancela la transacción. La vigencia futura de la membresía o del alcance no se pronostica; AUTH-02C debe revalidarlos en cada operación.

La auditoría de seguridad se escribe dentro de `alcance_snapshot_json` de la fila de evidencia AUTH-02B y queda en la misma transacción que versión, reglas, selecciones y control de activación. No se afirma inmutabilidad criptográfica: el hash SHA-256 verifica el payload, no autentica por sí solo el historial.

## Concurrencia y bloqueos

Orden de bloqueo de publicación: `modulos_dpto_operativo` fila(s) de clave `recursos-humanos` por ID ascendente; filas de actor, usuarios seleccionados y miembros de puestos seleccionados por ID ascendente; filas de puestos institucionales por ID ascendente; control de publicación por localidad; grants efectivos por permiso, tipo e ID. La publicación toma el bloqueo ACL antes de consultar el padrón o resolver alcance. En una transacción, `ChecadorAccessService` asegura el mismo bloqueo antes de leer el grafo ACL. Este bloqueo de catálogo estable serializa también la ausencia de filas hijas ACL: no depende de que ya exista una fila por usuario o puesto.

Los escritores Portal3 de módulos y submódulos del Departamento Operativo, así como asignaciones ACL por puesto y usuario, comparten el bloqueo en `ConfiguracionController::{create,update,delete}ModulosDptoOperativo()`, `ConfiguracionController::{create,update,delete}SubmodulosDptoOperativo()`, `ConfiguracionController::{create,update,delete}ModulosDptoOperativoPuestos()` y `ConfiguracionController::{create,update,delete}ModulosDptoOperativoUsuarios()`. Cada camino inicia una transacción, toma el bloqueo común antes de leer el objeto objetivo y confirma o revierte la modificación completa. La granularidad es deliberadamente amplia y afecta operaciones administrativas poco frecuentes; no bloquea la ingesta biométrica.

MariaDB 10.11.19 desechable verificó los dos órdenes concurrentes, la inserción de una denegación donde no había fila ACL, la eliminación de la autorización, rollback ante error y CRUD de los escritores reales de `ConfiguracionController`; los seis subcasos D32-A–F pasan. D30 y D31 conservan sus pruebas de grants y puesto del actor. La publicación aún no tiene una ruta ni operación funcional M06 integrada.

La serialización demostrada cubre los escritores de aplicación anteriores, no SQL externo. `ChecadorAccessService` también lee `tb_modulos_config` y, para el alcance departamental/autorizaciones configurables, `tb_multiestacion_usuario` y `tb_multiestacion_puesto`. No se localizaron escritores de aplicación Portal3 para esas tablas. Cualquier cambio manual, importación, tarea administrativa externa o SQL directo a esas fuentes queda fuera del bloqueo y puede competir con una publicación. Por ello D32-A–F certifica los escritores Portal3 disponibles, pero no equivale a serialización universal. Antes de habilitar AUTH-03 se debe restringir operativamente la escritura externa durante publicación o exigir a cada escritor externo tomar primero la misma fila en una transacción. No se puede afirmar una garantía global mientras un escritor externo ignore el protocolo. Los permisos de base de datos y los procedimientos de operación para dichas fuentes quedan pendientes de confirmación institucional.

El servicio no crea ni modifica ACL, usuarios, puestos o grants. La ingesta de marcaciones queda ajena al bloqueo.

## D19 — Suplencia informativa

Con el contrato aprobado en AUTH-02D-FIX-01, un suplente es otra selección explícita en `position_ids` o `user_ids`. La persistencia no distingue ni necesita persistir una bandera de suplencia: el rótulo informativo no cambia modalidad, permiso, alcance o vigencia, y no existe reemplazo automático. Por ello no se agrega columna ni motor. D19 prueba que incluir al publicador como selección individual o mediante un puesto no le concede una responsabilidad nueva, y que una persona adicional sí resuelve la acción cuando ya cumple todos los controles efectivos. La etiqueta visual no es procedencia de autorización y no se utiliza para tomar decisiones.

## Esquema de grants y vigencias

El resolvedor requiere ambas columnas con tipo `DATETIME(6)` en `op_rh_v2_permission_grants`; ausencia, esquema parcial o tipo incompatible producen denegación segura. La búsqueda de historial y documentos no encontró una migración oficial que las origine: el DDL base de Portal3 y la migración M03 de API `migraciones/v2/2026_11_02_000001_create_v2_shift_scheduling_permission_grants.sql` no las definen, y `git log --all -S valid_from_utc` no encontró otro origen en las ramas locales disponibles. Plesk fue reportado con ambas columnas presentes, sin acreditar de dónde llegaron. El grant 25 confirmado por el propietario conserva exactamente `2026-11-27 17:45:57.882962 UTC`–`2027-01-11 06:00:00 UTC`; esta tarea no lo modifica.

No se crea ni ejecuta una migración de reconciliación. La propuesta aditiva mínima para un esquema que carece de ambas columnas sería:

```sql
ALTER TABLE op_rh_v2_permission_grants
    ADD COLUMN IF NOT EXISTS valid_from_utc DATETIME(6) NULL,
    ADD COLUMN IF NOT EXISTS valid_until_utc DATETIME(6) NULL;
```

Las columnas actuales, cuando ambas existen con tipo y precisión correctos, mantienen sus valores y la semántica vigente; no se reescriben intervalos ni se reinterpretan los extremos abiertos. Un esquema antiguo sin ambas columnas sigue sin activar el modelo nuevo. Sin embargo, los grants históricos con ambos límites `NULL` no contienen información suficiente para distinguir una autorización aprobada como indefinida de una fila antigua cuya vigencia nunca se registró. Esta ambigüedad no se resuelve con `source_task`, `created_at_utc` ni con una fecha inventada.

Reconciliación mínima antes de usar en el modelo nuevo un grant antiguo `NULL/NULL`: revisión humana individual contra la autorización institucional vigente y su evidencia original; conservar `NULL/NULL` sólo si se confirma que la concesión fue aprobada como indefinida. Una concesión con periodo confirmado conserva ambos timestamps exactos. Un grant no verificable no se usa para AUTH-02D/03 hasta su revalidación. No se desactivan ni se alteran masivamente otros permisos heredados.

El resolvedor local vigente conserva la semántica anterior de columnas válidas: `NULL/NULL` no impone límite temporal. Como no existe actualmente metadata de procedencia en el esquema confirmado, AUTH-02D no debe habilitarse para una operación funcional mientras queden grants `NULL/NULL` sin revalidar.

Para acreditar indefinidos sin recrear el motor de permisos, se requiere metadata aditiva por grant, además del registro existente en la auditoría institucional: un estado `UNREVIEWED|APPROVED_INDEFINITE`, la hora UTC de revisión y el usuario revisor. El resolvedor debe aceptar `NULL/NULL` sólo con estado `APPROVED_INDEFINITE` y evidencia de revisión completa; `UNREVIEWED`, metadata ausente o incompleta falla de forma cerrada. Los grants con fechas explícitas siguen usando sus columnas actuales. El cambio se debe aplicar donde reside la administración/esquema de `op_rh_v2_permission_grants`; no se prepara ni modifica API en esta intervención. La migración y el formulario autorizado de revalidación quedan pendientes de aprobación/implementación en su fase correspondiente y no deben instalarse a partir de este documento. La publicación AUTH-02D no se integra a operaciones funcionales hasta resolver estos grants ambiguos.

DDL mínimo propuesto para revisión futura —no ejecutado— cuando se autorice trabajar en el propietario del esquema:

```sql
ALTER TABLE op_rh_v2_permission_grants
    ADD COLUMN validity_review_status ENUM('UNREVIEWED','APPROVED_INDEFINITE') NOT NULL DEFAULT 'UNREVIEWED',
    ADD COLUMN validity_reviewed_at_utc DATETIME(6) NULL,
    ADD COLUMN validity_reviewed_by_user_id INT(11) NULL,
    ADD CONSTRAINT chk_permission_grant_indefinite_review CHECK (
        validity_review_status = 'UNREVIEWED'
        OR (
            validity_review_status = 'APPROVED_INDEFINITE'
            AND valid_from_utc IS NULL
            AND valid_until_utc IS NULL
            AND validity_reviewed_at_utc IS NOT NULL
            AND validity_reviewed_by_user_id IS NOT NULL
        )
    );
```

La adición por defecto deja cada fila en `UNREVIEWED` y no cambia `granted`, `active` ni las fechas existentes. Un procedimiento futuro debe revisar y actualizar únicamente grants indefinidos acreditados, registrando una acción de auditoría por fila en el mecanismo institucional existente. No se debe ejecutar el DDL antes de acordar el dueño del esquema, la validación del revisor y la integración del resolvedor/admin.

## Trazabilidad AUTH

No se encontraron las matrices con contenido de `AUTH-P01–P35` ni `AUTH-C01–C80` entre los documentos y pruebas disponibles; sólo se recibieron sus rangos de identificadores en la solicitud AUTH-02D. Se conservan como pendientes de incorporación y no se les reasignan pruebas. Las matrices verificables se mantienen en:

- AUTH-02B: `tests/checador_auth02b_mariadb_regression.php` (B01–B25).
- AUTH-02C: `tests/checador_auth02c_resolver_mariadb_regression.php` (R01–R47).
- AUTH-02D: `tests/checador_auth02d_publication_mariadb_regression.php` (D01–D54); D32 se ejercita mediante D32-A–F y sus límites externos se documentan arriba.

Los identificadores `C01` y `P01` usados por otros contratos Portal3 no se interpretan como parte de AUTH-C o AUTH-P.

## Resultado de validación local AUTH-02D

Ejecución AUTH-02D-FIX-02 sobre MariaDB 10.11.19 desechable: AUTH-02B B01–B25, 41 PASS / 0 FAIL; AUTH-02C R01–R47, 47 PASS / 0 FAIL; M06, 82 PASS / 0 FAIL; D01–D50 sin fallos, con D32 desglosado en seis casos, y D51–D54, 4 PASS. El resumen D fue 63 PASS / 0 FAIL / 0 BLOCKED. D32-A–F usó solicitudes concurrentes contra métodos reales de `ConfiguracionController` mediante un endpoint de prueba local y estado exclusivamente desechable. PHP lint pasó en 8.2, 8.3.37 y 8.4; las pruebas funcionales de PHP se ejecutaron con PHP 8.5.13, que tiene `pdo_mysql`. La imagen exacta PHP 8.3.37 no incluye `pdo_mysql`, por lo que no se atribuye a esa versión la ejecución funcional; su lint sí fue real. `git diff --check` pasó.

El resultado D32 es cerrado para los escritores de aplicación incluidos en D32-A–F, pero el control universal de alcance permanece bloqueado por escrituras externas posibles a `tb_modulos_config` y `tb_multiestacion_*`. La reconciliación de grants `NULL/NULL` está definida y preparada documentalmente; no se aplica al esquema ni al resolvedor en esta tarea. Esos dos puntos impiden declarar listo AUTH-02E. D19 conserva el contrato de suplencias aprobado. La clasificación de la regresión visual de grants permanece PREEXISTING y la interfaz no se modifica.

La regresión visual de administración de grants queda clasificada como PREEXISTING: la aserción DOM falla contra una vista y prueba idénticas a `eabe2a7930e65511c1eb4b53cf530cf6009885b7`. El SHA-256 local y el del contenido publicado coinciden para `app/Views/sistemas/partials/checador-capability-grants-panel.php` (`7022a1221e313d2f9ba8d0e3571ac753f7001580ca83816ced5268ae20d9d740`) y `tests/checador_permission_grant_admin_regression.php` (`f43b954221b333c95ceb48257313cabbb9a9519879365842e3a963e4b0bbfa84`). No se modificó esa interfaz.

## Contrato de revalidación requerido por AUTH-03

Cada operación futura de M06 deberá volver a comprobar dentro de la misma transacción que escribe la incidencia: identidad institucional activa; capacidad funcional vigente; localidad canónica y alcance efectivo; regla general/específica vigente; responsables y separación solicitante/autorizador requeridas por la política; y versión/estado de la incidencia. Debe usar lecturas actuales bloqueantes para grants y evidencia de responsabilidad, tiempo UTC del servidor y la clave de idempotencia de la operación. No debe confiar en el snapshot de publicación recibido del navegador ni en una autorización anterior almacenada en sesión. Si el alcance/ACL puede cambiar concurrentemente por un escritor que no participa en un bloqueo compartido, la operación deberá denegar sin escribir ni recurrir a una autorización más amplia. AUTH-03 no puede declararse listo hasta resolver D32 para los escritores que se incluyan en su alcance.

## Alcance excluido

No se conectan operaciones funcionales M06 ni se agregan rutas, controladores, interfaz o grants. AUTH-03 conserva la responsabilidad de invocar AUTH-02C dentro de la transacción de cada operación.
