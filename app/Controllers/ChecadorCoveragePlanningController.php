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
use App\Services\ChecadorCoverageBaselineSqlReadService;
use App\Services\ChecadorWeeklyScheduleService;
use App\Services\ModuleStationService;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Native Portal3 controller for Planeación de cobertura (Checador · Dirección de Operaciones).
 *
 * Uses existing institutional authentication and Checador ACL without creating parallel
 * permissions. Reads real institutional operational data exclusively in read-only SQL mode
 * via ChecadorCoverageBaselineSqlReadService; never writes to MariaDB, never queries salaries,
 * and never calls API V2 over HTTP.
 */
final class ChecadorCoveragePlanningController extends BaseController
{
    private const DIRECCION_OPERACIONES_PUESTO_ID = 13;
    private const BASELINE_DATA_URL = '/departamento-operativo/recursos-humanos/checador/planeacion-cobertura/datos';
    private const DEFAULT_TIMEZONE = 'America/Mexico_City';

    /**
     * Evaluate server-side access using existing Portal3/Checador authorization boundaries.
     *
     * @param callable():?object|null $userResolver Test seam; production uses Auth::user().
     * @param callable():array<string,mixed>|null $accessResolver Test seam; production uses ChecadorAccessService::authorize().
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
        Breadcrumb::add('Planeación de cobertura', '');

        $enginePath = PUBLIC_PATH . '/assets/js/departamento-operativo/2-recursos-humanos/checador.coverage-planning.engine.js';
        $initPath = PUBLIC_PATH . '/assets/js/departamento-operativo/2-recursos-humanos/checador.coverage-planning.init.js';
        $engineVersion = @filemtime($enginePath) ?: 1;
        $initVersion = @filemtime($initPath) ?: 1;

        View::render(
            'departamento-operativo/2-recursos-humanos/checador/coverage-planning',
            [
                'title' => 'Planeación de cobertura',
                'selectedWorkplaceId' => $selectedWorkplaceId,
                'selectedDepartmentId' => $selectedDepartmentId,
                'selectedWorkplaceName' => $selectedWorkplaceName,
                'nombreBadgeEstacion' => $selectedWorkplaceName !== '' ? $selectedWorkplaceName : 'Todas las estaciones',
                'weekStart' => $weekStart,
                'baselineDataUrl' => self::BASELINE_DATA_URL,
                'csrfToken' => CsrfToken::token(),
                'moduleStationKey' => ChecadorAccessService::MODULE_KEY,
                'moduleStationForceSelector' => true,
                'moduleStationPlaceholder' => 'Todas las estaciones',
                'links' => [],
                'scripts' => [
                    asset('libs/apexcharts/dist/apexcharts.min.js'),
                    asset('js/core/module-station-selector.js'),
                    asset('js/departamento-operativo/2-recursos-humanos/checador.coverage-planning.engine.js') . '?v=' . $engineVersion,
                    asset('js/departamento-operativo/2-recursos-humanos/checador.coverage-planning.init.js') . '?v=' . $initVersion,
                ],
            ],
            'departamento-operativo'
        );
    }

    /**
     * Read-only authenticated POST JSON endpoint returning real institutional baseline
     * for authorized localities. Uses POST body + CSRF to keep the browser URL strictly clean.
     */
    public function baselineData(): void
    {
        $gate = self::evaluateAccess();
        if (!$gate['allowed']) {
            if ($gate['status'] === 401) {
                JsonResponse::unauthorized('Debes iniciar sesión para consultar Planeación de cobertura.');
            }
            JsonResponse::forbidden('No tienes autorización para consultar Planeación de cobertura.');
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

        $requestedWeek = is_scalar($payload['week_start'] ?? null) ? trim((string) $payload['week_start']) : null;
        if ($requestedWeek !== null && $requestedWeek !== '' && ChecadorWeeklyScheduleService::monday($requestedWeek) === null) {
            JsonResponse::send(
                [
                    'success' => false,
                    'error' => ['code' => 'invalid_week_start', 'message' => 'Selecciona una fecha de semana válida.'],
                ],
                422,
                ['Cache-Control' => 'private, no-store']
            );
        }

        $requestedWorkplaceRaw = $payload['workplace_id'] ?? null;
        if ($requestedWorkplaceRaw !== null && $requestedWorkplaceRaw !== '' && $requestedWorkplaceRaw !== 'all') {
            $requestedWorkplaceId = filter_var((string) $requestedWorkplaceRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $authorizedIds = array_map(static fn(array $w): int => (int) ($w['id'] ?? 0), $gate['workplaces']);
            if ($requestedWorkplaceId === false || !in_array((int) $requestedWorkplaceId, $authorizedIds, true)) {
                JsonResponse::forbidden('La localidad solicitada no forma parte de tu alcance autorizado.');
            }
        }

        $result = (new ChecadorCoverageBaselineSqlReadService())->readBaseline(
            $user,
            $gate['access'],
            $requestedWeek !== '' ? $requestedWeek : null
        );

        if (empty($result['ok'])) {
            JsonResponse::send(
                [
                    'success' => false,
                    'error' => $result['error'] ?? [
                        'code' => 'baseline_read_unavailable',
                        'message' => 'No fue posible consultar la información institucional en este momento.',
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
}
