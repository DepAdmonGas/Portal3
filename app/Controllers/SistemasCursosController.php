<?php

namespace App\Controllers;

use Illuminate\Database\Capsule\Manager as DB;

use App\Models\Estacion;
use App\Models\Usuario;
use App\Models\Sasisopa\CursoModulo;
use App\Models\Sasisopa\CursoTema;
use App\Models\Sasisopa\CursoTemaPregunta;
use App\Models\Sasisopa\CursoTemaPreguntaRespuesta;


use App\Core\View;
use App\Core\Breadcrumb;
use App\Core\CsrfToken;
use App\Core\JsonResponse;
use App\Core\Request;
use App\Core\Session;
use App\Models\Sasisopa\CursoEvaluacion;
use App\Services\DropdownYearMesService;
use App\Services\ProgramacionCursosService;

class SistemasCursosController extends BaseController
{
    private const MAX_CURSO_PDF_BYTES = 10485760;

    public function apartados(): void
    {
        $this->exigirAdministradorCursos();

        $title = 'Cursos';
        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('Sistemas', '/sistemas');
        Breadcrumb::add($title);

        View::render('sistemas/cursos-index', [
            'title' => $title,
            'links' => [],
            'scripts' => ['/js/vendor.min.js'],
        ], 'main');
    }

    public function index(): void
    {
        $usuario = Usuario::find($this->userId());

        if (!$usuario || (int) $usuario->id_puesto !== 25) {
            header('Location: /home');
            exit;
        }

        $modulos = CursoModulo::query()
            ->select([
                'id',
                'num_modulo',
                'titulo',
            ])
            ->orderBy('num_modulo')
            ->get();

        $title = 'Configuración';

        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('Sistemas', '/sistemas');
        Breadcrumb::add('Cursos', '/sistemas/cursos');
        Breadcrumb::add($title, '');

        $data = [
            'title' => $title,

            'modulos' => $modulos,

            'links' => [
                '/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css'
            ],

            'scripts' => [
                '/js/vendor.min.js',
                '/libs/datatables.net/js/jquery.dataTables.min.js',
                '/js/cursos/configuracion.datatable.init.js?v=' . time(),
                '/js/cursos/configuracion.actions.init.js?v=' . time()
            ]
        ];

        View::render(
            'cursos/configuracion',
            $data,
            'main'
        );
    }

    public function datatable(): void
    {
        try {

            $temas = CursoTema::query()
                ->select([
                    'tb_cursos_temas.id',
                    'tb_cursos_temas.id_modulo',
                    'tb_cursos_temas.num_tema',
                    'tb_cursos_temas.titulo',
                    'tb_cursos_temas.archivo',
                    'tb_cursos_temas.categoria',

                    'tb_cursos_modulos.id AS modulo_id',
                    'tb_cursos_modulos.num_modulo',
                    'tb_cursos_modulos.titulo AS modulo',
                ])
                ->join(
                    'tb_cursos_modulos',
                    'tb_cursos_temas.id_modulo',
                    '=',
                    'tb_cursos_modulos.id'
                )
                ->orderBy('tb_cursos_temas.num_tema')
                ->get();

            $temas->each(static function ($tema): void {
                $url = self::urlPdfTema($tema->archivo ?? null);
                $tema->archivo_disponible = $url !== null;
                $tema->archivo_url = $url ?? '';
            });

            JsonResponse::custom([
                'success' => true,
                'data' => $temas,
            ]);
        } catch (\Throwable $e) {

            JsonResponse::custom([
                'success' => false,
                'message' => 'No fue posible cargar los cursos.',
                'data' => [],
            ]);
        }
    }

    public function crearModulo(): void
    {
        try {

            $data = $this->requestData();

            $titulo = trim(
                (string) ($data['titulo'] ?? '')
            );

            if ($titulo === '') {

                JsonResponse::custom([
                    'success' => false,
                    'message' => 'Ingresa el título del módulo.',
                ]);

                return;
            }

            $ultimo = CursoModulo::query()
                ->max('num_modulo');

            $numModulo = ((int) $ultimo) + 1;

            $modulo = CursoModulo::create([
                'titulo' => $titulo,
                'num_modulo' => $numModulo,
            ]);

            JsonResponse::custom([
                'success' => true,
                'message' => 'Módulo agregado correctamente.',
                'data' => [
                    'id' => (int) $modulo->id,
                    'num_modulo' => (int) $modulo->num_modulo,
                    'titulo' => $modulo->titulo,
                ],
            ]);
        } catch (\Throwable $e) {

            JsonResponse::custom([
                'success' => false,
                'message' => 'No fue posible agregar el módulo.',
            ]);
        }
    }

    public function editarModulo(): void
    {
        try {

            $data = $this->requestData();

            $id = (int) ($data['id'] ?? 0);

            $titulo = trim(
                (string) ($data['titulo'] ?? '')
            );

            if ($id <= 0) {

                JsonResponse::custom([
                    'success' => false,
                    'message' => 'Módulo no válido.',
                ]);

                return;
            }

            if ($titulo === '') {

                JsonResponse::custom([
                    'success' => false,
                    'message' => 'El título del módulo no puede estar vacío.',
                ]);

                return;
            }

            $modulo = CursoModulo::find($id);

            if (!$modulo) {

                JsonResponse::custom([
                    'success' => false,
                    'message' => 'El módulo no existe.',
                ]);

                return;
            }

            $modulo->titulo = $titulo;
            $modulo->save();

            JsonResponse::custom([
                'success' => true,
                'message' => 'Módulo actualizado correctamente.',
            ]);
        } catch (\Throwable $e) {

            JsonResponse::custom([
                'success' => false,
                'message' => 'No fue posible actualizar el módulo.',
            ]);
        }
    }

    public function crearTema(): void
    {
        $this->exigirAdministradorCursos(true);
        $archivoGuardado = null;
        try {

            $data = $this->requestData();

            $idModulo = (int) ($data['id_modulo'] ?? 0);

            $titulo = trim(
                (string) ($data['titulo'] ?? '')
            );

            if ($idModulo <= 0) {

                JsonResponse::custom([
                    'success' => false,
                    'message' => 'Selecciona un módulo.',
                ]);

                return;
            }

            if ($titulo === '') {

                JsonResponse::custom([
                    'success' => false,
                    'message' => 'Ingresa el nombre del tema.',
                ]);

                return;
            }

            $modulo = CursoModulo::find($idModulo);

            if (!$modulo) {

                JsonResponse::custom([
                    'success' => false,
                    'message' => 'El módulo seleccionado no existe.',
                ]);

                return;
            }

            $archivoGuardado = $this->guardarPdfTema($_FILES['archivo'] ?? null);

            $ultimoTema = CursoTema::query()
                ->where(
                    'id_modulo',
                    $idModulo
                )
                ->max('num_tema');

            $numTema = ((int) $ultimoTema) + 1;

            $tema = CursoTema::create([
                'id_modulo' => $idModulo,
                'num_tema' => $numTema,
                'titulo' => $titulo,
                'archivo' => $archivoGuardado ?? '',
                'confi_mes' => 0,
                'confi_lista' => 0,
                'categoria' => '',
                'estado' => 1,
            ]);

            JsonResponse::custom([
                'success' => true,
                'message' => 'Tema agregado correctamente.',
                'data' => [
                    'id' => (int) $tema->id,
                ],
            ]);
        } catch (\Throwable $e) {

            $this->eliminarPdfTema($archivoGuardado);
            error_log('Sistemas / creación de tema: ' . $e->getMessage());

            JsonResponse::custom([
                'success' => false,
                'message' => 'Error al crear',
            ]);
        }
    }

