<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;
use Illuminate\Database\Capsule\Manager as DB;

final class Portal3NotificacionesService
{
    private const TABLA = 'portal3_notificaciones';

    public function registrarBitacora(array $plan, string $fecha, string $turno): int
    {
        $this->validarFechaTurno($fecha, $turno, ['08:00', '12:00', '16:00']);
        $creadoEn = $this->fechaProgramada($fecha, $turno);
        $filas = [];
        foreach ($plan as $destinatario) {
            $id = (int) ($destinatario['id'] ?? 0);
            $estacionId = (int) ($destinatario['id_estacion'] ?? 0);
            if ($id <= 0 || $estacionId <= 0) {
                throw new \RuntimeException('El plan de Bitácora contiene un destinatario inválido.');
            }
            $filas[] = $this->fila(
                $id, $estacionId, 'bitacora', $fecha . '|' . $turno . '|' . $id,
                'Verificaciones pendientes de Bitácora',
                "🔔 Verificaciones pendientes de Bitácora\n\n"
                . '📅 Fecha: ' . (new \DateTimeImmutable($fecha))->format('d/m/Y') . "\n"
                . '🕒 Turno: ' . $turno . " h\n\n"
                . "Te informamos que hay verificaciones pendientes en tu estación.\n\n"
                . '⛽ Estación: ' . (string) $destinatario['estacion'] . "\n"
                . '📋 Verificaciones pendientes: ' . (int) $destinatario['pendientes'] . "\n\n"
                . '📲 Ingresa a Bitácora en Portal3 para darles seguimiento.', $creadoEn
            );
        }
        return $this->insertar($filas);
    }

    public function registrarCalendario(array $plan, string $turno): int
    {
        $fecha = (string) ($plan['fecha'] ?? '');
        $this->validarFechaTurno($fecha, $turno, ['10:00', '14:00']);
        $creadoEn = $this->fechaProgramada($fecha, $turno);
        $filas = [];
        foreach (($plan['destinatarios'] ?? []) as $destinatario) {
            $id = (int) ($destinatario['id'] ?? 0);
            $estacionId = (int) ($destinatario['id_estacion'] ?? 0);
            $modulo = mb_strtolower((string) ($destinatario['modulo'] ?? 'sasisopa'));
            if ($id <= 0 || $estacionId <= 0) {
                throw new \RuntimeException('El plan del calendario contiene un destinatario inválido.');
            }
            if (!in_array($modulo, ['sasisopa', 'sgm'], true)) {
                throw new \RuntimeException('El plan del calendario contiene un módulo inválido.');
            }
            $aviso = CalendarioAvisoMensajeService::construir($destinatario);
            $filas[] = $this->fila(
                $id, $estacionId, $modulo === 'sgm' ? 'calendario_sgm' : 'calendario',
                $fecha . '|' . $turno . '|' . $modulo . '|' . $id,
                $aviso['titulo'], $aviso['mensaje'], $creadoEn
            );
        }
        return $this->insertar($filas);
    }

    public function registrarPruebaBitacora(array $destinatario, string $fecha, string $turno = 'vista previa'): array
    {
        $id = (int) ($destinatario['id'] ?? 0);
        $estacionId = (int) ($destinatario['id_estacion'] ?? 0);
        if ($id <= 0 || $estacionId <= 0 || trim((string) ($destinatario['estacion'] ?? '')) === '') {
            throw new \InvalidArgumentException('El destinatario de prueba no es válido.');
        }

        $this->validarFechaTurno($fecha, $turno, ['vista previa']);
        $creadoEn = (new \DateTimeImmutable('now', new \DateTimeZone('America/Mexico_City')))->format('Y-m-d H:i:s');
        $mensaje = "🧪 PRUEBA VISUAL · Demo\n\n"
            . "🔔 Verificaciones pendientes de Bitácora\n\n"
            . '📅 Fecha: ' . (new \DateTimeImmutable($fecha))->format('d/m/Y') . "\n"
            . '🕒 Turno: ' . $turno . "\n\n"
            . "Este es un envío de prueba. No se modificaron verificaciones.\n\n"
            . '⛽ Estación: ' . (string) $destinatario['estacion'] . "\n"
            . '📋 Verificaciones pendientes: ' . (int) ($destinatario['pendientes'] ?? 0) . "\n\n"
            . '📲 Ingresa a Bitácora en Portal3 para darles seguimiento.';
        $insertadas = $this->insertar([$this->fila(
            $id, $estacionId, 'prueba_bitacora', $fecha . '|prueba|' . $id,
            'PRUEBA · Verificaciones pendientes de Bitácora',
            $mensaje,
            $creadoEn
        )]);
        return ['insertadas' => $insertadas, 'mensaje' => $mensaje];
    }

