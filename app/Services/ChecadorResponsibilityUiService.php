<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Operativo\RhPuestos;
use App\Models\Usuario;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Capsule\Manager as Capsule;
use Throwable;

/**
 * Presentation and read/write adapter for Responsabilidades administrativas.
 *
 * Architectural boundaries:
 * - Never modifies frozen AUTH-02/AUTH-03 backend contracts.
 * - Never implements a second authorization resolver.
 * - Delegates 100% of writes to ChecadorStationIncidenceResponsibilityPublicationService::publish().
 * - Formats human-readable Mexican Spanish projections without exposing internal codes, hashes, or table names.
 */
final class ChecadorResponsibilityUiService
{
    public const DEFAULT_TIMEZONE = 'America/Mexico_City';

    /** @var array<string,array{label:string,description:string,capability:string,order:int}> */
    public const ACTION_CATALOG = [
        'CREATE' => [
            'label' => 'Crear incidencias',
            'description' => 'Registrar nuevas incidencias para colaboradores de la localidad.',
            'capability' => ChecadorV2PermissionService::INCIDENCE_CREATE,
            'order' => 1,
        ],
        'REVISE' => [
            'label' => 'Corregir incidencias',
            'description' => 'Registrar correcciones o aclaraciones sobre una incidencia existente.',
            'capability' => ChecadorV2PermissionService::INCIDENCE_REVISE,
            'order' => 2,
        ],
        'APPROVE' => [
            'label' => 'Autorizar incidencias',
            'description' => 'Aprobar incidencias que requieren validación administrativa.',
            'capability' => ChecadorV2PermissionService::INCIDENCE_APPROVE,
            'order' => 3,
        ],
        'REJECT' => [
            'label' => 'Rechazar incidencias',
            'description' => 'Denegar solicitudes de incidencia con motivo administrativo.',
            'capability' => ChecadorV2PermissionService::INCIDENCE_REJECT,
            'order' => 4,
        ],
        'REVOKE' => [
            'label' => 'Revocar incidencias',
            'description' => 'Dejar sin efecto una incidencia previamente autorizada o activa.',
            'capability' => ChecadorV2PermissionService::INCIDENCE_REVOKE,
            'order' => 5,
        ],
    ];

    /** @var array<string,string> */
    public const INCIDENCE_TYPE_LABELS = [
        '*' => 'Regla general (todos los tipos)',
        'VACATION' => 'Vacaciones',
        'PERMISSION' => 'Permiso',
        'DISABILITY' => 'Incapacidad',
        'AUTHORIZED_LATENESS' => 'Retardo autorizado',
        'AUTHORIZED_EARLY_DEPARTURE' => 'Salida anticipada autorizada',
        'OFFICIAL_MISSION' => 'Comisión oficial',
    ];

    /** @var array<string,array{label:string,short_label:string,description:string}> */
    public const MODE_CATALOG = [
        'POSITION' => [
            'label' => 'Por puesto',
            'short_label' => 'Por puesto',
            'description' => 'Cualquier colaborador activo con alguno de los puestos seleccionados y alcance en la localidad.',
        ],
        'USER' => [
            'label' => 'Por persona',
            'short_label' => 'Por persona',
            'description' => 'Únicamente las personas activas seleccionadas expresamente con alcance en la localidad.',
        ],
        'POSITION_AND_USER' => [
            'label' => 'Por puesto y persona',
            'short_label' => 'Por puesto y persona',
            'description' => 'Deben cumplirse ambas condiciones al mismo tiempo: la persona debe estar seleccionada y ocupar alguno de los puestos indicados.',
        ],
    ];

    /** @var null|ChecadorStationIncidenceResponsibilitySqlService */
    private $readService;

    /** @var null|ChecadorStationIncidenceResponsibilityPublicationService */
    private $publicationService;

    /** @var null|callable(int,DateTimeInterface):array<string,mixed> */
    private $effectiveReader;

    /** @var null|callable(int):array<string,mixed> */
    private $historyReader;

    /** @var null|callable(int,array,string,string,string,int,?string):array<string,mixed> */
    private $publisher;

    /** @var callable():DateTimeImmutable */
    private $clock;

    /** @var null|callable(int,string):?string */
    private $timezoneResolver;

    /** @var null|callable(int):array<string,mixed> */
    private $policyReader;

    /** @var null|callable(int,int,string,DateTimeInterface):array<string,mixed> */
    private $grantResolver;

    /** @var null|callable(int,int):array<string,mixed> */
    private $candidateScopeResolver;

    /** @var null|callable():array<int,array{id:int,name:string}> */
    private $positionsLoader;

    /** @var null|callable():array<int,array{id:int,name:string,position_id:int,position_name:string}> */
    private $usersLoader;

    /** @var null|callable(int):array<int,array<string,mixed>> */
    private $versionDetailsLoader;

    public function __construct(
        ?ChecadorStationIncidenceResponsibilitySqlService $readService = null,
        ?ChecadorStationIncidenceResponsibilityPublicationService $publicationService = null,
        ?callable $clock = null,
        ?callable $timezoneResolver = null,
        ?callable $policyReader = null,
        ?callable $grantResolver = null,
        ?callable $candidateScopeResolver = null,
        ?callable $positionsLoader = null,
        ?callable $usersLoader = null,
        ?callable $versionDetailsLoader = null,
        ?callable $effectiveReader = null,
        ?callable $historyReader = null,
        ?callable $publisher = null
    ) {
        $this->readService = $readService;
        $this->publicationService = $publicationService;
        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->timezoneResolver = $timezoneResolver;
        $this->policyReader = $policyReader;
        $this->grantResolver = $grantResolver;
        $this->candidateScopeResolver = $candidateScopeResolver;
        $this->positionsLoader = $positionsLoader;
        $this->usersLoader = $usersLoader;
        $this->versionDetailsLoader = $versionDetailsLoader;
        $this->effectiveReader = $effectiveReader;
        $this->historyReader = $historyReader;
        $this->publisher = $publisher;
    }

    /**
     * Evaluate whether the authenticated actor currently holds effective INCIDENCE_CONFIGURE capability.
     *
     * @return array{can_configure:bool,reason:string,label:string}
     */
    public function evaluateConfigureCapability(object $actor, ?DateTimeInterface $nowUtc = null): array
    {
        $userId = (int) ($actor->id ?? 0);
        $positionId = (int) ($actor->id_puesto ?? 0);
        $status = isset($actor->estatus) ? (int) $actor->estatus : 0;

        if ($userId < 1 || $positionId < 1 || $status !== 0) {
            return [
                'can_configure' => false,
                'reason' => 'inactive_or_unmapped_actor',
                'label' => 'Solo consulta',
            ];
        }

        $at = $this->utcInstant($nowUtc);
        $grant = $this->resolveGrant($userId, $positionId, ChecadorV2PermissionService::INCIDENCE_CONFIGURE, $at);
        $allowed = !empty($grant['allowed']) && !empty($grant['validity_supported']);

        return [
            'can_configure' => $allowed,
            'reason' => $allowed ? 'ok' : (string) ($grant['reason'] ?? 'permission_denied'),
            'label' => $allowed ? 'Autorizado para publicar' : 'Solo consulta',
        ];
    }

    /**
     * Build the full read-only workspace payload for one authorized locality.
     *
     * @param array<int,array<string,mixed>> $authorizedWorkplaces
     * @return array<string,mixed>
     */
    public function loadWorkspace(
        object $actor,
        int $workplaceId,
        array $authorizedWorkplaces,
        ?DateTimeInterface $nowUtc = null
    ): array {
        $at = $this->utcInstant($nowUtc);
        $workplace = self::findWorkplace($workplaceId, $authorizedWorkplaces);
        if ($workplace === null) {
            return [
                'ok' => false,
                'state' => 'out_of_scope',
                'message' => 'No tienes autorización para consultar las responsabilidades de la localidad solicitada.',
            ];
        }

        $timezone = $this->resolveTimezone($workplaceId, $at);
        $tz = new DateTimeZone($timezone);
        $nowLocal = $at->setTimezone($tz);
        $configureCapability = $this->evaluateConfigureCapability($actor, $at);

        $effectiveRaw = $this->readEffective($workplaceId, $at);
        $historyRaw = $this->readHistory($workplaceId);

        $positions = $this->loadActivePositions();
        $positionsById = [];
        foreach ($positions as $position) {
            $positionsById[(int) $position['id']] = $position['name'];
        }

        $eligibleUsers = $this->loadEligibleUsersForWorkplace($workplaceId, $at, $positionsById);
        $usersById = [];
        foreach ($eligibleUsers as $user) {
            $usersById[(int) $user['id']] = $user;
        }

        $versionDetails = $this->loadVersionMetadataAndRules($workplaceId, $historyRaw);
        $allReferencedNames = $this->resolveAdditionalActorAndSelectionNames($versionDetails, $effectiveRaw, $positionsById, $usersById);
        $positionsLookup = $allReferencedNames['positions'];
        $usersLookup = $allReferencedNames['users'];

        $model = $this->presentEffectiveModel($effectiveRaw, $historyRaw, $versionDetails, $at, $tz, $positionsLookup, $usersLookup);
        $history = $this->presentHistory($historyRaw, $versionDetails, $at, $tz, $positionsLookup, $usersLookup);
        $policies = $this->presentAuthorizationPolicies($workplaceId, $tz);

        $latestVersionNumber = 0;
        foreach ($history['items'] as $item) {
            $num = (int) ($item['version'] ?? 0);
            if ($num > $latestVersionNumber) {
                $latestVersionNumber = $num;
            }
        }

        $catalogNotices = [];
        if ($positions === []) {
            $catalogNotices[] = [
                'code' => 'no_positions',
                'level' => 'warning',
                'message' => 'No hay puestos activos disponibles en el catálogo institucional para asignar responsabilidades.',
            ];
        }
        if ($eligibleUsers === []) {
            $catalogNotices[] = [
                'code' => 'no_eligible_users',
                'level' => 'warning',
                'message' => 'No se encontraron usuarios activos con alcance autorizado en esta localidad.',
            ];
        }

        return [
            'ok' => $model['state'] !== 'load_error',
            'state' => $model['state'],
            'workplace' => [
                'id' => (int) $workplace['id'],
                'name' => (string) $workplace['nombre'],
                'kind' => (string) ($workplace['kind'] ?? 'station'),
                'timezone' => $timezone,
            ],
            'server_time' => [
                'local_iso' => $nowLocal->format('Y-m-d\TH:i'),
                'local_display' => self::formatLocalDateTime($at, $tz),
                'default_effective_from_local' => $nowLocal->modify('+5 minutes')->format('Y-m-d\TH:i'),
            ],
            'permissions' => [
                'can_configure' => $configureCapability['can_configure'],
                'capability_label' => $configureCapability['label'],
                'read_only_notice' => $configureCapability['can_configure']
                    ? null
                    : 'Modo de solo consulta. Tu perfil no cuenta con permiso vigente para publicar configuraciones de responsabilidades administrativas.',
            ],
            'model' => $model,
            'expected_version' => $latestVersionNumber,
            'actions' => $this->presentActionRows($model, $positionsLookup, $usersLookup),
            'draft_seed_rules' => $this->buildDraftSeedRules($model, $versionDetails),
            'policies' => $policies,
            'history' => $history,
            'catalogs' => [
                'actions' => self::actionCatalogList(),
                'incidence_types' => self::incidenceTypeList(),
                'modes' => self::modeCatalogList(),
                'positions' => $positions,
                'users' => $eligibleUsers,
                'notices' => $catalogNotices,
            ],
        ];
    }

