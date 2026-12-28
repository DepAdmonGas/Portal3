-- Synthetic historical rows, isolated to the disposable release06 database.
INSERT INTO `tb_usuarios` (`id`, `estatus`, `id_gas`, `id_puesto`, `nombre`, `usuario`, `fecha_nacimiento`, `fecha_ingreso`) VALUES
    (9401, 0, 4, 25, 'Cuenta A fixture', 'account-a-fixture', '1992-02-02', '2022-02-02'),
    (9402, 0, 4, 26, 'Cuenta normal fixture', 'normal-fixture', '1988-07-21', '2019-08-05');
INSERT INTO `op_rh_personal` (`id`, `id_estacion`, `estado`, `nombre_completo`, `fecha_ingreso`) VALUES
    (9411, 4, 1, 'Lopez Farfan Cuenta A fixture', '2022-02-02'),
    (9412, 4, 1, 'Empleado sintético de prueba', '2022-03-04');
INSERT INTO `op_rh_localidades` (`id`, `nombre`) VALUES (4, 'Localidad A fixture');
INSERT INTO `tb_estaciones` (`id`, `nombre`) VALUES (4, 'Localidad A fixture');
INSERT INTO `op_rh_personal_localidad_version` (`id_personal`, `id_localidad`, `vigente_desde`) VALUES
    (9411, 4, '2020-01-01 00:00:00');
INSERT INTO `op_rh_v2_permission_grants` (`usuario_id`, `permission_key`) VALUES
    (9401, 'fixture.existing.permission');