    public function editarTema(): void
    {
        try {

            $data = $this->requestData();

            $id = (int) ($data['id'] ?? 0);

            $campo = (string) ($data['campo'] ?? '');

            $valor = trim(
                (string) ($data['valor'] ?? '')
            );

            if ($id <= 0) {

                JsonResponse::custom([
                    'success' => false,
                    'message' => 'Tema no válido.',
                ]);

                return;
            }

            if (
                !in_array(
                    $campo,
                    [
                        'titulo',
                        'categoria',
                    ],
                    true
                )
            ) {

                JsonResponse::custom([
                    'success' => false,
                    'message' => 'Campo no permitido.',
                ]);

                return;
            }

            $tema = CursoTema::find($id);

            if (!$tema) {

                JsonResponse::custom([
                    'success' => false,
                    'message' => 'El tema no existe.',
                ]);

                return;
            }

            $tema->{$campo} = $valor;

            $tema->save();

            JsonResponse::custom([
                'success' => true,
                'message' => 'Tema actualizado correctamente.',
            ]);
        } catch (\Throwable $e) {

            JsonResponse::custom([
                'success' => false,
                'message' => 'No fue posible actualizar el tema.',
            ]);
        }
    }

    public function guardarConfiguracionTema(int $id): void
    {
        $this->exigirAdministradorCursos(true);
        $entrada = $_POST ?? [];
        if ($entrada === []) {
            $entrada = Request::json();
        }
        if (is_string($entrada['original'] ?? null)) {
            $originalDecodificado = json_decode($entrada['original'], true);
            $entrada['original'] = is_array($originalDecodificado) ? $originalDecodificado : null;
        }
        $original = $entrada['original'] ?? null;
        if (!is_array($original)) {
            JsonResponse::validation('Vuelve a abrir el tema antes de guardar.');
        }
        $cambios = [];
        foreach (['titulo', 'modulo', 'categoria'] as $campo) {
            if (!is_string($entrada[$campo] ?? null) || !is_string($original[$campo] ?? null)) {
                JsonResponse::validation('Revisa los campos del tema y su módulo.');
            }
            $cambios[$campo] = trim($entrada[$campo]);
        }
        if ($cambios['titulo'] === '' || $cambios['modulo'] === '') {
            JsonResponse::validation('El nombre del tema y el nombre del módulo son obligatorios.');
        }
        if (!in_array($cambios['categoria'], ['', 'SASISOPA', 'SGM'], true)) {
            JsonResponse::validation('Selecciona SASISOPA o SGM como categoría.');
        }

        $archivoGuardado = $this->guardarPdfTema($_FILES['archivo'] ?? null);
        try {
            $resultado = DB::connection()->transaction(static function () use ($id, $cambios, $original, $archivoGuardado): array {
                $tema = CursoTema::query()->lockForUpdate()->find($id);
                $modulo = $tema ? CursoModulo::query()->lockForUpdate()->find($tema->id_modulo) : null;
                if (!$tema || !$modulo) {
                    return ['estado' => 'no-encontrado'];
                }
                if ((string)$tema->titulo !== $original['titulo']
                    || (string)$tema->categoria !== $original['categoria']
                    || (string)$modulo->titulo !== $original['modulo']
                    || (array_key_exists('archivo', $original) && (string)$tema->archivo !== (string)$original['archivo'])) {
                    return ['estado' => 'conflicto'];
                }

                $archivoAnterior = (string)($tema->archivo ?? '');
                $tema->titulo = $cambios['titulo'];
                $tema->categoria = $cambios['categoria'];
                if ($archivoGuardado !== null) {
                    $tema->archivo = $archivoGuardado;
                }
                $modulo->titulo = $cambios['modulo'];
                $tema->save();
                $modulo->save();
                return ['estado' => 'guardado', 'archivo_anterior' => $archivoAnterior];
            });
            if ($resultado['estado'] === 'no-encontrado') {
                $this->eliminarPdfTema($archivoGuardado);
                JsonResponse::notFound('No se encontró el tema o su módulo.');
            }
            if ($resultado['estado'] === 'conflicto') {
                $this->eliminarPdfTema($archivoGuardado);
                JsonResponse::conflict('Los datos cambiaron. Vuelve a abrir el tema para revisar la versión actual.');
            }
            if ($archivoGuardado !== null && $resultado['archivo_anterior'] !== $archivoGuardado) {
                $this->eliminarPdfTema($resultado['archivo_anterior']);
            }
            JsonResponse::success('Configuración del tema actualizada.');
        } catch (\Throwable $e) {
            $this->eliminarPdfTema($archivoGuardado);
            error_log('Sistemas / configuración de curso: ' . $e->getMessage());
            JsonResponse::error('No se pudo guardar la configuración del tema.', 503);
        }
    }

