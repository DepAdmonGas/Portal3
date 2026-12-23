<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Disponible únicamente por consola.');
}

require dirname(__DIR__) . '/vendor/autoload.php';
$raiz = dirname(__DIR__);
Dotenv\Dotenv::createImmutable($raiz)->safeLoad();
App\Core\Database::initialize();
$opciones = getopt('', ['once', 'dry-run', 'year:']);
$simular = array_key_exists('dry-run', $opciones);
$soloUnaVez = array_key_exists('once', $opciones);
if (isset($opciones['year']) && !$simular) {
    fwrite(STDERR, "--year sólo está disponible en simulación.\n");
    exit(2);
}
$directorio = getenv('PORTAL_AUTOMATIZACION_ESTADO') ?: '';
if (!$simular && ($directorio === '' || !is_dir($directorio) || !is_writable($directorio))) {
    fwrite(STDERR, "Configura PORTAL_AUTOMATIZACION_ESTADO con un directorio privado y escribible.\n");
    exit(2);
}
$zona = new DateTimeZone('America/Mexico_City');
if ($simular) {
    $year = filter_var($opciones['year'] ?? (new DateTimeImmutable('now', $zona))->format('Y'), FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
    if (!$year) {
        fwrite(STDERR, "Año de simulación inválido.\n");
        exit(2);
    }
    try {
        $resultado = (new App\Services\AutomatizacionMantenimientoService())->ejecutar($year, true);
        echo json_encode($resultado, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, '[Simulación MANTENIMIENTO] ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
}

umask(0077);
$archivoLock = fopen($directorio . '/mantenimiento-worker.lock', 'c');
if (!$archivoLock || !flock($archivoLock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Ya existe un servicio activo o no se pudo bloquear el directorio de estado.\n");
    exit(1);
}
$archivoEstado = $directorio . '/mantenimiento-programa.json';
$guardarEstado = static function (array $estado) use ($archivoEstado): void {
    $json = json_encode($estado, JSON_THROW_ON_ERROR);
    $temporal = $archivoEstado . '.tmp';
    if (file_put_contents($temporal, $json, LOCK_EX) === false || !rename($temporal, $archivoEstado)) {
        throw new RuntimeException('No se pudo guardar el estado; se reintentará la operación.');
    }
};
do {
    $espera = 60;
    try {
        $ahora = new DateTimeImmutable('now', $zona);
        $year = (int) $ahora->format('Y');
        if (is_file($archivoEstado)) {
            $estado = json_decode((string) file_get_contents($archivoEstado), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($estado)) {
                throw new RuntimeException('Archivo de estado inválido; intervención requerida.');
            }
        } else {
            // Se persiste antes de la ejecución para conservar la fecha inicial tras reinicios.
            $estado = App\Services\AutomatizacionCalendarioAnual::estadoInicial($ahora);
            $guardarEstado($estado);
            echo '[MANTENIMIENTO] Servicio inicializado. Primera ejecución anual: ', $estado['desde_ano'], PHP_EOL;
        }
        if (App\Services\AutomatizacionCalendarioAnual::pendiente($estado, $ahora)) {
            $resultado = (new App\Services\AutomatizacionMantenimientoService())->ejecutar($year);
            $estado['ultimo_ano'] = $year;
            $estado['fecha'] = $ahora->format(DATE_ATOM);
            $estado['resultado'] = $resultado;
            $guardarEstado($estado);
            echo '[MANTENIMIENTO] ', json_encode($estado, JSON_THROW_ON_ERROR), PHP_EOL;
        }
    } catch (Throwable $e) {
        fwrite(STDERR, '[MANTENIMIENTO] ' . $e->getMessage() . PHP_EOL);
        $espera = 300;
        if ($soloUnaVez) {
            exit(1);
        }
    }
    if (!$soloUnaVez) {
        sleep($espera);
    }
} while (!$soloUnaVez);
