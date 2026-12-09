<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\JsonResponse;
use App\Core\Logger;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Services\AssistedRecoveryService;
use App\Services\EmailService;
use DomainException;
use InvalidArgumentException;
use Throwable;

final class RecuperacionAsistidaController extends BaseController
{
    public function __construct(private AssistedRecoveryService $recovery)
    {
        parent::__construct();
    }

    public function estado(string $id): void
    {
        header('Cache-Control: private, no-store');

        try {
            JsonResponse::success('Cuenta disponible para recuperación.', $this->recovery->status((int) $this->userId(), (int) $id));
        } catch (DomainException $exception) {
            JsonResponse::error($exception->getMessage(), 403);
        } catch (Throwable) {
            Logger::error('No se pudo consultar la recuperación asistida.');
            JsonResponse::serverError();
        }
    }

    public function autorizar(string $id): void
    {
        header('Cache-Control: private, no-store');
        if (Request::jsonInput('identidad_verificada') !== true) {
            JsonResponse::error('Confirma la comprobación presencial de identidad antes de generar el código.', 422);
        }

        try {
            $administratorId = (int) $this->userId();
            $limit = RateLimiter::consume('assisted-recovery-generate', (string) $administratorId, 'administrador');
            if ($limit['storage_failed']) {
                JsonResponse::error('La generación de códigos no está disponible en este momento.', 503);
            }
            if (!$limit['allowed']) {
                JsonResponse::tooManyRequests('Llegaste al límite de generación de códigos.', $limit['retry_after']);
            }
            $data = $this->recovery->request($administratorId, (int) $id);
            JsonResponse::success(
                'Código de un solo uso generado.',
                $data + [
                    'url_canje' => AssistedRecoveryService::redemptionUrl(),
                    'next_request_after' => $limit['next_request_after'],
                ]
            );
        } catch (DomainException $exception) {
            JsonResponse::error($exception->getMessage(), 403);
        } catch (Throwable) {
            Logger::error('No se pudo generar el código de recuperación asistida.');
            JsonResponse::serverError();
        }
    }

    public function enviarCorreo(string $id): void
    {
        header('Cache-Control: private, no-store');
        $email = Request::jsonInput('correo');
        $code = Request::jsonInput('codigo');
        if (!is_string($email) || !is_string($code)) {
            JsonResponse::error('Escribe un correo válido y usa el código generado en el modal.', 422);
        }

        $administratorId = (int) $this->userId();
        try {
            // La cuota corresponde al administrador, incluso si cambia de dirección IP.
            $limit = RateLimiter::consume('assisted-recovery-email', (string) $administratorId, 'administrador');
            if ($limit['storage_failed']) {
                JsonResponse::error('El envío por correo no está disponible en este momento.', 503);
            }
            if (!$limit['allowed']) {
                JsonResponse::tooManyRequests('Llegaste al límite de envío por correo.', $limit['retry_after']);
            }

            if (!$this->recovery->sendCodeByEmail($administratorId, (int) $id, $code, $email, new EmailService())) {
                JsonResponse::error(
                    'No fue posible enviar el correo. Puedes compartir la URL y el código directamente.',
                    502,
                    ['correo_intentado' => true]
                );
            }

            JsonResponse::success('Se envió el código y la URL de recuperación.', [
                'correo_intentado' => true,
                'next_request_after' => $limit['next_request_after'],
            ]);
        } catch (InvalidArgumentException $exception) {
            JsonResponse::error($exception->getMessage(), 422);
        } catch (DomainException $exception) {
            JsonResponse::error($exception->getMessage(), 403);
        } catch (Throwable) {
            Logger::error('No se pudo confirmar el resultado del envío del código de recuperación.');
            JsonResponse::serverError('No se pudo confirmar el envío. Puedes compartir la URL y el código directamente.');
        }
    }
}
