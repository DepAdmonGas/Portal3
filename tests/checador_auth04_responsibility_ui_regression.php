<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Controllers\ChecadorResponsibilityController;
use App\Services\ChecadorResponsibilityUiService;
use App\Services\ChecadorV2PermissionService;

$passed = 0;
$failed = 0;

function auth04_assert(bool $condition, string $label): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  [OK] {$label}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}\n";
    }
}

function auth04_actor(int $id = 10, int $positionId = 13, int $status = 0): object
{
    return (object) [
        'id' => $id,
        'id_puesto' => $positionId,
        'estatus' => $status,
        'nombre' => 'Directora de Operaciones',
    ];
}

function auth04_workplaces(): array
{
    return [
        ['id' => 1, 'nombre' => 'Interlomas', 'kind' => 'station'],
        ['id' => 2, 'nombre' => 'Palo Solo', 'kind' => 'station'],
    ];
}

function auth04_valid_rules(array $extra = []): array
{
    $base = [
        ['action' => 'CREATE', 'incidence_type' => '*', 'mode' => 'POSITION', 'position_ids' => [6, 8], 'user_ids' => []],
        ['action' => 'REVISE', 'incidence_type' => '*', 'mode' => 'POSITION', 'position_ids' => [6], 'user_ids' => []],
        ['action' => 'APPROVE', 'incidence_type' => '*', 'mode' => 'POSITION_AND_USER', 'position_ids' => [13], 'user_ids' => [201]],
        ['action' => 'REJECT', 'incidence_type' => '*', 'mode' => 'USER', 'position_ids' => [], 'user_ids' => [201, 202]],
        ['action' => 'REVOKE', 'incidence_type' => '*', 'mode' => 'POSITION', 'position_ids' => [13], 'user_ids' => []],
    ];
    return array_merge($base, $extra);
}

function auth04_make_service(array $overrides = []): ChecadorResponsibilityUiService
{
    $now = $overrides['now'] ?? new DateTimeImmutable('2026-12-14T18:00:00Z');
    $canConfigure = $overrides['can_configure'] ?? true;
    $effective = $overrides['effective'] ?? ['status' => 'NOT_MIGRATED'];
    $history = $overrides['history'] ?? ['status' => 'NOT_MIGRATED', 'items' => []];
    $versionDetails = $overrides['version_details'] ?? [];
    $positions = $overrides['positions'] ?? [
        ['id' => 6, 'name' => 'Encargado de Estación'],
        ['id' => 8, 'name' => 'Asistente Administrativo'],
        ['id' => 13, 'name' => 'Dirección de Operaciones'],
    ];
    $users = $overrides['users'] ?? [
        ['id' => 201, 'name' => 'María López', 'position_id' => 13, 'position_name' => 'Dirección de Operaciones'],
        ['id' => 202, 'name' => 'Carlos Ruiz', 'position_id' => 6, 'position_name' => 'Encargado de Estación'],
        ['id' => 203, 'name' => 'Ana Torres', 'position_id' => 8, 'position_name' => 'Asistente Administrativo'],
    ];
    $policyRead = $overrides['policy'] ?? [
        'ok' => true,
        'data' => [
            'policy' => [
                'policy_version' => 3,
                'effective_from_local_date' => '2026-12-01',
                'incidence_authorization_rules' => [
                    'AUTHORIZED_LATENESS' => false,
                    'AUTHORIZED_EARLY_DEPARTURE' => false,
                    'VACATION' => true,
                    'PERMISSION' => true,
                    'DISABILITY' => true,
                    'OFFICIAL_MISSION' => true,
                ],
            ],
        ],
    ];
    $publisher = $overrides['publisher'] ?? static fn(): array => [
        'ok' => true,
        'version_id' => 99,
        'version' => 1,
        'effective_from_utc' => '2026-12-14 19:00:00.000000',
        'idempotent' => false,
    ];

    return new ChecadorResponsibilityUiService(
        null,
        null,
        static fn(): DateTimeImmutable => $now,
        static fn(): string => 'America/Mexico_City',
        static fn(): array => $policyRead,
        static function (int $uid, int $pid, string $perm) use ($canConfigure): array {
            if ($perm === ChecadorV2PermissionService::INCIDENCE_CONFIGURE) {
                return [
                    'allowed' => $canConfigure,
                    'validity_supported' => true,
                    'reason' => $canConfigure ? 'allowed' : 'grant_missing',
                ];
            }
            return [
                'allowed' => true,
                'validity_supported' => true,
                'reason' => 'allowed',
            ];
        },
        static fn(int $uid, int $wid): array => [
            'allowed' => true,
            'workplace_id' => $wid,
            'workplaces' => [['id' => $wid]],
        ],
        static fn(): array => $positions,
        static fn(): array => $users,
        static fn(): array => $versionDetails,
        static fn(): array => $effective,
        static fn(): array => $history,
        $publisher
    );
}

