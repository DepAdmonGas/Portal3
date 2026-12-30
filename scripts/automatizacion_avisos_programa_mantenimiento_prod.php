<?php

declare(strict_types=1);

use App\Core\Database;
use App\Models\Operativo\TokenTelegram;
use App\Models\Sasisopa\ProgramaAnualMantenimiento;
use App\Models\Sasisopa\ProgramaAnualMantenimientoDetalle;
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

function estacionesProgramaMantenimientoProd(object $usuario, array $estaciones): array
{
    $multi = MultiestacionService::getConfig($usuario);
    if ($multi === null) {
        $id = (int) ($usuario->id_gas ?? 0);
        return isset($estaciones[$id]) ? [$id => $estaciones[$id]] : [];
    }
    $permitidas = $multi['estaciones'] ?? null;
    return $permitidas === null ? $estaciones : array_intersect_key($estaciones, array_fill_keys(array_map('intval', $permitidas), true));
}

function resumenProgramaMantenimientoProd(int $estacionId, int $year, int $month): array
{
    $programa = ProgramaAnualMantenimiento::query()->where('id_estacion', $estacionId)->where('year', (string) $year)->first();
    if ($programa === null) return ['programa_id' => null, 'actividades' => 0];
    $columnasMes = [1 => 'enero', 2 => 'febrero', 3 => 'marzo', 4 => 'abril', 5 => 'mayo', 6 => 'junio',
        7 => 'julio', 8 => 'agosto', 9 => 'septiembre', 10 => 'octubre', 11 => 'noviembre', 12 => 'diciembre'];
    $columnaMes = $columnasMes[$month] ?? null;
    if ($columnaMes === null) throw new RuntimeException('Mes fuera de rango.');
    $actividades = 0;
    $detalles = ProgramaAnualMantenimientoDetalle::query()->with('mantenimiento:id,detalle,periodicidad')
        ->where('id_programa_fecha', (int) $programa->id)->get();
    foreach ($detalles as $detalle) {
        if (strtolower(trim((string) ($detalle->mantenimiento?->periodicidad ?? ''))) === 'semanal') {
            $actividades += DB::table('po_programa_anual_mantenimiento_calendario')
                ->where('id_estacion', $estacionId)->where('id_mantenimiento', (int) $detalle->id_mantenimiento)
                ->whereYear('fecha', $year)->whereMonth('fecha', $month)->distinct()->count('fecha');
            continue;
        }
        $fecha = trim((string) ($detalle->{$columnaMes} ?? ''));
        if ($fecha !== '' && $fecha !== '0000-00-00') $actividades++;
    }
    return ['programa_id' => (int) $programa->id, 'actividades' => $actividades];
}

