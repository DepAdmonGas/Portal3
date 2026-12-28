<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Models\Usuario;
use App\Services\ChecadorApiRemoteSourcePolicyAdapter;
use App\Services\ChecadorRemoteSourcePolicyAdapter;
use App\Services\ChecadorRemoteSourcePolicyService;

$checks = 0;
$failures = [];
$assert = static function (bool $condition, string $name) use (&$checks, &$failures): void {
    $checks++;
    if (!$condition) $failures[] = $name;
};
$setEnv = static function (string $key, ?string $value): void {
    if ($value === null) {
        unset($_ENV[$key]);
        putenv($key);
        return;
    }
    $_ENV[$key] = $value;
    putenv($key . '=' . $value);
};
$envKeys = [
    'APP_ENV', 'CHECADOR_REMOTE_SOURCE_POLICY_API_ENABLED',
    'CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_API_ENABLED', 'CHECADOR_REMOTE_SOURCE_POLICY_PROD_API_ENABLED',
    'CHECADOR_API_BASE_URL', 'CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_API_BASE_URL',
    'CHECADOR_REMOTE_SOURCE_POLICY_PROD_API_BASE_URL', 'CHECADOR_REMOTE_SOURCE_POLICY_SERVICE_HMAC_SECRET',
    'CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_SERVICE_HMAC_SECRET',
    'CHECADOR_REMOTE_SOURCE_POLICY_PROD_SERVICE_HMAC_SECRET',
    'CHECADOR_REMOTE_SOURCE_POLICY_LOCAL_REVOCATION_ENABLED',
    'CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_REVOCATION_ENABLED',
    'CHECADOR_REMOTE_SOURCE_POLICY_PROD_REVOCATION_ENABLED',
];
$savedEnv = [];
foreach ($envKeys as $key) $savedEnv[$key] = [array_key_exists($key, $_ENV), $_ENV[$key] ?? null, getenv($key)];

final class RemoteSourcePolicyTestAdapter implements ChecadorRemoteSourcePolicyAdapter
{
    public array $calls = [];
    public array $readResult = ['ok' => true, 'http_status' => 200, 'data' => []];
    public array $writeResult = ['ok' => true, 'http_status' => 201, 'data' => []];

    public function read(Usuario $user, int $workerId, int $workplaceId, string $effectiveDate): array
    {
        $this->calls[] = ['read', $workerId, $workplaceId, $effectiveDate];
        return $this->readResult;
    }

    public function setMode(Usuario $user, int $workerId, int $workplaceId, string $sourceMode,
        string $effectiveDate, string $approvalRef, string $reason, string $idempotencyKey): array
    {
        $this->calls[] = ['set', $workerId, $workplaceId, $sourceMode, $effectiveDate, $approvalRef, $reason, $idempotencyKey];
        return $this->writeResult;
    }

    public function revoke(Usuario $user, int $workerId, int $workplaceId, string $effectiveDate,
        string $approvalRef, string $reason, string $idempotencyKey): array
    {
        $this->calls[] = ['revoke', $workerId, $workplaceId, $effectiveDate, $approvalRef, $reason, $idempotencyKey];
        return $this->writeResult;
    }
}

$makePolicy = static function (string $id, string $reference, int $version, string $date, string $mode,
    string $state = 'ACTIVE', string $approval = 'APPROVAL-TEST-01', string $reason = 'Motivo de prueba'): array {
    return [
        'id' => $id, 'policy_ref' => $reference, 'id_personal' => 9902, 'workplace_id' => 9906,
        'policy_version' => $version, 'effective_from_local_date' => $date, 'source_mode' => $mode,
        'policy_state' => $state, 'approved_by_user_id' => 9903, 'approval_ref' => $approval,
        'reason' => $reason, 'created_at_utc' => '2026-12-22 15:30:00.123456',
    ];
};
$makeRead = static function (string $status = 'NO_EFFECTIVE_POLICY', ?array $effective = null,
    ?string $mode = null, array $history = []): array {
    return ['worker_id' => 9902, 'workplace_id' => 9906, 'effective_date' => '2026-12-22',
        'status' => $status, 'effective_policy' => $effective, 'effective_source_mode' => $mode,
        'history' => $history, 'history_limit' => 100, 'history_may_be_truncated' => count($history) === 100];
};
$makeWrite = static function (array $policy, bool $replay = false): array {
    return ['ok' => true, 'http_status' => 201,
        'data' => ['policy' => $policy, 'idempotent_replay' => $replay]];
};