echo "=== AUTH-04 Responsibility UI Regression Tests ===\n";

// 1. State 1: Unconfigured locality / Legacy model (NOT_MIGRATED)
$svcLegacy = auth04_make_service();
$wsLegacy = $svcLegacy->loadWorkspace(auth04_actor(), 1, auth04_workplaces());
auth04_assert($wsLegacy['ok'] === true && $wsLegacy['state'] === 'legacy_model', 'State 1: NOT_MIGRATED maps to legacy_model');
auth04_assert(($wsLegacy['model']['badge_label'] ?? '') === 'Configuración general'
    && ($wsLegacy['state'] ?? '') === 'legacy_model', 'State 1: Business label changes while the internal legacy state remains stable');
auth04_assert(count($wsLegacy['actions'] ?? []) === 5, 'State 1: Presents all 5 administrative actions');
auth04_assert(($wsLegacy['history']['status'] ?? '') === 'empty', 'State 1: History is empty for unconfigured locality');

// 2. State 2: Active valid configuration (EFFECTIVE) + specific rule + invalid specific rule callout + substitutes
$rulesActive = auth04_valid_rules([
    ['action' => 'APPROVE', 'incidence_type' => 'VACATION', 'mode' => 'USER', 'position_ids' => [], 'user_ids' => [201], 'valid' => true],
    ['action' => 'REVOKE', 'incidence_type' => 'DISABILITY', 'mode' => 'POSITION_AND_USER', 'position_ids' => [13], 'user_ids' => [], 'valid' => false],
]);
$svcActive = auth04_make_service([
    'effective' => [
        'status' => 'EFFECTIVE',
        'version_id' => 50,
        'version' => 2,
        'effective_from_utc' => '2026-12-10 12:00:00.000000',
        'effective_until_utc' => null,
        'published_by_user_id' => 201,
        'published_by_position_id' => 13,
        'rules' => $rulesActive,
    ],
    'history' => [
        'status' => 'OK',
        'items' => [
            [
                'version_id' => 49, 'version' => 1,
                'effective_from_utc' => '2026-12-01 12:00:00.000000', 'effective_until_utc' => '2026-12-10 12:00:00.000000',
                'status' => 'SUPERSEDED', 'published_by_user_id' => 201, 'published_by_position_id' => 13,
            ],
            [
                'version_id' => 50, 'version' => 2,
                'effective_from_utc' => '2026-12-10 12:00:00.000000', 'effective_until_utc' => null,
                'status' => 'LATEST', 'published_by_user_id' => 201, 'published_by_position_id' => 13,
            ],
        ],
    ],
    'version_details' => [
        49 => [
            'version_id' => 49, 'version' => 1, 'reason' => 'Configuración inicial de prueba',
            'published_at_utc' => '2026-12-01 11:00:00.000000', 'published_by_user_id' => 201,
            'rules' => auth04_valid_rules(),
        ],
        50 => [
            'version_id' => 50, 'version' => 2, 'reason' => 'Regla específica para vacaciones',
            'published_at_utc' => '2026-12-10 11:30:00.000000', 'published_by_user_id' => 201,
            'rules' => $rulesActive,
        ],
    ],
]);
$wsActive = $svcActive->loadWorkspace(auth04_actor(), 1, auth04_workplaces());
auth04_assert($wsActive['state'] === 'effective' && ($wsActive['model']['version'] ?? 0) === 2, 'State 2: EFFECTIVE loads v2');
auth04_assert(($wsActive['model']['invalid_specific_count'] ?? 0) === 1, 'State 2: Detects invalid specific rule without fallback');
auth04_assert(($wsActive['actions'][0]['general']['has_substitutes'] ?? false) === true, 'State 2: Multi-select CREATE flags informational substitute coverage');
auth04_assert(($wsActive['actions'][2]['general']['mode_label'] ?? '') === 'Por puesto y persona', 'State 2: POSITION_AND_USER displays human label');
auth04_assert(count($wsActive['history']['items'] ?? []) === 2 && ($wsActive['history']['items'][0]['version'] ?? 0) === 2, 'State 2: History ordered newest first with readable summaries');
auth04_assert(($wsActive['policies']['status'] ?? '') === 'ready' && count($wsActive['policies']['items'] ?? []) === 5, 'State 2: M11 read-only policies loaded for all 5 active incidence types (OFFICIAL_MISSION retired)');

