<?php

declare(strict_types=1);

use App\Core\Logger;
use App\Core\PasswordService;
use App\Core\RateLimiter;
use App\Core\Session;
use App\Core\TwoFactorAuth;
use App\Core\TwoFactorService;
use App\Models\Usuario;
use App\Repositories\EstacionRepository;
use App\Repositories\UsuarioRepository;
use App\Services\AssistedRecoveryService;
use App\Services\AuthenticationService;
use App\Services\EmailService;
use App\Services\TelegramService;
use App\Services\TokenService;
use App\Services\SessionService;
use App\Services\TwoFactorRecoveryService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Monolog\Handler\NullHandler;
use Monolog\Logger as MonoLogger;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support/portal3_autoload.php';

$mariaDb = ($argv[1] ?? '') === '--mariadb';
if ($mariaDb) {
    Dotenv\Dotenv::createImmutable(dirname(__DIR__))->load();
    if (($_ENV['DB_CONNECTION'] ?? '') !== 'mysql' || !in_array($_ENV['DB_HOST'] ?? '', ['localhost', '127.0.0.1', '::1'], true)) {
        throw new RuntimeException('La prueba MariaDB requiere el servidor local.');
    }
    App\Core\Database::initialize();
} else {
    $database = new Capsule();
    $database->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
    $database->setAsGlobal();
    $database->bootEloquent();
}

$_ENV['APP_ENV'] = 'local';
$_ENV['JWT_SECRET'] = bin2hex(random_bytes(32));
$_ENV['TOTP_ENCRYPTION_KEY'] = base64_encode(random_bytes(32));
$_ENV['PASSWORD_HASH_PILOT_USER_IDS'] = '';
(new ReflectionProperty(Logger::class, 'logger'))->setValue(null, new MonoLogger('totp-test', [new NullHandler()]));

$db = Capsule::connection();
$pdo = $db->getPdo();
if ($mariaDb && !str_contains((string) $pdo->query('SELECT VERSION()')->fetchColumn(), 'MariaDB')) {
    throw new RuntimeException('Se requiere MariaDB local para probar la migración.');
}

$id = $mariaDb ? 'INT NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY';
$pdo->exec("CREATE TEMPORARY TABLE tb_usuarios (
    id $id, usuario VARCHAR(64), nombre VARCHAR(80), id_puesto INT, id_gas INT DEFAULT 1,
    estatus INT NOT NULL DEFAULT 0, email VARCHAR(100), recovery_email_binding CHAR(96), telefono VARCHAR(20),
    password VARCHAR(20) NOT NULL, password_hash VARCHAR(255)
)");

if ($mariaDb) {
    foreach (['tb_usuarios_recuperacion_asistida.sql', 'tb_usuarios_totp.sql', 'tb_usuarios_totp.sql'] as $migration) {
        $sql = file_get_contents(__DIR__ . '/../database/migrations/' . $migration);
        $sql = str_replace('CREATE TABLE IF NOT EXISTS ', 'CREATE TEMPORARY TABLE IF NOT EXISTS ', $sql);
        foreach (explode(';', trim($sql, "\r\n; ")) as $statement) {
            $pdo->exec($statement);
        }
    }
} else {
    foreach ([
        'auth_version INT NOT NULL DEFAULT 0', 'two_factor_enabled INT NOT NULL DEFAULT 0',
        'two_factor_secret TEXT', 'two_factor_backup_codes TEXT', 'two_factor_last_step BIGINT',
    ] as $column) {
        $pdo->exec("ALTER TABLE tb_usuarios ADD COLUMN $column");
    }
    $pdo->exec("CREATE TABLE usuarios_recuperacion_asistida (
        id $id, usuario_id INT, solicitado_por INT, aprobado_por INT, auth_version INT,
        estado TEXT, codigo_digest TEXT UNIQUE, vence_utc BIGINT
    )");
    $pdo->exec("CREATE TABLE usuarios_recuperacion_auditoria (
        id $id, solicitud_id INT, usuario_id INT, administrador_id INT, evento TEXT, creado_utc BIGINT
    )");
}

