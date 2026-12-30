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

function cursoProdVinculo(int $usuarioId): ?TokenTelegram
{
    $vinculo = TokenTelegram::forUser($usuarioId)->orderByDesc('id')->first();
    return $vinculo !== null && $vinculo->isVerified() && (int) $vinculo->chat_id > 0 ? $vinculo : null;
}

function cursoProdPlan(DateTimeImmutable $ahora, string $modulo): array
{
    $categoria = strtoupper($modulo);
    $config = ModuleStationService::getConfig($modulo);
    if ($config === null || $config['tipo_departamento'] === 'localidades') {
        throw new RuntimeException("No se pudo confirmar el catálogo de estaciones de {$categoria}.");
    }

    $estaciones = DB::table('tb_estaciones')->whereIn('id', $config['estaciones_soportadas'])
        ->orderBy('numlista')->orderBy('id')->pluck('nombre', 'id')->all();
    $cursos = DB::table('tb_cursos_calendario as c')
        ->join('tb_cursos_temas as t', 't.id', '=', 'c.id_tema')
        ->join('tb_usuarios as u', 'u.id', '=', 'c.id_personal')
        ->where('u.estatus', 0)->where('t.categoria', $categoria)
        ->where('c.estado', 0)->where('c.fecha_programada', '<=', $ahora->format('Y-m-d'));
    $porPersona = (clone $cursos)->selectRaw('c.id_personal, COUNT(*) AS pendientes')
        ->groupBy('c.id_personal')->pluck('pendientes', 'c.id_personal')->all();
    $porEstacion = (clone $cursos)->whereIn('c.id_estacion', array_keys($estaciones))
        ->selectRaw('c.id_estacion, COUNT(*) AS pendientes')->groupBy('c.id_estacion')
        ->pluck('pendientes', 'c.id_estacion')->all();

    $destinatarios = [];
    $usuarios = Usuario::query()->where('estatus', 0)->select(['id', 'id_puesto', 'id_gas']);
    foreach ($usuarios->lazyById(200) as $usuario) {
        $id = (int) $usuario->id;
        $estacion = (int) $usuario->id_gas;
        $multi = MultiestacionService::getConfig($usuario);
        if ($multi === null && (!isset($porPersona[$id]) || !isset($estaciones[$estacion]))) continue;
        if (!ModuloService::puedeLeerModulo($id, $modulo . '-cursos')) continue;

        $lineas = [];
        if ($multi === null) {
            $cantidad = (int) $porPersona[$id];
            $temas = (clone $cursos)->where('c.id_personal', $id)->orderBy('c.fecha_programada')->orderBy('c.id')
                ->limit(5)->get(['t.titulo', 'c.fecha_programada'])->all();
            foreach ($temas as $tema) {
                $lineas[] = '• ' . (new DateTimeImmutable($tema->fecha_programada))->format('d/m/Y') . ' · ' . $tema->titulo;
            }
            if ($cantidad > count($temas)) $lineas[] = '• Y ' . ($cantidad - count($temas)) . ' más en Mis cursos.';
            $titulo = "Cursos pendientes de {$categoria}";
            $mensaje = "🎓 {$titulo}\n\nTienes {$cantidad} " . ($cantidad === 1 ? 'curso pendiente' : 'cursos pendientes')
                . ". Recuerda completarlos en Portal3.\n\n📅 Fecha programada de cada curso\n" . implode("\n", $lineas);
        } else {
            $permitidas = array_intersect_key($estaciones, array_fill_keys($multi['estaciones'] ?? [], true));
            $conPendientes = array_intersect_key($permitidas, $porEstacion);
            if ($conPendientes === []) continue;
            $cantidad = 0;
            foreach ($conPendientes as $estacionId => $nombre) {
                $pendientes = (int) $porEstacion[$estacionId];
                $cantidad += $pendientes;
                $lineas[] = '⛽ ' . $nombre . ' · ' . $pendientes . ' pendientes';
            }
            $estacion = (int) array_key_first($conPendientes);
            $titulo = "Cursos pendientes de {$categoria} por estación";
            $mensaje = "🎓 {$titulo}\n\n📅 Corte al " . $ahora->format('d/m/Y') . "\n\n"
                . implode("\n", $lineas) . "\n\n📋 Total por finalizar: {$cantidad}";
        }
        $chat = cursoProdVinculo($id);
        $mensaje .= "\n\n📲 Consultar cursos: https://portal3.admongas.com.mx/{$modulo}/cursos";
        $destinatarios[] = [
            'usuario_id' => $id,
            'estacion_id' => $estacion,
            'titulo' => $titulo,
            'mensaje' => $mensaje,
            'chat_id' => $chat === null ? 0 : (int) $chat->chat_id,
        ];
    }
    return $destinatarios;
}

