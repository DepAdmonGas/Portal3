<?php

declare(strict_types=1);

use App\Core\JWTService;
use App\Core\Logger;
use App\Core\PasswordService;
use App\Core\RateLimiter;
use App\Models\Usuario;
use App\Repositories\UsuarioRepository;
use App\Services\AssistedRecoveryService;
use App\Services\EmailService;
use App\Services\RecoveryEmailService;
use App\Services\TelegramService;
use App\Services\TokenService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Monolog\Handler\NullHandler;
use Monolog\Logger as MonoLogger;
use PHPMailer\PHPMailer\PHPMailer;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support/portal3_autoload.php';

$mariaDb = ($argv[1] ?? '') === '--mariadb';
if ($mariaDb) {
    Dotenv\Dotenv::createImmutable(dirname(__DIR__))->load();
    if (
        ($_ENV['DB_CONNECTION'] ?? '') !== 'mysql'
        || !in_array($_ENV['DB_HOST'] ?? '', ['localhost', '127.0.0.1', '::1'], true)
    ) {
        throw new RuntimeException('MariaDB debe estar en loopback para esta prueba.');
    }
    App\Core\Database::initialize();
} else {
    $database = new Capsule();
    $database->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
    $database->setAsGlobal();
    $database->bootEloquent();
}

$_ENV['PASSWORD_RECOVERY_PRIVILEGED_POSITION_IDS'] = '';
$_ENV['PASSWORD_HASH_PILOT_USER_IDS'] = '';
$_ENV['JWT_SECRET'] = bin2hex(random_bytes(32));
$_ENV['APP_ENV'] = 'local';
$_ENV['APP_URL'] = 'http://portal.test:8080';
$_ENV['SMTP_FROM_EMAIL'] = 'fixture@example.test';
(new ReflectionProperty(Logger::class, 'logger'))
    ->setValue(null, new MonoLogger('assisted-recovery-test', [new NullHandler()]));

$db = Capsule::connection();
$pdo = $db->getPdo();
if ($mariaDb && !str_contains((string) $pdo->query('SELECT VERSION()')->fetchColumn(), 'MariaDB')) {
    throw new RuntimeException('El modo --mariadb requiere MariaDB local.');
}

$id = $mariaDb ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY';
$pdo->exec("CREATE TEMPORARY TABLE tb_usuarios (
    id $id, nombre VARCHAR(80), usuario VARCHAR(80), id_puesto INT, estatus INT NOT NULL DEFAULT 0,
    email VARCHAR(100) NULL, telefono VARCHAR(20) NULL,
    password VARCHAR(20) NOT NULL, password_hash VARCHAR(255) NULL,
    two_factor_enabled INT NOT NULL DEFAULT 0, two_factor_secret VARCHAR(255) NULL
)");
$pdo->exec("CREATE TEMPORARY TABLE op_token_telegram (id $id, id_usuario INT, chat_id BIGINT, estatus INT, token VARCHAR(40))");

if ($mariaDb) {
    $sql = file_get_contents(__DIR__ . '/../database/migrations/tb_usuarios_recuperacion_asistida.sql');
    // Shadow the application tables only for this connection. Never write to permanent tables.
    $sql = str_replace('CREATE TABLE IF NOT EXISTS ', 'CREATE TEMPORARY TABLE IF NOT EXISTS ', $sql);
    foreach (explode(';', trim($sql, "\r\n; ")) as $statement) {
        $pdo->exec($statement);
    }
    foreach (explode(';', trim($sql, "\r\n; ")) as $statement) {
        $pdo->exec($statement);
    }
} else {
    $pdo->exec('ALTER TABLE tb_usuarios ADD COLUMN auth_version INT NOT NULL DEFAULT 0');
    $pdo->exec("CREATE TEMPORARY TABLE usuarios_recuperacion_asistida (
        id $id, usuario_id INT, solicitado_por INT, aprobado_por INT, auth_version INT,
        estado VARCHAR(16), codigo_digest CHAR(64) UNIQUE, vence_utc BIGINT
    )");
    $pdo->exec("CREATE TEMPORARY TABLE usuarios_recuperacion_auditoria (
        id $id, solicitud_id INT, usuario_id INT, administrador_id INT, evento VARCHAR(24), creado_utc BIGINT
    )");
}

$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$denied = static function (callable $operation, ?string $reason = null): bool {
    try {
        $operation();
        return false;
    } catch (DomainException $exception) {
        return $reason === null || str_contains($exception->getMessage(), $reason);
    }
};

