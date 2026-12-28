<?php

namespace App\Middleware;


use App\Core\Session;
use App\Core\Cookie;
use App\Services\ChecadorLocalDiagnosticTrace;
use App\Services\LimitedPortalAccountAccessService;
use App\Services\TokenService;

class AuthMiddleware
{
    private TokenService $tokenService;


    public function __construct(
        TokenService $tokenService
    ) {

        $this->tokenService = $tokenService;
    }


    public function handle(): void
    {
        $personalTrace = ChecadorLocalDiagnosticTrace::begin('GET', '/mi-asistencia') !== null;
        $scheduleTrace = ChecadorLocalDiagnosticTrace::begin('POST',
            '/departamento-operativo/recursos-humanos/checador/asistencia-remota/horario') !== null;
        $traceName = $personalTrace ? 'personal_request' : ($scheduleTrace ? 'schedule_request' : null);
        $payload = $this->tokenService->validateAccessToken();

        if (!$payload) {

            $user = $this->tokenService->refresh();

            if (!$user) {
                if ($traceName !== null) ChecadorLocalDiagnosticTrace::log($traceName . '_middleware_denied', [
                    'decision' => 'authentication_required', 'authenticated_actor_id' => 0, 'http_status' => 303]);
                $this->redirectLogin();
            }

            $payload = $this->tokenService->validateAccessToken();

            if (!$payload) {
                if ($traceName !== null) ChecadorLocalDiagnosticTrace::log($traceName . '_middleware_denied', [
                    'decision' => 'authentication_required', 'authenticated_actor_id' => 0, 'http_status' => 303]);
                $this->redirectLogin();
            }
        }

        if ((int) (Session::get('usuario')['id'] ?? 0) !== (int) $payload->sub) {
            if ($traceName !== null) ChecadorLocalDiagnosticTrace::log($traceName . '_middleware_denied', [
                'decision' => 'session_payload_mismatch',
                'authenticated_actor_id' => (int) (Session::get('usuario')['id'] ?? 0), 'http_status' => 303,
            ]);
            $this->redirectLogin();
        }

        $userId = (int) $payload->sub;
        $accountKind = LimitedPortalAccountAccessService::accountKind($userId);
        $limitedPathAllowed = $accountKind !== 'limited' || LimitedPortalAccountAccessService::allowsLimitedPath(
            $userId,
            (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            (string) ($_SERVER['REQUEST_URI'] ?? '/')
        );
        if ($traceName !== null) ChecadorLocalDiagnosticTrace::log($accountKind === 'unavailable' || !$limitedPathAllowed
            ? $traceName . '_middleware_denied' : $traceName . '_middleware_allowed', [
                'authenticated_actor_id' => $userId,
                'account_kind' => $accountKind,
                'limited_path_allowed' => $limitedPathAllowed,
                'http_status' => $accountKind === 'unavailable' ? 503 : (!$limitedPathAllowed ? 403 : 200),
            ]);
        if ($accountKind === 'unavailable') {
            http_response_code(503);
            header('Cache-Control: no-store');
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => 'No se pudo verificar el perfil de acceso. Inténtalo de nuevo.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($accountKind === 'limited'
            && !$limitedPathAllowed) {
            http_response_code(403);
            header('Cache-Control: no-store');
            $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
            if ($method === 'GET' && str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html')) {
                header('Content-Type: text/html; charset=utf-8');
                echo '<!doctype html><html lang="es"><meta charset="utf-8"><title>Acceso restringido</title><body><p>Esta cuenta solo tiene acceso a Home, Mi asistencia y Perfil.</p></body></html>';
            } else {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'message' => 'Esta cuenta solo tiene acceso a Home, Mi asistencia y Perfil.'], JSON_UNESCAPED_UNICODE);
            }
            exit;
        }

        Session::set(
            'LAST_ACTIVITY',
            time()
        );

        if ($payload && ($payload->exp - time()) < 600) {

            $user = $this->tokenService->activeUserForPayload($payload);

            if (!$user) {
                $this->redirectLogin();
            }

            $this->tokenService->refreshAccessToken($user);
        }
    }

    private function redirectLogin(): void
    {

        $method =
            $_SERVER['REQUEST_METHOD'] ?? 'GET';



        Session::destroy();



        Cookie::forget(
            'token'
        );


        Cookie::forget(
            'refresh_token'
        );



        if (
            in_array(
                $method,
                [
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH'
                ]
            )
        ) {

            header(
                'Content-Type: application/json'
            );


            http_response_code(401);


            echo json_encode([
                'success' => false,
                'message' =>
                'Sesión no válida. Por favor inicie sesión nuevamente.'
            ]);


            exit;
        }



        header(
            'Location: /login'
        );

        exit;
    }
}
