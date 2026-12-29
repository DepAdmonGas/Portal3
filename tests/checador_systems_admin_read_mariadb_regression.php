<?php

declare(strict_types=1);

/**
 * Disposable MariaDB integration regression for PROD-SYS-02.
 * Run only against a fresh MariaDB server in /tmp with TCP disabled:
 *   PROD_SYS_02_TEST_SOCKET=/tmp/.../run.sock php tests/checador_systems_admin_read_mariadb_regression.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Auth;
use App\Services\ChecadorAccessService;
use App\Services\ChecadorV2PermissionService;
use App\Services\ChecadorDeviceLinkSqlService;
use Illuminate\Database\Capsule\Manager as Capsule;

$socket = (string) (getenv('PROD_SYS_02_TEST_SOCKET') ?: '');
$socketRealPath = $socket !== '' ? realpath($socket) : false;
if ($socketRealPath === false || !str_starts_with($socketRealPath, '/tmp/prod-sys02-mariadb-')) {
    fwrite(STDERR, "BLOCKED: test socket must resolve beneath /tmp/prod-sys02-mariadb-*.\n");
    exit(2);
}

$admin = new PDO('mysql:unix_socket=' . $socketRealPath . ';dbname=mysql', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$server = $admin->query('SELECT @@skip_networking AS skip_networking, @@datadir AS datadir')->fetch(PDO::FETCH_ASSOC);
$dataDir = realpath((string) ($server['datadir'] ?? ''));
if ((int) ($server['skip_networking'] ?? 0) !== 1 || $dataDir === false
    || !str_starts_with($dataDir, '/tmp/prod-sys02-mariadb-')) {
    fwrite(STDERR, "BLOCKED: MariaDB isolation guard requires TCP disabled and a /tmp data directory.\n");
    exit(2);
}

$database = 'prod_sys02_test_' . bin2hex(random_bytes(8));
$passes = 0;
$fails = [];
$assert = static function (bool $condition, string $label) use (&$passes, &$fails): void {
    if ($condition) {
        echo "PASS {$label}\n";
        $passes++;
        return;
    }
    echo "FAIL {$label}\n";
    $fails[] = $label;
};

try {
    $admin->exec('CREATE DATABASE `' . $database . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $capsule = new Capsule();
    $capsule->addConnection([
        'driver' => 'mysql',
        'host' => 'localhost',
        'unix_socket' => $socketRealPath,
        'database' => $database,
        'username' => 'root',
        'password' => '',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'prefix' => '',
        'strict' => true,
    ], 'default');
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    $db = Capsule::connection('default');

    $schema = [
        'CREATE TABLE tb_usuarios (id INT PRIMARY KEY, estatus TINYINT NOT NULL, id_puesto INT NOT NULL) ENGINE=InnoDB',
        'CREATE TABLE tb_puestos (id INT PRIMARY KEY, estatus TINYINT NOT NULL, tipo_puesto VARCHAR(80) NOT NULL) ENGINE=InnoDB',
        'CREATE TABLE modulos_dpto_operativo (id INT PRIMARY KEY, clave VARCHAR(100) NOT NULL, activo TINYINT NOT NULL) ENGINE=InnoDB',
        'CREATE TABLE modulos_sub_dpto_operativo (id INT PRIMARY KEY, id_modulo INT NOT NULL, clave VARCHAR(100) NOT NULL, activo TINYINT NOT NULL) ENGINE=InnoDB',
        'CREATE TABLE modulos_puestos_do (id INT AUTO_INCREMENT PRIMARY KEY, id_modulo INT, id_puesto INT, leer INT, editar INT, crear INT DEFAULT 0, eliminar INT DEFAULT 0, descargar INT DEFAULT 0) ENGINE=InnoDB',
        'CREATE TABLE modulos_usuarios_do (id INT AUTO_INCREMENT PRIMARY KEY, id_modulo INT, id_usuario INT, leer INT, editar INT, crear INT DEFAULT 0, eliminar INT DEFAULT 0, descargar INT DEFAULT 0) ENGINE=InnoDB',
        'CREATE TABLE modulos_sub_puestos_do (id_sub_modulo INT, id_puesto INT) ENGINE=InnoDB',
        'CREATE TABLE modulos_sub_usuarios_do (id_sub_modulo INT, id_usuario INT) ENGINE=InnoDB',
        'CREATE TABLE tb_modulos_config (id INT AUTO_INCREMENT PRIMARY KEY, modulo_key VARCHAR(100) NOT NULL, tipo VARCHAR(80) NOT NULL, estaciones_soportadas JSON NULL, departamentos_soportados JSON NULL, tipo_departamento VARCHAR(80) NOT NULL, allow_all TINYINT NOT NULL DEFAULT 0, activo TINYINT NOT NULL DEFAULT 1) ENGINE=InnoDB',
        'CREATE TABLE tb_multiestacion_usuario (id INT AUTO_INCREMENT PRIMARY KEY, id_usuario INT NOT NULL, estaciones JSON NULL, departamentos_puestos JSON NULL, departamentos_localidades JSON NULL, activo TINYINT NOT NULL) ENGINE=InnoDB',
        'CREATE TABLE tb_multiestacion_puesto (id INT AUTO_INCREMENT PRIMARY KEY, id_puesto INT NOT NULL, estaciones JSON NULL, departamentos_puestos JSON NULL, departamentos_localidades JSON NULL, activo TINYINT NOT NULL) ENGINE=InnoDB',
        'CREATE TABLE tb_estaciones (id INT PRIMARY KEY, numlista INT NOT NULL, estatus TINYINT NOT NULL) ENGINE=InnoDB',
        'CREATE TABLE op_rh_localidades (id INT PRIMARY KEY, numlista INT NOT NULL, localidad VARCHAR(120) NOT NULL) ENGINE=InnoDB',
        'CREATE TABLE op_rh_v2_permission_grants (id INT AUTO_INCREMENT PRIMARY KEY, permission_key VARCHAR(160) NOT NULL, principal_type VARCHAR(20) NOT NULL, principal_id INT NOT NULL, granted TINYINT NOT NULL, active TINYINT NOT NULL, valid_from_utc DATETIME(6) NOT NULL, valid_until_utc DATETIME(6) NOT NULL, UNIQUE KEY uq_permission_principal (permission_key, principal_type, principal_id)) ENGINE=InnoDB',
    ];
    foreach ($schema as $statement) $db->statement($statement);

    $db->table('tb_usuarios')->insert([
        ['id' => 100, 'estatus' => 0, 'id_puesto' => 25],
        ['id' => 101, 'estatus' => 0, 'id_puesto' => 13],
        ['id' => 102, 'estatus' => 1, 'id_puesto' => 25],
    ]);
    $db->table('tb_puestos')->insert([
        ['id' => 25, 'estatus' => 0, 'tipo_puesto' => 'Departamento Sistemas'],
        ['id' => 13, 'estatus' => 0, 'tipo_puesto' => 'Dirección de Operaciones'],
    ]);
    $db->table('modulos_dpto_operativo')->insert(['id' => 1, 'clave' => 'recursos-humanos', 'activo' => 1]);
    $db->table('modulos_sub_dpto_operativo')->insert(['id' => 2, 'id_modulo' => 1, 'clave' => 'checador', 'activo' => 1]);
    $db->table('modulos_puestos_do')->insert(['id_modulo' => 1, 'id_puesto' => 25, 'leer' => 1, 'editar' => 1]);
    $db->table('modulos_sub_puestos_do')->insert(['id_sub_modulo' => 2, 'id_puesto' => 25]);
    $db->table('tb_modulos_config')->insert([
        'modulo_key' => 'checador', 'tipo' => 'stations_and_departments',
        'estaciones_soportadas' => json_encode([11, 12, 13, 14, 15], JSON_THROW_ON_ERROR),
        'departamentos_soportados' => json_encode([], JSON_THROW_ON_ERROR),
        'tipo_departamento' => 'localidades', 'allow_all' => 0, 'activo' => 1,
    ]);
    $db->table('tb_multiestacion_puesto')->insert([
        'id_puesto' => 25, 'estaciones' => json_encode([11, 12, 13], JSON_THROW_ON_ERROR), 'activo' => 1,
    ]);
    $db->table('tb_estaciones')->insert([
        ['id' => 11, 'numlista' => 1001, 'estatus' => 0],
        ['id' => 12, 'numlista' => 1002, 'estatus' => 0],
        ['id' => 13, 'numlista' => 1003, 'estatus' => 0],
        ['id' => 14, 'numlista' => 1004, 'estatus' => 1],
        ['id' => 15, 'numlista' => 1005, 'estatus' => 0],
        ['id' => 16, 'numlista' => 1005, 'estatus' => 0],
    ]);
    $db->table('op_rh_localidades')->insert([
        ['id' => 101, 'numlista' => 1001, 'localidad' => 'Estación sintética A'],
        ['id' => 102, 'numlista' => 1002, 'localidad' => 'Estación sintética B'],
        ['id' => 103, 'numlista' => 1003, 'localidad' => 'Localidad no incluida'],
        ['id' => 104, 'numlista' => 1004, 'localidad' => 'Estación inactiva'],
        ['id' => 105, 'numlista' => 1005, 'localidad' => 'Mapeo ambiguo'],
    ]);
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $from = $now->modify('-1 day')->format('Y-m-d H:i:s.u');
    $until = $now->modify('+1 day')->format('Y-m-d H:i:s.u');
    $db->table('op_rh_v2_permission_grants')->insert([
        'permission_key' => 'checador.sistemas.consultar', 'principal_type' => 'POSITION', 'principal_id' => 25,
        'granted' => 1, 'active' => 1, 'valid_from_utc' => $from, 'valid_until_utc' => $until,
    ]);

    $_SESSION = ['usuario' => ['id' => 100]];
    Auth::forget();
    $grantDecision = ChecadorV2PermissionService::resolveEffectiveGrantAt(
        100,
        25,
        ChecadorV2PermissionService::SYSTEMS_ADMIN_READ,
        new DateTimeImmutable('now', new DateTimeZone('UTC'))
    );
    $assert(!empty($grantDecision['allowed']) && !empty($grantDecision['validity_supported']),
        'synthetic grant is recognized by the canonical temporal permission resolver');
    $db->table('op_rh_v2_permission_grants')->where('permission_key', ChecadorV2PermissionService::SYSTEMS_ADMIN_READ)->delete();
    $scope = ChecadorAccessService::authorizeSystemsAdministrativeRead();
    $assert(!empty($scope['allowed']) && array_column($scope['workplaces'] ?? [], 'id') === [101, 102, 103],
        'authorized Systems position receives only active explicitly scoped canonical localities');
    $assert(!empty(ChecadorAccessService::authorizeSystemsAdministrativeRead(101)['allowed']),
        'requested authorized locality is accepted');
    $assert(!empty(ChecadorAccessService::authorizeSystemsAdministrativeRead(102)['allowed']),
        'second explicitly authorized locality can be selected without expanding the scope');
    $assert(!empty(ChecadorAccessService::authorizeSystemsAdministrativeRead(103)['allowed']),
        'a mapped station does not need its canonical locality duplicated in the department selector');
    $assert(empty(ChecadorAccessService::authorizeSystemsAdministrativeRead(104)['allowed']),
        'inactive station cannot provide access');

    $assert(empty(ChecadorAccessService::authorizeScheduling(101, 'leer')['allowed']),
        'the institutional read ACL alone does not authorize schedule access');

    $putGrant = static function (string $key, string $principalType, int $principalId, int $granted, string $from, string $until) use ($db): void {
        $db->table('op_rh_v2_permission_grants')->insert([
            'permission_key' => $key, 'principal_type' => $principalType, 'principal_id' => $principalId,
            'granted' => $granted, 'active' => 1, 'valid_from_utc' => $from, 'valid_until_utc' => $until,
        ]);
    };
    $putGrant(ChecadorV2PermissionService::SCHEDULE_READ, 'USER', 100, 1, $from, $until);
    $assert(!empty(ChecadorAccessService::authorizeSystemsTechnicalCapability(
        101,
        ChecadorV2PermissionService::SCHEDULE_READ
    )['allowed']) && !empty(ChecadorAccessService::authorizeScheduling(101, 'leer')['allowed']),
        'a current individual schedule-read grant authorizes the Systems schedule route without a remote-attendance grant');
    $assert(empty(ChecadorAccessService::authorizeScheduling(101, 'editar')['allowed']),
        'schedule-read cannot perform schedule writes');
    $putGrant(ChecadorV2PermissionService::SCHEDULE_EDIT, 'USER', 100, 1, $from, $until);
    $assert(!empty(ChecadorAccessService::authorizeScheduling(101, 'editar')['allowed']),
        'a separate current schedule-edit grant enables only the selected authorized station');
    $assert(empty(ChecadorAccessService::authorizeScheduling(104, 'editar')['allowed']),
        'a schedule capability cannot escape the Systems locality allowlist');
    $assert(empty(ChecadorAccessService::authorizeSystemsTechnicalCapability(
        101,
        ChecadorV2PermissionService::INCIDENCE_APPROVE
    )['allowed']) && empty(ChecadorAccessService::authorizeAttendancePolicy(101, 'editar')['allowed']),
        'System technical grants cannot approve labor incidents or edit attendance policy');

    $putGrant(ChecadorV2PermissionService::TEMPLATE_ADMIN, 'USER', 100, 1, $from, $until);
    $assert(!empty(ChecadorAccessService::authorizeTemplateAdministration(101)['allowed'])
        && !empty(ChecadorAccessService::authorizeShiftTemplateCatalogRead(101)['allowed']),
        'the individual template capability enables station-scoped catalog access and administration');
    $db->table('op_rh_v2_permission_grants')->where('permission_key', ChecadorV2PermissionService::TEMPLATE_ADMIN)
        ->where('principal_type', 'USER')->where('principal_id', 100)->update([
            'valid_until_utc' => $now->modify('-1 second')->format('Y-m-d H:i:s.u'),
        ]);
    Auth::forget();
    $assert(empty(ChecadorAccessService::authorizeTemplateAdministration(101)['allowed']),
        'an expired technical template grant is denied');
    Auth::forget();
    $db->table('op_rh_v2_permission_grants')->where('permission_key', ChecadorV2PermissionService::TEMPLATE_ADMIN)
        ->where('principal_type', 'USER')->where('principal_id', 100)->update(['valid_until_utc' => $until]);

    $putGrant(ChecadorV2PermissionService::ATTENDANCE_POLICY_READ, 'USER', 100, 1, $from, $until);
    $putGrant(ChecadorV2PermissionService::READER_PROFILE_READ, 'USER', 100, 1, $from, $until);
    $assert(!empty(ChecadorAccessService::authorizeAttendancePolicy(101, 'leer')['allowed'])
        && !empty(ChecadorAccessService::authorizeReaderProfiles(101, 'leer')['allowed'])
        && empty(ChecadorAccessService::authorizeAttendancePolicy(101, 'editar')['allowed'])
        && empty(ChecadorAccessService::authorizeReaderProfiles(101, 'editar')['allowed']),
        'read grants allow consultation only and cannot write policy or reader profiles');
    $putGrant(ChecadorV2PermissionService::READER_PROFILE_EDIT, 'USER', 100, 1, $from, $until);
    $assert(!empty(ChecadorAccessService::authorizeReaderProfiles(101, 'editar')['allowed']),
        'reader-profile writes require the separate active edit grant after read access');

    $putGrant(ChecadorV2PermissionService::DEVICE_READ, 'USER', 100, 1, $from, $until);
    $deviceAuthorization = new ReflectionMethod(ChecadorDeviceLinkSqlService::class, 'defaultAuthorization');
    $deviceAuthorization->setAccessible(true);
    $systemActor = \App\Models\Usuario::query()->where('id', 100)->first();
    $assert($systemActor !== null
        && !empty(ChecadorAccessService::authorizeAdministrativeDevices(101)['allowed'])
        && $deviceAuthorization->invoke(null, $systemActor, 101, false) === true
        && $deviceAuthorization->invoke(null, $systemActor, 101, true) === false,
        'device read authorizes inventory consultation but cannot mutate or link a device');
    $putGrant(ChecadorV2PermissionService::DEVICE_LINK, 'USER', 100, 1, $from, $until);
    Auth::forget();
    $systemActor = \App\Models\Usuario::query()->where('id', 100)->first();
    $assert($systemActor !== null && $deviceAuthorization->invoke(null, $systemActor, 101, true) === false,
        'device-link permission alone is insufficient without its separate biometric-device grant');
    $putGrant(ChecadorV2PermissionService::DEVICE_BIOMETRIC_ADMIN, 'USER', 100, 1, $from, $until);
    Auth::forget();
    $systemActor = \App\Models\Usuario::query()->where('id', 100)->first();
    $assert($systemActor !== null && $deviceAuthorization->invoke(null, $systemActor, 101, true) === true,
        'device linking requires read, link and biometric-device capabilities at the same station');
    $db->table('op_rh_v2_permission_grants')->where('permission_key', ChecadorV2PermissionService::DEVICE_BIOMETRIC_ADMIN)
        ->where('principal_type', 'USER')->where('principal_id', 100)->update([
            'valid_from_utc' => $now->modify('+1 hour')->format('Y-m-d H:i:s.u'),
        ]);
    Auth::forget();
    $systemActor = \App\Models\Usuario::query()->where('id', 100)->first();
    $assert($systemActor !== null && $deviceAuthorization->invoke(null, $systemActor, 101, true) === false,
        'a future device-biometric grant does not authorize a device mutation');
    $db->table('op_rh_v2_permission_grants')->where('permission_key', ChecadorV2PermissionService::DEVICE_BIOMETRIC_ADMIN)
        ->where('principal_type', 'USER')->where('principal_id', 100)->update(['valid_from_utc' => $from]);
    Auth::forget();

    $db->table('op_rh_v2_permission_grants')->where('permission_key', ChecadorV2PermissionService::SCHEDULE_READ)
        ->where('principal_type', 'USER')->where('principal_id', 100)->delete();
    $putGrant(ChecadorV2PermissionService::SCHEDULE_READ, 'POSITION', 25, 1, $from, $until);
    $putGrant(ChecadorV2PermissionService::SCHEDULE_READ, 'USER', 100, 0, $from, $until);
    Auth::forget();
    $assert(empty(ChecadorAccessService::authorizeScheduling(101, 'leer')['allowed']),
        'an individual schedule denial overrides an inherited position grant');
    $db->table('op_rh_v2_permission_grants')->where('permission_key', ChecadorV2PermissionService::SCHEDULE_READ)
        ->where('principal_type', 'USER')->where('principal_id', 100)->delete();
    $db->table('op_rh_v2_permission_grants')->where('permission_key', ChecadorV2PermissionService::SCHEDULE_READ)
        ->where('principal_type', 'POSITION')->where('principal_id', 25)->delete();
    Auth::forget();

    $db->table('tb_multiestacion_usuario')->insert([
        'id_usuario' => 100, 'estaciones' => json_encode([12], JSON_THROW_ON_ERROR), 'activo' => 1,
    ]);
    Auth::forget();
    $userScoped = ChecadorAccessService::authorizeSystemsAdministrativeRead();
    $assert(!empty($userScoped['allowed']) && array_column($userScoped['workplaces'] ?? [], 'id') === [102],
        'active individual station scope narrows the inherited position scope');
    $db->table('tb_multiestacion_usuario')->insert([
        'id_usuario' => 100, 'estaciones' => json_encode([11], JSON_THROW_ON_ERROR), 'activo' => 1,
    ]);
    Auth::forget();
    $assert(empty(ChecadorAccessService::authorizeSystemsAdministrativeRead()['allowed']),
        'ambiguous multiple active individual scopes fail closed');
    $db->table('tb_multiestacion_usuario')->where('id_usuario', 100)->delete();

    $db->table('tb_modulos_config')->update(['allow_all' => 1]);
    Auth::forget();
    $assert(empty(ChecadorAccessService::authorizeSystemsAdministrativeRead()['allowed']),
        'allow_all does not bypass the explicit station and locality contract');
    $db->table('tb_modulos_config')->update(['allow_all' => 0, 'estaciones_soportadas' => json_encode([15], JSON_THROW_ON_ERROR)]);
    $db->table('tb_multiestacion_puesto')->update(['estaciones' => json_encode([15], JSON_THROW_ON_ERROR)]);
    Auth::forget();
    $assert(empty(ChecadorAccessService::authorizeSystemsAdministrativeRead()['allowed']),
        'ambiguous station-to-locality mapping fails closed');

    $db->table('tb_modulos_config')->update(['estaciones_soportadas' => json_encode([11, 12, 13, 14], JSON_THROW_ON_ERROR)]);
    $db->table('tb_multiestacion_puesto')->update(['estaciones' => json_encode([14], JSON_THROW_ON_ERROR)]);
    Auth::forget();
    $assert(empty(ChecadorAccessService::authorizeSystemsAdministrativeRead()['allowed']),
        'an inactive-only station allowlist has no effective scope');

    $db->table('tb_multiestacion_puesto')->update(['estaciones' => json_encode([11, 12, 13], JSON_THROW_ON_ERROR)]);
    $db->table('op_rh_v2_permission_grants')->delete();
    Auth::forget();
    $assert(!empty(ChecadorAccessService::authorizeSystemsAdministrativeRead()['allowed']),
        'no operational grant is required for the institutional entry');
    $db->table('modulos_usuarios_do')->insert(['id_modulo' => 1, 'id_usuario' => 100, 'leer' => 0, 'editar' => 0]);
    $assert(empty(ChecadorAccessService::authorizeSystemsAdministrativeRead()['allowed']),
        'individual RH denial overrides the inherited entry ACL');
    $db->table('modulos_usuarios_do')->where('id_usuario', 100)->delete();
    $db->table('modulos_sub_puestos_do')->where('id_puesto', 25)->delete();
    $assert(empty(ChecadorAccessService::authorizeSystemsAdministrativeRead()['allowed']),
        'position membership alone cannot replace the Checador submodule ACL');

    $_SESSION = ['usuario' => ['id' => 101]];
    Auth::forget();
    $assert(empty(ChecadorAccessService::authorizeSystemsAdministrativeRead()['allowed']),
        'another active position cannot use the Systems-only capability path');
    $_SESSION = ['usuario' => ['id' => 102]];
    Auth::forget();
    $assert(empty(ChecadorAccessService::authorizeSystemsAdministrativeRead()['allowed']),
        'inactive account is denied before station scope evaluation');
    $_SESSION = ['usuario' => ['id' => 100]];
    Auth::forget();
    $assert(ChecadorAccessService::authorizeAdministrativeConsultation(101, 'write') === [
        'allowed' => false, 'reason' => 'read_surface_not_allowed', 'workplaces' => [],
        'station_workplaces' => [], 'department_workplaces' => [], 'descargar' => false,
    ], 'closed consultation surface allowlist rejects write and mutation contexts');
} catch (Throwable $error) {
    fwrite(STDERR, 'ERROR: ' . $error::class . ': ' . $error->getMessage() . "\n");
    $fails[] = 'unexpected integration exception';
} finally {
    try {
        Capsule::disconnect('default');
    } catch (Throwable) {
    }
    $admin->exec('DROP DATABASE IF EXISTS `' . $database . '`');
}

printf("SYSTEMS_MARIADB_RESULT: %d PASS / %d FAIL / 0 SKIPPED\n", $passes, count($fails));
exit($fails === [] ? 0 : 1);
