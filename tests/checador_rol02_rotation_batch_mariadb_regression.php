<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Models\Usuario;
use App\Services\ChecadorScheduleRotationPlanner;
use App\Services\ChecadorScheduleRotationPreviewService;
use App\Services\ChecadorWeeklyScheduleService;
use App\Services\ChecadorWeeklyScheduleSqlWriteService;
use App\Services\WorkerWorkplaceAssignmentResolver;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

if (getenv('CHECADOR_ROL02_ISOLATED_MARIADB') !== '1'
    || getenv('DB_DATABASE') !== 'checador_rol02_isolated') {
    fwrite(STDERR, "ROL-02 MariaDB regression requires its isolated runner.\n");
    exit(2);
}

$capsule = new Capsule();
$connectionConfig = [
    'driver' => 'mysql', 'host' => getenv('DB_HOST') ?: '127.0.0.1',
    'port' => getenv('DB_PORT') ?: '3306', 'database' => getenv('DB_DATABASE'),
    'username' => getenv('DB_USERNAME') ?: 'root', 'password' => getenv('DB_PASSWORD') ?: '',
    'unix_socket' => getenv('DB_SOCKET') ?: '', 'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci', 'prefix' => '',
];
$capsule->addConnection($connectionConfig);
$capsule->setAsGlobal();
$capsule->bootEloquent();

Capsule::schema()->create('op_rh_personal', static function (Blueprint $table): void {
    $table->increments('id'); $table->integer('estado'); $table->integer('id_estacion')->nullable();
    $table->string('nombre_completo')->nullable(); $table->string('no_colaborador')->nullable();
});
Capsule::schema()->create('op_rh_localidades', static function (Blueprint $table): void {
    $table->increments('id'); $table->integer('numlista')->nullable(); $table->string('localidad')->nullable();
});
Capsule::schema()->create('op_rh_personal_localidad_version', static function (Blueprint $table): void {
    $table->increments('id'); $table->integer('worker_id')->index(); $table->integer('workplace_id');
    $table->dateTime('valid_from_utc'); $table->dateTime('valid_to_utc')->nullable();
    $table->dateTime('recorded_at_utc'); $table->integer('recorded_by')->nullable();
    $table->string('reason')->nullable(); $table->integer('supersedes_id')->nullable();
});
Capsule::schema()->create('op_rh_v2_worker_workplace_coverage_versions', static function (Blueprint $table): void {
    $table->bigIncrements('id'); $table->string('coverage_uuid', 36); $table->integer('id_personal');
    $table->string('status', 16); $table->date('fecha_desde_local'); $table->date('fecha_hasta_local_exclusiva');
});
Capsule::schema()->create('op_rh_v2_turnos_plantillas', static function (Blueprint $table): void {
    $table->increments('id'); $table->string('clave'); $table->integer('version'); $table->string('nombre');
    $table->string('tipo_turno'); $table->string('scope'); $table->integer('id_estacion')->nullable(); $table->integer('es_activo');
});
Capsule::schema()->create('op_rh_v2_turnos_segmentos', static function (Blueprint $table): void {
    $table->increments('id'); $table->integer('id_plantilla'); $table->integer('ordinal'); $table->string('tipo_segmento');
    $table->string('hora_inicio_local'); $table->string('hora_fin_local');
    $table->integer('dia_offset_inicio'); $table->integer('dia_offset_fin');
});
Capsule::schema()->create('op_rh_v2_turnos_asignaciones', static function (Blueprint $table): void {
    $table->bigIncrements('id'); $table->integer('id_personal'); $table->integer('id_estacion'); $table->integer('id_plantilla')->nullable();
    $table->string('tipo_asignacion', 16); $table->string('dia_semana', 16); $table->date('valido_desde');
    $table->date('valido_hasta')->nullable(); $table->integer('es_activo'); $table->dateTime('creado_at');
    $table->dateTime('registrado_at_utc'); $table->integer('creado_por_usuario_id')->nullable();
    $table->integer('actualizado_por_usuario_id')->nullable(); $table->string('motivo', 255)->nullable();
    $table->bigInteger('id_cobertura_version')->nullable();
    $table->index(['id_personal', 'id_estacion', 'dia_semana', 'valido_desde', 'valido_hasta'], 'idx_rol02_asig_worker_date');
});
Capsule::schema()->create('op_rh_v2_turnos_audit_log', static function (Blueprint $table): void {
    $table->bigIncrements('id'); $table->string('entity_type', 32); $table->bigInteger('entity_id');
    $table->string('operacion', 32); $table->integer('id_usuario_actor'); $table->integer('id_estacion');
    $table->integer('id_personal')->nullable(); $table->string('tipo_asignacion', 16)->nullable();
    $table->date('valido_desde')->nullable(); $table->date('valido_hasta')->nullable();
    $table->integer('id_plantilla')->nullable(); $table->integer('version_plantilla')->nullable();
    $table->longText('detalle_json')->nullable(); $table->dateTime('recorded_at_utc');
});
Capsule::schema()->create('op_rh_v2_jornadas_programadas', static function (Blueprint $table): void {
    $table->bigIncrements('id'); $table->integer('id_personal'); $table->integer('id_estacion');
    $table->date('fecha_jornada_local'); $table->unique(['id_personal', 'id_estacion', 'fecha_jornada_local'], 'uk_rol02_journey');
});
Capsule::schema()->create('op_rh_v2_localidades_zonas_horarias', static function (Blueprint $table): void {
    $table->increments('id'); $table->integer('id_localidad'); $table->date('valido_desde');
    $table->date('valido_hasta')->nullable(); $table->string('timezone_iana', 64);
});
Capsule::schema()->create('op_rh_v2_shift_template_station_lineage', static function (Blueprint $table): void {
    $table->increments('id'); $table->integer('id_estacion'); $table->integer('source_global_template_id');
    $table->string('source_global_clave'); $table->integer('source_global_version');
    $table->integer('local_template_id'); $table->string('local_clave');
});
Capsule::schema()->create('tb_usuarios', static function (Blueprint $table): void {
    $table->increments('id'); $table->integer('estatus'); $table->integer('id_puesto'); $table->integer('id_gas');
});
Capsule::schema()->create('tb_puestos', static function (Blueprint $table): void {
    $table->increments('id'); $table->string('nombre')->nullable();
});
Capsule::schema()->create('tb_estaciones', static function (Blueprint $table): void {
    $table->increments('id'); $table->integer('numlista'); $table->string('nombre'); $table->integer('estatus');
});
Capsule::schema()->create('modulos_dpto_operativo', static function (Blueprint $table): void {
    $table->increments('id'); $table->string('nombre'); $table->string('clave')->index();
    $table->string('ruta')->nullable(); $table->string('icono')->nullable(); $table->integer('activo');
});
Capsule::schema()->create('modulos_puestos_do', static function (Blueprint $table): void {
    $table->increments('id'); $table->integer('id_modulo'); $table->integer('id_puesto');
    foreach (['leer', 'crear', 'editar', 'eliminar', 'descargar'] as $permission) $table->integer($permission)->default(0);
});
Capsule::schema()->create('modulos_usuarios_do', static function (Blueprint $table): void {
    $table->increments('id'); $table->integer('id_modulo'); $table->integer('id_usuario');
    foreach (['leer', 'crear', 'editar', 'eliminar', 'descargar'] as $permission) $table->integer($permission)->default(0);
});
Capsule::schema()->create('modulos_sub_dpto_operativo', static function (Blueprint $table): void {
    $table->increments('id'); $table->integer('id_modulo'); $table->string('nombre');
    $table->string('clave')->index(); $table->string('ruta')->nullable(); $table->string('icono')->nullable(); $table->integer('activo');
});
Capsule::schema()->create('modulos_sub_puestos_do', static function (Blueprint $table): void {
    $table->increments('id'); $table->integer('id_sub_modulo'); $table->integer('id_puesto');
});
Capsule::schema()->create('modulos_sub_usuarios_do', static function (Blueprint $table): void {
    $table->increments('id'); $table->integer('id_sub_modulo'); $table->integer('id_usuario');
});
Capsule::schema()->create('modulos_sub_usuarios_config_do', static function (Blueprint $table): void {
    $table->increments('id'); $table->integer('id_usuario'); $table->integer('id_modulo'); $table->string('modo');
});
Capsule::schema()->create('tb_modulos_config', static function (Blueprint $table): void {
    $table->increments('id'); $table->string('modulo_key'); $table->string('tipo');
    $table->text('estaciones_soportadas')->nullable(); $table->text('departamentos_soportados')->nullable();
    $table->string('tipo_departamento'); $table->integer('allow_all'); $table->integer('activo');
});
Capsule::schema()->create('op_rh_v2_permission_grants', static function (Blueprint $table): void {
    $table->increments('id'); $table->string('permission_key'); $table->string('principal_type');
    $table->integer('principal_id'); $table->integer('active'); $table->integer('granted');
});

