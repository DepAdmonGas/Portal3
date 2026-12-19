<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/Controllers/ChecadorController.php';

use App\Controllers\ChecadorController;
use App\Core\Session;
use App\Models\Usuario;

$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $label) use (&$passes, &$fails): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $label . "\n";
    $condition ? $passes++ : $fails++;
};

$storeMethod = new ReflectionMethod(ChecadorController::class, 'storeM06IncidenceContext');
$storeMethod->setAccessible(true);
$_SESSION = [];
$actor = new Usuario();
$actor->id = 77;
$tokenA = $storeMethod->invoke(null, $actor, 4, 565, '2026-12-04');
$tokenB = $storeMethod->invoke(null, $actor, 5, 812, '2026-12-08');
$storedContexts = Session::get('checador_m06_incidence_contexts', []);
$assert(is_string($tokenA) && is_string($tokenB) && $tokenA !== $tokenB
    && ($storedContexts[$tokenA]['worker_id'] ?? null) === 565
    && ($storedContexts[$tokenA]['date'] ?? null) === '2026-12-04'
    && ($storedContexts[$tokenB]['worker_id'] ?? null) === 812
    && ($storedContexts[$tokenB]['date'] ?? null) === '2026-12-08',
    'two-tab fixture retains independent contexts when tabs open in reverse request order');

$method = new ReflectionMethod(ChecadorController::class, 'm06ContextMatchesIncidence');
$method->setAccessible(true);
$matches = static fn(array $context, string $uuid, array $row): bool => (bool) $method->invoke(null, $context, $uuid, $row);

$uuidA = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
$uuidB = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
$contextA = [
    'origin' => 'individual', 'incidence_uuid' => $uuidA,
    'worker_id' => 565, 'workplace_id' => 4, 'date' => '2026-12-04',
];
$rowA = [
    'worker_id' => 565, 'workplace_id' => 4,
    'start_date' => '2026-12-04', 'end_date' => '2026-12-08',
];

$assert($matches($contextA, $uuidA, $rowA), 'individual context A accepts its matching incidence and date range');
$assert(!$matches($contextA, $uuidB, $rowA), 'context A rejects incidence B UUID');
$assert(!$matches($contextA, $uuidA, array_replace($rowA, ['worker_id' => 566])), 'context A rejects another worker');
$assert(!$matches($contextA, $uuidA, array_replace($rowA, ['workplace_id' => 5])), 'context A rejects another locality');
$assert(!$matches($contextA, $uuidA, [
    'worker_id' => 565, 'workplace_id' => 4, 'start_date' => '2026-12-05', 'end_date' => '2026-12-08',
]), 'context A rejects an incidence whose period excludes the selected date');

$listContext = [
    'origin' => 'list', 'incidence_uuid' => $uuidB,
    'worker_id' => 900, 'workplace_id' => 7,
    'date' => '2026-12-01', 'end_date' => '2026-12-02',
];
$listRow = ['worker_id' => 900, 'workplace_id' => 7, 'start_date' => '2026-12-01', 'end_date' => '2026-12-02'];
$assert($matches($listContext, $uuidB, $listRow), 'general list token accepts its exact row and period');
$assert(!$matches($listContext, $uuidB, array_replace($listRow, ['end_date' => '2026-12-03'])), 'general list token rejects a changed period');
$returnFiltersMethod = new ReflectionMethod(ChecadorController::class, 'm06ContextReturnFilters');
$returnFiltersMethod->setAccessible(true);
$restoredFilters = $returnFiltersMethod->invoke(null, array_merge($listContext, ['return_filters' => [
    'category' => 'VACATION', 'status' => 'PENDING_APPROVAL', 'start_date' => '2026-12-01',
    'end_date' => '2026-12-02', 'search' => 'María', 'page' => 3, 'per_page' => 50,
]]));
$assert(($restoredFilters['workplace_id'] ?? null) === 7
    && ($restoredFilters['category'] ?? null) === 'VACATION'
    && ($restoredFilters['status'] ?? null) === 'PENDING_APPROVAL'
    && ($restoredFilters['start_date'] ?? null) === '2026-12-01'
    && ($restoredFilters['end_date'] ?? null) === '2026-12-02'
    && ($restoredFilters['search'] ?? null) === 'María'
    && ($restoredFilters['page'] ?? null) === 3
    && ($restoredFilters['per_page'] ?? null) === 50,
    'general list return restores its locality, filters, page and page size');

$controller = file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php');
$javascript = file_get_contents(__DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.incidences.datatable.init.js');
$view = file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/workspace-incidences.php');
$assert(is_string($controller) && !str_contains($controller, "checador_incidence_navigation"), 'legacy incidence selection no longer uses a shared one-shot session key');
$assert(is_string($controller) && str_contains($controller, 'readM06ContextIncidence($actor, $workplaceId, $uuidIncidencia, $contextToken)'), 'revision and lifecycle actions load and bind the target before writer calls');
$assert(is_string($controller) && str_contains($controller, 'originContext') && str_contains($controller, '$startDate <=') && str_contains($controller, '$endDate)'), 'individual creation checks selected worker and date range before SQL create');
$assert(is_string($controller) && str_contains($controller, 'self::respondM06Mutation($ok, $message)')
    && str_contains($controller, "'Cache-Control' => 'private, no-store'") && !str_contains($controller, 'm06IncidenceReturnLocation'), 'M06 mutations return no-store JSON feedback without exposing context in the URL');
$assert(is_string($javascript) && str_contains($javascript, "incidence_context_token: table.dataset.m06ContextToken") && str_contains($javascript, "row.action_context_token") && str_contains($javascript, 'table.dataset.m06InitialCategory'), 'individual AJAX and each action form carry their own server-issued context token and restore list filters');
$assert(is_string($view) && str_contains($view, "\$incidenceDataUrl = '/departamento-operativo/recursos-humanos/checador/incidencias/data'"), 'individual queries use the canonical clean data route');
$assert(is_string($view) && str_contains($view, "\$incidenceInitialFilters['status'] ?? '') === \$code"), 'list return restores the selected administrative status from its own filter');
$assert(is_string($javascript) && str_contains($javascript, 'window.axios.post(actionUrl.pathname, new FormData(form)')
    && str_contains($javascript, "dataTable.ajax.reload(null, false)")
    && str_contains($javascript, "'X-Requested-With': 'XMLHttpRequest'")
    && str_contains($view, 'data-m06-operation-feedback'), 'M06 mutations use same-page Axios notification and refresh the current filtered page without a POST history entry');
$revisionStart = is_string($controller) ? strpos($controller, 'public function createIncidenceRevision') : false;
$lifecycleStart = is_string($controller) ? strpos($controller, 'private function handleLifecycle') : false;
$assert(is_string($controller) && $revisionStart !== false && $lifecycleStart !== false
    && strpos($controller, 'readM06ContextIncidence($actor, $workplaceId, $uuidIncidencia, $contextToken)', $revisionStart) < strpos($controller, '->appendRevision(', $revisionStart)
    && strpos($controller, 'readM06ContextIncidence($actor, $workplaceId, $uuidIncidencia, $contextToken)', $lifecycleStart) < strpos($controller, '->transition(', $lifecycleStart), 'revision and lifecycle writers occur only after authoritative context match gates');

printf("\nM06_CONTEXT_INTEGRITY: %d PASS / %d FAIL\n", $passes, $fails);
exit($fails === 0 ? 0 : 1);
