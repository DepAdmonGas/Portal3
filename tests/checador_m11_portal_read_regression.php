<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Illuminate\Database\Capsule\Manager as Capsule;

$passes = 0;
$failures = 0;
$assert = static function (bool $condition, string $label) use (&$passes, &$failures): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $label . "\n";
    $condition ? $passes++ : $failures++;
};

$reader = file_get_contents(__DIR__ . '/../app/Services/ChecadorJourneySqlReadService.php') ?: '';
$controller = file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php') ?: '';
$view = file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/daily-attendance.php') ?: '';
$start = strpos($reader, 'private function attachAutomaticLateness(');
$end = strpos($reader, 'private function select', $start === false ? 0 : $start);
$method = $start !== false ? substr($reader, $start, $end === false ? null : $end - $start) : '';

$assert(str_contains($reader, '$this->attachAutomaticLateness($journeys, $pageRows)')
    && str_contains($method, "'estado_retardo_automatico'")
    && str_contains($method, "'id_politica_m11'")
    && str_contains($method, "'tolerancia_retardo_segundos'")
    && str_contains($method, "'id_calculo_segmento_entrada'")
    && str_contains($method, "'id_marcacion_entrada'"), 'M11 SQL reads the five persisted provenance columns and attaches to the projected journey');
$assert(str_contains($method, 'MAX(p2.revision_numero)')
    && str_contains($method, 'MAX(c2.revision_numero)')
    && str_contains($method, 'MAX(e2.revision_numero)')
    && str_contains($method, 'e.id_calculo_jornada=c.id')
    && str_contains($method, 'seg.id_calculo_jornada=c.id'), 'only the current P1, its current P2 and matching latest administrative evaluation are read');
$assert(str_contains($method, "THEN 'POSIBLE_RETARDO'")
    && str_contains($method, "THEN 'SIN_POSIBLE_RETARDO'")
    && str_contains($method, 'seg.delta_llegada_segundos>e.tolerancia_retardo_segundos')
    && str_contains($method, 'seg.delta_llegada_segundos<=e.tolerancia_retardo_segundos')
    && !str_contains($method, 'retardo_tolerance_minutes'), 'provisional label follows the canonical SQL CASE and never recalculates the threshold in PHP');
$assert(str_contains($method, "im.tipo_incidencia='AUTHORIZED_LATENESS'")
    && str_contains($method, "ia.estado_aplicacion='APPLIED'")
    && str_contains($method, 'im.revision_actual=ir.revision_numero')
    && str_contains($method, 'ir.aprobado_por_usuario_id IS NOT NULL')
    && str_contains($method, "aj.tipo_ajuste='JUSTIFY_LATENESS'")
    && str_contains($method, 'aj.aprobado_por_usuario_id IS NOT NULL'), 'a justified label requires a linked, active, current and approved canonical authorization');
$assert(str_contains($method, "['availability' => 'schema_unavailable']")
    && str_contains($method, 'Logger::warning')
    && str_contains($method, 'hasColumns')
    && !preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE)\b/i', $method), 'an unapplied additive migration logs a controlled diagnostic and retains read-only behavior');
$assert(str_contains($controller, "\$row['automatic_lateness']")
    && str_contains($view, "'Posible retardo'") && str_contains($view, "'Retardo justificado'")
    && str_contains($view, 'Diferencia de llegada')
    && !str_contains($view, 'Retardo automático:'), 'daily controller and view present M11 in plain language without a second business rule');

// Exercise the explicit old-schema fallback with an isolated in-memory SQLite connection.
$_ENV['APP_ENV'] = 'test';
$_ENV['LOG_PATH'] = sys_get_temp_dir() . '/portal3-checador-m11-schema-' . getmypid() . '.log';
$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$capsule->setAsGlobal();
$capsule->bootEloquent();
$service = new App\Services\ChecadorJourneySqlReadService();
$methodReflection = new ReflectionMethod($service, 'attachAutomaticLateness');
$journeys = [10 => ['id' => 10], 11 => ['id' => 11]];
$methodReflection->invokeArgs($service, [&$journeys, []]);
$assert(($journeys[10]['automatic_lateness']['availability'] ?? '') === 'schema_unavailable'
    && ($journeys[11]['automatic_lateness']['availability'] ?? '') === 'schema_unavailable', 'old schemas keep daily journey results and mark only the optional M11 projection unavailable');

printf("CHECADOR_M11_PORTAL_READ_RESULT: %d PASS / %d FAIL\n", $passes, $failures);
exit($failures === 0 ? 0 : 1);
