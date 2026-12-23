<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

// CLI fixture: this isolated SQL regression has no interactive user session.
$_SESSION = [];

use App\Models\Usuario;
use App\Services\ChecadorPayrollPeriodService;
use App\Services\ChecadorWeeklyScheduleSqlWriteService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

if (getenv('CHECADOR_PER01_ISOLATED_MARIADB') !== '1'
    || getenv('DB_DATABASE') !== 'checador_per01_isolated') {
    fwrite(STDERR, "PER01 MariaDB regression requires its isolated runner.\n");
    exit(2);
}

$capsule = new Capsule();
$capsule->addConnection([
    'driver' => 'mysql', 'host' => getenv('DB_HOST') ?: '127.0.0.1',
    'port' => getenv('DB_PORT') ?: '3306', 'database' => getenv('DB_DATABASE'),
    'username' => getenv('DB_USERNAME') ?: 'root', 'password' => getenv('DB_PASSWORD') ?: '',
    'unix_socket' => getenv('DB_SOCKET') ?: '',
    'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '',
]);
$capsule->setAsGlobal();
$capsule->bootEloquent();

Capsule::schema()->create('op_rh_personal', static function (Blueprint $table): void {
    $table->increments('id');
    $table->integer('estado');
});
Capsule::schema()->create('op_rh_v2_turnos_plantillas', static function (Blueprint $table): void {
    $table->increments('id'); $table->string('clave'); $table->integer('version'); $table->string('nombre');
    $table->string('tipo_turno'); $table->string('scope'); $table->integer('id_estacion')->nullable(); $table->integer('es_activo');
});
Capsule::schema()->create('op_rh_v2_turnos_segmentos', static function (Blueprint $table): void {
    $table->increments('id'); $table->integer('id_plantilla'); $table->integer('ordinal'); $table->string('tipo_segmento');
    $table->string('hora_inicio_local'); $table->string('hora_fin_local'); $table->integer('dia_offset_inicio'); $table->integer('dia_offset_fin');
});
Capsule::schema()->create('op_rh_v2_turnos_asignaciones', static function (Blueprint $table): void {
    $table->increments('id'); $table->integer('id_personal'); $table->integer('id_estacion'); $table->integer('id_plantilla')->nullable();
    $table->string('tipo_asignacion'); $table->string('dia_semana'); $table->date('valido_desde'); $table->date('valido_hasta')->nullable();
    $table->integer('es_activo'); $table->dateTime('creado_at'); $table->dateTime('registrado_at_utc');
    $table->integer('creado_por_usuario_id')->nullable(); $table->integer('actualizado_por_usuario_id')->nullable(); $table->string('motivo')->nullable();
});
Capsule::schema()->create('op_rh_v2_turnos_audit_log', static function (Blueprint $table): void {
    $table->increments('id'); $table->string('entity_type'); $table->integer('entity_id'); $table->string('operacion');
    $table->integer('id_usuario_actor'); $table->integer('id_estacion'); $table->integer('id_personal')->nullable();
    $table->string('tipo_asignacion')->nullable(); $table->date('valido_desde')->nullable(); $table->date('valido_hasta')->nullable();
    $table->integer('id_plantilla')->nullable(); $table->integer('version_plantilla')->nullable(); $table->json('detalle_json')->nullable();
    $table->dateTime('recorded_at_utc');
});
Capsule::schema()->create('op_rh_v2_localidades_zonas_horarias', static function (Blueprint $table): void {
    $table->increments('id'); $table->integer('id_localidad'); $table->date('valido_desde');
    $table->date('valido_hasta')->nullable(); $table->string('timezone_iana', 64);
});
Capsule::schema()->create('op_rh_v2_jornadas_programadas', static function (Blueprint $table): void {
    $table->increments('id'); $table->integer('id_personal'); $table->integer('id_estacion'); $table->date('fecha_jornada_local');
});

