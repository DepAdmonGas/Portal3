<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Auth;
use App\Core\Session;
use App\Models\Usuario;
use App\Services\ChecadorAccessService;
use App\Services\ChecadorAdministrativeIncidenceSqlService;
use App\Services\ChecadorAdministrativeIncidenceWriterGate;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $label) use (&$passes, &$fails): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $label . "\n";
    $condition ? $passes++ : $fails++;
};

$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'default');
$capsule->setAsGlobal();
$capsule->bootEloquent();
$schema = Capsule::schema('default');

$schema->create('op_rh_localidades', static function (Blueprint $table): void {
    $table->increments('id');
    $table->string('localidad');
    $table->integer('numlista')->nullable();
});
$schema->create('op_rh_puestos', static function (Blueprint $table): void {
    $table->integer('id')->primary();
    $table->string('puesto');
});
$schema->create('tb_usuarios', static function (Blueprint $table): void {
    $table->integer('id')->primary();
    $table->string('nombre')->nullable();
    $table->string('usuario')->nullable();
    $table->integer('id_puesto')->nullable();
});
$schema->create('op_rh_v2_attendance_policy_versions', static function (Blueprint $table): void {
    $table->increments('id');
    $table->integer('workplace_id');
    $table->unsignedInteger('policy_version');
    $table->text('incidence_authorization_rules_json')->nullable();
});
$schema->create('op_rh_personal', static function (Blueprint $table): void {
    $table->increments('id');
    $table->string('nombre_completo');
    $table->string('no_colaborador')->nullable();
    $table->integer('estado')->default(1);
});
$schema->create('op_rh_v2_incidencias_maestro', static function (Blueprint $table): void {
    $table->bigIncrements('id');
    $table->string('uuid_incidencia', 64)->unique();
    $table->integer('id_personal');
    $table->integer('id_estacion')->nullable();
    $table->integer('id_localidad')->nullable();
    $table->string('tipo_incidencia', 32);
    $table->string('alcance_incidencia', 32)->default('WORKER');
    $table->date('fecha_inicio_local');
    $table->date('fecha_fin_local');
    $table->string('estado_actual', 32);
    $table->unsignedInteger('revision_actual')->default(1);
    $table->dateTime('creado_at_utc');
    $table->dateTime('actualizado_at_utc');
});
$schema->create('op_rh_v2_incidencias_revisiones', static function (Blueprint $table): void {
    $table->bigIncrements('id');
    $table->unsignedBigInteger('id_incidencia_maestro');
    $table->unsignedInteger('revision_numero');
    $table->string('estado_revision', 32);
    $table->text('motivo')->nullable();
    $table->string('folio_evidencia', 100)->nullable();
    $table->integer('creado_por_usuario_id')->nullable();
    $table->integer('aprobado_por_usuario_id')->nullable();
    $table->unsignedBigInteger('id_politica_m11')->nullable();
    $table->dateTime('creado_at_utc');
    $table->unique(['id_incidencia_maestro', 'revision_numero']);
});
$schema->create('op_rh_v2_incidencias_aplicaciones', static function (Blueprint $table): void {
    $table->bigIncrements('id');
    $table->unsignedBigInteger('id_incidencia_revision');
    $table->string('estado_aplicacion', 32);
    $table->dateTime('aplicado_at_utc')->nullable();
});

$capsule->table('op_rh_localidades')->insert([
    ['id' => 1, 'localidad' => 'Interlomas', 'numlista' => 1],
    ['id' => 9, 'localidad' => 'Autolavado', 'numlista' => 9],
]);
$capsule->table('op_rh_puestos')->insert([
    ['id' => 6, 'puesto' => 'Encargado de estación'],
    ['id' => 13, 'puesto' => 'Dirección de Operaciones'],
]);
$capsule->table('tb_usuarios')->insert([
    ['id' => 101, 'nombre' => 'María López Hernández', 'usuario' => 'mlopez', 'id_puesto' => 6],
    ['id' => 202, 'nombre' => 'Carlos Méndez Ruiz', 'usuario' => 'cmendez', 'id_puesto' => 13],
    ['id' => 303, 'nombre' => '', 'usuario' => 'jsanchez', 'id_puesto' => 6],
]);
$capsule->table('op_rh_personal')->insert([
    ['id' => 501, 'nombre_completo' => 'Juan Pérez García', 'no_colaborador' => '1042', 'estado' => 1],
    ['id' => 502, 'nombre_completo' => 'Ana Torres Gómez', 'no_colaborador' => '0', 'estado' => 1],
    ['id' => 503, 'nombre_completo' => 'Luis Ramírez Díaz', 'no_colaborador' => null, 'estado' => 1],
]);

