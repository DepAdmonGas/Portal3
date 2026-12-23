<?php

declare(strict_types=1);

namespace App\Services;

/** Reserva cada destinatario y canal antes del envío para no repetir resultados inciertos. */
class BitacoraAvisosEnvioService
{
    public function despachar(array $plan, string $fecha, string $turno, array &$estado,
        callable $guardar, ?callable $enviarTelegram, ?int $chatDemo = null, bool $separarEstacionesDemo = false): array
    {
        if (!in_array($turno, ['08:00', '12:00', '16:00'], true)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)
            || ($estado['version'] ?? null) !== 1 || !is_array($estado['ejecuciones'] ?? null)) {
            throw new \InvalidArgumentException('Turno o estado de Bitácora inválido.');
        }
        if ($separarEstacionesDemo && ($chatDemo === null || $chatDemo <= 0)) {
            throw new \InvalidArgumentException('Los avisos por estación de Demo requieren un chat de prueba.');
        }
        $clave = $fecha . '|' . $turno;
        $resumen = ['usuarios' => 0, 'telegram_enviados' => 0, 'telegram_fallidos_o_inciertos' => 0,
            'telegram_omitidos' => 0, 'ya_reservados' => 0];
        $estacionesDemo = [];
        foreach ($plan as $usuario) {
            $id = (int) ($usuario['id'] ?? 0);
            if ($id <= 0) {
                throw new \RuntimeException('Destinatario de Bitácora inválido.');
            }
            $resumen['usuarios']++;
            $chat = (int) ($usuario['chat_id'] ?? 0);
            if ($enviarTelegram === null || $chat <= 0 || ($chatDemo !== null && $chat !== $chatDemo)) {
                $resumen['telegram_omitidos']++;
            } elseif ($chatDemo !== null) {
                $idEstacion = (int) ($usuario['id_estacion'] ?? 0);
                if ($idEstacion <= 0) {
                    throw new \RuntimeException('El aviso de Demo no tiene una estación válida.');
                }
                $estacionesDemo[$idEstacion] = $usuario;
            } else {
                $mensaje = $this->mensajeIndividual($usuario, $fecha, $turno . ' h');
                $this->enviarUno($estado, $clave, 'telegram', (string) $id, $guardar,
                    static fn (): bool => (bool) $enviarTelegram($chat, $mensaje), $resumen);
            }
        }
        if ($separarEstacionesDemo) {
            foreach ($estacionesDemo as $idEstacion => $fila) {
                $mensaje = $this->mensajeIndividual($fila, $fecha, $turno . ' h · Demo');
                $this->enviarUno($estado, $clave, 'telegram', 'estacion-demo:' . $idEstacion, $guardar,
                    static fn (): bool => (bool) $enviarTelegram($chatDemo, $mensaje), $resumen);
            }
        } elseif ($estacionesDemo !== []) {
            $mensaje = $this->mensajeResumenDemo($estacionesDemo, $fecha, $turno);
            $this->enviarUno($estado, $clave, 'telegram', 'resumen-demo', $guardar,
                static fn (): bool => (bool) $enviarTelegram($chatDemo, $mensaje), $resumen);
        }
        return $resumen;
    }

    private function mensajeIndividual(array $fila, string $fecha, string $turno): string
    {
        $estacion = htmlspecialchars((string) ($fila['estacion'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $pendientes = (int) ($fila['pendientes'] ?? 0);
        $detalle = "Te informamos que hay verificaciones pendientes en tu estación.\n\n"
            . "⛽ <b>Estación:</b> {$estacion}\n"
            . "📋 <b>Verificaciones pendientes:</b> {$pendientes}";
        return $this->mensajeTelegram($fecha, $turno, $detalle);
    }

    private function mensajeResumenDemo(array $estaciones, string $fecha, string $turno): string
    {
        $lineas = [];
        $total = 0;
        foreach ($estaciones as $fila) {
            $estacion = htmlspecialchars($fila['estacion'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $pendientes = (int) $fila['pendientes'];
            $lineas[] = "⛽ <b>{$estacion}</b> · {$pendientes}";
            $total += $pendientes;
        }

        $detalle = "Te compartimos el resumen de verificaciones pendientes por estación.\n\n"
            . implode("\n", $lineas)
            . "\n\n📋 <b>Total de verificaciones pendientes:</b> {$total}";
        return $this->mensajeTelegram($fecha, $turno . ' h · Demo', $detalle);
    }

    private function mensajeTelegram(string $fecha, string $turno, string $detalle): string
    {
        $fechaLocal = (new \DateTimeImmutable($fecha))->format('d/m/Y');
        return "🔔 <b>Verificaciones pendientes de Bitácora</b>\n\n"
            . "📅 <b>Fecha:</b> {$fechaLocal}\n"
            . "🕒 <b>Turno:</b> {$turno}\n\n"
            . $detalle . "\n\n"
            . '📲 Ingresa a Bitácora en Portal3 para darles seguimiento.';
    }

    private function enviarUno(array &$estado, string $turno, string $canal, string $destino,
        callable $guardar, callable $enviar, array &$resumen): void
    {
        if (isset($estado['ejecuciones'][$turno][$canal][$destino])) {
            $resumen['ya_reservados']++;
            return;
        }
        $estado['ejecuciones'][$turno][$canal][$destino] = 'reservado';
        $guardar($estado);
        try {
            $ok = (bool) $enviar();
        } catch (\Throwable $error) {
            $ok = false;
        }
        $estado['ejecuciones'][$turno][$canal][$destino] = $ok ? 'enviado' : 'fallido_o_incierto';
        $guardar($estado);
        $resumen[$canal . ($ok ? '_enviados' : '_fallidos_o_inciertos')]++;
    }
}