Capsule::table('op_rh_personal')->insert([
    ['id' => 42, 'estado' => 1], ['id' => 43, 'estado' => 1], ['id' => 99, 'estado' => 1],
]);
Capsule::table('op_rh_v2_localidades_zonas_horarias')->insert([
    ['id_localidad' => 1, 'valido_desde' => '2020-01-01', 'valido_hasta' => null, 'timezone_iana' => 'America/Mexico_City'],
    ['id_localidad' => 6, 'valido_desde' => '2020-01-01', 'valido_hasta' => null, 'timezone_iana' => 'America/Mexico_City'],
]);
Capsule::table('op_rh_v2_turnos_asignaciones')->insert([
    'id_personal' => 99, 'id_estacion' => 1, 'id_plantilla' => null, 'tipo_asignacion' => 'HABITUAL',
    'dia_semana' => 'LUNES', 'valido_desde' => '2026-12-21', 'valido_hasta' => null,
    'es_activo' => 1, 'creado_at' => '2026-01-01 00:00:00', 'registrado_at_utc' => '2026-01-01 00:00:00',
    'creado_por_usuario_id' => 77, 'actualizado_por_usuario_id' => null, 'motivo' => null,
]);

putenv('APP_ENV=dev');
putenv('CHECADOR_ADVANCED_DEMO_ENABLED=0');
putenv('CHECADOR_M03_SQL_WRITES_ENABLED=0');
putenv('CHECADOR_M03_API_WRITER_DISABLED=0');
putenv('CHECADOR_M03_SCHEMA_PREFLIGHT_OK=0');
$service = new ChecadorWeeklyScheduleSqlWriteService(
    static fn(Usuario $actor, int $place): bool => (int) $actor->id === 77 && in_array($place, [1, 6], true),
    static fn(int $worker, int $place, string $from, string $to): array => in_array($worker, [42, 43], true)
        && in_array($place, [1, 6], true) ? ['ok' => true, 'valid_to' => null] : ['ok' => false, 'error' => 'membership_unverified'],
    static fn(string $name): bool => $name === 'checador_m03_assignment_writer',
    static fn(): DateTimeImmutable => new DateTimeImmutable('2026-11-18T12:00:00Z', new DateTimeZone('UTC'))
);
$actor = new Usuario();
$actor->id = 77;
$passes = 0;
$assert = static function (bool $condition, string $message) use (&$passes): void {
    if (!$condition) throw new RuntimeException('FAIL ' . $message);
    $passes++;
    echo 'PASS ' . $message . PHP_EOL;
};
$periodGuard = new ReflectionMethod(\App\Controllers\ChecadorController::class, 'temporaryAssignmentMatchesPeriod');
$periodGuard->setAccessible(true);
$validGuardPayload = [
    'period_year' => '2026', 'period_number' => '49', 'target_date' => '2026-12-06', 'week_start' => '2026-11-30',
];
$assert($periodGuard->invoke(null, 1, $validGuardPayload) === true
    && $periodGuard->invoke(null, 1, array_replace($validGuardPayload, ['week_start' => '2026-12-07'])) === false
    && $periodGuard->invoke(null, 1, array_diff_key($validGuardPayload, ['period_number' => true])) === false
    && $periodGuard->invoke(null, 6, $validGuardPayload) === false,
    'server-side guard rejects missing or altered period and internal-week context');
$createTemporary = static function (int $place, int $worker, string $date, string $monday, string $key) use ($service, $actor): array {
    return $service->create($actor, [
        'workplace_id' => $place, 'worker_id' => $worker, 'week_start' => $monday, 'target_date' => $date,
        'effective_start_date' => '', 'tipo_asignacion' => 'TEMPORAL', 'template_id' => 'REST',
        'idempotency_key' => $key, 'motivo' => 'PER-01 isolated regression',
    ]);
};
$unauthorized = $createTemporary(2, 42, '2026-12-06', '2026-11-30', 'per01-out-of-scope-00001');
$assert(($unauthorized['error'] ?? '') === 'permission_denied'
    && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_estacion', 2)->count() === 0,
    'unauthorized locality is denied before any assignment write');

