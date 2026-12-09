<?php

namespace App\Services;

use App\Core\Logger;
use App\Core\CsrfToken;
use App\Core\PasswordService;
use App\Core\PasswordValidator;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Session;

use App\Core\TwoFactorService;

use App\DTO\LoginResult;
use App\Models\Usuario;

use App\Repositories\UsuarioRepository;
use App\Repositories\EstacionRepository;

use App\Services\SessionService;
use DomainException;
use Illuminate\Database\QueryException;

class AuthenticationService
{
private const PENDING_TWO_FACTOR = 'login_two_factor_pending';
private const TWO_FACTOR_LIFETIME = 300;
private const TWO_FACTOR_ATTEMPTS = 5;

public function __construct(
private UsuarioRepository $usuarioRepository,
private EstacionRepository $estacionRepository,
private TokenService $tokenService
) {}

/**
 * Iniciar sesión.
 */
public function login(
?string $usuario,
#[\SensitiveParameter] ?string $password,
#[\SensitiveParameter] ?string $twoFactorCode = null
): LoginResult {

$this->cancelPendingTwoFactor();

/*
* Validación básica
*/
if (!$usuario || $password === null || $password === '') {

return new LoginResult(
type: 'error',
message: 'Usuario y contraseña son obligatorios',
status: 401
);
}

/*
* Buscar usuario
*/
$user = $this->usuarioRepository
->findActiveByUsername($usuario);

/*
* Validar contraseña
*/
$isValidPassword = PasswordService::verify(
$password,
$user?->password,
$user?->password_hash
);

if (!$user || !$isValidPassword) {

Logger::info(
'Login fallido',
[
'outcome' => 'invalid_credentials'
]
);

return new LoginResult(
type: 'error',
message: 'Credenciales inválidas',
status: 401
);
}

/*
* Password legacy
*/
if ($user->password_hash === null && PasswordService::isLegacy($user->password)) {

Logger::warning(
'Usuario con contraseña no hasheada detectado',
[
'user_id' => $user->id
]
);
}

/*
* Segundo factor
*/
$status = TwoFactorService::validate(
$user,
$twoFactorCode
);

if ($status === TwoFactorService::REQUIRED) {
    Session::regenerate();
    CsrfToken::refresh();
    Session::set(self::PENDING_TWO_FACTOR, [
        'id' => bin2hex(random_bytes(16)),
        'user_id' => (int) $user->id,
        'subject' => $usuario,
        'auth_version' => (int) $user->auth_version,
        'hash_fingerprint' => $this->hashFingerprint($user),
        'password_complies' => PasswordValidator::validate($password)['valid'],
        'expires' => time() + self::TWO_FACTOR_LIFETIME,
        'remaining' => self::TWO_FACTOR_ATTEMPTS,
    ]);

return new LoginResult(
type: 'two_factor_required',
message: 'Ingrese el código de autenticación',
data: [
'requires_2fa' => true
]
);
}

if ($status === TwoFactorService::INVALID) {

Logger::warning(
'2FA inválido',
[
'user_id' => $user->id,
'outcome' => 'invalid_2fa'
]
);

return new LoginResult(
type: 'two_factor_invalid',
message: 'Código de autenticación inválido o ya usado. Ingresa un código vigente.',
status: 401
);
}

return $this->finishLogin($user, PasswordValidator::validate($password)['valid'], $password);
}

public function hasPendingTwoFactor(): bool
{
    return $this->pendingTwoFactor() !== null;
}

public function cancelPendingTwoFactor(): void
{
    Session::remove(self::PENDING_TWO_FACTOR);
    TwoFactorRecoveryService::discard();
}

/** @return array{user: Usuario, id: string, expires: int}|null */
public function twoFactorRecoveryContext(): ?array
{
    $pending = $this->pendingTwoFactor();
    if (!isset($pending['id'])) {
        return null;
    }

    $user = $this->usuarioRepository->findActiveById($pending['user_id']);
    if (!$user || !$this->matchesPendingCredential($user, $pending)) {
        $this->cancelPendingTwoFactor();
        return null;
    }

    return ['user' => $user, 'id' => $pending['id'], 'expires' => $pending['expires']];
}

public function verifyPendingTwoFactor(#[\SensitiveParameter] string $code): LoginResult
{
    $pending = $this->pendingTwoFactor();
    $user = $pending === null ? null : $this->usuarioRepository->findActiveById($pending['user_id']);
    if (!$user || !$this->matchesPendingCredential($user, $pending)) {
        return $this->expireTwoFactor();
    }

    $nextRequest = 0;
    $blocked = $this->checkPendingTwoFactorLimit($user, $nextRequest);
    if ($blocked !== null) {
        return $blocked;
    }

    $pending['remaining']--;
    Session::set(self::PENDING_TWO_FACTOR, $pending);
    if (strlen($code) > 32 || TwoFactorService::validate($user, $code) !== TwoFactorService::SUCCESS) {
        if ($pending['remaining'] === 0) {
            $this->cancelPendingTwoFactor();
            return new LoginResult('two_factor_expired', 'Llegaste al límite de intentos. Vuelve a iniciar sesión para verificar.', 429, [
                'retry_after' => max(1, $nextRequest),
            ]);
        }
        return new LoginResult('two_factor_invalid', 'El código es incorrecto o ya se usó. Inténtalo de nuevo.', 401, [
            'next_request_after' => $nextRequest,
        ]);
    }

    $this->cancelPendingTwoFactor();
    $current = $this->usuarioRepository->findActiveById($pending['user_id']);
    if (!$current || !$this->matchesPendingCredential($current, $pending)) {
        return $this->expireTwoFactor();
    }

    $result = $this->finishLogin($current, $pending['password_complies']);
    if ($result->type === 'success') {
        RateLimiter::clear('login', $pending['subject'], 'cuenta');
        RateLimiter::clear('login-two-factor', (string) $current->id, 'cuenta');
    }
    return $result;
}

public function verifyPendingChannel(TwoFactorRecoveryService $verification, #[\SensitiveParameter] string $code): LoginResult
{
    $context = $this->twoFactorRecoveryContext();
    if ($context === null) {
        return $this->expireTwoFactor();
    }
    $pending = $this->pendingTwoFactor();
    if ($pending === null) {
        return $this->expireTwoFactor();
    }
    $nextRequest = 0;
    $blocked = $this->checkPendingTwoFactorLimit($context['user'], $nextRequest);
    if ($blocked !== null) {
        return $blocked;
    }
    try {
        $proof = $verification->confirmLogin($context, $code);
    } catch (DomainException $error) {
        if ($nextRequest === 0) {
            throw $error;
        }
        if ($error->getCode() === 410) {
            $this->cancelPendingTwoFactor();
            return new LoginResult('two_factor_expired', $error->getMessage(), 410, ['next_request_after' => $nextRequest]);
        }
        if ($error->getCode() === 422) {
            return new LoginResult('two_factor_invalid', $error->getMessage(), 422, ['next_request_after' => $nextRequest]);
        }
        throw $error;
    }
    $this->cancelPendingTwoFactor();
    $result = $this->finishLogin($proof['user'], $pending['password_complies'], channel: $proof['channel']);
    if ($result->type === 'success') {
        RateLimiter::clear('login', $pending['subject'], 'cuenta');
        RateLimiter::clear('login-two-factor', (string) $proof['user']->id, 'cuenta');
    }
    return $result;
}

private function checkPendingTwoFactorLimit(Usuario $user, int &$nextRequest): ?LoginResult
{
    foreach ([['login-two-factor-ip', 'verificar', null], ['login-two-factor', (string) $user->id, 'cuenta']] as [$type, $subject, $scope]) {
        $limit = RateLimiter::consume($type, $subject, $scope);
        if ($limit['storage_failed']) {
            return new LoginResult('error', 'La verificación no está disponible en este momento.', 503);
        }
        if (!$limit['allowed']) {
            $retryAfter = max($nextRequest, $limit['retry_after']);
            return new LoginResult('rate_limit_exceeded', RateLimiter::waitMessage($retryAfter), 429, [
                'retry_after' => $retryAfter,
            ]);
        }
        $nextRequest = max($nextRequest, $limit['next_request_after']);
    }
    return null;
}

private function pendingTwoFactor(): ?array
{
    $pending = Session::get(self::PENDING_TWO_FACTOR);
    if ($pending === null) {
        return null;
    }
    if ($pending['expires'] <= time() || $pending['remaining'] <= 0) {
        $this->cancelPendingTwoFactor();
        return null;
    }
    return $pending;
}

private function matchesPendingCredential(Usuario $user, array $pending): bool
{
    return $user->hasTwoFactorEnabled()
        && (int) $user->auth_version === $pending['auth_version']
        && $this->hashFingerprint($user) === $pending['hash_fingerprint'];
}

private function hashFingerprint(Usuario $user): ?string
{
    return $user->password_hash === null ? null : hash('sha256', $user->password_hash);
}

private function expireTwoFactor(string $message = 'La verificación caducó. Vuelve a iniciar sesión.', int $status = 410): LoginResult
{
    $this->cancelPendingTwoFactor();
    return new LoginResult('two_factor_expired', $message, $status);
}

private function finishLogin(Usuario $user, bool $passwordComplies, #[\SensitiveParameter] ?string $password = null, ?string $channel = null): LoginResult
{
/*
* Promover únicamente cuentas del piloto después de validar el segundo factor,
* si aplica. Si otro proceso cambió la credencial, validar contra el valor vigente.
*/
if ($user->password_hash === null && PasswordService::isPilotUser($user->id)) {
    $hash = PasswordService::isHash($user->password)
        ? $user->password
        : PasswordService::hash($password ?? $user->password);

    try {
        $promoted = $this->usuarioRepository->promotePasswordHash($user->id, $hash);
    } catch (QueryException) {
        Logger::warning('No se pudo guardar el hash de la cuenta piloto', ['user_id' => $user->id]);

        return new LoginResult(
            type: 'error',
            message: 'No fue posible iniciar sesión.',
            status: 503
        );
    }

    if (!$promoted) {
        $currentUser = $this->usuarioRepository->findActiveById($user->id);

        if (
            !$currentUser || $password === null
            || !PasswordService::verify($password, $currentUser->password, $currentUser->password_hash)
        ) {
            return new LoginResult(
                type: 'error',
                message: 'Credenciales inválidas',
                status: 401
            );
        }
    }
}

/*
* Obtener estación
*/
$bindings = [];
if ($user->hasTwoFactorEnabled()) {
    try {
        $bindings = (new TwoFactorRecoveryService())->channelBindings($user);
    } catch (\Throwable) {
        Logger::warning('No fue posible consultar los medios de verificación de la sesión.', ['user_id' => $user->id]);
    }
}

$estacion = $this->estacionRepository
->findById($user->id_gas);

/*
* Crear sesión
*/
SessionService::start([
'id'               => $user->id,
'usuario'          => $user->usuario,
'nombre'           => $user->nombre,
'id_estacion'      => $user->id_gas,
'nombre_estacion'  => $estacion?->nombre,
'multiestacion'    => MultiestacionService::isEnabled($user),
'password_cumple_requisitos' => $passwordComplies,
]);
Session::set('two_factor_verification', ['channel' => $channel, 'bindings' => $bindings]);

/*
* Cargar módulos del usuario
*/
ModuloService::guardarEnSesion($user->id);

ModuloDptoOperativoService::guardarEnSesion($user->id);

/*
* Emitir JWT
*/
$accessToken = $this->tokenService
->issue($user);

Logger::info(
'Login exitoso',
[
'user_id' => $user->id,
'outcome' => 'success'
]
);

return new LoginResult(
type: 'success',
message: 'Login exitoso',
data: [
'token' => $accessToken
]
);
}

/**
 * Cerrar sesión.
 */
public function logout(): void
{
Logger::info(
'Logout',
[
'user_id' => Session::get('usuario')['id'] ?? null
]
);

$this->tokenService->forgetCookies();

SessionService::logout();
}
}
