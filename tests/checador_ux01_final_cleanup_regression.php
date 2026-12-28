<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    $_SESSION = [];
}

$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $label) use (&$passes, &$fails): void {
    if ($condition) {
        $passes++;
        echo "  [OK] {$label}\n";
        return;
    }
    $fails++;
    echo "  [FAIL] {$label}\n";
};

$visibleText = static function (string $html): string {
    $noScript = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', ' ', $html) ?? $html;
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($noScript), ENT_QUOTES, 'UTF-8')) ?? '');
};

$forbiddenPattern = '/\b(SQL|API|M04|M06|M11|AUTH|UTC|Grant|grants|ACTIVE|ASSIGNED|UNKNOWN|PENDING|REVOKED|LEGACY|V2)\b|migraci[oó]n|Modelo heredado|Compatibilidad heredada|corte coordinado|escritor|base compartida/i';

echo "=== CHECADOR UX-01-FINAL-CLEANUP Regression ===\n";

// ---------------------------------------------------------------------------
// 1. Render configuration.php (Directory + Reglas + Permisos/Historial + Lectores)
// ---------------------------------------------------------------------------
$renderConfig = static function (array $overrides = []): string {
    $selectedWorkplaceId = 1;
    $selectedWorkplaceName = 'Interlomas';
    $workplaces = [['id' => 1, 'nombre' => 'Interlomas']];
    $demoMode = false;
    $canConfigurePeriods = true;
    $canReadScheduleHistory = true;
    $canReadResponsibilities = true;
    $canConfigureResponsibilities = true;
    $capabilityGrantAccess = ['can_read' => true, 'can_write' => true];
    $canEditIncidenceAuthorizationRules = true;
    $attendancePolicyWritesEnabled = $overrides['writes_enabled'] ?? false;
    $attendancePolicyEditState = $overrides['edit_state'] ?? 'writer_cut_closed';
    $attendancePolicySchemaStatus = $overrides['schema_status'] ?? ['status' => 'ready', 'missing_columns' => [], 'pending_migrations' => []];
    $m11ConfigurationWritesEnabled = true;
    $temporaryAccessAvailable = true;
    $persistedIncidencePolicy = [
        'status' => 'ready',
        'policy' => [
            'policy_version' => 2,
            'effective_from_local_date' => '2026-12-01',
            'incidence_authorization_rules' => [
                'AUTHORIZED_LATENESS' => false,
                'AUTHORIZED_EARLY_DEPARTURE' => false,
                'VACATION' => true,
                'PERMISSION' => true,
                'DISABILITY' => true,
            ],
        ],
        'next_policy' => null,
    ];
    $deviceLink = [
        'ok' => true,
        'status' => 'ready',
        'can_manage' => true,
        'items' => [
            [
                'device' => ['id' => 11, 'uuid' => 'synthetic-device-11', 'name' => 'Lector Principal', 'persisted_status' => 'ACTIVE'],
                'station' => ['id' => 1, 'name' => 'Interlomas'],
                'link_status' => 'LINKED',
                'biometric_grant_status' => 'AUTHORIZED',
                'active_credential_count' => 1,
                'active_grant_count' => 1,
                'last_linked_at_utc' => '2026-12-15 18:00:00',
                'pending_token_expires_at_utc' => null,
            ],
            [
                'device' => ['id' => 12, 'uuid' => 'synthetic-device-12', 'name' => 'Lector Compartido', 'persisted_status' => 'ACTIVE'],
                'station' => ['id' => 2, 'name' => 'Palo Solo'],
                'link_status' => 'LINKED',
                'biometric_grant_status' => 'AUTHORIZED',
                'active_credential_count' => 1,
                'active_grant_count' => 1,
                'last_linked_at_utc' => '2026-12-15 18:00:00',
                'pending_token_expires_at_utc' => null,
            ],
        ],
    ];
    $configuration = [
        'workplace_kind' => 'station',
        'api_templates' => [
            'status' => 'ready',
            'items' => [[
                'id' => 31, 'clave' => 'SYNTHETIC-ACTIVE', 'version' => 1,
                'scope' => 'STATION', 'id_estacion' => 1, 'es_activo' => 1,
                'segments' => [['ordinal' => 1, 'tipo_segmento' => 'WORK']],
            ]],
        ],
        'permissions' => [
            'policy_read' => true, 'policy_edit' => true, 'schedule_read' => true,
            'v2_schedule_edit' => true, 'station_template_edit' => true,
            'reader_profile_read' => true, 'reader_profile_edit' => true,
            'positions_read' => true, 'positions_edit' => true, 'device_read' => true,
        ],
        'policy' => [
            'status' => 'ready',
            'data' => [
                'status' => 'VERSIONED',
                'current_local_date' => '2026-12-15',
                'timezone_id' => 'America/Mexico_City',
                'policy' => [
                    'id' => 2,
                    'workplace_id' => 1,
                    'policy_version' => 2,
                    'effective_from_local_date' => '2026-12-01',
                    'timezone_id' => 'America/Mexico_City',
                    'retardo_tolerance_minutes' => 10,
                    'incidence_deadline_days' => 5,
                    'possible_absence_threshold_minutes' => 45,
                    'early_entry_allowed_minutes' => 5,
                    'duplicate_punch_window_minutes' => 5,
                    'exit_priority_window_minutes' => 60,
                ],
                'history' => [[
                    'id' => 2,
                    'policy_version' => 2,
                    'effective_from_local_date' => '2026-12-01',
                    'retardo_tolerance_minutes' => 10,
                    'possible_absence_threshold_minutes' => 45,
                    'incidence_deadline_days' => 5,
                    'early_entry_allowed_minutes' => 5,
                    'duplicate_punch_window_minutes' => 5,
                    'exit_priority_window_minutes' => 60,
                ]],
            ],
        ],
        'positions' => ['status' => 'current_catalog', 'items' => [['id' => 6, 'name' => 'Encargado de Estación']]],
        'reader_profiles' => ['status' => 'station_scoped', 'items' => [['id' => 5, 'usuario' => 'Sensor6003', 'shared' => false]]],
        'device_auth' => [
            'status' => 'ready',
            'completeness' => 'UNKNOWN',
            'read_at_utc' => '2026-12-15 18:30:00',
            'items' => [[
                'device' => ['id' => 11, 'name' => 'Lector Principal Interlomas', 'persisted_status' => 'ACTIVE'],
                'physical_station' => ['id' => 1, 'name' => 'Interlomas'],
                'workplace' => ['id' => 1, 'name' => 'Interlomas'],
                'assignment' => ['status' => 'ASSIGNED'],
                'last_communication' => ['last_server_received_at_utc' => '2026-12-15 18:20:00'],
            ]],
        ],
        'audit_history' => [
            'status' => 'ready',
            'items' => [[
                'timestamp_utc' => '2026-12-15 18:00:00',
                'actor_label' => 'María López',
                'module' => 'ATTENDANCE_POLICY',
                'action' => 'POLICY_VERSION_CREATED',
            ]],
            'pagination' => ['current_page' => 1, 'total_pages' => 1, 'total_records' => 1],
        ],
    ];
    // The view formats its local-time label from the controller's attendancePolicy view-model.
    // Keep this fixture aligned with the station policy instead of leaving that input undefined.
    $attendancePolicy = $configuration['policy']['data']['policy'];
    $administrativePinPanel = [
        'ok' => true,
        'state' => 'ready',
        'can_issue' => true,
        'can_revoke' => false,
        'secret_configured' => true,
        'devices' => [],
        'history' => [[
            'issued_at_utc' => '2026-12-15 18:00:00',
            'actor_name' => 'Carlos Ruiz',
            'device_name' => 'Lector Principal Interlomas',
            'expires_at_utc' => '2026-12-15 18:15:00',
            'state' => 'CONSUMED',
            'session_state' => 'ACTIVE',
        ]],
    ];
    if (isset($overrides['api_templates']) && is_array($overrides['api_templates'])) {
        $configuration['api_templates'] = $overrides['api_templates'];
    }
    if (isset($overrides['device_items']) && is_array($overrides['device_items'])) {
        $deviceLink['items'] = $overrides['device_items'];
    }

    ob_start();
    require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/configuration.php';
    return (string) ob_get_clean();
};

