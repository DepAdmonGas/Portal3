# Changelog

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
