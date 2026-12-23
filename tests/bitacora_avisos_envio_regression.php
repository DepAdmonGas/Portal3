<?php
declare(strict_types=1);
require dirname(__DIR__) . '/vendor/autoload.php';
use App\Services\BitacoraAvisosEnvioService;
use App\Services\BitacoraAvisosHorarioService;
$zona = new DateTimeZone('America/Mexico_City');
foreach (['07:59' => null, '08:00' => '08:00', '08:04' => '08:00', '08:05' => null, '12:00' => '12:00', '16:00' => '16:00'] as $hora => $esperado) {
    if (BitacoraAvisosHorarioService::turno(new DateTimeImmutable('2026-12-22 ' . $hora, $zona)) !== $esperado) throw new RuntimeException('Horario incorrecto');
}
$plan = [['id' => 1, 'estacion' => 'Estación <ficticia>', 'pendientes' => 2, 'chat_id' => 123], ['id' => 2, 'estacion' => 'Sin vínculo', 'pendientes' => 1, 'chat_id' => 0]];
$estado = ['version' => 1, 'ejecuciones' => []];
$telegram = [];
$guardar = static function (array $dato): void {};
$enviar = static function (int $chat, string $mensaje) use (&$telegram): bool { $telegram[] = [$chat, $mensaje]; return true; };
$service = new BitacoraAvisosEnvioService();
$r = $service->despachar($plan, '2026-12-22', '08:00', $estado, $guardar, $enviar);
if ($r['telegram_enviados'] !== 1 || $r['telegram_omitidos'] !== 1 || !str_contains($telegram[0][1], '&lt;ficticia&gt;')) throw new RuntimeException('Envío o destinatarios incorrectos');
$r = $service->despachar($plan, '2026-12-22', '08:00', $estado, $guardar, $enviar);
if ($r['ya_reservados'] !== 1 || count($telegram) !== 1) throw new RuntimeException('Se repitió un aviso');
$service->despachar($plan, '2026-12-22', '12:00', $estado, $guardar, $enviar);
if (count($telegram) !== 2) throw new RuntimeException('Turnos no independientes');
$estadoFallo = ['version' => 1, 'ejecuciones' => []];
try {
    $service->despachar($plan, '2026-12-22', '16:00', $estadoFallo, static function (): void { throw new RuntimeException('reserva'); }, $enviar);
    throw new RuntimeException('No se detectó el fallo de reserva');
} catch (RuntimeException $error) { if ($error->getMessage() !== 'reserva') throw $error; }
if (count($telegram) !== 2) throw new RuntimeException('Se envió sin reserva');

$estadoIndividual = ['version' => 1, 'ejecuciones' => []];
$telegram = [];
$service->despachar([
    ['id' => 10, 'id_estacion' => 1, 'estacion' => 'Interlomas', 'pendientes' => 116, 'chat_id' => 456],
    ['id' => 12, 'id_estacion' => 2, 'estacion' => 'Esmegas', 'pendientes' => 41, 'chat_id' => 789],
], '2026-12-22', '08:00', $estadoIndividual, $guardar, $enviar);
if (count($telegram) !== 2 || $telegram[0][0] !== 456 || $telegram[1][0] !== 789
    || !str_contains($telegram[0][1], '🔔 <b>Verificaciones pendientes de Bitácora</b>')
    || !str_contains($telegram[0][1], '⛽ <b>Estación:</b> Interlomas')
    || !str_contains($telegram[0][1], '📋 <b>Verificaciones pendientes:</b> 116')
    || str_contains($telegram[0][1], 'Esmegas')
    || !str_contains($telegram[1][1], '⛽ <b>Estación:</b> Esmegas')
    || str_contains($telegram[1][1], 'Interlomas')) {
    throw new RuntimeException('El aviso individual no respetó la estación o el formato de cada destinatario.');
}

