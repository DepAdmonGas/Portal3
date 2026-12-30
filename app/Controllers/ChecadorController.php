<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Breadcrumb;
use App\Core\CsrfToken;
use App\Core\JsonResponse;
use App\Core\Logger;
use App\Core\Request;
use App\Core\Session;
use App\Core\View;
use App\Services\ChecadorAccessService;
use App\Services\ChecadorAttendanceProjection;
use App\Services\ChecadorAttendanceResultPresentation;
use App\Services\ChecadorAttendanceRosterService;
use App\Services\ChecadorAttendancePolicyStoreService;
use App\Services\ChecadorRolComodinesService;
use App\Services\ChecadorV2PermissionService;
use App\Services\ChecadorDailyReadService;
use App\Services\ChecadorDailyAttendanceSqlReadService;
use App\Services\ChecadorShiftTemplateSqlReadService;
use App\Services\ChecadorShiftTemplateSqlWriteService;
use App\Services\ChecadorConfigurationReadService;
use App\Services\ChecadorOperationalPeriod;
use App\Services\ChecadorPresentationFormatter;
use App\Services\ChecadorPayrollComparisonReadService;
use App\Services\ChecadorPeriodRoleReviewSqlService;
use App\Services\ChecadorPayrollPeriodConfigurationService;
use App\Services\ChecadorJourneySqlReadService;
use App\Services\ChecadorAdjustmentSqlReadService;
use App\Services\ChecadorWeeklyScheduleSqlReadService;
use App\Services\ChecadorScheduleRotationPreviewService;
use App\Services\ChecadorWeeklyScheduleSqlWriteService;
use App\Services\ChecadorWeeklyScheduleService;
use App\Services\ChecadorWeeklyAttendanceProjection;
use App\Services\ChecadorRawPunchReadService;
use App\Services\ChecadorAdministrativePinSqlService;
use App\Services\ChecadorPermissionGrantAdminService;
use App\Services\ModuleStationService;
use App\Services\RecibosNominaService;

final class ChecadorController extends BaseController
{
    public function index(): void
    {
        $query = Request::query();
        $this->normalizeLegacyWorkplaceUrl(($query['schedule_history'] ?? '') === '1');
        $query = Request::query();
        if (Request::method() === 'GET' && ($query['schedule_week'] ?? '') === '1') {
            $this->storeLegacyNavigation('checador_schedule_week_navigation', self::scheduleWeekQueryParameters($query));
            self::redirect('/departamento-operativo/recursos-humanos/checador/programacion-semanal');
        }
        if (($query['schedule_history'] ?? '') === '1') {
            $legacyHistoryQuery = self::scheduleHistoryQueryParameters($query);
            $legacyPage = self::positiveInteger($query['schedule_history_page'] ?? null);
            if ($legacyPage !== null && $legacyPage > 1) $legacyHistoryQuery['page'] = (string) $legacyPage;
            $this->storeLegacyNavigation('checador_schedule_history_navigation', $legacyHistoryQuery, true);
            self::redirect('/departamento-operativo/recursos-humanos/checador/horarios-turnos');
        }

        // The module entry route is a lightweight directory. Operational
        // attendance is available only through its dedicated workspace route.
        $this->renderModuleDirectory();
    }

    /** Dedicated M04 route; only canonical, safe filters are accepted. */
    public function scheduleHistory(): void
    {
        if ((int) (Auth::user()?->id_puesto ?? 0) === ChecadorAccessService::SYSTEMS_PUESTO_ID) {
            $this->normalizeLegacyWorkplaceUrl(true);
        }
        $navigation = $this->readOnlyNavigation(['worker_id', 'date', 'page']);
        $query = $navigation['filters'];
        $navigationStateRestored = $navigation['restored'];
        if (Request::method() === 'GET' && !$navigationStateRestored
            && array_intersect(['workplace_id', 'worker_id', 'date', 'page'], array_keys($query)) !== []) {
            $safeQuery = self::scheduleHistoryQueryParameters($query);
            $this->storeLegacyNavigation('checador_schedule_history_navigation', $safeQuery, true);
            self::redirect('/departamento-operativo/recursos-humanos/checador/horarios-turnos');
        }
        if (Request::method() === 'GET' && !$navigationStateRestored) {
            $legacy = Session::get('checador_schedule_history_navigation');
            if (is_array($legacy)) {
                Session::remove('checador_schedule_history_navigation');
                $token = $this->storeChecadorNavigationState(Request::uri(), $legacy);
                self::redirect(Request::uri() . '?nav_state=' . rawurlencode($token));
            }
        }
        $safeQuery = self::scheduleHistoryQueryParameters($query);
        if ($query !== $safeQuery) {
            $path = '/departamento-operativo/recursos-humanos/checador/horarios-turnos';
            $this->storeLegacyNavigation('checador_schedule_history_navigation', $safeQuery, true);
            self::redirect($path);
        }
        $this->normalizeLegacyWorkplaceUrl(true);
        $this->renderDashboardWorkspace(null, true, $navigationStateRestored ? $query : null);
    }

    /** Canonical M03 route for validated payroll periods and bounded month navigation. */
    public function scheduleWeek(): void
    {
        $navigationStateRestored = false;
        if (Request::method() === 'POST') {
            $input = Request::all();
            $csrf = is_string($input['_csrf_token'] ?? null) ? trim($input['_csrf_token']) : '';
            if (!CsrfToken::validate($csrf)) {
                if (Request::isAjax()) {
                    JsonResponse::send(['success' => false, 'message' => 'La sesión venció. Actualiza la página e inténtalo de nuevo.'], 419, ['Cache-Control' => 'private, no-store']);
                }
                http_response_code(419);
                self::renderAccessDenied('csrf_invalid', null);
                return;
            }
            $allowedPostKeys = ['_csrf_token', 'workplace_id', 'period_year', 'period_number', 'date_block', 'week_start',
                'calendar_view', 'calendar_year', 'calendar_month', 'calendar_page', 'calendar_page_size'];
            if (array_diff(array_keys($input), $allowedPostKeys) !== []) {
                if (Request::isAjax()) JsonResponse::send(['success' => false, 'message' => 'Los filtros de programación no son válidos.'], 422, ['Cache-Control' => 'private, no-store']);
                self::renderAccessDenied('invalid_period_selection', null);
                return;
            }
            $bodyWorkplaceId = self::positiveInteger($input['workplace_id'] ?? null);
            if (array_key_exists('workplace_id', $input) && ($input['workplace_id'] !== '' && $bodyWorkplaceId === null)) {
                if (Request::isAjax()) JsonResponse::send(['success' => false, 'message' => 'Selecciona una localidad autorizada.'], 422, ['Cache-Control' => 'private, no-store']);
                self::renderAccessDenied('invalid_station_selection', null);
                return;
            }
            if ($bodyWorkplaceId !== null) {
                $actor = Auth::user();
                $scope = $actor instanceof \App\Models\Usuario
                    && (int) ($actor->id_puesto ?? 0) === ChecadorAccessService::SYSTEMS_PUESTO_ID
                    ? ChecadorAccessService::authorizeScheduling($bodyWorkplaceId, 'leer')
                    : ChecadorAccessService::authorize($bodyWorkplaceId);
                if (!($scope['allowed'] ?? false) || !ModuleStationService::setChecadorWorkplaceContext($bodyWorkplaceId)) {
                    self::renderAccessDenied((string) ($scope['reason'] ?? 'requested_station_out_of_scope'), $bodyWorkplaceId);
                    return;
                }
            }
            $query = self::scheduleWeekQueryParameters($input);
            if (array_key_exists('period_year', $query) && ($query['period_year'] === '0' || $query['period_number'] === '0')) {
                if (Request::isAjax()) JsonResponse::send(['success' => false, 'message' => 'El periodo solicitado no es válido.'], 422, ['Cache-Control' => 'private, no-store']);
                self::renderAccessDenied('invalid_period_selection', $bodyWorkplaceId);
                return;
            }
            if ($bodyWorkplaceId !== null) $query['workplace_id'] = (string) $bodyWorkplaceId;
            if (Request::isAjax()) {
                $this->renderDashboardWorkspace('schedule-week', false, $query, true);
                return;
            }
            $token = $this->storeChecadorNavigationState(Request::uri(), $query);
            self::redirect(Request::uri() . '?nav_state=' . rawurlencode($token));
        } else {
            $query = Request::query();
            if (array_key_exists('nav_state', $query)) {
                $token = is_string($query['nav_state']) ? $query['nav_state'] : '';
                $restored = count($query) === 1 ? $this->loadChecadorNavigationState(Request::uri(), $token) : null;
                if ($restored === null) {
                    http_response_code(400);
                    self::renderAccessDenied('navigation_state_expired', null);
                    return;
                }
                $query = $restored;
                $navigationStateRestored = true;
            }
        }
        if (Request::method() === 'GET' && !$navigationStateRestored && $query === []) {
            $legacy = Session::get('checador_schedule_week_navigation');
            if (is_array($legacy)) {
                Session::remove('checador_schedule_week_navigation');
                $query = $legacy;
            }
        }
        $safeQuery = self::scheduleWeekQueryParameters($query);
        if (array_key_exists('workplace_id', $query)) {
            $safeQuery['workplace_id'] = is_scalar($query['workplace_id']) ? trim((string) $query['workplace_id']) : '';
        }
        $this->renderDashboardWorkspace('schedule-week', false, $safeQuery);
    }

    /** Create a session-bound, finite M03 rotation proposal. */
    public function scheduleRotationPreview(): void
    {
        $input = Request::all();
        $csrf = is_string($input['_csrf_token'] ?? null) ? trim($input['_csrf_token'])
            : trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
        if (!CsrfToken::validate($csrf)) {
            JsonResponse::send(['ok' => false, 'code' => 'csrf_invalid', 'message' => 'Actualiza la página antes de generar la vista previa.'], 419, ['Cache-Control' => 'private, no-store']);
        }
        $allowed = ['_csrf_token', 'workplace_id', 'start_date', 'mode', 'horizon', 'worker_ids', 'sequence', 'group_offset', 'worker_offsets', 'reason'];
        if (array_diff(array_keys($input), $allowed) !== []) {
            JsonResponse::send(['ok' => false, 'code' => 'invalid_request', 'message' => 'Los datos de la rotación no son válidos.'], 422, ['Cache-Control' => 'private, no-store']);
        }
        $user = Auth::user();
        $workplaceId = self::positiveInteger($input['workplace_id'] ?? null);
        if ($user === null) {
            JsonResponse::send(['ok' => false, 'code' => 'unauthenticated', 'message' => 'La sesión ya no es válida.'], 401, ['Cache-Control' => 'private, no-store']);
        }
        if ($workplaceId === null || !(ChecadorAccessService::authorizeScheduling($workplaceId, 'editar')['allowed'] ?? false)) {
            JsonResponse::send(['ok' => false, 'code' => 'permission_denied', 'message' => 'No tienes permiso para preparar una rotación en esta localidad.'], 403, ['Cache-Control' => 'private, no-store']);
        }
        $result = (new ChecadorScheduleRotationPreviewService())->preview($user, $workplaceId, $input);
        $status = (int) ($result['status'] ?? (($result['ok'] ?? false) ? 200 : 422));
        unset($result['status']);
        if (($result['ok'] ?? false) === true && is_array($result['preview'] ?? null)) {
            $preview = &$result['preview'];
            $fingerprint = strtolower((string) ($preview['_confirmation_fingerprint'] ?? ''));
            if (($preview['can_confirm'] ?? false) === true && preg_match('/\A[a-f0-9]{64}\z/', $fingerprint) === 1) {
                $token = bin2hex(random_bytes(24));
                $now = time();
                $stored = Session::get('checador_schedule_rotation_previews', []);
                $stored = is_array($stored) ? $stored : [];
                foreach ($stored as $existingToken => $state) {
                    if (!is_array($state) || (int) ($state['expires_at'] ?? 0) <= $now) unset($stored[$existingToken]);
                }
                $stored[$token] = [
                    'actor_id' => (int) $user->id,
                    'workplace_id' => $workplaceId,
                    'input' => array_diff_key($input, ['_csrf_token' => true]),
                    'confirmation_fingerprint' => $fingerprint,
                    'created_at' => $now,
                    'expires_at' => $now + 1800,
                ];
                if (count($stored) > 8) $stored = array_slice($stored, -8, null, true);
                Session::set('checador_schedule_rotation_previews', $stored);
                $preview['confirmation_token'] = $token;
            }
            unset($preview['_confirmation_fingerprint'], $preview['_template_versions'], $preview['_before_assignments']);
            unset($preview);
        }
        JsonResponse::send($result, $status, ['Cache-Control' => 'private, no-store']);
    }

    /** Confirm exactly one unexpired session-bound preview and commit it atomically. */
    public function scheduleRotationConfirm(): void
    {
        $input = Request::all();
        $csrf = is_string($input['_csrf_token'] ?? null) ? trim($input['_csrf_token'])
            : trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
        if (!CsrfToken::validate($csrf)) {
            JsonResponse::send(['ok' => false, 'code' => 'csrf_invalid', 'message' => 'Actualiza la página antes de confirmar la programación.'], 419, ['Cache-Control' => 'private, no-store']);
        }
        if (array_diff(array_keys($input), ['_csrf_token', 'confirmation_token']) !== []) {
            JsonResponse::send(['ok' => false, 'code' => 'invalid_request', 'message' => 'La confirmación no admite asignaciones ni datos adicionales del navegador.'], 422, ['Cache-Control' => 'private, no-store']);
        }
        $token = is_string($input['confirmation_token'] ?? null) ? strtolower(trim($input['confirmation_token'])) : '';
        if (preg_match('/\A[a-f0-9]{48}\z/', $token) !== 1) {
            JsonResponse::send(['ok' => false, 'code' => 'preview_token_invalid', 'message' => 'Genera una vista previa nueva antes de confirmar.'], 409, ['Cache-Control' => 'private, no-store']);
        }
        $user = Auth::user();
        if ($user === null) {
            JsonResponse::send(['ok' => false, 'code' => 'unauthenticated', 'message' => 'La sesión ya no es válida.'], 401, ['Cache-Control' => 'private, no-store']);
        }
        $previews = Session::get('checador_schedule_rotation_previews', []);
        $state = is_array($previews) ? ($previews[$token] ?? null) : null;
        if (!is_array($state) || (int) ($state['actor_id'] ?? 0) !== (int) $user->id
            || (int) ($state['expires_at'] ?? 0) <= time() || !is_array($state['input'] ?? null)) {
            JsonResponse::send(['ok' => false, 'code' => 'preview_token_expired', 'message' => 'La vista previa venció. Genera una nueva propuesta.'], 409, ['Cache-Control' => 'private, no-store']);
        }
        $workplaceId = self::positiveInteger($state['workplace_id'] ?? null);
        if ($workplaceId === null || !(ChecadorAccessService::authorizeScheduling($workplaceId, 'editar')['allowed'] ?? false)) {
            JsonResponse::send(['ok' => false, 'code' => 'permission_denied', 'message' => 'Tu permiso o localidad autorizada cambió; no se guardó ninguna asignación.'], 403, ['Cache-Control' => 'private, no-store']);
        }
        $writeInput = $state['input'];
        $writeInput['workplace_id'] = $workplaceId;
        $writeInput['idempotency_key'] = $token;
        $writeInput['confirmation_fingerprint'] = (string) ($state['confirmation_fingerprint'] ?? '');
        $result = (new ChecadorWeeklyScheduleSqlWriteService())->createRotationBatch($user, $writeInput);
        if (($result['ok'] ?? false) !== true) {
            $error = (string) ($result['error'] ?? 'database_write_failed');
            $message = match ($error) {
                'permission_denied' => 'Tu permiso efectivo ya no autoriza esta programación.',
                'membership_unverified', 'membership_conflict', 'invalid_membership_date' => 'Cambió o no se pudo verificar la adscripción de un colaborador. Genera una vista previa nueva.',
                'template_not_allowed', 'invalid_template_segments' => 'Cambió una plantilla M04 o dejó de estar autorizada. Genera una vista previa nueva.',
                'preview_stale' => 'La programación, adscripción o catálogo cambió desde la vista previa. Revisa una propuesta nueva.',
                'preview_conflict', 'assignment_conflict' => 'Hay un cambio temporal que se cruza con la rotación. No se guardó ninguna asignación.',
                'coverage_overlap_conflict' => 'Hay una solicitud o cobertura activa en el periodo. Resuélvela antes de confirmar.',
                'same_day_not_safe' => 'No se permiten cambios para hoy o fechas anteriores porque las jornadas o marcaciones pueden estar en proceso.',
                'journey_already_materialized' => 'Una jornada ya fue materializada en el periodo. No se modificó.',
                'idempotency_conflict' => 'Esta confirmación ya corresponde a otra propuesta. Genera una vista previa nueva.',
                'idempotency_readback_failed', 'readback_mismatch', 'audit_readback_failed' => 'No se pudo verificar la lectura completa del lote. Reintenta la misma confirmación para comprobar su resultado.',
                'concurrent_write_busy' => 'Otra operación de programación está en curso. Reintenta la misma confirmación.',
                'm03_demo_mode_read_only' => 'La escritura de programación no está disponible en el modo de demostración.',
                default => 'No se confirmó el lote completo. No se muestra éxito; reintenta la misma confirmación para comprobar el resultado.',
            };
            JsonResponse::send(['ok' => false, 'code' => $error, 'message' => $message], (int) ($result['status'] ?? 503), ['Cache-Control' => 'private, no-store']);
        }
        JsonResponse::send([
            'ok' => true,
            'message' => 'Programación guardada correctamente.',
            'data' => [
                'assignment_count' => count($result['assignments'] ?? []),
                'replayed' => (bool) ($result['replayed'] ?? false),
                'post_horizon' => $result['post_horizon'] ?? [],
            ],
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function weeklyAttendance(): void
    {
        $query = Request::query();
        $allowedQueryKeys = ['period_year', 'period_number', 'workplace_id', 'date_block'];
        if (array_diff(array_keys($query), $allowedQueryKeys) !== []) {
            self::renderAccessDenied('invalid_period_selection', null);
            return;
        }
        $access = ChecadorAccessService::authorize(null);
        if (empty($access['allowed'])) {
            self::renderAccessDenied((string) ($access['reason'] ?? 'authorization_lookup_failed'), null);
            return;
        }
        $workplaces = is_array($access['workplaces'] ?? null) ? $access['workplaces'] : [];
        $authorizedIds = array_values(array_filter(array_map('intval', array_column($workplaces, 'id'))));
        $queryWorkplaceId = self::positiveInteger($query['workplace_id'] ?? null);
        if (array_key_exists('workplace_id', $query) && $queryWorkplaceId === null) {
            self::renderAccessDenied('invalid_station_selection', null);
            return;
        }
        $workplaceId = $queryWorkplaceId ?? $this->sessionWorkplaceId($access);
        if (($workplaceId !== null && (!in_array($workplaceId, $authorizedIds, true)
                || empty(ChecadorAccessService::authorize($workplaceId)['allowed'])
                || !ModuleStationService::setChecadorWorkplaceContext($workplaceId)))) {
            self::renderAccessDenied('requested_station_out_of_scope', $workplaceId);
            return;
        }
        $message = '';
        $period = null;
        $periodYear = self::positiveInteger($query['period_year'] ?? null);
        $periodNumber = self::positiveInteger($query['period_number'] ?? null);
        $requestedDateBlock = self::positiveInteger($query['date_block'] ?? null);
        if (array_key_exists('date_block', $query) && $requestedDateBlock === null) {
            self::renderAccessDenied('invalid_period_selection', $workplaceId);
            return;
        }
        if (array_key_exists('period_year', $query) !== array_key_exists('period_number', $query)
            || (array_key_exists('period_year', $query) && ($periodYear === null || $periodNumber === null))) {
            self::renderAccessDenied('invalid_period_selection', $workplaceId);
            return;
        }
        if ($workplaceId !== null) {
            $period = $periodYear !== null && $periodNumber !== null
                ? \App\Services\ChecadorPayrollPeriodService::byNumber($workplaceId, $periodYear, $periodNumber)
                : self::currentPayrollPeriodForWorkplace($workplaceId, $authorizedIds);
            if ($period === null) $message = 'No fue posible confirmar el periodo institucional de la estación.';
        }
        $todayLocal = $workplaceId !== null
            ? (self::currentLocalDateForWorkplace($workplaceId, $authorizedIds) ?? '') : '';
        if ($workplaceId !== null && $period === null && $todayLocal !== '') {
            $periodConfiguration = \App\Services\ChecadorPayrollPeriodConfigurationService::resolveForDate($workplaceId, $todayLocal);
            if (($periodConfiguration['status'] ?? '') === 'unconfigured') {
                $message = 'La localidad aún no tiene periodicidad institucional configurada. No se calcularon fechas ni resultados del periodo.';
            } elseif (in_array(($periodConfiguration['status'] ?? ''), ['unavailable', 'history_invalid'], true)) {
                $message = 'No se pudo verificar la configuración institucional de periodos. No se calcularon fechas ni resultados.';
            }
        }
        $dates = is_array($period['dates'] ?? null) ? $period['dates'] : [];
        if ($workplaceId === null) $message = 'Selecciona una estación autorizada.';
        elseif ($dates === [] && $message === '') $message = 'No se pudo resolver un periodo de nómina válido.';
        $model = $workplaceId !== null && $dates !== []
            ? self::weeklyAttendanceModel($workplaceId, $period, $dates, $authorizedIds)
            : ['rows' => [], 'message' => ''];
        if (($model['message'] ?? '') !== '') $message = (string) $model['message'];
        $selectedDateBlock = self::selectedPayrollPresentationBlock($period, $requestedDateBlock, $todayLocal);
        if ($period !== null && $selectedDateBlock === null) {
            self::renderAccessDenied('invalid_period_selection', $workplaceId);
            return;
        }
        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('Dirección de Operaciones', '/departamento-operativo');
        Breadcrumb::add('Recursos Humanos', '/departamento-operativo/recursos-humanos');
        Breadcrumb::add('Checador', '/departamento-operativo/recursos-humanos/checador');
        Breadcrumb::add('Asistencia por periodo', '');
        $this->renderWeeklyAttendance($access, $workplaceId, $period, $dates, $model['rows'] ?? [], $message, $todayLocal, $selectedDateBlock ?? 1);
    }

    public function weeklyAttendanceData(): void
    {
        $this->requireWeeklyJsonRequest();
        $payload = Request::json();
        $keys = array_keys($payload);
        sort($keys);
        $workplaceId = self::positiveInteger($payload['workplace_id'] ?? null);
        $periodYear = self::positiveInteger($payload['period_year'] ?? null);
        $periodNumber = self::positiveInteger($payload['period_number'] ?? null);
        $direction = is_string($payload['direction'] ?? null) ? trim($payload['direction']) : '';
        $validKeys = in_array($keys, [
            ['period_number', 'period_year', 'workplace_id'],
            ['direction', 'period_number', 'period_year', 'workplace_id'],
            ['date_block', 'period_number', 'period_year', 'workplace_id'],
            ['date_block', 'direction', 'period_number', 'period_year', 'workplace_id'],
        ], true);
        $requestedDateBlock = self::positiveInteger($payload['date_block'] ?? null);
        if (array_key_exists('date_block', $payload)
            && ($requestedDateBlock === null || $requestedDateBlock > 3)) $validKeys = false;
        if (!$validKeys || $workplaceId === null || $periodYear === null || $periodNumber === null
            || !in_array($direction, ['', 'previous', 'next', 'current'], true)) {
            JsonResponse::send(['success' => false, 'message' => 'Selecciona una estación y un periodo institucional válido.'], 422, ['Cache-Control' => 'private, no-store']);
        }
        $access = ChecadorAccessService::authorize($workplaceId);
        if (empty($access['allowed']) || !ModuleStationService::setChecadorWorkplaceContext($workplaceId)) {
            JsonResponse::send(['success' => false, 'message' => 'No se autorizó la consulta para la localidad seleccionada.'], 403, ['Cache-Control' => 'private, no-store']);
        }
        $authorizedIds = array_values(array_filter(array_map('intval', array_column($access['workplaces'] ?? [], 'id'))));
        if (!in_array($workplaceId, $authorizedIds, true)) {
            JsonResponse::send(['success' => false, 'message' => 'No se autorizó la consulta para la localidad seleccionada.'], 403, ['Cache-Control' => 'private, no-store']);
        }
        $period = $direction === 'current'
            ? self::currentPayrollPeriodForWorkplace($workplaceId, $authorizedIds)
            : \App\Services\ChecadorPayrollPeriodService::byNumber($workplaceId, $periodYear, $periodNumber);
        if ($period !== null && in_array($direction, ['previous', 'next'], true)) {
            $period = \App\Services\ChecadorPayrollPeriodService::adjacent($period, $direction === 'previous' ? -1 : 1);
        }
        if ($period === null) {
            JsonResponse::send(['success' => false, 'message' => 'No se pudo resolver el periodo solicitado para la estación.'], 422, ['Cache-Control' => 'private, no-store']);
        }
        $dates = $period['dates'];
        $model = self::weeklyAttendanceModel($workplaceId, $period, $dates, $authorizedIds);
        $todayLocal = self::currentLocalDateForWorkplace($workplaceId, $authorizedIds) ?? '';
        $selectedDateBlock = $direction === 'current'
            ? (self::selectedPayrollPresentationBlock($period, null, $todayLocal) ?? 1)
            : (self::selectedPayrollPresentationBlock($period, $requestedDateBlock, $todayLocal) ?? 1);
        $viewData = $this->weeklyAttendanceViewData($access, $workplaceId, $period, $dates, $model['rows'], $model['message'], $todayLocal, $selectedDateBlock);
        ob_start();
        View::renderPartial('departamento-operativo/2-recursos-humanos/checador/weekly-attendance', $viewData);
        $html = (string) ob_get_clean();
        JsonResponse::send(['success' => true, 'html' => $html], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function weeklyAttendanceDetail(): void
    {
        $this->requireWeeklyJsonRequest();
        $payload = Request::json();
        $keys = array_keys($payload);
        sort($keys);
        $workplaceId = self::positiveInteger($payload['workplace_id'] ?? null);
        $workerId = self::positiveInteger($payload['worker_id'] ?? null);
        $periodYear = self::positiveInteger($payload['period_year'] ?? null);
        $periodNumber = self::positiveInteger($payload['period_number'] ?? null);
        $legacyWeekStart = is_string($payload['week_start'] ?? null) ? trim($payload['week_start']) : '';
        $date = is_string($payload['date'] ?? null) ? trim($payload['date']) : '';
        $period = $workplaceId !== null && $periodYear !== null && $periodNumber !== null
            ? \App\Services\ChecadorPayrollPeriodService::byNumber($workplaceId, $periodYear, $periodNumber)
            : null;
        $legacyWeekDates = self::isCivilDate($legacyWeekStart) && ChecadorWeeklyScheduleService::monday($legacyWeekStart) === $legacyWeekStart
            ? array_column(ChecadorWeeklyScheduleService::dates($legacyWeekStart), 'date') : [];
        $isPeriodRequest = $keys === ['date', 'period_number', 'period_year', 'worker_id', 'workplace_id'];
        $isLegacyRequest = $keys === ['date', 'week_start', 'worker_id', 'workplace_id'];
        $dateInPeriod = is_array($period) && in_array($date, array_column($period['dates'] ?? [], 'date'), true);
        $dateInLegacyWeek = in_array($date, $legacyWeekDates, true);
        if ((!$isPeriodRequest && !$isLegacyRequest) || $workplaceId === null || $workerId === null
            || !self::isCivilDate($date) || !($isPeriodRequest ? $dateInPeriod : $dateInLegacyWeek)) {
            JsonResponse::send(['success' => false, 'message' => 'El colaborador, la fecha o el periodo seleccionados no son válidos.'], 422, ['Cache-Control' => 'private, no-store']);
        }
        $access = ChecadorAccessService::authorize($workplaceId);
        if (empty($access['allowed']) || !ModuleStationService::setChecadorWorkplaceContext($workplaceId)) {
            JsonResponse::send(['success' => false, 'message' => 'No se autorizó el detalle para la localidad seleccionada.'], 403, ['Cache-Control' => 'private, no-store']);
        }
        $authorizedIds = array_values(array_filter(array_map('intval', array_column($access['workplaces'] ?? [], 'id'))));
        if (!in_array($workplaceId, $authorizedIds, true)) {
            JsonResponse::send(['success' => false, 'message' => 'No se autorizó el detalle para la localidad seleccionada.'], 403, ['Cache-Control' => 'private, no-store']);
        }
        $result = self::readDailySqlAttendance($workplaceId, $date, $workerId, false, $authorizedIds, ['workers' => []], null);
        $daily = $result['attendance_rows'][$workerId] ?? null;
        if (($result['state'] ?? '') !== 'success' || !is_array($daily)) {
            JsonResponse::send(['success' => false, 'message' => (string) ($result['state_message'] ?? 'No fue posible confirmar el detalle de asistencia.')], 422, ['Cache-Control' => 'private, no-store']);
        }
        $journey = is_array($result['weekly_journeys'][$workerId] ?? null) ? $result['weekly_journeys'][$workerId] : null;
        $confirmedRestDates = ($result['attendance_coverage']['complete'] ?? false) === true
            && ($daily['status'] ?? '') === 'no_observed_event'
            && ($daily['schedule']['estado_jornada'] ?? '') === 'DAY_OFF'
            && empty($daily['schedule_error']) ? [$date] : [];
        $dayMonday = ChecadorWeeklyScheduleService::monday($date);
        $projection = $dayMonday === null
            ? ['days' => []]
            : ChecadorWeeklyAttendanceProjection::summarize($dayMonday, $journey === null ? [] : [$journey], $confirmedRestDates);
        $dayProjection = $projection['days'][$date] ?? [];
        $administrativeIncidences = is_array($result['administrative_incidences'][$workerId] ?? null)
            ? $result['administrative_incidences'][$workerId] : [];
        $administrativeReasonStatus = 'not_authorized';
        $incidenceReasons = [];
        $authorizedLateness = false;
        $activeLatenessAwaitingEvaluation = false;
        $automaticLateness = is_array($daily['automatic_lateness'] ?? null) ? $daily['automatic_lateness'] : null;
        $actor = Auth::user();
        if ($actor !== null && (ChecadorAccessService::authorizeIncidenceRead($workplaceId)['allowed'] ?? false) === true) {
            $m06Read = (new \App\Services\ChecadorAdministrativeIncidenceSqlService())->listForWorkplace(
                $actor, $workplaceId, ['worker_id' => $workerId, 'start_date' => $date, 'end_date' => $date],
                1, 100, 'start_date', 'asc'
            );
            $m06Data = is_array($m06Read['data'] ?? null) ? $m06Read['data'] : [];
            $m06Items = is_array($m06Data['items'] ?? null) ? $m06Data['items'] : [];
            $pagination = is_array($m06Data['pagination'] ?? null) ? $m06Data['pagination'] : [];
            $totalRecords = filter_var($pagination['total_records'] ?? null, FILTER_VALIDATE_INT);
            $totalPages = filter_var($pagination['total_pages'] ?? null, FILTER_VALIDATE_INT);
            $m06ReadComplete = ($m06Read['ok'] ?? false) === true
                && (int) ($pagination['page'] ?? 0) === 1
                && (int) ($pagination['per_page'] ?? 0) === 100
                && $totalRecords !== false && $totalRecords >= 0
                && $totalPages !== false && $totalPages === ($totalRecords === 0 ? 0 : (int) ceil($totalRecords / 100))
                && $totalPages <= 1 && count($m06Items) === $totalRecords;
            $authorizedLatenessCandidate = false;
            $activeLatenessCandidate = false;
            foreach ($m06Items as $incidence) {
                if (!is_array($incidence)
                    || (int) ($incidence['worker_id'] ?? 0) !== $workerId
                    || (int) ($incidence['workplace_id'] ?? 0) !== $workplaceId
                    || !self::isCivilDate((string) ($incidence['start_date'] ?? ''))
                    || !self::isCivilDate((string) ($incidence['end_date'] ?? ''))
                    || (string) $incidence['start_date'] > $date
                    || (string) $incidence['end_date'] < $date
                    || !in_array($incidence['category'] ?? null, \App\Services\ChecadorAdministrativeIncidenceSqlService::CATEGORIES, true)
                    || !in_array($incidence['current_status'] ?? null, ['PENDING_APPROVAL', 'RESOLVED_PENDING_AUTHORIZATION', 'ACTIVE', 'CANCELLED', 'SUPERSEDED', 'REVIEW_REQUIRED', 'REJECTED', 'REVOKED'], true)) {
                    $m06ReadComplete = false;
                    continue;
                }
                $revisions = is_array($incidence['revisions'] ?? null) ? $incidence['revisions'] : [];
                $currentRevision = (int) ($incidence['current_revision'] ?? 0);
                $activeRevision = null;
                foreach ($revisions as $revision) {
                    if (is_array($revision) && (int) ($revision['revision_number'] ?? 0) === $currentRevision) {
                        $activeRevision = $revision;
                        break;
                    }
                }
                $originalRevision = null;
                foreach ($revisions as $revision) {
                    if (is_array($revision) && (int) ($revision['revision_number'] ?? 0) === 1) {
                        $originalRevision = $revision;
                        break;
                    }
                }
                if ($currentRevision < 1 || !is_array($activeRevision)
                    || ($activeRevision['status'] ?? null) !== ($incidence['current_status'] ?? null)) {
                    $m06ReadComplete = false;
                    continue;
                }
                $hasValidIncidence = self::isEffectiveAuthorizedLateness($incidence, $workerId, $workplaceId, $date)
                    && ($activeRevision['status'] ?? null) === 'ACTIVE'
                    && (int) ($activeRevision['policy_id'] ?? 0) > 0
                    && (int) ($activeRevision['policy_id'] ?? 0) === (int) ($automaticLateness['policy_id'] ?? 0);
                if ($hasValidIncidence) $authorizedLatenessCandidate = true;
                if (self::isEffectiveAuthorizedLateness($incidence, $workerId, $workplaceId, $date)) {
                    $activeLatenessCandidate = true;
                }
                $incidenceReasons[] = [
                    'worker_id' => (int) ($incidence['worker_id'] ?? 0),
                    'workplace_id' => (int) ($incidence['workplace_id'] ?? 0),
                    'start_date' => (string) ($incidence['start_date'] ?? ''),
                    'end_date' => (string) ($incidence['end_date'] ?? ''),
                    'scope' => (string) ($incidence['scope'] ?? ''),
                    'category' => (string) ($incidence['category'] ?? ''),
                    'status' => (string) ($incidence['current_status'] ?? ''),
                    'revision' => $currentRevision,
                    'authorized' => $hasValidIncidence,
                    'original_reason' => is_string($originalRevision['reason'] ?? null) ? $originalRevision['reason'] : null,
                    'authorization_reason' => $hasValidIncidence && (int) ($activeRevision['approved_by_user_id'] ?? 0) > 0
                        && is_string($activeRevision['reason'] ?? null)
                        ? $activeRevision['reason'] : null,
                    'href' => '/departamento-operativo/recursos-humanos/checador/incidencias/' . $workerId . '/' . rawurlencode($date),
                ];
            }
            $administrativeReasonStatus = $m06ReadComplete ? 'ready' : 'unavailable';
            $effectiveM06Lateness = \App\Services\ChecadorAttendanceProjection::hasEffectiveAuthorizedLateness(
                $m06Items, $automaticLateness ?? [], $workerId, $workplaceId, $date
            );
            $authorizedLateness = $m06ReadComplete && $authorizedLatenessCandidate && $effectiveM06Lateness;
            $activeLatenessAwaitingEvaluation = $m06ReadComplete && $activeLatenessCandidate && !$effectiveM06Lateness;
            if (!$authorizedLateness) {
                foreach ($incidenceReasons as &$incidenceReason) $incidenceReason['authorized'] = false;
                unset($incidenceReason);
            }
        }
        $times = [];
        foreach (['ENTRY:1', 'EXIT:1', 'ENTRY:2', 'EXIT:2'] as $slotKey) {
            $slot = is_array($daily['slots'][$slotKey] ?? null) ? $daily['slots'][$slotKey] : [];
            $local = is_array($slot['time_local'] ?? null) ? $slot['time_local'] : null;
            $times[$slotKey] = [
                'time' => $local === null ? null : (string) ($local['time'] ?? ''),
                'ambiguous' => ($slot['ambiguous'] ?? false) === true,
            ];
        }
        $schedule = is_array($daily['schedule'] ?? null) ? $daily['schedule'] : null;
        $attendanceStatus = (string) ($daily['status'] ?? 'unknown');
        $confirmedSeconds = is_int($dayProjection['seconds'] ?? null) ? $dayProjection['seconds'] : null;
        $hasObservedMarks = array_filter($times, static fn(array $time): bool => (string) ($time['time'] ?? '') !== '' || ($time['ambiguous'] ?? false) === true) !== [];
        $scheduleState = strtoupper((string) ($schedule['estado_jornada'] ?? ''));
        $isUnscheduled = in_array($scheduleState, ['UNSCHEDULED', 'UNSCHEDULED_DAY'], true)
            || ($schedule === null && ($daily['schedule_error'] ?? '') === 'unassigned');
        $isRest = $scheduleState === 'DAY_OFF' || ($dayProjection['status'] ?? '') === 'rest';
        $hasAdministrativeIncidence = $authorizedLateness || (int) ($daily['incidence_count'] ?? 0) > 0 || $administrativeIncidences !== [];
        $isFuture = $date > gmdate('Y-m-d');
        $scheduleUnavailable = ($schedule === null || $schedule === []) && !$isUnscheduled;
        $hasKnownSchedule = $schedule !== null && $schedule !== [] && !$isUnscheduled;
        $showFutureScheduleOnly = $isFuture && !$hasObservedMarks && $hasKnownSchedule && !$isRest
            && !$authorizedLateness && !$hasAdministrativeIncidence;
        $missingSlotLabel = '';
        if ($attendanceStatus === 'incomplete' && $hasObservedMarks) {
            $hasEntry = (string) ($times['ENTRY:1']['time'] ?? '') !== '';
            $hasExit = (string) ($times['EXIT:1']['time'] ?? '') !== '';
            if ($hasEntry && !$hasExit) $missingSlotLabel = 'Salida no confirmada';
            elseif ($hasExit && !$hasEntry) $missingSlotLabel = 'Entrada no confirmada';
        }
        $attendancePresentation = ChecadorAttendanceResultPresentation::classify([
            'status' => $attendanceStatus,
            'automatic_lateness' => $automaticLateness,
            'authorized_lateness' => $authorizedLateness,
            'active_lateness_awaiting_evaluation' => $activeLatenessAwaitingEvaluation,
            'confirmed_seconds' => $confirmedSeconds,
            'has_marks' => $hasObservedMarks,
            'is_rest' => $isRest,
            'is_future' => $isFuture,
            'is_unscheduled' => $isUnscheduled,
            'schedule_unavailable' => $scheduleUnavailable,
            'has_incident' => $hasAdministrativeIncidence,
            'has_daily' => true,
            'show_future_schedule_only' => false,
            'missing_slot_label' => $missingSlotLabel,
        ]);
        $workplaceName = '';
        foreach ($access['workplaces'] ?? [] as $workplace) {
            if ((int) ($workplace['id'] ?? 0) === $workplaceId) $workplaceName = (string) ($workplace['nombre'] ?? '');
        }
        JsonResponse::send(['success' => true, 'data' => [
            'worker_id' => $workerId,
            'workplace_id' => $workplaceId,
            'worker_name' => (string) ($daily['full_name'] ?? 'Nombre no disponible'),
            'employee_number' => is_string($daily['employee_number'] ?? null) ? $daily['employee_number'] : null,
            'workplace_name' => $workplaceName !== '' ? $workplaceName : 'Localidad autorizada',
            'date' => $date,
            'schedule' => $schedule,
            'schedule_error' => (string) ($daily['schedule_error'] ?? ''),
            'times' => $times,
            'attendance_status' => $attendanceStatus,
            'automatic_lateness' => $automaticLateness,
            'administrative_evaluation' => is_array($daily['administrative_evaluation'] ?? null) ? $daily['administrative_evaluation'] : null,
            'confirmed_seconds' => $confirmedSeconds,
            'attendance_presentation' => $attendancePresentation,
            'incidences' => $administrativeIncidences,
            'authorized_lateness' => $authorizedLateness,
            'active_lateness_awaiting_evaluation' => $activeLatenessAwaitingEvaluation,
            'incidence_reason_status' => $administrativeReasonStatus,
            'incidence_reasons' => $incidenceReasons,
        ]], 200, ['Cache-Control' => 'private, no-store']);
    }

    /** Resolve the period containing the station's current local civil date. */
    private static function currentPayrollPeriodForWorkplace(int $workplaceId, array $authorizedIds): ?array
    {
        if ($workplaceId < 1 || !in_array($workplaceId, $authorizedIds, true)) return null;
        $localDate = self::currentLocalDateForWorkplace($workplaceId, $authorizedIds);
        return $localDate !== null
            ? \App\Services\ChecadorPayrollPeriodService::currentForDate($workplaceId, $localDate)
            : null;
    }

    /** Resolve the authoritative current civil date in the authorized station timezone. */
    private static function currentLocalDateForWorkplace(int $workplaceId, array $authorizedIds): ?string
    {
        if ($workplaceId < 1 || !in_array($workplaceId, $authorizedIds, true)) return null;
        $today = (new ChecadorDailyAttendanceSqlReadService())->resolveCurrentLocalDay($workplaceId, $authorizedIds);
        $localDate = ($today['ok'] ?? false) === true ? (string) ($today['data']['local_date'] ?? '') : '';
        return self::isCivilDate($localDate) ? $localDate : null;
    }

    private function renderWeeklyAttendance(array $access, ?int $workplaceId, ?array $period, array $dates, array $rows, string $message, string $todayLocal, int $selectedDateBlock = 1): void
    {
        View::render('departamento-operativo/2-recursos-humanos/checador/weekly-attendance',
            $this->weeklyAttendanceViewData($access, $workplaceId, $period, $dates, $rows, $message, $todayLocal, $selectedDateBlock),
            'departamento-operativo'
        );
    }

    private function weeklyAttendanceViewData(array $access, ?int $workplaceId, ?array $period, array $dates, array $rows, string $message, string $todayLocal, int $selectedDateBlock = 1): array
    {
        $workplaceName = '';
        foreach ($access['workplaces'] ?? [] as $workplace) {
            if ((int) ($workplace['id'] ?? 0) === (int) ($workplaceId ?? 0)) $workplaceName = (string) ($workplace['nombre'] ?? '');
        }
        return [
            'title' => 'Asistencia por periodo',
            'moduleStationKey' => ChecadorAccessService::MODULE_KEY,
            'moduleStationForceSelector' => (int) ($access['position_id'] ?? 0) === 13,
            'nombreBadgeEstacion' => $workplaceName,
            'selectedWorkplaceId' => $workplaceId,
            'selectedWorkplaceName' => $workplaceName,
            'period' => $period,
            'periodYear' => (int) ($period['year'] ?? 0),
            'periodNumber' => (int) ($period['number'] ?? 0),
            'periodType' => (string) ($period['type'] ?? ''),
            'periodStart' => (string) ($period['start_date'] ?? ''),
            'periodEnd' => (string) ($period['end_date'] ?? ''),
            'periodConfigurationStatus' => (string) ($period['configuration_status'] ?? 'unavailable'),
            'periodConfigurationSource' => (string) ($period['configuration_source'] ?? 'none'),
            'periodConfigurationCadence' => (string) (($period['type'] ?? '') === 'week' ? 'SEMANAL' : (($period['type'] ?? '') === 'fortnight' ? 'QUINCENAL' : '')),
            'selectedDateBlock' => $selectedDateBlock,
            'todayLocal' => $todayLocal,
            'weekDates' => $dates,
            'weeklyRows' => $rows,
            'stateMessage' => $message,
            'weeklyDataUrl' => '/departamento-operativo/recursos-humanos/checador/asistencia-semanal/data',
            'weeklyDetailUrl' => '/departamento-operativo/recursos-humanos/checador/asistencia-semanal/detalle',
            'scripts' => [
                '/assets/js/vendor.min.js',
                '/assets/libs/datatables.net/js/jquery.dataTables.min.js',
                '/assets/js/core/module-station-selector.js',
                '/assets/js/departamento-operativo/2-recursos-humanos/checador.module-station.init.js?v=20261120-journeys-1',
                '/assets/js/departamento-operativo/2-recursos-humanos/checador.weekly-attendance.init.js',
            ],
            'links' => ['/assets/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css'],
            'help' => false,
        ];
    }

    /** @param list<array{date:string,label:string,weekday:string}> $dates @param list<int> $authorizedIds */
    private static function weeklyAttendanceModel(int $workplaceId, array $period, array $dates, array $authorizedIds): array
    {
        $rows = [];
        $days = [];
        $message = '';
        $periodDates = array_values(array_filter(array_map(static fn(array $d): string => (string) ($d['date'] ?? ''), $dates)));
        $periodContext = $periodDates !== [] ? [
            'start_date' => min($periodDates),
            'end_date' => max($periodDates),
            'schedules_by_monday' => [],
            'can_read_evaluations' => null,
            'incidences_range_by_worker' => null,
            'incidences_range_error' => null,
        ] : null;
        foreach ($dates as $day) {
            $date = (string) ($day['date'] ?? '');
            $result = self::readDailySqlAttendance($workplaceId, $date, null, false, $authorizedIds, ['workers' => []], null, $periodContext);
            if (($result['state'] ?? '') !== 'success') {
                return ['rows' => [], 'message' => 'No fue posible confirmar la información de todos los días del periodo. Vuelve a consultar.'];
            }
            $days[$date] = $result;
            if (!in_array(($result['coverage_read_status'] ?? ''), ['ready', 'none'], true)
                || ($result['weekly_journeys_complete'] ?? false) !== true
                || ($result['attendance_roster']['status'] ?? '') !== 'ready') {
                $message = 'Algunos datos del periodo no pudieron confirmarse. Los totales quedan pendientes.';
            }
            foreach ($result['attendance_rows'] ?? [] as $workerId => $row) {
                if (!is_array($row)) continue;
                $id = (int) $workerId;
                $incidences = $result['administrative_incidences'][$id] ?? null;
                $row['weekly_administrative_status_label'] = ChecadorAttendanceProjection::weeklyAdministrativeStatusLabel($row);
                $hasActiveM06Lateness = is_array($incidences) && count(array_filter(
                    $incidences,
                    static function (mixed $item) use ($id, $workplaceId, $date): bool {
                        return is_array($item) && self::isEffectiveAuthorizedLateness($item, $id, $workplaceId, $date);
                    }
                )) > 0;
                $row['authorized_lateness'] = \App\Services\ChecadorAttendanceProjection::hasEffectiveAuthorizedLateness(
                    is_array($incidences) ? $incidences : [], is_array($row['automatic_lateness'] ?? null) ? $row['automatic_lateness'] : [],
                    $id, $workplaceId, $date
                );
                $row['active_lateness_awaiting_evaluation'] = $hasActiveM06Lateness && !$row['authorized_lateness'];
                $rows[$id]['worker_id'] = $id;
                $rows[$id]['name'] = (string) ($row['full_name'] ?? 'Nombre no disponible');
                $rows[$id]['employee_number'] = trim((string) ($row['employee_number'] ?? ''));
                $rows[$id]['days'][$date] = $row;
            }
        }
        foreach ($rows as $id => &$row) {
            $journeys = [];
            $confirmedRestDates = [];
            $safe = count($days) === count($dates);
            foreach ($dates as $day) {
                $date = (string) $day['date'];
                $result = $days[$date] ?? [];
                if (!in_array(($result['coverage_read_status'] ?? ''), ['ready', 'none'], true)
                    || ($result['weekly_journeys_complete'] ?? false) !== true
                    || ($result['attendance_roster']['status'] ?? '') !== 'ready') $safe = false;
                if (isset($result['weekly_journeys'][$id])) $journeys[] = $result['weekly_journeys'][$id];
                $dailyRow = $row['days'][$date] ?? null;
                if (is_array($dailyRow) && !isset($result['weekly_journeys'][$id])
                    && ($result['attendance_coverage']['complete'] ?? false) === true
                    && ($dailyRow['status'] ?? '') === 'no_observed_event'
                    && ($dailyRow['schedule']['estado_jornada'] ?? '') === 'DAY_OFF'
                    && empty($dailyRow['schedule_error'])) $confirmedRestDates[] = $date;
            }
            $projection = \App\Services\ChecadorPayrollAttendanceProjection::summarize($dates, $journeys, $confirmedRestDates);
            $row['total_seconds'] = $safe ? $projection['total_seconds'] : null;
            $row['projection'] = $projection;
        }
        unset($row);
        return ['rows' => $rows, 'message' => $message];
    }

    private function requireWeeklyJsonRequest(): void
    {
        $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''), 2)[0]));
        $requestedWith = strtoupper(trim((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')));
        if (Request::method() !== 'POST' || $contentType !== 'application/json' || $requestedWith !== 'XMLHTTPREQUEST') {
            JsonResponse::send(['success' => false, 'message' => 'La solicitud de asistencia semanal no tiene un formato válido.'], 415, ['Cache-Control' => 'private, no-store']);
        }
        $csrf = trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
        if (!CsrfToken::validate($csrf)) {
            JsonResponse::send(['success' => false, 'message' => 'La sesión venció. Recarga la página e inténtalo de nuevo.'], 419, ['Cache-Control' => 'private, no-store']);
        }
    }

    public function dailyAttendance(): void
    {
        if (Request::method() === 'GET') {
            $navigation = $this->readOnlyNavigation(['workplace_id', 'worker_id', 'date']);
            if ($navigation['restored']) {
                $filters = $navigation['filters'];
                $workplaceId = self::positiveInteger($filters['workplace_id'] ?? null);
                $date = is_string($filters['date'] ?? null) ? $filters['date'] : '';
                $workerId = ($filters['worker_id'] ?? '') === '' ? null : self::positiveInteger($filters['worker_id']);
                $scope = $workplaceId === null ? ['allowed' => false, 'reason' => 'invalid_station_selection']
                    : ChecadorAccessService::authorizeAdministrativeConsultation($workplaceId, 'daily-attendance');
                if (!($scope['allowed'] ?? false) || !self::isCivilDate($date)
                    || (($filters['worker_id'] ?? '') !== '' && $workerId === null)
                    || !ModuleStationService::setChecadorWorkplaceContext($workplaceId)) {
                    self::renderAccessDenied((string) ($scope['reason'] ?? 'requested_station_out_of_scope'), $workplaceId);
                    return;
                }
                $this->renderDashboardWorkspace('daily-attendance', false, ['date' => $date, 'worker_id' => $workerId]);
                return;
            }
        }
        if (Request::method() === 'POST') {
            $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''), 2)[0]));
            if (in_array($contentType, ['application/x-www-form-urlencoded', 'multipart/form-data'], true)) {
                $input = Request::all();
                $token = is_string($input['_csrf_token'] ?? null) ? trim($input['_csrf_token']) : '';
                $workplaceId = self::positiveInteger($input['workplace_id'] ?? null);
                $date = is_string($input['date'] ?? null) ? trim($input['date']) : '';
                $workerId = self::positiveInteger($input['worker_id'] ?? null);
                $keys = array_values(array_diff(array_keys($input), ['_csrf_token']));
                if (!CsrfToken::validate($token) || $keys === [] || array_diff($keys, ['workplace_id', 'date', 'worker_id']) !== []) {
                    http_response_code(419);
                    self::renderAccessDenied('csrf_invalid', null);
                    return;
                }
                $scope = $workplaceId === null ? ['allowed' => false, 'reason' => 'invalid_station_selection']
                    : ChecadorAccessService::authorizeAdministrativeConsultation($workplaceId, 'daily-attendance');
                if (!($scope['allowed'] ?? false) || $date === '' || !self::isCivilDate($date)
                    || (($input['worker_id'] ?? '') !== '' && $workerId === null)
                    || !ModuleStationService::setChecadorWorkplaceContext($workplaceId)) {
                    self::renderAccessDenied((string) ($scope['reason'] ?? 'requested_station_out_of_scope'), $workplaceId);
                    return;
                }
                $token = $this->storeChecadorNavigationState(Request::uri(), [
                    'workplace_id' => $workplaceId,
                    'date' => $date,
                    'worker_id' => $workerId ?? '',
                ]);
                self::redirect(Request::uri() . '?nav_state=' . rawurlencode($token));
            }
            $requestedWith = strtoupper(trim((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')));
            if ($contentType !== 'application/json' || $requestedWith !== 'XMLHTTPREQUEST') {
                JsonResponse::send([
                    'success' => false,
                    'error' => ['code' => 'invalid_request_format', 'message' => 'La solicitud de búsqueda no tiene un formato válido.'],
                ], 415, ['Cache-Control' => 'private, no-store']);
            }

            $payload = Request::json();
            $payloadKeys = array_keys($payload);
            sort($payloadKeys);
            $date = $payload['date'] ?? null;
            $workerId = $payload['worker_id'] ?? null;
            $validDate = $date === null || (is_string($date) && self::isCivilDate($date));
            $validWorkerId = $workerId === null
                || ((is_string($workerId) || is_int($workerId))
                    && filter_var($workerId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false);
            if ($payloadKeys !== ['date', 'worker_id'] || !$validDate || !$validWorkerId) {
                JsonResponse::send([
                    'success' => false,
                    'error' => ['code' => 'invalid_search_payload', 'message' => 'Selecciona una fecha y un filtro de colaborador válidos.'],
                ], 422, ['Cache-Control' => 'private, no-store']);
            }

            ob_start();
            $this->renderDashboardWorkspace('daily-attendance');
            $html = (string) ob_get_clean();
            $status = http_response_code();
            if ($status !== false && $status >= 400) {
                JsonResponse::send([
                    'success' => false,
                    'error' => ['code' => 'attendance_read_unavailable', 'message' => 'No fue posible consultar la asistencia para el alcance autorizado.'],
                ], $status, ['Cache-Control' => 'private, no-store']);
            }
            if (!str_contains($html, 'data-checador-attendance-results')) {
                JsonResponse::send([
                    'success' => false,
                    'error' => ['code' => 'attendance_context_unavailable', 'message' => 'No fue posible confirmar el contexto autorizado. Recarga la página.'],
                ], 403, ['Cache-Control' => 'private, no-store']);
            }

            JsonResponse::send(['success' => true, 'html' => $html], 200, ['Cache-Control' => 'private, no-store']);
        }

        $this->renderDashboardWorkspace('daily-attendance');
    }

    public function rolComodines(): void
    {
        $currentUser = Auth::user();
        if (!$currentUser) {
            self::renderAccessDenied('unauthenticated', null);
            return;
        }
        $positionId = (int) ($currentUser->id_puesto ?? 0);
        $userId = (int) ($currentUser->id ?? 0);
        if ($positionId !== 13 || !ChecadorV2PermissionService::allowsComodines(
            $userId,
            $positionId,
            ChecadorV2PermissionService::COMODINES_READ
        )) {
            self::renderAccessDenied('comodines_permission_denied', null);
            return;
        }

        $access = ChecadorAccessService::authorize(null);
        if (empty($access['allowed'])) {
            self::renderAccessDenied((string) ($access['reason'] ?? 'authorization_lookup_failed'), null);
            return;
        }

        $stationWorkplaces = is_array($access['station_workplaces'] ?? null)
            ? $access['station_workplaces']
            : [];
        $authorizedWorkplaceIds = array_values(array_map(
            static fn(array $item): int => (int) ($item['id'] ?? 0),
            $stationWorkplaces
        ));
        $workplaceId = $this->comodinesSessionWorkplaceId($access);
        if ($workplaceId !== null && !in_array($workplaceId, $authorizedWorkplaceIds, true)) {
            self::renderAccessDenied('requested_station_out_of_scope', $workplaceId);
            return;
        }

        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('Dirección de Operaciones', '/departamento-operativo');
        Breadcrumb::add('Recursos Humanos', '/departamento-operativo/recursos-humanos');
        Breadcrumb::add('Checador', '/departamento-operativo/recursos-humanos/checador');
        Breadcrumb::add('Rol de comodines', '');

        $selectedWorkplaceName = '';
        foreach ($stationWorkplaces as $workplace) {
            if ((int) ($workplace['id'] ?? 0) === (int) ($workplaceId ?? 0)) {
                $selectedWorkplaceName = (string) ($workplace['nombre'] ?? '');
                break;
            }
        }

        $roleReadAuthorization = $workplaceId === null
            ? ['allowed' => false, 'reason' => 'station_selection_required']
            : ChecadorRolComodinesService::authorizeCanonicalProgramming($workplaceId, 'read');
        $readModel = $workplaceId === null || empty($roleReadAuthorization['allowed'])
            ? ['ok' => false, 'error' => $workplaceId === null ? 'station_selection_required' : 'legacy_read_not_authorized']
            : ChecadorRolComodinesService::getChecadorReadModel(
                $workplaceId,
                $roleReadAuthorization['station_workplace_ids'] ?? []
            );
        $state = !empty($readModel['ok']) ? 'ready' : 'unavailable';
        $stateMessage = match ($readModel['error'] ?? '') {
            'station_selection_required' => 'Selecciona una estación autorizada para consultar sus programaciones.',
            'legacy_read_not_authorized' => 'Los registros históricos no están disponibles para este perfil. La consulta canónica usa sus permisos independientes.',
            'station_mapping_unavailable' => 'No se pudo resolver de forma única la relación entre la estación y la localidad.',
            'read_limit_exceeded' => 'La consulta excede el límite seguro de lectura. Solicita revisión administrativa.',
            default => $state === 'ready' ? '' : 'No se pudo consultar el rol de comodines de forma segura.',
        };
        $coverageWriter = new \App\Services\RolComodinesPortalWriterService();
        // The shared MariaDB is the canonical record. The Portal3 administration UI
        // must not depend on the API HTTP service to list or mutate coverage records.
        $coverageRead = $coverageWriter->listVisible($authorizedWorkplaceIds);
        $coverageReadMessage = match ((string) ($coverageRead['code'] ?? '')) {
            'coverage_scope_denied' => 'No se pudieron consultar coberturas fuera del alcance autorizado.',
            default => !empty($coverageRead['ok']) ? '' : 'No fue posible consultar las coberturas canónicas en este momento.',
        };
        $coverageRows = !empty($coverageRead['ok'])
            ? ChecadorRolComodinesService::coveragePresentationRows($coverageRead['data']['items'] ?? [])
            : [];
        $canRequestCoverageGrant = $currentUser instanceof \App\Models\Usuario
            && ChecadorV2PermissionService::allowsComodines(
                $userId,
                $positionId,
                ChecadorV2PermissionService::COMODINES_REQUEST
            );
        $canApproveCoverageGrant = $currentUser instanceof \App\Models\Usuario
            && ChecadorV2PermissionService::allowsComodines(
                $userId,
                $positionId,
                ChecadorV2PermissionService::COMODINES_APPROVE
            );
        $canCancelCoverageGrant = $currentUser instanceof \App\Models\Usuario
            && ChecadorV2PermissionService::allowsComodines(
                $userId,
                $positionId,
                ChecadorV2PermissionService::COMODINES_CANCEL
            );
        $coverageWorkplaces = $canRequestCoverageGrant && $workplaceId !== null
            ? array_values(array_filter(
                ChecadorRolComodinesService::coverageWorkplaces(0),
                static fn(array $workplace): bool => in_array((int) ($workplace['id'] ?? 0), $authorizedWorkplaceIds, true)
            ))
            : [];
        $coverageTemplates = [];
        $coverageTemplateCatalogReady = false;
        if ($canRequestCoverageGrant && $workplaceId !== null && !empty($coverageRead['ok'])) {
            $catalog = $coverageWriter->templateCatalog();
            if (!empty($catalog['ok']) && !empty($catalog['data']['complete'])) {
                $coverageTemplates = $catalog['data']['items'] ?? [];
                $coverageTemplateCatalogReady = true;
            }
        }
        $canRequestCoverage = $canRequestCoverageGrant
            && $workplaceId !== null
            && !empty($coverageRead['ok'])
            && $coverageTemplateCatalogReady
            && $coverageTemplates !== []
            && $coverageWorkplaces !== [];
        $returnHref = '/departamento-operativo/recursos-humanos/checador';

        View::render(
            'departamento-operativo/2-recursos-humanos/checador/role-comodines',
            [
                'title' => 'Rol de comodines',
                'roles' => $readModel['roles'] ?? [],
                'state' => $state,
                'stateMessage' => $stateMessage,
                'selectedWorkplaceId' => $workplaceId,
                'selectedWorkplaceName' => $selectedWorkplaceName,
                'coverageRows' => $coverageRows,
                'coverageReadState' => !empty($coverageRead['ok']) ? 'ready' : 'unavailable',
                'coverageReadMessage' => $coverageReadMessage,
                'coverageWorkplaces' => $coverageWorkplaces,
                'coverageTemplates' => $coverageTemplates,
                'canRequestCoverage' => $canRequestCoverage,
                'canReviewCoverage' => $canApproveCoverageGrant && !empty($coverageRead['ok']),
                'canCancelCoverage' => $canCancelCoverageGrant && !empty($coverageRead['ok']),
                'coverageCreateUrl' => '/departamento-operativo/recursos-humanos/checador/rol-comodines/coberturas',
                'coverageWorkersUrl' => '/departamento-operativo/recursos-humanos/checador/rol-comodines/trabajadores',
                'coverageDetailUrl' => '/departamento-operativo/recursos-humanos/checador/rol-comodines/coberturas',
                'workplaces' => $stationWorkplaces,
                'returnHref' => $returnHref,
                'moduleStationKey' => ChecadorAccessService::MODULE_KEY,
                'links' => [
                    '/assets/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css',
                    '/assets/libs/select2/dist/css/select2.min.css',
                    '/assets/css/select2-modal.css',
                ],
                'scripts' => [
                    '/assets/js/vendor.min.js',
                    '/assets/libs/datatables.net/js/jquery.dataTables.min.js',
                    '/assets/libs/select2/dist/js/select2.full.min.js',
                    '/assets/js/core/module-station-selector.js',
                    '/assets/js/departamento-operativo/2-recursos-humanos/checador.module-station.init.js?v=20261027-1',
                    '/assets/js/departamento-operativo/2-recursos-humanos/checador.role-comodines.datatable.init.js?v=20261201-9',
                    '/assets/js/departamento-operativo/2-recursos-humanos/checador.role-comodines.programming.init.js?v=20261123-1',
                ],
                'help' => false,
            ],
            'departamento-operativo'
        );
    }


    public function journeys(?string $workerIdPath = null, ?string $datePath = null): void
    {
        $navigation = $this->readOnlyNavigation(['workplace_id', 'worker_id', 'start_date', 'end_date', 'date', 'page', 'per_page', 'worker_search', 'detail_view']);
        $query = $navigation['filters'];
        $navigationStateRestored = $navigation['restored'];
        if (Request::method() === 'GET' && !$navigationStateRestored
            && ($query !== [] || $workerIdPath !== null || $datePath !== null)) {
            if ($workerIdPath !== null || $datePath !== null) {
                if (self::positiveInteger($workerIdPath) === null || !is_string($datePath) || !self::isCivilDate($datePath)) {
                    self::renderAccessDenied('invalid_station_selection', null); return;
                }
                $query = array_merge($query, ['worker_id' => $workerIdPath, 'start_date' => $datePath, 'end_date' => $datePath, 'detail_view' => '1']);
            }
            $legacyFilters = array_intersect_key($query, array_flip(['workplace_id', 'worker_id', 'start_date', 'end_date', 'page', 'detail_view']));
            $this->storeLegacyNavigation('checador_journeys_navigation', $legacyFilters);
            self::redirect('/departamento-operativo/recursos-humanos/checador/jornadas');
        }
        if (Request::method() === 'GET' && !$navigationStateRestored) {
            $legacy = Session::get('checador_journeys_navigation');
            if (is_array($legacy)) {
                Session::remove('checador_journeys_navigation');
                $token = $this->storeChecadorNavigationState(Request::uri(), $legacy);
                self::redirect(Request::uri() . '?nav_state=' . rawurlencode($token));
            }
        }
        if (Request::method() === 'POST' && ($query['detail_view'] ?? null) === '1') {
            $workerIdPath = is_scalar($query['worker_id'] ?? null) ? (string) $query['worker_id'] : null;
            $datePath = is_string($query['date'] ?? null) ? $query['date'] : (is_string($query['start_date'] ?? null) ? $query['start_date'] : null);
        }
        if ($workerIdPath !== null || $datePath !== null) {
            if (self::positiveInteger($workerIdPath) === null || !is_string($datePath) || !self::isCivilDate($datePath)) {
                self::renderAccessDenied('invalid_station_selection', null); return;
            }
            $query['worker_id'] = $workerIdPath;
            $query['start_date'] = $datePath;
            $query['end_date'] = $datePath;
        }
        $access = ChecadorAccessService::authorize(null);
        if (!($access['allowed'] ?? false)) {
            self::renderAccessDenied((string) ($access['reason'] ?? 'authorization_lookup_failed'), null);
            return;
        }
        $workplaces = is_array($access['workplaces'] ?? null) ? $access['workplaces'] : [];
        $isOperationsDirector = (int) ($access['position_id'] ?? 0) === 13;
        $rawWorkplace = $query['workplace_id'] ?? null;
        $workplaceId = $rawWorkplace === null ? null : (is_scalar($rawWorkplace) ? self::positiveInteger($rawWorkplace) : null);
        if (array_key_exists('workplace_id', $query) && $rawWorkplace !== '' && $workplaceId === null) {
            self::renderAccessDenied('invalid_station_selection', null);
            return;
        }
        if ($workplaceId === null) {
            $context = ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY);
            $contextId = self::positiveInteger($context['id_depto'] ?? $context['id_estacion'] ?? null);
            $savedContexts = Session::get('module_context') ?? [];
            $savedChecadorContext = $savedContexts[ChecadorAccessService::MODULE_KEY] ?? [];
            $hasSavedContext = !empty($savedChecadorContext['id_depto']) || !empty($savedChecadorContext['id_estacion']);
            if ($isOperationsDirector && !$hasSavedContext) {
                // ModuleStationService may infer a sole allowed workplace for
                // ordinary users; Dirección still must make an explicit choice.
                $contextId = null;
            }
            $authorizedIds = array_map('intval', array_column($workplaces, 'id'));
            $workplaceId = $contextId !== null && in_array($contextId, $authorizedIds, true)
                ? $contextId
                : (!$isOperationsDirector && isset($workplaces[0]['id']) ? (int) $workplaces[0]['id'] : null);
        }
        $selectedWorkplace = null;
        if ($workplaceId !== null) {
            $selectedAccess = ChecadorAccessService::authorize($workplaceId);
            if (!($selectedAccess['allowed'] ?? false)) {
                self::renderAccessDenied((string) ($selectedAccess['reason'] ?? 'requested_station_out_of_scope'), $workplaceId);
                return;
            }
            $authorizedIds = array_map('intval', array_column($workplaces, 'id'));
            if (!in_array($workplaceId, $authorizedIds, true)
                || !ModuleStationService::setChecadorWorkplaceContext($workplaceId)) {
                self::renderAccessDenied('requested_station_out_of_scope', $workplaceId);
                return;
            }
            foreach ($workplaces as $workplace) {
                if ((int) ($workplace['id'] ?? 0) === $workplaceId) { $selectedWorkplace = $workplace; break; }
            }
            if ($selectedWorkplace === null) {
                self::renderAccessDenied('requested_station_out_of_scope', $workplaceId);
                return;
            }
        }
        $readString = static function (string $key) use ($query): ?string {
            $value = $query[$key] ?? null;
            return is_string($value) && trim($value) !== '' ? trim($value) : null;
        };
        $startDate = $readString('start_date');
        $endDate = $readString('end_date');
        $workerRaw = $query['worker_id'] ?? null;
        $workerId = $workerRaw === null || $workerRaw === '' ? null : self::positiveInteger($workerRaw);
        $workerInvalid = $workerRaw !== null && $workerRaw !== '' && $workerId === null;
        $searchRaw = $query['worker_search'] ?? '';
        $workerSearch = is_string($searchRaw) ? trim($searchRaw) : '';
        $searchInvalid = !is_string($searchRaw)
            || (function_exists('mb_strlen') ? mb_strlen($workerSearch, 'UTF-8') : strlen($workerSearch)) > 120;
        $pageRaw = $query['page'] ?? 1;
        $page = self::positiveInteger($pageRaw);
        $pageInvalid = $page === null;
        $page ??= 1;
        $perPageRaw = $query['per_page'] ?? ChecadorJourneySqlReadService::DEFAULT_PAGE_SIZE;
        $perPage = self::positiveInteger($perPageRaw);
        $perPageInvalid = $perPage === null || !in_array($perPage, [25, 50, 75, 100], true);
        $perPage = $perPageInvalid ? ChecadorJourneySqlReadService::DEFAULT_PAGE_SIZE : $perPage;
        $state = $workplaceId === null ? 'selection_required' : 'filter_required';
        $stateMessage = $workplaceId === null
            ? 'Selecciona una estación o departamento autorizado para consultar su padrón y sus jornadas.'
            : 'Selecciona un rango de fechas locales para consultar jornadas persistidas.';
        $journeys = [];
        $rosterOptions = $workplaceId === null
            ? ['workers' => [], 'message' => 'Selecciona una localidad para cargar su padrón autorizado.']
            : self::journeyWorkerRosterOptions($workplaceId, $startDate, $endDate);
        $workerOptions = $rosterOptions['workers'];
        $workerOptionsMessage = $rosterOptions['message'];
        $pagination = ['page' => $page, 'per_page' => $perPage, 'total_records' => 0, 'total_pages' => 0];
        $excludedUnverifiedCount = 0;

        if ($workplaceId === null) {
            // Dirección must choose an authorized locality explicitly. Do not
            // query the roster or C01 until the server has a validated scope.
            $state = 'selection_required';
        } elseif ($workerInvalid || $pageInvalid || $perPageInvalid || $searchInvalid) {
            $state = 'invalid_filter';
            $stateMessage = 'Revisa los filtros de colaborador y paginación.';
        } elseif (($startDate === null) !== ($endDate === null)) {
            $state = 'invalid_filter';
            $stateMessage = 'Indica ambas fechas para consultar el periodo laboral.';
        } elseif ($startDate !== null && $endDate !== null) {
            $read = (new ChecadorJourneySqlReadService())->read($workplaceId, $startDate, $endDate, $workerId, $page, $perPage, $workerSearch);
            if (($read['ok'] ?? false) === true) {
                $state = 'success';
                $stateMessage = '';
                $journeys = $read['data']['journeys'] ?? [];
                foreach ($read['data']['worker_options'] ?? [] as $persistedWorker) {
                    if (!is_array($persistedWorker)) continue;
                    $persistedWorkerId = (int) ($persistedWorker['worker_id'] ?? 0);
                    if ($persistedWorkerId > 0 && !isset($workerOptions[$persistedWorkerId])) {
                        $workerOptions[$persistedWorkerId] = $persistedWorker;
                    }
                }
                $pagination = $read['data']['pagination'] ?? $pagination;
                $excludedUnverifiedCount = (int) ($read['data']['excluded_unverified_count'] ?? 0);
            } else {
                $state = 'error';
                $stateMessage = match ((string) ($read['error'] ?? 'sql_unavailable')) {
                    'permission_denied' => 'No tienes permiso para consultar esta localidad.',
                    'invalid_date_range', 'invalid_request' => 'El filtro no es válido. El rango máximo es de 31 fechas laborales.',
                    'page_out_of_range' => 'La página solicitada ya no está dentro de los resultados del filtro.',
                    'result_limit_exceeded' => 'El periodo contiene demasiadas filas para una consulta segura. Reduce el rango de fechas.',
                    'schema_unavailable' => 'La proyección SQL de Jornadas no está completa o disponible.',
                    'persisted_data_inconsistent' => 'Hay datos persistidos con relaciones o revisiones inconsistentes. No se presentan como resultados confirmados.',
                    default => 'No fue posible consultar las jornadas persistidas. La falla no se presenta como un resultado vacío.',
                };
            }
        }

        $selectedWorkplaceName = trim((string) ($selectedWorkplace['nombre'] ?? ''));
        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('Dirección de Operaciones', '/departamento-operativo');
        Breadcrumb::add('Recursos Humanos', '/departamento-operativo/recursos-humanos');
        Breadcrumb::add('Checador', '/departamento-operativo/recursos-humanos/checador');
        Breadcrumb::add('Jornadas laborales', '');
        View::render('departamento-operativo/2-recursos-humanos/checador/workspace-journeys', [
            'title' => 'Jornadas laborales',
            'workspace' => 'journeys',
            'moduleStationKey' => ChecadorAccessService::MODULE_KEY,
            'moduleStationForceSelector' => $isOperationsDirector,
            'moduleStationRequireExplicitSelection' => $isOperationsDirector && $workplaceId === null,
            'workplaces' => $workplaces,
            'selectedWorkplaceId' => $workplaceId,
            'selectedWorkplaceName' => $selectedWorkplaceName,
            'startDate' => $startDate ?? '',
            'endDate' => $endDate ?? '',
            'selectedWorkerId' => $workerId,
            'workerSearch' => $workerSearch,
            'workerSelectOptions' => $workerOptions,
            'workerOptionsMessage' => $workerOptionsMessage,
            'journeys' => $journeys,
            'journeyErrors' => [],
            'journeyPagination' => $pagination,
            'excludedUnverifiedCount' => $excludedUnverifiedCount,
            'state' => $state,
            'stateMessage' => $stateMessage,
            'links' => [
                '/assets/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css',
                '/assets/libs/select2/dist/css/select2.min.css',
                '/assets/css/select2-modal.css',
            ],
            'scripts' => [
                '/assets/js/vendor.min.js',
                '/assets/js/core/module-station-selector.js',
                '/assets/libs/select2/dist/js/select2.full.min.js',
                '/assets/libs/select2/dist/js/i18n/es.js',
                '/assets/libs/datatables.net/js/jquery.dataTables.min.js',
                '/assets/js/departamento-operativo/2-recursos-humanos/checador.module-station.init.js?v=20261120-journeys-1',
                '/assets/js/departamento-operativo/2-recursos-humanos/checador.journeys.datatable.init.js?v=20261201-9',
            ],
            'help' => false,
        ], 'departamento-operativo');
    }

    /** Build the filter catalog from the existing authorized roster, independently of persisted journeys. */
    private static function journeyWorkerRosterOptions(int $workplaceId, ?string $startDate, ?string $endDate): array
    {
        $dates = [];
        $message = '';
        $timezoneReader = new ChecadorWeeklyScheduleSqlReadService();
        if ($startDate === null && $endDate === null) {
            $nowUtc = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $probeDate = $nowUtc->format('Y-m-d');
            $probeTimezone = $timezoneReader->timezoneForDate($workplaceId, $probeDate);
            if ($probeTimezone === null || !ChecadorOperationalPeriod::isIanaTimezone($probeTimezone)) {
                return ['workers' => [], 'message' => 'No se pudo validar la zona horaria para cargar el padrón autorizado.'];
            }
            $localDate = $nowUtc->setTimezone(new \DateTimeZone($probeTimezone))->format('Y-m-d');
            $localTimezone = $timezoneReader->timezoneForDate($workplaceId, $localDate);
            if ($localTimezone === null || !ChecadorOperationalPeriod::isIanaTimezone($localTimezone)) {
                return ['workers' => [], 'message' => 'No se pudo validar la zona horaria para cargar el padrón autorizado.'];
            }
            $dates[$localDate] = $localTimezone;
            $message = 'Padrón activo de la localidad. Al consultar, la adscripción se valida para cada fecha seleccionada.';
        } elseif ($startDate !== null && $endDate !== null
            && self::isCivilDate($startDate) && self::isCivilDate($endDate)) {
            $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $startDate, new \DateTimeZone('UTC'));
            $end = \DateTimeImmutable::createFromFormat('!Y-m-d', $endDate, new \DateTimeZone('UTC'));
            if ($start === false || $end === false || $end < $start || (int) $start->diff($end)->format('%a') + 1 > ChecadorJourneySqlReadService::MAX_RANGE_DAYS) {
                return ['workers' => [], 'message' => 'Corrige el rango para cargar trabajadores con adscripción confirmada en esas fechas.'];
            }
            for ($day = $start; $day <= $end; $day = $day->modify('+1 day')) {
                $date = $day->format('Y-m-d');
                $timezone = $timezoneReader->timezoneForDate($workplaceId, $date);
                if ($timezone === null || !ChecadorOperationalPeriod::isIanaTimezone($timezone)) {
                    $message = 'El padrón puede estar incompleto porque no se confirmó la zona horaria para todas las fechas.';
                    continue;
                }
                $dates[$date] = $timezone;
            }
            if ($message === '') $message = 'Trabajadores con adscripción canónica confirmada en al menos una fecha del rango.';
        } else {
            return ['workers' => [], 'message' => 'Indica ambas fechas válidas para cargar el padrón histórico del periodo.'];
        }

        $workersById = [];
        $incomplete = false;
        $rosterService = new ChecadorAttendanceRosterService();
        $nowUtc = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        foreach ($dates as $date => $timezone) {
            $roster = $rosterService->workersForAttendanceFilter($workplaceId, $date, $timezone, false);
            $coverage = (string) ($roster['coverage'] ?? 'unknown');
            $isCurrentWorkday = ChecadorOperationalPeriod::currentLocalDate($timezone, $nowUtc) === $date;
            $coverageUsable = in_array($coverage, ['historical_versioned_membership', 'incomplete'], true)
                || ($coverage === 'current_active_roster' && $isCurrentWorkday);
            if (!in_array((string) ($roster['status'] ?? ''), ['ready', 'partial'], true) || !$coverageUsable) {
                $incomplete = true;
                continue;
            }
            foreach ($roster['workers'] ?? [] as $worker) {
                if (!is_array($worker)) continue;
                $workerId = (int) ($worker['worker_id'] ?? 0);
                $name = trim((string) ($worker['full_name'] ?? ''));
                if ($workerId < 1 || $name === '' || $name === 'Nombre no disponible') continue;
                $employeeNumber = trim((string) ($worker['employee_number'] ?? ''));
                $workersById[$workerId] = [
                    'worker_id' => $workerId,
                    'full_name' => $name,
                    'employee_number' => $employeeNumber !== '' && $employeeNumber !== '0' ? $employeeNumber : null,
                ];
            }
            if (($roster['status'] ?? '') !== 'ready') $incomplete = true;
        }
        if ($incomplete) $message = 'El padrón puede estar incompleto; sólo se muestran adscripciones verificadas para las fechas cuyo contexto se confirmó.';
        if ($dates === []) $message = 'No se pudo confirmar la zona horaria de las fechas solicitadas; no se cargó el padrón.';
        if ($workersById === [] && !$incomplete && $dates !== []) {
            $message = 'No se encontraron trabajadores con adscripción canónica confirmada para el contexto consultado.';
        }
        uasort($workersById, static fn(array $left, array $right): int =>
            strcasecmp($left['full_name'], $right['full_name']) ?: ($left['worker_id'] <=> $right['worker_id'])
        );
        return ['workers' => $workersById, 'message' => $message];
    }

    public function incidences(?string $workerIdPath = null, ?string $datePath = null): void
    {
        $navigation = $this->readOnlyNavigation(['workplace_id', 'worker_id', 'date', 'status', 'type', 'category', 'start_date', 'end_date', 'page', 'per_page', 'search', 'detail_view']);
        $query = $navigation['filters'];
        $navigationStateRestored = $navigation['restored'];
        if (Request::method() === 'GET' && !$navigationStateRestored
            && ($query !== [] || $workerIdPath !== null || $datePath !== null)) {
            $allowed = ['workplace_id', 'worker_id', 'date', 'status', 'type', 'category', 'start_date', 'end_date', 'page', 'per_page', 'search', 'detail_view'];
            $handoff = array_intersect_key($query, array_flip($allowed));
            if ($workerIdPath !== null || $datePath !== null) {
                if (self::positiveInteger($workerIdPath) === null || !is_string($datePath) || !self::isCivilDate($datePath)) {
                    self::renderM06ContextHandoff([], 'El enlace histórico no contiene una selección válida. Vuelve al listado para elegir el registro correcto.', 'error');
                    return;
                }
                $handoff = ['worker_id' => (string) $workerIdPath, 'date' => $datePath, 'detail_view' => '1'];
            }
            $worker = self::positiveInteger($handoff['worker_id'] ?? null);
            $date = $handoff['date'] ?? null;
            if (($worker !== null || $date !== null || ($handoff['detail_view'] ?? null) === '1')
                && ($worker === null || !is_string($date) || !self::isCivilDate($date))) {
                self::renderM06ContextHandoff([], 'No se pudo conservar la selección individual del enlace. Vuelve al listado y selecciona de nuevo al trabajador.', 'error');
                return;
            }
            self::renderM06ContextHandoff($handoff, 'Este enlace histórico requiere confirmar la consulta segura antes de mostrar incidencias.');
            return;
        }
        if (($query['detail_view'] ?? null) === '1') {
            $workerIdPath = is_scalar($query['worker_id'] ?? null) ? (string) $query['worker_id'] : null;
            $datePath = is_string($query['date'] ?? null) ? $query['date'] : null;
        }
        $validIncidenceStatuses = ['PENDING_APPROVAL', 'RESOLVED_PENDING_AUTHORIZATION', 'ACTIVE', 'REVIEW_REQUIRED', 'REJECTED', 'CANCELLED', 'REVOKED', 'SUPERSEDED'];
        $initialFilters = [
            'worker_id' => self::positiveInteger($query['worker_id'] ?? null),
            'category' => in_array((string) ($query['category'] ?? $query['type'] ?? ''), \App\Services\ChecadorAdministrativeIncidenceSqlService::CATEGORIES, true)
                ? (string) ($query['category'] ?? $query['type']) : '',
            'status' => in_array((string) ($query['status'] ?? ''), $validIncidenceStatuses, true) ? (string) $query['status'] : '',
            'start_date' => is_string($query['start_date'] ?? null) && self::isCivilDate($query['start_date']) ? $query['start_date'] : '',
            'end_date' => is_string($query['end_date'] ?? null) && self::isCivilDate($query['end_date']) ? $query['end_date'] : '',
            'search' => is_string($query['search'] ?? null) ? mb_substr(trim($query['search']), 0, 100, 'UTF-8') : '',
            'page' => self::positiveInteger($query['page'] ?? null) ?? 1,
            'per_page' => in_array((int) ($query['per_page'] ?? 25), [25, 50, 75, 100], true) ? (int) ($query['per_page'] ?? 25) : 25,
        ];
        if ($workerIdPath !== null && $datePath !== null) {
            $initialFilters['worker_id'] = (int) $workerIdPath;
            $initialFilters['start_date'] = $datePath;
            $initialFilters['end_date'] = $datePath;
        }
        if (($workerIdPath !== null || $datePath !== null)
            && (self::positiveInteger($workerIdPath) === null || !is_string($datePath) || !self::isCivilDate($datePath))) {
            self::renderAccessDenied('invalid_station_selection', null); return;
        }
        $access = ChecadorAccessService::authorize(null);
        if (!($access['allowed'] ?? false)) {
            $reason = (string) ($access['reason'] ?? 'authorization_lookup_failed');
            self::logM06IncidenceAccessDenial('checador_scope', $reason, null);
            self::renderAccessDenied($reason, null);
            return;
        }

        $workplaces = is_array($access['workplaces'] ?? null) ? $access['workplaces'] : [];
        $rawRequestedWorkplace = $query['workplace_id'] ?? null;
        $requestedWorkplaceId = $rawRequestedWorkplace === null || $rawRequestedWorkplace === '' ? null : self::positiveInteger($rawRequestedWorkplace);
        if ($rawRequestedWorkplace !== null && $rawRequestedWorkplace !== '' && $requestedWorkplaceId === null) {
            self::renderAccessDenied('invalid_station_selection', null); return;
        }
        $context = ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY);
        $contextId = self::positiveInteger($context['id_depto'] ?? $context['id_estacion'] ?? null);
        $authorizedIds = array_map('intval', array_column($workplaces, 'id'));
        $workplaceId = $requestedWorkplaceId !== null && in_array($requestedWorkplaceId, $authorizedIds, true)
            ? $requestedWorkplaceId
            : ($contextId !== null && in_array($contextId, $authorizedIds, true)
            ? $contextId
            : (isset($workplaces[0]['id']) ? (int) $workplaces[0]['id'] : null));
        if ($requestedWorkplaceId !== null && $workplaceId !== $requestedWorkplaceId) {
            self::renderAccessDenied('requested_station_out_of_scope', $requestedWorkplaceId); return;
        }
        if ($workplaceId === null) {
            self::logM06IncidenceAccessDenial('locality_selection', 'empty_station_scope', null);
            self::renderAccessDenied('empty_station_scope', null);
            return;
        }
        $readAuthorization = ChecadorAccessService::authorizeIncidenceRead($workplaceId);
        if (!($readAuthorization['allowed'] ?? false)) {
            $reason = (string) ($readAuthorization['reason'] ?? 'requested_station_out_of_scope');
            self::logM06IncidenceAccessDenial('incidence_read_acl', $reason, $workplaceId);
            self::renderAccessDenied($reason, $workplaceId);
            return;
        }
        if (!ModuleStationService::setChecadorWorkplaceContext($workplaceId)) {
            self::logM06IncidenceAccessDenial('workplace_context', 'requested_station_out_of_scope', $workplaceId);
            self::renderAccessDenied('requested_station_out_of_scope', $workplaceId);
            return;
        }

        $selectedWorkplace = null;
        foreach ($readAuthorization['workplaces'] ?? [] as $workplace) {
            if ((int) ($workplace['id'] ?? 0) === $workplaceId) { $selectedWorkplace = $workplace; break; }
        }
        if ($selectedWorkplace === null) {
            self::logM06IncidenceAccessDenial('selected_workplace', 'requested_station_out_of_scope', $workplaceId);
            self::renderAccessDenied('requested_station_out_of_scope', $workplaceId);
            return;
        }

        $actor = Auth::user();
        if (!$actor) {
            self::logM06IncidenceAccessDenial('session_identity', 'unauthenticated', $workplaceId);
            self::renderAccessDenied('unauthenticated', $workplaceId);
            return;
        }

        $service = self::m06AdministrativeIncidenceSqlService();
        $state = 'ready';

        $policyRead = (new ChecadorAttendancePolicyStoreService())->readCurrent($workplaceId);
        $timezone = (string) ($policyRead['data']['timezone_id'] ?? '');
        $today = (string) ($policyRead['data']['current_local_date'] ?? gmdate('Y-m-d'));
        $rosterDate = $datePath ?? $today;
        if ($datePath !== null) {
            $historicalPolicy = (new ChecadorAttendancePolicyStoreService())->readForEffectiveDate($workplaceId, $datePath);
            $timezone = (string) ($historicalPolicy['data']['timezone_id'] ?? '');
            if (!($historicalPolicy['ok'] ?? false) || !ChecadorOperationalPeriod::isIanaTimezone($timezone)) {
                self::renderAccessDenied('authorization_lookup_failed', $workplaceId); return;
            }
        }
        $roster = (new \App\Services\ChecadorAttendanceRosterService())->workersForAttendanceFilter(
            $workplaceId,
            $rosterDate,
            $timezone !== '' ? $timezone : null,
            false
        );
        $workers = in_array((string) ($roster['status'] ?? ''), ['ready', 'partial', 'current_roster_only'], true)
            ? (is_array($roster['workers'] ?? null) ? $roster['workers'] : [])
            : [];
        if ($workerIdPath !== null) {
            $pathWorker = (int) $workerIdPath;
            $matches = array_filter($workers, static fn(array $worker): bool => (int) ($worker['worker_id'] ?? 0) === $pathWorker);
            if ($matches === []) {
                $coverage = (new \App\Services\ChecadorDailyAttendanceSqlReadService())->readPersistedCoverageForDate($workplaceId, $datePath, [$workplaceId], $pathWorker);
                $effective = $coverage['data']['by_worker'][$pathWorker] ?? null;
                if (!($coverage['ok'] ?? false) || !is_array($effective) || ($effective['status'] ?? '') !== 'authorized'
                    || (int) ($effective['effective_workplace_id'] ?? 0) !== $workplaceId || !is_array($effective['worker_profile'] ?? null)) {
                    self::renderAccessDenied('requested_station_out_of_scope', $workplaceId); return;
                }
                $workers[] = $effective['worker_profile'];
            }
        }
        $pathWorkerName = null;
        if ($workerIdPath !== null) {
            foreach ($workers as $worker) {
                if ((int) ($worker['worker_id'] ?? 0) === (int) $workerIdPath) {
                    $pathWorkerName = trim((string) ($worker['full_name'] ?? ''));
                    break;
                }
            }
        }
        $incidenceContextToken = $workerIdPath !== null && $datePath !== null
            ? self::storeM06IncidenceContext($actor, $workplaceId, (int) $workerIdPath, $datePath)
            : '';
        $canForAnyIncidenceType = static function (string $action) use ($service, $actor, $workplaceId): bool {
            $categoriesToCheck = $action === 'CREATE'
                ? \App\Services\ChecadorAdministrativeIncidenceSqlService::CREATABLE_CATEGORIES
                : \App\Services\ChecadorAdministrativeIncidenceSqlService::CATEGORIES;
            foreach ($categoriesToCheck as $category) {
                if ($service->canWriteForContext($actor, $workplaceId, $action, $category)) return true;
            }
            return false;
        };
        $canCreate = $canForAnyIncidenceType('CREATE');
        $canRevise = $canForAnyIncidenceType('CORRECT');
        $lifecyclePermissions = [];
        foreach (['resolve', 'authorize', 'reject', 'revoke'] as $lifecycleAction) {
            $lifecyclePermissions[$lifecycleAction] = $canForAnyIncidenceType(strtoupper($lifecycleAction));
        }
        $writeReadiness = $service->writeReadiness();

        $feedback = null;
        $retryKey = bin2hex(random_bytes(24));
        $formValues = [];
        if ($workerIdPath !== null && $datePath !== null) {
            $formValues = ['worker_id' => (int) $workerIdPath, 'start_date' => $datePath, 'end_date' => $datePath];
        }

        $incidenceCreateCategories = [
            'VACATION' => 'Vacaciones',
            'PERMISSION' => 'Permiso',
            'DISABILITY' => 'Incapacidad',
            'AUTHORIZED_LATENESS' => 'Retardo autorizado',
            'AUTHORIZED_EARLY_DEPARTURE' => 'Salida anticipada autorizada',
        ];
        $incidenceFilterCategories = $incidenceCreateCategories;
        if (($initialFilters['category'] ?? '') === 'OFFICIAL_MISSION'
            || $service->hasHistoricalCategory($workplaceId, 'OFFICIAL_MISSION')) {
            $incidenceFilterCategories['OFFICIAL_MISSION'] = 'Comisión oficial (histórico)';
        }

        $selectedWorkplaceName = trim((string) ($selectedWorkplace['nombre'] ?? ''));
        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('Dirección de Operaciones', '/departamento-operativo');
        Breadcrumb::add('Recursos Humanos', '/departamento-operativo/recursos-humanos');
        Breadcrumb::add('Checador', '/departamento-operativo/recursos-humanos/checador');
        Breadcrumb::add('Incidencias', '');

        View::render(
            'departamento-operativo/2-recursos-humanos/checador/workspace-incidences',
            [
                'title' => 'Incidencias',
                'moduleStationKey' => ChecadorAccessService::MODULE_KEY,
                'workplaces' => $workplaces,
                'selectedWorkplaceId' => $workplaceId,
                'selectedWorkplaceName' => $selectedWorkplaceName,
                'selectedDate' => $today,
                'dashboardHref' => '/departamento-operativo/recursos-humanos/checador',
                'incidenceState' => $state,
                'incidenceWorkers' => $workers,
                'incidenceRosterAvailable' => in_array((string) ($roster['status'] ?? ''), ['ready', 'partial', 'current_roster_only'], true),
                'incidenceCanCreate' => $canCreate,
                'incidenceCanRevise' => (bool) ($revisionAuthorization['allowed'] ?? false),
                'incidenceLifecyclePermissions' => $lifecyclePermissions,
                'incidenceWriterReady' => (bool) ($writeReadiness['ready'] ?? false),
                'incidenceWriterBlockReason' => (string) ($writeReadiness['reason'] ?? 'schema_preflight_failed'),
                'incidenceFeedback' => $feedback,
                'incidenceFormValues' => $formValues,
                'incidencePathWorkerId' => $workerIdPath === null ? null : (int) $workerIdPath,
                'incidencePathWorkerName' => $pathWorkerName,
                'incidencePathDate' => $datePath,
                'incidencePathDateDisplay' => $datePath !== null
                    ? \App\Services\ChecadorAdministrativeIncidenceSqlService::formatCivilDateEsMx($datePath)
                    : null,
                'incidenceInitialFilters' => $initialFilters,
                'incidenceContextToken' => $incidenceContextToken,
                'incidenceAttendanceHref' => $workerIdPath !== null && $datePath !== null
                    ? '/departamento-operativo/recursos-humanos/checador/asistencia'
                    : '',
                'incidenceIdempotencyKey' => $retryKey,
                'incidenceCategories' => $incidenceFilterCategories,
                'incidenceCreateCategories' => $incidenceCreateCategories,
                'links' => [
                    '/assets/libs/select2/dist/css/select2.min.css',
                    '/assets/css/select2-modal.css',
                    '/assets/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css',
                ],
                'scripts' => [
                    '/assets/js/vendor.min.js',
                    '/assets/libs/select2/dist/js/select2.full.min.js',
                    '/assets/libs/select2/dist/js/i18n/es.js',
                    '/assets/libs/datatables.net/js/jquery.dataTables.min.js',
                    '/assets/js/core/module-station-selector.js',
                    '/assets/js/departamento-operativo/2-recursos-humanos/checador.module-station.init.js?v=20261027-1',
                    '/assets/js/departamento-operativo/2-recursos-humanos/checador.incidences.datatable.init.js?v=20261208-m06-ux-2',
                ],
                'help' => false,
            ],
            'departamento-operativo'
        );
    }

    /** Read M06 incidence rows for DataTables without putting filters in the URL. */
    public function incidencesData(?string $workerIdPath = null, ?string $datePath = null): void
    {
        $individualPath = $workerIdPath !== null || $datePath !== null;
        if ($individualPath
            && (self::positiveInteger($workerIdPath) === null || !is_string($datePath) || !self::isCivilDate($datePath))) {
            JsonResponse::custom(['draw' => 0, 'recordsTotal' => 0, 'recordsFiltered' => 0, 'data' => [], 'success' => false, 'message' => 'La consulta individual no es válida.'], 422);
        }
        $payload = Request::json();
        if (($payload['operation'] ?? '') === 'registration_deadline') {
            $actor = Auth::user();
            if (!$actor) JsonResponse::custom(['success' => false, 'message' => 'La sesión ya no está disponible.'], 401);
            $csrf = trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
            if (!\App\Core\CsrfToken::validate($csrf)) JsonResponse::custom(['success' => false, 'message' => 'La sesión del formulario venció.'], 419);
            $workplaceId = self::positiveInteger($payload['workplace_id'] ?? null);
            $workerId = self::positiveInteger($payload['worker_id'] ?? null);
            $start = is_string($payload['start_date'] ?? null) ? $payload['start_date'] : '';
            $end = is_string($payload['end_date'] ?? null) ? $payload['end_date'] : '';
            if ($workplaceId === null || $workerId === null) JsonResponse::custom(['success' => false, 'message' => 'Selecciona al trabajador y el periodo.'], 422);
            $context = ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY);
            $contextId = self::positiveInteger($context['id_depto'] ?? $context['id_estacion'] ?? null);
            if ($contextId !== $workplaceId || !(ChecadorAccessService::authorizeIncidenceCreate($workplaceId)['allowed'] ?? false)) {
                JsonResponse::custom(['success' => false, 'message' => 'La localidad cambió o no tienes permiso para registrar incidencias.'], 403);
            }
            $decision = self::m06AdministrativeIncidenceSqlService()->registrationDeadline($actor, $workplaceId, $workerId, $start, $end);
            if (!($decision['ok'] ?? false)) {
                $error = (string) ($decision['error'] ?? 'policy_unavailable');
                JsonResponse::custom(['success' => false, 'message' => self::m06WriteErrorMessage($error)], $error === 'permission_denied' ? 403 : 422);
            }
            JsonResponse::custom(['success' => true, 'deadline_date' => $decision['deadline_date'], 'expired' => $decision['expired']]);
        }
        $request = self::normalizeM06IncidenceDataPayload($payload);
        $draw = (int) ($request['draw'] ?? 0);
        $empty = ['draw' => $draw, 'recordsTotal' => 0, 'recordsFiltered' => 0, 'data' => []];
        if (!($request['ok'] ?? false)) {
            $message = match ((string) ($request['error'] ?? '')) {
                'invalid_filters' => 'Los filtros enviados no son válidos.',
                'invalid_search' => 'El texto de búsqueda no es válido.',
                'invalid_order' => 'El orden solicitado no es válido.',
                default => 'La solicitud de búsqueda no es válida.',
            };
            JsonResponse::custom($empty + ['success' => false, 'message' => $message], 422);
        }
        $workplaceId = (int) $request['workplace_id'];
        $contextToken = $payload['incidence_context_token'] ?? null;
        $individualContext = null;
        if (is_string($contextToken) && $contextToken !== '') {
            $individualContext = self::m06IncidenceContext($contextToken, $workplaceId);
            if ($individualContext === null || ($individualContext['origin'] ?? '') !== 'individual') {
                JsonResponse::custom($empty + ['success' => false, 'message' => 'El contexto individual venció. Vuelve a consultar al trabajador y la fecha.'], 409);
            }
        }

        $actor = Auth::user();
        if (!$actor) JsonResponse::custom($empty + ['success' => false, 'message' => 'La sesión ya no está disponible.'], 401);

        $access = ChecadorAccessService::authorize($workplaceId);
        $readAuthorization = ChecadorAccessService::authorizeIncidenceRead($workplaceId);
        if (!($access['allowed'] ?? false) || !($readAuthorization['allowed'] ?? false)) {
            self::logM06IncidenceAccessDenial('incidence_data_acl', (string) ($readAuthorization['reason'] ?? $access['reason'] ?? 'requested_station_out_of_scope'), $workplaceId);
            JsonResponse::custom($empty + ['success' => false, 'message' => 'No tienes permiso efectivo para consultar incidencias en esta localidad.'], 403);
        }

        $context = ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY);
        $contextId = self::positiveInteger($context['id_depto'] ?? $context['id_estacion'] ?? null);
        if ($contextId !== $workplaceId) {
            self::logM06IncidenceAccessDenial('incidence_data_context', 'selected_station_context_mismatch', $workplaceId);
            JsonResponse::custom($empty + ['success' => false, 'message' => 'La localidad activa cambió. Actualiza la página y vuelve a buscar.'], 403);
        }
        if ($individualContext === null && $individualPath) {
            $individualContext = self::m06IncidenceContext(
                self::storeM06IncidenceContext($actor, $workplaceId, (int) $workerIdPath, (string) $datePath),
                $workplaceId
            );
        }

        if ($individualContext !== null) {
            $pathWorkerId = (int) $individualContext['worker_id'];
            $contextDate = (string) $individualContext['date'];
            if ((self::positiveInteger($request['filters']['worker_id'] ?? null) !== $pathWorkerId)
                || (string) ($request['filters']['start_date'] ?? '') !== $contextDate
                || (string) ($request['filters']['end_date'] ?? '') !== $contextDate) {
                JsonResponse::custom($empty + ['success' => false, 'message' => 'Los filtros no corresponden al trabajador y fecha de esta pestaña. Actualiza la consulta.'], 409);
            }
            if (!self::isAuthorizedM06IncidencePathWorker($workplaceId, $pathWorkerId, $contextDate)) {
                self::logM06IncidenceAccessDenial('incidence_data_worker', 'requested_worker_out_of_scope', $workplaceId);
                JsonResponse::custom($empty + ['success' => false, 'message' => 'El trabajador ya no pertenece al alcance autorizado de esta consulta.'], 403);
            }
            $request['filters']['worker_id'] = $pathWorkerId;
            $request['filters']['start_date'] = $contextDate;
            $request['filters']['end_date'] = $contextDate;
        } elseif ($individualPath) {
            // Compatibility endpoints are retained, but canonical browser requests carry no IDs in their URL.
            $pathWorkerId = (int) $workerIdPath;
            if (!self::isAuthorizedM06IncidencePathWorker($workplaceId, $pathWorkerId, (string) $datePath)) {
                self::logM06IncidenceAccessDenial('incidence_data_worker', 'requested_worker_out_of_scope', $workplaceId);
                JsonResponse::custom($empty + ['success' => false, 'message' => 'El trabajador ya no pertenece al alcance autorizado de esta consulta.'], 403);
            }
            $request['filters']['worker_id'] = $pathWorkerId;
            $request['filters']['start_date'] = $datePath;
            $request['filters']['end_date'] = $datePath;
        }

        $page = (int) $request['page'];
        $read = self::m06AdministrativeIncidenceSqlService()->listForWorkplace(
            $actor, $workplaceId, $request['filters'], $page, (int) $request['length'],
            $request['sort_by'], $request['sort_direction']
        );
        if (!($read['ok'] ?? false)) {
            $error = (string) ($read['error'] ?? 'sql_read_failed');
            $status = $error === 'permission_denied' ? 403 : ($error === 'invalid_filter' || $error === 'invalid_request' ? 422 : 500);
            $message = match ($error) {
                'permission_denied' => 'No tienes permiso efectivo para consultar incidencias en esta localidad.',
                'invalid_filter', 'invalid_request' => 'Los filtros enviados no son válidos.',
                default => 'Ocurrió un error al consultar las incidencias. Intenta nuevamente.',
            };
            JsonResponse::custom($empty + ['success' => false, 'message' => $message], $status);
        }

        $data = $read['data'] ?? [];
        $pagination = $data['pagination'] ?? [];
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        $service = self::m06AdministrativeIncidenceSqlService();
        foreach ($items as &$item) {
            if (!is_array($item)) continue;
            $incidenceCategory = (string) ($item['category'] ?? '');
            $actorCapabilities = [
                'revise' => $service->canWriteForContext($actor, $workplaceId, 'CORRECT', $incidenceCategory),
                'resolve' => $service->canWriteForContext($actor, $workplaceId, 'RESOLVE', $incidenceCategory),
                'authorize' => $service->canWriteForContext($actor, $workplaceId, 'AUTHORIZE', $incidenceCategory),
                'reject' => $service->canWriteForContext($actor, $workplaceId, 'REJECT', $incidenceCategory),
                'revoke' => $service->canWriteForContext($actor, $workplaceId, 'REVOKE', $incidenceCategory),
            ];
            $isIndividual = $individualContext !== null;
            $item['allowed_actions'] = \App\Services\ChecadorAdministrativeIncidenceSqlService::evaluateRowAllowedActions(
                $item,
                $actorCapabilities,
                (int) $actor->id
            );
            $item['action_context_token'] = self::storeM06IncidenceContext(
                $actor,
                $workplaceId,
                (int) ($item['worker_id'] ?? 0),
                $isIndividual ? (string) $individualContext['date'] : (string) ($item['start_date'] ?? ''),
                (string) ($item['uuid_incidencia'] ?? ''),
                $isIndividual
                    ? ['worker_id' => (int) $individualContext['worker_id'], 'date' => (string) $individualContext['date'], 'detail_view' => '1']
                    : array_merge(['workplace_id' => $workplaceId, 'page' => (int) $request['page'], 'per_page' => (int) $request['length']], array_filter($request['filters'], static fn(mixed $value): bool => $value !== null && $value !== '')),
                $isIndividual ? 'individual' : 'list',
                (string) ($item['end_date'] ?? '')
            );
        }
        unset($item);
        JsonResponse::custom([
            'success' => true,
            'draw' => $draw,
            'recordsTotal' => (int) ($pagination['records_total'] ?? 0),
            'recordsFiltered' => (int) ($pagination['total_records'] ?? 0),
            'data' => $items,
        ]);
    }

    private static function storeM06IncidenceContext(
        \App\Models\Usuario $actor,
        int $workplaceId,
        int $workerId,
        string $date,
        ?string $incidenceUuid = null,
        array $returnFilters = [],
        string $origin = 'individual',
        string $endDate = ''
    ): string {
        $contexts = Session::get('checador_m06_incidence_contexts', []);
        $contexts = is_array($contexts) ? array_filter($contexts, static fn(mixed $context): bool => is_array($context)
            && (int) ($context['expires_at'] ?? 0) > time()) : [];
        $token = bin2hex(random_bytes(24));
        $contexts[$token] = [
            'user_id' => (int) $actor->id,
            'workplace_id' => $workplaceId,
            'worker_id' => $workerId,
            'date' => $date,
            'end_date' => $endDate,
            'incidence_uuid' => $incidenceUuid,
            'origin' => $origin,
            'return_filters' => array_intersect_key($returnFilters, array_flip([
                'worker_id', 'category', 'status', 'start_date', 'end_date', 'search', 'page', 'per_page',
            ])),
            'expires_at' => time() + 7200,
        ];
        if (count($contexts) > 500) $contexts = array_slice($contexts, -500, null, true);
        Session::set('checador_m06_incidence_contexts', $contexts);
        return $token;
    }

    private static function m06IncidenceContext(mixed $token, ?int $workplaceId): ?array
    {
        $actor = Auth::user();
        if (!$actor || $workplaceId === null || !is_string($token) || preg_match('/\A[a-f0-9]{48}\z/D', $token) !== 1) {
            return null;
        }
        $contexts = Session::get('checador_m06_incidence_contexts', []);
        $context = is_array($contexts) ? ($contexts[$token] ?? null) : null;
        $origin = is_array($context) ? (string) ($context['origin'] ?? '') : '';
        if (!is_array($context)
            || (int) ($context['user_id'] ?? 0) !== (int) $actor->id
            || (int) ($context['workplace_id'] ?? 0) !== $workplaceId
            || (int) ($context['worker_id'] ?? 0) < 1
            || !is_string($context['date'] ?? null) || !self::isCivilDate($context['date'])
            || !in_array($origin, ['individual', 'list'], true)
            || ($origin === 'list' && (!is_string($context['incidence_uuid'] ?? null)
                || !preg_match('/\A[0-9a-fA-F-]{36}\z/D', $context['incidence_uuid'])))
            || ($origin === 'individual' && isset($context['incidence_uuid']) && $context['incidence_uuid'] !== null
                && (!is_string($context['incidence_uuid']) || !preg_match('/\A[0-9a-fA-F-]{36}\z/D', $context['incidence_uuid'])))
            || (int) ($context['expires_at'] ?? 0) <= time()) {
            return null;
        }
        return $context;
    }

    private static function m06ContextMatchesIncidence(array $context, string $uuid, array $incidence): bool
    {
        $workerId = (int) ($incidence['worker_id'] ?? 0);
        $workplaceId = (int) ($incidence['workplace_id'] ?? 0);
        $start = (string) ($incidence['start_date'] ?? '');
        $end = (string) ($incidence['end_date'] ?? '');
        if ($workerId !== (int) ($context['worker_id'] ?? 0)
            || $workplaceId !== (int) ($context['workplace_id'] ?? 0)
            || !self::isCivilDate($start) || !self::isCivilDate($end)) return false;
        if (isset($context['incidence_uuid']) && $context['incidence_uuid'] !== null
            && !hash_equals((string) $context['incidence_uuid'], $uuid)) return false;
        if (($context['origin'] ?? '') === 'individual') {
            $date = (string) ($context['date'] ?? '');
            return self::isCivilDate($date) && $start <= $date && $date <= $end;
        }
        return ($context['origin'] ?? '') === 'list'
            && hash_equals((string) ($context['incidence_uuid'] ?? ''), $uuid)
            && $start === (string) ($context['date'] ?? '')
            && $end === (string) ($context['end_date'] ?? '');
    }

    private static function m06ContextReturnFilters(array $context): array
    {
        if (($context['origin'] ?? '') === 'individual') {
            return [
                'workplace_id' => (int) $context['workplace_id'],
                'worker_id' => (int) $context['worker_id'],
                'date' => (string) $context['date'],
                'detail_view' => '1',
            ];
        }
        return array_merge(['workplace_id' => (int) $context['workplace_id']], is_array($context['return_filters'] ?? null)
            ? $context['return_filters'] : []);
    }

    private static function renderM06ContextHandoff(array $filters, string $message, string $type = 'info'): void
    {
        $allowed = ['workplace_id', 'worker_id', 'date', 'status', 'type', 'category', 'start_date', 'end_date', 'page', 'per_page', 'search', 'detail_view'];
        $filters = array_intersect_key($filters, array_flip($allowed));
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store');
        $alert = $type === 'error' ? 'alert-danger' : ($type === 'success' ? 'alert-success' : 'alert-info');
        $action = '/departamento-operativo/recursos-humanos/checador/incidencias';
        echo '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Consulta de incidencias</title></head><body><main class="container py-4"><div class="alert ' . $alert . '" role="status">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</div><form method="post" action="' . $action . '"><input type="hidden" name="_csrf_token" value="' . htmlspecialchars(CsrfToken::token(), ENT_QUOTES, 'UTF-8') . '">';
        foreach ($filters as $key => $value) {
            if (!is_scalar($value)) continue;
            echo '<input type="hidden" name="' . htmlspecialchars((string) $key, ENT_QUOTES, 'UTF-8') . '" value="' . htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8') . '">';
        }
        echo '<button type="submit" class="btn btn-primary">Continuar a incidencias</button></form></main></body></html>';
    }

    private static function isM06AjaxMutation(): bool
    {
        return strtoupper(trim((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''))) === 'XMLHTTPREQUEST'
            && str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');
    }

    private static function renderM06ActionReturn(array $context, string $message, string $type = 'success'): void
    {
        $filters = self::m06ContextReturnFilters($context);
        self::renderM06ContextHandoff($filters, $message, $type);
    }

    /** Return mutation feedback without making the private POST response a browser history document. */
    private static function respondM06Mutation(bool $success, string $message, array $data = []): never
    {
        JsonResponse::send([
            'success' => $success,
            'message' => $message,
            'data' => $data,
        ], $success ? 200 : 422, ['Cache-Control' => 'private, no-store']);
    }

    private static function readM06ContextIncidence(\App\Models\Usuario $actor, int $workplaceId, string $uuid, mixed $token): ?array
    {
        $context = self::m06IncidenceContext($token, $workplaceId);
        if ($context === null) return null;
        $station = ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY);
        $stationId = self::positiveInteger($station['id_depto'] ?? $station['id_estacion'] ?? null);
        if ($stationId !== $workplaceId) return null;
        $read = self::m06AdministrativeIncidenceSqlService()->detail($actor, $workplaceId, $uuid);
        $incidence = is_array($read['data'] ?? null) ? $read['data'] : [];
        return ($read['ok'] ?? false) === true && self::m06ContextMatchesIncidence($context, $uuid, $incidence)
            ? ['context' => $context, 'incidence' => $incidence]
            : null;
    }

    private static function isAuthorizedM06IncidencePathWorker(int $workplaceId, int $workerId, string $date): bool
    {
        $policy = (new ChecadorAttendancePolicyStoreService())->readForEffectiveDate($workplaceId, $date);
        $timezone = (string) ($policy['data']['timezone_id'] ?? '');
        if (!($policy['ok'] ?? false) || !ChecadorOperationalPeriod::isIanaTimezone($timezone)) {
            return false;
        }
        $roster = (new ChecadorAttendanceRosterService())->workersForAttendanceFilter($workplaceId, $date, $timezone, false);
        foreach (($roster['workers'] ?? []) as $worker) {
            if ((int) ($worker['worker_id'] ?? 0) === $workerId) {
                return true;
            }
        }
        $coverage = (new ChecadorDailyAttendanceSqlReadService())->readPersistedCoverageForDate($workplaceId, $date, [$workplaceId], $workerId);
        $effective = $coverage['data']['by_worker'][$workerId] ?? null;
        return ($coverage['ok'] ?? false) === true
            && is_array($effective)
            && ($effective['status'] ?? '') === 'authorized'
            && (int) ($effective['effective_workplace_id'] ?? 0) === $workplaceId
            && is_array($effective['worker_profile'] ?? null);
    }

    /** Normalize the exact JSON shape emitted by DataTables/Axios before ACL or SQL work. */
    private static function normalizeM06IncidenceDataPayload(array $payload): array
    {
        $draw = self::nonNegativeInteger($payload['draw'] ?? 0);
        $draw = $draw !== null ? min($draw, 1000000000) : null;
        $workplaceId = self::positiveInteger($payload['workplace_id'] ?? null);
        $start = self::nonNegativeInteger($payload['start'] ?? 0);
        $length = self::positiveInteger($payload['length'] ?? 25);
        if ($draw === null || $workplaceId === null || $start === null || $start > 10000000
            || $length === null || !in_array($length, [10, 25, 50, 75, 100], true)) {
            return ['ok' => false, 'error' => 'invalid_request', 'draw' => $draw ?? 0];
        }

        $workerRaw = $payload['worker_id'] ?? null;
        $workerId = $workerRaw === null || (is_string($workerRaw) && trim($workerRaw) === '')
            ? null
            : self::positiveInteger(is_string($workerRaw) ? trim($workerRaw) : $workerRaw);
        if ($workerRaw !== null && !(is_string($workerRaw) && trim($workerRaw) === '') && $workerId === null) {
            return ['ok' => false, 'error' => 'invalid_filters', 'draw' => $draw];
        }

        $normalizeOptionalString = static function (mixed $value): mixed {
            if ($value === null) return null;
            if (!is_string($value)) return $value;
            $trimmed = trim($value);
            return $trimmed === '' ? null : $trimmed;
        };
        $filters = [
            'worker_id' => $workerId,
            'category' => $normalizeOptionalString($payload['category'] ?? null),
            'status' => $normalizeOptionalString($payload['status'] ?? null),
            'start_date' => $normalizeOptionalString($payload['start_date'] ?? null),
            'end_date' => $normalizeOptionalString($payload['end_date'] ?? null),
        ];

        $search = $payload['search'] ?? [];
        if (is_string($search)) {
            $searchValue = trim($search);
        } elseif (is_array($search)) {
            $searchValue = $search['value'] ?? '';
            $regex = $search['regex'] ?? false;
            if (!is_bool($regex) || $regex) return ['ok' => false, 'error' => 'invalid_search', 'draw' => $draw];
            if (!is_string($searchValue)) return ['ok' => false, 'error' => 'invalid_search', 'draw' => $draw];
            $searchValue = trim($searchValue);
        } else {
            return ['ok' => false, 'error' => 'invalid_search', 'draw' => $draw];
        }
        if (strlen($searchValue) > 120) return ['ok' => false, 'error' => 'invalid_search', 'draw' => $draw];
        $filters['search'] = $searchValue === '' ? null : $searchValue;

        $sortColumns = [0 => 'worker_name', 2 => 'category', 3 => 'start_date', 5 => 'status', 6 => 'created_at'];
        $sortBy = 'created_at';
        $sortDirection = 'desc';
        $order = $payload['order'] ?? [];
        if (!is_array($order)) return ['ok' => false, 'error' => 'invalid_order', 'draw' => $draw];
        if (isset($order[0])) {
            if (!is_array($order[0])) return ['ok' => false, 'error' => 'invalid_order', 'draw' => $draw];
            $column = self::nonNegativeInteger($order[0]['column'] ?? null);
            $direction = $order[0]['dir'] ?? null;
            if ($column === null || !isset($sortColumns[$column]) || !is_string($direction)
                || !in_array(strtolower($direction), ['asc', 'desc'], true)) {
                return ['ok' => false, 'error' => 'invalid_order', 'draw' => $draw];
            }
            $sortBy = $sortColumns[$column];
            $sortDirection = strtolower($direction);
        }

        return [
            'ok' => true,
            'draw' => $draw,
            'workplace_id' => $workplaceId,
            'start' => $start,
            'length' => $length,
            'page' => intdiv($start, $length) + 1,
            'filters' => $filters,
            'sort_by' => $sortBy,
            'sort_direction' => $sortDirection,
        ];
    }

    public function adjustments(): void
    {
        try {
            $this->renderAdjustmentsWorkspace();
        } catch (\Throwable $exception) {
            self::renderAdjustmentReadFailure($exception);
        }
    }

    private function renderAdjustmentsWorkspace(): void
    {
        $ajaxNavigation = Request::method() === 'POST' && Request::isAjax();
        $query = Request::method() === 'POST'
            ? $this->scheduleNavigationPost(['workplace_id', 'worker_id', 'type', 'status', 'start_date', 'end_date', 'search', 'per_page', 'page'], $ajaxNavigation)
            : Request::query();
        if (Request::method() === 'GET') {
            $legacy = Session::get('checador_adjustments_navigation');
            if (is_array($legacy)) {
                Session::remove('checador_adjustments_navigation');
                if ($query === []) $query = $legacy;
            }
        }
        $access = ChecadorAccessService::authorize(null);
        if (!($access['allowed'] ?? false)) {
            self::renderAccessDenied((string) ($access['reason'] ?? 'authorization_lookup_failed'), null);
            return;
        }
        $workplaces = is_array($access['workplaces'] ?? null) ? $access['workplaces'] : [];
        $authorizedIds = array_values(array_map(static fn(array $item): int => (int) ($item['id'] ?? 0), $workplaces));
        $isDirector = (int) ($access['position_id'] ?? 0) === 13;
        $rawWorkplace = $query['workplace_id'] ?? null;
        $workplaceId = $rawWorkplace === null || $rawWorkplace === '' ? null : self::positiveInteger($rawWorkplace);
        if ($rawWorkplace !== null && $rawWorkplace !== '' && $workplaceId === null) {
            self::renderAccessDenied('invalid_station_selection', null);
            return;
        }
        if ($workplaceId === null) {
            $context = ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY);
            $contextId = self::positiveInteger($context['id_depto'] ?? $context['id_estacion'] ?? null);
            $saved = Session::get('module_context') ?? [];
            $savedChecador = $saved[ChecadorAccessService::MODULE_KEY] ?? [];
            $hasSavedContext = !empty($savedChecador['id_depto']) || !empty($savedChecador['id_estacion']);
            if ($isDirector && !$hasSavedContext) $contextId = null;
            $workplaceId = $contextId !== null && in_array($contextId, $authorizedIds, true)
                ? $contextId
                : (!$isDirector && isset($workplaces[0]['id']) ? (int) $workplaces[0]['id'] : null);
        }
        $selectedWorkplace = null;
        if ($workplaceId !== null) {
            $selectedAccess = ChecadorAccessService::authorize($workplaceId);
            if (!($selectedAccess['allowed'] ?? false) || !in_array($workplaceId, $authorizedIds, true)
                || !ModuleStationService::setChecadorWorkplaceContext($workplaceId)) {
                self::renderAccessDenied((string) ($selectedAccess['reason'] ?? 'requested_station_out_of_scope'), $workplaceId);
                return;
            }
            foreach ($workplaces as $option) {
                if ((int) ($option['id'] ?? 0) === $workplaceId) { $selectedWorkplace = $option; break; }
            }
            if ($selectedWorkplace === null) {
                self::renderAccessDenied('requested_station_out_of_scope', $workplaceId);
                return;
            }
        } elseif ($rawWorkplace === '') {
            ModuleStationService::setContext(ChecadorAccessService::MODULE_KEY, null, null);
        }

        $readFilter = static function (string $key) use ($query): ?string {
            $value = $query[$key] ?? null;
            return is_string($value) && trim($value) !== '' ? trim($value) : null;
        };
        $startDate = $readFilter('start_date');
        $endDate = $readFilter('end_date');
        $workerRaw = $query['worker_id'] ?? null;
        $workerId = $workerRaw === null || $workerRaw === '' ? null : self::positiveInteger($workerRaw);
        $workerInvalid = $workerRaw !== null && $workerRaw !== '' && $workerId === null;
        $type = $readFilter('type');
        $status = $readFilter('status');
        $adjustmentSearchRaw = $query['search'] ?? '';
        $adjustmentSearch = is_string($adjustmentSearchRaw) ? trim($adjustmentSearchRaw) : '';
        $adjustmentSearchInvalid = !is_string($adjustmentSearchRaw) || mb_strlen($adjustmentSearch, 'UTF-8') > 120;
        $adjustmentPerPage = self::positiveInteger($query['per_page'] ?? 25);
        $adjustmentPerPageInvalid = $adjustmentPerPage === null || !in_array($adjustmentPerPage, [25, 50, 75, 100], true);
        $adjustmentPerPage = $adjustmentPerPageInvalid ? 25 : $adjustmentPerPage;
        $page = self::positiveInteger($query['page'] ?? 1);
        $pageInvalid = $page === null;
        $page ??= 1;
        $filters = ['worker_id' => $workerId, 'type' => $type, 'status' => $status, 'start_date' => $startDate, 'end_date' => $endDate];
        $state = $workplaceId === null ? 'selection_required' : 'filter_required';
        $stateMessage = $workplaceId === null
            ? 'Selecciona una estación o departamento autorizado para consultar sus ajustes.'
            : 'Selecciona un rango de fechas laborales para consultar ajustes persistidos.';
        $items = [];
        $excludedUnverified = 0;
        $pagination = ['page' => $page, 'per_page' => $adjustmentPerPage, 'total_records' => 0, 'total_pages' => 0];
        $workers = [];
        $workerOptionsMessage = '';
        if ($workplaceId !== null && (($startDate === null && $endDate === null) || ($startDate !== null && $endDate !== null))) {
            try {
                $roster = self::journeyWorkerRosterOptions($workplaceId, $startDate, $endDate);
                $workers = array_values($roster['workers'] ?? []);
                $workerOptionsMessage = (string) ($roster['message'] ?? '');
            } catch (\Throwable $exception) {
                self::logAdjustmentsReadFailure('worker_filter_roster', $workplaceId, $exception);
                $workerOptionsMessage = 'No se pudo cargar el padrón autorizado para el filtro. La consulta no se interpreta como un resultado vacío.';
            }
        }
        if ($workplaceId !== null && ($workerInvalid || $pageInvalid || $adjustmentSearchInvalid || $adjustmentPerPageInvalid)) {
            $state = 'invalid_filter';
            $stateMessage = 'Los filtros enviados no son válidos.';
        } elseif ($workplaceId !== null && (($startDate === null) !== ($endDate === null))) {
            $state = 'invalid_filter';
            $stateMessage = 'Indica ambas fechas para consultar el periodo laboral.';
        } elseif ($workplaceId !== null && $startDate !== null && $endDate !== null) {
            $actor = Auth::user();
            if ($actor === null) {
                self::renderAccessDenied('unauthenticated', $workplaceId);
                return;
            }
            try {
                $read = (new ChecadorAdjustmentSqlReadService())->listForWorkplace($actor, $workplaceId, $filters, $page, $adjustmentPerPage, $adjustmentSearch);
            } catch (\Throwable $exception) {
                self::logAdjustmentsReadFailure('adjustment_list', $workplaceId, $exception);
                $read = ['ok' => false, 'error' => 'sql_read_failed'];
            }
            if (($read['ok'] ?? false) === true) {
                $state = 'ready';
                $stateMessage = '';
                $items = $read['data']['items'] ?? [];
                $pagination = $read['data']['pagination'] ?? $pagination;
                $excludedUnverified = (int) ($read['data']['excluded_unverified_count'] ?? 0);
            } else {
                $state = ($read['error'] ?? '') === 'permission_denied' ? 'denied' : 'error';
                $stateMessage = match ((string) ($read['error'] ?? 'sql_read_failed')) {
                    'permission_denied' => 'No tienes permiso efectivo para consultar ajustes en esta localidad.',
                    'invalid_filter', 'invalid_request' => 'Los filtros no son válidos. El rango máximo es de 31 fechas laborales.',
                    'page_out_of_range' => 'La página solicitada ya no está dentro de los resultados del filtro.',
                    'result_limit_exceeded' => 'El periodo contiene demasiados registros para una consulta segura. Reduce el rango de fechas.',
                    'schema_unavailable' => 'La estructura SQL requerida para consultar ajustes no está disponible.',
                    default => 'Ocurrió un error SQL al consultar los ajustes. No se interpreta como una lista vacía.',
                };
            }
        }

        $selectedWorkplaceName = trim((string) ($selectedWorkplace['nombre'] ?? ''));
        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('Dirección de Operaciones', '/departamento-operativo');
        Breadcrumb::add('Recursos Humanos', '/departamento-operativo/recursos-humanos');
        Breadcrumb::add('Checador', '/departamento-operativo/recursos-humanos/checador');
        Breadcrumb::add('Ajustes administrativos', '');
        $viewData = [
            'title' => 'Ajustes administrativos', 'workspace' => 'adjustments',
            'moduleStationKey' => ChecadorAccessService::MODULE_KEY,
            'moduleStationForceSelector' => $isDirector,
            'moduleStationRequireExplicitSelection' => $isDirector && $workplaceId === null,
            'workplaces' => $workplaces, 'selectedWorkplaceId' => $workplaceId,
            'selectedWorkplaceName' => $selectedWorkplaceName, 'adjustmentState' => $state,
            'adjustmentStateMessage' => $stateMessage, 'adjustmentItems' => $items,
            'adjustmentFilters' => $filters, 'adjustmentPagination' => $pagination, 'adjustmentSearch' => $adjustmentSearch,
            'adjustmentWorkers' => $workers, 'adjustmentWorkerOptionsMessage' => $workerOptionsMessage,
            'adjustmentExcludedUnverified' => $excludedUnverified,
            'adjustmentWriteFeedback' => Session::pull('checador_adjustment_write_feedback', null),
            'adjustmentTypes' => [
                'OVERRIDE_STATUS' => 'Ajuste de estado', 'INTERPRETED_ENTRY_TIME' => 'Hora de entrada interpretada',
                'INTERPRETED_EXIT_TIME' => 'Hora de salida interpretada', 'JUSTIFY_LATENESS' => 'Justificación de retardo',
            ],
            'adjustmentStatuses' => ['ACTIVE' => 'Activo', 'SUPERSEDED' => 'Sustituido', 'CANCELLED' => 'Cancelado'],
            'links' => [
                '/assets/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css',
                '/assets/libs/select2/dist/css/select2.min.css', '/assets/css/select2-modal.css',
            ],
            'scripts' => [
                '/assets/js/vendor.min.js', '/assets/js/core/module-station-selector.js',
                '/assets/libs/select2/dist/js/select2.full.min.js', '/assets/libs/select2/dist/js/i18n/es.js',
                '/assets/libs/datatables.net/js/jquery.dataTables.min.js',
                '/assets/js/departamento-operativo/2-recursos-humanos/checador.adjustments.init.js?v=20261209-1',
            ],
            'help' => false,
        ];
        if ($ajaxNavigation) {
            extract($viewData, EXTR_SKIP);
            ob_start();
            require __DIR__ . '/../Views/departamento-operativo/2-recursos-humanos/checador/workspace-adjustments.php';
            $html = (string) ob_get_clean();
            JsonResponse::send(['success' => true, 'html' => $html], 200, [
                'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0',
                'Pragma' => 'no-cache', 'Expires' => '0', 'Vary' => 'X-Requested-With',
            ]);
        }
        View::render('departamento-operativo/2-recursos-humanos/checador/workspace-adjustments', $viewData, 'departamento-operativo');
    }

    private static function adjustmentErrorWantsJson(): bool
    {
        $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
        $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''), 2)[0]));
        $requestedWith = strtoupper(trim((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')));
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $traditionalForm = in_array($contentType, ['application/x-www-form-urlencoded', 'multipart/form-data'], true)
            && $requestedWith !== 'XMLHTTPREQUEST'
            && !str_contains($accept, 'application/json');
        if ($traditionalForm) return false;
        return str_contains($accept, 'application/json')
            || $contentType === 'application/json'
            || $requestedWith === 'XMLHTTPREQUEST'
            || in_array($method, ['POST', 'PUT', 'DELETE', 'PATCH'], true);
    }

    private static function renderAdjustmentReadFailure(\Throwable $exception): never
    {
        Logger::error('Checador adjustments request failed.', ['exception_class' => $exception::class]);
        if (self::adjustmentErrorWantsJson()) {
            JsonResponse::send(['success' => false, 'message' => 'No fue posible consultar los ajustes. Intenta de nuevo.'], 500, [
                'Cache-Control' => 'private, no-store',
            ]);
        }
        http_response_code(500);
        header('Content-Type: text/html; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        echo '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Ajustes administrativos</title><link rel="stylesheet" href="/assets/css/styles.css"></head><body><main class="container py-5"><div class="alert alert-warning" role="alert"><h1 class="h4">Ajustes administrativos</h1><p>No fue posible consultar los ajustes en este momento. Intenta de nuevo.</p><a class="btn btn-outline-primary" href="/departamento-operativo/recursos-humanos/checador/ajustes">Volver a Ajustes</a></div></main></body></html>';
        exit;
    }

    /** B03 adjustments are written only through the published API facade. */
    public function createAdministrativeAdjustment(): void
    {
        $input = Request::all();
        $workplaceId = self::positiveInteger($input['workplace_id'] ?? null);
        $workerId = self::positiveInteger($input['worker_id'] ?? null);
        $workDate = is_string($input['work_date'] ?? null) ? trim($input['work_date']) : '';
        $key = is_string($input['idempotency_key'] ?? null) ? trim($input['idempotency_key']) : '';
        $redirect = '/departamento-operativo/recursos-humanos/checador/ajustes?' . http_build_query(array_filter([
            'workplace_id' => $workplaceId, 'start_date' => $workDate, 'end_date' => $workDate,
            'worker_id' => $workerId,
        ], static fn(mixed $value): bool => $value !== null && $value !== ''));
        $feedback = static function (string $type, string $message) use ($workplaceId, $workerId, $workDate): void {
            Session::set('checador_adjustment_write_feedback', [
                'type' => $type, 'message' => $message, 'workplace_id' => $workplaceId,
                'worker_id' => $workerId, 'work_date' => $workDate,
            ]);
        };
        $csrf = trim((string) ($input['_csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
        if (!CsrfToken::validate($csrf)) {
            $feedback('error', 'La sesión del formulario venció. Actualiza la página antes de continuar.');
            self::redirect($redirect);
            return;
        }
        if ($workplaceId === null || $workerId === null || !self::isCivilDate($workDate)
            || !preg_match('/\A[\x21-\x7e]{1,64}\z/D', $key)
            || (string) ($input['confirm_adjustment'] ?? '') !== '1') {
            $feedback('error', 'La operación requiere referencias canónicas válidas y confirmación explícita.');
            self::redirect($redirect);
            return;
        }
        $authorization = ChecadorAccessService::authorizeAdjustmentWrite($workplaceId);
        if (!($authorization['allowed'] ?? false)) {
            $feedback('error', 'No tienes permiso efectivo para registrar ajustes en esta estación.');
            self::redirect($redirect);
            return;
        }
        if (!ChecadorDailyReadService::administrativeAdjustmentApiPostOperationsEnabled()) {
            $feedback('error', 'La escritura de ajustes B03 no está habilitada para este ambiente.');
            self::redirect($redirect);
            return;
        }
        $actor = Auth::user();
        if (!$actor) {
            $feedback('error', 'La sesión ya no es válida. Inicia sesión nuevamente.');
            self::redirect($redirect);
            return;
        }
        $result = (new ChecadorDailyReadService())->createAdministrativeAdjustment($actor, $input, $key);
        if (!($result['ok'] ?? false)) {
            $error = (string) ($result['error']['kind'] ?? 'api_unavailable');
            $message = match ($error) {
                'bad_request' => 'Revisa los datos y las referencias canónicas del ajuste.',
                'api_authorization', 'level2_authorization' => 'El API rechazó el permiso o el alcance de esta operación.',
                'api_post_disabled' => 'La escritura B03 no está habilitada en este ambiente.',
                'api_unavailable', 'connectivity', 'transport_failure' => 'No fue posible confirmar el ajuste en el API.',
                default => 'El API no confirmó el ajuste. Actualiza la consulta antes de reintentar.',
            };
            $feedback('error', $message);
            self::redirect($redirect);
            return;
        }
        $data = $result['data'] ?? [];
        $feedback('success', !empty($data['idempotent_replay'])
            ? 'El API confirmó el mismo ajuste previamente registrado.'
            : 'El API confirmó el ajuste administrativo. Revisión: ' . (int) ($data['revision_number'] ?? 0) . '.');
        self::redirect($redirect);
    }

    public function temporaryAccess(): void
    {
        if (array_key_exists('draw', Request::query())) {
            $this->temporaryAccessHistoryData();
            return;
        }
        $this->renderDashboardWorkspace('temporary-access');
    }

    /** Authorized server-side DataTables source for the two temporary-access history tables. */
    private function temporaryAccessHistoryData(): void
    {
        $query=Request::query();
        $draw=self::nonNegativeInteger($query['draw']??null);
        $start=self::nonNegativeInteger($query['start']??null);
        $length=self::positiveInteger($query['length']??null);
        $empty=['draw'=>$draw??0,'recordsTotal'=>0,'recordsFiltered'=>0,'data'=>[]];
        $send=static function(array $body,int $status=200):never{
            JsonResponse::send($body,$status,['Cache-Control'=>'private, no-store, no-cache, must-revalidate, max-age=0','Pragma'=>'no-cache','Expires'=>'0']);
        };
        $actor=Auth::user();
        if(!($actor instanceof \App\Models\Usuario)||!Auth::check())$send($empty+['error'=>'La sesión ya no está disponible.'],401);
        if(ChecadorDailyReadService::demoModeEnabled())$send($empty+['error'=>'La consulta no está disponible en modo demostración.'],403);
        $table=$query['table']??null;
        $workplaceId=self::positiveInteger($query['workplace_id']??null);
        $context=ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY);
        $contextWorkplace=self::positiveInteger($context['id_depto']??$context['id_estacion']??null);
        $searchInput=$query['search']??[];
        $search=is_array($searchInput)&&is_string($searchInput['value']??null)?trim($searchInput['value']):'';
        $regexSearch=is_array($searchInput)&&(($searchInput['regex']??false)===true||($searchInput['regex']??null)==='true');
        $orderInput=$query['order']??[];
        $order=is_array($orderInput)?($orderInput[0]??null):null;
        $orderColumn=is_array($order)?self::nonNegativeInteger($order['column']??null):null;
        $direction=is_array($order)?($order['dir']??null):'desc';
        if($draw===null||$start===null||$start>1000000||$length===null||!in_array($length,[25,50,75,100],true)||$start%$length!==0
            ||($table!=='attendance'&&$table!=='administrative')||$workplaceId===null||$contextWorkplace!==$workplaceId
            ||strlen($search)>100||$regexSearch||!in_array($direction,['asc','desc'],true)){
            $send($empty+['error'=>'La solicitud de la tabla no es válida.'],422);
        }
        if(!(ChecadorAccessService::authorize($workplaceId)['allowed']??false))
            $send($empty+['error'=>'La estación seleccionada ya no está autorizada.'],403);
        if($table==='attendance'){
            $readAccess=ChecadorAccessService::authorizeTemporaryAccess($workplaceId,'leer');
            if(empty($readAccess['allowed']))$send($empty+['error'=>'No tienes acceso al historial de PIN de asistencia.'],403);
            $indexMap=[0=>'worker',1=>'device',2=>'reason',3=>'date',4=>'status',5=>'expiry'];
            if($orderColumn!==null&&!array_key_exists($orderColumn,$indexMap))$send($empty+['error'=>'El orden de la tabla no es válido.'],422);
            $sort=$orderColumn===null?'date':$indexMap[$orderColumn];
            $filters=[];
            foreach(['status','search','worker_id','from','to'] as $key){
                $value=$query['history_'.$key]??'';
                if(!is_string($value))$send($empty+['error'=>'Los filtros del historial no son válidos.'],422);
                $filters[$key]=$value;
            }
            $filters['sort']=$sort;
            $filters['direction']=$direction;
            $filters['global_search']=$search;
            $page=intdiv($start,$length)+1;
            $read=(new \App\Services\ChecadorTemporaryAccessSqlService())->historyForLocality($actor,$workplaceId,$filters,$page,$length);
            if(!($read['ok']??false)){
                $error=(string)($read['error']['kind']??'sql_unavailable');
                $status=$error==='permission_denied'?403:($error==='invalid_filter'?422:503);
                $send($empty+['error'=>$error==='invalid_filter'?'Los filtros del historial no son válidos.':'No fue posible consultar el historial de PIN.'],$status);
            }
            $writerMode=\App\Services\ChecadorTemporaryAccessSqlService::writerMode();
            $canWrite=($writerMode==='PORTAL3' || ($writerMode==='API' && ChecadorDailyReadService::temporaryAccessApiPostOperationsEnabled()))
                && (ChecadorAccessService::authorizeTemporaryAccess($workplaceId,'editar')['allowed']??false)===true;
            $items=[];
            foreach($read['items'] as $item){
                $items[]=[
                    'worker_name'=>(string)($item['nombre_trabajador']??'No disponible'),
                    'device_name'=>(string)($item['device_display']??'Dispositivo'),
                    'reason_label'=>(string)($item['reason_display']??'Motivo no identificado'),
                    'requested_display'=>is_array($item['requested_display']??null)?$item['requested_display']:['display'=>'No disponible','timezone'=>'UTC','local'=>false],
                    'status_display'=>is_array($item['presentation_status']??null)?$item['presentation_status']:['label'=>'Estado no identificado','tone'=>'secondary','registered_label'=>null],
                    'expiry_display'=>is_array($item['expiry_display']??null)?$item['expiry_display']:['display'=>'No disponible','timezone'=>'UTC','local'=>false],
                    'actions_html'=>self::temporaryAttendanceHistoryActions($item,$workplaceId,$canWrite),
                ];
            }
            $send(['draw'=>$draw,'recordsTotal'=>(int)($read['records_total']??0),'recordsFiltered'=>(int)($read['total']??0),'data'=>$items]);
        }

        $adminOrderMap=[0=>'issued',1=>'actor',2=>'device',3=>'pin_status',4=>'session_status',5=>'pin_expiry',6=>'session_expiry'];
        if($orderColumn!==null&&!array_key_exists($orderColumn,$adminOrderMap))$send($empty+['error'=>'El orden de la tabla no es válido.'],422);
        $orderBy=$orderColumn===null?'issued':$adminOrderMap[$orderColumn];
        $read=(new ChecadorAdministrativePinSqlService())->historyForWorkplace($actor,$workplaceId,$start,$length,$search,$orderBy,$direction);
        if(!($read['ok']??false)){
            $error=(string)($read['error']??'admin_pin_read_unavailable');
            $status=$error==='permission_denied'?403:($error==='invalid_request'?422:503);
            $send($empty+['error'=>$status===403?'No tienes acceso al historial de PIN administrativo.':'No fue posible consultar el historial de PIN administrativo.'],$status);
        }
        $items=[];
        foreach($read['items'] as $item){
            $items[]=[
                'issued_display'=>is_array($item['issued_display']??null)?$item['issued_display']:['display'=>'No disponible','timezone'=>'UTC','local'=>false],
                'actor_name'=>(string)($item['actor_name']??'No disponible'),
                'device_name'=>(string)($item['device_name']??'Dispositivo'),
                'pin_status'=>is_array($item['pin_status']??null)?$item['pin_status']:['label'=>'Estado no identificado','tone'=>'secondary'],
                'session_status'=>is_array($item['session_status']??null)?$item['session_status']:['label'=>'Estado no identificado','tone'=>'secondary'],
                'expires_display'=>is_array($item['expires_display']??null)?$item['expires_display']:['display'=>'No disponible','timezone'=>'UTC','local'=>false],
                'session_expires_display'=>is_array($item['session_expires_display']??null)?$item['session_expires_display']:null,
                'actions_html'=>self::administrativePinHistoryActions($item,$workplaceId),
            ];
        }
        $send(['draw'=>$draw,'recordsTotal'=>(int)($read['records_total']??0),'recordsFiltered'=>(int)($read['records_filtered']??0),'data'=>$items]);
    }

    private static function temporaryAttendanceHistoryActions(array $item,int $workplaceId,bool $canWrite):string
    {
        $uuid=(string)($item['request_uuid']??'');
        if(!$canWrite||empty($item['can_cancel'])||!preg_match('/\\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\\z/i',$uuid))return '—';
        $esc=static fn(string $value):string=>htmlspecialchars($value,ENT_QUOTES,'UTF-8');
        return '<form method="post" data-temporary-pin-cancel action="/departamento-operativo/recursos-humanos/checador/acceso-temporal/'.$esc(rawurlencode($uuid)).'/cancel">'
            .'<input type="hidden" name="_csrf_token" value="'.$esc(\App\Core\CsrfToken::token()).'">'
            .'<input type="hidden" name="workplace_id" value="'.(int)$workplaceId.'">'
            .'<input type="hidden" name="history_cancel" value="1">'
            .'<button type="submit" class="btn btn-sm bg-danger-subtle text-danger">Cancelar PIN</button></form>';
    }

    private static function administrativePinHistoryActions(array $item,int $workplaceId):string
    {
        $esc=static fn(string $value):string=>htmlspecialchars($value,ENT_QUOTES,'UTF-8');
        $token=$esc(\App\Core\CsrfToken::token());
        $workplace='<input type="hidden" name="workplace_id" value="'.(int)$workplaceId.'"><input type="hidden" name="return_to" value="acceso-temporal">';
        if(!empty($item['can_revoke_session'])&&is_string($item['session_id']??null)){
            $uuid=$esc(rawurlencode($item['session_id']));
            return '<div class="dropdown dropstart"><button class="btn btn-link text-body p-1" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Acciones del PIN administrativo"><i class="ti ti-dots-vertical" aria-hidden="true"></i></button>'
                .'<ul class="dropdown-menu"><li class="px-3 py-2"><form method="post" action="/departamento-operativo/recursos-humanos/checador/configuracion/admin-session/'.$uuid.'/revoke">'
                .'<input type="hidden" name="_csrf_token" value="'.$token.'">'.$workplace
                .'<label class="form-check small mb-2"><input class="form-check-input" type="checkbox" name="confirm_action" value="1" required> Confirmar revocación</label>'
                .'<button type="submit" class="dropdown-item text-danger p-0"><i class="ti ti-x me-2" aria-hidden="true"></i>Revocar sesión</button></form></li></ul></div>';
        }
        if(!empty($item['can_revoke_pin'])&&is_string($item['authorization_id']??null)){
            $uuid=$esc(rawurlencode($item['authorization_id']));
            return '<div class="dropdown dropstart"><button class="btn btn-link text-body p-1" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Acciones del PIN administrativo"><i class="ti ti-dots-vertical" aria-hidden="true"></i></button>'
                .'<ul class="dropdown-menu"><li class="px-3 py-2"><form method="post" action="/departamento-operativo/recursos-humanos/checador/configuracion/admin-pin/'.$uuid.'/revoke">'
                .'<input type="hidden" name="_csrf_token" value="'.$token.'">'.$workplace
                .'<label class="form-check small mb-2"><input class="form-check-input" type="checkbox" name="confirm_action" value="1" required> Confirmar revocación</label>'
                .'<button type="submit" class="dropdown-item text-danger p-0"><i class="ti ti-x me-2" aria-hidden="true"></i>Revocar PIN</button></form></li></ul></div>';
        }
        return '—';
    }

    public function administrativePinIssue(): void
    {
        $this->handleAdministrativePinWrite('issue');
    }

    public function administrativePinRevoke(string $authorizationUuid): void
    {
        $this->handleAdministrativePinWrite('revoke_pin', $authorizationUuid);
    }

    public function administrativeSessionRevoke(string $sessionUuid): void
    {
        $this->handleAdministrativePinWrite('revoke_session', $sessionUuid);
    }

    private function handleAdministrativePinWrite(string $operation, ?string $uuid = null): void
    {
        header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        $actor = Auth::user();
        $input = Request::all();
        $workplaceId = self::positiveInteger($input['workplace_id'] ?? null);
        if (!$actor || !Auth::check()) {
            http_response_code(401);
            self::redirect('/login');
        }
        $setAdminPinError = static function (string $message) use ($actor, $workplaceId): void {
            Session::set('checador_admin_pin_feedback', [
                'type' => 'error', 'message' => $message, 'user_id' => (int) $actor->id,
                'workplace_id' => $workplaceId, 'at' => time(),
            ]);
        };
        if (!Request::isSecure()) {
            $setAdminPinError('La emisión requiere una conexión HTTPS.');
        } elseif (!\App\Core\CsrfToken::validate(trim((string)($input['_csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')))) {
            $setAdminPinError('Actualiza la página antes de continuar.');
        } elseif (($input['confirm_action'] ?? null) !== '1') {
            $setAdminPinError('Confirma la operación antes de continuar.');
        } elseif ($workplaceId === null) {
            $setAdminPinError('Selecciona una estación autorizada.');
        } else {
            $service = new ChecadorAdministrativePinSqlService();
            $result = match ($operation) {
                'issue' => $service->issue($actor, $workplaceId, self::positiveInteger($input['device_id'] ?? null) ?? 0),
                'revoke_pin' => $service->revokePin($actor, $workplaceId, (string)$uuid),
                'revoke_session' => $service->revokeSession($actor, $workplaceId, (string)$uuid),
                default => ['ok'=>false,'error'=>'invalid_input'],
            };
            if (!empty($result['ok'])) {
                $feedback = ['type'=>'success','message'=>match($operation){
                    'issue'=>'PIN de configuración generado. Muéstralo al Lector ahora; no volverá a mostrarse.',
                    'revoke_pin'=>'PIN pendiente revocado.','revoke_session'=>'Sesión administrativa revocada.',default=>'Operación confirmada.',
                },'user_id'=>(int)$actor->id,'workplace_id'=>$workplaceId,'at'=>time()];
                if ($operation === 'issue') {
                    $feedback['pin']=(string)($result['pin']??'');
                    $feedback['expires_at_utc']=(string)($result['item']['expires_at_utc']??'');
                    $feedback['device_name']=(string)($result['item']['device_name']??'');
                }
                Session::set('checador_admin_pin_feedback',$feedback);
            } else {
                $error=(string)($result['error']??'admin_pin_write_unavailable');
                $message=match($error){
                    'permission_denied'=>'No tienes autorización para esta operación en la estación seleccionada.',
                    'station_mapping_unresolved'=>'No se pudo verificar la localidad y estación autorizadas.',
                    'device_not_found'=>'El dispositivo no pertenece a la estación seleccionada.',
                    'device_inactive'=>'El dispositivo está inactivo.',
                    'credential_unavailable'=>'Se requiere una sola credencial vigente para el dispositivo.',
                    'biometric_grant_unavailable'=>'El dispositivo no tiene un permiso biométrico vigente.',
                    'active_session_exists'=>'El dispositivo ya tiene una sesión administrativa vigente.',
                    'secret_unavailable'=>'La configuración privada compartida no está disponible; no se generó el PIN.',
                    'feature_disabled'=>'El servicio de PIN de configuración sigue deshabilitado.',
                    'invalid_input'=>'La solicitud no es válida.','not_found'=>'No se encontró la autorización dentro de esta estación.',
                    'not_revocable'=>'El registro ya no se encuentra en un estado revocable.',
                    default=>'El servicio de PIN de configuración no está disponible; no se confirmó ningún cambio.',
                };
                Session::set('checador_admin_pin_feedback',['type'=>'error','message'=>$message,'user_id'=>(int)$actor->id,'workplace_id'=>$workplaceId,'at'=>time()]);
            }
        }
        $target = '/departamento-operativo/recursos-humanos/checador/acceso-temporal';
        if($workplaceId!==null)$target.='?workplace_id='.$workplaceId;
        self::redirect($target);
    }

    /** Render a lightweight entry page; operational data is loaded only by its workspace route. */
    private function renderModuleDirectory(): void
    {
        $this->normalizeLegacyWorkplaceUrl();
        Breadcrumb::add('Home', '/home');
        $authenticatedPositionId = (int) (Auth::user()?->id_puesto ?? 0);
        if ($authenticatedPositionId !== ChecadorAccessService::SYSTEMS_PUESTO_ID) {
            Breadcrumb::add('Dirección de Operaciones', '/departamento-operativo');
            Breadcrumb::add('Recursos Humanos', '/departamento-operativo/recursos-humanos');
        }
        Breadcrumb::add('Checador', '');

        $access = ChecadorAccessService::authorize();
        $systemsAdministrativeReadOnly = false;
        $remoteOnlyAccess = false;
        if ($authenticatedPositionId === ChecadorAccessService::SYSTEMS_PUESTO_ID) {
            $systemsAccess = ChecadorAccessService::authorizeSystemsAdministrativeRead();
            if (!empty($systemsAccess['allowed'])) {
                $access = $systemsAccess;
                $systemsAdministrativeReadOnly = true;
            } else {
                $access = ChecadorAccessService::authorizeRemoteAttendance();
                if (empty($access['allowed'])) {
                    self::renderAccessDenied((string) ($systemsAccess['reason'] ?? $access['reason'] ?? 'authorization_lookup_failed'), null);
                    return;
                }
                $remoteOnlyAccess = true;
            }
        } elseif (empty($access['allowed'])) {
            $systemsAccess = ChecadorAccessService::authorizeSystemsAdministrativeRead();
            if (!empty($systemsAccess['allowed'])) {
                $access = $systemsAccess;
                $systemsAdministrativeReadOnly = true;
            } else {
                $access = ChecadorAccessService::authorizeRemoteAttendance();
                if (empty($access['allowed'])) {
                    self::renderAccessDenied((string) ($systemsAccess['reason'] ?? $access['reason'] ?? 'authorization_lookup_failed'), null);
                    return;
                }
                $remoteOnlyAccess = true;
            }
        }

        $workplaces = is_array($access['workplaces'] ?? null) ? $access['workplaces'] : [];
        if ($remoteOnlyAccess) {
            $requestedWorkplace = self::positiveInteger(Request::get('workplace_id'));
            $authorizedIds = array_map('intval', array_column($workplaces, 'id'));
            $workplaceId = $requestedWorkplace !== null && in_array($requestedWorkplace, $authorizedIds, true)
                ? $requestedWorkplace
                : (count($authorizedIds) === 1 ? $authorizedIds[0] : null);
        } else {
            $workplaceId = $this->sessionWorkplaceId($access);
        }
        $isOperationsDirector = !$remoteOnlyAccess && !$systemsAdministrativeReadOnly
            && (int) ($access['position_id'] ?? 0) === 13;
        if ($workplaceId === null && !$isOperationsDirector && $workplaces !== []) {
            $fallbackWorkplaceId = (int) ($workplaces[0]['id'] ?? 0);
            if ($fallbackWorkplaceId > 0
                && ($systemsAdministrativeReadOnly
                    ? ChecadorAccessService::authorizeSystemsAdministrativeRead($fallbackWorkplaceId)['allowed']
                    : ChecadorAccessService::authorize($fallbackWorkplaceId)['allowed'])
                && ModuleStationService::setChecadorWorkplaceContext($fallbackWorkplaceId)) {
                $workplaceId = $fallbackWorkplaceId;
            }
        }

        $workplaceName = '';
        foreach ($workplaces as $workplace) {
            if ((int) ($workplace['id'] ?? 0) === (int) ($workplaceId ?? 0)) {
                $workplaceName = (string) ($workplace['nombre'] ?? '');
                break;
            }
        }
        $departmentIds = array_map(
            static fn(array $item): int => (int) ($item['id'] ?? 0),
            $access['department_workplaces'] ?? []
        );
        $workplaceKind = $workplaceId !== null && in_array($workplaceId, $departmentIds, true)
            ? 'Departamento'
            : 'Estación';
        $requiresExplicitWorkplaceSelection = $isOperationsDirector;
        if ($systemsAdministrativeReadOnly) {
            $moduleNavigation = $this->buildSystemsModuleNavigation($workplaceId);
        } elseif ($remoteOnlyAccess) {
            $moduleNavigation = $workplaceId === null ? [] : [[
                'label' => 'Asistencia remota',
                'description' => 'Administra únicamente los vínculos y las autorizaciones remotas de personal de tu estación autorizada.',
                'utility' => 'Personal · Vigencia · Historial',
                'action' => 'Administrar accesos',
                'icon' => 'ti-device-mobile-message',
                'href' => '/departamento-operativo/recursos-humanos/checador/asistencia-remota?workplace_id=' . $workplaceId,
                'available' => true,
            ]];
        } else {
            $moduleNavigation = $requiresExplicitWorkplaceSelection && $workplaceId === null
                ? []
                : $this->buildModuleNavigation($workplaceId, $access);
        }

        View::render(
            'departamento-operativo/2-recursos-humanos/checador/index',
            [
                'title' => 'Checador',
                'workplaces' => $workplaces,
                'selectedWorkplaceId' => $workplaceId,
                'selectedWorkplaceName' => $workplaceName,
                'selectedWorkplaceKind' => $workplaceKind,
                'moduleNavigation' => $moduleNavigation,
                'requiresExplicitWorkplaceSelection' => $requiresExplicitWorkplaceSelection,
                'systemsAdministrativeReadOnly' => $systemsAdministrativeReadOnly,
                'isModuleDirectory' => true,
                'moduleStationKey' => ChecadorAccessService::MODULE_KEY,
                'links' => [],
                'scripts' => [
                    '/assets/js/core/module-station-selector.js',
                    '/assets/js/departamento-operativo/2-recursos-humanos/checador.module-station.init.js?v=20261116-1',
                ],
                'help' => false,
            ],
            'departamento-operativo'
        );
    }

    /** Build Systems navigation only from its effective, station-scoped capabilities. */
    private function buildSystemsModuleNavigation(?int $workplaceId): array
    {
        if ($workplaceId === null || $workplaceId < 1) return [];
        $base = '/departamento-operativo/recursos-humanos/checador';
        $query = '?workplace_id=' . $workplaceId;
        $entries = [[
            'label' => 'Asistencia del día',
            'description' => 'Consulta la asistencia persistida de una estación autorizada.',
            'utility' => 'Personal · Marcaciones · Consulta',
            'action' => 'Ver asistencia',
            'icon' => 'ti-calendar-check',
            'href' => $base . '/asistencia' . $query,
            'available' => true,
        ]];

        if (ChecadorAccessService::authorizeScheduling($workplaceId, 'leer')['allowed'] ?? false) {
            $entries[] = [
                'label' => 'Programación de horarios',
                'description' => 'Consulta y administra programación solo con sus permisos específicos vigentes.',
                'utility' => 'Programación · Estación autorizada',
                'action' => 'Abrir programación',
                'icon' => 'ti-calendar-time',
                'href' => $base . '/programacion-semanal' . $query,
                'available' => true,
            ];
        }

        if (ChecadorAccessService::authorizeShiftTemplateCatalogRead($workplaceId)['allowed'] ?? false) {
            $entries[] = [
                'label' => 'Horarios y turnos',
                'description' => 'Consulta las plantillas de la estación seleccionada.',
                'utility' => 'Plantillas · Estación autorizada',
                'action' => 'Abrir horarios',
                'icon' => 'ti-calendar-time',
                'href' => $base . '/horarios-turnos',
                'available' => true,
            ];
        }
        $actor = Auth::user();
        if ($actor instanceof \App\Models\Usuario) {
            $remote = (new \App\Services\ChecadorRemoteAttendanceService())->pageContext((int) $actor->id);
            if (in_array($workplaceId, array_column($remote['workplaces'] ?? [], 'id'), true)) {
                $entries[] = [
                    'label' => 'Asistencia remota',
                    'description' => 'Consulta personal y administra vínculos de cuenta en la estación seleccionada.',
                    'utility' => 'Vínculos · Telegram · Historial',
                    'action' => 'Abrir asistencia remota',
                    'icon' => 'ti-device-mobile-message',
                    'href' => $base . '/asistencia-remota' . $query,
                    'available' => true,
                ];
            }
        }

        $entries[] = [
            'label' => 'Configuración técnica',
            'description' => 'Consulta los catálogos y perfiles técnicos autorizados para la estación seleccionada.',
            'utility' => 'Plantillas · Lector · Dispositivos · Periodos',
            'action' => 'Abrir configuración',
            'icon' => 'ti-settings',
            'href' => $base . '/configuracion',
            'available' => true,
        ];

        $configurationLinks = [
            'Reglas de asistencia' => [
                !empty(ChecadorAccessService::authorizeAttendancePolicy($workplaceId, 'leer')['allowed']),
                '/configuracion#reglas-asistencia', 'ti-adjustments-check', 'Consulta las reglas y sus vigencias.',
            ],
            'Periodos laborales' => [
                !empty(\App\Services\ChecadorPayrollPeriodConfigurationService::authorizeConfiguration($workplaceId, 'leer')['allowed']),
                '/configuracion-periodos', 'ti-calendar-cog', 'Consulta la periodicidad institucional.',
            ],
            'Lectores biométricos' => [
                !empty(ChecadorAccessService::authorizeAdministrativeDevices($workplaceId)['allowed'])
                    || !empty(ChecadorAccessService::authorizeReaderProfiles($workplaceId)['allowed']),
                '/configuracion#lectores-biometricos', 'ti-fingerprint', 'Consulta los lectores y perfiles autorizados.',
            ],
        ];
        foreach ($configurationLinks as $label => [$allowed, $href, $icon, $description]) {
            if (!$allowed) continue;
            $entries[] = [
                'label' => $label,
                'description' => $description,
                'action' => 'Abrir configuración',
                'icon' => $icon,
                'href' => $base . $href,
                'available' => true,
            ];
        }

        if ($actor instanceof \App\Models\Usuario) {
            $grantAdmin = (new ChecadorPermissionGrantAdminService())->actorAccess(
                (int) $actor->id,
                ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS
            );
            if (!empty($grantAdmin['show_entry']) && !empty($grantAdmin['can_read'])) {
                $entries[] = [
                    'label' => 'Permisos y capacidades',
                    'description' => 'Consulta y administra concesiones de terceros con los permisos efectivos de Configuración y Recursos Humanos/Checador.',
                    'utility' => 'Alcance · Vigencias · Historial',
                    'action' => !empty($grantAdmin['can_write']) ? 'Administrar capacidades' : 'Consultar capacidades',
                    'icon' => 'ti-shield-lock',
                    'href' => '/configuracion/checador/permisos-capacidades',
                    'available' => true,
                ];
            }
        }

        return $entries;
    }

    /** Build the original institutional cards using the current authorized routes and read gates. */
    private function buildModuleNavigation(?int $workplaceId, array $access): array
    {
        $base = '/departamento-operativo/recursos-humanos/checador';
        $departmentSelected = $workplaceId !== null
            && in_array(
                $workplaceId,
                array_map(
                    'intval',
                    array_column(
                        $access['department_workplaces'] ?? [],
                        'id'
                    )
                ),
                true
            );
        $scheduleRead = $workplaceId !== null
            && (ChecadorAccessService::authorizeScheduling($workplaceId, 'leer')['allowed'] ?? false) === true;
        $m04TemplateRead = $workplaceId !== null
            && (ChecadorAccessService::authorizeShiftTemplateCatalogRead($workplaceId)['allowed'] ?? false) === true;
        $temporaryRead = $workplaceId !== null
            && in_array($workplaceId, array_map('intval', array_column($access['station_workplaces'] ?? [], 'id')), true)
            && (ChecadorAccessService::authorizeTemporaryAccess($workplaceId, 'leer')['allowed'] ?? false) === true;
        $currentUser = Auth::user();
        $remoteAttendanceManage = $currentUser instanceof \App\Models\Usuario
            && $workplaceId !== null
            && (ChecadorAccessService::authorizeRemoteAttendance($workplaceId)['allowed'] ?? false) === true;

        $periodConfigurationAccess = \App\Services\ChecadorPayrollPeriodConfigurationService::authorizeConfiguration();
        $comodinesRead = $currentUser instanceof \App\Models\Usuario
            && ChecadorV2PermissionService::allowsComodines(
                (int) $currentUser->id,
                (int) $currentUser->id_puesto,
                ChecadorV2PermissionService::COMODINES_READ
            );
        $payrollRead = $workplaceId !== null
            && (new ChecadorPayrollComparisonReadService())->authorization($workplaceId)['allowed'];
        $coveragePlanningRead = ChecadorCoveragePlanningController::evaluateAccess(
            static fn(): ?object => $currentUser instanceof \App\Models\Usuario ? $currentUser : null,
            static fn(): array => $access
        )['allowed'];
        $auditRead = ChecadorAuditController::evaluateAccess(
            static fn(): ?object => $currentUser instanceof \App\Models\Usuario ? $currentUser : null,
            static fn(): array => $access
        )['allowed'];

        $entries = [
            [
                'label' => 'Asistencia del día',
                'description' => 'Consulta las checadas, horarios y estado de asistencia del personal de tu estación.',
                'utility' => 'Personal · Marcaciones · Incidencias',
                'action' => 'Ver asistencia',
                'icon' => 'ti-calendar-check',
                'href' => $base . '/asistencia',
                'available' => true,
            ],
            [
                'label' => 'Asistencia por periodo',
                'description' => 'Consulta la asistencia registrada por colaborador durante su periodo institucional.',
                'utility' => 'Periodo · Horarios · Resultados',
                'action' => 'Ver periodo',
                'icon' => 'ti-calendar-week',
                'href' => $base . '/asistencia-semanal',
                'available' => true,
            ],
            [
                'label' => 'Asistencia remota',
                'description' => 'Administra el vínculo de cuenta Portal y las autorizaciones de asistencia remota para personal dentro de tu alcance.',
                'utility' => 'Personal · Vigencia · Historial',
                'action' => 'Administrar accesos',
                'icon' => 'ti-device-mobile-message',
                'href' => $base . '/asistencia-remota',
                'available' => $remoteAttendanceManage,
                'unavailable' => 'Disponible con autorización específica y alcance Checador vigente.',
            ],
            [
                'label' => 'Rol de comodines',
                'description' => 'Consulta las programaciones registradas y su estado para la estación autorizada.',
                'utility' => 'Periodo · Estado · Estación · Consulta',
                'action' => 'Consultar rol',
                'icon' => 'ti-users-group',
                'href' => $base . '/rol-comodines',
                'available' => $comodinesRead,
                'unavailable' => 'Disponible para estaciones autorizadas en Checador.',
            ],
            [
                'label' => 'Programación de horarios',
                'description' => 'Consulta y organiza los turnos del personal en el periodo institucional de cada estación.',
                'utility' => 'Turnos · Descansos · Asignaciones',
                'action' => 'Ver programación',
                'icon' => 'ti-calendar-week',
                'href' => $base . '/programacion-semanal',
                'available' => $scheduleRead,
                'unavailable' => $departmentSelected
                    ? 'La programación de turnos no está habilitada para este departamento.'
                    : 'Disponible con autorización de lectura de programación.',
            ],
            [
                'label' => 'Configuración de periodos',
                'description' => 'Consulta el historial y configura la periodicidad institucional por localidad.',
                'utility' => 'Periodicidad · Vigencia · Historial',
                'action' => 'Configurar periodos',
                'icon' => 'ti-calendar-cog',
                'href' => $base . '/configuracion-periodos',
                'available' => !empty($periodConfigurationAccess['allowed']),
                'unavailable' => 'Disponible para Dirección de Operaciones con alcance autorizado en Checador.',
            ],
            [
                'label' => 'Horarios y turnos',
                'description' => 'Revisa los horarios disponibles, las asignaciones vigentes y su historial.',
                'utility' => 'Horarios · Vigencias · Historial',
                'action' => 'Consultar horarios',
                'icon' => 'ti-clock-hour-4',
                'href' => $base . '/horarios-turnos',
                // The route permits either operational schedule read or M04 catalog read.
                'available' => $scheduleRead || $m04TemplateRead,
                'unavailable' => 'Disponible con autorización de lectura de horarios.',
            ],
            [
                'label' => 'Jornadas laborales',
                'description' => 'Consulta jornadas evaluadas, tiempos registrados y situaciones que requieren revisión.',
                'utility' => 'Jornadas · Horas · Seguimiento',
                'action' => 'Consultar jornadas',
                'icon' => 'ti-clipboard-check',
                'href' => $base . '/jornadas',
                'available' => true,
            ],
            [
                'label' => 'Incidencias',
                'description' => 'Revisa las incidencias del personal, su estado y el seguimiento de cada caso.',
                'utility' => 'Registros · Estados · Historial',
                'action' => 'Ver incidencias',
                'icon' => 'ti-alert-circle',
                'href' => $base . '/incidencias',
                'available' => $workplaceId !== null && (ChecadorAccessService::authorizeIncidenceRead($workplaceId)['allowed'] ?? false) === true,
            ],
            [
                'label' => 'Ajustes administrativos',
                'description' => 'Consulta los ajustes documentados y las referencias asociadas a las evaluaciones.',
                'utility' => 'Referencias · Motivos · Consulta',
                'action' => 'Consultar ajustes',
                'icon' => 'ti-adjustments',
                'href' => $base . '/ajustes',
                'available' => true,
            ],
            [
                'label' => 'PIN temporal',
                'description' => 'Consulta solicitudes de acceso temporal para trabajadores y su estado.',
                'utility' => 'Solicitudes · Accesos · Seguimiento',
                'action' => 'Ver solicitudes',
                'icon' => 'ti-key',
                'href' => $base . '/acceso-temporal',
                'available' => $temporaryRead,
                'unavailable' => 'No disponible para este centro o perfil.',
            ],
            [
                'label' => 'Reportes de asistencia',
                'description' => 'Consulta marcaciones y reportes integrales de asistencia en horas por estación, colaborador y periodo, con exportación XLSX y CSV.',
                'utility' => 'Horas · Marcaciones · XLSX · CSV',
                'action' => 'Abrir reportes de asistencia',
                'icon' => 'ti-file-report',
                'href' => $base . '/reporte',
                'available' => true,
            ],
            [
                'label' => 'Nómina y asistencia',
                'description' => 'Consolida días, horas, incidencias y referencias documentales de nómina por estación, periodo automático y colaborador.',
                'utility' => 'Periodos · Horas · Excel Nómina',
                'action' => 'Abrir nómina y asistencia',
                'icon' => 'ti-scale',
                'href' => $base . '/comparacion-nomina',
                'available' => $payrollRead,
                'unavailable' => 'No disponible para este centro o perfil.',
            ],
            [
                'label' => 'Planeación de cobertura',
                'description' => 'Simula las necesidades de personal, horarios y cobertura operativa ante la reducción de la jornada laboral.',
                'utility' => 'Cobertura · Personal · Simulación',
                'action' => 'Abrir planeación',
                'icon' => 'ti-chart-infographic',
                'href' => $base . '/planeacion-cobertura',
                'available' => $coveragePlanningRead,
                'unavailable' => 'Disponible exclusivamente para Dirección de Operaciones.',
            ],
            [
                'label' => 'Auditoría del Checador',
                'description' => 'Consulta evidencia original, trazabilidad de jornadas, controles laborales, dispositivos, historial administrativo e integridad.',
                'utility' => 'Control · Evidencia · Cumplimiento',
                'action' => 'Abrir auditoría',
                'icon' => 'ti-shield-check',
                'href' => $base . '/auditoria',
                'available' => $auditRead,
                'unavailable' => 'Disponible exclusivamente para Dirección de Operaciones.',
            ],
            [
                'label' => 'Configuración',
                'description' => 'Accede a la configuración de horarios, reglas de asistencia, puestos y lectores.',
                'utility' => 'Horarios · Reglas · Personal · Lectores',
                'action' => 'Abrir configuración',
                'icon' => 'ti-settings',
                'href' => $base . '/configuracion',
                'available' => true,
            ],
        ];

        if (!$comodinesRead) {
            $entries = array_values(array_filter(
                $entries,
                static fn(array $entry): bool => ($entry['label'] ?? '') !== 'Rol de comodines'
            ));
        }

        return array_values(array_filter($entries, static fn(array $entry): bool => ($entry['available'] ?? false) === true));
    }

    private function renderDashboardWorkspace(?string $workspace, bool $dedicatedScheduleHistory = false, ?array $navigationInput = null, bool $partialResponse = false): void
    {
        $query = $navigationInput ?? ($workspace === 'daily-attendance' && Request::method() === 'POST'
            ? Request::json()
            : Request::query());
        $scheduleHistoryMode = $workspace === null && $dedicatedScheduleHistory;
        $scheduleWeekMode = $workspace === 'schedule-week';
        $systemsAccount = Auth::user() instanceof \App\Models\Usuario
            && (int) (Auth::user()?->id_puesto ?? 0) === ChecadorAccessService::SYSTEMS_PUESTO_ID;
        if ($systemsAccount && $workspace !== null
            && !in_array($workspace, ['daily-attendance', 'schedule-week'], true)) {
            self::renderAccessDenied('systems_workspace_not_available', null);
            return;
        }
        $systemsReadOnlyRequested = (int) (Auth::user()?->id_puesto ?? 0) === ChecadorAccessService::SYSTEMS_PUESTO_ID
            && $workspace === 'daily-attendance';
        Breadcrumb::add('Home', '/home');
        if (!$systemsReadOnlyRequested) {
            Breadcrumb::add('Dirección de Operaciones', '/departamento-operativo');
            Breadcrumb::add('Recursos Humanos', '/departamento-operativo/recursos-humanos');
        }
        $workspaceTitles = [
            'daily-attendance' => 'Asistencia del día',
            'schedule-week' => 'Programación de horarios',
            'journeys' => 'Jornadas laborales',
            'incidences' => 'Incidencias',
            'adjustments' => 'Ajustes administrativos',
            'temporary-access' => 'PIN temporal',
        ];
        Breadcrumb::add(
            'Checador',
            ($scheduleHistoryMode || $scheduleWeekMode || $workspace !== null)
                ? '/departamento-operativo/recursos-humanos/checador'
                : ''
        );
        if ($workspace !== null) {
            Breadcrumb::add($workspaceTitles[$workspace] ?? 'Checador', '');
        } elseif ($scheduleHistoryMode) {
            Breadcrumb::add('Configuración', '/departamento-operativo/recursos-humanos/checador/configuracion');
            Breadcrumb::add('Horarios y turnos', '');
        } elseif ($scheduleWeekMode) {
            Breadcrumb::add('Programación de horarios', '');
        }

        $hasExplicitWorkplace = array_key_exists('workplace_id', $query);
        $requestedWorkplace = self::positiveInteger($query['workplace_id'] ?? null);
        $requestedWorkerValue = $query['worker_id'] ?? null;
        $requestedWorker = self::positiveInteger($requestedWorkerValue);
        $requestedWorkerInvalid = array_key_exists('worker_id', $query)
            && $requestedWorkerValue !== null
            && !(is_scalar($requestedWorkerValue) && trim((string) $requestedWorkerValue) === '')
            && $requestedWorker === null;
        $snapshotRefProvided = array_key_exists('snapshot_ref', $query);
        $snapshotRef = self::safeSnapshotRef($query['snapshot_ref'] ?? null);
        $sessionUser = Auth::user();
        $systemsScopeActive = $sessionUser instanceof \App\Models\Usuario
            && (int) ($sessionUser->id_puesto ?? 0) === ChecadorAccessService::SYSTEMS_PUESTO_ID
            && ($workspace === 'daily-attendance' || $workspace === 'schedule-week' || $scheduleHistoryMode);
        $access = $systemsScopeActive
            ? ChecadorAccessService::authorizeSystemsAdministrativeRead()
            : ChecadorAccessService::authorize(null);
        $systemsAdministrativeReadOnly = false;
        if ($systemsScopeActive && $workspace === 'daily-attendance' && !empty($access['allowed'])) {
            $systemsAdministrativeReadOnly = true;
        } elseif (!$systemsScopeActive && empty($access['allowed']) && $workspace === 'daily-attendance') {
            $systemsAccess = ChecadorAccessService::authorizeSystemsAdministrativeRead();
            if (!empty($systemsAccess['allowed'])) {
                $access = $systemsAccess;
                $systemsAdministrativeReadOnly = true;
            }
        }
        if (!$access['allowed']) {
            self::renderAccessDenied((string) ($access['reason'] ?? 'authorization_lookup_failed'), $requestedWorkplace);
            return;
        }
        $authorizeWorkplace = static fn(?int $localityId): array => $systemsScopeActive
            ? ChecadorAccessService::authorizeSystemsAdministrativeRead($localityId)
            : ChecadorAccessService::authorize($localityId);
        $workplaces = $access['workplaces'];
        $m04AutolavadoAdmin = $scheduleHistoryMode
            ? ChecadorAccessService::authorizeStationTemplateAdministration(ChecadorAccessService::AUTOLAVADO_LOCALITY_ID)
            : ['allowed' => false, 'workplaces' => []];
        if (($m04AutolavadoAdmin['allowed'] ?? false) === true) {
            foreach (($m04AutolavadoAdmin['workplaces'] ?? []) as $autolavado) {
                if ((int) ($autolavado['id'] ?? 0) === ChecadorAccessService::AUTOLAVADO_LOCALITY_ID
                    && !in_array(ChecadorAccessService::AUTOLAVADO_LOCALITY_ID, array_map('intval', array_column($workplaces, 'id')), true)) {
                    $workplaces[] = $autolavado;
                }
            }
        }
        $authorizedStationWorkplaceIds = array_values(array_map(
            static fn(array $item): int => (int) ($item['id'] ?? 0),
            is_array($access['station_workplaces'] ?? null) ? $access['station_workplaces'] : []
        ));
        $rawWorkplace = $query['workplace_id'] ?? null;
        if ($hasExplicitWorkplace && $rawWorkplace !== '' && $requestedWorkplace === null) {
            self::renderAccessDenied('invalid_station_selection', null);
            return;
        }
        $isDailyAttendanceGet = $workspace === 'daily-attendance' && Request::method() === 'GET';
        if ($isDailyAttendanceGet && $hasExplicitWorkplace) {
            if ($rawWorkplace === '' || $requestedWorkplace === null) {
                self::renderAccessDenied('invalid_station_selection', null);
                return;
            }

            $authorizedWorkplaceIds = array_map('intval', array_column($workplaces, 'id'));
            $legacyWorkplaceAccess = $authorizeWorkplace($requestedWorkplace);
            if (!in_array($requestedWorkplace, $authorizedWorkplaceIds, true)
                || !($legacyWorkplaceAccess['allowed'] ?? false)) {
                self::renderAccessDenied(
                    (string) ($legacyWorkplaceAccess['reason'] ?? 'requested_station_out_of_scope'),
                    $requestedWorkplace
                );
                return;
            }

            // A legacy URL can seed a missing context, but it cannot replace a
            // newer authorized selection already saved by the station selector.
            $moduleContext = ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY);
            $sessionWorkplace = self::positiveInteger($moduleContext['id_depto'] ?? $moduleContext['id_estacion'] ?? null);
            if ($sessionWorkplace !== null) {
                $sessionWorkplaceAccess = $authorizeWorkplace($sessionWorkplace);
                if (in_array($sessionWorkplace, $authorizedWorkplaceIds, true)
                    && ($sessionWorkplaceAccess['allowed'] ?? false)) {
                    $requestedWorkplace = $sessionWorkplace;
                } else {
                    ModuleStationService::setContext(ChecadorAccessService::MODULE_KEY, null, null);
                }
            }
        }
        if ($requestedWorkplace !== null) {
            $isM04AutolavadoSelection = $scheduleHistoryMode
                && $requestedWorkplace === ChecadorAccessService::AUTOLAVADO_LOCALITY_ID;
            $selectedAccess = $isM04AutolavadoSelection
                ? ChecadorAccessService::authorizeShiftTemplateCatalogRead($requestedWorkplace)
                : $authorizeWorkplace($requestedWorkplace);
            if (!$selectedAccess['allowed']) {
                self::renderAccessDenied((string) ($selectedAccess['reason'] ?? 'requested_station_out_of_scope'), $requestedWorkplace);
                return;
            }
            $contextSaved = ModuleStationService::setChecadorWorkplaceContext($requestedWorkplace)
                || ($isM04AutolavadoSelection
                    && ModuleStationService::setChecadorM04TemplateWorkplaceContext($requestedWorkplace));
            if (!$contextSaved) {
                self::renderAccessDenied('requested_station_out_of_scope', $requestedWorkplace);
                return;
            }
        } elseif ($hasExplicitWorkplace) {
            // An explicit empty value is a deliberate unselected state, not a
            // signal to restore the previous station from this module's session.
            ModuleStationService::setContext(ChecadorAccessService::MODULE_KEY, null, null);
        } else {
            $moduleContext = ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY);
            $contextWorkplace = $scheduleHistoryMode
                ? (ModuleStationService::getChecadorM04TemplateWorkplaceContext()
                    ?? self::positiveInteger($moduleContext['id_depto'] ?? $moduleContext['id_estacion'] ?? null))
                : self::positiveInteger($moduleContext['id_depto'] ?? $moduleContext['id_estacion'] ?? null);
            if ($contextWorkplace !== null && in_array($contextWorkplace, array_column($workplaces, 'id'), true)) {
                $requestedWorkplace = $contextWorkplace;
            } elseif ($workplaces !== []) {
                // First load uses an actually authorized option from the
                // Checador scope; the normal authorization/context write below
                // still runs before any source is queried.
                $requestedWorkplace = (int) $workplaces[0]['id'];
            }
            if ($requestedWorkplace !== null) {
                $isM04AutolavadoSelection = $scheduleHistoryMode
                    && $requestedWorkplace === ChecadorAccessService::AUTOLAVADO_LOCALITY_ID;
                $selectedAccess = $isM04AutolavadoSelection
                    ? ChecadorAccessService::authorizeShiftTemplateCatalogRead($requestedWorkplace)
                    : $authorizeWorkplace($requestedWorkplace);
                if (!$selectedAccess['allowed']) {
                    self::renderAccessDenied((string) ($selectedAccess['reason'] ?? 'requested_station_out_of_scope'), $requestedWorkplace);
                    return;
                }
                $contextSaved = ModuleStationService::setChecadorWorkplaceContext($requestedWorkplace)
                    || ($isM04AutolavadoSelection
                        && ModuleStationService::setChecadorM04TemplateWorkplaceContext($requestedWorkplace));
                if (!$contextSaved) {
                    self::renderAccessDenied('requested_station_out_of_scope', $requestedWorkplace);
                    return;
                }
            }
        }

        if ($workspace === 'schedule-week' && $requestedWorkplace !== null
            && empty(ChecadorAccessService::authorizeScheduling($requestedWorkplace, 'leer')['allowed'])) {
            self::renderAccessDenied('scheduling_permission_denied', $requestedWorkplace);
            return;
        }
        if ($scheduleHistoryMode && $requestedWorkplace !== null
            && empty(ChecadorAccessService::authorizeShiftTemplateCatalogRead($requestedWorkplace)['allowed'])) {
            self::renderAccessDenied('schedule_template_read_permission_denied', $requestedWorkplace);
            return;
        }

        // M01 filters are POSTed as JSON. Any legacy GET context/filter query
        // is normalized only after its workplace has been reauthorized and the
        // selected canonical context has been persisted in this session.
        if ($isDailyAttendanceGet && $query !== []) {
            self::redirect('/departamento-operativo/recursos-humanos/checador/asistencia');
        }

        // Temporary Access inherits the authorized Checador read ACL and
        // physical-station scope. Re-check both before any queue request.
        if ($workspace === 'temporary-access') {
            $temporaryAccessRead = ChecadorAccessService::authorizeTemporaryAccess($requestedWorkplace, 'leer');
            if (!($temporaryAccessRead['allowed'] ?? false)) {
                self::renderAccessDenied((string) ($temporaryAccessRead['reason'] ?? 'temporary_access_permission_denied'), $requestedWorkplace);
                return;
            }
        }
        // Synthetic fixtures are permitted only by the development-only gate.
        // Production and preproduction always use the operational data path.
        $advancedDemoMode = ChecadorDailyReadService::demoModeEnabled();
        // Asistencia del Día muestra únicamente lecturas persistidas en MariaDB.
        // Los fixtures sintéticos siguen aislados de esta consulta operativa.
        $m01DemoMode = false;
        $demoMode = $workspace === 'daily-attendance' ? $m01DemoMode : $advancedDemoMode;
        $realApiPostOperationsEnabled = ChecadorDailyReadService::realApiPostOperationsEnabled();
        $apiPostOperationsEnabled = $m01DemoMode
            ? false
            : ($demoMode || $realApiPostOperationsEnabled);
        $temporaryAccessWriterMode = \App\Services\ChecadorTemporaryAccessSqlService::writerMode();
        $canViewTemporaryPin = $workspace === 'temporary-access'
            && !$demoMode
            && ($temporaryAccessWriterMode === 'PORTAL3' || ChecadorDailyReadService::temporaryAccessApiPostOperationsEnabled())
            && (ChecadorAccessService::authorizeTemporaryAccess($requestedWorkplace, 'editar')['allowed'] ?? false) === true;
        $demoScenario = $demoMode ? ChecadorDailyReadService::configuredDemoScenario() : null;

        $date = isset($query['date']) && is_string($query['date']) ? trim($query['date']) : '';
        $defaultTimezoneResolution = null;
        if (($workspace === null || $workspace === 'daily-attendance' || $workspace === 'schedule-week')
            && !$scheduleHistoryMode && $requestedWorkplace !== null && $date === '') {
            if ($demoMode) {
                // The existing ready fixtures are contract-shaped for this
                // fixed reference date. The discrete Demo marker below makes
                // clear that this is not the calendar's real current day.
                $date = ChecadorDailyReadService::demoReferenceDate();
            } else {
                // M03 resolves the canonical timezone from Portal3's SQL-backed
                // versioned locality records. Other Checador reads retain their
                // current owner-specific path until their slice is migrated.
                $candidateDate = gmdate('Y-m-d');
                $date = $candidateDate;
                $defaultUser = Auth::user();
                if ($defaultUser) {
                    try {
                        if ($workspace === 'schedule-week') {
                            $defaultTimezone = (new \App\Services\ChecadorWeeklyScheduleSqlReadService())
                                ->timezoneForDate($requestedWorkplace, $candidateDate);
                            if ($defaultTimezone !== null) {
                                $date = ChecadorOperationalPeriod::currentLocalDate(
                                    $defaultTimezone,
                                    new \DateTimeImmutable('now', new \DateTimeZone('UTC'))
                                ) ?? $candidateDate;
                            }
                        } elseif ($workspace === 'daily-attendance') {
                            $authorizedM01LocalityIds = array_values(array_filter(array_map(
                                static fn(array $item): int => (int) ($item['id'] ?? 0),
                                $workplaces
                            ), static fn(int $id): bool => $id > 0));
                            $defaultTimezoneResolution = (new ChecadorDailyAttendanceSqlReadService())
                                ->resolveCurrentLocalDay($requestedWorkplace, $authorizedM01LocalityIds);
                            if (($defaultTimezoneResolution['ok'] ?? false) === true) {
                                $date = (string) $defaultTimezoneResolution['data']['local_date'];
                            }
                        } else {
                            $defaultReader = new ChecadorDailyReadService();
                            $defaultTimezoneResolution = $defaultReader->resolveWorkplaceLocalDay(
                                $defaultUser, $requestedWorkplace, $candidateDate
                            );
                            if (($defaultTimezoneResolution['ok'] ?? false) === true) {
                                $localToday = ChecadorOperationalPeriod::currentLocalDate(
                                    (string) ($defaultTimezoneResolution['data']['timezone'] ?? ''),
                                    new \DateTimeImmutable('now', new \DateTimeZone('UTC'))
                                );
                                if ($localToday === null) {
                                    $defaultTimezoneResolution = ['ok' => false, 'error' => ['kind' => 'timezone_unresolved', 'status' => 502]];
                                } else {
                                    $date = $localToday;
                                    if ($localToday !== $candidateDate) $defaultTimezoneResolution = null;
                                }
                            }
                        }
                    } catch (\Throwable) {
                        if ($workspace !== 'schedule-week') {
                            $defaultTimezoneResolution = ['ok' => false, 'error' => [
                                'kind' => $workspace === 'daily-attendance' ? 'database_unavailable' : 'api_unavailable',
                                'status' => 0,
                            ]];
                        }
                    }
                }
            }
        }
        $m01DefaultDateResolution = $workspace === 'daily-attendance' && !$demoMode
            ? $defaultTimezoneResolution
            : null;
        if ($scheduleHistoryMode) {
            $rawHistoryPage = self::positiveInteger($query['page'] ?? 1);
            $this->renderScheduleHistory(
                $requestedWorkplace,
                $workplaces,
                $requestedWorker,
                $date,
                $rawHistoryPage ?? 1,
                $rawHistoryPage === null,
                $demoMode,
                $demoScenario
            );
            return;
        }
        if ($scheduleWeekMode) {
            $period = null;
            if ($requestedWorkplace !== null) {
                $periodYear = self::positiveInteger($query['period_year'] ?? null);
                $periodNumber = self::positiveInteger($query['period_number'] ?? null);
                if (array_key_exists('period_year', $query) || array_key_exists('period_number', $query)) {
                    if ($periodYear !== null && $periodNumber !== null) {
                        $period = \App\Services\ChecadorPayrollPeriodService::byNumber(
                            $requestedWorkplace, $periodYear, $periodNumber
                        );
                    }
                } elseif (isset($query['week_start']) && is_string($query['week_start'])) {
                    // Legacy Monday URLs remain valid and resolve to the institutional
                    // payroll period containing that date.
                    $period = \App\Services\ChecadorPayrollPeriodService::currentForDate(
                        $requestedWorkplace, trim($query['week_start'])
                    );
                } else {
                    $period = \App\Services\ChecadorPayrollPeriodService::currentForDate(
                        $requestedWorkplace, $date
                    );
                }
            }
            $requestedDateBlock = self::positiveInteger($query['date_block'] ?? null);
            $calendar = self::scheduleCalendarParameters($query);
            $explicitPeriodRequested = array_key_exists('period_year', $query)
                || array_key_exists('period_number', $query)
                || array_key_exists('week_start', $query)
                || array_key_exists('date_block', $query)
                || (($calendar['calendar_view'] ?? $calendar['view'] ?? '') === 'month');
            $this->renderScheduleWeek($requestedWorkplace, $workplaces, $period, $demoMode, $demoScenario, $requestedDateBlock, $partialResponse, $calendar, $explicitPeriodRequested);
            return;
        }

        $page = self::positiveInteger($query['page'] ?? 1) ?? 1;
        $perPage = min(200, self::positiveInteger($query['per_page'] ?? 50) ?? 50);
        $timezone = null;
        $events = [];
        $demoWorkerFilterNoMatches = false;
        $pagination = null;
        $snapshotMeta = null;
        $level2Meta = null;
        $level2Loaded = false;
        $effectiveSchedules = [];
        $effectiveScheduleErrors = [];
        $observedOnlyEvents = [];
        $m01SqlReadSuccessful = false;
        $attendanceEvents = [];
        $attendanceCoverage = ['status' => 'not_available', 'complete' => false, 'message' => 'No se pudo confirmar la cobertura de marcaciones.'];
        $attendanceRoster = ['status' => 'not_available', 'coverage' => 'unknown', 'workers' => [], 'message' => 'Padrón no disponible.'];
        $attendanceRosterFallbackAllowed = false;
        $attendanceRows = [];
        $workerSelectOptions = [];
        $journeys = [];
        $journeyErrors = [];
        $administrativeIncidences = [];
        $administrativeErrors = [];
        $administrativeEvaluations = [];
        $administrativeEvaluationErrors = [];
        $lifecyclePermissions = [
            'resolve' => false,
            'authorize' => false,
            'reject' => false,
            'revoke' => false,
        ];
        $lifecycleKeys = [];
        $lifecycleFeedback = Session::pull('checador_lifecycle_feedback', null);
        $incidenceCreateFeedback = Session::pull('checador_incidence_create_feedback', null);
        if (!is_array($incidenceCreateFeedback)
            || (int) ($incidenceCreateFeedback['workplace_id'] ?? 0) !== (int) ($requestedWorkplace ?? 0)
            || (string) ($incidenceCreateFeedback['return_date'] ?? '') !== $date) {
            $incidenceCreateFeedback = null;
        }
        $incidenceCreateAllowed = false;
        $incidenceCreateKeys = [];
        $evaluationPermissions = [
            'evaluate' => false,
            'authorize_falta' => false,
        ];
        $evaluationKeys = [];
        $evaluationFeedback = Session::pull('checador_evaluation_feedback', null);
        $temporaryAccessFeedback = Session::pull('checador_temporary_access_feedback', null);
        $currentUser = Auth::user();
        $administrativePinPanel = ['ok'=>false, 'state'=>'unavailable', 'devices'=>[], 'history'=>[], 'can_issue'=>false, 'can_revoke'=>false];
        $administrativePinFeedback = null;
        if ($workspace === 'temporary-access' && !$demoMode && $requestedWorkplace !== null && $currentUser !== null) {
            $administrativePinPanel = (new ChecadorAdministrativePinSqlService())->readForWorkplace($currentUser, $requestedWorkplace);
            $feedback = Session::pull('checador_admin_pin_feedback', null);
            if (is_array($feedback) && (int) ($feedback['user_id'] ?? 0) === (int) $currentUser->id
                && (int) ($feedback['workplace_id'] ?? 0) === $requestedWorkplace && (int) ($feedback['at'] ?? 0) >= time() - 60) {
                $administrativePinFeedback = $feedback;
            }
        }
        if (!is_array($temporaryAccessFeedback)
            || (int) ($temporaryAccessFeedback['user_id'] ?? 0) !== (int) ($currentUser->id ?? 0)
            || (int) ($temporaryAccessFeedback['workplace_id'] ?? 0) !== (int) ($requestedWorkplace ?? 0)) {
            // One-time secret feedback is discarded if the user or station
            // context changed before the redirect was consumed.
            $temporaryAccessFeedback = null;
        }
        $temporaryAccessPanel = [
            'visible' => false,
            'can_edit' => false,
            'state' => 'unavailable',
            'requests' => [],
            'message' => '',
            'cancelable_uuid' => null,
        ];
        $temporaryDirectCandidates = ['ok'=>false, 'items'=>[]];
        if ($canViewTemporaryPin && $requestedWorkplace !== null && $currentUser !== null
            && in_array($temporaryAccessWriterMode, ['API', 'PORTAL3'], true)) {
            $temporaryDirectCandidates = self::temporaryDirectCandidates($currentUser, $requestedWorkplace);
        }
        $temporaryBiometricAlerts = null;
        if ($workspace === 'temporary-access' && !$demoMode && $requestedWorkplace !== null && $currentUser !== null) {
            $temporaryBiometricAlerts = (new \App\Services\ChecadorTemporaryAccessSqlService())->openAlertsForLocality($currentUser, $requestedWorkplace);
        }
        $temporaryAccessHistory = null;
        $temporaryAccessHistoryFilters = [];
        if ($workspace === 'temporary-access' && !$demoMode && $requestedWorkplace !== null && $currentUser !== null) {
            foreach (['status', 'search', 'worker_id', 'from', 'to', 'sort', 'direction'] as $key) {
                $value = $query['history_'.$key] ?? '';
                $temporaryAccessHistoryFilters[$key] = is_string($value) ? $value : '';
            }
            $temporaryAccessHistoryFilters['sort'] = $temporaryAccessHistoryFilters['sort'] ?: 'date';
            $temporaryAccessHistoryFilters['direction'] = $temporaryAccessHistoryFilters['direction'] ?: 'desc';
            $historyPage = self::positiveInteger($query['history_page'] ?? 1) ?? 1;
            $temporaryAccessHistory = (new \App\Services\ChecadorTemporaryAccessSqlService())->historyForLocality(
                $currentUser, $requestedWorkplace, $temporaryAccessHistoryFilters, $historyPage
            );
        }
        $state = 'idle';
        $stateMessage = '';
        $workspaceNeedsExistingSnapshot = in_array($workspace, ['journeys', 'incidences', 'adjustments'], true);
        $workspaceSnapshotMissing = $workspaceNeedsExistingSnapshot && $snapshotRef === null;
        if ($workspace === 'journeys' && $requestedWorkplace === null) {
            $state = 'idle';
            $stateMessage = 'Selecciona una localidad autorizada para revisar jornadas.';
        } elseif ($workspace === 'journeys') {
            $state = 'persisted_read_contract_unavailable';
            $stateMessage = 'La consulta independiente de jornadas persistidas está bloqueada: falta un contrato SQL autorizado para esta proyección. No se consulta API ni se interpreta la falta de resultados como una jornada vacía.';
        } elseif ($workspaceSnapshotMissing) {
            $state = 'snapshot_state_unavailable';
            $stateMessage = 'Carga primero la asistencia diaria para abrir esta vista con una consulta estable y su referencia autorizada.';
        }

        if ($workspace !== 'temporary-access' && $workspace !== 'journeys' && !$workspaceSnapshotMissing && $requestedWorkplace !== null && $date !== '') {
            $user = Auth::user();
            if (!$user) {
                $state = 'error';
                $stateMessage = 'La sesión ya no es válida. Inicia sesión nuevamente.';
            } else {
                $workerCatalog = null;
                try {
                    if ($workspace === 'daily-attendance') {
                        $workerCatalog = (new \App\Services\ChecadorAttendanceRosterService())
                            ->workersForAttendanceFilter($requestedWorkplace, $date, null, false);
                        $authorizedM01LocalityIds = array_values(array_filter(array_map(
                            static fn(array $item): int => (int) ($item['id'] ?? 0),
                            $workplaces
                        ), static fn(int $id): bool => $id > 0));
                        $rawAttendance = self::readDailySqlAttendance(
                            $requestedWorkplace,
                            $date,
                            $requestedWorker,
                            $requestedWorkerInvalid,
                            $authorizedM01LocalityIds,
                            $workerCatalog,
                            $m01DefaultDateResolution
                        );
                        $state = $rawAttendance['state'];
                        $stateMessage = $rawAttendance['state_message'];
                        $m01SqlReadSuccessful = ($rawAttendance['sql_read_success'] ?? false) === true;
                        $timezone = $rawAttendance['timezone'];
                        $events = $rawAttendance['events'];
                        $attendanceEvents = $rawAttendance['attendance_events'];
                        $attendanceCoverage = $rawAttendance['attendance_coverage'];
                        $attendanceRoster = $rawAttendance['attendance_roster'];
                        $attendanceRosterFallbackAllowed = $rawAttendance['roster_fallback_allowed'];
                        $workerSelectOptions = $rawAttendance['worker_options'];
                        $requestedWorker = $rawAttendance['selected_worker_id'];
                        $scheduledComodines = $rawAttendance['scheduled_comodines'];
                        $attendanceRows = $rawAttendance['attendance_rows'];
                        $effectiveSchedules = $rawAttendance['effective_schedules'];
                        $effectiveScheduleErrors = $rawAttendance['effective_schedule_errors'];
                        $observedOnlyEvents = $rawAttendance['observed_only_events'];
                        $administrativeIncidences = $rawAttendance['administrative_incidences'] ?? [];
                        $administrativeErrors = $rawAttendance['administrative_errors'] ?? [];
                    } else {
                    $reader = new ChecadorDailyReadService();
                    $snapshotState = null;

                    if ($snapshotRefProvided && $snapshotRef === null) {
                        $state = 'snapshot_state_unavailable';
                        $stateMessage = 'La consulta estable ya no está disponible. Vuelve a consultar para obtener una nueva lectura.';
                    } elseif ($snapshotRef !== null) {
                        $snapshotState = self::loadSnapshotState($snapshotRef, (int) $user->id, $requestedWorkplace, $date);
                        if ($snapshotState === null) {
                            $state = 'snapshot_state_unavailable';
                            $stateMessage = 'La consulta estable ya no está disponible. Vuelve a consultar para obtener una nueva lectura.';
                        } elseif (($snapshotState['expired'] ?? false) === true) {
                            $state = 'snapshot_expired';
                            $stateMessage = 'La consulta estable expiró. Vuelve a consultar para obtener una nueva lectura.';
                        }
                    } else {
                        // Snapshot creation is an explicit API write and does not
                        // belong to rendering a workspace. A previously issued
                        // reference remains readable through the existing contract.
                        $state = 'snapshot_state_unavailable';
                        $stateMessage = 'La consulta estable no está disponible. Vuelve a consultar mediante la operación explícita autorizada.';
                    }

                    if ($snapshotState !== null && !isset($snapshotState['expired']) && $state === 'idle') {
                        $timezone = $snapshotState['timezone'];
                        $snapshotMeta = $snapshotState['snapshot'];
                        if (!$level2Loaded) {
                            $level2Result = $reader->getLevel2WindowStatus($user, $requestedWorkplace, $timezone);
                            if (!$level2Result['ok']) {
                                [$state, $stateMessage] = self::stateForLevel2Error($level2Result['error']['kind']);
                            } else {
                                $level2Meta = $level2Result['data'];
                                $level2Loaded = true;
                            }
                        }
                        if ($state !== 'idle') {
                            // Fail closed: do not reuse a prior completeness badge.
                        } else {
                            $cursor = $snapshotState['cursors'][$page] ?? ($page === 1 ? null : '__missing__');
                            if ($cursor === '__missing__') {
                                $state = 'snapshot_state_unavailable';
                                $stateMessage = 'La página solicitada no pertenece a la consulta estable actual.';
                            } else {
                                $readResult = $reader->readDailyPunchSnapshotPage(
                                    $user,
                                    (string) $snapshotMeta['snapshot_token'],
                                    $cursor,
                                    $perPage,
                                    $demoMode ? $requestedWorker : null
                                );
                                if (!$readResult['ok']) {
                                    [$state, $stateMessage] = self::stateForError($readResult['error']['kind']);
                                    if (in_array($readResult['error']['kind'], ['snapshot_expired', 'snapshot_invalid', 'snapshot_authorization'], true)) $snapshotMeta = null;
                                } else {
                                    $state = 'success';
                                    $events = $readResult['events'];
                                    if ($demoMode && $requestedWorker !== null) {
                                        $events = array_values(array_filter(
                                            $events,
                                            static fn(array $event): bool => self::positiveInteger($event['id_personal_resuelto'] ?? null) === $requestedWorker
                                        ));
                                        $matchedRecords = self::nonNegativeInteger($readResult['pagination']['matched_records'] ?? null);
                                        $demoWorkerFilterNoMatches = $matchedRecords === 0;
                                    }
                                    $canonicalWorkerIds = [];
                                    foreach ($events as $event) {
                                        $workerId = self::positiveInteger($event['id_personal_resuelto'] ?? null);
                                        if ($workerId !== null) {
                                            $canonicalWorkerIds[$workerId] = true;
                                        }
                                    }
                                    foreach (array_keys($canonicalWorkerIds) as $workerId) {
                                        $scheduleResult = $reader->getEffectiveSchedule(
                                            $user,
                                            (int) $workerId,
                                            $requestedWorkplace,
                                            $date
                                        );
                                        if ($scheduleResult['ok']) {
                                            $effectiveSchedules[(int) $workerId] = $scheduleResult['data'];
                                        } else {
                                            $effectiveScheduleErrors[(int) $workerId] = $scheduleResult['error']['kind'];
                                        }
                                    }
                                    $attendanceRoster = (new \App\Services\ChecadorAttendanceRosterService())->currentRoster(
                                        $requestedWorkplace,
                                        $date,
                                        (string) ($timezone['timezone'] ?? ''),
                                        $demoMode
                                    );
                                    if ($demoMode && $requestedWorker !== null
                                        && in_array($requestedWorker, array_map(
                                            static fn(array $worker): int => (int) ($worker['worker_id'] ?? 0),
                                            $attendanceRoster['workers'] ?? []
                                        ), true)) {
                                        // A demo filter may only select the fixture worker explicitly returned
                                        // by the isolated roster; arbitrary browser-supplied identities stay out.
                                        $canonicalWorkerIds[$requestedWorker] = true;
                                    }
                                    // A browser-supplied worker filter is not itself proof of identity scope.
                                    // For a current-day worker without a PunchEvent, only the locally resolved
                                    // canonical roster may enable read-only incidence/evaluation lookups. Historical
                                    // workers are admitted only when the authorized snapshot actually observed them.
                                    $administrativeReadWorkerIds = $canonicalWorkerIds;
                                    if (!$demoMode && $requestedWorker !== null
                                        && in_array($requestedWorker, array_map(
                                            static fn(array $worker): int => (int) ($worker['worker_id'] ?? 0),
                                            $attendanceRoster['workers'] ?? []
                                        ), true)) {
                                        $administrativeReadWorkerIds[$requestedWorker] = true;
                                    }
                                    // Read the stable snapshot independently of the on-screen page so the daily
                                    // worker summary is not silently limited to the current 50-row page.
                                    $attendanceSet = self::readAttendanceSnapshotSet(
                                        $reader,
                                        $user,
                                        (string) ($snapshotMeta['snapshot_token'] ?? ''),
                                        $demoMode ? $requestedWorker : null
                                    );
                                    $attendanceEvents = $attendanceSet['events'];
                                    $attendanceCoverage = $attendanceSet['coverage'];
                                    $rosterIds = array_map(static fn(array $worker): int => (int) $worker['worker_id'], $attendanceRoster['workers']);
                                    foreach (array_slice($rosterIds, 0, 50) as $rosterWorkerId) {
                                        if (isset($effectiveSchedules[$rosterWorkerId]) || isset($effectiveScheduleErrors[$rosterWorkerId])) continue;
                                        $scheduleResult = $reader->getEffectiveSchedule($user, $rosterWorkerId, $requestedWorkplace, $date);
                                        if ($scheduleResult['ok']) $effectiveSchedules[$rosterWorkerId] = $scheduleResult['data'];
                                        else $effectiveScheduleErrors[$rosterWorkerId] = $scheduleResult['error']['kind'];
                                    }
                                    foreach (array_keys($canonicalWorkerIds) as $workerId) {
                                        $journeyResult = $reader->evaluateJourney(
                                            $user,
                                            (int) $workerId,
                                            $requestedWorkplace,
                                            $date,
                                            (string) ($snapshotMeta['snapshot_audit_ref'] ?? '')
                                        );
                                        if ($journeyResult['ok']) {
                                            $journeys[(int) $workerId] = $journeyResult['data'];
                                        } else {
                                            $journeyErrors[(int) $workerId] = $journeyResult['error']['kind'];
                                        }
                                    }
                                    foreach (array_keys($administrativeReadWorkerIds) as $workerId) {
                                        // P3-G reads go through the existing authenticated read boundary in both
                                        // runtimes. Demo mode only changes the service response source; it does
                                        // not bypass the Portal3 page/station authorization above.
                                        $incidenceResult = $reader->readApplicableIncidences(
                                            $user,
                                            (int) $workerId,
                                            $requestedWorkplace,
                                            $date,
                                            $date
                                        );
                                        if (!$incidenceResult['ok']) {
                                            $administrativeErrors[(int) $workerId] = $incidenceResult['error']['kind'];
                                        } else {
                                            $details = [];
                                            $historyFailed = false;
                                            foreach ($incidenceResult['data']['incidences'] as $summary) {
                                                $detailResult = $reader->readIncidence($user, (string) $summary['uuid_incidencia']);
                                                if (!$detailResult['ok']) {
                                                    $historyFailed = true;
                                                    break;
                                                }
                                                $details[] = array_merge(
                                                    $detailResult['data'],
                                                    [
                                                        'source_classification' => $summary['source_classification'] ?? 'API_V2',
                                                        'summary_reason' => $summary['reason'] ?? null,
                                                        'summary_evidence_reference' => $summary['evidence_reference'] ?? null,
                                                        'summary_created_at_utc' => $summary['created_at_utc'] ?? null,
                                                    ]
                                                );
                                            }
                                            if ($historyFailed) {
                                                $administrativeErrors[(int) $workerId] = 'administrative_unavailable';
                                            } else {
                                                $administrativeIncidences[(int) $workerId] = $details;
                                            }
                                        }

                                        $evaluationResult = $reader->readAdministrativeEvaluation(
                                            $user,
                                            (int) $workerId,
                                            $requestedWorkplace,
                                            $date
                                        );
                                        if ($evaluationResult['ok']) {
                                            $administrativeEvaluations[(int) $workerId] = $evaluationResult['data'];
                                        } else {
                                            $administrativeEvaluationErrors[(int) $workerId] = $evaluationResult['error']['kind'];
                                        }
                                    }
                                    $pagination = [
                                        'current_page' => $page,
                                        'has_more' => $readResult['pagination']['has_more'],
                                        'next_cursor' => $readResult['pagination']['next_cursor'],
                                        'page_size' => $readResult['pagination']['page_size'],
                                        'matched_records' => $readResult['pagination']['matched_records'] ?? null,
                                    ];
                                    $snapshotState['cursors'][$page + 1] = $readResult['pagination']['next_cursor'];
                                    self::saveSnapshotState($snapshotRef, $snapshotState);
                                    $profiles = [];
                                    foreach ($attendanceRoster['workers'] as $profile) $profiles[(int) $profile['worker_id']] = $profile;
                                    $observedIds = [];
                                    $eventsByWorker = [];
                                    foreach ($attendanceEvents as $attendanceEvent) {
                                        $workerId = self::positiveInteger($attendanceEvent['id_personal_resuelto'] ?? null);
                                        if ($workerId === null) continue;
                                        $observedIds[$workerId] = true;
                                        $eventsByWorker[$workerId][] = $attendanceEvent;
                                    }
                                    $profiles += (new \App\Services\ChecadorAttendanceRosterService())->observedProfiles(
                                        array_map('intval', array_keys($observedIds)),
                                        $demoMode
                                    );
                                    foreach (array_keys($observedIds) as $workerId) {
                                        $profiles[$workerId] ??= ['worker_id' => (int) $workerId, 'full_name' => 'Trabajador ' . (int) $workerId, 'employee_number' => null];
                                    }
                                    $workerSelectOptions = array_values(array_filter(
                                        $profiles,
                                        static function (array $profile): bool {
                                            $name = trim((string) ($profile['full_name'] ?? ''));
                                            return $name !== '' && preg_match('/^Trabajador\s+\d+$/u', $name) !== 1;
                                        }
                                    ));
                                    usort($workerSelectOptions, static function (array $left, array $right): int {
                                        $byName = strnatcasecmp(
                                            trim((string) ($left['full_name'] ?? '')),
                                            trim((string) ($right['full_name'] ?? ''))
                                        );
                                        return $byName !== 0
                                            ? $byName
                                            : ((int) ($left['worker_id'] ?? 0) <=> (int) ($right['worker_id'] ?? 0));
                                    });
                                    if ($requestedWorker !== null) {
                                        $profiles = array_intersect_key($profiles, [$requestedWorker => true]);
                                    }
                                    foreach ($profiles as $workerId => $profile) {
                                        $attendanceRows[(int) $workerId] = \App\Services\ChecadorAttendanceProjection::workerRow(
                                            $profile,
                                            $eventsByWorker[(int) $workerId] ?? [],
                                            $journeys[(int) $workerId] ?? null,
                                            (string) ($timezone['timezone'] ?? '')
                                        );
                                        $attendanceRows[(int) $workerId]['schedule'] = $effectiveSchedules[(int) $workerId] ?? null;
                                        $attendanceRows[(int) $workerId]['schedule_error'] = $effectiveScheduleErrors[(int) $workerId]
                                            ?? (isset($effectiveSchedules[(int) $workerId]) ? null : 'schedule_not_loaded');
                                        $calculation = $journeys[(int) $workerId]['calculation'] ?? null;
                                        $workedSeconds = is_array($calculation)
                                            && ($calculation['estado_calculo'] ?? null) === 'CALCULATED'
                                            && is_int($calculation['segundos_trabajados_totales'] ?? null)
                                            && $calculation['segundos_trabajados_totales'] >= 0
                                            ? $calculation['segundos_trabajados_totales']
                                            : null;
                                        $attendanceRows[(int) $workerId]['worked_seconds'] = $workedSeconds;
                                        $attendanceRows[(int) $workerId]['worked_time_source'] = $workedSeconds === null ? null : 'API_V2_P2';
                                        $attendanceRows[(int) $workerId]['incidence_count'] = isset($administrativeIncidences[(int) $workerId])
                                            ? count($administrativeIncidences[(int) $workerId]) : null;
                                    }
                                }
                            }
                        }
                    }
                    }
                } catch (\Throwable $exception) {
                    try {
                        Logger::error('Checador dashboard workspace read failed', [
                            'workspace' => $workspace ?? 'directory',
                            'workplace_id' => $requestedWorkplace,
                            'exception_class' => $exception::class,
                            'exception_code' => substr((string) $exception->getCode(), 0, 32),
                            'exception_file' => basename($exception->getFile()),
                            'exception_line' => $exception->getLine(),
                        ]);
                    } catch (\Throwable) {
                        // Diagnostics must never prevent the safe read-only fallback.
                    }

                    $state = 'error';
                    $stateMessage = 'La consulta no está disponible en este momento.';
                    if ($workspace === 'daily-attendance'
                        && !$demoMode
                        && $workerCatalog !== null
                        && $requestedWorkplace !== null) {
                        try {
                            $authorizedM01LocalityIds = array_values(array_filter(array_map(
                                static fn(array $item): int => (int) ($item['id'] ?? 0),
                                $workplaces
                            ), static fn(int $id): bool => $id > 0));
                            $referenceRead = self::readDailySqlAttendance(
                                $requestedWorkplace,
                                $date,
                                $requestedWorker,
                                $requestedWorkerInvalid,
                                $authorizedM01LocalityIds,
                                $workerCatalog,
                                $m01DefaultDateResolution
                            );
                            if (($referenceRead['roster_fallback_allowed'] ?? false) === true) {
                                $attendanceRoster = $referenceRead['attendance_roster'];
                                $attendanceRosterFallbackAllowed = true;
                                $attendanceRows = $referenceRead['attendance_rows'];
                                $workerSelectOptions = $referenceRead['worker_options'];
                                $observedOnlyEvents = $referenceRead['observed_only_events'];
                                $requestedWorker = $referenceRead['selected_worker_id'];
                                $state = 'unavailable';
                                $stateMessage = 'Marcaciones no disponibles. Se muestra el padrón vigente autorizado como referencia; no confirma asistencia, horario ni pertenencia histórica para la fecha.';
                            }
                        } catch (\Throwable $fallbackException) {
                            try {
                                Logger::error('Checador attendance roster fallback failed', [
                                    'workplace_id' => $requestedWorkplace,
                                    'exception_class' => $fallbackException::class,
                                    'exception_code' => substr((string) $fallbackException->getCode(), 0, 32),
                                    'exception_file' => basename($fallbackException->getFile()),
                                    'exception_line' => $fallbackException->getLine(),
                                ]);
                            } catch (\Throwable) {
                                // Keep the original workspace failure as the response.
                            }
                        }
                    }
                }
            }
        } elseif ($workspace !== 'temporary-access' && !$workspaceSnapshotMissing && ($requestedWorkplace !== null || $date !== '')) {
            $state = 'error';
            $stateMessage = 'Selecciona un centro de trabajo y una fecha válida.';
        }

        $paginationLinks = self::paginationLinks($requestedWorkplace, $date, $pagination, $snapshotRef, $page, $requestedWorker);

        foreach (array_keys($lifecyclePermissions) as $action) {
            $lifecyclePermissions[$action] = $apiPostOperationsEnabled
                && (ChecadorAccessService::authorizeLifecycle(null, $action)['allowed'] ?? false);
        }
        $evaluationPermissions['evaluate'] = $apiPostOperationsEnabled
            && (ChecadorAccessService::authorizeEvaluation(null)['allowed'] ?? false);
        $evaluationPermissions['authorize_falta'] = $apiPostOperationsEnabled
            && (ChecadorAccessService::authorizeFalta(null)['allowed'] ?? false);
        foreach (array_keys($journeys) as $workerId) {
            $evaluationKeys[(int) $workerId] = [
                'evaluate' => self::newIdempotencyKey(),
                'authorize_falta' => self::newIdempotencyKey(),
                'expected_calculation_revision_id' => self::positiveInteger(
                    $journeys[$workerId]['calculation']['calculation_id'] ?? null
                ),
            ];
            if (is_array($evaluationFeedback)
                && (int) ($evaluationFeedback['worker_id'] ?? 0) === (int) $workerId
                && (string) ($evaluationFeedback['date'] ?? '') === $date
                && (int) ($evaluationFeedback['workplace_id'] ?? 0) === (int) $requestedWorkplace
                && in_array((string) ($evaluationFeedback['action'] ?? ''), ['evaluate', 'authorize_falta'], true)
                && trim((string) ($evaluationFeedback['retry_idempotency_key'] ?? '')) !== '') {
                $evaluationKeys[(int) $workerId][(string) $evaluationFeedback['action']] = (string) $evaluationFeedback['retry_idempotency_key'];
            }
        }
        if (!$demoMode && $realApiPostOperationsEnabled && $requestedWorkplace !== null) {
            $incidenceCreateAllowed = ChecadorAccessService::authorizeIncidenceCreate($requestedWorkplace)['allowed'] ?? false;
        }
        $administrativeWorkerIds = array_unique(array_merge(
            array_map('intval', array_keys($administrativeIncidences)),
            array_map('intval', array_keys($administrativeErrors)),
            array_map('intval', array_keys($administrativeEvaluations)),
            array_map('intval', array_keys($administrativeEvaluationErrors)),
            array_map('intval', array_keys($journeys))
        ));
        foreach ($administrativeWorkerIds as $workerId) {
            $retryKey = is_array($incidenceCreateFeedback)
                && (int) ($incidenceCreateFeedback['worker_id'] ?? 0) === (int) $workerId
                ? (string) ($incidenceCreateFeedback['retry_idempotency_key'] ?? '')
                : '';
            $incidenceCreateKeys[(int) $workerId] = $retryKey !== '' ? $retryKey : self::newIdempotencyKey();
        }
        foreach ($administrativeIncidences as $workerIncidences) {
            foreach ($workerIncidences as $incidence) {
                $uuid = (string) ($incidence['uuid_incidencia'] ?? '');
                if ($uuid === '') continue;
                foreach (array_keys($lifecyclePermissions) as $action) {
                    $retryKey = is_array($lifecycleFeedback)
                        && ($lifecycleFeedback['uuid'] ?? '') === $uuid
                        && ($lifecycleFeedback['action'] ?? '') === $action
                        ? (string) ($lifecycleFeedback['retry_idempotency_key'] ?? '')
                        : '';
                    $lifecycleKeys[$uuid][$action] = $retryKey !== '' ? $retryKey : self::newIdempotencyKey();
                }
            }
        }

        // Temporary Access is a separate capability and only applies to an
        // explicitly authorized physical station, never a department alias.
        if ($requestedWorkplace !== null && $workspace !== 'daily-attendance') {
                $temporaryReadAccess = ChecadorAccessService::authorizeTemporaryAccess($requestedWorkplace, 'leer');
                if (!empty($temporaryReadAccess['allowed'])) {
                    $temporaryAccessPanel['visible'] = true;
                    $temporaryAccessPanel['can_edit'] = !$demoMode
                        && ($temporaryAccessWriterMode === 'PORTAL3' || ChecadorDailyReadService::temporaryAccessApiPostOperationsEnabled())
                        && (ChecadorAccessService::authorizeTemporaryAccess($requestedWorkplace, 'editar')['allowed'] ?? false) === true;
                if ($demoMode) {
                    $temporaryAccessPanel['state'] = 'demo_blocked';
                    $temporaryAccessPanel['message'] = 'El acceso temporal no está simulado. No se consultó la API ni se ejecutaron acciones.';
                } elseif (!$currentUser) {
                    $temporaryAccessPanel['state'] = 'error';
                    $temporaryAccessPanel['message'] = 'La sesión ya no es válida. Inicia sesión nuevamente.';
                } else {
                    try {
                        $temporaryReader = new \App\Services\ChecadorTemporaryAccessSqlService();
                        $queueResult = $temporaryReader->listForLocality($currentUser, $requestedWorkplace);
                    } catch (\Throwable) {
                        $queueResult = ['ok' => false, 'error' => ['kind' => 'api_unavailable', 'status' => 503]];
                    }
                    if (($queueResult['ok'] ?? false) === true) {
                        $temporaryAccessPanel['state'] = 'success';
                        $temporaryAccessPanel['requests'] = array_values(array_filter(
                            $queueResult['requests'] ?? [],
                            static fn(array $request): bool => ChecadorAccessService::temporaryAccessRequestBelongsToLocality(
                                self::positiveInteger($request['id_estacion'] ?? null),
                                $requestedWorkplace
                            )
                        ));
                    } else {
                        $temporaryAccessPanel['state'] = 'error';
                        $temporaryAccessPanel['message'] = match ((string) ($queueResult['error']['kind'] ?? 'api_unavailable')) {
                            'api_authentication' => 'La autenticación de acceso temporal no está disponible.',
                            'api_authorization' => 'La API no autoriza la consulta de solicitudes en este centro.',
                            default => 'Las solicitudes de acceso temporal no están disponibles; no se confirma que la cola esté vacía.',
                        };
                    }
                }

                $cancelable = Session::get('checador_temporary_access_cancelable');
                if (is_array($cancelable)
                    && (int) ($cancelable['user_id'] ?? 0) === (int) ($currentUser->id ?? 0)
                    && (int) ($cancelable['workplace_id'] ?? 0) === $requestedWorkplace
                    && is_string($cancelable['request_uuid'] ?? null)
                    && (int) ($cancelable['expires_at'] ?? 0) > time()
                    && $temporaryAccessPanel['can_edit']) {
                    $temporaryAccessPanel['cancelable_uuid'] = strtolower($cancelable['request_uuid']);
                } elseif (is_array($cancelable) && (int) ($cancelable['expires_at'] ?? 0) <= time()) {
                    Session::remove('checador_temporary_access_cancelable');
                }
            }
        }

        $payrollComparisonAvailable = !$demoMode
            && (new ChecadorPayrollComparisonReadService())->authorization($requestedWorkplace)['allowed'];
        // The weekly route has a separate read capability from schedule
        // editing. Resolve it here so the dashboard never advertises a link
        // that the current user's existing Biométricos ACL will reject.
        $canReadScheduling = $requestedWorkplace !== null
            && (ChecadorAccessService::authorizeScheduling($requestedWorkplace, 'leer')['allowed'] ?? false) === true;
        $departmentLocalityIds = array_map(
            static fn(array $item): int => (int) ($item['id'] ?? 0),
            $access['department_workplaces'] ?? []
        );
        $selectedWorkplaceKind = $requestedWorkplace !== null && in_array($requestedWorkplace, $departmentLocalityIds, true)
            ? 'Departamento'
            : 'Estación';
        $positionId = (int) ($currentUser->id_puesto ?? 0);
        $authorizedProfileLabel = match ($positionId) {
            13 => 'Dirección de Operaciones',
            6 => 'Encargado de estación',
            default => 'Perfil autorizado',
        };
        $selectedWorkplaceName = '';
        foreach ($workplaces as $workplaceOption) {
            if ((int) ($workplaceOption['id'] ?? 0) === (int) ($requestedWorkplace ?? 0)) {
                $selectedWorkplaceName = (string) ($workplaceOption['nombre'] ?? '');
                break;
            }
        }
        $workspaceWorkerMap = static function (array $items) use ($workspace, $requestedWorker): array {
            if ($workspace === null || $requestedWorker === null) {
                return $items;
            }
            return array_intersect_key($items, [$requestedWorker => true]);
        };
        $workspaceTemporaryAccessPanel = $temporaryAccessPanel;
        if ($workspace === 'temporary-access' && $requestedWorker !== null) {
            $workspaceTemporaryAccessPanel['requests'] = array_values(array_filter(
                $workspaceTemporaryAccessPanel['requests'] ?? [],
                static fn(array $request): bool => (int) ($request['id_personal_resuelto'] ?? 0) === $requestedWorker
            ));
        }

        $viewByWorkspace = [
            'daily-attendance' => 'daily-attendance',
            'journeys' => 'workspace-journeys',
            'incidences' => 'workspace-incidences',
            'adjustments' => 'workspace-adjustments',
            'temporary-access' => 'workspace-temporary-access',
        ];
        $view = $workspace === null
            ? ($scheduleHistoryMode ? 'schedule-history' : ($scheduleWeekMode ? 'schedule-week' : 'daily-attendance'))
            : ($viewByWorkspace[$workspace] ?? 'index');
        $workspaceContext = [];
        foreach ([
            'workplace_id' => $requestedWorkplace,
            'date' => $date,
            'worker_id' => $requestedWorker,
            'snapshot_ref' => $snapshotRef,
        ] as $key => $value) {
            if ($value !== null && $value !== '') {
                $workspaceContext[$key] = $value;
            }
        }
        View::render(
            'departamento-operativo/2-recursos-humanos/checador/' . $view,
            [
                'title' => $scheduleHistoryMode ? 'Vigencias de horarios' : ($workspace === null ? 'Checador' : ($workspaceTitles[$workspace] ?? 'Checador')),
                'workspace' => $workspace,
                'workspaceContext' => $workspaceContext,
                'dashboardHref' => '/departamento-operativo/recursos-humanos/checador',
                'selectedWorkplaceName' => $selectedWorkplaceName,
                'demoMode' => $demoMode,
                'realApiPostOperationsEnabled' => $realApiPostOperationsEnabled,
                'demoScenario' => $demoScenario,
                'workplaces' => $workplaces,
                'selectedWorkplaceId' => $requestedWorkplace,
                'selectedDate' => $date,
                'selectedWorkplaceKind' => $selectedWorkplaceKind,
                'authorizedProfileLabel' => $authorizedProfileLabel,
                'systemsAdministrativeReadOnly' => $systemsAdministrativeReadOnly,
                'canReadScheduling' => $canReadScheduling,
                'defaultReportPeriod' => ((int) ($currentUser->id_puesto ?? 0) === 13) ? 'month' : 'today',
                'defaultReportYear' => (int) gmdate('Y'),
                'defaultReportMonth' => (int) gmdate('n'),
                'selectedWorkerId' => $requestedWorker,
                'workerSelectOptions' => $workerSelectOptions,
                'snapshotRef' => $snapshotRef,
                'demoWorkerFilterNoMatches' => $demoWorkerFilterNoMatches,
                'timezone' => $timezone,
                'events' => $events,
                'attendanceRows' => array_values($attendanceRows),
                'observedOnlyEvents' => $observedOnlyEvents,
                'm01SqlReadSuccessful' => $m01SqlReadSuccessful,
                'attendanceCoverage' => $attendanceCoverage,
                'attendanceRoster' => $attendanceRoster,
                'attendanceRosterFallbackAllowed' => $attendanceRosterFallbackAllowed,
                'pagination' => $pagination,
                'paginationLinks' => $paginationLinks,
                'snapshotMeta' => $snapshotMeta === null ? null : [
                    'status' => (string) ($snapshotMeta['status'] ?? 'READY'),
                    'total_records' => (int) ($snapshotMeta['total_records'] ?? 0),
                    'completeness_status' => (string) ($snapshotMeta['completeness_status'] ?? 'LEVEL_1_COMPLETE_ONLY'),
                ],
                'level2Meta' => $level2Meta === null ? null : [
                    'window_level2_status' => (string) ($level2Meta['window_level2_status'] ?? 'UNKNOWN'),
                    'delivery_completeness' => (string) ($level2Meta['delivery_completeness'] ?? 'UNKNOWN'),
                    'operational_coverage' => (string) ($level2Meta['operational_coverage'] ?? 'UNKNOWN'),
                    'time_window_attribution' => (string) ($level2Meta['time_window_attribution'] ?? 'UNKNOWN'),
                    'has_zero_governed_events' => (bool) ($level2Meta['has_zero_governed_events'] ?? false),
                    'governed_event_count' => (int) ($level2Meta['governed_event_count'] ?? 0),
                ],
                'effectiveSchedules' => $effectiveSchedules,
                'effectiveScheduleErrors' => $effectiveScheduleErrors,
                'journeys' => $workspaceWorkerMap($journeys),
                'journeyErrors' => $workspaceWorkerMap($journeyErrors),
                'administrativeIncidences' => $workspaceWorkerMap($administrativeIncidences),
                'administrativeErrors' => $workspaceWorkerMap($administrativeErrors),
                'administrativeEvaluations' => $workspaceWorkerMap($administrativeEvaluations),
                'administrativeEvaluationErrors' => $workspaceWorkerMap($administrativeEvaluationErrors),
                'lifecyclePermissions' => $lifecyclePermissions,
                'lifecycleKeys' => $lifecycleKeys,
                'lifecycleFeedback' => $lifecycleFeedback,
                'incidenceCreateAllowed' => $incidenceCreateAllowed,
                'incidenceCreateKeys' => $incidenceCreateKeys,
                'incidenceCreateFeedback' => $incidenceCreateFeedback,
                'evaluationPermissions' => $evaluationPermissions,
                'evaluationKeys' => $evaluationKeys,
                'evaluationFeedback' => $evaluationFeedback,
                'temporaryAccessPanel' => $workspaceTemporaryAccessPanel,
                'temporaryAccessHistory' => $temporaryAccessHistory,
                'temporaryDirectCandidates' => $temporaryDirectCandidates,
                'temporaryBiometricAlerts' => $temporaryBiometricAlerts,
                'temporaryV11CanWrite' => $canViewTemporaryPin && $temporaryAccessWriterMode === 'API',
                'temporaryDirectSqlCanWrite' => $canViewTemporaryPin && $temporaryAccessWriterMode === 'PORTAL3',
                'temporaryAccessHistoryFilters' => $temporaryAccessHistoryFilters,
                'administrativePinPanel' => $administrativePinPanel,
                'administrativePinFeedback' => $administrativePinFeedback,
                'temporaryAccessPostOperationsEnabled' => ChecadorDailyReadService::temporaryAccessApiPostOperationsEnabled(),
                'temporaryAccessFeedback' => $temporaryAccessFeedback,
                'canViewTemporaryPin' => $workspace === null
                    ? !empty($temporaryAccessPanel['can_edit'])
                    : $canViewTemporaryPin,
                'state' => $state,
                'stateMessage' => $stateMessage,
                'payrollComparisonAvailable' => $payrollComparisonAvailable,
                'links' => in_array($workspace, ['daily-attendance', 'journeys'], true)
                    ? [
                        '/assets/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css',
                        '/assets/libs/select2/dist/css/select2.min.css',
                        '/assets/css/select2-modal.css',
                    ]
                    : ($workspace === 'temporary-access'
                        ? [
                            '/assets/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css',
                            '/assets/libs/select2/dist/css/select2.min.css',
                            '/assets/css/select2-modal.css',
                        ]
                        : []),
                'scripts' => [
                    ...($workspace === 'temporary-access' ? [
                        '/assets/js/vendor.min.js',
                        '/assets/libs/datatables.net/js/jquery.dataTables.min.js',
                        '/assets/libs/select2/dist/js/select2.full.min.js',
                        '/assets/libs/select2/dist/js/i18n/es.js',
                        '/assets/js/departamento-operativo/2-recursos-humanos/checador.temporary-access.init.js?v=20261203-11',
                    ] : []),
                    ...(in_array($workspace, ['daily-attendance', 'journeys'], true) ? [
                        '/assets/js/vendor.min.js',
                        '/assets/libs/select2/dist/js/select2.full.min.js',
                        '/assets/libs/select2/dist/js/i18n/es.js',
                        '/assets/libs/datatables.net/js/jquery.dataTables.min.js',
                        ...($workspace === 'daily-attendance'
                            ? ['/assets/js/departamento-operativo/2-recursos-humanos/checador.attendance.datatable.init.js?v=20261201-9']
                            : ['/assets/js/departamento-operativo/2-recursos-humanos/checador.journeys.datatable.init.js?v=20261201-9']),
                    ] : []),
                    '/assets/js/core/module-station-selector.js',
                    '/assets/js/departamento-operativo/2-recursos-humanos/checador.module-station.init.js?v=20261116-1',
                    ...(($workspace === null || $workspace === 'daily-attendance') ? ['/assets/js/departamento-operativo/2-recursos-humanos/checador.filters.init.js?v=20261202-weekly-1'] : []),
                ],
                'help' => false,
                'moduleStationKey' => ChecadorAccessService::MODULE_KEY,
            ],
            'departamento-operativo'
        );
    }

    /** Centralized, read-only configuration view for Checador. */
    public function configuration(): void
    {
        $this->normalizeLegacyWorkplaceUrl();
        $navigation = $this->readOnlyNavigation(['audit_page']);
        $query = $navigation['filters'];
        $navigationStateRestored = $navigation['restored'];
        if (Request::method() === 'GET' && !$navigationStateRestored && $query !== []) {
            $page = self::positiveInteger($query['audit_page'] ?? null);
            Session::set('checador_configuration_navigation', $page !== null && $page > 1 ? ['audit_page' => $page] : []);
            self::redirect('/departamento-operativo/recursos-humanos/checador/configuracion');
        }
        if (Request::method() === 'GET' && !$navigationStateRestored) {
            $legacy = Session::get('checador_configuration_navigation');
            if (is_array($legacy)) {
                Session::remove('checador_configuration_navigation');
                $token = $this->storeChecadorNavigationState(Request::uri(), $legacy);
                self::redirect(Request::uri() . '?nav_state=' . rawurlencode($token));
            }
        }
        $authenticated = Auth::user();
        $systemsPath = $authenticated instanceof \App\Models\Usuario
            && (int) ($authenticated->id_puesto ?? 0) === ChecadorAccessService::SYSTEMS_PUESTO_ID;
        $access = $systemsPath
            ? ChecadorAccessService::authorizeSystemsAdministrativeRead()
            : ChecadorAccessService::authorize();
        if (empty($access['allowed'])) {
            self::renderAccessDenied((string) ($access['reason'] ?? 'authorization_lookup_failed'), null);
            return;
        }

        $workplaces = $access['workplaces'] ?? [];
        $hasExplicitWorkplace = array_key_exists('workplace_id', $query);
        $rawWorkplace = $query['workplace_id'] ?? null;
        $workplaceId = self::positiveInteger($rawWorkplace);
        if ($hasExplicitWorkplace && $rawWorkplace !== '' && $workplaceId === null) {
            self::renderAccessDenied('invalid_station_selection', null);
            return;
        }

        if ($workplaceId !== null) {
            $workplaceAccess = $systemsPath
                ? ChecadorAccessService::authorizeSystemsAdministrativeRead($workplaceId)
                : ChecadorAccessService::authorize($workplaceId);
            if (empty($workplaceAccess['allowed'])
                || !ModuleStationService::setChecadorWorkplaceContext($workplaceId)) {
                self::renderAccessDenied('requested_station_out_of_scope', $workplaceId);
                return;
            }
        } elseif ($hasExplicitWorkplace) {
            ModuleStationService::setContext(ChecadorAccessService::MODULE_KEY, null, null);
        } else {
            $context = ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY);
            $contextId = self::positiveInteger($context['id_depto'] ?? $context['id_estacion'] ?? null);
            if ($contextId !== null && in_array($contextId, array_map('intval', array_column($workplaces, 'id')), true)) {
                $workplaceId = $contextId;
            } elseif (!$hasExplicitWorkplace && $workplaces !== []) {
                $workplaceId = (int) $workplaces[0]['id'];
                ModuleStationService::setChecadorWorkplaceContext($workplaceId);
            }
        }

        $user = Auth::user();
        $demoMode = ChecadorDailyReadService::demoModeEnabled();
        $administrativePinPanel = [
            'ok' => false, 'state' => $demoMode ? 'not_read_in_demo' : 'unavailable',
            'devices' => [], 'history' => [], 'can_issue' => false, 'can_revoke' => false,
            'error' => $demoMode ? 'not_read_in_demo' : 'not_loaded',
        ];
        $administrativePinFeedback = null;
        if (!$demoMode && $workplaceId !== null && $user !== null) {
            $administrativePinPanel = (new ChecadorAdministrativePinSqlService())
                ->readForWorkplace($user, $workplaceId);
        }
        $workerRaw = $query['worker_id'] ?? null;
        $workerId = self::positiveInteger($workerRaw);
        $historyInputInvalid = $workerRaw !== null && $workerRaw !== '' && $workerId === null;
        $date = isset($query['date']) && is_string($query['date']) ? trim($query['date']) : '';
        if ($date !== '' && !self::isCivilDate($date)) {
            $historyInputInvalid = true;
            $date = '';
        }
        $auditPage = self::positiveInteger($query['audit_page'] ?? null) ?? 1;

        $configuration = null;
        if ($workplaceId !== null && $user !== null && !$historyInputInvalid) {
            try {
                $configuration = (new ChecadorConfigurationReadService())->read(
                    $user,
                    $workplaceId,
                    $demoMode,
                    $workerId,
                    $date,
                    $auditPage
                );
            } catch (\Throwable) {
                $configuration = ['status' => 'unavailable'];
            }
        }

        // Show both the policy effective today and its next scheduled version.
        // Historical NULL rule JSON is valid persisted data, not a SQL error.
        $persistedIncidencePolicy = ['status' => 'permission_denied', 'policy' => null];
        if (!$demoMode && $workplaceId !== null
            && !empty($configuration['permissions']['policy_read'])) {
            $policyRead = $systemsPath
                ? ['ok' => ($configuration['policy']['status'] ?? '') === 'ready', 'data' => $configuration['policy']['data'] ?? null]
                : (new \App\Services\ChecadorAttendancePolicyStoreService())->readCurrent($workplaceId);
            $persistedPolicy = $policyRead['data']['policy'] ?? null;
            $nextPersistedPolicy = $policyRead['data']['next_scheduled_policy'] ?? null;
            $latestPersistedPolicy = $policyRead['data']['latest_scheduled_policy'] ?? null;
            $hasPersistedPolicy = is_array($persistedPolicy) || is_array($nextPersistedPolicy) || is_array($latestPersistedPolicy);
            $persistedIncidencePolicy = [
                'status' => ($policyRead['ok'] ?? false) !== true
                    ? 'unavailable' : ($hasPersistedPolicy ? 'ready' : 'not_configured'),
                'policy' => is_array($persistedPolicy) ? $persistedPolicy : null,
                'next_policy' => is_array($nextPersistedPolicy) ? $nextPersistedPolicy : null,
                'latest_policy' => is_array($latestPersistedPolicy) ? $latestPersistedPolicy : null,
            ];
        }

        $deviceLink = is_array($configuration['device_link'] ?? null)
            ? $configuration['device_link']
            : ['ok' => false, 'status' => $demoMode ? 'not_read_in_demo' : 'unavailable', 'items' => [], 'can_link' => false, 'can_manage' => false];

        $workplaceName = '';
        foreach ($workplaces as $option) {
            if ((int) ($option['id'] ?? 0) === (int) ($workplaceId ?? 0)) {
                $workplaceName = (string) ($option['nombre'] ?? '');
                break;
            }
        }

        $temporaryAccessAvailable = $workplaceId !== null
            && (ChecadorAccessService::authorizeTemporaryAccess($workplaceId, 'leer')['allowed'] ?? false) === true;
        $canReadScheduleHistory = $workplaceId !== null && (
            (ChecadorAccessService::authorizeScheduling($workplaceId, 'leer')['allowed'] ?? false) === true
            || (ChecadorAccessService::authorizeShiftTemplateCatalogRead($workplaceId)['allowed'] ?? false) === true
        );
        $responsibilityAccess = $systemsPath
            ? ['allowed' => false]
            : ChecadorResponsibilityController::evaluateAccess($workplaceId);
        $canReadResponsibilities = !empty($responsibilityAccess['allowed']);
        $canConfigureResponsibilities = $canReadResponsibilities && $user !== null
            && !empty((new \App\Services\ChecadorResponsibilityUiService())
                ->evaluateConfigureCapability($user)['can_configure']);
        $canConfigurePeriods = !empty(
            \App\Services\ChecadorPayrollPeriodConfigurationService::authorizeConfiguration($workplaceId, 'leer')['allowed']
        );
        $capabilityGrantAccess = $user !== null
            ? (new ChecadorPermissionGrantAdminService())->actorAccess(
                (int) $user->id,
                $systemsPath
                    ? ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS
                    : ChecadorPermissionGrantAdminService::CONTEXT_OPERATIONAL
            )
            : ['can_read' => false, 'can_write' => false];
        $canEditIncidenceAuthorizationRules = !$systemsPath && $workplaceId !== null
            && (ChecadorAccessService::authorizeIncidenceAuthorizationRules($workplaceId)['allowed'] ?? false) === true;
        $attendancePolicySchemaStatus = $demoMode
            ? ['status' => 'not_read_in_demo', 'missing_columns' => [], 'pending_migrations' => []]
            : \App\Services\ChecadorAttendancePolicyStoreService::schemaStatus();
        $attendancePolicyWriterGateEnabled = \App\Services\ChecadorAttendancePolicyStoreService::writesEnabled();
        $canInitializeAttendancePolicy = !$demoMode && !empty($configuration['permissions']['policy_initialize'])
            && ($persistedIncidencePolicy['status'] ?? '') === 'not_configured'
            && ($attendancePolicySchemaStatus['status'] ?? '') === 'ready'
            && $attendancePolicyWriterGateEnabled
            && ChecadorAttendancePolicyStoreService::initializationAuditReady();
        $canEditPolicyBase = !empty($configuration['permissions']['policy_edit']);
        $policyReadStatus = (string) ($configuration['policy']['status'] ?? '');
        $policyIsStation = ($configuration['workplace_kind'] ?? '') !== 'department';
        $attendancePolicyEditState = match (true) {
            $demoMode => 'demo_mode',
            !$policyIsStation && $policyReadStatus === 'not_applicable' => 'not_applicable',
            !$canEditPolicyBase => 'permission_denied',
            $policyReadStatus !== 'ready' => 'configuration_unavailable',
            ($attendancePolicySchemaStatus['status'] ?? '') === 'schema_pending' => 'schema_pending',
            ($attendancePolicySchemaStatus['status'] ?? '') !== 'ready' => 'schema_unavailable',
            !$attendancePolicyWriterGateEnabled => 'writer_cut_closed',
            default => 'available',
        };

        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('Dirección de Operaciones', '/departamento-operativo');
        Breadcrumb::add('Recursos Humanos', '/departamento-operativo/recursos-humanos');
        Breadcrumb::add('Checador', '/departamento-operativo/recursos-humanos/checador');
        Breadcrumb::add('Configuración', '');

        View::render(
            'departamento-operativo/2-recursos-humanos/checador/configuration',
            [
                'title' => 'Configuración de Checador',
                'workplaces' => $workplaces,
                'selectedWorkplaceId' => $workplaceId,
                'selectedWorkplaceName' => $workplaceName,
                'configuration' => $configuration,
                'persistedIncidencePolicy' => $persistedIncidencePolicy,
                'canEditIncidenceAuthorizationRules' => $canEditIncidenceAuthorizationRules,
                'canInitializeAttendancePolicy' => $canInitializeAttendancePolicy,
                'deviceLink' => $deviceLink,
                'administrativePinPanel' => $administrativePinPanel,
                'administrativePinFeedback' => $administrativePinFeedback,
                'demoMode' => $demoMode,
                'configurationFeedback' => Session::pull('checador_configuration_feedback', null),
                'attendancePolicyWritesEnabled' => $attendancePolicyEditState === 'available',
                'attendancePolicyEditState' => $attendancePolicyEditState,
                'attendancePolicySchemaStatus' => $attendancePolicySchemaStatus,
                'attendancePolicyWriterGateEnabled' => $attendancePolicyWriterGateEnabled,
                'm11ConfigurationWritesEnabled' => !$demoMode && (
                    !empty($configuration['permissions']['positions_edit'])
                    || !empty($configuration['permissions']['reader_profile_edit'])
                ),
                'workerId' => $workerId,
                'date' => $date,
                'historyInputInvalid' => $historyInputInvalid,
                'temporaryAccessAvailable' => $temporaryAccessAvailable,
                'canReadScheduleHistory' => $canReadScheduleHistory,
                'canReadResponsibilities' => $canReadResponsibilities,
                'canConfigureResponsibilities' => $canConfigureResponsibilities,
                'canConfigurePeriods' => $canConfigurePeriods,
                'capabilityGrantAccess' => $capabilityGrantAccess,
                'systemsTechnicalMode' => $systemsPath,
                'capabilityGrantHref' => $systemsPath
                    ? '/configuracion/checador/permisos-capacidades'
                    : '/departamento-operativo/recursos-humanos/checador/configuracion/permisos-capacidades',
                'canReadAdministrativePin' => !empty($administrativePinPanel['ok']),
                'links' => [
                    '/assets/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css',
                ],
                'scripts' => [
                    '/assets/js/vendor.min.js',
                    '/assets/libs/datatables.net/js/jquery.dataTables.min.js',
                    '/assets/js/core/module-station-selector.js',
                    '/assets/js/departamento-operativo/2-recursos-humanos/checador.attendance-policy.init.js?v=20261230-1',
                    '/assets/js/departamento-operativo/2-recursos-humanos/checador.m11-positions.init.js?v=20261201-9',
                    '/assets/js/departamento-operativo/2-recursos-humanos/checador.m11-reader-profile.init.js?v=20261103-2',
                    '/assets/js/departamento-operativo/2-recursos-humanos/checador.m11-device-link.init.js?v=20261124-2',
                    '/assets/js/departamento-operativo/2-recursos-humanos/checador.configuration.datatable.init.js?v=20261229-1',
                ],
                'moduleStationKey' => ChecadorAccessService::MODULE_KEY,
                'help' => false,
            ],
            'departamento-operativo'
        );
    }

    private function operationalCapabilityContext(): string
    {
        return (int) (Auth::user()?->id_puesto ?? 0) === ChecadorAccessService::SYSTEMS_PUESTO_ID
            ? ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS
            : ChecadorPermissionGrantAdminService::CONTEXT_OPERATIONAL;
    }

    public function capabilityGrantIndex(): void
    {
        $this->renderCapabilityGrantAdmin(null, null, $this->operationalCapabilityContext());
    }

    public function capabilityGrantPosition(string $positionId): void
    {
        $this->renderCapabilityGrantAdmin('POSITION', $positionId, $this->operationalCapabilityContext());
    }

    public function capabilityGrantUser(string $userId): void
    {
        $this->renderCapabilityGrantAdmin('USER', $userId, $this->operationalCapabilityContext());
    }

    public function systemsCapabilityGrantIndex(): void
    {
        $this->renderCapabilityGrantAdmin(null, null, ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS);
    }

    public function systemsCapabilityGrantPosition(string $positionId): void
    {
        $this->renderCapabilityGrantAdmin('POSITION', $positionId, ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS);
    }

    public function systemsCapabilityGrantUser(string $userId): void
    {
        $this->renderCapabilityGrantAdmin('USER', $userId, ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS);
    }

    private function renderCapabilityGrantAdmin(
        ?string $principalType,
        ?string $rawPrincipalId,
        string $authorizationContext = ChecadorPermissionGrantAdminService::CONTEXT_OPERATIONAL
    ): void
    {
        $actor = Auth::user();
        if (!$actor || !Auth::check()) {
            self::redirect('/login');
        }
        $service = new ChecadorPermissionGrantAdminService();
        $actorAccess = $service->actorAccess((int) $actor->id, $authorizationContext);
        if (empty($actorAccess['can_read'])) {
            self::renderAccessDenied((string) ($actorAccess['reason'] ?? 'permission_denied'), null);
            return;
        }

        $principalId = null;
        $panel = null;
        if ($principalType !== null) {
            $principalId = self::positiveInteger($rawPrincipalId);
            if ($principalId === null) {
                http_response_code(404);
                self::renderAccessDenied('invalid_capability_target', null);
                return;
            }
            $panel = $principalType === 'POSITION'
                ? $service->positionPanel((int) $actor->id, $principalId, $authorizationContext)
                : $service->userPanel((int) $actor->id, $principalId, $authorizationContext);
            if (empty($panel['visible'])) {
                self::renderAccessDenied('capability_target_denied', null);
                return;
            }
        }

        $directory = $service->targetDirectory((int) $actor->id, $authorizationContext);
        $directory['history'] = $service->auditHistory((int) $actor->id, null, null, $authorizationContext);
        $systemsSurface = $authorizationContext === ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS;
        // Operational capability grants remain global; their locality context
        // is informational only. The Systems surface has no station selector.
        $stationContext = $systemsSurface ? [] : ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY);
        $capabilityBaseUrl = $systemsSurface
            ? '/configuracion/checador/permisos-capacidades'
            : '/departamento-operativo/recursos-humanos/checador/configuracion/permisos-capacidades';
        $capabilityReturnUrl = $systemsSurface
            ? '/configuracion'
            : '/departamento-operativo/recursos-humanos/checador/configuracion';
        $feedback = Session::pull('checador_capability_admin_feedback', null);
        if (!is_array($feedback)
            || (int) ($feedback['actor_id'] ?? 0) !== (int) $actor->id
            || ($feedback['principal_type'] ?? null) !== $principalType
            || (int) ($feedback['principal_id'] ?? 0) !== (int) ($principalId ?? 0)) {
            $feedback = null;
        }

        Breadcrumb::add('Home', '/home');
        if ($systemsSurface) {
            Breadcrumb::add('Configuración', '/configuracion');
            Breadcrumb::add('Checador', '');
        } else {
            Breadcrumb::add('Dirección de Operaciones', '/departamento-operativo');
            Breadcrumb::add('Recursos Humanos', '/departamento-operativo/recursos-humanos');
            Breadcrumb::add('Checador', '/departamento-operativo/recursos-humanos/checador');
            Breadcrumb::add('Configuración', '/departamento-operativo/recursos-humanos/checador/configuracion');
        }
        if ($principalType !== null && $principalId !== null) {
            Breadcrumb::add('Permisos y capacidades', $capabilityBaseUrl);
            Breadcrumb::add($principalType === 'POSITION' ? 'Detalle por puesto' : 'Detalle por usuario', '');
        } else {
            Breadcrumb::add('Permisos y capacidades', '');
        }

        View::render(
            'departamento-operativo/2-recursos-humanos/checador/configuration-capabilities',
            [
                'title' => 'Permisos y capacidades del Checador',
                'actorAccess' => $actorAccess,
                'directory' => $directory,
                'principalType' => $principalType,
                'principalId' => $principalId,
                'capabilitiesPanel' => $panel,
                'capabilityBaseUrl' => $capabilityBaseUrl,
                'capabilityActionBase' => $capabilityBaseUrl,
                'capabilityReturnUrl' => $capabilityReturnUrl,
                'capabilitiesAdminSurface' => $systemsSurface ? 'SYSTEMS' : 'OPERATIONAL',
                'selectedWorkplaceId' => $stationContext['id_depto'] ?? $stationContext['id_estacion'] ?? null,
                'selectedWorkplaceName' => (string) ($stationContext['nombre'] ?? ''),
                'moduleStationKey' => $systemsSurface ? null : ChecadorAccessService::MODULE_KEY,
                'links' => [
                    '/assets/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css',
                ],
                'scripts' => array_values(array_filter([
                    '/assets/js/vendor.min.js',
                    '/assets/libs/datatables.net/js/jquery.dataTables.min.js',
                    '/assets/js/departamento-operativo/2-recursos-humanos/checador.capabilities.datatable.init.js?v=20261217-1',
                    $systemsSurface ? null : asset('js/core/module-station-selector.js'),
                ])),
                'capabilitiesCsrfToken' => CsrfToken::token(),
                'capabilitiesFeedback' => $feedback,
                'help' => false,
            ],
            $systemsSurface ? 'configuracion' : 'departamento-operativo'
        );
    }

    public function updatePositionCapabilityGrant(string $positionId): void
    {
        $this->updateCapabilityGrant('POSITION', $positionId, $this->operationalCapabilityContext());
    }

    public function updateUserCapabilityGrant(string $userId): void
    {
        $this->updateCapabilityGrant('USER', $userId, $this->operationalCapabilityContext());
    }

    public function updateSystemsPositionCapabilityGrant(string $positionId): void
    {
        $this->updateCapabilityGrant(
            'POSITION', $positionId,
            ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS,
            '/configuracion/checador/permisos-capacidades'
        );
    }

    public function updateSystemsUserCapabilityGrant(string $userId): void
    {
        $this->updateCapabilityGrant(
            'USER', $userId,
            ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS,
            '/configuracion/checador/permisos-capacidades'
        );
    }

    private function updateCapabilityGrant(
        string $principalType,
        string $rawPrincipalId,
        string $authorizationContext = ChecadorPermissionGrantAdminService::CONTEXT_OPERATIONAL,
        string $returnBase = '/departamento-operativo/recursos-humanos/checador/configuracion/permisos-capacidades'
    ): void
    {
        $actor = Auth::user();
        $principalId = self::positiveInteger($rawPrincipalId);
        if (!$actor || !Auth::check()) self::redirect('/login');
        if ($principalId === null || !CsrfToken::validate((string) ($_POST['_csrf_token'] ?? ''))) {
            http_response_code($principalId === null ? 404 : 403);
            self::renderAccessDenied('invalid_capability_request', null);
            return;
        }

        $permissionKey = (string) ($_POST['permission_key'] ?? '');
        // Normalize the posted dates. The service validates the window against
        // the target position's capability contract, also used by the modal.
        $rawMode = $_POST['validity_mode'] ?? '';
        $rawFrom = $_POST['valid_from_local'] ?? '';
        $rawUntil = $_POST['valid_until_local'] ?? '';
        $validityMode = is_string($rawMode) ? $rawMode : '';
        $validFromUtc = is_string($rawFrom) ? self::grantLocalDateTimeToUtc($rawFrom) : null;
        $validUntilUtc = is_string($rawUntil) ? self::grantLocalDateTimeToUtc(trim($rawUntil)) : null;
        if ((!is_string($rawUntil) || trim($rawUntil) !== '') && $validUntilUtc === null) {
            // Keep a malformed end from becoming a valid open-ended window.
            $validFromUtc = null;
        }

        $result = (new ChecadorPermissionGrantAdminService())->update(
            (int) $actor->id,
            $principalType,
            $principalId,
            $permissionKey,
            (string) ($_POST['decision'] ?? ''),
            (string) ($_POST['reason'] ?? ''),
            (string) ($_POST['expected_state'] ?? ''),
            $validFromUtc,
            $validUntilUtc,
            $validityMode,
            $authorizationContext,
            self::positiveInteger($_POST['technical_workplace_id'] ?? null)
        );
        Session::set('checador_capability_admin_feedback', [
            'actor_id' => (int) $actor->id,
            'principal_type' => $principalType,
            'principal_id' => $principalId,
            'code' => $result['code'],
            'ok' => $result['ok'],
        ]);
        $segment = $principalType === 'POSITION' ? 'puestos' : 'usuarios';
        self::redirect($returnBase . '/' . $segment . '/' . $principalId);
    }

    /** Convert an institutional local datetime to UTC, rejecting gaps and folds. */
    public static function grantLocalDateTimeToUtc(string $value): ?string
    {
        if (!preg_match('/\\A(\\d{4})-(\\d{2})-(\\d{2})T(\\d{2}):(\\d{2})\\z/D', $value, $m)) return null;
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[4] > 23 || (int) $m[5] > 59) return null;
        $timezone = new \DateTimeZone(\App\Services\ChecadorResponsibilityUiService::DEFAULT_TIMEZONE);
        $localText = sprintf('%04d-%02d-%02d %02d:%02d:00', ...array_map('intval', array_slice($m, 1)));
        $naive = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $localText, new \DateTimeZone('UTC'));
        if ($naive === false) return null;
        $wall = $naive->getTimestamp();
        $transitions = $timezone->getTransitions($wall - 172800, $wall + 172800);
        if (!is_array($transitions)) return null;
        $offsets = array_unique(array_map(static fn(array $t): int => (int) $t['offset'], $transitions));
        $candidates = [];
        foreach ($offsets as $offset) {
            $candidate = (new \DateTimeImmutable('@' . ($wall - $offset)))->setTimezone(new \DateTimeZone('UTC'));
            if ($candidate->setTimezone($timezone)->format('Y-m-d H:i:s') === $localText) $candidates[] = $candidate;
        }
        if (count($candidates) !== 1) return null;
        return $candidates[0]->format('Y-m-d\\TH:i:s\\Z');
    }

    /** Issue a one-time Windows Reader link token through Portal3 SQL only. */
    public function generateReaderLinkToken(): void
    {
        $this->handleM11DeviceLinkWrite('generate');
    }

    /** Revoke the complete device link, credentials, pending tokens and biometric permission. */
    public function revokeReaderDevice(): void
    {
        $this->handleM11DeviceLinkWrite('revoke');
    }

    public function revokeReaderPendingTokens(): void
    {
        $this->handleM11DeviceLinkWrite('revoke_token');
    }

    public function revokeReaderBiometricAccess(): void
    {
        $this->handleM11DeviceLinkWrite('revoke_biometric');
    }

    private function handleM11DeviceLinkWrite(string $operation): void
    {
        $input = Request::all();
        $wantsJson = str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');
        $send = static function (array $body, int $status): never {
            JsonResponse::send($body, $status, [
                'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
                'Pragma' => 'no-cache',
                'Vary' => 'Accept',
            ]);
        };
        if (!$wantsJson) $send(['ok' => false, 'message' => 'La solicitud debe enviarse como JSON.'], 406);
        $actor = Auth::user();
        if (!$actor || !Auth::check()) $send(['ok' => false, 'message' => 'La sesión ya no es válida. Inicia sesión nuevamente.'], 401);
        if (!Request::isSecure()) $send(['ok' => false, 'message' => 'La vinculación sólo puede transmitirse mediante una conexión HTTPS.'], 426);
        $csrf = trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $input['_csrf_token'] ?? ''));
        if (!\App\Core\CsrfToken::validate($csrf)) $send(['ok' => false, 'message' => 'Actualiza la página antes de continuar.'], 419);
        $workplaceId = self::positiveInteger($input['workplace_id'] ?? null);
        $deviceId = self::positiveInteger($input['device_id'] ?? null);
        if ($workplaceId === null || $deviceId === null) $send(['ok' => false, 'message' => 'La estación o el dispositivo no son válidos.'], 422);
        if (ChecadorDailyReadService::demoModeEnabled()) $send(['ok' => false, 'message' => 'La vinculación no está disponible en modo demostración.'], 403);

        $service = new \App\Services\ChecadorDeviceLinkSqlService();
        $result = match ($operation) {
            'generate' => $service->issueToken($actor, $workplaceId, $deviceId),
            'revoke_token' => $service->revokePendingTokens($actor, $workplaceId, $deviceId),
            'revoke_biometric' => $service->revokeBiometricAccess($actor, $workplaceId, $deviceId),
            'revoke' => $service->revokeDevice($actor, $workplaceId, $deviceId),
            default => ['ok' => false, 'error' => 'invalid_input'],
        };
        if (!($result['ok'] ?? false)) {
            $error = (string) ($result['error'] ?? 'device_link_write_failed');
            [$status, $message] = match ($error) {
                'permission_denied' => [403, 'No tienes permiso para administrar la vinculación en esta estación.'],
                'station_mapping_unresolved', 'station_not_active' => [409, 'No se pudo confirmar la relación vigente de la estación física.'],
                'device_not_found' => [404, 'El dispositivo no pertenece a la estación seleccionada.'],
                'device_inactive' => [409, 'El dispositivo está inactivo y no puede vincularse.'],
                'multiple_active_biometric_grants' => [409, 'Hay más de un permiso biométrico vigente; debe revisarse antes de continuar.'],
                'biometric_grant_not_yet_valid' => [409, 'Existe un permiso biométrico futuro; no se puede crear otro que se traslape.'],
                'multiple_active_device_credentials' => [409, 'Hay más de una credencial activa; debe revisarse antes de continuar.'],
                'existing_credential_requires_review' => [409, 'Hay una credencial activa sin permiso biométrico vigente. Revísala antes de crear un permiso nuevo.'],
                'invalid_input' => [422, 'La solicitud no es válida.'],
                default => [503, 'No fue posible guardar y confirmar la operación. Inténtalo más tarde.'],
            };
            $send(['ok' => false, 'message' => $message], $status);
        }

        if ($operation === 'generate') {
            $item = $result['item'] ?? [];
            $send([
                'ok' => true,
                'message' => 'Token generado. Cópialo ahora; no volverá a mostrarse.',
                'token' => (string) ($result['token'] ?? ''),
                'device_id' => (int) ($item['device_id'] ?? 0),
                'expires_at_utc' => (string) ($item['expires_at_utc'] ?? ''),
            ], 200);
        }
        $message = match ($operation) {
            'revoke_token' => 'Se revocaron los tokens pendientes.',
            'revoke_biometric' => 'Se revocaron el acceso biométrico y los tokens pendientes.',
            default => 'Se revocaron la vinculación, la credencial, los tokens pendientes y el permiso biométrico del dispositivo.',
        };
        $send(['ok' => true, 'message' => $message], 200);
    }

    /** Save the Dirección-only institutional position catalog under the M11 gate. */
    public function saveConfigurationPosition(): void
    {
        $wantsJson = str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');
        $input = Request::all();
        $workplaceId = self::positiveInteger($input['workplace_id'] ?? null);
        $positionIdProvided = array_key_exists('position_id', $input) && $input['position_id'] !== null;
        $positionId = self::positiveInteger($input['position_id'] ?? null);
        $nameValue = $input['name'] ?? $input['position_name'] ?? null;
        $name = is_string($nameValue) ? trim($nameValue) : '';
        $redirect = self::configurationHref($workplaceId);
        $user = Auth::user();
        $jsonFail = static function (int $status, string $message, array $metadata = []): never {
            JsonResponse::send(array_merge(['ok' => false, 'message' => $message], $metadata), $status, ['Cache-Control' => 'private, no-store', 'Vary' => 'Accept']);
        };
        if (!$user) {
            if ($wantsJson) $jsonFail(401, 'La sesión ya no es válida. Inicia sesión nuevamente.');
            self::configurationFeedback('error', 'La sesión ya no es válida. Inicia sesión nuevamente.', $workplaceId);
            self::redirect($redirect);
        }
        $csrfToken = trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $input['_csrf_token'] ?? ''));
        if (!\App\Core\CsrfToken::validate($csrfToken)) {
            if ($wantsJson) $jsonFail(419, 'Actualiza la página antes de guardar el puesto.');
            self::configurationFeedback('error', 'Actualiza la página antes de guardar el puesto.', $workplaceId);
            self::redirect($redirect);
        }
        if ($workplaceId === null || $name === '' || ($positionIdProvided && $positionId === null)
            || (!$wantsJson && ($input['confirm_position'] ?? '') !== '1')) {
            if ($wantsJson) $jsonFail(422, 'Completa el nombre del puesto y vuelve a intentarlo.');
            self::configurationFeedback('error', 'Completa el nombre y confirma el cambio. No se guardó ningún puesto.', $workplaceId);
            self::redirect($redirect);
        }
        if (ChecadorDailyReadService::demoModeEnabled()) {
            if ($wantsJson) $jsonFail(403, 'La demostración no permite modificar el catálogo operativo.');
            self::configurationFeedback('error', 'La demostración no permite modificar el catálogo operativo.', $workplaceId);
            self::redirect($redirect);
        }
        $saved = (new \App\Services\ChecadorConfigurationWriteService())->savePosition($user, $workplaceId, $positionId, $name);
        if ($wantsJson) {
            if ($saved['ok'] ?? false) JsonResponse::send(['ok' => true, 'item' => $saved['item']], 200, ['Cache-Control' => 'private, no-store', 'Vary' => 'Accept']);
            $error = (string) ($saved['error'] ?? '');
            $status = match ($error) {
                'permission_denied' => 403, 'duplicate_position', 'position_not_found' => 409,
                'invalid_position_name' => 422, default => 500,
            };
            $message = match ($error) {
                'permission_denied' => 'No tienes permiso para administrar el catálogo institucional de puestos.',
                'duplicate_position' => 'Ya existe un puesto activo con ese nombre.',
                'position_not_found' => 'El puesto seleccionado ya no está disponible.',
                'invalid_position_name' => 'El nombre del puesto no es válido.',
                default => 'No fue posible guardar y confirmar el puesto.',
            };
            $jsonFail($status, $message, $error === 'position_write_failed'
                ? ['diagnostic_id' => $saved['diagnostic_id'] ?? null]
                : []);
        }
        if ($saved['ok'] ?? false) {
            self::configurationFeedback('success', 'El puesto se guardó y se confirmó mediante lectura posterior.', $workplaceId);
        } else {
            $message = match ($saved['error'] ?? '') {
                'permission_denied' => 'No tienes permiso para administrar el catálogo institucional de puestos.',
                'duplicate_position' => 'Ya existe un puesto activo con ese nombre.',
                'position_not_found' => 'El puesto seleccionado ya no está disponible.',
                'invalid_position_name' => 'El nombre del puesto no es válido.',
                default => 'No fue posible guardar y confirmar el puesto.',
            };
            self::configurationFeedback('error', $message, $workplaceId);
        }
        self::redirect($redirect);
    }

    /** Update an authorized station's reader profile; credentials are write-only. */
    public function updateConfigurationReaderProfile(): void
    {
        $wantsJson = str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');
        $input = Request::all();
        $workplaceId = self::positiveInteger($input['workplace_id'] ?? null);
        $profileId = self::positiveInteger($input['profile_id'] ?? null);
        $username = is_string($input['username'] ?? null) ? trim($input['username']) : '';
        $newPassword = is_string($input['new_password'] ?? null) ? $input['new_password'] : '';
        $passwordConfirmationValue = $input['new_password_confirmation'] ?? $input['new_password_confirm'] ?? null;
        $passwordConfirmation = is_string($passwordConfirmationValue) ? $passwordConfirmationValue : '';
        $redirect = self::configurationHref($workplaceId);
        $user = Auth::user();
        $jsonFail = static function (int $status, string $message): never {
            JsonResponse::send(['ok' => false, 'message' => $message], $status, ['Cache-Control' => 'private, no-store', 'Vary' => 'Accept']);
        };
        if (!$user) {
            if ($wantsJson) $jsonFail(401, 'La sesión ya no es válida. Inicia sesión nuevamente.');
            self::configurationFeedback('error', 'La sesión ya no es válida. Inicia sesión nuevamente.', $workplaceId);
            self::redirect($redirect);
        }
        if ($wantsJson && !\App\Core\CsrfToken::validate(trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')))) {
            $jsonFail(419, 'Actualiza la página antes de guardar el perfil.');
        }
        if ($workplaceId === null || $profileId === null || $username === ''
            || ($newPassword !== '' && !hash_equals($newPassword, $passwordConfirmation))
            || (!$wantsJson && ($input['confirm_reader_profile'] ?? '') !== '1')) {
            if ($wantsJson) $jsonFail(422, 'Revisa el usuario y los campos de credencial.');
            self::configurationFeedback('error', 'Revisa el usuario, la confirmación y los campos de credencial. No se guardó el perfil.', $workplaceId);
            self::redirect($redirect);
        }
        if (ChecadorDailyReadService::demoModeEnabled()) {
            if ($wantsJson) $jsonFail(403, 'La demostración no permite modificar perfiles operativos.');
            self::configurationFeedback('error', 'La demostración no permite modificar perfiles operativos.', $workplaceId);
            self::redirect($redirect);
        }
        $saved = (new \App\Services\ChecadorConfigurationWriteService())->updateReaderProfile(
            $user, $workplaceId, $profileId, $username, $newPassword
        );
        if ($wantsJson) {
            if ($saved['ok'] ?? false) JsonResponse::send([
                'ok' => true,
                'message' => 'El perfil se guardó y el usuario se confirmó mediante lectura posterior.',
                'profile' => $saved['profile'],
            ], 200, ['Cache-Control' => 'private, no-store', 'Vary' => 'Accept']);
            $error = (string) ($saved['error'] ?? '');
            $status = match ($error) {
                'permission_denied' => 403, 'profile_not_found', 'duplicate_profile_username' => 409,
                'invalid_profile_input' => 422, default => 502,
            };
            $message = match ($error) {
                'permission_denied' => 'No tienes permiso para editar perfiles de lector en este centro.',
                'profile_not_found' => 'El perfil ya no está disponible en el centro seleccionado.',
                'duplicate_profile_username' => 'Ya existe ese usuario para el lector del centro seleccionado.',
                'station_mapping_unresolved' => 'No se pudo confirmar el mapeo único de la estación física.',
                'invalid_profile_input' => 'Los datos del perfil no tienen un formato válido.',
                default => 'No fue posible guardar y confirmar el perfil del lector.',
            };
            $jsonFail($status, $message);
        }
        if ($saved['ok'] ?? false) {
            self::configurationFeedback('success', 'El perfil se guardó y el usuario se confirmó mediante lectura posterior.', $workplaceId);
        } else {
            $message = match ($saved['error'] ?? '') {
                'permission_denied' => 'No tienes permiso para editar perfiles de lector en este centro.',
                'profile_not_found' => 'El perfil ya no está disponible en el centro seleccionado.',
                'duplicate_profile_username' => 'Ya existe ese usuario para el lector del centro seleccionado.',
                'station_mapping_unresolved' => 'No se pudo confirmar el mapeo único de la estación física.',
                'invalid_profile_input' => 'Los datos del perfil no tienen un formato válido.',
                default => 'No fue posible guardar y confirmar el perfil del lector.',
            };
            self::configurationFeedback('error', $message, $workplaceId);
        }
        self::redirect($redirect);
    }

    /** Create, customize, or append a station-local template version through Portal3's SQL boundary. */
    public function saveConfigurationScheduleTemplate(): void
    {
        $input = Request::all();
        if (str_contains(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json')) {
            $this->saveScheduleTemplateJson($input);
        }
        $workplaceId = $this->requestM04TemplateWorkplaceId($input);
        $operation = is_string($input['operation'] ?? null) ? trim($input['operation']) : '';
        $key = is_string($input['template_key'] ?? null) ? trim($input['template_key']) : '';
        $name = is_string($input['template_name'] ?? null) ? trim($input['template_name']) : '';
        $type = is_string($input['template_type'] ?? null) ? strtoupper(trim($input['template_type'])) : '';
        $redirect = '/departamento-operativo/recursos-humanos/checador/horarios-turnos'
            . ($workplaceId !== null ? '?workplace_id=' . $workplaceId : '');
        $user = Auth::user();
        if (!$user) {
            self::scheduleTemplateFeedback('error', 'La sesión ya no es válida. Inicia sesión nuevamente.', $workplaceId);
            self::redirect($redirect);
        }
        $formCsrf = trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $input['_token'] ?? ''));
        if (!\App\Core\CsrfToken::validate($formCsrf)) {
            self::scheduleTemplateFeedback('error', 'Actualiza la página antes de guardar el turno.', $workplaceId);
            self::redirect($redirect);
        }
        if ($workplaceId === null || !in_array($operation, ['create', 'version'], true)
            || ($input['confirm_template'] ?? '') !== '1') {
            self::scheduleTemplateFeedback('error', 'Revisa el centro y confirma la operación solicitada. No se envió la plantilla.', $workplaceId);
            self::redirect($redirect);
        }
        if (ChecadorDailyReadService::demoModeEnabled()) {
            self::scheduleTemplateFeedback('error', 'El modo demostración es de consulta y no permite escribir plantillas operativas.', $workplaceId);
            self::redirect($redirect);
        }
        if (!(ChecadorAccessService::authorizeTemplateAdministration($workplaceId)['allowed'] ?? false)) {
            self::scheduleTemplateFeedback('error', 'No tienes permiso explícito para administrar plantillas de esta estación.', $workplaceId);
            self::redirect($redirect);
        }

        $segmentsInput = is_array($input['segments'] ?? null) ? array_values($input['segments']) : [];
        $segments = [];
        foreach ($segmentsInput as $segment) {
            if (!is_array($segment)) continue;
            $start = is_string($segment['hora_inicio_local'] ?? null) ? trim($segment['hora_inicio_local']) : '';
            $end = is_string($segment['hora_fin_local'] ?? null) ? trim($segment['hora_fin_local']) : '';
            if ($start === '' && $end === '') continue;
            $segments[] = [
                'ordinal' => count($segments) + 1,
                'tipo_segmento' => is_string($segment['tipo_segmento'] ?? null) ? strtoupper(trim($segment['tipo_segmento'])) : 'WORK',
                'hora_inicio_local' => $start,
                'hora_fin_local' => $end,
                'dia_offset_inicio' => isset($segment['dia_offset_inicio']) ? (int) $segment['dia_offset_inicio'] : 0,
                'dia_offset_fin' => isset($segment['dia_offset_fin']) ? (int) $segment['dia_offset_fin'] : 0,
            ];
        }
        if ($type === '' && $segments !== []) $type = self::scheduleSegmentsAreOvernight($segments) ? 'NOCTURNO' : 'REGULAR';
        if ($name === '' || $type === '' || $segments === []) {
            self::scheduleTemplateFeedback('error', 'Indica nombre, tipo y al menos un segmento horario válido.', $workplaceId);
            self::redirect($redirect);
        }
        if ($operation === 'create') {
            $normalizedKey = strtoupper((string) (iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) ?: $name));
            $normalizedKey = trim((string) preg_replace('/[^A-Z0-9]+/', '_', $normalizedKey), '_');
            $key = substr('ST' . $workplaceId . '_' . $normalizedKey . '_' . strtoupper(bin2hex(random_bytes(4))), 0, 64);
        }

        try {
            $result = (new ChecadorShiftTemplateSqlWriteService())->write($user, $workplaceId, [
                'operation' => $operation, 'template_key' => $key, 'expected_version' => $input['expected_version'] ?? null,
                'template_name' => $name, 'template_type' => $type, 'segments' => $segments,
                'idempotency_key' => $input['idempotency_key'] ?? '', 'confirm_action' => $input['confirm_template'] ?? '',
            ]);
        } catch (\Throwable) {
            $result = ['ok' => false, 'error' => 'database_write_failed'];
        }
        self::scheduleTemplateFeedback(($result['ok'] ?? false) ? 'success' : 'error',
            ($result['ok'] ?? false)
                ? 'El horario y sus periodos quedaron guardados y confirmados.'
                : 'No se confirmó el guardado. Actualiza la lista de horarios antes de volver a intentarlo.',
            $workplaceId);
        self::redirect($redirect);
    }

    /** Preserve the original M04 Alpine workflow while using the Portal3 SQL writer only. */
    private function saveScheduleTemplateJson(array $input): never
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        $fail = static function (string $code, string $message, int $status) use ($headers): never {
            JsonResponse::send(['ok' => false, 'code' => $code, 'message' => $message], $status, $headers);
        };
        $user = Auth::user();
        if ($user === null) $fail('unauthenticated', 'La sesión ya no es válida. Inicia sesión nuevamente.', 401);
        $csrf = trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
        if (!\App\Core\CsrfToken::validate($csrf)) $fail('csrf_invalid', 'Actualiza la página antes de guardar el turno.', 419);

        $workplaceId = $this->requestM04TemplateWorkplaceId($input);
        $rawWorkplace = self::positiveInteger($input['workplace_id'] ?? null);
        if ($workplaceId === null || $rawWorkplace !== $workplaceId) {
            $fail('forbidden', 'La estación solicitada no coincide con tu alcance autorizado.', 403);
        }
        if (ChecadorDailyReadService::demoModeEnabled()) $fail('demo_mode', 'La demostración es de consulta.', 403);
        if (!(ChecadorAccessService::authorizeTemplateAdministration($workplaceId)['allowed'] ?? false)) {
            $fail('forbidden', 'No tienes permiso para administrar turnos en esta estación.', 403);
        }
        $operation = is_string($input['operation'] ?? null) ? trim($input['operation']) : '';
        $name = is_string($input['template_name'] ?? null) ? trim($input['template_name']) : '';
        $segments = self::normalizeOriginalScheduleTemplateSegments($input['segments'] ?? null);
        if (!in_array($operation, ['create', 'customize', 'version'], true)
            || $name === '' || mb_strlen($name) > 120 || $segments === []) {
            $fail('invalid_input', 'Revisa el nombre y las horas del turno.', 422);
        }
        if ($operation === 'create' && ($input['confirm_action'] ?? '') !== '1') {
            $fail('confirmation_required', 'Confirma la creación del turno.', 422);
        }

        $idempotencyKey = trim((string) ($input['idempotency_key'] ?? ''));
        if (strlen($idempotencyKey) < 16 || strlen($idempotencyKey) > 128
            || preg_match('/\A[A-Za-z0-9._:-]+\z/D', $idempotencyKey) !== 1) {
            $fail('invalid_input', 'Actualiza la página e intenta nuevamente; no se recibió una clave segura de operación.', 422);
        }
        try {
            $reader = new ChecadorShiftTemplateSqlReadService(null, ChecadorShiftTemplateSqlWriteService::CONNECTION_NAME);
            $catalog = $reader->getShiftTemplates($user, $workplaceId, 1, 200);
            if (!($catalog['ok'] ?? false)) $fail('catalog_unavailable', 'No se pudo comprobar el catálogo SQL autorizado.', 502);
            $items = $catalog['data']['items'] ?? [];
            $templateType = self::scheduleSegmentsAreOvernight($segments) ? 'NOCTURNO' : 'REGULAR';
            $writeInput = [
                'operation' => $operation, 'template_name' => $name, 'template_type' => $templateType,
                'segments' => $segments, 'idempotency_key' => $idempotencyKey,
            ];

            if ($operation === 'create') {
                $normalized = strtoupper((string) (iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) ?: $name));
                $normalized = trim((string) preg_replace('/[^A-Z0-9]+/', '_', $normalized), '_');
                $key = substr('ST' . $workplaceId . '_' . $normalized . '_' . strtoupper(bin2hex(random_bytes(4))), 0, 64);
                foreach ($items as $item) {
                    if (strcasecmp((string) ($item['clave'] ?? ''), $key) === 0
                        || strcasecmp(trim((string) ($item['nombre'] ?? '')), $name) === 0) {
                        $fail('administrative_conflict', 'Ya existe un turno con este nombre. Actualiza el catálogo.', 409);
                    }
                }
                $type = self::scheduleSegmentsAreOvernight($segments) ? 'NOCTURNO' : 'REGULAR';
                $writeInput['confirm_action'] = '1';
            } elseif ($operation === 'customize') {
                if (ChecadorAccessService::isDepartmentLocality($workplaceId)
                    && $workplaceId !== ChecadorAccessService::AUTOLAVADO_LOCALITY_ID) {
                    $fail('forbidden', 'No tienes permiso para personalizar turnos en esta estación.', 403);
                }
                $sourceKey = is_string($input['source_template_key'] ?? null) ? trim($input['source_template_key']) : '';
                $sourceVersion = self::positiveInteger($input['source_template_version'] ?? null);
                $sourceItem = null;
                $globalCatalog = $reader->getShiftTemplates($user, $workplaceId, 1, 200, 'GLOBAL');
                if (!($globalCatalog['ok'] ?? false)) {
                    $globalError = (string) ($globalCatalog['error']['kind'] ?? 'database_unavailable');
                    $fail($globalError === 'permission_denied' ? 'forbidden' : 'catalog_unavailable',
                        'No se pudieron consultar los horarios globales para personalizar. Actualiza la página e inténtalo de nuevo.',
                        $globalError === 'permission_denied' ? 403 : 502);
                }
                $globalItems = $globalCatalog['data']['items'] ?? [];
                foreach ($globalItems as $item) {
                    if ((string) ($item['clave'] ?? '') === $sourceKey
                        && strtoupper((string) ($item['scope'] ?? '')) === 'GLOBAL') {
                        $sourceItem = $item;
                        break;
                    }
                }
                if ($sourceItem === null || $sourceVersion === null || $sourceVersion !== (int) ($sourceItem['version'] ?? 0)) {
                    $fail('source_unavailable', 'El turno global ya no está disponible. Actualiza el catálogo.', 404);
                }
                $source = $this->readAuthorizedTemplateDetail($reader, $globalItems, $user, $workplaceId, $sourceKey, $sourceVersion, 'GLOBAL');
                if (!($source['ok'] ?? false)
                    || strtoupper((string) ($source['data']['scope'] ?? '')) !== 'GLOBAL'
                    || (int) ($source['data']['version'] ?? 0) !== $sourceVersion
                    || (int) ($source['data']['es_activo'] ?? 0) !== 1) {
                    $fail('source_unavailable', 'No se pudo confirmar el turno global de origen.', 404);
                }
                $writeInput['source_template_key'] = $sourceKey;
                $writeInput['source_template_version'] = $sourceVersion;
                $writeInput['template_type'] = (string) $source['data']['tipo_turno'];
            } else {
                $key = is_string($input['template_key'] ?? null) ? trim($input['template_key']) : '';
                $expectedVersion = self::positiveInteger($input['expected_version'] ?? null);
                $local = null;
                foreach ($items as $item) {
                    if ((string) ($item['clave'] ?? '') === $key) { $local = $item; break; }
                }
                if ($local === null || $expectedVersion === null
                    || strtoupper((string) ($local['scope'] ?? '')) !== 'STATION'
                    || (int) ($local['id_estacion'] ?? 0) !== $workplaceId) {
                    $fail('forbidden', 'Solo puedes editar turnos locales de tu estación.', 403);
                }
                if ((int) ($local['es_activo'] ?? 0) !== 1) $fail('conflict', 'El turno está inactivo.', 409);
                if ((int) ($local['version'] ?? 0) !== $expectedVersion) {
                    $fail('conflict', 'El turno cambió. Actualiza el catálogo antes de editarlo.', 409);
                }
                $previous = $this->readAuthorizedTemplateDetail($reader, $items, $user, $workplaceId, $key, $expectedVersion, 'STATION');
                if (!($previous['ok'] ?? false)
                    || (int) ($previous['data']['id'] ?? 0) !== (int) ($local['id'] ?? 0)
                    || self::editableScheduleTemplateFields($previous['data']['segmentos'] ?? null) === null) {
                    $fail('catalog_unavailable', 'No se pudo verificar el turno seleccionado.', 502);
                }
                $writeInput['template_key'] = $key;
                $writeInput['expected_version'] = $expectedVersion;
                $writeInput['template_type'] = (string) ($previous['data']['tipo_turno'] ?? 'REGULAR');
            }

            $result = (new ChecadorShiftTemplateSqlWriteService())->write($user, $workplaceId, $writeInput);
            if (!($result['ok'] ?? false)) {
                $kind = (string) ($result['error'] ?? 'database_write_failed');
                $status = match ($kind) {
                    'invalid_input', 'confirmation_required' => 422,
                    'permission_denied' => 403,
                    'idempotency_conflict', 'version_conflict', 'customization_exists', 'duplicate_template_name' => 409,
                    'template_not_found', 'source_not_found' => 404,
                    default => (int) ($result['status'] ?? 503),
                };
                $message = match ($kind) {
                    'demo_mode_read_only' => 'El modo demostración es de consulta y no permite guardar plantillas operativas.',
                    'duplicate_template_name' => 'Ya existe un turno con este nombre. Actualiza el catálogo.',
                    'version_conflict' => 'El turno cambió desde que abriste el formulario. Actualiza el catálogo antes de editarlo.',
                    'idempotency_conflict' => 'La clave de operación ya se utilizó con otros datos. Actualiza la página antes de reintentar.',
                    default => $status === 409 ? 'Ya existe un conflicto con ese turno.' : 'No se pudo confirmar el turno. Consulta el catálogo antes de reintentar.',
                };
                $fail($kind, $message, $status);
            }
            $writtenTemplate = $result['template'] ?? null;
            if (!is_array($writtenTemplate)
                || !is_string($writtenTemplate['clave'] ?? null)
                || (int) ($writtenTemplate['id'] ?? 0) < 1
                || (int) ($writtenTemplate['version'] ?? 0) < 1
                || strtoupper((string) ($writtenTemplate['scope'] ?? '')) !== 'STATION'
                || (int) ($writtenTemplate['id_estacion'] ?? 0) !== $workplaceId) {
                $fail('schedule_template_readback_unconfirmed', 'No se confirmó el turno mediante lectura posterior.', 502);
            }
            $template = $writtenTemplate;
            if (!is_array($template)
                || ($template['segmentos'] ?? null) !== $segments
                || self::editableScheduleTemplateFields($template['segmentos'] ?? null) === null
                || trim((string) ($template['segmentos'][0]['hora_inicio_local'] ?? '')) === ''
                || trim((string) ($template['segmentos'][array_key_last($template['segmentos'])]['hora_fin_local'] ?? '')) === '') {
                $fail('schedule_template_readback_unconfirmed', 'La plantilla no quedó confirmada con sus segmentos persistidos. No vuelvas a guardar; consulta el catálogo antes de reintentar.', 502);
            }
            JsonResponse::send([
                'ok' => true,
                'message' => ($result['replayed'] ?? false)
                    ? 'La operación anterior y sus horas persistidas fueron confirmadas mediante lectura SQL.'
                    : ($operation === 'customize'
                        ? 'La personalización local y sus horas persistidas fueron confirmadas mediante lectura SQL.'
                        : 'El turno y sus horas persistidas fueron confirmados mediante lectura SQL.'),
                'template' => $template,
            ], $operation === 'create' ? 201 : 200, $headers);
        } catch (\Throwable) {
            $fail('server_error', 'No fue posible confirmar el turno. Consulta el catálogo antes de reintentar.', 500);
        }
    }

    private static function normalizeOriginalScheduleTemplateSegments(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw) || $raw === [] || count($raw) > 3) return [];
        $segments = [];
        foreach ($raw as $index => $segment) {
            if (!is_array($segment)) return [];
            $kind = strtoupper(trim((string) ($segment['tipo_segmento'] ?? '')));
            $start = trim((string) ($segment['hora_inicio_local'] ?? ''));
            $end = trim((string) ($segment['hora_fin_local'] ?? ''));
            $startOffset = filter_var($segment['dia_offset_inicio'] ?? null, FILTER_VALIDATE_INT);
            $endOffset = filter_var($segment['dia_offset_fin'] ?? null, FILTER_VALIDATE_INT);
            if (!in_array($kind, ['WORK', 'BREAK'], true)
                || preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?\z/D', $start) !== 1
                || preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?\z/D', $end) !== 1
                || !in_array($startOffset, [0, 1], true) || !in_array($endOffset, [0, 1], true)) return [];
            $segments[] = [
                'ordinal' => $index + 1, 'tipo_segmento' => $kind,
                'hora_inicio_local' => strlen($start) === 5 ? $start . ':00' : $start,
                'hora_fin_local' => strlen($end) === 5 ? $end . ':00' : $end,
                'dia_offset_inicio' => $startOffset, 'dia_offset_fin' => $endOffset,
            ];
        }
        return self::editableScheduleTemplateFields($segments) === null ? [] : $segments;
    }

    /** Resolve an exact item from the authorized SQL catalog before reading its persisted version. */
    private function readAuthorizedTemplateDetail(
        ChecadorShiftTemplateSqlReadService $reader,
        array $items,
        \App\Models\Usuario $user,
        int $workplaceId,
        string $key,
        int $version,
        string $scope
    ): array {
        foreach ($items as $item) {
            if ((string) ($item['clave'] ?? '') !== $key || (int) ($item['version'] ?? 0) !== $version
                || strtoupper((string) ($item['scope'] ?? '')) !== strtoupper($scope)) continue;
            $stationId = $item['id_estacion'] === null ? null : (int) $item['id_estacion'];
            return $reader->getShiftTemplateVersion(
                $user, $key, $version, $workplaceId, (int) ($item['id'] ?? 0), strtoupper($scope), $stationId
            );
        }
        return ['ok' => false, 'error' => ['kind' => 'schedule_template_not_found', 'status' => 404]];
    }

    private static function scheduleSegmentsAreOvernight(array $segments): bool
    {
        foreach ($segments as $segment) {
            if ((int) ($segment['dia_offset_fin'] ?? 0) > (int) ($segment['dia_offset_inicio'] ?? 0)) return true;
        }
        return false;
    }

    private static function editableScheduleTemplateFields(mixed $segments): ?array
    {
        if (!is_array($segments) || !array_is_list($segments) || !in_array(count($segments), [1, 3], true)) return null;
        foreach ($segments as $segment) if (!is_array($segment)) return null;
        $types = array_map(static fn(array $segment): string => strtoupper((string) ($segment['tipo_segmento'] ?? '')), $segments);
        if ($types !== ['WORK'] && $types !== ['WORK', 'BREAK', 'WORK']) return null;
        $previousEnd = null;
        foreach ($segments as $index => $segment) {
            $startTime = (string) ($segment['hora_inicio_local'] ?? '');
            $endTime = (string) ($segment['hora_fin_local'] ?? '');
            $startOffset = filter_var($segment['dia_offset_inicio'] ?? null, FILTER_VALIDATE_INT);
            $endOffset = filter_var($segment['dia_offset_fin'] ?? null, FILTER_VALIDATE_INT);
            if (preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]:00\z/D', $startTime) !== 1
                || preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]:00\z/D', $endTime) !== 1
                || !in_array($startOffset, [0, 1], true) || !in_array($endOffset, [0, 1], true)) return null;
            $start = $startOffset * 1440 + (int) substr($startTime, 0, 2) * 60 + (int) substr($startTime, 3, 2);
            $end = $endOffset * 1440 + (int) substr($endTime, 0, 2) * 60 + (int) substr($endTime, 3, 2);
            if ($end <= $start || ($previousEnd !== null && $previousEnd !== $start) || ($index === 0 && $startOffset !== 0)) return null;
            $previousEnd = $end;
        }
        $work = array_values(array_filter($segments, static fn(array $segment): bool => strtoupper((string) $segment['tipo_segmento']) === 'WORK'));
        $break = array_values(array_filter($segments, static fn(array $segment): bool => strtoupper((string) $segment['tipo_segmento']) === 'BREAK'));
        return [
            'start_time' => substr((string) $work[0]['hora_inicio_local'], 0, 5),
            'end_time' => substr((string) $work[array_key_last($work)]['hora_fin_local'], 0, 5),
            'break_start' => $break === [] ? '' : substr((string) $break[0]['hora_inicio_local'], 0, 5),
            'break_end' => $break === [] ? '' : substr((string) $break[0]['hora_fin_local'], 0, 5),
        ];
    }

    private static function configurationHref(?int $workplaceId): string
    {
        return '/departamento-operativo/recursos-humanos/checador/configuracion';
    }

    private static function configurationFeedback(string $type, string $message, ?int $workplaceId): void
    {
        Session::set('checador_configuration_feedback', [
            'type' => $type,
            'message' => $message,
            'workplace_id' => $workplaceId,
        ]);
    }

    private static function scheduleTemplateFeedback(string $type, string $message, ?int $workplaceId): void
    {
        Session::set('checador_schedule_template_feedback', [
            'type' => in_array($type, ['success', 'error'], true) ? $type : 'error',
            'message' => $message,
            'workplace_id' => $workplaceId,
        ]);
    }

    /** Create and verify a prospective M11 policy version in the authorized SQL store. */
    public function saveAttendancePolicy(): void
    {
        $wantsJson = str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');
        $input = Request::all();
        $workplaceId = self::positiveInteger($input['workplace_id'] ?? null);
        $effectiveDate = is_string($input['effective_from_local_date'] ?? null) ? trim($input['effective_from_local_date']) : '';
        $tolerance = $input['retardo_tolerance_minutes'] ?? null;
        $deadline = $input['incidence_deadline_days'] ?? null;
        $thresholdFieldPresent = array_key_exists('possible_absence_threshold_minutes', $input);
        $thresholdRaw = $input['possible_absence_threshold_minutes'] ?? null;
        $thresholdText = is_scalar($thresholdRaw) ? trim((string) $thresholdRaw) : '';
        $thresholdProvided = $thresholdFieldPresent && $thresholdText !== '';
        $toleranceText = is_scalar($tolerance) ? trim((string) $tolerance) : '';
        $toleranceInteger = preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $toleranceText) === 1
            ? filter_var($toleranceText, FILTER_VALIDATE_INT) : false;
        $deadlineText = is_scalar($deadline) ? trim((string) $deadline) : '';
        $deadlineInteger = preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $deadlineText) === 1
            ? filter_var($deadlineText, FILTER_VALIDATE_INT) : false;
        $thresholdInteger = $thresholdProvided && preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $thresholdText) === 1
            ? filter_var($thresholdText, FILTER_VALIDATE_INT) : false;
        $thresholdValid = !$thresholdFieldPresent
            || (is_scalar($thresholdRaw) && ($thresholdText === ''
                || ($toleranceInteger !== false && $thresholdInteger !== false && (int) $thresholdInteger > (int) $toleranceInteger)));
        $classificationFields = ['early_entry_allowed_minutes', 'duplicate_punch_window_minutes', 'exit_priority_window_minutes'];
        $classificationRaw = array_intersect_key($input, array_flip($classificationFields));
        $classificationInput = [];
        foreach ($classificationRaw as $field => $rawValue) {
            $text = is_scalar($rawValue) ? trim((string) $rawValue) : '';
            $classificationInput[$field] = preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $text) === 1
                ? filter_var($text, FILTER_VALIDATE_INT) : false;
        }
        $rulesRaw = $input['incidence_authorization_rules'] ?? null;
        $rulesProvided = array_key_exists('incidence_authorization_rules', $input);
        $normalizedRules = $rulesProvided
            ? \App\Services\ChecadorAttendancePolicyStoreService::normalizeSubmittedRules($rulesRaw)
            : ['status' => 'omitted', 'rules' => null, 'missing' => []];
        $incidenceRules = $normalizedRules['status'] === 'complete' ? $normalizedRules['rules'] : null;
        $idempotencyKey = is_string($input['idempotency_key'] ?? null) ? trim($input['idempotency_key']) : '';
        $initialize = ($input['initialize_policy'] ?? null) === '1';
        $initializationReason = $initialize && is_string($input['initialization_reason'] ?? null)
            ? trim($input['initialization_reason']) : '';
        $redirect = self::configurationHref($workplaceId);
        if ($initialize) $redirect .= '#reglas-asistencia';
        $jsonFail = static function (int $status, string $code, string $message, array $metadata = []): never {
            JsonResponse::send(array_merge(['ok' => false, 'code' => $code, 'message' => $message], $metadata), $status, ['Cache-Control' => 'private, no-store', 'Vary' => 'Accept']);
        };

        if (!\App\Core\CsrfToken::validate(trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $input['_csrf_token'] ?? '')))) {
            if ($wantsJson) $jsonFail(419, 'csrf_invalid', 'Actualiza la página antes de guardar la configuración.');
            self::configurationFeedback('error', 'Actualiza la página antes de guardar la configuración.', $workplaceId);
            self::redirect($redirect);
        }

        if ($workplaceId === null || !self::isCivilDate($effectiveDate)
            || !is_scalar($tolerance) || !is_scalar($deadline)
            || $toleranceInteger === false || $toleranceInteger > 120
            || $deadlineInteger === false || $deadlineInteger > 30
            || !$thresholdValid
            || (count($classificationInput) > 0 && (count($classificationInput) !== 3
                || $classificationInput['early_entry_allowed_minutes'] === false || $classificationInput['early_entry_allowed_minutes'] > 10
                || $classificationInput['duplicate_punch_window_minutes'] === false || $classificationInput['duplicate_punch_window_minutes'] < 1 || $classificationInput['duplicate_punch_window_minutes'] > 10
                || $classificationInput['exit_priority_window_minutes'] === false || $classificationInput['exit_priority_window_minutes'] < 30 || $classificationInput['exit_priority_window_minutes'] > 120))
            || !preg_match('/\A[A-Za-z0-9._:-]{1,64}\z/', $idempotencyKey)
            || (string) ($input['confirm_policy'] ?? '') !== '1') {
            $message = !$thresholdValid
                ? 'El umbral de posible falta debe ser un número entero mayor que la tolerancia.'
                : 'Completa los valores y la fecha de vigencia solicitados.';
            if ($wantsJson) $jsonFail(422, 'invalid_input', $message);
            self::configurationFeedback('error', $message . ' No se guardó ningún cambio.', $workplaceId);
            self::redirect($redirect);
        }

        $user = Auth::user();
        $canSave = $initialize
            ? $user !== null && ChecadorAccessService::canInitializeAttendancePolicy((int) $user->id, $workplaceId)
            : !empty(ChecadorAccessService::authorizeAttendancePolicy($workplaceId, 'editar')['allowed'])
                && !empty(ChecadorAccessService::authorizeAttendancePolicy($workplaceId, 'leer')['allowed']);
        if (!$canSave) {
            $message = $initialize ? 'No tienes permiso para inicializar la configuración en la localidad seleccionada.'
                : 'No tienes permiso específico para editar políticas en el centro seleccionado.';
            if ($wantsJson) $jsonFail(403, 'permission_denied', $message);
            self::configurationFeedback('error', $message, $workplaceId);
            self::redirect($redirect);
        }
        if (!$initialize && $rulesProvided && !ChecadorAccessService::authorizeIncidenceAuthorizationRules($workplaceId)['allowed']) {
            if ($wantsJson) $jsonFail(403, 'direction_rules_permission_required', 'Sólo Dirección autorizada puede editar las reglas de autorización de incidencias.');
            self::configurationFeedback('error', 'Sólo Dirección autorizada puede editar las reglas de autorización de incidencias.', $workplaceId);
            self::redirect($redirect);
        }
        if (!$initialize && $rulesProvided && $normalizedRules['status'] !== 'complete') {
            $existingPolicyRead = (new \App\Services\ChecadorAttendancePolicyStoreService())->readCurrent($workplaceId);
            if (($existingPolicyRead['ok'] ?? false) !== true) {
                if ($wantsJson) $jsonFail(503, 'attendance_policy_read_failed', 'No fue posible verificar si se trata de la primera política o de una versión existente. No se guardó ningún cambio.');
                self::configurationFeedback('error', 'No fue posible verificar el estado de la política. No se guardó ningún cambio.', $workplaceId);
                self::redirect($redirect);
            }
            $latestPolicy = $existingPolicyRead['data']['latest_scheduled_policy'] ?? null;
            $latestPolicyVersion = is_array($latestPolicy) ? (int) ($latestPolicy['policy_version'] ?? 0) : null;
            $isFirstPolicy = !is_array($latestPolicy);
            $ruleLabels = [
                'AUTHORIZED_LATENESS' => 'Retardo autorizado',
                'AUTHORIZED_EARLY_DEPARTURE' => 'Salida anticipada autorizada',
                'VACATION' => 'Vacaciones',
                'PERMISSION' => 'Permiso',
                'DISABILITY' => 'Incapacidad',
            ];
            $missingRules = array_values(array_map(
                static fn(string $type): string => $ruleLabels[$type] ?? $type,
                is_array($normalizedRules['missing'] ?? null) ? $normalizedRules['missing'] : []
            ));
            $missingFields = $missingRules;
            $thresholdMissing = !$thresholdProvided
                && (!is_array($latestPolicy) || ($latestPolicy['possible_absence_threshold_minutes'] ?? null) === null);
            if ($thresholdMissing) $missingFields[] = 'Umbral de posible falta';
            $pendingText = $missingFields === [] ? '' : ' Pendiente: ' . implode(', ', $missingFields) . '.';
            $message = ($normalizedRules['status'] ?? '') === 'incomplete'
                ? ($isFirstPolicy
                    ? 'Dirección debe definir las cinco reglas de autorización y el umbral de posible falta al crear la primera política.' . $pendingText
                    : 'La configuración vigente' . ($latestPolicyVersion !== null ? ' versión ' . $latestPolicyVersion : '') . ' está incompleta. Dirección autorizada debe completar las reglas antes de crear una nueva versión.' . $pendingText)
                : 'Una o más reglas de autorización tienen un valor no válido.';
            if ($wantsJson) $jsonFail(422,
                ($normalizedRules['status'] ?? '') === 'incomplete'
                    ? ($isFirstPolicy ? 'first_policy_rules_required' : 'incidence_rules_incomplete')
                    : 'invalid_incidence_rules',
                $message,
                ['missing_rules' => $missingRules, 'missing_fields' => $missingFields, 'latest_policy_version' => $latestPolicyVersion]
            );
            self::configurationFeedback('error', $message . ' No se guardó ningún cambio.', $workplaceId);
            self::redirect($redirect);
        }
        if (ChecadorDailyReadService::demoModeEnabled()) {
            if ($wantsJson) $jsonFail(403, 'demo_mode', 'El modo demostración no permite guardar políticas operativas.');
            self::configurationFeedback('error', 'El modo demostración no permite guardar políticas operativas.', $workplaceId);
            self::redirect($redirect);
        }
        if (!\App\Services\ChecadorAttendancePolicyStoreService::writesEnabled()) {
            if ($wantsJson) $jsonFail(403, 'm11_writer_cut_not_enabled', 'La edición M11 sigue cerrada hasta confirmar el corte coordinado del escritor API.');
            self::configurationFeedback('error', 'La edición M11 sigue cerrada hasta confirmar el corte coordinado del escritor API.', $workplaceId);
            self::redirect($redirect);
        }
        if (!$user) {
            if ($wantsJson) $jsonFail(401, 'unauthenticated', 'La sesión ya no es válida. Inicia sesión nuevamente.');
            self::configurationFeedback('error', 'La sesión ya no es válida. Inicia sesión nuevamente.', $workplaceId);
            self::redirect($redirect);
        }
        if ($initialize && ((ChecadorAttendancePolicyStoreService::schemaStatus()['status'] ?? '') !== 'ready'
            || !ChecadorAttendancePolicyStoreService::initializationAuditReady())) {
            $message = 'El esquema de políticas o auditoría M11 no está listo para la configuración inicial.';
            if ($wantsJson) $jsonFail(503, 'initialization_schema_unavailable', $message);
            self::configurationFeedback('error', $message, $workplaceId);
            self::redirect($redirect);
        }
        $saved = (new \App\Services\ChecadorAttendancePolicyStoreService())->createVersion(
            (int) $user->id, $workplaceId, $effectiveDate, (int) $toleranceInteger, (int) $deadlineInteger,
            $thresholdProvided ? (int) $thresholdInteger : null,
            $classificationInput === [] ? null : $classificationInput,
            $incidenceRules,
            $idempotencyKey,
            $initialize ? $initializationReason : null
        );
        if (!($saved['ok'] ?? false)) {
            $error = (string) ($saved['error'] ?? 'attendance_policy_write_failed');
            $status = match ($error) {
                'workplace_not_found' => 404,
                'idempotency_conflict', 'policy_version_date_conflict', 'policy_already_initialized' => 409,
                'invalid_initialization_reason', 'invalid_policy_input', 'policy_must_be_prospective', 'policy_threshold_incompatible',
                'first_policy_rules_required', 'incidence_rules_not_configured', 'incidence_rules_incomplete',
                'first_policy_threshold_required', 'policy_threshold_incomplete',
                'first_policy_classification_required', 'classification_policy_not_configured', 'classification_policy_incomplete' => 422,
                'm11_writer_cut_not_enabled', 'workplace_timezone_unresolved', 'initialization_permission_denied' => 403,
                default => 503,
            };
            $message = match ($error) {
                'workplace_not_found' => 'La localidad ya no está disponible.',
                'm11_writer_cut_not_enabled' => 'La escritura M11 sigue cerrada hasta completar el corte del escritor API.',
                'idempotency_conflict' => 'La clave ya fue usada con otros valores; conserva la clave sólo para reintentar los mismos datos.',
                'policy_version_date_conflict' => 'La vigencia debe ser posterior a la última versión guardada.',
                'policy_must_be_prospective' => 'La vigencia debe iniciar en una fecha futura de la localidad.',
                'first_policy_rules_required', 'incidence_rules_not_configured' => 'Define las cinco reglas de autorización de incidencias antes de crear la primera política.',
                'policy_already_initialized' => 'Ya existe una versión de asistencia para esta localidad. Consulta la configuración guardada.',
                'initialization_permission_denied' => 'No tienes permiso para inicializar la configuración en la localidad seleccionada.',
                'invalid_initialization_reason' => 'Captura un motivo de entre 5 y 200 caracteres para la configuración inicial.',
                'incidence_rules_incomplete' => 'La configuración vigente tiene reglas de autorización incompletas. Dirección autorizada debe completar las reglas antes de crear una nueva versión.',
                'first_policy_threshold_required' => 'Define el umbral de posible falta antes de crear la primera política.',
                'policy_threshold_incomplete' => 'La política vigente no tiene umbral de posible falta. Define ese valor antes de crear una nueva versión.',
                'first_policy_classification_required', 'classification_policy_not_configured' => 'Completa los valores de clasificación de marcaciones para crear la primera política.',
                'classification_policy_incomplete' => 'La política vigente tiene parámetros de clasificación incompletos. Completa esos campos antes de crear una nueva versión.',
                'policy_threshold_incompatible' => 'El umbral de posible falta debe ser mayor que la tolerancia.',
                'invalid_policy_input' => 'Revisa los valores y las seis reglas canónicas de autorización.',
                'policy_readback_mismatch', 'policy_readback_failed' => 'No se confirmó la lectura posterior de la versión; consulta su estado antes de reintentar.',
                default => 'No fue posible guardar y confirmar la nueva versión M11.',
            };
            $metadata = ['retry_idempotency_key' => $idempotencyKey];
            if ($error === 'policy_already_initialized') $metadata['consult_url'] = $redirect;
            if (in_array($error, ['policy_readback_failed', 'attendance_policy_write_failed'], true)) {
                $metadata['consult_url'] = $redirect;
            }
            if ($wantsJson) $jsonFail($status, $error, $message, $metadata);
            self::configurationFeedback('error', $message, $workplaceId);
            self::redirect($redirect);
        }

        $message = !empty($saved['created'])
            ? 'La nueva vigencia se guardó y se confirmó mediante lectura posterior.'
            : 'La vigencia ya existía con esos valores y se confirmó mediante lectura posterior; no se creó otra versión.';
        if ($initialize) {
            $message = 'La política inicial y las reglas de autorización se guardaron y quedaron confirmadas.';
            self::configurationFeedback('success', $message, $workplaceId);
        }
        if ($wantsJson) JsonResponse::send([
            'ok' => true,
            'message' => $message,
            'policy' => $saved['policy'],
            'next_scheduled_policy' => $saved['next_scheduled_policy'] ?? null,
            'current_local_date' => $saved['current_local_date'] ?? null,
            'next_idempotency_key' => bin2hex(random_bytes(16)),
        ] + ($initialize ? ['configuration_url' => $redirect] : []), 200, ['Cache-Control' => 'private, no-store', 'Vary' => 'Accept']);
        self::configurationFeedback('success', $message, $workplaceId);
        self::redirect($redirect);
    }

    /** Read-only schedule validity view, independent of the PunchEvent snapshot. */
    private function renderScheduleHistory(
        ?int $workplaceId,
        array $workplaces,
        ?int $workerId,
        string $date,
        int $historyPage,
        bool $invalidPage,
        bool $demoMode,
        ?string $demoScenario
    ): void {
        $scheduleHistoryAllowed = true;
        $templateCatalogAccess = $workplaceId === null
            ? ['allowed' => false, 'reason' => 'invalid_workplace', 'workplaces' => []]
            : ChecadorAccessService::authorizeShiftTemplateCatalogRead($workplaceId);
        if ($workplaceId !== null) {
            $scheduleAccess = ChecadorAccessService::authorizeScheduling($workplaceId, 'leer');
            $scheduleHistoryAllowed = (bool) ($scheduleAccess['allowed'] ?? false);
            if (!$scheduleHistoryAllowed && !($templateCatalogAccess['allowed'] ?? false)) {
                self::renderAccessDenied((string) ($scheduleAccess['reason'] ?? 'scheduling_permission_denied'), $workplaceId);
                return;
            }
        }
        $effectiveSchedule = null;
        $effectiveScheduleError = null;
        $historyItems = [];
        $historyError = null;
        $selectedWorkerName = '';
        $historyHasNext = false;
        $dateAssignments = [];
        $dateAssignmentsTruncated = false;
        $validityCheck = null;
        $currentUser = Auth::user();
        $scheduleTemplates = [];
        $globalScheduleTemplates = [];
        $globalTemplateError = null;
        $templateCatalogStatus = 'not_requested';
        $templateCatalogMessage = '';
        $m04AutolavadoAdmin = ChecadorAccessService::authorizeStationTemplateAdministration(
            ChecadorAccessService::AUTOLAVADO_LOCALITY_ID
        );
        $templateAdminAccess = $workplaceId === null
            ? ['allowed' => false]
            : ChecadorAccessService::authorizeTemplateAdministration($workplaceId);
        // Keep administration controls tied to the effective server-side permission.
        $canManageStationTemplates = $workplaceId !== null && (bool) ($templateAdminAccess['allowed'] ?? false);
        $templateWritesEnabled = $canManageStationTemplates && !$demoMode;
        $templateWriteBlockMessage = $demoMode ? 'El modo demostración es de consulta.' : '';

        if ($invalidPage || $historyPage > 10000) {
            $historyError = 'bad_request';
        } elseif ($date !== '' && !self::isCivilDate($date)) {
            $historyError = 'bad_request';
            $effectiveScheduleError = 'bad_request';
        } elseif ($demoMode) {
            // The approved demo fixtures do not contain assignment history.
            // Never let this read fall through to the live API in demo mode.
            $historyError = 'demo_history_unavailable';
            $effectiveScheduleError = 'demo_history_unavailable';
        } elseif ($scheduleHistoryAllowed && $workplaceId !== null && $workerId !== null && self::isCivilDate($date) && $currentUser !== null) {
            $roster = self::scheduleHistoryWorkerRoster($workplaceId, $date, $workerId);
            $selectedWorkerName = trim((string) ($roster['workers'][0]['full_name'] ?? ''));
            if (!($roster['ok'] ?? false) || $selectedWorkerName === '') {
                $historyError = 'worker_scope_mismatch';
                $effectiveScheduleError = 'worker_scope_mismatch';
                $workerId = null;
            } else {
                try {
                    $assignmentHistory = (new \App\Services\ChecadorWeeklyScheduleSqlReadService())
                        ->readAssignmentHistory($currentUser, $workplaceId, $workerId, $historyPage, 50, $date);
                    if (($assignmentHistory['ok'] ?? false) === true) {
                        $historyData = $assignmentHistory['data'];
                        $historyItems = $historyData['items'];
                        $historyHasNext = (bool) $historyData['has_next'];
                        $dateAssignments = $historyData['date_assignment_facts'];
                        $dateAssignmentsTruncated = (bool) $historyData['date_facts_truncated'];
                    } else {
                        $historyError = (string) ($assignmentHistory['error']['kind'] ?? 'database_unavailable');
                        $effectiveScheduleError = $historyError;
                        $validityCheck = ['status' => 'history_unavailable', 'weekday' => '', 'assignment' => null];
                    }
                } catch (\Throwable) {
                    $effectiveScheduleError ??= 'database_unavailable';
                    $historyError ??= 'database_unavailable';
                }
            }
        }

        if ($workplaceId !== null && !$demoMode && $currentUser !== null) {
            try {
                $templateReader = new ChecadorShiftTemplateSqlReadService(null, ChecadorShiftTemplateSqlWriteService::CONNECTION_NAME);
                $readCompleteCatalog = static function (string $scope) use ($templateReader, $currentUser, $workplaceId): array {
                    $items = [];
                    for ($catalogPage = 1; $catalogPage <= 10000; $catalogPage++) {
                        $result = $templateReader->getShiftTemplates($currentUser, $workplaceId, $catalogPage, 200, $scope);
                        if (($result['ok'] ?? false) !== true) return $result;
                        $pageItems = $result['data']['items'] ?? null;
                        if (!is_array($pageItems)) return ['ok' => false, 'error' => ['kind' => 'database_unavailable']];
                        $items = array_merge($items, $pageItems);
                        if (count($pageItems) < 200) return ['ok' => true, 'data' => ['items' => $items]];
                    }
                    return ['ok' => false, 'error' => ['kind' => 'database_unavailable']];
                };
                $catalog = $readCompleteCatalog('STATION');
                if (($catalog['ok'] ?? false) === true) {
                    $templateCatalogStatus = 'received';
                    $catalogItems = $catalog['data']['items'];
                    foreach ($catalogItems as $template) {
                        if (($template['scope'] ?? '') !== 'STATION'
                            || (int) ($template['id_estacion'] ?? 0) !== $workplaceId) {
                            $templateCatalogStatus = 'partial';
                            continue;
                        }
                        $detail = $templateReader->getShiftTemplateVersion(
                            $currentUser,
                            (string) $template['clave'],
                            (int) $template['version'],
                            $workplaceId,
                            (int) $template['id'],
                            (string) $template['scope'],
                            $template['id_estacion'] === null ? null : (int) $template['id_estacion']
                        );
                        if (($detail['ok'] ?? false) !== true) {
                            $detailError = (string) ($detail['error']['kind'] ?? 'database_unavailable');
                            $templateCatalogStatus = $detailError === 'permission_denied'
                                ? 'permission_denied'
                                : ($detailError === 'database_unavailable' ? 'database_error' : 'partial');
                            continue;
                        }
                        $scheduleTemplates[] = array_merge($template, $detail['data'], [
                            'segmentos' => $detail['data']['segmentos'],
                            'segments' => $detail['data']['segmentos'],
                        ]);
                    }
                    foreach ($scheduleTemplates as &$template) {
                        $template['edit_fields'] = self::editableScheduleTemplateFields($template['segmentos'] ?? null);
                    }
                    unset($template);
                    if (($templateCatalogAccess['include_global_templates'] ?? false) === true) {
                        $globalCatalog = $readCompleteCatalog('GLOBAL');
                        if (($globalCatalog['ok'] ?? false) !== true) {
                            $globalTemplateError = 'No se pudieron consultar los horarios globales para personalizar.';
                        } else {
                            $globalItems = $globalCatalog['data']['items'] ?? [];
                            $localByKey = array_column($scheduleTemplates, null, 'clave');
                            foreach ($globalItems as $globalItem) {
                                if (($globalItem['scope'] ?? '') !== 'GLOBAL' || ($globalItem['id_estacion'] ?? null) !== null) {
                                    $globalTemplateError = 'No se pudo confirmar uno de los horarios globales.';
                                    continue;
                                }
                                $detail = $templateReader->getShiftTemplateVersion($currentUser, (string) $globalItem['clave'], (int) $globalItem['version'], $workplaceId, (int) $globalItem['id'], 'GLOBAL', null);
                                if (($detail['ok'] ?? false) !== true) {
                                    $globalTemplateError = 'No fue posible cargar todos los horarios globales.';
                                    continue;
                                }
                                $global = array_merge($globalItem, $detail['data']);
                                $global['customize_fields'] = self::editableScheduleTemplateFields($global['segmentos'] ?? null);
                                $localKey = $global['station_customization']['clave'] ?? null;
                                if (is_string($localKey) && isset($localByKey[$localKey])) $global['station_customization']['template'] = $localByKey[$localKey];
                                $globalScheduleTemplates[] = $global;
                            }
                        }
                    }
                    if ($templateCatalogStatus === 'database_error') {
                        $templateCatalogMessage = 'No se pudieron consultar los horarios. Actualiza la página; si el problema continúa, contacta a soporte.';
                    } elseif ($templateCatalogStatus === 'permission_denied') {
                        $templateCatalogMessage = 'No tienes autorización para consultar los horarios de este centro.';
                    } elseif ($templateCatalogStatus === 'partial') {
                        $templateCatalogMessage = 'No se pudieron cargar todos los horarios. Actualiza la página o contacta a soporte.';
                    } else {
                        $templateCatalogMessage = count($scheduleTemplates) . ' horarios disponibles para este centro.';
                    }
                } else {
                    if (($catalog['error']['kind'] ?? '') === 'permission_denied') {
                        $templateCatalogStatus = 'permission_denied';
                        $templateCatalogMessage = 'No tienes autorización para consultar los horarios de este centro.';
                    } else {
                        $templateCatalogStatus = 'database_error';
                        $templateCatalogMessage = 'No se pudieron consultar los horarios. Actualiza la página; si el problema continúa, contacta a soporte.';
                    }
                }
            } catch (\Throwable $exception) {
                try {
                    Logger::warning('Checador M04 schedule catalog rendering failed', [
                        'operation' => 'm04_schedule_catalog_render',
                        'source' => 'portal3_sql_reader',
                        'error_kind' => 'local_render_failure',
                        'exception_class' => $exception::class,
                    ]);
                } catch (\Throwable) {
                    // Diagnostic logging must never change the page response.
                }
                $templateCatalogStatus = 'render_error';
                $templateCatalogMessage = 'Ocurrió un error al procesar la lectura del catálogo de horarios.';
            }
        } elseif ($demoMode) {
            $templateCatalogStatus = 'unavailable';
            $templateCatalogMessage = 'El modo de demostración no consulta el catálogo operativo.';
        }

        $workplaceName = '';
        foreach ($workplaces as $workplace) {
            if ((int) ($workplace['id'] ?? 0) === (int) ($workplaceId ?? 0)) {
                $workplaceName = (string) ($workplace['nombre'] ?? '');
                break;
            }
        }

        $templateFeedback = Session::pull('checador_schedule_template_feedback', null);
        if (!is_array($templateFeedback)
            || (int) ($templateFeedback['workplace_id'] ?? 0) !== (int) ($workplaceId ?? 0)) {
            $templateFeedback = null;
        }

        View::render(
            'departamento-operativo/2-recursos-humanos/checador/schedule-history',
            [
                'title' => 'Vigencias de horarios',
                'workplaces' => $workplaces,
                'selectedWorkplaceId' => $workplaceId,
                'selectedWorkplaceName' => $workplaceName,
                'selectedDate' => $date,
                'selectedWorkerId' => $workerId,
                'selectedWorkerName' => $selectedWorkerName,
                'effectiveSchedule' => $effectiveSchedule,
                'effectiveScheduleError' => $effectiveScheduleError,
                'effectiveScheduleErrorMessage' => self::scheduleHistoryErrorMessage($effectiveScheduleError),
                'historyItems' => $historyItems,
                'historyError' => $historyError,
                'historyErrorMessage' => self::scheduleHistoryErrorMessage($historyError),
                'historyPage' => $historyPage,
                'historyHasPrevious' => $historyPage > 1,
                'historyHasNext' => $historyHasNext,
                'dateAssignments' => $dateAssignments,
                'dateAssignmentsTruncated' => $dateAssignmentsTruncated,
                'validityCheck' => $validityCheck,
                'scheduleTemplates' => $scheduleTemplates,
                'globalScheduleTemplates' => $globalScheduleTemplates,
                'globalTemplateError' => $globalTemplateError,
                'templateCatalogStatus' => $templateCatalogStatus,
                'templateCatalogMessage' => $templateCatalogMessage,
                'feedback' => $templateFeedback,
                'apiTemplates' => [
                    'status' => $templateCatalogStatus === 'received' ? 'ready' : $templateCatalogStatus,
                    'items' => $scheduleTemplates,
                ],
                'templateAdminFeedback' => $templateFeedback,
                'canManageStationTemplates' => $canManageStationTemplates,
                'templateWritesEnabled' => $templateWritesEnabled,
                'templateWriteBlockMessage' => $templateWriteBlockMessage,
                'demoMode' => $demoMode,
                'demoScenario' => $demoScenario,
                'links' => [
                    '/assets/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css',
                ],
                'scripts' => [
                    '/assets/js/vendor.min.js',
                    '/assets/libs/datatables.net/js/jquery.dataTables.min.js',
                    '/assets/js/core/module-station-selector.js',
                    '/assets/js/departamento-operativo/2-recursos-humanos/checador.module-station.init.js?v=20261021-1',
                    '/assets/js/departamento-operativo/2-recursos-humanos/checador.schedule-history.templates.init.js?v=20261201-9',
                ],
                'help' => false,
                'moduleStationKey' => ChecadorAccessService::MODULE_KEY,
                'moduleStationExtraDepartments' => ($m04AutolavadoAdmin['allowed'] ?? false)
                    ? ($m04AutolavadoAdmin['workplaces'] ?? [])
                    : [],
            ],
            'departamento-operativo'
        );
    }

    private function renderScheduleWeek(?int $workplaceId, array $workplaces, ?array $period, bool $demoMode, ?string $demoScenario, ?int $requestedDateBlock = null, bool $partialResponse = false, array $calendar = [], bool $explicitPeriodRequested = false): void
    {
        $currentUser = Auth::user();
        $reader = new \App\Services\ChecadorWeeklyScheduleSqlReadService();
        if ($workplaceId !== null) {
            $access = $reader->authorizeReadContext($currentUser, $workplaceId);
            if (!($access['allowed'] ?? false)) {
                self::renderAccessDenied((string) ($access['reason'] ?? 'scheduling_permission_denied'), $workplaceId);
                return;
            }
        }
        $workplaceName = '';
        foreach ($workplaces as $workplace) {
            if ((int) ($workplace['id'] ?? 0) === (int) ($workplaceId ?? 0)) $workplaceName = (string) ($workplace['nombre'] ?? '');
        }
        $calendarView = ($calendar['calendar_view'] ?? $calendar['view'] ?? 'period') === 'month' ? 'month' : 'period';
        $calendarYear = (int) ($calendar['calendar_year'] ?? $calendar['year'] ?? 0);
        $calendarMonth = (int) ($calendar['calendar_month'] ?? $calendar['month'] ?? 0);
        $calendarPageSize = in_array((int) ($calendar['calendar_page_size'] ?? $calendar['page_size'] ?? 7), [5, 7], true)
            ? (int) ($calendar['calendar_page_size'] ?? $calendar['page_size'] ?? 7)
            : 7;
        $calendarPage = max(1, (int) ($calendar['calendar_page'] ?? $calendar['page'] ?? 1));
        $calendarAllDates = [];
        $calendarPageCount = 1;
        $calendarLabel = '';
        $dates = is_array($period['dates'] ?? null) ? $period['dates'] : [];
        if ($calendarView === 'month' && $workplaceId !== null && $calendarYear >= 1 && $calendarYear <= 9998
            && $calendarMonth >= 1 && $calendarMonth <= 12) {
            $monthStart = new \DateTimeImmutable(sprintf('%04d-%02d-01', $calendarYear, $calendarMonth), new \DateTimeZone('UTC'));
            $monthEnd = $monthStart->modify('last day of this month');
            for ($date = $monthStart; $date <= $monthEnd; $date = $date->modify('+1 day')) {
                $calendarAllDates[] = [
                    'date' => $date->format('Y-m-d'),
                    'weekday' => ['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO', 'DOMINGO'][(int) $date->format('N') - 1],
                    'label' => ['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'][(int) $date->format('N') - 1],
                    'short_label' => ['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'][(int) $date->format('N') - 1],
                ];
            }
            $calendarChunks = array_chunk($calendarAllDates, $calendarPageSize);
            $calendarPageCount = count($calendarChunks);
            $calendarPage = min($calendarPage, max(1, $calendarPageCount));
            $dates = $calendarChunks[$calendarPage - 1] ?? [];
            $calendarMonths = [1 => 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
            $calendarLabel = $calendarMonths[$calendarMonth] . ' de ' . $calendarYear;
            $pageAnchor = (string) ($dates[0]['date'] ?? $monthStart->format('Y-m-d'));
            $period = \App\Services\ChecadorPayrollPeriodService::currentForDate($workplaceId, $pageAnchor);
            if ($period === null) $dates = [];
        } else {
            $calendarView = 'period';
            $calendarYear = (int) ($period['year'] ?? 0);
            $calendarPage = 1;
            $calendarPageSize = 7;
            $calendarPageCount = 1;
        }
        $periodStart = (string) ($period['start_date'] ?? '');
        $periodEnd = (string) ($period['end_date'] ?? '');
        $weekStart = $periodStart !== '' ? (\App\Services\ChecadorWeeklyScheduleService::monday($periodStart) ?? '') : '';
        $effectiveDateMin = $periodStart;
        $effectiveDateMax = $periodEnd;
        $validPeriod = $dates !== [] && $workplaceId !== null && $periodStart !== '' && $periodEnd >= $periodStart;
        $errorMessage = '';
        $workers = [];
        $workerRows = [];
        $habitualRows = [];
        $matrix = ['dates' => $dates, 'workers' => [], 'habitual_workers' => []];
        $templates = [];
        $habitualDisplayDates = [];
        $habitualDisplayRows = [];
        $coverage = 'not_loaded';
        $rosterMessage = '';
        $timezone = '';
        $today = '';
        $currentPayrollPeriod = null;
        if ($workplaceId !== null) {
            $authorizedIds = array_values(array_filter(array_map('intval', array_column($workplaces, 'id'))));
            $localDay = (new ChecadorDailyAttendanceSqlReadService())->resolveCurrentLocalDay($workplaceId, $authorizedIds);
            $today = ($localDay['ok'] ?? false) === true
                ? (string) ($localDay['data']['local_date'] ?? '') : '';
            if (self::isCivilDate($today)) {
                $currentPayrollPeriod = \App\Services\ChecadorPayrollPeriodService::currentForDate($workplaceId, $today);
            } else {
                $today = '';
            }
        }
        $configurationDate = $periodStart !== '' ? $periodStart : ($today !== '' ? $today : gmdate('Y-m-d'));
        $periodConfiguration = $workplaceId !== null
            ? \App\Services\ChecadorPayrollPeriodConfigurationService::resolveForDate($workplaceId, $configurationDate)
            : ['status' => 'unconfigured', 'source' => 'none', 'cadence' => null, 'message' => 'Selecciona una localidad.'];
        if (!$validPeriod) {
            $errorMessage = ($periodConfiguration['status'] ?? '') === 'unconfigured'
                ? 'La localidad aún no tiene periodicidad institucional configurada.'
                : 'Selecciona una estación autorizada y un periodo institucional válido.';
        } elseif ($currentUser === null) {
            $errorMessage = 'La sesión ya no es válida. Inicia sesión nuevamente.';
        } else {
            try {
                $timezone = $reader->timezoneForDate($workplaceId, $periodStart) ?? '';
                if (!\App\Services\ChecadorOperationalPeriod::isIanaTimezone($timezone)) {
                    $errorMessage = 'No se pudo confirmar la zona horaria laboral del centro; no se cargó la programación.';
                }
                if ($errorMessage === '') {
                    if ($today !== '') $effectiveDateMin = max($periodStart, $today);

                    $weekDates = [];
                    foreach ($dates as $day) {
                        $date = (string) ($day['date'] ?? '');
                        $monday = \App\Services\ChecadorWeeklyScheduleService::monday($date);
                        if ($monday === null) throw new \RuntimeException('invalid_period_date');
                        $weekDates[$monday][] = $day;
                    }

                    $attendanceRoster = new \App\Services\ChecadorAttendanceRosterService();
                    $coverageStates = [];
                    $roleReviewWeeks = [];
                    foreach ($weekDates as $monday => $selectedDates) {
                        $weekTimezone = $reader->timezoneForDate($workplaceId, (string) $selectedDates[0]['date']) ?? '';
                        if (!\App\Services\ChecadorOperationalPeriod::isIanaTimezone($weekTimezone)) {
                            throw new \RuntimeException('timezone_unresolved');
                        }
                        $roster = $attendanceRoster->workersForScheduleWeek($workplaceId, (string) $monday, $weekTimezone, $demoMode);
                        $weekWorkers = is_array($roster['workers'] ?? null) ? $roster['workers'] : [];
                        $coverageStates[] = (string) ($roster['status'] ?? 'unknown');
                        if (!in_array((string) ($roster['status'] ?? ''), ['ready', 'demo_fixture'], true)
                            && !((string) ($roster['status'] ?? '') === 'partial' && $weekWorkers !== [])) {
                            $errorMessage = (string) ($roster['message'] ?? '') ?: 'El padrón no está disponible para todas las semanas internas.';
                            break;
                        }
                        $rosterMessage = $rosterMessage !== '' ? $rosterMessage : (string) ($roster['message'] ?? '');
                        $scheduleRead = $reader->readWeek($currentUser, $workplaceId, (string) $monday, $weekWorkers);
                        if (($scheduleRead['ok'] ?? false) !== true) {
                            $errorMessage = match ((string) ($scheduleRead['error']['kind'] ?? '')) {
                                'permission_denied' => 'No tienes autorización para consultar esta programación.',
                                'database_unavailable' => 'No fue posible leer la programación persistida en Checador V2.',
                                'assignment_template_incomplete', 'template_scope_conflict' => 'La programación contiene referencias incompletas o fuera de alcance; se bloqueó su presentación.',
                                default => 'La programación del periodo no está disponible.',
                            };
                            break;
                        }
                        $data = $scheduleRead['data'];
                        foreach ($data['templates'] ?? [] as $template) $templates[(int) ($template['id'] ?? 0)] = $template;
                        foreach ($weekWorkers as &$worker) $worker['schedule_read_status'] = 'available';
                        unset($worker);
                        $weeklyMatrix = \App\Services\ChecadorWeeklyScheduleService::matrix(
                            $weekWorkers, $data['assignments_by_worker'] ?? [], $data['templates_by_id'] ?? [], (string) $monday
                        );
                        $roleReviewWeeks[(string) $monday] = [
                            'monday' => (string) $monday,
                            'roster_status' => (string) ($roster['status'] ?? 'unknown'),
                            'workers' => $weeklyMatrix['habitual_workers'] ?? [],
                        ];
                        if ($habitualDisplayDates === []) {
                            $habitualDisplayDates = \App\Services\ChecadorWeeklyScheduleService::dates((string) $monday);
                            foreach ($weeklyMatrix['habitual_workers'] ?? [] as $habitualDisplayRow) {
                                $displayWorkerId = (int) ($habitualDisplayRow['worker_id'] ?? 0);
                                if ($displayWorkerId > 0) $habitualDisplayRows[$displayWorkerId] = $habitualDisplayRow;
                            }
                        }
                        $mergeSelectedMatrixRows = static function (array $sourceRows, array &$targetRows) use ($selectedDates): void {
                            foreach ($sourceRows as $sourceRow) {
                                $workerId = (int) ($sourceRow['worker_id'] ?? 0);
                                if ($workerId < 1) continue;
                                if (!isset($targetRows[$workerId])) {
                                    $targetRows[$workerId] = $sourceRow;
                                    $targetRows[$workerId]['cells'] = [];
                                    $targetRows[$workerId]['verified_dates'] = [];
                                    $targetRows[$workerId]['versioned_verified_dates'] = [];
                                }
                                foreach ($selectedDates as $selectedDay) {
                                    $date = (string) $selectedDay['date'];
                                    if (isset($sourceRow['cells'][$date])) $targetRows[$workerId]['cells'][$date] = $sourceRow['cells'][$date];
                                }
                                foreach (['verified_dates', 'versioned_verified_dates'] as $dateKey) {
                                    foreach (is_array($sourceRow[$dateKey] ?? null) ? $sourceRow[$dateKey] : [] as $verifiedDate) {
                                        if (in_array($verifiedDate, array_column($selectedDates, 'date'), true)) {
                                            $targetRows[$workerId][$dateKey][$verifiedDate] = $verifiedDate;
                                        }
                                    }
                                }
                            }
                        };
                        $mergeSelectedMatrixRows($weeklyMatrix['workers'] ?? [], $workerRows);
                        $mergeSelectedMatrixRows($weeklyMatrix['habitual_workers'] ?? [], $habitualRows);
                        foreach ($weekWorkers as $worker) {
                            $workerId = (int) ($worker['worker_id'] ?? 0);
                            if ($workerId < 1) continue;
                            if (!isset($workers[$workerId])) $workers[$workerId] = $worker;
                            foreach (['verified_dates', 'versioned_verified_dates'] as $dateKey) {
                                $existing = is_array($workers[$workerId][$dateKey] ?? null) ? $workers[$workerId][$dateKey] : [];
                                $incoming = is_array($worker[$dateKey] ?? null) ? $worker[$dateKey] : [];
                                $workers[$workerId][$dateKey] = array_values(array_unique(array_merge($existing, array_intersect($incoming, array_column($selectedDates, 'date')))));
                            }
                        }
                    }
                    $coverage = $coverageStates !== [] && count(array_filter($coverageStates, static fn(string $state): bool => in_array($state, ['ready', 'demo_fixture'], true))) === count($coverageStates)
                        ? (in_array('demo_fixture', $coverageStates, true) ? 'demo_fixture' : 'ready')
                        : ($coverageStates !== [] ? 'partial' : 'unavailable');
                    if ($errorMessage === '') {
                        $habitualDisplayRows = array_intersect_key($habitualDisplayRows, $workers);
                        foreach ($habitualRows as $displayWorkerId => $habitualReferenceRow) {
                            if (isset($habitualDisplayRows[$displayWorkerId])) continue;
                            $habitualReferenceRow['cells'] = is_array($habitualReferenceRow['cells'] ?? null)
                                ? $habitualReferenceRow['cells'] : [];
                            foreach ($habitualDisplayDates as $displayDate) {
                                $date = (string) ($displayDate['date'] ?? '');
                                if ($date !== '' && !isset($habitualReferenceRow['cells'][$date])) {
                                    $habitualReferenceRow['cells'][$date] = [
                                        'status' => 'membership_unverified', 'label' => 'Pertenencia no confirmada',
                                        'assignment' => null, 'template' => null,
                                    ];
                                }
                            }
                            $habitualDisplayRows[$displayWorkerId] = $habitualReferenceRow;
                        }
                        foreach ([$workerRows, $habitualRows] as &$rowsByWorker) {
                            foreach ($rowsByWorker as &$row) {
                                $row['verified_dates'] = array_values($row['verified_dates'] ?? []);
                                $row['versioned_verified_dates'] = array_values($row['versioned_verified_dates'] ?? []);
                                $row['schedule_read_status'] = 'available';
                            }
                            unset($row);
                        }
                        unset($rowsByWorker);
                        foreach ($habitualDisplayRows as &$row) {
                            $roleWorkerContext = $workers[(int) ($row['worker_id'] ?? 0)] ?? [];
                            if (is_array($roleWorkerContext)) {
                                $row['verified_dates'] = array_values(array_unique(array_merge(
                                    is_array($row['verified_dates'] ?? null) ? $row['verified_dates'] : [],
                                    is_array($roleWorkerContext['verified_dates'] ?? null) ? $roleWorkerContext['verified_dates'] : []
                                )));
                                $row['versioned_verified_dates'] = array_values(array_unique(array_merge(
                                    is_array($row['versioned_verified_dates'] ?? null) ? $row['versioned_verified_dates'] : [],
                                    is_array($roleWorkerContext['versioned_verified_dates'] ?? null) ? $roleWorkerContext['versioned_verified_dates'] : []
                                )));
                                $row['has_versioned_membership'] = ($roleWorkerContext['has_versioned_membership'] ?? false) === true;
                            }
                            $row['verified_dates'] = array_values($row['verified_dates'] ?? []);
                            $row['versioned_verified_dates'] = array_values($row['versioned_verified_dates'] ?? []);
                            $row['schedule_read_status'] = 'available';
                            $row['habitual_coverage'] = \App\Services\ChecadorWeeklyScheduleService::habitualCoverage($row, $habitualDisplayDates);
                        }
                        unset($row);
                        $matrix = [
                            'dates' => $dates,
                            'workers' => array_values($workerRows),
                            'habitual_workers' => array_values($habitualDisplayRows),
                            'habitual_reference_workers' => array_values($habitualRows),
                            'habitual_dates' => $habitualDisplayDates,
                        ];
                    }
                }
            } catch (\Throwable) {
                $errorMessage = 'La programación del periodo no está disponible. No se consultó ninguna fuente legacy como sustituto.';
            }
        }

        $roleReviewSummary = null;
        $roleReviewIdempotencyKey = '';
        if ($currentUser !== null && in_array((int) ($currentUser->id_puesto ?? 0), [6, 13], true)
            && !$demoMode && $workplaceId !== null && $validPeriod && $errorMessage === '' && $calendarView !== 'month') {
            $roleReviewSummary = (new ChecadorPeriodRoleReviewSqlService())->summaryFromWeeks(
                $currentUser, $workplaceId, $period, $roleReviewWeeks ?? [], $timezone
            );
            if (($roleReviewSummary['can_confirm'] ?? false) === true) {
                try { $roleReviewIdempotencyKey = bin2hex(random_bytes(16)); }
                catch (\Throwable) { $roleReviewSummary['can_confirm'] = false; }
            }
        }
        $feedback = Session::pull('checador_schedule_feedback', null);
        if (!is_array($feedback) || (int) ($feedback['workplace_id'] ?? 0) !== (int) ($workplaceId ?? 0)) $feedback = null;
        $workers = array_values($workers);
        $assignableWorkers = \App\Services\ChecadorWeeklyScheduleService::workersWithAnyVerifiedMembership(
            $workers, array_column($dates, 'date')
        );
        $habitualDisplayDates = is_array($matrix['habitual_dates'] ?? null) ? $matrix['habitual_dates'] : [];
        $assignableHabitualWorkers = \App\Services\ChecadorWeeklyScheduleService::workersWithAnyVerifiedMembership(
            $matrix['habitual_workers'] ?? [], array_column($habitualDisplayDates, 'date')
        );
        $assignableDates = array_values(array_filter(array_column($dates, 'date'), static fn(string $date): bool => $today !== '' && $date >= $today));
        $canEditSchedules = $workplaceId !== null && !$demoMode
            && \App\Services\ChecadorWeeklyScheduleSqlWriteService::enabled()
            && (ChecadorAccessService::authorizeScheduling($workplaceId, 'editar')['allowed'] ?? false);
        $habitualWeekStart = (string) ($habitualDisplayDates[0]['date'] ?? '');
        $habitualWeekEnd = (string) ($habitualDisplayDates[6]['date'] ?? '');
        $habitualEffectiveDateMin = $habitualWeekStart !== '' && $today !== '' ? max($habitualWeekStart, $today) : $habitualWeekStart;
        $habitualEffectiveDateMax = $habitualWeekEnd;
        $canEditHabitual = $canEditSchedules && count($habitualDisplayDates) === 7
            && $habitualEffectiveDateMin !== '' && $habitualEffectiveDateMin <= $habitualEffectiveDateMax
            && $assignableHabitualWorkers !== [];
        $canAssign = $canEditSchedules && $assignableWorkers !== [] && $assignableDates !== [];
        $schedulePeriodBlocks = $period === null
            ? [] : \App\Services\ChecadorPayrollPeriodService::schedulePresentationBlocks($period);
        $selectedDateBlock = $period === null || $schedulePeriodBlocks === []
            ? 1
            : ($requestedDateBlock !== null
                ? min($requestedDateBlock, count($schedulePeriodBlocks))
                : (\App\Services\ChecadorPayrollPeriodService::blockIndexForDate($schedulePeriodBlocks, $today) ?? 1));
        if ($period !== null && $selectedDateBlock === null) {
            self::renderAccessDenied('invalid_period_selection', $workplaceId);
            return;
        }
        $legalReference = \App\Services\ChecadorLaborPolicy::referenceForDate($periodStart);
        $calendarPeriodsByDate = [];
        $resolvedCalendarPeriods = [];
        if ($workplaceId !== null && $calendarView === 'month') {
            foreach ($dates as $calendarDay) {
                $calendarDate = (string) ($calendarDay['date'] ?? '');
                if (!self::isCivilDate($calendarDate)) continue;
                $resolved = null;
                foreach ($resolvedCalendarPeriods as $knownPeriod) {
                    if ($calendarDate >= (string) ($knownPeriod['start_date'] ?? '')
                        && $calendarDate <= (string) ($knownPeriod['end_date'] ?? '')) {
                        $resolved = $knownPeriod;
                        break;
                    }
                }
                if ($resolved === null) {
                    $resolved = \App\Services\ChecadorPayrollPeriodService::currentForDate($workplaceId, $calendarDate);
                    if (is_array($resolved)) $resolvedCalendarPeriods[] = $resolved;
                }
                if (is_array($resolved)) {
                    $calendarPeriodsByDate[$calendarDate] = [
                        'year' => (int) ($resolved['year'] ?? 0), 'number' => (int) ($resolved['number'] ?? 0),
                        'type' => (string) ($resolved['type'] ?? ''), 'start_date' => (string) ($resolved['start_date'] ?? ''),
                        'end_date' => (string) ($resolved['end_date'] ?? ''),
                    ];
                }
            }
        }
        $viewData = [
                'title' => 'Programación de horarios', 'workplaces' => $workplaces,
                'selectedWorkplaceId' => $workplaceId, 'selectedWorkplaceName' => $workplaceName,
                'weekStart' => $weekStart, 'period' => $period, 'periodStart' => $periodStart,
                'periodEnd' => $periodEnd, 'periodType' => (string) ($period['type'] ?? ''),
                'calendarView' => $calendarView, 'calendarYear' => $calendarYear, 'calendarMonth' => $calendarMonth,
                'calendarPage' => $calendarPage, 'calendarPageSize' => $calendarPageSize,
                'calendarPageCount' => $calendarPageCount, 'calendarLabel' => $calendarLabel,
                'calendarPeriodsByDate' => $calendarPeriodsByDate,
                'roleReviewSummary' => $roleReviewSummary, 'roleReviewIdempotencyKey' => $roleReviewIdempotencyKey,
                'currentPayrollPeriod' => $currentPayrollPeriod, 'todayLocal' => $today,
                'periodConfiguration' => $periodConfiguration,
                'selectedDateBlock' => $selectedDateBlock ?? 1,
                'effectiveDateMin' => $effectiveDateMin, 'effectiveDateMax' => $effectiveDateMax,
                'weekDates' => $matrix['dates'], 'scheduleRows' => $matrix['workers'],
                'habitualScheduleRows' => $matrix['habitual_workers'] ?? [],
                'habitualRoleWorkers' => array_values(array_filter($workers, static fn(array $worker): bool =>
                    ($worker['has_versioned_membership'] ?? false) === true
                    && is_array($worker['versioned_verified_dates'] ?? null)
                    && $worker['versioned_verified_dates'] !== []
                )),
                'habitualReferenceRows' => $matrix['habitual_reference_workers'] ?? [],
                'habitualWeekDates' => $habitualDisplayDates,
                'assignableHabitualWorkers' => $assignableHabitualWorkers,
                'habitualEffectiveDateMin' => $habitualEffectiveDateMin,
                'habitualEffectiveDateMax' => $habitualEffectiveDateMax,
                'templates' => array_values($templates), 'templateCatalogAvailable' => $templates !== [],
                'assignableWorkers' => $assignableWorkers, 'assignableDates' => $assignableDates,
                'timezone' => $timezone, 'coverage' => $coverage,
                'rosterCoverage' => in_array($coverage, ['ready', 'demo_fixture'], true) ? 'ready' : $coverage,
                'matrixCoverage' => $errorMessage !== '' ? 'unavailable'
                    : (in_array($coverage, ['ready', 'demo_fixture'], true) ? 'ready' : 'partial'),
                'rosterMessage' => $rosterMessage, 'errorMessage' => $errorMessage, 'feedback' => $feedback,
                'canAssign' => $canAssign, 'canEditSchedules' => $canEditSchedules,
                'canEditHabitual' => $canEditHabitual, 'demoMode' => $demoMode,
                'explicitPeriodRequested' => $explicitPeriodRequested,
                'legalReference' => $legalReference,
                'dailyLimits' => \App\Services\ChecadorLaborPolicy::generalDailyReferences(),
                'links' => ['/assets/css/departamento-operativo/2-recursos-humanos/checador-schedule-calendar.css?v=20261211-1'],
                'scripts' => ['/assets/js/core/module-station-selector.js', '/assets/js/departamento-operativo/2-recursos-humanos/checador.module-station.init.js?v=20261021-1', '/assets/js/departamento-operativo/2-recursos-humanos/checador.habitual-role-batch.init.js?v=20261211-1', '/assets/js/departamento-operativo/2-recursos-humanos/checador.schedule-change.init.js?v=20261211-1', '/assets/js/departamento-operativo/2-recursos-humanos/checador.schedule-week-ui.init.js?v=20261210-7', '/assets/js/departamento-operativo/2-recursos-humanos/checador.schedule-rotation-preview.init.js?v=20261210-2', '/assets/js/departamento-operativo/2-recursos-humanos/checador.role-period-review.init.js?v=20261210-1'],
                'help' => false, 'moduleStationKey' => ChecadorAccessService::MODULE_KEY,
            ];
        if ($partialResponse) {
            ob_start();
            View::renderPartial('departamento-operativo/2-recursos-humanos/checador/schedule-week', $viewData);
            $html = (string) ob_get_clean();
            JsonResponse::send([
                'success' => true,
                'html' => $html,
                'context' => [
                    'workplace_id' => $workplaceId,
                    'period_year' => (int) ($period['year'] ?? 0),
                    'period_number' => (int) ($period['number'] ?? 0),
                    'date_block' => $selectedDateBlock ?? 1,
                    'calendar_view' => $calendarView, 'calendar_year' => $calendarYear,
                    'calendar_month' => $calendarMonth, 'calendar_page' => $calendarPage,
                    'calendar_page_size' => $calendarPageSize,
                ],
            ], 200, ['Cache-Control' => 'private, no-store']);
        }
        View::render('departamento-operativo/2-recursos-humanos/checador/schedule-week', $viewData, 'departamento-operativo');
    }

    /** Read a whole station role in Monday-grouped batches before the operator edits it. */
    public function habitualRoleBatchReadback(): void
    {
        $input = Request::all();
        $deny = static function (string $code, string $message, int $status): never {
            JsonResponse::send(['ok' => false, 'code' => $code, 'message' => $message], $status, ['Cache-Control' => 'private, no-store']);
        };
        if (!CsrfToken::validate(is_string($input['_csrf_token'] ?? null) ? trim($input['_csrf_token']) : '')) {
            $deny('csrf_invalid', 'Actualiza la página antes de consultar el rol vigente.', 419);
        }
        $allowedKeys = ['_csrf_token', 'workplace_id', 'period_year', 'period_number', 'period_start', 'period_end', 'workers'];
        if (array_diff(array_keys($input), $allowedKeys) !== []) $deny('invalid_request', 'La consulta contiene datos no admitidos.', 422);
        $user = Auth::user();
        $rawWorkplaceId = self::positiveInteger($input['workplace_id'] ?? null);
        $workplaceId = $this->requestWorkplaceId($input, true);
        if ($user === null) $deny('unauthenticated', 'La sesión ya no es válida.', 401);
        if ($workplaceId === null || $rawWorkplaceId !== $workplaceId
            || !(ChecadorAccessService::authorizeScheduling($workplaceId, 'editar')['allowed'] ?? false)) {
            $deny('permission_denied', 'No tienes autorización para consultar el rol de esta localidad.', 403);
        }
        $year = self::positiveInteger($input['period_year'] ?? null);
        $number = self::positiveInteger($input['period_number'] ?? null);
        $periodStart = is_string($input['period_start'] ?? null) ? trim($input['period_start']) : '';
        $periodEnd = is_string($input['period_end'] ?? null) ? trim($input['period_end']) : '';
        $workerInput = $input['workers'] ?? null;
        $period = $year !== null && $number !== null
            ? \App\Services\ChecadorPayrollPeriodService::byNumber($workplaceId, $year, $number) : null;
        if (!is_array($period) || (string) ($period['start_date'] ?? '') !== $periodStart
            || (string) ($period['end_date'] ?? '') !== $periodEnd || !is_array($workerInput)
            || $workerInput === [] || count($workerInput) > \App\Services\ChecadorAttendanceRosterService::MAX_ROSTER_ROWS) {
            $deny('invalid_request', 'El periodo o la lista de trabajadores no es válida.', 422);
        }
        $weekdays = ['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO', 'DOMINGO'];
        $workerStarts = [];
        $groups = [];
        foreach ($workerInput as $entry) {
            if (!is_array($entry)) $deny('invalid_request', 'Revisa la lista de trabajadores.', 422);
            $workerId = self::positiveInteger($entry['worker_id'] ?? null);
            $start = is_string($entry['effective_start_date'] ?? null) ? trim($entry['effective_start_date']) : '';
            if ($workerId === null || isset($workerStarts[$workerId]) || !self::isCivilDate($start)
                || $start < $periodStart || $start > $periodEnd) {
                $deny('invalid_request', 'Cada trabajador debe tener una fecha de inicio única dentro del periodo.', 422);
            }
            $workerStarts[$workerId] = $start;
            foreach ($weekdays as $weekday) {
                $date = \App\Services\ChecadorWeeklyScheduleService::firstWeekdayOnOrAfter($weekday, $start);
                $monday = $date === null ? null : \App\Services\ChecadorWeeklyScheduleService::monday($date);
                if ($date === null || $monday === null) $deny('invalid_request', 'No se pudieron resolver las fechas semanales.', 422);
                $groups[$monday]['dates'][$date] = true;
                $groups[$monday]['worker_ids'][$workerId] = true;
            }
        }
        if (ChecadorDailyReadService::demoModeEnabled()) {
            $deny('demo_mode', 'La demostración no consulta roles operativos.', 403);
        }

        try {
            $reader = new \App\Services\ChecadorWeeklyScheduleSqlReadService();
            $rosterService = new \App\Services\ChecadorAttendanceRosterService();
            $rosterByWeek = [];
            $assignmentsByWeek = [];
            foreach ($groups as $monday => $group) {
                $firstDate = (string) array_key_first($group['dates']);
                $timezone = $reader->timezoneForDate($workplaceId, $firstDate) ?? '';
                if (!\App\Services\ChecadorOperationalPeriod::isIanaTimezone($timezone)) {
                    $deny('timezone_unresolved', 'No se confirmó la zona horaria efectiva del periodo.', 502);
                }
                $roster = $rosterService->workersForScheduleWeek($workplaceId, (string) $monday, $timezone, false);
                if (!in_array((string) ($roster['status'] ?? ''), ['ready', 'partial', 'demo_fixture'], true)) {
                    $deny('roster_unavailable', 'No se pudo confirmar el padrón autorizado para precargar los roles.', 502);
                }
                $requestedIds = array_fill_keys(array_map('intval', array_keys($group['worker_ids'])), true);
                $matchingWorkers = [];
                foreach ($roster['workers'] ?? [] as $rosterWorker) {
                    $id = (int) ($rosterWorker['worker_id'] ?? 0);
                    if ($id > 0 && isset($requestedIds[$id])) $matchingWorkers[$id] = $rosterWorker;
                }
                $rosterByWeek[$monday] = $matchingWorkers;
                $read = $reader->readWeek($user, $workplaceId, (string) $monday, array_values($matchingWorkers));
                if (($read['ok'] ?? false) !== true) {
                    $deny('assignment_read_unavailable', 'No fue posible leer las asignaciones persistidas para precargar el rol.', 502);
                }
                $assignmentsByWeek[$monday] = $read['data']['assignments_by_worker'] ?? [];
            }

            $workers = [];
            foreach ($workerStarts as $workerId => $start) {
                $dates = [];
                $verified = [];
                $assignments = [];
                foreach ($weekdays as $weekday) {
                    $date = \App\Services\ChecadorWeeklyScheduleService::firstWeekdayOnOrAfter($weekday, $start);
                    $monday = $date === null ? '' : (\App\Services\ChecadorWeeklyScheduleService::monday($date) ?? '');
                    $dates[$weekday] = $date;
                    $rosterWorker = $rosterByWeek[$monday][$workerId] ?? null;
                    $versionedDates = is_array($rosterWorker['versioned_verified_dates'] ?? null)
                        ? $rosterWorker['versioned_verified_dates'] : [];
                    if ($date === null || !in_array($date, $versionedDates, true)) {
                        $assignments[$weekday] = ['verified' => false, 'assignment_id' => 0, 'template_id' => null];
                        continue;
                    }
                    $verified[] = $date;
                    $matches = array_values(array_filter($assignmentsByWeek[$monday][$workerId] ?? [], static function (array $assignment) use ($weekday, $date): bool {
                        if (($assignment['tipo_asignacion'] ?? '') !== 'HABITUAL'
                            || ($assignment['dia_semana'] ?? '') !== $weekday
                            || (string) ($assignment['valido_desde'] ?? '') > $date
                            || (($assignment['valido_hasta'] ?? null) !== null && $date >= (string) $assignment['valido_hasta'])) return false;
                        return (int) ($assignment['es_activo'] ?? 0) === 1
                            || (is_string($assignment['valido_hasta'] ?? null)
                                && (string) $assignment['valido_hasta'] > (string) ($assignment['valido_desde'] ?? ''));
                    }));
                    if (count($matches) > 1) {
                        $deny('assignment_conflict', 'El historial tiene varias asignaciones habituales para una fecha; no se precargó el formulario.', 409);
                    }
                    $assignment = $matches[0] ?? null;
                    $assignments[$weekday] = [
                        'verified' => true,
                        'assignment_id' => is_array($assignment) ? (int) ($assignment['id'] ?? 0) : 0,
                        'template_id' => is_array($assignment) && ($assignment['id_plantilla'] ?? null) !== null
                            ? (int) $assignment['id_plantilla'] : (is_array($assignment) ? 'REST' : null),
                    ];
                }
                $workers[(int) $workerId] = [
                    'worker_id' => (int) $workerId, 'effective_start_date' => $start,
                    'target_dates' => $dates, 'verified_dates' => $verified, 'assignments' => $assignments,
                    'complete' => count($verified) === 7,
                ];
            }
            JsonResponse::send(['ok' => true, 'context' => [
                'workplace_id' => $workplaceId, 'period_year' => $year, 'period_number' => $number,
                'period_start' => $periodStart, 'period_end' => $periodEnd,
            ], 'workers' => $workers], 200, ['Cache-Control' => 'private, no-store']);
        } catch (\Throwable) {
            $deny('assignment_read_unavailable', 'No se pudo completar la lectura de roles; no se habilitó el formulario.', 502);
        }
    }

    /** Read the seven effective weekday occurrences from canonical SQL memberships. */
    public function habitualAssignmentReadback(): void
    {
        $query = Request::query();
        $workerId = self::positiveInteger($query['worker_id'] ?? null);
        $workplaceId = $this->requestWorkplaceId($query, true);
        $weekStart = is_string($query['week_start'] ?? null) ? trim($query['week_start']) : '';
        $effectiveStart = is_string($query['effective_start_date'] ?? null) ? trim($query['effective_start_date']) : '';
        $weekDates = \App\Services\ChecadorWeeklyScheduleService::dates($weekStart);
        $user = Auth::user();
        $deny = static function (string $code, string $message, int $status): never {
            JsonResponse::send(['ok' => false, 'code' => $code, 'message' => $message], $status, ['Cache-Control' => 'private, no-store']);
        };

        if ($user === null) $deny('unauthenticated', 'La sesión ya no es válida.', 401);
        if ($workerId === null || $workplaceId === null || $weekDates === []
            || \App\Services\ChecadorWeeklyScheduleService::monday($weekStart) !== $weekStart
            || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $effectiveStart)
            || $effectiveStart < $weekStart
            || $effectiveStart > (new \DateTimeImmutable($weekStart, new \DateTimeZone('UTC')))->modify('+13 days')->format('Y-m-d')) {
            $deny('invalid_request', 'Revisa el trabajador, la estación, la semana y el inicio de vigencia.', 422);
        }
        if (ChecadorDailyReadService::demoModeEnabled()
            || !(ChecadorAccessService::authorizeScheduling($workplaceId, 'editar')['allowed'] ?? false)) {
            $deny('forbidden', 'No tienes permiso para consultar asignaciones de esta estación.', 403);
        }

        try {
            $reader = new \App\Services\ChecadorWeeklyScheduleSqlReadService();
            $timezone = $reader->timezoneForDate($workplaceId, $effectiveStart) ?? '';
            if (!\App\Services\ChecadorOperationalPeriod::isIanaTimezone($timezone)
                || !\App\Services\ChecadorWeeklyScheduleService::isCurrentOrFutureWeek($weekStart, $timezone)) {
                $deny('workplace_unavailable', 'No se pudo confirmar la estación, la zona horaria o la semana.', 502);
            }
            $attendanceRoster = new \App\Services\ChecadorAttendanceRosterService();
            $targetDates = [];
            foreach ([
                'LUNES' => 'Lunes', 'MARTES' => 'Martes', 'MIERCOLES' => 'Miércoles', 'JUEVES' => 'Jueves',
                'VIERNES' => 'Viernes', 'SABADO' => 'Sábado', 'DOMINGO' => 'Domingo',
            ] as $weekday => $label) {
                $date = \App\Services\ChecadorWeeklyScheduleService::firstWeekdayOnOrAfter($weekday, $effectiveStart);
                if ($date === null) $deny('invalid_request', 'No se pudieron calcular las siete fechas efectivas.', 422);
                $targetDates[] = ['weekday' => $weekday, 'label' => $label, 'date' => $date];
            }

            $weeks = [];
            foreach ($targetDates as $target) {
                $targetMonday = \App\Services\ChecadorWeeklyScheduleService::monday($target['date']);
                if (!isset($weeks[$targetMonday])) {
                    $weekTimezone = $reader->timezoneForDate($workplaceId, $target['date']) ?? '';
                    if (!\App\Services\ChecadorOperationalPeriod::isIanaTimezone($weekTimezone)) {
                        $deny('workplace_unavailable', 'No se confirmó la zona horaria para cada fecha efectiva.', 502);
                    }
                    $roster = $attendanceRoster->workersForScheduleWeek($workplaceId, $targetMonday, $weekTimezone, false);
                    $worker = null;
                    foreach ($roster['workers'] ?? [] as $candidate) {
                        if ((int) ($candidate['worker_id'] ?? 0) === $workerId) { $worker = $candidate; break; }
                    }
                    $weeks[$targetMonday] = ['worker' => $worker, 'read' => null];
                    if (is_array($worker)) {
                        $read = $reader->readWeek($user, $workplaceId, $targetMonday, [$worker]);
                        if (($read['ok'] ?? false) !== true) {
                            $deny('assignment_week_read_unavailable', 'No fue posible consultar las asignaciones persistidas; no se habilitó el formulario.', 502);
                        }
                        $weeks[$targetMonday]['read'] = $read;
                    }
                }
            }

            $verifiedDateSet = [];
            $existingDays = [];
            $existingDaysByDate = [];
            $replacementSources = [];
            foreach ($targetDates as $day) {
                $targetMonday = \App\Services\ChecadorWeeklyScheduleService::monday($day['date']);
                $worker = $weeks[$targetMonday]['worker'] ?? null;
                if (!is_array($worker)) continue;
                $workerVerified = is_array($worker['versioned_verified_dates'] ?? null)
                    ? array_fill_keys(array_filter($worker['versioned_verified_dates'], 'is_string'), true) : [];
                if (!isset($workerVerified[$day['date']])) continue;
                $verifiedDateSet[$day['date']] = true;
                $readRows = $weeks[$targetMonday]['read']['data']['assignments_by_worker'][$workerId] ?? [];
                $dayMatches = [];
                foreach ($readRows as $assignment) {
                    if (($assignment['tipo_asignacion'] ?? '') !== 'HABITUAL'
                        || ($assignment['dia_semana'] ?? '') !== $day['weekday']
                        || (int) ($assignment['es_activo'] ?? 0) !== 1
                        || (string) ($assignment['valido_desde'] ?? '') > $day['date']
                        || (($assignment['valido_hasta'] ?? null) !== null && $day['date'] >= (string) $assignment['valido_hasta'])) continue;
                    $dayMatches[] = $assignment;
                }
                if (count($dayMatches) > 1) {
                    $deny('assignment_conflict', 'Hay más de una asignación habitual vigente en una fecha efectiva; revisa el historial antes de continuar.', 409);
                }
                foreach ($dayMatches as $assignment) {
                    $templateId = $assignment['id_plantilla'] ?? null;
                    $existingDays[(string) $day['weekday']] = $templateId === null ? 'REST' : (string) $templateId;
                    $existingDaysByDate[(string) $day['date']] = $templateId === null ? 'REST' : (string) $templateId;
                    $replacementSources[] = [
                        'id' => (int) ($assignment['id'] ?? 0),
                        'weekday' => (string) $day['weekday'],
                        'weekday_label' => (string) $day['label'],
                        'label' => $templateId === null ? 'Descanso explícito' : 'Turno habitual',
                        'valid_from' => (string) ($assignment['valido_desde'] ?? ''),
                        'valid_to' => $assignment['valido_hasta'] ?? null,
                    ];
                }
            }
            $verifiedDates = array_keys($verifiedDateSet);

            JsonResponse::send(['ok' => true, 'data' => [
                'complete' => true,
                'read_scope' => 'EFFECTIVE_SEVEN_OCCURRENCES',
                'history_complete' => false,
                'effective_start_date' => $effectiveStart,
                'target_dates' => $targetDates,
                'existing_days' => $existingDays,
                'existing_days_by_date' => $existingDaysByDate,
                'verified_dates' => $verifiedDates,
                'habitual_complete' => count($verifiedDateSet) === 7 && count($existingDaysByDate) === 7,
                'replacement_sources' => $replacementSources,
            ]], 200, ['Cache-Control' => 'private, no-store']);
        } catch (\Throwable) {
            $deny('assignment_week_read_unavailable', 'No fue posible completar la consulta semanal; no se habilitó el formulario.', 502);
        }
    }

    /** Create one assignment through the single gated Portal3 SQL writer. */
    /** Execute only the gated Portal3 SQL writer; no HTTP fallback exists. */
    private function handleM03SqlWrite(string $operation, array $input): never
    {
        $workplaceId = $this->requestWorkplaceId($input, true);
        $rawWorkplaceId = self::positiveInteger($input['workplace_id'] ?? null);
        $weekStart = is_string($input['week_start'] ?? null) ? trim($input['week_start']) : '';
        $user = Auth::user();
        $invalidPeriod = false;
        if ($operation === 'create' && strtoupper((string) ($input['tipo_asignacion'] ?? '')) === 'TEMPORAL') {
            $invalidPeriod = !self::temporaryAssignmentMatchesPeriod($workplaceId, $input);
        }
        $result = ['ok' => false, 'error' => 'database_write_failed', 'status' => 500];
        if ($user === null) {
            $result = ['ok' => false, 'error' => 'unauthenticated', 'status' => 401];
        } elseif ($workplaceId === null || $rawWorkplaceId !== $workplaceId) {
            $result = ['ok' => false, 'error' => 'permission_denied', 'status' => 403];
        } elseif ($invalidPeriod) {
            $result = ['ok' => false, 'error' => 'invalid_period', 'status' => 422];
        } elseif (!in_array((string) ($input['confirm_action'] ?? ''), ['1', 'on'], true)) {
            $result = ['ok' => false, 'error' => 'confirmation_required', 'status' => 422];
        } elseif (!ChecadorDailyReadService::demoModeEnabled()) {
            $writer = new \App\Services\ChecadorWeeklyScheduleSqlWriteService();
            $result = match ($operation) {
                'create' => (($input['tipo_asignacion'] ?? '') === 'HABITUAL' && is_array($input['schedule'] ?? null))
                    ? $writer->createHabitualPattern($user, $input)
                    : $writer->create($user, $input),
                'close' => $writer->close($user, $input),
                'replace' => $writer->replace($user, $input),
                default => ['ok' => false, 'error' => 'invalid_operation', 'status' => 422],
            };
        } else {
            $result = ['ok' => false, 'error' => 'demo_mode', 'status' => 403];
        }
        $status = (int) ($result['status'] ?? (($result['ok'] ?? false) ? 200 : 422));
        $labels = [
            'permission_denied' => 'No tienes permiso para modificar la programación de esta localidad.',
            'worker_unavailable' => 'El trabajador no está disponible para programación.',
            'membership_unverified' => 'No se confirmó la adscripción del trabajador para toda la vigencia solicitada.',
            'membership_conflict' => 'La adscripción del trabajador es ambigua para la fecha solicitada.',
            'assignment_conflict' => 'Ya existe una asignación incompatible para ese periodo.',
            'journey_already_materialized' => 'Ya existe una jornada persistida para ese trabajador y fecha. No se modificó el horario; requiere el procedimiento autorizado de corrección o revisión de Jornada.',
            'template_not_allowed' => 'El turno no pertenece al catálogo autorizado de esta localidad.',
            'invalid_template_segments' => 'El turno no tiene segmentos laborales válidos persistidos.',
            'stale_assignment' => 'La asignación cambió desde que abriste el formulario. Actualiza la semana e inténtalo de nuevo.',
            'invalid_close_date' => 'La fecha de cierre no coincide con la vigencia de la asignación.',
            'invalid_validity' => 'La vigencia solicitada no es válida.',
            'invalid_effective_date' => 'La fecha de inicio no puede ser anterior a hoy y las ocurrencias deben quedar dentro del rango consultado.',
            'same_day_not_safe' => 'No se permiten cambios para hoy o fechas anteriores porque las jornadas o marcaciones pueden estar en proceso.',
            'timezone_unresolved' => 'No se pudo confirmar la zona horaria efectiva para la fecha solicitada.',
            'idempotency_conflict' => 'La clave de solicitud ya se usó con otros datos; vuelve a cargar el formulario.',
            'concurrent_write_busy' => 'Hay otro cambio de programación en curso. Actualiza la página antes de reintentar.',
            'readback_failed', 'readback_mismatch', 'audit_readback_failed' => 'La operación no se confirmó mediante lectura posterior; no se declara guardada.',
            'database_write_failed' => 'No fue posible guardar la programación en MariaDB; no se declara guardada.',
            'demo_mode' => 'La demostración es de consulta; no guarda asignaciones.',
            'confirmation_required' => 'Confirma la operación antes de guardar.',
            'invalid_period' => 'La fecha seleccionada no pertenece al periodo de nómina y estación consultados. Actualiza el periodo antes de guardar.',
        ];
        $error = (string) ($result['error'] ?? 'database_write_failed');
        $message = ($result['ok'] ?? false)
            ? (($result['replayed'] ?? false) ? 'Cambio ya confirmado; se recuperó la asignación persistida.' : 'Cambio confirmado mediante lectura posterior de MariaDB.')
            : ($labels[$error] ?? 'No fue posible confirmar el cambio de programación.');
        if (Request::expectsJson()) {
            JsonResponse::send([
                'ok' => (bool) ($result['ok'] ?? false), 'code' => $error, 'message' => $message,
                'workplace_id' => $workplaceId, 'assignment' => $result['assignment'] ?? null,
                'assignments' => $result['assignments'] ?? null,
                'replayed' => (bool) ($result['replayed'] ?? false),
            ], $status, ['Cache-Control' => 'private, no-store']);
        }
        Session::set('checador_schedule_feedback', [
            'type' => ($result['ok'] ?? false) ? 'success' : 'warning', 'message' => $message,
            'workplace_id' => (int) ($workplaceId ?? 0), 'week_start' => $weekStart,
        ]);
        $this->storeLegacyNavigation('checador_schedule_week_navigation', self::scheduleWeekQueryParameters($input));
        self::redirect(self::scheduleWeekHref([]));
    }

    /** A temporary write must be bound to its selected institutional period and internal Monday. */
    private static function temporaryAssignmentMatchesPeriod(?int $workplaceId, array $input): bool
    {
        $year = self::positiveInteger($input['period_year'] ?? null);
        $number = self::positiveInteger($input['period_number'] ?? null);
        $date = is_string($input['target_date'] ?? null) ? trim($input['target_date']) : '';
        $weekStart = is_string($input['week_start'] ?? null) ? trim($input['week_start']) : '';
        if ($workplaceId === null || $year === null || $number === null || !self::isCivilDate($date)) return false;
        $period = \App\Services\ChecadorPayrollPeriodService::byNumber($workplaceId, $year, $number);
        return is_array($period)
            && $date >= (string) ($period['start_date'] ?? '')
            && $date <= (string) ($period['end_date'] ?? '')
            && \App\Services\ChecadorWeeklyScheduleService::monday($date) === $weekStart;
    }

    /** Persist an initial or updated recurring role for one station in one M03 transaction. */
    public function saveHabitualRoleBatch(): void
    {
        $input = Request::all();
        $deny = static function (string $code, string $message, int $status): never {
            JsonResponse::send(['ok' => false, 'code' => $code, 'message' => $message], $status, ['Cache-Control' => 'private, no-store']);
        };
        $csrf = is_string($input['_csrf_token'] ?? null) ? trim($input['_csrf_token']) : '';
        if (!CsrfToken::validate($csrf)) $deny('csrf_invalid', 'Actualiza la página antes de guardar el rol.', 419);
        $allowedKeys = ['_csrf_token', 'workplace_id', 'period_year', 'period_number', 'period_start', 'period_end', 'mode', 'workers', 'idempotency_key', 'confirm_action'];
        if (array_diff(array_keys($input), $allowedKeys) !== []) $deny('invalid_request', 'La solicitud de programación contiene datos no admitidos.', 422);
        if (!in_array((string) ($input['confirm_action'] ?? ''), ['1', 'on'], true)) {
            $deny('confirmation_required', 'Confirma el rol antes de guardar.', 422);
        }
        $user = Auth::user();
        $rawWorkplaceId = self::positiveInteger($input['workplace_id'] ?? null);
        $workplaceId = $this->requestWorkplaceId($input, true);
        $year = self::positiveInteger($input['period_year'] ?? null);
        $number = self::positiveInteger($input['period_number'] ?? null);
        $periodStart = is_string($input['period_start'] ?? null) ? trim($input['period_start']) : '';
        $periodEnd = is_string($input['period_end'] ?? null) ? trim($input['period_end']) : '';
        if ($user === null) $deny('unauthenticated', 'La sesión ya no es válida.', 401);
        if ($workplaceId === null || $rawWorkplaceId !== $workplaceId || !is_array($input['workers'] ?? null)) {
            $deny('permission_denied', 'No tienes permiso para programar esta localidad.', 403);
        }
        $period = $year !== null && $number !== null
            ? \App\Services\ChecadorPayrollPeriodService::byNumber($workplaceId, $year, $number) : null;
        if (!is_array($period) || (string) ($period['start_date'] ?? '') !== $periodStart
            || (string) ($period['end_date'] ?? '') !== $periodEnd) {
            $deny('invalid_period', 'El periodo seleccionado ya no coincide con la localidad. Actualiza la programación.', 422);
        }
        if (ChecadorDailyReadService::demoModeEnabled()) {
            $deny('demo_mode', 'La demostración es de consulta; no guarda roles.', 403);
        }
        $result = (new \App\Services\ChecadorWeeklyScheduleSqlWriteService())->saveHabitualRoleBatch($user, $input);
        $error = (string) ($result['error'] ?? 'database_write_failed');
        $labels = [
            'permission_denied' => 'No tienes permiso para modificar la programación de esta localidad.',
            'workplace_unavailable' => 'La localidad ya no está disponible para programación.',
            'worker_unavailable' => 'Uno de los trabajadores ya no está disponible para programación.',
            'membership_unverified' => 'No se confirmó la adscripción para todas las fechas del rol.',
            'membership_conflict' => 'La adscripción es ambigua para una de las fechas del rol.',
            'assignment_conflict' => 'Hay asignaciones habituales incompatibles; no se guardó el conjunto.',
            'template_not_allowed' => 'Uno de los horarios no pertenece al catálogo autorizado de la localidad.',
            'invalid_template_segments' => 'Uno de los horarios no tiene segmentos laborales válidos.',
            'invalid_validity' => 'La vigencia de una asignación no es válida.',
            'invalid_effective_date' => 'La fecha inicial debe ser hoy o posterior y pertenecer al periodo seleccionado.',
            'same_day_not_safe' => 'No se permiten cambios para hoy o fechas anteriores porque las jornadas o marcaciones pueden estar en proceso.',
            'journey_already_materialized' => 'Ya existe una jornada persistida para una de las fechas; no se modificó el horario.',
            'timezone_unresolved' => 'No se confirmó la zona horaria efectiva de la localidad.',
            'stale_assignment' => 'La programación cambió desde que abriste el formulario. Actualiza la página e inténtalo de nuevo.',
            'idempotency_conflict' => 'La solicitud ya se usó con otros datos. Actualiza la página antes de reintentar.',
            'concurrent_write_busy' => 'Hay otro cambio de programación en curso. Espera y vuelve a cargar.',
            'readback_mismatch', 'idempotency_readback_failed' => 'La lectura posterior no confirmó el conjunto; no se declara guardado.',
            'audit_readback_failed' => 'El historial no confirmó el conjunto; no se declara guardado.',
            'database_write_failed' => 'No fue posible guardar el rol completo en MariaDB; no se declara modificado.',
            'invalid_request' => 'Revisa los trabajadores, fechas y horarios seleccionados.',
        ];
        if (($result['ok'] ?? false) !== true) {
            $status = (int) ($result['status'] ?? 422);
            JsonResponse::send(['ok' => false, 'code' => $error, 'message' => $labels[$error] ?? 'No fue posible guardar el rol.'], $status,
                ['Cache-Control' => 'private, no-store']);
        }
        $changed = ($result['changed'] ?? false) === true;
        JsonResponse::send([
            'ok' => true, 'changed' => $changed, 'replayed' => ($result['replayed'] ?? false) === true,
            'assignments' => $result['assignments'] ?? [],
            'message' => $changed
                ? 'El rol habitual quedó guardado y confirmado mediante lectura posterior.'
                : 'La programación ya coincidía; no se crearon asignaciones repetidas.',
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    /** Confirm the server-read habitual role without changing assignments. */
    public function confirmRolePeriodReview(): void
    {
        $input = Request::all();
        $deny = static function (string $code, string $message, int $status): never {
            JsonResponse::send(['ok' => false, 'code' => $code, 'message' => $message], $status, ['Cache-Control' => 'private, no-store']);
        };
        if (!CsrfToken::validate(is_string($input['_csrf_token'] ?? null) ? trim($input['_csrf_token']) : '')) {
            $deny('csrf_invalid', 'Actualiza la página antes de confirmar la revisión.', 419);
        }
        $allowedKeys = ['_csrf_token', 'workplace_id', 'period_year', 'period_number', 'period_start', 'period_end', 'cadence', 'idempotency_key', 'confirm_action'];
        if (array_diff(array_keys($input), $allowedKeys) !== []) {
            $deny('invalid_request', 'La confirmación no admite snapshots ni datos de programación del navegador.', 422);
        }
        if (!in_array((string) ($input['confirm_action'] ?? ''), ['1', 'on'], true)) {
            $deny('confirmation_required', 'Confirma que revisaste la programación mostrada.', 422);
        }
        $user = Auth::user();
        $rawWorkplaceId = self::positiveInteger($input['workplace_id'] ?? null);
        $workplaceId = $this->requestWorkplaceId($input);
        if ($user === null) $deny('unauthenticated', 'La sesión ya no es válida.', 401);
        if ($rawWorkplaceId === null || $workplaceId === null || $rawWorkplaceId !== $workplaceId) {
            $deny('permission_denied', 'No tienes autorización para revisar esta localidad.', 403);
        }

        $result = (new ChecadorPeriodRoleReviewSqlService())->confirmPeriodReview($user, [
            'workplace_id' => $workplaceId,
            'period_year' => $input['period_year'] ?? null,
            'period_number' => $input['period_number'] ?? null,
            'period_start' => $input['period_start'] ?? null,
            'period_end' => $input['period_end'] ?? null,
            'cadence' => $input['cadence'] ?? null,
            'idempotency_key' => $input['idempotency_key'] ?? null,
        ]);
        if (($result['ok'] ?? false) !== true) {
            $error = (string) ($result['error'] ?? 'database_write_failed');
            $messages = [
                'permission_denied' => 'La revisión sólo está disponible para un Encargado activo con acceso a esta localidad.',
                'invalid_request' => 'El periodo o la solicitud no son válidos. Actualiza la programación.',
                'invalid_period' => 'El periodo ya no coincide con la configuración vigente. Actualiza la programación.',
                'membership_unverified' => 'No se pudo verificar el padrón y sus adscripciones para todo el periodo; no se registró la revisión.',
                'schedule_unavailable' => 'No se pudo leer una programación completa y vigente; no se registró la revisión.',
                'snapshot_unavailable' => 'No se pudo preparar una lectura verificable del rol; no se registró la revisión.',
                'concurrent_write_busy' => 'Hay un cambio de programación en curso. Espera y vuelve a intentar.',
                'idempotency_conflict' => 'Esta solicitud ya se utilizó con otro periodo. Actualiza la página antes de reintentar.',
                'readback_mismatch' => 'La lectura posterior no confirmó la revisión; no se declara registrada.',
                'database_write_failed' => 'No se pudo registrar la revisión en el almacenamiento local.',
            ];
            $status = (int) ($result['status'] ?? 422);
            $deny($error, $messages[$error] ?? 'No fue posible confirmar la revisión.', $status);
        }
        $message = ($result['already_current'] ?? false) === true
            ? 'La programación actual ya cuenta con una confirmación vigente.'
            : (($result['replayed'] ?? false) === true
                ? 'La revisión ya estaba registrada.'
                : 'La revisión del rol quedó confirmada. No se modificaron horarios.');
        JsonResponse::send([
            'ok' => true,
            'revision' => (int) ($result['revision'] ?? 0),
            'message' => $message,
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function createScheduleAssignment(): void
    {
        $input = Request::all();
        $this->handleM03SqlWrite('create', $input);
    }

    /** Close an existing assignment through the single gated Portal3 SQL writer. */
    public function closeScheduleAssignment(): void
    {
        $input = Request::all();
        $this->handleM03SqlWrite('close', $input);
    }

    /** Atomically replace an assignment and confirm both rows through SQL. */
    public function replaceScheduleAssignment(): void
    {
        $input = Request::all();
        $this->handleM03SqlWrite('replace', $input);
    }

    /** Save a date-range temporary assignment through the existing gated M03 writer. */
    public function createTemporaryScheduleRange(): void
    {
        $input = Request::all();
        $deny = static function (string $code, string $message, int $status): never {
            JsonResponse::send(['ok' => false, 'code' => $code, 'message' => $message], $status,
                ['Cache-Control' => 'private, no-store']);
        };
        if (!CsrfToken::validate(is_string($input['_csrf_token'] ?? null) ? trim($input['_csrf_token']) : '')) {
            $deny('csrf_invalid', 'La sesión venció. Actualiza la página antes de guardar.', 419);
        }
        $allowed = ['_csrf_token', 'workplace_id', 'worker_id', 'start_date', 'end_date', 'template_id',
            'preserve_habitual_rests', 'temporary_rest_weekdays', 'motivo', 'idempotency_key', 'confirm_action'];
        if (array_diff(array_keys($input), $allowed) !== []) {
            $deny('invalid_request', 'La solicitud de cambio temporal no es válida.', 422);
        }
        if (!in_array((string) ($input['confirm_action'] ?? ''), ['1', 'on'], true)) {
            $deny('confirmation_required', 'Confirma el cambio temporal antes de guardar.', 422);
        }
        $user = Auth::user();
        $requested = self::positiveInteger($input['workplace_id'] ?? null);
        $workplaceId = $this->requestWorkplaceId($input, true);
        if ($user === null) $deny('unauthenticated', 'La sesión ya no es válida.', 401);
        if ($requested === null || $workplaceId === null || $requested !== $workplaceId) {
            $deny('permission_denied', 'No tienes autorización para modificar esta localidad.', 403);
        }
        if (ChecadorDailyReadService::demoModeEnabled()) {
            $deny('demo_mode', 'La demostración no guarda cambios de programación.', 403);
        }
        $result = (new \App\Services\ChecadorWeeklyScheduleSqlWriteService())->createTemporaryRange($user, $input);
        if (($result['ok'] ?? false) !== true) {
            $error = (string) ($result['error'] ?? 'database_write_failed');
            $messages = [
                'permission_denied' => 'No tienes permiso para modificar la programación de esta localidad.',
                'worker_unavailable' => 'El colaborador no está disponible para programación.',
                'membership_unverified' => 'No se confirmó la adscripción del colaborador para todas las fechas.',
                'membership_conflict' => 'La adscripción es ambigua en una o más fechas.',
                'assignment_conflict' => 'El intervalo coincide con otro cambio o con asignaciones incompatibles; no se guardó parcialmente.',
                'template_not_allowed' => 'El horario no pertenece al catálogo autorizado de esta localidad.',
                'invalid_template_segments' => 'El horario seleccionado no tiene segmentos laborales válidos.',
                'range_limit_exceeded' => 'El intervalo máximo es de 31 días.',
                'same_day_not_safe' => 'No se permiten cambios para hoy o fechas anteriores porque las jornadas o marcaciones pueden estar en proceso.',
                'journey_already_materialized' => 'Ya existe una jornada dentro del intervalo o junto a sus límites; no se modificó la programación.',
                'timezone_unresolved' => 'No se confirmó la zona horaria de la localidad para todas las fechas.',
                'concurrent_write_busy' => 'Hay otro cambio de programación en curso. Espera y vuelve a intentar.',
                'idempotency_conflict' => 'La solicitud ya se utilizó con otros datos. Actualiza la página antes de reintentar.',
                'readback_mismatch', 'idempotency_readback_failed' => 'La lectura posterior no confirmó todas las fechas; no se declara guardado.',
                'audit_readback_failed' => 'El historial no confirmó el cambio temporal completo.',
                'database_write_failed' => 'No se pudo guardar el intervalo completo; no se declara modificado.',
                'invalid_request' => 'Revisa el colaborador, el horario y las fechas seleccionadas.',
            ];
            $deny($error, $messages[$error] ?? 'No fue posible guardar el cambio temporal.', (int) ($result['status'] ?? 422));
        }
        $changed = ($result['changed'] ?? false) === true;
        JsonResponse::send([
            'ok' => true, 'changed' => $changed, 'replayed' => ($result['replayed'] ?? false) === true,
            'assignments' => $result['assignments'] ?? [],
            'message' => $changed
                ? 'El cambio temporal quedó guardado para todo el intervalo y se confirmó mediante lectura posterior.'
                : 'El horario habitual ya incluye esos descansos; no se duplicaron asignaciones.',
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    /** Create one immutable version-1 template through the authorized V2 contract. */
    private static function scheduleHistoryErrorMessage(?string $kind): string
    {
        return match ($kind) {
            'demo_history_unavailable' => 'El historial no está disponible en esta consulta.',
            'bad_request', 'worker_scope_mismatch' => 'Revisa el trabajador y la fecha seleccionados.',
            'api_authentication', 'api_authorization', 'schedule_history_unavailable', 'api_unavailable'
                => 'No fue posible consultar el historial para esta estación.',
            default => $kind === null ? '' : 'No fue posible consultar el historial para esta estación.',
        };
    }

    /** Read-only MVP report of raw V2 punch events. */
    public function punchReport(?string $workerIdPath = null, ?string $datePath = null): void
    {
        $this->normalizeLegacyWorkplaceUrl();
        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('Dirección de Operaciones', '/departamento-operativo');
        Breadcrumb::add('Recursos Humanos', '/departamento-operativo/recursos-humanos');
        Breadcrumb::add('Checador', '/departamento-operativo/recursos-humanos/checador');
        Breadcrumb::add('Reportes de asistencia', '');

        $navigationStateError = false;
        $navigationFields = ['workplace_id', 'worker_id', 'from_date', 'to_date', 'source_work_date', 'source_worker_id', 'period', 'year', 'month', 'capture_method', 'processing_status', 'device_id', 'export', 'dt_search', 'dt_order_direction', 'dt_order_column', 'sort'];
        if (Request::method() === 'POST') {
            $postedFilters = $this->scheduleNavigationPost($navigationFields, Request::isAjax());
            $token = $this->storePunchReportNavigationState($postedFilters);
            $redirect = '/departamento-operativo/recursos-humanos/checador/reporte?state=' . rawurlencode($token);
            if (!headers_sent()) {
                header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
                header('Pragma: no-cache');
                header('Expires: 0');
            }
            if (Request::isAjax()) {
                JsonResponse::send(['success' => true, 'redirect' => $redirect], 200, [
                    'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0',
                    'Pragma' => 'no-cache', 'Expires' => '0',
                ]);
            }
            self::redirect($redirect);
        }

        $query = Request::query();
        if ($workerIdPath !== null || $datePath !== null) {
            if (self::positiveInteger($workerIdPath) === null || !is_string($datePath) || !self::isCivilDate($datePath)) {
                self::renderAccessDenied('invalid_station_selection', null); return;
            }
            $query = ['worker_id' => $workerIdPath, 'from_date' => $datePath, 'to_date' => $datePath,
                'source_work_date' => $datePath, 'source_worker_id' => $workerIdPath];
        }
        if (array_key_exists('state', $query)) {
            $token = is_string($query['state']) ? $query['state'] : '';
            $restored = $this->loadPunchReportNavigationState($token);
            if ($restored === null || count($query) !== 1) {
                $query = [];
                $navigationStateError = true;
            } else {
                $query = $restored;
            }
        } elseif ($query !== []) {
            $safeQuery = array_intersect_key($query, array_flip($navigationFields));
            if ($safeQuery !== []) {
                $token = $this->storePunchReportNavigationState($safeQuery);
                self::redirect('/departamento-operativo/recursos-humanos/checador/reporte?state=' . rawurlencode($token));
            }
            self::redirect('/departamento-operativo/recursos-humanos/checador/reporte');
        } elseif (Request::method() === 'GET') {
            $legacy = Session::get('checador_punch_report_navigation');
            if (is_array($legacy)) {
                Session::remove('checador_punch_report_navigation');
                $token = $this->storePunchReportNavigationState($legacy);
                self::redirect('/departamento-operativo/recursos-humanos/checador/reporte?state=' . rawurlencode($token));
            }
        }
        if (array_key_exists('_invalid_navigation_value', $query)) {
            $query = [];
            $navigationStateError = true;
        }
        $requestedWorkplace = null;
        $fromDate = is_string($query['from_date'] ?? null) ? trim($query['from_date']) : '';
        $toDate = is_string($query['to_date'] ?? null) ? trim($query['to_date']) : '';
        $workerIdInvalidType = array_key_exists('worker_id', $query) && !is_string($query['worker_id']);
        $workerIdInput = is_string($query['worker_id'] ?? null) ? trim($query['worker_id']) : '';
        $workerId = $workerIdInput === '' ? null : self::positiveInteger($workerIdInput);
        $captureMethodInput = is_string($query['capture_method'] ?? null) ? trim($query['capture_method']) : '';
        $processingStatusInput = is_string($query['processing_status'] ?? null) ? trim($query['processing_status']) : '';
        $deviceInput = is_string($query['device_id'] ?? null) ? trim($query['device_id']) : '';
        $deviceId = $deviceInput === '' ? null : self::positiveInteger($deviceInput);
        $deviceOptions = [];
        $sourceWorkDateCandidate = is_string($query['source_work_date'] ?? null) ? trim($query['source_work_date']) : '';
        $sourceWorkerCandidate = self::positiveInteger($query['source_worker_id'] ?? null);
        $sort = ($query['dt_order_direction'] ?? $query['sort'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        $tableSearch = is_string($query['dt_search'] ?? null) ? trim($query['dt_search']) : '';
        $tableOrderColumn = self::nonNegativeInteger($query['dt_order_column'] ?? 1) ?? 1;
        if (!in_array($tableOrderColumn, [1, 2, 3, 4, 5, 6], true)) {
            $tableOrderColumn = 1;
        }
        $exportCsv = ($query['export'] ?? '') === 'csv';

        // Resolve the full server-authorized list first so the user can change
        // stations without ever widening the locally enforced scope.
        $access = ChecadorAccessService::authorize(null);
        if (!($access['allowed'] ?? false)) {
            self::renderAccessDenied((string) ($access['reason'] ?? 'authorization_lookup_failed'), $requestedWorkplace);
            return;
        }
        $workplaces = $access['workplaces'];
        $requestedWorkplace = $this->requestWorkplaceId($query);
        if ($requestedWorkplace === null) {
            self::renderAccessDenied('requested_station_out_of_scope', $requestedWorkplace);
            return;
        }
        $sourceContextValid = $requestedWorkplace !== null && self::isCivilDate($sourceWorkDateCandidate);
        $sourceWorkplaceId = $sourceContextValid ? $requestedWorkplace : null;
        $sourceWorkDate = $sourceContextValid ? $sourceWorkDateCandidate : '';
        $sourceWorkerId = $sourceContextValid ? $sourceWorkerCandidate : null;
        $selectedWorkplaceForView = $requestedWorkplace;
        if ($selectedWorkplaceForView !== null) {
            $selectedAccess = ChecadorAccessService::authorize($selectedWorkplaceForView);
            if (!($selectedAccess['allowed'] ?? false)) {
                self::renderAccessDenied((string) ($selectedAccess['reason'] ?? 'requested_station_out_of_scope'), $selectedWorkplaceForView);
                return;
            }
            if (!ModuleStationService::setChecadorWorkplaceContext($selectedWorkplaceForView)) {
                self::renderAccessDenied('requested_station_out_of_scope', $selectedWorkplaceForView);
                return;
            }
        }
        $requestedWorkplace = $selectedWorkplaceForView;
        if ($sourceWorkplaceId !== null && $selectedWorkplaceForView !== $sourceWorkplaceId) {
            $sourceWorkplaceId = null;
            $sourceWorkDate = '';
            $sourceWorkerId = null;
        }
        $selectedWorkerForView = array_key_exists('worker_id', $query)
            ? $workerIdInput
            : ($sourceWorkerId === null ? '' : (string) $sourceWorkerId);
        if (!array_key_exists('worker_id', $query) && $sourceWorkerId !== null) {
            $workerId = $sourceWorkerId;
            $workerIdInput = (string) $sourceWorkerId;
        }

        $nowUtc = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $periodInput = is_string($query['period'] ?? null) ? trim($query['period']) : '';
        $periodYearInput = self::positiveInteger($query['year'] ?? null);
        $periodMonthInput = self::positiveInteger($query['month'] ?? null);
        $periodError = false;
        $periodTimezoneError = false;
        $periodPreset = 'custom';
        $periodLabel = 'Rango personalizado (fecha local)';
        $periodYear = (int) $nowUtc->format('Y');
        $periodMonth = (int) $nowUtc->format('n');
        $hasExplicitDateRange = $fromDate !== '' || $toDate !== '';
        if (!$hasExplicitDateRange && $selectedWorkplaceForView !== null && !$navigationStateError) {
            $localToday = (new ChecadorRawPunchReadService())->currentLocalDate($selectedWorkplaceForView);
            if (!($localToday['ok'] ?? false)) {
                $periodError = true;
                $periodTimezoneError = true;
            } else {
                $nowUtc = new \DateTimeImmutable($localToday['date'] . ' 00:00:00', new \DateTimeZone('UTC'));
                $periodYear = (int)$nowUtc->format('Y');
                $periodMonth = (int)$nowUtc->format('n');
            }
            $currentUserForPeriod = Auth::user();
            if (!$periodError && $periodInput === '') {
                $alignedPeriod = (new \App\Services\ChecadorIntegralReportSqlReadService())->resolvePeriod(
                    $selectedWorkplaceForView,
                    ['mode' => 'weekly', 'anchor_date' => $nowUtc->format('Y-m-d')]
                );
                if (($alignedPeriod['ok'] ?? false) === true
                    && is_string($alignedPeriod['start_date'] ?? null)
                    && is_string($alignedPeriod['end_date'] ?? null)) {
                    $periodPreset = 'custom';
                    $fromDate = $alignedPeriod['start_date'];
                    $toDate = $alignedPeriod['end_date'];
                    $periodLabel = (string) ($alignedPeriod['label'] ?? 'Periodo semanal') . ' (fecha local de captura)';
                    $periodYear = (int) ($alignedPeriod['year'] ?? $periodYear);
                    $periodMonth = (int) ($alignedPeriod['month'] ?? $periodMonth);
                } else {
                    $periodPreset = (int) ($currentUserForPeriod->id_puesto ?? 0) === 13 ? 'month' : 'today';
                    $periodRange = ChecadorOperationalPeriod::reportRange($periodPreset, $nowUtc, $periodYearInput, $periodMonthInput);
                    if ($periodRange === null) {
                        $periodError = true;
                    } else {
                        $fromDate = $periodRange['from_date'];
                        $toDate = $periodRange['to_date'];
                        $periodLabel = str_replace('UTC', 'fecha local', $periodRange['label']);
                        $periodYear = $periodRange['year'];
                        $periodMonth = $periodRange['month'];
                    }
                }
            } else {
                $periodPreset = $periodInput !== ''
                    ? $periodInput
                    : ((int) ($currentUserForPeriod->id_puesto ?? 0) === 13 ? 'month' : 'today');
                if ($periodError || !in_array($periodPreset, ['today', 'last7', 'month', 'year'], true)) {
                    $periodError = true;
                } else {
                    $periodRange = ChecadorOperationalPeriod::reportRange(
                        $periodPreset,
                        $nowUtc,
                        $periodYearInput,
                        $periodMonthInput
                    );
                    if ($periodRange === null) {
                        $periodError = true;
                    } else {
                        $fromDate = $periodRange['from_date'];
                        $toDate = $periodRange['to_date'];
                        $periodLabel = str_replace('UTC', 'fecha local', $periodRange['label']);
                        $periodYear = $periodRange['year'];
                        $periodMonth = $periodRange['month'];
                    }
                }
            }
        } elseif ($hasExplicitDateRange) {
            $periodPreset = 'custom';
        }
        $periodUiPreset = $periodPreset;
        if ($hasExplicitDateRange && $periodInput === 'year') {
            $specificYear = self::positiveInteger($query['year'] ?? null);
            $specificMonth = self::positiveInteger($query['month'] ?? null);
            if ($specificYear !== null && $specificMonth !== null && $specificMonth <= 12) {
                $periodUiPreset = 'year';
                $periodYear = $specificYear;
                $periodMonth = $specificMonth;
            }
        }

        $yearSegmentLinks = [];
        if (!$periodError && $selectedWorkplaceForView !== null && $periodPreset === 'year') {
            $currentMonthInYear = (int) $nowUtc->format('n');
            $monthLabels = [1 => 'Ene', 2 => 'Feb', 3 => 'Mar', 4 => 'Abr', 5 => 'May', 6 => 'Jun',
                7 => 'Jul', 8 => 'Ago', 9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Dic'];
            for ($monthNumber = 1; $monthNumber <= $currentMonthInYear; $monthNumber++) {
                $yearSegmentLinks[] = [
                    'month' => $monthNumber,
                    'label' => $monthLabels[$monthNumber],
                    'url' => '/departamento-operativo/recursos-humanos/checador/reporte?'
                        . http_build_query([
                            'period' => 'year',
                            'year' => $periodYear,
                            'month' => $monthNumber,
                        ]),
                ];
            }
        }

        $state = 'idle';
        $stateMessage = '';
        $selectedWorkerOption = null;
        $selectedWorkerError = $workerIdInvalidType ? 'bad_request' : null;
        $events = [];
        $pagination = null;
        $selectedWorkplaceName = '';
        foreach ($workplaces as $workplace) {
            if ((int) ($workplace['id'] ?? 0) === $selectedWorkplaceForView) {
                $selectedWorkplaceName = (string) ($workplace['nombre'] ?? '');
                break;
            }
        }

        $requestedRangeTooLong = false;
        if (self::isCivilDate($fromDate) && self::isCivilDate($toDate) && $fromDate <= $toDate) {
            $rangeStart = \DateTimeImmutable::createFromFormat('!Y-m-d', $fromDate, new \DateTimeZone('UTC'));
            $rangeEnd = \DateTimeImmutable::createFromFormat('!Y-m-d', $toDate, new \DateTimeZone('UTC'));
            $requestedRangeTooLong = $rangeStart !== false && $rangeEnd !== false && $rangeStart->diff($rangeEnd)->days > 30;
        }

        if ($selectedWorkerForView !== '' && !$requestedRangeTooLong) {
            $selectedWorkerId = self::positiveInteger($selectedWorkerForView);
            if ($selectedWorkerId === null || $requestedWorkplace === null) {
                $selectedWorkerError = 'worker_scope_mismatch';
            } else {
                $roster = self::punchReportAuthorizedRoster($requestedWorkplace, $selectedWorkerId, $fromDate === $toDate ? $fromDate : null);
                $selectedWorkerLookup = ($roster['ok'] ?? false)
                    ? (new ChecadorRawPunchReadService())->findReportWorker(
                        $requestedWorkplace,
                        $roster['worker_ids'],
                        $selectedWorkerId
                    )
                    : ['ok' => false, 'error' => ['kind' => 'database_unavailable']];
                if (($selectedWorkerLookup['ok'] ?? false) === true) {
                    $selectedWorkerOption = $selectedWorkerLookup['worker'];
                } else {
                    $selectedWorkerError = (string) ($selectedWorkerLookup['error']['kind'] ?? 'database_unavailable');
                }
            }
        }

        // A daily-screen source context may preselect station/worker, but only
        // explicit UTC date criteria or export initiate a raw SQL read.
        $hasAnyFilter = !$navigationStateError && ($fromDate !== '' || $toDate !== '' || $workerIdInput !== ''
            || $captureMethodInput !== '' || $processingStatusInput !== '' || $exportCsv || $periodError);
        if ($requestedRangeTooLong) {
            $state = 'error';
            $stateMessage = 'El rango excede el límite de 31 días locales. Acorta el periodo antes de consultar.';
        } elseif ($selectedWorkerError !== null) {
            $state = 'error';
            $stateMessage = $selectedWorkerError === 'worker_scope_mismatch'
                ? 'El colaborador seleccionado no está disponible en esta localidad.'
                : 'No se pudo confirmar el colaborador seleccionado. Inténtalo nuevamente.';
        } elseif ($hasAnyFilter) {
            if ($periodError) {
                $state = 'error';
                $stateMessage = $periodTimezoneError
                    ? 'No se pudo resolver la zona horaria histórica de la localidad.'
                    : 'El periodo solicitado no es válido. El año en curso se consulta por segmentos mensuales y no permite seleccionar meses futuros.';
            } elseif ($requestedWorkplace === null
                || !self::isCivilDate($fromDate)
                || !self::isCivilDate($toDate)
                || $fromDate > $toDate
                || ($workerIdInput !== '' && $workerId === null)
                || (array_key_exists('device_id', $query) && !is_string($query['device_id']))
                || ($deviceInput !== '' && $deviceId === null)
                || ($captureMethodInput !== '' && !in_array($captureMethodInput, ChecadorRawPunchReadService::CAPTURE_METHOD_FILTERS, true))
                || ($processingStatusInput !== '' && !in_array($processingStatusInput, ChecadorRawPunchReadService::PROCESSING_STATUS_FILTERS, true))) {
                $state = 'error';
                $stateMessage = 'Selecciona una estación autorizada, un rango de fechas válido y filtros reconocidos.';
            } else {
                $user = Auth::user();
                if (!$user) {
                    $state = 'error';
                    $stateMessage = 'La sesión ya no es válida. Inicia sesión nuevamente.';
                } else {
                    try {
                        $utc = new \DateTimeZone('UTC');
                        $fromBoundary = \DateTimeImmutable::createFromFormat('!Y-m-d', $fromDate, $utc);
                        $toBoundary = \DateTimeImmutable::createFromFormat('!Y-m-d', $toDate, $utc);
                        if ($fromBoundary === false || $toBoundary === false) {
                            $state = 'error';
                            $stateMessage = 'El rango de fechas locales no es válido.';
                        } else {
                            $reader = new ChecadorRawPunchReadService();
                            $localContext = $reader->localReportContext($requestedWorkplace, $fromDate, $toDate);
                            if (!($localContext['ok'] ?? false)) {
                                $contextKind = (string) ($localContext['error']['kind'] ?? 'database_unavailable');
                                throw new \RuntimeException($contextKind);
                            }
                            $localIntervals = $localContext['intervals'];
                            $deviceOptions = $localContext['devices'];
                            if ($deviceId !== null && !in_array($deviceId, array_map(static fn(array $device): int => (int)$device['id'], $deviceOptions), true)) throw new \RuntimeException('device_scope_mismatch');
                            $fromUtc = $localIntervals[0][0];
                            $toUtc = $localIntervals[count($localIntervals)-1][1];
                            if ($exportCsv) {
                                // Re-resolve current scope and effective download grant at export time.
                                $downloadAccess = ChecadorAccessService::authorize($requestedWorkplace);
                                if (!($downloadAccess['allowed'] ?? false)) {
                                    self::renderAccessDenied((string) ($downloadAccess['reason'] ?? 'requested_station_out_of_scope'), $requestedWorkplace);
                                    return;
                                }
                                if (empty($downloadAccess['descargar'])) {
                                    self::renderAccessDenied('download_denied', $requestedWorkplace);
                                    return;
                                }
                            }

                            if (!$exportCsv) {
                                // The DataTable reads through the authorized JSON endpoint only.
                                $state = 'success';
                            } else {
                                $reader = new ChecadorRawPunchReadService();
                                $result = $reader->readDataTablePage(
                                    $requestedWorkplace,
                                    $fromUtc,
                                    $toUtc,
                                    $workerId,
                                    0,
                                    100,
                                    $tableSearch,
                                    $tableOrderColumn,
                                    $sort,
                                    $selectedWorkplaceName,
                                    $captureMethodInput,
                                    $processingStatusInput,
                                    $localIntervals,
                                    $deviceId
                                );
                                if (!($result['ok'] ?? false)) {
                                    $kind = (string) ($result['error']['kind'] ?? 'database_unavailable');
                                    if ($kind === 'station_scope_mismatch') {
                                        self::renderAccessDenied($kind, $requestedWorkplace);
                                        return;
                                    }
                                    [$state, $stateMessage] = self::punchReportError($kind);
                                } elseif (($result['records_filtered'] ?? 0) > ChecadorRawPunchReadService::MAX_EXPORT_RECORDS) {
                                    $state = 'error';
                                    $stateMessage = 'El archivo supera el límite seguro de 100,000 filas. Reduce el rango o ajusta la búsqueda.';
                                } else {
                                    self::streamPunchReportDataTableCsv(
                                        $reader,
                                        $result,
                                        $requestedWorkplace,
                                        $selectedWorkplaceName,
                                        $fromUtc,
                                        $toUtc,
                                        $workerId,
                                        $tableSearch,
                                        $tableOrderColumn,
                                        $sort,
                                        $captureMethodInput,
                                        $processingStatusInput,
                                        $localIntervals,
                                        $deviceId
                                    );
                                    return;
                                }
                            }
                        }
                    } catch (\Throwable $exception) {
                        $state = 'error';
                        $stateMessage = match ($exception->getMessage()) {
                            'device_scope_mismatch' => 'El dispositivo no pertenece a las marcaciones autorizadas de esta localidad y periodo.',
                            'timezone_unresolved' => 'No existe una configuración histórica verificable de zona horaria para todas las fechas seleccionadas. No se aplicó una zona horaria sustituta.',
                            'station_mapping_unavailable' => 'No se pudo confirmar la correspondencia autorizada de la localidad.',
                            default => 'No fue posible consultar la configuración horaria histórica o las marcaciones. El resultado no se interpreta como vacío.',
                        };
                    }
                }
            }
        }

        if ($navigationStateError) {
            $state = 'error';
            $stateMessage = 'La selección del reporte venció o no es válida. Vuelve a consultar el periodo.';
        }

        header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');
        View::render(
            'departamento-operativo/2-recursos-humanos/checador/punch-report',
            [
                'title' => 'Reportes de asistencia',
            'demoMode' => false,
                'moduleStationKey' => ChecadorAccessService::MODULE_KEY,
                'workplaces' => $workplaces,
                'selectedWorkplaceId' => $selectedWorkplaceForView,
                'selectedWorkplaceName' => $selectedWorkplaceName,
                'fromDate' => $fromDate,
                'toDate' => $toDate,
                'workerId' => $selectedWorkerForView,
                'selectedWorkerOption' => $selectedWorkerOption,
                'captureMethod' => $captureMethodInput,
                'deviceId' => $deviceId,
                'deviceOptions' => $deviceOptions,
                'processingStatus' => $processingStatusInput,
                'captureMethodOptions' => array_combine(
                    ChecadorRawPunchReadService::CAPTURE_METHOD_FILTERS,
                    array_map([ChecadorPresentationFormatter::class, 'captureMethodLabel'], ChecadorRawPunchReadService::CAPTURE_METHOD_FILTERS)
                ),
                'processingStatusOptions' => array_combine(
                    ChecadorRawPunchReadService::PROCESSING_STATUS_FILTERS,
                    array_map([ChecadorPresentationFormatter::class, 'processingStatusLabel'], ChecadorRawPunchReadService::PROCESSING_STATUS_FILTERS)
                ),
                'sourceWorkplaceId' => $sourceWorkplaceId,
                'sourceWorkDate' => $sourceWorkDate,
                'sourceWorkerId' => $sourceWorkerId,
                'selectedPerPage' => 25,
                'sort' => $sort,
                'tableSearch' => $tableSearch,
                'tableOrderColumn' => $tableOrderColumn,
                'periodPreset' => $periodPreset,
                'periodUiPreset' => $periodUiPreset,
                'periodLabel' => $periodLabel,
                'periodYear' => $periodYear,
                'periodMonth' => $periodMonth,
                'yearSegmentLinks' => $yearSegmentLinks,
                'events' => $events,
                'pagination' => $pagination,
                'canDownload' => !empty($access['descargar']),
                'state' => $state,
                'stateMessage' => $stateMessage,
                'links' => [
                    '/assets/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css',
                    '/assets/libs/select2/dist/css/select2.min.css',
                    '/assets/css/checador-punch-report.css?v=20261106-1',
                ],
                'scripts' => [
                    '/assets/js/vendor.min.js',
                    '/assets/libs/select2/dist/js/select2.full.min.js',
                    '/assets/js/core/module-station-selector.js',
                    '/assets/js/departamento-operativo/2-recursos-humanos/checador.module-station.init.js?v=20261113-2',
                    '/assets/js/departamento-operativo/2-recursos-humanos/checador.filters.init.js?v=20261202-weekly-1',
                    '/assets/libs/datatables.net/js/jquery.dataTables.min.js',
                    '/assets/js/departamento-operativo/2-recursos-humanos/checador.datatable.init.js?v=20261209-nav01',
                    '/assets/js/departamento-operativo/2-recursos-humanos/checador.integral-report.init.js?v=20261209-rep01',
                ],
                'help' => false,
            ],
            'departamento-operativo'
        );
    }

    /** Search the authorized active roster and historical punch identities by worker name. */
    public function punchReportWorkers(): void
    {
        if (!Auth::check() || Auth::user() === null) {
            JsonResponse::send(['results' => [], 'pagination' => ['more' => false]], 401, ['Cache-Control' => 'private, no-store']);
        }
        $access = ChecadorAccessService::authorize(null);
        if (empty($access['allowed'])) {
            JsonResponse::send(['results' => [], 'pagination' => ['more' => false]], 403, ['Cache-Control' => 'private, no-store']);
        }
        $context = ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY);
        $localityId = self::positiveInteger($context['id_depto'] ?? $context['id_estacion'] ?? null);
        if ($localityId === null || empty(ChecadorAccessService::authorize($localityId)['allowed'])) {
            JsonResponse::send(['results' => [], 'pagination' => ['more' => false]], 403, ['Cache-Control' => 'private, no-store']);
        }

        $query = Request::query();
        $term = is_string($query['term'] ?? null) ? trim($query['term']) : '';
        $page = self::positiveInteger($query['page'] ?? 1) ?? 1;
        $workerId = array_key_exists('worker_id', $query) ? self::positiveInteger($query['worker_id']) : null;
        $roster = self::punchReportAuthorizedRoster($localityId);
        if (!($roster['ok'] ?? false)) {
            JsonResponse::send(['results' => [], 'pagination' => ['more' => false]], 503, ['Cache-Control' => 'private, no-store']);
        }
        $reader = new ChecadorRawPunchReadService();
        if (array_key_exists('worker_id', $query)) {
            if ($workerId === null) {
                JsonResponse::send(['results' => [], 'pagination' => ['more' => false]], 422, ['Cache-Control' => 'private, no-store']);
            }
            $found = $reader->findReportWorker($localityId, $roster['worker_ids'], $workerId);
            if (!($found['ok'] ?? false)) {
                $kind = (string) ($found['error']['kind'] ?? 'database_unavailable');
                $status = $kind === 'worker_scope_mismatch' ? 403 : 503;
                JsonResponse::send(['results' => [], 'pagination' => ['more' => false]], $status, ['Cache-Control' => 'private, no-store']);
            }
            JsonResponse::send([
                'results' => [['id' => $found['worker']['id'], 'text' => $found['worker']['text']]],
                'pagination' => ['more' => false],
            ], 200, ['Cache-Control' => 'private, no-store']);
        }
        $result = $reader->searchReportWorkers($localityId, $roster['worker_ids'], $term, $page);
        if (!($result['ok'] ?? false)) {
            $kind = (string) ($result['error']['kind'] ?? 'database_unavailable');
            $status = $kind === 'bad_request' ? 422 : 503;
            JsonResponse::send(['results' => [], 'pagination' => ['more' => false]], $status, ['Cache-Control' => 'private, no-store']);
        }
        JsonResponse::send([
            'results' => $result['workers'],
            'pagination' => ['more' => (bool) $result['more']],
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    /** DataTables endpoint; each request re-resolves the user and station scope. */
    public function punchReportData(): void
    {
        $query = Request::query();
        $draw = self::nonNegativeInteger($query['draw'] ?? null);
        if ($draw === null) {
            self::punchReportJsonError(422, 'La solicitud de la tabla no es válida.', 0);
        }

        $submittedWorkplace = array_key_exists('workplace_id', $query)
            ? self::positiveInteger($query['workplace_id'])
            : null;
        $fromDate = is_string($query['from_date'] ?? null) ? trim($query['from_date']) : '';
        $toDate = is_string($query['to_date'] ?? null) ? trim($query['to_date']) : '';
        $workerInput = is_string($query['worker_id'] ?? null) ? trim($query['worker_id']) : '';
        $workerId = $workerInput === '' ? null : self::positiveInteger($workerInput);
        $captureMethod = is_string($query['capture_method'] ?? null) ? trim($query['capture_method']) : '';
        $processingStatus = is_string($query['processing_status'] ?? null) ? trim($query['processing_status']) : '';
        $deviceInput = is_string($query['device_id'] ?? null) ? trim($query['device_id']) : '';
        $deviceId = $deviceInput === '' ? null : self::positiveInteger($deviceInput);
        $start = self::nonNegativeInteger($query['start'] ?? null);
        $length = self::positiveInteger($query['length'] ?? null);
        $searchInput = $query['search'] ?? [];
        $search = is_array($searchInput) && is_string($searchInput['value'] ?? null)
            ? trim($searchInput['value'])
            : '';
        $regexSearch = is_array($searchInput)
            && (($searchInput['regex'] ?? false) === true || ($searchInput['regex'] ?? null) === 'true');
        $orderInput = $query['order'] ?? [];
        $order = is_array($orderInput) ? ($orderInput[0] ?? null) : null;
        $orderColumn = is_array($order) ? self::nonNegativeInteger($order['column'] ?? null) : 1;
        $direction = is_array($order) ? ($order['dir'] ?? null) : ($query['dt_order_direction'] ?? 'asc');

        if (!Auth::check() || Auth::user() === null) {
            self::punchReportJsonError(401, 'La sesión no está disponible. Inicia sesión nuevamente.', $draw);
        }
        $access = ChecadorAccessService::authorize(null);
        if (!($access['allowed'] ?? false)) {
            self::punchReportJsonError(403, 'No tienes acceso al reporte de marcaciones.', $draw);
        }
        $context = ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY);
        $requestedWorkplace = self::positiveInteger($context['id_depto'] ?? $context['id_estacion'] ?? null);
        if ($requestedWorkplace === null
            || (array_key_exists('workplace_id', $query) && $submittedWorkplace !== $requestedWorkplace)) {
            self::punchReportJsonError(403, 'La estación no coincide con el contexto autorizado de la sesión.', $draw);
        }
        $selectedWorkplace = null;
        foreach ($access['workplaces'] ?? [] as $workplace) {
            if ((int) ($workplace['id'] ?? 0) === $requestedWorkplace) {
                $selectedWorkplace = $workplace;
                break;
            }
        }
        if ($requestedWorkplace === null || $selectedWorkplace === null
            || empty(ChecadorAccessService::authorize($requestedWorkplace)['allowed'])) {
            self::punchReportJsonError(403, 'La estación solicitada no está autorizada.', $draw);
        }

        if (!self::isCivilDate($fromDate)
            || !self::isCivilDate($toDate)
            || $fromDate > $toDate
            || (array_key_exists('worker_id', $query) && !is_string($query['worker_id']))
            || ($workerInput !== '' && $workerId === null)
            || (array_key_exists('device_id', $query) && !is_string($query['device_id']))
            || ($deviceInput !== '' && $deviceId === null)
            || $start === null
            || $length === null
            || !in_array($length, ChecadorRawPunchReadService::DATATABLE_PAGE_SIZES, true)
            || (preg_match_all('/./us', $search, $unused) === false)
            || preg_match_all('/./us', $search, $unused) > 100
            || $regexSearch
            || $orderColumn === null
            || !in_array($orderColumn, [1, 2, 3, 4, 5, 6], true)
            || ($captureMethod !== '' && !in_array($captureMethod, ChecadorRawPunchReadService::CAPTURE_METHOD_FILTERS, true))
            || ($processingStatus !== '' && !in_array($processingStatus, ChecadorRawPunchReadService::PROCESSING_STATUS_FILTERS, true))
            || !in_array($direction, ['asc', 'desc'], true)) {
            self::punchReportJsonError(422, 'Revisa la estación, el rango de fechas y los filtros de la tabla.', $draw);
        }

        $utc = new \DateTimeZone('UTC');
        $fromBoundary = \DateTimeImmutable::createFromFormat('!Y-m-d', $fromDate, $utc);
        $toBoundary = \DateTimeImmutable::createFromFormat('!Y-m-d', $toDate, $utc);
        if ($fromBoundary === false || $toBoundary === false) {
            self::punchReportJsonError(422, 'El rango de fechas locales no es válido.', $draw);
        }
        if ((int)$fromBoundary->diff($toBoundary)->days > 30) self::punchReportJsonError(422, 'El rango excede 31 días locales.', $draw);
        $reader = new ChecadorRawPunchReadService();
        $localContext = $reader->localReportContext($requestedWorkplace, $fromDate, $toDate);
        if (!($localContext['ok'] ?? false)) self::punchReportJsonError(503, 'No se pudo resolver la zona horaria histórica de la localidad.', $draw);
        $localIntervals = $localContext['intervals'];
        if ($deviceId !== null && !in_array($deviceId, array_map(static fn(array $device): int => (int)$device['id'], $localContext['devices']), true)) self::punchReportJsonError(403, 'El dispositivo no pertenece a esta localidad y periodo.', $draw);
        $fromUtc = $localIntervals[0][0];
        $toUtc = $localIntervals[count($localIntervals)-1][1];

        if ($workerId !== null) {
            $roster = self::punchReportAuthorizedRoster($requestedWorkplace, $workerId, $fromDate === $toDate ? $fromDate : null);
            $workerScope = ($roster['ok'] ?? false)
                ? (new ChecadorRawPunchReadService())->findReportWorker(
                    $requestedWorkplace,
                    $roster['worker_ids'],
                    $workerId
                )
                : ['ok' => false, 'error' => ['kind' => 'database_unavailable']];
            if (!($workerScope['ok'] ?? false)) {
                $kind = (string) ($workerScope['error']['kind'] ?? 'database_unavailable');
                self::punchReportJsonError(
                    $kind === 'worker_scope_mismatch' ? 403 : 503,
                    $kind === 'worker_scope_mismatch'
                        ? 'El colaborador seleccionado no está disponible en esta localidad.'
                        : 'No se pudo confirmar el colaborador seleccionado.',
                    $draw
                );
            }
        }

        $result = $reader->readDataTablePage(
            $requestedWorkplace,
            $fromUtc,
            $toUtc,
            $workerId,
            $start,
            $length,
            $search,
            $orderColumn,
            $direction,
            (string) ($selectedWorkplace['nombre'] ?? ''),
            $captureMethod,
            $processingStatus,
            $localIntervals,
            $deviceId
        );
        if (!($result['ok'] ?? false)) {
            $kind = (string) ($result['error']['kind'] ?? 'database_unavailable');
            $status = match ($kind) {
                'bad_request' => 422,
                'station_scope_mismatch' => 403,
                default => 503,
            };
            $message = $kind === 'database_unavailable'
                ? 'La consulta no está disponible; no se interpreta como ausencia de marcaciones.'
                : ($status === 403 ? 'La estación solicitada no está autorizada.' : 'Revisa los filtros de la tabla.');
            self::punchReportJsonError($status, $message, $draw);
        }

        $workplaceName = (string) ($selectedWorkplace['nombre'] ?? 'Estación no disponible');
        $rows = [];
        foreach (self::preparePunchReportRows($result['events']) as $event) {
            $resolvedWorkerId = $event['id_personal_resuelto'] ?? null;
            $occurredUtc = $event['ocurrido_at_utc'] === null ? null : (string) $event['ocurrido_at_utc'];
            $receivedUtc = (string) ($event['recibido_at_utc'] ?? '');
            $rows[] = [
                'station' => $workplaceName,
                'received_at_utc' => $receivedUtc,
                'event_time_display' => $occurredUtc !== null
                    ? $occurredUtc . ' UTC'
                    : ($receivedUtc !== '' ? $receivedUtc . ' UTC' : 'No disponible'),
                'occurrence_available' => $occurredUtc !== null,
                'local_capture' => $event['local_capture'] ?? ['status' => 'unavailable'],
                'j1_classification' => $event['j1_classification'] ?? 'unavailable',
                'collaborator' => (string) ($event['collaborator_display'] ?? ChecadorPresentationFormatter::collaboratorLabel($resolvedWorkerId)),
                'capture_method' => ChecadorPresentationFormatter::captureMethodLabel($event['metodo_captura'] ?? null),
                'processing_status' => ChecadorPresentationFormatter::processingStatusLabel($event['processing_status'] ?? null),
                'processing_status_class' => ChecadorPresentationFormatter::processingStatusBadgeClass($event['processing_status'] ?? null),
                'event_uuid' => (string) ($event['event_uuid'] ?? ''),
                'device' => isset($event['id_dispositivo']) ? 'Dispositivo ' . (int) $event['id_dispositivo'] : 'No disponible',
                'source_timestamp_raw' => (string) ($event['source_timestamp_raw'] ?? ''),
                'source_timezone_reported' => (string) ($event['source_timezone_reported'] ?? ''),
                'ocurrido_at_utc' => $occurredUtc,
                'recibido_at_utc_detail' => (string) ($event['recibido_at_utc'] ?? ''),
                'processing_explanation' => ChecadorPresentationFormatter::processingStatusExplanation($event['processing_status'] ?? null),
                'integrity' => ChecadorPresentationFormatter::integrityLabel(),
            ];
        }

        JsonResponse::send([
            'draw' => $draw,
            'recordsTotal' => (int) $result['records_total'],
            'recordsFiltered' => (int) $result['records_filtered'],
            'data' => $rows,
        ]);
    }

    /**
     * Resolve current employees from the canonical attendance roster. The
     * returned worker IDs are canonical op_rh_personal.id values and are
     * re-evaluated on each Select2, report, and CSV request.
     *
     * @return array{ok:bool,worker_ids?:list<int>,status?:string}
     */
    private static function punchReportAuthorizedRoster(int $localityId, ?int $candidateWorker = null, ?string $date = null): array
    {
        $timezone = trim((string) ($_ENV['APP_TIMEZONE'] ?? getenv('APP_TIMEZONE') ?: ''));
        if (!ChecadorOperationalPeriod::isIanaTimezone($timezone)) {
            $timezone = 'UTC';
        }
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->setTimezone(new \DateTimeZone($timezone))
            ->format('Y-m-d');
        $roster = (new \App\Services\ChecadorAttendanceRosterService())
            ->workersForAttendanceFilter($localityId, $today, null, false);
        $status = (string) ($roster['status'] ?? 'unavailable');
        if (!in_array($status, ['ready', 'current_roster_only'], true)) {
            return ['ok' => false, 'status' => $status];
        }
        $workerIds = [];
        foreach ($roster['workers'] ?? [] as $worker) {
            $workerId = (int) ($worker['worker_id'] ?? 0);
            if ($workerId > 0) {
                $workerIds[] = $workerId;
            }
        }
        if ($candidateWorker !== null && $candidateWorker > 0 && is_string($date) && self::isCivilDate($date)
            && !in_array($candidateWorker, $workerIds, true)) {
            $coverage = (new \App\Services\ChecadorDailyAttendanceSqlReadService())->readPersistedCoverageForDate($localityId, $date, [$localityId], $candidateWorker);
            $effective = $coverage['data']['by_worker'][$candidateWorker] ?? null;
            if (($coverage['ok'] ?? false) && is_array($effective) && ($effective['status'] ?? '') === 'authorized'
                && (int) ($effective['effective_workplace_id'] ?? 0) === $localityId
                && (int) ($effective['worker_id'] ?? 0) === $candidateWorker) $workerIds[] = $candidateWorker;
        }
        return ['ok' => true, 'worker_ids' => array_values(array_unique($workerIds)), 'status' => $status];
    }

    /** Informational, strictly read-only comparison with payroll period references. */
    public function payrollComparison(): void
    {
        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('Dirección de Operaciones', '/departamento-operativo');
        Breadcrumb::add('Recursos Humanos', '/departamento-operativo/recursos-humanos');
        Breadcrumb::add('Checador', '/departamento-operativo/recursos-humanos/checador');
        Breadcrumb::add('Nómina y asistencia', '');

        $navigation = $this->readOnlyNavigation(['workplace_id', 'worker_id', 'year', 'period_type', 'period_number', 'compare', 'load_roster']);
        $query = $navigation['filters'];
        $navigationStateRestored = $navigation['restored'];
        if (Request::method() === 'GET' && !$navigationStateRestored && $query !== []) {
            $this->storeLegacyNavigation('checador_payroll_navigation', array_intersect_key($query,
                array_flip(['workplace_id', 'worker_id', 'year', 'period_type', 'period_number', 'compare', 'load_roster'])));
            self::redirect('/departamento-operativo/recursos-humanos/checador/comparacion-nomina');
        }
        if (Request::method() === 'GET' && !$navigationStateRestored) {
            $legacy = Session::get('checador_payroll_navigation');
            if (is_array($legacy)) {
                Session::remove('checador_payroll_navigation');
                $token = $this->storeChecadorNavigationState(Request::uri(), $legacy);
                self::redirect(Request::uri() . '?nav_state=' . rawurlencode($token));
            }
        }
        $hasExplicitWorkplace = array_key_exists('workplace_id', $query);
        $workplaceInput = $query['workplace_id'] ?? null;
        $workplaceId = self::positiveInteger($workplaceInput);
        $workplaceInvalid = $hasExplicitWorkplace && $workplaceInput !== '' && $workplaceId === null;
        $comparisonReader = new ChecadorPayrollComparisonReadService();
        $combinedScope = $workplaceInvalid
            ? ['allowed' => false, 'reason' => 'invalid_locality']
            : $comparisonReader->authorization(null);
        if (empty($combinedScope['allowed'])) {
            http_response_code(403);
            View::renderPartial('errors/403');
            return;
        }
        if (!$hasExplicitWorkplace) {
            $context = ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY);
            $workplaceId = self::positiveInteger($context['id_depto'] ?? $context['id_estacion'] ?? null);
        }

        $authorization = $workplaceInvalid
            ? ['allowed' => false, 'reason' => 'invalid_locality']
            : ($workplaceId === null ? $combinedScope : $comparisonReader->authorization($workplaceId));
        if (empty($authorization['allowed'])) {
            http_response_code(403);
            View::renderPartial('errors/403');
            return;
        }

        $periodType = $workplaceId !== null && RecibosNominaService::esSemanal($workplaceId) ? 'week' : 'fortnight';
        $defaultPayrollPeriod = null;
        if ($workplaceId !== null) {
            $localTodayForPayroll = (new \DateTimeImmutable('now', new \DateTimeZone('America/Mexico_City')))->format('Y-m-d');
            $defaultPayrollPeriod = \App\Services\ChecadorPayrollPeriodService::currentForDate($workplaceId, $localTodayForPayroll);
        }
        $yearFilter = is_string($query['year'] ?? null) && preg_match('/\\A20[0-9]{2}\\z/', $query['year'])
            ? (int) $query['year'] : ($defaultPayrollPeriod !== null ? (int) $defaultPayrollPeriod['year'] : null);
        $numberFilter = self::positiveInteger($query['period_number'] ?? null)
            ?? ($defaultPayrollPeriod !== null ? (int) $defaultPayrollPeriod['number'] : null);
        $rosterPeriod = $workplaceId !== null && $yearFilter !== null && $numberFilter !== null
            ? ChecadorPayrollComparisonReadService::resolvePeriod($workplaceId, $yearFilter, $periodType, $numberFilter)
            : null;
        $rosterOptions = $workplaceId === null
            ? ['status' => 'unavailable', 'workers' => [], 'message' => 'Selecciona una localidad autorizada.']
            : $comparisonReader->workerOptions(
                $workplaceId,
                $rosterPeriod['start_date'] ?? null,
                $rosterPeriod['end_date'] ?? null
            );

        $result = null;
        $errorMessage = '';
        if (($query['load_roster'] ?? null) === '1') {
            if ($yearFilter === null || $numberFilter === null) {
                $errorMessage = 'Indica año y periodo para cargar el padrón histórico correspondiente.';
            } elseif ($rosterPeriod === null) {
                $errorMessage = 'El año o periodo no corresponde a la regla semanal o quincenal de esta localidad.';
            }
        }
        $hasCompareRequest = ($query['compare'] ?? null) === '1';
        if ($hasCompareRequest) {
            $result = $comparisonReader->compare(array_merge($query, ['workplace_id' => $workplaceId]));
            if (empty($result['ok'])) {
                $errorKind = (string) ($result['error']['kind'] ?? '');
                if ($errorKind === 'worker_not_available' && ($rosterOptions['status'] ?? '') === 'unavailable') {
                    $errorMessage = 'No existe padrón histórico versionado verificable para el periodo seleccionado. Consulta el periodo vigente o un periodo con historial de adscripción confirmado.';
                } else {
                    $errorMessage = match ($errorKind) {
                        'filters_required' => 'Selecciona trabajador, año y periodo para consultar.',
                        'invalid_period' => 'El periodo no corresponde al tipo configurado para la localidad o está fuera de rango.',
                        'worker_not_available' => 'El trabajador no está disponible en la localidad autorizada para el periodo consultado.',
                        'forbidden' => 'No se pudo autorizar la consulta simultáneamente para Checador y Nómina.',
                        default => 'No fue posible validar la consulta solicitada.',
                    };
                }
            }
        }

        $workplaceMap = [];
        foreach ($authorization['workplaces'] ?? [] as $workplace) {
            $workplaceMap[(int) $workplace['id']] = (string) $workplace['nombre'];
        }
        $selectedWorkplaceName = $workplaceId !== null ? ($workplaceMap[$workplaceId] ?? '') : '';

        $checadorDownloadAccess = $workplaceId !== null ? ChecadorAccessService::authorize($workplaceId) : ['descargar' => false];

        View::render(
            'departamento-operativo/2-recursos-humanos/checador/payroll-comparison',
            [
                'title' => 'Nómina y asistencia',
                'moduleStationKey' => ChecadorAccessService::MODULE_KEY,
                'workplaces' => $authorization['workplaces'] ?? [],
                'selectedWorkplaceId' => $workplaceId,
                'selectedWorkplaceName' => $selectedWorkplaceName,
                'periodType' => $periodType,
                'canDownload' => !empty($checadorDownloadAccess['descargar']),
                'workerOptions' => $rosterOptions['workers'] ?? [],
                'workerOptionsStatus' => $rosterOptions['status'] ?? 'unavailable',
                'workerOptionsMessage' => $rosterOptions['message'] ?? '',
                'rosterOnly' => ($query['load_roster'] ?? null) === '1',
                'filters' => [
                    'worker_id' => is_string($query['worker_id'] ?? null) ? trim($query['worker_id']) : '',
                    'year' => is_string($query['year'] ?? null) && trim($query['year']) !== ''
                        ? trim($query['year'])
                        : ($yearFilter !== null ? (string) $yearFilter : (string) date('Y')),
                    'period_number' => is_string($query['period_number'] ?? null) && trim($query['period_number']) !== ''
                        ? trim($query['period_number'])
                        : ($numberFilter !== null ? (string) $numberFilter : ''),
                ],
                'comparison' => is_array($result['data'] ?? null) ? $result['data'] : null,
                'errorMessage' => $errorMessage,
                'demoMode' => ChecadorDailyReadService::demoModeEnabled(),
                'links' => [
                    '/assets/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css',
                    '/assets/libs/select2/dist/css/select2.min.css',
                    '/assets/css/select2-modal.css',
                ],
                'scripts' => [
                    '/assets/js/vendor.min.js',
                    '/assets/js/core/module-station-selector.js',
                    '/assets/libs/select2/dist/js/select2.full.min.js',
                    '/assets/libs/select2/dist/js/i18n/es.js',
                    '/assets/libs/datatables.net/js/jquery.dataTables.min.js',
                    '/assets/js/departamento-operativo/2-recursos-humanos/checador.module-station.init.js?v=20261120-payroll-1',
                    '/assets/js/departamento-operativo/2-recursos-humanos/checador.payroll-comparison.init.js?v=20261201-9',
                    '/assets/js/departamento-operativo/2-recursos-humanos/checador.payroll-consolidated.init.js?v=20261209-nom01',
                ],
            ],
            'departamento-operativo'
        );
    }

    public function lifecycleResolve(string $uuidIncidencia): void
    {
        $this->handleLifecycle($uuidIncidencia, 'resolve');
    }

    public function lifecycleAuthorize(string $uuidIncidencia): void
    {
        $this->handleLifecycle($uuidIncidencia, 'authorize');
    }

    public function lifecycleReject(string $uuidIncidencia): void
    {
        $this->handleLifecycle($uuidIncidencia, 'reject');
    }

    public function lifecycleRevoke(string $uuidIncidencia): void
    {
        $this->handleLifecycle($uuidIncidencia, 'revoke');
    }

    public function createIncidenceRevision(string $uuidIncidencia): void
    {
        $input = Request::all();
        $workplaceId = self::positiveInteger($input['workplace_id'] ?? null);
        $expectedRevision = self::positiveInteger($input['expected_current_revision'] ?? null);
        $reason = is_string($input['reason'] ?? null) ? trim((string) $input['reason']) : '';
        $evidence = is_string($input['evidence_reference'] ?? null) ? trim((string) $input['evidence_reference']) : '';
        $startDate = is_string($input['start_date'] ?? null) && trim((string) $input['start_date']) !== ''
            ? trim((string) $input['start_date']) : null;
        $endDate = is_string($input['end_date'] ?? null) && trim((string) $input['end_date']) !== ''
            ? trim((string) $input['end_date']) : null;
        $contextToken = $input['incidence_context_token'] ?? null;
        $actionContext = null;
        $finish = static function (bool $ok, string $message) use (&$actionContext): void {
            if (self::isM06AjaxMutation()) self::respondM06Mutation($ok, $message);
            if (is_array($actionContext)) self::renderM06ActionReturn($actionContext, $message, $ok ? 'success' : 'error');
            else self::renderM06ContextHandoff([], $message, 'error');
        };
        $csrf = trim((string) ($input['_csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
        if (!\App\Core\CsrfToken::validate($csrf)) {
            $finish(false, 'La sesión del formulario venció. Actualiza la página antes de continuar.');
            return;
        }
        if ($workplaceId === null || $expectedRevision === null || !preg_match('/\A[0-9a-fA-F-]{36}\z/D', $uuidIncidencia)
            || $reason === '' || strlen($reason) > 2000 || preg_match('//u', $reason) !== 1 || mb_strlen($evidence, 'UTF-8') > 100
            || (string) ($input['confirm_action'] ?? '') !== '1'
            || (($startDate === null) !== ($endDate === null))) {
            $finish(false, 'La revisión requiere motivo, datos válidos y confirmación explícita.');
            return;
        }
        $actor = Auth::user();
        if (!$actor) {
            $finish(false, 'La sesión ya no es válida. Inicia sesión nuevamente.');
            return;
        }
        $matchedContext = self::readM06ContextIncidence($actor, $workplaceId, $uuidIncidencia, $contextToken);
        if ($matchedContext === null) {
            $message = 'La incidencia ya no coincide con esta consulta. No se aplicó el cambio; vuelve a consultar el registro correcto.';
            if (self::isM06AjaxMutation()) self::respondM06Mutation(false, $message);
            self::renderM06ContextHandoff([], $message, 'error');
            return;
        }
        $actionContext = $matchedContext['context'];
        if ($startDate !== null && ($actionContext['origin'] ?? '') === 'individual'
            && !($startDate <= (string) $actionContext['date'] && (string) $actionContext['date'] <= (string) $endDate)) {
            $finish(false, 'El periodo de la corrección no incluye la fecha consultada. No se aplicó el cambio.');
            return;
        }
        $result = self::m06AdministrativeIncidenceSqlService()->appendRevision(
            $actor, $workplaceId, $uuidIncidencia, $expectedRevision, $reason,
            $evidence === '' ? null : $evidence, $startDate, $endDate
        );
        if (!($result['ok'] ?? false)) {
            $finish(false, self::m06WriteErrorMessage((string) ($result['error'] ?? 'sql_write_failed')));
            return;
        }
        $finish(true, !empty($result['data']['replayed'])
            ? 'Esta corrección ya estaba registrada.'
            : 'Los datos de la incidencia se actualizaron correctamente.');
    }

    private static function temporaryDirectCandidates(\App\Models\Usuario $user, int $locality): array
    {
        try {
            $access = ChecadorAccessService::authorizeTemporaryAccess($locality, 'editar');
            if (empty($access['allowed'])) return ['ok'=>false,'items'=>[]];
            $reader = new ChecadorDailyAttendanceSqlReadService();
            $day = $reader->resolveCurrentLocalDay($locality, [$locality]);
            if (empty($day['ok'])) return ['ok'=>false,'items'=>[]];
            $date = (string)($day['data']['local_date'] ?? '');
            $timezone = (string)($day['data']['timezone'] ?? '');
            if (!self::isCivilDate($date) || !ChecadorOperationalPeriod::isIanaTimezone($timezone)) return ['ok'=>false,'items'=>[]];
            $roster = (new ChecadorAttendanceRosterService())->workersForAttendanceFilter($locality, $date, $timezone, false);
            if (!in_array($roster['status'] ?? '', ['ready','partial','current_roster_only'], true)) return ['ok'=>false,'items'=>[]];
            $profiles = [];
            foreach ($roster['workers'] ?? [] as $profile) {
                $id = self::positiveInteger($profile['worker_id'] ?? null);
                if ($id !== null) $profiles[$id] = $profile;
            }
            $coverage = $reader->readPersistedCoverageForDate($locality, $date, [$locality], null);
            if (empty($coverage['ok'])) return ['ok'=>false,'items'=>[]];
            foreach ($coverage['data']['by_worker'] ?? [] as $id => $item) {
                if (($item['status'] ?? '') !== 'authorized' || (int)($item['effective_workplace_id'] ?? 0) !== $locality) {
                    unset($profiles[(int)$id]); continue;
                }
                $profile = $item['worker_profile'] ?? [];
                if ((int)($profile['worker_id'] ?? 0) === (int)$id && (int)$id > 0) $profiles[(int)$id] = $profile;
            }
            return (new \App\Services\ChecadorTemporaryAccessSqlService())->directCandidates($user, $locality, $profiles);
        } catch (\Throwable) { return ['ok'=>false,'items'=>[]]; }
    }

    /** Same-origin JSON response: do not put a new PIN in session, redirect URLs or logs. */
    public function temporaryAccessDirect(): void
    {
        $headers = ['Cache-Control'=>'private, no-store, no-cache, must-revalidate, max-age=0','Pragma'=>'no-cache','Expires'=>'0'];
        $fail = static function (string $message, int $status) use ($headers): never {
            JsonResponse::send(['ok'=>false,'message'=>$message], $status, $headers); exit;
        };
        $input = Request::all();
        $user = Auth::user();
        $locality = self::positiveInteger($input['workplace_id'] ?? null);
        $pair = is_string($input['candidate'] ?? null) ? $input['candidate'] : '';
        $uuid = is_string($input['request_uuid'] ?? null) ? $input['request_uuid'] : '';
        $reason = is_string($input['reason'] ?? null) ? $input['reason'] : '';
        $alertUuid = $input['alert_uuid'] ?? null;
        if (!$user) $fail('Inicia sesión nuevamente.', 401);
        if (!is_string($input['_csrf_token'] ?? null) || !CsrfToken::validate($input['_csrf_token'])) $fail('Actualiza la página antes de continuar.', 419);
        if ($locality === null || !preg_match('/\A([1-9][0-9]*):([1-9][0-9]*)\z/D', $pair, $matches)
            || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $uuid)
            || ($alertUuid !== null && (!is_string($alertUuid) || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $alertUuid)))
            || !in_array($reason, ['FINGERPRINT_NOT_RECOGNIZED','FINGERPRINT_INJURY','FINGERPRINT_NOT_ENROLLED','OTHER'], true)) $fail('Selecciona un colaborador, dispositivo y motivo válidos.', 400);
        $auth = ChecadorAccessService::authorizeTemporaryAccess($locality, 'editar');
        if (empty($auth['allowed']) || (int)($auth['permissions']['leer'] ?? 0) !== 1) $fail('No tienes permisos para esta estación.', 403);
        $writerMode = \App\Services\ChecadorTemporaryAccessSqlService::writerMode();
        if (ChecadorDailyReadService::demoModeEnabled()) $fail('La emisión de PIN no está habilitada durante la demostración.', 403);
        if (!in_array($writerMode, ['API', 'PORTAL3'], true)) $fail('La emisión de PIN no está habilitada.', 403);
        if ($writerMode === 'API' && !ChecadorDailyReadService::temporaryAccessApiPostOperationsEnabled()) {
            $fail('La emisión de PIN no está habilitada.', 403);
        }
        // Alert-origin authorizations have a separate API-owned atomic link
        // operation. The SQL direct issuer is deliberately not a fallback.
        if ($writerMode === 'PORTAL3' && $alertUuid !== null) {
            $fail('La autorización de alertas requiere el modo API.', 409);
        }
        $workerId = (int)$matches[1]; $deviceId = (int)$matches[2];
        $selected = null;
        if ($writerMode === 'API') {
            $candidates = self::temporaryDirectCandidates($user, $locality);
            if (empty($candidates['ok'])) $fail('No se pudo verificar el padrón de la estación.', 503);
            foreach ($candidates['items'] as $item) {
                if ($item['worker_id'] === $workerId && $item['device_id'] === $deviceId) { $selected = $item; break; }
            }
            if ($selected === null) $fail('El colaborador o dispositivo ya no está disponible en esta estación.', 403);
        }
        if ($alertUuid !== null && !self::temporaryAlertOpenInLocality($user, $locality, $deviceId, $alertUuid)) $fail('La alerta no está disponible en esta estación. Actualiza la lista.', 409);
        if ($writerMode === 'PORTAL3') {
            try {
                $result = (new \App\Services\ChecadorTemporaryAccessSqlService())
                    ->issueDirectAuthorization($user, $locality, $deviceId, $workerId, $uuid, $reason);
            } catch (\Throwable) {
                $result = ['ok'=>false,'error'=>['kind'=>'issuance_unavailable']];
            }
        } else {
            try { $result = (new ChecadorDailyReadService())->temporaryAccessDirect($user, $deviceId, $workerId, $uuid, $reason, $alertUuid); }
            catch (\Throwable) { $result = ['ok'=>false,'error'=>['status'=>503]]; }
        }
        if (empty($result['ok'])) {
            if ($writerMode === 'PORTAL3') {
                $kind = (string) ($result['error']['kind'] ?? 'issuance_unavailable');
                [$status, $message] = match ($kind) {
                    'invalid_payload' => [400, 'Selecciona un colaborador, dispositivo y motivo válidos.'],
                    'not_authorized' => [403, 'No se autorizó la emisión para este colaborador en esta estación.'],
                    'active_authorization_conflict', 'idempotency_conflict', 'pin_already_issued_not_retrievable' =>
                        [409, 'No se puede emitir o recuperar el PIN. Consulta el historial antes de generar otro.'],
                    'capacity_limit' => [429, 'Se alcanzó el límite temporal de emisiones.'],
                    default => [503, 'No se pudo confirmar la emisión. Consulta el historial antes de generar otro.'],
                };
                $fail($message, $status);
            }
            $status = (int)($result['error']['status'] ?? 503);
            $message = match ($status) {
                400 => 'Solicitud inválida.', 401,403 => 'El API no autorizó la emisión para este colaborador.',
                409 => 'No se puede emitir o recuperar el PIN. Consulta el historial antes de generar otro.',
                429 => 'Se alcanzó el límite temporal de emisiones.',
                default => 'No se pudo confirmar la emisión. Consulta el historial antes de generar otro.',
            };
            $fail($message, in_array($status,[400,401,403,409,429],true) ? $status : 503);
        }
        $workerName = is_array($selected) ? (string) ($selected['worker_name'] ?? '') : '';
        if ($writerMode === 'PORTAL3') {
            try {
                $workerName = (string) (\Illuminate\Database\Capsule\Manager::connection('default')
                    ->table('op_rh_personal')->where('id', $workerId)->where('estado', 1)->value('nombre_completo') ?? '');
            } catch (\Throwable) {
                $workerName = '';
            }
        }
        JsonResponse::send(['ok'=>true,'data'=>$result['data'],'worker_name'=>$workerName], 201, $headers);
    }

    private static function temporaryAlertOpenInLocality(\App\Models\Usuario $user, int $locality, int $deviceId, string $alertUuid): bool
    {
        $alerts = (new \App\Services\ChecadorTemporaryAccessSqlService())->openAlertsForLocality($user, $locality);
        if (empty($alerts['ok'])) return false;
        foreach ($alerts['items'] as $alert) {
            if ((int)$alert['device_id'] === $deviceId && (string)$alert['alert_uuid'] === $alertUuid) return true;
        }
        return false;
    }

    public function temporaryAccessAlertDecision(): void
    {
        $input = Request::all();
        $user = Auth::user();
        $locality = self::positiveInteger($input['workplace_id'] ?? null);
        $device = self::positiveInteger($input['device_id'] ?? null);
        $alert = is_string($input['alert_uuid'] ?? null) ? $input['alert_uuid'] : '';
        $action = is_string($input['decision'] ?? null) ? $input['decision'] : '';
        $redirect = '/departamento-operativo/recursos-humanos/checador/acceso-temporal?' . http_build_query(['workplace_id'=>$locality]);
        $finish = static function (bool $ok, string $message) use ($user,$locality,$redirect): never {
            if ($user && $locality !== null) Session::set('checador_temporary_access_feedback', [
                'user_id'=>(int)$user->id,'workplace_id'=>$locality,'type'=>$ok?'success':'error','message'=>$message,
            ]);
            self::redirect($redirect);
        };
        if (!$user || $locality === null || $device === null || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D',$alert)
            || !in_array($action,['reject','cancel'],true) || ($input['confirm_action'] ?? '') !== '1'
            || !is_string($input['_csrf_token'] ?? null) || !CsrfToken::validate($input['_csrf_token'])) $finish(false,'La acción no es válida. Actualiza la página.');
        $auth = ChecadorAccessService::authorizeTemporaryAccess($locality,'editar');
        if (empty($auth['allowed']) || (int)($auth['permissions']['leer'] ?? 0) !== 1
            || ChecadorDailyReadService::demoModeEnabled() || !ChecadorDailyReadService::temporaryAccessApiPostOperationsEnabled()
            || \App\Services\ChecadorTemporaryAccessSqlService::writerMode() !== 'API'
            || !self::temporaryAlertOpenInLocality($user,$locality,$device,$alert)) $finish(false,'La alerta no está disponible para esta estación.');
        try { $result = (new ChecadorDailyReadService())->temporaryAccessAlertDecision($user,$device,$alert,$action); }
        catch (\Throwable) { $result = ['ok'=>false]; }
        $ok = ($result['ok'] ?? false) === true;
        $finish($ok,$ok?($action==='reject'?'Alerta rechazada.':'Alerta cancelada.'):'No se pudo confirmar la acción. Actualiza la lista.');
    }

    public function temporaryAccessAuthorize(string $requestUuid): void
    {
        $this->handleTemporaryAccessAction($requestUuid, 'authorize');
    }

    public function temporaryAccessReject(string $requestUuid): void
    {
        $this->handleTemporaryAccessAction($requestUuid, 'reject');
    }

    public function temporaryAccessCancel(string $requestUuid): void
    {
        $this->handleTemporaryAccessAction($requestUuid, 'cancel');
    }

    private function handleTemporaryAccessAction(string $requestUuid, string $action): void
    {
        $input = Request::all();
        $workplaceId = self::positiveInteger($input['workplace_id'] ?? null);
        $date = is_string($input['date'] ?? null) ? trim($input['date']) : '';
        $workerId = self::positiveInteger($input['worker_id'] ?? null);
        $requestUuid = strtolower(trim($requestUuid));
        $historyCancellation = $action === 'cancel' && ($input['history_cancel'] ?? null) === '1';
        $redirectParams = array_filter([
            'workplace_id' => $workplaceId,
            'date' => self::isCivilDate($date) ? $date : null,
            'worker_id' => $workerId,
        ], static fn(mixed $value): bool => $value !== null && $value !== '');
        if ($historyCancellation) {
            foreach (['status', 'search', 'worker_id', 'from', 'to', 'sort', 'direction', 'page', 'table_search', 'table_start', 'table_length', 'table_order', 'table_direction'] as $key) {
                $value = $input['history_'.$key] ?? null;
                if (is_string($value) && $value !== '' && strlen($value) <= 100) $redirectParams['history_'.$key] = $value;
            }
        }
        $redirect = '/departamento-operativo/recursos-humanos/checador/acceso-temporal?' . http_build_query($redirectParams);
        $user = Auth::user();
        $feedback = static function (string $type, string $message, array $extra = []) use ($user, $workplaceId, $action, $historyCancellation): void {
            Session::set('checador_temporary_access_feedback', array_merge([
                'user_id' => (int) ($user->id ?? 0),
                'workplace_id' => $workplaceId,
                'action' => $action,
                'return_to_history' => $historyCancellation,
                'type' => $type,
                'message' => $message,
            ], $extra));
        };

        if (!in_array($action, ['authorize', 'reject', 'cancel'], true)
            || $workplaceId === null
            || !preg_match('/\\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\\z/i', $requestUuid)
            || (string) ($input['confirm_action'] ?? '') !== '1'
            || !is_string($input['_csrf_token'] ?? null) || !CsrfToken::validate($input['_csrf_token'])) {
            $feedback('error', 'La acción de acceso temporal no es válida o requiere confirmación explícita.');
            self::redirect($redirect);
        }

        $authorization = ChecadorAccessService::authorizeTemporaryAccess($workplaceId, 'editar');
        if (empty($authorization['allowed']) || (int) ($authorization['permissions']['leer'] ?? 0) !== 1) {
            $feedback('error', 'No tienes permisos efectivos de lectura y edición del Checador para esta estación.');
            self::redirect($redirect);
        }
        if (!$user) {
            $feedback('error', 'La sesión ya no es válida. Inicia sesión nuevamente.');
            self::redirect($redirect);
        }
        if (ChecadorDailyReadService::demoModeEnabled()) {
            $feedback('error', 'El modo demostración no simula solicitudes, PIN ni acciones de acceso temporal.');
            self::redirect($redirect);
        }
        $writerMode = \App\Services\ChecadorTemporaryAccessSqlService::writerMode();
        if (!in_array($writerMode, ['API', 'PORTAL3'], true)) {
            $feedback('error', 'El modo de operación del acceso temporal no está disponible.');
            self::redirect($redirect);
        }
        if ($writerMode === 'API' && !ChecadorDailyReadService::temporaryAccessApiPostOperationsEnabled()) {
            $feedback('error', 'Las acciones reales de acceso temporal están deshabilitadas hasta validar el ambiente, la autenticación y los permisos del servicio.');
            self::redirect($redirect);
        }

        $cancelMarker = Session::get('checador_temporary_access_cancelable');
        $temporaryAccessRecoveryMarker = $action === 'cancel'
            && is_array($cancelMarker)
            && strtolower((string) ($cancelMarker['request_uuid'] ?? '')) === $requestUuid
            && (int) ($cancelMarker['user_id'] ?? 0) === (int) $user->id
            && (int) ($cancelMarker['workplace_id'] ?? 0) === $workplaceId
            && (int) ($cancelMarker['expires_at'] ?? 0) > time();

        $sqlReader = new \App\Services\ChecadorTemporaryAccessSqlService();
        try {
            $queue = $sqlReader->listForLocality($user, $workplaceId);
        } catch (\Throwable) {
            $queue = ['ok' => false, 'error' => ['kind' => 'sql_unavailable', 'status' => 503]];
        }
        if (($queue['ok'] ?? false) !== true) {
            $feedback('error', 'No fue posible verificar que la solicitud pertenezca a la cola y al centro seleccionado. No se ejecutó la acción.');
            self::redirect($redirect);
        }
        $pendingInSelectedWorkplace = false;
        $temporaryWorkerName = null;
        foreach ($queue['requests'] as $request) {
            if (strtolower((string) ($request['request_uuid'] ?? '')) === $requestUuid
                && ChecadorAccessService::temporaryAccessRequestBelongsToLocality(
                    self::positiveInteger($request['id_estacion'] ?? null),
                    $workplaceId
                )) {
                $pendingInSelectedWorkplace = true;
                $temporaryWorkerName = (string) ($request['nombre_trabajador'] ?? '');
                break;
            }
        }
        $activeDirectCancellation = $action === 'cancel'
            && $sqlReader->activeAuthorizationBelongsToLocality($user, $workplaceId, $requestUuid);
        if (!$pendingInSelectedWorkplace && !$temporaryAccessRecoveryMarker && !$activeDirectCancellation) {
            $feedback('error', 'La solicitud ya no está pendiente o no pertenece al centro autorizado. Actualiza la cola.');
            self::redirect($redirect);
        }

        if ($action === 'authorize') {
            // If the API commits authorization but the response is lost, keep
            // only the scoped UUID so the supervisor can cancel without
            // replaying authorization or exposing a possibly lost PIN.
            $queuedExpiry = null;
            foreach ($queue['requests'] as $request) {
                if (strtolower((string) ($request['request_uuid'] ?? '')) === $requestUuid
                    && ChecadorAccessService::temporaryAccessRequestBelongsToLocality(
                        self::positiveInteger($request['id_estacion'] ?? null),
                        $workplaceId
                    )) {
                    try {
                        $queuedExpiry = (new \DateTimeImmutable((string) $request['request_expires_at_utc'], new \DateTimeZone('UTC')))->getTimestamp();
                    } catch (\Throwable) {
                        $queuedExpiry = null;
                    }
                    break;
                }
            }
            Session::set('checador_temporary_access_cancelable', [
                'user_id' => (int) $user->id,
                'workplace_id' => $workplaceId,
                'request_uuid' => $requestUuid,
                'expires_at' => max($queuedExpiry ?? 0, time() + 3600),
            ]);
        }

        if ($writerMode === 'PORTAL3') {
            try {
                $result = $sqlReader->action($user, $workplaceId, $requestUuid, $action);
            } catch (\Throwable) {
                $result = ['ok' => false, 'error' => ['kind' => 'sql_unavailable']];
            }
        } else {
            try {
                $result = (new ChecadorDailyReadService())->temporaryAccessAction($user, $requestUuid, $action);
            } catch (\Throwable) {
                $result = ['ok' => false, 'error' => ['kind' => 'api_unavailable']];
            }
        }
        if (($result['ok'] ?? false) === true) {
            $data = $result['data'];
            if ($action === 'authorize') {
                $feedback('success', 'PIN temporal autorizado. Se muestra una sola vez y vence en el horario UTC indicado.', [
                    'temporary_pin' => $data['temporary_pin'],
                    'pin_expires_at_utc' => $data['pin_expires_at_utc'],
                    'worker_name' => $temporaryWorkerName,
                ]);
                Session::set('checador_temporary_access_cancelable', [
                    'user_id' => (int) $user->id,
                    'workplace_id' => $workplaceId,
                    'request_uuid' => $requestUuid,
                    'expires_at' => (new \DateTimeImmutable($data['pin_expires_at_utc'], new \DateTimeZone('UTC')))->getTimestamp(),
                ]);
            } else {
                if (is_array($cancelMarker)
                    && strtolower((string) ($cancelMarker['request_uuid'] ?? '')) === $requestUuid
                    && (int) ($cancelMarker['user_id'] ?? 0) === (int) $user->id
                    && (int) ($cancelMarker['workplace_id'] ?? 0) === $workplaceId) {
                    Session::remove('checador_temporary_access_cancelable');
                }
                $feedback('success', $action === 'reject'
                    ? 'La solicitud fue rechazada.'
                    : 'La solicitud fue cancelada.');
            }
            self::redirect($redirect);
        }

        $kind = (string) ($result['error']['kind'] ?? 'api_unavailable');
        if (!in_array($kind, ['api_unavailable', 'sql_unavailable'], true)
            && is_array($cancelMarker)
            && strtolower((string) ($cancelMarker['request_uuid'] ?? '')) === $requestUuid
            && (int) ($cancelMarker['user_id'] ?? 0) === (int) $user->id
            && (int) ($cancelMarker['workplace_id'] ?? 0) === $workplaceId) {
            Session::remove('checador_temporary_access_cancelable');
        }
        $message = match ($kind) {
            'scope', 'permission_denied' => 'La solicitud, el trabajador o el dispositivo no están autorizados para este centro.',
            'invalid_state' => 'La solicitud venció o ya cambió de estado. Actualiza la cola.',
            'not_found' => 'La solicitud ya no está disponible.',
            'conflict' => 'La solicitud cambió durante la operación. Actualiza la cola.',
            'invalid_origin' => 'El origen de esta solicitud no permite realizar la acción.',
            'capacity_limit', 'active_authorization_conflict' => 'Se alcanzó el límite de PIN activos o de emisiones. Intenta más tarde.',
            'issuance_unavailable' => 'No se pudo preparar una emisión segura. Consulta el historial antes de reintentar.',
            'writer_disabled' => 'El escritor SQL de acceso temporal está deshabilitado.',
            'sql_unavailable' => 'No se pudo confirmar la operación en el historial. Actualiza la lista antes de reintentar.',
            'api_authentication' => 'La autenticación con el servicio no está disponible.',
            'api_authorization' => 'La API no autoriza esta acción o el centro seleccionado.',
            'bad_request' => 'La solicitud no cumple el contrato de acceso temporal.',
            'demo_operation_blocked' => 'La operación de acceso temporal no se simula en modo demostración.',
            'api_post_disabled' => 'Las acciones reales de acceso temporal permanecen deshabilitadas hasta validar el ambiente y la integración del servicio.',
            default => 'La acción no pudo confirmarse. Actualiza la cola antes de reintentar.',
        };
        $feedback('error', $message);
        self::redirect($redirect);
    }

    /** Create an M06 incidence only through the gated Portal3 SQL writer. */
    public function createIncidence(): void
    {
        $input = Request::all();
        $workplaceId = self::positiveInteger($input['workplace_id'] ?? null);
        $workerId = self::positiveInteger($input['worker_id'] ?? null);
        $category = is_string($input['category'] ?? null) ? trim($input['category']) : '';
        $startDate = is_string($input['start_date'] ?? null) ? trim($input['start_date']) : '';
        $endDate = is_string($input['end_date'] ?? null) ? trim($input['end_date']) : '';
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        $evidenceValid = !array_key_exists('evidence_reference', $input) || is_string($input['evidence_reference']);
        $evidence = is_string($input['evidence_reference'] ?? null) ? trim($input['evidence_reference']) : '';
        $idempotencyKey = is_string($input['idempotency_key'] ?? null) ? trim($input['idempotency_key']) : '';
        $contextToken = $input['incidence_context_token'] ?? null;
        $originContext = is_string($contextToken) && $contextToken !== '' ? self::m06IncidenceContext($contextToken, $workplaceId) : null;
        $nextIdempotencyKey = null;
        $actor = Auth::user();
        $finish = static function (string $message, string $type = 'error') use (&$originContext, $workplaceId, &$nextIdempotencyKey): void {
            if (self::isM06AjaxMutation()) {
                self::respondM06Mutation($type === 'success', $message, $type === 'success' && $nextIdempotencyKey !== null
                    ? ['idempotency_key' => $nextIdempotencyKey] : []);
            }
            if (is_array($originContext)) {
                self::renderM06ActionReturn($originContext, $message, $type);
                return;
            }
            self::renderM06ContextHandoff($workplaceId !== null ? ['workplace_id' => $workplaceId] : [], $message, $type);
        };
        $csrf = trim((string) ($input['_csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
        if (!\App\Core\CsrfToken::validate($csrf)) {
            $finish('La sesión del formulario venció. Actualiza la página antes de continuar.');
            return;
        }
        if (is_string($contextToken) && $contextToken !== '' && $originContext === null) {
            $message = 'El contexto de la consulta venció o pertenece a otra estación. No se registró la incidencia; vuelve a abrir la selección individual.';
            if (self::isM06AjaxMutation()) self::respondM06Mutation(false, $message);
            self::renderM06ContextHandoff([], $message, 'error');
            return;
        }
        if (in_array($category, \App\Services\ChecadorAdministrativeIncidenceSqlService::RETIRED_CATEGORIES, true)) {
            $finish('El tipo de incidencia «Comisión oficial» ya no está disponible para nuevos registros.');
            return;
        }
        if ($workplaceId === null || $workerId === null
            || !in_array($category, \App\Services\ChecadorAdministrativeIncidenceSqlService::CREATABLE_CATEGORIES, true)
            || !self::isCivilDate($startDate) || !self::isCivilDate($endDate) || $endDate < $startDate
            || $reason === '' || strlen($reason) > 2000 || preg_match('//u', $reason) !== 1 || !$evidenceValid
            || mb_strlen($evidence, 'UTF-8') > 100
            || !preg_match('/\A[A-Za-z0-9._:-]{1,64}\z/D', $idempotencyKey)
            || (string) ($input['confirm_create'] ?? '') !== '1') {
            $finish('Completa los datos válidos y confirma el registro de la incidencia.');
            return;
        }
        if (!$actor) {
            $finish('La sesión ya no es válida. Inicia sesión nuevamente.');
            return;
        }
        $station = ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY);
        $stationId = self::positiveInteger($station['id_depto'] ?? $station['id_estacion'] ?? null);
        if ($stationId !== $workplaceId) {
            $finish('La estación activa cambió. No se registró la incidencia; vuelve a consultar el trabajador en la estación correcta.');
            return;
        }
        if ($originContext !== null && ((int) $originContext['worker_id'] !== $workerId
            || ($originContext['origin'] ?? '') !== 'individual'
            || !($startDate <= (string) $originContext['date'] && (string) $originContext['date'] <= $endDate))) {
            $finish('El trabajador o periodo no coincide con la consulta individual. No se registró la incidencia.');
            return;
        }
        $result = self::m06AdministrativeIncidenceSqlService()->create(
            $actor, $workplaceId, $workerId, $category, $startDate, $endDate, $reason,
            $evidence === '' ? null : $evidence, $idempotencyKey
        );
        if (!($result['ok'] ?? false)) {
            $finish(self::m06WriteErrorMessage((string) ($result['error'] ?? 'sql_write_failed')));
            return;
        }
        $persistedStatus = (string) ($result['data']['incidence']['current_status'] ?? '');
        $nextIdempotencyKey = bin2hex(random_bytes(24));
        $finish($persistedStatus === 'ACTIVE'
            ? 'Incidencia registrada correctamente. Aplicación directa autorizada; evaluación administrativa pendiente.'
            : 'Incidencia registrada correctamente. Pendiente de autorización', 'success');
    }

    public function administrativeEvaluation(): void
    {
        $input = Request::all();
        $workplaceId = self::positiveInteger($input['workplace_id'] ?? null);
        $workerId = self::positiveInteger($input['worker_id'] ?? null);
        $date = is_string($input['date'] ?? null) ? trim((string) $input['date']) : '';
        $snapshotRef = self::safeSnapshotRef($input['snapshot_ref'] ?? null);
        $expectedCalculationId = self::positiveInteger($input['expected_calculation_revision_id'] ?? null);
        $idempotencyKey = is_string($input['idempotency_key'] ?? null) ? trim($input['idempotency_key']) : '';
        $authorizeFalta = (string) ($input['authorize_falta'] ?? '') === '1';
        $humanDecisionReason = is_string($input['human_decision_reason'] ?? null)
            ? trim($input['human_decision_reason'])
            : '';
        $action = $authorizeFalta ? 'authorize_falta' : 'evaluate';
        $redirect = '/departamento-operativo/recursos-humanos/checador/ajustes?' . http_build_query(array_filter([
            'workplace_id' => $workplaceId,
            'date' => $date,
            'worker_id' => $workerId,
            'snapshot_ref' => $snapshotRef,
        ], static fn(mixed $value): bool => $value !== null && $value !== ''));

        $feedback = static function (string $type, string $message, array $extra = []) use ($workerId, $workplaceId, $date, $action): void {
            Session::set('checador_evaluation_feedback', array_merge([
                'type' => $type,
                'message' => $message,
                'worker_id' => $workerId,
                'workplace_id' => $workplaceId,
                'date' => $date,
                'action' => $action,
            ], $extra));
        };

        if ($workerId === null || $workplaceId === null || $date === ''
            || !preg_match('/\A[A-Za-z0-9._:-]{1,64}\z/', $idempotencyKey)
            || ($authorizeFalta && ($humanDecisionReason === '' || strlen($humanDecisionReason) > 2000))
            || (string) ($input['confirm_evaluation'] ?? '') !== '1') {
            $feedback('error', 'La evaluación requiere una acción y confirmación explícitas.');
            self::redirect($redirect);
        }

        $authorization = $authorizeFalta
            ? ChecadorAccessService::authorizeFalta($workplaceId)
            : ChecadorAccessService::authorizeEvaluation($workplaceId);
        if (!($authorization['allowed'] ?? false)) {
            $feedback('error', $authorizeFalta
                ? 'No tienes permiso para autorizar una FALTA o el centro está fuera de alcance.'
                : 'No tienes permiso para ejecutar la evaluación o el centro está fuera de alcance.');
            self::redirect($redirect);
        }

        $user = Auth::user();
        if (!$user) {
            $feedback('error', 'La sesión ya no es válida. Inicia sesión nuevamente.');
            self::redirect($redirect);
        }
        if (!ChecadorDailyReadService::demoModeEnabled()
            && !ChecadorDailyReadService::administrativeEvaluationApiPostOperationsEnabled()) {
            $feedback('error', 'La evaluación administrativa no está habilitada para este ambiente.');
            self::redirect($redirect);
        }

        try {
            $reader = new ChecadorDailyReadService();
            $result = $reader->executeAdministrativeEvaluation(
                $user,
                $workerId,
                $workplaceId,
                $date,
                $idempotencyKey,
                $expectedCalculationId,
                $authorizeFalta,
                $humanDecisionReason
            );
            if (($result['ok'] ?? false) === true) {
                // The POST response is not the permanent UI authority. Read
                // back the persisted canonical evaluation before showing success.
                $readback = $reader->readAdministrativeEvaluation($user, $workerId, $workplaceId, $date);
                if (($readback['ok'] ?? false) === true) {
                    $status = (string) ($readback['data']['evaluation']['administrative_status'] ?? 'UNKNOWN');
                    $humanReview = is_array($readback['data']['evaluation'] ?? null) ? $readback['data']['evaluation'] : [];
                    $statusLabel = match ($status) {
                        'REVIEW_REQUIRED', 'OVERLAP_CONFLICT' => 'Requiere revisión humana',
                        'DATA_INCOMPLETE' => 'Información incompleta',
                        'VACATION_APPLIED' => 'Vacaciones aplicadas en la respuesta contractual',
                        'FALTA' => 'Clasificación FALTA autorizada explícitamente',
                        default => 'Estado administrativo disponible',
                    };
                    $auditLabel = $status === 'FALTA' && $authorizeFalta
                        ? ' Atribución: usuario ' . (int) ($humanReview['actor_user_id'] ?? 0)
                            . ', puesto ' . (int) ($humanReview['actor_position_id'] ?? 0)
                            . '. Motivo: ' . trim((string) ($humanReview['human_decision_reason'] ?? ''))
                        : '';
                    $feedback('success', $reader->isDemoMode()
                        ? 'Resultado sintético confirmado mediante relectura de demostración. Estado: ' . $statusLabel . '.'
                        : 'Evaluación administrativa confirmada por la API. Estado: ' . $statusLabel . '.' . $auditLabel);
                    self::redirect($redirect);
                }
                $feedback('error', 'La evaluación fue enviada pero la lectura canónica no pudo confirmarse.', [
                    'retry_idempotency_key' => $idempotencyKey,
                ]);
                self::redirect($redirect);
            }
        } catch (\Throwable) {
            $result = ['ok' => false, 'error' => ['kind' => 'api_unavailable', 'status' => 503]];
        }

        $kind = (string) ($result['error']['kind'] ?? 'api_unavailable');
        $message = match ($kind) {
            'calculation_not_found' => 'No existe un cálculo de Jornada evaluable para este trabajador y fecha.',
            'stale_revision_conflict' => 'El cálculo cambió mientras lo revisabas. Actualiza el contexto y confirma una nueva evaluación.',
            'idempotency_conflict' => 'La clave de idempotencia tiene un payload distinto. La operación quedó detenida.',
            'api_authentication' => 'La autenticación del servicio no está disponible.',
            'api_authorization' => 'La API no autoriza esta evaluación o el centro seleccionado.',
            'api_post_disabled' => 'La evaluación real permanece deshabilitada hasta validar el ambiente y la integración del servicio.',
            'bad_request' => 'La información enviada no cumple el contrato de evaluación.',
            'administrative_conflict' => 'La evaluación entró en conflicto con el estado canónico. Actualiza el contexto.',
            default => 'La evaluación no pudo confirmarse. No se muestra éxito; puedes reintentar explícitamente.',
        };
        $extra = in_array($kind, ['api_unavailable', 'administrative_conflict'], true)
            ? ['retry_idempotency_key' => $idempotencyKey]
            : [];
        $feedback('error', $message, $extra);
        self::redirect($redirect);
    }

    private function handleLifecycle(string $uuidIncidencia, string $action): void
    {
        $input = Request::all();
        $workplaceId = self::positiveInteger($input['workplace_id'] ?? null);
        $expectedRevision = self::positiveInteger($input['expected_current_revision'] ?? null);
        $reasonField = match ($action) {
            'resolve' => 'resolution_notes',
            'authorize' => 'action_notes',
            'reject' => 'rejection_reason',
            'revoke' => 'revocation_reason',
            default => '',
        };
        $reason = $reasonField !== '' && is_string($input[$reasonField] ?? null)
            ? trim((string) $input[$reasonField]) : '';
        $evidence = is_string($input['evidence_reference'] ?? null)
            ? trim((string) $input['evidence_reference']) : '';
        $contextToken = $input['incidence_context_token'] ?? null;
        $actionContext = null;
        $finish = static function (bool $ok, string $message) use (&$actionContext): void {
            if (self::isM06AjaxMutation()) self::respondM06Mutation($ok, $message);
            if (is_array($actionContext)) self::renderM06ActionReturn($actionContext, $message, $ok ? 'success' : 'error');
            else self::renderM06ContextHandoff([], $message, 'error');
        };
        $csrf = trim((string) ($input['_csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
        if (!\App\Core\CsrfToken::validate($csrf)) {
            $finish(false, 'La sesión del formulario venció. Actualiza la página antes de continuar.');
            return;
        }
        if (!in_array($action, ['resolve', 'authorize', 'reject', 'revoke'], true)
            || $workplaceId === null || $expectedRevision === null || !preg_match('/\A[0-9a-fA-F-]{36}\z/D', $uuidIncidencia)
            || ($action !== 'authorize' && ($reason === '' || strlen($reason) > 2000 || preg_match('//u', $reason) !== 1))
            || ($action === 'authorize' && ($reason !== '' && (strlen($reason) > 2000 || preg_match('//u', $reason) !== 1)))
            || mb_strlen($evidence, 'UTF-8') > 100 || (string) ($input['confirm_action'] ?? '') !== '1') {
            $finish(false, 'La acción administrativa no es válida o requiere confirmación explícita.');
            return;
        }
        $actor = Auth::user();
        if (!$actor) {
            $finish(false, 'La sesión ya no es válida. Inicia sesión nuevamente.');
            return;
        }
        $matchedContext = self::readM06ContextIncidence($actor, $workplaceId, $uuidIncidencia, $contextToken);
        if ($matchedContext === null) {
            $message = 'La incidencia ya no coincide con esta consulta. No se aplicó la acción; vuelve a consultar el registro correcto.';
            if (self::isM06AjaxMutation()) self::respondM06Mutation(false, $message);
            self::renderM06ContextHandoff([], $message, 'error');
            return;
        }
        $actionContext = $matchedContext['context'];
        $result = self::m06AdministrativeIncidenceSqlService()->transition(
            $actor, $workplaceId, $uuidIncidencia, $action, $expectedRevision,
            $reason, $evidence === '' ? null : $evidence
        );
        if (!($result['ok'] ?? false)) {
            $finish(false, self::m06WriteErrorMessage((string) ($result['error'] ?? 'sql_write_failed')));
            return;
        }
        $incidence = is_array($result['data']['incidence'] ?? null) ? $result['data']['incidence'] : [];
        $currentStatus = (string) ($incidence['current_status'] ?? '');
        $label = ChecadorPresentationFormatter::incidenceStatusLabel($currentStatus);
        $finish(true, !empty($result['data']['replayed'])
            ? 'Esta acción ya estaba registrada. Estado actual: ' . $label . '.'
            : 'Acción completada correctamente. Estado actual: ' . $label . '.');
    }

    /** @param array<int,array<string,mixed>> $events @return array<int,array<string,mixed>> */
    private static function preparePunchReportRows(array $events): array
    {
        $workerIds = [];
        foreach ($events as $event) {
            $workerId = self::positiveInteger($event['id_personal_resuelto'] ?? null);
            if ($workerId !== null) {
                $workerIds[] = $workerId;
            }
        }
        $profiles = (new \App\Services\ChecadorAttendanceRosterService())->observedProfiles($workerIds, false);
        foreach ($events as &$event) {
            $event['integrity_status'] = 'NOT_VERIFIED_BY_PORTAL3';
            $event['occurrence_status'] = ($event['ocurrido_at_utc'] ?? null) === null
                ? 'OCCURRENCE_TIME_UNRESOLVED'
                : 'OCCURRENCE_TIME_AVAILABLE_UTC';
            $workerId = self::positiveInteger($event['id_personal_resuelto'] ?? null);
            if ($workerId === null) {
                $event['collaborator_display'] = ChecadorPresentationFormatter::collaboratorLabel(null);
                continue;
            }
            $profile = $profiles[$workerId] ?? null;
            $name = is_array($profile) ? trim((string) ($profile['full_name'] ?? '')) : '';
            $event['collaborator_display'] = $name !== '' && $name !== 'Nombre no disponible'
                ? $name . ' · ID interno ' . $workerId
                : ChecadorPresentationFormatter::collaboratorLabel($workerId) . ' · ID interno ' . $workerId;
        }
        unset($event);
        return $events;
    }

    /**
     * Stream 200-row SQL pages without accumulating the full export in PHP
     * memory. A footer explicitly marks a changed/partial live export.
     *
     * @param array{ok:true,events:array<int,array<string,mixed>>,pagination:array{current_page:int,per_page:int,total_records:int,total_pages:int}} $firstPage
     */
    private static function streamPunchReportCsv(
        ChecadorRawPunchReadService $reader,
        array $firstPage,
        int $workplaceId,
        string $workplaceName,
        string $fromUtc,
        string $toUtc,
        ?int $workerId,
        int $perPage,
        string $sort
    ): void
    {
        $stream = fopen('php://output', 'wb');
        if (!is_resource($stream)) {
            http_response_code(500);
            return;
        }
        http_response_code(200);
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="checador-marcaciones-' . gmdate('Ymd-His') . '.csv"');
        header('Cache-Control: no-store');

        fwrite($stream, "\xEF\xBB\xBF");
        self::writePunchReportCsvHeader($stream);
        fputcsv($stream, [
            'Aviso',
            'Consulta en vivo: los registros pueden cambiar durante la descarga. UTC significa Tiempo Universal Coordinado. La integridad no fue verificada por Portal3.',
        ], ',', '"', '');

        $pagination = $firstPage['pagination'];
        $expectedRecords = $pagination['total_records'];
        $totalPages = $pagination['total_pages'];
        $written = self::writePunchReportCsvRows($stream, $firstPage['events'], $workplaceName);
        $complete = $written === count($firstPage['events']);
        for ($nextPage = 2; $complete && $nextPage <= $totalPages; $nextPage++) {
            $result = $reader->readPage(
                $workplaceId,
                $fromUtc,
                $toUtc,
                $workerId,
                $nextPage,
                $perPage,
                $sort
            );
            if (!($result['ok'] ?? false)
                || ($result['pagination']['total_records'] ?? -1) !== $expectedRecords
                || ($result['pagination']['total_pages'] ?? -1) !== $totalPages
                || ($result['pagination']['current_page'] ?? -1) !== $nextPage) {
                $complete = false;
                break;
            }
            $written += self::writePunchReportCsvRows($stream, $result['events'], $workplaceName);
        }
        $complete = $complete && $written === $expectedRecords;
        fputcsv($stream, [
            'Estado de la descarga',
            $complete ? 'Completa' : 'Incompleta: los registros cambiaron o no se pudo completar la consulta',
        ], ',', '"', '');
        fputcsv($stream, ['Registros exportados', (string) $written], ',', '"', '');
        fclose($stream);
    }

    /** Stream the same authorized, searched and ordered SQL set used by DataTables. */
    private static function streamPunchReportDataTableCsv(
        ChecadorRawPunchReadService $reader,
        array $firstPage,
        int $workplaceId,
        string $workplaceName,
        string $fromUtc,
        string $toUtc,
        ?int $workerId,
        string $search,
        int $orderColumn,
        string $direction,
        string $captureMethod = '',
        string $processingStatus = '',
        array $localIntervals = [],
        ?int $deviceId = null
    ): void {
        $stream = fopen('php://output', 'wb');
        if (!is_resource($stream)) {
            http_response_code(500);
            return;
        }
        http_response_code(200);
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="checador-marcaciones-' . gmdate('Ymd-His') . '.csv"');
        header('Cache-Control: no-store');

        fwrite($stream, "\xEF\xBB\xBF");
        self::writePunchReportCsvHeader($stream);
        fputcsv($stream, [
            'Aviso',
            'Consulta SQL local en vivo; los registros pueden cambiar durante la descarga. UTC significa Tiempo Universal Coordinado. La integridad no fue verificada por Portal3; un resultado vacío no confirma ausencia ni completitud.',
        ], ',', '"', '');

        $expectedTotal = (int) ($firstPage['records_total'] ?? -1);
        $expectedFiltered = (int) ($firstPage['records_filtered'] ?? -1);
        $length = (int) ($firstPage['length'] ?? 0);
        if ($expectedTotal < 0 || $expectedFiltered < 0 || $length < 1) {
            fputcsv($stream, ['Estado de la descarga', 'Incompleta: no se pudo validar el resultado'], ',', '"', '');
            fputcsv($stream, ['Registros exportados', '0'], ',', '"', '');
            fclose($stream);
            return;
        }

        $written = self::writePunchReportCsvRows($stream, $firstPage['events'] ?? [], $workplaceName);
        $complete = $written === count($firstPage['events'] ?? []);
        for ($start = $length; $complete && $start < $expectedFiltered; $start += $length) {
            $result = $reader->readDataTablePage(
                $workplaceId,
                $fromUtc,
                $toUtc,
                $workerId,
                $start,
                $length,
                $search,
                $orderColumn,
                $direction,
                $workplaceName,
                $captureMethod,
                $processingStatus,
                $localIntervals,
                $deviceId
            );
            if (!($result['ok'] ?? false)
                || ($result['records_total'] ?? -1) !== $expectedTotal
                || ($result['records_filtered'] ?? -1) !== $expectedFiltered
                || ($result['start'] ?? -1) !== $start) {
                $complete = false;
                break;
            }
            $pageRows = $result['events'] ?? [];
            $written += self::writePunchReportCsvRows($stream, $pageRows, $workplaceName);
            $complete = count($pageRows) === min($length, $expectedFiltered - $start);
        }
        $complete = $complete && $written === $expectedFiltered;
        fputcsv($stream, [
            'Estado de la descarga',
            $complete ? 'Completa' : 'Incompleta: los registros cambiaron o no se pudo completar la consulta',
        ], ',', '"', '');
        fputcsv($stream, ['Registros exportados', (string) $written], ',', '"', '');
        fclose($stream);
    }

    /** @param array<int,array<string,mixed>> $events */
    private static function punchReportCsvContent(array $events, int $workplaceId, string $workplaceName): ?string
    {
        $stream = self::buildPunchReportCsvStream($events, $workplaceId, $workplaceName);
        if (!is_resource($stream)) return null;
        $csv = stream_get_contents($stream);
        fclose($stream);
        return is_string($csv) ? $csv : null;
    }

    /** @param array<int,array<string,mixed>> $events @return resource|null */
    private static function buildPunchReportCsvStream(array $events, int $workplaceId, string $workplaceName)
    {
        $stream = fopen('php://temp/maxmemory:5242880', 'w+b');
        if ($stream === false) return null;
        fwrite($stream, "\xEF\xBB\xBF");
        self::writePunchReportCsvHeader($stream);
        self::writePunchReportCsvRows($stream, $events, $workplaceName);
        rewind($stream);
        return $stream;
    }

    /** @param resource $stream */
    private static function writePunchReportCsvHeader($stream): void
    {
        fputcsv($stream, [
            'Estación', 'Identificador del registro', 'Colaborador', 'Dispositivo',
            'Hora original informada por el dispositivo', 'Zona horaria informada por el dispositivo',
            'Fecha y hora de marcación (UTC)', 'Fecha y hora de recepción (UTC)',
            'Fecha y hora local de captura', 'Zona horaria histórica', 'Clasificación J1',
            'Método de registro', 'Estado de la marcación', 'Disponibilidad de la hora de marcación',
            'Integridad del registro',
        ], ',', '"', '');
    }

    /** @param resource $stream @param array<int,array<string,mixed>> $events */
    private static function writePunchReportCsvRows($stream, array $events, string $workplaceName): int
    {
        foreach (self::preparePunchReportRows($events) as $event) {
            fputcsv($stream, [
                self::csvText($workplaceName),
                self::csvText($event['event_uuid'] ?? ''),
                self::csvText($event['collaborator_display'] ?? ChecadorPresentationFormatter::collaboratorLabel($event['id_personal_resuelto'] ?? null)),
                self::csvText(isset($event['id_dispositivo']) ? 'Dispositivo ' . (string) $event['id_dispositivo'] : 'No disponible'),
                self::csvText($event['source_timestamp_raw'] ?? ''),
                self::csvText($event['source_timezone_reported'] ?? ''),
                self::csvText($event['ocurrido_at_utc'] ?? ''),
                self::csvText($event['recibido_at_utc'] ?? ''),
                self::csvText(($event['local_capture']['status'] ?? '') === 'resolved' ? ($event['local_capture']['local_datetime'] ?? '') : 'No disponible'),
                self::csvText(($event['local_capture']['status'] ?? '') === 'resolved' ? ($event['local_capture']['timezone'] ?? '') : 'No disponible'),
                self::csvText(match ($event['j1_classification'] ?? 'unavailable') {
                    'entry' => 'Entrada', 'exit' => 'Salida', 'surplus' => 'Marcación adicional',
                    'unmatched' => 'Sin pareja', 'ambiguous' => 'Clasificación ambigua',
                    'pending' => 'Pendiente de clasificación', default => 'Clasificación no disponible',
                }),
                self::csvText(ChecadorPresentationFormatter::captureMethodLabel($event['metodo_captura'] ?? null)),
                self::csvText(ChecadorPresentationFormatter::processingStatusLabel($event['processing_status'] ?? null)),
                self::csvText(($event['ocurrido_at_utc'] ?? null) === null
                    ? 'Hora no determinada; se muestra la fecha y hora de recepción'
                    : (($event['local_capture']['status'] ?? '') !== 'resolved'
                        ? 'Hora de marcación disponible (UTC; zona efectiva no resuelta)'
                        : 'Hora de marcación convertida usando la zona histórica de la localidad')),
                ChecadorPresentationFormatter::integrityLabel(),
            ], ',', '"', '');
        }
        return count($events);
    }

    private static function csvText(mixed $value): string
    {
        $text = is_scalar($value) ? (string) $value : '';
        return preg_match('/\A[\x00-\x20]*[=+@\-]/', $text) === 1 ? "'" . $text : $text;
    }

    private static function logAdjustmentsReadFailure(string $operation, int $workplaceId, \Throwable $exception): void
    {
        try {
            Logger::error('Checador adjustments read failed', [
                'operation' => $operation,
                'workplace_id' => $workplaceId,
                'exception_class' => $exception::class,
                'exception_code' => substr((string) $exception->getCode(), 0, 32),
                'exception_file' => basename($exception->getFile()),
                'exception_line' => $exception->getLine(),
            ]);
        } catch (\Throwable) {
            // Diagnostics must not turn a safe read failure into a second error.
        }
    }

    private static function isCivilDate(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $parsed !== false
            && $parsed->format('Y-m-d') === $date
            && !array_filter(\DateTimeImmutable::getLastErrors() ?: []);
    }

    /** Shared AS01 interpretation for the scoped effective M06 incidence row. */
    private static function isEffectiveAuthorizedLateness(array $item, int $workerId, int $workplaceId, string $date): bool
    {
        $range = is_array($item['date_range'] ?? null) ? $item['date_range'] : [];
        $start = $item['start_date'] ?? $range['start_date'] ?? null;
        $end = $item['end_date'] ?? $range['end_date'] ?? null;
        $revision = filter_var($item['current_revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $scope = $item['scope'] ?? null;
        return $workerId > 0 && $workplaceId > 0 && self::isCivilDate($date)
            && (int) ($item['worker_id'] ?? 0) === $workerId
            && (int) ($item['workplace_id'] ?? 0) === $workplaceId
            && ($item['category'] ?? null) === 'AUTHORIZED_LATENESS'
            && ($item['current_status'] ?? null) === 'ACTIVE'
            && $revision !== false
            && in_array($scope, ['WORKER', 'WORKPLACE'], true)
            && is_string($start) && self::isCivilDate($start) && $start <= $date
            && is_string($end) && self::isCivilDate($end) && $end >= $date;
    }

    private static function utcRangeSeconds(string $fromUtc, string $toUtc): ?int
    {
        try {
            $utc = new \DateTimeZone('UTC');
            $from = new \DateTimeImmutable($fromUtc, $utc);
            $to = new \DateTimeImmutable($toUtc, $utc);
            return $to->getTimestamp() - $from->getTimestamp();
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array{0:string,1:string} */
    private static function punchReportError(string $kind): array
    {
        return match ($kind) {
            'bad_request' => ['error', 'Revisa las fechas (máximo 31 días), el número de colaborador y la página solicitada.'],
            'result_too_large' => ['error', 'El resultado supera el límite seguro de 100,000 registros. Reduce el rango de fechas.'],
            'station_mapping_unavailable' => ['unavailable', 'No se pudo validar la localidad canónica autorizada para el reporte.'],
            'database_unavailable' => ['unavailable', 'La consulta SQL no está disponible; no se interpreta como ausencia de marcaciones.'],
            default => ['unavailable', 'La consulta no está disponible; no se interpreta como ausencia de marcaciones.'],
        };
    }

    private static function punchReportJsonError(int $status, string $message, int $draw): never
    {
        JsonResponse::send([
            'draw' => max(0, $draw),
            'error' => $message,
        ], $status);
    }

    private static function nonNegativeInteger(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (!is_string($value) || $value === '' || !ctype_digit($value)) {
            return null;
        }
        $integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        return $integer === false ? null : $integer;
    }

    private static function positiveInteger(mixed $value): ?int
    {
        if (is_int($value) && $value > 0) return $value;
        if (!is_string($value) || !ctype_digit($value) || (int) $value < 1) return null;
        return (int) $value;
    }

    /** Resolve Comodines from the canonical Checador session context only. */
    private function comodinesSessionWorkplaceId(array $access): ?int
    {
        $context = ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY);
        $workplaceId = self::positiveInteger($context['id_depto'] ?? $context['id_estacion'] ?? null);
        $authorizedIds = array_map('intval', array_column($access['station_workplaces'] ?? [], 'id'));

        if ($workplaceId !== null && !in_array($workplaceId, $authorizedIds, true)) {
            ModuleStationService::setContext(ChecadorAccessService::MODULE_KEY, null, null);
            return null;
        }
        if ($workplaceId !== null
            && empty(ChecadorAccessService::authorize($workplaceId)['allowed'])) {
            ModuleStationService::setContext(ChecadorAccessService::MODULE_KEY, null, null);
            return null;
        }
        return $workplaceId;
    }

    private static function renderAccessDenied(string $reason, ?int $requestedStationId): void
    {
        http_response_code(403);

        $safeReason = preg_match('/\A[a-z0-9_]{1,64}\z/', $reason) === 1
            ? $reason
            : 'authorization_lookup_failed';
        if (in_array($_ENV['APP_ENV'] ?? 'prod', ['dev', 'development', 'local'], true)) {
            $requestPath = Request::uri();
            $safeRequestPath = preg_match('/\A\/[a-zA-Z0-9_\/.\-]{1,255}\z/', $requestPath) === 1
                ? $requestPath
                : '/';
            $correlationId = null;
            foreach (['HTTP_X_REQUEST_ID', 'HTTP_X_CORRELATION_ID'] as $headerKey) {
                $candidate = $_SERVER[$headerKey] ?? null;
                if (is_string($candidate) && preg_match('/\A[a-zA-Z0-9._-]{1,64}\z/', $candidate) === 1) {
                    $correlationId = $candidate;
                    break;
                }
            }
            try {
                Logger::warning('Checador access denied', [
                    'reason' => $safeReason,
                    'requested_station_id' => $requestedStationId,
                    'requested_path' => $safeRequestPath,
                    'correlation_id' => $correlationId,
                ]);
            } catch (\Throwable) {
                // Logging must not weaken or alter the fail-closed response.
            }
        }

        View::renderPartial('errors/403');
    }

    /** Log only private, non-identifying diagnostics for M06 read denials. */
    private static function logM06IncidenceAccessDenial(
        string $stage,
        string $reason,
        ?int $localityId
    ): void {
        $allowedStages = [
            'checador_scope',
            'locality_selection',
            'incidence_read_acl',
            'workplace_context',
            'selected_workplace',
            'session_identity',
        ];
        $path = Request::uri();
        $path = is_string($path)
            && preg_match('/\\A\\/[a-zA-Z0-9_\\/.\\-]{1,255}\\z/', $path) === 1
                ? $path
                : '/';
        $correlationId = null;
        foreach (['HTTP_X_REQUEST_ID', 'HTTP_X_CORRELATION_ID'] as $headerKey) {
            $candidate = $_SERVER[$headerKey] ?? null;
            if (is_string($candidate) && preg_match('/\\A[a-zA-Z0-9._-]{1,64}\\z/', $candidate) === 1) {
                $correlationId = $candidate;
                break;
            }
        }
        if ($correlationId === null) {
            try {
                $correlationId = bin2hex(random_bytes(12));
                if (!headers_sent()) {
                    header('X-Correlation-ID: ' . $correlationId);
                }
            } catch (\Throwable) {
                $correlationId = null;
            }
        }

        try {
            Logger::warning('M06 incidence access denied', [
                'stage' => in_array($stage, $allowedStages, true) ? $stage : 'unknown',
                'reason' => preg_match('/\\A[a-z0-9_]{1,64}\\z/', $reason) === 1
                    ? $reason
                    : 'authorization_lookup_failed',
                'locality_id' => $localityId !== null && $localityId > 0 ? $localityId : null,
                'route' => $path,
                'correlation_id' => $correlationId,
            ]);
        } catch (\Throwable) {
            // Diagnostics must never change the fail-closed authorization result.
        }
    }

    /** @return array{0:string,1:string} */
    private static function stateForError(string $kind): array
    {
        return match ($kind) {
            'timezone_unresolved' => ['timezone_unresolved', 'No existe una configuración de zona horaria autorizada para el centro de trabajo y la fecha seleccionados.'],
            'timezone_ambiguous' => ['error', 'La configuración de zona horaria del centro de trabajo es ambigua. Contacta al administrador.'],
            'timezone_invalid' => ['error', 'La configuración de zona horaria del centro de trabajo no es válida.'],
            'api_authentication' => ['error', 'La autenticación del servicio de consulta no está disponible.'],
            'api_post_disabled' => ['unavailable', 'Las operaciones de consulta que requieren POST están deshabilitadas hasta validar el ambiente y la integración del servicio.'],
            'worker_not_found' => ['error', 'El trabajador canónico seleccionado no existe.'],
            'journey_unavailable' => ['journey_error', 'El resultado de Jornada no está disponible en este momento.'],
            'api_authorization', 'snapshot_authorization' => ['error', 'La API ya no autoriza esta consulta para el centro de trabajo seleccionado.'],
            'snapshot_expired' => ['snapshot_expired', 'La consulta estable expiró. Vuelve a consultar para obtener una nueva lectura.'],
            'snapshot_invalid' => ['error', 'La página de la consulta estable no es válida. Vuelve a consultar.'],
            'snapshot_not_ready' => ['unavailable', 'La consulta estable todavía no está disponible. Vuelve a consultar.'],
            'snapshot_state_unavailable' => ['snapshot_state_unavailable', 'La consulta estable ya no está disponible. Vuelve a consultar para obtener una nueva lectura.'],
            'snapshot_unavailable' => ['unavailable', 'No fue posible crear o leer la consulta estable.'],
            'bad_request' => ['error', 'La consulta enviada no es válida.'],
            default => ['unavailable', 'Las marcaciones observadas no están disponibles en este momento.'],
        };
    }

    /** @return array{0:string,1:string} */
    private static function stateForLevel2Error(string $kind): array
    {
        return match ($kind) {
            'api_authentication', 'level2_authorization', 'api_authorization' => ['level2_error', 'La API no autoriza la consulta de completitud para el centro de trabajo seleccionado.'],
            'bad_request' => ['level2_error', 'La ventana de completitud enviada no es válida.'],
            default => ['level2_error', 'El estado de la fuente no está disponible en este momento.'],
        };
    }

    /** Read a bounded stable set for the worker-oriented daily summary. */
    private static function readAttendanceSnapshotSet(
        ChecadorDailyReadService $reader,
        \App\Models\Usuario $user,
        string $snapshotToken,
        ?int $demoResolvedWorkerId
    ): array {
        $events = [];
        $cursor = null;
        $seenCursors = [];
        $complete = false;
        $failure = null;
        for ($page = 0; $page < 20; $page++) {
            $result = $reader->readDailyPunchSnapshotPage($user, $snapshotToken, $cursor, 200, $demoResolvedWorkerId);
            if (!($result['ok'] ?? false)) {
                $failure = (string) ($result['error']['kind'] ?? 'snapshot_unavailable');
                break;
            }
            foreach ($result['events'] as $event) $events[] = $event;
            $pagination = $result['pagination'];
            if (($pagination['has_more'] ?? false) !== true) {
                $complete = true;
                break;
            }
            $next = $pagination['next_cursor'] ?? null;
            if (!is_string($next) || $next === '' || isset($seenCursors[$next])) {
                $failure = 'invalid_cursor_chain';
                break;
            }
            $seenCursors[$next] = true;
            $cursor = $next;
        }
        return [
            'events' => $events,
            'coverage' => [
                'status' => $complete ? 'complete' : ($failure === null ? 'bounded_partial' : 'read_error'),
                'complete' => $complete,
                'message' => $complete
                    ? 'Se recorrieron todas las páginas de la lectura estable.'
                    : ($failure === null
                        ? 'La lectura superó el límite de páginas de seguridad; la cobertura es parcial.'
                        : 'No se pudieron leer todas las páginas; la cobertura es parcial.'),
            ],
        ];
    }

    private static function paginationLinks(?int $workplaceId, string $date, ?array $pagination, ?string $snapshotRef, int $page, ?int $workerId = null): array
    {
        if (!$pagination || $workplaceId === null || $date === '' || $snapshotRef === null) return [];
        $links = [];
        if ($page > 1) $links[] = self::pageLink($workplaceId, $date, $snapshotRef, $page - 1, (int) ($pagination['page_size'] ?? 50), 'Anterior', $workerId);
        if (($pagination['has_more'] ?? false) === true && !empty($pagination['next_cursor'])) $links[] = self::pageLink($workplaceId, $date, $snapshotRef, $page + 1, (int) ($pagination['page_size'] ?? 50), 'Siguiente', $workerId);
        return $links;
    }

    private static function pageLink(int $workplaceId, string $date, string $snapshotRef, int $page, int $perPage, string $label, ?int $workerId = null): array
    {
        $query = [
            'workplace_id' => $workplaceId,
            'date' => $date,
            'page' => $page,
            'per_page' => $perPage,
            'snapshot_ref' => $snapshotRef,
        ];
        if ($workerId !== null) $query['worker_id'] = $workerId;
        return [
            'page' => $page,
            'url' => '/departamento-operativo/recursos-humanos/checador?' . http_build_query($query),
            'label' => $label,
        ];
    }

    private static function newSnapshotRef(): string
    {
        return bin2hex(random_bytes(16));
    }

    private static function newIdempotencyKey(): string
    {
        return 'portal3-' . bin2hex(random_bytes(24));
    }

    /** Return canonical payroll-period navigation, a bounded month view, or a legacy Monday filter. */
    private static function scheduleWeekQueryParameters(array $query): array
    {
        $dateBlock = null;
        if (array_key_exists('date_block', $query)) {
            $dateBlock = self::positiveInteger($query['date_block']);
            if ($dateBlock === null || $dateBlock > 3) return ['period_year' => '0', 'period_number' => '0'];
        }
        if (array_key_exists('period_year', $query) || array_key_exists('period_number', $query)) {
            $year = self::positiveInteger($query['period_year'] ?? null);
            $number = self::positiveInteger($query['period_number'] ?? null);
            if ($year === null || $number === null || $year > 9998 || $number > 53) {
                return ['period_year' => '0', 'period_number' => '0'];
            }
            $safe = ['period_year' => (string) $year, 'period_number' => (string) $number];
            if ($dateBlock !== null) $safe['date_block'] = (string) $dateBlock;
            return array_merge($safe, self::scheduleCalendarParameters($query));
        }
        $weekStart = $query['week_start'] ?? null;
        if ($dateBlock !== null && !is_string($weekStart)) {
            return ['period_year' => '0', 'period_number' => '0'];
        }
        if (!is_string($weekStart)
            || !self::isCivilDate($weekStart)
            || \App\Services\ChecadorWeeklyScheduleService::monday($weekStart) !== $weekStart) {
            $calendar = self::scheduleCalendarParameters($query);
            return ($calendar['calendar_view'] ?? '') === 'month' ? $calendar : [];
        }
        $safe = ['week_start' => $weekStart];
        if ($dateBlock !== null) $safe['date_block'] = (string) $dateBlock;
        return array_merge($safe, self::scheduleCalendarParameters($query));
    }

    /** Validate bounded calendar navigation; a monthly view never changes payroll cadence. */
    private static function scheduleCalendarParameters(array $query): array
    {
        if (($query['calendar_view'] ?? '') !== 'month') return [];
        $year = self::positiveInteger($query['calendar_year'] ?? null);
        $month = self::positiveInteger($query['calendar_month'] ?? null);
        $page = self::positiveInteger($query['calendar_page'] ?? 1);
        $pageSize = self::positiveInteger($query['calendar_page_size'] ?? 7);
        if ($year === null || $year > 9998 || $month === null || $month > 12 || $page === null || $page > 7
            || !in_array($pageSize, [5, 7], true)) return [];
        return [
            'calendar_view' => 'month', 'calendar_year' => (string) $year, 'calendar_month' => (string) $month,
            'calendar_page' => (string) $page, 'calendar_page_size' => (string) $pageSize,
        ];
    }

    private static function selectedPayrollPresentationBlock(?array $period, ?int $requested, string $todayLocal): ?int
    {
        if ($period === null) return 1;
        $blocks = ($period['type'] ?? '') === 'fortnight'
            ? \App\Services\ChecadorPayrollPeriodService::presentationBlocks($period)
            : [['index' => 1, 'dates' => $period['dates'] ?? []]];
        if ($blocks === []) return null;
        if ($requested !== null) {
            return $requested >= 1 && $requested <= count($blocks) ? $requested : null;
        }
        return \App\Services\ChecadorPayrollPeriodService::blockIndexForDate($blocks, $todayLocal) ?? 1;
    }

    /** Return the station-scoped roster only when V2 resolves its local date and timezone. */
    private static function scheduleHistoryWorkerRoster(
        int $workplaceId,
        string $date,
        int $workerId
    ): array {
        try {
            $reader = new \App\Services\ChecadorWeeklyScheduleSqlReadService();
            $candidateDate = $date !== '' ? $date : gmdate('Y-m-d');
            if (!self::isCivilDate($candidateDate)) return ['ok' => false, 'workers' => []];
            $timezone = $reader->timezoneForDate($workplaceId, $candidateDate) ?? '';
            if (!\App\Services\ChecadorOperationalPeriod::isIanaTimezone($timezone)) return ['ok' => false, 'workers' => []];
            if ($date === '') {
                $date = \App\Services\ChecadorOperationalPeriod::currentLocalDate(
                    $timezone,
                    new \DateTimeImmutable('now', new \DateTimeZone('UTC'))
                ) ?? '';
                if ($date === '') return ['ok' => false, 'workers' => []];
                if ($date !== $candidateDate) {
                    $timezone = $reader->timezoneForDate($workplaceId, $date) ?? '';
                    if (!\App\Services\ChecadorOperationalPeriod::isIanaTimezone($timezone)) return ['ok' => false, 'workers' => []];
                }
            }
            $worker = (new \App\Services\ChecadorAttendanceRosterService())->scheduleHistoryWorkerForDate(
                $workerId,
                $workplaceId,
                $date,
                $timezone
            );
            return ['ok' => $worker !== null, 'workers' => $worker === null ? [] : [$worker]];
        } catch (\Throwable) {
            return ['ok' => false, 'workers' => []];
        }
    }

    /** Keep filters on the canonical history route; query flags never select its screen. */
    private static function scheduleHistoryQueryParameters(array $query): array
    {
        $safe = [];
        foreach (['worker_id', 'page'] as $key) {
            $value = self::positiveInteger($query[$key] ?? null);
            if ($value !== null && ($key !== 'page' || $value > 1)) {
                $safe[$key] = (string) $value;
            }
        }
        if (is_string($query['date'] ?? null) && self::isCivilDate($query['date'])) {
            $safe['date'] = $query['date'];
        }
        return $safe;
    }

    /** Accept only CSRF-protected navigation fields; station scope stays in the institutional session. */
    private function scheduleNavigationPost(array $allowedFields, bool $jsonErrors = false): array
    {
        $input = Request::all();
        $token = is_string($input['_csrf_token'] ?? null) ? trim($input['_csrf_token']) : '';
        $keys = array_values(array_diff(array_keys($input), ['_csrf_token']));
        if (!CsrfToken::validate($token) || $keys === [] || array_diff($keys, $allowedFields) !== []) {
            if ($jsonErrors) {
                JsonResponse::send(['success' => false, 'message' => 'La sesión venció o los filtros no son válidos. Recarga la página e inténtalo de nuevo.'], 419, [
                    'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0', 'Vary' => 'X-Requested-With',
                ]);
            }
            http_response_code(419);
            self::renderAccessDenied('csrf_invalid', null);
            exit;
        }
        return array_intersect_key($input, array_flip($allowedFields));
    }

    /** Convert read-only filter POSTs to session-scoped GET navigation without exposing worker IDs. */
    private function readOnlyNavigation(array $allowedFields): array
    {
        $route = Request::uri();
        if (!str_starts_with($route, '/departamento-operativo/recursos-humanos/checador/')) {
            http_response_code(400);
            self::renderAccessDenied('invalid_navigation_route', null);
            exit;
        }

        if (Request::method() === 'POST') {
            $input = Request::all();
            $token = is_string($input['_csrf_token'] ?? null) ? trim($input['_csrf_token']) : '';
            $keys = array_values(array_diff(array_keys($input), ['_csrf_token']));
            if (!CsrfToken::validate($token) || $keys === [] || array_diff($keys, $allowedFields) !== []) {
                http_response_code(419);
                self::renderAccessDenied('csrf_invalid', null);
                exit;
            }
            $stateToken = $this->storeChecadorNavigationState($route, array_intersect_key($input, array_flip($allowedFields)));
            self::redirect($route . '?nav_state=' . rawurlencode($stateToken));
        }

        $query = Request::query();
        if (array_key_exists('nav_state', $query)) {
            $stateToken = is_string($query['nav_state']) ? $query['nav_state'] : '';
            $filters = $this->loadChecadorNavigationState($route, $stateToken);
            if ($filters === null || count($query) !== 1) {
                http_response_code(400);
                self::renderAccessDenied('navigation_state_expired', null);
                exit;
            }
            return ['filters' => $filters, 'restored' => true];
        }
        if ($query !== []) {
            $filters = array_intersect_key($query, array_flip($allowedFields));
            if ($filters !== []) {
                $stateToken = $this->storeChecadorNavigationState($route, $filters);
                self::redirect($route . '?nav_state=' . rawurlencode($stateToken));
            }
            self::redirect($route);
        }
        return ['filters' => [], 'restored' => false];
    }

    private function storeChecadorNavigationState(string $route, array $filters): string
    {
        $safe = [];
        foreach ($filters as $key => $value) {
            if (is_string($value) || is_int($value)) $safe[$key] = substr((string) $value, 0, 256);
            else $safe['_invalid_navigation_value'] = '1';
        }
        $actor = Auth::user();
        $actorId = (int) ($actor->id ?? 0);
        $now = time();
        $states = Session::get('checador_navigation_states', []);
        $states = is_array($states) ? $states : [];
        foreach ($states as $key => $state) {
            if (!is_array($state) || (int) ($state['created_at'] ?? 0) < $now - 86400) unset($states[$key]);
        }
        $stateToken = bin2hex(random_bytes(16));
        $states[$stateToken] = ['actor_id' => $actorId, 'route' => $route, 'created_at' => $now, 'filters' => $safe];
        uasort($states, static fn(array $left, array $right): int => (int) ($left['created_at'] ?? 0) <=> (int) ($right['created_at'] ?? 0));
        while (count($states) > 30) array_shift($states);
        Session::set('checador_navigation_states', $states);
        return $stateToken;
    }

    /** @return array<string,mixed>|null */
    private function loadChecadorNavigationState(string $route, string $stateToken): ?array
    {
        if (preg_match('/\A[a-f0-9]{32}\z/D', $stateToken) !== 1) return null;
        $actor = Auth::user();
        $actorId = (int) ($actor->id ?? 0);
        $states = Session::get('checador_navigation_states', []);
        $state = is_array($states) ? ($states[$stateToken] ?? null) : null;
        if (!is_array($state) || $actorId < 1
            || (int) ($state['actor_id'] ?? 0) !== $actorId
            || ($state['route'] ?? '') !== $route
            || (int) ($state['created_at'] ?? 0) < time() - 86400
            || !is_array($state['filters'] ?? null)) return null;
        if (array_key_exists('_invalid_navigation_value', $state['filters'])) return null;
        return $state['filters'];
    }

    /** Store report filters in the authenticated session so they never appear in the URL. */
    private function storePunchReportNavigationState(array $filters): string
    {
        $allowed = ['workplace_id', 'worker_id', 'from_date', 'to_date', 'source_work_date', 'source_worker_id', 'period', 'year', 'month', 'capture_method', 'processing_status', 'device_id', 'export', 'dt_search', 'dt_order_direction', 'dt_order_column', 'sort'];
        $safe = [];
        foreach (array_intersect_key($filters, array_flip($allowed)) as $key => $value) {
            if (is_string($value) || is_int($value)) {
                $safe[$key] = substr((string) $value, 0, 256);
            } else {
                $safe['_invalid_navigation_value'] = '1';
            }
        }
        $actor = Auth::user();
        $actorId = (int) ($actor->id ?? 0);
        $token = bin2hex(random_bytes(16));
        $states = Session::get('checador_punch_report_states', []);
        $states = is_array($states) ? $states : [];
        $now = time();
        foreach ($states as $key => $state) {
            if (!is_array($state) || (int) ($state['created_at'] ?? 0) < $now - 86400) unset($states[$key]);
        }
        $states[$token] = ['actor_id' => $actorId, 'created_at' => $now, 'filters' => $safe];
        uasort($states, static fn(array $left, array $right): int => (int) ($left['created_at'] ?? 0) <=> (int) ($right['created_at'] ?? 0));
        while (count($states) > 30) array_shift($states);
        Session::set('checador_punch_report_states', $states);
        return $token;
    }

    /** @return array<string,mixed>|null */
    private function loadPunchReportNavigationState(string $token): ?array
    {
        if (preg_match('/\A[a-f0-9]{32}\z/D', $token) !== 1) return null;
        $actor = Auth::user();
        $actorId = (int) ($actor->id ?? 0);
        $states = Session::get('checador_punch_report_states', []);
        $state = is_array($states) ? ($states[$token] ?? null) : null;
        if (!is_array($state)
            || $actorId < 1
            || (int) ($state['actor_id'] ?? 0) !== $actorId
            || (int) ($state['created_at'] ?? 0) < time() - 86400
            || !is_array($state['filters'] ?? null)) return null;
        return $state['filters'];
    }

    /** Store legacy filters only when the locality matches the authorized session context. */
    private function storeLegacyNavigation(string $key, array $filters, bool $m04TemplateScope = false): void
    {
        $access = ChecadorAccessService::authorize(null);
        if (empty($access['allowed'])) return;
        $sessionWorkplace = $m04TemplateScope
            ? (ModuleStationService::getChecadorM04TemplateWorkplaceContext() ?? $this->sessionWorkplaceId($access))
            : $this->sessionWorkplaceId($access);
        if ($sessionWorkplace === null) return;
        $stationAccess = $m04TemplateScope && $sessionWorkplace === ChecadorAccessService::AUTOLAVADO_LOCALITY_ID
            ? ChecadorAccessService::authorizeShiftTemplateCatalogRead($sessionWorkplace)
            : ChecadorAccessService::authorize($sessionWorkplace);
        if (empty($stationAccess['allowed'])) return;
        $query = Request::query();
        if (array_key_exists('workplace_id', $query)
            && self::positiveInteger($query['workplace_id']) !== $sessionWorkplace) return;
        if (!ModuleStationService::setChecadorWorkplaceContext($sessionWorkplace)
            && !($m04TemplateScope && $sessionWorkplace === ChecadorAccessService::AUTOLAVADO_LOCALITY_ID
                && ModuleStationService::setChecadorM04TemplateWorkplaceContext($sessionWorkplace))) return;
        Session::set($key, $filters);
    }

    private static function scheduleWeekHref(array $query): string
    {
        return '/departamento-operativo/recursos-humanos/checador/programacion-semanal';
    }

    private static function redirect(string $location): never
    {
        header('Location: ' . $location, true, 303);
        exit;
    }

    /** Strip legacy locality URL state without changing the authorized session context. */
    private function normalizeLegacyWorkplaceUrl(bool $m04TemplateScope = false): void
    {
        $requestUri = $_SERVER['REQUEST_URI'] ?? null;
        if (!is_string($requestUri) || $requestUri === '' || $requestUri[0] !== '/') {
            return;
        }

        $parsed = parse_url($requestUri);
        $path = is_array($parsed) && is_string($parsed['path'] ?? null) ? $parsed['path'] : '';
        $base = '/departamento-operativo/recursos-humanos/checador';
        if ($path !== $base && !str_starts_with($path, $base . '/')) {
            return;
        }

        $params = [];
        parse_str((string) ($parsed['query'] ?? ''), $params);
        if (!array_key_exists('workplace_id', $params)) {
            return;
        }

        // Legacy query IDs are never applied as authorization or context. They
        // can only be removed while preserving filters when they match the
        // already authorized canonical locality in this user's session.
        $legacyId = self::positiveInteger($params['workplace_id']);
        $systemsNavigation = (int) (Auth::user()?->id_puesto ?? 0) === ChecadorAccessService::SYSTEMS_PUESTO_ID
            && in_array($path, [$base, $base . '/configuracion', $base . '/horarios-turnos'], true);
        $access = $systemsNavigation
            ? ChecadorAccessService::authorizeSystemsAdministrativeRead()
            : ChecadorAccessService::authorize(null);
        if (empty($access['allowed'])) {
            self::renderAccessDenied((string) ($access['reason'] ?? 'authorization_lookup_failed'), null);
            exit;
        }
        if ($systemsNavigation && ($legacyId === null
            || !in_array($legacyId, array_column($access['workplaces'], 'id'), true))) {
            self::renderAccessDenied('requested_station_out_of_scope', $legacyId);
            exit;
        }
        $context = ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY);
        $sessionId = $m04TemplateScope && !$systemsNavigation
            ? (ModuleStationService::getChecadorM04TemplateWorkplaceContext()
                ?? self::positiveInteger($context['id_depto'] ?? $context['id_estacion'] ?? null))
            : $this->sessionWorkplaceId($access);
        if ($sessionId !== null) {
            $stationAccess = $systemsNavigation
                ? ChecadorAccessService::authorizeSystemsAdministrativeRead($sessionId)
                : ($m04TemplateScope && $sessionId === ChecadorAccessService::AUTOLAVADO_LOCALITY_ID
                    ? ChecadorAccessService::authorizeShiftTemplateCatalogRead($sessionId)
                    : ChecadorAccessService::authorize($sessionId));
            if (empty($stationAccess['allowed'])) {
                self::renderAccessDenied((string) ($stationAccess['reason'] ?? 'requested_station_out_of_scope'), $sessionId);
                exit;
            }
        }
        $sameLocality = $legacyId !== null && $legacyId === $sessionId;
        unset($params['workplace_id']);

        $weekPath = $base . '/programacion-semanal';
        $historyPath = $base . '/horarios-turnos';
        if ($path === $weekPath || ($path === $base && ($params['schedule_week'] ?? '') === '1')) {
            $this->storeLegacyNavigation('checador_schedule_week_navigation',
                $sameLocality ? self::scheduleWeekQueryParameters($params) : []);
            self::redirect($weekPath);
        }
        if ($path === $historyPath || ($path === $base && ($params['schedule_history'] ?? '') === '1')) {
            $historyFilters = self::scheduleHistoryQueryParameters($params);
            $legacyPage = self::positiveInteger($params['schedule_history_page'] ?? null);
            if ($legacyPage !== null && $legacyPage > 1) $historyFilters['page'] = (string) $legacyPage;
            $this->storeLegacyNavigation('checador_schedule_history_navigation',
                $sameLocality ? $historyFilters : [], true);
            self::redirect($historyPath);
        }

        if (!$sameLocality) {
            $safeFilters = [
                'date', 'from_date', 'to_date', 'period', 'year', 'month',
                'week_start', 'schedule_week', 'schedule_history',
            ];
            $params = array_intersect_key($params, array_flip($safeFilters));
        }

        $location = $path . ($params === []
            ? ''
            : '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986));
        self::redirect($location);
    }

    /** Resolve the target from the authorized session, including multi-station technical scheduling. */
    private function requestWorkplaceId(array $input, bool $technicalScheduling = false): ?int
    {
        $access = $technicalScheduling
            ? ChecadorAccessService::authorizeAdministrativeConsultation(null, 'module-context')
            : ChecadorAccessService::authorize(null);
        if (empty($access['allowed'])) return null;
        $sessionId = $this->sessionWorkplaceId($access);
        if ($sessionId === null) return null;
        if (array_key_exists('workplace_id', $input)
            && self::positiveInteger($input['workplace_id']) !== $sessionId) return null;
        return $sessionId;
    }

    /** Resolve the M04 target from the server session, with only the approved Autolavado exception. */
    private function requestM04TemplateWorkplaceId(array $input): ?int
    {
        $departmentId = ModuleStationService::getChecadorM04TemplateWorkplaceContext();
        if ($departmentId === ChecadorAccessService::AUTOLAVADO_LOCALITY_ID
            && (int) (Auth::user()?->id_puesto ?? 0) !== ChecadorAccessService::SYSTEMS_PUESTO_ID) {
            $requestedId = self::positiveInteger($input['workplace_id'] ?? null);
            if ($requestedId !== ChecadorAccessService::AUTOLAVADO_LOCALITY_ID
                || !(ChecadorAccessService::authorizeStationTemplateAdministration($departmentId)['allowed'] ?? false)) {
                return null;
            }
            return $departmentId;
        }

        return $this->requestWorkplaceId($input, true);
    }

    /** Resolve the report locality only from the current authorized session context. */
    private function sessionWorkplaceId(array $access): ?int
    {
        if (empty($access['allowed'])) {
            return null;
        }

        $context = ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY);
        $workplaceId = self::positiveInteger($context['id_depto'] ?? $context['id_estacion'] ?? null);
        $authorizedIds = array_map('intval', array_column($access['workplaces'] ?? [], 'id'));

        if ($workplaceId === null) {
            return null;
        }
        $workplaceAuthorization = !empty($access['read_only'])
            ? ChecadorAccessService::authorizeSystemsAdministrativeRead($workplaceId)
            : ChecadorAccessService::authorize($workplaceId);
        if (!in_array($workplaceId, $authorizedIds, true)
            || empty($workplaceAuthorization['allowed'])) {
            ModuleStationService::setContext(ChecadorAccessService::MODULE_KEY, null, null);
            return null;
        }

        return $workplaceId;
    }

    private static function creationRequestUuid(): string
    {
        return sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6)));
    }

    /** Build presentation-only M01 examples; this method performs no database or API access. */
    private static function m01SyntheticDetailPreviewRows(string $date): array
    {
        if (!self::isCivilDate($date)) {
            throw new \InvalidArgumentException('Synthetic M01 preview date is invalid.');
        }

        $event = static function (int $workerId, int $ordinal, string $clock, string $role, ?int $segmentOrdinal) use ($date): array {
            $utc = (new \DateTimeImmutable($date . ' ' . $clock, new \DateTimeZone('America/Mexico_City')))
                ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            return [
                'event_uuid' => sprintf('e7500000-0000-4000-8000-%012d', (($workerId - 900000) * 100) + $ordinal),
                'id_dispositivo' => null,
                'ocurrido_at_utc' => $utc,
                'metodo_captura' => 'SYNTHETIC_PREVIEW',
                'processing_status' => 'SYNTHETIC_ONLY',
                'integrity' => ['status' => 'UNVERIFIABLE'],
                'pairing_role' => $role,
                'segment_ordinal' => $segmentOrdinal,
            ];
        };
        $schedule = static function (string $status, array $segments = []): array {
            return [
                'estado_jornada' => $status,
                'horario_local' => $status === 'SCHEDULED' ? [
                    'timezone' => 'America/Mexico_City',
                    'segmentos' => $segments,
                ] : null,
            ];
        };
        $segment = static fn(int $ordinal, string $start, string $end): array => [
            'ordinal' => $ordinal,
            'tipo_segmento' => 'WORK',
            'hora_inicio_local' => $start,
            'hora_fin_local' => $end,
            'dia_offset_inicio' => 0,
            'dia_offset_fin' => 0,
        ];
        $makeRow = static function (
            int $workerId,
            string $name,
            string $employeeNumber,
            array $effectiveSchedule,
            array $events,
            string $status,
            string $journeyStatus,
            ?int $incidenceCount
        ) use ($date): array {
            $slots = array_fill_keys(['ENTRY:1', 'EXIT:1', 'ENTRY:2', 'EXIT:2'], [
                'event' => null,
                'time_local' => null,
                'ambiguous' => false,
            ]);
            $additional = [];
            foreach ($events as $event) {
                $role = (string) ($event['pairing_role'] ?? '');
                $ordinal = is_int($event['segment_ordinal'] ?? null) ? $event['segment_ordinal'] : null;
                $key = in_array($role, ['ENTRY', 'EXIT'], true) && $ordinal !== null
                    ? $role . ':' . $ordinal
                    : '';
                if ($key !== '' && array_key_exists($key, $slots)) {
                    $local = (new \DateTimeImmutable((string) $event['ocurrido_at_utc'], new \DateTimeZone('UTC')))
                        ->setTimezone(new \DateTimeZone('America/Mexico_City'));
                    $slots[$key] = [
                        'event' => $event,
                        'time_local' => ['date' => $local->format('Y-m-d'), 'time' => $local->format('H:i'), 'utc' => (string) $event['ocurrido_at_utc']],
                        'ambiguous' => false,
                    ];
                } else {
                    $additional[] = $event;
                }
            }
            return [
                'worker_id' => $workerId,
                'full_name' => $name,
                'employee_number' => $employeeNumber,
                'schedule' => $effectiveSchedule,
                'schedule_error' => $effectiveSchedule['estado_jornada'] === 'UNKNOWN' ? 'schedule_unverified' : null,
                'slots' => $slots,
                'additional_events' => $additional,
                'status' => $status,
                'journey_status' => $journeyStatus,
                'evaluated' => $journeyStatus !== 'NOT_EVALUATED',
                'evaluated_raw_event_count' => $journeyStatus === 'NOT_EVALUATED' ? null : count($events),
                'evaluated_raw_events' => $journeyStatus === 'NOT_EVALUATED' ? null : $events,
                'incidence_count' => $incidenceCount,
                'no_absence_inference' => true,
                'preview_date' => $date,
            ];
        };

        $fourPunches = [
            $event(900001, 1, '08:00:00', 'ENTRY', 1),
            $event(900001, 2, '12:00:00', 'EXIT', 1),
            $event(900001, 3, '13:00:00', 'ENTRY', 2),
            $event(900001, 4, '17:00:00', 'EXIT', 2),
        ];
        $twoPunches = [
            $event(900002, 1, '08:05:00', 'ENTRY', 1),
            $event(900002, 2, '17:02:00', 'EXIT', 1),
        ];
        $entryOnly = [$event(900003, 1, '08:12:00', 'ENTRY', 1)];
        $reviewEvents = [
            $event(900005, 1, '08:00:00', 'ENTRY', 1),
            $event(900005, 2, '12:00:00', 'EXIT', 1),
            $event(900005, 3, '13:15:00', 'UNMATCHED', null),
        ];
        $rows = [
            900001 => $makeRow(900001, 'Ana Mercado', 'EMP-1041', $schedule('SCHEDULED', [$segment(1, '08:00:00', '12:00:00'), $segment(2, '13:00:00', '17:00:00')]), $fourPunches, 'evaluated', 'EVALUATED', 0),
            900002 => $makeRow(900002, 'Luis Navarro', 'EMP-1042', $schedule('SCHEDULED', [$segment(1, '08:00:00', '17:00:00')]), $twoPunches, 'evaluated', 'EVALUATED', 0),
            900003 => $makeRow(900003, 'Carla Salas', 'EMP-1043', $schedule('SCHEDULED', [$segment(1, '08:00:00', '17:00:00')]), $entryOnly, 'incomplete', 'REVIEW_REQUIRED', 0),
            900004 => $makeRow(900004, 'Diego Molina', 'EMP-1044', $schedule('DAY_OFF'), [], 'no_observed_event', 'DAY_OFF', 0),
            900005 => $makeRow(900005, 'Elena Fuentes', 'EMP-1045', $schedule('SCHEDULED', [$segment(1, '08:00:00', '17:00:00')]), $reviewEvents, 'review', 'REVIEW_REQUIRED', 1),
            900006 => $makeRow(900006, 'Marcos Gil', 'EMP-1046', $schedule('UNKNOWN'), [], 'incomplete', 'NOT_EVALUATED', null),
        ];

        return [
            'attendance_rows' => $rows,
            'administrative_incidences' => [900005 => [[
                'category' => 'PERMISSION',
                'date_range' => ['start_date' => $date, 'end_date' => $date],
                'current_status' => 'PENDING_REVIEW',
                'current_revision' => 1,
                'uuid_incidencia' => 'f1200005-0000-4000-8000-000000000005',
                'source_classification' => 'SYNTHETIC_DEMO_FIXTURE',
            ]]],
        ];
    }

    /** Build M01's isolated local fixture without SQL, API calls, or Motor evaluation. */
    private static function readM01SyntheticAttendance(
        int $workplaceId,
        string $date,
        ?int $requestedWorkerId,
        bool $requestedWorkerInvalid
    ): array {
        $unavailable = static function (string $message, ?array $timezone = null, array $roster = []): array {
            return [
                'state' => 'unavailable',
                'state_message' => $message,
                'timezone' => $timezone,
                'events' => [],
                'attendance_events' => [],
                'attendance_coverage' => [
                    'status' => 'synthetic_qa_fixture_partial',
                    'complete' => false,
                    'message' => 'La demostración usa únicamente respuestas sintéticas locales.',
                ],
                'attendance_roster' => $roster,
                'worker_options' => [],
                'selected_worker_id' => null,
                'scheduled_comodines' => ['status' => 'not_queried', 'workers' => [], 'message' => ''],
                'attendance_rows' => [],
                'effective_schedules' => [],
                'effective_schedule_errors' => [],
                'journeys' => [],
                'journey_evaluation_state' => 'not_evaluated',
            ];
        };

        // Existing fixtures are scoped to their reserved development station and date.
        // Never fall through to SQL/API or an operational roster for other context.
        if (!ChecadorDailyReadService::demoModeEnabled()
            || $workplaceId !== 14
            || $date !== ChecadorDailyReadService::demoReferenceDate()) {
            return $unavailable('La demostración sintética no está configurada para este centro y fecha.');
        }
        if ($requestedWorkerInvalid) {
            return $unavailable('El filtro de colaborador no es válido.');
        }

        $fixturePreview = self::m01SyntheticDetailPreviewRows($date);
        $fixtureRows = $fixturePreview['attendance_rows'] ?? [];
        if ($requestedWorkerId !== null && !isset($fixtureRows[$requestedWorkerId])) {
            return $unavailable('El colaborador solicitado no pertenece al escenario sintético.');
        }
        $fixtureRows = $requestedWorkerId === null
            ? $fixtureRows
            : [$requestedWorkerId => $fixtureRows[$requestedWorkerId]];
        $workers = [];
        $events = [];
        $effectiveSchedules = [];
        foreach ($fixtureRows as $workerId => &$row) {
            $profile = [
                'worker_id' => (int) $workerId,
                'full_name' => (string) $row['full_name'],
                'employee_number' => (string) $row['employee_number'],
            ];
            $workers[] = $profile;
            $effectiveSchedules[(int) $workerId] = $row['schedule'];
            foreach ($row['slots'] as $slot) {
                if (is_array($slot['event'] ?? null)) $events[] = $slot['event'];
            }
            foreach ($row['additional_events'] as $event) $events[] = $event;
            $row['incidence_count'] = $row['incidence_count'] ?? null;
        }
        unset($row);
        $timezone = ['timezone' => 'America/Mexico_City'];
        $roster = ['status' => 'demo_fixture', 'coverage' => 'isolated_local_fixture', 'workers' => $workers];

        return [
            'state' => 'success',
            'state_message' => '',
            'timezone' => $timezone,
            'events' => $events,
            'attendance_events' => $events,
            'attendance_coverage' => [
                'status' => 'synthetic_qa_fixture',
                'complete' => false,
                'message' => 'Datos sintéticos de demostración; no representan asistencia real.',
                'fixture_records' => count($events),
            ],
            'attendance_roster' => $roster,
            'worker_options' => $workers,
            'selected_worker_id' => $requestedWorkerId,
            'scheduled_comodines' => ['status' => 'not_queried', 'workers' => [], 'message' => ''],
            'attendance_rows' => $fixtureRows,
            'effective_schedules' => $effectiveSchedules,
            'effective_schedule_errors' => [],
            'journeys' => [],
            'journey_evaluation_state' => 'not_evaluated',
        ];
    }

    private static function safeSnapshotRef(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{32}\z/', $value) ? $value : null;
    }

    private static function canDisplayAttendanceRosterFallback(array $roster): bool
    {
        $status = (string) ($roster['status'] ?? '');
        $coverage = (string) ($roster['coverage'] ?? '');
        $workers = $roster['workers'] ?? null;

        $verifiedRoster = (in_array($status, ['current_roster_only', 'ready'], true) && $coverage === 'current_active_roster')
            || ($status === 'ready' && $coverage === 'historical_versioned_membership')
            || ($status === 'partial' && $coverage === 'current_roster_historical_unverified');

        return $verifiedRoster
            && is_array($workers)
            && $workers !== [];
    }

    private static function readDailySqlAttendance(
        int $workplaceId,
        string $date,
        ?int $requestedWorkerId,
        bool $requestedWorkerInvalid,
        array $authorizedWorkplaceIds,
        array $workerCatalog,
        ?array $defaultDateResolution,
        ?array &$periodContext = null
    ): array {
        $empty = [
            'state' => 'error',
            'state_message' => 'Las marcaciones observadas no están disponibles en este momento.',
            'sql_read_success' => false,
            'timezone' => null,
            'events' => [],
            'attendance_events' => [],
            'attendance_coverage' => ['status' => 'not_available', 'complete' => false, 'message' => 'No se confirmó la lectura SQL.'],
            'attendance_roster' => $workerCatalog,
            'roster_fallback_allowed' => self::canDisplayAttendanceRosterFallback($workerCatalog),
            'worker_options' => [],
            'worker_options_status' => (string) ($workerCatalog['status'] ?? 'unavailable'),
            'worker_options_message' => (string) ($workerCatalog['message'] ?? ''),
            'selected_worker_id' => null,
            'scheduled_comodines' => ['status' => 'not_queried', 'workers' => [], 'message' => ''],
            'attendance_rows' => [],
            'observed_only_events' => [],
            'effective_schedules' => [],
            'effective_schedule_errors' => [],
            'coverage_read_status' => 'unavailable',
            'coverage_by_worker' => [],
            'administrative_incidences' => [],
            'administrative_errors' => [],
            'journey_evaluation_state' => 'not_evaluated',
        ];
        $catalogWorkers = is_array($workerCatalog['workers'] ?? null) ? $workerCatalog['workers'] : [];
        $catalogById = [];
        foreach ($catalogWorkers as $profile) {
            if (!is_array($profile)) continue;
            $id = self::positiveInteger($profile['worker_id'] ?? null);
            $name = trim((string) ($profile['full_name'] ?? ''));
            if ($id !== null && $name !== '' && $name !== 'Nombre no disponible') {
                $catalogById[$id] = $profile;
            }
        }
        $empty['worker_options'] = array_values($catalogById);
        $sortProfiles = static function (array &$profiles): void {
            usort($profiles, static function (array $left, array $right): int {
                $nameOrder = strnatcasecmp((string) ($left['full_name'] ?? ''), (string) ($right['full_name'] ?? ''));
                return $nameOrder !== 0
                    ? $nameOrder
                    : ((int) ($left['worker_id'] ?? 0) <=> (int) ($right['worker_id'] ?? 0));
            });
        };
        $sortProfiles($empty['worker_options']);
        $fallbackRows = static function (array $profiles, ?int $workerFilter): array {
            $rows = [];
            foreach ($profiles as $profile) {
                if (!is_array($profile)) continue;
                $id = self::positiveInteger($profile['worker_id'] ?? null);
                if ($id === null || ($workerFilter !== null && $id !== $workerFilter)) continue;
                $row = \App\Services\ChecadorAttendanceProjection::workerRow($profile, [], null, null);
                $row['status'] = 'punches_unavailable';
                $row['schedule'] = null;
                $row['schedule_error'] = 'persisted_schedule_not_requested';
                $row['worked_seconds'] = null;
                $row['worked_time_source'] = null;
                $row['incidence_count'] = null;
                $rows[$id] = $row;
            }
            return $rows;
        };
        $empty['attendance_rows'] = $fallbackRows($catalogWorkers, null);

        if ($requestedWorkerInvalid) {
            $empty['state'] = 'error';
            $empty['state_message'] = 'El filtro de colaborador no es válido.';
            $empty['roster_fallback_allowed'] = false;
            $empty['attendance_rows'] = [];
            return $empty;
        }

        if ($defaultDateResolution !== null) {
            if (($defaultDateResolution['ok'] ?? false) !== true) {
                $kind = (string) ($defaultDateResolution['error']['kind'] ?? 'database_unavailable');
                $empty['state'] = 'unavailable';
                $empty['state_message'] = $kind === 'timezone_unresolved'
                    ? 'No se pudo confirmar la zona horaria histórica para la fecha local actual.'
                    : 'No fue posible resolver la fecha local mediante la fuente SQL autorizada.';
                $empty['attendance_rows'] = $fallbackRows($catalogWorkers, $requestedWorkerId);
                return $empty;
            }
            if ((string) ($defaultDateResolution['data']['local_date'] ?? '') !== $date) {
                $empty['state'] = 'error';
                $empty['state_message'] = 'La fecha local no coincide con la resolución horaria confirmada.';
                $empty['roster_fallback_allowed'] = false;
                $empty['attendance_rows'] = [];
                return $empty;
            }
        }

        if ($periodContext !== null) {
            $reader = $periodContext['daily_reader'] ??= new ChecadorDailyAttendanceSqlReadService();
        } else {
            $reader = new ChecadorDailyAttendanceSqlReadService();
        }
        $read = $reader->readDay($workplaceId, $date, $authorizedWorkplaceIds, $requestedWorkerId);
        if (!($read['ok'] ?? false)) {
            $kind = (string) ($read['error']['kind'] ?? 'database_unavailable');
            $empty['state'] = $kind === 'locality_not_authorized' ? 'error' : 'unavailable';
            $empty['state_message'] = match ($kind) {
                'locality_not_authorized' => 'La localidad seleccionada no está autorizada para esta consulta.',
                'timezone_unresolved' => 'No se pudo confirmar la zona horaria histórica de la localidad.',
                'station_mapping_unavailable' => 'No se pudo confirmar el vínculo único entre la estación y la localidad.',
                'schema_unavailable' => 'La estructura SQL necesaria para leer las marcaciones no está disponible.',
                'read_limit_exceeded' => 'La lectura excede el límite seguro; no se muestran resultados parciales.',
                default => 'No fue posible consultar las marcaciones persistidas. Se conserva el padrón autorizado sólo como referencia.',
            };
            if ($requestedWorkerId !== null && !isset($catalogById[$requestedWorkerId])) {
                $empty['state'] = 'error';
                $empty['state_message'] = 'El colaborador seleccionado no puede confirmarse dentro del padrón autorizado.';
                $empty['roster_fallback_allowed'] = false;
                $empty['attendance_rows'] = [];
                $empty['worker_options'] = [];
                return $empty;
            }
            $empty['selected_worker_id'] = $requestedWorkerId;
            $empty['attendance_rows'] = $fallbackRows($catalogWorkers, $requestedWorkerId);
            return $empty;
        }

        $timezone = (string) $read['timezone'];
        $dateCatalog = (new ChecadorAttendanceRosterService())->workersForAttendanceFilter(
            $workplaceId,
            $date,
            $timezone,
            false
        );
        $rosterUsable = ($dateCatalog['status'] ?? '') === 'ready'
            || (($dateCatalog['status'] ?? '') === 'partial' && ($dateCatalog['coverage'] ?? '') === 'incomplete')
            || (($dateCatalog['coverage'] ?? '') === 'current_active_roster' && (string) $read['local_date'] === $date);
        $attendanceRoster = $rosterUsable
            ? $dateCatalog
            : array_merge($dateCatalog, ['workers' => []]);
        $rosterById = [];
        foreach (is_array($attendanceRoster['workers'] ?? null) ? $attendanceRoster['workers'] : [] as $profile) {
            if (!is_array($profile)) continue;
            $id = self::positiveInteger($profile['worker_id'] ?? null);
            if ($id !== null) $rosterById[$id] = $profile;
        }

        $coverageRead = $reader->readPersistedCoverageForDate(
            $workplaceId,
            $date,
            $authorizedWorkplaceIds,
            $requestedWorkerId
        );
        $coverageReadStatus = ($coverageRead['ok'] ?? false) === true
            ? (string) ($coverageRead['data']['status'] ?? 'ready')
            : 'unavailable';
        $coverageByWorker = is_array($coverageRead['data']['by_worker'] ?? null)
            ? $coverageRead['data']['by_worker'] : [];
        foreach ($coverageByWorker as $coverageWorkerId => $coverage) {
            if (!is_array($coverage) || ($coverage['status'] ?? '') !== 'authorized') continue;
            $profile = is_array($coverage['worker_profile'] ?? null) ? $coverage['worker_profile'] : [];
            $profileId = self::positiveInteger($profile['worker_id'] ?? null);
            $profileName = trim((string) ($profile['full_name'] ?? ''));
            if ($profileId !== (int) $coverageWorkerId || $profileName === '' || $profileName === 'Nombre no disponible') {
                $coverageByWorker[$coverageWorkerId] = ['status' => 'conflict'];
                continue;
            }
            // Keyed union prevents a worker from appearing twice when already in the locality roster.
            $rosterById[$profileId] = $rosterById[$profileId] ?? $profile;
        }

        $persistedJourneyRead = self::readPersistedDailyJourneys(
            $workplaceId,
            $date,
            $requestedWorkerId,
            $timezone,
            $rosterById
        );
        $journeysByWorker = is_array($persistedJourneyRead['journeys'] ?? null)
            ? $persistedJourneyRead['journeys']
            : [];

        $events = is_array($read['events'] ?? null) ? $read['events'] : [];
        $observedIds = [];
        $eventsByRosterWorker = [];
        $unrosteredEvents = [];
        $membershipResolver = new \App\Services\WorkerWorkplaceAssignmentResolver();
        foreach ($events as $event) {
            if (!is_array($event)) continue;
            $workerId = self::positiveInteger($event['id_personal_resuelto'] ?? null);
            if ($workerId === null) {
                $unrosteredEvents[] = [
                    'event' => $event,
                    'worker_label' => 'Colaborador no identificado',
                    'membership_label' => 'La identidad no está resuelta; no se atribuye a una persona.',
                ];
                continue;
            }
            $observedIds[$workerId] = true;
            $occurredAtUtc = trim((string) ($event['ocurrido_at_utc'] ?? ''));
            $membership = preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $occurredAtUtc) === 1
                ? $membershipResolver->resolveAssignments($workerId, str_replace(' ', 'T', $occurredAtUtc) . 'Z')
                : ['status' => 'DATA_INVALID', 'assignments' => []];
            $assignments = is_array($membership['assignments'] ?? null) ? $membership['assignments'] : [];
            $belongsToLocalityAtEvent = ($membership['status'] ?? '') === 'RESOLVED_SINGLE'
                && count($assignments) === 1
                && (int) ($assignments[0]['workplace_id'] ?? 0) === $workplaceId;
            $hasAuthorizedCoverage = ($coverageByWorker[$workerId]['status'] ?? '') === 'authorized'
                && (int) ($coverageByWorker[$workerId]['effective_workplace_id'] ?? 0) === $workplaceId;
            if (isset($rosterById[$workerId]) && ($belongsToLocalityAtEvent || $hasAuthorizedCoverage)) {
                $eventsByRosterWorker[$workerId][] = $event;
                continue;
            }
            $membershipLabel = match (true) {
                ($membership['status'] ?? '') === 'RESOLVED_NONE' => 'No existe una adscripción canónica efectiva confirmada al momento del evento.',
                ($membership['status'] ?? '') === 'RESOLVED_MULTIPLE' => 'Hay varias adscripciones efectivas; el evento no se atribuye al padrón.',
                ($membership['status'] ?? '') === 'RESOLVED_SINGLE'
                    && (int) ($assignments[0]['workplace_id'] ?? 0) !== $workplaceId => 'La adscripción efectiva corresponde a otra localidad; el evento no se atribuye al padrón.',
                ($membership['status'] ?? '') === 'RESOLVED_SINGLE'
                    && (int) ($assignments[0]['workplace_id'] ?? 0) === $workplaceId => 'La adscripción histórica coincide con la localidad, pero la persona no aparece en el padrón acreditado para esta fecha.',
                ($dateCatalog['status'] ?? '') === 'partial' => 'Padrón parcial: no se pudo confirmar la adscripción histórica de este trabajador.',
                default => 'No se pudo confirmar la adscripción canónica efectiva al momento del evento.',
            };
            $unrosteredEvents[] = [
                'event' => $event,
                'worker_id' => $workerId,
                'worker_label' => 'Referencia RH ' . $workerId . ' · nombre no disponible',
                'membership_label' => $membershipLabel,
            ];
        }

        $observedProfiles = (new ChecadorAttendanceRosterService())->observedProfiles(
            array_map('intval', array_keys($observedIds)),
            false
        );
        foreach ($unrosteredEvents as &$observed) {
            $workerId = self::positiveInteger($observed['worker_id'] ?? null);
            $profile = $workerId === null ? null : ($observedProfiles[$workerId] ?? null);
            if (is_array($profile)) {
                $name = trim((string) ($profile['full_name'] ?? ''));
                if ($name !== '' && $name !== 'Nombre no disponible') {
                    $observed['worker_label'] = $name . ' · ID ' . $workerId;
                }
            }
        }
        unset($observed);

        $allowedSelectedWorker = $requestedWorkerId === null
            || isset($rosterById[$requestedWorkerId])
            || isset($observedIds[$requestedWorkerId]);
        if (!$allowedSelectedWorker) {
            $empty['state'] = 'error';
            $empty['state_message'] = 'El colaborador seleccionado no aparece en el padrón ni en las marcaciones de la localidad autorizada.';
            $empty['roster_fallback_allowed'] = false;
            $empty['attendance_rows'] = [];
            $empty['observed_only_events'] = [];
            return $empty;
        }

        $profiles = $rosterById + array_intersect_key($observedProfiles, $observedIds);
        $workerOptions = $profiles;
        $workerOptions = array_values(array_filter($workerOptions, static function (array $profile): bool {
            $name = trim((string) ($profile['full_name'] ?? ''));
            return $name !== '' && $name !== 'Nombre no disponible';
        }));
        $sortProfiles($workerOptions);
        // M01 may present persisted assignment facts without materializing a journey.
        // The M01 locality authorization has already been checked above.
        $assignmentCells = [];
        $assignmentReadOk = false;
        $actor = Auth::user();
        $monday = ChecadorWeeklyScheduleService::monday($date);
        if ($actor !== null && $monday !== null) {
            $rosterValues = array_values($rosterById);
            $rosterKey = implode(',', array_keys($rosterById));
            $scheduleCacheKey = $monday . '|' . $rosterKey;
            if ($periodContext !== null && array_key_exists($scheduleCacheKey, $periodContext['schedules_by_monday'])) {
                $cachedSchedule = $periodContext['schedules_by_monday'][$scheduleCacheKey];
                if ($cachedSchedule['ok']) {
                    foreach ($cachedSchedule['matrix_workers'] as $scheduleWorker) {
                        $assignmentCells[(int) $scheduleWorker['worker_id']] = $scheduleWorker['cells'][$date] ?? null;
                    }
                    $assignmentReadOk = true;
                }
            } else {
                $scheduleReader = new ChecadorWeeklyScheduleSqlReadService(
                    static fn($user, int $locality): bool => (int) ($user->id ?? 0) === (int) ($actor->id ?? 0)
                        && in_array($locality, $authorizedWorkplaceIds, true)
                        && (ChecadorAccessService::authorize($locality)['allowed'] ?? false) === true
                );
                $scheduleRead = $scheduleReader->readWeek($actor, $workplaceId, $monday, $rosterValues);
                if (($scheduleRead['ok'] ?? false) === true) {
                    $scheduleData = $scheduleRead['data'];
                    $matrix = ChecadorWeeklyScheduleService::matrix($rosterValues, $scheduleData['assignments_by_worker'], $scheduleData['templates_by_id'], $monday);
                    if ($periodContext !== null) {
                        $periodContext['schedules_by_monday'][$scheduleCacheKey] = ['ok' => true, 'matrix_workers' => $matrix['workers']];
                    }
                    foreach ($matrix['workers'] as $scheduleWorker) {
                        $assignmentCells[(int) $scheduleWorker['worker_id']] = $scheduleWorker['cells'][$date] ?? null;
                    }
                    $assignmentReadOk = true;
                } elseif ($periodContext !== null) {
                    $periodContext['schedules_by_monday'][$scheduleCacheKey] = ['ok' => false, 'matrix_workers' => []];
                }
            }
        }
        foreach ($rosterById as $workerId => $_profile) {
            $coverage = is_array($coverageByWorker[$workerId] ?? null) ? $coverageByWorker[$workerId] : null;
            if (($coverage['status'] ?? '') === 'authorized') {
                $template = is_array($coverage['template'] ?? null) ? $coverage['template'] : null;
                $assignmentCells[$workerId] = [
                    'status' => ($coverage['schedule_kind'] ?? '') === 'DAY_OFF' ? 'rest' : 'assigned',
                    'label' => ($coverage['schedule_kind'] ?? '') === 'DAY_OFF'
                        ? 'Descanso con cobertura autorizada'
                        : (string) ($template['nombre'] ?? 'Turno'),
                    'assignment_type' => 'TEMPORAL',
                    'template' => $template,
                ];
                continue;
            }

            $cell = $assignmentCells[$workerId] ?? null;
            if (is_array($cell) && ($cell['assignment_type'] ?? '') === 'TEMPORAL') {
                $assignmentCells[$workerId] = [
                    'status' => 'coverage_unverified',
                    'label' => 'Asignación temporal sin cobertura confirmada',
                    'assignment' => null,
                    'template' => null,
                ];
            }
            if (($coverage['status'] ?? '') === 'conflict') {
                $assignmentCells[$workerId] = [
                    'status' => 'coverage_conflict',
                    'label' => 'Cobertura no concluyente',
                    'assignment' => null,
                    'template' => null,
                ];
            }
        }
        $attendanceRows = [];
        $evaluationActor = Auth::user();
        if ($periodContext !== null && is_bool($periodContext['can_read_evaluations'] ?? null)) {
            $canReadEvaluations = $periodContext['can_read_evaluations'];
        } else {
            $canReadEvaluations = $evaluationActor !== null && (ChecadorAccessService::authorizeEvaluation($workplaceId)['allowed'] ?? false) === true;
            if ($periodContext !== null) {
                $periodContext['can_read_evaluations'] = $canReadEvaluations;
            }
        }
        $evaluationReader = $canReadEvaluations ? new \App\Services\ChecadorAdjustmentSqlReadService() : null;
        foreach ($rosterById as $workerId => $profile) {
            if ($requestedWorkerId !== null && $requestedWorkerId !== $workerId) continue;
            $journey = $journeysByWorker[$workerId] ?? null;
            $row = \App\Services\ChecadorAttendanceProjection::workerRow(
                $profile,
                $eventsByRosterWorker[$workerId] ?? [],
                $journey,
                $timezone
            );
            $row['authorized_early_departure'] = is_array($journey)
                ? ($journey['authorized_early_departure'] ?? null)
                : null;
            if (($persistedJourneyRead['ok'] ?? false) !== true) {
                $row['status'] = 'journey_unavailable';
                $row['journey_status'] = 'RESULT_NOT_AVAILABLE';
                $row['journey_message'] = (string) ($persistedJourneyRead['message'] ?? 'No fue posible leer los resultados persistidos de Jornada.');
                $row['schedule'] = null;
                $row['schedule_error'] = (string) ($persistedJourneyRead['error'] ?? 'sql_unavailable');
            } elseif ($journey === null && ($persistedJourneyRead['excluded_unverified_count'] ?? 0) > 0) {
                $row['status'] = 'journey_unavailable';
                $row['journey_status'] = 'RESULT_NOT_AVAILABLE';
                $row['journey_message'] = 'Hay jornadas cuya identidad, adscripción o asignación de origen no pudo verificarse.';
                $row['schedule'] = null;
                $row['schedule_error'] = 'persisted_journey_unverified';
            } elseif ($journey === null) {
                $row['journey_message'] = 'Jornada pendiente de evaluación.';
                $row['schedule'] = null;
                $cell = $assignmentCells[$workerId] ?? null;
                $cellStatus = (string) ($cell['status'] ?? 'unavailable');
                $coverageAuthorized = ($coverageByWorker[$workerId]['status'] ?? '') === 'authorized';
                if (($assignmentReadOk || $coverageAuthorized) && $cellStatus === 'assigned') {
                    $template = $cell['template'];
                    $row['schedule'] = ['estado_jornada'=>'SCHEDULED', 'nombre'=>(string) ($template['nombre'] ?? ''),
                        'source'=>$coverageAuthorized ? 'persisted_coverage' : 'assigned',
                        'horario_local'=>['timezone'=>$timezone, 'segmentos'=>$template['segmentos'] ?? []],
                        'coverage'=>$coverageAuthorized ? ($cell['coverage'] ?? null) : null];
                    $row['schedule_error'] = null;
                } elseif (($assignmentReadOk || $coverageAuthorized) && $cellStatus === 'rest') {
                    $row['schedule'] = ['estado_jornada'=>'DAY_OFF', 'source'=>$coverageAuthorized ? 'persisted_coverage' : 'assigned',
                        'coverage'=>$coverageAuthorized ? ($cell['coverage'] ?? null) : null];
                    $row['schedule_error'] = null;
                } elseif ($cellStatus === 'coverage_conflict') {
                    $row['schedule_error'] = 'coverage_conflict';
                } elseif ($cellStatus === 'coverage_unverified') {
                    $row['schedule_error'] = 'coverage_unavailable';
                } else {
                    $row['schedule_error'] = $assignmentReadOk ? $cellStatus : 'assignment_read_failed';
                }
            } else {
                $row['schedule'] = is_array($journey['schedule_projection'] ?? null) ? $journey['schedule_projection'] : null;
                $row['schedule_error'] = $row['schedule'] === null ? 'persisted_schedule_details_unavailable' : null;
                $row['p1_status'] = $journey['p1_status'] ?? null;
                $row['p2_status'] = $journey['p2_status'] ?? null;
                $row['automatic_lateness'] = is_array($journey['automatic_lateness'] ?? null)
                    ? $journey['automatic_lateness'] : null;
                $row['temporary_attendance'] = is_array($journey['temporary_attendance'] ?? null)
                    ? $journey['temporary_attendance'] : null;
                $row['journey_trace'] = [
                    'journey_id' => $journey['id'] ?? null,
                    'pairing_id' => $journey['pairing']['id'] ?? null,
                    'calculation_id' => $journey['calculation']['id'] ?? null,
                    'p1_revision' => $journey['provenance']['p1_revision'] ?? null,
                    'p2_revision' => $journey['provenance']['p2_revision'] ?? null,
                ];
                $row['journey_message'] = self::persistedJourneyStatusMessage($journey);
                $row['status'] = \App\Services\ChecadorAttendanceProjection::persistedJourneyStatus($journey);
            }
            $row['worked_seconds'] = is_int($journey['calculation']['segundos_trabajados_totales'] ?? null)
                ? $journey['calculation']['segundos_trabajados_totales']
                : null;
            $row['worked_time_source'] = $row['worked_seconds'] !== null ? 'persisted_p2' : null;
            $row['schedule_differences'] = \App\Services\ChecadorAttendanceProjection::factualScheduleDifferences($journey);
            $row['administrative_evaluation'] = null;
            if ($evaluationReader !== null && is_array($journey)) {
                $evaluationRead = $evaluationReader->evaluationsForWorkerPeriod($evaluationActor, $workplaceId, (int) $workerId, $date, $date);
                if (($evaluationRead['ok'] ?? false) === true && ($evaluationRead['data']['excluded_unverified_count'] ?? -1) === 0) {
                    $row['administrative_evaluation'] = \App\Services\ChecadorAttendanceProjection::currentAdministrativeEvaluation(
                        $evaluationRead['data']['items'] ?? [], $journey
                    );
                }
            }
            $row['incidence_count'] = null;
            $attendanceRows[$workerId] = $row;
        }

        $administrativeIncidences = [];
        $administrativeErrors = [];
        $actor = Auth::user();
        if ($actor !== null && $attendanceRows !== []) {
            $incidenceReader = new \App\Services\ChecadorM01IncidenceReadService();
            $attendanceWorkerIds = array_map('intval', array_keys($attendanceRows));
            if ($periodContext !== null && count($attendanceWorkerIds) > 1 && method_exists($incidenceReader, 'readForWorkersInRange')) {
                if ($periodContext['incidences_range_by_worker'] === null && $periodContext['incidences_range_error'] === null) {
                    $rangeRead = $incidenceReader->readForWorkersInRange(
                        $actor,
                        $workplaceId,
                        (string) $periodContext['start_date'],
                        (string) $periodContext['end_date'],
                        $attendanceWorkerIds,
                        $authorizedWorkplaceIds
                    );
                    if (($rangeRead['ok'] ?? false) === true) {
                        $periodContext['incidences_range_by_worker'] = $rangeRead['data']['by_worker'] ?? [];
                    } else {
                        $periodContext['incidences_range_error'] = (string) ($rangeRead['error']['kind'] ?? 'read_unavailable');
                    }
                }
                if ($periodContext['incidences_range_error'] !== null) {
                    $errorKind = (string) $periodContext['incidences_range_error'];
                    foreach ($attendanceWorkerIds as $attendanceWorkerId) {
                        $administrativeErrors[$attendanceWorkerId] = $errorKind;
                        $attendanceRows[$attendanceWorkerId]['incidence_count'] = null;
                    }
                } else {
                    $rangeMap = $periodContext['incidences_range_by_worker'] ?? [];
                    $missingWorkerIds = array_values(array_filter(
                        $attendanceWorkerIds,
                        static fn(int $wid): bool => !array_key_exists($wid, $rangeMap)
                    ));
                    if ($missingWorkerIds !== []) {
                        $extraRead = $incidenceReader->readForWorkersInRange(
                            $actor,
                            $workplaceId,
                            (string) $periodContext['start_date'],
                            (string) $periodContext['end_date'],
                            $missingWorkerIds,
                            $authorizedWorkplaceIds
                        );
                        if (($extraRead['ok'] ?? false) === true) {
                            foreach ($extraRead['data']['by_worker'] ?? [] as $wid => $entry) {
                                $rangeMap[(int) $wid] = $entry;
                            }
                            $periodContext['incidences_range_by_worker'] = $rangeMap;
                        } else {
                            $extraErr = (string) ($extraRead['error']['kind'] ?? 'read_unavailable');
                            foreach ($missingWorkerIds as $wid) {
                                $administrativeErrors[$wid] = $extraErr;
                                $attendanceRows[$wid]['incidence_count'] = null;
                            }
                        }
                    }
                    foreach ($attendanceWorkerIds as $attendanceWorkerId) {
                        if (isset($administrativeErrors[$attendanceWorkerId])) continue;
                        $allItems = $rangeMap[$attendanceWorkerId]['items'] ?? [];
                        $dayItems = [];
                        foreach ($allItems as $item) {
                            $itemStart = (string) ($item['date_range']['start_date'] ?? '');
                            $itemEnd = (string) ($item['date_range']['end_date'] ?? '');
                            if ($itemStart !== '' && $itemEnd !== '' && $itemStart <= $date && $itemEnd >= $date) {
                                $dayItems[] = $item;
                            }
                        }
                        $administrativeIncidences[$attendanceWorkerId] = $dayItems;
                        $attendanceRows[$attendanceWorkerId]['incidence_count'] = count($dayItems);
                    }
                }
            } elseif (count($attendanceWorkerIds) > 1 && method_exists($incidenceReader, 'readForWorkers')) {
                $bulkIncidenceRead = $incidenceReader->readForWorkers(
                    $actor,
                    $workplaceId,
                    $date,
                    $attendanceWorkerIds,
                    $authorizedWorkplaceIds
                );
                if (($bulkIncidenceRead['ok'] ?? false) === true) {
                    $byWorker = $bulkIncidenceRead['data']['by_worker'] ?? [];
                    foreach ($attendanceWorkerIds as $attendanceWorkerId) {
                        $entry = $byWorker[$attendanceWorkerId] ?? ['items' => [], 'count' => 0];
                        $administrativeIncidences[$attendanceWorkerId] = $entry['items'] ?? [];
                        $attendanceRows[$attendanceWorkerId]['incidence_count'] = (int) ($entry['count'] ?? 0);
                    }
                } else {
                    $errorKind = (string) ($bulkIncidenceRead['error']['kind'] ?? 'read_unavailable');
                    foreach ($attendanceWorkerIds as $attendanceWorkerId) {
                        $administrativeErrors[$attendanceWorkerId] = $errorKind;
                        $attendanceRows[$attendanceWorkerId]['incidence_count'] = null;
                    }
                }
            } else {
                foreach ($attendanceWorkerIds as $attendanceWorkerId) {
                    $incidenceRead = $incidenceReader->readForWorker(
                        $actor,
                        $workplaceId,
                        $date,
                        $attendanceWorkerId,
                        $authorizedWorkplaceIds
                    );
                    if (($incidenceRead['ok'] ?? false) === true) {
                        $administrativeIncidences[$attendanceWorkerId] = $incidenceRead['data']['items'] ?? [];
                        $attendanceRows[$attendanceWorkerId]['incidence_count'] = (int) ($incidenceRead['data']['count'] ?? 0);
                    } else {
                        $administrativeErrors[$attendanceWorkerId] = (string) ($incidenceRead['error']['kind'] ?? 'read_unavailable');
                        $attendanceRows[$attendanceWorkerId]['incidence_count'] = null;
                    }
                }
            }
        }
        $unrosteredEvents = array_values(array_filter($unrosteredEvents, static function (array $item) use ($requestedWorkerId): bool {
            return $requestedWorkerId === null || (int) ($item['worker_id'] ?? 0) === $requestedWorkerId;
        }));

        $scheduledComodines = [
            'status' => $coverageReadStatus,
            'workers' => array_values(array_map(static fn(array $coverage): array => [
                'worker_id' => (int) ($coverage['worker_id'] ?? 0),
                'effective_workplace_id' => (int) ($coverage['effective_workplace_id'] ?? 0),
                'schedule_kind' => (string) ($coverage['schedule_kind'] ?? ''),
                'template_name' => (string) ($coverage['template']['nombre'] ?? ''),
            ], array_filter($coverageByWorker, static fn(array $coverage): bool => ($coverage['status'] ?? '') === 'authorized'))),
            'message' => $coverageReadStatus === 'unavailable'
                ? 'No se pudo confirmar la cobertura persistida.'
                : '',
        ];
        $eventCount = count($events);
        $empty['state'] = 'success';
        $empty['state_message'] = '';
        $empty['sql_read_success'] = true;
        $empty['timezone'] = ['timezone' => $timezone, 'from_utc' => $read['from_utc'], 'to_utc' => $read['to_utc']];
        $empty['events'] = $events;
        $empty['attendance_events'] = $events;
        $empty['attendance_coverage'] = [
            'status' => 'source_completeness_unknown',
            'complete' => false,
            'message' => 'Lectura SQL viva: se presentan sólo eventos persistidos en esta consulta; no se confirma sincronización completa ni ausencia física.',
            'sql_records_read' => $eventCount,
        ];
        $empty['attendance_roster'] = $attendanceRoster;
        $empty['roster_fallback_allowed'] = false;
        $empty['worker_options'] = $workerOptions;
        $empty['worker_options_status'] = (string) ($dateCatalog['status'] ?? 'unavailable');
        $empty['worker_options_message'] = (string) ($dateCatalog['message'] ?? '');
        $empty['selected_worker_id'] = $requestedWorkerId;
        $empty['scheduled_comodines'] = $scheduledComodines;
        $empty['attendance_rows'] = $attendanceRows;
        $empty['weekly_journeys'] = $journeysByWorker;
        $empty['weekly_journeys_complete'] = ($persistedJourneyRead['ok'] ?? false) === true
            && ($persistedJourneyRead['excluded_unverified_count'] ?? 0) === 0;
        $empty['coverage_read_status'] = $coverageReadStatus;
        $empty['coverage_by_worker'] = $coverageByWorker;
        $empty['administrative_incidences'] = $administrativeIncidences;
        $empty['administrative_errors'] = $administrativeErrors;
        $empty['observed_only_events'] = $unrosteredEvents;
        $empty['effective_schedules'] = [];
        $empty['effective_schedule_errors'] = array_fill_keys(array_keys($rosterById), 'persisted_schedule_projection_unavailable');
        return $empty;
    }

    /** Reads only already-persisted C01 projections; this method never invokes the Motor. */
    private static function readPersistedDailyJourneys(
        int $workplaceId,
        string $date,
        ?int $workerId,
        string $timezone,
        array $rosterById
    ): array {
        if ($rosterById === [] || ($workerId !== null && !isset($rosterById[$workerId]))) {
            return ['ok' => true, 'journeys' => [], 'error' => null, 'message' => ''];
        }
        $reader = new \App\Services\ChecadorJourneySqlReadService();
        $journeys = [];
        $expectedTotal = null;
        $expectedPages = null;
        $excludedUnverifiedCount = null;
        $page = 1;
        do {
            $result = $reader->read($workplaceId, $date, $date, $workerId, $page, 100);
            if (($result['ok'] ?? false) !== true || !is_array($result['data'] ?? null)) {
                $error = (string) ($result['error'] ?? 'sql_unavailable');
                $message = match ($error) {
                    'permission_denied' => 'La lectura de resultados de Jornada no está autorizada para esta localidad.',
                    'schema_unavailable' => 'El esquema SQL de resultados P1/P2 no está disponible.',
                    'persisted_data_inconsistent' => 'Los resultados persistidos de Jornada no son consistentes; no se asignan posiciones.',
                    'result_limit_exceeded' => 'La consulta de Jornada excede el límite seguro; no se muestran resultados parciales.',
                    default => 'No fue posible leer los resultados P1/P2 persistidos desde MariaDB.',
                };
                return ['ok' => false, 'journeys' => [], 'error' => $error, 'message' => $message];
            }
            $data = $result['data'];
            $excluded = $data['excluded_unverified_count'] ?? null;
            if (!is_int($excluded) || $excluded < 0 || ($excludedUnverifiedCount !== null && $excludedUnverifiedCount !== $excluded)) {
                return ['ok' => false, 'journeys' => [], 'error' => 'persisted_data_inconsistent',
                    'message' => 'No se pudo verificar el conjunto de jornadas excluidas.'];
            }
            $excludedUnverifiedCount = $excluded;
            $pagination = is_array($data['pagination'] ?? null) ? $data['pagination'] : [];
            $total = (int) ($pagination['total_records'] ?? -1);
            $pages = (int) ($pagination['total_pages'] ?? 0);
            if ($total < 0 || $pages < 1 || $pages > 50
                || ($expectedTotal !== null && $expectedTotal !== $total)
                || ($expectedPages !== null && $expectedPages !== $pages)) {
                return ['ok' => false, 'journeys' => [], 'error' => 'persisted_data_inconsistent',
                    'message' => 'El conjunto paginado de resultados de Jornada cambió o no es válido; no se asignan posiciones.'];
            }
            $expectedTotal = $total;
            $expectedPages = $pages;
            foreach (is_array($data['journeys'] ?? null) ? $data['journeys'] : [] as $journey) {
                if (!is_array($journey)) {
                    return ['ok' => false, 'journeys' => [], 'error' => 'persisted_data_inconsistent',
                        'message' => 'Una fila persistida de Jornada no tiene una proyección válida.'];
                }
                $id = self::positiveInteger($journey['worker_id'] ?? null);
                $context = is_array($journey['context'] ?? null) ? $journey['context'] : [];
                if ($id === null || !isset($rosterById[$id])
                    || (int) ($context['id_estacion'] ?? 0) !== $workplaceId
                    || (int) ($context['id_personal'] ?? 0) !== $id
                    || (string) ($context['fecha_local'] ?? '') !== $date
                    || (string) ($context['timezone'] ?? '') !== $timezone
                    || isset($journeys[$id])) {
                    return ['ok' => false, 'journeys' => [], 'error' => 'persisted_data_inconsistent',
                        'message' => 'La identidad, localidad, fecha o zona horaria de una Jornada no coincide con la consulta M01.'];
                }
                $journey['schedule_projection'] = self::persistedScheduleProjection($journey['schedule'] ?? null, $timezone);
                $journey['p1_status'] = is_string($journey['pairing']['estado_pareo'] ?? null)
                    ? $journey['pairing']['estado_pareo'] : null;
                $journey['p2_status'] = is_string($journey['calculation']['estado_calculo'] ?? null)
                    ? $journey['calculation']['estado_calculo'] : null;
                $journeys[$id] = $journey;
            }
            $page++;
        } while ($page <= ($expectedPages ?? 1));

        if (count($journeys) > ($expectedTotal ?? 0)) {
            return ['ok' => false, 'journeys' => [], 'error' => 'persisted_data_inconsistent',
                'message' => 'La lectura de Jornada devolvió más registros que el total confirmado.'];
        }
        return ['ok' => true, 'journeys' => $journeys, 'error' => null, 'message' => '',
            'excluded_unverified_count' => $excludedUnverifiedCount ?? 0];
    }

    /** Adapts the stored schedule snapshot for the existing M01 view without resolving or recalculating it. */
    private static function persistedScheduleProjection(mixed $schedule, string $timezone): ?array
    {
        if (!is_array($schedule)) return null;
        $status = strtoupper(trim((string) ($schedule['estado_jornada'] ?? '')));
        if ($status === '') return null;
        $projection = ['estado_jornada' => $status, 'horario_local' => null];
        if ($status !== 'SCHEDULED') return $projection;
        $json = $schedule['payload_segmentos_json'] ?? null;
        if (!is_string($json) || trim($json) === '') return null;
        $segments = json_decode($json, true);
        if (!is_array($segments) || json_last_error() !== JSON_ERROR_NONE) return null;
        foreach ($segments as $segment) {
            if (!is_array($segment)) return null;
        }
        $projection['horario_local'] = ['timezone' => $timezone, 'segmentos' => $segments];
        return $projection;
    }

    private static function persistedJourneyStatusMessage(array $journey): string
    {
        $labels = [
            'CALCULATED' => 'cálculo persistido', 'PARTIAL_DATA' => 'datos parciales',
            'PENDING_SYNC' => 'sincronización pendiente', 'AMBIGUOUS' => 'resultado ambiguo',
            'WORKPLACE_MISMATCH' => 'localidad no coincidente', 'DAY_OFF_RECORDED' => 'descanso persistido',
            'UNSCHEDULED_RECORDED' => 'sin horario registrado', 'UNKNOWN_SCHEDULE' => 'horario desconocido',
            'UNMATCHED_NO_PUNCHES' => 'sin marcaciones asociadas', 'PAIRED' => 'pareo persistido',
            'PENDING_SYNC_COMPLETION' => 'completitud de sincronización pendiente',
            'AMBIGUOUS_PAIRING' => 'pareo ambiguo', 'PARTIAL_MISSING_IN' => 'entrada de segmento no disponible',
            'PARTIAL_MISSING_OUT' => 'salida de segmento no disponible', 'REVIEW_REQUIRED' => 'requiere revisión',
            'PENDING_REVIEW' => 'pendiente de revisión',
        ];
        $parts = [];
        foreach (['p1_status' => 'P1', 'p2_status' => 'P2'] as $field => $prefix) {
            $code = strtoupper(trim((string) ($journey[$field] ?? '')));
            if ($code !== '') $parts[] = $prefix . ': ' . ($labels[$code] ?? 'estado persistido ' . $code);
        }
        if (($journey['pairing_current_status'] ?? '') === 'ready'
            && trim((string) ($journey['p1_status'] ?? '')) !== ''
            && trim((string) ($journey['p2_status'] ?? '')) === '') {
            $parts[] = 'P2: pendiente para el pareo vigente';
        }
        if ($parts === []) {
            return ($journey['pairing_current_status'] ?? '') === 'missing'
                ? 'Jornada materializada; todavía no hay una revisión P1/P2 persistida.'
                : 'No hay estado P1/P2 disponible en la proyección persistida.';
        }
        return implode(' · ', $parts);
    }

    private static function m06AdministrativeIncidenceSqlService(): \App\Services\ChecadorAdministrativeIncidenceSqlService
    {
        return new \App\Services\ChecadorAdministrativeIncidenceSqlService();
    }

    private static function m06WriteErrorMessage(string $error): string
    {
        return match ($error) {
            'permission_denied' => 'No tienes permiso efectivo para esta operación en la localidad seleccionada.',
            'worker_scope_unverified' => 'No se confirmó la adscripción canónica del trabajador durante todo el periodo.',
            'registration_deadline_expired' => 'El plazo de registro configurado para esta localidad ya venció.',
            'policy_unavailable', 'workplace_timezone_unresolved' => 'No se pudo confirmar la política M11 y zona horaria para el periodo.',
            'historical_policy_unavailable' => 'No se pudo verificar la política M11 vigente en el periodo original. No se generó una nueva revisión y la solicitud sigue pendiente de autorización de Dirección.',
            'idempotency_conflict' => 'La clave de reintento ya corresponde a otros datos. No se creó otra incidencia.',
            'schema_preflight_failed' => 'La estructura SQL requerida no está disponible; no se guardó el cambio.',
            'readback_unconfirmed' => 'No se confirmó el cambio mediante lectura SQL; no se muestra éxito.',
            'worker_not_found' => 'El trabajador ya no está activo en el padrón autorizado.',
            'incidence_not_found' => 'La incidencia no existe en la localidad autorizada.',
            'stale_revision_conflict' => 'La incidencia cambió desde que la abriste. Actualiza la página antes de volver a intentar.',
            'invalid_lifecycle_transition' => 'El estado actual no permite esta acción.',
            'request_motive_invalid' => 'La solicitud original no tiene un motivo válido. No se generó una revisión nueva.',
            'request_provenance_unavailable' => 'No se pudo identificar la revisión concreta que debe decidirse. No se modificó la incidencia.',
            'authorization_note_unavailable' => 'Esta localidad aún no admite guardar una nota separada de autorización; el motivo original permanece intacto.',
            'authorization_changed_retry', 'authorization_context_changed', 'authorization_scope_changed' => 'La autorización o el alcance cambió durante la operación. Actualiza el registro antes de volver a intentar.',
            'authorization_evidence_unavailable' => 'No se pudo guardar la evidencia de autorización; la operación se revirtió completamente.',
            'persisted_data_inconsistent' => 'El maestro y su última revisión no coinciden. Se detuvo el cambio para proteger el historial.',
            'category_retired' => 'El tipo de incidencia «Comisión oficial» ya no está disponible para nuevos registros.',
            'invalid_request' => 'Los datos de la operación no son válidos.',
            default => 'No se pudo confirmar el cambio SQL. No se muestra éxito.',
        };
    }

    private static function loadSnapshotState(string $ref, int $userId, int $workplaceId, string $date): ?array
    {
        $states = Session::get('checador_level1_snapshots', []);
        $state = is_array($states) ? ($states[$ref] ?? null) : null;
        if (!is_array($state)
            || (int) ($state['user_id'] ?? 0) !== $userId
            || (int) ($state['workplace_id'] ?? 0) !== $workplaceId
            || (string) ($state['date'] ?? '') !== $date) return null;
        $expiresAt = strtotime((string) ($state['snapshot']['expires_at'] ?? ''));
        return $expiresAt !== false && $expiresAt <= time() ? ['expired' => true] : $state;
    }

    private static function saveSnapshotState(string $ref, array $state): void
    {
        $states = Session::get('checador_level1_snapshots', []);
        if (!is_array($states)) $states = [];
        $states[$ref] = $state;
        Session::set('checador_level1_snapshots', $states);
    }
}