putenv('APP_ENV=dev');
putenv('CHECADOR_ADVANCED_DEMO_ENABLED=0');
Capsule::table('op_rh_localidades')->insert([
    ['id' => 1, 'numlista' => 1, 'localidad' => 'Interlomas'], ['id' => 9, 'numlista' => 9, 'localidad' => 'Autolavado'],
]);
Capsule::table('tb_estaciones')->insert([
    ['id' => 1, 'numlista' => 1, 'nombre' => 'Interlomas', 'estatus' => 0],
    ['id' => 9, 'numlista' => 9, 'nombre' => 'Autolavado', 'estatus' => 0],
]);
Capsule::table('op_rh_v2_localidades_zonas_horarias')->insert([
    ['id_localidad' => 1, 'valido_desde' => '2020-01-01', 'valido_hasta' => null, 'timezone_iana' => 'America/Mexico_City'],
    ['id_localidad' => 9, 'valido_desde' => '2020-01-01', 'valido_hasta' => null, 'timezone_iana' => 'America/Mexico_City'],
]);
Capsule::table('op_rh_v2_turnos_plantillas')->insert([
    ['id' => 10, 'clave' => 'DIA', 'version' => 1, 'nombre' => 'Diurno', 'tipo_turno' => 'DAY', 'scope' => 'GLOBAL', 'id_estacion' => null, 'es_activo' => 1],
    ['id' => 11, 'clave' => 'TARDE', 'version' => 1, 'nombre' => 'Vespertino', 'tipo_turno' => 'DAY', 'scope' => 'GLOBAL', 'id_estacion' => null, 'es_activo' => 1],
    ['id' => 12, 'clave' => 'NOCHE', 'version' => 1, 'nombre' => 'Nocturno', 'tipo_turno' => 'NIGHT', 'scope' => 'GLOBAL', 'id_estacion' => null, 'es_activo' => 1],
    ['id' => 90, 'clave' => 'AUTO', 'version' => 1, 'nombre' => 'Autolavado', 'tipo_turno' => 'DAY', 'scope' => 'STATION', 'id_estacion' => 9, 'es_activo' => 1],
]);
Capsule::table('op_rh_v2_turnos_segmentos')->insert([
    ['id_plantilla' => 10, 'ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '09:00', 'hora_fin_local' => '17:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0],
    ['id_plantilla' => 11, 'ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '14:00', 'hora_fin_local' => '22:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0],
    ['id_plantilla' => 12, 'ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '20:00', 'hora_fin_local' => '04:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 1],
    ['id_plantilla' => 90, 'ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '08:00', 'hora_fin_local' => '16:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0],
]);

$workerIds = [42, 43, 44, 45, 46, 47, 48, 49, 50, 51, 52, 53, 55, 56, 68, 70, 99];
Capsule::table('op_rh_personal')->insert(array_map(static fn(int $id): array => [
    'id' => $id, 'estado' => 1, 'id_estacion' => $id === 55 ? 9 : 1,
    'nombre_completo' => 'Colaborador de prueba ' . $id, 'no_colaborador' => 'T' . $id,
], $workerIds));
Capsule::table('op_rh_personal_localidad_version')->insert(array_map(static fn(int $id): array => [
    'worker_id' => $id, 'workplace_id' => $id === 55 ? 9 : 1,
    'valid_from_utc' => '2020-01-01 00:00:00', 'valid_to_utc' => null,
    'recorded_at_utc' => '2020-01-01 00:00:00', 'recorded_by' => 77,
    'reason' => 'Fixture aislado ROL-02', 'supersedes_id' => null,
], $workerIds));
$weekdays = ['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO', 'DOMINGO'];
foreach ($workerIds as $workerId) {
    foreach ($weekdays as $weekday) {
        Capsule::table('op_rh_v2_turnos_asignaciones')->insert([
            'id_personal' => $workerId, 'id_estacion' => $workerId === 55 ? 9 : 1,
            'id_plantilla' => $weekday === 'MIERCOLES' ? null : ($workerId === 55 ? 90 : 10),
            'tipo_asignacion' => 'HABITUAL', 'dia_semana' => $weekday, 'valido_desde' => '2020-01-01',
            'valido_hasta' => null, 'es_activo' => 1, 'creado_at' => '2020-01-01 00:00:00',
            'registrado_at_utc' => '2020-01-01 00:00:00', 'creado_por_usuario_id' => 77,
            'actualizado_por_usuario_id' => null, 'motivo' => 'Fixture M03', 'id_cobertura_version' => null,
        ]);
    }
}

$actor = new Usuario();
$actor->id = 77;
Capsule::table('tb_usuarios')->insert(['id' => 77, 'estatus' => 0, 'id_puesto' => 6, 'id_gas' => 1]);
Capsule::table('tb_puestos')->insert(['id' => 6, 'nombre' => 'Encargado']);
Capsule::table('modulos_dpto_operativo')->insert(['id' => 2, 'nombre' => 'Recursos Humanos', 'clave' => 'recursos-humanos', 'ruta' => '/', 'icono' => 'ti ti-users', 'activo' => 1]);
Capsule::table('modulos_puestos_do')->insert(['id_modulo' => 2, 'id_puesto' => 6, 'leer' => 1, 'crear' => 1, 'editar' => 1, 'eliminar' => 0, 'descargar' => 0]);
Capsule::table('modulos_sub_dpto_operativo')->insert(['id' => 20, 'id_modulo' => 2, 'nombre' => 'Checador', 'clave' => 'checador', 'ruta' => '/checador', 'icono' => 'ti ti-clock', 'activo' => 1]);
Capsule::table('modulos_sub_puestos_do')->insert(['id_sub_modulo' => 20, 'id_puesto' => 6]);
Capsule::table('tb_modulos_config')->insert([
    'id' => 1, 'modulo_key' => 'checador', 'tipo' => 'stations_and_departments',
    'estaciones_soportadas' => '[1]', 'departamentos_soportados' => '[]',
    'tipo_departamento' => 'localidades', 'allow_all' => 0, 'activo' => 1,
]);
Capsule::table('op_rh_v2_permission_grants')->insert([
    ['permission_key' => 'checador.programacion.leer', 'principal_type' => 'POSITION', 'principal_id' => 6, 'active' => 1, 'granted' => 1],
    ['permission_key' => 'checador.programacion.editar', 'principal_type' => 'POSITION', 'principal_id' => 6, 'active' => 1, 'granted' => 1],
]);
$_SESSION = ['usuario' => ['id' => 77]];
\App\Core\Auth::forget();
$membershipAllowed = [];
foreach ($workerIds as $workerId) $membershipAllowed[$workerId . ':' . ($workerId === 55 ? 9 : 1)] = true;
$membershipFailureAt = [];
$authorize = static fn(Usuario $user, int $workplace): bool => (int) $user->id === 77 && in_array($workplace, [1, 9], true);
$membership = static function (int $worker, int $workplace, string $from, string $to) use (&$membershipAllowed, &$membershipFailureAt): array {
    if (!empty($membershipFailureAt[$worker . ':' . $workplace . ':' . $from])) {
        return ['ok' => false, 'error' => 'membership_unverified'];
    }
    return !empty($membershipAllowed[$worker . ':' . $workplace])
        ? ['ok' => true, 'valid_to' => null]
        : ['ok' => false, 'error' => 'membership_unverified'];
};
$clock = static fn(): DateTimeImmutable => new DateTimeImmutable('2026-12-01T12:00:00Z', new DateTimeZone('UTC'));

