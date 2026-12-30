# Esmegas · integración y autorización técnica por estación

Base publicada para revisión `33787e29a3dd07c108354805d177dbd8967973f0`. Los 14 commits posteriores a `ef0b0c124ae19ddb20111f5763309fcbf78405b0` hasta `b92ea7421ba912dec3bf81b0955b890f94a0d9a8` corresponden a automatizaciones y estado de avisos de Portal3, archivos systemd y su documentación. El avance siguiente solo afectó dos scripts de avisos de cursos. Ninguno coincide con los archivos de Checador, sus fixtures o dependencias, ni sustituye la autorización técnica. Se comprobó la huella del parche original antes de integrar y se ajustó el alcance desde el administrador existente.

## Autorización por localidad

Los grants existentes identifican capacidad, principal y vigencia. El permiso precede al alcance global que Checador toma del ACL y Multiestación. Esas fuentes no expresan una localidad autorizada **para una sola capacidad**. La ampliación aditiva propone una columna nullable, `op_rh_v2_permission_grants.technical_workplace_id`, con el ID canónico de `op_rh_localidades`. Se conserva la clave única preexistente por capacidad, tipo e ID de principal. Una cuenta puede tener una localidad por cada capacidad técnica a la vez. Cambiarla usa el mismo panel, control de estado y auditoría.

Solo `checador.asistencia.remota.configuracion_tecnica` y `checador.configuracion.asistencia.inicializar` requieren esta columna. El otorgamiento de cualquiera de las dos exige un grant USER al puesto 25, inicio y fin aprobados, y una estación activa que pertenezca al alcance del administrador y del destinatario mediante el mapeo canónico. El servidor reevalúa vigencia, denegación individual, identidad activa, ACL institucional y alcance efectivo en cada operación. Un grant sin localidad o sin vigencia completa no habilita los flujos nuevos. Si cambia el alcance general y deja de comprender la estación, la operación queda denegada. Si la lista general sigue incluyendo varias estaciones, la concesión solo opera en la localidad elegida en el panel.

Para Esmegas, el responsable selecciona **Esmegas, localidad canónica 6**, previa comprobación del mapeo con la estación física 6. Los valores se guardan como datos de autorización; el código no contiene excepciones para ese usuario o esa estación. La decisión se escribe con los controles del administrador vigente. La auditoría M11 conserva el actor, el motivo, la vigencia, la localidad y el antes/después. La revocación mantiene el estado histórico. Las capacidades generales de consulta deben verificarse por separado.

## Operación de Sistemas

- **Asistencia remota** abre la ruta canónica para Esmegas desde la portada o mediante acceso directo autorizado. El selector muestra el alcance de la capacidad técnica. La cuenta puede consultar personal, horarios con lectura vigente, estado de autorización remota, historial y vínculos de cuentas Portal3. La persona titular verifica su Telegram en Perfil; el módulo muestra ese estado. La concesión técnica no otorga decisiones laborales de asistencia remota ni escritura de adscripciones. Una concesión laboral previa sigue su contrato separado.
- **Reglas de asistencia** reutiliza el escritor SQL M11 y su formulario. La primera versión requiere fecha futura de la localidad, parámetros completos, cinco decisiones y un motivo. Cualquier versión histórica o programada bloquea la inicialización. El escritor conserva el bloqueo canónico, la auditoría y el readback. Una solicitud concurrente o posterior recibe conflicto; una política incompleta o un fallo de auditoría dejan ambas tablas sin filas nuevas. La edición ordinaria sigue su autorización de Dirección.
- **Checador** conserva sus rutas y el selector institucional. Las tarjetas de asistencia remota, configuración, reglas, periodos, horarios, lectores y capacidades dependen de los permisos efectivos de la sesión. El usuario puede seleccionar otra estación de su lista general y volver a Esmegas sin que el grant técnico reescriba su lista.

## Aprovisionamiento y despliegue manual

