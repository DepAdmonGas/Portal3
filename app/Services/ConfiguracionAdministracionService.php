<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Estacion;
use App\Models\Menu;
use App\Models\MenuCategoria;
use App\Models\Modulo;
use App\Models\ModuloConfig;
use App\Models\ModuloDptoOperativo;
use App\Models\ModuloSubDptoOperativo;
use App\Models\MultiestacionPuesto;
use App\Models\MultiestacionUsuario;
use App\Models\Operativo\RhLocalidad;
use App\Models\Puestos;
use App\Models\Usuario;
use DomainException;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Eloquent\Collection;

final class ConfiguracionAdministracionService
{
    private const CATEGORIAS_CON_ACL_PROPIA = ['SASISOPA', 'Dirección de Operaciones', 'SGM', 'Cursos'];

    public const SECCIONES = [
        'sidebar' => 'Menús laterales',
        'multiestacion' => 'Multiestación',
        'selectores' => 'Selectores por módulo',
    ];

    public function datos(string $seccion): array
    {
        return match ($seccion) {
            'sidebar' => [
                'home' => Menu::query()->with([
                    'categoria:id,nombre',
                    'roles:id,tipo_puesto',
                    'usuarios:id,nombre',
                ])->orderBy('orden')->orderBy('id')
                    ->get(['id', 'nombre', 'ruta', 'icono', 'categoria_id', 'orden', 'activo']),
                'categorias' => MenuCategoria::query()->orderBy('orden')->orderBy('id')->get(['id', 'nombre'])
                    ->map(static fn (MenuCategoria $categoria): array => [
                        'id' => (int)$categoria->id,
                        'nombre' => $categoria->nombre,
                        'reservada' => in_array($categoria->nombre, self::CATEGORIAS_CON_ACL_PROPIA, true),
                    ]),
                'submodulos' => ModuloSubDptoOperativo::query()->with('modulo:id,nombre,activo')->orderBy('nombre')
                    ->get(['id', 'id_modulo', 'nombre', 'ruta', 'activo']),
                'sidebar' => DB::table('modulos_sidebar_do')->get(['id_sub_modulo', 'etiqueta', 'icono', 'orden', 'activo', 'obligatorio']),
                'excepciones' => DB::table('modulos_sidebar_do_usuarios')->get(['id_usuario', 'id_sub_modulo', 'visible', 'orden']),
                'usuarios' => $this->usuarios(),
                'puestos' => Puestos::query()->where('estatus', 0)->orderBy('tipo_puesto')->get(['id', 'tipo_puesto as nombre']),
            ],
            'multiestacion' => $this->ubicaciones() + [
                'usuarios' => $this->usuarios(),
                'porPuesto' => MultiestacionPuesto::query()->get(),
                'porUsuario' => MultiestacionUsuario::query()->get(),
            ],
            'selectores' => $this->ubicaciones() + [
                'selectores' => ModuloConfig::query()->orderBy('modulo_key')->get(),
                'claves' => Modulo::query()->pluck('clave')
                    ->concat(ModuloDptoOperativo::query()->pluck('clave'))
                    ->concat(ModuloSubDptoOperativo::query()->pluck('clave'))
                    ->filter()->unique()->sort()->values(),
            ],
            default => throw new DomainException('El apartado no existe.', 404),
        };
    }

    public function guardar(string $seccion, array $datos, array $permisos): void
    {
        DB::connection()->transaction(function () use ($seccion, $datos, $permisos): void {
            match ($seccion) {
                'sidebar' => $this->guardarSidebar($datos, $permisos),
                'multiestacion' => $this->guardarMultiestacion($datos, $permisos),
                'selectores' => $this->guardarSelector($datos, $permisos),
                default => throw new DomainException('El apartado no existe.', 404),
            };
        }, 3);
    }

