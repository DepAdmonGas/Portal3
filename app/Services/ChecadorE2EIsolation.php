<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Capsule\Manager as Capsule;
use Throwable;

/** Attest a disposable local MariaDB before allowing the explicit E2E profile. */
final class ChecadorE2EIsolation
{
    /** Permit disposable integration writes only after the active DB proves its isolation. */
    public static function currentConnectionVerified(): bool
    {
        try {
            $row = Capsule::connection('default')->selectOne(
                'SELECT DATABASE() AS db, @@socket AS socket, @@port AS port, '
                . '@@skip_networking AS skip_networking, @@datadir AS datadir, @@pid_file AS pid_file, '
                . 'CURRENT_USER() AS principal'
            );
            if ($row === null) return false;
            $values = (array) $row;
            return self::verify($values, (string) ($values['socket'] ?? ''));
        } catch (Throwable) {
            return false;
        }
    }

    public static function verify(array $row, string $socket): bool
    {
        if (getenv('CHECADOR_E2E_ISOLATED') !== '1' || getenv('APP_ENV') !== 'test'
            || !preg_match('~\A/tmp/checador-batch-validation-[A-Za-z0-9]+/mysql\.sock\z~D', $socket)
            || is_link($socket) || !function_exists('posix_geteuid')) return false;
        $root = dirname($socket);
        $stat = @stat($root);
        if (realpath($root) !== $root || !$stat || $stat['uid'] !== posix_geteuid()
            || ($stat['mode'] & 0077) !== 0 || @filetype($socket) !== 'socket'
            || @fileowner($socket) !== posix_geteuid()) return false;
        if (($row['db'] ?? '') !== 'checador_batch_isolated_v1'
            || ($row['socket'] ?? '') !== $socket || (int)($row['port'] ?? -1) !== 0
            || (int)($row['skip_networking'] ?? 0) !== 1
            || realpath((string)($row['datadir'] ?? '')) !== $root.'/data'
            || realpath(dirname((string)($row['pid_file'] ?? ''))) !== $root
            || empty($row['principal'])) return false;
        $pidFile = (string)$row['pid_file'];
        if (is_link($pidFile) || !is_file($pidFile) || fileowner($pidFile) !== posix_geteuid()) return false;
        $pid = (int)trim((string)@file_get_contents($pidFile));
        if ($pid < 2 || @fileowner('/proc/'.$pid) !== posix_geteuid()) return false;
        $cmd = str_replace("\0", ' ', (string)@file_get_contents('/proc/'.$pid.'/cmdline'));
        return str_contains($cmd, '--datadir='.$root.'/data')
            && str_contains($cmd, '--socket='.$socket)
            && preg_match('/(?:^|\s)--skip-networking(?:=1)?(?:\s|$)/', $cmd) === 1
            && preg_match('/(?:^|\s)--port=0(?:\s|$)/', $cmd) === 1;
    }
}
