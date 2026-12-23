<?php

namespace App\Services;

use App\Models\Sasisopa\ProgramaAnualMantenimiento;
use App\Models\Sasisopa\ProgramaAnualMantenimientoDetalle;
use App\Models\Sasisopa\ProgramaAnualMantenimientoCalendario;
use Carbon\Carbon;

class ProgramaMantenimientoCopiaService
{
    public function copiarProgramaAnterior(
    int $idEstacion,
    int $idProgramaNuevo,
    int $yearActual
    ): void {

        $programaAnterior = ProgramaAnualMantenimiento::where(
            'id_estacion',$idEstacion
        )
        ->where('year',$yearActual - 1
        )
        ->first();

        if (!$programaAnterior) {
            return;
        }

        $detalles = ProgramaAnualMantenimientoDetalle::with(
            'mantenimiento'
        )
        ->where('id_programa_fecha',$programaAnterior->id
        )
        ->get();

        foreach ($detalles as $detalleAnterior) {

            $existe = ProgramaAnualMantenimientoDetalle::where(
                'id_programa_fecha', $idProgramaNuevo
            )
            ->where('id_mantenimiento',$detalleAnterior->id_mantenimiento
            )
            ->exists();

            if ($existe) {
                continue;
            }

            $periodicidad = strtolower(
                trim(
                    $detalleAnterior
                    ->mantenimiento
                    ?->periodicidad ?? ''
                )
            );

            $meses = $this->generarMesesPrograma(
                $detalleAnterior,
                $periodicidad,
                $yearActual
            );

                ProgramaAnualMantenimientoDetalle::create([
                    'id_programa_fecha' => $idProgramaNuevo,
                    'id_mantenimiento' =>$detalleAnterior->id_mantenimiento,
                    'ultimafecha' => (
                        normalizarFecha($detalleAnterior->ultimafecha) ?: '0000-00-00'
                    ),

                    'enero' => $meses['enero'],
                    'febrero' => $meses['febrero'],
                    'marzo' => $meses['marzo'],
                    'abril' => $meses['abril'],
                    'mayo' => $meses['mayo'],
                    'junio' => $meses['junio'],
                    'julio' => $meses['julio'],
                    'agosto' => $meses['agosto'],
                    'septiembre' => $meses['septiembre'],
                    'octubre' => $meses['octubre'],
                    'noviembre' => $meses['noviembre'],
                    'diciembre' => $meses['diciembre'],
                    'estado' => 1
                ]);


            if ($periodicidad === 'semanal') {

                $this->copiarSemanalAnterior(
                    $idEstacion,
                    $detalleAnterior->id_mantenimiento,
                    $yearActual - 1
                );
            }
        }
    }

    private function generarMesesPrograma(
    ProgramaAnualMantenimientoDetalle $detalle,
    string $periodicidad,
    int $yearActual
    ): array {

        $meses = [
            'enero',
            'febrero',
            'marzo',
            'abril',
            'mayo',
            'junio',
            'julio',
            'agosto',
            'septiembre',
            'octubre',
            'noviembre',
            'diciembre'
        ];

        $data = [];

        foreach ($meses as $mes) {

            $fechaOriginal = $detalle->$mes;

            if (empty($fechaOriginal) || $fechaOriginal == '0000-00-00') {
                $data[$mes] = '0000-00-00';
                continue;
            }

            $fecha = normalizarFecha($fechaOriginal);

            if (!$fecha) {
                $data[$mes] = '0000-00-00';
                continue;
            }

            try {
                $fechaCarbon = Carbon::parse($fecha);
            } catch (\Throwable $e) {
                $data[$mes] = '0000-00-00';
                continue;
            }

            if ($periodicidad === 'bianual') {
                if ($fechaCarbon->year >= $yearActual) {
                    $data[$mes] = $fechaCarbon->format('Y-m-d');
                } else {
                    $data[$mes] =
                        $fechaCarbon
                        ->copy()
                        ->addYears(2)
                        ->format('Y-m-d');
                }

                continue;
            }


            $data[$mes] =
                $fechaCarbon
                ->copy()
                ->addYear()
                ->format('Y-m-d');
        }

        return $data;
    }

    private function copiarSemanalAnterior(
        int $idEstacion,
        int $idMantenimiento,
        int $yearAnterior
    ): void {

        $fecha = ProgramaAnualMantenimientoCalendario::where('id_estacion',$idEstacion
        )
        ->where('id_mantenimiento',$idMantenimiento
        )
        ->whereYear('fecha',$yearAnterior
        )
        ->orderByDesc('fecha')
        ->value('fecha');

        if (!$fecha) {
            return;
        }

        for ($i = 1; $i <= 53; $i++) {

            $nuevaFecha = Carbon::parse($fecha)
                ->addWeeks($i)
                ->format('Y-m-d');

            $existe = ProgramaAnualMantenimientoCalendario
            ::where('id_estacion',$idEstacion
            )
            ->where('id_mantenimiento',$idMantenimiento
            )
            ->where('fecha',$nuevaFecha
            )
            ->exists();

            if (!$existe) {

                ProgramaAnualMantenimientoCalendario
                ::create([
                    'id_estacion' =>$idEstacion,
                    'id_mantenimiento' => $idMantenimiento,
                    'fecha' => $nuevaFecha
                ]);
            }
        }
    }

}
