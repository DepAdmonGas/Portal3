# Recuperación ante DDL parcial

MariaDB puede confirmar una sentencia DDL aunque una sentencia posterior de la misma migración falle. No existe transacción global de rollback. El wrapper nunca borra ni repara objetos automáticamente.

| Estado leído | Acción segura |
| --- | --- |
| Ninguna tabla ni trigger de los pasos 1 o 2 existe | Verificar preflight, respaldo institucional y confirmación del esquema; ejecutar núcleo. |
| Paso 1 completo y paso 2 ausente | El wrapper valida el paso 1 y puede reanudar solo el paso 2. |
| Pasos 1 y 2 completos y compatibles | El wrapper valida postflight y no vuelve a ejecutar DDL. La reejecución es de solo lectura. |
| Parte de tablas/triggers del paso 1 o 2 existe | Detener. Guardar salida de `PREPROD_PREFLIGHT_READ_ONLY.sql`; comparar definición real con la migración exacta y obtener revisión DBA. No aplicar `DROP`, `CREATE IF NOT EXISTS` a ciegas ni recrear objetos con datos. |
| Paso 2 completo, pero paso 1 ausente/incompleto | Detener: estado inconsistente; no reintentar. |
| Paso 3 opcional no solicitado y ausente | Continuar solo con el núcleo; no instalar cuentas limitadas. |
| Algún objeto del paso 3 existe sin el conjunto completo, o el perfil/tipo de nacimiento difiere | Detener incluso si la opción limitada no se seleccionó. Revisión DBA antes de más DDL. |

Después de una interrupción captura tablas, columnas, índices, FKs, triggers, motores y collations del esquema explícito. Conserva los datos existentes. No intentes revertir `fecha_nacimiento` ni quitar el perfil limitado: una reversión puede truncar o ampliar datos y no forma parte de este paquete.

La modalidad de reejecución controlada del wrapper es idempotente: un grupo completamente instalado y compatible se valida y se omite; un grupo parcial siempre se bloquea.
