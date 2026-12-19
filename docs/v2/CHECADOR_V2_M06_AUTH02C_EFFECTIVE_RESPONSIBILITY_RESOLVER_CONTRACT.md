# M06 — AUTH-02C resolvedor efectivo de responsabilidades

**Estado:** implementación local AUTH-02C; no integrado a operaciones M06.
**Dependencias:** AUTH-02B persistencia versionada y AUTH-02A capacidades funcionales.
**Límites:** no habilita publicación de reglas, no crea grants, no modifica API/Lector/M11/J1/J2 y no escribe evidencia de autorización.

## 1. Resolución por petición

`ChecadorStationIncidenceResponsibilityResolver` evalúa una identidad de sesión obtenida por Portal3, vuelve a consultar `tb_usuarios` para verificar cuenta activa y puesto único vigente, obtiene la hora UTC del servidor y exige una localidad canónica positiva de `op_rh_localidades`. Después comprueba acceso institucional al Checador y que el alcance devuelto incluya exactamente esa localidad.

La localidad y la lista de localidades afectadas son argumentos para consumidores del servidor. Una futura ruta no puede copiar esos valores desde el navegador: debe obtenerlos de la revisión/incidencia y de la proyección autorizada del trabajador. Un `WORKER` con `id_estacion = NULL` no obtiene alcance global. Para una operación que afecte varias localidades, todas deben resolverse y permitir la misma acción; una lista parcial no acredita el conjunto completo.

## 2. Acciones y permisos efectivos

| Acción de resolución | Acción persistida | Capacidad efectiva | M06 heredado |
|---|---|---|---|
| `CREATE` | `CREATE` | `checador.incidencias.crear` | `authorizeIncidenceCreate()` |
| `CORRECT` | `REVISE` | `checador.incidencias.corregir` | `authorizeIncidenceRevision()` |
| `AUTHORIZE` | `APPROVE` | `checador.incidencias.autorizar` | `authorizeLifecycle(..., 'authorize')` |
| `REJECT` | `REJECT` | `checador.incidencias.rechazar` | `authorizeLifecycle(..., 'reject')` |
| `REVOKE` | `REVOKE` | `checador.incidencias.revocar` | `authorizeLifecycle(..., 'revoke')` |

En el modelo nuevo, tanto la capacidad institucional efectiva como la responsabilidad configurada deben permitir la acción. La fila individual, incluso si es denegación, prevalece sobre la fila del puesto. Si existe una fila individual inactiva, denegada, futura o vencida, no hay fallback al puesto. El intervalo temporal es semiabierto `[valid_from_utc, valid_until_utc)`. Si el esquema no contiene ambas columnas de vigencia, el modelo nuevo deniega con `grant_validity_unavailable`; no asume vigencia perpetua. Un esquema parcial o una lectura fallida también deniega.

No se registran ni conceden grants automáticamente. Un responsable elegido no gana permiso por aparecer en la lista: se comprueba el grant vigente en cada evaluación.

## 3. Modalidad y precedencia

- `POSITION`: coincidencia OR con uno de los puestos seleccionados y conjunto de usuarios vacío.
- `USER`: coincidencia OR con una de las personas seleccionadas y conjunto de puestos vacío.
- `POSITION_AND_USER`: debe coincidir un puesto y una persona; OR dentro de cada conjunto, AND entre conjuntos.
- Suplentes usan las mismas comprobaciones de cuenta activa, puesto vigente, capacidad y localidad.
- Una regla por tipo prevalece sobre la regla general de la misma acción. Una regla específica inválida deniega y no cae a la general.

Los snapshots completos y sus vigencias se leen del servicio AUTH-02B sin modificarlos. Configuración específica, general, futura, vencida, inválida o no disponible conserva los estados y semántica de AUTH-02B. En particular, una localidad que tenga versión publicada y esté vencida o dañada no vuelve a la ACL heredada.

## 4. Corte heredado/nuevo

Sólo `NOT_MIGRATED`, devuelto por el lector AUTH-02B cuando el esquema compartido está disponible y no hay una versión publicada para esa localidad, invoca el contrato M06 ACL V1.1 existente. No se requieren las nuevas capacidades en ese camino heredado. Las decisiones heredadas y nuevas no se combinan mediante `OR`.

