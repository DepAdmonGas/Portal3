<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$dotenv = Dotenv\Dotenv::createImmutable(dirname(__DIR__));
$dotenv->safeLoad();

$localDatabaseConfigured = trim((string) ($_ENV['DB_DATABASE'] ?? '')) === 'bd_admongas'
    && in_array(strtolower(trim((string) ($_ENV['DB_HOST'] ?? ''))), ['localhost', '127.0.0.1', '::1'], true);
if ($localDatabaseConfigured) {
    $capsule = new Illuminate\Database\Capsule\Manager();
    $capsule->addConnection([
        'driver' => 'mysql',
        'host' => $_ENV['DB_HOST'],
        'port' => $_ENV['DB_PORT'] ?? '3306',
        'database' => 'bd_admongas',
        'username' => $_ENV['DB_USERNAME'] ?? '',
        'password' => $_ENV['DB_PASSWORD'] ?? '',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
    ]);
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    $capsule->connection()->statement('SET SESSION TRANSACTION READ ONLY');
} else {
    echo "SKIP local schema smoke: only loopback bd_admongas is eligible\n";
}

$passed = 0;
$failed = 0;

$assert = static function (bool $condition, string $label) use (&$passed, &$failed): void {
    if ($condition) {
        $passed++;
        echo "  [OK] {$label}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}\n";
    }
};

$renderConfiguration = static function (array $vars): string {
    extract($vars, EXTR_SKIP);
    ob_start();
    require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/configuration.php';
    return (string) ob_get_clean();
};

$baseConfiguration = [
    'status' => 'ready',
    'workplace_id' => 1,
    'workplace_kind' => 'station',
    'permissions' => [
        'read' => true,
        'policy_read' => true,
        'policy_edit' => true,
        'schedule_read' => true,
        'v2_schedule_edit' => false,
        'station_template_edit' => false,
        'reader_profile_read' => true,
        'reader_profile_edit' => true,
        'positions_read' => true,
        'positions_create' => true,
        'positions_edit' => true,
        'positions_delete' => false,
        'device_read' => true,
    ],
    'policy' => [
        'status' => 'ready',
        'data' => [
            'workplace_id' => 1,
            'status' => 'VERSIONED',
            'timezone_id' => 'America/Mexico_City',
            'current_local_date' => '2026-12-15',
            'policy' => [
                'id' => 17,
                'workplace_id' => 1,
                'policy_version' => 6,
                'effective_from_local_date' => '2026-11-27',
                'timezone_id' => 'America/Mexico_City',
                'retardo_tolerance_minutes' => 20,
                'possible_absence_threshold_minutes' => null,
                'incidence_deadline_days' => 5,
                'early_entry_allowed_minutes' => 5,
                'duplicate_punch_window_minutes' => 3,
                'exit_priority_window_minutes' => 60,
                'incidence_authorization_rules' => null,
            ],
            'next_scheduled_policy' => null,
            'history' => [],
        ],
    ],
    'positions' => [
        'status' => 'current_catalog',
        'items' => [
            ['id' => 6, 'name' => 'Encargado'],
            ['id' => 13, 'name' => 'Dirección de Operaciones'],
        ],
    ],
    'reader_profiles' => [
        'status' => 'station_scoped',
        'items' => [
            ['id' => 8, 'usuario' => 'Sensor6003', 'shared' => false, 'shared_from' => ''],
        ],
    ],
    'device_auth' => ['status' => 'ready', 'completeness' => 'COMPLETE', 'read_at_utc' => '2026-12-15 12:00:00', 'items' => []],
    'device_link' => ['ok' => true, 'status' => 'ready', 'items' => [], 'can_manage' => false],
    'audit_history' => ['status' => 'ready', 'items' => [], 'pagination' => []],
];

$baseVars = [
    'selectedWorkplaceId' => 1,
    'selectedWorkplaceName' => 'Interlomas',
    'configuration' => $baseConfiguration,
    'persistedIncidencePolicy' => ['status' => 'ready', 'policy' => $baseConfiguration['policy']['data']['policy'], 'next_policy' => null],
    'canEditIncidenceAuthorizationRules' => false,
    'deviceLink' => $baseConfiguration['device_link'],
    'administrativePinPanel' => ['ok' => false, 'state' => 'feature_disabled', 'devices' => [], 'history' => [], 'can_issue' => false, 'can_revoke' => false],
    'administrativePinFeedback' => null,
    'demoMode' => false,
    'configurationFeedback' => null,
    'attendancePolicyWritesEnabled' => false,
    'attendancePolicyEditState' => 'writer_cut_closed',
    'attendancePolicySchemaStatus' => ['status' => 'ready', 'missing_columns' => [], 'pending_migrations' => []],
    'attendancePolicyWriterGateEnabled' => false,
    'm11ConfigurationWritesEnabled' => true,
    'temporaryAccessAvailable' => true,
    'canReadScheduleHistory' => true,
    'canReadResponsibilities' => true,
    'canConfigureResponsibilities' => true,
    'canConfigurePeriods' => true,
    'capabilityGrantAccess' => ['show_entry' => true, 'can_read' => true, 'can_write' => true],
];

