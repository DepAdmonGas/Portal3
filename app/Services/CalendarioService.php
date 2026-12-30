<?php

namespace App\Services;

use App\Core\Session;
use App\Models\Sasisopa\CalendarioActividad;
use App\Models\Sasisopa\CursoCalendario;
use App\Models\Sgm\CalendarioActividadSgm;

class CalendarioService
{
    /**
     * Conteo autoritativo de pendientes vencidos por módulo y estación.
     * Sin periodo cuenta el total global; con periodo limita el conteo a las
     * fechas cargadas por el calendario, conservando el corte inclusivo de hoy.
     *
     * @return array{actividades:int,cursos:int,total:int}
     */
    public static function desgloseVencidos(string $modulo, int $idEstacion, ?string $hasta = null, ?string $desde = null, ?string $fin = null): array
    {
        $modulo = mb_strtolower(trim($modulo));
        if (!in_array($modulo, ['sasisopa', 'sgm'], true) || $idEstacion <= 0) {
            return ['actividades' => 0, 'cursos' => 0, 'total' => 0];
        }

        $hasta ??= date('Y-m-d');
        $actividadModel = $modulo === 'sasisopa' ? CalendarioActividad::class : CalendarioActividadSgm::class;
        $actividadesQuery = $actividadModel::query()
            ->where('id_estacion', $idEstacion)
            ->where('estado', 0)
            ->whereDate('fecha_inicio', '<=', $hasta);
        $cursosQuery = CursoCalendario::query()
            ->where('id_estacion', $idEstacion)
            ->where('estado', 0)
            ->whereDate('fecha_programada', '<=', $hasta)
            ->whereHas('tema', static function ($query) use ($modulo): void {
                $query->where('categoria', mb_strtoupper($modulo));
            });

        if ($desde !== null && $desde !== '') {
            $actividadesQuery->whereDate('fecha_inicio', '>=', $desde);
            $cursosQuery->whereDate('fecha_programada', '>=', $desde);
        }
        if ($fin !== null && $fin !== '') {
            $actividadesQuery->whereDate('fecha_inicio', '<=', $fin);
            $cursosQuery->whereDate('fecha_programada', '<=', $fin);
        }

        $actividades = (int) $actividadesQuery->count();
        $cursos = (int) $cursosQuery->count();
        return ['actividades' => $actividades, 'cursos' => $cursos, 'total' => $actividades + $cursos];
    }

    public static function pendientes(): array
    {

        return [
            'sasisopa' => self::sasisopa(),
            'sgm' => self::sgm(),
        ];
    }

    public static function sasisopa(): int
    {
        $idEstacion = ModuleStationService::getContext('sasisopa')['id_estacion'] ?? null;
        if (!$idEstacion) {
            return 0;
        }
        return self::desgloseVencidos('sasisopa', (int) $idEstacion)['total'];
    }

    public static function sgm(): int
    {

        $idEstacion = ModuleStationService::getContext('sgm')['id_estacion'] ?? null;
        if (!$idEstacion) {
            return 0;
        }
        return self::desgloseVencidos('sgm', (int) $idEstacion)['total'];
    }
}