// 3. State 3: Future scheduled (FUTURE_ONLY)
$svcFuture = auth04_make_service([
    'effective' => [
        'status' => 'FUTURE_ONLY',
        'next_version' => 1,
        'next_effective_from_utc' => '2026-12-20 12:00:00.000000',
    ],
]);
$wsFuture = $svcFuture->loadWorkspace(auth04_actor(), 1, auth04_workplaces());
auth04_assert($wsFuture['state'] === 'future_only' && ($wsFuture['model']['badge_label'] ?? '') === 'Vigencia programada', 'State 3: FUTURE_ONLY maps to Vigencia programada');

// 4. State 4: Expired configuration (EXPIRED)
$svcExpired = auth04_make_service([
    'effective' => [
        'status' => 'EXPIRED',
        'version_id' => 50,
        'version' => 2,
        'effective_until_utc' => '2026-12-13 23:59:59.000000',
    ],
]);
$wsExpired = $svcExpired->loadWorkspace(auth04_actor(), 1, auth04_workplaces());
auth04_assert($wsExpired['state'] === 'expired' && ($wsExpired['model']['badge_label'] ?? '') === 'Configuración vencida', 'State 4: EXPIRED maps to Configuración vencida (fail-closed)');

// 5. State 5: Invalid configuration (INVALID_CONFIGURATION)
$svcInvalid = auth04_make_service([
    'effective' => ['status' => 'INVALID_CONFIGURATION', 'version' => 3],
]);
$wsInvalid = $svcInvalid->loadWorkspace(auth04_actor(), 1, auth04_workplaces());
auth04_assert($wsInvalid['state'] === 'invalid_configuration' && ($wsInvalid['model']['badge_label'] ?? '') === 'Configuración inválida', 'State 5: INVALID_CONFIGURATION maps to Configuración inválida');

// 6. State 6: User without configure permission
$svcReadOnly = auth04_make_service(['can_configure' => false]);
$wsReadOnly = $svcReadOnly->loadWorkspace(auth04_actor(), 1, auth04_workplaces());
auth04_assert(($wsReadOnly['permissions']['can_configure'] ?? true) === false, 'State 6: User without INCIDENCE_CONFIGURE gets read-only UI');
auth04_assert(!empty($wsReadOnly['permissions']['read_only_notice']), 'State 6: Read-only notice present');
$denyPreview = $svcReadOnly->buildReviewPreview(auth04_actor(), 1, auth04_valid_rules(), '2026-12-14T13:00', null, 'Prueba', 0, auth04_workplaces());
auth04_assert(($denyPreview['ok'] ?? true) === false && ($denyPreview['code'] ?? '') === 'configuration_capability_denied', 'State 6: Preview denied server-side without configure permission');
$denyPublish = $svcReadOnly->publishConfiguration(auth04_actor(), 1, auth04_valid_rules(), '2026-12-14T13:00', null, 'Prueba', 0, 'idem-1', auth04_workplaces());
auth04_assert(($denyPublish['ok'] ?? true) === false && ($denyPublish['http_status'] ?? 0) === 403, 'State 6: Publish denied 403 server-side without configure permission');

