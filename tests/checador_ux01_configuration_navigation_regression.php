<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
\App\Core\Session::init();

$passed = 0;
$failed = 0;

function ux01_assert(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  [OK] {$label}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}\n";
    }
}

echo "=== UX-01 Main Menu, 6-Group Configuration & AUTH-04 Visual Fixes Regression ===\n";

// 1. Main menu renders 3 groups (Operación, Supervisión y reportes, Administración), highlights Asistencia del día, and removes Configuración de periodos
$base = '/departamento-operativo/recursos-humanos/checador';
$directorModules = [
    ['label' => 'Asistencia del día', 'description' => 'Consulta checadas.', 'utility' => 'Personal · Marcaciones · Incidencias', 'icon' => 'ti-calendar-check', 'href' => $base . '/asistencia', 'available' => true],
    ['label' => 'Asistencia por periodo', 'description' => 'Periodo.', 'utility' => 'Periodo · Resultados', 'icon' => 'ti-calendar-week', 'href' => $base . '/asistencia-semanal', 'available' => true],
    ['label' => 'Programación de horarios', 'description' => 'Turnos.', 'utility' => 'Turnos · Descansos', 'icon' => 'ti-calendar-week', 'href' => $base . '/programacion-semanal', 'available' => true],
    ['label' => 'Configuración de periodos', 'description' => 'Periodicidad.', 'utility' => 'Periodicidad · Vigencia', 'icon' => 'ti-calendar-cog', 'href' => $base . '/configuracion-periodos', 'available' => true],
    ['label' => 'Horarios y turnos', 'description' => 'Plantillas.', 'utility' => 'Plantillas · Vigencias', 'icon' => 'ti-clock-hour-4', 'href' => $base . '/horarios-turnos', 'available' => true],
    ['label' => 'Jornadas laborales', 'description' => 'Jornadas.', 'utility' => 'Jornadas · Horas', 'icon' => 'ti-clipboard-check', 'href' => $base . '/jornadas', 'available' => true],
    ['label' => 'Incidencias', 'description' => 'Incidencias.', 'utility' => 'Registros · Estados', 'icon' => 'ti-alert-circle', 'href' => $base . '/incidencias', 'available' => true],
    ['label' => 'Reportes de asistencia', 'description' => 'Reportes.', 'utility' => 'Horas · XLSX', 'icon' => 'ti-file-report', 'href' => $base . '/reporte', 'available' => true],
    ['label' => 'Nómina y asistencia', 'description' => 'Nómina.', 'utility' => 'Periodos · Horas', 'icon' => 'ti-scale', 'href' => $base . '/comparacion-nomina', 'available' => true],
    ['label' => 'Planeación de cobertura', 'description' => 'Cobertura.', 'utility' => 'Cobertura · Simulación', 'icon' => 'ti-chart-infographic', 'href' => $base . '/planeacion-cobertura', 'available' => true],
    ['label' => 'Auditoría del Checador', 'description' => 'Auditoría.', 'utility' => 'Control · Evidencia', 'icon' => 'ti-shield-check', 'href' => $base . '/auditoria', 'available' => true],
    ['label' => 'Configuración', 'description' => 'Configuración.', 'utility' => 'Reglas · Lectores', 'icon' => 'ti-settings', 'href' => $base . '/configuracion', 'available' => true],
];
$directorTemporaryRead = \App\Services\ChecadorTemporaryAccessInheritedPolicy::allows(
    13,
    'leer',
    true,
    true,
    true,
    ['leer' => 1, 'editar' => 1],
    []
);
$encargadoTemporaryRead = \App\Services\ChecadorTemporaryAccessInheritedPolicy::allows(
    6,
    'leer',
    true,
    true,
    true,
    ['leer' => 1, 'editar' => 1],
    []
);
$directorTemporaryEdit = \App\Services\ChecadorTemporaryAccessInheritedPolicy::allows(
    13,
    'editar',
    true,
    true,
    true,
    ['leer' => 1, 'editar' => 1],
    []
);
$directorModules[] = ['label' => 'PIN temporal', 'description' => 'Consulta solicitudes.', 'utility' => 'Solicitudes · Accesos', 'icon' => 'ti-key', 'href' => $base . '/acceso-temporal', 'available' => $directorTemporaryRead];

$renderIndex = static function (array $modules): string {
    $moduleNavigation = $modules;
    $isModuleDirectory = true;
    $requiresExplicitWorkplaceSelection = false;
    $selectedWorkplaceId = 1;
    ob_start();
    require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/index.php';
    return (string) ob_get_clean();
};

