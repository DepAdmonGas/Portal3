<?php

declare(strict_types=1);

use App\Core\Logger;
use App\Core\PasswordService;
use App\Core\PasswordValidator;
use App\Models\Usuario;
use App\Repositories\EstacionRepository;
use App\Repositories\UsuarioRepository;
use App\Services\AuthenticationService;
use App\Services\TokenService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Monolog\Handler\NullHandler;
use Monolog\Logger as MonoLogger;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support/portal3_autoload.php';

$checks = 0;
$expect = static function (bool $passed, string $case) use (&$checks): void {
    if (!$passed) {
        throw new RuntimeException($case);
    }
    $checks++;
};

// Use an in-memory database and a synthetic signing key. Do not load .env.
$_ENV['PASSWORD_HASH_PILOT_USER_IDS'] = '';
$_ENV['JWT_SECRET'] = bin2hex(random_bytes(32));
$_ENV['APP_ENV'] = 'local';
$logger = new MonoLogger('password-regression', [new NullHandler()]);
(new ReflectionProperty(Logger::class, 'logger'))->setValue(null, $logger);

$database = new Capsule();
$database->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
$database->setAsGlobal();
$database->bootEloquent();
$connection = $database->getConnection();
$connection->statement(
    'CREATE TABLE tb_usuarios (
        id INTEGER PRIMARY KEY, usuario TEXT, nombre TEXT, id_gas INTEGER DEFAULT 1,
        id_puesto INTEGER DEFAULT 1, estatus INTEGER DEFAULT 0,
        two_factor_enabled INTEGER DEFAULT 0, two_factor_secret TEXT,
        password TEXT NOT NULL, password_hash TEXT NULL,
        auth_version INTEGER NOT NULL DEFAULT 0
    )'
);

// Empty permission and station tables allow the real login to build its session.
foreach ([
    'tb_estaciones' => 'id INTEGER, nombre TEXT',
    'tb_puestos' => 'id INTEGER',
    'tb_multiestacion_puesto' => 'id_puesto INTEGER, activo INTEGER',
    'tb_multiestacion_usuario' => 'id_usuario INTEGER, activo INTEGER',
    'modulos' => 'id INTEGER',
    'modulos_dpto_operativo' => 'id INTEGER, clave TEXT, activo INTEGER',
    'modulos_sub_dpto_operativo' => 'id INTEGER, id_modulo INTEGER, activo INTEGER',
    'modulos_usuarios_do' => 'id_modulo INTEGER, id_usuario INTEGER',
    'modulos_puestos_do' => 'id_modulo INTEGER, id_puesto INTEGER',
    'modulos_sub_usuarios_do' => 'id_sub_modulo INTEGER, id_usuario INTEGER',
] as $table => $columns) {
    $connection->statement("CREATE TABLE $table ($columns)");
}

$legacy = ' PruebaLegada-01 ';
$replacement = 'Prueba-Nueva_2026#E';
$bcrypt = password_hash('Prueba-Bcrypt#2026', PASSWORD_BCRYPT);
foreach ([
    ['sintetico_piloto', $legacy, 0],
    ['sintetico_externo', $legacy, 0],
    ['sintetico_2fa', $legacy, 1],
    ['sintetico_bcrypt', $bcrypt, 0],
] as [$username, $stored, $twoFactor]) {
    $connection->table('tb_usuarios')->insert([
        'usuario' => $username,
        'nombre' => 'Cuenta sintética',
        'two_factor_enabled' => $twoFactor,
        'two_factor_secret' => $twoFactor ? 'JBSWY3DPEHPK3PXP' : null,
        'password' => $stored,
    ]);
}

session_start(['save_path' => sys_get_temp_dir()]);
$repository = new UsuarioRepository();
$auth = new AuthenticationService($repository, new EstacionRepository(), new TokenService($repository));
$expect($auth->login('sintetico_piloto', $legacy, null)->type === 'success', 'Login con contraseña legada exacta');
$expect(Usuario::find(1)->password_hash === null, 'Piloto desactivado por defecto');
$expect($_SESSION['usuario']['password_cumple_requisitos'] === true, 'La contraseña legada se evalúa al iniciar sesión');

