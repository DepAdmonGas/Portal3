<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Controllers\ChecadorController;
use App\Services\ChecadorPresentationFormatter;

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

$controllerPath = __DIR__ . '/../app/Controllers/ChecadorController.php';
$accessPath = __DIR__ . '/../app/Services/ChecadorAccessService.php';
$readerPath = __DIR__ . '/../app/Services/ChecadorRawPunchReadService.php';
$viewPath = __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/punch-report.php';
$formatterPath = __DIR__ . '/../app/Services/ChecadorPresentationFormatter.php';
$legacyViewPath = __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/daily-attendance.php';
$datatablePath = __DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.datatable.init.js';
$routePath = __DIR__ . '/../routes/web.php';
$controller = (string) file_get_contents($controllerPath);
$access = (string) file_get_contents($accessPath);
$reader = (string) file_get_contents($readerPath);
$view = (string) file_get_contents($viewPath);
$formatter = (string) file_get_contents($formatterPath);
$legacyView = (string) file_get_contents($legacyViewPath);
$datatableJs = (string) file_get_contents($datatablePath);
$route = (string) file_get_contents($routePath);

$start = strpos($controller, 'public function punchReport(');
$end = strpos($controller, 'public function punchReportWorkers(): void', $start === false ? 0 : $start);
if ($end === false) $end = strpos($controller, 'public function punchReportData(): void', $start === false ? 0 : $start);
$reportMethod = $start !== false && $end !== false ? substr($controller, $start, $end - $start) : '';

$assert($reportMethod !== '' && str_contains($reportMethod, 'new ChecadorRawPunchReadService()'), 'MVP report constructs the dedicated raw SQL reader');
$assert(!str_contains($reportMethod, 'new ChecadorDailyReadService') && !str_contains($reportMethod, '/api/v2/punch-events') && !str_contains($reportMethod, 'workplaces/'), 'MVP report no longer depends on punch/timezone API HTTP calls; demo-label configuration is not a read request');
$assert(str_contains($reportMethod, 'ChecadorAccessService::authorize(null)')
    && str_contains($reportMethod, '$this->requestWorkplaceId($query)')
    && str_contains($reportMethod, 'ChecadorAccessService::authorize($selectedWorkplaceForView)')
    && str_contains($reportMethod, 'setChecadorWorkplaceContext($selectedWorkplaceForView)'), 'server-authorized session locality is rechecked before M02 reads');
$assert(str_contains($reportMethod, "'title' => 'Reportes de asistencia'") && str_contains($reportMethod, "Breadcrumb::add('Recursos Humanos'") && str_contains($reportMethod, "Breadcrumb::add('Reportes de asistencia'"), 'report uses its specific title and institutional breadcrumb');
$scopeCheckPosition = strpos($reportMethod, 'requested_station_out_of_scope');
$sqlReadPosition = strpos($reportMethod, '$reader->readDataTablePage(');
$assert($scopeCheckPosition !== false && $sqlReadPosition !== false && $scopeCheckPosition < $sqlReadPosition, 'requested URL station is denied before any raw SQL read');
$assert(str_contains($reportMethod, 'ChecadorAccessService::authorize($requestedWorkplace)') && str_contains($reportMethod, 'empty($downloadAccess[\'descargar\'])'), 'CSV rechecks current station scope and effective download permission');
$assert(str_contains($access, '\'descargar\' => !empty($parent[\'descargar\'])') && str_contains($access, 'ENCARGADO_PUESTO_ID = 6') && str_contains($access, 'DIRECCION_OPERACIONES_PUESTO_ID = 13'), 'existing role scope is preserved and effective parent download is returned');
$assert(str_contains($access, 'return $homeStationId > 0 && in_array($homeStationId, $supportedStationIds, true)') && str_contains($access, 'return $supportedStationIds;'), 'Encargado remains on primary station and Dirección stays within existing Checador allowlist');

