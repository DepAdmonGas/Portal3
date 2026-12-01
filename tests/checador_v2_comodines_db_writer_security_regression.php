<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

$root = dirname(__DIR__);
$database = file_get_contents($root . '/app/Core/Database.php') ?: '';
$writer = file_get_contents($root . '/app/Services/RolComodinesPortalWriterService.php') ?: '';
$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $label) use (&$passes, &$fails): void {
    echo ($condition ? 'PASS: ' : 'FAIL: ') . $label . PHP_EOL;
    $condition ? $passes++ : $fails++;
};
$configKeys = [
    'APP_ENV', 'CHECADOR_COMODINES_PORTAL_WRITES', 'CHECADOR_COMODINES_API_MUTATIONS_DENIED',
    'DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD',
    'CHECADOR_COMODINES_DB_HOST', 'CHECADOR_COMODINES_DB_PORT', 'CHECADOR_COMODINES_DB_DATABASE',
    'CHECADOR_COMODINES_DB_USERNAME', 'CHECADOR_COMODINES_DB_PASSWORD',
];
$originalConfigValues = [];
foreach ($configKeys as $key) $originalConfigValues[$key] = array_key_exists($key, $_ENV) ? $_ENV[$key] : null;
$_ENV['APP_ENV'] = 'preprod';
$_ENV['CHECADOR_COMODINES_PORTAL_WRITES'] = '1';
$_ENV['CHECADOR_COMODINES_API_MUTATIONS_DENIED'] = '0';
$closedWithoutApiCutover = !\App\Services\RolComodinesPortalWriterService::writesEnabled();
$_ENV['CHECADOR_COMODINES_API_MUTATIONS_DENIED'] = '1';
$_ENV['CHECADOR_COMODINES_PORTAL_WRITES'] = '0';
$closedWithoutPortalGate = !\App\Services\RolComodinesPortalWriterService::writesEnabled();
$_ENV['CHECADOR_COMODINES_PORTAL_WRITES'] = '1';
$closedWithoutDedicatedConnection = !\App\Services\RolComodinesPortalWriterService::writesEnabled();
$_ENV['DB_CONNECTION'] = 'mysql';
$_ENV['DB_HOST'] = '127.0.0.1';
$_ENV['DB_PORT'] = '1';
$_ENV['DB_DATABASE'] = 'portal3_gate_test';
$_ENV['DB_USERNAME'] = 'synthetic';
$_ENV['DB_PASSWORD'] = 'synthetic-only';
$_ENV['CHECADOR_COMODINES_DB_HOST'] = '127.0.0.1';
$_ENV['CHECADOR_COMODINES_DB_PORT'] = '1';
$_ENV['CHECADOR_COMODINES_DB_DATABASE'] = 'checador_comodines_test';
$_ENV['CHECADOR_COMODINES_DB_USERNAME'] = 'synthetic';
$_ENV['CHECADOR_COMODINES_DB_PASSWORD'] = 'synthetic-only';
\App\Core\Database::initialize();
unset($_ENV['CHECADOR_COMODINES_PORTAL_WRITES'], $_ENV['CHECADOR_COMODINES_API_MUTATIONS_DENIED']);
$closedByDefault = !\App\Services\RolComodinesPortalWriterService::writesEnabled();
$_ENV['CHECADOR_COMODINES_PORTAL_WRITES'] = '1';
$_ENV['CHECADOR_COMODINES_API_MUTATIONS_DENIED'] = '1';
$enabledInPreprodWithBothGatesAndDedicatedConnection = \App\Services\RolComodinesPortalWriterService::writesEnabled();
$_ENV['APP_ENV'] = 'production';
$_ENV['CHECADOR_COMODINES_PORTAL_WRITES'] = '1';
$closedOutsideAllowedEnvironments = !\App\Services\RolComodinesPortalWriterService::writesEnabled();
foreach ($originalConfigValues as $key => $value) {
    if ($value === null) unset($_ENV[$key]); else $_ENV[$key] = $value;
}
$assert($closedByDefault && $closedWithoutApiCutover && $closedWithoutPortalGate && $closedWithoutDedicatedConnection
    && $enabledInPreprodWithBothGatesAndDedicatedConnection && $closedOutsideAllowedEnvironments,
    'PREPROD requires both explicit gates and a dedicated connection; gates default closed and other environments stay denied');