    private function guardarSidebar(array $datos, array $permisos): void
    {
        $ambito = $datos['ambito'] ?? null;
        if ($ambito === 'home') {
            $this->guardarMenuHome($datos, $permisos);
            return;
        }

        $id = $this->entero($datos['id'] ?? null, 1, 'entrada del menú');
        if (!in_array($ambito, ['operativo', 'usuario'], true)) {
            throw new DomainException('Elige el menú que quieres configurar.', 422);
        }
        $submodulo = ModuloSubDptoOperativo::query()->lockForUpdate()->find($id);
        if (!$submodulo) {
            throw new DomainException('El submódulo ya no existe.', 404);
        }

        if ($ambito === 'operativo') {
            $tabla = DB::table('modulos_sidebar_do');
            $existe = (clone $tabla)->where('id_sub_modulo', $id)->exists();
            $this->exigir($permisos, $existe ? 'editar' : 'crear');
            $activo = $this->bandera($datos['activo'] ?? null);
            $obligatorio = $this->bandera($datos['obligatorio'] ?? null);
            if ($obligatorio && !$activo) {
                throw new DomainException('Un submódulo obligatorio debe estar visible.', 422);
            }
            $tabla->updateOrInsert(['id_sub_modulo' => $id], [
                'id_modulo_do' => $submodulo->id_modulo,
                'etiqueta' => $this->texto($datos['etiqueta'] ?? null, 100, 'etiqueta'),
                'icono' => $this->icono($datos['icono'] ?? null),
                'orden' => $this->entero($datos['orden'] ?? null, 0, 'orden'),
                'activo' => $activo,
                'obligatorio' => $obligatorio,
            ]);
            return;
        }

        $usuario = $this->entero($datos['usuario'] ?? null, 1, 'usuario');
        if (!Usuario::query()->whereKey($usuario)->where('estatus', 0)->exists()) {
            throw new DomainException('Elige un usuario activo.', 422);
        }
        $identidad = ['id_sub_modulo' => $id, 'id_usuario' => $usuario];
        $tabla = DB::table('modulos_sidebar_do_usuarios');
        $existe = (clone $tabla)->where($identidad)->exists();
        $modo = $datos['modo'] ?? null;
        if ($modo === 'heredar') {
            $this->exigir($permisos, 'eliminar');
            $tabla->where($identidad)->delete();
            return;
        }

        $this->exigir($permisos, $existe ? 'editar' : 'crear');
        if (!in_array($modo, ['mostrar', 'ocultar'], true)) {
            throw new DomainException('Elige cómo mostrar el submódulo.', 422);
        }
        $tabla->updateOrInsert($identidad, [
            'visible' => $modo === 'mostrar',
            'orden' => $this->entero($datos['orden'] ?? null, 0, 'orden'),
        ]);
    }

    private function guardarMenuHome(array $datos, array $permisos): void
    {
        $entrada = null;
        $idOriginal = $datos['id'] ?? '';
        if ($idOriginal !== '' && $idOriginal !== null) {
            $id = $this->entero($idOriginal, 1, 'entrada del menú');
            $entrada = Menu::query()->lockForUpdate()->find($id);
            if (!$entrada) {
                throw new DomainException('La entrada del menú ya no existe.', 404);
            }
        }
        $this->exigir($permisos, $entrada ? 'editar' : 'crear');

        $nombre = $this->texto($datos['nombre'] ?? null, 100, 'nombre', true);
        $ruta = $this->rutaMenu($datos['ruta'] ?? null);
        $categoriaId = $this->entero($datos['categoria_id'] ?? null, 1, 'categoría');
        $categoria = MenuCategoria::query()->find($categoriaId);
        $categoriaReservada = $categoria && in_array($categoria->nombre, self::CATEGORIAS_CON_ACL_PROPIA, true);
        if (!$categoria || ($categoriaReservada && (!$entrada || (int)$entrada->categoria_id !== $categoriaId))) {
            throw new DomainException('Selecciona una categoría disponible.', 422);
        }
        $orden = $this->entero($datos['orden'] ?? null, 0, 'orden');
        $activo = $this->bandera($datos['activo'] ?? null);
        $icono = $this->icono($datos['icono'] ?? null) ?? '';
        $puestos = $this->ids($datos['puestos_ids'] ?? [], Puestos::class);
        $usuarios = $this->ids($datos['usuarios_ids'] ?? [], Usuario::class);

        if ($puestos !== [] && Puestos::query()->where('estatus', 0)->whereIn('id', $puestos)->count() !== count($puestos)) {
            throw new DomainException('La selección incluye puestos inactivos o no disponibles.', 422);
        }
        if ($usuarios !== [] && Usuario::query()->where('estatus', 0)->whereIn('id', $usuarios)->count() !== count($usuarios)) {
            throw new DomainException('La selección incluye usuarios inactivos o no disponibles.', 422);
        }
        $asignadoPorModulo = $entrada && DB::table('modulos_menu')->where('menu_id', $entrada->getKey())->exists();
        if ($puestos === [] && $usuarios === [] && !$asignadoPorModulo) {
            throw new DomainException('Asigna al menos un puesto o usuario para mostrar esta entrada.', 422);
        }

        if (!$entrada) {
            $entrada = new Menu();
            $entrada->timestamps = false;
            $entrada->fill([
                'nombre' => $nombre,
                'ruta' => $ruta,
                'icono' => $icono,
                'categoria_id' => $categoriaId,
                'padre_id' => null,
                'orden' => $orden,
                'activo' => $activo,
            ]);
            $entrada->save();
        } else {
            $entrada->timestamps = false;
            $entrada->update([
                'nombre' => $nombre,
                'ruta' => $ruta,
                'icono' => $icono,
                'categoria_id' => $categoriaId,
                'orden' => $orden,
                'activo' => $activo,
            ]);
        }

        $entrada->roles()->sync($puestos);
        $accesosUsuario = array_fill_keys($usuarios, ['tipo' => 'permitir']);
        $denegados = DB::table('usuarios_menus')->where('menu_id', $entrada->getKey())
            ->where('tipo', 'denegar')->pluck('usuario_id')->map(static fn ($id): int => (int)$id)->all();
        foreach ($denegados as $usuarioDenegado) {
            if (!in_array($usuarioDenegado, $usuarios, true)) {
                $accesosUsuario[$usuarioDenegado] = ['tipo' => 'denegar'];
            }
        }
        $entrada->usuarios()->sync($accesosUsuario);
    }