$forbiddenSql = preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|TRUNCATE|GRANT|REVOKE)\b/i', $reader) === 1;
$assert(str_contains($reader, 'SELECT COUNT(*)') && str_contains($reader, 'SELECT punches.id, punches.event_uuid') && !$forbiddenSql, 'raw SQL repository contains SELECT reads only');
$assert(str_contains($reader, 'id_estacion_resuelta = ?') && str_contains($reader, 'ocurrido_at_utc >= ?') && str_contains($reader, 'ocurrido_at_utc < ?') && str_contains($reader, 'id_personal_resuelto = ?'), 'SQL has mandatory station, half-open UTC, and canonical identity filters');
$assert(!str_contains($reader, 'integrity_seal') && !str_contains($reader, 'integrity_key_id') && !str_contains($reader, 'metadata_json'), 'SQL projection excludes integrity secrets and unneeded metadata');
$assert(str_contains($reader, 'LIMIT ? OFFSET ?') && str_contains($reader, 'MAX_PAGE_SIZE = 200') && str_contains($reader, 'MAX_OFFSET = 100000'), 'SQL pagination is parameterized, capped, and deterministic');
$assert(str_contains($reader, "'bd_admongas'") && str_contains($reader, "'fedora'")
    && str_contains($reader, "['dev', 'development', 'local']")
    && str_contains($reader, "'checador_batch_isolated_v1'")
    && str_contains($reader, 'ChecadorE2EIsolation::verify')
    && str_contains($reader, "getenv('CHECADOR_E2E_ISOLATED') !== '1'"), 'raw database connection keeps approved local targets and admits only an explicit verified isolated E2E profile');
$readPageStart = strpos($reader, 'public function readPage(');
$readPageEnd = strpos($reader, 'public function localReportContext(', $readPageStart === false ? 0 : $readPageStart);
$payrollReadPage = $readPageStart !== false && $readPageEnd !== false ? substr($reader, $readPageStart, $readPageEnd - $readPageStart) : '';
$assert(str_contains($reader, "['preprod', 'preproduction', 'staging', 'prod', 'production']")
    && str_contains($reader, "'bd_admongas_v2_preprod'")
    && str_contains($reader, "'admongas_portal'")
    && str_contains($reader, 'CURRENT_USER() AS principal')
    && str_contains($reader, 'verifyReportSelectPermissions($connection)')
    && str_contains($reader, 'approvedProductionReportProfile')
    && str_contains($reader, 'M01 report profile'), 'preproduction and exact production M01 profiles verify environment, configured/effective SQL identity, port and report column SELECTs');
$productionProfileMethod = new ReflectionMethod(App\Services\ChecadorRawPunchReadService::class, 'approvedProductionReportProfile');
$productionProfileMethod->setAccessible(true);
$productionProfileConfig = [
    'driver' => 'mysql', 'database' => 'admongas_portal', 'host' => '82e9a5d.online-server.cloud', 'port' => 3306,
    'username' => 'fixture_sql_user',
];
$productionProfileIdentity = (object) [
    'schema_name' => 'admongas_portal', 'server_hostname' => '82e9a5d.online-server.cloud',
    'server_port' => 3306, 'principal' => 'fixture_sql_user@localhost',
];
$assert($productionProfileMethod->invoke(null, 'prod', $productionProfileConfig, $productionProfileIdentity) === true,
    'raw M01 report accepts the exact production database, server, port and fixture principal');
$assert($productionProfileMethod->invoke(null, 'prod', array_replace($productionProfileConfig, ['database' => 'arbitrary_schema']), $productionProfileIdentity) === false,
    'raw M01 report rejects an arbitrary production database');
$assert($productionProfileMethod->invoke(null, 'prod', $productionProfileConfig, (object) [
    'schema_name' => 'admongas_portal', 'server_hostname' => 'unapproved-host', 'server_port' => 3306,
    'principal' => 'fixture_sql_user@localhost',
]) === false, 'raw M01 report rejects a different effective SQL server');
$assert($productionProfileMethod->invoke(null, 'prod', array_replace($productionProfileConfig, ['host' => 'unapproved-host']), $productionProfileIdentity) === false,
    'raw M01 report rejects a different configured SQL host');
$assert($productionProfileMethod->invoke(null, 'prod', $productionProfileConfig, (object) [
    'schema_name' => 'admongas_portal', 'server_hostname' => '82e9a5d.online-server.cloud', 'server_port' => 3306,
    'principal' => 'other_fixture_user@localhost',
]) === false, 'raw M01 report rejects a different effective SQL principal');
$assert($productionProfileMethod->invoke(null, 'prod', array_replace($productionProfileConfig, ['port' => 3307]), $productionProfileIdentity) === false,
    'raw M01 report rejects a different configured SQL port');
