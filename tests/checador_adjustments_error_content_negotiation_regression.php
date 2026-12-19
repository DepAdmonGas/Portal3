<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Controllers\ChecadorController;

$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $label) use (&$passes, &$fails): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $label . "\n";
    $condition ? $passes++ : $fails++;
};

$method = new ReflectionMethod(ChecadorController::class, 'adjustmentErrorWantsJson');
$method->setAccessible(true);
$expectsJson = static fn(): bool => (bool) $method->invoke(null);

$_SERVER = [
    'REQUEST_METHOD' => 'POST',
    'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
    'HTTP_ACCEPT' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
];
$assert($expectsJson() === false, 'traditional adjustments form POST negotiates an HTML error response');

$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
$assert($expectsJson() === true, 'XHR requests retain the JSON error response');

unset($_SERVER['HTTP_X_REQUESTED_WITH']);
$_SERVER['CONTENT_TYPE'] = 'application/json';
$_SERVER['HTTP_ACCEPT'] = '*/*';
$assert($expectsJson() === true, 'JSON request bodies retain the JSON error response');

$_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
$_SERVER['HTTP_ACCEPT'] = 'application/json';
$assert($expectsJson() === true, 'explicit JSON Accept header retains the JSON error response');

$_SERVER['CONTENT_TYPE'] = 'application/octet-stream';
$_SERVER['HTTP_ACCEPT'] = '*/*';
$assert($expectsJson() === true, 'legacy non-form mutations retain the JSON error response');

$controllerSource = file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php') ?: '';
$assert(str_contains($controllerSource, 'catch (\\Throwable $exception)')
    && str_contains($controllerSource, 'self::renderAdjustmentReadFailure($exception)')
    && str_contains($controllerSource, 'exception_class')
    && !str_contains($controllerSource, 'exception_message'), 'adjustments catches local read/render failures without exposing SQL or exception details');

echo "RESULT {$passes} PASS / {$fails} FAIL\n";
exit($fails === 0 ? 0 : 1);
