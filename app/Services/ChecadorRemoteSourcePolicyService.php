<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Usuario;

/** Portal3 permission boundary and message mapping for API-owned source policy. */
final class ChecadorRemoteSourcePolicyService
{
    private ChecadorRemoteSourcePolicyAdapter $adapter;
    /** @var callable(int,int):?array */
    private $contextResolver;

    public function __construct(
        ?ChecadorRemoteSourcePolicyAdapter $adapter = null,
        ?callable $contextResolver = null
    ) {
        $this->adapter = $adapter ?? new ChecadorApiRemoteSourcePolicyAdapter();
        $this->contextResolver = $contextResolver ?? static fn(int $actorId, int $workplaceId): ?array =>
            (new ChecadorRemoteAttendanceService())->remoteSourcePolicyContext($actorId, $workplaceId);
    }

    public function read(int $actorId, Usuario $user, int $workerId, int $workplaceId, string $effectiveDate): array
    {
        $context = $this->authorizedContext($actorId, $user, $workplaceId);
        if ($context === null) return self::failure('FUNCTION_PERMISSION_DENIED');
        if ($workerId < 1 || !self::validDate($effectiveDate)) return self::failure('INVALID_PAYLOAD');
        $result = self::adapt($this->adapter->read($user, $workerId, $workplaceId, $effectiveDate));
        if (empty($result['ok'])) return $result;
        if ((int) ($result['http_status'] ?? 0) !== 200
            || !self::validReadProjection($result['data'] ?? null, $workerId, $workplaceId, $effectiveDate)) {
            return self::failure('API_RESPONSE_INVALID', 502);
        }
        return $result;
    }

    public function setMode(
        int $actorId,
        Usuario $user,
        int $workerId,
        int $workplaceId,
        string $sourceMode,
        string $effectiveDate,
        string $approvalRef,
        string $reason,
        string $idempotencyKey
    ): array {
        $context = $this->authorizedContext($actorId, $user, $workplaceId);
        if ($context === null) return self::failure('FUNCTION_PERMISSION_DENIED');
        if ($workerId < 1 || !in_array($sourceMode, ['BIOMETRIC_ONLY', 'REMOTE_ONLY', 'MIXED'], true)
            || !self::validDate($effectiveDate) || !self::validApprovalRef($approvalRef)
            || !self::validReason($reason)) return self::failure('INVALID_PAYLOAD');
        if ($effectiveDate <= $context['today_local']) return self::failure('POLICY_MUST_BE_PROSPECTIVE');
        $result = self::adapt($this->adapter->setMode(
            $user, $workerId, $workplaceId, $sourceMode, $effectiveDate,
            trim($approvalRef), trim($reason), $idempotencyKey
        ));
        return self::validWriteProjection($result, $actorId, $workerId, $workplaceId, $sourceMode, $effectiveDate, $approvalRef, $reason, 'ACTIVE')
            ? $result : (empty($result['ok']) ? $result : self::failure('API_RESPONSE_INVALID', 502));
    }

    public function revoke(
        int $actorId,
        Usuario $user,
        int $workerId,
        int $workplaceId,
        string $effectiveDate,
        string $approvalRef,
        string $reason,
        string $idempotencyKey
    ): array {
        $context = $this->authorizedContext($actorId, $user, $workplaceId);
        if ($context === null) return self::failure('FUNCTION_PERMISSION_DENIED');
        if ($workerId < 1 || !self::validDate($effectiveDate)
            || !self::validApprovalRef($approvalRef) || !self::validReason($reason)) return self::failure('INVALID_PAYLOAD');
        if ($effectiveDate <= $context['today_local']) return self::failure('POLICY_MUST_BE_PROSPECTIVE');
        if (!self::revocationEnabled()) return self::failure('SOURCE_POLICY_REVOCATION_DISABLED', 503);
        $result = self::adapt($this->adapter->revoke(
            $user, $workerId, $workplaceId, $effectiveDate, trim($approvalRef), trim($reason), $idempotencyKey
        ));
        return self::validWriteProjection($result, $actorId, $workerId, $workplaceId, null, $effectiveDate, $approvalRef, $reason, 'REVOKED')
            ? $result : (empty($result['ok']) ? $result : self::failure('API_RESPONSE_INVALID', 502));
    }

    private function authorizedContext(int $actorId, Usuario $user, int $workplaceId): ?array
    {
        if ($actorId < 1 || $workplaceId < 1 || (int) $user->id !== $actorId) return null;
        $context = ($this->contextResolver)($actorId, $workplaceId);
        return is_array($context) && self::validDate((string) ($context['today_local'] ?? ''))
            ? $context : null;
    }

    private static function adapt(array $result): array
    {
        if (!empty($result['ok'])) {
            return ['ok' => true, 'code' => 'ok', 'data' => is_array($result['data'] ?? null) ? $result['data'] : [],
                'http_status' => (int) ($result['http_status'] ?? 200)];
        }
        $code = is_string($result['code'] ?? null) ? $result['code'] : 'SERVER_ERROR';
        return self::failure($code, (int) ($result['http_status'] ?? 503));
    }

