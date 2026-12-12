<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$script = (string) file_get_contents($root . '/public/assets/js/departamento-operativo/2-recursos-humanos/checador.habitual-schedule.init.js');
$view = (string) file_get_contents($root . '/app/Views/departamento-operativo/2-recursos-humanos/checador/schedule-week.php');
$style = (string) file_get_contents($root . '/public/assets/css/departamento-operativo/2-recursos-humanos/checador-schedule-select2.css');
$controller = (string) file_get_contents($root . '/app/Controllers/ChecadorController.php');
$routes = (string) file_get_contents($root . '/routes/web.php');
$stationNavigation = (string) file_get_contents($root . '/public/assets/js/departamento-operativo/2-recursos-humanos/checador.module-station.init.js');
$historyView = (string) file_get_contents($root . '/app/Views/departamento-operativo/2-recursos-humanos/checador/schedule-history.php');
$assertions = [
    'approved ROL06 weekly editor renders all seven weekday selectors and an explicit rest value' =>
        str_contains($view, 'data-change-weekday="<?= $weekday ?>"')
        && str_contains($view, 'option value="REST"')
        && str_contains((string) file_get_contents($root . '/public/assets/js/departamento-operativo/2-recursos-humanos/checador.schedule-change.init.js'), 'data-change-weekday')
        && str_contains((string) file_get_contents($root . '/public/assets/js/departamento-operativo/2-recursos-humanos/checador.habitual-role-batch.init.js'), 'payload.set(`workers[${index}][schedule][${weekday}]`'),
    'habitual, replacement and temporary template selects are scoped to their own Bootstrap modals' =>
        str_contains($script, "['#habitual-schedule-assignment-modal', 'select[name^=\"schedule[\"]']")
        && str_contains($script, "'#habitual-schedule-replacement-modal', '#habitual-replacement-source, #habitual-replacement-template'")
        && str_contains($script, "'#temporary-schedule-assignment-modal', '#temporary-assignment-template'"),
    'Select2 search folds accents, case and whitespace while retaining full option text' =>
        str_contains($script, ".normalize('NFD')")
        && str_contains($script, ".replace(/\\p{M}/gu, '')")
        && str_contains($script, ".toLocaleLowerCase('es-MX')")
        && str_contains($script, ".replace(/\\s+/g, '')")
        && str_contains($script, 'data.text).includes(normalizeScheduleSearch(params.term))'),
    'modal dropdown is parented to Bootstrap modal and fills the existing control width' =>
        str_contains($script, 'dropdownParent: jQuery(modal)')
        && str_contains($script, "width: '100%'")
        && str_contains($script, "modal.addEventListener('shown.bs.modal'")
        && str_contains($script, "modal.addEventListener('hidden.bs.modal'"),
    'existing local jQuery, Select2 and stylesheet assets load only when the editor modal opens' =>
        str_contains($script, "loadScheduleAsset('/assets/js/vendor.min.js')")
        && str_contains($script, "loadScheduleAsset('/assets/libs/select2/dist/js/select2.full.min.js')")
        && str_contains($script, "'/assets/libs/select2/dist/css/select2.min.css'")
        && str_contains($script, "'/assets/css/departamento-operativo/2-recursos-humanos/checador-schedule-select2.css'")
        && str_contains($script, 'ensureScheduleSelect2()'),
    'M03 styles override the global inline container and misplaced arrow only inside schedule modals' =>
        str_contains($style, '#habitual-schedule-assignment-modal .select2-container')
        && str_contains($style, '#habitual-schedule-replacement-modal .select2-container')
        && str_contains($style, '#temporary-schedule-assignment-modal .select2-container')
        && str_contains($style, 'display: block !important')
        && str_contains($style, 'height: 38px !important')
        && str_contains($style, 'right: .75rem !important')
        && str_contains($style, 'background-color: var(--bs-body-bg)'),
    'locked selects remain governed by their existing disabled state' =>
        !str_contains($script, 'select.disabled = false')
        && !str_contains($script, '.prop(\'disabled\', false)'),
    'Select2 selection keeps the replacement Alpine change handler synchronized' =>
        str_contains($script, 'select2:select.m03Schedule select2:clear.m03Schedule')
        && str_contains($script, "new Event('change', { bubbles: true })"),
    'M03 dropdown points to three clean institutional routes including dedicated daily attendance' =>
        str_contains($view, '$dailyHref = \'/departamento-operativo/recursos-humanos/checador/asistencia\'')
        && str_contains($view, '$configurationHref = \'/departamento-operativo/recursos-humanos/checador/configuracion\'')
        && str_contains($view, '$templatesHref = \'/departamento-operativo/recursos-humanos/checador/horarios-turnos\'')
        && !str_contains($view, 'http_build_query([\'workplace_id\' => (int) $selectedWorkplaceId'),
    'week and history navigation submit their filters by CSRF-protected POST' =>
        str_contains($view, 'method="post" action="/departamento-operativo/recursos-humanos/checador/programacion-semanal"')
        && str_contains($view, 'method="post" action="/departamento-operativo/recursos-humanos/checador/horarios-turnos"')
        && str_contains($view, 'name="_csrf_token"')
        && !str_contains($view, 'horarios-turnos?'),
    'week station changes retain the selected week while relying on the persisted institutional station context' =>
        str_contains($stationNavigation, "var scheduleWeekPath = checadorPath + '/programacion-semanal'")
        && str_contains($stationNavigation, "form.method = 'post'")
        && str_contains($stationNavigation, "form.action = scheduleWeekPath")
        && str_contains($controller, 'ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY)'),
    'clean schedule routes accept protected navigation POSTs and validate the CSRF token server-side' =>
        str_contains($routes, "addRoute('POST', '/recursos-humanos/checador/programacion-semanal'")
        && str_contains($routes, "addRoute('POST', '/recursos-humanos/checador/horarios-turnos'")
        && str_contains($controller, 'public function scheduleWeek(): void')
        && str_contains($controller, 'CsrfToken::validate($csrf)')
        && str_contains($controller, 'storeChecadorNavigationState(Request::uri(), $query)'),
    'history view keeps its selected worker/date in a protected POST and emits only clean navigation hrefs' =>
        str_contains($historyView, '$returnHref = \'/departamento-operativo/recursos-humanos/checador/asistencia\'')
        && str_contains($historyView, '$historyHref = \'/departamento-operativo/recursos-humanos/checador/horarios-turnos\'')
        && str_contains($historyView, 'name="worker_id" value="<?= (int) $selectedWorkerId ?>"')
        && str_contains($historyView, 'name="date" value="<?= htmlspecialchars((string) $selectedDate')
        && !str_contains($historyView, 'horarios-turnos?')
        && !str_contains($historyView, 'asistencia?'),
    'legacy station URL normalization validates Checador access before preserving session context' =>
        str_contains($controller, '$access = ChecadorAccessService::authorize(null);')
        && str_contains($controller, '$sessionId = $m04TemplateScope')
        && str_contains($controller, 'ModuleStationService::setChecadorWorkplaceContext($sessionWorkplace)'),
];

$failed = 0;
foreach ($assertions as $label => $passed) {
    echo ($passed ? 'PASS ' : 'FAIL ') . $label . PHP_EOL;
    if (!$passed) $failed++;
}
echo 'CHECADOR_M03_SCHEDULE_SELECT2: ' . (count($assertions) - $failed) . ' PASS / ' . $failed . ' FAIL' . PHP_EOL;
exit($failed === 0 ? 0 : 1);
