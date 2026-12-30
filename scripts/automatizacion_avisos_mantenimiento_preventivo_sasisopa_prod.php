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
    exit('Disponible únicamente por consola.');
}

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable($root)->safeLoad();

function estacionesMantenimientoProd(object $usuario, array $estaciones): array
{
    $multi = MultiestacionService::getConfig($usuario);
    if ($multi === null) {
        $id = (int) ($usuario->id_gas ?? 0);
        return isset($estaciones[$id]) ? [$id => $estaciones[$id]] : [];
    }
    $permitidas = $multi['estaciones'] ?? null;
    return $permitidas === null ? $estaciones : array_intersect_key($estaciones, array_fill_keys(array_map('intval', $permitidas), true));
}

function pendientesMantenimientoProd(int $estacionId, int $year): array
{
    return MantenimientoVerificar::query()->with('mantenimientoLista:id,detalle')
        ->where('id_estacion', $estacionId)->where('estado', 0)->whereYear('fechacreacion', $year)
        ->orderBy('fechacreacion')->orderBy('horacreacion')->orderBy('id')->get()
        ->map(static fn (MantenimientoVerificar $item): array => [
            'equipo' => trim((string) ($item->mantenimientoLista?->detalle ?? '')) ?: 'Equipo no especificado',
            'fecha' => $item->fechacreacion?->format('d/m/Y') ?? '',
        ])->all();
}

function resumenMantenimientoProd(array $pendientes): array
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

function planMantenimientoProd(DateTimeImmutable $ahora): array
{
    $config = ModuleStationService::getConfig('sasisopa');
    if ($config === null || ($config['tipo_departamento'] ?? '') === 'localidades') {
        throw new RuntimeException('No se pudo confirmar el catálogo de estaciones SASISOPA en Portal3.');
    }
    $ids = array_values(array_unique(array_map('intval', $config['estaciones_soportadas'] ?? [])));
    if ($ids === []) throw new RuntimeException('La configuración SASISOPA no contiene estaciones soportadas.');
    $estaciones = DB::table('tb_estaciones')->whereIn('id', $ids)->orderBy('numlista')->orderBy('id')->pluck('nombre', 'id')->all();
    $destinatarios = [];
    $totales = ['usuarios_personales_con_pendientes' => 0, 'usuarios_multiestacion_con_pendientes' => 0,
        'mantenimientos_pendientes' => 0, 'telegram_posible' => 0];
    $pendientesPorEstacion = [];

    foreach (Usuario::query()->where('estatus', 0)->select(['id', 'id_puesto', 'id_gas'])->lazyById(200) as $usuario) {
        $usuarioId = (int) $usuario->id;
        if (!ModuloService::puedeLeerModulo($usuarioId, 'sasisopa')) continue;
        $multi = MultiestacionService::getConfig($usuario) !== null;
        $alcance = estacionesMantenimientoProd($usuario, $estaciones);
        if ($alcance === []) continue;
        $porEstacion = [];
        foreach ($alcance as $estacionId => $nombre) {
            $pendientes = pendientesMantenimientoProd((int) $estacionId, (int) $ahora->format('Y'));
            if ($pendientes !== []) {
                $porEstacion[(int) $estacionId] = ['estacion' => (string) $nombre, 'pendientes' => $pendientes];
                $pendientesPorEstacion[(int) $estacionId] = ['estacion' => (string) $nombre, 'registros' => count($pendientes)];
            }
        }
        if ($porEstacion === []) continue;
        $tipo = $multi ? 'usuarios_multiestacion_con_pendientes' : 'usuarios_personales_con_pendientes';
        $totales[$tipo]++;
        $cantidad = array_sum(array_map(static fn (array $estacion): int => count($estacion['pendientes']), $porEstacion));
        $binding = TokenTelegram::verifiedBindingForUser($usuarioId);
        $chatValido = $binding !== null && $binding->isVerified() && (int) $binding->chat_id > 0;
        if ($chatValido) $totales['telegram_posible']++;
        $lineas = [];
        if ($multi) {
            foreach ($porEstacion as $datos) $lineas[] = '⛽ ' . $datos['estacion'] . ' · ' . count($datos['pendientes']) . ' pendiente(s)';
        } else {
            $datos = reset($porEstacion);
            $lineas[] = '⛽ ' . $datos['estacion'] . ' · ' . $cantidad . ' pendiente(s)';
            foreach (resumenMantenimientoProd($datos['pendientes']) as $actividad => $resumen) {
                $lineas[] = '• ' . $actividad . ' · ' . $resumen['cantidad'] . ' pendiente(s)'
                    . ($resumen['fecha'] !== '' ? ' · desde ' . $resumen['fecha'] : '');
            }
        }
        $mensaje = '🛠️ Mantenimiento preventivo pendiente' . ($multi ? ' · resumen multiestación' : '')
            . "\n📅 Corte: " . $ahora->format('d/m/Y') . "\n\n"
            . 'Debes realizar los mantenimientos pendientes y registrar su seguimiento en Portal3.'
            . "\n\n" . implode("\n", $lineas)
            . ($multi ? "\n\nTotal de tus estaciones: {$cantidad} pendiente(s)." : '')
            . "\n\n📲 Consultar y completar: https://portal3.admongas.com.mx/sasisopa/control-actividades-procesos/mantenimiento-preventivo";
        $destinatarios[] = ['usuario_id' => $usuarioId, 'estacion_id' => (int) array_key_first($porEstacion),
            'titulo' => 'Mantenimiento preventivo pendiente', 'mensaje' => $mensaje,
            'chat_id' => $chatValido ? (int) $binding->chat_id : null, 'pendientes' => $cantidad, 'multiestacion' => $multi];
    }
    ksort($pendientesPorEstacion);
    $totales['mantenimientos_pendientes'] = array_sum(array_map(static fn (array $estacion): int => $estacion['registros'], $pendientesPorEstacion));
    return ['totales' => $totales, 'pendientes_por_estacion' => array_values($pendientesPorEstacion), 'destinatarios' => $destinatarios];
}

