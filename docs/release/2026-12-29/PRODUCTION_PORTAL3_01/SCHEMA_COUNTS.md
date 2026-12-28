# Conteos del esquema aislado

| Objeto | API | Portal3 | Conjunto |
|---|---:|---:|---:|
| Tablas nuevas | 66 | 7 | 73 |
| FK | 106 | 22 | 128 |
| Triggers | 43 | 20 | 63 |
| CHECK | 48 | 24 | 72 |
| Rutinas | 1 | 0 | 1 |
| Índices con nombre por tabla | 299 | 40 | 339 |
| Columnas generadas | 8 | 2 | 10 |

Las 66 tablas API provienen de 59 BASE y siete REMOTE. Portal3 aporta adscripción, cuatro tablas de identidad/autorización y dos de Roles. El total resulta del inventario ejecutado. Las filas de metadatos de índices por columna se verifican en las firmas por separado del número de índices. Para API son 480.

Quedan fuera las cuatro tablas de comparación paralela, cuentas con perfil limitado, estado de revocación opcional de políticas API y el registro `portal3_acl_bootstrap_audit` del bootstrap local. Los servicios publicables usan el ACL institucional existente y las tablas de grants/auditoría API. Las tablas ERP y las tablas históricas ajenas al Checador quedan fuera del conteo.
