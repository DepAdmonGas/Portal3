# Guía de avisos automáticos de Portal3

Esta guía describe cómo diseñar, probar, desplegar y operar avisos automáticos que se muestran en la campana de Portal3 y, cuando el usuario tenga Telegram vinculado y verificado, se envían también por Telegram.

Está basada en los flujos de avisos de cursos SASISOPA y SGM que existen en este checkout. Para otro módulo se debe adaptar el filtro y el mensaje a su modelo y permisos reales; no basta con copiar el nombre del módulo.

## 1. Qué hace cada canal

| Canal | Qué recibe el usuario | Requisito | Qué confirma la ejecución |
| --- | --- | --- | --- |
| Campana de Portal3 | Aviso privado asociado a su cuenta, visible desde las notificaciones de Portal3 | Cuenta activa y elegible para el módulo | Que la fila se insertó o quedó confirmada en `portal3_notificaciones` |
| Telegram | El mismo aviso, enviado al chat vinculado a la cuenta | Vínculo Telegram vigente, verificado y con `chat_id` válido; credencial del bot correcta | Que Telegram aceptó la solicitud. No prueba que la persona leyó el mensaje |

La campana y Telegram son canales independientes. Si falla Telegram, el aviso de Portal3 puede quedar registrado. Una cuenta sin Telegram verificado conserva el aviso de campana y se omite para Telegram.

Una ejecución por módulo crea avisos separados. Una cuenta con ambos permisos y pendientes de ambos módulos puede recibir el aviso SASISOPA y el aviso SGM; tener permiso solo en uno no debe incluirla en el otro.

## 2. Flujo de una automatización

El flujo vigente de cursos es:

1. `systemd` dispara una unidad `.timer` en los horarios configurados.
2. La unidad `.service` ejecuta PHP con el usuario `admongas`, desde el checkout del sitio y con las variables de ambiente del entorno.
3. El script valida el ambiente y la base de datos esperados.
4. El script calcula los pendientes por módulo y arma destinatarios dentro del alcance de cada cuenta o de su configuración multiestación.
5. El permiso efectivo de lectura del módulo debe estar habilitado para el usuario. Para los cursos se consultan los permisos específicos `sasisopa-cursos` y `sgm-cursos`, que corresponden a las opciones **Cursos (SASISOPA)** y **Cursos (SGM)** del menú.
6. El aviso se registra en `portal3_notificaciones` con usuario, estación, fuente, clave de evento, título, contenido y fecha. La llave única por usuario, fuente y evento evita duplicar el mismo aviso.
7. Si existe un vínculo Telegram verificado y válido, el script envía el mensaje al chat registrado. Los avisos sin vínculo siguen disponibles en la campana.
8. El script informa cuántos avisos se escribieron, cuántos mensajes Telegram se aceptaron y cuántos destinatarios no tienen vínculo.

La tabla institucional `portal3_notificaciones` debe existir en la base del sitio. El SQL de referencia está en `database/migrations/tb_portal3_notificaciones.sql`. No ejecutes una migración en un servidor sin confirmar primero el esquema, el ambiente y la autorización para modificar la base.

## 3. Elegir destinatarios y permisos

Antes de programar un aviso, define por escrito:

- **Evento:** qué condición convierte algo en pendiente o notificable.
- **Audiencia:** qué cuentas activas deben recibirlo.
- **Permiso:** la clave exacta de módulo habilitada en Portal3.
- **Alcance:** usuario, estación, multiestación u otra relación institucional.
- **Frecuencia:** qué días y horarios se ejecuta, con zona `America/Mexico_City`.
- **Idempotencia:** cómo distinguir un evento/turno ya procesado.
- **Contenido:** mensaje breve y accionable, con una ruta válida de Portal3.
- **Canales:** campana para elegibles; Telegram únicamente para vínculo verificado.

