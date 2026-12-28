<?php

declare(strict_types=1);

use App\Controllers\ChecadorRemoteAttendanceController;

$root = dirname(__DIR__);
require_once $root . '/vendor/autoload.php';

$passed = 0;
$failed = 0;
$assert = static function (bool $ok, string $label) use (&$passed, &$failed): void {
    if ($ok) { $passed++; echo "PASS: {$label}\n"; }
    else { $failed++; echo "FAIL: {$label}\n"; }
};
$controller = file_get_contents($root . '/app/Controllers/ChecadorRemoteAttendanceController.php') ?: '';
$service = file_get_contents($root . '/app/Services/ChecadorRemoteAttendanceService.php') ?: '';
$identity = file_get_contents($root . '/app/Services/ChecadorPortalWorkerIdentityService.php') ?: '';
$view = file_get_contents($root . '/app/Views/departamento-operativo/2-recursos-humanos/checador/remote-attendance.php') ?: '';
$script = file_get_contents($root . '/public/assets/js/departamento-operativo/2-recursos-humanos/checador.remote-attendance.init.js') ?: '';
$routes = file_get_contents($root . '/routes/web.php') ?: '';

$parser = new ReflectionMethod(ChecadorRemoteAttendanceController::class, 'directoryParameters');
$parser->setAccessible(true);
$request = static fn(int $length, array $order = [], mixed $search = null, mixed $start = 0, mixed $draw = 3): array => [
    'draw' => $draw,
    'start' => $start,
    'length' => $length,
    'search' => $search ?? ['value' => '', 'regex' => false],
    'order' => $order,
];
$acceptedLengths = true;
foreach ([10, 25, 50, 100] as $length) {
    $parsed = $parser->invoke(null, $request($length));
    $acceptedLengths = $acceptedLengths && is_array($parsed) && $parsed['length'] === $length;
}
$assert($acceptedLengths, 'DataTables accepts only the four supported page lengths');
$asc = $parser->invoke(null, $request(25, [['column' => 0, 'dir' => 'asc']]));
$desc = $parser->invoke(null, $request(50, [['column' => '0', 'dir' => 'desc']]));
$assert(($asc['order'] ?? '') === 'asc' && ($desc['order'] ?? '') === 'desc', 'employee-name ascending and descending orders are parsed');
$invalidRequests = [
    $request(0), $request(-1), $request(11), $request(101),
    $request(10, [], ['value' => 'x', 'regex' => true]),
    $request(10, [['column' => 1, 'dir' => 'asc']]),
    $request(10, [['column' => 0, 'dir' => 'asc; drop table']]),
    $request(10, [['column' => 0, 'dir' => 'asc'], ['column' => 0, 'dir' => 'desc']]),
    $request(10, [], ['value' => str_repeat('x', 81), 'regex' => false]),
    $request(10, [], null, 10001),
    $request(10, [], null, 0, -1),
];
$rejected = true;
foreach ($invalidRequests as $invalid) $rejected = $rejected && $parser->invoke(null, $invalid) === null;
$assert($rejected, 'invalid lengths, regex search, unsupported sort, oversized search and page values are rejected');

$assert(str_contains($service, 'private const PAGE_LENGTHS = [10, 25, 50, 100]')
    && str_contains($service, 'orderBy(\'nombre_completo\', $orderDirection)')
    && str_contains($service, 'array_slice($workers, $start, $length)')
    && str_contains($service, "'recordsTotal' => \$total")
    && str_contains($service, "'recordsFiltered' => \$filtered"),
    'server-side directory preserves filtered counts and applies bounded paging and safe name order');
$validStatus = $parser->invoke(null, $request(10) + ['status' => 'ENABLED']);
$invalidStatus = $parser->invoke(null, $request(10) + ['status' => 'ALL;DROP']);
$statusFilter = new ReflectionMethod(App\Services\ChecadorRemoteAttendanceService::class, 'matchesDirectoryStatus');
$statusFilter->setAccessible(true);
$readyRow = ['identity_id' => 7, 'identity_state' => 'ACTIVE', 'account_active' => true, 'telegram_state' => 'VERIFIED',
    'workplaces' => [['current_schedule' => ['status' => 'assigned'], 'authorization_state' => 'CURRENT']]];
$pendingRow = $readyRow;
$pendingRow['workplaces'][0]['current_schedule']['status'] = 'unassigned';
$assert(($validStatus['status'] ?? '') === 'ENABLED' && $invalidStatus === null
    && $statusFilter->invoke(null, $readyRow, 'ENABLED') === true
    && $statusFilter->invoke(null, $pendingRow, 'SCHEDULE_PENDING') === true,
    'state filters are whitelisted, evaluated from persisted directory fields, and applied before server paging');
$assert(str_contains($script, 'ordering: true') && str_contains($script, 'lengthChange: true')
    && str_contains($script, 'lengthMenu: [10, 25, 50, 100]')
    && str_contains($script, 'length: request.length') && str_contains($script, 'order: request.order || []')
    && str_contains($script, 'status: directoryStatusFilter?.value || \'\'')
    && str_contains($view, 'id="remote-directory-status-filter"'),
    'DataTables sends supported paging, ordering and effective configuration status');
$assert(str_contains($identity, "'username' => (string) \$row->usuario")
    && str_contains($script, 'escapeHtml(acc.username)') && str_contains($script, 'ID #${Number(acc.id)}'),
    'account search result includes username and Select2 renders name, username, ID and position');

