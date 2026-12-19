<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Services\ChecadorPayrollPeriodService;
use App\Services\ChecadorPayrollPeriodConfigurationService;
use Illuminate\Database\Capsule\Manager as Capsule;

$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$capsule->setAsGlobal();
$capsule->bootEloquent();

$checks = 0;
$failures = [];
$assert = static function (bool $condition, string $label) use (&$checks, &$failures): void {
    $checks++;
    if (!$condition) $failures[] = $label;
};
$range = static function (?array $period): string {
    return is_array($period)
        ? (string) ($period['year'] ?? '') . '#' . (string) ($period['number'] ?? '') . ':'
            . (string) ($period['start_date'] ?? '') . '..' . (string) ($period['end_date'] ?? '')
        : 'null';
};

$currentWeekly = ChecadorPayrollPeriodService::currentForDate(1, '2026-12-09');
$assert($range($currentWeekly) === '2026#49:2026-12-03..2026-12-09', 'weekly current 2026-12-09');
$assert(\App\Services\RecibosNominaService::LOCALIDADES_SEMANALES === [1, 2, 3, 4, 5, 9, 14]
    && !\App\Services\RecibosNominaService::esSemanal(6), 'period cadence reuses the institutional locality source');
$nextWeekly = ChecadorPayrollPeriodService::adjacent($currentWeekly ?? [], 1);
$assert($range($nextWeekly) === '2026#50:2026-12-10..2026-12-16', 'weekly next');

$currentFortnight = ChecadorPayrollPeriodService::currentForDate(6, '2026-12-09');
$assert($range($currentFortnight) === '2026#23:2026-12-01..2026-12-15', 'fortnight current');
$nextFortnight = ChecadorPayrollPeriodService::adjacent($currentFortnight ?? [], 1);
$assert($range($nextFortnight) === '2026#24:2026-12-16..2026-12-31', 'fortnight next');
$assert(($currentWeekly['configuration_source'] ?? '') === 'legacy_compatibility'
    && ($currentFortnight['configuration_source'] ?? '') === 'legacy_compatibility', 'known localities explicitly expose legacy compatibility while schema is absent');
$assert(ChecadorPayrollPeriodService::currentForDate(999, '2026-12-09') === null
    && ChecadorPayrollPeriodConfigurationService::resolveForDate(999, '2026-12-09')['status'] === 'unconfigured',
    'demo/new locality is not assigned quincena by fallback');
$assert(ChecadorPayrollPeriodService::nextCompatibleTransitionDate('2026-12-09') !== null,
    'next compatible weekly/fortnight boundary can be proposed');

$lastWeekly2026 = ChecadorPayrollPeriodService::byNumber(1, 2026, 53);
$week52_2026 = ChecadorPayrollPeriodService::byNumber(1, 2026, 52);
$firstWeekly2027 = ChecadorPayrollPeriodService::adjacent($lastWeekly2026 ?? [], 1);
$assert($range($week52_2026) === '2026#52:2026-12-24..2026-12-30', '2026 week 52');
$assert($range($lastWeekly2026) === '2026#53:2026-12-31..2027-01-06', '2026 week 53');
$assert($range($firstWeekly2027) === '2027#1:2027-01-07..2027-01-13', '2027 week 1');
$assert(ChecadorPayrollPeriodService::currentForDate(1, '2027-01-03')['number'] === 53, 'cross-year date belongs to legacy 2026 period');

$assert($range(ChecadorPayrollPeriodService::byNumber(1, 2025, 1)) === '2025#1:2024-12-26..2025-01-01', '2025 legacy week 1');
$assert($range(ChecadorPayrollPeriodService::byNumber(1, 2025, 53)) === '2025#53:2025-12-25..2025-12-31', '2025 legacy week 53');