$policyRules = [
    'VACATION' => true,
    'PERMISSION' => true,
    'DISABILITY' => true,
    'AUTHORIZED_LATENESS' => false,
    'AUTHORIZED_EARLY_DEPARTURE' => false,
    'OFFICIAL_MISSION' => true,
];
$capsule->table('op_rh_v2_attendance_policy_versions')->insert([
    [
        'id' => 10,
        'workplace_id' => 1,
        'policy_version' => 1,
        'incidence_authorization_rules_json' => json_encode($policyRules, JSON_THROW_ON_ERROR),
    ],
    [
        'id' => 11,
        'workplace_id' => 9,
        'policy_version' => 1,
        'incidence_authorization_rules_json' => json_encode($policyRules, JSON_THROW_ON_ERROR),
    ],
]);

$bindUser = static function (int $id, int $positionId, int $stationId = 1): Usuario {
    $_SESSION = ['usuario' => ['id' => $id]];
    Auth::forget();
    $user = new Usuario();
    $user->id = $id;
    $user->id_puesto = $positionId;
    $user->id_gas = $stationId;
    $user->nombre = 'Usuario ' . $id;
    return $user;
};

$makeService = static function (string $timezone = 'America/Mexico_City') use ($policyRules): ChecadorAdministrativeIncidenceSqlService {
    return new ChecadorAdministrativeIncidenceSqlService(
        authorizeRead: static fn(Usuario $actor, int $workplaceId): bool => in_array((int) $actor->id_puesto, [6, 13], true) && in_array($workplaceId, [1, 9], true),
        authorizeCreate: static fn(Usuario $actor, int $workplaceId): bool => (int) $actor->id_puesto === 6 && in_array($workplaceId, [1, 9], true),
        workerCoversPeriod: static fn(): bool => true,
        readPolicy: static fn(int $workplaceId, string $date): array => [
            'ok' => true,
            'data' => [
                'timezone_id' => $timezone,
                'status' => 'VERSIONED',
                'policy' => [
                    'id' => $workplaceId === 9 ? 11 : 10,
                    'incidence_deadline_days' => 5,
                    'incidence_authorization_rules' => $policyRules,
                ],
            ],
        ],
        schemaPreflight: static fn(): bool => true,
        clock: static fn(): DateTimeImmutable => new DateTimeImmutable('2026-12-08 21:36:00', new DateTimeZone('UTC')),
        authorizeRevision: static fn(Usuario $actor, int $workplaceId): bool => (int) $actor->id_puesto === 6 && in_array($workplaceId, [1, 9], true),
        authorizeLifecycle: static fn(Usuario $actor, int $workplaceId, string $action): bool => match ($action) {
            'resolve' => (int) $actor->id_puesto === 6 && in_array($workplaceId, [1, 9], true),
            'authorize', 'reject', 'revoke' => (int) $actor->id_puesto === 13 && in_array($workplaceId, [1, 9], true),
            default => false,
        },
        writerGate: static fn(): bool => true
    );
};

// 1. IANA timezone conversion (never hardcoded -6 hours)
$mxWinter = ChecadorAdministrativeIncidenceSqlService::formatUtcToLocalDisplay('2026-12-08 21:36:00', 'America/Mexico_City');
$tjWinter = ChecadorAdministrativeIncidenceSqlService::formatUtcToLocalDisplay('2026-12-08 21:36:00', 'America/Tijuana');
$tjSummer = ChecadorAdministrativeIncidenceSqlService::formatUtcToLocalDisplay('2026-07-08 21:36:00', 'America/Tijuana');
$assert($mxWinter === '08/12/2026 · 15:36', 'UTC converts to America/Mexico_City local time (-06:00)');
$assert($tjWinter === '08/12/2026 · 13:36', 'UTC converts to America/Tijuana winter standard time (-08:00, not hardcoded -6)');
$assert($tjSummer === '08/07/2026 · 14:36', 'UTC converts to America/Tijuana summer DST (-07:00 via IANA zone)');
$assert(ChecadorAdministrativeIncidenceSqlService::formatUtcToLocalDisplay('2026-12-08 21:36:00', 'Invalid/Zone') === null, 'Invalid timezone fails closed to null');

