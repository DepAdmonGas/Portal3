<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Models\Usuario;
use App\Services\ChecadorDailyReadService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $message) use (&$passes, &$fails): void {
    if ($condition) {
        echo "PASS {$message}\n";
        $passes++;
    } else {
        echo "FAIL {$message}\n";
        $fails++;
    }
};

$environmentKeys = ['CHECADOR_M08_HUMAN_WRITER', 'CHECADOR_TEMPORARY_ACCESS_POSTS_ENABLED', 'APP_ENV', 'CHECADOR_API_REAL_POSTS_ENABLED', 'CHECADOR_ADVANCED_DEMO_ENABLED', 'CHECADOR_ADVANCED_DEMO_SCENARIO', 'CHECADOR_ADVANCED_DEMO_REFERENCE_DATE'];
$originalEnvironment = [];
foreach ($environmentKeys as $key) {
    $originalEnvironment[$key] = [array_key_exists($key, $_ENV), $_ENV[$key] ?? null, getenv($key)];
}
$setEnvironment = static function (string $key, ?string $value): void {
    if ($value === null) {
        unset($_ENV[$key]);
        putenv($key);
        return;
    }
    $_ENV[$key] = $value;
    putenv($key . '=' . $value);
};
$restoreEnvironment = static function () use ($environmentKeys, $originalEnvironment): void {
    foreach ($environmentKeys as $key) {
        [$wasSet, $envValue, $processValue] = $originalEnvironment[$key];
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

$makeService = static function (array $responses, ?array &$history = null): ChecadorDailyReadService {
    $history ??= [];
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));
    return new ChecadorDailyReadService(
        new Client(['handler' => $stack, 'base_uri' => 'https://checador.test/', 'http_errors' => false]),
        static fn(Usuario $user): string => 'test-only-server-token',
        'https://checador.test/'
    );
};

$user = new Usuario();
$user->id = 19;
$uuid = 'c71e8400-e29b-41d4-a716-446655440001';
$expiresAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+15 minutes')->format('Y-m-d H:i:s');
$queueRow = [
    'request_uuid' => $uuid,
    'id_personal_resuelto' => 558,
    'nombre_trabajador' => 'Trabajador de prueba',
    'id_estacion' => 1,
    'dispositivo_nombre' => 'Lector Estación 1',
    'reason' => 'FINGERPRINT_NOT_RECOGNIZED',
    'requested_at_utc' => '2026-10-22 15:00:00',
    'request_expires_at_utc' => '2026-10-22 15:30:00',
];

