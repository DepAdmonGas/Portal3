# Changelog

## 2026-12-16 — CONFIG-03 (Vigencias permanentes y temporales de capacidades del Checador)

- El administrador de capacidades permite asignaciones AUTH permanentes, con fecha/hora inicial obligatoria y término `NULL`, o temporales, con inicio obligatorio y término exclusivo obligatorio. Las fechas locales se convierten a UTC en servidor; las asignaciones temporales existentes no se convierten automáticamente.
- La resolución operativa de las capacidades AUTH usa el resolvedor efectivo canónico para aplicar inicios futuros, vencimientos, herencia y precedencia de denegaciones individuales. Las cinco capacidades anteriores de dispositivos y PIN conservan su flujo.
- La revocación conserva las fechas registradas y añade auditoría del cambio; la interfaz muestra «Permitido vigente · Sin vencimiento» para concesiones permanentes verificables, identifica el puesto o usuario configurado y presenta una sola confirmación de guardado.
- La persistencia permanente exige que `valid_until_utc` admita `NULL`. No se añadió ni ejecutó ninguna migración; aplica el esquema de grants nullable ya certificado en CONFIG-02B. El API acepta el término nulo en la validación de la evidencia M06; no se modificó.
- Validación local: formulario/controlador 21/21; permisos 41/41; regresión UX-01-FIX-04 16/16; MariaDB 10.11.19 / PHP 8.3.37 aislados 49/49, incluido recorrido Portal3→MariaDB→API para una concesión permanente. PHP lint, JavaScript syntax check y `git diff --check`: PASS. Aceptación visual manual en Chrome: PASS reportado por el propietario. Sin escrituras operativas ni despliegue en Plesk.

## 2026-12-09 — PER-01 (Periodos de nómina en Programación y Asistencia)

- Reutilizada la resolución y numeración de periodos vigente en `RecibosNominaService`: semana institucional jueves–miércoles y quincena día 1–15 / 16–fin de mes.
- Programación de turnos y Asistencia por periodo conservan sus rutas; sus consultas presentan el rango semanal o quincenal de la estación. La programación por fechas combina semanas internas existentes sin alterar sus días ISO.
- Los cambios temporales siguen siendo operaciones individuales mediante el escritor M03 existente; el servidor valida localidad, periodo, fecha seleccionada y lunes interno, y mantiene transacción, idempotencia, auditoría y lectura posterior.
- Las jornadas de asistencia se proyectan a partir de resultados persistidos por fecha; no se recalculan marcaciones ni se sustituye el límite laboral semanal por el periodo de nómina.
- Pruebas locales de periodos, localidad y límites del controlador: 23 PASS; proyección por periodo: 3 PASS; vista de asistencia: 26 PASS; escritor M03 sobre SQLite aislado: 29 PASS; escritor M03 en MariaDB aislada: 11 PASS, incluido rollback ante fallo de auditoría. Lint PHP 8.2, 8.3 y 8.4: PASS; aceptación visual manual pendiente en `portal3.test`.

## 2026-12-09 — AUD01.5 (Conciliación de indicadores y cierre PREPROD)

- Conciliados los conteos de métodos de marcación en **Auditoría del Checador**: `TEMPORARY_CODE` se agrupa con PIN / código temporal (incluyendo filtro en Registro de asistencia) y cualquier método no reconocido se contabiliza explícitamente sin reclasificación arbitraria, garantizando conciliación exacta con el total.
- Unificada la identidad canónica de jornadas entre Resumen ejecutivo, Jornadas laborales y Cumplimiento laboral mediante `resolveEffectiveJourneys()` (selección determinista por revisión efectiva `revision_numero DESC, id DESC`): cada jornada única contribuye una sola vez a los agregados laborales, se distinguen cálculo efectivo vs resultado definitivo, se separan revisiones históricas y se eliminan falsos ceros en jornadas `PENDING_SYNC` / `PENDING_SYNC_COMPLETION`.
- Conciliadas las evaluaciones de verificación de entrega (Nivel 2) entre Resumen y Dispositivos con ventanas semiabiertas `[window_from_utc, window_to_utc)` (excluyendo ventanas contiguas fuera del periodo), deduplicación por ventana única `(id_estacion, window_from_utc, window_to_utc)`, separación de completitud de entrega vs cobertura operativa y normalización de valores `NULL` o vacíos como `UNKNOWN` (nunca satisfactorios).
- Corregida la selección de generación activa de lectores (`ACTIVE` prioritaria; se conserva `device_generation` como cadena exacta sin conversión a entero, separando generaciones históricas cerradas) y explicación canónica de fechas laborales no acreditadas sin sustituir por fecha civil de captura.
- Homologadas al español institucional las etiquetas técnicas visibles (`TEMPORARY_CODE`, `SCHEDULED`, `EXACT_PAIR`, `CALCULATED`, `PENDING_SYNC`, `PENDING_SYNC_COMPLETION`, `AUTHORIZED_LATENESS_APPLIED` y acciones del historial administrativo), conservando diseño congelado, arquitectura 100% SQL de solo lectura y compatibilidad con PHP 8.2, 8.3 y 8.4.

## 2026-12-09 — AUD01 (Auditoría del Checador)

- Integrado el módulo nativo de solo lectura **Auditoría del Checador** (`/departamento-operativo/recursos-humanos/checador/auditoria`) restringido exclusivamente a Dirección de Operaciones (puesto 13) con alcance por estación y localidad validado en servidor y doble autorización para referencias no monetarias de nómina.
- Implementadas las 8 pestañas homologadas con Planeación de cobertura (Resumen ejecutivo con 6 grupos y estado operativo de 6 componentes, Registro de asistencia con modal de detalle de solo lectura, Jornadas laborales, Cumplimiento laboral con matriz ejecutiva y manejo de periodos abiertos/incompletos/cerrados sin retroactividad, Dispositivos con separación de estado histórico vs periodo consultado, Historial administrativo, Expediente laboral con aislamiento de fuentes opcionales y sin falsos ceros, e Integridad y privacidad en bloques A/B/C).
- Arquitectura 100% SQL de solo lectura (`SET TRANSACTION READ ONLY` reentrante), cero escrituras en MariaDB, cero llamadas HTTP a API V2, cero exposición de plantillas biométricas o secretos, cero CSS personalizado y compatibilidad sintáctica validada con PHP 8.2, 8.3 y 8.4.
- Validación técnica integrada: AUD01 84/84 PASS, Checador 102/102 PASS, JL06 79/79 PASS y regresiones de Ajustes administrativos PASS. Pendiente validación manual final en `portal3.test` previa a autorización de despliegue en Plesk.

## 2026-12-09 — AJUSTES-FIX-02

- Corregida la sintaxis de `evaluationsForWorkerPeriod()` para admitir PHP 8.2 y 8.3 al calcular periodos con `DateTimeImmutable::diff()`. Se conserva el límite inclusivo de 31 días.
- Validación reportada por el propietario en Plesk: PHP 8.2.36, 8.3.37 y 8.4.28: PASS.
- Archivo original desplegado: SHA-256 `93ea7df624eeb644f4c1ed6e9ec8afdf7a3f17d8cff033462f788e8487496431`.
- Candidato mínimo validado: SHA-256 `2b7905c3bbfcd9d2c18cb794faf2854f592d0dde5330a46d153d426b94a380f7`.
- Validación del propietario: `ORIGINAL_FILE_UNCHANGED=YES`, `DATABASE_WRITES=NONE`, `DEPLOYMENT_PERFORMED=NO`.
