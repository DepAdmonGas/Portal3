<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Capsule\Manager as Capsule;
use RuntimeException;

/**
 * Shared transactional lock for Checador access decisions and the Portal3 ACL
 * writers that can change the Recursos Humanos/Checador permission graph.
 *
 * This is deliberately an existing-catalog row lock: it needs no migration,
 * survives an empty grant table, and is shared by publication and application
 * writers. External SQL writers still have to follow the documented protocol.
 */
final class ChecadorAclSerializationService
{
    private const PARENT_KEY = 'recursos-humanos';

    /** Lock the one active Checador parent or fail closed. Call inside a tx. */
    public static function lockForPublication(): int
    {
        self::assertTransaction();
        $rows = Capsule::table('modulos_dpto_operativo')
            ->where('clave', self::PARENT_KEY)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'activo']);

        if ($rows->count() !== 1 || (int) $rows->first()->activo !== 1) {
            throw new RuntimeException('checador_acl_coordination_unavailable');
        }

        return (int) $rows->first()->id;
    }

    /**
     * Lock the shared Checador parent before any ACL mutation read or write.
     * Other module ACL edits intentionally share this coarse admin lock; if
     * the Checador parent does not exist, publication already fails closed.
     * Duplicate roots are all locked in deterministic primary-key order.
     *
     * @return list<int>
     */
    public static function lockForAclMutation(): array
    {
        self::assertTransaction();
        return Capsule::table('modulos_dpto_operativo')
            ->where('clave', self::PARENT_KEY)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id')
            ->map(static fn($id): int => (int) $id)
            ->all();
    }

    /** Lock the same row when an access decision is made in a write tx. */
    public static function lockForTransactionalAuthorization(): void
    {
        if (Capsule::connection()->transactionLevel() < 1) {
            return;
        }
        self::lockForPublication();
    }

    private static function assertTransaction(): void
    {
        if (Capsule::connection()->transactionLevel() < 1) {
            throw new RuntimeException('checador_acl_lock_requires_transaction');
        }
    }
}