$directorIndexHtml = $renderIndex($directorModules);
ux01_assert(str_contains($directorIndexHtml, 'data-checador-featured-card') && str_contains($directorIndexHtml, 'Asistencia del día'), 'Main Menu: Highlights Asistencia del día as featured access');
ux01_assert(str_contains($directorIndexHtml, 'data-checador-menu-group="operacion"')
    && str_contains($directorIndexHtml, 'data-checador-menu-group="supervision"')
    && str_contains($directorIndexHtml, 'data-checador-menu-group="administracion"'), 'Main Menu: Renders all three functional groups (Operación, Supervisión y reportes, Administración)');
ux01_assert(!str_contains($directorIndexHtml, '/configuracion-periodos') && !str_contains($directorIndexHtml, 'Configuración de periodos'), 'Main Menu: Relocates Configuración de periodos out of main menu');
ux01_assert($directorTemporaryRead && str_contains($directorIndexHtml, 'href="' . $base . '/acceso-temporal"'), 'Dirección sees read-only PIN access when the effective temporary-access ACL allows it');
ux01_assert($encargadoTemporaryRead && !$directorTemporaryEdit, 'Temporary-access policy keeps Encargado read eligibility and denies Dirección edit access');
ux01_assert(strpos($directorIndexHtml, 'data-checador-menu-group="administracion"') < strpos($directorIndexHtml, '/horarios-turnos'), 'Main Menu: Separates Horarios y turnos (permanent catalog) into Administración');
ux01_assert(strpos($directorIndexHtml, 'data-checador-menu-group="operacion"') < strpos($directorIndexHtml, '/programacion-semanal')
    && strpos($directorIndexHtml, '/programacion-semanal') < strpos($directorIndexHtml, 'data-checador-menu-group="supervision"'), 'Main Menu: Keeps Programación de horarios in Operación');

// 2. Encargado navigation shares identical structure and respects effective permissions
$encargadoModules = [
    ['label' => 'Asistencia del día', 'description' => 'Consulta checadas.', 'utility' => 'Personal · Marcaciones', 'icon' => 'ti-calendar-check', 'href' => $base . '/asistencia', 'available' => true],
    ['label' => 'Programación de horarios', 'description' => 'Turnos.', 'utility' => 'Turnos · Descansos', 'icon' => 'ti-calendar-week', 'href' => $base . '/programacion-semanal', 'available' => true],
    ['label' => 'PIN temporal', 'description' => 'PIN.', 'utility' => 'Solicitudes · Accesos', 'icon' => 'ti-key', 'href' => $base . '/acceso-temporal', 'available' => true],
    ['label' => 'Reportes de asistencia', 'description' => 'Reportes.', 'utility' => 'Horas · XLSX', 'icon' => 'ti-file-report', 'href' => $base . '/reporte', 'available' => true],
    ['label' => 'Configuración', 'description' => 'Configuración.', 'utility' => 'Reglas · Lectores', 'icon' => 'ti-settings', 'href' => $base . '/configuracion', 'available' => true],
];
$encargadoIndexHtml = $renderIndex($encargadoModules);
ux01_assert(str_contains($encargadoIndexHtml, 'data-checador-menu-group="operacion"')
    && str_contains($encargadoIndexHtml, '/acceso-temporal')
    && !str_contains($encargadoIndexHtml, '/auditoria')
    && !str_contains($encargadoIndexHtml, '/planeacion-cobertura'), 'Encargado Menu: Shares 3-group structure while showing only authorized modules');

