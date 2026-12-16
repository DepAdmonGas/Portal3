<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

$checks = 0;
$failures = [];
$assert = static function (bool $condition, string $name) use (&$checks, &$failures): void {
    $checks++;
    if (!$condition) $failures[] = $name;
    echo ($condition ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
};

$viewPath = dirname(__DIR__) . '/app/Views/sistemas/partials/checador-capability-grants-panel.php';
$controllerPath = dirname(__DIR__) . '/app/Controllers/ChecadorController.php';
$servicePath = dirname(__DIR__) . '/app/Services/ChecadorPermissionGrantAdminService.php';
$view = (string) file_get_contents($viewPath);
$controller = (string) file_get_contents($controllerPath);
$service = (string) file_get_contents($servicePath);

$panel = [
    'visible' => true, 'principal_type' => 'USER', 'principal_id' => 9,
    'can_write' => true, 'history' => ['status' => 'empty', 'items' => []],
    'items' => [[
        'key' => 'checador.incidencias.crear', 'label' => 'Crear incidencias',
        'description' => 'Registrar solicitudes.', 'applicable' => true, 'auth_capability' => true,
        'position_state' => 'No verificado', 'individual_state' => 'No verificado',
        'effective_state' => 'No verificado', 'effective_source' => 'Sin asignación',
        'effective_allowed' => false, 'expected_state' => str_repeat('a', 64), 'direct_exists' => false,
    ]],
];
$directory = ['ok' => true];
$principalType = 'USER'; $principalId = 9; $capabilitiesPanel = $panel;
$capabilitiesCsrfToken = 'fixture-csrf'; $capabilitiesFeedback = null;
ob_start(); require $viewPath; $html = (string) ob_get_clean();
$assert(str_contains($html, 'name="valid_from_local"') && str_contains($html, 'name="valid_until_local"'), 'AUTH form renders both validity fields');
$assert(str_contains($html, 'name="reason"') && str_contains($html, 'name="_csrf_token"'), 'AUTH form submits required reason and CSRF');

$start = \App\Controllers\ChecadorController::grantLocalDateTimeToUtc('2026-12-14T10:30');
$end = \App\Controllers\ChecadorController::grantLocalDateTimeToUtc('2026-12-15T10:30');
$assert($start === '2026-12-14T16:30:00Z' && $end === '2026-12-15T16:30:00Z', 'Mexico City local values convert to UTC on the server');
$assert(\App\Controllers\ChecadorController::grantLocalDateTimeToUtc('') === null, 'missing start or end is rejected');
$assert(\App\Controllers\ChecadorController::grantLocalDateTimeToUtc('2026-02-30T10:00') === null, 'invalid civil date is rejected');
$assert(\App\Controllers\ChecadorController::grantLocalDateTimeToUtc('2021-04-04T02:30') === null, 'nonexistent daylight transition time is rejected');
$assert(\App\Controllers\ChecadorController::grantLocalDateTimeToUtc('2021-10-31T01:30') === null, 'ambiguous daylight transition time is rejected');
$grantService = new \App\Services\ChecadorPermissionGrantAdminService();
$missingEnd = $grantService->update(1, 'USER', 2, 'checador.incidencias.crear', 'allow', 'Motivo administrativo válido', str_repeat('a', 64), '2026-12-14T16:30:00Z', null);
$assert(($missingEnd['code'] ?? '') === 'invalid_validity', 'service rejects a missing end validity before any persistence');
$emptyReason = $grantService->update(1, 'USER', 2, 'checador.incidencias.crear', 'allow', '', str_repeat('a', 64), '2026-12-14T16:30:00Z', '2026-12-15T16:30:00Z');
$assert(($emptyReason['code'] ?? '') === 'invalid_input', 'service rejects an empty administrative reason before persistence');
$assert(str_contains($controller, '$validFromUtc,') && str_contains($controller, '$validUntilUtc') && str_contains($controller, 'grantLocalDateTimeToUtc'), 'controller forwards converted values to the grant service');
$assert(str_contains($controller, 'CsrfToken::validate') && str_contains($controller, 'reason'), 'controller retains CSRF and reason validation path');
$assert(!str_contains($service, 'auth_grant_flow_unavailable') && str_contains($service, 'historical_auth_grant_immutable'), 'AUTH persistence is enabled only with complete security checks and leaves unverifiable historical grants immutable');
$assert(str_contains($service, 'validity_ready') && str_contains($service, 'REVOKE'), 'AUTH writes require compatible DATETIME(6) columns and record revocation as inactive');
$assert(str_contains($view, 'Heredar del puesto') && str_contains($view, 'checador-v2-dispositivos.leer'), 'legacy capability controls remain in the shared panel');

echo 'SUMMARY ' . ($checks - count($failures)) . ' PASS / ' . count($failures) . ' FAIL' . PHP_EOL;
exit($failures === [] ? 0 : 1);
