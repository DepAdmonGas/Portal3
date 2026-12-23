<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;

class BitacoraProgramacionHorarioService
{
    private const HORARIOS = [0 => 'limpieza', 2 => 'mantenimiento', 4 => 'semanal',
        5 => 'mantenimiento', 6 => 'limpieza', 7 => 'semanal'];

    public static function turno(DateTimeImmutable $fecha): ?array
    {
        $hora = (int) $fecha->format('G');
        if ((int) $fecha->format('i') >= 5 || !isset(self::HORARIOS[$hora])) return null;
        return ['hora' => sprintf('%02d:00', $hora), 'tipo' => self::HORARIOS[$hora]];
    }
}
