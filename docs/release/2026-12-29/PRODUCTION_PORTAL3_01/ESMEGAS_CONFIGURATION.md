# Configuración de Esmegas

1. Ejecutar `ESMEGAS_READ_ONLY.sql` en el esquema productivo verificado. Revisar estación, localidad y que `numlista` sea único en ambos catálogos. Resolver una ambigüedad con RH antes de asignar.
2. Cotejar el conteo de trabajadores activos y los puestos con el padrón institucional. Revisar el listado nominal únicamente en el módulo de RH con alcance.
3. Aplicar [FIRST_ADMIN_BOOTSTRAP.md](FIRST_ADMIN_BOOTSTRAP.md). Revalidar en Portal3 los permisos efectivos del usuario y de su puesto para Esmegas. Las filas de grants son insumos, con las denegaciones, vigencias y ACL evaluadas por el servicio.
4. Revisar zona horaria oficial. Confirmar individualmente las adscripciones necesarias con vigencia documentada. Elegir periodicidad semanal o quincenal.
5. En Configuración de asistencia, guardar la primera versión M11 con las cinco reglas activas exigidas por el editor. Validar umbrales, tolerancias y fecha efectiva. Preparar, revisar y publicar responsabilidades M06 y autorizaciones con separación de roles donde se exija.
6. Configurar modalidades presencial, remota o mixta según decisión institucional. Vincular cuentas existentes de forma expresa cuando corresponda. Crear horarios, descansos y roles y confirmar el periodo.
7. Verificar la preparación de dispositivos y accesos. Revisar Asistencia del día, Jornadas, marcaciones, reportes e incidencias para Esmegas. Registrar aceptación antes de autorizar cada activación.

El candidato ya distingue cinco reglas activas y una categoría histórica de Comisión oficial. La validación institucional del editor rechaza Comisión oficial como regla nueva. Si Dirección requiere volver a habilitar una sexta regla, se necesita una decisión de contrato separada.