No infieras el permiso por el título de la pantalla. Revisa `app/Services/MenuService.php`, el controlador que protege la ruta y la configuración del catálogo de módulos. `ModuloService::puedeLeerModulo($usuarioId, $clave)` confirma que el módulo está activo y que el usuario tiene lectura efectiva por permiso individual o de rol. Si hay error consultando el permiso, devuelve falso.

En cursos, los permisos correctos son:

| Opción visible | Categoría de cursos | Permiso que debe filtrar destinatarios | Ruta |
| --- | --- | --- | --- |
| Cursos (SASISOPA) | `SASISOPA` | `sasisopa-cursos` | `/sasisopa/cursos` |
| Cursos (SGM) | `SGM` | `sgm-cursos` | `/sgm/cursos` |

Los permisos raíz `sasisopa` y `sgm` no sustituyen los permisos específicos de cursos. Esta distinción evita que una notificación siga una audiencia distinta a la tarjeta que habilita Cursos.

## 4. Componentes de cursos en este repositorio

| Entorno | Script | Unidad de servicio | Unidad de horario |
| --- | --- | --- | --- |
| Demo SASISOPA | `scripts/diagnosticar_recordatorios_cursos_sasisopa_demo.php` | `deploy/systemd/portal3-avisos-cursos-sasisopa-demo.service` | `deploy/systemd/portal3-avisos-cursos-sasisopa-demo.timer` |
| Demo SGM | `scripts/diagnosticar_recordatorios_cursos_sasisopa_demo.php` | `deploy/systemd/portal3-avisos-cursos-sgm-demo.service` | `deploy/systemd/portal3-avisos-cursos-sgm-demo.timer` |
| Producción SASISOPA | `scripts/automatizacion_avisos_cursos_prod.php` | `deploy/systemd/portal3-avisos-cursos-sasisopa-prod.service` | `deploy/systemd/portal3-avisos-cursos-sasisopa-prod.timer` |
| Producción SGM | `scripts/automatizacion_avisos_cursos_prod.php` | `deploy/systemd/portal3-avisos-cursos-sgm-prod.service` | `deploy/systemd/portal3-avisos-cursos-sgm-prod.timer` |

El script de Producción recibe `PORTAL3_CURSOS_MODULO=sasisopa` o `sgm`. El diagnóstico de Demo recibe lo mismo; SASISOPA es el valor predeterminado si se omite.

En cursos, el plan considera usuarios activos con permisos de lectura en la opción de cursos correspondiente y cursos de esa categoría pendientes (`estado = 0`) con fecha programada hasta el día de corte. El plan respeta la asignación individual y el alcance multiestación configurado para cada cuenta.

### Horarios actuales

Los timers usan `America/Mexico_City` y se ejecutan lunes, miércoles y viernes:

| Módulo | Horarios |
| --- | --- |
| SASISOPA | 08:15 y 12:15 |
| SGM | 08:30 y 12:30 |

Demo tiene `AccuracySec=1min`; Producción usa `AccuracySec=1s`. Para cambiar horarios, edita el `.timer` correspondiente, instala la unidad actualizada, ejecuta `systemctl daemon-reload` y confirma `systemctl list-timers`. El filtro horario interno del script de Producción debe coincidir con el `.timer`.

## 5. Antes de conectarte por SSH

Confirma qué instancia estás administrando. No corras el script de Demo dentro del checkout de Producción, ni el script de Producción desde el checkout de Demo.

```bash
# Demo
cd /var/www/vhosts/admongas.com.mx/demo.admongas.com.mx/Portal3 || exit 1
pwd

# Producción: ejecutar solo en otra sesión o después de terminar y verificar Demo
cd /var/www/vhosts/admongas.com.mx/portal3.admongas.com.mx/Portal3 || exit 1
pwd
```

La aplicación valida `DB_DATABASE` y la base conectada. Demo espera `bd_admongas_v2_preprod`; Producción espera `admongas_portal`. Una configuración incorrecta debe detenerse sin escribir datos. Un mensaje como `La configuración no corresponde a Demo` significa que el comando se ejecutó en el checkout equivocado o con el `.env` equivocado; vuelve a confirmar `pwd` y no intentes quitar la validación.

