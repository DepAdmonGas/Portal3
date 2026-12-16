<?php
declare(strict_types=1);

// This isolated runtime harness loads the production controller and route table,
// then executes all three AS01 handlers without a database or external services.
namespace App\Core {
    final class ResponseSent extends \RuntimeException
    {
        public function __construct(public readonly array $payload, public readonly int $status)
        { parent::__construct('HTTP response captured'); }
    }

    final class Request
    {
        public static function method(): string { return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')); }
        public static function query(): array { return $_GET; }
        public static function json(): array { return $GLOBALS['as01_json'] ?? []; }
    }

    final class Auth
    {
        public static function user(): ?object { return $GLOBALS['as01_actor'] ?? null; }
        public static function check(): bool { return self::user() !== null; }
    }

    final class CsrfToken
    {
        public static function validate(string $token): bool { return $token === 'as01-runtime-token'; }
        public static function token(): string { return 'as01-runtime-token'; }
    }

    final class JsonResponse
    {
        public static function send(array $payload, int $status = 200, array $headers = []): never
        { throw new ResponseSent($payload, $status); }
    }

    final class View
    {
        public static function render(string $view, array $data = [], string $layout = 'main'): void
        {
            ob_start();
            self::renderPartial($view, $data);
            $GLOBALS['as01_rendered_html'] = (string) ob_get_clean();
        }

        public static function renderPartial(string $view, array $data = []): void
        {
            extract($data, EXTR_SKIP);
            $path = dirname(__DIR__) . '/app/Views/' . $view . '.php';
            require $path;
        }
    }

    final class Route
    {
        public static function auth(array $handler): \Closure { return self::direct($handler); }
        public static function guest(array $handler): \Closure { return self::direct($handler); }
        public static function middleware(array $middlewares, array $handler): \Closure { return self::direct($handler); }

        private static function direct(array $handler): \Closure
        {
            return static function (...$params) use ($handler): mixed {
                [$controller, $method] = $handler;
                $class = 'App\\Controllers\\' . $controller;
                return (new $class())->$method(...$params);
            };
        }
    }
}

namespace App\Models {
    final class Usuario
    {
        public int $id = 65001;
    }
}

namespace App\Controllers {
    class BaseController {}
}

namespace App\Services {
    final class ChecadorAccessService
    {
        public const MODULE_KEY = 'checador';
        public static function authorize(?int $workplaceId = null): array
        { return ['allowed' => true, 'workplaces' => [['id' => 1, 'nombre' => 'Localidad de prueba']], 'position_id' => (int) ($GLOBALS['as01_position_id'] ?? 6)]; }
        public static function authorizeIncidenceRead(int $workplaceId): array { return ['allowed' => $workplaceId === 1]; }
        public static function authorizeEvaluation(int $workplaceId): array { return ['allowed' => false]; }
    }

    final class ModuleStationService
    {
        public static function getContext(string $key): ?array { return $GLOBALS['as01_context'] ?? null; }
        public static function setContext(string $key, ?int $stationId, ?int $departmentId): void
        { $GLOBALS['as01_context'] = $stationId !== null ? ['id_estacion' => $stationId] : ($departmentId !== null ? ['id_depto' => $departmentId] : null); }
        public static function setChecadorWorkplaceContext(int $workplaceId): bool
        { if ($workplaceId !== 1) return false; self::setContext('checador', 1, null); return true; }
    }

    final class ChecadorDailyAttendanceSqlReadService
    {
        public function resolveCurrentLocalDay(int $workplaceId, array $authorizedWorkplaceIds): array
        { return ['ok' => true, 'data' => ['local_date' => $GLOBALS['as01_current_date'] ?? '2026-11-30']]; }
        public function readDay(int $workplaceId, string $date, array $authorizedWorkplaceIds, ?int $workerId = null): array
        { return ['ok' => true, 'timezone' => 'America/Mexico_City', 'local_date' => $date, 'events' => [], 'from_utc' => $date . 'T00:00:00Z', 'to_utc' => $date . 'T23:59:59Z']; }
        public function readPersistedCoverageForDate(int $workplaceId, string $date, array $authorizedWorkplaceIds, ?int $workerId = null): array
        { return ['ok' => true, 'data' => ['status' => 'ready', 'by_worker' => []]]; }
    }

