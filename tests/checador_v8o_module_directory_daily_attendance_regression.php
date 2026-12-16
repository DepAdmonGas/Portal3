<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $message) use (&$passes, &$fails): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $message . "\n";
    $condition ? $passes++ : $fails++;
};

$base = dirname(__DIR__);
$viewDir = $base . '/app/Views/departamento-operativo/2-recursos-humanos/checador/';
$controller = file_get_contents($base . '/app/Controllers/ChecadorController.php') ?: '';
$indexStart = strpos($controller, 'public function index(): void');
$indexEnd = $indexStart === false ? false : strpos($controller, 'public function dailyAttendance(): void', $indexStart);
$indexAction = $indexStart !== false && $indexEnd !== false ? substr($controller, $indexStart, $indexEnd - $indexStart) : '';
$routes = file_get_contents($base . '/routes/web.php') ?: '';
$layout = file_get_contents($base . '/app/Views/layouts/departamento-operativo.php') ?: '';
$themeCss = file_get_contents($base . '/public/assets/css/styles.css') ?: '';
$mainView = file_get_contents($viewDir . 'index.php') ?: '';
$dailyView = file_get_contents($viewDir . 'daily-attendance.php') ?: '';
$render = static function (string $view, array $vars) use ($viewDir): string {
    extract($vars, EXTR_SKIP);
    ob_start();
    require $viewDir . $view;
    return (string) ob_get_clean();
};

$cards = [
    ['Asistencia del día', 'Consulta las checadas, horarios y estado de asistencia del personal de tu estación.', 'Personal · Marcaciones · Incidencias', 'Ver asistencia'],
    ['Programación semanal', 'Consulta y organiza los turnos del personal de lunes a domingo.', 'Turnos · Descansos · Asignaciones', 'Ver programación'],
    ['Horarios y turnos', 'Revisa los horarios disponibles, las asignaciones vigentes y su historial.', 'Horarios · Vigencias · Historial', 'Consultar horarios'],
    ['Jornadas laborales', 'Consulta jornadas evaluadas, tiempos registrados y situaciones que requieren revisión.', 'Jornadas · Horas · Seguimiento', 'Consultar jornadas'],
    ['Incidencias', 'Revisa las incidencias del personal, su estado y el seguimiento de cada caso.', 'Registros · Estados · Historial', 'Ver incidencias'],
    ['Ajustes administrativos', 'Consulta los ajustes documentados y las referencias asociadas a las evaluaciones.', 'Referencias · Motivos · Consulta', 'Consultar ajustes'],
    ['PIN temporal', 'Consulta solicitudes de acceso temporal para trabajadores y su estado.', 'Solicitudes · Accesos · Seguimiento', 'Ver solicitudes'],
    ['Reportes', 'Consulta marcaciones por estación, trabajador y periodo, con opción de exportación.', 'Marcaciones · Filtros · CSV', 'Abrir reportes'],
    ['Comparación con Nómina', 'Revisa información de asistencia y referencias de nómina por trabajador y periodo.', 'Periodos · Referencias · Consulta', 'Ver comparación'],
    ['Configuración', 'Accede a la configuración de horarios, reglas de asistencia, puestos y lectores.', 'Horarios · Reglas · Personal · Lectores', 'Abrir configuración'],
];
$navigation = [];
foreach ($cards as $index => [$label, $description, $utility, $action]) {
    $navigation[] = [
        'label' => $label,
        'description' => $description,
        'utility' => $utility,
        'action' => $action,
        'icon' => 'ti-calendar-check',
        'href' => '/checador/modulo-' . $index . '?workplace_id=1',
        'available' => true,
    ];
}
$mainHtml = $render('index.php', [
    'moduleNavigation' => $navigation,
    'selectedWorkplaceId' => 1,
    'selectedWorkplaceName' => 'Centro de prueba & estación',
    'selectedWorkplaceKind' => 'Estación',
    'isModuleDirectory' => true,
]);
$unauthorizedNavigation = $navigation;
$unauthorizedNavigation[1]['available'] = false;
$unauthorizedNavigation[1]['unavailable'] = 'Disponible con autorización de lectura de programación.';
$unauthorizedHtml = $render('index.php', [
    'moduleNavigation' => $unauthorizedNavigation,
    'selectedWorkplaceId' => 1,
    'selectedWorkplaceName' => 'Centro de prueba & estación',
    'selectedWorkplaceKind' => 'Estación',
    'isModuleDirectory' => true,
]);
$unauthorizedFeaturedNavigation = $navigation;
$unauthorizedFeaturedNavigation[0]['available'] = false;
$unauthorizedFeaturedHtml = $render('index.php', [
    'moduleNavigation' => $unauthorizedFeaturedNavigation,
    'selectedWorkplaceId' => 1,
    'selectedWorkplaceName' => 'Centro de prueba & estación',
    'selectedWorkplaceKind' => 'Estación',
    'isModuleDirectory' => true,
]);
$dailyHtml = $render('daily-attendance.php', [
    'moduleNavigation' => $navigation,
    'selectedWorkplaceId' => 1,
    'selectedWorkplaceName' => 'Centro de prueba & estación',
    'selectedWorkplaceKind' => 'Estación',
    'selectedDate' => '2026-10-22',
    'selectedWorkerId' => null,
    'demoMode' => false,
    'state' => 'success',
    'attendanceCoverage' => ['complete' => true],
    'attendanceRows' => [],
]);
$assert(str_contains($routes, "'/recursos-humanos/checador'")
    && str_contains($indexAction, '$this->renderModuleDirectory();')
    && !str_contains($indexAction, "renderDashboardWorkspace('daily-attendance')"), 'authenticated root route dispatches to the module directory only');
