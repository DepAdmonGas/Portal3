-- Ejecutar después del postflight, mediante el acceso institucional de solo lectura.
SELECT DATABASE() AS selected_schema;
WITH station AS (
  SELECT id,numlista,estatus FROM tb_estaciones
  WHERE LOWER(TRIM(nombre))='esmegas' AND DATABASE()='admongas_portal'
)
SELECT s.id AS station_id,s.numlista,s.estatus,l.id AS workplace_id,
       (SELECT COUNT(*) FROM tb_estaciones WHERE numlista=s.numlista) AS stations_for_numlista,
       (SELECT COUNT(*) FROM op_rh_localidades WHERE numlista=s.numlista) AS workplaces_for_numlista
FROM station s LEFT JOIN op_rh_localidades l ON l.numlista=s.numlista;

WITH station AS (
  SELECT id FROM tb_estaciones
  WHERE LOWER(TRIM(nombre))='esmegas' AND DATABASE()='admongas_portal'
)
SELECT p.id_estacion,p.puesto,COUNT(*) AS active_workers
FROM op_rh_personal p JOIN station s ON s.id=p.id_estacion
WHERE p.estado=1 GROUP BY p.id_estacion,p.puesto;

WITH esmegas AS (
  SELECT l.id FROM op_rh_localidades l JOIN tb_estaciones e ON e.numlista=l.numlista
  WHERE LOWER(TRIM(e.nombre))='esmegas' AND DATABASE()='admongas_portal'
    AND (SELECT COUNT(*) FROM tb_estaciones WHERE numlista=e.numlista)=1
    AND (SELECT COUNT(*) FROM op_rh_localidades WHERE numlista=e.numlista)=1
)
SELECT e.id AS workplace_id,
 (SELECT COUNT(*) FROM op_rh_personal_localidad_version a WHERE a.workplace_id=e.id) AS assignment_versions,
 (SELECT COUNT(*) FROM op_rh_checador_periodicidad_version p WHERE p.localidad_id=e.id) AS period_versions,
 (SELECT COUNT(*) FROM op_rh_v2_localidades_zonas_horarias z WHERE z.id_localidad=e.id) AS timezone_versions,
 (SELECT COUNT(*) FROM op_rh_v2_attendance_policy_versions m WHERE m.workplace_id=e.id) AS m11_versions,
 (SELECT COUNT(*) FROM op_rh_v2_m06_responsibility_versions r WHERE r.id_localidad=e.id AND r.estado='PUBLISHED') AS published_m06,
 (SELECT COUNT(*) FROM op_rh_v2_portal_remote_attendance_authorizations a
  WHERE a.workplace_id=e.id AND a.estado='ACTIVE' AND a.valido_desde_utc<=UTC_TIMESTAMP()
    AND (a.valido_hasta_utc IS NULL OR a.valido_hasta_utc>UTC_TIMESTAMP())) AS effective_remote_authorizations
FROM esmegas e;

-- Cuentas con concesión individual o por puesto candidata al readback del ACL.
-- Validar alcance territorial y denegaciones con el servicio institucional.
SELECT DISTINCT u.id AS candidate_user_id,u.id_puesto,g.permission_key
FROM tb_usuarios u
JOIN op_rh_v2_permission_grants g ON (
  (g.principal_type='USER' AND g.principal_id=u.id)
  OR (g.principal_type='POSITION' AND g.principal_id=u.id_puesto)
)
WHERE DATABASE()='admongas_portal' AND u.estatus=0
  AND g.permission_key IN ('checador.configuracion.retardo_incidencias.editar',
   'checador.configuracion.incidencias_autorizacion.editar','checador.incidencias.configurar',
   'checador.asistencia.remota.administrar','checador.identidad.trabajador.vincular')
  AND g.active=1 AND g.granted=1
  AND (g.valid_from_utc IS NULL OR g.valid_from_utc<=UTC_TIMESTAMP(6))
  AND (g.valid_until_utc IS NULL OR g.valid_until_utc>UTC_TIMESTAMP(6))
ORDER BY u.id,g.permission_key;
