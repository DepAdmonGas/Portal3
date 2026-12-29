<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Controllers\ChecadorController;
use App\Controllers\HomeController;
use App\Controllers\ModuleContextController;
use App\Services\ChecadorAccessService;
use App\Services\ChecadorPermissionGrantAdminService;
use App\Services\ChecadorV2PermissionService;
use App\Services\ModuleStationService;

$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $message) use (&$passes, &$fails): void {
    if ($condition) {
        echo "PASS {$message}\n";
        $passes++;
        return;
    }
    echo "FAIL {$message}\n";
    $fails++;
};

$root = dirname(__DIR__);
$accessSource = (string) file_get_contents($root . '/app/Services/ChecadorAccessService.php');
$permissionSource = (string) file_get_contents($root . '/app/Services/ChecadorV2PermissionService.php');
$grantAdminSource = (string) file_get_contents($root . '/app/Services/ChecadorPermissionGrantAdminService.php');
$moduleStationSource = (string) file_get_contents($root . '/app/Services/ModuleStationService.php');
$moduleContextSource = (string) file_get_contents($root . '/app/Controllers/ModuleContextController.php');
$checadorControllerSource = (string) file_get_contents($root . '/app/Controllers/ChecadorController.php');
$dailyViewSource = (string) file_get_contents($root . '/app/Views/departamento-operativo/2-recursos-humanos/checador/daily-attendance.php');
$homeSource = (string) file_get_contents($root . '/app/Controllers/HomeController.php');
$systemsMethodStart = strpos($accessSource, 'public static function authorizeSystemsAdministrativeRead');
$systemsMethodEnd = strpos($accessSource, 'public static function authorizeSystemsTechnicalCapability', $systemsMethodStart ?: 0);
$systemsMethodSource = is_int($systemsMethodStart) && is_int($systemsMethodEnd)
    ? substr($accessSource, $systemsMethodStart, $systemsMethodEnd - $systemsMethodStart)
    : '';

$key = ChecadorV2PermissionService::SYSTEMS_ADMIN_READ;
$temporal = (new ReflectionClass(ChecadorV2PermissionService::class))->getConstant('TEMPORAL_CAPABILITIES');
$permissions = (new ReflectionClass(ChecadorV2PermissionService::class))->getConstant('PERMISSIONS');
$assert(is_array($temporal) && in_array($key, $temporal, true)
    && is_array($permissions) && in_array($key, $permissions, true)
    && str_contains($permissionSource, 'self::SYSTEMS_ADMIN_READ'),
    'legacy Systems consultation key remains cataloged but is not the Portal ACL entry prerequisite');

$catalogConstant = (new ReflectionClass(ChecadorPermissionGrantAdminService::class))->getReflectionConstant('CATALOG');
$catalog = $catalogConstant === false ? [] : $catalogConstant->getValue();
$assert(is_array($catalog[$key] ?? null) && ($catalog[$key]['positions'] ?? []) === [25],
    'the existing capabilities panel exposes consultation only to the canonical Systems position');

$assert(str_contains($systemsMethodSource, 'SYSTEMS_PUESTO_ID')
    && str_contains($systemsMethodSource, 'ModuloDptoOperativoService::getPermiso')
    && str_contains($systemsMethodSource, '$parentAccess')
    && str_contains($systemsMethodSource, '$submenu')
    && !str_contains($systemsMethodSource, 'SYSTEMS_ADMIN_READ')
    && !str_contains($systemsMethodSource, 'resolveEffectiveGrantAt('),
    'active Systems access follows effective Portal3 parent/submodule ACL without an individual Checador grant');

