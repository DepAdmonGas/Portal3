<?php
declare(strict_types=1);

$read = static function (string $path): string {
    $source = file_get_contents(__DIR__ . '/../' . $path);
    if (!is_string($source)) throw new RuntimeException('Cannot read ' . $path);
    return $source;
};
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
    echo 'PASS ' . $message . PHP_EOL;
};

$routes = $read('routes/web.php');
$controller = $read('app/Controllers/ChecadorController.php');
$attendanceService = $read('app/Services/ChecadorTemporaryAccessSqlService.php');
$adminService = $read('app/Services/ChecadorAdministrativePinSqlService.php');
$view = $read('app/Views/departamento-operativo/2-recursos-humanos/checador/workspace-temporary-access.php');
$adminView = $read('app/Views/departamento-operativo/2-recursos-humanos/checador/workspace-temporary-access-admin-history.php');
$script = $read('public/assets/js/departamento-operativo/2-recursos-humanos/checador.temporary-access.init.js');

$assert(str_contains($routes, "GET', '/recursos-humanos/checador/acceso-temporal', Route::auth(['ChecadorController', 'temporaryAccess'])")
    && str_contains($controller, "array_key_exists('draw', Request::query())")
    && !str_contains($routes, '/acceso-temporal/history-data'), 'history reads reuse the existing authenticated Access Temporary route without adding a route');
$methodStart = strpos($controller, 'private function temporaryAccessHistoryData(): void');
$methodEnd = strpos($controller, 'private static function temporaryAttendanceHistoryActions', $methodStart ?: 0);
$method = $methodStart !== false && $methodEnd !== false ? substr($controller, $methodStart, $methodEnd - $methodStart) : '';
$assert($method !== '' && str_contains($method, 'ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY)')
    && str_contains($method, 'authorize($workplaceId)') && str_contains($method, "authorizeTemporaryAccess(\$workplaceId,'leer')")
    && str_contains($method, "authorizeTemporaryAccess(\$workplaceId,'editar')"), 'history endpoint rechecks selected station and separate read/write permissions');
$assert(str_contains($method, 'in_array($length,[25,50,75,100],true)')
    && str_contains($method, '$start%$length!==0') && str_contains($method, "['Cache-Control'=>'private, no-store"), 'DataTables requests have bounded page sizes, valid offsets and private no-cache responses');
$assert(str_contains($attendanceService, 'in_array($perPage, [25,50,75,100], true)')
    && str_contains($adminService, 'in_array($length,[25,50,75,100],true)'), 'both server-side histories accept the same page lengths as the institutional selector');
$assert(str_contains($attendanceService, "->where('r.id_estacion',\$station)")
    && str_contains($attendanceService, "'records_total'=>\$recordsTotal")
    && str_contains($attendanceService, '->offset(($page-1)*$perPage)->limit($perPage)'), 'attendance rows, counts and pages retain the canonical station SQL filter');
$adminHistoryStart = strpos($adminService, 'public function historyForWorkplace(');
$adminHistoryEnd = strpos($adminService, 'public function issue(', $adminHistoryStart ?: 0);
$adminHistoryMethod = $adminHistoryStart !== false && $adminHistoryEnd !== false ? substr($adminService, $adminHistoryStart, $adminHistoryEnd - $adminHistoryStart) : '';
$assert($adminHistoryMethod !== '' && str_contains($adminHistoryMethod, "where('p.station_id',\$stationId)")
    && str_contains($adminHistoryMethod, "where('p.locality_id',\$workplaceId)")
    && str_contains($adminHistoryMethod, '->offset($start)->limit($length)'), 'administrative SQL reads are constrained by both station and locality and use one server page');
$assert(str_contains($view, 'id="temporary-access-requests-table"')
    && str_contains($view, 'id="temporary-access-history-table"')
    && str_contains($adminView, 'id="administrative-pin-history-table"'), 'request modal table is preserved and both primary histories have unique IDs');
$assert(str_contains($script, 'serverSide: true')
    && str_contains($script, "ajax.reload(null, resetPaging)")
    && str_contains($script, "document.addEventListener('visibilitychange'")
    && !str_contains($script, "window.addEventListener('focus'")
    && str_contains($script, "reloadTemporaryAccessDataTables(true, 'attendance')"), 'attendance history reloads after issue and histories refresh when returning to the page');
$assert(!str_contains($script, 'https://') && str_contains($controller, '20261201-10')
    && str_contains($script, "language: { url: '/assets/libs/datatables.net/js/es-ES.json' }"), 'local DataTables assets are reused and the JavaScript cache version is bumped');

echo "RESULT: TEMPORARY ACCESS HISTORY CONTRACT PASS" . PHP_EOL;
