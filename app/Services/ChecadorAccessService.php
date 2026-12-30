<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Models\Estacion;
use App\Models\ModuloConfig;
use App\Models\ModuloDptoOperativo;
use App\Models\ModuloSubDptoOperativo;
use App\Models\MultiestacionUsuario;
use App\Models\Operativo\RhLocalidad;
use App\Models\Usuario;
use Illuminate\Database\Capsule\Manager as Capsule;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/** Authorization boundary for the Checador V2 shell only. */
final class ChecadorAccessService
{
    public const MODULE_KEY = 'checador';
    public const INCIDENCE_MODULE_KEY = 'checador-v2-incidencias';
    public const RESOLUTION_MODULE_KEY = 'checador-v2-incidencias-resolucion';
    public const AUTHORIZATION_MODULE_KEY = 'checador-v2-incidencias-autorizacion';
    public const ADJUSTMENT_MODULE_KEY = 'checador-v2-ajustes';
    public const TEMPORARY_ACCESS_MODULE_KEY = 'acceso-temporal';
    private const PARENT_KEY = 'recursos-humanos';
    private const ENCARGADO_PUESTO_ID = 6;
    private const ASISTENTE_ADMINISTRATIVO_PUESTO_ID = 7;
    private const DIRECCION_OPERACIONES_PUESTO_ID = 13;
    public const SYSTEMS_PUESTO_ID = 25;
    private const PALO_SOLO_LOCALITY_ID = 2;
    public const AUTOLAVADO_LOCALITY_ID = 9;
    public const SYSTEMS_REMOTE_POLICY_VERSION = 'SYSTEMS_REMOTE_ATTENDANCE_V1';
    private const SYSTEMS_TECHNICAL_CAPABILITIES = [
        ChecadorV2PermissionService::ATTENDANCE_POLICY_INITIALIZE,
        ChecadorV2PermissionService::SCHEDULE_READ,
        ChecadorV2PermissionService::SCHEDULE_EDIT,
        ChecadorV2PermissionService::TEMPLATE_ADMIN,
        ChecadorV2PermissionService::ATTENDANCE_POLICY_READ,
        ChecadorV2PermissionService::PERIOD_CONFIGURATION_EDIT,
        ChecadorV2PermissionService::READER_PROFILE_READ,
        ChecadorV2PermissionService::READER_PROFILE_EDIT,
        ChecadorV2PermissionService::POSITION_CATALOG_READ,
        ChecadorV2PermissionService::POSITION_CATALOG_EDIT,
        ChecadorV2PermissionService::DEVICE_READ,
        ChecadorV2PermissionService::DEVICE_LINK,
        ChecadorV2PermissionService::DEVICE_BIOMETRIC_ADMIN,
    ];

    /**
     * Resolve Department Systems membership through Portal3's canonical
     * tb_usuarios.id_puesto → active tb_puestos record. Position IDs and user
     * identities are deliberately not embedded in this policy.
     *
     * @return array{allowed:bool,policy_source:string,policy_version:string,position_id?:int,position_name?:string,actor_is_target_account:bool}
     */
    public static function systemsDepartmentPolicy(int $userId, ?int $targetAccountId = null): array
    {
        $denied = [
            'allowed' => false,
            'policy_source' => 'PORTAL3_POSITION_DEPARTMENT',
            'policy_version' => self::SYSTEMS_REMOTE_POLICY_VERSION,
            'actor_is_target_account' => $targetAccountId !== null && $userId === $targetAccountId,
        ];
        if ($userId < 1) return $denied;

        try {
            $row = \Illuminate\Database\Capsule\Manager::connection('default')->table('tb_usuarios as u')
                ->join('tb_puestos as p', 'p.id', '=', 'u.id_puesto')
                ->where('u.id', $userId)->where('u.estatus', 0)->where('p.estatus', 0)
                ->first(['p.id as position_id', 'p.tipo_puesto as position_name']);
            $positionName = trim((string) ($row->position_name ?? ''));
            if ($row === null || !self::isSystemsDepartmentPositionName($positionName)) return $denied;

            return [
                'allowed' => true,
                'policy_source' => 'SYSTEMS_DEPARTMENT',
                'policy_version' => self::SYSTEMS_REMOTE_POLICY_VERSION,
                'position_id' => (int) $row->position_id,
                'position_name' => $positionName,
                'actor_is_target_account' => $targetAccountId !== null && $userId === $targetAccountId,
            ];
        } catch (Throwable) {
            return $denied;
        }
    }

    public static function isActiveSystemsDepartmentMember(int $userId): bool
    {
        return !empty(self::systemsDepartmentPolicy($userId)['allowed']);
    }

