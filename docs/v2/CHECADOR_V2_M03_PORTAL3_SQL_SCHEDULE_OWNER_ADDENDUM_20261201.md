# Checador V2 — M03 asignaciones de horarios mediante SQL

**Decisión expresa del propietario: 2026-12-01.** Portal3 consulta, crea, cierra y reemplaza asignaciones de horarios mediante la conexión institucional habitual a MariaDB. Portal3 no depende de HTTP hacia API V2 para estas operaciones.

Esta decisión sustituye para M03 las restricciones anteriores de transporte y escritor que exigen al API como único escritor o prohíben la escritura SQL de Portal3. No modifica los contratos congelados originales; esta adenda registra su sustitución limitada para M03. Permanecen vigentes los permisos institucionales y el alcance por localidad, validaciones de adscripción y vigencia, transacciones, auditoría, idempotencia, control de concurrencia, lectura posterior y conservación de históricos y horarios efectivos. No autoriza cambios en API, Lector, M11, esquema o permisos de base de datos.
