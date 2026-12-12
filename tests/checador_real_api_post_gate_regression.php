<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Models\Usuario;
use App\Services\ChecadorDailyReadService;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $message) use (&$passes, &$fails): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $message . "\n";
    $condition ? $passes++ : $fails++;
};

$keys = ['CHECADOR_TEMPORARY_ACCESS_POSTS_ENABLED', 'CHECADOR_M08_HUMAN_WRITER', 'APP_ENV', 'CHECADOR_API_REAL_POSTS_ENABLED', 'CHECADOR_ADVANCED_DEMO_ENABLED', 'CHECADOR_ADVANCED_DEMO_SCENARIO'];
$previous = [];
foreach ($keys as $key) {
    $previous[$key] = [array_key_exists($key, $_ENV), $_ENV[$key] ?? null, getenv($key)];
}
$set = static function (string $key, ?string $value): void {
    if ($value === null) {
        unset($_ENV[$key]);
        putenv($key);
        return;
    }
    $_ENV[$key] = $value;
    putenv($key . '=' . $value);
};
$restore = static function () use ($keys, $previous): void {
    foreach ($keys as $key) {
        [$wasSet, $envValue, $processValue] = $previous[$key];
        if ($wasSet) {
            $_ENV[$key] = $envValue;
        } else {
            unset($_ENV[$key]);
        }
        if ($processValue === false) {
            putenv($key);
        } else {
            putenv($key . '=' . $processValue);
        }
    }
};

$set('APP_ENV', 'dev');
$set('CHECADOR_API_REAL_POSTS_ENABLED', null);
$set('CHECADOR_ADVANCED_DEMO_ENABLED', 'false');
$set('CHECADOR_ADVANCED_DEMO_SCENARIO', null);

$networkCalls = 0;
$tokenCalls = 0;
$history = [];
$stack = HandlerStack::create(static function () use (&$networkCalls): never {
    $networkCalls++;
    throw new RuntimeException('Unexpected network operation in gate regression.');
});
$stack->push(Middleware::history($history));
$service = new ChecadorDailyReadService(
    new Client(['handler' => $stack, 'base_uri' => 'https://must-not-connect.invalid/', 'http_errors' => false]),
    static function (Usuario $user) use (&$tokenCalls): string {
        $tokenCalls++;
        return 'test-token';
    },
    'https://must-not-connect.invalid/'
);
$user = new Usuario();
$user->id = 123;
$uuid = 'c71e8400-e29b-41d4-a716-446655440001';