try {
    $opciones = getopt('', ['dry-run']);
    $dryRun = array_key_exists('dry-run', $opciones);
    $appEnv = strtolower(trim((string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: '')));
    if (!in_array($appEnv, ['prod', 'production'], true)
        || (string) ($_ENV['DB_DATABASE'] ?? '') !== 'admongas_portal'
        || getenv('TELEGRAM_BOT_PROFILE') !== 'DEV'
        || (!$dryRun && getenv('PORTAL3_CURSOS_PROGRAMADO') !== '1')) {
        throw new RuntimeException('El servicio de Cursos requiere APP_ENV=prod, la base Portal3 y el perfil Telegram DEV configurado.');
    }
    Database::initialize();
    if ((string) (DB::connection()->selectOne('SELECT DATABASE() AS nombre')->nombre ?? '') !== 'admongas_portal') {
        throw new RuntimeException('La conexión activa no corresponde a la base Portal3 de producción.');
    }
    $modulo = strtolower(trim((string) getenv('PORTAL3_CURSOS_MODULO')));
    $horarios = ['sasisopa' => ['08:15', '12:15'], 'sgm' => ['08:30', '12:30']];
    if (!isset($horarios[$modulo])) throw new RuntimeException('Configura SASISOPA o SGM para este servicio.');
    if (getenv('PORTAL3_CURSOS_PROGRAMADO') !== '1') throw new RuntimeException('El servicio no está habilitado para ejecución programada.');

    $ahora = new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City'));
    $turno = $ahora->format('H:i');
    if (!$dryRun && (!in_array($ahora->format('N'), ['1', '3', '5'], true) || !in_array($turno, $horarios[$modulo], true))) {
        echo json_encode(['entorno' => 'Producción', 'modulo' => strtoupper($modulo), 'modo' => 'fuera_de_horario'], JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    $token = trim(telegramBotToken());
    if (!preg_match('/^(?:bot)?\d+:[A-Za-z0-9_-]+$/D', $token)) {
        throw new RuntimeException('No hay un token Telegram de producción válido configurado.');
    }

    $destinatarios = cursoProdPlan($ahora, $modulo);
    if ($dryRun) {
        echo json_encode([
            'entorno' => 'Producción', 'modulo' => strtoupper($modulo), 'modo' => 'diagnostico_solo_lectura',
            'fecha_corte' => $ahora->format('Y-m-d'), 'horarios_programados' => $horarios[$modulo],
            'usuarios_elegibles' => count($destinatarios),
            'usuarios_con_chat_telegram_verificado' => count(array_filter($destinatarios, static fn (array $row): bool => $row['chat_id'] > 0)),
            'avisos_escritos' => 0, 'telegram_enviados' => 0,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    $evento = $ahora->format('Y-m-d|H:i');
    $campanas = 0;
    $enviados = 0;
    $sinTelegram = 0;
    $reservados = 0;
    $fallidos = 0;
    $contenidoNoConfirmado = 0;
    $stateDir = (string) getenv('STATE_DIRECTORY');
    if ($stateDir !== '/var/lib/portal3-avisos-cursos-' . $modulo . '-prod' || !is_dir($stateDir) || !is_writable($stateDir)) {
        throw new RuntimeException('Falta el directorio privado de estado del servicio.');
    }
    $statePath = $stateDir . '/telegram-' . $ahora->format('Y-m-d') . '.log';
    $stream = fopen($statePath, 'c+');
    if (!$stream || !flock($stream, LOCK_EX)) throw new RuntimeException('No se pudo bloquear el estado anti duplicados.');
    @chmod($statePath, 0600);
    $vistos = [];
    while (($linea = fgets($stream)) !== false) {
        $key = trim($linea);
        if (preg_match('/^[1-9]\d*:[a-f0-9]{40}$/D', $key) !== 1) throw new RuntimeException('El estado anti duplicados requiere revisión.');
        $vistos[$key] = true;
    }
    $telegram = new TelegramService($token);
    foreach ($destinatarios as $aviso) {
        $claveEvento = $evento . '|' . $modulo;
        $insertada = DB::table('portal3_notificaciones')->insertOrIgnore([
            'usuario_id' => $aviso['usuario_id'], 'estacion_id' => $aviso['estacion_id'],
            'fuente' => 'cursos_' . $modulo, 'evento_clave' => $claveEvento,
            'titulo' => $aviso['titulo'], 'mensaje' => $aviso['mensaje'], 'creado_en' => $ahora->format('Y-m-d H:i:s'),
        ]);
        $campanas += (int) $insertada;
        $registrado = DB::table('portal3_notificaciones')->where('usuario_id', $aviso['usuario_id'])
            ->where('fuente', 'cursos_' . $modulo)->where('evento_clave', $claveEvento)->value('mensaje');
        if (!is_string($registrado) || $registrado !== $aviso['mensaje']) {
            $contenidoNoConfirmado++;
            continue;
        }
        if ($aviso['chat_id'] <= 0) { $sinTelegram++; continue; }
        $key = $aviso['usuario_id'] . ':' . sha1($claveEvento . '|' . $aviso['chat_id']);
        if (isset($vistos[$key])) { $reservados++; continue; }
        fseek($stream, 0, SEEK_END);
        if (fwrite($stream, $key . "\n") !== strlen($key) + 1 || !fflush($stream) || !fsync($stream)) {
            throw new RuntimeException('No se pudo guardar la reserva anti duplicados.');
        }
        $vistos[$key] = true;
        if ($telegram->sendMessage((int) $aviso['chat_id'], htmlspecialchars($aviso['mensaje'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))) $enviados++;
        else $fallidos++;
        usleep(1100000);
    }
    flock($stream, LOCK_UN);
    fclose($stream);
    echo json_encode([
        'entorno' => 'Producción', 'modulo' => strtoupper($modulo), 'modo' => 'programado',
        'fecha' => $ahora->format('Y-m-d'), 'turno' => $turno, 'usuarios_objetivo' => count($destinatarios),
        'campanas_nuevas' => $campanas, 'telegram_enviados' => $enviados,
        'telegram_sin_vinculo' => $sinTelegram, 'telegram_ya_reservados' => $reservados,
        'telegram_fallidos_o_inciertos' => $fallidos, 'avisos_con_contenido_no_confirmado' => $contenidoNoConfirmado,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
    exit($fallidos > 0 ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, 'No se completó la ejecución: ' . $error::class . PHP_EOL);
    exit(1);
}
