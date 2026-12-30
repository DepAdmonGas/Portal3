<?php

declare(strict_types=1);

use App\Core\Database;
use App\Models\Operativo\TokenTelegram;
use App\Models\Sasisopa\RequisitosLegalesCalendario;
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

function fechaLegalProd(?string $raw): ?DateTimeImmutable
{
    if ($raw === null || $raw === '' || $raw === '0000-00-00') return null;
    $fechaRaw = substr($raw, 0, 10);
    $fecha = DateTimeImmutable::createFromFormat('!Y-m-d', $fechaRaw, new DateTimeZone('America/Mexico_City'));
    return $fecha !== false && $fecha->format('Y-m-d') === $fechaRaw ? $fecha : null;
}

function estacionesLegalesProd(object $usuario, array $estaciones): array
{
    $multi = MultiestacionService::getConfig($usuario);
    if ($multi === null) {
        $id = (int) ($usuario->id_gas ?? 0);
        return isset($estaciones[$id]) ? [$id => $estaciones[$id]] : [];
    }
    $permitidas = $multi['estaciones'] ?? null;
    return $permitidas === null ? $estaciones : array_intersect_key($estaciones, array_fill_keys(array_map('intval', $permitidas), true));
}

function requisitosPorEstacionProd(int $estacionId, DateTimeImmutable $hoy): array
{
    $limite = $hoy->modify('+30 days');
    $registros = RequisitosLegalesCalendario::query()->with(['requisito', 'matrizReciente'])
        ->where('id_estacion', $estacionId)->where('estado', 1)
        ->whereHas('requisito', static fn ($query) => $query->where('sgm', 0))
        ->orderBy('nivel_gobierno')->orderBy('id')->get();
    $vencidos = []; $proximos = [];
    foreach ($registros as $calendario) {
        if (in_array(trim((string) $calendario->vigencia), ['Permanente', 'Cuando se realice cambio'], true)) continue;
        $matriz = $calendario->matrizReciente;
        $vence = fechaLegalProd($matriz?->getRawOriginal('fecha_vencimiento'));
        if ($vence === null) continue;
        $item = ['nivel' => (string) $calendario->nivel_gobierno,
            'dependencia' => trim((string) ($calendario->requisito?->dependencia ?? '')) ?: 'S/I',
            'permiso' => trim((string) ($calendario->requisito?->permiso ?? '')) ?: 'S/I', 'fecha' => $vence->format('d/m/Y')];
        if ($vence < $hoy) $vencidos[] = $item; elseif ($vence <= $limite) $proximos[] = $item;
    }
    return ['vencidos' => $vencidos, 'proximos' => $proximos];
}

function detalleLegalProd(array $alertas): string
{
    $lineas = [];
    if ($alertas['vencidos'] !== []) {
        $lineas[] = '🔴 Permisos vencidos (' . count($alertas['vencidos']) . '). Gestiona su renovación:';
        foreach ($alertas['vencidos'] as $item) $lineas[] = '• ' . $item['nivel'] . ' · ' . $item['dependencia'] . ' · ' . $item['permiso'] . ' · venció ' . $item['fecha'];
    }
    if ($alertas['proximos'] !== []) {
        if ($lineas !== []) $lineas[] = '';
        $lineas[] = '🟠 Próximos a vencer en 30 días (' . count($alertas['proximos']) . '). Programa su renovación:';
        foreach ($alertas['proximos'] as $item) $lineas[] = '• ' . $item['nivel'] . ' · ' . $item['dependencia'] . ' · ' . $item['permiso'] . ' · vence ' . $item['fecha'];
    }
    return implode("\n", $lineas);
}

