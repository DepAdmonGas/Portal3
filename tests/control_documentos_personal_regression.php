<?php

declare(strict_types=1);

namespace App\Services {
    final class TelegramService
    {
        public static function notificar(int $stationId, int $userId, string $message): void {}
    }
}

namespace {
    use App\Core\Session;
    use App\Models\Operativo\RhPersonal;
    use App\Services\ControlDocumentosPersonalService as PersonalService;
    use Illuminate\Database\Capsule\Manager as Capsule;
    use Illuminate\Database\Schema\Blueprint;

    require_once __DIR__ . '/../vendor/autoload.php';

    $capsule = new Capsule();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    $db = $capsule->getConnection();

    foreach ([
        'tb_puestos' => 'id INTEGER PRIMARY KEY, tipo_puesto TEXT',
        'tb_usuarios' => 'id INTEGER PRIMARY KEY, nombre TEXT, id_gas INTEGER, id_puesto INTEGER',
        'tb_estaciones' => 'id INTEGER PRIMARY KEY, nombre TEXT, numlista INTEGER, estatus INTEGER',
        'op_rh_localidades' => 'id INTEGER PRIMARY KEY, localidad TEXT, numlista INTEGER',
        'op_rh_puestos' => 'id INTEGER PRIMARY KEY, puesto TEXT',
        'tb_multiestacion_usuario' => 'id_usuario INTEGER, activo INTEGER, estaciones TEXT, departamentos_localidades TEXT',
        'tb_multiestacion_puesto' => 'id_puesto INTEGER, activo INTEGER',
        'tb_modulos_config' => 'modulo_key TEXT, tipo TEXT, activo INTEGER, estaciones_soportadas TEXT, departamentos_soportados TEXT, tipo_departamento TEXT',
    ] as $table => $definition) {
        $db->statement("CREATE TABLE {$table} ({$definition})");
    }
    $db->getSchemaBuilder()->create('op_rh_personal', static function (Blueprint $table): void {
        $table->increments('id');
        $table->integer('id_estacion');
        $table->date('fecha_ingreso');
        $table->integer('no_colaborador');
        $table->text('nombre_completo');
        $table->integer('puesto');
        $table->double('sd');
        $table->integer('estado');
        $table->text('documentos');
        foreach (array_keys(PersonalService::DOCUMENT_TYPES) as $document) {
            $table->text($document);
        }
    });

    $db->table('tb_puestos')->insert(['id' => 13, 'tipo_puesto' => 'Operaciones']);
    $db->table('tb_usuarios')->insert(['id' => 1, 'nombre' => 'Operador de prueba', 'id_gas' => 101, 'id_puesto' => 13]);
    $db->table('tb_estaciones')->insert(['id' => 101, 'nombre' => 'Estación de prueba', 'numlista' => 1, 'estatus' => 0]);
    $db->table('op_rh_localidades')->insert([
        ['id' => 1, 'localidad' => 'Estación de prueba', 'numlista' => 1],
        ['id' => 9, 'localidad' => 'Autolavado', 'numlista' => 10],
        ['id' => 11, 'localidad' => 'Otro departamento', 'numlista' => 12],
    ]);
    $db->table('op_rh_puestos')->insert(['id' => 6, 'puesto' => 'Auxiliar']);
    $db->table('tb_multiestacion_usuario')->insert([
        'id_usuario' => 1, 'activo' => 1, 'estaciones' => '[101]', 'departamentos_localidades' => '[9]',
    ]);
    $db->table('tb_modulos_config')->insert([
        'modulo_key' => 'control-documentos-personal', 'tipo' => 'stations_and_departments', 'activo' => 1,
        'estaciones_soportadas' => '[101]', 'departamentos_soportados' => '[9,11]', 'tipo_departamento' => 'localidades',
    ]);

    $_SESSION = [
        'usuario' => ['id' => 1, 'id_estacion' => 101, 'multiestacion' => true],
        'module_context' => ['control-documentos-personal' => ['id_estacion' => null, 'id_depto' => 9]],
        'permisos_do' => ['recursos-humanos' => ['leer' => 1, 'crear' => 1, 'editar' => 1]],
    ];

    $assert = static function (bool $passed, string $message): void {
        if (!$passed) throw new RuntimeException($message);
        echo "PASS {$message}\n";
    };

    $input = ['fecha_ingreso' => '2026-12-16', 'no_colaborador' => '', 'nombre_completo' => 'Persona de prueba', 'puesto' => 6];
    $assert(PersonalService::addPersonal($input, []) === null, 'El selector departamental por sí solo no autoriza un alta en Checador');
    $assert(PersonalService::addPersonal($input + ['id_estacion' => '9'], []) === null, 'El identificador de una localidad no sustituye a la estación física en el alta');

    $person = RhPersonal::create(array_fill_keys(array_keys(PersonalService::DOCUMENT_TYPES), '') + [
        'id_estacion' => 9,
        'fecha_ingreso' => $input['fecha_ingreso'],
        'no_colaborador' => 0,
        'nombre_completo' => $input['nombre_completo'],
        'puesto' => $input['puesto'],
        'sd' => 0,
        'estado' => 1,
        'documentos' => '',
    ]);
    $id = $person->id;

    Session::set('module_context', ['control-documentos-personal' => ['id_estacion' => 1, 'id_depto' => null]]);
    $input['nombre_completo'] = 'Nombre actualizado';
    $assert(PersonalService::editPersonal($id, $input, []), 'Edición con número pendiente y sin reenviar la localidad');
    $person->refresh();
    $assert($person->nombre_completo === 'Nombre actualizado' && $person->id_estacion === 9 && $person->no_colaborador === 0, 'La edición conserva la localidad del expediente');
    $input['no_colaborador'] = '1,234';
    $assert(PersonalService::editPersonal($id, $input, []) && $person->refresh()->no_colaborador === 1234, 'La edición permite asignar el número posteriormente');
    $input['no_colaborador'] = '2147483648';
    $assert(isset(PersonalService::validatePersonalInput($input)['no_colaborador']), 'Un número fuera del rango de almacenamiento se rechaza en la validación');

    $input['no_colaborador'] = '';
    $assert(PersonalService::addPersonal($input + ['id_estacion' => 11], []) === null, 'El alta se limita a localidades autorizadas');
    $assert(!PersonalService::editPersonal($id, $input + ['id_estacion' => 11], []) && $person->refresh()->id_estacion === 9, 'La edición se limita a localidades autorizadas');
    $_SESSION['permisos_do']['recursos-humanos'] = ['leer' => 1];
    $assert(PersonalService::addPersonal($input, []) === null, 'El alta requiere permiso de creación');
    $assert(!PersonalService::editPersonal($id, $input, []), 'La edición requiere permiso de edición');
}
