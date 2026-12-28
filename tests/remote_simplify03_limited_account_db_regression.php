<?php

declare(strict_types=1);

use App\Core\PasswordService;
use App\Core\Session;
use App\Models\Usuario;
use App\Services\ChecadorPortalWorkerIdentityService;
use App\Services\LimitedPortalAccountAccessService;
use App\Services\UserCredentialsService;
use Illuminate\Database\Capsule\Manager as Capsule;

$root = '/portal3';
require $root . '/vendor/autoload.php';

if (PHP_VERSION !== '8.3.37' || !extension_loaded('pdo_mysql') || !extension_loaded('pcntl')) {
    throw new RuntimeException('REMOTE-SIMPLIFY-03 isolated test requires PHP 8.3.37, pdo_mysql, and pcntl.');
}

function connectFixture(): void
{
    $capsule = new Capsule();
    $capsule->addConnection([
        'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306,
        'database' => 'remote_simplify03_test', 'username' => 'root',
        'password' => (string) getenv('REMOTE_SIMPLIFY03_DB_PASSWORD'),
        'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '',
    ], 'default');
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
}

connectFixture();
$db = Capsule::connection();
$identity = $db->selectOne('SELECT DATABASE() AS db_name, @@hostname AS host_name, VERSION() AS version');
if ((string) $identity->db_name !== 'remote_simplify03_test'
    || (string) $identity->host_name !== 'remote-simplify03-test'
    || !str_starts_with((string) $identity->version, (string) getenv('REMOTE_SIMPLIFY03_EXPECTED_VERSION'))) {
    throw new RuntimeException('Disposable MariaDB identity mismatch.');
}
Session::init();

$assert = static function (bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException('FAIL ' . $label);
    echo 'PASS ' . $label . PHP_EOL;
};

if (($argv[1] ?? '') === 'username-worker') {
    $username = (string) ($argv[2] ?? '');
    $delayMs = max(0, min(2000, (int) ($argv[3] ?? 0)));
    $outcome = UserCredentialsService::withUsernameLock($username, static function () use ($username, $delayMs): string {
        return Capsule::connection()->transaction(static function () use ($username, $delayMs): string {
            $values = [
                'usuario' => $username,
                'password' => 'FixtureStrong1!Password',
                'password_confirmacion' => 'FixtureStrong1!Password',
            ];
            if (UserCredentialsService::validate($values) !== []) return 'DUPLICATE';
            $user = new Usuario();
            $user->nombre = 'Concurrencia fixture';
            $user->usuario = $username;
            $user->email = '';
            $user->telefono = '';
            $user->id_gas = 4;
            $user->id_puesto = 26;
            $user->fecha_nacimiento = null;
            $user->fecha_ingreso = '2020-01-01';
            $user->estado_civil = '';
            $user->seguro_social = '';
            $user->domicilio = '';
            $user->firma = '';
            $user->bitacora_app = 0;
            $user->responsabilidad_sgm = '';
            $user->estatus = 0;
            PasswordService::assign($user, $values['password']);
            $user->save();
            if ($delayMs > 0) usleep($delayMs * 1000);
            return 'CREATED';
        }, 3);
    });
    echo 'USERNAME_RESULT=' . $outcome . PHP_EOL;
    exit(0);
}

$assert((string) $db->table('tb_usuarios')->where('id', 101)->value('portal_access_profile') === 'STANDARD'
    && LimitedPortalAccountAccessService::accountKind(101) === 'standard',
    'legacy account retains standard profile after the additive migration');
$schemaGuard = new ReflectionMethod(ChecadorPortalWorkerIdentityService::class, 'limitedAccountSchemaReady');
$schemaGuard->setAccessible(true);
$assert($schemaGuard->invoke(new ChecadorPortalWorkerIdentityService()) === true,
    'application refuses create until all migration columns, table engines, and trigger contracts match');

$db->table('op_rh_v2_portal_worker_identity')->insert([
    'id_usuario' => 102, 'id_personal' => 201, 'valido_desde_utc' => '2026-12-18 12:00:00.000000',
    'estado' => 'ACTIVE', 'asignado_por_usuario_id' => 101, 'motivo' => 'Vínculo de cuenta fixture',
    'autorizacion_json' => json_encode(['permission' => 'fixture', 'actor_id' => 101], JSON_THROW_ON_ERROR),
    'creado_at_utc' => '2026-12-18 12:00:00.000000',
]);
$assert((int) $db->table('op_rh_v2_portal_worker_identity_audit')->where('event_type', 'LINK')->count() === 1,
    'existing active account linking still uses REMOTE-03 identity audit');

