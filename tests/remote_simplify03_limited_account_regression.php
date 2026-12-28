<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

use App\Services\LimitedPortalAccountAccessService;
use Illuminate\Database\Capsule\Manager as Capsule;

$passed = 0;
$failed = 0;
$assert = static function (bool $condition, string $label) use (&$passed, &$failed): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $label . PHP_EOL;
    $condition ? $passed++ : $failed++;
};

$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'default');
$capsule->setAsGlobal();
$capsule->bootEloquent();
$connection = Capsule::connection('default');
$connection->getSchemaBuilder()->create('tb_usuarios', static function ($table): void {
    $table->integer('id')->primary();
});
$connection->table('tb_usuarios')->insert(['id' => 9901]);
$assert(LimitedPortalAccountAccessService::accountKind(9901) === 'standard',
    'ordinary accounts remain usable before the optional profile-column migration');
$connection->getSchemaBuilder()->table('tb_usuarios', static function ($table): void {
    $table->string('portal_access_profile')->default('STANDARD');
});
$connection->table('tb_usuarios')->where('id', 9901)->update(['portal_access_profile' => 'STANDARD']);
$assert(LimitedPortalAccountAccessService::accountKind(9901) === 'standard',
    'an installed profile column preserves ordinary accounts');
$connection->table('tb_usuarios')->where('id', 9901)->update(['portal_access_profile' => 'ATTENDANCE_LIMITED']);
$assert(LimitedPortalAccountAccessService::accountKind(9901) === 'limited',
    'an installed limited profile is still enforced');

$allowed = [
    ['GET', '/home'], ['GET', '/home?tab=attendance'],
    ['GET', '/mi-asistencia'], ['GET', '/mi-asistencia?date=2026-12-18'],
    ['GET', '/perfil'], ['GET', '/perfil/avatar/9901'],
    ['POST', '/logout'], ['POST', '/refresh-token'],
    ['POST', '/mi-asistencia/operacion'], ['POST', '/mi-asistencia/desafio'],
    ['POST', '/mi-asistencia/confirmar'], ['POST', '/mi-asistencia/resultado'],
    ['POST', '/perfil/cambiar-password'], ['POST', '/perfil/actualizar-datos'],
    ['POST', '/perfil/actualizar-informacion-personal'], ['POST', '/perfil/actualizar-foto'],
    ['POST', '/perfil/eliminar-foto'], ['POST', '/perfil/actualizar-firma'],
    ['POST', '/perfil/eliminar-firma'], ['POST', '/perfil/2fa/preparar'],
    ['POST', '/perfil/2fa/activar'], ['POST', '/perfil/2fa/desactivar'],
    ['POST', '/perfil/correo-recuperacion/enviar'], ['POST', '/perfil/correo-recuperacion/verificar'],
    ['POST', '/perfil/correo-recuperacion/revocar'], ['POST', '/token-telegram/status'],
    ['POST', '/token-telegram/generate'], ['POST', '/token-telegram/revoke'],
    ['POST', '/token-telegram/test-notification'],
];
foreach ($allowed as [$method, $uri]) {
    $assert(LimitedPortalAccountAccessService::allowsLimitedPath(9901, $method, $uri), "allow {$method} {$uri}");
}

$denied = [
    ['GET', '/'], ['GET', '/configuracion'], ['GET', '/departamento-operativo/recursos-humanos/checador/asistencia-remota'],
    ['GET', '/home/tutorial/complete'], ['POST', '/home/tutorial/complete'],
    ['POST', '/configuracion/usuarios'], ['POST', '/departamento-operativo/recursos-humanos/checador/horarios/guardar'],
    ['POST', '/telegram/webhook'], ['GET', '/token-telegram/status'],
    ['POST', '/perfil/avatar/9901'], ['GET', '/perfil/avatar/497'],
    ['GET', '/home/../configuracion'], ['GET', '/home%2F..%2Fconfiguracion'],
    ['HEAD', '/home'], ['POST', '/perfil/cambiar-password-extra'],
];
foreach ($denied as [$method, $uri]) {
    $assert(!LimitedPortalAccountAccessService::allowsLimitedPath(9901, $method, $uri), "deny {$method} {$uri}");
}
$assert(!LimitedPortalAccountAccessService::allowsLimitedPath(0, 'GET', '/home'), 'rejects an invalid authenticated identity');

$files = [
    'middleware' => 'app/Middleware/AuthMiddleware.php',
    'home' => 'app/Controllers/HomeController.php',
    'identity' => 'app/Services/ChecadorPortalWorkerIdentityService.php',
    'remote' => 'app/Services/ChecadorRemoteAttendanceService.php',
    'controller' => 'app/Controllers/ChecadorRemoteAttendanceController.php',
    'routes' => 'routes/web.php',
    'view' => 'app/Views/departamento-operativo/2-recursos-humanos/checador/remote-attendance.php',
    'js' => 'public/assets/js/departamento-operativo/2-recursos-humanos/checador.remote-attendance.init.js',
    'migration' => 'database/migrations/2026_12_18_000002_create_op_rh_v2_portal_limited_accounts.sql',
    'credentials' => 'app/Services/UserCredentialsService.php',
    'passwords' => 'app/Core/PasswordService.php',
    'model' => 'app/Models/Usuario.php',
    'addendum' => 'docs/v2/REMOTE_SIMPLIFY_03_ADDENDUM_20261218.md',
];
$source = [];
foreach ($files as $key => $path) {
    $source[$key] = file_get_contents($root . '/' . $path);
    if (!is_string($source[$key])) {
        fwrite(STDERR, "MISSING_FILE=$path\n");
        exit(1);
    }
}

