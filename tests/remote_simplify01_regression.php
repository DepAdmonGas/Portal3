<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$paths = [
    'service' => 'app/Services/ChecadorRemoteAttendanceService.php',
    'controller' => 'app/Controllers/ChecadorRemoteAttendanceController.php',
    'view' => 'app/Views/departamento-operativo/2-recursos-humanos/checador/remote-attendance.php',
    'script' => 'public/assets/js/departamento-operativo/2-recursos-humanos/checador.remote-attendance.init.js',
    'm03' => 'app/Services/ChecadorWeeklyScheduleSqlWriteService.php',
    'm04' => 'app/Services/ChecadorShiftTemplateSqlWriteService.php',
    'capture_contract' => 'docs/architecture/CHECADOR_V2_REMOTE_CAPTURE_LOCAL_IMPLEMENTATION_ADDENDUM_V1.1.md',
    'addendum' => 'docs/v2/REMOTE_SIMPLIFY_01_ADDENDUM_20261218.md',
];
$source = [];
foreach ($paths as $key => $path) {
    $source[$key] = file_get_contents($root . '/' . $path);
    if (!is_string($source[$key])) {
        fwrite(STDERR, "MISSING_FILE=$path\n");
        exit(1);
    }
}

$passed = 0;
$failed = 0;
$assert = static function (bool $condition, string $label) use (&$passed, &$failed): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $label . "\n";
    $condition ? $passed++ : $failed++;
};

$service = $source['service'];
$globalStart = strpos($service, 'private function globalDirectory(');
$globalEnd = strpos($service, 'private function searchWorkersGlobally(', $globalStart ?: 0);
$globalBody = $globalStart === false || $globalEnd === false ? '' : substr($service, $globalStart, $globalEnd - $globalStart);
$directoryStart = strpos($service, 'public function directory(');
$directoryEnd = strpos($service, 'public function searchWorkers(', $directoryStart ?: 0);
$directoryBody = $directoryStart === false || $directoryEnd === false ? '' : substr($service, $directoryStart, $directoryEnd - $directoryStart);
$assert($globalBody !== '' && $directoryBody !== ''
    && str_contains($globalBody, "'remote_authorization_state' => \$remoteState")
    && str_contains($directoryBody, "'remote_authorization_state' => \$authorizationState")
    && str_contains($source['script'], "data: 'remote_authorization_state'"),
    'global and station DataTables rows both provide the state key used by the status column');
$assert(str_contains($globalBody, "\$configurationState === 'BRIDGE_REQUIRED' => 'UNCONFIGURED'")
    && str_contains($globalBody, "\$assignmentState !== 'RESOLVED_SINGLE' => 'WORKPLACE_REVIEW'")
    && str_contains($globalBody, "\$identity !== null && (string) \$identity->identity_state === 'REVOKED' => 'BLOCKED_IDENTITY'")
    && str_contains($globalBody, "\$telegramState !== 'VERIFIED' => 'BLOCKED_TELEGRAM'"),
    'global rows return an explicit readiness state for missing, ambiguous, revoked, and Telegram-pending cases');

$view = $source['view'];
$script = $source['script'];
$assert(str_contains($view, 'modal-xl modal-dialog-centered modal-dialog-scrollable')
    && str_contains($view, 'id="remote-link-account"')
    && str_contains($view, 'id="remote-schedule-save"')
    && str_contains($view, 'id="remote-authorize-attendance"')
    && !str_contains($view, 'remote-config-save')
    && !str_contains($view, 'remote-config-reason')
    && !str_contains($view, 'remote-assignment-workplace')
    && !str_contains($view, 'remote-assignment-effective-date')
    && !str_contains($view, 'id="remote-detail-modal"')
    && !str_contains($view, 'id="remote-assignment-modal"')
    && !str_contains($view, 'id="remote-schedule-modal"'),
    'configuration uses one centered scrollable XL modal and separate link, schedule and authorization controls');
$assert(str_contains($script, 'data-action="configure"')
    && str_contains($script, 'data-action="identity"')
    && str_contains($script, 'data-action="identity-unlink"')
    && str_contains($script, 'data-action="schedule"')
    && str_contains($script, 'data-action="authorize"')
    && str_contains($script, 'data-action="history"')
    && str_contains($script, 'data-action="revoke"')
    && str_contains($script, 'Vincular cuenta existente')
    && str_contains($script, 'Cambiar cuenta vinculada')
    && str_contains($script, 'Desvincular cuenta')
    && str_contains($script, 'Configurar horario')
    && str_contains($script, 'Modificar horario')
    && str_contains($script, 'Autorizar asistencia remota')
    && !str_contains($script, 'data-action="confirm-assignment"'),
    'row menu exposes state-appropriate link, change, unlink, schedule, authorization, history and revocation actions');