$makeLimitedAccount = static function (int $workerId, string $username, bool $writeMarker = true): int {
    return Capsule::connection()->transaction(static function () use ($workerId, $username, $writeMarker): int {
        $values = [
            'usuario' => $username, 'password' => 'FixtureStrong1!Password',
            'password_confirmacion' => 'FixtureStrong1!Password',
        ];
        $errors = UserCredentialsService::validate($values);
        if ($errors !== []) throw new RuntimeException('Fixture credentials invalid: ' . implode(',', array_keys($errors)));
        $user = new Usuario();
        $user->nombre = (string) Capsule::table('op_rh_personal')->where('id', $workerId)->value('nombre_completo');
        $user->usuario = $username;
        $user->email = '';
        $user->telefono = '';
        $user->id_gas = 4;
        $user->id_puesto = 26;
        $user->fecha_nacimiento = null;
        $user->fecha_ingreso = (string) Capsule::table('op_rh_personal')->where('id', $workerId)->value('fecha_ingreso');
        $user->estado_civil = '';
        $user->seguro_social = '';
        $user->domicilio = '';
        $user->firma = '';
        $user->bitacora_app = 0;
        $user->responsabilidad_sgm = '';
        $user->estatus = 0;
        $user->portal_access_profile = 'ATTENDANCE_LIMITED';
        PasswordService::assign($user, $values['password']);
        $user->save();
        $actorId = 101;
        $now = '2026-12-18 12:00:00.000000';
        Capsule::table('op_rh_v2_portal_worker_identity')->insert([
            'id_usuario' => $user->id, 'id_personal' => $workerId, 'valido_desde_utc' => $now,
            'estado' => 'ACTIVE', 'asignado_por_usuario_id' => $actorId, 'motivo' => 'Cuenta limitada fixture',
            'autorizacion_json' => json_encode(['permission' => 'fixture', 'actor_id' => $actorId], JSON_THROW_ON_ERROR),
            'creado_at_utc' => $now,
        ]);
        if ($writeMarker) {
            Capsule::table('op_rh_v2_portal_limited_account')->insert([
                'id_usuario' => $user->id, 'profile_key' => 'ATTENDANCE_LIMITED',
                'created_by_usuario_id' => $actorId, 'reason' => 'Cuenta limitada fixture',
                'authorization_json' => json_encode(['permission' => 'fixture', 'actor_id' => $actorId], JSON_THROW_ON_ERROR),
                'created_at_utc' => $now,
            ]);
        }
        return (int) $user->id;
    }, 3);
};

$createdId = $makeLimitedAccount(202, 'limited-fixture');
$assert(LimitedPortalAccountAccessService::accountKind($createdId) === 'limited',
    'new active RH employee receives a persisted limited account marker');
$assert((int) $db->table('op_rh_v2_portal_limited_account_audit')->where('id_usuario', $createdId)
    ->where('actor_usuario_id', 101)->where('event_type', 'ACCOUNT_CREATED')->count() === 1,
    'limited-account audit trigger records actor and creation');
$assert(PasswordService::verify('FixtureStrong1!Password', '', (string) $db->table('tb_usuarios')->where('id', $createdId)->value('password_hash')),
    'created account stores an institutional Argon2id password hash');

$profileUpdateBlocked = false;
try { $db->table('tb_usuarios')->where('id', $createdId)->update(['portal_access_profile' => 'STANDARD']); }
catch (Throwable) { $profileUpdateBlocked = true; }
$assert($profileUpdateBlocked && LimitedPortalAccountAccessService::accountKind($createdId) === 'limited',
    'limited profile cannot be changed to standard by updating the account');
$markerUpdateBlocked = false;
try { $db->table('op_rh_v2_portal_limited_account')->where('id_usuario', $createdId)->update(['reason' => 'alteración prohibida']); }
catch (Throwable) { $markerUpdateBlocked = true; }
$auditUpdateBlocked = false;
try { $db->table('op_rh_v2_portal_limited_account_audit')->where('id_usuario', $createdId)->update(['reason' => 'alteración prohibida']); }
catch (Throwable) { $auditUpdateBlocked = true; }
$auditDeleteBlocked = false;
try { $db->table('op_rh_v2_portal_limited_account_audit')->where('id_usuario', $createdId)->delete(); }
catch (Throwable) { $auditDeleteBlocked = true; }
$assert($markerUpdateBlocked && $auditUpdateBlocked && $auditDeleteBlocked,
    'profile and audit history reject mutation and deletion');

