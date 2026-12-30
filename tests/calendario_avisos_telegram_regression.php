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
    ['id' => 1, 'chat_id' => 101, 'modulo' => 'sasisopa', 'estacion' => '<ficticia>', 'actividades' => 2, 'cursos' => 1, 'total' => 3],
    ['id' => 2, 'chat_id' => 202, 'modulo' => 'sgm', 'estacion' => 'Ficticia', 'actividades' => 1, 'cursos' => 0, 'total' => 1],
    ['id' => 3, 'chat_id' => 0, 'modulo' => 'sasisopa', 'estacion' => 'Ficticia', 'actividades' => 1, 'cursos' => 0, 'total' => 1],
]];
$estado = ['version' => 1, 'ejecuciones' => []];
$guardados = [];
$envios = [];
$guardar = static function (array $datos) use (&$guardados): void { $guardados[] = $datos; };
$enviar = static function (int $chat, string $mensaje) use (&$envios): bool { $envios[] = [$chat, $mensaje]; return $chat === 101; };
$servicio = new CalendarioAvisosTelegramService();
$resultado = $servicio->despachar($plan, '10:00', $estado, $guardar, $enviar);
if ($resultado['enviados'] !== 1 || $resultado['fallidos_o_inciertos'] !== 1
    || $resultado['sin_telegram_verificado'] !== 1 || count($envios) !== 2
    || !str_contains($envios[0][1], '⚠️ <b>Pendientes vencidos:</b> 3')
    || !str_contains($envios[0][1], '📋 <b>Actividades:</b> 2')
    || !str_contains($envios[0][1], '👉 <a href="/sasisopa/calendario">Abrir calendario SASISOPA</a>')
    || !str_contains($envios[1][1], '⚠️ <b>Pendientes vencidos:</b> 1')
    || !str_contains($envios[1][1], 'href="/sgm/calendario"')
    || ($guardados[0]['ejecuciones']['2026-12-22|10:00|sasisopa'][1] ?? '') !== 'reservado') {
    throw new RuntimeException('El despacho o el formato del mensaje no son correctos.');
}
$repeticion = $servicio->despachar($plan, '10:00', $estado, $guardar, $enviar);
if ($repeticion['ya_reservados'] !== 2 || count($envios) !== 2) {
    throw new RuntimeException('El reintento produjo mensajes duplicados.');
}
$otroTurno = $servicio->despachar($plan, '14:00', $estado, $guardar, $enviar);
if ($otroTurno['enviados'] !== 1 || count($envios) !== 4 || !str_contains($envios[2][1], '14:00 h')) {
    throw new RuntimeException('El segundo turno no se procesa independientemente.');
}
$estadoModulos = ['version' => 1, 'ejecuciones' => []];
$enviosModulo = 0;
$enviarModulo = static function () use (&$enviosModulo): bool { $enviosModulo++; return true; };
$servicio->despachar(['fecha' => '2026-12-22', 'destinatarios' => [$plan['destinatarios'][0]]], '10:00', $estadoModulos, static function (): void {}, $enviarModulo);
$servicio->despachar(['fecha' => '2026-12-22', 'destinatarios' => [$plan['destinatarios'][1]]], '10:00', $estadoModulos, static function (): void {}, $enviarModulo);
if ($enviosModulo !== 2) throw new RuntimeException('La reserva de un módulo bloqueó el aviso del otro.');

$estadoFallo = ['version' => 1, 'ejecuciones' => []];
$llamadas = 0;
try {
    $servicio->despachar(['fecha' => '2026-12-22', 'destinatarios' => [$plan['destinatarios'][0]]], '10:00', $estadoFallo,
        static function (): void { throw new RuntimeException('fallo de estado'); },
        static function () use (&$llamadas): bool { $llamadas++; return true; });
    throw new RuntimeException('Se ignoró el fallo de estado.');
} catch (RuntimeException $e) {
    if ($e->getMessage() !== 'fallo de estado') throw $e;
}
if ($llamadas !== 0) throw new RuntimeException('Se envió sin reservar previamente.');
echo "Telegram: horarios, mensajes por módulo, reserva previa y ausencia de duplicados comprobados sin mensajes reales.\n";
