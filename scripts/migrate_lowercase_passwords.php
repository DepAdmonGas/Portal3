<?php

declare(strict_types=1);

use App\Core\Database;
use App\Core\PasswordService;
use Illuminate\Database\Capsule\Manager as Capsule;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// La simulación es el modo predeterminado. --limit permite un lote piloto.
$options = getopt('', ['dry-run', 'apply', 'limit:', 'expect-database:'], $argumentIndex);
$apply = isset($options['apply']);
$expectedDatabase = $options['expect-database'] ?? null;
$limit = array_key_exists('limit', $options)
    ? filter_var($options['limit'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : null;
$recognizedArguments = count($options);
if ($argumentIndex !== $argc || $recognizedArguments !== $argc - 1 || $limit === false
    || !is_string($expectedDatabase) || trim($expectedDatabase) === ''
    || ($apply && isset($options['dry-run']))) {
    fwrite(STDERR, 'Uso: php scripts/migrate_lowercase_passwords.php --expect-database=NOMBRE [--dry-run | --apply] [--limit=N]' . PHP_EOL);
    exit(2);
}

// Los errores del motor o de PHP pueden incluir datos de credenciales.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
ini_set('zend.exception_ignore_args', '1');

$totals = [
    'modo' => $apply ? 'aplicacion' : 'simulacion',
    'cuentas_revisadas' => 0,
    'candidatas' => 0,
    'cambiarian_a_minusculas' => 0,
    'activas_que_cambiarian_a_minusculas' => 0,
    'sin_cambio_de_escritura' => 0,
    'candidatas_con_hash_vacio' => 0,
    'sin_credencial' => 0,
    'omitidas_con_hash_o_valor_pendiente_de_revision' => 0,
    'hashes_argon2id_verificados' => 0,
    'omitidas_por_cambio_concurrente' => 0,
    'cuentas_actualizadas' => 0,
];

$stage = 'configuración';
$exitCode = 0;
try {
    $root = dirname(__DIR__);
    require_once $root . '/vendor/autoload.php';
    Dotenv\Dotenv::createImmutable($root)->safeLoad();

    if (!in_array('argon2id', password_algos(), true) || ($_ENV['DB_CONNECTION'] ?? '') !== 'mysql') {
        throw new RuntimeException();
    }
    if ($apply && !in_array(strtolower((string) ($_ENV['DB_HOST'] ?? '')), ['localhost', '127.0.0.1', '::1'], true)) {
        $stage = 'el modo de aplicación requiere una base local';
        throw new RuntimeException();
    }

    $stage = 'conexión';
    Database::initialize();
    $pdo = Capsule::connection()->getPdo();

    $stage = 'verificación de la base de datos';
    $actualDatabase = $pdo->query('SELECT DATABASE()')->fetchColumn();
    $totals['base_conectada'] = is_string($actualDatabase) ? $actualDatabase : null;
    if ($actualDatabase !== $expectedDatabase) {
        $stage = 'la base conectada no coincide con --expect-database';
        throw new RuntimeException();
    }

    $stage = 'verificación del esquema';
    $engine = $pdo->query("SELECT ENGINE FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tb_usuarios'")->fetchColumn();
    if ($engine !== 'InnoDB') {
        throw new RuntimeException();
    }

    if (!$apply) {
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
    }

    try {
        $lastId = 0;
        $maxId = (int) $pdo->query('SELECT MAX(id) FROM tb_usuarios')->fetchColumn();
        $page = $pdo->prepare('SELECT id, estatus, password, password_hash, auth_version, LOWER(password) AS minusculas
            FROM tb_usuarios WHERE id > ? AND id <= ? ORDER BY id LIMIT 50');
        if ($apply) {
            $lock = $pdo->prepare('SELECT id, estatus, password, password_hash, auth_version
                FROM tb_usuarios WHERE id = ? FOR UPDATE');
            $save = $pdo->prepare('UPDATE tb_usuarios SET password_hash = ? WHERE id = ?');
        }

        $stage = 'lectura y verificación de credenciales';
        while ($lastId < $maxId && ($limit === null || $totals['candidatas'] < $limit)) {
            $page->execute([$lastId, $maxId]);
            $rows = $page->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) {
                break;
            }

            $updates = [];
            foreach ($rows as $row) {
                if ($limit !== null && $totals['candidatas'] >= $limit) {
                    break;
                }
                $lastId = (int) $row['id'];
                $totals['cuentas_revisadas']++;
                $legacy = $row['password'];
                $currentHash = $row['password_hash'];
                if (($currentHash ?? '') === '' && ($legacy ?? '') === '') {
                    $totals['sin_credencial']++;
                    continue;
                }
                if (($currentHash ?? '') !== '' || !PasswordService::isLegacy($legacy)) {
                    $totals['omitidas_con_hash_o_valor_pendiente_de_revision']++;
                    continue;
                }

                $totals['candidatas']++;
                $totals['candidatas_con_hash_vacio'] += (int) ($currentHash === '');
                $lowercase = $row['minusculas'];
                $changed = $legacy !== $lowercase;
                $totals['cambiarian_a_minusculas'] += (int) $changed;
                $totals['activas_que_cambiarian_a_minusculas'] += (int) ($changed && (int) $row['estatus'] === 0);
                $totals['sin_cambio_de_escritura'] += (int) !$changed;

                $hash = PasswordService::hash($lowercase);
                if (password_get_info($hash)['algoName'] !== 'argon2id' || !PasswordService::verify($lowercase, null, $hash)) {
                    throw new RuntimeException();
                }
                $totals['hashes_argon2id_verificados']++;
                if ($apply) {
                    unset($row['minusculas']);
                    $updates[] = [$row, $hash];
                }
            }

            if ($updates) {
                $stage = 'guardado del lote';
                $pdo->beginTransaction();
                try {
                    $updated = 0;
                    foreach ($updates as [$row, $hash]) {
                        $lock->execute([$row['id']]);
                        if ($lock->fetch(PDO::FETCH_ASSOC) !== $row) {
                            $totals['omitidas_por_cambio_concurrente']++;
                            continue;
                        }

                        $save->execute([$hash, $row['id']]);
                        if ($save->rowCount() !== 1) {
                            throw new RuntimeException();
                        }

                        $lock->execute([$row['id']]);
                        $row['password_hash'] = $hash;
                        if ($lock->fetch(PDO::FETCH_ASSOC) !== $row) {
                            throw new RuntimeException();
                        }
                        $updated++;
                    }
                    $pdo->commit();
                    $totals['cuentas_actualizadas'] += $updated;
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }
                $stage = 'lectura y verificación de credenciales';
            }
        }
    } finally {
        if (!$apply) {
            $pdo->exec('ROLLBACK');
        }
    }
} catch (Throwable) {
    $totals['error'] = 'La operación se detuvo en ' . $stage . '.';
    $exitCode = 1;
}

echo json_encode($totals, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
exit($exitCode);
