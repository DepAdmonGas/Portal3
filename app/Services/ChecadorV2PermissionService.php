<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Capsule\Manager as Capsule;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Throwable;

/** Narrow module capabilities independent of the broad Biométricos ACL. */
final class ChecadorV2PermissionService
{
    public const SCHEDULE_READ = 'checador.programacion.leer';
    public const SCHEDULE_EDIT = 'checador.programacion.editar';
    public const TEMPLATE_ADMIN = 'checador.plantillas.administrar';
    public const STATION_TEMPLATE_ADMIN = 'checador.turnos.estacion.administrar';
    public const JOURNEY_READ = 'checador.jornadas.leer';
    public const ATTENDANCE_POLICY_READ = 'checador.configuracion.leer';
    public const ATTENDANCE_POLICY_INITIALIZE = 'checador.configuracion.asistencia.inicializar';
    public const ATTENDANCE_POLICY_EDIT = 'checador.configuracion.retardo_incidencias.editar';
    public const PERIOD_CONFIGURATION_EDIT = 'checador.periodicidad.configurar';
    public const INCIDENCE_AUTHORIZATION_EDIT = 'checador.configuracion.incidencias_autorizacion.editar';
    public const INCIDENCE_READ = 'checador.incidencias.leer';
    public const INCIDENCE_CREATE = 'checador.incidencias.crear';
    public const INCIDENCE_REVISE = 'checador.incidencias.corregir';
    public const INCIDENCE_APPROVE = 'checador.incidencias.autorizar';
    public const INCIDENCE_REJECT = 'checador.incidencias.rechazar';
    public const INCIDENCE_REVOKE = 'checador.incidencias.revocar';
    public const INCIDENCE_CONFIGURE = 'checador.incidencias.configurar';
    public const PORTAL_WORKER_IDENTITY_MANAGE = 'checador.identidad.trabajador.vincular';
    public const REMOTE_ATTENDANCE_TECHNICAL = 'checador.asistencia.remota.configuracion_tecnica';
    public const REMOTE_ATTENDANCE_MANAGE = 'checador.asistencia.remota.administrar';
    public const SYSTEMS_ADMIN_READ = 'checador.sistemas.consultar';
    public const READER_PROFILE_READ = 'checador.configuracion.lectores.leer';
    public const READER_PROFILE_EDIT = 'checador.configuracion.lectores.editar';
    public const POSITION_CATALOG_READ = 'checador.configuracion.puestos.leer';
    public const POSITION_CATALOG_EDIT = 'checador.configuracion.puestos.editar';
    public const DEVICE_READ = 'checador-v2-dispositivos.leer';
    public const DEVICE_LINK = 'checador.dispositivos.vincular';
    public const DEVICE_BIOMETRIC_ADMIN = 'checador.dispositivos.biometria.administrar';
    public const ADMIN_PIN_ISSUE = 'checador.admin_pin.emitir';
    public const ADMIN_PIN_REVOKE = 'checador.admin_pin.revocar';
    public const COMODINES_READ = 'checador.comodines.leer';
    public const COMODINES_REQUEST = 'checador.comodines.solicitar';
    public const COMODINES_APPROVE = 'checador.comodines.aprobar';
    public const COMODINES_CANCEL = 'checador.comodines.cancelar';

    /** Existing temporal checks apply to every eligible position. */
    private const COMMON_TEMPORAL_CAPABILITIES = [
        self::ATTENDANCE_POLICY_INITIALIZE,
        self::REMOTE_ATTENDANCE_TECHNICAL,
        self::INCIDENCE_READ,
        self::INCIDENCE_CREATE,
        self::INCIDENCE_REVISE,
        self::INCIDENCE_APPROVE,
        self::INCIDENCE_REJECT,
        self::INCIDENCE_REVOKE,
        self::INCIDENCE_CONFIGURE,
        self::INCIDENCE_AUTHORIZATION_EDIT,
        self::PORTAL_WORKER_IDENTITY_MANAGE,
        self::REMOTE_ATTENDANCE_MANAGE,
    ];

    /** Systems technical capabilities use the same grant catalog and require validity. */
    public const TEMPORAL_CAPABILITIES = [
        ...self::COMMON_TEMPORAL_CAPABILITIES,
        self::SCHEDULE_READ,
        self::SCHEDULE_EDIT,
        self::TEMPLATE_ADMIN,
        self::ATTENDANCE_POLICY_READ,
        self::PERIOD_CONFIGURATION_EDIT,
        self::SYSTEMS_ADMIN_READ,
        self::READER_PROFILE_READ,
        self::READER_PROFILE_EDIT,
        self::POSITION_CATALOG_READ,
        self::POSITION_CATALOG_EDIT,
        self::DEVICE_READ,
        self::DEVICE_LINK,
        self::DEVICE_BIOMETRIC_ADMIN,
    ];

