<?php

declare(strict_types=1);

use App\Services\ChecadorV2PermissionService as Grant;

if (!isset($db) || PHP_SAPI !== 'cli') {
    exit(1);
}

$expected = [
    Grant::JOURNEY_READ => [null, null, null, true],
    Grant::ADMIN_PIN_ISSUE => [null, null, null, true],
    Grant::ADMIN_PIN_REVOKE => [null, null, null, true],
    Grant::INCIDENCE_READ => ['permanent', '2020-01-01 16:00:00.000000', null, true],
    Grant::INCIDENCE_CREATE => ['temporary', '2099-01-01 16:00:00.000000', '2099-01-02 16:00:00.000000', false],
];
if ($positionGrantMode === 'fixed') {
    foreach ([
        Grant::ATTENDANCE_POLICY_READ, Grant::SCHEDULE_READ, Grant::SCHEDULE_EDIT,
        Grant::DEVICE_READ, Grant::READER_PROFILE_READ,
    ] as $key) {
        $expected[$key] = [null, null, null, true];
    }
}
$grants = $db->table('op_rh_v2_permission_grants')
    ->where('principal_type', 'POSITION')->where('principal_id', 6)->get()->keyBy('permission_key');
$events = $db->table('op_rh_v2_m11_configuration_audit')->get();
$assert = static function (bool $ok, string $label): void {
    if (!$ok) {
        throw new RuntimeException('FAIL ' . $label);
    }
    echo 'PASS ' . $label . PHP_EOL;
};
$assert($grants->count() === count($expected), 'exactly the accepted position grants were saved');
foreach ($expected as $key => [$mode, $from, $until, $effective]) {
    $row = $grants->get($key);
    $event = $events->first(static fn($item): bool => $item->permission_key === $key && $item->action === 'SET_ALLOW');
    $change = $event ? json_decode($event->permission_change_json, true, 512, JSON_THROW_ON_ERROR) : [];
    $assert($row && (int) $row->granted === 1 && (int) $row->active === 1
        && $row->valid_from_utc === $from && $row->valid_until_utc === $until
        && (int) $row->updated_by_user_id === 496
        && Grant::allows(641, 6, $key) === $effective
        && $event && (int) $event->actor_portal_user_id === 496
        && (int) $event->entity_id === (int) $row->id
        && $change['principal_type'] === 'POSITION' && $change['principal_id'] === 6
        && $change['validity_mode'] === $mode
        && ($change['before']['assigned'] ?? null) === false
        && ($change['after']['granted'] ?? null) === 1
        && array_key_exists('valid_from_utc', $change['after']) && $change['after']['valid_from_utc'] === $from
        && array_key_exists('valid_until_utc', $change['after']) && $change['after']['valid_until_utc'] === $until
        && $row->reason === $change['reason'], 'persisted grant, inheritance and audit for ' . $key);
}
$individualCount = $positionGrantMode === 'fixed' ? 1 : 0;
$assert($events->count() === count($expected) + $individualCount
    && $db->table('op_rh_v2_permission_grants')->count() === count($expected) + $individualCount,
    'rejected and self-directed requests generated no writes or audit entries');
if ($individualCount === 1) {
    $assert(!Grant::allows(638, 6, Grant::SCHEDULE_READ) && Grant::allows(641, 6, Grant::SCHEDULE_READ)
        && $events->contains(static fn($event): bool => $event->action === 'SET_DENY'
            && (int) $event->actor_portal_user_id === 496
            && $event->permission_key === Grant::SCHEDULE_READ),
        'individual denial takes precedence over inherited position permission and is audited');
}