$assert(!str_contains($writer, 'App\\Core\\Database')
    && !str_contains($writer, 'isLocalDevelopmentDatabaseConnection')
    && !str_contains($writer, 'assertLocalDevelopmentDatabase')
    && str_contains($writer, 'public static function writesEnabled(): bool')
    && str_contains($writer, "'CHECADOR_COMODINES_PORTAL_WRITES'")
    && str_contains($writer, "'CHECADOR_COMODINES_API_MUTATIONS_DENIED'")
    && str_contains($writer, "in_array(\$environment, ['dev', 'development', 'local', 'preprod'], true)")
    && !str_contains($writer, 'writer_database_not_local'),
    'canonical writer requires explicit Portal3 and API-cutover gates in approved environments');
$assert(str_contains($writer, '$connection->transaction(')
    && str_contains($writer, "Capsule::connection('checador_comodines')")
    && str_contains($writer, 'CHECADOR_COMODINES_DB_PASSWORD')
    && str_contains($writer, 'coverage_writer_unavailable')
    && str_contains($writer, '$this->dataConnection()->getPdo()->lastInsertId()')
    && !str_contains($writer, 'Capsule::connection()->getPdo()->lastInsertId()')
    && str_contains($writer, 'INSERT INTO op_rh_v2_worker_workplace_coverage_versions')
    && !str_contains($writer, 'Capsule::connection()->transaction(')
    && !str_contains($writer, 'assertDedicatedWriterProfile'),
    'coverage mutations require the configured dedicated connection and have no default fallback');
$assert(str_contains($writer, 'isMariaDbDeadlock')
    && str_contains($writer, "(int) (\$e->errorInfo[1] ?? 0) === 1213")
    && str_contains($writer, "self::failure('coverage_transition_conflict', 409)")
    && !str_contains($writer, '1205'),
    'only MariaDB deadlock 1213 on a transition maps to a concurrent state conflict');
$assert(str_contains($writer, 'INSERT INTO op_rh_v2_turnos_asignaciones')
    && str_contains($writer, 'UPDATE op_rh_v2_turnos_asignaciones')
    && str_contains($writer, "tipo_asignacion='TEMPORAL'")
    && str_contains($writer, 'id_cobertura_version')
    && !str_contains($writer, 'op_rh_v2_comodines_assignments_v1'),
    'linked assignments use canonical versioned rows and cancellation only touches linked TEMPORAL assignments');
$assert(str_contains($writer, 'INSERT INTO op_rh_v2_turnos_audit_log')
    && str_contains($writer, "FROM op_rh_v2_turnos_audit_log WHERE entity_type='WORKPLACE_COVERAGE'")
    && !str_contains($writer, 'op_rh_v2_comodines_audit_v1'),
    'audit events use the canonical audit table');
$assert(str_contains($writer, 'idempotency_key_hash')
    && str_contains($writer, 'payload_fingerprint')
    && str_contains($writer, 'lockWorkerAndWorkplaces')
    && str_contains($writer, 'assertHomeMembership')
    && str_contains($writer, 'assertNoCoverageOverlap')
    && str_contains($writer, 'writeCoverageAudit'),
    'idempotency, row locks, canonical membership, overlap checks and audit remain mandatory');
$assert(str_contains($writer, 'puesto=? AND estado IN (?,?)')
    && str_contains($writer, 'ChecadorRolComodinesService::COVERAGE_WORKER_ALLOWED_STATES')
    && str_contains($writer, 'ChecadorRolComodinesService::COVERAGE_WORKER_POSITION_ID')
    && str_contains($writer, 'resolveCoverageCandidateSource($request[\'id_personal\'], true, $connection)')
    && str_contains($writer, '$action === \'AUTHORIZE\'')
    && str_contains($writer, 'resolveCoverageCandidateSource((int) $current[\'id_personal\'], true, $connection)'),
    'the transaction re-locks and validates the same Comodines-only role and status policy as candidate search');
$assert(str_contains($writer, 'self::assertActor($actorId, ChecadorV2PermissionService::COMODINES_REQUEST, $connection)')
    && str_contains($writer, 'self::assertActor($actorId, $permission, $connection)')
    && str_contains($writer, 'self::assertScope(')
    && str_contains($writer, 'assertHomeMembership')
    && str_contains($writer, 'lockWorkerAndWorkplaces')
    && str_contains($writer, 'writeCoverageAudit')
    && str_contains($writer, 'coverage_readback_failed'),
    'server-side actor capability, scope, membership, row locks, audit and readback remain enforced');

printf("CHECADOR_V2_COMODINES_DB_WRITER_SECURITY: %d PASS / %d FAIL\n", $passes, $fails);
exit($fails === 0 ? 0 : 1);