    /**
     * Build a non-mutating server-side review preview before atomic publication.
     *
     * @param array<int,array<string,mixed>> $rawRules
     * @param array<int,array<string,mixed>> $authorizedWorkplaces
     * @return array<string,mixed>
     */
    public function buildReviewPreview(
        object $actor,
        int $workplaceId,
        array $rawRules,
        string $effectiveFromLocal,
        ?string $effectiveUntilLocal,
        string $reason,
        int $expectedVersion,
        array $authorizedWorkplaces,
        ?DateTimeInterface $nowUtc = null
    ): array {
        $at = $this->utcInstant($nowUtc);
        $workplace = self::findWorkplace($workplaceId, $authorizedWorkplaces);
        if ($workplace === null) {
            return ['ok' => false, 'code' => 'out_of_scope', 'message' => 'No tienes autorización para configurar esta localidad.'];
        }

        $configure = $this->evaluateConfigureCapability($actor, $at);
        if (!$configure['can_configure']) {
            return ['ok' => false, 'code' => 'configuration_capability_denied', 'message' => 'No cuentas con permiso vigente para configurar o publicar responsabilidades administrativas.'];
        }

        $timezone = $this->resolveTimezone($workplaceId, $at);
        $tz = new DateTimeZone($timezone);

        $blockers = [];
        $warnings = [];

        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            $blockers[] = 'Debes indicar el motivo administrativo de la publicación.';
        } elseif (mb_strlen($trimmedReason) > 500) {
            $blockers[] = 'El motivo no puede exceder 500 caracteres.';
        }

        $parsedFrom = $this->parseLocalDateTimeToUtc($effectiveFromLocal, $tz);
        if ($parsedFrom === null) {
            $blockers[] = 'Indica una fecha y hora de inicio de vigencia válida.';
        } elseif ($parsedFrom < $at) {
            $blockers[] = 'La vigencia no puede iniciar en una fecha u hora pasada. Ajusta el inicio a un momento igual o posterior al actual.';
        }

        $parsedUntil = null;
        if ($effectiveUntilLocal !== null && trim($effectiveUntilLocal) !== '') {
            $parsedUntil = $this->parseLocalDateTimeToUtc($effectiveUntilLocal, $tz);
            if ($parsedUntil === null) {
                $blockers[] = 'La fecha y hora de fin de vigencia no es válida.';
            } elseif ($parsedFrom !== null && $parsedUntil <= $parsedFrom) {
                $blockers[] = 'La fecha de fin de vigencia debe ser posterior a la fecha de inicio.';
            }
        }

        $parsedRules = $this->parseAndValidateDraftRules($rawRules);
        foreach ($parsedRules['errors'] as $error) {
            $blockers[] = $error;
        }
        $normalizedRules = $parsedRules['rules'];

        $positions = $this->loadActivePositions();
        $positionsById = [];
        foreach ($positions as $position) {
            $positionsById[(int) $position['id']] = $position['name'];
        }
        $eligibleUsers = $this->loadEligibleUsersForWorkplace($workplaceId, $parsedFrom ?? $at, $positionsById);
        $usersById = [];
        foreach ($eligibleUsers as $user) {
            $usersById[(int) $user['id']] = $user;
        }

        foreach ($normalizedRules as $rule) {
            $actionLabel = self::ACTION_CATALOG[$rule['action']]['label'] ?? $rule['action'];
            $typeLabel = self::INCIDENCE_TYPE_LABELS[$rule['incidence_type']] ?? $rule['incidence_type'];
            $ruleName = $rule['incidence_type'] === '*' ? $actionLabel : ($actionLabel . ' · ' . $typeLabel);

            foreach ($rule['position_ids'] as $pid) {
                if (!isset($positionsById[$pid])) {
                    $blockers[] = "En «{$ruleName}» se seleccionó un puesto que ya no está activo.";
                }
            }
            foreach ($rule['user_ids'] as $uid) {
                if (!isset($usersById[$uid])) {
                    $blockers[] = "En «{$ruleName}» se seleccionó una persona que no está activa o no tiene alcance en la localidad.";
                }
            }

            if ($rule['mode'] === 'POSITION_AND_USER') {
                $matchingPairs = 0;
                foreach ($rule['user_ids'] as $uid) {
                    $u = $usersById[$uid] ?? null;
                    if ($u !== null && in_array((int) $u['position_id'], $rule['position_ids'], true)) {
                        $matchingPairs++;
                    }
                }
                if ($matchingPairs === 0) {
                    $blockers[] = "En «{$ruleName}» (Por puesto y persona) ninguna persona seleccionada ocupa alguno de los puestos seleccionados.";
                }
            }

            // Check whether at least one matching candidate holds operational capability at effective start.
            $capabilityKey = self::ACTION_CATALOG[$rule['action']]['capability'] ?? '';
            $hasCapableCandidate = false;
            foreach ($eligibleUsers as $candidate) {
                $matches = match ($rule['mode']) {
                    'POSITION' => in_array((int) $candidate['position_id'], $rule['position_ids'], true),
                    'USER' => in_array((int) $candidate['id'], $rule['user_ids'], true),
                    'POSITION_AND_USER' => in_array((int) $candidate['id'], $rule['user_ids'], true)
                        && in_array((int) $candidate['position_id'], $rule['position_ids'], true),
                    default => false,
                };
                if ($matches && !empty($candidate['capabilities'][$rule['action']])) {
                    $hasCapableCandidate = true;
                    break;
                }
            }
            if (!$hasCapableCandidate && $capabilityKey !== '') {
                $warnings[] = "En «{$ruleName}» no se detecta actualmente una persona con capacidad operativa vigente para esa acción; el servidor impedirá publicar si nadie puede ejercerla al inicio de vigencia.";
            }

            if ($rule['incidence_type'] !== '*') {
                $warnings[] = "La regla específica «{$ruleName}» reemplaza a la regla general para ese tipo de incidencia. Si quedara inválida o sin responsables efectivos, no se aplicará la regla general automáticamente.";
            }
        }

        $historyRaw = $this->readHistory($workplaceId);
        $currentLatestVersion = 0;
        if (($historyRaw['status'] ?? '') === 'OK') {
            foreach ($historyRaw['items'] ?? [] as $item) {
                $v = (int) ($item['version'] ?? 0);
                if ($v > $currentLatestVersion) {
                    $currentLatestVersion = $v;
                }
            }
        } elseif (($historyRaw['status'] ?? '') === 'DEPENDENCY_UNAVAILABLE') {
            $blockers[] = 'El almacenamiento de responsabilidades no está disponible en este momento.';
        }

        if ($expectedVersion !== $currentLatestVersion) {
            $blockers[] = 'Se publicó una versión más reciente mientras preparabas los cambios. Actualiza la vista antes de publicar.';
        }

        $effectiveRaw = $this->readEffective($workplaceId, $at);
        $previousRules = ($effectiveRaw['status'] ?? '') === 'EFFECTIVE' && is_array($effectiveRaw['rules'] ?? null)
            ? $effectiveRaw['rules']
            : [];

        $diff = $this->computeRulesDiff($previousRules, $normalizedRules, $positionsById, $usersById);

        if ($parsedUntil !== null) {
            $warnings[] = 'Al vencer la fecha de fin de vigencia, la localidad dejará de tener una configuración activa hasta que se publique una nueva versión.';
        }
        if ($currentLatestVersion === 0) {
            $warnings[] = 'Al publicar esta primera versión, la localidad dejará la configuración general y aplicará los responsables definidos para cada acción.';
        }

        $previewRules = array_map(
            fn(array $rule): array => $this->presentSingleRule($rule, $positionsById, $usersById),
            $normalizedRules
        );