$assert($productionProfileMethod->invoke(null, 'prod', $productionProfileConfig, (object) [
    'schema_name' => 'admongas_portal', 'server_hostname' => '82e9a5d.online-server.cloud', 'server_port' => 3307,
    'principal' => 'fixture_sql_user@localhost',
]) === false, 'raw M01 report rejects a different effective SQL port');
$assert($productionProfileMethod->invoke(null, 'development', $productionProfileConfig, $productionProfileIdentity) === false,
    'raw M01 report never opens the production profile from a development environment');
$assert($productionProfileMethod->invoke(null, 'staging', $productionProfileConfig, $productionProfileIdentity) === false,
    'raw M01 report does not open the production database profile from staging');
$assert(str_contains($payrollReadPage, '$this->authorizedReadConnection()')
    && !str_contains($payrollReadPage, '$this->authorizedReadConnection(true)'), 'M02 readPage remains on its prior profile and does not inherit the M01 Plesk allowance');
$assert(str_contains($reader, 'NOT_VERIFIED_BY_PORTAL3') && str_contains($reader, 'OCCURRENCE_TIME_UNRESOLVED'), 'reader marks integrity and unresolved occurrence without asserting validity');

$reflection = new ReflectionMethod(App\Services\ChecadorRawPunchReadService::class, 'readPage');
$service = new App\Services\ChecadorRawPunchReadService();
$invalidRange = $reflection->invoke($service, 1, '2026-02-01 00:00:00', '2026-03-05 00:00:00', null, 1, 50, 'asc');
$assert(($invalidRange['error']['kind'] ?? '') === 'bad_request', 'range over 31 exact UTC days fails before database access');
$invalidSort = $reflection->invoke($service, 1, '2026-02-01 00:00:00', '2026-02-02 00:00:00', null, 1, 50, 'sideways');
$assert(($invalidSort['error']['kind'] ?? '') === 'bad_request', 'sort direction is allowlisted');
$dataTableMethod = new ReflectionMethod(App\Services\ChecadorRawPunchReadService::class, 'readDataTablePage');
$invalidDataTableLength = $dataTableMethod->invoke($service, 1, '2026-02-01 00:00:00', '2026-02-02 00:00:00', null, 0, 200, '', 1, 'asc');
$invalidDataTableOrder = $dataTableMethod->invoke($service, 1, '2026-02-01 00:00:00', '2026-02-02 00:00:00', null, 0, 25, '', 7, 'asc');
$invalidDataTableSearch = $dataTableMethod->invoke($service, 1, '2026-02-01 00:00:00', '2026-02-02 00:00:00', null, 0, 25, str_repeat('a', 101), 1, 'asc');
$assert(($invalidDataTableLength['error']['kind'] ?? '') === 'bad_request'
    && ($invalidDataTableOrder['error']['kind'] ?? '') === 'bad_request'
    && ($invalidDataTableSearch['error']['kind'] ?? '') === 'bad_request', 'DataTables page size, sortable columns and search size are strictly allowlisted before SQL access');
$searchClause = new ReflectionMethod(App\Services\ChecadorRawPunchReadService::class, 'searchClause');
$escapedSearch = $searchClause->invoke(null, 'a_%!', 'Localidad de prueba');
$assert(str_contains((string) ($escapedSearch[0] ?? ''), "LIKE ? ESCAPE '!'")
    && ($escapedSearch[1][0] ?? null) === '%a!_!%!!%', 'global-search metacharacters are parameterized and treated as literal text');
