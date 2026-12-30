<?php

declare(strict_types=1);

use App\Core\Database;
use App\Models\Operativo\TokenTelegram;
use App\Services\CalendarioAvisoMensajeService;
use App\Services\CalendarioAvisosPendientesService;
use App\Services\TelegramService;
use Illuminate\Database\Capsule\Manager as DB;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Disponible únicamente por consola.\n");
}

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable($root)->safeLoad();

function confirmarBotDemoCalendario(): TelegramService
{
    if (getenv('TELEGRAM_BOT_PROFILE') !== 'DEMO' || !function_exists('curl_init')) {
        throw new RuntimeException('La prueba requiere TELEGRAM_BOT_PROFILE=DEMO y PHP cURL.');
    }
    $token = preg_replace('/^bot(?=\d+:)/i', '', trim(telegramBotToken()));
    if (!is_string($token) || !preg_match('/^\d+:[A-Za-z0-9_-]+$/D', $token)) {
        throw new RuntimeException('No se pudo confirmar el bot de Demo.');
    }
    $curl = curl_init("https://api.telegram.org/bot{$token}/getMe");
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    $body = curl_exec($curl);
    $http = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    $respuesta = json_decode(is_string($body) ? $body : '{}', true);
    if ($http !== 200 || ($respuesta['ok'] ?? false) !== true
        || ($respuesta['result']['username'] ?? '') !== 'demo_portaladmongas_bot') {
        throw new RuntimeException('Telegram no confirmó el bot de Demo; no se enviaron mensajes.');
    }
    return new TelegramService($token);
}

try {
    if (($_ENV['DB_DATABASE'] ?? '') !== 'bd_admongas_v2_preprod') {
        throw new RuntimeException('La prueba solo se permite con la base de Demo.');
    }
    Database::initialize();
    $baseActiva = DB::connection()->selectOne('SELECT DATABASE() AS nombre');
    if (($baseActiva->nombre ?? '') !== 'bd_admongas_v2_preprod') {
        throw new RuntimeException('La conexión activa no corresponde a Demo.');
    }
    $chatRaw = getenv('PORTAL3_AVISOS_PRUEBA_CHAT');
    $chatDemo = $chatRaw === false ? false : filter_var($chatRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($chatDemo === false) {
        throw new RuntimeException('Configura PORTAL3_AVISOS_PRUEBA_CHAT con el chat general de Demo.');
    }

    $usuarios = TokenTelegram::verified()->where('chat_id', (int) $chatDemo)->distinct()->pluck('id_usuario');
    $permitidos = [];
    foreach ($usuarios as $id) {
        $vinculoActual = TokenTelegram::forUser((int) $id)->orderByDesc('id')->first();
        if ($vinculoActual !== null && $vinculoActual->isVerified() && (int) $vinculoActual->chat_id === (int) $chatDemo) {
            $permitidos[] = (int) $id;
        }
    }
    $permitidos = array_values(array_unique($permitidos));
    if ($permitidos === []) {
        throw new RuntimeException('No hay cuentas con el vínculo de Telegram Demo verificado para ese chat.');
    }

    $telegram = confirmarBotDemoCalendario();
    $ahora = new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City'));
    $plan = (new CalendarioAvisosPendientesService())->planificar($ahora, $permitidos);
    if ($plan['destinatarios'] === []) {
        echo json_encode(['entorno' => 'Demo', 'modo' => 'prueba_manual_sin_envios',
            'motivo' => 'No hay pendientes vencidos para las cuentas elegibles.', 'destinatarios' => 0],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
        exit(0);
    }

    $nuevasCampanas = 0;
    $telegramEnviados = 0;
    $telegramFallidos = 0;
    $duplicados = 0;
    $usuariosPorModulo = [];
    foreach ($plan['destinatarios'] as $destinatario) {
        $modulo = mb_strtolower((string) $destinatario['modulo']);
        $fuente = $modulo === 'sgm' ? 'prueba_calendario_sgm' : 'prueba_calendario';
        $aviso = CalendarioAvisoMensajeService::construir($destinatario);
        $mensaje = "🧪 PRUEBA MANUAL · Demo\n\n" . $aviso['mensaje'];
        $usuarioId = (int) $destinatario['id'];
        $insertado = DB::table('portal3_notificaciones')->insertOrIgnore([
            'usuario_id' => $usuarioId,
            'estacion_id' => (int) $destinatario['id_estacion'],
            'fuente' => $fuente,
            'evento_clave' => $ahora->format('Y-m-d') . '|prueba|' . $ahora->format('His') . '|' . $modulo . '|' . $usuarioId,
            'titulo' => 'PRUEBA · ' . $aviso['titulo'],
            'mensaje' => $mensaje,
            'creado_en' => $ahora->format('Y-m-d H:i:s'),
        ]);
        if ((int) $insertado === 0) {
            $duplicados++;
            continue;
        }
        $nuevasCampanas++;
        $usuariosPorModulo[$modulo][] = $usuarioId;
        try {
            if ($telegram->sendMessage((int) $chatDemo, htmlspecialchars($mensaje, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))) {
                $telegramEnviados++;
            } else {
                $telegramFallidos++;
            }
        } catch (Throwable) {
            $telegramFallidos++;
        }
        usleep(1100000);
    }

    echo json_encode(['entorno' => 'Demo', 'modo' => 'prueba_manual_telegram_y_campana',
        'fecha' => $ahora->format('Y-m-d H:i:s'), 'modulos' => ['SASISOPA', 'SGM'],
        'cuentas_elegibles' => $permitidos, 'campanas_nuevas' => $nuevasCampanas,
        'telegram_enviados' => $telegramEnviados, 'telegram_fallidos_o_inciertos' => $telegramFallidos,
        'duplicados_omitidos' => $duplicados, 'usuarios_por_modulo' => $usuariosPorModulo],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'No se completó la prueba; revisa el resultado antes de repetirla: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
