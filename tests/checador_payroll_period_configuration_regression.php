<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Services\ChecadorPayrollPeriodConfigurationService as Config;
use App\Services\ChecadorPayrollPeriodService as Periods;
use Illuminate\Database\Capsule\Manager as Capsule;

// The service permission check reads the application session; keep this
// isolated regression independent from a live PHP session or user.
$_SESSION = [];

$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$capsule->setAsGlobal();
$capsule->bootEloquent();
$schema = Capsule::schema();

$checks = 0;
$assert = static function (bool $condition, string $label) use (&$checks): void {
    if (!$condition) throw new RuntimeException($label);
    $checks++;
};

$assert(Config::resolveForDate(1000, '2026-12-09')['status'] === 'unconfigured'
    && Periods::currentForDate(1000, '2026-12-09') === null, 'a locality created after the legacy catalog has no inferred cadence or date range');
$assert(Config::resolveForDate(1, '2026-12-09')['source'] === 'legacy_compatibility'
    && Config::resolveForDate(6, '2026-12-09')['cadence'] === Config::FORTNIGHTLY, 'known locality compatibility preserves the legacy payroll classification');

$schema->create('op_rh_localidades', static function ($table): void { $table->increments('id'); });
$schema->create('tb_usuarios', static function ($table): void {
    $table->unsignedInteger('id')->primary();
    $table->string('nombre')->nullable();
});
$schema->create(Config::TABLE, static function ($table): void {
    $table->bigIncrements('id');
    $table->unsignedInteger('localidad_id');
    $table->unsignedInteger('revision_no');
    $table->string('periodicidad', 12);
    $table->date('vigencia_desde');
    $table->unsignedBigInteger('supersedes_id')->nullable();
    $table->unsignedInteger('responsable_usuario_id');
    $table->string('registrada_en_utc');
    $table->string('motivo', 500);
    $table->string('idempotency_key_sha256', 64)->unique();
    $table->string('payload_fingerprint', 64);
    $table->unique(['localidad_id', 'revision_no']);
    $table->unique(['localidad_id', 'vigencia_desde']);
    $table->unique('supersedes_id');
});
Capsule::table('op_rh_localidades')->insert(['id' => 1000]);
Capsule::table('tb_usuarios')->insert(['id' => 77, 'nombre' => 'Responsable de prueba']);
Capsule::table(Config::TABLE)->insert([
    'localidad_id' => 6, 'revision_no' => 1, 'periodicidad' => Config::FORTNIGHTLY,
    'vigencia_desde' => '2027-01-01', 'supersedes_id' => null,
    'responsable_usuario_id' => 77, 'registrada_en_utc' => '2026-12-29 00:00:00.000000',
    'motivo' => 'Inicialización representativa aislada',
    'idempotency_key_sha256' => str_repeat('e', 64), 'payload_fingerprint' => str_repeat('f', 64),
]);
$cadenceBeforeStart = Config::resolveForDate(6, '2026-12-29');
$cadenceAtStart = Config::resolveForDate(6, '2027-01-01');
$cadenceAtEnd = Config::resolveForDate(6, '2027-01-15');
$assert(($cadenceBeforeStart['status'] ?? '') === 'legacy_compatibility'
    && ($cadenceBeforeStart['effective_to_exclusive'] ?? '') === '2027-01-01'
    && ($cadenceAtStart['status'] ?? '') === 'configured'
    && ($cadenceAtStart['cadence'] ?? '') === Config::FORTNIGHTLY
    && ($cadenceAtEnd['status'] ?? '') === 'configured'
    && ($cadenceAtEnd['cadence'] ?? '') === Config::FORTNIGHTLY,
    'Esmegas cadence readiness distinguishes pre-start validity and resolves QUINCENAL at both ends of January 1–15');

$todayForWrite = new DateTimeImmutable('today', new DateTimeZone('America/Mexico_City'));
$weeklyStart = $todayForWrite->modify('next thursday')->format('Y-m-d');
$weeklyStartObject = new DateTimeImmutable($weeklyStart, new DateTimeZone('America/Mexico_City'));
$weeklyPreviousDate = $weeklyStartObject->modify('-1 day')->format('Y-m-d');
$firstWeeklyPeriod = Periods::currentForCadence(1000, Config::WEEKLY, $weeklyStart);
$assert($firstWeeklyPeriod !== null && ($firstWeeklyPeriod['start_date'] ?? '') === $weeklyStart,
    'test selects the next complete future Thursday week');
$weeklyPriorNumber = (int) ($firstWeeklyPeriod['number'] ?? 1) - 1;
$weeklyPriorYear = (int) ($firstWeeklyPeriod['year'] ?? (int) substr($weeklyStart, 0, 4));
if ($weeklyPriorNumber < 1) {
    $weeklyPriorYear--;
    $weeklyPriorNumber = \App\Services\RecibosNominaService::getTotalSemanasPeriodo($weeklyPriorYear);
}

