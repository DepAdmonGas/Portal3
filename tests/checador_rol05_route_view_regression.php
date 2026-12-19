<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$read = static function (string $relative) use ($root): string {
    $content = file_get_contents($root . '/' . $relative);
    if (!is_string($content)) {
        fwrite(STDERR, "Cannot read {$relative}\n");
        exit(2);
    }
    return $content;
};
$checks = [];
$checks[] = str_contains($read('routes/web.php'), "'/recursos-humanos/checador/programacion-semanal/roles/confirmar'")
    && str_contains($read('routes/web.php'), "['ChecadorController', 'confirmRolePeriodReview']");
$controller = $read('app/Controllers/ChecadorController.php');
$checks[] = str_contains($controller, "array_diff(array_keys(\$input), \$allowedKeys)")
    && str_contains($controller, "'cadence', 'idempotency_key', 'confirm_action'")
    && str_contains($controller, "confirmPeriodReview(\$user");
$checks[] = !str_contains($controller, "'snapshot_json'") && !str_contains($controller, "'snapshot_sha256'");
$service = $read('app/Services/ChecadorPeriodRoleReviewSqlService.php');
$checks[] = str_contains($service, "activeActor(\$user, [6])")
    && str_contains($service, "activeActor(\$user, [6, 13])")
    && str_contains($service, "\$isManager && \$deadline['eligible']")
    && str_contains($service, "GET_LOCK")
    && str_contains($service, "UTC_TIMESTAMP(6)");
$view = $read('app/Views/departamento-operativo/2-recursos-humanos/checador/schedule-week.php');
$checks[] = str_contains($view, 'Confirmar revisión del rol')
    && str_contains($view, 'Historial de revisiones')
    && str_contains($view, 'Última confirmación')
    && !str_contains($view, 'snapshot_json');
$script = $read('public/assets/js/departamento-operativo/2-recursos-humanos/checador.role-period-review.init.js');
$checks[] = str_contains($script, "window.axios.post(form.action")
    && str_contains($script, "window.location.reload()");
$batchScript = $read('public/assets/js/departamento-operativo/2-recursos-humanos/checador.habitual-role-batch.init.js');
$checks[] = str_contains($batchScript, "modal.dataset.roleReviewReady === '1'")
    && str_contains($batchScript, "&& /^[a-f0-9]{32}$/i.test(reviewKey);")
    && str_contains($batchScript, "confirmReviewAfterSave = reviewWasRequested")
    && str_contains($batchScript, 'revisión administrativa sigue pendiente');
$checks[] = str_contains($view, "data-role-review-ready=\"")
    && str_contains($view, "snapshot_ready")
    && str_contains($view, "if (\$reviewReminderVisible && (\$roleReviewSummary['snapshot_ready'] ?? false) === true")
    && str_contains($view, 'Confirmar sin cambios');
if (in_array(false, $checks, true)) {
    foreach ($checks as $index => $check) if (!$check) fwrite(STDERR, 'Failed assertion ' . ($index + 1) . "\n");
    fwrite(STDERR, 'ROL-05 route/view regression: FAIL (' . count(array_filter($checks, static fn(bool $ok): bool => !$ok)) . ")\n");
    exit(1);
}
echo 'ROL-05 route/view regression: ' . count($checks) . " PASS\n";