    private function rutaMenu(mixed $valor): string
    {
        $ruta = $this->texto($valor, 255, 'ruta', true);
        if (!str_starts_with($ruta, '/') || str_starts_with($ruta, '//')
            || preg_match('/[\r\n\\\\]/', $ruta) || str_contains($ruta, '..')) {
            throw new DomainException('Escribe una ruta interna de Portal3 que comience con /.', 422);
        }
        return $ruta;
    }

    private function guardarMultiestacion(array $datos, array $permisos): void
    {
        $ambito = $datos['ambito'] ?? null;
        $id = $this->entero($datos['id'] ?? null, 1, 'puesto o usuario');
        [$modelo, $campo, $sujeto] = match ($ambito) {
            'puesto' => [MultiestacionPuesto::class, 'id_puesto', Puestos::query()],
            'usuario' => [MultiestacionUsuario::class, 'id_usuario', Usuario::query()->where('estatus', 0)],
            default => throw new DomainException('Elige si la configuración es para un puesto o un usuario.', 422),
        };
        if (!$sujeto->lockForUpdate()->find($id)) {
            throw new DomainException('El puesto o usuario ya no está disponible.', 404);
        }

        $fila = $modelo::query()->where($campo, $id)->first();
        $this->exigir($permisos, $fila ? 'editar' : 'crear');
        $valores = ['activo' => $this->bandera($datos['activo'] ?? null)];
        foreach ([
            'estaciones' => Estacion::class,
            'departamentos_puestos' => Puestos::class,
            'departamentos_localidades' => RhLocalidad::class,
        ] as $nombre => $catalogo) {
            $campoDatos = $datos[$nombre] ?? [];
            $modo = is_array($campoDatos) ? ($campoDatos['modo'] ?? null) : null;
            $valores[$nombre] = match ($modo) {
                'heredar' => null,
                'sin-lista' => [],
                'seleccionar' => $this->ids($campoDatos['ids'] ?? null, $catalogo, true),
                default => throw new DomainException('Elige el alcance para cada catálogo.', 422),
            };
        }
        if ($fila) {
            $fila->update($valores);
        } else {
            $modelo::query()->create([$campo => $id] + $valores);
        }
    }