Antes de actualizar un checkout con Git:

```bash
git status --short
git branch --show-current
git fetch origin
```

Si hay cambios locales, detente y consérvalos. No uses `git reset --hard`, no limpies archivos y no cambies de rama a ciegas. Si el sitio sigue `main` y el árbol está limpio:

```bash
git pull --ff-only origin main
```

Si Plesk administra el despliegue mediante su integración Git, usa la rama configurada para ese sitio y su acción de actualización/despliegue. El push a GitHub por sí solo no garantiza que Plesk haya actualizado el checkout.

Después de actualizar código, puedes confirmar el filtro de cursos en Producción:

```bash
grep -n "puedeLeerModulo" scripts/automatizacion_avisos_cursos_prod.php
```

Para estos avisos debe aparecer el uso de `$modulo . '-cursos'`.

## 6. Instalar o actualizar unidades systemd

Los scripts se cargan desde el checkout en cada ejecución. Las unidades `.service` y `.timer` viven en `/etc/systemd/system`. Los siguientes bloques instalan las cuatro unidades de un entorno; elige el bloque que corresponda y confirma cada destino antes de ejecutarlo.

### Demo

```bash
cd /var/www/vhosts/admongas.com.mx/demo.admongas.com.mx/Portal3 || exit 1

install -o root -g root -m 0644 deploy/systemd/portal3-avisos-cursos-sasisopa-demo.service /etc/systemd/system/
install -o root -g root -m 0644 deploy/systemd/portal3-avisos-cursos-sasisopa-demo.timer /etc/systemd/system/
install -o root -g root -m 0644 deploy/systemd/portal3-avisos-cursos-sgm-demo.service /etc/systemd/system/
install -o root -g root -m 0644 deploy/systemd/portal3-avisos-cursos-sgm-demo.timer /etc/systemd/system/

systemd-analyze verify /etc/systemd/system/portal3-avisos-cursos-sasisopa-demo.service /etc/systemd/system/portal3-avisos-cursos-sasisopa-demo.timer /etc/systemd/system/portal3-avisos-cursos-sgm-demo.service /etc/systemd/system/portal3-avisos-cursos-sgm-demo.timer
systemctl daemon-reload
systemctl enable --now portal3-avisos-cursos-sasisopa-demo.timer portal3-avisos-cursos-sgm-demo.timer
```

### Producción

```bash
cd /var/www/vhosts/admongas.com.mx/portal3.admongas.com.mx/Portal3 || exit 1

install -o root -g root -m 0644 deploy/systemd/portal3-avisos-cursos-sasisopa-prod.service /etc/systemd/system/
install -o root -g root -m 0644 deploy/systemd/portal3-avisos-cursos-sasisopa-prod.timer /etc/systemd/system/
install -o root -g root -m 0644 deploy/systemd/portal3-avisos-cursos-sgm-prod.service /etc/systemd/system/
install -o root -g root -m 0644 deploy/systemd/portal3-avisos-cursos-sgm-prod.timer /etc/systemd/system/

systemd-analyze verify /etc/systemd/system/portal3-avisos-cursos-sasisopa-prod.service /etc/systemd/system/portal3-avisos-cursos-sasisopa-prod.timer /etc/systemd/system/portal3-avisos-cursos-sgm-prod.service /etc/systemd/system/portal3-avisos-cursos-sgm-prod.timer
systemctl daemon-reload
systemctl enable --now portal3-avisos-cursos-sasisopa-prod.timer portal3-avisos-cursos-sgm-prod.timer
```

La instalación fija dueño `root:root` y modo `0644` en los archivos de unidad; systemd ejecuta los servicios como `admongas`. No habilites las unidades `.service` directamente: habilita los `.timer`. Los servicios son `Type=oneshot` y el timer los llama en cada turno. `enable --now` es idempotente si el timer ya está habilitado.

