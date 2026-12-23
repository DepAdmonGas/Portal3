<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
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

echo "=== CHECADOR UX-01-FIX-04: Capabilities Compact UI, Modal, Row Selection & Full-Width Rules Regression ===\n";

// 1. Every <table> across ALL 7 Configuration views opts out of blue row selection
$configViews = [
    'configuration.php' => __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/configuration.php',
    'configuration-capabilities.php' => __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/configuration-capabilities.php',
    'configuration-responsibilities.php' => __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/configuration-responsibilities.php',
    'payroll-period-configuration.php' => __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/payroll-period-configuration.php',
    'schedule-history.php' => __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/schedule-history.php',
    'workspace-administrative-pin.php' => __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/workspace-administrative-pin.php',
    'checador-capability-grants-panel.php' => __DIR__ . '/../app/Views/sistemas/partials/checador-capability-grants-panel.php',
];

foreach ($configViews as $name => $path) {
    $src = (string) file_get_contents($path);
    preg_match_all('/<table\b[^>]*>/i', $src, $matches);
    $tableTags = $matches[0] ?? [];
    $allOptedOut = $tableTags !== [];
    foreach ($tableTags as $tag) {
        if (!str_contains($tag, 'data-portal-table-selection="false"')) {
            $allOptedOut = false;
            break;
        }
    }
    $assert(
        $allOptedOut,
        "All " . count($tableTags) . " <table> element(s) in {$name} disable saturated blue row selection"
    );
}

// 2. Render checador-capability-grants-panel.php for an editable USER target (mixed AUTH + legacy capabilities)
$renderPanel = static function (array $panel, ?array $feedback = null): string {
    $capabilitiesPanel = $panel;
    $capabilitiesCsrfToken = 'test-csrf-token-fix04';
    $capabilitiesFeedback = $feedback;
    ob_start();
    require __DIR__ . '/../app/Views/sistemas/partials/checador-capability-grants-panel.php';
    return (string) ob_get_clean();
};

$editableUserPanel = [
    'visible' => true,
    'principal_type' => 'USER',
    'principal_id' => 42,
    'can_write' => true,
    'blocker' => null,
    'auth_write_blocker' => null,
    'history' => ['status' => 'ready', 'items' => []],
    'items' => [
        [
            'key' => 'checador.incidencias.crear',
            'label' => 'Crear incidencias',
            'description' => 'Registrar solicitudes de incidencia.',
            'applicable' => true,
            'auth_capability' => true,
            'auth_can_write' => true,
            'position_state' => 'Sin asignación',
            'individual_state' => 'Permitido',
            'effective_state' => 'Permitido',
            'effective_source' => 'Individual',
            'expected_state' => str_repeat('a', 64),
            'direct_exists' => true,
        ],
        [
            'key' => 'checador.incidencias.autorizar',
            'label' => 'Autorizar incidencias',
            'description' => 'Autorizar solicitudes de incidencia.',
            'applicable' => true,
            'auth_capability' => true,
            'auth_can_write' => true,
            'position_state' => 'Denegado',
            'individual_state' => 'Heredado',
            'effective_state' => 'Denegado',
            'effective_source' => 'Puesto',
            'expected_state' => str_repeat('b', 64),
            'direct_exists' => false,
        ],
        [
            'key' => 'checador-v2-dispositivos.leer',
            'label' => 'Consultar dispositivos',
            'description' => 'Consultar el estado de dispositivos dentro del alcance Checador autorizado.',
            'applicable' => true,
            'auth_capability' => false,
            'auth_can_write' => false,
            'position_state' => 'Permitido',
            'individual_state' => 'Heredado',
            'effective_state' => 'Permitido',
            'effective_source' => 'Puesto',
            'expected_state' => str_repeat('c', 64),
            'direct_exists' => false,
        ],
        [
            'key' => 'checador.admin_pin.emitir',
            'label' => 'Emitir PIN de configuración',
            'description' => 'Autorizar la emisión del PIN administrativo exclusivamente para Encargados.',
            'applicable' => false,
            'auth_capability' => false,
            'auth_can_write' => false,
            'position_state' => 'No aplicable',
            'individual_state' => 'No aplicable',
            'effective_state' => 'No aplicable',
            'effective_source' => 'No aplicable',
            'expected_state' => str_repeat('d', 64),
            'direct_exists' => false,
        ],
    ],
];

$html = $renderPanel($editableUserPanel);

// Only ONE <form> exists (inside the modal), ZERO open forms inside <tbody>!
$tbodyStart = strpos($html, '<tbody>');
$tbodyEnd = strpos($html, '</tbody>');
$tbodyMarkup = ($tbodyStart !== false && $tbodyEnd !== false)
    ? substr($html, $tbodyStart, $tbodyEnd - $tbodyStart)
    : '';

