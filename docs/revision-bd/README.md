# Revisión de estructuras de bases de datos

Esta guía explica cómo comparar tablas y columnas de dos bases de datos MySQL o MariaDB desde SSH o phpMyAdmin, antes de preparar una migración de cambios.

| Función | Base de datos |
|---|---|
| Origen: contiene modificaciones realizadas en preproducción | `bd_admongas_v2_preprod` |
| Destino: base que se desea revisar | `admongas_portal` |

Las consultas de esta guía son **de solo lectura**. Identifican diferencias; no crean, modifican ni eliminan tablas, columnas o registros. Antes de aplicar cambios, revisa las diferencias y prepara una migración específica para el entorno correspondiente.

## Requisitos

- Ambas bases deben estar en la **misma instancia** de MySQL o MariaDB para compararlas directamente con estas consultas. Estar en el mismo servidor físico no garantiza que pertenezcan a la misma instancia.
- El usuario de base de datos debe poder consultar la estructura de ambas bases. Si tiene permisos limitados, `information_schema` puede mostrar resultados incompletos.
- Confirma los nombres exactos de las bases y que estás conectado al servidor e instancia esperados.
- No compartas contraseñas ni las escribas directamente en comandos, capturas o archivos de resultados.

## 1. Conexión por SSH

Desde tu computadora, con tus datos de acceso:

```bash
ssh usuario@servidor
```

Una vez dentro del servidor, inicia el cliente de MySQL:

```bash
mysql -u usuario_bd -p
```

Si utilizas MariaDB y ese cliente está disponible:

```bash
mariadb -u usuario_bd -p
```

El cliente solicitará la contraseña sin incluirla en el comando. El usuario y la contraseña de la base de datos pueden ser distintos de los utilizados para entrar a SSH o a Plesk.

Si la instancia está en otro host o puerto, utiliza los datos de conexión correspondientes:

```bash
mysql -h host_bd -P puerto_bd -u usuario_bd -p
```

Las consultas posteriores se escriben dentro del cliente MySQL/MariaDB, no directamente en la terminal de SSH.

## 2. Alternativa: phpMyAdmin en Plesk

1. Entra a **Plesk → Sitios web y dominios → Bases de datos**.
2. Localiza alguna de las bases y abre **phpMyAdmin**.
3. Abre la pestaña **SQL**.
4. Pega una consulta completa y ejecútala. Las consultas usan los nombres de ambas bases explícitamente, por lo que no dependen de la base seleccionada en el panel lateral.

Para que funcionen, la sesión de phpMyAdmin debe tener acceso de lectura a las dos bases de la misma instancia. Es posible que phpMyAdmin abra con un usuario distinto según la base desde la que se ingresó.

### ¿Dónde revisar el usuario y la contraseña?

En Plesk, **Bases de datos → Administración de usuarios** permite identificar los usuarios asociados. Si la aplicación ya se conecta a una base, la configuración del sitio podría estar en un archivo `.env`, con variables como `DB_HOST`, `DB_DATABASE`, `DB_USERNAME` y `DB_PASSWORD`. La ubicación y los nombres pueden variar.

Si la contraseña no se recuerda, Plesk permite restablecerla desde la administración de usuarios. **No cambies la contraseña de un usuario utilizado por Portal3 sin coordinar la actualización de las aplicaciones que lo usan**, ya que podrían perder su conexión. Para esta comparación, utiliza una cuenta que ya tenga los permisos necesarios o una cuenta de lectura autorizada.

## 3. Confirmar bases visibles y permisos

Ejecuta:

```sql
SHOW DATABASES
WHERE `Database` IN (
    'bd_admongas_v2_preprod',
    'admongas_portal'
);
```

Deben aparecer las dos bases. Si solo aparece una:

1. Lista las bases visibles con `SHOW DATABASES;` y verifica los nombres exactos.
2. Comprueba si el usuario de esa sesión tiene permisos de lectura sobre ambas.
3. Confirma que las bases estén en la misma instancia.
4. En Plesk, revisa **Bases de datos → Administración de usuarios** o consulta con el administrador del servidor.

