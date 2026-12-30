<?php

declare(strict_types=1);

use App\Core\Database;
use App\Models\Operativo\TokenTelegram;
use App\Models\Sasisopa\RequisitosLegalesCalendario;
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

function fechaLegalDemo(?string $raw): ?DateTimeImmutable
{
    if ($raw === null || $raw === '' || $raw === '0000-00-00') {
        return null;
    }
    $fecha = DateTimeImmutable::createFromFormat('!Y-m-d', substr($raw, 0, 10), new DateTimeZone('America/Mexico_City'));
    return $fecha !== false && $fecha->format('Y-m-d') === substr($raw, 0, 10) ? $fecha : null;
}

function estacionesLegalesDemo(object $usuario, array $estacionesModulo): array
{
    $multi = MultiestacionService::getConfig($usuario);
    if ($multi === null) {
        $id = (int) ($usuario->id_gas ?? 0);
        return isset($estacionesModulo[$id]) ? [$id => $estacionesModulo[$id]] : [];
    }
    $permitidas = $multi['estaciones'] ?? null;
    if ($permitidas === null) {
        return $estacionesModulo;
    }
    return array_intersect_key($estacionesModulo, array_fill_keys(array_map('intval', $permitidas), true));
}

function requisitosPorEstacionDemo(int $estacionId, DateTimeImmutable $hoy): array
{
    $limite = $hoy->modify('+30 days');
    $registros = RequisitosLegalesCalendario::query()
        ->with(['requisito', 'matrizReciente'])
        ->where('id_estacion', $estacionId)
        ->where('estado', 1)
        ->whereHas('requisito', static fn ($q) => $q->where('sgm', 1))
        ->orderBy('nivel_gobierno')->orderBy('id')
        ->get();

    $vencidos = [];
    $proximos = [];
    foreach ($registros as $calendario) {
        if (in_array(trim((string) $calendario->vigencia), ['Permanente', 'Cuando se realice cambio'], true)) {
            continue;
        }
        $matriz = $calendario->matrizReciente;
        $vence = fechaLegalDemo($matriz?->getRawOriginal('fecha_vencimiento'));
        if ($vence === null) {
            continue;
        }
        $item = [
            'nivel' => (string) $calendario->nivel_gobierno,
            'dependencia' => trim((string) ($calendario->requisito?->dependencia ?? '')) ?: 'S/I',
            'permiso' => trim((string) ($calendario->requisito?->permiso ?? '')) ?: 'S/I',
            'fecha' => $vence->format('d/m/Y'),
            'fecha_iso' => $vence->format('Y-m-d'),
        ];
        if ($vence < $hoy) {
            $vencidos[] = $item;
        } elseif ($vence <= $limite) {
            $proximos[] = $item;
        }
    }
    return ['vencidos' => $vencidos, 'proximos' => $proximos];
}

function resumenLegalDemo(array $alertas): array
{
    $vencidos = count($alertas['vencidos']);
    $proximos = count($alertas['proximos']);
    $lineas = [];
    if ($vencidos > 0) {
        $lineas[] = "🔴 Permisos vencidos ({$vencidos}). Se requiere gestionar su renovación:";
        foreach ($alertas['vencidos'] as $item) {
            $lineas[] = '• ' . $item['nivel'] . ' · ' . $item['dependencia'] . ' · ' . $item['permiso'] . ' · venció ' . $item['fecha'];
        }
    }
    if ($proximos > 0) {
        if ($lineas !== []) $lineas[] = '';
        $lineas[] = "🟠 Próximos a vencer en 30 días ({$proximos}). Programa su renovación:";
        foreach ($alertas['proximos'] as $item) {
            $lineas[] = '• ' . $item['nivel'] . ' · ' . $item['dependencia'] . ' · ' . $item['permiso'] . ' · vence ' . $item['fecha'];
        }
    }
    return ['vencidos' => $vencidos, 'proximos' => $proximos, 'detalle' => implode("\n", $lineas)];
}