try {
    $set('APP_ENV', 'dev');
    $set('CHECADOR_API_REAL_POSTS_ENABLED', null);
    $set('CHECADOR_ADVANCED_DEMO_ENABLED', 'false');
    $set('CHECADOR_ADVANCED_DEMO_SCENARIO', null);
    $assert(!ChecadorDailyReadService::realApiPostOperationsEnabled(), 'real API POST gate defaults closed in local development');

    $postCalls = [
        $service->createDailyPunchSnapshot($user, 1, [
            'from_utc' => '2026-10-19T06:00:00Z',
            'to_utc' => '2026-10-20T06:00:00Z',
        ], 'snapshot-request-1'),
        $service->evaluateJourney($user, 558, 1, '2026-10-19'),
        $service->createIncidence($user, [
            'worker_id' => 558,
            'workplace_id' => 1,
            'category' => 'VACATION',
            'start_date' => '2026-10-20',
            'end_date' => '2026-10-20',
            'reason' => 'test-only payload',
        ], 'gate-create-1'),
        $service->lifecycleAction($user, 'inc-1', 'resolve', 1, 'gate-lifecycle-1', ['resolution_notes' => 'test-only payload']),
        $service->executeAdministrativeEvaluation($user, 558, 1, '2026-10-19', 'gate-evaluation-1', 1),
        $service->temporaryAccessAction($user, $uuid, 'authorize'),
    ];
    $assert(count($postCalls) === 6
        && array_reduce($postCalls, static fn(bool $ok, array $result): bool => $ok
            && ($result['ok'] ?? true) === false
            && ($result['error']['kind'] ?? '') === 'api_post_disabled', true),
        'snapshot, Journey, incidence, lifecycle, admin evaluation and temporary access POST operations fail closed');
    $assert($networkCalls === 0 && $tokenCalls === 0 && $history === [], 'closed POST gate runs before JWT creation and HTTP transport');

    $set('CHECADOR_TEMPORARY_ACCESS_POSTS_ENABLED', null);
    $set('CHECADOR_API_REAL_POSTS_ENABLED', 'true');
    $stillClosed = $service->temporaryAccessAction($user, $uuid, 'authorize');
    $assert(($stillClosed['error']['kind'] ?? '') === 'api_post_disabled' && $networkCalls === 0, 'global POST gate cannot enable Temporary Access');
    $set('CHECADOR_API_REAL_POSTS_ENABLED', null);
    $set('CHECADOR_TEMPORARY_ACCESS_POSTS_ENABLED', '1');
    $otherModule = $service->evaluateJourney($user, 558, 1, '2026-10-19');
    $assert(ChecadorDailyReadService::temporaryAccessApiPostOperationsEnabled() && !ChecadorDailyReadService::realApiPostOperationsEnabled() && ($otherModule['error']['kind'] ?? '') === 'api_post_disabled' && $networkCalls === 0, 'dedicated gate does not open other POST operations');
    $set('CHECADOR_API_REAL_POSTS_ENABLED', 'true');
    $assert(ChecadorDailyReadService::realApiPostOperationsEnabled(), 'explicit opt-in opens the gate only in a local development environment');
    $set('APP_ENV', 'production');
    $assert(!ChecadorDailyReadService::realApiPostOperationsEnabled(), 'the local gate remains closed in production even if its flag is present');
    $set('CHECADOR_API_REAL_POSTS_ENABLED', null);
    $set('APP_ENV', 'dev');
    $assert(!ChecadorDailyReadService::administrativeEvaluationApiPostOperationsEnabled(),
        'administrative evaluation keeps the explicit local API opt-in');
    $set('CHECADOR_API_REAL_POSTS_ENABLED', '1');
    $assert(ChecadorDailyReadService::administrativeEvaluationApiPostOperationsEnabled(),
        'administrative evaluation honors the existing local API opt-in');
    $set('APP_ENV', 'preprod');
    $assert(ChecadorDailyReadService::administrativeEvaluationApiPostOperationsEnabled(),
        'administrative evaluation gate allows PREPROD without enabling generic POSTs');
    $set('APP_ENV', 'test');
    $assert(!ChecadorDailyReadService::administrativeEvaluationApiPostOperationsEnabled(),
        'test environment cannot use administrative API writes without strict E2E isolation');
    $set('APP_ENV', 'dev');
    $set('CHECADOR_ADVANCED_DEMO_ENABLED', '1');
    $assert(!ChecadorDailyReadService::administrativeEvaluationApiPostOperationsEnabled(),
        'synthetic demonstration never enables an operational administrative API POST');
    $set('CHECADOR_ADVANCED_DEMO_ENABLED', 'false');
    $adminBody = json_encode(['status' => 'success', 'data' => [
        'worker_id' => 558, 'workplace_id' => 1, 'work_date' => '2026-10-19', 'revision_number' => 1,
        'administrative_status' => 'REVIEW_REQUIRED', 'human_review_status' => 'PENDING_REVIEW',
        'fingerprint' => 'fingerprint-test', 'created_at_utc' => '2026-10-20 00:00:00', 'policy_version' => 'v1',
    ]], JSON_THROW_ON_ERROR);
    $adminHistory = [];
    $adminStack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], $adminBody)]));
    $adminStack->push(Middleware::history($adminHistory));
    $adminService = new ChecadorDailyReadService(
        new Client(['handler' => $adminStack, 'base_uri' => 'https://admin-evaluation.test/']),
        static fn(Usuario $user): string => 'admin-evaluation-token',
        'https://admin-evaluation.test/'
    );
    $set('APP_ENV', 'production');
    $adminResult = $adminService->executeAdministrativeEvaluation($user, 558, 1, '2026-10-19', 'admin-eval-idem-1', 12);
    $unrelatedProductionPost = $adminService->evaluateJourney($user, 558, 1, '2026-10-19');
    $retiredM06Post = $adminService->lifecycleAction($user, 'm06-test-incidence', 'revoke', 1, 'm06-revoke-test-1', ['revocation_reason' => 'test']);
    $adminRequest = $adminHistory[0]['request'] ?? null;
    $assert(($adminResult['ok'] ?? false) === true
        && ChecadorDailyReadService::administrativeEvaluationApiPostOperationsEnabled()
        && is_object($adminRequest) && $adminRequest->getMethod() === 'POST'
        && (string) $adminRequest->getUri()->getPath() === '/api/v2/administrative-evaluations/evaluate'
        && $adminRequest->getHeaderLine('Idempotency-Key') === 'admin-eval-idem-1'
        && $adminRequest->getHeaderLine('Authorization') === 'Bearer admin-evaluation-token'
        && ($unrelatedProductionPost['error']['kind'] ?? '') === 'api_post_disabled'
        && ($retiredM06Post['error']['kind'] ?? '') === 'api_post_disabled'
        && count($adminHistory) === 1 && !ChecadorDailyReadService::realApiPostOperationsEnabled(),
        'production enables only the authenticated idempotent administrative-evaluation API POST, not generic Journey POSTs');
    $set('APP_ENV', 'preproduction');
    $assert(!ChecadorDailyReadService::realApiPostOperationsEnabled(), 'the local gate remains closed in preproduction even if its flag is present');

    $assert(ChecadorDailyReadService::temporaryAccessApiPostOperationsEnabled(), 'temporary access explicitly enabled in preproduction');

    $set('APP_ENV', 'preprod');
    $assert(!ChecadorDailyReadService::realApiPostOperationsEnabled(), 'the generic API POST gate remains closed in preprod');
    $assert(ChecadorDailyReadService::temporaryAccessApiPostOperationsEnabled(), 'the dedicated temporary-access gate accepts the preprod environment alias');

    $set('CHECADOR_TEMPORARY_ACCESS_POSTS_ENABLED', null);
    $assert(!ChecadorDailyReadService::temporaryAccessApiPostOperationsEnabled(), 'temporary access defaults closed in preprod');

    $set('CHECADOR_TEMPORARY_ACCESS_POSTS_ENABLED', '1');
    $set('APP_ENV', 'production');
    $set('CHECADOR_M08_HUMAN_WRITER', 'API');
    $assert(ChecadorDailyReadService::temporaryAccessApiPostOperationsEnabled()
        && \App\Services\ChecadorTemporaryAccessSqlService::writerMode() === 'API',
        'temporary access API gate accepts production when explicitly enabled without changing the selected API writer');
    $set('CHECADOR_TEMPORARY_ACCESS_POSTS_ENABLED', null);
    $assert(!ChecadorDailyReadService::temporaryAccessApiPostOperationsEnabled(), 'temporary access API gate defaults closed in production');

} finally {
    $restore();
}

