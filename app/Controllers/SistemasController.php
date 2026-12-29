<?php

namespace App\Controllers;

use App\Core\View;
use App\Core\Breadcrumb;
use App\Core\Request;
use App\Core\JsonResponse;
use App\Services\ModuloService;
use App\Services\PeriodoAguinaldoService;
use App\Services\SolicitudChequeService;
use App\Models\Usuario;

class SistemasController extends BaseController
{
    protected string $modulo = 'sistemas';

    public function index()
    {

        $usuario = Usuario::find($this->userId());

        if (!$usuario || (int) $usuario->id_puesto !== 25) {
            header('Location: /home');
            exit;
        }

        if (Request::get('aguinaldo') !== null) {
            header('Location: /sistemas', true, 302);
            exit;
        }

        $title = 'Soporte (Apartados)';

        Breadcrumb::add('Home', '/home');
        Breadcrumb::add($title, '');

        $permisos = ModuloService::permisosSesion($this->modulo);
        $canAccessChecadorConfiguration = $usuario instanceof Usuario
            && !empty(\App\Services\ChecadorAccessService::authorizeSystemsAdministrativeRead()['allowed']);

        $data = [
            'title' => $title,
            'permisos' => $permisos,
            'modulo' => $this->modulo,
            'filtro_usuario' => $this->filtro_usuario,
            'pendientesAutorizacionCheques' => SolicitudChequeService::getPendientesAutorizacionDeUsuario(2),
            'aguinaldo' => $this->datosInicialesAguinaldo(),
            'canAccessChecadorConfiguration' => $canAccessChecadorConfiguration,
            'links' => [],
            'scripts' => [
                '/js/vendor.min.js',
                '/js/sistemas/aguinaldo.init.js',
            ],
            'help' => false
        ];

        View::render('sistemas/index', $data, 'main');
    }

    public function aguinaldo(): void
    {
        $this->usuarioConfiguradorAguinaldo();
        header('Location: /sistemas', true, 302);
        exit;
    }

    public function consultarAguinaldo(): void
    {
        $this->usuarioConfiguradorAguinaldo();
        $year = $this->yearAguinaldo(Request::input('year'));
        try {
            $datos = $this->datosModalAguinaldo($year);
        } catch (\Throwable $e) {
            error_log('Consulta de aguinaldo: ' . $e->getMessage());
            JsonResponse::error('No se pudo consultar la semana de aguinaldo.', 503);
        }

        JsonResponse::success('Semana consultada.', ['contenido' => $this->contenidoAguinaldo($datos)]);
    }

    private function datosInicialesAguinaldo(): array
    {
        $year = (int)date('Y');
        try {
            return $this->datosModalAguinaldo($year);
        } catch (\Throwable $e) {
            error_log('Carga inicial de aguinaldo: ' . $e->getMessage());
            return $this->datosModalAguinaldo($year, false);
        }
    }

    private function datosModalAguinaldo(int $year, bool $consultar = true): array
    {
        $disponible = $consultar && PeriodoAguinaldoService::disponible();
        $configuracion = $disponible ? PeriodoAguinaldoService::configuracion($year) : null;

        return [
            'year' => $year,
            'anios' => range((int)date('Y') + 1, 2024),
            'semanas' => PeriodoAguinaldoService::semanasDeDiciembre($year),
            'semanaVigente' => PeriodoAguinaldoService::semanaVigente($year, $configuracion),
            'configuracion' => $configuracion,
            'responsable' => $configuracion ? Usuario::find((int)$configuracion->actualizado_por) : null,
            'disponible' => $disponible,
            'bloqueado' => $disponible && PeriodoAguinaldoService::tieneRecibosSemanales($year),
        ];
    }

    private function contenidoAguinaldo(array $datos): string
    {
        ob_start();
        try {
            View::renderPartial('sistemas/aguinaldo-contenido', $datos);
            return (string)ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    public function guardarAguinaldo(): void
    {
        $usuario = $this->usuarioConfiguradorAguinaldo();
        $year = $this->yearAguinaldo(Request::input('year'));
        $semana = filter_var(Request::input('semana'), FILTER_VALIDATE_INT);
        if ($semana === false || $semana < 1 || $semana > 53) {
            JsonResponse::validation('Selecciona una semana válida.');
        }

        try {
            PeriodoAguinaldoService::guardar($year, $semana, (int)$usuario->id);
        } catch (\DomainException $e) {
            JsonResponse::conflict($e->getMessage());
        } catch (\Throwable $e) {
            error_log('Configuración de aguinaldo: ' . $e->getMessage());
            JsonResponse::error('No se pudo guardar la semana de aguinaldo. Intenta nuevamente.', 503);
        }

        try {
            $contenido = $this->contenidoAguinaldo($this->datosModalAguinaldo($year));
        } catch (\Throwable $e) {
            error_log('Actualización de vista de aguinaldo: ' . $e->getMessage());
            JsonResponse::success('Semana guardada. Consulta el año para ver el cambio.');
        }

        JsonResponse::success('Semana de aguinaldo guardada.', ['contenido' => $contenido]);
    }

    private function usuarioConfiguradorAguinaldo(): Usuario
    {
        $usuario = Usuario::find($this->userId());
        if (!$usuario || (int)$usuario->id_puesto !== 25) {
            JsonResponse::forbidden('Solo el puesto 25 puede administrar la semana de aguinaldo.');
        }

        return $usuario;
    }

    private function yearAguinaldo(mixed $entrada): int
    {
        $year = filter_var($entrada, FILTER_VALIDATE_INT);
        if ($year === false || $year < 2024 || $year > (int)date('Y') + 1) {
            JsonResponse::validation('Selecciona un año válido.');
        }

        return $year;
    }
}