// 2. Spanish date & period formatting + employee number sanitization
$assert(ChecadorAdministrativeIncidenceSqlService::formatCivilDateEsMx('2026-12-08') === '8 de diciembre de 2026', 'Single civil date formats in natural Mexican Spanish');
$assert(ChecadorAdministrativeIncidenceSqlService::formatPeriodEsMx('2026-12-08', '2026-12-08') === '8 de diciembre de 2026', 'Single-day period formats cleanly');
$assert(ChecadorAdministrativeIncidenceSqlService::formatPeriodEsMx('2026-12-08', '2026-12-10') === '8 al 10 de diciembre de 2026', 'Same-month period formats cleanly');
$assert(ChecadorAdministrativeIncidenceSqlService::formatPeriodEsMx('2026-11-28', '2026-12-02') === '28 de noviembre al 2 de diciembre de 2026', 'Cross-month period formats cleanly');
$assert(ChecadorAdministrativeIncidenceSqlService::formatPeriodEsMx('2026-12-28', '2027-01-02') === '28 de diciembre de 2026 al 2 de enero de 2027', 'Cross-year period formats cleanly');
$assert(ChecadorAdministrativeIncidenceSqlService::sanitizeEmployeeNumber('1042') === '1042', 'Valid employee number is preserved');
$assert(ChecadorAdministrativeIncidenceSqlService::sanitizeEmployeeNumber('0') === null
    && ChecadorAdministrativeIncidenceSqlService::sanitizeEmployeeNumber('000') === null
    && ChecadorAdministrativeIncidenceSqlService::sanitizeEmployeeNumber('') === null
    && ChecadorAdministrativeIncidenceSqlService::sanitizeEmployeeNumber(null) === null,
    'Fictitious zero and empty employee numbers are suppressed');

// 3. Direct AUTHORIZED_LATENESS (pending engine vs effective APPLIED)
$encargado = $bindUser(101, 6, 1);
$service = $makeService('America/Mexico_City');
$createDirect = $service->create(
    $encargado, 1, 501, 'AUTHORIZED_LATENESS', '2026-12-08', '2026-12-08',
    'Accidente vial en periférico con aviso previo', 'FOL-RET-01', 'ux-direct-lateness-1'
);
$assert(($createDirect['ok'] ?? false) === true, 'Direct AUTHORIZED_LATENESS creates cleanly');
$directUuid = (string) ($createDirect['data']['incidence']['uuid_incidencia'] ?? '');
$directDetail = $service->detail($encargado, 1, $directUuid);
$direct = $directDetail['data'] ?? [];
$assert(($direct['current_status'] ?? '') === 'ACTIVE'
    && ($direct['requires_direction'] ?? null) === false
    && ($direct['application_mode'] ?? '') === 'direct'
    && ($direct['effective_engine_applied'] ?? true) === false
    && ($direct['administrative_situation_code'] ?? '') === 'active_direct_pending_engine'
    && ($direct['registered_by_user_name'] ?? '') === 'María López Hernández'
    && ($direct['registered_by_position'] ?? '') === 'Encargado de estación'
    && ($direct['registered_at_local'] ?? '') === '08/12/2026 · 15:36'
    && ($direct['employee_number'] ?? null) === '1042'
    && ($direct['original_reason'] ?? '') === 'Accidente vial en periférico con aviso previo'
    && count($direct['revisions'] ?? []) === 1,
    'Direct ACTIVE lateness distinguishes direct activation from engine application, resolves human name + position + local time, and keeps 1 revision');