$csvBuilder = new ReflectionMethod(ChecadorController::class, 'punchReportCsvContent');
$formulaCsv = $csvBuilder->invoke(null, [['event_uuid' => '=1+1']], 1, 'Test');
$assert(is_string($formulaCsv) && str_contains($formulaCsv, "'=1+1"), 'CSV spreadsheet formula-like values are escaped');
$spanishCsv = $csvBuilder->invoke(null, [[
    'id' => 42,
    'event_uuid' => 'event-uuid-42',
    'id_personal_resuelto' => 558,
    'id_dispositivo' => 2,
    'source_timestamp_raw' => '2026-02-01 13:14:07',
    'source_timezone_reported' => 'America/Mexico_City',
    'ocurrido_at_utc' => null,
    'recibido_at_utc' => '2026-02-01 19:14:07',
    'metodo_captura' => 'BIOMETRIC',
    'processing_status' => 'RECEIVED',
    'integrity_status' => 'VALID',
]], 1, 'Interlomas');
$assert(is_string($spanishCsv)
    && str_contains($spanishCsv, 'Identificador del registro')
    && str_contains($spanishCsv, 'Marcación recibida')
    && str_contains($spanishCsv, 'Registro biométrico')
    && str_contains($spanishCsv, 'Colaborador identificado')
    && str_contains($spanishCsv, 'Integridad no verificada por Portal3')
    && str_contains($spanishCsv, 'Hora no determinada; se muestra la fecha y hora de recepción')
    && !str_contains($spanishCsv, 'event_uuid')
    && !str_contains($spanishCsv, 'id_personal_resuelto')
    && !str_contains($spanishCsv, 'id_raw_punch')
    && !str_contains($spanishCsv, 'processing_status')
    && !str_contains($spanishCsv, 'RECEIVED')
    && !str_contains($spanishCsv, 'BIOMETRIC')
    && !str_contains($spanishCsv, 'VALID'), 'CSV uses Spanish labels and never claims cryptographic verification from a stored code');

$routeDispatcher = \FastRoute\simpleDispatcher(require $routePath);
$resolved = $routeDispatcher->dispatch('GET', '/departamento-operativo/recursos-humanos/checador/reporte');
$handler = $resolved[1] ?? null;
$config = $handler instanceof Closure ? (new ReflectionFunction($handler))->getStaticVariables() : [];
$assert(($resolved[0] ?? null) === \FastRoute\Dispatcher::FOUND
    && $handler instanceof Closure
    && ($config['middlewares'] ?? null) === ['auth', 'csrf', 'dpto-operativo-activo']
    && ($config['handler'] ?? null) === ['ChecadorController', 'punchReport'], 'report route retains existing authentication and CSRF middleware');
$dataRoute = $routeDispatcher->dispatch('GET', '/departamento-operativo/recursos-humanos/checador/reporte/data');
$dataHandler = $dataRoute[1] ?? null;
$dataConfig = $dataHandler instanceof Closure ? (new ReflectionFunction($dataHandler))->getStaticVariables() : [];
$assert(($dataRoute[0] ?? null) === \FastRoute\Dispatcher::FOUND
    && ($dataConfig['middlewares'] ?? null) === ['auth', 'csrf', 'dpto-operativo-activo']
    && ($dataConfig['handler'] ?? null) === ['ChecadorController', 'punchReportData'], 'DataTables JSON route is protected by the existing authenticated middleware');
$workerRoute = $routeDispatcher->dispatch('GET', '/departamento-operativo/recursos-humanos/checador/reporte/colaboradores');
$workerHandler = $workerRoute[1] ?? null;
$workerConfig = $workerHandler instanceof Closure ? (new ReflectionFunction($workerHandler))->getStaticVariables() : [];
$workerStart = strpos($controller, 'public function punchReportWorkers(): void');
$workerEnd = strpos($controller, 'public function punchReportData(): void', $workerStart === false ? 0 : $workerStart);
$workerMethod = $workerStart !== false && $workerEnd !== false ? substr($controller, $workerStart, $workerEnd - $workerStart) : '';
$assert(($workerRoute[0] ?? null) === \FastRoute\Dispatcher::FOUND
    && ($workerConfig['middlewares'] ?? null) === ['auth', 'csrf', 'dpto-operativo-activo']
    && ($workerConfig['handler'] ?? null) === ['ChecadorController', 'punchReportWorkers']
    && str_contains($workerMethod, 'ChecadorAccessService::authorize(null)')
    && str_contains($workerMethod, 'ModuleStationService::getContext'), 'name search route is authenticated and derives its locality from authorized server context');
$assert(str_contains($view, 'Fecha local · detalle UTC')
    && str_contains($formatter, 'Integridad no verificada por Portal3')
    && str_contains($controller, "'ocurrido_at_utc' =>"), 'view and JSON projection explain UTC and integrity remains explicitly unverified by Portal3');
$assert(str_contains($view, 'class="card-header ')
    && !str_contains($view, 'class="card-header bg-primary')
    && str_contains($view, 'aria-label="Opciones del reporte"')
    && str_contains($view, 'ti ti-dots-vertical')
    && str_contains($view, 'Buscar marcaciones')
    && str_contains($view, 'data-bs-target="#punch-report-filter-modal"'), 'report uses the institutional neutral card header and three-dot search dropdown');
