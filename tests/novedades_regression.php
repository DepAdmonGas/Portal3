<?php

declare(strict_types=1);

use App\Core\Database;
use App\Models\Usuario;
use App\Services\EmailService;
use App\Services\NovedadesAvisosService;
use App\Services\NovedadesService;
use App\Services\TelegramService;
use Illuminate\Database\Capsule\Manager as Capsule;

require dirname(__DIR__) . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
Database::initialize();
$origen = Capsule::connection()->getConfig();
$entorno = strtolower(trim((string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: '')));
$host = strtolower(trim((string) ($origen['host'] ?? '')));
if (!in_array($entorno, ['dev', 'development', 'local'], true)
    || ($origen['driver'] ?? '') !== 'mysql'
    || ($origen['database'] ?? '') !== 'bd_admongas'
    || !in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
    fwrite(STDERR, "Se requiere una conexión local a bd_admongas para crear el esquema descartable.\n");
    exit(2);
}

$principal = Capsule::connection()->getPdo();
if ($principal->query('SELECT DATABASE()')->fetchColumn() !== 'bd_admongas') {
    fwrite(STDERR, "La base conectada no coincide con bd_admongas.\n");
    exit(2);
}
$esquema = 'portal3_novedades_prueba_' . bin2hex(random_bytes(6));
$principal->exec("CREATE DATABASE `{$esquema}` CHARACTER SET utf8mb4");
$pruebas = 0;

function comprobar(bool $condition, string $message): void
{
    global $pruebas;
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $pruebas++;
}

