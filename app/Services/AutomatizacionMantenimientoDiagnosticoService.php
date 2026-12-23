<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Capsule\Manager as DB;

/** Diagnóstico sin escrituras previo a automatizar el programa anual. */
class AutomatizacionMantenimientoDiagnosticoService
{
    public function analizar(int $year): array
    {
        if ($year < 2001 || $year > 2100) {
            throw new \InvalidArgumentException('El año debe estar entre 2001 y 2100.');
        }

        $estaciones = DB::table('tb_estaciones')->where('numlista', '<=', 8)
            ->orderBy('numlista')->get(['id', 'nombre', 'numlista']);
        $filas = [];
        foreach ($estaciones as $estacion) {
            $anteriores = DB::table('po_programa_anual_mantenimiento')
                ->where('id_estacion', $estacion->id)->where('year', (string) ($year - 1))
                ->orderBy('id')->pluck('id')->all();
            $actuales = DB::table('po_programa_anual_mantenimiento')
                ->where('id_estacion', $estacion->id)->where('year', (string) $year)
                ->orderBy('id')->pluck('id')->all();

            $detalles = 0;
            $catalogoFaltante = 0;
            $semanales = 0;
            if ($anteriores !== []) {
                $base = DB::table('po_programa_anual_mantenimiento_detalle as d')
                    ->leftJoin('po_mantenimiento_lista as m', 'm.id', '=', 'd.id_mantenimiento')
                    ->whereIn('d.id_programa_fecha', $anteriores);
                $detalles = (clone $base)->count();
                $catalogoFaltante = (clone $base)->whereNull('m.id')->count();
                $semanales = (clone $base)->whereRaw('LOWER(TRIM(m.periodicidad)) = ?', ['semanal'])->count();
            }
            $detallesActuales = $actuales === [] ? 0 : DB::table('po_programa_anual_mantenimiento_detalle')
                ->whereIn('id_programa_fecha', $actuales)->count();
            $filas[] = [
                'id' => (int) $estacion->id,
                'estacion' => (string) $estacion->nombre,
                'numlista' => (int) $estacion->numlista,
                'programas_ano_anterior' => count($anteriores),
                'detalles_ano_anterior' => $detalles,
                'detalles_semanales' => $semanales,
                'detalles_sin_catalogo' => $catalogoFaltante,
                'programas_ano_destino' => count($actuales),
                'detalles_ano_destino' => $detallesActuales,
            ];
        }

        return [
            'modo' => 'solo_lectura',
            'ano_destino' => $year,
            'ano_anterior' => $year - 1,
            'alcance' => 'Estaciones con numlista <= 8.',
            'estaciones' => $filas,
            'observacion' => 'La tarea anterior creaba solo el encabezado; Portal3 copia detalles al crear manualmente. Este diagnóstico no cambia información.',
        ];
    }
}
