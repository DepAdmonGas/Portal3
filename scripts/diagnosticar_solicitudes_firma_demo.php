<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Database;
use App\Core\Session;
use App\Models\Operativo\TokenTelegram;
use App\Models\Usuario;
use App\Services\SolicitudesFirmaDoService;
use App\Services\TelegramService;
use Illuminate\Database\Capsule\Manager as DB;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Disponible únicamente por consola.');
}

function textoTipoSolicitudFirma(string $tipo): string
{
    return match ($tipo) {
        'Cheque' => 'Solicitudes de cheques',
        'Pinturas' => 'Pedidos de Pinturas',
        'Papeleria' => 'Pedidos de Papelería',
        'Limpieza' => 'Pedidos de Artículos de Limpieza',
        'Aditivo' => 'Solicitudes de Aditivo',
        'Formatos' => 'Formatos',
        'OrdenMantenimiento' => 'Órdenes de Mantenimiento',
        'SolicitudCalcomanias' => 'Solicitudes de Calcomanías',
        default => 'Otras solicitudes',
    };
}

/** Usa el mismo proveedor del offcanvas global, con la sesión del usuario evaluado. */
function planSolicitudesFirmaDemo(DateTimeImmutable $ahora, ?int $chatPrueba): array
{
    $catalogo = DB::table('tb_estaciones')->pluck('nombre', 'id')->all();
    $totales = [
        'usuarios_con_opcion' => 0,
        'usuarios_sin_cuenta_activa' => 0,
        'usuarios_con_pendientes' => 0,
        'solicitudes_pendientes' => 0,
        'telegram_posible' => 0,
        'sin_estacion_valida' => 0,
    ];
    $destinatarios = [];

    foreach (SolicitudesFirmaDoService::USUARIOS as $usuarioId) {
        $usuario = Usuario::query()->where('id', $usuarioId)->where('estatus', 0)->first();
        if ($usuario === null) {
            $totales['usuarios_sin_cuenta_activa']++;
            continue;
        }

        // El offcanvas resuelve alcance de módulo y multiestación desde la
        // sesión. Se establece la cuenta evaluada para consultar exactamente
        // el mismo proveedor que ve cada usuario en Portal3.
        Session::set('usuario', $usuario->toArray());
        Session::set('module_context', []);
        Auth::forget();

        $items = SolicitudesFirmaDoService::pendientes($usuarioId);
        $totales['usuarios_con_opcion']++;
        if ($items === []) continue;

        $estacionId = (int) ($usuario->id_gas ?? 0);
        // Gestoría se identifica como estación 8 en el flujo de Cheques.
        if ($estacionId <= 0 && $usuarioId === 30) $estacionId = 8;
        if ($estacionId <= 0 || !isset($catalogo[$estacionId])) {
            $totales['sin_estacion_valida']++;
            continue;
        }

        $conteos = [];
        foreach ($items as $item) {
            $tipo = (string) ($item['tipo'] ?? '');
            $conteos[$tipo] = ($conteos[$tipo] ?? 0) + 1;
        }
        $lineas = [];
        foreach ($conteos as $tipo => $cantidad) {
            $lineas[] = '• ' . textoTipoSolicitudFirma((string) $tipo) . ': ' . (int) $cantidad;
        }

        $mensaje = '✍️ Recordatorio · Solicitudes pendientes de firma' . "\n"
            . '📋 Tienes ' . count($items) . ' solicitud(es) pendiente(s) por firmar:' . "\n"
            . implode("\n", $lineas) . "\n\n"
            . 'No olvides revisar y realizar las firmas pendientes en Portal3.' . "\n\n"
            . '📲 Abre Portal3 y selecciona “Solicitudes pendientes (Firma)” para consultar el detalle.';

        $binding = TokenTelegram::verifiedBindingForUser($usuarioId);
        $telegramValido = $binding !== null && $binding->isVerified() && (int) $binding->chat_id > 0
            && ($chatPrueba === null || (int) $binding->chat_id === $chatPrueba);
        if ($telegramValido) $totales['telegram_posible']++;

        $tiposClave = implode(',', array_map(
            static fn (string $tipo, int $cantidad): string => $tipo . ':' . $cantidad,
            array_keys($conteos),
            array_values($conteos)
        ));
        $destinatarios[] = [
            'usuario_id' => $usuarioId,
            'estacion_id' => $estacionId,
            'estacion' => (string) $catalogo[$estacionId],
            'total' => count($items),
            'conteos' => $conteos,
            'tipos_clave' => $tiposClave,
            'titulo' => 'Tienes ' . count($items) . ' solicitud(es) pendiente(s) de firma',
            'mensaje' => $mensaje,
            'chat_id' => $telegramValido ? (int) $binding->chat_id : null,
        ];
        $totales['usuarios_con_pendientes']++;
        $totales['solicitudes_pendientes'] += count($items);
    }

    Auth::forget();
    return ['totales' => $totales, 'destinatarios' => $destinatarios];
}

