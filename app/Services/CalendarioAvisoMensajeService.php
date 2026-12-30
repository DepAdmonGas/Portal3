<?php

declare(strict_types=1);

namespace App\Services;

final class CalendarioAvisoMensajeService
{
    /** @return array{modulo:string,titulo:string,mensaje:string,mensaje_html:string,url:string} */
    public static function construir(array $destinatario): array
    {
        $modulo = mb_strtolower(trim((string) ($destinatario['modulo'] ?? '')));
        if (!in_array($modulo, ['sasisopa', 'sgm'], true)) {
            throw new \InvalidArgumentException('El módulo del aviso de calendario no es válido.');
        }
        $etiqueta = mb_strtoupper($modulo);
        $estacion = trim((string) ($destinatario['estacion'] ?? ''));
        if ($estacion === '') {
            throw new \InvalidArgumentException('La estación del aviso de calendario no es válida.');
        }
        $estacionEtiqueta = trim((string) preg_replace('/^estaci[oó]n\s*[:\-]?\s*/iu', '', $estacion));
        if ($estacionEtiqueta === '') {
            $estacionEtiqueta = $estacion;
        }
        $actividades = max(0, (int) ($destinatario['actividades'] ?? 0));
        $cursos = max(0, (int) ($destinatario['cursos'] ?? 0));
        $total = $actividades + $cursos;
        $ruta = $modulo === 'sasisopa' ? '/sasisopa/calendario' : '/sgm/calendario';
        $base = rtrim(trim((string) ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: '')), '/');
        $url = $base !== '' ? $base . $ruta : $ruta;
        $titulo = "Pendientes vencidos · {$etiqueta} · {$estacionEtiqueta}";
        $encabezado = "📅 Calendario · {$etiqueta}";
        $detalle = "📌 Te compartimos el resumen de los registros que siguen pendientes en el calendario.\n\n"
            . "⛽ Estación: {$estacionEtiqueta}\n"
            . "⚠️ Pendientes vencidos: {$total}\n"
            . "📋 Actividades: {$actividades}\n"
            . "🎓 Cursos: {$cursos}\n\n"
            . "👉 Abrir calendario {$etiqueta}: {$url}";
        $mensaje = $encabezado . "\n\n" . $detalle;

        $escape = static fn (string $texto): string => htmlspecialchars($texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $enlace = '<a href="' . $escape($url) . '">Abrir calendario ' . $etiqueta . '</a>';
        $mensajeHtml = $escape($encabezado) . "\n\n"
            . '📌 Te compartimos el resumen de los registros que siguen pendientes en el calendario.' . "\n\n"
            . '⛽ <b>Estación:</b> ' . $escape($estacionEtiqueta) . "\n"
            . '⚠️ <b>Pendientes vencidos:</b> ' . $total . "\n"
            . '📋 <b>Actividades:</b> ' . $actividades . "\n"
            . '🎓 <b>Cursos:</b> ' . $cursos . "\n\n"
            . '👉 ' . $enlace;

        return ['modulo' => $etiqueta, 'titulo' => $titulo, 'mensaje' => $mensaje,
            'mensaje_html' => $mensajeHtml, 'url' => $url];
    }

    private static function plural(int $cantidad, string $singular, string $plural): string
    {
        return $cantidad === 1 ? $singular : $plural;
    }
}