$previewFactory = static function (Usuario $user, int $workplace, array $input): array {
    $dates = ChecadorScheduleRotationPlanner::dates($input['start_date'], $input['mode'], $input['horizon']);
    if ($dates === null) return ['ok' => false];
    $entries = $before = $versions = [];
    foreach ($input['worker_ids'] as $workerId) {
        foreach ($dates as $date) {
            $weekday = ChecadorWeeklyScheduleService::weekdayFor($date);
            $baseline = Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', $workerId)
                ->where('id_estacion', $workplace)->where('tipo_asignacion', 'HABITUAL')->where('dia_semana', $weekday)
                ->where('es_activo', 1)->where('valido_desde', '<=', $date)
                ->where(static fn($query) => $query->whereNull('valido_hasta')->orWhere('valido_hasta', '>', $date))
                ->orderByDesc('valido_desde')->orderByDesc('id')->first([
                    'id', 'id_personal', 'id_estacion', 'id_plantilla', 'tipo_asignacion', 'dia_semana',
                    'valido_desde', 'valido_hasta', 'es_activo', 'motivo',
                ]);
            if ($baseline === null) return ['ok' => false];
            $before[$workerId][$date] = [
                'id' => (int) $baseline->id, 'id_personal' => (int) $baseline->id_personal,
                'id_estacion' => (int) $baseline->id_estacion,
                'id_plantilla' => $baseline->id_plantilla === null ? null : (int) $baseline->id_plantilla,
                'tipo_asignacion' => (string) $baseline->tipo_asignacion, 'dia_semana' => (string) $baseline->dia_semana,
                'valido_desde' => (string) $baseline->valido_desde,
                'valido_hasta' => $baseline->valido_hasta === null ? null : (string) $baseline->valido_hasta,
                'es_activo' => (int) $baseline->es_activo, 'motivo' => $baseline->motivo === null ? null : (string) $baseline->motivo,
            ];
            $templateId = $baseline->id_plantilla === null ? null : (int) ($input['sequence'][0] ?? 10);
            if ($baseline->id_plantilla !== null) {
                $mode = strtoupper((string) ($input['mode'] ?? 'FIXED'));
                $start = new DateTimeImmutable((string) $input['start_date'], new DateTimeZone('UTC'));
                $target = new DateTimeImmutable($date, new DateTimeZone('UTC'));
                $elapsedDays = (int) $start->diff($target)->format('%a');
                $cycle = match ($mode) {
                    'EVERY_7_DAYS' => intdiv($elapsedDays, 7),
                    'EVERY_14_DAYS' => intdiv($elapsedDays, 14),
                    'EVERY_15_DAYS' => intdiv($elapsedDays, 15),
                    'CALENDAR_FORTNIGHT' => max(0,
                        (((int) $target->format('Y') * 24) + (((int) $target->format('n') - 1) * 2) + ((int) $target->format('j') >= 16 ? 1 : 0))
                        - (((int) $start->format('Y') * 24) + (((int) $start->format('n') - 1) * 2) + ((int) $start->format('j') >= 16 ? 1 : 0))
                    ),
                    default => 0,
                };
                $sequence = array_values(array_map('intval', $input['sequence'] ?? [10]));
                $offset = (int) (($input['worker_offsets'][$workerId] ?? null) ?? ($input['group_offset'] ?? 0));
                $templateId = $sequence[($offset + $cycle) % count($sequence)];
            }
            if ($templateId !== null) {
                $versions[$templateId] = (int) Capsule::table('op_rh_v2_turnos_plantillas')->where('id', $templateId)->value('version');
            }
            $entries[] = [
                'worker_id' => (int) $workerId, 'worker_name' => 'Colaborador ' . $workerId,
                'date' => $date, 'status' => 'ready', 'template_id' => $templateId,
            ];
        }
    }
    $post = array_map(static fn(int $id): array => [
        'worker_id' => $id, 'worker_name' => 'Colaborador ' . $id,
        'date' => (new DateTimeImmutable((string) end($dates), new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d'),
        'label' => 'Horario habitual', 'status' => 'assigned', 'assignment_type' => 'HABITUAL',
    ], $input['worker_ids']);
    $source = ['entries' => $entries, 'before' => $before, 'versions' => $versions, 'post' => $post];
    return ['ok' => true, 'preview' => [
        'can_confirm' => true, 'entries' => $entries, '_before_assignments' => $before,
        '_template_versions' => $versions, 'post_horizon' => $post,
        '_confirmation_fingerprint' => hash('sha256', json_encode($source, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
    ]];
};

$service = new ChecadorWeeklyScheduleSqlWriteService($authorize, $membership, null, $clock, $previewFactory);
$passes = 0;
$assert = static function (bool $condition, string $message) use (&$passes): void {
    if (!$condition) throw new RuntimeException('FAIL ' . $message);
    $passes++;
    echo 'PASS ' . $message . PHP_EOL;
};
$rosterResolver = new WorkerWorkplaceAssignmentResolver($clock);
$effectiveInstants = array_map(static fn(int $day): string => sprintf('2026-12-%02dT12:00:00Z', $day), range(1, 8));
$recordedAt = '2026-12-01T12:00:00Z';
$dbConnection = Capsule::connection();
$dbConnection->enableQueryLog();
$legacyPerInstant = array_map(
    static fn(string $instant): array => $rosterResolver->resolveAssignments(42, $instant, $recordedAt),
    $effectiveInstants
);
$legacyResolverQueryCount = count($dbConnection->getQueryLog());
$dbConnection->flushQueryLog();
$batchedInstants = $rosterResolver->resolveAssignmentsForInstants(42, $effectiveInstants, $recordedAt);
$batchedResolverQueryCount = count($dbConnection->getQueryLog());
$dbConnection->flushQueryLog();
$legacySamplesMs = [];
$batchedSamplesMs = [];
for ($sample = 0; $sample < 5; $sample++) {
    $started = hrtime(true);
    foreach ($effectiveInstants as $instant) $rosterResolver->resolveAssignments(42, $instant, $recordedAt);
    $legacySamplesMs[] = (hrtime(true) - $started) / 1_000_000;
    $dbConnection->flushQueryLog();
    $started = hrtime(true);
    $rosterResolver->resolveAssignmentsForInstants(42, $effectiveInstants, $recordedAt);
    $batchedSamplesMs[] = (hrtime(true) - $started) / 1_000_000;
    $dbConnection->flushQueryLog();
}
$dbConnection->disableQueryLog();
$medianMs = static function (array $samples): float {
    sort($samples, SORT_NUMERIC);
    return (float) ($samples[(int) floor(count($samples) / 2)] ?? 0.0);
};
$assert($legacyPerInstant === $batchedInstants && $legacyResolverQueryCount === 16 && $batchedResolverQueryCount === 2,
    'request-scoped roster batch preserves all eight resolver results and reduces this verified membership workload from 16 SQL reads to 2');
echo sprintf("ROL06 resolver benchmark: 8 effective dates, median of 5 runs; per-date %.3f ms / 16 SQL, batched %.3f ms / 2 SQL\n",
    $medianMs($legacySamplesMs), $medianMs($batchedSamplesMs));
$inputFor = static function (int $workerId, string $key, string $reason = 'ROL-02 prueba MariaDB') use ($previewFactory, $actor): array {
    $input = [
        'workplace_id' => $workerId === 55 ? 9 : 1, 'start_date' => '2026-12-07', 'mode' => 'FIXED',
        'horizon' => 'FOUR_WEEKS', 'worker_ids' => [$workerId], 'sequence' => [$workerId === 55 ? 90 : 10],
        'group_offset' => 0, 'worker_offsets' => [], 'reason' => $reason,
    ];
    $plan = $previewFactory($actor, (int) $input['workplace_id'], $input);
    $input['idempotency_key'] = $key;
    $input['confirmation_fingerprint'] = (string) ($plan['preview']['_confirmation_fingerprint'] ?? '');
    return $input;
};

$rangeBaseCount = Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 70)->count();
$rangeInput = [
    'workplace_id' => 1, 'worker_id' => 70, 'start_date' => '2026-12-03', 'end_date' => '2026-12-05',
    'template_id' => '12', 'preserve_habitual_rests' => false, 'idempotency_key' => 'rol06-range-mariadb-worker70-001',
];
$rangeCreated = $service->createTemporaryRange($actor, $rangeInput);
$rangeRows = $rangeCreated['assignments'] ?? [];
$assert(($rangeCreated['ok'] ?? false) && count($rangeRows) === 3
    && array_column($rangeRows, 'valido_desde') === ['2026-12-03', '2026-12-04', '2026-12-05']
    && array_column($rangeRows, 'valido_hasta') === ['2026-12-04', '2026-12-05', '2026-12-06']
    && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 70)->count() === $rangeBaseCount + 3,
    'ROL-06 inclusive three-day overnight temporary range persists and reads back all dates in isolated MariaDB');
$rangeRead = (new App\Services\ChecadorWeeklyScheduleSqlReadService(
    static fn(?Usuario $readUser, int $place): bool => $readUser?->id === 77 && $place === 1
))->readWeek($actor, 1, '2026-11-30', [['worker_id' => 70]]);
$rangeMatrix = ($rangeRead['ok'] ?? false) ? ChecadorWeeklyScheduleService::matrix(
    [['worker_id' => 70]], $rangeRead['data']['assignments_by_worker'], $rangeRead['data']['templates_by_id'], '2026-11-30'
) : [];
$assert(($rangeMatrix['workers'][0]['cells']['2026-12-06']['assignment']['id_plantilla'] ?? null) === 10,
    'ROL-06 readback returns the habitual template the day after a finite temporary range ends');
$rangeAuditCount = Capsule::table('op_rh_v2_turnos_audit_log')->where('id_personal', 70)->where('operacion', 'TEMPORARY_RANGE_CREATE')->count();
$rangeReplay = $service->createTemporaryRange($actor, $rangeInput);
$assert(($rangeReplay['ok'] ?? false) && ($rangeReplay['replayed'] ?? false)
    && array_column($rangeReplay['assignments'] ?? [], 'id') === array_column($rangeRows, 'id')
    && Capsule::table('op_rh_v2_turnos_audit_log')->where('id_personal', 70)->where('operacion', 'TEMPORARY_RANGE_CREATE')->count() === $rangeAuditCount,
    'ROL-06 MariaDB range replay confirms durable idempotency and exact SQL readback without duplicates');
$membershipFailureAt['70:1:2026-12-16'] = true;
$rangeMembershipBefore = Capsule::table('op_rh_v2_turnos_asignaciones')->count();
$rangeMembershipAuditBefore = Capsule::table('op_rh_v2_turnos_audit_log')->count();
$rangeMembership = $service->createTemporaryRange($actor, [
    'workplace_id' => 1, 'worker_id' => 70, 'start_date' => '2026-12-15', 'end_date' => '2026-12-17',
    'template_id' => '10', 'preserve_habitual_rests' => false, 'idempotency_key' => 'rol06-range-membership-fail-70',
]);
unset($membershipFailureAt['70:1:2026-12-16']);
$assert(($rangeMembership['error'] ?? '') === 'membership_unverified'
    && Capsule::table('op_rh_v2_turnos_asignaciones')->count() === $rangeMembershipBefore
    && Capsule::table('op_rh_v2_turnos_audit_log')->count() === $rangeMembershipAuditBefore,
    'ROL-06 rechecks canonical membership for every day and rolls back on a middle-date failure');
$crossFortnight = $service->createTemporaryRange($actor, [
    'workplace_id' => 1, 'worker_id' => 70, 'start_date' => '2026-12-15', 'end_date' => '2026-12-16',
    'template_id' => '12', 'preserve_habitual_rests' => false, 'idempotency_key' => 'rol06-range-cross-fortnight-70',
]);
$crossFortnightRead = (new App\Services\ChecadorWeeklyScheduleSqlReadService(
    static fn(?Usuario $readUser, int $place): bool => $readUser?->id === 77 && $place === 1
))->readWeek($actor, 1, '2026-12-14', [['worker_id' => 70]]);
$crossFortnightMatrix = ($crossFortnightRead['ok'] ?? false) ? ChecadorWeeklyScheduleService::matrix(
    [['worker_id' => 70]], $crossFortnightRead['data']['assignments_by_worker'], $crossFortnightRead['data']['templates_by_id'], '2026-12-14'
) : [];
$assert(($crossFortnight['ok'] ?? false) && array_column($crossFortnight['assignments'] ?? [], 'valido_desde') === ['2026-12-15', '2026-12-16']
    && (int) ($crossFortnightMatrix['workers'][0]['cells']['2026-12-15']['assignment']['id_plantilla'] ?? 0) === 12
    && (int) ($crossFortnightMatrix['workers'][0]['cells']['2026-12-17']['assignment']['id_plantilla'] ?? 0) === 10,
    'ROL-06 range crosses the December 15/16 payroll cut and restores the habitual role on December 17');
$restRange = $service->createTemporaryRange($actor, [
    'workplace_id' => 1, 'worker_id' => 70, 'start_date' => '2026-12-09', 'end_date' => '2026-12-10',
    'template_id' => '10', 'preserve_habitual_rests' => true, 'idempotency_key' => 'rol06-range-preserve-rest-70',
]);
$assert(($restRange['ok'] ?? false) && array_column($restRange['assignments'] ?? [], 'valido_desde') === ['2026-12-10'],
    'ROL-06 preserves the existing explicit Wednesday rest and applies the range only to Thursday');
$oneDayRest = $service->createTemporaryRange($actor, [
    'workplace_id' => 1, 'worker_id' => 70, 'start_date' => '2026-12-12', 'end_date' => '2026-12-12',
    'template_id' => 'REST', 'preserve_habitual_rests' => false, 'idempotency_key' => 'rol06-range-one-day-rest-70',
]);
$assert(($oneDayRest['ok'] ?? false) && count($oneDayRest['assignments'] ?? []) === 1
    && array_key_exists('id_plantilla', $oneDayRest['assignments'][0] ?? [])
    && $oneDayRest['assignments'][0]['id_plantilla'] === null,
    'ROL-06 one-day range supports an explicit temporary rest when habitual-rest preservation is off');
$yearRange = $service->createTemporaryRange($actor, [
    'workplace_id' => 1, 'worker_id' => 70, 'start_date' => '2026-12-30', 'end_date' => '2027-01-02',
    'template_id' => '10', 'preserve_habitual_rests' => false, 'idempotency_key' => 'rol06-range-year-boundary-70',
]);
$assert(($yearRange['ok'] ?? false) && array_column($yearRange['assignments'] ?? [], 'valido_desde')
    === ['2026-12-30', '2026-12-31', '2027-01-01', '2027-01-02'],
    'ROL-06 range crosses month and year boundaries in isolated MariaDB');
$maxDays = $service->createTemporaryRange($actor, [
    'workplace_id' => 1, 'worker_id' => 70, 'start_date' => '2027-02-01', 'end_date' => '2027-03-03',
    'template_id' => '10', 'preserve_habitual_rests' => false, 'idempotency_key' => 'rol06-range-31-days-70',
]);
$tooManyDays = $service->createTemporaryRange($actor, [
    'workplace_id' => 1, 'worker_id' => 68, 'start_date' => '2027-02-01', 'end_date' => '2027-03-04',
    'template_id' => '10', 'preserve_habitual_rests' => false, 'idempotency_key' => 'rol06-range-32-days-68',
]);
$assert(($maxDays['ok'] ?? false) && count($maxDays['assignments'] ?? []) === 31
    && ($tooManyDays['error'] ?? '') === 'range_limit_exceeded',
    'ROL-06 accepts a 31-day inclusive range and rejects 32 days before any database write');
Capsule::table('op_rh_v2_jornadas_programadas')->insert([
    'id_personal' => 68, 'id_estacion' => 1, 'fecha_jornada_local' => '2026-12-13',
]);
$adjacentJourneyRowsBefore = Capsule::table('op_rh_v2_turnos_asignaciones')->count();
$adjacentJourneyAuditsBefore = Capsule::table('op_rh_v2_turnos_audit_log')->count();
$adjacentJourneyRange = $service->createTemporaryRange($actor, [
    'workplace_id' => 1, 'worker_id' => 68, 'start_date' => '2026-12-14', 'end_date' => '2026-12-15',
    'template_id' => '10', 'preserve_habitual_rests' => false, 'idempotency_key' => 'rol06-range-adjacent-journey-68',
]);
$assert(($adjacentJourneyRange['error'] ?? '') === 'journey_already_materialized'
    && Capsule::table('op_rh_v2_turnos_asignaciones')->count() === $adjacentJourneyRowsBefore
    && Capsule::table('op_rh_v2_turnos_audit_log')->count() === $adjacentJourneyAuditsBefore,
    'ROL-06 adjacent materialized journey blocks the whole range before any assignment or audit write');
$beforeRangeTriggerRows = Capsule::table('op_rh_v2_turnos_asignaciones')->count();
$beforeRangeTriggerAudits = Capsule::table('op_rh_v2_turnos_audit_log')->count();
Capsule::unprepared("CREATE TRIGGER rol06_fail_last_range_row BEFORE INSERT ON op_rh_v2_turnos_asignaciones FOR EACH ROW BEGIN IF NEW.id_personal = 68 AND NEW.tipo_asignacion='TEMPORAL' AND NEW.valido_desde='2027-04-03' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='isolated ROL06 range failure'; END IF; END");
$rangeTriggerFailure = $service->createTemporaryRange($actor, [
    'workplace_id' => 1, 'worker_id' => 68, 'start_date' => '2027-04-01', 'end_date' => '2027-04-03',
    'template_id' => '10', 'preserve_habitual_rests' => false, 'idempotency_key' => 'rol06-range-rollback-68',
]);
Capsule::unprepared('DROP TRIGGER rol06_fail_last_range_row');
$assert(($rangeTriggerFailure['error'] ?? '') === 'database_write_failed'
    && Capsule::table('op_rh_v2_turnos_asignaciones')->count() === $beforeRangeTriggerRows
    && Capsule::table('op_rh_v2_turnos_audit_log')->count() === $beforeRangeTriggerAudits,
    'ROL-06 MariaDB error on the final range row rolls back all assignment and audit writes');

$firstInput = $inputFor(42, 'rol02-batch-worker42-0001');
$created = $service->createRotationBatch($actor, $firstInput);
$createdRows = $created['assignments'] ?? [];
$assert(($created['ok'] ?? false) === true && count($createdRows) === 28,
    'one worker rotation writes all 28 dates atomically to MariaDB and returns full readback');
$assert(count(array_filter($createdRows, static fn(array $row): bool => $row['id_plantilla'] === null && $row['motivo'] === 'ROL-02 prueba MariaDB')) === 4,
    'habitual rest days remain explicit REST assignments and all rows retain the audited reason');
$assert(Capsule::table('op_rh_v2_turnos_audit_log')->where('id_usuario_actor', 77)
    ->where('operacion', 'ROTATION_BATCH_CREATE')->count() === 28,
    'every assignment has one actor/locality/time audit event');
$assert(($created['post_horizon'][0]['date'] ?? '') === '2027-01-04'
    && ($created['post_horizon'][0]['status'] ?? '') === 'assigned',
    'the batch response retains the verified schedule that resumes immediately after its finite horizon');
$firstManifestAudit = Capsule::table('op_rh_v2_turnos_audit_log')->where('operacion', 'ROTATION_BATCH_CREATE')->orderBy('id')->first();
$auditDetails = json_decode((string) ($firstManifestAudit->detalle_json ?? ''), true);
$assert(is_array($auditDetails['rotation_batch']['assignments'] ?? null)
    && count($auditDetails['rotation_batch']['assignments']) === 28
    && isset($auditDetails['before'], $auditDetails['snapshot'], $auditDetails['reason']),
    'existing assignment audit stores a batch manifest and before/after facts without schema changes');
$countAfterFirst = Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 42)->count();
$replay = $service->createRotationBatch($actor, $firstInput);
$assert(($replay['ok'] ?? false) && ($replay['replayed'] ?? false) && count($replay['assignments'] ?? []) === 28
    && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 42)->count() === $countAfterFirst,
    'same confirmation replays the exact original batch after readback without duplicate assignments');
