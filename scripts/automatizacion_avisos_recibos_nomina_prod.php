<?php

declare(strict_types=1);

use App\Core\Database;
use App\Services\RecibosNominaAvisosService;
use App\Services\TelegramService;
use Illuminate\Database\Capsule\Manager as DB;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Disponible únicamente por consola.');
}

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable($root)->safeLoad();

try {
    $opciones = getopt('', ['dry-run']);
    $dryRun = array_key_exists('dry-run', $opciones);
    $appEnv = strtolower(trim((string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: '')));
    if (!in_array($appEnv, ['prod', 'production'], true)
        || (string) ($_ENV['DB_DATABASE'] ?? '') !== 'admongas_portal'
        || getenv('TELEGRAM_BOT_PROFILE') !== 'DEV'
        || (!$dryRun && getenv('PORTAL3_RECIBOS_NOMINA_PROGRAMADO') !== '1')) {
        throw new RuntimeException('El servicio de Nómina requiere entorno, base de producción y perfil Telegram DEV configurado.');
    }
    Database::initialize();
    if ((string) (DB::connection()->selectOne('SELECT DATABASE() AS nombre')->nombre ?? '') !== 'admongas_portal') {
        throw new RuntimeException('La conexión activa no corresponde a la base Portal3 de producción.');
    }
    $token = trim(telegramBotToken());
    if (!preg_match('/^(?:bot)?\d+:[A-Za-z0-9_-]+$/D', $token)) {
        throw new RuntimeException('No hay un token Telegram de producción válido configurado.');
    }

    $ahora = new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City'));
    $horas = ['09:00', '10:30', '14:00', '14:30'];
    if (!$dryRun && !in_array($ahora->format('H:i'), $horas, true)) {
        echo json_encode(['entorno' => 'Producción', 'modulo' => 'Recibos de Nómina', 'modo' => 'fuera_de_horario'], JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    $plan = RecibosNominaAvisosService::plan($ahora, $dryRun);
    if ($dryRun) {
        echo json_encode([
            'entorno' => 'Producción', 'modulo' => 'Recibos de Nómina', 'modo' => 'diagnostico_solo_lectura',
            'fecha_corte' => $ahora->format('Y-m-d'), 'horarios_programados' => $horas,
            'usuarios_elegibles' => count($plan['destinatarios']),
            'usuarios_con_chat_telegram_verificado' => (int) ($plan['totales']['telegram_vinculado'] ?? 0),
            'localidades_elegibles' => (int) ($plan['totales']['localidades_elegibles'] ?? 0),
            'personas_faltantes' => (int) ($plan['totales']['personas_faltantes'] ?? 0),
            'avisos_escritos' => 0, 'telegram_enviados' => 0,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    $stateDir = (string) getenv('STATE_DIRECTORY');
    if ($stateDir !== '/var/lib/portal3-avisos-recibos-nomina-prod' || !is_dir($stateDir) || !is_writable($stateDir)) {
        throw new RuntimeException('Falta el directorio privado de estado anti duplicados.');
    }
    $statePath = $stateDir . '/telegram-' . $ahora->format('Y-m-d') . '.log';
    $stream = fopen($statePath, 'c+');
    if (!$stream || !flock($stream, LOCK_EX)) throw new RuntimeException('No se pudo bloquear el estado anti duplicados.');
    @chmod($statePath, 0600);
    $reservados = [];
    while (($linea = fgets($stream)) !== false) {
        $key = trim($linea);
        if (preg_match('/^[1-9]\d*:[a-f0-9]{40}$/D', $key) !== 1) throw new RuntimeException('El estado anti duplicados requiere revisión.');
        $reservados[$key] = true;
    }

    $telegram = new TelegramService($token);
    $campanas = 0;
    $enviados = 0;
    $sinVinculo = 0;
    $yaReservados = 0;
    $fallidos = 0;
    $contenidoNoConfirmado = 0;
    foreach ($plan['destinatarios'] as $aviso) {
        $usuarioId = (int) $aviso['usuario_id'];
        $acuse = !empty($aviso['es_encargado_acuses']);
        $evento = $ahora->format('Y-m-d|Hi') . '|' . ($acuse ? 'acuse' : 'personal') . '|'
            . sha1(json_encode($aviso['localidades'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $fuente = $acuse ? 'recibos_nomina_acuse' : 'recibos_nomina';
        $insertada = DB::table('portal3_notificaciones')->insertOrIgnore([
            'usuario_id' => $usuarioId,
            'estacion_id' => (int) $aviso['localidades'][0]['localidad_id'],
            'fuente' => $fuente,
            'evento_clave' => $evento,
            'titulo' => (string) $aviso['titulo'],
            'mensaje' => (string) $aviso['mensaje'],
            'creado_en' => $ahora->format('Y-m-d H:i:s'),
        ]);
        $campanas += (int) $insertada;
        $registrado = DB::table('portal3_notificaciones')->where('usuario_id', $usuarioId)
            ->where('fuente', $fuente)->where('evento_clave', $evento)->value('mensaje');
        if (!is_string($registrado) || $registrado !== (string) $aviso['mensaje']) {
            $contenidoNoConfirmado++;
            continue;
        }

        $chatId = (int) ($aviso['chat_id'] ?? 0);
        if ($chatId <= 0) { $sinVinculo++; continue; }
        $key = $usuarioId . ':' . sha1($evento . '|' . $chatId);
        if (isset($reservados[$key])) { $yaReservados++; continue; }
        fseek($stream, 0, SEEK_END);
        if (fwrite($stream, $key . "\n") !== strlen($key) + 1 || !fflush($stream) || !fsync($stream)) {
            throw new RuntimeException('No se pudo guardar la reserva anti duplicados.');
        }
        $reservados[$key] = true;
        if ($telegram->sendMessage($chatId, htmlspecialchars((string) $aviso['mensaje'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))) $enviados++;
        else $fallidos++;
        usleep(1100000);
    }
    flock($stream, LOCK_UN);
    fclose($stream);
    echo json_encode([
        'entorno' => 'Producción', 'modulo' => 'Recibos de Nómina', 'modo' => 'programado',
        'fecha' => $ahora->format('Y-m-d'), 'turno' => $ahora->format('H:i'),
        'usuarios_objetivo' => count($plan['destinatarios']), 'campanas_nuevas' => $campanas,
        'telegram_enviados' => $enviados, 'telegram_sin_vinculo' => $sinVinculo,
        'telegram_ya_reservados' => $yaReservados, 'telegram_fallidos_o_inciertos' => $fallidos,
        'avisos_con_contenido_no_confirmado' => $contenidoNoConfirmado,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
    exit($fallidos > 0 ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, 'No se completó la ejecución: ' . $error::class . PHP_EOL);
    exit(1);
}