function planLegalSasisopaProd(DateTimeImmutable $ahora): array
{
    $config = ModuleStationService::getConfig('sasisopa');
    if ($config === null || ($config['tipo_departamento'] ?? '') === 'localidades') throw new RuntimeException('No se confirmó el catálogo SASISOPA de Portal3.');
    $ids = array_values(array_unique(array_filter(array_map('intval', $config['estaciones_soportadas'] ?? []), static fn (int $id): bool => $id > 0)));
    if ($ids === []) throw new RuntimeException('La configuración SASISOPA no tiene estaciones soportadas.');
    $estaciones = DB::table('tb_estaciones')->whereIn('id', $ids)->orderBy('numlista')->orderBy('id')->pluck('nombre', 'id')->all();
    $destinatarios = [];
    $totales = ['usuarios_personales' => 0, 'usuarios_multiestacion' => 0, 'permisos_vencidos' => 0,
        'permisos_proximos_a_vencer' => 0, 'telegram_posible' => 0];
    foreach (Usuario::query()->where('estatus', 0)->select(['id', 'id_puesto', 'id_gas'])->lazyById(200) as $usuario) {
        $usuarioId = (int) $usuario->id;
        if (!ModuloService::puedeLeerModulo($usuarioId, 'sasisopa')) continue;
        $alcance = estacionesLegalesProd($usuario, $estaciones);
        if ($alcance === []) continue;
        $multi = MultiestacionService::getConfig($usuario) !== null;
        $porEstacion = [];
        foreach ($alcance as $estacionId => $nombre) {
            $alertas = requisitosPorEstacionProd((int) $estacionId, $ahora->setTime(0, 0));
            if ($alertas['vencidos'] !== [] || $alertas['proximos'] !== []) $porEstacion[(int) $estacionId] = ['estacion' => (string) $nombre] + $alertas;
        }
        if ($porEstacion === []) continue;
        $totales[$multi ? 'usuarios_multiestacion' : 'usuarios_personales']++;
        foreach ($porEstacion as $datos) {
            $totales['permisos_vencidos'] += count($datos['vencidos']);
            $totales['permisos_proximos_a_vencer'] += count($datos['proximos']);
        }
        $binding = TokenTelegram::verifiedBindingForUser($usuarioId);
        $chatValido = $binding !== null && $binding->isVerified() && (int) $binding->chat_id > 0;
        if ($chatValido) $totales['telegram_posible']++;
        $lineas = [];
        foreach ($porEstacion as $datos) $lineas[] = '⛽ ' . $datos['estacion'] . "\n" . detalleLegalProd($datos);
        $nombre = $multi ? 'resumen multiestación' : (string) reset($porEstacion)['estacion'];
        $mensaje = '⚖️ Requisitos legales SASISOPA · ' . $nombre . "\n📅 Corte: " . $ahora->format('d/m/Y')
            . "\n\n" . implode("\n\n", $lineas)
            . "\n\n📲 Consultar y gestionar: https://portal3.admongas.com.mx/sasisopa/requisitos-legales";
        $destinatarios[] = ['usuario_id' => $usuarioId, 'estacion_id' => (int) array_key_first($porEstacion),
            'titulo' => 'Requisitos legales SASISOPA: permisos vencidos o por vencer', 'mensaje' => $mensaje,
            'chat_id' => $chatValido ? (int) $binding->chat_id : null];
    }
    return ['totales' => $totales, 'destinatarios' => $destinatarios];
}

