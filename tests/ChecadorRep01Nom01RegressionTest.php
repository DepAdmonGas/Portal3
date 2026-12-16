<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Services\ChecadorDurationFormatter;
use App\Services\ChecadorIntegralExcelExporter;
use App\Services\ChecadorIntegralReportSqlReadService;
use App\Services\RecibosNominaService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;

$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'default');
$capsule->setAsGlobal();
$capsule->bootEloquent();

$passes = 0;
$failures = [];
$assert = static function (bool $cond, string $label) use (&$passes, &$failures): void {
    if ($cond) {
        $passes++;
    } else {
        $failures[] = $label;
    }
};

// ---------------------------------------------------------------------------
// 1. Duration formatting, Excel day fractions, decimal hours, accumulation & formula sanitization
// ---------------------------------------------------------------------------
$assert(ChecadorDurationFormatter::formatHoursMinutes(28800) === '08:00', '8h formats as 08:00');
$assert(ChecadorDurationFormatter::formatHoursMinutes(27900) === '07:45', '7h 45m formats as 07:45');
$assert(ChecadorDurationFormatter::toDecimalHours(27900) === 7.75, '7h 45m converts to exact 7.75 decimal hours');
$assert(ChecadorDurationFormatter::formatHoursMinutes(1800) === '00:30', '30m rest formats as 00:30');
$assert(ChecadorDurationFormatter::formatHoursMinutes(900) === '00:15', '15m tardiness formats as 00:15');
$assert(ChecadorDurationFormatter::formatHoursMinutes(172800) === '48:00', '48h weekly total formats as 48:00 (>24h)');
$assert(ChecadorDurationFormatter::formatHoursMinutes(345600) === '96:00', '96h fortnightly total formats as 96:00 (>24h)');
$assert(ChecadorDurationFormatter::formatHoursMinutes(405000) === '112:30', '112h 30m monthly total formats as 112:30 (>100h)');
$assert(ChecadorDurationFormatter::toDecimalHours(405000) === 112.5, '112h 30m converts to exact 112.50 decimal hours');
$assert(abs((ChecadorDurationFormatter::toExcelDuration(172800) ?? 0.0) - 2.0) < 1e-9, '48h converts to exact 2.0 Excel day fraction');
$assert(abs((ChecadorDurationFormatter::toExcelDuration(27900) ?? 0.0) - (27900 / 86400)) < 1e-12, '27900s converts to exact seconds/86400');
$assert(ChecadorDurationFormatter::formatHoursMinutes(25 + 25 + 25) === '00:01', 'Accumulating raw seconds before rounding preserves sub-minute totals (75s -> 00:01)');
$assert(ChecadorDurationFormatter::formatHoursMinutes(null) === 'No determinado'
    && ChecadorDurationFormatter::toExcelDuration(null) === null
    && ChecadorDurationFormatter::toDecimalHours(null) === null,
    'NULL seconds returns No determinado / null (never fake 00:00)');
$assert(ChecadorDurationFormatter::formatHoursMinutes(-900, true) === '-00:15'
    && ChecadorDurationFormatter::formatHoursMinutes(900, true) === '+00:15',
    'Signed schedule delta formats negative and positive durations cleanly');
$assert(ChecadorDurationFormatter::sanitizeSpreadsheetText('=SUM(A1:A9)') === "'=SUM(A1:A9)"
    && ChecadorDurationFormatter::sanitizeSpreadsheetText('+cmd|calc') === "'+cmd|calc"
    && ChecadorDurationFormatter::sanitizeSpreadsheetText('-2+3') === "'-2+3"
    && ChecadorDurationFormatter::sanitizeSpreadsheetText('@HYPERLINK("x")') === "'@HYPERLINK(\"x\")",
    'Spreadsheet formula injection payloads are neutralized with leading apostrophe');

// ---------------------------------------------------------------------------
// 2. Period resolution (weekly Thu-Wed, fortnightly 1-15/16-end, monthly, custom, auto_payroll)
// ---------------------------------------------------------------------------
$fixedClock = static fn(): DateTimeImmutable => new DateTimeImmutable('2026-12-09 18:00:00', new DateTimeZone('UTC'));
$periodSvc = new ChecadorIntegralReportSqlReadService($fixedClock, static fn(int $loc): ?int => $loc);

// Find a weekly locality and a fortnightly locality directly from RecibosNominaService
$weeklyLocality = 1;
$fortnightlyLocality = 11;
for ($i = 1; $i <= 25; $i++) {
    if (RecibosNominaService::esSemanal($i)) {
        $weeklyLocality = $i;
        break;
    }
}
for ($i = 1; $i <= 25; $i++) {
    if (!RecibosNominaService::esSemanal($i)) {
        $fortnightlyLocality = $i;
        break;
    }
}

$pWeekly = $periodSvc->resolvePeriod($fortnightlyLocality, ['mode' => 'weekly', 'anchor_date' => '2026-12-09']);
$assert($pWeekly !== null
    && $pWeekly['start_date'] === '2026-12-03'
    && $pWeekly['end_date'] === '2026-12-09'
    && $pWeekly['days_count'] === 7,
    'REP-01 weekly report resolves Thursday-Wednesday (2026-12-03..2026-12-09) even on a fortnightly station');

$pWeeklyPrev = $periodSvc->resolvePeriod($fortnightlyLocality, ['mode' => 'weekly', 'anchor_date' => '2026-12-09', 'direction' => 'previous']);
$pWeeklyNext = $periodSvc->resolvePeriod($fortnightlyLocality, ['mode' => 'weekly', 'anchor_date' => '2026-12-09', 'direction' => 'next']);
$assert($pWeeklyPrev !== null && $pWeeklyPrev['start_date'] === '2026-11-26' && $pWeeklyPrev['end_date'] === '2026-12-02'
    && $pWeeklyNext !== null && $pWeeklyNext['start_date'] === '2026-12-10' && $pWeeklyNext['end_date'] === '2026-12-16',
    'REP-01 weekly previous/next period navigation shifts exact Thu-Wed weeks');

$pFort1 = $periodSvc->resolvePeriod($weeklyLocality, ['mode' => 'fortnightly', 'anchor_date' => '2026-12-09']);
$pFort2 = $periodSvc->resolvePeriod($weeklyLocality, ['mode' => 'fortnightly', 'anchor_date' => '2026-12-09', 'direction' => 'next']);
$assert($pFort1 !== null && $pFort1['start_date'] === '2026-12-01' && $pFort1['end_date'] === '2026-12-15'
    && $pFort2 !== null && $pFort2['start_date'] === '2026-12-16' && $pFort2['end_date'] === '2026-12-31',
    'REP-01 fortnightly report resolves 1-15 and 16-end-of-month even on a weekly station');

$pMonth = $periodSvc->resolvePeriod($weeklyLocality, ['mode' => 'monthly', 'year' => 2026, 'month' => 11]);
$assert($pMonth !== null && $pMonth['start_date'] === '2026-11-01' && $pMonth['end_date'] === '2026-11-30' && $pMonth['days_count'] === 30,
    'REP-01 monthly report resolves exact full calendar month (Nov 2026 = 30 days)');

$pCustomOk = $periodSvc->resolvePeriod($weeklyLocality, ['mode' => 'custom', 'from_date' => '2026-11-01', 'to_date' => '2026-11-10']);
$pCustomBad = $periodSvc->resolvePeriod($weeklyLocality, ['mode' => 'custom', 'from_date' => '2026-10-01', 'to_date' => '2026-12-01']);
$assert($pCustomOk !== null && $pCustomOk['days_count'] === 10 && $pCustomBad === null,
    'REP-01 custom range accepts <=31 days and rejects >31 days');

$pAutoWeekly = $periodSvc->resolvePeriod($weeklyLocality, ['mode' => 'auto_payroll', 'anchor_date' => '2026-12-09']);
$pAutoFort = $periodSvc->resolvePeriod($fortnightlyLocality, ['mode' => 'auto_payroll', 'anchor_date' => '2026-12-09']);
$assert($pAutoWeekly !== null && $pAutoWeekly['period_type'] === 'week' && $pAutoWeekly['start_date'] === '2026-12-03' && $pAutoWeekly['end_date'] === '2026-12-09'
    && $pAutoFort !== null && $pAutoFort['period_type'] === 'fortnight' && $pAutoFort['start_date'] === '2026-12-01' && $pAutoFort['end_date'] === '2026-12-15',
    'NOM-01 auto_payroll automatically picks Thu-Wed for weekly stations and 1-15/16-end for fortnightly stations');

