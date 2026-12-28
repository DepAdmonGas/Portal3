<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Controllers\ChecadorRemoteAttendanceController;

$root = dirname(__DIR__);
$controllerSource = file_get_contents($root . '/app/Controllers/ChecadorRemoteAttendanceController.php') ?: '';
$serviceSource = file_get_contents($root . '/app/Services/ChecadorRemoteAttendanceService.php') ?: '';
$identitySource = file_get_contents($root . '/app/Services/ChecadorPortalWorkerIdentityService.php') ?: '';
$viewSource = file_get_contents($root . '/app/Views/departamento-operativo/2-recursos-humanos/checador/remote-attendance.php') ?: '';
$scriptSource = file_get_contents($root . '/public/assets/js/departamento-operativo/2-recursos-humanos/checador.remote-attendance.init.js') ?: '';

$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $name) use (&$passes, &$fails): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $name . "\n";
    $condition ? $passes++ : $fails++;
};

$parse = new ReflectionMethod(ChecadorRemoteAttendanceController::class, 'workplaceInteger');
$parse->setAccessible(true);
$assert($parse->invoke(null, '0', true) === 0 && $parse->invoke(null, '0', false) === null
    && $parse->invoke(null, 0, false) === null, 'zero is accepted only by explicitly global directory commands');

$globalStart = strpos($serviceSource, 'private function globalDirectory(');
$globalEnd = strpos($serviceSource, 'private function searchWorkersGlobally(', $globalStart ?: 0);
$globalBody = $globalStart === false || $globalEnd === false ? '' : substr($serviceSource, $globalStart, $globalEnd - $globalStart);
$assert(str_contains($globalBody, "table('op_rh_personal')->where('estado', 1)")
    && str_contains($globalBody, '->offset($start)->limit($length)')
    && str_contains($globalBody, 'resolveAssignmentsForWorkersAndInstants(')
    && str_contains($globalBody, '$workerIds, [$instant], $instant')
    && str_contains($globalBody, '$allowedWorkplaces[$localityId]'),
    'global directory pages active RH records and resolves locality through the canonical assignment resolver');
$searchStart = strpos($serviceSource, 'private function searchWorkersGlobally(');
$assignedStart = strpos($serviceSource, 'private function workerCurrentlyAssignedToWorkplace(');
$authorizationStart = strpos($serviceSource, 'private function authorizationEvidenceJson(');
$searchBody = $searchStart === false || $assignedStart === false ? '' : substr($serviceSource, $searchStart, $assignedStart - $searchStart);
$assignedBody = $assignedStart === false || $authorizationStart === false ? '' : substr($serviceSource, $assignedStart, $authorizationStart - $assignedStart);
$resolverInstant = "format('Y-m-d\\\\TH:i:s.u\\\\Z')";
$assert(str_contains($globalBody, '$workerIds, [$instant], $instant')
    && substr_count($searchBody, $resolverInstant) >= 2
    && substr_count($assignedBody, $resolverInstant) >= 2,
    'all global and authorization assignment lookups pass RFC3339 effective and recorded instants to the canonical resolver');
$assert(!str_contains($globalBody, 'currentRoster(')
    && str_contains($serviceSource, "\$decision = (\$this->permissionResolver)(\$actorId, 0)")
    && str_contains($serviceSource, 'hasCompleteConfiguredWorkplaceScope($scope)')
    && !str_contains($serviceSource, "'principal_type' => 'SYSTEMS_DEPARTMENT'"),
    'global directory is not capped by a station roster and requires an effective permission plus complete configured scope');

$assert(str_contains($identitySource, 'ChecadorV2PermissionService::resolveEffectiveGrantAt(')
    && str_contains($identitySource, "if (\$workplaceId === 0 && (!ChecadorAccessService::isActiveSystemsDepartmentMember(\$actorId)")
    && str_contains($identitySource, 'hasCompleteConfiguredWorkplaceScope($scope)')
    && str_contains($identitySource, "'principal_type' => \$decision['principal_type'] ?? null")
    && str_contains($identitySource, "'scope_kind' => \$workplaceId === 0 ? 'ALL_CONFIGURED_CHECADOR_LOCALITIES' : 'LOCALITY'")
    && str_contains($identitySource, "if (\$remoteWorkplaceId !== 0 && (int) \$account->id_gas !== (int) \$worker->id_estacion)"),
    'global manual identity link records full Systems scope without inferring identity from id_gas; station-scoped checks remain');
