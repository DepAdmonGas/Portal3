<?php

declare(strict_types=1);

use App\Core\Database;
use App\Models\Operativo\TokenTelegram;
use App\Models\Sasisopa\ReporteCreMes;
use App\Models\Sasisopa\ReporteCreProducto;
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

function planReporteCreProd(DateTimeImmutable $ahora): array
{
    $config = ModuleStationService::getConfig('sasisopa');
    if ($config === null || ($config['tipo_departamento'] ?? '') === 'localidades') {
        throw new RuntimeException('No se pudo confirmar el catálogo de estaciones SASISOPA en Portal3.');
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', $config['estaciones_soportadas'] ?? []), static fn (int $id): bool => $id > 0)));
    if ($ids === []) throw new RuntimeException('La configuración SASISOPA no contiene estaciones soportadas.');
    $estaciones = DB::table('tb_estaciones')->whereIn('id', $ids)
        ->get(['id', 'nombre', 'producto_uno', 'producto_dos', 'producto_tres'])->keyBy('id')->all();
    $usuarios = Usuario::query()->where('estatus', 0)->select(['id', 'id_puesto', 'id_gas']);
    $resultado = ['destinatarios' => [], 'multiestacion_excluidos' => 0, 'registrados_hoy' => 0,
        'sin_estacion_sasisopa' => 0, 'telegram_posible' => 0];
    $reporteMes = ReporteCreMes::query()->where('year', (int) $ahora->format('Y'))->where('mes', (int) $ahora->format('n'));

    foreach ($usuarios->lazyById(200) as $usuario) {
        $usuarioId = (int) $usuario->id;
        if (!ModuloService::puedeLeerModulo($usuarioId, 'sasisopa')) continue;
        if (MultiestacionService::getConfig($usuario) !== null) { $resultado['multiestacion_excluidos']++; continue; }
        $estacionId = (int) ($usuario->id_gas ?? 0);
        if ($estacionId <= 0 || !isset($estaciones[$estacionId])) { $resultado['sin_estacion_sasisopa']++; continue; }
        $estacion = $estaciones[$estacionId];
        $productosEsperados = array_values(array_filter(array_map(
            static fn (string $campo): string => trim((string) ($estacion->{$campo} ?? '')),
            ['producto_uno', 'producto_dos', 'producto_tres']
        )));
        if ($productosEsperados === []) { $resultado['sin_estacion_sasisopa']++; continue; }
        $mes = (clone $reporteMes)->where('id_estacion', $estacionId)->first();
        $guardados = $mes === null ? [] : ReporteCreProducto::query()->where('id_re_mes', (int) $mes->id)
            ->whereDate('fecha', $ahora->format('Y-m-d'))->pluck('producto')->map(static fn ($nombre): string => trim((string) $nombre))->all();
        $faltantes = array_values(array_diff($productosEsperados, $guardados));
        if ($faltantes === []) { $resultado['registrados_hoy']++; continue; }
        $binding = TokenTelegram::verifiedBindingForUser($usuarioId);
        $chatValido = $binding !== null && $binding->isVerified() && (int) $binding->chat_id > 0;
        if ($chatValido) $resultado['telegram_posible']++;
        $lista = count($faltantes) <= 1 ? (string) ($faltantes[0] ?? '') : implode(', ', array_slice($faltantes, 0, -1)) . ' y ' . (string) end($faltantes);
        $mensaje = "📊 Reporte Estadístico de la CRE\n"
            . '📅 Registro pendiente: ' . $ahora->format('d/m/Y') . "\n\n"
            . '⛽ Estación: ' . (string) $estacion->nombre . "\n"
            . '📝 Pendiente de capturar: ' . $lista . ".\n\n"
            . 'Recuerda completar el registro diario de operación de hoy en Portal3.'
            . "\n\n🔗 Abrir reporte diario: https://portal3.admongas.com.mx/sasisopa/reporte-diario/"
            . $ahora->format('n') . '/' . $ahora->format('Y');
        $resultado['destinatarios'][] = ['usuario_id' => $usuarioId, 'estacion_id' => $estacionId,
            'estacion' => (string) $estacion->nombre, 'titulo' => 'Recordatorio · Reporte Estadístico CRE pendiente',
            'mensaje' => $mensaje, 'chat_id' => $chatValido ? (int) $binding->chat_id : null];
    }
    return $resultado;
}

function registrarReporteCreProd(DateTimeImmutable $ahora, array $destinatarios, string $turno): int
{
    $evento = $ahora->format('Y-m-d') . '|' . $turno;
    $filas = array_map(static fn (array $aviso): array => [
        'usuario_id' => $aviso['usuario_id'], 'estacion_id' => $aviso['estacion_id'], 'fuente' => 'reporte_diario_cre',
        'evento_clave' => $evento . '|' . $aviso['usuario_id'], 'titulo' => $aviso['titulo'],
        'mensaje' => $aviso['mensaje'], 'creado_en' => $ahora->format('Y-m-d H:i:s'),
    ], $destinatarios);
    $insertadas = 0;
    foreach (array_chunk($filas, 100) as $lote) $insertadas += DB::table('portal3_notificaciones')->insertOrIgnore($lote);
    return $insertadas;
}

function enviarTelegramReporteCreProd(array $destinatarios, DateTimeImmutable $ahora, string $turno): array
{
    if ($destinatarios === []) return ['telegram_enviados' => 0, 'telegram_omitidos_sin_vinculo_o_ya_enviados' => 0, 'telegram_fallidos_o_inciertos' => 0];
    $directorio = (string) getenv('STATE_DIRECTORY');
    if ($directorio !== '/var/lib/portal3-avisos-reporte-cre-prod' || !is_dir($directorio) || !is_writable($directorio)) {
        throw new RuntimeException('Falta el directorio privado de estado del servicio.');
    }
    $archivo = $directorio . '/telegram-' . $ahora->format('Y-m-d') . '-' . $turno . '.log';
    $stream = fopen($archivo, 'c+');
    if (!$stream || !flock($stream, LOCK_EX)) throw new RuntimeException('No se pudo reservar el estado anti duplicados de Telegram.');
    @chmod($archivo, 0600);
    $reservados = [];
    rewind($stream);
    while (($linea = fgets($stream)) !== false) {
        if (preg_match('/^[1-9]\d*\n?$/D', $linea) !== 1) throw new RuntimeException('El estado anti duplicados requiere revisión.');
        $reservados[(int) trim($linea)] = true;
    }
    $token = preg_replace('/^bot(?=\d+:)/i', '', trim(telegramBotToken()));
    if (!is_string($token) || !preg_match('/^\d+:[A-Za-z0-9_-]+$/D', $token) || !function_exists('curl_init')) {
        throw new RuntimeException('No está disponible el perfil Telegram DEV o PHP cURL.');
    }
    $telegram = new TelegramService($token);
    $enviados = $omitidos = $fallidos = 0;
    foreach ($destinatarios as $aviso) {
        $id = (int) $aviso['usuario_id'];
        if ($aviso['chat_id'] === null || isset($reservados[$id])) { $omitidos++; continue; }
        fseek($stream, 0, SEEK_END);
        $linea = $id . "\n";
        if (fwrite($stream, $linea) !== strlen($linea) || !fflush($stream) || !fsync($stream)) {
            throw new RuntimeException('No se pudo guardar la reserva anti duplicados de Telegram.');
        }
        $reservados[$id] = true;
        if ($telegram->sendMessage((int) $aviso['chat_id'], htmlspecialchars($aviso['mensaje'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))) $enviados++; else $fallidos++;
    }
    flock($stream, LOCK_UN); fclose($stream);
    return ['telegram_enviados' => $enviados, 'telegram_omitidos_sin_vinculo_o_ya_enviados' => $omitidos,
        'telegram_fallidos_o_inciertos' => $fallidos];
}

try {
    $opciones = getopt('', ['dry-run']);
    $dryRun = array_key_exists('dry-run', $opciones);
    $appEnv = strtolower(trim((string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: '')));
    if (!in_array($appEnv, ['prod', 'production'], true)
        || (string) ($_ENV['DB_DATABASE'] ?? '') !== 'admongas_portal'
        || getenv('TELEGRAM_BOT_PROFILE') !== 'DEV'
        || (!$dryRun && getenv('PORTAL3_REPORTE_CRE_PROGRAMADO') !== '1')) {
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
    $plan = planReporteCreProd($ahora);
    $turno = (int) $ahora->format('G') < 12 ? '0915' : '1515';
    if ($dryRun) {
        echo json_encode(['entorno' => 'Producción', 'modulo' => 'Reporte Estadístico CRE', 'modo' => 'diagnostico_solo_lectura',
            'fecha_corte' => $ahora->format('Y-m-d'), 'horarios_programados' => ['diario 09:15', 'diario 15:15'],
            'usuarios_personales_sin_registro_hoy' => count($plan['destinatarios']),
            'usuarios_multiestacion_excluidos' => $plan['multiestacion_excluidos'], 'usuarios_que_ya_registraron_hoy' => $plan['registrados_hoy'],
            'usuarios_sin_estacion_sasisopa' => $plan['sin_estacion_sasisopa'], 'usuarios_con_telegram_posible' => $plan['telegram_posible'],
            'avisos_escritos' => 0, 'telegram_enviados' => 0], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    if (!in_array($ahora->format('H:i'), ['09:15', '15:15'], true)) {
        echo json_encode(['entorno' => 'Producción', 'modulo' => 'Reporte Estadístico CRE', 'modo' => 'fuera_de_horario'], JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    $campana = registrarReporteCreProd($ahora, $plan['destinatarios'], $turno);
    $telegram = enviarTelegramReporteCreProd($plan['destinatarios'], $ahora, $turno);
    echo json_encode(['entorno' => 'Producción', 'modulo' => 'Reporte Estadístico CRE', 'modo' => 'programado',
        'fecha' => $ahora->format('Y-m-d'), 'turno' => $turno, 'usuarios_previstos' => count($plan['destinatarios']),
        'usuarios_multiestacion_excluidos' => $plan['multiestacion_excluidos'], 'registrados_hoy' => $plan['registrados_hoy'],
        'avisos_nuevos_en_portal3' => $campana] + $telegram, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
    exit($telegram['telegram_fallidos_o_inciertos'] > 0 ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, 'No se completó el aviso de Reporte CRE: ' . $error::class . PHP_EOL);
    exit(1);
}