    final class ChecadorAttendanceRosterService
    {
        public function workersForAttendanceFilter(int $workplaceId, string $date, string $timezone, bool $unused): array
        { return ['status' => 'ready', 'coverage' => 'complete', 'workers' => [['worker_id' => 101, 'full_name' => 'Colaborador AS01 sintético', 'employee_number' => 'AS01-101']]]; }
        public function observedProfiles(array $workerIds, bool $unused): array { return []; }
    }

    final class ChecadorJourneySqlReadService
    {
        public function read(int $workplaceId, string $start, string $end, ?int $workerId, int $page, int $perPage): array
        { return ['ok' => true, 'data' => ['pagination' => ['total_records' => 0, 'total_pages' => 1], 'excluded_unverified_count' => 0, 'journeys' => []]]; }
    }

    final class WorkerWorkplaceAssignmentResolver
    {
        public function resolveAssignments(int $workerId, string $occurredAt): array { return ['status' => 'RESOLVED_NONE', 'assignments' => []]; }
    }

    final class ChecadorM01IncidenceReadService
    {
        public function readForWorker(object $actor, int $workplaceId, string $localDate, int $workerId, array $authorizedIds): array
        { return ['ok' => true, 'data' => ['items' => $GLOBALS['as01_incidence_items'] ?? [], 'count' => count($GLOBALS['as01_incidence_items'] ?? [])]]; }
    }

    final class ChecadorAdministrativeIncidenceSqlService
    {
        public const CATEGORIES = ['VACATION', 'PERMISSION', 'DISABILITY', 'AUTHORIZED_LATENESS', 'AUTHORIZED_EARLY_DEPARTURE', 'OFFICIAL_MISSION'];
        public function listForWorkplace(object $actor, int $workplaceId, array $filters, int $page, int $perPage, string $sortBy, string $sortDirection): array
        {
            $items = $GLOBALS['as01_incidence_items'] ?? [];
            $total = count($items);
            $pagination = array_replace([
                'page' => $page, 'per_page' => $perPage, 'total_records' => $total,
                'total_pages' => $total === 0 ? 0 : (int) ceil($total / $perPage),
            ], $GLOBALS['as01_pagination_override'] ?? []);
            return ['ok' => true, 'data' => ['items' => $items, 'pagination' => $pagination]];
        }
    }

    final class ChecadorWeeklyScheduleSqlReadService
    {
        public function __construct(?callable $authorizeRead = null) {}
        public function readWeek(\App\Models\Usuario $user, int $workplaceId, string $monday, array $workers): array
        { return ['ok' => true, 'data' => ['assignments_by_worker' => [], 'templates_by_id' => []]]; }
    }
}

namespace {
    require_once __DIR__ . '/../vendor/autoload.php';
    $periodCapsule = new \Illuminate\Database\Capsule\Manager();
    $periodCapsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    $periodCapsule->setAsGlobal();
    $periodCapsule->bootEloquent();
    require_once __DIR__ . '/../app/Controllers/ChecadorController.php';
    $GLOBALS['as01_actor'] = new \App\Models\Usuario();
    $GLOBALS['as01_incidence_items'] = [];
    $GLOBALS['as01_context'] = ['id_estacion' => 1];
    $as01Period = \App\Services\ChecadorPayrollPeriodService::currentForDate(1, '2026-11-30');
    if (!is_array($as01Period)) throw new RuntimeException('No se resolvió el periodo sintético de AS01.');
    $as01PeriodContext = [
        'period_year' => $as01Period['year'], 'period_number' => $as01Period['number'],
    ];

    function as01Assert(bool $condition, string $message): void
    {
        if (!$condition) throw new RuntimeException($message);
        echo "PASS $message\n";
    }

