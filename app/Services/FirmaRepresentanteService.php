<?php

namespace App\Services;

class FirmaRepresentanteService
{
    public static function rutaImagen(?string $archivo): ?string
    {
        $nombre = basename(str_replace('\\', '/', trim((string) $archivo)));
        $directorio = realpath(dirname(__DIR__, 2) . '/public/uploads/firma-personal');
        $ruta = $nombre !== '' && $directorio ? realpath($directorio . DIRECTORY_SEPARATOR . $nombre) : false;
        if (!$ruta || !str_starts_with($ruta, $directorio . DIRECTORY_SEPARATOR) || !is_file($ruta) || !is_readable($ruta)) return null;
        $imagen = @getimagesize($ruta);
        return $imagen && in_array($imagen['mime'] ?? '', ['image/png', 'image/jpeg'], true) ? $ruta : null;
    }

    /** Retira la firma incorporada en el fondo SASISOPA. */
    public static function limpiarFondoReconocimiento(\FPDF $pdf): void
    {
        $pdf->SetFillColor(255, 255, 255);
        $pdf->Rect(173, 157, 50, 14, 'F');
        $pdf->SetDrawColor(0, 0, 0);
        $pdf->SetLineWidth(0.3);
        $pdf->Line(174.2, 168.8, 220.2, 168.8);
    }

    /** Estampa la firma de la estación en cada página del reconocimiento. */
    public static function firmaReconocimiento(\FPDF $pdf, ?string $archivo): void
    {
        $ruta = self::rutaImagen($archivo);
        if ($ruta !== null) {
            [$ancho, $alto, $tipo] = getimagesize($ruta);
            $escala = min(45 / $ancho, 15 / $alto);
            $w = $ancho * $escala;
            $h = $alto * $escala;
            $pdf->Image($ruta, 197 - $w / 2, 167.5 - $h, $w, $h, $tipo === IMAGETYPE_PNG ? 'PNG' : 'JPEG');
            return;
        }
        $pdf->SetTextColor(108, 117, 125);
        $pdf->SetFont('Arial', '', 7);
        $pdf->SetXY(174, 160);
        $texto = trim((string) $archivo) === '' ? 'Sin firma registrada' : 'Imagen de firma no disponible';
        $pdf->Cell(46, 4, $texto, 0, 0, 'C');
        $pdf->SetTextColor(0, 0, 0);
    }

    /** Imagen registrada para la estación, o un estado explícito si falta. */
    public static function imagenPdf(?string $archivo): string
    {
        $archivo = trim((string) $archivo);
        if ($archivo === '') return '<span style="color:#6c757d;">Sin firma registrada.</span>';

        $nombre = basename(str_replace('\\', '/', $archivo));
        $directorio = realpath(dirname(__DIR__, 2) . '/public/uploads/firma-personal');
        $ruta = $directorio ? realpath($directorio . DIRECTORY_SEPARATOR . $nombre) : false;
        if (!$ruta || !str_starts_with($ruta, $directorio . DIRECTORY_SEPARATOR) || !is_file($ruta) || !is_readable($ruta)) {
            return '<span style="color:#6c757d;">La imagen de la firma no está disponible.</span>';
        }
        $contenido = @file_get_contents($ruta);
        $imagen = $contenido !== false ? @getimagesizefromstring($contenido) : false;
        if (!$imagen || !in_array($imagen['mime'] ?? '', ['image/png', 'image/jpeg', 'image/gif'], true)) {
            return '<span style="color:#6c757d;">La imagen de la firma no está disponible.</span>';
        }
        return '<img src="data:' . $imagen['mime'] . ';base64,' . base64_encode($contenido) . '" width="120" alt="Firma del representante legal">';
    }
}
