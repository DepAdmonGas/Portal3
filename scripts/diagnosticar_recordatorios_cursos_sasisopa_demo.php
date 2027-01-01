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

function vinculoCursosDemo(int $usuarioId, ?int $chatPrueba): ?TokenTelegram
{
    $vinculo = TokenTelegram::forUser($usuarioId)->orderByDesc('id')->first();
    if ($vinculo === null || !$vinculo->isVerified() || (int) $vinculo->chat_id <= 0) {
        return null;
    }
    return $chatPrueba === null || (int) $vinculo->chat_id === $chatPrueba ? $vinculo : null;
}

function simularRecordatoriosCursos(
    DateTimeImmutable $ahora,
    string $modulo,
    ?int $usuarioPrueba = null,
    bool $planCompleto = false,
    ?int $chatPrueba = null
): array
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
    $porEstacion = (clone $cursos)->selectRaw('c.id_estacion, COUNT(*) AS pendientes')
        ->whereIn('c.id_estacion', array_keys($estaciones))
        ->groupBy('c.id_estacion')->pluck('pendientes', 'c.id_estacion')->all();

    $dias = ['lunes', 'miércoles', 'viernes'];
    $vacio = ['portal3' => 0, 'telegram_posible' => 0];
    $totales = ['personal' => $vacio, 'multiestacion' => $vacio];
    $ejemplos = ['personal' => null, 'multiestacion' => null];
    $destinatarios = [];
    $omitidasSinAlcance = 0;
    $usuarios = Usuario::query()->where('estatus', 0)->select(['id', 'id_puesto', 'id_gas']);
    if ($usuarioPrueba !== null) {
        $usuarios->whereKey($usuarioPrueba);
    }

    foreach ($usuarios->lazyById(200) as $usuario) {
        $id = (int) $usuario->id;
        $estacion = (int) $usuario->id_gas;
        $multi = MultiestacionService::getConfig($usuario);
        if ($multi === null && (!isset($porPersona[$id]) || !isset($estaciones[$estacion]))) {
            continue;
        }
        if (!ModuloService::puedeLeerModulo($id, $modulo . '-cursos')) {
            continue;
        }

        $detalle = [];
        if ($multi === null) {
            $tipo = 'personal';
            $cantidad = (int) $porPersona[$id];
        } else {
            $tipo = 'multiestacion';
            // El selector de cursos ofrece la intersección con la lista del usuario.
            $permitidas = array_intersect_key($estaciones, array_fill_keys($multi['estaciones'] ?? [], true));
            if ($permitidas === []) {
                $omitidasSinAlcance++;
                continue;
            }
            $conPendientes = array_intersect_key($permitidas, $porEstacion);
            if ($conPendientes === []) {
                continue;
            }
            $estacion = (int) array_key_first($conPendientes);
            foreach ($conPendientes as $estacionId => $nombre) {
                $detalle[] = ['estacion' => $nombre, 'pendientes' => (int) $porEstacion[$estacionId]];
            }
            $cantidad = array_sum(array_column($detalle, 'pendientes'));
        }

        $telegramPosible = vinculoCursosDemo($id, $chatPrueba) !== null;
        $totales[$tipo]['portal3']++;
        if ($telegramPosible) {
            $totales[$tipo]['telegram_posible']++;
        }

        $esEjemplo = $ejemplos[$tipo] === null || ($telegramPosible && !$ejemplos[$tipo]['vinculo_verificado']);
        if (!$esEjemplo && !$planCompleto) {
            continue;
        }
        if ($tipo === 'personal') {
            $temas = (clone $cursos)->where('c.id_personal', $id)->orderBy('c.fecha_programada')->orderBy('c.id')
                ->limit(5)->get(['t.titulo', 'c.fecha_programada'])->all();
            $lineas = array_map(static fn (object $curso): string =>
                '• ' . (new DateTimeImmutable($curso->fecha_programada))->format('d/m/Y') . ' · ' . $curso->titulo,
                $temas
            );
            if ($cantidad > count($temas)) {
                $lineas[] = '• Y ' . ($cantidad - count($temas)) . ' más en Mis cursos.';
            }
            $titulo = "Cursos pendientes de {$categoria}";
            $mensaje = "Tienes {$cantidad} " . ($cantidad === 1 ? 'curso pendiente' : 'cursos pendientes')
                . ". Recuerda completarlos en Portal3.\n\n📅 Fecha programada de cada curso\n" . implode("\n", $lineas);
        } else {
            $lineas = array_map(static fn (array $fila): string =>
                '⛽ ' . $fila['estacion'] . ' · ' . $fila['pendientes'] . ' pendientes', $detalle);
            $titulo = "Cursos pendientes de {$categoria} por estación";
            $mensaje = '📅 Corte al ' . $ahora->format('d/m/Y') . "\n\n" . implode("\n", $lineas)
                . "\n\n📋 Total por finalizar: {$cantidad}";
        }
        $aviso = [
            'usuario_id' => $id,
            'estacion_id' => $estacion,
            'titulo' => $titulo,
            'vinculo_verificado' => $telegramPosible,
            'mensaje' => "🎓 {$titulo}\n\n" . $mensaje
                . "\n\n📲 Consultar cursos: https://demo.admongas.com.mx/{$modulo}/cursos",
        ];
        if ($esEjemplo) {
            $ejemplos[$tipo] = $aviso;
        }
        if ($planCompleto) {
            $destinatarios[] = $aviso;
        }
    }

    $resultado = [
        'entorno' => 'Demo',
        'modulo' => $categoria,
        'modo' => 'solo_lectura_sin_envios',
        'fecha_corte' => $ahora->format('Y-m-d'),
        'estaciones_habilitadas' => count($estaciones),
        'totales' => $totales,
        'avisos_por_dia' => array_fill_keys($dias, $totales),
        'multiestacion_sin_alcance_confirmado' => $omitidasSinAlcance,
        'vistas_previas' => $ejemplos,
    ];
    return $planCompleto ? $resultado + ['destinatarios' => $destinatarios] : $resultado;
}

