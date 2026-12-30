<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\ChecadorPermissionGrantAdminService;
use App\Controllers\ChecadorController;
use App\Core\Auth;
use App\Core\Session;
use Illuminate\Database\Capsule\Manager as Capsule;
use App\Services\ChecadorV2PermissionService;

$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $message) use (&$passes, &$fails): void {
    if ($condition) { echo "PASS {$message}\n"; $passes++; }
    else { echo "FAIL {$message}\n"; $fails++; }
};

$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'default');
$capsule->setAsGlobal();
$capsule->bootEloquent();
$schema = Capsule::connection('default')->getSchemaBuilder();

$schema->create('tb_usuarios', static function ($table): void {
    $table->increments('id'); $table->integer('id_gas')->nullable(); $table->integer('id_puesto');
    $table->string('nombre')->nullable(); $table->integer('estatus')->default(0);
});
$schema->create('tb_puestos', static function ($table): void {
    $table->increments('id'); $table->string('tipo_puesto')->nullable(); $table->integer('estatus')->default(0);
});
$schema->create('modulos', static function ($table): void {
    $table->increments('id'); $table->string('nombre'); $table->string('clave')->unique();
    $table->string('ruta')->nullable(); $table->string('icono')->nullable(); $table->integer('activo')->default(1);
});
$createSystemsModulePivot = static function ($table, string $principalColumn): void {
    $table->increments('id'); $table->integer('modulo_id'); $table->integer($principalColumn);
    foreach (['leer','crear','editar','eliminar','descargar'] as $field) $table->integer($field)->default(0);
};
$schema->create('roles_modulos', static fn($table) => $createSystemsModulePivot($table, 'puesto_id'));
$schema->create('usuarios_modulos', static fn($table) => $createSystemsModulePivot($table, 'usuario_id'));
$schema->create('modulos_dpto_operativo', static function ($table): void {
    $table->increments('id'); $table->string('nombre'); $table->string('clave'); $table->string('ruta')->nullable();
    $table->string('icono')->nullable(); $table->integer('activo')->default(1);
});
$createParentPivot = static function ($table, string $identity): void {
    $table->increments('id'); $table->integer('id_modulo'); $table->integer($identity);
    foreach (['leer','crear','editar','eliminar','descargar'] as $field) $table->integer($field)->default(0);
};
$schema->create('modulos_puestos_do', static fn($table) => $createParentPivot($table, 'id_puesto'));
$schema->create('modulos_usuarios_do', static fn($table) => $createParentPivot($table, 'id_usuario'));
$schema->create('modulos_sub_dpto_operativo', static function ($table): void {
    $table->increments('id'); $table->integer('id_modulo'); $table->string('nombre'); $table->string('clave');
    $table->string('ruta')->nullable(); $table->string('icono')->nullable(); $table->integer('activo')->default(1);
});
$schema->create('modulos_sub_puestos_do', static function ($table): void {
    $table->increments('id'); $table->integer('id_sub_modulo'); $table->integer('id_puesto');
});
$schema->create('modulos_sub_usuarios_do', static function ($table): void {
    $table->increments('id'); $table->integer('id_sub_modulo'); $table->integer('id_usuario');
});
$schema->create('tb_modulos_config', static function ($table): void {
    $table->increments('id'); $table->string('modulo_key'); $table->string('tipo');
    $table->text('estaciones_soportadas')->nullable(); $table->text('departamentos_soportados')->nullable();
    $table->string('tipo_departamento')->nullable(); $table->boolean('allow_all')->default(false);
    $table->string('placeholder')->nullable(); $table->boolean('activo')->default(true);
});
$schema->create('tb_estaciones', static function ($table): void {
    $table->integer('id')->primary(); $table->integer('numlista')->nullable(); $table->string('nombre')->nullable();
    $table->integer('estatus')->default(0);
});
$schema->create('op_rh_localidades', static function ($table): void {
    $table->integer('id')->primary(); $table->integer('numlista')->nullable(); $table->string('localidad')->nullable();
});
$schema->create('tb_multiestacion_puesto', static function ($table): void {
    $table->increments('id'); $table->integer('id_puesto'); $table->text('estaciones')->nullable();
    $table->text('departamentos_puestos')->nullable(); $table->text('departamentos_localidades')->nullable();
    $table->boolean('activo')->default(true);
});
$schema->create('tb_multiestacion_usuario', static function ($table): void {
    $table->increments('id'); $table->integer('id_usuario'); $table->text('estaciones')->nullable();
    $table->text('departamentos_puestos')->nullable(); $table->text('departamentos_localidades')->nullable();
    $table->boolean('activo')->default(true);
});
$schema->create('op_rh_v2_permission_grants', static function ($table): void {
    $table->increments('id'); $table->string('permission_key'); $table->string('principal_type'); $table->integer('principal_id');
    $table->integer('granted'); $table->integer('active'); $table->string('reason'); $table->string('source_task');
    $table->string('valid_from_utc')->nullable(); $table->string('valid_until_utc')->nullable();
    $table->integer('updated_by_user_id')->nullable(); $table->string('created_at_utc'); $table->string('updated_at_utc');
    $table->unique(['principal_id','permission_key','principal_type'], 'permission_grant_unique');
});
$createAudit = static function (bool $withChangeColumn) use ($schema): void {
    $schema->create('op_rh_v2_m11_configuration_audit', static function ($table) use ($withChangeColumn): void {
        $table->increments('id'); $table->integer('actor_portal_user_id'); $table->string('permission_key');
        $table->integer('workplace_id')->nullable(); $table->string('entity_type'); $table->integer('entity_id');
        $table->string('action');
        if ($withChangeColumn) $table->text('permission_change_json')->nullable();
        $table->string('created_at_utc');
    });
};
$createAudit(false);

