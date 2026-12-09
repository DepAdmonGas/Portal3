<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\RateLimiter;

function rate_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$directory = sys_get_temp_dir() . '/portal3-rate-limiter-' . bin2hex(random_bytes(8));
RateLimiter::useStorageDirectoryForTesting($directory);
$start = 1_790_000_000;

$tests = [
    'permits requests under the login limit' => static function () use ($start): void {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $result = RateLimiter::consume('login', 'alice', '198.51.100.10', $start);
            rate_assert($result['allowed'], 'Expected attempt ' . ($attempt + 1) . ' to be allowed.');
            rate_assert($result['next_request_after'] === ($attempt === 4 ? 300 : 0), 'Only the last login attempt should start the wait.');
        }
    },
    'rejects the request over the login limit' => static function () use ($start): void {
        $result = RateLimiter::consume('login', 'alice', '198.51.100.10', $start);
        rate_assert(!$result['allowed'] && $result['retry_after'] === 300, 'Expected the sixth attempt to be rejected.');
    },
    'reading the login cooldown keeps the same quota after a reload' => static function () use ($start): void {
        rate_assert(RateLimiter::remaining('login', ' ALICE ', '198.51.100.10', $start + 15) === 285,
            'Reload must show the remaining server wait for the same account.');
        rate_assert(!RateLimiter::consume('login', 'alice', '198.51.100.10', $start + 15)['allowed'],
            'Reload must not allow another login attempt.');
    },
    'isolates account and IP keys' => static function () use ($start): void {
        rate_assert(RateLimiter::consume('login', 'bob', '198.51.100.10', $start)['allowed'], 'Expected a different account to remain allowed.');
        rate_assert(RateLimiter::consume('login', 'alice', '198.51.100.11', $start)['allowed'], 'Expected a different IP to remain allowed.');
    },
    'resets the fixed window without sleeping' => static function () use ($start): void {
        $result = RateLimiter::consume('login', 'alice', '198.51.100.10', $start + 300);
        rate_assert($result['allowed'], 'Expected a request at the next window to be allowed.');
    },
    'clears the login counter after a successful operation' => static function () use ($start): void {
        RateLimiter::clear('login', 'alice', '198.51.100.10');
        $result = RateLimiter::consume('login', 'alice', '198.51.100.10', $start + 1);
        rate_assert($result['allowed'], 'Expected a cleared counter to allow a new attempt.');
    },
    'shares the account limit across case and spaces' => static function () use ($start): void {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            rate_assert(RateLimiter::consume('login', '  Alice  ', 'cuenta', $start)['allowed'], 'Expected a login attempt to be allowed.');
        }
        rate_assert(!RateLimiter::consume('login', 'ALICE', 'cuenta', $start)['allowed'], 'Changing the username spelling cannot reset its quota.');
    },
    'enforces a cooldown, five requests and the next window for code generation' => static function () use ($start): void {
        $policies = [
            'two-factor-recovery-send' => 60,
            'two-factor-enrollment-generate' => 60,
            'recovery-email-send' => 60,
            'telegram-generate' => 60,
            'assisted-recovery-generate' => 60,
            'assisted-recovery-email' => 60,
            'login-recovery-account' => 120,
        ];
        foreach ($policies as $type => $pause) {
            for ($request = 0; $request < 5; $request++) {
                $at = $start + $request * $pause;
                $decision = RateLimiter::consume($type, '42', 'cuenta', $at);
                rate_assert($decision['allowed'], "$type must allow the next eligible request.");
                $expectedWait = $request === 4 ? $start + 900 - $at : $pause;
                rate_assert($decision['next_request_after'] === $expectedWait, "$type must report the next eligible time.");
                if ($request === 0) {
                    $blocked = RateLimiter::consume($type, '42', 'cuenta', $at + 1);
                    rate_assert(!$blocked['allowed'] && $blocked['retry_after'] === $pause - 1, "$type must enforce its cooldown.");
                }
            }
            $at = $start + 5 * $pause;
            $blocked = RateLimiter::consume($type, '42', 'cuenta', $at);
            rate_assert(!$blocked['allowed'] && $blocked['retry_after'] === $start + 900 - $at, "$type must reject the sixth request.");
            rate_assert(RateLimiter::consume($type, '42', 'cuenta', $start + 900)['allowed'], "$type must reopen when the window expires.");
        }
    },
    'reports the full cooldown when the last request lands near the end of the window' => static function () use ($start): void {
        $type = 'two-factor-recovery-send';
        foreach ([0, 60, 120, 180, 899] as $offset) {
            $result = RateLimiter::consume($type, 'late-request', 'cuenta', $start + $offset);
            rate_assert($result['allowed'] && $result['next_request_after'] === 60, 'The cooldown must last 60 seconds.');
        }
        $blocked = RateLimiter::consume($type, 'late-request', 'cuenta', $start + 900);
        rate_assert(!$blocked['allowed'] && $blocked['retry_after'] === 59, 'Crossing the window boundary must not shorten the cooldown.');
        rate_assert(RateLimiter::consume($type, 'late-request', 'cuenta', $start + 959)['allowed'], 'Requests must reopen once both limits expire.');
    },
    'public code requests share a cooldown and quota by IP' => static function () use ($start): void {
        $type = 'login-recovery-request';
        $ip = '198.51.100.10';
        for ($request = 0; $request < 5; $request++) {
            $now = $start + $request * 120;
            rate_assert(RateLimiter::remaining($type, 'solicitud', $ip, $now) === 0, 'Reading the wait must not use the quota.');
            $decision = RateLimiter::consume($type, 'solicitud', $ip, $now);
            $expected = $request === 4 ? 420 : 120;
            rate_assert($decision['allowed'] && $decision['next_request_after'] === $expected, 'Expected the wait after this request.');
            $blocked = RateLimiter::consume($type, 'solicitud', $ip, $now + 1);
            rate_assert(!$blocked['allowed'] && $blocked['retry_after'] === $expected - 1, 'A repeated request must use the same IP quota.');
        }
        rate_assert(RateLimiter::remaining($type, 'solicitud', $ip, $start + 899) === 1, 'Reloading must read the same active wait.');
        rate_assert(RateLimiter::consume($type, 'solicitud', $ip, $start + 900)['allowed'], 'The same IP may request again after the window.');
        rate_assert(RateLimiter::consume($type, 'solicitud', '198.51.100.11', $start)['allowed'], 'Independent addresses have independent quotas.');
    },
    'redemption exposes the wait on the fifth attempt and later reads' => static function () use ($start): void {
        $type = 'login-recovery-redeem';
        $ip = '198.51.100.10';
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $decision = RateLimiter::consume($type, 'canje', $ip, $start);
            rate_assert($decision['allowed'] && $decision['next_request_after'] === ($attempt === 4 ? 300 : 0), 'Expected five attempts across both forms.');
        }
        rate_assert(RateLimiter::remaining($type, 'canje', $ip, $start + 1) === 299, 'The wait must be visible on another GET.');
        rate_assert(!RateLimiter::consume($type, 'canje', $ip, $start + 2)['allowed'], 'Reading the wait cannot reset it.');
    },
    'denies attempts when the counter cannot be stored' => static function () use ($directory, $start): void {
        $invalidDirectory = $directory . '/not-a-directory';
        file_put_contents($invalidDirectory, 'test');
        RateLimiter::useStorageDirectoryForTesting($invalidDirectory);
        try {
            $result = RateLimiter::consume('login', 'alice', 'cuenta', $start);
            rate_assert(!$result['allowed'] && $result['storage_failed'], 'A storage failure must not allow unlimited attempts.');
        } finally {
            RateLimiter::useStorageDirectoryForTesting($directory);
            unlink($invalidDirectory);
        }
    },
];

$passed = 0;
$failed = 0;
foreach ($tests as $name => $test) {
    try {
        $test();
        $passed++;
        echo "PASS {$name}\n";
    } catch (Throwable $exception) {
        $failed++;
        echo "FAIL {$name}: {$exception->getMessage()}\n";
    }
}

RateLimiter::useStorageDirectoryForTesting(null);
foreach (glob($directory . '/*.json') ?: [] as $file) {
    unlink($file);
}
if (is_dir($directory)) {
    rmdir($directory);
}
echo "RESULT passed={$passed} failed={$failed} skipped=0\n";
exit($failed === 0 ? 0 : 1);