$assert(str_contains($serviceSource, 'workerCurrentlyAssignedToWorkplace(')
    && str_contains($serviceSource, "['RESOLVED_SINGLE', 'RESOLVED_MULTIPLE']")
    && str_contains($serviceSource, '[$workerId], [$now->format(\'Y-m-d\\\\TH:i:s.u\\\\Z\')], $now->format(\'Y-m-d\\\\TH:i:s.u\\\\Z\')')
    && !str_contains($serviceSource, '$this->currentRosterWorker(')
    && str_contains($serviceSource, "->where('workplace_id', \$workplaceId)->get(['id', 'identity_id', 'valido_desde_utc', 'valido_hasta_utc'])"),
    'authorization uses current active bitemporal assignment rather than the capped display roster; history is locality-bound');
$assert(str_contains($globalBody, 'array_keys($currentAssignments), array_keys($identityAuthRows)')
    && str_contains($globalBody, '$targetCanReceiveAuthorization = $identity === null')
    && str_contains($globalBody, "'can_authorize' => (\$assignmentCurrent || \$bridgeCandidate) && \$canAuthorizeAtWorkplace")
    && str_contains($globalBody, "'remote_authorization_state' => \$remoteState")
    && str_contains($globalBody, "\$configurationState === 'BRIDGE_REQUIRED' => 'UNCONFIGURED'")
    && str_contains($globalBody, "\$assignmentState !== 'RESOLVED_SINGLE' => 'WORKPLACE_REVIEW'"),
    'global directory retains locality-scoped authorization history and distinguishes unconfigured employees from RH records needing review');
$assert(str_contains($identitySource, "if (\$workplaceId === 0) return \$worker;")
    && str_contains($serviceSource, "if (\$workplaceId === 0) return \$this->globalDirectory(")
    && str_contains($serviceSource, "if (\$workplaceId === 0) return \$this->searchWorkersGlobally("),
    'global identity linking is limited to active RH people and cannot itself create a locality authorization');

$assert(str_contains($controllerSource, "workplaceInteger(\$payload['workplace_id'] ?? null, true)")
    && substr_count($controllerSource, "workplaceInteger(\$payload['workplace_id'] ?? null, true)") === 7
    && str_contains($controllerSource, "positiveInteger(\$payload['workplace_id'] ?? null)"),
    'only directory, worker and account search, and the four account identity operations accept global mode; authorization, revoke, and history require a positive locality');
$assert(str_contains($viewSource, 'data-global-directory="<?= $globalDirectory ? \'1\' : \'0\' ?>"')
    && str_contains($scriptSource, 'Localidad no verificable')
    && str_contains($scriptSource, "row.configuration_state === 'REVIEW' ? '<div class=\"small text-danger\">Revisar expediente</div>'")
    && str_contains($viewSource, 'id="remote-link-account"')
    && str_contains($viewSource, 'id="remote-schedule-save"')
    && str_contains($viewSource, 'id="remote-authorize-attendance"')
    && str_contains($viewSource, 'La autorización y el horario se administran aquí.')
    && str_contains($viewSource, 'Telegram verificado'),
    'global UI exposes independent administration actions and distinguishes them from the Telegram capture prerequisite');
$authorizeStart = strpos($scriptSource, "document.getElementById('remote-authorize-attendance')?.addEventListener('click'");
$revokeStart = strpos($scriptSource, "document.getElementById('remote-confirm-revoke')?.addEventListener('click'");
$authorizeBody = $authorizeStart === false || $revokeStart === false ? '' : substr($scriptSource, $authorizeStart, $revokeStart - $authorizeStart);
$assert(str_contains($scriptSource, 'globalDirectory ? 0 : workplaceId')
    && $authorizeBody !== ''
    && str_contains($authorizeBody, 'const location = chooseCurrentLocation(selectedWorker)')
    && str_contains($authorizeBody, 'workplace_id: Number(location.id)')
    && str_contains($authorizeBody, 'if (!location)')
    && !str_contains($authorizeBody, 'globalDirectory ? 0'),
    'linking supports the global Systems directory while authorization remains bound to a verified employee locality');

printf("SUMMARY %d PASS / %d FAIL\n", $passes, $fails);
exit($fails === 0 ? 0 : 1);
