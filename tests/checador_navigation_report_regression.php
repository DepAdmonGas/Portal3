<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\ChecadorPunchReportProjection;

$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $label) use (&$passes, &$fails): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $label . "\n";
    $condition ? $passes++ : $fails++;
};

$start = new DateTimeImmutable('2026-11-01', new DateTimeZone('UTC'));
$end = new DateTimeImmutable('2026-12-09', new DateTimeZone('UTC'));
$inclusiveDays = (int) $start->diff($end)->days + 1;
$assert($inclusiveDays === 39, 'the reported 2026-11-01 to 2026-12-09 period contains 39 inclusive local dates');
$assert(ChecadorPunchReportProjection::localIntervals('2026-11-01', '2026-12-09', [])['status'] === 'invalid', 'a 39-day period is rejected by the range guard before timezone resolution');
$assert(ChecadorPunchReportProjection::localIntervals('2026-11-01', '2026-12-01', [])['status'] === 'unavailable', 'a valid 31-day period proceeds to historical-zone resolution and fails closed when no zone evidence is supplied');
$assert(ChecadorPunchReportProjection::localIntervals('2026-12-02', '2026-12-01', [])['status'] === 'invalid', 'reversed report dates remain invalid');

$controller = file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php') ?: '';
$reportMethodStart = strpos($controller, 'public function punchReport(');
$reportMethodEnd = strpos($controller, 'public function punchReportWorkers(', $reportMethodStart === false ? 0 : $reportMethodStart);
$reportMethod = $reportMethodStart !== false && $reportMethodEnd !== false
    ? substr($controller, $reportMethodStart, $reportMethodEnd - $reportMethodStart)
    : '';
$rangeCheck = strpos($reportMethod, '$requestedRangeTooLong');
$zoneRead = strpos($reportMethod, 'localReportContext($requestedWorkplace, $fromDate, $toDate)');
$assert($rangeCheck !== false && $zoneRead !== false && $rangeCheck < $zoneRead, 'the report controller validates the 31-day maximum before reading historical timezone intervals');
$assert(str_contains($reportMethod, "?state=' . rawurlencode(\$token)") && str_contains($controller, "header('Location: ' . \$location, true, 303)"), 'report submissions use session-bound state plus POST/Redirect/GET (303)');
$assert(str_contains($reportMethod, 'Request::isAjax()') && str_contains($reportMethod, "'Cache-Control' => 'private, no-store"), 'AJAX submissions return no-store navigation data instead of document JSON');

$navigationMethod = strpos($controller, 'private function readOnlyNavigation(');
$assert($navigationMethod !== false
    && str_contains($controller, 'CsrfToken::validate($token)')
    && str_contains($controller, "'actor_id' => \$actorId, 'route' => \$route")
    && str_contains($controller, 'loadChecadorNavigationState($route, $stateToken)'), 'read-only POST navigation validates CSRF and binds opaque state to the actor and route');

$reportScript = file_get_contents(__DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.datatable.init.js') ?: '';
$assert(str_contains($reportScript, "event.preventDefault()") && str_contains($reportScript, "method: 'POST'")
    && str_contains($reportScript, 'window.location.assign(target.pathname + target.search)'), 'report filters and exports keep POST off the main document and navigate to the validated GET state');

echo "RESULT {$passes} PASS / {$fails} FAIL\n";
exit($fails === 0 ? 0 : 1);
