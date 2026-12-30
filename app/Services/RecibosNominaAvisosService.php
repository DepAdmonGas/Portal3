<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Session;
use App\Models\Operativo\TokenTelegram;
use App\Models\Usuario;
use DateTimeImmutable;
use Illuminate\Database\Capsule\Manager as DB;

/** Construye recordatorios de nómina sin mutar la información de nómina. */
final class RecibosNominaAvisosService
{
    public const MODULE_KEY = 'recibos-nomina';

    /**
     * Planifica un aviso por usuario, agrupando en él todas sus localidades
     * elegibles. En modo diagnóstico no escribe ni envía nada.
     */
    public static function plan(DateTimeImmutable $ahora, bool $vistaPrevia = false, ?int $usuarioFiltro = null): array
    {
        if (ModuleStationService::getConfig(self::MODULE_KEY) === null) {
            throw new \RuntimeException('Recibos de Nómina no está habilitado en la configuración del módulo.');
        }

        if (!isset($_SESSION) || !is_array($_SESSION)) {
            $_SESSION = [];
        }

        $catalogo = DB::table('op_rh_localidades')->pluck('localidad', 'id')->all();
        $catalogoPuestos = DB::table('op_rh_puestos')->pluck('puesto', 'id')->all();
        $destinatarios = [];
        $totales = [
            'usuarios_activos' => 0,
            'usuarios_con_modulo' => 0,
            'localidades_elegibles' => 0,
            'personas_activas' => 0,
            'personas_faltantes' => 0,
            'acuses_pendientes' => 0,
            'telegram_vinculado' => 0,
        ];

        $usuarios = Usuario::query()->where('estatus', 0)->orderBy('id');
        if ($usuarioFiltro !== null) {
            $usuarios->where('id', $usuarioFiltro);
        }

        foreach ($usuarios->lazyById(200) as $usuario) {
            $usuarioId = (int) $usuario->id;
            $totales['usuarios_activos']++;
            $permiso = ModuloDptoOperativoService::getPermiso($usuarioId, 'recursos-humanos');
            if ((int) ($permiso['leer'] ?? 0) !== 1) {
                continue;
            }
            $esEncargadoAcuses = $usuarioId === 354;
            $totales['usuarios_con_modulo']++;

            // Reutiliza el alcance autorizado del selector de Recibos de
            // Nómina, incluyendo la restricción individual de departamentos.
            Session::set('usuario', $usuario->toArray());
            Session::set('module_context', []);
            Auth::forget();
            $localidades = RecibosNominaService::getIdsLocalidadPermitidos();
            $esDireccionOperaciones = (int) ($usuario->id_puesto ?? 0) === 13
                || in_array($usuarioId, [19, 318], true)
                || RecibosNominaService::finalizaTodasLasLocalidades();
            if ($esDireccionOperaciones) {
                // Dirección de Operaciones recibe el panorama completo que
                // soporta Recibos de Nómina, no solo la estación de su sesión.
                $localidades = self::todasLasLocalidadesModulo();
            } elseif ((int) ($usuario->id_gas ?? 0) === 2) {
                $localidades = self::localidadesCuentaGasDos();
            }
            foreach (array_values(array_unique(array_map('intval', $localidades))) as $localidadId) {
                if ($localidadId <= 0 || !isset($catalogo[$localidadId])) {
                    continue;
                }
                $esSemanal = RecibosNominaService::esSemanal($localidadId);
                $programacion = self::tipoAviso($ahora, $esSemanal, $esEncargadoAcuses, $vistaPrevia);
                if ($programacion === null) {
                    continue;
                }

                $periodo = $esEncargadoAcuses
                    ? self::periodoEnCurso($ahora, $esSemanal)
                    : self::periodoDisponible($ahora, $esSemanal);
                if ($periodo === null) {
                    continue;
                }
                $periodo['descripcion'] = $esSemanal ? 'Semana' : 'Quincena';
                $periodo['es_semanal'] = $esSemanal;
                $periodo['localidad_id'] = $localidadId;
                $periodo['localidad'] = (string) $catalogo[$localidadId];
                $periodo['tipo_aviso'] = $programacion;

                if ($esEncargadoAcuses) {
                    if (self::acuseExiste($localidadId, $periodo)) {
                        continue;
                    }
                    $totales['acuses_pendientes']++;
                } else {
                    $conteo = self::conteoPersonal($localidadId, $periodo);
                    $periodo += $conteo;
                    $totales['personas_activas'] += $conteo['personal_activo'];
                    $totales['personas_faltantes'] += $conteo['faltantes'];
                    // El aviso inicial informa que el periodo está disponible.
                    // Solo los seguimientos se omiten cuando ya quedó completo.
                    if ($conteo['personal_activo'] <= 0
                        || (str_starts_with($programacion, 'seguimiento_') && $conteo['faltantes'] <= 0)) {
                        continue;
                    }
                }

                $destinatarios[$usuarioId] ??= [
                    'usuario_id' => $usuarioId,
                    'puesto_id' => (int) ($usuario->id_puesto ?? 0),
                    'puesto' => (string) ($catalogoPuestos[(int) ($usuario->id_puesto ?? 0)] ?? ''),
                    'es_encargado_acuses' => $esEncargadoAcuses,
                    'localidades' => [],
                    'chat_id' => null,
                ];
                $destinatarios[$usuarioId]['localidades'][] = $periodo;
                $totales['localidades_elegibles']++;
            }
        }

        Auth::forget();
        foreach ($destinatarios as &$destinatario) {
            // En Demo varias cuentas registradas pueden compartir el chat
            // general de prueba. La elegibilidad se determina por el vínculo
            // verificado de cada usuario; no se exige que el chat sea único.
            $binding = TokenTelegram::forUser((int) $destinatario['usuario_id'])->orderByDesc('id')->first();
            if ($binding !== null && $binding->isVerified()) {
                $destinatario['chat_id'] = (int) $binding->chat_id;
                $totales['telegram_vinculado']++;
            }
            $destinatario += self::mensaje($destinatario, $ahora);
        }
        unset($destinatario);

        return ['totales' => $totales, 'destinatarios' => array_values($destinatarios)];
    }

