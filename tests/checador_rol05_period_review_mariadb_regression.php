<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Core\Auth;
use App\Models\Usuario;
use App\Services\ChecadorPeriodRoleReviewSqlService;
use Illuminate\Database\Capsule\Manager as Capsule;

if (getenv('CHECADOR_ROL05_ISOLATED_MARIADB') !== '1'
    || getenv('DB_DATABASE') !== 'checador_rol05_isolated') {
    fwrite(STDERR, "ROL-05 tests require the disposable MariaDB runner.\n");
    exit(2);
}

$database = new Capsule();
$database->addConnection([
    'driver' => 'mysql',
    'host' => getenv('DB_HOST') ?: '127.0.0.1',
    'port' => getenv('DB_PORT') ?: '33080',
    'database' => getenv('DB_DATABASE'),
    'username' => getenv('DB_USERNAME') ?: 'root',
    'password' => getenv('DB_PASSWORD') ?: '',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
]);
$database->setAsGlobal();
$database->bootEloquent();

$assertions = 0;
$failures = [];
$check = static function (bool $condition, string $label) use (&$assertions, &$failures): void {
    $assertions++;
    if (!$condition) $failures[] = $label;
};
$expectFailure = static function (callable $callback, string $label) use ($check): void {
    try {
        $callback();
        $check(false, $label);
    } catch (Throwable) {
        $check(true, $label);
    }
};

$version = (string) Capsule::selectOne('SELECT VERSION() AS version')->version;
$check(str_starts_with($version, '10.11.'), 'isolated runtime is MariaDB 10.11');
$check(Capsule::selectOne("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_turnos_confirmaciones_periodo'")->ENGINE === 'InnoDB', 'confirmation table uses InnoDB');

Capsule::table('op_rh_localidades')->insert([
    ['id' => 1, 'localidad' => 'Estación de prueba'],
    ['id' => 2, 'localidad' => 'Localidad sin alcance'],
    ['id' => 9, 'localidad' => 'Autolavado'],
]);
Capsule::table('tb_usuarios')->insert([
    ['id' => 6, 'estatus' => 0, 'id_puesto' => 6, 'nombre' => 'Encargada de prueba'],
    ['id' => 13, 'estatus' => 0, 'id_puesto' => 13, 'nombre' => 'Dirección de prueba'],
    ['id' => 7, 'estatus' => 0, 'id_puesto' => 7, 'nombre' => 'Puesto ajeno'],
    ['id' => 60, 'estatus' => 1, 'id_puesto' => 6, 'nombre' => 'Encargada inactiva'],
]);

$insertRow = static function (array $values): int {
    return (int) Capsule::table('op_rh_v2_turnos_confirmaciones_periodo')->insertGetId($values);
};
$row = static function (
    int $locality, string $cadence, int $year, int $number, string $start, string $end,
    int $revision, ?int $previous, int $actor, string $idempotency, string $json = '{"entries":[]}'
): array {
    return [
        'localidad_id' => $locality, 'periodicidad' => $cadence, 'periodo_anio' => $year,
        'periodo_numero' => $number, 'fecha_inicio' => $start, 'fecha_fin' => $end,
        'revision_no' => $revision, 'confirmacion_anterior_id' => $previous,
        'responsable_usuario_id' => $actor, 'confirmada_en_utc' => '2026-12-10 12:00:00.000000',
        'snapshot_json' => $json, 'snapshot_sha256' => hash('sha256', $json),
        'idempotency_key_sha256' => hash('sha256', $idempotency),
        'payload_fingerprint' => hash('sha256', implode('|', [$locality, $cadence, $year, $number, $start, $end])),
    ];
};

$firstId = $insertRow($row(1, 'SEMANAL', 2026, 50, '2026-12-10', '2026-12-16', 1, null, 6, 'ddl-week-root-key-0001'));
$check($firstId > 0, 'weekly revision 1 inserts and reads through the schema');

$fortnightId = $insertRow($row(9, 'QUINCENAL', 2026, 24, '2026-12-16', '2026-12-31', 1, null, 6, 'ddl-fortnight-root-0001'));
$check($fortnightId > 0, 'quincenal revision 1 inserts with the month-end range');

$secondId = $insertRow($row(1, 'SEMANAL', 2026, 50, '2026-12-10', '2026-12-16', 2, $firstId, 6, 'ddl-week-revision-key-0002'));
$check($secondId > $firstId, 'same-period revision 2 points to revision 1');