Para conocer la cuenta efectiva y el nombre del servidor al que estás conectado:

```sql
SELECT
    CURRENT_USER() AS usuario_con_permisos,
    @@hostname AS servidor;
```

Si puedes abrir phpMyAdmin por cada base, ejecuta la consulta en ambas sesiones y compara los resultados. Nombres distintos de servidor pueden indicar instancias distintas; un nombre igual por sí solo no garantiza que sea la misma instancia. Puedes revisar los permisos de la sesión con:

```sql
SHOW GRANTS;
```

No pegues contraseñas, tokens ni datos sensibles del servidor en capturas o conversaciones. La asignación de permisos o creación de usuarios debe realizarla una persona autorizada.

### Si las bases están en instancias diferentes

Las consultas de esta guía **no pueden unir directamente** las bases desde una sola sesión. Se requiere obtener la estructura de cada una por separado y comparar los resultados o sus archivos de definición. Selecciona una exportación de **estructura solamente**, revisa las opciones y evita importar o sobrescribir la base de destino durante la comparación. El procedimiento depende de los accesos y la versión del servidor.

## 4. Contar las tablas

Cuenta únicamente las tablas, excluyendo las vistas:

```sql
SELECT
    TABLE_SCHEMA AS base_de_datos,
    COUNT(*) AS total_tablas
FROM information_schema.TABLES
WHERE TABLE_SCHEMA IN (
    'bd_admongas_v2_preprod',
    'admongas_portal'
)
AND TABLE_TYPE = 'BASE TABLE'
GROUP BY TABLE_SCHEMA
ORDER BY TABLE_SCHEMA;
```

La cantidad por sí sola no indica qué tablas son diferentes. Si falta una base en el resultado, revisa también que existan tablas visibles y que el usuario tenga permisos; un resultado vacío no demuestra que las bases sean iguales.

## 5. Tablas presentes en preproducción y ausentes en destino

```sql
SELECT
    origen.TABLE_NAME AS tabla_faltante_en_destino
FROM information_schema.TABLES AS origen
LEFT JOIN information_schema.TABLES AS destino
    ON destino.TABLE_SCHEMA = 'admongas_portal'
    AND destino.TABLE_NAME = origen.TABLE_NAME
    AND destino.TABLE_TYPE = 'BASE TABLE'
WHERE origen.TABLE_SCHEMA = 'bd_admongas_v2_preprod'
    AND origen.TABLE_TYPE = 'BASE TABLE'
    AND destino.TABLE_NAME IS NULL
ORDER BY origen.TABLE_NAME;
```

Cada resultado es una tabla visible en preproducción que no aparece como tabla en el destino.

## 6. Tablas presentes solo en destino

```sql
SELECT
    destino.TABLE_NAME AS tabla_solo_en_destino
FROM information_schema.TABLES AS destino
LEFT JOIN information_schema.TABLES AS origen
    ON origen.TABLE_SCHEMA = 'bd_admongas_v2_preprod'
    AND origen.TABLE_NAME = destino.TABLE_NAME
    AND origen.TABLE_TYPE = 'BASE TABLE'
WHERE destino.TABLE_SCHEMA = 'admongas_portal'
    AND destino.TABLE_TYPE = 'BASE TABLE'
    AND origen.TABLE_NAME IS NULL
ORDER BY destino.TABLE_NAME;
```

Una tabla presente solo en el destino puede seguir siendo necesaria. La consulta no indica que deba eliminarse.

## 7. Columnas ausentes en destino

Compara únicamente las tablas que existen en ambas bases. Las tablas completamente ausentes se revisan en el paso 5.

