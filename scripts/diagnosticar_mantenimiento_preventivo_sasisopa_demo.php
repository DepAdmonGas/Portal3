<?php

declare(strict_types=1);

use App\Core\Database;
use App\Models\Operativo\TokenTelegram;
use App\Models\Sasisopa\MantenimientoVerificar;
use App\Models\Usuario;
use App\Services\ModuloService;
use App\Services\ModuleStationService;
use App\Services\MultiestacionService;
use App\Services\TelegramService;
use Illuminate\Database\Capsule\Manager as DB;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Disponible únicamente por consola.\n");
}

function estacionesMantenimientoDemo(object $usuario, array $estaciones): array
{
    $multi = MultiestacionService::getConfig($usuario);
    if ($multi === null) {
        $id = (int) ($usuario->id_gas ?? 0);
        return isset($estaciones[$id]) ? [$id => $estaciones[$id]] : [];
    }
    $permitidas = $multi['estaciones'] ?? null;
    return $permitidas === null
        ? $estaciones
        : array_intersect_key($estaciones, array_fill_keys(array_map('intval', $permitidas), true));
}

function pendientesMantenimientoDemo(int $estacionId, int $year): array
{
    return MantenimientoVerificar::query()
        ->with('mantenimientoLista:id,detalle')
        ->where('id_estacion', $estacionId)
        ->where('estado', 0)
        ->whereYear('fechacreacion', $year)
        ->orderBy('fechacreacion')->orderBy('horacreacion')->orderBy('id')
        ->get()
        ->map(static fn (MantenimientoVerificar $item): array => [
            'folio' => str_pad((string) $item->folio, 3, '0', STR_PAD_LEFT),
            'equipo' => trim((string) ($item->mantenimientoLista?->detalle ?? '')) ?: 'Equipo no especificado',
            'fecha' => $item->fechacreacion?->format('d/m/Y') ?? '',
            'hora' => $item->horacreacion?->format('H:i') ?? '',
        ])->all();
}

function resumenActividadesMantenimientoDemo(array $pendientes): array
{
    $grupos = [];
    foreach ($pendientes as $item) {
        $nombre = (string) $item['equipo'];
        if (!isset($grupos[$nombre])) $grupos[$nombre] = ['cantidad' => 0, 'fecha' => (string) $item['fecha']];
        $grupos[$nombre]['cantidad']++;
    }
    uasort($grupos, static fn (array $a, array $b): int => $b['cantidad'] <=> $a['cantidad']);
    return $grupos;
}

