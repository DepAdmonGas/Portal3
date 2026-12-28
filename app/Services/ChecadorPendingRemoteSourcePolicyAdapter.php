<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Usuario;

/** Explicit fail-closed adapter for installations where the source-policy endpoint is not provisioned. */
final class ChecadorPendingRemoteSourcePolicyAdapter implements ChecadorRemoteSourcePolicyAdapter
{
    public function read(Usuario $user, int $workerId, int $workplaceId, string $effectiveDate): array
    {
        return self::pending();
    }

    public function setMode(
        Usuario $user,
        int $workerId,
        int $workplaceId,
        string $sourceMode,
        string $effectiveDate,
        string $approvalRef,
        string $reason,
        string $idempotencyKey
    ): array
    {
        return self::pending();
    }

    public function revoke(
        Usuario $user,
        int $workerId,
        int $workplaceId,
        string $effectiveDate,
        string $approvalRef,
        string $reason,
        string $idempotencyKey
    ): array
    {
        return self::pending();
    }

    private static function pending(): array
    {
        return [
            'ok' => false,
            'http_status' => 503,
            'code' => 'FEATURE_DISABLED',
        ];
    }
}
