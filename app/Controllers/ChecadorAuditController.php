<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Breadcrumb;
use App\Core\CsrfToken;
use App\Core\JsonResponse;
use App\Core\View;
use App\Models\Usuario;
use App\Services\ChecadorAccessService;
use App\Services\ChecadorAuditSqlReadService;
use App\Services\ChecadorWeeklyScheduleService;
use App\Services\ModuleStationService;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Native Portal3 controller for Auditoría del Checador (Dirección de Operaciones).
 *
 * Strictly read-only SQL architecture:
 * - Reuses existing institutional authentication and ChecadorAccessService ACL (puesto 13 only).
 * - Does not create a new Auditor position or expand existing permissions.
 * - Rejects direct URL access and parameter manipulation outside authorized station/worker scope.
 * - Keeps browser URL clean using authenticated POST + CSRF JSON queries.
 */
final class ChecadorAuditController extends BaseController
{
    private const DIRECCION_OPERACIONES_PUESTO_ID = 13;
    private const DATA_URL = '/departamento-operativo/recursos-humanos/checador/auditoria/datos';
    private const DEFAULT_TIMEZONE = 'America/Mexico_City';

    private const ALLOWED_SECTIONS = [
        'summary',
        'attendance',
        'punch_detail',
        'journeys',
        'compliance',
        'devices',
        'history',
        'labor_file',
        'integrity_privacy',
        'workers',
    ];

    private const ALLOWED_EVENT_TYPES = [
        '',
        'incidences',
        'adjustments',
        'scheduling',
        'comodines',
        'configuration',
        'devices',
        'temporary_access',
    ];

    private const ALLOWED_CAPTURE_METHODS = ['', 'BIOMETRIC', 'PIN', 'TEMPORARY_CODE'];

    private const ALLOWED_REVIEW_STATES = [
        '',
        ChecadorAuditSqlReadService::STATE_NO_FINDINGS,
        ChecadorAuditSqlReadService::STATE_REVIEW_REQUIRED,
        ChecadorAuditSqlReadService::STATE_INSUFFICIENT,
        ChecadorAuditSqlReadService::STATE_PENDING_VALIDATION,
        ChecadorAuditSqlReadService::STATE_NOT_APPLICABLE,
        ChecadorAuditSqlReadService::STATE_UNAVAILABLE,
    ];

    /**
     * Server-side authorization gate reusing existing Portal3/Checador boundaries.
     *
     * @param callable():?object|null $userResolver
     * @param callable():array<string,mixed>|null $accessResolver
     * @return array{allowed:bool,status:int,reason:string,user:?object,access:array<string,mixed>,workplaces:array<int,array<string,mixed>>}
     */
    public static function evaluateAccess(
        ?callable $userResolver = null,
        ?callable $accessResolver = null
    ): array {
        $deny = static fn(int $status, string $reason): array => [
            'allowed' => false,
            'status' => $status,
            'reason' => $reason,
            'user' => null,
            'access' => [],
            'workplaces' => [],
        ];

        $user = $userResolver !== null ? $userResolver() : Auth::user();
        if ($user === null || (int) ($user->id ?? 0) < 1) {
            return $deny(401, 'unauthenticated');
        }

        $positionId = (int) ($user->id_puesto ?? 0);
        if ($positionId !== self::DIRECCION_OPERACIONES_PUESTO_ID) {
            return $deny(403, 'operations_direction_required');
        }

        $access = $accessResolver !== null ? $accessResolver() : ChecadorAccessService::authorize();
        if (empty($access['allowed'])) {
            return $deny(403, is_string($access['reason'] ?? null) ? $access['reason'] : 'checador_access_denied');
        }

        $workplaces = is_array($access['workplaces'] ?? null) ? $access['workplaces'] : [];
        if ($workplaces === []) {
            $workplaces = is_array($access['station_workplaces'] ?? null) ? $access['station_workplaces'] : [];
        }
        if ($workplaces === []) {
            return $deny(403, 'empty_station_scope');
        }

        return [
            'allowed' => true,
            'status' => 200,
            'reason' => 'ok',
            'user' => $user,
            'access' => $access,
            'workplaces' => $workplaces,
        ];
    }

