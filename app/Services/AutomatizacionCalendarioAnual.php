<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;

/** Calcula la primera ejecución sin depender de una configuración anual. */
class AutomatizacionCalendarioAnual
{
    public static function estadoInicial(DateTimeImmutable $ahora): array
    {
        $year = (int) $ahora->format('Y');
        $primero = $ahora->format('m-d') === '01-01' ? $year : $year + 1;

        return ['desde_ano' => $primero, 'ultimo_ano' => $primero - 1];
    }

    public static function pendiente(array $estado, DateTimeImmutable $ahora): bool
    {
        if (!isset($estado['desde_ano'], $estado['ultimo_ano'])
            || !is_int($estado['desde_ano']) || !is_int($estado['ultimo_ano'])) {
            throw new \RuntimeException('Archivo de estado inválido; intervención requerida.');
        }

        $year = (int) $ahora->format('Y');
        return $year >= $estado['desde_ano'] && $year > $estado['ultimo_ano'];
    }
}
