<?php

namespace App\Services;

use App\Models\Sasisopa\AnalisisRiesgo;
use App\Models\Sasisopa\AnalisisRiesgoAnexo;
use Illuminate\Database\Capsule\Manager as DB;

class AnalisisRiesgoService
{
    private const DIRECTORIO = __DIR__ . '/../../public/uploads/archivos/analisis-riesgo/';

    public static function guardar(int $idEstacion, int $id, string $fecha, string $descripcion, array $archivo): void
    {
        $nombre = null;
        try {
            DB::connection()->transaction(static function () use ($idEstacion, $id, $fecha, $descripcion, $archivo, &$nombre): void {
                $analisis = $id === 0
                    ? new AnalisisRiesgo(['id_estacion' => $idEstacion])
                    : AnalisisRiesgo::where('id_estacion', $idEstacion)->lockForUpdate()->findOrFail($id);

                $nombre = self::guardarDocumento($archivo, $id === 0);
                $analisis->fecha = $fecha;
                $analisis->descripcion = $descripcion;
                if ($nombre !== null) {
                    $analisis->documento = $nombre;
                }
                $analisis->save();
            });
        } catch (\Throwable $e) {
            if ($nombre !== null) {
                @unlink(self::DIRECTORIO . $nombre);
            }
            throw $e;
        }
    }

    public static function eliminar(int $idEstacion, int $id): void
    {
        DB::connection()->transaction(static function () use ($idEstacion, $id): void {
            $analisis = AnalisisRiesgo::where('id_estacion', $idEstacion)->lockForUpdate()->findOrFail($id);
            AnalisisRiesgoAnexo::where('id_analisis', $analisis->id)->delete();
            $analisis->delete();
        });
    }

    private static function guardarDocumento(array $archivo, bool $obligatorio): ?string
    {
        $error = $archivo['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_NO_FILE && !$obligatorio) {
            return null;
        }
        if ($error === UPLOAD_ERR_NO_FILE) {
            throw new \DomainException('Selecciona el documento PDF del análisis.');
        }
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            || ($archivo['size'] ?? 0) > 10 * 1024 * 1024) {
            throw new \DomainException('El documento no puede superar los 10 MB.');
        }

        $temporal = $archivo['tmp_name'] ?? '';
        if ($error !== UPLOAD_ERR_OK || !is_string($temporal) || !is_uploaded_file($temporal)) {
            throw new \DomainException('No se pudo recibir el documento.');
        }
        if (!(new FileValidatorService())->isValidMimeType($temporal, ['application/pdf'])) {
            throw new \DomainException('El documento debe ser un archivo PDF.');
        }

        if (!is_dir(self::DIRECTORIO) && !@mkdir(self::DIRECTORIO, 0775, true) && !is_dir(self::DIRECTORIO)) {
            throw new \RuntimeException('Carpeta de ARSH no disponible.');
        }
        $nombre = 'ARSH-' . bin2hex(random_bytes(16)) . '.pdf';
        if (!move_uploaded_file($temporal, self::DIRECTORIO . $nombre)) {
            throw new \RuntimeException('El documento de ARSH no se pudo almacenar.');
        }
        return $nombre;
    }
}
