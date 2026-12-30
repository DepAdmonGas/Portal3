<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Models\Modulo;
use App\Models\Usuario;
use Illuminate\Database\Capsule\Manager as Capsule;
use Throwable;

/** Institutional administration for the closed Checador V2 capability catalog. */
final class ChecadorPermissionGrantAdminService
{
    private const GRANT_TABLE = 'op_rh_v2_permission_grants';
    private const AUDIT_TABLE = 'op_rh_v2_m11_configuration_audit';
    private const AUDIT_COLUMN = 'permission_change_json';
    public const SOURCE = 'PORTAL3_CHECADOR_CAPABILITY_ADMIN_V1';
    public const CONTEXT_OPERATIONAL = 'OPERATIONAL';
    public const CONTEXT_SYSTEMS = 'SYSTEMS';
    public const CONTEXT_SYSTEMS_REMOTE = 'SYSTEMS_REMOTE';
    /** Historical catalog key used by the local ACL bootstrap and compatibility checks. */
    public const SYSTEMS_PERMISSION_KEY = 'configuracion-checador-capacidades';

    /** @var array<string,array{label:string,description:string,positions:list<int>,individual_positions?:list<int>}> */
    private const CATALOG = [
        'checador.incidencias.leer' => ['label' => 'Consultar incidencias', 'description' => 'Consultar incidencias dentro del alcance Checador autorizado.', 'positions' => [6, 7, 13]],
        'checador.incidencias.crear' => ['label' => 'Crear incidencias', 'description' => 'Registrar solicitudes de incidencia.', 'positions' => [6, 7]],
        'checador.incidencias.corregir' => ['label' => 'Corregir incidencias', 'description' => 'Corregir solicitudes de incidencia.', 'positions' => [6, 7]],
        'checador.incidencias.autorizar' => ['label' => 'Autorizar incidencias', 'description' => 'Autorizar solicitudes de incidencia conforme a M11 y las responsabilidades vigentes.', 'positions' => [6, 13]],
        'checador.incidencias.rechazar' => ['label' => 'Rechazar incidencias', 'description' => 'Rechazar solicitudes de incidencia conforme a las responsabilidades vigentes.', 'positions' => [6, 13]],
        'checador.incidencias.revocar' => ['label' => 'Revocar incidencias', 'description' => 'Revocar incidencias autorizadas conforme a las responsabilidades vigentes.', 'positions' => [6, 13]],
        'checador.incidencias.configurar' => ['label' => 'Configurar responsabilidades', 'description' => 'Publicar responsabilidades administrativas.', 'positions' => [13]],
        'checador.configuracion.incidencias_autorizacion.editar' => [
            'label' => 'Configurar autorización de incidencias',
            'description' => 'Editar la política M11 de autorización de incidencias exclusivamente para Dirección.',
            'positions' => [13],
        ],
        ChecadorV2PermissionService::ATTENDANCE_POLICY_READ => [
            'label' => 'Consultar reglas de asistencia',
            'description' => 'Consultar la política laboral vigente de una localidad autorizada; no concede facultad para crear versiones.',
            'positions' => [6, 13, 25],
            'individual_positions' => [25],
        ],
        ChecadorV2PermissionService::ATTENDANCE_POLICY_INITIALIZE => [
            'label' => 'Inicializar reglas de asistencia',
            'description' => 'Registrar la primera política M11 en una estación autorizada individualmente.',
            'positions' => [],
            'individual_positions' => [25],
        ],
        ChecadorV2PermissionService::ATTENDANCE_POLICY_EDIT => [
            'label' => 'Editar reglas de asistencia',
            'description' => 'Registrar una nueva vigencia de retardo e incidencias conforme a las responsabilidades autorizadas.',
            'positions' => [6, 13],
        ],
        ChecadorV2PermissionService::PERIOD_CONFIGURATION_EDIT => [
            'label' => 'Configurar periodicidad laboral',
            'description' => 'Registrar versiones de periodicidad por localidad; no modifica las reglas de asistencia M11.',
            'positions' => [25],
            'individual_positions' => [25],
        ],
        ChecadorV2PermissionService::JOURNEY_READ => [
            'label' => 'Consultar jornadas laborales',
            'description' => 'Consultar jornadas persistidas dentro del alcance Checador autorizado; no habilita rutas de Journey desactivadas.',
            'positions' => [6, 13],
            'individual_positions' => [25],
        ],
        ChecadorV2PermissionService::SCHEDULE_READ => [
            'label' => 'Consultar horarios laborales',
            'description' => 'Consultar horarios por localidad con alcance Checador vigente.',
            'positions' => [6, 13, 25],
            'individual_positions' => [25],
        ],
        ChecadorV2PermissionService::SCHEDULE_EDIT => [
            'label' => 'Editar horarios laborales',
            'description' => 'Crear y actualizar horarios futuros por localidad con alcance Checador vigente.',
            'positions' => [6, 13, 25],
            'individual_positions' => [25],
        ],
        ChecadorV2PermissionService::STATION_TEMPLATE_ADMIN => [
            'label' => 'Administrar plantillas locales de estación',
            'description' => 'Crear y versionar plantillas locales solo para estaciones autorizadas; no concede programación, reglas laborales ni administración de plantillas globales.',
            'positions' => [6],
            'individual_positions' => [6],
        ],
        ChecadorV2PermissionService::TEMPLATE_ADMIN => [
            'label' => 'Administrar plantillas de turno de estación',
            'description' => 'Crear versiones y personalizar plantillas solo para estaciones autorizadas; no autoriza programación, reglas laborales ni cambios a plantillas globales.',
            'positions' => [25],
            'individual_positions' => [25],
        ],
        ChecadorV2PermissionService::READER_PROFILE_READ => [
            'label' => 'Consultar perfil técnico del lector',
            'description' => 'Consultar la configuración no secreta del lector en una estación autorizada.',
            'positions' => [6, 13, 25],
            'individual_positions' => [25],
        ],
        ChecadorV2PermissionService::READER_PROFILE_EDIT => [
            'label' => 'Editar perfil técnico del lector',
            'description' => 'Actualizar el perfil de conexión del lector en una estación autorizada; los secretos permanecen de escritura única y no se exponen.',
            'positions' => [6, 13, 25],
            'individual_positions' => [25],
        ],
        ChecadorV2PermissionService::POSITION_CATALOG_READ => [
            'label' => 'Consultar catálogo de puestos',
            'description' => 'Consultar el catálogo institucional de puestos cuando se dispone de alcance completo y permiso específico.',
            'positions' => [13],
            'individual_positions' => [25],
        ],
        ChecadorV2PermissionService::POSITION_CATALOG_EDIT => [
            'label' => 'Administrar catálogo de puestos',
            'description' => 'Administrar el catálogo institucional de puestos con alcance completo y permiso específico.',
            'positions' => [13],
            'individual_positions' => [25],
        ],
        ChecadorV2PermissionService::PORTAL_WORKER_IDENTITY_MANAGE => [
            'label' => 'Administrar vínculo de cuenta Portal con empleado',
            'description' => 'Vincular y revocar de forma auditable una cuenta Portal3 con un expediente laboral autorizado.',
            'positions' => [13],
            'individual_positions' => [25],
        ],
        ChecadorV2PermissionService::REMOTE_ATTENDANCE_TECHNICAL => [
            'label' => 'Configurar vínculos de asistencia remota',
            'description' => 'Consultar expedientes y administrar vínculos de cuenta en estaciones autorizadas individualmente.',
            'positions' => [],
            'individual_positions' => [25],
        ],
        ChecadorV2PermissionService::REMOTE_ATTENDANCE_MANAGE => [
            'label' => 'Administrar autorizaciones de asistencia remota',
            'description' => 'Vincular cuentas Portal3 existentes y administrar autorizaciones remotas por persona dentro del alcance Checador autorizado.',
            'positions' => [6, 13, 25],
        ],
        ChecadorV2PermissionService::SYSTEMS_ADMIN_READ => [
            'label' => 'Consultar Checador multiestación (Sistemas)',
            'description' => 'Consultar Asistencia del día en estaciones activas con alcance Checador y multiestación explícitamente autorizados.',
            'positions' => [25],
        ],
        'checador-v2-dispositivos.leer' => [
            'label' => 'Consultar dispositivos',
            'description' => 'Consultar el estado de dispositivos dentro del alcance Checador autorizado.',
            'positions' => [6, 13, 25],
            'individual_positions' => [25],
        ],
        'checador.dispositivos.vincular' => [
            'label' => 'Vincular dispositivos',
            'description' => 'Generar, renovar o revocar la vinculación dentro de la estación autorizada.',
            'positions' => [6, 25],
            'individual_positions' => [25],
        ],
        'checador.dispositivos.biometria.administrar' => [
            'label' => 'Administrar autorización biométrica del dispositivo',
            'description' => 'Administrar el grant biométrico del dispositivo; requiere además vinculación de dispositivo y no autoriza escrituras de huellas de personal.',
            'positions' => [6, 25],
            'individual_positions' => [25],
        ],
        'checador.admin_pin.emitir' => [
            'label' => 'Emitir PIN de configuración',
            'description' => 'Autorizar la emisión del PIN administrativo exclusivamente para Encargados.',
            'positions' => [6],
        ],
        'checador.admin_pin.revocar' => [
            'label' => 'Revocar PIN o sesión de configuración',
            'description' => 'Autorizar la revocación del PIN o sesión administrativa exclusivamente para Encargados.',
            'positions' => [6],
        ],
    ];