    private function guardarSelector(array $datos, array $permisos): void
    {
        $clave = $this->texto($datos['modulo_key'] ?? null, 100, 'clave del módulo', true);
        if (!preg_match('/\A[a-z0-9][a-z0-9-]*\z/', $clave)) {
            throw new DomainException('La clave admite letras minúsculas, números y guiones.', 422);
        }
        $fila = ModuloConfig::query()->where('modulo_key', $clave)->lockForUpdate()->first();
        if ($clave === 'reportes') {
            throw new DomainException('Reportes usa el selector de gestoría. Edita la clave gestoria.', 422);
        }
        $claveOriginal = $datos['id'] ?? '';
        if (($claveOriginal === '' && $fila) || ($claveOriginal !== '' && (!$fila || $claveOriginal !== $clave))) {
            throw new DomainException('Vuelve a seleccionar el módulo antes de guardar.', 409);
        }
        $this->exigir($permisos, $fila ? 'editar' : 'crear');
        $tipo = $datos['tipo'] ?? null;
        $catalogo = $datos['tipo_departamento'] ?? null;
        if (!in_array($tipo, ['stations_only', 'stations_and_departments'], true)
            || !in_array($catalogo, [null, '', 'puestos', 'localidades'], true)
            || ($tipo === 'stations_and_departments' && empty($catalogo))) {
            throw new DomainException('Selecciona el tipo de selector y su catálogo.', 422);
        }

        $valores = [
            'tipo' => $tipo,
            'tipo_departamento' => $catalogo ?: null,
            'estaciones_soportadas' => $this->ids($datos['estaciones_soportadas'] ?? null, Estacion::class),
            'departamentos_soportados' => $tipo === 'stations_and_departments'
                ? $this->ids($datos['departamentos_soportados'] ?? null, $catalogo === 'puestos' ? Puestos::class : RhLocalidad::class)
                : null,
            'allow_all' => $this->bandera($datos['allow_all'] ?? null),
            'placeholder' => $this->texto($datos['placeholder'] ?? null, 150, 'texto del selector'),
            'activo' => $this->bandera($datos['activo'] ?? null),
        ];
        if ($fila) {
            $fila->update($valores);
        } else {
            ModuloConfig::query()->create(['modulo_key' => $clave] + $valores);
        }
    }

    private function ubicaciones(): array
    {
        return [
            'estaciones' => Estacion::query()->orderBy('numlista')->get(['id', 'nombre']),
            'puestos' => Puestos::query()->orderBy('tipo_puesto')->get(['id', 'tipo_puesto as nombre']),
            'localidades' => RhLocalidad::query()->orderBy('numlista')->get(['id', 'localidad as nombre']),
        ];
    }

    private function usuarios(): Collection
    {
        return Usuario::query()->where('estatus', 0)->with('puesto:id,tipo_puesto')->orderBy('nombre')
            ->get(['id', 'nombre', 'id_puesto']);
    }

    private function exigir(array $permisos, string $accion): void
    {
        if (empty($permisos[$accion])) {
            throw new DomainException('No tienes permiso para guardar esta configuración.', 403);
        }
    }

    private function entero(mixed $valor, int $minimo, string $campo): int
    {
        $entero = is_int($valor) || is_string($valor)
            ? filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimo, 'max_range' => 2147483647]]) : false;
        if ($entero === false) {
            throw new DomainException('Revisa el campo ' . $campo . '.', 422);
        }
        return $entero;
    }

    private function ids(mixed $entrada, string $modelo, bool $obligatorio = false): array
    {
        if (!is_array($entrada) || !array_is_list($entrada) || count($entrada) > 1000 || ($obligatorio && $entrada === [])) {
            throw new DomainException('Revisa la selección del catálogo.', 422);
        }
        $ids = array_values(array_unique(array_map(fn ($id) => $this->entero($id, 1, 'selección'), $entrada)));
        if ($modelo::query()->whereIn('id', $ids)->count() !== count($ids)) {
            throw new DomainException('Una de las opciones ya no pertenece al catálogo seleccionado.', 422);
        }
        return $ids;
    }

    private function bandera(mixed $valor): bool
    {
        if (!in_array($valor, [true, false, 0, 1], true)) {
            throw new DomainException('Revisa las opciones de estado.', 422);
        }
        return (bool)$valor;
    }

    private function texto(mixed $valor, int $maximo, string $campo, bool $obligatorio = false): ?string
    {
        if ($valor === null && !$obligatorio) {
            return null;
        }
        if (!is_string($valor) || mb_strlen(trim($valor)) > $maximo || ($obligatorio && trim($valor) === '')) {
            throw new DomainException('Revisa el campo ' . $campo . '.', 422);
        }
        $valor = trim($valor);
        return $valor === '' ? null : $valor;
    }

    private function icono(mixed $valor): ?string
    {
        $icono = $this->texto($valor, 50, 'icono');
        if ($icono !== null && !preg_match('/\Ati ti-[a-z0-9-]+\z/', $icono)) {
            throw new DomainException('Escribe un icono Tabler, por ejemplo ti ti-box.', 422);
        }
        return $icono;
    }
}