// 7. State 7: User out of locality scope
$wsOutOfScope = $svcLegacy->loadWorkspace(auth04_actor(), 999, auth04_workplaces());
auth04_assert(($wsOutOfScope['ok'] ?? true) === false && ($wsOutOfScope['state'] ?? '') === 'out_of_scope', 'State 7: Out-of-scope locality blocked in loadWorkspace');
$gateOutOfScope = ChecadorResponsibilityController::evaluateAccess(
    999,
    static fn(): object => auth04_actor(),
    static fn(): array => ['allowed' => true, 'workplaces' => auth04_workplaces()]
);
auth04_assert($gateOutOfScope['allowed'] === false && $gateOutOfScope['status'] === 403 && $gateOutOfScope['reason'] === 'requested_station_out_of_scope', 'State 7: Controller evaluateAccess rejects out-of-scope station with 403');
$gateUnauth = ChecadorResponsibilityController::evaluateAccess(null, static fn(): ?object => null);
auth04_assert($gateUnauth['allowed'] === false && $gateUnauth['status'] === 401, 'State 7b: Unauthenticated access rejected with 401');

// 8 & 9. States 8 & 9: Empty positions / empty eligible users
$svcEmptyCatalogs = auth04_make_service(['positions' => [], 'users' => []]);
$wsEmpty = $svcEmptyCatalogs->loadWorkspace(auth04_actor(), 1, auth04_workplaces());
$noticeCodes = array_column($wsEmpty['catalogs']['notices'] ?? [], 'code');
auth04_assert(in_array('no_positions', $noticeCodes, true), 'State 8: Empty positions catalog surfaces explicit notice');
auth04_assert(in_array('no_eligible_users', $noticeCodes, true), 'State 9: Empty eligible users catalog surfaces explicit notice');

// 10. State 10: Load error (DEPENDENCY_UNAVAILABLE) + unavailable policies & history
$svcLoadErr = auth04_make_service([
    'effective' => ['status' => 'DEPENDENCY_UNAVAILABLE'],
    'history' => ['status' => 'DEPENDENCY_UNAVAILABLE', 'items' => []],
    'policy' => ['ok' => false, 'error' => 'attendance_policy_read_failed'],
]);
$wsLoadErr = $svcLoadErr->loadWorkspace(auth04_actor(), 1, auth04_workplaces());
auth04_assert($wsLoadErr['ok'] === false && $wsLoadErr['state'] === 'load_error', 'State 10: DEPENDENCY_UNAVAILABLE maps to load_error without fake defaults');
auth04_assert(($wsLoadErr['policies']['status'] ?? '') === 'unavailable' && ($wsLoadErr['policies']['items'] ?? null) === [], 'State 10b: Failed policy read maps to unavailable (never not_configured)');
auth04_assert(($wsLoadErr['history']['status'] ?? '') === 'unavailable', 'State 10c: Failed history read maps to unavailable (never empty/0)');

// 11. State 11: Publication errors (self-escalation, no_effective_responsible, past date, persistence error)
$errEscalation = ChecadorResponsibilityUiService::mapPublicationError('actor_privilege_expansion');
auth04_assert($errEscalation['http_status'] === 403 && str_contains($errEscalation['message'], 'propias facultades'), 'State 11a: Self-escalation error mapped clearly to 403');
$errNoResp = ChecadorResponsibilityUiService::mapPublicationError('no_effective_responsible:APPROVE:VACATION');
auth04_assert($errNoResp['http_status'] === 422 && str_contains($errNoResp['message'], 'Autorizar incidencias') && str_contains($errNoResp['message'], 'Vacaciones'), 'State 11b: no_effective_responsible translated to human Spanish');
$errPast = ChecadorResponsibilityUiService::mapPublicationError('effective_date_in_past');
auth04_assert($errPast['http_status'] === 422, 'State 11c: Past effective date mapped to 422');
$errUnavailable = ChecadorResponsibilityUiService::mapPublicationError('responsibility_persistence_unavailable');
auth04_assert($errUnavailable['http_status'] === 503, 'State 11d: Persistence unavailable mapped to 503');

