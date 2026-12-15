<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Operativo\TokenTelegram;
use App\Models\Usuario;
use DateTimeImmutable;
use RuntimeException;
use Throwable;

final class NovedadesAvisosService
{
    private const ASUNTO = 'Nuevas actualizaciones en Portal3';

    public function __construct(
        private readonly NovedadesService $novedades,
        private ?TelegramService $telegram = null,
        private ?EmailService $correo = null,
        private readonly ?string $directorio = null
    ) {}

    public function programar(int $id): void
    {
        register_shutdown_function(function () use ($id): void {
            ignore_user_abort(true);
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }

            try {
                $this->enviar($id);
            } catch (Throwable $error) {
                error_log('[Novedades] Falló el procesamiento de avisos de la publicación ' . $id . ' (' . $error::class . ').');
            }
        });
    }

    public function enviar(int $id): void
    {
        $publicadoEn = $this->novedades->fechaPublicacion($id);
        if ($publicadoEn === null) {
            return;
        }
        $fecha = (new DateTimeImmutable($publicadoEn))->format('d/m/Y');
        $base = base_url();
        if (!filter_var($base, FILTER_VALIDATE_URL) || !in_array(parse_url($base, PHP_URL_SCHEME), ['https', 'http'], true)) {
            throw new RuntimeException('La URL del portal no está configurada.');
        }
        $url = $base . '/novedades?aviso=' . $id;
        $directorio = ($this->directorio ?? ROOT_PATH . '/storage/private/novedades-avisos') . '/' . $id;
        if (!is_dir($directorio) && !@mkdir($directorio, 0700, true) && !is_dir($directorio)) {
            throw new RuntimeException('No se pudo abrir el registro privado de avisos.');
        }

        $catalogo = $this->novedades->catalogo();
        foreach ($this->novedades->destinatariosAviso($id) as $candidato) {
            $usuario = Usuario::query()->where('estatus', 0)->find($candidato->id);
            if ($usuario === null) {
                continue;
            }
            $cambios = $this->novedades->cambiosParaAviso($usuario, $id, $catalogo);
            if ($cambios === []) {
                continue;
            }

            $uid = (int)$usuario->id;
            $this->entregar($directorio, $id, $uid, 'telegram', function () use ($uid, $cambios, $url): ?bool {
                $chat = TokenTelegram::verifiedBindingForUser($uid);
                return $chat === null ? null : ($this->telegram ??= new TelegramService())
                    ->sendMessage((int)$chat->chat_id, $this->mensajeTelegram($cambios, $url));
            });
            $this->entregar($directorio, $id, $uid, 'correo', function () use ($usuario, $cambios, $url, $fecha): ?bool {
                $email = RecoveryEmailService::verifiedAddress($usuario);
                if ($email === null) {
                    return null;
                }
                [$html, $texto] = $this->mensajeCorreo($cambios, $url, $fecha);
                return ($this->correo ??= new EmailService())->sendHtml($email, self::ASUNTO, $html, $texto, true);
            });
        }
    }

    private function entregar(string $directorio, int $id, int $usuario, string $canal, callable $enviar): void
    {
        // La reserva atómica evita repetir un envío de resultado incierto.
        $ruta = $directorio . '/' . $usuario . '-' . $canal . '.estado';
        $archivo = @fopen($ruta, 'x');
        if ($archivo === false) {
            if (!is_file($ruta)) {
                error_log("[Novedades] No se pudo reservar {$canal} para la publicación {$id}, usuario {$usuario}.");
            }
            return;
        }

        $estado = 'resultado_desconocido';
        try {
            $estado = match ($enviar()) {
                true => 'aceptado',
                false => 'fallido',
                null => 'sin_contacto_verificado',
            };
        } catch (Throwable $error) {
            error_log('[Novedades] Error del canal ' . $canal . ' (' . $error::class . ').');
        } finally {
            fwrite($archivo, $estado . PHP_EOL);
            fclose($archivo);
        }

        if (in_array($estado, ['fallido', 'resultado_desconocido'], true)) {
            error_log("[Novedades] Aviso {$estado} por {$canal}, publicación {$id}, usuario {$usuario}.");
        }
    }

    private function mensajeTelegram(array $cambios, string $url): string
    {
        $bloques = ['🔔 <b>Novedades de Portal3</b>'];
        foreach ($cambios as $parte) {
            $encabezado = self::escapar(self::recortarTelegram($parte['modulo'], 94));
            $version = self::escapar($parte['version']);
            $lineas = array_map(
                static fn (string $linea): string => '• ' . self::escapar(self::recortarTelegram($linea, 91)),
                array_slice(self::lineas($parte), 0, 2)
            );
            $bloques[] = "<b>{$encabezado}</b> · {$version}\n" . implode("\n", $lineas);
        }
        $bloques[] = '<a href="' . self::escapar($url) . '">Ver novedad en Portal3</a>';
        return implode("\n\n", $bloques);
    }

    private function mensajeCorreo(array $cambios, string $url, string $fecha): array
    {
        $bloques = '';
        $texto = self::ASUNTO . "\n" . $fecha . "\n";
        foreach ($cambios as $parte) {
            $modulo = self::escapar($parte['modulo']);
            $version = self::escapar($parte['version']);
            $titulo = self::escapar($parte['titulo']);
            $resumen = array_map(static fn (string $linea): string => mb_strimwidth($linea, 0, 300, '…'), array_slice(self::lineas($parte), 0, 5));
            $items = '';
            foreach ($resumen as $linea) {
                $items .= '<li style="margin:0 0 6px">' . self::escapar($linea) . '</li>';
            }
            $bloques .= <<<HTML
                <div style="border-top:1px solid #dbe5f1;padding:16px 0">
                    <p style="font-size:13px;color:#205b93;margin:0 0 6px">{$modulo} · {$version}</p>
                    <h2 style="font-size:17px;margin:0 0 8px">{$titulo}</h2>
                    <ul style="margin:0;padding-left:20px">{$items}</ul>
                </div>
                HTML;
            $texto .= "\n{$parte['modulo']} · {$parte['version']}\n- " . implode("\n- ", $resumen) . "\n";
        }

        $enlace = self::escapar($url);
        $html = <<<HTML
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#eef3f8;font-family:Arial,sans-serif;color:#142a46">
                <tr><td align="center" style="padding:24px 12px">
                    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:620px;background:#fff">
                        <tr><td style="background:#205b93;color:#fff;padding:20px 24px">
                            <h1 style="font-size:22px;margin:0">Novedades de Portal3</h1>
                        </td></tr>
                        <tr><td style="padding:8px 24px 24px">
                            <p style="font-size:13px;color:#51627a">{$fecha}</p>
                            {$bloques}
                            <a href="{$enlace}" style="display:inline-block;background:#205b93;color:#fff;text-decoration:none;padding:12px 16px;border-radius:5px">Ver novedad en Portal3</a>
                        </td></tr>
                    </table>
                </td></tr>
            </table>
            HTML;
        return [$html, $texto . "\nVer novedad en Portal3\n" . $url];
    }

    private static function lineas(array $parte): array
    {
        return array_values(array_filter(array_map(
            static fn (string $linea): string => trim((string) preg_replace('/^\s*(?:[•●–—]|[-*]\s+)\s*/u', '', $linea)),
            preg_split('/\R/u', $parte['detalle']) ?: []
        ), static fn (string $linea): bool => $linea !== ''));
    }

    private static function recortarTelegram(string $texto, int $maximo): string
    {
        return strlen($texto) <= $maximo ? $texto : rtrim(mb_strcut($texto, 0, $maximo - 3, 'UTF-8')) . '…';
    }

    private static function escapar(string $texto): string
    {
        return htmlspecialchars($texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