$differentPayload = $firstInput;
$differentPayload['reason'] = 'Contenido diferente';
$conflictingReplay = $service->createRotationBatch($actor, $differentPayload);
$assert(($conflictingReplay['error'] ?? '') === 'idempotency_conflict'
    && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 42)->count() === $countAfterFirst,
    'same idempotency token with a different payload is rejected');

$groupInput = $firstInput;
$groupInput['worker_ids'] = [43, 44];
$groupInput['sequence'] = [10];
$groupInput['reason'] = 'Grupo fijo';
$groupPlan = $previewFactory($actor, 1, $groupInput);
$groupInput['idempotency_key'] = 'rol02-batch-group-workers-001';
$groupInput['confirmation_fingerprint'] = $groupPlan['preview']['_confirmation_fingerprint'];
$group = $service->createRotationBatch($actor, $groupInput);
$assert(($group['ok'] ?? false) && count($group['assignments'] ?? []) === 56
    && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 43)->where('tipo_asignacion', 'TEMPORAL')->count() === 28
    && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 44)->where('tipo_asignacion', 'TEMPORAL')->count() === 28,
    'group rotation commits 56 rows in one transaction while fixed unselected personnel remains unchanged');
$assert(Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 99)->where('tipo_asignacion', 'TEMPORAL')->count() === 0,
    'personnel outside the selected group is preserved');