    private const PERMISSIONS = [
        self::ATTENDANCE_POLICY_INITIALIZE,
        self::REMOTE_ATTENDANCE_TECHNICAL,
        self::SCHEDULE_READ, self::SCHEDULE_EDIT, self::TEMPLATE_ADMIN, self::STATION_TEMPLATE_ADMIN, self::JOURNEY_READ,
        self::ATTENDANCE_POLICY_READ, self::ATTENDANCE_POLICY_EDIT, self::INCIDENCE_AUTHORIZATION_EDIT,
        self::PERIOD_CONFIGURATION_EDIT,
        self::INCIDENCE_READ,
        self::INCIDENCE_CREATE, self::INCIDENCE_REVISE, self::INCIDENCE_APPROVE,
        self::INCIDENCE_REJECT, self::INCIDENCE_REVOKE, self::INCIDENCE_CONFIGURE,
        self::PORTAL_WORKER_IDENTITY_MANAGE,
        self::REMOTE_ATTENDANCE_MANAGE,
        self::SYSTEMS_ADMIN_READ,
        self::READER_PROFILE_READ, self::READER_PROFILE_EDIT,
        self::POSITION_CATALOG_READ, self::POSITION_CATALOG_EDIT,
        self::DEVICE_READ, self::DEVICE_LINK, self::DEVICE_BIOMETRIC_ADMIN,
        self::ADMIN_PIN_ISSUE, self::ADMIN_PIN_REVOKE,
        self::COMODINES_READ, self::COMODINES_REQUEST, self::COMODINES_APPROVE, self::COMODINES_CANCEL,
    ];

    public static function isWorkplaceScopedTechnicalGrant(string $permission): bool
    {
        return in_array($permission, [self::REMOTE_ATTENDANCE_TECHNICAL, self::ATTENDANCE_POLICY_INITIALIZE], true);
    }

    public static function allows(int $userId, int $positionId, string $permission): bool
    {
        if ($userId < 1 || $positionId < 1 || !in_array($permission, self::PERMISSIONS, true)) {
            return false;
        }

        if (in_array($permission, self::temporalCapabilitiesForPosition($positionId), true)) {
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            return !empty(self::resolveEffectiveGrantAt($userId, $positionId, $permission, $now)['allowed']);
        }

        try {
            $userGrant = Capsule::table('op_rh_v2_permission_grants')
                ->where('permission_key', $permission)
                ->where('principal_type', 'USER')
                ->where('principal_id', $userId)
                ->first();
            if ($userGrant !== null) {
                return self::effectiveGrantDecision([
                    'active' => (int) ($userGrant->active ?? 0),
                    'granted' => (int) ($userGrant->granted ?? 0),
                ], null);
            }

            $positionGrant = Capsule::table('op_rh_v2_permission_grants')
                ->where('permission_key', $permission)
                ->where('principal_type', 'POSITION')
                ->where('principal_id', $positionId)
                ->first();
            return self::effectiveGrantDecision(null, $positionGrant === null ? null : [
                'active' => (int) ($positionGrant->active ?? 0),
                'granted' => (int) ($positionGrant->granted ?? 0),
            ]);
        } catch (Throwable) {
            return false;
        }
    }

    /** @return list<string> */
    public static function temporalCapabilitiesForPosition(int $positionId): array
    {
        return $positionId === ChecadorAccessService::SYSTEMS_PUESTO_ID
            ? self::TEMPORAL_CAPABILITIES
            : self::COMMON_TEMPORAL_CAPABILITIES;
    }