function registrarMantenimientoProd(DateTimeImmutable $ahora, array $destinatarios, string $turno): int
{
    $evento = $ahora->format('Y-m-d') . '|' . $turno;
    $filas = array_map(static fn (array $aviso): array => [
        'usuario_id' => $aviso['usuario_id'], 'estacion_id' => $aviso['estacion_id'],
        'fuente' => 'mantenimiento_preventivo_sasisopa', 'evento_clave' => $evento . '|' . $aviso['usuario_id'],
        'titulo' => $aviso['titulo'], 'mensaje' => $aviso['mensaje'], 'creado_en' => $ahora->format('Y-m-d H:i:s'),
    ], $destinatarios);
    $total = 0;
    foreach (array_chunk($filas, 100) as $lote) $total += DB::table('portal3_notificaciones')->insertOrIgnore($lote);
    return $total;
}

function enviarTelegramMantenimientoProd(array $destinatarios, DateTimeImmutable $ahora, string $turno): array
{
    if ($destinatarios === []) return ['telegram_enviados' => 0, 'telegram_omitidos_sin_vinculo_o_ya_enviados' => 0, 'telegram_fallidos_o_inciertos' => 0];
    $directorio = (string) getenv('STATE_DIRECTORY');
    if ($directorio !== '/var/lib/portal3-avisos-mantenimiento-preventivo-prod' || !is_dir($directorio) || !is_writable($directorio)) {
        throw new RuntimeException('Falta el directorio privado de estado del servicio.');
    }
    $archivo = $directorio . '/telegram-' . $ahora->format('Y-m-d') . '-' . $turno . '.log';
    $stream = fopen($archivo, 'c+');
    if (!$stream || !flock($stream, LOCK_EX)) throw new RuntimeException('No se pudo reservar el estado anti duplicados de Telegram.');
    @chmod($archivo, 0600);
    $reservados = [];
    rewind($stream);
    while (($linea = fgets($stream)) !== false) {
        if (preg_match('/^[1-9]\d*\n?$/D', $linea) !== 1) throw new RuntimeException('El estado anti duplicados requiere revisión.');
        $reservados[(int) trim($linea)] = true;
    }
    $token = preg_replace('/^bot(?=\d+:)/i', '', trim(telegramBotToken()));
    if (!is_string($token) || !preg_match('/^\d+:[A-Za-z0-9_-]+$/D', $token) || !function_exists('curl_init')) {
        throw new RuntimeException('No está disponible el perfil Telegram DEV o PHP cURL.');
    }
    $telegram = new TelegramService($token);
    $enviados = $omitidos = $fallidos = 0;
    foreach ($destinatarios as $aviso) {
        $id = (int) $aviso['usuario_id'];
        if ($aviso['chat_id'] === null || isset($reservados[$id])) { $omitidos++; continue; }
        fseek($stream, 0, SEEK_END);
        $linea = $id . "\n";
        if (fwrite($stream, $linea) !== strlen($linea) || !fflush($stream) || !fsync($stream)) {
            throw new RuntimeException('No se pudo guardar la reserva anti duplicados de Telegram.');
        }
        $reservados[$id] = true;
        $mensaje = htmlspecialchars($aviso['mensaje'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        if (strlen($mensaje) > 3900) $mensaje = mb_strcut($mensaje, 0, 3600, 'UTF-8') . "\n\nLa lista completa está en la campana de Portal3.";
        if ($telegram->sendMessage((int) $aviso['chat_id'], $mensaje)) $enviados++; else $fallidos++;
    }
    flock($stream, LOCK_UN); fclose($stream);
    return ['telegram_enviados' => $enviados, 'telegram_omitidos_sin_vinculo_o_ya_enviados' => $omitidos, 'telegram_fallidos_o_inciertos' => $fallidos];
}

try {
    $opciones = getopt('', ['dry-run']);
    $dryRun = array_key_exists('dry-run', $opciones);
    $appEnv = strtolower(trim((string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: '')));
    if (!in_array($appEnv, ['prod', 'production'], true)
        || (string) ($_ENV['DB_DATABASE'] ?? '') !== 'admongas_portal'
        || getenv('TELEGRAM_BOT_PROFILE') !== 'DEV'
        || (!$dryRun && getenv('PORTAL3_MANT_PREV_PROGRAMADO') !== '1')) {
        throw new RuntimeException('El servicio requiere Portal3 producción y perfil Telegram DEV.');
    }
    Database::initialize();
    if ((string) (DB::connection()->selectOne('SELECT DATABASE() AS nombre')->nombre ?? '') !== 'admongas_portal') {
        throw new RuntimeException('La conexión activa no corresponde a la base Portal3 de producción.');
    }
    $token = preg_replace('/^bot(?=\d+:)/i', '', trim(telegramBotToken()));
    if (!is_string($token) || !preg_match('/^\d+:[A-Za-z0-9_-]+$/D', $token)) {
        throw new RuntimeException('No está disponible una credencial Telegram válida para el perfil configurado.');
    }
    $ahora = new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City'));
    $plan = planMantenimientoProd($ahora);
    $turno = (int) $ahora->format('G') < 13 ? '0945' : '1545';
    if ($dryRun) {
        echo json_encode(['entorno' => 'Producción', 'modulo' => 'Mantenimiento preventivo SASISOPA', 'modo' => 'diagnostico_solo_lectura',
            'fecha_corte' => $ahora->format('Y-m-d'), 'horarios_programados' => ['lunes a viernes 09:45', 'lunes a viernes 15:45'],
            'totales' => $plan['totales'], 'pendientes_por_estacion' => $plan['pendientes_por_estacion'],
            'avisos_escritos' => 0, 'telegram_enviados' => 0], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    if (!in_array($ahora->format('N'), ['1', '2', '3', '4', '5'], true)) {
        echo json_encode(['entorno' => 'Producción', 'modulo' => 'Mantenimiento preventivo SASISOPA', 'modo' => 'fuera_de_lunes_a_viernes'], JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    $campana = registrarMantenimientoProd($ahora, $plan['destinatarios'], $turno);
    $telegram = enviarTelegramMantenimientoProd($plan['destinatarios'], $ahora, $turno);
    echo json_encode(['entorno' => 'Producción', 'modulo' => 'Mantenimiento preventivo SASISOPA', 'modo' => 'programado',
        'fecha' => $ahora->format('Y-m-d'), 'turno' => $turno, 'usuarios_previstos' => count($plan['destinatarios']),
        'totales' => $plan['totales'], 'avisos_nuevos_en_portal3' => $campana] + $telegram,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
    exit($telegram['telegram_fallidos_o_inciertos'] > 0 ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, 'No se completó el aviso de Mantenimiento Preventivo: ' . $error::class . PHP_EOL);
    exit(1);
}
