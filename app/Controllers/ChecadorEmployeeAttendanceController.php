<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Breadcrumb;
use App\Core\CsrfToken;
use App\Core\JsonResponse;
use App\Core\Request;
use App\Core\View;
use App\Models\Usuario;
use App\Services\ChecadorEmployeeRemoteAttendanceService;
use App\Services\ChecadorLocalDiagnosticTrace;
use Throwable;

/** Employee-owned remote attendance page and CSRF-protected capture commands. */
final class ChecadorEmployeeAttendanceController extends BaseController
{
    private const BASE = '/mi-asistencia';

    public function index(): void
    {
        ChecadorLocalDiagnosticTrace::begin('GET', self::BASE);
        ChecadorLocalDiagnosticTrace::log('personal_request_controller_reached', [
            'authenticated_actor_id' => (int) (Auth::id() ?? 0),
        ]);
        $user = Auth::user();
        if (!$user instanceof Usuario || (int) $user->id < 1) {
            ChecadorLocalDiagnosticTrace::log('personal_request_denied', [
                'authenticated_actor_id' => (int) (Auth::id() ?? 0), 'decision' => 'authenticated_user_missing',
                'http_status' => 401,
            ]);
            header('Location: /login', true, 303);
            return;
        }
        $page = (new ChecadorEmployeeRemoteAttendanceService())->page((int) $user->id);
        if (empty($page['ok'])) {
            $code = (string) ($page['code'] ?? 'context_unavailable');
            $status = self::pageFailureStatus($code);
            ChecadorLocalDiagnosticTrace::log('personal_request_denied', [
                'authenticated_actor_id' => (int) (Auth::id() ?? 0), 'controller_user_id' => (int) $user->id,
                'decision' => $code, 'http_status' => $status,
            ]);
            http_response_code($status);
            if ($status === 403) {
                View::renderPartial('errors/403');
            } else {
                View::renderPartial('errors/503');
            }
            return;
        }
        ChecadorLocalDiagnosticTrace::log('personal_request_allowed', [
            'authenticated_actor_id' => (int) (Auth::id() ?? 0), 'controller_user_id' => (int) $user->id,
            'worker_id' => (int) ($page['worker_id'] ?? 0), 'workplace_id' => (int) ($page['workplace_id'] ?? 0),
            'identity_id' => (int) ($page['identity_id'] ?? 0), 'authorization_state' => (string) ($page['authorization_state'] ?? 'UNAVAILABLE'),
            'telegram_state' => (string) ($page['telegram_state'] ?? 'UNAVAILABLE'),
            'capture_ready' => !empty($page['can_capture']),
        ]);

        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('Mi asistencia', '');
        View::render('home/mi-asistencia', [
            'title' => 'Mi asistencia',
            'localDate' => (string) $page['local_date'],
            'localDateTime' => (string) ($page['local_datetime'] ?? ''),
            'serverNowUtc' => (string) ($page['server_now_utc'] ?? ''),
            'workerName' => (string) ($page['worker_name'] ?? ''),
            'workplaceName' => (string) $page['workplace_name'],
            'timezone' => (string) $page['timezone'],
            'telegramState' => (string) $page['telegram_state'],
            'authorizationState' => (string) ($page['authorization_state'] ?? 'NONE'),
            'pendingRequirements' => is_array($page['pending_requirements'] ?? null) ? $page['pending_requirements'] : [],
            'readyForCapture' => !empty($page['ready_for_capture']),
            'captureEnabled' => !empty($page['capture_enabled']),
            'canCapture' => !empty($page['can_capture']),
            'schedule' => is_array($page['schedule'] ?? null) ? $page['schedule'] : [],
            'latestMark' => is_array($page['latest_mark'] ?? null) ? $page['latest_mark'] : null,
            'history' => is_array($page['history'] ?? null) ? $page['history'] : [],
            'todayMarks' => is_array($page['today_marks'] ?? null) ? $page['today_marks'] : [],
            'historyAvailable' => !empty($page['history_available']),
            'csrfToken' => CsrfToken::token(),
            'baseUrl' => self::BASE,
            'scripts' => ['js/home/mi-asistencia.init.js'],
            'links' => ['css/home/mi-asistencia.css'],
            'help' => false,
        ], 'main');
    }

    private static function pageFailureStatus(string $code): int
    {
        return match ($code) {
            'permission_denied', 'identity_unavailable', 'worker_unavailable', 'workplace_unavailable' => 403,
            default => 503,
        };
    }

    public function createOperation(): never
    {
        $payload = self::payload(['idempotency_key']);
        self::requireCsrf($payload);
        $key = self::idempotencyKey($payload['idempotency_key'] ?? null);
        if ($key === null) self::fail('invalid_request', 422, 'Actualiza la página e inténtalo nuevamente.');
        $user = self::activeUser();
        $result = (new ChecadorEmployeeRemoteAttendanceService())->createOperation($user, $key);
        self::send($result);
    }

    public function issueChallenge(): never
    {
        $payload = self::payload(['operation_uuid', 'idempotency_key']);
        self::requireCsrf($payload);
        $uuid = is_string($payload['operation_uuid'] ?? null) ? trim($payload['operation_uuid']) : '';
        $key = self::idempotencyKey($payload['idempotency_key'] ?? null);
        if (!self::isUuid($uuid) || $key === null) self::fail('invalid_request', 422, 'No se pudo validar la solicitud de código.');
        $result = (new ChecadorEmployeeRemoteAttendanceService())->issueChallenge(self::activeUser(), $uuid, $key);
        self::send($result);
    }

