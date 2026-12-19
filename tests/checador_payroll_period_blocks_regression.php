<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\ChecadorPayrollPeriodService as Periods;
use Illuminate\Database\Capsule\Manager as Capsule;

$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$capsule->setAsGlobal();
$capsule->bootEloquent();

$checks = 0;
$assert = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) throw new RuntimeException($message);
    $checks++;
};

$cases = [
    [6, 2026, 23, [7, 7, 1]], // Dec 1–15
    [6, 2026, 24, [7, 7, 2]], // Dec 16–31
    [6, 2026, 3, [7, 7, 1]],  // Feb 1–15, 28 days
    [6, 2024, 3, [7, 7, 1]],  // Feb 1–15, leap year
    [6, 2026, 2, [7, 7, 2]],  // Jan 16–31, 31 days
    [6, 2026, 5, [7, 7, 1]],  // Mar 1–15
    [1, 2026, 49, [7]],       // Weekly Thursday–Wednesday remains a single block
];
foreach ($cases as [$locality, $year, $number, $sizes]) {
    $period = Periods::byNumber($locality, $year, $number);
    $blocks = is_array($period) ? Periods::presentationBlocks($period) : [];
    $assert(array_map(static fn(array $block): int => count($block['dates']), $blocks) === $sizes,
        "{$locality}/{$year}/{$number} splits into the expected max-seven-day presentation blocks");
    $flat = array_merge(...array_map(static fn(array $block): array => $block['dates'], $blocks));
    $assert($flat === ($period['dates'] ?? []), 'blocks preserve every date exactly once and in period order');
    $assert(count(array_filter($blocks, static fn(array $block): bool => count($block['dates']) > 7)) === 0,
        'no presentation block exceeds seven dates');
}

$december = Periods::byNumber(6, 2026, 23);
$blocks = Periods::presentationBlocks($december ?? []);
$assert(($blocks[0]['label'] ?? '') === '1–7 dic.' && ($blocks[1]['label'] ?? '') === '8–14 dic.' && ($blocks[2]['label'] ?? '') === '15 dic.',
    'December first-half block labels use concise institutional Spanish');
$assert(Periods::blockIndexForDate($blocks, '2026-12-09') === 2
    && Periods::blockIndexForDate($blocks, '2026-11-30') === null,
    'local date selection resolves only within the requested payroll period');

$weekly = Periods::byNumber(1, 2026, 49);
$weeklyBlocks = Periods::presentationBlocks($weekly ?? []);
$assert(count($weeklyBlocks) === 1 && ($weeklyBlocks[0]['start_date'] ?? '') === '2026-12-03'
    && ($weeklyBlocks[0]['end_date'] ?? '') === '2026-12-09',
    'weekly Thursday–Wednesday design remains one unchanged seven-day block');

foreach ([[6, 2027, 4, [7, 6]], [6, 2028, 4, [7, 7]], [6, 2026, 23, [8, 7]], [6, 2026, 24, [8, 8]]] as [$locality, $year, $number, $sizes]) {
    $period = Periods::byNumber($locality, $year, $number);
    $blocks = is_array($period) ? Periods::schedulePresentationBlocks($period) : [];
    $assert(array_map(static fn(array $block): int => count($block['dates']), $blocks) === $sizes,
        "{$locality}/{$year}/{$number} programming tabs split into the two balanced halves");
    $flat = array_merge(...array_map(static fn(array $block): array => $block['dates'], $blocks));
    $assert($flat === ($period['dates'] ?? []) && count($blocks) === 2,
        'balanced programming tabs preserve every date once in chronological order');
}

echo "CHECADOR_PAYROLL_PERIOD_BLOCKS: {$checks} PASS\n";
