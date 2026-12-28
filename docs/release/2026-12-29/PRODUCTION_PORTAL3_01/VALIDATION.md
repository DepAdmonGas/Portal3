# Validación

Ejecutar desde el candidato final limpio:

```bash
python3 docs/release/2026-12-29/PRODUCTION_PORTAL3_01/RUN_ISOLATED.py /ruta/PRODUCTION_API_02-6ac7b6c.tar.gz --with-portal-runtime
```

El ensayo usa MariaDB 10.11.19 con Podman rootless, red desactivada y puerto cero. Compara las firmas congeladas de las fases API y las de las siete tablas Portal3. Compara metadatos y filas de 13 tablas ERP sintéticas. Verifica identidad SQL, dependencias, esquema incompatible, conservación histórica y rechazo de repetición, relación SQL de captura, inmutabilidad y los tres triggers corregidos M06 en borrador y sobre versiones publicadas. No ejecuta el paquete de reparación de PREPROD. El runner elimina su instancia efímera.

El runner FIX02 inicia esa instancia con el `sql_mode` inicial observado en Plesk. Verifica el bloqueo original, inicializa y lee de vuelta el modo requerido por sesión después de identidad, conserva el modo global y comprueba sesiones operativas separadas para preflight/install/postflight. La preparación ocurre en la misma conexión que consume `api.session` y sus funciones delegadas.

Las pruebas PHP focalizadas validan comportamiento de Portal3 con fixtures. Solo las pruebas del runner conjunto consultan el esquema consolidado. Para el alcance real siguen pendientes aceptación de login y alcance en Plesk, validación HTTP, integración con runtime API y Lector, y activación de Journey.

El ensayo de runtime M11 usa el vendor correspondiente a composer.lock y un socket privado de la instancia sintética. Ejecuta el servicio real para crear la primera versión con cinco reglas activas, verificar vigencia, reintento y auditoría, y rechazar un envío incompleto o con la categoría histórica Comisión oficial. Para operar luego se requiere acreditar el corte coordinado del escritor API y habilitar institucionalmente el escritor SQL de Portal3.

En la integración pasaron 18 suites PHP con 455 comprobaciones (sesión, credenciales, ACL, grants, M11, M06, roster, asistencia diaria, plantillas, periodicidad, Home, asistencia remota y modalidad). Son regresiones focalizadas con fixtures. No equivalen a una validación del runtime API ni a una sesión real de usuarios del ERP.