    $dispatcher = FastRoute\simpleDispatcher(require __DIR__ . '/../routes/web.php');
    $cases = [
        ['GET', '/departamento-operativo/recursos-humanos/checador/asistencia-semanal'],
        ['POST', '/departamento-operativo/recursos-humanos/checador/asistencia-semanal/data'],
        ['POST', '/departamento-operativo/recursos-humanos/checador/asistencia-semanal/detalle'],
    ];
    foreach ($cases as [$method, $path]) {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $path;
        $_SERVER['CONTENT_TYPE'] = $method === 'POST' ? 'application/json' : '';
        $_SERVER['HTTP_X_REQUESTED_WITH'] = $method === 'POST' ? 'XMLHttpRequest' : '';
        $_SERVER['HTTP_X_CSRF_TOKEN'] = $method === 'POST' ? 'as01-runtime-token' : '';
        $_GET = [];
        $GLOBALS['as01_json'] = match ($path) {
            '/departamento-operativo/recursos-humanos/checador/asistencia-semanal/data' => $as01PeriodContext + ['workplace_id' => 1],
            '/departamento-operativo/recursos-humanos/checador/asistencia-semanal/detalle' => $as01PeriodContext + ['workplace_id' => 1, 'worker_id' => 101, 'date' => '2026-11-30'],
            default => [],
        };
        $GLOBALS['as01_rendered_html'] = '';
        $route = $dispatcher->dispatch($method, $path);
        as01Assert($route[0] === FastRoute\Dispatcher::FOUND, "$method $path está registrada");

        if ($method === 'GET') {
            ($route[1])(...array_values($route[2]));
            as01Assert(str_contains($GLOBALS['as01_rendered_html'], 'id="weekly-attendance-container"')
                && str_contains($GLOBALS['as01_rendered_html'], 'Colaborador AS01 sintético'),
                'GET ejecuta ChecadorController y renderiza la vista PHP semanal');
            continue;
        }

        try {
            ($route[1])(...array_values($route[2]));
            throw new RuntimeException("$path no devolvió respuesta de validación");
        } catch (App\Core\ResponseSent $response) {
            if (str_ends_with($path, '/data')) {
                as01Assert($response->status === 200 && ($response->payload['success'] ?? null) === true
                    && str_contains((string) ($response->payload['html'] ?? ''), 'Colaborador AS01 sintético'),
                    'POST data ejecuta proyección y renderizado PHP con datos sintéticos aislados');
            } else {
                as01Assert($response->status === 200 && ($response->payload['success'] ?? null) === true
                    && (($response->payload['data']['worker_name'] ?? '') === 'Colaborador AS01 sintético')
                    && is_array($response->payload['data']['attendance_presentation'] ?? null)
                    && is_string($response->payload['data']['attendance_presentation']['label'] ?? null)
                    && is_string($response->payload['data']['attendance_presentation']['class'] ?? null),
                    'POST detalle ejecuta el controlador, proyecta el detalle y entrega la clasificación compartida');
            }
        }
    }

