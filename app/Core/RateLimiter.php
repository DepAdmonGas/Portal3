<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Fixed-window limiter backed by private files and exclusive locks.
 *
 * It is independent of PHP sessions: starting a new session does not reset an
 * anonymous login limit. The private directory must be shared by all
 * application instances in a multi-node deployment.
 */
final class RateLimiter
{
    private const LIMITS = [
        'login' => ['max' => 5, 'window' => 300],
        'login-ip' => ['max' => 30, 'window' => 300],
        'login-two-factor' => ['max' => 5, 'window' => 300],
        'login-two-factor-ip' => ['max' => 30, 'window' => 300],
        'login-two-factor-send-ip' => ['max' => 30, 'window' => 900],
        'assisted-recovery-generate' => ['max' => 5, 'window' => 900, 'cooldown' => 60],
        'assisted-recovery-email' => ['max' => 5, 'window' => 900, 'cooldown' => 60],
        'login-recovery-request' => ['max' => 5, 'window' => 900, 'cooldown' => 120],
        'login-recovery-account' => ['max' => 5, 'window' => 900, 'cooldown' => 120],
        'login-recovery-redeem' => ['max' => 5, 'window' => 300],
        'recovery-email-send' => ['max' => 5, 'window' => 900, 'cooldown' => 60],
        'recovery-email-verify' => ['max' => 5, 'window' => 300],
        'recovery-email-revoke' => ['max' => 10, 'window' => 600],
        'telegram-revoke' => ['max' => 10, 'window' => 600],
        'telegram-generate' => ['max' => 5, 'window' => 900, 'cooldown' => 60],
        'two-factor-settings' => ['max' => 10, 'window' => 300],
        'two-factor-enrollment-generate' => ['max' => 5, 'window' => 900, 'cooldown' => 60],
        'two-factor-enrollment-check' => ['max' => 5, 'window' => 300],
        'two-factor-recovery-send' => ['max' => 5, 'window' => 900, 'cooldown' => 60],
        'two-factor-recovery-check' => ['max' => 5, 'window' => 300],
    ];

    private static ?string $testStorageDirectory = null;
    private static ?int $testTime = null;

    /** @return array{allowed: bool, retry_after: int, next_request_after?: int, storage_failed: bool} */
    public static function consume(string $type, string $subject, ?string $ip = null, ?int $now = null): array
    {
        return self::decide($type, $subject, $ip, $now, consume: true);
    }

    public static function remaining(string $type, string $subject, ?string $ip = null, ?int $now = null): int
    {
        return self::decide($type, $subject, $ip, $now, consume: false)['retry_after'];
    }

    private static function decide(string $type, string $subject, ?string $ip, ?int $now, bool $consume): array
    {
        $limit = self::LIMITS[$type] ?? null;
        if ($limit === null) {
            throw new \InvalidArgumentException('Unsupported rate-limit type.');
        }

        $now ??= self::$testTime ?? time();
        $key = hash('sha256', $type . '|' . self::normalizeSubject($subject) . '|' . ($ip ?? Request::ip()));

        try {
            return self::consumeAtomically($type, $key, $limit['max'], $limit['window'], $limit['cooldown'] ?? 0, $now, $consume);
        } catch (\Throwable $exception) {
            error_log('Rate limiter storage unavailable: ' . $exception->getMessage());
            return ['allowed' => false, 'retry_after' => 0, 'storage_failed' => true];
        }
    }

    public static function clear(string $type, string $subject, ?string $ip = null): void
    {
        $key = hash('sha256', $type . '|' . self::normalizeSubject($subject) . '|' . ($ip ?? Request::ip()));
        $path = self::counterPath($type, $key);
        $handle = @fopen($path, 'r+');
        if ($handle === false) {
            return;
        }
        try {
            if (flock($handle, LOCK_EX)) {
                ftruncate($handle, 0);
                fflush($handle);
            }
        } finally {
            fclose($handle);
        }
    }

    public static function waitMessage(int $seconds): string
    {
        return $seconds === 1
            ? 'Espera 1 segundo antes de volver a intentarlo.'
            : "Espera {$seconds} segundos antes de volver a intentarlo.";
    }

    /** @internal Test seam; never configured from an HTTP request. */
    public static function useStorageDirectoryForTesting(?string $directory): void
    {
        self::$testStorageDirectory = $directory;
    }

    /** @internal Allows integration tests to advance the limiter clock. */
    public static function useTimeForTesting(?int $time): void
    {
        self::$testTime = $time;
    }

    private static function consumeAtomically(string $type, string $key, int $max, int $window, int $cooldown, int $now, bool $consume): array
    {
        $path = self::counterPath($type, $key);
        if (!$consume && !is_file($path)) {
            return ['allowed' => true, 'retry_after' => 0, 'storage_failed' => false];
        }

        $directory = self::storageDirectory();
        if ($consume && !is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Unable to initialize rate-limit storage.');
        }

        $handle = @fopen($path, $consume ? 'c+' : 'r');
        if ($handle === false) {
            throw new \RuntimeException('Unable to lock rate-limit counter.');
        }

        try {
            if (!flock($handle, $consume ? LOCK_EX : LOCK_SH)) {
                throw new \RuntimeException('Unable to lock rate-limit counter.');
            }
            $raw = stream_get_contents($handle);
            if ($raw === false) {
                throw new \RuntimeException('Unable to read rate-limit counter.');
            }
            $record = $raw === '' ? null : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            $startedAt = is_array($record) && isset($record['started_at']) ? (int) $record['started_at'] : $now;
            $attempts = is_array($record) && isset($record['attempts']) ? (int) $record['attempts'] : 0;
            $lastAttempt = $record['last_attempt_at'] ?? null;

            if ($now >= $startedAt + $window) {
                $startedAt = $now;
                $attempts = 0;
            }

            $windowWait = $attempts >= $max ? $startedAt + $window - $now : 0;
            $cooldownWait = $cooldown > 0 && $lastAttempt !== null ? (int) $lastAttempt + $cooldown - $now : 0;
            $retryAfter = max($windowWait, $cooldownWait);
            if ($retryAfter > 0) {
                return ['allowed' => false, 'retry_after' => $retryAfter, 'storage_failed' => false];
            }

            if (!$consume) {
                return ['allowed' => true, 'retry_after' => 0, 'storage_failed' => false];
            }

            $updated = json_encode(['started_at' => $startedAt, 'attempts' => $attempts + 1, 'last_attempt_at' => $now], JSON_THROW_ON_ERROR);
            if (!rewind($handle) || fwrite($handle, $updated) !== strlen($updated)
                || !ftruncate($handle, strlen($updated)) || !fflush($handle)) {
                throw new \RuntimeException('Unable to persist rate-limit counter.');
            }

            $nextRequest = $attempts + 1 === $max ? max($cooldown, $startedAt + $window - $now) : $cooldown;

            return ['allowed' => true, 'retry_after' => 0, 'next_request_after' => $nextRequest, 'storage_failed' => false];
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private static function normalizeSubject(string $subject): string
    {
        return mb_strtolower(trim($subject), 'UTF-8');
    }

    private static function storageDirectory(): string
    {
        return self::$testStorageDirectory
            ?? dirname(__DIR__, 2) . '/storage/private/rate-limits';
    }

    private static function counterPath(string $type, string $key): string
    {
        return rtrim(self::storageDirectory(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $type . '-' . $key . '.json';
    }
}