$assert(
    substr_count($html, '<form ') === 1 && !str_contains($tbodyMarkup, '<form'),
    'Capabilities panel eliminates simultaneous open row forms and uses a single shared modal form'
);
$assert(
    str_contains($html, '<th scope="col">Capacidad</th>')
        && str_contains($html, 'Puesto</th>')
        && str_contains($html, 'Individual</th>')
        && str_contains($html, 'Efectivo</th>')
        && str_contains($html, 'Acciones</th>')
        && str_contains($html, 'Incidencias administrativas')
        && str_contains($html, 'Dispositivos y PIN'),
    'Compact table preserves all 5 columns and both capability group dividers'
);
$assert(
    str_contains($tbodyMarkup, 'data-bs-toggle="dropdown"')
        && str_contains($tbodyMarkup, 'data-preset-decision="allow"')
        && str_contains($tbodyMarkup, 'data-preset-decision="deny"')
        && str_contains($tbodyMarkup, 'data-preset-decision="revoke"')
        && str_contains($tbodyMarkup, 'data-preset-decision="inherit"')
        && str_contains($tbodyMarkup, 'Heredar del puesto'),
    'Row dropdown exposes Permitir, Denegar, Revocar permiso, and Heredar del puesto actions'
);
$assert(
    str_contains($html, 'id="checador-capability-edit-modal"')
        && str_contains($html, 'modal-dialog-scrollable')
        && str_contains($html, 'modal-colored-header bg-primary text-white')
        && str_contains($html, 'action="/departamento-operativo/recursos-humanos/checador/configuracion/permisos-capacidades/usuarios/42"')
        && str_contains($html, 'name="_csrf_token" value="test-csrf-token-fix04"')
        && str_contains($html, 'name="permission_key"')
        && str_contains($html, 'name="expected_state"')
        && str_contains($html, 'name="decision"')
        && str_contains($html, 'name="valid_from_local"')
        && str_contains($html, 'name="valid_until_local"')
        && str_contains($html, 'name="reason"')
        && str_contains($html, 'btn btn-light border text-body fw-semibold')
        && str_contains($html, 'btn btn-primary fw-semibold'),
    'Scrollable Modernize modal preserves all POST fields, CSRF, optimistic concurrency, validity windows, reason, and UX-01 buttons'
);
$assert(
    !str_contains($html, 'Capacidades Checador V2') && str_contains($html, 'Capacidades del Checador'),
    'Header removes internal V2 jargon and uses UX-01 corporate header styling'
);
$assert(
    str_contains($html, 'ti-history-off') && str_contains($html, 'Sin cambios registrados'),
    'Empty audit history state is homologated with UX-01 Modernize empty state'
);

// 3. Read-only panel disables actions and modal controls cleanly
$readOnlyPanel = $editableUserPanel;
$readOnlyPanel['can_write'] = false;
foreach ($readOnlyPanel['items'] as &$item) {
    $item['auth_can_write'] = false;
}
unset($item);
$readOnlyHtml = $renderPanel($readOnlyPanel);
$assert(
    str_contains($readOnlyHtml, 'Solo consulta')
        && !str_contains($readOnlyHtml, 'data-bs-toggle="dropdown"')
        && str_contains($readOnlyHtml, 'data-cap-submit disabled'),
    'Read-only capability panel renders disabled Solo consulta controls and keeps modal submit disabled'
);

// 4. Position panel omits Heredar del puesto option and posts to /puestos/{id}
$positionPanel = $editableUserPanel;
$positionPanel['principal_type'] = 'POSITION';
$positionPanel['principal_id'] = 6;
$positionHtml = $renderPanel($positionPanel);
$assert(
    str_contains($positionHtml, 'action="/departamento-operativo/recursos-humanos/checador/configuracion/permisos-capacidades/puestos/6"')
        && !str_contains($positionHtml, 'data-preset-decision="inherit"')
        && !str_contains($positionHtml, '<option value="inherit"'),
    'Position panel posts to /puestos/{id} and omits user-only Heredar del puesto option'
);

// 5. Reglas de asistencia utilizes full horizontal width when only current (or only next) policy exists
$configSrc = (string) file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/configuration.php');
$assert(
    str_contains($configSrc, ":class=\"next ? 'col-12 col-xl-6' : 'col-12'\"")
        && str_contains($configSrc, ":class=\"current ? 'col-12 col-xl-6' : 'col-12'\"")
        && str_contains($configSrc, 'row-cols-1 row-cols-sm-3')
        && str_contains($configSrc, ":class=\"next ? 'col-12' : 'col-12 col-lg-7'\"")
        && str_contains($configSrc, ":class=\"next ? 'col-12' : 'col-12 col-lg-5'\""),
    'Reglas de asistencia expands to full 12-column width with 3-column KPI grid and side-by-side classification panel when no next version is scheduled'
);

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