$twoTurnInput = $inputFor(52, 'rol02-batch-two-turn-worker-01');
$twoTurnInput['mode'] = 'EVERY_7_DAYS';
$twoTurnInput['sequence'] = [10, 11];
$twoTurnPlan = $previewFactory($actor, 1, $twoTurnInput);
$twoTurnInput['confirmation_fingerprint'] = $twoTurnPlan['preview']['_confirmation_fingerprint'];
$twoTurn = $service->createRotationBatch($actor, $twoTurnInput);
$twoTurnMondays = Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 52)->where('tipo_asignacion', 'TEMPORAL')
    ->whereIn('valido_desde', ['2026-12-07', '2026-12-14', '2026-12-21', '2026-12-28'])
    ->orderBy('valido_desde')->pluck('id_plantilla')->map(static fn($id): ?int => $id === null ? null : (int) $id)->all();
$assert(($twoTurn['ok'] ?? false) && $twoTurnMondays === [10, 11, 10, 11],
    'a single-worker weekly two-template rotation persists all cycles in order');

$threeTurnInput = $inputFor(53, 'rol02-batch-three-turn-worker-01');
$threeTurnInput['mode'] = 'EVERY_7_DAYS';
$threeTurnInput['sequence'] = [10, 11, 12];
$threeTurnPlan = $previewFactory($actor, 1, $threeTurnInput);
$threeTurnInput['confirmation_fingerprint'] = $threeTurnPlan['preview']['_confirmation_fingerprint'];
$threeTurn = $service->createRotationBatch($actor, $threeTurnInput);
$threeTurnMondays = Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 53)->where('tipo_asignacion', 'TEMPORAL')
    ->whereIn('valido_desde', ['2026-12-07', '2026-12-14', '2026-12-21', '2026-12-28'])
    ->orderBy('valido_desde')->pluck('id_plantilla')->map(static fn($id): ?int => $id === null ? null : (int) $id)->all();
$assert(($threeTurn['ok'] ?? false) && $threeTurnMondays === [10, 11, 12, 10],
    'a single-worker weekly three-template rotation persists all cycles in order');

$autolavadoInput = $inputFor(55, 'rol02-batch-autolavado-0001', 'Autolavado autorizado');
$autolavado = $service->createRotationBatch($actor, $autolavadoInput);
$assert(($autolavado['ok'] ?? false) && count($autolavado['assignments'] ?? []) === 28
    && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 55)->where('id_estacion', 9)
        ->where('tipo_asignacion', 'TEMPORAL')->count() === 28,
    'Autolavado uses its own station-local template scope and persists independently');
$forbiddenActor = new Usuario();
$forbiddenActor->id = 13;
$forbidden = $service->createRotationBatch($forbiddenActor, $inputFor(46, 'rol02-direction-deny-00001'));
$assert(($forbidden['error'] ?? '') === 'permission_denied'
    && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 46)->where('tipo_asignacion', 'TEMPORAL')->count() === 0,
    'Direction is denied by the existing M03 edit authorization; no new permission is granted');

$lastDate = '2027-01-03';
$beforeAssignmentCount = Capsule::table('op_rh_v2_turnos_asignaciones')->count();
$beforeAuditCount = Capsule::table('op_rh_v2_turnos_audit_log')->count();
Capsule::unprepared("CREATE TRIGGER rol02_fail_last_assignment BEFORE INSERT ON op_rh_v2_turnos_asignaciones FOR EACH ROW BEGIN IF NEW.valido_desde = '{$lastDate}' AND NEW.tipo_asignacion='TEMPORAL' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='isolated last row failure'; END IF; END");
$lastFailure = $service->createRotationBatch($actor, $inputFor(45, 'rol02-fail-last-row-00001'));
Capsule::unprepared('DROP TRIGGER rol02_fail_last_assignment');
$assert(($lastFailure['ok'] ?? true) === false
    && Capsule::table('op_rh_v2_turnos_asignaciones')->count() === $beforeAssignmentCount
    && Capsule::table('op_rh_v2_turnos_audit_log')->count() === $beforeAuditCount,
    'failure on the last assignment rolls back every row and audit event');