$assert(str_contains($routes, "'/recursos-humanos/checador/asistencia'")
    && str_contains($controller, 'public function dailyAttendance(): void')
    && str_contains($controller, "renderDashboardWorkspace('daily-attendance')")
    && str_contains($routes, "'/recursos-humanos/checador/programacion-semanal', Route::auth(['ChecadorController', 'scheduleWeek'])")
    && str_contains($routes, "'/recursos-humanos/checador/horarios-turnos', Route::auth(['ChecadorController', 'scheduleHistory'])"), 'daily alias and separate weekly/history routes remain available');
$assert(!str_contains($mainHtml, '<h1')
    && substr_count($mainHtml, '<h2') === 1
    && substr_count($mainHtml, '<h3') === 9
    && !str_contains($mainHtml, 'Estación:')
    && !str_contains($mainHtml, 'Centro de prueba &amp; estación')
    && !str_contains($mainHtml, '<table')
    && !str_contains($mainHtml, 'snapshot_ref'), 'main route renders only the card directory without duplicate title, station text, or operational data');
$assert(str_contains($layout, '<h4 class="fw-semibold mt-3"><?= htmlspecialchars($displayTitle, ENT_QUOTES, \'UTF-8\'); ?></h4>')
    && str_contains($layout, '<?= $moduleStationSelector ?>')
    && str_contains($layout, 'Breadcrumb::render();')
    && str_contains($controller, "'title' => 'Checador'"), 'institutional title stays escaped while breadcrumb and station selector remain outside the directory view');
$assert(substr_count($mainHtml, 'data-checador-featured-card') === 1
    && substr_count($mainHtml, 'data-checador-module-card') === 9
    && substr_count($mainHtml, 'body-container-do') === 1
    && str_contains($mainHtml, 'Asistencia del día')
    && str_contains($controller, "'href' => \$base . '/asistencia'"), 'directory renders institutional cards and links attendance to its route');
$labelsPresent = true;
foreach ($cards as [$label]) $labelsPresent = $labelsPresent && str_contains($mainHtml, htmlspecialchars($label, ENT_QUOTES, 'UTF-8'));
$assert($labelsPresent && substr_count($mainHtml, 'aria-label="Contenido incluido"') === 10, 'directory presents module names and the restored utility lists');
$navigationMethodStart = strpos($controller, 'private function buildModuleNavigation(');
$navigationMethodEnd = $navigationMethodStart === false ? false : strpos($controller, 'private function renderDashboardWorkspace(', $navigationMethodStart);
$navigationMethodSource = $navigationMethodStart !== false && $navigationMethodEnd !== false
    ? substr($controller, $navigationMethodStart, $navigationMethodEnd - $navigationMethodStart)
    : '';
$assert(str_contains($navigationMethodSource, "'label' => 'Asistencia del día'")
    && str_contains($navigationMethodSource, "'label' => 'Asistencia por periodo'")
    && str_contains($navigationMethodSource, "'label' => 'Programación de horarios'")
    && str_contains($navigationMethodSource, 'authorizeScheduling')
    && str_contains($navigationMethodSource, 'authorizeIncidenceRead')
    && str_contains($navigationMethodSource, "'available' =>"),
    'controller builds current module copy and keeps navigation tied to the existing authorization gates');
$expectedColumns = ['Nombre completo', 'Horario efectivo', 'Entrada', 'Salida a comida', 'Regreso', 'Salida', 'Estado', 'Incidencias', 'Acciones'];
$expectedHeaderText = implode(' ', $expectedColumns);
preg_match('/<thead\b[^>]*>([\s\S]*?)<\/thead>/', $dailyHtml, $dailyHeaderMatch);
$actualHeaderText = trim(preg_replace('/\s+/u', ' ', strip_tags($dailyHeaderMatch[1] ?? '')) ?? '');
$assert($actualHeaderText === $expectedHeaderText && str_contains($dailyHtml, '<h1 class="visually-hidden">Asistencia del día</h1>')
    && str_contains($dailyHtml, 'data-checador-filter-modal')
    && str_contains($dailyView, 'Ver detalle')
    && !str_contains($dailyView, 'Almuerzo'), 'separate attendance workspace keeps the approved nine-column model and neutral four-slot semantics');
