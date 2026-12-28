<?php

namespace App\Controllers;

use App\Core\View;
use App\Core\Breadcrumb;
use App\Core\JsonResponse;
use App\Core\PasswordService;
use App\Core\Session;

use App\Models\Usuario;
use App\Models\Estacion;
use App\Models\Puestos;
use App\Models\ModulosUsuarios;
use App\Models\ModuloDptoOperativo;
use App\Models\ModuloUsuarioDptoOperativo;
use App\Models\Operativo\TokenTelegram;
use App\Services\AssistedRecoveryService;
use App\Services\RecoveryEmailService;
use App\Services\UserCredentialsService;
use Illuminate\Database\Capsule\Manager as Capsule;

class UsuarioController extends BaseController
{
    /**
     * Vista principal de usuarios.
     */
    public function index(): void
    {
        if (!$this->tieneAccesoUsuarios()) {
            header('Location: /home');
            exit;
        }

        // Compatibilidad con enlaces antiguos: conserva el filtro y limpia la URL.
        if (array_key_exists('idEstacion', $_GET)) {
            $legacyStationId = $_GET['idEstacion'];
            $selectedStationId = is_numeric($legacyStationId) && (int)$legacyStationId > 0
                ? (int)$legacyStationId
                : null;

            if ($selectedStationId !== null
                && !Estacion::where('id', $selectedStationId)->exists()) {
                $selectedStationId = null;
            }

            Session::set($this->filtroEstacionSessionKey(), $selectedStationId);
            header('Location: /usuarios', true, 303);
            exit;
        }

        $idestacion = Session::get($this->filtroEstacionSessionKey());
        if ($idestacion !== null
            && !Estacion::where('id', (int)$idestacion)->exists()) {
            Session::set($this->filtroEstacionSessionKey(), null);
            $idestacion = null;
        }

        /**
         * Catálogo de estaciones.
         */
        $estaciones = Estacion::select([
            'id',
            'numlista',
            'nombre',
            'razonsocial',
            'estatus'
        ])
            ->orderBy('numlista')
            ->get();

        /**
         * Catálogo de puestos.
         */
        $puestos = Puestos::select([
            'id',
            'tipo_puesto',
            'estatus'
        ])
            ->orderBy('tipo_puesto')
            ->get();

        $title = 'Usuarios';

        Breadcrumb::add('Home', '/home');
        Breadcrumb::add($title, '');

        $data = [
            'title' => $title,

            'idestacion' => $idestacion,

            'pageTopControls' => 'usuarios-estaciones',

            'estaciones' => $estaciones,

            'puestos' => $puestos,

            'links' => [
                '/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css'
            ],

            'scripts' => [
                '/js/vendor.min.js',
                '/libs/datatables.net/js/jquery.dataTables.min.js',

                '/js/usuarios/datatable.init.js?v=' . time(),

                '/js/usuarios/index.actions.init.js?v=' . time()
            ]
        ];

        View::render(
            'usuario/index',
            $data,
            'main'
        );
    }


