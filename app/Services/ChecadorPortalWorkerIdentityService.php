<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\PasswordService;
use App\Models\Operativo\RhPersonal;
use App\Models\Operativo\TokenTelegram;
use App\Models\Usuario;
use Illuminate\Database\Capsule\Manager as Capsule;
use RuntimeException;
use Throwable;

/** Explicit, audited Portal account to RH employee identity association. */
final class ChecadorPortalWorkerIdentityService
{
    public const PERMISSION = ChecadorV2PermissionService::PORTAL_WORKER_IDENTITY_MANAGE;
    private const LINK_TABLE = 'op_rh_v2_portal_worker_identity';
    private const AUDIT_TABLE = 'op_rh_v2_portal_worker_identity_audit';
    private const LIMITED_ACCOUNT_TABLE = 'op_rh_v2_portal_limited_account';
    private const LIMITED_ACCOUNT_AUDIT_TABLE = 'op_rh_v2_portal_limited_account_audit';
    private const REQUIRED_TRIGGERS = [
        'trg_remote03_identity_before_insert',
        'trg_remote03_identity_before_update',
        'trg_remote03_identity_before_delete',
        'trg_remote03_identity_after_insert_audit',
        'trg_remote03_identity_after_update_audit',
        'trg_remote03_identity_audit_before_update',
        'trg_remote03_identity_audit_before_delete',
    ];

    /** A page-level hint only; all read/write endpoints repeat this check. */
    public function canManage(int $actorId): bool
    {
        return $this->authorizedActor($actorId) !== null;
    }

    /** Remote-screen authority is narrower than general RH access and is rechecked per locality. */
    public function canManageRemote(int $actorId, int $workplaceId): bool
    {
        return $this->remoteAuthorizationEvidence($actorId, $workplaceId) !== null;
    }

    /** @return array{ok:bool,code:string,data?:array} */
    public function state(int $actorId, int $personalId): array
    {
        if ($this->authorizedActor($actorId) === null) return ['ok' => false, 'code' => 'permission_denied'];
        $worker = $this->authorizedWorker($personalId, false);
        if ($worker === null) return ['ok' => false, 'code' => 'worker_unavailable'];
        if (!$this->schemaReady()) return ['ok' => false, 'code' => 'identity_schema_unavailable'];

        try {
            $now = $this->utcNow()->format('Y-m-d H:i:s.u');
            $rows = Capsule::connection('default')->table(self::LINK_TABLE . ' as i')
                ->leftJoin('tb_usuarios as u', 'u.id', '=', 'i.id_usuario')
                ->leftJoin('tb_puestos as p', 'p.id', '=', 'u.id_puesto')
                ->where('i.id_personal', $personalId)
                ->orderByDesc('i.id')
                ->limit(50)
                ->get([
                    'i.id', 'i.id_usuario', 'i.id_personal', 'i.estado', 'i.valido_desde_utc',
                    'i.valido_hasta_utc', 'i.asignado_por_usuario_id', 'i.motivo', 'i.creado_at_utc',
                    'i.revocado_por_usuario_id', 'i.revocado_at_utc', 'i.motivo_revocacion',
                    'u.nombre as cuenta_nombre', 'u.usuario as cuenta_usuario', 'u.estatus as cuenta_estatus',
                    'u.id_puesto', 'p.tipo_puesto as puesto_nombre',
                ]);
            $current = null;
            foreach ($rows as $row) {
                if ((string) $row->estado === 'ACTIVE') {
                    $current = $row;
                    break;
                }
            }
            $linkData = null;
            if ($current !== null) {
                $accountActive = $current->cuenta_estatus !== null && (int) $current->cuenta_estatus === 0;
                $linkData = [
                    'id' => (int) $current->id,
                    'user_id' => (int) $current->id_usuario,
                    'account_name' => (string) ($current->cuenta_nombre ?? 'Cuenta no disponible'),
                    'account_position' => (string) ($current->puesto_nombre ?? 'Puesto no disponible'),
                    'account_active' => $accountActive,
                    'valid_from_utc' => (string) $current->valido_desde_utc,
                    'valid_until_utc' => $current->valido_hasta_utc === null ? null : (string) $current->valido_hasta_utc,
                    'assigned_by' => (int) $current->asignado_por_usuario_id,
                    'reason' => (string) $current->motivo,
                    'telegram_state' => $accountActive ? $this->telegramState((int) $current->id_usuario) : 'unavailable',
                ];
            }

            $history = Capsule::connection('default')->table(self::AUDIT_TABLE . ' as a')
                ->join(self::LINK_TABLE . ' as i', 'i.id', '=', 'a.identity_id')
                ->leftJoin('tb_usuarios as actor', 'actor.id', '=', 'a.actor_usuario_id')
                ->where('i.id_personal', $personalId)
                ->orderByDesc('a.id')->limit(50)
                ->get([
                    'a.event_type', 'a.actor_usuario_id', 'actor.nombre as actor_nombre',
                    'a.motivo', 'a.created_at_utc', 'a.before_json', 'a.after_json',
                ])
                ->map(static fn($row): array => [
                    'event' => (string) $row->event_type,
                    'actor_id' => (int) $row->actor_usuario_id,
                    'actor_name' => (string) ($row->actor_nombre ?? 'Usuario no disponible'),
                    'reason' => (string) $row->motivo,
                    'created_at_utc' => (string) $row->created_at_utc,
                    'before' => json_decode((string) $row->before_json, true) ?: [],
                    'after' => json_decode((string) $row->after_json, true) ?: [],
                ])->all();

            return ['ok' => true, 'code' => 'ok', 'data' => [
                'employee_id' => $personalId,
                'account' => $linkData,
                'history' => $history,
                'evaluated_at_utc' => $now,
            ]];
        } catch (Throwable) {
            return ['ok' => false, 'code' => 'identity_read_unavailable'];
        }
    }

