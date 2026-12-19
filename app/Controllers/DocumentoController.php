<?php

namespace App\Controllers;

use App\Models\Sgm\ControlDocumental;

class DocumentoController
{

    public static function validaDocumento(string $nombre, int $idEstacion): array
    {
        if ($idEstacion <= 0) {
            return ['archivo' => ''];
        }

        $documento = ControlDocumental::query()
            ->with('documento')
            ->where('id_estacion', $idEstacion)
            ->whereHas('documento', function ($query) use ($nombre) {
                $query->where('nombre', $nombre);
            })
            ->latest('fecha')
            ->first();

        $nombreArchivo = basename(rawurldecode(trim((string) ($documento?->archivo ?? ''))));
        if ($nombreArchivo === '' || $nombreArchivo === '.') {
            return ['archivo' => ''];
        }

        $rutaArchivo = dirname(__DIR__, 2)
            . '/public/uploads/archivos/FormatosSGM/'
            . $nombreArchivo;
        if (!is_file($rutaArchivo) || !is_readable($rutaArchivo)) {
            return ['archivo' => ''];
        }

        return [
            'archivo' => '/uploads/archivos/FormatosSGM/' . rawurlencode($nombreArchivo),
        ];
    }
}
