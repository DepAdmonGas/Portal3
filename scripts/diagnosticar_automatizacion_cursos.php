<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Disponible únicamente por consola.');
}

$opciones = getopt('', ['year:']);
$year = filter_var($opciones['year'] ?? null, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 2000, 'max_range' => 2100],
]);
if ($year === false || $year === null) {
    fwrite(STDERR, "Uso: php scripts/diagnosticar_automatizacion_cursos.php --year=2026\n");
    exit(2);
}

require __DIR__ . '/../vendor/autoload.php';
$raiz = dirname(__DIR__);
Dotenv\Dotenv::createImmutable($raiz)->safeLoad();
$_ENV['APP_TIMEZONE'] ??= 'America/Mexico_City';
App\Core\Bootstrap::init();
App\Core\Database::initialize();

try {
    $resultado = (new App\Services\AutomatizacionCursosDiagnosticoService())->analizar((int) $year);
    fwrite(STDOUT, json_encode($resultado, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL);
} catch (Throwable $error) {
    error_log('[AutomatizacionCursosDiagnostico] ' . $error->getMessage());
    fwrite(STDERR, "No se pudo completar el diagnóstico de cursos. Revisa el registro de errores.\n");
    exit(1);
}
