<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use Illuminate\Database\Capsule\Manager as DB;

/** Segunda tarea anual: sólo cursos SGM. Incluye estaciones con numlista 8. */
class AutomatizacionCursosSgmService
{
    public function ejecutar(int $year, bool $simular = false, ?callable $bloqueoPrueba = null): array
    {
        if ($year < 2000 || $year > 2100) {
            throw new \InvalidArgumentException('Año fuera de rango.');
        }
        $db = DB::connection();
        $lock = 'portal3:cursos:sgm';
        if (!$simular && $bloqueoPrueba === null) {
            if ($db->getDriverName() !== 'mysql') {
                throw new \RuntimeException('La automatización requiere MySQL o MariaDB para el bloqueo.');
            }
            if ((int) ($db->selectOne('SELECT GET_LOCK(?, 0) AS adquirido', [$lock], false)->adquirido ?? 0) !== 1) {
                throw new \RuntimeException('Otra ejecución de cursos SGM está activa.');
            }
        } elseif (!$simular) {
            $bloqueoPrueba();
        }

        try {
            $operacion = function () use ($year, $simular): array {
                $temas = DB::table('tb_cursos_temas')->where('categoria', 'SGM')
                    ->orderBy('id')->get(['id', 'confi_mes', 'confi_lista']);
                $estaciones = DB::table('tb_estaciones')->where('numlista', '<=', 8)->orderBy('id')->pluck('id');
                if ($temas->isEmpty() || $estaciones->isEmpty()) {
                    throw new \RuntimeException('No hay temas SGM o estaciones en el alcance; revisar configuración.');
                }
                foreach ($temas as $tema) {
                    $mes = (string) $tema->confi_mes;
                    if (!preg_match('/^\d+$/', $mes) || (int) $mes > 120
                        || !in_array((string) $tema->confi_lista, ['0', '1', '2'], true)) {
                        throw new \RuntimeException('Configuración inválida en el tema SGM ' . (int) $tema->id . '.');
                    }
                }
                $resumen = ['ano' => $year, 'simulacion' => $simular, 'estaciones' => count($estaciones),
                    'temas_sgm' => count($temas), 'personal' => 0, 'existentes' => 0, 'nuevos' => 0];
                foreach ($estaciones as $estacion) {
                    // Comparte el bloqueo de personal con ProgramacionCursosService.
                    $consultaPersonal = DB::table('tb_usuarios')->where('id_gas', $estacion)
                        ->where('estatus', 0)->orderBy('id');
                    if (!$simular) {
                        $consultaPersonal->lockForUpdate();
                    }
                    $personal = $consultaPersonal->pluck('id');
                    $resumen['personal'] += count($personal);
                    foreach ($personal as $idPersonal) {
                        foreach ($temas as $tema) {
                            $mes = (new DateTimeImmutable(sprintf('%04d-01-01', $year)))
                                ->modify('+' . (int) $tema->confi_mes . ' months');
                            $inicio = $mes->format('Y-01-01');
                            $fin = $mes->modify('first day of January next year')->format('Y-m-d');
                            $existe = DB::table('tb_cursos_calendario')->where('id_personal', $idPersonal)
                                ->where('id_tema', $tema->id)->where('fecha_programada', '>=', $inicio)
                                ->where('fecha_programada', '<', $fin)->exists();
                            if ($existe) {
                                $resumen['existentes']++;
                                continue;
                            }
                            $ultimo = (int) $mes->format('t');
                            $lista = (int) $tema->confi_lista;
                            $dia = random_int($lista === 2 ? 16 : 1, $lista === 1 ? 15 : $ultimo);
                            if (!$simular) {
                                DB::table('tb_cursos_calendario')->insert([
                                    'fecha_programada' => $mes->setDate((int) $mes->format('Y'), (int) $mes->format('m'), $dia)->format('Y-m-d'),
                                    'fecha_real' => '0000-00-00', 'id_estacion' => $estacion,
                                    'id_personal' => $idPersonal, 'id_tema' => $tema->id,
                                    'resultado' => 0, 'observaciones' => '', 'estado' => 0,
                                ]);
                            }
                            $resumen['nuevos']++;
                        }
                    }
                }
                if ($resumen['personal'] === 0) {
                    throw new \RuntimeException('No se encontró personal activo; revisar el alcance.');
                }
                return $resumen;
            };
            return $simular ? $operacion() : $db->transaction($operacion, 3);
        } finally {
            if (!$simular && $bloqueoPrueba === null) {
                $db->selectOne('SELECT RELEASE_LOCK(?) AS liberado', [$lock], false);
            }
        }
    }
}