Capsule::unprepared("CREATE TRIGGER rol02_fail_last_audit BEFORE INSERT ON op_rh_v2_turnos_audit_log FOR EACH ROW BEGIN IF NEW.valido_desde = '{$lastDate}' AND NEW.operacion='ROTATION_BATCH_CREATE' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='isolated last audit failure'; END IF; END");
$lastAuditFailure = $service->createRotationBatch($actor, $inputFor(47, 'rol02-fail-last-audit-0001'));
Capsule::unprepared('DROP TRIGGER rol02_fail_last_audit');
$assert(($lastAuditFailure['ok'] ?? true) === false
    && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 47)->where('tipo_asignacion', 'TEMPORAL')->count() === 0
    && Capsule::table('op_rh_v2_turnos_audit_log')->where('id_usuario_actor', 77)->where('operacion', 'ROTATION_BATCH_CREATE')
        ->where('id_personal', 47)->count() === 0,
    'failure on the final audit event rolls back all new assignments and audits');

$staleInput = $inputFor(46, 'rol02-stale-preview-000001');
Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 46)->where('tipo_asignacion', 'HABITUAL')
    ->where('dia_semana', 'LUNES')->update(['id_plantilla' => 11]);
$stale = $service->createRotationBatch($actor, $staleInput);
$assert(($stale['error'] ?? '') === 'preview_stale'
    && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 46)->where('tipo_asignacion', 'TEMPORAL')->count() === 0,
    'a schedule change after preview invalidates confirmation and writes no batch');

Capsule::table('op_rh_v2_jornadas_programadas')->insert([
    'id_personal' => 48, 'id_estacion' => 1, 'fecha_jornada_local' => '2026-12-07',
]);
$materialized = $service->createRotationBatch($actor, $inputFor(48, 'rol02-materialized-00001'));
$assert(($materialized['error'] ?? '') === 'journey_already_materialized'
    && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 48)->where('tipo_asignacion', 'TEMPORAL')->count() === 0,
    'materialized journeys are locked and prevent schedule mutation');

Capsule::table('op_rh_v2_worker_workplace_coverage_versions')->insert([
    'coverage_uuid' => 'coverage-rol02-49', 'id_personal' => 49, 'status' => 'REQUESTED',
    'fecha_desde_local' => '2026-12-20', 'fecha_hasta_local_exclusiva' => '2026-12-24',
]);
$coverage = $service->createRotationBatch($actor, $inputFor(49, 'rol02-coverage-conflict-01'));
$assert(($coverage['error'] ?? '') === 'coverage_overlap_conflict'
    && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 49)->where('tipo_asignacion', 'TEMPORAL')->count() === 0,
    'pending workplace coverage overlaps are preserved and block the batch');

Capsule::table('op_rh_v2_turnos_asignaciones')->insert([
    'id_personal' => 51, 'id_estacion' => 1, 'id_plantilla' => 11, 'tipo_asignacion' => 'TEMPORAL',
    'dia_semana' => 'DOMINGO', 'valido_desde' => '2026-12-20', 'valido_hasta' => '2026-12-21',
    'es_activo' => 1, 'creado_at' => '2026-12-01 00:00:00', 'registrado_at_utc' => '2026-12-01 00:00:00',
    'creado_por_usuario_id' => 77, 'actualizado_por_usuario_id' => null, 'motivo' => 'Excepción temporal vigente',
    'id_cobertura_version' => null,
]);
$temporalException = $service->createRotationBatch($actor, $inputFor(51, 'rol02-temporal-exception-0001'));
$assert(($temporalException['error'] ?? '') === 'assignment_conflict'
    && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 51)->where('tipo_asignacion', 'TEMPORAL')->count() === 1,
    'an existing temporary M03 exception is preserved and blocks the overlapping batch');

$membershipAllowed[50 . ':1'] = false;
$unverifiedInput = $inputFor(50, 'rol02-membership-unverified-01');
$unverified = $service->createRotationBatch($actor, $unverifiedInput);
$assert(($unverified['error'] ?? '') === 'membership_unverified'
    && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 50)->where('tipo_asignacion', 'TEMPORAL')->count() === 0,
    'a membership change after preview is rechecked inside the transaction');

$capsule->addConnection($connectionConfig, 'rol02_lock_holder');
$lockHolder = Capsule::connection('rol02_lock_holder');
$lockAcquired = (int) ($lockHolder->selectOne('SELECT GET_LOCK(?, 0) AS acquired', ['checador_m03_assignment_writer'])->acquired ?? 0) === 1;
$busy = $service->createRotationBatch($actor, $inputFor(50, 'rol02-lock-contention-0001'));
$lockHolder->selectOne('SELECT RELEASE_LOCK(?) AS released', ['checador_m03_assignment_writer']);
$assert($lockAcquired && ($busy['error'] ?? '') === 'concurrent_write_busy'
    && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 50)->where('tipo_asignacion', 'TEMPORAL')->count() === 0,
    'MariaDB advisory lock rejects a concurrent writer before any batch mutation');

// ROL-04-FIX-01: habitual role creation/update runs through the real SQL writer
// against this disposable MariaDB, with no institutional database involved.
foreach ([60, 62] as $roleWorkerId) {
    Capsule::table('op_rh_personal')->insert([
        'id' => $roleWorkerId, 'estado' => 1, 'id_estacion' => 1,
        'nombre_completo' => 'Rol de prueba ' . $roleWorkerId, 'no_colaborador' => 'R' . $roleWorkerId,
    ]);
    Capsule::table('op_rh_personal_localidad_version')->insert([
        'worker_id' => $roleWorkerId, 'workplace_id' => 1, 'valid_from_utc' => '2020-01-01 00:00:00',
        'valid_to_utc' => null, 'recorded_at_utc' => '2020-01-01 00:00:00', 'recorded_by' => 77,
        'reason' => 'Fixture aislado ROL-04', 'supersedes_id' => null,
    ]);
    $membershipAllowed[$roleWorkerId . ':1'] = true;
}
$habitualWrite = new ChecadorWeeklyScheduleSqlWriteService($authorize, $membership, null, $clock);
$roleWeekdays = ['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO', 'DOMINGO'];
$morningSchedule = array_fill_keys($roleWeekdays, '10');
$morningSchedule['MIERCOLES'] = 'REST';
$emptyExpected = array_fill_keys($roleWeekdays, 0);
$initialRoleWorkers = [];
foreach ([60, 62] as $roleWorkerId) {
    $initialRoleWorkers[] = [
        'worker_id' => $roleWorkerId, 'effective_start_date' => '2026-12-10',
        'schedule' => $morningSchedule, 'expected_assignment_ids' => $emptyExpected,
    ];
}
$initialRoleInput = [
    'workplace_id' => 1, 'period_start' => '2026-12-10', 'period_end' => '2026-12-16',
    'mode' => 'initial', 'workers' => $initialRoleWorkers, 'idempotency_key' => 'rol04-initial-role-60-62-0001',
];
$initialRoles = $habitualWrite->saveHabitualRoleBatch($actor, $initialRoleInput);
$initialIdsByWorker = [];
foreach ($initialRoles['assignments'] ?? [] as $row) $initialIdsByWorker[(int) $row['id_personal']][(string) $row['dia_semana']] = (int) $row['id'];
$assert(($initialRoles['ok'] ?? false) === true && count($initialRoles['assignments'] ?? []) === 14
    && Capsule::table('op_rh_v2_turnos_asignaciones')->whereIn('id_personal', [60, 62])->where('tipo_asignacion', 'HABITUAL')->count() === 14
    && Capsule::table('op_rh_v2_turnos_audit_log')->whereIn('id_personal', [60, 62])->where('tipo_asignacion', 'HABITUAL')->count() === 14,
    'initial weekly role creates 14 recurring day assignments for two workers in one persisted MariaDB batch with audit rows');
$initialReplay = $habitualWrite->saveHabitualRoleBatch($actor, $initialRoleInput);
$assert(($initialReplay['ok'] ?? false) === true && ($initialReplay['replayed'] ?? false) === true
    && count($initialReplay['assignments'] ?? []) === 14
    && Capsule::table('op_rh_v2_turnos_asignaciones')->whereIn('id_personal', [60, 62])->where('tipo_asignacion', 'HABITUAL')->count() === 14,
    'habitual role batch idempotency reads back the saved rows without duplicates');

