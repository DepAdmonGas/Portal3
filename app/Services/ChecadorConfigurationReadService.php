<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Operativo\RhPuestos;
use App\Models\Operativo\RhLocalidadesPerfil;
use App\Models\Usuario;
use App\Services\ChecadorShiftTemplateSqlReadService;
use App\Services\ChecadorWeeklyScheduleSqlReadService;
use App\Services\WorkerWorkplaceAssignmentResolver;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Capsule\Manager as Capsule;
use Throwable;

/** Read-only projection of the approved Checador V2 configuration sources. */
final class ChecadorConfigurationReadService
{
    /** @return array<string,mixed> */
    public function read(Usuario $user, int $workplaceId, bool $demoMode, ?int $workerId = null, string $date = '', int $auditPage = 1): array
    {
        $scope = (int) ($user->id_puesto ?? 0) === ChecadorAccessService::SYSTEMS_PUESTO_ID
            ? ChecadorAccessService::authorizeSystemsAdministrativeRead($workplaceId)
            : ChecadorAccessService::authorize($workplaceId);
        if (!($scope['allowed'] ?? false)) return self::emptyResult('workplace_out_of_scope');

        $policyRead = ChecadorAccessService::authorizeAttendancePolicy($workplaceId, 'leer');
        $policyEdit = ChecadorAccessService::authorizeAttendancePolicy($workplaceId, 'editar');
        $policyInitialize = !$demoMode && ChecadorAccessService::canInitializeAttendancePolicy((int) $user->id, $workplaceId);
        $scheduleRead = ChecadorAccessService::authorizeScheduling($workplaceId, 'leer');
        $scheduleEdit = ChecadorAccessService::authorizeScheduling($workplaceId, 'editar');
        $templateEdit = ChecadorAccessService::authorizeTemplateAdministration($workplaceId);
        $readerRead = ChecadorAccessService::authorizeReaderProfiles($workplaceId, 'leer');
        $readerEdit = ChecadorAccessService::authorizeReaderProfiles($workplaceId, 'editar');
        $positionRead = ChecadorAccessService::authorizePositionCatalog($workplaceId, 'leer');
        $positionEdit = ChecadorAccessService::authorizePositionCatalog($workplaceId, 'editar');
        $deviceRead = ChecadorAccessService::authorizeAdministrativeDevices($workplaceId);

        $result = self::emptyResult('ready');
        $result['demo_mode'] = $demoMode;
        $result['workplace_id'] = $workplaceId;
        $departmentIds = array_map('intval', array_column($scope['department_workplaces'] ?? [], 'id'));
        $result['workplace_kind'] = in_array($workplaceId, $departmentIds, true) ? 'department' : 'station';
        $result['permissions'] = [
            'read' => (bool) ($policyRead['allowed'] ?? false),
            'policy_read' => (bool) ($policyRead['allowed'] ?? false),
            'policy_edit' => (bool) ($policyEdit['allowed'] ?? false),
            'policy_initialize' => $policyInitialize,
            'legacy_create' => false,
            'legacy_edit' => false,
            'legacy_delete' => false,
            'v2_schedule_edit' => (bool) ($scheduleEdit['allowed'] ?? false),
            'station_template_edit' => (bool) ($templateEdit['allowed'] ?? false),
            'schedule_read' => (bool) ($scheduleRead['allowed'] ?? false),
            'reader_profile_read' => (bool) ($readerRead['allowed'] ?? false),
            'reader_profile_edit' => (bool) ($readerEdit['allowed'] ?? false),
            'positions_read' => (bool) ($positionRead['allowed'] ?? false),
            'positions_create' => (bool) ($positionEdit['allowed'] ?? false),
            'positions_edit' => (bool) ($positionEdit['allowed'] ?? false),
            'positions_delete' => false,
            'device_read' => (bool) ($deviceRead['allowed'] ?? false),
        ];
        $result['station_readiness'] = self::readStationReadiness(
            $workplaceId,
            (string) $result['workplace_kind'],
            $demoMode,
            (bool) ($scheduleRead['allowed'] ?? false)
        );
        $result['api_templates'] = ['status' => 'permission_denied', 'items' => [], 'message' => ''];
        $result['api_history'] = ['status' => 'not_requested', 'effective_schedule' => null, 'assignments' => [], 'message' => ''];
        $result['legacy_schedules'] = ['status' => 'not_used_as_v2_source', 'items' => []];
        $result['legacy_rules'] = ['status' => 'not_used_as_v2_source', 'configured' => false, 'retardo' => null, 'incidencia' => null];
        $result['legacy_profiles'] = ['status' => 'not_used_as_v2_source', 'active_count' => null];
        $isStation = $result['workplace_kind'] === 'station';
        $result['reader_profiles'] = $demoMode
            ? ['status' => 'not_read_in_demo', 'items' => []]
            : (!$isStation ? ['status' => 'not_applicable', 'items' => []]
                : self::readReaderProfiles($workplaceId, (bool) ($readerRead['allowed'] ?? false)));
        $result['positions'] = $demoMode
            ? ['status' => 'not_read_in_demo', 'items' => []]
            : self::readPositions((bool) ($positionRead['allowed'] ?? false));
        $result['device_auth'] = ['status' => $demoMode ? 'not_read_in_demo' : 'permission_denied', 'completeness' => 'UNKNOWN', 'items' => [], 'partial_reasons' => []];
        $result['device_link'] = ['ok' => false, 'status' => $demoMode ? 'not_read_in_demo' : 'permission_denied', 'items' => [], 'can_link' => false, 'can_manage' => false];

        if ($demoMode) {
            $result['status'] = 'demo_isolated';
            $result['api_templates'] = self::readTemplates($user, $workplaceId, true, (bool) ($scheduleRead['allowed'] ?? false));
            $result['policy'] = ['status' => 'not_read_in_demo', 'data' => null];
            if ($workerId !== null && self::isCivilDate($date) && ($scheduleRead['allowed'] ?? false)) {
                $result['api_history'] = self::readHistory($user, $workerId, $workplaceId, $date, true);
            } elseif ($workerId !== null && self::isCivilDate($date)) {
                $result['api_history'] = ['status' => 'permission_denied', 'effective_schedule' => null, 'assignments' => [], 'message' => 'Se requiere autorización de lectura de programación.'];
            }
            $result['positions'] = ['status' => 'not_read_in_demo', 'items' => []];
            $result['audit_history'] = ['status' => 'not_read_in_demo', 'items' => [], 'pagination' => self::emptyAuditPagination()];
            return $result;
        }

        $result['api_templates'] = self::readTemplates(
            $user,
            $workplaceId,
            false,
            (bool) ($scheduleRead['allowed'] ?? false) || (bool) ($templateEdit['allowed'] ?? false)
        );
        if (!$isStation) {
            $result['policy'] = ['status' => 'not_applicable', 'data' => null];
        } elseif (!empty($policyRead['allowed']) && (int) ($user->id_puesto ?? 0) === ChecadorAccessService::SYSTEMS_PUESTO_ID) {
            $policy = (new ChecadorAttendancePolicyStoreService())->readCurrent($workplaceId);
            $result['policy'] = ($policy['ok'] ?? false)
                ? ['status' => 'ready', 'data' => $policy['data']]
                : ['status' => 'unavailable', 'data' => null];
        } elseif ($policyRead['allowed'] ?? false) {
            try {
                $policy = (new ChecadorDailyReadService())->readCurrentAttendancePolicy($user, $workplaceId);
                $result['policy'] = ($policy['ok'] ?? false)
                    ? ['status' => 'ready', 'data' => $policy['data']]
                    : ['status' => (string) (($policy['error']['kind'] ?? null) ?: 'unavailable'), 'data' => null];
            } catch (Throwable) {
                $result['policy'] = ['status' => 'unavailable', 'data' => null];
            }
        } else {
            $result['policy'] = ['status' => 'permission_denied', 'data' => null];
        }

        if ($workerId !== null && self::isCivilDate($date)) {
            $result['api_history'] = ($scheduleRead['allowed'] ?? false)
                ? self::readHistory($user, $workerId, $workplaceId, $date, false)
                : ['status' => 'permission_denied', 'effective_schedule' => null, 'assignments' => [], 'message' => 'Se requiere autorización de lectura de programación.'];
        }

        if ($deviceRead['allowed'] ?? false) {
            try {
                $deviceResult = (new ChecadorDeviceLinkSqlService())->readForWorkplace($user, $workplaceId);
                $result['device_link'] = $deviceResult;
                if ($deviceResult['ok'] ?? false) {
                    $workplaceName = (string) (($scope['workplaces'][0]['nombre'] ?? '') ?: 'Localidad autorizada');
                    $items = [];
                    foreach ($deviceResult['items'] ?? [] as $entry) {
                        $device = is_array($entry['device'] ?? null) ? $entry['device'] : [];
                        $station = is_array($entry['station'] ?? null) ? $entry['station'] : [];
                        $items[] = [
                            'device' => ['id' => (int) ($device['id'] ?? 0), 'uuid' => (string) ($device['uuid'] ?? ''),
                                'name' => (string) ($device['name'] ?? ''), 'persisted_status' => (string) ($device['persisted_status'] ?? 'UNKNOWN')],
                            'physical_station' => ['id' => (int) ($station['id'] ?? 0), 'name' => (string) ($station['name'] ?? ''), 'numlista' => null],
                            'workplace' => ['id' => $workplaceId, 'name' => $workplaceName, 'mapping_status' => 'VERIFIED'],
                            'assignment' => ['status' => 'ASSIGNED', 'valid_from_utc' => null, 'valid_to_utc' => null, 'source' => 'op_rh_v2_dispositivos.id_estacion'],
                            'last_communication' => ['last_server_received_at_utc' => null],
                        ];
                    }
                    $result['device_auth'] = [
                        'status' => 'ready', 'completeness' => 'UNKNOWN', 'read_at_utc' => (string) ($deviceResult['read_at_utc'] ?? ''),
                        'items' => $items, 'partial_reasons' => ['last_communication_not_in_link_read_scope'],
                    ];
                } else {
                    $result['device_auth'] = ['status' => (string) ($deviceResult['status'] ?? 'unavailable'), 'completeness' => 'UNKNOWN', 'items' => [], 'partial_reasons' => []];
                }
            } catch (Throwable) {
                $result['device_auth'] = ['status' => 'unavailable', 'completeness' => 'UNKNOWN', 'items' => [], 'partial_reasons' => []];
                $result['device_link'] = ['ok' => false, 'status' => 'unavailable', 'items' => [], 'can_link' => false, 'can_manage' => false];
            }
        }

        $result['audit_history'] = self::readM11AuditHistory(
            $workplaceId,
            $auditPage,
            (bool) ($positionRead['allowed'] ?? false),
            (bool) ($readerRead['allowed'] ?? false),
            (bool) ($policyRead['allowed'] ?? false),
            (bool) ($deviceRead['allowed'] ?? false)
        );

        return $result;
    }