    /**
     * Datos del DataTable.
     */
    public function datatableUsuarios(): void
    {
        if (!$this->tieneAccesoUsuarios()) {

            JsonResponse::custom([
                'success' => false,
                'message' => 'No autorizado.',
                'data' => []
            ]);

            return;
        }

        try {

            $administratorId = (int) $this->userId();
            $idestacion = Session::get($this->filtroEstacionSessionKey());
            $idestacion = $idestacion !== null ? (int)$idestacion : null;

            $columnasSeguridad = array_intersect(
                ['two_factor_enabled', 'recovery_email_binding'],
                Capsule::schema()->getColumnListing('tb_usuarios')
            );

            $usuarios = Usuario::select([
                'id',
                'nombre',
                'email',
                'telefono',
                'id_gas',
                'id_puesto',
                'usuario',
                'estatus',
                ...$columnasSeguridad,
            ])
                ->addSelect(['recovery_telegram' => TokenTelegram::query()
                    ->select('id')
                    ->whereColumn('id_usuario', 'tb_usuarios.id')
                    ->where('chat_id', '>', 0)
                    ->limit(1)])
                ->addSelect(['no_modulos' => ModulosUsuarios::query()
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('usuario_id', 'tb_usuarios.id')])
                ->addSelect(['no_modulos_activos' => ModulosUsuarios::query()
                    ->join('modulos', 'modulos.id', '=', 'usuarios_modulos.modulo_id')
                    ->selectRaw('COUNT(DISTINCT modulos.id)')
                    ->whereColumn('usuarios_modulos.usuario_id', 'tb_usuarios.id')
                    ->where('usuarios_modulos.leer', 1)
                    ->where('modulos.activo', 1)])
                ->addSelect(['no_modulos_total' => \App\Models\Modulo::query()
                    ->selectRaw('COUNT(*)')
                    ->where('modulos.activo', 1)])
                ->addSelect(['no_modulos_operativo' => ModuloUsuarioDptoOperativo::query()
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('id_usuario', 'tb_usuarios.id')])
                ->addSelect(['no_modulos_operativo_activos' => ModuloUsuarioDptoOperativo::query()
                    ->join('modulos_dpto_operativo', 'modulos_dpto_operativo.id', '=', 'modulos_usuarios_do.id_modulo')
                    ->selectRaw('COUNT(DISTINCT modulos_dpto_operativo.id)')
                    ->whereColumn('modulos_usuarios_do.id_usuario', 'tb_usuarios.id')
                    ->where('modulos_usuarios_do.leer', 1)
                    ->where('modulos_dpto_operativo.activo', 1)])
                ->addSelect(['no_modulos_operativo_total' => ModuloDptoOperativo::query()
                    ->selectRaw('COUNT(*)')
                    ->where('modulos_dpto_operativo.activo', 1)])
                ->with([
                    'estacion:id,razonsocial',
                    'puesto:id,tipo_puesto'
                ])
                ->when(
                    $idestacion,
                    function ($query) use ($idestacion) {

                        $query->where(
                            'id_gas',
                            $idestacion
                        );
                    }
                )
                ->orderByDesc('id')
                ->get()
                ->map(
                    function ($usuario) use ($administratorId) {

                        $hasTelegram = $usuario->recovery_telegram !== null;

                        return [
                            'id' => $usuario->id,

                            'nombre' => $usuario->nombre,

                            'no_modulos' => (int) $usuario->no_modulos,

                            'no_modulos_activos' => (int) $usuario->no_modulos_activos,

                            'no_modulos_total' => (int) $usuario->no_modulos_total,

                            'no_modulos_operativo' => (int) $usuario->no_modulos_operativo,

                            'no_modulos_operativo_activos' => (int) $usuario->no_modulos_operativo_activos,

                            'no_modulos_operativo_total' => (int) $usuario->no_modulos_operativo_total,

                            'email' => $usuario->email,

                            'telefono' => $usuario->telefono,

                            'id_gas' => $usuario->id_gas,

                            'id_puesto' => $usuario->id_puesto,

                            'usuario' => $usuario->usuario,

                            'razonsocial' =>
                            $usuario->estacion?->razonsocial,

                            'puesto' =>
                            $usuario->puesto?->tipo_puesto,

                            'autenticacion_dos_pasos' => $usuario->hasTwoFactorEnabled(),
                            'correo_verificado' => RecoveryEmailService::isAvailable($usuario)
                                && RecoveryEmailService::verifiedAddress($usuario) !== null,
                            'telegram_vinculado' => $hasTelegram,
                            'estatus' => $usuario->estatus,
                            'recuperacion_asistida' => (int) $usuario->estatus === 0
                                && (int) $usuario->id !== $administratorId,
                        ];
                    }
                )
                ->values();

            JsonResponse::custom([
                'success' => true,
                'data' => $usuarios
            ]);
        } catch (\Throwable $e) {

            JsonResponse::custom([
                'success' => false,
                'message' => 'No fue posible cargar los usuarios.',
                'data' => []
            ]);
        }
    }

    /** Guarda el filtro de estación sin añadirlo a la URL del navegador. */
    public function actualizarFiltroEstacion(): void
    {
        if (!$this->tieneAccesoUsuarios()) {
            JsonResponse::custom([
                'success' => false,
                'message' => 'No autorizado.',
            ], 403);
            return;
        }

        $data = $this->requestData();
        $valor = $data['idEstacion'] ?? $data['idestacion'] ?? $data['id_estacion'] ?? null;

        if ($valor === null || $valor === '') {
            Session::set($this->filtroEstacionSessionKey(), null);
            JsonResponse::custom(['success' => true, 'idEstacion' => null]);
            return;
        }

        if (!is_numeric($valor) || (int)$valor <= 0) {
            JsonResponse::custom([
                'success' => false,
                'message' => 'La estación seleccionada no es válida.',
            ], 422);
            return;
        }

        $idEstacion = (int)$valor;
        if (!Estacion::where('id', $idEstacion)->exists()) {
            JsonResponse::custom([
                'success' => false,
                'message' => 'La estación seleccionada no existe.',
            ], 422);
            return;
        }

        Session::set($this->filtroEstacionSessionKey(), $idEstacion);
        JsonResponse::custom(['success' => true, 'idEstacion' => $idEstacion]);
    }


