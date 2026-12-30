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
use App\Services\ChecadorAccessService;
use App\Services\ChecadorRemoteAttendanceService;
use App\Services\ChecadorRemoteSourcePolicyService;
use App\Services\ChecadorLocalDiagnosticTrace;

/** Scoped management screen for existing Portal-account remote attendance authorization. */
final class ChecadorRemoteAttendanceController extends BaseController
{
    private const BASE = '/departamento-operativo/recursos-humanos/checador/asistencia-remota';
    private ?ChecadorRemoteAttendanceService $remoteAttendanceService;

    public function __construct(?ChecadorRemoteAttendanceService $remoteAttendanceService = null)
    {
        parent::__construct();
        $this->remoteAttendanceService = $remoteAttendanceService;
    }

    public function index(): void
    {
        $actor = Auth::user();
        if (!$actor instanceof Usuario || (int) $actor->id < 1) {
            http_response_code(401);
            View::renderPartial('errors/403');
            return;
        }
        $context = (new ChecadorRemoteAttendanceService())->pageContext((int) $actor->id);
        if (empty($context['ok'])) {
            http_response_code(403);
            View::renderPartial('errors/403');
            return;
        }

        $workplaces = $context['workplaces'] ?? [];
        $rawRequestedId = Request::get('workplace_id');
        $requestedId = self::positiveInteger($rawRequestedId);
        if ($rawRequestedId !== null && ($requestedId === null
            || !in_array($requestedId, array_column($workplaces, 'id'), true))) {
            http_response_code(403);
            View::renderPartial('errors/403');
            return;
        }
        $stationContext = \App\Services\ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY);
        $contextId = self::positiveInteger($stationContext['id_depto'] ?? $stationContext['id_estacion'] ?? null);
        if (!empty($context['technical_only']) && $requestedId === null
            && in_array($contextId, array_column($workplaces, 'id'), true)) {
            $requestedId = $contextId;
        }
        $globalDirectory = $requestedId === null && !empty($context['global_directory']);
        $selectedId = $globalDirectory ? 0 : $requestedId;
        if (!$globalDirectory && $selectedId === null && count($workplaces) === 1) $selectedId = (int) $workplaces[0]['id'];
        $selected = null;
        foreach ($workplaces as $workplace) {
            if ((int) ($workplace['id'] ?? 0) === $selectedId) {
                $selected = $workplace;
                break;
            }
        }
        $systemsEntry = ChecadorAccessService::authorizeSystemsAdministrativeRead();
        $hasGeneralChecadorAccess = !$globalDirectory && !empty(ChecadorAccessService::authorize()['allowed']);
        Breadcrumb::add('Home', '/home');
        if ($hasGeneralChecadorAccess) {
            Breadcrumb::add('Dirección de Operaciones', '/departamento-operativo');
            Breadcrumb::add('Recursos Humanos', '/departamento-operativo/recursos-humanos');
            Breadcrumb::add('Checador', '/departamento-operativo/recursos-humanos/checador');
        } elseif (!empty($systemsEntry['allowed'])) {
            Breadcrumb::add('Checador', '/departamento-operativo/recursos-humanos/checador');
        }
        Breadcrumb::add('Asistencia remota', '');