    /** Read only the event classes covered by independent, effective M11 read grants. */
    private static function readM11AuditHistory(
        int $workplaceId,
        int $page,
        bool $canReadPositions,
        bool $canReadReaderProfiles,
        bool $canReadPolicy = false,
        bool $canReadDevices = false
    ): array
    {
        if (!$canReadPositions && !$canReadReaderProfiles && !$canReadPolicy && !$canReadDevices) {
            return ['status' => 'permission_denied', 'items' => [], 'pagination' => self::emptyAuditPagination()];
        }

        $filters = [];
        if ($canReadPositions) {
            $filters[] = static function ($query): void {
                // This stored key describes the write that produced the event;
                // the independent POSITION_CATALOG_READ grant was checked above.
                $query->where('entity_type', 'POSITION')
                    ->whereNull('workplace_id')
                    ->where('permission_key', ChecadorV2PermissionService::POSITION_CATALOG_EDIT)
                    ->whereIn('action', ['CREATE', 'UPDATE']);
            };
        }
        if ($canReadReaderProfiles && $workplaceId > 0) {
            $filters[] = static function ($query) use ($workplaceId): void {
                // The current READER_PROFILE_READ grant authorizes this locality;
                // the stored edit key is only event provenance.
                $query->where('entity_type', 'READER_PROFILE')
                    ->where('workplace_id', $workplaceId)
                    ->where('permission_key', ChecadorV2PermissionService::READER_PROFILE_EDIT)
                    ->whereIn('action', ['UPDATE_USERNAME', 'ROTATE_OR_UPDATE']);
            };
        }
        if ($canReadPolicy && $workplaceId > 0) {
            $filters[] = static function ($query) use ($workplaceId): void {
                $query->where('workplace_id', $workplaceId)
                    ->where(static function ($events): void {
                        $events->where(static function ($legacy): void {
                            $legacy->where('entity_type', 'attendance_policy')
                                ->where('permission_key', ChecadorV2PermissionService::ATTENDANCE_POLICY_EDIT)
                                ->where('action', 'CREATE_VERSION');
                        })->orWhere([
                            'entity_type' => 'ATTENDANCE_POLICY',
                            'permission_key' => ChecadorV2PermissionService::ATTENDANCE_POLICY_INITIALIZE,
                            'action' => 'POLICY_INITIALIZED',
                        ]);
                    });
            };
        }
        if ($filters === []) {
            return ['status' => 'permission_denied', 'items' => [], 'pagination' => self::emptyAuditPagination()];
        }

        try {
            $query = Capsule::table('op_rh_v2_m11_configuration_audit')
                ->select(['id', 'actor_portal_user_id', 'workplace_id', 'entity_type', 'entity_id', 'action', 'created_at_utc'])
                ->where(static function ($scope) use ($filters): void {
                    foreach ($filters as $index => $filter) {
                        $scope->{$index === 0 ? 'where' : 'orWhere'}($filter);
                    }
                });
            $total = (int) (clone $query)->count();
            $pageSize = 15;
            $totalPages = max(1, (int) ceil($total / $pageSize));
            $page = min(max(1, $page), $totalPages);
            $rows = $query->orderByDesc('created_at_utc')->orderByDesc('id')
                ->offset(($page - 1) * $pageSize)->limit($pageSize)->get();

            // Name resolution occurs only after at least one effective read
            // capability produced a scoped audit query above. Historical rows
            // remain readable if the current user directory cannot be verified.
            $responsibleNames = [];
            $actorIds = $rows->pluck('actor_portal_user_id')->map(static fn($id): int => (int) $id)
                ->filter(static fn(int $id): bool => $id > 0)->unique()->values()->all();
            try {
                $userSchema = Capsule::connection()->getSchemaBuilder();
                if ($actorIds !== [] && $userSchema->hasTable('tb_usuarios')
                    && $userSchema->hasColumns('tb_usuarios', ['id', 'nombre'])) {
                    foreach (Capsule::table('tb_usuarios')->whereIn('id', $actorIds)->get(['id', 'nombre']) as $user) {
                        $name = trim((string) ($user->nombre ?? ''));
                        if ($name !== '') $responsibleNames[(int) $user->id] = $name;
                    }
                }
            } catch (Throwable) {
                // Do not replace an authorized audit result with a name lookup failure.
            }

            $items = [];
            foreach ($rows as $row) {
                $entity = (string) $row->entity_type;
                $action = (string) $row->action;
                $actorId = (int) $row->actor_portal_user_id;
                $responsibleName = $responsibleNames[$actorId] ?? null;
                $items[] = [
                    'id' => (int) $row->id,
                    'timestamp_utc' => (string) $row->created_at_utc,
                    'responsable_nombre' => $responsibleName,
                    'actor_label' => $responsibleName ?? ($actorId > 0 ? 'Usuario #' . $actorId : 'No disponible'),
                    'module' => match ($entity) {
                        'POSITION' => 'Puestos',
                        'attendance_policy', 'ATTENDANCE_POLICY' => 'Configuración de asistencia',
                        'DEVICE_LINK', 'DEVICE_LINK_TOKEN' => 'Lectores y dispositivos',
                        default => 'Perfil del lector',
                    },
                    'action' => match ($action) {
                        'CREATE' => 'Creación',
                        'UPDATE' => 'Actualización',
                        'UPDATE_USERNAME' => 'Cambio de usuario',
                        'ROTATE_OR_UPDATE' => 'Actualización de perfil',
                        'CREATE_VERSION' => 'Nueva vigencia',
                        'POLICY_INITIALIZED' => 'Configuración inicial',
                        'ISSUE_OR_RENEW' => 'Vinculación o renovación',
                        'REVOKE_TOKEN' => 'Revocación de token',
                        'REVOKE_BIOMETRIC' => 'Revocación de autorización biométrica',
                        'REVOKE_DEVICE' => 'Revocación de dispositivo',
                        default => 'Operación registrada',
                    },
                ];
            }

            return [
                'status' => 'ready',
                'items' => $items,
                'pagination' => [
                    'current_page' => $page,
                    'page_size' => $pageSize,
                    'total_records' => $total,
                    'total_pages' => $totalPages,
                    'has_previous' => $page > 1,
                    'has_next' => $page < $totalPages,
                ],
            ];
        } catch (Throwable) {
            return ['status' => 'unavailable', 'items' => [], 'pagination' => self::emptyAuditPagination()];
        }
    }

