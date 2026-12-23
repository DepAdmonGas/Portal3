<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Disponible únicamente por consola.');
}

$opciones = getopt('', ['year:']);
$year = filter_var($opciones['year'] ?? null, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 2001, 'max_range' => 2100],
]);
if ($year === false || $year === null) {
    fwrite(STDERR, "Uso: php scripts/diagnosticar_automatizacion_mantenimiento.php --year=2027\n");
    exit(2);
}

require dirname(__DIR__) . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
App\Core\Database::initialize();

try {
    $resultado = (new App\Services\AutomatizacionMantenimientoDiagnosticoService())->analizar((int) $year);
    echo json_encode($resultado, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    error_log('[AutomatizacionMantenimientoDiagnostico] ' . $error->getMessage());
    fwrite(STDERR, "No se pudo completar el diagnóstico. Revisa el registro de errores.\n");
    exit(1);
}