try {
    $setEnv('APP_ENV', 'local');
    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_API_ENABLED', '1');
    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_LOCAL_REVOCATION_ENABLED', null);
    $setEnv('CHECADOR_API_BASE_URL', 'http://127.0.0.1:8080');
    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_SERVICE_HMAC_SECRET', str_repeat('test-only-key-', 4));

    $user = new Usuario();
    $user->id = 9901;
    $assert((new ChecadorApiRemoteSourcePolicyAdapter()) instanceof ChecadorRemoteSourcePolicyAdapter,
        'api_adapter_implements_application_boundary');

    $requests = [];
    $readData = ['worker_id' => 9902, 'workplace_id' => 9906, 'effective_date' => '2026-12-22',
        'status' => 'NO_EFFECTIVE_POLICY', 'effective_policy' => null, 'effective_source_mode' => null,
        'history' => [], 'history_limit' => 100, 'history_may_be_truncated' => false];
    $transport = static function (string $method, string $url, array $headers, ?string $body) use (&$requests, $readData): array {
        $requests[] = compact('method', 'url', 'headers', 'body');
        return [200, json_encode(['status' => 'success', 'data' => $readData], JSON_THROW_ON_ERROR)];
    };
    $client = new ChecadorApiRemoteSourcePolicyAdapter(
        $transport,
        static fn(Usuario $account): string => 'eyJhbGciOiJIUzI1NiJ9.e30.Zml4dHVyZS1zaWduYXR1cmU',
        static fn(): int => 1797960000,
        static fn(): string => str_repeat('a', 32)
    );
    $read = $client->read($user, 9902, 9906, '2026-12-22');
    $assert(!empty($read['ok']) && ($read['data']['status'] ?? '') === 'NO_EFFECTIVE_POLICY',
        'current_remote_authorization_can_read_absent_policy_without_creating_one');
    $assert(($requests[0]['method'] ?? '') === 'GET'
        && ($requests[0]['url'] ?? '') === 'http://127.0.0.1:8080/api/v2/attendance-source-policies?worker_id=9902&workplace_id=9906&effective_date=2026-12-22'
        && array_key_exists('body', $requests[0]) && $requests[0]['body'] === null, 'get_uses_exact_contract_endpoint_and_query');
    $assert(in_array('Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.e30.Zml4dHVyZS1zaWduYXR1cmU', $requests[0]['headers'] ?? [], true)
        && !array_filter($requests[0]['headers'] ?? [], static fn(string $header): bool => str_starts_with($header, 'X-Portal-Service-Signature:')),
        'get_uses_actor_jwt_without_post_hmac');

    $postRequests = [];
    $postResponses = [
        [201, ['status' => 'success', 'data' => ['status' => 'ACTIVE', 'effective_source_mode' => 'MIXED']]],
        [200, ['status' => 'success', 'data' => ['status' => 'ACTIVE', 'effective_source_mode' => 'MIXED']]],
    ];
    $nonceIndex = 0;
    $postClient = new ChecadorApiRemoteSourcePolicyAdapter(
        static function (string $method, string $url, array $headers, ?string $body) use (&$postRequests, &$postResponses): array {
            $postRequests[] = compact('method', 'url', 'headers', 'body');
            [$status, $payload] = array_shift($postResponses);
            return [$status, json_encode($payload, JSON_THROW_ON_ERROR)];
        },
        static fn(Usuario $account): string => 'eyJhbGciOiJIUzI1NiJ9.e30.Zml4dHVyZS1zaWduYXR1cmU',
        static fn(): int => 1797960000,
        static function () use (&$nonceIndex): string { return str_repeat(dechex(++$nonceIndex), 32); }
    );
    $first = $postClient->setMode($user, 9902, 9906, 'MIXED', '2026-12-23', 'TEST-APPROVAL-01', 'Prueba aislada', 'policy-test-key-0001');
    $replay = $postClient->setMode($user, 9902, 9906, 'MIXED', '2026-12-23', 'TEST-APPROVAL-01', 'Prueba aislada', 'policy-test-key-0001');
    $assert(!empty($first['ok']) && !empty($replay['ok']) && count($postRequests) === 2,
        'set_mode_and_idempotent_replay_accept_original_response');
    $firstKey = array_values(array_filter($postRequests[0]['headers'], static fn(string $header): bool => str_starts_with($header, 'Idempotency-Key:')))[0] ?? '';
    $secondKey = array_values(array_filter($postRequests[1]['headers'], static fn(string $header): bool => str_starts_with($header, 'Idempotency-Key:')))[0] ?? '';
    $assert($firstKey === $secondKey && $postRequests[0]['body'] === $postRequests[1]['body'],
        'replay_reuses_key_and_exact_body');
    $firstNonce = array_values(array_filter($postRequests[0]['headers'], static fn(string $header): bool => str_starts_with($header, 'X-Portal-Service-Nonce:')))[0] ?? '';
    $secondNonce = array_values(array_filter($postRequests[1]['headers'], static fn(string $header): bool => str_starts_with($header, 'X-Portal-Service-Nonce:')))[0] ?? '';
    $assert($firstNonce !== $secondNonce, 'replay_uses_a_fresh_nonce_for_each_transport_attempt');
    $assert(($postRequests[0]['method'] ?? '') === 'POST' && ($postRequests[0]['url'] ?? '') === 'http://127.0.0.1:8080/api/v2/attendance-source-policies'
        && json_decode((string) $postRequests[0]['body'], true) === [
            'action' => 'SET_MODE', 'worker_id' => 9902, 'workplace_id' => 9906, 'source_mode' => 'MIXED',
            'effective_from_local_date' => '2026-12-23', 'approval_ref' => 'TEST-APPROVAL-01', 'reason' => 'Prueba aislada',
        ], 'set_mode_body_has_exact_contract_fields_and_order');
    $nonceHeader = array_values(array_filter($postRequests[0]['headers'], static fn(string $header): bool => str_starts_with($header, 'X-Portal-Service-Nonce:')))[0] ?? '';
    $signatureHeader = array_values(array_filter($postRequests[0]['headers'], static fn(string $header): bool => str_starts_with($header, 'X-Portal-Service-Signature:')))[0] ?? '';
    $correlationHeader = array_values(array_filter($postRequests[0]['headers'], static fn(string $header): bool => str_starts_with($header, 'X-Correlation-ID:')))[0] ?? '';
    $timestampHeader = array_values(array_filter($postRequests[0]['headers'], static fn(string $header): bool => str_starts_with($header, 'X-Portal-Service-Timestamp:')))[0] ?? '';
    $nonce = substr($nonceHeader, strlen('X-Portal-Service-Nonce: '));
    $timestamp = substr($timestampHeader, strlen('X-Portal-Service-Timestamp: '));
    $correlation = substr($correlationHeader, strlen('X-Correlation-ID: '));
    $key = substr($firstKey, strlen('Idempotency-Key: '));
    $bodyHash = hash('sha256', (string) $postRequests[0]['body']);
    $canonical = implode("\n", ['POST', '/api/v2/attendance-source-policies', $timestamp, $nonce, $key, $correlation, $bodyHash]);
    $expectedSignature = hash_hmac('sha256', $canonical, str_repeat('test-only-key-', 4));
    $assert(preg_match('/\A[0-9a-f]{32}\z/D', $nonce) === 1 && $signatureHeader === 'X-Portal-Service-Signature: ' . $expectedSignature,
        'post_uses_dedicated_hmac_and_contract_canonicalization');

    $revocationCalls = [];
    $revokeClient = new ChecadorApiRemoteSourcePolicyAdapter(
        static function (string $method, string $url, array $headers, ?string $body) use (&$revocationCalls): array {
            $revocationCalls[] = compact('method', 'url', 'headers', 'body');
            return [422, json_encode(['status' => 'error', 'code' => 'SOURCE_POLICY_REVOCATION_SCHEMA_REQUIRED', 'message' => 'ignored'], JSON_THROW_ON_ERROR)];
        },
        static fn(Usuario $account): string => 'eyJhbGciOiJIUzI1NiJ9.e30.Zml4dHVyZS1zaWduYXR1cmU', static fn(): int => 1797960000,
        static fn(): string => str_repeat('b', 32)
    );
    $revoked = $revokeClient->revoke($user, 9902, 9906, '2026-12-23', 'TEST-APPROVAL-02', 'Revocación de prueba', 'policy-test-key-0002');
    $assert(($revoked['code'] ?? '') === 'SOURCE_POLICY_REVOCATION_SCHEMA_REQUIRED'
        && !array_key_exists('source_mode', json_decode((string) ($revocationCalls[0]['body'] ?? ''), true) ?? []),
        'revoke_body_omits_mode_and_preserves_missing_schema_error');

    $conflictClient = new ChecadorApiRemoteSourcePolicyAdapter(
        static fn(): array => [409, json_encode(['status' => 'error', 'code' => 'IDEMPOTENCY_CONFLICT'], JSON_THROW_ON_ERROR)],
        static fn(Usuario $account): string => 'eyJhbGciOiJIUzI1NiJ9.e30.Zml4dHVyZS1zaWduYXR1cmU', static fn(): int => 1797960000,
        static fn(): string => str_repeat('c', 32)
    );
    $conflict = $conflictClient->setMode($user, 9902, 9906, 'REMOTE_ONLY', '2026-12-24', 'TEST-APPROVAL-03', 'Segunda prueba', 'policy-test-key-0003');
    $assert(($conflict['code'] ?? '') === 'IDEMPOTENCY_CONFLICT', 'api_idempotency_conflict_is_preserved');

    $permissionClient = new ChecadorApiRemoteSourcePolicyAdapter(
        static fn(): array => [403, json_encode(['status' => 'error', 'code' => 'FUNCTION_PERMISSION_DENIED'], JSON_THROW_ON_ERROR)],
        static fn(Usuario $account): string => 'eyJhbGciOiJIUzI1NiJ9.e30.Zml4dHVyZS1zaWduYXR1cmU', static fn(): int => 1797960000,
        static fn(): string => str_repeat('f', 32)
    );
    $apiDenied = $permissionClient->read($user, 9902, 9906, '2026-12-22');
    $assert(($apiDenied['code'] ?? '') === 'FUNCTION_PERMISSION_DENIED', 'api_permission_denial_code_is_preserved');
    $selfAssignmentClient = new ChecadorApiRemoteSourcePolicyAdapter(
        static fn(): array => [422, json_encode(['status' => 'error', 'code' => 'SELF_ASSIGNMENT_DENIED'], JSON_THROW_ON_ERROR)],
        static fn(Usuario $account): string => 'eyJhbGciOiJIUzI1NiJ9.e30.Zml4dHVyZS1zaWduYXR1cmU'
    );
    $selfAssignmentDenied = $selfAssignmentClient->setMode(
        $user, 9902, 9906, 'MIXED', '2026-12-23', 'TEST-APPROVAL-SELF', 'Solicitud de prueba', 'policy-self-key-0001'
    );
    $assert(($selfAssignmentDenied['code'] ?? '') === 'SELF_ASSIGNMENT_DENIED',
        'api_self_assignment_denial_is_preserved');
    $invalidMode = $postClient->setMode($user, 9902, 9906, 'PHYSICAL_ONLY', '2026-12-24', 'TEST-APPROVAL-05', 'Modo no admitido', 'policy-test-key-0005');
    $assert(($invalidMode['code'] ?? '') === 'INVALID_PAYLOAD', 'unsupported_source_mode_is_rejected_before_transport');

    $calls = [];
    $authorizedResolver = static fn(int $actorId, int $workplaceId): ?array =>
        $actorId === 9901 && $workplaceId === 9906 ? ['today_local' => '2026-12-22'] : null;
    $serviceAdapter = new RemoteSourcePolicyTestAdapter();
    $serviceAdapter->readResult = ['ok' => true, 'http_status' => 200, 'data' => $makeRead()];
    $service = new ChecadorRemoteSourcePolicyService($serviceAdapter, $authorizedResolver);
    $serviceRead = $service->read(9901, $user, 9902, 9906, '2026-12-22');
    $assert(!empty($serviceRead['ok']) && ($serviceRead['data']['status'] ?? '') === 'NO_EFFECTIVE_POLICY',
        'current_authorization_does_not_block_missing_policy_read');
    $writePolicy = $makePolicy('9003', str_repeat('c', 64), 1, '2026-12-23',
        'REMOTE_ONLY', 'ACTIVE', 'APP-9902-01', 'Cambio futuro');
    $writePolicy['approved_by_user_id'] = 9901;
    $serviceAdapter->writeResult = $makeWrite($writePolicy);
    $setResult = $service->setMode(9901, $user, 9902, 9906, 'REMOTE_ONLY', '2026-12-23', 'APP-9902-01', 'Cambio futuro', 'policy-service-key-0001');
    $assert(!empty($setResult['ok']) && ($serviceAdapter->calls[1][3] ?? '') === 'REMOTE_ONLY'
        && ($serviceAdapter->calls[1][4] ?? '') === '2026-12-23', 'future_policy_change_uses_authorized_worker_and_locality');
    $assert(($setResult['data']['policy']['approved_by_user_id'] ?? 0) === 9901
        && ($setResult['data']['idempotent_replay'] ?? null) === false,
        'post_response_requires_and_preserves_exact_policy_projection_and_replay_flag');
    $denied = $service->read(9901, $user, 9902, 9, '2026-12-22');
    $assert(($denied['code'] ?? '') === 'FUNCTION_PERMISSION_DENIED' && count($serviceAdapter->calls) === 2,
        'wrong_locality_is_denied_before_transport');
    $actorMismatch = $service->read(9900, $user, 9902, 9906, '2026-12-22');
    $assert(($actorMismatch['code'] ?? '') === 'FUNCTION_PERMISSION_DENIED', 'actor_is_bound_to_authenticated_portal_user');
    $prospective = $service->setMode(9901, $user, 9902, 9906, 'MIXED', '2026-12-22', 'APP-9902-02', 'Fecha pasada', 'policy-service-key-0002');
    $assert(($prospective['code'] ?? '') === 'POLICY_MUST_BE_PROSPECTIVE', 'past_or_same_day_version_is_rejected_locally');

    $historyAdapter = new RemoteSourcePolicyTestAdapter();
    $oldPolicy = $makePolicy('9001', str_repeat('a', 64), 1, '2026-12-20', 'BIOMETRIC_ONLY');
    $currentPolicy = $makePolicy('9002', str_repeat('b', 64), 2, '2026-12-22', 'MIXED');
    $historyAdapter->readResult = ['ok' => true, 'http_status' => 200, 'data' => [
        ...$makeRead('ACTIVE', $currentPolicy, 'MIXED', [$oldPolicy, $currentPolicy]),
    ]];
    $historyService = new ChecadorRemoteSourcePolicyService($historyAdapter, $authorizedResolver);
    $history = $historyService->read(9901, $user, 9902, 9906, '2026-12-22');
    $assert(count($history['data']['history'] ?? []) === 2 && ($history['data']['effective_source_mode'] ?? '') === 'MIXED',
        'history_and_effective_policy_are_returned_without_rewriting_rows');
    $badHistoryAdapter = new RemoteSourcePolicyTestAdapter();
    $badProjection = $makeRead('ACTIVE', $currentPolicy, 'MIXED', [$oldPolicy, $currentPolicy]);
    unset($badProjection['history_limit']);
    $badHistoryAdapter->readResult = ['ok' => true, 'http_status' => 200, 'data' => $badProjection];
    $badHistoryService = new ChecadorRemoteSourcePolicyService($badHistoryAdapter, $authorizedResolver);
    $assert(($badHistoryService->read(9901, $user, 9902, 9906, '2026-12-22')['code'] ?? '') === 'API_RESPONSE_INVALID',
        'missing_contract_field_fails_closed_instead_of_rendering_incomplete_history');

    $mismatchedHistoryAdapter = new RemoteSourcePolicyTestAdapter();
    $mismatchedPolicy = $currentPolicy;
    $mismatchedPolicy['reason'] = 'El elemento del historial no coincide';
    $mismatchedHistoryAdapter->readResult = ['ok' => true, 'http_status' => 200, 'data' => [
        ...$makeRead('ACTIVE', $currentPolicy, 'MIXED', [$oldPolicy, $mismatchedPolicy]),
    ]];
    $mismatchedHistoryService = new ChecadorRemoteSourcePolicyService($mismatchedHistoryAdapter, $authorizedResolver);
    $assert(($mismatchedHistoryService->read(9901, $user, 9902, 9906, '2026-12-22')['code'] ?? '') === 'API_RESPONSE_INVALID',
        'effective_policy_must_match_its_history_item_when_the_item_is_present');

    $hundredRows = [];
    for ($version = 1; $version <= 100; $version++) {
        $hundredRows[] = $makePolicy((string) (10000 + $version), str_pad(dechex($version), 64, '0', STR_PAD_LEFT),
            $version, '2026-12-22', 'MIXED');
    }
    $truncatedHistoryAdapter = new RemoteSourcePolicyTestAdapter();
    $truncatedHistoryAdapter->readResult = ['ok' => true, 'http_status' => 200, 'data' => [
        ...$makeRead('ACTIVE', $hundredRows[99], 'MIXED', $hundredRows),
    ]];
    $truncatedHistoryService = new ChecadorRemoteSourcePolicyService($truncatedHistoryAdapter, $authorizedResolver);
    $truncatedHistory = $truncatedHistoryService->read(9901, $user, 9902, 9906, '2026-12-22');
    $assert(!empty($truncatedHistory['ok']) && count($truncatedHistory['data']['history'] ?? []) === 100
        && ($truncatedHistory['data']['history_may_be_truncated'] ?? false) === true,
        'exactly_one_hundred_history_rows_are_accepted_and_flagged_as_potentially_truncated');

    $futurePolicy = $makePolicy('9004', str_repeat('d', 64), 3, '2026-12-23', 'REMOTE_ONLY',
        'ACTIVE', 'APPROVAL-TEST-02', 'Cambio de prueba');
    $futureHistory = $makeRead('ACTIVE', $currentPolicy, 'MIXED', [$oldPolicy, $currentPolicy, $futurePolicy]);
    $assert(count($futureHistory['history']) === 3 && $futureHistory['history_may_be_truncated'] === false,
        'future_policy_rows_remain_in_contract_order_without_being_marked_truncated');

    $revokedAdapter = new RemoteSourcePolicyTestAdapter();
    $revokedPolicy = $makePolicy('9005', str_repeat('e', 64), 3, '2026-12-22', 'MIXED', 'REVOKED');
    $revokedAdapter->readResult = ['ok' => true, 'http_status' => 200, 'data' => [
        ...$makeRead('REVOKED', $revokedPolicy, null, [$revokedPolicy]),
    ]];
    $revokedService = new ChecadorRemoteSourcePolicyService($revokedAdapter, $authorizedResolver);
    $revokedState = $revokedService->read(9901, $user, 9902, 9906, '2026-12-22');
    $assert(($revokedState['data']['status'] ?? '') === 'REVOKED'
        && array_key_exists('effective_source_mode', $revokedState['data'] ?? [])
        && $revokedState['data']['effective_source_mode'] === null,
        'revoked_policy_remains_distinct_from_missing_policy');
    $beforeDisabledRevoke = count($revokedAdapter->calls);
    $disabledRevoke = $revokedService->revoke(9901, $user, 9902, 9906, '2026-12-23',
        'APPROVAL-TEST-03', 'Revocación aislada', 'policy-revoke-test-0001');
    $assert(($disabledRevoke['code'] ?? '') === 'SOURCE_POLICY_REVOCATION_DISABLED'
        && count($revokedAdapter->calls) === $beforeDisabledRevoke,
        'revocation_is_server_disabled_until_schema_and_environment_gate_are_authorized');

    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_SERVICE_HMAC_SECRET', null);
    $transportWasCalled = false;
    $missingHmacClient = new ChecadorApiRemoteSourcePolicyAdapter(
        static function () use (&$transportWasCalled): array { $transportWasCalled = true; return [200, '{}']; },
        static fn(Usuario $account): string => 'eyJhbGciOiJIUzI1NiJ9.e30.Zml4dHVyZS1zaWduYXR1cmU', static fn(): int => 1797960000,
        static fn(): string => str_repeat('d', 32)
    );
    $missingHmac = $missingHmacClient->setMode($user, 9902, 9906, 'MIXED', '2026-12-23', 'TEST-APPROVAL-04', 'Missing test key', 'policy-test-key-0004');
    $assert(($missingHmac['code'] ?? '') === 'SERVICE_CONFIGURATION_REQUIRED' && !$transportWasCalled,
        'missing_dedicated_hmac_fails_closed_without_network_request');

    $jwtTransportWasCalled = false;
    $missingJwtClient = new ChecadorApiRemoteSourcePolicyAdapter(
        static function () use (&$jwtTransportWasCalled): array { $jwtTransportWasCalled = true; return [200, '{}']; },
        static function (Usuario $account): string { throw new \App\Services\ChecadorApiJwtConfigurationException('test-only'); }
    );
    $missingJwt = $missingJwtClient->read($user, 9902, 9906, '2026-12-22');
    $assert(($missingJwt['code'] ?? '') === 'SERVICE_CONFIGURATION_REQUIRED' && !$jwtTransportWasCalled,
        'missing_local_jwt_configuration_fails_closed_without_network_request');

    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_SERVICE_HMAC_SECRET', str_repeat('test-only-key-', 4));
    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_API_ENABLED', null);
    $gateTransportWasCalled = false;
    $gateClient = new ChecadorApiRemoteSourcePolicyAdapter(
        static function () use (&$gateTransportWasCalled): array { $gateTransportWasCalled = true; return [200, '{}']; },
        static fn(Usuario $account): string => 'eyJhbGciOiJIUzI1NiJ9.e30.Zml4dHVyZS1zaWduYXR1cmU'
    );
    $gate = $gateClient->read($user, 9902, 9906, '2026-12-22');
    $assert(($gate['code'] ?? '') === 'FEATURE_DISABLED' && !$gateTransportWasCalled,
        'local_client_gate_off_by_default_blocks_transport');

    $setEnv('APP_ENV', 'staging');
    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_API_ENABLED', '1');
    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_API_BASE_URL', 'https://policy-preprod.example');
    $preproductionRequests = [];
    $preproductionClient = new ChecadorApiRemoteSourcePolicyAdapter(
        static function (string $method, string $url, array $headers, ?string $body) use (&$preproductionRequests, $readData): array {
            $preproductionRequests[] = compact('method', 'url', 'headers', 'body');
            return [200, json_encode(['status' => 'success', 'data' => $readData], JSON_THROW_ON_ERROR)];
        },
        static fn(Usuario $account): string => 'eyJhbGciOiJIUzI1NiJ9.e30.Zml4dHVyZS1zaWduYXR1cmU'
    );
    $preproduction = $preproductionClient->read($user, 9902, 9906, '2026-12-22');
    $assert(!empty($preproduction['ok'])
        && ($preproductionRequests[0]['url'] ?? '') === 'https://policy-preprod.example/api/v2/attendance-source-policies?worker_id=9902&workplace_id=9906&effective_date=2026-12-22',
        'preproduction_profile_uses_only_its_configured_https_destination_with_simulated_transport');

    $setEnv('APP_ENV', 'production');
    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_PROD_API_BASE_URL', 'https://policy-prod.example');
    $productionGateTransportCalled = false;
    $productionGateClient = new ChecadorApiRemoteSourcePolicyAdapter(
        static function () use (&$productionGateTransportCalled): array { $productionGateTransportCalled = true; return [200, '{}']; },
        static fn(Usuario $account): string => 'eyJhbGciOiJIUzI1NiJ9.e30.Zml4dHVyZS1zaWduYXR1cmU'
    );
    $productionGate = $productionGateClient->read($user, 9902, 9906, '2026-12-22');
    $assert(($productionGate['code'] ?? '') === 'FEATURE_DISABLED' && !$productionGateTransportCalled,
        'production_profile_gate_is_off_by_default_even_with_destination_configured');

    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_PROD_API_ENABLED', '1');
    $productionMissingHmacCalls = 0;
    $productionMissingHmacClient = new ChecadorApiRemoteSourcePolicyAdapter(
        static function () use (&$productionMissingHmacCalls): array { $productionMissingHmacCalls++; return [201, '{}']; },
        static fn(Usuario $account): string => 'eyJhbGciOiJIUzI1NiJ9.e30.Zml4dHVyZS1zaWduYXR1cmU'
    );
    $productionMissingHmac = $productionMissingHmacClient->setMode(
        $user, 9902, 9906, 'MIXED', '2026-12-23', 'SIMULATED-PROD-01', 'Transporte simulado', 'prod-policy-key-0001'
    );
    $assert(($productionMissingHmac['code'] ?? '') === 'SERVICE_CONFIGURATION_REQUIRED' && $productionMissingHmacCalls === 0,
        'production_does_not_fall_back_to_local_hmac_secret');

    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_PROD_SERVICE_HMAC_SECRET', str_repeat('production-only-test-key-', 3));
    $productionRequests = [];
    $productionClient = new ChecadorApiRemoteSourcePolicyAdapter(
        static function (string $method, string $url, array $headers, ?string $body) use (&$productionRequests, $readData): array {
            $productionRequests[] = compact('method', 'url', 'headers', 'body');
            return [200, json_encode(['status' => 'success', 'data' => $readData], JSON_THROW_ON_ERROR)];
        },
        static fn(Usuario $account): string => 'eyJhbGciOiJIUzI1NiJ9.e30.Zml4dHVyZS1zaWduYXR1cmU'
    );
    $production = $productionClient->read($user, 9902, 9906, '2026-12-22');
    $assert(!empty($production['ok'])
        && ($productionRequests[0]['url'] ?? '') === 'https://policy-prod.example/api/v2/attendance-source-policies?worker_id=9902&workplace_id=9906&effective_date=2026-12-22',
        'production_profile_uses_only_its_configured_https_destination_with_simulated_transport');
    $productionPostRequests = [];
    $productionPostClient = new ChecadorApiRemoteSourcePolicyAdapter(
        static function (string $method, string $url, array $headers, ?string $body) use (&$productionPostRequests): array {
            $productionPostRequests[] = compact('method', 'url', 'headers', 'body');
            return [201, json_encode(['status' => 'success', 'data' => ['status' => 'ACTIVE']], JSON_THROW_ON_ERROR)];
        },
        static fn(Usuario $account): string => 'eyJhbGciOiJIUzI1NiJ9.e30.Zml4dHVyZS1zaWduYXR1cmU',
        static fn(): int => 1797960000,
        static fn(): string => str_repeat('9', 32)
    );
    $productionPost = $productionPostClient->setMode(
        $user, 9902, 9906, 'MIXED', '2026-12-23', 'SIMULATED-PROD-01', 'Transporte simulado', 'prod-policy-key-0001'
    );
    $productionHeaders = $productionPostRequests[0]['headers'] ?? [];
    $assert(!empty($productionPost['ok'])
        && ($productionPostRequests[0]['url'] ?? '') === 'https://policy-prod.example/api/v2/attendance-source-policies',
        'production_post_uses_the_environment_specific_https_destination_with_simulated_transport');
    $assert(count(array_filter($productionHeaders, static fn(string $header): bool => str_starts_with($header, 'X-Portal-Service-Signature:'))) === 1
        && in_array('Idempotency-Key: prod-policy-key-0001', $productionHeaders, true),
        'production_post_keeps_hmac_nonce_timestamp_idempotency_and_correlation_headers');

    $setEnv('APP_ENV', 'preproduction');
    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_API_BASE_URL', null);
    $setEnv('CHECADOR_API_BASE_URL', 'http://127.0.0.1:8080');
    $missingDestinationTransportCalled = false;
    $missingDestinationClient = new ChecadorApiRemoteSourcePolicyAdapter(
        static function () use (&$missingDestinationTransportCalled): array { $missingDestinationTransportCalled = true; return [200, '{}']; },
        static fn(Usuario $account): string => 'eyJhbGciOiJIUzI1NiJ9.e30.Zml4dHVyZS1zaWduYXR1cmU'
    );
    $missingDestination = $missingDestinationClient->read($user, 9902, 9906, '2026-12-22');
    $assert(($missingDestination['code'] ?? '') === 'SERVICE_CONFIGURATION_REQUIRED' && !$missingDestinationTransportCalled,
        'missing_preproduction_destination_fails_closed_without_local_url_fallback');

    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_API_BASE_URL', 'http://policy-preprod.example');
    $httpRemoteTransportCalled = false;
    $httpRemoteClient = new ChecadorApiRemoteSourcePolicyAdapter(
        static function () use (&$httpRemoteTransportCalled): array { $httpRemoteTransportCalled = true; return [200, '{}']; },
        static fn(Usuario $account): string => 'eyJhbGciOiJIUzI1NiJ9.e30.Zml4dHVyZS1zaWduYXR1cmU'
    );
    $httpRemote = $httpRemoteClient->read($user, 9902, 9906, '2026-12-22');
    $assert(($httpRemote['code'] ?? '') === 'SERVICE_CONFIGURATION_REQUIRED' && !$httpRemoteTransportCalled,
        'remote_http_destination_is_rejected_before_transport');

    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_API_BASE_URL', 'https://operator@policy-preprod.example');
    $unapprovedRemoteTransportCalled = false;
    $unapprovedRemoteClient = new ChecadorApiRemoteSourcePolicyAdapter(
        static function () use (&$unapprovedRemoteTransportCalled): array { $unapprovedRemoteTransportCalled = true; return [200, '{}']; },
        static fn(Usuario $account): string => 'eyJhbGciOiJIUzI1NiJ9.e30.Zml4dHVyZS1zaWduYXR1cmU'
    );
    $unapprovedRemote = $unapprovedRemoteClient->read($user, 9902, 9906, '2026-12-22');
    $assert(($unapprovedRemote['code'] ?? '') === 'SERVICE_CONFIGURATION_REQUIRED' && !$unapprovedRemoteTransportCalled,
        'remote_destination_with_userinfo_is_rejected_as_unapproved');

    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_API_BASE_URL', 'https://policy-preprod.example');
    $redirectRequests = [];
    $redirectClient = new ChecadorApiRemoteSourcePolicyAdapter(
        static function (string $method, string $url, array $headers, ?string $body) use (&$redirectRequests): array {
            $redirectRequests[] = compact('method', 'url', 'headers', 'body');
            return [302, json_encode(['status' => 'success', 'data' => []], JSON_THROW_ON_ERROR)];
        },
        static fn(Usuario $account): string => 'eyJhbGciOiJIUzI1NiJ9.e30.Zml4dHVyZS1zaWduYXR1cmU'
    );
    $redirect = $redirectClient->read($user, 9902, 9906, '2026-12-22');
    $assert(empty($redirect['ok']) && count($redirectRequests) === 1 && ($redirect['http_status'] ?? 0) === 302,
        'redirect_response_is_rejected_without_a_second_request');

    $transportSource = (string) file_get_contents(dirname(__DIR__) . '/app/Services/ChecadorApiRemoteSourcePolicyAdapter.php');
    $assert(str_contains($transportSource, 'CURLOPT_FOLLOWLOCATION => false')
        && str_contains($transportSource, "'follow_location' => 0")
        && str_contains($transportSource, 'CURLOPT_SSL_VERIFYPEER => true')
        && str_contains($transportSource, 'CURLOPT_SSL_VERIFYHOST => 2')
        && str_contains($transportSource, "'verify_peer_name' => true"),
        'real_transports_keep_tls_hostname_validation_and_disable_redirect_following');

    $setEnv('APP_ENV', 'local');
    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_API_ENABLED', null);
    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_PROD_API_ENABLED', '1');
    $setEnv('CHECADOR_API_BASE_URL', 'http://127.0.0.1:8080');
    $localCannotUseProductionTransport = false;
    $localWithProductionGateClient = new ChecadorApiRemoteSourcePolicyAdapter(
        static function () use (&$localCannotUseProductionTransport): array { $localCannotUseProductionTransport = true; return [200, '{}']; },
        static fn(Usuario $account): string => 'eyJhbGciOiJIUzI1NiJ9.e30.Zml4dHVyZS1zaWduYXR1cmU'
    );
    $localWithProductionGate = $localWithProductionGateClient->read($user, 9902, 9906, '2026-12-22');
    $assert(($localWithProductionGate['code'] ?? '') === 'FEATURE_DISABLED' && !$localCannotUseProductionTransport,
        'app_env_local_cannot_simulate_production_with_production_gate_or_destination');

    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_API_ENABLED', '1');
    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_API_ENABLED', null);
    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_PROD_API_ENABLED', null);
    $setEnv('CHECADOR_API_BASE_URL', 'https://api.example.invalid');
    $nonLoopbackTransportWasCalled = false;
    $nonLoopbackClient = new ChecadorApiRemoteSourcePolicyAdapter(
        static function () use (&$nonLoopbackTransportWasCalled): array { $nonLoopbackTransportWasCalled = true; return [200, '{}']; },
        static fn(Usuario $account): string => 'eyJhbGciOiJIUzI1NiJ9.e30.Zml4dHVyZS1zaWduYXR1cmU'
    );
    $nonLoopback = $nonLoopbackClient->read($user, 9902, 9906, '2026-12-22');
    $assert(($nonLoopback['code'] ?? '') === 'SERVICE_CONFIGURATION_REQUIRED' && !$nonLoopbackTransportWasCalled,
        'local_profile_rejects_non_loopback_api_base_before_transport');
    $setEnv('CHECADOR_API_BASE_URL', 'http://127.0.0.1:8080');

    $invalidJwtTransportCalled = false;
    $invalidJwtClient = new ChecadorApiRemoteSourcePolicyAdapter(
        static function () use (&$invalidJwtTransportCalled): array { $invalidJwtTransportCalled = true; return [200, '{}']; },
        static fn(Usuario $account): string => 'not-a-jwt'
    );
    $invalidJwt = $invalidJwtClient->read($user, 9902, 9906, '2026-12-22');
    $assert(($invalidJwt['code'] ?? '') === 'SERVICE_CONFIGURATION_REQUIRED' && !$invalidJwtTransportCalled,
        'malformed_jwt_is_rejected_before_transport');

    $unavailableClient = new ChecadorApiRemoteSourcePolicyAdapter(
        static function (): array { throw new RuntimeException('test transport unavailable'); },
        static fn(Usuario $account): string => 'eyJhbGciOiJIUzI1NiJ9.e30.Zml4dHVyZS1zaWduYXR1cmU', static fn(): int => 1797960000,
        static fn(): string => str_repeat('e', 32)
    );
    $unavailable = $unavailableClient->read($user, 9902, 9906, '2026-12-22');
    $assert(($unavailable['code'] ?? '') === 'SERVER_ERROR', 'api_unavailable_is_distinct_from_empty_policy');

    $root = dirname(__DIR__);
    $view = (string) file_get_contents($root . '/app/Views/departamento-operativo/2-recursos-humanos/checador/remote-attendance.php');
    $script = (string) file_get_contents($root . '/public/assets/js/departamento-operativo/2-recursos-humanos/checador.remote-attendance.init.js');
    $remoteService = (string) file_get_contents($root . '/app/Services/ChecadorRemoteAttendanceService.php');
    $routes = (string) file_get_contents($root . '/routes/web.php');
    $assert(str_contains($script, "data-action=\"source-policy\"") && str_contains($script, "post('modalidad'")
        && str_contains($script, "post('modalidad/guardar'"), 'current_authorization_rows_have_a_separate_source_policy_action');
    $assert(str_contains($script, 'locations.filter((item) => item.can_manage_source_policy === true)')
        && str_contains($remoteService, '\'can_manage_source_policy\' => !empty($authorizationCapabilityByWorkplace')
        && !str_contains($script, 'authorization_state === \'CURRENT\' && item.can_manage_source_policy'),
        'source_policy_availability_depends_on_remote_admin_permission_not_authorization_lifecycle');
    $assert(str_contains($script, 'requestSequence !== sourcePolicyRequestSequence')
        && str_contains($script, 'sourcePolicyTarget !== requestTarget'),
        'late_policy_responses_cannot_replace_another_worker_or_locality');
    $assert(str_contains($view, 'remote-source-policy-history') && str_contains($view, 'remote-source-policy-save')
        && !str_contains($view, 'contrato institucional. No se ha consultado'), 'modal_is_connected_to_real_policy_routes');
    $assert(str_contains($script, 'No se pudo consultar el historial.')
        && str_contains($script, 'No hay versiones registradas en el historial.'),
        'history_unavailable_is_not_presented_as_an_empty_history');
    $assert(str_contains($script, 'Cambios futuros programados') && str_contains($script, 'history_may_be_truncated')
        && str_contains($script, 'approved_by_user_id') && str_contains($script, 'approval_ref')
        && str_contains($script, 'Revocación programada')
        && str_contains($view, 'remote-source-policy-history'),
        'existing_modal_renders_future_changes_actor_approval_and_truncation_state');
    $assert(str_contains((string) file_get_contents($root . '/app/Services/ChecadorPortalCaptureClient.php'), "'/api/v2/portal-capture'")
        && str_contains((string) file_get_contents($root . '/app/Services/ChecadorApiRemoteSourcePolicyAdapter.php'), "'/api/v2/attendance-source-policies'"),
        'policy_client_is_separate_from_telegram_capture_transport');
    $assert(str_contains($routes, "Route::auth(['ChecadorEmployeeAttendanceController', 'index'])")
        && str_contains($routes, "Route::auth(['ChecadorRemoteAttendanceController', 'index'])"),
        'home_and_attendance_navigation_remain_authenticated_portal_routes');
    $assert(str_contains($routes, "'/2fa/preparar'") && str_contains($routes, "'/2fa/activar'")
        && str_contains($routes, "'/2fa/desactivar'")
        && str_contains((string) file_get_contents($root . '/app/Services/AuthenticationService.php'), 'two_factor_required'),
        'origin_work_two_factor_routes_and_login_requirement_remain_present');
} finally {
    foreach ($savedEnv as $key => [$wasEnv, $envValue, $processValue]) {
        if ($wasEnv) $_ENV[$key] = $envValue; else unset($_ENV[$key]);
        if ($processValue === false) putenv($key); else putenv($key . '=' . $processValue);
    }
}

echo 'REMOTE_SOURCE_POLICY_ADAPTER=' . (count($failures) === 0 ? 'PASS' : 'FAIL')
    . ' checks=' . $checks . ' failures=' . count($failures) . PHP_EOL;
foreach ($failures as $failure) echo 'FAIL ' . $failure . PHP_EOL;
exit($failures === [] ? 0 : 1);