    public function index(): void
    {
        $gate = self::evaluateAccess();
        if (!$gate['allowed']) {
            http_response_code($gate['status'] === 401 ? 401 : 403);
            View::renderPartial('errors/403');
            return;
        }

        $context = ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY);
        $selectedWorkplaceId = isset($context['id_estacion']) && $context['id_estacion'] !== null
            ? (int) $context['id_estacion']
            : null;
        $selectedDepartmentId = isset($context['id_depto']) && $context['id_depto'] !== null
            ? (int) $context['id_depto']
            : null;
        $selectedWorkplaceName = trim((string) ($context['nombre'] ?? ''));

        $todayLocal = (new DateTimeImmutable('now', new DateTimeZone(self::DEFAULT_TIMEZONE)))->format('Y-m-d');
        $weekStart = ChecadorWeeklyScheduleService::monday($todayLocal) ?? $todayLocal;

        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('Dirección de Operaciones', '/departamento-operativo');
        Breadcrumb::add('Recursos Humanos', '/departamento-operativo/recursos-humanos');
        Breadcrumb::add('Checador', '/departamento-operativo/recursos-humanos/checador');
        Breadcrumb::add('Auditoría del Checador', '');

        $initPath = PUBLIC_PATH . '/assets/js/departamento-operativo/2-recursos-humanos/checador.audit.init.js';
        $initVersion = @filemtime($initPath) ?: 1;

