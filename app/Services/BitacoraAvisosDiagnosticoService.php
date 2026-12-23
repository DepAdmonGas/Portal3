<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Operativo\TokenTelegram;
use Illuminate\Database\Capsule\Manager as DB;

/** Analiza pendientes y disponibilidad de canales sin mostrar tokens ni enviar avisos. */
class BitacoraAvisosDiagnosticoService
{
    public function analizar(): array
    {
        // El proceso antiguo incluye todas las estaciones con verificaciones pendientes.
        $estaciones = DB::table('po_mantenimiento_verificar as p')
            ->leftJoin('tb_estaciones as e', 'e.id', '=', 'p.id_estacion')
            ->where('p.estado', 0)
            ->select(['p.id_estacion', 'e.nombre'])
            ->selectRaw('COUNT(*) AS pendientes')
            ->groupBy('p.id_estacion', 'e.nombre')
            ->orderBy('p.id_estacion')->get();
        $filas = [];
        foreach ($estaciones as $estacion) {
            if ($estacion->id_estacion === null) {
                throw new \RuntimeException('Hay verificaciones pendientes sin estación identificable.');
            }
            $usuarios = DB::table('tb_usuarios')->where('id_gas', $estacion->id_estacion)
                ->where('id_puesto', 6)->where('estatus', 0)->orderBy('id')->pluck('id')->map(static fn ($id) => (int) $id)->all();
            $usuariosPush = 0;
            $dispositivosPush = 0;
            $usuariosTelegram = 0;
            if ($usuarios !== []) {
                $tokens = DB::table('tb_usuarios_token')->whereIn('id_usuario', $usuarios)
                    ->where('herramienta', 'token-bitacora')->whereNotNull('token')
                    ->whereRaw('TRIM(token) <> ?', ['']);
                $usuariosPush = (clone $tokens)->distinct()->count('id_usuario');
                $dispositivosPush = (clone $tokens)->distinct()->count('token');
                foreach ($usuarios as $idUsuario) {
                    if (TokenTelegram::verifiedBindingForUser($idUsuario)) {
                        $usuariosTelegram++;
                    }
                }
            }
            $filas[] = [
                'id_estacion' => (int) $estacion->id_estacion,
                'estacion' => $estacion->nombre !== null ? (string) $estacion->nombre : '(sin catálogo)',
                'verificaciones_pendientes' => (int) $estacion->pendientes,
                'responsables_activos' => count($usuarios),
                'responsables_con_token_app' => $usuariosPush,
                'tokens_app_distintos' => $dispositivosPush,
                'responsables_telegram_verificado' => $usuariosTelegram,
            ];
        }
        return ['modo' => 'solo_lectura_sin_envios', 'alcance' => 'Estaciones con verificaciones pendientes; usuarios activos de puesto 6.',
            'estaciones' => $filas];
    }
}
