# Automatizaciones de Bitácora: preparación local

Estas tareas se migran en el orden de la lista anterior. Las tres notificaciones utilizan un servicio y los seis procesos de generación utilizan otro. La configuración inicial de ambas plantillas mantiene los envíos y las escrituras deshabilitados. Ningún servicio se instala o activa automáticamente al publicar los archivos.

| Orden de la lista | Proceso | Horario diario, Ciudad de México |
|---|---|---|
| 1 | Aviso de verificaciones pendientes | 16:00 |
| 2 | Aviso de verificaciones pendientes | 12:00 |
| 3 | Aviso de verificaciones pendientes | 08:00 |
| 4 | Generación de verificaciones semanales | 07:00 |
| 5 | Generación de verificaciones de limpieza | 06:00 |
| 6 | Generación de verificaciones de mantenimiento | 05:00 |
| 7 | Generación de verificaciones semanales | 04:00 |
| 8 | Generación de verificaciones de mantenimiento | 02:00 |
| 9 | Generación de verificaciones de limpieza | 00:00 |

Los horarios se dedujeron de la captura de Plesk compartida. Confirmar la versión real de los scripts, sus bases y horarios en cada ambiente antes de sustituirlos. No modificar `bitacora-api-app`, Plesk, producción, datos ni permisos sin la autorización específica correspondiente.

## Avisos de Bitácora: Telegram

La copia local de la tarea anterior consultaba verificaciones pendientes y responsables activos de puesto 6. La nueva automatización envía únicamente por Telegram a responsables con vinculación verificada; no envía notificaciones a la aplicación móvil. Su alcance incluye estaciones con pendientes, sin limitarse a `numlista <= 8`.

El servicio inicia cada turno solo entre el minuto 00 y el 04 de los horarios indicados. Si estuvo apagado durante toda una ventana, no envía ese turno tarde. Puede terminar de enviar después de la ventana si la tanda tarda más. Cada destinatario y canal se reserva en el estado privado antes del envío; un resultado fallido o incierto no se reintenta automáticamente, porque el proveedor podría haberlo entregado. Revisar el registro antes de una acción manual. `enviado` significa que el proveedor aceptó la solicitud, no que la persona la leyó. El bloqueo y el estado solo coordinan procesos que comparten el mismo directorio; dos servidores o directorios distintos pueden duplicar avisos.

```bash
php scripts/diagnosticar_avisos_bitacora.php
```

El diagnóstico consulta únicamente cantidades por estación. No expone tokens, no cambia la base y no envía mensajes. Las funciones de prueba en `tests/bitacora_avisos_*` utilizan SQLite y emisores simulados.

La plantilla mantiene los envíos deshabilitados y no especifica destinatarios. Antes de una prueba real se debe acordar una lista de usuarios; `PORTAL_BITACORA_AVISOS_USUARIOS=todos` incluye a todos los responsables elegibles. Si nadie tiene Telegram verificado, no se enviarán avisos.

## Generación de verificaciones

El selector `ubicacion = 1` proviene de la copia local del proceso antiguo. Limpieza busca un único equipo con detalle `Limpieza`; semanal usa el calendario semanal de mantenimiento; mantenimiento usa el mes y el programa anual de cada estación. La hora almacenada se conserva como `08:00:00`, igual que el proceso anterior. Un turno de cada tipo se repite más tarde y se evita crear otro registro para la misma estación, equipo y fecha si ya existe uno.

La implementación prepara el detalle común y las variantes que la copia local del proceso antiguo aplica a detectores, extintores y pruebas de hermeticidad. La inserción del encabezado usa el identificador autoincremental en lugar de `MAX(id) + 1`, y la operación se hace en una transacción con bloqueos de estación y de aplicación. Se exige InnoDB, `id` autoincremental y revisión de disparadores de inserción visibles en las tablas de destino; el administrador debe confirmar que la cuenta de consulta tiene visibilidad suficiente de metadatos. No se actualizan ni eliminan verificaciones existentes. Las fechas en cero y campos vacíos se conservan para compatibilidad con el proceso anterior y requieren validar el modo SQL del entorno real.

Los bloqueos no coordinan con scripts antiguos ni con escrituras externas que no los respeten. Como no hay una restricción única confirmada para estación, equipo y fecha, no puede garantizarse la ausencia de duplicados frente a escritores concurrentes externos. No habilitar la tarea mientras estén activas las tareas antiguas sobre la misma base; coordinar su transición únicamente con autorización específica.

```bash
php scripts/diagnosticar_programacion_bitacora.php --tipo=semanal
php scripts/diagnosticar_programacion_bitacora.php --tipo=limpieza
php scripts/diagnosticar_programacion_bitacora.php --tipo=mantenimiento
```

Los diagnósticos solo leen datos. La plantilla `deploy/systemd/portal3-programacion-bitacora.service` deja `PORTAL_BITACORA_PROGRAMACION_HABILITADA=0` hasta revisar las versiones del servidor, esquema, diagnósticos y transición. Los seis horarios inician dentro de los primeros cinco minutos; si el servicio pierde una ventana no recupera esa ejecución, aunque el segundo horario diario del mismo tipo sigue disponible. Una interrupción tras confirmar la transacción se revisa al reiniciar; la comprobación de registros existentes evita recrearlos en el mismo día bajo la misma coordinación.

## Pruebas locales

```bash
php tests/bitacora_avisos_diagnostico_regression.php
php tests/bitacora_avisos_envio_regression.php
php tests/bitacora_programacion_plan_regression.php
php tests/bitacora_programacion_regression.php
php tests/bitacora_programacion_horario_regression.php
```

Estas pruebas usan SQLite en memoria o proveedores simulados. No prueban la escritura MySQL de Demo, las tareas heredadas del servidor, ni una entrega real.