$legacy = 'Legacy-Fixture#2026';
$new = 'Fixture-New#2026!';
foreach ([
    [10, 25, 0], [11, 25, 0], [12, 6, 0], [13, 25, 1], [14, 25, 0],
    [21, 6, 0], [22, 1, 0], [23, 6, 1], [24, 6, 0], [25, 6, 0],
    [26, 6, 0], [27, 6, 0], [28, 6, 0], [29, 6, 0], [30, 6, 0], [31, 1, 0],
    [32, 6, 0], [33, 6, 0], [34, 6, 0], [35, 6, 0], [36, 6, 0], [37, 6, 0], [38, 6, 0],
    [39, 6, 0], [40, 6, 0], [41, 6, 0],
] as [$userId, $position, $status]) {
    $db->table('tb_usuarios')->insert([
        'id' => $userId, 'nombre' => "Cuenta sintética $userId", 'id_puesto' => $position,
        'estatus' => $status, 'password' => $legacy,
        'email' => in_array($userId, [24, 34], true) ? "fixture-$userId@example.test" : null,
        'telefono' => match ($userId) {
            24, 32 => 'SOLTERA',
            26, 33, 37 => 'SIN REGISTRO',
            25 => '5551234567',
            34 => '+52 (55) 1234-5678',
            35 => 'ABC5551234567',
            36 => '123-456',
            default => null,
        },
        'two_factor_enabled' => $userId === 28 ? 1 : 0,
        'two_factor_secret' => $userId === 28 ? 'JBSWY3DPEHPK3PXP' : null,
    ]);
}
$db->table('op_token_telegram')->insert([
    ['id_usuario' => 26, 'chat_id' => 12345, 'estatus' => 0],
    ['id_usuario' => 33, 'chat_id' => 0, 'estatus' => 0],
    ['id_usuario' => 34, 'chat_id' => 78910, 'estatus' => 1],
]);
$service = new AssistedRecoveryService();
$requests = static fn (int $userId) => $db->table('usuarios_recuperacion_asistida')->where('usuario_id', $userId);
$audit = static fn (int $userId) => $db->table('usuarios_recuperacion_auditoria')->where('usuario_id', $userId);

foreach ([0, 12, 13] as $actor) {
    $check($denied(fn () => $service->request($actor, 21)), "Rechaza actor $actor sin autorización completa");
}
$check($denied(fn () => $service->request(10, 10)), 'Impide autorrecuperación administrativa');
$check($denied(fn () => $service->status(10, 10)), 'El estado también exige otra cuenta para recuperar');
$check($service->status(14, 21)['nombre'] === 'Cuenta sintética 21', 'Cualquier cuenta activa del puesto 25 puede consultar la recuperación');
$check($denied(fn () => $service->status(10, 23), 'La cuenta está eliminada'), 'Una cuenta eliminada no permite iniciar la recuperación');
$check($denied(fn () => $service->request(10, 23), 'La cuenta está eliminada'), 'La emisión también exige una cuenta activa');
foreach ([24, 25, 26, 34] as $userId) {
    $check($service->status(10, $userId)['nombre'] === "Cuenta sintética $userId", "La cuenta activa $userId con medios de contacto es elegible");
    $recovery = $service->request(10, $userId);
    $check($recovery['estado'] === 'emitida' && $service->redeem($recovery['codigo'], $new), "La cuenta $userId con medios de contacto puede canjear el código");
}
$check(AssistedRecoveryService::blocksAdministrativePasswordChange(Usuario::findOrFail(21)), 'Protege la contraseña de la cuenta sin contacto');

foreach ([32, 33, 35, 36] as $userId) {
    $user = Usuario::findOrFail($userId);
    $check(AssistedRecoveryService::hasNoContact($user, false), "El teléfono inválido de la cuenta $userId no se considera un medio de contacto");
    $recovery = $service->request(10, $userId);
    $check($recovery['estado'] === 'emitida' && $service->redeem($recovery['codigo'], $new), "El teléfono inválido de la cuenta $userId permite el canje");
    $check(Usuario::findOrFail($userId)->telefono === $user->telefono, "El canje conserva el teléfono original de la cuenta $userId");
}
$issuedWithoutPhone = $service->request(10, 37);
$db->table('tb_usuarios')->where('id', 37)->update(['telefono' => '5551234567']);
$check($service->redeem($issuedWithoutPhone['codigo'], $new), 'Registrar un teléfono válido después de la emisión permite completar el canje');
$issuedWhileActive = $service->request(10, 38);
$db->table('tb_usuarios')->where('id', 38)->update(['estatus' => 1]);
$check(!$service->redeem($issuedWhileActive['codigo'], $new), 'Se rechaza el canje si la cuenta se elimina después de la emisión');

$check(AssistedRecoveryService::redemptionUrl() === 'http://portal.test:8080/recuperacion-asistida', 'La URL de canje local conserva el puerto configurado');
$_ENV['APP_ENV'] = 'prod';
$check(AssistedRecoveryService::redemptionUrl() === null, 'El correo en producción requiere URL HTTPS');
$_ENV['APP_ENV'] = 'local';