$expectFailure(static fn() => $insertRow($row(1, 'SEMANAL', 2026, 50, '2026-12-10', '2026-12-16', 2, $firstId, 6, 'ddl-week-branch-key-0003')), 'duplicate revision branch is rejected');
$expectFailure(static fn() => $insertRow($row(1, 'SEMANAL', 2026, 51, '2026-12-17', '2026-12-23', 1, null, 6, 'ddl-week-root-key-0001')), 'idempotency key is unique per responsible actor');
$expectFailure(static fn() => $insertRow($row(1, 'SEMANAL', 2026, 51, '2026-12-17', '2026-12-23', 2, $secondId, 6, 'ddl-week-cross-period-0004')), 'previous link to another period is rejected');
$expectFailure(static fn() => $insertRow($row(2, 'SEMANAL', 2026, 50, '2026-12-10', '2026-12-16', 2, $firstId, 6, 'ddl-week-cross-local-0005')), 'previous link to another locality is rejected');
$expectFailure(static fn() => $insertRow($row(1, 'SEMANAL', 2026, 50, '2026-12-10', '2026-12-16', 4, $secondId, 6, 'ddl-week-skip-revision-0006')), 'revision gap is rejected');
$expectFailure(static fn() => $insertRow($row(1, 'QUINCENAL', 2026, 23, '2026-12-16', '2026-12-30', 1, null, 6, 'ddl-invalid-fortnight-0007')), 'invalid fortnight dates and number are rejected');
$expectFailure(static fn() => $insertRow($row(1, 'SEMANAL', 2026, 50, '2026-12-10', '2026-12-17', 1, null, 6, 'ddl-invalid-week-0008')), 'weekly period with eight dates is rejected');
$expectFailure(static fn() => $insertRow($row(1, 'SEMANAL', 2026, 50, '2026-12-10', '2026-12-16', 1, null, 999, 'ddl-invalid-actor-0009')), 'unknown responsible user is rejected by foreign key');

$expectFailure(static fn() => Capsule::table('op_rh_v2_turnos_confirmaciones_periodo')->where('id', $firstId)->update(['periodo_numero' => 51]), 'append-only trigger rejects UPDATE');
$expectFailure(static fn() => Capsule::table('op_rh_v2_turnos_confirmaciones_periodo')->where('id', $firstId)->delete(), 'append-only trigger rejects DELETE');