$key1 = str_repeat('a', 48);
$first = Config::appendConfiguration(1000, Config::WEEKLY, $weeklyStart, 'Alta institucional aprobada para prueba aislada', $key1, 0, 77);
$assert(($first['ok'] ?? false) === true, 'weekly version is inserted and confirmed by readback');
$assert(Config::resolveForDate(1000, $weeklyPreviousDate)['status'] === 'unconfigured'
    && Config::resolveForDate(1000, $weeklyStart)['cadence'] === Config::WEEKLY, 'effective date does not reinterpret earlier dates');
$assert(Periods::byNumber(1000, $weeklyPriorYear, $weeklyPriorNumber) === null
    && (Periods::byNumber(1000, (int) $firstWeeklyPeriod['year'], (int) $firstWeeklyPeriod['number'])['start_date'] ?? '') === $weeklyStart,
    'a period crossing the first effective date is not truncated or counted twice');
$retry = Config::appendConfiguration(1000, Config::WEEKLY, $weeklyStart, 'Alta institucional aprobada para prueba aislada', $key1, 0, 77);
$assert(($retry['ok'] ?? false) === true && ($retry['message'] ?? '') === 'La configuración ya estaba registrada.', 'identical idempotent retry does not add another version');
$conflict = Config::appendConfiguration(1000, Config::WEEKLY, $weeklyStart, 'Motivo diferente', $key1, 0, 77);
$assert(($conflict['error'] ?? '') === 'idempotency_conflict', 'idempotency key cannot be replayed with altered content');
$stale = Config::appendConfiguration(1000, Config::WEEKLY, $weeklyStart, 'Versión obsoleta', str_repeat('b', 48), 0, 77);
$assert(($stale['error'] ?? '') === 'stale_revision', 'concurrent stale form is rejected by expected revision');
$incompatibleTransition = $weeklyStartObject->modify('+1 day');
for ($offset = 1; $offset <= 31; $offset++, $incompatibleTransition = $incompatibleTransition->modify('+1 day')) {
    if (in_array((int) $incompatibleTransition->format('j'), [1, 16], true)
        && (int) $incompatibleTransition->format('N') !== 4) break;
}
$incompatibleDate = $incompatibleTransition->format('Y-m-d');
$incompatible = Config::appendConfiguration(1000, Config::FORTNIGHTLY, $incompatibleDate, 'Frontera incompatible', str_repeat('c', 48), 1, 77);
$assert(($incompatible['error'] ?? '') === 'incompatible_transition', 'weekly to fortnightly change rejects a date that splits an existing period');

$transition = Periods::nextCompatibleTransitionDate($weeklyStart);
$assert($transition !== null && $transition > $weeklyStart, 'proposed cross-cadence transition is the next Thursday and 1/16 boundary');
$second = Config::appendConfiguration(1000, Config::FORTNIGHTLY, (string) $transition, 'Cambio aprobado para prueba aislada', str_repeat('d', 48), 1, 77);
$assert(($second['ok'] ?? false) === true, 'fortnightly transition is inserted at the shared boundary and read back');
$transitionObject = new DateTimeImmutable((string) $transition, new DateTimeZone('America/Mexico_City'));
$beforeDate = $transitionObject->modify('-1 day')->format('Y-m-d');
$reportDate = $transitionObject->modify('+1 day')->format('Y-m-d');
$before = Periods::currentForDate(1000, $beforeDate);
$after = Periods::currentForDate(1000, (string) $transition);
$assert(($before['type'] ?? '') === 'week' && ($before['end_date'] ?? '') === $beforeDate
    && ($after['type'] ?? '') === 'fortnight' && ($after['start_date'] ?? '') === $transition, 'historical weekly period ends before the new fortnight with no overlap or gap');
$reportClock = static fn(): DateTimeImmutable => new DateTimeImmutable($reportDate . ' 12:00:00', new DateTimeZone('UTC'));
$reports = new \App\Services\ChecadorIntegralReportSqlReadService($reportClock, static fn(int $localityId): ?int => $localityId);
$explicitWeekly = $reports->resolvePeriod(1000, ['mode' => 'weekly', 'anchor_date' => $reportDate]);
$explicitFortnight = $reports->resolvePeriod(1000, ['mode' => 'fortnightly', 'anchor_date' => $reportDate]);
$automaticPayroll = $reports->resolvePeriod(1000, ['mode' => 'auto_payroll', 'anchor_date' => $reportDate]);
$expectedWeekly = Periods::currentForCadence(1000, Config::WEEKLY, $reportDate) ?? [];
$expectedWeeklyNext = Periods::adjacentForCadence($expectedWeekly, 1);
$expectedFortnight = Periods::currentForCadence(1000, Config::FORTNIGHTLY, $reportDate) ?? [];
$expectedWeeklyNextStart = (new DateTimeImmutable((string) ($expectedWeekly['start_date'] ?? ''), new DateTimeZone('America/Mexico_City')))
    ->modify('+7 days')->format('Y-m-d');