Si solo cambió un `.php` y las unidades no cambiaron, no hace falta instalar unidades ni ejecutar `daemon-reload`; el siguiente arranque del servicio leerá el PHP vigente. Si cambian `.service` o `.timer`, sí instala las unidades y recarga systemd.

## 7. Pruebas seguras en Demo

### 7.1 Diagnóstico de solo lectura

Desde el checkout de Demo, sin variables de prueba ni `PROGRAMADO`, el script muestra conteos y vistas previas. Inicia una transacción de solo lectura y hace rollback; no crea campana ni envía Telegram.

```bash
cd /var/www/vhosts/admongas.com.mx/demo.admongas.com.mx/Portal3 || exit 1

runuser -u admongas -- env PORTAL3_CURSOS_MODULO=sasisopa \
  /opt/plesk/php/8.3/bin/php scripts/diagnosticar_recordatorios_cursos_sasisopa_demo.php

runuser -u admongas -- env PORTAL3_CURSOS_MODULO=sgm \
  /opt/plesk/php/8.3/bin/php scripts/diagnosticar_recordatorios_cursos_sasisopa_demo.php
```

Revisa `entorno`, `modulo`, `modo`, conteos personales/multiestación y `vistas_previas`. `telegram_posible` o `vinculo_verificado` debe ser positivo para que una cuenta pueda recibir Telegram. El diagnóstico puede mostrar contenido de ejemplo de negocio; no publiques su salida completa en lugares públicos.

### 7.2 Probar campana para una sola cuenta

Elige una cuenta de prueba Demo con permiso de cursos y pendientes reales. Define su ID en `<ID_USUARIO_DEMO>`:

```bash
cd /var/www/vhosts/admongas.com.mx/demo.admongas.com.mx/Portal3 || exit 1
read -r -p "ID de la cuenta de prueba Demo: " ID_USUARIO_DEMO
[[ "$ID_USUARIO_DEMO" =~ ^[1-9][0-9]*$ ]] || { echo "ID inválido" >&2; exit 1; }

runuser -u admongas -- env PORTAL3_CURSOS_MODULO=sasisopa PORTAL3_SASISOPA_PRUEBA_USUARIO="$ID_USUARIO_DEMO" \
  /opt/plesk/php/8.3/bin/php scripts/diagnosticar_recordatorios_cursos_sasisopa_demo.php

runuser -u admongas -- env PORTAL3_CURSOS_MODULO=sgm PORTAL3_SGM_PRUEBA_USUARIO="$ID_USUARIO_DEMO" \
  /opt/plesk/php/8.3/bin/php scripts/diagnosticar_recordatorios_cursos_sasisopa_demo.php
```

Este modo escribe o actualiza un aviso marcado `PRUEBA` en la campana de esa cuenta. No manda Telegram si no se define la variable `PORTAL3_<MODULO>_PRUEBA_TELEGRAM=1`. Si no hay pendientes o falta el permiso, el script termina con error y no registra la prueba.

### 7.3 Probar Telegram en Demo

Primero vincula una cuenta de prueba al bot DEMO mediante el flujo normal de Perfil/Telegram de Demo y confirma que el estado quede verificado. El diagnóstico anterior de esta tarea encontró cuentas sin vínculo; en ese estado solo se puede probar la campana.

Después de la verificación, usa la cuenta de prueba y el módulo correspondiente. El servicio del bot DEMO debe estar configurado, el chat debe ser accesible y el directorio de estado debe existir y ser escribible por `admongas`:

