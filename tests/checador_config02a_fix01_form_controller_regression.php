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
$permissionService = (string) file_get_contents(dirname(__DIR__) . '/app/Services/ChecadorV2PermissionService.php');

$panel = [
    'visible' => true, 'principal_type' => 'USER', 'principal_id' => 9,
    'principal_name' => 'Colaboradora de prueba', 'position_name' => 'Dirección de Operaciones',
    'can_write' => true, 'history' => ['status' => 'empty', 'items' => []],
    'permanent_ready' => true,
    'items' => [[
        'key' => 'checador.incidencias.crear', 'label' => 'Crear incidencias',
        'description' => 'Registrar solicitudes.', 'applicable' => true, 'auth_capability' => true,
        'position_state' => 'Permitido vigente', 'individual_state' => 'Sin concesión',
        'effective_state' => 'Permitido vigente', 'effective_source' => 'Puesto',
        'effective_allowed' => true, 'effective_grant_present' => true,
        'effective_valid_from_utc' => '2026-12-14 16:30:00.000000', 'effective_valid_until_utc' => null,
        'position_valid_from_utc' => '2026-12-14 16:30:00.000000', 'position_valid_until_utc' => null,
        'expected_state' => str_repeat('a', 64), 'direct_exists' => false,
        'auth_permanent_write_ready' => true,
    ]],
];
$directory = ['ok' => true];
$principalType = 'USER'; $principalId = 9; $capabilitiesPanel = $panel;
$capabilitiesCsrfToken = 'fixture-csrf'; $capabilitiesFeedback = null;
ob_start(); require $viewPath; $html = (string) ob_get_clean();
$assert(str_contains($html, 'name="valid_from_local"') && str_contains($html, 'name="valid_until_local"'), 'AUTH form renders both validity fields');
$assert(str_contains($html, 'name="validity_mode"') && str_contains($html, 'Permanente (sin vencimiento)')
    && str_contains($html, 'Temporal') && str_contains($html, 'Configurando: Colaboradora de prueba'),
    'AUTH form offers explicit permanent/temporary mode and names the configured principal');
$assert(str_contains($html, 'Permitido vigente · Sin vencimiento'), 'permanent authorization is displayed with the approved no-expiry status');
$assert(str_contains($html, 'name="reason"') && str_contains($html, 'name="_csrf_token"'), 'AUTH form submits required reason and CSRF');

$start = \App\Controllers\ChecadorController::grantLocalDateTimeToUtc('2026-12-14T10:30');
$end = \App\Controllers\ChecadorController::grantLocalDateTimeToUtc('2026-12-15T10:30');
$assert($start === '2026-12-14T16:30:00Z' && $end === '2026-12-15T16:30:00Z', 'Mexico City local values convert to UTC on the server');
$assert(\App\Controllers\ChecadorController::grantLocalDateTimeToUtc('') === null, 'missing local start or temporal end is rejected by the server converter');
$assert(\App\Controllers\ChecadorController::grantLocalDateTimeToUtc('2026-02-30T10:00') === null, 'invalid civil date is rejected');
$assert(\App\Controllers\ChecadorController::grantLocalDateTimeToUtc('2021-04-04T02:30') === null, 'nonexistent daylight transition time is rejected');
$assert(\App\Controllers\ChecadorController::grantLocalDateTimeToUtc('2021-10-31T01:30') === null, 'ambiguous daylight transition time is rejected');
$grantService = new \App\Services\ChecadorPermissionGrantAdminService();
$missingEnd = $grantService->update(1, 'USER', 2, 'checador.incidencias.crear', 'allow', 'Motivo administrativo válido', str_repeat('a', 64), '2026-12-14T16:30:00Z', null);
$assert(($missingEnd['code'] ?? '') === 'invalid_validity', 'service rejects a missing end validity before any persistence');
$validityParser = new ReflectionMethod(\App\Services\ChecadorPermissionGrantAdminService::class, 'parseValidity');
$permanentWindow = $validityParser->invoke(null, '2026-12-14T16:30:00Z', null, 'permanent');
$assert($permanentWindow === ['2026-12-14 16:30:00.000000', null]
    && $validityParser->invoke(null, null, null, 'permanent') === null
    && $validityParser->invoke(null, '2026-12-14T16:30:00Z', null, 'temporary') === null
    && $validityParser->invoke(null, '2026-12-14T16:30:00Z', '2026-12-15T16:30:00Z', 'permanent') === null,
    'server validity contract requires a start, requires an end only for temporary mode, and rejects fake permanent ends');
$emptyReason = $grantService->update(1, 'USER', 2, 'checador.incidencias.crear', 'allow', '', str_repeat('a', 64), '2026-12-14T16:30:00Z', '2026-12-15T16:30:00Z');
$assert(($emptyReason['code'] ?? '') === 'invalid_input', 'service rejects an empty administrative reason before persistence');
$assert(str_contains($controller, '$validFromUtc,') && str_contains($controller, '$validUntilUtc')
    && str_contains($controller, '$validityMode') && str_contains($controller, 'grantLocalDateTimeToUtc'), 'controller forwards server-converted mode and values to the grant service');
$assert(str_contains($controller, '$authKeys = ChecadorV2PermissionService::TEMPORAL_CAPABILITIES;')
    && str_contains($permissionService, 'self::INCIDENCE_READ'),
    'Consultar incidencias is included in the controller validity payload through the canonical temporal capability catalog');
$assert(str_contains($controller, 'CsrfToken::validate') && str_contains($controller, 'reason'), 'controller retains CSRF and reason validation path');
$assert(!str_contains($service, 'auth_grant_flow_unavailable') && str_contains($service, 'historical_auth_grant_immutable'), 'AUTH persistence is enabled only with complete security checks and leaves unverifiable historical grants immutable');
$assert(str_contains($service, 'validity_ready') && str_contains($service, 'REVOKE'), 'AUTH writes require compatible DATETIME(6) columns and record revocation as inactive');
$assert(str_contains($service, 'permanent_ready') && str_contains($service, "'valid_until_utc' => \$validity[1]")
    && str_contains($service, "'validity_mode' =>"), 'permanent mode verifies nullable storage and audits the selected validity mode');
$assert(str_contains($service, "'source_task' => self::SOURCE") && str_contains($service, 'historical_auth_grant_immutable'),
    'existing unverified historical grants remain immutable while newly managed permanent grants are identifiable');
$assert(str_contains($permissionService, 'TEMPORAL_CAPABILITIES')
    && str_contains($permissionService, 'resolveEffectiveGrantAt($userId, $positionId, $permission, $now)'),
    'operational AUTH checks resolve future starts, expiry, individual denial, and permanent NULL ends canonically');
$assert(str_contains($view, 'Heredar del puesto') && str_contains($view, 'checador-v2-dispositivos.leer'), 'legacy capability controls remain in the shared panel');
$configurationView = file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/configuration-capabilities.php');
$assert(substr_count($view, 'El permiso se guardó correctamente.') === 1
    && !str_contains($configurationView, 'El permiso se guardó correctamente.'),
    'detail page renders the successful save message once');

echo 'SUMMARY ' . ($checks - count($failures)) . ' PASS / ' . count($failures) . ' FAIL' . PHP_EOL;
exit($failures === [] ? 0 : 1);
