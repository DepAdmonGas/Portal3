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
    exit("Disponible únicamente por consola.\n");
}

function estacionesProgramaMantenimientoDemo(object $usuario, array $estaciones): array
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

function resumenProgramaMantenimientoDemo(int $estacionId, int $year, int $month): array
{
    $programa = ProgramaAnualMantenimiento::query()
        ->where('id_estacion', $estacionId)
        ->where('year', (string) $year)
        ->first();
    if ($programa === null) return ['programa_id' => null, 'actividades' => 0];

    $columnasMes = [
        1 => 'enero', 2 => 'febrero', 3 => 'marzo', 4 => 'abril',
        5 => 'mayo', 6 => 'junio', 7 => 'julio', 8 => 'agosto',
        9 => 'septiembre', 10 => 'octubre', 11 => 'noviembre', 12 => 'diciembre',
    ];
    $columnaMes = $columnasMes[$month] ?? null;
    if ($columnaMes === null) throw new RuntimeException('Mes fuera de rango.');

    $actividades = 0;
    $detalles = ProgramaAnualMantenimientoDetalle::query()
        ->with('mantenimiento:id,detalle,periodicidad')
        ->where('id_programa_fecha', (int) $programa->id)
        ->get();
    foreach ($detalles as $detalle) {
        if (strtolower(trim((string) ($detalle->mantenimiento?->periodicidad ?? ''))) === 'semanal') {
            $actividades += DB::table('po_programa_anual_mantenimiento_calendario')
                ->where('id_estacion', $estacionId)
                ->where('id_mantenimiento', (int) $detalle->id_mantenimiento)
                ->whereYear('fecha', $year)
                ->whereMonth('fecha', $month)
                ->distinct()->count('fecha');
            continue;
        }
        $fecha = trim((string) ($detalle->{$columnaMes} ?? ''));
        if ($fecha !== '' && $fecha !== '0000-00-00') $actividades++;
    }
    return ['programa_id' => (int) $programa->id, 'actividades' => $actividades];
}