        View::render(
            'departamento-operativo/2-recursos-humanos/checador/audit',
            [
                'title' => 'Auditoría del Checador',
                'selectedWorkplaceId' => $selectedWorkplaceId,
                'selectedDepartmentId' => $selectedDepartmentId,
                'selectedWorkplaceName' => $selectedWorkplaceName,
                'nombreBadgeEstacion' => $selectedWorkplaceName !== '' ? $selectedWorkplaceName : 'Todas las estaciones',
                'todayLocal' => $todayLocal,
                'weekStart' => $weekStart,
                'auditDataUrl' => self::DATA_URL,
                'csrfToken' => CsrfToken::token(),
                'moduleStationKey' => ChecadorAccessService::MODULE_KEY,
                'moduleStationForceSelector' => true,
                'moduleStationPlaceholder' => 'Todas las estaciones',
                'links' => [],
                'scripts' => [
                    asset('js/core/module-station-selector.js'),
                    asset('js/departamento-operativo/2-recursos-humanos/checador.audit.init.js') . '?v=' . $initVersion,
                ],
            ],
            'departamento-operativo'
        );
    }

    /**
     * Authenticated read-only POST JSON endpoint serving all eight audit tabs.
     */
    public function data(): void
    {
        $gate = self::evaluateAccess();
        if (!$gate['allowed']) {
            if ($gate['status'] === 401) {
                JsonResponse::unauthorized('Debes iniciar sesión para consultar Auditoría del Checador.');
            }
            JsonResponse::forbidden('No tienes autorización para consultar Auditoría del Checador.');
        }

        $user = $gate['user'];
        if (!$user instanceof Usuario) {
            JsonResponse::unauthorized('No fue posible verificar el usuario autenticado.');
        }

        $payload = self::readJsonPostBody();
        $csrf = trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $payload['_csrf_token'] ?? $_POST['_csrf_token'] ?? ''));
        if ($csrf === '' || !CsrfToken::validate($csrf)) {
            $newToken = CsrfToken::refresh();
            JsonResponse::send(
                [
                    'success' => false,
                    'type' => 'csrf_expired',
                    'error' => ['code' => 'csrf_expired', 'message' => 'El token de seguridad venció. Reintentando con sesión vigente…'],
                    'new_token' => $newToken,
                ],
                419,
                ['Cache-Control' => 'private, no-store']
            );
        }

        $section = is_scalar($payload['section'] ?? null) ? trim((string) $payload['section']) : 'summary';
        if (!in_array($section, self::ALLOWED_SECTIONS, true)) {
            self::sendValidationError('invalid_section', 'La sección de auditoría solicitada no es válida.');
        }

        // Server-side workplace scope check (rejects tampered out-of-scope station/locality IDs)
        $requestedWorkplaceRaw = $payload['workplace_id'] ?? 'all';
        $selectedLocalityId = null;
        if ($requestedWorkplaceRaw !== null && $requestedWorkplaceRaw !== '' && $requestedWorkplaceRaw !== 'all') {
            $parsedLoc = filter_var((string) $requestedWorkplaceRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $authorizedIds = array_map(static fn(array $w): int => (int) ($w['id'] ?? 0), $gate['workplaces']);
            if ($parsedLoc === false || !in_array((int) $parsedLoc, $authorizedIds, true)) {
                JsonResponse::forbidden('La localidad solicitada no forma parte de tu alcance autorizado.');
            }
            $selectedLocalityId = (int) $parsedLoc;
        }

        $service = new ChecadorAuditSqlReadService();
        $scope = $service->resolveScope($gate['workplaces'], $selectedLocalityId);

        if ($section === 'workers') {
            self::sendServiceResult($service->readScopedWorkers($scope));
        }

        if ($section === 'punch_detail') {
            $eventUuid = is_scalar($payload['event_uuid'] ?? null) ? trim((string) $payload['event_uuid']) : '';
            if (!self::isUuid($eventUuid)) {
                self::sendValidationError('invalid_event_uuid', 'La referencia de marcación no es válida.');
            }
            self::sendServiceResult($service->readPunchDetail($scope, $eventUuid));
        }

        // Strict civil date range validation & span ceiling
        $todayLocal = (new DateTimeImmutable('now', new DateTimeZone(self::DEFAULT_TIMEZONE)))->format('Y-m-d');
        $dateFrom = is_scalar($payload['date_from'] ?? null) && trim((string) $payload['date_from']) !== ''
            ? trim((string) $payload['date_from'])
            : (ChecadorWeeklyScheduleService::monday($todayLocal) ?? $todayLocal);
        $dateTo = is_scalar($payload['date_to'] ?? null) && trim((string) $payload['date_to']) !== ''
            ? trim((string) $payload['date_to'])
            : $todayLocal;

        if (!self::isCivilDate($dateFrom) || !self::isCivilDate($dateTo) || $dateTo < $dateFrom) {
            self::sendValidationError('invalid_period', 'Selecciona un periodo válido (fecha inicial igual o anterior a la fecha final).');
        }

        $spanDays = self::inclusiveSpanDays($dateFrom, $dateTo);
        $maxSpan = in_array($section, ['attendance', 'journeys', 'compliance', 'labor_file'], true)
            ? ChecadorAuditSqlReadService::MAX_DETAILED_SPAN_DAYS
            : ChecadorAuditSqlReadService::MAX_OVERVIEW_SPAN_DAYS;
        if ($spanDays > $maxSpan) {
            self::sendValidationError('period_too_wide', 'El periodo máximo permitido para esta consulta es de ' . $maxSpan . ' días.');
        }

        // Optional worker_id validation
        $workerId = null;
        $workerRaw = $payload['worker_id'] ?? null;
        if ($workerRaw !== null && $workerRaw !== '' && $workerRaw !== 'all') {
            $parsedWorker = filter_var((string) $workerRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($parsedWorker === false) {
                self::sendValidationError('invalid_worker_id', 'El colaborador seleccionado no es válido.');
            }
            $workerId = (int) $parsedWorker;
        }

        $page = filter_var((string) ($payload['page'] ?? 1), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
        $perPage = filter_var((string) ($payload['per_page'] ?? ChecadorAuditSqlReadService::DEFAULT_PER_PAGE), FILTER_VALIDATE_INT, ['options' => ['min_range' => 10, 'max_range' => ChecadorAuditSqlReadService::MAX_PER_PAGE]]);
        $pageInt = $page === false ? 1 : (int) $page;
        $perPageInt = $perPage === false ? ChecadorAuditSqlReadService::DEFAULT_PER_PAGE : (int) $perPage;

        $eventType = is_scalar($payload['event_type'] ?? null) ? trim((string) $payload['event_type']) : '';
        if (!in_array($eventType, self::ALLOWED_EVENT_TYPES, true)) {
            self::sendValidationError('invalid_event_type', 'El tipo de evento solicitado no es válido.');
        }

        $captureMethod = is_scalar($payload['capture_method'] ?? null) ? strtoupper(trim((string) $payload['capture_method'])) : '';
        if (!in_array($captureMethod, self::ALLOWED_CAPTURE_METHODS, true)) {
            self::sendValidationError('invalid_capture_method', 'El método de captura solicitado no es válido.');
        }

        $reviewState = is_scalar($payload['review_status'] ?? null) ? trim((string) $payload['review_status']) : '';
        if (!in_array($reviewState, self::ALLOWED_REVIEW_STATES, true)) {
            self::sendValidationError('invalid_review_status', 'El estado de revisión solicitado no es válido.');
        }

        $result = match ($section) {
            'summary' => $service->readExecutiveSummary($scope, $dateFrom, $dateTo, $workerId),
            'attendance' => $service->readAttendanceRecords(
                $scope, $dateFrom, $dateTo, $workerId,
                $captureMethod !== '' ? $captureMethod : null,
                $reviewState !== '' ? $reviewState : null,
                $pageInt, $perPageInt
            ),
            'journeys' => $service->readJourneys(
                $scope, $dateFrom, $dateTo, $workerId,
                $reviewState !== '' ? $reviewState : null,
                $pageInt, $perPageInt
            ),
            'compliance' => $service->readLaborCompliance($user, $scope, $dateFrom, $dateTo, $workerId),
            'devices' => $service->readDevices($scope, $dateFrom, $dateTo),
            'history' => $service->readAdministrativeHistory(
                $scope, $dateFrom, $dateTo, $workerId,
                $eventType !== '' ? $eventType : null,
                $pageInt, $perPageInt
            ),
            'labor_file' => $workerId === null
                ? ['ok' => false, 'status' => 422, 'error' => ['code' => 'worker_required', 'message' => 'Selecciona un colaborador autorizado para consultar su expediente laboral.']]
                : $service->readLaborFile($user, $scope, $workerId, $dateFrom, $dateTo),
            'integrity_privacy' => $service->readIntegrityAndPrivacy($scope, $dateFrom, $dateTo),
        };

        self::sendServiceResult($result);
    }

    /** @param array<string, mixed> $result */
    private static function sendServiceResult(array $result): void
    {
        if (empty($result['ok'])) {
            JsonResponse::send(
                [
                    'success' => false,
                    'error' => $result['error'] ?? [
                        'code' => 'audit_read_unavailable',
                        'message' => 'No fue posible consultar la información institucional de auditoría.',
                    ],
                ],
                (int) ($result['status'] ?? 503),
                ['Cache-Control' => 'private, no-store']
            );
        }

        JsonResponse::send(
            [
                'success' => true,
                'data' => $result['data'],
            ],
            200,
            ['Cache-Control' => 'private, no-store']
        );
    }

    private static function sendValidationError(string $code, string $message): void
    {
        JsonResponse::send(
            ['success' => false, 'error' => ['code' => $code, 'message' => $message]],
            422,
            ['Cache-Control' => 'private, no-store']
        );
    }

    /** @return array<string, mixed> */
    private static function readJsonPostBody(): array
    {
        $raw = (string) file_get_contents('php://input');
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return is_array($_POST) ? $_POST : [];
    }

    public static function isCivilDate(string $value): bool
    {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        return $dt !== false && $dt->format('Y-m-d') === $value;
    }

    public static function inclusiveSpanDays(string $from, string $to): int
    {
        $a = new DateTimeImmutable($from, new DateTimeZone('UTC'));
        $b = new DateTimeImmutable($to, new DateTimeZone('UTC'));
        return ((int) $a->diff($b)->days) + 1;
    }

    public static function isUuid(string $value): bool
    {
        return preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $value) === 1;
    }
}