// 12. State 12: Version conflict
$svcConflict = auth04_make_service([
    'history' => ['status' => 'OK', 'items' => [['version_id' => 50, 'version' => 2, 'effective_from_utc' => '2026-12-10 12:00:00.000000', 'effective_until_utc' => null, 'status' => 'LATEST']]],
    'publisher' => static fn(): array => ['ok' => false, 'error' => 'version_conflict'],
]);
$previewStale = $svcConflict->buildReviewPreview(auth04_actor(), 1, auth04_valid_rules(), '2026-12-14T13:00', null, 'Actualización', 1, auth04_workplaces());
auth04_assert(($previewStale['can_publish'] ?? true) === false, 'State 12a: Preview detects stale expected_version before publish');
$pubConflict = $svcConflict->publishConfiguration(auth04_actor(), 1, auth04_valid_rules(), '2026-12-14T13:00', null, 'Actualización', 1, 'idem-conflict', auth04_workplaces());
auth04_assert(($pubConflict['ok'] ?? true) === false && ($pubConflict['http_status'] ?? 0) === 409 && ($pubConflict['code'] ?? '') === 'version_conflict', 'State 12b: Version conflict returns HTTP 409 with reloadable code');

// 13. State 13: Successful preview & atomic publication delegation (with local Mexico City -> UTC conversion!)
$capturedPublishArgs = null;
$svcSuccess = auth04_make_service([
    'publisher' => static function (int $wid, array $rules, string $fromUtc, string $idem, string $reason, int $expected, ?string $untilUtc) use (&$capturedPublishArgs): array {
        $capturedPublishArgs = compact('wid', 'rules', 'fromUtc', 'idem', 'reason', 'expected', 'untilUtc');
        return ['ok' => true, 'version_id' => 101, 'version' => 1, 'effective_from_utc' => $fromUtc, 'idempotent' => false];
    },
]);
// Now is 2026-12-14T18:00:00Z = 12:00 local America/Mexico_City (-06:00). Selecting 13:00 local = 19:00:00Z!
$previewOk = $svcSuccess->buildReviewPreview(
    auth04_actor(),
    1,
    auth04_valid_rules(),
    '2026-12-14T13:00',
    '2026-12-31T23:59',
    'Transición de responsabilidades en prueba aislada',
    0,
    auth04_workplaces()
);
auth04_assert(($previewOk['ok'] ?? false) === true && ($previewOk['can_publish'] ?? false) === true, 'State 13a: Valid draft passes server preview');
auth04_assert(($previewOk['effective_from_utc'] ?? '') === '2026-12-14T19:00:00Z', 'State 13b: Local America/Mexico_City converts cleanly to UTC');
auth04_assert(($previewOk['diff']['added'] ?? 0) === 5, 'State 13c: Diff detects 5 new general rules vs legacy model');

$pubOk = $svcSuccess->publishConfiguration(
    auth04_actor(),
    1,
    auth04_valid_rules(),
    '2026-12-14T13:00',
    '2026-12-31T23:59',
    'Transición de responsabilidades en prueba aislada',
    0,
    'idem-isolated-001',
    auth04_workplaces()
);
auth04_assert(($pubOk['ok'] ?? false) === true && ($pubOk['version'] ?? 0) === 1, 'State 13d: Atomic publication succeeds cleanly');
auth04_assert($capturedPublishArgs !== null && $capturedPublishArgs['fromUtc'] === '2026-12-14T19:00:00Z' && $capturedPublishArgs['untilUtc'] === '2027-01-01T05:59:00Z', 'State 13e: Exact UTC timestamps passed to frozen PublicationService');

// 14. Static UI, DOM, Modernize, Modal Scroll, Accessibility, and Zero-Jargon checks
$viewPath = __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/configuration-responsibilities.php';
$cssPath = __DIR__ . '/../public/assets/css/departamento-operativo/2-recursos-humanos/checador-responsibilities.css';
$jsPath = __DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.responsibilities.init.js';
$configViewPath = __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/configuration.php';
$routesPath = __DIR__ . '/../routes/web.php';

