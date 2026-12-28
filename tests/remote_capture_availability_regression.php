<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$service = file_get_contents($root . '/app/Services/ChecadorEmployeeRemoteAttendanceService.php') ?: '';
$controller = file_get_contents($root . '/app/Controllers/ChecadorEmployeeAttendanceController.php') ?: '';
$view = file_get_contents($root . '/app/Views/home/mi-asistencia.php') ?: '';
$client = file_get_contents($root . '/app/Services/ChecadorPortalCaptureClient.php') ?: '';
$expected = 'El servicio de registro de asistencia no está disponible temporalmente. Intenta nuevamente en unos minutos o comunícate con Sistemas.';
$checks = [
    'eligibility label does not claim live service readiness' => str_contains($service, 'Elegible; la disponibilidad se verifica al iniciar') && str_contains($view, 'Elegible; la disponibilidad se verifica al iniciar'),
    'service unavailability uses the requested institutional message' => str_contains($controller, "'capture_unavailable' => '" . $expected . "'"),
    'preflight remains on the existing authenticated operation command' => str_contains($service, '->createOperation($user, $idempotencyKey)') && substr_count($client, 'return $this->post(') === 4,
    'no diagnostic endpoint was introduced' => !str_contains($client, 'diagnostic') && !str_contains($client, 'health'),
];
$failed = 0;
foreach ($checks as $label => $ok) { echo ($ok ? 'PASS: ' : 'FAIL: ') . $label . "\n"; if (!$ok) $failed++; }
printf("SUMMARY %d PASS / %d FAIL\n", count($checks) - $failed, $failed);
exit($failed === 0 ? 0 : 1);
