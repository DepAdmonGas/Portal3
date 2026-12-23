<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Capsule\Manager as DB;

/** Diagnóstico de sólo lectura previo a migrar Cron-Cursos.php. */
class AutomatizacionCursosDiagnosticoService
{
    public function analizar(int $year): array
    {
        if ($year < 2000 || $year > 2100) {
            throw new \InvalidArgumentException('El año debe estar entre 2000 y 2100.');
        }

        // Se conserva el alcance usado por el proceso anterior para el análisis.
        $estaciones = DB::table('tb_estaciones')->where('numlista', '<=', 8)
            ->orderBy('numlista')->get(['id', 'nombre', 'numlista']);
        $temas = DB::table('tb_cursos_temas')->orderBy('id')
            ->get(['id', 'categoria', 'id_modulo', 'confi_mes', 'confi_lista']);
        $categorias = [];
        $configuracionInvalida = 0;
        foreach ($temas as $tema) {
            $categoria = trim((string) ($tema->categoria ?? '')) ?: '(sin categoría)';
            $categorias[$categoria] = ($categorias[$categoria] ?? 0) + 1;
            if ($tema->confi_mes === null || !is_numeric($tema->confi_mes)
                || $tema->confi_lista === null || !in_array((string) $tema->confi_lista, ['0', '1', '2'], true)) {
                $configuracionInvalida++;
            }
        }
        ksort($categorias);

        $filas = [];
        foreach ($estaciones as $estacion) {
            $id = (int) $estacion->id;
            $usuarios = DB::table('tb_usuarios')->where('id_gas', $id)->where('estatus', 0)->count();
            $base = DB::table('tb_cursos_calendario')->where('id_estacion', $id)
                ->where('fecha_programada', '>=', sprintf('%04d-01-01', $year))
                ->where('fecha_programada', '<', sprintf('%04d-01-01', $year + 1));
            $existentes = (clone $base)->count();
            $duplicados = (clone $base)->select('id_personal', 'id_tema')
                ->selectRaw('COUNT(*) as cantidad')->groupBy('id_personal', 'id_tema')
                ->havingRaw('COUNT(*) > 1')->get();
            $filas[] = [
                'id' => $id,
                'estacion' => (string) $estacion->nombre,
                'usuarios_activos' => $usuarios,
                'registros_en_ano' => $existentes,
                'pares_persona_tema_duplicados' => $duplicados->count(),
                'registros_excedentes' => $duplicados->sum(static fn ($fila) => (int) $fila->cantidad - 1),
            ];
        }

        return [
            'modo' => 'solo_lectura',
            'ano' => $year,
            'alcance' => 'Estaciones con numlista <= 8, como Cron-Cursos.php.',
            'temas_por_categoria' => $categorias,
            'temas_con_configuracion_incompleta' => $configuracionInvalida,
            'estaciones' => $filas,
            'observacion' => 'El proceso anterior puede programar fechas fuera del año según confi_mes; los duplicados aquí se cuentan sólo dentro del año consultado.',
        ];
    }
}
