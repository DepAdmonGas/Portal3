<?php

namespace App\Controllers;

use App\Core\View;
use App\Core\Breadcrumb;
use App\Core\Auth;
use App\Models\Estacion;
use App\Models\Sasisopa\RequisitosLegalesCalendario;
use App\Models\Sasisopa\RequisitosLegalesLista;
use App\Models\Sasisopa\RequisitosLegalesDependencia;
use App\Models\Sasisopa\RequisitosLegalesMatriz;
use App\Services\ModuloService;
use App\Services\ModuleStationService;
use App\Services\RequisitosLegalesStorageService;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Database\Capsule\Manager as Capsule;

class RequisitosLegalesController extends BaseController
{

    protected string $modulo = 'sasisopa';

    private function estacionModulo(?string $moduleKey = null): ?int
    {
        $moduleKey = $moduleKey ?? ($_GET['module'] ?? ($_POST['module'] ?? 'sasisopa'));
        if (!in_array($moduleKey, ['sasisopa', 'sgm'], true)) {
            $moduleKey = 'sasisopa';
        }
        return ModuleStationService::getContext($moduleKey)['id_estacion'] ?? null;
    }

    private function usuarioEsGestoria(): bool
    {
        return Auth::user()?->puesto?->tipo_puesto === 'Gestoria';
    }

