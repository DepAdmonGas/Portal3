<?php

namespace App\Renderers;

use App\Models\Estacion;
use App\Renderers\EquipoRenderers\EquipoRendererFactory;
use App\Services\MantenimientoPreventivoPdfArchivos;

class PdfMantenimientoRenderer
{
    private const EQUIPO_EXTINTORES = 20;

    private EquipoRendererFactory $rendererFactory;
    private array $imagenesLocales = [];

    public function __construct(private readonly MantenimientoPreventivoPdfArchivos $archivos)
    {
        $this->rendererFactory = new EquipoRendererFactory();
    }

    public function htmlInicial(Estacion $estacion, bool $incluirEncabezado = true): string
    {
        $encabezado = '';
        if ($incluirEncabezado) {
            $logo = $this->imagenLocal(PUBLIC_PATH . '/assets/images/logos', 'Logo.png');
            $logoHtml = $logo ? '<img src="' . $logo . '" style="width:300px;">' : '';
            $encabezado = <<<HTML
                <div class="text-center">{$logoHtml}</div>
                <div class="text-center"><strong>Mantenimiento Preventivo</strong></div>
                <div class="text-center"><strong>{$estacion->permisocre}</strong></div>
                <div class="text-center">{$estacion->razonsocial}</div>
                <div class="text-center">{$estacion->direccioncompleta}</div>
                <div class="text-center">Código: DLES/SA/002</div>
            HTML;
        }

        return <<<HTML
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset="UTF-8">
            <style>
                @page { margin: 0.5cm 1cm; }
                body { margin: 0; font-family: Arial, Helvetica, sans-serif; color: #212529; font-size: 0.8em; }
                table { width: 100%; border-collapse: collapse; }
                th, td { border: 1px solid #dee2e6; padding: 5px; vertical-align: top; }
                .text-center { text-align: center; }
                .table-active { background: #f5f5f5; }
                .table-danger { background: #f5c6cb; }
                .page-break { page-break-before: always; }
                .firma { width: 100px; height: auto; }
                .evidencia { width: 300px; height: 300px; object-fit: cover; padding: 5px; }
                .mt-3 { margin-top: 15px; }
                .mt-4 { margin-top: 20px; }
            </style>
        </head>
        <body>
            {$encabezado}
        HTML;
    }

    public function renderEquipo(object $equipo, \Illuminate\Support\Collection $registros): string
    {
        $html = '<div class="mt-4">';
        $html .= '<div style="font-size:18px;">Equipo: <strong>' . $equipo->detalle . '</strong></div>';
        $html .= '</div>';

        foreach ($registros as $registro) {
            $html .= $this->renderRegistro($registro);
        }

        return $html;
    }

    private function renderRegistro(object $registro): string
    {
        if ($registro->id_equipo === self::EQUIPO_EXTINTORES) {
            return $this->renderRegistroExtintor($registro);
        }

        $firmaRealiza = $registro->firmas->where('tipo_firma', 'FPR')->first();
        $firmaSupervisa = $registro->firmas->where('tipo_firma', 'FPS')->first();
        $estado = $registro->estado == 2 ? 'table-danger' : '';
        $folio = str_pad($registro->folio, 3, '0', STR_PAD_LEFT);
        $fechaFin = $registro->fechaFin;

        $fecha = $fechaFin?->fechafin
            ? formatearFecha($fechaFin->fechafin)
            : '';

        $hora = $fechaFin?->horafin
            ? date('g:i a', strtotime($fechaFin->horafin))
            : '';

        $observaciones = $fechaFin?->observaciones ?? '';

        $detalleHtml = $this->rendererFactory
            ->create($registro->id_equipo)
            ->render($registro);

        return <<<HTML
        <table class="mt-3">
            <tr class="table-active">
                <th width="70">Folio</th>
                <th width="100">Fecha</th>
                <th width="80">Hora</th>
                <th>Equipo y Resultado</th>
                <th width="130">Observaciones</th>
                <th width="90">Realiza</th>
                <th width="90">Supervisa</th>
            </tr>
            <tr>
                <td class="text-center {$estado}"><strong>{$folio}</strong></td>
                <td class="text-center {$estado}">{$fecha}</td>
                <td class="text-center {$estado}">{$hora}</td>
                <td class="{$estado}" style="font-size:0.75em;">{$detalleHtml}</td>
                <td class="text-center {$estado}" style="font-size:0.75em;">{$observaciones}</td>
                <td class="text-center" style="font-size:0.75em;">{$this->renderFirma($firmaRealiza)}</td>
                <td class="text-center" style="font-size:0.75em;">{$this->renderFirma($firmaSupervisa)}</td>
            </tr>
            {$this->renderEvidencias($registro)}
        </table>
        HTML;
    }

    private function renderRegistroExtintor(object $registro): string
    {
        $firmaRealiza = $registro->firmas->where('tipo_firma', 'FPR')->first();
        $firmaSupervisa = $registro->firmas->where('tipo_firma', 'FPS')->first();
        $folio = str_pad($registro->folio, 3, '0', STR_PAD_LEFT);
        $fechaFin = $registro->fechaFin;

        $fecha = $fechaFin?->fechafin
            ? formatearFecha($fechaFin->fechafin)
            : '';

        $hora = $fechaFin?->horafin
            ? date('g:i a', strtotime($fechaFin->horafin))
            : '';

        $observaciones = $fechaFin?->observaciones ?? '';

        $html = '
        <table class="mt-3">
            <tr>
                <th width="70">Folio</th>
                <th width="100">Fecha</th>
                <th width="80">Hora</th>
                <th>Observaciones</th>
                <th width="140">Realiza</th>
                <th width="140">Supervisa</th>
            </tr>
            <tr>
                <td class="text-center"><strong>' . $folio . '</strong></td>
                <td class="text-center">' . $fecha . '</td>
                <td class="text-center">' . $hora . '</td>
                <td>' . $observaciones . '</td>
                <td class="text-center">' . $this->renderFirma($firmaRealiza) . '</td>
                <td class="text-center">' . $this->renderFirma($firmaSupervisa) . '</td>
            </tr>
        </table>';

        $html .= $this->rendererFactory
            ->create($registro->id_equipo)
            ->render($registro);

        $html .= $this->renderEvidenciasExtintor($registro);

        return $html;
    }

    private function renderEvidenciasExtintor(object $registro): string
    {
        if ($registro->evidencias->isEmpty()) {
            return '';
        }

        $imagenes = $this->imagenesEvidencias($registro);

        if (empty($imagenes)) {
            return '';
        }

        return '<div class="mt-3"><strong>Evidencias</strong></div><div>' . $imagenes . '</div>';
    }

    private function renderFirma(?object $firma): string
    {
        if (!$firma) {
            return '';
        }

        $directorio = PUBLIC_PATH . '/uploads/firma-personal';
        $src = $this->imagenLocal($directorio, (string)($firma->usuario?->firma ?? ''))
            ?: $this->imagenLocal($directorio, (string)($firma->imagen_firma ?? ''));
        $imagen = $src ? '<img class="firma" src="' . $src . '">' : '<div>Firma no disponible</div>';

        return $imagen . '<div style="font-size:11px;">' . $this->escapar((string)$firma->nombre) . '</div>';
    }

    private function renderEvidencias(object $registro): string
    {
        if ($registro->evidencias->isEmpty()) {
            return '';
        }

        $imagenes = $this->imagenesEvidencias($registro);

        if (empty($imagenes)) {
            return '';
        }

        return <<<HTML
        <tr>
            <td colspan="7">
                <div><strong>Evidencias</strong></div>
                {$imagenes}
            </td>
        </tr>
        HTML;
    }

    private function imagenesEvidencias(object $registro): string
    {
        $imagenes = '';
        foreach ($registro->evidencias as $evidencia) {
            $archivo = $this->archivos->evidencia($evidencia);
            if ($archivo !== '') {
                $src = $this->escapar('file://' . str_replace('\\', '/', $archivo));
                $imagenes .= '<img class="evidencia" src="' . $src . '">';
                continue;
            }

            $url = base_url() . '/sasisopa/control-actividades-procesos/mantenimiento-preventivo/evidencias/descargar/'
                . (int)$evidencia->id;
            $imagenes .= '<div><a href="' . $this->escapar($url) . '">Evidencia no disponible al generar el PDF</a></div>';
        }
        return $imagenes;
    }

    private function imagenLocal(string $directorio, string $nombre): string
    {
        if ($nombre === '' || $nombre !== basename(str_replace('\\', '/', $nombre))) {
            return '';
        }

        $clave = $directorio . '/' . $nombre;
        if (isset($this->imagenesLocales[$clave])) {
            return $this->imagenesLocales[$clave];
        }

        $base = realpath($directorio);
        $archivo = $base === false ? false : realpath($base . DIRECTORY_SEPARATOR . $nombre);
        if ($archivo === false || !str_starts_with($archivo, $base . DIRECTORY_SEPARATOR) || !is_file($archivo)
            || !is_readable($archivo) || !in_array(strtolower(pathinfo($archivo, PATHINFO_EXTENSION)), ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
            return $this->imagenesLocales[$clave] = '';
        }

        return $this->imagenesLocales[$clave] = $this->escapar('file://' . str_replace('\\', '/', $archivo));
    }

    private function escapar(string $texto): string
    {
        return htmlspecialchars($texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