```bash
cd /var/www/vhosts/admongas.com.mx/demo.admongas.com.mx/Portal3 || exit 1
read -r -p "ID de la cuenta de prueba Demo: " ID_USUARIO_DEMO
[[ "$ID_USUARIO_DEMO" =~ ^[1-9][0-9]*$ ]] || { echo "ID inválido" >&2; exit 1; }

runuser -u admongas -- env TELEGRAM_BOT_PROFILE=DEMO \
  STATE_DIRECTORY=/var/lib/portal3-avisos-cursos-sgm-demo \
  PORTAL3_CURSOS_MODULO=sgm PORTAL3_SGM_PRUEBA_USUARIO="$ID_USUARIO_DEMO" \
  PORTAL3_SGM_PRUEBA_TELEGRAM=1 \
  /opt/plesk/php/8.3/bin/php scripts/diagnosticar_recordatorios_cursos_sasisopa_demo.php
```

Para SASISOPA cambia el módulo a `sasisopa`, el prefijo a `PORTAL3_SASISOPA_` y el estado a `/var/lib/portal3-avisos-cursos-sasisopa-demo`. La prueba registra el aviso de campana y luego intenta enviar ese aviso a Telegram al vínculo verificado de la cuenta. El código confirma que el token responde como el bot DEMO esperado. `telegram_enviados: 1` confirma aceptación de Telegram; `estado_vinculo_telegram: sin_vinculo` significa que no se intentó enviar a Telegram.

No uses un ID de chat de Producción ni el perfil `DEV` para esta prueba. Si se usa `CHAT_PRUEBA`, debe ser un ID positivo y coincidir con el chat verificado de esa cuenta; no es un bypass de vinculación.

## 8. Diagnóstico `--dry-run` en Producción

Hazlo únicamente desde el checkout de Producción después de desplegar el script actualizado. El modo `--dry-run` verifica alcance y vínculos, pero reporta `avisos_escritos: 0` y `telegram_enviados: 0`.

```bash
cd /var/www/vhosts/admongas.com.mx/portal3.admongas.com.mx/Portal3 || exit 1

runuser -u admongas -- env APP_ENV=prod TELEGRAM_BOT_PROFILE=DEV \
  PORTAL3_CURSOS_MODULO=sasisopa PORTAL3_CURSOS_PROGRAMADO=1 \
  /opt/plesk/php/8.3/bin/php scripts/automatizacion_avisos_cursos_prod.php --dry-run

runuser -u admongas -- env APP_ENV=prod TELEGRAM_BOT_PROFILE=DEV \
  PORTAL3_CURSOS_MODULO=sgm PORTAL3_CURSOS_PROGRAMADO=1 \
  /opt/plesk/php/8.3/bin/php scripts/automatizacion_avisos_cursos_prod.php --dry-run
```

La salida debe indicar `entorno: Producción`, módulo esperado y modo `diagnostico_solo_lectura`. `usuarios_elegibles` cuenta avisos de campana previstos; `usuarios_con_chat_telegram_verificado` cuenta destinatarios de Telegram. Un conteo de Telegram igual a cero no impide avisos de campana. No ejecutes el modo normal para “probar” en otro horario: el script solo procesa el turno configurado y puede salir con `fuera_de_horario`.

## 9. Confirmar la programación y revisar resultados

### Estado de timers

```bash
# Demo
systemctl is-enabled portal3-avisos-cursos-sasisopa-demo.timer portal3-avisos-cursos-sgm-demo.timer
systemctl is-active portal3-avisos-cursos-sasisopa-demo.timer portal3-avisos-cursos-sgm-demo.timer
systemctl list-timers --all --no-pager | grep -E 'portal3-avisos-cursos-(sasisopa|sgm)-demo'

# Producción
systemctl is-enabled portal3-avisos-cursos-sasisopa-prod.timer portal3-avisos-cursos-sgm-prod.timer
systemctl is-active portal3-avisos-cursos-sasisopa-prod.timer portal3-avisos-cursos-sgm-prod.timer
systemctl list-timers --all --no-pager | grep -E 'portal3-avisos-cursos-(sasisopa|sgm)-prod'
```

`enabled` indica que el timer se inicia con el sistema; `active` indica que está cargado ahora. `list-timers` muestra próxima y última activación. La última activación no basta para confirmar que el servicio concluyó correctamente; comprueba journal:

