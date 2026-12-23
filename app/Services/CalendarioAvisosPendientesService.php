<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Operativo\TokenTelegram;
use DateTimeImmutable;
use Illuminate\Database\Capsule\Manager as DB;

/** Selecciona pendientes y destinatarios sin enviar ni modificar información. */
class CalendarioAvisosPendientesService
{
    public function planificar(DateTimeImmutable $fecha, ?array $usuariosPermitidos = null): array
    {
        $hoy = $fecha->format('Y-m-d');
        $estaciones = DB::table('tb_estaciones')->where('numlista', '<=', 8)
            ->orderBy('numlista')->get(['id', 'nombre']);
        $destinatarios = [];
        $resumen = [];
        foreach ($estaciones as $estacion) {
            $idEstacion = (int) $estacion->id;
            // El proceso anterior considera vencidos los registros anteriores a hoy.
            $actividades = DB::table('tb_calendario_actividades')->where('id_estacion', $idEstacion)
                ->where('estado', 0)->where('fecha_inicio', '<', $hoy)->count();
            $cursos = DB::table('tb_cursos_calendario')->where('id_estacion', $idEstacion)
                ->where('estado', 0)->where('fecha_programada', '<', $hoy)->count();
            $fila = ['estacion' => (string) $estacion->nombre, 'actividades_vencidas' => $actividades,
                'cursos_vencidos' => $cursos, 'responsables' => 0, 'telegram_verificado' => 0];
            if ($actividades + $cursos > 0) {
                $usuarios = DB::table('tb_usuarios')->where('id_gas', $idEstacion)->where('id_puesto', 6)
                    ->where('estatus', 0)->orderBy('id')->get(['id']);
                foreach ($usuarios as $usuario) {
                    $idUsuario = (int) $usuario->id;
                    if ($usuariosPermitidos !== null && !in_array($idUsuario, $usuariosPermitidos, true)) {
                        continue;
                    }
                    // Solo vínculos verificados, vigentes y no compartidos entre cuentas.
                    $telegram = TokenTelegram::verifiedBindingForUser($idUsuario);
                    $chatId = $telegram ? (int) $telegram->chat_id : 0;
                    $fila['responsables']++;
                    $fila['telegram_verificado'] += $chatId > 0 ? 1 : 0;
                    $destinatarios[] = ['id' => $idUsuario, 'estacion' => (string) $estacion->nombre,
                        'actividades' => $actividades, 'cursos' => $cursos, 'chat_id' => $chatId];
                }
            }
            $resumen[] = $fila;
        }
        return ['fecha' => $hoy, 'estaciones' => $resumen, 'destinatarios' => $destinatarios];
    }

    public function diagnosticar(DateTimeImmutable $fecha): array
    {
        $plan = $this->planificar($fecha);
        return ['modo' => 'solo_lectura_sin_envios', 'fecha' => $plan['fecha'],
            'criterio' => 'Pendientes anteriores a hoy; responsables activos de puesto 6 en estaciones con numlista <= 8.',
            'estaciones' => $plan['estaciones']];
    }
}
