# REMOTE-03 — Addendum de identidad laboral Portal3–RH

**Versión:** REMOTE-03 Identity Addendum 1.0\
**Fecha:** 17 de diciembre de 2026\
**Estado:** Implementación local preparada; migración no instalada.

## Compatibilidad contractual

Este addendum complementa, y no reescribe, los contratos congelados Portal + Telegram V1.0. La investigación del chatbot histórico no recuperado queda cerrada documentalmente: la primera versión utiliza únicamente el bot actual de Portal3 y no incorpora código ni comportamiento atribuido al chatbot anterior.

La identidad laboral canónica sigue siendo `op_rh_personal`; la identidad de acceso sigue siendo `tb_usuarios`. Esta fase añade una relación explícita entre esos registros, elegida por una persona autorizada. No relaciona registros por nombre, correo, teléfono, `id_gas`, ni igualdad de identificadores.

## Alcance de esta versión

- Solo se puede seleccionar una cuenta Portal3 existente y activa (`tb_usuarios.estatus = 0`) para un expediente RH activo (`op_rh_personal.estado = 1`).
- El vínculo es de vigencia abierta hasta una revocación explícita. No se generan fechas de vencimiento ficticias.
- La unicidad es bilateral: una cuenta activa corresponde a un solo expediente y un expediente tiene una sola cuenta activa.
- Vincular o revocar requiere autenticación vigente, edición autorizada de Recursos Humanos, la capacidad efectiva `checador.identidad.trabajador.vincular`, y alcance del expediente dentro de las estaciones/departamentos autorizados.
- Se guarda el actor real, motivo, instantánea de la autorización efectiva y valores anteriores/posteriores. Los cambios de identidad no se editan: una revocación conserva la fila histórica y permite crear posteriormente un vínculo nuevo.
- Las filas de vínculo no se borran. Las filas de auditoría son append-only; sus escrituras se producen en los triggers de la misma transacción.
- El permiso nuevo se incorpora al catálogo de CONFIG-04 sin concesión automática. Dirección de Operaciones (puesto 13) puede ser destinatario por puesto o usuario; Departamento Sistemas (puesto 25) sólo puede ser destinatario individual. No se habilita una concesión por puesto 25. CONFIG-04 conserva el bloqueo de autoasignación directa e indirecta.
- La UI puede presentar exclusivamente el estado del vínculo Telegram existente, validado mediante `TokenTelegram::verifiedBindingForUser()` y cuenta activa. No consulta ni presenta `chat_id`, no usa el fallback de `getChatId()` y no modifica `op_token_telegram`.

## Fuera de alcance

No se implementan OTP, solicitud o captura remota, pantalla Mi asistencia, nuevas cuentas, cambios de Telegram, llamadas Portal3→API, escritura de marcaciones ni cambios al Lector, J1/J2, HMAC o reportes. API continúa siendo el único escritor futuro de marcaciones.

## Persistencia propuesta

La migración aditiva `database/migrations/2026_12_17_000001_create_op_rh_v2_portal_worker_identity.sql` crea:

1. `op_rh_v2_portal_worker_identity`: vínculo versionado con estado `ACTIVE`/`REVOKED`, vigencia, actor, motivo y evidencia de autorización; claves generadas únicas impiden más de un vínculo activo por cuenta o empleado.
2. `op_rh_v2_portal_worker_identity_audit`: evidencia inmutable `LINK`/`REVOKE`, actor, permiso efectivo, evidencia de autorización y snapshots anterior/posterior.

Las claves foráneas corresponden a las PK signed `INT(11)` de `tb_usuarios` y `op_rh_personal`, ya verificadas en el esquema local. Borrados de principales o vínculos se restringen para conservar el historial. La instalación en cualquier base, incluido Plesk, requiere revisión y aprobación separadas.

## Reversión y retención

No existe borrado lógico o físico de evidencia desde Portal3. La operación de reversión funcional es revocar el vínculo, preservando la fila y auditoría. La eliminación de tablas no forma parte de un procedimiento normal de rollback.
