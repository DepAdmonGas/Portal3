# Incidencia y recuperación

MariaDB puede confirmar cada DDL por separado. Ante error, detener la secuencia y mantener detenidos los escritores del Checador mientras se determina el estado. Registrar etapa, último archivo completo, primer error, huellas y la identidad SQL. Conservar la salida en el entorno institucional.

El modo `install` exige ausencia de los objetos nuevos y rechaza una segunda ejecución. Para inventariar un estado parcial, ejecutar en la misma base verificada `POSTFLIGHT_READ_ONLY.sql` de Portal3 y del API y comparar contra `PORTAL3_SIGNATURES.tsv`, `BASE.tsv` y `FINAL.tsv`. Examinar SHOW CREATE de cualquier objeto distinto. Una interrupción de 42 puede dejar RAW ya alterada antes de materializar todas las tablas de captura. Una interrupción de 43 puede dejar incompletos los enlaces de pareos/cálculos.

La recuperación requiere un plan revisado para el estado observado y un ensayo aislado previo a cualquier reparación. Usar el procedimiento institucional de recuperación si aplica. Si no hay capacidad comprobada de recuperar la base, la instalación productiva queda bloqueada. Este trabajo no generó una copia productiva. Evitar cambios destructivos y reintentos automáticos. El paquete M06 de reparación de PREPROD queda fuera de esta secuencia.