$assignmentStart = strpos($service, 'public function confirmWorkplaceAssignment(');
$assignmentEnd = $assignmentStart === false ? false : strpos($service, 'public function authorizeRemote(', $assignmentStart);
$assignmentMethod = $assignmentStart === false || $assignmentEnd === false ? '' : substr($service, $assignmentStart, $assignmentEnd - $assignmentStart);
$confirmControllerStart = strpos($controller, 'public function confirmWorkplaceAssignment(');
$confirmControllerEnd = $confirmControllerStart === false ? false : strpos($controller, 'public function workers(', $confirmControllerStart);
$confirmControllerMethod = $confirmControllerStart === false || $confirmControllerEnd === false
    ? '' : substr($controller, $confirmControllerStart, $confirmControllerEnd - $confirmControllerStart);
$assert($assignmentMethod !== ''
    && str_contains($assignmentMethod, 'authorizationContext($actorId, $workplaceId, true)')
    && str_contains($assignmentMethod, 'RESOLVED_NONE')
    && str_contains($assignmentMethod, 'resolveActiveRhWorkplaceSource')
    && str_contains($assignmentMethod, 'hasFutureCanonicalAssignment')
    && str_contains($assignmentMethod, 'WorkerWorkplaceAssignmentVersionService())->appendVersion(')
    && str_contains($assignmentMethod, 'recorded_by') && str_contains($assignmentMethod, 'recorded_at_utc')
    && str_contains($assignmentMethod, 'self_assignment_denied')
    && !str_contains($assignmentMethod, 'id_gas')
    && str_contains($assignmentMethod, 'rh_workplace_history_conflict'),
    'adscription bridge derives a unique active RH locality, rechecks effective scope, reuses matching history and appends only through the canonical writer');
$assert(str_contains($routes, "'/recursos-humanos/checador/asistencia-remota/adscripcion/confirmar', Route::auth(['ChecadorRemoteAttendanceController', 'confirmWorkplaceAssignment'])")
    && str_contains($confirmControllerMethod, "payload(['worker_id'])") && str_contains($confirmControllerMethod, 'self::requireCsrf($payload)')
    && !str_contains($confirmControllerMethod, "payload['effective_local_date']")
    && !str_contains($confirmControllerMethod, "payload['workplace_id']"),
    'confirmation endpoint is authenticated, CSRF-protected and accepts only the RH employee identifier');
$assert(!str_contains($view, 'remote-assignment-workplace') && !str_contains($view, 'remote-assignment-effective-date')
    && !str_contains($view, 'remote-config-reason')
    && !str_contains($view, 'remote-assignment-modal')
    && !str_contains($script, "post('adscripcion/confirmar'")
    && str_contains($service, "\$recordReason = 'Habilitación de asistencia remota'"),
    'the modal keeps RH locality read-only and independent actions do not submit a workplace bridge');
$assert(str_contains($service, "'assignment_state' => \$assignmentState")
    && str_contains($service, "'assignment_valid_from_utc'")
    && str_contains($service, "'assignment_recorded_by_name'")
    && str_contains($service, 'self_assignment_denied')
    && str_contains($script, 'selectedWorker.configuration_message')
    && str_contains($script, 'remote-configuration-prerequisite')
    && !str_contains($view, 'id="remote-configuration-prerequisite"'),
    'the directory exposes canonical RH provenance and uses one operation alert instead of a persistent secondary warning');

$linkHandler = strpos($script, "getElementById('remote-link-account')?.addEventListener('click'");
$scheduleHandler = strpos($script, "getElementById('remote-schedule-save')?.addEventListener('click'");
$authorizeHandler = strpos($script, "getElementById('remote-authorize-attendance')?.addEventListener('click'");
$revokeHandler = strpos($script, "getElementById('remote-confirm-revoke')?.addEventListener('click'");
$linkBody = $linkHandler === false || $scheduleHandler === false ? '' : substr($script, $linkHandler, $scheduleHandler - $linkHandler);
$scheduleBody = $scheduleHandler === false || $authorizeHandler === false ? '' : substr($script, $scheduleHandler, $authorizeHandler - $scheduleHandler);
$authorizeBody = $authorizeHandler === false || $revokeHandler === false ? '' : substr($script, $authorizeHandler, $revokeHandler - $authorizeHandler);
$assert(str_contains($view, 'id="remote-link-account"') && str_contains($view, 'id="remote-schedule-save"')
    && str_contains($view, 'id="remote-authorize-attendance"') && !str_contains($view, 'remote-config-save')
    && $linkBody !== '' && str_contains($linkBody, "post('vincular'") && str_contains($linkBody, "post('cuenta-limitada'")
    && str_contains($scheduleBody, "post('horario/guardar'") && str_contains($authorizeBody, "post('autorizar'")
    && !str_contains($linkBody, "post('horario/guardar'") && !str_contains($linkBody, "post('autorizar'")
    && !str_contains($scheduleBody, "post('vincular'") && !str_contains($scheduleBody, "post('autorizar'")
    && !str_contains($authorizeBody, "post('vincular'") && !str_contains($authorizeBody, "post('horario/guardar'")
    && str_contains($script, 'remote-authorization-fields')
    && str_contains($service, "\$actorCanAuthorizeAtWorkplace = !empty(\$context['decision']['allowed'])"),
    'link, schedule and authorization are independent and remain protected by server authorization');
$assert(str_contains($script, 'localDateTimeForSchedule(scheduleStart?.value || minimum')
    && str_contains($script, 'localDateTimeForSchedule(start, location.today_local')
    && str_contains($script, 'sameScheduleProfile(existingProfile, profile)')
    && str_contains($script, 'data-weekday-preset')
    && str_contains($script, "text-body`"),
    'schedule and authorization defaults share one station-local start, unchanged schedules are not rewritten, quick weekdays and readable alerts are present');

echo "SUMMARY {$passed} PASS / {$failed} FAIL\n";
exit($failed === 0 ? 0 : 1);