$assert(str_contains($view, 'id="punch-report-worker" name="worker_id"')
    && str_contains($datatableJs, 'dropdownParent: filterModal ? jQuery(filterModal) : jQuery(document.body)')
    && str_contains($datatableJs, 'periodWorkerValue.value = workerFilter.value'), 'worker Select2 lives in the search modal and its selection persists in both query paths');
$assert(str_contains($view, 'method="post"') && str_contains($view, 'name="_csrf_token"')
    && str_contains($view, 'name="worker_id"') && !str_contains($view, 'name="workplace_id"')
    && str_contains($view, 'from_date') && str_contains($view, 'to_date')
    && str_contains($reportMethod, '$this->requestWorkplaceId($query)'), 'view posts worker and UTC range while locality comes from authorized session');
$assert(str_contains($view, 'if (!empty($canDownload))') && str_contains($datatableJs, 'pageLength: 25') && str_contains($datatableJs, 'lengthMenu: [25, 50, 75, 100]'), 'CSV control follows download permission and DataTables provides the only page-size/pagination controls');
$assert(str_contains($datatableJs, "url: '/assets/libs/datatables.net/js/es-ES.json'")
    && str_contains($view, 'un periodo sin resultados no confirma ausencia laboral'), 'empty results reuse the institutional Spanish language file while the report explains the evidence limit');
$assert(str_contains($view, 'Los eventos sin instante de captura confirmado no se incluyen')
    && str_contains($datatableJs, 'Hora de captura no determinada')
    && str_contains($controller, "'ocurrido_at_utc' =>")
    && !str_contains($datatableJs, '_occurred_local'), 'report does not fabricate local time and labels unresolved occurrence time');
$assert(str_contains($view, 'class="datatables"')
    && str_contains($view, 'class="table-responsive overflow-x-auto pb-4"')
    && str_contains($view, 'class="table table-striped table-bordered mb-0 text-nowrap align-middle w-100 portal-table"')
    && str_contains($datatableJs, "title: 'Estación'")
    && !str_contains($view, '<thead'), 'report reuses the Día Doble table HTML structure and institutional responsive classes');
$assert(str_contains($view, 'id="checador-punch-detail-modal"') && str_contains($view, 'modal-dialog-scrollable') && str_contains($view, 'aria-labelledby') && str_contains($view, 'modal-colored-header bg-primary text-white') && str_contains($view, 'btn bg-danger-subtle text-danger') && str_contains($datatableJs, 'bootstrap.Modal.getOrCreateInstance'), 'each event detail uses the shared accessible Portal3 modal and close style');
$assert(str_contains($view, 'Hora original informada por el dispositivo') && str_contains($view, 'Fecha y hora de marcación (UTC)') && str_contains($view, 'Fecha y hora de recepción (UTC)') && str_contains($view, 'Dispositivo'), 'detail view distinguishes device, occurrence, receipt, and device fields in Spanish');
$assert(str_contains($view, 'data-endpoint="/departamento-operativo/recursos-humanos/checador/reporte/data"')
    && str_contains($datatableJs, 'serverSide: true')
    && str_contains($datatableJs, "form.addEventListener('submit', function ()")
    && !str_contains($view, 'page-item'), 'server-side DataTables replaces the prior SQL paginator and filters reload one table');
$assert(str_contains($datatableJs, 'function findTableSearchInput(dataTable)')
    && str_contains($datatableJs, '(tableWrap || document)')
    && str_contains($datatableJs, 'var searchEventRoot = tableWrap || dataTable.table().container() || document')
    && preg_match('/checador\.datatable\.init\.js\?v=[0-9-]+/', $reportMethod) === 1,
    'V6B7 filter and CSV listeners use the current report wrapper when the DataTables API container is null and load the cache-busted initializer');
$assert(str_contains($controller, "'recordsTotal'") && str_contains($controller, "'recordsFiltered'")
    && str_contains($controller, 'ChecadorPresentationFormatter::processingStatusLabel')
    && str_contains($controller, 'ChecadorPresentationFormatter::captureMethodLabel')
    && str_contains($datatableJs, 'escapeHtml(row.processing_status)'), 'JSON protocol returns Spanish presentation labels rendered with HTML escaping');
