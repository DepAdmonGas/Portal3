<?php

declare(strict_types=1);

use App\Core\Database;
use App\Models\MultiestacionUsuario;
use App\Models\Operativo\TokenTelegram;
use App\Models\Usuario;
use App\Services\ModuloDptoOperativoService;
use App\Services\ModuleStationService;
use App\Services\TelegramService;
use Illuminate\Database\Capsule\Manager as DB;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Disponible únicamente por consola.');
}

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable($root)->safeLoad();

function planClientesMesProd(DateTimeImmutable $ahora): array
{
    $configModulo = ModuleStationService::getConfig('corte-diario');
    if ($configModulo === null) throw new RuntimeException('El módulo de Corte Diario/Clientes no está habilitado en Portal3.');
    $estacionesModulo = array_fill_keys(array_map('intval', $configModulo['estaciones_soportadas'] ?? []), true);
    if ($estacionesModulo === []) throw new RuntimeException('El módulo no tiene estaciones soportadas configuradas.');
    $nombresElegibles = ['palo solo', 'interlomas', 'san agustin', 'gasomira', 'valle de guadalupe', 'esmegas', 'xochimilco', 'bosque real'];
    $inicioMesActual = $ahora->modify('first day of this month');
    $yearActual = (int) $inicioMesActual->format('Y');
    $mesActual = (int) $inicioMesActual->format('n');
    $meses = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    $catalogo = DB::table('tb_estaciones')->orderBy('numlista')->orderBy('id')->pluck('nombre', 'id')->all();
    $destinatarios = [];
    $totales = ['usuarios_con_acceso' => 0, 'puestos_fuera_de_alcance' => 0, 'multiestacion_excluidos' => 0,
        'estaciones_fuera_de_alcance' => 0, 'usuarios_con_periodos_pendientes' => 0, 'periodos_pendientes' => 0,
        'periodos_finalizados' => 0, 'telegram_posible' => 0];

    foreach (Usuario::query()->where('estatus', 0)->select(['id', 'id_gas', 'id_puesto'])->lazyById(200) as $usuario) {
        $permiso = ModuloDptoOperativoService::getPermiso((int) $usuario->id, 'corporativo');
        if ((int) ($permiso['leer'] ?? 0) !== 1) continue;
        if (!in_array((int) ($usuario->id_puesto ?? 0), [6, 7], true)) { $totales['puestos_fuera_de_alcance']++; continue; }
        if (MultiestacionUsuario::query()->where('id_usuario', (int) $usuario->id)->where('activo', true)->exists()) {
            $totales['multiestacion_excluidos']++;
            continue;
        }
        $estacionId = (int) ($usuario->id_gas ?? 0);
        if ($estacionId <= 0 || !isset($catalogo[$estacionId]) || !isset($estacionesModulo[$estacionId])) {
            $totales['estaciones_fuera_de_alcance']++;
            continue;
        }
        $nombreClave = strtolower(trim(strtr((string) $catalogo[$estacionId], ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', 'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ü' => 'u', 'Ñ' => 'n'])));
        if ($estacionId === 8 || $nombreClave === 'comodines' || !in_array($nombreClave, $nombresElegibles, true)) {
            $totales['estaciones_fuera_de_alcance']++;
            continue;
        }
        $totales['usuarios_con_acceso']++;
        $periodos = DB::table('op_corte_mes as m')
            ->join('op_corte_year as y', 'y.id', '=', 'm.id_year')
            ->where('y.id_estacion', $estacionId)
            ->whereBetween('y.year', [$yearActual - 1, $yearActual])
            ->where(function ($query) use ($yearActual, $mesActual): void {
                $query->where('y.year', '<', $yearActual)
                    ->orWhere(function ($actual) use ($yearActual, $mesActual): void {
                        $actual->where('y.year', '=', $yearActual)->where('m.mes', '<', $mesActual);
                    });
            })
            ->orderByDesc('y.year')->orderByDesc('m.mes')->get(['m.id', 'm.mes', 'y.year']);
        if ($periodos->isEmpty()) continue;
        $idsMes = $periodos->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $finalizados = DB::table('op_consumos_pagos_resumen_finalizar')->whereIn('id_mes', $idsMes)
            ->pluck('id_mes')->map(static fn ($id): int => (int) $id)->all();
        $finalizadosSet = array_fill_keys($finalizados, true);
        $pendientes = [];
        foreach ($periodos as $periodo) {
            if (isset($finalizadosSet[(int) $periodo->id])) { $totales['periodos_finalizados']++; continue; }
            $mes = (int) $periodo->mes; $year = (int) $periodo->year;
            $pendientes[] = ['mes' => $mes, 'year' => $year, 'texto' => $meses[$mes] . ' de ' . $year,
                'url' => 'https://portal3.admongas.com.mx/departamento-operativo/clientes-mes/' . $year . '/' . $mes];
        }
        if ($pendientes === []) continue;
        $binding = TokenTelegram::verifiedBindingForUser((int) $usuario->id);
        $chatValido = $binding !== null && $binding->isVerified() && (int) $binding->chat_id > 0;
        if ($chatValido) $totales['telegram_posible']++;
        $totales['usuarios_con_periodos_pendientes']++;
        $totales['periodos_pendientes'] += count($pendientes);
        $lineas = array_map(static fn (array $pendiente): string => '• ' . ucfirst($pendiente['texto']), $pendientes);
        $mensaje = '👥 Recordatorio · Resumen de Clientes' . "\n"
            . '⛽ Estación: ' . $catalogo[$estacionId] . "\n"
            . '📋 Periodos pendientes por finalizar (' . count($pendientes) . '):' . "\n"
            . implode("\n", $lineas) . "\n\n"
            . 'No olvides revisar y finalizar cada Resumen de Clientes pendiente en Portal3.' . "\n\n"
            . '📲 Abrir Resumen de Clientes: ' . $pendientes[0]['url'];
        $periodosClave = implode(',', array_map(static fn (array $item): string => $item['year'] . '-' . str_pad((string) $item['mes'], 2, '0', STR_PAD_LEFT), $pendientes));
        $destinatarios[] = ['usuario_id' => (int) $usuario->id, 'estacion_id' => $estacionId,
            'periodo' => $inicioMesActual->format('Y-m'), 'periodos_pendientes' => $periodosClave,
            'titulo' => 'Recordatorio: finalizar ' . count($pendientes) . ' periodo(s) pendiente(s) de Clientes',
            'chat_id' => $chatValido ? (int) $binding->chat_id : null, 'mensaje' => $mensaje];
    }
    return ['periodo_hasta' => $inicioMesActual->modify('-1 month')->format('Y-m'), 'totales' => $totales, 'destinatarios' => $destinatarios];
}

function mensajeTelegramClientesMesProd(string $mensaje): string
{
    $mensaje = htmlspecialchars($mensaje, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if (strlen($mensaje) <= 3900) return $mensaje;
    $corte = mb_strcut($mensaje, 0, 3550, 'UTF-8');
    $salto = strrpos($corte, "\n");
    if ($salto !== false) $corte = substr($corte, 0, $salto);
    return $corte . "\n\n📲 La lista completa está en la campana de Portal3.";
}

function entregarClientesMesProd(array $destinatarios, DateTimeImmutable $ahora): array
{
    $directorio = (string) getenv('STATE_DIRECTORY');
    if ($directorio !== '/var/lib/portal3-avisos-clientes-mes-prod' || !is_dir($directorio) || !is_writable($directorio)) {
        throw new RuntimeException('Falta el directorio privado de estado del servicio.');
    }
    $archivo = $directorio . '/telegram-' . $ahora->format('Y-m-d') . '.log';
    $stream = fopen($archivo, 'c+');
    if (!$stream || !flock($stream, LOCK_EX)) throw new RuntimeException('No se pudo reservar el estado anti duplicados de Telegram.');
    @chmod($archivo, 0600);
    $reservados = [];
    while (($linea = fgets($stream)) !== false) {
        $key = trim($linea);
        if (preg_match('/^[1-9]\d*:[a-z0-9]+$/D', $key) !== 1) throw new RuntimeException('El estado Telegram requiere revisión.');
        $reservados[$key] = true;
    }
    $token = preg_replace('/^bot(?=\d+:)/i', '', trim(telegramBotToken()));
    if (!is_string($token) || !preg_match('/^\d+:[A-Za-z0-9_-]+$/D', $token) || !function_exists('curl_init')) {
        throw new RuntimeException('No está disponible el perfil Telegram DEV o PHP cURL.');
    }
    $telegram = new TelegramService($token);
    $filas = []; $enviados = 0; $omitidos = 0; $fallidos = 0;
    foreach ($destinatarios as $aviso) {
        $id = (int) $aviso['usuario_id'];
        $turno = $ahora->format('Hi');
        $filas[] = ['usuario_id' => $id, 'estacion_id' => (int) $aviso['estacion_id'], 'fuente' => 'clientes_mes',
            'evento_clave' => $aviso['periodo'] . '|' . $ahora->format('Y-m-d') . '|' . $turno . '|' . $id . '|' . substr(sha1($aviso['periodos_pendientes']), 0, 12),
            'titulo' => $aviso['titulo'], 'mensaje' => $aviso['mensaje'], 'creado_en' => $ahora->format('Y-m-d H:i:s')];
        $key = $id . ':' . $turno;
        if ($aviso['chat_id'] === null || isset($reservados[$key])) { $omitidos++; continue; }
        fseek($stream, 0, SEEK_END);
        $linea = $key . "\n";
        if (fwrite($stream, $linea) !== strlen($linea) || !fflush($stream) || !fsync($stream)) {
            throw new RuntimeException('No se pudo guardar la reserva anti duplicados.');
        }
        $reservados[$key] = true;
        try {
            if ($telegram->sendMessage((int) $aviso['chat_id'], mensajeTelegramClientesMesProd($aviso['mensaje']))) $enviados++; else $fallidos++;
        } catch (Throwable $error) {
            $fallidos++;
            error_log('Telegram Clientes Portal3 producción: ' . $error->getMessage());
        }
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
        || (!$dryRun && getenv('PORTAL3_CLIENTES_MES_PROGRAMADO') !== '1')) {
        throw new RuntimeException('El servicio de Clientes requiere Portal3 producción y perfil Telegram DEV.');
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
    $plan = planClientesMesProd($ahora);
    $horarios = ['08:30', '14:30'];
    if ($dryRun) {
        echo json_encode(['entorno' => 'Producción', 'modulo' => 'Resumen Clientes', 'modo' => 'diagnostico_solo_lectura',
            'periodo_hasta' => $plan['periodo_hasta'], 'ventana' => 'Días 1, 2 y 3 de cada mes; incluye año actual y anterior hasta el mes anterior',
            'horarios_programados' => ['días 1, 2 y 3: 08:30', 'días 1, 2 y 3: 14:30'], 'totales' => $plan['totales'],
            'avisos_escritos' => 0, 'telegram_enviados' => 0], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    if ((int) $ahora->format('j') > 3 || !in_array($ahora->format('H:i'), $horarios, true)) {
        echo json_encode(['entorno' => 'Producción', 'modulo' => 'Resumen Clientes', 'modo' => 'fuera_de_ventana'], JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    $resultado = entregarClientesMesProd($plan['destinatarios'], $ahora);
    echo json_encode(['entorno' => 'Producción', 'modulo' => 'Resumen Clientes', 'modo' => 'programado',
        'periodo_hasta' => $plan['periodo_hasta'], 'destinatarios' => count($plan['destinatarios'])] + $resultado,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
    exit($resultado['telegram_fallidos_o_inciertos'] > 0 ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, 'No se completó el aviso de Clientes: ' . $error::class . PHP_EOL);
    exit(1);
}