    /** @return array{current_page:int,page_size:int,total_records:int,total_pages:int,has_previous:bool,has_next:bool} */
    private static function emptyAuditPagination(): array
    {
        return ['current_page' => 1, 'page_size' => 15, 'total_records' => 0, 'total_pages' => 1,
            'has_previous' => false, 'has_next' => false];
    }

    /** @return array{status:string,items:list<array{id:int,usuario:string}>} */
    private static function readReaderProfiles(int $workplaceId, bool $allowed): array
    {
        if (!$allowed) return ['status' => 'permission_denied', 'items' => []];
        $physicalStationId = ChecadorAccessService::resolveActiveStationIdForLocality($workplaceId);
        if ($physicalStationId === null) return ['status' => 'mapping_unavailable', 'items' => []];
        try {
            $profiles = RhLocalidadesPerfil::query()->where('id_estacion', $physicalStationId)
                ->where('status', 1)->orderBy('id')->get(['id', 'usuario']);
            $items = [];
            foreach ($profiles as $profile) {
                $username = \App\Services\BiometricosService::decrypt((string) $profile->usuario);
                if ($username === '' || mb_strlen($username) > 120) return ['status' => 'unavailable', 'items' => []];
                $items[] = ['id' => (int) $profile->id, 'usuario' => $username];
            }
            return ['status' => 'station_scoped', 'items' => $items];
        } catch (Throwable) {
            return ['status' => 'unavailable', 'items' => []];
        }
    }