    /**
     * Resolve an effective direct-user-or-position grant with the same
     * user-over-position precedence as allows(), including temporal windows
     * when the installed grant schema provides them. The evaluation instant
     * must be created by a trusted server-side caller, never from a request.
     * In an existing transaction, lock the selected grant row until commit so
     * a later M06 write can revalidate against the same grant state.
     *
     * @return array{allowed:bool,reason:string,permission:string,principal_type:?string,principal_id:?int,grant_id:?int,valid_from_utc:?string,valid_until_utc:?string,checked_at_utc:string,validity_supported:bool}
     */
    public static function resolveEffectiveGrantAt(
        int $userId,
        int $positionId,
        string $permission,
        DateTimeInterface $serverEvaluationTime
    ): array {
        $at = DateTimeImmutable::createFromInterface($serverEvaluationTime)->setTimezone(new DateTimeZone('UTC'));
        $base = [
            'allowed' => false,
            'reason' => 'grant_unavailable',
            'permission' => $permission,
            'principal_type' => null,
            'principal_id' => null,
            'grant_id' => null,
            'workplace_id' => null,
            'valid_from_utc' => null,
            'valid_until_utc' => null,
            'checked_at_utc' => $at->format('Y-m-d H:i:s.u'),
            'validity_supported' => false,
        ];
        if ($userId < 1 || $positionId < 1 || !in_array($permission, self::PERMISSIONS, true)) {
            return array_replace($base, ['reason' => 'invalid_permission_context']);
        }

        try {
            $table = 'op_rh_v2_permission_grants';
            $validityColumns = Capsule::connection()->select(
                'SELECT COLUMN_NAME, LOWER(DATA_TYPE) AS data_type, DATETIME_PRECISION AS datetime_precision '
                . 'FROM INFORMATION_SCHEMA.COLUMNS '
                . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? '
                . 'AND COLUMN_NAME IN (?, ?)',
                [$table, 'valid_from_utc', 'valid_until_utc']
            );
            $validitySchema = [];
            foreach ($validityColumns as $column) {
                $validitySchema[(string) $column->COLUMN_NAME] = [
                    'data_type' => (string) $column->data_type,
                    'precision' => $column->datetime_precision === null ? null : (int) $column->datetime_precision,
                ];
            }
            $hasValidFrom = isset($validitySchema['valid_from_utc']);
            $hasValidUntil = isset($validitySchema['valid_until_utc']);
            if ($hasValidFrom !== $hasValidUntil) {
                return array_replace($base, ['reason' => 'grant_schema_unavailable']);
            }
            $validitySupported = $hasValidFrom && $hasValidUntil;
            if (!$validitySupported) {
                return array_replace($base, ['reason' => 'grant_validity_unavailable']);
            }
            foreach (['valid_from_utc', 'valid_until_utc'] as $columnName) {
                if ($validitySchema[$columnName]['data_type'] !== 'datetime'
                    || $validitySchema[$columnName]['precision'] !== 6) {
                    return array_replace($base, ['reason' => 'grant_schema_unavailable']);
                }
            }
            $lock = Capsule::connection()->transactionLevel() > 0;

            $userQuery = Capsule::table($table)->where('permission_key', $permission)
                ->where('principal_type', 'USER')->where('principal_id', $userId);
            if ($lock) $userQuery->lockForUpdate();
            $grant = $userQuery->first();
            $principalType = 'USER';
            $principalId = $userId;
            if ($grant === null) {
                $positionQuery = Capsule::table($table)->where('permission_key', $permission)
                    ->where('principal_type', 'POSITION')->where('principal_id', $positionId);
                if ($lock) $positionQuery->lockForUpdate();
                $grant = $positionQuery->first();
                $principalType = 'POSITION';
                $principalId = $positionId;
            }
            if ($grant === null) {
                return array_replace($base, [
                    'reason' => 'grant_missing',
                    'validity_supported' => $validitySupported,
                ]);
            }

            $from = $validitySupported && $grant->valid_from_utc !== null
                ? (string) $grant->valid_from_utc : null;
            $until = $validitySupported && $grant->valid_until_utc !== null
                ? (string) $grant->valid_until_utc : null;
            $row = [
                'principal_type' => $principalType,
                'principal_id' => $principalId,
                'grant_id' => (int) $grant->id,
                'workplace_id' => isset($grant->technical_workplace_id) ? (int) $grant->technical_workplace_id : null,
                'valid_from_utc' => $from,
                'valid_until_utc' => $until,
                'validity_supported' => $validitySupported,
            ];
            if ((int) ($grant->active ?? 0) !== 1) {
                return array_replace($base, $row, ['reason' => 'grant_inactive']);
            }
            if ((int) ($grant->granted ?? 0) !== 1) {
                return array_replace($base, $row, ['reason' => 'grant_denied']);
            }
            if ($validitySupported && $from !== null
                && new DateTimeImmutable($from, new DateTimeZone('UTC')) > $at) {
                return array_replace($base, $row, ['reason' => 'grant_not_yet_valid']);
            }
            if ($validitySupported && $until !== null
                && new DateTimeImmutable($until, new DateTimeZone('UTC')) <= $at) {
                return array_replace($base, $row, ['reason' => 'grant_expired']);
            }

            if (self::isWorkplaceScopedTechnicalGrant($permission)
                && ($principalType !== 'USER' || $positionId !== ChecadorAccessService::SYSTEMS_PUESTO_ID
                    || ($row['workplace_id'] ?? 0) < 1 || $from === null || $until === null)) {
                return array_replace($base, $row, ['reason' => 'technical_workplace_required']);
            }

            return array_replace($base, $row, ['allowed' => true, 'reason' => 'grant_allowed']);
        } catch (Throwable) {
            return $base;
        }
    }

    /** Comodines is Dirección-only and uses Portal3's institutional grants. */
    public static function allowsComodines(int $userId, int $positionId, string $permission): bool
    {
        if ($positionId !== 13 || !in_array($permission, [
            self::COMODINES_READ,
            self::COMODINES_REQUEST,
            self::COMODINES_APPROVE,
            self::COMODINES_CANCEL,
        ], true)) {
            return false;
        }

        return self::allows($userId, $positionId, $permission);
    }

    /** A direct user row, including a revocation, takes precedence over the position grant. */
    public static function effectiveGrantDecision(?array $userGrant, ?array $positionGrant): bool
    {
        $grant = $userGrant ?? $positionGrant;
        return $grant !== null && (int) ($grant['active'] ?? 0) === 1 && (int) ($grant['granted'] ?? 0) === 1;
    }
}
