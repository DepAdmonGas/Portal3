<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\ChecadorResponsibilityUiService;
use App\Services\ChecadorStationIncidenceResponsibilityPublicationService;
use App\Services\ChecadorStationIncidenceResponsibilitySqlService;
use App\Services\ChecadorV2PermissionService;
use Illuminate\Database\Capsule\Manager as Capsule;

if (getenv('APP_ENV') !== 'test'
    || getenv('CHECADOR_AUTH02D_ISOLATED_MARIADB') !== '1'
    || getenv('DB_DATABASE') !== 'auth04_isolated') {
    fwrite(STDERR, "AUTH-04 isolated E2E requires its disposable MariaDB runner.\n");
    exit(2);
}

$capsule = new Capsule();
$capsule->addConnection([
    'driver' => 'mysql',
    'host' => getenv('DB_HOST') ?: '127.0.0.1',
    'port' => getenv('DB_PORT') ?: '3306',
    'database' => 'auth04_isolated',
    'username' => getenv('DB_USERNAME') ?: 'root',
    'password' => getenv('DB_PASSWORD') ?: '',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
]);
$capsule->setAsGlobal();
$capsule->bootEloquent();

$db = Capsule::connection();
$db->unprepared(<<<'SQL'
ALTER TABLE tb_usuarios ADD COLUMN id_gas INT(11) NOT NULL DEFAULT 1;
ALTER TABLE tb_usuarios ADD COLUMN nombre VARCHAR(150) NOT NULL DEFAULT '';
ALTER TABLE op_rh_localidades ADD COLUMN numlista INT(11) NULL;
CREATE TABLE tb_estaciones (id INT(11) NOT NULL, numlista INT(11) NOT NULL, estatus INT(11) NOT NULL DEFAULT 0, PRIMARY KEY (id), UNIQUE KEY uk_auth04_station_numlista (numlista)) ENGINE=InnoDB;
CREATE TABLE tb_puestos (id INT(11) NOT NULL, tipo_puesto VARCHAR(128) NOT NULL, estatus INT(11) NOT NULL DEFAULT 1, PRIMARY KEY (id)) ENGINE=InnoDB;
CREATE TABLE tb_modulos_config (id INT(11) NOT NULL AUTO_INCREMENT, modulo_key VARCHAR(80) NOT NULL, tipo VARCHAR(40) NOT NULL, estaciones_soportadas JSON NULL, departamentos_soportados JSON NULL, tipo_departamento VARCHAR(40) NOT NULL, allow_all TINYINT(1) NOT NULL DEFAULT 0, placeholder VARCHAR(255) NULL, activo TINYINT(1) NOT NULL DEFAULT 1, PRIMARY KEY (id), UNIQUE KEY uk_auth04_module_key (modulo_key)) ENGINE=InnoDB;
CREATE TABLE modulos_dpto_operativo (id INT(11) NOT NULL AUTO_INCREMENT, nombre VARCHAR(100) NOT NULL, clave VARCHAR(50) NOT NULL, ruta VARCHAR(255) NOT NULL, icono VARCHAR(80) NULL, activo TINYINT(1) NOT NULL DEFAULT 1, PRIMARY KEY (id), KEY idx_auth04_module_key (clave)) ENGINE=InnoDB;
CREATE TABLE modulos_sub_dpto_operativo (id INT(11) NOT NULL AUTO_INCREMENT, id_modulo INT(11) NOT NULL, nombre VARCHAR(100) NOT NULL, clave VARCHAR(50) NOT NULL, ruta VARCHAR(255) NOT NULL, icono VARCHAR(80) NULL, activo TINYINT(1) NOT NULL DEFAULT 1, PRIMARY KEY (id), KEY idx_auth04_submodule_parent (id_modulo)) ENGINE=InnoDB;
CREATE TABLE modulos_puestos_do (id INT(11) NOT NULL AUTO_INCREMENT, id_modulo INT(11) NOT NULL, id_puesto INT(11) NOT NULL, leer TINYINT(1) NOT NULL DEFAULT 0, crear TINYINT(1) NOT NULL DEFAULT 0, editar TINYINT(1) NOT NULL DEFAULT 0, eliminar TINYINT(1) NOT NULL DEFAULT 0, descargar TINYINT(1) NOT NULL DEFAULT 0, PRIMARY KEY (id), UNIQUE KEY uk_auth04_position_module (id_puesto,id_modulo)) ENGINE=InnoDB;
CREATE TABLE modulos_usuarios_do (id INT(11) NOT NULL AUTO_INCREMENT, id_modulo INT(11) NOT NULL, id_usuario INT(11) NOT NULL, leer TINYINT(1) NOT NULL DEFAULT 0, crear TINYINT(1) NOT NULL DEFAULT 0, editar TINYINT(1) NOT NULL DEFAULT 0, eliminar TINYINT(1) NOT NULL DEFAULT 0, descargar TINYINT(1) NOT NULL DEFAULT 0, PRIMARY KEY (id), UNIQUE KEY uk_auth04_user_module (id_usuario,id_modulo)) ENGINE=InnoDB;
CREATE TABLE modulos_sub_puestos_do (id INT(11) NOT NULL AUTO_INCREMENT, id_sub_modulo INT(11) NOT NULL, id_puesto INT(11) NOT NULL, PRIMARY KEY (id), KEY idx_auth04_position_submodule (id_puesto,id_sub_modulo)) ENGINE=InnoDB;
CREATE TABLE modulos_sub_usuarios_do (id INT(11) NOT NULL AUTO_INCREMENT, id_sub_modulo INT(11) NOT NULL, id_usuario INT(11) NOT NULL, PRIMARY KEY (id), KEY idx_auth04_user_submodule (id_usuario,id_sub_modulo)) ENGINE=InnoDB;
CREATE TABLE modulos_sub_usuarios_config_do (id INT(11) NOT NULL AUTO_INCREMENT, id_usuario INT(11) NOT NULL, id_modulo INT(11) NOT NULL, modo VARCHAR(20) NOT NULL, PRIMARY KEY (id), UNIQUE KEY uk_auth04_user_module_config (id_usuario,id_modulo)) ENGINE=InnoDB;
SQL);

