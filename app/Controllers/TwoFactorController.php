<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\JsonResponse;
use App\Core\Logger;
use App\Core\PasswordService;
use App\Core\RateLimitException;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Session;
use App\Core\TwoFactorAuth;
use App\Core\TwoFactorService;
use App\Models\Usuario;
use App\Services\SessionService;
use App\Services\TokenService;
use App\Services\TwoFactorRecoveryService;
use DomainException;
use Throwable;

final class TwoFactorController extends BaseController
{
    private const ENROLLMENT = 'totp_enrollment';
    private const ENROLLMENT_SECONDS = 300;

    public function __construct(private TokenService $tokens)
    {
        parent::__construct();
    }

    public function preparar(): void
    {
        try {
            $userId = $this->authorizeSettings();
            $user = Auth::user();
            if (!$user || $user->hasAuthenticator()) {
                JsonResponse::conflict('Esta cuenta ya tiene un autenticador configurado.');
            }
            if (!TwoFactorAuth::hasEncryptionKey()) {
                JsonResponse::error('Falta configurar la llave de almacenamiento de 2FA en este entorno.', 503);
            }

            $pending = $this->currentEnrollment($user);
            if ($pending === null && !SessionService::hasRecentPasswordVerification()) {
                $password = Request::jsonInput('password_actual');
                if (!is_string($password) || $password === ''
                    || !PasswordService::verify($password, $user->password, $user->password_hash)
                ) {
                    $message = is_string($password) && $password !== ''
                        ? 'La contraseña actual es incorrecta.'
                        : 'Confirma tu contraseña actual antes de vincular la aplicación.';
                    // Es una validación esperada del flujo: devolver 200 evita que
                    // el navegador la registre como error HTTP en la consola.
                    JsonResponse::custom([
                        'success' => false,
                        'type' => JsonResponse::TYPE_VALIDATION,
                        'message' => $message,
                        'requiere_password' => true,
                    ]);
                }
            }

            $nextRequest = 0;
            if ($pending === null || Request::jsonInput('renovar') === true) {
                $nextRequest = $this->limitSettings('two-factor-enrollment-generate', $userId);
                $pending = [
                    'id' => bin2hex(random_bytes(16)),
                    'user_id' => $userId,
                    'version' => (int) $user->auth_version,
                    'secret' => TwoFactorAuth::seal(TwoFactorAuth::generateSecret()),
                    'expires' => $pending['expires'] ?? time() + self::ENROLLMENT_SECONDS,
                ];
                Session::set(self::ENROLLMENT, $pending);
            }

            $local = in_array($_ENV['APP_ENV'] ?? '', ['local', 'dev'], true);
            $issuer = $local ? 'Portal3 Local' : 'Portal3';
            $account = str_replace(':', '-', $user->usuario) . ' (' . strtoupper(substr($pending['id'], 0, 6)) . ')';
            JsonResponse::success('Vincula tu aplicación de autenticación.', [
                'configuracion_id' => $pending['id'],
                'next_request_after' => $nextRequest,
                'emisor' => $issuer,
                'cuenta' => $account,
                'clave' => TwoFactorAuth::setupKey($pending['secret']),
                'qr' => class_exists(\XMLWriter::class)
                    ? 'data:image/svg+xml;base64,' . base64_encode(TwoFactorAuth::getQrCodeImage($pending['secret'], $issuer, $account))
                    : null,
            ]);
        } catch (Throwable) {
            Logger::error('Error al preparar la autenticación en dos pasos.');
            JsonResponse::serverError('No se pudo preparar la autenticación en dos pasos.');
        }
    }

    public function activar(): void
    {
        try {
            $id = $this->authorizeSettings();
            $input = Request::jsonInput('codigo');
            $code = is_string($input) && strlen($input) <= 16 ? preg_replace('/\s+/', '', $input) : '';
            if (preg_match('/\A[0-9]{6}\z/', $code) !== 1) {
                JsonResponse::error('Ingresa los seis dígitos de la aplicación de autenticación.', 422);
            }

            $user = Auth::user();
            $pending = $user ? $this->currentEnrollment($user) : null;
            if ($pending === null || Request::jsonInput('configuracion_id') !== $pending['id']) {
                JsonResponse::error('La configuración cambió o venció. Vuelve a abrirla para escanear el QR vigente.', 422, ['reiniciar' => true]);
            }

            $this->limitSettings('two-factor-enrollment-check', $id);
            $codes = TwoFactorService::activate($id, $pending['version'], $pending['secret'], $code);
            $this->endSession();
            JsonResponse::success('Autenticación en dos pasos activada.', ['codigos_respaldo' => $codes]);
        } catch (DomainException $exception) {
            JsonResponse::error($exception->getMessage(), 422);
        } catch (Throwable) {
            Logger::error('Error al activar la autenticación en dos pasos.');
            JsonResponse::serverError('No se pudo activar la autenticación en dos pasos.');
        }
    }

