<?php

namespace App\Services;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Pool;
use Psr\Http\Message\ResponseInterface;

class MantenimientoPreventivoPdfArchivos
{
    private const MAX_BYTES = 10 * 1024 * 1024;
    private const HOST_HISTORICO = 'portal.admongas.com.mx';
    private const CARPETAS_HISTORICAS = [
        '/portal-sasisopa/archivos/mantenimiento',
        '/bitacora-api-app/app/Mantenimiento/Archivos',
        '/bitacora-api-app/app/Mantenimiento/ImagenTirilla',
        '/bitacora-api-app/app/Mantenimiento',
    ];

    private string $directorio;
    private array $temporales = [];
    private array $rutasLocales = [];
    private array $rutasHistoricas = [];
    private bool $historicoDisponible = true;

    public function __construct(private ?ClientInterface $cliente = null)
    {
        $this->directorio = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'portal3-mantenimiento-' . bin2hex(random_bytes(12));
        if (!mkdir($this->directorio, 0700)) {
            throw new \RuntimeException('No se pudo preparar la generación del PDF.');
        }
    }

    public function directorio(): string
    {
        return $this->directorio;
    }

    public function guardar(string $contenido, string $extension): string
    {
        $ruta = $this->directorio . DIRECTORY_SEPARATOR . (count($this->temporales) + 1) . $extension;
        $this->temporales[] = $ruta;
        if (file_put_contents($ruta, $contenido) !== strlen($contenido)) {
            throw new \RuntimeException('No se pudo escribir un archivo temporal del reporte.');
        }
        return $ruta;
    }

    public function limpiar(): void
    {
        foreach ($this->temporales as $ruta) {
            if (is_file($ruta)) {
                unlink($ruta);
            }
        }
        rmdir($this->directorio);
    }

    public function prepararEvidencias(array $evidencias): void
    {
        if (!$this->historicoDisponible) {
            return;
        }
        $pendientes = [];
        foreach ($evidencias as $evidencia) {
            $url = $this->urlHistorica($evidencia);
            if ($url !== '' && !array_key_exists($url, $this->rutasHistoricas) && $this->evidenciaLocal($evidencia) === '') {
                $pendientes[$url] = $url;
            }
        }
        if (!$pendientes) {
            return;
        }

        $cliente = $this->cliente ??= new Client();
        $opciones = [
            'allow_redirects' => false,
            'http_errors' => false,
            'connect_timeout' => 2,
            'timeout' => 5,
            'on_headers' => static function ($respuesta): void {
                if ($respuesta instanceof ResponseInterface && (int)$respuesta->getHeaderLine('Content-Length') > self::MAX_BYTES) {
                    throw new \RuntimeException('Evidencia superior al tamaño permitido.');
                }
            },
        ];
        $peticiones = static function () use ($cliente, $pendientes, $opciones): iterable {
            foreach ($pendientes as $url) {
                yield $url => static fn () => $cliente->requestAsync('GET', $url, $opciones);
            }
        };
        $fallosConexion = 0;
        $pool = new Pool($cliente, $peticiones(), [
            'concurrency' => 20,
            'fulfilled' => function (ResponseInterface $respuesta, string $url): void {
                $bytes = $respuesta->getStatusCode() === 200
                    ? $respuesta->getBody()->read(self::MAX_BYTES + 1)
                    : '';
                $this->rutasHistoricas[$url] = $this->guardarImagen($bytes);
            },
            'rejected' => function ($motivo, string $url) use (&$fallosConexion): void {
                $this->rutasHistoricas[$url] = '';
                if ($motivo instanceof ConnectException) {
                    $fallosConexion++;
                }
            },
        ]);
        $pool->promise()->wait();
        $this->historicoDisponible = $fallosConexion < count($pendientes);
    }

    public function evidencia(object $evidencia): string
    {
        return $this->evidenciaLocal($evidencia) ?: ($this->rutasHistoricas[$this->urlHistorica($evidencia)] ?? '');
    }

    private function evidenciaLocal(object $evidencia): string
    {
        $ruta = parse_url((string)$evidencia->url, PHP_URL_PATH);
        $nombre = $ruta ? rawurldecode(basename($ruta)) : (string)$evidencia->nombre;
        if (array_key_exists($nombre, $this->rutasLocales)) {
            return $this->rutasLocales[$nombre];
        }
        if ($nombre !== '' && $nombre === basename(str_replace('\\', '/', $nombre))) {
            foreach ([PUBLIC_PATH, ROOT_PATH] as $raiz) {
                $base = realpath($raiz . '/uploads/archivos/mantenimiento');
                $archivo = $base === false ? false : realpath($base . DIRECTORY_SEPARATOR . $nombre);
                if ($archivo !== false && str_starts_with($archivo, $base . DIRECTORY_SEPARATOR) && is_file($archivo)
                    && is_readable($archivo) && in_array(strtolower(pathinfo($archivo, PATHINFO_EXTENSION)), ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
                    return $this->rutasLocales[$nombre] = $archivo;
                }
            }
        }
        return $this->rutasLocales[$nombre] = '';
    }

    private function urlHistorica(object $evidencia): string
    {
        $partes = parse_url((string)$evidencia->url);
        if (strtolower($partes['host'] ?? '') !== self::HOST_HISTORICO
            || !in_array(strtolower($partes['scheme'] ?? ''), ['http', 'https'], true)) {
            return '';
        }
        $ruta = rawurldecode($partes['path'] ?? '');
        $carpeta = dirname($ruta);
        $nombre = basename($ruta);
        if (!in_array($carpeta, self::CARPETAS_HISTORICAS, true)
            || !preg_match('/\A[\pL\pN_ .()-]+\.(?:png|jpe?g|gif|webp)\z/iu', $nombre)) {
            return '';
        }
        return 'https://' . self::HOST_HISTORICO . $carpeta . '/' . rawurlencode($nombre);
    }

    private function guardarImagen(string $bytes): string
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            return '';
        }
        $info = @getimagesizefromstring($bytes);
        if (!$info || $info[0] * $info[1] > 16000000
            || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
            return '';
        }
        if (function_exists('imagecreatefromstring')) {
            $imagen = @imagecreatefromstring($bytes);
            if ($imagen === false) {
                return '';
            }
            $imagen = max($info[0], $info[1]) > 850
                ? imagescale($imagen, (int)max(1, round(850 * $info[0] / max($info[0], $info[1]))))
                : $imagen;
            if ($imagen !== false) {
                ob_start();
                try {
                    if (imagejpeg($imagen, null, 84)) {
                        return $this->guardar((string)ob_get_contents(), '.jpg');
                    }
                } finally {
                    ob_end_clean();
                }
            }
        }
        $extension = image_type_to_extension($info[2]);
        return $this->guardar($bytes, $extension);
    }
}