// Now persist engine APPLIED row and confirm distinction
$directRevRow = $capsule->table('op_rh_v2_incidencias_revisiones')
    ->where('id_incidencia_maestro', (int) ($direct['id'] ?? 0))
    ->where('revision_numero', 1)
    ->first(['id']);
$capsule->table('op_rh_v2_incidencias_aplicaciones')->insert([
    'id_incidencia_revision' => (int) ($directRevRow->id ?? 0),
    'estado_aplicacion' => 'APPLIED',
    'aplicado_at_utc' => '2026-12-08 22:00:00',
]);
$directApplied = ($service->detail($encargado, 1, $directUuid))['data'] ?? [];
$assert(($directApplied['effective_engine_applied'] ?? false) === true
    && ($directApplied['administrative_situation_code'] ?? '') === 'applied_effective'
    && ($directApplied['administrative_situation_label'] ?? '') === 'Aplicada',
    'Direct ACTIVE lateness reflects persisted APPLIED state with simplified "Aplicada" label only when op_rh_v2_incidencias_aplicaciones confirms APPLIED');

// 4. Pending VACATION -> Corregir datos -> Enviar a revisión -> Autorizar -> Revocar autorización
$createVac = $service->create(
    $encargado, 1, 502, 'VACATION', '2026-12-10', '2026-12-12',
    'Solicitud de vacaciones anuales programadas', 'VAC-2026-12', 'ux-vacation-flow-1'
);
$assert(($createVac['ok'] ?? false) === true, 'VACATION creates as PENDING_APPROVAL');
$vacUuid = (string) ($createVac['data']['incidence']['uuid_incidencia'] ?? '');
$vacPending = ($service->detail($encargado, 1, $vacUuid))['data'] ?? [];
$assert(($vacPending['current_status'] ?? '') === 'PENDING_APPROVAL'
    && ($vacPending['requires_direction'] ?? null) === true
    && array_key_exists('employee_number', $vacPending)
    && $vacPending['employee_number'] === null
    && ($vacPending['administrative_situation_code'] ?? '') === 'pending_authorization',
    'Pending VACATION hides fictitious employee number 0 and identifies pending Direction authorization');

// Corregir datos (revision 2)
$reviseVac = $service->appendRevision($encargado, 1, $vacUuid, 1, 'Ajuste de periodo por cobertura de turno', 'VAC-2026-12B', '2026-12-10', '2026-12-11');
$assert(($reviseVac['ok'] ?? false) === true, 'Encargado can correct data on pending VACATION');

// Enviar a revisión (revision 3 -> RESOLVED_PENDING_AUTHORIZATION)
$resolveVac = $service->transition($encargado, 1, $vacUuid, 'resolve', 2, 'Cobertura validada en estación, listo para Dirección', null);
$assert(($resolveVac['ok'] ?? false) === true && ($resolveVac['data']['incidence']['current_status'] ?? '') === 'RESOLVED_PENDING_AUTHORIZATION',
    'Encargado resolve moves incidence to RESOLVED_PENDING_AUTHORIZATION without authorizing');

// Autorizar por Dirección (revision 4 -> ACTIVE)
$direccion = $bindUser(202, 13, 1);
$authVac = $service->transition($direccion, 1, $vacUuid, 'authorize', 3, 'Autorizado por Dirección de Operaciones', null);
$assert(($authVac['ok'] ?? false) === true && ($authVac['data']['incidence']['current_status'] ?? '') === 'ACTIVE',
    'Direction authorizes RESOLVED_PENDING_AUTHORIZATION VACATION');
$vacAuthorized = ($service->detail($direccion, 1, $vacUuid))['data'] ?? [];
$assert(($vacAuthorized['original_reason'] ?? '') === 'Solicitud de vacaciones anuales programadas'
    && ($vacAuthorized['latest_content_reason'] ?? '') === 'Ajuste de periodo por cobertura de turno'
    && ($vacAuthorized['decision_reason'] ?? '') === 'Autorizado por Dirección de Operaciones'
    && ($vacAuthorized['authorized_by_user_name'] ?? '') === 'Carlos Méndez Ruiz'
    && ($vacAuthorized['authorized_by_position'] ?? '') === 'Dirección de Operaciones'
    && ($vacAuthorized['effective_engine_applied'] ?? true) === false
    && ($vacAuthorized['administrative_situation_code'] ?? '') === 'active_authorized_pending_engine',
    'Authorized VACATION preserves original reason separate from correction and authorization notes, and distinguishes authorization from engine application');

