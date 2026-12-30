<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Disponible únicamente por consola.');
}

require dirname(__DIR__) . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();

$opciones = getopt('', ['chat-usuario:', 'usuario:']);
$idUsuarioPortal = array_key_exists('usuario', $opciones)
    ? filter_var($opciones['usuario'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : null;
$idUsuarioChat = array_key_exists('chat-usuario', $opciones)
    ? filter_var($opciones['chat-usuario'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : null;
if (array_key_exists('chat-usuario', $opciones) && $idUsuarioChat === false) {
    fwrite(STDERR, "El ID opcional de cuenta para el chat no es válido.\n");
    exit(2);
}
if ($idUsuarioPortal === false || ($idUsuarioPortal !== null && $idUsuarioChat !== null)) {
    fwrite(STDERR, "Usa --usuario con un ID válido para probar únicamente el panel de esa cuenta en Demo.\n");
    exit(2);
}
if (($_ENV['DB_DATABASE'] ?? '') !== 'bd_admongas_v2_preprod'
    || getenv('TELEGRAM_BOT_PROFILE') !== 'DEMO') {
    fwrite(STDERR, "La configuración no confirma Demo. No se ejecutó la prueba.\n");
    exit(1);
}

App\Core\Database::initialize();
$db = Illuminate\Database\Capsule\Manager::connection();
if (($db->selectOne('SELECT DATABASE() AS nombre')->nombre ?? '') !== 'bd_admongas_v2_preprod') {
    fwrite(STDERR, "La conexión no corresponde a Demo. No se ejecutó la prueba.\n");
    exit(1);
}

$chatPrueba = null;
$token = trim(telegramBotToken());
if ($idUsuarioChat !== null && $token !== '' && function_exists('curl_init')) {
    $cuenta = $db->table('tb_usuarios as u')
        ->leftJoin('tb_estaciones as e', 'e.id', '=', 'u.id_gas')
        ->where('u.id', $idUsuarioChat)
        ->first(['u.estatus', 'e.nombre as estacion']);
    $vinculo = App\Models\Operativo\TokenTelegram::where('id_usuario', $idUsuarioChat)
        ->orderByDesc('id')->first();
    if ($cuenta && (int) $cuenta->estatus === 0 && $cuenta->estacion === 'DEMO'
        && $vinculo && (int) $vinculo->estatus === 1 && (int) $vinculo->chat_id > 0) {
        $consultaBot = curl_init("https://api.telegram.org/bot{$token}/getMe");
        curl_setopt_array($consultaBot, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
        $respuestaBot = json_decode(curl_exec($consultaBot) ?: '{}', true);
        $httpBot = curl_getinfo($consultaBot, CURLINFO_HTTP_CODE);
        curl_close($consultaBot);
        if ($httpBot === 200 && ($respuestaBot['result']['username'] ?? '') === 'demo_portaladmongas_bot') {
            $chatPrueba = (int) $vinculo->chat_id;
        }
    }
}

try {
    $plan = (new App\Services\BitacoraAvisosPlanService())->planificar(
        $idUsuarioPortal === null ? null : [$idUsuarioPortal]
    );
    if ($idUsuarioPortal !== null && $plan === []) {
        fwrite(STDERR, "La cuenta no es un responsable activo con pendientes en su estación de Demo.\n");
        exit(2);
    }
    $fecha = (new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City')))->format('Y-m-d');
    $servicio = new App\Services\Portal3NotificacionesService();
    $estaciones = [];

    foreach ($plan as $destinatario) {
        $nombre = (string) $destinatario['estacion'];
        $idEstacion = (int) $destinatario['id_estacion'];
        $estaciones[$idEstacion] ??= [
            'estacion' => $nombre,
            'responsables_elegibles' => 0,
            'avisos_nuevos_en_portal3' => 0,
            'pendientes' => (int) $destinatario['pendientes'],
            'chat_prueba_vinculado' => false,
            'mensaje' => '',
        ];
        $estaciones[$idEstacion]['responsables_elegibles']++;
        $registro = $servicio->registrarPruebaBitacora($destinatario, $fecha, 'vista previa');
        $estaciones[$idEstacion]['avisos_nuevos_en_portal3'] += (int) ($registro['insertadas'] === 1);
        $estaciones[$idEstacion]['mensaje'] = $registro['mensaje'];

        if ($chatPrueba !== null) {
            $vinculoResponsable = App\Models\Operativo\TokenTelegram::where('id_usuario', (int) $destinatario['id'])
                ->orderByDesc('id')->first();
            if ($vinculoResponsable && (int) $vinculoResponsable->estatus === 1
                && (int) $vinculoResponsable->chat_id === $chatPrueba) {
                $estaciones[$idEstacion]['chat_prueba_vinculado'] = true;
            }
        }
    }

    $telegramEnviados = 0;
    $telegramOmitidos = 0;
    if ($chatPrueba !== null) {
        $telegram = new App\Services\TelegramService($token);
        foreach ($estaciones as $estacion) {
            if (!$estacion['chat_prueba_vinculado'] || $estacion['avisos_nuevos_en_portal3'] === 0) {
                continue;
            }
            if ($telegram->sendMessage($chatPrueba, $estacion['mensaje'])) {
                $telegramEnviados++;
            } else {
                $telegramOmitidos++;
            }
        }
    }

    echo json_encode([
        'base' => 'Demo',
        'modo' => $idUsuarioPortal === null ? 'prueba_por_estacion_para_puesto_6' : 'prueba_panel_usuario',
        'portal3' => 'un aviso privado por responsable elegible, tenga o no Telegram',
        'telegram' => $chatPrueba === null
            ? 'sin chat de prueba verificado; no se envió Telegram'
            : 'solo al chat de prueba, una vez por estación',
        'responsables_elegibles' => count($plan),
        'mensajes_telegram_enviados' => $telegramEnviados,
        'mensajes_telegram_omitidos_o_no_confirmados' => $telegramOmitidos,
        'estaciones' => array_values(array_map(static fn (array $estacion): array => [
            'estacion' => $estacion['estacion'],
            'responsables_elegibles' => $estacion['responsables_elegibles'],
            'avisos_nuevos_en_portal3' => $estacion['avisos_nuevos_en_portal3'],
            'verificaciones_pendientes' => $estacion['pendientes'],
            'chat_de_prueba_vinculado' => $estacion['chat_prueba_vinculado'],
        ], $estaciones)),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, "No se completó la prueba por estaciones. Revisa que la migración esté aplicada en Demo.\n");
    exit(1);
}