$cfgHtml = $renderConfig();
$cfgText = $visibleText($cfgHtml);
$assert(preg_match($forbiddenPattern, $cfgText) === 0, 'configuration.php visible text has ZERO technical jargon, English states, or UTC labels');
$assert(
    str_contains($cfgText, 'Vinculado')
    && str_contains($cfgText, 'Autorizada')
    && str_contains($cfgText, 'Activo')
    && str_contains($cfgText, 'Asignado')
    && str_contains($cfgText, '15/12/2026 · 12:20')
    && str_contains($cfgText, '15/12/2026 · 12:00'),
    'Readers section consolidates vinculación, biometría, estado del dispositivo, asignación y última comunicación en hora local'
);
$assert(str_contains($cfgText, 'Estado de configuración de la estación')
    && str_contains($cfgText, 'No verificable')
    && str_contains($cfgText, 'Capacidades del Encargado de la estación')
    && str_contains($cfgText, 'Enrolamiento de huellas de trabajadores')
    && str_contains($cfgText, 'Procesamiento y última comunicación'),
    'station readiness summarizes only evidence available to the current account and leaves unverified sources explicit');
$readinessStateFor = static function (string $html, string $component): ?string {
    $label = preg_quote(htmlspecialchars($component, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), '~');
    $pattern = '~<tr>\s*<th scope="row" class="fw-semibold">' . $label
        . '</th>\s*<td><span\b[^>]*>([^<]+)</span>~';
    return preg_match($pattern, $html, $matches) === 1 ? trim($matches[1]) : null;
};
$assert($readinessStateFor($cfgHtml, 'Plantillas de turno') === 'Configurado',
    'a fully read active template with segments is reported as configured');