// Seed isolated synthetic users/positions/grants (disposable container only!)
$db->table('op_rh_localidades')->where('id', 1)->update(['numlista' => 1, 'localidad' => 'Estación Fixture Aislada']);
$db->table('tb_estaciones')->insert(['id' => 1, 'numlista' => 1, 'estatus' => 0]);

$db->table('op_rh_puestos')->insertOrIgnore([
    ['id' => 6, 'puesto' => 'Encargado Fixture', 'status' => 1],
    ['id' => 8, 'puesto' => 'Asistente Fixture', 'status' => 1],
    ['id' => 9, 'puesto' => 'Administrador Fixture', 'status' => 1],
    ['id' => 13, 'puesto' => 'Dirección Fixture', 'status' => 1],
]);
$db->table('tb_puestos')->insert([
    ['id' => 6, 'tipo_puesto' => 'Encargado Fixture', 'estatus' => 1],
    ['id' => 8, 'tipo_puesto' => 'Asistente Fixture', 'estatus' => 1],
    ['id' => 9, 'tipo_puesto' => 'Administrador Fixture', 'estatus' => 1],
    ['id' => 13, 'tipo_puesto' => 'Dirección Fixture', 'estatus' => 1],
]);

$db->table('tb_usuarios')->insertOrIgnore([
    ['id' => 500, 'nombre' => 'Admin Publicador Fixture', 'id_puesto' => 9, 'estatus' => 0, 'id_gas' => 1],
    ['id' => 501, 'nombre' => 'Encargado Operativo Fixture', 'id_puesto' => 6, 'estatus' => 0, 'id_gas' => 1],
    ['id' => 502, 'nombre' => 'Asistente Operativo Fixture', 'id_puesto' => 8, 'estatus' => 0, 'id_gas' => 1],
    ['id' => 503, 'nombre' => 'Director Aprobador Fixture', 'id_puesto' => 13, 'estatus' => 0, 'id_gas' => 1],
    ['id' => 504, 'nombre' => 'Usuario Consulta Sin Permiso', 'id_puesto' => 8, 'estatus' => 0, 'id_gas' => 1],
]);

