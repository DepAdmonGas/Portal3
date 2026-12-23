<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Services\AutomatizacionCalendarioAnual as Calendario;

$zona = new DateTimeZone('America/Mexico_City');
$fecha = static fn (string $valor): DateTimeImmutable => new DateTimeImmutable($valor, $zona);
$estado = Calendario::estadoInicial($fecha('2026-12-22 12:00:00'));
if ($estado['desde_ano'] !== 2027 || Calendario::pendiente($estado, $fecha('2026-12-31 23:59:59'))
    || !Calendario::pendiente($estado, $fecha('2027-01-01 00:00:00'))
    || !Calendario::pendiente($estado, $fecha('2027-01-03 12:00:00'))) {
    throw new RuntimeException('La primera ejecución o la recuperación no son correctas.');
}
$estado['ultimo_ano'] = 2027;
if (Calendario::pendiente($estado, $fecha('2027-12-31 23:59:59'))
    || !Calendario::pendiente($estado, $fecha('2028-01-01 00:00:00'))) {
    throw new RuntimeException('El registro de ejecución no respeta el cambio de año.');
}
$anioNuevo = Calendario::estadoInicial($fecha('2027-01-01 00:15:00'));
if (!Calendario::pendiente($anioNuevo, $fecha('2027-01-01 00:15:00'))) {
    throw new RuntimeException('El primer inicio en Año Nuevo debe ejecutar el año en curso.');
}
try {
    Calendario::pendiente([], $fecha('2027-01-01'));
    throw new RuntimeException('Se aceptó un estado inválido.');
} catch (RuntimeException $e) {
    if (!str_contains($e->getMessage(), 'Archivo de estado inválido')) {
        throw $e;
    }
}
echo "Calendario: primer inicio, Año Nuevo, reinicio y estado inválido verificados.\n";