        return [
            'ok' => true,
            'can_publish' => $blockers === [],
            'blockers' => array_values(array_unique($blockers)),
            'warnings' => array_values(array_unique($warnings)),
            'expected_version' => $currentLatestVersion,
            'next_version' => $currentLatestVersion + 1,
            'effective_from_local' => $parsedFrom !== null ? self::formatLocalDateTime($parsedFrom, $tz) : '',
            'effective_until_local' => $parsedUntil !== null ? self::formatLocalDateTime($parsedUntil, $tz) : 'Sin vencimiento programado',
            'effective_from_utc' => $parsedFrom !== null ? $parsedFrom->format('Y-m-d\TH:i:s\Z') : '',
            'effective_until_utc' => $parsedUntil !== null ? $parsedUntil->format('Y-m-d\TH:i:s\Z') : null,
            'reason' => $trimmedReason,
            'rules' => $previewRules,
            'diff' => $diff,
        ];
    }

    /**
     * Atomically publish a new responsibility snapshot through the frozen AUTH-02D service.
     *
     * @param array<int,array<string,mixed>> $rawRules
     * @param array<int,array<string,mixed>> $authorizedWorkplaces
     * @return array<string,mixed>
     */
    public function publishConfiguration(
        object $actor,
        int $workplaceId,
        array $rawRules,
        string $effectiveFromLocal,
        ?string $effectiveUntilLocal,
        string $reason,
        int $expectedVersion,
        string $idempotencyKey,
        array $authorizedWorkplaces,
        ?DateTimeInterface $nowUtc = null
    ): array {
        $at = $this->utcInstant($nowUtc);
        $workplace = self::findWorkplace($workplaceId, $authorizedWorkplaces);
        if ($workplace === null) {
            return [
                'ok' => false,
                'http_status' => 403,
                'code' => 'out_of_scope',
                'message' => 'No tienes autorización para publicar configuraciones en esta localidad.',
            ];
        }

        $configure = $this->evaluateConfigureCapability($actor, $at);
        if (!$configure['can_configure']) {
            return [
                'ok' => false,
                'http_status' => 403,
                'code' => 'configuration_capability_denied',
                'message' => 'No cuentas con permiso vigente para publicar responsabilidades administrativas.',
            ];
        }

        $timezone = $this->resolveTimezone($workplaceId, $at);
        $tz = new DateTimeZone($timezone);

        $trimmedReason = trim($reason);
        if ($trimmedReason === '' || mb_strlen($trimmedReason) > 500) {
            return [
                'ok' => false,
                'http_status' => 422,
                'code' => 'invalid_reason',
                'message' => 'Indica un motivo administrativo válido de entre 1 y 500 caracteres.',
            ];
        }

        $parsedFrom = $this->parseLocalDateTimeToUtc($effectiveFromLocal, $tz);
        if ($parsedFrom === null) {
            return [
                'ok' => false,
                'http_status' => 422,
                'code' => 'invalid_effective_date',
                'message' => 'La fecha y hora de inicio de vigencia no tiene un formato válido.',
            ];
        }

        $parsedUntil = null;
        if ($effectiveUntilLocal !== null && trim($effectiveUntilLocal) !== '') {
            $parsedUntil = $this->parseLocalDateTimeToUtc($effectiveUntilLocal, $tz);
            if ($parsedUntil === null || $parsedUntil <= $parsedFrom) {
                return [
                    'ok' => false,
                    'http_status' => 422,
                    'code' => 'invalid_effective_date',
                    'message' => 'La fecha y hora de fin de vigencia debe ser posterior al inicio.',
                ];
            }
        }

        $parsedRules = $this->parseAndValidateDraftRules($rawRules);
        if ($parsedRules['errors'] !== []) {
            return [
                'ok' => false,
                'http_status' => 422,
                'code' => 'invalid_rules',
                'message' => $parsedRules['errors'][0],
            ];
        }

        $trimmedKey = trim($idempotencyKey);
        if ($trimmedKey === '' || strlen($trimmedKey) > 255) {
            $trimmedKey = bin2hex(random_bytes(16));
        }

        $publishResult = $this->invokePublish(
            $workplaceId,
            $parsedRules['rules'],
            $parsedFrom->format('Y-m-d\TH:i:s\Z'),
            $trimmedKey,
            $trimmedReason,
            $expectedVersion,
            $parsedUntil?->format('Y-m-d\TH:i:s\Z')
        );

        if (empty($publishResult['ok'])) {
            $errorCode = (string) ($publishResult['error'] ?? 'responsibility_persistence_unavailable');
            $mapped = self::mapPublicationError($errorCode);
            return [
                'ok' => false,
                'http_status' => $mapped['http_status'],
                'code' => $mapped['code'],
                'message' => $mapped['message'],
            ];
        }

        $publishedVersion = (int) ($publishResult['version'] ?? ($expectedVersion + 1));
        $idempotent = !empty($publishResult['idempotent']);

        return [
            'ok' => true,
            'http_status' => 200,
            'version' => $publishedVersion,
            'effective_from_local' => self::formatLocalDateTime($parsedFrom, $tz),
            'idempotent' => $idempotent,
            'message' => $idempotent
                ? "La versión {$publishedVersion} ya había sido publicada con esta solicitud."
                : "La versión {$publishedVersion} de responsabilidades administrativas se publicó correctamente.",
        ];
    }

    /**
     * Translate frozen backend publication errors into safe, clear Mexican Spanish messages.
     *
     * @return array{http_status:int,code:string,message:string}
     */
    public static function mapPublicationError(string $errorCode): array
    {
        if (str_starts_with($errorCode, 'no_effective_responsible:')) {
            $parts = explode(':', $errorCode);
            $action = self::ACTION_CATALOG[$parts[1] ?? '']['label'] ?? 'una acción administrativa';
            $typeKey = $parts[2] ?? '*';
            $typeLabel = $typeKey === '*' ? 'regla general' : (self::INCIDENCE_TYPE_LABELS[$typeKey] ?? 'regla específica');
            return [
                'http_status' => 422,
                'code' => 'no_effective_responsible',
                'message' => "No se pudo publicar porque en «{$action}» ({$typeLabel}) ninguna persona seleccionada cuenta con capacidad operativa vigente y alcance en la localidad para el inicio de vigencia.",
            ];
        }

        return match ($errorCode) {
            'version_conflict' => [
                'http_status' => 409,
                'code' => 'version_conflict',
                'message' => 'Otro administrador publicó una versión más reciente para esta localidad. Actualiza la vista para revisar la versión vigente antes de volver a publicar.',
            ],
            'idempotency_key_conflict' => [
                'http_status' => 409,
                'code' => 'idempotency_key_conflict',
                'message' => 'Esta solicitud de publicación ya se utilizó con otros datos. Abre nuevamente la revisión para confirmar una publicación limpia.',
            ],
            'effective_date_in_past' => [
                'http_status' => 422,
                'code' => 'effective_date_in_past',
                'message' => 'La fecha y hora de inicio de vigencia ya quedó en el pasado. Selecciona un momento actual o futuro.',
            ],
            'effective_date_overlap', 'invalid_effective_date' => [
                'http_status' => 422,
                'code' => 'invalid_effective_date',
                'message' => 'La vigencia indicada se traslapa con otra versión o tiene un rango inválido. Revisa las fechas de inicio y fin.',
            ],
            'actor_privilege_expansion', 'self_assignment_denied' => [
                'http_status' => 403,
                'code' => 'self_escalation_denied',
                'message' => 'No es posible publicar una configuración que amplíe tus propias facultades operativas de incidencias.',
            ],
            'configuration_capability_denied', 'permission_denied', 'unauthenticated', 'active_administrator_required' => [
                'http_status' => 403,
                'code' => 'configuration_capability_denied',
                'message' => 'No cuentas con autorización vigente para publicar responsabilidades administrativas en esta localidad.',
            ],
            'locality_out_of_scope' => [
                'http_status' => 403,
                'code' => 'out_of_scope',
                'message' => 'La localidad seleccionada está fuera de tu alcance autorizado.',
            ],
            'selected_position_inactive' => [
                'http_status' => 422,
                'code' => 'selected_position_inactive',
                'message' => 'Uno o más puestos seleccionados ya no están activos en el catálogo institucional.',
            ],
            'selected_user_inactive' => [
                'http_status' => 422,
                'code' => 'selected_user_inactive',
                'message' => 'Una o más personas seleccionadas ya no están activas o su puesto dejó de estar vigente.',
            ],
            'initial_configuration_incomplete' => [
                'http_status' => 422,
                'code' => 'initial_configuration_incomplete',
                'message' => 'Debes configurar la regla general para las cinco acciones administrativas antes de publicar.',
            ],
            'duplicate_rule', 'invalid_rules', 'invalid_selections', 'invalid_input' => [
                'http_status' => 422,
                'code' => 'invalid_rules',
                'message' => 'Revisa las reglas configuradas: cada acción requiere un modo válido y al menos un responsable acorde al modo elegido.',
            ],
            'permission_evidence_unavailable', 'configuration_permission_evidence_unavailable',
            'security_dependency_unavailable', 'control_unavailable', 'responsibility_persistence_unavailable' => [
                'http_status' => 503,
                'code' => 'service_unavailable',
                'message' => 'No fue posible confirmar la publicación porque el servicio de almacenamiento no respondió de forma completa. No se aplicaron cambios.',
            ],
            default => [
                'http_status' => 500,
                'code' => 'publication_failed',
                'message' => 'No fue posible completar la publicación de responsabilidades en este momento.',
            ],
        };
    }

    /** @return list<array<string,mixed>> */
    public static function actionCatalogList(): array
    {
        $list = [];
        foreach (self::ACTION_CATALOG as $key => $meta) {
            $list[] = [
                'key' => $key,
                'label' => $meta['label'],
                'description' => $meta['description'],
                'order' => $meta['order'],
            ];
        }
        return $list;
    }

    /** @return list<array{key:string,label:string}> */
    public static function incidenceTypeList(): array
    {
        $list = [];
        foreach (ChecadorStationIncidenceResponsibilitySqlService::ACTIVE_TYPES as $typeKey) {
            $list[] = [
                'key' => $typeKey,
                'label' => self::INCIDENCE_TYPE_LABELS[$typeKey] ?? $typeKey,
            ];
        }
        return $list;
    }

    /** @return list<array{key:string,label:string,short_label:string,description:string}> */
    public static function modeCatalogList(): array
    {
        $list = [];
        foreach (self::MODE_CATALOG as $key => $meta) {
            $list[] = [
                'key' => $key,
                'label' => $meta['label'],
                'short_label' => $meta['short_label'],
                'description' => $meta['description'],
            ];
        }
        return $list;
    }

    /**
     * @param array<int,array<string,mixed>> $authorizedWorkplaces
     * @return array<string,mixed>|null
     */
    private static function findWorkplace(int $workplaceId, array $authorizedWorkplaces): ?array
    {
        foreach ($authorizedWorkplaces as $wp) {
            if ((int) ($wp['id'] ?? 0) === $workplaceId) {
                return $wp;
            }
        }
        return null;
    }

    /** @return array<string,mixed> */
    private function readEffective(int $workplaceId, DateTimeImmutable $atUtc): array
    {
        if ($this->effectiveReader !== null) {
            return ($this->effectiveReader)($workplaceId, $atUtc);
        }
        $this->readService ??= new ChecadorStationIncidenceResponsibilitySqlService();
        return $this->readService->readEffectiveConfiguration($workplaceId, $atUtc);
    }

    /** @return array<string,mixed> */
    private function readHistory(int $workplaceId): array
    {
        if ($this->historyReader !== null) {
            return ($this->historyReader)($workplaceId);
        }
        $this->readService ??= new ChecadorStationIncidenceResponsibilitySqlService();
        return $this->readService->history($workplaceId);
    }

    /**
     * @param list<array{action:string,incidence_type:string,mode:string,position_ids:list<int>,user_ids:list<int>}> $rules
     * @return array<string,mixed>
     */
    private function invokePublish(
        int $workplaceId,
        array $rules,
        string $effectiveFromUtc,
        string $idempotencyKey,
        string $reason,
        int $expectedVersion,
        ?string $effectiveUntilUtc
    ): array {
        if ($this->publisher !== null) {
            return ($this->publisher)($workplaceId, $rules, $effectiveFromUtc, $idempotencyKey, $reason, $expectedVersion, $effectiveUntilUtc);
        }
        $this->publicationService ??= new ChecadorStationIncidenceResponsibilityPublicationService();
        return $this->publicationService->publish(
            $workplaceId,
            $rules,
            $effectiveFromUtc,
            $idempotencyKey,
            $reason,
            $expectedVersion,
            $effectiveUntilUtc
        );
    }

    private function utcInstant(?DateTimeInterface $nowUtc): DateTimeImmutable
    {
        if ($nowUtc !== null) {
            return DateTimeImmutable::createFromInterface($nowUtc)->setTimezone(new DateTimeZone('UTC'));
        }
        return ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
    }

    private function resolveTimezone(int $workplaceId, DateTimeImmutable $atUtc): string
    {
        try {
            $date = $atUtc->format('Y-m-d');
            $tz = $this->timezoneResolver !== null
                ? ($this->timezoneResolver)($workplaceId, $date)
                : (new ChecadorWeeklyScheduleSqlReadService())->timezoneForDate($workplaceId, $date);
            if (is_string($tz) && $tz !== '' && in_array($tz, DateTimeZone::listIdentifiers(), true)) {
                return $tz;
            }
        } catch (Throwable) {
            // Fall back safely to Mexico City institutional timezone.
        }
        return self::DEFAULT_TIMEZONE;
    }

    /** @return array<string,mixed> */
    private function resolveGrant(int $userId, int $positionId, string $permission, DateTimeImmutable $atUtc): array
    {
        if ($this->grantResolver !== null) {
            return ($this->grantResolver)($userId, $positionId, $permission, $atUtc);
        }
        return ChecadorV2PermissionService::resolveEffectiveGrantAt($userId, $positionId, $permission, $atUtc);
    }

    /** @return array<string,mixed> */
    private function resolveCandidateScope(int $userId, int $workplaceId): array
    {
        if ($this->candidateScopeResolver !== null) {
            return ($this->candidateScopeResolver)($userId, $workplaceId);
        }
        return ChecadorAccessService::authorizeResponsibilityCandidate($userId, $workplaceId);
    }

    /** @return list<array{id:int,name:string}> */
    private function loadActivePositions(): array
    {
        if ($this->positionsLoader !== null) {
            return ($this->positionsLoader)();
        }
        try {
            $rows = RhPuestos::query()
                ->where('status', 1)
                ->orderBy('puesto')
                ->get(['id', 'puesto']);
            $items = [];
            foreach ($rows as $row) {
                $id = (int) $row->id;
                $name = trim((string) ($row->puesto ?? ''));
                if ($id > 0 && $name !== '') {
                    $items[] = ['id' => $id, 'name' => $name];
                }
            }
            return $items;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Load active institutional users with authorized scope for this locality and annotate per-action capability.
     *
     * @param array<int,string> $positionsById
     * @return list<array<string,mixed>>
     */
    private function loadEligibleUsersForWorkplace(int $workplaceId, DateTimeImmutable $atUtc, array $positionsById): array
    {
        if ($this->usersLoader !== null) {
            $rawUsers = ($this->usersLoader)();
        } else {
            try {
                $rows = Capsule::table('tb_usuarios as u')
                    ->join('op_rh_puestos as p', 'p.id', '=', 'u.id_puesto')
                    ->where('u.estatus', 0)
                    ->where('p.status', 1)
                    ->orderBy('u.nombre')
                    ->get(['u.id', 'u.nombre', 'u.id_puesto', 'p.puesto as puesto_nombre']);
                $rawUsers = [];
                foreach ($rows as $row) {
                    $rawUsers[] = [
                        'id' => (int) $row->id,
                        'name' => trim((string) ($row->nombre ?? '')),
                        'position_id' => (int) $row->id_puesto,
                        'position_name' => trim((string) ($row->puesto_nombre ?? '')),
                    ];
                }
            } catch (Throwable) {
                return [];
            }
        }

        $eligible = [];
        foreach ($rawUsers as $row) {
            $uid = (int) ($row['id'] ?? 0);
            $pid = (int) ($row['position_id'] ?? 0);
            $name = trim((string) ($row['name'] ?? ''));
            if ($uid < 1 || $pid < 1 || $name === '') {
                continue;
            }
            $scope = $this->resolveCandidateScope($uid, $workplaceId);
            if (empty($scope['allowed'])) {
                continue;
            }
            $inScope = false;
            foreach (($scope['workplaces'] ?? []) as $wp) {
                if ((int) ($wp['id'] ?? 0) === $workplaceId) {
                    $inScope = true;
                    break;
                }
            }
            if (!$inScope && (int) ($scope['workplace_id'] ?? 0) !== $workplaceId) {
                continue;
            }

            $capabilities = [];
            foreach (self::ACTION_CATALOG as $actionKey => $meta) {
                $grant = $this->resolveGrant($uid, $pid, $meta['capability'], $atUtc);
                $capabilities[$actionKey] = !empty($grant['allowed']) && !empty($grant['validity_supported']);
            }

            $eligible[] = [
                'id' => $uid,
                'name' => $name,
                'position_id' => $pid,
                'position_name' => (string) ($row['position_name'] ?? $positionsById[$pid] ?? 'Puesto sin especificar'),
                'capabilities' => $capabilities,
            ];
        }

        usort($eligible, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        return $eligible;
    }

    /**
     * Read-only enrichment of published version metadata (reason, published timestamp, rules) for History UI.
     *
     * @param array<string,mixed> $historyRaw
     * @return array<int,array<string,mixed>> Indexed by version_id
     */
    private function loadVersionMetadataAndRules(int $workplaceId, array $historyRaw): array
    {
        if ($this->versionDetailsLoader !== null) {
            return ($this->versionDetailsLoader)($workplaceId);
        }
        if (($historyRaw['status'] ?? '') !== 'OK' || empty($historyRaw['items'])) {
            return [];
        }
        try {
            $versionIds = [];
            foreach ($historyRaw['items'] as $item) {
                $vid = (int) ($item['version_id'] ?? 0);
                if ($vid > 0) {
                    $versionIds[] = $vid;
                }
            }
            if ($versionIds === []) {
                return [];
            }
            $versions = Capsule::table('op_rh_v2_m06_responsibility_versions')
                ->where('id_localidad', $workplaceId)
                ->whereIn('id', $versionIds)
                ->get(['id', 'version_numero', 'motivo', 'publicado_at_utc', 'publicado_por_usuario_id']);

            $rules = Capsule::table('op_rh_v2_m06_responsibility_rules')
                ->whereIn('id_version', $versionIds)
                ->orderBy('accion')
                ->orderBy('tipo_incidencia')
                ->get(['id', 'id_version', 'accion', 'tipo_incidencia', 'modalidad']);

            $ruleIds = $rules->pluck('id')->map(static fn($v): int => (int) $v)->all();
            $posByRule = [];
            $usrByRule = [];
            if ($ruleIds !== []) {
                foreach (Capsule::table('op_rh_v2_m06_responsibility_rule_positions')->whereIn('id_rule', $ruleIds)->orderBy('id_puesto')->get(['id_rule', 'id_puesto']) as $r) {
                    $posByRule[(int) $r->id_rule][] = (int) $r->id_puesto;
                }
                foreach (Capsule::table('op_rh_v2_m06_responsibility_rule_users')->whereIn('id_rule', $ruleIds)->orderBy('id_usuario')->get(['id_rule', 'id_usuario']) as $r) {
                    $usrByRule[(int) $r->id_rule][] = (int) $r->id_usuario;
                }
            }

            $rulesByVersion = [];
            foreach ($rules as $rule) {
                $rid = (int) $rule->id;
                $vid = (int) $rule->id_version;
                $mode = (string) $rule->modalidad;
                $pids = $posByRule[$rid] ?? [];
                $uids = $usrByRule[$rid] ?? [];
                $valid = match ($mode) {
                    'POSITION' => $pids !== [] && $uids === [],
                    'USER' => $uids !== [] && $pids === [],
                    'POSITION_AND_USER' => $pids !== [] && $uids !== [],
                    default => false,
                };
                $rulesByVersion[$vid][] = [
                    'action' => (string) $rule->accion,
                    'incidence_type' => (string) $rule->tipo_incidencia,
                    'mode' => $mode,
                    'position_ids' => $pids,
                    'user_ids' => $uids,
                    'valid' => $valid,
                ];
            }

            $details = [];
            foreach ($versions as $v) {
                $vid = (int) $v->id;
                $details[$vid] = [
                    'version_id' => $vid,
                    'version' => (int) $v->version_numero,
                    'reason' => trim((string) ($v->motivo ?? '')),
                    'published_at_utc' => $v->publicado_at_utc !== null ? (string) $v->publicado_at_utc : null,
                    'published_by_user_id' => $v->publicado_por_usuario_id !== null ? (int) $v->publicado_por_usuario_id : null,
                    'rules' => $rulesByVersion[$vid] ?? [],
                ];
            }
            return $details;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Resolve display names for any historical/inactive positions or actors referenced in versions.
     *
     * @param array<int,array<string,mixed>> $versionDetails
     * @param array<string,mixed> $effectiveRaw
     * @param array<int,string> $activePositionsById
     * @param array<int,array<string,mixed>> $eligibleUsersById
     * @return array{positions:array<int,string>,users:array<int,array{id:int,name:string,position_name:string}>}
     */
    private function resolveAdditionalActorAndSelectionNames(
        array $versionDetails,
        array $effectiveRaw,
        array $activePositionsById,
        array $eligibleUsersById
    ): array {
        $positions = $activePositionsById;
        $users = [];
        foreach ($eligibleUsersById as $uid => $u) {
            $users[$uid] = [
                'id' => $uid,
                'name' => (string) $u['name'],
                'position_name' => (string) ($u['position_name'] ?? ''),
            ];
        }

        $missingPositionIds = [];
        $missingUserIds = [];

        $collectRuleIds = static function (array $rules) use (&$missingPositionIds, &$missingUserIds, $positions, $users): void {
            foreach ($rules as $rule) {
                foreach (($rule['position_ids'] ?? []) as $pid) {
                    $pid = (int) $pid;
                    if ($pid > 0 && !isset($positions[$pid])) {
                        $missingPositionIds[$pid] = true;
                    }
                }
                foreach (($rule['user_ids'] ?? []) as $uid) {
                    $uid = (int) $uid;
                    if ($uid > 0 && !isset($users[$uid])) {
                        $missingUserIds[$uid] = true;
                    }
                }
            }
        };

        if (is_array($effectiveRaw['rules'] ?? null)) {
            $collectRuleIds($effectiveRaw['rules']);
        }
        if (!empty($effectiveRaw['published_by_user_id'])) {
            $uid = (int) $effectiveRaw['published_by_user_id'];
            if (!isset($users[$uid])) {
                $missingUserIds[$uid] = true;
            }
        }
        if (!empty($effectiveRaw['published_by_position_id'])) {
            $pid = (int) $effectiveRaw['published_by_position_id'];
            if (!isset($positions[$pid])) {
                $missingPositionIds[$pid] = true;
            }
        }

        foreach ($versionDetails as $detail) {
            if (!empty($detail['published_by_user_id'])) {
                $uid = (int) $detail['published_by_user_id'];
                if (!isset($users[$uid])) {
                    $missingUserIds[$uid] = true;
                }
            }
            if (is_array($detail['rules'] ?? null)) {
                $collectRuleIds($detail['rules']);
            }
        }

        if ($this->positionsLoader === null && $missingPositionIds !== []) {
            try {
                foreach (RhPuestos::query()->whereIn('id', array_keys($missingPositionIds))->get(['id', 'puesto']) as $row) {
                    $positions[(int) $row->id] = trim((string) ($row->puesto ?? 'Puesto histórico'));
                }
            } catch (Throwable) {
                // Keep fallback labels if DB lookup unavailable.
            }
        }

        if ($this->usersLoader === null && $missingUserIds !== []) {
            try {
                $rows = Capsule::table('tb_usuarios as u')
                    ->leftJoin('op_rh_puestos as p', 'p.id', '=', 'u.id_puesto')
                    ->whereIn('u.id', array_keys($missingUserIds))
                    ->get(['u.id', 'u.nombre', 'p.puesto as puesto_nombre']);
                foreach ($rows as $row) {
                    $users[(int) $row->id] = [
                        'id' => (int) $row->id,
                        'name' => trim((string) ($row->nombre ?? '')),
                        'position_name' => trim((string) ($row->puesto_nombre ?? '')),
                    ];
                }
            } catch (Throwable) {
                // Keep fallback labels.
            }
        }

        return ['positions' => $positions, 'users' => $users];
    }

    /**
     * @param array<string,mixed> $effectiveRaw
     * @param array<string,mixed> $historyRaw
     * @param array<int,array<string,mixed>> $versionDetails
     * @param array<int,string> $positionsLookup
     * @param array<int,array{id:int,name:string,position_name:string}> $usersLookup
     * @return array<string,mixed>
     */
    private function presentEffectiveModel(
        array $effectiveRaw,
        array $historyRaw,
        array $versionDetails,
        DateTimeImmutable $nowUtc,
        DateTimeZone $tz,
        array $positionsLookup,
        array $usersLookup
    ): array {
        $status = (string) ($effectiveRaw['status'] ?? 'DEPENDENCY_UNAVAILABLE');
        $nextScheduled = null;
        if (($historyRaw['status'] ?? '') === 'OK') {
            foreach ($historyRaw['items'] ?? [] as $item) {
                $startRaw = (string) ($item['effective_from_utc'] ?? '');
                if ($startRaw === '') {
                    continue;
                }
                try {
                    $startDt = new DateTimeImmutable($startRaw, new DateTimeZone('UTC'));
                    if ($startDt > $nowUtc) {
                        $nextScheduled = [
                            'version' => (int) ($item['version'] ?? 0),
                            'effective_from_local' => self::formatLocalDateTime($startDt, $tz),
                        ];
                        break;
                    }
                } catch (Throwable) {
                    continue;
                }
            }
        }

        if ($status === 'EFFECTIVE') {
            $versionId = (int) ($effectiveRaw['version_id'] ?? 0);
            $detail = $versionDetails[$versionId] ?? null;
            $fromDt = self::safeParseUtc((string) ($effectiveRaw['effective_from_utc'] ?? ''));
            $untilDt = self::safeParseUtc($effectiveRaw['effective_until_utc'] ?? null);
            $actorId = (int) ($effectiveRaw['published_by_user_id'] ?? 0);
            $actorPosId = (int) ($effectiveRaw['published_by_position_id'] ?? 0);
            $actorName = trim((string) ($usersLookup[$actorId]['name'] ?? '')) ?: 'Responsable no identificado';
            $actorPosName = $positionsLookup[$actorPosId] ?? ($usersLookup[$actorId]['position_name'] ?? '');

            $rules = is_array($effectiveRaw['rules'] ?? null) ? $effectiveRaw['rules'] : [];
            $invalidSpecificCount = 0;
            foreach ($rules as $rule) {
                if (($rule['incidence_type'] ?? '*') !== '*' && empty($rule['valid'])) {
                    $invalidSpecificCount++;
                }
            }

            return [
                'state' => 'effective',
                'badge_label' => 'Configuración vigente',
                'badge_variant' => $invalidSpecificCount > 0 ? 'warning' : 'success',
                'summary_title' => 'Configuración activa por localidad',
                'summary_message' => $invalidSpecificCount > 0
                    ? 'Existe una configuración vigente, pero contiene reglas específicas con configuración incompleta que no heredan la regla general.'
                    : 'Las acciones de incidencias en esta localidad se rigen por la versión publicada vigente.',
                'version' => (int) ($effectiveRaw['version'] ?? 0),
                'version_id' => $versionId,
                'effective_from_local' => $fromDt !== null ? self::formatLocalDateTime($fromDt, $tz) : '—',
                'effective_until_local' => $untilDt !== null ? self::formatLocalDateTime($untilDt, $tz) : 'Sin fecha de término',
                'published_by_name' => $actorName,
                'published_by_position' => $actorPosName,
                'reason' => is_array($detail) ? (string) ($detail['reason'] ?? '') : '',
                'rules' => $rules,
                'invalid_specific_count' => $invalidSpecificCount,
                'next_scheduled' => $nextScheduled,
            ];
        }

        if ($status === 'NOT_MIGRATED') {
            return [
                'state' => 'legacy_model',
                'badge_label' => 'Configuración general',
                'badge_variant' => 'info',
                'summary_title' => 'Sin configuración personalizada publicada',
                'summary_message' => 'Esta localidad aún utiliza la configuración general. No se han definido responsables propios para cada acción.',
                'version' => 0,
                'version_id' => null,
                'effective_from_local' => 'No aplica',
                'effective_until_local' => '—',
                'published_by_name' => '',
                'published_by_position' => '',
                'reason' => '',
                'rules' => [],
                'invalid_specific_count' => 0,
                'next_scheduled' => $nextScheduled,
            ];
        }

        if ($status === 'FUTURE_ONLY') {
            $nextFrom = self::safeParseUtc($effectiveRaw['next_effective_from_utc'] ?? null);
            $nextVer = (int) ($effectiveRaw['next_version'] ?? 1);
            return [
                'state' => 'future_only',
                'badge_label' => 'Vigencia programada',
                'badge_variant' => 'primary',
                'summary_title' => 'Configuración programada pendiente de entrar en vigor',
                'summary_message' => "La versión {$nextVer} está programada para entrar en vigor el "
                    . ($nextFrom !== null ? self::formatLocalDateTime($nextFrom, $tz) : 'próximamente')
                    . '. Hasta esa fecha, la localidad conserva la configuración general.',
                'version' => 0,
                'version_id' => null,
                'effective_from_local' => $nextFrom !== null ? 'Inicia el ' . self::formatLocalDateTime($nextFrom, $tz) : 'Programada',
                'effective_until_local' => '—',
                'published_by_name' => '',
                'published_by_position' => '',
                'reason' => '',
                'rules' => [],
                'invalid_specific_count' => 0,
                'next_scheduled' => [
                    'version' => $nextVer,
                    'effective_from_local' => $nextFrom !== null ? self::formatLocalDateTime($nextFrom, $tz) : '—',
                ],
            ];
        }

        if ($status === 'EXPIRED') {
            $untilDt = self::safeParseUtc($effectiveRaw['effective_until_utc'] ?? null);
            $ver = (int) ($effectiveRaw['version'] ?? 0);
            return [
                'state' => 'expired',
                'badge_label' => 'Configuración vencida',
                'badge_variant' => 'danger',
                'summary_title' => 'La configuración anterior venció',
                'summary_message' => "La versión {$ver} concluyó su vigencia el "
                    . ($untilDt !== null ? self::formatLocalDateTime($untilDt, $tz) : 'la fecha programada')
                    . '. La configuración general no se aplicará automáticamente; publica una nueva versión para designar responsables vigentes.',
                'version' => $ver,
                'version_id' => isset($effectiveRaw['version_id']) ? (int) $effectiveRaw['version_id'] : null,
                'effective_from_local' => '—',
                'effective_until_local' => $untilDt !== null ? 'Venció el ' . self::formatLocalDateTime($untilDt, $tz) : 'Vencida',
                'published_by_name' => '',
                'published_by_position' => '',
                'reason' => '',
                'rules' => [],
                'invalid_specific_count' => 0,
                'next_scheduled' => $nextScheduled,
            ];
        }

        if ($status === 'INVALID_CONFIGURATION') {
            $ver = (int) ($effectiveRaw['version'] ?? 0);
            return [
                'state' => 'invalid_configuration',
                'badge_label' => 'Configuración inválida',
                'badge_variant' => 'danger',
                'summary_title' => 'La configuración publicada requiere atención',
                'summary_message' => ($ver > 0 ? "La versión {$ver} " : 'La configuración actual ')
                    . 'no cuenta con un conjunto completo e íntegro de reglas vigentes. Por seguridad no se habilita un respaldo automático; publica una nueva versión completa.',
                'version' => $ver,
                'version_id' => null,
                'effective_from_local' => '—',
                'effective_until_local' => '—',
                'published_by_name' => '',
                'published_by_position' => '',
                'reason' => '',
                'rules' => [],
                'invalid_specific_count' => 0,
                'next_scheduled' => $nextScheduled,
            ];
        }

        return [
            'state' => 'load_error',
            'badge_label' => 'No disponible',
            'badge_variant' => 'warning',
            'summary_title' => 'No fue posible consultar las responsabilidades',
            'summary_message' => 'La fuente institucional de responsabilidades administrativas no está disponible en este momento. No se muestran valores supuestos.',
            'version' => 0,
            'version_id' => null,
            'effective_from_local' => 'No disponible',
            'effective_until_local' => '—',
            'published_by_name' => '',
            'published_by_position' => '',
            'reason' => '',
            'rules' => [],
            'invalid_specific_count' => 0,
            'next_scheduled' => null,
        ];
    }

    /**
     * Present the 5 administrative actions cleanly for the main summary table.
     *
     * @param array<string,mixed> $model
     * @param array<int,string> $positionsLookup
     * @param array<int,array{id:int,name:string,position_name:string}> $usersLookup
     * @return list<array<string,mixed>>
     */
    private function presentActionRows(array $model, array $positionsLookup, array $usersLookup): array
    {
        $byAction = [];
        foreach (($model['rules'] ?? []) as $rule) {
            $act = (string) ($rule['action'] ?? '');
            $type = (string) ($rule['incidence_type'] ?? '*');
            if ($type === '*') {
                $byAction[$act]['general'] = $this->presentSingleRule($rule, $positionsLookup, $usersLookup);
            } else {
                $byAction[$act]['specific'][] = $this->presentSingleRule($rule, $positionsLookup, $usersLookup);
            }
        }

        $rows = [];
        foreach (self::ACTION_CATALOG as $actionKey => $meta) {
            $general = $byAction[$actionKey]['general'] ?? null;
            $specific = $byAction[$actionKey]['specific'] ?? [];
            $rows[] = [
                'action' => $actionKey,
                'label' => $meta['label'],
                'description' => $meta['description'],
                'order' => $meta['order'],
                'configured' => $general !== null,
                'general' => $general,
                'specific_rules' => $specific,
                'has_invalid_specific' => array_reduce(
                    $specific,
                    static fn(bool $carry, array $r): bool => $carry || empty($r['valid']),
                    false
                ),
            ];
        }
        return $rows;
    }

    /**
     * Build clean editable draft seed rules from the effective (or latest) version so administrators can edit smoothly.
     *
     * @param array<string,mixed> $model
     * @param array<int,array<string,mixed>> $versionDetails
     * @return list<array<string,mixed>>
     */
    private function buildDraftSeedRules(array $model, array $versionDetails): array
    {
        $sourceRules = [];
        if (($model['state'] ?? '') === 'effective' && is_array($model['rules'] ?? null)) {
            $sourceRules = $model['rules'];
        } elseif ($versionDetails !== []) {
            $latest = null;
            foreach ($versionDetails as $detail) {
                if ($latest === null || (int) ($detail['version'] ?? 0) > (int) ($latest['version'] ?? 0)) {
                    $latest = $detail;
                }
            }
            if (is_array($latest['rules'] ?? null)) {
                $sourceRules = $latest['rules'];
            }
        }

        $seed = [];
        foreach ($sourceRules as $rule) {
            $seed[] = [
                'action' => (string) ($rule['action'] ?? ''),
                'incidence_type' => (string) ($rule['incidence_type'] ?? '*'),
                'mode' => (string) ($rule['mode'] ?? 'POSITION'),
                'position_ids' => array_values(array_map('intval', $rule['position_ids'] ?? [])),
                'user_ids' => array_values(array_map('intval', $rule['user_ids'] ?? [])),
            ];
        }
        return $seed;
    }

    /**
     * @param array<string,mixed> $rule
     * @param array<int,string> $positionsLookup
     * @param array<int,array{id:int,name:string,position_name:string}> $usersLookup
     * @return array<string,mixed>
     */
    private function presentSingleRule(array $rule, array $positionsLookup, array $usersLookup): array
    {
        $action = (string) ($rule['action'] ?? '');
        $type = (string) ($rule['incidence_type'] ?? '*');
        $mode = (string) ($rule['mode'] ?? '');
        $positionIds = array_values(array_map('intval', $rule['position_ids'] ?? []));
        $userIds = array_values(array_map('intval', $rule['user_ids'] ?? []));

        $positions = [];
        foreach ($positionIds as $pid) {
            $positions[] = [
                'id' => $pid,
                'name' => $positionsLookup[$pid] ?? 'Puesto sin registro activo',
            ];
        }

        $users = [];
        foreach ($userIds as $uid) {
            $u = $usersLookup[$uid] ?? null;
            $users[] = [
                'id' => $uid,
                'name' => $u['name'] ?? 'Persona sin registro activo',
                'position_name' => $u['position_name'] ?? '',
            ];
        }

        $totalSubjects = $mode === 'POSITION' ? count($positions) : ($mode === 'USER' ? count($users) : count($users));
        $hasSubstitutes = ($mode === 'POSITION' && count($positions) > 1)
            || ($mode === 'USER' && count($users) > 1)
            || ($mode === 'POSITION_AND_USER' && (count($users) > 1 || count($positions) > 1));

        $valid = array_key_exists('valid', $rule) ? (bool) $rule['valid'] : match ($mode) {
            'POSITION' => $positionIds !== [] && $userIds === [],
            'USER' => $userIds !== [] && $positionIds === [],
            'POSITION_AND_USER' => $positionIds !== [] && $userIds !== [],
            default => false,
        };

        return [
            'action' => $action,
            'action_label' => self::ACTION_CATALOG[$action]['label'] ?? $action,
            'incidence_type' => $type,
            'incidence_type_label' => self::INCIDENCE_TYPE_LABELS[$type] ?? $type,
            'is_specific' => $type !== '*',
            'mode' => $mode,
            'mode_label' => self::MODE_CATALOG[$mode]['label'] ?? 'No definido',
            'position_ids' => $positionIds,
            'user_ids' => $userIds,
            'positions' => $positions,
            'users' => $users,
            'valid' => $valid,
            'has_substitutes' => $hasSubstitutes,
            'substitute_note' => $hasSubstitutes
                ? 'Incluye más de un responsable para mantener la continuidad de la operación.'
                : null,
            'subject_count' => $totalSubjects,
        ];
    }

    /**
     * Present read-only version history with human-readable change summaries and zero technical hashes.
     *
     * @param array<string,mixed> $historyRaw
     * @param array<int,array<string,mixed>> $versionDetails
     * @param array<int,string> $positionsLookup
     * @param array<int,array{id:int,name:string,position_name:string}> $usersLookup
     * @return array<string,mixed>
     */
    private function presentHistory(
        array $historyRaw,
        array $versionDetails,
        DateTimeImmutable $nowUtc,
        DateTimeZone $tz,
        array $positionsLookup,
        array $usersLookup
    ): array {
        $status = (string) ($historyRaw['status'] ?? 'DEPENDENCY_UNAVAILABLE');
        if ($status === 'NOT_MIGRATED') {
            return [
                'status' => 'empty',
                'message' => 'Aún no existen versiones publicadas para esta localidad.',
                'items' => [],
            ];
        }
        if ($status !== 'OK') {
            return [
                'status' => 'unavailable',
                'message' => 'No fue posible consultar el historial de versiones en este momento.',
                'items' => [],
            ];
        }

        $rawItems = is_array($historyRaw['items'] ?? null) ? $historyRaw['items'] : [];

        $presented = [];
        $prevRules = [];
        foreach ($rawItems as $item) {
            $vid = (int) ($item['version_id'] ?? 0);
            $ver = (int) ($item['version'] ?? 0);
            $detail = $versionDetails[$vid] ?? [];
            $rules = is_array($detail['rules'] ?? null) ? $detail['rules'] : [];

            $fromDt = self::safeParseUtc($item['effective_from_utc'] ?? null);
            $untilDt = self::safeParseUtc($item['effective_until_utc'] ?? null);
            $pubDt = self::safeParseUtc($detail['published_at_utc'] ?? null);

            $rawStatus = (string) ($item['status'] ?? '');
            $isFuture = $fromDt !== null && $fromDt > $nowUtc;
            [$statusLabel, $statusVariant] = match (true) {
                $isFuture => ['Programada', 'primary'],
                $rawStatus === 'LATEST' => ['Vigente', 'success'],
                $rawStatus === 'SCHEDULED_EXPIRY' => ['Vigente con término programado', 'info'],
                $rawStatus === 'SUPERSEDED' => ['Reemplazada', 'secondary'],
                $rawStatus === 'EXPIRED' => ['Vencida', 'danger'],
                default => ['Registrada', 'secondary'],
            };

            $actorId = (int) ($item['published_by_user_id'] ?? $detail['published_by_user_id'] ?? 0);
            $actorPosId = (int) ($item['published_by_position_id'] ?? 0);
            $actorName = trim((string) ($usersLookup[$actorId]['name'] ?? '')) ?: 'Responsable no identificado';
            $actorPos = $positionsLookup[$actorPosId] ?? ($usersLookup[$actorId]['position_name'] ?? '');

            $diff = $this->computeRulesDiff($prevRules, $rules, $positionsLookup, $usersLookup);
            $summaryText = $ver === 1
                ? 'Configuración inicial de las cinco acciones administrativas' . ($diff['specific_count'] > 0
                    ? ' y ' . $diff['specific_count'] . ($diff['specific_count'] === 1 ? ' regla específica.' : ' reglas específicas.')
                    : '.')
                : $diff['summary_line'];

            $presented[] = [
                'version' => $ver,
                'published_at_local' => $pubDt !== null ? self::formatLocalDateTime($pubDt, $tz) : ($fromDt !== null ? self::formatLocalDateTime($fromDt, $tz) : '—'),
                'effective_from_local' => $fromDt !== null ? self::formatLocalDateTime($fromDt, $tz) : '—',
                'effective_until_local' => $untilDt !== null ? self::formatLocalDateTime($untilDt, $tz) : 'Sin vencimiento',
                'status_label' => $statusLabel,
                'status_variant' => $statusVariant,
                'actor_name' => $actorName,
                'actor_position' => $actorPos,
                'reason' => (string) ($detail['reason'] ?? ''),
                'change_summary' => $summaryText,
                'rules' => array_map(
                    fn(array $r): array => $this->presentSingleRule($r, $positionsLookup, $usersLookup),
                    $rules
                ),
            ];
            $prevRules = $rules;
        }

        // Most recent version first for executive inspection.
        $presented = array_reverse($presented);

        return [
            'status' => $presented === [] ? 'empty' : 'ready',
            'message' => $presented === [] ? 'Aún no existen versiones publicadas para esta localidad.' : '',
            'items' => $presented,
        ];
    }

    /**
     * Read current incidence authorization policies (read-only) without duplicating tables or editing controls.
     *
     * @return array<string,mixed>
     */
    private function presentAuthorizationPolicies(int $workplaceId, DateTimeZone $tz): array
    {
        if ($this->policyReader === null) {
            try {
                $policyAccess = ChecadorAccessService::authorizeAttendancePolicy($workplaceId, 'leer');
                if (empty($policyAccess['allowed'])) {
                    return [
                        'status' => 'permission_denied',
                        'version_label' => 'Sin permiso',
                        'effective_from' => '—',
                        'message' => 'Tu perfil no cuenta con permiso de consulta para las políticas de autorización de incidencias en esta localidad.',
                        'items' => [],
                    ];
                }
            } catch (Throwable) {
                return [
                    'status' => 'unavailable',
                    'version_label' => 'No disponible',
                    'effective_from' => '—',
                    'message' => 'No fue posible verificar el acceso a las políticas de autorización de incidencias.',
                    'items' => [],
                ];
            }
        }

        try {
            $read = $this->policyReader !== null
                ? ($this->policyReader)($workplaceId)
                : (new ChecadorAttendancePolicyStoreService($this->clock))->readCurrent($workplaceId);
        } catch (Throwable) {
            $read = ['ok' => false];
        }

        $data = is_array($read['data'] ?? null) ? $read['data'] : null;
        $dataStatus = is_array($data) && array_key_exists('status', $data) ? (string) $data['status'] : null;

        if (empty($read['ok']) || $data === null || ($dataStatus !== null && !in_array($dataStatus, ['VERSIONED', 'LEGACY_UNVERSIONED'], true))) {
            return [
                'status' => 'unavailable',
                'version_label' => 'No disponible',
                'effective_from' => '—',
                'message' => 'No fue posible consultar las políticas vigentes de autorización de incidencias en este momento.',
                'items' => [],
            ];
        }

        $policy = is_array($data['policy'] ?? null) ? $data['policy'] : null;
        $rules = is_array($policy['incidence_authorization_rules'] ?? null) ? $policy['incidence_authorization_rules'] : null;

        if ($policy === null || $rules === null) {
            return [
                'status' => 'not_configured',
                'version_label' => 'Sin política vigente',
                'effective_from' => '—',
                'message' => $policy === null
                    ? 'Esta localidad aún no tiene políticas de autorización de incidencias configuradas.'
                    : 'La versión vigente de reglas de asistencia aún no define reglas de autorización por tipo de incidencia.',
                'items' => array_map(static fn(string $typeKey): array => [
                    'incidence_type' => $typeKey,
                    'label' => self::INCIDENCE_TYPE_LABELS[$typeKey] ?? $typeKey,
                    'requires_authorization' => null,
                    'authorization_label' => 'Sin configurar',
                    'separation_label' => 'Pendiente de definir política',
                ], ChecadorStationIncidenceResponsibilitySqlService::ACTIVE_TYPES),
            ];
        }

        $items = [];
        foreach (ChecadorStationIncidenceResponsibilitySqlService::ACTIVE_TYPES as $typeKey) {
            $requires = array_key_exists($typeKey, $rules) ? (bool) $rules[$typeKey] : null;
            $items[] = [
                'incidence_type' => $typeKey,
                'label' => self::INCIDENCE_TYPE_LABELS[$typeKey] ?? $typeKey,
                'requires_authorization' => $requires,
                'authorization_label' => $requires === null ? 'Sin configurar' : ($requires ? 'Requiere autorización' : 'Aplicación directa'),
                'separation_label' => $requires === null
                    ? 'Sin configurar'
                    : ($requires ? 'Obligatoria (quien crea no puede autorizar)' : 'No aplica en aplicación directa'),
            ];
        }

        $versionNumber = (int) ($policy['policy_version'] ?? 0);
        return [
            'status' => 'ready',
            'version_label' => $versionNumber > 0 ? "Versión {$versionNumber}" : 'Vigente',
            'effective_from' => (string) ($policy['effective_from_local_date'] ?? '—'),
            'message' => 'Consulta informativa de las reglas vigentes sobre qué tipos de incidencia requieren autorización y separación de responsabilidades. Su edición se mantiene en Configuración de asistencia.',
            'items' => $items,
        ];
    }

    /**
     * Validate and normalize draft rules submitted by the UI without relaxing any backend rule.
     *
     * @param array<int,mixed> $rawRules
     * @return array{rules:list<array{action:string,incidence_type:string,mode:string,position_ids:list<int>,user_ids:list<int>}>,errors:list<string>}
     */
    private function parseAndValidateDraftRules(array $rawRules): array
    {
        $errors = [];
        $normalized = [];
        $seen = [];

        foreach ($rawRules as $raw) {
            if (!is_array($raw)) {
                $errors[] = 'Una de las reglas enviadas no tiene una estructura válida.';
                continue;
            }
            $action = strtoupper(trim((string) ($raw['action'] ?? '')));
            $type = strtoupper(trim((string) ($raw['incidence_type'] ?? '*')));
            if ($type === '') {
                $type = '*';
            }
            $mode = strtoupper(trim((string) ($raw['mode'] ?? '')));

            if (!isset(self::ACTION_CATALOG[$action])) {
                $errors[] = 'Se recibió una acción administrativa no reconocida.';
                continue;
            }
            if ($type === 'OFFICIAL_MISSION') {
                $errors[] = 'El tipo de incidencia «Comisión oficial» fue retirado y no puede configurarse en nuevas reglas.';
                continue;
            }
            if ($type !== '*' && !in_array($type, ChecadorStationIncidenceResponsibilitySqlService::ACTIVE_TYPES, true)) {
                $errors[] = 'Se recibió un tipo de incidencia no reconocido.';
                continue;
            }
            if (!isset(self::MODE_CATALOG[$mode])) {
                $actionLabel = self::ACTION_CATALOG[$action]['label'];
                $errors[] = "Selecciona un modo de asignación válido para «{$actionLabel}».";
                continue;
            }

            $key = $action . ':' . $type;
            if (isset($seen[$key])) {
                $actionLabel = self::ACTION_CATALOG[$action]['label'];
                $typeLabel = self::INCIDENCE_TYPE_LABELS[$type] ?? $type;
                $errors[] = "Existe una regla duplicada para «{$actionLabel}» ({$typeLabel}).";
                continue;
            }
            $seen[$key] = true;

            $positionIds = self::sanitizePositiveIds($raw['position_ids'] ?? []);
            $userIds = self::sanitizePositiveIds($raw['user_ids'] ?? []);

            // Clean irrelevant selection lists according to mode so UI submissions stay exact.
            if ($mode === 'POSITION') {
                $userIds = [];
            } elseif ($mode === 'USER') {
                $positionIds = [];
            }

            $actionLabel = self::ACTION_CATALOG[$action]['label'];
            $scopeLabel = $type === '*' ? 'regla general' : (self::INCIDENCE_TYPE_LABELS[$type] ?? $type);
            if ($mode === 'POSITION' && $positionIds === []) {
                $errors[] = "En «{$actionLabel}» ({$scopeLabel}) selecciona al menos un puesto.";
                continue;
            }
            if ($mode === 'USER' && $userIds === []) {
                $errors[] = "En «{$actionLabel}» ({$scopeLabel}) selecciona al menos una persona.";
                continue;
            }
            if ($mode === 'POSITION_AND_USER' && ($positionIds === [] || $userIds === [])) {
                $errors[] = "En «{$actionLabel}» ({$scopeLabel}) debes seleccionar al menos un puesto y al menos una persona.";
                continue;
            }

            $normalized[] = [
                'action' => $action,
                'incidence_type' => $type,
                'mode' => $mode,
                'position_ids' => $positionIds,
                'user_ids' => $userIds,
            ];
        }

        foreach (ChecadorStationIncidenceResponsibilitySqlService::ACTIONS as $requiredAction) {
            if (!isset($seen[$requiredAction . ':*'])) {
                $label = self::ACTION_CATALOG[$requiredAction]['label'] ?? $requiredAction;
                $errors[] = "Falta configurar la regla general de «{$label}».";
            }
        }

        usort(
            $normalized,
            static fn(array $a, array $b): int => [
                self::ACTION_CATALOG[$a['action']]['order'] ?? 99,
                $a['incidence_type'] === '*' ? '' : $a['incidence_type'],
            ] <=> [
                self::ACTION_CATALOG[$b['action']]['order'] ?? 99,
                $b['incidence_type'] === '*' ? '' : $b['incidence_type'],
            ]
        );

        return ['rules' => $normalized, 'errors' => $errors];
    }

    /**
     * Compute a clear human-readable diff between two rule sets.
     *
     * @param list<array<string,mixed>> $previousRules
     * @param list<array<string,mixed>> $nextRules
     * @param array<int,string> $positionsLookup
     * @param array<int,array{id:int,name:string,position_name:string}> $usersLookup
     * @return array<string,mixed>
     */
    private function computeRulesDiff(
        array $previousRules,
        array $nextRules,
        array $positionsLookup,
        array $usersLookup
    ): array {
        $prevMap = [];
        foreach ($previousRules as $r) {
            $prevMap[($r['action'] ?? '') . ':' . ($r['incidence_type'] ?? '*')] = $r;
        }
        $nextMap = [];
        foreach ($nextRules as $r) {
            $nextMap[($r['action'] ?? '') . ':' . ($r['incidence_type'] ?? '*')] = $r;
        }

        $changes = [];
        $added = 0;
        $modified = 0;
        $removed = 0;
        $specificCount = 0;

        foreach ($nextMap as $key => $nextRule) {
            if (($nextRule['incidence_type'] ?? '*') !== '*') {
                $specificCount++;
            }
            $actionLabel = self::ACTION_CATALOG[$nextRule['action']]['label'] ?? $nextRule['action'];
            $typeLabel = self::INCIDENCE_TYPE_LABELS[$nextRule['incidence_type']] ?? $nextRule['incidence_type'];
            $nextDesc = $this->describeRuleCompact($nextRule, $positionsLookup, $usersLookup);

            if (!isset($prevMap[$key])) {
                $added++;
                $changes[] = [
                    'kind' => 'added',
                    'kind_label' => 'Nueva',
                    'action_label' => $actionLabel,
                    'scope_label' => $typeLabel,
                    'before' => 'Sin regla previa',
                    'after' => $nextDesc,
                ];
                continue;
            }

            $prevRule = $prevMap[$key];
            if (($prevRule['mode'] ?? '') !== ($nextRule['mode'] ?? '')
                || self::sanitizePositiveIds($prevRule['position_ids'] ?? []) !== self::sanitizePositiveIds($nextRule['position_ids'] ?? [])
                || self::sanitizePositiveIds($prevRule['user_ids'] ?? []) !== self::sanitizePositiveIds($nextRule['user_ids'] ?? [])) {
                $modified++;
                $changes[] = [
                    'kind' => 'modified',
                    'kind_label' => 'Actualizada',
                    'action_label' => $actionLabel,
                    'scope_label' => $typeLabel,
                    'before' => $this->describeRuleCompact($prevRule, $positionsLookup, $usersLookup),
                    'after' => $nextDesc,
                ];
            }
        }

        foreach ($prevMap as $key => $prevRule) {
            if (!isset($nextMap[$key])) {
                $removed++;
                $actionLabel = self::ACTION_CATALOG[$prevRule['action']]['label'] ?? $prevRule['action'];
                $typeLabel = self::INCIDENCE_TYPE_LABELS[$prevRule['incidence_type']] ?? $prevRule['incidence_type'];
                $changes[] = [
                    'kind' => 'removed',
                    'kind_label' => 'Eliminada',
                    'action_label' => $actionLabel,
                    'scope_label' => $typeLabel,
                    'before' => $this->describeRuleCompact($prevRule, $positionsLookup, $usersLookup),
                    'after' => 'Aplica la regla general',
                ];
            }
        }

        $parts = [];
        if ($added > 0) {
            $parts[] = "{$added} regla(s) nueva(s)";
        }
        if ($modified > 0) {
            $parts[] = "{$modified} modificada(s)";
        }
        if ($removed > 0) {
            $parts[] = "{$removed} eliminada(s)";
        }

        return [
            'added' => $added,
            'modified' => $modified,
            'removed' => $removed,
            'specific_count' => $specificCount,
            'has_changes' => $changes !== [],
            'summary_line' => $parts === [] ? 'Sin cambios respecto a la versión anterior.' : implode(', ', $parts) . '.',
            'items' => $changes,
        ];
    }

    /**
     * @param array<string,mixed> $rule
     * @param array<int,string> $positionsLookup
     * @param array<int,array{id:int,name:string,position_name:string}> $usersLookup
     */
    private function describeRuleCompact(array $rule, array $positionsLookup, array $usersLookup): string
    {
        $mode = (string) ($rule['mode'] ?? '');
        $modeLabel = self::MODE_CATALOG[$mode]['short_label'] ?? 'Sin modo';
        $posNames = array_map(
            static fn($id): string => $positionsLookup[(int) $id] ?? 'Puesto',
            $rule['position_ids'] ?? []
        );
        $userNames = array_map(
            static fn($id): string => $usersLookup[(int) $id]['name'] ?? 'Persona',
            $rule['user_ids'] ?? []
        );

        return match ($mode) {
            'POSITION' => $modeLabel . ': ' . ($posNames !== [] ? implode(', ', $posNames) : '—'),
            'USER' => $modeLabel . ': ' . ($userNames !== [] ? implode(', ', $userNames) : '—'),
            'POSITION_AND_USER' => $modeLabel . ': Puestos (' . implode(', ', $posNames) . ') y Personas (' . implode(', ', $userNames) . ')',
            default => $modeLabel,
        };
    }

    /** @return list<int> */
    private static function sanitizePositiveIds(mixed $values): array
    {
        if (!is_array($values)) {
            return [];
        }
        $ids = [];
        foreach ($values as $value) {
            $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($parsed !== false) {
                $ids[(int) $parsed] = true;
            }
        }
        $result = array_map('intval', array_keys($ids));
        sort($result, SORT_NUMERIC);
        return $result;
    }

    private function parseLocalDateTimeToUtc(string $value, DateTimeZone $tz): ?DateTimeImmutable
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }
        // Accept HTML datetime-local (Y-m-d\TH:i or Y-m-d\TH:i:s) or space-separated local timestamp.
        $formats = ['Y-m-d\TH:i', 'Y-m-d\TH:i:s', 'Y-m-d H:i', 'Y-m-d H:i:s'];
        foreach ($formats as $format) {
            $parsed = DateTimeImmutable::createFromFormat('!' . $format, $trimmed, $tz);
            $errors = DateTimeImmutable::getLastErrors();
            if ($parsed !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $parsed->setTimezone(new DateTimeZone('UTC'));
            }
        }
        return null;
    }

    private static function safeParseUtc(?string $value): ?DateTimeImmutable
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        try {
            return new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }
    }

    private static function formatLocalDateTime(DateTimeImmutable $utc, DateTimeZone $tz): string
    {
        return $utc->setTimezone($tz)->format('d/m/Y · H:i');
    }
}