$weeklyPeriod = [
    'locality_id' => 1, 'type' => 'week', 'year' => 2026, 'number' => 52,
    'start_date' => '2026-12-24', 'end_date' => '2026-12-30',
    'dates' => array_map(static fn(int $offset): array => [
        'date' => (new DateTimeImmutable('2026-12-24', new DateTimeZone('UTC')))->modify('+' . $offset . ' days')->format('Y-m-d'),
    ], range(0, 6)),
];
$weeklyReminderPeriod = [
    'locality_id' => 1, 'type' => 'week', 'year' => 2026, 'number' => 51,
    'start_date' => '2026-12-17', 'end_date' => '2026-12-23',
    'dates' => array_map(static fn(int $offset): array => [
        'date' => (new DateTimeImmutable('2026-12-17', new DateTimeZone('UTC')))->modify('+' . $offset . ' days')->format('Y-m-d'),
    ], range(0, 6)),
];
$preActivationPeriod = [
    'locality_id' => 1, 'type' => 'week', 'year' => 2026, 'number' => 49,
    'start_date' => '2026-12-03', 'end_date' => '2026-12-09',
    'dates' => array_map(static fn(int $offset): array => [
        'date' => (new DateTimeImmutable('2026-12-03', new DateTimeZone('UTC')))->modify('+' . $offset . ' days')->format('Y-m-d'),
    ], range(0, 6)),
];
$fortnightPeriod = [
    'locality_id' => 1, 'type' => 'fortnight', 'year' => 2026, 'number' => 24,
    'start_date' => '2026-12-16', 'end_date' => '2026-12-31',
    'dates' => array_map(static fn(int $offset): array => [
        'date' => (new DateTimeImmutable('2026-12-16', new DateTimeZone('UTC')))->modify('+' . $offset . ' days')->format('Y-m-d'),
    ], range(0, 15)),
];
$buildWeeks = static function (array $period, int $assignmentId, int $templateVersion, bool $addMidPeriodWorker = false): array {
    $groups = [];
    foreach ($period['dates'] as $dateEntry) {
        $date = $dateEntry['date'];
        $monday = \App\Services\ChecadorWeeklyScheduleService::monday($date);
        $groups[$monday]['dates'][] = $date;
    }
    $result = [];
    foreach ($groups as $monday => $group) {
        $workerRows = [];
        $workerDates = $group['dates'];
        $cells = [];
        foreach (array_merge($workerDates, \App\Services\ChecadorWeeklyScheduleService::dates($monday)) as $dateEntry) {
            $date = is_array($dateEntry) ? $dateEntry['date'] : $dateEntry;
            if (!in_array($date, $workerDates, true)) continue;
            $weekday = \App\Services\ChecadorWeeklyScheduleService::weekdayFor($date);
            $cells[$date] = [
                'status' => 'assigned', 'assignment_type' => 'HABITUAL',
                'assignment' => [
                    'id' => $assignmentId, 'id_personal' => 42, 'id_estacion' => (int) $period['locality_id'],
                    'id_plantilla' => 17, 'tipo_asignacion' => 'HABITUAL', 'dia_semana' => $weekday,
                    'valido_desde' => $period['start_date'], 'valido_hasta' => null, 'es_activo' => 1,
                    'id_cobertura_version' => null,
                ],
                'template' => [
                    'id' => 17, 'version' => $templateVersion, 'tipo_turno' => 'DAY', 'scope' => 'GLOBAL',
                    'id_estacion' => null, 'es_activo' => 1,
                    'segmentos' => [[
                        'ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '09:00',
                        'hora_fin_local' => '17:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0,
                    ]],
                ],
            ];
        }
        $workerRows[] = [
            'worker_id' => 42, 'verified_dates' => $workerDates, 'versioned_verified_dates' => $workerDates,
            'cells' => $cells,
        ];
        if ($addMidPeriodWorker && $monday === '2026-12-28') {
            $newDate = '2026-12-29';
            $weekday = \App\Services\ChecadorWeeklyScheduleService::weekdayFor($newDate);
            $workerRows[] = [
                'worker_id' => 43, 'verified_dates' => [$newDate], 'versioned_verified_dates' => [$newDate],
                'cells' => [$newDate => [
                    'status' => 'rest', 'assignment_type' => 'HABITUAL',
                    'assignment' => [
                        'id' => $assignmentId + 1, 'id_personal' => 43, 'id_estacion' => (int) $period['locality_id'],
                        'id_plantilla' => null, 'tipo_asignacion' => 'HABITUAL', 'dia_semana' => $weekday,
                        'valido_desde' => $newDate, 'valido_hasta' => null, 'es_activo' => 1,
                        'id_cobertura_version' => null,
                    ],
                    'template' => null,
                ]],
            ];
        }
        $result[$monday] = ['monday' => $monday, 'roster_status' => 'ready', 'workers' => $workerRows];
    }
    return $result;
};
$weeklyWeeks = $buildWeeks($weeklyPeriod, 5200, 1);
$snapshotOne = ChecadorPeriodRoleReviewSqlService::snapshotFromWeeks($weeklyPeriod, $weeklyWeeks);
$check(($snapshotOne['ok'] ?? false) === true && strlen((string) ($snapshotOne['snapshot_sha256'] ?? '')) === 64, 'weekly server matrix yields a canonical SHA-256 snapshot');
$changedTemplateWeeks = $buildWeeks($weeklyPeriod, 5200, 2);
$snapshotTemplateChange = ChecadorPeriodRoleReviewSqlService::snapshotFromWeeks($weeklyPeriod, $changedTemplateWeeks);
$check(($snapshotTemplateChange['snapshot_sha256'] ?? '') !== ($snapshotOne['snapshot_sha256'] ?? ''), 'effective template version change changes the snapshot');
$newWorkerWeeks = $buildWeeks($fortnightPeriod, 7000, 1, true);
$snapshotWithNewWorker = ChecadorPeriodRoleReviewSqlService::snapshotFromWeeks($fortnightPeriod, $newWorkerWeeks);
$withoutNewWorker = ChecadorPeriodRoleReviewSqlService::snapshotFromWeeks($fortnightPeriod, $buildWeeks($fortnightPeriod, 7000, 1));
$check(($snapshotWithNewWorker['snapshot_sha256'] ?? '') !== ($withoutNewWorker['snapshot_sha256'] ?? ''), 'new employee during the period changes the snapshot');
$partialWeeks = $weeklyWeeks;
$partialWeeks['2026-12-21']['roster_status'] = 'partial';
$check((ChecadorPeriodRoleReviewSqlService::snapshotFromWeeks($weeklyPeriod, $partialWeeks)['error'] ?? '') === 'membership_unverified', 'unverified roster cannot be confirmed');
$incompleteWeeks = $weeklyWeeks;
$incompleteWeeks['2026-12-21']['workers'][0]['cells']['2026-12-24'] = [
    'status' => 'unassigned', 'assignment' => null, 'template' => null,
];
$incompleteSnapshot = ChecadorPeriodRoleReviewSqlService::snapshotFromWeeks($weeklyPeriod, $incompleteWeeks);
$check(($incompleteSnapshot['ok'] ?? false) === true && ($incompleteSnapshot['counts']['unassigned'] ?? 0) === 1,
    'incomplete programming remains an explicit review state rather than blocking the administrative record');
