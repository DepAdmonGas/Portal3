<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Models\Usuario;
use App\Services\ChecadorDailyReadService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $message) use (&$passes, &$fails): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $message . "\n";
    $condition ? $passes++ : $fails++;
};

$mock = new MockHandler([new Response(503, [], '{"status":"error"}')]);
$api = new ChecadorDailyReadService(
    new Client(['handler' => HandlerStack::create($mock), 'base_uri' => 'https://api-unavailable.invalid/', 'http_errors' => false]),
    static fn(Usuario $user): string => 'isolated-test-token',
    'https://api-unavailable.invalid/'
);
$outage = $api->getShiftTemplates(new Usuario(), 1, 50, 1);
$assert(($outage['ok'] ?? false) === false && ($outage['error']['kind'] ?? '') === 'api_unavailable',
    'the API outage is simulated locally and returns unavailable without a network request');

$readSource = file_get_contents(__DIR__ . '/../app/Services/ChecadorConfigurationReadService.php') ?: '';
$controllerSource = file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php') ?: '';
$method = static function (string $source, string $start, string $end): string {
    $offset = strpos($source, $start);
    if ($offset === false) return '';
    $endOffset = strpos($source, $end, $offset + strlen($start));
    return substr($source, $offset, $endOffset === false ? null : $endOffset - $offset);
};
$m04Templates = $method($readSource, 'private static function readTemplates(', 'private static function readHistory(');
$m04History = $method($readSource, 'private static function readHistory(', 'private static function read');
$m04Controller = $method($controllerSource, 'private function renderScheduleHistory(', 'private function renderScheduleWeek(');
$assert(str_contains($m04Templates, 'ChecadorShiftTemplateSqlReadService')
    && substr_count($m04Templates, 'ChecadorDailyReadService') === 1
    && strpos($m04Templates, 'if ($demoMode)') < strpos($m04Templates, 'ChecadorDailyReadService')
    && strpos($m04Templates, 'ChecadorDailyReadService') < strpos($m04Templates, '$catalogAccess'),
    'M04 catalog dispatches to the existing SQL reader while the API is unavailable');
$assert(str_contains($m04History, 'ChecadorWeeklyScheduleSqlReadService')
    && str_contains($m04History, 'readAssignmentHistory')
    && substr_count($m04History, 'ChecadorDailyReadService') === 1
    && strpos($m04History, 'if ($demoMode)') < strpos($m04History, 'ChecadorDailyReadService')
    && strpos($m04History, 'ChecadorDailyReadService') < strpos($m04History, '$history = (new ChecadorWeeklyScheduleSqlReadService())'),
    'M04 assignment history dispatches to persisted SQL while the API is unavailable');
$assert(str_contains($m04Controller, 'ChecadorShiftTemplateSqlReadService')
    && str_contains($m04Controller, 'ChecadorWeeklyScheduleSqlReadService')
    && !str_contains($m04Controller, 'ChecadorConfigurationReadService')
    && !str_contains($m04Controller, 'ChecadorDailyReadService'),
    'the authenticated M04 page path uses SQL readers and does not depend on the API client');
$assert(str_contains($m04History, 'effective_schedule_unavailable')
    && str_contains($m04History, 'No hay una proyección SQL autorizada'),
    'an unavailable effective-schedule projection remains explicit instead of being inferred');

echo "CHECADOR_M04_HTTP_UNAVAILABLE_RESULT: {$passes} PASS / {$fails} FAIL\n";
exit($fails === 0 ? 0 : 1);
