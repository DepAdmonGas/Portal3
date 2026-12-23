<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Disponible únicamente por consola.');
}
require dirname(__DIR__) . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
App\Core\Database::initialize();
try {
    $fecha = new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City'));
    $resultado = (new App\Services\CalendarioAvisosPendientesService())->diagnosticar($fecha);
    echo json_encode($resultado, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    error_log('[DiagnosticoAvisosCalendario] ' . get_class($error));
    fwrite(STDERR, "No se pudo completar el diagnóstico. Revisa la conexión y las tablas requeridas.\n");
    exit(1);
}
