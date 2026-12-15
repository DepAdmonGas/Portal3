<?php

namespace App\Services;

use App\Models\Operativo\OpReciboNominaAguinaldo;
use App\Models\Operativo\OpReciboNominaV2;
use DomainException;
use Illuminate\Database\Capsule\Manager as DB;
use RuntimeException;

class PeriodoAguinaldoService
{
    private const TABLA = 'op_recibo_nomina_aguinaldo_periodos';

    public static function semanasDeDiciembre(int $year): array
    {
        $semanas = [];
        $total = RecibosNominaService::getTotalSemanasPeriodo($year);

        for ($semana = 1; $semana <= $total; $semana++) {
            $rango = RecibosNominaService::getRangoFechasSemana($year, $semana);
            if ($rango['inicio'] <= "$year-12-31" && $rango['fin'] >= "$year-12-01") {
                $semanas[$semana] = $rango;
            }
        }

        return $semanas;
    }

    public static function disponible(): bool
    {
        return DB::schema()->hasTable(self::TABLA);
    }

    public static function configuracion(int $year): ?object
    {
        return self::disponible() ? DB::table(self::TABLA)->where('year', $year)->first() : null;
    }

    public static function semanaVigente(int $year, ?object $configuracion): int
    {
        return $configuracion
            ? (int)$configuracion->semana
            : ($year === 2026 ? 49 : RecibosNominaService::getUltimaSemanaYear($year));
    }

    public static function tieneRecibosSemanales(int $year): bool
    {
        return OpReciboNominaV2::query()->where('year', $year)->where('descripcion', 'Semana')
            ->where('doc_nomina_aguinaldo', '<>', '')->exists()
            || OpReciboNominaAguinaldo::query()->where('year', $year)->where('descripcion', 'Semana')
                ->where('doc_nomina_aguinaldo', '<>', '')->exists();
    }

    public static function guardar(int $year, int $semana, int $usuario): void
    {
        self::conBloqueoAnual($year, static function () use ($year, $semana, $usuario): void {
            if (!self::disponible()) {
                throw new RuntimeException('La tabla de configuración de aguinaldo no está disponible.');
            }

            $configuracion = self::configuracion($year);
            if ($configuracion && $semana === (int)$configuracion->semana) {
                return;
            }
            if (!isset(self::semanasDeDiciembre($year)[$semana])) {
                throw new DomainException('Selecciona una semana que incluya días de diciembre.');
            }
            if (self::tieneRecibosSemanales($year)) {
                throw new DomainException('No se puede mover la semana porque ya hay recibos de aguinaldo cargados para ese año.');
            }

            DB::table(self::TABLA)->upsert([[
                'year' => $year,
                'semana' => $semana,
                'actualizado_por' => $usuario,
                'actualizado_en' => date('Y-m-d H:i:s'),
            ]], ['year'], ['semana', 'actualizado_por', 'actualizado_en']);
        });
    }

    public static function conBloqueoAnual(int $year, callable $accion): mixed
    {
        $db = DB::connection();
        $key = 'portal3:aguinaldo:' . sha1($db->getDatabaseName()) . ':' . $year;
        if ((int)($db->selectOne('SELECT GET_LOCK(?, 5) AS adquirido', [$key], false)->adquirido ?? 0) !== 1) {
            throw new RuntimeException('No fue posible adquirir el bloqueo anual de aguinaldo.');
        }

        try {
            return $accion();
        } finally {
            $db->selectOne('SELECT RELEASE_LOCK(?)', [$key], false);
        }
    }
}