function planLegalDemo(DateTimeImmutable $ahora, ?int $usuarioObjetivo = null, ?int $chatPrueba = null): array
{
    $config = ModuleStationService::getConfig('sgm');
    if ($config === null || $config['tipo_departamento'] === 'localidades') {
        throw new RuntimeException('No se pudo confirmar el catálogo de estaciones SGM en Demo.');
    }
    $estaciones = DB::table('tb_estaciones')->whereIn('id', $config['estaciones_soportadas'])
        ->orderBy('numlista')->orderBy('id')->pluck('nombre', 'id')->all();
    $usuarios = Usuario::query()->where('estatus', 0)->select(['id', 'id_puesto', 'id_gas']);
    if ($usuarioObjetivo !== null) $usuarios->whereKey($usuarioObjetivo);

    $destinatarios = [];
    $totales = ['personal' => 0, 'multiestacion' => 0, 'vencidos' => 0, 'proximos' => 0, 'telegram_posible' => 0];
    foreach ($usuarios->lazyById(200) as $usuario) {
        $usuarioId = (int) $usuario->id;
        if (!ModuloService::puedeLeerModulo($usuarioId, 'sgm')) continue;
        $alcance = estacionesLegalesDemo($usuario, $estaciones);
        if ($alcance === []) continue;
        $multi = MultiestacionService::getConfig($usuario) !== null;
        $porEstacion = [];
        foreach ($alcance as $estacionId => $nombre) {
            $alertas = requisitosPorEstacionDemo((int) $estacionId, $ahora->setTime(0, 0));
            if ($alertas['vencidos'] !== [] || $alertas['proximos'] !== []) {
                $porEstacion[(int) $estacionId] = ['estacion' => (string) $nombre] + $alertas;
            }
        }
        if ($porEstacion === []) continue;
        $tipo = $multi ? 'multiestacion' : 'personal';
        $totales[$tipo]++;
        foreach ($porEstacion as $datos) {
            $totales['vencidos'] += count($datos['vencidos']);
            $totales['proximos'] += count($datos['proximos']);
        }

        $binding = $chatPrueba === null
            ? TokenTelegram::verifiedBindingForUser($usuarioId)
            : TokenTelegram::forUser($usuarioId)->orderByDesc('id')->first();
        $chatValido = $binding !== null && $binding->isVerified() && $binding->chat_id > 0
            && ($chatPrueba === null || (int) $binding->chat_id === $chatPrueba);
        if ($chatValido) $totales['telegram_posible']++;

        $lineas = [];
        foreach ($porEstacion as $datos) {
            $lineas[] = '⛽ ' . $datos['estacion'];
            $lineas[] = resumenLegalDemo($datos)['detalle'];
            $lineas[] = '';
        }
        $mensaje = '⚖️ Requisitos legales SGM · ' . ($multi ? 'resumen multiestación' : (string) reset($porEstacion)['estacion'])
            . "\n📅 Corte: " . $ahora->format('d/m/Y') . "\n\n" . trim(implode("\n", $lineas))
            . "\n\n📲 Consultar y gestionar: https://demo.admongas.com.mx/sgm/normatividad-aplicable-mediciones/requisito-legal-sgm";
        $destinatarios[] = [
            'usuario_id' => $usuarioId,
            'estacion_id' => (int) array_key_first($porEstacion),
            'titulo' => 'Requisitos legales SGM: permisos vencidos o por vencer',
            'mensaje' => $mensaje,
            'chat_id' => $chatValido ? (int) $binding->chat_id : null,
            'vencidos' => array_sum(array_map(static fn (array $a): int => count($a['vencidos']), $porEstacion)),
            'proximos' => array_sum(array_map(static fn (array $a): int => count($a['proximos']), $porEstacion)),
            'multiestacion' => $multi,
        ];
    }
    return ['totales' => $totales, 'destinatarios' => $destinatarios];
}