    public function cuestionario(int $idTema): void
    {
        $this->exigirAdministradorCursos();
        $tema = CursoTema::query()
            ->select([
                'id',
                'titulo',
            ])
            ->find($idTema);

        if (!$tema) {
            http_response_code(404);
        }

        $preguntas = !$tema ? collect() : CursoTemaPregunta::query()
            ->select([
                'id',
                'id_tema',
                'num_pregunta',
                'titulo',
            ])
            ->where(
                'id_tema',
                $idTema
            )
            ->orderBy(
                'num_pregunta'
            )
            ->get();

        $idsPreguntas = $preguntas
            ->pluck('id');

        $respuestas = $idsPreguntas->isEmpty()
            ? collect()
            : CursoTemaPreguntaRespuesta::query()
            ->select([
                'id',
                'id_pregunta',
                'num_respuesta',
                'titulo',
                'valor',
            ])
            ->whereIn(
                'id_pregunta',
                $idsPreguntas
            )
            ->orderBy(
                'num_respuesta'
            )
            ->get()
            ->groupBy(
                'id_pregunta'
            );

        $title = $tema
            ? 'Cuestionario (' . htmlspecialchars((string)$tema->titulo, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ')'
            : 'Cuestionario';

        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('Sistemas', '/sistemas');
        Breadcrumb::add('Cursos', '/sistemas/cursos');
        Breadcrumb::add('Configuración', '/sistemas/cursos/configuracion');
        Breadcrumb::add('Cuestionario', '');

        $data = [
            'title' => $title,
            'tema' => $tema,
            'preguntas' => $preguntas,
            'respuestas' => $respuestas,

            'links' => [],

            'scripts' => [
                '/js/vendor.min.js',
                '/js/cursos/cuestionario.actions.init.js?v=' . time()
            ]
        ];

        View::render(
            'cursos/cuestionario',
            $data,
            'main'
        );
    }


    public function crearPregunta(): void
    {
        try {

            $data = $this->requestData();

            $idTema = (int) ($data['id_tema'] ?? 0);

            $titulo = trim(
                (string) ($data['titulo'] ?? '')
            );

            if (
                $idTema <= 0
                || $titulo === ''
            ) {

                JsonResponse::custom([
                    'success' => false,
                    'message' => 'Ingresa la pregunta.',
                ]);

                return;
            }

            if (!CursoTema::find($idTema)) {

                JsonResponse::custom([
                    'success' => false,
                    'message' => 'El tema no existe.',
                ]);

                return;
            }

            $ultimaPregunta = CursoTemaPregunta::query()
                ->where(
                    'id_tema',
                    $idTema
                )
                ->max(
                    'num_pregunta'
                );

            $numPregunta =
                ((int) $ultimaPregunta) + 1;

            $pregunta = CursoTemaPregunta::create([
                'id_tema' => $idTema,
                'num_pregunta' => $numPregunta,
                'titulo' => $titulo,
            ]);

            JsonResponse::custom([
                'success' => true,
                'message' => 'Pregunta agregada correctamente.',
                'data' => [
                    'id' => (int) $pregunta->id,
                ],
            ]);
        } catch (\Throwable $e) {

            JsonResponse::custom([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }
    }


    /**
     * =========================================================
     * EDITAR PREGUNTA
     * =========================================================
     */
    public function editarPregunta(): void
    {
        try {

            $data = $this->requestData();

            $id = (int) ($data['id'] ?? 0);

            $titulo = trim(
                (string) ($data['titulo'] ?? '')
            );

            if ($id <= 0) {

                JsonResponse::custom([
                    'success' => false,
                    'message' => 'Pregunta no válida.',
                ]);

                return;
            }

            $pregunta = CursoTemaPregunta::find($id);

            if (!$pregunta) {

                JsonResponse::custom([
                    'success' => false,
                    'message' => 'La pregunta no existe.',
                ]);

                return;
            }

            $pregunta->titulo = $titulo;
            $pregunta->save();

            JsonResponse::custom([
                'success' => true,
                'message' => 'Pregunta actualizada correctamente.',
            ]);
        } catch (\Throwable $e) {

            JsonResponse::custom([
                'success' => false,
                'message' => 'No fue posible actualizar la pregunta.',
            ]);
        }
    }


    /**
     * =========================================================
     * CREAR RESPUESTA
     * =========================================================
     */
    public function crearRespuesta(): void
    {
        try {

            $data = $this->requestData();

            $idPregunta =
                (int) ($data['id_pregunta'] ?? 0);

            $titulo = trim(
                (string) ($data['titulo'] ?? '')
            );

            if ($idPregunta <= 0) {

                JsonResponse::custom([
                    'success' => false,
                    'message' => 'Selecciona una pregunta.',
                ]);

                return;
            }

            if ($titulo === '') {

                JsonResponse::custom([
                    'success' => false,
                    'message' => 'Ingresa la respuesta.',
                ]);

                return;
            }

            if (!CursoTemaPregunta::find($idPregunta)) {

                JsonResponse::custom([
                    'success' => false,
                    'message' => 'La pregunta no existe.',
                ]);

                return;
            }

            $ultimaRespuesta =
                CursoTemaPreguntaRespuesta::query()
                ->where(
                    'id_pregunta',
                    $idPregunta
                )
                ->max(
                    'num_respuesta'
                );

            $numRespuesta =
                ((int) $ultimaRespuesta) + 1;

            CursoTemaPreguntaRespuesta::create([
                'id_pregunta' => $idPregunta,
                'num_respuesta' => $numRespuesta,
                'titulo' => $titulo,
                'valor' => 0,
            ]);

            JsonResponse::custom([
                'success' => true,
                'message' => 'Respuesta agregada correctamente.',
            ]);
        } catch (\Throwable $e) {

            JsonResponse::custom([
                'success' => false,
                'message' => 'No fue posible agregar la respuesta.',
            ]);
        }
    }


    /**
     * =========================================================
     * RESPUESTA CORRECTA
     * =========================================================
     */
    public function respuestaCorrecta(): void
    {
        try {

            $data = $this->requestData();

            $idRespuesta =
                (int) ($data['id_respuesta'] ?? 0);

            $idPregunta =
                (int) ($data['id_pregunta'] ?? 0);

            if (
                $idRespuesta <= 0
                || $idPregunta <= 0
            ) {

                JsonResponse::custom([
                    'success' => false,
                    'message' => 'Respuesta no válida.',
                ]);

                return;
            }

            $respuesta = CursoTemaPreguntaRespuesta::query()
                ->where(
                    'id',
                    $idRespuesta
                )
                ->where(
                    'id_pregunta',
                    $idPregunta
                )
                ->first();

            if (!$respuesta) {

                JsonResponse::custom([
                    'success' => false,
                    'message' => 'La respuesta no pertenece a esta pregunta.',
                ]);

                return;
            }

            $respuesta
                ->getConnection()
                ->transaction(
                    function () use (
                        $idPregunta,
                        $respuesta
                    ) {

                        CursoTemaPreguntaRespuesta::query()
                            ->where(
                                'id_pregunta',
                                $idPregunta
                            )
                            ->update([
                                'valor' => 0,
                            ]);

                        $respuesta->valor = 1;

                        $respuesta->save();
                    }
                );

            JsonResponse::custom([
                'success' => true,
                'message' => 'Respuesta asignada correctamente.',
            ]);
        } catch (\Throwable $e) {

            JsonResponse::custom([
                'success' => false,
                'message' => 'No fue posible asignar la respuesta.',
            ]);
        }
    }


    /**
     * =========================================================
     * REQUEST
     * =========================================================
     */
    private function requestData(): array
    {
        $input = json_decode(
            file_get_contents('php://input'),
            true
        );

        if (is_array($input)) {
            return $input;
        }

        return $_POST ?? [];
    }

    /** Construye la misma ruta pública del visor e impide salir del directorio de cursos. */
    private static function urlPdfTema(?string $archivo): ?string
    {
        $relativo = trim(str_replace('\\', '/', (string)$archivo));
        if ($relativo === '' || str_starts_with($relativo, '/') || str_contains($relativo, "\0")) {
            return null;
        }

        $segmentos = explode('/', $relativo);
        foreach ($segmentos as $segmento) {
            if ($segmento === '' || $segmento === '.' || $segmento === '..') {
                return null;
            }
        }

        $directorio = realpath(rtrim(PUBLIC_PATH, '/\\') . '/uploads/archivos/cursos');
        if ($directorio === false) {
            return null;
        }

        $ruta = realpath($directorio . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segmentos));
        $prefijo = rtrim($directorio, '/\\') . DIRECTORY_SEPARATOR;
        if ($ruta === false || !str_starts_with($ruta, $prefijo) || !is_file($ruta) || !is_readable($ruta)) {
            return null;
        }

        return '/uploads/archivos/cursos/' . implode('/', array_map('rawurlencode', $segmentos));
    }

    /** Guarda un PDF opcional del material del curso y devuelve su nombre seguro. */
    private function guardarPdfTema(?array $archivo): ?string
    {
        if ($archivo === null || (int)($archivo['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }

        $error = (int)($archivo['error'] ?? UPLOAD_ERR_NO_FILE);
        $temporal = (string)($archivo['tmp_name'] ?? '');
        $tamano = (int)($archivo['size'] ?? 0);
        $nombreOriginal = (string)($archivo['name'] ?? '');
        if ($error !== UPLOAD_ERR_OK || $temporal === '' || !is_uploaded_file($temporal)) {
            JsonResponse::validation('No se pudo recibir el archivo PDF. Intenta nuevamente.');
        }
        if ($tamano <= 0 || $tamano > self::MAX_CURSO_PDF_BYTES) {
            JsonResponse::validation('El archivo PDF debe pesar máximo 10 MB.');
        }
        if (strtolower((string)pathinfo($nombreOriginal, PATHINFO_EXTENSION)) !== 'pdf') {
            JsonResponse::validation('Solo se permiten archivos PDF.');
        }

        try {
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($temporal);
        } catch (\Throwable $e) {
            $mime = false;
        }
        $firma = @file_get_contents($temporal, false, null, 0, 5);
        if ($mime !== 'application/pdf' || $firma !== '%PDF-') {
            JsonResponse::validation('El archivo seleccionado no es un PDF válido.');
        }

        $directorio = rtrim(PUBLIC_PATH, '/\\') . '/uploads/archivos/cursos';
        if (!is_dir($directorio) && !@mkdir($directorio, 0775, true) && !is_dir($directorio)) {
            JsonResponse::error('No fue posible preparar el almacenamiento de cursos.', 503);
        }
        $nombreSeguro = 'curso-' . bin2hex(random_bytes(16)) . '.pdf';
        if (!move_uploaded_file($temporal, $directorio . DIRECTORY_SEPARATOR . $nombreSeguro)) {
            JsonResponse::error('No fue posible guardar el archivo PDF.', 503);
        }

        return $nombreSeguro;
    }

    /** Elimina únicamente un archivo dentro del directorio de materiales de cursos. */
    private function eliminarPdfTema(?string $nombre): void
    {
        if ($nombre === null || $nombre === '' || basename($nombre) !== $nombre) {
            return;
        }
        $directorio = realpath(rtrim(PUBLIC_PATH, '/\\') . '/uploads/archivos/cursos');
        if ($directorio === false) {
            return;
        }
        $ruta = realpath($directorio . DIRECTORY_SEPARATOR . $nombre);
        if ($ruta === false || !is_file($ruta)) {
            return;
        }
        $prefijo = rtrim($directorio, '/\\') . DIRECTORY_SEPARATOR;
        if (str_starts_with($ruta, $prefijo)) {
            @unlink($ruta);
        }
    }

    public function programarIndex(?int $year = null): void
    {
        $this->exigirAdministradorCursos();
        $year ??= (int)date('Y');
        if (!$this->yearCalificacionValido($year)) {
            header('Location: /sistemas/cursos/programar', true, 303);
            return;
        }

        $title = 'Programación';
        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('Sistemas', '/sistemas');
        Breadcrumb::add('Cursos', '/sistemas/cursos');
        Breadcrumb::add($title);
        Breadcrumb::add(DropdownYearMesService::dropdownYearManual($year, 1));

        View::render('sistemas/cursos-programar', [
            'title' => $title,
            'year' => $year,
            'yearMesTemplate' => '/sistemas/cursos/programar/{year}',
            'pageTopControls' => 'usuarios-estaciones',
            'idestacion' => null,
            ...$this->selectorEstacionesCursos($this->estacionesPermitidas()),
            'links' => ['/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css'],
            'scripts' => [
                '/js/vendor.min.js',
                '/libs/datatables.net/js/jquery.dataTables.min.js',
                '/js/sistemas/cursos-programar.init.js',
            ],
        ], 'main');
    }

    public function resumenProgramacion(int $year): void
    {
        $this->exigirAdministradorCursos(true);
        $estacion = $this->validarEstacionProgramacion($year, Request::get('estacion'));
        try {
            $datos = (new ProgramacionCursosService())->resumen($year, $estacion);
            JsonResponse::success('Calendario consultado.', $datos);
        } catch (\Throwable $e) {
            error_log('Sistemas / consulta de programación de cursos: ' . $e->getMessage());
            JsonResponse::error('No se pudo consultar el calendario de cursos.', 503);
        }
    }

    public function guardarProgramacion(int $year): void
    {
        $administrador = $this->exigirAdministradorCursos(true);
        $estacion = $this->validarEstacionProgramacion($year, Request::jsonInput('estacion'));
        $cantidad = filter_var(Request::jsonInput('cantidad'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $personal = Request::jsonInput('personal');
        if ($cantidad === false || !is_array($personal) || $personal === []) {
            JsonResponse::validation('Selecciona el personal para programar los cursos.');
        }
        $seleccion = [];
        foreach ($personal as $valor) {
            $id = filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false || isset($seleccion[$id])) {
                JsonResponse::validation('La selección de personal no es válida.');
            }
            $seleccion[$id] = $id;
        }

        try {
            $resumen = (new ProgramacionCursosService())->programar($year, $estacion, array_values($seleccion), $cantidad);
            if ($resumen === null) {
                JsonResponse::conflict('El calendario cambió desde que lo consultaste. Revisa el resumen actualizado.');
            }
            error_log(sprintf('Sistemas / programación de cursos / administrador=%d periodo=%d estacion=%d cursos=%d',
                (int)$administrador->id, $year, $estacion, $resumen['programables']));
            JsonResponse::success('Cursos programados.', ['creados' => $resumen['programables']]);
        } catch (\Throwable $e) {
            error_log('Sistemas / guardar programación de cursos: ' . $e->getMessage());
            JsonResponse::error('No se pudieron programar los cursos.', 503);
        }
    }

    private function validarEstacionProgramacion(int $year, mixed $valor): int
    {
        $estacion = filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$this->yearCalificacionValido($year) || $estacion === false) {
            JsonResponse::validation('Selecciona un periodo y una estación válidos.');
        }
        $permitidas = $this->estacionesPermitidas();
        if ($permitidas !== null && !in_array($estacion, $permitidas, true)) {
            JsonResponse::forbidden('La estación queda fuera de tu alcance.');
        }
        if (!Estacion::query()->whereKey($estacion)->exists()) {
            JsonResponse::notFound('No se encontró la estación seleccionada.');
        }

        return $estacion;
    }

    public function calificarIndex(?int $year = null): void
    {
        $this->exigirAdministradorCursos();
        $year ??= (int)date('Y');
        if (!$this->yearCalificacionValido($year)) {
            header('Location: /sistemas/cursos/calificar', true, 303);
            return;
        }

        $title = 'Calificación';
        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('Sistemas', '/sistemas');
        Breadcrumb::add('Cursos', '/sistemas/cursos');
        Breadcrumb::add($title);
        Breadcrumb::add(DropdownYearMesService::dropdownYearManual($year, 1));

        View::render('sistemas/cursos-calificar', [
            'title' => $title,
            'year' => $year,
            'yearMesTemplate' => '/sistemas/cursos/calificar/{year}',
            'pageTopControls' => 'usuarios-estaciones',
            'idestacion' => null,
            ...$this->selectorEstacionesCursos($this->estacionesPermitidas()),
            'links' => ['/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css'],
            'scripts' => [
                '/js/vendor.min.js',
                '/libs/datatables.net/js/jquery.dataTables.min.js',
                '/js/sistemas/cursos-calificar.init.js',
            ],
        ], 'main');
    }

    public function datosCalificaciones(int $year): void
    {
        $this->exigirAdministradorCursos(true);
        $seleccion = Request::get('estaciones', []);
        if (!$this->yearCalificacionValido($year) || !is_array($seleccion)) {
            JsonResponse::validation('Selecciona un periodo y estaciones válidos.');
        }

        $estaciones = [];
        foreach ($seleccion as $idEstacion) {
            $id = filter_var($idEstacion, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                JsonResponse::validation('La selección de estaciones no es válida.');
            }
            $estaciones[] = $id;
        }
        $permitidas = $this->estacionesPermitidas();
        if ($permitidas !== null && array_diff($estaciones, $permitidas)) {
            JsonResponse::forbidden('Una estación seleccionada queda fuera de tu alcance.');
        }

        try {
            $consulta = $this->consultaCalificaciones($year, $permitidas)
                ->join('tb_usuarios as u', 'u.id', '=', 'c.id_personal')
                ->join('tb_estaciones as e', 'e.id', '=', 'c.id_estacion')
                ->leftJoin('tb_cursos_temas as t', 't.id', '=', 'c.id_tema')
                ->leftJoin('tb_cursos_modulos as m', 'm.id', '=', 't.id_modulo')
                ->select('c.id', 'u.nombre as personal', 'c.estado', 'c.resultado',
                    'e.nombre as estacion', 'e.razonsocial', 'm.num_modulo', 'm.titulo as modulo',
                    't.num_tema', 't.titulo as tema')
                ->selectRaw('CAST(c.fecha_programada AS CHAR) AS fecha_programada, CAST(c.fecha_real AS CHAR) AS fecha_real')
                ->orderByDesc('c.fecha_programada')
                ->orderByDesc('c.id');

            if ($estaciones !== []) {
                $consulta->whereIn('c.id_estacion', $estaciones);
            }
            $filas = $consulta->get()->map(static function ($curso): array {
                $fechaReal = formatearFecha($curso->fecha_real);

                return [
                    'id' => (int)$curso->id,
                    'personal' => (string)$curso->personal,
                    'estacion' => $curso->estacion ?: $curso->razonsocial,
                    'modulo' => $curso->num_modulo ? 'No. ' . $curso->num_modulo . ' · ' . $curso->modulo : 'S/I',
                    'tema' => $curso->num_tema ? 'No. ' . $curso->num_tema . ' · ' . $curso->tema : 'S/I',
                    'fechaProgramada' => (string)$curso->fecha_programada,
                    'fechaProgramadaTexto' => formatearFecha($curso->fecha_programada),
                    'fechaReal' => $fechaReal ? substr($curso->fecha_real, 0, 10) : '',
                    'fechaRealTexto' => $fechaReal,
                    'resultado' => $curso->resultado === null ? null : (float)$curso->resultado,
                    'estado' => (int)$curso->estado,
                ];
            });
            JsonResponse::success('Cursos consultados.', ['data' => $filas]);
        } catch (\Throwable $e) {
            error_log('Sistemas / consulta de calificaciones: ' . $e->getMessage());
            JsonResponse::error('No se pudieron consultar las calificaciones.', 503);
        }
    }

    public function calificarLotePorPuntaje(int $year): void
    {
        $administrador = $this->exigirAdministradorCursos(true);
        $datos = Request::json();
        $estacion = filter_var($datos['estacion'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $limite = $this->puntajeCalificacion($datos['umbral'] ?? null);
        $cantidadEsperada = filter_var($datos['cantidad'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$this->yearCalificacionValido($year) || $estacion === false || $limite === null || $cantidadEsperada === false) {
            JsonResponse::validation('Selecciona el periodo, la estación y un puntaje límite entre 0 y 100.');
        }

        try {
            $permitidas = $this->estacionesPermitidas();
            if ($permitidas !== null && !in_array($estacion, $permitidas, true)) {
                JsonResponse::forbidden('La estación queda fuera de tu alcance.');
            }
            if (!Estacion::query()->whereKey($estacion)->exists()) {
                JsonResponse::notFound('No se encontró la estación seleccionada.');
            }

            $actualizados = DB::connection()->transaction(function () use ($year, $estacion, $permitidas, $limite, $cantidadEsperada): ?int {
                $alcance = $this->consultaCalificaciones($year, $permitidas)
                    ->where('c.id_estacion', $estacion)
                    ->whereExists(static function ($consulta) {
                        $consulta->selectRaw('1')->from('tb_usuarios as u')->whereColumn('u.id', 'c.id_personal');
                    });
                $cursos = (clone $alcance)->orderBy('c.id')->lockForUpdate()->get(['c.id', 'c.estado', 'c.resultado']);
                if ($cursos->isEmpty() || $cursos->every(static fn ($curso) => (int)$curso->estado === 1 && $curso->resultado !== null)) {
                    return null;
                }

                $elegibles = $cursos->filter(static fn ($curso) => $curso->resultado !== null && (float)$curso->resultado <= $limite);
                if ($elegibles->count() !== $cantidadEsperada) {
                    return null;
                }

                $grupos = [];
                $disponibles = [];
                $anterior = null;
                foreach ($elegibles as $curso) {
                    if ($disponibles === []) {
                        $disponibles = range(85, 100);
                    }
                    $opciones = array_filter($disponibles, static fn ($nota) => $nota !== $anterior);
                    $indice = array_rand($opciones);
                    $anterior = $opciones[$indice];
                    unset($disponibles[$indice]);
                    $grupos[$anterior][] = (int)$curso->id;
                }

                $actualizados = 0;
                foreach ($grupos as $nota => $ids) {
                    foreach (array_chunk($ids, 500) as $bloque) {
                        $actualizados += (clone $alcance)->whereIn('c.id', $bloque)->update([
                            'resultado' => $nota,
                            'fecha_real' => DB::raw('c.fecha_programada'),
                            'estado' => 1,
                        ]);
                    }
                }
                return $actualizados;
            });
            if ($actualizados === null) {
                JsonResponse::conflict('El periodo ya está calificado o cambió el número de cursos elegibles. Actualiza la tabla y vuelve a revisar.');
            }

            error_log(sprintf('Sistemas / calificación administrativa aleatoria / administrador=%d periodo=%d estacion=%d limite=%d cursos=%d',
                (int)$administrador->id, $year, $estacion, $limite, $actualizados));
            JsonResponse::success('Calificaciones guardadas.', ['actualizados' => $actualizados]);
        } catch (\Throwable $e) {
            error_log('Sistemas / calificar lote por puntaje: ' . $e->getMessage());
            JsonResponse::error('No se pudo calificar el lote.', 503);
        }
    }

    public function guardarCalificacion(int $year, int $id): void
    {
        $administrador = $this->exigirAdministradorCursos(true);
        $datos = Request::json();
        $puntaje = $this->puntajeCalificacion($datos['resultado'] ?? null);
        if (!$this->yearCalificacionValido($year) || $puntaje === null) {
            JsonResponse::validation('Selecciona un periodo válido y captura una calificación entera de 0 a 100.');
        }
        if (!isset($datos['estadoAnterior']) || !is_int($datos['estadoAnterior'])
            || !array_key_exists('resultadoAnterior', $datos)
            || ($datos['resultadoAnterior'] !== null && !is_numeric($datos['resultadoAnterior']))) {
            JsonResponse::validation('Vuelve a cargar el registro antes de calificarlo.');
        }

        try {
            $permitidas = $this->estacionesPermitidas();
            $cambio = DB::connection()->transaction(function () use ($year, $id, $puntaje, $datos, $permitidas): array {
                $consulta = $this->consultaCalificaciones($year, $permitidas)->where('c.id', $id);
                $curso = (clone $consulta)->lockForUpdate()->first(['c.resultado', 'c.estado', 'c.fecha_real', 'c.fecha_programada']);
                if (!$curso) {
                    return ['estado' => 'no-encontrado'];
                }

                $anterior = $curso->resultado === null ? null : (float)$curso->resultado;
                $esperado = $datos['resultadoAnterior'] === null ? null : (float)$datos['resultadoAnterior'];
                $fechaAnterior = formatearFecha($curso->fecha_real) ? substr((string)$curso->fecha_real, 0, 10) : '';
                if ((int)$curso->estado !== $datos['estadoAnterior'] || $anterior !== $esperado
                    || $fechaAnterior !== ($datos['fechaAnterior'] ?? null)) {
                    return ['estado' => 'conflicto'];
                }

                $consulta->update([
                    'resultado' => $puntaje,
                    'fecha_real' => DB::raw('c.fecha_programada'),
                    'estado' => 1,
                ]);
                return ['estado' => 'guardado', 'fecha' => $curso->fecha_programada];
            });
            if ($cambio['estado'] === 'no-encontrado') {
                JsonResponse::notFound('No se encontró ese curso en el año y las estaciones permitidas.');
            }
            if ($cambio['estado'] === 'conflicto') {
                JsonResponse::conflict('El curso cambió desde que lo consultaste. Actualiza la tabla e inténtalo nuevamente.');
            }
            error_log(sprintf('Sistemas / calificación manual / administrador=%d curso=%d nota=%d fecha=%s',
                (int)$administrador->id, $id, $puntaje, $cambio['fecha']));
            JsonResponse::success('Calificación guardada.');
        } catch (\Throwable $e) {
            error_log('Sistemas / guardar calificación: ' . $e->getMessage());
            JsonResponse::error('No se pudo guardar la calificación.', 503);
        }
    }

    private function consultaCalificaciones(int $year, ?array $permitidas): \Illuminate\Database\Query\Builder
    {
        $consulta = DB::table('tb_cursos_calendario as c')
            ->where('c.fecha_programada', '>=', $year . '-01-01')
            ->where('c.fecha_programada', '<', ($year + 1) . '-01-01');

        return $permitidas === null ? $consulta : $consulta->whereIn('c.id_estacion', $permitidas);
    }

    private function yearCalificacionValido(int $year): bool
    {
        return $year >= 2020 && $year <= (int)date('Y');
    }

    private function puntajeCalificacion(mixed $valor): ?int
    {
        if (!is_string($valor) && !is_int($valor)) {
            return null;
        }
        $puntaje = filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100]]);
        return $puntaje === false ? null : $puntaje;
    }

    /** Vista independiente para consultar y reabrir cursos finalizados. */
    public function habilitarIndex(): void
    {
        $this->exigirAdministradorCursos();

        $idestacion = Session::get($this->filtroHabilitacionSessionKey());
        $estacionesPermitidas = $this->estacionesPermitidas();
        if ($idestacion !== null && (
            !Estacion::where('id', (int)$idestacion)->exists()
            || ($estacionesPermitidas !== null && !in_array((int)$idestacion, $estacionesPermitidas, true))
        )) {
            Session::set($this->filtroHabilitacionSessionKey(), null);
            $idestacion = null;
        }

        $title = 'Habilitar';
        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('Sistemas', '/sistemas');
        Breadcrumb::add('Cursos', '/sistemas/cursos');
        Breadcrumb::add($title, '');

        View::render('sistemas/cursos-habilitar-index', [
            'title' => $title,
            'idestacion' => $idestacion,
            'pageTopControls' => 'usuarios-estaciones',
            ...$this->selectorEstacionesCursos($estacionesPermitidas),
            'links' => [
                '/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css',
            ],
            'scripts' => [
                '/js/vendor.min.js',
                '/libs/datatables.net/js/jquery.dataTables.min.js',
                '/js/sistemas/cursos-habilitar.datatable.init.js',
            ],
        ], 'main');
    }

    /** Personal activo e inactivo, filtrable por estación sin modificar /usuarios. */
    public function datosPersonal(): void
    {
        $this->exigirAdministradorCursos(true);

        $estacionId = Session::get($this->filtroHabilitacionSessionKey());
        $estacionId = $estacionId !== null ? (int)$estacionId : null;
        $estacionesPermitidas = $this->estacionesPermitidas();

        try {
            $consulta = Usuario::query()
                ->leftJoin('tb_estaciones', 'tb_estaciones.id', '=', 'tb_usuarios.id_gas')
                ->leftJoin('tb_puestos', 'tb_puestos.id', '=', 'tb_usuarios.id_puesto')
                ->where('tb_usuarios.estatus', 0)
                ->select([
                    'tb_usuarios.id',
                    'tb_usuarios.nombre',
                    'tb_usuarios.id_gas',
                    'tb_usuarios.estatus',
                    'tb_estaciones.nombre as nombre_estacion',
                    'tb_estaciones.razonsocial as razon_social_estacion',
                    'tb_puestos.tipo_puesto as puesto',
                ])
                ->orderByRaw('LOWER(tb_usuarios.nombre) ASC')
                ->orderBy('tb_usuarios.id');

            if ($estacionId !== null) {
                $consulta->where('tb_usuarios.id_gas', $estacionId);
            }
            if ($estacionesPermitidas !== null) {
                $consulta->whereIn('tb_usuarios.id_gas', $estacionesPermitidas);
            }

            $personal = $consulta->get()->map(static function ($usuario): array {
                $estacion = trim((string)($usuario->nombre_estacion ?: $usuario->razon_social_estacion));

                return [
                    'id' => (int)$usuario->id,
                    'nombre' => (string)$usuario->nombre,
                    'puesto' => (string)($usuario->puesto ?? ''),
                    'estacion' => $estacion !== '' ? $estacion : 'Sin estación asignada',
                    'estatus' => (int)$usuario->estatus,
                ];
            })->all();

            JsonResponse::success('Personal consultado.', ['data' => $personal]);
        } catch (\Throwable $e) {
            error_log('Sistemas / habilitación de cursos / personal: ' . $e->getMessage());
            JsonResponse::error('No se pudo consultar el personal.', 503, ['data' => []]);
        }
    }

    /** Guarda el filtro de estación de esta vista sin modificar el estado de /usuarios. */
    public function actualizarFiltroHabilitacion(): void
    {
        $this->exigirAdministradorCursos(true);

        $valor = Request::jsonInput('idEstacion');
        if ($valor === null || $valor === '') {
            Session::set($this->filtroHabilitacionSessionKey(), null);
            JsonResponse::success('Se muestran todas las estaciones.', ['idEstacion' => null]);
        }

        if (filter_var($valor, FILTER_VALIDATE_INT) === false || (int)$valor < 1) {
            JsonResponse::validation('La estación seleccionada no es válida.');
        }

        $estacionId = (int)$valor;
        if (!Estacion::where('id', $estacionId)->exists()) {
            JsonResponse::validation('La estación seleccionada no existe.');
        }

        $estacionesPermitidas = $this->estacionesPermitidas();
        if ($estacionesPermitidas !== null && !in_array($estacionId, $estacionesPermitidas, true)) {
            JsonResponse::forbidden('No tienes acceso a la estación seleccionada.');
        }

        Session::set($this->filtroHabilitacionSessionKey(), $estacionId);
        JsonResponse::success('Estación seleccionada.', ['idEstacion' => $estacionId]);
    }

    /** Consulta el historial del usuario sin hidratar la fecha cero como Carbon. */
    public function cursosUsuario(int $id): void
    {
        $this->exigirAdministradorCursos();
        $usuario = $this->consultarUsuarioCursosEnAlcance($id);

        $nombrePersonalSeguro = $usuario
            ? htmlspecialchars((string)$usuario->nombre, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            : '';
        $title = $usuario ? 'Cursos (' . $nombrePersonalSeguro . ')' : 'Cursos';
        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('Sistemas', '/sistemas');
        Breadcrumb::add('Cursos', '/sistemas/cursos');
        Breadcrumb::add('Habilitar', '/sistemas/cursos/habilitar');
        Breadcrumb::add($usuario ? $title : 'Personal no encontrado', '');

        if (!$usuario) {
            http_response_code(404);
        }

        View::render('sistemas/cursos-habilitar-usuario', [
            'title' => $title,
            'usuarioCurso' => $usuario,
            'csrfToken' => CsrfToken::generate(),
            'idUsuarioCurso' => $id,
            'ocultarBadgeGlobal' => true,
            'pageBadgeText' => $usuario
                ? (trim((string)($usuario->nombre_estacion ?: $usuario->razon_social_estacion)) ?: 'Sin estación asignada')
                : '',
            'links' => [
                '/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css',
            ],
            'scripts' => [
                '/js/vendor.min.js',
                '/libs/datatables.net/js/jquery.dataTables.min.js',
                '/js/sistemas/cursos-habilitar.detalle.init.js?v=' . (@filemtime(PUBLIC_PATH . '/assets/js/sistemas/cursos-habilitar.detalle.init.js') ?: 1),
            ],
        ], 'main');
    }

    /** Entrega el historial de cursos a DataTables con el usuario limitado por multiestación. */
    public function datosCursosUsuario(int $id): void
    {
        $this->exigirAdministradorCursos(true);

        try {
            if (!$this->consultarUsuarioCursosEnAlcance($id)) {
                JsonResponse::notFound('No se encontró el usuario solicitado.');
            }

            $consulta = DB::table('tb_cursos_calendario as c')
                ->leftJoin('tb_cursos_temas as t', 't.id', '=', 'c.id_tema')
                ->leftJoin('tb_cursos_modulos as m', 'm.id', '=', 't.id_modulo')
                ->where('c.id_personal', $id)
                ->select([
                    'c.id',
                    'c.resultado',
                    'c.estado',
                    't.num_tema',
                    't.titulo as tema',
                    't.archivo',
                    'm.num_modulo',
                    'm.titulo as modulo',
                ])
                ->selectRaw('CAST(c.fecha_programada AS CHAR) AS fecha_programada_texto')
                ->selectRaw('CAST(c.fecha_real AS CHAR) AS fecha_real_texto')
                ->orderByDesc('c.fecha_programada')
                ->orderByDesc('c.id');

            $estacionesPermitidas = $this->estacionesPermitidas();
            if ($estacionesPermitidas !== null) {
                $consulta->whereIn('c.id_estacion', $estacionesPermitidas);
            }

            $cursos = $consulta->get()->map(static function ($curso): array {
                $estado = (int)$curso->estado;
                $numeroModulo = (int)($curso->num_modulo ?? 0);
                $numeroTema = (int)($curso->num_tema ?? 0);
                $nombreModulo = trim((string)($curso->modulo ?? ''));
                $nombreTema = trim((string)($curso->tema ?? ''));
                $archivoUrl = self::urlPdfTema($curso->archivo ?? null);

                return [
                    'id' => (int)$curso->id,
                    'fecha_programada' => formatearFecha($curso->fecha_programada_texto) ?: '—',
                    'fecha_programada_orden' => (string)$curso->fecha_programada_texto,
                    'modulo' => 'No. ' . ($numeroModulo > 0 ? $numeroModulo : 'S/I') . ' · ' . ($nombreModulo !== '' ? $nombreModulo : 'Módulo sin título'),
                    'tema' => 'No. ' . ($numeroTema > 0 ? $numeroTema : 'S/I') . ' · ' . ($nombreTema !== '' ? $nombreTema : 'Tema sin título'),
                    'fecha_real' => formatearFecha($curso->fecha_real_texto) ?: 'S/I',
                    'fecha_real_orden' => (string)$curso->fecha_real_texto,
                    'resultado' => $curso->resultado !== null && $estado === 1
                        ? number_format((float)$curso->resultado, 0) . '%'
                        : 'S/I',
                    'resultado_orden' => $curso->resultado !== null && $estado === 1
                        ? (float)$curso->resultado
                        : -1,
                    'estado' => $estado,
                    'archivo_disponible' => $archivoUrl !== null,
                    'archivo_url' => $archivoUrl ?? '',
                ];
            })->all();

            JsonResponse::success('Historial de cursos consultado.', ['data' => $cursos]);
        } catch (\Throwable $e) {
            error_log('Sistemas / habilitación de cursos / historial: ' . $e->getMessage());
            JsonResponse::error('No se pudo consultar el historial de cursos.', 503, ['data' => []]);
        }
    }

    /** Redirecciona la ruta anterior del detalle al formato corto vigente. */
    public function redirigirCursosUsuario(int $id): void
    {
        $this->exigirAdministradorCursos();
        header('Location: /sistemas/cursos/habilitar/' . $id, true, 303);
        exit;
    }

    /** Reabre un curso del usuario indicado y reinicia su intento en una transacción. */
    public function habilitarCurso(int $idUsuario, int $idCalendario): void
    {
        $this->exigirAdministradorCursos(true);

        try {
            $estacionesPermitidas = $this->estacionesPermitidas();
            DB::connection()->transaction(static function () use ($idUsuario, $idCalendario, $estacionesPermitidas): void {
                $curso = DB::table('tb_cursos_calendario')
                    ->where('id', $idCalendario)
                    ->where('id_personal', $idUsuario)
                    ->lockForUpdate()
                    ->first(['id', 'estado', 'id_estacion']);

                if (!$curso) {
                    throw new \RuntimeException('CURSO_NO_ENCONTRADO', 404);
                }

                if ($estacionesPermitidas !== null && !in_array((int)$curso->id_estacion, $estacionesPermitidas, true)) {
                    throw new \RuntimeException('CURSO_NO_ENCONTRADO', 404);
                }

                if ((int)$curso->estado !== 1) {
                    throw new \RuntimeException('CURSO_NO_FINALIZADO', 409);
                }

                CursoEvaluacion::query()
                    ->where('id_calendario', $idCalendario)
                    ->delete();

                $actualizados = DB::table('tb_cursos_calendario')
                    ->where('id', $idCalendario)
                    ->where('id_personal', $idUsuario)
                    ->where('estado', 1)
                    ->update([
                        'estado' => 0,
                        'resultado' => 0,
                        'fecha_real' => '0000-00-00',
                    ]);

                if ($actualizados !== 1) {
                    throw new \RuntimeException('No se pudo actualizar el curso.', 503);
                }
            });

            JsonResponse::success('Curso habilitado. La próxima evaluación comenzará sin respuestas anteriores.');
        } catch (\RuntimeException $e) {
            if ($e->getCode() === 404) {
                JsonResponse::notFound('No se encontró el curso para este usuario.');
            }
            if ($e->getCode() === 409) {
                JsonResponse::conflict('Solo se pueden habilitar cursos que ya estén finalizados.');
            }

            error_log('Sistemas / habilitación de cursos / actualización: ' . $e->getMessage());
            JsonResponse::error('No se pudo habilitar el curso.', 503);
        } catch (\Throwable $e) {
            error_log('Sistemas / habilitación de cursos / actualización: ' . $e->getMessage());
            JsonResponse::error('No se pudo habilitar el curso.', 503);
        }
    }

    private function exigirAdministradorCursos(bool $json = false): Usuario
    {
        $usuario = Usuario::find($this->userId());
        if ($usuario && (int)$usuario->id_puesto === 25) {
            return $usuario;
        }

        if ($json) {
            JsonResponse::forbidden('Solo el puesto 25 puede administrar la habilitación de cursos.');
        }

        header('Location: /home', true, 303);
        exit;
    }

    private function filtroHabilitacionSessionKey(): string
    {
        return 'sistemas_cursos_habilitar_estacion_' . (int)$this->userId();
    }

    private function consultarUsuarioCursosEnAlcance(int $id): ?object
    {
        $consultaUsuario = DB::table('tb_usuarios as u')
            ->leftJoin('tb_estaciones as e', 'e.id', '=', 'u.id_gas')
            ->leftJoin('tb_puestos as p', 'p.id', '=', 'u.id_puesto')
            ->where('u.id', $id)
            ->select([
                'u.id',
                'u.nombre',
                'u.id_gas',
                'u.estatus',
                'e.nombre as nombre_estacion',
                'e.razonsocial as razon_social_estacion',
                'p.tipo_puesto as puesto',
            ]);
        $estacionesPermitidas = $this->estacionesPermitidas();
        if ($estacionesPermitidas !== null) {
            $consultaUsuario->whereIn('u.id_gas', $estacionesPermitidas);
        }

        return $consultaUsuario->first();
    }

    private function selectorEstacionesCursos(?array $permitidas): array
    {
        return [
            'estaciones' => Estacion::select(['id', 'nombre', 'razonsocial'])->orderBy('numlista')->get(),
            'estacionesPermitidasSelector' => $permitidas,
        ];
    }

    private function estacionesPermitidas(): ?array
    {
        // Sistemas administra los cursos de todas las estaciones mediante el puesto 25.
        $this->exigirAdministradorCursos(true);

        return Estacion::query()->pluck('id')
            ->map(static fn ($id): int => (int)$id)
            ->all();
    }
}
