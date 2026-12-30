<?php

declare(strict_types=1);

use App\Core\Database;
use App\Models\Operativo\TokenTelegram;
use App\Services\BitacoraAvisosPlanService;
use App\Services\CalendarioAvisoMensajeService;
use App\Services\CalendarioAvisosPendientesService;
use App\Services\TelegramService;
use Illuminate\Database\Capsule\Manager as DB;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Disponible únicamente por consola.\n");
}

function usuariosPruebaTelegramDemo(int $chatId): array
{
    $ids = TokenTelegram::verified()->where('chat_id', $chatId)->distinct()->pluck('id_usuario');
    $validos = [];
    foreach ($ids as $id) {
        $binding = TokenTelegram::forUser((int) $id)->orderByDesc('id')->first();
        if ($binding !== null && $binding->isVerified() && (int) $binding->chat_id === $chatId) {
            $validos[] = (int) $id;
        }
    }
    return array_values(array_unique($validos));
}

function confirmarBotAvisosDemo(): TelegramService
{
    if (getenv('TELEGRAM_BOT_PROFILE') !== 'DEMO' || !function_exists('curl_init')) {
        throw new RuntimeException('La prueba requiere Telegram_BOT_PROFILE=DEMO y PHP cURL.');
    }
    $token = preg_replace('/^bot(?=\d+:)/i', '', trim(telegramBotToken()));
    if (!preg_match('/^\d+:[A-Za-z0-9_-]+$/D', $token)) throw new RuntimeException('No se pudo confirmar el token DEMO.');
    $curl = curl_init("https://api.telegram.org/bot{$token}/getMe");
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    $body = curl_exec($curl);
    $http = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    $respuesta = json_decode($body ?: '{}', true);
    if ($http !== 200 || ($respuesta['ok'] ?? false) !== true || ($respuesta['result']['username'] ?? '') !== 'demo_portaladmongas_bot') {
        throw new RuntimeException('Telegram no confirmó que el bot sea el de Demo.');
    }
    return new TelegramService($token);
}

function enviarYRegistrarPruebaAvisos(string $fuente, string $titulo, array $destinatarios, DateTimeImmutable $ahora, TelegramService $telegram, int $chatDemo): array
{
    $enviados = 0;
    $campanas = 0;
    $fallidos = 0;
    $usuarios = [];
    foreach ($destinatarios as $destinatario) {
        $id = (int) $destinatario['id'];
        $estacionId = (int) $destinatario['id_estacion'];
        $fecha = $ahora->format('Y-m-d');
        if ($fuente === 'prueba_bitacora') {
            $mensaje = "🧪 Prueba manual · Demo\n\n🔔 Verificaciones pendientes de Bitácora\n\n"
                . '📅 Fecha: ' . $ahora->format('d/m/Y') . "\n🕒 Turno: Prueba manual\n\n"
                . "Te informamos que hay verificaciones pendientes en tu estación.\n\n"
                . '⛽ Estación: ' . $destinatario['estacion'] . "\n"
                . '📋 Verificaciones pendientes: ' . (int) $destinatario['pendientes'] . "\n\n"
                . '📲 Ingresa a Bitácora en Portal3 para darles seguimiento.';
        } else {
            $aviso = CalendarioAvisoMensajeService::construir($destinatario);
            $mensaje = "🧪 Prueba manual · Demo\n\n" . $aviso['mensaje'];
        }
        $modulo = mb_strtolower((string) ($destinatario['modulo'] ?? 'sasisopa'));
        $fuenteFila = $fuente === 'prueba_calendario' && $modulo === 'sgm' ? 'prueba_calendario_sgm' : $fuente;
        $tituloFila = $fuente === 'prueba_calendario' ? 'PRUEBA · ' . ($aviso['titulo'] ?? $titulo) : 'PRUEBA · ' . $titulo;
        $fila = ['usuario_id' => $id, 'estacion_id' => $estacionId, 'fuente' => $fuenteFila,
            'evento_clave' => $fecha . '|prueba|' . $ahora->format('Hi') . '|' . $modulo . '|' . $id,
            'titulo' => $tituloFila, 'mensaje' => $mensaje, 'creado_en' => $ahora->format('Y-m-d H:i:s')];
        $insertado = DB::table('portal3_notificaciones')->insertOrIgnore($fila);
        if ((int) $insertado === 0) continue;
        $campanas++;
        $usuarios[] = $id;
        try {
            if ($telegram->sendMessage($chatDemo, htmlspecialchars($mensaje, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))) $enviados++;
            else $fallidos++;
        } catch (Throwable $error) {
            $fallidos++;
            error_log('Prueba Telegram avisos ' . $fuente . ': ' . $error::class);
        }
        usleep(1100000);
    }
    return ['campanas_nuevas' => $campanas, 'telegram_enviados' => $enviados,
        'telegram_fallidos_o_inciertos' => $fallidos, 'usuarios_objetivo' => $usuarios];
}

$root = is_file(__DIR__ . '/vendor/autoload.php') ? __DIR__ : dirname(__DIR__);
require $root . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable($root)->safeLoad();

try {
    if (($_ENV['DB_DATABASE'] ?? '') !== 'bd_admongas_v2_preprod') throw new RuntimeException('La base configurada no es Demo.');
    Database::initialize();
    if ((DB::connection()->selectOne('SELECT DATABASE() AS nombre')->nombre ?? '') !== 'bd_admongas_v2_preprod') {
        throw new RuntimeException('La conexión activa no es Demo.');
    }
    $chatRaw = getenv('PORTAL3_AVISOS_PRUEBA_CHAT');
    $chatDemo = $chatRaw === false ? false : filter_var($chatRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($chatDemo === false) throw new RuntimeException('Indica el chat general de Demo con PORTAL3_AVISOS_PRUEBA_CHAT.');
    $ahora = new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City'));
    $usuarios = usuariosPruebaTelegramDemo((int) $chatDemo);
    if ($usuarios === []) throw new RuntimeException('No hay cuentas con Telegram verificado y vinculado al chat general. No se envió nada.');
    $telegram = confirmarBotAvisosDemo();

    $planBitacora = (new BitacoraAvisosPlanService())->planificar($usuarios, (int) $chatDemo);
    $planCalendario = (new CalendarioAvisosPendientesService())->planificar($ahora, $usuarios);
    foreach ($planCalendario['destinatarios'] as &$destinatarioCalendario) $destinatarioCalendario['chat_id'] = (int) $chatDemo;
    unset($destinatarioCalendario);

    $bitacora = enviarYRegistrarPruebaAvisos('prueba_bitacora', 'Verificaciones pendientes de Bitácora', $planBitacora, $ahora, $telegram, (int) $chatDemo);
    $calendario = enviarYRegistrarPruebaAvisos('prueba_calendario', 'Pendientes del calendario', $planCalendario['destinatarios'], $ahora, $telegram, (int) $chatDemo);
    echo json_encode(['entorno' => 'Demo', 'modo' => 'prueba_manual_telegram_y_campana', 'chat_demo_confirmado' => true,
        'periodo' => $ahora->format('Y-m-d H:i'), 'bitacora' => $bitacora,
        'calendario' => $calendario], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'No se completó la prueba. No repitas el envío sin revisar la salida: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
