<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Operativo\TokenTelegram;
use Illuminate\Database\Capsule\Manager as DB;

/** Plan interno: contiene identificadores sensibles y nunca se imprime ni se registra. */
class BitacoraAvisosPlanService
{
    public function planificar(?array $permitidos = null, ?int $chatDemo = null): array
    {
        if ($chatDemo !== null && ($chatDemo <= 0 || empty($permitidos)
            || DB::connection()->getDatabaseName() !== 'bd_admongas_v2_preprod'
            || (DB::connection()->selectOne('SELECT DATABASE() AS nombre')->nombre ?? '') !== 'bd_admongas_v2_preprod')) {
            throw new \RuntimeException('El resumen compartido requiere la base de Demo y una lista explícita de responsables.');
        }
        $estaciones = DB::table('po_mantenimiento_verificar as p')
            ->leftJoin('tb_estaciones as e', 'e.id', '=', 'p.id_estacion')
            ->where('p.estado', 0)->select(['p.id_estacion', 'e.nombre'])
            ->selectRaw('COUNT(*) AS pendientes')->groupBy('p.id_estacion', 'e.nombre')
            ->orderBy('p.id_estacion')->get();
        $usuarios = [];
        foreach ($estaciones as $estacion) {
            if ($estacion->id_estacion === null || $estacion->nombre === null) {
                throw new \RuntimeException('Una verificación pendiente carece de estación válida.');
            }
            $responsables = DB::table('tb_usuarios')->where('id_gas', $estacion->id_estacion)
                ->where('id_puesto', 6)->where('estatus', 0)->orderBy('id')->pluck('id');
            foreach ($responsables as $id) {
                $id = (int) $id;
                if ($permitidos !== null && !in_array($id, $permitidos, true)) continue;
                $telegram = $chatDemo === null
                    ? TokenTelegram::verifiedBindingForUser($id)
                    : TokenTelegram::forUser($id)->orderByDesc('id')->first();
                $chat = (int) ($telegram->chat_id ?? 0);
                if ($chatDemo !== null && (!$telegram?->isVerified() || $chat !== $chatDemo)) {
                    $chat = 0;
                }
                $usuarios[] = [
                    'id' => $id, 'id_estacion' => (int) $estacion->id_estacion,
                    'estacion' => (string) $estacion->nombre,
                    'pendientes' => (int) $estacion->pendientes,
                    'chat_id' => $chat,
                ];
            }
        }
        return $usuarios;
    }
}
