<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

$apiIssuer = dirname(__DIR__, 2) . '/portal-api-v.1.0.1/modelo/v2/TemporaryAccessPinIssuanceV11.php';
if (!is_file($apiIssuer)) {
    fwrite(STDERR, "BLOCKED: API V1.1 issuer source is not available for comparison\n");
    exit(2);
}
require_once $apiIssuer;

$method = new ReflectionMethod(\App\Services\ChecadorTemporaryAccessSqlService::class, 'directPinLookupDigest');
$key = str_repeat('x', 32); // Synthetic key, never used outside this test.
$cases = [[1, 2, '000042'], [11, 23, '123456'], [11, 24, '123456']];
$digests = [];
foreach ($cases as [$device, $station, $pin]) {
    $actual = $method->invoke(null, $key, $device, $station, $pin);
    $expected = TemporaryAccessPinIssuanceV11::digest($key, $device, $station, $pin);
    if (strlen($actual) !== 32 || !hash_equals($expected, $actual)) {
        fwrite(STDERR, "FAIL API digest compatibility\n");
        exit(1);
    }
    $digests[] = $actual;
}
if (hash_equals($digests[1], $digests[2])) {
    fwrite(STDERR, "FAIL station context\n");
    exit(1);
}
foreach ([[str_repeat('x', 31), 1, 2, '000042'], [$key, 0, 2, '000042'], [$key, 1, 2, '42']] as $invalid) {
    try {
        $method->invoke(null, ...$invalid);
        fwrite(STDERR, "FAIL invalid context accepted\n");
        exit(1);
    } catch (InvalidArgumentException $expected) {
        // Invalid device, key or PIN must not produce a lookup digest.
    }
}
echo "PASS API digest compatibility and invalid-context checks (synthetic keys only)\n";
