<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Disponible únicamente por consola.');
}
require dirname(__DIR__) . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
App\Core\Database::initialize();
$opciones = getopt('', ['dry-run', 'vista-previa-demo:']);
if (array_key_exists('dry-run', $opciones)) {
    try {
        echo json_encode((new App\Services\BitacoraAvisosDiagnosticoService())->analizar(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    } catch (Throwable $error) {
        fwrite(STDERR, "No se pudo completar el diagnóstico de Bitácora.\n");
        exit(1);
    }
}
$zona = new DateTimeZone('America/Mexico_City');
$prepararPlan = static function (): array {
    $chatConfigurado = getenv('PORTAL_BITACORA_TELEGRAM_CHAT_DEMO');
    $chatDemo = $chatConfigurado === false || $chatConfigurado === '' ? null
        : filter_var($chatConfigurado, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $separarEstacionesDemo = getenv('PORTAL_BITACORA_TELEGRAM_DEMO_POR_ESTACION') === '1';
    if ($chatDemo === false || ($chatDemo !== null && getenv('TELEGRAM_BOT_PROFILE') !== 'DEMO')
        || ($separarEstacionesDemo && $chatDemo === null)) {
        throw new RuntimeException('La prueba de Bitácora requiere un chat válido y el perfil DEMO del bot.');
    }

    $destinos = trim((string) getenv('PORTAL_BITACORA_AVISOS_USUARIOS'));
    if (preg_match('/^[1-9]\d*(,[1-9]\d*)*$/', $destinos)) {
        $permitidos = array_values(array_unique(array_map('intval', explode(',', $destinos))));
    } elseif ($destinos === 'todos' && $chatDemo === null) {
        $permitidos = null;
    } else {
        throw new RuntimeException('Configura la lista explícita de responsables para los avisos de Demo.');
    }

    return [(new App\Services\BitacoraAvisosPlanService())->planificar($permitidos, $chatDemo), $chatDemo, $separarEstacionesDemo];
};

if (array_key_exists('vista-previa-demo', $opciones)) {
    $turno = (string) $opciones['vista-previa-demo'];
    if (!in_array($turno, ['08:00', '12:00', '16:00'], true)) {
        fwrite(STDERR, "Indica un turno de Demo: 08:00, 12:00 o 16:00.\n");
        exit(2);
    }
    try {
        [$plan, $chatDemo, $separarEstacionesDemo] = $prepararPlan();
        if ($chatDemo === null || trim(telegramBotToken()) === '') {
            fwrite(STDERR, "Falta configurar el chat o el token del bot de Demo.\n");
            exit(2);
        }
        $estado = ['version' => 1, 'ejecuciones' => []];
        $fecha = (new DateTimeImmutable('now', $zona))->format('Y-m-d');
        $resultado = (new App\Services\BitacoraAvisosEnvioService())->despachar(
            $plan, $fecha, $turno, $estado, static function (array $estado): void {},
            static function (int $chat, string $mensaje): bool {
                echo html_entity_decode(strip_tags($mensaje), ENT_QUOTES, 'UTF-8'), PHP_EOL, PHP_EOL;
                return true;
            }, $chatDemo, $separarEstacionesDemo
        );
        if ($resultado['telegram_enviados'] === 0) {
            fwrite(STDERR, "No hay estaciones con pendientes y vínculos válidos para este chat de Demo.\n");
            exit(2);
        }
        echo 'Mensajes en la vista previa: ', $resultado['telegram_enviados'], PHP_EOL;
        exit(0);
    } catch (Throwable $error) {
        fwrite(STDERR, "No se pudo generar la vista previa. Revisa la base y la configuración de Demo.\n");
        exit(1);
    }
}
$directorio = getenv('PORTAL_AUTOMATIZACION_ESTADO') ?: '';
if ($directorio === '' || !is_dir($directorio) || !is_writable($directorio)) {
    fwrite(STDERR, "Configura un directorio privado y escribible para el estado.\n");
    exit(2);
}
umask(0077);
$lock = fopen($directorio . '/bitacora-avisos.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Ya existe un servicio activo o no se pudo bloquear el estado.\n");
    exit(1);
}
$archivo = $directorio . '/bitacora-avisos.json';
$guardar = static function (array $estado) use ($archivo): void {
    $json = json_encode($estado, JSON_THROW_ON_ERROR);
    $temporal = $archivo . '.tmp';
    if (file_put_contents($temporal, $json, LOCK_EX) === false || !rename($temporal, $archivo)) {
        throw new RuntimeException('No se pudo persistir el estado de Bitácora.');
    }
};
$procesados = [];
$ultimoDia = '';
echo "[Avisos Bitácora] Servicio iniciado. Los envíos requieren configuración expresa.\n";
while (true) {
    $ahora = new DateTimeImmutable('now', $zona);
    $dia = $ahora->format('Y-m-d');
    if ($dia !== $ultimoDia) {
        $ultimoDia = $dia;
        $procesados = [];
    }
    $turno = App\Services\BitacoraAvisosHorarioService::turno($ahora);
    if ($turno !== null && !isset($procesados[$turno])) {
        $procesados[$turno] = true;
        try {
            $habilitarTelegram = getenv('PORTAL_BITACORA_TELEGRAM_HABILITADO') === '1';
            if (!$habilitarTelegram) {
                echo "[Avisos Bitácora] Turno {$turno}: envíos deshabilitados.\n";
            } else {
                [$plan, $chatDemo, $separarEstacionesDemo] = $prepararPlan();
                $estado = ['version' => 1, 'ejecuciones' => []];
                if (is_file($archivo)) {
                    $estado = json_decode((string) file_get_contents($archivo), true, 512, JSON_THROW_ON_ERROR);
                    if (!is_array($estado) || ($estado['version'] ?? null) !== 1 || !is_array($estado['ejecuciones'] ?? null)) {
                        throw new RuntimeException('Estado de Bitácora inválido.');
                    }
                }
                $enviarTelegram = null;
                if ($habilitarTelegram && trim(telegramBotToken()) !== '') {
                    $telegram = new App\Services\TelegramService();
                    $enviarTelegram = static fn (int $chat, string $mensaje): bool => $telegram->sendMessage($chat, $mensaje);
                } elseif ($habilitarTelegram) {
                    fwrite(STDERR, "[Avisos Bitácora] Canal de Telegram no disponible; revisar configuración.\n");
                }
                $portal3 = ['destinatarios' => count($plan), 'insertadas' => null];
                try {
                    $portal3['insertadas'] = (new App\Services\Portal3NotificacionesService())
                        ->registrarBitacora($plan, $dia, $turno);
                } catch (Throwable $error) {
                    $codigo = (string) $error->getCode();
                    $portal3['error'] = $error::class;
                    if ($error instanceof \PDOException && preg_match('/\A[0-9A-Z]{5}\z/', $codigo)) {
                        $portal3['sqlstate'] = $codigo;
                    }
                }
                echo '[Portal3 Notificaciones] ', json_encode(
                    ['fuente' => 'bitacora', 'fecha' => $dia, 'turno' => $turno] + $portal3,
                    JSON_THROW_ON_ERROR
                ), PHP_EOL;
                $resultado = (new App\Services\BitacoraAvisosEnvioService())->despachar(
                    $plan, $dia, $turno, $estado, $guardar, $enviarTelegram, $chatDemo, $separarEstacionesDemo
                );
                echo '[Avisos Bitácora] ', json_encode(['fecha' => $dia, 'turno' => $turno, 'resultado' => $resultado], JSON_THROW_ON_ERROR), PHP_EOL;
            }
        } catch (Throwable $error) {
            // No registrar tokens ni datos devueltos por proveedores.
            fwrite(STDERR, '[Avisos Bitácora] No se completó el turno; requiere revisión. ' . get_class($error) . PHP_EOL);
        }
    }
    sleep(30);
}
