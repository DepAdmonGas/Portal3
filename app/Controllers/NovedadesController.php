<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Breadcrumb;
use App\Core\JsonResponse;
use App\Core\Logger;
use App\Core\Request;
use App\Core\Session;
use App\Core\View;
use App\Models\Usuario;
use App\Services\NovedadesAvisosService;
use App\Services\NovedadesService;
use DomainException;
use Throwable;

final class NovedadesController
{
    public function __construct(private NovedadesService $novedades) {}

    public function historial(): void
    {
        $this->usuario();
        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('Novedades de Portal3', '');
        View::render('novedades/historial', [
            'title' => 'Novedades de Portal3',
            'scripts' => ['/js/vendor.min.js'],
        ]);
    }

    public function sistemas(): void
    {
        $this->usuario(administrar: true);
        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('Sistemas', '/sistemas');
        Breadcrumb::add('Novedades de Portal3', '');
        $aviso = Session::get('novedad_admin_aviso');
        View::render('novedades/sistemas', [
            'title' => 'Novedades de Portal3',
            'links' => ['/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css'],
            'scripts' => [...$this->scriptsTabla(), 'js/novedades/sistemas.js'],
            'administrarNovedades' => true,
            'avisoNovedades' => ($aviso['id'] ?? null) === 0 ? Session::pull('novedad_admin_aviso')['mensaje'] : '',
        ]);
    }

    public function campana(): never
    {
        $this->responder(fn (Usuario $usuario) => $this->novedades->listado($usuario, limite: 5, incluirPendientesCampana: true));
    }

    public function publicacion(string $id): void
    {
        $this->usuario(administrar: true);
        $publicacion = $this->novedades->publicacionesAdmin(1, id: (int) $id)['publicaciones'][0] ?? null;
        if ($publicacion === null) {
            http_response_code(404);
            View::render('errors/404', [], 'main');
            return;
        }

        $aviso = Session::get('novedad_admin_aviso');
        $mensaje = ($aviso['id'] ?? null) === $publicacion['id']
            ? Session::pull('novedad_admin_aviso')['mensaje']
            : '';
        $titulo = $publicacion['publicado_en'] === null ? 'Borrador #' . $id : 'Publicación #' . $id;
        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('Sistemas', '/sistemas');
        Breadcrumb::add('Novedades de Portal3', '/sistemas/novedades');
        Breadcrumb::add($titulo, '');
        $catalogo = $this->novedades->catalogo();
        View::render('novedades/publicacion', [
            'title' => $titulo,
            'links' => ['/libs/select2/dist/css/select2.min.css', '/css/select2-modal.css'],
            'scripts' => [
                '/js/vendor.min.js', '/libs/select2/dist/js/select2.min.js', '/libs/select2/dist/js/i18n/es.js',
                'js/novedades/sistemas.js',
            ],
            'administrarNovedades' => true,
            'configuracionNovedad' => [
                'publicacion' => $publicacion,
                'modulos' => $catalogo,
                'gruposModulos' => $this->novedades->gruposCatalogo($catalogo),
                'mensaje' => $mensaje,
            ],
        ]);
    }

    public function detalleSistema(string $id): never
    {
        $this->responder(function (Usuario $usuario) use ($id): array {
            $publicacion = $this->novedades->publicacionesAdmin(1, id: (int) $id)['publicaciones'][0] ?? null;
            if ($publicacion === null) {
                throw new DomainException('La novedad no está disponible.', 404);
            }
            $publicacion['secciones'] = $this->novedades->conRutas($publicacion['secciones'], $this->novedades->visibles($usuario));
            foreach ($publicacion['secciones'] as &$seccion) {
                if ($seccion['ruta'] !== '') {
                    $seccion['ruta'] = '/sistemas/novedades/' . $publicacion['id'] . '/modulo/' . $seccion['modulo_id'];
                }
            }
            unset($seccion);
            return ['novedad' => ['fecha' => $publicacion['publicado_en'] ?? $publicacion['creado_en']] + $publicacion];
        }, administrar: true);
    }

    public function irModuloSistema(string $id, string $modulo): void
    {
        $usuario = $this->usuario(administrar: true);
        $ruta = $this->novedades->rutaModuloDesdeNovedad($usuario, (int) $id, (int) $modulo);
        if ($ruta === '') {
            http_response_code(404);
            View::render('errors/404', ['title' => 'Módulo no disponible'], 'main');
            return;
        }
        header('Location: ' . $ruta, true, 302);
    }

