<?php

declare(strict_types=1);

$config = is_array($configuration ?? null) ? $configuration : [];
$permissions = is_array($config['permissions'] ?? null) ? $config['permissions'] : [];
$policy = is_array($config['policy'] ?? null) ? $config['policy'] : [];
$policyData = is_array($policy['data'] ?? null) ? $policy['data'] : [];
$policyRecord = is_array($policyData['policy'] ?? null) ? $policyData['policy'] : [];
$attendancePolicyState = [
    'status' => ($policy['status'] ?? '') === 'ready'
        ? (string) ($policyData['status'] ?? 'unavailable')
        : (string) ($policy['status'] ?? 'unavailable'),
    'data' => $policyData,
];
$attendancePolicy = $policyData;
$activeAttendancePolicy = $policyRecord;
$persistedIncidencePolicyData = is_array($persistedIncidencePolicy ?? null) ? $persistedIncidencePolicy : ['status' => 'unavailable', 'policy' => null];
$latestPersistedIncidencePolicy = is_array($persistedIncidencePolicyData['latest_policy'] ?? null)
    ? $persistedIncidencePolicyData['latest_policy']
    : (is_array($persistedIncidencePolicyData['next_policy'] ?? null)
        ? $persistedIncidencePolicyData['next_policy']
        : (is_array($persistedIncidencePolicyData['policy'] ?? null) ? $persistedIncidencePolicyData['policy'] : []));
$persistedIncidenceRules = is_array($persistedIncidencePolicyData['policy']['incidence_authorization_rules'] ?? null)
    ? $persistedIncidencePolicyData['policy']['incidence_authorization_rules'] : null;
$latestPersistedIncidenceRules = is_array($latestPersistedIncidencePolicy['incidence_authorization_rules'] ?? null)
    ? $latestPersistedIncidencePolicy['incidence_authorization_rules'] : [];
$nextPersistedIncidencePolicy = is_array($persistedIncidencePolicyData['next_policy'] ?? null)
    ? $persistedIncidencePolicyData['next_policy'] : null;
$nextPersistedIncidenceRules = is_array($nextPersistedIncidencePolicy['incidence_authorization_rules'] ?? null)
    ? $nextPersistedIncidencePolicy['incidence_authorization_rules'] : null;
$requiredIncidenceRuleTypes = [
    'AUTHORIZED_LATENESS', 'AUTHORIZED_EARLY_DEPARTURE', 'VACATION', 'PERMISSION', 'DISABILITY',
];
$missingIncidenceRuleTypes = [];
foreach ($requiredIncidenceRuleTypes as $ruleType) {
    if (!array_key_exists($ruleType, $latestPersistedIncidenceRules) || !is_bool($latestPersistedIncidenceRules[$ruleType])) {
        $missingIncidenceRuleTypes[] = $ruleType;
    }
}
$latestPolicyThreshold = $latestPersistedIncidencePolicy['possible_absence_threshold_minutes'] ?? null;
$policyRuleSetupState = ($persistedIncidencePolicyData['status'] ?? '') === 'unavailable'
    ? 'unavailable'
    : ($latestPersistedIncidencePolicy === []
        ? 'first_policy'
        : (($missingIncidenceRuleTypes !== [] || $latestPolicyThreshold === null) ? 'incomplete' : 'complete'));
$incidenceRulesEditorValues = $latestPersistedIncidenceRules;
$latestAttendancePolicy = [];
$attendancePolicyFormDefaults = [
    'retardo_tolerance_minutes' => isset($policyRecord['retardo_tolerance_minutes']) ? (string) $policyRecord['retardo_tolerance_minutes'] : '',
    'incidence_deadline_days' => isset($policyRecord['incidence_deadline_days']) ? (string) $policyRecord['incidence_deadline_days'] : '',
    'possible_absence_threshold_minutes' => isset($policyRecord['possible_absence_threshold_minutes'])
        ? (string) $policyRecord['possible_absence_threshold_minutes'] : '',
];
$attendancePolicyFeedback = is_array($configurationFeedback ?? null) ? $configurationFeedback : null;
$policyHistoryComplete = false;
$canReadAttendancePolicy = !empty($permissions['policy_read']);
$canEditAttendancePolicy = !empty($permissions['policy_edit']);
$attendancePolicyPostEnabled = !empty($attendancePolicyWritesEnabled);
$policySchemaStatus = is_array($attendancePolicySchemaStatus ?? null) ? $attendancePolicySchemaStatus : [];
$policyPendingMigrations = is_array($policySchemaStatus['pending_migrations'] ?? null)
    ? array_values(array_filter(array_map('strval', $policySchemaStatus['pending_migrations'])))
    : [];
$policyWriterGateOpen = isset($attendancePolicyWriterGateEnabled)
    ? (bool) $attendancePolicyWriterGateEnabled
    : $attendancePolicyPostEnabled;
$policyStateCode = (string) ($attendancePolicyState['status'] ?? 'unavailable');
$resolvedPolicyEditState = is_string($attendancePolicyEditState ?? null) && $attendancePolicyEditState !== ''
    ? $attendancePolicyEditState
    : match (true) {
        ($demoMode ?? false) === true => 'demo_mode',
        ($config['workplace_kind'] ?? '') === 'department' && ($policy['status'] ?? '') === 'not_applicable' => 'not_applicable',
        !$canEditAttendancePolicy => 'permission_denied',
        !in_array($policyStateCode, ['VERSIONED', 'LEGACY_UNVERSIONED'], true) => 'configuration_unavailable',
        ($policySchemaStatus['status'] ?? '') === 'schema_pending' => 'schema_pending',
        ($policySchemaStatus['status'] ?? '') === 'unavailable' => 'schema_unavailable',
        !$attendancePolicyPostEnabled => 'writer_cut_closed',
        default => 'available',
    };
$canInitializeAttendancePolicy = !empty($canInitializeAttendancePolicy);
$policyCanRenderEditor = $canInitializeAttendancePolicy || ($resolvedPolicyEditState === 'available'
    && $canEditAttendancePolicy
    && $attendancePolicyPostEnabled
    && ($demoMode ?? false) !== true);
$canEditIncidenceAuthorizationRules = $canInitializeAttendancePolicy || !empty($canEditIncidenceAuthorizationRules);
$policyEditorTitle = $canInitializeAttendancePolicy ? 'Inicializar configuración' : 'Editar configuración';
$canReadReaderProfiles = !empty($permissions['reader_profile_read']);
$canEditReaderProfiles = !empty($permissions['reader_profile_edit']);
$canReadPositionCatalog = !empty($permissions['positions_read']);
$canEditPositionCatalog = !empty($permissions['positions_edit']);
$m11ConfigurationPostEnabled = !empty($m11ConfigurationWritesEnabled);
$canReadAdministrativeDevices = !empty($permissions['device_read']);
$systemsTechnicalMode = ($systemsTechnicalMode ?? false) === true;
$canReadAdministrativePin = !empty($canReadAdministrativePin);
$m11ConfigurationFeedback = is_array($configurationFeedback ?? null) ? $configurationFeedback : null;
$administrativeDevicesDataUrl = '';
$effectivePermissionRead = [
    'status' => $selectedWorkplaceId === null ? 'permission_denied' : ($permissions !== [] ? 'ready' : 'unavailable'),
    'user' => ['name' => 'Usuario autenticado'],
    'scope' => ['workplace_name' => (string) ($selectedWorkplaceName ?? '')],
    'items' => [],
];
$effectivePermissionLabels = [
    'policy_read' => ['Reglas de asistencia', 'Consultar'], 'policy_edit' => ['Reglas de asistencia', 'Editar vigencias'],
    'schedule_read' => ['Programación de horarios', 'Consultar'], 'v2_schedule_edit' => ['Programación de horarios', 'Editar asignaciones'],
    'station_template_edit' => ['Plantillas de estación', 'Crear versiones'], 'reader_profile_read' => ['Perfil del lector', 'Consultar'],
    'reader_profile_edit' => ['Perfil del lector', 'Editar'], 'positions_read' => ['Puestos', 'Consultar'],
    'positions_create' => ['Puestos', 'Agregar'], 'positions_edit' => ['Puestos', 'Editar'],
    'positions_delete' => ['Puestos', 'Eliminar'], 'device_read' => ['Dispositivos', 'Consultar'],
];
if (!empty($permissions['policy_initialize'])) {
    $effectivePermissionLabels['policy_initialize'] = ['Reglas de asistencia', 'Inicializar primera vigencia'];
}
foreach ($effectivePermissionLabels as $permissionKey => [$moduleLabel, $actionLabel]) {
    $effectivePermissionRead['items'][] = [
        'module' => $moduleLabel, 'action' => $actionLabel,
        'scope' => (string) ($selectedWorkplaceName ?? 'Localidad seleccionada'),
        'allowed' => !empty($permissions[$permissionKey]),
    ];
}
$m11AuditRead = is_array($config['audit_history'] ?? null)
    ? $config['audit_history']
    : ['status' => 'unavailable', 'items' => [], 'pagination' => []];
$canReadConfigurationAudit = ($m11AuditRead['status'] ?? '') === 'ready';
$readersInitialTab = $canReadAdministrativeDevices
    ? 'devices'
    : ($canReadReaderProfiles ? 'legacy' : 'pin');
$m11HistoryEvents = is_array($m11AuditRead['items'] ?? null) ? $m11AuditRead['items'] : [];
$m11HistoryPagination = is_array($m11AuditRead['pagination'] ?? null) ? $m11AuditRead['pagination'] : [];
$readerProfiles = is_array($config['reader_profiles'] ?? null) ? $config['reader_profiles'] : [];
$positions = is_array($config['positions'] ?? null) ? $config['positions'] : [];
$deviceAuth = is_array($config['device_auth'] ?? null) ? $config['device_auth'] : [];
$deviceLinkRead = is_array($deviceLink ?? null) ? $deviceLink : ['status' => 'unavailable', 'items' => [], 'can_link' => false, 'can_manage' => false];
$deviceLinkItems = is_array($deviceLinkRead['items'] ?? null) ? $deviceLinkRead['items'] : [];
$canReadDeviceLink = ($deviceLinkRead['ok'] ?? false) === true;
$canManageDeviceLink = $canReadDeviceLink && ($deviceLinkRead['can_manage'] ?? false) === true && ($demoMode ?? false) !== true;
$canLinkDevice = $canReadDeviceLink && ($deviceLinkRead['can_link'] ?? false) === true && ($demoMode ?? false) !== true;
$attendancePolicyFormDefaults = is_array($attendancePolicyDefaults ?? null) ? $attendancePolicyDefaults : $attendancePolicyFormDefaults;
$attendancePolicyFeedback = is_array($attendancePolicyFeedback ?? null) ? $attendancePolicyFeedback : null;
$attendancePolicyFeedbackFormValues = is_array($attendancePolicyFeedback['form_values'] ?? null)
    ? $attendancePolicyFeedback['form_values'] : [];
$attendancePolicyFormValues = array_merge($attendancePolicyFormDefaults, $attendancePolicyFeedbackFormValues);
if ($latestPersistedIncidencePolicy !== []) {
    foreach (['retardo_tolerance_minutes', 'incidence_deadline_days', 'possible_absence_threshold_minutes'] as $policyField) {
        if (!array_key_exists($policyField, $attendancePolicyFeedbackFormValues)
            && array_key_exists($policyField, $latestPersistedIncidencePolicy)) {
            $attendancePolicyFormValues[$policyField] = $latestPersistedIncidencePolicy[$policyField] === null
                ? '' : (string) $latestPersistedIncidencePolicy[$policyField];
        }
    }
}
$attendancePolicyHistory = [];
$nextAttendancePolicy = [];
$currentPolicyDate = (string) ($attendancePolicy['current_local_date'] ?? '');
$latestScheduledAttendancePolicy = is_array($attendancePolicy['next_scheduled_policy'] ?? null)
    ? $attendancePolicy['next_scheduled_policy']
    : (is_array($attendancePolicy['latest_scheduled_policy'] ?? null) ? $attendancePolicy['latest_scheduled_policy'] : []);
$latestScheduledDate = (string) ($latestScheduledAttendancePolicy['effective_from_local_date'] ?? '');
$scheduledPolicyWorkplaceId = (int) ($latestScheduledAttendancePolicy['workplace_id'] ?? 0);
$scheduledPolicyScopeMismatch = $latestScheduledAttendancePolicy !== []
    && ($selectedWorkplaceId === null || $scheduledPolicyWorkplaceId !== (int) $selectedWorkplaceId);
