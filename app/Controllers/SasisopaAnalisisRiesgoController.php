<?php

namespace App\Controllers;

use App\Core\JsonResponse;
use App\Core\Request;
use App\Services\AnalisisRiesgoService;
use App\Services\ModuloService;
use App\Services\ModuleStationService;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class SasisopaAnalisisRiesgoController extends BaseController
{
    public function guardar(): void
    {
        $id = $this->idAnalisis();
        $idEstacion = $this->autorizar($id === 0 ? 'crear' : 'editar');
        $fecha = Request::input('fecha');
        $descripcion = Request::input('descripcion');
        if (!is_string($fecha) || !preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $fecha, $partes)
            || !checkdate((int)$partes[2], (int)$partes[3], (int)$partes[1])
            || (int)$partes[1] < 1000) {
            JsonResponse::validation('Selecciona una fecha válida.');
        }
        if (!is_string($descripcion) || trim($descripcion) === '' || strlen(trim($descripcion)) > 65535) {
            JsonResponse::validation('Escribe una descripción válida.');
        }

        try {
            AnalisisRiesgoService::guardar($idEstacion, $id, $fecha, trim($descripcion), $_FILES['documento'] ?? []);
        } catch (ModelNotFoundException $e) {
            JsonResponse::notFound('No se encontró el análisis de riesgo.');
        } catch (\DomainException $e) {
            JsonResponse::validation($e->getMessage());
        } catch (\Throwable $e) {
            error_log('Error al guardar ARSH: ' . $e->getMessage());
            JsonResponse::error('No se pudo guardar el análisis de riesgo.', 500);
        }

        JsonResponse::success($id === 0 ? 'Análisis de riesgo registrado.' : 'Análisis de riesgo actualizado.');
    }

    public function eliminar(): void
    {
        $idEstacion = $this->autorizar('eliminar');
        $id = $this->idAnalisis();
        if ($id === 0) {
            JsonResponse::validation('Selecciona el análisis de riesgo que deseas eliminar.');
        }

        try {
            AnalisisRiesgoService::eliminar($idEstacion, $id);
        } catch (ModelNotFoundException $e) {
            JsonResponse::notFound('No se encontró el análisis de riesgo.');
        } catch (\Throwable $e) {
            error_log('Error al eliminar ARSH: ' . $e->getMessage());
            JsonResponse::error('No se pudo eliminar el análisis de riesgo.', 500);
        }

        JsonResponse::success('Análisis de riesgo eliminado.');
    }

    private function idAnalisis(): int
    {
        $id = filter_var(Request::input('id', 0), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($id === false) {
            JsonResponse::validation('El análisis de riesgo indicado no es válido.');
        }
        return $id;
    }

    private function autorizar(string $accion): int
    {
        if (!ModuloService::validaPermiso('sasisopa', $accion)) {
            JsonResponse::forbidden('No tienes permiso para realizar esta acción.');
        }

        $idEstacion = (int)(ModuleStationService::getContext('sasisopa')['id_estacion'] ?? 0);
        $permitidas = array_map('intval', array_column(ModuleStationService::getAvailableStations('sasisopa'), 'id'));
        if ($idEstacion <= 0 || !in_array($idEstacion, $permitidas, true)) {
            JsonResponse::forbidden('Selecciona una estación a la que tengas acceso.');
        }
        if (filter_var(Request::input('id_estacion'), FILTER_VALIDATE_INT) !== $idEstacion) {
            JsonResponse::conflict('La estación seleccionada cambió. Vuelve a abrir la pantalla.');
        }
        return $idEstacion;
    }
}