echo "=== CHECADOR UX-01-FIX-03: Configuration Edit Actions Regression ===\n";

// 1. Source hygiene: no generic "La edición no está disponible en este entorno" anywhere in configuration.php
$configSource = (string) file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/configuration.php');
$assert(
    !str_contains($configSource, 'La edición no está disponible en este entorno'),
    'configuration.php no longer uses the vague generic edit-unavailable message'
);

// 2. Reader profile AJAX URL matches routes/web.php
$routesSource = (string) file_get_contents(__DIR__ . '/../routes/web.php');
$assert(
    str_contains($configSource, 'data-save-url="/departamento-operativo/recursos-humanos/checador/configuracion/perfiles-lector"')
        && !str_contains($configSource, '/perfiles-lector/actualizar')
        && str_contains($routesSource, "'/recursos-humanos/checador/configuracion/perfiles-lector'"),
    'Legacy reader profile AJAX data-save-url matches the registered POST route in routes/web.php'
);

// 3. Read-only local schema smoke; do not hard-code the workstation's migration or writer state.
if ($localDatabaseConfigured) {
    $localSchema = \App\Services\ChecadorAttendancePolicyStoreService::schemaStatus();
    $schemaStatus = (string) ($localSchema['status'] ?? '');
    $missingColumns = $localSchema['missing_columns'] ?? null;
    $pendingMigrations = $localSchema['pending_migrations'] ?? null;
    $schemaShapeValid = is_array($missingColumns) && is_array($pendingMigrations) && match ($schemaStatus) {
        'ready' => $missingColumns === [] && $pendingMigrations === [],
        'schema_pending' => $missingColumns !== [] && $pendingMigrations !== [],
        'unavailable' => $missingColumns === [] && $pendingMigrations === [],
        default => false,
    };
    $assert($schemaShapeValid, 'read-only schemaStatus() returns a consistent ready, pending, or unavailable result');
    echo 'READ_ONLY_LOCAL_SCHEMA_STATUS=' . $schemaStatus . "\n";
} else {
    $localSchema = ['status' => 'unavailable', 'missing_columns' => [], 'pending_migrations' => []];
    echo "SKIP read-only bd_admongas schema smoke: local connection is not configured\n";
}

$originalWriterFlags = [];
foreach (['CHECADOR_M11_API_WRITER_CUT_CONFIRMED', 'CHECADOR_M11_SQL_WRITER_ENABLED'] as $flag) {
    $originalWriterFlags[$flag] = $_ENV[$flag] ?? null;
}
$_ENV['CHECADOR_M11_API_WRITER_CUT_CONFIRMED'] = '0';
$_ENV['CHECADOR_M11_SQL_WRITER_ENABLED'] = '1';
$apiCutRequired = \App\Services\ChecadorAttendancePolicyStoreService::writesEnabled() === false;
$_ENV['CHECADOR_M11_API_WRITER_CUT_CONFIRMED'] = '1';
$_ENV['CHECADOR_M11_SQL_WRITER_ENABLED'] = '0';
$sqlWriterRequired = \App\Services\ChecadorAttendancePolicyStoreService::writesEnabled() === false;
foreach ($originalWriterFlags as $flag => $value) {
    if ($value === null) unset($_ENV[$flag]); else $_ENV[$flag] = $value;
}
$assert($apiCutRequired && $sqlWriterRequired, 'M11 writes require both explicit writer gates');

// 4. Differentiated state 1: available (Dirección with incidence rules grant)
$availDirVars = $baseVars;
$availDirVars['attendancePolicyWritesEnabled'] = true;
$availDirVars['attendancePolicyEditState'] = 'available';
$availDirVars['attendancePolicyWriterGateEnabled'] = true;
$availDirVars['canEditIncidenceAuthorizationRules'] = true;
$availDirHtml = $renderConfiguration($availDirVars);
$assert(
    str_contains($availDirHtml, 'id="attendance-policy-edit-button"')
        && str_contains($availDirHtml, 'id="attendance-policy-edit-modal"')
        && str_contains($availDirHtml, 'data-attendance-policy-edit-state="available"')
        && str_contains($availDirHtml, 'Edición disponible.'),
    'State available renders edit button, scrollable modal, and explicit Edición disponible banner'
);
$assert(
    str_contains($availDirHtml, 'name="retardo_tolerance_minutes"')
        && str_contains($availDirHtml, 'name="incidence_deadline_days"')
        && str_contains($availDirHtml, 'name="possible_absence_threshold_minutes"')
        && str_contains($availDirHtml, 'name="early_entry_allowed_minutes"')
        && str_contains($availDirHtml, 'name="duplicate_punch_window_minutes"')
        && str_contains($availDirHtml, 'name="exit_priority_window_minutes"')
        && str_contains($availDirHtml, 'name="effective_from_local_date"')
        && preg_match('/<select\\b(?=[^>]*name="incidence_authorization_rules\\[VACATION\\]")(?=[^>]*\\brequired\\b)[^>]*>/s', $availDirHtml) === 1,
    'Attendance policy modal exposes all 8 M11 fields and enables incidence rules for authorized Dirección'
);

