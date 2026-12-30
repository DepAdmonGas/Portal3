<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Modulo;
use App\Models\ModuloDptoOperativo;
use App\Models\ModuloSubDptoOperativo;
use App\Models\Usuario;
use DomainException;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Query\Builder;

final class NovedadesService
{
    private const PUBLICACIONES = 'portal3_novedades';
    private const SECCIONES = 'portal3_novedad_secciones';
    private const LECTURAS = 'portal3_novedad_lecturas';
    private const ACCESOS = 'portal3_novedad_accesos';
    // Usuarios se autoriza por puesto y no tiene una fila en el catálogo general.
    private const MODULO_USUARIOS = 4294967296;

    // Espacios separados para catálogos que tienen identificadores INT independientes.
    private const MODULO_OPERATIVO = 8589934592;
    private const SUBMODULO_OPERATIVO = 17179869184;

    public function catalogo(): array
    {
        return [0 => 'Novedad general', self::MODULO_USUARIOS => 'Usuarios'] + Modulo::query()
            ->where('activo', 1)->orderBy('nombre')->pluck('nombre', 'id')->all()
            + $this->catalogoOperativo();
    }

    public function gruposCatalogo(array $catalogo): array
    {
        return [
            'Portal3' => array_filter($catalogo, fn (int $id): bool => $id < self::MODULO_OPERATIVO, ARRAY_FILTER_USE_KEY),
            'Departamento Operativo' => array_filter($catalogo, fn (int $id): bool => $id >= self::MODULO_OPERATIVO, ARRAY_FILTER_USE_KEY),
        ];
    }

    private function catalogoOperativo(): array
    {
        $catalogo = [];
        $modulos = ModuloDptoOperativo::query()->where('activo', 1)->orderBy('nombre')
            ->with(['submenus' => fn ($q) => $q->where('activo', 1)->orderBy('nombre')])->get();
        foreach ($modulos as $modulo) {
            $etiqueta = 'Departamento Operativo · ' . $modulo->nombre;
            $catalogo[self::MODULO_OPERATIVO + $modulo->id] = $etiqueta;
            foreach ($modulo->submenus as $submodulo) {
                $catalogo[self::SUBMODULO_OPERATIVO + $submodulo->id] = $etiqueta . ' · ' . $submodulo->nombre;
            }
        }
        return $catalogo;
    }

    public function visibles(Usuario $usuario): array
    {
        $permisos = ModuloService::getPermisos($usuario->id);
        $modulos = Modulo::query()->where('activo', 1)->pluck('clave', 'id');
        $disponibles = [0];
        if ((int) $usuario->id_puesto === AssistedRecoveryService::ADMIN_POSITION) {
            $disponibles[] = self::MODULO_USUARIOS;
        }
        foreach ($modulos as $id => $clave) {
            if (!empty($permisos[$clave]['leer']) && ($clave !== 'sistemas' || (int) $usuario->id_puesto === 25)) {
                $disponibles[] = (int) $id;
            }
        }
        foreach (ModuloDptoOperativoService::getPermisos($usuario->id) as $modulo) {
            if (empty($modulo['leer'])) {
                continue;
            }
            $disponibles[] = self::MODULO_OPERATIVO + (int) $modulo['id_modulo'];
            foreach ($modulo['submenus'] as $submodulo) {
                $disponibles[] = self::SUBMODULO_OPERATIVO + (int) $submodulo['id_sub_modulo'];
            }
        }

        return array_map('intval', DB::table(self::ACCESOS)
            ->where('usuario_id', $usuario->id)->where('habilitado', 1)
            ->whereIn('modulo_id', $disponibles)->pluck('modulo_id')->all());
    }