$planDemo = [
    ['id' => 10, 'id_estacion' => 1, 'estacion' => 'Interlomas', 'pendientes' => 4, 'chat_id' => 456],
    ['id' => 11, 'id_estacion' => 1, 'estacion' => 'Interlomas', 'pendientes' => 4, 'chat_id' => 456],
    ['id' => 12, 'id_estacion' => 2, 'estacion' => 'Esmegas & Co.', 'pendientes' => 2, 'chat_id' => 456],
    ['id' => 13, 'id_estacion' => 3, 'estacion' => 'Otro destino', 'pendientes' => 5, 'chat_id' => 100],
];
$estadoDemo = ['version' => 1, 'ejecuciones' => []];
$telegram = [];
$r = $service->despachar($planDemo, '2026-12-22', '08:00', $estadoDemo, $guardar, $enviar, 456);
if ($r['telegram_enviados'] !== 1 || $r['telegram_omitidos'] !== 1 || count($telegram) !== 1 || $telegram[0][0] !== 456) {
    throw new RuntimeException('El resumen no se limitó a un envío al chat de Demo.');
}
$mensaje = $telegram[0][1];
if (!str_contains($mensaje, '🔔 <b>Verificaciones pendientes de Bitácora</b>')
    || !str_contains($mensaje, '08:00 h · Demo')
    || substr_count($mensaje, '⛽ <b>Interlomas</b> · 4') !== 1
    || !str_contains($mensaje, '⛽ <b>Esmegas &amp; Co.</b> · 2')
    || !str_contains($mensaje, '📋 <b>Total de verificaciones pendientes:</b> 6')
    || str_contains($mensaje, 'Otro destino')) {
    throw new RuntimeException('El resumen no agrupó ni presentó correctamente las estaciones.');
}
$r = $service->despachar($planDemo, '2026-12-22', '08:00', $estadoDemo, $guardar, $enviar, 456);
if ($r['ya_reservados'] !== 1 || count($telegram) !== 1) {
    throw new RuntimeException('Se repitió el resumen del mismo turno.');
}
$service->despachar($planDemo, '2026-12-22', '12:00', $estadoDemo, $guardar, $enviar, 456);
if (count($telegram) !== 2) {
    throw new RuntimeException('Cada turno debe tener su propio resumen.');
}

$estadoPorEstacion = ['version' => 1, 'ejecuciones' => []];
$telegram = [];
$r = $service->despachar($planDemo, '2026-12-22', '08:00', $estadoPorEstacion, $guardar, $enviar, 456, true);
if ($r['telegram_enviados'] !== 2 || $r['telegram_omitidos'] !== 1 || count($telegram) !== 2
    || array_column($telegram, 0) !== [456, 456]) {
    throw new RuntimeException('Demo debe enviar un mensaje por estación al mismo chat de prueba.');
}
if (!str_contains($telegram[0][1], '08:00 h · Demo')
    || !str_contains($telegram[0][1], '⛽ <b>Estación:</b> Interlomas')
    || !str_contains($telegram[0][1], '📋 <b>Verificaciones pendientes:</b> 4')
    || str_contains($telegram[0][1], 'Esmegas')
    || !str_contains($telegram[1][1], '⛽ <b>Estación:</b> Esmegas &amp; Co.')
    || !str_contains($telegram[1][1], '📋 <b>Verificaciones pendientes:</b> 2')
    || str_contains($telegram[1][1], 'Interlomas')) {
    throw new RuntimeException('Los mensajes de Demo deben mostrar solo los pendientes de su estación.');
}
$r = $service->despachar($planDemo, '2026-12-22', '08:00', $estadoPorEstacion, $guardar, $enviar, 456, true);
if ($r['ya_reservados'] !== 2 || count($telegram) !== 2) {
    throw new RuntimeException('Se duplicó un aviso de estación en el mismo turno.');
}
$service->despachar($planDemo, '2026-12-22', '12:00', $estadoPorEstacion, $guardar, $enviar, 456, true);
if (count($telegram) !== 4) {
    throw new RuntimeException('Cada estación debe recibir su aviso en el siguiente turno.');
}
echo "Bitácora: horarios y avisos Telegram verificados con proveedor simulado.\n";