    private static function failure(string $code, int $httpStatus = 422): array
    {
        $messages = [
            'FEATURE_DISABLED' => 'La administración de modalidades aún no está habilitada en este entorno.',
            'FUNCTION_PERMISSION_DENIED' => 'No tienes permiso vigente para administrar modalidades de asistencia en esta localidad.',
            'STATION_SCOPE_DENIED' => 'La localidad está fuera del alcance autorizado o requiere revisión.',
            'INVALID_PAYLOAD' => 'Revisa el trabajador, la localidad, la fecha y los datos de la solicitud.',
            'WORKER_UNAVAILABLE' => 'El trabajador no está activo o no existe.',
            'WORKER_MEMBERSHIP_UNVERIFIED' => 'No se verificó una adscripción laboral única para esa fecha.',
            'SELF_ASSIGNMENT_DENIED' => 'No se permite cambiar la modalidad de la cuenta que usas para administrar.',
            'POLICY_MUST_BE_PROSPECTIVE' => 'La fecha efectiva debe ser futura respecto al día local.',
            'POLICY_VERSION_DATE_CONFLICT' => 'Existe una versión posterior o concurrente. Consulta de nuevo la modalidad y el historial.',
            'IDEMPOTENCY_CONFLICT' => 'La solicitud ya se usó con otros datos. Vuelve a revisar la operación.',
            'SOURCE_POLICY_REVOCATION_SCHEMA_REQUIRED' => 'La revocación requiere una ampliación de esquema autorizada.',
            'SOURCE_POLICY_REVOCATION_DISABLED' => 'La revocación de modalidades está deshabilitada hasta que el esquema y el servicio se autoricen.',
            'SOURCE_POLICY_NOT_ACTIVE' => 'No hay una modalidad activa que pueda revocarse.',
            'UNAUTHORIZED', 'SERVICE_AUTHENTICATION_FAILED' => 'No se pudo autenticar la sesión o el servicio.',
            'AUTH_DEPENDENCY_UNAVAILABLE', 'SERVER_ERROR' => 'El servicio no pudo validar o guardar la solicitud. Inténtalo después.',
            'SERVICE_CONFIGURATION_REQUIRED' => 'La conexión institucional de modalidades todavía no está configurada.',
            'API_UNAVAILABLE' => 'No fue posible consultar el servicio de modalidades. Inténtalo después.',
            'API_RESPONSE_INVALID' => 'El servicio devolvió un formato incompatible. No se habilitó ningún cambio.',
        ];
        return ['ok' => false, 'code' => $code, 'message' => $messages[$code] ?? $messages['SERVER_ERROR'],
            'http_status' => $httpStatus];
    }

    private static function validDate(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }

    private static function validApprovalRef(string $value): bool
    {
        return preg_match('/\A[A-Za-z0-9._:\/-]{8,80}\z/D', trim($value)) === 1;
    }