```bash
# Demo
journalctl -u portal3-avisos-cursos-sasisopa-demo.service -u portal3-avisos-cursos-sgm-demo.service -n 80 --no-pager

# Producción
journalctl -u portal3-avisos-cursos-sasisopa-prod.service -u portal3-avisos-cursos-sgm-prod.service -n 80 --no-pager
```

También puedes revisar un solo módulo con `-u <unidad.service>` y acotar el periodo con `--since 'today'`. Evita publicar logs que contengan mensajes de usuarios.

Interpreta el JSON de la ejecución programada:

- `usuarios_objetivo`: cuentas elegibles en esa ejecución.
- `campanas_nuevas`: filas nuevas en Portal3; cero puede significar que el evento ya existía por la llave única.
- `telegram_enviados`: solicitudes que Telegram aceptó.
- `telegram_sin_vinculo`: usuarios elegibles que conservan campana pero no tienen destino Telegram válido.
- `telegram_ya_reservados`: el estado anti duplicados ya reservó ese aviso para ese usuario.
- `telegram_fallidos_o_inciertos`: Telegram no confirmó el envío; no reintentes a ciegas, revisa el journal y el estado.
- `avisos_con_contenido_no_confirmado`: la fila no se pudo volver a leer con contenido idéntico; Telegram se omite para ese aviso.

Un aviso puede estar en la campana aunque Telegram haya fallado. `telegram_enviados` no acredita lectura del destinatario.

## 10. Idempotencia y archivos de estado

La tabla usa la llave única `(usuario_id, fuente, evento_clave)`. En Producción, cursos usan fuente `cursos_sasisopa` o `cursos_sgm` y una clave que incluye fecha, turno y módulo. La notificación de campana no se vuelve a insertar para la misma llave.

Telegram usa además un archivo diario de reservas dentro de `STATE_DIRECTORY`, creado por systemd con modo `0700`; el archivo usa modo `0600`. La reserva se guarda antes de solicitar el envío para evitar duplicados ante concurrencia. Si el proceso se interrumpe o el resultado es ambiguo, revisa manualmente antes de volver a enviar.

No borres, edites ni reemplaces manualmente esos archivos de `/var/lib/portal3-avisos-cursos-*-{demo,prod}`. Una nueva carpeta de estado o eliminar el registro puede hacer que un mensaje se considere nuevo y se duplique.

## 11. Adaptar el patrón a otro módulo

Para añadir otro tipo de aviso (por ejemplo, una verificación, requisito, firma o mantenimiento):

1. Localiza un módulo comparable que ya registre en campana o use Telegram. Revisa script, modelos/servicios, rutas, menú y unidades en `deploy/systemd`.
2. Define la condición de negocio y valida estados pendientes y vigencia desde la fuente real. No construyas destinatarios desde datos recibidos del navegador.
3. Identifica la clave de permiso exacta que habilita la vista/acción para el usuario. Filtra con `ModuloService::puedeLeerModulo($usuarioId, $claveReal)` y agrega el alcance de estación/multiestación que corresponda.
4. Construye un mensaje útil, sin secretos ni datos personales de terceros, e incluye una ruta Portal3 de destino.
5. Registra en `portal3_notificaciones` con `fuente` propia y `evento_clave` estable. Asegura una llave idempotente por usuario y evento; usa el patrón de `insertOrIgnore`/confirmación del servicio existente.
6. Resuelve el vínculo con el patrón institucional `TokenTelegram` y envía solo si está verificado, tiene chat positivo y el bot de ese entorno está explícitamente seleccionado.
7. Agrega un diagnóstico seguro de solo lectura. Para probar la campana, agrega un modo de una sola cuenta. Para Telegram, exige una cuenta verificada o un destino de prueba igualmente verificado y restringido.
8. Agrega un `.service` y `.timer` distintos para Demo y Producción. Define ambiente, bot, directorio de estado, usuario de ejecución, horarios y guardas explícitas.
9. Prueba primero Demo: diagnóstico, una cuenta, campana, y Telegram solo con bot DEMO y una cuenta de prueba vinculada.
10. Despliega a Producción, corre `--dry-run`, confirma conteos y habilita el timer solo después de revisar el alcance.
11. Verifica `systemd-analyze verify`, `systemctl list-timers` y el journal del primer turno. Documenta fuente, permiso, horarios y resultado.

