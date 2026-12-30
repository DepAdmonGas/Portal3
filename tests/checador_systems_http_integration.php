<?php

declare(strict_types=1);

use App\Core\{Bootstrap, Container, CsrfToken, Database, JWTService, Kernel, Route, Router, Session};
use App\Repositories\UsuarioRepository;
use App\Services\{ChecadorV2PermissionService as Grant, ModuloService, TokenService};
use Illuminate\Database\Capsule\Manager as DB;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/Helpers/helpers.php';

$fixture = getenv('PORTAL3_SYSTEMS_HTTP_FIXTURE');
if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true)
    || (PHP_SAPI === 'cli-server' && ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1')) {
    http_response_code(404);
    exit;
}
if (!is_string($fixture) || !preg_match('~^/(?:tmp|dev/shm)/portal3-systems-http\.[A-Za-z0-9]+$~D', $fixture)
    || realpath($fixture) !== $fixture) {
    throw new RuntimeException('Isolated test directory required');
}
$positionGrantMode = getenv('PORTAL3_SYSTEMS_HTTP_POSITION_GRANTS');
$remoteMode = in_array(getenv('PORTAL3_SYSTEMS_HTTP_REMOTE'), ['baseline', 'fixed'], true);
$mariaDb = $remoteMode || in_array($positionGrantMode, ['baseline', 'fixed'], true);
$_ENV = ['APP_ENV' => 'test', 'APP_TIMEZONE' => (string) (getenv('APP_TIMEZONE') ?: 'UTC'),
    'JWT_SECRET' => 'synthetic-systems-http-fixture-signing-key'];
if ($mariaDb) {
    $socket = $fixture . '/mariadb.sock';
    if (!file_exists($socket) || filetype($socket) !== 'socket' || realpath($socket) !== $socket) {
        throw new RuntimeException('Isolated MariaDB socket required');
    }
    $capsule = new DB();
    $capsule->addConnection([
        'driver' => 'mysql', 'host' => 'localhost', 'unix_socket' => $socket,
        'database' => 'portal3_grants_test', 'username' => 'root', 'password' => '',
        'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
    ], 'default');
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    $identity = DB::connection()->selectOne('SELECT @@skip_networking AS isolated, @@datadir AS datadir');
    if ((int) $identity->isolated !== 1 || realpath($identity->datadir) !== $fixture . '/db') {
        throw new RuntimeException('Isolated MariaDB identity required');
    }
} else {
    if (!is_file($fixture . '/portal.sqlite')) {
        throw new RuntimeException('Isolated SQLite fixture required');
    }
    $_ENV += ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $fixture . '/portal.sqlite'];
    Database::initialize();
}
$db = DB::connection('default');
$pdo = $db->getPdo();
if (!$mariaDb) {
    $pdo->sqliteCreateFunction('DATABASE', static fn(): string => 'main');
    $db->statement("ATTACH DATABASE ':memory:' AS INFORMATION_SCHEMA");
    $db->statement('CREATE TABLE INFORMATION_SCHEMA.COLUMNS (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, COLUMN_NAME TEXT, DATA_TYPE TEXT, DATETIME_PRECISION INTEGER)');
    $pdo->sqliteCreateFunction('UTC_TIMESTAMP', static fn(int $precision): string => gmdate('Y-m-d H:i:s') . '.000000');
    foreach (['valid_from_utc', 'valid_until_utc'] as $field) {
        $db->insert('INSERT INTO INFORMATION_SCHEMA.COLUMNS VALUES (?, ?, ?, ?, ?)',
            ['main', 'op_rh_v2_permission_grants', $field, 'datetime', 6]);
    }
}