foreach ([
    'tb_estaciones' => 'id INT, nombre VARCHAR(64)',
    'tb_puestos' => 'id INT',
    'tb_multiestacion_puesto' => 'id_puesto INT, activo INT',
    'tb_multiestacion_usuario' => 'id_usuario INT, activo INT',
    'modulos' => 'id INT',
    'modulos_dpto_operativo' => 'id INT, clave VARCHAR(64), activo INT',
    'modulos_sub_dpto_operativo' => 'id INT, id_modulo INT, activo INT',
    'modulos_usuarios_do' => 'id_modulo INT, id_usuario INT',
    'modulos_puestos_do' => 'id_modulo INT, id_puesto INT',
    'modulos_sub_usuarios_do' => 'id_sub_modulo INT, id_usuario INT',
    'op_token_telegram' => 'id INT PRIMARY KEY, id_usuario INT, chat_id BIGINT, token VARCHAR(40), estatus INT',
] as $table => $columns) {
    $pdo->exec("CREATE TEMPORARY TABLE $table ($columns)");
}

$checks = 0;
$check = static function (bool $condition, string $label) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($label);
    }
    $checks++;
};
$rejects = static function (callable $operation): bool {
    try {
        $operation();
        return false;
    } catch (DomainException) {
        return true;
    }
};

