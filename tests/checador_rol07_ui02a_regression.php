<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__);
$passes = 0;
$failures = [];
$assert = static function (bool $cond, string $label) use (&$passes, &$failures): void {
    if ($cond) {
        $passes++;
    } else {
        $failures[] = $label;
    }
};

$scheduleView = (string) file_get_contents($root . '/app/Views/departamento-operativo/2-recursos-humanos/checador/schedule-week.php');
$indexView = (string) file_get_contents($root . '/app/Views/departamento-operativo/2-recursos-humanos/checador/index.php');
$css = (string) file_get_contents($root . '/public/assets/css/departamento-operativo/2-recursos-humanos/checador-schedule-calendar.css');
$batchJs = (string) file_get_contents($root . '/public/assets/js/departamento-operativo/2-recursos-humanos/checador.habitual-role-batch.init.js');
$changeJs = (string) file_get_contents($root . '/public/assets/js/departamento-operativo/2-recursos-humanos/checador.schedule-change.init.js');
$noticeService = (string) file_get_contents($root . '/app/Services/ChecadorProgrammingNoticeService.php');

// 1. Modal Cambiar horario: scrollable Bootstrap modal with form AS .modal-content (header/body/footer direct flex children)
$assert(str_contains($scheduleView, '<div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">')
    && str_contains($scheduleView, '<form method="post" class="modal-content" data-schedule-change-form>')
    && str_contains($scheduleView, '<div class="modal-footer flex-shrink-0">')
    && !str_contains($scheduleView, '<div class="modal-content">' . "\n" . '                <div class="modal-header bg-primary text-white"><div><h2 class="modal-title fs-5 text-white" id="schedule-change-title">'),
    'Modal Cambiar horario places form directly as .modal-content so .modal-body scrolls independently and .modal-footer stays permanently visible');

$assert(str_contains($scheduleView, 'data-change-rest-hint')
    && str_contains($changeJs, 'syncRestHint')
    && str_contains($changeJs, 'Descansos vigentes precargados; puedes ajustarlos si lo requieres.')
    && str_contains($changeJs, "syncRestHint(values.includes('REST'))"),
    'Modal Cambiar horario dynamically updates rest-day hint when existing rest days are preloaded');

$assert(str_contains($css, '#schedule-change-modal .modal-dialog-scrollable .modal-body'),
    'Scoped CSS reinforces native Bootstrap scrollable modal flex shrinking across browsers');

// 2. Formulario Crear rol / Revisar rol: zero saturated blue rows, single-line rest buttons, explicit day labels, Modernize return button
$assert(str_contains($scheduleView, 'data-portal-table-selection="false" data-role-batch-table')
    && !str_contains($batchJs, "row.classList.toggle('table-primary'")
    && str_contains($batchJs, "row.classList.toggle('rol07-row-checked', check?.checked === true)")
    && str_contains($css, 'body table.rol07-batch-table > tbody > tr.selected > *'),
    'Crear rol / Revisar rol eliminates saturated blue rows on click/selection by disabling portal-table-selection and replacing table-primary');

$assert(str_contains($batchJs, "label.className = 'form-label small fw-semibold mb-1 text-body-secondary d-block'")
    && str_contains($batchJs, 'label.textContent = labels[weekday]')
    && str_contains($batchJs, "select.setAttribute('aria-label'"),
    'Crear rol / Revisar rol shows explicit visible day names above each daily variation selector');

$assert(str_contains($batchJs, "restGroup.className = 'd-flex flex-nowrap gap-1 rol07-rest-days'")
    && str_contains($batchJs, "label.className = 'btn btn-outline-secondary btn-sm rol07-rest-btn'")
    && str_contains($batchJs, "row.classList.toggle('rol07-row-expanded', details.open)"),
    'Crear rol / Revisar rol renders 7 rest buttons on a single line and distinguishes expanded rows from hover/selection');

$assert(str_contains($scheduleView, 'btn btn-light btn-sm text-primary fw-semibold d-inline-flex align-items-center gap-1" data-role-batch-close><i class="ti ti-arrow-left"'),
    'Crear rol / Revisar rol return button uses high-contrast institutional Modernize button with Tabler arrow icon');

// 3. Home index notice removal WITHOUT deleting ChecadorProgrammingNoticeService or business rules
$moduleNavigation = [['label' => 'Programación de horarios', 'href' => '/departamento-operativo/recursos-humanos/checador/programacion-semanal', 'available' => true, 'description' => 'Desc', 'utility' => 'Util', 'icon' => 'ti-calendar']];
$isModuleDirectory = true;
$requiresExplicitWorkplaceSelection = false;
$selectedWorkplaceId = 1;
$programmingNotices = [[
    'workplace_id' => 1, 'workplace_name' => 'Interlomas', 'status' => 'overdue',
    'period' => ['type' => 'week', 'number' => 50, 'year' => 2026, 'start_date' => '2026-12-10', 'end_date' => '2026-12-16'],
    'period_display' => 'Semana 50', 'period_range_display' => 'Del 10 al 16 de diciembre de 2026',
    'deadline_display' => 'miércoles 9 de diciembre, 18:00 h.',
    'summary' => ['applicable' => 47, 'complete' => 5, 'pending' => 42, 'unassigned' => 42, 'incomplete' => 0, 'unconfirmed' => 0],
]];
ob_start();
include $root . '/app/Views/departamento-operativo/2-recursos-humanos/checador/index.php';
$homeHtml = (string) ob_get_clean();

$assert(!str_contains($homeHtml, 'Programación vencida')
    && !str_contains($homeHtml, 'Avisos preventivos de programación')
    && !str_contains($indexView, 'Avisos preventivos de programación')
    && str_contains($homeHtml, 'Programación de horarios')
    && str_contains($homeHtml, 'Directorio de módulos de Checador'),
    'Checador main index removes overdue/preventive notice block cleanly without altering module cards or leaving empty sections');

$assert(str_contains($noticeService, 'public function notices(')
    && str_contains($noticeService, 'public static function deadlineForPeriod(')
    && str_contains($noticeService, 'public static function noticeState('),
    'ChecadorProgrammingNoticeService business logic and calculations remain completely preserved');

if ($failures !== []) {
    fwrite(STDERR, "FAILURES:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}

echo "ROL07-UI-02A regression OK ({$passes} assertions passed)\n";
