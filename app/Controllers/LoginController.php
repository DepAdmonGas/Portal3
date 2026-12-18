<?php

namespace App\Controllers;

use App\Core\View;
use App\Core\CsrfToken;
use App\Core\Logger;
use App\Core\Request;
use App\Core\JsonResponse;
use App\Core\RateLimitException;
use App\Core\RateLimiter;
use App\Core\Session;
use App\Services\AuthenticationService;
use App\Services\TokenService;
use App\Services\TwoFactorRecoveryService;

use DomainException;
use Throwable;

class LoginController
{
    private const LOGIN_WAIT_SUBJECT = 'login_wait_subject';

    private AuthenticationService $authenticationService;
    private TokenService $tokenService;


    public function __construct(
        AuthenticationService $authenticationService,
        TokenService $tokenService,
        private TwoFactorRecoveryService $twoFactorRecovery
    ) {
        $this->authenticationService = $authenticationService;
        $this->tokenService = $tokenService;
    }


    public function index()
    {
        header('Cache-Control: private, no-store');
        $this->authenticationService->cancelPendingTwoFactor();
        $recoveryCompleted = Session::pull('password_recovery_completed', false);
        $data = [
            'title' => 'Login Portal3',
            'recoveryCompleted' => $recoveryCompleted,
            'loginWait' => $this->loginWait(),
            'scripts' => [
                '/js/login/actions-login.init.js?v=3.4.1',
            ]
        ];

        View::render('login/index', $data, 'auth');
    }


    public function login()
    {
        try {

            $wait = $this->loginWait();
            if ($wait > 0) {
                $this->blockedLogin($wait);
            }

            $input = Request::jsonInput('usuario');
            $usuario = is_string($input) && strlen($input) <= 255 ? trim($input) : '';
            $nextRequest = 0;
            foreach ([['login-ip', 'acceso', null], ['login', $usuario, 'cuenta']] as [$type, $subject, $scope]) {
                $limit = RateLimiter::consume($type, $subject, $scope);
                if ($limit['storage_failed']) {
                    JsonResponse::error('El inicio de sesión no está disponible en este momento.', 503);
                }
                if ($type === 'login' && (!$limit['allowed'] || $limit['next_request_after'] > 0)) {
                    Session::set(self::LOGIN_WAIT_SUBJECT, $usuario);
                }
                if (!$limit['allowed']) {
                    $this->blockedLogin(max($nextRequest, $limit['retry_after']));
                }
                $nextRequest = max($nextRequest, $limit['next_request_after']);
            }


            $result = $this->authenticationService->login(
                $usuario,
                Request::jsonInput('password')
            );


            if ($result->type === 'success') {

                RateLimiter::clear('login', $usuario, 'cuenta');
                Session::remove(self::LOGIN_WAIT_SUBJECT);

                JsonResponse::success(
                    $result->message,
                    $result->data
                );

                return;
            }


            if ($result->type === 'two_factor_required') {

                JsonResponse::send([
                    'type' => $result->type,
                    'message' => $result->message,
                    ...$result->data
                ]);

                return;
            }

            // Las credenciales incorrectas son un resultado esperado del
            // formulario. Responder con 200 permite mostrar el aviso en la
            // página sin registrarlo como error HTTP en la consola.
            JsonResponse::custom([
                'success' => false,
                'type' => JsonResponse::TYPE_ERROR,
                'message' => '¡Usuario o contraseña Incorrectos!',
                'next_request_after' => $nextRequest,
            ]);
        } catch (Throwable $e) {

            Logger::critical($e);

            JsonResponse::error('¡Usuario o contraseña Incorrectos!');
        }
    }

    private function loginWait(): int
    {
        $ipWait = RateLimiter::remaining('login-ip', 'acceso');
        $subject = Session::get(self::LOGIN_WAIT_SUBJECT);
        if (!is_string($subject)) {
            return $ipWait;
        }

        $accountWait = RateLimiter::remaining('login', $subject, 'cuenta');
        if ($accountWait === 0) {
            Session::remove(self::LOGIN_WAIT_SUBJECT);
        }
        return max($ipWait, $accountWait);
    }

    private function blockedLogin(int $wait): never
    {
        JsonResponse::send([
            'success' => false,
            'type' => 'rate_limit_exceeded',
            'message' => RateLimiter::waitMessage($wait),
            'retry_after' => $wait,
        ], 429, ['Retry-After' => (string) $wait]);
    }

