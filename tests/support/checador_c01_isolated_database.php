<?php

declare(strict_types=1);

use App\Core\Database;
use Illuminate\Database\Capsule\Manager as Capsule;

function checadorC01InitializeIsolatedDatabase(): array
{
    $expectedDataDir = (string) (getenv('CHECADOR_C01_DATA_DIR') ?: '');
    $expectedSocket = (string) (getenv('CHECADOR_C01_SOCKET') ?: '');
    $expectedPort = (int) (getenv('CHECADOR_C01_PORT') ?: 0);
    $expectedDatabase = (string) (getenv('DB_DATABASE') ?: '');
    if ($expectedDataDir === '' || $expectedSocket === '' || $expectedDatabase !== 'checador_c01_isolated') {
        return ['ok' => false, 'error' => 'isolation_identity_missing'];
    }
    try {
        foreach (['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'] as $key) {
            $_ENV[$key] = (string) (getenv($key) ?: '');
        }
        Database::initialize();
        $identity = Capsule::connection('default')->selectOne('SELECT @@datadir AS data_dir, @@socket AS socket_path, @@skip_networking AS skip_networking, @@port AS port, @@bind_address AS bind_address, DATABASE() AS database_name');
        if (rtrim((string) ($identity->data_dir ?? ''), DIRECTORY_SEPARATOR) !== rtrim($expectedDataDir, DIRECTORY_SEPARATOR)
            || (string) ($identity->socket_path ?? '') !== $expectedSocket
            || (int) ($identity->skip_networking ?? 0) !== 0
            || (int) ($identity->port ?? 0) !== $expectedPort
            || (string) ($identity->bind_address ?? '') !== '127.0.0.1'
            || (string) ($identity->database_name ?? '') !== $expectedDatabase) {
            return ['ok' => false, 'error' => 'isolation_identity_mismatch', 'data_dir_ok' => rtrim((string) ($identity->data_dir ?? ''), DIRECTORY_SEPARATOR) === rtrim($expectedDataDir, DIRECTORY_SEPARATOR),
                'socket_ok' => (string) ($identity->socket_path ?? '') === $expectedSocket,
                'network_ok' => (int) ($identity->skip_networking ?? 0) === 0 && (string) ($identity->bind_address ?? '') === '127.0.0.1',
                'port_ok' => (int) ($identity->port ?? 0) === $expectedPort,
                'database_ok' => (string) ($identity->database_name ?? '') === $expectedDatabase];
        }
        return ['ok' => true];
    } catch (Throwable) {
        return ['ok' => false, 'error' => 'isolated_connection_failed'];
    }
}
