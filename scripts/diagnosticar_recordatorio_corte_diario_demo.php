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

function estacionesCorteDiarioDemo(object $usuario, array $catalogo): array
{
    $multi = MultiestacionService::getConfig($usuario);
    if ($multi === null) {
        $id = (int) ($usuario->id_gas ?? 0);
        return isset($catalogo[$id]) ? [$id => $catalogo[$id]] : [];
    }
    $permitidas = $multi['estaciones'] ?? null;
    return $permitidas === null
        ? $catalogo
        : array_intersect_key($catalogo, array_fill_keys(array_map('intval', $permitidas), true));
}

function estadoCorteDiarioDemo(int $estacionId, string $fecha): array
{
    $corte = DB::table('op_corte_dia as d')
        ->join('op_corte_mes as m', 'm.id', '=', 'd.id_mes')
        ->join('op_corte_year as y', 'y.id', '=', 'm.id_year')
        ->where('y.id_estacion', $estacionId)
        ->whereDate('d.fecha', $fecha)
        ->first(['d.ventas', 'd.tpv', 'd.monedero']);
    if ($corte === null) return ['existe' => false, 'finalizado' => false, 'pendientes' => ['Elaborar el corte']];
    $pendientes = [];
    if ((int) $corte->ventas !== 1) $pendientes[] = 'Ventas';
    if ((int) $corte->tpv !== 1) $pendientes[] = 'TPV';
    if ((int) $corte->monedero !== 1) $pendientes[] = 'Monedero';
    return ['existe' => true, 'finalizado' => $pendientes === [], 'pendientes' => $pendientes];
}

function planCorteDiarioDemo(DateTimeImmutable $hoy, ?int $chatPrueba): array
{
    $config = ModuleStationService::getConfig('corte-diario');
    if ($config === null || ($config['tipo_departamento'] ?? '') === 'localidades') {
        throw new RuntimeException('No se pudo confirmar en Demo el catálogo de estaciones de Corte Diario.');
    }
    $ids = array_values(array_unique(array_map('intval', $config['estaciones_soportadas'] ?? [])));
    if ($ids === []) throw new RuntimeException('La configuración de Corte Diario no contiene estaciones soportadas.');
    $catalogo = DB::table('tb_estaciones')->whereIn('id', $ids)->orderBy('numlista')->orderBy('id')->pluck('nombre', 'id')->all();
    $fechaCorte = $hoy->modify('-1 day')->format('Y-m-d');
    $destinatarios = [];
    $totales = ['usuarios_personales' => 0, 'usuarios_multiestacion_excluidos' => 0, 'cortes_pendientes' => 0, 'telegram_posible' => 0];

    foreach (Usuario::query()->where('estatus', 0)
        ->select(['id', 'id_puesto', 'id_gas'])->lazyById(200) as $usuario) {
        $permiso = ModuloDptoOperativoService::getPermiso((int) $usuario->id, 'corporativo');
        $submodulos = array_column($permiso['submenus'] ?? [], 'clave');
        if ((int) ($permiso['leer'] ?? 0) !== 1 || !in_array('corte-diario', $submodulos, true)) continue;
        if (MultiestacionService::getConfig($usuario) !== null) {
            $totales['usuarios_multiestacion_excluidos']++;
            continue;
        }
        $alcance = estacionesCorteDiarioDemo($usuario, $catalogo);
        if ($alcance === []) continue;
        $multi = false;
        $pendientes = [];
        foreach ($alcance as $estacionId => $nombre) {
            $estado = estadoCorteDiarioDemo((int) $estacionId, $fechaCorte);
            if (!$estado['finalizado']) $pendientes[] = ['id' => (int) $estacionId, 'estacion' => (string) $nombre, 'secciones' => $estado['pendientes']];
        }
        if ($pendientes === []) continue;

        $binding = $chatPrueba === null
            ? TokenTelegram::verifiedBindingForUser((int) $usuario->id)
            : TokenTelegram::forUser((int) $usuario->id)->orderByDesc('id')->first();
        $chatValido = $binding !== null && $binding->isVerified() && (int) $binding->chat_id > 0
            && ($chatPrueba === null || (int) $binding->chat_id === $chatPrueba);
        $totales['usuarios_personales']++;
        $totales['cortes_pendientes'] += count($pendientes);
        if ($chatValido) $totales['telegram_posible']++;

        $lineas = [];
        foreach ($pendientes as $estacion) {
            $lineas[] = '⛽ ' . $estacion['estacion'];
        }
        $nombre = $multi ? 'resumen multiestación' : $pendientes[0]['estacion'];
        $fechaTexto = (new DateTimeImmutable($fechaCorte))->format('d/m/Y');
        $mensaje = '📊 Recordatorio · Corte Diario' . "\n📅 Fecha del corte: "
            . $fechaTexto . "\n"
            . ($multi ? "🌐 Resumen multiestación\n" . implode("\n", $lineas) : '⛽ Estación: ' . $nombre)
            . "\n\nRecuerda realizar el Corte Diario correspondiente al " . $fechaTexto
            . '. No olvides elaborarlo y finalizarlo en Portal3.' . "\n\n"
            . '📲 Abrir Corte Diario: https://demo.admongas.com.mx/departamento-operativo/corporativo/corte-diario/'
            . (new DateTimeImmutable($fechaCorte))->format('Y/n');
        $destinatarios[] = [
            'usuario_id' => (int) $usuario->id,
            'fecha_corte' => $fechaCorte,
            'estacion_id' => $pendientes[0]['id'],
            'estacion' => $nombre,
            'titulo' => 'Recordatorio: finalizar Corte Diario del ' . (new DateTimeImmutable($fechaCorte))->format('d/m/Y'),
            'multiestacion' => $multi,
            'cortes_pendientes' => count($pendientes),
            'telegram_posible' => $chatValido,
            'chat_id' => $chatValido ? (int) $binding->chat_id : null,
            'mensaje' => $mensaje,
        ];
    }
    return ['fecha_corte' => $fechaCorte, 'totales' => $totales, 'destinatarios' => $destinatarios];
}