$identity = $source['identity'];
$assert(str_contains($identity, '$newAccountId === $actorId && !$systemsActor')
    && str_contains($identity, "->where('u.id', '<>', \$actorId)"),
    'existing-account search excludes the acting account and the service blocks non-Sistemas self-linking');
$createStart = strpos($identity, 'public function createLimitedAccountFromRemoteScreen(');
$createEnd = strpos($identity, 'private function persistLink(', $createStart ?: 0);
$createBody = $createStart === false || $createEnd === false ? '' : substr($identity, $createStart, $createEnd - $createStart);
$assert($createBody !== '' && str_contains($createBody, 'withUsernameLock(')
    && str_contains($createBody, '->transaction(') && str_contains($createBody, 'lockRemoteAuthorizedActor(')
    && str_contains($createBody, 'lockRemoteWorker(') && str_contains($createBody, 'UserCredentialsService::validate(')
    && str_contains($createBody, 'PasswordService::assign(') && str_contains($createBody, 'linkFromRemoteScreen(')
    && str_contains($createBody, 'LIMITED_ACCOUNT_AUDIT_TABLE')
    && str_contains($createBody, "'already_created'") && str_contains($createBody, "'identity_conflict'"),
    'account, explicit identity link, and audit share a transaction with actor/scope checks and idempotent retry');
$assert(str_contains($createBody, "where('estado', 1)") && str_contains($createBody, "where('estatus', 0)")
    && str_contains($createBody, "where('tipo_puesto', 'Invitado')") && str_contains($createBody, 'limited_position_not_restricted')
    && str_contains($createBody, "->portal_access_profile = 'ATTENDANCE_LIMITED'")
    && str_contains($identity, "portal_access_profile = 'ATTENDANCE_LIMITED'"),
    'creation requires active RH, resolves the minimum position dynamically, and sets the limited profile marker');
$assert(str_contains($createBody, 'worker_station_unavailable') && str_contains($createBody, 'isValidCivilDate($hireDate)')
    && !preg_match('/id_gas\s*=\s*1|positionId\s*=\s*26|tb_puestos.*\bid\s*=\s*26/i', $createBody),
    'creation uses a real active station and RH hire date without synthetic station, position, or birth date');

$assert(str_contains($source['middleware'], 'validateAccessToken()')
    && str_contains($source['middleware'], "Session::get('usuario')['id']")
    && str_contains($source['middleware'], "LimitedPortalAccountAccessService::accountKind(")
    && str_contains($source['middleware'], 'allowsLimitedPath(')
    && str_contains($source['middleware'], "http_response_code(403)")
    && str_contains($source['middleware'], "http_response_code(503)"),
    'the limited profile is checked centrally after token/session identity and before every authenticated controller');
$assert(str_contains($source['home'], "LimitedPortalAccountAccessService::isLimited(")
    && str_contains($source['home'], 'ChecadorEmployeeRemoteAttendanceService())->homeCard($userId)')
    && str_contains($source['home'], "'modulousuario' => \$modules"),
    'limited Home contains only the canonical Mi asistencia card when eligibility is confirmed');

$linkStart = strpos($source['js'], "document.getElementById('remote-link-account')?.addEventListener('click'");
$scheduleStart = strpos($source['js'], "document.getElementById('remote-schedule-save')?.addEventListener('click'");
$linkBody = $linkStart === false || $scheduleStart === false ? '' : substr($source['js'], $linkStart, $scheduleStart - $linkStart);
$assert(str_contains($source['view'], 'Vincular cuenta existente') && str_contains($source['view'], 'Crear cuenta Portal3')
    && str_contains($linkBody, "post('cuenta-limitada'") && str_contains($linkBody, "post('vincular'")
    && str_contains($linkBody, 'password_confirmation: passwordConfirmation')
    && str_contains($linkBody, 'clearLimitedAccountCredentials()')
    && !str_contains($linkBody, 'remote-account-limited-blocker'),
    'the approved modal selects existing-link or limited-create and clears password fields after the link response');
$assert(str_contains($source['routes'], "'ChecadorRemoteAttendanceController', 'createLimitedAccount'")
    && str_contains($source['controller'], 'self::requireCsrf($payload)')
    && str_contains($source['remote'], 'createLimitedAccountFromRemoteScreen('),
    'creation has an authenticated CSRF route and reuses the REMOTE-03 identity service');

$migration = $source['migration'];
$assert(str_contains($migration, "DEFAULT 'STANDARD'") && str_contains($migration, "'ATTENDANCE_LIMITED'")
    && str_contains($migration, 'op_rh_v2_portal_limited_account_audit')
    && str_contains($migration, 'trg_remote03_limited_user_profile_before_update')
    && str_contains($migration, 'trg_remote03_limited_audit_before_delete')
    && str_contains($migration, 'portal_access_profile` = \'ATTENDANCE_LIMITED\''),
    'the additive migration keeps a durable profile marker, immutable audit, and blocks profile escalation by update');
$assert(str_contains($source['credentials'], "\$lockName = 'portal3:user:write'")
    && str_contains($source['credentials'], 'GET_LOCK') && str_contains($source['credentials'], 'RELEASE_LOCK')
    && str_contains($source['credentials'], 'self::isDuplicate')
    && str_contains($source['model'], "'portal_access_profile'")
    && str_contains($source['passwords'], 'PASSWORD_ARGON2ID'),
    'username writers serialize under one collation-safe lock and account secrets use the institutional Argon2id hasher');
$assert(!preg_match('/TelegramService::|getChatId\s*\(|Guzzle|Http::|raw_mark|marcacion_raw/i', $createBody . $source['js'])
    && str_contains($source['addendum'], 'El API sigue siendo el único escritor canónico'),
    'the feature does not alter Telegram transport or write attendance marks from Portal3');

printf("REMOTE_SIMPLIFY03_RESULT=%d PASS / %d FAIL\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);
