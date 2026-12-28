<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Controllers\HomeController;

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

$method = new ReflectionMethod(HomeController::class, 'withRemoteAttendanceCard');
$method->setAccessible(true);
$route = '/departamento-operativo/recursos-humanos/checador/asistencia-remota';
$permission = App\Services\ChecadorV2PermissionService::REMOTE_ATTENDANCE_MANAGE;
$baseModules = [
    'documentos' => ['nombre' => 'Documentos', 'ruta' => '/documentos', 'icono' => 'ti-file', 'leer' => 1],
    'legacy-remote' => ['nombre' => 'Acceso obsoleto', 'ruta' => $route, 'icono' => 'ti-device-mobile-message', 'leer' => 1],
];

$allowedModules = $method->invoke(null, $baseModules, [
    'allowed' => true,
    'workplaces' => [['id' => 1, 'nombre' => 'Interlomas'], ['id' => 9, 'nombre' => 'Autolavado']],
]);
$remoteCard = $allowedModules[$permission] ?? null;
$assert(is_array($remoteCard)
    && ($remoteCard['nombre'] ?? null) === 'Asistencia remota'
    && ($remoteCard['ruta'] ?? null) === $route
    && ($remoteCard['leer'] ?? 0) === 1
    && !str_contains((string) ($remoteCard['ruta'] ?? ''), 'workplace_id='),
    'effective capability plus authorized scope adds one Home card without fixing a workplace');
$assert(isset($allowedModules['documentos']) && count(array_filter($allowedModules, static fn($module): bool => is_array($module) && ($module['ruta'] ?? null) === $route)) === 1,
    'existing Home cards remain and a legacy remote route is replaced without duplication');

$deniedModules = $method->invoke(null, $baseModules, ['allowed' => false, 'workplaces' => [['id' => 1]]]);
$assert(!isset($deniedModules[$permission]) && !array_filter($deniedModules, static fn($module): bool => is_array($module) && ($module['ruta'] ?? null) === $route),
    'denied effective capability removes stale remote Home navigation');
$emptyScopeModules = $method->invoke(null, $baseModules, ['allowed' => true, 'workplaces' => []]);
$assert(!isset($emptyScopeModules[$permission]), 'empty authorized scope does not render the Home card');

$modulousuario = $allowedModules;
$conteoSolicitudesHome = [];
$passwordCumpleRequisitos = null;
$tutorialDisponible = false;
ob_start();
require __DIR__ . '/../app/Views/home/index.php';
$renderedHome = (string) ob_get_clean();
$assert(str_contains($renderedHome, 'class="card body-container-do overflow-hidden card-hover shadow-sm"')
    && str_contains($renderedHome, 'href="' . $route . '"')
    && str_contains($renderedHome, 'Asistencia remota'),
    'Home renders the card through the existing institutional card template');

$homeController = file_get_contents(__DIR__ . '/../app/Controllers/HomeController.php') ?: '';
$assert(str_contains($homeController, 'ChecadorAccessService::authorizeRemoteAttendance()')
    && str_contains($homeController, 'View::render(\'home/index\', $data, \'main\')'),
    'HomeController uses the server-side Checador resolver and existing main layout');

$menuController = file_get_contents(__DIR__ . '/../app/Controllers/MenuController.php') ?: '';
$menuDoController = file_get_contents(__DIR__ . '/../app/Controllers/MenuDoController.php') ?: '';
$limitedAccess = file_get_contents(__DIR__ . '/../app/Services/LimitedPortalAccountAccessService.php') ?: '';
$assert(str_contains($homeController, 'LimitedPortalAccountAccessService::isLimited($userId)')
    && str_contains($homeController, "header('Location: /mi-asistencia', true, 303)")
    && str_contains($homeController, '$modulos = Session::get(\'permisos\')'),
    'limited employees redirect from Home to their attendance page while normal Home keeps its existing module collection');
$assert(str_contains($menuController, 'LimitedPortalAccountAccessService::isLimited($userId)')
    && str_contains($menuController, "'nombre' => 'Mi asistencia', 'ruta' => '/mi-asistencia'")
    && str_contains($menuController, 'MenuService::getMenuByUsuario'),
    'main sidebar exposes the employee shortcut while preserving standard menus for regular accounts');
$assert(str_contains($menuDoController, 'appendEmployeeAttendanceShortcut')
    && str_contains($menuDoController, "'ruta' => '/mi-asistencia'")
    && str_contains($limitedAccess, "'/menu'")
    && str_contains($limitedAccess, "'/mi-asistencia'"),
    'authenticated employee sidebar navigation remains available only through the limited-account allowlist and current eligibility');

printf("SUMMARY %d PASS / %d FAIL\n", $passes, $fails);
exit($fails === 0 ? 0 : 1);
