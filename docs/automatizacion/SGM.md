# Automatización anual de cursos SGM

La segunda tarea programa únicamente temas cuya categoría sea `SGM` para personal activo de estaciones con `numlista <= 8`. Esto conserva la cobertura de la tarea general anterior e incluye expresamente a Bosque Real (`id = 14`, `numlista = 8`). Es una decisión confirmada por el usuario; la tarea SGM antigua usaba `numlista < 8`.

El cálculo toma el 1 de enero del año de ejecución, suma `confi_mes` y elige un día conforme a `confi_lista`: mes completo, primera quincena o segunda quincena. Si el servicio estuvo apagado, al reiniciarse calcula la programación del año actual desde el 1 de enero; no recupera años anteriores. Un desplazamiento de 12 o más meses puede producir fechas del año siguiente.

La tarea no actualiza ni elimina cursos existentes. Antes de insertar, busca un curso para la misma persona, tema y año de la fecha calculada, sin depender de la estación actual. Inserta los nuevos dentro de una transacción; usa bloqueo de MySQL/MariaDB y bloquea el personal como el programador manual existente. El bloqueo no protege frente a tareas antiguas que no lo respetan ni reemplaza una restricción única de base de datos. Se conserva `fecha_real = '0000-00-00'` como el módulo actual; la compatibilidad de escritura debe probarse en una base aislada autorizada y con un esquema y modo SQL representativos.

El proceso SGM usa `scripts/automatizacion_sgm.php`, el mismo calendario anual de SASISOPA y archivos de estado distintos (`sgm-worker.lock` y `sgm-cursos.json`). Puede compartir el directorio privado de estado de una instalación con SASISOPA, pero cada ambiente debe tener su propio directorio. El servicio se ejecuta a partir del 1 de enero 00:00, hora de Ciudad de México. Al instalarlo fuera del 1 de enero, su primera ejecución será el siguiente 1 de enero. No hay que cambiar manualmente el año.

## Comprobación de solo lectura

Después de publicar los archivos nuevos en Demo y verificar sus versiones, ejecutar desde el directorio de ese ambiente:

```bash
php scripts/automatizacion_sgm.php --dry-run --year=2027
```

El año es un ejemplo. Esta simulación ejecuta únicamente consultas `SELECT`; no inicia transacciones de escritura ni solicita bloqueos de registros o bloqueos de aplicación. El resumen es una estimación basada en el personal, los temas y los registros que existan en ese momento. La simulación no prueba el bloqueo de MySQL ni la inserción real.

## Instalación y transición

La plantilla es `deploy/systemd/portal3-automatizacion-sgm.service`. Sustituir las rutas, el usuario y el directorio privado por los del ambiente elegido. Nunca reutilizar el directorio de estado de otro ambiente. La plantilla no se instala ni activa por sí sola.

En Demo, el servicio SASISOPA se probó y quedó detenido. Antes de habilitar SASISOPA o SGM hay que preparar y autorizar una transición coordinada: la tarea antigua `Cron-Cursos.php` incluye todas las categorías y la tarea antigua `Cron-Cursos-SGM.php` también crea SGM. Ambas pueden duplicar trabajo con los nuevos servicios. Además, retirar la primera sin asegurar el nuevo proceso SGM dejaría fuera a Bosque Real, porque la tarea SGM antigua usa `numlista < 8`. No modificar Plesk ni activar los servicios hasta completar pruebas y contar con autorización específica para esa transición.

## Pruebas aisladas

```bash
php tests/automatizacion_cursos_sgm_regression.php
```

La prueba usa SQLite en memoria y comprueba la separación de categorías, inclusión de la estación con `numlista = 8`, conservación de registros, repetición y reversión ante error. No verifica permisos, bloqueos ni escritura en MySQL del servidor.