    private static function isSystemsDepartmentPositionName(string $positionName): bool
    {
        $normalized = mb_strtolower(trim($positionName), 'UTF-8');
        $normalized = strtr($normalized, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        ]);
        $normalized = preg_replace('/[^a-z0-9]+/', '', $normalized) ?? '';
        return in_array($normalized, ['sistemas', 'departamentosistemas', 'departamentodesistemas'], true);
    }

    /**
     * Whether the canonical locality is explicitly configured as a Checador
     * department. This classifies a department catalog entry; authorization
     * for the current user remains enforced separately by authorize().
     */
    public static function isDepartmentLocality(int $localityId): bool
    {
        if ($localityId < 1) {
            return false;
        }

        try {
            $moduleConfig = ModuloConfig::query()
                ->where('modulo_key', self::MODULE_KEY)
                ->where('activo', 1)
                ->first();
            if (!$moduleConfig
                || (string) $moduleConfig->tipo !== 'stations_and_departments'
                || (string) $moduleConfig->tipo_departamento !== 'localidades'
                || (bool) $moduleConfig->allow_all) {
                return false;
            }

            $supportedDepartmentIds = self::positiveIdList($moduleConfig->departamentos_soportados);
            return $supportedDepartmentIds !== null
                && in_array($localityId, $supportedDepartmentIds, true)
                && RhLocalidad::query()->whereKey($localityId)->exists();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Resolve menu grant and server-authorized workplace scope. No client
     * station value is used to derive or expand the scope.
     *
     * @return array{allowed: bool, reason: string, workplaces: array<int, array{id:int,nombre:string}>, station_workplaces?:array<int,array{id:int,nombre:string}>, department_workplaces?:array<int,array{id:int,nombre:string}>, position_id?:int}
     */
    public static function authorize(?int $requestedLocalityId = null): array
    {
        try {
            $authenticatedUser = Auth::user();
            if (!$authenticatedUser || !Auth::check()) {
                return self::scopeDenied('unauthenticated');
            }
            // Reload the authenticated identity from the database on every
            // authorization check. In particular, Checador must not trust a
            // stale session station or a multi-station UI context.
            $userQuery = Usuario::query()->where('id', (int) $authenticatedUser->id)->where('estatus', 0);
            if (\Illuminate\Database\Capsule\Manager::connection()->transactionLevel() > 0) {
                $userQuery->lockForUpdate();
            }
            $user = $userQuery->first();
            if (!$user) {
                return self::scopeDenied('inactive_user');
            }
            return self::authorizeActiveUser($user, $requestedLocalityId);
        } catch (Throwable) {
            return self::scopeDenied('authorization_lookup_failed');
        }
    }

    /**
     * Read-only Checador entry for an active Systems user whose effective
     * Portal3 Recursos Humanos/Checador ACL is enabled. Localities must also
     * be in both the active Checador selector and an explicit multi-station
     * allowlist. Operation-specific writes keep their separate capabilities.
     *
     * @return array<string,mixed>
     */
    public static function authorizeSystemsAdministrativeRead(?int $requestedLocalityId = null): array
    {
        if ($requestedLocalityId !== null && $requestedLocalityId < 1) {
            return self::scopeDenied('invalid_station_selection');
        }

        try {
            $authenticatedUser = Auth::user();
            if (!$authenticatedUser || !Auth::check()) return self::scopeDenied('unauthenticated');

            $user = Usuario::query()->where('id', (int) $authenticatedUser->id)
                ->where('estatus', 0)->first(['id', 'id_puesto']);
            if ($user === null) return self::scopeDenied('inactive_user');
            $positionId = (int) ($user->id_puesto ?? 0);
            if ($positionId !== self::SYSTEMS_PUESTO_ID
                || !Capsule::connection('default')->table('tb_puestos')
                    ->where('id', $positionId)->where('estatus', 0)->exists()) {
                return self::scopeDenied('systems_position_required');
            }

            $parentQuery = ModuloDptoOperativo::query()->where('clave', self::PARENT_KEY)->where('activo', 1);
            if ($parentQuery->count() !== 1) return self::scopeDenied('parent_module_unavailable');
            $parentId = (int) $parentQuery->value('id');
            $submoduleQuery = ModuloSubDptoOperativo::query()->where('id_modulo', $parentId)
                ->where('clave', self::MODULE_KEY)->where('activo', 1);
            if ($submoduleQuery->count() !== 1) return self::scopeDenied('submodule_unavailable');

            // Reuse Portal3's effective USER-over-POSITION resolver. A direct
            // individual configuration remains authoritative for this user;
            // missing/denied parent or Checador submodule access fails closed.
            $parentAccess = ModuloDptoOperativoService::getPermiso((int) $user->id, self::PARENT_KEY);
            if ((int) ($parentAccess['id_modulo'] ?? 0) !== $parentId
                || (int) ($parentAccess['leer'] ?? 0) !== 1) {
                return self::scopeDenied('parent_module_denied');
            }
            $hasEffectiveChecadorSubmodule = false;
            foreach (($parentAccess['submenus'] ?? []) as $submenu) {
                if (is_array($submenu) && (string) ($submenu['clave'] ?? '') === self::MODULE_KEY) {
                    $hasEffectiveChecadorSubmodule = true;
                    break;
                }
            }
            if (!$hasEffectiveChecadorSubmodule) return self::scopeDenied('submodule_denied');

            $moduleConfigQuery = ModuloConfig::query()->where('modulo_key', self::MODULE_KEY)->where('activo', 1);
            if ($moduleConfigQuery->count() !== 1) return self::scopeDenied('station_configuration_missing');
            $moduleConfig = $moduleConfigQuery->first();
            if ($moduleConfig === null || (bool) $moduleConfig->allow_all) {
                return self::scopeDenied('station_configuration_invalid');
            }
            $configType = (string) $moduleConfig->tipo;
            $departmentType = (string) $moduleConfig->tipo_departamento;
            $supportsLocalityDepartments = $configType === 'stations_and_departments'
                && $departmentType === 'localidades';
            if (!$supportsLocalityDepartments && !($configType === 'stations_only' && $departmentType === 'puestos')) {
                return self::scopeDenied('station_configuration_invalid');
            }

            $userScopeCount = MultiestacionUsuario::query()->where('id_usuario', (int) $user->id)
                ->where('activo', 1)->count();
            $positionScopeCount = \App\Models\MultiestacionPuesto::query()->where('id_puesto', $positionId)
                ->where('activo', 1)->count();
            if ($userScopeCount > 1 || $positionScopeCount > 1) {
                return self::scopeDenied('multi_station_scope_ambiguous');
            }
            $multiStation = MultiestacionService::getConfig($user);
            if ($multiStation === null) return self::scopeDenied('multi_station_scope_missing');

            // The selector keeps station IDs and department locality IDs in separate lists.
            // A wildcard in Multiestación does not grant Checador scope.
            $supportedStationIds = self::positiveIdList($moduleConfig->estaciones_soportadas) ?? [];
            $explicitStationIds = self::positiveIdList($multiStation['estaciones']) ?? [];
            $candidateStationIds = array_values(array_intersect($supportedStationIds, $explicitStationIds));
            $activeStationIds = Estacion::query()->whereIn('id', $candidateStationIds)->where('estatus', 0)
                ->orderBy('id')->pluck('id')->map(static fn($id): int => (int) $id)->all();
            $stationWorkplaces = self::mapStationIdsToUniqueLocalities($activeStationIds);
            if (count($stationWorkplaces) !== count($activeStationIds)) {
                return self::scopeDenied('station_mapping_unavailable');
            }

            $departmentWorkplaces = [];
            if ($supportsLocalityDepartments) {
                $departmentIds = array_intersect(
                    self::positiveIdList($moduleConfig->departamentos_soportados) ?? [],
                    self::positiveIdList($multiStation['departamentos_localidades']) ?? []
                );
                if ($departmentIds !== []) {
                    $configured = self::configuredWorkplaceScope();
                    if (empty($configured['allowed'])) return self::scopeDenied('station_configuration_invalid');
                    $departmentWorkplaces = array_values(array_filter(
                        $configured['department_workplaces'],
                        static fn(array $place): bool => in_array($place['id'], $departmentIds, true)
                    ));
                }
            }
            $workplaces = self::mergeWorkplaceGroups($stationWorkplaces, $departmentWorkplaces);
            if ($workplaces === []) return self::scopeDenied('empty_authorized_locality_scope');
            if ($requestedLocalityId !== null) {
                $matches = static fn(array $place): bool => $place['id'] === $requestedLocalityId;
                $workplaces = array_values(array_filter($workplaces, $matches));
                if ($workplaces === []) return self::scopeDenied('requested_station_out_of_scope');
                $stationWorkplaces = array_values(array_filter($stationWorkplaces, $matches));
                $departmentWorkplaces = array_values(array_filter($departmentWorkplaces, $matches));
            }

            return [
                'allowed' => true,
                'reason' => 'authorized_systems_administrative_read',
                'policy_source' => 'PORTAL3_EFFECTIVE_RH_CHECADOR_ACL_AND_EXPLICIT_MULTI_STATION_SCOPE',
                'policy_version' => 'PROD_SYS_05_PORTAL_ACL_V1',
                'module_permissions' => $parentAccess,
                'read_only' => true,
                'position_id' => $positionId,
                'workplaces' => $workplaces,
                'station_workplaces' => $stationWorkplaces,
                'department_workplaces' => $departmentWorkplaces,
                'descargar' => false,
            ];
        } catch (Throwable) {
            return self::scopeDenied('systems_read_authorization_lookup_failed');
        }
    }

    /**
     * Resolve a time-bounded technical capability for
     * an authorized Systems account and locality. The module ACL and the
     * operation-specific grant must both permit the action.
     *
     * @return array<string,mixed>
     */
    public static function authorizeSystemsTechnicalCapability(?int $requestedLocalityId, string $permission): array
    {
        if (!in_array($permission, self::SYSTEMS_TECHNICAL_CAPABILITIES, true)) {
            return self::scopeDenied('systems_technical_capability_not_allowed');
        }
        if (in_array($permission, [
            ChecadorV2PermissionService::SCHEDULE_EDIT,
            ChecadorV2PermissionService::READER_PROFILE_EDIT,
            ChecadorV2PermissionService::POSITION_CATALOG_EDIT,
        ], true)) {
            $readPermission = match ($permission) {
                ChecadorV2PermissionService::SCHEDULE_EDIT => ChecadorV2PermissionService::SCHEDULE_READ,
                ChecadorV2PermissionService::POSITION_CATALOG_EDIT => ChecadorV2PermissionService::POSITION_CATALOG_READ,
                default => ChecadorV2PermissionService::READER_PROFILE_READ,
            };
            if (empty(self::authorizeSystemsTechnicalCapability($requestedLocalityId, $readPermission)['allowed'])) {
                return self::scopeDenied('systems_technical_read_permission_required');
            }
        }
        $scope = self::authorizeSystemsAdministrativeRead($requestedLocalityId);
        if (empty($scope['allowed'])) return $scope;

        $scope['workplaces'] = $scope['station_workplaces'];
        $scope['department_workplaces'] = [];
        if ($scope['workplaces'] === []) return self::scopeDenied('systems_technical_station_required');

        try {
            $authenticatedUser = Auth::user();
            if (!$authenticatedUser || !Auth::check()) return self::scopeDenied('unauthenticated');
            $user = Usuario::query()->where('id', (int) $authenticatedUser->id)
                ->where('estatus', 0)->first(['id', 'id_puesto']);
            if ($user === null || (int) ($user->id_puesto ?? 0) !== self::SYSTEMS_PUESTO_ID) {
                return self::scopeDenied('systems_position_required');
            }
            $grant = ChecadorV2PermissionService::resolveEffectiveGrantAt(
                (int) $user->id,
                self::SYSTEMS_PUESTO_ID,
                $permission,
                new DateTimeImmutable('now', new DateTimeZone('UTC'))
            );
            if (empty($grant['allowed']) || empty($grant['validity_supported'])
                || !is_string($grant['valid_from_utc'] ?? null)
                || trim((string) $grant['valid_from_utc']) === ''
                || !in_array($grant['principal_type'] ?? null, ['USER', 'POSITION'], true)) {
                return self::scopeDenied('systems_technical_capability_denied');
            }

            $canWrite = in_array($permission, [
                ChecadorV2PermissionService::ATTENDANCE_POLICY_INITIALIZE,
                ChecadorV2PermissionService::SCHEDULE_EDIT,
                ChecadorV2PermissionService::PERIOD_CONFIGURATION_EDIT,
                ChecadorV2PermissionService::TEMPLATE_ADMIN,
                ChecadorV2PermissionService::READER_PROFILE_EDIT,
                ChecadorV2PermissionService::POSITION_CATALOG_EDIT,
                ChecadorV2PermissionService::DEVICE_LINK,
                ChecadorV2PermissionService::DEVICE_BIOMETRIC_ADMIN,
            ], true);
            if ($canWrite && (int) ($scope['module_permissions']['editar'] ?? 0) !== 1) {
                return self::scopeDenied('parent_module_edit_denied');
            }
            if (in_array($permission, [
                ChecadorV2PermissionService::POSITION_CATALOG_READ,
                ChecadorV2PermissionService::POSITION_CATALOG_EDIT,
            ], true) && $grant['principal_type'] !== 'USER') {
                return self::scopeDenied('systems_technical_capability_denied');
            }

            return array_replace($scope, [
                'reason' => 'authorized_systems_technical_capability',
                'policy_source' => 'PORTAL3_ACL_AND_EFFECTIVE_TECHNICAL_CAPABILITY',
                'capability' => $permission,
                'capability_grant_id' => $grant['grant_id'] ?? null,
                'capability_principal_type' => $grant['principal_type'] ?? null,
                'capability_workplace_id' => $grant['workplace_id'] ?? null,
                'capability_valid_from_utc' => $grant['valid_from_utc'] ?? null,
                'capability_valid_until_utc' => $grant['valid_until_utc'] ?? null,
                'read_only' => !$canWrite,
                'descargar' => false,
            ]);
        } catch (Throwable) {
            return self::scopeDenied('systems_technical_authorization_lookup_failed');
        }
    }

    /** Existing Checador access plus the separately gated Systems read surfaces. */
    public static function authorizeAdministrativeConsultation(
        ?int $requestedLocalityId = null,
        string $surface = 'entry'
    ): array {
        if (!in_array($surface, ['entry', 'daily-attendance', 'module-context'], true)) {
            return self::scopeDenied('read_surface_not_allowed');
        }

        return (int) (Auth::user()?->id_puesto ?? 0) === self::SYSTEMS_PUESTO_ID
            ? self::authorizeSystemsAdministrativeRead($requestedLocalityId)
            : self::authorize($requestedLocalityId);
    }

    /**
     * Resolve locality scope after checking the effective remote capability.
     * Systems uses its institutional Checador ACL and explicit Multiestación.
     */
    public static function authorizeRemoteAttendance(?int $requestedLocalityId = null): array
    {
        try {
            $authenticatedUser = Auth::user();
            if (!$authenticatedUser || !Auth::check()) return self::scopeDenied('unauthenticated');
            $userQuery = Usuario::query()->where('id', (int) $authenticatedUser->id)->where('estatus', 0);
            if (\Illuminate\Database\Capsule\Manager::connection()->transactionLevel() > 0) $userQuery->lockForUpdate();
            $user = $userQuery->first();
            if ($user === null) return self::scopeDenied('inactive_user');

            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $grant = ChecadorV2PermissionService::resolveEffectiveGrantAt(
                (int) $user->id,
                (int) ($user->id_puesto ?? 0),
                ChecadorV2PermissionService::REMOTE_ATTENDANCE_MANAGE,
                $now
            );
            $systems = (int) ($user->id_puesto ?? 0) === self::SYSTEMS_PUESTO_ID;
            if (empty($grant['allowed']) && $systems) {
                $grant = ChecadorV2PermissionService::resolveEffectiveGrantAt(
                    (int) $user->id,
                    self::SYSTEMS_PUESTO_ID,
                    ChecadorV2PermissionService::REMOTE_ATTENDANCE_TECHNICAL,
                    $now
                );
                if (($grant['principal_type'] ?? null) !== 'USER' || empty($grant['valid_from_utc'])) {
                    return self::scopeDenied('remote_attendance_capability_denied');
                }
            }
            if (empty($grant['allowed']) || empty($grant['validity_supported'])) {
                return self::scopeDenied('remote_attendance_capability_denied');
            }

            $scope = $systems
                ? self::authorizeSystemsRemoteAttendance($user, $requestedLocalityId, $grant)
                : self::authorizeActiveUser($user, $requestedLocalityId, false);
            return $scope + ['remote_grant' => $grant];
        } catch (Throwable) {
            return self::scopeDenied('remote_attendance_authorization_lookup_failed');
        }
    }

    /**
     * Systems remote administration uses the institutional Checador ACL and
     * the explicit station/department scope after checking the effective grant.
     *
     * @return array<string, mixed>
     */
    private static function authorizeSystemsRemoteAttendance(Usuario $user, ?int $requestedLocalityId, array $grant): array
    {
        if (empty(self::systemsDepartmentPolicy((int) $user->id)['allowed'])) {
            return self::scopeDenied('systems_position_unavailable');
        }

        $systemsAccess = (new ChecadorPermissionGrantAdminService())->actorAccess(
            (int) $user->id,
            ChecadorPermissionGrantAdminService::CONTEXT_SYSTEMS_REMOTE
        );
        if (empty($systemsAccess['can_read']) || empty($systemsAccess['can_write'])) {
            return self::scopeDenied('systems_capability_admin_denied');
        }

        $workplaces = $systemsAccess['workplaces'];
        $stationWorkplaces = $systemsAccess['station_workplaces'];
        $departmentWorkplaces = $systemsAccess['department_workplaces'];
        $technicalOnly = $grant['permission'] === ChecadorV2PermissionService::REMOTE_ATTENDANCE_TECHNICAL;
        if ($technicalOnly) {
            $approvedLocality = (int) ($grant['workplace_id'] ?? 0);
            if (self::resolveActiveStationIdForLocality($approvedLocality) === null) {
                return self::scopeDenied('remote_attendance_capability_denied');
            }
            $stationWorkplaces = array_values(array_filter($stationWorkplaces,
                static fn(array $place): bool => (int) $place['id'] === $approvedLocality));
            $workplaces = $stationWorkplaces;
            $departmentWorkplaces = [];
        }
        if ($requestedLocalityId !== null) {
            if (!in_array($requestedLocalityId, array_column($workplaces, 'id'), true)) {
                return self::scopeDenied('requested_station_out_of_scope');
            }
            $matchesRequestedLocality = static fn(array $item): bool => (int) ($item['id'] ?? 0) === $requestedLocalityId;
            $workplaces = array_values(array_filter($workplaces, $matchesRequestedLocality));
            $stationWorkplaces = array_values(array_filter($stationWorkplaces, $matchesRequestedLocality));
            $departmentWorkplaces = array_values(array_filter($departmentWorkplaces, $matchesRequestedLocality));
        }

        return [
            'allowed' => $workplaces !== [],
            'reason' => $workplaces !== [] ? 'authorized_systems_remote_attendance' : 'empty_station_scope',
            'technical_only' => $technicalOnly,
            'policy_source' => 'SYSTEMS_EXPLICIT_GRANT_AND_ACL',
            'policy_version' => 'SYSTEMS_REMOTE_ATTENDANCE_V1',
            'actor_is_target_account' => false,
            'workplaces' => $workplaces,
            'station_workplaces' => $stationWorkplaces,
            'department_workplaces' => $departmentWorkplaces,
            'position_id' => (int) ($user->id_puesto ?? 0),
            'descargar' => false,
        ];
    }

    /** The global RH directory can include workers without a canonical assignment. */
    public static function hasGlobalRemoteDirectoryScope(int $actorId, array $scope): bool
    {
        if (!empty($scope['technical_only']) || !self::isActiveSystemsDepartmentMember($actorId)
            || !self::hasCompleteConfiguredWorkplaceScope($scope)) {
            return false;
        }

        try {
            // A selector for a subset of active stations can be complete for
            // Checador without authorizing a directory of all RH personnel.
            $activeIds = Estacion::query()->where('estatus', 0)->pluck('id')
                ->map(static fn($id): int => (int) $id)->all();
            $allStations = self::mapStationIdsToUniqueLocalities($activeIds);
            $authorizedIds = array_column($scope['station_workplaces'] ?? [], 'id');
            return $activeIds !== [] && count($allStations) === count($activeIds)
                && array_diff(array_column($allStations, 'id'), $authorizedIds) === [];
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Resolve an active candidate's Checador locality scope for server-side
     * responsibility validation. Do not expose this as a browser endpoint.
     */
    public static function authorizeResponsibilityCandidate(int $userId, int $requestedLocalityId): array
    {
        if ($userId < 1 || $requestedLocalityId < 1) return self::scopeDenied('invalid_responsibility_context');
        try {
            $userQuery = Usuario::query()->where('id', $userId)->where('estatus', 0);
            if (\Illuminate\Database\Capsule\Manager::connection()->transactionLevel() > 0) {
                $userQuery->lockForUpdate();
            }
            $user = $userQuery->first();
            if ($user === null) return self::scopeDenied('inactive_user');
            return self::authorizeActiveUser($user, $requestedLocalityId);
        } catch (Throwable) {
            return self::scopeDenied('authorization_lookup_failed');
        }
    }

    private static function authorizeActiveUser(Usuario $user, ?int $requestedLocalityId, bool $requireParentRead = true): array
    {
        try {
            // Publication and other transactional Checador decisions hold the
            // shared ACL row before reading the effective module/submodule
            // graph. Standalone read-only page checks remain non-locking.
            ChecadorAclSerializationService::lockForTransactionalAuthorization();

            if ($requireParentRead) {
                $parent = ModuloDptoOperativoService::getPermiso((int) $user->id, self::PARENT_KEY);
                if (empty($parent)
                    || empty($parent['leer'])
                    || !ModuloDptoOperativo::query()
                        ->where('id', (int) ($parent['id_modulo'] ?? 0))
                        ->where('clave', self::PARENT_KEY)
                        ->where('activo', 1)
                        ->exists()) {
                    return self::scopeDenied('parent_module_denied');
                }

                $activeSubmodule = ModuloSubDptoOperativo::query()
                    ->where('id_modulo', (int) $parent['id_modulo'])
                    ->where('clave', self::MODULE_KEY)
                    ->where('activo', 1)
                    ->exists();
                $hasSubmodule = false;
                foreach ($parent['submenus'] ?? [] as $submenu) {
                    if (($submenu['clave'] ?? null) === self::MODULE_KEY) {
                        $hasSubmodule = true;
                        break;
                    }
                }
                if (!$activeSubmodule || !$hasSubmodule) return self::scopeDenied('submodule_denied');
            } else {
                $module = ModuloDptoOperativo::query()->where('clave', self::PARENT_KEY)
                    ->where('activo', 1)->first(['id']);
                if ($module === null || !ModuloSubDptoOperativo::query()
                    ->where('id_modulo', (int) $module->id)->where('clave', self::MODULE_KEY)
                    ->where('activo', 1)->exists()) {
                    return self::scopeDenied('submodule_denied');
                }
                $parent = ['id_modulo' => (int) $module->id, 'descargar' => 0];
            }

            // Station allowlist values are tb_estaciones IDs and are mapped to
            // canonical op_rh_localidades by a unique numlista. Departments are
            // a separate, explicit locality allowlist; they never derive from a
            // related gas station such as Palo Solo.
            $moduleConfig = ModuloConfig::query()
                ->where('modulo_key', self::MODULE_KEY)
                ->where('activo', 1)
                ->first();
            if (!$moduleConfig) {
                return self::scopeDenied('station_configuration_missing');
            }
            $configType = (string) ($moduleConfig->tipo ?? '');
            $departmentType = (string) ($moduleConfig->tipo_departamento ?? '');
            $supportsLocalityDepartments = $configType === 'stations_and_departments'
                && $departmentType === 'localidades';
            $legacyStationOnlyConfig = $configType === 'stations_only'
                && $departmentType === 'puestos';
            if ((!$supportsLocalityDepartments && !$legacyStationOnlyConfig)
                || (bool) $moduleConfig->allow_all) {
                return self::scopeDenied('station_configuration_invalid');
            }
            $supportedStationIds = self::positiveIdList($moduleConfig->estaciones_soportadas);
            if ($supportedStationIds === null && !$supportsLocalityDepartments) {
                return self::scopeDenied('empty_station_scope');
            }
            $supportedStationIds ??= [];

            $stationIds = self::resolveStationIds($user, $supportedStationIds);
            $stationWorkplaces = $stationIds === [] ? [] : self::mapStationIdsToUniqueLocalities($stationIds);

            $departmentWorkplaces = $supportsLocalityDepartments
                ? self::resolveExplicitDepartmentLocalities($user, $moduleConfig, $stationWorkplaces)
                : [];
            if ($stationWorkplaces === [] && $departmentWorkplaces === []) {
                return self::scopeDenied($stationIds !== [] ? 'station_mapping_unavailable' : 'empty_station_scope');
            }
            $workplaces = self::mergeWorkplaceGroups($stationWorkplaces, $departmentWorkplaces);

            if ($requestedLocalityId !== null) {
                $ids = array_column($workplaces, 'id');
                if (!in_array($requestedLocalityId, $ids, true)) {
                    return self::scopeDenied('requested_station_out_of_scope');
                }
                $workplaces = array_values(array_filter(
                    $workplaces,
                    static fn(array $workplace): bool => $workplace['id'] === $requestedLocalityId
                ));
            }

            return [
                'allowed' => true,
                'reason' => 'authorized',
                'workplaces' => $workplaces,
                'station_workplaces' => $stationWorkplaces,
                'department_workplaces' => $departmentWorkplaces,
                'position_id' => (int) ($user->id_puesto ?? 0),
                // Existing effective parent grant; submenu membership itself
                // has no capability columns in this ACL model.
                'descargar' => !empty($parent['descargar']),
            ];
        } catch (Throwable) {
            return self::scopeDenied('authorization_lookup_failed');
        }
    }

    private static function scopeDenied(string $reason): array
    {
        return [
            'allowed' => false,
            'reason' => $reason,
            'workplaces' => [],
            'station_workplaces' => [],
            'department_workplaces' => [],
            'descargar' => false,
        ];
    }

    /**
     * Capability grants are global principals (USER/POSITION), not locality
     * records. Only an actor whose effective Checador ACL covers every active
     * configured locality may administer them.
     */
    public static function configuredWorkplaceScope(): array
    {
        $denied = ['allowed' => false, 'reason' => 'global_scope_configuration_invalid', 'workplaces' => []];
        try {
            $config = ModuloConfig::query()
                ->where('modulo_key', self::MODULE_KEY)
                ->where('activo', 1)
                ->first();
            if (!$config || (bool) $config->allow_all) return $denied;

            $type = (string) ($config->tipo ?? '');
            $departmentType = (string) ($config->tipo_departamento ?? '');
            $supportsDepartments = $type === 'stations_and_departments' && $departmentType === 'localidades';
            if (!$supportsDepartments && !($type === 'stations_only' && $departmentType === 'puestos')) return $denied;

            $rawSupportedStations = $config->estaciones_soportadas;
            $supportedStationIds = ($rawSupportedStations === null || $rawSupportedStations === []) && $supportsDepartments
                ? []
                : self::positiveIdList($rawSupportedStations);
            if ($supportedStationIds === null) return $denied;
            $activeStationIds = Estacion::query()->whereIn('id', $supportedStationIds)
                ->where('estatus', 0)->orderBy('id')->pluck('id')->map(static fn($id): int => (int) $id)->all();
            if ($activeStationIds === [] && !$supportsDepartments) return $denied;
            $expected = self::mapStationIdsToUniqueLocalities($activeStationIds);
            if (count($expected) !== count($activeStationIds)) return $denied;
            $stationWorkplaces = $expected;
            $departmentWorkplaces = [];

            if ($supportsDepartments) {
                $rawDepartments = $config->departamentos_soportados;
                if ($rawDepartments !== null && $rawDepartments !== []) {
                    $departmentIds = self::positiveIdList($rawDepartments);
                    if ($departmentIds === null) return $denied;
                    $activeDepartments = RhLocalidad::query()->whereIn('id', $departmentIds)
                        ->orderBy('id')->get(['id', 'localidad as nombre']);
                    if ($activeDepartments->count() !== count($departmentIds)) return $denied;
                    $stationLocalityIds = array_map('intval', array_column($expected, 'id'));
                    foreach ($activeDepartments as $department) {
                        $id = (int) $department->id;
                        if (!in_array($id, $stationLocalityIds, true)) {
                            $departmentWorkplaces[] = ['id' => $id, 'nombre' => (string) $department->nombre];
                        }
                    }
                }
            }

            $stationWorkplaces = self::mergeWorkplaceGroups($stationWorkplaces, []);
            $departmentWorkplaces = self::mergeWorkplaceGroups($departmentWorkplaces, []);
            $workplaces = self::mergeWorkplaceGroups($stationWorkplaces, $departmentWorkplaces);
            return $workplaces === [] ? $denied : [
                'allowed' => true,
                'reason' => 'authorized_complete_configured_scope',
                'workplaces' => $workplaces,
                'station_workplaces' => $stationWorkplaces,
                'department_workplaces' => $departmentWorkplaces,
            ];
        } catch (Throwable) {
            return ['allowed' => false, 'reason' => 'global_scope_lookup_failed', 'workplaces' => []];
        }
    }

    public static function hasCompleteConfiguredWorkplaceScope(array $authorization): bool
    {
        if (empty($authorization['allowed'])) return false;

        $configuredScope = self::configuredWorkplaceScope();
        if (empty($configuredScope['allowed'])) return false;

        try {
            $expectedIds = array_values(array_unique(array_map(
                static fn(array $item): int => (int) ($item['id'] ?? 0),
                $configuredScope['workplaces']
            )));
            $actualIds = array_values(array_unique(array_map(
                static fn(array $item): int => (int) ($item['id'] ?? 0),
                is_array($authorization['workplaces'] ?? null) ? $authorization['workplaces'] : []
            )));
            sort($expectedIds);
            sort($actualIds);
            return $expectedIds !== [] && $actualIds === $expectedIds;
        } catch (Throwable) {
            return false;
        }
    }

    /** Preserve the independent legacy Biométricos ACL used by Comodines. */
    public static function authorizeBiometricosScheduling(?int $requestedLocalityId, string $action): array
    {
        if (!in_array($action, ['leer', 'editar'], true)) {
            return ['allowed' => false, 'reason' => 'unknown_biometricos_action', 'workplaces' => []];
        }
        $scope = self::authorize($requestedLocalityId);
        if (!($scope['allowed'] ?? false)) return $scope;
        try {
            $authenticated = Auth::user();
            if (!$authenticated) return ['allowed' => false, 'reason' => 'unauthenticated', 'workplaces' => []];
            $user = Usuario::query()->where('id', (int) $authenticated->id)->where('estatus', 0)->first();
            if (!$user) return ['allowed' => false, 'reason' => 'inactive_user', 'workplaces' => []];
            $permissions = ModuloDptoOperativoService::getPermiso((int) $user->id, 'biometricos');
            if (empty($permissions[$action])) {
                return ['allowed' => false, 'reason' => 'biometricos_permission_denied', 'workplaces' => []];
            }
            return [
                'allowed' => true,
                'reason' => 'authorized',
                'workplaces' => $scope['workplaces'],
                'station_workplaces' => $scope['station_workplaces'] ?? [],
            ];
        } catch (Throwable) {
            return ['allowed' => false, 'reason' => 'authorization_lookup_failed', 'workplaces' => []];
        }
    }

    public static function authorizeScheduling(?int $requestedLocalityId, string $action): array
    {
        if (!in_array($action, ['leer', 'editar'], true)) {
            return ['allowed' => false, 'reason' => 'unknown_scheduling_action', 'workplaces' => []];
        }
        // Systems scheduling is authorized by the Checador entry capability,
        // this specific temporal schedule grant, and the explicit station
        // allowlist. Remote-attendance authority is a separate workflow.
        try {
            $authenticated = Auth::user();
            if ($authenticated === null || !Auth::check()) {
                return ['allowed' => false, 'reason' => 'unauthenticated', 'workplaces' => []];
            }
            $user = Usuario::query()->where('id', (int) $authenticated->id)
                ->where('estatus', 0)->first(['id', 'id_puesto']);
            if ($user === null) return ['allowed' => false, 'reason' => 'inactive_user', 'workplaces' => []];
            if ((int) ($user->id_puesto ?? 0) === self::SYSTEMS_PUESTO_ID) {
                $permission = $action === 'editar'
                    ? ChecadorV2PermissionService::SCHEDULE_EDIT
                    : ChecadorV2PermissionService::SCHEDULE_READ;
                if ($requestedLocalityId === null || $requestedLocalityId < 1) {
                    return ['allowed' => false, 'reason' => 'requested_station_required', 'workplaces' => []];
                }
                return self::authorizeSystemsTechnicalCapability($requestedLocalityId, $permission);
            }
        } catch (Throwable) {
            return ['allowed' => false, 'reason' => 'authorization_lookup_failed', 'workplaces' => []];
        }
        if ($requestedLocalityId === self::AUTOLAVADO_LOCALITY_ID) {
            return self::authorizeAutolavadoScheduling($action);
        }
        $scope = self::authorize($requestedLocalityId);
        if (!($scope['allowed'] ?? false)) {
            if ($requestedLocalityId === null) {
                return self::authorizeAutolavadoScheduling($action);
            }
            return $scope;
        }
        try {
            $authenticated = Auth::user();
            if (!$authenticated) return ['allowed' => false, 'reason' => 'unauthenticated', 'workplaces' => []];
            $user = Usuario::query()->where('id', (int) $authenticated->id)->where('estatus', 0)->first();
            if (!$user) return ['allowed' => false, 'reason' => 'inactive_user', 'workplaces' => []];
            $positionId = (int) ($user->id_puesto ?? 0);
            if (!in_array($positionId, [self::ENCARGADO_PUESTO_ID, self::DIRECCION_OPERACIONES_PUESTO_ID], true)) {
                return ['allowed' => false, 'reason' => 'scheduling_permission_denied', 'workplaces' => []];
            }
            $permission = $action === 'editar'
                ? ChecadorV2PermissionService::SCHEDULE_EDIT
                : ChecadorV2PermissionService::SCHEDULE_READ;
            if (!ChecadorV2PermissionService::allows((int) $user->id, $positionId, $permission)) {
                return ['allowed' => false, 'reason' => 'scheduling_permission_denied', 'workplaces' => []];
            }

            // Station scope retains its existing mapping and authorization.
            $stationWorkplaces = is_array($scope['station_workplaces'] ?? null) ? $scope['station_workplaces'] : [];
            $schedulableWorkplaces = $stationWorkplaces;
            $schedulableIds = array_values(array_map(static fn(array $workplace): int =>
                (int) ($workplace['id'] ?? 0), $schedulableWorkplaces));
            if ($requestedLocalityId !== null && !in_array($requestedLocalityId, $schedulableIds, true)) {
                return ['allowed' => false, 'reason' => 'requested_station_out_of_scope', 'workplaces' => []];
            }
            if ($requestedLocalityId !== null) {
                $schedulableWorkplaces = array_values(array_filter(
                    $schedulableWorkplaces,
                    static fn(array $workplace): bool => (int) ($workplace['id'] ?? 0) === $requestedLocalityId
                ));
            }
            if ($schedulableWorkplaces === []) {
                return ['allowed' => false, 'reason' => 'empty_station_scope', 'workplaces' => []];
            }

            $departmentWorkplaces = $requestedLocalityId === null
                ? self::authorizeAutolavadoScheduling($action)['workplaces'] ?? []
                : [];
            $availableWorkplaces = array_values(array_merge($schedulableWorkplaces, $departmentWorkplaces));

            return [
                'allowed' => true,
                'reason' => 'authorized',
                'position_id' => $positionId,
                'workplaces' => $availableWorkplaces,
                'station_workplaces' => $schedulableWorkplaces,
                'department_workplaces' => $departmentWorkplaces,
                'descargar' => false,
            ];
        } catch (Throwable) {
            return ['allowed' => false, 'reason' => 'authorization_lookup_failed', 'workplaces' => []];
        }
    }

    /** Resolve scheduling inside the separately authorized Asistencia remota workflow. */
    public static function authorizeRemoteScheduling(?int $requestedLocalityId, string $action): array
    {
        if (!in_array($action, ['leer', 'editar'], true)) {
            return ['allowed' => false, 'reason' => 'unknown_scheduling_action', 'workplaces' => []];
        }
        // Position 25 needs individual schedule permission plus the separately
        // granted remote capability and explicit Systems ACL. Membership alone
        // does not authorize schedule reads or writes.
        try {
            $authenticated = Auth::user();
            if ($authenticated === null || !Auth::check()) {
                return ['allowed' => false, 'reason' => 'unauthenticated', 'workplaces' => []];
            }
            $user = Usuario::query()->where('id', (int) $authenticated->id)
                ->where('estatus', 0)->first(['id', 'id_puesto']);
            if ($user === null) return ['allowed' => false, 'reason' => 'inactive_user', 'workplaces' => []];
            if ((int) ($user->id_puesto ?? 0) === self::SYSTEMS_PUESTO_ID) {
                $permission = $action === 'editar'
                    ? ChecadorV2PermissionService::SCHEDULE_EDIT
                    : ChecadorV2PermissionService::SCHEDULE_READ;
                $scheduleGrant = ChecadorV2PermissionService::resolveEffectiveGrantAt(
                    (int) $user->id,
                    self::SYSTEMS_PUESTO_ID,
                    $permission,
                    new DateTimeImmutable('now', new DateTimeZone('UTC'))
                );
                if (empty($scheduleGrant['allowed']) || ($scheduleGrant['principal_type'] ?? null) !== 'USER') {
                    return ['allowed' => false, 'reason' => 'scheduling_permission_denied', 'workplaces' => []];
                }
                if ($requestedLocalityId === null || $requestedLocalityId < 1) {
                    return ['allowed' => false, 'reason' => 'requested_station_required', 'workplaces' => []];
                }
                $remoteScope = self::authorizeRemoteAttendance($requestedLocalityId);
                if (empty($remoteScope['allowed'])) return $remoteScope;
                $authorized = array_values(array_filter(
                    $remoteScope['workplaces'] ?? [],
                    static fn(array $place): bool => (int) ($place['id'] ?? 0) === $requestedLocalityId
                ));
                if ($authorized === []) {
                    return ['allowed' => false, 'reason' => 'requested_station_out_of_scope', 'workplaces' => []];
                }
                return [
                    'allowed' => true,
                    'reason' => 'authorized_systems_remote_schedule_policy',
                    'policy_source' => 'SYSTEMS_EXPLICIT_GRANT_AND_ACL',
                    'policy_version' => self::SYSTEMS_REMOTE_POLICY_VERSION,
                    'actor_is_target_account' => false,
                    'position_id' => (int) $user->id_puesto,
                    'workplaces' => $authorized,
                    'station_workplaces' => array_values(array_filter(
                        $remoteScope['station_workplaces'] ?? [],
                        static fn(array $place): bool => (int) ($place['id'] ?? 0) === $requestedLocalityId
                    )),
                    'department_workplaces' => array_values(array_filter(
                        $remoteScope['department_workplaces'] ?? [],
                        static fn(array $place): bool => (int) ($place['id'] ?? 0) === $requestedLocalityId
                    )),
                    'descargar' => false,
                ];
            }
        } catch (Throwable) {
            return ['allowed' => false, 'reason' => 'authorization_lookup_failed', 'workplaces' => []];
        }
        return self::authorizeScheduling($requestedLocalityId, $action);
    }

    /**
     * M03-only department authorization. Autolavado is granted from an
     * explicit department scope, independently of station 2 or its reader.
     * Encargado requires a direct active user scope; position-level scope is
     * deliberately not inherited for this department.
     */
    private static function authorizeAutolavadoScheduling(string $action): array
    {
        $deny = static fn(string $reason): array => [
            'allowed' => false, 'reason' => $reason, 'workplaces' => [],
            'station_workplaces' => [], 'department_workplaces' => [], 'descargar' => false,
        ];
        try {
            $authenticated = Auth::user();
            if ($authenticated === null || !Auth::check()) return $deny('unauthenticated');
            $user = Usuario::query()->where('id', (int) $authenticated->id)->where('estatus', 0)->first();
            if ($user === null) return $deny('inactive_user');
            $positionId = (int) ($user->id_puesto ?? 0);
            if (!in_array($positionId, [self::ENCARGADO_PUESTO_ID, self::DIRECCION_OPERACIONES_PUESTO_ID], true)) {
                return $deny('scheduling_permission_denied');
            }

            $parent = ModuloDptoOperativoService::getPermiso((int) $user->id, self::PARENT_KEY);
            if (empty($parent['leer'])
                || !ModuloDptoOperativo::query()->where('id', (int) ($parent['id_modulo'] ?? 0))
                    ->where('clave', self::PARENT_KEY)->where('activo', 1)->exists()
                || !ModuloSubDptoOperativo::query()->where('id_modulo', (int) $parent['id_modulo'])
                    ->where('clave', self::MODULE_KEY)->where('activo', 1)->exists()) {
                return $deny('parent_or_checador_module_denied');
            }
            $hasChecadorSubmenu = false;
            foreach ($parent['submenus'] ?? [] as $submenu) {
                if (($submenu['clave'] ?? null) === self::MODULE_KEY) { $hasChecadorSubmenu = true; break; }
            }
            if (!$hasChecadorSubmenu) return $deny('submodule_denied');

            $config = ModuloConfig::query()->where('modulo_key', self::MODULE_KEY)->where('activo', 1)->first();
            $supported = $config ? self::positiveIdList($config->departamentos_soportados) : null;
            if (!$config || (string) $config->tipo !== 'stations_and_departments'
                || (string) $config->tipo_departamento !== 'localidades' || (bool) $config->allow_all
                || $supported === null || !in_array(self::AUTOLAVADO_LOCALITY_ID, $supported, true)
                || !RhLocalidad::query()->whereKey(self::AUTOLAVADO_LOCALITY_ID)->exists()) {
                return $deny('department_not_supported');
            }

            if ($positionId === self::ENCARGADO_PUESTO_ID) {
                $directScopes = MultiestacionUsuario::query()->where('id_usuario', (int) $user->id)
                    ->where('activo', true)->get(['departamentos_localidades']);
                if ($directScopes->count() !== 1
                    || !in_array(self::AUTOLAVADO_LOCALITY_ID,
                        self::positiveIdList($directScopes->first()->departamentos_localidades) ?? [], true)) {
                    return $deny('department_user_scope_missing');
                }
            } else {
                $effectiveConfig = MultiestacionService::getConfig($user);
                if (!is_array($effectiveConfig)
                    || !in_array(self::AUTOLAVADO_LOCALITY_ID,
                        self::positiveIdList($effectiveConfig['departamentos_localidades'] ?? null) ?? [], true)) {
                    return $deny('requested_department_out_of_scope');
                }
            }

            $permission = $action === 'editar'
                ? ChecadorV2PermissionService::SCHEDULE_EDIT
                : ChecadorV2PermissionService::SCHEDULE_READ;
            if (!ChecadorV2PermissionService::allows((int) $user->id, $positionId, $permission)) {
                return $deny('scheduling_permission_denied');
            }
            $department = RhLocalidad::query()->whereKey(self::AUTOLAVADO_LOCALITY_ID)
                ->first(['id', 'localidad as nombre']);
            if ($department === null) return $deny('requested_department_out_of_scope');
            $workplace = ['id' => (int) $department->id, 'nombre' => (string) $department->nombre];
            return [
                'allowed' => true, 'reason' => 'authorized', 'position_id' => $positionId,
                'workplaces' => [$workplace], 'station_workplaces' => [],
                'department_workplaces' => [$workplace], 'descargar' => false,
            ];
        } catch (Throwable) {
            return $deny('authorization_lookup_failed');
        }
    }

    /**
     * Read M04's template catalog under Checador's explicit locality scope.
     * This is separate from weekly assignment read permission. Autolavado (9)
     * remains a department scope and must never be redirected to station 2's
     * catalog; any shared physical reader does not merge schedule ownership.
     *
     * @return array{allowed:bool,reason:string,catalog_workplace_id?:int,workplaces:array}
     */
    public static function authorizeShiftTemplateCatalogRead(?int $requestedLocalityId): array
    {
        if ($requestedLocalityId === null || $requestedLocalityId < 1) {
            return ['allowed' => false, 'reason' => 'invalid_workplace', 'workplaces' => []];
        }

        $authenticated = Auth::user();
        if (Auth::check() && $authenticated !== null
            && (int) ($authenticated->id_puesto ?? 0) === self::SYSTEMS_PUESTO_ID) {
            $scheduleRead = self::authorizeSystemsTechnicalCapability(
                $requestedLocalityId,
                ChecadorV2PermissionService::SCHEDULE_READ
            );
            $templateAdmin = self::authorizeSystemsTechnicalCapability(
                $requestedLocalityId,
                ChecadorV2PermissionService::TEMPLATE_ADMIN
            );
            if (empty($scheduleRead['allowed']) && empty($templateAdmin['allowed'])) {
                return ['allowed' => false, 'reason' => 'systems_template_read_permission_denied', 'workplaces' => []];
            }
            $scope = !empty($templateAdmin['allowed']) ? $templateAdmin : $scheduleRead;
            return [
                'allowed' => true,
                'reason' => 'authorized_systems_station_template_read',
                'catalog_workplace_id' => $requestedLocalityId,
                'workplaces' => $scope['workplaces'] ?? [],
                'include_global_templates' => !empty($templateAdmin['allowed']),
                'position_id' => self::SYSTEMS_PUESTO_ID,
                'descargar' => false,
            ];
        }

        $requestedScope = self::authorize($requestedLocalityId);
        if (!($requestedScope['allowed'] ?? false)
            && $requestedLocalityId === self::AUTOLAVADO_LOCALITY_ID) {
            $m04AdminScope = self::authorizeStationTemplateAdministration(self::AUTOLAVADO_LOCALITY_ID);
            if ($m04AdminScope['allowed'] ?? false) {
                return [
                    'allowed' => true,
                    'reason' => 'authorized_palo_solo_autolavado_m04_exception',
                    'catalog_workplace_id' => self::AUTOLAVADO_LOCALITY_ID,
                    'workplaces' => $m04AdminScope['workplaces'],
                    'include_global_templates' => true,
                ];
            }
        }
        if (!($requestedScope['allowed'] ?? false)) {
            return $requestedScope;
        }

        $stationIds = array_map('intval', array_column($requestedScope['station_workplaces'] ?? [], 'id'));
        $departmentIds = array_map('intval', array_column($requestedScope['department_workplaces'] ?? [], 'id'));
        if ($requestedLocalityId === self::AUTOLAVADO_LOCALITY_ID) {
            if (!in_array(self::AUTOLAVADO_LOCALITY_ID, $departmentIds, true)) {
                return ['allowed' => false, 'reason' => 'requested_department_out_of_scope', 'workplaces' => []];
            }

            // Preserve the existing explicit source-scope requirement while
            // keeping the SQL catalog itself bound to department 9.
            $sourceScope = self::authorize(self::PALO_SOLO_LOCALITY_ID);
            if (!($sourceScope['allowed'] ?? false)
                || !in_array(self::PALO_SOLO_LOCALITY_ID,
                    array_map('intval', array_column($sourceScope['station_workplaces'] ?? [], 'id')), true)) {
                return ['allowed' => false, 'reason' => 'shared_catalog_source_out_of_scope', 'workplaces' => []];
            }

            return [
                'allowed' => true,
                'reason' => 'authorized',
                'catalog_workplace_id' => self::AUTOLAVADO_LOCALITY_ID,
                'workplaces' => $requestedScope['workplaces'],
                'include_global_templates' => (bool) (self::authorizeStationTemplateAdministration(self::AUTOLAVADO_LOCALITY_ID)['allowed'] ?? false),
            ];
        }

        if (!in_array($requestedLocalityId, $stationIds, true)) {
            return ['allowed' => false, 'reason' => 'requested_station_out_of_scope', 'workplaces' => []];
        }

        return [
            'allowed' => true,
            'reason' => 'authorized',
            'catalog_workplace_id' => $requestedLocalityId,
            'workplaces' => $requestedScope['workplaces'],
            // GLOBAL sources remain readable, but the SQL reader returns them
            // through a separate catalog scope rather than mixing them with
            // station-local templates.
            'include_global_templates' => true,
        ];
    }

    /** M04 template administration is station-scoped, with the owner-approved Palo Solo → Autolavado exception only. */
    public static function authorizeStationTemplateAdministration(?int $requestedLocalityId = null): array
    {
        $autolavadoViaPaloSolo = $requestedLocalityId === self::AUTOLAVADO_LOCALITY_ID;
        $scope = self::authorize($autolavadoViaPaloSolo ? self::PALO_SOLO_LOCALITY_ID : $requestedLocalityId);
        if (!($scope['allowed'] ?? false)) return $scope;
        try {
            $authenticated = Auth::user();
            if (!$authenticated || !Auth::check()) return ['allowed' => false, 'reason' => 'unauthenticated', 'workplaces' => []];
            $user = Usuario::query()->where('id', (int) $authenticated->id)->where('estatus', 0)->first();
            if (!$user || (int) ($user->id_puesto ?? 0) !== self::ENCARGADO_PUESTO_ID
                || !ChecadorV2PermissionService::allows((int) $user->id, self::ENCARGADO_PUESTO_ID,
                    ChecadorV2PermissionService::STATION_TEMPLATE_ADMIN)) {
                return ['allowed' => false, 'reason' => 'station_template_administration_denied', 'workplaces' => []];
            }
            $stations = is_array($scope['station_workplaces'] ?? null) ? $scope['station_workplaces'] : [];
            $ids = array_map('intval', array_column($stations, 'id'));
            if ($autolavadoViaPaloSolo) {
                if (!self::isDepartmentLocality(self::AUTOLAVADO_LOCALITY_ID)
                    || count($ids) !== 1 || $ids[0] !== self::PALO_SOLO_LOCALITY_ID) {
                    return ['allowed' => false, 'reason' => 'autolavado_palo_solo_scope_required', 'workplaces' => []];
                }
                $department = RhLocalidad::query()->whereKey(self::AUTOLAVADO_LOCALITY_ID)
                    ->first(['id', 'localidad as nombre']);
                if ($department === null) {
                    return ['allowed' => false, 'reason' => 'autolavado_department_unavailable', 'workplaces' => []];
                }
                $target = ['id' => (int) $department->id, 'nombre' => (string) $department->nombre];
                return [
                    'allowed' => true,
                    'reason' => 'authorized_palo_solo_autolavado_m04_exception',
                    'position_id' => self::ENCARGADO_PUESTO_ID,
                    'workplaces' => [$target],
                    'station_workplaces' => $stations,
                    'department_workplaces' => [$target],
                    'source_station_id' => self::PALO_SOLO_LOCALITY_ID,
                    'descargar' => false,
                ];
            }
            if ($requestedLocalityId !== null && !in_array($requestedLocalityId, $ids, true)) {
                return ['allowed' => false, 'reason' => 'requested_station_out_of_scope', 'workplaces' => []];
            }
            return ['allowed' => $stations !== [], 'reason' => $stations !== [] ? 'authorized' : 'empty_station_scope',
                'position_id' => self::ENCARGADO_PUESTO_ID, 'workplaces' => $stations,
                'station_workplaces' => $stations, 'descargar' => false];
        } catch (Throwable) {
            return ['allowed' => false, 'reason' => 'authorization_lookup_failed', 'workplaces' => []];
        }
    }

    /** Systems may administer station templates only with their individual technical grant. */
    public static function authorizeTemplateAdministration(?int $requestedLocalityId = null): array
    {
        $authenticated = Auth::user();
        if (Auth::check() && $authenticated !== null
            && (int) ($authenticated->id_puesto ?? 0) === self::SYSTEMS_PUESTO_ID) {
            return self::authorizeSystemsTechnicalCapability(
                $requestedLocalityId,
                ChecadorV2PermissionService::TEMPLATE_ADMIN
            );
        }

        return self::authorizeStationTemplateAdministration($requestedLocalityId);
    }

    /** Dedicated M11 attendance-policy capability; it never inherits Biométricos ACL. */
    public static function authorizeAttendancePolicy(?int $requestedLocalityId, string $action = 'leer'): array
    {
        $authenticated = Auth::user();
        if (Auth::check() && $authenticated !== null
            && (int) ($authenticated->id_puesto ?? 0) === self::SYSTEMS_PUESTO_ID
            && $action === 'leer') {
            $permission = ChecadorV2PermissionService::ATTENDANCE_POLICY_READ;
            return self::authorizeSystemsTechnicalCapability($requestedLocalityId, $permission);
        }
        return self::authorizeM11StationCapability(
            $requestedLocalityId,
            $action,
            ChecadorV2PermissionService::ATTENDANCE_POLICY_READ,
            ChecadorV2PermissionService::ATTENDANCE_POLICY_EDIT,
            'attendance_policy'
        );
    }

    public static function canInitializeAttendancePolicy(int $actorId, int $localityId): bool
    {
        if (Auth::id() !== $actorId || $localityId < 1) return false;
        $access = self::authorizeSystemsTechnicalCapability($localityId, ChecadorV2PermissionService::ATTENDANCE_POLICY_INITIALIZE);
        return !empty($access['allowed'])
            && ($access['capability_principal_type'] ?? null) === 'USER'
            && self::isActiveSystemsDepartmentMember($actorId)
            && ($access['capability_workplace_id'] ?? null) === $localityId
            && self::resolveActiveStationIdForLocality($localityId) !== null
            && !empty(self::authorizeAttendancePolicy($localityId, 'leer')['allowed']);
    }

    /** Rule changes require Direction identity, the specific M11 grant, base policy edit, and locality scope. */
    public static function authorizeIncidenceAuthorizationRules(?int $requestedLocalityId): array
    {
        $rules = self::authorizeM11StationCapability(
            $requestedLocalityId,
            'editar',
            ChecadorV2PermissionService::ATTENDANCE_POLICY_READ,
            ChecadorV2PermissionService::INCIDENCE_AUTHORIZATION_EDIT,
            'incidence_authorization_rules'
        );
        if (!($rules['allowed'] ?? false) || (int) ($rules['position_id'] ?? 0) !== self::DIRECCION_OPERACIONES_PUESTO_ID) {
            return ['allowed' => false, 'reason' => 'direction_rules_permission_required', 'workplaces' => []];
        }
        $policyEdit = self::authorizeAttendancePolicy($requestedLocalityId, 'editar');
        if (!($policyEdit['allowed'] ?? false) || (int) ($policyEdit['position_id'] ?? 0) !== self::DIRECCION_OPERACIONES_PUESTO_ID) {
            return ['allowed' => false, 'reason' => 'direction_policy_edit_permission_required', 'workplaces' => []];
        }
        return $rules;
    }

    /** Reader application profiles are independently permissioned and station-scoped. */
    public static function authorizeReaderProfiles(?int $requestedLocalityId, string $action = 'leer'): array
    {
        return self::authorizeM11StationCapability(
            $requestedLocalityId,
            $action,
            ChecadorV2PermissionService::READER_PROFILE_READ,
            ChecadorV2PermissionService::READER_PROFILE_EDIT,
            'reader_profile'
        );
    }

    /** M11 device inventory is a separate read grant for authenticated Checador users. */
    public static function authorizeAdministrativeDevices(?int $requestedLocalityId): array
    {
        return self::authorizeM11StationCapability(
            $requestedLocalityId,
            'leer',
            ChecadorV2PermissionService::DEVICE_READ,
            ChecadorV2PermissionService::DEVICE_READ,
            'administrative_devices'
        );
    }

    /** The shared institutional position catalog requires a specific global-scope grant. */
    public static function authorizePositionCatalog(?int $requestedLocalityId, string $action = 'leer'): array
    {
        if (!in_array($action, ['leer', 'editar'], true)) {
            return ['allowed' => false, 'reason' => 'position_catalog_action_invalid', 'workplaces' => []];
        }
        try {
            $authenticated = Auth::user();
            if (!$authenticated || !Auth::check()) return ['allowed' => false, 'reason' => 'unauthenticated', 'workplaces' => []];
            $user = Usuario::query()->where('id', (int) $authenticated->id)->where('estatus', 0)->first();
            if (!$user) return ['allowed' => false, 'reason' => 'inactive_user', 'workplaces' => []];
            $positionId = (int) ($user->id_puesto ?? 0);
            $permission = $action === 'editar'
                ? ChecadorV2PermissionService::POSITION_CATALOG_EDIT
                : ChecadorV2PermissionService::POSITION_CATALOG_READ;
            if ($positionId === self::SYSTEMS_PUESTO_ID) {
                $scope = self::authorizeSystemsAdministrativeRead($requestedLocalityId);
                if (empty($scope['allowed'])) return $scope;
                $fullScope = self::authorizeSystemsAdministrativeRead();
                if (empty($fullScope['allowed']) || !self::hasCompleteConfiguredWorkplaceScope($fullScope)) {
                    return ['allowed' => false, 'reason' => 'global_scope_required', 'workplaces' => []];
                }
                $capability = self::authorizeSystemsTechnicalCapability($requestedLocalityId, $permission);
                if (empty($capability['allowed'])) return $capability;
                return [
                    'allowed' => true,
                    'reason' => 'authorized_systems_global_position_catalog',
                    'position_id' => $positionId,
                    'workplaces' => $scope['workplaces'] ?? [],
                    'station_workplaces' => $scope['station_workplaces'] ?? [],
                    'descargar' => false,
                ];
            }
            $scope = self::authorize($requestedLocalityId);
            if (empty($scope['allowed'])) return $scope;
            if ($positionId !== self::DIRECCION_OPERACIONES_PUESTO_ID
                || !ChecadorV2PermissionService::allows((int) $user->id, $positionId, $permission)) {
                return ['allowed' => false, 'reason' => 'position_catalog_permission_denied', 'workplaces' => []];
            }
            return [
                'allowed' => true,
                'reason' => 'authorized',
                'position_id' => $positionId,
                'workplaces' => $scope['workplaces'] ?? [],
                'station_workplaces' => $scope['station_workplaces'] ?? [],
                'descargar' => false,
            ];
        } catch (Throwable) {
            return ['allowed' => false, 'reason' => 'authorization_lookup_failed', 'workplaces' => []];
        }
    }

    /** M11 capabilities require an explicit M11 grant plus an authorized physical station. */
    private static function authorizeM11StationCapability(
        ?int $requestedLocalityId,
        string $action,
        string $readPermission,
        string $editPermission,
        string $capability
    ): array {
        $deny = static fn(string $reason): array => [
            'allowed' => false,
            'reason' => $reason,
            'workplaces' => [],
            'station_workplaces' => [],
        ];
        if (!in_array($action, ['leer', 'editar'], true)) return $deny($capability . '_action_invalid');
        $sessionUser = Auth::user();
        if (Auth::check() && $sessionUser !== null
            && (int) ($sessionUser->id_puesto ?? 0) === self::SYSTEMS_PUESTO_ID) {
            $permission = $action === 'editar' ? $editPermission : $readPermission;
            return self::authorizeSystemsTechnicalCapability($requestedLocalityId, $permission);
        }
        $scope = self::authorize($requestedLocalityId);
        if (!($scope['allowed'] ?? false)) return $scope;
        try {
            $authenticated = Auth::user();
            if (!$authenticated || !Auth::check()) return $deny('unauthenticated');
            $user = Usuario::query()->where('id', (int) $authenticated->id)->where('estatus', 0)->first();
            if (!$user) return $deny('inactive_user');
            $positionId = (int) ($user->id_puesto ?? 0);
            if (!in_array($positionId, [self::ENCARGADO_PUESTO_ID, self::DIRECCION_OPERACIONES_PUESTO_ID], true)) {
                return $deny($capability . '_position_not_mapped');
            }
            $permission = $action === 'editar' ? $editPermission : $readPermission;
            if (!ChecadorV2PermissionService::allows((int) $user->id, $positionId, $permission)) {
                return $deny($capability . '_permission_denied');
            }
            $stationWorkplaces = is_array($scope['station_workplaces'] ?? null) ? $scope['station_workplaces'] : [];
            $stationIds = array_map('intval', array_column($stationWorkplaces, 'id'));
            if ($requestedLocalityId === null) {
                if ($stationWorkplaces === []) return $deny('empty_station_scope');
                return [
                    'allowed' => true,
                    'reason' => 'authorized',
                    'position_id' => $positionId,
                    'workplaces' => $stationWorkplaces,
                    'station_workplaces' => $stationWorkplaces,
                    'descargar' => false,
                ];
            }
            if (!in_array($requestedLocalityId, $stationIds, true)) {
                return $deny('requested_station_out_of_scope');
            }
            $selected = array_values(array_filter(
                $stationWorkplaces,
                static fn(array $workplace): bool => (int) ($workplace['id'] ?? 0) === $requestedLocalityId
            ));
            if ($selected === []) return $deny('empty_station_scope');
            return [
                'allowed' => true,
                'reason' => 'authorized',
                'position_id' => $positionId,
                'workplaces' => $selected,
                'station_workplaces' => $stationWorkplaces,
                'descargar' => false,
            ];
        } catch (Throwable) {
            return $deny('authorization_lookup_failed');
        }
    }

    /** Resolve inherited Checador ACL plus any explicit individual Temporary Access denial. */
    public static function authorizeTemporaryAccessInheritedPrepared(?int $requestedLocalityId, string $action): array
    {
        $deny = static fn(string $reason): array => ['allowed'=>false,'reason'=>$reason,'workplace_id'=>null,'permissions'=>['leer'=>0,'editar'=>0]];
        if ($requestedLocalityId === null || $requestedLocalityId < 1 || !in_array($action, ['leer','editar'], true)) return $deny('invalid_temporary_access_scope');
        try {
            $scope = self::authorize($requestedLocalityId);
            if (empty($scope['allowed']) || !in_array($requestedLocalityId, array_map('intval', array_column($scope['station_workplaces'] ?? [], 'id')), true)) return $deny('temporary_access_station_out_of_checador_scope');
            $actor = Auth::user();
            if (!$actor || !Auth::check()) return $deny('unauthenticated');
            $users = Usuario::query()->where('id',(int)$actor->id)->where('estatus',0)->get();
            if ($users->count() !== 1) return $deny('inactive_user');
            $user = $users->first(); $userId=(int)$user->id; $position=(int)$user->id_puesto;
            $db = \Illuminate\Database\Capsule\Manager::connection();
            $parents = $db->table('modulos_dpto_operativo')->where('clave','recursos-humanos')->where('activo',1)->get(['id']);
            $configs = $db->table('tb_modulos_config')->where('modulo_key','checador')->where('activo',1)->get(['id']);
            if ($parents->count() !== 1 || $configs->count() !== 1) return $deny('authorization_lookup_failed');
            $parentId=(int)$parents->first()->id;
            $hasDirect = $db->table('modulos_usuarios_do as u')->join('modulos_dpto_operativo as m','m.id','=','u.id_modulo')->where('u.id_usuario',$userId)->where('m.activo',1)->exists();
            $parentRows = $hasDirect
                ? $db->table('modulos_usuarios_do')->where('id_modulo',$parentId)->where('id_usuario',$userId)->get(['leer','editar'])
                : $db->table('modulos_puestos_do')->where('id_modulo',$parentId)->where('id_puesto',$position)->get(['leer','editar']);
            $submodules = $db->table('modulos_sub_dpto_operativo')->where('id_modulo',$parentId)->where('clave','checador')->where('activo',1)->get(['id']);
            if ($parentRows->count() !== 1 || $submodules->count() !== 1) return $deny('temporary_access_permission_denied');
            $subId=(int)$submodules->first()->id;
            $subGrants = $hasDirect
                ? $db->table('modulos_sub_usuarios_do')->where('id_sub_modulo',$subId)->where('id_usuario',$userId)->count()
                : $db->table('modulos_sub_puestos_do')->where('id_sub_modulo',$subId)->where('id_puesto',$position)->count();
            $modules=$db->table('modulos_dpto_operativo')->where('clave','acceso-temporal')->get(['id']);
            if ($modules->count()>1) return $deny('temporary_access_permission_denied');
            $specific = $modules->isEmpty() ? [] : $db->table('modulos_usuarios_do')->where('id_modulo',(int)$modules->first()->id)->where('id_usuario',$userId)->get(['leer','editar'])->map(static fn($row):array=>(array)$row)->all();
            $parent=(array)$parentRows->first();
            if (!ChecadorTemporaryAccessInheritedPolicy::allows($position,$action,true,true,$subGrants===1,$parent,$specific)) return $deny('temporary_access_permission_denied');
            return ['allowed'=>true,'reason'=>'authorized','workplace_id'=>$requestedLocalityId,'permissions'=>['leer'=>1,'editar'=>($position===6 && ChecadorTemporaryAccessInheritedPolicy::allows($position,'editar',true,true,true,$parent,$specific))?1:0]];
        } catch (Throwable) { return $deny('authorization_lookup_failed'); }
    }

    /**
     * Resolve Temporary Access through the approved Checador ACL and station
     * scope. An explicit individual Temporary Access denial remains a veto.
     *
     * @return array{allowed:bool,reason:string,workplace_id:?int,permissions:array{leer:int,editar:int}}
     */
    public static function authorizeTemporaryAccess(?int $requestedLocalityId, string $action): array
    {
        return self::authorizeTemporaryAccessInheritedPrepared($requestedLocalityId, $action);
    }

    /**
     * Match the physical `id_estacion` returned by Temporary Access V2 to a
     * canonical Portal3 locality only through the validated one-to-one
     * `numlista` mapping. Numeric ID equality is never an authorization rule.
     */
    public static function temporaryAccessRequestBelongsToLocality(
        ?int $requestStationId,
        ?int $authorizedLocalityId
    ): bool {
        if ($requestStationId === null || $requestStationId < 1
            || $authorizedLocalityId === null || $authorizedLocalityId < 1) {
            return false;
        }

        try {
            $mapped = self::mapStationIdsToUniqueLocalities([$requestStationId]);
            return count($mapped) === 1
                && (int) ($mapped[0]['id'] ?? 0) === $authorizedLocalityId;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Departments are supported only by the explicit Checador module list
     * intersected with an explicit locality scope from the user's effective
     * station/department ACL. A null, wildcard, empty, or malformed ACL list
     * means no department access here (never "all").
     *
     * @return array<int,array{id:int,nombre:string}>
     */
    private static function resolveExplicitDepartmentLocalities(
        Usuario $user,
        ModuloConfig $moduleConfig,
        array $stationWorkplaces
    ): array {
        $supportedIds = self::positiveIdList($moduleConfig->departamentos_soportados);
        if ($supportedIds === null) {
            return [];
        }

        $explicitIds = self::departmentScopeForApprovedProfile($user, $stationWorkplaces);
        if ($explicitIds === null) {
            return [];
        }

        $requestedIds = array_values(array_intersect($supportedIds, $explicitIds));
        if ((int) $user->id_puesto === self::ENCARGADO_PUESTO_ID) {
            $requestedIds = array_values(array_intersect($requestedIds, [self::AUTOLAVADO_LOCALITY_ID]));
        } elseif ((int) $user->id_puesto !== self::DIRECCION_OPERACIONES_PUESTO_ID) {
            return [];
        }
        if ($requestedIds === []) {
            return [];
        }

        $stationLocalityIds = array_map('intval', array_column($stationWorkplaces, 'id'));
        $requestedIds = array_values(array_diff($requestedIds, $stationLocalityIds));
        if ($requestedIds === []) {
            return [];
        }

        return RhLocalidad::query()
            ->whereIn('id', $requestedIds)
            ->orderBy('numlista')
            ->get(['id', 'localidad as nombre'])
            ->map(static fn($row): array => ['id' => (int) $row->id, 'nombre' => (string) $row->nombre])
            ->values()
            ->all();
    }

    /**
     * Resolve department grants only for the two approved institutional
     * profiles. Dirección may use its explicit effective position/user scope.
     * The Palo Solo exception must be individual and cannot be inherited from
     * the Encargado position or from another module's station scope.
     *
     * @return array<int,int>|null
     */
    private static function departmentScopeForApprovedProfile(Usuario $user, array $stationWorkplaces): ?array
    {
        $positionId = (int) $user->id_puesto;
        if ($positionId === self::DIRECCION_OPERACIONES_PUESTO_ID) {
            $scope = MultiestacionService::getConfig($user);
            return $scope === null
                ? null
                : self::positiveIdList($scope['departamentos_localidades'] ?? null);
        }

        if ($positionId !== self::ENCARGADO_PUESTO_ID
            || count($stationWorkplaces) !== 1
            || (int) ($stationWorkplaces[0]['id'] ?? 0) !== self::PALO_SOLO_LOCALITY_ID) {
            return null;
        }

        // Do not use MultiestacionService::getConfig here: its normal
        // user-over-position merge would inherit a position-level exception.
        // Palo Solo → Autolavado is an individual authorization only.
        $userScopes = MultiestacionUsuario::query()
            ->where('id_usuario', (int) $user->id)
            ->where('activo', true)
            ->get(['id', 'departamentos_localidades']);
        if ($userScopes->count() !== 1) {
            return null;
        }

        return self::positiveIdList($userScopes->first()->departamentos_localidades);
    }

    /** @return array<int,array{id:int,nombre:string}> */
    private static function mergeWorkplaceGroups(array $stations, array $departments): array
    {
        $merged = [];
        foreach ([$stations, $departments] as $group) {
            foreach ($group as $workplace) {
                $id = (int) ($workplace['id'] ?? 0);
                if ($id > 0) {
                    $merged[$id] = ['id' => $id, 'nombre' => (string) ($workplace['nombre'] ?? '')];
                }
            }
        }
        return array_values($merged);
    }

    /**
     * Resolve the Checador-only source station IDs. Dirección receives the
     * active, validated Checador allowlist. Every other profile is bound to
     * its current id_gas; generic multi-station settings from other modules
     * never widen the Checador boundary.
     * Other roles retain the existing module-scoped station resolver.
     *
     * @param array<int,int> $supportedStationIds
     * @return array<int,int>
     */
    private static function resolveStationIds(Usuario $user, array $supportedStationIds): array
    {
        if ((int) $user->id_puesto === self::ENCARGADO_PUESTO_ID) {
            $homeStationId = (int) ($user->id_gas ?? 0);
            return $homeStationId > 0 && in_array($homeStationId, $supportedStationIds, true)
                ? [$homeStationId]
                : [];
        }

        if ((int) $user->id_puesto === self::DIRECCION_OPERACIONES_PUESTO_ID) {
            return $supportedStationIds;
        }

        $homeStationId = (int) ($user->id_gas ?? 0);
        return $homeStationId > 0 && in_array($homeStationId, $supportedStationIds, true)
            ? [$homeStationId]
            : [];
    }

    /**
     * Parse a non-empty explicit positive-ID list. Unrestricted sentinels and
     * malformed values are deliberately not accepted by this boundary.
     *
     * @return array<int,int>|null
     */
    private static function positiveIdList(mixed $value): ?array
    {
        if (!is_array($value) || $value === []) {
            return null;
        }

        $ids = [];
        foreach ($value as $candidate) {
            if (is_int($candidate)) {
                $id = $candidate;
            } elseif (is_string($candidate) && ctype_digit($candidate)) {
                $id = (int) $candidate;
            } else {
                return null;
            }
            if ($id < 1) {
                return null;
            }
            $ids[] = $id;
        }

        return array_values(array_unique($ids));
    }

    /** Resolve an M06 lifecycle capability by the approved position matrix, effective grant and canonical scope. */
    public static function authorizeLifecycle(?int $requestedLocalityId, string $action): array
    {
        $deny = static fn(string $reason): array => [
            'allowed' => false,
            'reason' => $reason,
            'workplaces' => [],
        ];
        if (!in_array($action, ['resolve', 'authorize', 'reject', 'revoke'], true)) {
            return $deny('unknown_lifecycle_action');
        }

        $scope = self::authorize($requestedLocalityId);
        if (!$scope['allowed']) {
            return $scope;
        }

        try {
            $authenticated = Auth::user();
            if (!$authenticated || !Auth::check()) return $deny('unauthenticated');
            $user = Usuario::query()->where('id', (int) $authenticated->id)->where('estatus', 0)->first();
            if (!$user) return $deny('inactive_user');
            $positionId = (int) ($user->id_puesto ?? 0);
            if (!self::incidenceActionPositionEligible($positionId, strtoupper($action))) {
                return $deny($action === 'resolve' ? 'manager_position_required' : 'direction_position_required');
            }
            $permission = self::lifecyclePermission($action);
            if (!ChecadorV2PermissionService::allows((int) $user->id, $positionId, ChecadorV2PermissionService::INCIDENCE_READ)
                || $permission === null
                || !ChecadorV2PermissionService::allows((int) $user->id, $positionId, $permission)) {
                return $deny('effective_capability_denied');
            }
            return [
                'allowed' => true,
                'reason' => 'authorized',
                'workplaces' => $scope['workplaces'],
                'capability' => $action,
            ];
        } catch (Throwable) {
            return $deny('authorization_lookup_failed');
        }
    }

    /** M06 lifecycle grants are functional capabilities, not physical ACL modules. */
    private static function lifecyclePositionAllows(int $positionId, string $action): bool
    {
        $allowedPositions = match ($action) {
            'resolve' => [self::ENCARGADO_PUESTO_ID],
            'authorize', 'reject', 'revoke' => [self::DIRECCION_OPERACIONES_PUESTO_ID],
            default => [],
        };
        return in_array($positionId, $allowedPositions, true);
    }

    private static function lifecyclePermission(string $action): ?string
    {
        return match ($action) {
            'resolve' => ChecadorV2PermissionService::INCIDENCE_REVISE,
            'authorize' => ChecadorV2PermissionService::INCIDENCE_APPROVE,
            'reject' => ChecadorV2PermissionService::INCIDENCE_REJECT,
            'revoke' => ChecadorV2PermissionService::INCIDENCE_REVOKE,
            default => null,
        };
    }

    /** Canonical M06 action/position eligibility shared by writes and responsibility resolution. */
    public static function incidenceActionPositionEligible(int $positionId, string $action): bool
    {
        $action = strtoupper(trim($action));
        if ($action === 'CREATE') {
            return self::incidencePositionAllows($positionId, ChecadorV2PermissionService::INCIDENCE_CREATE);
        }
        if (in_array($action, ['CORRECT', 'REVISE'], true)) {
            return self::incidencePositionAllows($positionId, ChecadorV2PermissionService::INCIDENCE_REVISE);
        }

        $lifecycleAction = match ($action) {
            'RESOLVE' => 'resolve',
            'AUTHORIZE', 'APPROVE' => 'authorize',
            'REJECT' => 'reject',
            'REVOKE' => 'revoke',
            default => null,
        };
        return $lifecycleAction !== null && self::lifecyclePositionAllows($positionId, $lifecycleAction);
    }

    /** M06 read requires its effective capability and the existing institutional locality scope. */
    public static function authorizeIncidenceRead(?int $requestedLocalityId): array
    {
        $scope = self::authorize($requestedLocalityId);
        if (!($scope['allowed'] ?? false)) return $scope;
        try {
            $authenticated = Auth::user();
            if (!$authenticated || !Auth::check()) return ['allowed' => false, 'reason' => 'unauthenticated', 'workplaces' => []];
            $user = Usuario::query()->where('id', (int) $authenticated->id)->where('estatus', 0)->first();
            $positionId = (int) ($user->id_puesto ?? 0);
            if (!$user || !self::incidencePositionAllows($positionId, ChecadorV2PermissionService::INCIDENCE_READ)) {
                return ['allowed' => false, 'reason' => 'incidence_read_role_denied', 'workplaces' => []];
            }
            if (!ChecadorV2PermissionService::allows((int) $user->id, $positionId, ChecadorV2PermissionService::INCIDENCE_READ)) {
                return ['allowed' => false, 'reason' => 'effective_capability_denied', 'workplaces' => []];
            }
            return ['allowed' => true, 'reason' => 'authorized', 'workplaces' => $scope['workplaces']];
        } catch (Throwable) {
            return ['allowed' => false, 'reason' => 'authorization_lookup_failed', 'workplaces' => []];
        }
    }

    /** M06 creation is limited to positions 6 and 7 plus the effective grant and institutional locality scope. */
    public static function authorizeIncidenceCreate(?int $requestedLocalityId): array
    {
        $scope = self::authorizeIncidenceRead($requestedLocalityId);
        if (!($scope['allowed'] ?? false)) {
            return $scope;
        }

        try {
            $authenticated = Auth::user();
            if (!$authenticated || !Auth::check()) {
                return ['allowed' => false, 'reason' => 'unauthenticated', 'workplaces' => []];
            }
            $user = Usuario::query()->where('id', (int) $authenticated->id)->where('estatus', 0)->first();
            $positionId = (int) ($user->id_puesto ?? 0);
            if (!$user || !self::incidencePositionAllows($positionId, ChecadorV2PermissionService::INCIDENCE_CREATE)) {
                return ['allowed' => false, 'reason' => 'incidence_create_role_denied', 'workplaces' => []];
            }
            if (!ChecadorV2PermissionService::allows((int) $user->id, $positionId, ChecadorV2PermissionService::INCIDENCE_CREATE)) {
                return ['allowed' => false, 'reason' => 'effective_capability_denied', 'workplaces' => []];
            }

            return [
                'allowed' => true,
                'reason' => 'authorized',
                'workplaces' => $scope['workplaces'],
                'capability' => 'M06_CREATE',
            ];
        } catch (Throwable) {
            return ['allowed' => false, 'reason' => 'authorization_lookup_failed', 'workplaces' => []];
        }
    }

    /** M06 content revisions require the distinct effective correction capability. */
    public static function authorizeIncidenceRevision(?int $requestedLocalityId): array
    {
        $scope = self::authorizeIncidenceRead($requestedLocalityId);
        if (!($scope['allowed'] ?? false)) return $scope;
        try {
            $authenticated = Auth::user();
            if (!$authenticated || !Auth::check()) return ['allowed' => false, 'reason' => 'unauthenticated', 'workplaces' => []];
            $user = Usuario::query()->where('id', (int) $authenticated->id)->where('estatus', 0)->first();
            $positionId = (int) ($user->id_puesto ?? 0);
            if (!$user || !self::incidencePositionAllows($positionId, ChecadorV2PermissionService::INCIDENCE_REVISE)) {
                return ['allowed' => false, 'reason' => 'incidence_revision_role_denied', 'workplaces' => []];
            }
            if (!ChecadorV2PermissionService::allows((int) $user->id, $positionId, ChecadorV2PermissionService::INCIDENCE_REVISE)) {
                return ['allowed' => false, 'reason' => 'effective_capability_denied', 'workplaces' => []];
            }
            return ['allowed' => true, 'reason' => 'authorized', 'workplaces' => $scope['workplaces'], 'capability' => 'M06_CORRECT'];
        } catch (Throwable) {
            return ['allowed' => false, 'reason' => 'authorization_lookup_failed', 'workplaces' => []];
        }
    }

    /** M06 capability eligibility is a role allowlist; a role never supplies a grant or locality scope. */
    private static function incidencePositionAllows(int $positionId, string $permission): bool
    {
        $allowedPositions = match ($permission) {
            ChecadorV2PermissionService::INCIDENCE_READ => [
                self::ENCARGADO_PUESTO_ID,
                self::ASISTENTE_ADMINISTRATIVO_PUESTO_ID,
                self::DIRECCION_OPERACIONES_PUESTO_ID,
            ],
            ChecadorV2PermissionService::INCIDENCE_CREATE,
            ChecadorV2PermissionService::INCIDENCE_REVISE => [
                self::ENCARGADO_PUESTO_ID,
                self::ASISTENTE_ADMINISTRATIVO_PUESTO_ID,
            ],
            default => [],
        };
        return in_array($positionId, $allowedPositions, true);
    }

    /**
     * Administrative evaluation is executable with either dedicated
     * resolution or authorization edit permission. The API repeats this
     * check; Portal3 mirrors it before sending the command.
     *
     * @return array{allowed:bool,reason:string,workplaces:array<int,array{id:int,nombre:string}>}
     */
    public static function authorizeEvaluation(?int $requestedLocalityId = null): array
    {
        $scope = self::authorize($requestedLocalityId);
        if (!($scope['allowed'] ?? false)) {
            return $scope;
        }
        try {
            $user = Auth::user();
            if (!$user) {
                return ['allowed' => false, 'reason' => 'unauthenticated', 'workplaces' => []];
            }
            $resolution = ModuloDptoOperativoService::getPermiso((int) $user->id, self::RESOLUTION_MODULE_KEY);
            $authorization = ModuloDptoOperativoService::getPermiso((int) $user->id, self::AUTHORIZATION_MODULE_KEY);
            if (empty($resolution['editar']) && empty($authorization['editar'])) {
                return ['allowed' => false, 'reason' => 'evaluation_permission_denied', 'workplaces' => []];
            }
            return [
                'allowed' => true,
                'reason' => 'authorized',
                'workplaces' => $scope['workplaces'],
            ];
        } catch (Throwable) {
            return ['allowed' => false, 'reason' => 'authorization_lookup_failed', 'workplaces' => []];
        }
    }

    /** Explicit human FALTA confirmation is Direction-only under B01. */
    public static function authorizeFalta(?int $requestedLocalityId = null): array
    {
        $scope = self::authorize($requestedLocalityId);
        if (!($scope['allowed'] ?? false)) {
            return $scope;
        }
        if ((int) ($scope['position_id'] ?? 0) !== self::DIRECCION_OPERACIONES_PUESTO_ID) {
            return ['allowed' => false, 'reason' => 'falta_role_required', 'workplaces' => []];
        }
        try {
            $user = Auth::user();
            if (!$user) {
                return ['allowed' => false, 'reason' => 'unauthenticated', 'workplaces' => []];
            }
            $authorization = ModuloDptoOperativoService::getPermiso((int) $user->id, self::AUTHORIZATION_MODULE_KEY);
            if (empty($authorization['editar'])) {
                return ['allowed' => false, 'reason' => 'falta_permission_denied', 'workplaces' => []];
            }
            return [
                'allowed' => true,
                'reason' => 'authorized',
                'workplaces' => $scope['workplaces'],
            ];
        } catch (Throwable) {
            return ['allowed' => false, 'reason' => 'authorization_lookup_failed', 'workplaces' => []];
        }
    }

    /** B03 adjustment writes require the effective module edit permission and station scope. */
    public static function authorizeAdjustmentWrite(?int $requestedLocalityId = null): array
    {
        $scope = self::authorize($requestedLocalityId);
        if (!($scope['allowed'] ?? false)) return $scope;
        try {
            $user = Auth::user();
            if (!$user) return ['allowed' => false, 'reason' => 'unauthenticated', 'workplaces' => []];
            $permission = ModuloDptoOperativoService::getPermiso((int) $user->id, self::ADJUSTMENT_MODULE_KEY);
            if (empty($permission['editar'])) {
                return ['allowed' => false, 'reason' => 'adjustment_permission_denied', 'workplaces' => []];
            }
            return ['allowed' => true, 'reason' => 'authorized', 'workplaces' => $scope['workplaces']];
        } catch (Throwable) {
            return ['allowed' => false, 'reason' => 'authorization_lookup_failed', 'workplaces' => []];
        }
    }

    /**
     * ModuleStationService returns IDs in the module's configured station
     * space. Resolve the other catalog only through a one-to-one numlista.
     *
     * @param array<int,int> $stationIds in tb_estaciones ID space
     * @return array<int, array{id:int,nombre:string}>
     */
    public static function resolveActiveStationIdForLocality(int $localityId): ?int
    {
        if ($localityId < 1) {
            return null;
        }

        try {
            // Reuse the established station/locality converter, then validate
            // its result through this service's unique, active station bridge.
            $stationIds = MultiestacionService::convertIds(
                [$localityId],
                MultiestacionService::TABLA_RH_LOCALIDADES,
                MultiestacionService::TABLA_ESTACIONES
            );
            if (count($stationIds) !== 1) {
                return null;
            }

            $stationId = (int) $stationIds[0];
            $mappedLocalities = self::mapStationIdsToUniqueLocalities([$stationId]);
            if ($stationId < 1
                || count($mappedLocalities) !== 1
                || (int) ($mappedLocalities[0]['id'] ?? 0) !== $localityId) {
                return null;
            }

            return $stationId;
        } catch (Throwable) {
            return null;
        }
    }

    private static function mapStationIdsToUniqueLocalities(array $stationIds): array
    {
        $mapped = [];

        foreach ($stationIds as $sourceId) {
            $sourceId = (int) $sourceId;
            if ($sourceId < 1) {
                return [];
            }

            // The approved Checador configuration uses tb_estaciones IDs.
            // estatus=0 is the active value established by the existing
            // Temporary Access security contract; inactive history is not
            // implicitly exposed through this report.
            $stationRow = Estacion::query()->where('id', $sourceId)->first();
            if (!$stationRow) {
                return [];
            }
            if ((int) $stationRow->estatus !== 0) {
                // Inactive catalog rows are not part of the current scope.
                continue;
            }

            $numlista = (int) ($stationRow->numlista ?? 0);
            if ($numlista < 1
                || Estacion::query()->where('numlista', $numlista)->count() !== 1
                || RhLocalidad::query()->where('numlista', $numlista)->count() !== 1) {
                return [];
            }
            $locality = RhLocalidad::query()->where('numlista', $numlista)->first();
            if (!$locality) {
                return [];
            }
            $mappedId = (int) $locality->id;
            $name = (string) $locality->localidad;

            $mapped[$mappedId] = ['id' => $mappedId, 'nombre' => $name];
        }

        return array_values($mapped);
    }
}
