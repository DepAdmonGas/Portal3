# CHECADOR-PROD-PORTAL3-01

Instalación limpia de Checador para `admongas_portal`, MariaDB 10.11.19. Consulte [orden](INSTALLATION_ORDER.md), [validación](VALIDATION.md), [recuperación](PARTIAL_RECOVERY.md) y [despliegue](PORTAL3_DEPLOYMENT.md).

El insumo API es `PRODUCTION_API_02-6ac7b6c.tar.gz`. Su SHA‑256 esperado es `625965fb48781024cbf88d580b130710312f8ce34fbb5358668207626f98e64f`. El paquete Portal3 conserva las rutas del repositorio. El paquete consolidado incluye ambos insumos con sus hashes, sin duplicar las migraciones API en Git.

Desde la raíz exportada, valide `sha256sum -c docs/release/2026-12-29/PRODUCTION_PORTAL3_01/SHA256SUMS`. El instalador valida además el archivo API, sus rutas, su manifiesto y el orden de los dos lotes API. `RUN_ISOLATED.py RUTA_API` reproduce el ensayo en la imagen local MariaDB 10.11.19 y una instancia nueva sin red.

El manifiesto identifica cada archivo ejecutado. Las firmas resultan del catálogo MariaDB y cubren tablas, columnas, índices, FK, CHECK, expresiones generadas, triggers y la rutina API. Cada fila del inventario incluye el archivo que introdujo o modificó el objeto en el plan.