function registrarPruebaCursos(int $usuarioId, DateTimeImmutable $ahora, string $modulo, ?int $chatPrueba): array
{
    $plan = simularRecordatoriosCursos($ahora, $modulo, $usuarioId, false, $chatPrueba);
    $aviso = $plan['vistas_previas']['personal'] ?? $plan['vistas_previas']['multiestacion'];
    if ($aviso === null) {
        throw new RuntimeException('La cuenta no es elegible o ya no tiene cursos pendientes en Demo.');
    }

    $evento = [
        'usuario_id' => $usuarioId,
        'fuente' => 'prueba_cursos_' . $modulo,
        'evento_clave' => $ahora->format('Y-m-d'),
    ];
    $mensaje = "🧪 Prueba manual · Demo\n\n" . $aviso['mensaje'];
    $insertadas = DB::table('portal3_notificaciones')->insertOrIgnore($evento + [
        'estacion_id' => $aviso['estacion_id'],
        'titulo' => 'PRUEBA · ' . $aviso['titulo'],
        'mensaje' => $mensaje,
        'creado_en' => $ahora->format('Y-m-d H:i:s'),
    ]);
    $registrado = DB::table('portal3_notificaciones')->where($evento)->lockForUpdate()->first(['id', 'mensaje']);
    if ($registrado === null) {
        throw new RuntimeException('No se pudo verificar el aviso en la campana de Demo.');
    }
    $actualizadas = 0;
    if ($registrado->mensaje !== $mensaje) {
        $actualizadas = DB::table('portal3_notificaciones')->where($evento)->update([
            'estacion_id' => $aviso['estacion_id'],
            'titulo' => 'PRUEBA · ' . $aviso['titulo'],
            'mensaje' => $mensaje,
        ]);
    }

    $vinculo = TokenTelegram::forUser($usuarioId)->orderByDesc('id')->first();
    $estadoTelegram = match (true) {
        $aviso['vinculo_verificado'] && $chatPrueba !== null => 'vinculo_al_chat_de_prueba_demo',
        $aviso['vinculo_verificado'] => 'vinculo_verificado_y_exclusivo',
        $vinculo === null => 'sin_vinculo',
        !$vinculo->isVerified() || $vinculo->chat_id <= 0 => 'vinculo_sin_verificar_o_sin_chat',
        $chatPrueba !== null => 'vinculo_a_otro_chat',
        default => 'chat_en_otro_vinculo_verificado',
    };

    return [
        'entorno' => 'Demo',
        'modulo' => strtoupper($modulo),
        'modo' => 'prueba_manual_solo_campana',
        'usuario_id' => $usuarioId,
        'aviso_id' => (int) $registrado->id,
        'avisos_nuevos_en_portal3' => $insertadas,
        'avisos_actualizados_en_portal3' => $actualizadas,
        'estado_vinculo_telegram' => $estadoTelegram,
        'telegram_enviados' => 0,
        'mensaje' => $mensaje,
    ];
}

