<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\ChecadorTemporaryAccessPresentation as Presentation;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
    echo 'PASS ' . $message . PHP_EOL;
};
$now = '2026-12-01 12:00:00.000000';

$assert(Presentation::deviceName('Checador V2 Piloto Preprod Lector Norte') === 'Lector Norte', 'device labels omit pilot and environment identifiers');
$assert(Presentation::reasonLabel('FINGERPRINT_NOT_RECOGNIZED') === 'Huella no reconocida'
    && Presentation::reasonLabel('FINGERPRINT_INJURY') === 'Lesión en el dedo'
    && Presentation::reasonLabel('FINGERPRINT_NOT_ENROLLED') === 'Huella no registrada'
    && Presentation::reasonLabel('OTHER') === 'Otro motivo', 'contract reason codes map to Spanish labels');
$assert(Presentation::reasonLabel('UNRECOGNIZED_REASON') === 'Motivo no identificado', 'unknown reason is neutral');

$attendanceExpected = [
    'USED'=>'Utilizado', 'EXPIRED'=>'Vencido', 'PENDING'=>'Pendiente',
    'CANCELLED'=>'Cancelado', 'REJECTED'=>'Rechazado', 'LOCKED'=>'Bloqueado',
];
foreach ($attendanceExpected as $code => $label) {
    $assert(Presentation::attendanceStatus($code, null, $now)['label'] === $label, 'attendance state ' . $code . ' has its Spanish label');
}
$assert(Presentation::attendanceStatus('AUTHORIZED', '2026-12-01 12:00:01.000000', $now) === [
    'label'=>'Vigente','tone'=>'primary','registered_label'=>null,
], 'authorized attendance PIN is shown vigente while its expiry is in the future');
$expiredAuthorized = Presentation::attendanceStatus('AUTHORIZED', '2026-12-01 11:59:59.000000', $now);
$assert($expiredAuthorized['label'] === 'Vencido' && $expiredAuthorized['registered_label'] === 'Registro: autorizado', 'expired authorization is shown as vencido without changing persisted state');
$assert(Presentation::attendanceStatus('UNRECOGNIZED_STATE', null, $now)['tone'] === 'secondary'
    && Presentation::attendanceStatus('UNRECOGNIZED_STATE', null, $now)['label'] === 'Estado no identificado', 'unknown attendance state is neutral');

$adminExpected = [
    'CONSUMED'=>'Utilizado', 'EXPIRED'=>'Vencido', 'REVOKED'=>'Revocado', 'LOCKED'=>'Bloqueado',
];
foreach ($adminExpected as $code => $label) {
    $assert(Presentation::administrativePinStatus($code, null, $now)['label'] === $label, 'administrative PIN state ' . $code . ' is translated');
}
$assert(Presentation::administrativePinStatus('PENDING', '2026-12-01 12:00:01.000000', $now)['label'] === 'Vigente'
    && Presentation::administrativePinStatus('PENDING', '2026-12-01 11:59:59.000000', $now)['label'] === 'Vencido', 'pending administrative PIN status follows canonical UTC expiry');
$assert(Presentation::administrativePinStatus('FUTURE_STATE', null, $now)['tone'] === 'secondary', 'unknown administrative PIN state is neutral');
$sessionExpected = ['ACTIVE'=>'Activa','EXPIRED'=>'Vencida','REVOKED'=>'Revocada','CLOSED'=>'Cerrada'];
foreach ($sessionExpected as $code => $label) {
    $assert(Presentation::administrativeSessionStatus($code)['label'] === $label, 'administrative session state ' . $code . ' is translated independently');
}
$assert(Presentation::administrativeSessionStatus(null)['label'] === 'Sin sesión'
    && Presentation::administrativeSessionStatus('FUTURE_STATE')['tone'] === 'secondary', 'missing and unknown session states remain neutral');

$utcDate = Presentation::dateTime('2026-12-01 12:00:00.123456');
$assert($utcDate['display'] === '01/12/2026 12:00:00 UTC' && $utcDate['local'] === false, 'date display explicitly falls back to UTC and drops fractions');
$timezoneVersions = [[
    'timezone_iana'=>'America/Mexico_City', 'valido_desde'=>'2020-01-01', 'valido_hasta'=>null,
]];
$localDate = Presentation::dateTime('2026-12-01 12:00:00.123456', $timezoneVersions);
$assert($localDate['display'] === '01/12/2026 06:00:00' && $localDate['timezone'] === 'America/Mexico_City'
    && $localDate['local'] === true, 'historical station timezone is applied while preserving UTC persistence');

echo "RESULT: TEMPORARY ACCESS PRESENTATION PASS" . PHP_EOL;
