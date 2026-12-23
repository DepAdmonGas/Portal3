<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use Illuminate\Database\Capsule\Manager as DB;

/** Crea verificaciones faltantes y sus detalles dentro de una transacción. */
class BitacoraProgramacionService
{
    public function ejecutar(string $tipo, DateTimeImmutable $fecha, bool $simular = false, ?callable $bloqueoPrueba = null): array
    {
        if ($simular) return (new BitacoraProgramacionPlanService())->planificar($tipo, $fecha);
        if (!in_array($tipo, ['limpieza', 'mantenimiento', 'semanal'], true)) {
            throw new \InvalidArgumentException('Tipo de programación inválido.');
        }
        $db = DB::connection();
        $nombreLock = 'portal3:bitacora:programacion';
        if ($bloqueoPrueba === null) {
            if ($db->getDriverName() !== 'mysql') throw new \RuntimeException('Se requiere MySQL o MariaDB.');
            $tablas = ['tb_estaciones', 'po_mantenimiento_lista', 'po_mantenimiento_detalle',
                'po_programa_anual_mantenimiento', 'po_programa_anual_mantenimiento_detalle',
                'po_programa_anual_mantenimiento_calendario', 'po_mantenimiento_verificar',
                'po_mantenimiento_verificar_detalle', 'po_mantenimiento_detector_humo',
                'po_extintores_estacion', 'po_extintores_estacion_detalle', 'tb_detector_humo',
                'tb_tanque_almacenamiento', 'po_mantenimiento_prueba_hermeticidad',
                'po_mantenimiento_prueba_hermeticidad_sf'];
            $marcadores = implode(',', array_fill(0, count($tablas), '?'));
            $motores = $db->select('SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . $marcadores . ')', $tablas);
            $encontradas = [];
            foreach ($motores as $tabla) $encontradas[$tabla->TABLE_NAME] = $tabla->ENGINE;
            foreach ($tablas as $tabla) {
                if (strcasecmp((string) ($encontradas[$tabla] ?? ''), 'InnoDB') !== 0) {
                    throw new \RuntimeException('Falta la tabla requerida o no es InnoDB: ' . $tabla . '.');
                }
            }
            $escrituras = ['po_mantenimiento_verificar', 'po_mantenimiento_verificar_detalle',
                'po_mantenimiento_detector_humo', 'po_extintores_estacion_detalle',
                'po_mantenimiento_prueba_hermeticidad', 'po_mantenimiento_prueba_hermeticidad_sf'];
            $marcadores = implode(',', array_fill(0, count($escrituras), '?'));
            $disparadores = $db->select("SELECT EVENT_OBJECT_TABLE FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_MANIPULATION = 'INSERT' AND EVENT_OBJECT_TABLE IN (" . $marcadores . ')', $escrituras);
            if ($disparadores !== []) {
                throw new \RuntimeException('Hay disparadores de inserción que requieren revisión antes de generar verificaciones.');
            }
            $columna = $db->selectOne("SELECT EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'po_mantenimiento_verificar' AND COLUMN_NAME = 'id'");
            if (!$columna || stripos((string) $columna->EXTRA, 'auto_increment') === false) {
                throw new \RuntimeException('El identificador de verificaciones no es autoincremental.');
            }
            if ((int) ($db->selectOne('SELECT GET_LOCK(?, 0) AS adquirido', [$nombreLock], false)->adquirido ?? 0) !== 1) {
                throw new \RuntimeException('Otra programación de Bitácora está activa.');
            }
        } else {
            $bloqueoPrueba();
        }
        try {
            return $db->transaction(function () use ($tipo, $fecha): array {
                $estaciones = DB::table('tb_estaciones')->where('ubicacion', 1)->orderBy('id')->lockForUpdate()->get(['id']);
                if ($estaciones->isEmpty()) throw new \RuntimeException('No hay estaciones habilitadas para Bitácora.');
                $plan = (new BitacoraProgramacionPlanService())->planificar($tipo, $fecha);
                $resumen = ['tipo' => $tipo, 'fecha' => $fecha->format('Y-m-d'),
                    'candidatos' => count($plan['candidatos']), 'existentes' => 0, 'nuevos' => 0];
                foreach ($plan['candidatos'] as $fila) {
                    if ($fila['existentes'] > 0) {
                        $resumen['existentes']++;
                        continue;
                    }
                    $estacion = (int) $fila['id_estacion'];
                    $equipo = (int) $fila['id_equipo'];
                    $ultimo = DB::table('po_mantenimiento_verificar')->where('id_estacion', $estacion)
                        ->where('id_equipo', $equipo)->orderByDesc('id')->first(['folio', 'fechacreacion']);
                    $folio = $ultimo && substr((string) $ultimo->fechacreacion, 0, 4) === $fecha->format('Y')
                        ? (int) $ultimo->folio + 1 : 1;
                    $id = DB::table('po_mantenimiento_verificar')->insertGetId([
                        'folio' => $folio, 'id_estacion' => $estacion, 'id_equipo' => $equipo,
                        'fechacreacion' => $fecha->format('Y-m-d'), 'horacreacion' => '08:00:00', 'estado' => 0,
                    ]);
                    $this->crearDetalles((int) $id, $estacion, $equipo, $tipo);
                    $resumen['nuevos']++;
                }
                return $resumen;
            }, 3);
        } finally {
            if ($bloqueoPrueba === null) $db->selectOne('SELECT RELEASE_LOCK(?) AS liberado', [$nombreLock], false);
        }
    }

