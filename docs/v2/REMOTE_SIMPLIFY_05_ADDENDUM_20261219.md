# REMOTE-SIMPLIFY-05 — Addendum de horario simple y comida

Fecha: 19 de diciembre de 2026\
Estado: implementación local pendiente de validación manual; no publicada.

## Alcance

La administración de asistencia remota permite introducir directamente un turno, seleccionar sus días laborales y elegir una fecha local de inicio. Los demás días se envían como descansos explícitos mediante el escritor habitual M03. No se solicita nombre de plantilla al operador: el backend encuentra una plantilla local exacta o la crea por M04 durante el mismo flujo de guardado.

El modo secundario «Personalizar horario por día» conserva las elecciones vigentes para cada día y permite combinar plantillas existentes, descansos explícitos y perfiles capturados individualmente. Las plantillas compartidas GLOBAL se distinguen de las locales STATION; no se reutiliza una plantilla de otra localidad como si fuera local.

## Comida y persistencia

El modelo vigente M04 admite `WORK` o `WORK/BREAK/WORK` con intervalos locales y offsets de día. La comida se persiste en una plantilla M04 existente como el segmento `BREAK` exacto, entre dos segmentos `WORK`. Su significado de comida se acredita en `op_rh_v2_turnos_audit_log.detalle_json` con `source_metadata.purpose=REMOTE_ATTENDANCE_SCHEDULE` y ordinal del segmento. El escritor y su auditoría son transaccionales; la clave de idempotencia/fingerprint incluye la procedencia semántica y la secuencia exacta de segmentos.

El motivo continúa siendo evidencia de auditoría, pero no forma parte del fingerprint M04 histórico: esto preserva la reproducción de solicitudes M04 anteriores que no trataban el motivo como parte semántica de la carga. No se agregan columnas ni tablas y no se modifica el esquema instalado.

Las plantillas BREAK existentes sin esta procedencia no se convierten ni se presentan automáticamente como comida. En el directorio, un `BREAK` no acreditado se muestra como «Pausa programada»; solo el segmento con metadata consistente se muestra como «Comida».

## Límites de política

Este addendum no define si la comida es pagada, computable o descontable. No calcula tiempo efectivo o remunerado, no altera J1/J2, no exige ni genera marcaciones de salida/regreso de comida y no crea marcaciones ficticias. La duración visible corresponde al intervalo programado; el resumen indica expresamente que el tiempo efectivo o remunerado no se calcula.

## Guardado, localidad e historial

Primero se resuelve o crea la plantilla mediante M04 y después la semana habitual se persiste en una única operación atómica mediante M03. Ambos escritores vuelven a validar actor, permiso, localidad, fechas, pertenencia canónica del trabajador, idempotencia y lectura de confirmación. Se conservan los guardas de conflicto temporal, asignaciones obsoletas y jornadas ya materializadas.

La creación de una plantilla M04 puede confirmarse antes de que M03 termine. Si M03 falla, la respuesta no declara completa la configuración y permite reintentar el mismo perfil; la plantilla exacta puede reutilizarse. No se altera ni elimina el historial previo.

Las plantillas GLOBAL son compartidas según su alcance institucional; las STATION se consultan y reutilizan solo para la localidad correspondiente. El nombre histórico de una plantilla no cambia su alcance almacenado.

## Persistencia instalada

No se requiere migración. Los intervalos y offsets se guardan en las tablas M04 existentes; la semántica explícita de comida usa el JSON de auditoría ya disponible. La prueba aislada de MariaDB usa un esquema sintético efímero y no instala DDL en `bd_admongas` ni en Plesk.