$db->table('tb_modulos_config')->insert([
    'modulo_key' => 'checador', 'tipo' => 'stations_only', 'estaciones_soportadas' => '[1]',
    'departamentos_soportados' => '[]', 'tipo_departamento' => 'puestos', 'allow_all' => 0, 'activo' => 1,
]);
$db->table('modulos_dpto_operativo')->insert([
    ['id' => 1, 'nombre' => 'Recursos Humanos', 'clave' => 'recursos-humanos', 'ruta' => '/rh', 'activo' => 1],
]);
$db->table('modulos_sub_dpto_operativo')->insert([
    'id' => 1, 'id_modulo' => 1, 'nombre' => 'Checador', 'clave' => 'checador', 'ruta' => '/checador', 'activo' => 1,
]);
foreach ([6, 8, 9, 13] as $pid) {
    $db->table('modulos_puestos_do')->insert([
        'id_modulo' => 1, 'id_puesto' => $pid, 'leer' => 1, 'crear' => 1, 'editar' => 1, 'eliminar' => 1, 'descargar' => 0,
    ]);
    $db->table('modulos_sub_puestos_do')->insert(['id_sub_modulo' => 1, 'id_puesto' => $pid]);
}

$validFrom = '2026-12-01 00:00:00.000000';
$grantRows = [
    ['permission_key' => ChecadorV2PermissionService::INCIDENCE_CONFIGURE, 'principal_type' => 'USER', 'principal_id' => 500],
    ['permission_key' => ChecadorV2PermissionService::INCIDENCE_CREATE, 'principal_type' => 'POSITION', 'principal_id' => 6],
    ['permission_key' => ChecadorV2PermissionService::INCIDENCE_CREATE, 'principal_type' => 'POSITION', 'principal_id' => 8],
    ['permission_key' => ChecadorV2PermissionService::INCIDENCE_REVISE, 'principal_type' => 'POSITION', 'principal_id' => 6],
    ['permission_key' => ChecadorV2PermissionService::INCIDENCE_APPROVE, 'principal_type' => 'POSITION', 'principal_id' => 13],
    ['permission_key' => ChecadorV2PermissionService::INCIDENCE_REJECT, 'principal_type' => 'POSITION', 'principal_id' => 13],
    ['permission_key' => ChecadorV2PermissionService::INCIDENCE_REVOKE, 'principal_type' => 'POSITION', 'principal_id' => 13],
];
foreach ($grantRows as $g) {
    $db->table('op_rh_v2_permission_grants')->insertOrIgnore([
        'permission_key' => $g['permission_key'],
        'principal_type' => $g['principal_type'],
        'principal_id' => $g['principal_id'],
        'active' => 1,
        'granted' => 1,
        'valid_from_utc' => $validFrom,
        'valid_until_utc' => null,
        'reason' => 'isolated AUTH-04 fixture',
        'source_task' => 'AUTH04_ISOLATED_TEST',
    ]);
}

$nowUtc = new DateTimeImmutable('2026-12-14T18:00:00.000000Z');
$currentActorId = 500;

$scopeFn = static fn(int $uid, int $locId): array => [
    'allowed' => $locId === 1,
    'workplace_id' => 1,
    'workplaces' => [['id' => 1, 'nombre' => 'Estación Fixture Aislada']],
];
$legacyFn = static fn(): bool => false;