$db = Capsule::connection('default');
$db->getPdo()->sqliteCreateFunction('DATABASE', static fn(): string => 'main');
$db->getPdo()->exec("ATTACH DATABASE ':memory:' AS INFORMATION_SCHEMA");
$db->statement('CREATE TABLE INFORMATION_SCHEMA.COLUMNS (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, COLUMN_NAME TEXT, DATA_TYPE TEXT, DATETIME_PRECISION INTEGER)');
$db->table('INFORMATION_SCHEMA.COLUMNS')->insert([
    ['TABLE_SCHEMA' => 'main', 'TABLE_NAME' => 'op_rh_v2_permission_grants', 'COLUMN_NAME' => 'valid_from_utc', 'DATA_TYPE' => 'datetime', 'DATETIME_PRECISION' => 6],
    ['TABLE_SCHEMA' => 'main', 'TABLE_NAME' => 'op_rh_v2_permission_grants', 'COLUMN_NAME' => 'valid_until_utc', 'DATA_TYPE' => 'datetime', 'DATETIME_PRECISION' => 6],
]);
$db->table('tb_puestos')->insert([
    ['id' => 6, 'tipo_puesto' => 'Encargado', 'estatus' => 0],
    ['id' => 7, 'tipo_puesto' => 'Asistente Administrativo', 'estatus' => 0],
    ['id' => 13, 'tipo_puesto' => 'Dirección de operaciones', 'estatus' => 0],
    ['id' => 25, 'tipo_puesto' => 'Departamento Sistemas', 'estatus' => 0],
    ['id' => 99, 'tipo_puesto' => 'Sistemas', 'estatus' => 0],
]);
$db->table('tb_usuarios')->insert([
    ['id' => 100, 'id_gas' => 101, 'id_puesto' => 13, 'nombre' => 'Administrador global', 'estatus' => 0],
    ['id' => 101, 'id_gas' => 101, 'id_puesto' => 13, 'nombre' => 'Solo lectura', 'estatus' => 0],
    ['id' => 102, 'id_gas' => 101, 'id_puesto' => 13, 'nombre' => 'Denegado individualmente', 'estatus' => 0],
    ['id' => 103, 'id_gas' => 101, 'id_puesto' => 6, 'nombre' => 'Encargado local', 'estatus' => 0],
    ['id' => 105, 'id_gas' => 101, 'id_puesto' => 13, 'nombre' => 'Sin opción de capacidades', 'estatus' => 0],
    ['id' => 106, 'id_gas' => 101, 'id_puesto' => 25, 'nombre' => 'Administrador de Sistemas', 'estatus' => 0],
    ['id' => 107, 'id_gas' => 101, 'id_puesto' => 25, 'nombre' => 'Consulta de Sistemas', 'estatus' => 0],
    ['id' => 108, 'id_gas' => 101, 'id_puesto' => 25, 'nombre' => 'Sistemas sin permiso Checador', 'estatus' => 0],
    ['id' => 200, 'id_gas' => 101, 'id_puesto' => 6, 'nombre' => 'Objetivo', 'estatus' => 0],
    ['id' => 201, 'id_gas' => 101, 'id_puesto' => 6, 'nombre' => 'Objetivo dos', 'estatus' => 0],
    ['id' => 202, 'id_gas' => 101, 'id_puesto' => 13, 'nombre' => 'Objetivo Dirección', 'estatus' => 0],
    ['id' => 203, 'id_gas' => 101, 'id_puesto' => 6, 'nombre' => 'Sin grant individual', 'estatus' => 0],
    ['id' => 204, 'id_gas' => 101, 'id_puesto' => 7, 'nombre' => 'Asistente Administrativo', 'estatus' => 0],
    ['id' => 300, 'id_gas' => 101, 'id_puesto' => 6, 'nombre' => 'Inactivo', 'estatus' => 1],
]);
$db->table('modulos_dpto_operativo')->insert(['id' => 2, 'nombre' => 'Recursos Humanos', 'clave' => 'recursos-humanos', 'ruta' => '/recursos-humanos', 'activo' => 1]);
$db->table('modulos_sub_dpto_operativo')->insert(['id' => 63, 'id_modulo' => 2, 'nombre' => 'Checador', 'clave' => 'checador', 'ruta' => '/checador', 'activo' => 1]);
$configurationModuleId = (int) $db->table('modulos')->insertGetId([
    'nombre' => 'Configuración', 'clave' => 'configuracion', 'ruta' => '/configuracion',
    'icono' => 'ti ti-settings', 'activo' => 1,
]);
$db->table('roles_modulos')->insert([
    'modulo_id' => $configurationModuleId, 'puesto_id' => 25, 'leer' => 1, 'editar' => 1,
    'crear' => 0, 'eliminar' => 0, 'descargar' => 0,
]);
$db->table('modulos_puestos_do')->insert(['id_modulo' => 2, 'id_puesto' => 13, 'leer' => 1, 'editar' => 1]);
$db->table('modulos_sub_puestos_do')->insert(['id_sub_modulo' => 63, 'id_puesto' => 13]);
$db->table('modulos_puestos_do')->insert(['id_modulo' => 2, 'id_puesto' => 25, 'leer' => 1, 'editar' => 1]);
$db->table('modulos_sub_puestos_do')->insert(['id_sub_modulo' => 63, 'id_puesto' => 25]);
$db->table('modulos_usuarios_do')->insert([
    ['id_modulo' => 2, 'id_usuario' => 101, 'leer' => 1, 'editar' => 0],
    ['id_modulo' => 2, 'id_usuario' => 102, 'leer' => 0, 'editar' => 0],
    ['id_modulo' => 2, 'id_usuario' => 103, 'leer' => 1, 'editar' => 1],
    ['id_modulo' => 2, 'id_usuario' => 105, 'leer' => 1, 'editar' => 1],
    ['id_modulo' => 2, 'id_usuario' => 107, 'leer' => 1, 'editar' => 0],
    ['id_modulo' => 2, 'id_usuario' => 108, 'leer' => 0, 'editar' => 0],
]);
$db->table('modulos_sub_usuarios_do')->insert([
    ['id_sub_modulo' => 63, 'id_usuario' => 101],
    ['id_sub_modulo' => 63, 'id_usuario' => 102],
    ['id_sub_modulo' => 63, 'id_usuario' => 103],
    ['id_sub_modulo' => 63, 'id_usuario' => 105],
    ['id_sub_modulo' => 63, 'id_usuario' => 107],
]);
$db->table('usuarios_modulos')->insert([
    'modulo_id' => $configurationModuleId, 'usuario_id' => 107, 'leer' => 1, 'editar' => 0,
    'crear' => 0, 'eliminar' => 0, 'descargar' => 0,
]);
$db->table('tb_modulos_config')->insert([
    'modulo_key' => 'checador', 'tipo' => 'stations_and_departments', 'estaciones_soportadas' => '[101,102]',
    'departamentos_soportados' => '[1,2]', 'tipo_departamento' => 'localidades', 'allow_all' => 0,
    'placeholder' => null, 'activo' => 1,
]);
$db->table('tb_estaciones')->insert([
    ['id' => 101, 'numlista' => 1, 'nombre' => 'Interlomas', 'estatus' => 0],
    ['id' => 102, 'numlista' => 2, 'nombre' => 'Palo Solo', 'estatus' => 0],
]);
$db->table('op_rh_localidades')->insert([
    ['id' => 1, 'numlista' => 1, 'localidad' => 'Interlomas'],
    ['id' => 2, 'numlista' => 2, 'localidad' => 'Palo Solo'],
]);
$db->table('tb_multiestacion_puesto')->insert(['id_puesto' => 13, 'estaciones' => '[101,102]', 'activo' => 1]);
$db->table('tb_multiestacion_puesto')->insert(['id_puesto' => 25, 'estaciones' => '[101,102]', 'activo' => 1]);
$_SESSION = [];
Session::set('usuario', ['id' => 100]);
Auth::forget();
$db->table('op_rh_v2_permission_grants')->insert([
    ['permission_key' => 'checador.admin_pin.emitir', 'principal_type' => 'POSITION', 'principal_id' => 6, 'granted' => 1, 'active' => 1, 'reason' => 'Autorización inicial', 'source_task' => 'fixture', 'updated_by_user_id' => 100, 'created_at_utc' => '2026-11-25 12:00:00', 'updated_at_utc' => '2026-11-25 12:00:00'],
    ['permission_key' => 'checador.admin_pin.emitir', 'principal_type' => 'USER', 'principal_id' => 200, 'granted' => 0, 'active' => 1, 'reason' => 'Denegación explícita', 'source_task' => 'fixture', 'updated_by_user_id' => 100, 'created_at_utc' => '2026-11-25 12:00:00', 'updated_at_utc' => '2026-11-25 12:00:00'],
    ['permission_key' => 'checador.admin_pin.emitir', 'principal_type' => 'USER', 'principal_id' => 201, 'granted' => 1, 'active' => 0, 'reason' => 'Decisión inactiva', 'source_task' => 'fixture', 'updated_by_user_id' => 100, 'created_at_utc' => '2026-11-25 12:00:00', 'updated_at_utc' => '2026-11-25 12:00:00'],
]);
$db->table('op_rh_v2_permission_grants')->insert([
    ['permission_key' => ChecadorV2PermissionService::SCHEDULE_READ, 'principal_type' => 'POSITION', 'principal_id' => 25,
        'granted' => 1, 'active' => 1, 'reason' => 'Capacidad técnica del puesto', 'source_task' => 'fixture',
        'updated_by_user_id' => 100, 'valid_from_utc' => '2020-01-01 00:00:00.000000', 'valid_until_utc' => null,
        'created_at_utc' => '2026-11-25 12:00:00', 'updated_at_utc' => '2026-11-25 12:00:00'],
    ['permission_key' => ChecadorV2PermissionService::SCHEDULE_READ, 'principal_type' => 'USER', 'principal_id' => 107,
        'granted' => 0, 'active' => 1, 'reason' => 'Excepción individual aprobada', 'source_task' => 'fixture',
        'updated_by_user_id' => 100, 'valid_from_utc' => '2020-01-01 00:00:00.000000', 'valid_until_utc' => null,
        'created_at_utc' => '2026-11-25 12:00:00', 'updated_at_utc' => '2026-11-25 12:00:00'],
]);