$assert(ChecadorPayrollPeriodService::byNumber(6, 2024, 4)['end_date'] === '2024-02-29', 'leap February');
$assert(ChecadorPayrollPeriodService::byNumber(6, 2025, 4)['end_date'] === '2025-02-28', '28-day February');
$assert(ChecadorPayrollPeriodService::byNumber(6, 2026, 8)['end_date'] === '2026-04-30', '30-day month');
$assert(ChecadorPayrollPeriodService::byNumber(6, 2026, 2)['end_date'] === '2026-01-31', '31-day month');
$assert(ChecadorPayrollPeriodService::byNumber(1, 2026, 54) === null, 'invalid weekly period rejected');
$assert(ChecadorPayrollPeriodService::byNumber(6, 2026, 25) === null, 'invalid fortnight rejected');
$assert(ChecadorPayrollPeriodService::currentForDate(1, '2026-02-30') === null, 'invalid date rejected');
$assert(ChecadorPayrollPeriodService::currentForDate(1, '2026-12-09junk') === null, 'non-canonical date rejected');
$assert(ChecadorPayrollPeriodService::adjacent($currentWeekly ?? [], 0) === null, 'invalid navigation direction rejected');

$scheduleFilter = new ReflectionMethod(\App\Controllers\ChecadorController::class, 'scheduleWeekQueryParameters');
$scheduleFilter->setAccessible(true);
$assert($scheduleFilter->invoke(null, ['period_year' => '2026', 'period_number' => '49'])
    === ['period_year' => '2026', 'period_number' => '49'], 'programming navigation retains a canonical payroll period');
$assert($scheduleFilter->invoke(null, ['period_year' => '2026', 'period_number' => '54'])
    === ['period_year' => '0', 'period_number' => '0'], 'programming navigation rejects out-of-domain periods');
$assert($scheduleFilter->invoke(null, ['period_year' => '2026', 'period_number' => '23', 'date_block' => '2'])
    === ['period_year' => '2026', 'period_number' => '23', 'date_block' => '2'], 'programming navigation preserves a bounded display block');
$assert($scheduleFilter->invoke(null, ['date_block' => '2']) === ['period_year' => '0', 'period_number' => '0']
    && $scheduleFilter->invoke(null, ['period_year' => '2026', 'period_number' => '23', 'date_block' => '4']) === ['period_year' => '0', 'period_number' => '0'],
    'a block cannot select a period by itself or exceed the maximum number of blocks');
$assert($scheduleFilter->invoke(null, ['week_start' => '2026-11-30', 'date_block' => '1'])
    === ['week_start' => '2026-11-30', 'date_block' => '1'], 'legacy weekly navigation remains compatible with its single presentation block');
$blockResolver = new ReflectionMethod(\App\Controllers\ChecadorController::class, 'selectedPayrollPresentationBlock');
$blockResolver->setAccessible(true);
$assert($blockResolver->invoke(null, $currentFortnight, null, '2026-12-09') === 2
    && $blockResolver->invoke(null, $nextFortnight, null, '2026-12-09') === 1,
    'current period opens on today’s block while another period starts on block one');

$temporaryScope = new ReflectionMethod(\App\Controllers\ChecadorController::class, 'temporaryAssignmentMatchesPeriod');
$temporaryScope->setAccessible(true);
$validTemporary = [
    'period_year' => '2026', 'period_number' => '49', 'target_date' => '2026-12-06', 'week_start' => '2026-11-30',
];
$assert($temporaryScope->invoke(null, 1, $validTemporary) === true, 'cross-Sunday temporary write matches payroll and internal-week scopes');
$wrongInternalWeek = array_replace($validTemporary, ['week_start' => '2026-12-07']);
$wrongPayrollPeriod = array_replace($validTemporary, ['period_number' => '50']);
$missingPayrollPeriod = array_diff_key($validTemporary, ['period_year' => true, 'period_number' => true]);
$assert($temporaryScope->invoke(null, 1, $wrongInternalWeek) === false
    && $temporaryScope->invoke(null, 1, $wrongPayrollPeriod) === false
    && $temporaryScope->invoke(null, 1, $missingPayrollPeriod) === false
    && $temporaryScope->invoke(null, 6, $validTemporary) === false,
    'server rejects altered/missing period, wrong internal week, or incompatible locality cadence');

if ($failures !== []) {
    fwrite(STDERR, "CHECADOR_PAYROLL_PERIOD_SERVICE: FAIL\n" . implode("\n", $failures) . "\n");
    exit(1);
}

echo "CHECADOR_PAYROLL_PERIOD_SERVICE: $checks PASS\n";