$check(($snapshotOne['counts']['scheduled'] ?? 0) === 7, 'snapshot uses seven existing habitual assignments without creating assignments');

$now = new DateTimeImmutable('2026-12-14T12:00:00Z', new DateTimeZone('UTC'));
$authorize = static fn(Usuario $user, int $locality, string $operation): bool =>
    in_array($locality, [1, 9], true) && in_array($operation, ['read', 'review'], true);
$periods = [
    '1:2026:52' => $weeklyPeriod,
    '1:2026:24' => $fortnightPeriod,
    '9:2026:23' => [
        'locality_id' => 9, 'type' => 'fortnight', 'year' => 2026, 'number' => 23,
        'start_date' => '2026-12-01', 'end_date' => '2026-12-15',
        'dates' => array_map(static fn(int $offset): array => [
            'date' => (new DateTimeImmutable('2026-12-01', new DateTimeZone('UTC')))->modify('+' . $offset . ' days')->format('Y-m-d'),
        ], range(0, 14)),
    ],
];
$snapshotByLocality = [1 => $snapshotOne];
$providerCalls = 0;
$provider = static function (Usuario $user, int $locality, array $period) use (&$snapshotByLocality, &$providerCalls, $newWorkerWeeks): array {
    $providerCalls++;
    if ($locality === 1 && ($period['type'] ?? '') === 'week') return $snapshotByLocality[1];
    $weeks = $locality === 1 ? $newWorkerWeeks : [];
    if ($locality === 9) {
        foreach (array_column($period['dates'] ?? [], 'date') as $date) {
            $monday = \App\Services\ChecadorWeeklyScheduleService::monday((string) $date);
            if ($monday !== null) $weeks[$monday] = ['monday' => $monday, 'roster_status' => 'ready', 'workers' => []];
        }
    }
    return ChecadorPeriodRoleReviewSqlService::snapshotFromWeeks($period, $weeks);
};
$resolver = static fn(int $locality, int $year, int $number): ?array =>
    $periods[$locality . ':' . $year . ':' . $number] ?? null;
$service = new ChecadorPeriodRoleReviewSqlService($authorize, $provider, $resolver, static function () use (&$now): DateTimeImmutable { return $now; });
$actor = Usuario::query()->whereKey(6)->first();
$director = Usuario::query()->whereKey(13)->first();
$other = Usuario::query()->whereKey(7)->first();
$inactive = Usuario::query()->whereKey(60)->first();
$_SESSION = ['usuario' => ['id' => 6]];
Auth::forget();

$weeklyReminder = $service->summaryFromWeeks(
    $actor, 1, $weeklyReminderPeriod, $buildWeeks($weeklyReminderPeriod, 5100, 1), 'America/Mexico_City'
);
$check(($weeklyReminder['reminder_visible'] ?? false) === true
    && ($weeklyReminder['status'] ?? '') === 'pending_review'
    && ($weeklyReminder['deadline_text'] ?? '') === 'Miércoles 16 de diciembre de 2026, 18:00 h',
    'weekly reminder begins Monday and deadline stays Wednesday at 18:00 local time');
$preActivation = $service->summaryFromWeeks(
    $actor, 1, $preActivationPeriod, $buildWeeks($preActivationPeriod, 4900, 1), 'America/Mexico_City'
);
$check(($preActivation['reminder_visible'] ?? true) === false && ($preActivation['overdue'] ?? true) === false,
    'periods whose reminder window predates activation do not generate historical alerts or delinquencies');