// 3. Configuration renders 6-group hub cleanly, relocates legacy reader to secondary tab, and preserves all functional elements
$renderConfig = static function (array $overrides = []): string {
    $selectedWorkplaceId = 1;
    $selectedWorkplaceName = 'Interlomas';
    $workerId = null;
    $date = '';
    $demoMode = false;
    $canReadScheduling = $overrides['canReadScheduling'] ?? true;
    $canConfigurePeriods = $overrides['canConfigurePeriods'] ?? true;
    $canReadScheduleHistory = $overrides['canReadScheduleHistory'] ?? true;
    $canReadResponsibilities = $overrides['canReadResponsibilities'] ?? true;
    $canConfigureResponsibilities = $overrides['canConfigureResponsibilities'] ?? true;
    $temporaryAccessAvailable = true;
    $m11ConfigurationWritesEnabled = true;
    $attendancePolicyWritesEnabled = true;
    $canEditIncidenceAuthorizationRules = $overrides['canEditIncidenceAuthorizationRules'] ?? true;
    $capabilityGrantAccess = $overrides['capabilityGrantAccess'] ?? ['can_read' => true, 'can_write' => true];
    $configuration = [
        'status' => 'ready',
        'workplace_id' => 1,
        'workplace_kind' => 'station',
        'permissions' => [
            'policy_read' => true, 'policy_edit' => true,
            'positions_read' => $overrides['positions_read'] ?? true, 'positions_edit' => $overrides['positions_read'] ?? true,
            'reader_profile_read' => true, 'reader_profile_edit' => true,
            'device_read' => true,
        ],
        'policy' => ['status' => 'ready', 'data' => [
            'workplace_id' => 1, 'current_local_date' => '2026-12-15', 'timezone_id' => 'America/Mexico_City',
            'status' => 'VERSIONED',
            'policy' => ['id' => 1, 'workplace_id' => 1, 'policy_version' => 2, 'effective_from_local_date' => '2026-12-01', 'retardo_tolerance_minutes' => 15, 'incidence_deadline_days' => 5],
            'history' => [],
        ]],
        'positions' => ['status' => 'current_catalog', 'items' => [['id' => 6, 'name' => 'Encargado']]],
        'reader_profiles' => ['status' => 'station_scoped', 'items' => [['id' => 1, 'usuario' => 'Sensor6003']]],
        'device_auth' => ['status' => 'ready', 'completeness' => 'COMPLETE', 'read_at_utc' => '2026-12-15T12:00:00Z', 'items' => []],
        'audit_history' => ['status' => 'ready', 'items' => [], 'pagination' => []],
    ];
    $deviceLink = ['ok' => true, 'status' => 'ready', 'can_manage' => true, 'items' => [[
        'device' => ['id' => 1, 'name' => 'Lector Principal', 'persisted_status' => 'ACTIVE'],
        'station' => ['id' => 1, 'name' => 'Interlomas'],
        'link_status' => 'LINKED',
        'biometric_grant_status' => 'AUTHORIZED',
        'last_linked_at_utc' => '2026-12-10 12:00:00',
        'pending_token_expires_at_utc' => null,
    ]]];
    $persistedIncidencePolicy = ['status' => 'ready', 'policy' => ['policy_version' => 2, 'effective_from_local_date' => '2026-12-01', 'incidence_authorization_rules' => ['VACATION' => true]]];
    $administrativePinPanel = ['ok' => true, 'state' => 'ready', 'devices' => [], 'history' => [], 'can_issue' => false, 'can_revoke' => false];
    ob_start();
    require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/configuration.php';
    return (string) ob_get_clean();
};

$dirCfgHtml = $renderConfig();
foreach (['periodos-laborales', 'horarios-turnos', 'reglas-asistencia', 'responsabilidades-administrativas', 'permisos-capacidades', 'lectores-biometricos'] as $groupId) {
    ux01_assert(str_contains($dirCfgHtml, 'data-checador-config-group="' . $groupId . '"'), "Configuration Hub: Group '{$groupId}' present");
}
ux01_assert(str_contains($dirCfgHtml, 'id="checador-configuration-directory"') && str_contains($dirCfgHtml, "activeSection: 'directory'"), 'Configuration Hub: Defaults to 6-group executive directory instead of long stacked wall');
ux01_assert(str_contains($dirCfgHtml, 'href="/departamento-operativo/recursos-humanos/checador/configuracion-periodos"'), 'Configuration Hub: Periodos laborales links to institutional period configuration route');
ux01_assert(str_contains($dirCfgHtml, 'href="/departamento-operativo/recursos-humanos/checador/horarios-turnos"'), 'Configuration Hub: Horarios y turnos link is available when the route read gate permits access');
ux01_assert(str_contains($dirCfgHtml, 'href="/departamento-operativo/recursos-humanos/checador/configuracion/responsabilidades"'), 'Configuration Hub: Responsabilidades administrativas links to AUTH-04 workspace');
ux01_assert(str_contains($dirCfgHtml, 'href="/departamento-operativo/recursos-humanos/checador/configuracion/permisos-capacidades"'), 'Configuration Hub: Permisos y capacidades links to certified grant administrator');
ux01_assert(str_contains($dirCfgHtml, 'href="/departamento-operativo/recursos-humanos/checador/acceso-temporal?workplace_id=1"')
    && !str_contains($dirCfgHtml, '#temporary-access-heading')
    && !str_contains($dirCfgHtml, 'Consultar en asistencia diaria'), 'Temporary access CTA opens the dedicated authorized workspace with locality context');
