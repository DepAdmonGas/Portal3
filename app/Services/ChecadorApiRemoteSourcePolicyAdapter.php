<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Usuario;
use RuntimeException;

/** Contract-scoped client for the API-owned attendance source policy writer. */
final class ChecadorApiRemoteSourcePolicyAdapter implements ChecadorRemoteSourcePolicyAdapter
{
    private const ROUTE = '/api/v2/attendance-source-policies';

    /** @var callable(string,string,array,?string):array */
    private $transport;
    /** @var callable(Usuario):string */
    private $tokenProvider;
    /** @var callable():int */
    private $clock;
    /** @var callable():string */
    private $nonceProvider;

    /** Test seams never change the production transport, key, or token rules. */
    public function __construct(
        ?callable $transport = null,
        ?callable $tokenProvider = null,
        ?callable $clock = null,
        ?callable $nonceProvider = null
    ) {
        $this->transport = $transport ?? self::send(...);
        $this->tokenProvider = $tokenProvider ?? static fn(Usuario $user): string =>
            ChecadorApiJwtService::createAccessToken($user);
        $this->clock = $clock ?? static fn(): int => time();
        $this->nonceProvider = $nonceProvider ?? static fn(): string => bin2hex(random_bytes(16));
    }

    public static function enabled(): bool
    {
        $gate = self::gateName();
        if ($gate === null) return false;
        return trim((string) ($_ENV[$gate] ?? getenv($gate) ?: '')) === '1';
    }

    /** @return array{ok:bool,http_status:int,data?:array<string,mixed>,code?:string} */
    public function read(Usuario $user, int $workerId, int $workplaceId, string $effectiveDate): array
    {
        if (!self::enabled()) return self::failure('FEATURE_DISABLED', 503);
        if ($workerId < 1 || $workplaceId < 1 || !self::validDate($effectiveDate)) {
            return self::failure('INVALID_PAYLOAD', 400);
        }
        $query = http_build_query([
            'worker_id' => $workerId,
            'workplace_id' => $workplaceId,
            'effective_date' => $effectiveDate,
        ], '', '&', PHP_QUERY_RFC3986);
        return $this->request($user, 'GET', self::ROUTE . '?' . $query, null);
    }

    /** @return array{ok:bool,http_status:int,data?:array<string,mixed>,code?:string} */
    public function setMode(
        Usuario $user,
        int $workerId,
        int $workplaceId,
        string $sourceMode,
        string $effectiveDate,
        string $approvalRef,
        string $reason,
        string $idempotencyKey
    ): array {
        if (!in_array($sourceMode, ['BIOMETRIC_ONLY', 'REMOTE_ONLY', 'MIXED'], true)
            || !self::validDate($effectiveDate) || !self::validApprovalRef($approvalRef)
            || !self::validReason($reason) || !self::validIdempotencyKey($idempotencyKey)) {
            return self::failure('INVALID_PAYLOAD', 400);
        }
        return $this->post($user, [
            'action' => 'SET_MODE',
            'worker_id' => $workerId,
            'workplace_id' => $workplaceId,
            'source_mode' => $sourceMode,
            'effective_from_local_date' => $effectiveDate,
            'approval_ref' => trim($approvalRef),
            'reason' => trim($reason),
        ], $idempotencyKey);
    }

    /** @return array{ok:bool,http_status:int,data?:array<string,mixed>,code?:string} */
    public function revoke(
        Usuario $user,
        int $workerId,
        int $workplaceId,
        string $effectiveDate,
        string $approvalRef,
        string $reason,
        string $idempotencyKey
    ): array {
        if (!self::validDate($effectiveDate) || !self::validApprovalRef($approvalRef)
            || !self::validReason($reason) || !self::validIdempotencyKey($idempotencyKey)) {
            return self::failure('INVALID_PAYLOAD', 400);
        }
        return $this->post($user, [
            'action' => 'REVOKE',
            'worker_id' => $workerId,
            'workplace_id' => $workplaceId,
            'effective_from_local_date' => $effectiveDate,
            'approval_ref' => trim($approvalRef),
            'reason' => trim($reason),
        ], $idempotencyKey);
    }

    private function post(Usuario $user, array $body, string $idempotencyKey): array
    {
        if (!self::enabled()) return self::failure('FEATURE_DISABLED', 503);
        if ((int) $body['worker_id'] < 1 || (int) $body['workplace_id'] < 1) {
            return self::failure('INVALID_PAYLOAD', 400);
        }
        $secret = self::configuredServiceSecret();
        if (!is_string($secret) || strlen($secret) < 32 || trim($secret) !== $secret) {
            return self::failure('SERVICE_CONFIGURATION_REQUIRED', 503);
        }
        try {
            $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return self::failure('INVALID_PAYLOAD', 400);
        }
        if (strlen($json) > 4096) return self::failure('INVALID_PAYLOAD', 400);
        $timestamp = (string) ($this->clock)();
        $nonce = (string) ($this->nonceProvider)();
        if (preg_match('/\A[0-9a-f]{32}\z/D', $nonce) !== 1 || !ctype_digit($timestamp)) {
            return self::failure('SERVICE_CONFIGURATION_REQUIRED', 503);
        }
        $correlationId = self::uuidV4();
        $canonical = implode("\n", [
            'POST', self::ROUTE, $timestamp, $nonce, $idempotencyKey, $correlationId, hash('sha256', $json),
        ]);
        return $this->request($user, 'POST', self::ROUTE, $json, [
            'Idempotency-Key: ' . $idempotencyKey,
            'X-Correlation-ID: ' . $correlationId,
            'X-Portal-Service-Timestamp: ' . $timestamp,
            'X-Portal-Service-Nonce: ' . $nonce,
            'X-Portal-Service-Signature: ' . hash_hmac('sha256', $canonical, $secret),
        ]);
    }