    /**
     * Las cuentas con id_gas=2 reciben un resumen de su propia localidad y
     * Autolavado. Se conserva el alcance del módulo para la localidad propia
     * y solo se agrega Autolavado cuando forma parte de la configuración.
     */
    private static function localidadesCuentaGasDos(): array
    {
        $config = ModuleStationService::getConfig(self::MODULE_KEY);
        if ($config === null) {
            return [];
        }
        $estacionesSoportadas = array_map('intval', $config['estaciones_soportadas'] ?? []);
        $localidadesEstacionDos = [];
        if (in_array(2, $estacionesSoportadas, true)) {
            $localidadesEstacionDos = MultiestacionService::convertIds(
                [2], MultiestacionService::TABLA_ESTACIONES, MultiestacionService::TABLA_RH_LOCALIDADES
            );
        }
        $localidadesEstacionDos = array_map('intval', $localidadesEstacionDos);

        $departamentosConfig = array_map('intval', $config['departamentos_soportados'] ?? []);
        $autolavadoConfigurado = $config['tipo_departamento'] === 'localidades'
            && in_array(9, $departamentosConfig, true);
        if ($autolavadoConfigurado) {
            $localidadesEstacionDos[] = 9;
        }

        return array_values(array_unique(array_map('intval', $localidadesEstacionDos)));
    }

    /** Todas las estaciones y departamentos de localidad habilitados para el módulo. */
    private static function todasLasLocalidadesModulo(): array
    {
        $config = ModuleStationService::getConfig(self::MODULE_KEY);
        if ($config === null) {
            throw new \RuntimeException('No se pudo resolver el alcance completo de Recibos de Nómina.');
        }
        $estaciones = array_map('intval', $config['estaciones_soportadas'] ?? []);
        $localidades = MultiestacionService::convertIds(
            $estaciones, MultiestacionService::TABLA_ESTACIONES, MultiestacionService::TABLA_RH_LOCALIDADES
        );
        if (($config['tipo_departamento'] ?? null) === 'localidades') {
            $localidades = array_merge($localidades, array_map('intval', $config['departamentos_soportados'] ?? []));
        }
        $idsValidos = DB::table('op_rh_localidades')->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $localidades = array_values(array_unique(array_map('intval', $localidades)));
        $localidades = array_values(array_intersect($localidades, $idsValidos));
        if ($localidades === []) {
            throw new \RuntimeException('Recibos de Nómina no tiene estaciones o departamentos configurados para Dirección de Operaciones.');
        }
        return $localidades;
    }