    public function twoFactorForm(): void
    {
        header('Cache-Control: private, no-store');
        $context = $this->authenticationService->twoFactorRecoveryContext();
        if ($context === null) {
            header('Location: /login');
            exit;
        }

        $recovery = $this->twoFactorRecovery->progress(null);
        try {
            $recovery = $this->twoFactorRecovery->progress($context);
        } catch (Throwable) {
            Logger::error('No fue posible consultar los medios de recuperación del autenticador.');
        }
        $userId = (string) $context['user']->id;
        $recovery['espera_envio'] = max(
            RateLimiter::remaining('two-factor-recovery-send', $userId, 'cuenta'),
            RateLimiter::remaining('login-two-factor-send-ip', 'enviar')
        );
        $recovery['espera_verificacion'] = max(
            RateLimiter::remaining('login-two-factor', $userId, 'cuenta'),
            RateLimiter::remaining('login-two-factor-ip', 'verificar')
        );
        View::render('login/verificar', [
            'title' => 'Verificación en dos pasos · Portal3',
            'csrfToken' => CsrfToken::token(),
            'recovery' => $recovery,
            'links' => ['css/login-verificar.css?v=9'],
            'scripts' => ['js/login/verificar.init.js?v=7'],
        ], 'auth');
    }

    public function recoverTwoFactor(): void
    {
        header('Cache-Control: private, no-store');
        try {
            $context = $this->authenticationService->twoFactorRecoveryContext();
            if ($context === null) {
                throw new DomainException('La verificación caducó. Vuelve a iniciar sesión.', 410);
            }

            $action = Request::jsonInput('accion');
            $code = Request::jsonInput('codigo');
            $code = is_string($code) ? trim($code) : '';
            if ($action === 'enviar') {
                $limit = RateLimiter::consume('login-two-factor-send-ip', 'enviar');
                if ($limit['storage_failed']) {
                    JsonResponse::error('El envío de códigos no está disponible en este momento.', 503);
                }
                if (!$limit['allowed']) {
                    throw new RateLimitException($limit['retry_after']);
                }
                $channel = Request::jsonInput('canal');
                try {
                    $nextRequest = $this->twoFactorRecovery->sendCode($context, is_string($channel) ? $channel : '');
                } catch (RateLimitException $error) {
                    throw new RateLimitException(max($error->retryAfter, $limit['next_request_after']));
                }
                JsonResponse::success('Enviamos el código de verificación.', [
                    'next_request_after' => max($nextRequest, $limit['next_request_after']),
                ]);
            }
            if ($action === 'confirmar') {
                $result = $this->authenticationService->verifyPendingChannel($this->twoFactorRecovery, $code);
                if ($result->type === 'success') {
                    JsonResponse::success($result->message, $result->data);
                }
                JsonResponse::send([
                    'success' => false,
                    'type' => $result->type,
                    'message' => $result->message,
                    'caducado' => $result->type === 'two_factor_expired',
                ] + $result->data, $result->status, isset($result->data['retry_after'])
                    ? ['Retry-After' => (string) $result->data['retry_after']]
                    : []);
            }
            JsonResponse::error('La acción de recuperación no es válida.', 422);
        } catch (RateLimitException $error) {
            JsonResponse::tooManyRequests('La verificación alcanzó el límite de solicitudes.', $error->retryAfter);
        } catch (DomainException $error) {
            $status = $error->getCode() ?: 422;
            if ($status === 410) {
                $this->authenticationService->cancelPendingTwoFactor();
            }
            JsonResponse::error($error->getMessage(), $status, ['caducado' => $status === 410]);
        } catch (Throwable) {
            Logger::error('No fue posible completar la recuperación del autenticador.');
            JsonResponse::serverError('No fue posible completar la recuperación. Inténtalo de nuevo.');
        }
    }

    public function verifyTwoFactor(): void
    {
        header('Cache-Control: private, no-store');
        try {
            $code = Request::jsonInput('codigo');
            $result = $this->authenticationService->verifyPendingTwoFactor(is_string($code) ? $code : '');
            if ($result->type === 'success') {
                JsonResponse::success($result->message, $result->data);
            }
            JsonResponse::send([
                'success' => false,
                'type' => $result->type,
                'message' => $result->message,
            ] + $result->data, $result->status, isset($result->data['retry_after'])
                ? ['Retry-After' => (string) $result->data['retry_after']]
                : []);
        } catch (Throwable) {
            Logger::error('No fue posible completar la verificación en dos pasos del inicio de sesión.');
            JsonResponse::serverError('No fue posible verificar el código. Inténtalo de nuevo.');
        }
    }


    public function refreshToken()
    {
        try {

            $result = $this->tokenService->refresh();


            if ($result->type === 'success') {

                JsonResponse::success(
                    $result->message,
                    $result->data
                );

                return;
            }


            JsonResponse::error(
                $result->message,
                $result->status
            );
        } catch (Throwable $e) {

            Logger::critical($e);

            JsonResponse::serverError();
        }
    }
}