if (!empty($latestScheduledAttendancePolicy['id'])
    && !$scheduledPolicyScopeMismatch
    && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $currentPolicyDate)
    && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $latestScheduledDate)
    && $latestScheduledDate > $currentPolicyDate) {
    $nextAttendancePolicy = $latestScheduledAttendancePolicy;
}
$attendancePolicyEffectiveFrom = is_string($attendancePolicyEffectiveFrom ?? null) ? $attendancePolicyEffectiveFrom : '';
if ($attendancePolicyEffectiveFrom === '' && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $currentPolicyDate)) {
    $attendancePolicyEffectiveFrom = (new DateTimeImmutable($currentPolicyDate, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
}
$attendancePolicyIdempotencyKey = is_string($attendancePolicyIdempotencyKey ?? null) && $attendancePolicyIdempotencyKey !== ''
    ? $attendancePolicyIdempotencyKey : bin2hex(random_bytes(16));
$deviceItems = is_array($deviceAuth['items'] ?? null) ? $deviceAuth['items'] : [];
$firstDevice = is_array($deviceItems[0] ?? null) ? $deviceItems[0] : [];
$physicalStationMapping = ['status' => 'not_available'];
if ($deviceItems !== [] && is_array($firstDevice['physical_station'] ?? null) && is_array($firstDevice['workplace'] ?? null)
    && (int) ($firstDevice['workplace']['id'] ?? 0) === (int) ($selectedWorkplaceId ?? 0)) {
    $physicalStationMapping = [
        'status' => 'v2_verified_mapping',
        'physical_station_id' => (int) ($firstDevice['physical_station']['id'] ?? 0),
        'name' => (string) ($firstDevice['physical_station']['name'] ?? ''),
        'numlista' => null,
    ];
}
$policyJson = static fn(array $policy): string => htmlspecialchars(
    json_encode($policy, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
    ENT_QUOTES,
    'UTF-8'
);
$esc = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$configLocalTimezone = is_string($attendancePolicy['timezone_id'] ?? null) && $attendancePolicy['timezone_id'] !== ''
    ? (string) $attendancePolicy['timezone_id']
    : 'America/Mexico_City';
$formatTimezoneLabel = static fn(mixed $tz): string => match (trim((string) $tz)) {
    'America/Mexico_City', 'America/Monterrey', 'America/Merida', 'America/Bahia_Banderas' => 'Hora del centro de México',
    'America/Cancun' => 'Hora del sureste de México',
    'America/Chihuahua', 'America/Mazatlan', 'America/Hermosillo' => 'Hora del Pacífico de México',
    'America/Tijuana', 'America/Ciudad_Juarez' => 'Hora del noroeste de México',
    '' => 'No disponible',
    default => trim((string) $tz),
};
$formatConfigLocalDateTime = static function (mixed $raw) use ($configLocalTimezone): string {
    $value = trim((string) $raw);
    if ($value === '') {
        return '';
    }
    try {
        $dt = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        return $dt->setTimezone(new DateTimeZone($configLocalTimezone))->format('d/m/Y · H:i');
    } catch (Throwable) {
        return $value;
    }
};
$deviceStatusLabel = static fn(string $status): string => match (strtoupper(trim($status))) {
    'ACTIVE' => 'Activo',
    'INACTIVE', 'DISABLED', 'DEACTIVATED' => 'Inactivo',
    'REVOKED' => 'Revocado',
    default => 'Sin confirmar',
};
$assignmentStatusLabel = static fn(string $status): string => match (strtoupper(trim($status))) {
    'ASSIGNED', 'ACTIVE' => 'Asignado',
    'UNASSIGNED', 'NONE' => 'Sin asignar',
    'REVOKED', 'ENDED' => 'Finalizada',
    default => 'Sin confirmar',
};
$completenessLabel = static fn(string $status): string => match (strtoupper(trim($status))) {
    'COMPLETE', 'FULL' => 'Consulta completa',
    'PARTIAL' => 'Consulta parcial',
    default => 'Cobertura sin confirmar',
};
$auditActionLabel = static fn(string $action): string => match (strtoupper(trim($action))) {
    'POLICY_VERSION_CREATED' => 'Nueva versión de reglas',
    'POLICY_INITIALIZED' => 'Configuración inicial de asistencia',
    'INCIDENCE_RULES_VERSIONED' => 'Reglas de autorización actualizadas',
    'POSITION_CREATED' => 'Puesto creado',
    'POSITION_UPDATED' => 'Puesto actualizado',
    'READER_PROFILE_UPDATED' => 'Credenciales del lector actualizadas',
    default => $action !== '' ? ucfirst(mb_strtolower(str_replace('_', ' ', $action), 'UTF-8')) : '—',
};
$auditModuleLabel = static fn(string $module): string => match (strtoupper(trim($module))) {
    'ATTENDANCE_POLICY', 'POLICY', 'M11_POLICY' => 'Reglas de asistencia',
    'POSITION', 'POSITIONS' => 'Catálogo de puestos',
    'READER_PROFILE', 'READER' => 'Credenciales del lector',
    default => $module !== '' ? $module : 'Configuración',
};
$deviceInventoryById = [];
foreach ($deviceItems as $invItem) {
    $invId = (int) ($invItem['device']['id'] ?? 0);
    if ($invId > 0) {
        $deviceInventoryById[$invId] = $invItem;
    }
}
$labelForStatus = static fn(string $status): string => match ($status) {
    'ready', 'current_catalog', 'legacy_catalog', 'legacy_configured', 'legacy_metadata_only', 'unique_numlista_mapping' => 'Disponible',
    'demo_fixture' => 'Demostración local',
    'demo_fixture_partial' => 'Demostración local · parcial',
    'partial' => 'Cobertura parcial',
    'possibly_partial' => 'Puede estar incompleto',
    'permission_denied' => 'Sin permiso de consulta',
    'legacy_unconfigured' => 'Sin configurar',
    'VERSIONED' => 'Versión vigente',
    'LEGACY_UNVERSIONED' => 'Sin versión configurada',
    'station_scoped' => 'Disponible en la localidad',
    'role_not_mapped' => 'Perfil sin asignación institucional',
    'policy_position_not_mapped' => 'Perfil sin asignación institucional',
    'not_applicable', 'department_has_no_legacy_station_mapping' => 'No aplica a departamentos',
    'not_read_in_demo' => 'No consultado en demostración',
    'mapping_or_module_scope_unavailable', 'mapping_unavailable', 'mapping_not_unique_or_inactive' => 'Relación no confirmada',
    'legacy_station_not_authorized' => 'Estación fuera del alcance autorizado',
    'unavailable' => 'No disponible',
    default => $status === '' ? 'No consultado' : 'Pendiente de consulta',
};
$query = [];
if (($selectedWorkplaceId ?? null) !== null) $query['workplace_id'] = (int) $selectedWorkplaceId;
$url = static function (string $path, array $params = []): string {
    $filtered = array_filter($params, static fn(mixed $value): bool => $value !== null && $value !== '');
    return $path . ($filtered === [] ? '' : '?' . http_build_query($filtered, '', '&', PHP_QUERY_RFC3986));
};
$temporaryAccessHref = $url('/departamento-operativo/recursos-humanos/checador/acceso-temporal', $query);
$canAccessScheduleHistory = isset($canReadScheduleHistory)
    ? !empty($canReadScheduleHistory)
    : !empty($canReadScheduling);
$scheduleHistoryHref = $canAccessScheduleHistory
    ? '/departamento-operativo/recursos-humanos/checador/horarios-turnos'
    : null;
$periodConfigurationHref = '/departamento-operativo/recursos-humanos/checador/configuracion-periodos';
$canConfigurePeriods = ($canConfigurePeriods ?? false) === true;
$canReadResponsibilities = ($canReadResponsibilities ?? false) === true;
$canConfigureResponsibilities = ($canConfigureResponsibilities ?? false) === true;
$canReadPositions = !empty($canReadPositionCatalog) && !empty($permissions['positions_read']);
$canAccessCapabilities = !empty($capabilityGrantAccess['can_read']);
$capabilityGrantHref = is_string($capabilityGrantHref ?? null) && $capabilityGrantHref !== ''
    ? $capabilityGrantHref
    : '/departamento-operativo/recursos-humanos/checador/configuracion/permisos-capacidades';
$positionItemsJson = htmlspecialchars(
    json_encode(
        ($positions['status'] ?? '') === 'current_catalog' && $canReadPositions
            ? ($positions['items'] ?? [])
            : [],
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    ) ?: '[]',
    ENT_QUOTES,
    'UTF-8'
);
$readerProfileItemsJson = htmlspecialchars(
    json_encode(
        in_array(($readerProfiles['status'] ?? ''), ['station_scoped', 'shared_station_reference'], true) && !empty($canReadReaderProfiles)
            ? array_map(static fn(array $item): array => [
                'id' => (int) ($item['id'] ?? 0),
                'usuario' => (string) ($item['usuario'] ?? ''),
                'shared' => !empty($item['shared']),
                'shared_from' => (string) ($item['shared_from'] ?? ''),
            ], $readerProfiles['items'] ?? [])
            : [],
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    ) ?: '[]',
    ENT_QUOTES,
    'UTF-8'
);

$policyBadgeLabel = match ($attendancePolicyState['status'] ?? '') {
    'VERSIONED' => 'Vigente · versión ' . (int) ($activeAttendancePolicy['policy_version'] ?? 0),
    'LEGACY_UNVERSIONED' => 'Sin configurar',
    'not_applicable' => 'No aplica',
    'permission_denied' => 'Sin permiso',
    default => 'No disponible',
};
$policyBadgeClass = match ($attendancePolicyState['status'] ?? '') {
    'VERSIONED' => 'bg-success-subtle text-success border border-success-subtle',
    'LEGACY_UNVERSIONED' => 'bg-info-subtle text-info border border-info-subtle',
    'not_applicable', 'permission_denied' => 'bg-secondary-subtle text-secondary',
    default => 'bg-warning-subtle text-warning border border-warning-subtle',
};
$readersBadgeLabel = match (true) {
    $systemsTechnicalMode && !$canReadAdministrativeDevices && $canReadReaderProfiles => 'Perfil técnico',
    ($config['workplace_kind'] ?? '') === 'department' && ($readerProfiles['status'] ?? '') === 'not_applicable' => 'No aplica',
    ($deviceLinkRead['status'] ?? '') === 'ready' && $deviceLinkItems !== [] => count($deviceLinkItems) . ' ' . (count($deviceLinkItems) === 1 ? 'dispositivo' : 'dispositivos'),
    ($deviceLinkRead['status'] ?? '') === 'ready' => 'Sin dispositivos',
    ($deviceAuth['status'] ?? '') === 'ready' && $deviceItems !== [] => count($deviceItems) . ' ' . (count($deviceItems) === 1 ? 'dispositivo' : 'dispositivos'),
    ($deviceLinkRead['status'] ?? '') === 'permission_denied' && empty($canReadAdministrativeDevices) => 'Sin permiso',
    default => 'No disponible',
};
$readersBadgeClass = match (true) {
    str_contains($readersBadgeLabel, 'dispositivo') => 'bg-success-subtle text-success border border-success-subtle',
    $readersBadgeLabel === 'No aplica' || $readersBadgeLabel === 'Sin permiso' => 'bg-secondary-subtle text-secondary',
    $readersBadgeLabel === 'Sin dispositivos' => 'bg-info-subtle text-info border border-info-subtle',
    default => 'bg-warning-subtle text-warning border border-warning-subtle',
};
$isDepartmentWithoutPolicy = ($config['workplace_kind'] ?? '') === 'department' && ($policy['status'] ?? '') === 'not_applicable';
$isDepartmentWithoutReader = ($config['workplace_kind'] ?? '') === 'department' && ($readerProfiles['status'] ?? '') === 'not_applicable';

$readinessLabels = [
    'configured' => 'Configurado',
    'pending' => 'Pendiente',
    'inconsistent' => 'Inconsistente',
    'not_verifiable' => 'No verificable',
    'not_applicable' => 'No aplica',
    'permission_denied' => 'Sin permiso',
    'future' => 'Vigencia futura',
    'missing' => 'Faltan datos',
    'unavailable' => 'Error de lectura',
];
$readinessClasses = [
    'configured' => 'bg-success-subtle text-success border border-success-subtle',
    'pending' => 'bg-warning-subtle text-warning border border-warning-subtle',
    'inconsistent' => 'bg-danger-subtle text-danger border border-danger-subtle',
    'not_verifiable' => 'bg-secondary-subtle text-secondary border border-secondary-subtle',
    'not_applicable' => 'bg-body-secondary text-body-secondary border',
    'permission_denied' => 'bg-secondary-subtle text-secondary',
    'future' => 'bg-info-subtle text-info border border-info-subtle',
    'missing' => 'bg-warning-subtle text-warning border border-warning-subtle',
    'unavailable' => 'bg-danger-subtle text-danger border border-danger-subtle',
];
$readinessRows = [];
$addReadinessRow = static function (string $label, string $state, string $detail) use (&$readinessRows): void {
    if (!in_array($state, ['configured', 'pending', 'inconsistent', 'not_verifiable', 'not_applicable', 'permission_denied', 'future', 'missing', 'unavailable'], true)) {
        $state = 'not_verifiable';
    }
    $readinessRows[] = ['label' => $label, 'state' => $state, 'detail' => $detail];
};
$selectedWorkplaceIsInScope = $selectedWorkplaceId !== null
    && in_array((int) $selectedWorkplaceId, array_map('intval', array_column(is_array($workplaces ?? null) ? $workplaces : [], 'id')), true)
    && trim((string) ($selectedWorkplaceName ?? '')) !== '';
$workplaceKind = (string) ($config['workplace_kind'] ?? 'unknown');
$addReadinessRow(
    'Estación activa',
    $selectedWorkplaceIsInScope ? 'configured' : 'not_verifiable',
    $selectedWorkplaceIsInScope
        ? 'La estación seleccionada superó la validación activa y el alcance del servidor.'
        : 'No hay una estación activa seleccionada y verificada en esta consulta.'
);
$addReadinessRow(
    'Mapeo canónico',
    $selectedWorkplaceIsInScope && $workplaceKind === 'station' ? 'configured'
        : ($workplaceKind === 'department' ? 'not_applicable' : 'not_verifiable'),
    $selectedWorkplaceIsInScope && $workplaceKind === 'station'
        ? 'La consulta resolvió una localidad canónica dentro del selector autorizado.'
        : ($workplaceKind === 'department' ? 'El contexto seleccionado es un departamento, no una estación.'
            : 'No se pudo verificar el mapeo para la selección actual.')
);
$stationReadiness = is_array($config['station_readiness'] ?? null) ? $config['station_readiness'] : [];
$readinessComponent = static function (string $key) use ($stationReadiness): array {
    $component = is_array($stationReadiness[$key] ?? null) ? $stationReadiness[$key] : [];
    $state = match ((string) ($component['status'] ?? 'not_verifiable')) {
        'configured' => 'configured',
        'missing' => 'missing',
        'future' => 'future',
        'permission_denied' => 'permission_denied',
        'unavailable' => 'unavailable',
        'inconsistent' => 'inconsistent',
        'not_applicable' => 'not_applicable',
        default => 'not_verifiable',
    };
    return [$state, trim((string) ($component['detail'] ?? 'No se pudo verificar esta fuente.'))];
};
[$timezoneReadinessState, $timezoneReadinessDetail] = $readinessComponent('timezone');
$addReadinessRow('Zona horaria vigente', $timezoneReadinessState,
    $timezoneReadinessDetail . ' Fecha evaluada: ' . (string) ($stationReadiness['reference_date'] ?? 'no disponible') . '.');
[$rosterReadinessState, $rosterReadinessDetail] = $readinessComponent('roster');
$addReadinessRow('Padrón activo de personal', $rosterReadinessState, $rosterReadinessDetail);
[$assignmentReadinessState, $assignmentReadinessDetail] = $readinessComponent('assignments');
$addReadinessRow('Adscripciones canónicas', $assignmentReadinessState, $assignmentReadinessDetail);
[$cadenceReadinessState, $cadenceReadinessDetail] = $readinessComponent('cadence');
$addReadinessRow('Periodicidad laboral', $cadenceReadinessState,
    $cadenceReadinessDetail . ' Fecha evaluada: ' . (string) ($stationReadiness['reference_date'] ?? 'no disponible') . '.');
$policyVersionState = (string) ($attendancePolicy['status'] ?? '');
$policyReadState = (string) ($policy['status'] ?? '');
$policyReadinessState = match (true) {
    $policyReadState === 'not_applicable' => 'not_applicable',
    $policyReadState === 'ready' && $policyVersionState === 'VERSIONED' => 'configured',
    $policyReadState === 'ready' && $policyVersionState === 'LEGACY_UNVERSIONED' => 'pending',
    in_array($policyVersionState, ['INVALID', 'INCONSISTENT', 'CONFLICT'], true) => 'inconsistent',
    default => 'not_verifiable',
};
$policyReadinessDetail = match ($policyReadinessState) {
    'configured' => 'La consulta autorizada encontró una versión vigente de reglas de asistencia.',
    'pending' => 'La consulta no encontró una versión institucional de reglas para la fecha actual.',
    'not_applicable' => 'Las reglas de asistencia no aplican al contexto seleccionado.',
    'inconsistent' => 'La fuente reportó una inconsistencia; no se presenta como configurada.',
    default => 'No se pudo verificar la política con la consulta y los permisos disponibles.',
};
$addReadinessRow('Política de asistencia', $policyReadinessState, $policyReadinessDetail);
$templateReadState = (string) ($config['api_templates']['status'] ?? '');
$templateItems = is_array($config['api_templates']['items'] ?? null) ? $config['api_templates']['items'] : [];
$activeTemplateItems = array_values(array_filter($templateItems, static fn(mixed $template): bool =>
    is_array($template) && (int) ($template['es_activo'] ?? 0) === 1));
$activeTemplateIncomplete = count(array_filter($activeTemplateItems, static function (array $template): bool {
    $segments = $template['segments'] ?? $template['segmentos'] ?? null;
    $scope = strtoupper((string) ($template['scope'] ?? ''));
    return (int) ($template['id'] ?? 0) < 1
        || trim((string) ($template['clave'] ?? '')) === ''
        || (int) ($template['version'] ?? 0) < 1
        || !in_array($scope, ['GLOBAL', 'STATION'], true)
        || !is_array($segments)
        || $segments === [];
})) > 0;
$templateReadinessState = match (true) {
    $templateReadState === 'ready' && $activeTemplateItems !== [] && !$activeTemplateIncomplete => 'configured',
    $templateReadState === 'ready' && $activeTemplateIncomplete => 'inconsistent',
    $templateReadState === 'ready' => 'pending',
    $templateReadState === 'partial' => 'inconsistent',
    $templateReadState === 'not_applicable' => 'not_applicable',
    default => 'not_verifiable',
};
$templateReadinessDetail = match ($templateReadinessState) {
    'configured' => 'La lectura autorizada confirmó al menos una plantilla activa con sus segmentos completos.',
    'pending' => 'La lectura autorizada no encontró plantillas activas para la estación.',
    'inconsistent' => 'Hay plantillas activas incompletas o una lectura parcial; se requiere revisión.',
    'not_applicable' => 'El catálogo no aplica al contexto seleccionado.',
    default => 'No se pudo confirmar el catálogo con los permisos disponibles.',
};
$addReadinessRow('Plantillas de turno', $templateReadinessState, $templateReadinessDetail);
$addReadinessRow('Programación de personal', 'not_verifiable',
    'No se consulta aquí la programación de todas las personas para un periodo laboral concreto.');
$effectivePermissionCount = count(array_filter($permissions, static fn(mixed $value): bool => $value === true));
$addReadinessRow(
    'Capacidades efectivas del usuario actual',
    $effectivePermissionCount > 0 ? 'configured' : 'pending',
    $effectivePermissionCount > 0
        ? 'La cuenta actual tiene permisos efectivos para esta localidad; esos permisos no se aplican a otras personas.'
        : 'La cuenta actual no tiene permisos efectivos para esta localidad.'
);
$addReadinessRow('Capacidades del Encargado de la estación', 'not_verifiable',
    'La cuenta y los permisos efectivos del Encargado no se consultan en esta pantalla.');
$readerProfileState = (string) ($readerProfiles['status'] ?? '');
$readerProfileCount = count(is_array($readerProfiles['items'] ?? null) ? $readerProfiles['items'] : []);
$readerReadinessState = match (true) {
    $readerProfileState === 'not_applicable' => 'not_applicable',
    $readerProfileState === 'station_scoped' && $readerProfileCount > 0 => 'configured',
    $readerProfileState === 'station_scoped' => 'pending',
    default => 'not_verifiable',
};
$addReadinessRow('Perfil técnico del lector', $readerReadinessState, match ($readerReadinessState) {
    'configured' => 'Se confirmó un perfil técnico activo en la estación.',
    'pending' => 'La lectura autorizada no encontró un perfil técnico activo.',
    'not_applicable' => 'El perfil del lector no aplica al contexto seleccionado.',
    default => 'No se pudo verificar el perfil técnico con los permisos disponibles.',
});
$deviceStates = array_map(static fn(array $item): array => [
    'id' => (int) ($item['device']['id'] ?? 0),
    'uuid' => trim((string) ($item['device']['uuid'] ?? '')),
    'name' => trim((string) ($item['device']['name'] ?? '')),
    'persisted_status' => strtoupper((string) ($item['device']['persisted_status'] ?? 'UNKNOWN')),
    'link_status' => strtoupper((string) ($item['link_status'] ?? 'UNKNOWN')),
    'biometric_status' => strtoupper((string) ($item['biometric_grant_status'] ?? 'UNKNOWN')),
    'active_credential_count' => isset($item['active_credential_count']) && is_numeric($item['active_credential_count'])
        ? (int) $item['active_credential_count'] : null,
    'active_grant_count' => isset($item['active_grant_count']) && is_numeric($item['active_grant_count'])
        ? (int) $item['active_grant_count'] : null,
], array_values(array_filter($deviceLinkItems, 'is_array')));
$deviceReadState = (string) ($deviceLinkRead['status'] ?? '');
$deviceHasIncompleteRecord = count(array_filter($deviceStates, static fn(array $state): bool =>
    $state['id'] < 1 || $state['uuid'] === '' || $state['name'] === ''
    || !in_array($state['persisted_status'], ['ACTIVE', 'INACTIVE'], true))) > 0;
$deviceHasConflict = count(array_filter($deviceStates, static fn(array $state): bool =>
    $state['link_status'] === 'CONFLICT' || $state['active_credential_count'] > 1 || $state['active_grant_count'] > 1)) > 0;
$deviceLinkEvidenceIncomplete = count(array_filter($deviceStates, static fn(array $state): bool =>
    !in_array($state['link_status'], ['LINKED', 'TOKEN_PENDING', 'NOT_LINKED', 'CONFLICT'], true)
    || !is_int($state['active_credential_count']) || $state['active_credential_count'] < 0)) > 0;
$deviceGrantEvidenceIncomplete = count(array_filter($deviceStates, static fn(array $state): bool =>
    !in_array($state['biometric_status'], ['AUTHORIZED', 'REVOKED_OR_MISSING', 'CONFLICT'], true)
    || !is_int($state['active_grant_count']) || $state['active_grant_count'] < 0)) > 0;
$deviceRegistryState = match (true) {
    $deviceReadState !== 'ready' => 'not_verifiable',
    $deviceHasConflict || $deviceHasIncompleteRecord => 'inconsistent',
    $deviceStates !== [] => 'configured',
    default => 'pending',
};
$addReadinessRow('Registro de dispositivos', $deviceRegistryState, match ($deviceRegistryState) {
    'configured' => 'La lectura autorizada confirmó registros con identificador, UUID, nombre y estado persistido.',
    'pending' => 'La consulta autorizada no encontró dispositivos registrados para esta estación.',
    'inconsistent' => 'Hay registros incompletos o credenciales duplicadas que requieren revisión.',
    default => 'No se pudo consultar el registro de dispositivos con los permisos disponibles.',
});
$linkedDeviceCount = count(array_filter($deviceStates, static fn(array $state): bool => $state['link_status'] === 'LINKED' && $state['active_credential_count'] === 1));
$addReadinessRow('Vinculación de dispositivos', match (true) {
    $deviceReadState !== 'ready' => 'not_verifiable',
    $deviceHasConflict => 'inconsistent',
    $deviceLinkEvidenceIncomplete || $deviceHasIncompleteRecord => 'not_verifiable',
    $linkedDeviceCount > 0 => 'configured',
    default => 'pending',
}, $deviceReadState !== 'ready' ? 'No se pudo verificar la vinculación con los permisos disponibles.'
    : ($deviceHasConflict ? 'La fuente reportó credenciales múltiples; no se confirma una vinculación única.'
        : ($linkedDeviceCount > 0 ? 'Existe al menos una credencial activa vinculada; esto no confirma que el lector se comunique.'
            : 'No existe una credencial activa vinculada en la lectura actual.')));
$biometricGrantCount = count(array_filter($deviceStates, static fn(array $state): bool => $state['biometric_status'] === 'AUTHORIZED' && $state['active_grant_count'] === 1));
$addReadinessRow('Autorización biométrica del dispositivo', match (true) {
    $deviceReadState !== 'ready' => 'not_verifiable',
    $deviceHasConflict => 'inconsistent',
    $deviceGrantEvidenceIncomplete || $deviceHasIncompleteRecord => 'not_verifiable',
    $biometricGrantCount > 0 => 'configured',
    default => 'pending',
}, $deviceReadState !== 'ready' ? 'No se pudo verificar el grant biométrico con los permisos disponibles.'
    : ($deviceHasConflict ? 'La fuente reportó grants múltiples; no se confirma una autorización única.'
        : ($biometricGrantCount > 0 ? 'Existe una autorización biométrica vigente para un dispositivo; no autoriza huellas de trabajadores.'
            : 'No existe una autorización biométrica vigente confirmada.')));
$addReadinessRow('Enrolamiento de huellas de trabajadores', 'not_verifiable',
    'Esta pantalla no confirma el procedimiento autorizado para registrar o actualizar huellas.');
$addReadinessRow('Procesamiento y última comunicación', 'not_verifiable',
    'La lectura disponible no incluye una comprobación verificable de comunicación ni del procesamiento del lector.');
?>

<style>
    #container [x-cloak] { display: none !important; }
    #container .table-responsive { overflow-x: auto; overflow-y: clip; }
    #container .modal-dialog-scrollable > form.modal-content { max-height: 100%; overflow: hidden; display: flex; flex-direction: column; }
    #container .modal-dialog-scrollable > form.modal-content > .modal-header,
    #container .modal-dialog-scrollable > form.modal-content > .modal-footer { flex-shrink: 0; }
    #container .modal-dialog-scrollable > form.modal-content > .modal-body { flex: 1 1 auto; min-height: 0; overflow-y: auto; overscroll-behavior: contain; }
    html[data-bs-theme="dark"] #container .table-light,
    html[data-bs-theme="dark"] #container .table-light > tr > th { --bs-table-bg: var(--bs-tertiary-bg); --bs-table-color: var(--bs-body-color); background-color: var(--bs-tertiary-bg); color: var(--bs-body-color); }
    html[data-bs-theme="dark"] #container .btn-light { background-color: var(--bs-tertiary-bg); border-color: var(--bs-border-color) !important; color: var(--bs-body-color) !important; }
    html[data-bs-theme="dark"] #container .btn-light:hover { background-color: var(--bs-secondary-bg); }
</style>

<div id="container"
     class="mt-2 mb-5"
     x-data="checadorConfigurationWorkspace()"
     data-readers-initial-tab="<?= $esc($readersInitialTab) ?>"
     data-can-open-administrative-pin="<?= ($canReadAdministrativePin || !empty($temporaryAccessAvailable)) ? '1' : '0' ?>"
     data-can-open-legacy-reader="<?= (!$systemsTechnicalMode || $canReadReaderProfiles) ? '1' : '0' ?>">

    <?php if (($demoMode ?? false) === true): ?>
        <div class="alert alert-secondary py-2 mb-3 d-flex align-items-center gap-2" role="status">
            <span class="badge rounded-pill text-bg-secondary">Demo</span>
            <span class="small mb-0">Modo demostración (solo consulta). Los datos mostrados son de prueba y la edición está deshabilitada.</span>
        </div>
    <?php endif; ?>

    <?php if (($selectedWorkplaceId ?? null) === null): ?>
        <div class="alert alert-info py-2 mb-3" role="status">Selecciona una estación o departamento autorizado en el selector superior para consultar su configuración.</div>
    <?php elseif ($config === []): ?>
        <div class="alert alert-warning py-2 mb-3" role="status">La configuración no está disponible en este momento. No se presentan valores como confirmados.</div>
    <?php endif; ?>

    <?php if (is_array($m11ConfigurationFeedback ?? null)): ?>
        <div class="alert alert-<?= ($m11ConfigurationFeedback['type'] ?? '') === 'success' ? 'success' : 'warning' ?> py-2 mb-3" role="status"><?= $esc($m11ConfigurationFeedback['message'] ?? 'No se confirmó el cambio.') ?></div>
    <?php endif; ?>

    <!-- VISTA PRINCIPAL DE CONFIGURACIÓN: DIRECTORIO EJECUTIVO DE 6 GRUPOS -->
    <div id="checador-configuration-directory" x-show="activeSection === 'directory'">
        <div class="card border shadow-sm mb-3">
            <div class="card-body py-3 px-3 px-lg-4 d-flex flex-wrap align-items-center justify-content-between gap-3">
                <div>
                    <p class="fw-semibold mb-1">Centro de configuración del Checador</p>
                    <p class="small text-body-secondary mb-0">
                        <?php if ($canConfigurePeriods): ?>
                            Administra periodos laborales, catálogos de horarios, reglas de asistencia, responsabilidades, permisos y lectores biométricos desde un solo lugar.
                        <?php else: ?>
                            Consulta las opciones de configuración disponibles para tu perfil y el alcance autorizado.
                        <?php endif; ?>
                    </p>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <a href="/departamento-operativo/recursos-humanos/checador" class="btn btn-sm btn-light border text-body fw-semibold">
                        <i class="ti ti-arrow-left me-1" aria-hidden="true"></i>Volver a Checador
                    </a>
                </div>
            </div>
        </div>

        <?php if ($selectedWorkplaceId !== null): ?>
        <section class="card border shadow-sm mb-4" id="station-readiness" aria-labelledby="station-readiness-heading">
            <div class="card-header bg-primary text-white d-flex flex-wrap align-items-center justify-content-between gap-2">
                <div>
                    <h2 class="h5 mb-1 text-white" id="station-readiness-heading">Estado de configuración de la estación</h2>
                    <p class="small text-white-50 mb-0"><?= $esc($selectedWorkplaceName ?: 'Estación seleccionada') ?></p>
                </div>
                <span class="badge rounded-pill bg-light text-primary border border-light">Consulta</span>
            </div>
            <div class="card-body">
                <p class="small text-body-secondary mb-3">
                    Cada estado refleja únicamente la evidencia que la cuenta actual pudo consultar. «No verificable» no confirma que un componente falte; esta sección no declara que la estación esté lista para operar.
                </p>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <caption class="visually-hidden">Estado verificable de los componentes de configuración de la estación</caption>
                        <thead class="table-light">
                            <tr><th scope="col">Componente</th><th scope="col">Estado</th><th scope="col">Evidencia disponible</th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ($readinessRows as $readinessRow): ?>
                            <tr>
                                <th scope="row" class="fw-semibold"><?= $esc($readinessRow['label']) ?></th>
                                <td><span class="badge rounded-pill fw-semibold <?= $esc($readinessClasses[$readinessRow['state']] ?? $readinessClasses['not_verifiable']) ?>"><?= $esc($readinessLabels[$readinessRow['state']] ?? $readinessLabels['not_verifiable']) ?></span></td>
                                <td class="small text-body-secondary"><?= $esc($readinessRow['detail']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
        <?php endif; ?>

        <div class="row row-cols-1 row-cols-md-2 row-cols-xl-3 g-3 mb-4" aria-label="Grupos de configuración del Checador">
            <!-- 1. Periodos laborales -->
            <?php if ($canConfigurePeriods): ?>
            <div class="col" data-checador-config-group="periodos-laborales">
                <?php if ($canConfigurePeriods): ?>
                    <a href="<?= $esc($periodConfigurationHref) ?>" class="d-block h-100 text-decoration-none focus-ring focus-ring-primary rounded-3">
                <?php endif; ?>
                <article class="card bg-body border rounded-3 shadow-sm card-hover h-100 mb-0"<?= $canConfigurePeriods ? '' : ' aria-disabled="true"' ?>>
                    <div class="card-body d-flex align-items-start gap-3 p-3 p-lg-4">
                        <span class="rounded-3 bg-primary-subtle text-primary p-3 d-inline-flex align-items-center justify-content-center flex-shrink-0">
                            <i class="ti ti-calendar-cog fs-8" aria-hidden="true"></i>
                        </span>
                        <div class="d-flex flex-column flex-grow-1 h-100 min-w-0">
                            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-1">
                                <h2 class="card-title fs-5 fw-bolder mb-0">Periodos laborales</h2>
                                <span class="badge rounded-pill <?= $canConfigurePeriods ? 'bg-primary-subtle text-primary' : 'bg-secondary-subtle text-secondary' ?> fw-semibold">
                                    <?= $canConfigurePeriods ? 'Disponible' : 'Solo Dirección' ?>
                                </span>
                            </div>
                            <p class="small text-body-secondary mb-3">Consulta la periodicidad por localidad, sus vigencias y el historial de cambios.</p>
                            <ul class="list-unstyled d-flex flex-wrap gap-1 mt-auto mb-0" aria-label="Funciones de periodos laborales">
                                <li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1">Periodicidad</span></li>
                                <li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1">Vigencias</span></li>
                                <li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1">Historial</span></li>
                            </ul>
                        </div>
                        <?php if ($canConfigurePeriods): ?>
                            <i class="ti ti-chevron-right fs-6 text-primary align-self-center flex-shrink-0" aria-hidden="true"></i>
                        <?php endif; ?>
                    </div>
                </article>
                <?php if ($canConfigurePeriods): ?>
                    </a>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <!-- 2. Horarios y turnos -->
            <?php if (!$systemsTechnicalMode || $scheduleHistoryHref !== null): ?>
            <div class="col" data-checador-config-group="horarios-turnos">
                <?php if ($scheduleHistoryHref !== null): ?>
                    <a href="<?= $esc($scheduleHistoryHref) ?>" class="d-block h-100 text-decoration-none focus-ring focus-ring-primary rounded-3">
                <?php endif; ?>
                <article class="card bg-body border rounded-3 shadow-sm card-hover h-100 mb-0"<?= $scheduleHistoryHref !== null ? '' : ' aria-disabled="true"' ?>>
                    <div class="card-body d-flex align-items-start gap-3 p-3 p-lg-4">
                        <span class="rounded-3 bg-primary-subtle text-primary p-3 d-inline-flex align-items-center justify-content-center flex-shrink-0">
                            <i class="ti ti-clock-hour-4 fs-8" aria-hidden="true"></i>
                        </span>
                        <div class="d-flex flex-column flex-grow-1 h-100 min-w-0">
                            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-1">
                                <h2 class="card-title fs-5 fw-bolder mb-0">Horarios y turnos</h2>
                                <span class="badge rounded-pill <?= $scheduleHistoryHref !== null ? 'bg-primary-subtle text-primary' : 'bg-secondary-subtle text-secondary' ?> fw-semibold">
                                    <?= $scheduleHistoryHref !== null ? 'Catálogo' : 'Sin acceso' ?>
                                </span>
                            </div>
                            <p class="small text-body-secondary mb-3">Administra plantillas globales y locales, segmentos de turno y reglas permanentes. La programación diaria permanece separada.</p>
                            <ul class="list-unstyled d-flex flex-wrap gap-1 mt-auto mb-0" aria-label="Funciones de horarios y turnos">
                                <li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1">Plantillas</span></li>
                                <li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1">Segmentos</span></li>
                                <li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1">Vigencias</span></li>
                            </ul>
                        </div>
                        <?php if ($scheduleHistoryHref !== null): ?>
                            <i class="ti ti-chevron-right fs-6 text-primary align-self-center flex-shrink-0" aria-hidden="true"></i>
                        <?php endif; ?>
                    </div>
                </article>
                <?php if ($scheduleHistoryHref !== null): ?>
                    </a>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <!-- 3. Reglas de asistencia -->
            <?php if (!$systemsTechnicalMode || $canReadAttendancePolicy): ?>
            <div class="col" data-checador-config-group="reglas-asistencia">
                <button type="button"
                        class="btn p-0 border-0 text-start d-block w-100 h-100 focus-ring focus-ring-primary rounded-3"
                        @click="openSection('rules', 'policy')">
                    <article class="card bg-body border rounded-3 shadow-sm card-hover h-100 mb-0">
                        <div class="card-body d-flex align-items-start gap-3 p-3 p-lg-4">
                            <span class="rounded-3 bg-primary-subtle text-primary p-3 d-inline-flex align-items-center justify-content-center flex-shrink-0">
                                <i class="ti ti-adjustments-check fs-8" aria-hidden="true"></i>
                            </span>
                            <div class="d-flex flex-column flex-grow-1 h-100 min-w-0">
                                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-1">
                                    <h2 class="card-title fs-5 fw-bolder mb-0 text-body">Reglas de asistencia</h2>
                                    <span class="badge rounded-pill fw-semibold <?= $esc($policyBadgeClass) ?>"><?= $esc($policyBadgeLabel) ?></span>
                                </div>
                                <p class="small text-body-secondary mb-3 fw-normal"><?= $systemsTechnicalMode ? 'Consulta la política laboral vigente de la localidad. La modificación de reglas laborales y autorizaciones permanece en la responsabilidad de Dirección.' : 'Gestiona tolerancias, retardos, umbrales de posible falta, políticas de autorización de incidencias y catálogo de puestos.' ?></p>
                                <ul class="list-unstyled d-flex flex-wrap gap-1 mt-auto mb-0" aria-label="Funciones de reglas de asistencia">
                                    <?php if ($systemsTechnicalMode): ?>
                                        <li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1">Consulta</span></li>
                                        <li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1">Vigencia</span></li>
                                    <?php else: ?>
                                        <li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1">Tolerancias</span></li>
                                        <li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1">Autorización</span></li>
                                        <li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1">Puestos</span></li>
                                    <?php endif; ?>
                                </ul>
                            </div>
                            <i class="ti ti-chevron-right fs-6 text-primary align-self-center flex-shrink-0" aria-hidden="true"></i>
                        </div>
                    </article>
                </button>
            </div>
            <?php endif; ?>

            <?php if ($systemsTechnicalMode && $canReadConfigurationAudit): ?>
            <div class="col" data-checador-config-group="auditoria-tecnica">
                <button type="button" class="btn p-0 border-0 text-start d-block w-100 h-100 focus-ring focus-ring-primary rounded-3"
                    @click="openSection('rules', 'audit')">
                    <article class="card bg-body border rounded-3 shadow-sm card-hover h-100 mb-0">
                        <div class="card-body d-flex align-items-start gap-3 p-3 p-lg-4">
                            <span class="rounded-3 bg-primary-subtle text-primary p-3 d-inline-flex align-items-center justify-content-center flex-shrink-0">
                                <i class="ti ti-history fs-8" aria-hidden="true"></i>
                            </span>
                            <div class="d-flex flex-column flex-grow-1 h-100 min-w-0">
                                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-1">
                                    <h2 class="card-title fs-5 fw-bolder mb-0 text-body">Auditoría técnica</h2>
                                    <span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold">Consulta autorizada</span>
                                </div>
                                <p class="small text-body-secondary mb-3 fw-normal">Consulta únicamente eventos de configuración de los lectores dentro de la localidad autorizada.</p>
                                <ul class="list-unstyled d-flex flex-wrap gap-1 mt-auto mb-0" aria-label="Funciones de auditoría técnica">
                                    <li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1">Trazabilidad</span></li>
                                    <li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1">Estación</span></li>
                                </ul>
                            </div>
                            <i class="ti ti-chevron-right fs-6 text-primary align-self-center flex-shrink-0" aria-hidden="true"></i>
                        </div>
                    </article>
                </button>
            </div>
            <?php endif; ?>

            <!-- 4. Responsabilidades administrativas -->
            <?php if ($canReadResponsibilities): ?>
            <div class="col" data-checador-config-group="responsabilidades-administrativas" data-checador-module-card>
                <a href="/departamento-operativo/recursos-humanos/checador/configuracion/responsabilidades" class="d-block h-100 text-decoration-none focus-ring focus-ring-primary rounded-3">
                    <article class="card bg-body border rounded-3 shadow-sm card-hover h-100 mb-0">
                        <div class="card-body d-flex align-items-start gap-3 p-3 p-lg-4">
                            <span class="rounded-3 bg-primary-subtle text-primary p-3 d-inline-flex align-items-center justify-content-center flex-shrink-0">
                                <i class="ti ti-user-check fs-8" aria-hidden="true"></i>
                            </span>
                            <div class="d-flex flex-column flex-grow-1 h-100 min-w-0">
                                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-1">
                                    <h2 class="card-title fs-5 fw-bolder mb-0">Responsabilidades administrativas</h2>
                                    <span class="badge rounded-pill <?= $canConfigureResponsibilities ? 'bg-primary-subtle text-primary' : 'bg-secondary-subtle text-secondary' ?> fw-semibold"><?= $canConfigureResponsibilities ? 'Administrable' : 'Solo consulta' ?></span>
                                </div>
                                <p class="small text-body-secondary mb-3"><?= $canConfigureResponsibilities ? 'Define quién puede crear, corregir, autorizar, rechazar y revocar incidencias por puesto o persona.' : 'Consulta las responsabilidades vigentes y su historial en la localidad autorizada.' ?></p>
                                <ul class="list-unstyled d-flex flex-wrap gap-1 mt-auto mb-0" aria-label="Funciones de responsabilidades administrativas">
                                    <li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1">Incidencias</span></li>
                                    <li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1">Vigencias</span></li>
                                    <li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1">Historial</span></li>
                                </ul>
                            </div>
                            <i class="ti ti-chevron-right fs-6 text-primary align-self-center flex-shrink-0" aria-hidden="true"></i>
                        </div>
                    </article>
                </a>
            </div>
            <?php endif; ?>

            <!-- 5. Permisos y capacidades: consulta o administración según el permiso efectivo -->
            <?php if ($canAccessCapabilities): ?>
            <div class="col" data-checador-config-group="permisos-capacidades" id="checador-capability-grants" data-checador-module-card>
                <a href="<?= $esc($capabilityGrantHref) ?>" class="d-block h-100 text-decoration-none focus-ring focus-ring-primary rounded-3">
                <article class="card bg-body border rounded-3 shadow-sm card-hover h-100 mb-0">
                    <div class="card-body d-flex align-items-center gap-3 p-3 p-lg-4">
                        <span class="rounded-3 bg-primary-subtle text-primary p-3 d-inline-flex align-items-center justify-content-center flex-shrink-0">
                            <i class="ti ti-shield-lock fs-8" aria-hidden="true"></i>
                        </span>
                        <div class="d-flex flex-column flex-grow-1 h-100 min-w-0">
                            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-1">
                                <h2 class="card-title fs-5 fw-bolder mb-0">Permisos y capacidades</h2>
                                <span class="badge rounded-pill <?= !empty($capabilityGrantAccess['can_write']) ? 'bg-primary-subtle text-primary' : 'bg-secondary-subtle text-secondary' ?> fw-semibold"><?= !empty($capabilityGrantAccess['can_write']) ? 'Administrable' : 'Solo consulta' ?></span>
                            </div>
                            <p class="small text-body-secondary mb-3"><?= !empty($capabilityGrantAccess['can_write']) ? 'Administra las capacidades efectivas del Checador por puesto y usuario, sus vigencias y auditoría.' : 'Consulta las capacidades efectivas del Checador y su auditoría.' ?></p>
                            <ul class="list-unstyled d-flex flex-wrap gap-1 mt-auto mb-0" aria-label="Funciones de permisos y capacidades">
                                <li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1">Puestos</span></li>
                                <li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1">Usuarios</span></li>
                                <li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1">Vigencias</span></li>
                            </ul>
                        </div>
                        <i class="ti ti-chevron-right fs-6 text-primary align-self-center flex-shrink-0" aria-hidden="true"></i>
                    </div>
                </article>
                </a>
            </div>
            <?php endif; ?>

            <!-- 6. Lectores biométricos -->
            <?php if (!$systemsTechnicalMode || $canReadAdministrativeDevices || $canReadReaderProfiles): ?>
            <div class="col" data-checador-config-group="lectores-biometricos">
                <button type="button"
                        class="btn p-0 border-0 text-start d-block w-100 h-100 focus-ring focus-ring-primary rounded-3"
                        @click="openSection('readers', '<?= $esc($readersInitialTab) ?>')">
                    <article class="card bg-body border rounded-3 shadow-sm card-hover h-100 mb-0">
                        <div class="card-body d-flex align-items-start gap-3 p-3 p-lg-4">
                            <span class="rounded-3 bg-primary-subtle text-primary p-3 d-inline-flex align-items-center justify-content-center flex-shrink-0">
                                <i class="ti ti-fingerprint fs-8" aria-hidden="true"></i>
                            </span>
                            <div class="d-flex flex-column flex-grow-1 h-100 min-w-0">
                                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-1">
                                    <h2 class="card-title fs-5 fw-bolder mb-0 text-body">Lectores biométricos</h2>
                                    <span class="badge rounded-pill fw-semibold <?= $esc($readersBadgeClass) ?>"><?= $esc($readersBadgeLabel) ?></span>
                                </div>
                                <p class="small text-body-secondary mb-3 fw-normal"><?= $systemsTechnicalMode ? 'Consulta el inventario autorizado, administra vínculos del dispositivo o actualiza el perfil técnico cuando cada permiso esté vigente.' : 'Gestiona vinculación, inventario de lectores, PIN de configuración, accesos temporales y credenciales anteriores.' ?></p>
                                <ul class="list-unstyled d-flex flex-wrap gap-1 mt-auto mb-0" aria-label="Funciones de lectores biométricos">
                                    <?php if ($systemsTechnicalMode): ?>
                                        <?php if ($canReadAdministrativeDevices): ?><li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1">Inventario</span></li><?php endif; ?>
                                        <?php if ($canReadReaderProfiles): ?><li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1">Perfil técnico</span></li><?php endif; ?>
                                    <?php else: ?>
                                        <li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1">Vinculación</span></li>
                                        <li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1">Inventario</span></li>
                                        <li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1">PIN y accesos</span></li>
                                    <?php endif; ?>
                                </ul>
                            </div>
                            <i class="ti ti-chevron-right fs-6 text-primary align-self-center flex-shrink-0" aria-hidden="true"></i>
                        </div>
                    </article>
                </button>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- BARRA DE RETORNO Y SUBNAVEGACIÓN PARA REGLAS DE ASISTENCIA -->
    <div x-show="activeSection === 'rules'" x-cloak class="mb-3">
        <div class="card border shadow-sm">
            <div class="card-body py-2 px-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
                <div class="d-flex flex-wrap align-items-center gap-3">
                    <span class="small fw-semibold text-body-secondary d-none d-md-inline-flex align-items-center gap-1" aria-label="Ubicación actual">
                        <span>Configuración</span>
                        <i class="ti ti-chevron-right fs-3" aria-hidden="true"></i>
                        <span class="text-body">Reglas de asistencia</span>
                    </span>
                    <ul class="nav nav-pills flex-nowrap overflow-x-auto text-nowrap gap-2" role="tablist" aria-label="Secciones de Reglas de asistencia">
                        <li class="nav-item" role="presentation">
                            <button type="button" class="nav-link py-2 px-3 fw-semibold" :class="rulesTab === 'policy' ? 'active' : ''" @click="openSection('rules', 'policy')">
                                <i class="ti ti-adjustments-check me-1" aria-hidden="true"></i>Reglas y políticas
                            </button>
                        </li>
                        <?php if ($canReadPositions): ?>
                            <li class="nav-item" role="presentation">
                                <button type="button" class="nav-link py-2 px-3 fw-semibold" :class="rulesTab === 'positions' ? 'active' : ''" @click="openSection('rules', 'positions')">
                                    <i class="ti ti-users me-1" aria-hidden="true"></i>Catálogo de puestos
                                </button>
                            </li>
                        <?php endif; ?>
                        <?php if (!$systemsTechnicalMode || $canReadConfigurationAudit): ?>
                        <li class="nav-item" role="presentation">
                            <button type="button" class="nav-link py-2 px-3 fw-semibold" :class="rulesTab === 'audit' ? 'active' : ''" @click="openSection('rules', 'audit')">
                                <i class="ti ti-history me-1" aria-hidden="true"></i>Permisos e historial
                            </button>
                        </li>
                        <?php endif; ?>
                    </ul>
                </div>
                <button type="button" class="btn btn-sm btn-light border text-body fw-semibold" @click="openSection('directory')">
                    <i class="ti ti-arrow-left me-1" aria-hidden="true"></i>Volver a Configuración
                </button>
            </div>
        </div>
    </div>

    <!-- BARRA DE RETORNO Y SUBNAVEGACIÓN PARA LECTORES BIOMÉTRICOS -->
    <div x-show="activeSection === 'readers'" x-cloak class="mb-3">
        <div class="card border shadow-sm">
            <div class="card-body py-2 px-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
                <div class="d-flex flex-wrap align-items-center gap-3">
                    <span class="small fw-semibold text-body-secondary d-none d-md-inline-flex align-items-center gap-1" aria-label="Ubicación actual">
                        <span>Configuración</span>
                        <i class="ti ti-chevron-right fs-3" aria-hidden="true"></i>
                        <span class="text-body">Lectores biométricos</span>
                    </span>
                    <ul class="nav nav-pills flex-nowrap overflow-x-auto text-nowrap gap-2" role="tablist" aria-label="Secciones de Lectores biométricos">
                        <?php if (!$systemsTechnicalMode || $canReadAdministrativeDevices): ?>
                        <li class="nav-item" role="presentation">
                            <button type="button" class="nav-link py-2 px-3 fw-semibold" :class="readersTab === 'devices' ? 'active' : ''" @click="openSection('readers', 'devices')">
                                <i class="ti ti-link me-1" aria-hidden="true"></i>Vinculación e inventario
                            </button>
                        </li>
                        <?php endif; ?>
                        <?php if (!$systemsTechnicalMode || $canReadAdministrativePin || !empty($temporaryAccessAvailable)): ?>
                        <li class="nav-item" role="presentation">
                            <button type="button" class="nav-link py-2 px-3 fw-semibold" :class="readersTab === 'pin' ? 'active' : ''" @click="openSection('readers', 'pin')">
                                <i class="ti ti-key me-1" aria-hidden="true"></i>PIN y accesos temporales
                            </button>
                        </li>
                        <?php endif; ?>
                        <?php if (!$systemsTechnicalMode || $canReadReaderProfiles): ?>
                        <li class="nav-item" role="presentation">
                            <button type="button" class="nav-link py-2 px-3 fw-semibold" :class="readersTab === 'legacy' ? 'active' : ''" @click="openSection('readers', 'legacy')">
                                <i class="ti ti-archive me-1" aria-hidden="true"></i><?= $systemsTechnicalMode ? 'Perfil técnico del lector' : 'Credenciales anteriores' ?>
                            </button>
                        </li>
                        <?php endif; ?>
                    </ul>
                </div>
                <button type="button" class="btn btn-sm btn-light border text-body fw-semibold" @click="openSection('directory')">
                    <i class="ti ti-arrow-left me-1" aria-hidden="true"></i>Volver a Configuración
                </button>
            </div>
        </div>
    </div>

    <!-- SECCIÓN 3A: REGLAS DE ASISTENCIA Y POLÍTICAS DE AUTORIZACIÓN -->
    <div x-show="activeSection === 'rules' && rulesTab === 'policy'" x-cloak>
    <?php if ($isDepartmentWithoutPolicy): ?>
        <p class="small text-muted mb-3" role="status">Configuración de asistencia: No aplica a esta localidad.</p>
    <?php else: ?>
    <section class="card border shadow-sm mb-4" id="attendance-policy-v2" aria-labelledby="attendance-policy-v2-heading"
        x-data="attendancePolicyForm()"
        x-init="initialize($el)"
        @attendance-policy-confirmed.window="applyReadback($event.detail)"
        @attendance-policy-error.window="error = $event.detail.message; consultUrl = $event.detail.consultUrl || ''; success = ''"
        data-current-policy="<?= $policyJson(($attendancePolicyState['status'] ?? '') === 'VERSIONED' ? $activeAttendancePolicy : []) ?>"
        data-next-policy="<?= $policyJson($nextAttendancePolicy) ?>"
        data-policy-history="<?= $policyJson(is_array($policyData['history'] ?? null) ? $policyData['history'] : []) ?>"
        data-current-date="<?= $esc($attendancePolicy['current_local_date'] ?? '') ?>">
        <div class="card-header bg-primary text-white d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div class="d-flex align-items-center gap-3">
                <span class="rounded-circle bg-white text-primary d-inline-flex align-items-center justify-content-center p-2" aria-hidden="true"><i class="ti ti-adjustments-check fs-5"></i></span>
                <div>
                    <h2 class="h5 mb-0 text-white" id="attendance-policy-v2-heading">Reglas de asistencia</h2>
                    <span class="small text-white-50">Tolerancias, clasificación de marcaciones y autorización de incidencias</span>
                </div>
            </div>
            <?php if ($policyCanRenderEditor): ?>
                <button type="button" class="btn btn-light btn-sm text-primary fw-semibold" id="attendance-policy-edit-button">
                    <i class="ti ti-edit me-1" aria-hidden="true"></i><?= $esc($policyEditorTitle) ?>
                </button>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <div x-show="success" x-cloak class="alert alert-success py-2" role="status" x-text="success"></div>
            <div x-show="error" x-cloak class="alert alert-danger py-2" role="alert" x-text="error"></div>
            <p x-show="consultUrl" x-cloak class="small mb-2" role="status"><a :href="consultUrl">Consultar estado antes de reintentar</a></p>
            <?php if (is_array($attendancePolicyFeedback ?? null)): ?>
                <div class="alert alert-<?= ($attendancePolicyFeedback['type'] ?? '') === 'success' ? 'success' : 'warning' ?> py-2" role="status"><?= ($attendancePolicyFeedback['type'] ?? '') === 'success' ? 'La configuración se guardó y quedó confirmada.' : $esc($attendancePolicyFeedback['message'] ?? 'No fue posible confirmar la configuración.') ?></div>
            <?php endif; ?>
            <?php if (($selectedWorkplaceId ?? null) === null): ?>
                <p class="small text-muted mb-0">Selecciona una localidad autorizada para consultar la configuración.</p>
            <?php elseif (empty($canReadAttendancePolicy)): ?>
                <p class="small text-muted mb-0">No tienes permiso para consultar la configuración de esta localidad.</p>
            <?php else: ?>
                <?php if ($scheduledPolicyScopeMismatch): ?>
                    <div class="alert alert-warning py-2" role="status">No se muestra la próxima configuración porque la respuesta no confirma la localidad seleccionada.</div>
                <?php endif; ?>

                <div class="row g-3">
                    <template x-if="current">
                        <div :class="next ? 'col-12 col-xl-6' : 'col-12'">
                            <div class="border rounded-3 p-3 h-100 bg-body">
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pb-3 mb-3 border-bottom">
                                    <div class="d-flex flex-wrap align-items-center gap-2">
                                        <span class="badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 bg-primary-subtle border border-primary-subtle text-body-emphasis"><i class="ti ti-circle-check text-primary" aria-hidden="true"></i>Configuración vigente</span>
                                        <span class="small text-body-secondary">Versión <strong class="text-body" x-text="current?.policy_version || '—'"></strong> · Vigente desde <strong class="text-body" x-text="current?.effective_from_local_date || '—'"></strong></span>
                                    </div>
                                    <span class="small text-body-secondary" x-show="current?.timezone_id"><i class="ti ti-world me-1" aria-hidden="true"></i><span x-text="formatTimezone(current?.timezone_id)"></span></span>
                                </div>
                                <div class="row g-3 align-items-stretch">
                                    <div :class="next ? 'col-12' : 'col-12 col-lg-7'">
                                        <div class="row row-cols-1 row-cols-sm-3 g-2 h-100">
                                            <div class="col">
                                                <div class="bg-primary-subtle border border-primary-subtle rounded-3 p-3 h-100 d-flex flex-column justify-content-between">
                                                    <span class="small fw-semibold text-primary">Tolerancia</span>
                                                    <div class="fs-5 fw-bold text-primary mt-1"><span x-text="current?.retardo_tolerance_minutes ?? '—'"></span> <span class="fs-6 fw-normal">min</span></div>
                                                </div>
                                            </div>
                                            <div class="col">
                                                <div class="bg-primary-subtle border border-primary-subtle rounded-3 p-3 h-100 d-flex flex-column justify-content-between">
                                                    <span class="small fw-semibold text-primary">Plazo de incidencias</span>
                                                    <div class="fs-5 fw-bold text-primary mt-1"><span x-text="current?.incidence_deadline_days ?? '—'"></span> <span class="fs-6 fw-normal">días</span></div>
                                                </div>
                                            </div>
                                            <div class="col">
                                                <div class="bg-body-tertiary border rounded-3 p-3 h-100 d-flex flex-column justify-content-between">
                                                    <span class="small fw-semibold text-body-secondary">Umbral de posible falta</span>
                                                    <div class="fs-6 fw-semibold text-body mt-1" x-text="current?.possible_absence_threshold_minutes == null ? 'Sin configurar' : current.possible_absence_threshold_minutes + ' min'"></div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div :class="next ? 'col-12' : 'col-12 col-lg-5'">
                                        <div class="bg-body-tertiary border rounded-3 p-3 h-100">
                                            <h3 class="h6 mb-2 d-flex align-items-center gap-2"><i class="ti ti-clock-check text-primary" aria-hidden="true"></i>Clasificación automática de marcaciones</h3>
                                            <dl class="row mb-0 small g-1">
                                                <dt class="col-7 fw-normal text-body-secondary">Entrada anticipada permitida</dt>
                                                <dd class="col-5 text-end fw-semibold text-body mb-1" x-text="current?.early_entry_allowed_minutes == null ? 'No configurado' : current.early_entry_allowed_minutes + ' min'"></dd>
                                                <dt class="col-7 fw-normal text-body-secondary">Intervalo de repetición</dt>
                                                <dd class="col-5 text-end fw-semibold text-body mb-1" x-text="current?.duplicate_punch_window_minutes == null ? 'No configurado' : current.duplicate_punch_window_minutes + ' min'"></dd>
                                                <dt class="col-7 fw-normal text-body-secondary">Ventana prioritaria de salida</dt>
                                                <dd class="col-5 text-end fw-semibold text-body mb-0" x-text="current?.exit_priority_window_minutes == null ? 'No configurado' : current.exit_priority_window_minutes + ' min'"></dd>
                                            </dl>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </template>
                    <template x-if="next">
                        <div :class="current ? 'col-12 col-xl-6' : 'col-12'">
                            <div class="border rounded-3 p-3 h-100 bg-body">
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pb-3 mb-3 border-bottom">
                                    <div class="d-flex flex-wrap align-items-center gap-2">
                                        <span class="badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 bg-info-subtle border border-info-subtle text-body-emphasis"><i class="ti ti-clock text-info" aria-hidden="true"></i>Próxima configuración</span>
                                        <span class="small text-body-secondary">Versión <strong class="text-body" x-text="next?.policy_version || '—'"></strong> · Inicia el <strong class="text-body" x-text="next?.effective_from_local_date || '—'"></strong></span>
                                    </div>
                                    <span class="small text-body-secondary" x-show="next?.timezone_id"><i class="ti ti-world me-1" aria-hidden="true"></i><span x-text="formatTimezone(next?.timezone_id)"></span></span>
                                </div>
                                <div class="row g-3 align-items-stretch">
                                    <div :class="current ? 'col-12' : 'col-12 col-lg-7'">
                                        <div class="row row-cols-1 row-cols-sm-3 g-2 h-100">
                                            <div class="col">
                                                <div class="bg-primary-subtle border border-primary-subtle rounded-3 p-3 h-100 d-flex flex-column justify-content-between">
                                                    <span class="small fw-semibold text-primary">Tolerancia</span>
                                                    <div class="fs-5 fw-bold text-primary mt-1"><span x-text="next?.retardo_tolerance_minutes ?? '—'"></span> <span class="fs-6 fw-normal">min</span></div>
                                                </div>
                                            </div>
                                            <div class="col">
                                                <div class="bg-primary-subtle border border-primary-subtle rounded-3 p-3 h-100 d-flex flex-column justify-content-between">
                                                    <span class="small fw-semibold text-primary">Plazo de incidencias</span>
                                                    <div class="fs-5 fw-bold text-primary mt-1"><span x-text="next?.incidence_deadline_days ?? '—'"></span> <span class="fs-6 fw-normal">días</span></div>
                                                </div>
                                            </div>
                                            <div class="col">
                                                <div class="bg-body-tertiary border rounded-3 p-3 h-100 d-flex flex-column justify-content-between">
                                                    <span class="small fw-semibold text-body-secondary">Umbral de posible falta</span>
                                                    <div class="fs-6 fw-semibold text-body mt-1" x-text="next?.possible_absence_threshold_minutes == null ? 'Sin configurar' : next.possible_absence_threshold_minutes + ' min'"></div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div :class="current ? 'col-12' : 'col-12 col-lg-5'">
                                        <div class="bg-body-tertiary border rounded-3 p-3 h-100">
                                            <h3 class="h6 mb-2 d-flex align-items-center gap-2"><i class="ti ti-clock-check text-primary" aria-hidden="true"></i>Clasificación automática de marcaciones</h3>
                                            <dl class="row mb-0 small g-1">
                                                <dt class="col-7 fw-normal text-body-secondary">Entrada anticipada permitida</dt>
                                                <dd class="col-5 text-end fw-semibold text-body mb-1" x-text="next?.early_entry_allowed_minutes == null ? 'No configurado' : next.early_entry_allowed_minutes + ' min'"></dd>
                                                <dt class="col-7 fw-normal text-body-secondary">Intervalo de repetición</dt>
                                                <dd class="col-5 text-end fw-semibold text-body mb-1" x-text="next?.duplicate_punch_window_minutes == null ? 'No configurado' : next.duplicate_punch_window_minutes + ' min'"></dd>
                                                <dt class="col-7 fw-normal text-body-secondary">Ventana prioritaria de salida</dt>
                                                <dd class="col-5 text-end fw-semibold text-body mb-0" x-text="next?.exit_priority_window_minutes == null ? 'No configurado' : next.exit_priority_window_minutes + ' min'"></dd>
                                            </dl>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </template>
                    <template x-if="!current && !next">
                        <div class="col-12">
                            <?php if ($canInitializeAttendancePolicy): ?>
                                <p class="alert alert-info py-2 mb-0" role="status">Configuración inicial pendiente.</p>
                            <?php elseif (($attendancePolicyState['status'] ?? '') === 'LEGACY_UNVERSIONED'): ?>
                                <p class="alert alert-info py-2 mb-0" role="status">Aún no hay una configuración de asistencia vigente para esta localidad.</p>
                            <?php elseif (!in_array(($attendancePolicyState['status'] ?? ''), ['VERSIONED', 'LEGACY_UNVERSIONED'], true)): ?>
                                <p class="alert alert-warning py-2 mb-0" role="status">
                                    No fue posible consultar la configuración persistida para esta localidad. No se muestran valores como confirmados.
                                </p>
                            <?php else: ?>
                                <p class="alert alert-info py-2 mb-0" role="status">Aún no hay una configuración registrada para esta localidad.</p>
                            <?php endif; ?>
                        </div>
                    </template>
                </div>

                <?php if ($resolvedPolicyEditState === 'available' && $policyCanRenderEditor): ?>
                    <div class="alert alert-success py-2 mt-3 mb-0 d-flex align-items-center gap-2 small" role="status" data-attendance-policy-edit-state="available">
                        <i class="ti ti-circle-check fs-5 flex-shrink-0" aria-hidden="true"></i>
                        <span><strong>Edición disponible.</strong> Puedes programar una nueva versión sin modificar las vigencias anteriores.</span>
                    </div>
                <?php elseif ($resolvedPolicyEditState === 'permission_denied' && !$canInitializeAttendancePolicy): ?>
                    <div class="alert alert-info py-2 mt-3 mb-0 d-flex align-items-center gap-2 small" role="status" data-attendance-policy-edit-state="permission_denied">
                        <i class="ti ti-lock fs-5 flex-shrink-0" aria-hidden="true"></i>
                        <span><strong>Solo consulta.</strong> Tu perfil puede ver estas reglas, pero no cuenta con permiso de edición.</span>
                    </div>
                <?php elseif ($resolvedPolicyEditState === 'demo_mode'): ?>
                    <div class="alert alert-secondary py-2 mt-3 mb-0 d-flex align-items-center gap-2 small" role="status" data-attendance-policy-edit-state="demo_mode">
                        <i class="ti ti-eye fs-5 flex-shrink-0" aria-hidden="true"></i>
                        <span><strong>Modo demostración.</strong> La edición está deshabilitada en esta vista de prueba.</span>
                    </div>
                <?php elseif ($resolvedPolicyEditState === 'configuration_unavailable'): ?>
                    <div class="alert alert-warning py-2 mt-3 mb-0 d-flex align-items-center gap-2 small" role="status" data-attendance-policy-edit-state="configuration_unavailable">
                        <i class="ti ti-alert-triangle fs-5 flex-shrink-0" aria-hidden="true"></i>
                        <span><strong>Configuración no disponible.</strong> No fue posible confirmar las reglas actuales; la edición permanece bloqueada hasta restablecer la consulta.</span>
                    </div>
                <?php elseif ($resolvedPolicyEditState === 'schema_pending'): ?>
                    <div class="alert alert-warning py-2 mt-3 mb-0 d-flex align-items-center gap-2 small" role="status" data-attendance-policy-edit-state="schema_pending">
                        <i class="ti ti-clock-exclamation fs-5 flex-shrink-0" aria-hidden="true"></i>
                        <span><strong>Edición temporalmente bloqueada.</strong> Tu perfil tiene permiso de edición, pero este entorno aún requiere una actualización administrativa para guardar nuevas versiones.</span>
                    </div>
                <?php elseif ($resolvedPolicyEditState === 'schema_unavailable'): ?>
                    <div class="alert alert-warning py-2 mt-3 mb-0 d-flex align-items-center gap-2 small" role="status" data-attendance-policy-edit-state="schema_unavailable">
                        <i class="ti ti-alert-circle fs-5 flex-shrink-0" aria-hidden="true"></i>
                        <span><strong>Configuración no disponible.</strong> No fue posible verificar la disponibilidad del servicio; la edición permanece bloqueada por seguridad.</span>
                    </div>
                <?php elseif ($resolvedPolicyEditState === 'writer_cut_closed'): ?>
                    <div class="alert alert-info py-2 mt-3 mb-0 d-flex align-items-center gap-2 small" role="status" data-attendance-policy-edit-state="writer_cut_closed">
                        <i class="ti ti-shield-lock fs-5 flex-shrink-0" aria-hidden="true"></i>
                        <span><strong>Edición temporalmente bloqueada.</strong> Tu perfil tiene permiso de edición, pero el guardado de nuevas versiones aún no está habilitado en este entorno.</span>
                    </div>
                <?php endif; ?>

                <details class="mt-3 border rounded-3 bg-body-tertiary px-3 py-2" x-show="history.length" x-cloak>
                    <summary class="fw-semibold small text-body cursor-pointer">
                        <i class="ti ti-history text-primary me-1" aria-hidden="true"></i>Historial de versiones (<span x-text="history.length"></span>)
                    </summary>
                    <div class="table-responsive mt-2">
                        <table class="table table-sm table-striped table-bordered align-middle mb-0" data-portal-table-selection="false">
                            <thead class="table-light">
                                <tr><th>Versión</th><th>Vigencia</th><th>Tolerancia</th><th>Umbral posible falta</th><th>Plazo incidencias</th><th>Entrada anticipada</th><th>Repetición</th><th>Salida prioritaria</th></tr>
                            </thead>
                            <tbody>
                                <template x-for="item in history" :key="item.id">
                                    <tr><td x-text="item.policy_version"></td><td x-text="item.effective_from_local_date"></td><td x-text="item.retardo_tolerance_minutes"></td><td x-text="item.possible_absence_threshold_minutes ?? 'Sin configurar'"></td><td x-text="item.incidence_deadline_days"></td><td x-text="item.early_entry_allowed_minutes ?? 'Sin configurar'"></td><td x-text="item.duplicate_punch_window_minutes ?? 'Sin configurar'"></td><td x-text="item.exit_priority_window_minutes ?? 'Sin configurar'"></td></tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                </details>

                <div class="mt-4" id="incidence-authorization-rules">
                    <h3 class="h6 mb-1">Autorización de incidencias</h3>
                    <p class="small text-muted mb-2">Reglas vigentes y próximas sobre qué tipos de incidencia requieren autorización administrativa.</p>
                    <?php if (($persistedIncidencePolicyData['status'] ?? '') === 'ready'): ?>
                        <?php $incidenceRuleLabels = [
                            'AUTHORIZED_LATENESS' => 'Retardo autorizado',
                            'AUTHORIZED_EARLY_DEPARTURE' => 'Salida anticipada autorizada',
                            'VACATION' => 'Vacaciones',
                            'PERMISSION' => 'Permiso',
                            'DISABILITY' => 'Incapacidad',
                        ];
                        if ((is_array($persistedIncidenceRules) && array_key_exists('OFFICIAL_MISSION', $persistedIncidenceRules))
                            || (is_array($nextPersistedIncidenceRules) && array_key_exists('OFFICIAL_MISSION', $nextPersistedIncidenceRules))) {
                            $incidenceRuleLabels['OFFICIAL_MISSION'] = 'Comisión oficial (histórico)';
                        } ?>
                        <div class="table-responsive">
                            <table class="table table-sm table-striped table-bordered align-middle mb-0" data-portal-table-selection="false">
                                <thead class="table-light">
                                    <tr>
                                        <th scope="col">Tipo</th>
                                        <th scope="col">Vigente<?= is_array($persistedIncidencePolicyData['policy'] ?? null) ? ' · versión ' . (int) ($persistedIncidencePolicyData['policy']['policy_version'] ?? 0) . ' · desde ' . $esc($persistedIncidencePolicyData['policy']['effective_from_local_date'] ?? '') : '' ?></th>
                                        <th scope="col">Próxima<?= $nextPersistedIncidencePolicy !== null ? ' · versión ' . (int) ($nextPersistedIncidencePolicy['policy_version'] ?? 0) . ' · desde ' . $esc($nextPersistedIncidencePolicy['effective_from_local_date'] ?? '') : '' ?></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($incidenceRuleLabels as $ruleCode => $ruleLabel): ?>
                                        <tr><th scope="row"><?= $esc($ruleLabel) ?></th>
                                            <td><?= is_array($persistedIncidencePolicyData['policy'] ?? null)
                                                ? (is_array($persistedIncidenceRules) && array_key_exists($ruleCode, $persistedIncidenceRules) ? (!empty($persistedIncidenceRules[$ruleCode]) ? 'Sí' : 'No') : 'Sin configurar')
                                                : 'Sin política vigente' ?></td>
                                            <td><?= $nextPersistedIncidencePolicy === null ? 'No programada'
                                                : (is_array($nextPersistedIncidenceRules) && array_key_exists($ruleCode, $nextPersistedIncidenceRules) ? (!empty($nextPersistedIncidenceRules[$ruleCode]) ? 'Sí' : 'No') : 'Sin configurar') ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php elseif (($persistedIncidencePolicyData['status'] ?? '') === 'not_configured'): ?>
                        <p class="alert alert-info py-2 mb-0" role="status">Aún no hay reglas de autorización registradas para esta localidad.</p>
                    <?php elseif (($persistedIncidencePolicyData['status'] ?? '') === 'permission_denied'): ?>
                        <p class="small text-muted mb-0">No tienes permiso para consultar estas reglas.</p>
                    <?php else: ?>
                        <p class="alert alert-warning py-2 mb-0" role="status">No fue posible consultar las reglas de autorización de incidencias en este momento.</p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ($policyCanRenderEditor): ?>
                <?php
                    $ruleLabelsForEditor = [
                        'AUTHORIZED_LATENESS' => 'Retardo autorizado',
                        'AUTHORIZED_EARLY_DEPARTURE' => 'Salida anticipada autorizada',
                        'VACATION' => 'Vacaciones', 'PERMISSION' => 'Permiso',
                        'DISABILITY' => 'Incapacidad',
                    ];
                    $missingPolicySetupLabels = array_map(
                        static fn(string $type): string => $ruleLabelsForEditor[$type] ?? $type,
                        $missingIncidenceRuleTypes
                    );
                    if ($latestPolicyThreshold === null) $missingPolicySetupLabels[] = 'Umbral de posible falta';
                    $latestPolicyVersionNumber = (int) ($latestPersistedIncidencePolicy['policy_version'] ?? 0);
                    $policyEditorBlocked = in_array($policyRuleSetupState, ['first_policy', 'incomplete'], true)
                        && $missingIncidenceRuleTypes !== [] && !$canEditIncidenceAuthorizationRules;
                ?>
                <div class="modal fade" id="attendance-policy-edit-modal" tabindex="-1" aria-labelledby="attendance-policy-edit-title" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
                    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
                        <form class="modal-content" method="post" action="/departamento-operativo/recursos-humanos/checador/configuracion/politica-asistencia"
                            aria-label="<?= $esc($policyEditorTitle) ?> de asistencia" x-data="attendancePolicyEditor()" @submit.prevent="submit($event)" @attendance-policy-error.window="error = $event.detail.message; consultUrl = $event.detail.consultUrl || ''" @attendance-policy-modal-reset.window="resetForm()"
                            data-incidence-rule-edit-allowed="<?= $canEditIncidenceAuthorizationRules ? '1' : '0' ?>"
                            data-policy-rule-state="<?= $esc($policyRuleSetupState) ?>"
                            data-latest-policy-version="<?= $latestPolicyVersionNumber ?>">
                            <div class="modal-header bg-primary">
                                <h4 class="modal-title text-white" id="attendance-policy-edit-title"><i class="ti ti-edit me-1" aria-hidden="true"></i><?= $esc($policyEditorTitle) ?></h4>
                                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                            </div>
                            <input type="hidden" name="_csrf_token" value="<?= $esc(\App\Core\CsrfToken::token()) ?>">
                            <input type="hidden" name="workplace_id" value="<?= (int) ($selectedWorkplaceId ?? 0) ?>">
                            <input type="hidden" name="idempotency_key" value="<?= $esc(($attendancePolicyFeedback['retry_idempotency_key'] ?? '') ?: ($attendancePolicyIdempotencyKey ?? '')) ?>">
                            <?php if ($canInitializeAttendancePolicy): ?>
                                <input type="hidden" name="initialize_policy" value="1">
                            <?php endif; ?>
                            <div class="modal-body">
                                <p class="small text-body-secondary">Zona horaria: <?= $esc($formatTimezoneLabel($attendancePolicy['timezone_id'] ?? '')) ?></p>
                                <div class="alert alert-danger py-2" x-show="error" x-cloak role="alert" x-text="error"></div>
                                <p x-show="consultUrl" x-cloak class="small mb-2" role="status"><a :href="consultUrl">Consultar estado antes de reintentar</a></p>
                                <?php if ($policyRuleSetupState === 'first_policy'): ?>
                                    <div class="alert alert-info py-2" role="status">Primera configuración: captura las cinco reglas de autorización y el umbral de posible falta. No hay valores predeterminados.</div>
                                <?php elseif ($policyRuleSetupState === 'incomplete'): ?>
                                    <div class="alert <?= $policyEditorBlocked ? 'alert-danger' : 'alert-warning' ?> py-2" role="status">
                                        <strong>Configuración vigente incompleta<?= $latestPolicyVersionNumber > 0 ? ' · versión ' . $latestPolicyVersionNumber : '' ?>.</strong>
                                        Faltan: <?= $esc(implode(', ', $missingPolicySetupLabels)) ?>.
                                        <?php if ($policyEditorBlocked): ?>Tu usuario no tiene el permiso efectivo para completar las reglas de incidencias. Se requiere Dirección autorizada; no se enviará ningún cambio.<?php else: ?>Completa los campos pendientes antes de crear una nueva versión.<?php endif; ?>
                                    </div>
                                <?php elseif ($policyRuleSetupState === 'unavailable'): ?>
                                    <div class="alert alert-warning py-2" role="status">No se pudo verificar la política vigente. Actualiza la consulta antes de editar.</div>
                                <?php endif; ?>
                                <div class="row g-3">
                                    <div class="col-12 col-md-4">
                                        <label class="form-label" for="attendance-policy-effective-from">Fecha de vigencia</label>
                                        <input class="form-control" type="date" id="attendance-policy-effective-from" name="effective_from_local_date" min="<?= $esc($attendancePolicyEffectiveFrom ?? '') ?>" value="<?= $canInitializeAttendancePolicy ? '' : $esc($attendancePolicyFormValues['effective_from_local_date'] ?? ($attendancePolicyEffectiveFrom ?? '')) ?>" required>
                                        <div class="invalid-feedback" x-show="fieldErrors.effective_from_local_date" x-text="fieldErrors.effective_from_local_date" role="status"></div>
                                    </div>
                                    <div class="col-12 col-md-4">
                                        <label class="form-label" for="attendance-policy-tolerance">Tolerancia (minutos)</label>
                                        <input class="form-control" :class="fieldErrors.retardo_tolerance_minutes ? 'is-invalid' : ''" :aria-invalid="fieldErrors.retardo_tolerance_minutes ? 'true' : 'false'" type="number" id="attendance-policy-tolerance" name="retardo_tolerance_minutes" min="0" max="120" step="1" value="<?= $esc($attendancePolicyFormValues['retardo_tolerance_minutes'] ?? '') ?>" required>
                                        <div class="invalid-feedback" x-show="fieldErrors.retardo_tolerance_minutes" x-text="fieldErrors.retardo_tolerance_minutes" role="status"></div>
                                    </div>
                                    <div class="col-12 col-md-4">
                                        <label class="form-label" for="attendance-policy-deadline">Plazo de incidencias (días naturales)</label>
                                        <input class="form-control" :class="fieldErrors.incidence_deadline_days ? 'is-invalid' : ''" :aria-invalid="fieldErrors.incidence_deadline_days ? 'true' : 'false'" type="number" id="attendance-policy-deadline" name="incidence_deadline_days" min="0" max="30" step="1" value="<?= $esc($attendancePolicyFormValues['incidence_deadline_days'] ?? '') ?>" required>
                                        <div class="invalid-feedback" x-show="fieldErrors.incidence_deadline_days" x-text="fieldErrors.incidence_deadline_days" role="status"></div>
                                    </div>
                                    <div class="col-12 col-md-6">
                                        <label class="form-label" for="attendance-policy-possible-absence">Umbral de posible falta (minutos) <span class="text-danger" aria-hidden="true">*</span></label>
                                        <input class="form-control" :class="fieldErrors.possible_absence_threshold_minutes ? 'is-invalid' : ''" :aria-invalid="fieldErrors.possible_absence_threshold_minutes ? 'true' : 'false'" type="number" id="attendance-policy-possible-absence" name="possible_absence_threshold_minutes" min="1" step="1" value="<?= $esc($attendancePolicyFormValues['possible_absence_threshold_minutes'] ?? '') ?>" required>
                                        <div class="invalid-feedback" x-show="fieldErrors.possible_absence_threshold_minutes" x-text="fieldErrors.possible_absence_threshold_minutes" role="status"></div>
                                        <p class="small text-muted mb-1">Tiempo contado desde la hora programada de entrada para mostrar una posible falta. No genera una falta administrativa.</p>
                                        <p class="small text-muted mb-0">Requerido para esta configuración. Define el umbral; no se asigna un valor automático.</p>
                                    </div>
                                    <div class="col-12">
                                        <h5 class="h6 mb-2">Clasificación automática de marcaciones para la nueva versión</h5>
                                        <div class="row g-3">
                                            <div class="col-12 col-md-4"><label class="form-label" for="policy-early">Entrada anticipada permitida (minutos)</label><input id="policy-early" class="form-control" type="number" min="0" max="10" step="1" name="early_entry_allowed_minutes" :value="(next || current)?.early_entry_allowed_minutes ?? ''" required><p class="small text-muted mb-0">Minutos antes del horario de entrada.</p></div>
                                            <div class="col-12 col-md-4"><label class="form-label" for="policy-duplicate">Intervalo de repetición (minutos)</label><input id="policy-duplicate" class="form-control" type="number" min="1" max="10" step="1" name="duplicate_punch_window_minutes" :value="(next || current)?.duplicate_punch_window_minutes ?? ''" required><p class="small text-muted mb-0">Ventana para identificar marcaciones repetidas.</p></div>
                                            <div class="col-12 col-md-4"><label class="form-label" for="policy-exit">Ventana prioritaria de salida (minutos)</label><input id="policy-exit" class="form-control" type="number" min="30" max="120" step="1" name="exit_priority_window_minutes" :value="(next || current)?.exit_priority_window_minutes ?? ''" required><p class="small text-muted mb-0">Ventana previa al término del turno.</p></div>
                                        </div>
                                    </div>
                                    <div class="col-12">
                                        <h5 class="h6">Autorización de incidencias</h5>
                                        <p class="small text-body-secondary"><?= $canInitializeAttendancePolicy ? 'Define las cinco reglas iniciales.' : 'Dirección autorizada puede modificar las cinco reglas.' ?> Aplican a partir de la fecha de vigencia seleccionada. Comisión oficial conserva su tratamiento histórico.</p>
                                        <div class="table-responsive">
                                            <table class="table table-sm table-bordered align-middle mb-0" data-portal-table-selection="false">
                                                <thead><tr><th>Tipo de incidencia</th><th>Requiere autorización de Dirección</th></tr></thead>
                                                <tbody>
                                                    <?php foreach ($ruleLabelsForEditor as $type => $label): ?>
                                                        <?php $fieldErrorKey = 'rule_' . $type; ?>
                                                        <tr><th scope="row"><?= $esc($label) ?></th><td><select class="form-select form-select-sm" :class="fieldErrors['<?= $esc($fieldErrorKey) ?>'] ? 'is-invalid' : ''" :aria-invalid="fieldErrors['<?= $esc($fieldErrorKey) ?>'] ? 'true' : 'false'" name="incidence_authorization_rules[<?= $esc($type) ?>]" @change="clearFieldError('<?= $esc($fieldErrorKey) ?>')" <?= $canEditIncidenceAuthorizationRules ? 'required' : 'disabled aria-disabled="true"' ?>>
                                                            <option value="" <?= !array_key_exists($type, $incidenceRulesEditorValues) ? 'selected' : '' ?>>Sin configurar</option>
                                                            <option value="0" <?= array_key_exists($type, $incidenceRulesEditorValues) && $incidenceRulesEditorValues[$type] === false ? 'selected' : '' ?>>No</option>
                                                            <option value="1" <?= array_key_exists($type, $incidenceRulesEditorValues) && $incidenceRulesEditorValues[$type] === true ? 'selected' : '' ?>>Sí</option>
                                                        </select></td></tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                    <?php if ($canInitializeAttendancePolicy): ?>
                                        <div class="col-12">
                                            <label class="form-label" for="attendance-policy-initialization-reason">Motivo de la configuración inicial</label>
                                            <textarea class="form-control" id="attendance-policy-initialization-reason" name="initialization_reason" rows="2" minlength="5" maxlength="200" required></textarea>
                                        </div>
                                    <?php endif; ?>
                                    <div class="col-12">
                                        <div class="form-check">
                                            <input class="form-check-input" type="checkbox" id="attendance-policy-confirm" name="confirm_policy" value="1" required>
                                            <label class="form-check-label" for="attendance-policy-confirm">Confirmo estos valores para la localidad seleccionada.</label>
                                            <div class="invalid-feedback d-block" x-show="fieldErrors.confirm_policy" x-text="fieldErrors.confirm_policy" role="status"></div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <span class="small text-muted me-auto" x-show="loading" role="status">Guardando cambios…</span>
                                <button type="button" class="btn btn-light border text-body fw-semibold" data-bs-dismiss="modal" :disabled="loading"><i class="ti ti-x me-1" aria-hidden="true"></i>Cancelar</button>
                                <button type="submit" class="btn btn-primary fw-semibold" :disabled="loading || <?= $policyEditorBlocked ? 'true' : 'false' ?>"><i class="ti ti-device-floppy me-1" aria-hidden="true"></i><span x-text="loading ? 'Guardando…' : 'Guardar cambios'"></span></button>
                            </div>
                        </form>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </section>
    <?php endif; ?>
    </div>

    <!-- SECCIÓN 3B: CATÁLOGO DE PUESTOS -->
    <?php if ($canReadPositions): ?>
    <div x-show="activeSection === 'rules' && rulesTab === 'positions'" x-cloak>
        <section class="card border shadow-sm mb-4" id="people-positions" aria-labelledby="people-positions-heading"
            x-data="m11PositionCatalog()" data-position-items="<?= $positionItemsJson ?>"
            data-save-url="/departamento-operativo/recursos-humanos/checador/configuracion/puestos"
            data-workplace-id="<?= $selectedWorkplaceId !== null ? (int) $selectedWorkplaceId : '' ?>"
            data-csrf-token="<?= $esc(\App\Core\CsrfToken::token()) ?>">
            <div class="card-header bg-primary text-white d-flex align-items-center gap-1 gap-md-3">
                <span class="rounded-circle bg-white text-primary d-inline-flex align-items-center justify-content-center p-2" aria-hidden="true"><i class="ti ti-users fs-5"></i></span>
                <div>
                    <h2 class="h5 mb-0 text-white" id="people-positions-heading">Personal y puestos</h2>
                    <span class="small text-white-50">Catálogo institucional</span>
                </div>
                <?php if ($canReadPositions && !empty($canEditPositionCatalog) && !empty($m11ConfigurationPostEnabled) && ($demoMode ?? false) !== true): ?>
                    <button type="button" class="btn btn-light btn-sm text-primary ms-auto fw-semibold" @click="openCreate()">
                        <i class="ti ti-plus me-1" aria-hidden="true"></i>Nuevo
                    </button>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <?php if ($canReadPositions && ($positions['status'] ?? '') === 'current_catalog'): ?>
                    <?php if (empty($canEditPositionCatalog)): ?>
                        <p class="small text-body-secondary mb-3">Solo consulta. Tu perfil no cuenta con permiso para editar puestos.</p>
                    <?php elseif (($demoMode ?? false) === true): ?>
                        <p class="small text-body-secondary mb-3">Modo demostración. La edición de puestos está deshabilitada.</p>
                    <?php elseif (empty($m11ConfigurationPostEnabled)): ?>
                        <p class="small text-body-secondary mb-3">Edición temporalmente bloqueada en este entorno.</p>
                    <?php endif; ?>
                    <div class="datatables">
                        <div class="table-responsive">
                            <table id="m11-position-table" class="table table-sm table-striped table-bordered align-middle mb-0 w-100 portal-table" data-portal-table-selection="false">
                                <thead>
                                    <tr>
                                        <th scope="col">Puesto</th>
                                        <th scope="col" class="text-center align-middle"><span class="visually-hidden">Acciones</span><i class="ti ti-dots-vertical fs-6" aria-hidden="true"></i></th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                    </div>
                <?php elseif (!$canReadPositions): ?>
                    <p class="small text-muted mb-0">El catálogo institucional está disponible únicamente para Dirección de Operaciones.</p>
                <?php else: ?>
                    <p class="small text-muted mb-0">Catálogo de puestos: <?= $esc($labelForStatus((string) ($positions['status'] ?? ''))) ?>.</p>
                <?php endif; ?>
                <?php if ($canReadPositions && !empty($canEditPositionCatalog) && !empty($m11ConfigurationPostEnabled) && ($demoMode ?? false) !== true): ?>
                    <div class="alert alert-danger py-2 mt-3 mb-0" role="alert" x-show="error" x-cloak x-text="error"></div>
                    <div class="alert alert-success py-2 mt-3 mb-0" role="status" x-show="success" x-cloak x-text="success"></div>

                    <div class="modal fade" id="m11-position-modal" tabindex="-1" aria-labelledby="m11-position-modal-title" aria-hidden="true"
                        data-bs-backdrop="static" data-bs-keyboard="false" @m11-position-edit.window="openEdit($event.detail)">
                        <div class="modal-dialog modal-md modal-dialog-centered modal-dialog-scrollable">
                            <div class="modal-content">
                                <div class="modal-header bg-primary">
                                    <h4 class="modal-title text-white" id="m11-position-modal-title" x-text="mode === 'create' ? 'Nuevo puesto' : 'Editar puesto'"></h4>
                                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar" :disabled="loading"></button>
                                </div>
                                <div class="modal-body">
                                    <label class="form-label" for="m11-position-name">Nombre</label>
                                    <input class="form-control" id="m11-position-name" type="text" maxlength="100" required
                                        x-model="name" @input="fieldError = ''; error = ''" :class="fieldError ? 'is-invalid' : ''"
                                        :disabled="loading" autocomplete="off">
                                    <div class="invalid-feedback" x-show="fieldError" x-text="fieldError"></div>
                                    <div class="text-danger small mt-2" role="alert" x-show="error" x-text="error"></div>
                                </div>
                                <div class="modal-footer">
                                    <button type="button" class="btn btn-light border text-body fw-semibold" data-bs-dismiss="modal" :disabled="loading">
                                        <i class="ti ti-x me-1" aria-hidden="true"></i>Cancelar
                                    </button>
                                    <button type="button" class="btn btn-primary fw-semibold" @click="save()" :disabled="loading">
                                        <i class="ti ti-check me-1" aria-hidden="true"></i><span x-text="loading ? 'Guardando…' : 'Guardar'"></span>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    </div>
    <?php endif; ?>

    <!-- SECCIÓN 6: LECTORES BIOMÉTRICOS (VINCULACIÓN, PIN Y COMPATIBILIDAD HEREDADA SEPARADAS EN PESTAÑAS) -->
    <div x-show="activeSection === 'readers'" x-cloak>
    <?php if ($isDepartmentWithoutReader): ?>
        <p class="small text-muted mb-3" role="status">Perfil del lector: No aplica a esta localidad.</p>
    <?php else: ?>
    <section class="mb-4" id="reader-access" aria-labelledby="reader-access-heading"
        x-data="m11ReaderProfile()"
        data-reader-profiles="<?= $readerProfileItemsJson ?>"
        data-save-url="/departamento-operativo/recursos-humanos/checador/configuracion/perfiles-lector"
        data-workplace-id="<?= (int) ($selectedWorkplaceId ?? 0) ?>"
        data-csrf-token="<?= $esc(\App\Core\CsrfToken::token()) ?>">

        <!-- Sub-pestaña 1 (principal): Vinculación e inventario consolidados -->
        <div class="card border shadow-sm mb-4" x-show="readersTab === 'devices'" id="m11-reader-link"
            x-data="m11DeviceLink()"
            data-devices="<?= $policyJson($deviceLinkItems) ?>"
            data-timezone="<?= $esc($configLocalTimezone) ?>"
            data-generate-url="/departamento-operativo/recursos-humanos/checador/configuracion/vinculacion-lector/generar"
            data-revoke-url="/departamento-operativo/recursos-humanos/checador/configuracion/vinculacion-lector/revocar"
            data-workplace-id="<?= (int) ($selectedWorkplaceId ?? 0) ?>"
            data-csrf-token="<?= $esc(\App\Core\CsrfToken::token()) ?>">
            <div class="card-header bg-primary text-white d-flex align-items-center gap-3">
                <span class="rounded-circle bg-white text-primary d-inline-flex align-items-center justify-content-center p-2" aria-hidden="true"><i class="ti ti-link fs-5"></i></span>
                <div>
                    <h2 class="h5 mb-0 text-white">Lectores biométricos de la estación</h2>
                    <span class="small text-white-50">Vinculación, autorización biométrica, estado del lector y última comunicación</span>
                </div>
            </div>
            <div class="card-body">
                <div class="alert alert-danger py-2 mb-3" role="alert" x-show="error" x-cloak x-text="error"></div>
                <div class="alert alert-success py-2 mb-3" role="status" x-show="success" x-cloak x-text="success"></div>
                <?php if (($deviceLinkRead['status'] ?? '') === 'ready' && $deviceLinkItems !== []): ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-striped table-bordered align-middle mb-0" data-portal-table-selection="false">
                            <thead class="table-light">
                                <tr>
                                    <th scope="col">Lector</th>
                                    <th scope="col">Vinculación</th>
                                    <th scope="col">Biometría</th>
                                    <th scope="col">Estado del lector</th>
                                    <th scope="col">Última comunicación</th>
                                    <?php if ($canLinkDevice || $canManageDeviceLink): ?><th scope="col" class="text-end">Acciones</th><?php endif; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($deviceLinkItems as $linkItem): ?>
                                    <?php
                                    $linkDevice = is_array($linkItem['device'] ?? null) ? $linkItem['device'] : [];
                                    $linkStation = is_array($linkItem['station'] ?? null) ? $linkItem['station'] : [];
                                    $linkDeviceId = (int) ($linkDevice['id'] ?? 0);
                                    $invMatch = $deviceInventoryById[$linkDeviceId] ?? null;
                                    $linkStatus = (string) ($linkItem['link_status'] ?? 'UNKNOWN');
                                    $linkStatusLabel = match ($linkStatus) {
                                        'LINKED' => 'Vinculado', 'TOKEN_PENDING' => 'Código pendiente', 'CONFLICT' => 'Revisión requerida',
                                        default => 'Sin vincular',
                                    };
                                    $bioAuthorized = ($linkItem['biometric_grant_status'] ?? '') === 'AUTHORIZED';
                                    $persistedDeviceState = $deviceStatusLabel((string) ($linkDevice['persisted_status'] ?? ($invMatch['device']['persisted_status'] ?? '')));
                                    $assignmentText = is_array($invMatch) ? $assignmentStatusLabel((string) ($invMatch['assignment']['status'] ?? '')) : '';
                                    $lastLinkedLocal = $formatConfigLocalDateTime($linkItem['last_linked_at_utc'] ?? '');
                                    $pendingExpiryLocal = $formatConfigLocalDateTime($linkItem['pending_token_expires_at_utc'] ?? '');
                                    $lastCommLocal = is_array($invMatch) ? $formatConfigLocalDateTime($invMatch['last_communication']['last_server_received_at_utc'] ?? '') : '';
                                    $stationLabel = trim((string) ($linkStation['name'] ?? ''));
                                    $showDistinctStation = $stationLabel !== '' && mb_strtolower($stationLabel, 'UTF-8') !== mb_strtolower(trim((string) ($selectedWorkplaceName ?? '')), 'UTF-8');
                                    ?>
                                    <tr data-device-id="<?= $linkDeviceId ?>">
                                        <td>
                                            <span class="fw-semibold d-block"><?= $esc($linkDevice['name'] ?? 'Lector') ?></span>
                                            <?php if ($showDistinctStation): ?><span class="small text-body-secondary">Asignado a: <?= $esc($stationLabel) ?></span><?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 border <?= $linkStatus === 'LINKED' ? 'bg-success-subtle text-success border-success-subtle' : ($linkStatus === 'CONFLICT' ? 'bg-warning-subtle text-warning border-warning-subtle' : 'bg-body-secondary text-body') ?>"><?= $esc($linkStatusLabel) ?></span>
                                            <div class="small text-body-secondary mt-1"><?= $lastLinkedLocal !== '' ? 'Última: ' . $esc($lastLinkedLocal) : 'Sin vinculación previa' ?></div>
                                            <?php if ($pendingExpiryLocal !== ''): ?><div class="small text-body-secondary">Vence: <span data-pending-expiry><?= $esc($pendingExpiryLocal) ?></span></div><?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="badge rounded-pill fw-semibold border <?= $bioAuthorized ? 'bg-success-subtle text-success border-success-subtle' : 'bg-secondary-subtle text-secondary border-secondary-subtle' ?>">
                                                <?= $bioAuthorized ? 'Autorizada' : 'No autorizada' ?>
                                            </span>
                                        </td>
                                        <td>
                                            <span class="badge rounded-pill fw-semibold border <?= $persistedDeviceState === 'Activo' ? 'bg-primary-subtle text-primary border-primary-subtle' : 'bg-secondary-subtle text-secondary border-secondary-subtle' ?>">
                                                <?= $esc($persistedDeviceState) ?>
                                            </span>
                                            <?php if ($assignmentText !== ''): ?><div class="small text-body-secondary mt-1"><?= $esc($assignmentText) ?></div><?php endif; ?>
                                        </td>
                                        <td class="small text-nowrap"><?= $lastCommLocal !== '' ? $esc($lastCommLocal) : '<span class="text-body-secondary">Sin registro reciente</span>' ?></td>
                                        <?php if ($canLinkDevice || $canManageDeviceLink): ?>
                                            <td class="text-end">
                                                <div class="dropdown d-inline-block">
                                                    <button type="button" class="btn btn-sm btn-outline-primary fw-semibold dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" :disabled="loadingDevice === <?= $linkDeviceId ?>">
                                                        <span x-text="loadingDevice === <?= $linkDeviceId ?> ? 'Procesando…' : 'Acciones'"></span>
                                                    </button>
                                                    <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                                                        <?php if ($canLinkDevice): ?><li>
                                                            <button type="button" class="dropdown-item" @click="issue(<?= $linkDeviceId ?>)">
                                                                <i class="ti ti-link me-2 text-primary" aria-hidden="true"></i><?= $linkStatus === 'LINKED' ? 'Renovar vinculación' : ($pendingExpiryLocal !== '' ? 'Renovar código' : 'Generar código') ?>
                                                            </button>
                                                        </li><?php endif; ?>
                                                        <?php if ($canManageDeviceLink && ($linkStatus === 'LINKED' || $bioAuthorized || $pendingExpiryLocal !== '')): ?>
                                                            <li><hr class="dropdown-divider"></li>
                                                            <li>
                                                                <button type="button" class="dropdown-item text-danger" @click="revoke(<?= $linkDeviceId ?>)">
                                                                    <i class="ti ti-ban me-2" aria-hidden="true"></i>Revocar lector
                                                                </button>
                                                            </li>
                                                        <?php endif; ?>
                                                    </ul>
                                                </div>
                                                <template x-if="tokens[<?= $linkDeviceId ?>]">
                                                    <div class="mt-2 text-start" role="status">
                                                        <label class="form-label small mb-1" for="m11-link-token-<?= $linkDeviceId ?>">Código de vinculación (un solo uso)</label>
                                                        <div class="input-group input-group-sm">
                                                            <input class="form-control font-monospace" id="m11-link-token-<?= $linkDeviceId ?>" type="text" readonly :value="tokens[<?= $linkDeviceId ?>]?.value" autocomplete="off" spellcheck="false">
                                                            <button type="button" class="btn btn-outline-primary" @click="copy(<?= $linkDeviceId ?>)" :disabled="copyingDevice === <?= $linkDeviceId ?>"><i class="ti ti-copy me-1" aria-hidden="true"></i><span x-text="copyingDevice === <?= $linkDeviceId ?> ? 'Copiando…' : 'Copiar'"></span></button>
                                                        </div>
                                                        <span class="small text-body-secondary d-block mt-1">Vence: <span x-text="tokens[<?= $linkDeviceId ?>]?.expiresAt"></span></span>
                                                    </div>
                                                </template>
                                            </td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php elseif (($deviceLinkRead['status'] ?? '') === 'ready'): ?>
                    <div class="border rounded-3 p-4 text-center bg-body-tertiary">
                        <i class="ti ti-fingerprint-off fs-1 text-body-secondary d-block mb-2" aria-hidden="true"></i>
                        <p class="fw-semibold mb-1">Sin lectores asignados</p>
                        <p class="small text-body-secondary mb-0">No hay lectores biométricos asignados a esta estación.</p>
                    </div>
                <?php elseif (($deviceLinkRead['status'] ?? '') === 'permission_denied'): ?>
                    <p class="small text-body-secondary mb-0">No tienes permiso para consultar los lectores de esta estación.</p>
                <?php elseif (($deviceLinkRead['status'] ?? '') === 'not_read_in_demo'): ?>
                    <p class="small text-body-secondary mb-0">La vinculación de lectores no se consulta en modo demostración.</p>
                <?php else: ?>
                    <p class="small text-body-secondary mb-0">No fue posible consultar los lectores biométricos en este momento.</p>
                <?php endif; ?>

                <details class="mt-3 border rounded-3 bg-body-tertiary px-3 py-2 small">
                    <summary class="fw-semibold text-body cursor-pointer">
                        <i class="ti ti-info-circle text-primary me-1" aria-hidden="true"></i>Información sobre códigos de vinculación
                    </summary>
                    <p class="mt-2 mb-0 text-body-secondary">El código de vinculación se muestra una sola vez. <?php if ($canManageDeviceLink): ?>Revocar un lector desactiva sus credenciales, códigos pendientes y autorización biométrica; las marcaciones guardadas en el equipo se conservan hasta volver a vincularlo.<?php elseif ($canLinkDevice): ?>Tu permiso permite generar y renovar códigos en esta estación; la revocación integral requiere además administrar la autorización biométrica.<?php elseif ($canReadDeviceLink): ?>Tu perfil tiene acceso de consulta; la administración corresponde al Encargado autorizado de la estación.<?php endif; ?></p>
                </details>
            </div>
        </div>

        <!-- Sub-pestaña 2: PIN administrativo y accesos temporales -->
        <div x-show="readersTab === 'pin'" x-cloak>
            <?php if (!$systemsTechnicalMode || $canReadAdministrativePin || !empty($temporaryAccessAvailable)): ?>
            <div class="card border shadow-sm mb-4">
                <div class="card-header bg-primary text-white d-flex align-items-center gap-3">
                    <span class="rounded-circle bg-white text-primary d-inline-flex align-items-center justify-content-center p-2" aria-hidden="true"><i class="ti ti-key fs-5"></i></span>
                    <div>
                        <h2 class="h5 mb-0 text-white">PIN de configuración y accesos temporales</h2>
                        <span class="small text-white-50">Historial de códigos de configuración y acceso directo al módulo operativo</span>
                    </div>
                </div>
                <div class="card-body">
                    <?php $administrativePinHistoryOnly = true; $administrativePinPanel['can_revoke'] = false; require __DIR__ . '/workspace-administrative-pin.php'; ?>

                    <?php if (($temporaryAccessAvailable ?? false) === true): ?>
                        <div class="border rounded p-3 mt-3 bg-body-tertiary d-flex flex-wrap align-items-center justify-content-between gap-2">
                            <div>
                                <h3 class="h6 mb-1">Acceso temporal (operación diaria)</h3>
                                <p class="small text-body-secondary mb-0">Emite y consulta códigos temporales para marcación del personal.</p>
                            </div>
                            <a class="btn btn-sm btn-primary fw-semibold" href="<?= $esc($temporaryAccessHref) ?>">Abrir PIN temporal</a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- Sub-pestaña 3 (secundaria): Credenciales anteriores del lector -->
        <div class="card border shadow-sm mb-4" x-show="readersTab === 'legacy'" x-cloak>
            <div class="card-header bg-body-secondary d-flex align-items-center gap-3">
                <span class="rounded-circle bg-body text-secondary d-inline-flex align-items-center justify-content-center p-2 border" aria-hidden="true"><i class="ti ti-archive fs-5"></i></span>
                <div>
                    <h2 class="h5 mb-0" id="reader-access-heading">Credenciales anteriores del lector</h2>
                    <span class="small text-body-secondary">Cuentas activas de equipos en transición</span>
                </div>
            </div>
            <div class="card-body">
                <div class="alert alert-danger py-2 mb-3" role="alert" x-show="error" x-cloak x-text="error"></div>
                <div class="alert alert-success py-2 mb-3" role="status" x-show="success" x-cloak x-text="success"></div>
                <?php if (!empty($canReadReaderProfiles) && in_array(($readerProfiles['status'] ?? ''), ['station_scoped', 'shared_station_reference'], true)): ?>
                    <?php if (!empty($readerProfiles['partial'])): ?><p class="small text-warning">La lista puede estar incompleta.</p><?php endif; ?>
                    <?php if (($readerProfiles['items'] ?? []) === []): ?>
                        <p class="small text-body-secondary mb-0"><?= ($readerProfiles['status'] ?? '') === 'shared_station_reference' ? 'Lector compartido no configurado.' : 'No hay credenciales anteriores activas en esta localidad.' ?></p>
                    <?php else: ?>
                        <div class="d-flex flex-column gap-2" aria-label="Usuarios activos del lector">
                            <template x-for="profile in profiles" :key="profile.id">
                                <div class="bg-body border rounded p-3 d-flex flex-column flex-sm-row align-items-sm-center justify-content-between gap-3">
                                    <div>
                                        <span class="small text-body-secondary d-block" x-text="profile.shared ? ('Lector compartido (' + (profile.shared_from || 'Palo Solo') + ')') : 'Usuario activo del lector'"></span>
                                        <span class="fw-semibold text-body" x-text="profile.usuario"></span>
                                    </div>
                                    <?php if (!empty($canEditReaderProfiles) && !empty($m11ConfigurationPostEnabled) && ($demoMode ?? false) !== true): ?>
                                        <button type="button" class="btn btn-sm btn-outline-primary fw-semibold align-self-start align-self-sm-center"
                                            @click="openEdit($event.currentTarget)" :data-profile-id="profile.id" :data-username="profile.usuario">
                                            <i class="ti ti-edit me-1" aria-hidden="true"></i>Editar credenciales
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </template>
                        </div>
                        <?php if (empty($canEditReaderProfiles)): ?>
                            <p class="small text-body-secondary mt-3 mb-0">Solo consulta. Tu perfil no cuenta con permiso para editar estas credenciales.</p>
                        <?php elseif (($demoMode ?? false) === true): ?>
                            <p class="small text-body-secondary mt-3 mb-0">Modo demostración. La edición de credenciales del lector está deshabilitada.</p>
                        <?php elseif (empty($m11ConfigurationPostEnabled)): ?>
                            <p class="small text-body-secondary mt-3 mb-0">Edición temporalmente bloqueada en este entorno.</p>
                        <?php endif; ?>
                    <?php endif; ?>
                <?php elseif (empty($canReadReaderProfiles)): ?>
                    <p class="small text-body-secondary mb-0">No tienes acceso a las credenciales del lector de esta localidad.</p>
                <?php else: ?>
                    <p class="small text-body-secondary mb-0">Estado: <?= $esc($labelForStatus((string) ($readerProfiles['status'] ?? 'unavailable'))) ?>.</p>
                <?php endif; ?>

                <?php if (!empty($canEditReaderProfiles) && !empty($m11ConfigurationPostEnabled) && ($demoMode ?? false) !== true): ?>
                    <div class="modal fade" id="m11-reader-profile-modal" tabindex="-1" aria-labelledby="m11-reader-profile-title" aria-hidden="true">
                        <div class="modal-dialog modal-md modal-dialog-centered modal-dialog-scrollable">
                            <form class="modal-content" method="post" action="/departamento-operativo/recursos-humanos/checador/configuracion/perfiles-lector"
                                aria-label="Editar perfil del lector" @submit.prevent="save($event)">
                                <div class="modal-header bg-primary">
                                    <h3 class="modal-title h5 text-white" id="m11-reader-profile-title"><i class="ti ti-device-desktop me-1" aria-hidden="true"></i>Editar perfil del lector</h3>
                                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar" :disabled="loading"></button>
                                </div>
                                <input type="hidden" name="_csrf_token" value="<?= $esc(\App\Core\CsrfToken::token()) ?>">
                                <input type="hidden" name="workplace_id" value="<?= (int) ($selectedWorkplaceId ?? 0) ?>">
                                <input type="hidden" name="profile_id" x-model="profileId">
                                <div class="modal-body">
                                    <div class="alert alert-danger py-2" role="alert" x-show="error" x-cloak x-text="error"></div>
                                    <label class="form-label" for="m11-reader-profile-username">Usuario</label>
                                    <input class="form-control" id="m11-reader-profile-username" name="username" type="text" maxlength="120" required x-model="username" @input="clearMessages()" :disabled="loading" autocomplete="off">
                                    <label class="form-label mt-3" for="m11-reader-profile-password">Nueva contraseña (opcional)</label>
                                    <input class="form-control" id="m11-reader-profile-password" name="new_password" type="password" maxlength="512" autocomplete="new-password" x-model="password" @input="clearMessages()" :disabled="loading">
                                    <div class="form-text">Deja vacío para conservar la contraseña actual.</div>
                                    <label class="form-label mt-3" for="m11-reader-profile-password-confirm">Confirmar nueva contraseña</label>
                                    <input class="form-control" id="m11-reader-profile-password-confirm" name="new_password_confirm" type="password" maxlength="512" autocomplete="new-password" x-model="passwordConfirm" @input="clearMessages()" :disabled="loading">
                                    <div class="text-danger small mt-2" role="alert" x-show="fieldError" x-text="fieldError"></div>
                                </div>
                                <div class="modal-footer">
                                    <span class="small text-muted me-auto" x-show="loading" role="status">Guardando cambios…</span>
                                    <button type="button" class="btn btn-light border text-body fw-semibold" data-bs-dismiss="modal" :disabled="loading"><i class="ti ti-x me-1" aria-hidden="true"></i>Cancelar</button>
                                    <button type="submit" class="btn btn-primary fw-semibold" :disabled="loading"><i class="ti ti-device-floppy me-1" aria-hidden="true"></i><span x-text="loading ? 'Guardando…' : 'Guardar cambios'"></span></button>
                                </div>
                            </form>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <?php if (($canReadAdministrativeDevices ?? false) === true): ?>
    <details class="card border shadow-sm mb-4" id="m11-devices" aria-labelledby="m11-devices-heading" x-show="readersTab === 'devices'"<?= $deviceLinkItems === [] ? ' open' : '' ?>>
        <summary class="card-header bg-body-tertiary d-flex flex-wrap align-items-center justify-content-between gap-2 cursor-pointer">
            <span class="fw-semibold text-body" id="m11-devices-heading">
                <i class="ti ti-device-desktop text-primary me-1" aria-hidden="true"></i>Inventario detallado de lectores (solo consulta)
            </span>
            <span class="small text-body-secondary" id="m11-devices-status" role="status" aria-live="polite">
                <?php if (($deviceAuth['status'] ?? '') === 'ready'): ?>
                    <?= $esc($completenessLabel((string) ($deviceAuth['completeness'] ?? ''))) ?><?php $readLocal = $formatConfigLocalDateTime($deviceAuth['read_at_utc'] ?? ''); if ($readLocal !== ''): ?> · Consultado: <?= $esc($readLocal) ?><?php endif; ?>
                <?php else: ?>Inventario no disponible en este momento<?php endif; ?>
            </span>
        </summary>
        <div class="card-body">
            <?php if (($deviceAuth['items'] ?? []) === []): ?>
                <p class="small text-body-secondary mb-0">No hay lectores registrados en el inventario para esta localidad.</p>
            <?php else: ?>
                <div class="datatables">
                    <div class="table-responsive">
                        <table class="table table-sm table-striped table-bordered align-middle mb-0 w-100 portal-table" id="m11-devices-table" data-checador-configuration-datatable data-portal-table-selection="false">
                            <thead>
                                <tr>
                                    <th scope="col">Lector</th>
                                    <th scope="col">Estación física</th>
                                    <th scope="col">Asignación</th>
                                    <th scope="col">Estado</th>
                                    <th scope="col">Última comunicación</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($deviceAuth['items'] ?? [] as $deviceItem): ?>
                                    <?php $commLocal = $formatConfigLocalDateTime($deviceItem['last_communication']['last_server_received_at_utc'] ?? ''); ?>
                                    <tr>
                                        <td class="fw-semibold"><?= $esc($deviceItem['device']['name'] ?? 'Lector') ?></td>
                                        <td><?= $esc($deviceItem['physical_station']['name'] ?? 'Sin estación') ?></td>
                                        <td><?= $esc($assignmentStatusLabel((string) ($deviceItem['assignment']['status'] ?? ''))) ?></td>
                                        <td><?= $esc($deviceStatusLabel((string) ($deviceItem['device']['persisted_status'] ?? ''))) ?></td>
                                        <td class="text-nowrap" data-utc="<?= $esc((string) ($deviceItem['last_communication']['last_server_received_at_utc'] ?? '')) ?>"><?= $commLocal !== '' ? $esc($commLocal) : 'Sin registro reciente' ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </details>
    <?php endif; ?>
    </div>

    <!-- SECCIÓN 3C: PERMISOS EFECTIVOS E HISTORIAL DE CAMBIOS (PESTAÑA SECUNDARIA EN REGLAS DE ASISTENCIA) -->
    <div x-show="activeSection === 'rules' && rulesTab === 'audit'" x-cloak>
    <div class="row g-3">
        <div class="col-12 col-xl-5">
            <section class="card border shadow-sm h-100 mb-0" id="m11-effective-permissions" aria-labelledby="m11-effective-permissions-heading">
                <div class="card-header bg-primary text-white d-flex align-items-center gap-3">
                    <span class="rounded-circle bg-white text-primary d-inline-flex align-items-center justify-content-center p-2" aria-hidden="true"><i class="ti ti-lock-check fs-5"></i></span>
                    <div>
                        <h2 class="h5 mb-0 text-white" id="m11-effective-permissions-heading">Tus permisos en esta estación</h2>
                        <span class="small text-white-50">Acciones disponibles para tu perfil</span>
                    </div>
                </div>
                <div class="card-body">
                    <?php if (($effectivePermissionRead['status'] ?? '') === 'ready'): ?>
                        <div class="table-responsive">
                            <table class="table table-sm table-striped table-bordered align-middle mb-0" data-portal-table-selection="false">
                                <thead class="table-light">
                                    <tr>
                                        <th scope="col">Sección</th>
                                        <th scope="col">Acción</th>
                                        <th scope="col">Acceso</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($effectivePermissionRead['items'] ?? [] as $permission): ?>
                                        <tr>
                                            <td><?= $esc((string) ($permission['module'] ?? '')) ?></td>
                                            <td><?= $esc((string) ($permission['action'] ?? '')) ?></td>
                                            <td><span class="badge rounded-pill fw-semibold border <?= !empty($permission['allowed']) ? 'bg-success-subtle text-success border-success-subtle' : 'bg-body-secondary text-body-secondary' ?>"><?= !empty($permission['allowed']) ? 'Permitido' : 'No permitido' ?></span></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php elseif (($effectivePermissionRead['status'] ?? '') === 'permission_denied'): ?>
                        <p class="small text-body-secondary mb-0">No tienes autorización para consultar este resumen.</p>
                    <?php else: ?>
                        <p class="small text-body-secondary mb-0">No fue posible verificar tus permisos para esta localidad.</p>
                    <?php endif; ?>
                </div>
            </section>
        </div>

        <div class="col-12 col-xl-7">
            <section class="card border shadow-sm h-100 mb-0" id="m11-change-history" aria-labelledby="m11-change-history-heading">
                <div class="card-header bg-primary text-white d-flex align-items-center gap-3">
                    <span class="rounded-circle bg-white text-primary d-inline-flex align-items-center justify-content-center p-2" aria-hidden="true"><i class="ti ti-history fs-5"></i></span>
                    <div>
                        <h2 class="h5 mb-0 text-white" id="m11-change-history-heading">Historial de cambios</h2>
                        <span class="small text-white-50">Reglas de asistencia, puestos y credenciales del lector</span>
                    </div>
                </div>
                <div class="card-body">
                    <?php if (($m11AuditRead['status'] ?? '') === 'ready'): ?>
                        <?php if (($m11HistoryEvents ?? []) === []): ?>
                            <div class="border rounded-3 p-4 text-center bg-body-tertiary">
                                <i class="ti ti-history-off fs-1 text-body-secondary d-block mb-2" aria-hidden="true"></i>
                                <p class="fw-semibold mb-1">Sin cambios registrados</p>
                                <p class="small text-body-secondary mb-0">Aún no hay modificaciones registradas para esta localidad.</p>
                            </div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-sm table-striped table-bordered align-middle mb-0" data-portal-table-selection="false">
                                    <thead class="table-light">
                                        <tr>
                                            <th scope="col">Fecha y hora</th>
                                            <th scope="col">Usuario</th>
                                            <th scope="col">Sección</th>
                                            <th scope="col">Cambio</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($m11HistoryEvents as $event): ?>
                                            <tr>
                                                <td class="text-nowrap" data-utc="<?= $esc((string) ($event['timestamp_utc'] ?? '')) ?>"><?= $esc($formatConfigLocalDateTime($event['timestamp_utc'] ?? '')) ?: '—' ?></td>
                                                <td><?= $esc((string) ($event['actor_label'] ?? 'Usuario registrado')) ?></td>
                                                <td><?= $esc($auditModuleLabel((string) ($event['module'] ?? ''))) ?></td>
                                                <td><?= $esc($auditActionLabel((string) ($event['action'] ?? ''))) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php if ((int) ($m11HistoryPagination['total_pages'] ?? 1) > 1): ?>
                                <?php
                                $auditPageNumber = (int) ($m11HistoryPagination['current_page'] ?? 1);
                                $auditPageCount = (int) ($m11HistoryPagination['total_pages'] ?? 1);
                                ?>
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3">
                                    <span class="small text-body-secondary">Página <?= $auditPageNumber ?> de <?= $auditPageCount ?> · <?= (int) ($m11HistoryPagination['total_records'] ?? 0) ?> registros</span>
                                    <nav aria-label="Paginación del historial de cambios">
                                        <ul class="pagination pagination-sm mb-0">
                                            <li class="page-item <?= empty($m11HistoryPagination['has_previous']) ? 'disabled' : '' ?>">
                                                <?php if (!empty($m11HistoryPagination['has_previous'])): ?>
                                                    <form method="post" action="/departamento-operativo/recursos-humanos/checador/configuracion" class="m-0"><input type="hidden" name="_csrf_token" value="<?= $esc(\App\Core\CsrfToken::token()) ?>"><input type="hidden" name="audit_page" value="<?= $auditPageNumber - 1 ?>"><button class="page-link" type="submit">Anterior</button></form>
                                                <?php else: ?>
                                                    <span class="page-link">Anterior</span>
                                                <?php endif; ?>
                                            </li>
                                            <li class="page-item <?= empty($m11HistoryPagination['has_next']) ? 'disabled' : '' ?>">
                                                <?php if (!empty($m11HistoryPagination['has_next'])): ?>
                                                    <form method="post" action="/departamento-operativo/recursos-humanos/checador/configuracion" class="m-0"><input type="hidden" name="_csrf_token" value="<?= $esc(\App\Core\CsrfToken::token()) ?>"><input type="hidden" name="audit_page" value="<?= $auditPageNumber + 1 ?>"><button class="page-link" type="submit">Siguiente</button></form>
                                                <?php else: ?>
                                                    <span class="page-link">Siguiente</span>
                                                <?php endif; ?>
                                            </li>
                                        </ul>
                                    </nav>
                                </div>
                            <?php endif; ?>
                        <?php endif; ?>
                    <?php elseif (($m11AuditRead['status'] ?? '') === 'permission_denied'): ?>
                        <p class="small text-body-secondary mb-0">No tienes autorización para consultar este historial.</p>
                    <?php elseif (($m11AuditRead['status'] ?? '') === 'not_read_in_demo'): ?>
                        <p class="small text-body-secondary mb-0">El historial de cambios no se consulta en modo demostración.</p>
                    <?php else: ?>
                        <p class="small text-body-secondary mb-0">El historial de cambios no está disponible en este momento.</p>
                    <?php endif; ?>
                </div>
            </section>
        </div>
    </div>
    </div>
</div>