$incompleteTemplateHtml = $renderConfig(['api_templates' => [
    'status' => 'ready',
    'items' => [[
        'id' => 32, 'clave' => 'SYNTHETIC-INCOMPLETE', 'version' => 1,
        'scope' => 'STATION', 'id_estacion' => 1, 'es_activo' => 1,
        'segments' => [],
    ]],
]]);
$inactiveTemplateHtml = $renderConfig(['api_templates' => [
    'status' => 'ready',
    'items' => [[
        'id' => 33, 'clave' => 'SYNTHETIC-INACTIVE', 'version' => 1,
        'scope' => 'STATION', 'id_estacion' => 1, 'es_activo' => 0,
        'segments' => [['ordinal' => 1]],
    ]],
]]);
$incompleteDeviceHtml = $renderConfig(['device_items' => [[
    'device' => ['id' => 14, 'uuid' => '', 'name' => 'Lector incompleto', 'persisted_status' => 'UNKNOWN'],
    'link_status' => 'UNKNOWN', 'biometric_grant_status' => 'UNKNOWN',
    'active_credential_count' => null, 'active_grant_count' => null,
]]]);
$assert($readinessStateFor($incompleteTemplateHtml, 'Plantillas de turno') === 'Inconsistente'
    && $readinessStateFor($inactiveTemplateHtml, 'Plantillas de turno') === 'Pendiente',
    'incomplete and inactive templates are not reported as configured');
$assert($readinessStateFor($incompleteDeviceHtml, 'Registro de dispositivos') === 'Inconsistente'
    && $readinessStateFor($incompleteDeviceHtml, 'Vinculación de dispositivos') === 'No verificable',
    'incomplete device records cannot be reported as configured or linked');