ux01_assert(str_contains($dirCfgHtml, 'Credenciales anteriores') && str_contains($dirCfgHtml, "readersTab === 'legacy'") && str_contains($dirCfgHtml, 'Sensor6003'), 'Configuration Readers: Legacy reader profile (Sensor6003) preserved in secondary tab without technical jargon');
ux01_assert(str_contains($dirCfgHtml, 'dropdown-menu dropdown-menu-end') && str_contains($dirCfgHtml, 'Revocar lector'), 'Configuration Readers: Device row uses compact Modernize dropdown actions');
ux01_assert(!str_contains(strip_tags($dirCfgHtml), 'M11'), 'Configuration Hygiene: Removes visible M11 technical jargon');
ux01_assert(substr_count($dirCfgHtml, '<table ') === substr_count($dirCfgHtml, 'data-portal-table-selection="false"'), 'Configuration Tables: All tables opt out of saturated blue row selection');
ux01_assert(substr_count($dirCfgHtml, '<form class="modal-content"') === 2, 'Configuration Modals: Attendance policy and reader profile modals use scrollable <form class="modal-content">');

// 4. Encargado configuration respects restricted groups (no period edit link, no capability grant link, no positions tab)
$encCfgHtml = $renderConfig([
    'canConfigurePeriods' => false,
    'capabilityGrantAccess' => ['can_read' => false, 'can_write' => false],
    'positions_read' => false,
    'canEditIncidenceAuthorizationRules' => false,
]);
ux01_assert(!str_contains($encCfgHtml, 'href="/departamento-operativo/recursos-humanos/checador/configuracion-periodos"'), 'Encargado Config: Periodos laborales route is not linked');
ux01_assert(!str_contains($encCfgHtml, 'data-checador-config-group="periodos-laborales"'), 'Encargado Config: Periodos laborales card is fully hidden');
ux01_assert(!str_contains(mb_strtolower(strip_tags($encCfgHtml)), 'periodos laborales'), 'Encargado Config: hidden period feature is not described in visible summary copy');
ux01_assert(!str_contains($encCfgHtml, 'href="/departamento-operativo/recursos-humanos/checador/configuracion/permisos-capacidades"') && !str_contains($encCfgHtml, 'id="checador-capability-grants"'), 'Encargado Config: Permisos y capacidades hidden cleanly without edit grant');
ux01_assert(!str_contains($encCfgHtml, 'id="people-positions"'), 'Encargado Config: Positions catalog hidden without grant');

$readOnlyConfigHtml = $renderConfig([
    'canConfigurePeriods' => false,
    'canReadScheduleHistory' => false,
    'canReadResponsibilities' => true,
    'canConfigureResponsibilities' => false,
    'capabilityGrantAccess' => ['can_read' => true, 'can_write' => false],
]);
ux01_assert(!str_contains($readOnlyConfigHtml, 'href="/departamento-operativo/recursos-humanos/checador/horarios-turnos"'), 'Configuration Hub: Horarios y turnos CTA is hidden when its route read gate denies access');
ux01_assert(str_contains($readOnlyConfigHtml, 'href="/departamento-operativo/recursos-humanos/checador/configuracion/responsabilidades"')
    && str_contains($readOnlyConfigHtml, 'Solo consulta'), 'Configuration Hub: Responsibilities and capabilities distinguish read-only access from administration');
ux01_assert(str_contains($readOnlyConfigHtml, 'href="/departamento-operativo/recursos-humanos/checador/configuracion/permisos-capacidades"'), 'Configuration Hub: Read-only capability access is visible because the GET route permits it');

$deniedConfigHtml = $renderConfig([
    'canReadResponsibilities' => false,
    'canReadScheduleHistory' => false,
    'canConfigurePeriods' => false,
    'capabilityGrantAccess' => ['can_read' => false, 'can_write' => false],
]);
ux01_assert(!str_contains($deniedConfigHtml, 'href="/departamento-operativo/recursos-humanos/checador/configuracion/responsabilidades"')
    && !str_contains($deniedConfigHtml, 'href="/departamento-operativo/recursos-humanos/checador/configuracion/permisos-capacidades"'), 'Configuration Hub: Denied read routes have no clickable cards');
$writeOnlyConfigHtml = $renderConfig([
    'canReadResponsibilities' => false,
    'canConfigurePeriods' => false,
    'capabilityGrantAccess' => ['can_read' => false, 'can_write' => true],
]);
ux01_assert(!str_contains($writeOnlyConfigHtml, 'href="/departamento-operativo/recursos-humanos/checador/configuracion/permisos-capacidades"'), 'Configuration Hub: write-only capability grant does not expose a GET route that requires can_read');

