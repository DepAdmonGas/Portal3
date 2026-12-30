<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Disponible únicamente por consola.');
}
require dirname(__DIR__) . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
App\Core\Database::initialize();
$opciones = getopt('', ['dry-run']);
$zona = new DateTimeZone('America/Mexico_City');
if (array_key_exists('dry-run', $opciones)) {
    try {
        $resultado = (new App\Services\CalendarioAvisosPendientesService())->diagnosticar(new DateTimeImmutable('now', $zona));
        echo json_encode($resultado, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    } catch (Throwable $error) {
        fwrite(STDERR, "No se pudo completar el diagnóstico de avisos.\n");
        exit(1);
    }
}

$directorio = getenv('PORTAL_AUTOMATIZACION_ESTADO') ?: '';
if ($directorio === '' || !is_dir($directorio) || !is_writable($directorio)) {
    fwrite(STDERR, "Configura un directorio privado y escribible para el estado.\n");
    exit(2);
}
umask(0077);
$lock = fopen($directorio . '/calendario-telegram.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Ya existe un servicio activo o no se pudo bloquear el estado.\n");
    exit(1);
}
$archivo = $directorio . '/calendario-telegram.json';
$guardar = static function (array $estado) use ($archivo): void {
    $json = json_encode($estado, JSON_THROW_ON_ERROR);
    $temporal = $archivo . '.tmp';
    if (file_put_contents($temporal, $json, LOCK_EX) === false || !rename($temporal, $archivo)) {
        throw new RuntimeException('No se pudo persistir el estado de avisos.');
    }
};
$procesados = [];
$ultimoDia = '';
echo "[Calendario Telegram] Servicio iniciado; envíos deshabilitados salvo configuración expresa.\n";
while (true) {
    $ahora = new DateTimeImmutable('now', $zona);
    $dia = $ahora->format('Y-m-d');
    if ($dia !== $ultimoDia) {
        $ultimoDia = $dia;
        $procesados = [];
    }
    $turno = App\Services\CalendarioAvisosHorarioService::turno($ahora);
    if ($turno !== null && !isset($procesados[$turno])) {
        $procesados[$turno] = true;
        try {
            if (getenv('PORTAL_AVISOS_TELEGRAM_HABILITADO') !== '1') {
                echo "[Calendario Telegram] Turno {$turno}: envíos deshabilitados.\n";
            } else {
                $destinos = trim((string) getenv('PORTAL_AVISOS_TELEGRAM_USUARIOS'));
                if ($destinos === 'todos') {
                    $permitidos = null;
                } elseif (preg_match('/^[1-9]\d*(,[1-9]\d*)*$/', $destinos)) {
                    $permitidos = array_values(array_unique(array_map('intval', explode(',', $destinos))));
                } else {
                    throw new RuntimeException('La lista de destinatarios no está configurada.');
                }
                if (trim(telegramBotToken()) === '') {
                    throw new RuntimeException('Telegram no está configurado.');
                }
                $estado = ['version' => 1, 'ejecuciones' => []];
                if (is_file($archivo)) {
                    $estado = json_decode((string) file_get_contents($archivo), true, 512, JSON_THROW_ON_ERROR);
                    if (!is_array($estado) || ($estado['version'] ?? null) !== 1 || !is_array($estado['ejecuciones'] ?? null)) {
                        throw new RuntimeException('El estado de avisos es inválido; requiere revisión.');
                    }
                }
                $plan = (new App\Services\CalendarioAvisosPendientesService())->planificar($ahora, $permitidos);
                try {
                    (new App\Services\Portal3NotificacionesService())->registrarCalendario($plan, $turno);
                } catch (Throwable $error) {
                    fwrite(STDERR, '[Portal3 Notificaciones] No se registró el aviso del calendario. ' . get_class($error) . PHP_EOL);
                }
                $telegram = new App\Services\TelegramService();
                $resultado = (new App\Services\CalendarioAvisosTelegramService())->despachar(
                    $plan, $turno, $estado, $guardar,
                    static fn (int $chatId, string $mensaje): bool => $telegram->sendMessage($chatId, $mensaje)
                );
                echo '[Calendario Telegram] ', json_encode(['fecha' => $dia, 'turno' => $turno, 'resultado' => $resultado], JSON_THROW_ON_ERROR), PHP_EOL;
            }
        } catch (Throwable $error) {
            // No registrar tokens, direcciones o contenido de respuestas externas.
            fwrite(STDERR, '[Calendario Telegram] No se completó el turno; requiere revisión. ' . get_class($error) . PHP_EOL);
        }
    }
    sleep(30);
}