    public function listado(
        Usuario $usuario,
        int $pagina = 1,
        ?int $modulo = null,
        int $limite = 15,
        bool $sinLeer = false,
        string $busqueda = '',
        string $orden = 'desc',
        string $columna = 'fecha',
        bool $incluirPendientesCampana = false
    ): array {
        $visibles = $this->visibles($usuario);
        $modulosListado = $modulo === null ? $visibles : array_values(array_intersect($visibles, [$modulo]));
        $base = $this->publicadas($modulosListado);
        if ($sinLeer) {
            $base->whereIn('n.id', $this->pendientes($usuario, $modulosListado)->select('n.id'));
        }
        $totalSinBusqueda = (clone $base)->count('n.id');
        $this->buscar($base, $busqueda, $modulosListado);
        $total = $busqueda === '' ? $totalSinBusqueda : (clone $base)->count('n.id');
        $orden = $orden === 'asc' ? 'asc' : 'desc';
        $catalogo = $this->catalogo();
        $pendientes = $this->pendientes($usuario, $visibles);
        if ($columna === 'estado') {
            $idsPendientes = (clone $pendientes)->select('n.id');
            $base->orderByRaw('n.id IN (' . $idsPendientes->toSql() . ') ' . $orden, $idsPendientes->getBindings());
        } else {
            $this->ordenarListado($base, $columna, $orden, $catalogo, $modulosListado);
        }
        $filas = $base->orderBy('n.id', $orden)
            ->forPage($pagina, $limite)->get(['n.id', 'n.publicado_en']);
        $ids = $filas->pluck('id')->all();
        $totalPendientes = $pendientes->count();
        $pendientesPagina = $this->pendientes($usuario, $modulosListado)->whereIn('n.id', $ids)->pluck('n.id')->all();
        $idsCampana = $pendientesPagina;
        if ($incluirPendientesCampana && count($idsCampana) < min($limite, $totalPendientes)) {
            $filasCampana = $this->pendientes($usuario, $modulosListado)
                ->orderByDesc('n.publicado_en')->orderByDesc('n.id')->limit($limite)
                ->get(['n.id', 'n.publicado_en']);
            $idsCampana = $filasCampana->pluck('id')->all();
            $filas = $filas->concat($filasCampana)->unique('id');
        }
        $secciones = $this->secciones($filas->pluck('id')->all(), $modulosListado)->get([
            'novidad.novedad_id', 'novidad.modulo_id', 'novidad.titulo', 'novidad.version', 'novidad.resumen',
        ])->groupBy('novedad_id');
        $idsSinLeer = array_merge($pendientesPagina, $idsCampana);
        $avisos = [];

        foreach ($filas as $fila) {
            $partes = $secciones->get($fila->id);
            if ($partes === null) {
                continue;
            }
            $avisos[$fila->id] = [
                'id' => (int) $fila->id,
                'fecha' => $fila->publicado_en,
                'pendiente' => in_array($fila->id, $idsSinLeer, true),
                'secciones' => $partes->map(fn ($parte) => $this->presentarSeccion($parte, $catalogo))->all(),
            ];
        }

        return [
            'avisos' => array_values(array_intersect_key($avisos, array_flip($ids))),
            'pendientes' => $totalPendientes,
            'mas' => $pagina * $limite < $total,
            'total' => $total,
            'total_sin_busqueda' => $totalSinBusqueda,
            'modulos' => array_intersect_key($catalogo, array_flip($visibles)),
        ] + ($incluirPendientesCampana ? [
            'avisos_pendientes' => array_values(array_intersect_key($avisos, array_flip($idsCampana))),
        ] : []);
    }

    public function detalle(Usuario $usuario, int $id): array
    {
        $visibles = $this->visibles($usuario);
        $fila = $this->publicadas($visibles)->where('n.id', $id)->first(['n.id', 'n.publicado_en']);
        $secciones = $this->secciones([$id], $visibles)->get();
        if (!$fila || $secciones->isEmpty()) {
            throw new DomainException('Esta novedad ya no está disponible.', 404);
        }

        $catalogo = $this->catalogo();
        return [
            'id' => (int) $fila->id,
            'fecha' => $fila->publicado_en,
            'secciones' => $this->conRutas($secciones->map(fn ($parte) => $this->presentarSeccion($parte, $catalogo))->all(), $visibles),
        ];
    }

    public function destinatariosAviso(int $id): iterable
    {
        $accesos = $this->accesosAlPublicar($id);

        return Usuario::query()->select('id')->where('estatus', 0)
            ->whereIn('id', $accesos->select('a.usuario_id'))
            ->lazyById(100);
    }

    public function fechaPublicacion(int $id): ?string
    {
        return DB::table(self::PUBLICACIONES)->where('id', $id)->value('publicado_en');
    }

