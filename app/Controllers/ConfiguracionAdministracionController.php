<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Breadcrumb;
use App\Core\JsonResponse;
use App\Core\Logger;
use App\Core\Request;
use App\Core\View;
use App\Models\Usuario;
use App\Services\ConfiguracionAdministracionService;
use DomainException;
use Throwable;

final class ConfiguracionAdministracionController extends ConfiguracionController
{
    public function __construct(private readonly ConfiguracionAdministracionService $administracion)
    {
        parent::__construct();
    }

    public function apartado(string $seccion): void
    {
        $this->renderApartado($seccion, $seccion === 'sidebar' ? 'indice' : ($seccion === 'multiestacion' ? 'puesto' : 'home'));
    }

    public function sidebarVista(string $vista): void
    {
        $this->renderApartado('sidebar', $vista === 'usuarios' ? 'usuario' : $vista);
    }

    public function sidebarUsuario(string $usuario): void
    {
        $id = filter_var($usuario, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            JsonResponse::error('El usuario indicado no es válido.', 404);
        }
        $this->renderApartado('sidebar', 'usuario', (int)$id);
    }

    private function renderApartado(string $seccion, string $ambito, ?int $usuarioId = null): void
    {
        $tituloSeccion = ConfiguracionAdministracionService::SECCIONES[$seccion] ?? null;
        if ($tituloSeccion === null) {
            JsonResponse::error('El apartado no existe.', 404);
        }
        $usuarioSeleccionado = $usuarioId === null ? null : Usuario::query()->whereKey($usuarioId)
            ->where('estatus', 0)->with('puesto:id,tipo_puesto')->first(['id', 'nombre', 'id_puesto']);
        if ($usuarioId !== null && !$usuarioSeleccionado) {
            JsonResponse::error('El usuario no existe o está inactivo.', 404);
        }
        $tituloVista = $seccion !== 'sidebar' ? $tituloSeccion : match ($ambito) {
            'home' => 'Menú Home',
            'operativo' => 'Menú Departamento Operativo',
            'usuario' => $usuarioSeleccionado ? 'Configuración por usuario' : 'Excepciones por usuario',
            default => $tituloSeccion,
        };
        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('Configuración', '/configuracion');
        if ($seccion === 'sidebar' && $ambito !== 'indice') {
            Breadcrumb::add($tituloSeccion, '/configuracion/administracion/sidebar');
            Breadcrumb::add($usuarioSeleccionado && $ambito === 'usuario' ? 'Excepciones por usuario' : $tituloVista,
                $usuarioSeleccionado ? '/configuracion/administracion/sidebar/usuarios' : '');
            if ($usuarioSeleccionado) {
                Breadcrumb::add($usuarioSeleccionado->nombre, '');
            }
        } else {
            Breadcrumb::add($tituloVista, '');
        }
        View::render('configuracion/administracion', [
            'title' => $tituloVista,
            'tituloSeccion' => $tituloSeccion,
            'modulo' => $this->modulo,
            'seccion' => $seccion,
            'ambito' => $ambito,
            'usuarioSeleccionado' => $usuarioSeleccionado,
            'permisos' => $this->permisosConfiguracion,
            'links' => [
                asset('libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css'),
                asset('libs/select2/dist/css/select2.min.css'),
            ],
            'scripts' => [
                asset('js/vendor.min.js'),
                asset('libs/datatables.net/js/jquery.dataTables.min.js'),
                asset('libs/select2/dist/js/select2.full.min.js'),
                asset('libs/select2/dist/js/i18n/es.js'),
                asset('js/configuracion/administracion.init.js'),
            ],
            'help' => false,
        ], 'configuracion');
    }

    public function datos(string $seccion): never
    {
        $this->responder($seccion, fn (): array => $this->administracion->datos($seccion), 'Configuración consultada.');
    }

    public function guardar(string $seccion): never
    {
        $this->responder($seccion, function () use ($seccion): array {
            $this->administracion->guardar($seccion, Request::json(), $this->permisosConfiguracion);
            return [];
        }, 'Configuración guardada.');
    }

    private function responder(string $seccion, callable $accion, string $mensaje): never
    {
        header('Cache-Control: private, no-store');
        try {
            JsonResponse::success($mensaje, $accion());
        } catch (DomainException $error) {
            JsonResponse::error($error->getMessage(), $error->getCode());
        } catch (Throwable $error) {
            Logger::error('Error de administración de Configuración.', ['seccion' => $seccion, 'excepcion' => $error::class]);
            JsonResponse::error('No fue posible completar la operación de Configuración.', 503);
        }
    }
}