$service = new ChecadorPermissionGrantAdminService();
$positionScheduleGrant = ChecadorV2PermissionService::resolveEffectiveGrantAt(
    106, 25, ChecadorV2PermissionService::SCHEDULE_READ, new DateTimeImmutable('now', new DateTimeZone('UTC'))
);
$individualScheduleDeny = ChecadorV2PermissionService::resolveEffectiveGrantAt(
    107, 25, ChecadorV2PermissionService::SCHEDULE_READ, new DateTimeImmutable('now', new DateTimeZone('UTC'))
);
$assert(!empty($positionScheduleGrant['allowed']) && ($positionScheduleGrant['principal_type'] ?? '') === 'POSITION'
    && empty($individualScheduleDeny['allowed']) && ($individualScheduleDeny['principal_type'] ?? '') === 'USER',
    'POSITION 25 technical capability inherits to members while an explicit USER denial remains authoritative');
$loginAs = static function (int $id): void {
    Session::set('usuario', ['id' => $id]);
    Auth::forget();
};
$assert($service->actorAccess(100)['can_read'] && $service->actorAccess(100)['can_write'], 'effective RH edit ACL, Checador membership, and full scope authorize without a capability self-grant');
$assert((int) $db->table('op_rh_v2_permission_grants')->where('principal_type', 'USER')->where('principal_id', 100)->count() === 0,
    'initial administrator access is independent of grants being administered');
$encargadoPanel = $service->userPanel(100, 200);
$encargadoCapabilities = array_column($encargadoPanel['items'] ?? [], null, 'key');
$assert(isset($encargadoCapabilities[ChecadorV2PermissionService::STATION_TEMPLATE_ADMIN])
    && !empty($encargadoCapabilities[ChecadorV2PermissionService::STATION_TEMPLATE_ADMIN]['applicable'])
    && isset($encargadoCapabilities[ChecadorV2PermissionService::JOURNEY_READ])
    && !empty($encargadoCapabilities[ChecadorV2PermissionService::JOURNEY_READ]['applicable'])
    && isset($encargadoCapabilities[ChecadorV2PermissionService::ATTENDANCE_POLICY_EDIT])
    && !empty($encargadoCapabilities[ChecadorV2PermissionService::ATTENDANCE_POLICY_EDIT]['applicable'])
    && isset($encargadoCapabilities[ChecadorV2PermissionService::READER_PROFILE_READ])
    && !empty($encargadoCapabilities[ChecadorV2PermissionService::READER_PROFILE_READ]['applicable'])
    && isset($encargadoCapabilities[ChecadorV2PermissionService::READER_PROFILE_EDIT])
    && !empty($encargadoCapabilities[ChecadorV2PermissionService::READER_PROFILE_EDIT]['applicable'])
    && isset($encargadoCapabilities[ChecadorV2PermissionService::POSITION_CATALOG_READ])
    && empty($encargadoCapabilities[ChecadorV2PermissionService::POSITION_CATALOG_READ]['applicable'])
    && isset($encargadoCapabilities[ChecadorV2PermissionService::POSITION_CATALOG_EDIT])
    && empty($encargadoCapabilities[ChecadorV2PermissionService::POSITION_CATALOG_EDIT]['applicable']),
    'the missing catalog capabilities are explicit and the Encargado does not inherit the institution-wide position catalog');
$grantServiceSource = file_get_contents(__DIR__ . '/../app/Services/ChecadorPermissionGrantAdminService.php');
$loginAs(106);
$systemsRouteAccess = App\Services\ChecadorAccessService::authorizeSystemsAdministrativeRead(1);
$systemsOutOfScope = App\Services\ChecadorAccessService::authorizeSystemsAdministrativeRead(999);
$systemsModuleAccess = $service->actorAccess(106, ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS);
$systemsOperationalAccess = $service->actorAccess(106);
$loginAs(107);
$systemsReadOnlyAccess = $service->actorAccess(107, ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS);
$loginAs(105);
$systemsNoGrantAccess = $service->actorAccess(108, ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS);
$db->table('modulos')->where('id', $configurationModuleId)->update(['activo' => 0]);
$loginAs(106);
$systemsInactiveModuleAccess = $service->actorAccess(106, ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS);
$db->table('modulos')->where('id', $configurationModuleId)->update(['activo' => 1]);
$loginAs(100);
$assert(!empty($systemsModuleAccess['can_read']) && !empty($systemsModuleAccess['can_write'])
    && !empty($systemsRouteAccess['allowed']) && empty($systemsOutOfScope['allowed'])
    && empty($systemsOperationalAccess['can_read'])
    && !empty($systemsReadOnlyAccess['can_read']) && empty($systemsReadOnlyAccess['can_write'])
    && !empty($systemsReadOnlyAccess['show_entry']) && empty($systemsNoGrantAccess['can_read'])
    && !$systemsNoGrantAccess['show_entry'] && empty($systemsInactiveModuleAccess['can_read']),
    'Systems access uses effective module ACL, honors read-only overrides, and denies missing/inactive configuration');
$loginAs(106);
$systemsRemoteAccess = $service->actorAccess(106, ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS_REMOTE);
$loginAs(107);
$systemsRemoteReadOnly = $service->actorAccess(107, ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS_REMOTE);
$assert(!empty($systemsRemoteAccess['can_write'])
    && !empty($systemsRemoteReadOnly['can_read']) && empty($systemsRemoteReadOnly['can_write']),
    'remote Systems ACL reuses Configuración/RH without the retired module and honors read-only overrides');
$loginAs(106);
$systemsDirectory = $service->targetDirectory(106, ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS);
$systemsTargetPanel = $service->userPanel(106, 200, ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS);
$systemsPeerPanel = $service->userPanel(106, 107, ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS);
$systemsOwnPositionPanel = $service->positionPanel(106, 25, ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS);
$systemsIdentityItem = array_values(array_filter(
    $systemsPeerPanel['items'] ?? [],
    static fn(array $item): bool => $item['key'] === 'checador.identidad.trabajador.vincular'
))[0] ?? null;
$systemsOwnRemoteItem = array_values(array_filter(
    $systemsOwnPositionPanel['items'] ?? [],
    static fn(array $item): bool => $item['key'] === App\Services\ChecadorV2PermissionService::REMOTE_ATTENDANCE_MANAGE
))[0] ?? null;
$assert(!empty($systemsDirectory['ok']) && count($systemsDirectory['positions']) > 0
    && !empty($systemsTargetPanel['visible']) && !empty($systemsTargetPanel['grant_ready'])
    && empty($systemsTargetPanel['audit_ready']) && empty($systemsTargetPanel['can_write'])
    && !empty($systemsPeerPanel['visible']) && !empty($systemsIdentityItem['applicable'])
    && !empty($systemsOwnPositionPanel['visible']) && empty($systemsOwnPositionPanel['can_write'])
    && !empty($systemsOwnRemoteItem['applicable']) && empty($systemsOwnRemoteItem['auth_can_write'])
    && in_array(107, array_column($systemsDirectory['users'], 'id'), true)
    && !in_array(106, array_column($systemsDirectory['users'], 'id'), true)
    && !$service->userPanel(106, 106, ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS)['visible']
    && (int) $db->table('op_rh_v2_permission_grants')->where('principal_type', 'USER')->where('principal_id', 106)->count() === 0,
    'position ACL opens the Systems panel without a user grant; self-user target stays excluded and missing audit schema keeps writes closed');