$assert(($explicitWeekly['start_date'] ?? '') === ($expectedWeekly['start_date'] ?? null)
    && ($explicitWeekly['end_date'] ?? '') === ($expectedWeekly['end_date'] ?? null)
    && ($expectedWeeklyNext['start_date'] ?? '') === $expectedWeeklyNextStart,
    'explicit general weekly reports keep Thursday–Wednesday dates and navigation after the locality changes to fortnightly');
$assert(($explicitFortnight['start_date'] ?? '') === ($expectedFortnight['start_date'] ?? null)
    && ($explicitFortnight['end_date'] ?? '') === ($expectedFortnight['end_date'] ?? null)
    && ($automaticPayroll['start_date'] ?? '') === ($expectedFortnight['start_date'] ?? null)
    && ($automaticPayroll['payroll_periodicity'] ?? '') === 'fortnight'
    && ($automaticPayroll['payroll_periodicity_label'] ?? '') === 'Quincenal (1–15 / 16–fin de mes)', 'NOM-01 auto payroll and period label follow the versioned locality cadence while explicit fortnightly reports remain available');
$history = Config::historyForLocality(1000);
$assert(($history['ok'] ?? false) === true && count($history['items'] ?? []) === 2
    && ($history['items'][0]['vigencia_hasta_exclusiva'] ?? '') === $transition
    && ($history['items'][0]['responsable_nombre'] ?? '') === 'Responsable de prueba',
    'authorized period history keeps UTC evidence, exclusive dates, and the verified responsible name');
$unauthenticated = Config::authorizeConfiguration();
$assert(($unauthenticated['allowed'] ?? true) === false, 'configuration remains denied without an authenticated institutional user');

$controller = file_get_contents(__DIR__ . '/../app/Controllers/ChecadorPayrollPeriodConfigurationController.php') ?: '';
$historyController = substr($controller, strpos($controller, 'public function history()') ?: 0);
$service = file_get_contents(__DIR__ . '/../app/Services/ChecadorPayrollPeriodConfigurationService.php') ?: '';
$routes = file_get_contents(__DIR__ . '/../routes/web.php') ?: '';
$assert(str_contains($service, 'OPERATIONS_DIRECTOR_POSITION = 13')
    && str_contains($service, 'ChecadorAccessService::authorize($localityId)')
    && str_contains($controller, 'CsrfToken::validate')
    && str_contains($routes, 'ChecadorPayrollPeriodConfigurationController')
    && strpos($historyController, "authorizeConfiguration(\$localityId, 'leer')") < strpos($historyController, 'historyForLocality($localityId)'),
    'server route checks Dirección and locality scope before returning period history names');

$items = [
    ['locality_id' => 1, 'name' => 'Interlomas', 'status' => 'legacy_compatibility', 'source' => 'legacy_compatibility', 'cadence' => 'SEMANAL', 'revision_no' => 0, 'can_edit' => true],
    ['locality_id' => 1000, 'name' => 'Localidad nueva', 'status' => 'unconfigured', 'source' => 'none', 'cadence' => '', 'revision_no' => 0],
];
$todayLocal = $todayForWrite->format('Y-m-d');
$schemaAvailability = 'ready';
$csrfToken = 'regression-csrf';
$saveUrl = '/periodos/guardar';
$historyUrl = '/periodos/historial';
ob_start();
require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/payroll-period-configuration.php';
$configurationHtml = (string) ob_get_clean();
$assert(str_contains($configurationHtml, 'Configuración de periodos')
    && str_contains($configurationHtml, 'Semanal · jueves a miércoles')
    && str_contains($configurationHtml, 'Quincenal · 1–15 y 16–fin de mes')
    && str_contains($configurationHtml, 'data-locality-id="1000"')
    && str_contains($configurationHtml, 'Sin periodicidad asignada.')
    && str_contains($configurationHtml, 'data-period-config-open')
    && str_contains($configurationHtml, 'data-period-history-open')
    && str_contains($configurationHtml, 'regression-csrf'), 'configuration screen renders locality cadence, unconfigured state, rules, history and CSRF-bound form');

echo "CHECADOR_PAYROLL_PERIOD_CONFIGURATION: {$checks} PASS\n";
