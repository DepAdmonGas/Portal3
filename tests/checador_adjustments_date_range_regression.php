<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

$servicePath = getenv('CHECADOR_ADJUSTMENT_CANDIDATE_FILE');
if (!is_string($servicePath) || $servicePath === '') {
    $servicePath = dirname(__DIR__) . '/app/Services/ChecadorAdjustmentSqlReadService.php';
}
require_once $servicePath;

use App\Models\Usuario;
use App\Services\ChecadorAdjustmentSqlReadService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $label) use (&$passes, &$fails): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $label . "\n";
    $condition ? $passes++ : $fails++;
};

$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'default');
$capsule->setAsGlobal();
$capsule->bootEloquent();
$schema = Capsule::schema('default');
$schema->create('op_rh_v2_evaluaciones_administrativas', static function (Blueprint $table): void {
    $table->bigIncrements('id');
    $table->unsignedBigInteger('id_jornada_programada');
    $table->unsignedBigInteger('id_calculo_jornada');
    $table->unsignedInteger('id_personal');
    $table->unsignedInteger('id_estacion');
    $table->date('fecha_jornada_local');
    $table->unsignedInteger('revision_numero');
    $table->string('version_algoritmo_admin');
    $table->string('version_politica');
    $table->string('estado_evaluacion');
    $table->string('estado_revision_humana');
    $table->dateTime('creado_at_utc');
});
$schema->create('op_rh_v2_jornadas_programadas', static function (Blueprint $table): void {
    $table->bigIncrements('id');
    $table->unsignedInteger('id_personal');
    $table->unsignedInteger('id_estacion');
    $table->date('fecha_jornada_local');
    $table->string('timezone_local');
});
$schema->create('op_rh_v2_calculos_jornada', static function (Blueprint $table): void {
    $table->bigIncrements('id');
    $table->unsignedBigInteger('id_jornada_programada');
    $table->unsignedInteger('id_personal');
    $table->unsignedInteger('id_estacion');
    $table->date('fecha_jornada_local');
});
$schema->create('op_rh_personal', static function (Blueprint $table): void { $table->increments('id'); });
$schema->create('op_rh_localidades', static function (Blueprint $table): void { $table->increments('id'); });

Capsule::table('op_rh_personal')->insert(['id' => 23]);
Capsule::table('op_rh_localidades')->insert(['id' => 1]);
Capsule::table('op_rh_v2_jornadas_programadas')->insert([
    'id' => 41, 'id_personal' => 23, 'id_estacion' => 1,
    'fecha_jornada_local' => '2026-11-19', 'timezone_local' => 'America/Mexico_City',
]);
Capsule::table('op_rh_v2_calculos_jornada')->insert([
    'id' => 51, 'id_jornada_programada' => 41, 'id_personal' => 23,
    'id_estacion' => 1, 'fecha_jornada_local' => '2026-11-19',
]);
Capsule::table('op_rh_v2_evaluaciones_administrativas')->insert([
    'id' => 71, 'id_jornada_programada' => 41, 'id_calculo_jornada' => 51,
    'id_personal' => 23, 'id_estacion' => 1, 'fecha_jornada_local' => '2026-11-19',
    'revision_numero' => 1, 'version_algoritmo_admin' => 'test-v1', 'version_politica' => 'test-policy',
    'estado_evaluacion' => 'REVIEW_REQUIRED', 'estado_revision_humana' => 'PENDING',
    'creado_at_utc' => '2026-11-19 19:00:00',
]);

$actor = new Usuario();
$actor->id = 7;
$service = new ChecadorAdjustmentSqlReadService(
    static fn(Usuario $user, int $workplaceId): bool => (int) $user->id === 7 && $workplaceId === 1,
    static fn(int $workerId, string $effectiveAtUtc, string $recordedAsOfUtc): array => [
        'status' => 'RESOLVED_SINGLE', 'assignments' => [['workplace_id' => 1]],
    ],
    static fn(): DateTimeImmutable => new DateTimeImmutable('2026-11-20 00:00:00', new DateTimeZone('UTC')),
);

$oneDay = $service->evaluationsForWorkerPeriod($actor, 1, 23, '2026-11-19', '2026-11-19');
$assert(($oneDay['ok'] ?? false) === true && count($oneDay['data']['items'] ?? []) === 1,
    'one-day inclusive period is accepted and returns the persisted evaluation');
$thirtyOneDays = $service->evaluationsForWorkerPeriod($actor, 1, 23, '2026-11-01', '2026-12-01');
$assert(($thirtyOneDays['ok'] ?? false) === true && count($thirtyOneDays['data']['items'] ?? []) === 1,
    '31-day inclusive maximum is accepted');
$thirtyTwoDays = $service->evaluationsForWorkerPeriod($actor, 1, 23, '2026-11-01', '2026-12-02');
$assert(($thirtyTwoDays['error'] ?? '') === 'invalid_filter', '32-day inclusive period is rejected');
$reversed = $service->evaluationsForWorkerPeriod($actor, 1, 23, '2026-11-20', '2026-11-19');
$assert(($reversed['error'] ?? '') === 'invalid_filter', 'reversed dates are rejected');
$invalid = $service->evaluationsForWorkerPeriod($actor, 1, 23, '2026-02-30', '2026-03-01');
$assert(($invalid['error'] ?? '') === 'invalid_filter', 'nonexistent civil dates are rejected');

echo "RESULT {$passes} PASS / {$fails} FAIL\n";
exit($fails === 0 ? 0 : 1);
