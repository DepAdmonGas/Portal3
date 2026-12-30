-- Synthetic Esmegas ACL. No general Departamento Operativo or legacy remote ACL.
UPDATE tb_estaciones SET id=6 WHERE id=101;
UPDATE tb_usuarios SET id_gas=6 WHERE id IN (638,639);
INSERT INTO op_rh_localidades VALUES (11,NULL,'Departamento de prueba A'),(16,NULL,'Departamento de prueba B');
UPDATE tb_modulos_config SET estaciones_soportadas='[6]', departamentos_soportados='[6,11,16]';
UPDATE tb_multiestacion_puesto SET estaciones='[1,2,3,4,5,6,7,14]', departamentos_localidades='[6,9,11,16]' WHERE id_puesto=25;
UPDATE tb_multiestacion_puesto SET estaciones='[6]', departamentos_localidades='[11,16]' WHERE id_puesto=13;
UPDATE tb_multiestacion_usuario SET estaciones='[6]', departamentos_localidades='[]' WHERE id_usuario=499;
INSERT INTO modulos (id, clave, nombre, ruta) VALUES (11,'departamento-operativo','Departamento Operativo','/departamento-operativo');
CREATE TABLE op_rh_v2_localidades_zonas_horarias (
  id INT AUTO_INCREMENT PRIMARY KEY, id_localidad INT, valido_desde DATE, valido_hasta DATE NULL, timezone_iana VARCHAR(80)
);
INSERT INTO op_rh_v2_localidades_zonas_horarias (id_localidad,valido_desde,timezone_iana)
VALUES (6,'2020-01-01','America/Mexico_City'),(11,'2020-01-01','America/Mexico_City'),(16,'2020-01-01','America/Mexico_City');
CREATE TABLE op_rh_puestos (id INT PRIMARY KEY, puesto VARCHAR(100));
INSERT INTO op_rh_puestos VALUES (6,'Encargado');
CREATE TABLE op_rh_personal (id INT PRIMARY KEY, estado INT, id_estacion INT, puesto INT, nombre_completo VARCHAR(120), no_colaborador INT);
INSERT INTO op_rh_personal VALUES (601,1,6,6,'Colaborador de prueba',601),(602,1,102,6,'Colaborador fuera de alcance',602);
CREATE TABLE op_rh_personal_localidad_version (
  id INT AUTO_INCREMENT PRIMARY KEY, worker_id INT, workplace_id INT, valid_from_utc DATETIME(6),
  valid_to_utc DATETIME(6), recorded_at_utc DATETIME(6), recorded_by INT, supersedes_id INT
);
INSERT INTO op_rh_personal_localidad_version (worker_id,workplace_id,valid_from_utc,recorded_at_utc,recorded_by)
VALUES (601,6,'2020-01-01','2020-01-01',639),(602,7,'2020-01-01','2020-01-01',639);
CREATE TABLE op_token_telegram (id INT AUTO_INCREMENT PRIMARY KEY,id_usuario INT,token VARCHAR(32),chat_id BIGINT,fecha_creacion DATETIME,estatus INT);
INSERT INTO op_token_telegram (id_usuario,token,chat_id,fecha_creacion,estatus)
VALUES (638,'fixture-binding-only',87000001,'2020-01-01',1);