// ---------------------------------------------------------------------------
// 3. Isolated SQLite canonical dataset: hours > 24h / > 100h, nocturnal, rests, incidences,
//    effective revisions only, temporary code, synthetic worker preserved, XLSX round-trip!
// ---------------------------------------------------------------------------
$s = Capsule::schema('default');

$s->create('op_rh_localidades', static function (Blueprint $t): void {
    $t->integer('id')->primary();
    $t->integer('numlista')->nullable();
    $t->string('localidad');
});
$s->create('op_rh_puestos', static function (Blueprint $t): void {
    $t->integer('id')->primary();
    $t->string('puesto');
    $t->integer('status')->default(1);
});
$s->create('op_rh_personal', static function (Blueprint $t): void {
    $t->integer('id')->primary();
    $t->integer('id_estacion');
    $t->integer('no_colaborador')->nullable();
    $t->string('nombre_completo');
    $t->integer('puesto')->nullable();
    $t->integer('estado')->default(1);
});
$s->create('tb_usuarios', static function (Blueprint $t): void {
    $t->integer('id')->primary();
    $t->string('nombre')->nullable();
    $t->string('usuario')->nullable();
});
$s->create('op_rh_dias_dobles', static function (Blueprint $t): void {
    $t->increments('id');
    $t->integer('dia');
    $t->integer('mes');
    $t->string('descripcion');
});
$s->create('op_rh_v2_dispositivos', static function (Blueprint $t): void {
    $t->integer('id')->primary();
    $t->string('nombre');
});
$s->create('op_rh_v2_turnos_plantillas', static function (Blueprint $t): void {
    $t->integer('id')->primary();
    $t->string('nombre');
    $t->string('tipo_turno')->nullable();
});
$s->create('op_rh_v2_jornadas_programadas', static function (Blueprint $t): void {
    $t->integer('id')->primary();
    $t->integer('id_personal');
    $t->integer('id_estacion');
    $t->string('fecha_jornada_local');
    $t->integer('id_plantilla_origen')->nullable();
    $t->string('tipo_jornada')->nullable();
    $t->string('scheduled_start_utc')->nullable();
    $t->string('scheduled_end_utc')->nullable();
    $t->string('timezone_local')->nullable();
    $t->text('payload_segmentos_json')->nullable();
});
$s->create('op_rh_v2_pareos_jornada', static function (Blueprint $t): void {
    $t->integer('id')->primary();
    $t->integer('id_jornada_programada');
    $t->integer('revision_numero');
    $t->string('estado_completitud_l2')->nullable();
    $t->string('estado_pareo')->nullable();
    $t->string('fecha_jornada_local')->nullable();
    $t->string('creado_at_utc')->nullable();
});
$s->create('op_rh_v2_pareos_segmentos', static function (Blueprint $t): void {
    $t->increments('id');
    $t->integer('id_pareo_jornada');
    $t->integer('ordinal_segmento');
    $t->integer('id_marcacion_entrada')->nullable();
    $t->integer('id_marcacion_salida')->nullable();
    $t->string('estado_segmento')->nullable();
});
$s->create('op_rh_v2_calculos_jornada', static function (Blueprint $t): void {
    $t->increments('id');
    $t->integer('id_jornada_programada');
    $t->integer('id_pareo_jornada')->nullable();
    $t->integer('revision_numero');
    $t->string('estado_calculo');
    $t->integer('segundos_programados_totales')->nullable();
    $t->integer('segundos_trabajados_totales')->nullable();
    $t->integer('segundos_candidatos_fuera_horario')->nullable();
    $t->string('creado_at_utc')->nullable();
});
$s->create('op_rh_v2_calculos_segmentos', static function (Blueprint $t): void {
    $t->increments('id');
    $t->integer('id_calculo_jornada');
    $t->integer('id_pareo_segmento')->nullable();
    $t->integer('ordinal_segmento');
    $t->string('tipo_segmento');
    $t->string('estado_segmento');
    $t->integer('segundos_programados')->nullable();
    $t->integer('segundos_trabajados')->nullable();
    $t->integer('delta_llegada_segundos')->nullable();
    $t->integer('delta_salida_segundos')->nullable();
    $t->integer('segundos_candidatos_fuera_horario')->nullable();
});
$s->create('op_rh_v2_evaluaciones_administrativas', static function (Blueprint $t): void {
    $t->increments('id');
    $t->integer('id_jornada_programada');
    $t->integer('id_calculo_jornada')->nullable();
    $t->integer('revision_numero');
    $t->string('estado_evaluacion');
    $t->string('estado_revision_humana')->nullable();
    $t->string('creado_at_utc')->nullable();
});
$s->create('op_rh_v2_marcaciones_crudas', static function (Blueprint $t): void {
    $t->integer('id')->primary();
    $t->string('event_uuid');
    $t->integer('id_dispositivo')->nullable();
    $t->integer('id_estacion_resuelta');
    $t->integer('id_personal_resuelto')->nullable();
    $t->string('effective_timezone')->nullable();
    $t->string('ocurrido_at_utc');
    $t->string('recibido_at_utc');
    $t->string('metodo_captura');
    $t->string('processing_status');
});
$s->create('op_rh_v2_incidencias_maestro', static function (Blueprint $t): void {
    $t->integer('id')->primary();
    $t->string('uuid_incidencia');
    $t->integer('id_personal');
    $t->integer('id_estacion')->nullable();
    $t->integer('id_localidad');
    $t->string('tipo_incidencia');
    $t->string('alcance_incidencia')->nullable();
    $t->string('fecha_inicio_local');
    $t->string('fecha_fin_local');
    $t->string('estado_actual');
    $t->integer('revision_actual');
    $t->string('creado_at_utc')->nullable();
    $t->string('actualizado_at_utc')->nullable();
});
$s->create('op_rh_v2_incidencias_revisiones', static function (Blueprint $t): void {
    $t->integer('id')->primary();
    $t->integer('id_incidencia_maestro');
    $t->integer('revision_numero');
    $t->string('estado_revision');
    $t->text('motivo')->nullable();
    $t->integer('creado_por_usuario_id')->nullable();
    $t->integer('aprobado_por_usuario_id')->nullable();
    $t->string('creado_at_utc')->nullable();
});
$s->create('op_rh_v2_incidencias_aplicaciones', static function (Blueprint $t): void {
    $t->increments('id');
    $t->integer('id_incidencia_revision');
    $t->integer('id_jornada_programada')->nullable();
    $t->string('fecha_jornada_local')->nullable();
    $t->string('estado_aplicacion');
});
$s->create('op_rh_v2_ajustes_administrativos', static function (Blueprint $t): void {
    $t->increments('id');
    $t->integer('id_jornada_programada');
    $t->string('tipo_ajuste');
    $t->integer('revision_numero');
    $t->string('estado_ajuste');
    $t->integer('aprobado_por_usuario_id')->nullable();
});
$s->create('op_recibos_nomina_v2', static function (Blueprint $t): void {
    $t->increments('id');
    $t->integer('id_estacion');
    $t->integer('id_usuario');
    $t->integer('year');
    $t->integer('no_semana_quincena');
    $t->string('descripcion');
    $t->string('archivo_nomina')->nullable();
    $t->string('archivo_firma')->nullable();
    $t->string('archivo_aguinaldo')->nullable();
    $t->string('archivo_original')->nullable();
});