$diaDobleJs = file_get_contents(__DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/dia-doble.datatable.init.js');
$diaDobleController = file_get_contents(__DIR__ . '/../app/Controllers/DiaDobleController.php');
$assert(str_contains($datatableJs, "url: '/assets/libs/datatables.net/js/es-ES.json'")
    && str_contains($controller, '/assets/libs/datatables.net/js/jquery.dataTables.min.js')
    && !str_contains($reportMethod, '/assets/libs/datatables.net-bs5/js/dataTables.bootstrap5.min.js')
    && str_contains($diaDobleController, '/assets/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css')
    && file_exists(__DIR__ . '/../public/assets/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css')
    && file_exists(__DIR__ . '/../public/assets/libs/datatables.net/js/jquery.dataTables.min.js'), 'report reuses Día Doble local DataTables core, Bootstrap stylesheet, and Spanish language without a separate Bootstrap adapter');
$assert(str_contains($diaDobleJs, 'processing: false')
    && str_contains($datatableJs, 'processing: false')
    && str_contains($diaDobleJs, 'deferRender: true')
    && str_contains($datatableJs, 'deferRender: true')
    && str_contains($diaDobleJs, 'autoWidth: false')
    && str_contains($datatableJs, 'autoWidth: false')
    && str_contains($diaDobleJs, 'stateSave: false')
    && str_contains($datatableJs, 'stateSave: false')
    && str_contains($diaDobleJs, 'pageLength: 25')
    && str_contains($datatableJs, 'pageLength: 25')
    && str_contains($diaDobleJs, 'lengthMenu: [10, 25, 50, 100]')
    && str_contains($datatableJs, 'lengthMenu: [25, 50, 75, 100]')
    && str_contains($datatableJs, 'serverSide: true'), 'report matches Día Doble DataTables controls and configuration while retaining only the required server-side mode');
$assert(str_contains($datatableJs, 'showRequestError()')
    && str_contains($datatableJs, 'dataSrc: function (json)')
    && str_contains($datatableJs, 'La tabla no pudo inicializarse')
    && str_contains($controller, 'punchReportJsonError(403')
    && str_contains($controller, 'punchReportJsonError(422'), 'authorization and invalid JSON requests remain errors rather than successful empty results');
$assert(str_contains($datatableJs, 'searchField.value = searchInput ? searchInput.value : dataTable.search()')
    && str_contains($controller, "'dt_search'")
    && str_contains($controller, 'streamPunchReportDataTableCsv'), 'CSV preserves the active DataTables search and backend full-result export');
$assert(!preg_match('/fetch\(|axios\.|XMLHttpRequest|Bearer /i', $view), 'M02 report view contains no browser-direct API calls or credentials');

$assert(ChecadorPresentationFormatter::processingStatusLabel('RECEIVED') === 'Marcación recibida'
    && str_contains(ChecadorPresentationFormatter::processingStatusExplanation('RECEIVED'), 'no confirma identidad, jornada ni integridad'), 'received means receipt only and does not imply identity, journey, or integrity validation');
$assert(ChecadorPresentationFormatter::processingStatusLabel('PENDING_MATCH') === 'Identificación pendiente'
    && ChecadorPresentationFormatter::captureMethodLabel('BIOMETRIC') === 'Registro biométrico', 'verified pending-identity and biometric values have Spanish labels');
$unknownLogPath = sys_get_temp_dir() . '/portal3-checador-presentation-' . getmypid() . '.log';
$_ENV['LOG_PATH'] = $unknownLogPath;
$unknownLabel = ChecadorPresentationFormatter::processingStatusLabel('FUTURE_STATUS_TEST');
$unknownWasLogged = is_file($unknownLogPath)
    && str_contains((string) file_get_contents($unknownLogPath), 'FUTURE_STATUS_TEST');
@unlink($unknownLogPath);
$assert($unknownLabel === 'Estado no reconocido' && $unknownWasLogged, 'unknown status stays generic in the UI and is logged internally');
$assert(ChecadorPresentationFormatter::captureMethodLabel('FUTURE_METHOD_TEST') === 'Método de captura no reconocido', 'unknown capture method is not exposed as a raw code');
$assert(str_contains($formatter, 'Logger::warning') && str_contains($formatter, 'status_code'), 'unknown presentation values are recorded with a bounded code field');

printf("CHECADOR_MVP_PUNCH_REPORT_FOCUSED_RESULT: %d PASS / %d FAIL / 0 SKIPPED\n", $passes, $fails);
exit($fails === 0 ? 0 : 1);
