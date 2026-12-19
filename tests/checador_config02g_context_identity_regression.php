<?php

declare(strict_types=1);

$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $label) use (&$passes, &$fails): void {
    if ($condition) {
        echo "PASS {$label}\n";
        $passes++;
    } else {
        echo "FAIL {$label}\n";
        $fails++;
    }
};

$controller = (string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php');
$service = (string) file_get_contents(__DIR__ . '/../app/Services/ChecadorPermissionGrantAdminService.php');
$selectorService = (string) file_get_contents(__DIR__ . '/../app/Services/ModuleStationService.php');
$contextController = (string) file_get_contents(__DIR__ . '/../app/Controllers/ModuleContextController.php');
$view = (string) file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/configuration-capabilities.php');
$layout = (string) file_get_contents(__DIR__ . '/../app/Views/layouts/departamento-operativo.php');
$styles = (string) file_get_contents(__DIR__ . '/../public/assets/css/styles.css');

$assert(str_contains($controller, "'moduleStationKey' => ChecadorAccessService::MODULE_KEY")
    && str_contains($controller, "asset('js/core/module-station-selector.js')"),
    'capability admin uses the shared Checador locality selector and its existing JavaScript');
$assert(str_contains($selectorService, 'if ($moduleKey === ChecadorAccessService::MODULE_KEY)')
    && str_contains($selectorService, 'ChecadorAccessService::authorize()')
    && str_contains($selectorService, "'station_workplaces'"),
    'shared selector options originate only from the server-authorized Checador locality scope');
$assert(str_contains($contextController, 'ChecadorAccessService::authorize($selectedId)')
    && str_contains($contextController, 'seleccionado no está autorizado')
    && str_contains($contextController, 'ModuleStationService::setContext'),
    'changing the selected locality revalidates scope before updating session context');
$assert(str_contains($controller, 'selectedWorkplaceName')
    && str_contains($view, 'Estación seleccionada para consulta:')
    && str_contains($view, 'Las concesiones de capacidades se administran globalmente.'),
    'the selected locality is presented as context without changing global grant scope');

$directory = [
    'ok' => true,
    'positions' => [
        ['id' => 6, 'name' => 'Encargado', 'can_manage' => true, 'read_only_reason' => null],
        ['id' => 13, 'name' => 'Dirección de Operaciones', 'can_manage' => false, 'read_only_reason' => 'own_position'],
    ],
    'users' => [],
    'history' => ['status' => 'ready', 'items' => []],
];
$actorAccess = ['can_read' => true, 'can_write' => true];
$principalType = null;
$principalId = null;
$capabilitiesPanel = null;
$capabilitiesFeedback = null;
$selectedWorkplaceName = 'Interlomas';
$workplaceTimezone = 'America/Mexico_City';
ob_start();
require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/configuration-capabilities.php';
$html = (string) ob_get_clean();
$assert(str_contains($html, 'Interlomas')
    && str_contains($html, 'Las concesiones de capacidades se administran globalmente.'),
    'rendered directory identifies the locality context and states the global-grant scope');
$assert(str_contains($html, 'Dirección de Operaciones')
    && str_contains($html, 'Solo consulta')
    && str_contains($html, 'No puedes administrar tu propio puesto.')
    && str_contains($html, '/permisos-capacidades/puestos/13'),
    'position 13 remains consultable in read-only mode with a specific self-assignment explanation');

$assert(str_contains($layout, '$portalIdentity[\'full_name\']') && str_contains($layout, '$portalIdentity[\'position_name\']')
    && str_contains($layout, '$profileAvatarUrl') && str_contains($layout, 'data-action="logout"')
    && str_contains($layout, 'htmlspecialchars($profileName') && str_contains($layout, 'htmlspecialchars($profilePosition'),
    'shared layout renders the authenticated name, position, avatar, and logout with escaped identity text');
$assert(str_contains($styles, 'body[data-sidebartype="mini-sidebar"] .left-sidebar .fixed-profile .john-title')
    && str_contains($styles, 'Keep the authenticated identity readable in the compact sidebar'),
    'compact sidebar styles retain readable name and position instead of collapsing the identity text');
$assert(str_contains($service, "'workplace_id' => null")
    && str_contains($service, '$this->targetIsInScope($actorId, $principalType, $principalId, $target[\'position_id\'])'),
    'grant writes remain global and server-side self-assignment checks remain in the write path');

echo "CONFIG02G_RESULT " . json_encode(['passed' => $passes, 'failed' => $fails], JSON_UNESCAPED_SLASHES) . PHP_EOL;
exit($fails === 0 ? 0 : 1);
