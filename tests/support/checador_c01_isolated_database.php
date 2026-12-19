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
    $socketOnly = getenv('CHECADOR_C01_SOCKET_ONLY') === '1';
    if ($expectedDataDir === '' || $expectedSocket === ''
        || (!$socketOnly && $expectedDatabase !== 'checador_c01_isolated')
        || ($socketOnly && $expectedDatabase === '')) {
        return ['ok' => false, 'error' => 'isolation_identity_missing'];
    }
    try {
        foreach (['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'] as $key) {
            $_ENV[$key] = (string) (getenv($key) ?: '');
        }
        Database::initialize();
        // This runner's MariaDB has networking disabled. Database::initialize()
        // intentionally does not expose a socket setting, so attach the
        // disposable socket explicitly to the default test connection.
        Capsule::connection('default')->setPdo(new \PDO(
            'mysql:unix_socket=' . $expectedSocket . ';dbname=' . $expectedDatabase . ';charset=utf8mb4',
            (string) (getenv('DB_USERNAME') ?: ''),
            (string) (getenv('DB_PASSWORD') ?: ''),
            [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_OBJ,
                \PDO::ATTR_EMULATE_PREPARES => false,
            ]
        ));
        $identity = Capsule::connection('default')->selectOne('SELECT @@datadir AS data_dir, @@socket AS socket_path, @@skip_networking AS skip_networking, @@port AS port, @@bind_address AS bind_address, DATABASE() AS database_name');
        $networkBoundaryMatches = $socketOnly
            ? (int) ($identity->skip_networking ?? 0) === 1 && (int) ($identity->port ?? -1) === 0
            : (int) ($identity->skip_networking ?? 0) === 0 && (int) ($identity->port ?? 0) === $expectedPort
                && (string) ($identity->bind_address ?? '') === '127.0.0.1';
        if (rtrim((string) ($identity->data_dir ?? ''), DIRECTORY_SEPARATOR) !== rtrim($expectedDataDir, DIRECTORY_SEPARATOR)
            || (string) ($identity->socket_path ?? '') !== $expectedSocket
            || !$networkBoundaryMatches
            || (string) ($identity->database_name ?? '') !== $expectedDatabase) {
            return ['ok' => false, 'error' => 'isolation_identity_mismatch', 'data_dir_ok' => rtrim((string) ($identity->data_dir ?? ''), DIRECTORY_SEPARATOR) === rtrim($expectedDataDir, DIRECTORY_SEPARATOR),
                'socket_ok' => (string) ($identity->socket_path ?? '') === $expectedSocket,
                'network_ok' => $networkBoundaryMatches,
                'port_ok' => (int) ($identity->port ?? 0) === $expectedPort,
                'database_ok' => (string) ($identity->database_name ?? '') === $expectedDatabase];
        }
        return ['ok' => true];
    } catch (Throwable $exception) {
        return [
            'ok' => false,
            'error' => 'isolated_connection_failed',
            'exception_class' => get_class($exception),
            'exception_code' => (string) $exception->getCode(),
            'exception_message' => substr($exception->getMessage(), 0, 240),
            'socket_exists' => file_exists($expectedSocket),
            'socket_file_type' => @filetype($expectedSocket) ?: 'unavailable',
        ];
    }
}
