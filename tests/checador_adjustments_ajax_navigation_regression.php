<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Session;

Session::init();
$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $label) use (&$passes, &$fails): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $label . "\n";
    $condition ? $passes++ : $fails++;
};

$title = 'Ajustes administrativos';
$selectedWorkplaceId = 1;
$selectedWorkplaceName = 'Interlomas';
$adjustmentState = 'filter_required';
$adjustmentStateMessage = 'Selecciona un rango de fechas laborales para consultar ajustes persistidos.';
$adjustmentItems = [];
$adjustmentWorkers = [];
$adjustmentFilters = ['worker_id' => null, 'type' => null, 'status' => null, 'start_date' => null, 'end_date' => null];
$adjustmentPagination = ['page' => 1, 'per_page' => 25, 'total_records' => 0, 'total_pages' => 0];
$adjustmentSearch = '';
$adjustmentTypes = ['OVERRIDE_STATUS' => 'Ajuste de estado'];
$adjustmentStatuses = ['ACTIVE' => 'Activo'];
$adjustmentWorkerOptionsMessage = '';
$adjustmentExcludedUnverified = 0;
$adjustmentWriteFeedback = null;
ob_start();
require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/workspace-adjustments.php';
$rendered = (string) ob_get_clean();

$assert(str_contains($rendered, 'data-m07-adjustments-workspace'), 'PHP-rendered view exposes the replaceable AJAX workspace');
$assert(str_contains($rendered, 'data-m07-ajax-error'), 'PHP-rendered view has an in-place retry/error message region');
$assert(str_contains($rendered, 'data-m07-adjustment-filter-form') && str_contains($rendered, 'name="_csrf_token"'), 'search form retains its CSRF token and AJAX interception hook');
$assert(str_contains($rendered, 'No hay ajustes') === false, 'unqueried state is not presented as an empty result');

$controller = file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php') ?: '';
$script = file_get_contents(__DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.adjustments.init.js') ?: '';
$assert(str_contains($controller, 'Request::isAjax()') && str_contains($controller, "JsonResponse::send(['success' => true, 'html' => "), 'AJAX POST returns the PHP-rendered workspace as no-store JSON');
$assert(str_contains($script, "method: formData ? 'POST' : 'GET'") && str_contains($script, "window.history.pushState") && str_contains($script, "window.addEventListener('popstate'"), 'navigation uses AJAX and reloads filter state for Back/Forward');
$assert(str_contains($script, "cache: 'no-store'") && str_contains($script, "activeRequest.abort()"), 'requests preserve no-store behavior and cancel stale responses');

echo "RESULT {$passes} PASS / {$fails} FAIL\n";
exit($fails === 0 ? 0 : 1);
