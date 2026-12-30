<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\ChecadorAccessService;
use App\Services\ChecadorDeviceLinkSqlService;
use App\Services\ChecadorPermissionGrantAdminService;
use App\Services\ChecadorShiftTemplateSqlWriteService;
use App\Services\ChecadorV2PermissionService;

$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $label) use (&$passes, &$fails): void {
    if ($condition) {
        echo "PASS {$label}\n";
        $passes++;
        return;
    }
    echo "FAIL {$label}\n";
    $fails++;
};

$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$accessSource = $read('app/Services/ChecadorAccessService.php');
$permissionSource = $read('app/Services/ChecadorV2PermissionService.php');
$grantSource = $read('app/Services/ChecadorPermissionGrantAdminService.php');
$deviceSource = $read('app/Services/ChecadorDeviceLinkSqlService.php');
$templateWriterSource = $read('app/Services/ChecadorShiftTemplateSqlWriteService.php');
$configReadSource = $read('app/Services/ChecadorConfigurationReadService.php');
$configWriteSource = $read('app/Services/ChecadorConfigurationWriteService.php');
$controllerSource = $read('app/Controllers/ChecadorController.php');
$systemsControllerSource = $read('app/Controllers/SistemasController.php');
$systemsHomeViewSource = $read('app/Views/sistemas/index.php');
$generalConfigControllerSource = $read('app/Controllers/ConfiguracionController.php');
$generalConfigViewSource = $read('app/Views/configuracion/configuracion-index.php');
$configViewSource = $read('app/Views/departamento-operativo/2-recursos-humanos/checador/configuration.php');

