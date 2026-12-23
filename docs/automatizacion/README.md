# Automatización de Portal3: cursos SASISOPA

## Alcance

Está preparada la primera tarea de la lista: la programación anual de cursos **SASISOPA**. Existe una segunda implementación independiente para SGM, descrita en [SGM.md](SGM.md); este servicio no programa SGM ni modifica sus registros. El programa anual de mantenimiento se describe en [MANTENIMIENTO.md](MANTENIMIENTO.md) y los avisos del calendario por Telegram en [AVISOS_CALENDARIO.md](AVISOS_CALENDARIO.md). La disponibilidad y activación dependen del entorno.

La tarea selecciona temas con categoría `SASISOPA`, estaciones con `numlista <= 8` y su personal activo (`estatus = 0`), de acuerdo con el alcance de `Cron-Cursos.php`. Calcula el mes desde el 1 de enero sumando `confi_mes` y elige un día según `confi_lista`: 0, cualquier día del mes; 1, primera quincena; 2, segunda quincena. Un desplazamiento de 12 meses o más puede producir fechas del año siguiente.

Para no crear nuevamente un curso ya programado, verifica personal, tema y año de la fecha resultante, aunque el usuario haya cambiado de estación. No elimina duplicados anteriores. Las inserciones se hacen en una transacción; si hay configuración inválida o falla una inserción, no se confirma la ejecución. La automatización usa un bloqueo de MySQL/MariaDB y bloquea el personal como el programador existente de Portal3. El bloqueo no controla scripts antiguos que no lo utilicen.

Se conserva `fecha_real = '0000-00-00'`, como `ProgramacionCursosService` vigente. La compatibilidad depende del esquema y del modo SQL del servidor: una simulación de lectura **no comprueba que el servidor acepte la escritura**. Validar primero con una base de prueba autorizada y representativa. No se requiere una migración de base de datos para estos archivos.

## Cómo funciona automáticamente

El servicio `systemd` mantiene activo el proceso PHP y lo reinicia tras un fallo o reinicio del servidor. El año se obtiene automáticamente en la zona `America/Mexico_City`; no hay que configurarlo ni actualizarlo cada año. El proceso revisa cada minuto y ejecuta la tarea una vez a partir del 1 de enero a las 00:00. Si el servicio ya estaba instalado pero estaba apagado en ese momento, la ejecuta al volver a iniciarse. No recupera años anteriores de forma automática. Ante errores reintenta cada cinco minutos.

En la primera instalación, el servicio prepara la próxima ejecución para el siguiente 1 de enero. Si se inicia por primera vez precisamente el 1 de enero, programa el año en curso. Por ejemplo, al instalarlo durante 2026, su primera ejecución será el 1 de enero de 2027; no crea automáticamente cursos de 2026. El año inicial queda registrado para que los reinicios posteriores no lo retrasen.

La fecha y el resultado de la última ejecución correcta se guardan en un archivo JSON en un directorio privado y persistente, fuera del directorio público y de los despliegues. El proceso necesita permiso de escritura allí. Un bloqueo adicional impide dos procesos con el mismo directorio de estado; el bloqueo de base de datos coordina las instancias de esta implementación. Si el proceso se interrumpe después de guardar cursos y antes de guardar el estado, el siguiente intento comprueba los cursos existentes. La ausencia de una restricción única de base de datos no garantiza evitar duplicados frente a procesos antiguos que ignoren estos bloqueos.

## 1. Verificar el entorno

