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
    exit("Disponible únicamente por consola.\n");
}

function planRecordatorioReporteCreDemo(DateTimeImmutable $ahora, ?int $usuarioObjetivo, ?int $chatPrueba): array
{
    $config = ModuleStationService::getConfig('sasisopa');
    if ($config === null || ($config['tipo_departamento'] ?? '') === 'localidades') {
        throw new RuntimeException('No se pudo confirmar el catálogo de estaciones SASISOPA en Demo.');
    }
    $estaciones = DB::table('tb_estaciones')->whereIn('id', $config['estaciones_soportadas'])
        ->get(['id', 'nombre', 'producto_uno', 'producto_dos', 'producto_tres'])->keyBy('id')->all();
    $usuarios = Usuario::query()->where('estatus', 0)->select(['id', 'id_puesto', 'id_gas']);
    if ($usuarioObjetivo !== null) $usuarios->whereKey($usuarioObjetivo);

    $resultado = ['destinatarios' => [], 'multiestacion_excluidos' => 0, 'registrados_hoy' => 0,
        'sin_estacion_sasisopa' => 0, 'telegram_posible' => 0];
    $mes = ReporteCreMes::query()->where('year', (int) $ahora->format('Y'))->where('mes', (int) $ahora->format('n'));

    foreach ($usuarios->lazyById(200) as $usuario) {
        $idUsuario = (int) $usuario->id;
        if (!ModuloService::puedeLeerModulo($idUsuario, 'sasisopa')) continue;
        if (MultiestacionService::getConfig($usuario) !== null) {
            $resultado['multiestacion_excluidos']++;
            continue;
        }
        $estacionId = (int) ($usuario->id_gas ?? 0);
        if ($estacionId <= 0 || !isset($estaciones[$estacionId])) {
            $resultado['sin_estacion_sasisopa']++;
            continue;
        }
        $estacion = $estaciones[$estacionId];
        $productosEsperados = array_values(array_filter(array_map(
            static fn (string $campo): string => trim((string) ($estacion->{$campo} ?? '')),
            ['producto_uno', 'producto_dos', 'producto_tres']
        )));
        if ($productosEsperados === []) {
            $resultado['sin_estacion_sasisopa']++;
            continue;
        }
        $reporteMes = (clone $mes)->where('id_estacion', $estacionId)->first();
        $productosGuardados = $reporteMes === null ? [] : ReporteCreProducto::query()
            ->where('id_re_mes', (int) $reporteMes->id)
            ->whereDate('fecha', $ahora->format('Y-m-d'))
            ->pluck('producto')->map(static fn ($nombre): string => trim((string) $nombre))->all();
        $productosFaltantes = array_values(array_diff($productosEsperados, $productosGuardados));
        if ($productosFaltantes === []) {
            $resultado['registrados_hoy']++;
            continue;
        }

        $binding = $chatPrueba === null
            ? TokenTelegram::verifiedBindingForUser($idUsuario)
            : TokenTelegram::forUser($idUsuario)->orderByDesc('id')->first();
        $chatValido = $binding !== null && $binding->isVerified() && (int) $binding->chat_id > 0
            && ($chatPrueba === null || (int) $binding->chat_id === $chatPrueba);
        if ($chatValido) $resultado['telegram_posible']++;

        $fechaLarga = $ahora->format('d/m/Y');
        $listaProductos = count($productosFaltantes) <= 1
            ? (string) ($productosFaltantes[0] ?? '')
            : implode(', ', array_slice($productosFaltantes, 0, -1)) . ' y ' . (string) end($productosFaltantes);
        $mensaje = "📊 Reporte Estadístico de la CRE\n"
            . '📅 Registro pendiente: ' . $fechaLarga . "\n\n"
            . '⛽ Estación: ' . (string) $estacion->nombre . "\n"
            . '📝 Pendiente de capturar: ' . $listaProductos . ".\n\n"
            . 'Recuerda completar el registro diario de operación de hoy en Portal3.'
            . "\n\n🔗 Abrir reporte diario: https://demo.admongas.com.mx/sasisopa/reporte-diario/"
            . $ahora->format('n') . '/' . $ahora->format('Y');
        $resultado['destinatarios'][] = [
            'usuario_id' => $idUsuario,
            'estacion_id' => $estacionId,
            'estacion' => (string) $estacion->nombre,
            'titulo' => 'Recordatorio · Reporte Estadístico CRE pendiente',
            'mensaje' => $mensaje,
            'chat_id' => $chatValido ? (int) $binding->chat_id : null,
        ];
    }
    return $resultado;
}