    /** @return array<string,mixed> */
    private static function readTemplates(Usuario $user, int $workplaceId, bool $demoMode, bool $allowed): array
    {
        if (!$allowed) return ['status' => 'permission_denied', 'items' => [], 'message' => 'Se requiere el permiso de lectura de programación de Checador.'];
        try {
            if ($demoMode) {
                $fixture = (new ChecadorDailyReadService())->getShiftTemplates($user, 1, 200, $workplaceId);
                return ($fixture['ok'] ?? false)
                    ? ['status' => 'demo_fixture', 'items' => $fixture['data']['items'] ?? [], 'message' => 'Catálogo sintético local; no representa plantillas persistidas.']
                    : ['status' => 'unavailable', 'items' => [], 'message' => 'No fue posible cargar el catálogo sintético local.'];
            }
            $catalogAccess = ChecadorAccessService::authorizeShiftTemplateCatalogRead($workplaceId);
            if (!($catalogAccess['allowed'] ?? false)) {
                return ['status' => 'permission_denied', 'items' => [], 'message' => 'No tienes autorización para consultar las plantillas de este centro.'];
            }
            $reader = new ChecadorShiftTemplateSqlReadService();
            $pageSize = 200;
            $maximumPages = 5;
            $items = [];
            $scopes = ['STATION'];
            if (($catalogAccess['include_global_templates'] ?? false) === true) $scopes[] = 'GLOBAL';
            foreach ($scopes as $scope) {
                $scopeItems = [];
                $allPagesRead = false;
                $detailsComplete = true;
                for ($page = 1; $page <= $maximumPages; $page++) {
                    $templates = $reader->getShiftTemplates($user, $workplaceId, $page, $pageSize, $scope);
                    if (!($templates['ok'] ?? false)) {
                        $kind = (string) ($templates['error']['kind'] ?? 'schedule_templates_unavailable');
                        return ['status' => $kind === 'permission_denied' ? 'permission_denied' : 'unavailable',
                            'items' => [], 'message' => 'El catálogo SQL de plantillas no está disponible.'];
                    }
                    $pageItems = $templates['data']['items'] ?? null;
                    if (!is_array($pageItems)) return ['status' => 'unavailable', 'items' => [], 'message' => 'La lectura SQL del catálogo no devolvió una lista válida.'];
                    foreach ($pageItems as $template) {
                        if (!is_array($template)
                            || strtoupper((string) ($template['scope'] ?? '')) !== $scope
                            || ($scope === 'GLOBAL' && ($template['id_estacion'] ?? null) !== null)
                            || ($scope === 'STATION' && (int) ($template['id_estacion'] ?? 0) !== $workplaceId)) {
                            return ['status' => 'unavailable', 'items' => [], 'message' => 'El catálogo SQL devolvió una plantilla fuera del alcance seleccionado.'];
                        }
                    }
                    foreach ($pageItems as $template) {
                        $detail = $reader->getShiftTemplateVersion(
                            $user,
                            (string) $template['clave'],
                            (int) $template['version'],
                            $workplaceId,
                            (int) $template['id'],
                            $scope,
                            $template['id_estacion'] === null ? null : (int) $template['id_estacion']
                        );
                        if (!($detail['ok'] ?? false)
                            || (int) ($detail['data']['id'] ?? 0) !== (int) $template['id']
                            || (string) ($detail['data']['scope'] ?? '') !== $scope) {
                            $detailsComplete = false;
                            $scopeItems[] = array_merge($template, ['segments' => null, 'segmentos' => null]);
                            continue;
                        }
                        $scopeItems[] = array_merge($template, $detail['data'], [
                            'segments' => $detail['data']['segmentos'] ?? [],
                        ]);
                    }
                    if (count($pageItems) < $pageSize) {
                        $allPagesRead = true;
                        break;
                    }
                }
                if (!$allPagesRead) return ['status' => 'partial', 'items' => [], 'message' => 'El catálogo SQL excedió el límite de lectura permitido.'];
                array_push($items, ...$scopeItems);
                if (!$detailsComplete) {
                    return ['status' => 'partial', 'items' => $items, 'source' => 'PORTAL3_SQL',
                        'message' => 'El catálogo SQL está disponible, pero algunos detalles no pudieron confirmarse.'];
                }
            }
            return ['status' => $demoMode ? 'demo_fixture' : 'ready', 'items' => $items, 'source' => 'PORTAL3_SQL',
                'message' => $demoMode ? 'Catálogo de consulta separado del modo demostración.'
                    : 'Catálogo global y local leído desde SQL con el contexto canónico autorizado.'];
        } catch (Throwable) {
            return ['status' => 'unavailable', 'items' => [], 'message' => 'No fue posible consultar el catálogo SQL de plantillas.'];
        }
    }