    public function cambiosParaAviso(Usuario $usuario, int $id, array $catalogo): array
    {
        $modulos = $this->accesosAlPublicar($id)->where('a.usuario_id', $usuario->id)->pluck('a.modulo_id')->all();
        $visibles = array_intersect($this->visibles($usuario), $modulos);
        if ($visibles === []) {
            return [];
        }

        return $this->secciones([$id], $visibles)->get()
            ->map(fn ($parte): array => $this->presentarSeccion($parte, $catalogo))->all();
    }

    private function accesosAlPublicar(int $id): Builder
    {
        return DB::table(self::ACCESOS . ' as a')
            ->join(self::SECCIONES . ' as s', 's.modulo_id', '=', 'a.modulo_id')
            ->join(self::PUBLICACIONES . ' as n', 'n.id', '=', 's.novedad_id')
            ->where('n.id', $id)->whereNotNull('n.publicado_en')->whereNull('s.eliminado_en')
            ->where('a.habilitado', 1)->whereColumn('a.vigente_desde', '<=', 'n.publicado_en');
    }

    public function conRutas(array $secciones, array $modulosVisibles): array
    {
        $generales = $operativos = $submodulos = [];
        $rutas = [];
        foreach (array_intersect(array_column($secciones, 'modulo_id'), $modulosVisibles) as $id) {
            if ($id >= self::SUBMODULO_OPERATIVO) {
                $submodulos[] = $id - self::SUBMODULO_OPERATIVO;
            } elseif ($id >= self::MODULO_OPERATIVO) {
                $operativos[] = $id - self::MODULO_OPERATIVO;
            } elseif ($id === self::MODULO_USUARIOS) {
                $rutas[$id] = '/usuarios';
            } elseif ($id > 0) {
                $generales[] = $id;
            }
        }

        if ($generales) {
            $rutas += Modulo::query()->where('activo', 1)->whereIn('id', $generales)->pluck('ruta', 'id')->all();
        }
        if ($operativos) {
            foreach (ModuloDptoOperativo::query()->where('activo', 1)->whereIn('id', $operativos)->pluck('ruta', 'id') as $id => $ruta) {
                $rutas[self::MODULO_OPERATIVO + $id] = $ruta;
            }
        }
        if ($submodulos) {
            $catalogo = ModuloSubDptoOperativo::query()->where('activo', 1)->whereIn('id', $submodulos)
                ->whereHas('modulo', fn ($q) => $q->where('activo', 1))->get(['id', 'clave', 'ruta']);
            foreach ($catalogo as $submodulo) {
                if ($submodulo->ruta) {
                    $rutas[self::SUBMODULO_OPERATIVO + $submodulo->id] = ModuloDptoOperativoService::resolverRutaSubmodulo($submodulo->toArray());
                }
            }
        }

        return array_map(static function (array $seccion) use ($rutas): array {
            $ruta = $rutas[$seccion['modulo_id']] ?? '';
            $seccion['ruta'] = preg_match('~\A/(?!/)[^\\x00-\\x20\\x7F]+\z~', $ruta) && !str_contains($ruta, '\\') ? $ruta : '';
            return $seccion;
        }, $secciones);
    }

    public function rutaModuloDesdeNovedad(Usuario $usuario, int $id, int $modulo): string
    {
        $visibles = $this->visibles($usuario);
        if (!in_array($modulo, $visibles, true) || !$this->secciones([$id], [$modulo])->exists()) {
            return '';
        }

        return $this->conRutas([['modulo_id' => $modulo]], $visibles)[0]['ruta'];
    }

    public function registrarLectura(Usuario $usuario, int $id): int
    {
        $visibles = $this->visibles($usuario);
        if (!$this->publicadas($visibles)->where('n.id', $id)->exists()) {
            throw new DomainException('Esta novedad ya no está disponible.', 404);
        }

        DB::table(self::LECTURAS)->insertOrIgnore(['novedad_id' => $id, 'usuario_id' => $usuario->id]);
        return $this->pendientes($usuario, $visibles)->count();
    }