    public function downloadRequisitoLegal(): void
    {
        if (!ModuloService::validaPermiso('sasisopa', 'descargar')) { http_response_code(404); return; }
        $matrixId = filter_input(INPUT_GET, 'matrix_id', FILTER_VALIDATE_INT);
        $variant = (string) ($_GET['variant'] ?? '');
        if (!$matrixId || !in_array($variant, ['acuse', 'requisito'], true)) { http_response_code(404); return; }
        $matrix = RequisitosLegalesMatriz::with('calendario')->find($matrixId);
        $station = $matrix?->calendario?->id_estacion;
        $ctxStation = $this->estacionModulo('sasisopa');
        if (!$matrix || !$station || !$ctxStation || (int)$station !== (int)$ctxStation) { http_response_code(404); return; }
        $filename = $variant === 'acuse' ? $matrix->acusepdf : $matrix->requisitolegalpdf;
        if (!is_string($filename) || RequisitosLegalesStorageService::normalizeReference($filename) === null) { http_response_code(404); return; }
        $path = RequisitosLegalesStorageService::resolveReadablePath($filename);
        if ($path === null) { http_response_code(404); return; }
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . basename($path) . '"');
        readfile($path);
    }

    public function requisitosLegales()
    {

        $title = '3. REQUISITOS LEGALES';
        // Buscar permisos de los modulos
        $permisos = ModuloService::permisosSesion($this->modulo);

        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('SASISOPA', '/sasisopa');
        Breadcrumb::add($title, '');

        $idEstacion = $this->estacionModulo();
        $esGestoria = $this->usuarioEsGestoria();

        $requisitos = RequisitosLegalesCalendario::ToRequisitosTodos($idEstacion, 0);

        $data = [
            'title' => $title,
            'permisos' => $permisos,
            'modulo' => $this->modulo,
            'estacionId' => $idEstacion,
            'esGestoria' => $esGestoria,
            'moduleStationKey' => 'sasisopa',
            'filtro_usuario' => $this->filtro_usuario,
            'requisitos' => $requisitos,
            'links' => [
                '/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css',
                '/libs/select2/dist/css/select2.min.css'
            ],
            'scripts' => [
                '/js/vendor.min.js',
                '/js/core/module-station-selector.js?v=' . time(),
                '/libs/datatables.net/js/jquery.dataTables.min.js',
                '/libs/select2/dist/js/select2.full.min.js',
                '/libs/select2/dist/js/select2.min.js',
                '/js/asistencia/listaasistencia.datatable.init.js',
                '/js/asistencia/listaasistencia.crear.init.js?v=' . time(),
            ],
            'help' => true
        ];

        View::render('requisitoslegales/index', $data, 'sasisopa');
    }

    public function calendarioRequisitosLegales()
    {
        $idEstacion = $this->estacionModulo();
        $estacion = $idEstacion ? Estacion::find($idEstacion) : null;
        $apoderado = htmlspecialchars($estacion?->apoderado_legal ?? '');

        if (!ModuloService::validaPermiso($this->modulo, 'descargar')) {
            header('Location: /404');
            exit;
        }

        $municipal = RequisitosLegalesCalendario::NivelGobierno('Municipal', $idEstacion, 0);
        $estatal = RequisitosLegalesCalendario::NivelGobierno('Estatal', $idEstacion, 0);
        $federal = RequisitosLegalesCalendario::NivelGobierno('Federal', $idEstacion, 0);
        $varios = RequisitosLegalesCalendario::NivelGobierno('Varios', $idEstacion, 0);

        $logo = $_ENV['APP_URL'] . '/assets/images/logos/Logo.png';
        $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Calendario anual de renovacion de Requisitos Legales</title>'
            . '<link rel="stylesheet" href="' . $_ENV['APP_URL'] . '/assets/css/pdf.css"></head><body>'
            . '<table class="table table-bordered" style="font-size:.9em"><tbody><tr>'
            . '<td class="align-middle text-center"><img src="' . $logo . '" style="width:150px"></td>'
            . '<td colspan="2" class="align-middle text-center"><b>Calendario anual de renovacion de Requisitos Legales</b></td>'
            . '<td class="align-middle text-center"><b>Fo.ADMONGAS.004</b></td></tr>'
            . '<tr><td class="align-middle text-center">Realizado por:<br>Nelly Estrada Garcia</td>'
            . '<td class="align-middle text-center">Revisado por:<br>Eduardo Galicia Flores</td>'
            . '<td class="align-middle text-center">Autorizado por:<br>' . $apoderado . '</td>'
            . '<td class="align-middle text-center">Fecha de aprobacion:<br>01-oct-18</td></tr></tbody></table>'
            . '<table class="table table-bordered table-sm mt-4" style="font-size:.75em" width="100%">'
            . '<tr class="table-active"><td class="text-center align-middle"><b>Dependencia</b></td>'
            . '<td class="text-center align-middle"><b>Permiso</b></td><td class="text-center align-middle"><b>Vigencia</b></td>'
            . '<td class="text-center align-middle"><b>Fecha emisión</b></td><td class="text-center align-middle"><b>Fecha vencimiento</b></td>'
            . '<td class="text-center align-middle"><b>Renovación</b></td></tr>'
            . $this->renderNivelOriginal('Municipal', $municipal)
            . $this->renderNivelOriginal('Estatal', $estatal)
            . $this->renderNivelOriginal('Federal', $federal)
            . $this->renderNivelOriginal('Varios', $varios)
            . '</table></body></html>';

        $options = new Options();
        $options->set('isRemoteEnabled', true);
        $options->set('defaultFont', 'Arial');
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();
        $dompdf->stream('Calendario-anual-renovacion-Requisitos-Legales.pdf', ['Attachment' => true]);
    }

    public function descargarCalendarioRequisitosLegales()
    {
        if (!$this->usuarioEsGestoria() || !ModuloService::validaPermiso($this->modulo, 'descargar')) {
            http_response_code(404);
            return;
        }

        $idEstacion = $this->estacionModulo();
        if (!$idEstacion) {
            http_response_code(404);
            return;
        }

        $coloresPermitidos = ['0087ca', '008b52', 'da291c'];
        $color = strtolower(ltrim((string) ($_GET['color'] ?? '0087ca'), '#'));
        if (!in_array($color, $coloresPermitidos, true)) {
            $color = '0087ca';
        }
        $formato = (string) ($_GET['formato'] ?? 'predeterminada');
        if (!in_array($formato, ['predeterminada', 'a4'], true)) {
            $formato = 'predeterminada';
        }

        $niveles = [];
        $collator = class_exists(\Collator::class) ? \Collator::create('es_MX') : null;
        foreach (RequisitosLegalesCalendario::NIVELES_GOBIERNO as $nivel) {
            $niveles[$nivel] = RequisitosLegalesCalendario::NivelGobierno($nivel, $idEstacion, 0)->all();
            usort($niveles[$nivel], static function (array $a, array $b) use ($collator): int {
                $dependenciaA = (string) ($a['dependencia'] ?? '');
                $dependenciaB = (string) ($b['dependencia'] ?? '');
                $comparacion = $collator instanceof \Collator
                    ? $collator->compare($dependenciaA, $dependenciaB)
                    : false;
                if ($comparacion === false) {
                    $asciiA = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $dependenciaA);
                    $asciiB = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $dependenciaB);
                    $comparacion = strnatcasecmp($asciiA === false ? $dependenciaA : $asciiA, $asciiB === false ? $dependenciaB : $asciiB);
                }
                return $comparacion ?: strnatcasecmp((string) ($a['permiso'] ?? ''), (string) ($b['permiso'] ?? ''));
            });
        }
        $totalFilas = array_sum(array_map('count', $niveles));
        $totalNiveles = count(array_filter($niveles, static fn(array $filas): bool => $filas !== []));
        $altoExtendido = max(595, 240 + ($totalFilas * 46) + ($totalNiveles * 24));

        $html = '<!doctype html><html lang="es"><head><meta charset="UTF-8"><title>Calendario de Requisitos Legales</title>
            <style>
                @page { margin: 8pt; }
                html, body { margin: 0; padding: 0; font-family: DejaVu Sans, Arial, sans-serif; color: #263746; font-size: 8pt; }
                table { width: 100%; border-collapse: collapse; table-layout: fixed; }
                thead { display: table-header-group; }
                tr { page-break-inside: avoid; }
                th, td { border: 1px solid #ccd6df; padding: 5px 6px; vertical-align: middle; text-align: center; white-space: normal; word-wrap: break-word; }
                thead th { color: #fff; padding: 8px 5px; font-size: 8pt; }
                .nivel th { background: #' . $color . '; color: #fff; font-size: 9pt; padding: 6px 8px; }
                .requisito td { font-size: 7.5pt; line-height: 1.28; }
                .alterna td { background: #f3f7fa; }
                .permiso { text-align: center; font-weight: 600; }
            </style></head><body><table>
            <colgroup><col style="width:18%"><col style="width:31%"><col style="width:10%"><col style="width:11%"><col style="width:12%"><col style="width:18%"></colgroup>
            <thead><tr>';

        foreach (['Dependencia', 'Permiso', 'Vigencia', 'Fecha de emisión', 'Fecha de vencimiento', 'Renovación'] as $encabezado) {
            $html .= '<th style="background:#' . $color . ';">' . htmlspecialchars($encabezado, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</th>';
        }
        $html .= '</tr></thead><tbody>';

        $indiceFila = 0;
        foreach ($niveles as $nivel => $filas) {
            $html .= $this->renderNivelConFormato($nivel, $filas, $indiceFila);
        }
        $html .= '</tbody></table></body></html>';

        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        if ($formato === 'a4') {
            $dompdf->setPaper('A4', 'landscape');
        } else {
            $dompdf->setPaper([0, 0, 842, $altoExtendido], 'portrait');
        }
        $dompdf->render();
        $dompdf->stream('Calendario-Requisitos-Legales.pdf', ['Attachment' => true]);
    }

    private function renderNivelConFormato(string $titulo, array $data, int &$indiceFila): string
    {
        if ($data === []) {
            return '';
        }
        $seguro = static fn($valor): string => htmlspecialchars((string) ($valor ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<tr class="nivel"><th colspan="6">Nivel de Gobierno: ' . $seguro($titulo) . '</th></tr>';
        foreach ($data as $row) {
            $clase = ($indiceFila++ % 2 === 1) ? ' alterna' : '';
            $html .= '<tr class="requisito' . $clase . '">'
                . '<td>' . $seguro($row['dependencia'] ?? '') . '</td>'
                . '<td class="permiso">' . $seguro($row['permiso'] ?? '') . '</td>'
                . '<td>' . $seguro($row['vigencia'] ?? '') . '</td>'
                . '<td>' . $seguro(formatearFechaCorta($row['fecha_emision'] ?? '')) . '</td>'
                . '<td>' . $seguro(formatearFechaCorta($row['fecha_vencimiento'] ?? '')) . '</td>'
                . '<td>' . $seguro($row['renovacion'] ?? '') . '</td></tr>';
        }
        return $html;
    }

    private function renderNivelOriginal($titulo, $data): string
    {
        $html = '<tr><td class="text-center table-info" colspan="6"><b>Nivel de Gobierno ' . $titulo . '</b></td></tr>';
        foreach ($data as $row) {
            $html .= '<tr><td>' . $row['dependencia'] . '</td><td><b>' . $row['permiso'] . '</b></td>'
                . '<td>' . $row['vigencia'] . '</td><td>' . formatearFechaCorta($row['fecha_emision']) . '</td>'
                . '<td>' . formatearFechaCorta($row['fecha_vencimiento']) . '</td><td>' . $row['renovacion'] . '</td></tr>';
        }
        return $html;
    }

    public function requisitosLegalesConfiguracion()
    {

        $title = 'REQUISITOS LEGALES CONFIGURACIÓN';
        // Buscar permisos de los modulos
        $permisos = ModuloService::permisosSesion($this->modulo);

        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('SASISOPA', '/sasisopa');
        Breadcrumb::add('3. REQUISITOS LEGALES', '/sasisopa/requisitos-legales');
        Breadcrumb::add($title, '');

        $idEstacion = $this->estacionModulo();

        $data = [
            'title' => $title,
            'permisos' => $permisos,
            'modulo' => $this->modulo,
            'estacionId' => $idEstacion,
            'moduleStationKey' => 'sasisopa',
            'filtro_usuario' => $this->filtro_usuario,
            'links' => [
                '/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css',
                '/libs/select2/dist/css/select2.min.css',
                '/css/select2-modal.css?v=' . time(),
            ],
            'scripts' => [
                '/js/vendor.min.js',
                '/js/core/module-station-selector.js?v=' . time(),
                '/libs/datatables.net/js/jquery.dataTables.min.js',
                '/libs/select2/dist/js/select2.full.min.js',
                '/libs/select2/dist/js/select2.min.js',
                '/js/requisitoslegales/configuracion.datatable.init.js?v=' . time(),
                '/js/requisitoslegales/configuracion.actions.init.js?v=' . time(),
            ]
        ];

        View::render('requisitoslegales/configuracion', $data, 'sasisopa');
    }

    public function datatableConfiguracion()
    {

        $idEstacion = $this->estacionModulo();
        $estacion = $idEstacion ? Estacion::find($idEstacion) : null;

        $estado = $estacion?->di_estado;
        $municipio = $estacion?->di_municipio;
        // permisos
        $permisoEliminar = ModuloService::validaPermiso($this->modulo, 'eliminar');

        $data = RequisitosLegalesLista::select('id', 'nivel_gobierno', 'dependencia', 'permiso', 'fundamento')
            ->whereIn('id_estacion', [$idEstacion, 0])
            ->where('estado', 1)
            ->where(function ($query) use ($municipio, $estado) {

                // Municipal
                $query->where(function ($q) use ($municipio) {
                    $q->where('nivel_gobierno', 'Municipal')
                        ->where('mun_alc_est', $municipio);
                });

                // Estatal
                $query->orWhere(function ($q) use ($estado) {
                    $q->where('nivel_gobierno', 'Estatal')
                        ->where('mun_alc_est', $estado);
                });

                // Federal y Varios (sin filtro extra)
                $query->orWhereIn('nivel_gobierno', ['Federal', 'Varios']);
            })
            ->orderBy('dependencia', 'asc')
            ->get();

        echo json_encode([
            "data" => $data,
            "permisos" => [
                "eliminar" => $permisoEliminar
            ]
        ]);

        exit;
    }

    public function deleteConfiguracion()
    {
        header('Content-Type: application/json; charset=utf-8');

        $data = json_decode(file_get_contents('php://input'), true);
        $id = $data['id'] ?? null;

        if (!ModuloService::validaPermiso($this->modulo, 'eliminar')) {
            echo json_encode([
                'success' => false,
                'message' => 'No tienes permiso para eliminar'
            ]);
            return;
        }

        if (!$id) {
            echo json_encode([
                'success' => false,
                'message' => 'ID requerido'
            ]);
            return;
        }

        $requisito = RequisitosLegalesLista::find($id);

        if (!$requisito) {
            echo json_encode([
                'success' => false,
                'message' => 'No existe el registro'
            ]);
            return;
        }

        $idEstacion = $this->estacionModulo();

        if ($requisito->disabled != 0) {
            echo json_encode([
                'success' => false,
                'message' => 'No se puede eliminar'
            ]);
            return;
        }

        if ($idEstacion && !in_array((int) $requisito->id_estacion, [(int) $idEstacion, 0])) {
            echo json_encode([
                'success' => false,
                'message' => 'No se puede eliminar'
            ]);
            return;
        }

        $requisito->estado = 0;
        $requisito->save();

        echo json_encode([
            'success' => true,
            'message' => 'Requisito Legal eliminado correctamente'
        ]);
    }

    public function getDependencias()
    {
        header('Content-Type: application/json');

        $idEstacion = $this->estacionModulo();

        $data = RequisitosLegalesDependencia::whereIn('id_estacion', [$idEstacion, 0])
            ->where('estado', 1)
            ->orderBy('dependencia', 'asc')
            ->get(['id', 'dependencia']);

        echo json_encode($data);

        exit;
    }

    public function createConfiguracion()
    {

        header('Content-Type: application/json; charset=utf-8');
        $data = json_decode(file_get_contents('php://input'), true);


        $gobierno = sanitize_input($data['gobierno'] ?? null, 'string');
        $dependencia = sanitize_input($data['dependencia'] ?? null, 'string');
        $permiso = sanitize_input($data['permiso'] ?? null, 'string');
        $fundamento = sanitize_input($data['fundamento'] ?? null, 'string');


        if (!ModuloService::validaPermiso($this->modulo, 'crear')) {
            echo json_encode([
                'success' => false,
                'message' => 'No tienes permiso para crear'
            ]);
            return;
        }

        if (!$gobierno || !$dependencia || !$permiso || !$fundamento) {
            echo json_encode([
                'success' => false,
                'message' => 'Completa los campos obligatorios.'
            ]);
            return;
        }

        $idEstacion = $this->estacionModulo();
        $estacion = $idEstacion ? Estacion::find($idEstacion) : null;

        if ($gobierno == "Municipal") {
            $MA = $idEstacion ? $estacion->di_municipio : null;
        } else if ($gobierno == "Estatal") {
            $MA = $idEstacion ? $estacion->di_estado : null;
        } else if ($gobierno == "Federal") {
            $MA = "";
        } else if ($gobierno == "Varios") {
            $MA = "";
        }

        $asistencia = RequisitosLegalesLista::create([
            'nivel_gobierno'  => $gobierno,
            'mun_alc_est'     => $MA,
            'dependencia'     => $dependencia,
            'permiso'         => $permiso,
            'fundamento'      => $fundamento,
            'id_estacion'     => $idEstacion,
            'disabled'        => 0,
            'estado'          => 1
        ]);

        echo json_encode([
            'success' => true,
            'id' => $asistencia->id,
            'message' => 'Lista de asistencia guardada correctamente'
        ]);
    }

    public function requisitosLegalesDetalle($nGobierno)
    {

        $title = $nGobierno;
        // Buscar permisos de los modulos
        $permisos = ModuloService::permisosSesion($this->modulo);

        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('SASISOPA', '/sasisopa');
        Breadcrumb::add('3. REQUISITOS LEGALES', '/sasisopa/requisitos-legales');
        Breadcrumb::add($title, '');

        $idEstacion = $this->estacionModulo();

        $requisitos = RequisitosLegalesCalendario::ToRequisitosTodos($idEstacion, 0);

        $data = [
            'title' => $title,
            'permisos' => $permisos,
            'modulo' => $this->modulo,
            'estacionId' => $idEstacion,
            'moduleStationKey' => 'sasisopa',
            'filtro_usuario' => $this->filtro_usuario,
            'requisitos' => $requisitos,
            'links' => [
                '/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css',
                '/libs/select2/dist/css/select2.min.css',
                '/css/select2-modal.css?v=' . time(),
            ],
            'scripts' => [
                '/js/vendor.min.js',
                '/js/core/module-station-selector.js?v=' . time(),
                '/libs/datatables.net/js/jquery.dataTables.min.js',
                '/libs/select2/dist/js/select2.full.min.js',
                '/libs/select2/dist/js/select2.min.js',
                '/js/requisitoslegales/detalle.datatable.init.js?v=' . time(),
                '/js/requisitoslegales/detalle.actions.init.js?v=' . time(),
            ]
        ];

        View::render('requisitoslegales/detalle', $data, 'sasisopa');
    }

    public function datatableDetalle($nGobierno, $modulo)
    {

        $permisoEliminar = ModuloService::validaPermiso($this->modulo, 'eliminar');
        $permisoEditar   = ModuloService::validaPermiso($this->modulo, 'editar');
        $permisoDescargar = ModuloService::validaPermiso($this->modulo, 'descargar');

        $idEstacion = $this->estacionModulo();

        $rows = RequisitosLegalesCalendario::NivelGobierno(
            $nGobierno,
            $idEstacion,
            $modulo
        );

        $data = [];

        $estatus = [
            "titulo" => '',
            "color_css" => '',
            "color_hexa" => ''
        ];

        foreach ($rows as $row) {

            $fechaEmision = $row['fecha_emision'];
            $fechaVencimiento = $row['fecha_vencimiento'];

            if (
                empty($row['fecha_emision']) ||
                $fechaEmision === '0000-00-00' ||
                $fechaEmision === '-0001-11-30'
            ) {
                $fechaEmision = 'S/I';
            }

            if (
                empty($row['fecha_vencimiento']) ||
                $fechaVencimiento === '0000-00-00' ||
                $fechaVencimiento === '-0001-11-30'
            ) {
                $fechaVencimiento = 'S/I';
            }

            $hoy = date('Y-m-d');
            $vigencia = $row['vigencia'];
            $cumplimiento = (int)$row['cumplimiento'];
            $fechaVenc = $row['fecha_vencimiento'];

            //CASOS ESPECIALES (sin fechas)
            if ($vigencia === 'Cuando se realice cambio' || $vigencia === 'Permanente') {

                if ($cumplimiento === 100) {
                    $estatus = [
                        "titulo" => 'Finalizado',
                        "color_css" => 'text-bg-success',
                        "color_hexa" => '#198754'
                    ];
                } else {
                    $estatus = [
                        "titulo" => 'Pendiente',
                        "color_css" => 'text-bg-warning',
                        "color_hexa" => '#ffc107'
                    ];
                }
            } else {

                //VALIDAR FECHA PRIMERO
                if (
                    !empty($fechaVenc) &&
                    $fechaVenc !== '0000-00-00' &&
                    $fechaVenc !== '-0001-11-30'
                ) {

                    $fechaNotificacion = date('Y-m-d', strtotime($fechaVenc . ' -30 days'));

                    if ($fechaVenc < $hoy) {

                        //VENCIDO (PRIORIDAD MÁXIMA)
                        $estatus = [
                            "titulo" => 'Vencido',
                            "color_css" => 'text-bg-danger',
                            "color_hexa" => '#dc3545'
                        ];
                    } elseif ($fechaNotificacion <= $hoy) {

                        //PRÓXIMO A VENCER
                        $estatus = [
                            "titulo" => 'Próximo a vencer',
                            "color_css" => 'text-bg-warning',
                            "color_hexa" => '#fd7e14'
                        ];
                    } else {

                        // SOLO SI NO ESTÁ EN RIESGO
                        if ($cumplimiento === 100) {
                            $estatus = [
                                "titulo" => 'Finalizado',
                                "color_css" => 'text-bg-success',
                                "color_hexa" => '#198754'
                            ];
                        } else {
                            $estatus = [
                                "titulo" => 'Pendiente',
                                "color_css" => 'text-bg-warning',
                                "color_hexa" => '#ffc107'
                            ];
                        }
                    }
                } else {

                    // SIN FECHA → solo cumplimiento
                    if ($cumplimiento === 100) {
                        $estatus = [
                            "titulo" => 'Finalizado',
                            "color_css" => 'text-bg-success',
                            "color_hexa" => '#198754'
                        ];
                    } else {
                        $estatus = [
                            "titulo" => 'Pendiente',
                            "color_css" => 'text-bg-warning',
                            "color_hexa" => '#ffc107'
                        ];
                    }
                }
            }

            $data[] = [
                "id" => $row['id'],
                "matrix_id" => $row['matrix_id'] ?? null,
                "dependencia" => $row['dependencia'],
                "permiso" => $row['permiso'],
                "vigencia" => $row['vigencia'],
                "fecha_emision" => $fechaEmision,
                "fecha_vencimiento" => $fechaVencimiento,
                "acuse_file" => $row['acuse_file'],
                "acuse_disponible" => $row['acuse_disponible'],
                "requisito_file" => $row['requisito_file'],
                "requisito_disponible" => $row['requisito_disponible'],
                "renovacion" => $row['renovacion'],
                "cumplimiento" => $row['cumplimiento'],
                "estatus" => $estatus
            ];
        }

        echo json_encode([
            "data" => $data,
            "permisos" => [
                "eliminar" => $permisoEliminar,
                "editar"   => $permisoEditar,
                "descargar" => $permisoDescargar
            ]
        ]);

        exit;
    }

    public function getPermisos($nGobierno, $sgm, $idActual = null)
    {
        header('Content-Type: application/json');

        $idEstacion = $this->estacionModulo();
        $estacion = $idEstacion ? Estacion::find($idEstacion) : null;

        $estado = $estacion?->di_estado;
        $municipio = $estacion?->di_municipio;

        $query = RequisitosLegalesLista::whereIn('id_estacion', [$idEstacion, 0])
            ->where('nivel_gobierno', $nGobierno)
            ->where(function ($query) use ($municipio, $estado) {

                $query->where(function ($q) use ($municipio) {
                    $q->where('nivel_gobierno', 'Municipal')
                        ->where('mun_alc_est', $municipio);
                });

                $query->orWhere(function ($q) use ($estado) {
                    $q->where('nivel_gobierno', 'Estatal')
                        ->where('mun_alc_est', $estado);
                });

                $query->orWhereIn('nivel_gobierno', ['Federal', 'Varios']);
            })
            ->where('sgm', $sgm)
            ->where('estado', 1);


        if (!$idActual) {
            $query->whereDoesntHave('calendario', function ($query) use ($idEstacion) {
                $query->where('id_estacion', $idEstacion);
            });
        }

        $data = $query->selectRaw("
    id,
    CONCAT_WS(', ',
        NULLIF(nivel_gobierno,''),
        NULLIF(mun_alc_est,''),
        NULLIF(dependencia,''),
        NULLIF(permiso,'')
    ) AS permiso
")
            ->orderBy('permiso')
            ->get();

        echo json_encode($data);
        exit;
    }

    public function createPermisoDetalle()
    {
        header('Content-Type: application/json; charset=utf-8');

        if (!ModuloService::validaPermiso($this->modulo, 'crear')) {
            echo json_encode([
                'success' => false,
                'message' => 'No tienes permiso para crear'
            ]);
            return;
        }

        $nivelGobierno = sanitize_input($_POST['nivel_gobierno'] ?? null, 'string');
        $permisoId = sanitize_input($_POST['permiso'] ?? null, 'int');
        $vigencia = sanitize_input($_POST['vigencia'] ?? null, 'string');
        $fechaEmision = sanitize_input($_POST['fecha_emision'] ?? null, 'string');
        $fechaVencimiento = sanitize_input($_POST['fecha_vencimiento'] ?? null, 'string');

        if (!$nivelGobierno || !$permisoId || !$vigencia || !$fechaEmision) {
            echo json_encode([
                'success' => false,
                'message' => 'Completa los campos obligatorios.'
            ]);
            return;
        }

        $permiso = RequisitosLegalesLista::find($permisoId);

        if (!$permiso) {
            echo json_encode([
                'success' => false,
                'message' => 'El permiso seleccionado no existe'
            ]);
            return;
        }

        $meses = [
            'enero' => (int) ($_POST['enero'] ?? 0),
            'febrero' => (int) ($_POST['febrero'] ?? 0),
            'marzo' => (int) ($_POST['marzo'] ?? 0),
            'abril' => (int) ($_POST['abril'] ?? 0),
            'mayo' => (int) ($_POST['mayo'] ?? 0),
            'junio' => (int) ($_POST['junio'] ?? 0),
            'julio' => (int) ($_POST['julio'] ?? 0),
            'agosto' => (int) ($_POST['agosto'] ?? 0),
            'septiembre' => (int) ($_POST['septiembre'] ?? 0),
            'octubre' => (int) ($_POST['octubre'] ?? 0),
            'noviembre' => (int) ($_POST['noviembre'] ?? 0),
            'diciembre' => (int) ($_POST['diciembre'] ?? 0),
        ];

        $carpeta = RequisitosLegalesStorageService::privateRoot();

        $acusePath = null;
        $requisitoPath = null;
        $transactionStarted = false;

        try {

            if (!empty($_FILES['acuse_pdf']) && $_FILES['acuse_pdf']['error'] === UPLOAD_ERR_OK) {
                $acusePath = $this->guardarArchivoRequisitoLegal($_FILES['acuse_pdf'], $carpeta, 'acuse_');
            }

            if (!empty($_FILES['requisito_pdf']) && $_FILES['requisito_pdf']['error'] === UPLOAD_ERR_OK) {
                $requisitoPath = $this->guardarArchivoRequisitoLegal($_FILES['requisito_pdf'], $carpeta, 'requisito_');
            }

            Capsule::beginTransaction();
            $transactionStarted = true;

            $calendario = RequisitosLegalesCalendario::create([
                'id_estacion' => $this->estacionModulo(),
                'id_requisito_legal' => $permiso->id,
                'nivel_gobierno' => $nivelGobierno,
                'requisito_legal' => $permiso->permiso,
                'vigencia' => $vigencia,
                'enero' => $meses['enero'],
                'febrero' => $meses['febrero'],
                'marzo' => $meses['marzo'],
                'abril' => $meses['abril'],
                'mayo' => $meses['mayo'],
                'junio' => $meses['junio'],
                'julio' => $meses['julio'],
                'agosto' => $meses['agosto'],
                'septiembre' => $meses['septiembre'],
                'octubre' => $meses['octubre'],
                'noviembre' => $meses['noviembre'],
                'diciembre' => $meses['diciembre'],
                'estado' => 1
            ]);

            RequisitosLegalesMatriz::create([
                'idcalendario' => $calendario->id,
                'fecha_emision' => $fechaEmision,
                'fecha_vencimiento' => $fechaVencimiento ?: '',
                'acusepdf' => $acusePath ?: '',
                'requisitolegalpdf' => $requisitoPath ?: '',
                'estado' => 1
            ]);

            Capsule::commit();

            $cumplimiento = round(
                RequisitosLegalesCalendario::ToRequisitos($this->estacionModulo(), $nivelGobierno, 0)['Cumplimiento'] ?? 0
            );

            echo json_encode([
                'success' => true,
                'id' => $calendario->id,
                'cumplimiento' => $cumplimiento,
                'message' => 'Requisito legal guardado correctamente'
            ]);
        } catch (\Throwable $e) {
            if ($transactionStarted) {
                Capsule::rollBack();
            }

            RequisitosLegalesStorageService::deleteReference($acusePath);
            RequisitosLegalesStorageService::deleteReference($requisitoPath);

            echo json_encode([
                'success' => false,
                'message' => $e->getMessage()
            ]);
        }
    }

    private function guardarArchivoRequisitoLegal(array $file, string $carpeta, string $prefijo): string
    {
        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

        return RequisitosLegalesStorageService::storeUploadedFile($file, $prefijo);
    }

    public function deleteDetalle()
    {

        header('Content-Type: application/json; charset=utf-8');
        $data = json_decode(file_get_contents('php://input'), true);
        $id = $data['id'] ?? null;

        if (!ModuloService::validaPermiso($this->modulo, 'eliminar')) {
            echo json_encode([
                'success' => false,
                'message' => 'No tienes permiso para eliminar'
            ]);
            return;
        }

        if (!$id) {
            echo json_encode(['success' => false, 'message' => 'ID requerido']);
            return;
        }

        Capsule::beginTransaction();

        try {

            $idEstacion = $this->estacionModulo();

            $calendario = RequisitosLegalesCalendario::where('id', $id)
                ->where('id_estacion', $idEstacion)
                ->first();

            if (!$calendario) {
                throw new \Exception('Registro no encontrado');
            }

            $nivelGobierno = $calendario->nivel_gobierno;
            $matrices = RequisitosLegalesMatriz::where('idcalendario', $id)->get();


            foreach ($matrices as $m) {

                if (!empty($m->acusepdf)) {
                    $file = __DIR__ . '../../../public/uploads/' . ltrim($m->acusepdf, '/');
                    if (file_exists($file)) {
                        unlink($file);
                    }
                }

                if (!empty($m->requisitolegalpdf)) {
                    $file = __DIR__ . '../../../public/uploads/' . ltrim($m->requisitolegalpdf, '/');
                    if (file_exists($file)) {
                        unlink($file);
                    }
                }

                if ($m instanceof RequisitosLegalesMatriz) {
                    $m->delete();
                }
            }

            // eliminar calendario
            $calendario->delete();

            Capsule::commit();

            $cumplimiento = round(
                RequisitosLegalesCalendario::ToRequisitos($this->estacionModulo(), $nivelGobierno, 0)['Cumplimiento'] ?? 0
            );

            echo json_encode([
                'success' => true,
                'cumplimiento' => $cumplimiento,
                'message' => 'Requisito legal eliminado correctamente'
            ]);
            exit;
        } catch (\Throwable $e) {

            Capsule::rollBack();

            echo json_encode([
                'success' => false,
                'message' => $e->getMessage()
            ]);
            exit;
        }
    }

    public function getDetalle($id)
    {
        header('Content-Type: application/json');

        $idEstacion = $this->estacionModulo();

        $calendario = RequisitosLegalesCalendario::with([
            'requisito',
            'matriz'
        ])
            ->where('id', $id)
            ->where('id_estacion', $idEstacion)
            ->first();

        if (!$calendario) {
            echo json_encode(['success' => false]);
            exit;
        }

        if ($calendario->id_requisito_legal == 0) {

            $detalle = [
                'nivel_gobierno' => $calendario->nivel_gobierno,
                'permiso'        => $calendario->requisito_legal,
                'vigencia'       => $calendario->vigencia,
                'dependencia'    => null,
                'fundamento'     => null,
                'mun_alc_est'    => null
            ];
        } else {

            $detalleRL = $calendario->requisito;

            $detalle = [
                'nivel_gobierno' => optional($detalleRL)->nivel_gobierno,
                'permiso'        => optional($detalleRL)->permiso,
                'vigencia'       => $calendario->vigencia,
                'dependencia'    => optional($detalleRL)->dependencia,
                'fundamento'     => optional($detalleRL)->fundamento,
                'mun_alc_est'    => optional($detalleRL)->mun_alc_est
            ];
        }

        $matriz = $calendario->matriz->map(function ($m) {
            $acuseDisponible = is_string($m->acusepdf)
                && RequisitosLegalesStorageService::resolveReadablePath($m->acusepdf) !== null;
            $requisitoDisponible = is_string($m->requisitolegalpdf)
                && RequisitosLegalesStorageService::resolveReadablePath($m->requisitolegalpdf) !== null;

            return [
                'matrix_id' => (int) $m->id,
                'fecha_emision' => ($m->fecha_emision && $m->fecha_emision != '0000-00-00')
                    ? formatearFecha($m->fecha_emision)
                    : 'S/I',

                'fecha_vencimiento' => ($m->fecha_vencimiento && $m->fecha_vencimiento != '0000-00-00')
                    ? formatearFecha($m->fecha_vencimiento)
                    : 'S/I',

                'acuse' => !empty($m->acusepdf) ? basename($m->acusepdf) : '',
                'acuse_registrado' => !empty($m->acusepdf),
                'acuse_disponible' => $acuseDisponible,
                'requisito' => !empty($m->requisitolegalpdf) ? basename($m->requisitolegalpdf) : '',
                'requisito_registrado' => !empty($m->requisitolegalpdf),
                'requisito_disponible' => $requisitoDisponible
            ];
        });


        $meses = [
            'enero'      => $calendario->enero,
            'febrero'    => $calendario->febrero,
            'marzo'      => $calendario->marzo,
            'abril'      => $calendario->abril,
            'mayo'       => $calendario->mayo,
            'junio'      => $calendario->junio,
            'julio'      => $calendario->julio,
            'agosto'     => $calendario->agosto,
            'septiembre' => $calendario->septiembre,
            'octubre'    => $calendario->octubre,
            'noviembre'  => $calendario->noviembre,
            'diciembre'  => $calendario->diciembre,
        ];

        echo json_encode([
            'success' => true,
            'detalle' => $detalle,
            'matriz'  => $matriz,
            'puede_descargar' => ModuloService::validaPermiso($this->modulo, 'descargar'),
            'renovacion'   => $meses,
            'id_requisito_legal' => $calendario->id_requisito_legal
        ]);

        exit;
    }

    public function getHistorialDetalle($id)
    {
        header('Content-Type: application/json');

        $idEstacion = $_GET['idEstacion'] ?? null;

        $estacionId = !empty($idEstacion)
            ? (int) $idEstacion
            : $this->estacionModulo();

        $calendario = RequisitosLegalesCalendario::query()
            ->where('id', $id)
            ->where('id_estacion', $estacionId)
            ->first();


        if (!$calendario) {
            echo json_encode([
                'success' => false,
                'message' => 'Registro no encontrado'
            ]);
            exit;
        }

        echo json_encode([
            'success' => true,
            'rows' => $this->formatHistorialRows($calendario->id)
        ]);
        exit;
    }

    public function createHistorialDetalle($id)
    {
        header('Content-Type: application/json; charset=utf-8');

        $idEstacion = $_POST['idEstacion'] ?? null;
        $fechaEmision = $_POST['fecha_emision'] ?? null;
        $fechaVencimiento = $_POST['fecha_vencimiento'] ?? '';

        $acusePath = '';
        $requisitoPath = '';

        $estacionId = !empty($idEstacion)
            ? (int) $idEstacion
            : $this->estacionModulo();

        $calendario = RequisitosLegalesCalendario::where('id', $id)
            ->where('id_estacion', $estacionId)
            ->first();

        if (!$calendario) {
            echo json_encode([
                'success' => false,
                'message' => 'Registro no encontrado'
            ]);
            exit;
        }

        if (!$fechaEmision) {
            echo json_encode([
                'success' => false,
                'message' => 'Completa los campos obligatorios.'
            ]);
            exit;
        }

        $carpeta = RequisitosLegalesStorageService::privateRoot();
        $oldAcusePath = $matriz->acusepdf ?? null;
        $oldRequisitoPath = $matriz->requisitolegalpdf ?? null;
        $newAcusePath = null;
        $newRequisitoPath = null;

        try {
            if (!empty($_FILES['acuse_pdf']) && $_FILES['acuse_pdf']['error'] === UPLOAD_ERR_OK) {
                $acusePath = $this->guardarArchivoRequisitoLegal($_FILES['acuse_pdf'], $carpeta, 'acuse_hist_');
            }

            if (!empty($_FILES['requisito_pdf']) && $_FILES['requisito_pdf']['error'] === UPLOAD_ERR_OK) {
                $requisitoPath = $this->guardarArchivoRequisitoLegal($_FILES['requisito_pdf'], $carpeta, 'requisito_hist_');
            }

            RequisitosLegalesMatriz::create([
                'idcalendario' => $calendario->id,
                'fecha_emision' => $fechaEmision,
                'fecha_vencimiento' => $fechaVencimiento ?: null,
                'acusepdf' => $acusePath,
                'requisitolegalpdf' => $requisitoPath,
                'estado' => 1
            ]);

            echo json_encode([
                'success' => true,
                'rows' => $this->formatHistorialRows($calendario->id),
                'cumplimiento' => $this->getCumplimientoPorCalendario($calendario),
                'message' => 'Historial guardado correctamente'
            ]);
            exit;
        } catch (\Throwable $e) {
            RequisitosLegalesStorageService::deleteReference($acusePath);
            RequisitosLegalesStorageService::deleteReference($requisitoPath);

            echo json_encode([
                'success' => false,
                'message' => $e->getMessage()
            ]);
            exit;
        }
    }

    public function updateHistorialDetalle($id)
    {
        header('Content-Type: application/json; charset=utf-8');

        $idEstacion = $_POST['idEstacion'] ?? null;
        $estacionId = !empty($idEstacion)
            ? (int) $idEstacion
            : $this->estacionModulo();

        $matriz = RequisitosLegalesMatriz::find($id);

        if (!$matriz) {
            echo json_encode([
                'success' => false,
                'message' => 'Registro no encontrado'
            ]);
            exit;
        }

        $calendario = RequisitosLegalesCalendario::where('id', $matriz->idcalendario)
            ->where('id_estacion', $estacionId)
            ->first();

        if (!$calendario) {
            echo json_encode([
                'success' => false,
                'message' => 'Calendario no encontrado'
            ]);
            exit;
        }

        $fechaEmision = $_POST['fecha_emision'] ?? null;
        $fechaVencimiento = $_POST['fecha_vencimiento'] ?? '';

        if (!$fechaEmision) {
            echo json_encode([
                'success' => false,
                'message' => 'Completa los campos obligatorios.'
            ]);
            exit;
        }

        $carpeta = RequisitosLegalesStorageService::privateRoot();

        try {
            $matriz->fecha_emision = $fechaEmision;
            $matriz->fecha_vencimiento = $fechaVencimiento ?: null;

            if (!empty($_FILES['acuse_pdf']) && $_FILES['acuse_pdf']['error'] === UPLOAD_ERR_OK) {
                $newAcusePath = $this->guardarArchivoRequisitoLegal($_FILES['acuse_pdf'], $carpeta, 'acuse_hist_');
                $matriz->acusepdf = $newAcusePath;
            }

            if (!empty($_FILES['requisito_pdf']) && $_FILES['requisito_pdf']['error'] === UPLOAD_ERR_OK) {
                $newRequisitoPath = $this->guardarArchivoRequisitoLegal($_FILES['requisito_pdf'], $carpeta, 'requisito_hist_');
                $matriz->requisitolegalpdf = $newRequisitoPath;
            }

            $matriz->save();

            if ($newAcusePath !== null) {
                RequisitosLegalesStorageService::deleteReference($oldAcusePath);
            }
            if ($newRequisitoPath !== null) {
                RequisitosLegalesStorageService::deleteReference($oldRequisitoPath);
            }

            echo json_encode([
                'success' => true,
                'rows' => $this->formatHistorialRows($calendario->id),
                'cumplimiento' => $this->getCumplimientoPorCalendario($calendario),
                'message' => 'Historial actualizado correctamente'
            ]);
            exit;
        } catch (\Throwable $e) {
            RequisitosLegalesStorageService::deleteReference($newAcusePath);
            RequisitosLegalesStorageService::deleteReference($newRequisitoPath);
            echo json_encode([
                'success' => false,
                'message' => $e->getMessage()
            ]);
            exit;
        }
    }

    public function deleteHistorialDetalle()
    {
        header('Content-Type: application/json; charset=utf-8');
        $data = json_decode(file_get_contents('php://input'), true);
        $id = $data['id'] ?? null;

        $matriz = RequisitosLegalesMatriz::find($id);

        if (!$matriz) {
            echo json_encode([
                'success' => false,
                'message' => 'Registro no encontrado'
            ]);
            exit;
        }


        $calendario = RequisitosLegalesCalendario::where('id', $matriz->idcalendario)
            ->where('id_estacion', $this->estacionModulo())
            ->first();

        if (!$calendario) {
            echo json_encode([
                'success' => false,
                'message' => 'Calendario no encontrado'
            ]);
            exit;
        }

        RequisitosLegalesStorageService::deleteReference($matriz->acusepdf ?? null);
        RequisitosLegalesStorageService::deleteReference($matriz->requisitolegalpdf ?? null);

        $matriz->delete();

        echo json_encode([
            'success' => true,
            'rows' => $this->formatHistorialRows($calendario->id),
            'cumplimiento' => $this->getCumplimientoPorCalendario($calendario),
            'message' => 'Historial eliminado correctamente'
        ]);
        exit;
    }

    private function formatHistorialRows($calendarioId)
    {
        $puedeDescargar = ModuloService::validaPermiso($this->modulo, 'descargar');

        return RequisitosLegalesMatriz::where('idcalendario', $calendarioId)
            ->orderBy('fecha_emision', 'desc')
            ->get()
            ->map(function ($row) use ($puedeDescargar) {
                $acuseDisponible = is_string($row->acusepdf)
                    && RequisitosLegalesStorageService::resolveReadablePath($row->acusepdf) !== null;
                $requisitoDisponible = is_string($row->requisitolegalpdf)
                    && RequisitosLegalesStorageService::resolveReadablePath($row->requisitolegalpdf) !== null;

                return [
                    'id' => $row->id,
                    'fecha_emision' => $row->fecha_emision ? formatearFecha($row->fecha_emision) : 'S/I',
                    'fecha_vencimiento' => $row->fecha_vencimiento ? formatearFecha($row->fecha_vencimiento) : 'S/I',
                    'fecha_emision_raw' => $row->fecha_emision ? $row->fecha_emision->format('Y-m-d') : '',
                    'fecha_vencimiento_raw' => $row->fecha_vencimiento ? $row->fecha_vencimiento->format('Y-m-d') : '',
                    'acusepdf' => !empty($row->acusepdf) ? basename($row->acusepdf) : '',
                    'acusepdf_registrado' => !empty($row->acusepdf),
                    'acusepdf_disponible' => $acuseDisponible,
                    'requisitolegalpdf' => !empty($row->requisitolegalpdf) ? basename($row->requisitolegalpdf) : '',
                    'requisitolegalpdf_registrado' => !empty($row->requisitolegalpdf),
                    'requisitolegalpdf_disponible' => $requisitoDisponible,
                    'puede_descargar' => $puedeDescargar
                ];
            })->values();
    }

    private function getCumplimientoPorCalendario(RequisitosLegalesCalendario $calendario)
    {
        return round(
            RequisitosLegalesCalendario::ToRequisitos($this->estacionModulo(), $calendario->nivel_gobierno, 0)['Cumplimiento'] ?? 0
        );
    }

    public function updatePermisoDetalle($id)
    {
        header('Content-Type: application/json');

        if (!ModuloService::validaPermiso($this->modulo, 'editar')) {
            echo json_encode([
                'success' => false,
                'message' => 'No tienes permiso para editar'
            ]);
            return;
        }

        try {

            $idEstacion = $this->estacionModulo();

            $registro = RequisitosLegalesCalendario::where('id', $id)
                ->where('id_estacion', $idEstacion)
                ->first();

            if (!$registro) {
                echo json_encode([
                    'success' => false,
                    'message' => 'Registro no encontrado'
                ]);
                exit;
            }

            $permiso = $_POST['permiso'] ?? null;
            $vigencia = $_POST['vigencia'] ?? null;

            if (!$permiso || !$vigencia) {
                echo json_encode([
                    'success' => false,
                    'message' => 'Datos incompletos'
                ]);
                exit;
            }


            $registro->id_requisito_legal = $permiso;
            $registro->vigencia = $vigencia;


            $registro->enero = $_POST['enero'] ?? 0;
            $registro->febrero = $_POST['febrero'] ?? 0;
            $registro->marzo = $_POST['marzo'] ?? 0;
            $registro->abril = $_POST['abril'] ?? 0;
            $registro->mayo = $_POST['mayo'] ?? 0;
            $registro->junio = $_POST['junio'] ?? 0;
            $registro->julio = $_POST['julio'] ?? 0;
            $registro->agosto = $_POST['agosto'] ?? 0;
            $registro->septiembre = $_POST['septiembre'] ?? 0;
            $registro->octubre = $_POST['octubre'] ?? 0;
            $registro->noviembre = $_POST['noviembre'] ?? 0;
            $registro->diciembre = $_POST['diciembre'] ?? 0;

            $registro->save();

            $cumplimiento = round(
                RequisitosLegalesCalendario::ToRequisitos($this->estacionModulo(), $registro->nivel_gobierno, 0)['Cumplimiento'] ?? 0
            );

            echo json_encode([
                'success' => true,
                'cumplimiento' => $cumplimiento,
                'message' => 'Registro actualizado correctamente'
            ]);
        } catch (\Throwable $e) {

            echo json_encode([
                'success' => false,
                'message' => 'Error al actualizar',
                'error' => $e->getMessage()
            ]);
        }

        exit;
    }
}
