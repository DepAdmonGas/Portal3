<?php

namespace App\Models\Sasisopa;

use App\Services\RequisitosLegalesStorageService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class RequisitosLegalesCalendario extends Model
{
    public const NIVELES_GOBIERNO = ['Municipal', 'Estatal', 'Federal', 'Varios'];

    protected $table = 'rl_requisitos_legales_calendario';
    protected $primaryKey = 'id';
    public $timestamps = false;

    protected $fillable = [
        'id_estacion',
        'id_requisito_legal',
        'nivel_gobierno',
        'requisito_legal',
        'vigencia',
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
        'diciembre',
        'estado',
    ];

    protected $casts = [
        'id' => 'integer',
        'id_estacion' => 'integer',
        'id_requisito_legal' => 'integer',
        'enero' => 'integer',
        'febrero' => 'integer',
        'marzo' => 'integer',
        'abril' => 'integer',
        'mayo' => 'integer',
        'junio' => 'integer',
        'julio' => 'integer',
        'agosto' => 'integer',
        'septiembre' => 'integer',
        'octubre' => 'integer',
        'noviembre' => 'integer',
        'diciembre' => 'integer',
        'estado' => 'integer',
    ];

    public function requisito(): BelongsTo
    {
        return $this->belongsTo(
            RequisitosLegalesLista::class,
            'id_requisito_legal',
            'id'
        );
    }

    public function matriz(): HasMany
    {
        return $this->hasMany(
            RequisitosLegalesMatriz::class,
            'idcalendario',
            'id'
        );
    }

    public function matrizReciente(): HasOne
    {
        return $this->hasOne(
            RequisitosLegalesMatriz::class,
            'idcalendario',
            'id'
        )
            ->where('estado', 1)
            ->latestOfMany('id');
    }

    public static function ToRequisitosTodos($id, $modulo): array
    {

        $result = [];

        foreach (self::NIVELES_GOBIERNO as $nivel) {
            $result[$nivel] = self::ToRequisitos($id, $nivel, $modulo);
        }

        return $result;
    }

    public function scopeParaCumplimiento(Builder $query, ?int $idEstacion, int $modulo): Builder
    {
        return $query->with('matrizReciente')
            ->where('id_estacion', $idEstacion)
            ->where('estado', 1)
            ->whereHas('requisito', fn (Builder $catalogo) => $catalogo->where('sgm', $modulo));
    }

    public static function puntajeCumplimiento(bool $acuse, bool $requisito): int
    {
        return $requisito ? 100 : ($acuse ? 50 : 0);
    }

    public static function ToRequisitos($id, $NGobierno, $modulo): array
    {
        $ToReFin = 0;
        $TotalCmp = 0;

        $calendarios = self::paraCumplimiento($id, $modulo)
            ->where('nivel_gobierno', $NGobierno)
            ->get();

        foreach ($calendarios as $calendario) {

            $matriz = $calendario->matrizReciente;

            $acuse = '';
            $requisito = '';

            if ($matriz) {
                $acuse = trim($matriz->acusepdf ?? '');
                $requisito = trim($matriz->requisitolegalpdf ?? '');
            }

            $ToReFin += (int) ($requisito !== '');
            $TotalCmp += self::puntajeCumplimiento($acuse !== '', $requisito !== '');
        }

        $total = $calendarios->count();

        return [
            "ToReFin" => $ToReFin,
            "ToRe" => $total,
            "Cumplimiento" => $total > 0
                ? round($TotalCmp / $total, 0)
                : 0
        ];
    }

    //--------------------------------------------------------------------

    public static function NivelGobierno($NGobierno, $IDEstacion, $modulo)
    {
        $calendarios = self::with(['requisito', 'matrizReciente'])
            ->where('id_estacion', $IDEstacion)
            ->where('nivel_gobierno', $NGobierno)
            ->where('estado', 1)
            ->whereHas('requisito', function ($q) use ($modulo) {
                $q->where('sgm', $modulo);
            })
            ->get();

        return $calendarios->map(function ($item) {

            if ($item->id_requisito_legal == 0) {
                $dependencia = 'S/I';
                $requisito = $item->requisito_legal;
            } else {
                $dependencia = optional($item->requisito)->dependencia ?? 'S/I';
                $requisito = optional($item->requisito)->permiso ?? 'S/I';
            }

            $matriz = $item->matrizReciente;

            $fechaEmision = $matriz?->fecha_emision
                ? $matriz->fecha_emision->format('Y-m-d')
                : null;

            $fechaVencimiento = $matriz?->fecha_vencimiento
                ? $matriz->fecha_vencimiento->format('Y-m-d')
                : null;

            $acuse = trim($matriz->acusepdf ?? '');
            $req = trim($matriz->requisitolegalpdf ?? '');
            $acuseDisponible = $acuse !== ''
                && RequisitosLegalesStorageService::resolveReadablePath($acuse) !== null;
            $requisitoDisponible = $req !== ''
                && RequisitosLegalesStorageService::resolveReadablePath($req) !== null;

            if ($acuse === '' && $req === '') {
                $cumplimiento = 0;
            } elseif ($acuse !== '' && $req === '') {
                $cumplimiento = 50;
            } else {
                $cumplimiento = 100;
            }

            $meses = [
                'enero' => 'Enero',
                'febrero' => 'Febrero',
                'marzo' => 'Marzo',
                'abril' => 'Abril',
                'mayo' => 'Mayo',
                'junio' => 'Junio',
                'julio' => 'Julio',
                'agosto' => 'Agosto',
                'septiembre' => 'Septiembre',
                'octubre' => 'Octubre',
                'noviembre' => 'Noviembre',
                'diciembre' => 'Diciembre',
            ];

            $renovacion = collect($meses)
                ->filter(fn($label, $campo) => $item->$campo == 1)
                ->values()
                ->implode(', ');

            return [
                'id' => $item->id,
                'matrix_id' => $matriz?->id,
                'dependencia' => $dependencia,
                'permiso' => $requisito,
                'vigencia' => $item->vigencia,
                'fecha_emision' => $fechaEmision,
                'fecha_vencimiento' => $fechaVencimiento,
                'acuse_file' => $acuse,
                'acuse_disponible' => $acuseDisponible,
                'requisito_file' => $req,
                'requisito_disponible' => $requisitoDisponible,
                'renovacion' => $renovacion,
                'cumplimiento' => $cumplimiento
            ];
        });
    }
}
