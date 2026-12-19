<?php

declare(strict_types=1);

use App\Services\ChecadorSystemsCapabilityBootstrapService;
use Illuminate\Database\Capsule\Manager as Capsule;

$root = '/portal3';
require $root . '/vendor/autoload.php';

if (PHP_VERSION !== '8.3.37' || !extension_loaded('pdo_mysql') || !extension_loaded('pcntl')) {
    throw new RuntimeException('CONFIG04C requires PHP 8.3.37, pdo_mysql and pcntl.');
}

$capsule = new Capsule();
$capsule->addConnection([
    'driver' => 'mysql',
    'host' => '127.0.0.1',
    'port' => 3306,
    'database' => 'bd_admongas',
    'username' => (string) getenv('CONFIG04C_DB_USER'),
    'password' => (string) getenv('CONFIG04C_DB_PASSWORD'),
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
], 'default');
$capsule->setAsGlobal();
$capsule->bootEloquent();

$db = Capsule::connection();
$identity = $db->selectOne('SELECT DATABASE() AS db_name, @@hostname AS host_name, VERSION() AS version');
if ((string) $identity->db_name !== 'bd_admongas'
    || (string) $identity->host_name !== 'fedora'
    || !str_starts_with((string) $identity->version, '11.8.8-MariaDB')) {
    throw new RuntimeException('Isolated MariaDB identity mismatch.');
}

$mode = $argv[1] ?? 'run';
if ($mode === 'worker') {
    $workerId = (string) ($argv[2] ?? '');
    $gate = (string) getenv('CONFIG04C_GATE');
    $ready = (string) getenv('CONFIG04C_READY_PREFIX') . $workerId;
    if ($workerId === '' || $gate === '' || file_put_contents($ready, 'ready', LOCK_EX) === false) {
        throw new RuntimeException('Concurrent worker setup failed.');
    }
    $deadline = microtime(true) + 20;
    while (!is_file($gate) && microtime(true) < $deadline) {
        usleep(10000);
    }
    if (!is_file($gate)) {
        throw new RuntimeException('Concurrent worker gate timed out.');
    }
    $result = (new ChecadorSystemsCapabilityBootstrapService())->bootstrap();
    echo json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL;
    exit(0);
}

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

// Rollback: a synthetic failing audit trigger must roll back ACL rows and normal
// transactional module-trigger effects together.
$db->unprepared("CREATE TRIGGER trg_config04c_test_fail_audit BEFORE INSERT ON portal3_acl_bootstrap_audit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='CONFIG04C synthetic rollback'");
$failed = false;
try {
    (new ChecadorSystemsCapabilityBootstrapService())->bootstrap();
} catch (Throwable $exception) {
    $failed = str_contains($exception->getMessage(), 'CONFIG04C synthetic rollback');
}
$assert($failed, 'Rollback injection did not fail at the audit insert.');
$assert((int) $db->table('modulos')->where('clave', ChecadorSystemsCapabilityBootstrapService::MODULE_KEY)->count() === 0, 'Module survived failed transaction.');
$assert((int) $db->table('roles_modulos')->count() === 0, 'ACL row survived failed transaction.');
$assert((int) $db->table('portal3_acl_bootstrap_audit')->count() === 0, 'Audit row survived failed transaction.');
$assert((int) $db->table('config04c_trigger_effects')->count() === 0, 'Transactional trigger effect survived failed transaction.');
$lockCheck = $db->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [ChecadorSystemsCapabilityBootstrapService::LOCK_NAME]);
$assert((int) ($lockCheck->acquired ?? 0) === 1, 'Named lock remained held after rollback.');
$db->selectOne('SELECT RELEASE_LOCK(?) AS released', [ChecadorSystemsCapabilityBootstrapService::LOCK_NAME]);
$db->unprepared('DROP TRIGGER trg_config04c_test_fail_audit');
echo "ROLLBACK=PASS\n";