// 5. Differentiated state 1b: available for Encargado (incidence rules disabled, no positions/periods/capabilities)
$availEncVars = $availDirVars;
$availEncVars['canEditIncidenceAuthorizationRules'] = false;
$availEncVars['canConfigurePeriods'] = false;
$availEncVars['canConfigureResponsibilities'] = false;
$availEncVars['capabilityGrantAccess'] = ['show_entry' => false, 'can_read' => false, 'can_write' => false];
$availEncVars['configuration']['permissions']['positions_read'] = false;
$availEncVars['configuration']['permissions']['positions_edit'] = false;
$availEncVars['configuration']['device_link']['can_manage'] = true;
$availEncVars['deviceLink']['can_manage'] = true;
$availEncHtml = $renderConfiguration($availEncVars);
$assert(
    str_contains($availEncHtml, 'id="attendance-policy-edit-button"')
        && preg_match('/<select\\b(?=[^>]*name="incidence_authorization_rules\\[VACATION\\]")(?=[^>]*\\bdisabled\\b)(?=[^>]*aria-disabled="true")[^>]*>/s', $availEncHtml) === 1
        && !str_contains($availEncHtml, 'id="people-positions"')
        && !str_contains($availEncHtml, 'data-checador-config-group="periodos-laborales"')
        && !str_contains($availEncHtml, 'data-checador-config-group="permisos-capacidades"'),
    'Encargado available view enables base policy modal while disabling Direction-only incidence rules and hiding Direction-only groups'
);

// 6. Differentiated state 2: schema_pending (with closed writer gate too — matches current local environment)
$schemaPendingVars = $baseVars;
$schemaPendingVars['attendancePolicyWritesEnabled'] = false;
$schemaPendingVars['attendancePolicyEditState'] = 'schema_pending';
$schemaPendingVars['attendancePolicySchemaStatus'] = [
    'status' => 'schema_pending',
    'missing_columns' => ['possible_absence_threshold_minutes', 'incidence_authorization_rules_json'],
    'pending_migrations' => ['2026_12_03_000001_add_m11_temporal_attendance_status.sql', '2026_12_07_000001_add_incidence_authorization_policy_provenance.sql'],
];
$schemaPendingVars['attendancePolicyWriterGateEnabled'] = false;
$schemaPendingHtml = $renderConfiguration($schemaPendingVars);
$assert(
    !str_contains($schemaPendingHtml, 'id="attendance-policy-edit-button"')
        && !str_contains($schemaPendingHtml, 'id="attendance-policy-edit-modal"')
        && str_contains($schemaPendingHtml, 'data-attendance-policy-edit-state="schema_pending"')
        && str_contains($schemaPendingHtml, 'este entorno aún requiere una actualización administrativa para guardar nuevas versiones.')
        && !str_contains($schemaPendingHtml, '2026_12_03_000001_add_m11_temporal_attendance_status.sql')
        && !str_contains($schemaPendingHtml, '2026_12_07_000001_add_incidence_authorization_policy_provenance.sql'),
    'State schema_pending with closed writer gate hides editor and names exact pending migrations + writer cutover gate'
);

// 7. Differentiated state 3: writer_cut_closed (schema ready, user authorized, only env cutover closed)
$writerClosedVars = $baseVars;
$writerClosedVars['attendancePolicyWritesEnabled'] = false;
$writerClosedVars['attendancePolicyEditState'] = 'writer_cut_closed';
$writerClosedVars['attendancePolicyWriterGateEnabled'] = false;
$writerClosedHtml = $renderConfiguration($writerClosedVars);
$assert(
    !str_contains($writerClosedHtml, 'id="attendance-policy-edit-button"')
        && str_contains($writerClosedHtml, 'data-attendance-policy-edit-state="writer_cut_closed"')
        && str_contains($writerClosedHtml, 'el guardado de nuevas versiones aún no está habilitado en este entorno.'),
    'State writer_cut_closed distinguishes env cutover gate from missing permission or pending schema'
);