```sql
SELECT
    origen.TABLE_NAME AS tabla,
    origen.COLUMN_NAME AS columna_faltante,
    origen.COLUMN_TYPE AS tipo_en_preprod,
    origen.IS_NULLABLE AS permite_null,
    origen.COLUMN_DEFAULT AS valor_predeterminado,
    origen.EXTRA AS propiedades_adicionales
FROM information_schema.COLUMNS AS origen
INNER JOIN information_schema.TABLES AS tabla_origen
    ON tabla_origen.TABLE_SCHEMA = origen.TABLE_SCHEMA
    AND tabla_origen.TABLE_NAME = origen.TABLE_NAME
    AND tabla_origen.TABLE_TYPE = 'BASE TABLE'
INNER JOIN information_schema.TABLES AS tabla_destino
    ON tabla_destino.TABLE_SCHEMA = 'admongas_portal'
    AND tabla_destino.TABLE_NAME = origen.TABLE_NAME
    AND tabla_destino.TABLE_TYPE = 'BASE TABLE'
LEFT JOIN information_schema.COLUMNS AS destino
    ON destino.TABLE_SCHEMA = 'admongas_portal'
    AND destino.TABLE_NAME = origen.TABLE_NAME
    AND destino.COLUMN_NAME = origen.COLUMN_NAME
WHERE origen.TABLE_SCHEMA = 'bd_admongas_v2_preprod'
    AND destino.COLUMN_NAME IS NULL
ORDER BY origen.TABLE_NAME, origen.ORDINAL_POSITION;
```

## 8. Columnas presentes solo en destino

```sql
SELECT
    destino.TABLE_NAME AS tabla,
    destino.COLUMN_NAME AS columna_solo_en_destino,
    destino.COLUMN_TYPE AS tipo_en_destino,
    destino.IS_NULLABLE AS permite_null,
    destino.COLUMN_DEFAULT AS valor_predeterminado,
    destino.EXTRA AS propiedades_adicionales
FROM information_schema.COLUMNS AS destino
INNER JOIN information_schema.TABLES AS tabla_destino
    ON tabla_destino.TABLE_SCHEMA = destino.TABLE_SCHEMA
    AND tabla_destino.TABLE_NAME = destino.TABLE_NAME
    AND tabla_destino.TABLE_TYPE = 'BASE TABLE'
INNER JOIN information_schema.TABLES AS tabla_origen
    ON tabla_origen.TABLE_SCHEMA = 'bd_admongas_v2_preprod'
    AND tabla_origen.TABLE_NAME = destino.TABLE_NAME
    AND tabla_origen.TABLE_TYPE = 'BASE TABLE'
LEFT JOIN information_schema.COLUMNS AS origen
    ON origen.TABLE_SCHEMA = 'bd_admongas_v2_preprod'
    AND origen.TABLE_NAME = destino.TABLE_NAME
    AND origen.COLUMN_NAME = destino.COLUMN_NAME
WHERE destino.TABLE_SCHEMA = 'admongas_portal'
    AND origen.COLUMN_NAME IS NULL
ORDER BY destino.TABLE_NAME, destino.ORDINAL_POSITION;
```

Estas columnas pueden ser necesarias para el destino. Revisa su uso antes de proponer cualquier cambio.

## 9. Columnas con definiciones diferentes

Compara columnas del mismo nombre que existen en ambas bases. Incluye tipo, posibilidad de `NULL`, valor predeterminado, propiedades adicionales y colación.

