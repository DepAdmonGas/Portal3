<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Usuario;

/** Local application boundary for the institution-owned attendance-source policy. */
interface ChecadorRemoteSourcePolicyAdapter
{
    /** Read the persisted effective policy and its bounded history. */
    public function read(Usuario $user, int $workerId, int $workplaceId, string $effectiveDate): array;

    /** Append a policy version through the institution-owned writer. */
    public function setMode(
        Usuario $user,
        int $workerId,
        int $workplaceId,
        string $sourceMode,
        string $effectiveDate,
        string $approvalRef,
        string $reason,
        string $idempotencyKey
    ): array;

    /** Revoke a policy version through the institution-owned writer. */
    public function revoke(
        Usuario $user,
        int $workerId,
        int $workplaceId,
        string $effectiveDate,
        string $approvalRef,
        string $reason,
        string $idempotencyKey
    ): array;
}
