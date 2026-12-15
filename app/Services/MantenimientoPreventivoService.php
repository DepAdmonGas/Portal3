<?php

namespace App\Services;

use App\Models\Estacion;
use App\Models\Sasisopa\MantenimientoVerificar;
use App\Models\Sasisopa\MantenimientoLista;
use App\Renderers\PdfMantenimientoRenderer;
use Dompdf\Canvas;
use Dompdf\Dompdf;
use Dompdf\Options;

class MantenimientoPreventivoService
{
    private const REGISTROS_POR_LOTE = 40;

    public function __construct(
        private readonly int $idestacion
    ) {
    }

    public function generarPdf(): void
    {
        ['id' => $id, 'year' => $year, 'mes' => $mes, 'equipo' => $equipo] = $this->filtros();

        $estacion = Estacion::find($this->idestacion);

        if (!$estacion) {
            throw new \RuntimeException('Estación no encontrada: ' . $this->idestacion);
        }

        $archivos = new MantenimientoPreventivoPdfArchivos();
        $renderer = new PdfMantenimientoRenderer($archivos);
        $incluirPendientes = !$id && !$year && !$mes && !$equipo;
        $pdf = null;

        try {
            $options = new Options();
            $options->set('isRemoteEnabled', false);
            $options->setChroot([PUBLIC_PATH, ROOT_PATH . '/uploads/archivos/mantenimiento', $archivos->directorio()]);
            $options->set('defaultFont', 'Arial');

            foreach ($this->obtenerEquipos($id, $year, $mes, $equipo) as $itemEquipo) {
                $lotes = $this->queryRegistros($id, $year, $mes, $itemEquipo->id, $incluirPendientes)
                    ->lazy(self::REGISTROS_POR_LOTE)->chunk(self::REGISTROS_POR_LOTE);
                foreach ($lotes as $lote) {
                    $registros = $lote->collect();
                    $archivos->prepararEvidencias($registros->flatMap(fn ($registro) => $registro->evidencias)->all());
                    $html = $renderer->htmlInicial($estacion, $pdf === null) . $renderer->renderEquipo($itemEquipo, $registros);
                    $pdf = $this->renderizarLote($html, $options, $pdf);
                }
            }

            if ($pdf === null) {
                $html = $renderer->htmlInicial($estacion) . '<p>No hay registros para los filtros seleccionados.</p>';
                $pdf = $this->renderizarLote($html, $options);
            }
            $pdf->add_info('Title', 'Mantenimiento Preventivo');
            $contenido = $pdf->output();
        } finally {
            $archivos->limpiar();
        }

        header('Content-Type: application/pdf');
        header('Content-Length: ' . strlen($contenido));
        header('Content-Disposition: attachment; filename="Reporte_Mantenimiento_Preventivo.pdf"');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        echo $contenido;
    }

    private function renderizarLote(string $html, Options $options, ?Canvas $pdf = null): Canvas
    {
        $dompdf = new Dompdf($options);
        $dompdf->setPaper('LEGAL', 'landscape');
        if ($pdf !== null) {
            // El lote dibuja sus páginas en el mismo PDF con su propio árbol HTML.
            $pdf->new_page();
            $dompdf->setCanvas($pdf);
            $dompdf->getFontMetrics()->setCanvas($pdf);
        }

        $dompdf->loadHtml($html . '</body></html>', 'UTF-8');
        $dompdf->render();
        $pdf = $dompdf->getCanvas();
        unset($dompdf);
        gc_collect_cycles();

        return $pdf;
    }

    private function queryRegistros(?int $id, ?int $year, ?int $mes, int $equipoId, bool $incluirPendientes): \Illuminate\Database\Eloquent\Builder
    {
        return MantenimientoVerificar::query()
            ->with([
                'fechaFin',
                'detalles.catalogo.sublista',
                'firmas.usuario:id,nombre,firma',
                'evidencias',
                'extintores.extintor',
                'tanques',
                'pruebasHermeticidad.tanque',
                'detectoresHumo.detector',
            ])
            ->where('id_estacion', $this->idestacion)
            ->where('id_equipo', $equipoId)
            ->when($id,fn ($q) => $q->where('id', $id))
            ->when($year, fn($q) => $q->whereYear('fechacreacion', $year))
            ->when($mes, fn($q) => $q->whereMonth('fechacreacion', $mes))
            ->when(!$incluirPendientes, fn($q) => $q->where('estado', '>=', 1))
            ->orderBy('folio')
            ->orderBy('id');
    }

    private function obtenerEquipos(?int $id, ?int $year, ?int $mes, mixed $equipo): \Illuminate\Support\Collection
    {

      if ($id) {

        $mantenimiento = MantenimientoVerificar::query()
            ->select('id_equipo')
            ->where('id_estacion', $this->idestacion)
            ->find($id);

        if (!$mantenimiento) {
            return collect();
        }

        return MantenimientoLista::query()
            ->where('id', $mantenimiento->id_equipo)
            ->get();
    }

    return MantenimientoLista::query()

        ->when(
            !empty($equipo),
            fn ($q) => $q->where('id', $equipo)
        )

        ->whereHas('verificaciones', function ($q) use ($year, $mes) {

            $q->where('id_estacion', $this->idestacion)

                ->when(
                    $year,
                    fn ($qq) => $qq->whereYear('fechacreacion', $year)
                )

                ->when(
                    $mes,
                    fn ($qq) => $qq->whereMonth('fechacreacion', $mes)
                );
        })

        ->orderBy('num_lista')
        ->get();
    }

    private function filtros(): array
    {
        return [
            'id' => sanitize_input($_GET['id'] ?? null, 'int'),
            'year' => sanitize_input($_GET['year'] ?? null, 'int'),
            'mes' => sanitize_input($_GET['mes'] ?? null, 'int'),
            'equipo' => $_GET['equipo'] ?? '',
        ];
    }
}