1. Verificar el commit aprobado y respaldar el paquete productivo anterior. Ejecutar el [preflight de solo lectura](ESMEGAS-PROD-SYS-FINAL-01-preflight.sql) en la instancia correcta. Confirmar estación activa, mapeo único, zona, esquema M11, alcance general de 496 y que Esmegas ya esté incluido. Confirmar el contrato SQL del esquema productivo. Si se requiere el DDL, obtener aprobación específica del propietario antes de instalar la [columna aditiva propuesta](ESMEGAS-PROD-SYS-FINAL-04-scoped-grant-schema.sql). El PR aporta la propuesta; no cambia el inventario de migraciones automáticas ni instala el esquema.
2. Desplegar manualmente el paquete revisado en Plesk. Mantener deshabilitada la escritura SQL M11 mientras no exista evidencia aprobada de un único escritor. Antes de guardar M11, confirmar `CHECADOR_M11_API_WRITER_CUT_CONFIRMED=1`, `CHECADOR_M11_SQL_WRITER_ENABLED=1` y modo demo inactivo desde la configuración efectiva. No exponer valores de otras variables.
3. El propietario institucional del ACL designa un ejecutor Portal3 independiente y activo con lectura y edición de RH, entrada al Checador y alcance completo del selector. Puede usar el panel operativo de capacidades. Registrar en el folio el aprobador y ejecutor reales, sujeto, estación/localidad, dos claves técnicas, vigencias y motivo. Si no hay ejecutor, completar primero la [designación institucional del primer administrador](../2026-12-29/PRODUCTION_PORTAL3_01/FIRST_ADMIN_BOOTSTRAP.md). El servicio verifica su sesión y bloquea autoasignación. El acceso root a MariaDB solo sirve para leer el estado de este proceso.
4. El ejecutor abre `/departamento-operativo/recursos-humanos/checador/configuracion/permisos-capacidades/usuarios/496`, concede individualmente las dos capacidades técnicas y selecciona Esmegas en ambas, con vigencia temporal y motivo aprobado. Revisar lectura de reglas y lectura individual de programación según las autorizaciones existentes. Releer la auditoría y el [alcance técnico registrado](ESMEGAS-PROD-SYS-FINAL-04-preflight.sql). Conservar intacta la lista Multiestación. Si se requiere revertir, el ejecutor revoca las concesiones de este folio desde el panel. La columna nullable puede coexistir con el paquete anterior.
5. Validar manualmente en Chrome desde Checador: seleccionar Esmegas, abrir ambas tarjetas, comprobar directorio técnico, historial y consulta de reglas. Seleccionar también una estación general distinta y verificar que el Checador sigue disponible y las operaciones técnicas de Esmegas quedan fuera de ese contexto. No emitir tokens de lector ni enviar mensajes de Telegram durante la aceptación básica.
6. La primera política solo se registra después de aprobar los siete parámetros y la fecha local, las cinco decisiones y el motivo. Confirmar la política y el evento M11 mediante readback. No emitir una autorización laboral remota masiva.

## Regresiones focalizadas

Los modos del runner aislado prueban el alta con Multiestación, las funciones remotas previas y la vinculación del lector con PIN. Usan un HTTP local, MariaDB 10.11 y PHP 8.3 en contenedores sin red exterior.

```sh
bash tests/run_checador_systems_http_compatibility.sh 1
bash tests/run_checador_systems_http_compatibility.sh 0
bash tests/run_checador_systems_http_compatibility.sh 2
```

Resultados con PHP 8.3.38 y MariaDB 10.11.19 aislados: HTTP de instalación 73/73, regresión remota previa 110/110 y regresión HTTP de grants y lector 49/49. Pasaron las suites focalizadas de M11, lector, PIN, grants y administración técnica. Se conservan tres aserciones auxiliares preexistentes, corroboradas en el árbol intacto y en el candidato:

- Access Foundation espera que un permiso heredado de estación baste para emitir PIN. El servicio exige el permiso explícito de PIN administrativo.
- V8M conserva una aserción textual del autorizador de plantillas anterior. La suite HTTP verifica el escritor SQL y sus gates.
- UX-01 espera opciones de edición de periodicidad en el HTML de una combinación de permisos distinta. La prueba HTTP cubre consulta, escritura autorizada y denegación.

No se validó contra MariaDB productiva, el lector físico ni el Chrome del operador. La salida en producción sigue condicionada a la aprobación del esquema, la designación institucional, los valores M11 autorizados y la vinculación física.