function planProgramaMantenimientoProd(DateTimeImmutable $ahora): array
{
    $config = ModuleStationService::getConfig('sasisopa');
    if ($config === null || ($config['tipo_departamento'] ?? '') === 'localidades') {
        throw new RuntimeException('No se pudo confirmar la configuración de estaciones SASISOPA en Portal3.');
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', $config['estaciones_soportadas'] ?? []), static fn (int $id): bool => $id > 0)));
    if ($ids === []) throw new RuntimeException('El módulo SASISOPA no tiene estaciones soportadas configuradas.');
    $estaciones = DB::table('tb_estaciones')->whereIn('id', $ids)->orderBy('numlista')->orderBy('id')->pluck('nombre', 'id')->all();
    $year = (int) $ahora->format('Y');
    $month = (int) $ahora->format('n');
    $nombreMes = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'][$month];
    $destinatarios = [];
    $totales = ['usuarios_con_modulo' => 0, 'usuarios_personales' => 0, 'usuarios_multiestacion' => 0,
        'estaciones_resumidas' => 0, 'actividades_programadas' => 0, 'usuarios_con_telegram_posible' => 0];
    foreach (Usuario::query()->where('estatus', 0)->select(['id', 'id_puesto', 'id_gas'])->lazyById(200) as $usuario) {
        $usuarioId = (int) $usuario->id;
        if (!ModuloService::puedeLeerModulo($usuarioId, 'sasisopa')) continue;
        $totales['usuarios_con_modulo']++;
        $multi = MultiestacionService::getConfig($usuario) !== null;
        $alcance = estacionesProgramaMantenimientoProd($usuario, $estaciones);
        if ($alcance === []) continue;
        $resumenes = [];
        foreach ($alcance as $estacionId => $nombre) {
            $resumen = resumenProgramaMantenimientoProd((int) $estacionId, $year, $month);
            if ($resumen['programa_id'] === null) continue;
            $resumenes[] = ['estacion_id' => (int) $estacionId, 'estacion' => (string) $nombre,
                'programa_id' => $resumen['programa_id'], 'actividades' => $resumen['actividades']];
            $totales['actividades_programadas'] += $resumen['actividades'];
        }
        if ($resumenes === []) continue;
        $totales[$multi ? 'usuarios_multiestacion' : 'usuarios_personales']++;
        $totales['estaciones_resumidas'] += count($resumenes);
        $binding = TokenTelegram::verifiedBindingForUser($usuarioId);
        $chat = $binding !== null && $binding->isVerified() && (int) $binding->chat_id > 0 ? (int) $binding->chat_id : null;
        if ($chat !== null) $totales['usuarios_con_telegram_posible']++;
        $lineas = [];
        foreach ($resumenes as $resumen) $lineas[] = '⛽ ' . $resumen['estacion'] . ' · ' . $resumen['actividades'] . ' actividad(es) programada(s) este mes';
        $mensaje = '🛠️ Recordatorio · Programa Anual de Mantenimiento' . "\n"
            . '📅 Periodo: ' . ucfirst($nombreMes) . ' de ' . $year . "\n"
            . implode("\n", $lineas) . "\n\n"
            . 'Verifica tu Programa Anual de Mantenimiento para seguir al tanto de las actividades.' . "\n\n"
            . '📲 Abrir Programa Anual de Mantenimiento: https://portal3.admongas.com.mx/sasisopa/control-actividades-procesos/programa-anual-mantenimiento';
        $clave = implode(',', array_map(static fn (array $r): string => $r['estacion_id'] . ':' . $r['programa_id'] . ':' . $r['actividades'], $resumenes));
        $destinatarios[] = ['usuario_id' => $usuarioId, 'estacion_id' => (int) $resumenes[0]['estacion_id'],
            'titulo' => 'Recordatorio: Programa Anual de Mantenimiento · ' . ucfirst($nombreMes) . ' ' . $year,
            'mensaje' => $mensaje, 'chat_id' => $chat, 'periodo' => $year . '-' . str_pad((string) $month, 2, '0', STR_PAD_LEFT), 'clave' => $clave];
    }
    return ['periodo' => $year . '-' . str_pad((string) $month, 2, '0', STR_PAD_LEFT), 'totales' => $totales, 'destinatarios' => $destinatarios];
}

function entregarProgramaMantenimientoProd(array $destinatarios, DateTimeImmutable $ahora): array
{
    if ($destinatarios === []) return ['avisos_nuevos_en_portal3' => 0, 'telegram_enviados' => 0,
        'telegram_omitidos_sin_vinculo_o_ya_enviados' => 0, 'telegram_fallidos_o_inciertos' => 0];
    $directorio = (string) getenv('STATE_DIRECTORY');
    if ($directorio !== '/var/lib/portal3-avisos-programa-mantenimiento-prod' || !is_dir($directorio) || !is_writable($directorio)) {
        throw new RuntimeException('Falta el directorio privado de estado del servicio.');
    }
    $stream = fopen($directorio . '/telegram-' . $ahora->format('Y-m') . '.log', 'c+');
    if (!$stream || !flock($stream, LOCK_EX)) throw new RuntimeException('No se pudo reservar el estado anti duplicados de Telegram.');
    @chmod(stream_get_meta_data($stream)['uri'], 0600);
    $reservados = [];
    while (($linea = fgets($stream)) !== false) {
        $id = (int) trim($linea);
        if ($id <= 0) throw new RuntimeException('El estado Telegram requiere revisión.');
        $reservados[$id] = true;
    }
    $filas = [];
    foreach ($destinatarios as $aviso) {
        $id = (int) $aviso['usuario_id'];
        $filas[] = ['usuario_id' => $id, 'estacion_id' => (int) $aviso['estacion_id'], 'fuente' => 'programa_anual_mantenimiento',
            'evento_clave' => $aviso['periodo'] . '|' . $ahora->format('Y-m-d') . '|' . $id . '|' . substr(sha1($aviso['clave']), 0, 16),
            'titulo' => $aviso['titulo'], 'mensaje' => $aviso['mensaje'], 'creado_en' => $ahora->format('Y-m-d H:i:s')];
    }
    $campana = DB::connection()->transaction(static function () use ($filas): int {
        $total = 0;
        foreach (array_chunk($filas, 100) as $lote) $total += DB::table('portal3_notificaciones')->insertOrIgnore($lote);
        return $total;
    });
    $token = preg_replace('/^bot(?=\d+:)/i', '', trim(telegramBotToken()));
    if (!is_string($token) || !preg_match('/^\d+:[A-Za-z0-9_-]+$/D', $token) || !function_exists('curl_init')) {
        throw new RuntimeException('No está disponible el perfil Telegram DEV o PHP cURL.');
    }
    $telegram = new TelegramService($token);
    $enviados = $omitidos = $fallidos = 0;
    foreach ($destinatarios as $aviso) {
        $id = (int) $aviso['usuario_id'];
        if ($aviso['chat_id'] === null || isset($reservados[$id])) { if ($aviso['chat_id'] === null) $omitidos++; continue; }
        fseek($stream, 0, SEEK_END);
        $linea = $id . "\n";
        if (fwrite($stream, $linea) !== strlen($linea) || !fflush($stream) || !fsync($stream)) throw new RuntimeException('No se pudo reservar el envío Telegram.');
        $reservados[$id] = true;
        try {
            if ($telegram->sendMessage((int) $aviso['chat_id'], htmlspecialchars($aviso['mensaje'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))) $enviados++; else $fallidos++;
        } catch (Throwable $error) { $fallidos++; error_log('Telegram Programa Anual Mantenimiento Portal3: ' . $error->getMessage()); }
    }
    flock($stream, LOCK_UN); fclose($stream);
    return ['avisos_nuevos_en_portal3' => $campana, 'telegram_enviados' => $enviados,
        'telegram_omitidos_sin_vinculo_o_ya_enviados' => $omitidos, 'telegram_fallidos_o_inciertos' => $fallidos];
}

try {
    $opciones = getopt('', ['dry-run']);
    $dryRun = array_key_exists('dry-run', $opciones);
    $appEnv = strtolower(trim((string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: '')));
    if (!in_array($appEnv, ['prod', 'production'], true)
        || (string) ($_ENV['DB_DATABASE'] ?? '') !== 'admongas_portal'
        || getenv('TELEGRAM_BOT_PROFILE') !== 'DEV'
        || (!$dryRun && getenv('PORTAL3_PROGRAMA_MANTENIMIENTO_PROGRAMADO') !== '1')) {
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
    $plan = planProgramaMantenimientoProd($ahora);
    if ($dryRun) {
        echo json_encode(['entorno' => 'Producción', 'modulo' => 'Programa Anual de Mantenimiento', 'modo' => 'diagnostico_solo_lectura',
            'periodo' => $plan['periodo'], 'horario_programado' => 'día 1 de cada mes, 10:30 America/Mexico_City',
            'totales' => $plan['totales'], 'avisos_escritos' => 0, 'telegram_enviados' => 0],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    if ((int) $ahora->format('j') !== 1 || $ahora->format('H:i') !== '10:30') {
        echo json_encode(['entorno' => 'Producción', 'modulo' => 'Programa Anual de Mantenimiento', 'modo' => 'fuera_de_horario', 'periodo' => $plan['periodo']], JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    $resultado = entregarProgramaMantenimientoProd($plan['destinatarios'], $ahora);
    echo json_encode(['entorno' => 'Producción', 'modulo' => 'Programa Anual de Mantenimiento', 'modo' => 'programado',
        'periodo' => $plan['periodo'], 'destinatarios' => count($plan['destinatarios'])] + $resultado,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
    exit($resultado['telegram_fallidos_o_inciertos'] > 0 ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, 'No se completó el recordatorio del Programa Anual: ' . $error::class . PHP_EOL);
    exit(1);
}