function mensajeTelegramCorteDiarioDemo(string $mensaje): string
{
    $mensaje = htmlspecialchars($mensaje, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if (strlen($mensaje) <= 3900) return $mensaje;
    $sufijo = "\n\n📲 En Portal3 consulta y finaliza el Corte Diario del día indicado.";
    $corte = mb_strcut($mensaje, 0, 3900 - strlen($sufijo), 'UTF-8');
    $salto = strrpos($corte, "\n");
    if ($salto !== false) $corte = substr($corte, 0, $salto);
    return $corte . $sufijo;
}

function confirmarBotCorteDiarioDemo(): TelegramService
{
    if (getenv('TELEGRAM_BOT_PROFILE') !== 'DEMO' || !function_exists('curl_init')) throw new RuntimeException('El envío requiere el perfil de Telegram DEMO y PHP cURL.');
    $token = preg_replace('/^bot(?=\d+:)/i', '', trim(telegramBotToken()));
    if (!preg_match('/^\d+:[A-Za-z0-9_-]+$/D', $token)) throw new RuntimeException('Falta la credencial del bot de Demo.');
    $curl = curl_init("https://api.telegram.org/bot{$token}/getMe");
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    $respuesta = json_decode(curl_exec($curl) ?: '{}', true);
    $http = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    if ($http !== 200 || ($respuesta['ok'] ?? false) !== true || ($respuesta['result']['username'] ?? '') !== 'demo_portaladmongas_bot') throw new RuntimeException('Telegram no confirmó la identidad del bot de Demo.');
    return new TelegramService($token);
}

function entregarCorteDiarioDemo(array $destinatarios, DateTimeImmutable $ahora, bool $prueba): array
{
    if ($destinatarios === []) {
        return ['avisos_nuevos_en_portal3' => 0, 'telegram_enviados' => 0,
            'telegram_omitidos_sin_vinculo_o_ya_enviados' => 0, 'telegram_fallidos_o_inciertos' => 0];
    }
    $directory = (string) getenv('STATE_DIRECTORY');
    if ($directory !== '/var/lib/portal3-avisos-corte-diario-demo' || !is_dir($directory) || !is_writable($directory)) throw new RuntimeException('Falta el directorio privado de estado del servicio Demo.');
    $stream = fopen($directory . '/telegram-' . ($prueba ? 'prueba-' : '') . $ahora->format('Y-m-d') . '.log', 'c+');
    if (!$stream || !flock($stream, LOCK_EX)) throw new RuntimeException('No se pudo reservar el estado anti duplicados de Telegram.');
    @chmod(stream_get_meta_data($stream)['uri'], 0600);
    $reservados = [];
    rewind($stream);
    while (($line = fgets($stream)) !== false) {
        $key = trim($line);
        if (preg_match('/^[1-9]\d*:[a-z0-9]+$/D', $key) !== 1) throw new RuntimeException('El archivo de estado Telegram requiere revisión.');
        $reservados[$key] = true;
    }
    $telegram = confirmarBotCorteDiarioDemo();
    $filas = []; $enviados = 0; $omitidos = 0; $fallidos = 0;
    $turno = $ahora->format('Hi');
    foreach ($destinatarios as $aviso) {
        $id = (int) $aviso['usuario_id'];
        $mensaje = ($prueba ? "🧪 Prueba manual · Demo\n\n" : '') . $aviso['mensaje'];
        $filas[] = [
            'usuario_id' => $id, 'estacion_id' => (int) $aviso['estacion_id'],
            'fuente' => 'corte_diario', 'evento_clave' => $aviso['fecha_corte'] . '|' . $turno . '|' . $id . ($prueba ? '|prueba' : ''),
            'titulo' => ($prueba ? 'PRUEBA · ' : '') . $aviso['titulo'], 'mensaje' => $mensaje,
            'creado_en' => $ahora->format('Y-m-d H:i:s'),
        ];
        $key = $id . ':' . $turno;
        if ($aviso['chat_id'] === null || isset($reservados[$key])) { $omitidos++; continue; }
        fseek($stream, 0, SEEK_END);
        $line = $key . "\n";
        if (fwrite($stream, $line) !== strlen($line) || !fflush($stream) || !fsync($stream)) throw new RuntimeException('No se pudo guardar la reserva anti duplicados de Telegram.');
        $reservados[$key] = true;
        if ($telegram->sendMessage((int) $aviso['chat_id'], mensajeTelegramCorteDiarioDemo($mensaje))) $enviados++; else $fallidos++;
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

$root = is_file(__DIR__ . '/vendor/autoload.php') ? __DIR__ : dirname(__DIR__);
require $root . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable($root)->safeLoad();

try {
    if (($_ENV['DB_DATABASE'] ?? '') !== 'bd_admongas_v2_preprod') throw new RuntimeException('La configuración no corresponde a Demo.');
    Database::initialize();
    if ((DB::connection()->selectOne('SELECT DATABASE() AS nombre')->nombre ?? '') !== 'bd_admongas_v2_preprod') throw new RuntimeException('La conexión no corresponde a Demo.');
    $chatPrueba = null;
    $chatRaw = getenv('PORTAL3_CORTE_DIARIO_CHAT_PRUEBA');
    if ($chatRaw !== false) {
        $chatPrueba = filter_var($chatRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($chatPrueba === false || getenv('TELEGRAM_BOT_PROFILE') !== 'DEMO') throw new RuntimeException('El chat de prueba requiere un ID positivo y el bot DEMO.');
    }
    $programado = getenv('PORTAL3_CORTE_DIARIO_PROGRAMADO') === '1';
    $prueba = getenv('PORTAL3_CORTE_DIARIO_PRUEBA') === '1';
    if ($programado && $prueba) throw new RuntimeException('No combines ejecución programada y prueba manual.');
    if ($prueba && $chatPrueba === null) throw new RuntimeException('La prueba manual requiere el chat compartido de Demo.');
    $ahora = new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City'));
    $plan = planCorteDiarioDemo($ahora, $chatPrueba);
    if ($programado || $prueba) {
        $resultado = entregarCorteDiarioDemo($plan['destinatarios'], $ahora, $prueba);
        echo json_encode(['entorno' => 'Demo', 'modulo' => 'Corte Diario', 'modo' => $prueba ? 'prueba_manual' : 'programado',
            'fecha_corte' => $plan['fecha_corte'], 'turno' => $ahora->format('Hi'), 'destinatarios' => count($plan['destinatarios'])] + $resultado,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        exit(0);
    }
    $previas = array_slice($plan['destinatarios'], 0, 5);
    echo json_encode(['entorno' => 'Demo', 'modulo' => 'Corte Diario', 'modo' => 'solo_lectura_sin_envios',
        'fecha_corte' => $plan['fecha_corte'], 'horarios_programados' => ['diario 10:15', 'diario 14:15'],
        'totales' => $plan['totales'], 'vistas_previas' => $previas], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'No se pudo completar el diagnóstico: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
