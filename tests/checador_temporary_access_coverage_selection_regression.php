<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\ChecadorTemporaryAccessSqlService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$capsule->setAsGlobal();
$db = Capsule::connection();
$schema = $db->getSchemaBuilder();
$schema->create('op_rh_personal', static function (Blueprint $table): void {
    $table->integer('id')->primary();
    $table->integer('estado');
});
$schema->create('op_rh_v2_worker_workplace_coverage_versions', static function (Blueprint $table): void {
    $table->integer('id')->primary();
    $table->string('coverage_uuid');
    $table->integer('id_personal');
    $table->string('fecha_desde_local');
    $table->string('fecha_hasta_local_exclusiva');
    $table->string('status');
    $table->integer('supersedes_id')->nullable();
    $table->integer('id_coverage_workplace');
});
$schema->create('op_rh_v2_turnos_audit_log', static function (Blueprint $table): void {
    $table->integer('id')->primary();
    $table->string('entity_type');
    $table->integer('entity_id');
    $table->string('operacion');
    $table->text('detalle_json');
});
$db->table('op_rh_personal')->insert(['id' => 1, 'estado' => 1]);
$method = new ReflectionMethod(ChecadorTemporaryAccessSqlService::class, 'selectEffectiveCoverageRevision');
$read = static fn(string $date): array => $method->invoke(null, $db, 1, $date);
$check = static function (bool $ok, string $name): void {
    if (!$ok) throw new RuntimeException($name);
    echo 'PASS ' . $name . PHP_EOL;
};
$check($read('2026-12-01')['status'] === 'unknown', 'requires an existing transaction');
$db->beginTransaction();
$check($read('2026-12-01')['status'] === 'none', 'no effective coverage');
$base = ['id' => 1, 'coverage_uuid' => 'one', 'id_personal' => 1,
    'fecha_desde_local' => '2026-12-01', 'fecha_hasta_local_exclusiva' => '2026-12-05',
    'status' => 'AUTHORIZED', 'supersedes_id' => null, 'id_coverage_workplace' => 2];
$db->table('op_rh_v2_worker_workplace_coverage_versions')->insert($base);
$result = $read('2026-12-02');
$check($result['status'] === 'authorized' && $result['coverage']['id_coverage_workplace'] === 2, 'effective authorized revision selected');
$check($read('2026-12-05')['status'] === 'none', 'end date is exclusive');
$db->table('op_rh_v2_worker_workplace_coverage_versions')->insert(array_replace($base, ['id' => 2, 'coverage_uuid' => 'two']));
$check($read('2026-12-02')['status'] === 'unknown', 'overlapping coverages fail closed');
$db->table('op_rh_v2_worker_workplace_coverage_versions')->where('id', 2)->delete();
$db->table('op_rh_v2_worker_workplace_coverage_versions')->insert(array_replace($base, ['id' => 3, 'status' => 'CANCELLED', 'supersedes_id' => 1]));
$db->table('op_rh_v2_turnos_audit_log')->insert(['id' => 1, 'entity_type' => 'WORKPLACE_COVERAGE', 'entity_id' => 3,
    'operacion' => 'CANCEL', 'detalle_json' => '{"cancel_effective_from_local":"2026-12-03"}']);
$check(($read('2026-12-02')['coverage']['id'] ?? null) === 1, 'cancellation retains previous coverage before cut');
$check($read('2026-12-03')['status'] === 'none', 'cancellation takes effect on its cut date');
$db->table('op_rh_personal')->where('id', 1)->update(['estado' => 0]);
$check($read('2026-12-02')['status'] === 'unknown', 'inactive worker denied');
$db->rollBack();
echo "RESULT: 8 PASS / 0 FAIL (isolated SQLite; no concurrency evidence)\n";