    private static function tipoAviso(DateTimeImmutable $ahora, bool $esSemanal, bool $esEncargado, bool $vistaPrevia): ?string
    {
        if ($vistaPrevia) {
            return 'vista_previa';
        }
        $hora = $ahora->format('H:i');
        $diaSemana = (int) $ahora->format('N');
        $diaMes = (int) $ahora->format('j');
        if ($esEncargado) {
            if (!in_array($hora, ['09:00', '14:00'], true)) return null;
            if ($esSemanal && $diaSemana === 1) return 'acuse_semanal';
            if (!$esSemanal && in_array($diaMes, [12, 28], true)) return 'acuse_quincenal';
            return null;
        }
        if (!in_array($hora, ['10:30', '14:30'], true)) return null;
        if ($esSemanal) {
            if ($diaSemana === 4) return 'inicio_semanal';
            if (in_array($diaSemana, [5, 6, 7], true)) return 'seguimiento_semanal';
            return null;
        }
        if ($diaMes === 1) return 'inicio_quincenal';
        if ($diaMes === 15) return 'inicio_quincenal';
        if (in_array($diaMes, [2, 3, 4], true)) return 'seguimiento_quincenal';
        if (in_array($diaMes, [16, 17, 18], true)) return 'seguimiento_quincenal';
        return null;
    }

    /** Quincena que corresponde al día actual (para el recordatorio de acuse). */
    private static function periodoEnCurso(DateTimeImmutable $ahora, bool $esSemanal): ?array
    {
        if (!$esSemanal) {
            $numero = (((int) $ahora->format('n')) - 1) * 2 + ((int) $ahora->format('j') <= 15 ? 1 : 2);
            return self::detallePeriodo((int) $ahora->format('Y'), $numero, false);
        }
        $fecha = $ahora->format('Y-m-d');
        foreach ([(int) $ahora->format('Y') - 1, (int) $ahora->format('Y'), (int) $ahora->format('Y') + 1] as $year) {
            for ($numero = 1; $numero <= RecibosNominaService::getTotalSemanasPeriodo($year); $numero++) {
                $periodo = self::detallePeriodo($year, $numero, true);
                if ($periodo['inicio'] <= $fecha && $periodo['fin'] >= $fecha) return $periodo;
            }
        }
        return null;
    }

    /** Periodo más reciente que el backend ya permite capturar. */
    private static function periodoDisponible(DateTimeImmutable $ahora, bool $esSemanal): ?array
    {
        $limite = $ahora->modify('+' . ($esSemanal ? 2 : 5) . ' days')->format('Y-m-d');
        $candidatos = [];
        foreach ([(int) $ahora->format('Y') - 1, (int) $ahora->format('Y'), (int) $ahora->format('Y') + 1] as $year) {
            $total = $esSemanal ? RecibosNominaService::getTotalSemanasPeriodo($year) : 24;
            for ($numero = 1; $numero <= $total; $numero++) {
                $periodo = self::detallePeriodo($year, $numero, $esSemanal);
                if ($periodo['fin'] <= $limite && $periodo['inicio'] <= $ahora->format('Y-m-d')) {
                    $candidatos[] = $periodo;
                }
            }
        }
        usort($candidatos, static fn (array $a, array $b): int => [$b['fin'], $b['year'], $b['numero']] <=> [$a['fin'], $a['year'], $a['numero']]);
        return $candidatos[0] ?? null;
    }

    private static function detallePeriodo(int $year, int $numero, bool $esSemanal): array
    {
        $rango = $esSemanal
            ? RecibosNominaService::getRangoFechasSemana($year, $numero)
            : RecibosNominaService::getRangoFechasQuincena($year, $numero);
        return ['year' => $year, 'numero' => $numero, 'inicio' => $rango['inicio'], 'fin' => $rango['fin']];
    }