    /** @return array<string,mixed> */
    private static function readHistory(Usuario $user, int $workerId, int $workplaceId, string $date, bool $demoMode): array
    {
        try {
            if ($demoMode) {
                $reader = new ChecadorDailyReadService();
                $effective = $reader->getEffectiveSchedule($user, $workerId, $workplaceId, $date);
                $history = $reader->getShiftAssignments($user, $workerId, $workplaceId, 1, 50);
                return ($effective['ok'] ?? false) && ($history['ok'] ?? false)
                    ? ['status' => 'demo_fixture', 'effective_schedule' => $effective['data'],
                        'assignments' => $history['data']['items'] ?? [], 'message' => 'Respuesta sintética local; no es historial persistido.']
                    : ['status' => 'unavailable', 'effective_schedule' => null, 'assignments' => [],
                        'message' => 'No fue posible consultar las fixtures locales del historial.'];
            }
            $history = (new ChecadorWeeklyScheduleSqlReadService())->readAssignmentHistory($user, $workplaceId, $workerId, 1, 50, $date);
            if (!($history['ok'] ?? false)) {
                $kind = (string) ($history['error']['kind'] ?? 'database_unavailable');
                return ['status' => $kind === 'permission_denied' ? 'permission_denied' : 'unavailable',
                    'effective_schedule' => null, 'assignments' => [], 'message' => 'No fue posible consultar el historial SQL autorizado.'];
            }
            return ['status' => 'effective_schedule_unavailable',
                'effective_schedule' => null,
                'assignments' => $history['data']['items'] ?? [],
                'pagination' => ['page' => 1, 'per_page' => 50, 'has_next' => (bool) ($history['data']['has_next'] ?? false)],
                'source' => 'PORTAL3_SQL_M03_ASSIGNMENT_FACTS',
                'message' => 'El historial de asignaciones se leyó desde SQL. No hay una proyección SQL autorizada para confirmar el horario efectivo.'];
        } catch (Throwable) {
            return ['status' => 'unavailable', 'effective_schedule' => null, 'assignments' => [], 'message' => 'No fue posible consultar el historial SQL autorizado.'];
        }
    }