$weeklyInput = [
    'workplace_id' => 1, 'period_year' => 2026, 'period_number' => 52,
    'period_start' => '2026-12-24', 'period_end' => '2026-12-30',
    'cadence' => 'SEMANAL', 'idempotency_key' => 'rol05-weekly-first-confirm-0001',
];
$maliciousInput = $weeklyInput + ['snapshot_json' => '{"entries":[]}'];
$check(($service->confirmPeriodReview($actor, $maliciousInput)['error'] ?? '') === 'invalid_request', 'client-provided snapshot is rejected');
$first = $service->confirmPeriodReview($actor, $weeklyInput);
$check(($first['ok'] ?? false) === true && ($first['revision'] ?? 0) === 1, 'weekly confirmation persists revision 1 without schedule edits');
$stored = Capsule::table('op_rh_v2_turnos_confirmaciones_periodo')
    ->where('localidad_id', 1)->where('periodo_numero', 52)->where('periodicidad', 'SEMANAL')->first();
$check($stored !== null && hash_equals((string) $stored->snapshot_sha256, hash('sha256', (string) $stored->snapshot_json)), 'server snapshot and readback hash are stored');
$check($providerCalls === 1, 'the first confirmation generated the snapshot on the server');
$snapshotByLocality[1] = $snapshotTemplateChange;
$replay = $service->confirmPeriodReview($actor, $weeklyInput);
$check(($replay['ok'] ?? false) === true && ($replay['replayed'] ?? false) === true
    && ($replay['id'] ?? 0) === ($first['id'] ?? -1) && $providerCalls === 1, 'double submit replays one idempotent confirmation');
$conflictInput = $weeklyInput;
$conflictInput['period_end'] = '2026-12-31';
$check(($service->confirmPeriodReview($actor, $conflictInput)['error'] ?? '') === 'idempotency_conflict', 'idempotency key reuse with changed context is rejected');

$changedInput = $weeklyInput;
$changedInput['idempotency_key'] = 'rol05-weekly-template-change-0002';
$second = $service->confirmPeriodReview($actor, $changedInput);
$check(($second['ok'] ?? false) === true && ($second['revision'] ?? 0) === 2, 'changed template produces revision 2');
$secondRow = Capsule::table('op_rh_v2_turnos_confirmaciones_periodo')->where('id', $second['id'] ?? 0)->first();
$check((int) ($secondRow->confirmacion_anterior_id ?? 0) === (int) ($first['id'] ?? 0), 'new revision preserves link to the previous confirmation');

$sameReviewInput = $weeklyInput;
$sameReviewInput['idempotency_key'] = 'rol05-weekly-no-change-second-key-0006';
$sameReview = $service->confirmPeriodReview($actor, $sameReviewInput);
$check(($sameReview['ok'] ?? false) === true && ($sameReview['already_current'] ?? false) === true
    && ($sameReview['revision'] ?? 0) === 2, 'confirming an unchanged current role does not create a redundant revision');
$summaryCurrent = $service->summaryFromWeeks($actor, 1, $weeklyPeriod, $changedTemplateWeeks, 'America/Mexico_City');
$check(($summaryCurrent['status'] ?? '') === 'confirmed'
    && ($summaryCurrent['latest']['actor_name'] ?? '') === 'Encargada de prueba'
    && count($summaryCurrent['history'] ?? []) === 2, 'current revision displays confirmed status, responsible and history');
$summaryStale = $service->summaryFromWeeks($actor, 1, $weeklyPeriod, $weeklyWeeks, 'America/Mexico_City');
$check(($summaryStale['status'] ?? '') === 'requires_new_review'
    && ($summaryStale['requires_new_review'] ?? false) === true, 'later schedule difference requires a new review');

$now = new DateTimeImmutable('2026-12-16T20:00:00Z', new DateTimeZone('UTC'));
$fortnightInput = [
    'workplace_id' => 1, 'period_year' => 2026, 'period_number' => 24,
    'period_start' => '2026-12-16', 'period_end' => '2026-12-31',
    'cadence' => 'QUINCENAL', 'idempotency_key' => 'rol05-fortnight-first-review-0003',
];
$fortnightPending = $service->summaryFromWeeks($actor, 1, $fortnightPeriod, $newWorkerWeeks, 'America/Mexico_City');
$check(($fortnightPending['status'] ?? '') === 'overdue'
    && ($fortnightPending['reminder_visible'] ?? false) === true, 'overdue review remains visible to Encargado after deadline');