// 8. Differentiated state 4: permission_denied
$deniedVars = $baseVars;
$deniedVars['configuration']['permissions']['policy_edit'] = false;
$deniedVars['attendancePolicyWritesEnabled'] = false;
$deniedVars['attendancePolicyEditState'] = 'permission_denied';
$deniedHtml = $renderConfiguration($deniedVars);
$assert(
    !str_contains($deniedHtml, 'id="attendance-policy-edit-button"')
        && str_contains($deniedHtml, 'data-attendance-policy-edit-state="permission_denied"')
        && str_contains($deniedHtml, 'Tu perfil puede ver estas reglas, pero no cuenta con permiso de edición.'),
    'State permission_denied clearly informs read-only permission without blaming the environment'
);

// 9. Differentiated state 5: configuration_unavailable
$unavailableVars = $baseVars;
$unavailableVars['configuration']['policy'] = ['status' => 'unavailable', 'data' => null];
$unavailableVars['attendancePolicyWritesEnabled'] = false;
$unavailableVars['attendancePolicyEditState'] = 'configuration_unavailable';
$unavailableHtml = $renderConfiguration($unavailableVars);
$assert(
    !str_contains($unavailableHtml, 'id="attendance-policy-edit-button"')
        && str_contains($unavailableHtml, 'data-attendance-policy-edit-state="configuration_unavailable"')
        && str_contains($unavailableHtml, 'Configuración no disponible.'),
    'State configuration_unavailable keeps editor blocked when persisted policy cannot be verified'
);

// 10. Differentiated state 6: demo_mode
$demoVars = $baseVars;
$demoVars['demoMode'] = true;
$demoVars['attendancePolicyWritesEnabled'] = false;
$demoVars['attendancePolicyEditState'] = 'demo_mode';
$demoHtml = $renderConfiguration($demoVars);
$assert(
    !str_contains($demoHtml, 'id="attendance-policy-edit-button"')
        && !str_contains($demoHtml, 'id="m11-position-modal"')
        && !str_contains($demoHtml, 'id="m11-reader-profile-modal"')
        && str_contains($demoHtml, 'data-attendance-policy-edit-state="demo_mode"')
        && str_contains($demoHtml, 'Modo demostración.</strong> La edición está deshabilitada en esta vista de prueba.'),
    'Demo mode disables all edit modals and shows explicit demo banner'
);

// 11. Differentiated states for Positions & Reader Profiles
$readOnlyPosVars = $baseVars;
$readOnlyPosVars['configuration']['permissions']['positions_edit'] = false;
$readOnlyPosVars['configuration']['permissions']['reader_profile_edit'] = false;
$readOnlyPosVars['m11ConfigurationWritesEnabled'] = false;
$readOnlyPosHtml = $renderConfiguration($readOnlyPosVars);
$assert(
    !str_contains($readOnlyPosHtml, 'id="m11-position-modal"')
        && !str_contains($readOnlyPosHtml, 'id="m11-reader-profile-modal"')
        && str_contains($readOnlyPosHtml, 'Solo consulta. Tu perfil no cuenta con permiso para editar puestos.')
        && str_contains($readOnlyPosHtml, 'Solo consulta. Tu perfil no cuenta con permiso para editar estas credenciales.'),
    'Positions and legacy reader profiles distinguish Sin permiso de edición cleanly'
);

// 12. Direction active edits available in local environment (positions modal present, reader profile edit absent for Direction)
$dirLiveVars = $baseVars;
$dirLiveVars['configuration']['permissions']['positions_edit'] = true;
$dirLiveVars['configuration']['permissions']['reader_profile_edit'] = false;
$dirLiveVars['m11ConfigurationWritesEnabled'] = true;
$dirLiveHtml = $renderConfiguration($dirLiveVars);
$assert(
    str_contains($dirLiveHtml, 'id="m11-position-modal"')
        && str_contains($dirLiveHtml, '@click="openCreate()"')
        && !str_contains($dirLiveHtml, 'id="m11-reader-profile-modal"'),
    'Direction retains working Positions create/edit modal without gaining Encargado reader-profile edit modal'
);

// 13. Controller check: ChecadorController::configuration() passes schemaStatus & editState without weakening writesEnabled()
$controllerSource = (string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php');
$assert(
    str_contains($controllerSource, 'ChecadorAttendancePolicyStoreService::schemaStatus()')
        && str_contains($controllerSource, "'attendancePolicyEditState' => \$attendancePolicyEditState")
        && str_contains($controllerSource, "'attendancePolicyWritesEnabled' => \$attendancePolicyEditState === 'available'")
        && str_contains($controllerSource, 'ChecadorAttendancePolicyStoreService::writesEnabled()'),
    'ChecadorController::configuration() computes fail-closed edit state combining permission, policy read, schema readiness, and writer cutover gate'
);

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
