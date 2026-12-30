<?php

declare(strict_types=1);

use App\Core\Database;
use App\Models\Operativo\TokenTelegram;
use App\Services\RecibosNominaAvisosService;
use App\Services\TelegramService;
use Illuminate\Database\Capsule\Manager as DB;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Disponible únicamente por consola.\n");
}

$root = is_file(__DIR__ . '/../vendor/autoload.php') ? dirname(__DIR__) : dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable($root)->safeLoad();

function confirmarBotRecibosNominaDemo(): TelegramService
{
    if (getenv('TELEGRAM_BOT_PROFILE') !== 'DEMO') {
        throw new RuntimeException('El envío requiere TELEGRAM_BOT_PROFILE=DEMO.');
    }
    $token = preg_replace('/^bot(?=\d+:)/i', '', trim(telegramBotToken()));
    if (!preg_match('/^\d+:[A-Za-z0-9_-]+$/D', $token)) {
        throw new RuntimeException('No se pudo confirmar la credencial del bot Demo.');
    }
    $curl = curl_init("https://api.telegram.org/bot{$token}/getMe");
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    $body = curl_exec($curl);
    $http = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    $respuesta = json_decode($body ?: '{}', true);
    if ($http !== 200 || ($respuesta['ok'] ?? false) !== true
        || ($respuesta['result']['username'] ?? '') !== 'demo_portaladmongas_bot') {
        throw new RuntimeException('Telegram no confirmó que el bot configurado sea el de Demo.');
    }
    return new TelegramService($token);
}