$fortnightConfirmation = $service->confirmPeriodReview($actor, $fortnightInput);
$check(($fortnightConfirmation['ok'] ?? false) === true && ($fortnightConfirmation['revision'] ?? 0) === 1, 'quincenal confirmation persists independently');
$fortnightStale = $service->summaryFromWeeks($actor, 1, $fortnightPeriod, $withoutNewWorker, 'America/Mexico_City');
$check(($fortnightStale['requires_new_review'] ?? false) === true,
    'membership change from a new employee requires a new review without changing the prior evidence');

$_SESSION = ['usuario' => ['id' => 13]];
Auth::forget();
$directorSummary = $service->summaryFromWeeks($director, 1, $fortnightPeriod, $newWorkerWeeks, 'America/Mexico_City');
$check(($directorSummary['reminder_visible'] ?? true) === false && ($directorSummary['can_confirm'] ?? true) === false, 'Dirección has no reminder or confirmation action');
$check(($service->confirmPeriodReview($director, $weeklyInput)['error'] ?? '') === 'permission_denied', 'Dirección cannot create a manager confirmation');
$_SESSION = ['usuario' => ['id' => 7]];
Auth::forget();
$otherSummary = $service->summaryFromWeeks($other, 1, $fortnightPeriod, $newWorkerWeeks, 'America/Mexico_City');
$check(($otherSummary['reminder_visible'] ?? true) === false, 'other positions never receive review reminders');
$check(($service->confirmPeriodReview($other, $weeklyInput)['error'] ?? '') === 'permission_denied', 'other positions cannot confirm');
$_SESSION = ['usuario' => ['id' => 60]];
Auth::forget();
$check(($service->confirmPeriodReview($inactive, $weeklyInput)['error'] ?? '') === 'permission_denied', 'inactive Encargado cannot confirm');
$_SESSION = ['usuario' => ['id' => 6]];
Auth::forget();
$check(($service->confirmPeriodReview($actor, array_replace($weeklyInput, ['workplace_id' => 2]))['error'] ?? '') === 'permission_denied', 'unauthorized locality is denied');
$autolavadoInput = [
    'workplace_id' => 9, 'period_year' => 2026, 'period_number' => 23,
    'period_start' => '2026-12-01', 'period_end' => '2026-12-15',
    'cadence' => 'QUINCENAL', 'idempotency_key' => 'rol05-autolavado-confirm-0004',
];
$autolavado = $service->confirmPeriodReview($actor, $autolavadoInput);
$check(($autolavado['ok'] ?? false) === true, 'explicit Autolavado ACL scope is retained');

$parallelConfig = [
    'driver' => 'mysql', 'host' => getenv('DB_HOST') ?: '127.0.0.1',
    'port' => getenv('DB_PORT') ?: '33080', 'database' => getenv('DB_DATABASE'),
    'username' => getenv('DB_USERNAME') ?: 'root', 'password' => getenv('DB_PASSWORD') ?: '',
    'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '',
];
$database->addConnection($parallelConfig, 'parallel');
$parallel = Capsule::connection('parallel');
$lockName = 'checador_m03_assignment_writer';
$lock = $parallel->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lockName]);
$check((int) ($lock->acquired ?? 0) === 1, 'second connection holds the M03 writer lock');
$busyService = new ChecadorPeriodRoleReviewSqlService($authorize, $provider, $resolver, static function () use (&$now): DateTimeImmutable { return $now; }, 0);
$busyInput = $weeklyInput;
$busyInput['idempotency_key'] = 'rol05-concurrent-lock-test-0005';
$check(($busyService->confirmPeriodReview($actor, $busyInput)['error'] ?? '') === 'concurrent_write_busy', 'concurrent confirmation cannot bypass the shared M03 lock');
$parallel->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);

$rowsBeforeNoScheduleWrites = Capsule::table('op_rh_v2_turnos_confirmaciones_periodo')->count();
$check($rowsBeforeNoScheduleWrites === 7, 'only append-only review rows were persisted in the isolated database');
$check(!Capsule::schema()->hasTable('op_rh_v2_turnos_asignaciones'), 'confirmation path does not create or write M03 assignment tables');

if ($failures !== []) {
    foreach ($failures as $failure) fwrite(STDERR, "FAIL: {$failure}\n");
    fwrite(STDERR, "{$assertions} assertions; " . count($failures) . " failure(s).\n");
    exit(1);
}
echo "ROL-05 MariaDB " . $version . ": {$assertions} PASS\n";