function planMantenimientoDemo(DateTimeImmutable $ahora, ?int $usuarioObjetivo, ?int $chatPrueba): array
{
    $config = ModuleStationService::getConfig('sasisopa');
    if ($config === null || ($config['tipo_departamento'] ?? '') === 'localidades') {
        throw new RuntimeException('No se pudo confirmar el catálogo de estaciones SASISOPA en Demo.');
    }
    $estaciones = DB::table('tb_estaciones')->whereIn('id', $config['estaciones_soportadas'])
        ->orderBy('numlista')->orderBy('id')->pluck('nombre', 'id')->all();
    $usuarios = Usuario::query()->where('estatus', 0)->select(['id', 'id_puesto', 'id_gas']);
    if ($usuarioObjetivo !== null) $usuarios->whereKey($usuarioObjetivo);

    $destinatarios = [];
    $totales = ['personal' => 0, 'multiestacion' => 0, 'pendientes' => 0, 'telegram_posible' => 0];
    $pendientesPorEstacion = [];
    foreach ($usuarios->lazyById(200) as $usuario) {
        $usuarioId = (int) $usuario->id;
        if (!ModuloService::puedeLeerModulo($usuarioId, 'sasisopa')) continue;
        $multi = MultiestacionService::getConfig($usuario) !== null;
        $alcance = estacionesMantenimientoDemo($usuario, $estaciones);
        if ($alcance === []) continue;

        $porEstacion = [];
        foreach ($alcance as $estacionId => $nombre) {
            $pendientes = pendientesMantenimientoDemo((int) $estacionId, (int) $ahora->format('Y'));
            if ($pendientes !== []) {
                $porEstacion[(int) $estacionId] = ['estacion' => (string) $nombre, 'pendientes' => $pendientes];
                $pendientesPorEstacion[(int) $estacionId] = [
                    'estacion' => (string) $nombre,
                    'registros' => count($pendientes),
                ];
            }
        }
        if ($porEstacion === []) continue;

        $tipo = $multi ? 'multiestacion' : 'personal';
        $totales[$tipo]++;
        $cantidad = array_sum(array_map(static fn (array $e): int => count($e['pendientes']), $porEstacion));
        $binding = $chatPrueba === null
            ? TokenTelegram::verifiedBindingForUser($usuarioId)
            : TokenTelegram::forUser($usuarioId)->orderByDesc('id')->first();
        $chatValido = $binding !== null && $binding->isVerified() && (int) $binding->chat_id > 0
            && ($chatPrueba === null || (int) $binding->chat_id === $chatPrueba);
        if ($chatValido) $totales['telegram_posible']++;

        $lineas = [];
        if ($multi) {
            foreach ($porEstacion as $datos) {
                $lineas[] = '⛽ ' . $datos['estacion'] . ' · ' . count($datos['pendientes']) . ' pendiente(s)';
            }
        } else {
            $datos = reset($porEstacion);
            $lineas[] = '⛽ ' . $datos['estacion'] . ' · ' . $cantidad . ' pendiente(s)';
            foreach (resumenActividadesMantenimientoDemo($datos['pendientes']) as $actividad => $resumen) {
                $lineas[] = '• ' . $actividad . ' · ' . $resumen['cantidad']
                    . ' pendiente(s)' . ($resumen['fecha'] !== '' ? ' · desde ' . $resumen['fecha'] : '');
            }
        }
        $mensaje = '🛠️ Mantenimiento preventivo pendiente' . ($multi ? ' · resumen multiestación' : '')
            . "\n📅 Corte: " . $ahora->format('d/m/Y') . "\n\n"
            . 'Debes realizar los mantenimientos pendientes y registrar su seguimiento en Portal3.'
            . "\n\n" . implode("\n", $lineas)
            . ($multi ? "\n\nTotal de tus estaciones: {$cantidad} pendiente(s)." : '')
            . "\n\n📲 Consultar y completar: https://demo.admongas.com.mx/sasisopa/control-actividades-procesos/mantenimiento-preventivo";
        $destinatarios[] = [
            'usuario_id' => $usuarioId,
            'estacion_id' => (int) array_key_first($porEstacion),
            'titulo' => 'Mantenimiento preventivo pendiente',
            'mensaje' => $mensaje,
            'chat_id' => $chatValido ? (int) $binding->chat_id : null,
            'pendientes' => $cantidad,
            'multiestacion' => $multi,
        ];
    }
    ksort($pendientesPorEstacion);
    $totales['pendientes'] = array_sum(array_map(static fn (array $estacion): int => $estacion['registros'], $pendientesPorEstacion));
    return ['totales' => $totales, 'pendientes_por_estacion' => array_values($pendientesPorEstacion), 'destinatarios' => $destinatarios];
}

