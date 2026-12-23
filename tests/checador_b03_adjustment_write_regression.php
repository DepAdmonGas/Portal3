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
    echo ($condition ? 'PASS ' : 'FAIL ') . $message . PHP_EOL;
    $condition ? $passes++ : $fails++;
};
$keys = ['APP_ENV', 'CHECADOR_API_REAL_POSTS_ENABLED', 'CHECADOR_ADVANCED_DEMO_ENABLED'];
$previous = [];
foreach ($keys as $key) $previous[$key] = [array_key_exists($key, $_ENV), $_ENV[$key] ?? null, getenv($key)];
$set = static function (string $key, ?string $value): void {
    if ($value === null) { unset($_ENV[$key]); putenv($key); return; }
    $_ENV[$key] = $value; putenv($key . '=' . $value);
};
$restore = static function () use ($keys, $previous): void {
    foreach ($keys as $key) {
        [$wasSet, $env, $process] = $previous[$key];
        if ($wasSet) $_ENV[$key] = $env; else unset($_ENV[$key]);
        if ($process === false) putenv($key); else putenv($key . '=' . $process);
    }
};

try {
    $set('APP_ENV', 'local');
    $set('CHECADOR_API_REAL_POSTS_ENABLED', '1');
    $set('CHECADOR_ADVANCED_DEMO_ENABLED', '0');
    $history = [];
    $response = ['status' => 'success', 'data' => [
        'adjustment_uuid' => str_repeat('a', 64), 'logical_adjustment_uuid' => str_repeat('a', 64),
        'revision_number' => 1, 'adjustment_status' => 'ACTIVE', 'idempotent_replay' => false,
        'administrative_evaluation_id' => 41, 'administrative_status' => 'REVIEW_REQUIRED',
    ]];
    $mock = new MockHandler([new Response(201, ['Content-Type' => 'application/json'], json_encode($response, JSON_THROW_ON_ERROR))]);
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));
    $client = new Client(['handler' => $stack, 'base_uri' => 'https://api.example.test/', 'http_errors' => false]);
    $service = new ChecadorDailyReadService($client, static fn(Usuario $user): string => 'signed-session-token', 'https://api.example.test/');
    $actor = new Usuario();
    $result = $service->createAdministrativeAdjustment($actor, [
        'operation' => 'MISSING_ENTRY', 'worker_id' => 501, 'workplace_id' => 2,
        'work_date' => '2026-12-01', 'journey_id' => 81, 'calculation_revision_id' => 92,
        'reason' => 'Reviewed with the supervisor.',
    ], 'b03-test-key-0001');
    $request = $history[0]['request'] ?? null;
    $body = $request ? json_decode((string) $request->getBody(), true) : null;
    $assert(($result['ok'] ?? false) && ($result['data']['adjustment_uuid'] ?? '') === str_repeat('a', 64)
        && ($result['data']['administrative_evaluation_id'] ?? null) === 41
        && ($result['data']['administrative_status'] ?? '') === 'REVIEW_REQUIRED', 'B03 response is validated and exposes its linked canonical evaluation');
    $assert($request && $request->getMethod() === 'POST' && (string) $request->getUri() === 'https://api.example.test/api/v2/administrative-adjustments'
        && $request->getHeaderLine('Idempotency-Key') === 'b03-test-key-0001'
        && $request->getHeaderLine('Authorization') === 'Bearer signed-session-token', 'B03 uses only the published writer path with session JWT and idempotency key');
    $assert(is_array($body) && ($body['journey_id'] ?? null) === 81 && ($body['calculation_revision_id'] ?? null) === 92
        && !array_key_exists('actor_user_id', $body) && !array_key_exists('idempotency_key', $body), 'B03 transmits canonical references without client-supplied actor identity');

    $invalid = $service->createAdministrativeAdjustment($actor, [
        'operation' => 'CORRECTION', 'worker_id' => 501, 'workplace_id' => 2,
        'work_date' => '2026-12-01', 'journey_id' => 81, 'calculation_revision_id' => 92,
        'reason' => 'Invalid correction without predecessor.', 'interpreted_entry_at_utc' => '2026-12-01 08:00:00',
    ], 'b03-test-key-0002');
    $assert(!($invalid['ok'] ?? false) && ($invalid['error']['kind'] ?? '') === 'bad_request' && count($history) === 1,
        'B03 rejects a correction without its active predecessor before HTTP');
} finally {
    $restore();
}

printf("CHECADOR_B03_WRITE_RESULT: %d PASS / %d FAIL\n", $passes, $fails);
exit($fails === 0 ? 0 : 1);
