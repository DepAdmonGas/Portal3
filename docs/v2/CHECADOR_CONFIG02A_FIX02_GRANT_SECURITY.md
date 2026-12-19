# CONFIG-02A-FIX-02 — Administración segura de grants AUTH

## Bootstrap institucional

La primera persona administradora se habilita mediante el ACL institucional existente; no necesita un grant AUTH para administrar grants. Un administrador de ACL ya autorizado debe asignarle a una cuenta activa:

- Permiso efectivo de lectura y edición de Recursos Humanos.
- Acceso vigente al submódulo Checador.
- Alcance completo de las localidades configuradas para Checador.

La persona inicia sesión en Portal3 y abre **Checador → Configuración → Permisos y capacidades**. Desde ahí puede otorgar las seis capacidades AUTH a usuarios o puestos elegibles, indicando motivo y vigencia local de Ciudad de México. El servidor convierte las fechas a UTC; el inicio es inclusivo y el final exclusivo. La propia cuenta y su puesto actual no se pueden administrar desde este panel.

Si no existe una persona con ese ACL, el responsable institucional del ACL debe designarla primero usando el flujo institucional vigente. Este documento no autoriza grants reales ni modifica ACL, usuarios, migraciones o bases institucionales.

## Controles certificados localmente

- AUTH requiere tabla de grants/auditoría disponible y ambas columnas de vigencia `DATETIME(6)`.
- La mutación vuelve a validar identidad, ACL y alcance bajo el cerrojo compartido de Checador.
- La auditoría conserva las filas anterior y posterior; una falla de auditoría revierte la mutación.
- Los grants AUTH históricos sin ambas fechas permanecen inmutables.
- Las decisiones individuales denegatorias mantienen precedencia; la revocación es explícita y auditada.
- Los cinco permisos existentes de dispositivos y PIN conservan su ruta de escritura.
- La activación institucional sigue pendiente de autorización operativa del propietario.

## Pruebas reproducibles

```bash
tests/run_checador_config02a_grant_security_mariadb.sh
```

El runner usa PHP 8.3.37 y MariaDB 10.11.19 desechables, sin red, y elimina el entorno aislado al terminar. Incluye G01–G21, las regresiones FIX-01 y del administrador existente, y la integración local de publicación M06 y creación de incidencia.
