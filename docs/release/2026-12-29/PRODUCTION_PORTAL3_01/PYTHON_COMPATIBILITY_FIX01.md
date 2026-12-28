# FIX01 — compatibilidad del extractor

## Incidencia

Plesk reportó `/usr/bin/python3` como Python 3.11.2. Ese intérprete no acepta el argumento `filter` de `tarfile.TarFile.extractall`. La comprobación se detuvo antes de DDL.

## Corrección

`INSTALL.py` ya no invoca `extractall` ni accede a `extractall(filter=...)`. Valida todos los miembros antes de crear archivos y permite únicamente directorios y archivos regulares. Rechaza nombres absolutos, traversal, separadores ambiguos, enlaces simbólicos, enlaces duros, tipos especiales, duplicados y colisiones archivo/directorio. Extrae bajo un directorio privado nuevo, usa modos 0700/0600, limita tamaño y cantidad, no restaura propietarios y limpia el staging si falla. Verifica el manifiesto API después de extraer y mantiene la comprobación SHA-256 exterior del archivo congelado.

El instalador API congelado no usa `tarfile` ni realiza extracción. Portal3 solo importa su `install.py` para validar el plan, aplicar los lotes y consultar firmas. Los otros scripts Python del paquete API (`run_isolated.py`, `device_pin_checks.py` y `m06_preprod_repair.py`) no forman parte de la ruta de preflight, install o postflight.

## Prueba en Python 3.11.2 de Plesk

Desde una raíz nueva `$HOME/checador-production-fix01`, después de extraer el paquete consolidado:

```bash
/usr/bin/python3 "$HOME/checador-production-fix01/docs/release/2026-12-29/PRODUCTION_PORTAL3_01/VERIFY_TAR_SECURITY.py" "$HOME/checador-production-fix01/PRODUCTION_API_02-6ac7b6c.tar.gz" --require-python-3112-no-filter
```

La opción obliga a que el intérprete sea exactamente 3.11.2 y que la firma de `extractall` carezca de `filter`. El programa prueba archivo válido, traversal, rutas absolutas, enlaces, duplicados, archivos especiales, colisiones, manifiestos alterados y el hash del paquete API.

## Evidencia disponible en el entorno de preparación

- La suite `VERIFY_TAR_SECURITY.py` pasó con Python 3.14.10. Este resultado verifica el extractor y las muestras maliciosas, pero no sustituye la ejecución requerida con el binario real de Plesk.
- Los scripts Python del paquete API se analizaron con la gramática Python 3.11; la importación del instalador API y la lectura de su plan confirmaron las 47 migraciones y sus hashes.
- Este entorno no contiene CPython 3.11.2 ni el backport ausente de Plesk. Por eso la ejecución exacta con 3.11.2 no se registra como PASS.
- El ensayo MariaDB conjunto de FIX01 requiere el contenedor `mariadb:10.11.19`. El sandbox impide crear el user namespace (`newuidmap: write to uid_map failed: Operation not permitted`), así que no se repitió el DDL aislado después de este cambio. No se hizo conexión a Plesk ni a bases operativas.
- No se ejecutó ninguna migración, no se modificaron MariaDB, Plesk, Journey ni el paquete API original.

El estado de liberación permanece pendiente de esas dos verificaciones técnicas. El comando preflight es de solo lectura y no instala tablas.