// Revocar autorización por Dirección (revision 5 -> CANCELLED with had_prior_active = true)
$revokeVac = $service->transition($direccion, 1, $vacUuid, 'revoke', 4, 'Cancelación solicitada por ajuste operativo urgente', null);
$assert(($revokeVac['ok'] ?? false) === true && ($revokeVac['data']['incidence']['current_status'] ?? '') === 'CANCELLED',
    'Direction revokes ACTIVE VACATION');
$vacRevoked = ($service->detail($direccion, 1, $vacUuid))['data'] ?? [];
$assert(($vacRevoked['had_prior_active'] ?? false) === true
    && ($vacRevoked['administrative_situation_code'] ?? '') === 'revoked'
    && ($vacRevoked['original_reason'] ?? '') === 'Solicitud de vacaciones anuales programadas'
    && ($vacRevoked['decision_reason'] ?? '') === 'Cancelación solicitada por ajuste operativo urgente'
    && ($vacRevoked['decision_by_user_name'] ?? '') === 'Carlos Méndez Ruiz'
    && count($vacRevoked['revisions'] ?? []) === 5,
    'Revoked VACATION preserves all 5 chronological revisions, original reason, and revocation decision separately');

// 5. Rejected PERMISSION
$encargado = $bindUser(101, 6, 1);
$createPerm = $service->create($encargado, 1, 503, 'PERMISSION', '2026-12-09', '2026-12-09', 'Permiso personal sin goce', null, 'ux-perm-reject-1');
$permUuid = (string) ($createPerm['data']['incidence']['uuid_incidencia'] ?? '');
$direccion = $bindUser(202, 13, 1);
$rejectPerm = $service->transition($direccion, 1, $permUuid, 'reject', 1, 'No es posible cubrir el turno ese día', null);
$assert(($rejectPerm['ok'] ?? false) === true, 'Direction rejects pending PERMISSION');
$permRejected = ($service->detail($direccion, 1, $permUuid))['data'] ?? [];
$assert(($permRejected['administrative_situation_code'] ?? '') === 'rejected'
    && ($permRejected['original_reason'] ?? '') === 'Permiso personal sin goce'
    && ($permRejected['decision_reason'] ?? '') === 'No es posible cubrir el turno ese día'
    && ($permRejected['decision_by_user_name'] ?? '') === 'Carlos Méndez Ruiz',
    'Rejected incidence preserves original reason separate from rejection reason');

// 6. Autolavado (workplace_id = 9) + fallback to tb_usuarios.usuario when nombre is empty
$encargadoAuto = $bindUser(303, 6, 9);
$createAuto = $service->create($encargadoAuto, 9, 501, 'AUTHORIZED_LATENESS', '2026-12-08', '2026-12-08', 'Retardo justificado en Autolavado', null, 'ux-autolavado-1');
$assert(($createAuto['ok'] ?? false) === true, 'Autolavado (id=9) incidence registers cleanly');
$autoDetail = ($service->detail($encargadoAuto, 9, (string) ($createAuto['data']['incidence']['uuid_incidencia'] ?? '')))['data'] ?? [];
$assert(($autoDetail['registered_by_user_name'] ?? '') === 'jsanchez'
    && ($autoDetail['registered_by_position'] ?? '') === 'Encargado de estación',
    'Actor display falls back cleanly to tb_usuarios.usuario when nombre is empty and resolves position');

// 7. Exact server-side evaluateRowAllowedActions permission matrix
$encargadoCaps = ['revise' => true, 'resolve' => true, 'authorize' => false, 'reject' => false, 'revoke' => false];
$direccionCaps = ['revise' => false, 'resolve' => false, 'authorize' => true, 'reject' => true, 'revoke' => true];
$otherCaps = ['revise' => false, 'resolve' => false, 'authorize' => false, 'reject' => false, 'revoke' => false];

