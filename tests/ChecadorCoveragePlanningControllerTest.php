<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Controllers\ChecadorCoveragePlanningController;
use App\Core\Bootstrap;
use App\Core\Database;
use App\Models\Operativo\RhLocalidades;
use App\Models\Usuario;
use App\Services\ChecadorCoverageBaselineSqlReadService;
use App\Services\ChecadorWeeklyScheduleSqlReadService;
use Dotenv\Dotenv;

$failures = [];
$passCount = 0;

$assert = static function (bool $condition, string $message) use (&$failures, &$passCount): void {
    if ($condition) {
        $passCount++;
    } else {
        $failures[] = $message;
    }
};

// ---------------------------------------------------------------------------
// 1. Server-side authorization tests (fail-closed, exclusive to Dirección)
// ---------------------------------------------------------------------------
$unauth = ChecadorCoveragePlanningController::evaluateAccess(
    static fn(): ?object => null,
    static fn(): array => ['allowed' => true, 'workplaces' => [['id' => 1, 'nombre' => 'Interlomas']]]
);
$assert($unauth['allowed'] === false && $unauth['status'] === 401, 'Unauthenticated user must be denied with 401');

$encargado = ChecadorCoveragePlanningController::evaluateAccess(
    static fn(): object => (object) ['id' => 10, 'id_puesto' => 6],
    static fn(): array => ['allowed' => true, 'workplaces' => [['id' => 1, 'nombre' => 'Interlomas']]]
);
$assert($encargado['allowed'] === false && $encargado['status'] === 403, 'Non-Dirección de Operaciones (puesto 6) must be denied with 403');

$jefePiso = ChecadorCoveragePlanningController::evaluateAccess(
    static fn(): object => (object) ['id' => 11, 'id_puesto' => 8],
    static fn(): array => ['allowed' => true, 'workplaces' => [['id' => 1, 'nombre' => 'Interlomas']]]
);
$assert($jefePiso['allowed'] === false && $jefePiso['status'] === 403, 'Other positions (puesto 8) must be denied with 403');

$aclDenied = ChecadorCoveragePlanningController::evaluateAccess(
    static fn(): object => (object) ['id' => 20, 'id_puesto' => 13],
    static fn(): array => ['allowed' => false, 'reason' => 'submodule_denied', 'workplaces' => []]
);
$assert($aclDenied['allowed'] === false && $aclDenied['status'] === 403, 'Denied Checador ACL must fail closed with 403');

$emptyScope = ChecadorCoveragePlanningController::evaluateAccess(
    static fn(): object => (object) ['id' => 20, 'id_puesto' => 13],
    static fn(): array => ['allowed' => true, 'workplaces' => [], 'station_workplaces' => []]
);
$assert($emptyScope['allowed'] === false && $emptyScope['status'] === 403, 'Empty locality scope must fail closed with 403');

$authorized = ChecadorCoveragePlanningController::evaluateAccess(
    static fn(): object => (object) ['id' => 20, 'id_puesto' => 13],
    static fn(): array => [
        'allowed' => true,
        'station_workplaces' => [['id' => 1, 'nombre' => 'Interlomas']],
        'department_workplaces' => [['id' => 9, 'nombre' => 'Autolavado']],
        'workplaces' => [['id' => 1, 'nombre' => 'Interlomas'], ['id' => 9, 'nombre' => 'Autolavado']],
    ]
);
$assert($authorized['allowed'] === true && $authorized['status'] === 200, 'Authorized Dirección de Operaciones must be allowed');
$assert(count($authorized['workplaces']) === 2, 'Authorized scope must preserve stations and authorized departments');