    /** @return array{status:string,items:list<array{id:int,name:string}>} */
    private static function readPositions(bool $allowed): array
    {
        if (!$allowed) return ['status' => 'permission_denied', 'items' => []];
        try {
            $positions = RhPuestos::query()->where('status', 1)->orderBy('puesto')->get(['id', 'puesto']);
            return ['status' => 'current_catalog', 'items' => $positions->map(static fn($row): array => [
                'id' => (int) $row->id, 'name' => (string) $row->puesto,
            ])->all()];
        } catch (Throwable) {
            return ['status' => 'unavailable', 'items' => []];
        }
    }

    /** Readiness is a permission-scoped projection of existing SQL sources, never a substitute for route authorization. */
    private static function readStationReadiness(int $workplaceId, string $workplaceKind, bool $demoMode, bool $scheduleReadAllowed): array
    {
        $nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $date = $nowUtc->format('Y-m-d');
        $emptyComponent = static fn(string $status, string $detail, ?string $effectiveFrom = null): array => [
            'status' => $status, 'detail' => $detail, 'effective_from' => $effectiveFrom,
        ];
        $empty = [
            'reference_date' => $date,
            'timezone' => $emptyComponent('not_verifiable', 'No se consultó la fuente autorizada.'),
            'roster' => $emptyComponent('not_verifiable', 'No se consultó el padrón autorizado.'),
            'assignments' => $emptyComponent('not_verifiable', 'No se consultaron adscripciones canónicas.'),
            'cadence' => $emptyComponent('not_verifiable', 'No se consultó la periodicidad institucional.'),
            'worker_count' => null,
            'canonical_assignment_count' => null,
        ];
        if ($workplaceKind === 'department') {
            foreach (['timezone', 'roster', 'assignments', 'cadence'] as $key) {
                $empty[$key] = $emptyComponent('not_applicable', 'La consulta seleccionada corresponde a un departamento, no a una localidad física.');
            }
            return $empty;
        }
        if ($demoMode) {
            foreach (['timezone', 'roster', 'assignments', 'cadence'] as $key) {
                $empty[$key] = $emptyComponent('not_verifiable', 'El modo de demostración no consulta fuentes operativas.');
            }
            return $empty;
        }
        if (!$scheduleReadAllowed) {
            foreach (['timezone', 'roster', 'assignments', 'cadence'] as $key) {
                $empty[$key] = $emptyComponent('permission_denied', 'Se requiere permiso vigente de lectura de programación para consultar esta fuente.');
            }
            return $empty;
        }

        $timezoneReader = new ChecadorWeeklyScheduleSqlReadService();
        $timezoneResolution = null;
        $timezoneDateResolved = false;
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $timezoneResolution = $timezoneReader->timezoneResolutionForDate($workplaceId, $date);
            if (($timezoneResolution['status'] ?? '') !== 'configured') break;
            $localDate = ChecadorOperationalPeriod::currentLocalDate(
                (string) ($timezoneResolution['timezone'] ?? ''),
                $nowUtc
            );
            if ($localDate === null) {
                $timezoneResolution = ['status' => 'inconsistent', 'timezone' => null,
                    'reference_date' => $date, 'effective_from' => null, 'effective_until' => null];
                break;
            }
            if ($localDate === $date) {
                $timezoneDateResolved = true;
                break;
            }
            $date = $localDate;
        }
        if (!$timezoneDateResolved && ($timezoneResolution['status'] ?? '') === 'configured') {
            $timezoneResolution = ['status' => 'inconsistent', 'timezone' => null,
                'reference_date' => $date, 'effective_from' => null, 'effective_until' => null];
        }
        $empty['reference_date'] = $date;
        $timezoneResolution ??= ['status' => 'unavailable'];
        $timezoneStatus = (string) ($timezoneResolution['status'] ?? 'unavailable');
        $timezoneState = match ($timezoneStatus) {
            'configured' => 'configured',
            'future' => 'future',
            'missing', 'expired' => 'missing',
            'inconsistent' => 'inconsistent',
            'invalid_request' => 'inconsistent',
            default => 'unavailable',
        };
        $timezoneDetail = match ($timezoneStatus) {
            'configured' => 'La zona horaria IANA tiene una única versión válida para la fecha de referencia.'
                . (!empty($timezoneResolution['effective_from']) ? ' Vigente desde ' . $timezoneResolution['effective_from'] . '.' : ''),
            'future' => 'La siguiente versión de zona horaria comienza el ' . (string) ($timezoneResolution['effective_from'] ?? 'una fecha futura') . '; no cubre la fecha de referencia.',
            'missing' => 'No existe una versión de zona horaria para la fecha de referencia.',
            'expired' => 'Las versiones de zona horaria registradas ya no cubren la fecha de referencia.',
            'inconsistent' => 'La fuente devolvió versiones ambiguas o un identificador IANA inválido.',
            default => 'Falló la lectura SQL de la zona horaria; el error se registra sin exponer detalles internos.',
        };
        $empty['timezone'] = $emptyComponent($timezoneState, $timezoneDetail, $timezoneResolution['effective_from'] ?? null);

