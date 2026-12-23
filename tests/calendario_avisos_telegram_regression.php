<?php

declare(strict_types=1);
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Services\CalendarioAvisosHorarioService;
use App\Services\CalendarioAvisosTelegramService;

$zona = new DateTimeZone('America/Mexico_City');
foreach (['09:59' => null, '10:00' => '10:00', '10:04' => '10:00', '10:05' => null,
    '13:59' => null, '14:00' => '14:00', '14:04' => '14:00', '14:05' => null] as $hora => $esperado) {
    if (CalendarioAvisosHorarioService::turno(new DateTimeImmutable('2026-12-22 ' . $hora, $zona)) !== $esperado) {
        throw new RuntimeException('Ventana de ejecución incorrecta: ' . $hora);
    }
}
$plan = ['fecha' => '2026-12-22', 'destinatarios' => [
    ['id' => 1, 'chat_id' => 101, 'estacion' => 'Estación <ficticia>', 'actividades' => 2, 'cursos' => 1],
    ['id' => 2, 'chat_id' => 202, 'estacion' => 'Estación ficticia', 'actividades' => 1, 'cursos' => 0],
    ['id' => 3, 'chat_id' => 0, 'estacion' => 'Estación ficticia', 'actividades' => 1, 'cursos' => 0],
]];
$estado = ['version' => 1, 'ejecuciones' => []];
$guardados = [];
$envios = [];
$guardar = static function (array $datos) use (&$guardados): void { $guardados[] = $datos; };
$enviar = static function (int $chat, string $mensaje) use (&$envios): bool {
    $envios[] = [$chat, $mensaje];
    return $chat === 101;
};
$servicio = new CalendarioAvisosTelegramService();
$resultado = $servicio->despachar($plan, '10:00', $estado, $guardar, $enviar);
if ($resultado['enviados'] !== 1 || $resultado['fallidos_o_inciertos'] !== 1
    || $resultado['sin_telegram_verificado'] !== 1 || count($envios) !== 2
    || !str_contains($envios[0][1], '🔔 <b>Pendientes del calendario SASISOPA</b>')
    || !str_contains($envios[0][1], '📅 <b>Fecha:</b> 22/12/2026')
    || !str_contains($envios[0][1], '🕒 <b>Turno:</b> 10:00 h')
    || !str_contains($envios[0][1], '⛽ <b>Estación:</b> Estación &lt;ficticia&gt;')
    || !str_contains($envios[0][1], '📋 <b>Actividades vencidas:</b> 2')
    || !str_contains($envios[0][1], '📚 <b>Cursos vencidos:</b> 1')
    || !str_contains($envios[1][1], '⛽ <b>Estación:</b> Estación ficticia')
    || $guardados[0]['ejecuciones']['2026-12-22|10:00'][1] !== 'reservado') {
    throw new RuntimeException('El despacho o la reserva previa no son correctos.');
}
$repeticion = $servicio->despachar($plan, '10:00', $estado, $guardar, $enviar);
if ($repeticion['ya_reservados'] !== 2 || count($envios) !== 2) {
    throw new RuntimeException('El reintento produjo mensajes duplicados.');
}
$otroTurno = $servicio->despachar($plan, '14:00', $estado, $guardar, $enviar);
if ($otroTurno['enviados'] !== 1 || count($envios) !== 4
    || !str_contains($envios[2][1], '🕒 <b>Turno:</b> 14:00 h')) {
    throw new RuntimeException('El segundo turno no se procesa independientemente.');
}
$estadoFallo = ['version' => 1, 'ejecuciones' => []];
$llamadas = 0;
try {
    $servicio->despachar($plan, '10:00', $estadoFallo,
        static function (): void { throw new RuntimeException('fallo de estado'); },
        static function () use (&$llamadas): bool { $llamadas++; return true; });
    throw new RuntimeException('Se ignoró el fallo de estado.');
} catch (RuntimeException $e) {
    if ($e->getMessage() !== 'fallo de estado') throw $e;
}
if ($llamadas !== 0) throw new RuntimeException('Se envió sin reservar previamente.');
$persistido = ['version' => 1, 'ejecuciones' => []];
$intentosGuardado = 0;
$estadoInterrumpido = $persistido;
try {
    $servicio->despachar(['fecha' => '2026-12-22', 'destinatarios' => [$plan['destinatarios'][0]]], '10:00', $estadoInterrumpido,
        static function (array $dato) use (&$persistido, &$intentosGuardado): void {
            if (++$intentosGuardado === 2) throw new RuntimeException('fallo tras envío');
            $persistido = $dato;
        }, static fn (): bool => true);
    throw new RuntimeException('Se ignoró el fallo posterior.');
} catch (RuntimeException $e) {
    if ($e->getMessage() !== 'fallo tras envío') throw $e;
}
$llamadas = 0;
$servicio->despachar(['fecha' => '2026-12-22', 'destinatarios' => [$plan['destinatarios'][0]]], '10:00', $persistido,
    static function (): void {}, static function () use (&$llamadas): bool { $llamadas++; return true; });
if ($llamadas !== 0) throw new RuntimeException('Se reenvió una operación de resultado incierto.');
echo "Telegram: horarios, reserva previa, fallos y ausencia de reenvíos verificados sin mensajes reales.\n";
