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

function textoTipoSolicitudFirmaProd(string $tipo): string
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

/** Consulta las mismas solicitudes que muestra el offcanvas a cada firmante autorizado. */
function planSolicitudesFirmaProd(): array
{
    $catalogo = DB::table('tb_estaciones')->pluck('nombre', 'id')->all();
    $totales = ['usuarios_con_opcion' => 0, 'usuarios_sin_cuenta_activa' => 0, 'usuarios_con_pendientes' => 0,
        'solicitudes_pendientes' => 0, 'telegram_posible' => 0, 'sin_estacion_valida' => 0];
    $destinatarios = [];
    foreach (SolicitudesFirmaDoService::USUARIOS as $usuarioId) {
        $usuario = Usuario::query()->where('id', $usuarioId)->where('estatus', 0)->first();
        if ($usuario === null) { $totales['usuarios_sin_cuenta_activa']++; continue; }
        Session::set('usuario', $usuario->toArray());
        Session::set('module_context', []);
        Auth::forget();
        $items = SolicitudesFirmaDoService::pendientes($usuarioId);
        $totales['usuarios_con_opcion']++;
        if ($items === []) continue;
        $estacionId = (int) ($usuario->id_gas ?? 0);
        if ($estacionId <= 0 && $usuarioId === 30) $estacionId = 8;
        if ($estacionId <= 0 || !isset($catalogo[$estacionId])) { $totales['sin_estacion_valida']++; continue; }
        $conteos = [];
        foreach ($items as $item) {
            $tipo = (string) ($item['tipo'] ?? '');
            $conteos[$tipo] = ($conteos[$tipo] ?? 0) + 1;
        }
        $lineas = [];
        foreach ($conteos as $tipo => $cantidad) $lineas[] = '• ' . textoTipoSolicitudFirmaProd((string) $tipo) . ': ' . (int) $cantidad;
        $mensaje = '✍️ Recordatorio · Solicitudes pendientes de firma' . "\n"
            . '📋 Tienes ' . count($items) . ' solicitud(es) pendiente(s) por firmar:' . "\n"
            . implode("\n", $lineas) . "\n\n"
            . 'No olvides revisar y realizar las firmas pendientes en Portal3.' . "\n\n"
            . '📲 Abre Portal3 y selecciona “Solicitudes pendientes (Firma)” para consultar el detalle.';
        $binding = TokenTelegram::verifiedBindingForUser($usuarioId);
        $telegramValido = $binding !== null && $binding->isVerified() && (int) $binding->chat_id > 0;
        if ($telegramValido) $totales['telegram_posible']++;
        $tiposClave = implode(',', array_map(static fn (string $tipo, int $cantidad): string => $tipo . ':' . $cantidad,
            array_keys($conteos), array_values($conteos)));
        $destinatarios[] = ['usuario_id' => $usuarioId, 'estacion_id' => $estacionId, 'total' => count($items),
            'conteos' => $conteos, 'tipos_clave' => $tiposClave,
            'titulo' => 'Tienes ' . count($items) . ' solicitud(es) pendiente(s) de firma', 'mensaje' => $mensaje,
            'chat_id' => $telegramValido ? (int) $binding->chat_id : null];
        $totales['usuarios_con_pendientes']++;
        $totales['solicitudes_pendientes'] += count($items);
    }
    Auth::forget();
    return ['totales' => $totales, 'destinatarios' => $destinatarios];
}