function entregarAvisosRecibosNominaDemo(array $destinatarios, DateTimeImmutable $ahora, bool $pruebaManual, ?int $chatPrueba): array
{
    $stateDir = (string) getenv('STATE_DIRECTORY');
    if ($stateDir !== '/var/lib/portal3-avisos-recibos-nomina-demo'
        || !is_dir($stateDir) || !is_writable($stateDir)) {
        throw new RuntimeException('Falta el directorio privado de estado del servicio Demo.');
    }
    $statePath = $stateDir . '/telegram-' . $ahora->format('Y-m-d') . '.log';
    $stream = fopen($statePath, 'c+');
    if (!$stream || !flock($stream, LOCK_EX)) {
        throw new RuntimeException('No se pudo reservar el estado anti duplicados de Telegram.');
    }
    @chmod($statePath, 0600);
    $reservados = [];
    while (($linea = fgets($stream)) !== false) {
        $key = trim($linea);
        if (preg_match('/^[1-9]\d*:[a-f0-9]{40}$/D', $key) !== 1) {
            throw new RuntimeException('El registro anti duplicados de Telegram requiere revisión.');
        }
        $reservados[$key] = true;
    }

    $campanas = 0;
    $telegramEnviados = 0;
    $telegramOmitidos = 0;
    $telegramFallidos = 0;
    $telegram = null;
    foreach ($destinatarios as $aviso) {
        $usuarioId = (int) $aviso['usuario_id'];
        $evento = $ahora->format('Y-m-d|Hi') . '|' . ($aviso['es_encargado_acuses'] ? 'acuse' : 'personal')
            . '|' . sha1(json_encode($aviso['localidades'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $titulo = (string) $aviso['titulo'];
        $mensaje = (string) $aviso['mensaje'];
        $textoNormal = getenv('PORTAL3_RECIBOS_NOMINA_TEXTO_NORMAL') === '1';
        if ($pruebaManual && !$textoNormal) {
            $titulo = 'PRUEBA · ' . $titulo;
            $mensaje = "🧪 PRUEBA MANUAL · Demo\n\n" . $mensaje;
        }
        if ($pruebaManual) {
            $evento .= '|prueba|' . $ahora->format('YmdHis');
        }
        $fuente = $aviso['es_encargado_acuses'] ? 'recibos_nomina_acuse' : 'recibos_nomina';
        $insertado = DB::table('portal3_notificaciones')->insertOrIgnore([
            'usuario_id' => $usuarioId,
            'estacion_id' => (int) $aviso['localidades'][0]['localidad_id'],
            'fuente' => $fuente,
            'evento_clave' => $evento,
            'titulo' => $titulo,
            'mensaje' => $mensaje,
            'creado_en' => $ahora->format('Y-m-d H:i:s'),
        ]);
        if ((int) $insertado > 0) $campanas++;

        $chatRegistrado = (int) ($aviso['chat_id'] ?? 0);
        if ($chatRegistrado <= 0) {
            $telegramOmitidos++;
            continue;
        }
        // El chat general de prueba redirige únicamente los mensajes de
        // cuentas con vínculo Telegram verificado. Nunca agrega destinatarios.
        $chatId = $chatPrueba ?? $chatRegistrado;
        $key = $usuarioId . ':' . sha1($evento . '|' . $chatId);
        if (isset($reservados[$key])) {
            $telegramOmitidos++;
            continue;
        }
        // Reserva antes del envío: ante resultado incierto no se duplica el
        // mensaje en la siguiente ejecución del servicio.
        fseek($stream, 0, SEEK_END);
        if (fwrite($stream, $key . "\n") !== strlen($key) + 1 || !fflush($stream) || !fsync($stream)) {
            throw new RuntimeException('No se pudo guardar la reserva anti duplicados.');
        }
        $reservados[$key] = true;
        try {
            $telegram ??= confirmarBotRecibosNominaDemo();
            if ($telegram->sendMessage($chatId, htmlspecialchars($mensaje, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))) {
                $telegramEnviados++;
            } else {
                $telegramFallidos++;
            }
            usleep(1100000);
        } catch (Throwable $e) {
            $telegramFallidos++;
            error_log('Telegram Recibos Nómina Demo: ' . $e::class);
        }
    }
    flock($stream, LOCK_UN);
    fclose($stream);
    return [
        'avisos_nuevos_en_portal3' => $campanas,
        'telegram_enviados' => $telegramEnviados,
        'telegram_omitidos_sin_vinculo_o_duplicados' => $telegramOmitidos,
        'telegram_fallidos_o_inciertos' => $telegramFallidos,
    ];
}

try {
    if (($_ENV['DB_DATABASE'] ?? '') !== 'bd_admongas_v2_preprod') {
        throw new RuntimeException('La configuración DB no corresponde a Demo; no se consultó ni modificó otra base.');
    }
    Database::initialize();
    if ((DB::connection()->selectOne('SELECT DATABASE() AS nombre')->nombre ?? '') !== 'bd_admongas_v2_preprod') {
        throw new RuntimeException('La conexión activa no corresponde a Demo.');
    }

    $programado = getenv('PORTAL3_RECIBOS_NOMINA_PROGRAMADO') === '1';
    $pruebaManual = getenv('PORTAL3_RECIBOS_NOMINA_PRUEBA_REAL') === '1';
    $vistaPrevia = getenv('PORTAL3_RECIBOS_NOMINA_VISTA_PREVIA') === '1';
    $textoNormal = getenv('PORTAL3_RECIBOS_NOMINA_TEXTO_NORMAL') === '1';
    $todosChatsRegistrados = getenv('PORTAL3_RECIBOS_NOMINA_PRUEBA_CHATS_REGISTRADOS') === '1';
    if ((int) $programado + (int) $pruebaManual + (int) $vistaPrevia > 1) {
        throw new RuntimeException('Usa un solo modo: programado, prueba real o vista previa.');
    }
    if ($todosChatsRegistrados && !$pruebaManual) {
        throw new RuntimeException('El envío a chats registrados solo se permite en una prueba manual.');
    }
    if ($textoNormal && !$pruebaManual) {
        throw new RuntimeException('El texto normal solo se permite en una prueba manual controlada.');
    }
    $chatRaw = getenv('PORTAL3_RECIBOS_NOMINA_CHAT_PRUEBA');
    $chatPrueba = null;
    if ($chatRaw !== false && trim($chatRaw) !== '') {
        $chatPrueba = filter_var($chatRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($chatPrueba === false || getenv('TELEGRAM_BOT_PROFILE') !== 'DEMO') {
            throw new RuntimeException('El chat compartido de prueba requiere un ID positivo y el bot DEMO.');
        }
    }
    if ($chatPrueba !== null && !$pruebaManual) {
        throw new RuntimeException('El chat compartido solo se permite con PORTAL3_RECIBOS_NOMINA_PRUEBA_REAL=1.');
    }
    $usuarioFiltro = null;
    $usuarioRaw = getenv('PORTAL3_RECIBOS_NOMINA_USUARIO_PRUEBA');
    if ($pruebaManual && $usuarioRaw !== false && trim($usuarioRaw) !== '') {
        $usuarioFiltro = filter_var($usuarioRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($usuarioFiltro === false) throw new RuntimeException('El ID de usuario de prueba no es válido.');
    }
    if ($pruebaManual && $usuarioFiltro === null && $chatPrueba === null) {
        if (!$todosChatsRegistrados) {
            throw new RuntimeException('La prueba requiere un usuario específico, el chat general de Demo o el modo explícito de chats registrados.');
        }
    }
    if ($todosChatsRegistrados && $chatPrueba !== null) {
        throw new RuntimeException('No combines chats registrados con el chat general de prueba.');
    }
    if ($pruebaManual && getenv('TELEGRAM_BOT_PROFILE') !== 'DEMO') {
        throw new RuntimeException('La prueba manual requiere TELEGRAM_BOT_PROFILE=DEMO.');
    }
    if ($programado && (getenv('TELEGRAM_BOT_PROFILE') !== 'DEMO'
        || getenv('STATE_DIRECTORY') !== '/var/lib/portal3-avisos-recibos-nomina-demo')) {
        throw new RuntimeException('La ejecución programada requiere el perfil y directorio privado de Demo.');
    }

    $ahora = new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City'));
    $soloLectura = !$programado && !$pruebaManual;
    $plan = RecibosNominaAvisosService::plan($ahora, $soloLectura || $vistaPrevia || $pruebaManual, $usuarioFiltro);
    if ($programado || $pruebaManual) {
        if ($destinatarios = $plan['destinatarios']) {
            $resultado = entregarAvisosRecibosNominaDemo($destinatarios, $ahora, $pruebaManual, $chatPrueba);
        } else {
            $resultado = ['avisos_nuevos_en_portal3' => 0, 'telegram_enviados' => 0,
                'telegram_omitidos_sin_vinculo_o_duplicados' => 0, 'telegram_fallidos_o_inciertos' => 0];
        }
        echo json_encode(['entorno' => 'Demo', 'modulo' => 'Recibos de Nómina',
            'modo' => $pruebaManual
                ? ($todosChatsRegistrados
                    ? 'prueba_manual_chats_registrados'
                    : ($textoNormal ? 'prueba_manual_texto_normal' : ($chatPrueba !== null && $usuarioFiltro === null ? 'prueba_manual_todos_al_chat_demo' : 'prueba_manual_usuario')))
                : 'programado',
            'usuarios_objetivo' => count($plan['destinatarios']),
            'resumen_destinatarios' => array_map(static function (array $aviso): array {
                return [
                    'usuario_id' => (int) $aviso['usuario_id'],
                    'puesto_id' => (int) ($aviso['puesto_id'] ?? 0),
                    'puesto' => (string) ($aviso['puesto'] ?? ''),
                    'tipo' => $aviso['es_encargado_acuses'] ? 'acuse' : 'registro de nómina',
                    'telegram_verificado' => (int) ($aviso['chat_id'] ?? 0) > 0,
                    'localidades' => array_map(static function (array $localidad): string {
                        $periodo = $localidad['descripcion'] . ' ' . $localidad['numero'];
                        return $localidad['localidad'] . ' · ' . $periodo
                            . (isset($localidad['faltantes']) ? ' · faltan ' . $localidad['faltantes'] : '');
                    }, $aviso['localidades']),
                ];
            }, $plan['destinatarios']),
            'totales' => $plan['totales']] + $resultado,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        exit(0);
    }

    $vistasPrevias = array_map(static function (array $aviso): array {
        unset($aviso['chat_id']);
        return $aviso;
    }, array_slice($plan['destinatarios'], 0, 10));
    echo json_encode(['entorno' => 'Demo', 'modulo' => 'Recibos de Nómina',
        'modo' => 'solo_lectura_sin_envios', 'horarios' => [
            'usuario_354' => ['lunes 09:00 y 14:00 (semanal)', 'días 12 y 28, 09:00 y 14:00 (quincenal)'],
            'usuarios_del_modulo' => ['jueves a domingo 10:30 y 14:30 (semanal)', 'días 1–4 y 15–18, 10:30 y 14:30 (quincenal)'],
        ], 'totales' => $plan['totales'], 'vistas_previas' => $vistasPrevias],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'No se pudo completar el diagnóstico: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