if (PHP_SAPI === 'cli') {
    if ($mariaDb && ($argv[1] ?? '') === 'validate-grants') {
        require __DIR__ . '/fixtures/checador_position_grants_readback.php';
        exit;
    }
    $schema = <<<'SQL'
CREATE TABLE sgm_control_documental (id INTEGER PRIMARY KEY, id_documento INT, id_estacion INT, fecha TEXT);
CREATE TABLE sgm_documentos (id INTEGER PRIMARY KEY, nombre TEXT);
CREATE TABLE op_rh_localidades_perfil (id INTEGER PRIMARY KEY, id_estacion INT, usuario TEXT, password TEXT, status INT);
CREATE TABLE op_rh_v2_dispositivos (id INTEGER PRIMARY KEY, uuid_dispositivo TEXT, id_estacion INT, nombre TEXT, estado INT);
CREATE TABLE op_rh_v2_dispositivo_credenciales (id INTEGER PRIMARY KEY, id_dispositivo INT, estado TEXT, creado_at TEXT);
CREATE TABLE op_rh_v2_device_biometric_grants (id_dispositivo INT, id_estacion INT, id_credencial INT, activo INT, revocado_at_utc TEXT, valido_desde_utc TEXT, valido_hasta_utc TEXT);
CREATE TABLE op_rh_v2_device_link_tokens (id INTEGER PRIMARY KEY, id_dispositivo INT, id_estacion INT, consumido_at_utc TEXT, revocado_at_utc TEXT, expira_at_utc TEXT);
CREATE TABLE op_rh_checador_periodicidad_version (id INTEGER PRIMARY KEY, localidad_id INT, revision_no INT, periodicidad TEXT, vigencia_desde TEXT, supersedes_id INT, responsable_usuario_id INT, registrada_en_utc TEXT, motivo TEXT, idempotency_key_sha256 TEXT UNIQUE, payload_fingerprint TEXT);
INSERT INTO op_rh_v2_dispositivos VALUES (1,'fixture-device-id',101,'Dispositivo Esmegas de prueba',1),(2,'fixture-other',102,'Dispositivo ajeno Esmegas',1);
INSERT INTO op_rh_checador_periodicidad_version VALUES (1,6,1,'QUINCENAL','2020-01-01',NULL,639,'2020-01-01 00:00:00','Fixture',NULL,NULL);
CREATE TABLE tb_usuarios (id INTEGER PRIMARY KEY, id_puesto INT, id_gas INT, estatus INT DEFAULT 0, auth_version INT DEFAULT 0, nombre TEXT, usuario TEXT);
CREATE TABLE tb_puestos (id INTEGER PRIMARY KEY, tipo_puesto TEXT, estatus INT DEFAULT 0);
CREATE TABLE tb_estaciones (id INTEGER PRIMARY KEY, numlista INT, nombre TEXT, estatus INT DEFAULT 0);
CREATE TABLE op_rh_localidades (id INTEGER PRIMARY KEY, numlista INT, localidad TEXT);
CREATE TABLE modulos (id INTEGER PRIMARY KEY, clave TEXT, nombre TEXT, ruta TEXT, icono TEXT, activo INT DEFAULT 1);
CREATE TABLE roles_modulos (id INTEGER PRIMARY KEY, modulo_id INT, puesto_id INT, leer INT, crear INT DEFAULT 0, editar INT, eliminar INT DEFAULT 0, descargar INT DEFAULT 0);
CREATE TABLE usuarios_modulos (id INTEGER PRIMARY KEY, modulo_id INT, usuario_id INT, leer INT, crear INT DEFAULT 0, editar INT, eliminar INT DEFAULT 0, descargar INT DEFAULT 0);
CREATE TABLE modulos_dpto_operativo (id INTEGER PRIMARY KEY, clave TEXT, nombre TEXT, ruta TEXT, icono TEXT, activo INT DEFAULT 1);
CREATE TABLE modulos_sub_dpto_operativo (id INTEGER PRIMARY KEY, id_modulo INT, clave TEXT, nombre TEXT, ruta TEXT, icono TEXT, activo INT DEFAULT 1);
CREATE TABLE modulos_puestos_do (id INTEGER PRIMARY KEY, id_modulo INT, id_puesto INT, leer INT, crear INT DEFAULT 0, editar INT, eliminar INT DEFAULT 0, descargar INT DEFAULT 0);
CREATE TABLE modulos_usuarios_do (id INTEGER PRIMARY KEY, id_modulo INT, id_usuario INT, leer INT, crear INT DEFAULT 0, editar INT, eliminar INT DEFAULT 0, descargar INT DEFAULT 0);
CREATE TABLE modulos_sub_puestos_do (id_sub_modulo INT, id_puesto INT);
CREATE TABLE modulos_sub_usuarios_do (id_sub_modulo INT, id_usuario INT);
CREATE TABLE tb_modulos_config (id INTEGER PRIMARY KEY, modulo_key TEXT, tipo TEXT, tipo_departamento TEXT, estaciones_soportadas TEXT, departamentos_soportados TEXT, allow_all INT DEFAULT 0, activo INT DEFAULT 1, placeholder TEXT);
CREATE TABLE tb_multiestacion_puesto (id INTEGER PRIMARY KEY, id_puesto INT, estaciones TEXT, departamentos_puestos TEXT, departamentos_localidades TEXT, activo INT DEFAULT 1);
CREATE TABLE tb_multiestacion_usuario (id INTEGER PRIMARY KEY, id_usuario INT, estaciones TEXT, departamentos_puestos TEXT, departamentos_localidades TEXT, activo INT DEFAULT 1);
CREATE TABLE op_rh_v2_permission_grants (id INTEGER PRIMARY KEY, permission_key TEXT, principal_type TEXT, principal_id INT, active INT, granted INT, valid_from_utc TEXT, valid_until_utc TEXT, reason TEXT, source_task TEXT, updated_by_user_id INT, created_at_utc TEXT, updated_at_utc TEXT, UNIQUE (permission_key, principal_type, principal_id));
INSERT INTO tb_puestos (id, tipo_puesto) VALUES (25,'Sistemas'),(6,'Encargado'),(13,'Dirección'),(3,'Otro');
INSERT INTO tb_usuarios (id,id_puesto,id_gas,nombre,usuario) VALUES (496,25,0,'Sistemas A','synthetic-a'),(497,25,0,'Sistemas B','synthetic-b'),(498,25,0,'Sistemas denegado','synthetic-c'),(499,25,102,'Sistemas local','synthetic-d'),(638,6,101,'Encargado','synthetic-e'),(639,13,101,'Dirección','synthetic-f'),(640,3,101,'Otro','synthetic-g');
INSERT INTO tb_estaciones (id,numlista,nombre) VALUES (101,6,'Esmegas'),(102,7,'Estación dos'),(103,8,'Estación ajena');
INSERT INTO op_rh_localidades VALUES (6,6,'Esmegas'),(7,7,'Estación dos'),(8,8,'Estación ajena'),(9,NULL,'Departamento separado');
INSERT INTO modulos (id,clave,nombre,ruta) VALUES (10,'configuracion','Configuración','/configuracion');
INSERT INTO roles_modulos (modulo_id,puesto_id,leer,editar) VALUES (10,25,1,1);
INSERT INTO modulos_dpto_operativo (id,clave,nombre,ruta) VALUES (2,'recursos-humanos','Recursos Humanos','/departamento-operativo/recursos-humanos');
INSERT INTO modulos_sub_dpto_operativo (id,id_modulo,clave,nombre,ruta) VALUES (63,2,'checador','Checador','/departamento-operativo/recursos-humanos/checador');
INSERT INTO modulos_puestos_do (id_modulo,id_puesto,leer,editar) VALUES (2,25,1,1),(2,6,1,1),(2,13,1,1);
INSERT INTO modulos_sub_puestos_do VALUES (63,25),(63,6),(63,13);
INSERT INTO modulos_sub_usuarios_do VALUES (63,497);
INSERT INTO modulos_usuarios_do (id_modulo,id_usuario,leer,editar) VALUES (2,498,0,0),(2,497,1,0);
INSERT INTO tb_modulos_config (modulo_key,tipo,tipo_departamento,estaciones_soportadas,departamentos_soportados) VALUES ('checador','stations_and_departments','localidades','[101,102]','[9]');
INSERT INTO tb_multiestacion_puesto (id_puesto,estaciones,departamentos_localidades) VALUES (25,'[101,102]','[9]'),(6,'[101]','[]'),(13,'[101,102]','[9]');
INSERT INTO tb_multiestacion_usuario (id_usuario,estaciones,departamentos_localidades) VALUES (499,'[101]','[]');
SQL;
    if ($mariaDb) {
        $schema = str_replace(
            ['clave TEXT', 'permission_key TEXT', 'idempotency_key_sha256 TEXT', 'INTEGER PRIMARY KEY',
                'valid_from_utc TEXT', 'valid_until_utc TEXT'],
            ['clave VARCHAR(100)', 'permission_key VARCHAR(160)', 'idempotency_key_sha256 VARCHAR(64)',
                'INTEGER AUTO_INCREMENT PRIMARY KEY', 'valid_from_utc DATETIME(6)', 'valid_until_utc DATETIME(6)'],
            $schema
        );
    }
    $pdo->exec($schema);
    if ($mariaDb) {
        $db->table('tb_usuarios')->insert([
            'id' => 641, 'id_puesto' => 6, 'id_gas' => 101, 'nombre' => 'Encargado de prueba', 'usuario' => 'synthetic-h',
        ]);
        $db->statement('CREATE TABLE op_rh_v2_m11_configuration_audit (id INT AUTO_INCREMENT PRIMARY KEY,
            actor_portal_user_id INT, permission_key VARCHAR(160), workplace_id INT NULL, entity_type VARCHAR(40),
            entity_id INT, action VARCHAR(40), permission_change_json JSON, created_at_utc DATETIME(6))');
        if ($remoteMode) {
            $pdo->exec(file_get_contents(__DIR__ . '/fixtures/checador_systems_remote_schema.sql'));
        }
        exit;
    }
    if (getenv('PORTAL3_SYSTEMS_HTTP_BASELINE') === '1') {
        $db->update("UPDATE tb_modulos_config SET departamentos_soportados = '[6,7]'");
    }
    foreach ([101 => 'Perfil Esmegas de prueba', 102 => 'Perfil ajeno Esmegas'] as $station => $username) {
        $db->insert('INSERT INTO op_rh_localidades_perfil (id_estacion,usuario,password,status) VALUES (?,?,?,1)',
            [$station, App\Services\BiometricosService::encrypt($username), 'fixture-secret-never-rendered']);
    }
    foreach ([
        [Grant::PERIOD_CONFIGURATION_EDIT, 'USER', 497, 1],
        [Grant::PERIOD_CONFIGURATION_EDIT, 'USER', 499, 1],
        [Grant::SCHEDULE_READ, 'POSITION', 25, 1], [Grant::TEMPLATE_ADMIN, 'POSITION', 25, 1],
        [Grant::READER_PROFILE_READ, 'POSITION', 25, 1], [Grant::DEVICE_READ, 'POSITION', 25, 1],
        [Grant::SCHEDULE_READ, 'USER', 497, 0], [Grant::SCHEDULE_READ, 'POSITION', 6, 1],
        [Grant::SCHEDULE_READ, 'POSITION', 13, 1],
    ] as [$key, $type, $id, $allowed]) {
        $db->insert('INSERT INTO op_rh_v2_permission_grants (permission_key,principal_type,principal_id,active,granted,valid_from_utc) VALUES (?,?,?,1,?,?)',
            [$key, $type, $id, $allowed, '2020-01-01 00:00:00.000000']);
    }
    exit;
}

if (PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') {
    http_response_code(404);
    exit;
}
ini_set('session.save_path', $fixture);
$fixtureLogin = strtok($_SERVER['REQUEST_URI'], '?') === '/__fixture/login';
if (!$fixtureLogin) {
    // Emulate trusted TLS termination for app requests in this loopback fixture.
    $_SERVER['HTTPS'] = 'on';
}
Bootstrap::init();
Session::init();
if ($fixtureLogin) {
    $id = filter_input(INPUT_GET, 'user', FILTER_VALIDATE_INT);
    if (!in_array($id, [496, 497, 498, 499, 638, 639, 640], true)) {
        http_response_code(404);
        exit;
    }
    Session::set('usuario', ['id' => $id, 'id_estacion' => 0, 'nombre' => 'Fixture']);
    Session::set('permisos', ModuloService::getPermisos($id));
    App\Core\Cookie::set('token', JWTService::createAccessToken(['sub' => $id]));
    echo CsrfToken::token();
    exit;
}
$container = new Container();
$container->singleton(TokenService::class, static fn() => new TokenService(new UsuarioRepository()));
Route::setContainer($container);
Kernel::setContainer($container);
(new Router())->dispatch();