    private function crearDetalles(int $id, int $estacion, int $equipo, string $tipo): void
    {
        if ($tipo === 'semanal' && $equipo === 48) {
            $detectores = DB::table('tb_detector_humo')->where('id_estacion', $estacion)->where('estado', 1)->pluck('id');
            $revisiones = ['Revisión auditiva (Emisión de sonido)', 'Revisión visual (Emisión de luz indicadora)',
                'El funcionamiento del detector es el óptimo', 'Requiere cambios la batería',
                'Se encuentra fijado de forma correcta y sin daños fisicos', 'El equipo requirio ser remplazado'];
            foreach ($detectores as $detector) foreach ($revisiones as $revision) {
                DB::table('po_mantenimiento_detector_humo')->insert(['id_verificar' => $id,
                    'id_detector' => $detector, 'revision' => $revision, 'resultado' => '']);
            }
            return;
        }
        if ($tipo === 'mantenimiento' && $equipo === 20) {
            foreach (DB::table('po_extintores_estacion')->where('id_estacion', $estacion)->where('estado', 1)->pluck('id') as $extintor) {
                DB::table('po_extintores_estacion_detalle')->insert(['id_verificar' => $id, 'id_extintor' => $extintor,
                    'ultima_recarga' => '0000-00-00', 'manometro' => '', 'boquilla_descarga' => '',
                    'manguera' => '', 'funcionalidad' => '', 'observaciones' => '']);
            }
            return;
        }
        if ($tipo !== 'mantenimiento' || $equipo !== 49) {
            foreach (DB::table('po_mantenimiento_detalle')->where('id_lista', $equipo)->orderBy('id')->pluck('id') as $detalle) {
                $resultado = '';
                if ($equipo === 45) {
                    $resultado = (string) (DB::table('po_mantenimiento_verificar as v')
                        ->join('po_mantenimiento_verificar_detalle as d', 'd.id_verificar', '=', 'v.id')
                        ->where('v.id_estacion', $estacion)->where('v.id_equipo', $equipo)
                        ->where('d.id_detalle', $detalle)->orderByDesc('v.id')->value('d.resultado') ?? '');
                }
                DB::table('po_mantenimiento_verificar_detalle')->insert(['id_verificar' => $id,
                    'id_detalle' => $detalle, 'resultado' => $resultado]);
            }
        }
        if ($tipo === 'mantenimiento' && in_array($equipo, [46, 49], true)) {
            foreach (DB::table('tb_tanque_almacenamiento')->where('id_estacion', $estacion)->pluck('id') as $tanque) {
                if ($equipo === 46) {
                    DB::table('po_mantenimiento_prueba_hermeticidad')->insert(['id_verificar' => $id,
                        'id_tanque' => $tanque, 'fecha' => '0000-00-00', 'hora_inicio' => '00:00:00',
                        'hora_termino' => '00:00:00', 'resultado' => '']);
                } else {
                    DB::table('po_mantenimiento_prueba_hermeticidad_sf')->insert(['id_verificar' => $id,
                        'id_tanque' => $tanque, 'hora_inicio' => '00:00:00', 'hora_termino' => '00:00:00',
                        'tirilla_resultado' => '']);
                }
            }
        }
    }
}
