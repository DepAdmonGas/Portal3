<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Controllers\ChecadorEmployeeAttendanceController;

$root = dirname(__DIR__);
$read = static fn(string $path): string => file_get_contents($root . '/' . $path) ?: '';
$service = $read('app/Services/ChecadorEmployeeRemoteAttendanceService.php');
$controller = $read('app/Controllers/ChecadorEmployeeAttendanceController.php');
$view = $read('app/Views/home/mi-asistencia.php');
$javascript = $read('public/assets/js/home/mi-asistencia.init.js');
$routes = $read('routes/web.php');
$captureClient = $read('app/Services/ChecadorPortalCaptureClient.php');
$homeController = $read('app/Controllers/HomeController.php');
$menuController = $read('app/Controllers/MenuController.php');
$limitedAccess = $read('app/Services/LimitedPortalAccountAccessService.php');
$authMiddleware = $read('app/Middleware/AuthMiddleware.php');

$passed = 0;
$failed = 0;
$assert = static function (bool $condition, string $label) use (&$passed, &$failed): void {
    echo ($condition ? 'PASS' : 'FAIL') . ': ' . $label . "\n";
    $condition ? $passed++ : $failed++;
};

$assert(str_contains($routes, "'/mi-asistencia', Route::auth(['ChecadorEmployeeAttendanceController', 'index'])")
    && str_contains($routes, "'/mi-asistencia/operacion', Route::auth(['ChecadorEmployeeAttendanceController', 'createOperation'])")
    && str_contains($routes, "'/mi-asistencia/desafio', Route::auth(['ChecadorEmployeeAttendanceController', 'issueChallenge'])")
    && str_contains($routes, "'/mi-asistencia/confirmar', Route::auth(['ChecadorEmployeeAttendanceController', 'confirm'])")
    && str_contains($routes, "'/mi-asistencia/resultado', Route::auth(['ChecadorEmployeeAttendanceController', 'result'])"),
    'employee page and four capture commands require the institutional authenticated route');

$assert(str_contains($service, 'Auth::check()') && str_contains($service, 'Auth::id()')
    && str_contains($service, "where('id_usuario', \$userId)")
    && str_contains($service, 'resolveAssignments($workerId, $nowInstant)')
    && str_contains($service, '$nowDate->format(')
    && str_contains($service, 'REMOTE_ATTENDANCE_MANAGE')
    && str_contains($service, 'TokenTelegram::verifiedBindingForUser'),
    'capture context uses RFC3339 UTC for canonical membership and the signed-in account, active employment link, authorization and verified Telegram binding');

