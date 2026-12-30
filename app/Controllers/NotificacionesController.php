<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Breadcrumb;
use App\Core\JsonResponse;
use App\Core\Logger;
use App\Core\Request;
use App\Core\View;
use App\Models\Usuario;
use App\Services\Portal3NotificacionesService;
use DomainException;
use Throwable;

final class NotificacionesController
{
    public function __construct(private Portal3NotificacionesService $notificaciones) {}

    public function historial(): void
    {
        $usuario = $this->usuario();
        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('Notificaciones', '');
        View::render('notificaciones/historial', [
            'title' => 'Notificaciones Portal3',
            'scripts' => ['/js/vendor.min.js'],
        ]);
    }

    public function campana(): never
    {
        $this->responder(fn (Usuario $usuario): array => $this->notificaciones->campana((int) $usuario->id));
    }

    public function datos(): never
    {
        $this->responder(fn (Usuario $usuario): array => [
            'notificaciones' => $this->notificaciones->historial((int) $usuario->id),
            'pendientes' => $this->notificaciones->contarPendientes((int) $usuario->id),
        ]);
    }

    public function lectura(string $id): never
    {
        $this->responder(fn (Usuario $usuario): array => [
            'pendientes' => $this->notificaciones->registrarLectura((int) $usuario->id, (int) $id),
        ]);
    }

    public function lecturasTodas(): never
    {
        $this->responder(fn (Usuario $usuario): array => [
            'pendientes' => $this->notificaciones->registrarTodasLecturas((int) $usuario->id),
        ]);
    }

    private function usuario(): Usuario
    {
        header('Cache-Control: private, no-store');
        $usuario = Auth::user();
        if (!$usuario || (string) $usuario->estatus !== '0') {
            JsonResponse::unauthorized();
        }
        return $usuario;
    }

    private function responder(callable $accion): never
    {
        $usuario = $this->usuario();
        try {
            JsonResponse::success('OK', $accion($usuario));
        } catch (DomainException $error) {
            JsonResponse::error($error->getMessage(), $error->getCode());
        } catch (Throwable $error) {
            Logger::error('No fue posible consultar las notificaciones de Portal3.', ['exception' => $error::class]);
            JsonResponse::error('Notificaciones no está disponible en este momento.', 503);
        }
    }
}
