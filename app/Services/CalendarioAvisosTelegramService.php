<?php

declare(strict_types=1);

namespace App\Services;

/** Reserva cada envío antes de contactar a Telegram para evitar reenvíos automáticos inciertos. */
class CalendarioAvisosTelegramService
{
    public function despachar(array $plan, string $turno, array &$estado, callable $guardar, callable $enviar): array
    {
        if (!in_array($turno, ['10:00', '14:00'], true)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($plan['fecha'] ?? ''))
            || !isset($plan['destinatarios']) || !is_array($plan['destinatarios'])
            || ($estado['version'] ?? null) !== 1 || !is_array($estado['ejecuciones'] ?? null)) {
            throw new \InvalidArgumentException('Plan o estado de avisos inválido.');
        }
        $claveBase = $plan['fecha'] . '|' . $turno;
        $fechaLocal = (new \DateTimeImmutable($plan['fecha']))->format('d/m/Y');
        $resumen = ['destinatarios' => 0, 'enviados' => 0, 'fallidos_o_inciertos' => 0,
            'sin_telegram_verificado' => 0, 'ya_reservados' => 0];
        foreach ($plan['destinatarios'] as $destinatario) {
            $id = (int) ($destinatario['id'] ?? 0);
            $chatId = (int) ($destinatario['chat_id'] ?? 0);
            if ($id <= 0) {
                throw new \RuntimeException('El plan contiene un destinatario inválido.');
            }
            $resumen['destinatarios']++;
            if ($chatId <= 0) {
                $resumen['sin_telegram_verificado']++;
                continue;
            }
            $modulo = mb_strtolower((string) ($destinatario['modulo'] ?? 'sasisopa'));
            if (!in_array($modulo, ['sasisopa', 'sgm'], true)) {
                throw new \RuntimeException('El plan contiene un módulo inválido.');
            }
            $clave = $claveBase . '|' . $modulo;
            $yaRegistrado = isset($estado['ejecuciones'][$clave][(string) $id])
                || ($modulo === 'sasisopa' && isset($estado['ejecuciones'][$claveBase][(string) $id]));
            if ($yaRegistrado) {
                $resumen['ya_reservados']++;
                continue;
            }
            $estado['ejecuciones'][$clave][(string) $id] = 'reservado';
            $guardar($estado); // No se envía si falla la persistencia previa.
            $aviso = CalendarioAvisoMensajeService::construir($destinatario);
            $mensaje = "🔔 <b>Recordatorio de calendario</b>\n"
                . "📅 <b>Fecha del aviso:</b> {$fechaLocal}\n"
                . "🕒 <b>Horario:</b> {$turno} h\n\n"
                . $aviso['mensaje_html'];
            try {
                $ok = (bool) $enviar($chatId, $mensaje);
            } catch (\Throwable $error) {
                $ok = false;
            }
            $estado['ejecuciones'][$clave][(string) $id] = $ok ? 'enviado' : 'fallido_o_incierto';
            $guardar($estado);
            $resumen[$ok ? 'enviados' : 'fallidos_o_inciertos']++;
        }
        return $resumen;
    }
}