$rawSqlUtc = '2026-12-19 19:58:55.026429';
$isoUtc = (new DateTimeImmutable($rawSqlUtc, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
$assert(\App\Services\WorkplaceTimezoneTimestamp::normalize($isoUtc) === $rawSqlUtc
    && $isoUtc === '2026-12-19T19:58:55.026429Z',
    'SQL UTC DATETIME is converted to a strict RFC3339 UTC instant accepted by the canonical resolver');

$assert(str_contains($service, 'private function todaySchedule(')
    && str_contains($service, 'ChecadorWeeklyScheduleSqlReadService')
    && str_contains($service, 'resolveAssignmentsForInstants(')
    && str_contains($service, 'verifiedMealBreak(')
    && str_contains($service, 'REMOTE_ATTENDANCE_SCHEDULE')
    && str_contains($service, "'Pausa '")
    && str_contains($service, "'Comida '"),
    'today schedule uses M03 and calls a break meal only when M04 audit metadata proves it');

$historyStart = strpos($service, 'private function recentOwnMarks(');
$historyEnd = $historyStart === false ? false : strpos($service, 'private function verifiedMealBreak(', $historyStart);
$history = $historyStart === false || $historyEnd === false ? '' : substr($service, $historyStart, $historyEnd - $historyStart);
$assert($history !== '' && str_contains($history, "where('id_personal_resuelto', (int) \$context['worker_id'])")
    && str_contains($history, "where('ocurrido_at_utc', '>=', \$cutoff)")
    && str_contains($history, 'orderByDesc(\'ocurrido_at_utc\')')
    && str_contains($history, 'max(1, min(100, $limit))')
    && str_contains($history, 'effective_timezone')
    && !preg_match('/(?:insert|update|delete)\s*\([^\n]*' . preg_quote('op_rh_v2_marcaciones_crudas', '/') . '/i', $history),
    'history is bounded, read-only and scoped to the authenticated employee with event-recorded local time');

$assert(str_contains($service, 'private function captureReadiness(')
    && str_contains($service, 'remoteAuthorizationState(')
    && str_contains($service, "if (\$requireCapture)")
    && str_contains($service, "\$this->todaySchedule(\$result)['status'] ?? ''")
    && str_contains($service, "'pending_requirements' => \$readiness['requirements']")
    && str_contains($view, 'Configuración pendiente')
    && str_contains($view, 'Revisar Telegram en Perfil'),
    'personal state stays readable while strict capture still requires authorization, today schedule, Telegram and station readiness');

$assert(str_contains($view, 'employee-history-previous') && str_contains($view, 'employee-history-next')
    && str_contains($javascript, 'updateHistoryPagination')
    && str_contains($javascript, 'const pageSize = 10'),
    'own attendance history has bounded ten-row paging and no access to another employee');

$assert(str_contains($controller, "'localDateTime' =>") && str_contains($controller, "'latestMark' =>")
    && str_contains($controller, "'history' =>") && str_contains($controller, "'historyAvailable' =>")
    && str_contains($view, 'Hora local') && str_contains($view, 'Horario laboral de hoy')
    && str_contains($view, 'Última marcación') && str_contains($view, 'Marcaciones de hoy')
    && str_contains($view, 'Mi historial de marcaciones') && str_contains($view, 'id="employee-capture-start"')
    && str_contains($javascript, 'Código vigente por') && str_contains($view, 'Registrar asistencia')
    && str_contains($view, 'text-body'),
    'Mi asistencia displays station-local time, today M03 schedule, last mark and own history with readable alerts');

$assert(str_contains($captureClient, "'/operations'") && substr_count($captureClient, 'return $this->post(') === 4
    && str_contains($controller, 'self::requireCsrf($payload)')
    && str_contains($javascript, "post('operacion'") && str_contains($javascript, "post('desafio'")
    && str_contains($javascript, "post('confirmar'") && str_contains($javascript, 'text-body')
    && !str_contains($javascript, 'chat_id') && !str_contains($javascript, 'getChatId('),
    'browser preserves the narrow CSRF-protected API capture flow without exposing Telegram identifiers or adding a capture writer');

$assert(str_contains($homeController, "header('Location: /mi-asistencia', true, 303)")
    && str_contains($homeController, 'LimitedPortalAccountAccessService::isLimited($userId)')
    && str_contains($homeController, "View::render('home/index',"),
    'limited employee accounts open Mi asistencia after login while ordinary accounts keep institutional Home');
$pageFailureStatus = new ReflectionMethod(ChecadorEmployeeAttendanceController::class, 'pageFailureStatus');
$pageFailureStatus->setAccessible(true);
$assert($pageFailureStatus->invoke(null, 'permission_denied') === 403
    && $pageFailureStatus->invoke(null, 'context_unavailable') === 503
    && $pageFailureStatus->invoke(null, 'timezone_unavailable') === 503
    && str_contains($authMiddleware, "ChecadorLocalDiagnosticTrace::begin('GET', '/mi-asistencia')")
    && str_contains($authMiddleware, "'account_kind' => \$accountKind")
    && str_contains($authMiddleware, "'decision' => 'session_payload_mismatch'"),
    'Mi asistencia keeps eligibility denials as 403, reports operational failures as 503, and traces the authenticated actor before middleware decisions');
$assert(str_contains($menuController, 'LimitedPortalAccountAccessService::isLimited($userId)')
    && str_contains($menuController, "'ruta' => '/mi-asistencia'")
    && str_contains($limitedAccess, "'/menu'"),
    'employee sidebar exposes Mi asistencia without unlocking administrative modules or blocking the menu endpoint');

$confirmStart = strpos($service, 'public function confirm(');
$confirmEnd = $confirmStart === false ? false : strpos($service, 'public function result(', $confirmStart);
$confirmSource = $confirmStart === false || $confirmEnd === false ? '' : substr($service, $confirmStart, $confirmEnd - $confirmStart);
$assert($confirmSource !== '' && str_contains($confirmSource, "'server_confirmed_at_local'")
    && str_contains($confirmSource, '$this->page((int) $user->id)')
    && str_contains($confirmSource, "'today_marks'") && str_contains($confirmSource, "'latest_mark'")
    && str_contains($javascript, 'result.server_confirmed_at_local')
    && str_contains($javascript, "document.getElementById('employee-history-content')")
    && str_contains($javascript, "document.getElementById('employee-today-marks')")
    && !str_contains($javascript, 'window.location.reload'),
    'confirmed receipt time and persisted history refresh from the server without reloading the page');

printf("SUMMARY %d PASS / %d FAIL\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);