$vespertinoSchedule = array_fill_keys($roleWeekdays, '11');
$vespertinoSchedule['MIERCOLES'] = 'REST';
$updatedWorkers = [
    ['worker_id' => 60, 'effective_start_date' => '2026-12-17', 'schedule' => $vespertinoSchedule,
        'expected_assignment_ids' => $initialIdsByWorker[60]],
    ['worker_id' => 62, 'effective_start_date' => '2026-12-17', 'schedule' => $morningSchedule,
        'expected_assignment_ids' => $initialIdsByWorker[62]],
];
$updateRole = $habitualWrite->saveHabitualRoleBatch($actor, [
    'workplace_id' => 1, 'period_start' => '2026-12-17', 'period_end' => '2026-12-23',
    'mode' => 'update', 'workers' => $updatedWorkers, 'idempotency_key' => 'rol04-next-role-60-62-0001',
    'reason' => 'Configuración remota aprobada para personal fixture',
]);
$updateRoleAudit = Capsule::table('op_rh_v2_turnos_audit_log')->where('id_personal', 60)
    ->where('valido_desde', '2026-12-17')->where('operacion', 'REPLACE')->orderByDesc('id')->first(['detalle_json']);
$updateRoleAuditDetails = is_object($updateRoleAudit) ? json_decode((string) $updateRoleAudit->detalle_json, true) : null;
$changedReasonRetry = $habitualWrite->saveHabitualRoleBatch($actor, [
    'workplace_id' => 1, 'period_start' => '2026-12-17', 'period_end' => '2026-12-23',
    'mode' => 'update', 'workers' => $updatedWorkers, 'idempotency_key' => 'rol04-next-role-60-62-0001',
    'reason' => 'Motivo distinto debe entrar en la huella',
]);
$assert(($updateRole['ok'] ?? false) === true
    && ($updateRole['assignments'][0]['motivo'] ?? '') === 'Configuración remota aprobada para personal fixture',
    'habitual role batch persists the shared reason on M03 assignments');
$assert(($updateRoleAuditDetails['snapshot']['motivo'] ?? '') === 'Configuración remota aprobada para personal fixture',
    'habitual role batch preserves the shared reason in the M03 audit snapshot');
$assert(($changedReasonRetry['error'] ?? '') === 'idempotency_conflict',
    'habitual role idempotency fingerprint changes when the shared reason changes');
$currentIdsByWorker60 = $initialIdsByWorker[60];
foreach ($updateRole['assignments'] ?? [] as $row) {
    if ((int) ($row['id_personal'] ?? 0) === 60) $currentIdsByWorker60[(string) $row['dia_semana']] = (int) $row['id'];
}
$assert(($updateRole['ok'] ?? false) === true && count($updateRole['assignments'] ?? []) === 6
    && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 60)->where('tipo_asignacion', 'HABITUAL')->count() === 13
    && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 62)->where('tipo_asignacion', 'HABITUAL')->count() === 7,
    'one worker can update the next habitual role while an unchanged worker keeps the original rows without duplication');
$oldRoleHistory = Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 60)
    ->where('tipo_asignacion', 'HABITUAL')->where('id_plantilla', 10)->where('es_activo', 0)
    ->whereNotNull('valido_hasta')->count();
$assert($oldRoleHistory === 6, 'the previous morning role remains as closed historical rows after the new vespertino role takes effect');

$roleReader = new App\Services\ChecadorWeeklyScheduleSqlReadService(static fn(?Usuario $readUser, int $place): bool => $readUser?->id === 77 && $place === 1);
$beforeWeek = $roleReader->readWeek($actor, 1, '2026-12-14', [['worker_id' => 60], ['worker_id' => 62]]);
$beforeMatrix = ($beforeWeek['ok'] ?? false) ? ChecadorWeeklyScheduleService::matrix(
    [['worker_id' => 60], ['worker_id' => 62]], $beforeWeek['data']['assignments_by_worker'],
    $beforeWeek['data']['templates_by_id'], '2026-12-14'
) : [];
$afterWeek = $roleReader->readWeek($actor, 1, '2026-12-21', [['worker_id' => 60], ['worker_id' => 62]]);
$afterMatrix = ($afterWeek['ok'] ?? false) ? ChecadorWeeklyScheduleService::matrix(
    [['worker_id' => 60], ['worker_id' => 62]], $afterWeek['data']['assignments_by_worker'],
    $afterWeek['data']['templates_by_id'], '2026-12-21'
) : [];
$baselineCells = $beforeMatrix['habitual_workers'][0]['cells'] ?? [];
$updatedCells = $afterMatrix['habitual_workers'][0]['cells'] ?? [];
$afterUpdateValues = array_map(static fn(string $date): ?int => isset($updatedCells[$date]['assignment']['id_plantilla'])
    ? (int) $updatedCells[$date]['assignment']['id_plantilla'] : null,
    ['2026-12-21', '2026-12-22', '2026-12-23', '2026-12-24', '2026-12-25', '2026-12-26', '2026-12-27']);
$assert(($beforeWeek['ok'] ?? false) === true && ($afterWeek['ok'] ?? false) === true
    && (int) ($baselineCells['2026-12-14']['assignment']['id_plantilla'] ?? 0) === 10
    && ($baselineCells['2026-12-16']['status'] ?? '') === 'rest'
    && $afterUpdateValues === [11, 11, null, 11, 11, 11, 11],
    'MariaDB readback proves the first role persists, the Wednesday rest remains explicit, and the new role continues after its period');

Capsule::table('op_rh_personal')->insert([
    'id' => 64, 'estado' => 1, 'id_estacion' => 1, 'nombre_completo' => 'Rol quincenal de prueba', 'no_colaborador' => 'R64',
]);
Capsule::table('op_rh_personal_localidad_version')->insert([
    'worker_id' => 64, 'workplace_id' => 1, 'valid_from_utc' => '2020-01-01 00:00:00',
    'valid_to_utc' => null, 'recorded_at_utc' => '2020-01-01 00:00:00', 'recorded_by' => 77,
    'reason' => 'Fixture aislado rol quincenal ROL-04', 'supersedes_id' => null,
]);
$membershipAllowed['64:1'] = true;
$fortnightRole = $habitualWrite->saveHabitualRoleBatch($actor, [
    'workplace_id' => 1, 'period_start' => '2026-12-16', 'period_end' => '2026-12-31', 'mode' => 'initial',
    'workers' => [['worker_id' => 64, 'effective_start_date' => '2026-12-17',
        'schedule' => $morningSchedule, 'expected_assignment_ids' => $emptyExpected]],
    'idempotency_key' => 'rol04-fortnight-role-64-0001',
]);
$fortnightRead = $roleReader->readWeek($actor, 1, '2026-12-28', [['worker_id' => 64]]);
$fortnightCells = ($fortnightRead['ok'] ?? false) ? ChecadorWeeklyScheduleService::matrix(
    [['worker_id' => 64]], $fortnightRead['data']['assignments_by_worker'],
    $fortnightRead['data']['templates_by_id'], '2026-12-28'
)['habitual_workers'][0]['cells'] ?? [] : [];
$assert(($fortnightRole['ok'] ?? false) === true && count($fortnightRole['assignments'] ?? []) === 7
    && ($fortnightRead['ok'] ?? false) === true && (int) ($fortnightCells['2026-12-28']['assignment']['id_plantilla'] ?? 0) === 10,
    'an initial fortnight role is persisted in one MariaDB batch and readback proves it continues beyond the selected fortnight');

$temporaryDate = '2026-12-25';
$temporary = $habitualWrite->create($actor, [
    'workplace_id' => 1, 'worker_id' => 60, 'week_start' => '2026-12-21', 'target_date' => $temporaryDate,
    'effective_start_date' => '', 'tipo_asignacion' => 'TEMPORAL', 'template_id' => '12', 'motivo' => 'Excepción de prueba',
    'idempotency_key' => 'rol04-temporary-exception-60-0001',
]);
$temporaryRead = $roleReader->readWeek($actor, 1, '2026-12-21', [['worker_id' => 60]]);
$temporaryMatrix = ($temporaryRead['ok'] ?? false) ? ChecadorWeeklyScheduleService::matrix(
    [['worker_id' => 60]], $temporaryRead['data']['assignments_by_worker'], $temporaryRead['data']['templates_by_id'], '2026-12-21'
) : [];
$temporaryCells = $temporaryMatrix['workers'][0]['cells'] ?? [];
$assert(($temporary['ok'] ?? false) === true && (int) ($temporaryCells[$temporaryDate]['assignment']['id_plantilla'] ?? 0) === 12
    && (int) ($temporaryCells['2026-12-26']['assignment']['id_plantilla'] ?? 0) === 11,
    'a one-day temporary exception overrides the habitual role and expires back to the latest baseline');

