<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Disponible únicamente por consola.');
}
$opciones = getopt('', ['dry-run', 'tipo:', 'fecha:']);
$zona = new DateTimeZone('America/Mexico_City');
if (array_key_exists('dry-run', $opciones)) {
    $tipo = (string) ($opciones['tipo'] ?? '');
    $texto = (string) ($opciones['fecha'] ?? (new DateTimeImmutable('now', $zona))->format('Y-m-d'));
    $fecha = DateTimeImmutable::createFromFormat('!Y-m-d', $texto, $zona);
    if (!$fecha || $fecha->format('Y-m-d') !== $texto || !in_array($tipo, ['limpieza', 'mantenimiento', 'semanal'], true)) {
        fwrite(STDERR, "Uso: php scripts/automatizacion_programacion_bitacora.php --dry-run --tipo=limpieza|mantenimiento|semanal [--fecha=AAAA-MM-DD]\n");
        exit(2);
    }
    require dirname(__DIR__) . '/vendor/autoload.php';
    Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
    App\Core\Database::initialize();
    try {
        $plan = (new App\Services\BitacoraProgramacionService())->ejecutar($tipo, $fecha, true);
        echo json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    } catch (Throwable $error) {
        fwrite(STDERR, "No se pudo completar el diagnóstico. Revisa catálogo, programas y conexión.\n");
        exit(1);
    }
}
if (isset($opciones['tipo']) || isset($opciones['fecha'])) {
    fwrite(STDERR, "Los parámetros tipo y fecha solo están disponibles en simulación.\n");
    exit(2);
}
require dirname(__DIR__) . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
App\Core\Database::initialize();
$directorio = getenv('PORTAL_AUTOMATIZACION_ESTADO') ?: '';
if ($directorio === '' || !is_dir($directorio) || !is_writable($directorio)) {
    fwrite(STDERR, "Configura un directorio privado y escribible para el estado.\n");
    exit(2);
}
umask(0077);
$lock = fopen($directorio . '/bitacora-programacion.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Ya existe un servicio activo o no se pudo bloquear el estado.\n");
    exit(1);
}
$archivo = $directorio . '/bitacora-programacion.json';
$procesados = [];
$ultimoDia = '';
echo "[Programación Bitácora] Servicio iniciado. La creación requiere configuración expresa.\n";
while (true) {
    $ahora = new DateTimeImmutable('now', $zona);
    $dia = $ahora->format('Y-m-d');
    if ($dia !== $ultimoDia) { $ultimoDia = $dia; $procesados = []; }
    $turno = App\Services\BitacoraProgramacionHorarioService::turno($ahora);
    if ($turno !== null && !isset($procesados[$turno['hora']])) {
        $procesados[$turno['hora']] = true;
        try {
            if (getenv('PORTAL_BITACORA_PROGRAMACION_HABILITADA') !== '1') {
                echo '[Programación Bitácora] Turno ', $turno['hora'], ": creación deshabilitada.\n";
            } else {
                $estado = ['version' => 1, 'ejecuciones' => []];
                if (is_file($archivo)) {
                    $estado = json_decode((string) file_get_contents($archivo), true, 512, JSON_THROW_ON_ERROR);
                    if (!is_array($estado) || ($estado['version'] ?? null) !== 1 || !is_array($estado['ejecuciones'] ?? null)) {
                        throw new RuntimeException('Estado de programación inválido.');
                    }
                }
                $clave = $dia . '|' . $turno['hora'];
                if (!isset($estado['ejecuciones'][$clave])) {
                    $resultado = (new App\Services\BitacoraProgramacionService())->ejecutar($turno['tipo'], $ahora);
                    $estado['ejecuciones'][$clave] = $resultado;
                    $temporal = $archivo . '.tmp';
                    $json = json_encode($estado, JSON_THROW_ON_ERROR);
                    if (file_put_contents($temporal, $json, LOCK_EX) === false || !rename($temporal, $archivo)) {
                        throw new RuntimeException('No se pudo persistir el estado de programación.');
                    }
                    echo '[Programación Bitácora] ', json_encode($resultado, JSON_THROW_ON_ERROR), PHP_EOL;
                }
            }
        } catch (Throwable $error) {
            fwrite(STDERR, '[Programación Bitácora] Turno no completado; revisar configuración. ' . get_class($error) . PHP_EOL);
        }
    }
    sleep(30);
}
