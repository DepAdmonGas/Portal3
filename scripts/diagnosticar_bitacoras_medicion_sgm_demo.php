<?php

declare(strict_types=1);

use App\Core\Database;
use App\Models\Operativo\TokenTelegram;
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

function estacionesBitacorasSgmDemo(object $usuario, array $catalogo): array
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

function registrosPendientesBitacoraSgmDemo(int $estacionId, string $categoria, string $fecha): array
{
    $query = DB::table('sgm_programa_anual_calibracion_verificacion as p')
        ->join('sgm_patrones_instrumentos as e', 'e.id', '=', 'p.id_equipo')
        ->where('p.id_estacion', $estacionId)
        ->where('p.estado', 0)
        ->whereDate('p.fecha', '<=', $fecha)
        ->select(['p.id', 'p.fecha', 'e.nombre as equipo', 'e.periodicidad'])
        ->orderBy('p.fecha')->orderBy('p.id');

    if ($categoria === 'calibracion') {
        $query->where('e.categoria', '<>', 'Equipo sometido a verificación');
    } else {
        $query->where('e.categoria', '=', 'Equipo sometido a verificación');
    }

    return $query->get()->map(static fn (object $fila): array => [
        'equipo' => trim((string) $fila->equipo) ?: 'Equipo sin nombre',
        'periodicidad' => trim((string) $fila->periodicidad),
        'fecha' => (new DateTimeImmutable((string) $fila->fecha))->format('d/m/Y'),
    ])->all();
}