$assert(
    str_contains($cfgHtml, '<details class="card border shadow-sm mb-4" id="m11-devices"')
    && !str_contains($cfgHtml, 'id="m11-station-readers"')
    && !str_contains($cfgText, 'Estación física asignada'),
    'Detailed inventory stays on demand via <details> and redundant "Estación física asignada" block is completely removed'
);
$cfgEditableHtml = $renderConfig(['edit_state' => 'available', 'writes_enabled' => true]);
$assert(
    str_contains($cfgHtml, 'formatTimezone(current?.timezone_id)')
    && str_contains($cfgEditableHtml, 'Hora del centro de México')
    && !str_contains($visibleText($cfgEditableHtml), 'America/Mexico_City'),
    'Timezone displays "Hora del centro de México" instead of raw IANA "America/Mexico_City"'
);
$assert(
    !str_contains($cfgHtml, '<span class="small text-body-secondary">Interlomas</span>')
    && str_contains($cfgHtml, 'Asignado a:'),
    'Readers table omits redundant active station name while keeping station distinction for cross-station assignments'
);
$assert(
    str_contains($cfgText, 'Edición temporalmente bloqueada')
    && str_contains($cfgText, 'Tu perfil tiene permiso de edición'),
    'Reglas de asistencia differentiates granted permission from temporarily blocked operation without technical jargon'
);
$schemaPendingText = $visibleText($renderConfig([
    'edit_state' => 'schema_pending',
    'schema_status' => ['status' => 'schema_pending', 'missing_columns' => ['x'], 'pending_migrations' => ['2026_12_07_000001_add_incidence_authorization_policy_provenance.sql']],
]));
$assert(
    preg_match($forbiddenPattern, $schemaPendingText) === 0
    && !str_contains($schemaPendingText, '2026_12_07'),
    'schema_pending state hides migration filenames and SQL jargon while clearly informing the user'
);
$assert(
    str_contains($cfgText, 'Credenciales anteriores')
    && !str_contains($cfgText, 'Compatibilidad heredada'),
    'Legacy reader credentials tab uses clean Spanish label "Credenciales anteriores"'
);
$assert(
    str_contains($cfgText, 'Nueva versión de reglas')
    && str_contains($cfgText, '15/12/2026 · 12:00')
    && str_contains($cfgText, 'Usado · sesión activa'),
    'Audit history and PIN history render Spanish labels and local station timestamps'
);

// ---------------------------------------------------------------------------
// 2. Render payroll-period-configuration.php
// ---------------------------------------------------------------------------
$saveUrl = '/save';
$historyUrl = '/history';
$csrfToken = 'tok';
$schemaAvailability = 'missing';
$todayLocal = '2026-12-15';
$items = [[
    'locality_id' => 1, 'name' => 'Interlomas', 'cadence' => 'SEMANAL',
    'effective_from' => '2026-12-03', 'effective_to_exclusive' => '',
    'next_compatible_date' => '2026-12-17', 'revision_no' => 1,
    'status' => 'legacy_compatibility', 'source' => 'legacy_compatibility',
]];
ob_start();
require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/payroll-period-configuration.php';
$periodHtml = (string) ob_get_clean();
$periodText = $visibleText($periodHtml);
$assert(preg_match($forbiddenPattern, $periodText) === 0, 'payroll-period-configuration.php visible text has ZERO technical jargon');
$assert(
    str_contains($periodHtml, 'data-period-config-open')
    && str_contains($periodHtml, 'data-period-history-open')
    && str_contains($periodHtml, 'dropdown-menu'),
    'payroll-period-configuration.php uses compact dropdown actions preserving all modal hooks'
);

