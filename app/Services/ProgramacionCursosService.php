<?php

namespace App\Services;

use DateTimeImmutable;
use Illuminate\Database\Capsule\Manager as DB;

class ProgramacionCursosService
{
    public function resumen(int $year, int $estacion): array
    {
        $plan = $this->preparar($year, $estacion, false);
        return ['resumen' => $plan['resumen'], 'personal' => $plan['personal']];
    }

    public function programar(int $year, int $estacion, array $seleccion, int $cantidad): ?array
    {
        return DB::connection()->transaction(function () use ($year, $estacion, $seleccion, $cantidad): ?array {
            $plan = $this->preparar($year, $estacion, true, $seleccion);
            if ($plan['resumen']['personal'] !== count($seleccion)
                || $plan['resumen']['programables'] !== $cantidad) {
                return null;
            }

            foreach (array_chunk($plan['registros'], 500) as $bloque) {
                DB::table('tb_cursos_calendario')->insert($bloque);
            }

            return $plan['resumen'];
        }, 3);
    }

    private function preparar(int $year, int $estacion, bool $guardar, array $seleccion = []): array
    {
        $inicio = new DateTimeImmutable(sprintf('%04d-01-01', $year));
        $fin = $inicio->modify('+1 year');
        $dias = (int)$inicio->diff($fin)->days;

        $temas = DB::table('tb_cursos_temas')->whereBetween('id_modulo', [1, 5])->orderBy('id')
            ->pluck('id')->map(static fn ($id) => (int)$id)->all();
        $consultaPersonal = DB::table('tb_usuarios')->where('id_gas', $estacion)->where('estatus', 0)->orderBy('id');
        if ($guardar) {
            $consultaPersonal->whereIn('id', $seleccion)->lockForUpdate();
        }
        $personal = $consultaPersonal->get(['id', 'nombre', 'estatus'])->keyBy('id');

        $resumen = [
            'personal' => count($personal),
            'temas' => count($temas),
            'existentes' => 0,
            'programables' => 0,
            'sinEspacio' => 0,
        ];
        $registros = [];
        $filasPersonal = [];

        foreach (array_chunk($personal->keys()->all(), 500) as $grupo) {
            $consulta = DB::table('tb_cursos_calendario')->whereIn('id_personal', $grupo)
                ->whereIn('id_tema', $temas)
                ->where('fecha_programada', '>=', $inicio->format('Y-m-d'))
                ->where('fecha_programada', '<', $fin->format('Y-m-d'));
            if ($guardar) {
                $consulta->lockForUpdate();
            }

            $existentes = [];
            foreach ($consulta->get(['id_personal', 'id_tema', 'fecha_programada']) as $curso) {
                $dia = (int)(new DateTimeImmutable($curso->fecha_programada))->format('z');
                $referencia = $existentes[$curso->id_personal][$curso->id_tema] ?? [$dia, $dia];
                $existentes[$curso->id_personal][$curso->id_tema] = [min($referencia[0], $dia), max($referencia[1], $dia)];
            }

            foreach ($grupo as $idPersonal) {
                $asignados = $existentes[$idPersonal] ?? [];
                $resumen['existentes'] += count($asignados);
                [$fechas, $sinEspacio] = $this->distribuir($temas, $asignados, $dias, $guardar);
                $resumen['sinEspacio'] += $sinEspacio;
                $resumen['programables'] += count($fechas);

                if (!$guardar) {
                    $persona = $personal->get($idPersonal);
                    $filasPersonal[] = [
                        'id' => (int)$idPersonal,
                        'nombre' => (string)$persona->nombre,
                        'estatus' => (int)$persona->estatus,
                        'existentes' => count($asignados),
                        'programables' => count($fechas),
                        'sinEspacio' => $sinEspacio,
                    ];
                }

                if ($guardar) {
                    foreach ($fechas as $tema => $dia) {
                        $registros[] = [
                            'fecha_programada' => $inicio->modify("+{$dia} days")->format('Y-m-d'),
                            'fecha_real' => '0000-00-00',
                            'id_estacion' => $estacion,
                            'id_personal' => $idPersonal,
                            'id_tema' => $tema,
                            'resultado' => 0,
                            'observaciones' => '',
                            'estado' => 0,
                        ];
                    }
                }
            }
        }

        return ['resumen' => $resumen, 'registros' => $registros, 'personal' => $filasPersonal];
    }

    private function distribuir(array $temas, array $asignados, int $dias, bool $aleatorio): array
    {
        $anterior = -1;
        foreach ($temas as $tema) {
            if (!isset($asignados[$tema])) {
                continue;
            }
            if ($asignados[$tema][0] < $anterior) {
                return [[], count($temas) - count($asignados)];
            }
            $anterior = $asignados[$tema][1];
        }

        $fechas = [];
        $sinEspacio = 0;
        $pendientes = [];
        $anterior = -1;
        foreach ([...$temas, 0] as $tema) {
            if ($tema !== 0 && !isset($asignados[$tema])) {
                $pendientes[] = $tema;
                continue;
            }

            $siguiente = $tema === 0 ? $dias : $asignados[$tema][0];
            $espacio = max(0, $siguiente - $anterior - 1);
            $cantidad = count($pendientes);
            if ($cantidad > $espacio) {
                $sinEspacio += $cantidad;
            } elseif ($cantidad > 0) {
                foreach ($pendientes as $indice => $pendiente) {
                    $desde = $anterior + 1 + intdiv($indice * $espacio, $cantidad);
                    $hasta = $anterior + intdiv(($indice + 1) * $espacio, $cantidad);
                    $fechas[$pendiente] = $aleatorio ? random_int($desde, $hasta) : $desde;
                }
            }

            $pendientes = [];
            $anterior = $tema === 0 ? $dias : $asignados[$tema][1];
        }

        return [$fechas, $sinEspacio];
    }
}
