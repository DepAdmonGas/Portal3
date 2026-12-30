<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Operativo\TokenTelegram;
use DateTimeImmutable;
use Illuminate\Database\Capsule\Manager as DB;

/** Selecciona pendientes y destinatarios sin enviar ni modificar información. */
class CalendarioAvisosPendientesService
{
    private const MODULOS = ['sasisopa' => 'SASISOPA', 'sgm' => 'SGM'];

    public function planificar(DateTimeImmutable $fecha, ?array $usuariosPermitidos = null, array $puestosPermitidos = [6, 7]): array
    {
        $hoy = $fecha->format('Y-m-d');
        $estaciones = DB::table('tb_estaciones')->where('numlista', '<=', 8)
            ->orderBy('numlista')->get(['id', 'nombre']);
        $destinatarios = [];
        $resumen = [];

        foreach (self::MODULOS as $modulo => $etiqueta) {
            foreach ($estaciones as $estacion) {
                $idEstacion = (int) $estacion->id;
                $conteo = CalendarioService::desgloseVencidos($modulo, $idEstacion, $hoy);
                $fila = ['modulo' => $etiqueta, 'estacion' => (string) $estacion->nombre,
                    'actividades_vencidas' => $conteo['actividades'], 'cursos_vencidos' => $conteo['cursos'],
                    'total_vencidos' => $conteo['total'], 'responsables' => 0, 'telegram_verificado' => 0];
                if ($conteo['total'] > 0) {
                    $usuarios = DB::table('tb_usuarios')->where('id_gas', $idEstacion)->whereIn('id_puesto', $puestosPermitidos)
                        ->where('estatus', 0)->orderBy('id')->get(['id']);
                    foreach ($usuarios as $usuario) {
                        $idUsuario = (int) $usuario->id;
                        if ($usuariosPermitidos !== null && !in_array($idUsuario, $usuariosPermitidos, true)) {
                            continue;
                        }
                        // Conserva el vínculo verificado vigente configurado para cada cuenta.
                        $telegram = TokenTelegram::verifiedBindingForUser($idUsuario);
                        $chatId = $telegram ? (int) $telegram->chat_id : 0;
                        $fila['responsables']++;
                        $fila['telegram_verificado'] += $chatId > 0 ? 1 : 0;
                        $destinatarios[] = ['id' => $idUsuario, 'id_estacion' => $idEstacion,
                            'modulo' => $modulo, 'estacion' => (string) $estacion->nombre,
                            'actividades' => $conteo['actividades'], 'cursos' => $conteo['cursos'],
                            'total' => $conteo['total'], 'chat_id' => $chatId];
                    }
                }
                $resumen[] = $fila;
            }
        }
        return ['fecha' => $hoy, 'estaciones' => $resumen, 'destinatarios' => $destinatarios];
    }

    public function diagnosticar(DateTimeImmutable $fecha): array
    {
        $plan = $this->planificar($fecha);
        return ['modo' => 'solo_lectura_sin_envios', 'fecha' => $plan['fecha'],
            'criterio' => 'Estado pendiente (0) y fecha hasta hoy inclusive; actividades por fecha_inicio; cursos por fecha_programada y categoría del módulo. Responsables activos de puestos 6 y 7 en estaciones con numlista <= 8.',
            'estaciones' => $plan['estaciones']];
    }
}