$assert(str_contains($mainView, 'aria-label="Módulos de Checador"')
    && !str_contains($dailyHtml, 'Comparación con Nómina')
    && !str_contains($dailyHtml, 'Configuración')
    && !str_contains($dailyView, "require __DIR__ . '/index.php'"), 'daily attendance stays focused and does not embed unrelated module cards');
$assert(substr_count($mainHtml, '<a href=') === 10
    && substr_count($mainHtml, 'focus-ring-primary rounded-3') === 10
    && !str_contains($mainHtml, 'class="btn'), 'all ten authorized cards are full-card links with visible focus and no inner buttons');
$assert(substr_count($mainHtml, 'icon-container-do') === 1 && substr_count($mainHtml, 'ti-chevron-right') === 10,
    'directory uses the restored featured icon container and card chevrons');
$previousStyleCausesVerified = preg_match('/\.display-6\s*\{[^}]*font-weight:\s*300;/', $themeCss) === 1
    && preg_match('/\.fs-1\s*\{\s*font-size:\s*0\.625rem !important;/', $themeCss) === 1
    && preg_match('/\.fs-4\s*\{\s*font-size:\s*1rem !important;/', $themeCss) === 1
    && preg_match('/\.fw-bold\s*\{\s*font-weight:\s*500 !important;/', $themeCss) === 1
    && str_contains($themeCss, '--bs-secondary: #49beff;')
    && str_contains($themeCss, 'color: var(--bs-secondary-color) !important;');
$assert($previousStyleCausesVerified, 'V8O-R3 typography scale, weight and secondary-blue color issues are confirmed in the active stylesheet');
$expectedUtilityCount = array_sum(array_map(static fn(array $card): int => count(explode('·', $card[2])), $cards));
$assert(substr_count($mainHtml, 'badge rounded-pill') === $expectedUtilityCount, 'directory retains the restored utility badges for each card');
$assert(!str_contains($mainHtml, 'style='), 'card redesign adds no inline styles');
$assert(str_contains($mainHtml, 'row-cols-1 row-cols-md-2 row-cols-xl-3')
    && str_contains($mainHtml, 'focus-ring focus-ring-primary'), 'responsive Bootstrap grid and visible keyboard focus utilities remain in use');
$themeClasses = ['display-6', 'fs-1', 'fs-4', 'fs-5', 'fs-6', 'fs-7', 'fs-9', 'fs-12', 'fs-13', 'fw-bold', 'fw-bolder', 'fw-semibold', 'card-title', 'text-primary', 'text-primary-emphasis', 'text-secondary', 'text-body-secondary', 'text-white', 'bg-white', 'bg-body', 'bg-primary-subtle', 'rounded-3', 'rounded-pill', 'badge', 'gap-2', 'list-unstyled', 'd-flex', 'flex-wrap', 'mt-auto', 'mb-0', 'p-3', 'p-4', 'p-lg-4', 'px-3', 'py-2', 'shadow-sm', 'border', 'focus-ring', 'focus-ring-primary', 'body-container-do', 'icon-container-do', 'card-hover'];
$realThemeClasses = str_contains($layout, "asset('css/styles.css')");
foreach ($themeClasses as $class) {
    $realThemeClasses = $realThemeClasses && str_contains($themeCss, '.' . $class);
}
$assert(str_contains($themeCss, 'Bootstrap  v5.3.2') && $realThemeClasses, 'all card classes exist in the active shared stylesheet; the embedded Bootstrap version is verified separately');
$assert(substr_count($unauthorizedHtml, '<a href=') === 9
    && !str_contains($unauthorizedHtml, '/checador/modulo-1?workplace_id=1')
    && !str_contains($unauthorizedHtml, 'Programación semanal'), 'unavailable modules are hidden');
$assert(substr_count($unauthorizedFeaturedHtml, '<a href=') === 9
    && !str_contains($unauthorizedFeaturedHtml, '/checador/modulo-0?workplace_id=1')
    && !str_contains($unauthorizedFeaturedHtml, 'Asistencia del día'), 'unavailable attendance is hidden');
$assert(str_contains($dailyHtml, 'Registros observados') === false
    && str_contains($dailyView, 'event_uuid'), 'empty attendance is not inferred and event provenance remains available when returned');
$assert(str_contains($dailyView, 'snapshot_ref'), 'daily attendance preserves snapshot context in detail navigation');
$assert(str_contains($controller, 'ChecadorAccessService::authorize($requestedWorkplace)')
    && str_contains($controller, "'moduleStationKey' => ChecadorAccessService::MODULE_KEY"), 'selected station is reauthorized and uses the shared Checador selector context');

printf("CHECADOR_V8O_MODULE_DIRECTORY_DAILY_ATTENDANCE: %d PASS / %d FAIL / 0 SKIPPED\n", $passes, $fails);
exit($fails === 0 ? 0 : 1);