$realReadService = new ChecadorStationIncidenceResponsibilitySqlService();
$realPubService = new ChecadorStationIncidenceResponsibilityPublicationService(
    static function () use (&$currentActorId): int { return $currentActorId; },
    $scopeFn,
    $legacyFn,
    static function () use (&$nowUtc): DateTimeImmutable { return $nowUtc; }
);

$uiService = new ChecadorResponsibilityUiService(
    $realReadService,
    $realPubService,
    static function () use (&$nowUtc): DateTimeImmutable { return $nowUtc; },
    static fn(): string => 'America/Mexico_City',
    static fn(): array => ['ok' => true, 'data' => ['policy' => null]],
    null,
    $scopeFn
);

$passed = 0;
$failed = 0;
$assert = static function (bool $cond, string $msg) use (&$passed, &$failed): void {
    if ($cond) {
        $passed++;
        echo "  [OK] {$msg}\n";
    } else {
        $failed++;
        fwrite(STDERR, "  [FAIL] {$msg}\n");
    }
};

$actorAdmin = (object) ['id' => 500, 'id_puesto' => 9, 'estatus' => 0];
$actorReadOnly = (object) ['id' => 504, 'id_puesto' => 8, 'estatus' => 0];
$workplaces = [['id' => 1, 'nombre' => 'Estación Fixture Aislada', 'kind' => 'station']];

echo "=== AUTH-04 Isolated MariaDB End-to-End Publication Verification ===\n";

// 1. Initial load: NOT_MIGRATED -> legacy_model
$ws0 = $uiService->loadWorkspace($actorAdmin, 1, $workplaces, $nowUtc);
$assert($ws0['ok'] === true && $ws0['state'] === 'legacy_model', 'E2E-1: Unconfigured locality loads as legacy_model from real MariaDB');
$assert($ws0['permissions']['can_configure'] === true, 'E2E-1b: Actor 500 holds INCIDENCE_CONFIGURE via real grant table');

// 2. Preview v1 (local 2026-12-14T12:00 = 18:00:00Z = exact $nowUtc)
$rulesV1 = [
    ['action' => 'CREATE', 'incidence_type' => '*', 'mode' => 'POSITION', 'position_ids' => [6, 8], 'user_ids' => []],
    ['action' => 'REVISE', 'incidence_type' => '*', 'mode' => 'POSITION', 'position_ids' => [6], 'user_ids' => []],
    ['action' => 'APPROVE', 'incidence_type' => '*', 'mode' => 'POSITION_AND_USER', 'position_ids' => [13], 'user_ids' => [503]],
    ['action' => 'APPROVE', 'incidence_type' => 'VACATION', 'mode' => 'USER', 'position_ids' => [], 'user_ids' => [503]],
    ['action' => 'REJECT', 'incidence_type' => '*', 'mode' => 'POSITION', 'position_ids' => [13], 'user_ids' => []],
    ['action' => 'REVOKE', 'incidence_type' => '*', 'mode' => 'POSITION', 'position_ids' => [13], 'user_ids' => []],
];
$preview1 = $uiService->buildReviewPreview($actorAdmin, 1, $rulesV1, '2026-12-14T12:00', null, 'Publicación inicial aislada v1', 0, $workplaces, $nowUtc);
$assert($preview1['ok'] === true && $preview1['can_publish'] === true, 'E2E-2: Server preview approves complete v1 snapshot');

// 3. Publish v1 via REAL frozen PublicationService
$pub1 = $uiService->publishConfiguration($actorAdmin, 1, $rulesV1, '2026-12-14T12:00', null, 'Publicación inicial aislada v1', 0, 'auth04-e2e-v1', $workplaces, $nowUtc);
$assert($pub1['ok'] === true && ($pub1['version'] ?? 0) === 1, 'E2E-3: Real frozen PublicationService atomically persists v1');