function mensajeBitacoraSgmDemo(string $tema, string $estacion, array $registros, bool $multi, string $url): string
{
    $lineas = [];
    foreach ($registros as $registro) {
        $lineas[] = '• ' . $registro['equipo'] . ' · programado: ' . $registro['fecha']
            . ($registro['periodicidad'] !== '' ? ' · ' . $registro['periodicidad'] : '');
    }
    $cabecera = $multi
        ? '⚖️ ' . $tema . ' · resumen multiestación'
        : '⚖️ ' . $tema . ' · ' . $estacion;
    return $cabecera . "\n📅 Corte: " . (new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City')))->format('d/m/Y')
        . "\n\n⛽ " . $estacion . "\n🔴 Registros pendientes (" . count($registros) . "). Favor de completarlos:\n"
        . implode("\n", $lineas) . "\n\n📲 Consultar y completar: " . $url;
}

function mensajeTelegramBitacoraSgmDemo(string $mensaje): string
{
    $mensaje = htmlspecialchars($mensaje, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if (strlen($mensaje) <= 3900) return $mensaje;
    $corte = mb_strcut($mensaje, 0, 3550, 'UTF-8');
    $salto = strrpos($corte, "\n");
    if ($salto !== false) $corte = substr($corte, 0, $salto);
    return $corte . "\n\n📲 La lista completa está en la campana de Portal3.";
}

function confirmarBotBitacorasSgmDemo(): TelegramService
{
    if (getenv('TELEGRAM_BOT_PROFILE') !== 'DEMO' || !function_exists('curl_init')) {
        throw new RuntimeException('El envío requiere el perfil de Telegram DEMO y PHP cURL.');
    }
    $token = preg_replace('/^bot(?=\d+:)/i', '', trim(telegramBotToken()));
    if (!preg_match('/^\d+:[A-Za-z0-9_-]+$/D', $token)) throw new RuntimeException('Falta la credencial del bot de Demo.');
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

function entregarBitacorasSgmDemo(array $destinatarios, DateTimeImmutable $ahora, string $turno, bool $prueba): array
{
    $directory = (string) getenv('STATE_DIRECTORY');
    if ($directory !== '/var/lib/portal3-avisos-bitacoras-medicion-sgm-demo' || !is_dir($directory) || !is_writable($directory)) {
        throw new RuntimeException('Falta el directorio privado de estado del servicio Demo.');
    }
    $stream = fopen($directory . '/telegram-' . ($prueba ? 'prueba-' : '') . $ahora->format('Y-m-d') . '.log', 'c+');
    if (!$stream || !flock($stream, LOCK_EX)) throw new RuntimeException('No se pudo reservar el estado anti duplicados de Telegram.');
    @chmod(stream_get_meta_data($stream)['uri'], 0600);
    $reservados = [];
    rewind($stream);
    while (($line = fgets($stream)) !== false) {
        $key = trim($line);
        if ($key === '' || preg_match('/^[a-z]+:[1-9]\d*:[a-z0-9]+$/D', $key) !== 1) throw new RuntimeException('El archivo de estado Telegram requiere revisión.');
        $reservados[$key] = true;
    }

    $telegram = confirmarBotBitacorasSgmDemo();
    $bell = 0; $enviados = 0; $omitidos = 0; $fallidos = 0; $filas = [];
    $prefijo = $prueba ? "🧪 Prueba manual · Demo\n\n" : '';
    $claveTurno = preg_replace('/[^0-9]/', '', $turno) ?: 'manual';
    foreach ($destinatarios as $tema => $avisos) {
        foreach ($avisos as $aviso) {
            $id = (int) $aviso['usuario_id'];
            $clave = $tema . ':' . $id . ':' . $claveTurno;
            $mensaje = $prefijo . $aviso['mensaje'];
            $evento = $ahora->format('Y-m-d') . '|' . $claveTurno . '|' . $tema . '|' . $id . ($prueba ? '|prueba' : '');
            $filas[] = [
                'usuario_id' => $id,
                'estacion_id' => (int) $aviso['estacion_id'],
                'fuente' => 'bitacora_medicion_sgm_' . $tema,
                'evento_clave' => $evento,
                'titulo' => ($prueba ? 'PRUEBA · ' : '') . $aviso['titulo'],
                'mensaje' => $mensaje,
                'creado_en' => $ahora->format('Y-m-d H:i:s'),
            ];
            $chat = $aviso['chat_id'];
            if ($chat === null || isset($reservados[$clave])) { $omitidos++; continue; }
            fseek($stream, 0, SEEK_END);
            $line = $clave . "\n";
            if (fwrite($stream, $line) !== strlen($line) || !fflush($stream) || !fsync($stream)) {
                throw new RuntimeException('No se pudo guardar la reserva anti duplicados de Telegram.');
            }
            $reservados[$clave] = true;
            if ($telegram->sendMessage((int) $chat, mensajeTelegramBitacoraSgmDemo($mensaje))) $enviados++; else $fallidos++;
        }
    }
    if (!empty($filas)) {
        $bell = DB::connection()->transaction(static function () use ($filas): int {
            $total = 0;
            foreach (array_chunk($filas, 100) as $lote) $total += DB::table('portal3_notificaciones')->insertOrIgnore($lote);
            return $total;
        });
    }
    flock($stream, LOCK_UN); fclose($stream);
    return ['avisos_nuevos_en_portal3' => $bell, 'telegram_enviados' => $enviados,
        'telegram_omitidos_sin_vinculo_o_ya_enviados' => $omitidos, 'telegram_fallidos_o_inciertos' => $fallidos];
}

function planBitacorasSgmDemo(DateTimeImmutable $ahora, ?int $chatPrueba): array
{
    $config = ModuleStationService::getConfig('sgm');
    if ($config === null || $config['tipo_departamento'] === 'localidades') {
        throw new RuntimeException('No se pudo confirmar el catálogo de estaciones SGM en Demo.');
    }
    $idsSoportados = array_values(array_unique(array_map('intval', $config['estaciones_soportadas'] ?? [])));
    if ($idsSoportados === []) throw new RuntimeException('La configuración SGM no contiene estaciones soportadas.');
    $catalogo = DB::table('tb_estaciones')->whereIn('id', $idsSoportados)
        ->orderBy('numlista')->orderBy('id')->pluck('nombre', 'id')->all();

    $temas = [
        'calibracion' => [
            'titulo' => 'Bitácora pendiente: calibración de equipos',
            'nombre' => 'Bitácora para la calibración de equipos',
            'url' => 'https://demo.admongas.com.mx/sgm/procesos-medicion/bitacora-calibracion-equipos',
        ],
        'verificacion' => [
            'titulo' => 'Bitácora pendiente: verificación de equipos de medición',
            'nombre' => 'Bitácora para la verificación de equipos de medición',
            'url' => 'https://demo.admongas.com.mx/sgm/procesos-medicion/bitacora-verificacion-equipo-medicion',
        ],
    ];
    $destinatarios = ['calibracion' => [], 'verificacion' => []];
    $totales = [
        'usuarios_personales_con_pendientes' => ['calibracion' => 0, 'verificacion' => 0],
        'usuarios_multiestacion_con_pendientes' => ['calibracion' => 0, 'verificacion' => 0],
        'registros_pendientes' => ['calibracion' => 0, 'verificacion' => 0],
        'telegram_posible' => ['calibracion' => 0, 'verificacion' => 0],
    ];

    foreach (Usuario::query()->where('estatus', 0)->select(['id', 'id_puesto', 'id_gas'])->lazyById(200) as $usuario) {
        $usuarioId = (int) $usuario->id;
        if (!ModuloService::puedeLeerModulo($usuarioId, 'sgm')) continue;
        $alcance = estacionesBitacorasSgmDemo($usuario, $catalogo);
        if ($alcance === []) continue;
        $multi = MultiestacionService::getConfig($usuario) !== null;
        $binding = $chatPrueba === null
            ? TokenTelegram::verifiedBindingForUser($usuarioId)
            : TokenTelegram::forUser($usuarioId)->orderByDesc('id')->first();
        $chatValido = $binding !== null && $binding->isVerified() && (int) $binding->chat_id > 0
            && ($chatPrueba === null || (int) $binding->chat_id === $chatPrueba);

        foreach ($temas as $clave => $tema) {
            $porEstacion = [];
            foreach ($alcance as $estacionId => $nombre) {
                $registros = registrosPendientesBitacoraSgmDemo((int) $estacionId, $clave, $ahora->format('Y-m-d'));
                if ($registros !== []) $porEstacion[(int) $estacionId] = ['nombre' => (string) $nombre, 'registros' => $registros];
            }
            if ($porEstacion === []) continue;

            $tipo = $multi ? 'usuarios_multiestacion_con_pendientes' : 'usuarios_personales_con_pendientes';
            $totales[$tipo][$clave]++;
            foreach ($porEstacion as $estacion) $totales['registros_pendientes'][$clave] += count($estacion['registros']);
            if ($chatValido) $totales['telegram_posible'][$clave]++;

            $secciones = [];
            foreach ($porEstacion as $estacion) {
                $secciones[] = mensajeBitacoraSgmDemo($tema['nombre'], $estacion['nombre'], $estacion['registros'], $multi, $tema['url']);
            }
            $destinatarios[$clave][] = [
                'usuario_id' => $usuarioId,
                'estacion_id' => (int) array_key_first($porEstacion),
                'titulo' => $tema['titulo'],
                'chat_id' => $chatValido ? (int) $binding->chat_id : null,
                'multiestacion' => $multi,
                'estaciones_con_pendientes' => count($porEstacion),
                'pendientes' => array_sum(array_map(static fn (array $e): int => count($e['registros']), $porEstacion)),
                'telegram_posible' => $chatValido,
                'mensaje' => implode("\n\n", $secciones),
            ];
        }
    }
    return ['totales' => $totales, 'destinatarios' => $destinatarios];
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
    $chatPrueba = null;
    $chatRaw = getenv('PORTAL3_SGM_BITACORAS_CHAT_PRUEBA');
    if ($chatRaw !== false) {
        $chatPrueba = filter_var($chatRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($chatPrueba === false || getenv('TELEGRAM_BOT_PROFILE') !== 'DEMO') {
            throw new RuntimeException('El chat compartido de prueba requiere un ID positivo y el bot DEMO.');
        }
    }
    $ahora = new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City'));
    $plan = planBitacorasSgmDemo($ahora, $chatPrueba);
    $programado = getenv('PORTAL3_SGM_BITACORAS_PROGRAMADO') === '1';
    $prueba = getenv('PORTAL3_SGM_BITACORAS_PRUEBA') === '1';
    if ($programado && $prueba) throw new RuntimeException('No combines ejecución programada y prueba manual.');
    if ($prueba && $chatPrueba === null) throw new RuntimeException('La prueba manual requiere el chat compartido de Demo.');
    if ($programado && !in_array($ahora->format('N'), ['1', '3', '5'], true)) {
        echo json_encode(['entorno' => 'Demo', 'modo' => 'fuera_de_lunes_miercoles_o_viernes', 'avisos_nuevos_en_portal3' => 0, 'telegram_enviados' => 0], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
        exit(0);
    }
    if ($programado || $prueba) {
        $resultado = entregarBitacorasSgmDemo($plan['destinatarios'], $ahora, $ahora->format('Hi'), $prueba);
        echo json_encode(['entorno' => 'Demo', 'modulo' => 'SGM', 'modo' => $prueba ? 'prueba_manual' : 'programado',
            'fecha' => $ahora->format('Y-m-d'), 'turno' => $ahora->format('Hi')] + $resultado, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
        exit(0);
    }
    $salida = [
        'entorno' => 'Demo', 'modulo' => 'SGM', 'modo' => 'solo_lectura_sin_envios',
        'fecha_corte' => $ahora->format('Y-m-d'), 'horarios_programados' => ['lunes, miércoles y viernes 08:45', 'lunes, miércoles y viernes 12:45'],
        'totales' => $plan['totales'],
        'vistas_previas' => [
            'calibracion' => array_map(static fn (array $a): array => array_replace($a, ['mensaje' => mb_strcut($a['mensaje'], 0, 1500, 'UTF-8')]), array_slice($plan['destinatarios']['calibracion'], 0, 3)),
            'verificacion' => array_map(static fn (array $a): array => array_replace($a, ['mensaje' => mb_strcut($a['mensaje'], 0, 1500, 'UTF-8')]), array_slice($plan['destinatarios']['verificacion'], 0, 3)),
        ],
    ];
    echo json_encode($salida, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'No se pudo completar el diagnóstico: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