// Ejecuta el código de correo real con un transporte sintético que nunca abre una conexión.
$transport = new class extends PHPMailer {
    public array $messages = [];
    public bool $canSend = true;

    public function send(): bool
    {
        $this->messages[] = [
            'to' => $this->getToAddresses()[0][0],
            'body' => $this->Body,
            'plain' => $this->AltBody,
            'tls' => $this->SMTPOptions['ssl'],
        ];

        return $this->canSend;
    }
};
$transport->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
$mailer = new EmailService();
(new ReflectionProperty(EmailService::class, 'mail'))->setValue($mailer, $transport);
$to = 'recovery-fixture@example.test';
$emailRecovery = $service->request(10, 39);
try {
    $service->sendCodeByEmail(10, 39, $emailRecovery['codigo'], "inválido\r\n", $mailer);
    $check(false, 'Debe rechazar un destinatario inválido');
} catch (InvalidArgumentException) {
    $check($transport->messages === [], 'El destinatario inválido no llega al transporte');
}
$check($denied(fn () => $service->sendCodeByEmail(12, 39, $emailRecovery['codigo'], $to, $mailer)), 'Solo el puesto 25 puede enviar correo');
$check($denied(fn () => $service->sendCodeByEmail(11, 39, $emailRecovery['codigo'], $to, $mailer)), 'El emisor original controla el código');
$check($denied(fn () => $service->sendCodeByEmail(10, 40, $emailRecovery['codigo'], $to, $mailer)), 'El código está vinculado a la cuenta seleccionada');
$check($service->sendCodeByEmail(10, 39, $emailRecovery['codigo'], $to, $mailer), 'Envía el código por correo una sola vez');
$message = $transport->messages[0];
$check($message['to'] === $to && str_contains($message['body'], $emailRecovery['codigo']), 'El correo contiene el código y usa la dirección confirmada');
$check(str_contains($message['body'], 'href="http://portal.test:8080/recuperacion-asistida"')
    && str_contains($message['plain'], 'http://portal.test:8080/recuperacion-asistida'), 'El enlace viaja separado del código en HTML y texto');
$check($message['tls']['verify_peer'] && $message['tls']['verify_peer_name']
    && !$message['tls']['allow_self_signed'], 'El transporte verifica TLS para el correo de recuperación');
$check($denied(fn () => $service->sendCodeByEmail(10, 39, $emailRecovery['codigo'], 'otro@example.test', $mailer))
    && count($transport->messages) === 1, 'Impide un segundo intento de entrega del mismo código');
$check($audit(39)->where('evento', 'correo_enviado')->where('administrador_id', 10)->exists(), 'Audita el resultado y el administrador');
$check(!str_contains(json_encode($audit(39)->get(), JSON_THROW_ON_ERROR), $emailRecovery['codigo'])
    && !str_contains(json_encode($audit(39)->get(), JSON_THROW_ON_ERROR), $to), 'La auditoría no guarda el código ni el destinatario');
$check(Usuario::findOrFail(39)->email === null, 'La dirección enviada conserva el perfil original');
$check($service->redeem($emailRecovery['codigo'], $new), 'El correo entrega el mismo código que se puede canjear');
$check($denied(fn () => $service->sendCodeByEmail(10, 39, $emailRecovery['codigo'], $to, $mailer)), 'No se puede reenviar un código consumido');
$failedMail = $service->request(10, 40);
$transport->canSend = false;
$check(!$service->sendCodeByEmail(10, 40, $failedMail['codigo'], $to, $mailer)
    && $audit(40)->where('evento', 'correo_fallido')->exists(), 'Registra un fallo de SMTP sin declarar entrega');
$check($service->redeem($failedMail['codigo'], $new), 'Un fallo de correo permite entregar el código manualmente');
$expiredMail = $service->request(10, 41);
$requests(41)->update(['vence_utc' => time()]);
$check($denied(fn () => $service->sendCodeByEmail(10, 41, $expiredMail['codigo'], $to, $mailer)), 'El envío exige un código vigente');
$transport->SMTPSecure = '';
$check(!$mailer->sendHtml($to, 'Fixture', 'Contenido sintético', verifyTls: true)
    && count($transport->messages) === 2, 'La entrega protegida rechaza SMTP sin TLS');

$credentials = new TokenService(new UsuarioRepository());
$oldAccess = $credentials->issue(Usuario::findOrFail(21));
$oldRefresh = $_COOKIE['refresh_token'];
// Simula el formato de token emitido antes de agregar auth_version.
$oldClaims = (array) JWTService::validate($oldAccess);
unset($oldClaims['auth_version']);
$legacyAccess = Firebase\JWT\JWT::encode($oldClaims, $_ENV['JWT_SECRET'], 'HS256');
$_COOKIE['token'] = $legacyAccess;
$check($credentials->validateAccessToken() !== null, 'Un token anterior a la migración funciona en versión cero');