// ---------------------------------------------------------------------------
// 3. Render configuration-capabilities.php + checador-capability-grants-panel.php
// ---------------------------------------------------------------------------
$actorAccess = ['can_read' => true, 'can_write' => true];
$principalType = null;
$principalId = null;
$directory = [
    'ok' => true,
    'positions' => [['id' => 6, 'name' => 'Encargado de Estación']],
    'users' => [['id' => 42, 'name' => 'Ana Torres', 'position_name' => 'Encargado de Estación']],
    'history' => [
        'status' => 'ready',
        'items' => [[
            'created_at_utc' => '2026-12-15 18:00:00',
            'actor_name' => 'Director Prueba',
            'principal_type' => 'USER',
            'principal_id' => 42,
            'permission_key' => 'checador.incidencias.crear',
            'action' => 'ALLOW',
            'reason' => 'Alta operativa',
        ]],
    ],
];
ob_start();
require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/configuration-capabilities.php';
$capDirHtml = (string) ob_get_clean();
$capDirText = $visibleText($capDirHtml);
$assert(preg_match($forbiddenPattern, $capDirText) === 0, 'configuration-capabilities.php visible text has ZERO technical jargon or UTC');
$assert(
    !str_contains($capDirText, '(ID 42)')
    && str_contains($capDirText, 'Usuario: Ana Torres')
    && str_contains($capDirText, 'Crear incidencias')
    && str_contains($capDirText, 'Permitido')
    && str_contains($capDirText, '15/12/2026 · 12:00'),
    'Capabilities directory hides raw IDs and renders local timestamps, principal names, and Spanish capability/action labels'
);

$capabilitiesPanel = [
    'visible' => true,
    'principal_type' => 'USER',
    'principal_id' => 42,
    'can_write' => true,
    'items' => [[
        'key' => 'checador.incidencias.crear',
        'label' => 'Crear incidencias',
        'description' => 'Registrar nuevas incidencias',
        'applicable' => true,
        'auth_capability' => true,
        'auth_can_write' => true,
        'direct_exists' => true,
        'expected_state' => 's1',
        'position_state' => 'Permitido',
        'individual_state' => 'Sin decisión',
        'effective_state' => 'Permitido',
        'effective_source' => 'Puesto',
    ]],
    'history' => [
        'status' => 'ready',
        'items' => [[
            'created_at_utc' => '2026-12-15 18:00:00',
            'actor_name' => 'Director Prueba',
            'permission_key' => 'checador.incidencias.crear',
            'action' => 'GRANT',
            'reason' => 'Asignación vigente',
        ]],
    ],
];
$capabilitiesCsrfToken = 'tok';
ob_start();
require __DIR__ . '/../app/Views/sistemas/partials/checador-capability-grants-panel.php';
$capPanelHtml = (string) ob_get_clean();
$capPanelText = $visibleText($capPanelHtml);
$assert(preg_match($forbiddenPattern, $capPanelText) === 0, 'checador-capability-grants-panel.php visible text has ZERO technical jargon, grants, or UTC');
$assert(
    str_contains($capPanelText, 'Edición habilitada')
    && str_contains($capPanelText, '15/12/2026 · 12:00')
    && str_contains($capPanelText, 'Permitido'),
    'Capabilities panel renders clean Spanish badge, local history timestamps, and translated actions'
);