    private static function validReason(string $value): bool
    {
        $value = trim($value);
        return mb_strlen($value, 'UTF-8') >= 5 && mb_strlen($value, 'UTF-8') <= 500
            && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) !== 1;
    }

    private static function revocationEnabled(): bool
    {
        $environment = strtolower(trim((string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: '')));
        $gate = match ($environment) {
            'local', 'dev', 'development', 'testing', 'test' => 'CHECADOR_REMOTE_SOURCE_POLICY_LOCAL_REVOCATION_ENABLED',
            'preprod', 'preproduction', 'staging' => 'CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_REVOCATION_ENABLED',
            'prod', 'production' => 'CHECADOR_REMOTE_SOURCE_POLICY_PROD_REVOCATION_ENABLED',
            default => null,
        };
        return $gate !== null && trim((string) ($_ENV[$gate] ?? getenv($gate) ?: '')) === '1';
    }

    private static function validReadProjection(mixed $data, int $workerId, int $workplaceId, string $effectiveDate): bool
    {
        if (!is_array($data)) return false;
        $required = ['worker_id', 'workplace_id', 'effective_date', 'status', 'effective_policy',
            'effective_source_mode', 'history', 'history_limit', 'history_may_be_truncated'];
        if (!self::hasExactKeys($data, $required)
            || !is_int($data['worker_id']) || $data['worker_id'] !== $workerId
            || !is_int($data['workplace_id']) || $data['workplace_id'] !== $workplaceId
            || !is_string($data['effective_date']) || $data['effective_date'] !== $effectiveDate
            || !in_array($data['status'], ['NO_EFFECTIVE_POLICY', 'ACTIVE', 'REVOKED'], true)
            || !is_array($data['history']) || !array_is_list($data['history'])
            || !is_int($data['history_limit']) || $data['history_limit'] !== 100
            || !is_bool($data['history_may_be_truncated'])
            || $data['history_may_be_truncated'] !== (count($data['history']) === 100)) {
            return false;
        }

        $previous = null;
        foreach ($data['history'] as $policy) {
            if (!self::validPolicyProjection($policy)
                || (int) $policy['id_personal'] !== $workerId
                || (int) $policy['workplace_id'] !== $workplaceId) return false;
            if (is_array($previous)
                && ((string) $policy['effective_from_local_date'] < (string) $previous['effective_from_local_date']
                    || ((string) $policy['effective_from_local_date'] === (string) $previous['effective_from_local_date']
                        && (int) $policy['policy_version'] <= (int) $previous['policy_version'])
                    || (int) $policy['policy_version'] <= (int) $previous['policy_version'])) return false;
            $previous = $policy;
        }

        $effective = $data['effective_policy'];
        if ($effective !== null && (!self::validPolicyProjection($effective)
            || (int) $effective['id_personal'] !== $workerId
            || (int) $effective['workplace_id'] !== $workplaceId
            || (string) $effective['effective_from_local_date'] > $effectiveDate)) return false;
        if (is_array($effective)) {
            foreach ($data['history'] as $item) {
                if ($item['id'] === $effective['id'] && !self::samePolicyProjection($effective, $item)) return false;
            }
        }

        if ($data['status'] === 'NO_EFFECTIVE_POLICY') {
            return $effective === null && $data['effective_source_mode'] === null;
        }
        if (!is_array($effective)) return false;
        if ($data['status'] === 'ACTIVE') {
            return $effective['policy_state'] === 'ACTIVE'
                && $data['effective_source_mode'] === $effective['source_mode'];
        }
        return $effective['policy_state'] === 'REVOKED' && $data['effective_source_mode'] === null;
    }

    private static function validWriteProjection(array $result, int $actorId, int $workerId, int $workplaceId, ?string $sourceMode,
        string $effectiveDate, string $approvalRef, string $reason, string $policyState): bool
    {
        if (empty($result['ok'])) return true;
        $data = $result['data'] ?? null;
        if (!is_array($data) || !self::hasExactKeys($data, ['policy', 'idempotent_replay'])
            || !is_bool($data['idempotent_replay']) || !self::validPolicyProjection($data['policy'])) return false;
        if ((int) ($result['http_status'] ?? 0) !== ($data['idempotent_replay'] ? 200 : 201)) return false;
        $policy = $data['policy'];
        return (int) $policy['approved_by_user_id'] === $actorId
            && (int) $policy['id_personal'] === $workerId
            && (int) $policy['workplace_id'] === $workplaceId
            && (string) $policy['effective_from_local_date'] === $effectiveDate
            && (string) $policy['approval_ref'] === trim($approvalRef)
            && (string) $policy['reason'] === trim($reason)
            && (string) $policy['policy_state'] === $policyState
            && ($sourceMode === null || (string) $policy['source_mode'] === $sourceMode);
    }

    private static function validPolicyProjection(mixed $policy): bool
    {
        if (!is_array($policy) || !self::hasExactKeys($policy, [
            'id', 'policy_ref', 'id_personal', 'workplace_id', 'policy_version', 'effective_from_local_date',
            'source_mode', 'policy_state', 'approved_by_user_id', 'approval_ref', 'reason', 'created_at_utc',
        ])) return false;
        if (!is_string($policy['id']) || preg_match('/\A[0-9]+\z/D', $policy['id']) !== 1
            || !is_string($policy['policy_ref']) || preg_match('/\A[a-f0-9]{64}\z/D', $policy['policy_ref']) !== 1
            || !is_int($policy['id_personal']) || $policy['id_personal'] < 1
            || !is_int($policy['workplace_id']) || $policy['workplace_id'] < 1
            || !is_int($policy['policy_version']) || $policy['policy_version'] < 1
            || !is_string($policy['effective_from_local_date']) || !self::validDate($policy['effective_from_local_date'])
            || !in_array($policy['source_mode'], ['BIOMETRIC_ONLY', 'REMOTE_ONLY', 'MIXED'], true)
            || !in_array($policy['policy_state'], ['ACTIVE', 'REVOKED'], true)
            || !is_int($policy['approved_by_user_id']) || $policy['approved_by_user_id'] < 1
            || !is_string($policy['approval_ref']) || mb_strlen($policy['approval_ref'], 'UTF-8') > 80
            || preg_match('/[\x00-\x1F\x7F]/', $policy['approval_ref']) === 1
            || !is_string($policy['reason']) || mb_strlen($policy['reason'], 'UTF-8') > 500
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $policy['reason']) === 1
            || !is_string($policy['created_at_utc'])
            || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6}\z/D', $policy['created_at_utc']) !== 1) {
            return false;
        }
        $createdAt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $policy['created_at_utc'], new \DateTimeZone('UTC'));
        return $createdAt !== false && $createdAt->format('Y-m-d H:i:s.u') === $policy['created_at_utc'];
    }

    private static function samePolicyProjection(array $left, array $right): bool
    {
        foreach ($left as $key => $value) if (!array_key_exists($key, $right) || $right[$key] !== $value) return false;
        foreach ($right as $key => $_) if (!array_key_exists($key, $left)) return false;
        return true;
    }

    /** @param list<string> $expected */
    private static function hasExactKeys(array $value, array $expected): bool
    {
        $keys = array_keys($value);
        sort($keys);
        sort($expected);
        return $keys === $expected;
    }
}