// Seed catalogs & 3 workers (including formula-injection name + synthetic worker preserved!)
$capsule->table('op_rh_localidades')->insert([
    ['id' => 1, 'numlista' => 2, 'localidad' => 'Interlomas'],
    ['id' => 8, 'numlista' => 9, 'localidad' => 'Comodines'],
]);
$capsule->table('op_rh_puestos')->insert([
    ['id' => 1, 'puesto' => 'Despachador', 'status' => 1],
    ['id' => 2, 'puesto' => 'Encargado', 'status' => 1],
]);
$capsule->table('op_rh_personal')->insert([
    ['id' => 101, 'id_estacion' => 1, 'no_colaborador' => 1001, 'nombre_completo' => 'Ana López', 'puesto' => 1, 'estado' => 1],
    ['id' => 102, 'id_estacion' => 8, 'no_colaborador' => 1002, 'nombre_completo' => '=HYPERLINK("http://bad","Carlos Comodín")', 'puesto' => 1, 'estado' => 1],
    ['id' => 103, 'id_estacion' => 1, 'no_colaborador' => 1003, 'nombre_completo' => 'PRUEBA SINTETICA CHECADOR V2 - NO REAL', 'puesto' => 2, 'estado' => 1],
]);
$capsule->table('tb_usuarios')->insert([
    ['id' => 90, 'nombre' => 'Dirección Operaciones', 'usuario' => 'dir_ops'],
]);
$capsule->table('op_rh_dias_dobles')->insert([
    ['dia' => 20, 'mes' => 11, 'descripcion' => 'Revolución Mexicana'],
]);
$capsule->table('op_rh_v2_dispositivos')->insert([
    ['id' => 50, 'nombre' => 'Lector Interlomas 01'],
]);
$capsule->table('op_rh_v2_turnos_plantillas')->insert([
    ['id' => 10, 'nombre' => 'Matutino 06:00-14:00', 'tipo_turno' => 'DIURNA'],
    ['id' => 11, 'nombre' => 'Nocturno 22:00-06:00', 'tipo_turno' => 'NOCTURNA'],
]);

