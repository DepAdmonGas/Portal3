<?php

declare(strict_types=1);

// Keep the CLI response headers mutable until the real controller CSRF check.
ob_start();

use App\Controllers\ChecadorController;
use App\Core\Auth;
use App\Core\Session;
use App\Services\ChecadorAccessService;
use App\Services\ChecadorAdministrativeIncidenceSqlService;
use App\Services\ChecadorPermissionGrantAdminService;
use App\Services\ChecadorStationIncidenceResponsibilityPublicationService;
use App\Services\ChecadorStationIncidenceResponsibilityResolver;
use App\Services\ChecadorV2PermissionService;
use Illuminate\Database\Capsule\Manager as Capsule;

$portalRoot = (string) (getenv('AUTH03_PORTAL_SOURCE_ROOT') ?: dirname(__DIR__));
$apiRoot = (string) (getenv('AUTH03_API_SOURCE_ROOT') ?: '/home/silvinol/Proyectos/portal-api-v.1.0.1');
require_once $portalRoot . '/vendor/autoload.php';
require_once $apiRoot . '/modelo/v2/journey/AutomaticLatenessClassifier.php';
require_once $apiRoot . '/modelo/v2/journey/AdministrativeEvaluationService.php';

if (getenv('APP_ENV') !== 'test' || getenv('CHECADOR_E2E_ISOLATED') !== '1'
    || getenv('DB_NAME') !== 'checador_batch_isolated_v1' || (string) getenv('JOURNEY_BATCH_TEST_SOCKET') === '') {
    fwrite(STDERR, "CONFIG-02A MariaDB E2E requires the isolated 10.11.19 runner.\n");
    exit(2);
}

$capsule = new Capsule();
$capsule->addConnection([
    'driver' => 'mysql', 'host' => 'localhost', 'port' => 3306,
    'database' => 'checador_batch_isolated_v1', 'username' => 'root', 'password' => '',
    'unix_socket' => (string) getenv('JOURNEY_BATCH_TEST_SOCKET'),
    'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '',
], 'default');
$capsule->setAsGlobal();
$capsule->bootEloquent();
$db = Capsule::connection('default');

if (!App\Services\ChecadorE2EIsolation::currentConnectionVerified()) {
    throw new RuntimeException('isolated MariaDB attestation failed');
}
$version = (string) $db->selectOne('SELECT VERSION() AS version')->version;
if (!str_starts_with($version, '10.11.19')) throw new RuntimeException('MariaDB 10.11.19 required; got ' . $version);
$phpVersion = PHP_VERSION;
foreach (['mysqli', 'pdo_mysql', 'pcntl'] as $extension) {
    if (!extension_loaded($extension)) throw new RuntimeException('missing PHP extension ' . $extension);
}
if ($phpVersion !== '8.3.37') throw new RuntimeException('PHP 8.3.37 required; got ' . $phpVersion);

$schema = Capsule::schema('default');
if (!$schema->hasColumn('tb_usuarios', 'nombre')) {
    $db->statement("ALTER TABLE tb_usuarios ADD COLUMN nombre VARCHAR(150) NOT NULL DEFAULT ''");
}
foreach ([
    'CREATE TABLE IF NOT EXISTS op_rh_puestos (id INT(11) NOT NULL, puesto VARCHAR(128) NOT NULL, status TINYINT(1) NOT NULL DEFAULT 1, PRIMARY KEY(id)) ENGINE=InnoDB',
    'CREATE TABLE IF NOT EXISTS tb_puestos (id INT(11) NOT NULL, tipo_puesto VARCHAR(128) NOT NULL, estatus TINYINT(1) NOT NULL DEFAULT 1, PRIMARY KEY(id)) ENGINE=InnoDB',
    'CREATE TABLE IF NOT EXISTS modulos_sub_dpto_operativo (id INT(11) NOT NULL AUTO_INCREMENT, id_modulo INT(11) NOT NULL, nombre VARCHAR(100) NOT NULL, clave VARCHAR(50) NOT NULL, ruta VARCHAR(255) NOT NULL DEFAULT \'\', icono VARCHAR(80) NULL, activo TINYINT(1) NOT NULL DEFAULT 1, PRIMARY KEY(id), KEY idx_cfg02a_sub_parent(id_modulo)) ENGINE=InnoDB',
    'CREATE TABLE IF NOT EXISTS modulos_sub_puestos_do (id INT(11) NOT NULL AUTO_INCREMENT, id_sub_modulo INT(11) NOT NULL, id_puesto INT(11) NOT NULL, PRIMARY KEY(id), KEY idx_cfg02a_sub_role(id_puesto,id_sub_modulo)) ENGINE=InnoDB',
    'CREATE TABLE IF NOT EXISTS modulos_sub_usuarios_do (id INT(11) NOT NULL AUTO_INCREMENT, id_sub_modulo INT(11) NOT NULL, id_usuario INT(11) NOT NULL, PRIMARY KEY(id), KEY idx_cfg02a_sub_user(id_usuario,id_sub_modulo)) ENGINE=InnoDB',
    'CREATE TABLE IF NOT EXISTS modulos_sub_usuarios_config_do (id INT(11) NOT NULL AUTO_INCREMENT, id_usuario INT(11) NOT NULL, id_modulo INT(11) NOT NULL, modo VARCHAR(20) NOT NULL, PRIMARY KEY(id), UNIQUE KEY uk_cfg02a_user_module(id_usuario,id_modulo)) ENGINE=InnoDB',
    'CREATE TABLE IF NOT EXISTS modulos (id INT(11) NOT NULL AUTO_INCREMENT, nombre VARCHAR(120) NOT NULL, clave VARCHAR(100) NOT NULL, ruta VARCHAR(255) NOT NULL DEFAULT \'\', icono VARCHAR(80) NULL, activo TINYINT(1) NOT NULL DEFAULT 1, PRIMARY KEY(id), UNIQUE KEY uk_cfg02a_module_key(clave)) ENGINE=InnoDB',
    'CREATE TABLE IF NOT EXISTS roles_modulos (id INT(11) NOT NULL AUTO_INCREMENT, modulo_id INT(11) NOT NULL, puesto_id INT(11) NOT NULL, leer TINYINT(1) NOT NULL DEFAULT 0, crear TINYINT(1) NOT NULL DEFAULT 0, editar TINYINT(1) NOT NULL DEFAULT 0, eliminar TINYINT(1) NOT NULL DEFAULT 0, descargar TINYINT(1) NOT NULL DEFAULT 0, PRIMARY KEY(id), UNIQUE KEY uk_cfg02a_role_module(puesto_id,modulo_id)) ENGINE=InnoDB',
    'CREATE TABLE IF NOT EXISTS usuarios_modulos (id INT(11) NOT NULL AUTO_INCREMENT, modulo_id INT(11) NOT NULL, usuario_id INT(11) NOT NULL, leer TINYINT(1) NOT NULL DEFAULT 0, crear TINYINT(1) NOT NULL DEFAULT 0, editar TINYINT(1) NOT NULL DEFAULT 0, eliminar TINYINT(1) NOT NULL DEFAULT 0, descargar TINYINT(1) NOT NULL DEFAULT 0, PRIMARY KEY(id), UNIQUE KEY uk_cfg02a_user_module(usuario_id,modulo_id)) ENGINE=InnoDB',
] as $ddl) $db->statement($ddl);

if (!$schema->hasColumn('op_rh_v2_permission_grants', 'valid_from_utc')) {
    $db->statement('ALTER TABLE op_rh_v2_permission_grants ADD COLUMN valid_from_utc DATETIME(6) NULL');
}
if (!$schema->hasColumn('op_rh_v2_permission_grants', 'valid_until_utc')) {
    $db->statement('ALTER TABLE op_rh_v2_permission_grants ADD COLUMN valid_until_utc DATETIME(6) NULL');
}
if (!$schema->hasColumn('op_rh_v2_m11_configuration_audit', 'permission_change_json')) {
    $db->statement('ALTER TABLE op_rh_v2_m11_configuration_audit ADD COLUMN permission_change_json JSON NULL');
}

$localityId = (int) ($db->table('op_rh_localidades')->where('numlista', 880001)->value('id') ?? 0);
if ($localityId < 1) {
    $localityId = (int) $db->table('op_rh_localidades')->insertGetId([
        'numlista' => 880001, 'localidad' => 'CONFIG-02A Fixture', 'recuperacion_vapores' => '0',
    ]);
}
$db->table('tb_estaciones')->updateOrInsert(['id' => 880001], [
    'numlista' => 880001, 'nombre' => 'CONFIG-02A Fixture', 'estatus' => 0,
]);
$zoneTable = 'op_rh_v2_localidades_zonas_horarias';
$db->table($zoneTable)->updateOrInsert(
    ['id_localidad' => $localityId, 'valido_desde' => '2020-01-01'],
    ['timezone_iana' => 'America/Mexico_City']
);

$ids = [
    'administrator' => 991100, 'creator' => 991101, 'configurator' => 991102,
    'approver' => 991103, 'without_configure' => 991104, 'read_only' => 991105,
    'out_of_scope' => 991106, 'director_admin' => 991107,
    'assistant' => 991108,
    'grant_user' => 991120, 'deny_user' => 991121, 'future_user' => 991122,
    'expired_user' => 991123, 'revoke_user' => 991124, 'rollback_user' => 991125,
    'history_user' => 991126, 'legacy_user' => 991127,
    'systems_admin' => 991130, 'systems_read_only' => 991131,
];
$users = [
    [$ids['administrator'], 13, 'AUTH capability administrator'],
    [$ids['creator'], 6, 'M06 creator'], [$ids['configurator'], 13, 'M06 configurator'],
    [$ids['assistant'], 7, 'M06 Asistente Administrativo'],
    [$ids['approver'], 13, 'M06 approver'], [$ids['without_configure'], 13, 'No configure grant'],
    [$ids['read_only'], 9, 'Read only administrator'], [$ids['out_of_scope'], 9, 'Out of scope administrator'],
    [$ids['director_admin'], 13, 'Director capability administrator'],
    [$ids['grant_user'], 6, 'Grant fixture user'], [$ids['deny_user'], 6, 'Denied fixture user'],
    [$ids['future_user'], 6, 'Future fixture user'], [$ids['expired_user'], 6, 'Expired fixture user'],
    [$ids['revoke_user'], 6, 'Revocation fixture user'], [$ids['rollback_user'], 6, 'Rollback fixture user'],
    [$ids['history_user'], 6, 'Historical fixture user'], [$ids['legacy_user'], 6, 'Legacy capability fixture user'],
    [$ids['systems_admin'], 25, 'Systems capability administrator'],
    [$ids['systems_read_only'], 25, 'Systems capability read-only user'],
];
foreach ([6, 7, 9, 13] as $positionId) {
    $db->table('op_rh_puestos')->updateOrInsert(['id' => $positionId], ['puesto' => 'CONFIG-02A position ' . $positionId, 'status' => 1]);
    $db->table('tb_puestos')->updateOrInsert(['id' => $positionId], ['tipo_puesto' => 'CONFIG-02A position ' . $positionId, 'estatus' => 0]);
    if ($positionId !== 7) {
        $db->table('tb_multiestacion_puesto')->insert([
            'id_puesto' => $positionId, 'estaciones' => '[1,2,880001]', 'activo' => 1,
        ]);
    }
}
$db->table('tb_multiestacion_puesto')->where('id_puesto', 7)->delete();
$db->table('tb_puestos')->updateOrInsert(['id' => 25], [
    'tipo_puesto' => 'CONFIG-02A Systems fixture', 'estatus' => 0,
]);
foreach ($users as [$id, $position, $name]) {
    $db->table('tb_usuarios')->updateOrInsert(['id' => $id], [
        'usuario' => 'cfg02a-' . $id, 'nombre' => $name,
        'id_gas' => in_array($id, [$ids['creator'], $ids['assistant']], true) ? 880001 : 1,
        'id_puesto' => $position, 'estatus' => 0,
    ]);
}

