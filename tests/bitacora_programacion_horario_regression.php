<?php

declare(strict_types=1);
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Services\BitacoraProgramacionHorarioService;

$zona = new DateTimeZone('America/Mexico_City');
$horarios = ['00:00' => 'limpieza', '02:00' => 'mantenimiento', '04:00' => 'semanal',
    '05:00' => 'mantenimiento', '06:00' => 'limpieza', '07:00' => 'semanal'];
foreach ($horarios as $hora => $tipo) {
    $fecha = new DateTimeImmutable('2026-12-23 ' . $hora, $zona);
    $turno = BitacoraProgramacionHorarioService::turno($fecha);
    if (($turno['hora'] ?? null) !== $hora || ($turno['tipo'] ?? null) !== $tipo
        || BitacoraProgramacionHorarioService::turno($fecha->modify('+5 minutes')) !== null) {
        throw new RuntimeException('Horario incorrecto: ' . $hora);
    }
}
if (BitacoraProgramacionHorarioService::turno(new DateTimeImmutable('2026-12-23 08:00', $zona)) !== null) {
    throw new RuntimeException('Se programó un horario no solicitado.');
}
echo "Bitácora: seis horarios, tipos y ventanas comprobados sin escrituras.\n";
