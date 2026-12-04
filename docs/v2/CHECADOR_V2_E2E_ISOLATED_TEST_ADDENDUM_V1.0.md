# Checador V2 — adenda para integración E2E aislada V1.0

El propietario autoriza exclusivamente pruebas automatizadas entre Portal3 y el procesador del API sobre MariaDB desechable. Esta adenda amplía el alcance ambiental de M01 §2 y del perfil local del procesador sin alterar Architecture Freeze, responsabilidades ni algoritmos.

El perfil está deshabilitado por defecto, exige `APP_ENV=test`, esquema exclusivo `checador_batch_isolated_v1`, socket privado bajo `/tmp/checador-batch-validation-*`, instancia sin red ni puerto, y verifica identidad efectiva, directorio, propietario y proceso MariaDB. Falla cerrado ante cualquier discrepancia. No autoriza conexiones ni cambios a bases operativas, PREPROD o producción; no modifica perfiles institucionales ni permisos por estación. Las pruebas usan datos ficticios y eliminan exclusivamente su instancia temporal.