$weekly = ChecadorPayrollPeriodService::byNumber(1, 2026, 49);
$assert(is_array($weekly) && $weekly['start_date'] === '2026-12-03' && $weekly['end_date'] === '2026-12-09',
    'weekly period 49 resolves through existing payroll service');
$sunday = $createTemporary(1, 42, '2026-12-06', '2026-11-30', 'per01-week-sunday-00001');
$monday = $createTemporary(1, 42, '2026-12-07', '2026-12-07', 'per01-week-monday-0001');
$assert(($sunday['ok'] ?? false) && ($monday['ok'] ?? false)
    && ($sunday['assignment']['valido_desde'] ?? '') === '2026-12-06'
    && ($monday['assignment']['valido_desde'] ?? '') === '2026-12-07',
    'Thursday–Wednesday temporary assignments spanning Sunday/Monday each commit and read back');
$weeklyRows = Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_estacion', 1)->where('id_personal', 42)->get();
$assert($weeklyRows->count() === 2 && $weeklyRows->every(static fn($row): bool => in_array((string) $row->valido_desde, $weekly['dates'] ? array_column($weekly['dates'], 'date') : [], true)),
    'weekly writes stay inside the payroll dates and preserve one-date scope');
$beforeReplay = Capsule::table('op_rh_v2_turnos_asignaciones')->count();
$replay = $createTemporary(1, 42, '2026-12-06', '2026-11-30', 'per01-week-sunday-00001');
$assert(($replay['replayed'] ?? false) === true && Capsule::table('op_rh_v2_turnos_asignaciones')->count() === $beforeReplay,
    'double submission replays idempotently without duplicate rows');

$fortnight = ChecadorPayrollPeriodService::byNumber(6, 2026, 23);
$assert(is_array($fortnight) && $fortnight['start_date'] === '2026-12-01' && $fortnight['end_date'] === '2026-12-15',
    'first fortnight resolves to December 1–15');
$fortnightWrites = [
    $createTemporary(6, 43, '2026-12-01', '2026-11-30', 'per01-fn-week1-000001'),
    $createTemporary(6, 43, '2026-12-08', '2026-12-07', 'per01-fn-week2-000001'),
    $createTemporary(6, 43, '2026-12-14', '2026-12-14', 'per01-fn-week3-000001'),
];
$assert(count(array_filter($fortnightWrites, static fn(array $result): bool => ($result['ok'] ?? false) === true)) === 3,
    'quincena changes spanning three internal Monday weeks commit with readback');
$quincenaRows = Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_estacion', 6)->where('id_personal', 43)->get();
$assert($quincenaRows->count() === 3 && $quincenaRows->every(static fn($row): bool => in_array((string) $row->valido_desde, array_column($fortnight['dates'], 'date'), true)),
    'quincena writes contain no duplicates or dates outside the selected payroll period');
$assert(Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 99)->where('valido_desde', '2026-12-21')->exists(),
    'pre-existing habitual assignment outside selected periods remains unchanged');
$beforeAtomicAssignments = Capsule::table('op_rh_v2_turnos_asignaciones')->count();
$beforeAtomicAudits = Capsule::table('op_rh_v2_turnos_audit_log')->count();
Capsule::unprepared("CREATE TRIGGER per01_fail_audit BEFORE INSERT ON op_rh_v2_turnos_audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'isolated PER-01 audit failure'");
$failedAtomicWrite = $createTemporary(1, 42, '2026-12-09', '2026-12-07', 'per01-atomic-failure-0001');
Capsule::unprepared('DROP TRIGGER per01_fail_audit');
$assert(($failedAtomicWrite['ok'] ?? false) === false
    && Capsule::table('op_rh_v2_turnos_asignaciones')->count() === $beforeAtomicAssignments
    && Capsule::table('op_rh_v2_turnos_audit_log')->count() === $beforeAtomicAudits,
    'audit failure rolls back the temporary assignment and audit transaction without partial writes');

echo "PER01_MARIADB_ISOLATED: {$passes} PASS / 0 FAIL" . PHP_EOL;
