<?php

declare(strict_types=1);

namespace App\Services;

/** Separates the institutional M06 writer gate from disposable E2E isolation. */
final class ChecadorAdministrativeIncidenceWriterGate
{
    /**
     * M06 operational writes are available only in the configured production
     * runtime after the approved API source cutover. Isolated E2E has its own
     * strict MariaDB attestation and never relies on APP_ENV alone.
     */
    public static function allowsWrites(): bool
    {
        if (ChecadorE2EIsolation::currentConnectionVerified()) return true;

        $environment = strtolower(trim((string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: '')));
        return in_array($environment, ['preprod', 'preproduction', 'prod', 'production'], true)
            && !ChecadorDailyReadService::demoModeEnabled();
    }
}