    public function registrarTodasLecturas(Usuario $usuario): int
    {
        $pendientes = $this->pendientes($usuario, $this->visibles($usuario))->pluck('n.id')->all();
        foreach (array_chunk($pendientes, 250) as $lote) {
            DB::table(self::LECTURAS)->insertOrIgnore(array_map(
                static fn ($id): array => ['novedad_id' => (int) $id, 'usuario_id' => (int) $usuario->id],
                $lote
            ));
        }
        return $this->pendientes($usuario, $this->visibles($usuario))->count();
    }

    public function publicacionesAdmin(
        int $pagina,
        string $estado = '',
        string $busqueda = '',
        ?int $id = null,
        int $porPagina = 10,
        string $orden = 'desc',
        string $columna = 'fecha'
    ): array {
        $base = DB::table(self::PUBLICACIONES . ' as n')
            ->leftJoin('tb_usuarios as autor', 'autor.id', '=', 'n.autor_id')
            ->leftJoin('tb_usuarios as editor', 'editor.id', '=', 'n.publicado_por')
            ->where(fn (Builder $q) => $q->whereNull('n.publicado_en')
                ->orWhereExists(fn (Builder $s) => $s->selectRaw('1')->from(self::SECCIONES . ' as s')
                    ->whereColumn('s.novedad_id', 'n.id')->whereNull('s.eliminado_en')));
        if ($estado === 'borrador') {
            $base->whereNull('n.publicado_en');
        }
        if ($estado === 'publicada') {
            $base->whereNotNull('n.publicado_en');
        }
        if ($id !== null) {
            $base->where('n.id', $id);
        }
        $porPagina = in_array($porPagina, [10, 25, 50, 100], true) ? $porPagina : 10;
        $orden = $orden === 'asc' ? 'asc' : 'desc';
        $totalSinBusqueda = (clone $base)->count('n.id');
        $this->buscar($base, $busqueda);
        $total = $busqueda === '' ? $totalSinBusqueda : (clone $base)->count('n.id');
        $paginas = max(1, (int) ceil($total / $porPagina));
        $pagina = max(1, min($pagina, $paginas));
        $catalogo = $this->catalogo();
        $this->ordenarListado($base, $columna, $orden, $catalogo);
        $lista = $base->orderBy('n.id', $orden)->forPage($pagina, $porPagina)->get([
                'n.id', 'n.creado_en', 'n.publicado_en', 'n.revision', 'autor.nombre as autor', 'editor.nombre as editor',
            ]);
        $secciones = $this->secciones($lista->pluck('id')->all())->get()->groupBy('novedad_id');

        return [
            'publicaciones' => $lista->map(function ($fila) use ($catalogo, $secciones) {
                return [
                    'id' => (int) $fila->id,
                    'creado_en' => $fila->creado_en,
                    'publicado_en' => $fila->publicado_en,
                    'revision' => (int) $fila->revision,
                    'autor' => $fila->autor,
                    'editor' => $fila->editor,
                    'secciones' => $secciones->get($fila->id, collect())
                        ->map(fn ($parte) => $this->presentarSeccion($parte, $catalogo))->all(),
                ];
            })->all(),
            'mas' => $pagina < $paginas,
            'total' => $total,
            'total_sin_busqueda' => $totalSinBusqueda,
            'pagina' => $pagina,
            'paginas' => $paginas,
        ];
    }

    public function borradorPendiente(): ?int
    {
        $id = DB::table(self::PUBLICACIONES)->whereNull('publicado_en')->orderByDesc('id')->value('id');
        return $id === null ? null : (int) $id;
    }

    public function iniciarBorrador(int $autor, string $solicitud, mixed $secciones): int
    {
        $conexion = DB::connection();
        $bloqueo = 'portal3-novedades-borrador:' . substr(hash('sha256', $conexion->getDatabaseName()), 0, 30);
        if ((int) $conexion->selectOne('SELECT GET_LOCK(?, 5) AS adquirido', [$bloqueo], false)->adquirido !== 1) {
            throw new DomainException('Hay otra solicitud de borrador en curso. Inténtalo de nuevo.', 409);
        }
        try {
            return $this->borradorPendiente() ?? $this->guardar($autor, 0, 0, $solicitud, $secciones);
        } finally {
            $conexion->selectOne('SELECT RELEASE_LOCK(?)', [$bloqueo], false);
        }
    }

