# Dependencias

```mermaid
flowchart LR
  ERP["ERP existente: usuarios, personal, localidades, puestos, estaciones"] --> Ads["Portal3: adscripción"]
  ERP --> Base["API BASE: RAW, permisos, J1/J2, M06/M11, dispositivos"]
  Ads --> Base
  ERP --> Ident["Portal3: identidad, autorización y auditorías"]
  Base --> Remote["API REMOTE: captura y completitud"]
  Ident --> Remote
  Remote --> Roles["Portal3: periodicidad y confirmaciones"]
```

La FK cruzada de BASE apunta a `op_rh_personal_localidad_version.id`. Captura referencia `op_rh_v2_portal_worker_identity.id`. La autorización y los historiales también son dependencias de lectura de API. Roles se verifica al final para mantener la firma BASE y el orden de operatoria. Los vínculos de antecesor se resuelven dentro de su propia tabla o mediante ALTER después de crear ambos extremos, según el manifiesto ejecutado. El ensayo con FK activas comprobó el orden.