// 4. Readback after v1
$ws1 = $uiService->loadWorkspace($actorAdmin, 1, $workplaces, $nowUtc);
$assert($ws1['state'] === 'effective' && ($ws1['model']['version'] ?? 0) === 1, 'E2E-4: Workspace readback confirms v1 EFFECTIVE');
$assert(count($ws1['history']['items'] ?? []) === 1 && ($ws1['history']['items'][0]['actor_name'] ?? '') === 'Admin Publicador Fixture', 'E2E-4b: History readback enriches actor name & reason cleanly');
$assert(($ws1['history']['items'][0]['reason'] ?? '') === 'Publicación inicial aislada v1', 'E2E-4c: History preserves publication reason');

// 5. Stale expected_version = 0 triggers 409 version_conflict
$conflict = $uiService->publishConfiguration($actorAdmin, 1, $rulesV1, '2026-12-14T12:05', null, 'Intento con versión obsoleta', 0, 'auth04-e2e-stale', $workplaces, $nowUtc);
$assert($conflict['ok'] === false && ($conflict['http_status'] ?? 0) === 409 && ($conflict['code'] ?? '') === 'version_conflict', 'E2E-5: Stale expected_version cleanly returns 409 version_conflict');

// 6. Publish v2 (remove VACATION specific rule, change REJECT to USER 503) at +5 minutes
$rulesV2 = [
    ['action' => 'CREATE', 'incidence_type' => '*', 'mode' => 'POSITION', 'position_ids' => [6], 'user_ids' => []],
    ['action' => 'REVISE', 'incidence_type' => '*', 'mode' => 'POSITION', 'position_ids' => [6], 'user_ids' => []],
    ['action' => 'APPROVE', 'incidence_type' => '*', 'mode' => 'POSITION', 'position_ids' => [13], 'user_ids' => []],
    ['action' => 'REJECT', 'incidence_type' => '*', 'mode' => 'USER', 'position_ids' => [], 'user_ids' => [503]],
    ['action' => 'REVOKE', 'incidence_type' => '*', 'mode' => 'POSITION', 'position_ids' => [13], 'user_ids' => []],
];
$nowUtc = new DateTimeImmutable('2026-12-14T18:05:00.000000Z');
$pub2 = $uiService->publishConfiguration($actorAdmin, 1, $rulesV2, '2026-12-14T12:05', null, 'Actualización aislada v2', 1, 'auth04-e2e-v2', $workplaces, $nowUtc);
$assert($pub2['ok'] === true && ($pub2['version'] ?? 0) === 2, 'E2E-6: v2 published atomically with optimistic lock expected_version=1');

$ws2 = $uiService->loadWorkspace($actorAdmin, 1, $workplaces, $nowUtc);
$assert($ws2['state'] === 'effective' && ($ws2['model']['version'] ?? 0) === 2, 'E2E-6b: Readback confirms v2 EFFECTIVE');
$assert(count($ws2['history']['items'] ?? []) === 2 && ($ws2['history']['items'][0]['status_label'] ?? '') === 'Vigente' && ($ws2['history']['items'][1]['status_label'] ?? '') === 'Reemplazada', 'E2E-6c: History shows v2 Vigente and v1 Reemplazada');

// 7. Unauthorized actor (504 without INCIDENCE_CONFIGURE) rejected server-side with zero writes
$currentActorId = 504;
$wsNoPerm = $uiService->loadWorkspace($actorReadOnly, 1, $workplaces, $nowUtc);
$assert($wsNoPerm['permissions']['can_configure'] === false, 'E2E-7a: Actor without configure capability loads in read-only mode');
$pubDenied = $uiService->publishConfiguration($actorReadOnly, 1, $rulesV2, '2026-12-14T12:10', null, 'Intento no autorizado', 2, 'auth04-e2e-unauth', $workplaces, $nowUtc);
$assert($pubDenied['ok'] === false && ($pubDenied['http_status'] ?? 0) === 403, 'E2E-7b: Unauthorized actor rejected 403 with zero DB mutations');
$totalVersions = (int) $db->table('op_rh_v2_m06_responsibility_versions')->count();
$assert($totalVersions === 2, 'E2E-7c: Version count remains exactly 2 after rejected attempts');

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
