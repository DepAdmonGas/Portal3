<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\CsrfToken;
use App\Core\JsonResponse;
use App\Core\Logger;
use App\Core\PasswordValidator;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Session;
use App\Core\View;
use App\Services\AssistedRecoveryService;
use App\Services\SessionService;
use App\Services\TelegramService;
use App\Services\TokenService;
use Throwable;

final class PasswordRecoveryController
{
    public function __construct(
        private AssistedRecoveryService $recovery,
        private TelegramService $telegram,
        private TokenService $tokens
    ) {}

    public function assistedForm(): void
    {
        $this->renderRecovery('canjear-contrasena', 'Recuperación asistida', true);
    }

    public function loginForm(): void
    {
        $this->renderRecovery('recuperar-contrasena', 'Recuperar contraseña');
    }

    public function requestLoginCode(): void
    {
        $this->setPrivacyHeaders();
        $username = $this->normalizeUsername(Request::jsonInput('usuario'));
        if ($username === '') {
            JsonResponse::validation('Ingresa un nombre de usuario válido.');
        }

        // Responde antes de consultar la cuenta para que la confirmación sea la misma en todos los casos.
        $response = json_encode([
            'success' => true,
            'type' => JsonResponse::TYPE_SUCCESS,
            'message' => 'Si vinculaste Telegram, revisa el chat de Portal3. Si verificaste tu correo, revisa también la bandeja de entrada y la carpeta de spam. El código vence en 15 minutos.',
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        http_response_code(202);
        header('Content-Type: application/json; charset=UTF-8');
        header('Content-Length: ' . strlen($response));
        ignore_user_abort(true);
        session_write_close();
        echo $response;
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } else {
            if (((ob_get_status()['flags'] ?? 0) & PHP_OUTPUT_HANDLER_FLUSHABLE) !== 0) {
                ob_flush();
            }
            flush();
        }

        try {
            $limit = RateLimiter::consume('login-recovery-request', 'solicitud');
            if ($limit['allowed'] && !$limit['storage_failed']) {
                $this->recovery->sendLoginCode($username, $this->telegram);
            }
        } catch (Throwable) {
            Logger::error('No se pudo procesar una solicitud de recuperación desde Login.');
        }
    }

    public function loginRedemptionForm(): void
    {
        $this->renderRecovery('canjear-contrasena', 'Establecer una contraseña nueva');
    }

    public function redeemAssistedCode(): void
    {
        $this->redeemCode(true);
    }

    public function redeemLoginCode(): void
    {
        $this->redeemCode(false);
    }

    private function redeemCode(bool $isAssisted): void
    {
        $this->setPrivacyHeaders();

        try {
            $limit = RateLimiter::consume($isAssisted ? 'assisted-recovery' : 'login-recovery-redeem', 'canje');
            if ($limit['storage_failed']) {
                JsonResponse::error('El canje está temporalmente limitado. Inténtalo más tarde.', 503);
            }
            if (!$limit['allowed']) {
                JsonResponse::send([
                    'success' => false,
                    'type' => JsonResponse::TYPE_ERROR,
                    'message' => 'El canje está temporalmente limitado. Inténtalo más tarde.',
                ], 429, ['Retry-After' => (string) $limit['retry_after']]);
            }

            $username = $isAssisted ? '' : $this->normalizeUsername(Request::jsonInput('usuario'));
            $code = Request::jsonInput('codigo');
            $password = Request::jsonInput('password');
            $confirmation = Request::jsonInput('password_confirmacion');
            $errors = [];
            if (!$isAssisted && $username === '') {
                $errors['usuario'] = 'Ingresa un nombre de usuario válido.';
            }
            if (!is_string($code) || strlen($code) > 48 || !preg_match('/\A[0-9a-f]{32}\z/i', trim($code))) {
                $errors['codigo'] = 'Ingresa el código de recuperación de 32 caracteres.';
            }
            $passwordErrors = is_string($password)
                ? PasswordValidator::validate($password)['errors']
                : ['Ingresa una contraseña nueva.'];
            if ($passwordErrors !== []) {
                $errors['password'] = $passwordErrors[0];
            }
            if (!is_string($confirmation) || $confirmation === '' || $password !== $confirmation) {
                $errors['password_confirmacion'] = 'La confirmación debe coincidir con la contraseña nueva.';
            }
            if ($errors !== []) {
                JsonResponse::validation(reset($errors), $errors);
            }

            $redeemed = $isAssisted
                ? $this->recovery->redeem($code, $password)
                : $this->recovery->redeemLoginCode($username, $code, $password);
            if (!$redeemed) {
                if ($isAssisted) {
                    $message = 'El código no es válido, ya se usó o venció. Si necesitas otro, solicítalo a un administrador.';
                    JsonResponse::validation($message, ['codigo' => $message]);
                }

                $message = 'Verifica tu usuario y el código de recuperación. Si el código venció, solicita uno nuevo.';
                JsonResponse::validation($message, ['usuario' => $message, 'codigo' => $message]);
            }

            $this->finishRedemption();
            JsonResponse::success('Contraseña actualizada.');
        } catch (Throwable) {
            Logger::error('No se pudo completar un canje de recuperación de contraseña.');
            JsonResponse::serverError('No fue posible completar el canje. Inténtalo más tarde.');
        }
    }

    private function renderRecovery(string $view, string $title, bool $isAssisted = false): void
    {
        $this->setPrivacyHeaders();
        View::render('login/' . $view, [
            'title' => $title,
            'isAssisted' => $isAssisted,
            'csrfToken' => CsrfToken::token(),
            'links' => ['css/recuperacion-contrasena.css', 'css/login-verificar.css?v=9'],
            'scripts' => [
                'js/core/notify.js?v=1.2',
                'js/login/' . $view . '.init.js?v=2',
            ],
        ], 'auth');
    }

    private function finishRedemption(): void
    {
        $this->tokens->forgetCookies();
        SessionService::restartAsGuest();
        Session::set('password_recovery_completed', true);
    }

    private function normalizeUsername(mixed $username): string
    {
        return is_string($username) && strlen($username) <= 255 ? trim($username) : '';
    }

    private function setPrivacyHeaders(): void
    {
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
    }
}