$linkStart = strpos($script, "document.getElementById('remote-link-account')?.addEventListener('click'");
$scheduleStart = strpos($script, "document.getElementById('remote-schedule-save')?.addEventListener('click'");
$authorizeStart = strpos($script, "document.getElementById('remote-authorize-attendance')?.addEventListener('click'");
$revokeStart = strpos($script, "document.getElementById('remote-confirm-revoke')?.addEventListener('click'");
$linkBody = $linkStart === false || $scheduleStart === false ? '' : substr($script, $linkStart, $scheduleStart - $linkStart);
$scheduleBody = $scheduleStart === false || $authorizeStart === false ? '' : substr($script, $scheduleStart, $authorizeStart - $scheduleStart);
$authorizeBody = $authorizeStart === false || $revokeStart === false ? '' : substr($script, $authorizeStart, $revokeStart - $authorizeStart);
$assert($linkBody !== '' && $scheduleBody !== '' && $authorizeBody !== ''
    && str_contains($linkBody, "post('vincular'") && !str_contains($linkBody, "post('horario/guardar'") && !str_contains($linkBody, "post('autorizar'")
    && str_contains($scheduleBody, "post('horario/guardar'") && !str_contains($scheduleBody, "post('vincular'") && !str_contains($scheduleBody, "post('autorizar'")
    && str_contains($authorizeBody, "post('autorizar'") && !str_contains($authorizeBody, "post('vincular'") && !str_contains($authorizeBody, "post('horario/guardar'"),
    'link, schedule and authorization submit only their own operation');

$assert(str_contains($linkBody, "post('vincular'")
    && str_contains($linkBody, "post('cuenta-limitada'")
    && str_contains($source['view'], 'Vincular cuenta existente')
    && str_contains($source['view'], 'Crear cuenta Portal3')
    && str_contains($source['addendum'], 'guardia central de `AuthMiddleware`'),
    'the same modal supports existing-account linking and server-guarded limited-account creation');
$assert(str_contains($source['m03'], "'reason' => \$auditReason")
    && str_contains($source['m03'], "'motivo' => \$reason")
    && !str_contains($source['m04'], "\$fingerprintPayload['reason'] = \$reason")
    && str_contains($source['m04'], "'reason' => \$reason"),
    'schedule reasons remain in immutable audit evidence and do not change the M04 idempotency payload');

$scheduleStart = strpos($service, 'public function scheduleEditor(');
$scheduleEnd = strpos($service, 'public function createRemoteFixedTemplate(', $scheduleStart ?: 0);
$scheduleBody = $scheduleStart === false || $scheduleEnd === false ? '' : substr($service, $scheduleStart, $scheduleEnd - $scheduleStart);
$writeStart = strpos($service, 'public function saveRemoteWorkerSchedule(');
$writeEnd = strpos($service, 'private function targetHasCanonicalWorkplaceForDates(', $writeStart ?: 0);
$writeBody = $writeStart === false || $writeEnd === false ? '' : substr($service, $writeStart, $writeEnd - $writeStart);
$membershipStart = strpos($service, 'private function canonicalWorkplaceFailureForDates(');
$membershipEnd = strpos($service, 'private function targetHasCanonicalWorkplaceForDates(', $membershipStart ?: 0);
$membershipBody = $membershipStart === false || $membershipEnd === false ? '' : substr($service, $membershipStart, $membershipEnd - $membershipStart);
$assert(str_contains($scheduleBody, 'authorizationContext($actorId, $workplaceId)')
    && str_contains($scheduleBody, 'canonicalWorkplaceFailureForDates(')
    && str_contains($writeBody, 'authorizationContext($actorId, $workplaceId)')
    && str_contains($writeBody, 'canonicalWorkplaceFailureForDates(')
    && str_contains($writeBody, 'canonicalM03DayCoverageFailure(')
    && str_contains($membershipBody, 'WorkerWorkplaceAssignmentResolver()')
    && str_contains($membershipBody, 'resolveAssignmentsForInstants($workerId, $instants)')
    && str_contains($writeBody, 'ChecadorWeeklyScheduleSqlWriteService($writeGuard)'),
    'schedule read and writes recheck actor, station and canonical membership per date while matching M03 local-midnight coverage');
$assert(str_contains($source['addendum'], 'antes de crear la autorización individual de captura')
    && str_contains($source['capture_contract'], 'the exact four POST commands')
    && !preg_match('/TelegramService::|TokenTelegram::(?:create|generateToken|revoke|delete)|getChatId\\s*\\(|raw_mark|marcacion_raw/i', $linkBody . $scheduleBody . $authorizeBody),
    'administration remains separate from Telegram association and the API-only capture writer');

printf("SUMMARY %d PASS / %d FAIL\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);