$aEncDirect = ChecadorAdministrativeIncidenceSqlService::evaluateRowAllowedActions($direct, $encargadoCaps, 101);
$assert($aEncDirect === ['revise' => true, 'resolve' => false, 'authorize' => false, 'reject' => false, 'revoke' => false],
    'Encargado + direct ACTIVE lateness: ONLY Corregir datos (never Enviar a revisión, Autorizar, Rechazar, Revocar)');

$aEncPending = ChecadorAdministrativeIncidenceSqlService::evaluateRowAllowedActions($vacPending, $encargadoCaps, 101);
$assert($aEncPending === ['revise' => true, 'resolve' => true, 'authorize' => false, 'reject' => false, 'revoke' => false],
    'Encargado + PENDING_APPROVAL vacation: Corregir datos + Enviar a revisión');

$vacResolvedMock = $vacPending;
$vacResolvedMock['current_status'] = 'RESOLVED_PENDING_AUTHORIZATION';
$aEncResolved = ChecadorAdministrativeIncidenceSqlService::evaluateRowAllowedActions($vacResolvedMock, $encargadoCaps, 101);
$assert($aEncResolved === ['revise' => true, 'resolve' => false, 'authorize' => false, 'reject' => false, 'revoke' => false],
    'Encargado + RESOLVED_PENDING_AUTHORIZATION: Corregir datos ONLY (no duplicate Enviar a revisión)');

$aEncTerminal = ChecadorAdministrativeIncidenceSqlService::evaluateRowAllowedActions($vacRevoked, $encargadoCaps, 101);
$assert($aEncTerminal === ['revise' => false, 'resolve' => false, 'authorize' => false, 'reject' => false, 'revoke' => false],
    'Encargado + terminal (CANCELLED/REVOKED): consultation only');

$aDirPending = ChecadorAdministrativeIncidenceSqlService::evaluateRowAllowedActions($vacPending, $direccionCaps, 202);
$assert($aDirPending === ['revise' => false, 'resolve' => false, 'authorize' => true, 'reject' => true, 'revoke' => false],
    'Direction + PENDING_APPROVAL (created by Encargado): Autorizar + Rechazar ONLY (never Revocar on pending)');

$aDirSelfCreated = ChecadorAdministrativeIncidenceSqlService::evaluateRowAllowedActions($vacPending, $direccionCaps, 101);
$assert($aDirSelfCreated === ['revise' => false, 'resolve' => false, 'authorize' => false, 'reject' => true, 'revoke' => false],
    'Direction + self-created pending incidence: Autorizar suppressed by anti-self-approval');

$aDirActive = ChecadorAdministrativeIncidenceSqlService::evaluateRowAllowedActions($vacAuthorized, $direccionCaps, 202);
$assert($aDirActive === ['revise' => false, 'resolve' => false, 'authorize' => false, 'reject' => false, 'revoke' => true],
    'Direction + ACTIVE incidence: Revocar autorización ONLY');

$aDirTerminal = ChecadorAdministrativeIncidenceSqlService::evaluateRowAllowedActions($permRejected, $direccionCaps, 202);
$assert($aDirTerminal === ['revise' => false, 'resolve' => false, 'authorize' => false, 'reject' => false, 'revoke' => false],
    'Direction + REJECTED incidence: consultation only');

$aOther = ChecadorAdministrativeIncidenceSqlService::evaluateRowAllowedActions($vacPending, $otherCaps, 999);
$assert($aOther === ['revise' => false, 'resolve' => false, 'authorize' => false, 'reject' => false, 'revoke' => false],
    'Other profiles without capabilities receive zero management actions');

