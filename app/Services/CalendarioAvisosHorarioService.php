<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;

class CalendarioAvisosHorarioService
{
    /** Se omiten turnos perdidos; no se envía fuera de los cinco minutos iniciales. */
    public static function turno(DateTimeImmutable $fecha): ?string
    {
        $hora = (int) $fecha->format('G');
        $minuto = (int) $fecha->format('i');
        return in_array($hora, [10, 14], true) && $minuto < 5
            ? sprintf('%02d:00', $hora) : null;
    }
}