No reutilices automáticamente la consulta de cursos ni sus permisos para otro dominio. No dupliques una automatización si una ya existente puede ampliarse de manera segura.

## 12. Errores comunes

| Síntoma | Causa probable | Qué revisar |
| --- | --- | --- |
| `La configuración no corresponde a Demo` | Se ejecutó el diagnóstico desde Producción o `.env` apunta a otra base | `pwd`, rama, `.env` del checkout y base conectada; no anules la guarda |
| `No hay un token Telegram ... válido` | Perfil o credencial ausente | `.env`/ambiente del sitio y `TELEGRAM_BOT_PROFILE`; no imprimir el token |
| `telegram_posible: 0` | No existen vínculos verificados válidos en el alcance | Perfil de usuario, bot de ese entorno y estado de vinculación |
| `sendMessage ... chat not found` | Chat inválido, el usuario no inició el bot o la vinculación apunta a chat no accesible | Verifica vínculo y que la cuenta haya iniciado el bot correspondiente |
| Timer habilitado, pero no hay avisos en journal | El siguiente horario aún no ocurre o el servicio falló fuera de la vista del journal | `list-timers`, `systemctl status <service>`, `journalctl -u <service>` |
| `fuera_de_horario` en ejecución manual de Producción | Se invocó fuera de los horarios permitidos | Usa `--dry-run` para inspección; espera el siguiente turno para el flujo real |
| Campana creada y Telegram cero | No hay vínculo, hay reserva previa o Telegram falló | JSON final y journal; la campana y Telegram son independientes |
| Cambios en GitHub, pero no en Plesk | Plesk sigue otra rama o aún no actualizó/desplegó | Rama configurada, estado Git limpio y mecanismo de despliegue del dominio |

## 13. Seguridad y límites operativos

- No guardes tokens, IDs privados de chat ni contraseñas en Git, documentos, capturas o comandos que queden en historiales compartidos. El bot se selecciona con `TELEGRAM_BOT_PROFILE`; las credenciales deben estar en el mecanismo seguro del entorno.
- Demo usa exclusivamente el perfil `DEMO`; las unidades de Producción de cursos usan `DEV`. No cambies perfiles para “hacer que funcione” sin verificar la credencial y el bot destino.
- No envíes una prueba masiva como primer test. Empieza por diagnóstico sin escritura, luego una cuenta de prueba y finalmente el horario normal.
- No uses `--dry-run` como prueba de llegada: solo calcula la audiencia. La prueba de campana requiere una fila y la de Telegram requiere un destino verificado.
- No desactives guardas de base, entorno, permisos, horario, estado ni verificación de Telegram para acelerar una prueba.
- No compartas salidas completas de diagnóstico o journal si muestran datos de operación; comparte solo entorno, módulo, modo y conteos necesarios.

## Referencias del checkout

- `scripts/diagnosticar_recordatorios_cursos_sasisopa_demo.php`
- `scripts/automatizacion_avisos_cursos_prod.php`
- `app/Services/Portal3NotificacionesService.php`
- `app/Services/ModuloService.php`
- `app/Services/TelegramService.php`
- `app/Models/Operativo/TokenTelegram.php`
- `app/Services/MenuService.php`
- `database/migrations/tb_portal3_notificaciones.sql`
- `deploy/systemd/portal3-avisos-cursos-*.service`
- `deploy/systemd/portal3-avisos-cursos-*.timer`
- `docs/Telegram/README.md`