        if ($timezoneStatus === 'configured') {
            try {
                $timezone = (string) $timezoneResolution['timezone'];
                $roster = (new ChecadorAttendanceRosterService())->workersForScheduleDate($workplaceId, $date, $timezone, false);
                $workers = is_array($roster['workers'] ?? null) ? $roster['workers'] : [];
                $workerIds = array_values(array_unique(array_filter(array_map(
                    static fn(mixed $worker): int => is_array($worker) ? (int) ($worker['worker_id'] ?? 0) : 0,
                    $workers
                ), static fn(int $id): bool => $id > 0)));
                $empty['worker_count'] = count($workerIds);
                $rosterStatus = (string) ($roster['status'] ?? 'unavailable');
                $rosterState = match (true) {
                    $rosterStatus === 'ready' && $workerIds !== [] => 'configured',
                    $rosterStatus === 'ready' => 'missing',
                    $rosterStatus === 'partial' => 'inconsistent',
                    in_array($rosterStatus, ['historical_roster_unavailable', 'demo_unavailable'], true) => 'missing',
                    default => 'unavailable',
                };
                $empty['roster'] = $emptyComponent($rosterState,
                    $rosterState === 'configured'
                        ? count($workerIds) . ' trabajadores activos se resolvieron para la localidad y fecha mediante el padrón del Checador.'
                        : ((string) ($roster['message'] ?? '') ?: ($rosterState === 'missing'
                            ? 'No hay personal activo verificable para la fecha.'
                            : 'Falló la consulta autorizada del padrón.')));

                if ($workerIds === []) {
                    $empty['assignments'] = $emptyComponent($rosterState === 'unavailable' ? 'unavailable' : 'missing',
                        'No hay trabajadores en el padrón de referencia para validar adscripciones canónicas.');
                } else {
                    $instant = (new DateTimeImmutable($date . ' 12:00:00', new DateTimeZone($timezone)))
                        ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
                    $resolved = (new WorkerWorkplaceAssignmentResolver())
                        ->resolveAssignmentsForWorkersAndInstants($workerIds, [$instant]);
                    $canonicalCount = 0;
                    $invalidCount = 0;
                    foreach ($workerIds as $workerId) {
                        $assignment = $resolved[$workerId][0] ?? [];
                        if (($assignment['status'] ?? '') === 'DATA_INVALID') {
                            $invalidCount++;
                            continue;
                        }
                        $items = is_array($assignment['assignments'] ?? null) ? $assignment['assignments'] : [];
                        if (($assignment['status'] ?? '') === 'RESOLVED_SINGLE' && count($items) === 1
                            && (int) ($items[0]['workplace_id'] ?? 0) === $workplaceId) $canonicalCount++;
                    }
                    $empty['canonical_assignment_count'] = $canonicalCount;
                    $assignmentState = $invalidCount > 0 || $canonicalCount !== count($workerIds)
                        ? 'inconsistent' : 'configured';
                    $empty['assignments'] = $emptyComponent($assignmentState,
                        $invalidCount > 0
                            ? $invalidCount . ' adscripciones no se pudieron validar por datos inválidos; no se sustituyeron con la localidad heredada.'
                            : $canonicalCount . ' adscripciones canónicas vigentes de ' . count($workerIds) . ' trabajadores para la fecha de referencia.');
                }
            } catch (Throwable) {
                $empty['roster'] = $emptyComponent('unavailable', 'Falló la consulta SQL autorizada del padrón; no se presenta como vacío.');
                $empty['assignments'] = $emptyComponent('unavailable', 'Falló la consulta del resolvedor canónico de adscripciones.');
            }
        } else {
            $empty['roster'] = $emptyComponent($timezoneState, 'El padrón no se consultó porque falta una zona horaria efectiva para la fecha.');
            $empty['assignments'] = $emptyComponent($timezoneState, 'Las adscripciones no se evaluaron sin una fecha y zona horaria autorizadas.');
        }