try {
    $setEnvironment('APP_ENV', 'dev');
    $setEnvironment('CHECADOR_API_REAL_POSTS_ENABLED', null);
    $setEnvironment('CHECADOR_TEMPORARY_ACCESS_POSTS_ENABLED', '1');
    $setEnvironment('CHECADOR_ADVANCED_DEMO_ENABLED', 'false');
    $setEnvironment('CHECADOR_ADVANCED_DEMO_SCENARIO', null);

    $history = [];
    $service = $makeService([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'code' => 200,
            'status' => 'OK',
            'data' => [$queueRow],
        ], JSON_THROW_ON_ERROR)),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'code' => 200,
            'status' => 'AUTHORIZED',
            'request_uuid' => $uuid,
            'temporary_pin' => '004281',
            'pin_expires_at_utc' => $expiresAt,
            'mensaje' => 'PIN temporal emitido.',
        ], JSON_THROW_ON_ERROR)),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'code' => 200,
            'status' => 'REJECTED',
            'request_uuid' => $uuid,
            'mensaje' => 'Solicitud rechazada.',
        ], JSON_THROW_ON_ERROR)),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'code' => 200,
            'status' => 'CANCELLED',
            'request_uuid' => $uuid,
            'mensaje' => 'Solicitud cancelada.',
        ], JSON_THROW_ON_ERROR)),
    ], $history);

    $queue = $service->listTemporaryAccessRequests($user);
    $assert(($queue['ok'] ?? false) === true
        && count($queue['requests'] ?? []) === 1
        && ($queue['requests'][0]['id_estacion'] ?? null) === 1,
        'TAP01 pending queue is parsed from the frozen top-level data contract');
    $queueRequest = $history[0]['request'] ?? null;
    $assert($queueRequest instanceof RequestInterface
        && $queueRequest->getMethod() === 'GET'
        && (string) $queueRequest->getUri() === 'https://checador.test/api/v2/temporary-access/requests'
        && $queueRequest->hasHeader('Authorization'),
        'TAP02 queue uses the server-side authenticated API endpoint');

    $authorized = $service->temporaryAccessAction($user, $uuid, 'authorize');
    $authorizeRequest = $history[1]['request'] ?? null;
    $assert(($authorized['ok'] ?? false) === true
        && ($authorized['data']['temporary_pin'] ?? null) === '004281'
        && ($authorized['data']['pin_expires_at_utc'] ?? null) === $expiresAt,
        'TAP03 authorize accepts only the contract-shaped six-digit one-time PIN');
    $assert($authorizeRequest instanceof RequestInterface
        && $authorizeRequest->getMethod() === 'POST'
        && str_ends_with((string) $authorizeRequest->getUri(), '/api/v2/temporary-access/requests/' . $uuid . '/authorize')
        && !$authorizeRequest->hasHeader('Idempotency-Key'),
        'TAP04 authorize uses the frozen path without inventing an idempotency contract');

    $rejected = $service->temporaryAccessAction($user, $uuid, 'reject');
    $cancelled = $service->temporaryAccessAction($user, $uuid, 'cancel');
    $assert(($rejected['data']['status'] ?? null) === 'REJECTED'
        && ($cancelled['data']['status'] ?? null) === 'CANCELLED',
        'TAP05 reject/cancel accept only their expected API terminal states');

    $malformed = $makeService([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'code' => 200,
            'status' => 'OK',
            'data' => [array_merge($queueRow, ['request_uuid' => 'not-a-uuid'])],
        ], JSON_THROW_ON_ERROR)),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'code' => 200,
            'status' => 'AUTHORIZED',
            'request_uuid' => $uuid,
            'temporary_pin' => '1234',
            'pin_expires_at_utc' => $expiresAt,
        ], JSON_THROW_ON_ERROR)),
    ]);
    $badQueue = $malformed->listTemporaryAccessRequests($user);
    $badPin = $malformed->temporaryAccessAction($user, $uuid, 'authorize');
    $assert(($badQueue['error']['kind'] ?? null) === 'api_unavailable'
        && ($badPin['error']['kind'] ?? null) === 'api_unavailable'
        && !isset($badPin['data']['temporary_pin']),
        'TAP06 malformed UUID or PIN fails closed and never returns an invalid code');

    $denied = $makeService([new Response(403, ['Content-Type' => 'application/json'], json_encode([
        'code' => 403,
        'status' => 'FUNCTION_PERMISSION_DENIED',
        'message' => 'Denied',
    ], JSON_THROW_ON_ERROR))]);
    $deniedQueue = $denied->listTemporaryAccessRequests($user);
    $assert(($deniedQueue['error']['kind'] ?? null) === 'api_authorization', 'TAP07 API authorization denial is not converted into an empty queue');

    $setEnvironment('APP_ENV', 'dev');
    $setEnvironment('CHECADOR_ADVANCED_DEMO_ENABLED', 'true');
    $setEnvironment('CHECADOR_ADVANCED_DEMO_SCENARIO', 'ready');
    $setEnvironment('CHECADOR_ADVANCED_DEMO_REFERENCE_DATE', ChecadorDailyReadService::DEMO_REFERENCE_DATE);
    $demoHistory = [];
    $demo = $makeService([], $demoHistory);
    $demoQueue = $demo->listTemporaryAccessRequests($user);
    $demoAction = $demo->temporaryAccessAction($user, $uuid, 'authorize');
    $assert(($demoQueue['error']['kind'] ?? null) === 'demo_operation_blocked'
        && ($demoAction['error']['kind'] ?? null) === 'demo_operation_blocked'
        && $demoHistory === [],
        'TAP08 demo mode blocks temporary access reads/writes without any outbound request');

    $controller = file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php') ?: '';
    $accessService = file_get_contents(__DIR__ . '/../app/Services/ChecadorAccessService.php') ?: '';
    $view = file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/workspace-temporary-access.php') ?: '';
    $routes = file_get_contents(__DIR__ . '/../routes/web.php') ?: '';
    $authorizationStart = strpos($accessService, 'public static function authorizeTemporaryAccess(');
    $authorizationEnd = is_int($authorizationStart) ? strpos($accessService, "\n    /**", $authorizationStart) : false;
    $authorizationWrapper = is_int($authorizationStart) && is_int($authorizationEnd)
        ? substr($accessService, $authorizationStart, $authorizationEnd - $authorizationStart)
        : '';
    $assert(str_contains($controller, "authorizeTemporaryAccess(\$workplaceId, 'leer')")
        && str_contains($controller, "authorizeTemporaryAccess(\$workplaceId, 'editar')")
        && str_contains($controller, "authorizeTemporaryAccess(\$requestedWorkplace, 'leer')")
        && str_contains($authorizationWrapper, 'authorizeTemporaryAccessInheritedPrepared(')
        && !str_contains($authorizationWrapper, 'getTemporaryAccessPermissions'),
        'TAP09 dashboard, direct routes and writes use the inherited Checador resolver with no separate positive Temporary Access grant');
    $assert(str_contains($routes, 'temporaryAccessAuthorize')
        && str_contains($routes, 'temporaryAccessReject')
        && str_contains($routes, 'temporaryAccessCancel')
        && str_contains($routes, 'Route::auth'),
        'TAP10 routes use the existing authenticated and CSRF-protected POST wrapper');
    $assert(str_contains($controller, "Session::pull('checador_temporary_access_feedback'")
        && str_contains($controller, "'temporary_pin' => \$data['temporary_pin']")
        && str_contains($view, 'name="_csrf_token"')
        && str_contains($view, 'name="confirm_action"')
        && !str_contains($view, 'api/v2/temporary-access'),
        'TAP11 PIN is flashed once server-side; forms preserve CSRF/confirmation and the browser never calls API');
    $assert(!str_contains($controller, "'api/v2/temporary-access/requests'"), 'TAP12 endpoint paths remain confined to the API service, not controller or browser');
    $assert(substr_count($controller, 'temporaryAccessRequestBelongsToLocality(') >= 3
        && str_contains($accessService, '$mapped = self::mapStationIdsToUniqueLocalities([$requestStationId])')
        && str_contains($accessService, "Estacion::query()->where('numlista', \$numlista)->count() !== 1")
        && str_contains($accessService, "RhLocalidad::query()->where('numlista', \$numlista)->count() !== 1"),
        'TAP13 physical station request IDs are matched to canonical localities only by unique numlista mapping');
    $setEnvironment('CHECADOR_ADVANCED_DEMO_ENABLED', 'false');
    $setEnvironment('CHECADOR_M08_HUMAN_WRITER', 'API');
    $setEnvironment('CHECADOR_TEMPORARY_ACCESS_POSTS_ENABLED', '1');
    $alert = 'c71e8400-e29b-41d4-a716-446655440002';
    $reply = ['code'=>201,'status'=>'AUTHORIZED','request_uuid'=>$uuid,'temporary_pin'=>'004281','pin_expires_at_utc'=>$expiresAt];
    $alertReply = array_merge($reply,['code'=>200,'alert_uuid'=>$alert]);
    $newHistory = [];
    $v11 = $makeService([
        new Response(201, [], json_encode($reply, JSON_THROW_ON_ERROR)),
        new Response(409, [], '{"code":409,"status":"PIN_ALREADY_ISSUED_NOT_RETRIEVABLE"}'),
        new Response(200, [], json_encode($alertReply, JSON_THROW_ON_ERROR)),
        new Response(200, [], json_encode(['code'=>200,'status'=>'REJECTED','device_id'=>17,'alert_uuid'=>$alert], JSON_THROW_ON_ERROR)),
        new Response(201, [], json_encode(array_merge($reply,['temporary_pin'=>4281]), JSON_THROW_ON_ERROR)),
        new Response(200, [], json_encode($reply, JSON_THROW_ON_ERROR)),
    ], $newHistory);
    $direct = $v11->temporaryAccessDirect($user,17,558,$uuid,'FINGERPRINT_INJURY');
    $http = $newHistory[0]['request'];
    $assert(($direct['data']['temporary_pin'] ?? null) === '004281'
        && $http->getMethod() === 'POST' && $http->getUri()->getPath() === '/api/v2/temporary-access/direct-authorizations'
        && $http->getHeaderLine('Idempotency-Key') === $uuid && $http->hasHeader('Authorization')
        && json_decode((string)$http->getBody(),true) === ['worker_id'=>558,'reason'=>'FINGERPRINT_INJURY','device_id'=>17],
        'V11 direct HTTP uses exact JSON, JWT, UUID and preserves leading zero');
    $replay = $v11->temporaryAccessDirect($user,17,558,$uuid,'FINGERPRINT_INJURY');
    $assert(empty($replay['ok']) && !isset($replay['data']['temporary_pin']) && ($replay['error']['status'] ?? null) === 409,
        'V11 exact replay cannot retrieve PIN');
    $fromAlert = $v11->temporaryAccessDirect($user,17,558,$uuid,'FINGERPRINT_NOT_RECOGNIZED',$alert);
    $http = $newHistory[2]['request'];
    $assert(($fromAlert['data']['temporary_pin'] ?? null) === '004281'
        && $http->getUri()->getPath() === '/api/v2/temporary-access/biometric-alerts/17/'.$alert.'/authorize'
        && json_decode((string)$http->getBody(),true) === ['worker_id'=>558,'reason'=>'FINGERPRINT_NOT_RECOGNIZED']
        && $http->getHeaderLine('Idempotency-Key') === $uuid,
        'V11 alert authorization uses compound identity and exact JSON');
    $rejectedAlert = $v11->temporaryAccessAlertDecision($user,17,$alert,'reject');
    $assert(!empty($rejectedAlert['ok']) && $newHistory[3]['request']->getUri()->getPath() === '/api/v2/temporary-access/biometric-alerts/17/'.$alert.'/reject',
        'V11 reject uses compound identity');
    $bad = $v11->temporaryAccessDirect($user,17,558,$uuid,'OTHER');
    $assert(empty($bad['ok']) && !isset($bad['data']['temporary_pin']), 'V11 rejects non-string PIN');
    $bad = $v11->temporaryAccessDirect($user,17,558,$uuid,'OTHER');
    $assert(empty($bad['ok']), 'V11 rejects unexpected HTTP success status');
    $setEnvironment('CHECADOR_TEMPORARY_ACCESS_POSTS_ENABLED','0');
    $assert(empty($v11->temporaryAccessDirect($user,17,558,$uuid,'OTHER')['ok'])
        && empty($v11->temporaryAccessAlertDecision($user,17,$alert,'cancel')['ok']) && count($newHistory) === 6,
        'V11 gate closed: neither direct nor alert sends HTTP');
    $setEnvironment('CHECADOR_TEMPORARY_ACCESS_POSTS_ENABLED','1');
    $setEnvironment('CHECADOR_M08_HUMAN_WRITER','PORTAL3');
    $assert(empty($v11->temporaryAccessDirect($user,17,558,$uuid,'OTHER')['ok']) && count($newHistory) === 6,
        'V11 API writer required before any HTTP call');
} finally {
    $restoreEnvironment();
}

printf("CHECADOR_TEMPORARY_ACCESS_PORTAL_RESULT: %d PASS / %d FAIL / 0 SKIPPED\n", $passes, $fails);
exit($fails === 0 ? 0 : 1);
