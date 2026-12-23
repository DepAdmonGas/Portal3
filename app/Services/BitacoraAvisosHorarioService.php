<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;

class BitacoraAvisosHorarioService
{
    /** No ejecuta turnos perdidos fuera de los cinco minutos iniciales. */
    public static function turno(DateTimeImmutable $fecha): ?string
    {
        $hora = (int) $fecha->format('G');
        return in_array($hora, [8, 12, 16], true) && (int) $fecha->format('i') < 5
            ? sprintf('%02d:00', $hora) : null;
    }
}