$viewHtml = (string) file_get_contents($viewPath);
$cssContent = (string) file_get_contents($cssPath);
$jsContent = (string) file_get_contents($jsPath);
$configViewHtml = (string) file_get_contents($configViewPath);
$routesContent = (string) file_get_contents($routesPath);

// Strip HTML tags & script tags to verify visible text has ZERO internal jargon
$visibleViewText = strip_tags(preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $viewHtml) ?? '');
foreach (['AUTH-04', 'AUTH-02', 'AUTH-03', 'M06', 'M11', 'POSITION_AND_USER', 'op_rh_v2_', 'payload_sha256', 'sha256'] as $forbidden) {
    auth04_assert(!str_contains($visibleViewText, $forbidden), "UI Hygiene: Visible HTML omits forbidden token '{$forbidden}'");
}

// Verify locality name is NOT duplicated inside workspace body (already rendered once in institutional layout header)
auth04_assert(!str_contains($viewHtml, 'id="resp-header-locality-name"') && !str_contains($viewHtml, 'x-text="workplaceName'), 'UI Layout: Station name is not repeated inside workspace body');
// Verify no duplicated summary_message banner and no false zeros on unavailable states
auth04_assert(str_contains($viewHtml, 'actionsKpiValue()') && str_contains($viewHtml, 'historyBadgeLabel()'), 'UI Availability: KPI and history badges avoid false zeros when source is unavailable');
auth04_assert(str_contains($jsContent, "return 'No determinado';") && str_contains($jsContent, "return 'N/D';"), 'UI Availability JS: Uses No determinado / N/D on read failures');
auth04_assert(str_contains($viewHtml, "policies.status === 'permission_denied'") && str_contains($viewHtml, "policies.status === 'ready' || policies.status === 'not_configured'"), 'UI Policies: Distinguishes unavailable and permission_denied from not_configured');

// Verify scrollable modals structure (<form class="modal-content"> inside .modal-dialog-scrollable)
auth04_assert(substr_count($viewHtml, 'modal-dialog modal-dialog-scrollable modal-lg') === 3, 'Modals: All 3 modals use Modernize .modal-dialog-scrollable');
auth04_assert(substr_count($viewHtml, '<form class="modal-content"') === 2, 'Modals: Both interactive form modals use <form class="modal-content"> for fixed footer');
auth04_assert(str_contains($cssContent, '.modal-dialog-scrollable > form.modal-content > .modal-body') && str_contains($cssContent, 'min-height: 0'), 'Modals CSS: Scrollable body flexbox min-height: 0 guaranteed');

// Verify every table disables Portal3 blue row selection
$tableCount = substr_count($viewHtml, '<table ');
$disabledSelectionCount = substr_count($viewHtml, 'data-portal-table-selection="false"');
auth04_assert($tableCount > 0 && $tableCount === $disabledSelectionCount, "Tables: All {$tableCount} tables opt out of saturated blue row selection");

// Verify accessibility landmarks & ARIA
auth04_assert(str_contains($viewHtml, 'role="tablist"') && str_contains($viewHtml, 'role="tabpanel"') && str_contains($viewHtml, 'aria-live="polite"'), 'Accessibility: Tabs and live feedback regions use proper ARIA roles');

// Verify Configuration integration card and routes
auth04_assert(str_contains($configViewHtml, '/departamento-operativo/recursos-humanos/checador/configuracion/responsabilidades'), 'Integration: Configuration view links to Responsabilidades administrativas');
auth04_assert(str_contains($routesContent, "['ChecadorResponsibilityController', 'index']") && str_contains($routesContent, "['ChecadorResponsibilityController', 'publish']"), 'Routes: AUTH-04 routes registered in routes/web.php');

// Verify JS hooks ModuleStationSelector cleanly
auth04_assert(str_contains($jsContent, 'ModuleStationSelector.init') && str_contains($jsContent, 'requestSeq'), 'JS: Reuses institutional ModuleStationSelector with out-of-order response guard');

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