$first = $service->request(10, 21);
$check(preg_match('/\A[0-9a-f]{32}\z/', $first['codigo']) === 1, 'Emite 128 bits representados en hexadecimal');
$check($requests(21)->latest('id')->value('codigo_digest') === hash('sha256', $first['codigo']), 'Persiste solo el digest del código');
$check(!array_key_exists('codigo', $service->status(10, 21)), 'El código no se vuelve a mostrar al consultar');
$second = $service->request(10, 21);
$check(!$service->redeem($first['codigo'], $new), 'Rechaza el código reemplazado');
$check(!$service->redeem($second['codigo'], 'débil'), 'Valida la contraseña elegida por la persona');
$check(!$service->redeem($second['codigo'], $legacy), 'Requiere una contraseña distinta');
$check($service->redeem(strtoupper($second['codigo']), $new), 'Canje válido');
$check(!$service->redeem($second['codigo'], $new), 'Un código consumido no se puede volver a usar');
$saved = Usuario::findOrFail(21);
$check($saved->password === $legacy && (int) $saved->auth_version === 1, 'Conserva password e incrementa la versión exactamente una vez');
$check(PasswordService::verify($new, $saved->password, $saved->password_hash), 'Acepta la nueva contraseña');
$check(!PasswordService::verify($legacy, $saved->password, $saved->password_hash), 'La credencial antigua deja de autenticar');

foreach ([$legacyAccess, $oldAccess, $oldRefresh] as $token) {
    $_COOKIE['token'] = $token;
    $check($credentials->validateAccessToken() === null, 'No autoriza un token anterior ni un refresh como access');
}
$_COOKIE['refresh_token'] = $oldRefresh;
$check($credentials->refresh() === null, 'No renueva una sesión previa al canje');
$credentials->issue($saved);
$check($credentials->validateAccessToken() !== null && $credentials->refresh() !== null, 'Permite nueva sesión con la versión actual');
$check($audit(21)->where('evento', 'identidad_confirmada')->where('administrador_id', 10)->count() === 2, 'Audita la comprobación de identidad y su administrador');
$check($audit(21)->where('evento', 'canjeada')->count() === 1, 'Audita exactamente un canje');
$check(!str_contains(json_encode($audit(21)->get(), JSON_THROW_ON_ERROR), $second['codigo']), 'La auditoría no contiene el código');

$pendingId = $db->table('usuarios_recuperacion_asistida')->insertGetId([
    'usuario_id' => 22, 'solicitado_por' => 10, 'auth_version' => 0,
    'estado' => 'pendiente', 'vence_utc' => time() + 900,
]);
$privileged = $service->request(10, 22);
$check($privileged['estado'] === 'emitida', 'El mismo administrador emite directamente para cuentas privilegiadas');
$check($requests(22)->where('id', $pendingId)->value('estado') === 'reemplazada', 'Las solicitudes antiguas pendientes se reemplazan');
$check($audit(22)->where('evento', 'emitida')->where('administrador_id', 10)->exists(), 'Audita al administrador que emite el código');
$check($service->redeem($privileged['codigo'], $new), 'Canje de cuenta privilegiada con un solo administrador');
$withTwoFactor = $service->request(14, 28);
$check($withTwoFactor['estado'] === 'emitida' && $service->redeem($withTwoFactor['codigo'], $new), 'Un administrador activo puede generar el código para cuentas con 2FA');
$check(Usuario::findOrFail(28)->hasTwoFactorEnabled(), 'La recuperación conserva el 2FA');
$oldApprovedCode = bin2hex(random_bytes(16));
$db->table('usuarios_recuperacion_asistida')->insert([
    'usuario_id' => 31, 'solicitado_por' => 10, 'aprobado_por' => 11, 'auth_version' => 0,
    'estado' => 'emitida', 'codigo_digest' => hash('sha256', $oldApprovedCode), 'vence_utc' => time() + 900,
]);
$check($service->redeem($oldApprovedCode, $new), 'Puede canjear un código vigente del flujo anterior');
$expired = $service->request(10, 27);
$requests(27)->update(['vence_utc' => time()]);
$check(!$service->redeem($expired['codigo'], $new), 'Un código que llegó al vencimiento se rechaza');
$changed = $service->request(10, 29);
$user = Usuario::findOrFail(29);
PasswordService::assign($user, 'Fixture-Changed#2026');
$user->save();
$check(!$service->redeem($changed['codigo'], $new), 'El cambio de contraseña invalida una autorización anterior');
$revoked = $service->request(10, 30);
$db->table('tb_usuarios')->where('id', 10)->update(['id_puesto' => 6]);
$check(!$service->redeem($revoked['codigo'], $new), 'Rechaza el canje si se retira la autorización del emisor');