    private static function conteoPersonal(int $localidadId, array $periodo): array
    {
        $descripcion = (string) $periodo['descripcion'];
        $activos = DB::table('op_rh_personal')->where('id_estacion', $localidadId)
            ->where('estado', 1)->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $registrados = DB::table('op_recibo_nomina_v2')->where('id_estacion', $localidadId)
            ->where('year', (int) $periodo['year'])->where('no_semana_quincena', (int) $periodo['numero'])
            ->where('descripcion', $descripcion)->orderByDesc('id')
            ->get(['id_usuario', 'importe_total', 'doc_nomina', 'doc_nomina_firma', 'doc_nomina_aguinaldo']);
        $porPersona = [];
        foreach ($registrados as $registro) {
            $idPersona = (int) $registro->id_usuario;
            if (!isset($porPersona[$idPersona])) {
                $porPersona[$idPersona] = $registro;
            }
        }

        $requiereAguinaldo = RecibosNominaService::esPeriodoAguinaldo(
            (int) $periodo['year'], (int) $periodo['numero'], (bool) $periodo['es_semanal']
        );
        $finalizadas = 0;
        foreach ($activos as $idPersona) {
            $registro = $porPersona[$idPersona] ?? null;
            if ($registro === null) {
                continue;
            }
            $importe = (float) ($registro->importe_total ?? 0);
            $documentosBaseCompletos = self::existeArchivoNomina('acuses', (string) ($registro->doc_nomina ?? ''))
                && self::existeArchivoNomina('firmados', (string) ($registro->doc_nomina_firma ?? ''))
                && $importe > 0;
            $documentoAguinaldoCompleto = !$requiereAguinaldo
                || self::existeArchivoNomina('aguinaldo', (string) ($registro->doc_nomina_aguinaldo ?? ''));
            if ($documentosBaseCompletos && $documentoAguinaldoCompleto) {
                $finalizadas++;
            }
        }

        return [
            'personal_activo' => count($activos),
            'personas_finalizadas' => $finalizadas,
            'faltantes' => max(0, count($activos) - $finalizadas),
        ];
    }

    private static function existeArchivoNomina(string $carpeta, string $archivo): bool
    {
        if ($archivo === '' || basename($archivo) !== $archivo) {
            return false;
        }
        $ruta = dirname(__DIR__, 2) . '/public/uploads/archivos/recibos-nomina-v2/'
            . trim($carpeta, '/') . '/' . $archivo;
        return is_file($ruta);
    }

    private static function acuseExiste(int $localidadId, array $periodo): bool
    {
        return DB::table('op_recibo_nomina_v2_acuses')->where('id_estacion', $localidadId)
            ->where('year', (int) $periodo['year'])->where('no_semana_quincena', (int) $periodo['numero'])
            ->where('descripcion', (string) $periodo['descripcion'])
            ->whereNotNull('doc_nomina_acuse')->where('doc_nomina_acuse', '<>', '')->exists();
    }

    private static function mensaje(array $destinatario, DateTimeImmutable $ahora): array
    {
        $lineas = [];
        foreach ($destinatario['localidades'] as $periodo) {
            $tipoPeriodo = $periodo['descripcion'] . ' ' . $periodo['numero'];
            $rango = (new DateTimeImmutable($periodo['inicio']))->format('d/m/Y') . ' al '
                . (new DateTimeImmutable($periodo['fin']))->format('d/m/Y');
            if ($destinatario['es_encargado_acuses']) {
                $lineas[] = '• ' . $periodo['localidad'] . ' · ' . $tipoPeriodo . ' (' . $rango . ')';
            } else {
                $lineas[] = '• ' . $periodo['localidad'] . ' · ' . $tipoPeriodo . ' (' . $rango . '): '
                    . $periodo['faltantes'] . ' persona(s) pendiente(s)';
            }
        }
        $esAcuse = (bool) $destinatario['es_encargado_acuses'];
        $baseUrl = trim((string) (getenv('PORTAL3_BASE_URL') ?: ''));
        if ($baseUrl === '') {
            $ambiente = strtolower(trim((string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: '')));
            $baseUrl = in_array($ambiente, ['prod', 'production'], true)
                ? 'https://portal3.admongas.com.mx'
                : 'https://demo.admongas.com.mx';
        }
        $titulo = $esAcuse ? 'Recordatorio · Acuses de nómina' : 'Recordatorio · Registro de nómina';
        $mensaje = ($esAcuse ? '📄 Recordatorio · Acuses de nómina' : '🧾 Recordatorio · Registro de nómina') . "\n\n"
            . implode("\n", $lineas) . "\n\n"
            . ($esAcuse
                ? 'No olvides cargar los acuses de nómina de los periodos indicados.'
                : 'Completa el registro de nómina de los periodos indicados en Portal3.') . "\n\n"
            . '📲 Abrir Recibos de Nómina: ' . rtrim($baseUrl, '/')
            . '/departamento-operativo/recursos-humanos/recibos-nomina/'
            . $ahora->format('Y');
        return ['titulo' => $titulo, 'mensaje' => $mensaje];
    }
}