```sql
SELECT
    origen.TABLE_NAME AS tabla,
    origen.COLUMN_NAME AS columna,
    origen.COLUMN_TYPE AS tipo_preprod,
    destino.COLUMN_TYPE AS tipo_destino,
    origen.IS_NULLABLE AS null_preprod,
    destino.IS_NULLABLE AS null_destino,
    origen.COLUMN_DEFAULT AS default_preprod,
    destino.COLUMN_DEFAULT AS default_destino,
    origen.EXTRA AS extra_preprod,
    destino.EXTRA AS extra_destino,
    origen.COLLATION_NAME AS colacion_preprod,
    destino.COLLATION_NAME AS colacion_destino
FROM information_schema.COLUMNS AS origen
INNER JOIN information_schema.TABLES AS tabla_origen
    ON tabla_origen.TABLE_SCHEMA = origen.TABLE_SCHEMA
    AND tabla_origen.TABLE_NAME = origen.TABLE_NAME
    AND tabla_origen.TABLE_TYPE = 'BASE TABLE'
INNER JOIN information_schema.TABLES AS tabla_destino
    ON tabla_destino.TABLE_SCHEMA = 'admongas_portal'
    AND tabla_destino.TABLE_NAME = origen.TABLE_NAME
    AND tabla_destino.TABLE_TYPE = 'BASE TABLE'
INNER JOIN information_schema.COLUMNS AS destino
    ON destino.TABLE_SCHEMA = 'admongas_portal'
    AND destino.TABLE_NAME = origen.TABLE_NAME
    AND destino.COLUMN_NAME = origen.COLUMN_NAME
WHERE origen.TABLE_SCHEMA = 'bd_admongas_v2_preprod'
    AND (
        NOT (origen.COLUMN_TYPE <=> destino.COLUMN_TYPE)
        OR NOT (origen.IS_NULLABLE <=> destino.IS_NULLABLE)
        OR NOT (origen.COLUMN_DEFAULT <=> destino.COLUMN_DEFAULT)
        OR NOT (origen.EXTRA <=> destino.EXTRA)
        OR NOT (origen.COLLATION_NAME <=> destino.COLLATION_NAME)
    )
ORDER BY origen.TABLE_NAME, origen.ORDINAL_POSITION;
```

El operador `<=>` permite comparar valores que pueden ser `NULL`. Las diferencias deben revisarse en contexto: cambiar el tipo de una columna o su nulabilidad puede afectar datos existentes o funciones de la aplicación.

## 10. Revisar una tabla en detalle

Sustituye `nombre_tabla` por el nombre real de la tabla:

```sql
SHOW CREATE TABLE `bd_admongas_v2_preprod`.`nombre_tabla`;
```

```sql
SHOW CREATE TABLE `admongas_portal`.`nombre_tabla`;
```

En el cliente de MySQL/MariaDB por SSH puedes terminar el comando con `\G` en lugar de `;` para ver la definición en formato vertical:

```sql
SHOW CREATE TABLE `bd_admongas_v2_preprod`.`nombre_tabla`\G
```

En phpMyAdmin usa la versión terminada en `;`.

## 11. Guardar y revisar los resultados

En phpMyAdmin, utiliza las opciones de exportación disponibles en el resultado de cada consulta. Guarda por separado:

1. Conteo de tablas.
2. Tablas ausentes en destino.
3. Tablas presentes solo en destino.
4. Columnas ausentes en destino.
5. Columnas presentes solo en destino.
6. Columnas con definiciones diferentes.

Comprueba que los archivos no contengan contraseñas ni datos sensibles antes de compartirlos. Los nombres de tablas y columnas también pueden revelar detalles internos del sistema.

## 12. Alcance y siguiente paso

Las consultas comparan tablas y características seleccionadas de las columnas. **No comparan datos ni garantizan equivalencia completa del esquema**. También pueden ser relevantes:

- Índices y claves primarias.
- Claves foráneas y restricciones.
- Vistas, triggers, eventos, funciones y procedimientos.
- Expresiones de columnas generadas, orden de columnas y otras propiedades.
- Conjuntos de caracteres, motores de tablas y compatibilidad de versiones.
- Datos existentes, dependencias de la aplicación y migraciones ya aplicadas.

Antes de preparar una importación, determina si necesitas trasladar **estructura, datos o ambos**, revisa el respaldo y evalúa las dependencias. Las diferencias detectadas sirven para elaborar un plan o script específico; no deben aplicarse automáticamente.

## Referencias

- [MySQL: tabla `INFORMATION_SCHEMA.COLUMNS`](https://dev.mysql.com/doc/refman/8.4/en/information-schema-columns-table.html).
- [MariaDB: tabla `INFORMATION_SCHEMA.COLUMNS`](https://mariadb.com/docs/server/reference/system-tables/information-schema/information-schema-tables/information-schema-columns-table).
- [Plesk: información de conexión de bases de datos](https://docs.plesk.com/en-US/obsidian/customer-guide/website-databases/accessing-databases-with-connection-strings.74201/).
