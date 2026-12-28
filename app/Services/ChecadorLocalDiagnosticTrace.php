<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Logger;

/** One-retest, local-only trace for the 11A assistance and schedule reports. */
final class ChecadorLocalDiagnosticTrace
{
    private const SERVER_KEY = 'PORTAL3_CHECADOR_LOCAL_TRACE_ID';

    public static function begin(string $method, string $path): ?string
    {
        $environment = strtolower(trim((string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: '')));
        $host = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
        if (!in_array($environment, ['local', 'dev', 'development'], true)
            || preg_match('/\Aportal3\.test(?::[0-9]{1,5})?\z/D', $host) !== 1
            || strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== strtoupper($method)
            || parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) !== $path) {
            return null;
        }

        $existing = $_SERVER[self::SERVER_KEY] ?? null;
        if (is_string($existing) && preg_match('/\A[a-f0-9]{16}\z/D', $existing) === 1) return $existing;
        $traceId = bin2hex(random_bytes(8));
        $_SERVER[self::SERVER_KEY] = $traceId;
        header('X-Portal3-Checador-Trace: ' . $traceId);
        return $traceId;
    }

    public static function log(string $stage, array $context = []): void
    {
        $traceId = $_SERVER[self::SERVER_KEY] ?? null;
        if (!is_string($traceId) || preg_match('/\A[a-f0-9]{16}\z/D', $traceId) !== 1) return;

        Logger::info('Checador local diagnostic', ['trace_id' => $traceId, 'stage' => $stage] + $context);
    }
}