$serviceSource = file_get_contents(__DIR__ . '/../app/Services/ChecadorDailyReadService.php') ?: '';
$controllerSource = file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php') ?: '';
$viewSource = file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/daily-attendance.php') ?: '';
$assert(str_contains($serviceSource, "if (strtoupper(\$method) === 'POST'")
    && str_contains($serviceSource, '!self::realApiPostOperationsEnabled()')
    && str_contains($controllerSource, "'api_post_disabled' =>")
    && str_contains($controllerSource, 'Las operaciones de consulta que requieren POST están deshabilitadas'),
    'POST gate is enforced centrally, reported in Spanish and surfaced through the controller response');
$assert(str_contains($controllerSource, '$apiPostOperationsEnabled = $m01DemoMode')
    && str_contains($controllerSource, '? false')
    && str_contains($controllerSource, ': ($demoMode || $realApiPostOperationsEnabled)')
    && str_contains($serviceSource, 'if ($this->demoScenario !== null)')
    && str_contains($serviceSource, '$this->demoResponse($method, $path'),
    'M01 demo writes stay closed while other demo reads use their separate local adapter');
$adminControllerStart = strpos($controllerSource, 'public function administrativeEvaluation(): void');
$adminControllerEnd = $adminControllerStart === false ? false : strpos($controllerSource, 'private function handleLifecycle(', $adminControllerStart);
$adminController = $adminControllerStart !== false && $adminControllerEnd !== false
    ? substr($controllerSource, $adminControllerStart, $adminControllerEnd - $adminControllerStart) : '';
$assert($adminController !== ''
    && str_contains($adminController, 'authorizeFalta($workplaceId)')
    && str_contains($adminController, 'authorizeEvaluation($workplaceId)')
    && str_contains($adminController, "'confirm_evaluation'] ?? '') !== '1'")
    && str_contains($adminController, 'readAdministrativeEvaluation($user, $workerId, $workplaceId, $date)')
    && str_contains($adminController, 'administrativeEvaluationApiPostOperationsEnabled()')
    && str_contains($serviceSource, "ltrim(\$path, '/') === 'api/v2/administrative-evaluations/evaluate'"),
    'administrative evaluation keeps its existing ACL, explicit confirmation and canonical SQL/API readback behind a route-specific gate');

printf("CHECADOR_REAL_API_POST_GATE_RESULT: %d PASS / %d FAIL / 0 SKIPPED\n", $passes, $fails);
exit($fails === 0 ? 0 : 1);