function entregarSolicitudesFirmaProd(array $destinatarios, DateTimeImmutable $ahora, string $turno): array
{
    $directorio = (string) getenv('STATE_DIRECTORY');
    if ($directorio !== '/var/lib/portal3-avisos-solicitudes-firma-prod' || !is_dir($directorio) || !is_writable($directorio)) {
        throw new RuntimeException('Falta el directorio privado de estado del servicio.');
    }
    $stream = fopen($directorio . '/telegram-' . $ahora->format('Y-m-d') . '.log', 'c+');
    if (!$stream || !flock($stream, LOCK_EX)) throw new RuntimeException('No se pudo reservar el estado anti duplicados de Telegram.');
    @chmod(stream_get_meta_data($stream)['uri'], 0600);
    $reservados = [];
    rewind($stream);
    while (($linea = fgets($stream)) !== false) {
        $key = trim($linea);
        if (preg_match('/^[1-9]\d*:(?:0900|1200)$/D', $key) !== 1) throw new RuntimeException('El estado Telegram requiere revisión.');
        $reservados[$key] = true;
    }
    $token = preg_replace('/^bot(?=\d+:)/i', '', trim(telegramBotToken()));
    if (!is_string($token) || !preg_match('/^\d+:[A-Za-z0-9_-]+$/D', $token) || !function_exists('curl_init')) {
        throw new RuntimeException('No está disponible el perfil Telegram DEV o PHP cURL.');
    }
    $telegram = new TelegramService($token);
    $filas = [];
    foreach ($destinatarios as $aviso) {
        $id = (int) $aviso['usuario_id'];
        $filas[] = ['usuario_id' => $id, 'estacion_id' => (int) $aviso['estacion_id'], 'fuente' => 'solicitudes_firma',
            'evento_clave' => $ahora->format('Y-m-d') . '|' . $turno . '|' . $id . '|' . substr(sha1((string) $aviso['tipos_clave']), 0, 16),
            'titulo' => (string) $aviso['titulo'], 'mensaje' => (string) $aviso['mensaje'], 'creado_en' => $ahora->format('Y-m-d H:i:s')];
    }
    $campana = DB::connection()->transaction(static function () use ($filas): int {
        $total = 0;
        foreach (array_chunk($filas, 100) as $lote) $total += DB::table('portal3_notificaciones')->insertOrIgnore($lote);
        return $total;
    });
    $enviados = $omitidos = $fallidos = 0;
    foreach ($destinatarios as $aviso) {
        $id = (int) $aviso['usuario_id'];
        $key = $id . ':' . $turno;
        if ($aviso['chat_id'] === null || isset($reservados[$key])) { $omitidos++; continue; }
        fseek($stream, 0, SEEK_END);
        if (fwrite($stream, $key . "\n") !== strlen($key) + 1 || !fflush($stream) || !fsync($stream)) {
            throw new RuntimeException('No se pudo guardar la reserva anti duplicados.');
        }
        $reservados[$key] = true;
        try {
            if ($telegram->sendMessage((int) $aviso['chat_id'], htmlspecialchars((string) $aviso['mensaje'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))) $enviados++;
            else $fallidos++;
            usleep(1100000);
        } catch (Throwable $error) {
            $fallidos++;
            error_log('Telegram Solicitudes Firma Portal3: ' . $error->getMessage());
        }
    }
    flock($stream, LOCK_UN);
    fclose($stream);
    return ['avisos_nuevos_en_portal3' => $campana, 'telegram_enviados' => $enviados,
        'telegram_omitidos_sin_vinculo_o_ya_enviados' => $omitidos, 'telegram_fallidos_o_inciertos' => $fallidos];
}

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable($root)->safeLoad();

try {
    $opciones = getopt('', ['dry-run']);
    $dryRun = array_key_exists('dry-run', $opciones);
    if (!in_array(strtolower(trim((string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: ''))), ['prod', 'production'], true)
        || (string) ($_ENV['DB_DATABASE'] ?? '') !== 'admongas_portal'
        || getenv('TELEGRAM_BOT_PROFILE') !== 'DEV'
        || (!$dryRun && getenv('PORTAL3_SOLICITUDES_FIRMA_PROGRAMADO') !== '1')) {
        throw new RuntimeException('El servicio requiere Portal3 producción y perfil Telegram DEV.');
    }
    Database::initialize();
    if ((string) (DB::connection()->selectOne('SELECT DATABASE() AS nombre')->nombre ?? '') !== 'admongas_portal') {
        throw new RuntimeException('La conexión activa no corresponde a la base Portal3 de producción.');
    }
    if (!isset($_SESSION) || !is_array($_SESSION)) $_SESSION = [];
    $ahora = new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City'));
    $plan = planSolicitudesFirmaProd();
    if ($dryRun) {
        echo json_encode(['entorno' => 'Producción', 'modulo' => 'Solicitudes pendientes (Firma)', 'modo' => 'diagnostico_solo_lectura',
            'dias_programados' => ['miércoles'], 'horarios_programados' => ['09:00', '12:00'], 'totales' => $plan['totales'],
            'avisos_escritos' => 0, 'telegram_enviados' => 0], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    if ((int) $ahora->format('N') !== 3 || !in_array($ahora->format('H:i'), ['09:00', '12:00'], true)) {
        echo json_encode(['entorno' => 'Producción', 'modulo' => 'Solicitudes pendientes (Firma)', 'modo' => 'fuera_de_horario'], JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    $turno = $ahora->format('H') === '09' ? '0900' : '1200';
    $resultado = entregarSolicitudesFirmaProd($plan['destinatarios'], $ahora, $turno);
    echo json_encode(['entorno' => 'Producción', 'modulo' => 'Solicitudes pendientes (Firma)', 'modo' => 'programado',
        'fecha' => $ahora->format('Y-m-d'), 'turno' => $turno, 'usuarios_previstos' => count($plan['destinatarios']), 'totales' => $plan['totales']] + $resultado,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
    exit($resultado['telegram_fallidos_o_inciertos'] > 0 ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, 'No se completó el aviso de Solicitudes pendientes de firma: ' . $error::class . PHP_EOL);
    exit(1);
}
