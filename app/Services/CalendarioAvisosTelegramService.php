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
        $clave = $plan['fecha'] . '|' . $turno;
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
            if (isset($estado['ejecuciones'][$clave][(string) $id])) {
                $resumen['ya_reservados']++;
                continue;
            }
            $estado['ejecuciones'][$clave][(string) $id] = 'reservado';
            $guardar($estado); // No se envía si falla la persistencia previa.
            $estacion = htmlspecialchars((string) $destinatario['estacion'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $actividades = (int) $destinatario['actividades'];
            $cursos = (int) $destinatario['cursos'];
            $mensaje = "🔔 <b>Pendientes del calendario SASISOPA</b>\n\n"
                . "📅 <b>Fecha:</b> {$fechaLocal}\n"
                . "🕒 <b>Turno:</b> {$turno} h\n\n"
                . "Te informamos que hay pendientes vencidos en el calendario de tu estación.\n\n"
                . "⛽ <b>Estación:</b> {$estacion}\n"
                . "📋 <b>Actividades vencidas:</b> {$actividades}\n"
                . "📚 <b>Cursos vencidos:</b> {$cursos}\n\n"
                . '📲 Consulta el calendario en Portal3 para darles seguimiento.';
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