    private function request(Usuario $user, string $method, string $pathAndQuery, ?string $body, array $extraHeaders = []): array
    {
        $baseUrl = self::configuredApiBase();
        if ($baseUrl === null) return self::failure('SERVICE_CONFIGURATION_REQUIRED', 503);
        try {
            $token = ($this->tokenProvider)($user);
            if (!is_string($token) || preg_match('/\A[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\z/D', $token) !== 1) {
                return self::failure('SERVICE_CONFIGURATION_REQUIRED', 503);
            }
            $url = rtrim($baseUrl, '/') . $pathAndQuery;
            $headers = [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $token,
                'Cache-Control: no-store',
            ];
            if ($extraHeaders !== []) $headers = array_merge($headers, $extraHeaders);
            $response = ($this->transport)($method, $url, $headers, $body);
            if (!is_array($response) || count($response) < 2) return self::failure('SERVER_ERROR', 503);
            $status = (int) ($response[0] ?? 0);
            $responseBody = is_string($response[1] ?? null) ? $response[1] : '';
            $decoded = json_decode($responseBody, true);
            if (!is_array($decoded)) return self::failure('SERVER_ERROR', $status > 0 ? $status : 503);
            if ($status < 200 || $status >= 300 || ($decoded['status'] ?? '') !== 'success') {
                $code = is_string($decoded['code'] ?? null) ? $decoded['code'] : 'SERVER_ERROR';
                return self::failure(self::safeCode($code), $status > 0 ? $status : 503);
            }
            if (!is_array($decoded['data'] ?? null)) return self::failure('SERVER_ERROR', 503);
            return ['ok' => true, 'http_status' => $status, 'data' => $decoded['data']];
        } catch (ChecadorApiJwtConfigurationException|\InvalidArgumentException) {
            return self::failure('SERVICE_CONFIGURATION_REQUIRED', 503);
        } catch (\Throwable) {
            return self::failure('SERVER_ERROR', 503);
        }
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

    private static function gateName(): ?string
    {
        return match (self::environmentProfile()) {
            'local' => 'CHECADOR_REMOTE_SOURCE_POLICY_API_ENABLED',
            'preproduction' => 'CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_API_ENABLED',
            'production' => 'CHECADOR_REMOTE_SOURCE_POLICY_PROD_API_ENABLED',
            default => null,
        };
    }

    private static function configuredApiBase(): ?string
    {
        $profile = self::environmentProfile();
        $key = match ($profile) {
            'local' => 'CHECADOR_API_BASE_URL',
            'preproduction' => 'CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_API_BASE_URL',
            'production' => 'CHECADOR_REMOTE_SOURCE_POLICY_PROD_API_BASE_URL',
            default => null,
        };
        if ($key === null) return null;

        $baseUrl = trim((string) ($_ENV[$key] ?? getenv($key) ?: ''));
        if ($profile === 'local') return self::isLocalApiBase($baseUrl) ? $baseUrl : null;
        return self::isRemoteApiBase($baseUrl) ? $baseUrl : null;
    }

    private static function configuredServiceSecret(): ?string
    {
        $key = match (self::environmentProfile()) {
            'local' => 'CHECADOR_REMOTE_SOURCE_POLICY_SERVICE_HMAC_SECRET',
            'preproduction' => 'CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_SERVICE_HMAC_SECRET',
            'production' => 'CHECADOR_REMOTE_SOURCE_POLICY_PROD_SERVICE_HMAC_SECRET',
            default => null,
        };
        if ($key === null) return null;
        $secret = $_ENV[$key] ?? getenv($key);
        return is_string($secret) ? $secret : null;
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
            || !in_array($parts['path'] ?? '', ['', '/'], true)) return false;
        $port = $parts['port'] ?? null;
        return $port === null || ($port >= 1 && $port <= 65535);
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

    private static function validDate(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }

    private static function validApprovalRef(string $value): bool
    {
        $value = trim($value);
        return preg_match('/\A[A-Za-z0-9._:\/-]{8,80}\z/D', $value) === 1;
    }

    private static function validReason(string $value): bool
    {
        $value = trim($value);
        return mb_strlen($value, 'UTF-8') >= 5 && mb_strlen($value, 'UTF-8') <= 500
            && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) !== 1;
    }

    private static function validIdempotencyKey(string $value): bool
    {
        return preg_match('/\A[A-Za-z0-9._:-]{1,64}\z/D', $value) === 1;
    }

    private static function safeCode(string $code): string
    {
        return preg_match('/\A[A-Z0-9_]{1,64}\z/D', $code) === 1 ? $code : 'SERVER_ERROR';
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }

    /** @return array{0:int,1:string} */
    private static function send(string $method, string $url, array $headers, ?string $body): array
    {
        if (function_exists('curl_init')) {
            $handle = curl_init($url);
            if ($handle === false) throw new RuntimeException('transport_unavailable');
            $options = [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ];
            if ($body !== null) $options[CURLOPT_POSTFIELDS] = $body;
            curl_setopt_array($handle, $options);
            $response = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
            $error = curl_errno($handle);
            curl_close($handle);
            if ($error !== 0 || !is_string($response)) throw new RuntimeException('transport_unavailable');
            return [$status, $response];
        }

        $context = stream_context_create([
            'http' => ['method' => $method, 'header' => implode("\r\n", $headers) . "\r\n",
                'content' => $body ?? '', 'timeout' => 15, 'ignore_errors' => true, 'follow_location' => 0],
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

    private static function failure(string $code, int $status): array
    {
        return ['ok' => false, 'http_status' => $status, 'code' => $code];
    }
}
