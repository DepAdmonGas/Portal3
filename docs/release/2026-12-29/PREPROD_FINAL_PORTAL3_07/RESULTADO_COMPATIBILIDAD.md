# Resultado de compatibilidad conjunta

## Identidad y paquete

- Candidato ensayado: `codex/checador-final-20261229`, base `82e126c26b41a6ca48026f337b5a925614c1704b`.
- ZIP API leído: `/home/silvinol/Descargas/PREPROD_FINAL_API_04.zip`.
- Comentario del ZIP y commit esperado: `11ab2e76839cc42e1400e1ede130df6ff9d32357`.
- CRC ZIP, rutas, ausencia de symlinks/duplicados, `MANIFEST.sha256`, `MIGRATIONS.sha256` y hashes originales: PASS (16 archivos de paquete).
- Migraciones API requeridas: captura `719c3efb28d6a31f56bc8761491274b1725f822c08ed2e78871f8b9ddf400eb2`; completitud `cf3685e3a61ee673b432b1921405956165cb276aac8f8a65d3ec6f281aca3df8`.

## Base de ensayo

MariaDB `10.11.19-MariaDB-ubu2204`, contenedor Podman rootless sin red, consulta por socket local. El esquema desechable se llamó `bd_admongas_v2_preprod` para ejecutar literalmente los wrappers/preflights oficiales. El hostname, puerto, `server_id` y `datadir` esperados por el wrapper API se tomaron de esa misma instancia sintética; no son valores de Plesk.

Solo se usaron filas sintéticas. La fixture modela los padres, RAW, jornadas, pareos, cálculos y ocho guardas BEFORE UPDATE/DELETE observados. Los nombres/cuerpos de esos ocho triggers y columnas no pertinentes a las cuatro migraciones son aproximaciones explícitas; no se declara equivalencia de esquema total con Plesk.

## Resultado SQL

- Las cuatro migraciones originales completaron en el orden aprobado; wrappers originales de Portal3 y API, ambos preflights oficiales y ambos postflights oficiales: PASS.
- 11 tablas núcleo: 4 Portal3 + 5 captura API + 2 completitud.
- 32 FK entre Portal3/API y sus padres; `identity_id`, `authorization_id` (auditoría de autorización Portal3) y PK de identidad usan `BIGINT UNSIGNED` compatible. El API de captura usa `identity_id BIGINT UNSIGNED`; no define un campo `authorization_id` en sus tablas.
- 26 triggers nuevos instalados y ocho triggers fixture conservados (34 en total). Se comparó la firma de definición de los ocho fixture antes/después.
- RAW: solo `id_dispositivo`, `referencia_externa_personal` y `source_timestamp_raw` se hicieron nullable. Tipos/collations, filas históricas y único `(id_dispositivo,event_uuid)` se preservaron.
- Dos filas sintéticas cada una de usuarios, personal, RAW, P1 y P2 permanecieron sin cambio durante las migraciones. Los campos nuevos de P1/P2 quedaron NULL; no hubo backfill. Una marcación remota sintética posterior usó `id_dispositivo` y referencias NULL.
- La suite probó rechazo del duplicado biométrico, bloqueos de UPDATE/DELETE de las ocho guardas fixture y flujo SQL estructural de operación/challenge/confirmación. Valores HMAC en ese flujo son placeholders; no fue una prueba criptográfica ni de runtime.
- Se insertó una evaluación sintética con `time_window_attribution=UNKNOWN` y se relacionó mediante las nuevas FK a una fila P1 y otra P2 sintéticas.
- `fecha_nacimiento` siguió `DATE NOT NULL`; `portal_access_profile` y la migración limitada no aparecieron.
- No se aplicaron la migración opcional API de revocación, la migración opcional Portal3 de cuentas limitadas, seeds, backfills ni concesiones.

## Resistencia del instalador y recuperación

- API sin las cuatro tablas Portal3: wrapper detenido antes de alterar RAW.
- Interrupción sintética tras el ALTER RAW y antes de crear captura: wrapper detectó la línea base distinta y rechazó reejecutar el archivo.
- Identidad Portal3 completa con autorización ausente: wrapper reanudó únicamente la segunda migración.
- Se retiró individualmente cada FK de auditoría de identidad. El wrapper detectó `fk_shape:5 fk_rules:5` y bloqueó ambos casos.
- Se reemplazó un trigger por otro con el mismo nombre, tabla, timing y evento pero cuerpo incorrecto. El conteo de nombres coincidía; la verificación de comportamiento detectó `trigger_contract:6` y bloqueó el grupo.
- Un dump previo sintético se restauró en un segundo esquema aislado; filas y firma de las ocho guardas se compararon y coincidieron.

## Pruebas

- Runner conjunto: 11 grupos de checkpoint PASS, 0 FAIL.
- Runner `.06` MariaDB 10.11: 7 grupos de checkpoint PASS, 0 FAIL.
- `tests/session_post_login_regression.php`: 4 PASS / 0 FAIL / 0 SKIPPED.
- `tests/password_hash_credentials_regression.php`: 33 comprobaciones sintéticas PASS.

## Alcance que no demuestra este ensayo

La captura API tiene FK a `identity_id`, pero no tiene columna `authorization_id` ni una FK compuesta que ate `id_usuario` e `id_personal` de la operación a la identidad. El ensayo confirmó integridad de IDs existentes/no existentes y mostró una operación sintética coherente con una autorización activa; **no** demuestra que el runtime API rechace todas las combinaciones incoherentes ni verifica HTTP, HMAC, Telegram o Lector. Esa protección debe validarse en la regresión runtime correspondiente antes de habilitar captura operativa.

No se conectó a Plesk ni se ejecutó DDL real. La preparación cubre compatibilidad estructural sintética y protecciones del wrapper. Antes de cualquier DDL de preproducción, el operador todavía debe confirmar la identidad del esquema en la misma sesión y completar los preflights de solo lectura con la línea base actual.