// Worker 101: 6 days x 8h = 48:00 worked in Nov 16-22 (Mon-Sat, includes Nov 20 holiday + 15m tardiness + 30m credited break on day 1 + duplicate historical calc revision that MUST NOT double!)
// PLUS 1 day on Nov 22 (Sunday) DAY_OFF worked 4h (14400s) -> total 52:00 for Worker 101!
// PLUS Worker 102 (Comodín working at station 1): 8 days x 8h = 64:00 (including nocturnal shift + PENDING_SYNC incomplete day!) -> Combined station total > 100:00 (116:00)!
$segJsonWithBreak = json_encode([
    ['tipo_segmento' => 'WORK', 'hora_inicio_local' => '06:00:00', 'hora_fin_local' => '10:00:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0],
    ['tipo_segmento' => 'BREAK', 'hora_inicio_local' => '10:00:00', 'hora_fin_local' => '10:30:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0],
    ['tipo_segmento' => 'WORK', 'hora_inicio_local' => '10:30:00', 'hora_fin_local' => '14:30:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0],
]);
$nocturnalJson = json_encode([
    ['tipo_segmento' => 'WORK', 'hora_inicio_local' => '22:00:00', 'hora_fin_local' => '06:00:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 1],
]);

$jid = 1000;
$pid = 2000;
$cid = 3000;
$w101Dates = ['2026-11-16', '2026-11-17', '2026-11-18', '2026-11-19', '2026-11-20', '2026-11-21'];
foreach ($w101Dates as $idx => $d) {
    $jid++; $pid++;
    $capsule->table('op_rh_v2_jornadas_programadas')->insert([
        'id' => $jid, 'id_personal' => 101, 'id_estacion' => 1, 'fecha_jornada_local' => $d,
        'id_plantilla_origen' => 10, 'tipo_jornada' => 'DIURNA',
        'scheduled_start_utc' => $d . ' 12:00:00', 'scheduled_end_utc' => $d . ' 20:30:00',
        'timezone_local' => 'America/Mexico_City', 'payload_segmentos_json' => $segJsonWithBreak,
    ]);
    $capsule->table('op_rh_v2_pareos_jornada')->insert([
        'id' => $pid, 'id_jornada_programada' => $jid, 'revision_numero' => 1,
        'estado_completitud_l2' => 'VERIFIED', 'estado_pareo' => 'EXACT_PAIR', 'fecha_jornada_local' => $d,
    ]);
    // Insert an OBSOLETE rev=1 calculation + EFFECTIVE rev=2 calculation on day 0 to prove ZERO duplication!
    if ($idx === 0) {
        $cid++;
        $capsule->table('op_rh_v2_calculos_jornada')->insert([
            'id' => $cid, 'id_jornada_programada' => $jid, 'id_pareo_jornada' => $pid, 'revision_numero' => 1,
            'estado_calculo' => 'CALCULATED', 'segundos_programados_totales' => 28800,
            'segundos_trabajados_totales' => 99999, 'segundos_candidatos_fuera_horario' => 77777,
        ]);
    }
    $cid++;
    $effectiveCalcId = $cid;
    $capsule->table('op_rh_v2_calculos_jornada')->insert([
        'id' => $effectiveCalcId, 'id_jornada_programada' => $jid, 'id_pareo_jornada' => $pid, 'revision_numero' => $idx === 0 ? 2 : 1,
        'estado_calculo' => 'CALCULATED', 'segundos_programados_totales' => 28800,
        'segundos_trabajados_totales' => 28800, 'segundos_candidatos_fuera_horario' => $idx === 0 ? 1800 : 0,
    ]);
    if ($idx === 0) {
        // 15m tardiness (900s), 10m early departure (-600s), 30m credited break (1800s)
        $capsule->table('op_rh_v2_calculos_segmentos')->insert([
            ['id_calculo_jornada' => $effectiveCalcId, 'ordinal_segmento' => 1, 'tipo_segmento' => 'WORK', 'estado_segmento' => 'CALCULATED', 'segundos_programados' => 14400, 'segundos_trabajados' => 14400, 'delta_llegada_segundos' => 900, 'delta_salida_segundos' => 0, 'segundos_candidatos_fuera_horario' => 0],
            ['id_calculo_jornada' => $effectiveCalcId, 'ordinal_segmento' => 2, 'tipo_segmento' => 'BREAK', 'estado_segmento' => 'CALCULATED', 'segundos_programados' => 1800, 'segundos_trabajados' => 1800, 'delta_llegada_segundos' => 0, 'delta_salida_segundos' => 0, 'segundos_candidatos_fuera_horario' => 0],
            ['id_calculo_jornada' => $effectiveCalcId, 'ordinal_segmento' => 3, 'tipo_segmento' => 'WORK', 'estado_segmento' => 'CALCULATED', 'segundos_programados' => 14400, 'segundos_trabajados' => 14400, 'delta_llegada_segundos' => 0, 'delta_salida_segundos' => -600, 'segundos_candidatos_fuera_horario' => 1800],
        ]);
    }
    $capsule->table('op_rh_v2_evaluaciones_administrativas')->insert([
        'id_jornada_programada' => $jid, 'id_calculo_jornada' => $effectiveCalcId, 'revision_numero' => 1,
        'estado_evaluacion' => 'NORMAL_COMPLETED', 'estado_revision_humana' => 'NOT_REQUIRED',
    ]);
}

// Worker 101 Sunday Nov 22: DAY_OFF worked 4h (14400s)
$jid++; $pid++; $cid++;
$capsule->table('op_rh_v2_jornadas_programadas')->insert([
    'id' => $jid, 'id_personal' => 101, 'id_estacion' => 1, 'fecha_jornada_local' => '2026-11-22',
    'tipo_jornada' => 'DAY_OFF', 'timezone_local' => 'America/Mexico_City',
]);
$capsule->table('op_rh_v2_pareos_jornada')->insert([
    'id' => $pid, 'id_jornada_programada' => $jid, 'revision_numero' => 1,
    'estado_completitud_l2' => 'VERIFIED', 'estado_pareo' => 'EXACT_PAIR', 'fecha_jornada_local' => '2026-11-22',
]);
$capsule->table('op_rh_v2_calculos_jornada')->insert([
    'id' => $cid, 'id_jornada_programada' => $jid, 'id_pareo_jornada' => $pid, 'revision_numero' => 1,
    'estado_calculo' => 'CALCULATED', 'segundos_programados_totales' => 0,
    'segundos_trabajados_totales' => 14400, 'segundos_candidatos_fuera_horario' => 14400,
]);

// Worker 102 (Comodín): 8 nocturnal shifts x 8h = 64:00 (Nov 16-23) + 1 PENDING_SYNC incomplete shift on Nov 24 (zero placeholder MUST NOT become 00:00!)
$w102Dates = ['2026-11-16', '2026-11-17', '2026-11-18', '2026-11-19', '2026-11-20', '2026-11-21', '2026-11-22', '2026-11-23'];
foreach ($w102Dates as $d) {
    $jid++; $pid++; $cid++;
    $capsule->table('op_rh_v2_jornadas_programadas')->insert([
        'id' => $jid, 'id_personal' => 102, 'id_estacion' => 1, 'fecha_jornada_local' => $d,
        'id_plantilla_origen' => 11, 'tipo_jornada' => 'NOCTURNA',
        'scheduled_start_utc' => $d . ' 04:00:00', 'scheduled_end_utc' => $d . ' 12:00:00',
        'timezone_local' => 'America/Mexico_City', 'payload_segmentos_json' => $nocturnalJson,
    ]);
    $capsule->table('op_rh_v2_pareos_jornada')->insert([
        'id' => $pid, 'id_jornada_programada' => $jid, 'revision_numero' => 1,
        'estado_completitud_l2' => 'VERIFIED', 'estado_pareo' => 'EXACT_PAIR', 'fecha_jornada_local' => $d,
    ]);
    $capsule->table('op_rh_v2_calculos_jornada')->insert([
        'id' => $cid, 'id_jornada_programada' => $jid, 'id_pareo_jornada' => $pid, 'revision_numero' => 1,
        'estado_calculo' => 'CALCULATED', 'segundos_programados_totales' => 28800,
        'segundos_trabajados_totales' => 28800, 'segundos_candidatos_fuera_horario' => 0,
    ]);
}
// Worker 102 Nov 24: PENDING_SYNC_COMPLETION -> must count as incomplete and emit null/No determinado in Daily!
$jid++; $pid++; $cid++;
$pendingJourneyId = $jid;
$capsule->table('op_rh_v2_jornadas_programadas')->insert([
    'id' => $pendingJourneyId, 'id_personal' => 102, 'id_estacion' => 1, 'fecha_jornada_local' => '2026-11-24',
    'id_plantilla_origen' => 11, 'tipo_jornada' => 'NOCTURNA', 'timezone_local' => 'America/Mexico_City',
]);
$capsule->table('op_rh_v2_pareos_jornada')->insert([
    'id' => $pid, 'id_jornada_programada' => $pendingJourneyId, 'revision_numero' => 1,
    'estado_completitud_l2' => 'UNKNOWN', 'estado_pareo' => 'PENDING_SYNC', 'fecha_jornada_local' => '2026-11-24',
]);
$capsule->table('op_rh_v2_calculos_jornada')->insert([
    'id' => $cid, 'id_jornada_programada' => $pendingJourneyId, 'id_pareo_jornada' => $pid, 'revision_numero' => 1,
    'estado_calculo' => 'PENDING_SYNC_COMPLETION', 'segundos_programados_totales' => 28800,
    'segundos_trabajados_totales' => 0, 'segundos_candidatos_fuera_horario' => 0,
]);

// Raw punch with TEMPORARY_CODE linked to Worker 101's first pairing
$capsule->table('op_rh_v2_marcaciones_crudas')->insert([
    [
        'id' => 9001, 'event_uuid' => 'aaaa1111-2222-3333-4444-555566667777', 'id_dispositivo' => 50,
        'id_estacion_resuelta' => 1, 'id_personal_resuelto' => 101, 'effective_timezone' => 'America/Mexico_City',
        'ocurrido_at_utc' => '2026-11-16 12:15:00', 'recibido_at_utc' => '2026-11-16 12:15:03',
        'metodo_captura' => 'TEMPORARY_CODE', 'processing_status' => 'RECEIVED',
    ],
]);
$capsule->table('op_rh_v2_pareos_segmentos')->insert([
    ['id_pareo_jornada' => 2001, 'ordinal_segmento' => 1, 'id_marcacion_entrada' => 9001, 'id_marcacion_salida' => null, 'estado_segmento' => 'COMPLETE'],
]);

// Incidences: 1 ACTIVE DISABILITY (clinical detail sanitized!) + 1 PENDING VACATION (with formula injection attempt in reason!)
// + 1 cross-boundary PERMISSION (2026-11-14..2026-11-17 overlapping Fortnight 22 2026-11-16..2026-11-30 on 2026-11-16..2026-11-17)
$capsule->table('op_rh_v2_incidencias_maestro')->insert([
    ['id' => 700, 'uuid_incidencia' => 'inc-700', 'id_personal' => 101, 'id_localidad' => 1, 'tipo_incidencia' => 'DISABILITY', 'fecha_inicio_local' => '2026-11-25', 'fecha_fin_local' => '2026-11-26', 'estado_actual' => 'ACTIVE', 'revision_actual' => 1],
    ['id' => 701, 'uuid_incidencia' => 'inc-701', 'id_personal' => 102, 'id_localidad' => 1, 'tipo_incidencia' => 'VACATION', 'fecha_inicio_local' => '2026-11-27', 'fecha_fin_local' => '2026-11-28', 'estado_actual' => 'PENDING_APPROVAL', 'revision_actual' => 1],
    ['id' => 702, 'uuid_incidencia' => 'inc-702', 'id_personal' => 101, 'id_localidad' => 1, 'tipo_incidencia' => 'PERMISSION', 'fecha_inicio_local' => '2026-11-14', 'fecha_fin_local' => '2026-11-17', 'estado_actual' => 'ACTIVE', 'revision_actual' => 1],
]);
$capsule->table('op_rh_v2_incidencias_revisiones')->insert([
    ['id' => 7001, 'id_incidencia_maestro' => 700, 'revision_numero' => 1, 'estado_revision' => 'ACTIVE', 'motivo' => 'Diagnóstico médico confidencial X', 'creado_por_usuario_id' => 90, 'aprobado_por_usuario_id' => 90, 'creado_at_utc' => '2026-11-25 14:00:00'],
    ['id' => 7002, 'id_incidencia_maestro' => 701, 'revision_numero' => 1, 'estado_revision' => 'PENDING_APPROVAL', 'motivo' => '=1+1 Vacaciones familiares', 'creado_por_usuario_id' => 90, 'aprobado_por_usuario_id' => null, 'creado_at_utc' => '2026-11-26 14:00:00'],
    ['id' => 7003, 'id_incidencia_maestro' => 702, 'revision_numero' => 1, 'estado_revision' => 'ACTIVE', 'motivo' => 'Trámite personal autorizado', 'creado_por_usuario_id' => 90, 'aprobado_por_usuario_id' => 90, 'creado_at_utc' => '2026-11-13 14:00:00'],
]);
// Non-monetary payroll reference for Worker 101 (fortnight 22 = Nov 16-30, 2026)
$capsule->table('op_recibos_nomina_v2')->insert([
    ['id_estacion' => 1, 'id_usuario' => 101, 'year' => 2026, 'no_semana_quincena' => 22, 'descripcion' => 'Quincena', 'archivo_nomina' => 'recibo_101.pdf', 'archivo_firma' => 'firma_101.pdf'],
]);

// Build integral dataset for 2026-11-16..2026-11-30 (Fortnight 22)
$pNovFort2 = $periodSvc->resolvePeriod(1, ['mode' => 'fortnightly', 'year' => 2026, 'number' => 22]);
$resAll = $periodSvc->buildIntegralDataset(1, $pNovFort2, [
    'workplace_name' => 'Interlomas',
    'actor_name' => 'Dirección Operaciones',
    'include_payroll_references' => true,
]);
$assert(($resAll['ok'] ?? false) === true, 'buildIntegralDataset executes cleanly for all personnel (fortnight 22)');
$dAll = $resAll['data'];

$byWorker = [];
foreach ($dAll['summary_rows'] as $sr) {
    $byWorker[$sr['worker_id']] = $sr;
}

// Verify synthetic worker NOT excluded by name
$assert(isset($byWorker[103]) && str_contains($byWorker[103]['worker_name'], 'PRUEBA SINTETICA'),
    'Synthetic worker is NEVER excluded by name');

// Verify Worker 101: 48h + 4h Sunday DAY_OFF = 52:00 (187200s), NO duplicate from rev=1 (99999s!), tardiness 00:15, early dep 00:10, credited break 00:30, computable break NULL, recognized overtime NULL, holiday 08:00, Sunday 04:00, disability = 2 days, payroll ref found
$w101 = $byWorker[101] ?? [];
$assert(($w101['worked_seconds'] ?? -1) === 187200
    && ($w101['formatted']['worked_hours'] ?? '') === '52:00'
    && ($w101['formatted']['worked_decimal'] ?? '') === '52.00',
    'Worker 101 effective revisions sum to exact 52:00 (187200s, excluding obsolete rev=1)');
$assert(($w101['tardiness_seconds'] ?? -1) === 900 && ($w101['formatted']['tardiness_hours'] ?? '') === '00:15'
    && ($w101['early_departure_seconds'] ?? -1) === 600 && ($w101['formatted']['early_departure_hours'] ?? '') === '00:10',
    'Worker 101 tardiness (00:15) and early departure (00:10) come from persisted segment calculations');
$assert(($w101['rest_credited_seconds'] ?? -1) === 1800 && ($w101['formatted']['rest_credited_hours'] ?? '') === '00:30'
    && array_key_exists('rest_computable_as_work_seconds', $w101) && $w101['rest_computable_as_work_seconds'] === null
    && ($w101['formatted']['rest_computable_hours'] ?? '') === 'No determinado',
    'Worker 101 distinguishes credited break (00:30) from LFT Art. 64 computable-as-work (No determinado)');
$assert(($w101['extraordinary_candidate_seconds'] ?? -1) === 16200
    && array_key_exists('extraordinary_recognized_seconds', $w101) && $w101['extraordinary_recognized_seconds'] === null
    && ($w101['formatted']['extraordinary_recognized_hours'] ?? '') === 'No determinado',
    'Candidate outside-schedule hours are NEVER treated as recognized/authorized overtime');
$assert(($w101['holiday_worked_seconds'] ?? -1) === 28800 && ($w101['sunday_worked_seconds'] ?? -1) === 14400
    && ($w101['weekly_rest_worked_seconds'] ?? -1) === 14400,
    'Holiday (08:00), Sunday (04:00), and DAY_OFF rest worked hours (04:00) accumulate accurately');
$assert(($w101['disabilities'] ?? -1) === 2 && str_contains((string) ($w101['payroll_reference_summary'] ?? ''), 'Referencia #'),
    'Active disability counts 2 days and non-monetary payroll reference is linked');

// Verify Worker 101 PER-01 projection reuse (ChecadorPayrollAttendanceProjection::summarize)
$assert(($w101['per01_projection']['confirmed_days'] ?? -1) === 7
    && ($w101['per01_projection']['period_days'] ?? -1) === 15
    && array_key_exists('total_seconds', $w101['per01_projection'] ?? [])
    && $w101['per01_projection']['total_seconds'] === null
    && ($w101['per01_projection']['partial_seconds'] ?? -1) === 187200
    && ($w101['per01_projection']['confirmed_hours'] ?? '') === '52:00',
    'REP-01/NOM-01 delegates period attendance confirmation to ChecadorPayrollAttendanceProjection::summarize (7/15 days, 52:00 partial)');

// Verify Worker 102 (Comodín): adscription = Comodines, worked = Interlomas, 64:00 worked, 1 incomplete PENDING_SYNC, 1 pending incidence, rest_credited = NULL (No determinado)
$w102 = $byWorker[102] ?? [];
$assert(($w102['adscription_station'] ?? '') === 'Comodines'
    && ($w102['worked_station'] ?? '') === 'Interlomas'
    && ($w102['worked_seconds'] ?? -1) === 230400
    && ($w102['formatted']['worked_hours'] ?? '') === '64:00'
    && ($w102['incomplete_journeys'] ?? -1) === 1
    && ($w102['pending_incidences'] ?? -1) === 1
    && array_key_exists('rest_credited_seconds', $w102) && $w102['rest_credited_seconds'] === null,
    'Comodín worker preserves adscription vs worked station, 64:00 nocturnal worked hours, 1 incomplete PENDING_SYNC, and NULL uncredited rest');

// Verify Grand Total > 100 hours: 52:00 + 64:00 = 116:00 (417600s)
$assert(($dAll['grand_totals']['worked_seconds'] ?? -1) === 417600
    && ($dAll['grand_totals']['formatted']['worked_hours'] ?? '') === '116:00'
    && ($dAll['grand_totals']['formatted']['worked_decimal'] ?? '') === '116.00',
    'Grand total exceeds 100 hours cleanly (116:00 / 116.00 h)');

// Verify PENDING_SYNC daily row emits No determinado (never 00:00)
$pendingDaily = null;
foreach ($dAll['daily_rows'] as $dr) {
    if ($dr['journey_id'] === $pendingJourneyId) {
        $pendingDaily = $dr;
    }
}
$assert($pendingDaily !== null && $pendingDaily['worked_seconds'] === null && $pendingDaily['worked_hours'] === 'No determinado'
    && $pendingDaily['result_nature'] === 'Provisional',
    'PENDING_SYNC_COMPLETION daily row emits No determinado (never fake 00:00) and Provisional nature');

// Verify TEMPORARY_CODE raw punch & credited labor date
$assert(count($dAll['raw_punches_rows']) === 1
    && ($dAll['raw_punches_rows'][0]['capture_method_label'] ?? '') === 'Código temporal'
    && ($dAll['raw_punches_rows'][0]['credited_labor_date'] ?? '') === '2026-11-16',
    'Raw punch sheet formats TEMPORARY_CODE as Código temporal and resolves effective credited labor date');

// Verify clinical medical privacy sanitization AND cross-boundary incidence overlap (§6)
$disabilityRow = null;
$crossBoundaryRow = null;
foreach ($dAll['incidences_rows'] as $ir) {
    if (($ir['type_code'] ?? '') === 'DISABILITY') {
        $disabilityRow = $ir;
    }
    if (($ir['type_code'] ?? '') === 'PERMISSION') {
        $crossBoundaryRow = $ir;
    }
}
$assert($disabilityRow !== null && !str_contains((string) $disabilityRow['authorized_reason'], 'Diagnóstico médico confidencial'),
    'Incidences sheet avoids exposing raw sensitive medical diagnostic text');
$assert($crossBoundaryRow !== null
    && ($crossBoundaryRow['original_date_range'] ?? '') === '2026-11-14 a 2026-11-17'
    && ($crossBoundaryRow['overlap_date_range'] ?? '') === '2026-11-16 a 2026-11-17'
    && ($crossBoundaryRow['overlap_days_count'] ?? 0) === 2
    && ($crossBoundaryRow['crosses_period_boundary'] ?? false) === true,
    'Cross-boundary incidence preserves original period (2026-11-14..2026-11-17) and explicitly shows period overlap (2026-11-16..2026-11-17)');

// Verify Labor Compliance Sheet 6 groups by Monday-Sunday labor week (NOT fortnight!) and flags Worker 101 52:00 > 48:00
$w101Comp = null;
foreach ($dAll['compliance_rows'] as $cr) {
    if ($cr['worker_id'] === 101 && str_starts_with($cr['evaluation_week'], '2026-11-16')) {
        $w101Comp = $cr;
    }
}
$assert($w101Comp !== null
    && $w101Comp['evaluation_week'] === '2026-11-16 a 2026-11-22 (Lun–Dom)'
    && $w101Comp['worked_hours'] === '52:00'
    && $w101Comp['ordinary_hours'] === '48:00'
    && str_contains($w101Comp['possible_excess_text'], '04:00'),
    'Labor compliance groups by Monday-Sunday labor week and flags 52:00 vs 48:00 reference (+04:00)');

// Verify individual worker filter works cleanly
$resSingle = $periodSvc->buildIntegralDataset(1, $pNovFort2, ['worker_id' => 101, 'workplace_name' => 'Interlomas']);
$assert(($resSingle['ok'] ?? false) === true && count($resSingle['data']['summary_rows']) === 1
    && $resSingle['data']['summary_rows'][0]['worker_id'] === 101,
    'Individual worker filter restricts summary cleanly to requested collaborator');

// ---------------------------------------------------------------------------
// 4. Real PhpSpreadsheet XLSX Generation + Binary Round-Trip Verification (REP-01C + NOM-01)
// ---------------------------------------------------------------------------
$integralBook = ChecadorIntegralExcelExporter::buildIntegralWorkbook($dAll);
$integralBytes = ChecadorIntegralExcelExporter::toBinary($integralBook);
$assert(strlen($integralBytes) > 5000 && str_starts_with($integralBytes, 'PK'), 'Integral XLSX generates valid ZIP/OOXML binary');

$tmpIntegral = tempnam(sys_get_temp_dir(), 'rep01_');
file_put_contents($tmpIntegral, $integralBytes);
$loadedIntegral = IOFactory::load($tmpIntegral);
@unlink($tmpIntegral);

$expectedSheets = [
    'Resumen general',
    'Asistencia diaria',
    'Marcaciones originales',
    'Jornadas y descansos',
    'Incidencias',
    'Cumplimiento laboral',
    'Trazabilidad',
];
$assert($loadedIntegral->getSheetNames() === $expectedSheets,
    'Integral XLSX contains exact 7 institutional sheets in canonical order');

$s1 = $loadedIntegral->getSheetByName('Resumen general');
$anaRow = null;
$carlosRow = null;
for ($r = 5; $r <= 7; $r++) {
    $nameVal = (string) $s1->getCell('B' . $r)->getValue();
    if ($nameVal === 'Ana López') $anaRow = $r;
    if (str_contains($nameVal, 'Carlos Comodín')) $carlosRow = $r;
}
$assert($anaRow !== null && $carlosRow !== null, 'Integral XLSX includes both Ana López and Carlos Comodín rows');
$anaWorkedCell = $s1->getCell('O' . $anaRow);
$assert($anaWorkedCell->getDataType() === DataType::TYPE_NUMERIC
    && abs(((float) $anaWorkedCell->getValue()) - (187200 / 86400)) < 1e-9
    && $s1->getStyle('O' . $anaRow)->getNumberFormat()->getFormatCode() === '[h]:mm',
    'Integral XLSX writes duration cells as numeric seconds/86400 with [h]:mm format');
$assert(str_starts_with((string) $s1->getCell('B' . $carlosRow)->getValue(), "'=HYPERLINK"),
    'Integral XLSX neutralizes formula injection in worker name cell');
$assert($s1->getCell('O8')->getValue() === '=IF(COUNT(O5:O7)=0,"No determinado",SUM(O5:O7))'
    && $s1->getStyle('O8')->getNumberFormat()->getFormatCode() === '[h]:mm'
    && abs(((float) $s1->getCell('O8')->getCalculatedValue()) - (417600 / 86400)) < 1e-9,
    'Technical 7-sheet XLSX totals row uses anti-false-zero =IF(COUNT=0,"No determinado",SUM) evaluating to 116:00 (>100h)');
$assert($s1->getCell('A8')->getValue() === 'TOTALES PARCIALES'
    && str_contains((string) $s1->getCell('AC8')->getValue(), 'Asistencia parcial'),
    'Technical 7-sheet XLSX identifies per-metric partial totals coherently with Portal3');
$assert($s1->getCell('R' . $anaRow)->getValue() === 'No determinado' && $s1->getCell('W' . $anaRow)->getValue() === 'No determinado',
    'Integral XLSX writes No determinado (never fake 00:00) for unavailable metrics');
$assert($s1->getAutoFilter()->getRange() === 'A4:AC7' && $s1->getFreezePane() === 'A5',
    'Technical 7-sheet XLSX AutoFilter strictly excludes totals row (A4:AC7, excluding row 8) and freezes header panes');

// Corporate 5-sheet Assistance XLSX round-trip (§5, §8)
$corpBook = ChecadorIntegralExcelExporter::buildCorporateIntegralWorkbook($dAll);
$corpBytes = ChecadorIntegralExcelExporter::toBinary($corpBook);
$tmpCorp = tempnam(sys_get_temp_dir(), 'rep01_corp_');
file_put_contents($tmpCorp, $corpBytes);
$loadedCorp = IOFactory::load($tmpCorp);
@unlink($tmpCorp);

$assert($loadedCorp->getSheetNames() === ['Resumen ejecutivo', 'Personal', 'Detalle diario', 'Incidencias', 'Marcaciones'],
    'Corporate Assistance XLSX contains exact 5 executive sheets');
$cSummary = $loadedCorp->getSheetByName('Resumen ejecutivo');
$assert(str_contains((string) $cSummary->getCell('B7')->getValue(), 'Todo el personal autorizado'),
    'Corporate Assistance Executive Summary explicitly states export scope (Todo el personal autorizado)');
$cPers = $loadedCorp->getSheetByName('Personal');
$assert($cPers->getCell('H8')->getValue() === '=IF(COUNT(H5:H7)=0,"No determinado",SUM(H5:H7))'
    && abs(((float) $cPers->getCell('H8')->getCalculatedValue()) - (417600 / 86400)) < 1e-9
    && $cPers->getStyle('H8')->getNumberFormat()->getFormatCode() === '[h]:mm'
    && $cPers->getAutoFilter()->getRange() === 'A4:N7',
    'Corporate Assistance Personal sheet computes exact 116:00 total with [h]:mm anti-false-zero formula and AutoFilter excluding totals row (A4:N7)');
$cInc = $loadedCorp->getSheetByName('Incidencias');
$assert($cInc->getCell('B4')->getValue() === 'Periodo original de incidencia'
    && $cInc->getCell('C4')->getValue() === 'Fechas en el periodo consultado',
    'Corporate Assistance Incidencias sheet distinguishes original incidence period from queried period overlap');

// Corporate 4-sheet Payroll NOM-01 XLSX round-trip (§7, §8)
$payrollBook = ChecadorIntegralExcelExporter::buildPayrollWorkbook($dAll);
$payrollBytes = ChecadorIntegralExcelExporter::toBinary($payrollBook);
$tmpPayroll = tempnam(sys_get_temp_dir(), 'nom01_');
file_put_contents($tmpPayroll, $payrollBytes);
$loadedPayroll = IOFactory::load($tmpPayroll);
@unlink($tmpPayroll);

$assert($loadedPayroll->getSheetNames() === ['Resumen ejecutivo', 'Personal', 'Detalle diario', 'Incidencias'],
    'Corporate NOM-01 Payroll XLSX contains exact 4 institutional sheets');
$ps1 = $loadedPayroll->getSheetByName('Personal');
$pAnaRow = null;
for ($r = 5; $r <= 7; $r++) {
    if ((string) $ps1->getCell('B' . $r)->getValue() === 'Ana López') $pAnaRow = $r;
}
$assert($pAnaRow !== null
    && $ps1->getCell('K' . $pAnaRow)->getDataType() === DataType::TYPE_NUMERIC
    && $ps1->getStyle('K' . $pAnaRow)->getNumberFormat()->getFormatCode() === '[h]:mm'
    && $ps1->getCell('L' . $pAnaRow)->getDataType() === DataType::TYPE_NUMERIC
    && abs(((float) $ps1->getCell('L' . $pAnaRow)->getValue()) - 52.0) < 1e-9
    && $ps1->getStyle('L' . $pAnaRow)->getNumberFormat()->getFormatCode() === '0.00'
    && $ps1->getCell('L8')->getValue() === '=IF(COUNT(L5:L7)=0,"No determinado",SUM(L5:L7))'
    && abs(((float) $ps1->getCell('L8')->getCalculatedValue()) - 116.0) < 1e-9
    && $ps1->getAutoFilter()->getRange() === 'A4:S7',
    'Corporate NOM-01 Payroll XLSX includes selective decimal hours (0.00), anti-false-zero totals, and AutoFilter excluding totals row (A4:S7)');

// Individual export scope explicit in Resumen ejecutivo (§8)
$singleBook = ChecadorIntegralExcelExporter::buildCorporateIntegralWorkbook($resSingle['data']);
$assert(str_contains((string) $singleBook->getSheetByName('Resumen ejecutivo')->getCell('B7')->getValue(), 'Consulta individual — Ana López'),
    'Individual worker export explicitly declares Consulta individual scope in Executive Summary');

// Technical Payroll NOM-01 XLSX preserved (§7)
$techPayrollBook = ChecadorIntegralExcelExporter::buildTechnicalPayrollWorkbook($dAll);
$assert($techPayrollBook->getSheetNames() === ['Consolidado Nómina', 'Detalle diario', 'Incidencias y pendientes', 'Trazabilidad']
    && $techPayrollBook->getSheetByName('Consolidado Nómina')->getAutoFilter()->getRange() === 'A4:AC7',
    'Technical NOM-01 Payroll XLSX preserves 4 detailed technical sheets and excludes totals row from AutoFilter');

// CRITICAL §3 REGRESSION: All-unknown durations (zero persisted journeys — exact Week 49 scenario!) MUST evaluate to "No determinado" (ZERO false 0:00 or 0.00!)
$pEmptyWeek = $periodSvc->resolvePeriod(1, ['mode' => 'weekly', 'anchor_date' => '2026-12-09']);
$resEmpty = $periodSvc->buildIntegralDataset(1, $pEmptyWeek, ['workplace_name' => 'Interlomas', 'include_payroll_references' => true]);
$assert(($resEmpty['ok'] ?? false) === true
    && ($resEmpty['data']['grand_totals']['totals_state'] ?? '') === 'none'
    && str_contains((string) ($resEmpty['data']['grand_totals']['totals_status_label'] ?? ''), '0 faltas acreditadas ≠ asistencia completa'),
    'All-unknown period reports totals_state=none and clarifies 0 credited absences != full attendance');

$emptyCorpBytes = ChecadorIntegralExcelExporter::toBinary(ChecadorIntegralExcelExporter::buildCorporateIntegralWorkbook($resEmpty['data']));
$tmpEmptyCorp = tempnam(sys_get_temp_dir(), 'rep01_empty_');
file_put_contents($tmpEmptyCorp, $emptyCorpBytes);
$loadedEmptyCorp = IOFactory::load($tmpEmptyCorp);
@unlink($tmpEmptyCorp);
$emptyTotalRow = 5 + count($resEmpty['data']['summary_rows']);
$ecPers = $loadedEmptyCorp->getSheetByName('Personal');
$assert($ecPers->getCell('H' . $emptyTotalRow)->getCalculatedValue() === 'No determinado'
    && $ecPers->getCell('G' . $emptyTotalRow)->getCalculatedValue() === 'No determinado'
    && $ecPers->getCell('D' . $emptyTotalRow)->getCalculatedValue() === 'No determinado'
    && $ecPers->getCell('A' . $emptyTotalRow)->getValue() === 'TOTALES DISPONIBLES',
    'All-unknown Corporate Assistance XLSX totals evaluate to "No determinado" (ZERO false 0:00) with TOTALES DISPONIBLES corporate label');

$emptyPayBytes = ChecadorIntegralExcelExporter::toBinary(ChecadorIntegralExcelExporter::buildPayrollWorkbook($resEmpty['data']));
$tmpEmptyPay = tempnam(sys_get_temp_dir(), 'nom01_empty_');
file_put_contents($tmpEmptyPay, $emptyPayBytes);
$loadedEmptyPay = IOFactory::load($tmpEmptyPay);
@unlink($tmpEmptyPay);
$epPers = $loadedEmptyPay->getSheetByName('Personal');
$assert($epPers->getCell('K' . $emptyTotalRow)->getCalculatedValue() === 'No determinado'
    && $epPers->getCell('L' . $emptyTotalRow)->getCalculatedValue() === 'No determinado',
    'All-unknown Corporate Payroll XLSX totals evaluate to "No determinado" for BOTH [h]:mm and decimal (ZERO false 0:00/0.00)');

// CRITICAL §10 REGRESSION: Legitimate accredited ZERO (0 seconds calculated on valid CALCULATED row) MUST preserve numeric 0.0!
$dZero = $resEmpty['data'];
$dZero['summary_rows'] = [array_merge($dZero['summary_rows'][0], [
    'worked_seconds' => 0,
    'scheduled_seconds' => 28800,
    'completeness_code' => 'complete',
    'completeness_status' => 'Definitivo (7/7 días confirmados)',
])];
$dZero['grand_totals']['totals_state'] = 'complete';
$dZero['grand_totals']['totals_status_label'] = 'Total completo (1/1 colaboradores confirmados)';
$zeroBytes = ChecadorIntegralExcelExporter::toBinary(ChecadorIntegralExcelExporter::buildCorporateIntegralWorkbook($dZero));
$tmpZero = tempnam(sys_get_temp_dir(), 'rep01_zero_');
file_put_contents($tmpZero, $zeroBytes);
$loadedZero = IOFactory::load($tmpZero);
@unlink($tmpZero);
$zPers = $loadedZero->getSheetByName('Personal');
$assert(is_numeric($zPers->getCell('H6')->getCalculatedValue()) && (float) $zPers->getCell('H6')->getCalculatedValue() === 0.0
    && $zPers->getCell('A6')->getValue() === 'TOTALES GENERALES',
    'Legitimate accredited zero preserves numeric 0.0 (00:00) in Excel total formula');

// ---------------------------------------------------------------------------
// 5. Real local MariaDB read-only smoke test (ZERO writes, ZERO PREPROD)
// ---------------------------------------------------------------------------
$realCapsule = new Capsule();
Dotenv\Dotenv::createImmutable(__DIR__ . '/..')->safeLoad();
$appEnv = strtolower(trim((string) ($_ENV['APP_ENV'] ?? '')));
if (in_array($appEnv, ['dev', 'development', 'local', ''], true) && ($_ENV['DB_HOST'] ?? '') === 'localhost') {
    $realCapsule->addConnection([
        'driver' => 'mysql',
        'host' => $_ENV['DB_HOST'] ?? 'localhost',
        'port' => (int) ($_ENV['DB_PORT'] ?? 3306),
        'database' => $_ENV['DB_DATABASE'] ?? 'bd_admongas',
        'username' => $_ENV['DB_USERNAME'] ?? 'root',
        'password' => $_ENV['DB_PASSWORD'] ?? '',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'prefix' => '',
    ], 'default');
    $realCapsule->setAsGlobal();
    $realCapsule->bootEloquent();

    $realSvc = new ChecadorIntegralReportSqlReadService();
    $realP = $realSvc->resolvePeriod(1, ['mode' => 'weekly', 'anchor_date' => '2026-12-09']);
    $realRes = $realSvc->buildIntegralDataset(1, $realP, ['workplace_name' => 'Interlomas', 'include_payroll_references' => true]);
    $realPdo = Capsule::connection('default')->getPdo();
    $assert(($realRes['ok'] ?? false) === true && $realPdo->inTransaction() === false,
        'Real local MariaDB REP-01/NOM-01 read-only snapshot succeeds cleanly under SET TRANSACTION READ ONLY');
    $realMc = $realRes['data']['grand_totals']['metric_completeness'] ?? [];
    $realSchedMc = $realMc['scheduled_seconds'] ?? [];
    $realWorkedMc = $realMc['worked_seconds'] ?? [];
    $assert(($realRes['data']['counts']['scheduled_from_assignments_days'] ?? 0) > 0
        && ($realRes['data']['grand_totals']['scheduled_seconds'] ?? 0) > 0
        && array_key_exists('worked_seconds', $realRes['data']['grand_totals'])
        && $realRes['data']['grand_totals']['worked_seconds'] === null
        && ($realRes['data']['grand_totals']['totals_state'] ?? '') === 'none'
        && ($realSchedMc['state'] ?? '') === 'partial'
        && str_starts_with((string) ($realSchedMc['label'] ?? ''), 'Horas programadas parciales:')
        && str_contains((string) ($realSchedMc['detail'] ?? ''), 'colaboradores con información')
        && ($realWorkedMc['state'] ?? '') === 'none',
        'Real local MariaDB Week 49 Interlomas reports independent per-metric completeness (scheduled partial vs worked none) without hardcoding');

    // Verify §7 scheduled daily detail in Excel Detalle diario when assignments exist without journeys
    $realDailyRows = $realRes['data']['daily_rows'] ?? [];
    $hasScheduleOnlyDaily = false;
    foreach ($realDailyRows as $rdr) {
        if (!empty($rdr['is_schedule_only'])
            && ($rdr['recorded_entry_local'] ?? '') === 'N/D'
            && array_key_exists('worked_seconds', $rdr) && $rdr['worked_seconds'] === null
            && str_contains((string) ($rdr['journey_status'] ?? ''), 'Asistencia pendiente de determinar')) {
            $hasScheduleOnlyDaily = true;
            break;
        }
    }
    $assert($hasScheduleOnlyDaily && count($realDailyRows) > 0,
        'Real local MariaDB Week 49 Interlomas surfaces read-only scheduled daily detail with N/D entry/exit and Asistencia pendiente de determinar');

    // Verify real MariaDB Corporate XLSX round-trip on Week 49 Interlomas (anti-false-zero + AutoFilter excludes totals!)
    $realBook = ChecadorIntegralExcelExporter::buildCorporateIntegralWorkbook($realRes['data']);
    $realBytes = ChecadorIntegralExcelExporter::toBinary($realBook);
    $tmpReal = tempnam(sys_get_temp_dir(), 'rep01_real_');
    file_put_contents($tmpReal, $realBytes);
    $loadedReal = IOFactory::load($tmpReal);
    @unlink($tmpReal);
    $rPers = $loadedReal->getSheetByName('Personal');
    $rLastData = 4 + count($realRes['data']['summary_rows']);
    $rTotalRow = $rLastData + 1;
    $assert($rPers->getAutoFilter()->getRange() === ('A4:N' . $rLastData)
        && $rPers->getCell('H' . $rTotalRow)->getCalculatedValue() === 'No determinado'
        && $rPers->getCell('D' . $rTotalRow)->getCalculatedValue() === 'No determinado'
        && is_numeric($rPers->getCell('G' . $rTotalRow)->getCalculatedValue())
        && (float) $rPers->getCell('G' . $rTotalRow)->getCalculatedValue() > 0.0
        && $loadedReal->getSheetByName('Detalle diario')->getHighestDataRow() > 5,
        'Real local MariaDB Week 49 Corporate XLSX preserves partial scheduled total, prevents false 0:00 worked total, excludes totals from AutoFilter, and populates Detalle diario');
}

// ---------------------------------------------------------------------------
// 6. Static security, zero-write, route, title & UI guardrails
// ---------------------------------------------------------------------------
$codeBundle = (string) file_get_contents(__DIR__ . '/../app/Services/ChecadorDurationFormatter.php')
    . "\n" . (string) file_get_contents(__DIR__ . '/../app/Services/ChecadorIntegralReportSqlReadService.php')
    . "\n" . (string) file_get_contents(__DIR__ . '/../app/Services/ChecadorIntegralExcelExporter.php')
    . "\n" . (string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorReportController.php');

$assert(!preg_match('/\b(INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM|TRUNCATE\s+TABLE|ALTER\s+TABLE|CREATE\s+TABLE)\b/i', $codeBundle),
    'REP-01/NOM-01 backend contains zero SQL write statements');
$assert(!preg_match('/->\s*(insert|insertGetId|update|upsert|delete|truncate|save|create)\s*\(/i', str_replace('$writer->save($stream)', '', $codeBundle)),
    'REP-01/NOM-01 backend contains zero ORM write calls');
$assert(!preg_match('/(GuzzleHttp|curl_init|ChecadorApiClient|\/api\/v2)/i', $codeBundle),
    'REP-01/NOM-01 backend makes zero HTTP calls to API V2');
$assert(!preg_match('/(biometric_template|plantilla_biometrica|password_hash|integrity_seal|->sd\b|[\'"]sd[\'"])/i', $codeBundle),
    'REP-01/NOM-01 backend never queries biometric templates, passwords, HMAC seals, or individual salaries');

$routesCode = (string) file_get_contents(__DIR__ . '/../routes/web.php');
$assert(str_contains($routesCode, "addRoute('POST', '/recursos-humanos/checador/reporte/integral/datos', Route::auth(['ChecadorReportController', 'integralData']))")
    && str_contains($routesCode, "addRoute('POST', '/recursos-humanos/checador/reporte/exportar-xlsx', Route::auth(['ChecadorReportController', 'exportIntegralXlsx']))")
    && str_contains($routesCode, "addRoute('POST', '/recursos-humanos/checador/comparacion-nomina/consolidado', Route::auth(['ChecadorReportController', 'payrollConsolidatedData']))")
    && str_contains($routesCode, "addRoute('POST', '/recursos-humanos/checador/comparacion-nomina/exportar-xlsx', Route::auth(['ChecadorReportController', 'exportPayrollXlsx']))"),
    'All 4 REP-01/NOM-01 routes registered under Route::auth with ChecadorReportController');

$payrollView = (string) file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/payroll-comparison.php');
$punchView = (string) file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/punch-report.php');
$assert(str_contains($payrollView, '>Nómina y asistencia</h1>')
    && !str_contains($payrollView, 'ID canónico')
    && str_contains($payrollView, 'Días trab. acred.')
    && str_contains($payrollView, 'Exportar Excel para Nómina')
    && str_contains($payrollView, 'id="payroll-worker-detail-modal"')
    && str_contains($payrollView, 'id="payroll-period-range"')
    && !str_contains($payrollView, 'Periodicidad automática')
    && !str_contains($payrollView, 'Semanal (jueves a miércoles)')
    && !str_contains($payrollView, 'compatibilidad heredada')
    && !str_contains($payrollView, 'configuración institucional')
    && str_contains($payrollView, 'N/D = No determinado')
    && str_contains($punchView, 'id="integral-period-range"')
    && str_contains($punchView, '<option value="weekly" selected>Semanal</option>')
    && str_contains($punchView, '<option value="fortnightly">Quincenal</option>')
    && !str_contains($payrollView, '<style'),
    'NOM-01 view removes ID canónico, uses corporate Días trab. acred., compact 8-column table, worker detail modal, and zero custom CSS');

$integralJs = (string) file_get_contents(__DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.integral-report.init.js');
$payrollJs = (string) file_get_contents(__DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.payroll-consolidated.init.js');
$assert(!str_contains($integralJs, '(J1/J2)') && !str_contains($payrollJs, '(J1/J2)')
    && str_contains($integralJs, 'naturalPeriodTitle(period, mode)')
    && str_contains($integralJs, 'naturalPeriodRange(period.start_date, period.end_date)')
    && str_contains($payrollJs, 'naturalPeriodTitle(period)')
    && str_contains($payrollJs, 'naturalPeriodRange(period.start_date, period.end_date)')
    && !str_contains($integralJs, 'TOTALES (N/D)') && !str_contains($payrollJs, 'TOTALES (N/D)')
    && str_contains($integralJs, 'Horas programadas parciales')
    && str_contains($integralJs, 'Periodo original')
    && str_contains($integralJs, 'Fechas en el periodo')
    && str_contains($payrollJs, 'Información de asistencia aún no disponible'),
    'Corporate JS views eliminate J1/J2 and TOTALES (N/D) jargon and expose per-metric partial labels & incidence period overlap');

$controllerSrc = (string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php');
$assert(str_contains($controllerSrc, "'label' => 'Reportes de asistencia'")
    && str_contains($controllerSrc, "Breadcrumb::add('Reportes de asistencia', '')")
    && str_contains($controllerSrc, "'title' => 'Reportes de asistencia'"),
    'Report title is homologated as Reportes de asistencia across directory card, breadcrumb, page title, and H1');
$assert(str_contains($punchView, 'id="punch-report-title"')
    && !str_contains($punchView, 'card-header bg-primary')
    && substr_count($punchView, '/departamento-operativo/recursos-humanos/checador/asistencia') === 1
    && str_contains($punchView, 'data-initial-worker-id=')
    && str_contains($punchView, 'id="integral-active-worker-banner"')
    && str_contains($punchView, 'id="integral-clear-worker-btn"')
    && str_contains($punchView, 'Resumen de asistencia')
    && str_contains($punchView, 'Marcaciones')
    && str_contains($punchView, 'Incidencias')
    && str_contains($punchView, 'Excel corporativo (5 hojas)')
    && str_contains($punchView, 'Excel técnico detallado (7 hojas)')
    && str_contains($punchView, 'Exportar CSV')
    && !str_contains($punchView, '<style'),
    'REP-01 view uses neutral Portal3 card header, single back-to-daily action, preselected worker context & clear action, 3 tabs, CSV in Marcaciones, Corporate 5-sheet & Technical 7-sheet XLSX, and zero custom CSS');

$serviceSource = (string) file_get_contents(__DIR__ . '/../app/Services/ChecadorIntegralReportSqlReadService.php');
$assert(str_contains($serviceSource, 'ChecadorPayrollPeriodService::byNumber')
    && str_contains($serviceSource, 'ChecadorPayrollPeriodService::currentForDate')
    && str_contains($serviceSource, 'ChecadorPayrollPeriodService::adjacent')
    && str_contains($serviceSource, 'ChecadorPayrollAttendanceProjection::summarize')
    && !str_contains($serviceSource, 'function resolveWeeklyByNumber')
    && !str_contains($serviceSource, 'function resolveFortnightByNumber'),
    'REP-01/NOM-01 strictly reuses PER-01 ChecadorPayrollPeriodService & ChecadorPayrollAttendanceProjection with zero duplicate period resolver');

if ($failures !== []) {
    fwrite(STDERR, "FAILURES:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}

echo "ChecadorRep01Nom01RegressionTest OK ({$passes} assertions passed)\n";