    /** Effective ACL for the selected surface plus complete locality scope for global grants. */
    public function actorAccess(int $actorId, string $context = self::CONTEXT_OPERATIONAL): array
    {
        $denied = ['show_entry' => false, 'can_read' => false, 'can_write' => false, 'reason' => 'permission_denied', 'workplaces' => []];
        try {
            $authenticated = Auth::user();
            if (!Auth::check() || !$authenticated || (int) $authenticated->id !== $actorId) {
                $denied['reason'] = 'unauthenticated';
                return $denied;
            }
            $actor = Usuario::query()->where('id', $actorId)->where('estatus', 0)->first(['id']);
            if ($actor === null) {
                $denied['reason'] = 'inactive_user';
                return $denied;
            }

            if (in_array($context, [self::CONTEXT_SYSTEMS, self::CONTEXT_SYSTEMS_REMOTE], true)) {
                // Existing Configuración plus effective RH/Checador ACL is the
                // bootstrap path for this panel; no special module record or
                // SYSTEMS_ADMIN_READ grant is required to manage capabilities.
                if (!Modulo::query()->where('clave', 'configuracion')->where('activo', 1)->exists()) {
                    $denied['reason'] = 'configuration_module_unavailable';
                    return $denied;
                }
                $configurationPermissions = ModuloService::getPermiso($actorId, 'configuracion');
                if ((int) ($configurationPermissions['leer'] ?? 0) !== 1) {
                    $denied['reason'] = 'configuration_acl_read_denied';
                    return $denied;
                }
                $systemsScope = ChecadorAccessService::authorizeSystemsAdministrativeRead();
                if (empty($systemsScope['allowed'])) {
                    $denied['reason'] = (string) ($systemsScope['reason'] ?? 'systems_scope_denied');
                    return $denied;
                }
                // Changing a grant affects all its principal's localities. Remote
                // actions instead recheck the specific locality on every request.
                if ($context === self::CONTEXT_SYSTEMS
                    && !ChecadorAccessService::hasCompleteConfiguredWorkplaceScope($systemsScope)) {
                    $denied['reason'] = 'global_scope_required';
                    return $denied;
                }
                $parentPermissions = is_array($systemsScope['module_permissions'] ?? null)
                    ? $systemsScope['module_permissions']
                    : [];
                $canWrite = (int) ($configurationPermissions['editar'] ?? 0) === 1
                    && (int) ($parentPermissions['editar'] ?? 0) === 1;
                return [
                    'show_entry' => true,
                    'can_read' => true,
                    'can_write' => $canWrite,
                    'reason' => $canWrite ? 'authorized' : 'read_only',
                    'workplaces' => $systemsScope['workplaces'] ?? [],
                    'station_workplaces' => $systemsScope['station_workplaces'] ?? [],
                    'department_workplaces' => $systemsScope['department_workplaces'] ?? [],
                ];
            }

            if ($context !== self::CONTEXT_OPERATIONAL) {
                $denied['reason'] = 'authorization_context_invalid';
                return $denied;
            }

            $checadorScope = ChecadorAccessService::authorize();
            if (empty($checadorScope['allowed'])) {
                $denied['reason'] = 'checador_access_denied';
                return $denied;
            }

            $rh = ModuloDptoOperativoService::getPermiso($actorId, 'recursos-humanos');
            $hasChecador = false;
            foreach ($rh['submenus'] ?? [] as $submenu) {
                if (($submenu['clave'] ?? '') === ChecadorAccessService::MODULE_KEY) $hasChecador = true;
            }
            if (!$hasChecador || (int) ($rh['leer'] ?? 0) !== 1) {
                $denied['reason'] = 'checador_acl_read_denied';
                return $denied;
            }

            $fullScope = ChecadorAccessService::hasCompleteConfiguredWorkplaceScope($checadorScope);
            if (!$fullScope) {
                return [
                    'show_entry' => true,
                    'can_read' => false,
                    'can_write' => false,
                    'reason' => 'global_scope_required',
                    'workplaces' => $checadorScope['workplaces'] ?? [],
                ];
            }

            return [
                'show_entry' => true,
                'can_read' => true,
                'can_write' => (int) ($rh['editar'] ?? 0) === 1,
                'reason' => (int) ($rh['editar'] ?? 0) === 1 ? 'authorized' : 'read_only',
                'workplaces' => $checadorScope['workplaces'] ?? [],
            ];
        } catch (Throwable) {
            $denied['reason'] = 'authorization_unavailable';
            return $denied;
        }
    }