// RFC 6238 Appendix B, SHA-1. Portal3 uses the six least significant digits.
$standardSecret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
foreach ([59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924', 2000000000 => '279037', 20000000000 => '353130'] as $time => $code) {
    $check(TwoFactorAuth::getCode($standardSecret, $time) === $code, "Vector TOTP en $time");
}
$check(TwoFactorAuth::matchingStep($standardSecret, '287082', 60) === 1, 'Acepta el intervalo anterior');
$check(TwoFactorAuth::matchingStep($standardSecret, '287082', 90) === null, 'Rechaza intervalos anteriores a la ventana');
$check(TwoFactorAuth::matchingStep('CLAVE INVÁLIDA', '287082', 59) === null, 'Un secreto inválido falla de forma segura');
$check(TwoFactorAuth::matchingStep($standardSecret, '28708200', 59) === null, 'TOTP exige seis dígitos');

$secret = TwoFactorAuth::generateSecret();
$encrypted = TwoFactorAuth::seal($secret);
$check($encrypted !== $secret && TwoFactorAuth::getCode($encrypted, 59) === TwoFactorAuth::getCode($secret, 59), 'El secreto se cifra y se puede verificar');
$check(TwoFactorAuth::setupKey($encrypted) === $secret, 'La clave manual coincide con el secreto configurado');
$qr = TwoFactorAuth::getQrCodeUrl($encrypted, 'Portal3 Local', 'fixture (A1B2C3)');
parse_str((string) parse_url($qr, PHP_URL_QUERY), $qrParameters);
$check($qrParameters['secret'] === $secret && $qrParameters['issuer'] === 'Portal3 Local', 'La clave manual y el QR usan el mismo secreto Base32');
$check(str_starts_with(TwoFactorAuth::getQrCodeUrl($secret, 'Portal3', 'fixture@example.test'), 'otpauth://totp/Portal3:fixture%40example.test?'), 'La URI sirve para aplicaciones de autenticación');
if (class_exists(XMLWriter::class)) {
    $check(str_contains(TwoFactorAuth::getQrCodeImage($secret, 'Portal3', 'fixture'), '<svg'), 'Genera el QR en el servidor');
}

$legacy = 'Fixture-Legacy#26';
$new = 'Fixture-Recovery_26!';
foreach ([[1, 25], [2, 6]] as [$userId, $position]) {
    $db->table('tb_usuarios')->insert([
        'id' => $userId, 'usuario' => "fixture_$userId", 'nombre' => "Cuenta sintética $userId",
        'id_puesto' => $position, 'password' => $legacy,
    ]);
}

session_start(['save_path' => sys_get_temp_dir()]);
$repository = new UsuarioRepository();
$tokens = new TokenService($repository);
$auth = new AuthenticationService($repository, new EstacionRepository(), $tokens);
$recovery = new AssistedRecoveryService();
$limiterDirectory = sys_get_temp_dir() . '/portal3-2fa-login-' . bin2hex(random_bytes(8));
RateLimiter::useStorageDirectoryForTesting($limiterDirectory);
$limiterTime = time();
RateLimiter::useTimeForTesting($limiterTime);
$check($auth->login('fixture_2', $legacy, null)->type === 'success', 'Una cuenta sin 2FA entra con su contraseña');
$beforeActivation = $_COOKIE['token'];
$setupCode = TwoFactorAuth::getCode($secret);
$check($rejects(fn () => TwoFactorService::activate(2, 1, $encrypted, $setupCode)), 'Activar exige la versión de credenciales confirmada al preparar');
$check($rejects(fn () => TwoFactorService::activate(2, 0, $encrypted, 'invalido')), 'Activar exige un TOTP válido');
$backup = TwoFactorService::activate(2, 0, $encrypted, TwoFactorAuth::getCode($secret));
$user = Usuario::findOrFail(2);
$check(count($backup) === 10 && count(array_unique($backup)) === 10 && $user->hasTwoFactorEnabled(), 'Activa 2FA y devuelve códigos de respaldo únicos');
$check($user->two_factor_secret === $encrypted && !str_contains(json_encode($user->two_factor_backup_codes), $backup[0]), 'La base guarda el secreto cifrado y códigos de respaldo en hash');
$check($user->password === $legacy && (int) $user->auth_version === 1, 'Activar preserva password e invalida tokens previos');
$_COOKIE['token'] = $beforeActivation;
$check($tokens->validateAccessToken() === null, 'La sesión previa a la activación pierde acceso');
$check($auth->verifyPendingTwoFactor($backup[0])->type === 'two_factor_expired', 'La ruta de verificación exige una contraseña confirmada');
$check($auth->login('fixture_2', $legacy, null)->type === 'two_factor_required', 'Login exige segundo factor');
$check((new TwoFactorRecoveryService())->progress($auth->twoFactorRecoveryContext())['respaldo'],
    'El inicio de sesión ofrece respaldo cuando hay códigos válidos sin usar');
$check($auth->hasPendingTwoFactor() && !str_contains(serialize(Session::get('login_two_factor_pending')), $legacy), 'El desafío se guarda sin la contraseña');
$check($_COOKIE['token'] === $beforeActivation, 'El primer paso no emite un token nuevo');
$check($auth->login('fixture_2', $legacy, 'invalido')->type === 'two_factor_invalid', 'Login rechaza el código incorrecto');
$auth->login('fixture_2', $legacy);
$check($auth->verifyPendingTwoFactor('invalido')->type === 'two_factor_invalid', 'La pantalla permite reintentar un código incorrecto');
$check($auth->verifyPendingTwoFactor($backup[0])->type === 'success' && !$auth->hasPendingTwoFactor(), 'Un respaldo inicia sesión y termina el desafío');
$check($auth->verifyPendingTwoFactor($backup[0])->type === 'two_factor_expired', 'El desafío completado no puede volver a usarse');
$oldAccess = $_COOKIE['token'];
$oldRefresh = $_COOKIE['refresh_token'];
$check($auth->login('fixture_2', $legacy, $backup[0])->type === 'two_factor_invalid', 'Un respaldo consumido se rechaza');

$auth->login('fixture_2', $legacy);
$expired = Session::get('login_two_factor_pending');
$expired['expires'] = time() - 1;
Session::set('login_two_factor_pending', $expired);
$check(!$auth->hasPendingTwoFactor() && $auth->verifyPendingTwoFactor($backup[2])->type === 'two_factor_expired', 'Un reto vencido exige volver al inicio');
$auth->login('fixture_2', $legacy);
for ($attempt = 1; $attempt < 5; $attempt++) {
    $check($auth->verifyPendingTwoFactor('invalido')->type === 'two_factor_invalid', 'Un código incorrecto consume un intento');
}
$check($auth->verifyPendingTwoFactor('invalido')->status === 429 && !$auth->hasPendingTwoFactor(), 'El quinto código inválido cierra el reto');
$auth->login('fixture_2', $legacy);
$blocked = $auth->verifyPendingTwoFactor($backup[2]);
$check($blocked->status === 429 && $blocked->data['retry_after'] === 300,
    'Abrir un reto nuevo conserva la cuota de segundo factor hasta completar la espera');
RateLimiter::useTimeForTesting($limiterTime += 300);

$auth->login('fixture_2', $legacy);
$db->table('tb_usuarios')->where('id', 2)->update(['password_hash' => PasswordService::hash($legacy)]);
$check($auth->verifyPendingTwoFactor($backup[2])->type === 'two_factor_expired', 'Cambiar el hash invalida un reto pendiente');
$db->table('tb_usuarios')->where('id', 2)->update(['password_hash' => null]);

$recoveryCode = $recovery->request(1, 2)['codigo'];
$check($recovery->redeem($recoveryCode, $new), 'La recuperación asistida funciona para una cuenta con 2FA');
$user->refresh();
$check($user->hasTwoFactorEnabled() && $user->two_factor_secret === $encrypted && $user->password === $legacy, 'El canje conserva el segundo factor y password');
$_COOKIE['token'] = $oldAccess;
$_COOKIE['refresh_token'] = $oldRefresh;
$check($tokens->validateAccessToken() === null && $tokens->refresh() === null, 'El canje invalida el acceso y la renovación de la sesión anterior');
$check($auth->login('fixture_2', $legacy, null)->type === 'error', 'La contraseña anterior deja de funcionar');
$check($auth->login('fixture_2', $new, null)->type === 'two_factor_required', 'La contraseña nueva mantiene el desafío 2FA');
$nextCode = TwoFactorAuth::getCode($secret, time() + 30);
$check($auth->verifyPendingTwoFactor($nextCode)->type === 'success', 'La contraseña nueva y el TOTP real permiten entrar desde la pantalla dedicada');
$check($auth->login('fixture_2', $new, $nextCode)->type === 'two_factor_invalid', 'El TOTP consumido se rechaza');
$check($rejects(fn () => TwoFactorService::deactivate(2, $legacy, $backup[1])), 'Desactivar exige la contraseña nueva');
$check($rejects(fn () => TwoFactorService::deactivate(2, $new, $backup[0])), 'Desactivar rechaza un respaldo usado');
TwoFactorService::deactivate(2, $new, $backup[1]);
$check(!Usuario::findOrFail(2)->hasTwoFactorEnabled() && Usuario::findOrFail(2)->two_factor_secret === null, 'Desactiva con contraseña y respaldo vigente');
$check($auth->login('fixture_2', $new, null)->type === 'success', 'La cuenta vuelve a autenticarse solo con la contraseña tras desactivar');

$address = 'persona-sintetica@example.test';
$nonce = str_repeat('a', 32);
foreach ([3 => 6, 4 => 6, 5 => 25, 6 => 13] as $userId => $position) {
    $db->table('tb_usuarios')->insert([
        'id' => $userId, 'usuario' => "fixture_$userId", 'nombre' => 'Cuenta de recuperación', 'id_puesto' => $position,
        'password' => $legacy, 'two_factor_enabled' => 1, 'two_factor_secret' => $encrypted,
        'email' => $address,
        'recovery_email_binding' => $userId === 4 ? null : $nonce . hash('sha256', $nonce . ':' . $address),
    ]);
}
$db->table('op_token_telegram')->insert(['id' => 1, 'id_usuario' => 4, 'chat_id' => 81001, 'token' => 'telegram-fixture', 'estatus' => 1]);
$db->table('op_token_telegram')->insert(['id' => 2, 'id_usuario' => 5, 'chat_id' => 81002, 'token' => 'telegram-admin-fixture', 'estatus' => 1]);
$mailer = new class extends EmailService {
    public array $send = [];
    public function __construct() {}
    public function sendHtml(string $to, string $subject, string $bodyHtml, string $altBody = '', bool $verifyTls = false): bool
    {
        preg_match('/\b[0-9]{6}\b/', $altBody, $matches);
        $this->send = ['to' => $to, 'code' => $matches[0] ?? '', 'tls' => $verifyTls, 'html' => $bodyHtml, 'texto' => $altBody];
        return true;
    }
};
$telegram = new class extends TelegramService {
    public array $send = [];
    public function __construct() {}
    public function sendMessage(int $chatId, string $mensaje, string $parseMode = 'HTML'): bool
    {
        preg_match('/\b[0-9]{6}\b/', $mensaje, $matches);
        $this->send = ['chat' => $chatId, 'code' => $matches[0] ?? '', 'mensaje' => $mensaje, 'formato' => $parseMode];
        return true;
    }
};

$factorRecovery = new TwoFactorRecoveryService();
$check($auth->verifyPendingChannel($factorRecovery, '000000')->type === 'two_factor_expired', 'Sin contraseña confirmada no se puede validar un canal');

$auth->login('fixture_3', $legacy);
$context = $auth->twoFactorRecoveryContext();
$verification = $factorRecovery->progress($context);
$methods = $verification['canales'];
$check(count($methods) === 2 && $methods[0]['id'] === 'correo' && $methods[0]['disponible']
    && $methods[0]['label'] === 'Correo Verificado' && !$methods[1]['disponible'] && !$verification['respaldo'],
    'El inicio de sesión identifica el correo verificado sin dirección y distingue los métodos no disponibles');
$check($rejects(fn () => $factorRecovery->sendCode($context, 'telegram', $mailer, $telegram)), 'No envía a canales sin verificar');
$factorRecovery->sendCode($context, 'correo', $mailer, $telegram);
$check($mailer->send['to'] === $address && $mailer->send['tls'] && strlen($mailer->send['code']) === 6, 'Envía por correo verificado mediante SMTP protegido');
$check(str_contains($mailer->send['html'], '<h2>🔐 Verifica tu inicio de sesión en Portal3</h2>')
    && str_contains($mailer->send['html'], $mailer->send['code'] . '</code>')
    && str_contains($mailer->send['texto'], "🔑 Código de verificación\n" . $mailer->send['code']), 'El correo explica el inicio de sesión y destaca el código');
$check($rejects(fn () => $factorRecovery->sendCode($context, 'correo', $mailer, $telegram)), 'Bloquea el reenvío inmediato');
$wrong = $mailer->send['code'] === '000000' ? '999999' : '000000';
$check($rejects(fn () => $auth->verifyPendingChannel($factorRecovery, $wrong)), 'Un código incorrecto no abre la sesión');
$check($auth->verifyPendingChannel($factorRecovery, $mailer->send['code'])->type === 'success'
    && (int) $tokens->validateAccessToken()->sub === 3, 'El código correcto concede acceso normal sin QR');
$check($auth->verifyPendingChannel($factorRecovery, $mailer->send['code'])->type === 'two_factor_expired', 'El código de acceso es de un solo uso');
$check(Usuario::findOrFail(3)->two_factor_secret === $encrypted && (int) Usuario::findOrFail(3)->auth_version === 0,
    'Entrar por correo conserva el autenticador y la versión de la cuenta');
$check(SessionService::usedAlternativeTwoFactor(), 'La sesión recuerda que se abrió por un canal alternativo');
$revocation = $factorRecovery->revocationContext(Usuario::findOrFail(3), Session::get('two_factor_verification'));
$methods = array_column($factorRecovery->revocationMethods($revocation), null, 'id');
$emailMethod = $methods['correo'];
$check(array_keys($methods) === ['respaldo', 'correo', 'telegram'], 'Perfil muestra primero respaldo, luego correo y después Telegram');
$check($emailMethod['disponible'] && $emailMethod['label'] === 'Correo verificado',
    'Perfil ofrece Correo verificado sin exponer la dirección en el selector');
$check($rejects(fn () => $factorRecovery->sendCode($revocation, 'correo', $mailer, password: $new))
    && $rejects(fn () => $factorRecovery->sendCode($revocation, 'correo', $mailer)),
    'Perfil exige la contraseña actual antes de enviar un código');
$check($rejects(fn () => $factorRecovery->sendCode($revocation, 'correo', $mailer, password: $legacy)),
    'Pasar del inicio de sesión a Perfil no reinicia la espera de envío');
RateLimiter::useTimeForTesting($limiterTime += 60);
$factorRecovery->sendCode($revocation, 'correo', $mailer, password: $legacy);
$check(str_contains($mailer->send['texto'], 'para revocar tu autenticador'), 'El correo identifica el código nuevo como confirmación de revocación');
$updated = $factorRecovery->revokeAuthenticator($revocation, 'correo', $legacy, $mailer->send['code']);
$check(!$updated->hasAuthenticator() && !$updated->hasTwoFactorEnabled()
    && $updated->recovery_email_binding === $context['user']->recovery_email_binding,
    'La cuenta puede desactivar 2FA por el correo usado al entrar y conserva el correo verificado');

$auth->login('fixture_4', $legacy);
$context = $auth->twoFactorRecoveryContext();
$methods = $factorRecovery->progress($context)['canales'];
$check(!$methods[0]['disponible'] && $methods[1]['disponible'], 'La cuenta con correo sin verificar puede usar su Telegram vinculado');
$factorRecovery->sendCode($context, 'telegram', $mailer, $telegram);
$check($telegram->send['chat'] === 81001 && strlen($telegram->send['code']) === 6, 'Envía al chat verificado del titular');
$check($telegram->send['formato'] === 'HTML' && str_contains($telegram->send['mensaje'], '🔑 <b>Código de verificación</b>')
    && str_contains($telegram->send['mensaje'], '<code>' . $telegram->send['code'] . '</code>')
    && str_contains($telegram->send['mensaje'], '⏳'), 'Telegram muestra el código monoespaciado y el vencimiento');
$db->table('op_token_telegram')->where('id', 1)->update(['estatus' => 0]);
$check($rejects(fn () => $auth->verifyPendingChannel($factorRecovery, $telegram->send['code'])), 'Desvincular Telegram invalida un código enviado');
$db->table('op_token_telegram')->where('id', 1)->update(['estatus' => 1]);
$auth->login('fixture_4', $legacy);
RateLimiter::useTimeForTesting($limiterTime += 60);
$factorRecovery->sendCode($auth->twoFactorRecoveryContext(), 'telegram', $mailer, $telegram);
$check($auth->verifyPendingChannel($factorRecovery, $telegram->send['code'])->type === 'success'
    && Usuario::findOrFail(4)->two_factor_secret === $encrypted, 'Telegram permite entrar con el autenticador original intacto');
$db->table('tb_usuarios')->where('id', 4)->update(['recovery_email_binding' => $nonce . hash('sha256', $nonce . ':' . $address)]);
$revocation = $factorRecovery->revocationContext(Usuario::findOrFail(4), Session::get('two_factor_verification'));
$methods = array_column($factorRecovery->revocationMethods($revocation), null, 'id');
$check(!$methods['respaldo']['disponible'] && !$methods['correo']['disponible'] && $methods['telegram']['disponible']
    && str_contains($methods['correo']['detalle'], 'Vuelve a iniciar sesión')
    && $rejects(fn () => $factorRecovery->sendCode($revocation, 'correo', $mailer, password: $legacy)),
    'Un contacto verificado después de iniciar sesión no confirma la revocación en esa sesión');

$adminBackups = TwoFactorAuth::generateBackupCodes();
Usuario::findOrFail(5)->setTwoFactorConfiguration($encrypted, $adminBackups);
foreach (['correo', 'telegram'] as $channel) {
    $check($auth->login('fixture_5', $legacy)->type === 'two_factor_required', 'El puesto 25 debe confirmar contraseña y segundo factor');
    $context = $auth->twoFactorRecoveryContext();
    $check(array_column($factorRecovery->progress($context)['canales'], 'disponible') === [true, true], 'El puesto 25 ve ambos medios');
    $factorRecovery->sendCode($context, $channel, $mailer, $telegram);
    $code = $channel === 'correo' ? $mailer->send['code'] : $telegram->send['code'];
    $check($auth->verifyPendingChannel($factorRecovery, $code)->type === 'success' && (int) $tokens->validateAccessToken()->sub === 5,
        'El puesto 25 puede entrar por ambos canales sin QR');
    $admin = Usuario::findOrFail(5);
    $check($admin->two_factor_secret === $encrypted && (int) $admin->auth_version === 1, 'El acceso alternativo no modifica el autenticador del puesto 25');
    $revocation = $factorRecovery->revocationContext($admin, Session::get('two_factor_verification'));
    $methods = array_column($factorRecovery->revocationMethods($revocation), null, 'id');
    $check(array_column($methods, 'disponible') === [true, true, true],
        'Perfil permite elegir ambos canales verificados y respaldo con cualquier método de inicio de sesión');
    RateLimiter::useTimeForTesting($limiterTime += 60);
}
$oldAccess = $_COOKIE['token'];
$check($rejects(fn () => $factorRecovery->revokeAuthenticator($revocation, 'telegram', $legacy, $code)),
    'Un código del inicio de sesión no confirma la revocación');
$factorRecovery->sendCode($revocation, 'telegram', $mailer, $telegram, password: $legacy);
$check(str_contains($telegram->send['mensaje'], 'para revocar tu autenticador'), 'Telegram envía un código para revocar tras verificar la contraseña');
$check($rejects(fn () => $factorRecovery->revokeAuthenticator($revocation, 'telegram', $new, $telegram->send['code'])),
    'Revocar requiere la contraseña actual');
$admin = $factorRecovery->revokeAuthenticator($revocation, 'telegram', $legacy, $telegram->send['code']);
$check(!$admin->hasTwoFactorEnabled() && !$admin->two_factor_enabled && $admin->two_factor_secret === null
    && $admin->two_factor_backup_codes === null && (int) $admin->auth_version === 2,
    'Revocar desactiva 2FA, elimina el secreto y todos los respaldos e incrementa la versión de sesión');
$check($db->table('op_token_telegram')->where('id_usuario', 5)->where('estatus', 1)->exists(),
    'Desactivar 2FA conserva el vínculo de Telegram');
$_COOKIE['token'] = $oldAccess;
$check($tokens->validateAccessToken() === null, 'La revocación invalida los accesos anteriores');
$check($auth->login('fixture_5', $legacy)->type === 'success' && !$auth->hasPendingTwoFactor(),
    'La cuenta del puesto 25 entra solo con su contraseña después de desactivar 2FA');
$check($auth->verifyPendingTwoFactor($adminBackups[0]['code'])->type === 'two_factor_expired'
    && $auth->verifyPendingChannel($factorRecovery, $telegram->send['code'])->type === 'two_factor_expired',
    'Sin 2FA activa no hay desafío para respaldos ni códigos por Telegram');
$check(count(TwoFactorService::activate(5, 2, $encrypted, TwoFactorAuth::getCode($secret))) === 10
    && Usuario::findOrFail(5)->hasAuthenticator(), 'Perfil puede configurar un autenticador después de revocarlo');

$backupFixture = array_slice(TwoFactorAuth::generateBackupCodes(), 0, 2);
Usuario::findOrFail(3)->setTwoFactorConfiguration($encrypted, $backupFixture);
$db->table('tb_usuarios')->where('id', 3)->update(['recovery_email_binding' => null]);
$auth->login('fixture_3', $legacy);
$auth->verifyPendingTwoFactor($backupFixture[0]['code']);
$revocation = $factorRecovery->revocationContext(Usuario::findOrFail(3), Session::get('two_factor_verification'));
foreach ([
    [$backupFixture[0]['code'], 'Este código de respaldo ya se usó. Ingresa uno que aún tengas disponible.'],
    ['0000-0000', 'Este código no coincide con tus códigos de respaldo vigentes.'],
] as [$code, $expectedMessage]) {
    $message = null;
    try {
        $factorRecovery->revokeAuthenticator($revocation, 'respaldo', $legacy, $code);
    } catch (DomainException $error) {
        $message = $error->getMessage();
    }
    $check($message === $expectedMessage && Usuario::findOrFail(3)->hasTwoFactorEnabled(),
        'Perfil distingue un respaldo utilizado al entrar de uno que no coincide y conserva la verificación activa');
}
$unusedCode = strtolower(str_replace('-', '', $backupFixture[1]['code']));
$updated = $factorRecovery->revokeAuthenticator($revocation, 'respaldo', $legacy, $unusedCode);
$check(!$updated->hasTwoFactorEnabled() && $updated->two_factor_backup_codes === null,
    'El último respaldo permite desactivar 2FA aunque la cuenta no tenga correo ni Telegram');
$check($auth->login('fixture_3', $legacy)->type === 'success' && $auth->twoFactorRecoveryContext() === null,
    'Una cuenta que revocó con respaldo entra con la contraseña sin un desafío pendiente');
$check($auth->verifyPendingChannel($factorRecovery, $mailer->send['code'])->type === 'two_factor_expired',
    'Sin 2FA activa no se acepta un código de correo previamente enviado');

$auth->login('fixture_6', $legacy);
$context = $auth->twoFactorRecoveryContext();
$check($factorRecovery->progress($context)['canales'][0]['disponible'], 'Los demás puestos privilegiados pueden usar medios verificados');
$factorRecovery->sendCode($context, 'correo', $mailer, $telegram);
$check($auth->verifyPendingChannel($factorRecovery, $mailer->send['code'])->type === 'success', 'El acceso alternativo funciona también para otros puestos privilegiados');

$auth->login('fixture_5', $legacy);
$check($auth->verifyPendingTwoFactor(TwoFactorAuth::getCode($secret, time() + 30))->type === 'success',
    'El usuario puede volver a iniciar sesión con su aplicación');
$revocation = $factorRecovery->revocationContext(Usuario::findOrFail(5), Session::get('two_factor_verification'));
$methods = array_column($factorRecovery->revocationMethods($revocation), null, 'id');
$check($methods['telegram']['disponible'] && $methods['correo']['disponible'],
    'Telegram y correo permiten revocar si la sesión se inició con el autenticador');


foreach ([7, 8, 9] as $userId) {
    $db->table('tb_usuarios')->insert([
        'id' => $userId, 'usuario' => "fixture_$userId", 'nombre' => 'Cuenta para desvincular Telegram',
        'password' => $legacy, 'two_factor_enabled' => $userId === 9 ? 0 : 1,
        'two_factor_secret' => $userId === 7 ? 'secreto-no-utilizable!' : null,
    ]);
    $db->table('op_token_telegram')->insert([
        'id' => $userId, 'id_usuario' => $userId, 'chat_id' => 81000 + $userId, 'token' => "telegram-fixture-$userId", 'estatus' => 1,
    ]);
}
$telegramOnly = Usuario::findOrFail(7);
$check($rejects(fn () => $factorRecovery->revokeTelegram($telegramOnly, $legacy)),
    'No elimina el último factor si 2FA está activa pero el secreto del autenticador quedó inutilizable');
$check($db->table('op_token_telegram')->where('id_usuario', 7)->exists(), 'El bloqueo conserva el vínculo de Telegram');
$db->table('tb_usuarios')->where('id', 7)->update([
    'email' => $address, 'recovery_email_binding' => $nonce . hash('sha256', $nonce . ':' . $address),
]);
$factorRecovery->revokeTelegram($telegramOnly, $legacy);
$check(!$db->table('op_token_telegram')->where('id_usuario', 7)->exists(), 'Puede desvincular Telegram si queda correo verificado');

$freshBackup = ['code' => 'ABCD-1234', 'hash' => password_hash('ABCD-1234', PASSWORD_BCRYPT), 'used' => false];
$verifiedAccount = Usuario::findOrFail(8)->setTwoFactorConfiguration($encrypted, [$freshBackup]);
$check($rejects(fn () => $factorRecovery->revokeTelegram($verifiedAccount, $new)),
    'Un autenticador activo no reemplaza la contraseña actual');
$factorRecovery->revokeTelegram($verifiedAccount, $legacy);
$check(!$db->table('op_token_telegram')->where('id_usuario', 8)->exists()
    && Usuario::findOrFail(8)->hasAuthenticator()
    && !Usuario::findOrFail(8)->two_factor_backup_codes[0]['used'],
    'La contraseña basta para desvincular cuando queda el autenticador y los respaldos no se consumen');

$notificationsOnly = Usuario::findOrFail(9);
$check($rejects(fn () => $factorRecovery->revokeTelegram($notificationsOnly, $new))
    && $db->table('op_token_telegram')->where('id_usuario', 9)->exists(),
    'Con 2FA inactiva, una contraseña incorrecta conserva el vínculo de notificaciones');
$factorRecovery->revokeTelegram($notificationsOnly, $legacy);
$check(!$db->table('op_token_telegram')->where('id_usuario', 9)->exists(), 'Una cuenta sin 2FA puede desvincular con la contraseña actual');

$check($auth->login('fixture_4', $legacy)->type === 'two_factor_required' && $auth->hasPendingTwoFactor(),
    'Se puede abrir un reto mientras la verificación está activa');
$db->table('tb_usuarios')->where('id', 4)->update([
    'two_factor_enabled' => 1, 'two_factor_secret' => null, 'two_factor_last_step' => null,
    'two_factor_backup_codes' => json_encode([['hash' => $freshBackup['hash'], 'used' => false]]),
]);
$oldRevocation = Usuario::findOrFail(4);
$check($auth->twoFactorRecoveryContext() === null && !$auth->hasPendingTwoFactor(),
    'Al volver a abrir la pantalla se cancela un reto que seguía en sesión después de revocar');
$check(!$oldRevocation->hasTwoFactorEnabled() && $auth->login('fixture_4', $legacy)->type === 'success'
    && !$auth->hasPendingTwoFactor(), 'Una revocación anterior sin secreto se reconoce como inactiva aunque conserve el indicador antiguo');
$oldContext = ['user' => $oldRevocation, 'id' => 'legacy-revocation', 'expires' => time() + 300];
$oldProgress = $factorRecovery->progress($oldContext);
$check(!$oldProgress['respaldo'] && !in_array(true, array_column($oldProgress['canales'], 'disponible'), true)
    && $rejects(fn () => $factorRecovery->sendCode($oldContext, 'telegram', $mailer, $telegram))
    && $rejects(fn () => $factorRecovery->sendCode($oldContext, 'correo', $mailer, $telegram)),
    'Una revocación anterior ya no ofrece respaldos ni envía códigos de acceso por los contactos registrados');

session_destroy();
RateLimiter::useStorageDirectoryForTesting(null);
RateLimiter::useTimeForTesting(null);
foreach (glob($limiterDirectory . '/*.json') ?: [] as $counter) {
    unlink($counter);
}
rmdir($limiterDirectory);
echo 'OK: ' . $checks . ' comprobaciones de 2FA y recuperación ('
    . ($mariaDb ? 'MariaDB temporal, migración 2FA ejecutada dos veces' : 'SQLite en memoria') . ").\n";