// ---------------------------------------------------------------------------
// 2. Shift template classification (Diurna / Mixta / Nocturna / Por determinar)
// ---------------------------------------------------------------------------
$diurna = ChecadorCoverageBaselineSqlReadService::describeTemplate([
    'id' => 1,
    'clave' => 'T_DIURNO',
    'nombre' => 'Matutino',
    'scope' => 'GLOBAL',
    'tipo_turno' => 'REGULAR',
    'segmentos' => [
        ['tipo_segmento' => 'WORK', 'hora_inicio_local' => '06:00:00', 'hora_fin_local' => '14:00:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0],
    ],
]);
$assert($diurna['clasificacion'] === 'diurna' && $diurna['duracion_horas'] === 8.0 && $diurna['cruza_medianoche'] === false, '06:00-14:00 must classify as diurna (8 h)');

$mixta = ChecadorCoverageBaselineSqlReadService::describeTemplate([
    'id' => 2,
    'clave' => 'T_MIXTO',
    'nombre' => 'Vespertino',
    'scope' => 'GLOBAL',
    'tipo_turno' => 'REGULAR',
    'segmentos' => [
        ['tipo_segmento' => 'WORK', 'hora_inicio_local' => '14:00:00', 'hora_fin_local' => '22:00:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0],
    ],
]);
$assert($mixta['clasificacion'] === 'mixta' && $mixta['minutos_nocturnos'] === 120, '14:00-22:00 (2h nocturnal < 3.5h) must classify as mixta');

$nocturna = ChecadorCoverageBaselineSqlReadService::describeTemplate([
    'id' => 3,
    'clave' => 'T_NOC',
    'nombre' => 'Nocturno',
    'scope' => 'GLOBAL',
    'tipo_turno' => 'NOCTURNO',
    'segmentos' => [
        ['tipo_segmento' => 'WORK', 'hora_inicio_local' => '22:00:00', 'hora_fin_local' => '06:00:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 1],
    ],
]);
$assert($nocturna['clasificacion'] === 'nocturna' && $nocturna['cruza_medianoche'] === true && $nocturna['duracion_horas'] === 8.0 && $nocturna['minutos_nocturnos'] === 480, '22:00-06:00 must classify as nocturna crossing midnight (8 h)');

$porDeterminar = ChecadorCoverageBaselineSqlReadService::describeTemplate([
    'id' => 4,
    'clave' => 'T_EMPTY',
    'nombre' => 'Sin segmentos',
    'scope' => 'STATION',
    'tipo_turno' => 'REGULAR',
    'segmentos' => [],
]);
$assert($porDeterminar['clasificacion'] === 'por_determinar' && $porDeterminar['duracion_horas'] === 0.0, 'Template without work segments must classify as por_determinar');

// ---------------------------------------------------------------------------
// 3. Real read-only MariaDB baseline verification + consecutive week navigation
// ---------------------------------------------------------------------------
$dotenv = Dotenv::createImmutable(dirname(__DIR__));
$dotenv->safeLoad();
Bootstrap::init();
Database::initialize();

$dirUser = Usuario::query()->where('id_puesto', 13)->where('estatus', 0)->first();
$assert($dirUser !== null, 'Local database must have an active Dirección de Operaciones (puesto 13) user');

if ($dirUser !== null) {
    $stationIds = [1, 2, 3, 4, 5, 6, 7, 14];
    $deptIds = [9];
    $locs = RhLocalidades::query()->whereIn('id', array_merge($stationIds, $deptIds))->get()->keyBy('id');
    $stationWorkplaces = [];
    foreach ($stationIds as $id) {
        if ($locs->has($id)) {
            $stationWorkplaces[] = ['id' => $id, 'nombre' => (string) $locs[$id]->localidad];
        }
    }
    $departmentWorkplaces = [];
    foreach ($deptIds as $id) {
        if ($locs->has($id)) {
            $departmentWorkplaces[] = ['id' => $id, 'nombre' => (string) $locs[$id]->localidad];
        }
    }
    $access = [
        'allowed' => true,
        'position_id' => 13,
        'station_workplaces' => $stationWorkplaces,
        'department_workplaces' => $departmentWorkplaces,
        'workplaces' => array_merge($stationWorkplaces, $departmentWorkplaces),
    ];

    $weeklyReader = new ChecadorWeeklyScheduleSqlReadService(
        static fn(Usuario $u, int $wid): bool => true
    );
    $service = new ChecadorCoverageBaselineSqlReadService(null, $weeklyReader);

    // Consecutive weeks: 30/11/2026 -> 07/12/2026 -> 14/12/2026
    $resPrev = $service->readBaseline($dirUser, $access, '2026-11-30');
    $resCurr = $service->readBaseline($dirUser, $access, '2026-12-07');
    $resNext = $service->readBaseline($dirUser, $access, '2026-12-14');

    $assert(($resPrev['ok'] ?? false) === true && ($resPrev['data']['semana']['week_start'] ?? '') === '2026-11-30', 'Week 2026-11-30 must resolve cleanly');
    $assert(($resPrev['data']['semana']['next_week'] ?? '') === '2026-12-07', '30/11/2026 + 7 days must equal 07/12/2026');
    $assert(($resCurr['ok'] ?? false) === true && ($resCurr['data']['semana']['previous_week'] ?? '') === '2026-11-30' && ($resCurr['data']['semana']['next_week'] ?? '') === '2026-12-14', '07/12/2026 must step -7 to 30/11/2026 and +7 to 14/12/2026');
    $assert(($resNext['ok'] ?? false) === true && ($resNext['data']['semana']['previous_week'] ?? '') === '2026-12-07', '14/12/2026 - 7 days must equal 07/12/2026');
    $assert(($resCurr['data']['semana']['label_es_mx'] ?? '') === '7 al 13 de diciembre de 2026', 'Week label must be formatted in Mexican Spanish');

    $data = $resCurr['data'] ?? [];

    // Referential 2026-2030 scenarios
    $years = array_column($data['escenarios_jornada'] ?? [], 'horas_semanales', 'anio');
    $assert($years === [2026 => 48, 2027 => 46, 2028 => 44, 2029 => 42, 2030 => 40], 'Referential labor scenarios must match 2026-2030 (48 to 40 h)');

    // Authorized localities: 8 stations + 1 department
    $fuentes = $data['resumen_fuentes'] ?? [];
    $assert(($fuentes['estaciones_autorizadas'] ?? 0) === 8, 'Must load all 8 real authorized stations');
    $assert(($fuentes['departamentos_autorizados'] ?? 0) === 1, 'Must load authorized department (Autolavado)');
    $assert(count($data['localidades'] ?? []) === 9, 'Baseline must expose 9 authorized localities');

    // Canonical active personnel (zero duplicates) & comodines
    $sumFixed = array_sum(array_column($data['localidades'] ?? [], 'personal_fijo'));
    $assert($sumFixed === ($fuentes['personal_activo_fijo'] ?? -1) && $sumFixed > 0, 'Sum of per-locality fixed staff must match network total without duplication');
    $assert(($data['comodines']['totales'] ?? -1) === ($fuentes['comodines_catalogo'] ?? -2), 'Comodines network total must match summary');

    // Verify exact 233 h observed preservation & unvalidated status on Interlomas partial schedule (6 of 46)
    $byId = [];
    foreach ($data['localidades'] ?? [] as $loc) {
        $byId[(int) $loc['id']] = $loc;
        $jsonLoc = (string) json_encode($loc, JSON_UNESCAPED_UNICODE);
        $assert(!preg_match('/"(sd|salario|sueldo|huella|biometrico|password)"\s*:/i', $jsonLoc), 'Locality payload must never include salary, biometric, or credential keys');
    }

    $interlomas = $byId[1] ?? null;
    $assert($interlomas !== null && (int) ($interlomas['personal_fijo'] ?? 0) === 46, 'Interlomas must report 46 active workers');
    $assert(($interlomas['programacion_semanal']['estado'] ?? '') === 'parcial', 'Interlomas must report partial weekly schedule');
    $assert((int) ($interlomas['programacion_semanal']['trabajadores_programados'] ?? 0) === 6, 'Interlomas must report 6 scheduled workers');
    $assert((float) ($interlomas['programacion_semanal']['horas_programadas_semana'] ?? 0) === 233.0, 'Interlomas must report 233.0 real scheduled hours');
    $assert(($interlomas['demanda_referencia']['validada'] ?? true) === false, 'Reference demand from partial schedule must NEVER be auto-validated');
    $assert((float) ($interlomas['demanda_referencia']['horas_observadas_semana'] ?? 0) === 233.0, 'Reference demand must preserve exact 233.0 observed hours without extrapolation to 305 h');
    $assert((int) ($interlomas['demanda_referencia']['ventana_operacion_horas'] ?? -1) === 0, 'Reference demand must NOT invent an operating window');
    $oneDayFound = false;
    foreach ($interlomas['demanda_referencia']['turnos'] ?? [] as $rt) {
        if ((int) ($rt['dias'] ?? 0) === 1 && ($rt['modo_calculo'] ?? '') === 'observado_diario') {
            $oneDayFound = true;
        }
    }
    $assert($oneDayFound, 'A shift observed on 1 day must remain dias=1 with modo_calculo=observado_diario');

    $paloSolo = $byId[2] ?? null;
    $assert($paloSolo !== null && ($paloSolo['programacion_semanal']['estado'] ?? '') === 'sin_programacion', 'Unscheduled locality (Palo Solo) must report sin_programacion');
    $assert($paloSolo !== null && array_key_exists('demanda_referencia', $paloSolo) && $paloSolo['demanda_referencia'] === null, 'Unscheduled locality must NOT invent reference demand');

    $badWeek = $service->readBaseline($dirUser, $access, 'not-a-date');
    $assert(($badWeek['ok'] ?? true) === false && ($badWeek['status'] ?? 0) === 422, 'Invalid week_start must fail closed with 422');

    // Roster reference date vs programming week labeling (never present current roster as verified historical roster)
    $metaCurrent = $data['meta'] ?? [];
    $assert(!empty($metaCurrent['padron_fecha_referencia']) && !empty($metaCurrent['padron_fecha_referencia_es_mx']), 'Baseline meta must expose active roster reference date');
    $assert(($metaCurrent['padron_es_vigente_actual'] ?? false) === true, 'Baseline meta must declare active roster is current reference');
    $pastWeek = $service->readBaseline($dirUser, $access, '2026-11-02');
    $pastMeta = $pastWeek['data']['meta'] ?? [];
    $assert(($pastWeek['ok'] ?? false) === true && ($pastMeta['semana_contiene_fecha_padron'] ?? true) === false, 'Past week navigation must flag semana_contiene_fecha_padron=false');
    $assert(str_contains((string) ($pastMeta['aviso_padron_vigente'] ?? ''), 'no corresponde a un padrón histórico verificado'), 'Past week aviso must explicitly clarify roster is current and not verified historical');
    $futureWeek = $service->readBaseline($dirUser, $access, '2026-12-28');
    $futureMeta = $futureWeek['data']['meta'] ?? [];
    $assert(($futureWeek['ok'] ?? false) === true && ($futureMeta['semana_contiene_fecha_padron'] ?? true) === false, 'Future week navigation must flag semana_contiene_fecha_padron=false');
}

// ---------------------------------------------------------------------------
// 4. Static security, POST+CSRF clean URL, read-only SQL & native UI guardrails
// ---------------------------------------------------------------------------
$stripComments = static function (string $phpSource): string {
    $out = '';
    foreach (token_get_all($phpSource) as $tok) {
        if (is_array($tok)) {
            if (in_array($tok[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $out .= $tok[1];
        } else {
            $out .= $tok;
        }
    }
    return $out;
};

$serviceCode = $stripComments((string) file_get_contents(__DIR__ . '/../app/Services/ChecadorCoverageBaselineSqlReadService.php'));
$controllerCode = $stripComments((string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorCoveragePlanningController.php'));
$routesCode = (string) file_get_contents(__DIR__ . '/../routes/web.php');
$viewHtml = (string) file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/coverage-planning.php');

$backendCode = $serviceCode . "\n" . $controllerCode;
$assert(!preg_match('/\b(INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM|TRUNCATE\s+TABLE|ALTER\s+TABLE|CREATE\s+TABLE)\b/i', $backendCode), 'JL06.2.1 backend must contain zero SQL write DDL/DML statements');
$assert(!preg_match('/->\s*(insert|insertGetId|update|upsert|delete|truncate|save|create)\s*\(/i', $backendCode), 'JL06.2.1 backend must contain zero Eloquent/QueryBuilder write calls');
$assert(!preg_match('/(GuzzleHttp|curl_init|ChecadorApiClient|\/api\/v2|file_get_contents\s*\(\s*[\'"]https?:)/i', $backendCode), 'JL06.2.1 backend must never call API V2 over HTTP');
$assert(!preg_match('/->\s*sd\b|[\'"]sd[\'"]|salario_diario|op_rh_personal_nomina|biometric/i', $backendCode), 'JL06.2.1 backend must never query salary, payroll, or biometric columns');

// POST + CSRF + Clean URL enforcement
$assert(str_contains($routesCode, "addRoute('POST', '/recursos-humanos/checador/planeacion-cobertura/datos'"), 'Data endpoint must be registered as authenticated POST with CSRF');
$assert(str_contains($controllerCode, 'CsrfToken::validate'), 'Controller must validate CSRF token on POST data endpoint');
$assert(!str_contains($controllerCode, 'Request::query'), 'Controller must not rely on query strings on visible URL');

// Native UI & terminology
$assert(!str_contains($viewHtml, '<aside class="left-sidebar'), 'Native view must not recreate sidebar');
$assert(!str_contains($viewHtml, '<header class="topbar'), 'Native view must not recreate topbar');
$assert(!str_contains($viewHtml, 'aria-label="breadcrumb"'), 'Native view must not recreate breadcrumb');
$assert(!str_contains($viewHtml, '<style'), 'Native view must contain zero custom CSS <style> blocks');
$assert(!preg_match('/\b(JL06|JL01|Axios|JSON|Sandbox|FTE|op_rh_|Nivel A|Nivel B)\b/i', $viewHtml), 'Native view must not expose internal terms or Nivel A/B labels');
$assert(str_contains($viewHtml, 'Cobertura por horas'), 'View must use "Cobertura por horas"');
$assert(str_contains($viewHtml, 'Cobertura por puesto y turno'), 'View must use "Cobertura por puesto y turno"');
$assert(str_contains($viewHtml, 'Demanda pendiente de validar'), 'View must display "Demanda pendiente de validar"');
$assert(str_contains($viewHtml, 'Simular') && !preg_match('/>\s*Aplicar\s*</', $viewHtml), 'Simulation action must be labeled Simular (not Aplicar)');

if ($failures !== []) {
    fwrite(STDERR, "FAILURES:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}

echo "ChecadorCoveragePlanningControllerTest OK ({$passCount} assertions passed)\n";