    public function guardar(int $autor, int $id, int $revision, string $solicitud, mixed $secciones): int
    {
        $partes = $secciones === [] ? [] : $this->validarSecciones($secciones);
        return DB::connection()->transaction(function () use ($autor, $id, $revision, $solicitud, $partes): int {
            if ($id === 0) {
                if (!preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $solicitud)) {
                    throw new DomainException('Actualiza la página y vuelve a guardar el borrador.', 422);
                }
                $creado = DB::table(self::PUBLICACIONES)->insertOrIgnore([
                    'autor_id' => $autor, 'solicitud' => $solicitud,
                ]);
                $id = (int) DB::table(self::PUBLICACIONES)->where(['autor_id' => $autor, 'solicitud' => $solicitud])
                    ->lockForUpdate()->value('id');
                if (!$creado) {
                    return $id;
                }
            } else {
                $fila = DB::table(self::PUBLICACIONES)->where('id', $id)->lockForUpdate()->first();
                if (!$fila || $fila->publicado_en !== null || (int) $fila->revision !== $revision) {
                    throw new DomainException('El borrador cambió. Vuelve a abrirlo antes de guardar.', 409);
                }
                DB::table(self::PUBLICACIONES)->where('id', $id)->increment('revision');
                DB::table(self::SECCIONES)->where('novedad_id', $id)->delete();
            }

            foreach ($partes as &$parte) {
                $parte['novedad_id'] = $id;
            }
            unset($parte);
            if ($partes !== []) {
                DB::table(self::SECCIONES)->insert($partes);
            }
            return $id;
        }, 3);
    }

    public function editarSeccionPublicada(int $id, int $revision, int $modulo, mixed $seccion): void
    {
        if (!is_array($seccion)) {
            throw new DomainException('Revisa los datos de la sección.', 422);
        }
        $seccion['modulo_id'] = $modulo;
        $datos = $this->validarSecciones([$seccion])[0];
        unset($datos['modulo_id'], $datos['posicion']);

        DB::connection()->transaction(function () use ($id, $revision, $modulo, $datos): void {
            $publicacion = DB::table(self::PUBLICACIONES)->where('id', $id);
            $fila = (clone $publicacion)->lockForUpdate()->first();
            if (!$fila || $fila->publicado_en === null || (int) $fila->revision !== $revision) {
                throw new DomainException('La publicación cambió. Actualiza la página antes de editarla.', 409);
            }
            $seccion = DB::table(self::SECCIONES)->where(['novedad_id' => $id, 'modulo_id' => $modulo])
                ->whereNull('eliminado_en');
            if (!$seccion->exists()) {
                throw new DomainException('La sección no está disponible.', 404);
            }
            $seccion->update($datos);
            $publicacion->increment('revision');
        }, 3);
    }

    public function eliminarPublicacion(int $id, int $revision, ?int $modulo = null): bool
    {
        return DB::connection()->transaction(function () use ($id, $revision, $modulo): bool {
            $publicacion = DB::table(self::PUBLICACIONES)->where('id', $id);
            $fila = (clone $publicacion)->lockForUpdate()->first();
            if (!$fila) {
                throw new DomainException('La publicación no está disponible.', 404);
            }
            if ((int) $fila->revision !== $revision) {
                throw new DomainException('El registro cambió. Actualiza el listado antes de eliminarlo.', 409);
            }

            $secciones = DB::table(self::SECCIONES)->where('novedad_id', $id)->whereNull('eliminado_en')
                ->when($modulo !== null, fn (Builder $q) => $q->where('modulo_id', $modulo));
            if ($fila->publicado_en === null && $modulo === null) {
                $secciones->delete();
                $publicacion->delete();
                return true;
            }

            $afectadas = $fila->publicado_en === null
                ? $secciones->delete()
                : $secciones->update(['eliminado_en' => DB::raw('CURRENT_TIMESTAMP(6)')]);
            if ($afectadas === 0) {
                throw new DomainException('El registro ya no está disponible.', 404);
            }
            $publicacion->increment('revision');
            return $fila->publicado_en !== null && !$this->secciones([$id])->exists();
        }, 3);
    }

    public function publicar(int $autor, int $id, int $revision, mixed $seleccion = null, ?callable $alPublicar = null): array
    {
        $modulosElegidos = $this->validarSeleccion($seleccion);
        $conexion = DB::connection();
        $bloqueo = 'portal3-novedades:' . substr(hash('sha256', $conexion->getDatabaseName()), 0, 40);
        $resultado = $conexion->selectOne('SELECT GET_LOCK(?, 5) AS adquirido', [$bloqueo], false);
        if ((int) ($resultado->adquirido ?? 0) !== 1) {
            throw new DomainException('Hay otra publicación en curso. Inténtalo de nuevo.', 409);
        }

        try {
            $publicacion = $conexion->transaction(function () use ($autor, $id, $revision, $modulosElegidos): array {
                $fila = DB::table(self::PUBLICACIONES)->where('id', $id)->lockForUpdate()->first();
                if (!$fila) {
                    throw new DomainException('El borrador no está disponible.', 404);
                }
                // Las solicitudes de borrador usan UUID con guiones. Esta clave sólo se genera aquí.
                $clave = substr(hash('sha256', json_encode([$id, $revision, $modulosElegidos], JSON_THROW_ON_ERROR)), 0, 36);
                $publicacionPrevia = DB::table(self::PUBLICACIONES)->where('autor_id', $autor)
                    ->where('solicitud', $clave)->whereNotNull('publicado_en')->value('id');
                if ($publicacionPrevia !== null) {
                    return ['publicada_id' => (int) $publicacionPrevia, 'borrador_id' => $id];
                }

                if ($fila->publicado_en !== null) {
                    if ($modulosElegidos !== null && $modulosElegidos !== $this->idsSecciones($id)) {
                        throw new DomainException('El borrador se publicó con otra selección.', 409);
                    }
                    return ['publicada_id' => $id, 'borrador_id' => null];
                }

                if ((int) $fila->revision !== $revision) {
                    throw new DomainException('El borrador cambió. Vuelve a abrirlo antes de publicar.', 409);
                }

                $modulos = $this->idsSecciones($id);
                $elegidos = $modulosElegidos ?? $modulos;
                if (!$elegidos || array_diff($elegidos, $modulos) || array_diff($elegidos, array_keys($this->catalogo()))) {
                    throw new DomainException('Revisa los módulos del borrador antes de publicar.', 422);
                }

                $borradorId = null;
                $publicadaId = $id;
                if ($elegidos !== $modulos) {
                    $borradorId = $id;
                    $publicadaId = (int) DB::table(self::PUBLICACIONES)->insertGetId([
                        'autor_id' => $autor, 'solicitud' => $clave,
                    ]);
                    DB::table(self::SECCIONES)->where('novedad_id', $id)->whereIn('modulo_id', $elegidos)
                        ->update(['novedad_id' => $publicadaId]);
                    DB::table(self::PUBLICACIONES)->where('id', $id)->increment('revision');
                }

                $this->asignarVersiones($publicadaId, $elegidos);
                DB::table(self::PUBLICACIONES)->where('id', $publicadaId)->update([
                    'publicado_en' => DB::raw('CURRENT_TIMESTAMP(6)'),
                    'publicado_por' => $autor,
                ]);
                return ['publicada_id' => $publicadaId, 'borrador_id' => $borradorId, 'publicada_ahora' => true];
            }, 3);
        } finally {
            $conexion->selectOne('SELECT RELEASE_LOCK(?)', [$bloqueo], false);
        }

        if (!empty($publicacion['publicada_ahora'])) {
            if ($alPublicar !== null) {
                $alPublicar($publicacion['publicada_id']);
            }
            unset($publicacion['publicada_ahora']);
        }

        return $publicacion;
    }

    private function idsSecciones(int $id): array
    {
        $ids = array_map('intval', $this->secciones([$id])->pluck('modulo_id')->all());
        sort($ids);
        return $ids;
    }

    private function validarSeleccion(mixed $entrada): ?array
    {
        if ($entrada === null) {
            return null;
        }
        if (!is_array($entrada) || !array_is_list($entrada) || !$entrada || count($entrada) > 12) {
            throw new DomainException('Selecciona al menos una sección para publicar.', 422);
        }

        $modulos = [];
        foreach ($entrada as $id) {
            $modulo = (is_int($id) || is_string($id)) ? filter_var($id, FILTER_VALIDATE_INT) : false;
            if ($modulo === false || $modulo < 0 || isset($modulos[$modulo])) {
                throw new DomainException('La selección de módulos no es válida.', 422);
            }
            $modulos[$modulo] = true;
        }
        $ids = array_keys($modulos);
        sort($ids);
        return $ids;
    }

    private function asignarVersiones(int $id, array $modulos): void
    {
        $anteriores = DB::table(self::SECCIONES . ' as s')
            ->join(self::PUBLICACIONES . ' as n', 'n.id', '=', 's.novedad_id')
            ->whereNotNull('n.publicado_en')->whereIn('s.modulo_id', $modulos)
            ->get(['s.modulo_id', 's.version'])->groupBy('modulo_id');

        foreach ($modulos as $modulo) {
            $historial = $anteriores->get($modulo, collect());
            $numero = $historial->count();
            foreach ($historial as $seccion) {
                if (preg_match('/\Av1\.0\.([0-9]{1,10})\z/i', (string) $seccion->version, $coincidencia)) {
                    $numero = max($numero, (int) $coincidencia[1] + 1);
                } elseif (preg_match('/\Av([1-9][0-9]{0,9})\z/i', (string) $seccion->version, $coincidencia)) {
                    $numero = max($numero, (int) $coincidencia[1]);
                }
            }
            DB::table(self::SECCIONES)->where('novedad_id', $id)->where('modulo_id', $modulo)
                ->update(['version' => 'V1.0.' . $numero]);
        }
    }

    private function ordenarListado(Builder $consulta, string $columna, string $orden, array $catalogo, ?array $visibles = null): void
    {
        if (in_array($columna, ['publicacion', 'modulo'], true)) {
            $seccion = DB::table(self::SECCIONES . ' as s')
                ->whereColumn('s.novedad_id', 'n.id')->whereNull('s.eliminado_en')
                ->when($visibles !== null, fn (Builder $q) => $q->whereIn('s.modulo_id', $visibles))
                ->orderBy('s.posicion')->limit(1);
            if ($columna === 'publicacion') {
                $seccion->select('s.titulo');
            } else {
                $seccion->selectRaw(
                    "CONVERT(COALESCE(JSON_VALUE(?, CONCAT('\$.\"', s.modulo_id, '\"')), 'Módulo retirado') USING utf8mb4) COLLATE utf8mb4_unicode_ci",
                    [json_encode((object) $catalogo, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)]
                );
            }
            $consulta->orderBy($seccion, $orden);
            return;
        }

        $campo = match ($columna) {
            'id' => 'n.id',
            'responsable' => $visibles === null ? DB::raw("COALESCE(NULLIF(editor.nombre, ''), NULLIF(autor.nombre, ''), 'Sin registro')") : 'n.publicado_en',
            'estado' => DB::raw('n.publicado_en IS NOT NULL'),
            default => DB::raw('COALESCE(n.publicado_en, n.creado_en)'),
        };
        if ($columna !== 'id') {
            $consulta->orderBy($campo, $orden);
        }
    }

    private function buscar(Builder $consulta, string $busqueda, ?array $modulos = null): void
    {
        if ($busqueda === '') {
            return;
        }
        $patron = '%' . strtr($busqueda, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $versionAnterior = preg_match('/\Av1\.0\.([0-9]{1,10})\z/i', $busqueda, $coincidencia)
            ? 'v' . ((int) $coincidencia[1] + 1) : null;
        $consulta->whereExists(fn (Builder $q) => $q->selectRaw('1')->from(self::SECCIONES . ' as busqueda')
            ->whereColumn('busqueda.novedad_id', 'n.id')->whereNull('busqueda.eliminado_en')
            ->when($modulos !== null, fn (Builder $q) => $q->whereIn('busqueda.modulo_id', $modulos))
            ->where(fn (Builder $q) => $q->whereRaw("busqueda.titulo LIKE ? ESCAPE '!'", [$patron])
                ->orWhereRaw("busqueda.resumen LIKE ? ESCAPE '!'", [$patron])
                ->orWhereRaw("busqueda.version LIKE ? ESCAPE '!'", [$patron])
                ->when($versionAnterior !== null, fn (Builder $q) => $q->orWhere('busqueda.version', $versionAnterior))));
    }

    private function publicadas(array $visibles): Builder
    {
        return DB::table(self::PUBLICACIONES . ' as n')->whereNotNull('n.publicado_en')
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from(self::SECCIONES . ' as s')
                ->whereColumn('s.novedad_id', 'n.id')->whereNull('s.eliminado_en')->whereIn('s.modulo_id', $visibles));
    }

    private function pendientes(Usuario $usuario, array $visibles): Builder
    {
        return DB::table(self::PUBLICACIONES . ' as n')->whereNotNull('n.publicado_en')
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from(self::LECTURAS . ' as l')
                ->where('l.usuario_id', $usuario->id)->whereColumn('l.novedad_id', 'n.id'))
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from(self::SECCIONES . ' as s')
                ->join(self::ACCESOS . ' as a', 'a.modulo_id', '=', 's.modulo_id')
                ->where('a.usuario_id', $usuario->id)->where('a.habilitado', 1)
                ->whereColumn('a.vigente_desde', '<=', 'n.publicado_en')
                ->whereColumn('s.novedad_id', 'n.id')->whereNull('s.eliminado_en')->whereIn('s.modulo_id', $visibles));
    }

    private function secciones(array $ids, ?array $modulos = null): Builder
    {
        return DB::table(self::SECCIONES . ' as novidad')->whereIn('novedad_id', $ids)->whereNull('eliminado_en')
            ->when($modulos !== null, fn (Builder $q) => $q->whereIn('modulo_id', $modulos))
            ->orderBy('posicion');
    }

    private function presentarSeccion(object $parte, array $catalogo): array
    {
        $version = strtoupper($parte->version ?? '');
        if (preg_match('/\AV([1-9][0-9]{0,9})\z/', $version, $coincidencia)) {
            $version = 'V1.0.' . ((int) $coincidencia[1] - 1);
        }
        return [
            'modulo_id' => (int) $parte->modulo_id,
            'modulo' => $catalogo[$parte->modulo_id] ?? 'Módulo retirado',
            'titulo' => $parte->titulo,
            'version' => $version,
            'resumen' => $parte->resumen,
        ] + (isset($parte->detalle) ? ['detalle' => $parte->detalle] : []);
    }

    private function validarSecciones(mixed $entrada): array
    {
        if (!is_array($entrada) || !array_is_list($entrada) || count($entrada) < 1 || count($entrada) > 12) {
            throw new DomainException('Agrega entre una y doce secciones.', 422);
        }

        $catalogo = $this->catalogo();
        $partes = [];
        foreach ($entrada as $posicion => $parte) {
            $modulo = is_array($parte) ? filter_var($parte['modulo_id'] ?? null, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) : null;
            if ($modulo === null || !isset($catalogo[$modulo]) || isset($partes[$modulo])) {
                throw new DomainException('Elige un módulo disponible y úsalo una sola vez por publicación.', 422);
            }

            $datos = ['modulo_id' => $modulo, 'posicion' => $posicion];
            foreach (['titulo' => 140, 'resumen' => 280, 'detalle' => 12000] as $campo => $maximo) {
                $valor = $parte[$campo] ?? '';
                if (!is_string($valor) || mb_strlen(trim($valor)) > $maximo || ($campo === 'detalle' && trim($valor) === '')) {
                    throw new DomainException("Revisa el campo {$campo} de cada sección.", 422);
                }
                $datos[$campo] = trim($valor);
            }
            $lineas = preg_split('/\R/u', $datos['detalle']) ?: [];
            $primeraLinea = '';
            foreach ($lineas as $linea) {
                $primeraLinea = trim((string) preg_replace('/^\s*(?:[•●–—]|[-*]\s+)\s*/u', '', $linea));
                if ($primeraLinea !== '') {
                    break;
                }
            }
            if ($primeraLinea === '') {
                throw new DomainException('Escribe al menos un cambio o corrección.', 422);
            }
            $tituloAutomatico = $modulo === 0 ? 'Novedades de Portal3' : 'Actualización de ' . $catalogo[$modulo];
            $datos['titulo'] = $datos['titulo'] ?: mb_strimwidth($tituloAutomatico, 0, 140, '…');
            $datos['resumen'] = $datos['resumen'] ?: mb_strimwidth($primeraLinea, 0, 280, '…');
            $partes[$modulo] = $datos;
        }
        return array_values($partes);
    }
}