function registrarMantenimientoDemo(DateTimeImmutable $ahora, array $destinatarios, bool $prueba, string $turno): int
{
    $fecha = $ahora->format('Y-m-d');
    $evento = $fecha . '|' . $turno . ($prueba ? '|prueba' : '');
    $prefijo = $prueba ? "🧪 Prueba manual · Demo\n\n" : '';
    $filas = array_map(static fn (array $aviso): array => [
        'usuario_id' => $aviso['usuario_id'], 'estacion_id' => $aviso['estacion_id'],
        'fuente' => 'mantenimiento_preventivo_sasisopa', 'evento_clave' => $evento . '|' . $aviso['usuario_id'],
        'titulo' => ($prueba ? 'PRUEBA · ' : '') . $aviso['titulo'],
        'mensaje' => $prefijo . $aviso['mensaje'], 'creado_en' => $ahora->format('Y-m-d H:i:s'),
    ], $destinatarios);
    $insertadas = 0;
    foreach (array_chunk($filas, 100) as $lote) $insertadas += DB::table('portal3_notificaciones')->insertOrIgnore($lote);
    return $insertadas;
}

function enviarTelegramMantenimientoDemo(array $destinatarios, DateTimeImmutable $ahora, string $turno, bool $prueba): array
{
    $directory = (string) getenv('STATE_DIRECTORY');
    if ($directory !== '/var/lib/portal3-avisos-mantenimiento-preventivo-demo' || !is_dir($directory) || !is_writable($directory)) {
        throw new RuntimeException('Falta el directorio privado de estado del servicio Demo.');
    }
    $file = $directory . '/telegram-' . ($prueba ? 'prueba-' : '') . $ahora->format('Y-m-d') . '-' . $turno . '.log';
    $stream = fopen($file, 'c+');
    if (!$stream || !flock($stream, LOCK_EX)) throw new RuntimeException('No se pudo reservar el estado anti duplicados de Telegram.');
    @chmod($file, 0600);
    $reservados = [];
    rewind($stream);
    while (($line = fgets($stream)) !== false) {
        if (preg_match('/^[1-9]\d*\n?$/D', $line) !== 1) throw new RuntimeException('El estado anti duplicados requiere revisión.');
        $reservados[(int) trim($line)] = true;
    }
    $telegram = new TelegramService();
    $enviados = $omitidos = $fallidos = 0;
    foreach ($destinatarios as $aviso) {
        $id = (int) $aviso['usuario_id'];
        if ($aviso['chat_id'] === null || isset($reservados[$id])) { $omitidos++; continue; }
        fseek($stream, 0, SEEK_END);
        $line = $id . "\n";
        if (fwrite($stream, $line) !== strlen($line) || !fflush($stream) || !fsync($stream)) {
            throw new RuntimeException('No se pudo guardar la reserva anti duplicados de Telegram.');
        }
        $reservados[$id] = true;
        $mensaje = htmlspecialchars($aviso['mensaje'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        if (strlen($mensaje) > 3900) $mensaje = mb_strcut($mensaje, 0, 3600, 'UTF-8') . "\n\nLa lista completa está en la campana de Portal3.";
        if ($telegram->sendMessage((int) $aviso['chat_id'], $mensaje)) $enviados++; else $fallidos++;
    }
    flock($stream, LOCK_UN);
    fclose($stream);
    return ['telegram_enviados' => $enviados, 'telegram_omitidos_sin_vinculo_o_ya_enviados' => $omitidos, 'telegram_fallidos_o_inciertos' => $fallidos];
}

$root = is_file(__DIR__ . '/vendor/autoload.php') ? __DIR__ : dirname(__DIR__);
require $root . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable($root)->safeLoad();

try {
    if (($_ENV['DB_DATABASE'] ?? '') !== 'bd_admongas_v2_preprod') throw new RuntimeException('La configuración no corresponde a Demo.');
    Database::initialize();
    if ((DB::connection()->selectOne('SELECT DATABASE() AS nombre')->nombre ?? '') !== 'bd_admongas_v2_preprod') {
        throw new RuntimeException('La conexión no corresponde a Demo.');
    }
    $ahora = new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City'));
    $turno = (int) $ahora->format('G') < 13 ? '0945' : '1545';
    $chatRaw = getenv('PORTAL3_MANT_PREV_CHAT_PRUEBA');
    $chat = $chatRaw === false ? null : filter_var($chatRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($chatRaw !== false && ($chat === false || getenv('TELEGRAM_BOT_PROFILE') !== 'DEMO')) throw new RuntimeException('El chat de prueba requiere un ID positivo y el bot DEMO.');
    $usuarioRaw = getenv('PORTAL3_MANT_PREV_PRUEBA_USUARIO');
    $loteRaw = getenv('PORTAL3_MANT_PREV_PRUEBA_LOTE');
    $programado = getenv('PORTAL3_MANT_PREV_PROGRAMADO') === '1';
    $usuario = $usuarioRaw === false ? null : filter_var($usuarioRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $lote = $loteRaw === false ? null : filter_var($loteRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (($usuarioRaw !== false && ($usuario === false || $programado))
        || ($loteRaw !== false && ($chat === null || $lote === false || $usuarioRaw !== false || $programado))) {
        throw new RuntimeException('Modo de prueba inválido: lote requiere chat compartido, cantidad válida y no combinar otros modos.');
    }
    if ($programado && !in_array($ahora->format('N'), ['1', '2', '3', '4', '5'], true)) {
        $resultado = ['entorno' => 'Demo', 'modo' => 'fuera_de_lunes_a_viernes', 'telegram_enviados' => 0];
    } else {
        $plan = planMantenimientoDemo($ahora, $usuario === false ? null : $usuario, $chat);
        if ($usuarioRaw !== false && $plan['destinatarios'] === []) throw new RuntimeException('La cuenta no tiene acceso SASISOPA o no registra mantenimientos pendientes este año en Demo.');
        if ($loteRaw !== false && count($plan['destinatarios']) !== $lote) {
            throw new RuntimeException('Cambió el número de destinatarios: se esperaban ' . (int) $lote . ' y hay ' . count($plan['destinatarios']) . '. No se envió el lote.');
        }
        if ($programado || $usuarioRaw !== false || $loteRaw !== false) {
            $prueba = !$programado;
            foreach ($plan['destinatarios'] as $i => $aviso) if ($prueba) $plan['destinatarios'][$i]['mensaje'] = "🧪 Prueba manual · Demo\n\n" . $aviso['mensaje'];
            $campana = registrarMantenimientoDemo($ahora, $plan['destinatarios'], $prueba, $turno);
            $telegram = enviarTelegramMantenimientoDemo($plan['destinatarios'], $ahora, $turno, $prueba);
            $resultado = ['entorno' => 'Demo', 'modo' => $programado ? 'programado' : ($loteRaw !== false ? 'prueba_manual_lote' : 'prueba_manual_usuario'),
                'fecha' => $ahora->format('Y-m-d'), 'turno' => $turno, 'usuarios_previstos' => count($plan['destinatarios']),
                'totales' => $plan['totales'], 'avisos_nuevos_en_portal3' => $campana] + $telegram;
        } else {
            $resultado = ['entorno' => 'Demo', 'modulo' => 'SASISOPA', 'modo' => 'solo_lectura_sin_envios',
                'fecha_corte' => $ahora->format('Y-m-d'), 'usuarios_personales' => $plan['totales']['personal'],
                'usuarios_multiestacion' => $plan['totales']['multiestacion'], 'mantenimientos_pendientes' => $plan['totales']['pendientes'],
                'estaciones_con_pendientes' => $plan['pendientes_por_estacion'],
                'usuarios_con_telegram_posible' => $plan['totales']['telegram_posible'],
                'usuarios_con_alerta' => array_column($plan['destinatarios'], 'usuario_id'),
                'vistas_previas' => array_map(static fn (array $a): array => ['usuario_id' => $a['usuario_id'],
                    'multiestacion' => $a['multiestacion'], 'pendientes' => $a['pendientes'], 'mensaje' => $a['mensaje']], array_slice($plan['destinatarios'], 0, 3))];
        }
    }
    echo json_encode($resultado, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'No se completó la ejecución: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