// Server-side authorization check: unauthorized profile (puesto 8) denied across all M06 endpoints
$otherUser = $bindUser(808, 8, 1);
$assert(($service->detail($otherUser, 1, $vacUuid))['error'] === 'permission_denied', 'Unauthorized profile (puesto 8) is rejected server-side on read');
$assert(($service->transition($otherUser, 1, $vacUuid, 'authorize', 1, 'Intento no autorizado'))['error'] === 'permission_denied', 'Unauthorized profile is rejected server-side on authorize');
$encargado = $bindUser(101, 6, 1);
$assert(($service->transition($encargado, 1, $vacUuid, 'authorize', 1, 'Intento de encargado'))['error'] === 'permission_denied', 'Encargado cannot authorize server-side even if forced');
$assert(($service->transition($encargado, 1, $directUuid, 'revoke', 1, 'Intento de encargado'))['error'] === 'permission_denied', 'Encargado cannot revoke server-side even if forced');
$direccion = $bindUser(202, 13, 1);
$assert(($service->appendRevision($direccion, 1, $directUuid, 1, 'Intento de dirección'))['error'] === 'permission_denied', 'Direction cannot revise data server-side even if forced');
$assert(($service->transition($direccion, 1, $vacUuid, 'resolve', 1, 'Intento de dirección'))['error'] === 'permission_denied', 'Direction cannot resolve server-side even if forced');
$assert(($service->detail($direccion, 99, $vacUuid))['error'] === 'permission_denied', 'Out-of-scope station is denied server-side');

$assert($vacPending['uuid_incidencia'] === $vacUuid
    && $vacAuthorized['uuid_incidencia'] === $vacUuid
    && $vacRevoked['uuid_incidencia'] === $vacUuid
    && (string) ($vacRevoked['id'] ?? '') !== $vacUuid,
    'Incidence UUID reference remains identical to op_rh_v2_incidencias_maestro.uuid_incidencia across all 5 revisions (never numeric ID)');

// 8. View template compliance checks (terminology, reference boxes, copy button, no UTC, no custom CSS, 3 blocks, clean URL)
$viewPath = __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/workspace-incidences.php';
$viewSource = (string) file_get_contents($viewPath);
$assert(str_contains($viewSource, '<th scope="col">Estación</th>')
    && str_contains($viewSource, '<th scope="col">Fecha de registro</th>')
    && str_contains($viewSource, 'Fecha y hora de registro')
    && !preg_match('/>[^<]*Localidad[^<]*</i', $viewSource)
    && !preg_match('/>[^<]*UTC[^<]*</i', $viewSource),
    'View uses institutional terminology (Estación, Fecha de registro, Fecha y hora de registro) with zero visible Localidad or UTC labels');
$detailRefPos = strpos($viewSource, 'data-m06-detail-reference-box');
$regBlockPos = strpos($viewSource, 'Registro y decisión');
$historyPanePos = strpos($viewSource, 'id="m06-incidence-history-pane"');
$historyRefPos = strpos($viewSource, 'data-m06-history-reference-box');
$historyListPos = strpos($viewSource, 'data-m06-history-list');
$assert($detailRefPos !== false && $regBlockPos !== false && $detailRefPos > $regBlockPos
    && $historyPanePos !== false && $historyRefPos !== false && $historyListPos !== false
    && $historyRefPos > $historyPanePos && $historyRefPos < $historyListPos
    && substr_count($viewSource, 'Referencia de incidencia') === 2
    && substr_count($viewSource, 'data-m06-copy-reference') === 2
    && substr_count($viewSource, 'ti ti-copy') === 2
    && !str_contains($viewSource, '<th scope="col">Referencia'),
    'View displays Referencia de incidencia + institutional copy button at end of Detail and once in History header without adding a table column');
$assert(!str_contains($viewSource, '<style')
    && !str_contains($viewSource, '· ID '),
    'View keeps internal worker IDs hidden and introduces zero custom CSS');
$assert(str_contains($viewSource, 'Identificación')
    && str_contains($viewSource, 'Información de la incidencia')
    && str_contains($viewSource, 'Registro y decisión'),
    'Incidence detail modal is organized into the three operational blocks');
$assert(str_contains($viewSource, 'name="_csrf_token"')
    && str_contains($viewSource, 'name="incidence_context_token"')
    && str_contains($viewSource, 'data-m06-context-token')
    && !str_contains($viewSource, '?worker_id=')
    && !str_contains($viewSource, '?date='),
    'View preserves CSRF token, multi-tab context token, and clean URLs without sensitive query parameters');

echo "\nM06_FINAL_UX_PHP: {$passes} PASS / {$fails} FAIL\n";
exit($fails === 0 ? 0 : 1);
