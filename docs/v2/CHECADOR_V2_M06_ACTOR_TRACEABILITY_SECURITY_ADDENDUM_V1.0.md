# Checador V2 — M06 identidad del actor y supervisión

**Estado:** IMPLEMENTACIÓN AUTORIZADA TRAS REVISIÓN INTERNA FOCALIZADA DE CÓDIGO PORTAL3
**Aprobación expresa:** instrucción del propietario del 2026-12-04, tarea `PORTAL3-M06-ROOT-CAUSE-FINAL-FIX`.
**Ámbito:** identidad institucional del actor en revisiones y transiciones M06 de Portal3.

## 1. Decisión de identidad

`tb_usuarios.id` y `op_rh_personal.id` son dominios de identidad independientes. Portal3 no los correlaciona, ni por número, nombre, NSS ni equivalencia heurística. El actor de cada operación es la cuenta institucional autenticada; el colaborador objetivo se conserva como `id_personal` canónico de la incidencia.

## 2. Revisión de seguridad y controles conservados

La revisión interna focalizada del código Portal3 confirma que retirar el resolvedor usuario–personal no elimina los controles de sesión, CSRF, permiso M06 efectivo por acción, localidad canónica, trabajador y periodo, revisión esperada, motivo, bloqueo transaccional, reintento semántico, historial append-only y lectura posterior. Las filas mantienen el ID institucional del actor que creó cada revisión y, en decisiones finales, el actor aprobador. Dirección conserva consulta autorizada del historial y puede supervisar quién actuó, a qué colaborador, cuándo y con qué motivo. Esta revisión no es una auditoría independiente ni acredita el despliegue operativo.

## 3. Límite explícito

El sistema no previene automáticamente que una cuenta actúe sobre la asistencia de la persona que la utiliza. No se afirmará ni mostrará una protección automática de asistencia propia. El propietario aprobó sustituirla por trazabilidad administrativa y supervisión de Dirección. Esa supervisión es posterior y no constituye aprobación obligatoria previa para cada incidencia ordinaria.

La conclusión favorable se limita a los controles y responsabilidades descritos aquí. No autoriza ampliar ACL, alcance, escritura del API, esquema, despliegue o efectos económicos.
