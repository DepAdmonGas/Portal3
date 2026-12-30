<?php

declare(strict_types=1);

use App\Core\Database;
use App\Models\Operativo\TokenTelegram;
use App\Models\Usuario;
use App\Services\ModuloDptoOperativoService;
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

function estadoCorteDiarioProd(int $estacionId, string $fecha): array
{
    $corte = DB::table('op_corte_dia as d')
        ->join('op_corte_mes as m', 'm.id', '=', 'd.id_mes')
        ->join('op_corte_year as y', 'y.id', '=', 'm.id_year')
        ->where('y.id_estacion', $estacionId)->whereDate('d.fecha', $fecha)
        ->first(['d.ventas', 'd.tpv', 'd.monedero']);
    if ($corte === null) return ['finalizado' => false, 'pendientes' => ['Elaborar el corte']];
    $pendientes = [];
    if ((int) $corte->ventas !== 1) $pendientes[] = 'Ventas';
    if ((int) $corte->tpv !== 1) $pendientes[] = 'TPV';
    if ((int) $corte->monedero !== 1) $pendientes[] = 'Monedero';
    return ['finalizado' => $pendientes === [], 'pendientes' => $pendientes];
}

function planCorteDiarioProd(DateTimeImmutable $hoy): array
{
    $config = ModuleStationService::getConfig('corte-diario');
    if ($config === null || ($config['tipo_departamento'] ?? '') === 'localidades') {
        throw new RuntimeException('No se pudo confirmar el catálogo de estaciones de Corte Diario en Portal3.');
    }
    $ids = array_values(array_unique(array_map('intval', $config['estaciones_soportadas'] ?? [])));
    if ($ids === []) throw new RuntimeException('La configuración de Corte Diario no contiene estaciones soportadas.');
    $catalogo = DB::table('tb_estaciones')->whereIn('id', $ids)->orderBy('numlista')->orderBy('id')->pluck('nombre', 'id')->all();
    $fechaCorte = $hoy->modify('-1 day')->format('Y-m-d');
    $destinatarios = [];
    $totales = ['usuarios_personales_con_acceso' => 0, 'usuarios_multiestacion_excluidos' => 0,
        'cortes_pendientes' => 0, 'telegram_posible' => 0, 'secciones_pendientes' => ['Ventas' => 0, 'TPV' => 0, 'Monedero' => 0, 'Elaborar el corte' => 0]];

    foreach (Usuario::query()->where('estatus', 0)->select(['id', 'id_puesto', 'id_gas'])->lazyById(200) as $usuario) {
        $permiso = ModuloDptoOperativoService::getPermiso((int) $usuario->id, 'corporativo');
        $submodulos = array_column($permiso['submenus'] ?? [], 'clave');
        if ((int) ($permiso['leer'] ?? 0) !== 1 || !in_array('corte-diario', $submodulos, true)) continue;
        if (MultiestacionService::getConfig($usuario) !== null) { $totales['usuarios_multiestacion_excluidos']++; continue; }
        $estacionId = (int) ($usuario->id_gas ?? 0);
        if ($estacionId <= 0 || !isset($catalogo[$estacionId])) continue;
        $estado = estadoCorteDiarioProd($estacionId, $fechaCorte);
        if ($estado['finalizado']) continue;
        $binding = TokenTelegram::verifiedBindingForUser((int) $usuario->id);
        $chatValido = $binding !== null && $binding->isVerified() && (int) $binding->chat_id > 0;
        $totales['usuarios_personales_con_acceso']++;
        $totales['cortes_pendientes']++;
        foreach ($estado['pendientes'] as $seccion) $totales['secciones_pendientes'][$seccion]++;
        if ($chatValido) $totales['telegram_posible']++;
        $fechaTexto = (new DateTimeImmutable($fechaCorte))->format('d/m/Y');
        $mensaje = '📊 Recordatorio · Corte Diario' . "\n📅 Fecha del corte: " . $fechaTexto
            . "\n⛽ Estación: " . $catalogo[$estacionId]
            . "\n⚠️ Pendiente: " . implode(', ', $estado['pendientes'])
            . "\n\nRecuerda realizar el Corte Diario del día indicado y finalizarlo en Portal3."
            . "\n\n📲 Abrir Corte Diario: https://portal3.admongas.com.mx/departamento-operativo/corporativo/corte-diario/"
            . (new DateTimeImmutable($fechaCorte))->format('Y/n');
        $destinatarios[] = ['usuario_id' => (int) $usuario->id, 'estacion_id' => $estacionId,
            'fecha_corte' => $fechaCorte, 'titulo' => 'Recordatorio: finalizar Corte Diario del ' . $fechaTexto,
            'chat_id' => $chatValido ? (int) $binding->chat_id : null, 'mensaje' => $mensaje];
    }
    return ['fecha_corte' => $fechaCorte, 'totales' => $totales, 'destinatarios' => $destinatarios];
}

