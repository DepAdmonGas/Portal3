<?php

namespace App\Controllers;

use App\Core\View;
use App\Core\CsrfToken;
use App\Core\Logger;
use App\Core\Request;
use App\Core\JsonResponse;
use App\Core\RateLimiter;
use App\Core\Session;
use App\Services\AuthenticationService;
use App\Services\TokenService;
use App\Services\TwoFactorRecoveryService;

use DomainException;
use Throwable;

class LoginController
{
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
            'scripts' => [
                '/js/login/actions-login.init.js?v=3.2.0',
            ]
        ];

        View::render('login/index', $data, 'auth');
    }


    public function login()
    {
        try {

            $usuario = (string) Request::jsonInput('usuario', '');
            $limit = RateLimiter::consume('login', $usuario);

            if (!$limit['allowed']) {
                JsonResponse::send([
                    'success' => false,
                    'type' => 'rate_limit_exceeded',
                    'message' => 'Demasiadas solicitudes. Intente más tarde.',
                ], 429, ['Retry-After' => (string) $limit['retry_after']]);
            }


            $result = $this->authenticationService->login(
                $usuario,
                Request::jsonInput('password')
            );


            if ($result->type === 'success') {

                RateLimiter::clear('login', $usuario);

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

            JsonResponse::error(
                '¡Usuario o contraseña Incorrectos!'
            );
        } catch (Throwable $e) {

            Logger::critical($e);

            JsonResponse::error('¡Usuario o contraseña Incorrectos!');
        }
    }

    public function twoFactorForm(): void
    {
        header('Cache-Control: private, no-store');
        if (!$this->authenticationService->hasPendingTwoFactor()) {
            header('Location: /login');
            exit;
        }

        $recovery = $this->twoFactorRecovery->progress(null);
        try {
            $context = $this->authenticationService->twoFactorRecoveryContext();
            if ($context !== null) {
                $recovery = $this->twoFactorRecovery->progress($context);
            }
        } catch (Throwable) {
            Logger::error('No fue posible consultar los medios de recuperación del autenticador.');
        }
        View::render('login/verificar', [
            'title' => 'Verificación en dos pasos · Portal3',
            'csrfToken' => CsrfToken::token(),
            'recovery' => $recovery,
            'links' => ['css/login-verificar.css?v=9'],
            'scripts' => ['js/login/verificar.init.js?v=5'],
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
                $channel = Request::jsonInput('canal');
                $this->twoFactorRecovery->sendCode($context, is_string($channel) ? $channel : '');
                JsonResponse::success('Enviamos el código de verificación.');
            }
            if ($action === 'confirmar') {
                $result = $this->authenticationService->verifyPendingChannel($this->twoFactorRecovery, $code);
                if ($result->type === 'success') {
                    JsonResponse::success($result->message, $result->data);
                }
                JsonResponse::error($result->message, $result->status, ['caducado' => $result->type === 'two_factor_expired']);
            }
            JsonResponse::error('La acción de recuperación no es válida.', 422);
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
            ], $result->status);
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
