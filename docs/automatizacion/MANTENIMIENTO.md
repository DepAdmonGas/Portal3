# Automatización del programa anual de mantenimiento

La tercera tarea crea el programa anual para las estaciones con `numlista <= 8`, incluida Bosque Real. El usuario confirmó que los equipos y fechas deben copiarse del año anterior, como en la creación manual de Portal3. La tarea antigua `Cron-programa-anual-mtto.php`, en la copia local revisada, creaba solamente el encabezado. Debe comprobarse la versión y conexión de la tarea real antes de reemplazarla.

La creación manual y la automática reutilizan `ProgramaMantenimientoCopiaService`, extraído del controlador sin cambiar sus reglas: copia los detalles, desplaza las fechas con el tratamiento bianual existente y reproduce las fechas semanales según la lógica del módulo. El proceso copia cuando no existe programa del año destino; no modifica ni elimina programas ya existentes. Un programa existente vacío cuyo anterior tiene detalles se reporta como anomalía y no se rellena automáticamente.

El proceso requiere exactamente un programa anterior para las estaciones donde debe generar uno y rechaza equipos sin catálogo o programas destino duplicados. Si encuentra una anomalía o falla una inserción, la transacción completa se revierte. Exige InnoDB en las tablas implicadas, usa un bloqueo de aplicación y bloquea las estaciones; la creación manual también bloquea la estación. Estos bloqueos no coordinan con la tarea antigua, por lo que antes de activar el servicio hay que revisar y coordinar su desactivación con autorización específica.

Se conserva el tratamiento de fechas y valores vacíos del módulo manual, incluido `0000-00-00`. El modo SQL y la escritura real se deben validar en un entorno autorizado con esquema representativo. La prueba SQLite no comprueba las particularidades de MySQL ni el comportamiento de tareas externas.

## Simulación de solo lectura

```bash
php scripts/automatizacion_mantenimiento.php --dry-run --year=2027
```

Como alternativa se puede usar `scripts/diagnosticar_automatizacion_mantenimiento.php --year=2027`. Ambos informes consultan programas anteriores, detalles, periodicidades semanales y programas destino; no solicitan bloqueos de escritura ni crean registros. La información es una instantánea y puede variar antes de la ejecución anual.

## Servicio y despliegue

El proceso `scripts/automatizacion_mantenimiento.php` utiliza el mismo calendario anual que SASISOPA y SGM, pero archivos de estado independientes (`mantenimiento-worker.lock` y `mantenimiento-programa.json`). La plantilla `deploy/systemd/portal3-automatizacion-mantenimiento.service` requiere ajustar usuario y rutas para cada ambiente. El proceso usa el año actual y corre a partir del 1 de enero 00:00 de Ciudad de México; si inicia por primera vez fuera del 1 de enero, espera al siguiente año. Un reinicio después de la fecha recupera el año actual, pero no años anteriores.

Para desplegar, publicar primero el servicio compartido de copia y después el controlador, junto con los demás archivos de la automatización. Antes de activar el nuevo servicio hay que probar la creación manual, el diagnóstico, las condiciones de las tablas de Demo y el corte de la tarea antigua. Los servicios de SASISOPA y SGM existentes no deben alterarse. No se deben borrar ni modificar programas existentes para preparar la prueba.

## Pruebas aisladas

```bash
php tests/automatizacion_mantenimiento_diagnostico_regression.php
php tests/automatizacion_mantenimiento_regression.php
```

Las pruebas usan SQLite en memoria. Verifican consultas de solo lectura, inclusión de la estación 8, fechas mensuales, bianuales y semanales, conservación de programas, reintentos y reversión ante anomalías.