function mensajeTelegramCorteDiarioProd(string $mensaje): string
{
    $mensaje = htmlspecialchars($mensaje, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if (strlen($mensaje) <= 3900) return $mensaje;
    $sufijo = "\n\n📲 En Portal3 consulta y finaliza el Corte Diario del día indicado.";
    $corte = mb_strcut($mensaje, 0, 3900 - strlen($sufijo), 'UTF-8');
    $salto = strrpos($corte, "\n");
    if ($salto !== false) $corte = substr($corte, 0, $salto);
    return $corte . $sufijo;
}

function entregarCorteDiarioProd(array $destinatarios, DateTimeImmutable $ahora): array
{
    if ($destinatarios === []) return ['avisos_nuevos_en_portal3' => 0, 'telegram_enviados' => 0,
        'telegram_omitidos_sin_vinculo_o_ya_enviados' => 0, 'telegram_fallidos_o_inciertos' => 0];
    $directorio = (string) getenv('STATE_DIRECTORY');
    if ($directorio !== '/var/lib/portal3-avisos-corte-diario-prod' || !is_dir($directorio) || !is_writable($directorio)) {
        throw new RuntimeException('Falta el directorio privado de estado del servicio.');
    }
    $stream = fopen($directorio . '/telegram-' . $ahora->format('Y-m-d') . '.log', 'c+');
    if (!$stream || !flock($stream, LOCK_EX)) throw new RuntimeException('No se pudo reservar el estado anti duplicados de Telegram.');
    @chmod(stream_get_meta_data($stream)['uri'], 0600);
    $reservados = [];
    rewind($stream);
    while (($linea = fgets($stream)) !== false) {
        $key = trim($linea);
        if (preg_match('/^[1-9]\d*:[a-z0-9]+$/D', $key) !== 1) throw new RuntimeException('El archivo de estado Telegram requiere revisión.');
        $reservados[$key] = true;
    }
    $token = preg_replace('/^bot(?=\d+:)/i', '', trim(telegramBotToken()));
    if (!is_string($token) || !preg_match('/^\d+:[A-Za-z0-9_-]+$/D', $token) || !function_exists('curl_init')) {
        throw new RuntimeException('No está disponible el perfil Telegram DEV o PHP cURL.');
    }
    $telegram = new TelegramService($token);
    $filas = []; $enviados = 0; $omitidos = 0; $fallidos = 0;
    $turno = $ahora->format('Hi');
    foreach ($destinatarios as $aviso) {
        $id = (int) $aviso['usuario_id'];
        $filas[] = ['usuario_id' => $id, 'estacion_id' => (int) $aviso['estacion_id'], 'fuente' => 'corte_diario',
            'evento_clave' => $aviso['fecha_corte'] . '|' . $turno . '|' . $id,
            'titulo' => $aviso['titulo'], 'mensaje' => $aviso['mensaje'], 'creado_en' => $ahora->format('Y-m-d H:i:s')];
        $key = $id . ':' . $turno;
        if ($aviso['chat_id'] === null || isset($reservados[$key])) { $omitidos++; continue; }
        fseek($stream, 0, SEEK_END);
        $linea = $key . "\n";
        if (fwrite($stream, $linea) !== strlen($linea) || !fflush($stream) || !fsync($stream)) {
            throw new RuntimeException('No se pudo guardar la reserva anti duplicados de Telegram.');
        }
        $reservados[$key] = true;
        if ($telegram->sendMessage((int) $aviso['chat_id'], mensajeTelegramCorteDiarioProd($aviso['mensaje']))) $enviados++; else $fallidos++;
    }
    $campana = DB::connection()->transaction(static function () use ($filas): int {
        $total = 0;
        foreach (array_chunk($filas, 100) as $lote) $total += DB::table('portal3_notificaciones')->insertOrIgnore($lote);
        return $total;
    });
    flock($stream, LOCK_UN); fclose($stream);
    return ['avisos_nuevos_en_portal3' => $campana, 'telegram_enviados' => $enviados,
        'telegram_omitidos_sin_vinculo_o_ya_enviados' => $omitidos, 'telegram_fallidos_o_inciertos' => $fallidos];
}

try {
    $opciones = getopt('', ['dry-run']);
    $dryRun = array_key_exists('dry-run', $opciones);
    $appEnv = strtolower(trim((string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: '')));
    if (!in_array($appEnv, ['prod', 'production'], true)
        || (string) ($_ENV['DB_DATABASE'] ?? '') !== 'admongas_portal'
        || getenv('TELEGRAM_BOT_PROFILE') !== 'DEV'
        || (!$dryRun && getenv('PORTAL3_CORTE_DIARIO_PROGRAMADO') !== '1')) {
        throw new RuntimeException('El servicio de Corte Diario requiere Portal3 producción y perfil Telegram DEV.');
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
    $plan = planCorteDiarioProd($ahora);
    if ($dryRun) {
        echo json_encode(['entorno' => 'Producción', 'modulo' => 'Corte Diario', 'modo' => 'diagnostico_solo_lectura',
            'fecha_corte' => $plan['fecha_corte'], 'horarios_programados' => ['diario 10:15', 'diario 14:15'],
            'totales' => $plan['totales'], 'avisos_escritos' => 0, 'telegram_enviados' => 0],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    if (!in_array($ahora->format('H:i'), ['10:15', '14:15'], true)) {
        echo json_encode(['entorno' => 'Producción', 'modulo' => 'Corte Diario', 'modo' => 'fuera_de_horario'], JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    $resultado = entregarCorteDiarioProd($plan['destinatarios'], $ahora);
    echo json_encode(['entorno' => 'Producción', 'modulo' => 'Corte Diario', 'modo' => 'programado',
        'fecha_corte' => $plan['fecha_corte'], 'turno' => $ahora->format('Hi'), 'destinatarios' => count($plan['destinatarios'])] + $resultado,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
    exit($resultado['telegram_fallidos_o_inciertos'] > 0 ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, 'No se completó el aviso de Corte Diario: ' . $error::class . PHP_EOL);
    exit(1);
}