$limits = sys_get_temp_dir() . '/portal3-login-recovery-' . bin2hex(random_bytes(8));
RateLimiter::useStorageDirectoryForTesting($limits);
$limiterTime = time();
RateLimiter::useTimeForTesting($limiterTime);
try {
    $telegram = new class extends TelegramService {
        public array $messages = [];
        public bool $canSend = true;

        public function sendMessage(int $chatId, string $mensaje, string $parseMode = 'HTML'): bool
        {
            preg_match('/<code>([a-f0-9]{32})<\/code>/', $mensaje, $matches);
            $this->messages[] = ['chat' => $chatId, 'body' => $mensaje, 'code' => $matches[1] ?? ''];
            return $this->canSend;
        }
    };

    $fixtures = [26, 28, 42, 43, 44, 45, 46, 47, 48, 49, 50, 51, 58];
    foreach ($fixtures as $userId) {
        $db->table('tb_usuarios')->updateOrInsert(['id' => $userId], [
            'usuario' => "fixture-$userId",
            'password' => $legacy,
            'estatus' => $userId === 43 ? 1 : 0,
        ]);
    }
    $db->table('tb_usuarios')->where('id', 48)->update(['usuario' => 'fixture-47']);
    foreach ([28, 43, 44, 45, 46, 47, 49, 50, 51, 58] as $userId) {
        $db->table('op_token_telegram')->insert([
            'id_usuario' => $userId,
            'chat_id' => $userId === 46 ? 4045 : 4000 + $userId,
            'estatus' => 1,
            'token' => bin2hex(random_bytes(5)),
        ]);
    }
    $db->table('op_token_telegram')->insert(['id_usuario' => 49, 'chat_id' => 0, 'estatus' => 0]);

    foreach (['fixture-26', 'fixture-42', 'fixture-43', 'fixture-45', 'fixture-47', 'fixture-49', 'fixture-desconocida'] as $name) {
        $service->sendLoginCode($name, $telegram);
    }
    $check($telegram->messages === [], 'Solo se emite para una cuenta activa y única con chat vigente y verificado');

    $previousAccess = $credentials->issue(Usuario::findOrFail(28));
    $previousRefresh = $_COOKIE['refresh_token'];
    $openAssisted = $service->request(14, 28);
    $service->sendLoginCode('fixture-28', $telegram);
    $service->sendLoginCode('fixture-28', $telegram);
    $check(count($telegram->messages) === 1, 'Repetir la solicitud no envía ni reemplaza un código activo');
    $message = $telegram->messages[0];
    $code = $message['code'];
    $check($message['chat'] === 4028 && strlen($code) === 32, 'El código se entrega solo al chat vinculado');
    $check(str_contains($message['body'], 'href="http://portal.test:8080/recuperar-contrasena/restablecer"')
        && !str_contains($message['body'], "/canjear?"), 'El enlace de Telegram no lleva el código en la URL');
    $check($requests(28)->where('solicitado_por', 0)->latest('id')->value('codigo_digest') !== $code,
        'El código automático no se guarda en claro');
    $check($audit(28)->whereNull('administrador_id')->where('evento', 'telegram_enviado')->exists(),
        'Audita la entrega automática sin atribuirla a un administrador');
    $replacementAssisted = $service->request(14, 28);
    $check(!$service->redeem($code, 'Fixture-Login#2026'), 'El código de Telegram no se canjea en el flujo asistido');
    $check(!$service->redeemLoginCode('fixture-28', $replacementAssisted['codigo'], 'Fixture-Login#2026'),
        'El código asistido no se canjea en el flujo de Telegram');
    $check(!$service->redeemLoginCode('fixture-44', $code, 'Fixture-Login#2026'), 'El código está ligado a su cuenta');
    $check(!$service->redeemLoginCode('fixture-28', $code, $new), 'Exige una contraseña distinta a la vigente');
    $check($service->redeemLoginCode('fixture-28', strtoupper($code), 'Fixture-Login#2026'),
        'Puede canjear el código emitido desde Login');
    $check(!$service->redeemLoginCode('fixture-28', $code, 'Fixture-Other#2026'), 'El código de Login se consume una sola vez');
    $check(!$service->redeem($openAssisted['codigo'], 'Fixture-Other#2026')
        && !$service->redeem($replacementAssisted['codigo'], 'Fixture-Other#2026'), 'El canje invalida también los códigos asistidos previos');
    $recovered = Usuario::findOrFail(28);
    $check($recovered->password === $legacy && (int) $recovered->auth_version === 2
        && $recovered->hasTwoFactorEnabled(), 'Se preservan password y 2FA al incrementar la versión de autenticación');
    $check(PasswordService::verify('Fixture-Login#2026', $recovered->password, $recovered->password_hash),
        'La cuenta usa la contraseña nueva');
    $_COOKIE['token'] = $previousAccess;
    $_COOKIE['refresh_token'] = $previousRefresh;
    $check($credentials->validateAccessToken() === null && $credentials->refresh() === null,
        'El canje desde Login revoca acceso y renovación anteriores');

    $service->sendLoginCode('fixture-44', $telegram);
    $expiredCode = end($telegram->messages)['code'];
    $requests(44)->where('solicitado_por', 0)->update(['vence_utc' => time()]);
    $check(!$service->redeemLoginCode('fixture-44', $expiredCode, $new), 'Se rechaza un código vencido');
    RateLimiter::useTimeForTesting($limiterTime += 120);
    $service->sendLoginCode('fixture-44', $telegram);
    $relinkedCode = end($telegram->messages)['code'];
    $db->table('op_token_telegram')->where('id_usuario', 44)->update(['chat_id' => 5024]);
    $check(!$service->redeemLoginCode('fixture-44', $relinkedCode, $new), 'El código pierde validez al cambiar la vinculación');

    $telegram->canSend = false;
    for ($attempt = 0; $attempt < 6; $attempt++) {
        $service->sendLoginCode('fixture-50', $telegram);
        RateLimiter::useTimeForTesting($limiterTime += 120);
    }
    $failedCode = end($telegram->messages)['code'];
    $check($requests(50)->where('estado', 'envio_fallido')->whereNull('codigo_digest')->count() === 5
        && !$service->redeemLoginCode('fixture-50', $failedCode, $new), 'El fallo de entrega revoca el código y aplica la cuota de la cuenta');
    $check($audit(50)->where('evento', 'telegram_fallido')->count() === 5, 'Audita los fallos de Telegram');

    $telegram->canSend = true;
    $service->sendLoginCode('fixture-51', $telegram);
    $oldCode = end($telegram->messages)['code'];
    $assisted = $service->request(14, 51);
    $check($service->redeem($assisted['codigo'], $new)
        && !$service->redeemLoginCode('fixture-51', $oldCode, 'Fixture-Other#2026'), 'La recuperación asistida invalida el código de Login previo');

    $service->sendLoginCode('fixture-58', $telegram);
    $firstCode = end($telegram->messages)['code'];
    $before = count($telegram->messages);
    $requests(58)->where('solicitado_por', 0)->update(['vence_utc' => time() + 779]);
    RateLimiter::useTimeForTesting($limiterTime += 120);
    $service->sendLoginCode('fixture-58', $telegram);
    $secondCode = end($telegram->messages)['code'];
    $check(count($telegram->messages) === $before + 1 && $secondCode !== $firstCode,
        'Permite solicitar otro código después de dos minutos aunque el anterior siga vigente');
    $check($service->redeemLoginCode('fixture-58', $firstCode, $new)
        && !$service->redeemLoginCode('fixture-58', $secondCode, 'Fixture-Other#2026'),
        'El primer código sigue vigente en caso de demora y canjearlo invalida el código posterior');

    // Los escenarios anteriores también comprueban la compatibilidad sin la columna nueva.
    if ($mariaDb) {
        $migration = file_get_contents(__DIR__ . '/../database/migrations/tb_usuarios_recovery_email.sql');
        $pdo->exec($migration);
        $pdo->exec($migration);
    } else {
        $pdo->exec('ALTER TABLE tb_usuarios ADD COLUMN recovery_email_binding CHAR(96) NULL');
    }

    $emailRecoveryService = new RecoveryEmailService();
    $transport->canSend = true;
    $transport->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $telegram->canSend = true;
    $extractCode = static function (string $text): string {
        preg_match('/\b[a-f0-9]{32}\b/', $text, $match);
        return $match[0] ?? '';
    };
    foreach ([52, 53, 54, 55, 56, 57, 59] as $userId) {
        $db->table('tb_usuarios')->insert([
            'id' => $userId, 'usuario' => "fixture-$userId", 'password' => $legacy,
            'email' => $userId === 59 ? null : "cuenta-$userId@example.test",
        ]);
    }
    foreach ([52, 54, 55, 56, 59] as $userId) {
        $db->table('op_token_telegram')->insert([
            'id_usuario' => $userId, 'chat_id' => 4000 + $userId, 'estatus' => 1, 'token' => bin2hex(random_bytes(5)),
        ]);
    }

    $emailMessages = count($transport->messages);
    $telegramMessages = count($telegram->messages);
    $service->sendLoginCode('fixture-56', $telegram, $mailer);
    $service->sendLoginCode('fixture-57', $telegram, $mailer);
    $check(count($transport->messages) === $emailMessages && count($telegram->messages) === $telegramMessages + 1,
        'Un correo guardado todavía no recibe códigos de recuperación, aun si Telegram está vinculado');

    $emailUser = Usuario::findOrFail(52);
    $check($denied(fn () => $emailRecoveryService->prepare($emailUser, (string) $emailUser->email, 'password-incorrecto', $mailer))
        && count($transport->messages) === $emailMessages, 'La verificación requiere la contraseña actual antes de enviar');
    $pending = $emailRecoveryService->prepare($emailUser, (string) $emailUser->email, $legacy, $mailer);
    $verificationMessage = end($transport->messages);
    $verification = $extractCode($verificationMessage['plain']);
    $check(str_contains($verificationMessage['body'], $verification)
        && str_contains($verificationMessage['body'], 'Confirmar correo')
        && str_contains($verificationMessage['plain'], 'Confirmar correo')
        && str_contains($verificationMessage['plain'], '10 minutos'),
        'El correo de verificación incluye el código y los pasos para confirmarlo en ambos formatos');
    $check(strlen($verification) === 32 && !str_contains(json_encode($pending), $verification)
        && !array_key_exists('recovery_email_binding', $emailUser->toArray()), 'El reto no conserva el código en claro y el vínculo se oculta en JSON');
    $check(!$emailRecoveryService->confirm(53, $pending, $verification)
        && !$emailRecoveryService->confirm(52, array_replace($pending, ['expires' => time()]), $verification),
        'La verificación rechaza retos de otra cuenta y códigos vencidos');
    $check($emailRecoveryService->confirm(52, $pending, $verification)
        && !$emailRecoveryService->confirm(52, $pending, $verification), 'Verifica el buzón con un código de un solo uso');

    $enroll = static function (int $id) use ($emailRecoveryService, $legacy, $mailer, $transport, $extractCode): bool {
        $user = Usuario::findOrFail($id);
        $pending = $emailRecoveryService->prepare($user, (string) $user->email, $legacy, $mailer);
        return $emailRecoveryService->confirm($id, $pending, $extractCode(end($transport->messages)['plain']));
    };
    $check($enroll(53) && $enroll(54) && $enroll(55), 'Verifica cuentas con y sin Telegram');

    $service->sendLoginCode('fixture-52', $telegram, $mailer);
    $message = end($transport->messages);
    $telegramMessage = end($telegram->messages);
    $check($message['to'] === 'cuenta-52@example.test' && $telegramMessage['chat'] === 4052
        && $extractCode($message['plain']) === $telegramMessage['code'], 'Entrega el mismo código por Telegram y por correo verificado');
    $check(str_contains($telegramMessage['body'], '🔐 <b>Restablece tu contraseña de Portal3</b>')
        && str_contains($message['body'], '/recuperar-contrasena/restablecer') && $message['tls']['verify_peer'],
        'Las notificaciones tienen instrucciones y enlace de canje y el correo verifica TLS');
    preg_match('/<code style="([^"]+)">/', $verificationMessage['body'], $verificationCodeStyle);
    preg_match('/<code style="([^"]+)">/', $message['body'], $recoveryCodeStyle);
    $check(isset($verificationCodeStyle[1], $recoveryCodeStyle[1])
        && $recoveryCodeStyle[1] === $verificationCodeStyle[1]
        && str_contains($message['body'], '<p>Hola,</p>'),
        'El correo de recuperación desde Login usa el mismo recuadro y saludo que el correo de verificación');
    foreach ([$telegramMessage['body'], $message['body'], $message['plain']] as $content) {
        $check(str_contains($content, '🔑') && str_contains($content, '⏳') && !str_contains($content, 'Si no solicitaste'),
            'Telegram y correo mantienen la estructura de recuperación y omiten el aviso final anterior');
    }
    $check($service->redeemLoginCode('fixture-52', $telegramMessage['code'], $new)
        && !$service->redeemLoginCode('fixture-52', $extractCode($message['plain']), 'Fixture-Other#2026'),
        'Canjear una copia consume simultáneamente la otra');

    $before = count($telegram->messages);
    $service->sendLoginCode('fixture-53', $telegram, $mailer);
    $check(count($telegram->messages) === $before && end($transport->messages)['to'] === 'cuenta-53@example.test'
        && $service->redeemLoginCode('fixture-53', $extractCode(end($transport->messages)['plain']), $new),
        'Una cuenta con solo correo verificado puede recuperar desde Login');

    $transport->canSend = false;
    $service->sendLoginCode('fixture-54', $telegram, $mailer);
    $check($audit(54)->where('evento', 'correo_fallido')->exists()
        && $audit(54)->where('evento', 'telegram_enviado')->exists()
        && $service->redeemLoginCode('fixture-54', end($telegram->messages)['code'], $new),
        'Si falla SMTP, el código de Telegram sigue vigente y se audita cada vía');

    $transport->canSend = true;
    $telegram->canSend = false;
    $service->sendLoginCode('fixture-55', $telegram, $mailer);
    $check($audit(55)->where('evento', 'telegram_fallido')->exists()
        && $audit(55)->where('evento', 'correo_enviado')->exists(), 'Si falla Telegram, el correo se intenta y se audita');
    $dualCode = $extractCode(end($transport->messages)['plain']);
    $emailUser = Usuario::findOrFail(55);
    $emailUser->email = 'cambio@example.test';
    $emailUser->save();
    $emailUser->email = 'cuenta-55@example.test';
    $emailUser->save();
    $check(RecoveryEmailService::verifiedAddress($emailUser->fresh()) === null
        && !$service->redeemLoginCode('fixture-55', $dualCode, $new),
        'Editar y restituir el correo exige verificarlo de nuevo e invalida los códigos emitidos');

    $pending = $emailRecoveryService->prepare(Usuario::findOrFail(57), 'cuenta-57@example.test', $legacy, $mailer);
    $verification = $extractCode(end($transport->messages)['plain']);
    $db->table('tb_usuarios')->where('id', 57)->update(['email' => 'cambio-durante-verificacion@example.test']);
    $check(!$emailRecoveryService->confirm(57, $pending, $verification), 'Un reto de un buzón anterior no verifica el correo nuevo');

    $userId = 59;
    $user = Usuario::findOrFail($userId);
    $address = 'nuevo-59@example.test';
    $emailMessages = count($transport->messages);
    $check($denied(fn () => $emailRecoveryService->prepare($user, 'CUENTA-52@example.test', $legacy, $mailer))
        && count($transport->messages) === $emailMessages, 'Rechaza correos registrados en otra cuenta sin intentar el envío');
    $pending = $emailRecoveryService->prepare($user, $address, $legacy, $mailer);
    $verification = $extractCode(end($transport->messages)['plain']);
    $otherSession = $emailRecoveryService->prepare($user, $address, $legacy, $mailer);
    $otherCode = $extractCode(end($transport->messages)['plain']);
    $check($user->fresh()->email === null, 'El correo nuevo no se guarda hasta comprobar que la persona accede al buzón');
    $check($emailRecoveryService->confirm($userId, $pending, $verification)
        && RecoveryEmailService::verifiedAddress($user->fresh()) === $address, 'Confirma el buzón y guarda el correo en el mismo paso');

    $telegram->canSend = true;
    $service->sendLoginCode('fixture-59', $telegram, $mailer);
    $emailCode = $extractCode(end($transport->messages)['plain']);
    $check(end($transport->messages)['to'] === $address && $emailCode === end($telegram->messages)['code'],
        'La cuenta recién verificada recibe el mismo código por los dos medios');
    $current = $user->fresh();
    $check($denied(fn () => $emailRecoveryService->revoke($current, 'password-incorrecto'))
        && RecoveryEmailService::verifiedAddress($user->fresh()) === $address, 'La revocación exige la contraseña actual');
    $emailRecoveryService->revoke($current, $legacy);
    $check(RecoveryEmailService::verifiedAddress($user->fresh()) === null && $user->fresh()->email === $address,
        'Revocar deshabilita la recuperación por correo y conserva el dato de contacto');
    $check(!$service->redeemLoginCode('fixture-59', $emailCode, $new)
        && !$emailRecoveryService->confirm($userId, $otherSession, $otherCode),
        'La revocación invalida los códigos de recuperación y los retos de verificación anteriores');

    $requests($userId)->where('solicitado_por', 0)->update(['vence_utc' => time() + 779]);
    RateLimiter::useTimeForTesting($limiterTime += 120);
    $emailsBefore = count($transport->messages);
    $service->sendLoginCode('fixture-59', $telegram, $mailer);
    $check(count($transport->messages) === $emailsBefore && end($telegram->messages)['chat'] === 4059,
        'Telegram sigue disponible después de revocar el correo');
    $pending = $emailRecoveryService->prepare($user->fresh(), 'segundo-59@example.test', $legacy, $mailer);
    $verification = $extractCode(end($transport->messages)['plain']);
    $check($emailRecoveryService->confirm($userId, $pending, $verification)
        && RecoveryEmailService::verifiedAddress($user->fresh()) === 'segundo-59@example.test',
        'Después de revocar se puede verificar un correo diferente');
} finally {
    RateLimiter::useStorageDirectoryForTesting(null);
    RateLimiter::useTimeForTesting(null);
    foreach (glob($limits . '/*') ?: [] as $counter) {
        unlink($counter);
    }
    if (is_dir($limits)) {
        rmdir($limits);
    }
}

echo 'OK: ' . $checks . ' comprobaciones con cuentas sintéticas en '
    . ($mariaDb ? 'tablas temporales de MariaDB; migración ejecutada dos veces' : 'SQLite en memoria') . ".\n";
