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

function aceitesMesProdPlan(DateTimeImmutable $ahora): array
{
    $configModulo = ModuleStationService::getConfig('corte-diario');
    if ($configModulo === null) throw new RuntimeException('El módulo de Corte Diario/Aceites no está habilitado en Portal3.');
    $estacionesModulo = array_fill_keys(array_map('intval', $configModulo['estaciones_soportadas'] ?? []), true);
    if ($estacionesModulo === []) throw new RuntimeException('El módulo no tiene estaciones soportadas configuradas.');

    $nombresElegibles = ['palo solo', 'interlomas', 'san agustin', 'gasomira', 'valle de guadalupe', 'esmegas', 'xochimilco', 'bosque real'];
    $inicioMesActual = $ahora->modify('first day of this month');
    $yearActual = (int) $inicioMesActual->format('Y');
    $mesActual = (int) $inicioMesActual->format('n');
    $meses = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    $catalogo = DB::table('tb_estaciones')->orderBy('numlista')->orderBy('id')->pluck('nombre', 'id')->all();
    $destinatarios = [];
    $totales = [
        'usuarios_con_acceso' => 0,
        'puestos_fuera_de_alcance' => 0,
        'multiestacion_excluidos' => 0,
        'estaciones_fuera_de_alcance' => 0,
        'usuarios_con_periodos_pendientes' => 0,
        'periodos_pendientes' => 0,
        'periodos_finalizados' => 0,
        'telegram_vinculado' => 0,
    ];

    foreach (Usuario::query()->where('estatus', 0)->select(['id', 'id_gas', 'id_puesto'])->lazyById(200) as $usuario) {
        $permiso = ModuloDptoOperativoService::getPermiso((int) $usuario->id, 'corporativo');
        if ((int) ($permiso['leer'] ?? 0) !== 1) continue;
        if (!in_array((int) ($usuario->id_puesto ?? 0), [6, 7], true)) {
            $totales['puestos_fuera_de_alcance']++;
            continue;
        }
        if (MultiestacionUsuario::query()->where('id_usuario', (int) $usuario->id)->where('activo', true)->exists()) {
            $totales['multiestacion_excluidos']++;
            continue;
        }
        $estacionId = (int) ($usuario->id_gas ?? 0);
        if ($estacionId <= 0 || !isset($catalogo[$estacionId]) || !isset($estacionesModulo[$estacionId])) {
            $totales['estaciones_fuera_de_alcance']++;
            continue;
        }
        $nombreClave = strtolower(trim(strtr((string) $catalogo[$estacionId], [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
            'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ü' => 'u', 'Ñ' => 'n',
        ])));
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
            ->orderByDesc('y.year')->orderByDesc('m.mes')
            ->get(['m.id', 'm.mes', 'y.year']);
        if ($periodos->isEmpty()) continue;

        $idsMes = $periodos->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $finalizados = DB::table('op_aceites_lubricantes_reporte_finalizar')
            ->whereIn('id_mes', $idsMes)->pluck('id_mes')->map(static fn ($id): int => (int) $id)->all();
        $finalizadosSet = array_fill_keys($finalizados, true);
        $pendientes = [];
        foreach ($periodos as $periodo) {
            if (isset($finalizadosSet[(int) $periodo->id])) {
                $totales['periodos_finalizados']++;
                continue;
            }
            $mes = (int) $periodo->mes;
            $year = (int) $periodo->year;
            $pendientes[] = [
                'mes' => $mes,
                'year' => $year,
                'texto' => $meses[$mes] . ' de ' . $year,
                'url' => 'https://portal3.admongas.com.mx/departamento-operativo/aceites-mes/' . $year . '/' . $mes,
            ];
        }
        if ($pendientes === []) continue;

        // El destino Telegram corresponde a la vinculación vigente de cada cuenta.
        // Se conserva el chat registrado por usuario, incluso si varias cuentas
        // apuntan al mismo chat durante una prueba controlada.
        $binding = TokenTelegram::forUser((int) $usuario->id)->orderByDesc('id')->first();
        $chatValido = $binding !== null && $binding->isVerified() && (int) $binding->chat_id > 0;
        if ($chatValido) $totales['telegram_vinculado']++;
        $totales['usuarios_con_periodos_pendientes']++;
        $totales['periodos_pendientes'] += count($pendientes);

        $lineas = array_map(static fn (array $pendiente): string => '• ' . ucfirst($pendiente['texto']), $pendientes);
        $mensaje = '🛢️ Recordatorio · Resumen de Aceites' . "\n"
            . '⛽ Estación: ' . $catalogo[$estacionId] . "\n"
            . '📋 Periodos pendientes por finalizar (' . count($pendientes) . '):' . "\n"
            . implode("\n", $lineas) . "\n\n"
            . 'No olvides revisar y finalizar cada Resumen de Aceites pendiente en Portal3.' . "\n\n"
            . '📲 Abrir Resumen de Aceites: ' . $pendientes[0]['url'];
        $periodosClave = implode(',', array_map(
            static fn (array $item): string => $item['year'] . '-' . str_pad((string) $item['mes'], 2, '0', STR_PAD_LEFT),
            $pendientes
        ));
        $destinatarios[] = [
            'usuario_id' => (int) $usuario->id,
            'estacion_id' => $estacionId,
            'periodo' => $inicioMesActual->format('Y-m'),
            'periodos_pendientes' => $periodosClave,
            'titulo' => 'Recordatorio: finalizar ' . count($pendientes) . ' periodo(s) pendiente(s) de Aceites',
            'chat_id' => $chatValido ? (int) $binding->chat_id : 0,
            'mensaje' => $mensaje,
        ];
    }

    return [
        'periodo_hasta' => $inicioMesActual->modify('-1 month')->format('Y-m'),
        'totales' => $totales,
        'destinatarios' => $destinatarios,
    ];
}

