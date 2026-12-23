<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Capsule\Manager as DB;

/** Genera programas anuales sin alterar los existentes. */
class AutomatizacionMantenimientoService
{
    public function ejecutar(int $year, bool $simular = false, ?callable $bloqueoPrueba = null): array
    {
        if ($year < 2001 || $year > 2100) {
            throw new \InvalidArgumentException('El año debe estar entre 2001 y 2100.');
        }
        if ($simular) {
            return (new AutomatizacionMantenimientoDiagnosticoService())->analizar($year);
        }

        $db = DB::connection();
        $nombreLock = 'portal3:mantenimiento:anual';
        if ($bloqueoPrueba === null) {
            if ($db->getDriverName() !== 'mysql') {
                throw new \RuntimeException('La automatización requiere MySQL o MariaDB para el bloqueo.');
            }
            $tablas = ['tb_estaciones', 'po_programa_anual_mantenimiento',
                'po_programa_anual_mantenimiento_detalle', 'po_programa_anual_mantenimiento_calendario',
                'po_mantenimiento_lista'];
            $motores = $db->select(
                'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?, ?, ?, ?)',
                $tablas
            );
            $encontradas = [];
            foreach ($motores as $tabla) {
                $encontradas[$tabla->TABLE_NAME] = $tabla->ENGINE;
            }
            foreach ($tablas as $tabla) {
                if (strcasecmp((string) ($encontradas[$tabla] ?? ''), 'InnoDB') !== 0) {
                    throw new \RuntimeException('La tabla requerida no existe o no usa InnoDB: ' . $tabla . '.');
                }
            }
            if ((int) ($db->selectOne('SELECT GET_LOCK(?, 0) AS adquirido', [$nombreLock], false)->adquirido ?? 0) !== 1) {
                throw new \RuntimeException('Otra ejecución del programa anual está activa.');
            }
        } else {
            $bloqueoPrueba();
        }

        try {
            return $db->transaction(function () use ($year): array {
                $estaciones = DB::table('tb_estaciones')->where('numlista', '<=', 8)
                    ->orderBy('id')->lockForUpdate()->get(['id']);
                if ($estaciones->isEmpty()) {
                    throw new \RuntimeException('No hay estaciones en el alcance; revisar configuración.');
                }
                $resumen = ['ano' => $year, 'estaciones' => count($estaciones), 'existentes' => 0, 'nuevos' => 0];
                $copia = new ProgramaMantenimientoCopiaService();
                foreach ($estaciones as $estacion) {
                    $base = DB::table('po_programa_anual_mantenimiento')->where('id_estacion', $estacion->id);
                    $actuales = (clone $base)->where('year', (string) $year)->count();
                    if ($actuales > 1) {
                        throw new \RuntimeException('Hay programas duplicados para la estación ' . (int) $estacion->id . ' en el año destino.');
                    }
                    if ($actuales === 1) {
                        $actualId = (clone $base)->where('year', (string) $year)->value('id');
                        $anterior = (clone $base)->where('year', (string) ($year - 1))->pluck('id')->all();
                        $detallesActuales = DB::table('po_programa_anual_mantenimiento_detalle')
                            ->where('id_programa_fecha', $actualId)->count();
                        $detallesAnteriores = $anterior === [] ? 0 : DB::table('po_programa_anual_mantenimiento_detalle')
                            ->whereIn('id_programa_fecha', $anterior)->count();
                        if ($detallesActuales === 0 && $detallesAnteriores > 0) {
                            throw new \RuntimeException('El programa existente de la estación ' . (int) $estacion->id . ' está vacío; requiere revisión manual.');
                        }
                        $resumen['existentes']++;
                        continue;
                    }
                    $anteriores = (clone $base)->where('year', (string) ($year - 1))->count();
                    if ($anteriores !== 1) {
                        throw new \RuntimeException('La estación ' . (int) $estacion->id . ' debe tener exactamente un programa del año anterior.');
                    }
                    $anteriorId = (clone $base)->where('year', (string) ($year - 1))->value('id');
                    $sinCatalogo = DB::table('po_programa_anual_mantenimiento_detalle as d')
                        ->leftJoin('po_mantenimiento_lista as m', 'm.id', '=', 'd.id_mantenimiento')
                        ->where('d.id_programa_fecha', $anteriorId)->whereNull('m.id')->exists();
                    if ($sinCatalogo) {
                        throw new \RuntimeException('Hay equipos sin catálogo para la estación ' . (int) $estacion->id . '.');
                    }
                    $id = DB::table('po_programa_anual_mantenimiento')->insertGetId([
                        'id_estacion' => (int) $estacion->id, 'year' => (string) $year, 'estado' => 0,
                    ]);
                    $copia->copiarProgramaAnterior((int) $estacion->id, (int) $id, $year);
                    $resumen['nuevos']++;
                }
                return $resumen;
            }, 3);
        } finally {
            if ($bloqueoPrueba === null) {
                $db->selectOne('SELECT RELEASE_LOCK(?) AS liberado', [$nombreLock], false);
            }
        }
    }
}