Si la migración compartida está ausente de forma total, incompleta o no se puede leer, el lector informa dependencia no disponible y el resolvedor falla cerrado. AUTH-02C no reclasifica un fallo de infraestructura como localidad heredada.

## 5. Respuesta

La respuesta interna puede incluir decisión, razón canónica, estado de transición, camino heredado/nuevo, actor y puesto recargados, localidad, acción, tipo, hora UTC, capacidad, principal y referencia del grant, intervalo del grant, versión y vigencia de responsabilidades, regla general/específica y modalidad. Este objeto es diagnóstico de servidor; no constituye evidencia histórica ni se devuelve directamente al navegador.

`publicSummary()` sólo publica `allowed`, código genérico y mensaje genérico. No expone IDs, versión, grant, regla, puesto, localidad, tiempo, tokens o credenciales.

Una consulta o previsualización no crea evidencia. AUTH-03 deberá registrar la procedencia asociada a la operación confirmada mediante las referencias y estructuras AUTH-02B.

## 6. Revalidación transaccional y carreras

`revalidateInCurrentTransaction()` exige una transacción ya abierta, valida la entrada, bloquea filas de control de localidad existentes en orden numérico y vuelve a consultar actor, alcance, permiso y configuración. El servicio de permisos bloquea la fila de grant que ganó precedencia cuando hay una transacción. AUTH-02B lee en modo de bloqueo las versiones publicadas, reglas, selecciones y evidencia de publicación cuando se invoca dentro de una transacción, evitando reutilizar un snapshot consistente anterior para esa configuración. El resolvedor no escribe ni crea la fila de control.

Esto prepara una revalidación de AUTH-03; no certifica atomicidad completa de M06. La revalidación debe ejecutarse dentro de la misma transacción que inserta la nueva revisión. Antes de activar escritores, AUTH-03 también deberá acordar el orden de bloqueo con AUTH-02D/publicación para la primera configuración (cuando aún no exista control), coordinar revocaciones de ACL/alcance y comprobar que el conjunto de localidades afectadas provenga de lecturas bloqueadas/consistentes. El resolvedor no bloquea el padrón de alcance ni serializa por sí solo las escrituras de ACL.

## 7. M11 y operación administrativa

Este componente decide quién es responsable de una acción M06. No decide si una incidencia requiere autorización, no calcula política M11 y no activa una incidencia. AUTH-03 debe consultar la política M11 aplicable y, si la modalidad es de activación directa, registrar explícitamente esa ruta conforme al contrato correspondiente. No debe fabricar un segundo acto de autorización. La matriz R44 es un fixture sintético donde los seis tipos requieren aprobación; no acredita por sí misma una decisión M11 real.

`RESOLVE` no forma parte de las cinco acciones de AUTH-02B/AUTH-02C. No se mapea a `AUTHORIZE` ni se habilita aquí; cualquier uso debe reconciliarse antes con el contrato M06 vigente.

## 8. Verificación y trazabilidad

R01–R46 se ejecutan únicamente contra una instancia MariaDB desechable de AUTH-02C. R01–R04 usan adaptadores aislados para identidad de prueba, acceso/alcance y ACL heredada; no son una lectura real de ACL institucional. R05–R24 y R26–R29 ejercitan grants, snapshots y vigencias en SQL aislado. R25 valida la preservación de la matriz heredada simulada por el adaptador. R30–R45 cubren localidad, cambios, revalidación, procedencia, respuesta pública, ausencia de efectos y la compuerta AUTH-02B. R46 comprueba el cierre seguro cuando el esquema no acredita ventanas de grants.

En el Architecture Freeze V1.0 sólo se identifica P01–P15 y P01 se titula política exacta de trusted time. AUTH-02C usa hora UTC de servidor en esta decisión, sin resolver otras políticas P pendientes. No se encontró en el checkout una matriz canónica P01–P35 ni C01–C80 que permita trazar todos esos identificadores; la cobertura demostrable es la lista R01–R46 y los contratos M06/AUTH-02B enumerados arriba. C01 se refiere a lectura persistida de jornada y no gobierna este resolvedor.

AUTH-02D conserva como pendientes la publicación segura, prevención de autoampliación y coordinación de concurrencia. AUTH-03 conserva las operaciones funcionales M06, integración de M11, evidencia transaccional e historial.