$assert(str_contains($accessSource, 'positiveIdList($moduleConfig->estaciones_soportadas)')
    && str_contains($accessSource, 'positiveIdList($moduleConfig->departamentos_soportados)')
    && str_contains($accessSource, 'if ($moduleConfig === null || (bool) $moduleConfig->allow_all)')
    && str_contains($systemsMethodSource, 'MultiestacionService::getConfig($user)')
    && str_contains($systemsMethodSource, 'array_intersect($supportedStationIds, $explicitStationIds)')
    && str_contains($systemsMethodSource, "positiveIdList(\$multiStation['departamentos_localidades'])")
    && str_contains($accessSource, 'MultiestacionUsuario::query()')
    && str_contains($accessSource, 'MultiestacionPuesto::query()'),
    'scope intersects the active Checador station selector, explicit multi-station allowlist separately from locality departments');

$assert(str_contains($accessSource, 'mapStationIdsToUniqueLocalities($activeStationIds)')
    && str_contains($accessSource, 'count($stationWorkplaces) !== count($activeStationIds)')
    && str_contains($accessSource, 'requested_station_out_of_scope'),
    'active stations must map uniquely to canonical RH localities and requested locality is rechecked');

$assert(str_contains($accessSource, "['entry', 'daily-attendance', 'module-context']")
    && str_contains($accessSource, ': self::authorize($requestedLocalityId)')
    && !str_contains($accessSource, "'schedule-write'")
    && !str_contains($accessSource, "'incidence-write'"),
    'the separate consultation resolver has a closed read-only surface allowlist');

$assert(str_contains($moduleStationSource, "authorizeAdministrativeConsultation(null, 'module-context')")
    && str_contains($moduleStationSource, 'authorizeAdministrativeConsultation($localityId, \'module-context\')'),
    'the existing Checador selector and session context revalidate the same scoped access');

$assert(str_contains($moduleContextSource, 'authorizeAdministrativeConsultation($selectedId, \'module-context\')')
    && str_contains($moduleContextSource, 'session_write_close()'),
    'the existing context POST accepts only a server-authorized selected locality');

$assert(str_contains($checadorControllerSource, 'authorizeSystemsAdministrativeRead()')
    && str_contains($checadorControllerSource, "'systemsAdministrativeReadOnly' => \$systemsAdministrativeReadOnly")
    && str_contains($checadorControllerSource, '$workspace === \'daily-attendance\''),
    'direct module entry works while the Systems fallback is limited to Asistencia del día');

$assert(str_contains($checadorControllerSource, 'private function buildSystemsModuleNavigation(?int $workplaceId)')
    && str_contains($checadorControllerSource, 'authorizeScheduling($workplaceId, \'leer\')')
    && str_contains($checadorControllerSource, 'authorizeShiftTemplateCatalogRead($workplaceId)')
    && str_contains($checadorControllerSource, "'/configuracion/checador/permisos-capacidades'"),
    'Systems navigation reuses existing attendance, schedule, configuration and independently authorized grants screens');

$assert(str_contains($dailyViewSource, '$systemsAdministrativeReadOnly = ($systemsAdministrativeReadOnly ?? false) === true;')
    && str_contains($dailyViewSource, 'if (!$systemsAdministrativeReadOnly):')
    && str_contains($dailyViewSource, 'Ver detalle'),
    'daily attendance keeps read-only detail but hides journey, report and incidence navigation for Systems');

$assert(str_contains($homeSource, 'withSystemsChecadorCard(')
    && str_contains($homeSource, 'authorizeSystemsAdministrativeRead()')
    && str_contains($homeSource, "'nombre' => 'Checador'")
    && str_contains($homeSource, "'editar' => 0"),
    'Home card is rendered only from the effective Systems resolver and carries no write ACL');