$db->table('op_rh_v2_permission_grants')->insert([
    'permission_key' => ChecadorV2PermissionService::POSITION_CATALOG_READ,
    'principal_type' => 'USER', 'principal_id' => 106, 'granted' => 1, 'active' => 1,
    'reason' => 'Consulta individual de catálogo institucional', 'source_task' => 'fixture',
    'updated_by_user_id' => 100, 'valid_from_utc' => '2026-01-01 00:00:00.000000',
    'valid_until_utc' => '2030-01-01 00:00:00.000000',
    'created_at_utc' => '2026-11-25 12:00:00', 'updated_at_utc' => '2026-11-25 12:00:00',
]);
$loginAs(106);
$systemsPositionCatalogRead = App\Services\ChecadorAccessService::authorizePositionCatalog(1, 'leer');
$systemsPositionCatalogEdit = App\Services\ChecadorAccessService::authorizePositionCatalog(1, 'editar');
$db->table('tb_multiestacion_puesto')->where('id_puesto', 25)->update(['estaciones' => '[101]']);
$partialSystemsGrantAdmin = $service->actorAccess(106, ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS);
$partialSystemsPositionCatalogRead = App\Services\ChecadorAccessService::authorizePositionCatalog(1, 'leer');
$db->table('tb_multiestacion_puesto')->where('id_puesto', 25)->update(['estaciones' => '[101,102]']);
$loginAs(100);
$assert(!empty($systemsPositionCatalogRead['allowed'])
    && empty($systemsPositionCatalogEdit['allowed'])
    && empty($partialSystemsGrantAdmin['can_read'])
    && empty($partialSystemsPositionCatalogRead['allowed'])
    && ($partialSystemsPositionCatalogRead['reason'] ?? '') === 'global_scope_required',
    'Systems may read the global position catalog only with a specific grant and complete scope; edit and partial-scope access remain denied');
$loginAs(100);
$identityUserTargetPanel = $service->userPanel(100, 107);
$identityUserTargetItem = array_values(array_filter(
    $identityUserTargetPanel['items'] ?? [],
    static fn(array $item): bool => $item['key'] === 'checador.identidad.trabajador.vincular'
))[0] ?? null;
$identityPositionTargetPanel = $service->positionPanel(100, 25);
$identityPositionItems = [];
foreach ($identityPositionTargetPanel['items'] ?? [] as $item) $identityPositionItems[$item['key']] = $item;
$systemsPositionRead = $identityUserTargetPanel['items'][array_search(ChecadorV2PermissionService::POSITION_CATALOG_READ, array_column($identityUserTargetPanel['items'] ?? [], 'key'), true)] ?? null;
$systemsPositionEdit = $identityUserTargetPanel['items'][array_search(ChecadorV2PermissionService::POSITION_CATALOG_EDIT, array_column($identityUserTargetPanel['items'] ?? [], 'key'), true)] ?? null;
$systemsJourneyRead = $identityUserTargetPanel['items'][array_search(ChecadorV2PermissionService::JOURNEY_READ, array_column($identityUserTargetPanel['items'] ?? [], 'key'), true)] ?? null;
$loginAs(106);
$systemSelfGrant = $service->update(
    106, 'USER', 106, 'checador.identidad.trabajador.vincular', 'allow', 'Habilitar vinculación individual',
    str_repeat('a', 64), '2026-12-17T00:00:00Z', '2027-01-01T00:00:00Z', 'temporary',
    ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS
);
$loginAs(100);
$systemRoleGrant = $service->update(
    100, 'POSITION', 25, 'checador.identidad.trabajador.vincular', 'allow', 'Habilitar vinculación por puesto',
    str_repeat('a', 64), '2026-12-17T00:00:00Z', '2027-01-01T00:00:00Z', 'temporary'
);
$loginAs(106);
$systemRemoteRoleGrant = $service->update(
    106, 'POSITION', 25, App\Services\ChecadorV2PermissionService::REMOTE_ATTENDANCE_MANAGE, 'allow', 'Concesión por puesto protegida',
    str_repeat('a', 64), '2026-12-17T00:00:00Z', '2027-01-01T00:00:00Z', 'temporary',
    ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS
);
$loginAs(100);
$assert(!empty($identityUserTargetPanel['visible']) && !empty($identityUserTargetItem['applicable'])
    && !empty($identityPositionTargetPanel['visible'])
    && empty($identityPositionItems['checador.identidad.trabajador.vincular']['applicable'])
    && !empty($identityPositionItems[App\Services\ChecadorV2PermissionService::REMOTE_ATTENDANCE_MANAGE]['applicable'])
    && !empty($systemsPositionRead['applicable']) && !empty($systemsPositionEdit['applicable'])
    && !empty($systemsJourneyRead['applicable'])
    && empty($identityPositionItems[ChecadorV2PermissionService::POSITION_CATALOG_READ]['applicable'])
    && empty($identityPositionItems[ChecadorV2PermissionService::POSITION_CATALOG_EDIT]['applicable'])
    && ($systemSelfGrant['code'] ?? '') === 'principal_out_of_scope'
    && ($systemRoleGrant['code'] ?? '') === 'capability_not_applicable'
    && ($systemRemoteRoleGrant['code'] ?? '') === 'principal_out_of_scope'
    && !(bool) $db->table('op_rh_v2_permission_grants')->where('permission_key', 'checador.identidad.trabajador.vincular')->exists(),
    'Systems position catalog and journey keys are individual-only; remote role eligibility and self-position denial remain intact');