    /**
     * Obtener usuario para edición.
     */
    public function obtenerUsuario(): void
    {
        if (!$this->tieneAccesoUsuarios()) {

            JsonResponse::custom([
                'success' => false,
                'message' => 'No autorizado.'
            ]);

            return;
        }

        $id = isset($_GET['id'])
            && is_numeric($_GET['id'])
            ? (int) $_GET['id']
            : 0;

        if ($id <= 0) {

            JsonResponse::custom([
                'success' => false,
                'message' => 'Usuario no válido.'
            ]);

            return;
        }

        $usuario = Usuario::find($id);

        if (!$usuario) {

            JsonResponse::custom([
                'success' => false,
                'message' => 'El usuario no existe.'
            ]);

            return;
        }

        JsonResponse::custom([
            'success' => true,

            'data' => [
                'id' => $usuario->id,

                'nombre' => $usuario->nombre,

                'email' => $usuario->email,
                'correo_verificado' => RecoveryEmailService::verifiedAddress($usuario) !== null,

                'telefono' => $usuario->telefono,

                'id_gas' => $usuario->id_gas,

                'id_puesto' => $usuario->id_puesto,

                'usuario' => $usuario->usuario,

                'fecha_nacimiento' =>
                $usuario->fecha_nacimiento,

                'estado_civil' =>
                $usuario->estado_civil,

                'seguro_social' =>
                $usuario->seguro_social,

                'domicilio' =>
                $usuario->domicilio,

                'fecha_ingreso' =>
                $usuario->fecha_ingreso,

                'responsabilidad_sgm' =>
                $usuario->responsabilidad_sgm,

                'estatus' =>
                $usuario->estatus
            ]
        ]);
    }


    /**
     * Crear usuario.
     */
    public function crearUsuario(): void
    {
        if (!$this->tieneAccesoUsuarios()) {
            JsonResponse::forbidden('No autorizado.');
        }

        try {
            $data = $this->requestData();
            $this->validarDatosUsuario($data);
            $username = is_string($data['usuario'] ?? null) ? trim($data['usuario']) : '';
            if (!UserCredentialsService::isValidUsername($username)) {
                JsonResponse::validation('Escribe un nombre de usuario válido.', ['usuario' => 'Usa de 3 a 50 letras, números, punto, guion o guion bajo.']);
            }

            $resultado = UserCredentialsService::withUsernameLock($username, function () use ($data): array {
                return Capsule::transaction(function () use ($data): array {
                    $errores = UserCredentialsService::validate($data);
                    if ($errores) {
                        return ['errores' => $errores];
                    }

                    $usuario = new Usuario();
                    $this->asignarDatosUsuario($usuario, $data);
                    $usuario->usuario = trim($data['usuario']);
                    $usuario->email = trim((string) ($data['email'] ?? ''));
                    $usuario->firma = '';
                    $usuario->bitacora_app = 0;
                    $usuario->estatus = 0;
                    PasswordService::assign($usuario, $data['password']);
                    $usuario->save();

                    return ['id' => $usuario->id];
                }, 3);
            });

            if (isset($resultado['errores'])) {
                $errores = $resultado['errores'];
                JsonResponse::validation(reset($errores), $errores);
            }

            JsonResponse::success('Usuario creado correctamente.', $resultado);
        } catch (\Throwable) {
            JsonResponse::serverError('No fue posible crear el usuario.');
        }
    }

    /**
     * Actualizar usuario.
     */
    public function actualizarUsuario(): void
    {
        if (!$this->tieneAccesoUsuarios()) {
            JsonResponse::forbidden('No autorizado.');
        }

        try {
            $data = $this->requestData();
            $id = (int) ($data['id'] ?? 0);
            if ($id <= 0) {
                JsonResponse::error('Usuario no válido.');
            }
            $this->validarDatosUsuario($data);
            $username = is_string($data['usuario'] ?? null) ? trim($data['usuario']) : '';
            if ($username !== '' && !UserCredentialsService::isValidUsername($username)) {
                JsonResponse::validation('Escribe un nombre de usuario válido.', ['usuario' => 'Usa de 3 a 50 letras, números, punto, guion o guion bajo.']);
            }

            $update = fn(): array => Capsule::transaction(function () use ($id, $data): array {
                    $usuario = Usuario::query()->lockForUpdate()->find($id);
                    if ($usuario === null) {
                        return ['estado' => 404];
                    }

                    $errores = UserCredentialsService::validate($data, $usuario);
                    if ($errores) {
                        return ['errores' => $errores];
                    }

                    $this->asignarDatosUsuario($usuario, $data);
                    UserCredentialsService::applyUpdate($usuario, $data);
                    $usuario->save();

                    return ['estado' => 200];
                }, 3);
            $resultado = $username !== ''
                ? UserCredentialsService::withUsernameLock($username, $update)
                : $update();

            if (isset($resultado['errores'])) {
                $errores = $resultado['errores'];
                JsonResponse::validation(reset($errores), $errores);
            }
            if ($resultado['estado'] === 404) {
                JsonResponse::notFound('El usuario no existe.');
            }
            JsonResponse::success('Usuario actualizado correctamente.');
        } catch (\Throwable) {
            JsonResponse::serverError('No fue posible actualizar el usuario.');
        }
    }

