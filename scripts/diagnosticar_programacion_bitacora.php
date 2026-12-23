<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Disponible únicamente por consola.');
}
$opciones = getopt('', ['tipo:', 'fecha:']);
$tipo = (string) ($opciones['tipo'] ?? '');
$zona = new DateTimeZone('America/Mexico_City');
$texto = (string) ($opciones['fecha'] ?? (new DateTimeImmutable('now', $zona))->format('Y-m-d'));
$fecha = DateTimeImmutable::createFromFormat('!Y-m-d', $texto, $zona);
if (!in_array($tipo, ['limpieza', 'mantenimiento', 'semanal'], true) || !$fecha || $fecha->format('Y-m-d') !== $texto) {
    fwrite(STDERR, "Uso: php scripts/diagnosticar_programacion_bitacora.php --tipo=limpieza|mantenimiento|semanal [--fecha=AAAA-MM-DD]\n");
    exit(2);
}
require dirname(__DIR__) . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
App\Core\Database::initialize();
try {
    $plan = (new App\Services\BitacoraProgramacionPlanService())->planificar($tipo, $fecha);
    echo json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    error_log('[DiagnosticoProgramacionBitacora] ' . get_class($error));
    fwrite(STDERR, "No se pudo completar el diagnóstico. Revisa catálogo, programas y conexión.\n");
    exit(1);
}
