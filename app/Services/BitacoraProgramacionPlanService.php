<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use Illuminate\Database\Capsule\Manager as DB;

/** Determina verificaciones sin crear ni cambiar registros. */
class BitacoraProgramacionPlanService
{
    private const MESES = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio',
        'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    public function planificar(string $tipo, DateTimeImmutable $fecha): array
    {
        if (!in_array($tipo, ['limpieza', 'mantenimiento', 'semanal'], true)) {
            throw new \InvalidArgumentException('Tipo de programación inválido.');
        }
        $dia = $fecha->format('Y-m-d');
        $estaciones = DB::table('tb_estaciones')->where('ubicacion', 1)->orderBy('id')->get(['id', 'nombre']);
        $equipoLimpieza = null;
        if ($tipo === 'limpieza' && $dia >= '2020-06-15') {
            $equipos = DB::table('po_mantenimiento_lista')->where('detalle', 'Limpieza')->pluck('id');
            if ($equipos->count() !== 1) throw new \RuntimeException('Se requiere un único equipo Limpieza en el catálogo.');
            $equipoLimpieza = (int) $equipos->first();
        }
        $candidatos = [];
        foreach ($estaciones as $estacion) {
            $id = (int) $estacion->id;
            $equipos = [];
            if ($tipo === 'limpieza' && $equipoLimpieza !== null) {
                $equipos = [$equipoLimpieza];
            } elseif ($tipo === 'semanal') {
                $filas = DB::table('po_programa_anual_mantenimiento_calendario as c')
                    ->leftJoin('po_mantenimiento_lista as m', 'm.id', '=', 'c.id_mantenimiento')
                    ->where('c.id_estacion', $id)->where('c.fecha', $dia)
                    ->get(['c.id_mantenimiento', 'm.id as catalogo']);
                foreach ($filas as $fila) {
                    if ($fila->catalogo === null) throw new \RuntimeException('Hay un equipo semanal sin catálogo para la estación ' . $id . '.');
                    $equipos[] = (int) $fila->id_mantenimiento;
                }
            } elseif ($tipo === 'mantenimiento' && $dia >= '2020-06-15') {
                $programas = DB::table('po_programa_anual_mantenimiento')->where('id_estacion', $id)
                    ->where('year', $fecha->format('Y'))->pluck('id')->all();
                if (count($programas) > 1) throw new \RuntimeException('La estación ' . $id . ' tiene programas anuales duplicados.');
                if ($programas !== []) {
                    $mes = self::MESES[(int) $fecha->format('n')];
                    $filas = DB::table('po_programa_anual_mantenimiento_detalle as d')
                        ->leftJoin('po_mantenimiento_lista as m', 'm.id', '=', 'd.id_mantenimiento')
                        ->where('d.id_programa_fecha', $programas[0])->where('d.' . $mes, $dia)
                        ->get(['d.id_mantenimiento', 'm.id as catalogo']);
                    foreach ($filas as $fila) {
                        if ($fila->catalogo === null) throw new \RuntimeException('Hay un equipo programado sin catálogo para la estación ' . $id . '.');
                        $equipos[] = (int) $fila->id_mantenimiento;
                    }
                }
            }
            foreach (array_values(array_unique($equipos)) as $equipo) {
                $existentes = DB::table('po_mantenimiento_verificar')->where('id_estacion', $id)
                    ->where('id_equipo', $equipo)->where('fechacreacion', $dia)->count();
                $candidatos[] = ['id_estacion' => $id, 'estacion' => (string) $estacion->nombre,
                    'id_equipo' => $equipo, 'existentes' => $existentes];
            }
        }
        return ['modo' => 'solo_lectura', 'tipo' => $tipo, 'fecha' => $dia,
            'estaciones' => count($estaciones), 'candidatos' => $candidatos];
    }
}