try {
    $origen['database'] = $esquema;
    $capsule = new Capsule();
    $capsule->addConnection($origen);
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    $db = Capsule::connection();
    foreach ([
        'CREATE TABLE tb_puestos (id INT PRIMARY KEY)',
        'INSERT INTO tb_puestos VALUES (6),(7),(25)',
        'CREATE TABLE tb_usuarios (id INT PRIMARY KEY, id_puesto INT, estatus INT, nombre VARCHAR(80) DEFAULT NULL)',
        'CREATE TABLE modulos (id INT PRIMARY KEY, clave VARCHAR(80), nombre VARCHAR(80), ruta VARCHAR(80), icono VARCHAR(80), activo TINYINT)',
        'CREATE TABLE roles_modulos (id INT AUTO_INCREMENT PRIMARY KEY, puesto_id INT, modulo_id INT, leer TINYINT, crear TINYINT, editar TINYINT, eliminar TINYINT, descargar TINYINT)',
        'CREATE TABLE usuarios_modulos (id INT AUTO_INCREMENT PRIMARY KEY, usuario_id INT, modulo_id INT, leer TINYINT, crear TINYINT, editar TINYINT, eliminar TINYINT, descargar TINYINT)',
        'INSERT INTO tb_usuarios (id,id_puesto,estatus) VALUES (1,25,0),(2,6,0),(3,7,0),(4,6,0)',
        "INSERT INTO modulos VALUES (1,'sistemas-soporte','Soporte','/sistemas/soporte','',1),(2,'sgm','SGM','/sgm','',1),(3,'departamento-operativo','Dirección de Operaciones','/departamento-operativo','',1)",
        'INSERT INTO roles_modulos (puesto_id,modulo_id,leer) VALUES (6,1,1),(7,2,1),(6,3,1)',
        'INSERT INTO usuarios_modulos (usuario_id,modulo_id,leer) VALUES (4,1,0),(4,2,1)',
        'CREATE TABLE modulos_dpto_operativo (id INT PRIMARY KEY, clave VARCHAR(80), nombre VARCHAR(80), ruta VARCHAR(80), icono VARCHAR(80), activo TINYINT)',
        'CREATE TABLE modulos_sub_dpto_operativo (id INT PRIMARY KEY, id_modulo INT, clave VARCHAR(80), nombre VARCHAR(80), ruta VARCHAR(80), icono VARCHAR(80), activo TINYINT)',
        'CREATE TABLE modulos_puestos_do (id INT AUTO_INCREMENT PRIMARY KEY, id_puesto INT, id_modulo INT, leer TINYINT, crear TINYINT, editar TINYINT, eliminar TINYINT, descargar TINYINT)',
        'CREATE TABLE modulos_usuarios_do (id INT AUTO_INCREMENT PRIMARY KEY, id_usuario INT, id_modulo INT, leer TINYINT, crear TINYINT, editar TINYINT, eliminar TINYINT, descargar TINYINT)',
        'CREATE TABLE modulos_sub_puestos_do (id INT AUTO_INCREMENT PRIMARY KEY, id_puesto INT, id_sub_modulo INT)',
        'CREATE TABLE modulos_sub_usuarios_do (id INT AUTO_INCREMENT PRIMARY KEY, id_usuario INT, id_sub_modulo INT)',
        'CREATE TABLE modulos_sub_usuarios_config_do (id INT AUTO_INCREMENT PRIMARY KEY, id_usuario INT, id_modulo INT, modo VARCHAR(20))',
        "INSERT INTO modulos_dpto_operativo VALUES (1,'corporativo','Corporativo','/departamento-operativo/corporativo','',1)",
        "INSERT INTO modulos_sub_dpto_operativo VALUES (1,1,'procedimientos','Procedimientos','/departamento-operativo/procedimientos','',1)",
        'INSERT INTO modulos_puestos_do (id_puesto,id_modulo,leer) VALUES (6,1,1),(7,1,1)',
        'INSERT INTO modulos_sub_puestos_do (id_puesto,id_sub_modulo) VALUES (6,1)',
    ] as $statement) {
        $db->unprepared($statement);
    }

    $aplicarMigracion = static function () use ($db): void {
        $sql = preg_replace('/^--.*$/m', '', file_get_contents(dirname(__DIR__) . '/database/migrations/tb_portal3_novedades.sql'));
        [$schema, $program] = explode('DELIMITER $$', $sql, 2);
        [$program, $initialize] = explode('DELIMITER ;', $program, 2);
        foreach ([...explode(';', $schema), ...explode('$$', $program), ...explode(';', $initialize)] as $statement) {
            if (trim($statement) !== '') {
                $db->getPdo()->query($statement)->closeCursor();
            }
        }
    };
    $aplicarMigracion();
    $service = new NovedadesService();
    $soporte = static fn () => Usuario::findOrFail(2);
    $sgm = static fn () => Usuario::findOrFail(3);
    $individual = static fn () => Usuario::findOrFail(4);
    $parte = static fn (int $modulo, string $titulo): array => [
        'modulo_id' => $modulo, 'titulo' => $titulo, 'resumen' => 'Resumen',
        'version' => '1.2', 'detalle' => 'Detalle de la novedad',
    ];

    $catalogo = $service->catalogo();
    comprobar(isset($catalogo[3], $catalogo[8589934593], $catalogo[17179869185]),
        'El catálogo incluye los módulos generales y los dos niveles operativos.');
    comprobar($service->visibles($individual()) === [0, 2, 3, 8589934593, 17179869185], 'El permiso individual puede conceder y denegar lectura.');
    $datos = [$parte(1, 'Sólo Soporte'), $parte(2, 'Sólo SGM')];
    $solicitud = 'deadbeef-1234-1234-1234-123456789abc';
    $id = $service->guardar(1, 0, 0, $solicitud, [$datos[0]]);
    comprobar($id === $service->guardar(1, 0, 0, $solicitud, [$datos[0]]), 'Reintentar la primera sección conserva el identificador.');
    $borrador = $service->publicacionesAdmin(1, id: $id)['publicaciones'][0];
    comprobar(count($borrador['secciones']) === 1 && $borrador['secciones'][0]['titulo'] === 'Sólo Soporte',
        'Un borrador se puede reabrir después de guardar únicamente su primera sección.');
    comprobar($service->listado($soporte())['pendientes'] === 0, 'El borrador queda fuera de la campana.');
    $service->guardar(1, $id, 1, '', $datos);
    $borrador = $service->publicacionesAdmin(1, id: $id)['publicaciones'][0];
    comprobar($borrador['revision'] === 2 && array_column($borrador['secciones'], 'titulo') === ['Sólo Soporte', 'Sólo SGM'],
        'Guardar la segunda sección conserva la primera dentro del mismo borrador.');
    try {
        $service->publicar(1, $id, 1);
        throw new RuntimeException('Se publicó una revisión obsoleta.');
    } catch (DomainException $error) {
        comprobar($error->getCode() === 409, 'Se rechaza la revisión obsoleta.');
    }
    $service->publicar(1, $id, 2);
    $service->publicar(1, $id, 2);
    comprobar($db->table('portal3_novedades')->count() === 1, 'Publicar dos veces conserva una sola publicación.');
    comprobar(count($service->publicacionesAdmin(1)['publicaciones']) === 1, 'La publicación aparece en Sistemas.');
    $publicada = $service->publicacionesAdmin(1, 'publicada', 'V1.0.0')['publicaciones'][0];
    comprobar($publicada['secciones'][0]['version'] === 'V1.0.0' && $publicada['secciones'][1]['version'] === 'V1.0.0',
        'Cada módulo empieza el consecutivo de versiones por separado.');
    comprobar($service->publicacionesAdmin(1, 'borrador')['publicaciones'] === [], 'Los filtros del administrador se aplican antes de paginar.');
    $busquedaAjena = $service->listado($soporte(), busqueda: 'Sólo SGM');
    comprobar($busquedaAjena['avisos'] === [] && $busquedaAjena['total'] === 0
        && $busquedaAjena['total_sin_busqueda'] === 1,
        'La búsqueda y los totales sólo incluyen secciones visibles para el lector.');
    comprobar(count($service->listado($soporte(), sinLeer: true, busqueda: 'v1')['avisos']) === 1,
        'La búsqueda por versión combina filtros y que la publicación siga pendiente.');
    comprobar($service->listado($soporte())['avisos'][0]['secciones'][0]['titulo'] === 'Sólo Soporte', 'El listado se filtra por permiso.');
    comprobar($service->listado($sgm())['avisos'][0]['secciones'][0]['titulo'] === 'Sólo SGM', 'Otra persona ve el mismo aviso con contenido distinto.');
    comprobar($service->listado($soporte(), modulo: 2)['avisos'] === [], 'El filtro de historial tampoco revela secciones ajenas.');
    comprobar(count($service->detalle($soporte(), $id)['secciones']) === 1, 'El detalle sólo incluye secciones visibles.');
    comprobar($service->listado($soporte())['pendientes'] === 1, 'Una consulta sin confirmación mantiene el contador.');
    comprobar($service->registrarLectura($soporte(), $id) === 0, 'Una apertura confirmada actualiza el contador.');
    comprobar($service->listado($soporte(), sinLeer: true)['avisos'] === [], 'Una lectura confirmada sale de Sin leer.');
    comprobar($service->registrarLectura($soporte(), $id) === 0 && $db->table('portal3_novedad_lecturas')->count() === 1,
        'Una segunda lectura no se duplica.');
    comprobar($service->listado($sgm())['pendientes'] === 1, 'La lectura es individual.');

    $db->table('usuarios_modulos')->insert(['usuario_id' => 3, 'modulo_id' => 2, 'leer' => 0]);
    try {
        $service->detalle($sgm(), $id);
        throw new RuntimeException('Una revocación dejó el detalle disponible.');
    } catch (DomainException $error) {
        comprobar($error->getCode() === 404, 'El detalle directo respeta la revocación.');
    }
    $db->table('usuarios_modulos')->where(['usuario_id' => 3, 'modulo_id' => 2])->update(['leer' => 1]);
    comprobar($service->listado($sgm())['pendientes'] === 0 && count($service->listado($sgm())['avisos']) === 1,
        'Restaurar un permiso deja la publicación previa en el historial sin acumularla.');
    $db->table('usuarios_modulos')->where(['usuario_id' => 4, 'modulo_id' => 1])->delete();
    comprobar(count($service->detalle($individual(), $id)['secciones']) === 2,
        'Al borrar una denegación individual se recupera el alcance heredado.');
    comprobar(count($service->listado($individual(), modulo: 2)['avisos'][0]['secciones']) === 1,
        'Al filtrar el historial se muestran únicamente las secciones del módulo elegido.');
    $anterior = $db->table('portal3_novedad_accesos')->where(['usuario_id' => 3, 'modulo_id' => 2])->value('vigente_desde');
    $db->table('tb_usuarios')->where('id', 3)->update(['id_puesto' => 6]);
    comprobar($anterior === $db->table('portal3_novedad_accesos')->where(['usuario_id' => 3, 'modulo_id' => 2])->value('vigente_desde'),
        'Un cambio de puesto que conserva el permiso individual conserva la vigencia.');
    $db->table('roles_modulos')->where(['puesto_id' => 6, 'modulo_id' => 1])->update(['leer' => 0]);
    comprobar(count($service->detalle($sgm(), $id)['secciones']) === 1, 'Una revocación por puesto afecta también el detalle.');
    $nueva = $service->guardar(1, 0, 0, 'deadbeef-1234-1234-1234-123456789abd', [$parte(0, 'Novedad general')]);
    $service->publicar(1, $nueva, 1);
    $historialAsc = $service->listado($sgm(), limite: 1, orden: 'asc');
    $historialDesc = $service->listado($sgm(), limite: 1);
    comprobar($historialAsc['total'] === 2 && $historialAsc['mas']
        && array_column($historialAsc['avisos'], 'id') === [$id]
        && array_column($historialDesc['avisos'], 'id') === [$nueva],
        'El historial pagina y ordena las publicaciones visibles en el servidor.');
    comprobar($service->listado($soporte())['pendientes'] === 1, 'Una novedad general llega al usuario activo.');
    $db->table('tb_usuarios')->insert(['id' => 5, 'id_puesto' => 6, 'estatus' => 0]);
    comprobar($service->listado(Usuario::findOrFail(5))['pendientes'] === 0, 'Las altas nuevas tampoco acumulan avisos generales.');
    $usuarios = $service->guardar(1, 0, 0, 'deadbeef-1234-1234-1234-123456789abe', [$parte(4294967296, 'Usuarios')]);
    $service->publicar(1, $usuarios, 1);
    comprobar(count($service->detalle(Usuario::findOrFail(1), $usuarios)['secciones']) === 1,
        'El puesto 25 puede leer novedades de Usuarios aunque el módulo no pertenezca al catálogo.');
    comprobar($service->listado($soporte(), modulo: 4294967296)['avisos'] === [], 'Usuarios queda fuera del alcance de otros puestos.');
    $db->table('tb_usuarios')->where('id', 5)->update(['id_puesto' => 25]);
    comprobar($service->listado(Usuario::findOrFail(5))['pendientes'] === 0,
        'Cambiar a Sistemas no suma avisos anteriores de Usuarios.');
    $segunda = $service->guardar(1, 0, 0, 'deadbeef-1234-1234-1234-123456789abf', [$parte(1, 'Segunda de soporte')]);
    $service->publicar(1, $segunda, 1);
    $service->publicar(1, $segunda, 1);
    $version = $service->publicacionesAdmin(1, id: $segunda)['publicaciones'][0]['secciones'][0]['version'];
    comprobar($version === 'V1.0.1', 'La segunda noticia del módulo recibe V1.0.1 y repetir la publicación no la cambia.');
    $parcial = $service->guardar(1, 0, 0, 'deadbeef-1234-1234-1234-123456789aaa', [
        ['modulo_id' => 1, 'detalle' => "• Corregimos el filtro de fechas.\n- Mejoramos la vista del reporte."],
        ['modulo_id' => 2, 'detalle' => 'Actualizamos el menú.'],
    ]);
    $datosParcial = $service->publicacionesAdmin(1, id: $parcial)['publicaciones'][0];
    comprobar($datosParcial['secciones'][0]['titulo'] === 'Actualización de Soporte'
        && $datosParcial['secciones'][0]['resumen'] === 'Corregimos el filtro de fechas.',
        'El borrador genera título y resumen cuando basta con capturar los cambios.');
    foreach ([[], [1, 1], [999], [['2']]] as $seleccion) {
        try {
            $service->publicar(1, $parcial, 1, $seleccion);
            throw new RuntimeException('Se aceptó una selección inválida.');
        } catch (DomainException $error) {
            comprobar($error->getCode() === 422, 'Una selección inválida no publica secciones.');
        }
    }

    $resultado = $service->publicar(1, $parcial, 1, ['1']);
    $publicada = $service->publicacionesAdmin(1, id: $resultado['publicada_id'])['publicaciones'][0];
    $pendiente = $service->publicacionesAdmin(1, id: $parcial)['publicaciones'][0];
    comprobar($resultado['borrador_id'] === $parcial && $publicada['publicado_en'] !== null
        && array_column($publicada['secciones'], 'modulo_id') === [1]
        && $publicada['secciones'][0]['version'] === 'V1.0.2', 'Sólo se publica y versiona el módulo seleccionado.');
    comprobar($pendiente['publicado_en'] === null && $pendiente['revision'] === 2
        && $pendiente['secciones'][0]['modulo_id'] === 2 && $pendiente['secciones'][0]['version'] === '',
        'La sección no seleccionada conserva el borrador y su versión se asigna al publicar.');
    comprobar($service->publicar(1, $parcial, 1, [1]) === $resultado, 'Reintentar la publicación parcial no genera duplicados.');
    $resto = $service->publicar(1, $parcial, 2, [2]);
    comprobar($resto['borrador_id'] === null && $resto['publicada_id'] === $parcial,
        'El borrador puede publicar las secciones restantes en otro momento.');
    comprobar($service->publicar(1, $parcial, 1, [1]) === $resultado, 'Un reintento tardío conserva el comprobante original.');

    $borradores = [];
    for ($i = 1; $i <= 12; $i++) {
        $solicitud = sprintf('deadbeef-1234-1234-4321-%012x', $i);
        $borradores[] = $service->guardar(1, 0, 0, $solicitud, [$parte(1, 'Paginación de prueba')]);
    }
    $primera = $service->publicacionesAdmin(1, 'borrador', 'Paginación de prueba', orden: 'asc');
    $ultima = $service->publicacionesAdmin(99, 'borrador', 'Paginación de prueba', orden: 'asc');
    comprobar($primera['total'] === 12 && $primera['paginas'] === 2 && $primera['mas']
        && array_column($primera['publicaciones'], 'id') === array_slice($borradores, 0, 10),
        'El total y el orden ascendente corresponden a los borradores filtrados.');
    comprobar($ultima['pagina'] === 2 && !$ultima['mas']
        && array_column($ultima['publicaciones'], 'id') === array_slice($borradores, 10),
        'Una página fuera de rango muestra la última página disponible.');
    $ampliada = $service->publicacionesAdmin(1, 'borrador', 'Paginación de prueba', porPagina: 25);
    comprobar($ampliada['paginas'] === 1 && array_column($ampliada['publicaciones'], 'id') === array_reverse($borradores),
        'El tamaño de página y el orden descendente se aplican a toda la consulta.');

    $borrador = $borradores[0];
    try {
        $service->eliminarPublicacion($borrador, 2);
        throw new RuntimeException('Se eliminó un borrador con una revisión desactualizada.');
    } catch (DomainException $error) {
        comprobar($error->getCode() === 409, 'Se rechaza eliminar con una revisión desactualizada.');
    }
    $service->eliminarPublicacion($borrador, 1);
    comprobar($service->publicacionesAdmin(1, id: $borrador)['total'] === 0
        && !$db->table('portal3_novedad_secciones')->where('novedad_id', $borrador)->exists(),
        'Eliminar un borrador también elimina sus secciones.');

    $vacio = $service->guardar(1, 0, 0, 'deadbeef-1234-1234-4321-deadbeefcafe', []);
    comprobar($service->publicacionesAdmin(1, id: $vacio)['publicaciones'][0]['secciones'] === [],
        'Se asigna un ID al borrador antes de agregar módulos.');
    $service->editarSeccionPublicada($nueva, 1, 0, ['detalle' => 'Corrección general']);
    comprobar($service->detalle($soporte(), $nueva)['secciones'][0]['version'] === 'V1.0.0',
        'Editar una sección publicada conserva su versión.');
    comprobar($service->eliminarPublicacion($nueva, 2, 0)
        && $service->publicacionesAdmin(1, id: $nueva)['total'] === 0,
        'Eliminar la última sección publicada retira la novedad del listado.');
    $service->guardar(1, $vacio, 1, '', [$parte(0, 'Segunda novedad general')]);
    $service->publicar(1, $vacio, 2);
    comprobar($service->detalle($soporte(), $vacio)['secciones'][0]['version'] === 'V1.0.1',
        'Retirar la sección publicada conserva el consecutivo del módulo.');

    $submodulo = 17179869185;
    $operativa = $service->guardar(1, 0, 0, 'deadbeef-1234-1234-4321-deadbeefcaff', [$parte($submodulo, 'Procedimientos')]);
    $service->publicar(1, $operativa, 1);
    $administrador = Usuario::findOrFail(1);
    $detalleAdmin = $service->publicacionesAdmin(1, id: $operativa)['publicaciones'][0];
    comprobar($service->conRutas($detalleAdmin['secciones'], $service->visibles($administrador))[0]['ruta'] === ''
        && $service->rutaModuloDesdeNovedad($administrador, $operativa, $submodulo) === '',
        'El permiso de Sistemas para consultar la novedad no concede acceso al submódulo.');
    comprobar($service->rutaModuloDesdeNovedad($soporte(), $operativa, $submodulo) === '/departamento-operativo/procedimientos'
        && $service->rutaModuloDesdeNovedad($soporte(), $operativa, 8589934593) === '',
        'El enlace requiere acceso efectivo y una sección de ese módulo en la novedad.');
    comprobar(count($service->listado($soporte(), modulo: $submodulo, sinLeer: true)['avisos']) === 1
        && $service->listado(Usuario::findOrFail(1), modulo: $submodulo)['avisos'] === [],
        'El aviso operativo se cuenta para quien ya tiene acceso al submódulo.');
    $db->table('modulos_sub_puestos_do')->where('id_puesto', 6)->delete();
    comprobar($service->listado($soporte(), modulo: $submodulo)['avisos'] === [],
        'Revocar el permiso oculta la novedad del submódulo.');
    $db->table('modulos_sub_puestos_do')->insert(['id_puesto' => 6, 'id_sub_modulo' => 1]);
    comprobar(count($service->listado($soporte(), modulo: $submodulo)['avisos']) === 1
        && $service->listado($soporte(), modulo: $submodulo, sinLeer: true)['avisos'] === [],
        'Recuperar el permiso devuelve la novedad al historial sin reactivar el aviso.');

    $pendiente = $service->borradorPendiente();
    comprobar($pendiente !== null
        && $service->iniciarBorrador(1, 'deadbeef-1234-1234-4321-deadbeefcb00', []) === $pendiente,
        'Una solicitud nueva continúa el último borrador pendiente.');
    $service->guardar(1, $pendiente, 1, '', [$parte(0, 'General compartida'), $parte($submodulo, 'Cambio restringido')]);
    $service->publicar(1, $pendiente, 2);
    comprobar(array_column($service->detalle(Usuario::findOrFail(1), $pendiente)['secciones'], 'modulo_id') === [0],
        'Agrupar un aviso general con un submódulo conserva el alcance de cada sección.');

    $porModulo = $service->publicacionesAdmin(1, orden: 'asc', columna: 'modulo');
    $porEstado = $service->listado($soporte(), orden: 'desc', columna: 'estado');
    comprobar($porModulo['publicaciones'] !== [] && $porEstado['avisos'][0]['pendiente'],
        'Los listados ordenan en el servidor por módulo y por estado.');

    $antes = $db->table('portal3_novedad_accesos')->orderBy('usuario_id')->orderBy('modulo_id')->get()->toJson();
    $aplicarMigracion();
    comprobar($antes === $db->table('portal3_novedad_accesos')->orderBy('usuario_id')->orderBy('modulo_id')->get()->toJson()
        && $service->publicacionesAdmin(1, id: $operativa)['total'] === 1,
        'Reaplicar la migración conserva las publicaciones y la vigencia de acceso.');

    $db->unprepared('ALTER TABLE tb_usuarios ADD email VARCHAR(254), ADD recovery_email_binding VARCHAR(96)');
    $db->unprepared('CREATE TABLE op_token_telegram (id INT PRIMARY KEY, id_usuario INT, chat_id BIGINT, estatus TINYINT)');
    $db->unprepared('INSERT INTO op_token_telegram VALUES (1,2,202,1),(2,3,303,1),(3,4,404,0),(4,5,505,1)');
    $db->table('roles_modulos')->where(['puesto_id' => 6, 'modulo_id' => 1])->update(['leer' => 1]);
    $db->table('usuarios_modulos')->insert(['usuario_id' => 2, 'modulo_id' => 2, 'leer' => 0]);
    $db->table('tb_usuarios')->where('id', 3)->update(['id_puesto' => 7]);
    foreach ([2, 3, 4, 5] as $uid) {
        $email = "usuario{$uid}@example.test";
        $nonce = str_repeat('a', 32);
        $db->table('tb_usuarios')->where('id', $uid)->update([
            'email' => $email,
            'recovery_email_binding' => $uid === 4 ? null : $nonce . hash('sha256', $nonce . ':' . $email),
        ]);
    }

    $aviso = $service->guardar(1, 0, 0, 'deadbeef-1234-1234-4321-deadbeefcb01', [
        ['detalle' => "Corrección <validada>\nSe actualizó el listado."] + $parte(1, 'Soporte'),
        ['detalle' => 'Cambio reservado para SGM'] + $parte(2, 'SGM'),
        ['detalle' => 'Cambio de Procedimientos'] + $parte($submodulo, 'Procedimientos'),
    ]);
    $publicadas = [];
    $alPublicar = static function (int $id) use ($service, &$publicadas): void {
        comprobar($service->fechaPublicacion($id) !== null && Capsule::connection()->transactionLevel() === 0,
            'El envío se programa después de confirmar la publicación.');
        $publicadas[] = $id;
    };
    $service->publicar(1, $aviso, 1, alPublicar: $alPublicar);
    $service->publicar(1, $aviso, 1, alPublicar: $alPublicar);
    comprobar($publicadas === [$aviso], 'Reintentar la publicación no vuelve a programar avisos.');

    $db->table('usuarios_modulos')->insert(['usuario_id' => 5, 'modulo_id' => 2, 'leer' => 1]);
    $db->table('portal3_novedad_accesos')->where(['usuario_id' => 5, 'modulo_id' => 2])
        ->update(['vigente_desde' => $db->raw('CURRENT_TIMESTAMP(6) + INTERVAL 1 SECOND')]);
    $telegram = new class extends TelegramService {
        public array $mensajes = [];
        public function __construct() {}
        public function sendMessage(int $chatId, string $mensaje, string $parseMode = 'HTML'): bool
        {
            $this->mensajes[$chatId][] = $mensaje;
            return $chatId !== 303;
        }
    };
    $correo = new class extends EmailService {
        public array $mensajes = [];
        public function __construct() {}
        public function sendHtml(string $to, string $subject, string $bodyHtml, string $altBody = '', bool $verifyTls = false): bool
        {
            $this->mensajes[$to][] = [$bodyHtml, $altBody, $verifyTls];
            return true;
        }
    };

    $directorio = sys_get_temp_dir() . '/portal3-novedades-prueba-' . bin2hex(random_bytes(8));
    $_ENV['APP_URL'] = 'https://portal.example.test';
    try {
        $envios = new NovedadesAvisosService($service, $telegram, $correo, $directorio);
        $envios->enviar($aviso);
        $envios->enviar($aviso);

        comprobar(array_keys($telegram->mensajes) === [202, 303]
            && array_keys($correo->mensajes) === ['usuario2@example.test', 'usuario3@example.test'],
            'Sólo se avisa a contactos verificados con acceso vigente al publicarse.');
        $mensaje = $telegram->mensajes[202][0];
        [$html, $texto, $tls] = $correo->mensajes['usuario2@example.test'][0];
        comprobar(str_contains($mensaje, 'Corrección &lt;validada&gt;') && str_contains($mensaje, 'Cambio de Procedimientos')
            && str_contains($html, 'Corrección &lt;validada&gt;') && str_contains($html, 'Cambio de Procedimientos')
            && !str_contains($mensaje . $html, 'Cambio reservado para SGM')
            && str_contains($texto, '/novedades?aviso=' . $aviso) && $tls,
            'Ambos canales incluyen sólo las secciones autorizadas y un enlace al detalle.');
        comprobar(str_contains($telegram->mensajes[303][0], 'Cambio reservado para SGM')
            && !str_contains($telegram->mensajes[303][0], 'Cambio de Procedimientos')
            && array_map('count', $telegram->mensajes) === [202 => 1, 303 => 1]
            && array_map('count', $correo->mensajes) === ['usuario2@example.test' => 1, 'usuario3@example.test' => 1],
            'Una publicación con varios módulos genera un aviso por canal y destinatario.');
        comprobar(trim((string)file_get_contents($directorio . '/' . $aviso . '/3-telegram.estado')) === 'fallido'
            && trim((string)file_get_contents($directorio . '/' . $aviso . '/3-correo.estado')) === 'aceptado',
            'Un canal fallido queda registrado y no impide entregar por el otro.');
    } finally {
        foreach (glob($directorio . '/' . $aviso . '/*.estado') ?: [] as $archivo) {
            unlink($archivo);
        }
        if (is_dir($directorio . '/' . $aviso)) {
            rmdir($directorio . '/' . $aviso);
            rmdir($directorio);
        }
    }

    echo "OK {$pruebas} comprobaciones en un esquema MariaDB descartable.\n";
} finally {
    $principal->exec("DROP DATABASE `{$esquema}`");
}

