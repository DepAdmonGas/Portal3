<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\ChecadorAttendancePolicyStoreService;

$passed = 0;
$failed = 0;
$assert = static function (bool $condition, string $message) use (&$passed, &$failed): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $message . "\n";
    $condition ? $passed++ : $failed++;
};

$fiveRuleValues = array_fill_keys(ChecadorAttendancePolicyStoreService::ACTIVE_RULE_TYPES, '0');
$normalized = ChecadorAttendancePolicyStoreService::normalizeSubmittedRules($fiveRuleValues);
$assert(($normalized['status'] ?? '') === 'complete'
    && count($normalized['rules'] ?? []) === 5
    && !array_key_exists('OFFICIAL_MISSION', $normalized['rules'] ?? []),
    'the five active incidence authorization rules normalize without converting historical OFFICIAL_MISSION into a new active rule');

$partial = $fiveRuleValues;
unset($partial['VACATION']);
$partialResult = ChecadorAttendancePolicyStoreService::normalizeSubmittedRules($partial);
$assert(($partialResult['status'] ?? '') === 'incomplete'
    && ($partialResult['missing'] ?? []) === ['VACATION']
    && ($partialResult['rules'] ?? null) === null,
    'a missing incidence value is returned as incomplete and no default is generated');

$emptyResult = ChecadorAttendancePolicyStoreService::normalizeSubmittedRules([]);
$assert(($emptyResult['status'] ?? '') === 'incomplete'
    && count($emptyResult['missing'] ?? []) === 5,
    'an empty first-policy submission identifies all five pending incidence values');

$extraRule = $fiveRuleValues;
$extraRule['OFFICIAL_MISSION'] = '0';
$assert((ChecadorAttendancePolicyStoreService::normalizeSubmittedRules($extraRule)['status'] ?? '') === 'invalid',
    'the historical mission category cannot be submitted as an active authorization rule');

$root = dirname(__DIR__);
$service = file_get_contents($root . '/app/Services/ChecadorAttendancePolicyStoreService.php') ?: '';
$controller = file_get_contents($root . '/app/Controllers/ChecadorController.php') ?: '';
$view = file_get_contents($root . '/app/Views/departamento-operativo/2-recursos-humanos/checador/configuration.php') ?: '';
$javascript = file_get_contents($root . '/public/assets/js/departamento-operativo/2-recursos-humanos/checador.attendance-policy.init.js') ?: '';

$assert(str_contains($service, "\$latest === null\n                    ? 'first_policy_rules_required' : 'incidence_rules_incomplete'")
    && str_contains($service, "\$latest === null\n                    ? 'first_policy_threshold_required' : 'policy_threshold_incomplete'"),
    'the SQL writer distinguishes first-policy requirements from an existing incomplete version');
$assert(str_contains($controller, "'latest_policy' => is_array(\$latestPersistedPolicy) ? \$latestPersistedPolicy : null")
    && str_contains($view, "['latest_policy']")
    && str_contains($view, "['policy']['incidence_authorization_rules']"),
    'the editor checks the latest policy while the read-only Vigente column continues to use the effective policy');
$assert(str_contains($controller, 'authorizeIncidenceAuthorizationRules($workplaceId)')
    && str_contains($controller, "Sólo Dirección autorizada puede editar las reglas de autorización de incidencias.")
    && str_contains($controller, 'La configuración vigente tiene reglas de autorización incompletas'),
    'the controller preserves the Direction-only effective permission and gives a distinct current-policy error');
$viewHasNoMissionEditorRule = preg_match('/\$ruleLabelsForEditor\s*=\s*\[(.*?)\];/s', $view, $ruleLabelsMatch) === 1
    && !str_contains($ruleLabelsMatch[1], 'OFFICIAL_MISSION');
$assert(!str_contains($view, '$initialApprovedIncidenceRules')
    && $viewHasNoMissionEditorRule
    && preg_match('/name="possible_absence_threshold_minutes".*?required>/s', $view) === 1,
    'the five incidence fields and required threshold have no invented defaults or active historical-mission field');
$assert(str_contains($view, 'modal-xl modal-dialog-centered modal-dialog-scrollable')
    && str_contains($view, 'data-policy-rule-state=')
    && str_contains($view, 'data-latest-policy-version=')
    && str_contains($view, 'disabled aria-disabled="true"')
    && str_contains($view, 'policyEditorBlocked ? \'true\' : \'false\''),
    'the responsive modal keeps the existing single scrollable body, exposes incomplete state, and blocks unauthorized completion');
$assert(str_contains($javascript, 'form.elements.confirm_policy.checked = false;')
    && str_contains($javascript, 'missingRules.length > 0 || thresholdMissing || thresholdInvalid')
    && str_contains($javascript, 'No se envió ningún cambio.')
    && strpos($javascript, 'missingRules.length > 0 || thresholdMissing || thresholdInvalid') < strpos($javascript, 'axios.post(form.action'),
    'the browser clears confirmation on open and blocks Axios until the five incidence rules and threshold are complete');

printf("CHECADOR_M11_POLICY_CONFIGURATION_READINESS: %d PASS / %d FAIL (real normalizer logic plus controller/view/JS contract checks; no database writes)\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);