function registrarRecordatoriosReporteCreDemo(DateTimeImmutable $ahora, array $destinatarios, bool $prueba, string $turno): int
{
    $fecha = $ahora->format('Y-m-d');
    $evento = $fecha . '|' . $turno . ($prueba ? '|prueba' : '');
    $prefijo = $prueba ? "🧪 Prueba manual · Demo\n\n" : '';
    $filas = array_map(static fn (array $aviso): array => [
        'usuario_id' => $aviso['usuario_id'],
        'estacion_id' => $aviso['estacion_id'],
        'fuente' => 'reporte_diario_cre',
        'evento_clave' => $evento . '|' . $aviso['usuario_id'],
        'titulo' => ($prueba ? 'PRUEBA · ' : '') . $aviso['titulo'],
        'mensaje' => $prefijo . $aviso['mensaje'],
        'creado_en' => $ahora->format('Y-m-d H:i:s'),
    ], $destinatarios);
    $insertadas = 0;
    foreach (array_chunk($filas, 100) as $lote) {
        $insertadas += DB::table('portal3_notificaciones')->insertOrIgnore($lote);
    }
    return $insertadas;
}

function enviarTelegramReporteCreDemo(array $destinatarios, DateTimeImmutable $ahora, string $turno, bool $prueba): array
{
    $directory = (string) getenv('STATE_DIRECTORY');
    if ($directory !== '/var/lib/portal3-avisos-reporte-cre-demo' || !is_dir($directory) || !is_writable($directory)) {
        throw new RuntimeException('Falta el directorio privado de estado del servicio Demo.');
    }
    $file = $directory . '/telegram-' . ($prueba ? 'prueba-' : '') . $ahora->format('Y-m-d') . '-' . $turno . '.log';
    $stream = fopen($file, 'c+');
    if (!$stream || !flock($stream, LOCK_EX)) throw new RuntimeException('No se pudo reservar el estado anti duplicados de Telegram.');
    @chmod($file, 0600);
    $reservados = [];
    rewind($stream);
    while (($line = fgets($stream)) !== false) {
        if (preg_match('/^[1-9]\d*\n?$/D', $line) !== 1) throw new RuntimeException('El estado anti duplicados requiere revisión.');
        $reservados[(int) trim($line)] = true;
    }
    $telegram = new TelegramService();
    $enviados = $omitidos = $fallidos = 0;
    foreach ($destinatarios as $aviso) {
        $id = (int) $aviso['usuario_id'];
        if ($aviso['chat_id'] === null || isset($reservados[$id])) { $omitidos++; continue; }
        fseek($stream, 0, SEEK_END);
        $line = $id . "\n";
        if (fwrite($stream, $line) !== strlen($line) || !fflush($stream) || !fsync($stream)) {
            throw new RuntimeException('No se pudo guardar la reserva anti duplicados de Telegram.');
        }
        $reservados[$id] = true;
        if ($telegram->sendMessage((int) $aviso['chat_id'], htmlspecialchars($aviso['mensaje'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))) {
            $enviados++;
        } else {
            $fallidos++;
        }
    }
    flock($stream, LOCK_UN);
    fclose($stream);
    return ['telegram_enviados' => $enviados, 'telegram_omitidos_sin_vinculo_o_ya_enviados' => $omitidos,
        'telegram_fallidos_o_inciertos' => $fallidos];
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
    $ahora = new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City'));
    $turno = (int) $ahora->format('G') < 12 ? '0915' : '1515';
    $chatRaw = getenv('PORTAL3_REPORTE_CRE_CHAT_PRUEBA');
    $chat = $chatRaw === false ? null : filter_var($chatRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($chatRaw !== false && ($chat === false || getenv('TELEGRAM_BOT_PROFILE') !== 'DEMO')) {
        throw new RuntimeException('El chat de prueba requiere un ID válido y el bot DEMO.');
    }
    $usuarioRaw = getenv('PORTAL3_REPORTE_CRE_PRUEBA_USUARIO');
    $loteRaw = getenv('PORTAL3_REPORTE_CRE_PRUEBA_LOTE');
    $programado = getenv('PORTAL3_REPORTE_CRE_PROGRAMADO') === '1';
    $usuario = $usuarioRaw === false ? null : filter_var($usuarioRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $lote = $loteRaw === false ? null : filter_var($loteRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (($usuarioRaw !== false && ($usuario === false || $programado))
        || ($loteRaw !== false && ($chat === null || $lote === false || $usuarioRaw !== false || $programado))) {
        throw new RuntimeException('Modo de prueba inválido: lote requiere chat compartido, cantidad válida y no combinar otros modos.');
    }
    $plan = planRecordatorioReporteCreDemo($ahora, $usuario === false ? null : $usuario, $chat);
    if ($usuarioRaw !== false && $plan['destinatarios'] === []) {
        throw new RuntimeException('La cuenta es multiestación, no tiene acceso SASISOPA, no tiene estación válida o ya registró el reporte de hoy.');
    }
    if ($loteRaw !== false && count($plan['destinatarios']) !== $lote) {
        throw new RuntimeException('Cambió el número de destinatarios: se esperaban ' . (int) $lote
            . ' y hay ' . count($plan['destinatarios']) . '. No se envió el lote.');
    }
    if ($programado || $usuarioRaw !== false || $loteRaw !== false) {
        $prueba = !$programado;
        foreach ($plan['destinatarios'] as $i => $aviso) {
            if ($prueba) $plan['destinatarios'][$i]['mensaje'] = "🧪 Prueba manual · Demo\n\n" . $aviso['mensaje'];
        }
        $campana = registrarRecordatoriosReporteCreDemo($ahora, $plan['destinatarios'], $prueba, $turno);
        $telegram = enviarTelegramReporteCreDemo($plan['destinatarios'], $ahora, $turno, $prueba);
        $resultado = ['entorno' => 'Demo', 'modo' => $programado ? 'programado' : ($loteRaw !== false ? 'prueba_manual_lote' : 'prueba_manual_usuario'),
            'fecha' => $ahora->format('Y-m-d'), 'turno' => $turno, 'usuarios_previstos' => count($plan['destinatarios']),
            'usuarios_multiestacion_excluidos' => $plan['multiestacion_excluidos'], 'registrados_hoy' => $plan['registrados_hoy'],
            'avisos_nuevos_en_portal3' => $campana] + $telegram;
    } else {
        $resultado = ['entorno' => 'Demo', 'modulo' => 'SASISOPA', 'modo' => 'solo_lectura_sin_envios',
            'fecha_corte' => $ahora->format('Y-m-d'), 'usuarios_personales_sin_registro_hoy' => count($plan['destinatarios']),
            'usuarios_multiestacion_excluidos' => $plan['multiestacion_excluidos'], 'usuarios_que_ya_registraron_hoy' => $plan['registrados_hoy'],
            'usuarios_sin_estacion_sasisopa' => $plan['sin_estacion_sasisopa'],
            'usuarios_con_telegram_posible' => $plan['telegram_posible'],
            'usuarios_con_aviso' => array_column($plan['destinatarios'], 'usuario_id'),
            'vistas_previas' => array_map(static fn (array $aviso): array => ['usuario_id' => $aviso['usuario_id'],
                'estacion' => $aviso['estacion'], 'mensaje' => $aviso['mensaje']], array_slice($plan['destinatarios'], 0, 5))];
    }
    echo json_encode($resultado, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'No se completó la ejecución: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
