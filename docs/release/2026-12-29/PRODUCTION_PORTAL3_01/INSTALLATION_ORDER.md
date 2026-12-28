# Orden de instalación

1. Confirmar autorización, ventana sin escritores y capacidad institucional de recuperación. Registrar servidor, socket, server_id y cuenta SQL. Ejecutar el preflight de solo lectura.
2. **Adscripción Portal3**. Crear el historial canónico consumido por cobertura. El SQL incluido traduce el Blueprint de `scripts/migrate_worker_workplace_assignment_versions.php::up()` y conserva columnas, índices y las tres FK de esa definición. No invocar el CLI de esa migración contra un entorno operativo.
3. **API BASE**. Ejecutar las 40 migraciones congeladas y comparar `BASE.tsv`. Validar sonda M06 = 21.
4. **Identidad Portal3**. Aplicar identidad y auditoría, después autorización y auditoría. Comparar firmas Portal3 y ejecutar el control de propietario API.
5. **API REMOTE**. Ejecutar captura y completitud. Verificar `FINAL.tsv`. La primera modifica tres columnas de RAW del Checador, creado por API BASE. La segunda añade referencias a las tablas J1/J2 del Checador.
6. **Roles Portal3**. Crear periodicidad y confirmaciones. Comparar firmas completas de Portal3 y API. Ejecutar un postflight separado antes de entregar la instalación.

## Operación manual bajo control del usuario

Desde la raíz exportada, y con el archivo API disponible:

```bash
P3=docs/release/2026-12-29/PRODUCTION_PORTAL3_01
API_ARCHIVE=/ruta/protegida/PRODUCTION_API_02-6ac7b6c.tar.gz
plesk db -D admongas_portal -N -B -e 'SELECT DATABASE(),VERSION(),@@hostname,@@server_id,@@socket,CURRENT_USER()'
```

Confirmar `DATABASE()=admongas_portal`. Si Plesk devuelve otro esquema, detenerse. Contrastar la identidad con la configuración institucional antes de fijar las variables. La cuenta del instalador se autentica por socket, con autorización y visibilidad completas del esquema. Los argumentos identifican la conexión y la cuenta, sin contraseñas.

```bash
python3 "$P3/INSTALL.py" preflight --api-archive "$API_ARCHIVE" \
  --hostname "$DB_HOSTNAME" --server-id "$DB_SERVER_ID" --socket "$DB_SOCKET" --account "$DB_ACCOUNT"

# En una ventana autorizada, repetir con "install" y responder en la terminal.
# Al finalizar, repetir con "postflight" y conservar las salidas.
```

El instalador revalida la identidad, obtiene el cerrojo compartido con el instalador API, comprueba los objetos y exige confirmación literal antes del primer DDL. Usa la misma conexión durante la ejecución. La preflight limpia presenta únicamente las faltas previstas de adscripción en el control congelado de API. Después de crear adscripción se exige la guarda BASE íntegra, sin faltas. Se mantienen las comprobaciones de FK, UNIQUE y CHECK activas. Los modos de lectura no ejecutan DDL.

Al primer error, aplicar [PARTIAL_RECOVERY.md](PARTIAL_RECOVERY.md). La publicación de código y la activación operativa tienen sus propias revisiones.