    /** Active principal directory limited to positions covered by the closed capability catalog. */
    public function targetDirectory(int $actorId, string $context = self::CONTEXT_OPERATIONAL): array
    {
        $actorAccess = $this->actorAccess($actorId, $context);
        if (empty($actorAccess['can_read'])) {
            return ['ok' => false, 'positions' => [], 'users' => [], 'error' => 'permission_denied'];
        }
        try {
            $actor = Usuario::query()->where('id', $actorId)->where('estatus', 0)->first(['id', 'id_puesto']);
            if ($actor === null) return ['ok' => false, 'positions' => [], 'users' => [], 'error' => 'permission_denied'];
            $positionIds = self::catalogPositionIds('POSITION');
            $userPositionIds = self::catalogPositionIds('USER');
            $eligiblePositionIds = array_values(array_unique(array_merge($positionIds, $userPositionIds)));
            $eligiblePositions = Capsule::connection('default')->table('tb_puestos')
                ->where('estatus', 0)->whereIn('id', $eligiblePositionIds)
                ->orderBy('tipo_puesto')->get(['id', 'tipo_puesto'])
                ->map(static fn($row): array => ['id' => (int) $row->id, 'name' => (string) $row->tipo_puesto])
                ->all();
            $positionNames = [];
            foreach ($eligiblePositions as $position) $positionNames[$position['id']] = $position['name'];
            $catalogPositions = array_values(array_filter(
                $eligiblePositions,
                static fn(array $position): bool => in_array($position['id'], $positionIds, true)
            ));
            $positions = array_map(static function (array $position) use ($actorAccess, $actor): array {
                $isOwnPosition = $position['id'] === (int) $actor->id_puesto;
                $canManage = !empty($actorAccess['can_write']) && !$isOwnPosition;
                return $position + [
                    'can_manage' => $canManage,
                    'read_only_reason' => $isOwnPosition
                        ? 'own_position'
                        : (!empty($actorAccess['can_write']) ? null : 'read_only_administrator'),
                ];
            }, $catalogPositions);
            $users = Usuario::query()->where('estatus', 0)->where('id', '<>', $actorId)->whereIn('id_puesto', $userPositionIds)
                ->orderBy('nombre')->get(['id', 'nombre', 'usuario', 'id_puesto'])
                ->map(static fn($row): array => [
                    'id' => (int) $row->id,
                    'name' => (string) $row->nombre,
                    'username' => trim((string) ($row->usuario ?? '')),
                    'position_id' => (int) $row->id_puesto,
                    'position_name' => $positionNames[(int) $row->id_puesto] ?? '',
                ])->all();
            return ['ok' => true, 'positions' => $positions, 'users' => $users, 'error' => null];
        } catch (Throwable) {
            return ['ok' => false, 'positions' => [], 'users' => [], 'error' => 'directory_unavailable'];
        }
    }

    /** Recent append-only permission audit entries, optionally for one principal. */
    public function auditHistory(
        int $actorId,
        ?string $principalType = null,
        ?int $principalId = null,
        string $context = self::CONTEXT_OPERATIONAL
    ): array
    {
        if (empty($this->actorAccess($actorId, $context)['can_read'])) {
            return ['status' => 'permission_denied', 'items' => []];
        }
        try {
            $schema = $this->schemaStatus();
            if (!$schema['audit_ready']) return ['status' => 'unavailable', 'items' => []];
            $keys = array_keys(self::CATALOG);
            $rows = Capsule::connection('default')->table(self::AUDIT_TABLE)
                ->where('entity_type', 'CHECADOR_PERMISSION')->whereIn('permission_key', $keys)
                ->orderByDesc('id')->limit(250)
                ->get(['id', 'actor_portal_user_id', 'permission_key', 'action', self::AUDIT_COLUMN, 'created_at_utc']);
            $items = [];
            $actorIds = [];
            foreach ($rows as $row) {
                $change = json_decode((string) $row->{self::AUDIT_COLUMN}, true);
                if (!is_array($change)) continue;
                $type = strtoupper((string) ($change['principal_type'] ?? ''));
                $id = filter_var($change['principal_id'] ?? null, FILTER_VALIDATE_INT);
                if (!in_array($type, ['POSITION', 'USER'], true) || !$id || $id < 1) continue;
                if ($principalType !== null && ($type !== strtoupper($principalType) || $id !== $principalId)) continue;
                $actorIdForRow = (int) $row->actor_portal_user_id;
                $actorIds[$actorIdForRow] = $actorIdForRow;
                $items[] = [
                    'id' => (int) $row->id,
                    'actor_id' => $actorIdForRow,
                    'permission_key' => (string) $row->permission_key,
                    'action' => (string) $row->action,
                    'principal_type' => $type,
                    'principal_id' => $id,
                    'reason' => (string) ($change['reason'] ?? ''),
                    'validity_mode' => isset($change['validity_mode']) ? (string) $change['validity_mode'] : null,
                    'before' => is_array($change['before'] ?? null) ? $change['before'] : [],
                    'after' => is_array($change['after'] ?? null) ? $change['after'] : [],
                    'created_at_utc' => (string) $row->created_at_utc,
                ];
            }
            $actorNames = $actorIds === [] ? [] : Usuario::query()->whereIn('id', array_values($actorIds))
                ->pluck('nombre', 'id')->all();
            foreach ($items as &$item) $item['actor_name'] = (string) ($actorNames[$item['actor_id']] ?? ('Usuario ' . $item['actor_id']));
            unset($item);
            return ['status' => 'ready', 'items' => $items];
        } catch (Throwable) {
            return ['status' => 'unavailable', 'items' => []];
        }
    }

    /** Read-only projection. Missing audit DDL does not block viewing grants. */
    public function positionPanel(int $actorId, int $positionId, string $context = self::CONTEXT_OPERATIONAL): array
    {
        return $this->panel($actorId, 'POSITION', $positionId, $context);
    }

    /** Read-only projection. Missing audit DDL does not block viewing grants. */
    public function userPanel(int $actorId, int $userId, string $context = self::CONTEXT_OPERATIONAL): array
    {
        return $this->panel($actorId, 'USER', $userId, $context);
    }

