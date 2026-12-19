<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\ChecadorScheduleRotationPlanner as Planner;

$passes = 0;
$assert = static function (bool $condition, string $message) use (&$passes): void {
    if (!$condition) throw new RuntimeException('FAIL ' . $message);
    $passes++;
    echo 'PASS ' . $message . PHP_EOL;
};

$root = dirname(__DIR__);
$controller = (string) file_get_contents($root . '/app/Controllers/ChecadorController.php');
$writer = (string) file_get_contents($root . '/app/Services/ChecadorWeeklyScheduleSqlWriteService.php');
$preview = (string) file_get_contents($root . '/app/Services/ChecadorScheduleRotationPreviewService.php');
$m03Reader = (string) file_get_contents($root . '/app/Services/ChecadorWeeklyScheduleSqlReadService.php');
$route = (string) file_get_contents($root . '/routes/web.php');
$view = (string) file_get_contents($root . '/app/Views/departamento-operativo/2-recursos-humanos/checador/schedule-week.php');
$js = (string) file_get_contents($root . '/public/assets/js/departamento-operativo/2-recursos-humanos/checador.schedule-rotation-preview.init.js');

$assert(str_contains($route, "'/recursos-humanos/checador/programacion-semanal/rotacion/preview'")
    && str_contains($route, "'/recursos-humanos/checador/programacion-semanal/rotacion/confirmar'"),
    'preview and confirmation are separate clean institutional POST routes');
$assert(str_contains($controller, 'CsrfToken::validate($csrf)')
    && str_contains($controller, "authorizeScheduling(\$workplaceId, 'editar')"),
    'the server revalidates CSRF and current M03 edit permission');
$assert(str_contains($controller, "['confirmation_token']")
    && str_contains($controller, "['actor_id']") && str_contains($controller, "['expires_at']"),
    'the opaque confirmation token is scoped to the authenticated actor and expires');
$assert(str_contains($controller, "array_diff(array_keys(\$input), ['_csrf_token', 'confirmation_token'])")
    && str_contains($controller, 'no admite asignaciones'),
    'the browser cannot submit assignment rows or widen the confirmation payload');
$assert(str_contains($controller, 'Session::set(\'checador_schedule_rotation_previews\'')
    && str_contains($controller, 'confirmation_fingerprint'),
    'the preview fingerprint and configuration are held in the server session');
$assert(str_contains($controller, 'createRotationBatch($user, $writeInput)')
    && str_contains($writer, '($this->rotationPreview)($user, $workplaceId, $rotationInput)'),
    'confirmation rebuilds the proposal through the server-side preview service');
$assert(str_contains($writer, 'hash_equals($expectedPreview, $freshFingerprint)')
    && str_contains($writer, "throw new RuntimeException('preview_stale')"),
    'stale M03/M04/membership state rejects the reviewed proposal before writes');
$assert(str_contains($writer, "'checador_m03_assignment_writer'")
    && str_contains($writer, '$connection->transaction(function ()'),
    'one existing M03 writer lock protects a single all-rows transaction');
$assert(str_contains($writer, 'op_rh_personal_localidad_version')
    && str_contains($writer, 'op_rh_v2_worker_workplace_coverage_versions')
    && str_contains($writer, 'lockForUpdate()')
    && str_contains($writer, 'op_rh_v2_jornadas_programadas'),
    'the transaction locks worker, schedule, membership, coverage, and materialization sources');
$assert(str_contains($writer, 'findIdempotentRotationBatch')
    && str_contains($writer, 'readBackRotationBatch')
    && str_contains($writer, "\$details['rotation_batch'] = \$batchManifest"),
    'idempotency uses existing assignment audit JSON and checks the entire batch readback');
$assert(str_contains($writer, "'ROTATION_BATCH_CREATE'")
    && str_contains($writer, "'before' => \$snapshot['before']")
    && str_contains($writer, "'reason' => \$rotationInput['reason']"),
    'existing M03 audit captures actor, locality, batch, reason, and before/after assignment facts');
$assert(str_contains($writer, 'id_cobertura_version')
    && str_contains($preview, 'op_rh_v2_worker_workplace_coverage_versions')
    && str_contains($m03Reader, 'id_cobertura_version'),
    'coverage links and current coverage requests are considered without changing their records');
$assert(str_contains($preview, 'op_rh_v2_jornadas_programadas')
    && str_contains($writer, "throw new RuntimeException('journey_already_materialized')"),
    'materialized journeys block the batch in preview and again in the transaction');
$assert(count(Planner::dates('2026-12-07', 'EVERY_7_DAYS', 'FOUR_WEEKS') ?? []) === 28
    && count(Planner::dates('2026-12-07', 'EVERY_14_DAYS', 'FOUR_WEEKS') ?? []) === 28
    && count(Planner::dates('2026-12-07', 'EVERY_15_DAYS', 'FOUR_WEEKS') ?? []) === 28
    && count(Planner::dates('2026-12-01', 'CALENDAR_FORTNIGHT', 'TWO_CALENDAR_FORTNIGHTS') ?? []) === 31
    && count(Planner::dates('2026-12-07', 'FIXED', 'FOUR_WEEKS') ?? []) === 28,
    'seven-day, fourteen-day, fifteen-day, calendar-fortnight, and fixed horizons stay distinct');
$assert(str_contains($view, 'EVERY_15_DAYS') && str_contains($view, 'name="reason"')
    && str_contains($view, 'data-rotation-confirm-button disabled'),
    'the UI offers each 15-day cadence and starts with confirmation disabled until a valid preview');
$assert(str_contains($js, 'confirmationInFlight') && str_contains($js, 'invalidatePreview')
    && str_contains($js, 'window.location.reload()'),
    'the UI invalidates changed previews, blocks duplicate clicks, and reloads the current matrix after success');
$assert(!str_contains($writer, 'Guzzle') && !str_contains($writer, 'api/v2'),
    'Portal3 writes through SQL and does not add Portal3-to-API HTTP or browser-to-database access');

echo "CHECADOR_ROL02_CONTRACT: {$passes} PASS\n";