if (empty($identityUserTargetPanel['visible']) || empty($identityUserTargetItem['applicable'])
    || empty($identityPositionTargetPanel['visible']) || !empty($identityPositionItems['checador.identidad.trabajador.vincular']['applicable'])
    || empty($systemsPositionRead['applicable']) || empty($systemsPositionEdit['applicable']) || empty($systemsJourneyRead['applicable'])
    || ($systemSelfGrant['code'] ?? '') !== 'principal_out_of_scope'
    || ($systemRoleGrant['code'] ?? '') !== 'capability_not_applicable'
    || ($systemRemoteRoleGrant['code'] ?? '') !== 'principal_out_of_scope') {
    echo 'SYSTEMS_SELF_SCOPE_DIAGNOSTIC ' . json_encode(['user_visible'=>$identityUserTargetPanel['visible']??null,'user_identity'=>$identityUserTargetItem,'position_visible'=>$identityPositionTargetPanel['visible']??null,'position_identity'=>$identityPositionItems['checador.identidad.trabajador.vincular']??null,'self_code'=>$systemSelfGrant['code']??null,'role_code'=>$systemRoleGrant['code']??null,'remote_role_code'=>$systemRemoteRoleGrant['code']??null],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
}
$userPanel = $service->userPanel(100, 200);
$legacyDevice = array_values(array_filter($userPanel['items'], static fn(array $item): bool =>
    $item['key'] === App\Services\ChecadorV2PermissionService::DEVICE_READ))[0] ?? null;
$systemsDevice = array_values(array_filter($systemsPeerPanel['items'], static fn(array $item): bool =>
    $item['key'] === App\Services\ChecadorV2PermissionService::DEVICE_READ))[0] ?? null;
$assert($legacyDevice !== null && $legacyDevice['applicable'] && !$legacyDevice['auth_capability']
    && $systemsDevice !== null && $systemsDevice['applicable'] && $systemsDevice['auth_capability'],
    'device grant administration preserves legacy decisions and requires validity for Systems');
$emit = array_values(array_filter($userPanel['items'], static fn(array $item): bool => $item['key'] === 'checador.admin_pin.emitir'))[0] ?? null;
$assert($userPanel['visible'] && $emit !== null && $emit['effective_state'] === 'Denegado' && $emit['effective_source'] === 'Individual', 'individual explicit denial overrides an allowing position grant');
$inactivePanel = $service->userPanel(100, 201);
$inactiveEmit = array_values(array_filter($inactivePanel['items'], static fn(array $item): bool => $item['key'] === 'checador.admin_pin.emitir'))[0] ?? null;
$assert($inactiveEmit !== null && $inactiveEmit['effective_state'] === 'Denegado (inactivo)' && $inactiveEmit['effective_source'] === 'Individual', 'inactive individual row remains an explicit denial instead of falling back to position');
$assert($userPanel['can_write'] === false && $userPanel['blocker'] !== null, 'missing durable audit extension keeps writes fail-closed while allowing inspection');
$assert($service->update(100, 'USER', 200, 'checador.admin_pin.emitir', 'allow', 'Cambio aprobado por RH', (string) ($emit['expected_state'] ?? str_repeat('a', 64)))['code'] === 'audit_schema_pending', 'no capability grant changes before the audit schema is ready');
$assert((int) $db->table('op_rh_v2_permission_grants')->where('principal_type', 'USER')->where('principal_id', 200)->value('granted') === 0, 'closed audit gate leaves the existing denial unchanged');

$userWithoutOverride = $service->userPanel(100, 203);
$inheritedEmit = array_values(array_filter($userWithoutOverride['items'], static fn(array $item): bool => $item['key'] === 'checador.admin_pin.emitir'))[0] ?? null;
$assert($inheritedEmit !== null && $inheritedEmit['effective_state'] === 'Permitido' && $inheritedEmit['effective_source'] === 'Puesto', 'effective permission is inherited from the position when no individual row exists');
$position13 = $service->positionPanel(100, 13);
$assert($position13['visible'] && !$position13['can_write'] && $position13['read_only_reason'] === 'own_position',
    'administrator may inspect their own position in read-only mode');
$position13Configure = array_values(array_filter($position13['items'], static fn(array $item): bool => $item['key'] === 'checador.incidencias.configurar'))[0] ?? null;
$assert($position13Configure !== null && !$position13Configure['auth_can_write'],
    'the own-position panel disables all AUTH writes while retaining effective-state consultation');
$position7 = $service->positionPanel(100, 7);
$position7Items = [];
foreach ($position7['items'] ?? [] as $item) $position7Items[$item['key']] = $item;
$assert($position7['visible']
    && !empty($position7Items['checador.incidencias.leer']['applicable'])
    && !empty($position7Items['checador.incidencias.leer']['auth_capability'])
    && !empty($position7Items['checador.incidencias.crear']['applicable'])
    && !empty($position7Items['checador.incidencias.corregir']['applicable'])
    && empty($position7Items['checador.incidencias.autorizar']['applicable'])
    && empty($position7Items['checador.incidencias.rechazar']['applicable'])
    && empty($position7Items['checador.incidencias.revocar']['applicable'])
    && empty($position7Items['checador.incidencias.configurar']['applicable'])
    && empty($position7Items['checador.configuracion.incidencias_autorizacion.editar']['applicable'])
    && empty($position7Items['checador.dispositivos.vincular']['applicable'])
    && empty($position7Items['checador.admin_pin.emitir']['applicable']),
    'position 7 has read/create/correct eligibility only, without lifecycle, policy, device, PIN, or biometric capabilities');
if (!$position7['visible']
    || empty($position7Items['checador.incidencias.leer']['applicable'])
    || empty($position7Items['checador.incidencias.crear']['applicable'])
    || empty($position7Items['checador.incidencias.corregir']['applicable'])
    || !empty($position7Items['checador.incidencias.autorizar']['applicable'])
    || !empty($position7Items['checador.incidencias.rechazar']['applicable'])
    || !empty($position7Items['checador.incidencias.revocar']['applicable'])
    || !empty($position7Items['checador.incidencias.configurar']['applicable'])
    || !empty($position7Items['checador.configuracion.incidencias_autorizacion.editar']['applicable'])
    || !empty($position7Items['checador.dispositivos.vincular']['applicable'])
    || !empty($position7Items['checador.admin_pin.emitir']['applicable'])) {
    echo 'POSITION7_PANEL_DIAGNOSTIC ' . json_encode(['visible' => $position7['visible'], 'can_write' => $position7['can_write'], 'items' => $position7Items], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
}
$user13Panel = $service->userPanel(100, 202);
$adminPinAt13 = array_values(array_filter($user13Panel['items'], static fn(array $item): bool => $item['key'] === 'checador.admin_pin.emitir'))[0] ?? null;
$deviceReadAt13 = array_values(array_filter($user13Panel['items'], static fn(array $item): bool => $item['key'] === 'checador-v2-dispositivos.leer'))[0] ?? null;
$incidenceAuthorizationAt13 = array_values(array_filter($user13Panel['items'], static fn(array $item): bool => $item['key'] === 'checador.configuracion.incidencias_autorizacion.editar'))[0] ?? null;
$incidenceAuthorizationAt6 = array_values(array_filter($userPanel['items'], static fn(array $item): bool => $item['key'] === 'checador.configuracion.incidencias_autorizacion.editar'))[0] ?? null;
$assert($adminPinAt13 !== null && !$adminPinAt13['applicable'] && $deviceReadAt13 !== null && $deviceReadAt13['applicable'], 'Dirección user target can receive device read only, never administrative PIN capabilities');
$assert($incidenceAuthorizationAt13 !== null && $incidenceAuthorizationAt13['applicable']
    && $incidenceAuthorizationAt13['auth_capability']
    && $incidenceAuthorizationAt13['label'] === 'Configurar autorización de incidencias'
    && $incidenceAuthorizationAt13['direct_exists'] === false
    && $incidenceAuthorizationAt13['effective_state'] === 'Sin concesión'
    && $incidenceAuthorizationAt6 !== null && !$incidenceAuthorizationAt6['applicable'],
    'M11 authorization-rule capability appears only for Dirección and reports absence without granting it');
$grantStateMethod = new ReflectionMethod(ChecadorPermissionGrantAdminService::class, 'authResolverDisplayState');
$resolverStateCases = [
    'grant_allowed' => 'Permitido vigente',
    'grant_missing' => 'Sin concesión',
    'grant_inactive' => 'Inactiva',
    'grant_denied' => 'Denegada',
    'grant_not_yet_valid' => 'Vigencia futura',
    'grant_expired' => 'Vencida',
    'grant_schema_unavailable' => 'No verificable',
    'grant_validity_unavailable' => 'No verificable',
    'grant_unavailable' => 'No verificable',
];
$resolverStatesMatch = true;
foreach ($resolverStateCases as $reason => $expectedLabel) {
    $resolverStatesMatch = $resolverStatesMatch && $grantStateMethod->invoke(null, $reason) === $expectedLabel;
}
$assert($resolverStatesMatch, 'canonical resolver outcomes distinguish missing, inactive, denied, future, expired, allowed, and verification errors');
$grantRowStateMethod = new ReflectionMethod(ChecadorPermissionGrantAdminService::class, 'authGrantDisplayState');
$evaluationTime = new DateTimeImmutable('2026-12-15 12:00:00', new DateTimeZone('UTC'));
$temporalCases = [
    [(object) ['active' => 1, 'granted' => 1, 'valid_from_utc' => '2026-12-15 12:00:00.000001', 'valid_until_utc' => '2026-12-16 12:00:00.000000'], 'Vigencia futura'],
    [(object) ['active' => 1, 'granted' => 1, 'valid_from_utc' => '2026-12-14 12:00:00.000000', 'valid_until_utc' => '2026-12-15 12:00:00.000000'], 'Vencida'],
    [(object) ['active' => 1, 'granted' => 1, 'valid_from_utc' => '2026-12-14 12:00:00.000000', 'valid_until_utc' => '2026-12-16 12:00:00.000000'], 'Permitido vigente'],
    [(object) ['active' => 0, 'granted' => 1, 'valid_from_utc' => '2026-12-14 12:00:00.000000', 'valid_until_utc' => '2026-12-16 12:00:00.000000'], 'Inactiva'],
    [(object) ['active' => 1, 'granted' => 0, 'valid_from_utc' => '2026-12-14 12:00:00.000000', 'valid_until_utc' => '2026-12-16 12:00:00.000000'], 'Denegada'],
    [(object) ['active' => 1, 'granted' => 1, 'valid_from_utc' => 'bad-date', 'valid_until_utc' => null], 'No verificable'],
];
$temporalStatesMatch = $grantRowStateMethod->invoke(null, null, true, $evaluationTime) === 'Sin concesión'
    && $grantRowStateMethod->invoke(null, (object) ['active' => 1, 'granted' => 1], false, $evaluationTime) === 'No verificable';
foreach ($temporalCases as [$row, $expectedLabel]) {
    $temporalStatesMatch = $temporalStatesMatch && $grantRowStateMethod->invoke(null, $row, true, $evaluationTime) === $expectedLabel;
}
$assert($temporalStatesMatch, 'AUTH validity presentation respects future start, exclusive end, inactive, denied, malformed, and unavailable schema states');
$selfUserPanel = $service->userPanel(100, 100);
$selfPositionPanel = $service->positionPanel(100, 13);
$assert(!$selfUserPanel['visible'] && $selfPositionPanel['visible'] && !$selfPositionPanel['can_write'],
    'administrator cannot open their own user grant and can only inspect their own position');
$assert($service->update(100, 'USER', 100, 'checador.admin_pin.emitir', 'allow', 'Cambio aprobado por RH', str_repeat('a', 64), '2026-12-15T00:00:00Z', '2027-01-01T00:00:00Z')['code'] === 'principal_out_of_scope'
    && $service->update(100, 'POSITION', 13, 'checador-v2-dispositivos.leer', 'allow', 'Cambio aprobado por RH', str_repeat('a', 64), '2026-12-15T00:00:00Z', '2027-01-01T00:00:00Z')['code'] === 'principal_out_of_scope', 'direct and position-mediated self-grants are rejected server-side after valid grant windows are provided');
$assert($service->update(100, 'USER', 202, 'checador.configuracion.incidencias_autorizacion.editar', 'allow', 'Habilitar política M11', str_repeat('a', 64))['code'] === 'invalid_validity'
    && $service->update(100, 'USER', 200, 'checador.configuracion.incidencias_autorizacion.editar', 'allow', 'Habilitar política M11', str_repeat('a', 64), '2026-12-15T00:00:00Z', '2027-01-01T00:00:00Z')['code'] === 'capability_not_applicable',
    'M11 authorization-rule capability requires an explicit UTC window and cannot be granted to Encargado');
$position7CreateItem = $position7Items['checador.incidencias.crear'];
$position7ApprovalAttempt = $service->update(
    100, 'POSITION', 7, 'checador.incidencias.autorizar', 'allow', 'Intento no elegible',
    (string) $position7Items['checador.incidencias.autorizar']['expected_state'],
    '2026-12-15T00:00:00Z', '2027-01-01T00:00:00Z'
);
$assert($position7CreateItem['auth_capability'] && $position7CreateItem['effective_state'] === 'Sin concesión'
    && ($position7ApprovalAttempt['code'] ?? '') === 'capability_not_applicable'
    && !(bool) $db->table('op_rh_v2_permission_grants')->where('principal_type', 'POSITION')->where('principal_id', 7)->exists(),
    'position 7 capability eligibility is visible but no grant is automatic and authorization is rejected without writing');
$loginAs(101);
$readOnlyPanel = $service->userPanel(101, 201);
$assert($readOnlyPanel['visible'] && !$readOnlyPanel['can_write'], 'read-only administrator can inspect grants but cannot manage them');
$readOnlyDirectory = $service->targetDirectory(101);
$readOnlyPosition6 = $service->positionPanel(101, 6);
$readOnlyPosition13 = $service->positionPanel(101, 13);
$readOnlyPositionIds = array_column($readOnlyDirectory['positions'], 'id');
sort($readOnlyPositionIds);
$assert($readOnlyDirectory['ok']
    && $readOnlyPositionIds === [6, 7, 13, 25]
    && count(array_filter($readOnlyDirectory['positions'], static fn(array $position): bool => empty($position['can_manage']))) === 4
    && $readOnlyPosition6['visible'] && !$readOnlyPosition6['can_write']
    && $readOnlyPosition13['visible'] && !$readOnlyPosition13['can_write']
    && $readOnlyPosition13['read_only_reason'] === 'own_position',
    'read-only Dirección can consult the eligible positions, including Sistemas, while every administration action remains disabled');
$loginAs(102);
$assert(!$service->actorAccess(102)['can_read'] && !$service->userPanel(102, 201)['visible'], 'explicit individual denial blocks the capability administration UI');
$loginAs(105);
$assert($service->actorAccess(105)['can_read'] && $service->actorAccess(105)['can_write'],
    'authorized administrator does not need a separate, unregistered capability submodule to reach the panel');
$loginAs(103);
$localAdminAccess = $service->actorAccess(103);
$assert(!$localAdminAccess['can_read'] && $localAdminAccess['show_entry'] === true
    && $localAdminAccess['reason'] === 'global_scope_required', 'station-scoped Encargado cannot open global grants');
$loginAs(100);
$targetDirectory = $service->targetDirectory(100);
$position6DirectoryEntry = array_values(array_filter($targetDirectory['positions'], static fn(array $position): bool => $position['id'] === 6))[0] ?? null;
$position7DirectoryEntry = array_values(array_filter($targetDirectory['positions'], static fn(array $position): bool => $position['id'] === 7))[0] ?? null;
$position13DirectoryEntry = array_values(array_filter($targetDirectory['positions'], static fn(array $position): bool => $position['id'] === 13))[0] ?? null;
$position25DirectoryEntry = array_values(array_filter($targetDirectory['positions'], static fn(array $position): bool => $position['id'] === 25))[0] ?? null;
$assert($targetDirectory['ok'] && $position6DirectoryEntry !== null && !empty($position6DirectoryEntry['can_manage'])
    && $position7DirectoryEntry !== null && !empty($position7DirectoryEntry['can_manage'])
    && $position25DirectoryEntry !== null && !empty($position25DirectoryEntry['can_manage'])
    && $position13DirectoryEntry !== null && empty($position13DirectoryEntry['can_manage'])
    && ($position13DirectoryEntry['read_only_reason'] ?? null) === 'own_position'
    && !in_array(100, array_column($targetDirectory['users'], 'id'), true)
    && in_array(202, array_column($targetDirectory['users'], 'id'), true)
    && in_array(204, array_column($targetDirectory['users'], 'id'), true)
    && in_array(107, array_column($targetDirectory['users'], 'id'), true)
    && in_array(106, array_column($targetDirectory['users'], 'id'), true)
    && !in_array(99, array_column($targetDirectory['positions'], 'id'), true), 'directory includes Asistente Administrativo while distinguishing consultable positions and excluding user self-grants');
$assert($service->userPanel(100, 300)['visible'] === false, 'inactive target users cannot be administered');

$schema->table('op_rh_v2_m11_configuration_audit', static function ($table): void {
    $table->text('permission_change_json')->nullable();
});
$readyPanel = $service->userPanel(100, 200);
$readyEmit = array_values(array_filter($readyPanel['items'], static fn(array $item): bool => $item['key'] === 'checador.admin_pin.emitir'))[0] ?? null;
$assert($readyPanel['can_write'] && $readyEmit !== null, 'audit extension and required unique grant index enable reviewed writes');
$changed = $service->update(100, 'USER', 200, 'checador.admin_pin.emitir', 'allow', 'Cambio aprobado por RH', $readyEmit['expected_state']);
$row = $db->table('op_rh_v2_permission_grants')->where('permission_key', 'checador.admin_pin.emitir')->where('principal_type', 'USER')->where('principal_id', 200)->first();
$audit = $db->table('op_rh_v2_m11_configuration_audit')->where('entity_type', 'CHECADOR_PERMISSION')->first();
$assert($changed['ok'] && $row !== null && (int) $row->granted === 1 && (int) $row->active === 1, 'user allow decision is persisted and read back');
$auditChange = $audit === null ? null : json_decode((string) $audit->permission_change_json, true);
$assert($audit !== null && (int) $audit->actor_portal_user_id === 100 && $audit->created_at_utc !== ''
    && ($auditChange['reason'] ?? null) === 'Cambio aprobado por RH'
    && isset($auditChange['before'], $auditChange['after']), 'permission audit stores actor, UTC timestamp, reason, and before/after projection');
$history = $service->auditHistory(100, 'USER', 200);
$assert($history['status'] === 'ready' && count($history['items']) === 1
    && $history['items'][0]['reason'] === 'Cambio aprobado por RH'
    && $history['items'][0]['principal_type'] === 'USER', 'Checador history reads back the recorded actor, principal, and reason');
$panelForDeny = $service->userPanel(100, 200);
$denyItem = array_values(array_filter($panelForDeny['items'], static fn(array $item): bool => $item['key'] === 'checador.admin_pin.emitir'))[0];
$denied = $service->update(100, 'USER', 200, 'checador.admin_pin.emitir', 'deny', 'Retiro de autorización', $denyItem['expected_state']);
$afterDeny = $service->userPanel(100, 200);
$denyEffective = array_values(array_filter($afterDeny['items'], static fn(array $item): bool => $item['key'] === 'checador.admin_pin.emitir'))[0];
$assert($denied['ok'] && $denyEffective['effective_state'] === 'Denegado' && $denyEffective['effective_source'] === 'Individual', 'explicit individual denial is persisted and takes precedence');

$panelForInherit = $service->userPanel(100, 200);
$inheritItem = array_values(array_filter($panelForInherit['items'], static fn(array $item): bool => $item['key'] === 'checador.admin_pin.emitir'))[0];
$inherited = $service->update(100, 'USER', 200, 'checador.admin_pin.emitir', 'inherit', 'Restaurar criterio del puesto', $inheritItem['expected_state']);
$afterInherit = $service->userPanel(100, 200);
$inheritEffective = array_values(array_filter($afterInherit['items'], static fn(array $item): bool => $item['key'] === 'checador.admin_pin.emitir'))[0];
$assert($inherited['ok'] && !$inheritEffective['direct_exists'] && $inheritEffective['effective_source'] === 'Puesto' && $inheritEffective['effective_state'] === 'Permitido', 'inherit deletes the individual grant and restores the post decision');
$secretReason = $service->update(100, 'USER', 200, 'checador.admin_pin.emitir', 'allow', 'PIN: 123456', $inheritItem['expected_state']);
$unknownKey = $service->update(100, 'USER', 200, 'checador.admin_pin.no_autorizada', 'allow', 'Cambio aprobado RH', $inheritItem['expected_state']);
$assert($secretReason['code'] === 'invalid_input' && $unknownKey['code'] === 'invalid_input', 'secret-like reasons and permissions outside the closed catalog are rejected');
$assert((int) $db->table('op_rh_v2_permission_grants')->where('principal_type', 'USER')->where('principal_id', 200)->count() === 0, 'rejected inputs do not create or alter permission grants');

$source = file_get_contents(__DIR__ . '/../app/Views/sistemas/partials/checador-capability-grants-panel.php');
$grantServiceSource = file_get_contents(__DIR__ . '/../app/Services/ChecadorPermissionGrantAdminService.php');
$routes = file_get_contents(__DIR__ . '/../routes/web.php');
$puestoMenuView = file_get_contents(__DIR__ . '/../app/Views/configuracion/modulos-puestos-configuracion.php');
$usuarioMenuView = file_get_contents(__DIR__ . '/../app/Views/configuracion/modulos-usuarios-configuracion.php');
$configController = file_get_contents(__DIR__ . '/../app/Controllers/ConfiguracionController.php');
$checadorConfigurationView = file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/configuration.php');
$capabilityCardStart = strpos($checadorConfigurationView, 'id="checador-capability-grants"');
$capabilityCardEnd = $capabilityCardStart === false
    ? false
    : strpos($checadorConfigurationView, '</article>', $capabilityCardStart);
$capabilityCardMarkup = $capabilityCardStart === false || $capabilityCardEnd === false
    ? ''
    : substr($checadorConfigurationView, $capabilityCardStart, $capabilityCardEnd - $capabilityCardStart);
$assert(!str_contains($puestoMenuView, 'checador-capability-grants-panel.php') && !str_contains($usuarioMenuView, 'checador-capability-grants-panel.php'), 'capability management is removed from General Configuration position and user screens');
$assert(str_contains($grantServiceSource, 'ChecadorV2PermissionService::resolveEffectiveGrantAt')
    && str_contains($source, 'effective_scope') && str_contains($source, 'effective_window')
    && !str_contains($grantServiceSource, "'No verificado'"), 'AUTH effective status uses the canonical resolver and the panel exposes its source, validity, and scope');
$assert(str_contains($source, 'expected_state') && str_contains($source, '_csrf_token') && str_contains($source, 'disabled') && str_contains($source, 'Heredar del puesto'), 'panel includes CSRF, optimistic state, disabled gate, and explicit inheritance UI');
$assert(!str_contains($routes, 'updatePuestoChecadorCapabilities') && !str_contains($routes, 'updateUsuarioChecadorCapabilities'), 'legacy General Configuration capability POST routes are removed');
$dispatcher = FastRoute\simpleDispatcher(require __DIR__ . '/../routes/web.php');
$systemsIndexRoute = $dispatcher->dispatch('GET', '/configuracion/checador/permisos-capacidades');
$systemsPositionRoute = $dispatcher->dispatch('GET', '/configuracion/checador/permisos-capacidades/puestos/6');
$systemsUserRoute = $dispatcher->dispatch('GET', '/configuracion/checador/permisos-capacidades/usuarios/200');
$systemsPositionPost = $dispatcher->dispatch('POST', '/configuracion/checador/permisos-capacidades/puestos/6');
$systemsUserPost = $dispatcher->dispatch('POST', '/configuracion/checador/permisos-capacidades/usuarios/200');
$positionRoute = $dispatcher->dispatch('POST', '/departamento-operativo/recursos-humanos/checador/configuracion/permisos-capacidades/puestos/6');
$userRoute = $dispatcher->dispatch('POST', '/departamento-operativo/recursos-humanos/checador/configuracion/permisos-capacidades/usuarios/200');
$capabilityIndexRoute = $dispatcher->dispatch('GET', '/departamento-operativo/recursos-humanos/checador/configuracion/permisos-capacidades');
$capabilityUserRoute = $dispatcher->dispatch('GET', '/departamento-operativo/recursos-humanos/checador/configuracion/permisos-capacidades/usuarios/200');
$checadorConfigurationRoute = $dispatcher->dispatch('GET', '/departamento-operativo/recursos-humanos/checador/configuracion');
$assert($positionRoute[0] === FastRoute\Dispatcher::FOUND && $userRoute[0] === FastRoute\Dispatcher::FOUND
    && $capabilityIndexRoute[0] === FastRoute\Dispatcher::FOUND && $capabilityUserRoute[0] === FastRoute\Dispatcher::FOUND,
    'Checador exposes authenticated capability read and update routes for positions and users');
$systemsControllerSource = file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php');
$readGroupPosition = strpos($source, 'if ($capKey === \'checador.incidencias.leer\')');
$createGroupPosition = strpos($source, 'if ($capKey === \'checador.incidencias.crear\')');
$assert(str_contains($grantServiceSource, 'temporalCapabilitiesForPosition($target[\'position_id\'])')
    && $readGroupPosition !== false
    && $createGroupPosition === false,
    'incidence read grant uses the canonical validity-capability list and appears under the shared incidence group');
$configurationIndexSource = file_get_contents(__DIR__ . '/../app/Views/configuracion/configuracion-index.php');
$configurationLayoutSource = file_get_contents(__DIR__ . '/../app/Views/layouts/configuracion.php');
$sharedCapabilityView = file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/configuration-capabilities.php');
$capabilityPanelSource = file_get_contents(__DIR__ . '/../app/Views/sistemas/partials/checador-capability-grants-panel.php');
$assert($systemsIndexRoute[0] === FastRoute\Dispatcher::FOUND
    && $systemsPositionRoute[0] === FastRoute\Dispatcher::FOUND
    && $systemsUserRoute[0] === FastRoute\Dispatcher::FOUND
    && $systemsPositionPost[0] === FastRoute\Dispatcher::FOUND
    && $systemsUserPost[0] === FastRoute\Dispatcher::FOUND
    && str_contains($systemsControllerSource, 'systemsCapabilityGrantIndex')
    && str_contains($systemsControllerSource, 'updateSystemsPositionCapabilityGrant')
    && str_contains($systemsControllerSource, 'updateSystemsUserCapabilityGrant'),
    'Systems capability directory, position/user details, and POST actions resolve to public controller methods');
$systemsActionNames = [
    'systemsCapabilityGrantIndex', 'systemsCapabilityGrantPosition', 'systemsCapabilityGrantUser',
    'updateSystemsPositionCapabilityGrant', 'updateSystemsUserCapabilityGrant',
];
$systemsActionsPublic = array_reduce($systemsActionNames, static function (bool $ok, string $name): bool {
    return $ok && method_exists(ChecadorController::class, $name)
        && (new ReflectionMethod(ChecadorController::class, $name))->isPublic();
}, true);
$assert($systemsActionsPublic, 'all Systems route actions are resolvable public controller methods');
$assert(str_contains($configurationIndexSource, '/configuracion/checador/permisos-capacidades')
    && str_contains($configurationLayoutSource, 'checadorCapabilityAdminAccess[\'can_read\']')
    && str_contains($systemsControllerSource, "'capabilityActionBase' => \$capabilityBaseUrl")
    && str_contains($source, 'rtrim($capabilityActionBase')
    && str_contains($sharedCapabilityView, 'Completo sobre las localidades configuradas del Checador')
    && str_contains($sharedCapabilityView, 'no autoriza incidencias laborales')
    && str_contains($capabilityPanelSource, 'RESTORE_INHERITANCE'),
    'Systems entry is permission-gated, reuses the shared grant view, and labels audit decisions in Mexican Spanish');
$assert($checadorConfigurationRoute[0] === FastRoute\Dispatcher::FOUND
    && str_contains($checadorConfigurationView, 'id="checador-capability-grants"')
    && str_contains($checadorConfigurationView, 'Permisos y capacidades')
    && str_contains($checadorConfigurationView, 'if ($canAccessCapabilities):')
    && str_contains($capabilityCardMarkup, 'capabilityGrantAccess[\'can_write\']')
    && str_contains($checadorConfigurationView, 'card bg-body border rounded-3 shadow-sm card-hover h-100 mb-0')
    && str_contains($checadorConfigurationView, 'card-body d-flex align-items-center gap-3 p-3 p-lg-4')
    && $capabilityCardMarkup !== ''
    && !str_contains($capabilityCardMarkup, 'aria-disabled="true"')
    && str_contains($checadorConfigurationView, 'aria-disabled="true"'),
    'the capability card uses existing Checador classes and keeps disabled ARIA states on the controls that need them');
$assert(!str_contains($configController, 'updatePuestoChecadorCapabilities') && !str_contains($configController, 'updateUsuarioChecadorCapabilities'), 'General Configuration controller no longer exposes Checador capability mutation handlers');

$targetSixPanel = $service->userPanel(100, 200);
$targetSixItems = array_column($targetSixPanel['items'] ?? [], null, 'key');
$stationAdminKey = App\Services\ChecadorV2PermissionService::STATION_TEMPLATE_ADMIN;
$scheduleReadKey = App\Services\ChecadorV2PermissionService::SCHEDULE_READ;
$scheduleEditKey = App\Services\ChecadorV2PermissionService::SCHEDULE_EDIT;
$stationPositionPanel = $service->positionPanel(100, 6);
$stationPositionItem = array_values(array_filter(
    $stationPositionPanel['items'] ?? [], static fn(array $item): bool => $item['key'] === $stationAdminKey
))[0] ?? null;
$requestedCapabilities = [$scheduleReadKey, $scheduleEditKey];
$individualGrantResults = [];
foreach ($requestedCapabilities as $permissionKey) {
    $item = $targetSixItems[$permissionKey] ?? null;
    $individualGrantResults[$permissionKey] = $item !== null && !empty($item['applicable'])
        ? $service->update(100, 'USER', 200, $permissionKey, 'allow', 'Activación individual aprobada', (string) $item['expected_state'])
        : ['ok' => false, 'code' => 'capability_not_applicable'];
}
$stationPositionAttempt = $service->update(
    100, 'POSITION', 6, $stationAdminKey, 'allow', 'Intento por puesto rechazado',
    (string) (($stationPositionItem['expected_state'] ?? '') ?: str_repeat('a', 64))
);
$individualStationDenyItem = array_values(array_filter(
    $service->userPanel(100, 201)['items'] ?? [], static fn(array $item): bool => $item['key'] === $stationAdminKey
))[0] ?? null;
$individualStationDeny = $service->update(
    100, 'USER', 201, $stationAdminKey, 'deny', 'Excepción individual aprobada',
    (string) (($individualStationDenyItem['expected_state'] ?? '') ?: str_repeat('c', 64))
);
$stationTemplatePanelAfterGrant = $service->userPanel(100, 200);
$stationTemplateItemAfterGrant = array_values(array_filter(
    $stationTemplatePanelAfterGrant['items'] ?? [], static fn(array $item): bool => $item['key'] === $stationAdminKey
))[0] ?? null;
$auditRowsForScheduleSetup = (int) $db->table('op_rh_v2_m11_configuration_audit')
    ->where('entity_type', 'CHECADOR_PERMISSION')->whereIn('permission_key', $requestedCapabilities)->count();
$peerStationItem = array_values(array_filter(
    $service->userPanel(100, 201)['items'] ?? [], static fn(array $item): bool => $item['key'] === $stationAdminKey
))[0] ?? null;
$systemsTemplateKey = App\Services\ChecadorV2PermissionService::TEMPLATE_ADMIN;
$systemsTemplateItem = $targetSixItems[$systemsTemplateKey] ?? null;
$systemsTemplateAttempt = $service->update(
    100, 'USER', 200, $systemsTemplateKey, 'allow', 'Intento de Sistemas rechazado',
    (string) (($systemsTemplateItem['expected_state'] ?? '') ?: str_repeat('b', 64))
);
$assert(count($individualGrantResults) === 2
    && count(array_filter($individualGrantResults, static fn(array $result): bool => !empty($result['ok']))) === 2
    && App\Services\ChecadorV2PermissionService::allows(200, 6, $scheduleReadKey)
    && App\Services\ChecadorV2PermissionService::allows(200, 6, $scheduleEditKey)
    && App\Services\ChecadorV2PermissionService::allows(200, 6, $stationAdminKey)
    && !empty($stationPositionItem['applicable'])
    && !empty($stationPositionAttempt['ok'])
    && !empty($individualStationDeny['ok'])
    && !empty(ChecadorV2PermissionService::resolveEffectiveGrantAt(
        200, 6, $stationAdminKey, new DateTimeImmutable('now', new DateTimeZone('UTC'))
    )['allowed'])
    && empty(ChecadorV2PermissionService::resolveEffectiveGrantAt(
        201, 6, $stationAdminKey, new DateTimeImmutable('now', new DateTimeZone('UTC'))
    )['allowed'])
    && (ChecadorV2PermissionService::resolveEffectiveGrantAt(
        201, 6, $stationAdminKey, new DateTimeImmutable('now', new DateTimeZone('UTC'))
    )['principal_type'] ?? '') === 'USER'
    && ($systemsTemplateAttempt['code'] ?? '') === 'capability_not_applicable'
    && (bool) $db->table('op_rh_v2_permission_grants')->where('permission_key', $stationAdminKey)
        ->where('principal_type', 'POSITION')->where('principal_id', 6)->exists()
    && !(bool) $db->table('op_rh_v2_permission_grants')->whereIn('permission_key', [$scheduleReadKey, $scheduleEditKey])
        ->where('principal_type', 'POSITION')->where('principal_id', 6)->exists()
    && $auditRowsForScheduleSetup === 2
    && (int) $db->table('op_rh_v2_m11_configuration_audit')->where('entity_type', 'CHECADOR_PERMISSION')
        ->where('permission_key', $stationAdminKey)->count() === 2
    && !empty($stationTemplateItemAfterGrant['applicable'])
    && $peerStationItem !== null && empty($peerStationItem['effective_allowed'])
    && !(bool) $db->table('op_rh_v2_permission_grants')->where('permission_key', $systemsTemplateKey)
        ->where('principal_type', 'USER')->where('principal_id', 200)->exists(),
    'station-template capability is assignable by position 6, inherited by Encargados, and individually denyable; global templates and peer-independent schedule grants stay closed');

$assert(!$service->userPanel(100, 100)['visible'], 'self administration stays unavailable in the rendered capability panel');

echo "SUMMARY {$passes} PASS / {$fails} FAIL (isolated SQLite only; no operational DB writes)\n";
exit($fails === 0 ? 0 : 1);