    /**
     * Persist one explicit allow/deny or restore a user's inheritance.
     * Every decision is re-authorized and audited in the same transaction.
     *
     * @return array{ok:bool,code:string}
     */
    public function update(
        int $actorId,
        string $principalType,
        int $principalId,
        string $permissionKey,
        string $decision,
        string $reason,
        string $expectedState,
        ?string $validFromUtc = null,
        ?string $validUntilUtc = null,
        ?string $validityMode = null,
        string $authorizationContext = self::CONTEXT_OPERATIONAL,
        ?int $technicalWorkplaceId = null
    ): array {
        $principalType = strtoupper(trim($principalType));
        $permissionKey = trim($permissionKey);
        $decision = strtolower(trim($decision));
        $reason = trim($reason);

        $validityMode = $validityMode === null
            ? ($validUntilUtc !== null ? 'temporary' : null)
            : strtolower(trim($validityMode));

        if (!in_array($principalType, ['POSITION', 'USER'], true)
            || $principalId < 1
            || !isset(self::CATALOG[$permissionKey])
            || !in_array($decision, ['allow', 'deny', 'inherit', 'revoke'], true)
            || ($principalType === 'POSITION' && $decision === 'inherit')
            || preg_match('/\A[a-f0-9]{64}\z/i', $expectedState) !== 1
            || mb_strlen($reason, 'UTF-8') < 5
            || mb_strlen($reason, 'UTF-8') > 200
            || preg_match('/(?:password|contrase(?:n|ñ)a|secret|secreto)\s*[:=]|\bBearer\s+[A-Za-z0-9._~-]{20,}|\b(?:pin|token)\s*[:=]\s*\S{4,}|\b[0-9]{6}\b|\b[a-f0-9]{32,}\b/i', $reason) === 1) {
            return ['ok' => false, 'code' => 'invalid_input'];
        }

        try {
            $target = $this->resolveTarget($principalType, $principalId);
            if ($target === null) return ['ok' => false, 'code' => 'principal_unavailable'];
            if (!$this->isManager($actorId, $authorizationContext)) return ['ok' => false, 'code' => 'administrator_permission_denied'];
            if (!$this->targetIsInScope($actorId, $principalType, $principalId, $target['position_id'])) {
                return ['ok' => false, 'code' => 'principal_out_of_scope'];
            }
            if (!self::capabilityApplies($permissionKey, $principalType, $target['position_id'])) {
                return ['ok' => false, 'code' => 'capability_not_applicable'];
            }
            if ($principalType === 'USER' && $decision === 'inherit' && $target['position_id'] < 1) {
                return ['ok' => false, 'code' => 'principal_unavailable'];
            }
            $isAuth = in_array($permissionKey, ChecadorV2PermissionService::temporalCapabilitiesForPosition($target['position_id']), true);
            if ($decision === 'revoke' && !$isAuth) return ['ok' => false, 'code' => 'invalid_input'];
            $requiresNewWindow = $isAuth && in_array($decision, ['allow', 'deny'], true);
            $validity = $requiresNewWindow ? self::parseValidity($validFromUtc, $validUntilUtc, $validityMode) : null;
            if ($requiresNewWindow && $validity === null) return ['ok' => false, 'code' => 'invalid_validity'];
            $scopedTechnical = ChecadorV2PermissionService::isWorkplaceScopedTechnicalGrant($permissionKey);
            if ($scopedTechnical && $decision === 'allow'
                && (($technicalWorkplaceId ?? 0) < 1 || $validityMode !== 'temporary')) {
                return ['ok' => false, 'code' => 'technical_workplace_required'];
            }


            $schema = $this->schemaStatus();
            if (!$schema['grant_ready']) return ['ok' => false, 'code' => 'grant_schema_unavailable'];
            if ($scopedTechnical && !$schema['technical_scope_ready']) {
                return ['ok' => false, 'code' => 'technical_scope_schema_unavailable'];
            }

            if (!$schema['audit_ready']) return ['ok' => false, 'code' => 'audit_schema_pending'];
            if ($isAuth && !$schema['validity_ready']) return ['ok' => false, 'code' => 'grant_validity_unavailable'];
            if ($requiresNewWindow && $validityMode === 'permanent' && !$schema['permanent_ready']) {
                return ['ok' => false, 'code' => 'permanent_validity_unavailable'];
            }

            Capsule::connection('default')->transaction(function () use (
                $actorId,
                $principalType,
                $principalId,
                $permissionKey,
                $decision,
                $reason,
                $expectedState,
                $target,
                $isAuth,
                $validity,
                $validityMode,
                $requiresNewWindow,
                $authorizationContext,
                $scopedTechnical,
                $technicalWorkplaceId
            ): void {
                // AUTH grant mutations share the same ACL serialization point
                // as responsibility publication. Keep the five pre-existing
                // device/PIN capabilities on their established write path.
                if ($isAuth) ChecadorAclSerializationService::lockForPublication();
                $this->lockTarget($principalType, $principalId, $target['position_id']);
                if (!$this->isManager($actorId, $authorizationContext)) {
                    throw new \DomainException('administrator_permission_denied');
                }
                if (!$this->targetIsInScope($actorId, $principalType, $principalId, $target['position_id'])) {
                    throw new \DomainException('principal_out_of_scope');
                }
                if (!self::capabilityApplies($permissionKey, $principalType, $target['position_id'])) {
                    throw new \DomainException('capability_not_applicable');
                }

                $db = Capsule::connection('default');
                $direct = $this->lockedGrant($permissionKey, $principalType, $principalId);
                $positionGrant = $principalType === 'USER'
                    ? $this->lockedGrant($permissionKey, 'POSITION', $target['position_id'])
                    : null;
                $currentToken = self::stateToken($principalType, $direct, $positionGrant);
                if (!hash_equals($currentToken, $expectedState)) {
                    throw new \DomainException('state_stale');
                }

                // The only grant principals that can affect this actor are its
                // own USER row and current institutional position row. Both are
                // rejected by targetIsInScope(), including changes to denials,
                // revocations, and future-dated grants. This is deliberately
                // checked again after the ACL and principal locks are held.
                if (!$this->targetIsInScope($actorId, $principalType, $principalId, $target['position_id'])) {
                    throw new \DomainException('principal_out_of_scope');
                }

                if ($decision === 'inherit' && $direct === null) {
                    throw new \DomainException('already_inherited');
                }
                if ($decision === 'revoke' && $direct === null) {
                    throw new \DomainException('grant_not_found');
                }
                if ($decision === 'revoke' && (int) $direct->active !== 1) {
                    throw new \DomainException('grant_already_revoked');
                }
                // A pre-validity AUTH row is historical evidence. Never turn it
                // into a newly managed grant by inventing or applying a window.
                if ($isAuth && $direct !== null
                    && ($direct->valid_from_utc === null
                        || ($direct->valid_until_utc === null && (string) ($direct->source_task ?? '') !== self::SOURCE))) {
                    throw new \DomainException('historical_auth_grant_immutable');
                }

                $actorTimeline = $isAuth ? $this->captureActorEffectiveTimeline($actorId) : null;

                $scopedWorkplace = $scopedTechnical && isset($direct->technical_workplace_id)
                    ? (int) $direct->technical_workplace_id : null;
                if ($scopedTechnical && $decision === 'allow') {
                    $actorScope = $this->actorAccess($actorId, $authorizationContext);
                    $targetUser = Usuario::query()->where('id', $principalId)->where('estatus', 0)->first();
                    if ($targetUser === null || !in_array($technicalWorkplaceId, array_column($this->technicalWorkplaces($actorScope, $targetUser), 'id'), true)) {
                        throw new \DomainException('technical_workplace_out_of_scope');
                    }
                    $scopedWorkplace = $technicalWorkplaceId;
                }
                $before = self::auditSnapshot($direct);
                $grantId = $direct === null ? null : (int) $direct->id;
                if ($decision === 'inherit') {
                    $db->table(self::GRANT_TABLE)
                        ->where('id', (int) $direct->id)
                        ->where('permission_key', $permissionKey)
                        ->where('principal_type', 'USER')
                        ->where('principal_id', $principalId)
                        ->delete();
                    $after = ['assigned' => false];
                    $action = 'RESTORE_INHERITANCE';
                } elseif ($direct !== null) {
                    $values = [
                        'granted' => $decision === 'allow' ? 1 : 0,
                        'active' => $decision === 'revoke' ? 0 : 1,
                        'reason' => $reason,
                        'source_task' => self::SOURCE,
                        'updated_by_user_id' => $actorId,
                        'updated_at_utc' => $this->utcTimestampExpression($db),
                    ];
                    if ($requiresNewWindow) $values += ['valid_from_utc' => $validity[0], 'valid_until_utc' => $validity[1]];
                    if ($scopedTechnical) $values['technical_workplace_id'] = $scopedWorkplace;
                    $db->table(self::GRANT_TABLE)->where('id', (int) $direct->id)->update($values);
                    $grantId = (int) $direct->id;
                    $action = $decision === 'revoke' ? 'REVOKE' : ($decision === 'allow' ? 'SET_ALLOW' : 'SET_DENY');
                } else {
                    $values = [
                        'permission_key' => $permissionKey,
                        'principal_type' => $principalType,
                        'principal_id' => $principalId,
                        'granted' => $decision === 'allow' ? 1 : 0,
                        'active' => $decision === 'revoke' ? 0 : 1,
                        'reason' => $reason,
                        'source_task' => self::SOURCE,
                        'updated_by_user_id' => $actorId,
                        'created_at_utc' => $this->utcTimestampExpression($db),
                        'updated_at_utc' => $this->utcTimestampExpression($db),
                    ];
                    if ($requiresNewWindow) $values += ['valid_from_utc' => $validity[0], 'valid_until_utc' => $validity[1]];
                    if ($scopedTechnical) $values['technical_workplace_id'] = $scopedWorkplace;
                    $grantId = (int) $db->table(self::GRANT_TABLE)->insertGetId($values);
                    $action = $decision === 'revoke' ? 'REVOKE' : ($decision === 'allow' ? 'SET_ALLOW' : 'SET_DENY');
                }

                $afterRow = $decision === 'inherit'
                    ? null
                    : $db->table(self::GRANT_TABLE)->where('permission_key', $permissionKey)
                        ->where('principal_type', $principalType)->where('principal_id', $principalId)->first();
                if ($decision !== 'inherit'
                    && ($afterRow === null
                        || (int) $afterRow->active !== ($decision === 'revoke' ? 0 : 1)
                        || (int) $afterRow->granted !== ($decision === 'allow' ? 1 : 0)
                        || (string) $afterRow->reason !== $reason
                        || (string) $afterRow->source_task !== self::SOURCE
                        || (int) $afterRow->updated_by_user_id !== $actorId
                        || ($scopedTechnical && (isset($afterRow->technical_workplace_id)
                            ? (int) $afterRow->technical_workplace_id : null) !== $scopedWorkplace)
                        || ($requiresNewWindow && ((string) $afterRow->valid_from_utc !== $validity[0]
                            || ($afterRow->valid_until_utc === null ? null : (string) $afterRow->valid_until_utc) !== $validity[1])))) {
                    throw new \RuntimeException('permission_readback_failed');
                }
                $after = $decision === 'inherit' ? ['assigned' => false] : self::auditSnapshot($afterRow);

                $change = [
                    'schema_version' => 1,
                    'source' => self::SOURCE,
                    'principal_type' => $principalType,
                    'principal_id' => $principalId,
                    'before' => $before,
                    'after' => $after,
                    'reason' => $reason,
                    'validity_mode' => $decision === 'inherit'
                        ? null
                        : ($decision === 'revoke' ? 'unchanged' : ($isAuth ? $validityMode : null)),
                ];
                $changeJson = json_encode($change, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $auditId = $db->table(self::AUDIT_TABLE)->insertGetId([
                    'actor_portal_user_id' => $actorId,
                    'permission_key' => $permissionKey,
                    'workplace_id' => $scopedWorkplace,
                    'entity_type' => 'CHECADOR_PERMISSION',
                    'entity_id' => $grantId ?? $principalId,
                    'action' => $action,
                    self::AUDIT_COLUMN => $changeJson,
                    'created_at_utc' => $this->utcTimestampExpression($db),
                ]);

                $auditReadback = $db->table(self::AUDIT_TABLE)->where('id', $auditId)
                    ->value(self::AUDIT_COLUMN);
                if (!is_string($auditReadback) || json_decode($auditReadback, true) !== $change) {
                    throw new \RuntimeException('permission_audit_readback_failed');
                }

                if ($decision === 'inherit'
                    && $db->table(self::GRANT_TABLE)->where('permission_key', $permissionKey)
                        ->where('principal_type', 'USER')->where('principal_id', $principalId)->exists()) {
                    throw new \RuntimeException('inheritance_readback_failed');
                }
                if ($actorTimeline !== null
                    && $this->captureActorEffectiveTimeline($actorId, $actorTimeline['times'])['state'] !== $actorTimeline['state']) {
                    throw new \DomainException('actor_privilege_expansion');
                }
            });

            return ['ok' => true, 'code' => 'saved'];
        } catch (\DomainException $exception) {
            return ['ok' => false, 'code' => $exception->getMessage()];
        } catch (Throwable) {
            return ['ok' => false, 'code' => 'permission_write_unavailable'];
        }
    }

    /** @return array{visible:bool,principal_type:string,principal_id:int,position_id:int,principal_name:string,position_name:string,items:array,grant_ready:bool,audit_ready:bool,can_write:bool,blocker:?string} */
    private function panel(
        int $actorId,
        string $principalType,
        int $principalId,
        string $context = self::CONTEXT_OPERATIONAL
    ): array
    {
        $base = [
            'visible' => false,
            'principal_type' => $principalType,
            'principal_id' => $principalId,
            'position_id' => 0,
            'principal_name' => '',
            'position_name' => '',
            'items' => [],
            'grant_ready' => false,
            'audit_ready' => false,
            'validity_ready' => false,
            'permanent_ready' => false,
            'can_write' => false,
            'read_only_reason' => null,
            'auth_write_blocker' => null,
            'history' => ['status' => 'unavailable', 'items' => []],
            'blocker' => null,
        ];
        try {
            $target = $this->resolveTarget($principalType, $principalId);
            $actorAccess = $this->actorAccess($actorId, $context);
            $actorPosition = Usuario::query()->where('id', $actorId)->where('estatus', 0)->value('id_puesto');
            $isOwnPositionReadOnly = $principalType === 'POSITION'
                && $actorPosition !== null
                && (int) $actorPosition === $principalId;
            if ($target === null
                || empty($actorAccess['can_read'])
                || (!$this->targetIsInScope($actorId, $principalType, $principalId, $target['position_id'])
                    && !$isOwnPositionReadOnly)) {
                return $base;
            }
            $canManageTarget = !empty($actorAccess['can_write'])
                && !$isOwnPositionReadOnly
                && $this->targetIsInScope($actorId, $principalType, $principalId, $target['position_id']);
            $schema = $this->schemaStatus();
            $rows = Capsule::connection('default')->table(self::GRANT_TABLE)
                ->whereIn('permission_key', array_keys(self::CATALOG))
                ->where('principal_type', $principalType)
                ->where('principal_id', $principalId)
                ->get()
                ->keyBy('permission_key');
            $positionRows = $principalType === 'USER'
                ? Capsule::connection('default')->table(self::GRANT_TABLE)
                    ->whereIn('permission_key', array_keys(self::CATALOG))
                    ->where('principal_type', 'POSITION')->where('principal_id', $target['position_id'])
                    ->get()->keyBy('permission_key')
                : collect();

            $evaluatedAtUtc = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $temporalCapabilities = ChecadorV2PermissionService::temporalCapabilitiesForPosition($target['position_id']);
            $items = [];
            foreach (self::CATALOG as $key => $definition) {
                $direct = $rows->get($key);
                $post = $positionRows->get($key);
                $effective = $principalType === 'USER' ? ($direct ?? $post) : $direct;
                $isAuth = in_array($key, $temporalCapabilities, true);
                $positionGrant = $principalType === 'USER' ? $post : $direct;
                $individualGrant = $principalType === 'USER' ? $direct : null;
                $positionState = $isAuth
                    ? self::authGrantDisplayState($positionGrant, $schema['validity_ready'], $evaluatedAtUtc)
                    : self::displayState($positionGrant);
                $individualState = $isAuth
                    ? ($principalType === 'USER'
                        ? self::authGrantDisplayState($individualGrant, $schema['validity_ready'], $evaluatedAtUtc)
                        : 'No aplica')
                    : self::displayState($individualGrant);
                $effectiveState = self::displayState($effective);
                $effectiveAllowed = self::isAllowed($effective);
                $effectiveSource = $principalType === 'USER'
                    ? ($direct !== null ? 'Individual' : ($post !== null ? 'Puesto' : 'Sin concesión'))
                    : ($direct !== null ? 'Puesto' : 'Sin concesión');
                $effectiveValidFrom = null;
                $effectiveValidUntil = null;

                if ($isAuth) {
                    if ($principalType === 'USER') {
                        $decision = ChecadorV2PermissionService::resolveEffectiveGrantAt(
                            $principalId,
                            $target['position_id'],
                            $key,
                            $evaluatedAtUtc
                        );
                        $effectiveState = $direct === null && $post === null
                            ? 'Sin concesión'
                            : self::authResolverDisplayState((string) ($decision['reason'] ?? ''));
                        $effectiveAllowed = !empty($decision['allowed']);
                        $effectiveSource = match ($decision['principal_type'] ?? null) {
                            'USER' => 'Individual',
                            'POSITION' => 'Puesto',
                            default => ($direct !== null ? 'Individual' : ($post !== null ? 'Puesto' : 'Sin concesión')),
                        };
                        $effectiveValidFrom = $decision['valid_from_utc'] ?? ($effective->valid_from_utc ?? null);
                        $effectiveValidUntil = $decision['valid_until_utc'] ?? ($effective->valid_until_utc ?? null);
                    } else {
                        // A position panel describes the position's base grant. A user's effective
                        // decision is always resolved separately through the canonical resolver.
                        $effectiveState = $positionState;
                        $effectiveAllowed = $schema['validity_ready'] && self::authGrantIsCurrentlyAllowed($direct, $evaluatedAtUtc);
                        $effectiveSource = $direct === null ? 'Sin concesión' : 'Puesto';
                        $effectiveValidFrom = $direct->valid_from_utc ?? null;
                        $effectiveValidUntil = $direct->valid_until_utc ?? null;
                    }
                }
                $capabilityApplicable = self::capabilityApplies($key, $principalType, $target['position_id']);
                $scopedTechnical = ChecadorV2PermissionService::isWorkplaceScopedTechnicalGrant($key);
                $workplaceId = isset($direct->technical_workplace_id) ? (int) $direct->technical_workplace_id : null;
                $items[] = [
                    'key' => $key,
                    'label' => $definition['label'],
                    'description' => $definition['description'],
                    'auth_capability' => $isAuth,
                    'scoped_technical' => $scopedTechnical,
                    'technical_workplace_id' => $workplaceId,
                    'auth_can_write' => !$isAuth || ($capabilityApplicable &&
                        $canManageTarget
                        && $schema['grant_ready']
                        && $schema['audit_ready']
                        && $schema['validity_ready']
                        && (!$scopedTechnical || $schema['technical_scope_ready'])),
                    'auth_permanent_write_ready' => !$scopedTechnical && (!$isAuth || $schema['permanent_ready']),
                    'applicable' => $capabilityApplicable,
                    'position_state' => $positionState,
                    'individual_state' => $individualState,
                    'effective_state' => $effectiveState,
                    'effective_allowed' => $effectiveAllowed,
                    'effective_source' => $effectiveSource,
                    'effective_valid_from_utc' => $effectiveValidFrom,
                    'effective_valid_until_utc' => $effectiveValidUntil,
                    'effective_grant_present' => $effective !== null,
                    'effective_scope' => $scopedTechnical
                        ? ($workplaceId === null ? 'Sin estación designada' : 'Localidad canónica ' . $workplaceId)
                        : ($principalType === 'POSITION'
                            ? 'Base del puesto; una asignación individual puede prevalecer. Uso sujeto al alcance autorizado por localidad.'
                            : 'Global de Checador; su uso requiere alcance autorizado para la localidad consultada.'),
                    'position_valid_from_utc' => $positionGrant->valid_from_utc ?? null,
                    'position_valid_until_utc' => $positionGrant->valid_until_utc ?? null,
                    'individual_valid_from_utc' => $individualGrant->valid_from_utc ?? null,
                    'individual_valid_until_utc' => $individualGrant->valid_until_utc ?? null,
                    'direct_exists' => $direct !== null,
                    'expected_state' => self::stateToken($principalType, $direct, $post),
                ];
            }
            $base['visible'] = true;
            $base['position_id'] = $target['position_id'];
            $base['principal_name'] = $target['principal_name'];
            $base['position_name'] = $target['position_name'];
            $base['items'] = $items;
            $targetUser = $principalType === 'USER' && $target['position_id'] === ChecadorAccessService::SYSTEMS_PUESTO_ID
                ? Usuario::query()->where('id', $principalId)->where('estatus', 0)->first() : null;
            $base['technical_workplaces'] = $targetUser === null ? [] : $this->technicalWorkplaces($actorAccess, $targetUser);
            $base['grant_ready'] = $schema['grant_ready'];
            $base['audit_ready'] = $schema['audit_ready'];
            $base['validity_ready'] = $schema['validity_ready'];
            $base['permanent_ready'] = $schema['permanent_ready'];
            $base['can_write'] = $canManageTarget && $schema['grant_ready'] && $schema['audit_ready'];
            $base['read_only_reason'] = $isOwnPositionReadOnly
                ? 'own_position'
                : (empty($actorAccess['can_write']) ? 'read_only_administrator' : null);
            $base['auth_write_blocker'] = !$schema['validity_ready']
                ? 'Las capacidades de incidencias requieren columnas de vigencia UTC DATETIME(6).'
                : null;
            $base['history'] = $this->auditHistory($actorId, $principalType, $principalId, $context);
            $base['blocker'] = !$schema['grant_ready']
                ? 'La tabla de capacidades no cumple el preflight requerido.'
                : (!$schema['audit_ready']
                    ? 'Escrituras deshabilitadas: falta la columna de auditoría permission_change_json.'
                    : ($isOwnPositionReadOnly
                        ? 'Este es tu propio puesto. Puedes consultar sus capacidades, pero no modificarlas porque afectaría tus permisos indirectamente.'
                        : (empty($actorAccess['can_write'])
                            ? 'Tienes acceso de consulta; la edición requiere permiso efectivo editar de Recursos Humanos y alcance Checador completo.'
                            : null)));
            return $base;
        } catch (Throwable) {
            $base['blocker'] = 'No fue posible leer el estado de capacidades.';
            return $base;
        }
    }

    /** Intersect the approver's Checador localities with the target's station ACL. */
    private function technicalWorkplaces(array $actorAccess, Usuario $target): array
    {
        if (!ChecadorAccessService::isActiveSystemsDepartmentMember((int) $target->id)) return [];

        $stationIds = array_map('intval', MultiestacionService::getAllowedStations($target) ?? []);
        return array_values(array_filter($actorAccess['workplaces'] ?? [], static function (array $workplace) use ($stationIds): bool {
            $stationId = ChecadorAccessService::resolveActiveStationIdForLocality((int) $workplace['id']);
            return $stationId !== null && in_array($stationId, $stationIds, true);
        }));
    }

    private function isManager(int $actorId, string $context = self::CONTEXT_OPERATIONAL): bool
    {
        return in_array($context, [self::CONTEXT_OPERATIONAL, self::CONTEXT_SYSTEMS], true)
            && !empty($this->actorAccess($actorId, $context)['can_write']);
    }

    /** @return array{position_id:int,position_name:string,principal_name:string}|null */
    private function resolveTarget(string $principalType, int $principalId): ?array
    {
        if ($principalType === 'POSITION') {
            $target = Capsule::connection('default')->table('tb_puestos')
                ->where('id', $principalId)->where('estatus', 0)->first(['id', 'tipo_puesto']);
            return $target === null ? null : [
                'position_id' => (int) $target->id,
                'position_name' => (string) $target->tipo_puesto,
                'principal_name' => (string) $target->tipo_puesto,
            ];
        }
        if ($principalType === 'USER') {
            $target = Usuario::query()->where('id', $principalId)->where('estatus', 0)->first(['id', 'nombre', 'id_puesto']);
            $position = $target === null ? null : Capsule::connection('default')->table('tb_puestos')
                ->where('id', (int) $target->id_puesto)->where('estatus', 0)->first(['tipo_puesto']);
            if ($target === null || $position === null) {
                return null;
            }
            return [
                'position_id' => (int) $target->id_puesto,
                'position_name' => (string) $position->tipo_puesto,
                'principal_name' => trim((string) $target->nombre),
            ];
        }
        return null;
    }

    private function targetIsInScope(int $actorId, string $principalType, int $principalId, int $targetPositionId): bool
    {
        $actor = Usuario::query()->where('id', $actorId)->where('estatus', 0)->first(['id', 'id_puesto']);
        if ($actor === null) return false;
        if ($principalType === 'USER') {
            return $principalId !== $actorId
                && in_array($targetPositionId, self::catalogPositionIds('USER'), true);
        }
        if ($principalType !== 'POSITION'
            || !in_array($targetPositionId, self::catalogPositionIds('POSITION'), true)) return false;
        // A position grant also affects its administrator; prohibit indirect self-grant.
        return $principalId !== (int) $actor->id_puesto;
    }

    /** Eligible targets are split so a user-only capability never enables a role-wide grant. */
    private static function capabilityApplies(string $permissionKey, string $principalType, int $positionId): bool
    {
        $definition = self::CATALOG[$permissionKey] ?? null;
        if ($definition === null) return false;
        $eligible = $definition['positions'] ?? [];
        if (strtoupper($principalType) === 'USER') {
            $eligible = array_merge($eligible, $definition['individual_positions'] ?? []);
        }
        return in_array($positionId, $eligible, true);
    }

    /** @return list<int> */
    private static function catalogPositionIds(string $principalType): array
    {
        $ids = [];
        foreach (self::CATALOG as $definition) {
            $ids = array_merge($ids, $definition['positions'] ?? []);
            if (strtoupper($principalType) === 'USER') {
                $ids = array_merge($ids, $definition['individual_positions'] ?? []);
            }
        }
        return array_values(array_unique(array_map('intval', $ids)));
    }

    private function lockTarget(string $principalType, int $principalId, int $targetPositionId): void
    {
        $table = $principalType === 'POSITION' ? 'tb_puestos' : 'tb_usuarios';
        $query = Capsule::connection('default')->table($table)->where('id', $principalId);
        if ($principalType === 'POSITION') $query->where('estatus', 0);
        else $query->where('estatus', 0)->where('id_puesto', $targetPositionId);
        if ($query->lockForUpdate()->first(['id']) === null) throw new \DomainException('principal_unavailable');
        if ($principalType === 'USER'
            && Capsule::connection('default')->table('tb_puestos')->where('id', $targetPositionId)
                ->where('estatus', 0)->lockForUpdate()->first(['id']) === null) {
            throw new \DomainException('principal_unavailable');
        }
    }

    /** Capture every current/future effective AUTH decision of the actor under the ACL lock. */
    private function captureActorEffectiveTimeline(int $actorId, ?array $evaluationTimes = null): array
    {
        $actorQuery = Usuario::query()->where('id', $actorId)->where('estatus', 0);
        if (Capsule::connection('default')->transactionLevel() > 0) $actorQuery->lockForUpdate();
        $actor = $actorQuery->first(['id', 'id_puesto']);
        $positionId = (int) ($actor->id_puesto ?? 0);
        if ($actor === null || $positionId < 1) throw new \DomainException('administrator_permission_denied');
        $temporalCapabilities = ChecadorV2PermissionService::temporalCapabilitiesForPosition($positionId);

        if ($evaluationTimes === null) {
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $evaluationTimes = [$now->format('Y-m-d H:i:s.u') => $now];
            $rows = Capsule::connection('default')->table(self::GRANT_TABLE)
                ->whereIn('permission_key', $temporalCapabilities)
                ->where(static function ($query) use ($actorId, $positionId): void {
                    $query->where(static fn($userQuery) => $userQuery->where('principal_type', 'USER')->where('principal_id', $actorId))
                        ->orWhere(static fn($positionQuery) => $positionQuery->where('principal_type', 'POSITION')->where('principal_id', $positionId));
                })
                ->orderBy('permission_key')->orderBy('principal_type')->orderBy('principal_id')
                ->lockForUpdate()->get(['valid_from_utc', 'valid_until_utc']);
            foreach ($rows as $row) {
                foreach (['valid_from_utc', 'valid_until_utc'] as $field) {
                    if ($row->{$field} === null) continue;
                    $boundary = new \DateTimeImmutable((string) $row->{$field}, new \DateTimeZone('UTC'));
                    if ($boundary < $now) continue;
                    $evaluationTimes[$boundary->format('Y-m-d H:i:s.u')] = $boundary;
                    $before = $boundary->modify('-1 microsecond');
                    if ($before >= $now) $evaluationTimes[$before->format('Y-m-d H:i:s.u')] = $before;
                }
            }
            ksort($evaluationTimes, SORT_STRING);
        }

        $state = [];
        foreach ($temporalCapabilities as $permission) {
            foreach ($evaluationTimes as $timestamp => $at) {
                $decision = ChecadorV2PermissionService::resolveEffectiveGrantAt($actorId, $positionId, $permission, $at);
                if (empty($decision['validity_supported'])) {
                    throw new \DomainException('grant_validity_unavailable');
                }
                $state[$permission . '@' . $timestamp] = [
                    'allowed' => (bool) $decision['allowed'],
                    'reason' => (string) $decision['reason'],
                    'principal_type' => $decision['principal_type'],
                    'principal_id' => $decision['principal_id'],
                    'grant_id' => $decision['grant_id'],
                    'valid_from_utc' => $decision['valid_from_utc'],
                    'valid_until_utc' => $decision['valid_until_utc'],
                ];
            }
        }
        return ['times' => $evaluationTimes, 'state' => $state];
    }

    private function lockedGrant(string $key, string $type, int $principalId): ?object
    {
        return Capsule::connection('default')->table(self::GRANT_TABLE)
            ->where('permission_key', $key)->where('principal_type', $type)->where('principal_id', $principalId)
            ->lockForUpdate()->first();
    }

    /** @return array{grant_ready:bool,audit_ready:bool,validity_ready:bool,permanent_ready:bool} */
    private function schemaStatus(): array
    {
        try {
            $schema = Capsule::connection('default')->getSchemaBuilder();
            $grantRequired = ['id','permission_key','principal_type','principal_id','granted','active','reason','source_task','updated_by_user_id','created_at_utc','updated_at_utc'];
            $auditRequired = ['id','actor_portal_user_id','permission_key','workplace_id','entity_type','entity_id','action','created_at_utc',self::AUDIT_COLUMN];
            $grantColumnsReady = $schema->hasColumns(self::GRANT_TABLE, $grantRequired);
            $auditColumnsReady = $schema->hasColumns(self::AUDIT_TABLE, $auditRequired);
            $uniqueReady = false;
            foreach ($schema->getIndexes(self::GRANT_TABLE) as $index) {
                $columns = array_map('strtolower', (array) ($index['columns'] ?? []));
                sort($columns);
                $requiredUniqueColumns = ['permission_key','principal_id','principal_type'];
                sort($requiredUniqueColumns);
                if (!empty($index['unique']) && $columns === $requiredUniqueColumns) {
                    $uniqueReady = true;
                    break;
                }
            }
            $validityReady = $schema->hasColumns(self::GRANT_TABLE, ['valid_from_utc','valid_until_utc']);
            $permanentReady = false;
            if ($validityReady && Capsule::connection('default')->getDriverName() === 'mysql') {
                // Illuminate's MySQL schema grammar does not select
                // DATETIME_PRECISION, so getColumns() cannot prove DATETIME(6).
                $validityColumns = Capsule::connection('default')->select(
                    'SELECT COLUMN_NAME AS name, DATA_TYPE AS type_name, DATETIME_PRECISION AS fractional_digits, IS_NULLABLE AS is_nullable '
                    . 'FROM information_schema.COLUMNS '
                    . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? '
                    . 'AND COLUMN_NAME IN (?, ?)',
                    [self::GRANT_TABLE, 'valid_from_utc', 'valid_until_utc']
                );
                $validityByName = [];
                foreach ($validityColumns as $column) $validityByName[(string) $column->name] = $column;
                foreach (['valid_from_utc', 'valid_until_utc'] as $name) {
                    $column = $validityByName[$name] ?? null;
                    if ($column === null || strtolower((string) $column->type_name) !== 'datetime'
                        || (int) $column->fractional_digits !== 6) {
                        $validityReady = false;
                        break;
                    }
                }
                $permanentReady = $validityReady
                    && strtoupper((string) ($validityByName['valid_until_utc']->is_nullable ?? 'NO')) === 'YES';
            } elseif ($validityReady) {
                // AUTH grant windows are required to be MariaDB/MySQL DATETIME(6).
                // Other drivers cannot attest that production precision safely.
                $validityReady = false;
            }
            return [
                'grant_ready' => $grantColumnsReady && $uniqueReady,
                'audit_ready' => $auditColumnsReady,
                'validity_ready' => $validityReady,
                'permanent_ready' => $permanentReady,
                'technical_scope_ready' => $schema->hasColumn(self::GRANT_TABLE, 'technical_workplace_id'),
            ];
        } catch (Throwable) {
            return ['grant_ready' => false, 'audit_ready' => false, 'validity_ready' => false, 'permanent_ready' => false, 'technical_scope_ready' => false];
        }
    }

    private function utcTimestampExpression($connection): \Illuminate\Database\Query\Expression
    {
        // SQLite CURRENT_TIMESTAMP is UTC and keeps isolated regression fixtures
        // representative; production MariaDB always uses UTC_TIMESTAMP().
        return $connection->raw($connection->getDriverName() === 'sqlite' ? 'CURRENT_TIMESTAMP' : 'UTC_TIMESTAMP()');
    }

    private static function stateToken(string $principalType, ?object $direct, ?object $position): string
    {
        return hash('sha256', json_encode([
            'principal_type' => $principalType,
            'direct' => self::auditSnapshot($direct),
            'position' => self::auditSnapshot($position),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private static function auditSnapshot(?object $row): array
    {
        if ($row === null) return ['assigned' => false];
        return [
            'assigned' => true,
            'id' => (int) $row->id,
            'active' => (int) $row->active,
            'granted' => (int) $row->granted,
            'reason' => (string) $row->reason,
            'source_task' => (string) $row->source_task,
            'updated_by_user_id' => $row->updated_by_user_id === null ? null : (int) $row->updated_by_user_id,
            'created_at_utc' => isset($row->created_at_utc) ? (string) $row->created_at_utc : null,
            'updated_at_utc' => (string) $row->updated_at_utc,
            'valid_from_utc' => isset($row->valid_from_utc) ? (string) $row->valid_from_utc : null,
            'valid_until_utc' => isset($row->valid_until_utc) ? (string) $row->valid_until_utc : null,
            ...(isset($row->technical_workplace_id) ? ['technical_workplace_id' => (int) $row->technical_workplace_id] : []),
        ];
    }

    /** Strict UTC local-input contract; temporary end is exclusive, permanent end is NULL. */
    private static function parseValidity(?string $from, ?string $until, ?string $mode): ?array
    {
        if (!in_array($mode, ['permanent', 'temporary'], true)
            || !is_string($from)
            || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/D', $from)) return null;
        if ($mode === 'temporary'
            && (!is_string($until) || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/D', $until))) return null;
        if ($mode === 'permanent' && $until !== null && trim($until) !== '') return null;

        try {
            $utc = new \DateTimeZone('UTC');
            $start = \DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $from, $utc);
            $startErrors = \DateTimeImmutable::getLastErrors();
            if ($start === false
                || (is_array($startErrors) && ($startErrors['warning_count'] > 0 || $startErrors['error_count'] > 0))
                || $start->format('Y-m-d\\TH:i:s\\Z') !== $from) return null;
            if ($mode === 'permanent') return [$start->format('Y-m-d H:i:s.u'), null];

            $end = \DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', (string) $until, $utc);
            $endErrors = \DateTimeImmutable::getLastErrors();
            if ($end === false
                || (is_array($endErrors) && ($endErrors['warning_count'] > 0 || $endErrors['error_count'] > 0))
                || $end->format('Y-m-d\\TH:i:s\\Z') !== $until
                || $end <= $start) return null;
            return [$start->format('Y-m-d H:i:s.u'), $end->format('Y-m-d H:i:s.u')];
        } catch (Throwable) { return null; }
    }

    private static function displayState(?object $row): string
    {
        if ($row === null) return 'Sin asignación';
        if ((int) $row->active !== 1) return 'Denegado (inactivo)';
        return (int) $row->granted === 1 ? 'Permitido' : 'Denegado';
    }

    private static function authGrantDisplayState(?object $row, bool $validityReady, \DateTimeImmutable $at): string
    {
        if ($row === null) return 'Sin concesión';
        if (!$validityReady) return 'No verificable';
        if ((int) ($row->active ?? 0) !== 1) return 'Inactiva';
        if ((int) ($row->granted ?? 0) !== 1) return 'Denegada';

        try {
            $utc = new \DateTimeZone('UTC');
            $fromRaw = $row->valid_from_utc ?? null;
            $untilRaw = $row->valid_until_utc ?? null;
            if ($fromRaw !== null && trim((string) $fromRaw) !== '') {
                $from = new \DateTimeImmutable((string) $fromRaw, $utc);
                if ($from > $at) return 'Vigencia futura';
            }
            if ($untilRaw !== null && trim((string) $untilRaw) !== '') {
                $until = new \DateTimeImmutable((string) $untilRaw, $utc);
                if ($until <= $at) return 'Vencida';
            }
            return 'Permitido vigente';
        } catch (Throwable) {
            return 'No verificable';
        }
    }

    private static function authResolverDisplayState(string $reason): string
    {
        return match ($reason) {
            'grant_allowed' => 'Permitido vigente',
            'grant_missing' => 'Sin concesión',
            'grant_inactive' => 'Inactiva',
            'grant_denied' => 'Denegada',
            'grant_not_yet_valid' => 'Vigencia futura',
            'grant_expired' => 'Vencida',
            default => 'No verificable',
        };
    }

    private static function authGrantIsCurrentlyAllowed(?object $row, \DateTimeImmutable $at): bool
    {
        return self::authGrantDisplayState($row, true, $at) === 'Permitido vigente';
    }

    private static function isAllowed(?object $row): bool
    {
        return $row !== null && (int) $row->active === 1 && (int) $row->granted === 1;
    }
}