// Concurrency: two isolated PHP processes start together. The unique operation
// key and named lock must yield one insert plus one verified idempotent retry.
$testDir = sys_get_temp_dir() . '/config04c-' . bin2hex(random_bytes(6));
if (!mkdir($testDir, 0700)) {
    throw new RuntimeException('Could not create private concurrency fixture.');
}
$gate = $testDir . '/go';
$readyPrefix = $testDir . '/ready-';
$env = array_merge($_ENV, [
    'CONFIG04C_DB_USER' => (string) getenv('CONFIG04C_DB_USER'),
    'CONFIG04C_DB_PASSWORD' => (string) getenv('CONFIG04C_DB_PASSWORD'),
    'CONFIG04C_GATE' => $gate,
    'CONFIG04C_READY_PREFIX' => $readyPrefix,
]);
$processes = [];
try {
    foreach (['a', 'b'] as $id) {
        $pipes = [];
        $process = proc_open([PHP_BINARY, __FILE__, 'worker', $id], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start concurrent worker.');
        }
        fclose($pipes[0]);
        $processes[] = [$process, $pipes[1], $pipes[2]];
    }
    $readyDeadline = microtime(true) + 20;
    while ((!is_file($readyPrefix . 'a') || !is_file($readyPrefix . 'b')) && microtime(true) < $readyDeadline) {
        usleep(10000);
    }
    $assert(is_file($readyPrefix . 'a') && is_file($readyPrefix . 'b'), 'Concurrent workers failed to reach the start barrier.');
    file_put_contents($gate, 'go', LOCK_EX);
    $outputs = [];
    foreach ($processes as [$process, $stdout, $stderr]) {
        $out = stream_get_contents($stdout);
        $err = stream_get_contents($stderr);
        fclose($stdout);
        fclose($stderr);
        $code = proc_close($process);
        $assert($code === 0, 'Concurrent worker failed: ' . trim($err));
        $decoded = json_decode(trim($out), true, 512, JSON_THROW_ON_ERROR);
        $assert(($decoded['ok'] ?? false) === true, 'Concurrent worker did not return success.');
        $outputs[] = $decoded;
    }
} finally {
    foreach ($processes as [$process]) {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }
    foreach (glob($testDir . '/*') ?: [] as $path) {
        @unlink($path);
    }
    @rmdir($testDir);
}
$alreadyApplied = array_column($outputs, 'already_applied');
$assert(count(array_filter($alreadyApplied, static fn ($value): bool => $value === false)) === 1, 'Expected one first-time bootstrap worker.');
$assert(count(array_filter($alreadyApplied, static fn ($value): bool => $value === true)) === 1, 'Expected one idempotent concurrent worker.');
$assert((int) $db->table('modulos')->where('clave', ChecadorSystemsCapabilityBootstrapService::MODULE_KEY)->count() === 1, 'Concurrent bootstrap created duplicate modules.');
$assert((int) $db->table('roles_modulos')->count() === 1, 'Concurrent bootstrap created duplicate ACL rows.');
$assert((int) $db->table('portal3_acl_bootstrap_audit')->count() === 1, 'Concurrent bootstrap created duplicate audit rows.');
echo "CONCURRENCY=PASS workers=2 module_rows=1 acl_rows=1 audit_rows=1\n";

$moduleId = (int) $db->table('modulos')->where('clave', ChecadorSystemsCapabilityBootstrapService::MODULE_KEY)->value('id');
$module = $db->table('modulos')->where('id', $moduleId)->first();
$acl = $db->table('roles_modulos')->where('modulo_id', $moduleId)->first();
$assert((string) $module->nombre === 'Permisos y capacidades' && (string) $module->ruta === '/configuracion/checador/permisos-capacidades' && (int) $module->activo === 1, 'Module metadata mismatch.');
$assert((int) $acl->puesto_id === 25 && (int) $acl->leer === 1 && (int) $acl->editar === 1 && (int) $acl->crear === 0 && (int) $acl->eliminar === 0 && (int) $acl->descargar === 0, 'Canonical position ACL mismatch.');
$assert((int) $db->table('usuarios_modulos')->where('modulo_id', $moduleId)->count() === 0, 'Direct user override was created.');