    public function datos(): never
    {
        $this->responder(function (Usuario $usuario): array {
            $modulo = filter_var(Request::query()['modulo'] ?? null, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
            return $this->novedades->listado(
                $usuario, $this->pagina(), $modulo, $this->porPagina(15),
                sinLeer: (Request::query()['estado'] ?? '') === 'pendiente',
                busqueda: $this->busqueda(), orden: $this->orden(),
                columna: $this->columna(['publicacion', 'modulo', 'fecha', 'estado'])
            );
        });
    }

    public function detalle(string $id): never
    {
        $this->responder(fn (Usuario $usuario) => ['novedad' => $this->novedades->detalle($usuario, (int) $id)]);
    }

    public function lectura(string $id): never
    {
        $this->responder(fn (Usuario $usuario) => ['pendientes' => $this->novedades->registrarLectura($usuario, (int) $id)]);
    }

    public function lecturasTodas(): never
    {
        $this->responder(fn (Usuario $usuario) => [
            'pendientes' => $this->novedades->registrarTodasLecturas($usuario),
        ]);
    }

    public function borradores(): never
    {
        $this->responder(fn () => $this->novedades->publicacionesAdmin(
            $this->pagina(),
            $this->estado(),
            $this->busqueda(),
            porPagina: $this->porPagina(10),
            orden: $this->orden(),
            columna: $this->columna(['id', 'publicacion', 'modulo', 'fecha', 'responsable', 'estado'])
        ) + [
            'modulos' => $this->novedades->catalogo(),
            'borrador_pendiente' => $this->novedades->borradorPendiente(),
        ], administrar: true);
    }

    public function guardar(): never
    {
        $this->responder(function (Usuario $usuario): array {
            $solicitud = Request::jsonInput('solicitud');
            $borradorId = max(0, (int) Request::jsonInput('id'));
            $solicitud = is_string($solicitud) ? $solicitud : '';
            $secciones = Request::jsonInput('secciones');
            $id = $borradorId === 0
                ? $this->novedades->iniciarBorrador((int) $usuario->id, $solicitud, $secciones)
                : $this->novedades->guardar((int) $usuario->id, $borradorId, (int) Request::jsonInput('revision'), $solicitud, $secciones);
            return ['publicacion' => $this->novedades->publicacionesAdmin(1, id: $id)['publicaciones'][0]];
        }, administrar: true, mensaje: 'Borrador guardado.');
    }

    public function publicar(string $id): never
    {
        $this->responder(function (Usuario $usuario) use ($id): array {
            $resultado = $this->novedades->publicar(
                (int) $usuario->id, (int) $id, (int) Request::jsonInput('revision'),
                alPublicar: (new NovedadesAvisosService($this->novedades))->programar(...)
            );
            Session::set('novedad_admin_aviso', ['id' => 0, 'mensaje' => 'Novedad publicada.']);
            return $resultado + ['borrador' => null];
        }, administrar: true, mensaje: 'Novedad publicada.');
    }

    public function eliminar(string $id, ?string $modulo = null): never
    {
        $this->responder(function () use ($id, $modulo): array {
            $revision = filter_var(Request::jsonInput('revision'), FILTER_VALIDATE_INT);
            if ($revision === false || $revision < 1) {
                throw new DomainException('Actualiza la página antes de eliminar la novedad.', 422);
            }

            $eliminada = $this->novedades->eliminarPublicacion((int) $id, $revision, $modulo === null ? null : (int) $modulo);
            $mensaje = $modulo === null ? 'Novedad eliminada.' : 'Sección eliminada.';
            if ($eliminada && Request::jsonInput('volver_listado') === true) {
                Session::set('novedad_admin_aviso', ['id' => 0, 'mensaje' => $mensaje]);
            }
            $publicacion = $eliminada ? null : ($this->novedades->publicacionesAdmin(1, id: (int) $id)['publicaciones'][0] ?? null);
            return ['message' => $mensaje, 'publicacion' => $publicacion, 'eliminada' => $eliminada];
        }, administrar: true);
    }

    public function editarSeccion(string $id, string $modulo): never
    {
        $this->responder(function () use ($id, $modulo): array {
            $this->novedades->editarSeccionPublicada(
                (int) $id, (int) Request::jsonInput('revision'), (int) $modulo, Request::jsonInput('seccion')
            );
            return ['publicacion' => $this->novedades->publicacionesAdmin(1, id: (int) $id)['publicaciones'][0]];
        }, administrar: true, mensaje: 'Sección actualizada.');
    }

    private function usuario(bool $administrar = false): Usuario
    {
        header('Cache-Control: private, no-store');
        $usuario = Auth::user();
        if (!$usuario || (string) $usuario->estatus !== '0') {
            JsonResponse::unauthorized();
        }
        if ($administrar && (int) $usuario->id_puesto !== 25) {
            JsonResponse::forbidden('Sólo el puesto de Sistemas puede administrar las novedades.');
        }
        return $usuario;
    }

    private function responder(callable $accion, bool $administrar = false, string $mensaje = 'OK'): never
    {
        $usuario = $this->usuario($administrar);
        try {
            JsonResponse::success($mensaje, $accion($usuario));
        } catch (DomainException $error) {
            JsonResponse::error($error->getMessage(), $error->getCode());
        } catch (Throwable $error) {
            Logger::error('No fue posible completar una operación de Novedades.', ['exception' => $error::class]);
            JsonResponse::error('Novedades no está disponible en este momento.', 503);
        }
    }

    private function estado(): string
    {
        $estado = Request::query()['estado'] ?? '';
        return in_array($estado, ['borrador', 'publicada'], true) ? $estado : '';
    }

    private function scriptsTabla(): array
    {
        return [
            '/js/vendor.min.js',
            '/libs/datatables.net/js/jquery.dataTables.min.js',
            'js/novedades/tabla.js',
        ];
    }

    private function porPagina(int $predeterminado): int
    {
        $limite = filter_var(Request::query()['por_pagina'] ?? null, FILTER_VALIDATE_INT);
        return in_array($limite, [10, 25, 50, 100], true) ? $limite : $predeterminado;
    }

    private function orden(): string
    {
        return (Request::query()['orden'] ?? '') === 'asc' ? 'asc' : 'desc';
    }

    private function columna(array $permitidas): string
    {
        $columna = Request::query()['columna'] ?? '';
        return in_array($columna, $permitidas, true) ? $columna : 'fecha';
    }

    private function busqueda(): string
    {
        $busqueda = Request::query()['q'] ?? '';
        return is_string($busqueda) ? mb_substr(trim($busqueda), 0, 100) : '';
    }

    private function pagina(): int
    {
        $pagina = filter_var(Request::query()['pagina'] ?? 1, FILTER_VALIDATE_INT);
        return max(1, min(10000, (int) $pagina));
    }
}