function confirmarBotCursosDemo(): TelegramService
{
    if (getenv('TELEGRAM_BOT_PROFILE') !== 'DEMO' || !function_exists('curl_init')) {
        throw new RuntimeException('Configura el perfil DEMO y PHP cURL para enviar por Telegram.');
    }
    $token = preg_replace('/^bot(?=\d+:)/i', '', trim(telegramBotToken()));
    if (!preg_match('/^\d+:[A-Za-z0-9_-]+$/D', $token)) {
        throw new RuntimeException('Falta la credencial del bot de Demo.');
    }
    $consulta = curl_init("https://api.telegram.org/bot{$token}/getMe");
    curl_setopt_array($consulta, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    $respuesta = json_decode(curl_exec($consulta) ?: '{}', true);
    $http = curl_getinfo($consulta, CURLINFO_HTTP_CODE);
    curl_close($consulta);
    if ($http !== 200 || ($respuesta['ok'] ?? false) !== true
        || ($respuesta['result']['username'] ?? '') !== 'demo_portaladmongas_bot') {
        throw new RuntimeException('Telegram no confirmó la identidad del bot de Demo.');
    }
    return new TelegramService($token);
}

function enviarAvisosCursosDemo(array $avisos, string $archivoEstado, Closure $enviar, ?int $chatPrueba = null): array
{
    $estado = @fopen($archivoEstado, 'a+b');
    if ($estado === false) {
        throw new RuntimeException('No se pudo abrir el estado privado de Telegram.');
    }
    $campoSinVinculo = $chatPrueba === null ? 'telegram_sin_vinculo_exclusivo' : 'telegram_sin_vinculo_para_chat_de_prueba';
    $resultado = ['telegram_enviados' => 0, 'telegram_fallidos_o_inciertos' => 0,
        $campoSinVinculo => 0, 'telegram_ya_reservados' => 0];
    try {
        if (!flock($estado, LOCK_EX | LOCK_NB) || !rewind($estado)) {
            throw new RuntimeException('No se pudo bloquear el estado de Telegram.');
        }
        $reservados = [];
        while (($linea = fgets($estado)) !== false) {
            if (preg_match('/^[1-9]\d*\n\z/', $linea) !== 1) {
                throw new RuntimeException('El estado de Telegram requiere revisión.');
            }
            $reservados[(int) trim($linea)] = true;
        }
        if (!feof($estado)) {
            throw new RuntimeException('No se pudo leer el estado de Telegram.');
        }
        foreach ($avisos as $aviso) {
            $id = $aviso['usuario_id'];
            $vinculo = vinculoCursosDemo($id, $chatPrueba);
            if ($vinculo === null) {
                $resultado[$campoSinVinculo]++;
                continue;
            }
            if (isset($reservados[$id])) {
                $resultado['telegram_ya_reservados']++;
                continue;
            }

            // La reserva previa evita duplicados si se pierde la respuesta de Telegram.
            $linea = $id . "\n";
            if (fwrite($estado, $linea) !== strlen($linea) || !fflush($estado) || !fsync($estado)) {
                throw new RuntimeException('No se pudo guardar la reserva de Telegram.');
            }
            $reservados[$id] = true;
            $confirmado = $enviar($vinculo->chat_id, htmlspecialchars($aviso['mensaje'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
            $resultado[$confirmado ? 'telegram_enviados' : 'telegram_fallidos_o_inciertos']++;
        }
    } finally {
        fclose($estado);
    }
    return $resultado;
}

function despacharCursosDemo(array $avisos, DateTimeImmutable $ahora, string $modulo, string $tipoEjecucion, ?int $chatPrueba): array
{
    $elegiblesTelegram = array_filter($avisos, static fn (array $aviso): bool => $aviso['vinculo_verificado']);
    if ($elegiblesTelegram === []) {
        $campoSinVinculo = $chatPrueba === null ? 'telegram_sin_vinculo_exclusivo' : 'telegram_sin_vinculo_para_chat_de_prueba';
        return ['telegram_enviados' => 0, $campoSinVinculo => count($avisos)];
    }
    $directorio = (string) getenv('STATE_DIRECTORY');
    if ($directorio !== "/var/lib/portal3-avisos-cursos-{$modulo}-demo" || !is_dir($directorio) || !is_writable($directorio)) {
        throw new RuntimeException('Falta el directorio privado de estado de la unidad de Demo.');
    }
    umask(0077);
    $telegram = confirmarBotCursosDemo();
    $archivo = $directorio . '/' . $tipoEjecucion . '-' . $ahora->format('Y-m-d-H-i') . '.log';
    return enviarAvisosCursosDemo($avisos, $archivo, $telegram->sendMessage(...), $chatPrueba);
}

function probarLoteCursosDemo(DateTimeImmutable $ahora, string $modulo, int $esperados, ?int $chatPrueba = null, bool $soloCampana = false): array
{
    $plan = DB::connection()->transaction(static fn (): array =>
        simularRecordatoriosCursos($ahora, $modulo, null, true, $chatPrueba));
    $avisos = array_values(array_filter($plan['destinatarios'], static fn (array $aviso): bool => $aviso['vinculo_verificado']));
    $cantidad = count($avisos);
    if ($cantidad !== $esperados) {
        throw new RuntimeException("Se esperaban {$esperados} cuentas y ahora hay {$cantidad} elegibles para el chat de prueba. No se hizo ningún envío.");
    }
    foreach ($avisos as $indice => $aviso) {
        $avisos[$indice]['mensaje'] = "🧪 Prueba manual · Demo\n\n" . $aviso['mensaje'];
    }
    $conexion = DB::connection();
    $fuente = 'prueba_cursos_' . $modulo;
    $evento = $ahora->format('Y-m-d') . '|lote';
    $filas = array_map(static fn (array $aviso): array => [
        'usuario_id' => $aviso['usuario_id'],
        'estacion_id' => $aviso['estacion_id'],
        'fuente' => $fuente,
        'evento_clave' => $evento,
        'titulo' => 'PRUEBA · ' . $aviso['titulo'],
        'mensaje' => $aviso['mensaje'],
        'creado_en' => $ahora->format('Y-m-d H:i:s'),
    ], $avisos);
    $avisosCampana = $conexion->transaction(static function () use ($filas): int {
        $insertadas = 0;
        foreach (array_chunk($filas, 100) as $lote) {
            $insertadas += DB::table('portal3_notificaciones')->insertOrIgnore($lote);
        }
        return $insertadas;
    });

    return [
        'entorno' => 'Demo',
        'modulo' => strtoupper($modulo),
        'modo' => $soloCampana ? 'prueba_manual_lote_solo_campana' : 'prueba_manual_lote_campana_y_telegram',
        'usuarios_previstos' => $cantidad,
        'avisos_nuevos_en_portal3' => $avisosCampana,
        'usuarios_con_aviso_en_portal3' => array_column($avisos, 'usuario_id'),
    ] + ($soloCampana
        ? ['telegram_enviados' => 0, 'telegram_omitido' => 'modo solo campana']
        : despacharCursosDemo($avisos, $ahora, $modulo, 'prueba-lote', $chatPrueba));
}

function ejecutarRecordatoriosCursosDemo(DateTimeImmutable $ahora, string $modulo, ?int $chatPrueba = null): array
{
    if (!in_array($ahora->format('N'), ['1', '3', '5'], true)) {
        return ['entorno' => 'Demo', 'modulo' => strtoupper($modulo), 'modo' => 'fuera_de_lunes_miercoles_viernes', 'telegram_enviados' => 0];
    }
    $conexion = DB::connection();
    $plan = $conexion->transaction(static fn (): array => simularRecordatoriosCursos($ahora, $modulo, null, true, $chatPrueba));
    $avisos = $plan['destinatarios'];
    $fecha = $ahora->format('Y-m-d');
    $fuente = 'cursos_' . $modulo;
    $filas = array_map(static fn (array $aviso): array => [
        'usuario_id' => $aviso['usuario_id'],
        'estacion_id' => $aviso['estacion_id'],
        'fuente' => $fuente,
        'evento_clave' => $fecha . '|' . $ahora->format('H:i'),
        'titulo' => $aviso['titulo'],
        'mensaje' => $aviso['mensaje'],
        'creado_en' => $ahora->format('Y-m-d H:i:s'),
    ], $avisos);
    $insertadas = $conexion->transaction(static function () use ($filas): int {
        $total = 0;
        foreach (array_chunk($filas, 100) as $lote) {
            $total += DB::table('portal3_notificaciones')->insertOrIgnore($lote);
        }
        return $total;
    });
    $resultado = ['entorno' => 'Demo', 'modulo' => strtoupper($modulo), 'modo' => 'programado', 'fecha' => $fecha,
        'totales' => $plan['totales'], 'avisos_nuevos_en_portal3' => $insertadas];
    $registrados = DB::table('portal3_notificaciones')->where('fuente', $fuente)
        ->where('evento_clave', $fecha . '|' . $ahora->format('H:i'))->pluck('mensaje', 'usuario_id')->all();
    $confirmados = array_filter($avisos, static fn (array $aviso): bool =>
        ($registrados[$aviso['usuario_id']] ?? null) === $aviso['mensaje']);
    $resultado['avisos_sin_contenido_coincidente'] = count($avisos) - count($confirmados);
    try {
        return $resultado + despacharCursosDemo($confirmados, $ahora, $modulo, 'programado', $chatPrueba);
    } catch (RuntimeException $error) {
        return $resultado + ['error_telegram' => $error->getMessage()];
    }
}

// También admite ejecución por entrada estándar desde el directorio de Demo.
$raiz = is_file(__DIR__ . '/vendor/autoload.php') ? __DIR__ : dirname(__DIR__);
require $raiz . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable($raiz)->safeLoad();

try {
    if (($_ENV['DB_DATABASE'] ?? '') !== 'bd_admongas_v2_preprod') {
        throw new RuntimeException('La configuración no corresponde a Demo.');
    }
    Database::initialize();
    $conexion = DB::connection();
    if (($conexion->selectOne('SELECT DATABASE() AS nombre')->nombre ?? '') !== 'bd_admongas_v2_preprod') {
        throw new RuntimeException('La conexión no corresponde a Demo.');
    }

    $ahora = new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City'));
    $modulo = getenv('PORTAL3_CURSOS_MODULO');
    $modulo = $modulo === false ? 'sasisopa' : $modulo;
    if (!in_array($modulo, ['sasisopa', 'sgm'], true)) {
        throw new RuntimeException('Selecciona SASISOPA o SGM para los recordatorios de Demo.');
    }
    $prefijo = 'PORTAL3_' . strtoupper($modulo) . '_';
    $chatPrueba = null;
    $opcionChat = getenv($prefijo . 'CHAT_PRUEBA');
    if ($opcionChat !== false) {
        $chatPrueba = filter_var($opcionChat, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($chatPrueba === false || getenv('TELEGRAM_BOT_PROFILE') !== 'DEMO') {
            throw new RuntimeException('El chat compartido requiere un ID positivo y el perfil del bot DEMO.');
        }
    }
    $opcionPrueba = getenv($prefijo . 'PRUEBA_USUARIO');
    $opcionLote = getenv($prefijo . 'PRUEBA_LOTE');
    $opcionCampanaLote = getenv($prefijo . 'CAMPANA_LOTE');
    $programado = getenv($prefijo . 'PROGRAMADO') === '1';
    if ($opcionCampanaLote !== false) {
        $esperados = filter_var($opcionCampanaLote, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($esperados === false || $chatPrueba === null || $opcionLote !== false || $opcionPrueba !== false || $programado) {
            throw new RuntimeException('La prueba de campana por lote requiere el chat compartido de Demo y la cantidad esperada de cuentas. No enviará a Telegram.');
        }
        $resultado = probarLoteCursosDemo($ahora, $modulo, $esperados, $chatPrueba, true);
    } elseif ($opcionLote !== false) {
        $esperados = filter_var($opcionLote, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($chatPrueba === null || $esperados === false || $opcionPrueba !== false || $programado) {
            throw new RuntimeException('La prueba por lote requiere el chat compartido de Demo y la cantidad esperada de cuentas.');
        }
        $resultado = probarLoteCursosDemo($ahora, $modulo, $esperados, $chatPrueba);
    } elseif ($opcionPrueba === false && $programado) {
        $resultado = ejecutarRecordatoriosCursosDemo($ahora, $modulo, $chatPrueba);
    } elseif ($opcionPrueba !== false) {
        $usuarioPrueba = filter_var($opcionPrueba, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($usuarioPrueba === false) {
            throw new RuntimeException('Indica un ID válido para la prueba en la campana.');
        }
        $resultado = $conexion->transaction(static fn () => registrarPruebaCursos($usuarioPrueba, $ahora, $modulo, $chatPrueba));
        if (getenv($prefijo . 'PRUEBA_TELEGRAM') === '1') {
            $resultado['modo'] = 'prueba_manual_campana_y_telegram';
            $aviso = [
                'usuario_id' => $usuarioPrueba,
                'vinculo_verificado' => in_array($resultado['estado_vinculo_telegram'], [
                    'vinculo_verificado_y_exclusivo', 'vinculo_al_chat_de_prueba_demo',
                ], true),
                'mensaje' => $resultado['mensaje'],
            ];
            try {
                $resultado = array_replace($resultado, despacharCursosDemo([$aviso], $ahora, $modulo, 'prueba', $chatPrueba));
            } catch (RuntimeException $error) {
                $resultado['error_telegram'] = $error->getMessage();
            }
        }
    } else {
        $pdo = $conexion->getPdo();
        $pdo->exec('START TRANSACTION READ ONLY');
        try {
            $resultado = simularRecordatoriosCursos($ahora, $modulo, null, false, $chatPrueba);
        } finally {
            $pdo->exec('ROLLBACK');
        }
    }
    echo json_encode($resultado, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
    exit(isset($resultado['error_telegram']) || ($resultado['telegram_fallidos_o_inciertos'] ?? 0) > 0 ? 1 : 0);
} catch (Throwable $error) {
    $mensaje = $error::class === RuntimeException::class ? $error->getMessage() : $error::class;
    $salidaError = defined('STDERR') ? STDERR : fopen('php://stderr', 'wb');
    fwrite($salidaError, "No se completó la ejecución: {$mensaje}\n");
    exit(1);
}