$checadorSource = (string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php');
$navigationBuilderStart = strpos($checadorSource, 'private function buildModuleNavigation(');
$navigationBuilderEnd = strpos($checadorSource, 'private function renderDashboardWorkspace(', $navigationBuilderStart === false ? 0 : $navigationBuilderStart);
$navigationBuilder = $navigationBuilderStart !== false && $navigationBuilderEnd !== false
    ? substr($checadorSource, $navigationBuilderStart, $navigationBuilderEnd - $navigationBuilderStart)
    : '';
ux01_assert(str_contains($navigationBuilder, '\'available\' => $temporaryRead,')
    && !str_contains($navigationBuilder, 'if ($isOperationsDirector)'), 'Dashboard PIN visibility follows the effective temporary-access read ACL without a position-only filter');
ux01_assert(str_contains($navigationBuilder, "'available' => \$scheduleRead || \$m04TemplateRead"), 'Dashboard Horarios y turnos visibility follows both read gates accepted by its route');
ux01_assert(str_contains($navigationBuilder, "'available' => !empty(\$periodConfigurationAccess['allowed'])"), 'Dashboard period configuration visibility follows the position-and-scope route gate');

$configurationBreadcrumbContracts = [
    __DIR__ . '/../app/Controllers/ChecadorPayrollPeriodConfigurationController.php' => "Breadcrumb::add('Configuración', '/departamento-operativo/recursos-humanos/checador/configuracion');",
    __DIR__ . '/../app/Controllers/ChecadorResponsibilityController.php' => "Breadcrumb::add('Configuración', '/departamento-operativo/recursos-humanos/checador/configuracion');",
    __DIR__ . '/../app/Controllers/ChecadorController.php' => "Breadcrumb::add('Configuración', '/departamento-operativo/recursos-humanos/checador/configuracion');",
];
foreach ($configurationBreadcrumbContracts as $path => $breadcrumb) {
    $source = file_get_contents($path) ?: '';
    ux01_assert(str_contains($source, $breadcrumb), 'Configuration subroute backend breadcrumb includes Configuración: ' . basename($path));
}

// 5. UX-01-FIX-02: Breadcrumb hierarchy and unified button system across ALL Configuration subviews
$periodControllerSrc = (string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorPayrollPeriodConfigurationController.php');
$respControllerSrc = (string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorResponsibilityController.php');
$checadorControllerSrc = (string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php');

$cfgBreadcrumb = "Breadcrumb::add('Configuración', '/departamento-operativo/recursos-humanos/checador/configuracion');";
ux01_assert(str_contains($periodControllerSrc, $cfgBreadcrumb) && str_contains($periodControllerSrc, "Breadcrumb::add('Periodos laborales', '')"), 'Breadcrumbs: Periodos laborales includes Configuración parent');
ux01_assert(str_contains($respControllerSrc, $cfgBreadcrumb) && str_contains($respControllerSrc, "Breadcrumb::add('Responsabilidades administrativas', '')"), 'Breadcrumbs: Responsabilidades administrativas includes Configuración parent');
ux01_assert(str_contains($checadorControllerSrc, $cfgBreadcrumb . "\n            Breadcrumb::add('Horarios y turnos', '');"), 'Breadcrumbs: Horarios y turnos includes Configuración parent');
ux01_assert(str_contains($checadorControllerSrc, "Breadcrumb::add('Permisos y capacidades', '/departamento-operativo/recursos-humanos/checador/configuracion/permisos-capacidades')"), 'Breadcrumbs: Permisos y capacidades detail includes Configuración and parent link');

$configViews = [
    'configuration.php' => __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/configuration.php',
    'configuration-responsibilities.php' => __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/configuration-responsibilities.php',
    'payroll-period-configuration.php' => __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/payroll-period-configuration.php',
    'configuration-capabilities.php' => __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/configuration-capabilities.php',
    'schedule-history.php' => __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/schedule-history.php',
];
foreach ($configViews as $name => $path) {
    $src = (string) file_get_contents($path);
    ux01_assert(!str_contains($src, 'btn-outline-secondary') && !str_contains($src, 'btn-outline-dark'), "Buttons ({$name}): Zero inconsistent btn-outline-secondary/dark classes");
    ux01_assert(!str_contains($src, 'Volver a configuración'), "Buttons ({$name}): Consistent capitalization 'Volver a Configuración'");
    ux01_assert(str_contains($src, 'btn btn-sm btn-light border text-body fw-semibold'), "Buttons ({$name}): Uses unified institutional back-navigation button style");
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