function planProgramaMantenimientoDemo(DateTimeImmutable $ahora): array
{
    $config = ModuleStationService::getConfig('sasisopa');
    if ($config === null || ($config['tipo_departamento'] ?? '') === 'localidades') {
        throw new RuntimeException('No se pudo confirmar la configuración de estaciones SASISOPA en Demo.');
    }
    $soportadas = array_values(array_unique(array_filter(array_map('intval', $config['estaciones_soportadas'] ?? []), static fn (int $id): bool => $id > 0)));
    if ($soportadas === []) throw new RuntimeException('El módulo SASISOPA no tiene estaciones soportadas configuradas.');
    $estaciones = DB::table('tb_estaciones')->whereIn('id', $soportadas)
        ->orderBy('numlista')->orderBy('id')->pluck('nombre', 'id')->all();
    $year = (int) $ahora->format('Y');
    $month = (int) $ahora->format('n');
    $nombreMes = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'][$month];
    $usuarios = Usuario::query()->where('estatus', 0)->select(['id', 'id_puesto', 'id_gas']);
    $destinatarios = [];
    $totales = ['usuarios_con_modulo' => 0, 'usuarios_personales' => 0, 'usuarios_multiestacion' => 0,
        'estaciones_resumidas' => 0, 'actividades_programadas' => 0, 'usuarios_con_telegram_posible' => 0];

    foreach ($usuarios->lazyById(200) as $usuario) {
        $usuarioId = (int) $usuario->id;
        if (!ModuloService::puedeLeerModulo($usuarioId, 'sasisopa')) continue;
        $totales['usuarios_con_modulo']++;
        $multi = MultiestacionService::getConfig($usuario) !== null;
        $alcance = estacionesProgramaMantenimientoDemo($usuario, $estaciones);
        if ($alcance === []) continue;

        $resumenes = [];
        foreach ($alcance as $estacionId => $nombre) {
            $resumen = resumenProgramaMantenimientoDemo((int) $estacionId, $year, $month);
            if ($resumen['programa_id'] === null) continue;
            $resumenes[] = ['estacion_id' => (int) $estacionId, 'estacion' => (string) $nombre,
                'programa_id' => $resumen['programa_id'], 'actividades' => $resumen['actividades']];
            $totales['actividades_programadas'] += $resumen['actividades'];
        }
        if ($resumenes === []) continue;
        $totales[$multi ? 'usuarios_multiestacion' : 'usuarios_personales']++;
        $totales['estaciones_resumidas'] += count($resumenes);

        // Demo intentionally permits the same verified test chat to be linked
        // to several accounts. Keep verification per account, without the
        // production uniqueness guard that rejects shared chat IDs.
        $binding = TokenTelegram::forUser($usuarioId)->orderByDesc('id')->first();
        $chat = $binding !== null && $binding->isVerified() && (int) $binding->chat_id > 0 ? (int) $binding->chat_id : null;
        if ($chat !== null) $totales['usuarios_con_telegram_posible']++;
        $lineas = [];
        foreach ($resumenes as $resumen) {
            $conteo = $resumen['actividades'] . ' actividad(es) programada(s) este mes';
            if ($resumen['programa_id'] === null) $conteo = 'programa del año sin capturar';
            $lineas[] = '⛽ ' . $resumen['estacion'] . ' · ' . $conteo;
        }
        $mensaje = '🛠️ Recordatorio · Programa Anual de Mantenimiento' . "\n"
            . '📅 Periodo: ' . ucfirst($nombreMes) . ' de ' . $year . "\n"
            . implode("\n", $lineas) . "\n\n"
            . 'Verifica tu Programa Anual de Mantenimiento para seguir al tanto de las actividades.' . "\n\n"
            . '📲 Abrir Programa Anual de Mantenimiento: https://demo.admongas.com.mx/sasisopa/control-actividades-procesos/programa-anual-mantenimiento';
        $clave = implode(',', array_map(static fn (array $r): string => $r['estacion_id'] . ':' . ($r['programa_id'] ?? 0) . ':' . $r['actividades'], $resumenes));
        $destinatarios[] = ['usuario_id' => $usuarioId, 'estacion_id' => (int) $resumenes[0]['estacion_id'],
            'titulo' => 'Recordatorio: Programa Anual de Mantenimiento · ' . ucfirst($nombreMes) . ' ' . $year,
            'mensaje' => $mensaje, 'chat_id' => $chat, 'resumenes' => $resumenes,
            'periodo' => $year . '-' . str_pad((string) $month, 2, '0', STR_PAD_LEFT), 'clave' => $clave];
    }
    return ['periodo' => $year . '-' . str_pad((string) $month, 2, '0', STR_PAD_LEFT), 'totales' => $totales, 'destinatarios' => $destinatarios];
}

function telegramProgramaMantenimientoDemo(): TelegramService
{
    if (getenv('TELEGRAM_BOT_PROFILE') !== 'DEMO' || !function_exists('curl_init')) {
        throw new RuntimeException('El envío requiere el perfil Telegram DEMO y PHP cURL.');
    }
    $token = preg_replace('/^bot(?=\d+:)/i', '', trim(telegramBotToken()));
    if (!preg_match('/^\d+:[A-Za-z0-9_-]+$/D', $token)) throw new RuntimeException('Falta la credencial del bot de Demo.');
    $curl = curl_init("https://api.telegram.org/bot{$token}/getMe");
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    $respuesta = json_decode(curl_exec($curl) ?: '{}', true);
    $http = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    if ($http !== 200 || ($respuesta['ok'] ?? false) !== true || ($respuesta['result']['username'] ?? '') !== 'demo_portaladmongas_bot') {
        throw new RuntimeException('Telegram no confirmó la identidad del bot de Demo.');
    }
    return new TelegramService($token);
}