- Confirmar que el servidor es Linux con `systemd`, la ruta absoluta del proyecto, la de PHP CLI 8.2 o superior y el usuario que ejecutará el servicio.
- Comprobar que el reloj del servidor es correcto, que PHP tiene la zona `America/Mexico_City` y que la conexión del proyecto corresponde al ambiente elegido.
- Verificar permisos de lectura de la configuración del proyecto y permisos de lectura y escritura de la cuenta de base de datos sobre las tablas necesarias. No colocar contraseñas en el archivo de servicio ni en la consola compartida.
- Confirmar que el directorio privado de estado es persistente, no público y exclusivo de esta instalación. Mantener sólo una instancia habilitada por base de datos.
- Revisar las tareas legacy de SASISOPA y SGM: antes de activar escrituras hay que coordinar su desactivación o modificación para que no procesen las mismas combinaciones. **No ejecutar en paralelo** la tarea antigua de cursos y la nueva. Estos archivos no cambian Plesk.

## 2. Revisar sin escribir

Desde la raíz del proyecto del ambiente autorizado:

```bash
php scripts/diagnosticar_automatizacion_cursos.php --year=2027
php scripts/automatizacion_sasisopa.php --dry-run --year=2027
```

El diagnóstico es de lectura; la simulación calcula cantidades sin insertar cursos y utiliza bloqueos temporales de base de datos. El año es un ejemplo: elegir el que se revisará. Comparar el número de estaciones, personal, temas existentes y cursos nuevos; revisar categorías sin clasificar y la configuración real. Los registros pueden cambiar antes de la ejecución real, por lo que la cantidad es una estimación, no una reserva.

Probar también una ejecución completa y un reinicio en una base de prueba autorizada, con el mismo esquema y modo SQL del servidor. Verificar que no se repitan cursos, que no se generen temas SGM, que las fechas y la hora sean correctas y que el sistema acepte `fecha_real`. Las pruebas SQLite del repositorio son simuladas y no sustituyen esta validación.

## 3. Preparar e instalar el servicio

Después de publicar los archivos en el ambiente autorizado, un administrador del servidor debe:

1. Crear el directorio privado de estado, asignarlo al usuario del servicio y restringir su acceso. No usar una ruta accesible desde la web.
2. Copiar `deploy/systemd/portal3-automatizacion-sasisopa.service` a `/etc/systemd/system/portal3-automatizacion-sasisopa.service`.
3. Editar esa copia y reemplazar `USUARIO_PORTAL3`, `/RUTA/ABSOLUTA/Portal3`, `/RUTA/ABSOLUTA/php` y `/RUTA/PRIVADA/portal3-automatizacion` por valores reales. No se configura el año.
4. Si el primer inicio ocurre el 1 de enero, el servicio comenzará a generar registros para ese año. Completar primero la revisión y la transición de la tarea anterior.
5. Una vez autorizado el arranque, habilitarlo:

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now portal3-automatizacion-sasisopa.service
sudo systemctl status portal3-automatizacion-sasisopa.service
sudo journalctl -u portal3-automatizacion-sasisopa.service -n 100 --no-pager
```

El alta es una configuración inicial; luego no es necesario lanzar el proceso a mano. Para cambios posteriores en el archivo de servicio se requiere recargar la configuración y reiniciar el servicio. Configurar supervisión del estado y del registro del servidor para que una falla prolongada sea atendida; el servicio no envía alertas por sí solo.

## 4. Comprobar y continuar

Revisar el registro de `systemd`, el JSON del directorio de estado y los cursos del ambiente correspondiente. No borrar el archivo de estado durante el funcionamiento normal. Si hubo un error, revisar el registro y corregir la causa: el proceso vuelve a intentar automáticamente. Si el estado está corrupto, detener el servicio y revisar el calendario antes de intervenirlo.

Validar cada proceso y acordar el corte de su tarea anterior antes de activarlo en otro entorno. Los avisos de Telegram requieren además definir destinatarios y autorizar explícitamente las pruebas de envío.

## Pruebas locales aisladas

```bash
php tests/automatizacion_cursos_diagnostico_regression.php
php tests/automatizacion_cursos_sasisopa_regression.php
php tests/automatizacion_calendario_anual_regression.php
```

Usan SQLite en memoria y datos simulados. No verifican el comportamiento del servidor ni los bloqueos reales de MySQL.
