# Avisos del calendario por Telegram

La cuarta y quinta entradas antiguas son dos horarios del mismo proceso: 10:00 y 14:00 de `America/Mexico_City`. El proceso anterior seleccionaba estaciones con `numlista <= 8`, actividades pendientes cuya fecha de inicio es anterior al día actual y cursos pendientes con fecha programada anterior al día actual. Incluía cursos de todas las categorías; conservar ese alcance no implica que las tareas de programación de cursos se mezclen.

El proceso registra avisos en la campana de Portal3 y los envía por Telegram. Los destinatarios son responsables activos de puestos 6 y 7 de cada estación. Telegram solo se envía a cuentas con un vínculo verificado y no compartido, usando `TokenTelegram::verifiedBindingForUser`; responsables sin vínculo válido reciben la campana y se omiten para Telegram. No se envían correos ni notificaciones del navegador. Un aviso resume los pendientes de la estación; no lista nombres de otras personas.

## Horario y estado

El proceso revisa cada 30 segundos y solo inicia cada turno entre las 10:00 y las 10:04 o entre las 14:00 y las 14:04. Una tanda iniciada en ese intervalo puede terminar después. Si el servicio estuvo apagado durante toda la ventana, ese turno se omite; no se envían avisos retrasados automáticamente.

El archivo privado `calendario-telegram.json` registra el estado por fecha, turno y usuario. Antes de enviar se guarda una reserva, y al concluir se registra `enviado` o `fallido_o_incierto`. En caso de interrupción o respuesta ambigua no se reintenta automáticamente: podría haberse entregado el mensaje. Se requiere revisión manual. El bloqueo de archivo y el estado coordinan una sola instancia que comparte el mismo directorio; dos servidores o directorios de estado diferentes podrían duplicar avisos. Conservar y respaldar ese estado; no borrarlo durante el funcionamiento normal.

El resultado `enviado` significa que Telegram aceptó la solicitud, no que la persona haya leído el mensaje. Los avisos de campana se registran mediante `Portal3NotificacionesService`; el servicio no cambia los pendientes ni requiere migraciones. El estado anti duplicados de Telegram se guarda en el directorio privado del servicio.

## Modo seguro y diagnóstico

La plantilla deja `PORTAL_AVISOS_TELEGRAM_HABILITADO=0` y la lista de destinatarios vacía, por lo que no enviará mensajes hasta configurarse expresamente. `PORTAL_AVISOS_TELEGRAM_USUARIOS` acepta IDs numéricos separados por comas; `todos` selecciona a todos los responsables elegibles y requiere autorización explícita para el ambiente. En Demo se debe comenzar con una lista de destinatarios de prueba específicamente autorizados, sin enviar a responsables reales por accidente.

```bash
php scripts/diagnosticar_avisos_calendario.php
```

El diagnóstico consulta únicamente cantidades por estación; no imprime tokens, chats ni correos y no envía mensajes. También es posible usar `php scripts/automatizacion_avisos_calendario.php --dry-run`. El diagnóstico de todos los responsables no aplica la lista restringida de pruebas, por lo que no es una confirmación de cuántos mensajes se enviarán en una prueba controlada.

## Instalación y transición

La plantilla de systemd es `deploy/systemd/portal3-avisos-calendario-telegram.service`; producción usa `deploy/systemd/portal3-avisos-calendario-telegram-prod.service`. La automatización de Portal3 debe fijar base `admongas_portal`, `APP_ENV=prod`, perfil de bot `DEV`, estado privado `/var/lib/portal3/automatizacion-prod` y puestos 6 y 7. La transición no desactiva tareas antiguas de Plesk. Telegram se limita a vínculos verificados vigentes.

El código antiguo contiene una credencial de mensajería embebida y desactiva la verificación TLS. Debe tratarse como una credencial expuesta y revisarse su rotación mediante el administrador del proveedor, sin copiarla a Portal3 ni compartirla en registros o chat.

## Pruebas aisladas

```bash
php tests/calendario_avisos_diagnostico_regression.php
php tests/calendario_avisos_telegram_regression.php
```

Las pruebas usan SQLite y funciones de envío simuladas. No envían mensajes reales ni prueban la conexión de Telegram o la entrega en Demo.