    public function campana(int $usuarioId, int $limite = 5): array
    {
        $limite = max(1, min(10, $limite));
        $query = DB::table(self::TABLA)->where('usuario_id', $usuarioId);
        $totales = (clone $query)->selectRaw('COUNT(*) AS total, COUNT(*) - COUNT(leido_en) AS pendientes')->first();
        $recientes = static fn ($consulta) => $consulta->orderByDesc('creado_en')->orderByDesc('id')->limit($limite)
            ->get(['id', 'fuente', 'titulo', 'mensaje', 'creado_en', 'leido_en']);
        $filas = $recientes(clone $query);
        $sinLeer = $filas->whereNull('leido_en');
        if ($sinLeer->count() < min($limite, (int) $totales->pendientes)) {
            $sinLeer = $recientes((clone $query)->whereNull('leido_en'));
        }

        return [
            'total' => (int) $totales->total,
            'pendientes' => (int) $totales->pendientes,
            'notificaciones' => $filas->map($this->presentar(...))->values()->all(),
            'notificaciones_pendientes' => $sinLeer->map($this->presentar(...))->values()->all(),
        ];
    }

    public function contarPendientes(int $usuarioId): int
    {
        return (int) DB::table(self::TABLA)->where('usuario_id', $usuarioId)->whereNull('leido_en')->count();
    }

    public function historial(int $usuarioId, int $limite = 50): array
    {
        $limite = max(1, min(100, $limite));
        $filas = DB::table(self::TABLA)->where('usuario_id', $usuarioId)
            ->orderByDesc('creado_en')->orderByDesc('id')->limit($limite)
            ->get(['id', 'fuente', 'titulo', 'mensaje', 'creado_en', 'leido_en']);
        return $filas->map(fn ($fila): array => $this->presentar($fila))->all();
    }

    public function registrarLectura(int $usuarioId, int $notificacionId): int
    {
        $query = DB::table(self::TABLA)->where('id', $notificacionId)->where('usuario_id', $usuarioId);
        if (!(clone $query)->exists()) {
            throw new DomainException('La notificación no está disponible.', 404);
        }
        $ahora = (new \DateTimeImmutable('now', new \DateTimeZone('America/Mexico_City')))->format('Y-m-d H:i:s');
        (clone $query)->whereNull('leido_en')->update(['leido_en' => $ahora]);
        return $this->contarPendientes($usuarioId);
    }

    public function registrarTodasLecturas(int $usuarioId): int
    {
        $ahora = (new \DateTimeImmutable('now', new \DateTimeZone('America/Mexico_City')))->format('Y-m-d H:i:s');
        DB::table(self::TABLA)->where('usuario_id', $usuarioId)->whereNull('leido_en')->update(['leido_en' => $ahora]);
        return $this->contarPendientes($usuarioId);
    }

    private function fila(int $usuarioId, int $estacionId, string $fuente, string $clave, string $titulo, string $mensaje,
        string $creadoEn): array
    {
        return [
            'usuario_id' => $usuarioId,
            'estacion_id' => $estacionId,
            'fuente' => $fuente,
            'evento_clave' => $clave,
            'titulo' => $titulo,
            'mensaje' => $mensaje,
            'creado_en' => $creadoEn,
        ];
    }

    private function insertar(array $filas): int
    {
        if ($filas === []) {
            return 0;
        }
        return DB::table(self::TABLA)->insertOrIgnore($filas);
    }

    private function validarFechaTurno(string $fecha, string $turno, array $turnos): void
    {
        $valida = \DateTimeImmutable::createFromFormat('!Y-m-d', $fecha);
        if (!$valida || $valida->format('Y-m-d') !== $fecha || !in_array($turno, $turnos, true)) {
            throw new \InvalidArgumentException('Fecha o turno de notificación inválido.');
        }
    }

    private function fechaProgramada(string $fecha, string $turno): string
    {
        return (new \DateTimeImmutable($fecha . ' ' . $turno, new \DateTimeZone('America/Mexico_City')))
            ->format('Y-m-d H:i:s');
    }

    private function presentar(object $fila): array
    {
        return [
            'id' => (int) $fila->id,
            'fuente' => (string) $fila->fuente,
            'titulo' => (string) $fila->titulo,
            'mensaje' => (string) $fila->mensaje,
            'fecha' => (string) $fila->creado_en,
            'pendiente' => $fila->leido_en === null,
        ];
    }
}