        try {
            $cadence = ChecadorPayrollPeriodConfigurationService::resolveForDate($workplaceId, $date);
            $cadenceStatus = (string) ($cadence['status'] ?? 'unavailable');
            $isFuture = $cadenceStatus === 'legacy_compatibility'
                && is_string($cadence['effective_to_exclusive'] ?? null)
                && $cadence['effective_to_exclusive'] > $date;
            $cadenceState = match (true) {
                $cadenceStatus === 'configured' => 'configured',
                $isFuture => 'future',
                $cadenceStatus === 'legacy_compatibility' => 'pending',
                $cadenceStatus === 'unconfigured' => 'missing',
                $cadenceStatus === 'history_invalid' => 'inconsistent',
                default => 'unavailable',
            };
            $cadenceDetail = match ($cadenceState) {
                'configured' => (string) ($cadence['cadence'] ?? 'Periodicidad') . ' está vigente desde '
                    . (string) ($cadence['effective_from'] ?? 'una fecha institucional') . '.',
                'future' => (string) ($cadence['cadence'] ?? 'La periodicidad institucional') . ' inicia el '
                    . (string) ($cadence['effective_to_exclusive'] ?? 'una fecha futura') . '; aún no rige para la fecha de referencia.',
                'pending' => 'Sólo se resolvió compatibilidad heredada; falta una versión institucional verificable para esta fecha.',
                'missing' => 'No existe periodicidad configurada para esta localidad.',
                'inconsistent' => 'El historial de periodicidad no forma una cadena institucional válida.',
                default => 'Falló la consulta SQL de periodicidad; no se sustituyó por un valor arbitrario.',
            };
            $empty['cadence'] = $emptyComponent($cadenceState, $cadenceDetail, $cadence['effective_from'] ?? null);
        } catch (Throwable) {
            $empty['cadence'] = $emptyComponent('unavailable', 'Falló la consulta SQL de periodicidad; el error no se presenta como ausencia de datos.');
        }
        return $empty;
    }

    private static function isCivilDate(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC'));
        return $parsed !== false && $parsed->format('Y-m-d') === $date && !array_filter(\DateTimeImmutable::getLastErrors() ?: []);
    }

    /** @return array<string,mixed> */
    private static function emptyResult(string $status): array
    {
        return ['status' => $status, 'demo_mode' => false, 'workplace_id' => null, 'workplace_kind' => 'unknown',
            'permissions' => [], 'mapping' => ['status' => 'not_used', 'physical_station_id' => null, 'name' => null],
            'policy' => ['status' => 'not_requested', 'data' => null],
            'api_templates' => ['status' => 'not_requested', 'items' => [], 'message' => ''],
            'api_history' => ['status' => 'not_requested', 'effective_schedule' => null, 'assignments' => [], 'message' => ''],
            'audit_history' => ['status' => 'not_requested', 'items' => [], 'pagination' => self::emptyAuditPagination()],
            'legacy_schedules' => ['status' => 'not_used_as_v2_source', 'items' => []],
            'legacy_rules' => ['status' => 'not_used_as_v2_source', 'configured' => false, 'retardo' => null, 'incidencia' => null],
            'legacy_profiles' => ['status' => 'not_used_as_v2_source', 'active_count' => null],
            'reader_profiles' => ['status' => 'not_integrated', 'items' => []],
            'positions' => ['status' => 'not_requested', 'items' => []],
            'device_auth' => ['status' => 'not_integrated', 'message' => 'La lectura de autenticación de dispositivos no está integrada en esta vista.'],
            'device_link' => ['ok' => false, 'status' => 'not_integrated', 'items' => [], 'can_link' => false, 'can_manage' => false]];
    }
}
