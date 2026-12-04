# CHECADOR V2 — P03 ASISTENCIA SEMANAL — ADDENDUM V1.0

**Estado:** APROBADO POR EL PROPIETARIO V1.0
**Aprobación expresa:** instrucción del propietario del 2026-12-04, tarea `PORTAL3-M06-ROOT-CAUSE-FINAL-FIX`.
**Ámbito:** presentación semanal de resultados administrativos y puntualidad persistidos.

> Para la vista P03 Asistencia semanal, Portal3 podrá reutilizar las lecturas SQL parametrizadas ya autorizadas para M01 sobre la conexión institucional `default`, ejecutadas por cada una de las siete fechas laborales locales de la semana seleccionada y dentro de la estación, trabajador y permisos efectivos resueltos en servidor. Esto incluye la proyección canónica completa de M11 Automatic Lateness Addendum V1.0 §6 y el overlay M06 sólo cuando su lectura esté aprobada y disponible; no autoriza consultas nuevas, escrituras, llamadas HTTP, alcance adicional ni cambios de esquema. La vista presentará exclusivamente resultados persistidos: `PROVISIONAL + POSIBLE_RETARDO` como “Posible retardo”, `RETARDO` como “Retardo”, y una justificación sólo cuando la evaluación vigente confirme su aplicación. Los estados críticos, conflictos, resultados ausentes y errores conservarán su precedencia y distinción. Los resultados provisionales, justificaciones o incidencias no se sumarán como horas trabajadas ni cambiarán el total semanal definitivo. Sin evidencia canónica completa, el día o total quedará pendiente; Portal3 no calculará, inferirá ni materializará resultados.

Esta cláusula no modifica el addendum M01–M11, P3-G, P3-H, el Freeze, el alcance de escritura M06 ni la autoridad del API/Motor. Autoriza únicamente la lectura/presentación semanal descrita arriba.