$_ENV['PASSWORD_HASH_PILOT_USER_IDS'] = ' 1, 3, 4 ';
$verifiedSession = $_SESSION['usuario'];
$expect($auth->login('sintetico_piloto', trim($legacy), null)->type === 'error', 'Una contraseña incorrecta no autentica');
$expect(Usuario::find(1)->password_hash === null, 'Una contraseña incorrecta no promueve la cuenta');
$expect($auth->login('sintetico_2fa', $legacy, null)->type === 'two_factor_required', 'Se conserva el segundo factor existente');
$expect($auth->login('sintetico_2fa', $legacy, '000000')->type === 'two_factor_invalid', 'Segundo factor inválido');
$expect(Usuario::find(3)->password_hash === null, 'Sin segundo factor válido no hay promoción');
$expect($_SESSION['usuario'] === $verifiedSession, 'Un acceso incompleto no cambia el resultado guardado en sesión');
$expect($auth->login('sintetico_externo', $legacy, null)->type === 'success', 'Login fuera del piloto');
$expect(Usuario::find(2)->password_hash === null, 'La cuenta fuera del piloto conserva hash nulo');
$expect($auth->login('sintetico_piloto', $legacy, null)->type === 'success', 'Login autorizado del piloto');

$pilot = Usuario::find(1);
$expect(password_get_info($pilot->password_hash)['algoName'] === 'argon2id', 'Promoción a Argon2id');
$expect($pilot->password === $legacy, 'Promover conserva exactamente password');
$expect(!$repository->promotePasswordHash(1, $bcrypt), 'La promoción no sobreescribe un hash ya escrito');
$expect($auth->login('sintetico_bcrypt', 'Prueba-Bcrypt#2026', null)->type === 'success', 'Compatibilidad con bcrypt previo');
$expect(Usuario::find(4)->password_hash === $bcrypt && Usuario::find(4)->password === $bcrypt, 'Se conserva el hash previo compatible');

PasswordService::assign($pilot, $replacement);
$pilot->save();
$pilot->refresh();
$_ENV['PASSWORD_HASH_PILOT_USER_IDS'] = '';
$expect($pilot->password === $legacy, 'Cambiar la contraseña conserva password');
$expect($auth->login('sintetico_piloto', $legacy, null)->type === 'error', 'Apagar piloto no reactiva la contraseña anterior');
$expect($auth->login('sintetico_piloto', $replacement, null)->type === 'success', 'Hash activo con piloto apagado');
$expect(!PasswordService::verify($legacy, $legacy, ''), 'Un hash vacío no acepta el valor legado');
$expect(!PasswordService::verify($legacy, $legacy, 'hash-invalido'), 'Un hash inválido no acepta el valor legado');
$expect(PasswordService::verify('0', '0'), 'Credenciales legadas se comparan por valor exacto');

$newUser = new Usuario(['usuario' => 'sintetico_nuevo', 'nombre' => 'Cuenta sintética nueva']);
PasswordService::assign($newUser, $replacement);
$newUser->save();
$newUser->refresh();
$expect($newUser->password === '' && PasswordService::verify($replacement, $newUser->password, $newUser->password_hash), 'Alta con hash y valor legado vacío');
$expect($auth->login('sintetico_nuevo', $replacement, null)->type === 'success', 'Login de alta con hash y piloto apagado');
$expect(array_intersect(['password', 'password_hash'], array_keys($pilot->jsonSerialize())) === [], 'Ninguna de las dos columnas se serializa');

$weakPassword = 'prueba-migrada#2026';
$weakUser = new Usuario(['usuario' => 'sintetico_migrado', 'nombre' => 'Cuenta sintética migrada']);
PasswordService::assign($weakUser, $weakPassword);
$weakUser->save();
$expect(!PasswordValidator::validate('Aa1!éxy')['valid'], 'La longitud mínima se mide en caracteres');
$expect($auth->login($weakUser->usuario, $weakPassword, null)->type === 'success', 'Una contraseña débil con Argon2id sigue permitiendo el acceso');
$expect($_SESSION['usuario']['password_cumple_requisitos'] === false, 'Una contraseña en minúsculas con Argon2id genera el aviso');

$renderHome = static function (?bool $passwordCumpleRequisitos): string {
    $modulousuario = [];
    ob_start();
    require __DIR__ . '/../app/Views/home/index.php';
    return ob_get_clean();
};
$expect(str_contains($renderHome(false), '/perfil#seguridad-cuenta'), 'Inicio enlaza a Seguridad para una contraseña débil');
$expect(!str_contains($renderHome(null), 'Actualiza tu contraseña'), 'Inicio no afirma que una contraseña sin evaluación sea débil');
$expect($auth->login('sintetico_nuevo', $replacement, null)->type === 'success', 'El siguiente acceso actualiza la evaluación de la sesión');
$expect($_SESSION['usuario']['password_cumple_requisitos'] === true
    && !str_contains($renderHome(true), 'Actualiza tu contraseña'), 'Una contraseña que cumple los requisitos elimina el aviso');

session_destroy();
echo "OK: $checks comprobaciones con cuentas sintéticas en SQLite.\n";