function entregarProgramaMantenimientoDemo(array $destinatarios, DateTimeImmutable $ahora, bool $prueba = false): array
{
    $directorio = (string) getenv('STATE_DIRECTORY');
    if ($directorio !== '/var/lib/portal3-avisos-programa-mantenimiento-demo' || !is_dir($directorio) || !is_writable($directorio)) {
        throw new RuntimeException('Falta el directorio privado de estado del servicio Demo.');
    }
    $archivo = $directorio . '/telegram-' . ($prueba ? 'prueba-' . $ahora->format('YmdHi') : $ahora->format('Y-m')) . '.log';
    $stream = fopen($archivo, 'c+');
    if (!$stream || !flock($stream, LOCK_EX)) throw new RuntimeException('No se pudo reservar el estado anti duplicados de Telegram.');
    @chmod($archivo, 0600);
    $reservados = [];
    while (($linea = fgets($stream)) !== false) {
        $id = (int) trim($linea);
        if ($id <= 0) throw new RuntimeException('El estado Telegram requiere revisión.');
        $reservados[$id] = true;
    }

    $filas = [];
    foreach ($destinatarios as $aviso) {
        $id = (int) $aviso['usuario_id'];
        $prefijo = $prueba ? "🧪 Prueba manual · Demo\n\n" : '';
        $filas[] = ['usuario_id' => $id, 'estacion_id' => (int) $aviso['estacion_id'], 'fuente' => 'programa_anual_mantenimiento',
            'evento_clave' => $aviso['periodo'] . '|' . $ahora->format('Y-m-d') . '|' . ($prueba ? 'prueba-' . $ahora->format('Hi') . '|' : '') . $id . '|' . substr(sha1($aviso['clave']), 0, 16),
            'titulo' => ($prueba ? 'PRUEBA · ' : '') . $aviso['titulo'], 'mensaje' => $prefijo . $aviso['mensaje'], 'creado_en' => $ahora->format('Y-m-d H:i:s')];
    }
    $campana = DB::connection()->transaction(static function () use ($filas): int {
        $total = 0;
        foreach (array_chunk($filas, 100) as $lote) $total += DB::table('portal3_notificaciones')->insertOrIgnore($lote);
        return $total;
    });

    $enviados = $omitidos = $fallidos = 0;
    $telegram = null;
    foreach ($destinatarios as $aviso) {
        $id = (int) $aviso['usuario_id'];
        $prefijo = $prueba ? "🧪 Prueba manual · Demo\n\n" : '';
        if ($aviso['chat_id'] === null || isset($reservados[$id])) { if ($aviso['chat_id'] === null) $omitidos++; continue; }
        fseek($stream, 0, SEEK_END);
        $linea = $id . "\n";
        if (fwrite($stream, $linea) !== strlen($linea) || !fflush($stream) || !fsync($stream)) throw new RuntimeException('No se pudo reservar el envío Telegram.');
        $reservados[$id] = true;
        try {
            $telegram ??= telegramProgramaMantenimientoDemo();
            if ($telegram->sendMessage((int) $aviso['chat_id'], htmlspecialchars($prefijo . $aviso['mensaje'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))) $enviados++; else $fallidos++;
            if ($prueba) usleep(1100000);
        } catch (Throwable $error) { $fallidos++; error_log('Telegram Programa Anual Mantenimiento Demo: ' . $error->getMessage()); }
    }
    flock($stream, LOCK_UN);
    fclose($stream);
    return ['avisos_nuevos_en_portal3' => $campana, 'telegram_enviados' => $enviados,
        'telegram_omitidos_sin_vinculo_o_ya_enviados' => $omitidos, 'telegram_fallidos_o_inciertos' => $fallidos];
}

$root = is_file(__DIR__ . '/vendor/autoload.php') ? __DIR__ : dirname(__DIR__);
require $root . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable($root)->safeLoad();
try {
    if (($_ENV['DB_DATABASE'] ?? '') !== 'bd_admongas_v2_preprod') throw new RuntimeException('La configuración no corresponde a Demo.');
    Database::initialize();
    if ((DB::connection()->selectOne('SELECT DATABASE() AS nombre')->nombre ?? '') !== 'bd_admongas_v2_preprod') throw new RuntimeException('La conexión no corresponde a Demo.');
    $_SESSION = [];
    $ahora = new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City'));
    $programado = getenv('PORTAL3_PROGRAMA_MANTENIMIENTO_PROGRAMADO') === '1';
    $prueba = getenv('PORTAL3_PROGRAMA_MANTENIMIENTO_PRUEBA') === '1';
    $chatPruebaRaw = getenv('PORTAL3_PROGRAMA_MANTENIMIENTO_CHAT_PRUEBA');
    $chatPrueba = $chatPruebaRaw === false ? null : filter_var($chatPruebaRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $usuarioPruebaRaw = getenv('PORTAL3_PROGRAMA_MANTENIMIENTO_PRUEBA_USUARIO');
    $usuarioPrueba = $usuarioPruebaRaw === false ? null : filter_var($usuarioPruebaRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($programado && $prueba) throw new RuntimeException('No combines el modo programado con la prueba manual.');
    if ($usuarioPruebaRaw !== false && ($usuarioPrueba === false || !$prueba)) throw new RuntimeException('La cuenta objetivo solo se permite en modo de prueba manual.');
    if ($chatPruebaRaw !== false && ($chatPrueba === false || getenv('TELEGRAM_BOT_PROFILE') !== 'DEMO')) {
        throw new RuntimeException('El chat de prueba requiere un ID positivo y TELEGRAM_BOT_PROFILE=DEMO.');
    }
    if ($prueba && $chatPrueba === null) throw new RuntimeException('La prueba manual requiere el chat general de Telegram de Demo.');
    $plan = planProgramaMantenimientoDemo($ahora);
    if ($prueba && $plan['destinatarios'] === []) throw new RuntimeException('No hay cuentas habilitadas de SASISOPA para la prueba. No se envió nada.');
    if ($prueba) {
        $plan['destinatarios'] = array_values(array_filter($plan['destinatarios'], static fn (array $destinatario): bool => $destinatario['chat_id'] !== null && (int) $destinatario['chat_id'] === (int) $chatPrueba));
        if ($plan['destinatarios'] === []) throw new RuntimeException('No hay cuentas con Telegram verificado en el chat general de Demo y un programa del año actual dentro del alcance. No se envió nada.');
        if ($usuarioPrueba !== null) {
            $plan['destinatarios'] = array_values(array_filter($plan['destinatarios'], static fn (array $destinatario): bool => (int) $destinatario['usuario_id'] === $usuarioPrueba));
            if ($plan['destinatarios'] === []) throw new RuntimeException('La cuenta objetivo no tiene SASISOPA habilitado o no tiene un Programa Anual registrado para su alcance este año. No se envió nada.');
        }
        foreach ($plan['destinatarios'] as &$destinatarioPrueba) $destinatarioPrueba['chat_id'] = $chatPrueba;
        unset($destinatarioPrueba);
        $salida = ['entorno' => 'Demo', 'modulo' => 'Programa Anual de Mantenimiento', 'modo' => 'prueba_manual_chat_demo',
            'periodo' => $plan['periodo'], 'usuarios_objetivo_prueba' => array_column($plan['destinatarios'], 'usuario_id'),
            'destinatarios' => count($plan['destinatarios'])]
            + entregarProgramaMantenimientoDemo($plan['destinatarios'], $ahora, true);
    } elseif ($programado && (int) $ahora->format('j') !== 1) {
        $salida = ['entorno' => 'Demo', 'modulo' => 'Programa Anual de Mantenimiento', 'modo' => 'fuera_del_primer_dia', 'periodo' => $plan['periodo']];
    } elseif ($programado) {
        $salida = ['entorno' => 'Demo', 'modulo' => 'Programa Anual de Mantenimiento', 'modo' => 'programado', 'periodo' => $plan['periodo'], 'destinatarios' => count($plan['destinatarios'])]
            + entregarProgramaMantenimientoDemo($plan['destinatarios'], $ahora, false);
    } else {
        $salida = ['entorno' => 'Demo', 'modulo' => 'Programa Anual de Mantenimiento', 'modo' => 'solo_lectura_sin_envios',
            'periodo' => $plan['periodo'], 'horario_programado' => 'día 1 de cada mes, 10:30 America/Mexico_City',
            'totales' => $plan['totales'], 'usuarios_candidatos_prueba' => array_column($plan['destinatarios'], 'usuario_id'),
            'vistas_previas' => array_slice($plan['destinatarios'], 0, 5)];
    }
    echo json_encode($salida, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'No se completó el diagnóstico: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
