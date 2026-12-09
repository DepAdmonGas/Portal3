# Changelog

## 2026-12-09 — AJUSTES-FIX-02

- Corregida la sintaxis de `evaluationsForWorkerPeriod()` para admitir PHP 8.2 y 8.3 al calcular periodos con `DateTimeImmutable::diff()`. Se conserva el límite inclusivo de 31 días.
- Validación reportada por el propietario en Plesk: PHP 8.2.36, 8.3.37 y 8.4.28: PASS.
- Archivo original desplegado: SHA-256 `93ea7df624eeb644f4c1ed6e9ec8afdf7a3f17d8cff033462f788e8487496431`.
- Candidato mínimo validado: SHA-256 `2b7905c3bbfcd9d2c18cb794faf2854f592d0dde5330a46d153d426b94a380f7`.
- Validación del propietario: `ORIGINAL_FILE_UNCHANGED=YES`, `DATABASE_WRITES=NONE`, `DEPLOYMENT_PERFORMED=NO`.
