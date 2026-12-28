# Orden y dependencias

El wrapper opera exclusivamente las migraciones SQL propiedad de Portal3. No contiene ni reconstruye migraciones de API.

| Orden | Clasificación | Migración | Dependencia y resultado |
| --- | --- | --- | --- |
| 1 | Requerida | `2026_12_17_000001_create_op_rh_v2_portal_worker_identity.sql` | Requiere `tb_usuarios.id` y `op_rh_personal.id` compatibles, enteros con signedness idéntico y tablas InnoDB. Crea identidad y auditoría append-only. |
| 2 | Requerida | `2026_12_17_000002_create_op_rh_v2_portal_remote_attendance_authorizations.sql` | Requiere la identidad del paso 1 y `op_rh_localidades.id` compatible. Crea autorizaciones remotas y su auditoría. |
| 3 | Opcional | `2026_12_18_000002_create_op_rh_v2_portal_limited_accounts.sql` | Requiere la identidad del paso 1; debe ejecutarse después del núcleo por simplicidad. Habilita altas de cuentas limitadas, perfil y auditoría. |

La API `11ab2e76839cc42e1400e1ede130df6ff9d32357` declara los pasos 1 y 2 como dependencias SQL Portal3. El orden seguro del despliegue completo es: validar e instalar Portal3 1 y 2, comprobar postflight, y después seguir el procedimiento independiente del propietario de API para sus migraciones. No ejecutar migraciones API desde este paquete.

El paso 3 no es una dependencia de la API ni de la vinculación de una cuenta Portal3 existente. Sí es necesario para la ruta de creación de una cuenta limitada. Sin ese paso, esa ruta debe permanecer bloqueada; las cuentas normales conservan acceso.

## DDL e integridad

- Las tres migraciones solo declaran DDL; los `INSERT` de auditoría están dentro de triggers que actúan cuando un administrador crea o modifica posteriormente un registro.
- Los nuevos objetos usan InnoDB y `utf8mb4_unicode_ci`; las claves foráneas son numéricas. La mezcla de collations históricas no afecta esos FKs.
- `id_usuario`, `id_personal`, `workplace_id` y las columnas de actor usan `INT` signed. `identity_id`/`authorization_id` usan `BIGINT UNSIGNED` y deben igualar las PK referenciadas.
- Los dos índices únicos generados de identidad limitan cada cuenta Portal3 y cada persona RH a un vínculo activo. Las filas históricas no se eliminan.
- El wrapper comprueba las columnas de clave, signedness, motores, número y destino de triggers, FK y estado parcial antes de permitir DDL.