// G18 protects a representative existing grant across the full E2E flow.
// Seed it in this disposable fixture: the shared baseline migration does not
// seed grant 25 (or any grants), and grant IDs are not a stable test contract.
$g18ProtectedIdentity = [
    'permission_key' => 'checador.admin_pin.emitir',
    'principal_type' => 'USER',
    'principal_id' => $ids['history_user'],
];
$db->table('op_rh_v2_permission_grants')->insert($g18ProtectedIdentity + [
    'granted' => 1,
    'active' => 1,
    'reason' => 'Synthetic G18 baseline grant',
    'source_task' => 'CONFIG04D_FIX02_G18_FIXTURE',
    'updated_by_user_id' => $ids['administrator'],
    'created_at_utc' => $db->raw('UTC_TIMESTAMP()'),
    'updated_at_utc' => $db->raw('UTC_TIMESTAMP()'),
]);
$g18ProtectedRowBefore = $db->table('op_rh_v2_permission_grants')->where($g18ProtectedIdentity)->first();
$g18ProtectedBefore = $g18ProtectedRowBefore === null
    ? null
    : hash('sha256', json_encode((array) $g18ProtectedRowBefore, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

$db->table('tb_multiestacion_usuario')->insert([
    'id_usuario' => $ids['out_of_scope'], 'estaciones' => '[1,2]', 'activo' => 1,
]);

$module = $db->table('modulos_dpto_operativo')->where('clave', 'recursos-humanos')->first();
if ($module === null) {
    $parentId = (int) $db->table('modulos_dpto_operativo')->insertGetId([
        'nombre' => 'Recursos Humanos', 'clave' => 'recursos-humanos', 'activo' => 1,
    ]);
} else {
    $parentId = (int) $module->id;
    $db->table('modulos_dpto_operativo')->where('id', $parentId)->update(['activo' => 1]);
}
$submodule = $db->table('modulos_sub_dpto_operativo')->where('id_modulo', $parentId)->where('clave', 'checador')->first();
if ($submodule === null) {
    $submoduleId = (int) $db->table('modulos_sub_dpto_operativo')->insertGetId([
        'id_modulo' => $parentId, 'nombre' => 'Checador', 'clave' => 'checador', 'ruta' => '/checador', 'activo' => 1,
    ]);
} else {
    $submoduleId = (int) $submodule->id;
    $db->table('modulos_sub_dpto_operativo')->where('id', $submoduleId)->update(['activo' => 1]);
}
foreach ([6, 7, 9, 13] as $positionId) {
    $manager = $positionId === 9 || $positionId === 13;
    $db->table('modulos_puestos_do')->updateOrInsert(
        ['id_modulo' => $parentId, 'id_puesto' => $positionId],
        ['leer' => 1, 'crear' => 0, 'editar' => $manager ? 1 : 0, 'eliminar' => 0, 'descargar' => 0]
    );
    if ($positionId !== 7) {
        $db->table('modulos_sub_puestos_do')->updateOrInsert(
            ['id_sub_modulo' => $submoduleId, 'id_puesto' => $positionId], []
        );
    }
}
$db->table('modulos_usuarios_do')->updateOrInsert(
    ['id_modulo' => $parentId, 'id_usuario' => $ids['read_only']],
    ['leer' => 1, 'crear' => 0, 'editar' => 0, 'eliminar' => 0, 'descargar' => 0]
);
$db->table('modulos_sub_usuarios_do')->updateOrInsert(
    ['id_sub_modulo' => $submoduleId, 'id_usuario' => $ids['read_only']], []
);
$db->table('tb_modulos_config')->updateOrInsert(['modulo_key' => 'checador'], [
    'tipo' => 'stations_only', 'estaciones_soportadas' => '[1,2,880001]',
    'tipo_departamento' => 'puestos', 'allow_all' => 0, 'activo' => 1,
]);
foreach ([[1, 1], [2, 2]] as [$stationId, $numlista]) {
    $db->table('tb_estaciones')->updateOrInsert(['id' => $stationId], [
        'numlista' => $numlista, 'nombre' => 'CONFIG-02A comparison ' . $stationId, 'estatus' => 0,
    ]);
    $db->table('op_rh_localidades')->updateOrInsert(['id' => $stationId], [
        'numlista' => $numlista, 'localidad' => 'CONFIG-02A comparison ' . $stationId,
    ]);
}
$db->table('tb_estaciones')->where('id', 880001)->update(['estatus' => 0]);
$systemsModuleId = $db->table('modulos')->where('clave', ChecadorPermissionGrantAdminService::SYSTEMS_PERMISSION_KEY)->value('id');
if ($systemsModuleId === null) {
    $systemsModuleId = $db->table('modulos')->insertGetId([
        'nombre' => 'Administración de capacidades del Checador',
        'clave' => ChecadorPermissionGrantAdminService::SYSTEMS_PERMISSION_KEY,
        'ruta' => '/configuracion/checador/permisos-capacidades',
        'icono' => 'ti ti-shield-lock', 'activo' => 1,
    ]);
}
$systemsModuleId = (int) $systemsModuleId;
$db->table('roles_modulos')->updateOrInsert([
    'modulo_id' => $systemsModuleId, 'puesto_id' => 25,
], ['leer' => 1, 'editar' => 1, 'crear' => 0, 'eliminar' => 0, 'descargar' => 0]);
$db->table('usuarios_modulos')->updateOrInsert([
    'modulo_id' => $systemsModuleId, 'usuario_id' => $ids['systems_read_only'],
], ['leer' => 1, 'editar' => 0, 'crear' => 0, 'eliminar' => 0, 'descargar' => 0]);

$capabilities = [
    'checador.incidencias.crear', 'checador.incidencias.corregir',
    'checador.incidencias.autorizar', 'checador.incidencias.rechazar',
    'checador.incidencias.revocar', 'checador.incidencias.configurar',
];
$fromNow = static fn(DateTimeImmutable $at): string => $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
$isoSql = static fn(string $value): string => (new DateTimeImmutable($value, new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$windowStart = $fromNow($now->modify('-5 minutes'));
$windowEnd = $fromNow($now->modify('+2 days'));
$loginAs = static function (int $userId): void {
    $_SESSION = ['usuario' => ['id' => $userId]];
    Session::set('usuario', ['id' => $userId]);
    Auth::forget();
};
$asserts = 0;
$failures = [];
$assert = static function (bool $condition, string $name) use (&$asserts, &$failures): void {
    $asserts++;
    echo ($condition ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
    if (!$condition) $failures[] = $name;
};
$expectPass = static function (array $result, string $name) use ($assert): void {
    $passed = !empty($result['ok']) && ($result['code'] ?? '') === 'saved';
    $assert($passed, $name . ($passed ? '' : ' [' . (string) ($result['code'] ?? 'missing_code') . ']'));
};
$grantItem = static function (ChecadorPermissionGrantAdminService $service, int $actor, string $type, int $target, string $key): array {
    $panel = $type === 'USER' ? $service->userPanel($actor, $target) : $service->positionPanel($actor, $target);
    foreach ($panel['items'] ?? [] as $item) if (($item['key'] ?? '') === $key) return $item;
    throw new RuntimeException('grant item unavailable: ' . $type . ':' . $target . ':' . $key);
};
$update = static function (
    ChecadorPermissionGrantAdminService $service,
    int $actor,
    string $type,
    int $target,
    string $key,
    string $decision,
    string $reason,
    string $from,
    ?string $until,
    string $validityMode = 'temporary',
    string $authorizationContext = ChecadorPermissionGrantAdminService::CONTEXT_OPERATIONAL
) use ($grantItem): array {
    $panel = $type === 'USER'
        ? $service->userPanel($actor, $target, $authorizationContext)
        : $service->positionPanel($actor, $target, $authorizationContext);
    $item = null;
    foreach ($panel['items'] ?? [] as $candidate) if (($candidate['key'] ?? '') === $key) { $item = $candidate; break; }
    if (!is_array($item)) throw new RuntimeException('grant item unavailable in context: ' . $authorizationContext);
    return $service->update(
        $actor, $type, $target, $key, $decision, $reason, (string) $item['expected_state'],
        $from, $until, $validityMode, $authorizationContext
    );
};
$service = new ChecadorPermissionGrantAdminService();
$loginAs($ids['administrator']);
$managerAccess = $service->actorAccess($ids['administrator']);
$assert(!empty($managerAccess['can_write']), 'bootstrap administrator is active, has institutional RH edit, Checador access, and complete locality scope without an AUTH grant');

$loginAs($ids['assistant']);
$assistantWithoutSubmodule = ChecadorAccessService::authorize($localityId);
$assert(empty($assistantWithoutSubmodule['allowed']) && ($assistantWithoutSubmodule['reason'] ?? '') === 'submodule_denied',
    'position 7 with no tb_multiestacion_puesto row remains blocked when its explicit Checador submodule ACL is absent');
$db->table('modulos_sub_puestos_do')->insert(['id_sub_modulo' => $submoduleId, 'id_puesto' => 7]);
$assistantScopedAccess = ChecadorAccessService::authorize($localityId);
$assistantScopedIds = array_values(array_unique(array_map(
    static fn(array $workplace): int => (int) ($workplace['id'] ?? 0),
    $assistantScopedAccess['workplaces'] ?? []
)));
$assert(!empty($assistantScopedAccess['allowed']) && $assistantScopedIds === [$localityId]
    && array_column($assistantScopedAccess['station_workplaces'] ?? [], 'id') === [$localityId],
    'position 7 without multi-station configuration is restricted to the single supported id_gas locality after explicit ACL');
$loginAs($ids['administrator']);

$catalogPanel = $service->userPanel($ids['administrator'], $ids['grant_user']);
$assert(!empty($catalogPanel['grant_ready']) && !empty($catalogPanel['audit_ready']) && !empty($catalogPanel['validity_ready']),
    'AUTH write preflight accepts the existing grant/audit schema and exact DATETIME(6) validity columns');
$catalogKeys = array_column($catalogPanel['items'] ?? [], 'key');
$assert(count(array_intersect($capabilities, $catalogKeys)) === 6, 'G01 all six AUTH capabilities appear in the existing catalog');
$m06ReadKey = ChecadorV2PermissionService::INCIDENCE_READ;
$position7Panel = $service->positionPanel($ids['administrator'], 7);
$position7Items = [];
foreach ($position7Panel['items'] ?? [] as $item) $position7Items[$item['key']] = $item;
$assert(in_array($m06ReadKey, $catalogKeys, true)
    && !empty($position7Items[$m06ReadKey]['applicable'])
    && !empty($position7Items['checador.incidencias.crear']['applicable'])
    && !empty($position7Items['checador.incidencias.corregir']['applicable'])
    && empty($position7Items['checador.incidencias.autorizar']['applicable'])
    && empty($position7Items['checador.incidencias.rechazar']['applicable'])
    && empty($position7Items['checador.incidencias.revocar']['applicable'])
    && empty($position7Items['checador.incidencias.configurar']['applicable'])
    && empty($position7Items['checador.configuracion.incidencias_autorizacion.editar']['applicable'])
    && empty($position7Items['checador-v2-dispositivos.leer']['applicable']),
    'CONFIG-04D position 7 is eligible for read/create/correct only, without automatic grants or administrative/device capabilities');
$legacyKeys = ['checador-v2-dispositivos.leer','checador.dispositivos.vincular','checador.dispositivos.biometria.administrar','checador.admin_pin.emitir','checador.admin_pin.revocar'];
$assert(count(array_intersect($legacyKeys, $catalogKeys)) === 5, 'G02 all five existing device and PIN capabilities remain available');

$incidenceAuthorizationKey = 'checador.configuracion.incidencias_autorizacion.editar';
$directorAuthorizationItem = $grantItem($service, $ids['administrator'], 'USER', $ids['configurator'], $incidenceAuthorizationKey);
$encargadoAuthorizationItem = $grantItem($service, $ids['administrator'], 'USER', $ids['creator'], $incidenceAuthorizationKey);
$assert(in_array($incidenceAuthorizationKey, $catalogKeys, true)
    && $directorAuthorizationItem['label'] === 'Configurar autorización de incidencias'
    && $directorAuthorizationItem['applicable'] && $directorAuthorizationItem['auth_capability']
    && !$directorAuthorizationItem['direct_exists'] && !$encargadoAuthorizationItem['applicable'],
    'M11 authorization-rule grant is catalogued for Direction only and is not assigned automatically');
$m11NoWindow = $service->update(
    $ids['administrator'], 'USER', $ids['configurator'], $incidenceAuthorizationKey,
    'allow', 'Habilitar política M11', (string) $directorAuthorizationItem['expected_state']
);
$m11WrongRole = $update(
    $service, $ids['administrator'], 'USER', $ids['creator'], $incidenceAuthorizationKey,
    'allow', 'Intento de habilitar Encargado', $windowStart, $windowEnd
);
$assert(($m11NoWindow['code'] ?? '') === 'invalid_validity'
    && ($m11WrongRole['code'] ?? '') === 'capability_not_applicable'
    && !(bool) $db->table('op_rh_v2_permission_grants')->where('permission_key', $incidenceAuthorizationKey)->exists(),
    'M11 grant rejects missing validity and Encargado targets without writing');
$selfM11User = $service->update(
    $ids['administrator'], 'USER', $ids['administrator'], $incidenceAuthorizationKey,
    'allow', 'Intento de autoescalamiento', str_repeat('0', 64), $windowStart, $windowEnd
);
$selfM11Position = $service->update(
    $ids['administrator'], 'POSITION', 13, $incidenceAuthorizationKey,
    'allow', 'Intento de autoescalamiento indirecto', str_repeat('0', 64), $windowStart, $windowEnd
);
$assert(($selfM11User['code'] ?? '') === 'principal_out_of_scope'
    && ($selfM11Position['code'] ?? '') === 'principal_out_of_scope'
    && !(bool) $db->table('op_rh_v2_permission_grants')->where('permission_key', $incidenceAuthorizationKey)->exists(),
    'M11 grant prevents direct and position-mediated self-escalation');
$m11AuditBefore = (int) $db->table('op_rh_v2_m11_configuration_audit')
    ->where('entity_type', 'CHECADOR_PERMISSION')->count();
$m11Grant = $update(
    $service, $ids['administrator'], 'USER', $ids['configurator'], $incidenceAuthorizationKey,
    'allow', 'Habilitar edición de política M11', $windowStart, $windowEnd
);
$expectPass($m11Grant, 'M11 grant can be assigned to a third-party Dirección user through the existing audited flow');
$m11GrantRow = $db->table('op_rh_v2_permission_grants')->where('permission_key', $incidenceAuthorizationKey)
    ->where('principal_type', 'USER')->where('principal_id', $ids['configurator'])->first();
$m11Effective = ChecadorV2PermissionService::resolveEffectiveGrantAt(
    $ids['configurator'], 13, $incidenceAuthorizationKey, new DateTimeImmutable('now', new DateTimeZone('UTC'))
);
$assert($m11GrantRow !== null && (int) $m11GrantRow->granted === 1 && (int) $m11GrantRow->active === 1
    && (int) $m11GrantRow->updated_by_user_id === $ids['administrator']
    && (string) $m11GrantRow->valid_from_utc === $isoSql($windowStart)
    && (string) $m11GrantRow->valid_until_utc === $isoSql($windowEnd)
    && !empty($m11Effective['allowed'])
    && (int) $db->table('op_rh_v2_m11_configuration_audit')->where('entity_type', 'CHECADOR_PERMISSION')->count() === $m11AuditBefore + 1,
    'M11 grant stores explicit UTC validity, administrator provenance, audit, and effective Direction access');

foreach ([6, 13] as $policyPositionId) {
    foreach ([ChecadorV2PermissionService::ATTENDANCE_POLICY_READ, ChecadorV2PermissionService::ATTENDANCE_POLICY_EDIT] as $basePolicyPermission) {
        $db->table('op_rh_v2_permission_grants')->updateOrInsert([
            'permission_key' => $basePolicyPermission, 'principal_type' => 'POSITION', 'principal_id' => $policyPositionId,
        ], [
            'granted' => 1, 'active' => 1, 'reason' => 'Fixture aislado para probar alcance de edición M11',
            'source_task' => 'CONFIG02C_FIXTURE', 'updated_by_user_id' => $ids['administrator'],
            'valid_from_utc' => $isoSql($windowStart), 'valid_until_utc' => $isoSql($windowEnd),
            'created_at_utc' => $db->raw('UTC_TIMESTAMP()'), 'updated_at_utc' => $db->raw('UTC_TIMESTAMP()'),
        ]);
    }
}
$db->table('op_rh_v2_permission_grants')->updateOrInsert([
    'permission_key' => $incidenceAuthorizationKey, 'principal_type' => 'POSITION', 'principal_id' => 6,
], [
    'granted' => 1, 'active' => 1, 'reason' => 'Grant adversarial de fixture para verificar Dirección',
    'source_task' => 'CONFIG02C_FIXTURE', 'updated_by_user_id' => $ids['administrator'],
    'valid_from_utc' => $isoSql($windowStart), 'valid_until_utc' => $isoSql($windowEnd),
    'created_at_utc' => $db->raw('UTC_TIMESTAMP()'), 'updated_at_utc' => $db->raw('UTC_TIMESTAMP()'),
]);
$loginAs($ids['configurator']);
$m11DirectionAccess = ChecadorAccessService::authorizeIncidenceAuthorizationRules($localityId);
$loginAs($ids['creator']);
$m11EncargadoAccess = ChecadorAccessService::authorizeIncidenceAuthorizationRules($localityId);
$assert(!empty($m11DirectionAccess['allowed']) && (int) ($m11DirectionAccess['position_id'] ?? 0) === 13
    && empty($m11EncargadoAccess['allowed'])
    && ($m11EncargadoAccess['reason'] ?? '') === 'direction_rules_permission_required',
    'M11 policy editor remains Dirección-only even if a fixture contains an explicit Encargado grant');
$loginAs($ids['administrator']);
$m11Revoke = $update(
    $service, $ids['administrator'], 'USER', $ids['configurator'], $incidenceAuthorizationKey,
    'revoke', 'Revocar habilitación M11', $windowStart, $windowEnd
);
$m11RevokedRow = $db->table('op_rh_v2_permission_grants')->where('permission_key', $incidenceAuthorizationKey)
    ->where('principal_type', 'USER')->where('principal_id', $ids['configurator'])->first();
$m11History = $service->auditHistory($ids['administrator'], 'USER', $ids['configurator']);
$m11RevokeEvent = $m11History['items'][0] ?? [];
$assert(!empty($m11Revoke['ok']) && $m11RevokedRow !== null && (int) $m11RevokedRow->active === 0
    && (int) $m11RevokedRow->granted === 0
    && ($m11RevokeEvent['permission_key'] ?? '') === $incidenceAuthorizationKey
    && ($m11RevokeEvent['action'] ?? '') === 'REVOKE'
    && (int) ($m11RevokeEvent['actor_id'] ?? 0) === $ids['administrator'],
    'M11 grant revocation is audited and removes the effective authorization');

$beforeAudits = (int) $db->table('op_rh_v2_m11_configuration_audit')->where('entity_type', 'CHECADOR_PERMISSION')->count();
$g03 = $update($service, $ids['administrator'], 'USER', $ids['grant_user'], $capabilities[0], 'allow', 'Permiso temporal para tercero', $windowStart, $windowEnd);
$expectPass($g03, 'G03 authorized institutional administrator grants a dated AUTH capability to a third party');
$grantRow = $db->table('op_rh_v2_permission_grants')->where('permission_key', $capabilities[0])->where('principal_type', 'USER')->where('principal_id', $ids['grant_user'])->first();
$assert($grantRow !== null && (int) $grantRow->updated_by_user_id === $ids['administrator']
    && (string) $grantRow->source_task !== '' && (string) $grantRow->valid_from_utc === $isoSql($windowStart)
    && (string) $grantRow->valid_until_utc === $isoSql($windowEnd), 'G03 readback preserves actor, provenance, and exclusive UTC validity');
$modifiedStart = $fromNow($now->modify('+3 hours'));
$modifiedEnd = $fromNow($now->modify('+5 hours'));
$g03Modify = $update($service, $ids['administrator'], 'USER', $ids['grant_user'], $capabilities[0], 'allow', 'Actualizar vigencia de tercero', $modifiedStart, $modifiedEnd);
$expectPass($g03Modify, 'G03 existing grant validity can be changed by an authorized administrator');
$modifiedRow = $db->table('op_rh_v2_permission_grants')->where('permission_key', $capabilities[0])
    ->where('principal_type', 'USER')->where('principal_id', $ids['grant_user'])->first();
$modifiedAudit = $service->auditHistory($ids['administrator'], 'USER', $ids['grant_user']);
$modifiedEvent = $modifiedAudit['items'][0] ?? [];
$assert($modifiedRow !== null && (string) $modifiedRow->valid_from_utc === $isoSql($modifiedStart)
    && (string) $modifiedRow->valid_until_utc === $isoSql($modifiedEnd)
    && ($modifiedEvent['before']['valid_from_utc'] ?? null) === $isoSql($windowStart)
    && ($modifiedEvent['after']['valid_until_utc'] ?? null) === $isoSql($modifiedEnd),
    'G03 validity modification records the exact prior and resulting windows');

$permanentStart = $fromNow($now->modify('-30 minutes'));
$permanentItem = $grantItem($service, $ids['administrator'], 'USER', $ids['grant_user'], $capabilities[0]);
$permanentGrant = $service->update(
    $ids['administrator'], 'USER', $ids['grant_user'], $capabilities[0], 'allow',
    'Permiso permanente aprobado', (string) $permanentItem['expected_state'], $permanentStart, null, 'permanent'
);
$permanentRow = $db->table('op_rh_v2_permission_grants')->where('permission_key', $capabilities[0])
    ->where('principal_type', 'USER')->where('principal_id', $ids['grant_user'])->first();
$permanentDecision = ChecadorV2PermissionService::resolveEffectiveGrantAt(
    $ids['grant_user'], 6, $capabilities[0], new DateTimeImmutable('now', new DateTimeZone('UTC'))
);
$permanentAudit = $service->auditHistory($ids['administrator'], 'USER', $ids['grant_user']);
$permanentEvent = $permanentAudit['items'][0] ?? [];
$assert(!empty($permanentGrant['ok']) && $permanentRow !== null
    && (string) $permanentRow->valid_from_utc === $isoSql($permanentStart) && $permanentRow->valid_until_utc === null
    && !empty($permanentDecision['allowed']) && ChecadorV2PermissionService::allows($ids['grant_user'], 6, $capabilities[0])
    && array_key_exists('valid_until_utc', $permanentEvent['after'] ?? [])
    && $permanentEvent['after']['valid_until_utc'] === null
    && ($permanentEvent['after']['valid_from_utc'] ?? null) === $isoSql($permanentStart),
    'G03 permanent grant stores NULL end, resolves as effective without expiry, and audits exact UTC validity');

// CONFIG-04D-FIX01: exercise the real isolated grant service for the read
// capability. The focused controller regression checks that its POST path
// routes this capability through the canonical validity payload.
$readCapabilityKey = ChecadorV2PermissionService::INCIDENCE_READ;
$readLocalStart = $now->modify('-30 minutes')->setTimezone(new DateTimeZone('America/Mexico_City'))->format('Y-m-d\\TH:i');
$readStartUtc = ChecadorController::grantLocalDateTimeToUtc($readLocalStart);
$readPanelItem = $grantItem($service, $ids['administrator'], 'USER', $ids['assistant'], $readCapabilityKey);
$loginAs($ids['administrator']);
$readPermanentGrant = $service->update(
    $ids['administrator'], 'USER', $ids['assistant'], $readCapabilityKey, 'allow',
    'Consulta M06 permanente aprobada', (string) $readPanelItem['expected_state'],
    $readStartUtc, null, 'permanent'
);
$readPermanentRow = $db->table('op_rh_v2_permission_grants')->where('permission_key', $readCapabilityKey)
    ->where('principal_type', 'USER')->where('principal_id', $ids['assistant'])->first();
$readPermanentHistory = $service->auditHistory($ids['administrator'], 'USER', $ids['assistant']);
$readPermanentEvent = $readPermanentHistory['items'][0] ?? [];
$readPermanentPassed = !empty($readPermanentGrant['ok']) && $readStartUtc !== null && $readPermanentRow !== null
    && (string) $readPermanentRow->valid_from_utc === $isoSql($readStartUtc)
    && $readPermanentRow->valid_until_utc === null
    && !empty(ChecadorV2PermissionService::resolveEffectiveGrantAt(
        $ids['assistant'], 7, $readCapabilityKey, new DateTimeImmutable('now', new DateTimeZone('UTC'))
    )['allowed'])
    && ($readPermanentEvent['reason'] ?? '') === 'Consulta M06 permanente aprobada'
    && ($readPermanentEvent['validity_mode'] ?? null) === 'permanent'
    && array_key_exists('valid_until_utc', $readPermanentEvent['after'] ?? [])
    && $readPermanentEvent['after']['valid_until_utc'] === null;
$assert($readPermanentPassed,
    'CONFIG-04D-FIX01 permanent Consultar incidencias persists, resolves, and audits a NULL end');
fwrite(STDERR, 'CONFIG-04D-FIX01_PERMANENT=' . ($readPermanentPassed ? 'PASS' : 'FAIL') . PHP_EOL);

$readTemporaryLocalStart = $now->modify('-10 minutes')->setTimezone(new DateTimeZone('America/Mexico_City'))->format('Y-m-d\\TH:i');
$readTemporaryLocalEnd = $now->modify('+2 days')->setTimezone(new DateTimeZone('America/Mexico_City'))->format('Y-m-d\\TH:i');
$readTemporaryStartUtc = ChecadorController::grantLocalDateTimeToUtc($readTemporaryLocalStart);
$readTemporaryEndUtc = ChecadorController::grantLocalDateTimeToUtc($readTemporaryLocalEnd);
$readPanelItem = $grantItem($service, $ids['administrator'], 'USER', $ids['assistant'], $readCapabilityKey);
$readTemporaryGrant = $service->update(
    $ids['administrator'], 'USER', $ids['assistant'], $readCapabilityKey, 'allow',
    'Consulta M06 temporal aprobada', (string) $readPanelItem['expected_state'],
    $readTemporaryStartUtc, $readTemporaryEndUtc, 'temporary'
);
$readTemporaryRow = $db->table('op_rh_v2_permission_grants')->where('permission_key', $readCapabilityKey)
    ->where('principal_type', 'USER')->where('principal_id', $ids['assistant'])->first();
$readTemporaryHistory = $service->auditHistory($ids['administrator'], 'USER', $ids['assistant']);
$readTemporaryEvent = $readTemporaryHistory['items'][0] ?? [];
$readTemporaryPassed = !empty($readTemporaryGrant['ok']) && $readTemporaryStartUtc !== null
    && $readTemporaryEndUtc !== null && $readTemporaryRow !== null
    && (string) $readTemporaryRow->valid_from_utc === $isoSql($readTemporaryStartUtc)
    && (string) $readTemporaryRow->valid_until_utc === $isoSql($readTemporaryEndUtc)
    && !empty(ChecadorV2PermissionService::resolveEffectiveGrantAt(
        $ids['assistant'], 7, $readCapabilityKey, new DateTimeImmutable('now', new DateTimeZone('UTC'))
    )['allowed'])
    && ($readTemporaryEvent['reason'] ?? '') === 'Consulta M06 temporal aprobada'
    && ($readTemporaryEvent['validity_mode'] ?? null) === 'temporary'
    && ($readTemporaryEvent['after']['valid_from_utc'] ?? null) === $isoSql($readTemporaryStartUtc)
    && ($readTemporaryEvent['after']['valid_until_utc'] ?? null) === $isoSql($readTemporaryEndUtc);
$assert($readTemporaryPassed,
    'CONFIG-04D-FIX01 temporary Consultar incidencias persists, resolves, and audits its exclusive end');
fwrite(STDERR, 'CONFIG-04D-FIX01_TEMPORARY=' . ($readTemporaryPassed ? 'PASS' : 'FAIL') . PHP_EOL);

$missingPermanentStart = $service->update(
    $ids['administrator'], 'USER', $ids['history_user'], $capabilities[0], 'allow',
    'Inicio permanente requerido', str_repeat('a', 64), null, null, 'permanent'
);
$missingTemporaryEnd = $service->update(
    $ids['administrator'], 'USER', $ids['history_user'], $capabilities[0], 'allow',
    'Termino temporal requerido', str_repeat('a', 64), $windowStart, null, 'temporary'
);
$assert(($missingPermanentStart['code'] ?? '') === 'invalid_validity'
    && ($missingTemporaryEnd['code'] ?? '') === 'invalid_validity'
    && !(bool) $db->table('op_rh_v2_permission_grants')->where('permission_key', $capabilities[0])
        ->where('principal_type', 'USER')->where('principal_id', $ids['history_user'])->exists(),
    'G03 permanent and temporary modes both require a start and temporary mode also requires an exclusive end');

$permanentRevokeItem = $grantItem($service, $ids['administrator'], 'USER', $ids['grant_user'], $capabilities[0]);
$permanentRevoke = $service->update(
    $ids['administrator'], 'USER', $ids['grant_user'], $capabilities[0], 'revoke',
    'Revocar permiso permanente', (string) $permanentRevokeItem['expected_state']
);
$afterPermanentRevoke = $db->table('op_rh_v2_permission_grants')->where('permission_key', $capabilities[0])
    ->where('principal_type', 'USER')->where('principal_id', $ids['grant_user'])->first();
$permanentRevokeHistory = $service->auditHistory($ids['administrator'], 'USER', $ids['grant_user']);
$permanentRevokeEvent = $permanentRevokeHistory['items'][0] ?? [];
$assert(!empty($permanentRevoke['ok']) && $afterPermanentRevoke !== null && (int) $afterPermanentRevoke->active === 0
    && $afterPermanentRevoke->valid_until_utc === null
    && ($permanentRevokeEvent['action'] ?? '') === 'REVOKE'
    && array_key_exists('valid_until_utc', $permanentRevokeEvent['after'] ?? [])
    && $permanentRevokeEvent['after']['valid_until_utc'] === null
    && ($permanentRevokeEvent['validity_mode'] ?? null) === 'unchanged',
    'G03 revocation requires no new dates, preserves NULL end, and records the before/after audit');

$readOnlyExpected = $grantItem($service, $ids['administrator'], 'USER', $ids['future_user'], $capabilities[0]);
$loginAs($ids['read_only']);
$g04Count = (int) $db->table('op_rh_v2_m11_configuration_audit')->where('entity_type', 'CHECADOR_PERMISSION')->count();
$g04 = $service->update($ids['read_only'], 'USER', $ids['future_user'], $capabilities[0], 'allow', 'Intento sin ACL de edición', (string) $readOnlyExpected['expected_state'], $windowStart, $windowEnd);
$assert(($g04['code'] ?? '') === 'administrator_permission_denied'
    && !(bool) $db->table('op_rh_v2_permission_grants')->where('permission_key', $capabilities[0])->where('principal_type', 'USER')->where('principal_id', $ids['future_user'])->exists()
    && (int) $db->table('op_rh_v2_m11_configuration_audit')->where('entity_type', 'CHECADOR_PERMISSION')->count() === $g04Count,
    'G04 actor without effective write authorization causes no grant or audit write');

$loginAs($ids['administrator']);
$selfUserDeny = [
    'permission_key' => $capabilities[0], 'principal_type' => 'USER', 'principal_id' => $ids['administrator'],
    'granted' => 0, 'active' => 1, 'reason' => 'CONFIG-02A self-denial fixture',
    'source_task' => 'CONFIG02A_SYNTHETIC_FIXTURE', 'updated_by_user_id' => $ids['administrator'],
    'created_at_utc' => $db->raw('UTC_TIMESTAMP()'), 'updated_at_utc' => $db->raw('UTC_TIMESTAMP()'),
    'valid_from_utc' => $isoSql($windowStart), 'valid_until_utc' => $isoSql($windowEnd),
];
$db->table('op_rh_v2_permission_grants')->updateOrInsert([
    'permission_key' => $capabilities[0], 'principal_type' => 'USER', 'principal_id' => $ids['administrator'],
], $selfUserDeny);
$selfUserBefore = hash('sha256', json_encode((array) $db->table('op_rh_v2_permission_grants')
    ->where('permission_key', $capabilities[0])->where('principal_type', 'USER')->where('principal_id', $ids['administrator'])->first(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
$g05 = $service->update($ids['administrator'], 'USER', $ids['administrator'], $capabilities[0], 'allow', 'Intento directo de autoescalación', str_repeat('0', 64), $windowStart, $windowEnd);
$g05Inherit = $service->update($ids['administrator'], 'USER', $ids['administrator'], $capabilities[0], 'inherit', 'Intento de quitar denegación propia', str_repeat('0', 64), $windowStart, $windowEnd);
$selfUserAfter = hash('sha256', json_encode((array) $db->table('op_rh_v2_permission_grants')
    ->where('permission_key', $capabilities[0])->where('principal_type', 'USER')->where('principal_id', $ids['administrator'])->first(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
$assert(($g05['code'] ?? '') === 'principal_out_of_scope' && ($g05Inherit['code'] ?? '') === 'principal_out_of_scope'
    && hash_equals($selfUserBefore, $selfUserAfter), 'G05 direct self-grant and removal of own denial are rejected without changing the row');
$selfPositionDeny = [
    'permission_key' => $capabilities[0], 'principal_type' => 'POSITION', 'principal_id' => 13,
    'granted' => 0, 'active' => 1, 'reason' => 'CONFIG-02A self-position-denial fixture',
    'source_task' => 'CONFIG02A_SYNTHETIC_FIXTURE', 'updated_by_user_id' => $ids['administrator'],
    'created_at_utc' => $db->raw('UTC_TIMESTAMP()'), 'updated_at_utc' => $db->raw('UTC_TIMESTAMP()'),
    'valid_from_utc' => $isoSql($windowStart), 'valid_until_utc' => $isoSql($windowEnd),
];
$db->table('op_rh_v2_permission_grants')->updateOrInsert([
    'permission_key' => $capabilities[0], 'principal_type' => 'POSITION', 'principal_id' => 13,
], $selfPositionDeny);
$beforeIndirect = ChecadorV2PermissionService::resolveEffectiveGrantAt($ids['director_admin'], 13, $capabilities[0], $now);
$loginAs($ids['director_admin']);
$selfPositionBefore = hash('sha256', json_encode((array) $db->table('op_rh_v2_permission_grants')
    ->where('permission_key', $capabilities[0])->where('principal_type', 'POSITION')->where('principal_id', 13)->first(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
$futureSelfFrom = $fromNow($now->modify('+3 hours'));
$futureSelfUntil = $fromNow($now->modify('+4 hours'));
$g06 = $service->update($ids['director_admin'], 'POSITION', 13, $capabilities[0], 'allow', 'Intento futuro sobre el propio puesto', str_repeat('0', 64), $futureSelfFrom, $futureSelfUntil);
$g06Revoke = $service->update($ids['director_admin'], 'POSITION', 13, $capabilities[0], 'revoke', 'Intento de quitar denegación del puesto propio', str_repeat('0', 64), $windowStart, $windowEnd);
$afterIndirect = ChecadorV2PermissionService::resolveEffectiveGrantAt($ids['director_admin'], 13, $capabilities[0], $now);
$selfPositionAfter = hash('sha256', json_encode((array) $db->table('op_rh_v2_permission_grants')
    ->where('permission_key', $capabilities[0])->where('principal_type', 'POSITION')->where('principal_id', 13)->first(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
$assert(($g06['code'] ?? '') === 'principal_out_of_scope' && ($g06Revoke['code'] ?? '') === 'principal_out_of_scope'
    && $beforeIndirect === $afterIndirect && hash_equals($selfPositionBefore, $selfPositionAfter),
    'G06 future position self-grant and removal of own-position denial are rejected without a state change');

$loginAs($ids['administrator']);
$g07Position = $update($service, $ids['administrator'], 'POSITION', 6, $capabilities[0], 'allow', 'Capacidad temporal para el puesto', $windowStart, $windowEnd);
$expectPass($g07Position, 'G07 fixture enables the position grant');
$g07Deny = $update($service, $ids['administrator'], 'USER', $ids['deny_user'], $capabilities[0], 'deny', 'Denegación individual expresa', $windowStart, $windowEnd);
$expectPass($g07Deny, 'G07 individual denial is saved');
$positionPermanentItem = $grantItem($service, $ids['administrator'], 'POSITION', 6, $capabilities[0]);
$positionPermanent = $service->update(
    $ids['administrator'], 'POSITION', 6, $capabilities[0], 'allow', 'Permiso permanente del puesto',
    (string) $positionPermanentItem['expected_state'], $windowStart, null, 'permanent'
);
$positionPermanentRow = $db->table('op_rh_v2_permission_grants')->where('permission_key', $capabilities[0])
    ->where('principal_type', 'POSITION')->where('principal_id', 6)->first();
$assert(!empty($positionPermanent['ok']) && $positionPermanentRow !== null
    && $positionPermanentRow->valid_until_utc === null,
    'G07 permanent grants can be assigned to an authorized position and persist a NULL end');
$denyResolution = ChecadorV2PermissionService::resolveEffectiveGrantAt($ids['deny_user'], 6, $capabilities[0], $now);
$assert(empty($denyResolution['allowed']) && ($denyResolution['reason'] ?? '') === 'grant_denied'
    && ($denyResolution['principal_type'] ?? '') === 'USER', 'G07 individual denial overrides the allowing position grant');
$permanentDenialItem = $grantItem($service, $ids['administrator'], 'USER', $ids['deny_user'], $capabilities[0]);
$permanentDenial = $service->update(
    $ids['administrator'], 'USER', $ids['deny_user'], $capabilities[0], 'deny',
    'Denegación individual permanente', (string) $permanentDenialItem['expected_state'], $windowStart, null, 'permanent'
);
$permanentDenialRow = $db->table('op_rh_v2_permission_grants')->where('permission_key', $capabilities[0])
    ->where('principal_type', 'USER')->where('principal_id', $ids['deny_user'])->first();
$denialStillEffective = ChecadorV2PermissionService::resolveEffectiveGrantAt(
    $ids['deny_user'], 6, $capabilities[0], new DateTimeImmutable('now', new DateTimeZone('UTC'))
);
$inheritPermanentDeny = $service->update(
    $ids['administrator'], 'USER', $ids['deny_user'], $capabilities[0], 'inherit',
    'Restaurar permiso del puesto', (string) $grantItem($service, $ids['administrator'], 'USER', $ids['deny_user'], $capabilities[0])['expected_state']
);
$inheritedAfterPermanentDeny = ChecadorV2PermissionService::resolveEffectiveGrantAt(
    $ids['deny_user'], 6, $capabilities[0], new DateTimeImmutable('now', new DateTimeZone('UTC'))
);
$assert(!empty($permanentDenial['ok']) && $permanentDenialRow !== null && $permanentDenialRow->valid_until_utc === null
    && ($denialStillEffective['reason'] ?? '') === 'grant_denied'
    && !empty($inheritPermanentDeny['ok']) && !empty($inheritedAfterPermanentDeny['allowed'])
    && ($inheritedAfterPermanentDeny['principal_type'] ?? '') === 'POSITION'
    && array_key_exists('valid_until_utc', $inheritedAfterPermanentDeny)
    && $inheritedAfterPermanentDeny['valid_until_utc'] === null,
    'G07 permanent individual denial prevails over position inheritance until explicitly removed');

$outOfScopeExpected = $grantItem($service, $ids['administrator'], 'USER', $ids['future_user'], $capabilities[0]);
$loginAs($ids['out_of_scope']);
$g08Count = (int) $db->table('op_rh_v2_m11_configuration_audit')->where('entity_type', 'CHECADOR_PERMISSION')->count();
$g08 = $service->update($ids['out_of_scope'], 'USER', $ids['future_user'], $capabilities[0], 'allow', 'Intento fuera de alcance global', (string) $outOfScopeExpected['expected_state'], $windowStart, $windowEnd);
$assert(($g08['code'] ?? '') === 'administrator_permission_denied'
    && (int) $db->table('op_rh_v2_m11_configuration_audit')->where('entity_type', 'CHECADOR_PERMISSION')->count() === $g08Count,
    'G08 administrator without complete locality scope is denied without writes');

$loginAs($ids['administrator']);
$futureFrom = $fromNow((new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+1 hour'));
$futureUntil = $fromNow((new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+2 hours'));
$g09 = $update($service, $ids['administrator'], 'USER', $ids['future_user'], $capabilities[0], 'allow', 'Autorización futura de prueba', $futureFrom, $futureUntil);
$expectPass($g09, 'G09 future-dated grant is persisted');
$beforeFuture = (new DateTimeImmutable($futureFrom, new DateTimeZone('UTC')))->modify('-1 microsecond');
$atFuture = new DateTimeImmutable($futureFrom, new DateTimeZone('UTC'));
$futureBeforeResolution = ChecadorV2PermissionService::resolveEffectiveGrantAt($ids['future_user'], 6, $capabilities[0], $beforeFuture);
$futureAtResolution = ChecadorV2PermissionService::resolveEffectiveGrantAt($ids['future_user'], 6, $capabilities[0], $atFuture);
$assert(empty($futureBeforeResolution['allowed']) && ($futureBeforeResolution['reason'] ?? '') === 'grant_not_yet_valid'
    && !ChecadorV2PermissionService::allows($ids['future_user'], 6, $capabilities[0])
    && !empty($futureAtResolution['allowed']), 'G09 grant is not effective before start and becomes effective at the inclusive start');

$expiredFrom = $fromNow((new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-2 hours'));
$expiredUntil = $fromNow((new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-1 hour'));
$g10 = $update($service, $ids['administrator'], 'USER', $ids['expired_user'], $capabilities[0], 'allow', 'Autorización vencida de prueba', $expiredFrom, $expiredUntil);
$expectPass($g10, 'G10 expired grant is persisted as historical interval');
$expiredResolution = ChecadorV2PermissionService::resolveEffectiveGrantAt($ids['expired_user'], 6, $capabilities[0], new DateTimeImmutable($expiredUntil, new DateTimeZone('UTC')));
$assert(empty($expiredResolution['allowed']) && ($expiredResolution['reason'] ?? '') === 'grant_expired'
    && !ChecadorV2PermissionService::allows($ids['expired_user'], 6, $capabilities[0]),
    'G10 exclusive end does not remain effective through the operational permission check');

$stateG11 = $grantItem($service, $ids['administrator'], 'USER', $ids['history_user'], $capabilities[0]);
$g11Count = (int) $db->table('op_rh_v2_m11_configuration_audit')->where('entity_type', 'CHECADOR_PERMISSION')->count();
$g11 = $service->update($ids['administrator'], 'USER', $ids['history_user'], $capabilities[0], 'allow', 'Intervalo invertido rechazado', (string) $stateG11['expected_state'], $windowEnd, $windowStart);
$assert(($g11['code'] ?? '') === 'invalid_validity'
    && !(bool) $db->table('op_rh_v2_permission_grants')->where('principal_type', 'USER')->where('principal_id', $ids['history_user'])->where('permission_key', $capabilities[0])->exists()
    && (int) $db->table('op_rh_v2_m11_configuration_audit')->where('entity_type', 'CHECADOR_PERMISSION')->count() === $g11Count,
    'G11 non-positive interval is rejected before any write');
$g12 = $service->update($ids['administrator'], 'USER', $ids['history_user'], $capabilities[0], 'allow', '', (string) $stateG11['expected_state'], $windowStart, $windowEnd);
$assert(($g12['code'] ?? '') === 'invalid_input', 'G12 empty reason is rejected');

$db->statement('ALTER TABLE op_rh_v2_permission_grants DROP COLUMN valid_until_utc');
$g13 = $service->update($ids['administrator'], 'USER', $ids['history_user'], $capabilities[0], 'allow', 'Rechazar esquema parcial', (string) $stateG11['expected_state'], $windowStart, $windowEnd);
$db->statement('ALTER TABLE op_rh_v2_permission_grants ADD COLUMN valid_until_utc DATETIME(6) NULL');
$assert(($g13['code'] ?? '') === 'grant_validity_unavailable'
    && !(bool) $db->table('op_rh_v2_permission_grants')->where('principal_type', 'USER')->where('principal_id', $ids['history_user'])->where('permission_key', $capabilities[0])->exists(),
    'G13 partial/missing validity schema fails closed');
$db->statement('ALTER TABLE op_rh_v2_permission_grants MODIFY valid_until_utc DATETIME(3) NULL');
$g13Precision = $service->update($ids['administrator'], 'USER', $ids['history_user'], $capabilities[0], 'allow', 'Rechazar precisión parcial', (string) $stateG11['expected_state'], $windowStart, $windowEnd);
$db->statement('ALTER TABLE op_rh_v2_permission_grants MODIFY valid_until_utc DATETIME(6) NULL');
$assert(($g13Precision['code'] ?? '') === 'grant_validity_unavailable'
    && !(bool) $db->table('op_rh_v2_permission_grants')->where('principal_type', 'USER')->where('principal_id', $ids['history_user'])->where('permission_key', $capabilities[0])->exists(),
    'G13 DATETIME precision other than six fractional digits fails closed');
$g14Allow = $update($service, $ids['administrator'], 'USER', $ids['revoke_user'], $capabilities[0], 'allow', 'Concesión previa que se revocará', $windowStart, $windowEnd);
$expectPass($g14Allow, 'G14 grant exists before revocation');
$g14Item = $grantItem($service, $ids['administrator'], 'USER', $ids['revoke_user'], $capabilities[0]);
$g14Revoke = $service->update($ids['administrator'], 'USER', $ids['revoke_user'], $capabilities[0], 'revoke', 'Revocación administrativa', (string) $g14Item['expected_state']);
$expectPass($g14Revoke, 'G14 revocation is persisted');
$revokedRow = $db->table('op_rh_v2_permission_grants')->where('permission_key', $capabilities[0])->where('principal_type', 'USER')->where('principal_id', $ids['revoke_user'])->first();
$revocationHistory = $service->auditHistory($ids['administrator'], 'USER', $ids['revoke_user']);
$revocationEvent = $revocationHistory['items'][0] ?? [];
$assert($revokedRow !== null && (int) $revokedRow->active === 0 && (int) $revokedRow->granted === 0
    && ($revocationEvent['action'] ?? '') === 'REVOKE'
    && (int) ($revocationEvent['before']['active'] ?? -1) === 1
    && (int) ($revocationEvent['after']['active'] ?? -1) === 0
    && ($revocationEvent['after']['valid_from_utc'] ?? null) === $isoSql($windowStart)
    && ($revocationEvent['after']['valid_until_utc'] ?? null) === $isoSql($windowEnd),
    'G14 revocation preserves exact before/after, actor, provenance, reason, and validity evidence');

$loginAs($ids['administrator']);
$csrfBefore = (int) $db->table('op_rh_v2_m11_configuration_audit')->where('entity_type', 'CHECADOR_PERMISSION')->count();
$_POST = ['_csrf_token' => 'invalid', 'permission_key' => $capabilities[0], 'decision' => 'allow', 'reason' => 'CSRF inválido'];
http_response_code(200);
ob_start();
(new ChecadorController())->updateUserCapabilityGrant((string) $ids['history_user']);
ob_end_clean();
$csrfStatus = http_response_code();
$_POST = [];
if ($csrfStatus !== 403) echo 'G15_DIAGNOSTIC status=' . $csrfStatus . PHP_EOL;
$assert($csrfStatus === 403
    && (int) $db->table('op_rh_v2_m11_configuration_audit')->where('entity_type', 'CHECADOR_PERMISSION')->count() === $csrfBefore
    && !(bool) $db->table('op_rh_v2_permission_grants')->where('permission_key', $capabilities[0])->where('principal_type', 'USER')->where('principal_id', $ids['history_user'])->exists(),
    'G15 invalid CSRF is rejected by the real controller before grant writes');

$trigger = 'cfg02a_fail_permission_audit';
$db->statement("CREATE TRIGGER `$trigger` BEFORE INSERT ON op_rh_v2_m11_configuration_audit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='CONFIG-02A forced audit failure'");
$g16AuditCount = (int) $db->table('op_rh_v2_m11_configuration_audit')->where('entity_type', 'CHECADOR_PERMISSION')->count();
$g16 = $update($service, $ids['administrator'], 'USER', $ids['rollback_user'], $capabilities[0], 'allow', 'Debe revertirse al fallar auditoría', $windowStart, $windowEnd);
$db->statement("DROP TRIGGER `$trigger`");
$assert(($g16['code'] ?? '') === 'permission_write_unavailable'
    && !(bool) $db->table('op_rh_v2_permission_grants')->where('permission_key', $capabilities[0])->where('principal_type', 'USER')->where('principal_id', $ids['rollback_user'])->exists()
    && (int) $db->table('op_rh_v2_m11_configuration_audit')->where('entity_type', 'CHECADOR_PERMISSION')->count() === $g16AuditCount,
    'G16 audit failure rolls back the grant mutation and leaves no audit event');

$historicInsert = [
    'permission_key' => $capabilities[0], 'principal_type' => 'USER', 'principal_id' => $ids['history_user'],
    'granted' => 1, 'active' => 1, 'reason' => 'Legacy AUTH historical row with NULL window',
    'source_task' => 'AUTH02_HISTORICAL_FIXTURE', 'updated_by_user_id' => $ids['administrator'],
    'created_at_utc' => $db->raw('UTC_TIMESTAMP()'), 'updated_at_utc' => $db->raw('UTC_TIMESTAMP()'),
    'valid_from_utc' => null, 'valid_until_utc' => null,
];
$db->table('op_rh_v2_permission_grants')->insert($historicInsert);
$historicBefore = hash('sha256', json_encode((array) $db->table('op_rh_v2_permission_grants')
    ->where('permission_key', $capabilities[0])->where('principal_type', 'USER')->where('principal_id', $ids['history_user'])->first(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
$historicItem = $grantItem($service, $ids['administrator'], 'USER', $ids['history_user'], $capabilities[0]);
$g17 = $service->update($ids['administrator'], 'USER', $ids['history_user'], $capabilities[0], 'deny', 'No modificar autorización histórica', (string) $historicItem['expected_state'], $windowStart, $windowEnd);
$historicAfter = hash('sha256', json_encode((array) $db->table('op_rh_v2_permission_grants')
    ->where('permission_key', $capabilities[0])->where('principal_type', 'USER')->where('principal_id', $ids['history_user'])->first(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
$assert(($g17['code'] ?? '') === 'historical_auth_grant_immutable' && hash_equals($historicBefore, $historicAfter), 'G17 NULL/NULL historical AUTH grant remains byte-for-byte unchanged');

$assert($g18ProtectedBefore !== null, 'G18 fixture provides a valid baseline grant identified by its natural key');

$pinKey = 'checador.admin_pin.emitir';
$db->table('op_rh_v2_permission_grants')->insert([
    'permission_key' => $pinKey, 'principal_type' => 'POSITION', 'principal_id' => 6, 'granted' => 1, 'active' => 1,
    'reason' => 'Legacy PIN role fixture', 'source_task' => 'LEGACY_FIXTURE', 'updated_by_user_id' => $ids['administrator'],
    'created_at_utc' => $db->raw('UTC_TIMESTAMP()'), 'updated_at_utc' => $db->raw('UTC_TIMESTAMP()'),
]);
$db->table('op_rh_v2_permission_grants')->insert([
    'permission_key' => $pinKey, 'principal_type' => 'USER', 'principal_id' => $ids['legacy_user'], 'granted' => 0, 'active' => 1,
    'reason' => 'Legacy explicit individual denial', 'source_task' => 'LEGACY_FIXTURE', 'updated_by_user_id' => $ids['administrator'],
    'created_at_utc' => $db->raw('UTC_TIMESTAMP()'), 'updated_at_utc' => $db->raw('UTC_TIMESTAMP()'),
]);
$legacyPanel = $service->userPanel($ids['administrator'], $ids['legacy_user']);
$pinItem = array_values(array_filter($legacyPanel['items'], static fn(array $item): bool => $item['key'] === $pinKey))[0];
$legacyEffectiveBefore = $pinItem['effective_state'] === 'Denegado' && $pinItem['effective_source'] === 'Individual';
$legacyAllow = $service->update($ids['administrator'], 'USER', $ids['legacy_user'], $pinKey, 'allow', 'Ajuste previo conservado', (string) $pinItem['expected_state']);
$pinAfterAllow = $service->userPanel($ids['administrator'], $ids['legacy_user']);
$pinItemAfterAllow = array_values(array_filter($pinAfterAllow['items'], static fn(array $item): bool => $item['key'] === $pinKey))[0];
$legacyDeny = $service->update($ids['administrator'], 'USER', $ids['legacy_user'], $pinKey, 'deny', 'Restaurar denegación previa', (string) $pinItemAfterAllow['expected_state']);
$pinAfterDeny = $service->userPanel($ids['administrator'], $ids['legacy_user']);
$pinItemAfterDeny = array_values(array_filter($pinAfterDeny['items'], static fn(array $item): bool => $item['key'] === $pinKey))[0];
$legacyInherit = $service->update($ids['administrator'], 'USER', $ids['legacy_user'], $pinKey, 'inherit', 'Regresar a herencia', (string) $pinItemAfterDeny['expected_state']);
$legacyAfterInheritance = $service->userPanel($ids['administrator'], $ids['legacy_user']);
$pinItemAfterInherit = array_values(array_filter($legacyAfterInheritance['items'], static fn(array $item): bool => $item['key'] === $pinKey))[0];
$assert($legacyEffectiveBefore && !empty($legacyAllow['ok']) && !empty($legacyDeny['ok']) && !empty($legacyInherit['ok'])
    && $pinItemAfterInherit['effective_source'] === 'Puesto' && $pinItemAfterInherit['effective_state'] === 'Permitido',
    'G19 device/PIN explicit deny, allow, deny, and inheritance retain their prior behavior');

// Complete six-key AUTH grant -> responsibility publication -> real Portal3 M06 write.
$loginAs($ids['administrator']);
$g20GrantResults = [];
$g20GrantResults[] = $update($service, $ids['administrator'], 'USER', $ids['creator'], $capabilities[0], 'allow', 'Crear incidencias para operador autorizado', $windowStart, null, 'permanent');
$g20GrantResults[] = $update($service, $ids['administrator'], 'POSITION', 6, $capabilities[1], 'allow', 'Corregir incidencias en puesto autorizado', $windowStart, $windowEnd);
$g20GrantResults[] = $update($service, $ids['administrator'], 'USER', $ids['configurator'], $capabilities[5], 'allow', 'Publicar responsabilidades autorizadas', $windowStart, $windowEnd);
$g20GrantResults[] = $update($service, $ids['administrator'], 'USER', $ids['approver'], $capabilities[2], 'allow', 'Autorizar responsabilidades asignadas', $windowStart, $windowEnd);
$g20GrantResults[] = $update($service, $ids['administrator'], 'USER', $ids['approver'], $capabilities[3], 'allow', 'Rechazar responsabilidades asignadas', $windowStart, $windowEnd);
$g20GrantResults[] = $update($service, $ids['administrator'], 'USER', $ids['approver'], $capabilities[4], 'allow', 'Revocar responsabilidades asignadas', $windowStart, $windowEnd);
$assert(count(array_filter($g20GrantResults, static fn(array $item): bool => !empty($item['ok']))) === 6,
    'G20 administrator grants the remaining AUTH capabilities to third-party role and user principals');
if (count(array_filter($g20GrantResults, static fn(array $item): bool => !empty($item['ok']))) !== 6) {
    echo 'G20_GRANT_DIAGNOSTIC ' . json_encode($g20GrantResults, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
}
$g20Effective = [];
foreach ([[$capabilities[0], 'USER', $ids['creator']], [$capabilities[1], 'POSITION', 6], [$capabilities[2], 'USER', $ids['approver']],
    [$capabilities[3], 'USER', $ids['approver']], [$capabilities[4], 'USER', $ids['approver']],
    [$capabilities[5], 'USER', $ids['configurator']]] as [$permission, $type, $principal]) {
    $row = $db->table('op_rh_v2_permission_grants')->where('permission_key', $permission)
        ->where('principal_type', $type)->where('principal_id', $principal)->first();
    $isPermanentCreation = $permission === $capabilities[0];
    $g20Effective[$permission] = $row !== null && (int) $row->active === 1 && (int) $row->granted === 1
        && $row->valid_from_utc !== null
        && ($isPermanentCreation ? $row->valid_until_utc === null : $row->valid_until_utc !== null);
}
$assert(count(array_filter($g20Effective)) === 6, 'G20 all six issued capabilities have active validity evidence, including one permanent NULL-end grant');
if (count(array_filter($g20Effective)) !== 6) echo 'G20_EFFECTIVE_DIAGNOSTIC ' . json_encode($g20Effective) . PHP_EOL;

$m06AdditionalGrants = [];
$m06AdditionalGrants[] = $update($service, $ids['administrator'], 'POSITION', 6, $m06ReadKey, 'allow', 'Lectura M06 para puesto autorizado', $windowStart, $windowEnd);
$m06AdditionalGrants[] = $update($service, $ids['administrator'], 'USER', $ids['approver'], $m06ReadKey, 'allow', 'Lectura M06 para Dirección', $windowStart, $windowEnd);
$m06AdditionalGrants[] = $update($service, $ids['administrator'], 'POSITION', 6, $capabilities[2], 'allow', 'Autorizar conforme a responsabilidades M06', $windowStart, $windowEnd);
$m06AdditionalGrants[] = $update($service, $ids['administrator'], 'POSITION', 6, $capabilities[3], 'allow', 'Rechazar conforme a responsabilidades M06', $windowStart, $windowEnd);
$m06AdditionalGrants[] = $update($service, $ids['administrator'], 'POSITION', 6, $capabilities[4], 'allow', 'Revocar conforme a responsabilidades M06', $windowStart, $windowEnd);
$m06AdditionalGrants[] = $update($service, $ids['administrator'], 'POSITION', 7, $m06ReadKey, 'allow', 'Consultar M06 para Asistente elegible', $windowStart, $windowEnd);
$m06AdditionalGrants[] = $update($service, $ids['administrator'], 'POSITION', 7, $capabilities[0], 'allow', 'Crear M06 para Asistente elegible', $windowStart, $windowEnd);
$m06AdditionalGrants[] = $update($service, $ids['administrator'], 'POSITION', 7, $capabilities[1], 'allow', 'Corregir M06 para Asistente elegible', $windowStart, $windowEnd);
$assert(count(array_filter($m06AdditionalGrants, static fn(array $item): bool => !empty($item['ok']))) === 8,
    'CONFIG-04D disposable administrator fixture grants role 6 lifecycle plus role 7 read/create/correct only through the existing audited grant service');

$loginAs($ids['creator']);
$m06Resolver = new ChecadorStationIncidenceResponsibilityResolver();
$legacyResolve = $m06Resolver->resolve('RESOLVE', $localityId, 'PERMISSION');
$legacyRole6Create = $m06Resolver->resolve('CREATE', $localityId, 'PERMISSION');
$legacyRole6Correct = $m06Resolver->resolve('CORRECT', $localityId, 'PERMISSION');
$legacyRole6Authorize = $m06Resolver->resolve('AUTHORIZE', $localityId, 'PERMISSION');
$assert(($legacyResolve['decision'] ?? '') === 'ALLOW'
    && ($legacyResolve['state'] ?? '') === 'LEGACY_NOT_MIGRATED'
    && ($legacyResolve['path'] ?? '') === 'LEGACY'
    && ($legacyResolve['legacy_reason'] ?? '') === 'authorized'
    && ($legacyRole6Create['decision'] ?? '') === 'ALLOW'
    && ($legacyRole6Correct['decision'] ?? '') === 'ALLOW'
    && ($legacyRole6Authorize['decision'] ?? '') === 'ALLOW',
    'CONFIG-04D production AUTH-02C fallback requires effective grant and scope for role-6 CREATE/CORRECT/AUTHORIZE and preserves V1.1 RESOLVE');
$loginAs($ids['assistant']);
$legacyRole7Create = $m06Resolver->resolve('CREATE', $localityId, 'PERMISSION');
$legacyRole7Correct = $m06Resolver->resolve('CORRECT', $localityId, 'PERMISSION');
$legacyRole7Authorize = $m06Resolver->resolve('AUTHORIZE', $localityId, 'PERMISSION');
$assert(($legacyRole7Create['decision'] ?? '') === 'ALLOW'
    && ($legacyRole7Correct['decision'] ?? '') === 'ALLOW'
    && ($legacyRole7Authorize['decision'] ?? '') === 'DENY'
    && ($legacyRole7Authorize['reason'] ?? '') === 'position_not_eligible_for_action',
    'CONFIG-04D AUTH-02C fallback grants no lifecycle action to position 7 and remains bounded to its explicit station ACL');
$loginAs($ids['approver']);
$legacyDirectionCreate = $m06Resolver->resolve('CREATE', $localityId, 'PERMISSION');
$legacyDirectionAuthorize = $m06Resolver->resolve('AUTHORIZE', $localityId, 'PERMISSION');
$assert(($legacyDirectionCreate['decision'] ?? '') === 'DENY'
    && ($legacyDirectionCreate['reason'] ?? '') === 'position_not_eligible_for_action'
    && ($legacyDirectionAuthorize['decision'] ?? '') === 'ALLOW',
    'CONFIG-04D AUTH-02C fallback keeps Dirección read/approval eligible while denying creation');

// Add a dedicated, isolated station, policy and worker for the actual M06 write.
$db->table('op_rh_personal')->insert([
    'id' => 880001, 'no_colaborador' => 880001, 'id_estacion' => 880001,
    'nombre_completo' => 'CONFIG-02A M06 fixture worker', 'estado' => 1,
]);
$db->table('op_rh_personal_localidad_version')->insert([
    'worker_id' => 880001, 'workplace_id' => $localityId, 'valid_from_utc' => '2020-01-01 00:00:00.000000',
    'valid_to_utc' => null, 'recorded_at_utc' => '2020-01-01 00:00:00.000000',
    'recorded_by' => null, 'reason' => 'CONFIG-02A disposable E2E fixture', 'supersedes_id' => null,
]);
$m11Rules = json_encode([
    'AUTHORIZED_LATENESS' => false, 'AUTHORIZED_EARLY_DEPARTURE' => false, 'VACATION' => true,
    'PERMISSION' => true, 'DISABILITY' => true, 'OFFICIAL_MISSION' => true,
], JSON_THROW_ON_ERROR);
$db->table('op_rh_v2_attendance_policy_versions')->insert([
    'workplace_id' => $localityId, 'policy_version' => 1, 'effective_from_local_date' => '2020-01-01',
    'timezone_id' => 'America/Mexico_City', 'retardo_tolerance_minutes' => 20,
    'possible_absence_threshold_minutes' => 60, 'incidence_deadline_days' => 30,
    'actor_portal_user_id' => $ids['administrator'], 'source' => 'TEST', 'idempotency_key' => 'cfg02a-m11-policy',
    'early_entry_allowed_minutes' => 10, 'duplicate_punch_window_minutes' => 5,
    'exit_priority_window_minutes' => 60, 'incidence_authorization_rules_json' => $m11Rules,
]);
$rules = [
    ['action' => 'CREATE', 'incidence_type' => '*', 'mode' => 'POSITION', 'position_ids' => [6, 7], 'user_ids' => []],
    ['action' => 'REVISE', 'incidence_type' => '*', 'mode' => 'POSITION', 'position_ids' => [6, 7], 'user_ids' => []],
    ['action' => 'APPROVE', 'incidence_type' => '*', 'mode' => 'POSITION', 'position_ids' => [6, 13], 'user_ids' => []],
    ['action' => 'REJECT', 'incidence_type' => '*', 'mode' => 'POSITION', 'position_ids' => [6, 13], 'user_ids' => []],
    ['action' => 'REVOKE', 'incidence_type' => '*', 'mode' => 'POSITION', 'position_ids' => [6, 13], 'user_ids' => []],
];
$publishAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+5 seconds');
$loginAs($ids['configurator']);
$publisher = new ChecadorStationIncidenceResponsibilityPublicationService();
$published = $publisher->publish(
    $localityId, $rules, $publishAt->format('Y-m-d\TH:i:s.u\Z'),
    'cfg02a-grant-e2e-' . bin2hex(random_bytes(8)), 'Publicación aislada con seis capacidades', 0
);
$assert(!empty($published['ok']) && (int) ($published['version'] ?? 0) === 1, 'G20 authorized configurator publishes the locality responsibility snapshot with real Portal3 service');
if (empty($published['ok'])) echo 'G20_PUBLISH_DIAGNOSTIC ' . json_encode($published, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
sleep(6);
$loginAs($ids['creator']);
$role6Read = ChecadorAccessService::authorizeIncidenceRead($localityId);
$role6Lifecycle = ChecadorAccessService::authorizeLifecycle($localityId, 'authorize');
$today = (new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City')))->format('Y-m-d');
$created = (new ChecadorAdministrativeIncidenceSqlService())->create(
    App\Models\Usuario::query()->findOrFail($ids['creator']), $localityId, 880001, 'PERMISSION', $today, $today,
    'Incidencia M06 autorizada desde grants temporales', null, 'cfg02a-m06-' . bin2hex(random_bytes(8))
);
$createdIncidence = $created['data']['incidence'] ?? [];
$createdRevision = $createdIncidence['revisions'][0] ?? [];
$assert(!empty($created['ok']) && (int) ($createdIncidence['worker_id'] ?? 0) === 880001
    && (int) ($createdIncidence['workplace_id'] ?? 0) === $localityId
    && (int) ($createdRevision['created_by_user_id'] ?? 0) === $ids['creator']
    && (string) ($createdRevision['status'] ?? '') === 'PENDING_APPROVAL'
    && (int) ($createdRevision['policy_id'] ?? 0) > 0,
    'G20 granted operator executes a real M06 incidence write with responsibility and policy provenance');
if (empty($created['ok'])) echo 'G20_CREATE_DIAGNOSTIC ' . json_encode($created, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;

$createdUuid = (string) ($createdIncidence['uuid_incidencia'] ?? '');
$m06Service = new ChecadorAdministrativeIncidenceSqlService();
$beforeSelfApproval = (int) $db->table('op_rh_v2_incidencias_revisiones')
    ->where('id_incidencia_maestro', (int) ($createdIncidence['id'] ?? 0))->count();
$selfApproval = $createdUuid === '' ? ['ok' => false, 'error' => 'fixture_uuid_missing'] : $m06Service->transition(
    App\Models\Usuario::query()->findOrFail($ids['creator']), $localityId, $createdUuid,
    'authorize', 1, null
);
$afterSelfApproval = (int) $db->table('op_rh_v2_incidencias_revisiones')
    ->where('id_incidencia_maestro', (int) ($createdIncidence['id'] ?? 0))->count();
$assert(!empty($role6Read['allowed']) && !empty($role6Lifecycle['allowed'])
    && empty($selfApproval['ok']) && ($selfApproval['error'] ?? '') === 'invalid_lifecycle_transition'
    && $beforeSelfApproval === 1 && $afterSelfApproval === 1,
    'CONFIG-04D Encargado has effective review capability but cannot approve their own request and no revision is written');
if (!empty($selfApproval['ok']) || $beforeSelfApproval !== $afterSelfApproval) {
    echo 'CONFIG04D_SELF_APPROVAL_DIAGNOSTIC ' . json_encode($selfApproval, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
}

$loginAs($ids['assistant']);
$assistantRead = ChecadorAccessService::authorizeIncidenceRead($localityId);
$assistantCreate = ChecadorAccessService::authorizeIncidenceCreate($localityId);
$assistantCorrect = ChecadorAccessService::authorizeIncidenceRevision($localityId);
$assistantApprove = ChecadorAccessService::authorizeLifecycle($localityId, 'authorize');
$assistantResolverApproval = (new ChecadorStationIncidenceResponsibilityResolver())->resolve('AUTHORIZE', $localityId, 'PERMISSION');
$assistantCreated = (new ChecadorAdministrativeIncidenceSqlService())->create(
    App\Models\Usuario::query()->findOrFail($ids['assistant']), $localityId, 880001, 'PERMISSION', $today, $today,
    'Solicitud creada por Asistente Administrativo', null, 'cfg02a-assistant-' . bin2hex(random_bytes(8))
);
$assistantIncidence = $assistantCreated['data']['incidence'] ?? [];
$assistantUuid = (string) ($assistantIncidence['uuid_incidencia'] ?? '');
$assistantCorrected = $assistantUuid === '' ? ['ok' => false, 'error' => 'fixture_uuid_missing'] : $m06Service->appendRevision(
    App\Models\Usuario::query()->findOrFail($ids['assistant']), $localityId, $assistantUuid, 1,
    'Corrección realizada por Asistente Administrativo'
);
$assistantAfterCorrection = $assistantCorrected['data']['incidence'] ?? [];
$assistantRevisionTwo = $assistantAfterCorrection['revisions'][1] ?? [];
$assert(!empty($assistantRead['allowed']) && !empty($assistantCreate['allowed']) && !empty($assistantCorrect['allowed'])
    && ($assistantCreate['workplaces'][0]['id'] ?? 0) === $localityId
    && !$assistantApprove['allowed'] && ($assistantApprove['reason'] ?? '') === 'direction_position_required'
    && ($assistantResolverApproval['decision'] ?? '') === 'DENY'
    && ($assistantResolverApproval['reason'] ?? '') === 'position_not_eligible_for_action'
    && !empty($assistantCreated['ok']) && !empty($assistantCorrected['ok'])
    && (int) ($assistantRevisionTwo['created_by_user_id'] ?? 0) === $ids['assistant']
    && (int) ($assistantAfterCorrection['current_revision'] ?? 0) === 2,
    'CONFIG-04D Asistente Administrativo has one-locality read/create/correct only; real M06 create/correction is traced and lifecycle approval is denied');
if (empty($assistantCreated['ok']) || empty($assistantCorrected['ok'])) {
    echo 'CONFIG04D_ASSISTANT_DIAGNOSTIC ' . json_encode([
        'create' => $assistantCreated, 'correct' => $assistantCorrected,
        'read' => $assistantRead, 'create_acl' => $assistantCreate, 'correct_acl' => $assistantCorrect,
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
}
$assistantSelfApproval = $assistantUuid === '' ? ['ok' => false] : $m06Service->transition(
    App\Models\Usuario::query()->findOrFail($ids['assistant']), $localityId, $assistantUuid,
    'authorize', 2, null
);
$rowsAfterAssistantSelfApproval = (int) $db->table('op_rh_v2_incidencias_revisiones')
    ->where('id_incidencia_maestro', (int) ($assistantAfterCorrection['id'] ?? 0))->count();
$assert(empty($assistantSelfApproval['ok'])
    && in_array(($assistantSelfApproval['error'] ?? ''), ['permission_denied', 'invalid_lifecycle_transition'], true)
    && $rowsAfterAssistantSelfApproval === 2,
    'CONFIG-04D Asistente cannot self-authorize an M06 request and negative lifecycle attempt creates no revision');

$loginAs($ids['creator']);
$encargadoAuthorized = $assistantUuid === '' ? ['ok' => false, 'error' => 'fixture_uuid_missing'] : $m06Service->transition(
    App\Models\Usuario::query()->findOrFail($ids['creator']), $localityId, $assistantUuid,
    'authorize', 2, null
);
$encargadoAuthorizationDetail = $assistantUuid === '' ? ['ok' => false] : $m06Service->detail(
    App\Models\Usuario::query()->findOrFail($ids['creator']), $localityId, $assistantUuid
);
$encargadoLatestRevision = $encargadoAuthorizationDetail['data']['revisions'][2] ?? [];
$assert(!empty($encargadoAuthorized['ok'])
    && (string) ($encargadoAuthorizationDetail['data']['current_status'] ?? '') === 'ACTIVE'
    && (int) ($encargadoLatestRevision['approved_by_user_id'] ?? 0) === $ids['creator']
    && (int) ($encargadoLatestRevision['created_by_user_id'] ?? 0) === $ids['creator'],
    'CONFIG-04D Encargado authorizes another user’s corrected request with actor and decision provenance');
if (empty($encargadoAuthorized['ok'])) echo 'CONFIG04D_ENCARGADO_APPROVAL_DIAGNOSTIC ' . json_encode($encargadoAuthorized) . PHP_EOL;

$loginAs($ids['approver']);
$directionRead = ChecadorAccessService::authorizeIncidenceRead($localityId);
$directionCreate = ChecadorAccessService::authorizeIncidenceCreate($localityId);
$directionResolverCreate = (new ChecadorStationIncidenceResponsibilityResolver())->resolve('CREATE', $localityId, 'PERMISSION');
$directionMastersBefore = (int) $db->table('op_rh_v2_incidencias_maestro')->count();
$directionWriterCreate = $m06Service->create(
    App\Models\Usuario::query()->findOrFail($ids['approver']), $localityId, 880001, 'PERMISSION', $today, $today,
    'La Dirección no debe crear incidencias', null, 'cfg02a-direction-create-denied-' . bin2hex(random_bytes(8))
);
$directionMastersAfter = (int) $db->table('op_rh_v2_incidencias_maestro')->count();
$assert(!empty($directionRead['allowed']) && empty($directionCreate['allowed'])
    && ($directionCreate['reason'] ?? '') === 'incidence_create_role_denied'
    && ($directionResolverCreate['decision'] ?? '') === 'DENY'
    && ($directionResolverCreate['reason'] ?? '') === 'position_not_eligible_for_action'
    && empty($directionWriterCreate['ok']) && ($directionWriterCreate['error'] ?? '') === 'permission_denied'
    && $directionMastersBefore === $directionMastersAfter,
    'CONFIG-04D Dirección may read M06 but an actual M06 create POST is denied by the resolver without a master write');

$loginAs($ids['without_configure']);
$beforeUnauthorizedPublish = (int) $db->table('op_rh_v2_m06_responsibility_versions')->where('id_localidad', $localityId)->count();
$unauthorizedPublish = $publisher->publish(
    $localityId, $rules, (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+1 minute')->format('Y-m-d\TH:i:s.u\Z'),
    'cfg02a-no-config-' . bin2hex(random_bytes(8)), 'No debe publicar sin capacidad', 1
);
$afterUnauthorizedPublish = (int) $db->table('op_rh_v2_m06_responsibility_versions')->where('id_localidad', $localityId)->count();
$assert(empty($unauthorizedPublish['ok']) && $beforeUnauthorizedPublish === 1 && $afterUnauthorizedPublish === 1,
    'G21 actor without effective configure capability cannot publish and produces no version write');

$g18ProtectedRowAfter = $db->table('op_rh_v2_permission_grants')->where($g18ProtectedIdentity)->first();
$g18ProtectedAfter = $g18ProtectedRowAfter === null
    ? null
    : hash('sha256', json_encode((array) $g18ProtectedRowAfter, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
$assert($g18ProtectedAfter !== null && hash_equals((string) $g18ProtectedBefore, $g18ProtectedAfter),
    'G18 pre-existing AUTH grant remains byte-for-byte unchanged when read back by its natural key');

$loginAs($ids['systems_admin']);
$systemsAccess = $service->actorAccess($ids['systems_admin'], ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS);
$systemsOperationalAccess = $service->actorAccess($ids['systems_admin']);
$systemsScopeIds = array_values(array_unique(array_map(static fn(array $item): int => (int) $item['id'], $systemsAccess['workplaces'] ?? [])));
sort($systemsScopeIds);
$expectedSystemsScopeIds = [1, 2, $localityId];
sort($expectedSystemsScopeIds);
$assert(!empty($systemsAccess['can_read']) && !empty($systemsAccess['can_write'])
    && empty($systemsOperationalAccess['can_read']) && $systemsScopeIds === $expectedSystemsScopeIds,
    'Systems explicit module ACL grants complete configured locality scope without operational RH/ACL access');
$loginAs($ids['without_configure']);
$systemsNoGrantAccess = $service->actorAccess($ids['without_configure'], ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS);
$assert(empty($systemsNoGrantAccess['can_read']) && empty($systemsNoGrantAccess['show_entry']),
    'Systems capability surface is denied and hidden when no explicit module grant exists');
$loginAs($ids['systems_read_only']);
$systemsReadOnly = $service->actorAccess($ids['systems_read_only'], ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS);
$assert(!empty($systemsReadOnly['can_read']) && empty($systemsReadOnly['can_write']),
    'Systems individual ACL override can restrict inherited administrative access to read-only');
$loginAs($ids['systems_admin']);
$systemsTarget = $service->userPanel(
    $ids['systems_admin'], $ids['grant_user'], ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS
);
$systemsInitialAuditCount = (int) $db->table('op_rh_v2_m11_configuration_audit')
    ->where('entity_type', 'CHECADOR_PERMISSION')->count();
$systemsGrant = $update(
    $service, $ids['systems_admin'], 'USER', $ids['grant_user'], 'checador-v2-dispositivos.leer',
    'allow', 'Consulta de lector por Sistemas', '', null, 'temporary', ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS
);
$systemsGrantRow = $db->table('op_rh_v2_permission_grants')->where('permission_key', 'checador-v2-dispositivos.leer')
    ->where('principal_type', 'USER')->where('principal_id', $ids['grant_user'])->first();
$systemsHistory = $service->auditHistory(
    $ids['systems_admin'], 'USER', $ids['grant_user'], ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS
);
$systemsAuditEvent = $systemsHistory['items'][0] ?? [];
$assert(!empty($systemsTarget['visible']) && !empty($systemsTarget['can_write'])
    && !empty($systemsGrant['ok']) && $systemsGrantRow !== null
    && (int) $systemsGrantRow->updated_by_user_id === $ids['systems_admin']
    && (int) $db->table('op_rh_v2_m11_configuration_audit')->where('entity_type', 'CHECADOR_PERMISSION')->count() === $systemsInitialAuditCount + 1
    && (int) ($systemsAuditEvent['actor_id'] ?? 0) === $ids['systems_admin'],
    'Systems uses existing grant persistence and append-only audit while recording the authenticated actor');
$systemsSelfUser = $service->update(
    $ids['systems_admin'], 'USER', $ids['systems_admin'], 'checador.admin_pin.emitir', 'allow',
    'Intento de autoasignación en Sistemas', str_repeat('0', 64), null, null, null,
    ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS
);
$systemsSelfPosition = $service->update(
    $ids['systems_admin'], 'POSITION', 25, 'checador.admin_pin.emitir', 'allow',
    'Intento de autoasignación indirecta en Sistemas', str_repeat('0', 64), null, null, null,
    ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS
);
$assert(($systemsSelfUser['code'] ?? '') === 'principal_out_of_scope'
    && ($systemsSelfPosition['code'] ?? '') === 'principal_out_of_scope'
    && !(bool) $db->table('op_rh_v2_permission_grants')->where('principal_type', 'USER')->where('principal_id', $ids['systems_admin'])->exists()
    && !(bool) $db->table('op_rh_v2_permission_grants')->where('principal_type', 'POSITION')->where('principal_id', 25)->exists(),
    'Systems direct and position-mediated self-escalation attempts are rejected without grant writes');
$assert(!(bool) $db->table('op_rh_v2_permission_grants')->where('principal_type', 'USER')->where('principal_id', $ids['systems_admin'])
    ->whereIn('permission_key', $capabilities)->exists()
    && !(bool) $db->table('op_rh_v2_permission_grants')->where('principal_type', 'POSITION')->where('principal_id', 25)
        ->whereIn('permission_key', $capabilities)->exists(),
    'Systems administration permission never creates or implies operational incidence permissions');
$systemsCsrfAuditBefore = (int) $db->table('op_rh_v2_m11_configuration_audit')->where('entity_type', 'CHECADOR_PERMISSION')->count();
$systemsCsrfGrantBefore = $db->table('op_rh_v2_permission_grants')->where('permission_key', 'checador-v2-dispositivos.leer')
    ->where('principal_type', 'USER')->where('principal_id', $ids['grant_user'])->first();
$_POST = ['_csrf_token' => 'invalid', 'permission_key' => 'checador-v2-dispositivos.leer', 'decision' => 'deny', 'reason' => 'CSRF inválido en Sistemas'];
http_response_code(200);
ob_start();
(new ChecadorController())->updateSystemsUserCapabilityGrant((string) $ids['grant_user']);
ob_end_clean();
$systemsCsrfStatus = http_response_code();
$_POST = [];
$systemsCsrfGrantAfter = $db->table('op_rh_v2_permission_grants')->where('permission_key', 'checador-v2-dispositivos.leer')
    ->where('principal_type', 'USER')->where('principal_id', $ids['grant_user'])->first();
$assert($systemsCsrfStatus === 403
    && (int) $db->table('op_rh_v2_m11_configuration_audit')->where('entity_type', 'CHECADOR_PERMISSION')->count() === $systemsCsrfAuditBefore
    && json_encode((array) $systemsCsrfGrantAfter, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        === json_encode((array) $systemsCsrfGrantBefore, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
    'Systems real controller rejects invalid CSRF before grant or audit writes');

echo 'RUNTIME PHP=' . $phpVersion . ' MARIADB=' . $version . ' LOCALITY=' . $localityId . PHP_EOL;
echo 'SUMMARY ' . ($asserts - count($failures)) . ' PASS / ' . count($failures) . ' FAIL (disposable MariaDB only)' . PHP_EOL;
exit($failures === [] ? 0 : 1);

