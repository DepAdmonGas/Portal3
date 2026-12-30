<?php

declare(strict_types=1);

use App\Core\Database;
use App\Models\MultiestacionUsuario;
use App\Models\Operativo\TokenTelegram;
use App\Models\Usuario;
use App\Services\ModuloDptoOperativoService;
use App\Services\ModuleStationService;
use App\Services\TelegramService;
use Illuminate\Database\Capsule\Manager as DB;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Disponible únicamente por consola.');
}

function planClientesMesDemo(DateTimeImmutable $ahora, ?int $chatPrueba): array
{
    $configModulo = ModuleStationService::getConfig('corte-diario');
    if ($configModulo === null) throw new RuntimeException('El módulo de Corte Diario/Clientes no está habilitado en Demo.');
    $estacionesModulo = array_fill_keys(array_map('intval', $configModulo['estaciones_soportadas'] ?? []), true);
    if ($estacionesModulo === []) throw new RuntimeException('El módulo no tiene estaciones soportadas configuradas.');
    $nombresElegibles = ['palo solo', 'interlomas', 'san agustin', 'gasomira', 'valle de guadalupe', 'esmegas', 'xochimilco', 'bosque real'];
    $inicioMesActual = $ahora->modify('first day of this month');
    $yearActual = (int) $inicioMesActual->format('Y');
    $mesActual = (int) $inicioMesActual->format('n');
    $meses = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    $catalogo = DB::table('tb_estaciones')->orderBy('numlista')->orderBy('id')->pluck('nombre', 'id')->all();
    $destinatarios = [];
    $totales = ['usuarios_con_acceso' => 0, 'puestos_fuera_de_alcance' => 0, 'multiestacion_excluidos' => 0, 'estaciones_fuera_de_alcance' => 0, 'usuarios_con_periodos_pendientes' => 0, 'periodos_pendientes' => 0, 'periodos_finalizados' => 0, 'telegram_posible' => 0];

    foreach (Usuario::query()->where('estatus', 0)->select(['id', 'id_gas', 'id_puesto'])->lazyById(200) as $usuario) {
        $permiso = ModuloDptoOperativoService::getPermiso((int) $usuario->id, 'corporativo');
        if ((int) ($permiso['leer'] ?? 0) !== 1) continue;
        if (!in_array((int) ($usuario->id_puesto ?? 0), [6, 7], true)) {
            $totales['puestos_fuera_de_alcance']++;
            continue;
        }
        // El alcance de este aviso es individual por puesto y estación. Se
        // excluyen configuraciones multiestación asignadas directamente a la
        // cuenta; la configuración heredada del puesto no reemplaza su id_gas.
        if (MultiestacionUsuario::query()->where('id_usuario', (int) $usuario->id)->where('activo', true)->exists()) {
            $totales['multiestacion_excluidos']++;
            continue;
        }
        $estacionId = (int) ($usuario->id_gas ?? 0);
        if ($estacionId <= 0 || !isset($catalogo[$estacionId]) || !isset($estacionesModulo[$estacionId])) {
            $totales['estaciones_fuera_de_alcance']++;
            continue;
        }
        $nombreClave = strtolower(trim(strtr((string) $catalogo[$estacionId], ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', 'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ü' => 'u', 'Ñ' => 'n'])));
        if ($estacionId === 8 || $nombreClave === 'comodines' || !in_array($nombreClave, $nombresElegibles, true)) {
            $totales['estaciones_fuera_de_alcance']++;
            continue;
        }
        $totales['usuarios_con_acceso']++;
        $periodos = DB::table('op_corte_mes as m')
            ->join('op_corte_year as y', 'y.id', '=', 'm.id_year')
            ->where('y.id_estacion', $estacionId)
            ->whereBetween('y.year', [$yearActual - 1, $yearActual])
            ->where(function ($query) use ($yearActual, $mesActual): void {
                $query->where('y.year', '<', $yearActual)
                    ->orWhere(function ($actual) use ($yearActual, $mesActual): void {
                        $actual->where('y.year', '=', $yearActual)->where('m.mes', '<', $mesActual);
                    });
            })
            ->orderByDesc('y.year')->orderByDesc('m.mes')
            ->get(['m.id', 'm.mes', 'y.year']);
        if ($periodos->isEmpty()) continue;
        $idsMes = $periodos->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $finalizados = DB::table('op_consumos_pagos_resumen_finalizar')->whereIn('id_mes', $idsMes)->pluck('id_mes')->map(static fn ($id): int => (int) $id)->all();
        $finalizadosSet = array_fill_keys($finalizados, true);
        $pendientes = [];
        foreach ($periodos as $periodo) {
            if (isset($finalizadosSet[(int) $periodo->id])) { $totales['periodos_finalizados']++; continue; }
            $mes = (int) $periodo->mes; $year = (int) $periodo->year;
            $pendientes[] = ['mes' => $mes, 'year' => $year, 'texto' => $meses[$mes] . ' de ' . $year,
                'url' => 'https://demo.admongas.com.mx/departamento-operativo/clientes-mes/' . $year . '/' . $mes];
        }
        if ($pendientes === []) continue;

        $binding = $chatPrueba === null
            ? TokenTelegram::verifiedBindingForUser((int) $usuario->id)
            : TokenTelegram::forUser((int) $usuario->id)->orderByDesc('id')->first();
        $chatValido = $binding !== null && $binding->isVerified() && (int) $binding->chat_id > 0
            && ($chatPrueba === null || (int) $binding->chat_id === $chatPrueba);
        if ($chatValido) $totales['telegram_posible']++;
        $totales['usuarios_con_periodos_pendientes']++;
        $totales['periodos_pendientes'] += count($pendientes);
        $lineas = [];
        foreach ($pendientes as $pendiente) $lineas[] = '• ' . ucfirst($pendiente['texto']);
        $mensaje = '👥 Recordatorio · Resumen de Clientes' . "\n"
            . '⛽ Estación: ' . $catalogo[$estacionId] . "\n"
            . '📋 Periodos pendientes por finalizar (' . count($pendientes) . '):' . "\n"
            . implode("\n", $lineas) . "\n\n"
            . 'No olvides revisar y finalizar cada Resumen de Clientes pendiente en Portal3.' . "\n\n"
            . '📲 Abrir Resumen de Clientes: ' . $pendientes[0]['url'];
        $periodosClave = implode(',', array_map(static fn (array $item): string => $item['year'] . '-' . str_pad((string) $item['mes'], 2, '0', STR_PAD_LEFT), $pendientes));
        $periodoTexto = implode(', ', array_column($pendientes, 'texto'));
        $destinatarios[] = ['usuario_id' => (int) $usuario->id, 'estacion_id' => $estacionId,
            'estacion' => (string) $catalogo[$estacionId], 'periodo' => $inicioMesActual->format('Y-m'),
            'periodos_pendientes' => $periodosClave, 'titulo' => 'Recordatorio: finalizar ' . count($pendientes) . ' periodo(s) pendiente(s) de Clientes',
            'periodos' => $periodoTexto,
            'telegram_posible' => $chatValido, 'chat_id' => $chatValido ? (int) $binding->chat_id : null, 'mensaje' => $mensaje];
    }
    return ['periodo_hasta' => $inicioMesActual->modify('-1 month')->format('Y-m'),
        'totales' => $totales, 'destinatarios' => $destinatarios];
}

function confirmarBotClientesMesDemo(): TelegramService
{
    if (getenv('TELEGRAM_BOT_PROFILE') !== 'DEMO' || !function_exists('curl_init')) throw new RuntimeException('El envío requiere el perfil Telegram DEMO y PHP cURL.');
    $token = preg_replace('/^bot(?=\d+:)/i', '', trim(telegramBotToken()));
    if (!preg_match('/^\d+:[A-Za-z0-9_-]+$/D', $token)) throw new RuntimeException('Falta la credencial del bot de Demo.');
    $curl = curl_init("https://api.telegram.org/bot{$token}/getMe");
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    $respuesta = json_decode(curl_exec($curl) ?: '{}', true); $http = curl_getinfo($curl, CURLINFO_HTTP_CODE); curl_close($curl);
    if ($http !== 200 || ($respuesta['ok'] ?? false) !== true || ($respuesta['result']['username'] ?? '') !== 'demo_portaladmongas_bot') throw new RuntimeException('Telegram no confirmó la identidad del bot de Demo.');
    return new TelegramService($token);
}

function entregarClientesMesDemo(array $destinatarios, DateTimeImmutable $ahora, bool $prueba, bool $pruebaReal = false): array
{
    $directorio = (string) getenv('STATE_DIRECTORY');
    if ($directorio !== '/var/lib/portal3-avisos-clientes-mes-demo' || !is_dir($directorio) || !is_writable($directorio)) throw new RuntimeException('Falta el directorio privado de estado del servicio Demo.');
    $archivo = $directorio . '/telegram-' . ($pruebaReal ? 'prueba-real-' : ($prueba ? 'prueba-' : '')) . $ahora->format('Y-m-d') . '.log';
    $stream = fopen($archivo, 'c+');
    if (!$stream || !flock($stream, LOCK_EX)) throw new RuntimeException('No se pudo reservar el estado anti duplicados de Telegram.');
    @chmod($archivo, 0600); $reservados = [];
    while (($linea = fgets($stream)) !== false) { $key = trim($linea); if (preg_match('/^[1-9]\d*:[a-z0-9]+$/D', $key) !== 1) throw new RuntimeException('El estado Telegram requiere revisión.'); $reservados[$key] = true; }
    $filas = []; $enviados = 0; $omitidos = 0; $fallidos = 0;
    $turno = $pruebaReal ? 'prueba-real' : $ahora->format('Hi');
    $telegram = null;
    foreach ($destinatarios as $indice => $aviso) {
        $id = (int) $aviso['usuario_id'];
        $filas[] = ['usuario_id' => $id, 'estacion_id' => (int) $aviso['estacion_id'], 'fuente' => 'clientes_mes',
            'evento_clave' => $aviso['periodo'] . '|' . $ahora->format('Y-m-d') . '|' . $turno . '|' . $id . '|' . substr(sha1($aviso['periodos_pendientes']), 0, 12) . ($pruebaReal ? '|prueba-real' : ($prueba ? '|prueba' : '')),
            'titulo' => ($prueba ? 'PRUEBA · ' : '') . $aviso['titulo'],
            'mensaje' => ($prueba ? "🧪 Prueba manual · Demo\n\n" : '') . $aviso['mensaje'], 'creado_en' => $ahora->format('Y-m-d H:i:s')];
        $key = $id . ':' . $turno;
        if ($aviso['chat_id'] === null || isset($reservados[$key])) { $omitidos++; continue; }
        fseek($stream, 0, SEEK_END); $linea = $key . "\n";
        if (fwrite($stream, $linea) !== strlen($linea) || !fflush($stream) || !fsync($stream)) throw new RuntimeException('No se pudo guardar la reserva anti duplicados.');
        $reservados[$key] = true;
        try {
            $telegram ??= confirmarBotClientesMesDemo();
            if ($telegram->sendMessage((int) $aviso['chat_id'], htmlspecialchars(($prueba ? "🧪 Prueba manual · Demo\n\n" : '') . $aviso['mensaje'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))) $enviados++; else $fallidos++;
            if ($pruebaReal && $indice < count($destinatarios) - 1) usleep(1100000);
        }
        catch (Throwable $e) { $fallidos++; error_log('Telegram Clientes Demo: ' . $e->getMessage()); }
    }
    $campana = DB::connection()->transaction(static function () use ($filas): int { $total = 0; foreach (array_chunk($filas, 100) as $lote) $total += DB::table('portal3_notificaciones')->insertOrIgnore($lote); return $total; });
    flock($stream, LOCK_UN); fclose($stream);
    return ['avisos_nuevos_en_portal3' => $campana, 'telegram_enviados' => $enviados, 'telegram_omitidos_sin_vinculo_o_ya_enviados' => $omitidos, 'telegram_fallidos_o_inciertos' => $fallidos];
}

$root = is_file(__DIR__ . '/vendor/autoload.php') ? __DIR__ : dirname(__DIR__);
require $root . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable($root)->safeLoad();
try {
    if (($_ENV['DB_DATABASE'] ?? '') !== 'bd_admongas_v2_preprod') throw new RuntimeException('La configuración no corresponde a Demo.');
    Database::initialize();
    if ((DB::connection()->selectOne('SELECT DATABASE() AS nombre')->nombre ?? '') !== 'bd_admongas_v2_preprod') throw new RuntimeException('La conexión no corresponde a Demo.');
    $chatRaw = getenv('PORTAL3_CLIENTES_MES_CHAT_PRUEBA'); $chatPrueba = null;
    if ($chatRaw !== false) { $chatPrueba = filter_var($chatRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]); if ($chatPrueba === false || getenv('TELEGRAM_BOT_PROFILE') !== 'DEMO') throw new RuntimeException('El chat de prueba requiere ID positivo y bot DEMO.'); }
    $programado = getenv('PORTAL3_CLIENTES_MES_PROGRAMADO') === '1'; $prueba = getenv('PORTAL3_CLIENTES_MES_PRUEBA') === '1';
    $pruebaReal = getenv('PORTAL3_CLIENTES_MES_PRUEBA_REAL') === '1';
    if (($programado ? 1 : 0) + ($prueba ? 1 : 0) + ($pruebaReal ? 1 : 0) > 1) throw new RuntimeException('No combines ejecución programada y modos de prueba.');
    if (($prueba || $pruebaReal) && $chatPrueba === null) throw new RuntimeException('La prueba requiere el chat compartido de Demo.');
    $ahora = new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City'));
    $plan = planClientesMesDemo($ahora, $chatPrueba);
    if ($pruebaReal && $plan['destinatarios'] === []) throw new RuntimeException('No hay usuarios elegibles con periodos pendientes. No se envió nada.');
    if (($programado || $prueba) && (int) $ahora->format('j') > 3) {
        echo json_encode(['entorno' => 'Demo', 'modulo' => 'Resumen Clientes', 'modo' => 'programado_fuera_de_ventana', 'periodo_hasta' => $plan['periodo_hasta']], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL; exit(0);
    }
    if ($programado || $prueba || $pruebaReal) {
        $resultado = entregarClientesMesDemo($plan['destinatarios'], $ahora, $prueba, $pruebaReal);
        echo json_encode(['entorno' => 'Demo', 'modulo' => 'Resumen Clientes', 'modo' => $pruebaReal ? 'prueba_manual_mensaje_real_lote' : ($prueba ? 'prueba_manual' : 'programado'), 'periodo_hasta' => $plan['periodo_hasta'], 'destinatarios' => count($plan['destinatarios'])] + $resultado, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL; exit(0);
    }
    echo json_encode(['entorno' => 'Demo', 'modulo' => 'Resumen Clientes', 'modo' => 'solo_lectura_sin_envios', 'periodo_hasta' => $plan['periodo_hasta'], 'ventana' => 'Días 1, 2 y 3 de cada mes; incluye únicamente el año actual y el anterior, hasta el mes anterior', 'horarios_programados' => ['días 1, 2 y 3: 08:30', 'días 1, 2 y 3: 14:30'], 'totales' => $plan['totales'], 'vistas_previas' => array_slice($plan['destinatarios'], 0, 5)], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} catch (Throwable $e) { fwrite(STDERR, 'No se pudo completar el diagnóstico: ' . $e->getMessage() . PHP_EOL); exit(1); }