function confirmarBotSolicitudesFirmaDemo(): TelegramService
{
    if (getenv('TELEGRAM_BOT_PROFILE') !== 'DEMO' || !function_exists('curl_init')) {
        throw new RuntimeException('El envío requiere el perfil Telegram DEMO y PHP cURL.');
    }
    $token = preg_replace('/^bot(?=\d+:)/i', '', trim(telegramBotToken()));
    if (!preg_match('/^\d+:[A-Za-z0-9_-]+$/D', $token)) {
        throw new RuntimeException('Falta la credencial del bot de Demo.');
    }
    $curl = curl_init("https://api.telegram.org/bot{$token}/getMe");
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    $respuesta = json_decode(curl_exec($curl) ?: '{}', true);
    $http = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    if ($http !== 200 || ($respuesta['ok'] ?? false) !== true
        || ($respuesta['result']['username'] ?? '') !== 'demo_portaladmongas_bot') {
        throw new RuntimeException('Telegram no confirmó la identidad del bot de Demo.');
    }
    return new TelegramService($token);
}

function entregarSolicitudesFirmaDemo(array $destinatarios, DateTimeImmutable $ahora, ?int $chatPrueba = null, bool $pruebaReal = false, bool $pruebaUsuarios = false): array
{
    $directorio = (string) getenv('STATE_DIRECTORY');
    if ($directorio !== '/var/lib/portal3-avisos-solicitudes-firma-demo'
        || !is_dir($directorio) || !is_writable($directorio)) {
        throw new RuntimeException('Falta el directorio privado de estado del servicio Demo.');
    }
    $archivo = $directorio . '/telegram-' . $ahora->format('Y-m-d') . '.log';
    $stream = fopen($archivo, 'c+');
    if (!$stream || !flock($stream, LOCK_EX)) {
        throw new RuntimeException('No se pudo reservar el estado anti duplicados de Telegram.');
    }
    @chmod($archivo, 0600);
    $reservados = [];
    while (($linea = fgets($stream)) !== false) {
        $key = trim($linea);
        if (preg_match('/^[1-9]\d*:(?:0900|1200|prueba|prueba-chat|prueba-usuarios|prueba-chat-\d{12})$/D', $key) !== 1) {
            throw new RuntimeException('El estado Telegram requiere revisión.');
        }
        $reservados[$key] = true;
    }

    $pruebaReal = getenv('PORTAL3_SOLICITUDES_FIRMA_PRUEBA_REAL') === '1';
    $turnoCampana = $pruebaReal
        ? 'prueba-chat-' . $ahora->format('YmdHi')
        : ($pruebaUsuarios ? 'prueba' : $ahora->format('Hi'));
    $turnoTelegram = $pruebaReal
        ? 'prueba-chat-' . $ahora->format('YmdHi')
        : ($pruebaUsuarios ? 'prueba-usuarios' : $ahora->format('Hi'));
    $telegramPruebaDirecto = 0;
    if ($pruebaReal) {
        if ($chatPrueba === null || $chatPrueba <= 0 || $destinatarios === []) {
            throw new RuntimeException('La prueba Telegram requiere un chat de Demo y al menos un usuario con pendientes.');
        }
        // In Demo, send one copy per eligible account to the shared test chat.
        // This keeps the account-level behavior visible while avoiding any
        // dependence on the users' real Telegram bindings. Scheduled runs do
        // not use this override and keep verified user bindings only.
        foreach ($destinatarios as &$destinatarioPrueba) $destinatarioPrueba['chat_id'] = null;
        unset($destinatarioPrueba);
        foreach ($destinatarios as &$destinatarioPrueba) $destinatarioPrueba['chat_id'] = $chatPrueba;
        unset($destinatarioPrueba);
        $telegramPruebaDirecto = count($destinatarios);
    }
    $filas = [];
    $telegramEnviados = 0;
    $telegramOmitidos = 0;
    $telegramFallidos = 0;
    $telegram = null;
    foreach ($destinatarios as $aviso) {
        $usuarioId = (int) $aviso['usuario_id'];
        $filas[] = [
            'usuario_id' => $usuarioId,
            'estacion_id' => (int) $aviso['estacion_id'],
            'fuente' => 'solicitudes_firma',
            'evento_clave' => $ahora->format('Y-m-d') . '|' . $turnoCampana . '|' . $usuarioId . '|' . substr(sha1((string) $aviso['tipos_clave']), 0, 16),
            'titulo' => (string) $aviso['titulo'],
            'mensaje' => (string) $aviso['mensaje'],
            'creado_en' => $ahora->format('Y-m-d H:i:s'),
        ];

        $key = $usuarioId . ':' . $turnoTelegram;
        if ($aviso['chat_id'] === null || isset($reservados[$key])) {
            $telegramOmitidos++;
            continue;
        }
        fseek($stream, 0, SEEK_END);
        if (fwrite($stream, $key . "\n") !== strlen($key) + 1 || !fflush($stream) || !fsync($stream)) {
            throw new RuntimeException('No se pudo guardar la reserva anti duplicados.');
        }
        $reservados[$key] = true;
        try {
            $telegram ??= confirmarBotSolicitudesFirmaDemo();
            if ($telegram->sendMessage((int) $aviso['chat_id'], htmlspecialchars((string) $aviso['mensaje'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))) {
                $telegramEnviados++;
            } else {
                $telegramFallidos++;
            }
            usleep(1100000);
        } catch (Throwable $e) {
            $telegramFallidos++;
            error_log('Telegram Solicitudes Firma Demo: ' . $e->getMessage());
        }
    }

    $campana = DB::connection()->transaction(static function () use ($filas): int {
        return $filas === [] ? 0 : DB::table('portal3_notificaciones')->insertOrIgnore($filas);
    });
    flock($stream, LOCK_UN);
    fclose($stream);
    return [
        'avisos_nuevos_en_portal3' => $campana,
        'telegram_enviados' => $telegramEnviados,
        'telegram_prueba_directo_al_chat_demo' => $telegramPruebaDirecto,
        'telegram_omitidos_sin_vinculo_o_ya_enviados' => $telegramOmitidos,
        'telegram_fallidos_o_inciertos' => $telegramFallidos,
    ];
}

$root = is_file(__DIR__ . '/vendor/autoload.php') ? __DIR__ : dirname(__DIR__);
require $root . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable($root)->safeLoad();

try {
    if (($_ENV['DB_DATABASE'] ?? '') !== 'bd_admongas_v2_preprod') {
        throw new RuntimeException('La configuración no corresponde a Demo.');
    }
    Database::initialize();
    if ((DB::connection()->selectOne('SELECT DATABASE() AS nombre')->nombre ?? '') !== 'bd_admongas_v2_preprod') {
        throw new RuntimeException('La conexión no corresponde a Demo.');
    }
    // The portal services resolve per-user context from Session, which does
    // not exist in a fresh CLI process. Seed an empty session store before
    // selecting each authorized user's identity below.
    if (!isset($_SESSION) || !is_array($_SESSION)) $_SESSION = [];

    $chatRaw = getenv('PORTAL3_SOLICITUDES_FIRMA_CHAT_PRUEBA');
    $chatPrueba = null;
    if ($chatRaw !== false) {
        $chatPrueba = filter_var($chatRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($chatPrueba === false || getenv('TELEGRAM_BOT_PROFILE') !== 'DEMO') {
            throw new RuntimeException('El chat de prueba requiere ID positivo y bot DEMO.');
        }
    }
    $programado = getenv('PORTAL3_SOLICITUDES_FIRMA_PROGRAMADO') === '1';
    $pruebaReal = getenv('PORTAL3_SOLICITUDES_FIRMA_PRUEBA_REAL') === '1';
    $pruebaUsuarios = getenv('PORTAL3_SOLICITUDES_FIRMA_PRUEBA_USUARIOS') === '1';
    if (($programado ? 1 : 0) + ($pruebaReal ? 1 : 0) + ($pruebaUsuarios ? 1 : 0) > 1) {
        throw new RuntimeException('No combines ejecución programada y modos de prueba.');
    }
    if ($pruebaReal && $chatPrueba === null) throw new RuntimeException('La prueba requiere el chat compartido de Demo.');
    if ($pruebaUsuarios && $chatPrueba !== null) throw new RuntimeException('La prueba por usuario usa vínculos verificados y no acepta un chat compartido.');

    $ahora = new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City'));
    $plan = planSolicitudesFirmaDemo($ahora, $chatPrueba);
    if ($programado && (int) $ahora->format('N') !== 3) {
        echo json_encode(['entorno' => 'Demo', 'modulo' => 'Solicitudes pendientes (Firma)', 'modo' => 'programado_fuera_de_dia'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
        exit(0);
    }
    if ($programado || $pruebaReal || $pruebaUsuarios) {
        if (($pruebaReal || $pruebaUsuarios) && $plan['destinatarios'] === []) {
            throw new RuntimeException('No hay usuarios elegibles con pendientes. No se envió nada.');
        }
        $resultado = entregarSolicitudesFirmaDemo($plan['destinatarios'], $ahora, $chatPrueba, $pruebaReal, $pruebaUsuarios);
        echo json_encode([
            'entorno' => 'Demo',
            'modulo' => 'Solicitudes pendientes (Firma)',
            'modo' => $pruebaReal ? 'prueba_manual_chat_demo' : ($pruebaUsuarios ? 'prueba_manual_destinatarios_reales' : 'programado'),
            'usuarios_con_pendientes' => $plan['totales']['usuarios_con_pendientes'],
        ] + $resultado, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        exit(0);
    }

    echo json_encode([
        'entorno' => 'Demo',
        'modulo' => 'Solicitudes pendientes (Firma)',
        'modo' => 'solo_lectura_sin_envios',
        'usuarios_configurados' => SolicitudesFirmaDoService::USUARIOS,
        'dias_programados' => ['miércoles'],
        'horarios_programados' => ['09:00', '12:00'],
        'totales' => $plan['totales'],
        'vistas_previas' => array_slice($plan['destinatarios'], 0, 4),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'No se pudo completar el diagnóstico: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