    public function confirm(): never
    {
        $payload = self::payload(['operation_uuid', 'code', 'idempotency_key']);
        self::requireCsrf($payload);
        $uuid = is_string($payload['operation_uuid'] ?? null) ? trim($payload['operation_uuid']) : '';
        $code = is_string($payload['code'] ?? null) ? trim($payload['code']) : '';
        $key = self::idempotencyKey($payload['idempotency_key'] ?? null);
        if (!self::isUuid($uuid) || preg_match('/\A[0-9]{8}\z/D', $code) !== 1 || $key === null) {
            self::fail('invalid_request', 422, 'Escribe el código de ocho dígitos enviado por Telegram.');
        }
        $result = (new ChecadorEmployeeRemoteAttendanceService())->confirm(self::activeUser(), $uuid, $code, $key);
        self::send($result);
    }

    public function result(): never
    {
        $payload = self::payload(['operation_uuid', 'idempotency_key']);
        self::requireCsrf($payload);
        $uuid = is_string($payload['operation_uuid'] ?? null) ? trim($payload['operation_uuid']) : '';
        $key = self::idempotencyKey($payload['idempotency_key'] ?? null);
        if (!self::isUuid($uuid) || $key === null) self::fail('invalid_request', 422, 'No se pudo consultar el resultado.');
        self::send((new ChecadorEmployeeRemoteAttendanceService())->result(self::activeUser(), $uuid, $key));
    }

    private static function activeUser(): Usuario
    {
        $user = Auth::user();
        if (!$user instanceof Usuario || (int) $user->id < 1) self::fail('unauthenticated', 401, 'La sesión venció. Inicia sesión nuevamente.');
        return $user;
    }

    private static function payload(array $allowed): array
    {
        $json = Request::json();
        $payload = $json !== [] ? $json : Request::all();
        if (array_diff(array_keys($payload), array_merge($allowed, ['_csrf_token'])) !== []) {
            self::fail('invalid_request', 422, 'La solicitud contiene campos no permitidos.');
        }
        return $payload;
    }

    private static function requireCsrf(array $payload): void
    {
        $token = trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $payload['_csrf_token'] ?? ''));
        if ($token === '' || !CsrfToken::validate($token)) self::fail('csrf_invalid', 419, 'La sesión venció. Actualiza la página.');
    }

    private static function idempotencyKey(mixed $value): ?string
    {
        if (!is_string($value)) return null;
        $key = trim($value);
        return preg_match('/\A[A-Za-z0-9._~-]{16,128}\z/D', $key) === 1 ? $key : null;
    }

    private static function isUuid(string $value): bool
    {
        return preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/iD', $value) === 1;
    }

    private static function send(array $result): never
    {
        if (!empty($result['ok'])) {
            JsonResponse::send(['success' => true] + ($result['data'] ?? []), 200, ['Cache-Control' => 'private, no-store']);
        }
        $code = (string) ($result['code'] ?? 'capture_unavailable');
        $status = match ($code) {
            'permission_denied', 'remote_authorization_unavailable', 'identity_unavailable', 'worker_unavailable',
            'workplace_unavailable', 'telegram_unavailable', 'telegram_ambiguous', 'telegram_binding_changed', 'schedule_unavailable' => 403,
            'operation_rate_limit', 'challenge_rate_limit', 'challenge_limit' => 429,
            'telegram_delivery_failed' => 503,
            'capture_unavailable', 'context_unavailable', 'timezone_unavailable' => 503,
            default => 422,
        };
        $message = match ($code) {
            'telegram_unavailable' => 'Vincula y verifica Telegram desde Perfil antes de registrar asistencia remota.',
            'telegram_ambiguous' => 'Telegram aparece vinculado a más de una cuenta. Revisa la vinculación en Perfil; no se modificaron asociaciones automáticamente.',
            'telegram_binding_changed' => 'La vinculación de Telegram cambió. Solicita un código nuevo.',
            'schedule_unavailable' => 'Hoy no hay un horario laboral M03 vigente verificado para esta identidad.',
            'telegram_delivery_failed' => 'No se pudo entregar el código. No se mostró en esta pantalla; espera un momento e inténtalo de nuevo.',
            'operation_rate_limit', 'challenge_rate_limit', 'challenge_limit' => 'Se alcanzó el límite de solicitudes de asistencia. Espera antes de volver a intentarlo.',
            'capture_unavailable' => 'El servicio de registro de asistencia no está disponible temporalmente. Intenta nuevamente en unos minutos o comunícate con Sistemas.',
            'remote_authorization_unavailable', 'identity_unavailable', 'worker_unavailable', 'workplace_unavailable' => 'La identidad laboral o autorización ya no está vigente.',
            'csrf_invalid' => 'La sesión venció. Actualiza la página.',
            default => 'No fue posible completar la marcación. Vuelve a intentarlo.',
        };
        JsonResponse::send(['success' => false, 'code' => $code, 'message' => $message], $status, ['Cache-Control' => 'private, no-store']);
    }

    private static function fail(string $code, int $status, string $message): never
    {
        JsonResponse::send(['success' => false, 'code' => $code, 'message' => $message], $status, ['Cache-Control' => 'private, no-store']);
    }
}