$permissionReflection = new ReflectionClass(ChecadorV2PermissionService::class);
$grantCatalogConstant = (new ReflectionClass(ChecadorPermissionGrantAdminService::class))->getReflectionConstant('CATALOG');
$grantCatalog = $grantCatalogConstant === false ? [] : $grantCatalogConstant->getValue();
$systemTechnicalKeys = [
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
$allPermissionKeys = $permissionReflection->getConstant('PERMISSIONS');
$temporalKeys = $permissionReflection->getConstant('TEMPORAL_CAPABILITIES');
$assert(is_array($allPermissionKeys) && is_array($temporalKeys)
    && count(array_diff($systemTechnicalKeys, $allPermissionKeys)) === 0
    && count(array_diff($systemTechnicalKeys, $temporalKeys)) === 0,
    'existing technical capabilities are registered, supported and resolved against UTC validity');

$positionSystemCapabilities = [
    ChecadorV2PermissionService::SCHEDULE_READ,
    ChecadorV2PermissionService::SCHEDULE_EDIT,
    ChecadorV2PermissionService::TEMPLATE_ADMIN,
    ChecadorV2PermissionService::ATTENDANCE_POLICY_READ,
    ChecadorV2PermissionService::PERIOD_CONFIGURATION_EDIT,
    ChecadorV2PermissionService::READER_PROFILE_READ,
    ChecadorV2PermissionService::READER_PROFILE_EDIT,
    ChecadorV2PermissionService::DEVICE_READ,
    ChecadorV2PermissionService::DEVICE_LINK,
    ChecadorV2PermissionService::DEVICE_BIOMETRIC_ADMIN,
];
$catalogAllowsPositionSystems = true;
foreach ($positionSystemCapabilities as $key) {
    $definition = $grantCatalog[$key] ?? null;
    if (!is_array($definition) || !in_array(25, $definition['positions'] ?? [], true)
        || !in_array(25, $definition['individual_positions'] ?? [], true)) {
        $catalogAllowsPositionSystems = false;
    }
}
$assert($catalogAllowsPositionSystems
    && !in_array(25, $grantCatalog[ChecadorV2PermissionService::ATTENDANCE_POLICY_EDIT]['positions'] ?? [], true)
    && !in_array(25, $grantCatalog[ChecadorV2PermissionService::POSITION_CATALOG_READ]['positions'] ?? [], true),
    'approved technical capabilities support POSITION 25 while labor policy writes and global position catalog stay separate');
$journeyDefinition = $grantCatalog[ChecadorV2PermissionService::JOURNEY_READ] ?? null;
$assert(is_array($journeyDefinition)
    && in_array(25, $journeyDefinition['individual_positions'] ?? [], true)
    && !in_array(25, $journeyDefinition['positions'] ?? [], true)
    && !in_array(ChecadorV2PermissionService::JOURNEY_READ, $systemTechnicalKeys, true),
    'journey consultation is cataloged for individual future grants while Systems navigation and Journey remain disabled');

$technicalMethodStart = strpos($accessSource, 'public static function authorizeSystemsTechnicalCapability');
$technicalMethodEnd = strpos($accessSource, 'public static function authorizeAdministrativeConsultation', $technicalMethodStart ?: 0);
$technicalMethod = is_int($technicalMethodStart) && is_int($technicalMethodEnd)
    ? substr($accessSource, $technicalMethodStart, $technicalMethodEnd - $technicalMethodStart)
    : '';
$assert(str_contains($technicalMethod, 'SYSTEMS_TECHNICAL_CAPABILITIES')
    && str_contains($technicalMethod, 'authorizeSystemsAdministrativeRead($requestedLocalityId)')
    && str_contains($technicalMethod, 'resolveEffectiveGrantAt(')
    && str_contains($technicalMethod, "in_array(\$grant['principal_type'] ?? null, ['USER', 'POSITION'], true)")
    && str_contains($technicalMethod, 'validity_supported')
    && str_contains($technicalMethod, "trim((string) \$grant['valid_from_utc']) === ''"),
    'each Systems operation requires active Systems entry, a valid individual grant and the selected station scope');

$assert(!in_array(ChecadorV2PermissionService::ATTENDANCE_POLICY_EDIT, $systemTechnicalKeys, true)
    && !in_array(ChecadorV2PermissionService::INCIDENCE_APPROVE, $systemTechnicalKeys, true)
    && !in_array(ChecadorV2PermissionService::INCIDENCE_REJECT, $systemTechnicalKeys, true)
    && !in_array(ChecadorV2PermissionService::INCIDENCE_REVOKE, $systemTechnicalKeys, true)
    && !in_array(ChecadorV2PermissionService::ADMIN_PIN_ISSUE, $systemTechnicalKeys, true)
    && !in_array(ChecadorV2PermissionService::PORTAL_WORKER_IDENTITY_MANAGE, $systemTechnicalKeys, true),
    'technical System entry does not contain labor policy writes, M06 decisions, temporary PIN or identity changes');

$assert(str_contains($accessSource, 'return self::authorizeSystemsTechnicalCapability($requestedLocalityId, $permission)')
    && !str_contains(substr($accessSource, strpos($accessSource, 'public static function authorizeScheduling'), 3300), 'authorizeRemoteAttendance($requestedLocalityId)'),
    'weekly schedule uses its own read or edit capability and explicit Systems station scope, separate from remote attendance');

$assert(str_contains($accessSource, 'ChecadorV2PermissionService::ATTENDANCE_POLICY_READ')
    && !in_array(ChecadorV2PermissionService::ATTENDANCE_POLICY_EDIT, $systemTechnicalKeys, true)
    && !in_array(ChecadorV2PermissionService::INCIDENCE_AUTHORIZATION_EDIT, $systemTechnicalKeys, true),
    'Systems policy consultation remains read-only and does not grant labor-rule or incidence-authorization writes');

$assert(str_contains($accessSource, 'authorizeSystemsTechnicalCapability(')
    && str_contains($accessSource, 'ChecadorV2PermissionService::TEMPLATE_ADMIN')
    && str_contains($templateWriterSource, 'authorizeTemplateAdministration($workplaceId)'),
    'station template writes use the existing template capability and keep the Encargado M04 gate intact');
$assert(str_contains($controllerSource, 'ChecadorAccessService::authorizeTemplateAdministration($workplaceId)')
    && str_contains($controllerSource, "authorizeConfiguration(\$workplaceId, 'leer')")
    && str_contains($grantSource, "ChecadorV2PermissionService::PERIOD_CONFIGURATION_EDIT => [")
    && str_contains($grantSource, "ChecadorV2PermissionService::STATION_TEMPLATE_ADMIN => [\n            'label' => 'Administrar plantillas locales de estación'")
    && str_contains($grantSource, "'positions' => [6],\n            'individual_positions' => [6]"),
    'M04 uses the shared actor-specific template gate, periodicity navigation follows its explicit capability, and position 6 may receive the station-local template capability');
$positionCatalogStart = strpos($accessSource, 'public static function authorizePositionCatalog');
$positionCatalogEnd = strpos($accessSource, 'private static function authorizeM11StationCapability', $positionCatalogStart ?: 0);
$positionCatalogMethod = is_int($positionCatalogStart) && is_int($positionCatalogEnd)
    ? substr($accessSource, $positionCatalogStart, $positionCatalogEnd - $positionCatalogStart)
    : '';
$assert(str_contains($positionCatalogMethod, 'authorizeSystemsTechnicalCapability($requestedLocalityId, $permission)')
    && str_contains($positionCatalogMethod, 'hasCompleteConfiguredWorkplaceScope($fullScope)'),
    'Systems position catalog actions require per-user read/edit grants and complete selector scope for the institution-wide catalog');

$assert(str_contains($deviceSource, 'authorizeAdministrativeDevices($workplaceId)')
    && str_contains($deviceSource, 'ChecadorV2PermissionService::allows((int) $actor->id, $position, $key)')
    && str_contains($deviceSource, "'link' => \$linkAllowed")
    && str_contains($deviceSource, "'biometric' => \$linkAllowed && \$biometricAllowed"),
    'device reads and mutations require DEVICE_READ plus their specific link and device-grant capabilities');

$assert(str_contains($deviceSource, 'neither operation enrolls employee fingerprints')
    && str_contains($grantSource, 'no autoriza escrituras de huellas de personal')
    && !str_contains($deviceSource, 'fingerprint_enroll'),
    'device biometric authorization is not treated as worker fingerprint enrollment');

$assert(str_contains($configWriteSource, 'authorizeReaderProfiles($workplaceId, \'editar\')')
    && str_contains($configReadSource, 'authorizeReaderProfiles($workplaceId, \'leer\')')
    && str_contains($accessSource, 'systems_technical_read_permission_required'),
    'reader profile edits retain read-before-write and operation-specific server authorization');

$assert(str_contains($controllerSource, 'private function buildSystemsModuleNavigation(?int $workplaceId)')
    && str_contains($controllerSource, 'authorizeShiftTemplateCatalogRead($workplaceId)')
    && str_contains($configReadSource, 'authorizeAttendancePolicy($workplaceId')
    && str_contains($configReadSource, 'authorizeAdministrativeDevices($workplaceId)'),
    'Systems navigation opens the configuration shell while its technical panels keep their own permissions');
$assert(str_contains($systemsControllerSource, 'authorizeSystemsAdministrativeRead()')
    && str_contains($systemsHomeViewSource, "if (!empty(\$canAccessChecadorConfiguration))")
    && str_contains($systemsHomeViewSource, '/departamento-operativo/recursos-humanos/checador/configuracion')
    && str_contains($generalConfigControllerSource, 'authorizeSystemsAdministrativeRead()')
    && str_contains($generalConfigViewSource, 'Configuración del Checador'),
    'Sistemas and Configuration expose the existing Checador page only through the canonical Systems read gate');

$assert(str_contains($controllerSource, "'systems_workspace_not_available'")
    && str_contains($controllerSource, "!in_array(\$workspace, ['daily-attendance', 'schedule-week'], true)"),
    'direct dashboard routes for journeys, incidences and temporary access remain closed to Systems');

$assert(str_contains($configViewSource, 'if (!$systemsTechnicalMode || $canReadAdministrativeDevices || $canReadReaderProfiles)')
    && str_contains($configViewSource, 'if (!$systemsTechnicalMode || $canReadAdministrativePin || !empty($temporaryAccessAvailable))')
    && str_contains($configViewSource, 'if (!$systemsTechnicalMode || $scheduleHistoryHref !== null)'),
    'configuration hides unsupported schedule, reader, PIN and credential entry points for Systems');

$assert(str_contains($controllerSource, 'authorizeSystemsAdministrativeRead($workplaceId)')
    && !str_contains($controllerSource, 'systems_technical_capability_required')
    && str_contains($configReadSource, "authorizeReaderProfiles(\$workplaceId, 'leer')")
    && str_contains($configWriteSource, "authorizeReaderProfiles(\$workplaceId, 'editar')")
    && str_contains($controllerSource, 'ChecadorConfigurationWriteService())->updateReaderProfile'),
    'configuration shell reads use institutional Systems access while each technical read/write rechecks its exact capability and locality');

$assert(str_contains($controllerSource, 'authorizeIncidenceAuthorizationRules($workplaceId)')
    && str_contains($accessSource, 'direction_rules_permission_required')
    && str_contains($accessSource, 'lifecyclePositionAllows($positionId, $lifecycleAction)'),
    'Direction retains labor authorization and M06 role constraints');

$assert(str_contains($grantSource, 'private function targetIsInScope')
    && str_contains($grantSource, 'actor_privilege_expansion')
    && str_contains($grantSource, 'private static function capabilityApplies'),
    'the institutional grants panel retains target scope, capability eligibility and anti-self-grant protections');

$assert(str_contains($configWriteSource, "'actor_portal_user_id' => \$actorId")
    && str_contains($configWriteSource, 'function audit('),
    'configuration audit persists the authenticated actor identity');

$assert(str_contains($configReadSource, 'last_communication_not_in_link_read_scope')
    && str_contains($configReadSource, "'completeness' => 'UNKNOWN'"),
    'device readback does not invent telemetry or integrity completeness');

$assert(str_contains($controllerSource, "'capabilityGrantHref' => \$systemsPath")
    && str_contains($controllerSource, "'/configuracion/checador/permisos-capacidades'")
    && str_contains($grantSource, "if (\$principalType === 'USER')"),
    'the permission panel link follows existing Configuración/RH ACL and keeps its anti-self-grant flow');

$assert(str_contains($configViewSource, 'La modificación de reglas laborales y autorizaciones permanece en la responsabilidad de Dirección.')
    && str_contains($grantSource, "'checador-v2-dispositivos.leer'")
    && str_contains($grantSource, 'SYSTEMS_PERMISSION_KEY'),
    'the visible copy separates technical administration from labor policy and broad RH access');

printf("SYSTEMS_TECHNICAL_RESULT: %d PASS / %d FAIL / 0 SKIPPED\n", $passes, $fails);
exit($fails === 0 ? 0 : 1);