// ---------------------------------------------------------------------------
// 4. Render configuration-responsibilities.php & check JS files
// ---------------------------------------------------------------------------
$initialPayload = ['ok' => true, 'state' => 'legacy_model'];
ob_start();
require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/configuration-responsibilities.php';
$respHtml = (string) ob_get_clean();
$respText = $visibleText($respHtml);
$assert(preg_match($forbiddenPattern, $respText) === 0, 'configuration-responsibilities.php visible text has ZERO technical jargon or "Modelo heredado"');
$respJs = file_get_contents(__DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.responsibilities.init.js') ?: '';
$assert(
    str_contains($respHtml, '<details class="mt-3 border rounded-3 bg-body-tertiary')
    && str_contains($respHtml, 'cleanDisplayText(')
    && !str_contains($respHtml, 'x-if="workspaceState === \'legacy_model\'"')
    && str_contains($respJs, 'Modelo administrativo heredado')
    && str_contains($respJs, 'No aplica')
    && str_contains($respJs, 'Sin personalización'),
    'Responsibilities removes redundant legacy alert & repeated KPI text and sanitizes Modelo administrativo heredado / No aplica (modelo heredado)'
);

$policyJs = file_get_contents(__DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.attendance-policy.init.js') ?: '';
$linkJs = file_get_contents(__DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.m11-device-link.init.js') ?: '';
$posJs = file_get_contents(__DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.m11-positions.init.js') ?: '';
$periodJs = file_get_contents(__DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.period-configuration.init.js') ?: '';
$schedJs = file_get_contents(__DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.schedule-history.templates.init.js') ?: '';
$layoutSrc = file_get_contents(__DIR__ . '/../app/Views/layouts/departamento-operativo.php') ?: '';

$assert(
    !str_contains($policyJs, '(API:')
    && str_contains($policyJs, 'Hora del centro de México')
    && !str_contains($posJs, 'Referencia:')
    && !str_contains($linkJs, 'La base compartida')
    && str_contains($linkJs, 'formatLocalDateTime(')
    && str_contains($respJs, 'cleanDisplayText:')
    && !str_contains($periodJs, 'frontera compatible')
    && str_contains($schedJs, 'cleanTemplateName('),
    'Configuration JS initializers remove technical jargon, format timezones/timestamps locally, and strip Legacy prefixes'
);
$assert(
    str_contains($layoutSrc, "'Configuración de Checador' => 'Configuración del Checador'")
    && str_contains($layoutSrc, "'Vigencias de horarios' => 'Horarios y turnos'"),
    'Layout presentation normalizes "Configuración de Checador" -> "Configuración del Checador" and "Vigencias de horarios" -> "Horarios y turnos"'
);

// ---------------------------------------------------------------------------
// 5. Render schedule-history.php (Section 2: Horarios y turnos)
// ---------------------------------------------------------------------------
$templateCatalogStatus = 'received';
$canManageStationTemplates = true;
$templateWritesEnabled = true;
$selectedWorkplaceId = 1;
$selectedWorkplaceName = 'Interlomas';
$scheduleTemplates = [[
    'clave' => 'T_LEG_1', 'version' => 1, 'nombre' => 'Legacy Interlomas Matutino 06:00-14:00',
    'es_activo' => 1, 'scope' => 'STATION', 'id_estacion' => 1, 'tipo_turno' => 'REGULAR',
    'edit_fields' => ['start' => '06:00', 'end' => '14:00'],
    'segmentos' => [['ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '06:00:00', 'hora_fin_local' => '14:00:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0]],
]];
$globalScheduleTemplates = [[
    'clave' => 'G_LEG_1', 'version' => 1, 'nombre' => 'Legacy Interlomas - Vespertino',
    'es_activo' => 1, 'station_customization' => null, 'customize_fields' => [], 'segmentos' => [],
]];
ob_start();
require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/schedule-history.php';
$schedHtml = (string) ob_get_clean();
$schedText = $visibleText($schedHtml);
$assert(
    preg_match($forbiddenPattern, $schedText) === 0
    && !str_contains($schedText, 'Legacy Interlomas')
    && str_contains($schedText, 'Matutino')
    && str_contains($schedText, 'Vespertino')
    && str_contains($schedHtml, 'modal-dialog-scrollable')
    && !str_contains($schedHtml, 'bg-light'),
    'schedule-history.php strips "Legacy Interlomas" prefix in presentation while preserving clean turn names and scrollable dark-safe modals'
);

echo "\nSummary: {$passes} passed, {$fails} failed.\n";
exit($fails === 0 ? 0 : 1);
