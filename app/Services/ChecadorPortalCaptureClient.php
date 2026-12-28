<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Usuario;
use RuntimeException;

/** Narrow server-to-server client for the four approved Portal capture POST commands. */
final class ChecadorPortalCaptureClient
{
    private const ROUTE = '/api/v2/portal-capture';
    /** @var callable(string,array,string):array{0:int,1:string} */
    private $transport;
    /** @var callable(Usuario):string */
    private $tokenProvider;
    /** @var callable():int */
    private $clock;
    /** @var callable():string */
    private $nonceProvider;

    /** Test seams remain internal to the server and do not change runtime defaults. */
    public function __construct(?callable $transport = null, ?callable $tokenProvider = null,
        ?callable $clock = null, ?callable $nonceProvider = null)
    {
        $this->transport = $transport ?? self::send(...);
        $this->tokenProvider = $tokenProvider ?? static fn(Usuario $user): string =>
            ChecadorApiJwtService::createAccessToken($user);
        $this->clock = $clock ?? static fn(): int => time();
        $this->nonceProvider = $nonceProvider ?? static fn(): string => bin2hex(random_bytes(16));
    }

    /** @return array{ok:bool,http_status:int,payload:array<string,mixed>,code?:string} */
    public function createOperation(Usuario $user, string $idempotencyKey): array
    {
        return $this->post($user, '/operations', ['request' => 'REGISTER_PUNCH'], $idempotencyKey);
    }

    /** @return array{ok:bool,http_status:int,payload:array<string,mixed>,code?:string} */
    public function issueChallenge(Usuario $user, string $operationUuid, string $idempotencyKey): array
    {
        return $this->post($user, '/operations/' . rawurlencode($operationUuid) . '/challenge', [], $idempotencyKey);
    }

    /** @return array{ok:bool,http_status:int,payload:array<string,mixed>,code?:string} */
    public function confirm(Usuario $user, string $operationUuid, string $code, string $idempotencyKey): array
    {
        return $this->post($user, '/operations/' . rawurlencode($operationUuid) . '/confirm', ['code' => $code], $idempotencyKey);
    }

    /** @return array{ok:bool,http_status:int,payload:array<string,mixed>,code?:string} */
    public function result(Usuario $user, string $operationUuid, string $idempotencyKey): array
    {
        return $this->post($user, '/operations/' . rawurlencode($operationUuid) . '/result', [], $idempotencyKey);
    }

    public static function enabled(): bool
    {
        $gate = match (self::environmentProfile()) {
            'local' => 'CHECADOR_PORTAL_CAPTURE_ENABLED',
            'preproduction' => 'CHECADOR_PORTAL_CAPTURE_PREPROD_ENABLED',
            'production' => 'CHECADOR_PORTAL_CAPTURE_PROD_ENABLED',
            default => null,
        };
        return $gate !== null
            && trim((string) ($_ENV[$gate] ?? getenv($gate) ?: '')) === '1';
    }

    /** @return array{ok:bool,http_status:int,payload:array<string,mixed>,code?:string} */
    private function post(Usuario $user, string $suffix, array $payload, string $idempotencyKey): array
    {
        if (!self::enabled()) return self::failure('capture_unavailable', 503);
        if (!preg_match('/\A[A-Za-z0-9._~-]{16,128}\z/D', $idempotencyKey)) return self::failure('request_unavailable', 400);

        $baseUrl = self::configuredApiBase();
        $serviceSecret = self::configuredServiceSecret();
        if ($baseUrl === null || !is_string($serviceSecret) || strlen($serviceSecret) < 32 || trim($serviceSecret) !== $serviceSecret) {
            return self::failure('capture_unavailable', 503);
        }

        try {
            $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $url = rtrim($baseUrl, '/') . self::ROUTE . $suffix;
            $path = (string) (parse_url($url, PHP_URL_PATH) ?: '');
            if ($path === '' || strlen($body) > 4096) return self::failure('request_unavailable', 400);
            $timestamp = (string) ($this->clock)();
            $nonce = (string) ($this->nonceProvider)();
            if (!ctype_digit($timestamp) || preg_match('/\A[0-9a-f]{32}\z/D', $nonce) !== 1) {
                return self::failure('request_unavailable', 503);
            }
            $correlationId = self::uuidV4();
            $canonical = implode("\n", ['POST', $path, $timestamp, $nonce, $idempotencyKey, $correlationId, hash('sha256', $body)]);
            $signature = hash_hmac('sha256', $canonical, $serviceSecret);
            $token = ($this->tokenProvider)($user);
            if (!is_string($token) || preg_match('/\A[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\z/D', $token) !== 1) {
                return self::failure('capture_unavailable', 503);
            }
            $headers = [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $token,
                'Idempotency-Key: ' . $idempotencyKey,
                'X-Correlation-ID: ' . $correlationId,
                'X-Portal-Service-Timestamp: ' . $timestamp,
                'X-Portal-Service-Nonce: ' . $nonce,
                'X-Portal-Service-Signature: ' . $signature,
                'Cache-Control: no-store',
            ];
            [$status, $responseBody] = ($this->transport)($url, $headers, $body);
            $decoded = json_decode($responseBody, true);
            if (!is_array($decoded)) return self::failure('capture_unavailable', $status ?: 503);
            if ($status < 200 || $status >= 300) {
                $apiCode = is_string($decoded['code'] ?? null) ? $decoded['code'] : 'capture_unavailable';
                return ['ok' => false, 'http_status' => $status, 'payload' => [], 'code' => self::safeCode($apiCode)];
            }
            return ['ok' => true, 'http_status' => $status, 'payload' => $decoded];
        } catch (\Throwable) {
            return self::failure('capture_unavailable', 503);
        }
    }