$membershipAllowed['55:9'] = true;
Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 55)->where('id_estacion', 9)
    ->where('tipo_asignacion', 'HABITUAL')->delete();
$autolavadoInitial = $habitualWrite->saveHabitualRoleBatch($actor, [
    'workplace_id' => 9, 'period_start' => '2026-12-10', 'period_end' => '2026-12-16', 'mode' => 'initial',
    'workers' => [['worker_id' => 55, 'effective_start_date' => '2026-12-10',
        'schedule' => array_fill_keys($roleWeekdays, '90'), 'expected_assignment_ids' => $emptyExpected]],
    'idempotency_key' => 'rol04-autolavado-role-55-0001',
]);
$autolavadoDenied = (new ChecadorWeeklyScheduleSqlWriteService(
    static fn(Usuario $user, int $place): bool => (int) $user->id === 77 && $place === 1,
    $membership, null, $clock
))->saveHabitualRoleBatch($actor, [
    'workplace_id' => 9, 'period_start' => '2026-12-10', 'period_end' => '2026-12-16', 'mode' => 'update',
    'workers' => [['worker_id' => 55, 'effective_start_date' => '2026-12-10',
        'schedule' => array_fill_keys($roleWeekdays, '90'), 'expected_assignment_ids' => $emptyExpected]],
    'idempotency_key' => 'rol04-autolavado-denied-55-0001',
]);
$assert(($autolavadoInitial['ok'] ?? false) === true && count($autolavadoInitial['assignments'] ?? []) === 7
    && ($autolavadoDenied['error'] ?? '') === 'permission_denied',
    'authorized Autolavado can persist its station-scoped template while a denied locality write is rejected');

Capsule::table('op_rh_personal')->insert([
    'id' => 61, 'estado' => 1, 'id_estacion' => 1, 'nombre_completo' => 'Nuevo colaborador de prueba', 'no_colaborador' => 'R61',
]);
Capsule::table('op_rh_personal_localidad_version')->insert([
    'worker_id' => 61, 'workplace_id' => 1, 'valid_from_utc' => '2026-12-13 06:00:00', 'valid_to_utc' => null,
    'recorded_at_utc' => '2026-12-01 00:00:00', 'recorded_by' => 77, 'reason' => 'Alta de prueba a mitad del periodo', 'supersedes_id' => null,
]);
$newHireWriter = new ChecadorWeeklyScheduleSqlWriteService($authorize, null, null, $clock);
$newHire = $newHireWriter->saveHabitualRoleBatch($actor, [
    'workplace_id' => 1, 'period_start' => '2026-12-10', 'period_end' => '2026-12-23', 'mode' => 'initial',
    'workers' => [['worker_id' => 61, 'effective_start_date' => '2026-12-13',
        'schedule' => $morningSchedule, 'expected_assignment_ids' => $emptyExpected]],
    'idempotency_key' => 'rol04-new-hire-mid-period-61-0001',
]);
$newHireRows = Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 61)->where('tipo_asignacion', 'HABITUAL')->orderBy('valido_desde')->get();
$assert(($newHire['ok'] ?? false) === true && count($newHireRows) === 7
    && (string) $newHireRows[0]->valido_desde === '2026-12-13'
    && (string) $newHireRows[6]->valido_desde === '2026-12-19',
    'a new worker with a canonical mid-period membership receives a habitual role starting at the authorized join date');

$activeBeforeRollback = Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 60)
    ->where('tipo_asignacion', 'HABITUAL')->where('es_activo', 1)->orderBy('id')->pluck('id')->all();
Capsule::statement("CREATE TRIGGER rol04_fail_batch_audit BEFORE INSERT ON op_rh_v2_turnos_audit_log FOR EACH ROW BEGIN IF NEW.id_personal = 60 AND NEW.operacion = 'REPLACE' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ROL04 rollback fixture'; END IF; END");
$rollbackRole = $habitualWrite->saveHabitualRoleBatch($actor, [
    'workplace_id' => 1, 'period_start' => '2026-12-31', 'period_end' => '2027-01-06', 'mode' => 'update',
    'workers' => [['worker_id' => 60, 'effective_start_date' => '2026-12-31',
        'schedule' => $morningSchedule, 'expected_assignment_ids' => $currentIdsByWorker60]],
    'idempotency_key' => 'rol04-rollback-role-60-0001',
]);
Capsule::statement('DROP TRIGGER rol04_fail_batch_audit');
$activeAfterRollback = Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 60)
    ->where('tipo_asignacion', 'HABITUAL')->where('es_activo', 1)->orderBy('id')->pluck('id')->all();
$assert(($rollbackRole['error'] ?? '') === 'database_write_failed' && $activeAfterRollback === $activeBeforeRollback,
    'MariaDB audit failure rolls back every habitual role change in the batch');

$materializedStart = ['workplace_id' => 1, 'period_start' => '2026-12-31', 'period_end' => '2027-01-06', 'mode' => 'update',
    'workers' => [['worker_id' => 60, 'effective_start_date' => '2026-12-31', 'schedule' => $morningSchedule,
        'expected_assignment_ids' => $currentIdsByWorker60]], 'idempotency_key' => 'rol04-materialized-role-60-0001'];
Capsule::table('op_rh_v2_jornadas_programadas')->insert([
    'id_personal' => 60, 'id_estacion' => 1, 'fecha_jornada_local' => '2027-01-04',
]);
$materializedRole = $habitualWrite->saveHabitualRoleBatch($actor, $materializedStart);
$assert(($materializedRole['error'] ?? '') === 'journey_already_materialized',
    'a future materialized Monday blocks a recurring Monday role change without modifying schedule history');

$realStartDate = (new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City')))
    ->modify('+1 day')->format('Y-m-d');
$realInput = [
    'workplace_id' => 1, 'start_date' => $realStartDate, 'mode' => 'FIXED', 'horizon' => 'FOUR_WEEKS',
    'worker_ids' => [56], 'sequence' => [10], 'group_offset' => 0, 'worker_offsets' => [],
    'reason' => 'ROL-02 vista previa y confirmación reales',
];
$realPreviewService = new ChecadorScheduleRotationPreviewService();
$realPreview = $realPreviewService->preview($actor, 1, $realInput);
$assert(($realPreview['ok'] ?? false) === true
    && ($realPreview['preview']['can_confirm'] ?? false) === true
    && count($realPreview['preview']['entries'] ?? []) === 28,
    'canonical ROL-02 preview service builds a confirmable 28-date proposal from isolated MariaDB M03, roster and membership reads');
if (($realPreview['ok'] ?? false) === true && ($realPreview['preview']['can_confirm'] ?? false) === true) {
    $realInput['idempotency_key'] = 'rol02-real-preview-worker56-0001';
    $realInput['confirmation_fingerprint'] = (string) ($realPreview['preview']['_confirmation_fingerprint'] ?? '');
    $realWriter = new ChecadorWeeklyScheduleSqlWriteService();
    $realConfirmation = $realWriter->createRotationBatch($actor, $realInput);
    if (($realConfirmation['ok'] ?? false) !== true) {
        fwrite(STDERR, 'REAL_PREVIEW_CONFIRMATION_ERROR=' . (string) ($realConfirmation['error'] ?? 'unknown')
            . ' STATUS=' . (int) ($realConfirmation['status'] ?? 0) . PHP_EOL);
    }
    $assert(($realConfirmation['ok'] ?? false) === true
        && count($realConfirmation['assignments'] ?? []) === 28
        && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 56)
            ->where('tipo_asignacion', 'TEMPORAL')->count() === 28
        && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 56)
            ->where('tipo_asignacion', 'TEMPORAL')->whereNull('id_plantilla')->count() === 4
        && Capsule::table('op_rh_v2_turnos_audit_log')->where('id_usuario_actor', 77)
            ->where('operacion', 'ROTATION_BATCH_CREATE')->where('id_personal', 56)->count() === 28,
        'canonical preview fingerprint is revalidated and confirmed atomically with full SQL readback and audit history');
} else {
    $assert(false, 'canonical preview fingerprint confirmation runs only after a real confirmable preview');
}

echo "CHECADOR_ROL02_MARIADB_ISOLATED ({$passes} PASS)\n";