$homeMethod = new ReflectionMethod(HomeController::class, 'withSystemsChecadorCard');
$homeMethod->setAccessible(true);
$route = '/departamento-operativo/recursos-humanos/checador';
$withCard = $homeMethod->invoke(null, [
    'documentos' => ['nombre' => 'Documentos', 'ruta' => '/documentos', 'icono' => 'ti-file', 'leer' => 1],
], ['allowed' => true, 'read_only' => true, 'workplaces' => [['id' => 101, 'nombre' => 'Esmegas']]]);
$withoutCard = $homeMethod->invoke(null, [
    'documentos' => ['nombre' => 'Documentos', 'ruta' => '/documentos', 'icono' => 'ti-file', 'leer' => 1],
], ['allowed' => false, 'read_only' => true, 'workplaces' => []]);
$assert(($withCard[$key]['ruta'] ?? null) === $route
    && ($withCard[$key]['leer'] ?? 0) === 1
    && count(array_filter($withCard, static fn(array $item): bool => ($item['ruta'] ?? '') === $route)) === 1
    && !isset($withoutCard[$key]),
    'Home shows one institutional Checador card only for an allowed nonempty scope');

$assert(str_contains($checadorControllerSource, 'Breadcrumb::add(\'Checador\', \'\')')
    && str_contains($homeSource, 'View::render(\'home/index\', $data, \'main\')')
    && !str_contains($homeSource, 'Auth::login('),
    'navigation keeps the existing authenticated identity, Home layout and Checador route');

$assert(str_contains($accessSource, 'public static function authorize(?int $requestedLocalityId = null)')
    && !str_contains(substr($accessSource, strpos($accessSource, 'public static function authorize(?int'), 600), 'authorizeSystemsAdministrativeRead'),
    'the common Checador resolver remains the authorization boundary for existing writes');

$assert(str_contains($accessSource, 'self::lifecyclePositionAllows($positionId, $lifecycleAction)')
    && str_contains($accessSource, 'self::authorize($requestedLocalityId)')
    && str_contains($accessSource, 'ChecadorV2PermissionService::SCHEDULE_EDIT'),
    'M06 and schedule write paths retain their independent position, capability and scope checks');

$assert(str_contains($accessSource, 'ChecadorV2PermissionService::REMOTE_ATTENDANCE_MANAGE')
    && str_contains($accessSource, 'authorizeSystemsRemoteAttendance')
    && !str_contains(substr($accessSource, strpos($accessSource, 'public static function authorizeSystemsAdministrativeRead'), 5200), 'REMOTE_ATTENDANCE_MANAGE'),
    'the new consultation capability is separate from Asistencia remota');

$assert(str_contains($grantAdminSource, 'if (!$this->targetIsInScope($actorId, $principalType, $principalId, $target[\'position_id\']))')
    && str_contains($grantAdminSource, 'actor_privilege_expansion')
    && str_contains($grantAdminSource, 'private function targetIsInScope'),
    'capability administration retains target scope, self-grant prevention and actor timeline protections');

$assert(!str_contains($systemsMethodSource, 'systemsDepartmentPolicy(')
    && !str_contains($systemsMethodSource, 'REMOTE_ATTENDANCE_MANAGE')
    && !str_contains($systemsMethodSource, 'isSystemsDepartmentPositionName'),
    'Systems read authorization uses neither identity names nor the remote-attendance grant');

$dispatcher = FastRoute\simpleDispatcher(require $root . '/routes/web.php');
$entry = $dispatcher->dispatch('GET', $route);
$attendance = $dispatcher->dispatch('GET', $route . '/asistencia');
$assert(($entry[0] ?? null) === FastRoute\Dispatcher::FOUND
    && ($attendance[0] ?? null) === FastRoute\Dispatcher::FOUND
    && !str_contains($moduleContextSource, 'ModuloService::guardarEnSesion'),
    'implementation reuses the existing authenticated routes without creating a general RH grant');

$assert(str_contains((string) file_get_contents($root . '/app/Controllers/HomeController.php'), 'homeCard((int) (Auth::id() ?? 0))')
    && str_contains($homeSource, 'authorizeRemoteAttendance()')
    && !str_contains($checadorControllerSource, 'authorizeSystemsRemoteAttendance'),
    'existing Mi asistencia and remote Home authorization remain separate from Systems Checador');

printf("SUMMARY %d PASS / %d FAIL\n", $passes, $fails);
exit($fails === 0 ? 0 : 1);