function legalTelegramMessage(string $mensaje): string
{
    $mensaje = htmlspecialchars($mensaje, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if (strlen($mensaje) <= 3900) return $mensaje;
    $corte = mb_strcut($mensaje, 0, 3650, 'UTF-8');
    $ultimoSalto = strrpos($corte, "\n");
    if ($ultimoSalto !== false) $corte = substr($corte, 0, $ultimoSalto);
    return $corte . "\n\n📲 La lista completa está en la campana de Portal3.";
}

function confirmarBotRequisitosLegalesDemo(): TelegramService
{
    if (getenv('TELEGRAM_BOT_PROFILE') !== 'DEMO' || !function_exists('curl_init')) {
        throw new RuntimeException('El envío requiere el perfil de Telegram DEMO y PHP cURL.');
    }
    $token = preg_replace('/^bot(?=\d+:)/i', '', trim(telegramBotToken()));
    if (!preg_match('/^\d+:[A-Za-z0-9_-]+$/D', $token)) {
        throw new RuntimeException('Falta la credencial del bot de Demo.');
    }
    $consulta = curl_init("https://api.telegram.org/bot{$token}/getMe");
    curl_setopt_array($consulta, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    $respuesta = json_decode(curl_exec($consulta) ?: '{}', true);
    $http = curl_getinfo($consulta, CURLINFO_HTTP_CODE);
    curl_close($consulta);
    if ($http !== 200 || ($respuesta['ok'] ?? false) !== true
        || ($respuesta['result']['username'] ?? '') !== 'demo_portaladmongas_bot') {
        throw new RuntimeException('Telegram no confirmó la identidad del bot de Demo.');
    }
    return new TelegramService($token);
}

function enviarLegalDemo(array $destinatarios, DateTimeImmutable $ahora, bool $prueba): array
{
    $directory = (string) getenv('STATE_DIRECTORY');
    if ($directory !== '/var/lib/portal3-avisos-requisitos-legales-sgm-demo' || !is_dir($directory) || !is_writable($directory)) {
        throw new RuntimeException('Falta el directorio privado de estado del servicio de Demo.');
    }
    $file = $directory . '/telegram-' . ($prueba ? 'prueba-' : '') . $ahora->format('Y-m-d') . '.log';
    $stream = fopen($file, 'c+');
    if (!$stream || !flock($stream, LOCK_EX)) throw new RuntimeException('No se pudo reservar el estado de envío Telegram.');
    @chmod($file, 0600);
    $reserved = [];
    rewind($stream);
    while (($line = fgets($stream)) !== false) {
        if (preg_match('/^[1-9]\d*\n?$/D', $line) !== 1) throw new RuntimeException('El archivo de estado Telegram requiere revisión.');
        $reserved[(int) trim($line)] = true;
    }
    $telegram = confirmarBotRequisitosLegalesDemo();
    $sent = $skipped = $failed = 0;
    foreach ($destinatarios as $aviso) {
        $id = (int) $aviso['usuario_id'];
        $chat = $aviso['chat_id'];
        if ($chat === null) { $skipped++; continue; }
        if (isset($reserved[$id])) { $skipped++; continue; }
        fseek($stream, 0, SEEK_END);
        $line = $id . "\n";
        if (fwrite($stream, $line) !== strlen($line) || !fflush($stream) || !fsync($stream)) {
            throw new RuntimeException('No se pudo guardar la reserva anti duplicados de Telegram.');
        }
        $reserved[$id] = true;
        if ($telegram->sendMessage((int) $chat, legalTelegramMessage($aviso['mensaje']))) $sent++; else $failed++;
    }
    flock($stream, LOCK_UN);
    fclose($stream);
    return ['telegram_enviados' => $sent, 'telegram_omitidos_sin_vinculo_o_ya_enviados' => $skipped, 'telegram_fallidos_o_inciertos' => $failed];
}

function registrarLegalesDemo(DateTimeImmutable $ahora, array $destinatarios, bool $prueba): array
{
    $fecha = $ahora->format('Y-m-d');
    $fuente = 'requisitos_legales_sgm';
    $evento = $prueba ? $fecha . '|prueba' : $fecha;
    $prefijo = $prueba ? "🧪 Prueba manual · Demo\n\n" : '';
    $filas = array_map(static fn (array $aviso): array => [
        'usuario_id' => $aviso['usuario_id'], 'estacion_id' => $aviso['estacion_id'],
        'fuente' => $fuente, 'evento_clave' => $evento,
        'titulo' => ($prueba ? 'PRUEBA · ' : '') . $aviso['titulo'],
        'mensaje' => $prefijo . $aviso['mensaje'], 'creado_en' => $ahora->format('Y-m-d H:i:s'),
    ], $destinatarios);
    $insertadas = DB::connection()->transaction(static function () use ($filas): int {
        $total = 0;
        foreach (array_chunk($filas, 100) as $lote) $total += DB::table('portal3_notificaciones')->insertOrIgnore($lote);
        return $total;
    });
    return ['avisos_nuevos_en_portal3' => $insertadas, 'usuarios_con_aviso' => array_column($destinatarios, 'usuario_id')];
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
    $chatPrueba = null;
    $chatEnv = getenv('PORTAL3_SGM_CHAT_PRUEBA');
    if ($chatEnv !== false) {
        $chatPrueba = filter_var($chatEnv, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($chatPrueba === false || getenv('TELEGRAM_BOT_PROFILE') !== 'DEMO') throw new RuntimeException('El chat de prueba requiere un ID positivo y el bot DEMO.');
    }
    $usuarioEnv = getenv('PORTAL3_SGM_REQUISITOS_LEGALES_PRUEBA_USUARIO');
    $loteEnv = getenv('PORTAL3_SGM_REQUISITOS_LEGALES_PRUEBA_LOTE');
    $programado = getenv('PORTAL3_SGM_REQUISITOS_LEGALES_PROGRAMADO') === '1';
    $usuario = $usuarioEnv === false ? null : filter_var($usuarioEnv, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($usuarioEnv !== false && ($usuario === false || $programado)) throw new RuntimeException('El ID de prueba no es válido o se mezcló con modo programado.');
    $lote = $loteEnv === false ? null : filter_var($loteEnv, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($loteEnv !== false && ($chatPrueba === null || $lote === false || $usuarioEnv !== false || $programado)) {
        throw new RuntimeException('La prueba por lote requiere el chat compartido de Demo, una cantidad válida y no combinar otros modos.');
    }
    $plan = planLegalDemo($ahora, $usuario === false ? null : $usuario, $chatPrueba);
    if ($usuarioEnv !== false && $plan['destinatarios'] === []) throw new RuntimeException('La cuenta no tiene acceso SGM o no tiene permisos vencidos/próximos a vencer en Demo.');
    if ($loteEnv !== false && count($plan['destinatarios']) !== $lote) {
        throw new RuntimeException('Cambió el número de cuentas del diagnóstico. Se esperaban ' . (int) $lote
            . ' y ahora hay ' . count($plan['destinatarios']) . '. No se creó ni envió el lote.');
    }
    if ($programado && !in_array($ahora->format('N'), ['1', '3', '5'], true)) {
        $resultado = ['entorno' => 'Demo', 'modulo' => 'SGM', 'modo' => 'fuera_de_lunes_miercoles_o_viernes', 'telegram_enviados' => 0];
    } elseif ($programado || $usuarioEnv !== false || $loteEnv !== false) {
        $destinatarios = $plan['destinatarios'];
        foreach ($destinatarios as $index => $aviso) {
            if ($usuarioEnv !== false || $loteEnv !== false) $destinatarios[$index]['mensaje'] = "🧪 Prueba manual · Demo\n\n" . $aviso['mensaje'];
        }
        $esPrueba = $usuarioEnv !== false || $loteEnv !== false;
        $campana = registrarLegalesDemo($ahora, $destinatarios, $esPrueba);
        $telegram = enviarLegalDemo($destinatarios, $ahora, $esPrueba);
        $modo = $programado ? 'programado' : ($loteEnv !== false ? 'prueba_manual_lote' : 'prueba_manual_usuario');
        $resultado = ['entorno' => 'Demo', 'modulo' => 'SGM', 'modo' => $modo,
            'fecha' => $ahora->format('Y-m-d'), 'usuarios_previstos' => count($destinatarios), 'totales' => $plan['totales']]
            + $campana + $telegram;
    } else {
        $ejemplos = array_slice($plan['destinatarios'], 0, 3);
        $resultado = ['entorno' => 'Demo', 'modulo' => 'SGM', 'modo' => 'solo_lectura_sin_envios', 'fecha_corte' => $ahora->format('Y-m-d'),
            'usuarios_personales' => $plan['totales']['personal'], 'usuarios_multiestacion' => $plan['totales']['multiestacion'],
            'permisos_vencidos' => $plan['totales']['vencidos'], 'permisos_proximos_a_vencer' => $plan['totales']['proximos'],
            'usuarios_con_telegram_posible' => $plan['totales']['telegram_posible'], 'usuarios_con_alerta' => array_column($plan['destinatarios'], 'usuario_id'),
            'vistas_previas' => array_map(static fn (array $a): array => ['usuario_id' => $a['usuario_id'], 'multiestacion' => $a['multiestacion'],
                'vencidos' => $a['vencidos'], 'proximos' => $a['proximos'], 'mensaje' => $a['mensaje']], $ejemplos)];
    }
    echo json_encode($resultado, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'No se completó la ejecución: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