        $scriptPath = PUBLIC_PATH . '/assets/js/departamento-operativo/2-recursos-humanos/checador.remote-attendance.init.js';
        $scriptVersion = @filemtime($scriptPath) ?: 1;
        $time12ScriptPath = PUBLIC_PATH . '/assets/js/departamento-operativo/2-recursos-humanos/checador.remote-attendance-time12.js';
        $time12ScriptVersion = @filemtime($time12ScriptPath) ?: 1;
        View::render(
            'departamento-operativo/2-recursos-humanos/checador/remote-attendance',
            [
                'title' => 'Asistencia remota',
                'workplaces' => $workplaces,
                'selectedWorkplaceId' => $selectedId ?? 0,
                'selectedWorkplaceName' => (string) ($selected['name'] ?? ''),
                'selectedTimezone' => $selectedId === null ? '' : (string) ($context['timezone_by_workplace'][$selectedId] ?? ''),
                'selectedToday' => $selectedId === null ? '' : (string) ($context['today_by_workplace'][$selectedId] ?? ''),
                'globalDirectory' => $globalDirectory,
                'technicalOnly' => !empty($context['technical_only']),
                'systemsDepartmentPolicy' => !empty($context['systems_department_policy']),
                'actorId' => (int) $actor->id,
                'schemaReady' => !empty($context['schema_ready']),
                'csrfToken' => CsrfToken::token(),
                'baseUrl' => self::BASE,
                'links' => [
                    asset('libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css'),
                    asset('libs/select2/dist/css/select2.min.css'),
                    asset('css/select2-modal.css'),
                ],
                'scripts' => [
                    asset('js/vendor.min.js'),
                    asset('libs/datatables.net/js/jquery.dataTables.min.js'),
                    asset('libs/select2/dist/js/select2.full.min.js'),
                    asset('libs/select2/dist/js/i18n/es.js'),
                    asset('js/departamento-operativo/2-recursos-humanos/checador.remote-attendance-time12.js') . '?v=' . $time12ScriptVersion,
                    asset('js/departamento-operativo/2-recursos-humanos/checador.remote-attendance.init.js') . '?v=' . $scriptVersion,
                ],
                'help' => false,
            ],
            'departamento-operativo'
        );
    }

    public function data(): never
    {
        $payload = self::payload(['workplace_id', 'draw', 'start', 'length', 'search', 'order', 'status', 'worker_id']);
        $workplaceId = self::workplaceInteger($payload['workplace_id'] ?? null, true);
        $csrf = self::csrf($payload);
        if ($csrf !== true) self::jsonFailure('csrf_invalid', 419, 'La sesión venció. Actualiza la página.');
        if ($workplaceId === null) self::jsonFailure('invalid_workplace', 422, 'Selecciona una localidad autorizada.');
        $parameters = self::directoryParameters($payload);
        if ($parameters === null) self::jsonFailure('invalid_datatable_request', 422, 'Revisa la búsqueda, el orden y la cantidad de filas solicitada.');
        $exactWorkerId = null;
        if (array_key_exists('worker_id', $payload)) {
            $exactWorkerId = self::positiveInteger($payload['worker_id']);
            if ($exactWorkerId === null) self::jsonFailure('invalid_datatable_request', 422, 'El expediente solicitado no es válido.');
        }
        $actorId = self::actorId();
        $result = (new ChecadorRemoteAttendanceService())->directory(
            $actorId,
            $workplaceId,
            $parameters['draw'],
            $parameters['start'],
            $parameters['length'],
            $parameters['search'],
            $parameters['order'],
            $parameters['status'],
            $exactWorkerId
        );
        self::sendResult($result, true);
    }

    public function confirmWorkplaceAssignment(): never
    {
        $payload = self::payload(['worker_id']);
        self::requireCsrf($payload);
        $workerId = self::positiveInteger($payload['worker_id'] ?? null);
        if ($workerId === null) {
            self::jsonFailure('invalid_assignment_input', 422, 'Selecciona un colaborador activo de Recursos Humanos.');
        }
        self::sendResult((new ChecadorRemoteAttendanceService())->confirmWorkplaceAssignment(self::actorId(), $workerId));
    }

    public function workers(): never
    {
        $payload = self::payload(['workplace_id', 'search']);
        self::requireCsrf($payload);
        $workplaceId = self::workplaceInteger($payload['workplace_id'] ?? null, true);
        if ($workplaceId === null) self::jsonFailure('invalid_workplace', 422, 'No se pudo validar el alcance administrativo.');
        $result = (new ChecadorRemoteAttendanceService())->searchWorkers(
            self::actorId(), $workplaceId, is_string($payload['search'] ?? null) ? $payload['search'] : ''
        );
        self::sendResult($result);
    }

    public function accounts(): never
    {
        $payload = self::payload(['workplace_id', 'worker_id', 'search']);
        self::requireCsrf($payload);
        $workplaceId = self::workplaceInteger($payload['workplace_id'] ?? null, true);
        $workerId = self::positiveInteger($payload['worker_id'] ?? null);
        if ($workplaceId === null || $workerId === null) self::jsonFailure('invalid_input', 422, 'Selecciona un colaborador válido.');
        $result = (new ChecadorRemoteAttendanceService())->searchAccounts(
            self::actorId(), $workplaceId, $workerId, is_string($payload['search'] ?? null) ? $payload['search'] : ''
        );
        self::sendResult($result);
    }

    public function link(): never
    {
        $payload = self::payload(['workplace_id', 'worker_id', 'account_id', 'reason']);
        self::requireCsrf($payload);
        $workplaceId = self::workplaceInteger($payload['workplace_id'] ?? null, true);
        $workerId = self::positiveInteger($payload['worker_id'] ?? null);
        $accountId = self::positiveInteger($payload['account_id'] ?? null);
        if ($workplaceId === null || $workerId === null || $accountId === null) {
            self::jsonFailure('invalid_input', 422, 'Selecciona un colaborador y una cuenta activa.');
        }
        $result = (new ChecadorRemoteAttendanceService())->linkExistingAccount(
            self::actorId(), $workplaceId, $workerId, $accountId,
            is_string($payload['reason'] ?? null) ? $payload['reason'] : ''
        );
        self::sendResult($result);
    }

    public function changeLinkedAccount(): never
    {
        $payload = self::payload(['workplace_id', 'worker_id', 'identity_id', 'current_account_id', 'account_id', 'reason']);
        self::requireCsrf($payload);
        $workplaceId = self::workplaceInteger($payload['workplace_id'] ?? null, true);
        $workerId = self::positiveInteger($payload['worker_id'] ?? null);
        $identityId = self::positiveInteger($payload['identity_id'] ?? null);
        $currentAccountId = self::positiveInteger($payload['current_account_id'] ?? null);
        $accountId = self::positiveInteger($payload['account_id'] ?? null);
        if ($workplaceId === null || $workerId === null || $identityId === null
            || $currentAccountId === null || $accountId === null || !is_string($payload['reason'] ?? null)) {
            self::jsonFailure('invalid_input', 422, 'Revisa el colaborador y las dos cuentas Portal3 seleccionadas.');
        }
        self::sendResult((new ChecadorRemoteAttendanceService())->replaceLinkedAccount(
            self::actorId(), $workplaceId, $workerId, $identityId, $currentAccountId, $accountId, $payload['reason']
        ));
    }

    public function unlinkAccount(): never
    {
        $payload = self::payload(['workplace_id', 'worker_id', 'identity_id', 'current_account_id', 'reason']);
        self::requireCsrf($payload);
        $workplaceId = self::workplaceInteger($payload['workplace_id'] ?? null, true);
        $workerId = self::positiveInteger($payload['worker_id'] ?? null);
        $identityId = self::positiveInteger($payload['identity_id'] ?? null);
        $currentAccountId = self::positiveInteger($payload['current_account_id'] ?? null);
        if ($workplaceId === null || $workerId === null || $identityId === null
            || $currentAccountId === null || !is_string($payload['reason'] ?? null)) {
            self::jsonFailure('invalid_input', 422, 'Revisa la vinculación y el motivo de desvinculación.');
        }
        self::sendResult((new ChecadorRemoteAttendanceService())->unlinkLinkedAccount(
            self::actorId(), $workplaceId, $workerId, $identityId, $currentAccountId, $payload['reason']
        ));
    }

    public function createLimitedAccount(): never
    {
        $payload = self::payload(['workplace_id', 'worker_id', 'username', 'password', 'password_confirmation', 'reason']);
        self::requireCsrf($payload);
        $workplaceId = self::workplaceInteger($payload['workplace_id'] ?? null, true);
        $workerId = self::positiveInteger($payload['worker_id'] ?? null);
        if ($workplaceId === null || $workerId === null
            || !is_string($payload['username'] ?? null)
            || !is_string($payload['password'] ?? null)
            || !is_string($payload['password_confirmation'] ?? null)
            || !is_string($payload['reason'] ?? null)) {
            self::jsonFailure('invalid_account_input', 422, 'Revisa el usuario, la contraseña y la confirmación.');
        }
        self::sendResult((new ChecadorRemoteAttendanceService())->createLimitedAccount(
            self::actorId(), $workplaceId, $workerId,
            $payload['username'], $payload['password'], $payload['password_confirmation'], $payload['reason']
        ));
    }

    public function authorize(): never
    {
        $payload = self::payload(['workplace_id', 'identity_id', 'mode', 'valid_from_local', 'valid_until_local', 'reason']);
        self::requireCsrf($payload);
        $workplaceId = self::positiveInteger($payload['workplace_id'] ?? null);
        $identityId = self::positiveInteger($payload['identity_id'] ?? null);
        if ($workplaceId === null || $identityId === null) self::jsonFailure('invalid_input', 422, 'Selecciona una vinculación válida.');
        $result = (new ChecadorRemoteAttendanceService())->authorizeRemote(
            self::actorId(),
            $workplaceId,
            $identityId,
            is_string($payload['mode'] ?? null) ? $payload['mode'] : '',
            is_string($payload['valid_from_local'] ?? null) ? $payload['valid_from_local'] : '',
            is_string($payload['valid_until_local'] ?? null) ? $payload['valid_until_local'] : '',
            is_string($payload['reason'] ?? null) ? $payload['reason'] : ''
        );
        self::sendResult($result);
    }

    public function revoke(): never
    {
        $payload = self::payload(['workplace_id', 'authorization_id', 'reason']);
        self::requireCsrf($payload);
        $workplaceId = self::positiveInteger($payload['workplace_id'] ?? null);
        $authorizationId = self::positiveInteger($payload['authorization_id'] ?? null);
        if ($workplaceId === null || $authorizationId === null) self::jsonFailure('invalid_input', 422, 'Selecciona una autorización válida.');
        $result = (new ChecadorRemoteAttendanceService())->revokeRemote(
            self::actorId(), $workplaceId, $authorizationId,
            is_string($payload['reason'] ?? null) ? $payload['reason'] : ''
        );
        self::sendResult($result);
    }

    public function history(): never
    {
        $payload = self::payload(['workplace_id', 'worker_id']);
        self::requireCsrf($payload);
        $workplaceId = self::positiveInteger($payload['workplace_id'] ?? null);
        $workerId = self::positiveInteger($payload['worker_id'] ?? null);
        if ($workplaceId === null || $workerId === null) self::jsonFailure('invalid_input', 422, 'Selecciona un colaborador válido.');
        self::sendResult((new ChecadorRemoteAttendanceService())->history(self::actorId(), $workplaceId, $workerId));
    }

    public function sourcePolicy(): never
    {
        $payload = self::payload(['workplace_id', 'worker_id', 'effective_date']);
        self::requireCsrf($payload);
        $workplaceId = self::positiveInteger($payload['workplace_id'] ?? null);
        $workerId = self::positiveInteger($payload['worker_id'] ?? null);
        $effectiveDate = is_string($payload['effective_date'] ?? null) ? trim($payload['effective_date']) : '';
        $user = Auth::user();
        if ($workplaceId === null || $workerId === null || !$user instanceof Usuario) {
            self::sourcePolicyFailure('INVALID_PAYLOAD', 422, 'Revisa el colaborador y la localidad seleccionados.');
        }
        $result = (new ChecadorRemoteSourcePolicyService())->read(
            self::actorId(), $user, $workerId, $workplaceId, $effectiveDate
        );
        self::sendSourcePolicyResult($result);
    }

    public function saveSourcePolicy(): never
    {
        $payload = self::payload([
            'action', 'workplace_id', 'worker_id', 'source_mode', 'effective_from_local_date',
            'approval_ref', 'reason', 'idempotency_key',
        ]);
        self::requireCsrf($payload);
        $workplaceId = self::positiveInteger($payload['workplace_id'] ?? null);
        $workerId = self::positiveInteger($payload['worker_id'] ?? null);
        $action = is_string($payload['action'] ?? null) ? trim($payload['action']) : '';
        $effectiveDate = is_string($payload['effective_from_local_date'] ?? null)
            ? trim($payload['effective_from_local_date']) : '';
        $approvalRef = is_string($payload['approval_ref'] ?? null) ? $payload['approval_ref'] : '';
        $reason = is_string($payload['reason'] ?? null) ? $payload['reason'] : '';
        $idempotencyKey = is_string($payload['idempotency_key'] ?? null) ? trim($payload['idempotency_key']) : '';
        $user = Auth::user();
        if ($workplaceId === null || $workerId === null || !$user instanceof Usuario
            || !in_array($action, ['SET_MODE', 'REVOKE'], true)) {
            self::sourcePolicyFailure('INVALID_PAYLOAD', 422, 'Revisa los datos de la solicitud.');
        }
        $service = new ChecadorRemoteSourcePolicyService();
        if ($action === 'SET_MODE') {
            $sourceMode = is_string($payload['source_mode'] ?? null) ? trim($payload['source_mode']) : '';
            $result = $service->setMode(
                self::actorId(), $user, $workerId, $workplaceId, $sourceMode,
                $effectiveDate, $approvalRef, $reason, $idempotencyKey
            );
        } else {
            if (array_key_exists('source_mode', $payload)) {
                self::sourcePolicyFailure('INVALID_PAYLOAD', 422, 'La revocación no admite una modalidad.');
            }
            $result = $service->revoke(
                self::actorId(), $user, $workerId, $workplaceId,
                $effectiveDate, $approvalRef, $reason, $idempotencyKey
            );
        }
        self::sendSourcePolicyResult($result);
    }

    public function scheduleEditor(): never
    {
        ChecadorLocalDiagnosticTrace::begin('POST', self::BASE . '/horario');
        ChecadorLocalDiagnosticTrace::log('schedule_request_controller_reached', [
            'authenticated_actor_id' => (int) (Auth::id() ?? 0),
        ]);
        $payload = self::payload(['workplace_id', 'worker_id', 'effective_start_date']);
        self::requireCsrf($payload);
        $workplaceId = self::positiveInteger($payload['workplace_id'] ?? null);
        $workerId = self::positiveInteger($payload['worker_id'] ?? null);
        $effectiveStart = is_string($payload['effective_start_date'] ?? null) ? trim($payload['effective_start_date']) : '';
        if ($workplaceId === null || $workerId === null) self::jsonFailure('invalid_input', 422, 'Selecciona un colaborador y una localidad válidos.');
        $actorId = self::actorId();
        $result = ($this->remoteAttendanceService ?? new ChecadorRemoteAttendanceService())->scheduleEditor(
            $actorId, $workplaceId, $workerId, $effectiveStart
        );
        ChecadorLocalDiagnosticTrace::log('schedule_query_result', [
            'authenticated_actor_id' => $actorId, 'worker_id' => $workerId, 'workplace_id' => $workplaceId,
            'service_code' => (string) ($result['code'] ?? 'unknown'), 'query_allowed' => !empty($result['ok']),
        ]);
        self::sendResult($result);
    }

    public function saveSchedule(): never
    {
        $payload = self::payload(['workplace_id', 'worker_id', 'effective_start_date', 'schedule', 'profiles_by_day', 'expected_assignment_ids', 'idempotency_key', 'reason']);
        self::requireCsrf($payload);
        $workplaceId = self::positiveInteger($payload['workplace_id'] ?? null);
        $workerId = self::positiveInteger($payload['worker_id'] ?? null);
        if ($workplaceId === null || $workerId === null
            || !is_array($payload['schedule'] ?? null) || !is_array($payload['expected_assignment_ids'] ?? null)) {
            self::jsonFailure('invalid_input', 422, 'Revisa los horarios seleccionados.');
        }
        self::sendResult(($this->remoteAttendanceService ?? new ChecadorRemoteAttendanceService())->saveRemoteWorkerSchedule(
            self::actorId(), $workplaceId, $workerId, $payload
        ));
    }

    public function saveFixedTemplate(): never
    {
        $payload = self::payload(['workplace_id', 'worker_id', 'effective_start_date', 'template_name', 'start_time', 'end_time', 'idempotency_key', 'reason']);
        self::requireCsrf($payload);
        $workplaceId = self::positiveInteger($payload['workplace_id'] ?? null);
        $workerId = self::positiveInteger($payload['worker_id'] ?? null);
        if ($workplaceId === null || $workerId === null) {
            self::jsonFailure('invalid_input', 422, 'Selecciona un colaborador y una localidad válidos.');
        }
        self::sendResult((new ChecadorRemoteAttendanceService())->createRemoteFixedTemplate(
            self::actorId(), $workplaceId, $workerId,
            is_string($payload['effective_start_date'] ?? null) ? trim($payload['effective_start_date']) : '',
            is_string($payload['template_name'] ?? null) ? $payload['template_name'] : '',
            is_string($payload['start_time'] ?? null) ? $payload['start_time'] : '',
            is_string($payload['end_time'] ?? null) ? $payload['end_time'] : '',
            is_string($payload['idempotency_key'] ?? null) ? trim($payload['idempotency_key']) : '',
            is_string($payload['reason'] ?? null) ? $payload['reason'] : ''
        ));
    }

    private static function payload(array $allowed): array
    {
        $json = Request::json();
        $payload = $json !== [] ? $json : Request::all();
        $unknown = array_diff(array_keys($payload), array_merge($allowed, ['_csrf_token']));
        if ($unknown !== []) self::jsonFailure('unexpected_fields', 422, 'La solicitud contiene campos no admitidos.');
        return $payload;
    }

    private static function csrf(array $payload): bool
    {
        $token = trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $payload['_csrf_token'] ?? ''));
        return $token !== '' && CsrfToken::validate($token);
    }

    private static function requireCsrf(array $payload): void
    {
        if (self::csrf($payload) !== true) self::jsonFailure('csrf_invalid', 419, 'La sesión venció. Actualiza la página.');
    }

    private static function actorId(): int
    {
        $actor = Auth::user();
        return $actor instanceof Usuario ? (int) $actor->id : 0;
    }

    private static function positiveInteger(mixed $value): ?int
    {
        $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $parsed === false ? null : (int) $parsed;
    }

    private static function nonNegativeInteger(mixed $value): ?int
    {
        $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        return $parsed === false ? null : (int) $parsed;
    }

    /** Strict DataTables contract: one whitelisted name sort, bounded pages and literal search. */
    private static function directoryParameters(array $payload): ?array
    {
        $draw = self::nonNegativeInteger($payload['draw'] ?? null);
        $start = self::nonNegativeInteger($payload['start'] ?? null);
        $length = self::positiveInteger($payload['length'] ?? null);
        if ($draw === null || $draw > 2147483647 || $start === null || $start > 10000
            || !in_array($length, [10, 25, 50, 100], true)) return null;

        $search = $payload['search'] ?? null;
        if (!is_array($search) || array_diff(array_keys($search), ['value', 'regex']) !== []
            || !array_key_exists('value', $search) || !is_string($search['value'])
            || mb_strlen($search['value'], 'UTF-8') > 80
            || !array_key_exists('regex', $search) || $search['regex'] !== false) return null;

        $orders = $payload['order'] ?? null;
        if (!is_array($orders) || !array_is_list($orders) || count($orders) > 1) return null;
        $direction = 'asc';
        if ($orders !== []) {
            $order = $orders[0];
            if (!is_array($order) || array_diff(array_keys($order), ['column', 'dir']) !== []
                || !array_key_exists('column', $order) || self::nonNegativeInteger($order['column']) !== 0
                || !is_string($order['dir'] ?? null)
                || !in_array(strtolower($order['dir']), ['asc', 'desc'], true)) return null;
            $direction = strtolower($order['dir']);
        }

        $status = $payload['status'] ?? '';
        if (!is_string($status) || !in_array($status,
            ['', 'UNLINKED', 'TELEGRAM_PENDING', 'SCHEDULE_PENDING', 'AUTH_PENDING', 'ENABLED', 'REVOKED_EXPIRED'], true)) return null;
        return ['draw' => $draw, 'start' => $start, 'length' => $length,
            'search' => $search['value'], 'order' => $direction, 'status' => $status];
    }

    /** Global mode is represented by 0 only on the four Systems directory/link commands. */
    private static function workplaceInteger(mixed $value, bool $allowGlobal): ?int
    {
        if ($allowGlobal && ($value === 0 || $value === '0')) return 0;
        return self::positiveInteger($value);
    }

    private static function sendResult(array $result, bool $datatable = false): never
    {
        if (!empty($result['ok'])) {
            ChecadorLocalDiagnosticTrace::log('schedule_http_response', [
                'service_code' => (string) ($result['code'] ?? 'ok'), 'http_status' => 200,
            ]);
            JsonResponse::send(['success' => true] + $result, 200, ['Cache-Control' => 'private, no-store']);
        }
        $code = (string) ($result['code'] ?? 'request_failed');
        $status = match ($code) {
            'permission_denied', 'schedule_read_permission_denied', 'worker_out_of_scope', 'self_assignment_denied', 'self_link_denied', 'account_out_of_scope' => 403,
            'identity_conflict', 'identity_changed', 'identity_not_found', 'authorization_conflict', 'authorization_revoke_required', 'idempotency_conflict', 'duplicate_template_name', 'schedule_template_name_conflict', 'version_conflict', 'concurrent_write_busy' => 409,
            'assignment_conflict', 'assignment_already_resolved' => 409,
            'invalid_account_input', 'invalid_credentials', 'username_unavailable' => 422,
            'worker_station_unavailable', 'worker_data_unavailable', 'rh_workplace_review',
            'rh_workplace_history_review', 'rh_workplace_history_conflict' => 409,
            'limited_position_unavailable', 'limited_position_not_restricted', 'limited_account_schema_unavailable', 'limited_account_write_unavailable' => 503,
            'm03_demo_mode_read_only', 'demo_mode_read_only' => 403,
            'authorization_schema_unavailable', 'identity_schema_unavailable', 'directory_unavailable',
            'identity_read_unavailable', 'identity_write_unavailable', 'history_unavailable', 'authorization_write_unavailable', 'roster_unavailable', 'schedule_read_unavailable',
            'assignment_schema_unavailable', 'assignment_write_unavailable',
            'schedule_write_unavailable', 'database_write_failed', 'readback_unconfirmed' => 503,
            'schedule_template_write_unavailable' => 503,
            'stale_assignment', 'membership_unverified', 'membership_partial_day', 'same_day_not_safe',
            'schedule_effective_date_unsafe', 'journey_already_materialized',
            'concurrent_write_busy', 'idempotency_conflict' => 409,
            default => 422,
        };
        $message = match ($code) {
            'permission_denied' => 'No tienes permiso vigente para administrar asistencia remota en esta localidad.',
            'schedule_read_permission_denied' => 'Tu perfil no tiene permiso para consultar el horario de esta localidad. La autorización remota se gestiona por separado.',
            'invalid_datatable_request' => 'Revisa la búsqueda, el orden y la cantidad de filas solicitada.',
            'invalid_assignment_input' => 'Selecciona un colaborador, una localidad y una fecha válidos; escribe un motivo de al menos cinco caracteres.',
            'invalid_assignment_date' => 'La vigencia debe iniciar hoy o en una fecha futura válida de la localidad seleccionada.',
            'assignment_locality_unavailable' => 'La localidad seleccionada no tiene una zona horaria operativa verificable.',
            'assignment_schema_unavailable' => 'No está disponible el historial de localidad laboral. Sistemas debe revisar la instalación.',
            'assignment_write_unavailable' => 'No fue posible guardar y verificar la nueva versión de adscripción; no se confirmó ningún cambio.',
            'assignment_conflict' => 'Existe un conflicto de vigencias en el historial de adscripción. No se modificaron versiones anteriores.',
            'assignment_already_resolved' => 'El historial ya resuelve una adscripción para esa fecha o contiene varias versiones vigentes. Revisa el expediente antes de continuar.',
            'self_assignment_denied' => 'No puedes confirmar la adscripción del expediente vinculado a tu propia cuenta.',
            'worker_unavailable' => 'El colaborador no está activo o ya no se encuentra disponible.',
            'rh_workplace_review', 'rh_workplace_history_review', 'rh_workplace_history_conflict' =>
                (string) ($result['message'] ?? 'Recursos Humanos debe revisar la localidad del expediente antes de configurar asistencia remota.'),
            'worker_out_of_scope' => 'El colaborador no pertenece al padrón activo de esta localidad.',
            'identity_conflict' => 'La cuenta o el colaborador ya tiene otro vínculo vigente.',
            'invalid_account_input' => 'Revisa el nombre de usuario, la contraseña y su confirmación. La contraseña debe cumplir los requisitos institucionales.',
            'invalid_credentials' => 'El usuario ya existe o la contraseña no cumple los requisitos institucionales.',
            'username_unavailable' => 'Ese nombre de usuario ya está registrado. Elige otro usuario.',
            'worker_station_unavailable' => 'El expediente no tiene una estación física activa verificable; no se creó ninguna cuenta.',
            'worker_data_unavailable' => 'Faltan datos laborales válidos en el expediente para crear la cuenta.',
            'limited_position_unavailable' => 'No se pudo verificar el puesto institucional de acceso mínimo.',
            'limited_position_not_restricted' => 'El puesto de acceso mínimo tiene permisos asignados y no puede utilizarse para esta cuenta.',
            'limited_account_schema_unavailable' => 'La migración de cuentas limitadas no está instalada o sus controles de auditoría no están completos.',
            'limited_account_write_unavailable' => 'No se pudo crear y auditar la cuenta junto con su vínculo. La operación se revirtió.',
            'concurrent_write_busy' => 'Otra operación está creando ese usuario. Espera un momento y vuelve a intentarlo.',
            'authorization_conflict' => 'La vigencia se superpone con otra autorización vigente o programada.',
            'authorization_schema_unavailable', 'identity_schema_unavailable' => 'La estructura de vinculación y autorización todavía no está disponible.',
            'identity_changed', 'identity_not_found' => 'La vinculación cambió desde que abriste la ventana. Actualiza la lista antes de volver a intentarlo.',
            'authorization_revoke_required' => 'La cuenta actual tiene una autorización remota vigente o programada. Revócala desde Acciones y confirma la revocación antes de cambiar la cuenta; no se transfirió ninguna autorización.',
            'self_link_denied' => 'Otra persona administradora autorizada debe vincular o cambiar esta cuenta.',
            'account_out_of_scope' => 'La cuenta seleccionada no pertenece al alcance institucional de este colaborador.',
            'account_unavailable' => 'La cuenta Portal3 seleccionada no está activa o ya no está disponible.',
            'identity_write_unavailable' => 'No se pudo guardar y verificar el historial del vínculo. La operación se revirtió.',
            'roster_unavailable' => $result['message'] ?? 'No se pudo verificar el padrón autorizado.',
            'invalid_validity' => 'Revisa las fechas y horas. El servidor rechaza horarios inválidos o ambiguos.',
            'self_authorization_denied' => 'No puedes autorizar la cuenta vinculada a tu propio usuario.',
            'authorization_expired' => 'La autorización vencida se conserva en el historial y no requiere revocación.',
            'm03_demo_mode_read_only' => 'El guardado de horarios no está habilitado en este entorno. No se cambió el horario.',
            'invalid_schedule_period' => 'Selecciona una fecha de inicio local igual o posterior al día de hoy.',
            'same_day_not_safe', 'schedule_effective_date_unsafe' => 'El horario puede iniciar a partir de la primera fecha permitida.',
            'membership_partial_day' => 'La adscripción no cubre desde la medianoche una o más fechas del rol. Revisa la primera fecha completa disponible.',
            'schedule_target_unavailable' => 'No se pudo verificar el colaborador activo y las fechas del horario. Actualiza el expediente y vuelve a intentarlo.',
            'schedule_timezone_unavailable' => 'No se pudo resolver la zona horaria vigente de la localidad para todas las fechas del horario. Sistemas debe revisar su historial.',
            'schedule_timezone_mismatch' => 'La zona horaria de alguna fecha no coincide con la localidad seleccionada. Actualiza el contexto de la estación antes de continuar.',
            'schedule_workplace_mismatch' => 'La adscripción laboral vigente del colaborador corresponde a otra localidad para una o más fechas.',
            'temporary_schedule_conflict' => 'Existe un cambio temporal que cubre alguna fecha solicitada. Selecciona una fecha posterior a su término para conservar esa excepción.',
            'invalid_schedule' => 'Selecciona un horario o descanso para cada día.',
            'invalid_schedule_profile' => 'Revisa las horas del turno y del periodo de comida; la comida debe quedar dentro del turno.',
            'schedule_template_write_unavailable' => 'No se pudo guardar y confirmar el horario; no se asignó al colaborador. Revisa los datos e inténtalo nuevamente.',
            'schedule_template_name_conflict' => 'No se pudo guardar un horario con esos datos. No se asignó al colaborador.',
            'invalid_template' => 'Revisa el nombre y las horas del horario fijo; el inicio y término deben ser diferentes.',
            'duplicate_template_name' => 'Ya existe un horario con ese nombre en la localidad.',
            'membership_unverified' => 'No se pudo comprobar la localidad laboral del colaborador para las fechas seleccionadas.',
            'journey_already_materialized' => 'Una jornada ya está materializada para una de las fechas solicitadas; no se aplicaron cambios.',
            'stale_assignment' => 'El horario cambió desde que abriste esta ventana. Vuelve a cargarlo antes de guardar.',
            'assignment_conflict' => 'El horario tiene un conflicto de vigencias; no se aplicaron cambios.',
            'concurrent_write_busy' => 'Otra programación está guardándose. Espera un momento e inténtalo de nuevo.',
            'idempotency_conflict' => 'La solicitud de guardado no coincide con el intento anterior.',
            default => 'No fue posible completar la operación. Revisa los datos e inténtalo nuevamente.',
        };
        if ($code === 'schedule_read_unavailable') {
            $message = 'No se pudo consultar el horario. Actualiza la ventana e inténtalo nuevamente.';
        }
        if (is_string($result['message'] ?? null) && trim($result['message']) !== '') $message = trim($result['message']);
        ChecadorLocalDiagnosticTrace::log('schedule_http_response', [
            'service_code' => $code, 'http_status' => $status,
        ]);
        if ($datatable) {
            JsonResponse::send(['success' => false, 'draw' => (int) ($result['draw'] ?? 0),
                'recordsTotal' => 0, 'recordsFiltered' => 0, 'data' => [], 'code' => $code, 'message' => $message],
                $status, ['Cache-Control' => 'private, no-store']);
        }
        JsonResponse::send(['success' => false, 'code' => $code, 'message' => $message], $status,
            ['Cache-Control' => 'private, no-store']);
    }

    private static function jsonFailure(string $code, int $status, string $message): never
    {
        JsonResponse::send(['success' => false, 'code' => $code, 'message' => $message], $status,
            ['Cache-Control' => 'private, no-store']);
    }

    private static function sendSourcePolicyResult(array $result): never
    {
        if (!empty($result['ok'])) {
            $status = (int) ($result['http_status'] ?? 200);
            if (!in_array($status, [200, 201], true)) $status = 200;
            JsonResponse::send(['success' => true, 'code' => (string) ($result['code'] ?? 'ok'),
                'data' => is_array($result['data'] ?? null) ? $result['data'] : []], $status,
                ['Cache-Control' => 'private, no-store']);
        }
        $code = (string) ($result['code'] ?? 'SERVER_ERROR');
        $status = match ($code) {
            'FUNCTION_PERMISSION_DENIED', 'STATION_SCOPE_DENIED' => 403,
            'WORKER_UNAVAILABLE' => 404,
            'POLICY_VERSION_DATE_CONFLICT', 'IDEMPOTENCY_CONFLICT', 'SOURCE_POLICY_NOT_ACTIVE' => 409,
            'WORKER_MEMBERSHIP_UNVERIFIED', 'SELF_ASSIGNMENT_DENIED', 'POLICY_MUST_BE_PROSPECTIVE',
            'SOURCE_POLICY_REVOCATION_SCHEMA_REQUIRED', 'INVALID_PAYLOAD' => 422,
            'UNAUTHORIZED', 'SERVICE_AUTHENTICATION_FAILED' => 401,
            'FEATURE_DISABLED', 'AUTH_DEPENDENCY_UNAVAILABLE', 'SERVER_ERROR',
            'SERVICE_CONFIGURATION_REQUIRED' => 503,
            default => 503,
        };
        $message = is_string($result['message'] ?? null) && trim($result['message']) !== ''
            ? trim($result['message']) : 'El servicio no pudo completar la solicitud. Inténtalo después.';
        JsonResponse::send(['success' => false, 'code' => $code, 'message' => $message], $status,
            ['Cache-Control' => 'private, no-store']);
    }

    private static function sourcePolicyFailure(string $code, int $status, string $message): never
    {
        JsonResponse::send(['success' => false, 'code' => $code, 'message' => $message], $status,
            ['Cache-Control' => 'private, no-store']);
    }
}