    public function desactivar(): void
    {
        try {
            $this->authorizeSettings();
            $user = Auth::user();
            if (!$user) {
                JsonResponse::unauthorized();
            }
            $verification = new TwoFactorRecoveryService();
            $context = $verification->revocationContext($user, Session::get('two_factor_verification', []));
            $action = Request::jsonInput('accion');
            if ($action === 'metodos') {
                JsonResponse::success('Elige cómo confirmar la revocación.', ['metodos' => $verification->revocationMethods($context)]);
            }
            $input = Request::jsonInput('canal');
            $channel = is_string($input) ? $input : '';
            if ($action === 'enviar') {
                $nextRequest = $verification->sendCode($context, $channel, password: $this->currentPassword());
                JsonResponse::success('Enviamos un código para confirmar la revocación.', ['next_request_after' => $nextRequest]);
            }
            if ($action !== 'confirmar' || !in_array($channel, ['correo', 'telegram', 'respaldo'], true)) {
                JsonResponse::error('Elige un método para confirmar la revocación.', 422);
            }
            $password = $this->currentPassword();
            $code = Request::jsonInput('codigo');
            if (!is_string($code) || trim($code) === '' || strlen($code) > 16) {
                JsonResponse::error('Ingresa el código para confirmar la revocación.', 422);
            }
            $updated = $verification->revokeAuthenticator($context, $channel, $password, trim($code));
            $this->endSession();
            $verification->notifyRevocation($updated);
            JsonResponse::success('Verificación en dos pasos desactivada. Vuelve a iniciar sesión con tu contraseña.');
        } catch (RateLimitException $exception) {
            JsonResponse::tooManyRequests('La verificación alcanzó el límite de solicitudes.', $exception->retryAfter);
        } catch (DomainException $exception) {
            $status = $exception->getCode() ?: 422;
            JsonResponse::error($exception->getMessage(), $status, ['caducado' => $status === 410]);
        } catch (Throwable) {
            Logger::error('Error al revocar el autenticador.');
            JsonResponse::serverError('No se pudo revocar el autenticador.');
        }
    }

    private function authorizeSettings(): int
    {
        header('Cache-Control: private, no-store');
        $id = Auth::id();
        if ($id === null) {
            JsonResponse::unauthorized();
        }
        if (!TwoFactorService::isAvailable()) {
            JsonResponse::error('La autenticación en dos pasos aún no está habilitada en este entorno.', 503);
        }

        $this->limitSettings('two-factor-settings', $id);
        return $id;
    }

    private function limitSettings(string $type, int $userId): int
    {
        $limit = RateLimiter::consume($type, (string) $userId, 'perfil');
        if ($limit['storage_failed']) {
            JsonResponse::error('La configuración de 2FA no está disponible en este momento.', 503);
        }
        if (!$limit['allowed']) {
            JsonResponse::tooManyRequests('La configuración de 2FA alcanzó el límite de solicitudes.', $limit['retry_after']);
        }
        return $limit['next_request_after'];
    }

    private function currentPassword(): string
    {
        $password = Request::jsonInput('password_actual');
        if (!is_string($password) || $password === '') {
            JsonResponse::error('Ingresa tu contraseña actual.', 422);
        }

        return $password;
    }

    private function currentEnrollment(Usuario $user): ?array
    {
        $pending = Session::get(self::ENROLLMENT);
        if (
            !is_array($pending) || !isset($pending['id'], $pending['expires'], $pending['secret'])
            || ($pending['user_id'] ?? null) !== (int) $user->id
            || ($pending['version'] ?? null) !== (int) $user->auth_version || $pending['expires'] <= time()
        ) {
            Session::remove(self::ENROLLMENT);
            return null;
        }

        return $pending;
    }

    private function endSession(): void
    {
        $this->tokens->forgetCookies();
        SessionService::logout();
    }
}