    $detailRoute = $dispatcher->dispatch('POST', '/departamento-operativo/recursos-humanos/checador/asistencia-semanal/detalle');
    $readDetail = static function (array $items) use ($detailRoute, $as01PeriodContext): array {
        $GLOBALS['as01_incidence_items'] = $items;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/departamento-operativo/recursos-humanos/checador/asistencia-semanal/detalle';
        $_SERVER['CONTENT_TYPE'] = 'application/json';
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        $_SERVER['HTTP_X_CSRF_TOKEN'] = 'as01-runtime-token';
        $GLOBALS['as01_json'] = $as01PeriodContext + ['workplace_id' => 1, 'worker_id' => 101, 'date' => '2026-11-30'];
        try { ($detailRoute[1])(...array_values($detailRoute[2])); }
        catch (App\Core\ResponseSent $response) { return $response->payload['data'] ?? []; }
        throw new RuntimeException('El controlador no respondió al detalle M06 sintético.');
    };
    $activeLateness = static fn(array $overrides = []): array => array_replace([
        'worker_id' => 101, 'workplace_id' => 1, 'scope' => 'WORKER', 'category' => 'AUTHORIZED_LATENESS',
        'start_date' => '2026-11-30', 'end_date' => '2026-11-30', 'current_status' => 'ACTIVE', 'current_revision' => 2,
        'revisions' => [
            ['revision_number' => 1, 'status' => 'PENDING_APPROVAL', 'approved_by_user_id' => null, 'reason' => 'Original'],
            ['revision_number' => 2, 'status' => 'ACTIVE', 'approved_by_user_id' => 13, 'reason' => 'Autorizada'],
        ],
    ], $overrides);
    $weeklyJsonScenario = getenv('AS01_EMIT_WEEKLY_JSON');
    if (is_string($weeklyJsonScenario) && $weeklyJsonScenario !== '') {
        $weekStart = getenv('AS01_WEEK_START') ?: '2026-11-30';
        $emitPeriod = \App\Services\ChecadorPayrollPeriodService::currentForDate(1, $weekStart);
        $GLOBALS['as01_position_id'] = (int) (getenv('AS01_POSITION_ID') ?: 6);
        $GLOBALS['as01_context'] = ['id_estacion' => 1];
        $GLOBALS['as01_json'] = [
            'workplace_id' => 1, 'period_year' => $emitPeriod['year'] ?? 0,
            'period_number' => $emitPeriod['number'] ?? 0,
        ];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/departamento-operativo/recursos-humanos/checador/asistencia-semanal/data';
        $_SERVER['CONTENT_TYPE'] = 'application/json';
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        $_SERVER['HTTP_X_CSRF_TOKEN'] = 'as01-runtime-token';
        $_GET = [];
        $emitRoute = $dispatcher->dispatch('POST', $_SERVER['REQUEST_URI']);
        try {
            ($emitRoute[1])(...array_values($emitRoute[2]));
        } catch (App\Core\ResponseSent $response) {
            echo 'AS01_WEEKLY_JSON=' . json_encode($response->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
            exit($response->status === 200 ? 0 : 1);
        }
        throw new RuntimeException('El controlador no respondió al modo de integración semanal.');
    }
    $jsonScenario = getenv('AS01_EMIT_DETAIL_JSON');
    if (is_string($jsonScenario) && $jsonScenario !== '') {
        $date = getenv('AS01_DETAIL_DATE') ?: '2026-11-30';
        $weekStart = getenv('AS01_DETAIL_WEEK_START') ?: (string) \App\Services\ChecadorWeeklyScheduleService::monday($date);
        $detailPeriod = \App\Services\ChecadorPayrollPeriodService::currentForDate(1, $date);
        $GLOBALS['as01_position_id'] = (int) (getenv('AS01_POSITION_ID') ?: 6);
        $GLOBALS['as01_json'] = [
            'workplace_id' => 1,
            'worker_id' => 101,
            'period_year' => $detailPeriod['year'] ?? 0,
            'period_number' => $detailPeriod['number'] ?? 0,
            'date' => $date,
        ];
        $GLOBALS['as01_incidence_items'] = match ($jsonScenario) {
            'active' => [$activeLateness(['start_date' => $date, 'end_date' => $date])],
            'pending' => [$activeLateness([
                'start_date' => $date,
                'end_date' => $date,
                'current_status' => 'PENDING_APPROVAL',
            'revisions' => [['revision_number' => 2, 'status' => 'PENDING_APPROVAL', 'approved_by_user_id' => null, 'reason' => 'Pendiente']],
            ])],
            'rejected' => [$activeLateness([
                'start_date' => $date,
                'end_date' => $date,
                'current_status' => 'REJECTED',
                'revisions' => [['revision_number' => 2, 'status' => 'REJECTED', 'approved_by_user_id' => null, 'reason' => 'Rechazada']],
            ])],
            'revoked' => [$activeLateness([
                'start_date' => $date,
                'end_date' => $date,
                'current_status' => 'REVOKED',
                'revisions' => [['revision_number' => 2, 'status' => 'REVOKED', 'approved_by_user_id' => null, 'reason' => 'Revocada']],
            ])],
            default => [],
        };
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/departamento-operativo/recursos-humanos/checador/asistencia-semanal/detalle';
        $_SERVER['CONTENT_TYPE'] = 'application/json';
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        $_SERVER['HTTP_X_CSRF_TOKEN'] = 'as01-runtime-token';
        $emitRoute = $dispatcher->dispatch('POST', $_SERVER['REQUEST_URI']);
        try {
            ($emitRoute[1])(...array_values($emitRoute[2]));
        } catch (App\Core\ResponseSent $response) {
            echo 'AS01_CONTROLLER_JSON=' . json_encode($response->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
            exit($response->status === 200 ? 0 : 1);
        }
        throw new RuntimeException('El controlador no respondió al modo de integración JSON.');
    }
    as01Assert(($readDetail([])['authorized_lateness'] ?? null) === false, 'sin incidencia M06, el retardo autorizado queda desactivado');
    foreach (['PENDING_APPROVAL', 'REJECTED', 'REVOKED', 'UNKNOWN'] as $status) {
        $item = $activeLateness(['current_status' => $status, 'revisions' => [
            ['revision_number' => 2, 'status' => $status, 'approved_by_user_id' => null, 'reason' => null],
        ]]);
        as01Assert(($readDetail([$item])['authorized_lateness'] ?? null) === false, "M06 {$status} no habilita el retardo autorizado");
    }
    $activeWithoutEvaluation = $readDetail([$activeLateness()]);
    as01Assert(($activeWithoutEvaluation['authorized_lateness'] ?? null) === false
        && ($activeWithoutEvaluation['active_lateness_awaiting_evaluation'] ?? null) === true,
        'M06 ACTIVE sin evaluación efectiva vigente permanece como incidencia pendiente de aplicación');
    $approvedDetail = $readDetail([$activeLateness()]);
    as01Assert(($approvedDetail['incidence_reasons'][0]['original_reason'] ?? null) === 'Original'
        && ($approvedDetail['incidence_reasons'][0]['authorization_reason'] ?? null) === null,
        'la proyección conserva el motivo original y omite el motivo de autorización sin vínculo efectivo verificable');
    $GLOBALS['as01_pagination_override'] = ['total_records' => 101, 'total_pages' => 2];
    $incompleteRead = $readDetail([$activeLateness()]);
    as01Assert(($incompleteRead['authorized_lateness'] ?? null) === false
        && ($incompleteRead['incidence_reason_status'] ?? '') === 'unavailable', 'lectura M06 incompleta no afirma una autorización');
    unset($GLOBALS['as01_pagination_override']);
    foreach ([
        ['worker_id' => 102], ['workplace_id' => 2], ['start_date' => '2026-12-01'], ['scope' => 'WORKPLACE'],
        ['revisions' => [['revision_number' => 2, 'status' => 'ACTIVE', 'approved_by_user_id' => null, 'reason' => null]]],
    ] as $invalidContext) {
        as01Assert(($readDetail([array_replace($activeLateness(), $invalidContext)])['authorized_lateness'] ?? null) === false,
            'contexto o aprobación M06 incompletos no habilitan el retardo autorizado');
    }

    as01Assert(class_exists(App\Services\ChecadorAttendanceProjection::class)
        && class_exists(App\Services\ChecadorWeeklyAttendanceProjection::class),
        'los dos proyectores AS01 se resuelven por autoload en ejecución');
    $weekly = App\Services\ChecadorWeeklyAttendanceProjection::summarize('2026-11-30', []);
    as01Assert(($weekly['days']['2026-11-30']['status'] ?? '') === 'unavailable',
        'la proyección semanal ejecuta su contrato PHP con una semana vacía');
    echo "AS01_CONTROLLER_RUNTIME: 20 PASS / 0 FAIL\n";
}