try {
    $opciones = getopt('', ['dry-run']);
    $dryRun = array_key_exists('dry-run', $opciones);
    $appEnv = strtolower(trim((string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: '')));
    if (!in_array($appEnv, ['prod', 'production'], true)
        || (string) ($_ENV['DB_DATABASE'] ?? '') !== 'admongas_portal'
        || getenv('TELEGRAM_BOT_PROFILE') !== 'DEV'
        || (!$dryRun && getenv('PORTAL3_ACEITES_MES_PROGRAMADO') !== '1')) {
        throw new RuntimeException('El aviso de Aceites requiere Portal3 de producción y el perfil Telegram DEV configurado.');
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
    $plan = aceitesMesProdPlan($ahora);
    $horarios = ['08:00', '14:00'];
    if ($dryRun) {
        echo json_encode([
            'entorno' => 'Producción',
            'modulo' => 'Resumen de Aceites',
            'modo' => 'diagnostico_solo_lectura',
            'periodo_hasta' => $plan['periodo_hasta'],
            'ventana' => 'Días 1, 2 y 3 de cada mes',
            'horarios_programados' => $horarios,
            'usuarios_elegibles' => count($plan['destinatarios']),
            'usuarios_con_chat_telegram_verificado' => (int) $plan['totales']['telegram_vinculado'],
            'periodos_pendientes' => (int) $plan['totales']['periodos_pendientes'],
            'avisos_escritos' => 0,
            'telegram_enviados' => 0,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    if (!in_array((int) $ahora->format('j'), [1, 2, 3], true) || !in_array($ahora->format('H:i'), $horarios, true)) {
        echo json_encode(['entorno' => 'Producción', 'modulo' => 'Resumen de Aceites', 'modo' => 'fuera_de_horario'], JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }

    $stateDir = (string) getenv('STATE_DIRECTORY');
    if ($stateDir !== '/var/lib/portal3-avisos-aceites-mes-prod' || !is_dir($stateDir) || !is_writable($stateDir)) {
        throw new RuntimeException('Falta el directorio privado de estado anti duplicados.');
    }
    $statePath = $stateDir . '/telegram-' . $ahora->format('Y-m-d') . '.log';
    $stream = fopen($statePath, 'c+');
    if (!$stream || !flock($stream, LOCK_EX)) throw new RuntimeException('No se pudo bloquear el estado anti duplicados.');
    @chmod($statePath, 0600);
    $reservados = [];
    while (($linea = fgets($stream)) !== false) {
        $key = trim($linea);
        if (preg_match('/^[1-9]\d*:[a-f0-9]{40}$/D', $key) !== 1) throw new RuntimeException('El estado anti duplicados requiere revisión.');
        $reservados[$key] = true;
    }

    $telegram = new TelegramService($token);
    $campanas = 0;
    $enviados = 0;
    $sinTelegram = 0;
    $yaReservados = 0;
    $fallidos = 0;
    $contenidoNoConfirmado = 0;
    $turno = $ahora->format('Hi');
    foreach ($plan['destinatarios'] as $aviso) {
        $evento = $aviso['periodo'] . '|' . $ahora->format('Y-m-d') . '|' . $turno . '|' . $aviso['usuario_id'] . '|' . substr(sha1($aviso['periodos_pendientes']), 0, 12);
        $insertada = DB::table('portal3_notificaciones')->insertOrIgnore([
            'usuario_id' => $aviso['usuario_id'],
            'estacion_id' => $aviso['estacion_id'],
            'fuente' => 'aceites_mes',
            'evento_clave' => $evento,
            'titulo' => $aviso['titulo'],
            'mensaje' => $aviso['mensaje'],
            'creado_en' => $ahora->format('Y-m-d H:i:s'),
        ]);
        $campanas += (int) $insertada;
        $registrado = DB::table('portal3_notificaciones')->where('usuario_id', $aviso['usuario_id'])
            ->where('fuente', 'aceites_mes')->where('evento_clave', $evento)->value('mensaje');
        if (!is_string($registrado) || $registrado !== $aviso['mensaje']) {
            $contenidoNoConfirmado++;
            continue;
        }
        if ($aviso['chat_id'] <= 0) { $sinTelegram++; continue; }
        $key = $aviso['usuario_id'] . ':' . sha1($evento . '|' . $aviso['chat_id']);
        if (isset($reservados[$key])) { $yaReservados++; continue; }
        fseek($stream, 0, SEEK_END);
        $linea = $key . "\n";
        if (fwrite($stream, $linea) !== strlen($linea) || !fflush($stream) || !fsync($stream)) {
            throw new RuntimeException('No se pudo guardar la reserva anti duplicados.');
        }
        $reservados[$key] = true;
        if ($telegram->sendMessage((int) $aviso['chat_id'], htmlspecialchars($aviso['mensaje'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))) $enviados++;
        else $fallidos++;
        usleep(1100000);
    }
    flock($stream, LOCK_UN);
    fclose($stream);
    echo json_encode([
        'entorno' => 'Producción',
        'modulo' => 'Resumen de Aceites',
        'modo' => 'programado',
        'fecha' => $ahora->format('Y-m-d'),
        'turno' => $turno,
        'usuarios_objetivo' => count($plan['destinatarios']),
        'campanas_nuevas' => $campanas,
        'telegram_enviados' => $enviados,
        'telegram_sin_vinculo' => $sinTelegram,
        'telegram_ya_reservados' => $yaReservados,
        'telegram_fallidos_o_inciertos' => $fallidos,
        'avisos_con_contenido_no_confirmado' => $contenidoNoConfirmado,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
    exit($fallidos > 0 ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, 'No se completó el aviso de Aceites: ' . $error::class . PHP_EOL);
    exit(1);
}
