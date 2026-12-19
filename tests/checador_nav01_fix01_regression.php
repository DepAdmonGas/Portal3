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
$adjustmentStateMessage = 'Selecciona un periodo.';
$adjustmentItems = [];
$adjustmentWorkers = [];
$adjustmentFilters = [];
$adjustmentPagination = ['page' => 1, 'per_page' => 25, 'total_records' => 0, 'total_pages' => 0];
$adjustmentSearch = '';
$adjustmentTypes = [];
$adjustmentStatuses = [];
$adjustmentWorkerOptionsMessage = '';
$adjustmentExcludedUnverified = 0;
$adjustmentWriteFeedback = null;
ob_start();
require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/workspace-adjustments.php';
$adjustmentsHtml = (string) ob_get_clean();

$assert(str_contains($adjustmentsHtml, 'id="adjustments-workspace-heading">Ajustes administrativos</h2>'), 'PHP partial render keeps the adjustments title in the blue header');
$assert(str_contains($adjustmentsHtml, 'ti ti-adjustments')
    && str_contains($adjustmentsHtml, 'Interlomas')
    && str_contains($adjustmentsHtml, 'id="m07-adjustments-options"'), 'PHP partial render retains icon, selected locality and actions menu');
$assert(str_contains($adjustmentsHtml, 'data-m07-adjustments-workspace'), 'title and header remain inside the root replaced by AJAX');

$adjustmentsJs = (string) file_get_contents(__DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.adjustments.init.js');
$assert(str_contains($adjustmentsJs, "parsed.querySelector('[data-m07-adjustments-workspace]')")
    && str_contains($adjustmentsJs, 'current.replaceWith(document.importNode(next, true))'), 'AJAX replacement inserts the rendered root that includes the restored title');

$controller = (string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php');
$reportView = (string) file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/punch-report.php');
$reportReader = (string) file_get_contents(__DIR__ . '/../app/Services/ChecadorRawPunchReadService.php');
$assert(str_contains($controller, "\$periodLabel = 'Rango personalizado (fecha local)';")
    && !str_contains($controller, "Rango personalizado (UTC)")
    && str_contains($reportView, 'Rango personalizado (fecha local)'), 'report labels selected custom dates as local dates');
$assert(str_contains($reportReader, 'SELECT DISTINCT d.id, d.nombre FROM op_rh_v2_marcaciones_crudas p')
    && str_contains($reportReader, 'p.id_estacion_resuelta = ?')
    && str_contains($reportReader, 'p.ocurrido_at_utc >= ?'), 'device options remain scoped to persisted events at the authorized locality and selected period');
$assert(str_contains($controller, "\$deviceOptions = \$localContext['devices'];")
    && str_contains($reportView, 'foreach (($deviceOptions ?? []) as $device)'), 'controller passes verified report device options to the selector');

echo "RESULT {$passes} PASS / {$fails} FAIL\n";
exit($fails === 0 ? 0 : 1);