$unauthorized = (new ChecadorPortalWorkerIdentityService())->createLimitedAccountFromRemoteScreen(
    101, 0, 203, 'should-not-create', 'FixtureStrong1!Password', 'FixtureStrong1!Password', 'Prueba sin sesión'
);
$assert(($unauthorized['code'] ?? '') === 'permission_denied'
    && $db->table('tb_usuarios')->where('usuario', 'should-not-create')->doesntExist(),
    'direct creation call without authenticated effective authority is denied without writes');

$collationEqual = $db->selectOne("SELECT LOWER(CONVERT('José' USING utf8mb3)) COLLATE utf8mb3_spanish_ci = LOWER(CONVERT('Jose' USING utf8mb3)) COLLATE utf8mb3_spanish_ci AS same");
$assert((int) ($collationEqual->same ?? 0) === 1, 'fixture username collation treats accent variants as equal');
$work = sys_get_temp_dir() . '/remote-simplify03-concurrency-' . bin2hex(random_bytes(6));
if (!mkdir($work, 0700)) throw new RuntimeException('Could not create private concurrency fixture directory.');
$environment = array_merge(getenv(), [
    'REMOTE_SIMPLIFY03_DB_PASSWORD' => (string) getenv('REMOTE_SIMPLIFY03_DB_PASSWORD'),
    'REMOTE_SIMPLIFY03_EXPECTED_VERSION' => (string) getenv('REMOTE_SIMPLIFY03_EXPECTED_VERSION'),
]);
$processes = [];
try {
    foreach ([['José', 1000], ['Jose', 0]] as $index => [$username, $delay]) {
        $pipes = [];
        $process = proc_open([PHP_BINARY, __FILE__, 'username-worker', $username, (string) $delay], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes, $root, $environment);
        if (!is_resource($process)) throw new RuntimeException('Could not spawn username lock fixture.');
        fclose($pipes[0]);
        $processes[$index] = [$process, $pipes[1], $pipes[2]];
        if ($index === 0) usleep(150000);
    }
    $outcomes = [];
    foreach ($processes as [$process, $stdout, $stderr]) {
        $out = stream_get_contents($stdout);
        $err = stream_get_contents($stderr);
        fclose($stdout);
        fclose($stderr);
        $status = proc_close($process);
        if ($status !== 0) throw new RuntimeException('Username worker failed: ' . preg_replace('/[^a-zA-Z0-9_:= .-]/', '_', (string) $err));
        if (preg_match('/USERNAME_RESULT=(CREATED|DUPLICATE)/', (string) $out, $matches) !== 1) {
            throw new RuntimeException('Username worker returned no classified result.');
        }
        $outcomes[] = $matches[1];
    }
    sort($outcomes);
    $assert($outcomes === ['CREATED', 'DUPLICATE']
        && (int) $db->table('tb_usuarios')->whereIn('usuario', ['José', 'Jose'])->count() === 1,
        'concurrent equivalent usernames serialize and only one account is inserted');
} finally {
    foreach ($processes as [$process, $stdout, $stderr]) {
        if (is_resource($process)) proc_terminate($process);
        if (is_resource($stdout)) fclose($stdout);
        if (is_resource($stderr)) fclose($stderr);
    }
    @rmdir($work);
}

$rollbackUsername = 'rollback-fixture';
$beforeRollback = [
    'users' => (int) $db->table('tb_usuarios')->count(),
    'identities' => (int) $db->table('op_rh_v2_portal_worker_identity')->count(),
    'limited' => (int) $db->table('op_rh_v2_portal_limited_account')->count(),
];
$db->unprepared("CREATE TRIGGER remote_simplify03_fail_limited_audit BEFORE INSERT ON op_rh_v2_portal_limited_account_audit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='isolated audit failure'");
$rollbackFailed = false;
try { $makeLimitedAccount(203, $rollbackUsername); }
catch (Throwable) { $rollbackFailed = true; }
$db->unprepared('DROP TRIGGER remote_simplify03_fail_limited_audit');
$assert($rollbackFailed && $db->table('tb_usuarios')->where('usuario', $rollbackUsername)->doesntExist()
    && $db->table('op_rh_v2_portal_worker_identity')->where('id_personal', 203)->doesntExist()
    && (int) $db->table('tb_usuarios')->count() === $beforeRollback['users']
    && (int) $db->table('op_rh_v2_portal_worker_identity')->count() === $beforeRollback['identities']
    && (int) $db->table('op_rh_v2_portal_limited_account')->count() === $beforeRollback['limited'],
    'failure in the audit trigger rolls back account, identity, and limited profile together');

$assert((int) $db->table('op_rh_v2_portal_limited_account_audit')->where('id_usuario', $createdId)->count() === 1,
    'successful creation audit remains intact after failed transaction');
echo 'REMOTE_SIMPLIFY03_DB_RESULT=PASS' . PHP_EOL;