    private static function isLocalApiBase(string $baseUrl): bool
    {
        $parts = parse_url($baseUrl);
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        $host = trim($host, '[]');
        if (!is_array($parts)
            || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || array_key_exists('user', $parts) || array_key_exists('pass', $parts)
            || array_key_exists('query', $parts) || array_key_exists('fragment', $parts)
            || !in_array($host, ['127.0.0.1', '::1'], true)
            || !in_array($parts['path'] ?? '', ['', '/'], true)) {
            return false;
        }
        $port = $parts['port'] ?? null;
        return $port === null || ($port >= 1 && $port <= 65535);
    }

    private static function environmentProfile(): ?string
    {
        $environment = strtolower(trim((string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: '')));
        return match ($environment) {
            'local', 'dev', 'development', 'testing', 'test' => 'local',
            'preprod', 'preproduction', 'staging' => 'preproduction',
            'prod', 'production' => 'production',
            default => null,
        };
    }

    private static function configuredApiBase(): ?string
    {
        $profile = self::environmentProfile();
        $key = match ($profile) {
            'local' => 'CHECADOR_API_BASE_URL',
            'preproduction' => 'CHECADOR_PORTAL_CAPTURE_PREPROD_API_BASE_URL',
            'production' => 'CHECADOR_PORTAL_CAPTURE_PROD_API_BASE_URL',
            default => null,
        };
        if ($key === null) return null;
        $baseUrl = trim((string) ($_ENV[$key] ?? getenv($key) ?: ''));
        return $profile === 'local'
            ? (self::isLocalApiBase($baseUrl) ? $baseUrl : null)
            : (self::isRemoteApiBase($baseUrl) ? $baseUrl : null);
    }

    private static function configuredServiceSecret(): ?string
    {
        $key = match (self::environmentProfile()) {
            'local' => 'CHECADOR_PORTAL_CAPTURE_SERVICE_HMAC_SECRET',
            'preproduction' => 'CHECADOR_PORTAL_CAPTURE_PREPROD_SERVICE_HMAC_SECRET',
            'production' => 'CHECADOR_PORTAL_CAPTURE_PROD_SERVICE_HMAC_SECRET',
            default => null,
        };
        if ($key === null) return null;
        $secret = $_ENV[$key] ?? getenv($key);
        return is_string($secret) ? $secret : null;
    }

    private static function isRemoteApiBase(string $baseUrl): bool
    {
        $parts = parse_url($baseUrl);
        if (!is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || array_key_exists('user', $parts) || array_key_exists('pass', $parts)
            || array_key_exists('query', $parts) || array_key_exists('fragment', $parts)
            || !in_array($parts['path'] ?? '', ['', '/'], true)) return false;

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost')) return false;
        $ip = filter_var($host, FILTER_VALIDATE_IP);
        if ($ip !== false && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        if ($ip === false && preg_match(
            '/\A(?=.{1,253}\z)[A-Z0-9](?:[A-Z0-9-]{0,61}[A-Z0-9])?(?:\.[A-Z0-9](?:[A-Z0-9-]{0,61}[A-Z0-9])?)*\z/iD',
            $host
        ) !== 1) return false;

        $port = $parts['port'] ?? null;
        return $port === null || ($port >= 1 && $port <= 65535);
    }

    /** @return array{0:int,1:string} */
    private static function send(string $url, array $headers, string $body): array
    {
        if (function_exists('curl_init')) {
            $handle = curl_init($url);
            if ($handle === false) throw new RuntimeException('transport_unavailable');
            curl_setopt_array($handle, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            $response = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
            $error = curl_errno($handle);
            curl_close($handle);
            if ($error !== 0 || !is_string($response)) throw new RuntimeException('transport_unavailable');
            return [$status, $response];
        }

        $context = stream_context_create([
            'http' => ['method' => 'POST', 'header' => implode("\r\n", $headers) . "\r\n",
                'content' => $body, 'timeout' => 15, 'ignore_errors' => true, 'follow_location' => 0],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $response = @file_get_contents($url, false, $context);
        if (!is_string($response)) throw new RuntimeException('transport_unavailable');
        $status = 0;
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $parts) === 1) $status = (int) $parts[1];
        }
        return [$status, $response];
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }

    private static function safeCode(string $code): string
    {
        return preg_match('/\A[A-Z0-9_]{1,48}\z/D', $code) === 1 ? strtolower($code) : 'capture_unavailable';
    }

    private static function failure(string $code, int $status): array
    {
        return ['ok' => false, 'http_status' => $status, 'payload' => [], 'code' => $code];
    }
}