    /** Search existing active accounts in the employee's authorized physical station only. */
    public function searchAccounts(int $actorId, int $personalId, string $search): array
    {
        if ($this->authorizedActor($actorId) === null) return ['ok' => false, 'code' => 'permission_denied'];
        $worker = $this->authorizedWorker($personalId, true);
        if ($worker === null) return ['ok' => false, 'code' => 'worker_unavailable'];
        $search = trim($search);
        if ((mb_strlen($search, 'UTF-8') < 2 && !ctype_digit($search)) || mb_strlen($search, 'UTF-8') > 80) {
            return ['ok' => false, 'code' => 'invalid_search'];
        }
        if (!$this->schemaReady()) return ['ok' => false, 'code' => 'identity_schema_unavailable'];

        try {
            $escaped = strtr($search, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
            $accounts = Capsule::connection('default')->table('tb_usuarios as u')
                ->leftJoin('tb_puestos as p', 'p.id', '=', 'u.id_puesto')
                ->where('u.estatus', 0)
                ->where('u.id_gas', (int) $worker->id_estacion)
                ->where('u.id', '<>', $actorId)
                ->where(function ($query) use ($escaped, $search): void {
                    if (ctype_digit($search)) {
                        $query->where('u.id', (int) $search)->orWhere(function ($nested) use ($escaped): void {
                            $nested->where('u.nombre', 'like', '%' . $escaped . '%')
                                ->orWhere('u.usuario', 'like', '%' . $escaped . '%')
                                ->orWhere('p.tipo_puesto', 'like', '%' . $escaped . '%');
                        });
                    } else {
                        $query->where('u.nombre', 'like', '%' . $escaped . '%')
                            ->orWhere('u.usuario', 'like', '%' . $escaped . '%')
                            ->orWhere('p.tipo_puesto', 'like', '%' . $escaped . '%');
                    }
                })
                ->whereNotExists(function ($query): void {
                    $query->selectRaw('1')->from(self::LINK_TABLE . ' as active_link')
                        ->where('active_link.estado', 'ACTIVE')
                        ->whereColumn('active_link.id_usuario', 'u.id');
                })
                ->orderBy('u.nombre')->limit(20)
                ->get(['u.id', 'u.nombre', 'u.usuario', 'u.id_puesto', 'p.tipo_puesto as puesto_nombre'])
                ->map(static fn($row): array => [
                    'id' => (int) $row->id,
                    'name' => (string) $row->nombre,
                    'username' => (string) $row->usuario,
                    'position' => (string) ($row->puesto_nombre ?? 'Puesto no disponible'),
                ])->all();
            return ['ok' => true, 'code' => 'ok', 'data' => $accounts];
        } catch (Throwable) {
            return ['ok' => false, 'code' => 'account_search_unavailable'];
        }
    }

    /** @return array{ok:bool,code:string,identity_id?:int} */
    public function link(int $actorId, int $personalId, int $accountId, string $reason): array
    {
        return $this->persistLink($actorId, $personalId, $accountId, $reason, null);
    }

    /** Same REMOTE-03 identity persistence, authorized by the scoped REMOTE-04 capability. */
    public function linkFromRemoteScreen(
        int $actorId,
        int $workplaceId,
        int $personalId,
        int $accountId,
        string $reason
    ): array {
        return $this->persistLink($actorId, $personalId, $accountId, $reason, $workplaceId);
    }

    /** Replace an active identity without rewriting history or touching the account itself. */
    public function replaceFromRemoteScreen(
        int $actorId,
        int $workplaceId,
        int $personalId,
        int $identityId,
        int $currentAccountId,
        int $newAccountId,
        string $reason
    ): array {
        $reason = $this->normalizeReason($reason);
        if ($workplaceId < 0 || $personalId < 1 || $identityId < 1 || $currentAccountId < 1
            || $newAccountId < 1 || $newAccountId === $currentAccountId || $reason === null) {
            return ['ok' => false, 'code' => 'invalid_input'];
        }
        $systemsActor = ChecadorAccessService::isActiveSystemsDepartmentMember($actorId);
        if ($newAccountId === $actorId && !$systemsActor) return ['ok' => false, 'code' => 'self_link_denied'];
        if (!$this->schemaReady()) return ['ok' => false, 'code' => 'identity_schema_unavailable'];

        $connection = Capsule::connection('default');
        try {
            return $connection->transaction(function () use (
                $connection, $actorId, $workplaceId, $personalId, $identityId,
                $currentAccountId, $newAccountId, $reason
            ): array {
                $actor = $this->lockRemoteAuthorizedActor($actorId, $workplaceId);
                if ($actor === null) return ['ok' => false, 'code' => 'permission_denied'];

                // Keep the same actor → account → RH worker → link lock order as link().
                $account = Usuario::query()->where('id', $newAccountId)->where('estatus', 0)
                    ->lockForUpdate()->first(['id', 'id_gas']);
                if ($account === null) return ['ok' => false, 'code' => 'account_unavailable'];
                $worker = $this->lockRemoteWorker($personalId, $workplaceId, true);
                if ($worker === null) return ['ok' => false, 'code' => 'worker_unavailable'];
                if ($workplaceId !== 0 && (int) $account->id_gas !== (int) $worker->id_estacion) {
                    return ['ok' => false, 'code' => 'account_out_of_scope'];
                }

                $oldLink = $connection->table(self::LINK_TABLE)->where('id', $identityId)
                    ->where('id_personal', $personalId)->where('estado', 'ACTIVE')->lockForUpdate()->first();
                if ($oldLink === null) return ['ok' => false, 'code' => 'identity_changed'];
                if ((int) $oldLink->id_usuario !== $currentAccountId) {
                    return ['ok' => false, 'code' => 'identity_changed'];
                }
                if ($currentAccountId === $actorId && !$systemsActor) return ['ok' => false, 'code' => 'self_link_denied'];

                $newAccountLink = $connection->table(self::LINK_TABLE)->where('estado', 'ACTIVE')
                    ->where('id_usuario', $newAccountId)->lockForUpdate()->first(['id', 'id_personal']);
                if ($newAccountLink !== null) return ['ok' => false, 'code' => 'identity_conflict'];
                $workerLink = $connection->table(self::LINK_TABLE)->where('estado', 'ACTIVE')
                    ->where('id_personal', $personalId)->lockForUpdate()->first(['id']);
                if ($workerLink === null || (int) $workerLink->id !== $identityId) {
                    return ['ok' => false, 'code' => 'identity_changed'];
                }

                // Replacing an account must not leave a current or future
                // attendance authorization reachable through the old identity.
                // The administrator must revoke it explicitly first; identity
                // history and authorization are never transferred here.
                $now = $this->utcNow()->format('Y-m-d H:i:s.u');
                $activeAuthorization = $this->blockingRemoteAuthorization($connection, $identityId, $now);
                if ($activeAuthorization !== null) {
                    return ['ok' => false, 'code' => 'authorization_revoke_required',
                        'authorization_id' => (int) $activeAuthorization->id,
                        'workplace_id' => (int) $activeAuthorization->workplace_id];
                }

                $revocationEvidence = $this->remoteAuthorizationEvidence($actorId, $workplaceId, $currentAccountId);
                $linkEvidence = $this->remoteAuthorizationEvidence($actorId, $workplaceId, $newAccountId);
                if ($revocationEvidence === null || $linkEvidence === null) return ['ok' => false, 'code' => 'permission_denied'];
                $updated = $connection->table(self::LINK_TABLE)->where('id', $identityId)
                    ->where('id_usuario', $currentAccountId)->where('id_personal', $personalId)
                    ->where('estado', 'ACTIVE')->update([
                        'estado' => 'REVOKED',
                        'revocado_por_usuario_id' => $actorId,
                        'revocado_at_utc' => $now,
                        'motivo_revocacion' => $reason,
                        'autorizacion_revocacion_json' => $revocationEvidence,
                    ]);
                if ($updated !== 1) return ['ok' => false, 'code' => 'identity_changed'];

                $newIdentityId = (int) $connection->table(self::LINK_TABLE)->insertGetId([
                    'id_usuario' => $newAccountId,
                    'id_personal' => $personalId,
                    'valido_desde_utc' => $now,
                    'valido_hasta_utc' => null,
                    'estado' => 'ACTIVE',
                    'asignado_por_usuario_id' => $actorId,
                    'motivo' => $reason,
                    'autorizacion_json' => $linkEvidence,
                    'creado_at_utc' => $now,
                ]);
                if ($newIdentityId < 1
                    || !$connection->table(self::LINK_TABLE)->where('id', $identityId)->where('estado', 'REVOKED')->exists()
                    || !$connection->table(self::LINK_TABLE)->where('id', $newIdentityId)
                        ->where('id_usuario', $newAccountId)->where('id_personal', $personalId)->where('estado', 'ACTIVE')->exists()
                    || !$connection->table(self::AUDIT_TABLE)->where('identity_id', $identityId)
                        ->where('event_type', 'REVOKE')->where('actor_usuario_id', $actorId)->exists()
                    || !$connection->table(self::AUDIT_TABLE)->where('identity_id', $newIdentityId)
                        ->where('event_type', 'LINK')->where('actor_usuario_id', $actorId)->exists()) {
                    throw new RuntimeException('identity_replace_readback_failed');
                }
                return ['ok' => true, 'code' => 'replaced', 'identity_id' => $newIdentityId,
                    'revoked_identity_id' => $identityId];
            }, 3);
        } catch (Throwable $exception) {
            return ['ok' => false, 'code' => $this->isUniqueViolation($exception) ? 'identity_conflict' : 'identity_write_unavailable'];
        }
    }

    /** Close one active link through the immutable REMOTE-03 revocation mechanism. */
    public function revokeFromRemoteScreen(
        int $actorId,
        int $workplaceId,
        int $personalId,
        int $identityId,
        int $currentAccountId,
        string $reason
    ): array {
        $reason = $this->normalizeReason($reason);
        if ($workplaceId < 0 || $personalId < 1 || $identityId < 1 || $currentAccountId < 1 || $reason === null) {
            return ['ok' => false, 'code' => 'invalid_input'];
        }
        if (!$this->schemaReady()) return ['ok' => false, 'code' => 'identity_schema_unavailable'];
        $connection = Capsule::connection('default');
        try {
            return $connection->transaction(function () use (
                $connection, $actorId, $workplaceId, $personalId, $identityId, $currentAccountId, $reason
            ): array {
                $actor = $this->lockRemoteAuthorizedActor($actorId, $workplaceId);
                if ($actor === null) return ['ok' => false, 'code' => 'permission_denied'];
                $worker = $this->lockRemoteWorker($personalId, $workplaceId, false);
                if ($worker === null) return ['ok' => false, 'code' => 'worker_unavailable'];
                $identity = $connection->table(self::LINK_TABLE)->where('id', $identityId)
                    ->where('id_personal', $personalId)->lockForUpdate()->first();
                if ($identity === null) return ['ok' => false, 'code' => 'identity_not_found'];
                if ((string) $identity->estado !== 'ACTIVE') return ['ok' => true, 'code' => 'already_revoked'];
                if ((int) $identity->id_usuario !== $currentAccountId) return ['ok' => false, 'code' => 'identity_changed'];
                if ($currentAccountId === $actorId
                    && !ChecadorAccessService::isActiveSystemsDepartmentMember($actorId)) {
                    return ['ok' => false, 'code' => 'self_link_denied'];
                }
                $evidence = $this->remoteAuthorizationEvidence($actorId, $workplaceId, $currentAccountId);
                if ($evidence === null) return ['ok' => false, 'code' => 'permission_denied'];
                $now = $this->utcNow()->format('Y-m-d H:i:s.u');
                $updated = $connection->table(self::LINK_TABLE)->where('id', $identityId)
                    ->where('id_usuario', $currentAccountId)->where('id_personal', $personalId)
                    ->where('estado', 'ACTIVE')->update([
                        'estado' => 'REVOKED', 'revocado_por_usuario_id' => $actorId,
                        'revocado_at_utc' => $now, 'motivo_revocacion' => $reason,
                        'autorizacion_revocacion_json' => $evidence,
                    ]);
                if ($updated !== 1 || !$connection->table(self::AUDIT_TABLE)->where('identity_id', $identityId)
                    ->where('event_type', 'REVOKE')->where('actor_usuario_id', $actorId)->exists()) {
                    throw new RuntimeException('identity_revoke_readback_failed');
                }
                return ['ok' => true, 'code' => 'revoked', 'identity_id' => $identityId];
            }, 3);
        } catch (Throwable) {
            return ['ok' => false, 'code' => 'identity_write_unavailable'];
        }
    }

    /** @return array{ok:bool,code:string,data?:array} */
    public function searchAccountsFromRemoteScreen(
        int $actorId,
        int $workplaceId,
        int $personalId,
        string $search
    ): array {
        if ($this->remoteAuthorizationEvidence($actorId, $workplaceId) === null) {
            return ['ok' => false, 'code' => 'permission_denied'];
        }
        $worker = $this->remoteWorker($personalId, $workplaceId, false);
        if ($worker === null) return ['ok' => false, 'code' => 'worker_unavailable'];
        $search = trim($search);
        if ((mb_strlen($search, 'UTF-8') < 2 && !ctype_digit($search)) || mb_strlen($search, 'UTF-8') > 80) {
            return ['ok' => false, 'code' => 'invalid_search'];
        }
        if (!$this->schemaReady()) return ['ok' => false, 'code' => 'identity_schema_unavailable'];

        try {
            $escaped = strtr($search, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
            $accountsQuery = Capsule::connection('default')->table('tb_usuarios as u')
                ->leftJoin('tb_puestos as p', 'p.id', '=', 'u.id_puesto')
                ->where('u.estatus', 0)
                ->where(function ($query) use ($escaped, $search): void {
                    if (ctype_digit($search)) $query->where('u.id', (int) $search)->orWhere(function ($nested) use ($escaped): void {
                        $nested->where('u.nombre', 'like', '%' . $escaped . '%')
                            ->orWhere('u.usuario', 'like', '%' . $escaped . '%')
                            ->orWhere('p.tipo_puesto', 'like', '%' . $escaped . '%');
                    });
                    else $query->where('u.nombre', 'like', '%' . $escaped . '%')
                        ->orWhere('u.usuario', 'like', '%' . $escaped . '%')
                        ->orWhere('p.tipo_puesto', 'like', '%' . $escaped . '%');
                })
                ->whereNotExists(function ($query): void {
                    $query->selectRaw('1')->from(self::LINK_TABLE . ' as active_link')
                        ->where('active_link.estado', 'ACTIVE')
                        ->whereColumn('active_link.id_usuario', 'u.id');
                })
                ->orderBy('u.nombre')->limit(20);
            // Locality-scoped RH operators retain the existing station match.
            // Systems' department policy allows an explicit account selection
            // from the global active roster; id_gas is not an identity relation.
            if ($workplaceId > 0) $accountsQuery->where('u.id_gas', (int) $worker->id_estacion);
            $accounts = $accountsQuery
                ->get(['u.id', 'u.nombre', 'u.usuario', 'u.id_puesto', 'p.tipo_puesto as puesto_nombre'])
                ->map(static fn($row): array => [
                    'id' => (int) $row->id,
                    'name' => (string) $row->nombre,
                    'username' => (string) $row->usuario,
                    'position' => (string) ($row->puesto_nombre ?? 'Puesto no disponible'),
                    'is_self' => (int) $row->id === $actorId,
                    'self_operation_allowed' => (int) $row->id !== $actorId
                        || ChecadorAccessService::isActiveSystemsDepartmentMember($actorId),
                ])->all();
            return ['ok' => true, 'code' => 'ok', 'data' => $accounts];
        } catch (Throwable) {
            return ['ok' => false, 'code' => 'account_search_unavailable'];
        }
    }

    /** Create an access-limited account and its canonical RH identity link atomically. */
    public function createLimitedAccountFromRemoteScreen(
        int $actorId,
        int $workplaceId,
        int $personalId,
        string $username,
        string $password,
        string $passwordConfirmation,
        string $reason
    ): array {
        $username = trim($username);
        $reason = $this->normalizeReason($reason);
        if ($actorId < 1 || $personalId < 1 || $workplaceId < 0
            || !UserCredentialsService::isValidUsername($username)
            || $password === '' || $password !== $passwordConfirmation || $reason === null) {
            return ['ok' => false, 'code' => 'invalid_account_input'];
        }
        if ($this->remoteAuthorizationEvidence($actorId, $workplaceId) === null) {
            return ['ok' => false, 'code' => 'permission_denied'];
        }
        if (!$this->schemaReady() || !$this->limitedAccountSchemaReady()) {
            return ['ok' => false, 'code' => 'limited_account_schema_unavailable'];
        }

        try {
            return UserCredentialsService::withUsernameLock($username, function () use (
                $actorId, $workplaceId, $personalId, $username, $password, $passwordConfirmation, $reason
            ): array {
                $connection = Capsule::connection('default');
                return $connection->transaction(function () use (
                    $connection, $actorId, $workplaceId, $personalId, $username, $password, $passwordConfirmation, $reason
                ): array {
                    $actor = $this->lockRemoteAuthorizedActor($actorId, $workplaceId);
                    if ($actor === null) return ['ok' => false, 'code' => 'permission_denied'];
                    $worker = $this->lockRemoteWorker($personalId, $workplaceId, true);
                    if ($worker === null) return ['ok' => false, 'code' => 'worker_unavailable'];

                    // An active retry for the same limited account is idempotent; a linked standard account is not replaced.
                    $existing = $connection->table(self::LINK_TABLE . ' as i')
                        ->join('tb_usuarios as u', 'u.id', '=', 'i.id_usuario')
                        ->where('i.id_personal', $personalId)->where('i.estado', 'ACTIVE')
                        ->lockForUpdate()->first(['i.id as identity_id', 'i.id_usuario', 'u.usuario', 'u.nombre']);
                    if ($existing !== null) {
                        $limited = $connection->table(self::LIMITED_ACCOUNT_TABLE)
                            ->where('id_usuario', (int) $existing->id_usuario)->exists();
                        if ($limited && mb_strtolower(trim((string) $existing->usuario), 'UTF-8') === mb_strtolower($username, 'UTF-8')) {
                            return ['ok' => true, 'code' => 'already_created', 'identity_id' => (int) $existing->identity_id,
                                'account' => ['id' => (int) $existing->id_usuario, 'name' => (string) $existing->nombre,
                                    'username' => (string) $existing->usuario, 'position' => 'Invitado · acceso limitado']];
                        }
                        return ['ok' => false, 'code' => 'identity_conflict'];
                    }

                    $workerRecord = $connection->table('op_rh_personal')->where('id', $personalId)
                        ->where('estado', 1)->lockForUpdate()
                        ->first(['id', 'id_estacion', 'nombre_completo', 'fecha_ingreso']);
                    if ($workerRecord === null || (int) $workerRecord->id_estacion !== (int) $worker->id_estacion) {
                        return ['ok' => false, 'code' => 'worker_unavailable'];
                    }
                    $stationId = (int) $workerRecord->id_estacion;
                    if ($stationId < 1 || !$connection->table('tb_estaciones')->where('id', $stationId)->where('estatus', 0)->exists()) {
                        return ['ok' => false, 'code' => 'worker_station_unavailable'];
                    }
                    $employeeName = trim((string) $workerRecord->nombre_completo);
                    $hireDate = is_string($workerRecord->fecha_ingreso) ? trim($workerRecord->fecha_ingreso) : '';
                    if ($employeeName === '' || mb_strlen($employeeName, 'UTF-8') > 255
                        || !self::isValidCivilDate($hireDate)) {
                        return ['ok' => false, 'code' => 'worker_data_unavailable'];
                    }

                    $positionRows = $connection->table('tb_puestos')->where('tipo_puesto', 'Invitado')
                        ->where('estatus', 0)->lockForUpdate()->get(['id']);
                    if ($positionRows->count() !== 1) return ['ok' => false, 'code' => 'limited_position_unavailable'];
                    $positionId = (int) $positionRows->first()->id;
                    if ($connection->table('roles_modulos')->where('puesto_id', $positionId)->where(function ($query): void {
                        $query->where('leer', '<>', 0)->orWhere('crear', '<>', 0)->orWhere('editar', '<>', 0)
                            ->orWhere('eliminar', '<>', 0)->orWhere('descargar', '<>', 0);
                    })->exists()) {
                        return ['ok' => false, 'code' => 'limited_position_not_restricted'];
                    }

                    $credentialErrors = UserCredentialsService::validate([
                        'usuario' => $username, 'password' => $password,
                        'password_confirmacion' => $passwordConfirmation,
                    ]);
                    if (isset($credentialErrors['usuario'])) return ['ok' => false, 'code' => 'username_unavailable'];
                    if ($credentialErrors !== []) return ['ok' => false, 'code' => 'invalid_credentials'];
                    if ($connection->table(self::LINK_TABLE)->where('estado', 'ACTIVE')->where('id_usuario', $actorId)->exists()) {
                        $actorLink = $connection->table(self::LINK_TABLE)->where('estado', 'ACTIVE')->where('id_usuario', $actorId)->value('id_personal');
                        if ((int) $actorLink === $personalId) return ['ok' => false, 'code' => 'self_assignment_denied'];
                    }

                    $account = new Usuario();
                    $account->nombre = $employeeName;
                    $account->usuario = $username;
                    $account->email = '';
                    $account->telefono = '';
                    $account->id_gas = $stationId;
                    $account->id_puesto = $positionId;
                    $account->fecha_nacimiento = null;
                    $account->estado_civil = '';
                    $account->seguro_social = '';
                    $account->domicilio = '';
                    $account->firma = '';
                    $account->bitacora_app = 0;
                    $account->fecha_ingreso = $hireDate;
                    $account->responsabilidad_sgm = '';
                    $account->estatus = 0;
                    $account->portal_access_profile = 'ATTENDANCE_LIMITED';
                    PasswordService::assign($account, $password);
                    $account->save();

                    $link = $this->linkFromRemoteScreen($actorId, $workplaceId, $personalId, (int) $account->id, $reason);
                    if (empty($link['ok']) || (int) ($link['identity_id'] ?? 0) < 1) {
                        throw new RuntimeException('limited_identity_link_failed:' . (string) ($link['code'] ?? 'unknown'));
                    }
                    $authorizationEvidence = $this->remoteAuthorizationEvidence($actorId, $workplaceId);
                    if ($authorizationEvidence === null) throw new RuntimeException('limited_authorization_changed');
                    $createdAt = $this->utcNow()->format('Y-m-d H:i:s.u');
                    $connection->table(self::LIMITED_ACCOUNT_TABLE)->insert([
                        'id_usuario' => (int) $account->id,
                        'profile_key' => 'ATTENDANCE_LIMITED',
                        'created_by_usuario_id' => $actorId,
                        'reason' => $reason,
                        'authorization_json' => $authorizationEvidence,
                        'created_at_utc' => $createdAt,
                    ]);
                    $auditReadback = $connection->table(self::LIMITED_ACCOUNT_AUDIT_TABLE)
                        ->where('id_usuario', (int) $account->id)->where('actor_usuario_id', $actorId)
                        ->where('event_type', 'ACCOUNT_CREATED')->exists();
                    $profileReadback = $connection->table(self::LIMITED_ACCOUNT_TABLE)
                        ->where('id_usuario', (int) $account->id)->where('created_by_usuario_id', $actorId)->exists();
                    if (!$auditReadback || !$profileReadback) throw new RuntimeException('limited_account_readback_failed');

                    return ['ok' => true, 'code' => 'created', 'identity_id' => (int) $link['identity_id'],
                        'account' => ['id' => (int) $account->id, 'name' => $employeeName,
                            'username' => $username, 'position' => 'Invitado · acceso limitado']];
                }, 3);
            });
        } catch (Throwable $exception) {
            $message = strtolower($exception->getMessage());
            if (str_contains($message, 'uq_remote03_identity_active_')) return ['ok' => false, 'code' => 'identity_conflict'];
            if (str_contains($message, 'username_lock')) return ['ok' => false, 'code' => 'concurrent_write_busy'];
            return ['ok' => false, 'code' => 'limited_account_write_unavailable'];
        }
    }

    private function persistLink(int $actorId, int $personalId, int $accountId, string $reason, ?int $remoteWorkplaceId): array
    {
        $reason = $this->normalizeReason($reason);
        if ($accountId < 1 || $reason === null || ($remoteWorkplaceId !== null && $remoteWorkplaceId < 0)) {
            return ['ok' => false, 'code' => 'invalid_input'];
        }
        $connection = Capsule::connection('default');

        try {
            return $connection->transaction(function () use ($actorId, $personalId, $accountId, $reason, $connection, $remoteWorkplaceId): array {
                $actor = $remoteWorkplaceId === null
                    ? $this->lockAuthorizedActor($actorId)
                    : $this->lockRemoteAuthorizedActor($actorId, $remoteWorkplaceId);
                if ($actor === null) return ['ok' => false, 'code' => 'permission_denied'];

                // Lock order is stable: actor, target account, then employee.
                $account = Usuario::query()->where('id', $accountId)->lockForUpdate()->first(['id', 'estatus', 'id_gas']);
                if ($account === null || (int) $account->estatus !== 0) {
                    return ['ok' => false, 'code' => 'account_unavailable'];
                }
                if ($remoteWorkplaceId !== null && $accountId === $actorId
                    && !ChecadorAccessService::isActiveSystemsDepartmentMember($actorId)) {
                    return ['ok' => false, 'code' => 'self_link_denied'];
                }
                $worker = $remoteWorkplaceId === null
                    ? $this->lockAuthorizedWorker($personalId, true)
                    : $this->lockRemoteWorker($personalId, $remoteWorkplaceId, true);
                if ($worker === null) return ['ok' => false, 'code' => 'worker_unavailable'];
                if ($remoteWorkplaceId !== 0 && (int) $account->id_gas !== (int) $worker->id_estacion) {
                    return ['ok' => false, 'code' => 'account_out_of_scope'];
                }
                if (!$this->schemaReady()) return ['ok' => false, 'code' => 'identity_schema_unavailable'];

                $existingUser = $connection->table(self::LINK_TABLE)->where('estado', 'ACTIVE')
                    ->where('id_usuario', $accountId)->lockForUpdate()->first();
                $existingWorker = $connection->table(self::LINK_TABLE)->where('estado', 'ACTIVE')
                    ->where('id_personal', $personalId)->lockForUpdate()->first();
                if ($existingUser !== null || $existingWorker !== null) {
                    if ($existingUser !== null && $existingWorker !== null
                        && (int) $existingUser->id === (int) $existingWorker->id
                        && (int) $existingUser->id_usuario === $accountId
                        && (int) $existingUser->id_personal === $personalId) {
                        return ['ok' => true, 'code' => 'already_linked', 'identity_id' => (int) $existingUser->id];
                    }
                    return ['ok' => false, 'code' => 'identity_conflict'];
                }

                $evidence = $remoteWorkplaceId === null
                    ? $this->authorizationEvidence($actorId, $actor->id_puesto)
                    : $this->remoteAuthorizationEvidence($actorId, $remoteWorkplaceId, $accountId);
                if ($evidence === null) return ['ok' => false, 'code' => 'permission_denied'];
                $now = $this->utcNow()->format('Y-m-d H:i:s.u');
                $identityId = (int) $connection->table(self::LINK_TABLE)->insertGetId([
                    'id_usuario' => $accountId,
                    'id_personal' => $personalId,
                    'valido_desde_utc' => $now,
                    'valido_hasta_utc' => null,
                    'estado' => 'ACTIVE',
                    'asignado_por_usuario_id' => $actorId,
                    'motivo' => $reason,
                    'autorizacion_json' => $evidence,
                    'creado_at_utc' => $now,
                ]);
                if ($identityId < 1
                    || !$connection->table(self::LINK_TABLE)->where('id', $identityId)
                        ->where('id_usuario', $accountId)->where('id_personal', $personalId)->where('estado', 'ACTIVE')->exists()
                    || !$connection->table(self::AUDIT_TABLE)->where('identity_id', $identityId)
                        ->where('event_type', 'LINK')->where('actor_usuario_id', $actorId)->exists()) {
                    throw new \RuntimeException('identity_readback_failed');
                }
                return ['ok' => true, 'code' => 'linked', 'identity_id' => $identityId];
            });
        } catch (Throwable $exception) {
            return ['ok' => false, 'code' => $this->isUniqueViolation($exception) ? 'identity_conflict' : 'identity_write_unavailable'];
        }
    }

    /** @return array{ok:bool,code:string} */
    public function revoke(int $actorId, int $personalId, int $identityId, string $reason): array
    {
        $reason = $this->normalizeReason($reason);
        if ($identityId < 1 || $reason === null) return ['ok' => false, 'code' => 'invalid_input'];
        $connection = Capsule::connection('default');
        try {
            return $connection->transaction(function () use ($actorId, $personalId, $identityId, $reason, $connection): array {
                $actor = $this->lockAuthorizedActor($actorId);
                if ($actor === null) return ['ok' => false, 'code' => 'permission_denied'];
                $worker = $this->lockAuthorizedWorker($personalId, false);
                if ($worker === null) return ['ok' => false, 'code' => 'worker_unavailable'];
                if (!$this->schemaReady()) return ['ok' => false, 'code' => 'identity_schema_unavailable'];

                $identity = $connection->table(self::LINK_TABLE)->where('id', $identityId)
                    ->where('id_personal', $personalId)->lockForUpdate()->first();
                if ($identity === null) return ['ok' => false, 'code' => 'identity_not_found'];
                if ((string) $identity->estado === 'REVOKED') return ['ok' => true, 'code' => 'already_revoked'];

                $evidence = $this->authorizationEvidence($actorId, $actor->id_puesto);
                if ($evidence === null) return ['ok' => false, 'code' => 'permission_denied'];
                $connection->table(self::LINK_TABLE)->where('id', $identityId)->update([
                    'estado' => 'REVOKED',
                    'revocado_por_usuario_id' => $actorId,
                    'revocado_at_utc' => $this->utcNow()->format('Y-m-d H:i:s.u'),
                    'motivo_revocacion' => $reason,
                    'autorizacion_revocacion_json' => $evidence,
                ]);
                return ['ok' => true, 'code' => 'revoked'];
            });
        } catch (Throwable) {
            return ['ok' => false, 'code' => 'identity_write_unavailable'];
        }
    }

    private function lockRemoteAuthorizedActor(int $actorId, int $workplaceId): ?Usuario
    {
        if ($actorId < 1 || $workplaceId < 0 || !Auth::check() || (int) Auth::id() !== $actorId) return null;
        try {
            $actor = Usuario::query()->where('id', $actorId)->where('estatus', 0)
                ->lockForUpdate()->first(['id', 'id_puesto']);
            if ($actor === null || (int) $actor->id_puesto < 1
                || ($workplaceId === 0
                    ? $this->remoteAuthorizationEvidence($actorId, 0) === null
                    : !(ChecadorAccessService::authorizeRemoteAttendance($workplaceId)['allowed'] ?? false))
                || $this->remoteAuthorizationEvidence($actorId, $workplaceId) === null) {
                return null;
            }
            return $actor;
        } catch (Throwable) {
            return null;
        }
    }

    private function remoteAuthorizationEvidence(int $actorId, int $workplaceId, ?int $targetAccountId = null): ?string
    {
        if ($actorId < 1 || $workplaceId < 0 || !Auth::check() || (int) Auth::id() !== $actorId) return null;
        try {
            $scope = ChecadorAccessService::authorizeRemoteAttendance($workplaceId > 0 ? $workplaceId : null);
            if (empty($scope['allowed'])) return null;
            $actor = Usuario::query()->where('id', $actorId)->where('estatus', 0)->first(['id', 'id_puesto']);
            if ($actor === null || (int) $actor->id_puesto < 1) return null;
            if ($workplaceId === 0 && (!ChecadorAccessService::isActiveSystemsDepartmentMember($actorId)
                || !ChecadorAccessService::hasCompleteConfiguredWorkplaceScope($scope))) return null;
            $decision = ChecadorV2PermissionService::resolveEffectiveGrantAt(
                $actorId,
                (int) $actor->id_puesto,
                ChecadorV2PermissionService::REMOTE_ATTENDANCE_MANAGE,
                $this->utcNow()
            );
            if (empty($decision['allowed']) || empty($decision['validity_supported'])) return null;
            $systemsPolicy = ChecadorAccessService::systemsDepartmentPolicy($actorId, $targetAccountId);
            return json_encode([
                'permission' => ChecadorV2PermissionService::REMOTE_ATTENDANCE_MANAGE,
                'actor_user_id' => $actorId,
                'position_id' => (int) $actor->id_puesto,
                'workplace_id' => $workplaceId > 0 ? $workplaceId : null,
                'scope_kind' => $workplaceId === 0 ? 'ALL_CONFIGURED_CHECADOR_LOCALITIES' : 'LOCALITY',
                'authorized_workplaces' => $workplaceId === 0
                    ? array_values(array_map(static fn(array $item): int => (int) $item['id'], $scope['workplaces'] ?? []))
                    : [$workplaceId],
                'principal_type' => $decision['principal_type'] ?? null,
                'principal_id' => $decision['principal_id'] ?? null,
                'grant_id' => $decision['grant_id'] ?? null,
                'authorization_policy' => $scope['policy_source'] ?? 'EFFECTIVE_CAPABILITY_GRANT',
                'policy_version' => $scope['policy_version'] ?? null,
                'actor_is_target_account' => !empty($systemsPolicy['allowed'])
                    && !empty($systemsPolicy['actor_is_target_account']),
                'valid_from_utc' => $decision['valid_from_utc'] ?? null,
                'valid_until_utc' => $decision['valid_until_utc'] ?? null,
                'checked_at_utc' => $decision['checked_at_utc'] ?? null,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }
    }

    /** Current and future windows remain attached to the old account until explicitly revoked. */
    private function blockingRemoteAuthorization($connection, int $identityId, string $now): ?object
    {
        if ($identityId < 1) return null;
        return $connection->table('op_rh_v2_portal_remote_attendance_authorizations')
            ->where('identity_id', $identityId)->where('estado', 'ACTIVE')
            ->where(static function ($query) use ($now): void {
                $query->whereNull('valido_hasta_utc')->orWhere('valido_hasta_utc', '>', $now);
            })
            ->lockForUpdate()->first(['id', 'workplace_id', 'valido_desde_utc', 'valido_hasta_utc']);
    }

    private function lockRemoteWorker(int $personalId, int $workplaceId, bool $activeOnly): ?RhPersonal
    {
        $worker = $this->remoteWorker($personalId, $workplaceId, $activeOnly);
        if ($worker === null) return null;
        try {
            $query = RhPersonal::query()->whereKey($personalId)->where('estado', 1);
            if (Capsule::connection('default')->transactionLevel() > 0) $query->lockForUpdate();
            $locked = $query->first(['id', 'id_estacion', 'estado']);
            if ($locked === null || (int) $locked->estado !== 1) return null;
            return $locked;
        } catch (Throwable) {
            return null;
        }
    }

    private function remoteWorker(int $personalId, int $workplaceId, bool $activeOnly): ?RhPersonal
    {
        if ($personalId < 1 || $workplaceId < 0) return null;
        try {
            $worker = RhPersonal::query()->whereKey($personalId)
                ->when($activeOnly, static fn($query) => $query->where('estado', 1))
                ->first(['id', 'id_estacion', 'estado']);
            if ($worker === null || (int) $worker->estado !== 1) return null;
            // Systems' department policy applies to explicit identity links
            // for active RH workers. Locality authorization remains mandatory
            // for every remote-attendance authorization or schedule action.
            if ($workplaceId === 0) return $worker;
            $now = $this->utcNow();
            $timezone = (new ChecadorWeeklyScheduleSqlReadService())->timezoneForDate(
                $workplaceId,
                $now->format('Y-m-d')
            );
            if (!is_string($timezone) || !ChecadorOperationalPeriod::isIanaTimezone($timezone)) return null;
            $localDate = ChecadorOperationalPeriod::currentLocalDate($timezone, $now);
            if (!is_string($localDate) || $localDate === '') return null;
            $roster = (new ChecadorAttendanceRosterService())->currentRoster($workplaceId, $localDate, $timezone, false);
            if (($roster['status'] ?? '') !== 'ready') return null;
            foreach ($roster['workers'] ?? [] as $candidate) {
                if ((int) ($candidate['worker_id'] ?? 0) === $personalId) return $worker;
            }
            return null;
        } catch (Throwable) {
            return null;
        }
    }

    private function authorizedActor(int $actorId): ?Usuario
    {
        if ($actorId < 1 || !Auth::check() || (int) Auth::id() !== $actorId) return null;
        try {
            $actor = Usuario::query()->where('id', $actorId)->where('estatus', 0)->first(['id', 'id_puesto']);
            $hr = ControlDocumentosPersonalService::getPermisos();
            if ($actor === null || (int) $actor->id_puesto < 1
                || empty($hr['puedeLeer']) || empty($hr['puedeEditar'])
                || $this->authorizationEvidence($actorId, $actor->id_puesto) === null) {
                return null;
            }
            return $actor;
        } catch (Throwable) {
            return null;
        }
    }

    private function lockAuthorizedActor(int $actorId): ?Usuario
    {
        if ($actorId < 1 || !Auth::check() || (int) Auth::id() !== $actorId) return null;
        $actor = Usuario::query()->where('id', $actorId)->where('estatus', 0)->lockForUpdate()->first(['id', 'id_puesto']);
        if ($actor === null) return null;
        $hr = ControlDocumentosPersonalService::getPermisos();
        if (empty($hr['puedeLeer']) || empty($hr['puedeEditar'])
            || $this->authorizationEvidence($actorId, $actor->id_puesto) === null) return null;
        return $actor;
    }

    /** Resolves an employee through the existing RH authorized scope and selected context. */
    private function authorizedWorker(int $personalId, bool $activeOnly): ?RhPersonal
    {
        if ($personalId < 1) return null;
        $worker = ControlDocumentosPersonalService::findAuthorizedPersonal($personalId);
        if ($worker === null) return null;
        if ($activeOnly && (int) ($worker->estado ?? 0) !== 1) return null;
        $context = ModuleStationService::getContext('control-documentos-personal');
        $station = (int) ($context['id_estacion'] ?? 0);
        $department = (int) ($context['id_depto'] ?? 0);
        if (($station > 0 && $department > 0)
            || (($station > 0 || $department > 0)
                && (int) $worker->id_estacion !== ($station > 0 ? $station : $department))) {
            return null;
        }
        return $worker;
    }

    private function lockAuthorizedWorker(int $personalId, bool $activeOnly): ?RhPersonal
    {
        $worker = $this->authorizedWorker($personalId, $activeOnly);
        if ($worker === null) return null;
        $allowed = ControlDocumentosPersonalService::getAllowedEstacionIds();
        $query = RhPersonal::query()->whereKey($personalId)->whereIn('id_estacion', $allowed);
        if ($activeOnly) $query->where('estado', 1);
        $locked = $query->lockForUpdate()->first(['id', 'id_estacion', 'estado']);
        if ($locked === null || (int) $locked->id_estacion !== (int) $worker->id_estacion) return null;
        return $locked;
    }

    /** Canonical temporal-grant resolver; evidence is stored with the association. */
    private function authorizationEvidence(int $actorId, int|string|null $positionId): ?string
    {
        if ($actorId < 1 || (int) $positionId < 1) return null;
        $decision = ChecadorV2PermissionService::resolveEffectiveGrantAt(
            $actorId,
            (int) $positionId,
            self::PERMISSION,
            $this->utcNow()
        );
            if (empty($decision['allowed']) || empty($decision['validity_supported'])) return null;
        try {
            return json_encode([
                'permission' => self::PERMISSION,
                'actor_user_id' => $actorId,
                'position_id' => (int) $positionId,
                'principal_type' => $decision['principal_type'] ?? null,
                'principal_id' => $decision['principal_id'] ?? null,
                'grant_id' => $decision['grant_id'] ?? null,
                'valid_from_utc' => $decision['valid_from_utc'] ?? null,
                'valid_until_utc' => $decision['valid_until_utc'] ?? null,
                'checked_at_utc' => $decision['checked_at_utc'] ?? null,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }
    }

    private function schemaReady(): bool
    {
        try {
            $connection = Capsule::connection('default');
            $schema = (string) $connection->getDatabaseName();
            $tables = $connection->table('information_schema.TABLES')
                ->where('TABLE_SCHEMA', $schema)
                ->whereIn('TABLE_NAME', [self::LINK_TABLE, self::AUDIT_TABLE])->count();
            if ($tables !== 2) return false;

            $requiredColumns = [
                self::LINK_TABLE => [
                    'id', 'id_usuario', 'id_personal', 'valido_desde_utc', 'valido_hasta_utc', 'estado',
                    'asignado_por_usuario_id', 'motivo', 'autorizacion_json', 'creado_at_utc',
                    'revocado_por_usuario_id', 'revocado_at_utc', 'motivo_revocacion',
                    'autorizacion_revocacion_json', 'active_user_key', 'active_worker_key',
                ],
                self::AUDIT_TABLE => [
                    'id', 'identity_id', 'event_type', 'actor_usuario_id', 'permission_key',
                    'authorization_json', 'motivo', 'before_json', 'after_json', 'created_at_utc',
                ],
            ];
            foreach ($requiredColumns as $table => $columns) {
                $found = $connection->table('information_schema.COLUMNS')->where('TABLE_SCHEMA', $schema)
                    ->where('TABLE_NAME', $table)->whereIn('COLUMN_NAME', $columns)->count();
                if ($found !== count($columns)) return false;
            }

            $expectedIndexes = ['uq_remote03_identity_active_user', 'uq_remote03_identity_active_worker'];
            $indexes = $connection->table('information_schema.STATISTICS')->where('TABLE_SCHEMA', $schema)
                ->where('TABLE_NAME', self::LINK_TABLE)->whereIn('INDEX_NAME', $expectedIndexes)
                ->where('NON_UNIQUE', 0)->distinct()->count('INDEX_NAME');
            if ($indexes !== count($expectedIndexes)) return false;

            $expectedForeignKeys = [
                'fk_remote03_identity_user', 'fk_remote03_identity_worker', 'fk_remote03_identity_assigned_by',
                'fk_remote03_identity_revoked_by', 'fk_remote03_identity_audit_identity', 'fk_remote03_identity_audit_actor',
            ];
            $foreignKeys = $connection->table('information_schema.TABLE_CONSTRAINTS')->where('CONSTRAINT_SCHEMA', $schema)
                ->where('CONSTRAINT_TYPE', 'FOREIGN KEY')->whereIn('CONSTRAINT_NAME', $expectedForeignKeys)
                ->distinct()->count('CONSTRAINT_NAME');
            if ($foreignKeys !== count($expectedForeignKeys)) return false;

            $expectedTriggers = [
                'trg_remote03_identity_before_insert' => [self::LINK_TABLE, 'BEFORE', 'INSERT', 'signal sqlstate'],
                'trg_remote03_identity_before_update' => [self::LINK_TABLE, 'BEFORE', 'UPDATE', 'revocación válida'],
                'trg_remote03_identity_before_delete' => [self::LINK_TABLE, 'BEFORE', 'DELETE', 'vínculos históricos no se eliminan'],
                'trg_remote03_identity_after_insert_audit' => [self::LINK_TABLE, 'AFTER', 'INSERT', self::AUDIT_TABLE],
                'trg_remote03_identity_after_update_audit' => [self::LINK_TABLE, 'AFTER', 'UPDATE', self::AUDIT_TABLE],
                'trg_remote03_identity_audit_before_update' => [self::AUDIT_TABLE, 'BEFORE', 'UPDATE', 'auditoría de identidad laboral es inmutable'],
                'trg_remote03_identity_audit_before_delete' => [self::AUDIT_TABLE, 'BEFORE', 'DELETE', 'auditoría de identidad laboral no se puede eliminar'],
            ];
            $triggers = $connection->table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA', $schema)
                ->whereIn('TRIGGER_NAME', array_keys($expectedTriggers))->get([
                    'TRIGGER_NAME', 'EVENT_OBJECT_TABLE', 'ACTION_TIMING', 'EVENT_MANIPULATION', 'ACTION_STATEMENT',
                ])->keyBy('TRIGGER_NAME');
            if ($triggers->count() !== count($expectedTriggers)) return false;
            foreach ($expectedTriggers as $name => [$table, $timing, $event, $fragment]) {
                $trigger = $triggers->get($name);
                $statement = strtolower(str_replace('`', '', (string) ($trigger->ACTION_STATEMENT ?? '')));
                if ($trigger === null
                    || (string) $trigger->EVENT_OBJECT_TABLE !== $table
                    || strtoupper((string) $trigger->ACTION_TIMING) !== $timing
                    || strtoupper((string) $trigger->EVENT_MANIPULATION) !== $event
                    || !str_contains($statement, strtolower($fragment))) {
                    return false;
                }
            }
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function limitedAccountSchemaReady(): bool
    {
        try {
            $connection = Capsule::connection('default');
            $schema = (string) $connection->getDatabaseName();
            $requiredColumns = [
                self::LIMITED_ACCOUNT_TABLE => ['id_usuario', 'profile_key', 'created_by_usuario_id', 'reason', 'authorization_json', 'created_at_utc'],
                self::LIMITED_ACCOUNT_AUDIT_TABLE => ['id', 'id_usuario', 'event_type', 'actor_usuario_id', 'reason', 'authorization_json', 'before_json', 'after_json', 'created_at_utc'],
            ];
            foreach ($requiredColumns as $table => $columns) {
                $actual = $connection->table('information_schema.COLUMNS')->where('TABLE_SCHEMA', $schema)
                    ->where('TABLE_NAME', $table)->whereIn('COLUMN_NAME', $columns)->count();
                if ($actual !== count($columns)) return false;
            }
            $birthDate = $connection->table('information_schema.COLUMNS')->where('TABLE_SCHEMA', $schema)
                ->where('TABLE_NAME', 'tb_usuarios')->where('COLUMN_NAME', 'fecha_nacimiento')
                ->first(['DATA_TYPE', 'IS_NULLABLE']);
            if ($birthDate === null || strtolower((string) $birthDate->DATA_TYPE) !== 'date'
                || strtoupper((string) $birthDate->IS_NULLABLE) !== 'YES') return false;
            $profileColumn = $connection->table('information_schema.COLUMNS')->where('TABLE_SCHEMA', $schema)
                ->where('TABLE_NAME', 'tb_usuarios')->where('COLUMN_NAME', 'portal_access_profile')
                ->first(['DATA_TYPE', 'COLUMN_TYPE', 'IS_NULLABLE', 'COLUMN_DEFAULT']);
            if ($profileColumn === null || strtolower((string) $profileColumn->DATA_TYPE) !== 'enum'
                || !str_contains((string) $profileColumn->COLUMN_TYPE, "'ATTENDANCE_LIMITED'")
                || !str_contains((string) $profileColumn->COLUMN_TYPE, "'STANDARD'")
                || strtoupper((string) $profileColumn->IS_NULLABLE) !== 'NO'
                || trim((string) $profileColumn->COLUMN_DEFAULT, "'\"") !== 'STANDARD') return false;

            $expected = [
                'trg_remote03_limited_account_before_insert' => [self::LIMITED_ACCOUNT_TABLE, 'BEFORE', 'INSERT', 'signal sqlstate'],
                'trg_remote03_limited_account_after_insert_audit' => [self::LIMITED_ACCOUNT_TABLE, 'AFTER', 'INSERT', self::LIMITED_ACCOUNT_AUDIT_TABLE],
                'trg_remote03_limited_account_before_update' => [self::LIMITED_ACCOUNT_TABLE, 'BEFORE', 'UPDATE', 'signal sqlstate'],
                'trg_remote03_limited_account_before_delete' => [self::LIMITED_ACCOUNT_TABLE, 'BEFORE', 'DELETE', 'signal sqlstate'],
                'trg_remote03_limited_audit_before_update' => [self::LIMITED_ACCOUNT_AUDIT_TABLE, 'BEFORE', 'UPDATE', 'signal sqlstate'],
                'trg_remote03_limited_audit_before_delete' => [self::LIMITED_ACCOUNT_AUDIT_TABLE, 'BEFORE', 'DELETE', 'signal sqlstate'],
                'trg_remote03_limited_user_profile_before_update' => ['tb_usuarios', 'BEFORE', 'UPDATE', 'portal_access_profile'],
            ];
            $triggers = $connection->table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA', $schema)
                ->whereIn('TRIGGER_NAME', array_keys($expected))->get([
                    'TRIGGER_NAME', 'EVENT_OBJECT_TABLE', 'ACTION_TIMING', 'EVENT_MANIPULATION', 'ACTION_STATEMENT',
                ])->keyBy('TRIGGER_NAME');
            if ($triggers->count() !== count($expected)) return false;
            foreach ($expected as $name => [$table, $timing, $event, $fragment]) {
                $trigger = $triggers->get($name);
                if ($trigger === null || (string) $trigger->EVENT_OBJECT_TABLE !== $table
                    || strtoupper((string) $trigger->ACTION_TIMING) !== $timing
                    || strtoupper((string) $trigger->EVENT_MANIPULATION) !== $event
                    || !str_contains(strtolower(str_replace('`', '', (string) $trigger->ACTION_STATEMENT)), strtolower($fragment))) return false;
            }
            $engineRows = $connection->table('information_schema.TABLES')->where('TABLE_SCHEMA', $schema)
                ->whereIn('TABLE_NAME', [self::LIMITED_ACCOUNT_TABLE, self::LIMITED_ACCOUNT_AUDIT_TABLE])
                ->where('ENGINE', 'InnoDB')->count();
            return $engineRows === 2;
        } catch (Throwable) {
            return false;
        }
    }

    private static function isValidCivilDate(string $date): bool
    {
        if (preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/D', $date, $parts) !== 1) return false;
        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private function telegramState(int $accountId): string
    {
        try {
            $accountIsActive = Usuario::query()->where('id', $accountId)->where('estatus', 0)->exists();
            if (!$accountIsActive) return 'unavailable';
            $hasTelegramRecord = TokenTelegram::query()->where('id_usuario', $accountId)->exists();
            if (!$hasTelegramRecord) return 'not_linked';
            return TokenTelegram::verifiedBindingForUser($accountId) !== null ? 'verified' : 'unverified';
        } catch (Throwable) {
            return 'unavailable';
        }
    }

    private function normalizeReason(string $reason): ?string
    {
        $reason = trim(preg_replace('/[\x00-\x1F\x7F]/u', ' ', $reason) ?? '');
        if (mb_strlen($reason, 'UTF-8') < 5 || mb_strlen($reason, 'UTF-8') > 500
            || preg_match('/(?:password|contrase(?:n|ñ)a|secret|secreto)\s*[:=]|\bBearer\s+[A-Za-z0-9._~-]{20,}|\b(?:pin|token)\s*[:=]\s*\S{4,}|\b[0-9]{6}\b|\b[a-f0-9]{32,}\b/i', $reason) === 1) {
            return null;
        }
        return $reason;
    }

    private function isUniqueViolation(Throwable $exception): bool
    {
        return (string) $exception->getCode() === '23000'
            || str_contains(strtolower($exception->getMessage()), 'uq_remote03_identity_active_');
    }

    private function utcNow(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
