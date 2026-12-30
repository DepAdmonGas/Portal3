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

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable($root)->safeLoad();

function estacionesBitacorasSgmProd(object $usuario, array $catalogo): array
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

function registrosPendientesBitacoraSgmProd(int $estacionId, string $categoria, string $fecha): array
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

function mensajeBitacoraSgmProd(string $tema, string $estacion, array $registros, bool $multi, string $url): string
{
    $lineas = [];
    foreach ($registros as $registro) {
        $lineas[] = '• ' . $registro['equipo'] . ' · programado: ' . $registro['fecha']
            . ($registro['periodicidad'] !== '' ? ' · ' . $registro['periodicidad'] : '');
    }
    $cabecera = $multi ? '⚖️ ' . $tema . ' · resumen multiestación' : '⚖️ ' . $tema . ' · ' . $estacion;
    return $cabecera . "\n📅 Corte: " . (new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City')))->format('d/m/Y')
        . "\n\n⛽ " . $estacion . "\n🔴 Registros pendientes (" . count($registros) . "). Favor de completarlos:\n"
        . implode("\n", $lineas) . "\n\n📲 Consultar y completar: " . $url;
}

function mensajeTelegramBitacoraSgmProd(string $mensaje): string
{
    $mensaje = htmlspecialchars($mensaje, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if (strlen($mensaje) <= 3900) return $mensaje;
    $corte = mb_strcut($mensaje, 0, 3550, 'UTF-8');
    $salto = strrpos($corte, "\n");
    if ($salto !== false) $corte = substr($corte, 0, $salto);
    return $corte . "\n\n📲 La lista completa está en la campana de Portal3.";
}

function planBitacorasSgmProd(DateTimeImmutable $ahora): array
{
    $config = ModuleStationService::getConfig('sgm');
    if ($config === null || ($config['tipo_departamento'] ?? null) === 'localidades') {
        throw new RuntimeException('No se pudo confirmar el catálogo de estaciones SGM en Portal3.');
    }
    $idsSoportados = array_values(array_unique(array_map('intval', $config['estaciones_soportadas'] ?? [])));
    if ($idsSoportados === []) throw new RuntimeException('La configuración SGM no contiene estaciones soportadas.');
    $catalogo = DB::table('tb_estaciones')->whereIn('id', $idsSoportados)
        ->orderBy('numlista')->orderBy('id')->pluck('nombre', 'id')->all();

    $temas = [
        'calibracion' => [
            'titulo' => 'Bitácora pendiente: calibración de equipos',
            'nombre' => 'Bitácora para la calibración de equipos',
            'url' => 'https://portal3.admongas.com.mx/sgm/procesos-medicion/bitacora-calibracion-equipos',
        ],
        'verificacion' => [
            'titulo' => 'Bitácora pendiente: verificación de equipos de medición',
            'nombre' => 'Bitácora para la verificación de equipos de medición',
            'url' => 'https://portal3.admongas.com.mx/sgm/procesos-medicion/bitacora-verificacion-equipo-medicion',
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
        $alcance = estacionesBitacorasSgmProd($usuario, $catalogo);
        if ($alcance === []) continue;
        $multi = MultiestacionService::getConfig($usuario) !== null;
        $binding = TokenTelegram::verifiedBindingForUser($usuarioId);
        $chatValido = $binding !== null && $binding->isVerified() && (int) $binding->chat_id > 0;

        foreach ($temas as $clave => $tema) {
            $porEstacion = [];
            foreach ($alcance as $estacionId => $nombre) {
                $registros = registrosPendientesBitacoraSgmProd((int) $estacionId, $clave, $ahora->format('Y-m-d'));
                if ($registros !== []) $porEstacion[(int) $estacionId] = ['nombre' => (string) $nombre, 'registros' => $registros];
            }
            if ($porEstacion === []) continue;

            $tipo = $multi ? 'usuarios_multiestacion_con_pendientes' : 'usuarios_personales_con_pendientes';
            $totales[$tipo][$clave]++;
            foreach ($porEstacion as $estacion) $totales['registros_pendientes'][$clave] += count($estacion['registros']);
            if ($chatValido) $totales['telegram_posible'][$clave]++;

            $secciones = [];
            foreach ($porEstacion as $estacion) {
                $secciones[] = mensajeBitacoraSgmProd($tema['nombre'], $estacion['nombre'], $estacion['registros'], $multi, $tema['url']);
            }
            $destinatarios[$clave][] = [
                'usuario_id' => $usuarioId,
                'estacion_id' => (int) array_key_first($porEstacion),
                'titulo' => $tema['titulo'],
                'chat_id' => $chatValido ? (int) $binding->chat_id : null,
                'mensaje' => implode("\n\n", $secciones),
            ];
        }
    }
    return ['totales' => $totales, 'destinatarios' => $destinatarios];
}

function entregarBitacorasSgmProd(array $destinatarios, DateTimeImmutable $ahora, string $turno): array
{
    $directory = (string) getenv('STATE_DIRECTORY');
    if ($directory !== '/var/lib/portal3-avisos-bitacoras-medicion-sgm-prod' || !is_dir($directory) || !is_writable($directory)) {
        throw new RuntimeException('Falta el directorio privado de estado del servicio.');
    }
    $stream = fopen($directory . '/telegram-' . $ahora->format('Y-m-d') . '.log', 'c+');
    if (!$stream || !flock($stream, LOCK_EX)) throw new RuntimeException('No se pudo reservar el estado anti duplicados de Telegram.');
    @chmod(stream_get_meta_data($stream)['uri'], 0600);
    $reservados = [];
    rewind($stream);
    while (($line = fgets($stream)) !== false) {
        $key = trim($line);
        if ($key === '' || preg_match('/^[a-z]+:[1-9]\d*:[a-z0-9]+$/D', $key) !== 1) throw new RuntimeException('El archivo de estado Telegram requiere revisión.');
        $reservados[$key] = true;
    }

    $token = preg_replace('/^bot(?=\d+:)/i', '', trim(telegramBotToken()));
    if (!is_string($token) || !preg_match('/^\d+:[A-Za-z0-9_-]+$/D', $token) || !function_exists('curl_init')) {
        throw new RuntimeException('No está disponible el perfil Telegram DEV o PHP cURL.');
    }
    $telegram = new TelegramService($token);
    $bell = 0; $enviados = 0; $omitidos = 0; $fallidos = 0; $filas = [];
    foreach ($destinatarios as $tema => $avisos) {
        foreach ($avisos as $aviso) {
            $id = (int) $aviso['usuario_id'];
            $clave = $tema . ':' . $id . ':' . $turno;
            $evento = $ahora->format('Y-m-d') . '|' . $turno . '|' . $tema . '|' . $id;
            $filas[] = [
                'usuario_id' => $id,
                'estacion_id' => (int) $aviso['estacion_id'],
                'fuente' => 'bitacora_medicion_sgm_' . $tema,
                'evento_clave' => $evento,
                'titulo' => $aviso['titulo'],
                'mensaje' => $aviso['mensaje'],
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
            if ($telegram->sendMessage((int) $chat, mensajeTelegramBitacoraSgmProd($aviso['mensaje']))) $enviados++; else $fallidos++;
        }
    }
    if ($filas !== []) {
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

try {
    $opciones = getopt('', ['dry-run']);
    $dryRun = array_key_exists('dry-run', $opciones);
    $appEnv = strtolower(trim((string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: '')));
    if (!in_array($appEnv, ['prod', 'production'], true)
        || (string) ($_ENV['DB_DATABASE'] ?? '') !== 'admongas_portal'
        || getenv('TELEGRAM_BOT_PROFILE') !== 'DEV'
        || (!$dryRun && getenv('PORTAL3_SGM_BITACORAS_PROGRAMADO') !== '1')) {
        throw new RuntimeException('El servicio de Bitácoras SGM requiere Portal3 producción y perfil Telegram DEV.');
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
    $plan = planBitacorasSgmProd($ahora);
    $horarios = ['08:45', '12:45'];
    if ($dryRun) {
        echo json_encode([
            'entorno' => 'Producción', 'modulo' => 'Bitácoras de medición SGM', 'modo' => 'diagnostico_solo_lectura',
            'fecha_corte' => $ahora->format('Y-m-d'),
            'horarios_programados' => ['lunes, miércoles y viernes 08:45', 'lunes, miércoles y viernes 12:45'],
            'totales' => $plan['totales'], 'avisos_escritos' => 0, 'telegram_enviados' => 0,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    if (!in_array($ahora->format('N'), ['1', '3', '5'], true) || !in_array($ahora->format('H:i'), $horarios, true)) {
        echo json_encode(['entorno' => 'Producción', 'modulo' => 'Bitácoras de medición SGM', 'modo' => 'fuera_de_horario'], JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    $resultado = entregarBitacorasSgmProd($plan['destinatarios'], $ahora, $ahora->format('Hi'));
    echo json_encode(['entorno' => 'Producción', 'modulo' => 'Bitácoras de medición SGM', 'modo' => 'programado',
        'fecha' => $ahora->format('Y-m-d'), 'turno' => $ahora->format('Hi')] + $resultado,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
    exit($resultado['telegram_fallidos_o_inciertos'] > 0 ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, 'No se completó el aviso de Bitácoras SGM: ' . $error::class . PHP_EOL);
    exit(1);
}
