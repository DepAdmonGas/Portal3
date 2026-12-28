# FIX02 — `sql_mode` de sesión

Plesk informó este modo inicial:

```text
ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION
```

El instalador exige:

```text
STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION
```

`INSTALL.py` comprueba primero base, hostname, server ID, socket, cuenta y versión. Solo después ejecuta `SET SESSION sql_mode = ...` y lee `@@SESSION.sql_mode` para comparar la cadena exacta. La ruta preflight, install y postflight usa el callback de `api.session` y su única conexión MariaDB. `api.apply`, `api.guard` y `api.verify` reciben esa misma función `query`; el instalador API congelado no abre otra conexión en esos caminos. Cada invocación Portal3 (preflight/install/postflight) inicializa su sesión antes de preflight.

No se ejecuta `SET GLOBAL`. Una sesión independiente conserva el modo global inicial, como corresponde a una variable de sesión. El runner FIX02 comprueba esto, vuelve a inicializar conexiones independientes usadas por operaciones del instalador y verifica el readback antes y después de cada fase operativa.

## Ensayo desechable

El runner inicia MariaDB 10.11.19 con el modo inicial de Plesk como opción del proceso de la instancia efímera, `--network=none`, `--skip-networking` y `--port=0`. No se conecta a ninguna base existente. Comprueba:

- el bloqueo original con el modo inicial sin `STRICT_TRANS_TABLES`;
- que identidad incorrecta rechaza antes de `SET SESSION`;
- el readback exacto tras `SET SESSION`;
- que el global y una conexión independiente conservan el valor inicial;
- preflight, las 47 migraciones, verificación final y postflight, con mode readback antes y después;
- que nueva conexión de preflight/postflight invoca de nuevo la preparación;
- rechazo de segunda instalación y de estructura parcial;
- las firmas completas de tablas, FK, triggers, CHECK, rutina y migraciones.

La sintaxis de `INSTALL.py`, `RUN_ISOLATED.py` y `VERIFY_TAR_SECURITY.py` se valida con gramática Python 3.11. El verificador FIX01 se debe ejecutar además con el `/usr/bin/python3` real de Plesk y `--require-python-3112-no-filter`.