function legalTelegramMessageProd(string $mensaje): string
{
    $mensaje = htmlspecialchars($mensaje, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if (strlen($mensaje) <= 3900) return $mensaje;
    $corte = mb_strcut($mensaje, 0, 3650, 'UTF-8');
    $salto = strrpos($corte, "\n");
    if ($salto !== false) $corte = substr($corte, 0, $salto);
    return $corte . "\n\n📲 La lista completa está en la campana de Portal3.";
}

function entregarLegalSasisopaProd(array $destinatarios, DateTimeImmutable $ahora, string $turno): array
{
    if ($destinatarios === []) return ['avisos_nuevos_en_portal3' => 0, 'telegram_enviados' => 0,
        'telegram_omitidos_sin_vinculo_o_ya_enviados' => 0, 'telegram_fallidos_o_inciertos' => 0];
    $directorio = (string) getenv('STATE_DIRECTORY');
    if ($directorio !== '/var/lib/portal3-avisos-requisitos-legales-sasisopa-prod' || !is_dir($directorio) || !is_writable($directorio)) {
        throw new RuntimeException('Falta el directorio privado de estado del servicio.');
    }
    $stream = fopen($directorio . '/telegram-' . $ahora->format('Y-m-d') . '.log', 'c+');
    if (!$stream || !flock($stream, LOCK_EX)) throw new RuntimeException('No se pudo reservar el estado anti duplicados de Telegram.');
    @chmod(stream_get_meta_data($stream)['uri'], 0600);
    $reservados = [];
    rewind($stream);
    while (($linea = fgets($stream)) !== false) {
        if (preg_match('/^[1-9]\d*\n?$/D', $linea) !== 1) throw new RuntimeException('El archivo de estado Telegram requiere revisión.');
        $reservados[(int) trim($linea)] = true;
    }
    $token = preg_replace('/^bot(?=\d+:)/i', '', trim(telegramBotToken()));
    if (!is_string($token) || !preg_match('/^\d+:[A-Za-z0-9_-]+$/D', $token) || !function_exists('curl_init')) {
        throw new RuntimeException('No está disponible el perfil Telegram DEV o PHP cURL.');
    }
    $telegram = new TelegramService($token);
    $evento = $ahora->format('Y-m-d') . '|' . $turno;
    $filas = array_map(static fn (array $aviso): array => ['usuario_id' => $aviso['usuario_id'],
        'estacion_id' => $aviso['estacion_id'], 'fuente' => 'requisitos_legales_sasisopa', 'evento_clave' => $evento,
        'titulo' => $aviso['titulo'], 'mensaje' => $aviso['mensaje'], 'creado_en' => $ahora->format('Y-m-d H:i:s')], $destinatarios);
    $campana = DB::connection()->transaction(static function () use ($filas): int {
        $total = 0;
        foreach (array_chunk($filas, 100) as $lote) $total += DB::table('portal3_notificaciones')->insertOrIgnore($lote);
        return $total;
    });
    $enviados = $omitidos = $fallidos = 0;
    foreach ($destinatarios as $aviso) {
        $id = (int) $aviso['usuario_id'];
        if ($aviso['chat_id'] === null || isset($reservados[$id])) { $omitidos++; continue; }
        fseek($stream, 0, SEEK_END);
        $linea = $id . "\n";
        if (fwrite($stream, $linea) !== strlen($linea) || !fflush($stream) || !fsync($stream)) throw new RuntimeException('No se pudo guardar la reserva anti duplicados.');
        $reservados[$id] = true;
        if ($telegram->sendMessage((int) $aviso['chat_id'], legalTelegramMessageProd($aviso['mensaje']))) $enviados++; else $fallidos++;
    }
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
        || (!$dryRun && getenv('PORTAL3_REQUISITOS_LEGALES_PROGRAMADO') !== '1')) {
        throw new RuntimeException('El servicio requiere Portal3 producción y perfil Telegram DEV.');
    }
    Database::initialize();
    if ((string) (DB::connection()->selectOne('SELECT DATABASE() AS nombre')->nombre ?? '') !== 'admongas_portal') {
        throw new RuntimeException('La conexión activa no corresponde a la base Portal3 de producción.');
    }
    $token = preg_replace('/^bot(?=\d+:)/i', '', trim(telegramBotToken()));
    if (!is_string($token) || !preg_match('/^\d+:[A-Za-z0-9_-]+$/D', $token)) throw new RuntimeException('No hay una credencial Telegram válida para el perfil configurado.');
    $ahora = new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City'));
    $plan = planLegalSasisopaProd($ahora);
    $turno = (int) $ahora->format('G') < 12 ? '0900' : '1500';
    if ($dryRun) {
        echo json_encode(['entorno' => 'Producción', 'modulo' => 'Requisitos legales SASISOPA', 'modo' => 'diagnostico_solo_lectura',
            'fecha_corte' => $ahora->format('Y-m-d'), 'horarios_programados' => ['lunes, miércoles y viernes 09:00', 'lunes, miércoles y viernes 15:00'],
            'totales' => $plan['totales'], 'avisos_escritos' => 0, 'telegram_enviados' => 0],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    if (!in_array($ahora->format('N'), ['1', '3', '5'], true) || !in_array($ahora->format('H:i'), ['09:00', '15:00'], true)) {
        echo json_encode(['entorno' => 'Producción', 'modulo' => 'Requisitos legales SASISOPA', 'modo' => 'fuera_de_horario'], JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    $resultado = entregarLegalSasisopaProd($plan['destinatarios'], $ahora, $turno);
    echo json_encode(['entorno' => 'Producción', 'modulo' => 'Requisitos legales SASISOPA', 'modo' => 'programado',
        'fecha' => $ahora->format('Y-m-d'), 'turno' => $turno, 'usuarios_previstos' => count($plan['destinatarios']), 'totales' => $plan['totales']] + $resultado,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
    exit($resultado['telegram_fallidos_o_inciertos'] > 0 ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, 'No se completó el aviso de Requisitos Legales SASISOPA: ' . $error::class . PHP_EOL);
    exit(1);
}