$audit = $db->table('portal3_acl_bootstrap_audit')->where('operation_key', ChecadorSystemsCapabilityBootstrapService::OPERATION_KEY)->first();
$osAccount = posix_getpwuid(posix_geteuid());
$assert((string) $audit->actor_type === 'LOCAL_OS_USER' && (string) $audit->actor_identifier === (string) $osAccount['name'] && (int) $audit->actor_os_uid === posix_geteuid(), 'Audit actor is not the actual OS principal.');
$assert((string) $audit->database_principal !== '' && (string) $audit->authorization_reference === 'CONFIG-04C' && str_contains((string) $audit->reason, 'no concede permisos operativos'), 'Audit authorization metadata mismatch.');
$timestampAge = (int) $db->selectOne('SELECT TIMESTAMPDIFF(SECOND, ?, UTC_TIMESTAMP()) AS age', [$audit->created_at_utc])->age;
$assert($timestampAge >= 0 && $timestampAge <= 10, 'Audit timestamp is not a recent UTC timestamp.');
$before = json_decode((string) $audit->before_json, true, 512, JSON_THROW_ON_ERROR);
$after = json_decode((string) $audit->after_json, true, 512, JSON_THROW_ON_ERROR);
$assert(($before['module']['exists'] ?? null) === false && ($before['position_acl']['exists'] ?? null) === false, 'Before-state evidence mismatch.');
$assert(($after['position_acl']['puesto_id'] ?? null) == 25 && ($after['position_acl']['leer'] ?? null) == 1 && ($after['position_acl']['editar'] ?? null) == 1 && ($after['position_acl']['crear'] ?? null) == 0 && ($after['position_acl']['eliminar'] ?? null) == 0 && ($after['position_acl']['descargar'] ?? null) == 0, 'After-state evidence mismatch.');
$assert((int) $db->table('config04c_trigger_effects')->count() === 2, 'Expected both in-transaction fixture trigger effects.');

foreach ([496, 497, 520] as $userId) {
    $effective = App\Services\ModuloService::getPermiso($userId, ChecadorSystemsCapabilityBootstrapService::MODULE_KEY);
    $assert((int) ($effective['leer'] ?? 0) === 1 && (int) ($effective['editar'] ?? 0) === 1 && (int) ($effective['crear'] ?? 0) === 0 && (int) ($effective['eliminar'] ?? 0) === 0 && (int) ($effective['descargar'] ?? 0) === 0, 'Effective ACL mismatch for position member ' . $userId);
}
$beforeIdempotentAudit = (int) $audit->id;
$repeat = (new ChecadorSystemsCapabilityBootstrapService())->bootstrap();
$assert($repeat['already_applied'] === true && (int) $repeat['audit_id'] === $beforeIdempotentAudit, 'Explicit idempotent retry did not return the existing audit.');
$assert((int) $db->table('portal3_acl_bootstrap_audit')->count() === 1 && (int) $db->table('op_rh_v2_permission_grants')->count() === 1, 'Retry changed audit or operational capability grants.');

$immutable = false;
try {
    $db->table('portal3_acl_bootstrap_audit')->where('id', $beforeIdempotentAudit)->update(['reason' => 'tamper']);
} catch (Throwable) {
    $immutable = true;
}
$assert($immutable, 'Audit update trigger did not protect the audit row.');
$assert((string) $db->table('portal3_acl_bootstrap_audit')->where('id', $beforeIdempotentAudit)->value('reason') === ChecadorSystemsCapabilityBootstrapService::REASON, 'Immutable audit row changed after rejected update.');

$source = file_get_contents($root . '/routes/web.php');
$assert(is_string($source) && !str_contains($source, 'ChecadorSystemsCapabilityBootstrapService'), 'Bootstrap service was exposed from a public route.');
$adminService = file_get_contents($root . '/app/Services/ChecadorPermissionGrantAdminService.php');
$assert(is_string($adminService) && str_contains($adminService, 'targetIsInScope'), 'Existing operational self-assignment scope guard is missing.');
echo "AUDIT=PASS actor=" . $audit->actor_identifier . " database_principal=" . $audit->database_principal . " reference=CONFIG-04C\n";
echo "CANONICAL_ACL=PASS active_position_members=3 direct_overrides=0 operations_grants_unchanged=1\n";
echo "IDEMPOTENCY=PASS\nIMMUTABLE_AUDIT=PASS\nPUBLIC_BOOTSTRAP_ROUTE=ABSENT\nOPERATIONAL_SELF_ASSIGNMENT_GUARD=PRESERVED\n";