    private function asignarDatosUsuario(Usuario $usuario, array $data): void
    {
        $usuario->nombre = trim((string) $data['nombre']);
        $usuario->telefono = trim((string) ($data['telefono'] ?? ''));
        $usuario->id_gas = (int) $data['id_gas'];
        $usuario->id_puesto = (int) $data['id_puesto'];
        $usuario->fecha_nacimiento = $data['fecha_nacimiento'];
        $usuario->estado_civil = trim((string) ($data['estado_civil'] ?? ''));
        $usuario->seguro_social = trim((string) ($data['seguro_social'] ?? ''));
        $usuario->domicilio = trim((string) ($data['domicilio'] ?? ''));
        $usuario->fecha_ingreso = $data['fecha_ingreso'];
        $usuario->responsabilidad_sgm = trim((string) ($data['responsabilidad_sgm'] ?? ''));
    }

    /**
     * Baja lógica.
     */
    public function eliminarUsuario(): void
    {
        if (!$this->tieneAccesoUsuarios()) {

            JsonResponse::custom([
                'success' => false,
                'type' => 'error',
                'message' => 'No autorizado.'
            ]);

            return;
        }

        try {

            $data = $this->requestData();

            $id = isset($data['id'])
                ? (int) $data['id']
                : 0;

            if ($id <= 0) {

                JsonResponse::custom([
                    'success' => false,
                    'type' => 'error',
                    'message' => 'Usuario no válido.'
                ]);

                return;
            }

            $usuario = Usuario::find($id);

            if (!$usuario) {

                JsonResponse::custom([
                    'success' => false,
                    'type' => 'error',
                    'message' => 'El usuario no existe.'
                ]);

                return;
            }

            if ((int) $usuario->estatus !== 0) {

                JsonResponse::custom([
                    'success' => false,
                    'type' => 'warning',
                    'message' => 'El usuario ya se encuentra eliminado.'
                ]);

                return;
            }

            $usuario->estatus = 1;

            $usuario->save();

            JsonResponse::custom([
                'success' => true,
                'type' => 'success',
                'message' => 'Usuario eliminado correctamente.'
            ]);
        } catch (\Throwable $e) {

            JsonResponse::custom([
                'success' => false,
                'type' => 'error',
                'message' => 'No fue posible eliminar el usuario.'
            ]);
        }
    }


    /**
     * Validación de acceso.
     *
     * Solo id_puesto = 25.
     */
    private function tieneAccesoUsuarios(): bool
    {
        return AssistedRecoveryService::isAdministrator((int) $this->userId());
    }

    private function filtroEstacionSessionKey(): string
    {
        return 'usuarios_filtro_estacion_' . (int)$this->userId();
    }


    /**
     * Obtener JSON enviado por Axios.
     */
    private function requestData(): array
    {
        $input = json_decode(
            file_get_contents('php://input'),
            true
        );

        if (is_array($input)) {
            return $input;
        }

        return $_POST ?? [];
    }


    private function validarDatosUsuario(array $data): void
    {
        $errores = [];
        foreach (['nombre', 'fecha_nacimiento', 'fecha_ingreso'] as $campo) {
            if (!is_string($data[$campo] ?? null) || trim($data[$campo]) === '') {
                $errores[$campo] = 'Este campo es obligatorio.';
            }
        }
        foreach (['id_gas', 'id_puesto'] as $campo) {
            if (!filter_var($data[$campo] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                $errores[$campo] = 'Selecciona una opción válida.';
            }
        }
        if ($errores) {
            JsonResponse::validation('Completa correctamente los campos obligatorios.', $errores);
        }

        if (!Estacion::whereKey((int) $data['id_gas'])->exists()) {
            JsonResponse::validation('La estación seleccionada no existe.', ['id_gas' => 'Selecciona una estación válida.']);
        }
        if (!Puestos::whereKey((int) $data['id_puesto'])->exists()) {
            JsonResponse::validation('El puesto seleccionado no existe.', ['id_puesto' => 'Selecciona un puesto válido.']);
        }
    }

}
