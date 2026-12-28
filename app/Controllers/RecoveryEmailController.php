<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\JsonResponse;
use App\Core\Logger;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Session;
use App\Models\Usuario;
use App\Services\EmailService;
use App\Services\RecoveryEmailService;
use App\Services\SessionService;
use DomainException;
use Throwable;

final class RecoveryEmailController
{
    private const PENDING = 'recovery_email_verification';

    public function __construct(private RecoveryEmailService $recovery) {}

    public function send(): void
    {
        $user = $this->authorize('recovery-email-send', $nextRequest);
        $address = Request::jsonInput('correo');
        if (!is_string($address) || strlen($address) > 254) {
            JsonResponse::error('Escribe un correo electrónico válido.', 422);
        }
        $password = $this->currentPassword();

        try {
            $pending = $this->recovery->prepare($user, $address, $password, new EmailService());
            Session::set(self::PENDING, $pending);
            JsonResponse::success('Revisa tu correo e ingresa el código de verificación.', ['next_request_after' => $nextRequest]);
        } catch (DomainException $exception) {
            // La operación contiene validaciones esperadas (por ejemplo,
            // contraseña incorrecta o correo no disponible). Se devuelve como
            // resultado de la petición para que la interfaz lo muestre sin
            // generar un error HTTP en la consola del navegador.
            JsonResponse::custom([
                'success' => false,
                'type' => JsonResponse::TYPE_VALIDATION,
                'message' => $exception->getMessage(),
            ]);
        } catch (Throwable) {
            Logger::error('No se pudo iniciar la verificación del correo de recuperación.');
            JsonResponse::serverError('No fue posible enviar el código de verificación.');
        }
    }

    public function verify(): void
    {
        $user = $this->authorize('recovery-email-verify');
        $code = Request::jsonInput('codigo');
        $pending = Session::get(self::PENDING);
        if (!is_string($code) || strlen($code) > 48 || !is_array($pending)) {
            JsonResponse::error('Solicita un código de verificación vigente.', 422);
        }

        try {
            if (!$this->recovery->confirm((int) $user->id, $pending, $code)) {
                JsonResponse::error('El código no coincide o ya venció. Revísalo o solicita uno nuevo.', 422);
            }
            RateLimiter::clear('recovery-email-send', (string) $user->id, 'perfil');
            RateLimiter::clear('recovery-email-verify', (string) $user->id, 'perfil');
            Session::remove(self::PENDING);
            JsonResponse::success('Correo verificado. Ya puedes usarlo para recuperar tu contraseña.', [
                'correo' => $pending['address'],
            ]);
        } catch (DomainException $exception) {
            JsonResponse::error($exception->getMessage(), 422);
        } catch (Throwable) {
            Logger::error('No se pudo confirmar el correo de recuperación.');
            JsonResponse::serverError('No fue posible verificar el correo en este momento.');
        }
    }

    public function revoke(): void
    {
        $user = $this->authorize('recovery-email-revoke');
        $password = $this->currentPassword();
        try {
            $this->recovery->revoke($user, $password);
            Session::remove(self::PENDING);
            Logger::info('Correo de recuperación revocado.', ['usuario_id' => (int) $user->id]);
            JsonResponse::success('Correo revocado. Ya no podrá usarse para recuperar tu contraseña.');
        } catch (DomainException $exception) {
            JsonResponse::error($exception->getMessage(), 422);
        } catch (Throwable) {
            Logger::error('No se pudo revocar el correo de recuperación.');
            JsonResponse::serverError('No fue posible revocar el correo en este momento.');
        }
    }

    private function currentPassword(): string
    {
        $password = Request::jsonInput('password_actual');
        if (!is_string($password) || $password === '' || strlen($password) > 128) {
            JsonResponse::error('Ingresa tu contraseña actual.', 422);
        }
        return $password;
    }

    private function authorize(string $limitType, ?int &$nextRequest = null): Usuario
    {
        header('Cache-Control: private, no-store');
        $user = Auth::user();
        if ($user === null || (int) $user->estatus !== 0) {
            JsonResponse::unauthorized();
        }
        if ($user->hasAuthenticator() && SessionService::usedAlternativeTwoFactor()) {
            JsonResponse::forbidden('Para cambiar tu correo de recuperación, vuelve a iniciar sesión con tu autenticador o un código de respaldo.');
        }
        if (!RecoveryEmailService::isAvailable($user)) {
            JsonResponse::error('La verificación de correo aún no está habilitada en este entorno.', 503);
        }

        $limit = RateLimiter::consume($limitType, (string) $user->id, 'perfil');
        if ($limit['storage_failed']) {
            JsonResponse::error('La verificación de correo no está disponible en este momento.', 503);
        }
        if (!$limit['allowed']) {
            JsonResponse::tooManyRequests('Llegaste al límite de verificación por correo.', $limit['retry_after']);
        }
        $nextRequest = $limit['next_request_after'];
        return $user;
    }
}
