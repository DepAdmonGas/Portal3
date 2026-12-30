<?php

use FastRoute\RouteCollector;
use App\Core\Route;

return function (RouteCollector $r) {

// ---------------- AUTH ----------------

$r->addRoute('GET', '/', Route::guest(['LoginController', 'index']));
$r->addRoute('GET', '/login', Route::guest(['LoginController', 'index']));
$r->addRoute('POST', '/login/acceso', Route::guest(['LoginController', 'login']));
$r->addRoute('GET', '/login/verificar', Route::guest(['LoginController', 'twoFactorForm']));
$r->addRoute('POST', '/login/verificar', Route::middleware(['guest', 'csrf'], ['LoginController', 'verifyTwoFactor']));
$r->addRoute('POST', '/login/verificar/recuperar', Route::middleware(['guest', 'csrf'], ['LoginController', 'recoverTwoFactor']));
$r->addRoute('GET', '/recuperacion-asistida', Route::middleware([], ['PasswordRecoveryController', 'assistedForm']));
$r->addRoute('POST', '/recuperacion-asistida', Route::middleware(['csrf'], ['PasswordRecoveryController', 'redeemAssistedCode']));
$r->addRoute('GET', '/recuperar-password', Route::middleware([], ['PasswordRecoveryController', 'loginForm']));
$r->addRoute('POST', '/recuperar-password', Route::middleware(['csrf'], ['PasswordRecoveryController', 'requestLoginCode']));
$r->addRoute('GET', '/recuperar-contrasena/restablecer', Route::middleware([], ['PasswordRecoveryController', 'loginRedemptionForm']));
$r->addRoute('POST', '/recuperar-contrasena/restablecer', Route::middleware(['csrf'], ['PasswordRecoveryController', 'redeemLoginCode']));
$r->addRoute('POST', '/refresh-token', Route::auth(['LoginController', 'refreshToken']));
// Logout via POST
$r->addRoute('POST', '/logout', Route::auth(['AuthController', 'logout']));

$r->addRoute('GET', '/download', Route::auth(['DownloadController', 'download']));

// ---------------- HOME ----------------
$r->addRoute('GET', '/home', Route::auth(['HomeController', 'index']));
$r->addRoute('GET', '/mi-asistencia', Route::auth(['ChecadorEmployeeAttendanceController', 'index']));
$r->addRoute('POST', '/mi-asistencia/operacion', Route::auth(['ChecadorEmployeeAttendanceController', 'createOperation']));
$r->addRoute('POST', '/mi-asistencia/desafio', Route::auth(['ChecadorEmployeeAttendanceController', 'issueChallenge']));
$r->addRoute('POST', '/mi-asistencia/confirmar', Route::auth(['ChecadorEmployeeAttendanceController', 'confirm']));
$r->addRoute('POST', '/mi-asistencia/resultado', Route::auth(['ChecadorEmployeeAttendanceController', 'result']));
$r->addRoute('POST', '/home/tutorial/complete', Route::auth(['TutorialBienvenidaController', 'complete']));

$r->addGroup('/novedades', function (RouteCollector $r) {
    $r->addRoute('GET', '', Route::auth(['NovedadesController', 'historial']));
    $r->addRoute('GET', '/campana', Route::auth(['NovedadesController', 'campana']));
    $r->addRoute('GET', '/datos', Route::auth(['NovedadesController', 'datos']));
    $r->addRoute('GET', '/{id:\d+}', Route::auth(['NovedadesController', 'detalle']));
    $r->addRoute('POST', '/{id:\d+}/lectura', Route::auth(['NovedadesController', 'lectura']));
    $r->addRoute('POST', '/lectura-todas', Route::auth(['NovedadesController', 'lecturasTodas']));
});

$r->addGroup('/notificaciones', function (RouteCollector $r) {
    $r->addRoute('GET', '', Route::auth(['NotificacionesController', 'historial']));
    $r->addRoute('GET', '/campana', Route::auth(['NotificacionesController', 'campana']));
    $r->addRoute('GET', '/datos', Route::auth(['NotificacionesController', 'datos']));
    $r->addRoute('POST', '/{id:\\d+}/lectura', Route::auth(['NotificacionesController', 'lectura']));
    $r->addRoute('POST', '/lectura-todas', Route::auth(['NotificacionesController', 'lecturasTodas']));
});

// ---------------- SWITCHEO DE LA SESION DE LA ESTACION ----------------
$r->addRoute('POST', '/switch-estacion', Route::auth(['SwitchEstacionController', 'switchSessionEstacion']));
$r->addRoute('POST', '/api/module-context/set', Route::auth(['ModuleContextController', 'setContext']));


$r->addRoute('GET', '/menu', Route::auth(['MenuController', 'index']));

// Menú lateral de Departamento Operativo
$r->addRoute('GET', '/menu-do', Route::auth(['MenuDoController', 'index']));

// ---------------- PERSONAL ----------------
$r->addGroup('/personal', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['PersonalController', 'index']));
$r->addRoute('GET', '/datatable', Route::auth(['PersonalController', 'datatablePersonal']));
$r->addRoute('POST', '/delete', Route::auth(['PersonalController', 'deletePersonal']));
$r->addRoute('POST', '/create', Route::auth(['PersonalController', 'createPersonal']));
$r->addRoute('POST', '/update', Route::auth(['PersonalController', 'updatePersonal']));
$r->addRoute('GET', '/sgm/pdf', Route::auth(['PersonalController', 'sgmPdf']));
$r->addRoute('GET', '/{modulo}', Route::auth(['PersonalController', 'index']));
});

// ---------------- PROCEDIMIENTOS ----------------
$r->addGroup('/procedimientos', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['ProcedimientosController', 'index']));
$r->addRoute('GET', '/actividades-tecnicas/datatable', Route::auth(['ProcedimientosController', 'datatableActividadesTec']));
$r->addRoute('GET', '/visita-estacion/datatable', Route::auth(['ProcedimientosController', 'datatableVisitaES']));
$r->addRoute('POST', '/create', Route::auth(['ProcedimientosController', 'create']));
$r->addRoute('POST', '/update', Route::auth(['ProcedimientosController', 'update']));
$r->addRoute('POST', '/delete', Route::auth(['ProcedimientosController', 'delete']));
});

// ---------------- EMPRESA ----------------
$r->addGroup('/empresa', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['EmpresaController', 'index']));
$r->addRoute('GET', '/datatable', Route::auth(['EmpresaController', 'datatableEmpresa']));
$r->addRoute('POST', '/create', Route::auth(['EmpresaController', 'create']));
$r->addRoute('POST', '/update', Route::auth(['EmpresaController', 'update']));
$r->addRoute('POST', '/delete', Route::auth(['EmpresaController', 'delete']));
});

// ---------------- SEGURO ----------------
$r->addGroup('/seguro', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['SeguroController', 'index']));
$r->addRoute('GET', '/poliza-seguro/datatable', Route::auth(['SeguroController', 'datatablePolizaSeguro']));
$r->addRoute('GET', '/poliza-seguro-cobertura/datatable', Route::auth(['SeguroController', 'datatablePolizaSeguroCobertura']));

$r->addRoute('POST', '/create-poliza-seguro', Route::auth(['SeguroController', 'createPolizaSeguro']));
$r->addRoute('POST', '/create-cobertura-poliza-seguro', Route::auth(['SeguroController', 'createPolizaSeguroCobertura']));

$r->addRoute('POST', '/delete-poliza-seguro', Route::auth(['SeguroController', 'deletePolizaSeguro']));
$r->addRoute('POST', '/delete-poliza-seguro-cobertura', Route::auth(['SeguroController', 'deletePolizaSeguroCobertura']));
});


// ---------------- GRUPOS ----------------
$r->addGroup('/grupos', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['GrupoController', 'index']));
$r->addRoute('GET', '/datatable', Route::auth(['GrupoController', 'datatableGrupos']));
$r->addRoute('POST', '/create', Route::auth(['GrupoController', 'createGrupo']));
$r->addRoute('POST', '/update', Route::auth(['GrupoController', 'updateGrupo']));
$r->addRoute('POST', '/delete', Route::auth(['GrupoController', 'deleteGrupo']));
});

// ---------------- ESTACIONES ----------------
$r->addGroup('/estaciones', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['EstacionController', 'viewIndex']));
$r->addRoute('GET', '/datatable', Route::auth(['EstacionController', 'datatableEstaciones']));
$r->addRoute('GET', '/{id:\d+}', Route::auth(['EstacionController', 'obtenerEstacion']));
$r->addRoute('POST', '/create', Route::auth(['EstacionController', 'crearEstacion']));
$r->addRoute('POST', '/update', Route::auth(['EstacionController', 'actualizarEstacion']));
$r->addRoute('POST', '/delete', Route::auth(['EstacionController', 'eliminarEstacion']));
});

// ---------------- PUESTOS ----------------
$r->addGroup('/puestos', function (RouteCollector $r) {

$r->addRoute('GET', '', Route::auth(['PuestoController', 'index']));
$r->addRoute('GET', '/datatable', Route::auth(['PuestoController', 'datatablePuestos']));
$r->addRoute('GET', '/get-puestos', Route::auth(['PuestoController', 'getPuestos']));
$r->addRoute('GET', '/detail', Route::auth(['PuestoController', 'obtenerPuesto']));
$r->addRoute('POST', '/create', Route::auth(['PuestoController', 'crearPuesto']));
$r->addRoute('POST', '/update', Route::auth(['PuestoController', 'actualizarPuesto']));
$r->addRoute('POST', '/delete', Route::auth(['PuestoController', 'eliminarPuesto']));
});

// ---------------- USUARIOS ----------------
$r->addGroup('/usuarios', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['UsuarioController', 'index']));
$r->addRoute('GET', '/datatable', Route::auth(['UsuarioController', 'datatableUsuarios']));
$r->addRoute('POST', '/filtro-estacion', Route::auth(['UsuarioController', 'actualizarFiltroEstacion']));
$r->addRoute('GET', '/detail', Route::auth(['UsuarioController', 'obtenerUsuario']));
$r->addRoute('POST', '/create', Route::auth(['UsuarioController', 'crearUsuario']));
$r->addRoute('POST', '/update', Route::auth(['UsuarioController', 'actualizarUsuario']));
$r->addRoute('POST', '/delete', Route::auth(['UsuarioController', 'eliminarUsuario']));
$r->addRoute('GET', '/recuperacion/{id:\d+}', Route::auth(['RecuperacionAsistidaController', 'estado']));
$r->addRoute('POST', '/recuperacion/{id:\d+}', Route::auth(['RecuperacionAsistidaController', 'autorizar']));
$r->addRoute('POST', '/recuperacion/{id:\d+}/correo', Route::auth(['RecuperacionAsistidaController', 'enviarCorreo']));
});

// ---------------- BITACORA ADITIVO ----------------
$r->addGroup('/bitacora-aditivo', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['AditivoController', 'index']));
$r->addRoute('GET', '/datatable', Route::auth(['AditivoController', 'datatableAditivo']));
$r->addRoute('GET', '/reporte', Route::auth(['AditivoController', 'reporte']));

$r->addRoute('GET', '/inventario', Route::auth(['AditivoController', 'inventario']));
$r->addRoute('GET', '/resumen', Route::auth(['AditivoController', 'resumen']));
$r->addRoute('GET', '/resumen/datatable', Route::auth(['AditivoController', 'datatableResumen']));
$r->addRoute('GET', '/resumen/pdf', Route::auth(['AditivoController', 'resumenPdf']));

$r->addRoute('POST', '/create', Route::auth(['AditivoController', 'createAditivo']));
$r->addRoute('POST', '/delete', Route::auth(['AditivoController', 'deleteAditivo']));
$r->addRoute('POST', '/update', Route::auth(['AditivoController', 'updateAditivo']));
$r->addRoute('GET', '/totalInventario', Route::auth(['AditivoController', 'totalInventario']));

//Inventario
$r->addRoute('GET', '/datatable-inventario', Route::auth(['AditivoController', 'datatableInventario']));
$r->addRoute('POST', '/create-inventario', Route::auth(['AditivoController', 'createInventario']));
//Reporte
$r->addRoute('GET', '/datatable-reporte', Route::auth(['AditivoController', 'datatableReporte']));
$r->addRoute('POST', '/create-reporte', Route::auth(['AditivoController', 'createReporte']));
$r->addRoute('POST', '/delete-reporte', Route::auth(['AditivoController', 'deleteReporte']));
});

// ---------------- GAFETES ----------------
$r->addGroup('/solicitud-gafetes', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['GafetesController', 'index']));
$r->addRoute('GET', '/datatable', Route::auth(['GafetesController', 'datatableGafetes']));
$r->addRoute('POST', '/create-reporte', Route::auth(['GafetesController', 'createReporte']));
$r->addRoute('POST', '/delete-reporte', Route::auth(['GafetesController', 'deleteReporte']));

$r->addRoute('GET', '/formulario/{idEstacion}/{noReporte}', Route::auth(['GafetesController', 'formularioReporte']));
$r->addRoute('GET', '/datatable-formulario/{idEstacion}/{noReporte}', Route::auth(['GafetesController', 'datatableGafetesFormulario']));
$r->addRoute('POST', '/create-reporte-formulario', Route::auth(['GafetesController', 'createReporteFormulario']));
$r->addRoute('POST', '/update-reporte-formulario', Route::auth(['GafetesController', 'updateReporteFormulario']));
$r->addRoute('POST', '/delete-reporte-registro-formulario', Route::auth(['GafetesController', 'deleteReporteFormulario']));


$r->addRoute('GET', '/detalle/{idEstacion}/{noReporte}', Route::auth(['GafetesController', 'formularioSeguimiento']));
$r->addRoute('GET', '/datatable-detalle/{idEstacion}/{noReporte}', Route::auth(['GafetesController', 'datatableGafetesFormulario']));
$r->addRoute('GET', '/seguimiento/timeline/{idEstacion}/{noReporte}', Route::auth(['GafetesController', 'timelineSeguimiento']));
$r->addRoute('POST', '/seguimiento/update', Route::auth(['GafetesController', 'updateSeguimientoGafetes']));
});

// ---------------- TARJETAS ----------------
$r->addGroup('/solicitud-tarjetas', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['TarjetasController', 'index']));
$r->addRoute('GET', '/datatable', Route::auth(['TarjetasController', 'datatableTarjetas']));
$r->addRoute('POST', '/create-reporte', Route::auth(['TarjetasController', 'createReporte']));
$r->addRoute('POST', '/delete-reporte', Route::auth(['TarjetasController', 'deleteReporte']));

$r->addRoute('GET', '/formulario/{idEstacion}/{noSolicitud}', Route::auth(['TarjetasController', 'formularioReporte']));
$r->addRoute('GET', '/datatable-formulario/{idEstacion}/{noSolicitud}', Route::auth(['TarjetasController', 'datatableTarjetasFormulario']));
$r->addRoute('POST', '/create-reporte-formulario', Route::auth(['TarjetasController', 'createReporteFormulario']));
$r->addRoute('POST', '/update-reporte-formulario', Route::auth(['TarjetasController', 'updateReporteFormulario']));
$r->addRoute('POST', '/delete-reporte-formulario', Route::auth(['TarjetasController', 'deleteReporteFormulario']));

$r->addRoute('GET', '/seguimiento/timeline/{idEstacion}/{noSeguimiento}', Route::auth(['TarjetasController', 'timelineSeguimiento']));
$r->addRoute('GET', '/archivo/{idEstacion}/{noSeguimiento}', Route::auth(['TarjetasController', 'obtenerArchivoTarjeta']));
$r->addRoute('POST', '/seguimiento/update', Route::auth(['TarjetasController', 'updateSeguimientoTarjetas']));

$r->addRoute('GET', '/detalle/{idEstacion}/{noSolicitud}', Route::auth(['TarjetasController', 'formularioSeguimiento']));
});


// ---------------- CONFIGURACION ----------------
$r->addGroup('/configuracion', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['ConfiguracionController', 'index']));
$r->addRoute('GET', '/checador/permisos-capacidades', Route::auth(['ChecadorController', 'systemsCapabilityGrantIndex']));
$r->addRoute('GET', '/checador/permisos-capacidades/puestos/{positionId:\\d+}', Route::auth(['ChecadorController', 'systemsCapabilityGrantPosition']));
$r->addRoute('GET', '/checador/permisos-capacidades/usuarios/{userId:\\d+}', Route::auth(['ChecadorController', 'systemsCapabilityGrantUser']));
$r->addRoute('POST', '/checador/permisos-capacidades/puestos/{positionId:\\d+}', Route::auth(['ChecadorController', 'updateSystemsPositionCapabilityGrant']));
$r->addRoute('POST', '/checador/permisos-capacidades/usuarios/{userId:\\d+}', Route::auth(['ChecadorController', 'updateSystemsUserCapabilityGrant']));
$r->addRoute('GET', '/administracion/{seccion:sidebar|multiestacion|selectores}', Route::auth(['ConfiguracionAdministracionController', 'apartado']));
$r->addRoute('GET', '/administracion/sidebar/{vista:home|operativo|usuarios}', Route::auth(['ConfiguracionAdministracionController', 'sidebarVista']));
$r->addRoute('GET', '/administracion/sidebar/usuarios/{usuario:[0-9]+}', Route::auth(['ConfiguracionAdministracionController', 'sidebarUsuario']));
$r->addRoute('GET', '/administracion/{seccion:sidebar|multiestacion|selectores}/datos', Route::auth(['ConfiguracionAdministracionController', 'datos']));
$r->addRoute('POST', '/administracion/{seccion:sidebar|multiestacion|selectores}/guardar', Route::auth(['ConfiguracionAdministracionController', 'guardar']));

//----- Modulos 
$r->addRoute('GET', '/modulos', Route::auth(['ConfiguracionController', 'modulosIndex']));
$r->addRoute('GET', '/datatable-modulos', Route::auth(['ConfiguracionController', 'datatableModulos']));
$r->addRoute('POST', '/create-modulos', Route::auth(['ConfiguracionController', 'createModulos']));
$r->addRoute('POST', '/update-modulos', Route::auth(['ConfiguracionController', 'updateModulos']));
$r->addRoute('POST', '/delete-modulos', Route::auth(['ConfiguracionController', 'deleteModulos']));

//----- Modulos puestos (Portal)
$r->addRoute('GET', '/modulos-puestos', Route::auth(['ConfiguracionController', 'modulosPuestosIndex']));
$r->addRoute('GET', '/modulos-puestos/{id:\d+}', Route::auth(['ConfiguracionController', 'modulosPuestosFormulario']));
$r->addRoute('GET', '/datatable-modulos-puestos/idPuesto/{id:\d+}', Route::auth(['ConfiguracionController', 'datatableModulosPuestos']));
$r->addRoute('POST', '/modulos-puestos/create', Route::auth(['ConfiguracionController', 'createModulosPuestos']));
$r->addRoute('POST', '/modulos-puestos/update/{id}', Route::auth(['ConfiguracionController', 'updateModulosPuestos']));
$r->addRoute('POST', '/modulos-puestos/delete', Route::auth(['ConfiguracionController', 'deleteModulosPuestos']));
$r->addRoute('GET', '/modulos-puestos/modulo/{id:\d+}', Route::auth(['ConfiguracionController', 'getModulosPuestos']));
$r->addRoute('GET', '/modulos-puestos/modulo/{id:\d+}/{idActual:\d+}', Route::auth(['ConfiguracionController', 'getModulosPuestos']));
$r->addRoute('GET', '/modulos-puestos/detalle/{id:\d+}', Route::auth(['ConfiguracionController', 'getModulosPuestosDetalle']));

//----- Modulos usuarios (Portal)
$r->addRoute('GET', '/modulos-usuarios', Route::auth(['ConfiguracionController', 'modulosUsuariosIndex']));
$r->addRoute('GET', '/modulos-usuarios/{id:\d+}', Route::auth(['ConfiguracionController', 'modulosUsuariosFormulario']));
$r->addRoute('GET', '/datatable-modulos-usuarios/idUsuario/{id:\d+}', Route::auth(['ConfiguracionController', 'datatableModulosUsuarios']));
$r->addRoute('POST', '/modulos-usuarios/create', Route::auth(['ConfiguracionController', 'createModulosUsuarios']));
$r->addRoute('POST', '/modulos-usuarios/update/{id}', Route::auth(['ConfiguracionController', 'updateModulosUsuarios']));
$r->addRoute('POST', '/modulos-usuarios/delete', Route::auth(['ConfiguracionController', 'deleteModulosUsuarios']));
$r->addRoute('GET', '/modulos-usuarios/modulo/{id:\d+}', Route::auth(['ConfiguracionController', 'getModulosUsuarios']));
$r->addRoute('GET', '/modulos-usuarios/modulo/{id:\d+}/{idActual:\d+}', Route::auth(['ConfiguracionController', 'getModulosUsuarios']));
$r->addRoute('GET', '/modulos-usuarios/detalle/{id:\d+}', Route::auth(['ConfiguracionController', 'getModulosUsuariosDetalle']));

//----- Modulos (Dpto. Operativo)
$r->addRoute('GET', '/modulos-operativo', Route::auth(['ConfiguracionController', 'modulosDptoOperativoIndex']));
$r->addRoute('GET', '/datatable-modulos-operativo', Route::auth(['ConfiguracionController', 'datatableModulosDptoOperativo']));
$r->addRoute('POST', '/create-modulos-operativo', Route::auth(['ConfiguracionController', 'createModulosDptoOperativo']));
$r->addRoute('POST', '/update-modulos-operativo', Route::auth(['ConfiguracionController', 'updateModulosDptoOperativo']));
$r->addRoute('POST', '/delete-modulos-operativo', Route::auth(['ConfiguracionController', 'deleteModulosDptoOperativo']));

//----- Submodulos (Dpto. Operativo)  
$r->addRoute('GET', '/modulos-operativo/{id:\d+}', Route::auth(['ConfiguracionController', 'submodulosDptoOperativoIndex']));
$r->addRoute('GET', '/datatable-submodulos-operativo/idModulo/{id:\d+}', Route::auth(['ConfiguracionController', 'datatableSubmodulosDptoOperativo']));
$r->addRoute('POST', '/create-submodulos-operativo', Route::auth(['ConfiguracionController', 'createSubmodulosDptoOperativo']));
$r->addRoute('POST', '/update-submodulos-operativo', Route::auth(['ConfiguracionController', 'updateSubmodulosDptoOperativo']));
$r->addRoute('POST', '/delete-submodulos-operativo', Route::auth(['ConfiguracionController', 'deleteSubmodulosDptoOperativo']));

//----- Modulos puestos (Dpto. Operativo)
$r->addRoute('GET', '/modulos-operativo-puestos', Route::auth(['ConfiguracionController', 'modulosPuestosDptoOperativoIndex']));
$r->addRoute('GET', '/modulos-operativo-puestos/{id:\d+}', Route::auth(['ConfiguracionController', 'modulosPuestosDptoOperativoFormulario']));
$r->addRoute('GET', '/datatable-modulos-operativo-puestos/idPuesto/{id:\d+}', Route::auth(['ConfiguracionController', 'datatableModulosPuestosDptoOperativo']));
$r->addRoute('GET', '/modulos-operativo-puestos/modulo/{id:\d+}', Route::auth(['ConfiguracionController', 'getModulosDptoOperativoPuestos']));
$r->addRoute('GET', '/modulos-operativo-puestos/modulo/{id:\d+}/{idActual:\d+}', Route::auth(['ConfiguracionController', 'getModulosDptoOperativoPuestos']));
$r->addRoute('GET', '/submodulos-operativo-puestos/modulo/{idModulo:\d+}/puesto/{idPuesto:\d+}', Route::auth(['ConfiguracionController', 'getSubmodulosDptoOperativoPuestos']));
$r->addRoute('GET', '/modulos-operativo-puestos/detalle/{id:\d+}', Route::auth(['ConfiguracionController', 'getModulosDptoOperativoPuestosDetalle']));
$r->addRoute('POST', '/modulos-operativo-puestos/create', Route::auth(['ConfiguracionController', 'createModulosDptoOperativoPuestos']));
$r->addRoute('POST', '/modulos-operativo-puestos/update/{id}', Route::auth(['ConfiguracionController', 'updateModulosDptoOperativoPuestos']));
$r->addRoute('POST', '/modulos-operativo-puestos/delete', Route::auth(['ConfiguracionController', 'deleteModulosDptoOperativoPuestos']));

//----- Modulos usuario (Dpto. Operativo)
$r->addRoute('GET', '/modulos-operativo-usuarios', Route::auth(['ConfiguracionController', 'modulosUsuariosDptoOperativoIndex']));
$r->addRoute('GET', '/modulos-operativo-usuarios/{id:\d+}', Route::auth(['ConfiguracionController', 'modulosUsuariosDptoOperativoFormulario']));
$r->addRoute('GET', '/datatable-modulos-operativo-usuarios/idUsuario/{id:\d+}', Route::auth(['ConfiguracionController', 'datatableModulosUsuariosDptoOperativo']));
$r->addRoute('GET', '/modulos-operativo-usuarios/modulo/{id:\d+}', Route::auth(['ConfiguracionController', 'getModulosDptoOperativoUsuarios']));
$r->addRoute('GET', '/modulos-operativo-usuarios/modulo/{id:\d+}/{idActual:\d+}', Route::auth(['ConfiguracionController', 'getModulosDptoOperativoUsuarios']));
$r->addRoute('GET', '/submodulos-operativo-usuarios/modulo/{idModulo:\d+}/usuario/{idUsuario:\d+}', Route::auth(['ConfiguracionController', 'getSubmodulosDptoOperativoUsuarios']));
$r->addRoute('GET', '/modulos-operativo-usuarios/detalle/{id:\d+}', Route::auth(['ConfiguracionController', 'getModulosDptoOperativoUsuariosDetalle']));
$r->addRoute('POST', '/modulos-operativo-usuarios/create', Route::auth(['ConfiguracionController', 'createModulosDptoOperativoUsuarios']));
$r->addRoute('POST', '/modulos-operativo-usuarios/update/{id}', Route::auth(['ConfiguracionController', 'updateModulosDptoOperativoUsuarios']));
$r->addRoute('POST', '/modulos-operativo-usuarios/delete', Route::auth(['ConfiguracionController', 'deleteModulosDptoOperativUsuarios']));
});

// ---------------- DEPARTAMENTO OPERATIVO ----------------
$r->addGroup('/departamento-operativo', function (RouteCollector $r) {

$r->addRoute('GET', '', Route::auth(['DptoOperativoController', 'index']));
$r->addRoute('GET', '/solicitudes-firma/data', Route::auth(['SolicitudesFirmaDoController', 'data']));

//----- Procedimientos
$r->addRoute('GET', '/procedimientos', Route::auth(['ProcedimientosDoController', 'index']));
$r->addRoute('GET', '/procedimientos/{modulo:[a-z]+}', Route::auth(['ProcedimientosDoController', 'modulo']));
$r->addRoute('GET', '/procedimientos/{modulo:[a-z]+}/data', Route::auth(['ProcedimientosDoController', 'data']));
$r->addRoute('POST', '/procedimientos/{modulo:[a-z]+}/create', Route::auth(['ProcedimientosDoController', 'create']));
$r->addRoute('POST', '/procedimientos/delete', Route::auth(['ProcedimientosDoController', 'delete']));

//----- 1. Corporativo
$r->addRoute('GET', '/corporativo', Route::auth(['DptoOperativoController', 'corporativoIndex']));

//----- Reporte Estadístico de la CRE
$r->addRoute('GET', '/reporte-estadistico-cre', Route::auth(['ReporteEstadisticoCreController', 'redirect']));
$r->addRoute('GET', '/reporte-estadistico-cre/{idYear:\d+}/{idMes:\d+}', Route::auth(['ReporteEstadisticoCreController', 'index']));
$r->addRoute('GET', '/reporte-estadistico-cre/data', Route::auth(['ReporteEstadisticoCreController', 'data']));
$r->addRoute('GET', '/reporte-estadistico-cre/anual', Route::auth(['ReporteEstadisticoCreController', 'anual']));
$r->addRoute('GET', '/reporte-estadistico-cre/mensajes', Route::auth(['ReporteEstadisticoCreController', 'mensajes']));
$r->addRoute('POST', '/reporte-estadistico-cre/mensajes/create', Route::auth(['ReporteEstadisticoCreController', 'crearMensaje']));
$r->addRoute('GET', '/reporte-estadistico-cre/facturas', Route::auth(['ReporteEstadisticoCreController', 'descargarFacturas']));

//----- Corte Diario
$r->addRoute('GET', '/corporativo/corte-diario', Route::auth(['CorporativoController', 'corteDiarioRedirect']));
$r->addRoute('GET', '/corporativo/corte-diario/{idYear:\d+}/{idMes:\d+}', Route::auth(['CorporativoController', 'corteDiarioIndex']));
$r->addRoute('GET', '/corporativo/corte-diario-datatable/{idYear:\d+}/{idMes:\d+}', Route::auth(['CorporativoController', 'corteDiarioDatatable']));
$r->addRoute('PUT', '/corporativo/corte-diario/editar', Route::auth(['CorporativoController', 'corteDiarioEditar']));
$r->addRoute('GET', '/corporativo/corte-diario/resumen', Route::auth(['CorporativoController', 'corteDiarioGetResumen']));
$r->addRoute('GET', '/corporativo/corte-diario/detalle', Route::auth(['CorporativoController', 'corteDiarioGetDetalle']));
$r->addRoute('GET', '/corporativo/corte-diario/historial', Route::auth(['CorporativoController', 'corteDiarioGetHistorial']));
$r->addRoute('POST', '/corporativo/corte-diario/activar', Route::auth(['CorporativoController', 'corteDiarioActivar']));

//----- Corte Diario EvaluaciÃ³n (KPI's)
$r->addRoute('GET', '/corte-diario-evaluacion/{idYear:\d+}/{idMes:\d+}', Route::auth(['CorteDiarioEvaluacionController', 'index']));
$r->addRoute('GET', '/corte-diario-evaluacion/data/{idYear:\d+}/{idMes:\d+}', Route::auth(['CorteDiarioEvaluacionController', 'getData']));

//----- Concentrado de Ventas
$r->addRoute('GET', '/concentrado-ventas/{idYear:\d+}/{idMes:\d+}', Route::auth(['ConcentradoVentasController', 'index']));
$r->addRoute('GET', '/concentrado-ventas/data/{idYear:\d+}/{idMes:\d+}', Route::auth(['ConcentradoVentasController', 'getData']));

//----- Ventas (dentro del grupo /departamento-operativo)
$r->addRoute('GET', '/ventas/{idYear:\d+}/{idMes:\d+}/{idDia:\d+}', Route::auth(['VentasController', 'index']));
$r->addRoute('GET', '/ventas/data/{idDia:\d+}', Route::auth(['VentasController', 'getData']));
$r->addRoute('POST', '/ventas/{idDia:\d+}/nueva-venta', Route::auth(['VentasController', 'newVenta']));
$r->addRoute('POST', '/ventas/eliminar-producto', Route::auth(['VentasController', 'deleteVenta']));
$r->addRoute('PUT', '/ventas/editar-venta', Route::auth(['VentasController', 'editVenta']));
$r->addRoute('PUT', '/ventas/editar-venta-otros', Route::auth(['VentasController', 'editVentaOtros']));
$r->addRoute('PUT', '/ventas/editar-prosegur', Route::auth(['VentasController', 'editProsegur']));
$r->addRoute('PUT', '/ventas/editar-tarjeta', Route::auth(['VentasController', 'editTarjeta']));
$r->addRoute('PUT', '/ventas/editar-controlgas', Route::auth(['VentasController', 'editControlgas']));
$r->addRoute('PUT', '/ventas/editar-pago-cliente', Route::auth(['VentasController', 'editPagoCliente']));
$r->addRoute('PUT', '/ventas/editar-aceite', Route::auth(['VentasController', 'editAceite']));
$r->addRoute('PUT', '/ventas/editar-observaciones', Route::auth(['VentasController', 'editObservaciones']));
$r->addRoute('POST', '/ventas/{idDia:\d+}/subir-documento', Route::auth(['VentasController', 'uploadDocumento']));
$r->addRoute('POST', '/ventas/eliminar-documento', Route::auth(['VentasController', 'deleteDocumento']));
$r->addRoute('POST', '/ventas/firmar', Route::auth(['VentasController', 'firmar']));
$r->addRoute('POST', '/ventas/crear-token', Route::auth(['VentasController', 'crearToken']));
$r->addRoute('POST', '/ventas/firmar-token', Route::auth(['VentasController', 'firmarConToken']));
$r->addRoute('GET', '/ventas/{idYear:\d+}/{idMes:\d+}/{idDia:\d+}/pdf', Route::auth(['VentasController', 'downloadPdf']));

//----- TPV / Cierre Lote
$r->addRoute('GET', '/cierre-lote/{idYear:\d+}/{idMes:\d+}/{idDia:\d+}', Route::auth(['TpvController', 'index']));
$r->addRoute('GET', '/cierre-lote/data/{idDia:\d+}', Route::auth(['TpvController', 'getData']));
$r->addRoute('POST', '/cierre-lote/crear', Route::auth(['TpvController', 'crear']));
$r->addRoute('POST', '/cierre-lote/editar', Route::auth(['TpvController', 'editar']));
$r->addRoute('POST', '/cierre-lote/pendiente', Route::auth(['TpvController', 'pendiente']));
$r->addRoute('GET', '/cierre-lote/totales/{idDia:\d+}', Route::auth(['TpvController', 'getTotales']));
$r->addRoute('GET', '/cierre-lote/excel/{idYear:\d+}/{idMes:\d+}/{idEstacion:\d+}', Route::auth(['TpvController', 'descargarExcel']));

//----- Impuestos
$r->addRoute('GET', '/impuestos/{idYear:\d+}/{idMes:\d+}/{idDia:\d+}', Route::auth(['ImpuestoController', 'index']));
$r->addRoute('GET', '/impuestos/data/{idDia:\d+}', Route::auth(['ImpuestoController', 'getData']));

//----- Resumen Impuestos
$r->addRoute('GET', '/resumen-impuestos/{idYear:\d+}/{idMes:\d+}', Route::auth(['ResumenImpuestosController', 'index']));
$r->addRoute('GET', '/resumen-impuestos/dias/{idYear:\d+}/{idMes:\d+}', Route::auth(['ResumenImpuestosController', 'getDias']));
$r->addRoute('GET', '/resumen-impuestos/detalle-dia/{idDia:\d+}', Route::auth(['ResumenImpuestosController', 'getDetalleDia']));
$r->addRoute('GET', '/resumen-impuestos/totales/{idYear:\d+}/{idMes:\d+}', Route::auth(['ResumenImpuestosController', 'getTotales']));

//----- Monedero
$r->addRoute('GET', '/monedero/{idYear:\d+}/{idMes:\d+}/{idDia:\d+}', Route::auth(['MonederoController', 'index']));
$r->addRoute('GET', '/monedero/data/{idDia:\d+}', Route::auth(['MonederoController', 'getData']));

//----- Clientes
$r->addRoute('GET', '/clientes/{idYear:\d+}/{idMes:\d+}/{idDia:\d+}', Route::auth(['ClienteController', 'index']));
$r->addRoute('GET', '/clientes/data/{idDia:\d+}', Route::auth(['ClienteController', 'getData']));
$r->addRoute('GET', '/clientes/lista', Route::auth(['ClienteController', 'getClientes']));
$r->addRoute('POST', '/clientes/agregar/pago', Route::auth(['ClienteController', 'agregarPago']));
$r->addRoute('POST', '/clientes/agregar/consumo', Route::auth(['ClienteController', 'agregarConsumo']));
$r->addRoute('POST', '/clientes/eliminar', Route::auth(['ClienteController', 'eliminar']));

//----- Clientes Lista
$r->addRoute('GET', '/clientes-lista', Route::auth(['ClientesListaController', 'index']));
$r->addRoute('GET', '/clientes-lista/data', Route::auth(['ClientesListaController', 'getLista']));
$r->addRoute('POST', '/clientes-lista/guardar-contexto', Route::auth(['ClientesListaController', 'guardarContexto']));
$r->addRoute('POST', '/clientes-lista/crear', Route::auth(['ClientesListaController', 'crear']));
$r->addRoute('POST', '/clientes-lista/editar', Route::auth(['ClientesListaController', 'editar']));
$r->addRoute('POST', '/clientes-lista/toggle', Route::auth(['ClientesListaController', 'toggle']));

//----- Clientes Mes (Resumen Mensual)
$r->addRoute('GET', '/clientes-mes/{idYear:\d+}/{idMes:\d+}', Route::auth(['ClienteMesController', 'index']));
$r->addRoute('GET', '/clientes-mes/data/{idYear:\d+}/{idMes:\d+}', Route::auth(['ClienteMesController', 'getData']));
$r->addRoute('POST', '/clientes-mes/actualizar', Route::auth(['ClienteMesController', 'actualizar']));
$r->addRoute('POST', '/clientes-mes/finalizar', Route::auth(['ClienteMesController', 'finalizar']));
$r->addRoute('POST', '/clientes-mes/editar-saldo-inicial', Route::auth(['ClienteMesController', 'editarSaldoInicial']));
$r->addRoute('GET', '/clientes-mes/excel/{idYear:\d+}/{idMes:\d+}/{idEstacion:\d+}', Route::auth(['ClienteMesController', 'descargarExcel']));

//----- Resumen Monedero
$r->addRoute('GET', '/resumen-monedero/{idYear:\d+}/{idMes:\d+}', Route::auth(['ResumenMonederoController', 'index']));
$r->addRoute('GET', '/resumen-monedero/periodo/{idYear:\d+}/{idMes:\d+}', Route::auth(['ResumenMonederoController', 'resumenPeriodo']));
$r->addRoute('GET', '/resumen-monedero/periodo-data/{idYear:\d+}/{idMes:\d+}', Route::auth(['ResumenMonederoController', 'resumenPeriodoData']));
$r->addRoute('GET', '/resumen-monedero/data', Route::auth(['ResumenMonederoController', 'getData']));
$r->addRoute('GET', '/resumen-monedero/documentos', Route::auth(['ResumenMonederoController', 'getDocumentos']));
$r->addRoute('GET', '/resumen-monedero/edi', Route::auth(['ResumenMonederoController', 'getEdi']));
$r->addRoute('GET', '/resumen-monedero/lista-documentos', Route::auth(['ResumenMonederoController', 'getListaDocumentos']));
$r->addRoute('POST', '/resumen-monedero/crear-documento', Route::auth(['ResumenMonederoController', 'createDocumento']));
$r->addRoute('POST', '/resumen-monedero/editar-documento', Route::auth(['ResumenMonederoController', 'updateDocumento']));
$r->addRoute('POST', '/resumen-monedero/eliminar-documento', Route::auth(['ResumenMonederoController', 'deleteDocumento']));
$r->addRoute('POST', '/resumen-monedero/crear-edi', Route::auth(['ResumenMonederoController', 'createEdi']));
$r->addRoute('POST', '/resumen-monedero/eliminar-edi', Route::auth(['ResumenMonederoController', 'deleteEdi']));
$r->addRoute('POST', '/resumen-monedero/crear-lista-documento', Route::auth(['ResumenMonederoController', 'createListaDocumento']));
$r->addRoute('POST', '/resumen-monedero/eliminar-lista-documento', Route::auth(['ResumenMonederoController', 'deleteListaDocumento']));
$r->addRoute('GET', '/resumen-monedero/excel/{idYear:\d+}/{idMes:\d+}/{idEstacion:\d+}', Route::auth(['ResumenMonederoController', 'descargarExcel']));
$r->addRoute('GET', '/resumen-monedero/kpi-evaluacion/{idYear:\d+}', Route::auth(['ResumenMonederoController', 'kpiEvaluacion']));
$r->addRoute('GET', '/resumen-monedero/kpi-evaluacion/data/{idYear:\d+}', Route::auth(['ResumenMonederoController', 'kpiEvaluacionData']));

//----- Ingresos vs FacturaciÃ³n
$r->addRoute('GET', '/corporativo/ingresos-facturacion', Route::auth(['IngresosFacturacionController', 'redirect']));
$r->addRoute('GET', '/corporativo/ingresos-facturacion/{idYear:\d+}', Route::auth(['IngresosFacturacionController', 'index']));
$r->addRoute('GET', '/ingresos-facturacion/data', Route::auth(['IngresosFacturacionController', 'getData']));
$r->addRoute('POST', '/ingresos-facturacion/update-cell', Route::auth(['IngresosFacturacionController', 'updateCell']));
$r->addRoute('GET', '/ingresos-facturacion/totales', Route::auth(['IngresosFacturacionController', 'getTotales']));
$r->addRoute('POST', '/ingresos-facturacion/upload-file', Route::auth(['IngresosFacturacionController', 'uploadFile']));
$r->addRoute('GET', '/ingresos-facturacion/list-files', Route::auth(['IngresosFacturacionController', 'listFiles']));
$r->addRoute('POST', '/ingresos-facturacion/delete-file', Route::auth(['IngresosFacturacionController', 'deleteFile']));

//----- Despacho vs Ventas
$r->addRoute('GET', '/corporativo/despacho-ventas', Route::auth(['DespachoVentasController', 'redirect']));
$r->addRoute('GET', '/corporativo/despacho-ventas/{idYear:\d+}/{idMes:\d+}', Route::auth(['DespachoVentasController', 'index']));
$r->addRoute('GET', '/despacho-ventas/data', Route::auth(['DespachoVentasController', 'getData']));
$r->addRoute('POST', '/despacho-ventas/update-cell', Route::auth(['DespachoVentasController', 'updateCell']));

//----- Contratos
$r->addRoute('GET', '/corporativo/contratos', Route::auth(['ContratosController', 'index']));
$r->addRoute('GET', '/almacen/contratos', Route::auth(['ContratosController', 'index']));
$r->addRoute('GET', '/contratos/data', Route::auth(['ContratosController', 'getData']));
$r->addRoute('GET', '/contratos/detalle', Route::auth(['ContratosController', 'getDetalle']));
$r->addRoute('POST', '/contratos/guardar', Route::auth(['ContratosController', 'guardar']));
$r->addRoute('POST', '/contratos/editar', Route::auth(['ContratosController', 'editar']));
$r->addRoute('POST', '/contratos/eliminar', Route::auth(['ContratosController', 'eliminar']));

//----- Comparativo XML
$r->addRoute('GET', '/corporativo/comparativo-xml', Route::auth(['ComparativoXmlController', 'redirect']));
$r->addRoute('GET', '/corporativo/comparativo-xml/{idYear:\d+}', Route::auth(['ComparativoXmlController', 'index']));
$r->addRoute('GET', '/comparativo-xml/data', Route::auth(['ComparativoXmlController', 'getData']));
$r->addRoute('POST', '/comparativo-xml/update-cell', Route::auth(['ComparativoXmlController', 'updateCell']));
$r->addRoute('POST', '/comparativo-xml/update-sat-cell', Route::auth(['ComparativoXmlController', 'updateSatCell']));
$r->addRoute('GET', '/comparativo-xml/sat-data', Route::auth(['ComparativoXmlController', 'getSatData']));
$r->addRoute('POST', '/comparativo-xml/add-comment', Route::auth(['ComparativoXmlController', 'addComment']));
$r->addRoute('GET', '/comparativo-xml/comments', Route::auth(['ComparativoXmlController', 'getComments']));
$r->addRoute('GET', '/comparativo-xml/documents', Route::auth(['ComparativoXmlController', 'getDocuments']));
$r->addRoute('POST', '/comparativo-xml/add-document', Route::auth(['ComparativoXmlController', 'addDocument']));
$r->addRoute('POST', '/comparativo-xml/delete-document', Route::auth(['ComparativoXmlController', 'deleteDocument']));
$r->addRoute('POST', '/comparativo-xml/save-observations', Route::auth(['ComparativoXmlController', 'saveObservations']));
$r->addRoute('GET', '/comparativo-xml/logs', Route::auth(['ComparativoXmlController', 'getLogs']));
$r->addRoute('GET', '/comparativo-xml/excel/{idEstacion:\d+}/{idYear:\d+}', Route::auth(['ComparativoXmlController', 'descargarExcel']));

//----- Comparativo XML Seguimiento
$r->addRoute('GET', '/corporativo/comparativo-xml/seguimiento/{idYear:\d+}/{idEstacion:\d+}', Route::auth(['ComparativoXmlController', 'seguimiento']));
$r->addRoute('GET', '/corporativo/comparativo-xml/seguimiento/{idYear:\d+}', Route::auth(['ComparativoXmlController', 'seguimiento']));

//----- Aclaracion Voucher
$r->addRoute('GET', '/corporativo/aclaracion-voucher', Route::auth(['AclaracionVoucherController', 'index']));
$r->addRoute('GET', '/corporativo/aclaracion-voucher/{idYear:\d+}', Route::auth(['AclaracionVoucherController', 'index']));
$r->addRoute('GET', '/corporativo/aclaracion-voucher/{idYear:\d+}/{idMes:\d+}', Route::auth(['AclaracionVoucherController', 'index']));
$r->addRoute('GET', '/corporativo/aclaracion-voucher/get-data', Route::auth(['AclaracionVoucherController', 'getData']));
$r->addRoute('POST', '/corporativo/aclaracion-voucher/add', Route::auth(['AclaracionVoucherController', 'add']));
$r->addRoute('POST', '/corporativo/aclaracion-voucher/edit', Route::auth(['AclaracionVoucherController', 'edit']));
$r->addRoute('POST', '/corporativo/aclaracion-voucher/delete', Route::auth(['AclaracionVoucherController', 'delete']));
$r->addRoute('POST', '/corporativo/aclaracion-voucher/finalizar', Route::auth(['AclaracionVoucherController', 'finalizar']));
$r->addRoute('GET', '/corporativo/aclaracion-voucher/get-comentarios', Route::auth(['AclaracionVoucherController', 'getComentarios']));
$r->addRoute('POST', '/corporativo/aclaracion-voucher/add-comentario', Route::auth(['AclaracionVoucherController', 'addComentario']));
$r->addRoute('GET', '/corporativo/aclaracion-voucher/get-anexos', Route::auth(['AclaracionVoucherController', 'getAnexos']));
$r->addRoute('POST', '/corporativo/aclaracion-voucher/add-anexo', Route::auth(['AclaracionVoucherController', 'addAnexo']));
$r->addRoute('POST', '/corporativo/aclaracion-voucher/delete-anexo', Route::auth(['AclaracionVoucherController', 'deleteAnexo']));

//----- Solicitud de Vales
$r->addRoute('GET', '/corporativo/solicitud-vales', Route::auth(['SolicitudValeController', 'redirect']));
$r->addRoute('GET', '/corporativo/solicitud-vales/{idYear:\d+}', Route::auth(['SolicitudValeController', 'index']));
$r->addRoute('GET', '/corporativo/solicitud-vales/{idYear:\d+}/{idMes:\d+}', Route::auth(['SolicitudValeController', 'index']));
$r->addRoute('GET', '/corporativo/solicitud-vales/get-data', Route::auth(['SolicitudValeController', 'getData']));
$r->addRoute('POST', '/corporativo/solicitud-vales/add', Route::auth(['SolicitudValeController', 'add']));
$r->addRoute('POST', '/corporativo/solicitud-vales/edit', Route::auth(['SolicitudValeController', 'edit']));
$r->addRoute('POST', '/corporativo/solicitud-vales/delete', Route::auth(['SolicitudValeController', 'delete']));
$r->addRoute('GET', '/corporativo/solicitud-vales/get-comentarios', Route::auth(['SolicitudValeController', 'getComentarios']));
$r->addRoute('POST', '/corporativo/solicitud-vales/add-comentario', Route::auth(['SolicitudValeController', 'addComentario']));
$r->addRoute('GET', '/corporativo/solicitud-vales/get-documentos', Route::auth(['SolicitudValeController', 'getDocumentos']));
$r->addRoute('POST', '/corporativo/solicitud-vales/add-documento', Route::auth(['SolicitudValeController', 'addDocumento']));
$r->addRoute('POST', '/corporativo/solicitud-vales/delete-documento', Route::auth(['SolicitudValeController', 'deleteDocumento']));
$r->addRoute('GET', '/corporativo/solicitud-vales-nuevo/{idYear:\d+}/{idMes:\d+}', Route::auth(['SolicitudValeController', 'crear']));
$r->addRoute('GET', '/corporativo/solicitud-vales-nuevo/{idYear:\d+}/{idMes:\d+}/{idEstacion:\d+}', Route::auth(['SolicitudValeController', 'crear']));
$r->addRoute('GET', '/corporativo/solicitud-vales-nuevo/{idYear:\d+}/{idMes:\d+}/{idEstacion:\d+}/{idDepto:\d+}', Route::auth(['SolicitudValeController', 'crear']));
$r->addRoute('GET', '/corporativo/solicitud-vales-editar/{id:\d+}', Route::auth(['SolicitudValeController', 'editar']));
$r->addRoute('GET', '/corporativo/solicitud-vales-editar/{idYear:\d+}/{idMes:\d+}/{idEstacion:\d+}/{id:\d+}', Route::auth(['SolicitudValeController', 'editar']));
$r->addRoute('GET', '/corporativo/solicitud-vales-pdf/{id:\d+}', Route::auth(['SolicitudValeController', 'pdf']));

//----- Factura Monedero
$r->addRoute('GET', '/corporativo/factura-monedero', Route::auth(['FacturaMonederoController', 'redirect']));
$r->addRoute('GET', '/corporativo/factura-monedero/{idYear:\d+}', Route::auth(['FacturaMonederoController', 'index']));
$r->addRoute('GET', '/corporativo/factura-monedero/{idYear:\d+}/{idMes:\d+}', Route::auth(['FacturaMonederoController', 'index']));
$r->addRoute('GET', '/corporativo/factura-monedero/get-data', Route::auth(['FacturaMonederoController', 'getData']));
$r->addRoute('GET', '/corporativo/factura-monedero/get-detalle/{id:\d+}', Route::auth(['FacturaMonederoController', 'getDetalle']));
$r->addRoute('POST', '/corporativo/factura-monedero/add', Route::auth(['FacturaMonederoController', 'add']));
$r->addRoute('POST', '/corporativo/factura-monedero/edit', Route::auth(['FacturaMonederoController', 'edit']));
$r->addRoute('POST', '/corporativo/factura-monedero/delete', Route::auth(['FacturaMonederoController', 'delete']));
$r->addRoute('GET', '/corporativo/factura-monedero/get-pendientes', Route::auth(['FacturaMonederoController', 'getPendientesData']));
$r->addRoute('GET', '/corporativo/factura-monedero/get-comentarios', Route::auth(['FacturaMonederoController', 'getComentarios']));
$r->addRoute('POST', '/corporativo/factura-monedero/add-comentario', Route::auth(['FacturaMonederoController', 'addComentario']));
$r->addRoute('GET', '/corporativo/factura-monedero-excel/{idYear:\d+}/{idMes:\d+}/{idEstacion:\d+}', Route::auth(['FacturaMonederoController', 'descargarExcel']));
$r->addRoute('GET', '/corporativo/factura-monedero-pdf/{idYear:\d+}/{idMes:\d+}/{idEstacion:\d+}', Route::auth(['FacturaMonederoController', 'downloadPdf']));

//----- Seguros
$r->addRoute('GET', '/corporativo/seguros', Route::auth(['SegurosController', 'index']));
$r->addRoute('GET', '/seguros/data', Route::auth(['SegurosController', 'getData']));
$r->addRoute('GET', '/seguros/detalle-incidencia', Route::auth(['SegurosController', 'getDetalleIncidencia']));
$r->addRoute('POST', '/seguros/guardar-incidencia', Route::auth(['SegurosController', 'guardarIncidencia']));
$r->addRoute('POST', '/seguros/editar-incidencia', Route::auth(['SegurosController', 'editarIncidencia']));
$r->addRoute('POST', '/seguros/eliminar-incidencia', Route::auth(['SegurosController', 'eliminarIncidencia']));
$r->addRoute('GET', '/seguros/polizas', Route::auth(['SegurosController', 'getPolizas']));
$r->addRoute('GET', '/seguros/detalle-poliza', Route::auth(['SegurosController', 'getDetallePoliza']));
$r->addRoute('POST', '/seguros/guardar-poliza', Route::auth(['SegurosController', 'guardarPoliza']));
$r->addRoute('POST', '/seguros/editar-poliza', Route::auth(['SegurosController', 'editarPoliza']));
$r->addRoute('POST', '/seguros/eliminar-poliza', Route::auth(['SegurosController', 'eliminarPoliza']));
$r->addRoute('GET', '/seguros/vencimiento', Route::auth(['SegurosController', 'getVencimiento']));

//----- Estimulo Fiscal
$r->addRoute('GET', '/corporativo/estimulo-fiscal', Route::auth(['EstimuloFiscalController', 'index']));
$r->addRoute('GET', '/estimulo-fiscal/data', Route::auth(['EstimuloFiscalController', 'getData']));
$r->addRoute('GET', '/estimulo-fiscal/detalle', Route::auth(['EstimuloFiscalController', 'getDetalle']));
$r->addRoute('POST', '/estimulo-fiscal/guardar', Route::auth(['EstimuloFiscalController', 'guardar']));
$r->addRoute('POST', '/estimulo-fiscal/editar', Route::auth(['EstimuloFiscalController', 'editar']));
$r->addRoute('POST', '/estimulo-fiscal/eliminar', Route::auth(['EstimuloFiscalController', 'eliminar']));

//----- Control VolumÃ©trico
$r->addRoute('GET', '/control-volumetrico/{idYear:\d+}/{idMes:\d+}', Route::auth(['ControlVolumetricoController', 'index']));
$r->addRoute('GET', '/control-volumetrico/data', Route::auth(['ControlVolumetricoController', 'getData']));
$r->addRoute('POST', '/control-volumetrico/editar-resumen', Route::auth(['ControlVolumetricoController', 'editarResumen']));
$r->addRoute('POST', '/control-volumetrico/editar-comentario-resumen', Route::auth(['ControlVolumetricoController', 'editarComentarioResumen']));
$r->addRoute('POST', '/control-volumetrico/editar-aceite', Route::auth(['ControlVolumetricoController', 'editarAceite']));
$r->addRoute('POST', '/control-volumetrico/editar-prefijo', Route::auth(['ControlVolumetricoController', 'editarPrefijo']));
$r->addRoute('POST', '/control-volumetrico/agregar-comentario', Route::auth(['ControlVolumetricoController', 'agregarComentario']));
$r->addRoute('POST', '/control-volumetrico/subir-documento', Route::auth(['ControlVolumetricoController', 'uploadDocumento']));
$r->addRoute('POST', '/control-volumetrico/eliminar-documento', Route::auth(['ControlVolumetricoController', 'eliminarDocumento']));
$r->addRoute('GET', '/control-volumetrico/documentos-list', Route::auth(['ControlVolumetricoController', 'getDocumentosList']));
$r->addRoute('GET', '/control-volumetrico/comentarios-list', Route::auth(['ControlVolumetricoController', 'getComentariosList']));

//----- Embarques
$r->addRoute('GET', '/embarques/{idYear:\d+}/{idMes:\d+}', Route::auth(['EmbarquesController', 'index']));
$r->addRoute('GET', '/embarques/data/{idYear:\d+}/{idMes:\d+}', Route::auth(['EmbarquesController', 'getDatos']));
$r->addRoute('POST', '/embarques/store', Route::auth(['EmbarquesController', 'store']));
$r->addRoute('POST', '/embarques/update', Route::auth(['EmbarquesController', 'update']));
$r->addRoute('POST', '/embarques/delete', Route::auth(['EmbarquesController', 'destroy']));
$r->addRoute('GET', '/embarques/comentarios', Route::auth(['EmbarquesController', 'getComentarios']));
$r->addRoute('POST', '/embarques/store-comentario', Route::auth(['EmbarquesController', 'storeComentario']));
$r->addRoute('GET', '/embarques/catalogos', Route::auth(['EmbarquesController', 'getCatalogos']));


//----- Solicitud de Cheque
$r->addRoute('GET', '/solicitud-cheques', Route::auth(['SolicitudChequeController', 'redirectToPeriod']));
$r->addRoute('GET', '/solicitud-cheque', Route::auth(['SolicitudChequeController', 'redirectToPeriod']));
$r->addRoute('GET', '/solicitud-cheque/{idYear:\d+}/{idMes:\d+}', Route::auth(['SolicitudChequeController', 'index']));
$r->addRoute('GET', '/solicitud-cheque-crear/{idYear:\d+}/{idMes:\d+}', Route::auth(['SolicitudChequeController', 'crear']));
$r->addRoute('GET', '/solicitud-cheque-crear/{idYear:\d+}/{idMes:\d+}/{idEstacion:\d+}', Route::auth(['SolicitudChequeController', 'crear']));
$r->addRoute('GET', '/solicitud-cheque-crear/{idYear:\d+}/{idMes:\d+}/{idEstacion:\d+}/{idDepto:\d+}', Route::auth(['SolicitudChequeController', 'crear']));
$r->addRoute('GET', '/solicitud-cheque-editar/{id}', Route::auth(['SolicitudChequeController', 'editar']));
$r->addRoute('GET', '/solicitud-cheque-firmar/{id}', Route::auth(['SolicitudChequeController', 'firmarPage']));
$r->addRoute('GET', '/solicitud-cheque/factura-status/{idYear:\d+}/{idMes:\d+}/{idEstacion:\d+}/{idDepto:\d+}', Route::auth(['SolicitudChequeController', 'getFacturaStatusEndpoint']));
$r->addRoute('GET', '/solicitud-cheque/pending-counts/{idYear:\d+}/{idMes:\d+}', Route::auth(['SolicitudChequeController', 'getPendingCountsEndpoint']));
$r->addRoute('GET', '/solicitud-cheque/data/{idYear:\d+}/{idMes:\d+}', Route::auth(['SolicitudChequeController', 'getData']));
$r->addRoute('POST', '/solicitud-cheque/data/{idYear:\d+}/{idMes:\d+}', Route::auth(['SolicitudChequeController', 'getData']));
$r->addRoute('POST', '/solicitud-cheque/store', Route::auth(['SolicitudChequeController', 'store']));
$r->addRoute('POST', '/solicitud-cheque/update', Route::auth(['SolicitudChequeController', 'update']));
$r->addRoute('POST', '/solicitud-cheque/delete', Route::auth(['SolicitudChequeController', 'destroy']));
$r->addRoute('GET', '/solicitud-cheque/detalle', Route::auth(['SolicitudChequeController', 'getDetalle']));
$r->addRoute('GET', '/solicitud-cheque/documentos', Route::auth(['SolicitudChequeController', 'getDocumentos']));
$r->addRoute('POST', '/solicitud-cheque/store-documento', Route::auth(['SolicitudChequeController', 'storeDocumento']));
$r->addRoute('POST', '/solicitud-cheque/delete-documento', Route::auth(['SolicitudChequeController', 'deleteDocumento']));
$r->addRoute('GET', '/solicitud-cheque/comentarios', Route::auth(['SolicitudChequeController', 'getComentarios']));
$r->addRoute('POST', '/solicitud-cheque/store-comentario', Route::auth(['SolicitudChequeController', 'storeComentario']));
$r->addRoute('POST', '/solicitud-cheque/crear-token', Route::auth(['SolicitudChequeController', 'crearToken']));
$r->addRoute('POST', '/solicitud-cheque/firmar', Route::auth(['SolicitudChequeController', 'firmar']));
$r->addRoute('GET', '/solicitud-cheque/firmas', Route::auth(['SolicitudChequeController', 'getFirmas']));
$r->addRoute('GET', '/solicitud-cheque/telcel', Route::auth(['SolicitudChequeController', 'getTelcel']));
$r->addRoute('POST', '/solicitud-cheque/store-telcel', Route::auth(['SolicitudChequeController', 'storeTelcel']));
$r->addRoute('POST', '/solicitud-cheque/delete-telcel', Route::auth(['SolicitudChequeController', 'deleteTelcel']));
$r->addRoute('POST', '/solicitud-cheque/update-pago-telcel', Route::auth(['SolicitudChequeController', 'updatePagoTelcel']));
$r->addRoute('GET', '/solicitud-cheque/telcel-global', Route::auth(['SolicitudChequeController', 'getTelcelGlobal']));
$r->addRoute('POST', '/solicitud-cheque/store-telcel-global', Route::auth(['SolicitudChequeController', 'storeTelcelGlobal']));
$r->addRoute('POST', '/solicitud-cheque/delete-comprobante-telcel', Route::auth(['SolicitudChequeController', 'deleteComprobanteTelcel']));
$r->addRoute('GET', '/solicitud-cheque/pagos', Route::auth(['SolicitudChequeController', 'getPagos']));
$r->addRoute('POST', '/solicitud-cheque/store-pago', Route::auth(['SolicitudChequeController', 'storePago']));
$r->addRoute('POST', '/solicitud-cheque/delete-pago', Route::auth(['SolicitudChequeController', 'deletePago']));
$r->addRoute('GET', '/solicitud-cheque/selector-opciones', Route::auth(['SolicitudChequeController', 'getSelectorOpciones']));
$r->addRoute('GET', '/solicitud-cheque-pdf/{idSolicitud:\d+}', Route::auth(['SolicitudChequeController', 'downloadPdf']));
$r->addRoute('GET', '/solicitud-cheque/excel/{idYear:\d+}/{idMes:\d+}', Route::auth(['SolicitudChequeController', 'downloadExcel']));
$r->addRoute('GET', '/solicitud-cheque-telcel/{idYear:\d+}/{idMes:\d+}/{idEstacion:\d+}', Route::auth(['SolicitudChequeController', 'facturaTelcel']));
$r->addRoute('GET', '/solicitud-cheque-telcel/{idYear:\d+}/{idMes:\d+}/{idEstacion:\d+}/{idDepto:\d+}', Route::auth(['SolicitudChequeController', 'facturaTelcel']));
$r->addRoute('GET', '/solicitud-cheque/factura-telcel/directorio/{idYear:\d+}/{idMes:\d+}/{idEstacion:\d+}', Route::auth(['SolicitudChequeController', 'getDirectorioData']));
$r->addRoute('POST', '/solicitud-cheque/factura-telcel/store-directorio', Route::auth(['SolicitudChequeController', 'storeDirectorio']));
$r->addRoute('POST', '/solicitud-cheque/factura-telcel/update-directorio', Route::auth(['SolicitudChequeController', 'updateDirectorio']));
$r->addRoute('POST', '/solicitud-cheque/factura-telcel/delete-directorio', Route::auth(['SolicitudChequeController', 'deleteDirectorio']));
$r->addRoute('GET', '/solicitud-cheque/factura-telcel/list/{idYear:\d+}/{idMes:\d+}/{idEstacion:\d+}', Route::auth(['SolicitudChequeController', 'getFacturasTelcelList']));
$r->addRoute('POST', '/solicitud-cheque/factura-telcel/store', Route::auth(['SolicitudChequeController', 'storeFacturaTelcel']));
$r->addRoute('POST', '/solicitud-cheque/factura-telcel/delete', Route::auth(['SolicitudChequeController', 'deleteFacturaTelcel']));
$r->addRoute('POST', '/solicitud-cheque/factura-telcel/store-comentario', Route::auth(['SolicitudChequeController', 'storeFacturaTelcelComentario']));

//----- Analisis de Compras
$r->addRoute('GET', '/analisis-compra/{idYear:\d+}/{idMes:\d+}', Route::auth(['AnalisisCompraController', 'index']));
$r->addRoute('GET', '/analisis-compra/{idYear:\d+}/{idMes:\d+}/excel', Route::auth(['AnalisisCompraController', 'descargarExcel']));
$r->addRoute('POST', '/analisis-compra/notac', Route::auth(['AnalisisCompraController', 'updateNotac']));
$r->addRoute('POST', '/analisis-compra/status', Route::auth(['AnalisisCompraController', 'updateStatus']));

//----- Aceites / Resumen Aceites
$r->addRoute('GET', '/aceites-mes/{idYear:\d+}/{idMes:\d+}', Route::auth(['AceitesController', 'index']));
$r->addRoute('GET', '/aceites-mes/data', Route::auth(['AceitesController', 'data']));
$r->addRoute('POST', '/aceites-mes/editar-campo', Route::auth(['AceitesController', 'editarCampo']));
$r->addRoute('GET', '/aceites-mes/documentos', Route::auth(['AceitesController', 'getDocumentos']));
$r->addRoute('POST', '/aceites-mes/upload-documento', Route::auth(['AceitesController', 'uploadDocumento']));
$r->addRoute('POST', '/aceites-mes/actualizar-documento', Route::auth(['AceitesController', 'actualizarDocumento']));
$r->addRoute('POST', '/aceites-mes/eliminar-documento', Route::auth(['AceitesController', 'eliminarDocumento']));
$r->addRoute('POST', '/aceites-mes/evaluar-documento', Route::auth(['AceitesController', 'evaluarDocumento']));
$r->addRoute('GET', '/aceites-mes/facturas', Route::auth(['AceitesController', 'getFacturas']));
$r->addRoute('POST', '/aceites-mes/upload-factura', Route::auth(['AceitesController', 'uploadFactura']));
$r->addRoute('POST', '/aceites-mes/eliminar-factura', Route::auth(['AceitesController', 'eliminarFactura']));
$r->addRoute('POST', '/aceites-mes/evaluar-factura', Route::auth(['AceitesController', 'evaluarFactura']));
$r->addRoute('GET', '/aceites-mes/diferencias', Route::auth(['AceitesController', 'getDiferencias']));
$r->addRoute('POST', '/aceites-mes/agregar-diferencia', Route::auth(['AceitesController', 'agregarDiferencia']));
$r->addRoute('POST', '/aceites-mes/actualizar-documento-diferencia', Route::auth(['AceitesController', 'actualizarDocumentoDiferencia']));
$r->addRoute('POST', '/aceites-mes/finalizar', Route::auth(['AceitesController', 'finalizar']));
$r->addRoute('GET', '/aceites-mes/resumen-puntajes', Route::auth(['AceitesController', 'getResumenPuntajes']));
$r->addRoute('POST', '/aceites-mes/importar-facturas', Route::auth(['AceitesController', 'importarFacturas']));
$r->addRoute('GET', '/aceites-mes/{idYear:\d+}/{idMes:\d+}/excel', Route::auth(['AceitesController', 'descargarExcel']));
$r->addRoute('GET', '/resumen-aceites-mes/{idYear:\d+}/{idMes:\d+}', Route::auth(['AceitesController', 'resumenImpuestos']));
$r->addRoute('GET', '/resumen-aceites-mes/data/{idYear:\d+}/{idMes:\d+}', Route::auth(['AceitesController', 'resumenImpuestosData']));
$r->addRoute('GET', '/resumen-kpi-aceites/{idYear:\d+}', Route::auth(['AceitesController', 'kpiAceites']));
$r->addRoute('GET', '/resumen-kpi-aceites/data/{idYear:\d+}/{tipo:\d+}', Route::auth(['AceitesController', 'kpiAceitesData']));
$r->addRoute('GET', '/corporativo/lista-aceites', Route::auth(['AceitesController', 'listaAceites']));
$r->addRoute('GET', '/corporativo/lista-aceites/data', Route::auth(['AceitesController', 'listaAceitesData']));
$r->addRoute('POST', '/corporativo/lista-aceites/guardar', Route::auth(['AceitesController', 'listaAceitesGuardar']));
$r->addRoute('POST', '/corporativo/lista-aceites/nuevo', Route::auth(['AceitesController', 'listaAceitesNuevo']));
$r->addRoute('POST', '/corporativo/lista-aceites/eliminar', Route::auth(['AceitesController', 'listaAceitesEliminar']));
$r->addRoute('POST', '/corporativo/lista-aceites/guardar-contexto', Route::auth(['AceitesController', 'guardarContextoListaAceites']));

//----- 2. Recursos Humanos
$r->addRoute('GET', '/recursos-humanos', Route::auth(['DptoOperativoController', 'recursosHumanosIndex']));
$r->addRoute('GET', '/recursos-humanos/vacaciones', Route::auth(['VacacionesController', 'index']));
$r->addRoute('GET', '/recursos-humanos/vacaciones/{idYear:\d+}', Route::auth(['VacacionesController', 'index']));
$r->addRoute('GET', '/recursos-humanos/vacaciones/data/{idYear:\d+}', Route::auth(['VacacionesController', 'data']));
$r->addRoute('GET', '/recursos-humanos/vacaciones/pendientes/{idYear:\d+}', Route::auth(['VacacionesController', 'pendientes']));
$r->addRoute('GET', '/recursos-humanos/vacaciones/detalle', Route::auth(['VacacionesController', 'detalle']));
$r->addRoute('GET', '/recursos-humanos/vacaciones/historial', Route::auth(['VacacionesController', 'historial']));
$r->addRoute('GET', '/recursos-humanos/vacaciones/comentarios', Route::auth(['VacacionesController', 'comentarios']));
$r->addRoute('POST', '/recursos-humanos/vacaciones/comentarios/guardar', Route::auth(['VacacionesController', 'guardarComentario']));
$r->addRoute('POST', '/recursos-humanos/vacaciones/eliminar', Route::auth(['VacacionesController', 'eliminar']));
$r->addRoute('GET', '/recursos-humanos/vacaciones/nuevo/{idLocalidad:\d+}', Route::auth(['VacacionesController', 'nuevo']));
$r->addRoute('GET', '/recursos-humanos/vacaciones/editar/{idFormulario:\d+}', Route::auth(['VacacionesController', 'editar']));
$r->addRoute('GET', '/recursos-humanos/checador', Route::auth(['ChecadorController', 'index']));
$r->addRoute('GET', '/recursos-humanos/checador/asistencia-remota', Route::auth(['ChecadorRemoteAttendanceController', 'index']));
$r->addRoute('POST', '/recursos-humanos/checador/asistencia-remota/datos', Route::auth(['ChecadorRemoteAttendanceController', 'data']));
$r->addRoute('POST', '/recursos-humanos/checador/asistencia-remota/adscripcion/confirmar', Route::auth(['ChecadorRemoteAttendanceController', 'confirmWorkplaceAssignment']));
$r->addRoute('POST', '/recursos-humanos/checador/asistencia-remota/empleados', Route::auth(['ChecadorRemoteAttendanceController', 'workers']));
$r->addRoute('POST', '/recursos-humanos/checador/asistencia-remota/cuentas', Route::auth(['ChecadorRemoteAttendanceController', 'accounts']));
$r->addRoute('POST', '/recursos-humanos/checador/asistencia-remota/vincular', Route::auth(['ChecadorRemoteAttendanceController', 'link']));
$r->addRoute('POST', '/recursos-humanos/checador/asistencia-remota/vincular/cambiar', Route::auth(['ChecadorRemoteAttendanceController', 'changeLinkedAccount']));
$r->addRoute('POST', '/recursos-humanos/checador/asistencia-remota/vincular/desvincular', Route::auth(['ChecadorRemoteAttendanceController', 'unlinkAccount']));
$r->addRoute('POST', '/recursos-humanos/checador/asistencia-remota/cuenta-limitada', Route::auth(['ChecadorRemoteAttendanceController', 'createLimitedAccount']));
$r->addRoute('POST', '/recursos-humanos/checador/asistencia-remota/autorizar', Route::auth(['ChecadorRemoteAttendanceController', 'authorize']));
$r->addRoute('POST', '/recursos-humanos/checador/asistencia-remota/revocar', Route::auth(['ChecadorRemoteAttendanceController', 'revoke']));
$r->addRoute('POST', '/recursos-humanos/checador/asistencia-remota/historial', Route::auth(['ChecadorRemoteAttendanceController', 'history']));
$r->addRoute('POST', '/recursos-humanos/checador/asistencia-remota/modalidad', Route::auth(['ChecadorRemoteAttendanceController', 'sourcePolicy']));
$r->addRoute('POST', '/recursos-humanos/checador/asistencia-remota/modalidad/guardar', Route::auth(['ChecadorRemoteAttendanceController', 'saveSourcePolicy']));
$r->addRoute('POST', '/recursos-humanos/checador/asistencia-remota/horario', Route::auth(['ChecadorRemoteAttendanceController', 'scheduleEditor']));
$r->addRoute('POST', '/recursos-humanos/checador/asistencia-remota/horario/guardar', Route::auth(['ChecadorRemoteAttendanceController', 'saveSchedule']));
$r->addRoute('POST', '/recursos-humanos/checador/asistencia-remota/horario/plantilla', Route::auth(['ChecadorRemoteAttendanceController', 'saveFixedTemplate']));
$r->addRoute('GET', '/recursos-humanos/checador/horarios-turnos', Route::auth(['ChecadorController', 'scheduleHistory']));
$r->addRoute('POST', '/recursos-humanos/checador/horarios-turnos/plantillas', Route::auth(['ChecadorController', 'saveConfigurationScheduleTemplate']));
$r->addRoute('GET', '/recursos-humanos/checador/rol-comodines', Route::auth(['ChecadorController', 'rolComodines']));
$r->addRoute('GET', '/recursos-humanos/checador/rol-comodines/coberturas', Route::auth(['ChecadorComodinesController', 'coverageList']));
$r->addRoute('POST', '/recursos-humanos/checador/rol-comodines/coberturas', Route::auth(['ChecadorComodinesController', 'requestCoverage']));
$r->addRoute('GET', '/recursos-humanos/checador/rol-comodines/coberturas/{coverageUuid:[A-Za-z0-9-]{1,64}}', Route::auth(['ChecadorComodinesController', 'coverageDetail']));
$r->addRoute('GET', '/recursos-humanos/checador/rol-comodines/trabajadores', Route::auth(['ChecadorComodinesController', 'searchCoverageWorkers']));
$r->addRoute('POST', '/recursos-humanos/checador/rol-comodines/coberturas/{coverageUuid:[A-Za-z0-9-]{1,64}}/autorizar', Route::auth(['ChecadorComodinesController', 'authorizeCoverage']));
$r->addRoute('POST', '/recursos-humanos/checador/rol-comodines/coberturas/{coverageUuid:[A-Za-z0-9-]{1,64}}/cancelar', Route::auth(['ChecadorComodinesController', 'cancelCoverage']));
$r->addRoute('GET', '/recursos-humanos/checador/programacion-semanal', Route::auth(['ChecadorController', 'scheduleWeek']));
$r->addRoute('POST', '/recursos-humanos/checador/programacion-semanal', Route::auth(['ChecadorController', 'scheduleWeek']));
$r->addRoute('POST', '/recursos-humanos/checador/programacion-semanal/rotacion/preview', Route::auth(['ChecadorController', 'scheduleRotationPreview']));
$r->addRoute('POST', '/recursos-humanos/checador/programacion-semanal/rotacion/confirmar', Route::auth(['ChecadorController', 'scheduleRotationConfirm']));
$r->addRoute('GET', '/recursos-humanos/checador/configuracion-periodos', Route::auth(['ChecadorPayrollPeriodConfigurationController', 'index']));
$r->addRoute('POST', '/recursos-humanos/checador/configuracion-periodos/guardar', Route::auth(['ChecadorPayrollPeriodConfigurationController', 'save']));
$r->addRoute('POST', '/recursos-humanos/checador/configuracion-periodos/historial', Route::auth(['ChecadorPayrollPeriodConfigurationController', 'history']));
$r->addRoute('POST', '/recursos-humanos/checador/horarios-turnos', Route::auth(['ChecadorController', 'scheduleHistory']));
$r->addRoute('GET', '/recursos-humanos/checador/asistencia', Route::auth(['ChecadorController', 'dailyAttendance']));
$r->addRoute('GET', '/recursos-humanos/checador/asistencia-semanal', Route::auth(['ChecadorController', 'weeklyAttendance']));
$r->addRoute('POST', '/recursos-humanos/checador/asistencia-semanal/data', Route::auth(['ChecadorController', 'weeklyAttendanceData']));
$r->addRoute('POST', '/recursos-humanos/checador/asistencia-semanal/detalle', Route::auth(['ChecadorController', 'weeklyAttendanceDetail']));
$r->addRoute('POST', '/recursos-humanos/checador/asistencia', Route::auth(['ChecadorController', 'dailyAttendance']));
$r->addRoute('GET', '/recursos-humanos/checador/jornadas', Route::auth(['ChecadorController', 'journeys']));
$r->addRoute('POST', '/recursos-humanos/checador/jornadas', Route::auth(['ChecadorController', 'journeys']));
$r->addRoute('GET', '/recursos-humanos/checador/jornadas/{workerId:\d+}/{date:\d{4}-\d{2}-\d{2}}', Route::auth(['ChecadorController', 'journeys']));
$r->addRoute('GET', '/recursos-humanos/checador/incidencias', Route::auth(['ChecadorController', 'incidences']));
$r->addRoute('POST', '/recursos-humanos/checador/incidencias', Route::auth(['ChecadorController', 'incidences']));
$r->addRoute('GET', '/recursos-humanos/checador/incidencias/{workerId:\d+}/{date:\d{4}-\d{2}-\d{2}}', Route::auth(['ChecadorController', 'incidences']));
$r->addRoute('POST', '/recursos-humanos/checador/incidencias/data', Route::auth(['ChecadorController', 'incidencesData']));
$r->addRoute('POST', '/recursos-humanos/checador/incidencias/{workerId:\d+}/{date:\d{4}-\d{2}-\d{2}}/data', Route::auth(['ChecadorController', 'incidencesData']));
$r->addRoute('GET', '/recursos-humanos/checador/ajustes', Route::auth(['ChecadorController', 'adjustments']));
$r->addRoute('POST', '/recursos-humanos/checador/ajustes', Route::auth(['ChecadorController', 'adjustments']));
$r->addRoute('POST', '/recursos-humanos/checador/ajustes/crear', Route::auth(['ChecadorController', 'createAdministrativeAdjustment']));
$r->addRoute('GET', '/recursos-humanos/checador/acceso-temporal', Route::auth(['ChecadorController', 'temporaryAccess']));
$r->addRoute('GET', '/recursos-humanos/checador/configuracion', Route::auth(['ChecadorController', 'configuration']));
$r->addRoute('POST', '/recursos-humanos/checador/configuracion', Route::auth(['ChecadorController', 'configuration']));
$r->addRoute('GET', '/recursos-humanos/checador/configuracion/responsabilidades', Route::auth(['ChecadorResponsibilityController', 'index']));
$r->addRoute('POST', '/recursos-humanos/checador/configuracion/responsabilidades/datos', Route::auth(['ChecadorResponsibilityController', 'data']));
$r->addRoute('POST', '/recursos-humanos/checador/configuracion/responsabilidades/revisar', Route::auth(['ChecadorResponsibilityController', 'preview']));
$r->addRoute('POST', '/recursos-humanos/checador/configuracion/responsabilidades/publicar', Route::auth(['ChecadorResponsibilityController', 'publish']));
$r->addRoute('GET', '/recursos-humanos/checador/configuracion/permisos-capacidades', Route::auth(['ChecadorController', 'capabilityGrantIndex']));
$r->addRoute('GET', '/recursos-humanos/checador/configuracion/permisos-capacidades/puestos/{positionId:\d+}', Route::auth(['ChecadorController', 'capabilityGrantPosition']));
$r->addRoute('GET', '/recursos-humanos/checador/configuracion/permisos-capacidades/usuarios/{userId:\d+}', Route::auth(['ChecadorController', 'capabilityGrantUser']));
$r->addRoute('POST', '/recursos-humanos/checador/configuracion/permisos-capacidades/puestos/{positionId:\d+}', Route::auth(['ChecadorController', 'updatePositionCapabilityGrant']));
$r->addRoute('POST', '/recursos-humanos/checador/configuracion/permisos-capacidades/usuarios/{userId:\d+}', Route::auth(['ChecadorController', 'updateUserCapabilityGrant']));
$r->addRoute('POST', '/recursos-humanos/checador/configuracion/plantillas', Route::auth(['ChecadorController', 'saveConfigurationScheduleTemplate']));
$r->addRoute('POST', '/recursos-humanos/checador/configuracion/puestos', Route::auth(['ChecadorController', 'saveConfigurationPosition']));
$r->addRoute('POST', '/recursos-humanos/checador/configuracion/perfiles-lector', Route::auth(['ChecadorController', 'updateConfigurationReaderProfile']));
$r->addRoute('POST', '/recursos-humanos/checador/configuracion/vinculacion-lector/generar', Route::auth(['ChecadorController', 'generateReaderLinkToken']));
$r->addRoute('POST', '/recursos-humanos/checador/configuracion/vinculacion-lector/revocar', Route::auth(['ChecadorController', 'revokeReaderDevice']));
$r->addRoute('POST', '/recursos-humanos/checador/configuracion/vinculacion-lector/revocar-token', Route::auth(['ChecadorController', 'revokeReaderPendingTokens']));
$r->addRoute('POST', '/recursos-humanos/checador/configuracion/vinculacion-lector/revocar-biometria', Route::auth(['ChecadorController', 'revokeReaderBiometricAccess']));
$r->addRoute('POST', '/recursos-humanos/checador/configuracion/politica-asistencia', Route::auth(['ChecadorController', 'saveAttendancePolicy']));
$r->addRoute('GET', '/recursos-humanos/checador/asignaciones/readback', Route::auth(['ChecadorController', 'habitualAssignmentReadback']));
$r->addRoute('GET', '/recursos-humanos/checador/programacion-semanal/asignaciones/readback', Route::auth(['ChecadorController', 'habitualAssignmentReadback']));
$r->addRoute('POST', '/recursos-humanos/checador/programacion-semanal/roles/readback', Route::auth(['ChecadorController', 'habitualRoleBatchReadback']));
$r->addRoute('POST', '/recursos-humanos/checador/programacion-semanal/asignar', Route::auth(['ChecadorController', 'createScheduleAssignment']));
$r->addRoute('POST', '/recursos-humanos/checador/programacion-semanal/asignaciones/temporal-rango', Route::auth(['ChecadorController', 'createTemporaryScheduleRange']));
$r->addRoute('POST', '/recursos-humanos/checador/programacion-semanal/roles/guardar', Route::auth(['ChecadorController', 'saveHabitualRoleBatch']));
$r->addRoute('POST', '/recursos-humanos/checador/programacion-semanal/roles/confirmar', Route::auth(['ChecadorController', 'confirmRolePeriodReview']));
$r->addRoute('POST', '/recursos-humanos/checador/asignaciones/cerrar', Route::auth(['ChecadorController', 'closeScheduleAssignment']));
$r->addRoute('POST', '/recursos-humanos/checador/asignaciones/reemplazar', Route::auth(['ChecadorController', 'replaceScheduleAssignment']));
$r->addRoute('POST', '/recursos-humanos/checador/programacion-semanal/asignaciones/cerrar', Route::auth(['ChecadorController', 'closeScheduleAssignment']));
$r->addRoute('POST', '/recursos-humanos/checador/programacion-semanal/asignaciones/reemplazar', Route::auth(['ChecadorController', 'replaceScheduleAssignment']));
$r->addRoute('GET', '/recursos-humanos/checador/reporte', Route::auth(['ChecadorController', 'punchReport']));
$r->addRoute('POST', '/recursos-humanos/checador/reporte', Route::auth(['ChecadorController', 'punchReport']));
$r->addRoute('GET', '/recursos-humanos/checador/reporte/{workerId:\d+}/{date:\d{4}-\d{2}-\d{2}}', Route::auth(['ChecadorController', 'punchReport']));
$r->addRoute('GET', '/recursos-humanos/checador/reporte/colaboradores', Route::auth(['ChecadorController', 'punchReportWorkers']));
$r->addRoute('GET', '/recursos-humanos/checador/reporte/data', Route::auth(['ChecadorController', 'punchReportData']));
$r->addRoute('POST', '/recursos-humanos/checador/reporte/integral/datos', Route::auth(['ChecadorReportController', 'integralData']));
$r->addRoute('POST', '/recursos-humanos/checador/reporte/exportar-xlsx', Route::auth(['ChecadorReportController', 'exportIntegralXlsx']));
$r->addRoute('GET', '/recursos-humanos/checador/comparacion-nomina', Route::auth(['ChecadorController', 'payrollComparison']));
$r->addRoute('POST', '/recursos-humanos/checador/comparacion-nomina', Route::auth(['ChecadorController', 'payrollComparison']));
$r->addRoute('POST', '/recursos-humanos/checador/comparacion-nomina/consolidado', Route::auth(['ChecadorReportController', 'payrollConsolidatedData']));
$r->addRoute('POST', '/recursos-humanos/checador/comparacion-nomina/exportar-xlsx', Route::auth(['ChecadorReportController', 'exportPayrollXlsx']));
$r->addRoute('GET', '/recursos-humanos/checador/planeacion-cobertura', Route::auth(['ChecadorCoveragePlanningController', 'index']));
$r->addRoute('POST', '/recursos-humanos/checador/planeacion-cobertura/datos', Route::auth(['ChecadorCoveragePlanningController', 'baselineData']));
$r->addRoute('GET', '/recursos-humanos/checador/auditoria', Route::auth(['ChecadorAuditController', 'index']));
$r->addRoute('POST', '/recursos-humanos/checador/auditoria/datos', Route::auth(['ChecadorAuditController', 'data']));
$r->addRoute('POST', '/recursos-humanos/checador/incidencias/crear', Route::auth(['ChecadorController', 'createIncidence']));
$r->addRoute('POST', '/recursos-humanos/checador/incidencias/{uuidIncidencia:[0-9a-fA-F-]{36}}/revisiones', Route::auth(['ChecadorController', 'createIncidenceRevision']));
$r->addRoute('POST', '/recursos-humanos/checador/incidencias/{uuidIncidencia:[0-9a-fA-F-]{36}}/resolver', Route::auth(['ChecadorController', 'lifecycleResolve']));
$r->addRoute('POST', '/recursos-humanos/checador/incidencias/{uuidIncidencia:[0-9a-fA-F-]{36}}/autorizar', Route::auth(['ChecadorController', 'lifecycleAuthorize']));
$r->addRoute('POST', '/recursos-humanos/checador/incidencias/{uuidIncidencia:[0-9a-fA-F-]{36}}/rechazar', Route::auth(['ChecadorController', 'lifecycleReject']));
$r->addRoute('POST', '/recursos-humanos/checador/incidencias/{uuidIncidencia:[0-9a-fA-F-]{36}}/revocar', Route::auth(['ChecadorController', 'lifecycleRevoke']));
$r->addRoute('POST', '/recursos-humanos/checador/evaluations/evaluate', Route::auth(['ChecadorController', 'administrativeEvaluation']));
$r->addRoute('POST', '/recursos-humanos/checador/acceso-temporal/generar', Route::auth(['ChecadorController', 'temporaryAccessDirect']));
$r->addRoute('POST', '/recursos-humanos/checador/acceso-temporal/alertas/resolver', Route::auth(['ChecadorController', 'temporaryAccessAlertDecision']));
$r->addRoute('POST', '/recursos-humanos/checador/acceso-temporal/{requestUuid}/authorize', Route::auth(['ChecadorController', 'temporaryAccessAuthorize']));
$r->addRoute('POST', '/recursos-humanos/checador/acceso-temporal/{requestUuid}/reject', Route::auth(['ChecadorController', 'temporaryAccessReject']));
$r->addRoute('POST', '/recursos-humanos/checador/acceso-temporal/{requestUuid}/cancel', Route::auth(['ChecadorController', 'temporaryAccessCancel']));
$r->addRoute('POST', '/recursos-humanos/checador/configuracion/admin-pin', Route::auth(['ChecadorController', 'administrativePinIssue']));
$r->addRoute('POST', '/recursos-humanos/checador/configuracion/admin-pin/{authorizationUuid:[0-9a-fA-F-]{36}}/revoke', Route::auth(['ChecadorController', 'administrativePinRevoke']));
$r->addRoute('POST', '/recursos-humanos/checador/configuracion/admin-session/{sessionUuid:[0-9a-fA-F-]{36}}/revoke', Route::auth(['ChecadorController', 'administrativeSessionRevoke']));

//----- Recibo de nomina
$r->addRoute('GET', '/recursos-humanos/recibos-nomina/{idYear:\d+}', Route::auth(['RecibosNominaController', 'index']));
$r->addRoute('GET', '/recursos-humanos/recibos-nomina/data/{idYear:\d+}', Route::auth(['RecibosNominaController', 'data']));
$r->addRoute('POST', '/recursos-humanos/recibos-nomina/data/{idYear:\d+}', Route::auth(['RecibosNominaController', 'data']));

$r->addRoute('POST', '/recursos-humanos/recibos-nomina/periodos/{idYear:\d+}', Route::auth(['RecibosNominaController', 'periodos']));

$r->addRoute('POST', '/recursos-humanos/recibos-nomina/comentarios', Route::auth(['RecibosNominaController', 'getComentarios']));
$r->addRoute('POST', '/recursos-humanos/recibos-nomina/comentarios/guardar', Route::auth(['RecibosNominaController', 'guardarComentario']));
$r->addRoute('POST', '/recursos-humanos/recibos-nomina/editar', Route::auth(['RecibosNominaController', 'guardarEdicion']));
$r->addRoute('POST', '/recursos-humanos/recibos-nomina/eliminar', Route::auth(['RecibosNominaController', 'eliminarUsuario']));
$r->addRoute('POST', '/recursos-humanos/recibos-nomina/finalizar', Route::auth(['RecibosNominaController', 'finalizarActividad']));
$r->addRoute('POST', '/recursos-humanos/recibos-nomina/personal-faltantes', Route::auth(['RecibosNominaController', 'personalFaltantes']));
$r->addRoute('POST', '/recursos-humanos/recibos-nomina/personal/guardar', Route::auth(['RecibosNominaController', 'guardarPersonal']));
$r->addRoute('POST', '/recursos-humanos/recibos-nomina/acuses', Route::auth(['RecibosNominaController', 'getAcuses']));
$r->addRoute('POST', '/recursos-humanos/recibos-nomina/acuses/guardar', Route::auth(['RecibosNominaController', 'guardarAcuse']));
$r->addRoute('POST', '/recursos-humanos/recibos-nomina/acuses/eliminar', Route::auth(['RecibosNominaController', 'eliminarAcuse']));
$r->addRoute('POST', '/recursos-humanos/recibos-nomina/acuse-mexdesa/guardar', Route::auth(['RecibosNominaController', 'subirAcuseMexdesa']));
$r->addRoute('POST', '/recursos-humanos/recibos-nomina/aguinaldo/guardar', Route::auth(['RecibosNominaController', 'subirAguinaldo']));
$r->addRoute('POST', '/recursos-humanos/recibos-nomina/aguinaldo/finalizar', Route::auth(['RecibosNominaController', 'finalizarAguinaldo']));
$r->addRoute('GET', '/recursos-humanos/recibos-nomina-revision/{idYear:\d+}/{idMes:\d+}', Route::auth(['RecibosNominaController', 'revision']));
$r->addRoute('GET', '/recursos-humanos/recibos-nomina-revision/excel', Route::auth(['RecibosNominaController', 'excelDespachadores']));
$r->addRoute('GET', '/recursos-humanos/recibos-nomina-evaluacion/{idYear:\d+}/{idMes:\d+}', Route::auth(['RecibosNominaController', 'evaluacion']));
$r->addRoute('GET', '/recursos-humanos/recibos-nomina-evaluacion/data/{idYear:\d+}/{idMes:\d+}', Route::auth(['RecibosNominaController', 'evaluacionData']));



//----- Organigrama
$r->addRoute('GET', '/recursos-humanos/organigrama', Route::auth(['OrganigramaController', 'index']));
$r->addRoute('GET', '/recursos-humanos/organigrama/get-versions', Route::auth(['OrganigramaController', 'getVersions']));
$r->addRoute('POST', '/recursos-humanos/organigrama/add', Route::auth(['OrganigramaController', 'add']));
$r->addRoute('POST', '/recursos-humanos/organigrama/delete', Route::auth(['OrganigramaController', 'delete']));
$r->addRoute('GET', '/recursos-humanos/organigrama/get-plantilla', Route::auth(['OrganigramaController', 'getPlantilla']));
$r->addRoute('POST', '/recursos-humanos/organigrama/add-plantilla', Route::auth(['OrganigramaController', 'addPlantilla']));
$r->addRoute('POST', '/recursos-humanos/organigrama/update-plantilla', Route::auth(['OrganigramaController', 'updatePlantilla']));
$r->addRoute('POST', '/recursos-humanos/organigrama/update-plantilla-usuario', Route::auth(['OrganigramaController', 'updatePlantillaUsuario']));
$r->addRoute('POST', '/recursos-humanos/organigrama/delete-plantilla', Route::auth(['OrganigramaController', 'deletePlantilla']));
$r->addRoute('POST', '/recursos-humanos/organigrama/upload-documento', Route::auth(['OrganigramaController', 'uploadDocumento']));
$r->addRoute('POST', '/recursos-humanos/organigrama/delete-documento', Route::auth(['OrganigramaController', 'deleteDocumento']));
$r->addRoute('GET', '/recursos-humanos/organigrama/get-station-info', Route::auth(['OrganigramaController', 'getStationInfo']));
$r->addRoute('POST', '/recursos-humanos/organigrama/update-station-info', Route::auth(['OrganigramaController', 'updateStationInfo']));
$r->addRoute('GET', '/recursos-humanos/organigrama/search-personal', Route::auth(['OrganigramaController', 'searchPersonal']));


//----- Control de Documentos del Personal
$r->addRoute('GET', '/recursos-humanos/control-documentos-personal', Route::auth(['ControlDocumentosPersonalController', 'index']));
$r->addRoute('GET', '/recursos-humanos/bajas-personal', Route::auth(['ControlDocumentosPersonalController', 'bajasPersonal']));
$r->addRoute('GET', '/recursos-humanos/bajas-personal/get-data', Route::auth(['ControlDocumentosPersonalController', 'getBajasData']));
$r->addRoute('POST', '/recursos-humanos/bajas-personal/update', Route::auth(['ControlDocumentosPersonalController', 'updateBaja']));
$r->addRoute('GET', '/recursos-humanos/control-documentos-personal/get-data', Route::auth(['ControlDocumentosPersonalController', 'getData']));
$r->addRoute('GET', '/recursos-humanos/control-documentos-personal/get-data-inactivos', Route::auth(['ControlDocumentosPersonalController', 'getDataInactivos']));
$r->addRoute('POST', '/recursos-humanos/control-documentos-personal/add', Route::auth(['ControlDocumentosPersonalController', 'add']));
$r->addRoute('POST', '/recursos-humanos/control-documentos-personal/edit', Route::auth(['ControlDocumentosPersonalController', 'edit']));
$r->addRoute('POST', '/recursos-humanos/control-documentos-personal/delete', Route::auth(['ControlDocumentosPersonalController', 'delete']));
$r->addRoute('GET', '/recursos-humanos/control-documentos-personal/get-comentarios', Route::auth(['ControlDocumentosPersonalController', 'getComentarios']));
$r->addRoute('POST', '/recursos-humanos/control-documentos-personal/add-comentario', Route::auth(['ControlDocumentosPersonalController', 'addComentario']));
$r->addRoute('POST', '/recursos-humanos/control-documentos-personal/upload-documento', Route::auth(['ControlDocumentosPersonalController', 'uploadDocumento']));
$r->addRoute('POST', '/recursos-humanos/control-documentos-personal/delete-documento', Route::auth(['ControlDocumentosPersonalController', 'deleteDocumento']));
$r->addRoute('POST', '/recursos-humanos/control-documentos-personal/add-baja', Route::auth(['ControlDocumentosPersonalController', 'addBaja']));
$r->addRoute('GET', '/recursos-humanos/control-documentos-personal/get-acceso', Route::auth(['ControlDocumentosPersonalController', 'getAcceso']));
$r->addRoute('POST', '/recursos-humanos/control-documentos-personal/editar-pin', Route::auth(['ControlDocumentosPersonalController', 'editarPin']));
$r->addRoute('GET', '/recursos-humanos/control-documentos-personal/get-puestos', Route::auth(['ControlDocumentosPersonalController', 'getPuestos']));
$r->addRoute('GET', '/recursos-humanos/control-documentos-personal/get-estaciones', Route::auth(['ControlDocumentosPersonalController', 'getEstaciones']));
$r->addRoute('GET', '/recursos-humanos/control-documentos-personal/get-personal-by-id', Route::auth(['ControlDocumentosPersonalController', 'getPersonalById']));
$r->addRoute('GET', '/recursos-humanos/control-documentos-personal-excel', Route::auth(['ControlDocumentosPersonalController', 'excel']));
$r->addRoute('GET', '/recursos-humanos/control-documentos-personal-kpi/{idYear:\d+}', Route::auth(['ControlDocumentosPersonalController', 'kpi']));
$r->addRoute('GET', '/recursos-humanos/control-documentos-personal-kpi-data/{idYear:\d+}/{tipo:\d+}', Route::auth(['ControlDocumentosPersonalController', 'kpiData']));
$r->addRoute('GET', '/recursos-humanos/control-documentos-personal/asistencia/{id}', Route::auth(['ControlDocumentosPersonalController', 'asistencia']));
$r->addRoute('GET', '/recursos-humanos/control-documentos-personal/get-asistencia-data', Route::auth(['ControlDocumentosPersonalController', 'getAsistenciaData']));
$r->addRoute('POST', '/recursos-humanos/control-documentos-personal/crear-incidencia', Route::auth(['ControlDocumentosPersonalController', 'crearIncidencia']));
$r->addRoute('POST', '/recursos-humanos/control-documentos-personal/agregar-incidencia', Route::auth(['ControlDocumentosPersonalController', 'agregarIncidencia']));
$r->addRoute('POST', '/recursos-humanos/control-documentos-personal/subir-documento-incidencia', Route::auth(['ControlDocumentosPersonalController', 'subirDocumentoIncidencia']));
$r->addRoute('GET', '/recursos-humanos/control-documentos-personal/get-incidencias-catalogo', Route::auth(['ControlDocumentosPersonalController', 'getIncidenciasCatalogo']));
$r->addRoute('GET', '/recursos-humanos/control-documentos-personal/get-incidencia-por-asistencia', Route::auth(['ControlDocumentosPersonalController', 'getIncidenciaPorAsistencia']));
$r->addRoute('GET', '/recursos-humanos/control-documentos-personal/acceso/{id}', Route::auth(['ControlDocumentosPersonalController', 'acceso']));
$r->addRoute('GET', '/recursos-humanos/control-documentos-personal/detalle-baja/{id}', Route::auth(['ControlDocumentosPersonalController', 'bajaDetalle']));
$r->addRoute('GET', '/recursos-humanos/control-documentos-personal/get-archivos-baja', Route::auth(['ControlDocumentosPersonalController', 'getArchivosBaja']));
$r->addRoute('POST', '/recursos-humanos/control-documentos-personal/upload-baja-archivo', Route::auth(['ControlDocumentosPersonalController', 'uploadBajaArchivo']));
$r->addRoute('POST', '/recursos-humanos/control-documentos-personal/delete-baja-archivo', Route::auth(['ControlDocumentosPersonalController', 'deleteBajaArchivo']));
$r->addRoute('GET', '/recursos-humanos/control-documentos-personal/get-comentarios-baja', Route::auth(['ControlDocumentosPersonalController', 'getComentariosBaja']));
$r->addRoute('POST', '/recursos-humanos/control-documentos-personal/add-comentario-baja', Route::auth(['ControlDocumentosPersonalController', 'addComentarioBaja']));


//----- Formatos
$r->addRoute('GET', '/recursos-humanos/formatos', Route::auth(['FormatosController', 'index']));
$r->addRoute('GET', '/recursos-humanos/formatos/get-data', Route::auth(['FormatosController', 'getData']));
$r->addRoute('GET', '/recursos-humanos/formatos/pendientes', Route::auth(['FormatosController', 'getPendingCountsEndpoint']));
$r->addRoute('GET', '/recursos-humanos/formatos/detalle', Route::auth(['FormatosController', 'getDetalle']));
$r->addRoute('GET', '/recursos-humanos/formatos/comentarios', Route::auth(['FormatosController', 'getComentarios']));
$r->addRoute('POST', '/recursos-humanos/formatos/store-comentario', Route::auth(['FormatosController', 'storeComentario']));
$r->addRoute('POST', '/recursos-humanos/formatos/delete', Route::auth(['FormatosController', 'destroy']));
$r->addRoute('GET', '/recursos-humanos/formatos-formulario/{formato:\d+}', Route::auth(['FormatosController', 'crear']));
$r->addRoute('GET', '/recursos-humanos/formatos-formulario/{formato:\d+}/{idLocalidad:\d+}', Route::auth(['FormatosController', 'crear']));
$r->addRoute('POST', '/recursos-humanos/formatos/agregar-fila', Route::auth(['FormatosController', 'agregarFila']));
$r->addRoute('POST', '/recursos-humanos/formatos/eliminar-fila', Route::auth(['FormatosController', 'eliminarFila']));
$r->addRoute('GET', '/recursos-humanos/formatos-editar/{id:\d+}', Route::auth(['FormatosController', 'editar']));
$r->addRoute('POST', '/recursos-humanos/formatos/update', Route::auth(['FormatosController', 'update']));
$r->addRoute('POST', '/recursos-humanos/formatos/autosave-vacaciones', Route::auth(['FormatosController', 'guardarBorradorVacaciones']));
$r->addRoute('GET', '/recursos-humanos/formatos/firmar/{id:\d+}', Route::auth(['FormatosController', 'firmarPage']));
$r->addRoute('POST', '/recursos-humanos/formatos/crear-token', Route::auth(['FormatosController', 'crearToken']));
$r->addRoute('POST', '/recursos-humanos/formatos/firmar', Route::auth(['FormatosController', 'firmar']));
$r->addRoute('POST', '/recursos-humanos/formatos/firma-imagen', Route::auth(['FormatosController', 'firmarImagen']));
$r->addRoute('GET', '/recursos-humanos/formatos/firmas', Route::auth(['FormatosController', 'getFirmas']));
$r->addRoute('GET', '/recursos-humanos/formatos/pdf/{id:\d+}', Route::auth(['FormatosController', 'downloadPdf']));

//----- Horario Personal
$r->addRoute('GET', '/recursos-humanos/horario-personal', Route::auth(['HorarioPersonalController', 'index']));
$r->addRoute('GET', '/recursos-humanos/horario-personal/get-data', Route::auth(['HorarioPersonalController', 'getData']));
$r->addRoute('POST', '/recursos-humanos/horario-personal/editar', Route::auth(['HorarioPersonalController', 'editar']));
$r->addRoute('POST', '/recursos-humanos/horario-personal/eliminar', Route::auth(['HorarioPersonalController', 'eliminar']));
$r->addRoute('GET', '/recursos-humanos/horario-personal/pdf', Route::auth(['HorarioPersonalController', 'pdf']));

//----- Programar Horario
$r->addRoute('GET', '/recursos-humanos/programar-horario', Route::auth(['ProgramarHorarioController', 'index']));
$r->addRoute('GET', '/recursos-humanos/programar-horario/get-data', Route::auth(['ProgramarHorarioController', 'getData']));
$r->addRoute('GET', '/recursos-humanos/programar-horario/nuevo', Route::auth(['ProgramarHorarioController', 'nuevo']));
$r->addRoute('GET', '/recursos-humanos/programar-horario-formulario', Route::auth(['ProgramarHorarioController', 'formulario']));
$r->addRoute('GET', '/recursos-humanos/programar-horario-formulario/{id:\d+}', Route::auth(['ProgramarHorarioController', 'formulario']));
$r->addRoute('GET', '/recursos-humanos/programar-horario-detalle/{id:\d+}', Route::auth(['ProgramarHorarioController', 'detalle']));
$r->addRoute('GET', '/recursos-humanos/programar-horario/get-detalle', Route::auth(['ProgramarHorarioController', 'getDetalle']));
$r->addRoute('POST', '/recursos-humanos/programar-horario/editar-turno', Route::auth(['ProgramarHorarioController', 'editarTurno']));
$r->addRoute('POST', '/recursos-humanos/programar-horario/actualizar-fecha', Route::auth(['ProgramarHorarioController', 'actualizarFecha']));
$r->addRoute('POST', '/recursos-humanos/programar-horario/guardar', Route::auth(['ProgramarHorarioController', 'guardar']));
$r->addRoute('POST', '/recursos-humanos/programar-horario/eliminar', Route::auth(['ProgramarHorarioController', 'eliminar']));

//----- Biometricos
$r->addRoute('GET', '/recursos-humanos/biometricos', Route::auth(['BiometricosController', 'index']));
$r->addRoute('GET', '/recursos-humanos/biometricos/get-data', Route::auth(['BiometricosController', 'getData']));
$r->addRoute('GET', '/recursos-humanos/biometricos/get-incidencias-catalogo', Route::auth(['BiometricosController', 'getIncidenciasCatalogo']));
$r->addRoute('GET', '/recursos-humanos/biometricos/get-incidencia-por-asistencia', Route::auth(['BiometricosController', 'getIncidenciaPorAsistencia']));
$r->addRoute('POST', '/recursos-humanos/biometricos/agregar-incidencia', Route::auth(['BiometricosController', 'agregarIncidencia']));
$r->addRoute('POST', '/recursos-humanos/biometricos/subir-documento-incidencia', Route::auth(['BiometricosController', 'subirDocumentoIncidencia']));
$r->addRoute('POST', '/recursos-humanos/biometricos/editar-sueldo-incidencia', Route::auth(['BiometricosController', 'editarSueldoIncidencia']));
$r->addRoute('POST', '/recursos-humanos/biometricos/eliminar-incidencia', Route::auth(['BiometricosController', 'eliminarIncidencia']));
$r->addRoute('GET', '/recursos-humanos/biometricos/get-reporte', Route::auth(['BiometricosController', 'getReporte']));
$r->addRoute('GET', '/recursos-humanos/biometricos/reporte-pdf', Route::auth(['BiometricosController', 'reportePdf']));
$r->addRoute('GET', '/recursos-humanos/biometricos/reporte-excel', Route::auth(['BiometricosController', 'reporteExcel']));
$r->addRoute('GET', '/recursos-humanos/biometricos/reporte-estaciones-pdf', Route::auth(['BiometricosController', 'reportePdfEstaciones']));
$r->addRoute('GET', '/recursos-humanos/biometricos/configuracion', Route::auth(['BiometricosController', 'configuracion']));
$r->addRoute('GET', '/recursos-humanos/biometricos/configuracion/{modulo:[a-z-]+}', Route::auth(['BiometricosController', 'configuracionModulo']));
$r->addRoute('GET', '/recursos-humanos/biometricos/configuracion/puestos/datatable', Route::auth(['BiometricosController', 'datatablePuestos']));
$r->addRoute('POST', '/recursos-humanos/biometricos/configuracion/puestos/create', Route::auth(['BiometricosController', 'createPuesto']));
$r->addRoute('POST', '/recursos-humanos/biometricos/configuracion/puestos/update', Route::auth(['BiometricosController', 'updatePuesto']));
$r->addRoute('POST', '/recursos-humanos/biometricos/configuracion/puestos/delete', Route::auth(['BiometricosController', 'deletePuesto']));
$r->addRoute('GET', '/recursos-humanos/biometricos/configuracion/perfil/datatable', Route::auth(['BiometricosController', 'datatablePerfil']));
$r->addRoute('POST', '/recursos-humanos/biometricos/configuracion/perfil/create', Route::auth(['BiometricosController', 'createPerfil']));
$r->addRoute('POST', '/recursos-humanos/biometricos/configuracion/perfil/update', Route::auth(['BiometricosController', 'updatePerfil']));
$r->addRoute('POST', '/recursos-humanos/biometricos/configuracion/perfil/delete', Route::auth(['BiometricosController', 'deletePerfil']));

$r->addRoute('GET', '/recursos-humanos/biometricos/configuracion/retardo-horarios-incidencias/get-retardo-incidencia', Route::auth(['BiometricosController', 'getRetardoIncidencia']));
$r->addRoute('POST', '/recursos-humanos/biometricos/configuracion/retardo-horarios-incidencias/update-retardo-incidencia', Route::auth(['BiometricosController', 'updateRetardoIncidencia']));
$r->addRoute('GET', '/recursos-humanos/biometricos/configuracion/retardo-horarios-incidencias/datatable-horarios', Route::auth(['BiometricosController', 'datatableHorarios']));
$r->addRoute('POST', '/recursos-humanos/biometricos/configuracion/retardo-horarios-incidencias/create-horario', Route::auth(['BiometricosController', 'createHorario']));
$r->addRoute('POST', '/recursos-humanos/biometricos/configuracion/retardo-horarios-incidencias/update-horario', Route::auth(['BiometricosController', 'updateHorario']));
$r->addRoute('POST', '/recursos-humanos/biometricos/configuracion/retardo-horarios-incidencias/delete-horario', Route::auth(['BiometricosController', 'deleteHorario']));


//----- Incidencias de Nomina
$r->addRoute('GET', '/recursos-humanos/incidencias-nomina/{idYear:\d+}', Route::auth(['IncidenciasNominaController', 'index']));
$r->addRoute('GET', '/recursos-humanos/incidencias-nomina/{idYear:\d+}/data', Route::auth(['IncidenciasNominaController', 'data']));
$r->addRoute('GET', '/recursos-humanos/incidencias-nomina/{idYear:\d+}/pdf-estaciones', Route::auth(['IncidenciasNominaController', 'pdfEstaciones']));
$r->addRoute('GET', '/recursos-humanos/incidencias-nomina/{idYear:\d+}/pdf-individual', Route::auth(['IncidenciasNominaController', 'pdfIndividual']));
$r->addRoute('POST', '/recursos-humanos/incidencias-nomina/guardar-contexto', Route::auth(['IncidenciasNominaController', 'guardarContexto']));

//----- Di­a Doble
$r->addRoute('GET', '/recursos-humanos/dia-doble/{idYear:\d+}', Route::auth(['DiaDobleController', 'index']));
$r->addRoute('GET', '/recursos-humanos/dia-doble/{idYear:\d+}/data', Route::auth(['DiaDobleController', 'getData']));
$r->addRoute('GET', '/recursos-humanos/dia-doble/{idYear:\d+}/data-estaciones', Route::auth(['DiaDobleController', 'getDataEstaciones']));
$r->addRoute('POST', '/recursos-humanos/dia-doble/guardar-contexto', Route::auth(['DiaDobleController', 'guardarContexto']));
$r->addRoute('GET', '/recursos-humanos/dia-doble/{idYear:\d+}/pdf-estaciones', Route::auth(['DiaDobleController', 'pdfEstaciones']));
$r->addRoute('POST', '/recursos-humanos/dia-doble/{idYear:\d+}/add', Route::auth(['DiaDobleController', 'add']));
$r->addRoute('POST', '/recursos-humanos/dia-doble/edit-quincena', Route::auth(['DiaDobleController', 'editQuincena']));
$r->addRoute('POST', '/recursos-humanos/dia-doble/delete', Route::auth(['DiaDobleController', 'delete']));
$r->addRoute('GET', '/recursos-humanos/dia-doble/detail', Route::auth(['DiaDobleController', 'getDetail']));
$r->addRoute('POST', '/recursos-humanos/dia-doble/add-personal', Route::auth(['DiaDobleController', 'addPersonal']));
$r->addRoute('POST', '/recursos-humanos/dia-doble/delete-personal', Route::auth(['DiaDobleController', 'deletePersonal']));
$r->addRoute('GET', '/recursos-humanos/dia-doble/personal', Route::auth(['DiaDobleController', 'getPersonal']));
$r->addRoute('GET', '/recursos-humanos/dia-doble/comentarios', Route::auth(['DiaDobleController', 'getComentarios']));
$r->addRoute('POST', '/recursos-humanos/dia-doble/add-comentario', Route::auth(['DiaDobleController', 'addComentario']));
$r->addRoute('GET', '/recursos-humanos/dia-doble/{idYear:\d+}/pdf-direccion', Route::auth(['DiaDobleController', 'pdfDireccion']));
$r->addRoute('GET', '/recursos-humanos/dia-doble/firmas', Route::auth(['DiaDobleController', 'getFirmas']));
$r->addRoute('POST', '/recursos-humanos/dia-doble/firmar', Route::auth(['DiaDobleController', 'firmar']));
$r->addRoute('POST', '/recursos-humanos/dia-doble/firmar-firma', Route::auth(['DiaDobleController', 'firmarFirma']));
$r->addRoute('POST', '/recursos-humanos/dia-doble/crear-token', Route::auth(['DiaDobleController', 'crearToken']));
$r->addRoute('GET', '/recursos-humanos/dia-doble-registro/{id:\d+}', Route::auth(['DiaDobleController', 'form']));
$r->addRoute('GET', '/recursos-humanos/dia-doble-firma/{id:\d+}', Route::auth(['DiaDobleController', 'firmarPage']));
$r->addRoute('GET', '/recursos-humanos/dia-doble/personal-direccion', Route::auth(['DiaDobleController', 'getPersonalDireccion']));

//----- Rol de Comodines
$r->addRoute('GET', '/recursos-humanos/rol-comodines', Route::auth(['RolComodinesController', 'index']));
$r->addRoute('GET', '/recursos-humanos/rol-comodines/{id:\d+}', Route::auth(['RolComodinesController', 'form']));
$r->addRoute('GET', '/recursos-humanos/rol-comodines/data', Route::auth(['RolComodinesController', 'getData']));
$r->addRoute('GET', '/recursos-humanos/rol-comodines/detail', Route::auth(['RolComodinesController', 'getDetail']));
$r->addRoute('POST', '/recursos-humanos/rol-comodines/add', Route::auth(['RolComodinesController', 'add']));
$r->addRoute('POST', '/recursos-humanos/rol-comodines/edit-assignment', Route::auth(['RolComodinesController', 'editAssignment']));
$r->addRoute('POST', '/recursos-humanos/rol-comodines/save-dates', Route::auth(['RolComodinesController', 'saveDates']));
$r->addRoute('POST', '/recursos-humanos/rol-comodines/finalize', Route::auth(['RolComodinesController', 'finalize']));
$r->addRoute('POST', '/recursos-humanos/rol-comodines/delete', Route::auth(['RolComodinesController', 'delete']));
$r->addRoute('GET', '/recursos-humanos/rol-comodines/pdf', Route::auth(['RolComodinesController', 'pdf']));
$r->addRoute('GET', '/recursos-humanos/rol-comodines/pdf/{id}', Route::auth(['RolComodinesController', 'pdf']));

//----- Bitácora RRHH
$r->addRoute('GET', '/recursos-humanos/bitacora-rrhh/formulario/{id:\d+}', Route::auth(['BitacoraRrhhController', 'editar']));
$r->addRoute('GET', '/recursos-humanos/bitacora-rrhh/{idYear:\d+}/{idMes:\d+}', Route::auth(['BitacoraRrhhController', 'index']));
$r->addRoute('GET', '/recursos-humanos/bitacora-rrhh/data', Route::auth(['BitacoraRrhhController', 'getData']));
$r->addRoute('GET', '/recursos-humanos/bitacora-rrhh/pendientes', Route::auth(['BitacoraRrhhController', 'getPendingCounts']));
$r->addRoute('POST', '/recursos-humanos/bitacora-rrhh/crear', Route::auth(['BitacoraRrhhController', 'crear']));
$r->addRoute('POST', '/recursos-humanos/bitacora-rrhh/finalizar', Route::auth(['BitacoraRrhhController', 'finalizar']));
$r->addRoute('POST', '/recursos-humanos/bitacora-rrhh/delete', Route::auth(['BitacoraRrhhController', 'delete']));
$r->addRoute('GET', '/recursos-humanos/bitacora-rrhh/comentarios', Route::auth(['BitacoraRrhhController', 'getComentarios']));
$r->addRoute('POST', '/recursos-humanos/bitacora-rrhh/add-comentario', Route::auth(['BitacoraRrhhController', 'addComentario']));
$r->addRoute('GET', '/recursos-humanos/bitacora-rrhh/documentos', Route::auth(['BitacoraRrhhController', 'getDocumentos']));
$r->addRoute('POST', '/recursos-humanos/bitacora-rrhh/add-documento', Route::auth(['BitacoraRrhhController', 'addDocumento']));
$r->addRoute('POST', '/recursos-humanos/bitacora-rrhh/delete-documento', Route::auth(['BitacoraRrhhController', 'deleteDocumento']));
$r->addRoute('GET', '/recursos-humanos/bitacora-rrhh/registros', Route::auth(['BitacoraRrhhController', 'getRegistros']));
$r->addRoute('POST', '/recursos-humanos/bitacora-rrhh/registrar-visualizacion', Route::auth(['BitacoraRrhhController', 'registrarVisualizacion']));

//----- Permisos (Recursos Humanos)
$r->addRoute('GET', '/recursos-humanos/permisos', Route::auth(['PermisosRrhhController', 'index']));
$r->addRoute('GET', '/recursos-humanos/permisos/data', Route::auth(['PermisosRrhhController', 'getData']));
$r->addRoute('GET', '/recursos-humanos/permisos/pendientes', Route::auth(['PermisosRrhhController', 'getPendingCounts']));
$r->addRoute('GET', '/recursos-humanos/permisos/detalle', Route::auth(['PermisosRrhhController', 'getDetalle']));
$r->addRoute('GET', '/recursos-humanos/permisos/firmas', Route::auth(['PermisosRrhhController', 'getFirmas']));
$r->addRoute('GET', '/recursos-humanos/permisos/personal', Route::auth(['PermisosRrhhController', 'getPersonal']));
$r->addRoute('GET', '/recursos-humanos/permisos-nuevo', Route::auth(['PermisosRrhhController', 'nuevo']));
$r->addRoute('GET', '/recursos-humanos/permisos-editar/{id:\d+}', Route::auth(['PermisosRrhhController', 'editar']));
$r->addRoute('GET', '/recursos-humanos/permisos/firmar/{id:\d+}', Route::auth(['PermisosRrhhController', 'firmarPage']));
$r->addRoute('POST', '/recursos-humanos/permisos/guardar', Route::auth(['PermisosRrhhController', 'guardar']));
$r->addRoute('POST', '/recursos-humanos/permisos/update', Route::auth(['PermisosRrhhController', 'update']));
$r->addRoute('POST', '/recursos-humanos/permisos/delete', Route::auth(['PermisosRrhhController', 'delete']));
$r->addRoute('POST', '/recursos-humanos/permisos/firma-quien-cubre', Route::auth(['PermisosRrhhController', 'firmaQuienCubre']));
$r->addRoute('POST', '/recursos-humanos/permisos/crear-token', Route::auth(['PermisosRrhhController', 'crearToken']));
$r->addRoute('POST', '/recursos-humanos/permisos/firmar', Route::auth(['PermisosRrhhController', 'firmar']));

$r->addRoute('GET', '/recursos-humanos/lista-negra', Route::auth(['ListaNegraController', 'index']));
$r->addRoute('GET', '/recursos-humanos/lista-negra/get-data', Route::auth(['ListaNegraController', 'getData']));
$r->addRoute('GET', '/recursos-humanos/lista-negra/get-personal', Route::auth(['ListaNegraController', 'getPersonal']));
$r->addRoute('POST', '/recursos-humanos/lista-negra/add', Route::auth(['ListaNegraController', 'add']));
$r->addRoute('POST', '/recursos-humanos/lista-negra/delete', Route::auth(['ListaNegraController', 'delete']));
$r->addRoute('GET', '/recursos-humanos/lista-negra/get-comentarios', Route::auth(['ListaNegraController', 'getComentarios']));
$r->addRoute('POST', '/recursos-humanos/lista-negra/add-comentario', Route::auth(['ListaNegraController', 'addComentario']));
$r->addRoute('GET', '/recursos-humanos/lista-negra/get-archivos', Route::auth(['ListaNegraController', 'getArchivos']));
$r->addRoute('POST', '/recursos-humanos/lista-negra/upload-archivo', Route::auth(['ListaNegraController', 'uploadArchivo']));
$r->addRoute('POST', '/recursos-humanos/lista-negra/delete-archivo', Route::auth(['ListaNegraController', 'deleteArchivo']));
$r->addRoute('GET', '/recursos-humanos/lista-negra/pdf', Route::auth(['ListaNegraController', 'pdf']));




//----- 3. Importacion
$r->addRoute('GET', '/importacion', Route::auth(['DptoOperativoController', 'importacionIndex']));

//----- Mediciones
$r->addRoute('GET', '/importacion/mediciones', Route::auth(['MedicionesController', 'index']));
$r->addRoute('GET', '/importacion/mediciones/data', Route::auth(['MedicionesController', 'getData']));
$r->addRoute('POST', '/importacion/mediciones/store', Route::auth(['MedicionesController', 'store']));
$r->addRoute('POST', '/importacion/mediciones/delete', Route::auth(['MedicionesController', 'delete']));

//----- Precios Diarios Combustible
$r->addRoute('GET', '/importacion/precios-diarios-combustible', Route::auth(['PreciosCombustibleController', 'index']));
$r->addRoute('GET', '/importacion/precios-diarios-combustible/data', Route::auth(['PreciosCombustibleController', 'getData']));
$r->addRoute('POST', '/importacion/precios-diarios-combustible/agregar', Route::auth(['PreciosCombustibleController', 'agregar']));
$r->addRoute('GET', '/importacion/precios-diarios-combustible/formulario/{id:\d+}', Route::auth(['PreciosCombustibleController', 'formulario']));
$r->addRoute('GET', '/importacion/precios-diarios-combustible-detalle/{id:\d+}', Route::auth(['PreciosCombustibleController', 'detalle']));
$r->addRoute('GET', '/importacion/precios-diarios-combustible/reporte/{id:\d+}', Route::auth(['PreciosCombustibleController', 'reporte']));
$r->addRoute('POST', '/importacion/precios-diarios-combustible/update', Route::auth(['PreciosCombustibleController', 'update']));
$r->addRoute('POST', '/importacion/precios-diarios-combustible/finalizar', Route::auth(['PreciosCombustibleController', 'finalizar']));
$r->addRoute('POST', '/importacion/precios-diarios-combustible/toggle-precio-bajo', Route::auth(['PreciosCombustibleController', 'togglePrecioBajo']));
$r->addRoute('GET', '/importacion/precios-diarios-combustible/{year}/{mes}', Route::auth(['PreciosCombustibleController', 'filtrarPorAnioMes']));

//----- Cuenta Litros
$r->addRoute('GET', '/importacion/cuenta-litros', Route::auth(['CuentaLitrosController', 'index']));
$r->addRoute('GET', '/importacion/cuenta-litros/data', Route::auth(['CuentaLitrosController', 'getData']));
$r->addRoute('GET', '/importacion/cuenta-litros-formato/{id:\d+}', Route::auth(['CuentaLitrosController', 'formato']));
$r->addRoute('GET', '/importacion/cuenta-litros-detalle/{id:\d+}', Route::auth(['CuentaLitrosController', 'detalle']));
$r->addRoute('GET', '/importacion/cuenta-litros/{year}/{mes}', Route::auth(['CuentaLitrosController', 'filtrarPorAnioMes']));
$r->addRoute('POST', '/importacion/cuenta-litros/crear', Route::auth(['CuentaLitrosController', 'crear']));
$r->addRoute('POST', '/importacion/cuenta-litros/agregar-detalle', Route::auth(['CuentaLitrosController', 'agregarDetalle']));
$r->addRoute('POST', '/importacion/cuenta-litros/editar-detalle', Route::auth(['CuentaLitrosController', 'editarDetalle']));
$r->addRoute('POST', '/importacion/cuenta-litros/eliminar-detalle', Route::auth(['CuentaLitrosController', 'eliminarDetalle']));
$r->addRoute('POST', '/importacion/cuenta-litros/finalizar', Route::auth(['CuentaLitrosController', 'finalizar']));
$r->addRoute('POST', '/importacion/cuenta-litros/habilitar', Route::auth(['CuentaLitrosController', 'habilitar']));
$r->addRoute('POST', '/importacion/cuenta-litros/eliminar', Route::auth(['CuentaLitrosController', 'eliminar']));
$r->addRoute('POST', '/importacion/cuenta-litros/editar-fecha', Route::auth(['CuentaLitrosController', 'editarFecha']));

//----- Pivoteo
$r->addRoute('GET', '/importacion/pivoteo', Route::auth(['PivoteoController', 'index']));
$r->addRoute('GET', '/importacion/pivoteo/data', Route::auth(['PivoteoController', 'getData']));
$r->addRoute('GET', '/importacion/pivoteo-editar/{id:\d+}', Route::auth(['PivoteoController', 'getEditar']));
$r->addRoute('GET', '/importacion/pivoteo-firma/{id:\d+}', Route::auth(['PivoteoController', 'firmarPage']));
$r->addRoute('POST', '/importacion/pivoteo/crear', Route::auth(['PivoteoController', 'crear']));
$r->addRoute('POST', '/importacion/pivoteo/agregar-detalle', Route::auth(['PivoteoController', 'agregarDetalle']));
$r->addRoute('POST', '/importacion/pivoteo/agregar-detalle-vacio', Route::auth(['PivoteoController', 'agregarDetalleVacio']));
$r->addRoute('POST', '/importacion/pivoteo/editar-detalle', Route::auth(['PivoteoController', 'editarDetalle']));
$r->addRoute('POST', '/importacion/pivoteo/editar-detalle-estacion', Route::auth(['PivoteoController', 'editarDetalleEstacion']));
$r->addRoute('POST', '/importacion/pivoteo/eliminar-detalle', Route::auth(['PivoteoController', 'eliminarDetalle']));
$r->addRoute('POST', '/importacion/pivoteo/finalizar', Route::auth(['PivoteoController', 'finalizar']));
$r->addRoute('POST', '/importacion/pivoteo/eliminar', Route::auth(['PivoteoController', 'eliminar']));
$r->addRoute('POST', '/importacion/pivoteo/editar-fecha', Route::auth(['PivoteoController', 'editarFecha']));
$r->addRoute('POST', '/importacion/pivoteo/token', Route::auth(['PivoteoController', 'generarToken']));
$r->addRoute('POST', '/importacion/pivoteo/firmar', Route::auth(['PivoteoController', 'firmar']));
$r->addRoute('POST', '/importacion/pivoteo/enviar-correo', Route::auth(['PivoteoController', 'enviarCorreo']));
$r->addRoute('GET', '/importacion/pivoteo/pdf/{id:\d+}', Route::auth(['PivoteoController', 'pdf']));
$r->addRoute('GET', '/importacion/pivoteo/{id:\d+}', Route::auth(['PivoteoController', 'editar']));

//----- Formato Descarga Merma
$r->addRoute('GET', '/importacion/formato-descarga-merma', Route::auth(['FormatoDescargaMermaController', 'index']));
$r->addRoute('GET', '/importacion/formato-descarga-merma/data', Route::auth(['FormatoDescargaMermaController', 'getData']));
$r->addRoute('GET', '/importacion/formato-descarga-merma-nuevo', Route::auth(['FormatoDescargaMermaController', 'nuevo']));
$r->addRoute('POST', '/importacion/formato-descarga-merma/store', Route::auth(['FormatoDescargaMermaController', 'store']));
$r->addRoute('GET', '/importacion/formato-descarga-merma-detalle/{id:\d+}', Route::auth(['FormatoDescargaMermaController', 'detalle']));
$r->addRoute('GET', '/importacion/formato-descarga-merma-editar/{id:\d+}', Route::auth(['FormatoDescargaMermaController', 'editar']));
$r->addRoute('POST', '/importacion/formato-descarga-merma/update', Route::auth(['FormatoDescargaMermaController', 'update']));
$r->addRoute('POST', '/importacion/formato-descarga-merma/delete', Route::auth(['FormatoDescargaMermaController', 'delete']));
$r->addRoute('GET', '/importacion/formato-descarga-merma/comentarios/{id:\d+}', Route::auth(['FormatoDescargaMermaController', 'comentarios']));
$r->addRoute('POST', '/importacion/formato-descarga-merma/agregar-comentario', Route::auth(['FormatoDescargaMermaController', 'agregarComentario']));
$r->addRoute('GET', '/importacion/formato-descarga-merma/pdf/{id:\d+}', Route::auth(['FormatoDescargaMermaController', 'pdf']));
$r->addRoute('GET', '/importacion/formato-descarga-merma/excel/{id:\d+}', Route::auth(['FormatoDescargaMermaController', 'excel']));
$r->addRoute('GET', '/importacion/formato-descarga-merma/excel-busqueda', Route::auth(['FormatoDescargaMermaController', 'excelBusqueda']));
$r->addRoute('GET', '/importacion/formato-descarga-merma/excel-general', Route::auth(['FormatoDescargaMermaController', 'excelGeneral']));
$r->addRoute('GET', '/importacion/formato-descarga-merma/{year}/{mes}', Route::auth(['FormatoDescargaMermaController', 'filtrarPorAnioMes']));

//----- Inventarios Diarios
$r->addRoute('GET', '/importacion/inventarios-diarios', Route::auth(['InventariosDiariosController', 'index']));
$r->addRoute('GET', '/importacion/inventarios-diarios-reporte/{id:\d+}', Route::auth(['InventariosDiariosController', 'reporte']));
$r->addRoute('POST', '/importacion/inventarios-diarios/crear', Route::auth(['InventariosDiariosController', 'crear']));
$r->addRoute('POST', '/importacion/inventarios-diarios/update', Route::auth(['InventariosDiariosController', 'update']));
$r->addRoute('POST', '/importacion/inventarios-diarios/agregar-sucursal', Route::auth(['InventariosDiariosController', 'agregarSucursal']));
$r->addRoute('POST', '/importacion/inventarios-diarios/eliminar-destino', Route::auth(['InventariosDiariosController', 'eliminarDestino']));
$r->addRoute('POST', '/importacion/inventarios-diarios/finalizar', Route::auth(['InventariosDiariosController', 'finalizar']));
$r->addRoute('POST', '/importacion/inventarios-diarios/eliminar', Route::auth(['InventariosDiariosController', 'eliminar']));
$r->addRoute('GET', '/importacion/inventarios-diarios/{year:\d+}/{mes:\d+}', Route::auth(['InventariosDiariosController', 'filtrarPorAnioMes']));

//----- Bitácora Aditivo (entrada Importación)
$r->addRoute('GET', '/importacion/bitacora-aditivo', Route::auth(['AditivoController', 'index']));
$r->addRoute('GET', '/importacion/bitacora-aditivo/datatable', Route::auth(['AditivoController', 'datatableAditivo']));
$r->addRoute('GET', '/importacion/bitacora-aditivo/reporte', Route::auth(['AditivoController', 'reporte']));
$r->addRoute('GET', '/importacion/bitacora-aditivo/inventario', Route::auth(['AditivoController', 'inventario']));
$r->addRoute('GET', '/importacion/bitacora-aditivo/resumen', Route::auth(['AditivoController', 'resumen']));
$r->addRoute('GET', '/importacion/bitacora-aditivo/resumen/datatable', Route::auth(['AditivoController', 'datatableResumen']));
$r->addRoute('GET', '/importacion/bitacora-aditivo/resumen/pdf', Route::auth(['AditivoController', 'resumenPdf']));
$r->addRoute('GET', '/importacion/bitacora-aditivo/totalInventario', Route::auth(['AditivoController', 'totalInventario']));
$r->addRoute('POST', '/importacion/bitacora-aditivo/create', Route::auth(['AditivoController', 'createAditivo']));
$r->addRoute('POST', '/importacion/bitacora-aditivo/delete', Route::auth(['AditivoController', 'deleteAditivo']));
$r->addRoute('POST', '/importacion/bitacora-aditivo/update', Route::auth(['AditivoController', 'updateAditivo']));
$r->addRoute('GET', '/importacion/bitacora-aditivo/datatable-inventario', Route::auth(['AditivoController', 'datatableInventario']));
$r->addRoute('POST', '/importacion/bitacora-aditivo/create-inventario', Route::auth(['AditivoController', 'createInventario']));
$r->addRoute('GET', '/importacion/bitacora-aditivo/datatable-reporte', Route::auth(['AditivoController', 'datatableReporte']));
$r->addRoute('POST', '/importacion/bitacora-aditivo/create-reporte', Route::auth(['AditivoController', 'createReporte']));
$r->addRoute('POST', '/importacion/bitacora-aditivo/delete-reporte', Route::auth(['AditivoController', 'deleteReporte']));

//----- Análisis de Compra
$r->addRoute('GET', '/importacion/analisis-compra', Route::auth(['AnalisisCompraImportacionController', 'index']));
$r->addRoute('GET', '/importacion/analisis-compra/data', Route::auth(['AnalisisCompraImportacionController', 'getData']));
$r->addRoute('POST', '/importacion/analisis-compra/update', Route::auth(['AnalisisCompraImportacionController', 'update']));
$r->addRoute('GET', '/importacion/analisis-compra/{year:\d+}/{mes:\d+}', Route::auth(['AnalisisCompraImportacionController', 'index']));

//----- 4. Almacen
$r->addRoute('GET', '/almacen', Route::auth(['DptoOperativoController', 'almacenIndex']));

$r->addRoute('GET', '/almacen/mantenimiento', Route::auth(['DptoOperativoController', 'almacenMantenimientoIndex']));

// --- PEDIDO DE MATERIALES (Orden de Mantenimiento legacy) ---
$r->addRoute('GET', '/almacen/orden-mantenimiento-firma/{id:\\d+}', Route::auth(['OrdenMantenimientoController', 'signPage']));
$r->addRoute('GET', '/almacen/orden-mantenimiento', Route::auth(['OrdenMantenimientoController', 'redirectToPeriod']));
$r->addRoute('GET', '/almacen/orden-mantenimiento/{idYear:\\d+}/{idMes:\\d+}', Route::auth(['OrdenMantenimientoController', 'period']));
$r->addRoute('GET', '/almacen/orden-mantenimiento/{id:\d+}', Route::auth(['OrdenMantenimientoController', 'index']));
$r->addRoute('GET', '/almacen/orden-mantenimiento/{id:\d+}/pdf', Route::auth(['OrdenMantenimientoController', 'pdf']));
$r->addRoute('GET', '/almacen/orden-mantenimiento/{id:\d+}/excel', Route::auth(['OrdenMantenimientoController', 'excel']));
$r->addRoute('GET', '/almacen/orden-mantenimiento/data/{idYear:\\d+}/{idMes:\\d+}', Route::auth(['OrdenMantenimientoController', 'data']));
$r->addRoute('GET', '/almacen/orden-mantenimiento/data', Route::auth(['OrdenMantenimientoController', 'dataCurrentPeriod']));
$r->addRoute('POST', '/almacen/orden-mantenimiento/crear', Route::auth(['OrdenMantenimientoController', 'create']));
$r->addRoute('POST', '/almacen/orden-mantenimiento/detalle', Route::auth(['OrdenMantenimientoController', 'detail']));
$r->addRoute('POST', '/almacen/orden-mantenimiento/editar', Route::auth(['OrdenMantenimientoController', 'update']));
$r->addRoute('POST', '/almacen/orden-mantenimiento/comentarios', Route::auth(['OrdenMantenimientoController', 'comments']));
$r->addRoute('POST', '/almacen/orden-mantenimiento/comentarios/guardar', Route::auth(['OrdenMantenimientoController', 'addComment']));
$r->addRoute('POST', '/almacen/orden-mantenimiento/areas/actualizar', Route::auth(['OrdenMantenimientoController', 'toggleArea']));
$r->addRoute('POST', '/almacen/orden-mantenimiento/areas/agregar', Route::auth(['OrdenMantenimientoController', 'addArea']));
$r->addRoute('POST', '/almacen/orden-mantenimiento/areas/subareas/actualizar', Route::auth(['OrdenMantenimientoController', 'toggleSubarea']));
$r->addRoute('POST', '/almacen/orden-mantenimiento/refacciones', Route::auth(['OrdenMantenimientoController', 'refacciones']));
$r->addRoute('POST', '/almacen/orden-mantenimiento/refacciones/agregar', Route::auth(['OrdenMantenimientoController', 'addMaterial']));
$r->addRoute('POST', '/almacen/orden-mantenimiento/refacciones/eliminar', Route::auth(['OrdenMantenimientoController', 'deleteMaterial']));
$r->addRoute('POST', '/almacen/orden-mantenimiento/archivos', Route::auth(['OrdenMantenimientoController', 'files']));
$r->addRoute('POST', '/almacen/orden-mantenimiento/instalacion/agregar', Route::auth(['OrdenMantenimientoController', 'storeInstallation']));
$r->addRoute('POST', '/almacen/orden-mantenimiento/instalacion/eliminar', Route::auth(['OrdenMantenimientoController', 'deleteInstallation']));
$r->addRoute('POST', '/almacen/orden-mantenimiento/evidencias/agregar', Route::auth(['OrdenMantenimientoController', 'storeEvidence']));
$r->addRoute('POST', '/almacen/orden-mantenimiento/evidencias/eliminar', Route::auth(['OrdenMantenimientoController', 'deleteEvidence']));
$r->addRoute('POST', '/almacen/orden-mantenimiento/causas/agregar', Route::auth(['OrdenMantenimientoController', 'addCause']));
$r->addRoute('POST', '/almacen/orden-mantenimiento/causas/eliminar', Route::auth(['OrdenMantenimientoController', 'deleteCause']));
$r->addRoute('POST', '/almacen/orden-mantenimiento/finalizar', Route::auth(['OrdenMantenimientoController', 'finalize']));
$r->addRoute('POST', '/almacen/orden-mantenimiento/firma/token', Route::auth(['OrdenMantenimientoController', 'createSignatureToken']));
$r->addRoute('POST', '/almacen/orden-mantenimiento/firma/confirmar', Route::auth(['OrdenMantenimientoController', 'sign']));
$r->addRoute('POST', '/almacen/orden-mantenimiento/eliminar', Route::auth(['OrdenMantenimientoController', 'destroy']));

// --- MANTENIMIENTO PREVENTIVO ---
$r->addRoute('GET', '/almacen/mantenimiento-preventivo', Route::auth(['AlmacenMantenimientoPreventivoController', 'index']));
$r->addRoute('GET', '/almacen/mantenimiento-preventivo/{idYear:\d+}', Route::auth(['AlmacenMantenimientoPreventivoController', 'index']));
$r->addRoute('GET', '/almacen/mantenimiento-preventivo/calendario', Route::auth(['AlmacenMantenimientoPreventivoController', 'calendario']));
$r->addRoute('GET', '/almacen/mantenimiento-preventivo/calendario/eventos', Route::auth(['AlmacenMantenimientoPreventivoController', 'calendarioEventos']));
$r->addRoute('GET', '/almacen/mantenimiento-preventivo/calendario/dia', Route::auth(['AlmacenMantenimientoPreventivoController', 'calendarioDia']));
$r->addRoute('GET', '/almacen/mantenimiento-preventivo/data/{idYear:\d+}', Route::auth(['AlmacenMantenimientoPreventivoController', 'data']));
$r->addRoute('POST', '/almacen/mantenimiento-preventivo/data/{idYear:\d+}', Route::auth(['AlmacenMantenimientoPreventivoController', 'data']));
$r->addRoute('POST', '/almacen/mantenimiento-preventivo/store', Route::auth(['AlmacenMantenimientoPreventivoController', 'store']));
$r->addRoute('POST', '/almacen/mantenimiento-preventivo/detalle', Route::auth(['AlmacenMantenimientoPreventivoController', 'detalle']));
$r->addRoute('POST', '/almacen/mantenimiento-preventivo/update', Route::auth(['AlmacenMantenimientoPreventivoController', 'update']));
$r->addRoute('POST', '/almacen/mantenimiento-preventivo/destroy', Route::auth(['AlmacenMantenimientoPreventivoController', 'destroy']));
$r->addRoute('POST', '/almacen/mantenimiento-preventivo/actualizar-status', Route::auth(['AlmacenMantenimientoPreventivoController', 'actualizarStatus']));
$r->addRoute('POST', '/almacen/mantenimiento-preventivo/encargados', Route::auth(['AlmacenMantenimientoPreventivoController', 'encargados']));
$r->addRoute('POST', '/almacen/mantenimiento-preventivo/tipos', Route::auth(['AlmacenMantenimientoPreventivoController', 'tipos']));
$r->addRoute('POST', '/almacen/mantenimiento-preventivo/archivo-prueba/data/{idYear:\d+}', Route::auth(['AlmacenMantenimientoPreventivoController', 'dataArchivosPrueba']));
$r->addRoute('POST', '/almacen/mantenimiento-preventivo/archivo-prueba/{idYear:\d+}', Route::auth(['AlmacenMantenimientoPreventivoController', 'guardarArchivoPrueba']));
$r->addRoute('POST', '/almacen/mantenimiento-preventivo/archivo-prueba/eliminar', Route::auth(['AlmacenMantenimientoPreventivoController', 'eliminarArchivoPrueba']));



// --- TERMINALES PUNTO DE VENTA ---
$r->addRoute('GET', '/almacen/terminales-punto-venta', Route::auth(['AlmacenTerminalesPuntoVentaController', 'index']));
$r->addRoute('GET', '/almacen/terminales-punto-venta/data', Route::auth(['AlmacenTerminalesPuntoVentaController', 'data']));
$r->addRoute('POST', '/almacen/terminales-punto-venta/data', Route::auth(['AlmacenTerminalesPuntoVentaController', 'data']));
$r->addRoute('POST', '/almacen/terminales-punto-venta/store', Route::auth(['AlmacenTerminalesPuntoVentaController', 'store']));
$r->addRoute('POST', '/almacen/terminales-punto-venta/update', Route::auth(['AlmacenTerminalesPuntoVentaController', 'update']));
$r->addRoute('POST', '/almacen/terminales-punto-venta/detalle', Route::auth(['AlmacenTerminalesPuntoVentaController', 'detalle']));
$r->addRoute('POST', '/almacen/terminales-punto-venta/destroy', Route::auth(['AlmacenTerminalesPuntoVentaController', 'destroy']));

// --- FALLAS DE TERMINALES PUNTO DE VENTA ---
// El id de la terminal viaja en la ruta, igual que el resto del módulo.
$r->addRoute('GET', '/almacen/terminales-punto-venta-fallas', Route::auth(['AlmacenTerminalesPuntoVentaFallasController', 'index']));
$r->addRoute('GET', '/almacen/terminales-punto-venta-fallas/{id:\d+}', Route::auth(['AlmacenTerminalesPuntoVentaFallasController', 'terminal']));
$r->addRoute('GET', '/almacen/terminales-punto-venta-fallas/data', Route::auth(['AlmacenTerminalesPuntoVentaFallasController', 'data']));
$r->addRoute('POST', '/almacen/terminales-punto-venta-fallas/data', Route::auth(['AlmacenTerminalesPuntoVentaFallasController', 'data']));
$r->addRoute('POST', '/almacen/terminales-punto-venta-fallas/detalle', Route::auth(['AlmacenTerminalesPuntoVentaFallasController', 'detalle']));
$r->addRoute('POST', '/almacen/terminales-punto-venta-fallas/store', Route::auth(['AlmacenTerminalesPuntoVentaFallasController', 'store']));
$r->addRoute('POST', '/almacen/terminales-punto-venta-fallas/update', Route::auth(['AlmacenTerminalesPuntoVentaFallasController', 'update']));
$r->addRoute('POST', '/almacen/terminales-punto-venta-fallas/finalizar', Route::auth(['AlmacenTerminalesPuntoVentaFallasController', 'finalizar']));
$r->addRoute('POST', '/almacen/terminales-punto-venta-fallas/destroy', Route::auth(['AlmacenTerminalesPuntoVentaFallasController', 'destroy']));
$r->addRoute('POST', '/almacen/terminales-punto-venta-fallas/documentacion', Route::auth(['AlmacenTerminalesPuntoVentaFallasController', 'documentacion']));
$r->addRoute('POST', '/almacen/terminales-punto-venta-fallas/anexos', Route::auth(['AlmacenTerminalesPuntoVentaFallasController', 'anexos']));
$r->addRoute('POST', '/almacen/terminales-punto-venta-fallas/anexos/guardar', Route::auth(['AlmacenTerminalesPuntoVentaFallasController', 'storeAnexo']));
$r->addRoute('POST', '/almacen/terminales-punto-venta-fallas/anexos/eliminar', Route::auth(['AlmacenTerminalesPuntoVentaFallasController', 'destroyAnexo']));
$r->addRoute('POST', '/almacen/terminales-punto-venta-fallas/comentarios', Route::auth(['AlmacenTerminalesPuntoVentaFallasController', 'comentarios']));
$r->addRoute('POST', '/almacen/terminales-punto-venta-fallas/comentarios/guardar', Route::auth(['AlmacenTerminalesPuntoVentaFallasController', 'storeComentario']));

$r->addRoute('GET', '/almacen/orden-compra/{idYear:\d+}/{idMes:\d+}', Route::auth(['OrdenCompraController', 'index']));
$r->addRoute('POST', '/almacen/orden-compra/data/{idYear:\d+}/{idMes:\d+}', Route::auth(['OrdenCompraController', 'data']));
$r->addRoute('POST', '/almacen/orden-compra/crear/{idYear:\d+}/{idMes:\d+}', Route::auth(['OrdenCompraController', 'crearOrden']));
$r->addRoute('GET', '/almacen/orden-compra-formulario/{id:\d+}', Route::auth(['OrdenCompraController', 'formulario']));
$r->addRoute('GET', '/almacen/orden-compra-detalle/{id:\d+}', Route::auth(['OrdenCompraController', 'detalle']));
$r->addRoute('GET', '/almacen/orden-compra-firmar/{id:\d+}', Route::auth(['OrdenCompraController', 'firmarView']));
$r->addRoute('POST', '/almacen/orden-compra/guardar-estacion', Route::auth(['OrdenCompraController', 'guardarEstacion']));
$r->addRoute('POST', '/almacen/orden-compra/editar-formato', Route::auth(['OrdenCompraController', 'editarFormato']));
$r->addRoute('POST', '/almacen/orden-compra/finalizar-pad', Route::auth(['OrdenCompraController', 'finalizarPad']));
$r->addRoute('POST', '/almacen/orden-compra/crear-token', Route::auth(['OrdenCompraController', 'crearToken']));
$r->addRoute('POST', '/almacen/orden-compra/firmar-token', Route::auth(['OrdenCompraController', 'firmarToken']));
$r->addRoute('POST', '/almacen/orden-compra/eliminar', Route::auth(['OrdenCompraController', 'destroy']));
$r->addRoute('POST', '/almacen/orden-compra/agregar-proveedor', Route::auth(['OrdenCompraController', 'agregarProveedor']));
$r->addRoute('POST', '/almacen/orden-compra/editar-proveedor', Route::auth(['OrdenCompraController', 'editarProveedor']));
$r->addRoute('POST', '/almacen/orden-compra/eliminar-proveedor', Route::auth(['OrdenCompraController', 'eliminarProveedor']));
$r->addRoute('POST', '/almacen/orden-compra/seleccionar-proveedor', Route::auth(['OrdenCompraController', 'seleccionarProveedor']));
$r->addRoute('POST', '/almacen/orden-compra/actualizar-costos-proveedor', Route::auth(['OrdenCompraController', 'actualizarCostosProveedor']));
$r->addRoute('GET', '/almacen/orden-compra/detalle-data/{id:\d+}', Route::auth(['OrdenCompraController', 'getDetalleData']));
$r->addRoute('POST', '/almacen/orden-compra/agregar-articulo', Route::auth(['OrdenCompraController', 'agregarArticulo']));
$r->addRoute('POST', '/almacen/orden-compra/eliminar-articulo', Route::auth(['OrdenCompraController', 'eliminarArticulo']));
$r->addRoute('POST', '/almacen/orden-compra/agregar-refacturacion', Route::auth(['OrdenCompraController', 'agregarRefacturacion']));
$r->addRoute('POST', '/almacen/orden-compra/eliminar-refacturacion', Route::auth(['OrdenCompraController', 'eliminarRefacturacion']));
$r->addRoute('GET', '/almacen/proveedores', Route::auth(['ProveedoresController', 'index']));
$r->addRoute('POST', '/almacen/proveedores/data', Route::auth(['ProveedoresController', 'data']));
$r->addRoute('GET', '/almacen/proveedores-nuevo', Route::auth(['ProveedoresController', 'crear']));
$r->addRoute('POST', '/almacen/proveedores/guardar', Route::auth(['ProveedoresController', 'store']));
$r->addRoute('GET', '/almacen/proveedores-editar/{id:\d+}', Route::auth(['ProveedoresController', 'editar']));
$r->addRoute('POST', '/almacen/proveedores/editar-guardar/{id:\d+}', Route::auth(['ProveedoresController', 'update']));
$r->addRoute('POST', '/almacen/proveedores/detalle', Route::auth(['ProveedoresController', 'detalle']));
$r->addRoute('POST', '/almacen/proveedores/actualizar-archivo', Route::auth(['ProveedoresController', 'actualizarArchivo']));
$r->addRoute('POST', '/almacen/proveedores/eliminar', Route::auth(['ProveedoresController', 'destroy']));

$r->addRoute('GET', '/almacen/orden-compra-descargar-pdf/{id:\d+}', Route::auth(['OrdenCompraController', 'downloadPdf']));
$r->addRoute('GET', '/almacen/calibracion-dispensarios', Route::auth(['AlmacenCalibracionDispensarioController', 'index']));
$r->addRoute('GET', '/almacen/calibracion-dispensarios/data', Route::auth(['AlmacenCalibracionDispensarioController', 'data']));
$r->addRoute('POST', '/almacen/calibracion-dispensarios/data', Route::auth(['AlmacenCalibracionDispensarioController', 'data']));
$r->addRoute('POST', '/almacen/calibracion-dispensarios/guardar', Route::auth(['AlmacenCalibracionDispensarioController', 'store']));
$r->addRoute('POST', '/almacen/calibracion-dispensarios/detalle', Route::auth(['AlmacenCalibracionDispensarioController', 'detalle']));
$r->addRoute('POST', '/almacen/calibracion-dispensarios/editar', Route::auth(['AlmacenCalibracionDispensarioController', 'update']));
$r->addRoute('POST', '/almacen/calibracion-dispensarios/eliminar', Route::auth(['AlmacenCalibracionDispensarioController', 'destroy']));

// --- MEDICIÓN NIVEL DE EXPLOSIVIDAD ---
$r->addRoute('GET', '/almacen/medicion-nivel-explosividad', Route::auth(['AlmacenMedicionNivelExplosividadController', 'index']));
$r->addRoute('GET', '/almacen/medicion-nivel-explosividad/data', Route::auth(['AlmacenMedicionNivelExplosividadController', 'data']));
$r->addRoute('POST', '/almacen/medicion-nivel-explosividad/data', Route::auth(['AlmacenMedicionNivelExplosividadController', 'data']));
$r->addRoute('GET', '/almacen/medicion-nivel-explosividad/nuevo', Route::auth(['AlmacenMedicionNivelExplosividadController', 'crear']));
$r->addRoute('GET', '/almacen/medicion-nivel-explosividad-formulario/{id:\d+}', Route::auth(['AlmacenMedicionNivelExplosividadController', 'editar']));
$r->addRoute('GET', '/almacen/medicion-nivel-explosividad-detalle/{id:\d+}', Route::auth(['AlmacenMedicionNivelExplosividadController', 'detalle']));
$r->addRoute('POST', '/almacen/medicion-nivel-explosividad/guardar', Route::auth(['AlmacenMedicionNivelExplosividadController', 'store']));
$r->addRoute('POST', '/almacen/medicion-nivel-explosividad/eliminar', Route::auth(['AlmacenMedicionNivelExplosividadController', 'destroy']));
$r->addRoute('POST', '/almacen/medicion-nivel-explosividad/pozo/guardar', Route::auth(['AlmacenMedicionNivelExplosividadController', 'agregarPozo']));
$r->addRoute('POST', '/almacen/medicion-nivel-explosividad/pozo/eliminar', Route::auth(['AlmacenMedicionNivelExplosividadController', 'eliminarPozo']));

// --- MAQUINARIA Y EQUIPOS ---
$r->addRoute('GET', '/almacen/refacciones', Route::auth(['RefaccionesController', 'index']));
$r->addRoute('GET', '/almacen/refacciones/salidas-pdf/{id:\d+}', Route::auth(['RefaccionesController', 'descargarSalidaPdf']));
$r->addRoute('GET', '/almacen/refacciones/salidas-formulario/nueva/{id:\d+}', Route::auth(['RefaccionesController', 'nuevaSalidaFormulario']));
$r->addRoute('GET', '/almacen/refacciones/salidas-formulario/{id:\d+}', Route::auth(['RefaccionesController', 'salidaFormulario']));
$r->addRoute('GET', '/almacen/refacciones/salidas-firma/{id:\d+}', Route::auth(['RefaccionesController', 'salidaFirma']));
$r->addRoute('GET', '/almacen/refacciones/solicitud-calcomanias-firma/{id:\d+}', Route::auth(['RefaccionesController', 'solicitudCalcomaniasFirma']));
$r->addRoute('GET', '/almacen/refacciones/solicitud-calcomanias/pdf/{id:\d+}', Route::auth(['RefaccionesController', 'descargarSolicitudCalcomaniasPdf']));
$r->addRoute('GET', '/almacen/refacciones/solicitud-calcomanias/detalle', Route::auth(['RefaccionesController', 'detalleSolicitudCalcomanias']));
$r->addRoute('GET', '/almacen/refacciones/solicitud-calcomanias/{id:\d+}', Route::auth(['RefaccionesController', 'solicitudCalcomanias']));
$r->addRoute('GET', '/almacen/refacciones/{section:[a-z-]+}', Route::auth(['RefaccionesController', 'section']));
$r->addRoute('POST', '/almacen/refacciones/contexto', Route::auth(['RefaccionesController', 'setContext']));
$r->addRoute('POST', '/almacen/refacciones/solicitud-calcomanias/guardar', Route::auth(['RefaccionesController', 'guardarSolicitudCalcomanias']));
$r->addRoute('POST', '/almacen/refacciones/solicitud-calcomanias/eliminar', Route::auth(['RefaccionesController', 'eliminarSolicitudCalcomanias']));
$r->addRoute('POST', '/almacen/refacciones/solicitud-calcomanias/agregar-calcomania', Route::auth(['RefaccionesController', 'agregarCalcomaniaSolicitud']));
$r->addRoute('POST', '/almacen/refacciones/solicitud-calcomanias/eliminar-calcomania', Route::auth(['RefaccionesController', 'eliminarCalcomaniaSolicitud']));
$r->addRoute('POST', '/almacen/refacciones/solicitud-calcomanias/observaciones', Route::auth(['RefaccionesController', 'actualizarObservacionesSolicitudCalcomanias']));
$r->addRoute('POST', '/almacen/refacciones/solicitud-calcomanias/firmar-encargado', Route::auth(['RefaccionesController', 'firmarSolicitudCalcomaniasEncargado']));
$r->addRoute('POST', '/almacen/refacciones/solicitud-calcomanias/firmar-autorizacion', Route::auth(['RefaccionesController', 'firmarSolicitudCalcomaniasAutorizacion']));
$r->addRoute('POST', '/almacen/refacciones/solicitud-calcomanias/crear-token-autorizacion', Route::auth(['RefaccionesController', 'crearTokenSolicitudCalcomaniasAutorizacion']));
$r->addRoute('POST', '/almacen/refacciones/reportes/consultar', Route::auth(['RefaccionesController', 'consultarReporte']));
$r->addRoute('POST', '/almacen/refacciones/reportes/enviar-correo', Route::auth(['RefaccionesController', 'enviarReporteCorreo']));
$r->addRoute('POST', '/almacen/refacciones/productos/guardar', Route::auth(['RefaccionesController', 'storeProduct']));
$r->addRoute('GET', '/almacen/refacciones/productos/precios/{id:\\d+}', Route::auth(['RefaccionesController', 'priceHistory']));
$r->addRoute('POST', '/almacen/refacciones/productos/actualizar', Route::auth(['RefaccionesController', 'updateProduct']));
$r->addRoute('POST', '/almacen/refacciones/productos/eliminar', Route::auth(['RefaccionesController', 'deleteProduct']));
$r->addRoute('POST', '/almacen/refacciones/movimientos/guardar', Route::auth(['RefaccionesController', 'storeMovement']));
$r->addRoute('POST', '/almacen/refacciones/salidas/guardar', Route::auth(['RefaccionesController', 'storeSalida']));
$r->addRoute('POST', '/almacen/refacciones/salidas/actualizar-pendiente', Route::auth(['RefaccionesController', 'actualizarSalidaPendiente']));
$r->addRoute('POST', '/almacen/refacciones/salidas/firmar', Route::auth(['RefaccionesController', 'firmarSalida']));
$r->addRoute('POST', '/almacen/refacciones/salidas/retorno', Route::auth(['RefaccionesController', 'actualizarRetornoSalida']));
$r->addRoute('POST', '/almacen/refacciones/salidas/procesar-retornos', Route::auth(['RefaccionesController', 'procesarRetornosVencidos']));
$r->addRoute('POST', '/almacen/refacciones/salidas/eliminar', Route::auth(['RefaccionesController', 'eliminarSalida']));
$r->addRoute('POST', '/almacen/refacciones/movimientos/actualizar-entrada', Route::auth(['RefaccionesController', 'updateEntry']));
$r->addRoute('POST', '/almacen/refacciones/movimientos/eliminar-entrada', Route::auth(['RefaccionesController', 'deleteEntry']));
$r->addRoute('POST', '/almacen/refacciones/calendario/guardar', Route::auth(['RefaccionesController', 'storeEvent']));
$r->addRoute('GET', '/almacen/refacciones/calendario/dia', Route::auth(['RefaccionesController', 'calendarioDia']));
$r->addRoute('GET', '/almacen/refacciones/calendario/detalle', Route::auth(['RefaccionesController', 'detalleCalendario']));
$r->addRoute('POST', '/almacen/refacciones/calendario/estado', Route::auth(['RefaccionesController', 'actualizarEstadoCalendario']));
$r->addRoute('POST', '/almacen/refacciones/calendario/recordatorios', Route::auth(['RefaccionesController', 'enviarRecordatoriosCalendario']));

$r->addRoute('GET', '/almacen/maquinaria-equipos', Route::auth(['AlmacenMaquinariaEquiposController', 'index']));
$r->addRoute('GET', '/almacen/maquinaria-equipos/data', Route::auth(['AlmacenMaquinariaEquiposController', 'data']));
$r->addRoute('POST', '/almacen/maquinaria-equipos/data', Route::auth(['AlmacenMaquinariaEquiposController', 'data']));
$r->addRoute('POST', '/almacen/maquinaria-equipos/guardar', Route::auth(['AlmacenMaquinariaEquiposController', 'store']));
$r->addRoute('POST', '/almacen/maquinaria-equipos/detalle', Route::auth(['AlmacenMaquinariaEquiposController', 'detalle']));
$r->addRoute('POST', '/almacen/maquinaria-equipos/editar', Route::auth(['AlmacenMaquinariaEquiposController', 'update']));
$r->addRoute('POST', '/almacen/maquinaria-equipos/eliminar', Route::auth(['AlmacenMaquinariaEquiposController', 'destroy']));
$r->addRoute('POST', '/almacen/maquinaria-equipos/comentarios', Route::auth(['AlmacenMaquinariaEquiposController', 'comentarios']));
$r->addRoute('POST', '/almacen/maquinaria-equipos/comentario-store', Route::auth(['AlmacenMaquinariaEquiposController', 'comentarioStore']));

// --- MAQUINARIA Y EQUIPOS - BITÁCORA ---
// Calendario + registros del día; cada acción del flujo tiene su propia
// pantalla (nuevo / detalle / editar / mantenimiento / firma), igual que el legacy.
$r->addRoute('GET', '/almacen/maquinaria-equipos-bitacora/{idEquipo:\d+}', Route::auth(['AlmacenMaquinariaEquiposBitacoraController', 'index']));
$r->addRoute('GET', '/almacen/maquinaria-equipos-bitacora-nuevo/{idEquipo:\d+}', Route::auth(['AlmacenMaquinariaEquiposBitacoraController', 'nuevoPage']));
$r->addRoute('GET', '/almacen/maquinaria-equipos-bitacora-detalle/{idOcurrencia:\d+}', Route::auth(['AlmacenMaquinariaEquiposBitacoraController', 'detallePage']));
$r->addRoute('GET', '/almacen/maquinaria-equipos-bitacora-mantenimiento/{idOcurrencia:\d+}', Route::auth(['AlmacenMaquinariaEquiposBitacoraController', 'mantenimientoPage']));
$r->addRoute('GET', '/almacen/maquinaria-equipos-bitacora-firma/{idOcurrencia:\d+}', Route::auth(['AlmacenMaquinariaEquiposBitacoraController', 'firmaPage']));

// Lectura (calendario + listado del día + detalle)
$r->addRoute('POST', '/almacen/maquinaria-equipos-bitacora/calendario', Route::auth(['AlmacenMaquinariaEquiposBitacoraController', 'calendario']));
$r->addRoute('POST', '/almacen/maquinaria-equipos-bitacora/actividades', Route::auth(['AlmacenMaquinariaEquiposBitacoraController', 'actividades']));
$r->addRoute('POST', '/almacen/maquinaria-equipos-bitacora/detalle', Route::auth(['AlmacenMaquinariaEquiposBitacoraController', 'detalleRegistro']));
$r->addRoute('POST', '/almacen/maquinaria-equipos-bitacora/checklist-preview', Route::auth(['AlmacenMaquinariaEquiposBitacoraController', 'checklistPreview']));

// Mantenimiento
$r->addRoute('POST', '/almacen/maquinaria-equipos-bitacora/crear', Route::auth(['AlmacenMaquinariaEquiposBitacoraController', 'crearMantenimiento']));
$r->addRoute('POST', '/almacen/maquinaria-equipos-bitacora/editar-costo', Route::auth(['AlmacenMaquinariaEquiposBitacoraController', 'editarCosto']));
$r->addRoute('POST', '/almacen/maquinaria-equipos-bitacora/completar', Route::auth(['AlmacenMaquinariaEquiposBitacoraController', 'completar']));
$r->addRoute('POST', '/almacen/maquinaria-equipos-bitacora/estatus', Route::auth(['AlmacenMaquinariaEquiposBitacoraController', 'actualizarEstatus']));
$r->addRoute('POST', '/almacen/maquinaria-equipos-bitacora/eliminar-registro', Route::auth(['AlmacenMaquinariaEquiposBitacoraController', 'eliminarRegistro']));
$r->addRoute('POST', '/almacen/maquinaria-equipos-bitacora/eliminar-mantenimiento', Route::auth(['AlmacenMaquinariaEquiposBitacoraController', 'eliminarMantenimiento']));

// Checklist
$r->addRoute('POST', '/almacen/maquinaria-equipos-bitacora/actividad/guardar', Route::auth(['AlmacenMaquinariaEquiposBitacoraController', 'guardarActividad']));

// Firmas (A dibujo, B dibujo/token, C token)
$r->addRoute('POST', '/almacen/maquinaria-equipos-bitacora/firmar-elaboro', Route::auth(['AlmacenMaquinariaEquiposBitacoraController', 'firmarElaboro']));
$r->addRoute('POST', '/almacen/maquinaria-equipos-bitacora/firmar-vobo', Route::auth(['AlmacenMaquinariaEquiposBitacoraController', 'firmarVoboSignature']));
$r->addRoute('POST', '/almacen/maquinaria-equipos-bitacora/token/solicitar', Route::auth(['AlmacenMaquinariaEquiposBitacoraController', 'solicitarToken']));
$r->addRoute('POST', '/almacen/maquinaria-equipos-bitacora/token/validar', Route::auth(['AlmacenMaquinariaEquiposBitacoraController', 'validarToken']));

// Evidencias
$r->addRoute('POST', '/almacen/maquinaria-equipos-bitacora/evidencias/subir', Route::auth(['AlmacenMaquinariaEquiposBitacoraController', 'evidenciaSubir']));
$r->addRoute('POST', '/almacen/maquinaria-equipos-bitacora/evidencias/eliminar', Route::auth(['AlmacenMaquinariaEquiposBitacoraController', 'evidenciaEliminar']));

// Comentarios
$r->addRoute('POST', '/almacen/maquinaria-equipos-bitacora/comentarios', Route::auth(['AlmacenMaquinariaEquiposBitacoraController', 'comentarios']));
$r->addRoute('POST', '/almacen/maquinaria-equipos-bitacora/comentarios/agregar', Route::auth(['AlmacenMaquinariaEquiposBitacoraController', 'comentarioAgregar']));

// PDFs
$r->addRoute('GET', '/almacen/maquinaria-equipos-bitacora/pdf/registro/{id:\d+}', Route::auth(['AlmacenMaquinariaEquiposBitacoraPdfController', 'indexRegistro']));
$r->addRoute('GET', '/almacen/maquinaria-equipos-bitacora/pdf/general/{id:\d+}', Route::auth(['AlmacenMaquinariaEquiposBitacoraPdfController', 'general']));
//----- 5. Comercializadora
$r->addRoute('GET', '/comercializadora', Route::auth(['DptoOperativoController', 'comercializadoraIndex']));

//----- 5.1 Pedido de Pinturas
$r->addRoute('GET', '/comercializadora/pedido-pinturas', Route::auth(['PedidoPinturasController', 'index']));
$r->addRoute('GET', '/comercializadora/pedido-pinturas/catalogo', Route::auth(['PedidoPinturasController', 'catalogo']));
$r->addRoute('GET', '/comercializadora/pedido-pinturas/inventario', Route::auth(['PedidoPinturasController', 'inventario']));
$r->addRoute('GET', '/comercializadora/pedido-pinturas/reporte', Route::auth(['PedidoPinturasController', 'reporte']));
$r->addRoute('GET', '/comercializadora/pedido-pinturas/reporte/{id:\d+}', Route::auth(['PedidoPinturasController', 'reporteDetalle']));
$r->addRoute('GET', '/comercializadora/pedido-pinturas/{id:\d+}', Route::auth(['PedidoPinturasController', 'pedido']));
$r->addRoute('GET', '/comercializadora/pedido-pinturas-firma/{id:\d+}', Route::auth(['PedidoPinturasController', 'firma']));
$r->addRoute('GET', '/comercializadora/pedido-pinturas/get-data', Route::auth(['PedidoPinturasController', 'getData']));
$r->addRoute('GET', '/comercializadora/pedido-pinturas/get-pendientes', Route::auth(['PedidoPinturasController', 'getPendingCountsEndpoint']));
$r->addRoute('GET', '/comercializadora/pedido-pinturas/detalle', Route::auth(['PedidoPinturasController', 'getDetalle']));
$r->addRoute('POST', '/comercializadora/pedido-pinturas/crear', Route::auth(['PedidoPinturasController', 'crear']));
$r->addRoute('POST', '/comercializadora/pedido-pinturas/agregar-producto', Route::auth(['PedidoPinturasController', 'agregarProducto']));
$r->addRoute('POST', '/comercializadora/pedido-pinturas/editar-piezas', Route::auth(['PedidoPinturasController', 'editarPiezas']));
$r->addRoute('POST', '/comercializadora/pedido-pinturas/editar-detalle', Route::auth(['PedidoPinturasController', 'editarDetalle']));
$r->addRoute('POST', '/comercializadora/pedido-pinturas/editar-observaciones', Route::auth(['PedidoPinturasController', 'editarObservaciones']));
$r->addRoute('POST', '/comercializadora/pedido-pinturas/eliminar-item', Route::auth(['PedidoPinturasController', 'eliminarItem']));
$r->addRoute('POST', '/comercializadora/pedido-pinturas/finalizar', Route::auth(['PedidoPinturasController', 'finalizar']));
$r->addRoute('POST', '/comercializadora/pedido-pinturas/eliminar', Route::auth(['PedidoPinturasController', 'eliminar']));
$r->addRoute('POST', '/comercializadora/pedido-pinturas/crear-token', Route::auth(['PedidoPinturasController', 'crearToken']));
$r->addRoute('POST', '/comercializadora/pedido-pinturas/firmar-vobo', Route::auth(['PedidoPinturasController', 'firmarVoBo']));
$r->addRoute('GET', '/comercializadora/pedido-pinturas/pdf/{id:\d+}', Route::auth(['PedidoPinturasController', 'pdf']));

//----- 5.1 Catálogo de pinturas
$r->addRoute('GET', '/comercializadora/pedido-pinturas/catalogos', Route::auth(['PedidoPinturasController', 'getCatalogos']));
$r->addRoute('POST', '/comercializadora/pedido-pinturas/guardar-producto', Route::auth(['PedidoPinturasController', 'guardarProducto']));
$r->addRoute('POST', '/comercializadora/pedido-pinturas/eliminar-producto', Route::auth(['PedidoPinturasController', 'eliminarProducto']));

//----- 5.1 Inventario de pinturas
$r->addRoute('GET', '/comercializadora/pedido-pinturas/inventario/data', Route::auth(['PedidoPinturasController', 'getInventario']));
$r->addRoute('POST', '/comercializadora/pedido-pinturas/agregar-inventario', Route::auth(['PedidoPinturasController', 'agregarInventario']));
$r->addRoute('POST', '/comercializadora/pedido-pinturas/eliminar-inventario-item', Route::auth(['PedidoPinturasController', 'eliminarInventarioItem']));

//----- 5.1 Reportes de pinturas
$r->addRoute('GET', '/comercializadora/pedido-pinturas/reportes', Route::auth(['PedidoPinturasController', 'getReportes']));
$r->addRoute('GET', '/comercializadora/pedido-pinturas/reporte/data', Route::auth(['PedidoPinturasController', 'getReporte']));
$r->addRoute('POST', '/comercializadora/pedido-pinturas/crear-reporte', Route::auth(['PedidoPinturasController', 'crearReporte']));
$r->addRoute('POST', '/comercializadora/pedido-pinturas/guardar-reporte-datos', Route::auth(['PedidoPinturasController', 'guardarReporteDatos']));
$r->addRoute('POST', '/comercializadora/pedido-pinturas/agregar-producto-reporte', Route::auth(['PedidoPinturasController', 'agregarProductoReporte']));
$r->addRoute('POST', '/comercializadora/pedido-pinturas/eliminar-producto-reporte', Route::auth(['PedidoPinturasController', 'eliminarProductoReporte']));
$r->addRoute('POST', '/comercializadora/pedido-pinturas/aprobar-reporte', Route::auth(['PedidoPinturasController', 'aprobar']));
$r->addRoute('POST', '/comercializadora/pedido-pinturas/eliminar-reporte', Route::auth(['PedidoPinturasController', 'eliminarReporte']));

//----- 5.1 Pedido de Papelería
$r->addRoute('GET', '/comercializadora/pedido-papeleria', Route::auth(['PedidoPapeleriaController', 'index']));
$r->addRoute('GET', '/comercializadora/pedido-papeleria/catalogo', Route::auth(['PedidoPapeleriaController', 'catalogo']));
$r->addRoute('GET', '/comercializadora/pedido-papeleria/inventario', Route::auth(['PedidoPapeleriaController', 'inventario']));
$r->addRoute('GET', '/comercializadora/pedido-papeleria/reporte', Route::auth(['PedidoPapeleriaController', 'reporte']));
$r->addRoute('GET', '/comercializadora/pedido-papeleria/reporte/{id:\d+}', Route::auth(['PedidoPapeleriaController', 'reporteDetalle']));
$r->addRoute('GET', '/comercializadora/pedido-papeleria/{id:\d+}', Route::auth(['PedidoPapeleriaController', 'pedido']));
$r->addRoute('GET', '/comercializadora/pedido-papeleria-firma/{id:\d+}', Route::auth(['PedidoPapeleriaController', 'firma']));
$r->addRoute('GET', '/comercializadora/pedido-papeleria/get-data', Route::auth(['PedidoPapeleriaController', 'getData']));
$r->addRoute('GET', '/comercializadora/pedido-papeleria/get-pendientes', Route::auth(['PedidoPapeleriaController', 'getPendingCountsEndpoint']));
$r->addRoute('GET', '/comercializadora/pedido-papeleria/detalle', Route::auth(['PedidoPapeleriaController', 'getDetalle']));
$r->addRoute('POST', '/comercializadora/pedido-papeleria/crear', Route::auth(['PedidoPapeleriaController', 'crear']));
$r->addRoute('POST', '/comercializadora/pedido-papeleria/agregar-producto', Route::auth(['PedidoPapeleriaController', 'agregarProducto']));
$r->addRoute('POST', '/comercializadora/pedido-papeleria/editar-piezas', Route::auth(['PedidoPapeleriaController', 'editarPiezas']));
$r->addRoute('POST', '/comercializadora/pedido-papeleria/eliminar-item', Route::auth(['PedidoPapeleriaController', 'eliminarItem']));
$r->addRoute('POST', '/comercializadora/pedido-papeleria/finalizar', Route::auth(['PedidoPapeleriaController', 'finalizar']));
$r->addRoute('POST', '/comercializadora/pedido-papeleria/eliminar', Route::auth(['PedidoPapeleriaController', 'eliminar']));
$r->addRoute('POST', '/comercializadora/pedido-papeleria/crear-token', Route::auth(['PedidoPapeleriaController', 'crearToken']));
$r->addRoute('POST', '/comercializadora/pedido-papeleria/firmar-vobo', Route::auth(['PedidoPapeleriaController', 'firmarVoBo']));
$r->addRoute('GET', '/comercializadora/pedido-papeleria/pdf/{id:\d+}', Route::auth(['PedidoPapeleriaController', 'pdf']));

//----- 5.1 Catálogo de papelería
$r->addRoute('GET', '/comercializadora/pedido-papeleria/catalogos', Route::auth(['PedidoPapeleriaController', 'getCatalogos']));
$r->addRoute('POST', '/comercializadora/pedido-papeleria/guardar-producto', Route::auth(['PedidoPapeleriaController', 'guardarProducto']));
$r->addRoute('POST', '/comercializadora/pedido-papeleria/eliminar-producto', Route::auth(['PedidoPapeleriaController', 'eliminarProducto']));

//----- 5.1 Inventario de papelería
$r->addRoute('GET', '/comercializadora/pedido-papeleria/inventario/data', Route::auth(['PedidoPapeleriaController', 'getInventario']));
$r->addRoute('POST', '/comercializadora/pedido-papeleria/agregar-inventario', Route::auth(['PedidoPapeleriaController', 'agregarInventario']));
$r->addRoute('POST', '/comercializadora/pedido-papeleria/eliminar-inventario-item', Route::auth(['PedidoPapeleriaController', 'eliminarInventarioItem']));

//----- 5.1 Reportes de papelería
$r->addRoute('GET', '/comercializadora/pedido-papeleria/reportes', Route::auth(['PedidoPapeleriaController', 'getReportes']));
$r->addRoute('GET', '/comercializadora/pedido-papeleria/reporte/data', Route::auth(['PedidoPapeleriaController', 'getReporte']));
$r->addRoute('POST', '/comercializadora/pedido-papeleria/crear-reporte', Route::auth(['PedidoPapeleriaController', 'crearReporte']));
$r->addRoute('POST', '/comercializadora/pedido-papeleria/guardar-reporte-datos', Route::auth(['PedidoPapeleriaController', 'guardarReporteDatos']));
$r->addRoute('POST', '/comercializadora/pedido-papeleria/agregar-producto-reporte', Route::auth(['PedidoPapeleriaController', 'agregarProductoReporte']));
$r->addRoute('POST', '/comercializadora/pedido-papeleria/eliminar-producto-reporte', Route::auth(['PedidoPapeleriaController', 'eliminarProductoReporte']));
$r->addRoute('POST', '/comercializadora/pedido-papeleria/aprobar-reporte', Route::auth(['PedidoPapeleriaController', 'aprobar']));
$r->addRoute('POST', '/comercializadora/pedido-papeleria/eliminar-reporte', Route::auth(['PedidoPapeleriaController', 'eliminarReporte']));

//----- 5.2 Pedido de Artículos de Limpieza
$r->addRoute('GET', '/comercializadora/pedido-articulos-limpieza', Route::auth(['PedidoArticulosLimpiezaController', 'index']));
$r->addRoute('GET', '/comercializadora/pedido-articulos-limpieza/catalogo', Route::auth(['PedidoArticulosLimpiezaController', 'catalogo']));
$r->addRoute('GET', '/comercializadora/pedido-articulos-limpieza/inventario', Route::auth(['PedidoArticulosLimpiezaController', 'inventario']));
$r->addRoute('GET', '/comercializadora/pedido-articulos-limpieza/reporte', Route::auth(['PedidoArticulosLimpiezaController', 'reporte']));
$r->addRoute('GET', '/comercializadora/pedido-articulos-limpieza/reporte/{id:\d+}', Route::auth(['PedidoArticulosLimpiezaController', 'reporteDetalle']));
$r->addRoute('GET', '/comercializadora/pedido-articulos-limpieza/{id:\d+}', Route::auth(['PedidoArticulosLimpiezaController', 'pedido']));
$r->addRoute('GET', '/comercializadora/pedido-articulos-limpieza-firma/{id:\d+}', Route::auth(['PedidoArticulosLimpiezaController', 'firma']));
$r->addRoute('GET', '/comercializadora/pedido-articulos-limpieza/get-data', Route::auth(['PedidoArticulosLimpiezaController', 'getData']));
$r->addRoute('GET', '/comercializadora/pedido-articulos-limpieza/get-pendientes', Route::auth(['PedidoArticulosLimpiezaController', 'getPendingCountsEndpoint']));
$r->addRoute('GET', '/comercializadora/pedido-articulos-limpieza/detalle', Route::auth(['PedidoArticulosLimpiezaController', 'getDetalle']));
$r->addRoute('POST', '/comercializadora/pedido-articulos-limpieza/crear', Route::auth(['PedidoArticulosLimpiezaController', 'crear']));
$r->addRoute('POST', '/comercializadora/pedido-articulos-limpieza/agregar-producto', Route::auth(['PedidoArticulosLimpiezaController', 'agregarProducto']));
$r->addRoute('POST', '/comercializadora/pedido-articulos-limpieza/editar-piezas', Route::auth(['PedidoArticulosLimpiezaController', 'editarPiezas']));
$r->addRoute('POST', '/comercializadora/pedido-articulos-limpieza/eliminar-item', Route::auth(['PedidoArticulosLimpiezaController', 'eliminarItem']));
$r->addRoute('POST', '/comercializadora/pedido-articulos-limpieza/finalizar', Route::auth(['PedidoArticulosLimpiezaController', 'finalizar']));
$r->addRoute('POST', '/comercializadora/pedido-articulos-limpieza/entregar', Route::auth(['PedidoArticulosLimpiezaController', 'entregar']));
$r->addRoute('POST', '/comercializadora/pedido-articulos-limpieza/eliminar', Route::auth(['PedidoArticulosLimpiezaController', 'eliminar']));
$r->addRoute('POST', '/comercializadora/pedido-articulos-limpieza/crear-token', Route::auth(['PedidoArticulosLimpiezaController', 'crearToken']));
$r->addRoute('POST', '/comercializadora/pedido-articulos-limpieza/firmar-vobo', Route::auth(['PedidoArticulosLimpiezaController', 'firmarVoBo']));
$r->addRoute('GET', '/comercializadora/pedido-articulos-limpieza/pdf/{id:\d+}', Route::auth(['PedidoArticulosLimpiezaController', 'pdf']));
$r->addRoute('GET', '/comercializadora/pedido-articulos-limpieza/catalogos', Route::auth(['PedidoArticulosLimpiezaController', 'getCatalogos']));
$r->addRoute('POST', '/comercializadora/pedido-articulos-limpieza/guardar-producto', Route::auth(['PedidoArticulosLimpiezaController', 'guardarProducto']));
$r->addRoute('POST', '/comercializadora/pedido-articulos-limpieza/eliminar-producto', Route::auth(['PedidoArticulosLimpiezaController', 'eliminarProducto']));
$r->addRoute('GET', '/comercializadora/pedido-articulos-limpieza/inventario/data', Route::auth(['PedidoArticulosLimpiezaController', 'getInventario']));
$r->addRoute('POST', '/comercializadora/pedido-articulos-limpieza/agregar-inventario', Route::auth(['PedidoArticulosLimpiezaController', 'agregarInventario']));
$r->addRoute('POST', '/comercializadora/pedido-articulos-limpieza/eliminar-inventario-item', Route::auth(['PedidoArticulosLimpiezaController', 'eliminarInventarioItem']));
$r->addRoute('GET', '/comercializadora/pedido-articulos-limpieza/reportes', Route::auth(['PedidoArticulosLimpiezaController', 'getReportes']));
$r->addRoute('GET', '/comercializadora/pedido-articulos-limpieza/reporte/data', Route::auth(['PedidoArticulosLimpiezaController', 'getReporte']));
$r->addRoute('POST', '/comercializadora/pedido-articulos-limpieza/crear-reporte', Route::auth(['PedidoArticulosLimpiezaController', 'crearReporte']));
$r->addRoute('POST', '/comercializadora/pedido-articulos-limpieza/guardar-reporte-datos', Route::auth(['PedidoArticulosLimpiezaController', 'guardarReporteDatos']));
$r->addRoute('POST', '/comercializadora/pedido-articulos-limpieza/agregar-producto-reporte', Route::auth(['PedidoArticulosLimpiezaController', 'agregarProductoReporte']));
$r->addRoute('POST', '/comercializadora/pedido-articulos-limpieza/eliminar-producto-reporte', Route::auth(['PedidoArticulosLimpiezaController', 'eliminarProductoReporte']));
$r->addRoute('POST', '/comercializadora/pedido-articulos-limpieza/aprobar-reporte', Route::auth(['PedidoArticulosLimpiezaController', 'aprobar']));
$r->addRoute('POST', '/comercializadora/pedido-articulos-limpieza/eliminar-reporte', Route::auth(['PedidoArticulosLimpiezaController', 'eliminarReporte']));

//----- 5.3 Pedido de Aditivo
$r->addRoute('GET', '/comercializadora/pedido-aditivo', Route::auth(['PedidoAditivoController', 'index']));
$r->addRoute('GET', '/comercializadora/pedido-aditivo/{id:\d+}', Route::auth(['PedidoAditivoController', 'pedido']));
$r->addRoute('GET', '/comercializadora/pedido-aditivo/get-data', Route::auth(['PedidoAditivoController', 'getData']));
$r->addRoute('GET', '/comercializadora/pedido-aditivo/get-pendientes', Route::auth(['PedidoAditivoController', 'getPendingCountsEndpoint']));
$r->addRoute('GET', '/comercializadora/pedido-aditivo/detalle', Route::auth(['PedidoAditivoController', 'getDetalle']));
$r->addRoute('POST', '/comercializadora/pedido-aditivo/crear', Route::auth(['PedidoAditivoController', 'crear']));
$r->addRoute('POST', '/comercializadora/pedido-aditivo/guardar-datos', Route::auth(['PedidoAditivoController', 'guardarDatos']));
$r->addRoute('POST', '/comercializadora/pedido-aditivo/agregar-tambo', Route::auth(['PedidoAditivoController', 'agregarTambo']));
$r->addRoute('POST', '/comercializadora/pedido-aditivo/editar-tambo', Route::auth(['PedidoAditivoController', 'editarTambo']));
$r->addRoute('POST', '/comercializadora/pedido-aditivo/eliminar-tambo', Route::auth(['PedidoAditivoController', 'eliminarTambo']));
$r->addRoute('POST', '/comercializadora/pedido-aditivo/finalizar', Route::auth(['PedidoAditivoController', 'finalizar']));
$r->addRoute('POST', '/comercializadora/pedido-aditivo/eliminar', Route::auth(['PedidoAditivoController', 'eliminar']));
$r->addRoute('GET', '/comercializadora/pedido-aditivo-firma/{id:\d+}', Route::auth(['PedidoAditivoController', 'firma']));
$r->addRoute('POST', '/comercializadora/pedido-aditivo/crear-token', Route::auth(['PedidoAditivoController', 'crearToken']));
$r->addRoute('POST', '/comercializadora/pedido-aditivo/firmar-vobo', Route::auth(['PedidoAditivoController', 'firmarVoBo']));
$r->addRoute('GET', '/comercializadora/pedido-aditivo/pdf/{id:\d+}', Route::auth(['PedidoAditivoController', 'pdf']));
$r->addRoute('GET', '/comercializadora/pedido-aditivo/documentos', Route::auth(['PedidoAditivoController', 'getDocumentos']));
$r->addRoute('POST', '/comercializadora/pedido-aditivo/subir-documento', Route::auth(['PedidoAditivoController', 'subirDocumento']));
$r->addRoute('POST', '/comercializadora/pedido-aditivo/eliminar-documento', Route::auth(['PedidoAditivoController', 'eliminarDocumento']));
$r->addRoute('GET', '/comercializadora/pedido-aditivo/comentarios', Route::auth(['PedidoAditivoController', 'getComentarios']));
$r->addRoute('POST', '/comercializadora/pedido-aditivo/comentario-store', Route::auth(['PedidoAditivoController', 'addComentario']));




//----- 5.5 Camioneta Saveiro
$r->addGroup('/comercializadora/camioneta-saveiro', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['CamionetaSaveiroController', 'index']));
$r->addRoute('GET', '/data', Route::auth(['CamionetaSaveiroController', 'getData']));
$r->addRoute('POST', '/store', Route::auth(['CamionetaSaveiroController', 'store']));
$r->addRoute('POST', '/update', Route::auth(['CamionetaSaveiroController', 'update']));
$r->addRoute('POST', '/delete', Route::auth(['CamionetaSaveiroController', 'destroy']));
$r->addRoute('GET', '/comentarios', Route::auth(['CamionetaSaveiroController', 'getComentarios']));
$r->addRoute('POST', '/comentarios/store', Route::auth(['CamionetaSaveiroController', 'storeComentario']));
});
});

//----------------- Lista de asistencia ------------

$r->addRoute('GET', '/datatable-lista-asistencia/elemento/{idsasisopa:\d+}', Route::auth(['ListaAsistenciaController', 'datatableListaAsistencia']));
$r->addRoute('GET', '/table-lista-asistencia-firma/id/{id:\d+}', Route::auth(['ListaAsistenciaController', 'datatableFirmaListaAsistencia']));
$r->addRoute('POST', '/lista-asistencia/delete', Route::auth(['ListaAsistenciaController', 'deleteListaAsistencia']));
$r->addRoute('POST', '/lista-asistencia/create', Route::auth(['ListaAsistenciaController', 'createListaAsistencia']));
$r->addRoute('POST', '/lista-asistencia/update', Route::auth(['ListaAsistenciaController', 'updateListaAsistencia']));
$r->addRoute('GET', '/lista-asistencia/pdf/{id:\d+}', Route::auth(['ListaAsistenciaController', 'pdfListaAsistencia']));
$r->addRoute('GET', '/lista-asistencia/{id:\d+}', Route::auth(['ListaAsistenciaController', 'indexListaAsistencia']));
$r->addRoute('POST', '/lista-asistencia-firma/create', Route::auth(['ListaAsistenciaController', 'createFirmaListaAsistencia']));
$r->addRoute('POST', '/lista-asistencia-firma/delete', Route::auth(['ListaAsistenciaController', 'deleteFirmaListaAsistencia']));

$r->addRoute('GET', '/lista-asistencia-evidencia/datatble/{id:\d+}', Route::auth(['ListaAsistenciaController', 'evidencias']));
$r->addRoute('POST', '/lista-asistencia-evidencia/create', Route::auth(['ListaAsistenciaController', 'createEvidencia']));
$r->addRoute('POST', '/lista-asistencia-evidencia/delete', Route::auth(['ListaAsistenciaController', 'deleteEvidencia']));

$r->addRoute('GET', '/cursos/descargar/{id:\d+}', Route::auth(['CursosController', 'descargar']));
$r->addRoute('GET', '/cursos/descargar/{year:\d+}/{idModulo:\d+}', Route::auth(['CursosController', 'descargarAll']));

// ---------------- SASISOPA ----------------
$r->addGroup('/sasisopa', function (RouteCollector $r) {

$r->addRoute('GET', '', Route::auth(['SasisopaController', 'index']));

$r->addRoute('GET', '/reporte/elemento1', Route::auth(['SasisopaController', 'elemento1']));
$r->addRoute('GET', '/reporte/elemento2', Route::auth(['SasisopaController', 'elemento2']));
$r->addRoute('GET', '/reporte/elemento3', Route::auth(['SasisopaController', 'elemento3']));
$r->addRoute('GET', '/reporte/elemento3/pdf', Route::auth(['SasisopaController', 'calendarioRequisitosLegales']));
$r->addRoute('GET', '/reporte/elemento5', Route::auth(['SasisopaController', 'elemento5']));
$r->addRoute('GET', '/reporte/elemento6', Route::auth(['SasisopaController', 'elemento6']));
$r->addRoute('GET', '/reporte/elemento7', Route::auth(['SasisopaController', 'elemento7']));
$r->addRoute('GET', '/reporte/elemento10', Route::auth(['SasisopaController', 'elemento10']));
$r->addRoute('GET', '/reporte/elemento12', Route::auth(['SasisopaController', 'elemento12']));
$r->addRoute('GET', '/reporte/elemento13', Route::auth(['SasisopaController', 'elemento13']));
$r->addRoute('GET', '/reporte/elemento14', Route::auth(['SasisopaController', 'elemento14']));
$r->addRoute('GET', '/reporte/elemento15', Route::auth(['SasisopaController', 'elemento15']));
$r->addRoute('GET', '/reporte/elemento16', Route::auth(['SasisopaController', 'elemento16']));
$r->addRoute('GET', '/reporte/elemento16/grupo/{id:\d+}', Route::auth(['SasisopaController', 'grupoInterdisciplinario']));
$r->addRoute('GET', '/reporte/elemento16/tercer/{id:\d+}', Route::auth(['SasisopaController', 'tercerAutorizado']));
$r->addRoute('GET', '/reporte/elemento17', Route::auth(['SasisopaController', 'elemento17']));
$r->addRoute('GET', '/reporte/elemento18', Route::auth(['SasisopaController', 'elemento18']));

$r->addRoute('GET', '/reporte/{fechainicio}/{fechatermino}', Route::auth(['SasisopaController', 'reporte']));

// Elemento 1
$r->addRoute('GET', '/politica', Route::auth(['PoliticaController', 'politica']));

$r->addRoute('GET', '/politica/datatable-lista-comprobacion', Route::auth(['PoliticaController', 'datatableListaComprobacion']));
$r->addRoute('POST', '/politica/update', Route::auth(['PoliticaController', 'updatePolitica']));
$r->addRoute('GET', '/politica/pdf', Route::auth(['PoliticaController', 'descargarPolitica']));
$r->addRoute('POST', '/politica/lista-comprobacion/create', Route::auth(['PoliticaController', 'createListaComprobacion']));
$r->addRoute('POST', '/politica/lista-comprobacion/update', Route::auth(['PoliticaController', 'updateListaComprobacion']));
$r->addRoute('POST', '/politica/lista-comprobacion/delete', Route::auth(['PoliticaController', 'deleteListaComprobacion']));
$r->addRoute('GET', '/politica/lista-comprobacion/{id:\d+}', Route::auth(['PoliticaController', 'getListaComprobacion']));
$r->addRoute('GET', '/politica/lista-comprobacion/pdf/{id:\d+}', Route::auth(['PoliticaController', 'descargarListaComprobacion']));


// Elemento 2
$r->addRoute('GET', '/identificacion-peligros-aspectos-ambientales-analisis-riesgo-evaluacion-impactos-ambientales', Route::auth(['SasisopaController', 'identificacionPeligrosAspectosAmbientalesAnalisisRiesgoEvaluacionImpactosAmbientales']));
$r->addRoute('GET', '/identificacion-peligros-aspectos-ambientales-analisis-riesgo-evaluacion-impactos-ambientales/aspectos-ambientales-pdf', Route::auth(['SasisopaController', 'pdfAspectosAmbientales']));
$r->addRoute('GET', '/identificacion-peligros-aspectos-ambientales-analisis-riesgo-evaluacion-impactos-ambientales/riesgos-peligros-pdf', Route::auth(['SasisopaController', 'pdfRiesgosPeligros']));
$r->addRoute('GET', '/datatable-lista-analisis-riesgo', Route::auth(['SasisopaController', 'datatableListaAnalisisRiesgo']));
$r->addRoute('POST', '/analisis-riesgo/guardar', Route::auth(['SasisopaAnalisisRiesgoController', 'guardar']));
$r->addRoute('POST', '/analisis-riesgo/eliminar', Route::auth(['SasisopaAnalisisRiesgoController', 'eliminar']));
$r->addRoute('GET', '/identificacion-peligros-aspectos-ambientales-analisis-riesgo-evaluacion-impactos-ambientales/analisis-riesgo-anexos/{id:\d+}', Route::auth(['SasisopaController', 'anexosAnalisisRiesgo']));


// Elemento 3
$r->addRoute('GET', '/requisitos-legales', Route::auth(['RequisitosLegalesController', 'requisitosLegales']));
$r->addRoute('GET', '/requisitos-legales/configuracion', Route::auth(['RequisitosLegalesController', 'requisitosLegalesConfiguracion']));
$r->addRoute('GET', '/requisitos-legales/calendario-pdf', Route::auth(['RequisitosLegalesController', 'calendarioRequisitosLegales']));
$r->addRoute('GET', '/requisitos-legales/calendario-requisitos-legales-pdf', Route::auth(['RequisitosLegalesController', 'descargarCalendarioRequisitosLegales']));
$r->addRoute('GET', '/requisitos-legales/download', Route::auth(['RequisitosLegalesController', 'downloadRequisitoLegal']));

$r->addRoute('GET', '/requisitos-legales/datatable-configuracion', Route::auth(['RequisitosLegalesController', 'datatableConfiguracion']));
$r->addRoute('POST', '/requisitos-legales/delete-configuracion', Route::auth(['RequisitosLegalesController', 'deleteConfiguracion']));


$r->addRoute('GET', '/requisitos-legales/dependencias', Route::auth(['RequisitosLegalesController', 'getDependencias']));

$r->addRoute('POST', '/requisitos-legales/create-configuracion', Route::auth(['RequisitosLegalesController', 'createConfiguracion']));

$r->addRoute('GET', '/requisitos-legales/{nGobierno:[a-zA-Z0-9\-]+}', Route::auth(['RequisitosLegalesController', 'requisitosLegalesDetalle']));
$r->addRoute('GET', '/requisitos-legales/datatable-detalle/{nGobierno:[a-zA-Z0-9\-]+}/{modulo:\d+}', Route::auth(['RequisitosLegalesController', 'datatableDetalle']));
$r->addRoute('POST', '/requisitos-legales/delete-detalle', Route::auth(['RequisitosLegalesController', 'deleteDetalle']));

$r->addRoute('GET', '/requisitos-legales/permisos/{nGobierno:[a-zA-Z0-9\-]+}/{sgm:\d+}', Route::auth(['RequisitosLegalesController', 'getPermisos']));
$r->addRoute('GET', '/requisitos-legales/permisos/{nGobierno:[a-zA-Z0-9\-]+}/{sgm:\d+}/{idActual:\d+}', Route::auth(['RequisitosLegalesController', 'getPermisos']));
$r->addRoute('POST', '/requisitos-legales/create-permiso-detalle', Route::auth(['RequisitosLegalesController', 'createPermisoDetalle']));
$r->addRoute('POST', '/requisitos-legales/update-permiso-detalle/{id:\d+}', Route::auth(['RequisitosLegalesController', 'updatePermisoDetalle']));

$r->addRoute('GET', '/requisitos-legales/detalle/{id:\d+}', Route::auth(['RequisitosLegalesController', 'getDetalle']));
$r->addRoute('GET', '/requisitos-legales/historial/{id:\d+}', Route::auth(['RequisitosLegalesController', 'getHistorialDetalle']));
$r->addRoute('POST', '/requisitos-legales/historial/create/{id:\d+}', Route::auth(['RequisitosLegalesController', 'createHistorialDetalle']));
$r->addRoute('POST', '/requisitos-legales/historial/update/{id:\d+}', Route::auth(['RequisitosLegalesController', 'updateHistorialDetalle']));
$r->addRoute('POST', '/requisitos-legales/historial/delete', Route::auth(['RequisitosLegalesController', 'deleteHistorialDetalle']));


// Elemento 4
$r->addRoute('GET', '/objetivos-metas-indicadores', Route::auth(['ObjetivosMetasIndicadoresController', 'index']));

$r->addRoute('GET', '/datatable-seguimiento-objetivosmetas', Route::auth(['ObjetivosMetasIndicadoresController', 'datatableSeguimientoObjetivosMetas']));
$r->addRoute('POST', '/objetivos-metas-indicadores/create-objetivos-metas', Route::auth(['ObjetivosMetasIndicadoresController', 'createObjetivosMetas']));
$r->addRoute('GET', '/objetivos-metas-indicadores/get-objetivos-metas/{id:\d+}', Route::auth(['ObjetivosMetasIndicadoresController', 'getObjetivosMetas']));
$r->addRoute('POST', '/objetivos-metas-indicadores/update-objetivos-metas/{id:\d+}', Route::auth(['ObjetivosMetasIndicadoresController', 'updateObjetivosMetas']));
$r->addRoute('POST', '/objetivos-metas-indicadores/delete-objetivos-metas', Route::auth(['ObjetivosMetasIndicadoresController', 'deleteObjetivosMetas']));
$r->addRoute('GET', '/objetivos-metas-indicadores/pdf-objetivos-metas', Route::auth(['ObjetivosMetasIndicadoresController', 'pdfObjetivosMetas']));

$r->addRoute('GET', '/datatable-seguimiento-indicadores', Route::auth(['ObjetivosMetasIndicadoresController', 'datatableSeguimientoIndicadores']));
$r->addRoute('POST', '/objetivos-metas-indicadores/create-reporte-indicadores', Route::auth(['ObjetivosMetasIndicadoresController', 'createReporteIndicadores']));
$r->addRoute('POST', '/objetivos-metas-indicadores/update-reporte-indicadores/{id:\d+}', Route::auth(['ObjetivosMetasIndicadoresController', 'updateReporteIndicadores']));
$r->addRoute('GET', '/objetivos-metas-indicadores/pdf-reporte-indicadores', Route::auth(['ObjetivosMetasIndicadoresController', 'pdfReporteIndicadores']));

$r->addRoute('GET', '/objetivos-metas-indicadores/get-reporte-indicadores/{id:\d+}', Route::auth(['ObjetivosMetasIndicadoresController', 'getReporteIndicadores']));
$r->addRoute('POST', '/objetivos-metas-indicadores/delete-reporte-indicadores', Route::auth(['ObjetivosMetasIndicadoresController', 'deleteReporteIndicadores']));

$r->addRoute('GET', '/objetivos-metas-indicadores/capacitacion-personal', Route::auth(['ObjetivosMetasIndicadoresController', 'capacitacionPersonal']));
$r->addRoute('GET', '/objetivos-metas-indicadores/resumen-capacitacion-personal', Route::auth(['ObjetivosMetasIndicadoresController', 'resumenCapacitacionPermosal']));

$r->addRoute('GET', '/objetivos-metas-indicadores/experiencia-cliente', Route::auth(['ObjetivosMetasIndicadoresController', 'ExperienciaCliente']));
$r->addRoute('GET', '/objetivos-metas-indicadores/datatable-experiencia-cliente', Route::auth(['ObjetivosMetasIndicadoresController', 'datatableExperienciaCliente']));
$r->addRoute('GET', '/objetivos-metas-indicadores/chart-experiencia-cliente', Route::auth(['ObjetivosMetasIndicadoresController', 'chartExperienciaCliente']));
$r->addRoute('POST', '/objetivos-metas-indicadores/create-experiencia-cliente', Route::auth(['ObjetivosMetasIndicadoresController', 'createExperienciaCliente']));
$r->addRoute('POST', '/objetivos-metas-indicadores/delete-experiencia-cliente', Route::auth(['ObjetivosMetasIndicadoresController', 'deleteExperienciaCliente']));
$r->addRoute('GET', '/objetivos-metas-indicadores/editar-experiencia-cliente/{id:\d+}', Route::auth(['ObjetivosMetasIndicadoresController', 'editarExperienciaCliente']));
$r->addRoute('GET', '/objetivos-metas-indicadores/detalle-experiencia-cliente/{id:\d+}', Route::auth(['ObjetivosMetasIndicadoresController', 'detalleExperienciaCliente']));
$r->addRoute('POST', '/objetivos-metas-indicadores/agregar-encuesta-cliente', Route::auth(['ObjetivosMetasIndicadoresController', 'agregarEncuestaCliente']));
$r->addRoute('GET', '/objetivos-metas-indicadores/lista-encuesta-cliente', Route::auth(['ObjetivosMetasIndicadoresController', 'getListaClientes']));
$r->addRoute('GET', '/objetivos-metas-indicadores/detalle-encuesta-cliente', Route::auth(['ObjetivosMetasIndicadoresController', 'detalleEncuestaCliente']));
$r->addRoute('POST', '/objetivos-metas-indicadores/finalizar-encuesta', Route::auth(['ObjetivosMetasIndicadoresController', 'finalizarEncuesta']));
$r->addRoute('GET', '/objetivos-metas-indicadores/chart-experiencia-cliente-preguntas', Route::auth(['ObjetivosMetasIndicadoresController', 'chartExperienciaClientePreguntas']));

$r->addRoute('GET', '/objetivos-metas-indicadores/indicador-ventas', Route::auth(['ObjetivosMetasIndicadoresController', 'indicadorVentas']));
$r->addRoute('GET', '/objetivos-metas-indicadores/get-indicador-ventas', Route::auth(['ObjetivosMetasIndicadoresController', 'getIndicadorVentas']));

// Elemento 5
$r->addRoute('GET', '/funciones-responsabilidades-autoridad', Route::auth(['SasisopaController', 'funcionesResponsabilidadesAutoridad']));
$r->addRoute('GET', '/funciones-responsabilidades-autoridad/datatable-lista-representante-tecnico', Route::auth(['SasisopaController', 'datatableListaRepresentanteTecnico']));
$r->addRoute('POST', '/funciones-responsabilidades-autoridad/create-representante-tecnico', Route::auth(['SasisopaController', 'createRepresentanteTecnico']));
$r->addRoute('POST', '/funciones-responsabilidades-autoridad/delete-representante-tecnico', Route::auth(['SasisopaController', 'deleteRepresentanteTecnico']));


// Elemento 6
$r->addRoute('GET', '/competencia-personal-capacitacion-entrenamiento', Route::auth(['CompetenciaPersonalCapacitacionController', 'index']));
$r->addRoute('GET', '/competencia-personal-capacitacion-entrenamiento/perfiles-puesto-trabajo', Route::auth(['CompetenciaPersonalCapacitacionController', 'perfilesPuestoTrabajo']));
$r->addRoute('GET', '/competencia-personal-capacitacion-entrenamiento/perfiles-personal', Route::auth(['PerfilPersonalController', 'perfilesPersonal']));
$r->addRoute('GET', '/competencia-personal-capacitacion-entrenamiento/datatable-perfiles-personal', Route::auth(['PerfilPersonalController', 'datatablePerfilesPersonal']));
$r->addRoute('GET', '/competencia-personal-capacitacion-entrenamiento/ficha-personal/{id:\d+}', Route::auth(['PerfilPersonalController', 'fichaPersonal']));
$r->addRoute('GET', '/competencia-personal-capacitacion-entrenamiento/ficha-personal-pdf', Route::auth(['PerfilPersonalController', 'fichaPersonalPdf']));
$r->addRoute('GET', '/competencia-personal-capacitacion-entrenamiento/ficha-personal-pdf/{id:\d+}', Route::auth(['PerfilPersonalController', 'fichaPersonalIndividualPdf']));
$r->addRoute('POST', '/competencia-personal-capacitacion-entrenamiento/update-ficha-personal', Route::auth(['PerfilPersonalController', 'updateFichaPersonal']));
$r->addRoute('GET', '/competencia-personal-capacitacion-entrenamiento/get-falimiares/{id:\d+}', Route::auth(['PerfilPersonalController', 'getFamiliares']));
$r->addRoute('POST', '/competencia-personal-capacitacion-entrenamiento/delete-dato-familiar', Route::auth(['PerfilPersonalController', 'deleteDatoFamiliar']));
$r->addRoute('POST', '/competencia-personal-capacitacion-entrenamiento/create-dato-familiar', Route::auth(['PerfilPersonalController', 'createDatoFamiliar']));
$r->addRoute('GET', '/competencia-personal-capacitacion-entrenamiento/get-formacion-academica/{id:\d+}', Route::auth(['PerfilPersonalController', 'getFormacionAcademica']));
$r->addRoute('POST', '/competencia-personal-capacitacion-entrenamiento/create-formacion', Route::auth(['PerfilPersonalController', 'createFormacion']));
$r->addRoute('POST', '/competencia-personal-capacitacion-entrenamiento/delete-formacion', Route::auth(['PerfilPersonalController', 'deleteFormacion']));
$r->addRoute('GET', '/competencia-personal-capacitacion-entrenamiento/get-experiencia/{id:\d+}', Route::auth(['PerfilPersonalController', 'getExperiencia']));
$r->addRoute('POST', '/competencia-personal-capacitacion-entrenamiento/create-experiencia', Route::auth(['PerfilPersonalController', 'createExperiencia']));
$r->addRoute('POST', '/competencia-personal-capacitacion-entrenamiento/delete-experiencia', Route::auth(['PerfilPersonalController', 'deleteExperiencia']));
$r->addRoute('GET', '/competencia-personal-capacitacion-entrenamiento/get-experiencia-empresa/{id:\d+}', Route::auth(['PerfilPersonalController', 'getExperienciaEmpresa']));
$r->addRoute('POST', '/competencia-personal-capacitacion-entrenamiento/create-experiencia-empresa', Route::auth(['PerfilPersonalController', 'createExperienciaEmpresa']));
$r->addRoute('POST', '/competencia-personal-capacitacion-entrenamiento/delete-experiencia-empresa', Route::auth(['PerfilPersonalController', 'deleteExperienciaEmpresa']));
$r->addRoute('POST', '/competencia-personal-capacitacion-entrenamiento/update-experiencia-empresa', Route::auth(['PerfilPersonalController', 'updateExperienciaEmpresa']));
$r->addRoute('POST', '/competencia-personal-capacitacion-entrenamiento/update-firma', Route::auth(['PerfilPersonalController', 'updateFirma']));
$r->addRoute('POST', '/competencia-personal-capacitacion-entrenamiento/delete-firma', Route::auth(['PerfilPersonalController', 'deleteFirma']));

$r->addRoute('GET', '/competencia-personal-capacitacion-entrenamiento/capacitacion-interna', Route::auth(['CapacitacionInternaController', 'index']));
$r->addRoute('GET', '/competencia-personal-capacitacion-entrenamiento/datatable-capacitacion-interna/{idTema:\d+}', Route::auth(['CapacitacionInternaController', 'datatableCapacitacionInterna']));
$r->addRoute('GET', '/competencia-personal-capacitacion-entrenamiento/capacitacion-interna/{idModulo:\d+}/{idTema:\d+}', Route::auth(['CapacitacionInternaController', 'capacitacionInterna']));
$r->addRoute('POST', '/competencia-personal-capacitacion-entrenamiento/create-programacion-interna', Route::auth(['CapacitacionInternaController', 'createProgramacionInterna']));
$r->addRoute('GET', '/competencia-personal-capacitacion-entrenamiento/get-cursos-internos/{idUsuario:\d+}/{idTema:\d+}', Route::auth(['CapacitacionInternaController', 'getCursosInternos']));
$r->addRoute('POST', '/competencia-personal-capacitacion-entrenamiento/delete-curso-interno', Route::auth(['CapacitacionInternaController', 'deleteCursosInterno']));
$r->addRoute('GET', '/competencia-personal-capacitacion-entrenamiento/buscar-capacitacion-interna/{year:\d+}', Route::auth(['CapacitacionInternaController', 'buscarCapacitacionInterna']));
$r->addRoute('GET', '/competencia-personal-capacitacion-entrenamiento/descargar-capacitacion-interna/{year:\d+}/{idModulo:\d+}', Route::auth(['CapacitacionInternaController', 'descargarCapacitacionInterna']));

$r->addRoute('GET', '/competencia-personal-capacitacion-entrenamiento/capacitacion-externa', Route::auth(['CapacitacionExternaController', 'index']));
$r->addRoute('GET', '/competencia-personal-capacitacion-entrenamiento/datatable-capacitacion-externa', Route::auth(['CapacitacionExternaController', 'datatableCapacitacionExterna']));
$r->addRoute('POST', '/competencia-personal-capacitacion-entrenamiento/create-capacitacion-externa', Route::auth(['CapacitacionExternaController', 'createCapacitacionExterna']));
$r->addRoute('POST', '/competencia-personal-capacitacion-entrenamiento/update-capacitacion-externa/{id:\d+}', Route::auth(['CapacitacionExternaController', 'updateCapacitacionExterna']));
$r->addRoute('POST', '/competencia-personal-capacitacion-entrenamiento/delete-capacitacion-externa', Route::auth(['CapacitacionExternaController', 'deleteCapacitacionExterna']));
$r->addRoute('GET', '/competencia-personal-capacitacion-entrenamiento/get-personal/{id:\d+}', Route::auth(['CapacitacionExternaController', 'getPersonal']));
$r->addRoute('POST', '/competencia-personal-capacitacion-entrenamiento/create-personal', Route::auth(['CapacitacionExternaController', 'createPersonal']));
$r->addRoute('POST', '/competencia-personal-capacitacion-entrenamiento/delete-personal', Route::auth(['CapacitacionExternaController', 'deletePersonal']));
$r->addRoute('GET', '/competencia-personal-capacitacion-entrenamiento/pdf-capacitacion-externa/{id:\d+}', Route::auth(['CapacitacionExternaController', 'pdfCapacitacionExterna']));
$r->addRoute('GET', '/competencia-personal-capacitacion-entrenamiento/pdf-capacitacion-externa', Route::auth(['CapacitacionExternaController', 'pdfCapacitacionExternaCompleto']));

// Elemento 7
$r->addRoute('GET', '/comunicacion-participacion-consulta', Route::auth(['ComunicacionParticipacionConsultaController', 'index']));
$r->addRoute('GET', '/comunicacion-participacion-consulta/{year:\\d+}', Route::auth(['ComunicacionParticipacionConsultaController', 'index']));
$r->addRoute('GET', '/comunicacion-participacion-consulta/datatable-registro-comunicacion', Route::auth(['ComunicacionParticipacionConsultaController', 'datatableRegistroComunicacion']));
$r->addRoute('POST', '/comunicacion-participacion-consulta/create-registro-comunicacion', Route::auth(['ComunicacionParticipacionConsultaController', 'createRegistroComunicacion']));
$r->addRoute('POST', '/comunicacion-participacion-consulta/delete-registro-comunicacion', Route::auth(['ComunicacionParticipacionConsultaController', 'deleteRegistroComunicacion']));
$r->addRoute('POST', '/comunicacion-participacion-consulta/update-registro-comunicacion', Route::auth(['ComunicacionParticipacionConsultaController', 'updateRegistroComunicacion']));

$r->addRoute('POST', '/comunicacion-participacion-consulta/create-evidencia', Route::auth(['ComunicacionParticipacionConsultaController', 'createEvidencia']));
$r->addRoute('GET', '/comunicacion-participacion-consulta/get-evidencias/{id}', Route::auth(['ComunicacionParticipacionConsultaController', 'getEvidencias']));
$r->addRoute('POST', '/comunicacion-participacion-consulta/delete-evidencia', Route::auth(['ComunicacionParticipacionConsultaController', 'deleteEvidencia']));
$r->addRoute('GET', '/comunicacion-participacion-consulta/get-detalle-comunicacion/{id}', Route::auth(['ComunicacionParticipacionConsultaController', 'getDetalleComunicacion']));
$r->addRoute('GET', '/comunicacion-participacion-consulta/pdf-registro-comunicacion', Route::auth(['ComunicacionParticipacionConsultaController', 'pdfRegistroComunicacion']));

$r->addRoute('GET', '/comunicacion-participacion-consulta/datatable-quejas-sugerencias', Route::auth(['ComunicacionParticipacionConsultaController', 'datatableQuejasSugerencias']));
$r->addRoute('POST', '/comunicacion-participacion-consulta/create-quejas-sugerencias', Route::auth(['ComunicacionParticipacionConsultaController', 'createQuejaSugerencia']));
$r->addRoute('POST', '/comunicacion-participacion-consulta/delete-quejas-sugerencias', Route::auth(['ComunicacionParticipacionConsultaController', 'deleteQuejaSugerencia']));
$r->addRoute('GET', '/comunicacion-participacion-consulta/pdf-quejas-sugerencias/{id:\d+}', Route::auth(['ComunicacionParticipacionConsultaController', 'pdfQuejaSugerencia']));


// Elemento 8
$r->addRoute('GET', '/control-documentos-registros', Route::auth(['DocumentosRegistrosController', 'index']));
$r->addRoute('GET', '/control-documentos-registros/requisitos-legales', Route::auth(['DocumentosRegistrosController', 'requisitosLegales']));
$r->addRoute('GET', '/control-documentos-registros/pdf-requisitos-legales', Route::auth(['DocumentosRegistrosController', 'pdfRequisitosLegales']));
$r->addRoute('GET', '/control-documentos-registros/sistema-administracion', Route::auth(['DocumentosRegistrosController', 'sistemaAdministracion']));
$r->addRoute('GET', '/control-documentos-registros/pdf-sistema-administracion', Route::auth(['DocumentosRegistrosController', 'pdfSistemaAdministracion']));


// Elemento 9
$r->addRoute('GET', '/mejores-practicas-estandares', Route::auth(['MejoresPracticasEstandaresController', 'index']));
$r->addRoute('GET', '/mejores-practicas-estandares/datatable-diseno-construccion', Route::auth(['MejoresPracticasEstandaresController', 'datatableDisenoConstruccion']));
$r->addRoute('POST', '/mejores-practicas-estandares/create-diseno-construccion', Route::auth(['MejoresPracticasEstandaresController', 'createDisenoConstruccion']));
$r->addRoute('POST', '/mejores-practicas-estandares/delete-diseno-construccion', Route::auth(['MejoresPracticasEstandaresController', 'deleteDisenoConstruccion']));
$r->addRoute('GET', '/mejores-practicas-estandares/pdf-diseno-construccion', Route::auth(['MejoresPracticasEstandaresController', 'pdfDisenoConstruccion']));

$r->addRoute('GET', '/mejores-practicas-estandares/datatable-operacion-mantenimiento', Route::auth(['MejoresPracticasEstandaresController', 'datatableOperacionMantenimiento']));
$r->addRoute('POST', '/mejores-practicas-estandares/create-operacion-mantenimiento', Route::auth(['MejoresPracticasEstandaresController', 'createOperacionMantenimiento']));
$r->addRoute('POST', '/mejores-practicas-estandares/delete-operacion-mantenimiento', Route::auth(['MejoresPracticasEstandaresController', 'deleteOperacionMantenimiento']));
$r->addRoute('GET', '/mejores-practicas-estandares/pdf-operacion-mantenimiento', Route::auth(['MejoresPracticasEstandaresController', 'pdfOperacionMantenimiento']));

// Elemento 10
$r->addRoute('GET', '/control-actividades-procesos', Route::auth(['ControlActividadesProcesosController', 'index']));
//------ Programa Anual Mantenimiento
$r->addRoute('GET', '/control-actividades-procesos/programa-anual-mantenimiento', Route::auth(['ControlActividadesProcesosController', 'programaAnual']));
$r->addRoute('POST', '/control-actividades-procesos/create-programa-mantenimiento', Route::auth(['ControlActividadesProcesosController', 'createProgramaAnualMantenimiento']));

$r->addRoute('GET', '/control-actividades-procesos/programa-anual-mantenimiento/{id:\d+}', Route::auth(['ControlActividadesProcesosController', 'detalleProgramaAnual']));
$r->addRoute('GET', '/control-actividades-procesos/datatable-programa-anual-mantenimiento/{id:\d+}', Route::auth(['ControlActividadesProcesosController', 'datatableProgramaMantenimiento']));
$r->addRoute('GET', '/control-actividades-procesos/equipos-programa-anual-mantenimiento/{id:\d+}', Route::auth(['ControlActividadesProcesosController', 'equipoProgramaMantenimiento']));
$r->addRoute('POST', '/control-actividades-procesos/create-programa-anual-mantenimiento', Route::auth(['ControlActividadesProcesosController', 'createProgramaMantenimiento']));
$r->addRoute('POST', '/control-actividades-procesos/delete-programa-anual-mantenimiento', Route::auth(['ControlActividadesProcesosController', 'deleteProgramaMantenimiento']));
$r->addRoute('GET', '/control-actividades-procesos/get-programa-anual-mantenimiento/{id:\d+}', Route::auth(['ControlActividadesProcesosController', 'getProgramaMantenimiento']));
$r->addRoute('POST', '/control-actividades-procesos/update-programa-anual-mantenimiento', Route::auth(['ControlActividadesProcesosController', 'updateProgramaMantenimiento']));
$r->addRoute('GET', '/control-actividades-procesos/pdf-programa-anual-mantenimiento/{id:\d+}', Route::auth(['ControlActividadesProcesosController', 'pdfProgramaMantenimiento']));

//--- Configuracion Bitacoras
$r->addRoute('GET', '/control-actividades-procesos/configuracion-bitacora', Route::auth(['ConfiguracionBitacoraController', 'index']));
$r->addRoute('GET', '/control-actividades-procesos/datatable-configuracion-bitacora', Route::auth(['ConfiguracionBitacoraController', 'datatableConfiguracionBitacora']));
$r->addRoute('GET', '/control-actividades-procesos/get-trabajador-autorizado', Route::auth(['ConfiguracionBitacoraController', 'getTrabajadorAutorizado']));
$r->addRoute('POST', '/control-actividades-procesos/create-trabajador-autorizado', Route::auth(['ConfiguracionBitacoraController', 'createTrabajadorAutorizado']));
$r->addRoute('POST', '/control-actividades-procesos/delete-trabajador-autorizado', Route::auth(['ConfiguracionBitacoraController', 'deleteTrabajadorAutorizado']));

//---- RecepciÃ³n y Descarga del Producto
$r->addRoute('GET', '/control-actividades-procesos/recepcion-descarga-producto', Route::auth(['RecepcionDescargaProductoController', 'index']));
$r->addRoute('GET', '/control-actividades-procesos/recepcion-descarga-producto/datatable', Route::auth(['RecepcionDescargaProductoController', 'datatable']));
$r->addRoute('GET', '/control-actividades-procesos/recepcion-descarga-producto/pdf', Route::auth(['RecepcionDescargaProductoController', 'pdf']));


//Mantenimiento Preventivo
$r->addRoute('GET', '/control-actividades-procesos/mantenimiento-preventivo', Route::auth(['MantenimientoPreventivoController', 'index']));
$r->addRoute('GET', '/control-actividades-procesos/mantenimiento-preventivo/datatable', Route::auth(['MantenimientoPreventivoController', 'datatable']));
$r->addRoute('GET', '/control-actividades-procesos/mantenimiento-preventivo/pdf', Route::auth(['MantenimientoPreventivoController', 'pdf']));
$r->addRoute('GET', '/control-actividades-procesos/mantenimiento-preventivo/get', Route::auth(['MantenimientoPreventivoController', 'get']));
$r->addRoute('GET', '/control-actividades-procesos/mantenimiento-preventivo/evidencias/{id:\d+}', Route::auth(['MantenimientoPreventivoController', 'evidencias']));
$r->addRoute('GET', '/control-actividades-procesos/mantenimiento-preventivo/evidencias/descargar/{id:\d+}', Route::auth(['MantenimientoPreventivoController', 'descargarEvidencia']));
$r->addRoute('POST', '/control-actividades-procesos/mantenimiento-preventivo/evidencias/create', Route::auth(['MantenimientoPreventivoController', 'createEvidencia']));
$r->addRoute('POST', '/control-actividades-procesos/mantenimiento-preventivo/evidencias/delete', Route::auth(['MantenimientoPreventivoController', 'deleteEvidencia']));

//-------- Detector de Humo
$r->addRoute('GET', '/control-actividades-procesos/detector-humo', Route::auth(['DetectorHumoController', 'index']));
$r->addRoute('GET', '/control-actividades-procesos/detector-humo/datatable', Route::auth(['DetectorHumoController', 'datatable']));
$r->addRoute('POST', '/control-actividades-procesos/detector-humo/create', Route::auth(['DetectorHumoController', 'create']));
$r->addRoute('POST', '/control-actividades-procesos/detector-humo/delete', Route::auth(['DetectorHumoController', 'delete']));

//--------- Extintores
$r->addRoute('GET', '/control-actividades-procesos/extintores', Route::auth(['ExtintoresController', 'index']));
$r->addRoute('GET', '/control-actividades-procesos/extintores/datatable', Route::auth(['ExtintoresController', 'datatable']));
$r->addRoute('POST', '/control-actividades-procesos/extintores/create', Route::auth(['ExtintoresController', 'create']));
$r->addRoute('POST', '/control-actividades-procesos/extintores/update/{id:\d+}', Route::auth(['ExtintoresController', 'update']));
$r->addRoute('POST', '/control-actividades-procesos/extintores/delete', Route::auth(['ExtintoresController', 'delete']));

//------------Mantenimiento Correctivo
$r->addRoute('GET', '/control-actividades-procesos/mantenimiento-correctivo', Route::auth(['MantenimientoCorrectivoController', 'index']));
$r->addRoute('GET', '/control-actividades-procesos/mantenimiento-correctivo/datatable', Route::auth(['MantenimientoCorrectivoController', 'datatable']));
$r->addRoute('POST', '/control-actividades-procesos/mantenimiento-correctivo/update', Route::auth(['MantenimientoCorrectivoController', 'update']));
$r->addRoute('GET', '/control-actividades-procesos/mantenimiento-correctivo/pdf', Route::auth(['MantenimientoCorrectivoController', 'pdf']));
$r->addRoute('GET', '/control-actividades-procesos/mantenimiento-correctivo/evidencias/{id:\d+}', Route::auth(['MantenimientoCorrectivoController', 'evidencias']));
$r->addRoute('GET', '/control-actividades-procesos/mantenimiento-correctivo/evidencias/descargar/{id:\d+}', Route::auth(['MantenimientoCorrectivoController', 'descargarEvidencia']));
$r->addRoute('POST', '/control-actividades-procesos/mantenimiento-correctivo/evidencias/create', Route::auth(['MantenimientoCorrectivoController', 'createEvidencia']));
$r->addRoute('POST', '/control-actividades-procesos/mantenimiento-correctivo/evidencias/delete', Route::auth(['MantenimientoCorrectivoController', 'deleteEvidencia']));

// ------------ Calibracion de Equipos
$r->addRoute('GET', '/control-actividades-procesos/calibracion-equipos', Route::auth(['CalibracionEquiposController', 'index']));
$r->addRoute('GET', '/control-actividades-procesos/calibracion-equipos/configuracion-tanques', Route::auth(['TanqueAlmacenamientoController', 'index']));
$r->addRoute('GET', '/control-actividades-procesos/calibracion-equipos/configuracion-tanques/datatable', Route::auth(['TanqueAlmacenamientoController', 'datatable']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/configuracion-tanques/create', Route::auth(['TanqueAlmacenamientoController', 'create']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/configuracion-tanques/update', Route::auth(['TanqueAlmacenamientoController', 'update']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/configuracion-tanques/delete', Route::auth(['TanqueAlmacenamientoController', 'delete']));

$r->addRoute('GET', '/control-actividades-procesos/calibracion-equipos/configuracion-dispensario', Route::auth(['DispensarioController', 'index']));
$r->addRoute('GET', '/control-actividades-procesos/calibracion-equipos/configuracion-dispensario/datatable', Route::auth(['DispensarioController', 'datatable']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/configuracion-dispensario/create', Route::auth(['DispensarioController', 'create']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/configuracion-dispensario/delete', Route::auth(['DispensarioController', 'delete']));

$r->addRoute('GET', '/control-actividades-procesos/calibracion-equipos/configuracion-sondas-medicion', Route::auth(['SondasMedicionController', 'index']));
$r->addRoute('GET', '/control-actividades-procesos/calibracion-equipos/configuracion-sondas-medicion/datatable', Route::auth(['SondasMedicionController', 'datatable']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/configuracion-sondas-medicion/create', Route::auth(['SondasMedicionController', 'create']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/configuracion-sondas-medicion/update', Route::auth(['SondasMedicionController', 'update']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/configuracion-sondas-medicion/delete', Route::auth(['SondasMedicionController', 'delete']));

$r->addRoute('GET', '/control-actividades-procesos/calibracion-equipos/configuracion-jarra-patron', Route::auth(['JarraPatronController', 'index']));
$r->addRoute('GET', '/control-actividades-procesos/calibracion-equipos/configuracion-jarra-patron/datatable', Route::auth(['JarraPatronController', 'datatable']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/configuracion-jarra-patron/create', Route::auth(['JarraPatronController', 'create']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/configuracion-jarra-patron/update', Route::auth(['JarraPatronController', 'update']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/configuracion-jarra-patron/delete', Route::auth(['JarraPatronController', 'delete']));

$r->addRoute('GET', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos', Route::auth(['BitacoraCalibracionEquiposController', 'index']));
$r->addRoute('GET', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos/datatable', Route::auth(['BitacoraCalibracionEquiposController', 'datatable']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos/create', Route::auth(['BitacoraCalibracionEquiposController', 'create']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos/upload-resultado', Route::auth(['BitacoraCalibracionEquiposController', 'uploadResultado']));
$r->addRoute('GET', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos/detalle/{id:\d+}', Route::auth(['BitacoraCalibracionEquiposController', 'detalle']));
$r->addRoute('GET', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos/pdf', Route::auth(['BitacoraCalibracionEquiposController', 'pdf']));

$r->addRoute('GET', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-dispensario/{id:\d+}', Route::auth(['CalibracionDispensarioController', 'index']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-dispensario/update', Route::auth(['CalibracionDispensarioController', 'update']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-dispensario/delete', Route::auth(['CalibracionDispensarioController', 'delete']));
$r->addRoute('GET', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-dispensario/get-dispensarios', Route::auth(['CalibracionDispensarioController', 'getDispensarios']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-dispensario/create', Route::auth(['CalibracionDispensarioController', 'create']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-dispensario/finalizar', Route::auth(['CalibracionDispensarioController', 'finalizar']));

$r->addRoute('GET', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-sonda/{id:\d+}', Route::auth(['CalibracionSondaController', 'index']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-sonda/update', Route::auth(['CalibracionSondaController', 'update']));
$r->addRoute('GET', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-sonda/get-sondas', Route::auth(['CalibracionSondaController', 'getSondas']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-sonda/create', Route::auth(['CalibracionSondaController', 'create']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-sonda/delete', Route::auth(['CalibracionSondaController', 'delete']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-sonda/finalizar', Route::auth(['CalibracionSondaController', 'finalizar']));

$r->addRoute('GET', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-jarra-patron/{id:\d+}', Route::auth(['CalibracionJarraPatronController', 'index']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-jarra-patron/update', Route::auth(['CalibracionJarraPatronController', 'update']));
$r->addRoute('GET', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-jarra-patron/get-jarras', Route::auth(['CalibracionJarraPatronController', 'getJarras']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-jarra-patron/create', Route::auth(['CalibracionJarraPatronController', 'create']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-jarra-patron/delete', Route::auth(['CalibracionJarraPatronController', 'delete']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-jarra-patron/finalizar', Route::auth(['CalibracionJarraPatronController', 'finalizar']));

$r->addRoute('GET', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-tanques-almacenamiento/{id:\d+}', Route::auth(['CalibracionTanquesController', 'index']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-tanques-almacenamiento/update', Route::auth(['CalibracionTanquesController', 'update']));
$r->addRoute('GET', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-tanques-almacenamiento/get-tanques', Route::auth(['CalibracionTanquesController', 'getTanques']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-tanques-almacenamiento/create', Route::auth(['CalibracionTanquesController', 'create']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-tanques-almacenamiento/delete', Route::auth(['CalibracionTanquesController', 'delete']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-tanques-almacenamiento/upload-resultado', Route::auth(['CalibracionTanquesController', 'uploadResultado']));
$r->addRoute('POST', '/control-actividades-procesos/calibracion-equipos/bitacora-calibracion-equipos-tanques-almacenamiento/finalizar', Route::auth(['CalibracionTanquesController', 'finalizar']));

$r->addRoute('GET', '/control-actividades-procesos/bitacora-dispensario', Route::auth(['BitacoraDispensarioController', 'index']));
$r->addRoute('GET', '/control-actividades-procesos/bitacora-dispensario/datatable', Route::auth(['BitacoraDispensarioController', 'datatable']));
$r->addRoute('GET', '/control-actividades-procesos/bitacora-dispensario/catalogos', Route::auth(['BitacoraDispensarioController', 'catalogos']));
$r->addRoute('POST', '/control-actividades-procesos/bitacora-dispensario/create', Route::auth(['BitacoraDispensarioController', 'create']));
$r->addRoute('POST', '/control-actividades-procesos/bitacora-dispensario/delete', Route::auth(['BitacoraDispensarioController', 'delete']));
$r->addRoute('GET', '/control-actividades-procesos/bitacora-dispensario/excel', Route::auth(['BitacoraDispensarioController', 'excel']));

$r->addRoute('GET', '/control-actividades-procesos/bitacora-residuos-peligrosos', Route::auth(['BitacoraResiduosController', 'index']));
$r->addRoute('GET', '/control-actividades-procesos/bitacora-residuos-peligrosos/datatable', Route::auth(['BitacoraResiduosController', 'datatable']));
$r->addRoute('GET', '/control-actividades-procesos/bitacora-residuos-peligrosos/pdf', Route::auth(['BitacoraResiduosController', 'pdf']));

$r->addRoute('GET', '/control-actividades-procesos/bitacora-mantenimiento', Route::auth(['BitacoraMantenimientoController', 'index']));
$r->addRoute('GET', '/control-actividades-procesos/bitacora-mantenimiento-quincenal', Route::auth(['BitacoraMantenimientoController', 'mantenimientoQuincenal']));
$r->addRoute('GET', '/control-actividades-procesos/bitacora-mantenimiento-quincenal/{year:\d+}', Route::auth(['BitacoraMantenimientoController', 'mantenimientoQuincenal']));
$r->addRoute('GET', '/control-actividades-procesos/bitacora-mantenimiento-quincenal/datatable', Route::auth(['BitacoraMantenimientoController', 'datatable']));
$r->addRoute('POST', '/control-actividades-procesos/bitacora-mantenimiento-quincenal/create', Route::auth(['BitacoraMantenimientoController', 'create']));
$r->addRoute('POST', '/control-actividades-procesos/bitacora-mantenimiento-quincenal/delete', Route::auth(['BitacoraMantenimientoController', 'delete']));
$r->addRoute('POST', '/control-actividades-procesos/bitacora-mantenimiento-quincenal/update', Route::auth(['BitacoraMantenimientoController', 'update']));

// Elemento 11
$r->addRoute('GET', '/integridad-mecanica-aseguramiento', Route::auth(['IntegridadMecanicaController', 'index']));
$r->addRoute('GET', '/integridad-mecanica-aseguramiento/datatable-equipo-critico', Route::auth(['IntegridadMecanicaController', 'datatableEquipoCritico']));
$r->addRoute('POST', '/integridad-mecanica-aseguramiento/delete-equipo-critico', Route::auth(['IntegridadMecanicaController', 'deleteEquipoCritico']));
$r->addRoute('POST', '/integridad-mecanica-aseguramiento/baja-equipo-critico', Route::auth(['IntegridadMecanicaController', 'bajaEquipoCritico']));
$r->addRoute('POST', '/integridad-mecanica-aseguramiento/create-equipo-critico', Route::auth(['IntegridadMecanicaController', 'createEquipoCritico']));
$r->addRoute('GET', '/integridad-mecanica-aseguramiento/pdf-equipo-critico', Route::auth(['IntegridadMecanicaController', 'pdfEquipoCritico']));
$r->addRoute('GET', '/integridad-mecanica-aseguramiento/bitacoras', Route::auth(['IntegridadMecanicaController', 'bitacoras']));

// Elemento 12
$r->addRoute('GET', '/seguridad-contratistas', Route::auth(['SeguridadContratistasController', 'index']));
$r->addRoute('GET', '/seguridad-contratistas/{year:\d+}', Route::auth(['SeguridadContratistasController', 'index']));
$r->addRoute('GET', '/seguridad-contratistas/datatable/{year:\d+}', Route::auth(['SeguridadContratistasController', 'datatable']));
$r->addRoute('GET', '/seguridad-contratistas/datatable', Route::auth(['SeguridadContratistasController', 'datatable']));
$r->addRoute('POST', '/seguridad-contratistas/create', Route::auth(['SeguridadContratistasController', 'create']));
$r->addRoute('POST', '/seguridad-contratistas/update', Route::auth(['SeguridadContratistasController', 'update']));
$r->addRoute('POST', '/seguridad-contratistas/delete', Route::auth(['SeguridadContratistasController', 'delete']));

$r->addRoute('GET', '/seguridad-contratistas/formato12/{id:\d+}', Route::auth(['SeguridadContratistasController', 'formato12']));
$r->addRoute('POST', '/seguridad-contratistas/formato12/update', Route::auth(['SeguridadContratistasController', 'updateFormato12']));
$r->addRoute('POST', '/seguridad-contratistas/formato12/trabajador/create', Route::auth(['SeguridadContratistasController', 'createTrabajador']));
$r->addRoute('POST', '/seguridad-contratistas/formato12/trabajador/delete', Route::auth(['SeguridadContratistasController', 'deleteTrabajador']));
$r->addRoute('POST', '/seguridad-contratistas/formato12/encargado/create', Route::auth(['SeguridadContratistasController', 'createEncargado']));
$r->addRoute('POST', '/seguridad-contratistas/formato12/encargado/delete', Route::auth(['SeguridadContratistasController', 'deleteTrabajador']));
$r->addRoute('POST', '/seguridad-contratistas/formato12/procedimiento/update', Route::auth(['SeguridadContratistasController', 'updateProcedimiento']));
$r->addRoute('GET', '/seguridad-contratistas/formato12/pdf/{id:\d+}', Route::auth(['SeguridadContratistasController', 'pdfFormato12']));

$r->addRoute('GET', '/seguridad-contratistas/formato13/{id:\d+}', Route::auth(['SeguridadContratistasController', 'formato13']));

$r->addRoute('GET', '/seguridad-contratistas/formato14/{id:\d+}', Route::auth(['SeguridadContratistasController', 'formato14']));
$r->addRoute('POST', '/seguridad-contratistas/formato14/update', Route::auth(['SeguridadContratistasController', 'updateFormato14']));

$r->addRoute('GET', '/seguridad-contratistas/formato15/{id:\d+}', Route::auth(['SeguridadContratistasController', 'formato15']));
$r->addRoute('POST', '/seguridad-contratistas/formato15/update', Route::auth(['SeguridadContratistasController', 'updateFormato15']));
$r->addRoute('GET', '/seguridad-contratistas/formato15/pdf/{id:\d+}', Route::auth(['SeguridadContratistasController', 'pdfFormato15']));

$r->addRoute('GET', '/seguridad-contratistas/carta-responsiva/id/{id:\d+}', Route::auth(['SeguridadContratistasController', 'cartaResponsiva']));
$r->addRoute('POST', '/seguridad-contratistas/carta-responsiva/update', Route::auth(['SeguridadContratistasController', 'updateCartaResponsiva']));
$r->addRoute('GET', '/seguridad-contratistas/carta-responsiva/pdf/{id:\d+}', Route::auth(['SeguridadContratistasController', 'pdfCartaResponsiva']));

// Elemento 13
$r->addRoute('GET', '/preparacion-emergencias', Route::auth(['PreparacionEmergenciasController', 'index']));

$r->addRoute('GET', '/preparacion-emergencias/protocolo/get', Route::auth(['PreparacionEmergenciasController', 'protocoloGet']));
$r->addRoute('POST', '/preparacion-emergencias/protocolo/create', Route::auth(['PreparacionEmergenciasController', 'protocoloCreate']));
$r->addRoute('POST', '/preparacion-emergencias/protocolo/update', Route::auth(['PreparacionEmergenciasController', 'protocoloUpdate']));
$r->addRoute('POST', '/preparacion-emergencias/protocolo/delete', Route::auth(['PreparacionEmergenciasController', 'protocoloDelete']));

$r->addRoute('GET', '/preparacion-emergencias/protocolo/anexos/get/{id:\d+}', Route::auth(['PreparacionEmergenciasController', 'anexosGet']));
$r->addRoute('POST', '/preparacion-emergencias/protocolo/anexos/create', Route::auth(['PreparacionEmergenciasController', 'anexoCreate']));
$r->addRoute('POST', '/preparacion-emergencias/protocolo/anexos/delete', Route::auth(['PreparacionEmergenciasController', 'anexoDelete']));


$r->addRoute('GET', '/preparacion-emergencias/telefonos/get', Route::auth(['PreparacionEmergenciasController', 'telefonosGet']));
$r->addRoute('POST', '/preparacion-emergencias/telefonos/create', Route::auth(['PreparacionEmergenciasController', 'telefonosCreate']));
$r->addRoute('POST', '/preparacion-emergencias/telefonos/update', Route::auth(['PreparacionEmergenciasController', 'telefonosUpdate']));
$r->addRoute('POST', '/preparacion-emergencias/telefonos/delete', Route::auth(['PreparacionEmergenciasController', 'telefonosDelete']));

$r->addRoute('GET', '/preparacion-emergencias/simulacro/datatable', Route::auth(['PreparacionEmergenciasController', 'simulacroDatatable']));
$r->addRoute('POST', '/preparacion-emergencias/simulacro/create', Route::auth(['PreparacionEmergenciasController', 'simulacroCreate']));
$r->addRoute('POST', '/preparacion-emergencias/simulacro/update', Route::auth(['PreparacionEmergenciasController', 'simulacroUpdate']));
$r->addRoute('POST', '/preparacion-emergencias/simulacro/delete', Route::auth(['PreparacionEmergenciasController', 'simulacroDelete']));
$r->addRoute('GET', '/preparacion-emergencias/simulacro/pdf', Route::auth(['PreparacionEmergenciasController', 'simulacroPdf']));

$r->addRoute('GET', '/preparacion-emergencias/simulacro/personal/get/{id:\d+}', Route::auth(['PreparacionEmergenciasController', 'personalGet']));
$r->addRoute('GET', '/preparacion-emergencias/simulacro/personal/usuarios/{id:\d+}', Route::auth(['PreparacionEmergenciasController', 'personalUsuarios']));
$r->addRoute('POST', '/preparacion-emergencias/simulacro/personal/create', Route::auth(['PreparacionEmergenciasController', 'personalCreate']));
$r->addRoute('POST', '/preparacion-emergencias/simulacro/personal/delete', Route::auth(['PreparacionEmergenciasController', 'personalDelete']));

$r->addRoute('GET', '/preparacion-emergencias/simulacro/resumen/get/{id:\d+}', Route::auth(['PreparacionEmergenciasController', 'resumenGet']));
$r->addRoute('POST', '/preparacion-emergencias/simulacro/resumen/create', Route::auth(['PreparacionEmergenciasController', 'resumenCreate']));

$r->addRoute('POST', '/preparacion-emergencias/simulacro/evaluacion/create', Route::auth(['PreparacionEmergenciasController', 'evaluacionCreate']));


// Elemento 14
$r->addRoute('GET', '/monitoreo-verificacion-evaluacion', Route::auth(['MonitoreoVerificacionEvaluacionController', 'index']));
$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/{year:\\d+}', Route::auth(['MonitoreoVerificacionEvaluacionController', 'index']));
$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/buscar-indicadores', Route::auth(['MonitoreoVerificacionEvaluacionController', 'buscarIndicadores']));
$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/descargar-revision-resultados-detalle/{id:\d+}', Route::auth(['MonitoreoVerificacionEvaluacionController', 'revisionResultadoPdf']));

$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/implementacion-sa', Route::auth(['ImplementacionSAController', 'index']));
$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/implementacion-sa/datatable', Route::auth(['ImplementacionSAController', 'datatable']));
$r->addRoute('POST', '/monitoreo-verificacion-evaluacion/implementacion-sa/create', Route::auth(['ImplementacionSAController', 'create']));
$r->addRoute('POST', '/monitoreo-verificacion-evaluacion/implementacion-sa/update', Route::auth(['ImplementacionSAController', 'update']));
$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/implementacion-sa/get/{id:\d+}', Route::auth(['ImplementacionSAController', 'get']));

$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/ventas-mes', Route::auth(['MonitoreoVerificacionEvaluacionController', 'indexVentasMes']));
$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/ventas-mes/{year:\\d+}', Route::auth(['MonitoreoVerificacionEvaluacionController', 'indexVentasMes']));
$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/ventas-mes/get', Route::auth(['MonitoreoVerificacionEvaluacionController', 'getVentasMes']));

$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/calibracion-verificacion-mantenimiento-equipos', Route::auth(['CalibracionVerificacionMantenimientoController', 'index']));
$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/calibracion-verificacion-mantenimiento-equipos/get-equipos-calibracion', Route::auth(['CalibracionVerificacionMantenimientoController', 'getEquiposCalibracion']));
$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/calibracion-verificacion-mantenimiento-equipos/pdf-equipos-calibracion', Route::auth(['CalibracionVerificacionMantenimientoController', 'pdfEquiposCalibracion']));
$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/calibracion-verificacion-mantenimiento-equipos/get-calendario-calibracion', Route::auth(['CalibracionVerificacionMantenimientoController', 'getCalendarioCalibracion']));
$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/calibracion-verificacion-mantenimiento-equipos/pdf-calendario-calibracion', Route::auth(['CalibracionVerificacionMantenimientoController', 'pdfCalendarioCalibracion']));

$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/evaluacion-cumplimiento-requisitos-legales', Route::auth(['EvaluacionRequisitosLegalesController', 'index']));
$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/evaluacion-cumplimiento-requisitos-legales/pdf', Route::auth(['EvaluacionRequisitosLegalesController', 'pdf']));
$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/evaluacion-cumplimiento-requisitos-legales/datatable', Route::auth(['EvaluacionRequisitosLegalesController', 'datatable']));
$r->addRoute('POST', '/monitoreo-verificacion-evaluacion/evaluacion-cumplimiento-requisitos-legales/create', Route::auth(['EvaluacionRequisitosLegalesController', 'create']));
$r->addRoute('POST', '/monitoreo-verificacion-evaluacion/evaluacion-cumplimiento-requisitos-legales/delete', Route::auth(['EvaluacionRequisitosLegalesController', 'delete']));

$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/atencion-hallazgos', Route::auth(['AtencionHallazgoController', 'index']));
$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/atencion-hallazgos/datatable', Route::auth(['AtencionHallazgoController', 'datatable']));
$r->addRoute('POST', '/monitoreo-verificacion-evaluacion/atencion-hallazgos/create', Route::auth(['AtencionHallazgoController', 'create']));
$r->addRoute('POST', '/monitoreo-verificacion-evaluacion/atencion-hallazgos/delete', Route::auth(['AtencionHallazgoController', 'delete']));
$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/atencion-hallazgos/pdf/{id:\d+}', Route::auth(['AtencionHallazgoController', 'pdf']));
$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/descargar-programa-implementacion-s-a', Route::auth(['AtencionHallazgoController', 'descargarProgramaImplementacion']));

$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/atencion-hallazgos/nuevo/{id:\d+}', Route::auth(['AtencionHallazgoNuevoController', 'index']));
$r->addRoute('POST', '/monitoreo-verificacion-evaluacion/atencion-hallazgos/update-encabezados', Route::auth(['AtencionHallazgoNuevoController', 'updateEncabezados']));
$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/atencion-hallazgos/detalle/{id:\d+}', Route::auth(['AtencionHallazgoNuevoController', 'detalle']));
$r->addRoute('POST', '/monitoreo-verificacion-evaluacion/atencion-hallazgos/delete-hallazgo', Route::auth(['AtencionHallazgoNuevoController', 'deleteHallazgo']));
$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/atencion-hallazgos/sasisopa', Route::auth(['AtencionHallazgoNuevoController', 'sasisopaList']));
$r->addRoute('POST', '/monitoreo-verificacion-evaluacion/atencion-hallazgos/create-detalle', Route::auth(['AtencionHallazgoNuevoController', 'createDetalle']));
$r->addRoute('POST', '/monitoreo-verificacion-evaluacion/atencion-hallazgos/update-detalle', Route::auth(['AtencionHallazgoNuevoController', 'updateDetalle']));

$r->addRoute('GET', '/monitoreo-verificacion-evaluacion/atencion-hallazgos/evidencias/{id:\d+}', Route::auth(['AtencionHallazgoNuevoController', 'evidencias']));
$r->addRoute('POST', '/monitoreo-verificacion-evaluacion/atencion-hallazgos/evidencia/create', Route::auth(['AtencionHallazgoNuevoController', 'createEvidencia']));
$r->addRoute('POST', '/monitoreo-verificacion-evaluacion/atencion-hallazgos/evidencia/delete', Route::auth(['AtencionHallazgoNuevoController', 'deleteEvidencia']));

// Elemento 15
$r->addRoute('GET', '/auditorias', Route::auth(['AuditoriasController', 'index']));
$r->addRoute('GET', '/auditorias/programa', Route::auth(['AuditoriasController', 'programa']));
$r->addRoute('GET', '/auditorias/programa/formato', Route::auth(['AuditoriasController', 'formatoAuditorias']));
$r->addRoute('GET', '/auditorias/programa/pdf/{yearInicio:\d+}/{yearFin:\d+}', Route::auth(['AuditoriasController', 'formatpPdfAuditorias']));

$r->addRoute('GET', '/auditorias/interna', Route::auth(['AuditoriasController', 'interna']));
$r->addRoute('GET', '/auditorias/interna/datatable', Route::auth(['AuditoriasController', 'datatable']));
$r->addRoute('POST', '/auditorias/interna/create', Route::auth(['AuditoriasController', 'createInterna']));
$r->addRoute('POST', '/auditorias/interna/delete', Route::auth(['AuditoriasController', 'deleteInterna']));
$r->addRoute('POST', '/auditorias/interna/formato024', Route::auth(['AuditoriasController', 'uploadFormato024']));
$r->addRoute('POST', '/auditorias/interna/formato025', Route::auth(['AuditoriasController', 'uploadFormato025']));
$r->addRoute('GET', '/auditorias/interna/anexos', Route::auth(['AuditoriasController', 'anexos']));
$r->addRoute('POST', '/auditorias/interna/anexos/create', Route::auth(['AuditoriasController', 'createAnexo']));

$r->addRoute('GET', '/auditorias/externa', Route::auth(['AuditoriasController', 'externa']));
$r->addRoute('GET', '/auditorias/externa/datatable', Route::auth(['AuditoriasController', 'datatableExterna']));
$r->addRoute('POST', '/auditorias/externa/create', Route::auth(['AuditoriasController', 'createExterna']));
$r->addRoute('POST', '/auditorias/externa/delete', Route::auth(['AuditoriasController', 'deleteExterna']));
$r->addRoute('POST', '/auditorias/externa/formato024', Route::auth(['AuditoriasController', 'uploadExternaFormato024']));
$r->addRoute('POST', '/auditorias/externa/formato025', Route::auth(['AuditoriasController', 'uploadExternaFormato025']));
$r->addRoute('GET', '/auditorias/externa/asea', Route::auth(['AuditoriasController', 'asea']));
$r->addRoute('POST', '/auditorias/externa/asea/create', Route::auth(['AuditoriasController', 'createAsea']));

// Elemento 16
$r->addRoute('GET', '/investigacion-incidentes-accidentes', Route::auth(['IncidentesAccidentesController', 'index']));
$r->addRoute('GET', '/investigacion-incidentes-accidentes/datatable', Route::auth(['IncidentesAccidentesController', 'datatableInvestigaciones']));
$r->addRoute('POST', '/investigacion-incidentes-accidentes/create', Route::auth(['IncidentesAccidentesController', 'createInvestigacion']));
$r->addRoute('POST', '/investigacion-incidentes-accidentes/delete', Route::auth(['IncidentesAccidentesController', 'deleteInvestigacion']));

$r->addRoute('GET', '/investigacion-incidentes-accidentes/grupo', Route::auth(['IncidentesAccidentesController', 'grupoInterdiciplinario']));
$r->addRoute('POST', '/investigacion-incidentes-accidentes/grupo/create', Route::auth(['IncidentesAccidentesController', 'createGrupoInterdiciplinario']));

$r->addRoute('POST', '/investigacion-incidentes-accidentes/formato026', Route::auth(['IncidentesAccidentesController', 'uploadFormato026']));
$r->addRoute('POST', '/investigacion-incidentes-accidentes/formatoTercer', Route::auth(['IncidentesAccidentesController', 'uploadFormatoTercer']));
$r->addRoute('GET', '/investigacion-incidentes-accidentes/pdf', Route::auth(['IncidentesAccidentesController', 'pdfInvestigacion']));


$r->addRoute('GET', '/investigacion-incidentes-accidentes/no/datatableNoAccidentes', Route::auth(['IncidentesAccidentesController', 'datatableNoAccidentes']));
$r->addRoute('POST', '/investigacion-incidentes-accidentes/no/create', Route::auth(['IncidentesAccidentesController', 'createNoAccidente']));
$r->addRoute('POST', '/investigacion-incidentes-accidentes/no/update', Route::auth(['IncidentesAccidentesController', 'updateNoAccidente']));
$r->addRoute('POST', '/investigacion-incidentes-accidentes/no/delete', Route::auth(['IncidentesAccidentesController', 'deleteNoAccidentes']));
$r->addRoute('GET', '/investigacion-incidentes-accidentes/no/pdf', Route::auth(['IncidentesAccidentesController', 'pdfNoAccidentes']));

// Elemento 17
$r->addRoute('GET', '/revision-resultados', Route::auth(['RevisionResultadosController', 'index']));
$r->addRoute('GET', '/revision-resultados/{year:\\d+}', Route::auth(['RevisionResultadosController', 'index']));
$r->addRoute('GET', '/revision-resultados/datatable', Route::auth(['RevisionResultadosController', 'datatable']));
$r->addRoute('POST', '/revision-resultados/create', Route::auth(['RevisionResultadosController', 'create']));
$r->addRoute('POST', '/revision-resultados/update', Route::auth(['RevisionResultadosController', 'update']));
$r->addRoute('POST', '/revision-resultados/delete', Route::auth(['RevisionResultadosController', 'delete']));

// Elemento 18
$r->addRoute('GET', '/informes-desempeno', Route::auth(['InformeDesempenoController', 'index']));
$r->addRoute('GET', '/informes-desempeno/evaluacion/datatable', Route::auth(['InformeDesempenoController', 'datatableEvaluacion']));
$r->addRoute('POST', '/informes-desempeno/evaluacion/create', Route::auth(['InformeDesempenoController', 'createEvaluacion']));
$r->addRoute('POST', '/informes-desempeno/evaluacion/update', Route::auth(['InformeDesempenoController', 'updateEvaluacion']));
$r->addRoute('POST', '/informes-desempeno/evaluacion/delete', Route::auth(['InformeDesempenoController', 'deleteEvaluacion']));

$r->addRoute('GET', '/informes-desempeno/implementacion/datatable', Route::auth(['InformeDesempenoController', 'datatableImplementacion']));
$r->addRoute('POST', '/informes-desempeno/implementacion/create', Route::auth(['InformeDesempenoController', 'createImplementacion']));
$r->addRoute('POST', '/informes-desempeno/implementacion/delete', Route::auth(['InformeDesempenoController', 'deleteImplementacion']));
$r->addRoute('GET', '/informes-desempeno/implementacion/pdf/{id:\d+}', Route::auth(['InformeDesempenoController', 'pdfImplementacion']));

$r->addRoute('GET', '/informes-desempeno/implementacion/editar/{id:\d+}', Route::auth(['InformeDesempenoController', 'indexEditar']));
$r->addRoute('GET', '/informes-desempeno/implementacion/editar/datatable/{id:\d+}', Route::auth(['InformeDesempenoController', 'editarImplementacionDatatable']));

$r->addRoute('POST', '/informes-desempeno/implementacion/editar/fecha-reporte', Route::auth(['InformeDesempenoController', 'updateFechaReporte']));
$r->addRoute('POST', '/informes-desempeno/implementacion/editar/fecha-implementacion', Route::auth(['InformeDesempenoController', 'updateFechaImplementacion']));
$r->addRoute('POST', '/informes-desempeno/implementacion/editar/descripcion', Route::auth(['InformeDesempenoController', 'updateDescripcionImplementacion']));
$r->addRoute('POST', '/informes-desempeno/implementacion/editar/observacion', Route::auth(['InformeDesempenoController', 'updateObservacionImplementacion']));
$r->addRoute('POST', '/informes-desempeno/implementacion/editar/informacion', Route::auth(['InformeDesempenoController', 'updateInformacionImplementacion']));
$r->addRoute('POST', '/informes-desempeno/implementacion/create/puesto', Route::auth(['InformeDesempenoController', 'createPuestoImplementacion']));
$r->addRoute('POST', '/informes-desempeno/implementacion/delete/puesto', Route::auth(['InformeDesempenoController', 'deletePuestoImplementacion']));

// Otros
$r->addRoute('GET', '/calendario', Route::auth(['CalendarioController', 'index']));
$r->addRoute('GET', '/calendario/eventos', Route::auth(['CalendarioController', 'eventos']));
$r->addRoute('GET', '/calendario/dia', Route::auth(['CalendarioController', 'dia']));
$r->addRoute('GET', '/calendario/detalle', Route::auth(['CalendarioController', 'detalle']));
$r->addRoute('POST', '/calendario/actividad/abrir', Route::auth(['CalendarioController', 'abrirActividad']));
$r->addRoute('POST', '/calendario/curso/reagendar', Route::auth(['CalendarioController', 'reagendar']));
$r->addRoute('GET', '/calendario/actividades', Route::auth(['CalendarioController', 'actividadesDisponibles']));
$r->addRoute('POST', '/calendario/actividad/create', Route::auth(['CalendarioController', 'createActividad']));

$r->addRoute('GET', '/programa-implementacion', Route::auth(['SasisopaController', 'programaImplementacion']));

//--------- Comunicados
$r->addRoute('GET', '/comunicados', Route::auth(['ComunicadosController', 'index']));
$r->addRoute('GET', '/comunicados/datatable', Route::auth(['ComunicadosController', 'datatable']));
$r->addRoute('POST', '/comunicados/create', Route::auth(['ComunicadosController', 'create']));
$r->addRoute('POST', '/comunicados/delete', Route::auth(['ComunicadosController', 'delete']));
//------------------------------------------------

//----------- CONSULTA TU SASISOPA
$r->addRoute('GET', '/consulta', Route::auth(['SasisopaController', 'consultaSasisopa']));
$r->addRoute('GET', '/consulta/datatable', Route::auth(['SasisopaController', 'datatableConsulta']));
//------------------------------------------------

$r->addRoute('GET', '/reporte-diario', Route::auth(['ReporteDiarioController', 'index']));
$r->addRoute('GET', '/reporte-diario/meses', Route::auth(['ReporteDiarioController', 'meses']));
$r->addRoute('GET', '/reporte-diario/{mes:\d+}/{year:\d+}', Route::auth(['ReporteDiarioController', 'reporteMes']));
$r->addRoute('GET', '/reporte-diario/pdf', Route::auth(['ReporteDiarioController', 'reportePdf']));
$r->addRoute('GET', '/reporte-diario/mes/datatable', Route::auth(['ReporteDiarioController', 'datatableMes']));

$r->addRoute('GET', '/reporte-diario/facturas/{year:\d+}', Route::auth(['ReporteDiarioController', 'facturas']));
$r->addRoute('GET', '/reporte-diario/facturas/get/{year:\d+}', Route::auth(['ReporteDiarioController', 'getFacturas']));
$r->addRoute('POST', '/reporte-diario/facturas/guardar', Route::auth(['ReporteDiarioController', 'guardarFacturas']));

$r->addRoute('GET', '/reporte-diario/mensajes/{id:\d+}/{fecha:\d+}', Route::auth(['ReporteDiarioController', 'getMensajes']));
$r->addRoute('POST', '/reporte-diario/mensajes/create', Route::auth(['ReporteDiarioController', 'guardarMensaje']));

$r->addRoute('GET', '/reporte-diario/nuevo/{mes:\d+}/{year:\d+}', Route::auth(['ReporteDiarioController', 'reporteMesNuevo']));
$r->addRoute('GET', '/reporte-diario/editar/{idmes:\d+}/{idfecha:\d+}', Route::auth(['ReporteDiarioController', 'reporteMesEditar']));

$r->addRoute('GET', '/reporte-diario/nuevo/base-reporte-diario', Route::auth(['ReporteDiarioController', 'baseReporteDiario']));
$r->addRoute('GET', '/reporte-diario/editar/base/{idmes:\d+}/{fecha}', Route::auth(['ReporteDiarioController', 'baseReporteDiarioEditar']));

$r->addRoute('POST', '/reporte-diario/nuevo/create', Route::auth(['ReporteDiarioController', 'createReporteDiario']));
$r->addRoute('POST', '/reporte-diario/editar/update', Route::auth(['ReporteDiarioController', 'updateReporteDiario']));

//------------------- CURSOS
$r->addRoute('GET', '/cursos', Route::auth(['CursosController', 'cursosIndex']));
$r->addRoute('GET', '/cursos/modulos/get', Route::auth(['CursosController', 'getModulos']));
$r->addRoute('GET', '/cursos/pendientes/get', Route::auth(['CursosController', 'getCursosPendientes']));
$r->addRoute('GET', '/cursos/iniciar/{id:\d+}', Route::auth(['CursosController', 'cursosIniciar']));
$r->addRoute('GET', '/cursos/evaluacion/{id:\d+}', Route::auth(['CursosController', 'cursosEvaluacion']));
$r->addRoute('GET', '/cursos/evaluacion/get/{id:\d+}', Route::auth(['CursosController', 'getEvaluacion']));
$r->addRoute('POST', '/cursos/evaluacion/respuesta', Route::auth(['CursosController', 'guardarRespuesta']));
$r->addRoute('POST', '/cursos/evaluacion/finalizar', Route::auth(['CursosController', 'finalizarEvaluacion']));

$r->addRoute('GET', '/cursos/modulos/{id:\d+}', Route::auth(['CursosController', 'cursosModulos']));
$r->addRoute('GET', '/cursos/modulos/temas/{idModulo:\d+}', Route::auth(['CursosController', 'detalleTema']));

//----------------- CAMBIO DE PRECIO --------------
$r->addRoute('GET', '/cambio-precio', Route::auth(['CambioPrecioController', 'index']));
$r->addRoute('GET', '/cambio-precio/datetable', Route::auth(['CambioPrecioController', 'datetable']));
$r->addRoute('POST', '/cambio-precio/create', Route::auth(['CambioPrecioController', 'create']));
$r->addRoute('POST', '/cambio-precio/sync-web', Route::auth(['CambioPrecioController', 'syncWeb']));
$r->addRoute('POST', '/cambio-precio/delete', Route::auth(['CambioPrecioController', 'delete']));
});

// ---------------- SGM ----------------
$r->addGroup('/sgm', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['SgmController', 'index']));
$r->addRoute('GET', '/calendario', Route::auth(['CalendarioController', 'sgmIndex']));
$r->addRoute('GET', '/cursos', Route::auth(['CursosController', 'cursosSgmIndex']));

//-------------- Resision ----------
$r->addRoute('POST', '/revision/create', Route::auth(['SgmRevisionController', 'createRevision']));
$r->addRoute('GET', '/revision/datatable', Route::auth(['SgmRevisionController', 'datatable']));
$r->addRoute('POST', '/revision/delete', Route::auth(['SgmRevisionController', 'deleteRevision']));
$r->addRoute('GET', '/revision/detalle/{id:\d+}', Route::auth(['SgmRevisionController', 'detalleRevision']));
$r->addRoute('GET', '/revision/editar/{id:\d+}', Route::auth(['SgmRevisionController', 'revisionIndex']));
$r->addRoute('POST', '/revision/finalizar', Route::auth(['SgmRevisionController', 'finalizarRevision']));
$r->addRoute('GET', '/revision/pdf/{id:\d+}', Route::auth(['SgmRevisionController', 'pdfRevision']));
$r->addRoute('POST', '/revision/update', Route::auth(['SgmRevisionController', 'updateRevision']));
$r->addRoute('POST', '/revision/update-detalle', Route::auth(['SgmRevisionController', 'updateRevisionDetalle']));        //-------------- Resision ----------

//---------- 1. Estructura del sistema de Medicion --------------------------------------
$r->addRoute('GET', '/estructura-sistema-medicion', Route::auth(['SgmEstructuraController', 'index']));        //---------- 1. Estructura del sistema de Medicion --------------------------------------

//---------- 2. CONTROL DEL DOCUMENTAL DEL SISTEMA DE GESTION DE MEDICIÃ“N --------------------
$r->addRoute('GET', '/control-documental-sistema-gestion-medicion', Route::auth(['SgmControlDocumentalController', 'index']));
$r->addRoute('GET', '/control-documental-sistema-gestion-medicion/documentos', Route::auth(['SgmControlDocumentalController', 'documentos']));
$r->addRoute('GET', '/control-documental-sistema-gestion-medicion/pdf', Route::auth(['SgmControlDocumentalController', 'pdf']));        //---------- 2. CONTROL DEL DOCUMENTAL DEL SISTEMA DE GESTION DE MEDICIÃ“N --------------------

//---------- 3. RESPONSABILIDADES DE LA DIRECCION ---------------------------------------------
$r->addRoute('GET', '/responsabilidades-direccion', Route::auth(['SgmResponsabilidadDireccionController', 'index']));
$r->addRoute('GET', '/responsabilidades-direccion/datatable-politica', Route::auth(['SgmResponsabilidadDireccionController', 'politicas']));
$r->addRoute('POST', '/responsabilidades-direccion/delete-politica', Route::auth(['SgmResponsabilidadDireccionController', 'deletePolitica']));
$r->addRoute('GET', '/responsabilidades-direccion/politica-sgm', Route::auth(['SgmResponsabilidadDireccionController', 'politicaIndex']));
$r->addRoute('POST', '/responsabilidades-direccion/politica-sgm/create', Route::auth(['SgmResponsabilidadDireccionController', 'guardarPolitica']));
$r->addRoute('GET', '/responsabilidades-direccion/politica-sgm/detalle', Route::auth(['SgmResponsabilidadDireccionController', 'detallePolitica']));        //---------- 3. RESPONSABILIDADES DE LA DIRECCION ---------------------------------------------

//---------- 4. ESTABLECIMIENTO DE OBJETIVOS ENFOCADOS AL CLIENTE -----------------------------
$r->addRoute('GET', '/establecimiento-objetivos-enfocados-cliente', Route::auth(['SgmEstablecimientoController', 'index']));
$r->addRoute('GET', '/establecimiento-objetivos-enfocados-cliente/datatable-objetivos', Route::auth(['SgmEstablecimientoController', 'tableObjetivos']));
$r->addRoute('GET', '/establecimiento-objetivos-enfocados-cliente/objetivo-cliente', Route::auth(['SgmEstablecimientoController', 'objetivoIndex']));
$r->addRoute('POST', '/establecimiento-objetivos-enfocados-cliente/objetivo-cliente/create', Route::auth(['SgmEstablecimientoController', 'createObjetivo']));
$r->addRoute('POST', '/establecimiento-objetivos-enfocados-cliente/objetivo-cliente/delete', Route::auth(['SgmEstablecimientoController', 'deleteObjetivo']));
$r->addRoute('GET', '/establecimiento-objetivos-enfocados-cliente/objetivo-cliente/detalle', Route::auth(['SgmEstablecimientoController', 'detalleObjetivo']));
$r->addRoute('POST', '/establecimiento-objetivos-enfocados-cliente/seguimiento-objetivos-indicadores/create', Route::auth(['SgmEstablecimientoController', 'createSeguimientoObjetivo']));
$r->addRoute('GET', '/establecimiento-objetivos-enfocados-cliente/seguimiento-objetivos-indicadores/datatable', Route::auth(['SgmEstablecimientoController', 'datatableSeguimientoObjetivo']));
$r->addRoute('POST', '/establecimiento-objetivos-enfocados-cliente/seguimiento-objetivos-indicadores/delete', Route::auth(['SgmEstablecimientoController', 'deleteSeguimientoObjetivo']));
$r->addRoute('POST', '/establecimiento-objetivos-enfocados-cliente/seguimiento-objetivos-indicadores/asistente/create', Route::auth(['SgmEstablecimientoController', 'agregarAsistentes']));
$r->addRoute('POST', '/establecimiento-objetivos-enfocados-cliente/seguimiento-objetivos-indicadores/asistente/delete', Route::auth(['SgmEstablecimientoController', 'eliminarAsistente']));
$r->addRoute('POST', '/establecimiento-objetivos-enfocados-cliente/seguimiento-objetivos-indicadores/finalizar', Route::auth(['SgmEstablecimientoController', 'finalizar']));
$r->addRoute('GET', '/establecimiento-objetivos-enfocados-cliente/seguimiento-objetivos-indicadores/pdf/{id:\d+}', Route::auth(['SgmEstablecimientoController', 'pdf']));
$r->addRoute('POST', '/establecimiento-objetivos-enfocados-cliente/seguimiento-objetivos-indicadores/update', Route::auth(['SgmEstablecimientoController', 'actualizarCampo']));
$r->addRoute('GET', '/establecimiento-objetivos-enfocados-cliente/seguimiento-objetivos-indicadores/{id:\d+}', Route::auth(['SgmEstablecimientoController', 'SeguimientoObjetivoIndex']));
$r->addRoute('GET', '/establecimiento-objetivos-enfocados-cliente/seguimiento-objetivos-indicadores/{id:\d+}/detalle', Route::auth(['SgmEstablecimientoController', 'detalle']));        //---------- 4. ESTABLECIMIENTO DE OBJETIVOS ENFOCADOS AL CLIENTE -----------------------------

//---------- 5. NORMATIVIDAD APLICABLE A MEDICIONES ----------------------------------------------
$r->addRoute('GET', '/normatividad-aplicable-mediciones', Route::auth(['SgmNormatividadController', 'index']));
$r->addRoute('POST', '/normatividad-aplicable-mediciones/create-inventario', Route::auth(['SgmNormatividadController', 'createInventario']));
$r->addRoute('GET', '/normatividad-aplicable-mediciones/datatable-inventario', Route::auth(['SgmNormatividadController', 'datatableInventario']));
$r->addRoute('POST', '/normatividad-aplicable-mediciones/delete-inventario', Route::auth(['SgmNormatividadController', 'deleteInventario']));
$r->addRoute('GET', '/normatividad-aplicable-mediciones/inventario-normatividad/pdf', Route::auth(['SgmNormatividadController', 'pdfInventario']));
$r->addRoute('GET', '/normatividad-aplicable-mediciones/pdf-requisito-legal', Route::auth(['SgmNormatividadController', 'pdfRequisitoLegal']));
$r->addRoute('GET', '/normatividad-aplicable-mediciones/requisito-legal-sgm', Route::auth(['SgmNormatividadController', 'requisitoLegal']));        //---------- 5. NORMATIVIDAD APLICABLE A MEDICIONES ----------------------------------------------
$r->addRoute('GET', '/normatividad-aplicable-mediciones/requisitos-legales/download', Route::auth(['SgmNormatividadController', 'downloadRequisitoLegal']));

//--------- 6. Gestion de los Recursos ------------------------------------------------------------
$r->addRoute('GET', '/gestion-recursos', Route::auth(['SgmGestionRecursosController', 'index']));
$r->addRoute('POST', '/gestion-recursos/responsable/create', Route::auth(['SgmGestionRecursosController', 'create']));
$r->addRoute('POST', '/gestion-recursos/responsable/delete', Route::auth(['SgmGestionRecursosController', 'delete']));
$r->addRoute('GET', '/gestion-recursos/responsable/pdf/{id:\d+}', Route::auth(['SgmGestionRecursosController', 'pdf']));
$r->addRoute('GET', '/gestion-recursos/responsable/table', Route::auth(['SgmGestionRecursosController', 'table']));
$r->addRoute('GET', '/gestion-recursos/programa-capacitacion-interna', Route::auth(['SgmCapacitacionInternaController', 'index']));
$r->addRoute('GET', '/gestion-recursos/programa-capacitacion-interna/datatable/{year:\d+}', Route::auth(['SgmCapacitacionInternaController', 'datatable']));
$r->addRoute('GET', '/gestion-recursos/programa-capacitacion-interna/pdf/{year:\d+}', Route::auth(['SgmCapacitacionInternaController', 'pdf']));
$r->addRoute('GET', '/gestion-recursos/programa-capacitacion-interna/reconocimiento/year/{year:\d+}', Route::auth(['SgmCapacitacionInternaController', 'reconocimientoYear']));
$r->addRoute('GET', '/gestion-recursos/programa-capacitacion-interna/reconocimiento/{id:\d+}', Route::auth(['SgmCapacitacionInternaController', 'reconocimiento']));
$r->addRoute('GET', '/gestion-recursos/programa-capacitacion-externa', Route::auth(['SgmCapacitacionExternaController', 'index']));
$r->addRoute('POST', '/gestion-recursos/programa-capacitacion-externa/create', Route::auth(['SgmCapacitacionExternaController', 'create']));
$r->addRoute('GET', '/gestion-recursos/programa-capacitacion-externa/datatable/{year:\d+}', Route::auth(['SgmCapacitacionExternaController', 'datatable']));
$r->addRoute('POST', '/gestion-recursos/programa-capacitacion-externa/delete', Route::auth(['SgmCapacitacionExternaController', 'delete']));
$r->addRoute('GET', '/gestion-recursos/programa-capacitacion-externa/detalle/{id:\d+}', Route::auth(['SgmCapacitacionExternaController', 'detalle']));
$r->addRoute('POST', '/gestion-recursos/programa-capacitacion-externa/evidencia/create', Route::auth(['SgmCapacitacionExternaController', 'createEvidencia']));
$r->addRoute('POST', '/gestion-recursos/programa-capacitacion-externa/evidencia/delete', Route::auth(['SgmCapacitacionExternaController', 'deleteEvidencia']));
$r->addRoute('GET', '/gestion-recursos/programa-capacitacion-externa/pdf/{year:\d+}', Route::auth(['SgmCapacitacionExternaController', 'pdf']));
$r->addRoute('POST', '/gestion-recursos/programa-capacitacion-externa/personal/create', Route::auth(['SgmCapacitacionExternaController', 'guardarPersonal']));
$r->addRoute('POST', '/gestion-recursos/programa-capacitacion-externa/personal/delete', Route::auth(['SgmCapacitacionExternaController', 'deletePersonal']));
$r->addRoute('POST', '/gestion-recursos/programa-capacitacion-externa/update', Route::auth(['SgmCapacitacionExternaController', 'update']));
$r->addRoute('GET', '/gestion-recursos/programa-capacitacion-induccion', Route::auth(['SgmCapacitacionInduccionController', 'index']));
$r->addRoute('GET', '/gestion-recursos/programa-capacitacion-induccion/datatable', Route::auth(['SgmCapacitacionInduccionController', 'datatable']));
$r->addRoute('GET', '/gestion-recursos/programa-capacitacion-induccion/pdf', Route::auth(['SgmCapacitacionInduccionController', 'pdf']));
$r->addRoute('GET', '/gestion-recursos/inventario-equipo', Route::auth(['SgmInventarioEquipoController', 'index']));
$r->addRoute('POST', '/gestion-recursos/inventario-equipo/create', Route::auth(['SgmInventarioEquipoController', 'create']));
$r->addRoute('GET', '/gestion-recursos/inventario-equipo/datatable', Route::auth(['SgmInventarioEquipoController', 'datatable']));
$r->addRoute('POST', '/gestion-recursos/inventario-equipo/delete', Route::auth(['SgmInventarioEquipoController', 'delete']));
$r->addRoute('GET', '/gestion-recursos/inventario-equipo/detalle/{id:\d+}', Route::auth(['SgmInventarioEquipoController', 'detalleInventario']));
$r->addRoute('POST', '/gestion-recursos/inventario-equipo/manual/create', Route::auth(['SgmInventarioEquipoController', 'createManual']));
$r->addRoute('POST', '/gestion-recursos/inventario-equipo/manual/delete', Route::auth(['SgmInventarioEquipoController', 'deleteManual']));
$r->addRoute('GET', '/gestion-recursos/inventario-equipo/manuales/{id:\d+}', Route::auth(['SgmInventarioEquipoController', 'manuales']));
$r->addRoute('GET', '/gestion-recursos/inventario-equipo/pdf', Route::auth(['SgmInventarioEquipoController', 'pdf']));
$r->addRoute('POST', '/gestion-recursos/inventario-equipo/update', Route::auth(['SgmInventarioEquipoController', 'update']));
$r->addRoute('GET', '/gestion-recursos/orden-servicio-evaluacion-proveedores', Route::auth(['SgmEvaluacionProveedoresController', 'index']));
$r->addRoute('POST', '/gestion-recursos/orden-servicio-evaluacion-proveedores/create', Route::auth(['SgmEvaluacionProveedoresController', 'create']));
$r->addRoute('GET', '/gestion-recursos/orden-servicio-evaluacion-proveedores/data', Route::auth(['SgmEvaluacionProveedoresController', 'data']));
$r->addRoute('POST', '/gestion-recursos/orden-servicio-evaluacion-proveedores/delete', Route::auth(['SgmEvaluacionProveedoresController', 'delete']));
$r->addRoute('POST', '/gestion-recursos/orden-servicio-evaluacion-proveedores/update', Route::auth(['SgmEvaluacionProveedoresController', 'update']));
$r->addRoute('POST', '/gestion-recursos/orden-servicio-evaluacion-proveedores/evaluacion/update', Route::auth(['SgmEvaluacionProveedoresController', 'updateEvaluacion']));
$r->addRoute('GET', '/gestion-recursos/orden-servicio-evaluacion-proveedores/detalle-completo/{id:\d+}', Route::auth(['SgmEvaluacionProveedoresController', 'detalleCompleto']));
$r->addRoute('GET', '/gestion-recursos/orden-servicio-evaluacion-proveedores/detalle/{id:\d+}', Route::auth(['SgmEvaluacionProveedoresController', 'detalle']));
$r->addRoute('GET', '/gestion-recursos/orden-servicio-evaluacion-proveedores/evaluacion/detalle-completo/{idOrden:\d+}', Route::auth(['SgmEvaluacionProveedoresController', 'detalleCompletoEvaluacion']));
$r->addRoute('GET', '/gestion-recursos/orden-servicio-evaluacion-proveedores/evaluacion/detalle/{idOrden:\d+}', Route::auth(['SgmEvaluacionProveedoresController', 'detalleEvaluacion']));
$r->addRoute('GET', '/gestion-recursos/orden-servicio-evaluacion-proveedores/evaluacion/pdf/{idOrden:\d+}', Route::auth(['SgmEvaluacionProveedoresController', 'pdfEvaluacion']));
$r->addRoute('GET', '/gestion-recursos/orden-servicio-evaluacion-proveedores/pdf/{id:\d+}', Route::auth(['SgmEvaluacionProveedoresController', 'pdfOrdenServicio']));        //--------- 6. Gestion de los Recursos ------------------------------------------------------------

//---------- 7. Procesos de mediciÃ³n -------------------------------------------------------------
$r->addRoute('GET', '/procesos-medicion', Route::auth(['SgmProcesosMedicionController', 'index']));
$r->addRoute('GET', '/procesos-medicion/programa-anual-calibracion-patrones-instrumentos-medida', Route::auth(['SgmProcesosMedicionController', 'programacionAnualCalibracion']));
$r->addRoute(
'POST',
'/procesos-medicion/programa-anual-calibracion-patrones-instrumentos-medida/create-programa-calibracion-patrones',
Route::auth(['SgmProgramaCalibracionController', 'createProgramaCalibracion'])
);
$r->addRoute(
'GET',
'/procesos-medicion/programa-anual-calibracion-patrones-instrumentos-medida/modal-programa-calibracion-patrones',
Route::auth(['SgmProgramaCalibracionController', 'modalProgramaCalibracion'])
);
$r->addRoute(
'GET',
'/procesos-medicion/programa-anual-calibracion-patrones-instrumentos-medida/pdf/{year:\d+}/{formato:\d+}',
Route::auth(['SgmProgramaCalibracionController', 'pdfProgramaCalibracion'])
);
$r->addRoute(
'GET',
'/procesos-medicion/programa-anual-calibracion-patrones-instrumentos-medida/table-programa-calibracion-patrones',
Route::auth(['SgmProgramaCalibracionController', 'tableProgramaCalibracionPatrones'])
);

$r->addRoute('GET', '/procesos-medicion/bitacora-calibracion-equipos', Route::auth(['SgmProcesosMedicionController', 'bitacoraCalibracionEquipos']));
$r->addRoute('GET', '/procesos-medicion/bitacora-calibracion-equipos/datatable', Route::auth(['SgmBitacoraCalibracionController', 'datatable']));
$r->addRoute('GET', '/procesos-medicion/bitacora-calibracion-equipos/detalle/{id:\d+}', Route::auth(['SgmBitacoraCalibracionController', 'obtenerBitacora']));
$r->addRoute('POST', '/procesos-medicion/bitacora-calibracion-equipos/finalizar', Route::auth(['SgmBitacoraCalibracionController', 'finalizar']));
$r->addRoute('GET', '/procesos-medicion/bitacora-calibracion-equipos/pdf/{id:\d+}', Route::auth(['SgmBitacoraCalibracionController', 'pdfBitacora']));
$r->addRoute('POST', '/procesos-medicion/bitacora-calibracion-equipos/update', Route::auth(['SgmBitacoraCalibracionController', 'actualizarCampo']));
$r->addRoute('POST', '/procesos-medicion/bitacora-calibracion-equipos/update-resultado', Route::auth(['SgmBitacoraCalibracionController', 'actualizarResultado']));
$r->addRoute('GET', '/procesos-medicion/bitacora-calibracion-equipos/{id:\d+}', Route::auth(['SgmBitacoraCalibracionController', 'editarBitacoraCalibracionEquipos']));

$r->addRoute('GET', '/procesos-medicion/programa-anual-verificacion-equipos', Route::auth(['SgmProcesosMedicionController', 'programacionAnualVerificacion']));
$r->addRoute('POST', '/procesos-medicion/programa-anual-verificacion-equipos/delete', Route::auth(['SgmProgramaVerificacionController', 'deleteProgramacionAnualVerificacion']));
$r->addRoute('GET', '/procesos-medicion/programa-anual-verificacion-equipos/pdf/{year:\d+}/{formato:\d+}', Route::auth(['SgmProgramaVerificacionController', 'pdfProgramacionAnualVerificacion']));

$r->addRoute('GET', '/procesos-medicion/bitacora-verificacion-equipo-medicion', Route::auth(['SgmProcesosMedicionController', 'bitacoraVerificacionEquipos']));
$r->addRoute('POST', '/procesos-medicion/bitacora-verificacion-equipo-medicion/actualizar-campo', Route::auth(['SgmBitacoraVerificacionController', 'actualizarCampo']));
$r->addRoute('POST', '/procesos-medicion/bitacora-verificacion-equipo-medicion/actualizar-resultado', Route::auth(['SgmBitacoraVerificacionController', 'actualizarResultado']));
$r->addRoute('POST', '/procesos-medicion/bitacora-verificacion-equipo-medicion/create-manguera', Route::auth(['SgmBitacoraVerificacionController', 'agregarManguera']));
$r->addRoute('GET', '/procesos-medicion/bitacora-verificacion-equipo-medicion/datatable', Route::auth(['SgmBitacoraVerificacionController', 'datatable']));
$r->addRoute('POST', '/procesos-medicion/bitacora-verificacion-equipo-medicion/delete-manguera', Route::auth(['SgmBitacoraVerificacionController', 'eliminarManguera']));
$r->addRoute('POST', '/procesos-medicion/bitacora-verificacion-equipo-medicion/finalizar', Route::auth(['SgmBitacoraVerificacionController', 'finalizar']));
$r->addRoute('GET', '/procesos-medicion/bitacora-verificacion-equipo-medicion/detalle/{id:\d+}', Route::auth(['SgmBitacoraVerificacionController', 'obtenerBitacora']));
$r->addRoute('GET', '/procesos-medicion/bitacora-verificacion-equipo-medicion/pdf/{id:\d+}', Route::auth(['SgmBitacoraVerificacionController', 'pdfBitacora']));
$r->addRoute('GET', '/procesos-medicion/bitacora-verificacion-equipo-medicion/{id:\d+}', Route::auth(['SgmBitacoraVerificacionController', 'editarBitacoraVerificacionEquipos']));
//---------- 7. Procesos de mediciÃ³n -------------------------------------------------------------

//--------- 8. GESTIÃ“N DE RIESGOS QUE IMPACTAN EN LA MEDICIÃ“N ------------------------------------
$r->addRoute('GET', '/gestion-riesgos-impactan-medicion', Route::auth(['SgmController', 'gestionRiesgosImpactanMedicion']));        //--------- 8. GESTIÃ“N DE RIESGOS QUE IMPACTAN EN LA MEDICIÃ“N ------------------------------------

//--------- 9. ESTABLECIMIENTO Y SEGUIMIENTO CONFIRMACIÃ“N METROLÃ“GICA ----------------------------
$r->addRoute('GET', '/establecimiento-seguimiento-confirmacion-metrologica', Route::auth(['SgmController', 'establecimientoSeguimientoConfirmacionMetrologica']));        //--------- 9. ESTABLECIMIENTO Y SEGUIMIENTO CONFIRMACIÃ“N METROLÃ“GICA ----------------------------

//--------- 10. Auditorias, Internas, externas y AtenciÃ³n de hallazgos
$r->addRoute('GET', '/auditorias-internas-externas-atencion-hallazgos', Route::auth(['SgmAuditoriaInternaExternaController', 'index']));
$r->addRoute('GET', '/auditorias-internas-externas-atencion-hallazgos/table', Route::auth(['SgmAuditoriaInternaExternaController', 'table']));
$r->addRoute('POST', '/auditorias-internas-externas-atencion-hallazgos/plan-auditoria/editar', Route::auth(['SgmPlanAuditoriaController', 'editar']));
$r->addRoute('POST', '/auditorias-internas-externas-atencion-hallazgos/plan-auditoria/agenda/create', Route::auth(['SgmPlanAuditoriaController', 'createAgenda']));
$r->addRoute('POST', '/auditorias-internas-externas-atencion-hallazgos/plan-auditoria/agenda/delete', Route::auth(['SgmPlanAuditoriaController', 'deleteAgenda']));
$r->addRoute('POST', '/auditorias-internas-externas-atencion-hallazgos/plan-auditoria/auditor/create', Route::auth(['SgmPlanAuditoriaController', 'createAuditor']));
$r->addRoute('POST', '/auditorias-internas-externas-atencion-hallazgos/plan-auditoria/auditor/delete', Route::auth(['SgmPlanAuditoriaController', 'deleteAuditor']));
$r->addRoute('POST', '/auditorias-internas-externas-atencion-hallazgos/plan-auditoria/auxiliar/create', Route::auth(['SgmPlanAuditoriaController', 'createAuxiliar']));
$r->addRoute('POST', '/auditorias-internas-externas-atencion-hallazgos/plan-auditoria/auxiliar/delete', Route::auth(['SgmPlanAuditoriaController', 'deleteAuxiliar']));
$r->addRoute('GET', '/auditorias-internas-externas-atencion-hallazgos/plan-auditoria/pdf/{id:\d+}', Route::auth(['SgmPlanAuditoriaController', 'pdf']));
$r->addRoute('POST', '/auditorias-internas-externas-atencion-hallazgos/plan-auditoria/responsable/create', Route::auth(['SgmPlanAuditoriaController', 'createResponsable']));
$r->addRoute('POST', '/auditorias-internas-externas-atencion-hallazgos/plan-auditoria/responsable/delete', Route::auth(['SgmPlanAuditoriaController', 'deleteResponsable']));
$r->addRoute('GET', '/auditorias-internas-externas-atencion-hallazgos/plan-auditoria/{id:\d+}', Route::auth(['SgmPlanAuditoriaController', 'index']));
$r->addRoute('GET', '/auditorias-internas-externas-atencion-hallazgos/plan-auditoria/{id:\d+}/data', Route::auth(['SgmPlanAuditoriaController', 'data']));

$r->addRoute('POST', '/auditorias-internas-externas-atencion-hallazgos/reporte-hallazgos-auditoria/conforme/create', Route::auth(['SgmReporteHallazgoAuditoriaController', 'agregarConforme']));
$r->addRoute('POST', '/auditorias-internas-externas-atencion-hallazgos/reporte-hallazgos-auditoria/conforme/delete', Route::auth(['SgmReporteHallazgoAuditoriaController', 'eliminarConforme']));
$r->addRoute('POST', '/auditorias-internas-externas-atencion-hallazgos/reporte-hallazgos-auditoria/editar', Route::auth(['SgmReporteHallazgoAuditoriaController', 'editar']));
$r->addRoute('POST', '/auditorias-internas-externas-atencion-hallazgos/reporte-hallazgos-auditoria/entrevistador/create', Route::auth(['SgmReporteHallazgoAuditoriaController', 'agregarEntrevistado']));
$r->addRoute('POST', '/auditorias-internas-externas-atencion-hallazgos/reporte-hallazgos-auditoria/entrevistador/delete', Route::auth(['SgmReporteHallazgoAuditoriaController', 'eliminarEntrevistado']));
$r->addRoute('POST', '/auditorias-internas-externas-atencion-hallazgos/reporte-hallazgos-auditoria/equipoauditor/create', Route::auth(['SgmReporteHallazgoAuditoriaController', 'agregarEquipoAuditor']));
$r->addRoute('POST', '/auditorias-internas-externas-atencion-hallazgos/reporte-hallazgos-auditoria/equipoauditor/delete', Route::auth(['SgmReporteHallazgoAuditoriaController', 'eliminarEquipoAuditor']));
$r->addRoute('POST', '/auditorias-internas-externas-atencion-hallazgos/reporte-hallazgos-auditoria/mejora/create', Route::auth(['SgmReporteHallazgoAuditoriaController', 'agregarMejora']));
$r->addRoute('POST', '/auditorias-internas-externas-atencion-hallazgos/reporte-hallazgos-auditoria/mejora/delete', Route::auth(['SgmReporteHallazgoAuditoriaController', 'eliminarMejora']));
$r->addRoute('GET', '/auditorias-internas-externas-atencion-hallazgos/reporte-hallazgos-auditoria/pdf/{id:\d+}', Route::auth(['SgmReporteHallazgoAuditoriaController', 'pdf']));
$r->addRoute('POST', '/auditorias-internas-externas-atencion-hallazgos/reporte-hallazgos-auditoria/responsable/create', Route::auth(['SgmReporteHallazgoAuditoriaController', 'createResponsable']));
$r->addRoute('POST', '/auditorias-internas-externas-atencion-hallazgos/reporte-hallazgos-auditoria/responsable/delete', Route::auth(['SgmReporteHallazgoAuditoriaController', 'deleteResponsable']));
$r->addRoute('POST', '/auditorias-internas-externas-atencion-hallazgos/reporte-hallazgos-auditoria/resultado/update', Route::auth(['SgmReporteHallazgoAuditoriaController', 'actualizarResultado']));
$r->addRoute('GET', '/auditorias-internas-externas-atencion-hallazgos/reporte-hallazgos-auditoria/{id:\d+}', Route::auth(['SgmReporteHallazgoAuditoriaController', 'index']));
$r->addRoute('GET', '/auditorias-internas-externas-atencion-hallazgos/reporte-hallazgos-auditoria/{id:\d+}/data', Route::auth(['SgmReporteHallazgoAuditoriaController', 'data']));
$r->addRoute('POST', '/auditorias-internas-externas-atencion-hallazgos/plan-atencion-hallazgos/editar', Route::auth(['SgmPlanAtencionHallazgoController', 'editar']));
$r->addRoute('GET', '/auditorias-internas-externas-atencion-hallazgos/plan-atencion-hallazgos/pdf/{id:\d+}', Route::auth(['SgmPlanAtencionHallazgoController', 'pdf']));
$r->addRoute('POST', '/auditorias-internas-externas-atencion-hallazgos/plan-atencion-hallazgos/responsable/create', Route::auth(['SgmPlanAtencionHallazgoController', 'createResponsable']));
$r->addRoute('POST', '/auditorias-internas-externas-atencion-hallazgos/plan-atencion-hallazgos/responsable/delete', Route::auth(['SgmPlanAtencionHallazgoController', 'deleteResponsable']));
$r->addRoute('GET', '/auditorias-internas-externas-atencion-hallazgos/plan-atencion-hallazgos/{id:\d+}', Route::auth(['SgmPlanAtencionHallazgoController', 'index']));
$r->addRoute('GET', '/auditorias-internas-externas-atencion-hallazgos/plan-atencion-hallazgos/{id:\d+}/data', Route::auth(['SgmPlanAtencionHallazgoController', 'data']));
//--------- 10. Auditorias, Internas, externas y AtenciÃ³n de hallazgos

//--------- 11. EVALUACIÃ“N DEL CUMPLIMIENTO DE OBJETIVOS Y REVISIÃ“N POR LA DIRECCIÃ“N ----------------
$r->addRoute('GET', '/evaluacion-cumplimiento-objetivos-revision-direccion', Route::auth(['SgmEvaluacionCumplimientoController', 'index']));
$r->addRoute('POST', '/evaluacion-cumplimiento-objetivos-revision-direccion/asistentes', Route::auth(['SgmEvaluacionCumplimientoController', 'agregarAsistentes']));
$r->addRoute('POST', '/evaluacion-cumplimiento-objetivos-revision-direccion/asistentes/delete', Route::auth(['SgmEvaluacionCumplimientoController', 'eliminarAsistente']));
$r->addRoute('GET', '/evaluacion-cumplimiento-objetivos-revision-direccion/datatable', Route::auth(['SgmEvaluacionCumplimientoController', 'datatable']));
$r->addRoute('GET', '/evaluacion-cumplimiento-objetivos-revision-direccion/editar/detalle/{id:\d+}', Route::auth(['SgmEvaluacionCumplimientoController', 'detalle']));
$r->addRoute('GET', '/evaluacion-cumplimiento-objetivos-revision-direccion/editar/{id:\d+}', Route::auth(['SgmEvaluacionCumplimientoController', 'editarIndex']));
$r->addRoute('POST', '/evaluacion-cumplimiento-objetivos-revision-direccion/finalizar', Route::auth(['SgmEvaluacionCumplimientoController', 'finalizar']));
$r->addRoute('GET', '/evaluacion-cumplimiento-objetivos-revision-direccion/pdf/{id:\d+}', Route::auth(['SgmEvaluacionCumplimientoController', 'pdf']));
$r->addRoute('POST', '/evaluacion-cumplimiento-objetivos-revision-direccion/update', Route::auth(['SgmEvaluacionCumplimientoController', 'update']));        //--------- 11. EVALUACIÃ“N DEL CUMPLIMIENTO DE OBJETIVOS Y REVISIÃ“N POR LA DIRECCIÃ“N ----------------

$r->addRoute('GET', '/reporte/{idestacion:\d+}/{year:\d+}', Route::auth(['SgmReportePdfController', 'reportePdf']));
});

$r->addGroup('/gestoria', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['GestoriaController', 'index']));

$r->addRoute('GET', '/requisitos-legales', Route::auth(['GestoriaController', 'requisitosLegales']));
$r->addRoute('GET', '/requisitos-legales/datatable-nivel-gobierno', Route::auth(['GestoriaController', 'datatableNivelGobierno']));
$r->addRoute('POST', '/requisitos-legales/create-nivel-gobierno', Route::auth(['GestoriaController', 'createNivelGobierno']));
$r->addRoute('POST', '/requisitos-legales/delete-nivel-gobierno', Route::auth(['GestoriaController', 'deleteNivelGobierno']));

$r->addRoute('GET', '/requisitos-legales/datatable-municipio-alcaldia-estado', Route::auth(['GestoriaController', 'datatableMunicipioAlcaldiaEstado']));
$r->addRoute('POST', '/requisitos-legales/create-municipio-alcaldia-estado', Route::auth(['GestoriaController', 'createMunicipioAlcaldiaEstado']));
$r->addRoute('POST', '/requisitos-legales/delete-municipio-alcaldia-estado', Route::auth(['GestoriaController', 'deleteMunicipioAlcaldiaEstado']));

$r->addRoute('GET', '/requisitos-legales/datatable-dependencias', Route::auth(['GestoriaController', 'datatableDependencias']));
$r->addRoute('POST', '/requisitos-legales/create-dependencias', Route::auth(['GestoriaController', 'createDependencias']));
$r->addRoute('POST', '/requisitos-legales/delete-dependencias', Route::auth(['GestoriaController', 'deleteDependencias']));

$r->addRoute('GET', '/requisitos-legales/datatable-requisito-legal', Route::auth(['GestoriaController', 'datatableRequisitoLegal']));
$r->addRoute('POST', '/requisitos-legales/create-requisito-legal', Route::auth(['GestoriaController', 'createRequisitoLegal']));
$r->addRoute('POST', '/requisitos-legales/update-requisito-legal', Route::auth(['GestoriaController', 'updateRequisitosLegales']));
$r->addRoute('POST', '/requisitos-legales/delete-requisito-legal', Route::auth(['GestoriaController', 'deleteRequisitoLegal']));

$r->addRoute('GET', '/permisos', Route::auth(['GestoriaPermisosController', 'index']));
$r->addRoute('GET', '/permisos/table', Route::auth(['GestoriaPermisosController', 'table']));
$r->addRoute('GET', '/permisos/requisitos-legales/download', Route::auth(['GestoriaPermisosController', 'downloadRequisitoLegal']));

$r->addRoute('GET', '/entregas', Route::auth(['GestoriaEntregasController', 'index']));
$r->addRoute('GET', '/entregas/table', Route::auth(['GestoriaEntregasController', 'table']));
$r->addRoute('POST', '/entregas/create', Route::auth(['GestoriaEntregasController', 'create']));
$r->addRoute('POST', '/entregas/delete', Route::auth(['GestoriaEntregasController', 'delete']));
$r->addRoute('GET', '/entregas/pdf/{id:\d+}', Route::auth(['GestoriaEntregasController', 'pdf']));

$r->addRoute('GET', '/entregas/formulario/{id:\d+}', Route::auth(['GestoriaEntregasController', 'formularioEntregas']));
$r->addRoute('GET', '/entregas/formulario/{id:\d+}/data', Route::auth(['GestoriaEntregasController', 'formularioData']));
$r->addRoute('POST', '/entregas/formulario/{id:\d+}/create/documento', Route::auth(['GestoriaEntregasController', 'createDocumento']));
$r->addRoute('POST', '/entregas/formulario/{id:\d+}/delete/documento', Route::auth(['GestoriaEntregasController', 'deleteDocumento']));
$r->addRoute('POST', '/entregas/formulario/{id:\d+}/create/acuse', Route::auth(['GestoriaEntregasController', 'createAcuse']));
$r->addRoute('POST', '/entregas/formulario/{id:\d+}/finalizar/formulario', Route::auth(['GestoriaEntregasController', 'finalizarFormulario']));
$r->addRoute('POST', '/entregas/formulario/{id:\d+}/finalizar/entrega', Route::auth(['GestoriaEntregasController', 'finalizarEntrega']));

$r->addRoute('GET', '/sgm', Route::auth(['GestoriaSgmController', 'index']));

$r->addRoute('GET', '/analisis-riesgo/{id:\d+}', Route::auth(['GestoriaAnalisisRiesgoController', 'index']));
$r->addRoute('GET', '/analisis-riesgo/{id:\d+}/data', Route::auth(['GestoriaAnalisisRiesgoController', 'data']));
$r->addRoute('POST', '/analisis-riesgo/{id:\d+}/create', Route::auth(['GestoriaAnalisisRiesgoController', 'create']));
$r->addRoute('POST', '/analisis-riesgo/{id:\d+}/delete', Route::auth(['GestoriaAnalisisRiesgoController', 'delete']));
$r->addRoute('GET', '/analisis-riesgo/{idEstacion}/{idAnalisis}/anexos/data', Route::auth(['GestoriaAnalisisRiesgoController', 'anexosData']));
$r->addRoute('POST', '/analisis-riesgo/{idEstacion}/{idAnalisis}/anexos/create', Route::auth(['GestoriaAnalisisRiesgoController', 'createAnexo']));
$r->addRoute('POST', '/analisis-riesgo/{idEstacion}/{idAnalisis}/anexos/delete', Route::auth(['GestoriaAnalisisRiesgoController', 'deleteAnexo']));
$r->addRoute('GET', '/analisis-riesgo/{idEstacion}/{id}/data', Route::auth(['GestoriaAnalisisRiesgoController', 'editData']));
$r->addRoute('POST', '/analisis-riesgo/{idEstacion}/{id}/update', Route::auth(['GestoriaAnalisisRiesgoController', 'update']));

$r->addRoute('GET', '/reporte-cre/{idEstacion}/{idYear:\d+}/{idMes:\d+}', Route::auth(['GestoriaReporteCreController', 'index']));
$r->addRoute('GET', '/reporte-cre/{idEstacion}', Route::auth(['GestoriaReporteCreController', 'index']));
$r->addRoute('GET', '/reporte-cre/{idEstacion}/data', Route::auth(['GestoriaReporteCreController', 'data']));
$r->addRoute('GET', '/reporte-cre/{idEstacion}/anual', Route::auth(['GestoriaReporteCreController', 'anual']));
$r->addRoute('GET', '/reporte-cre/{idEstacion}/mensajes', Route::auth(['GestoriaReporteCreController', 'mensajes']));
$r->addRoute('POST', '/reporte-cre/{idEstacion}/mensajes/create', Route::auth(['GestoriaReporteCreController', 'createMensaje']));
$r->addRoute('GET', '/reporte-cre/{idEstacion}/facturas', Route::auth(['GestoriaReporteCreController', 'facturas']));
$r->addRoute('GET', '/reporte-cre/{idEstacion}/facturas/anual', Route::auth(['GestoriaReporteCreController', 'descargarFacturasAnual']));

$r->addRoute('GET', '/cambio-precio/{idEstacion}', Route::auth(['GestoriaCambioPrecioController', 'index']));
$r->addRoute('GET', '/cambio-precio/{idEstacion}/data', Route::auth(['GestoriaCambioPrecioController', 'data']));
$r->addRoute('POST', '/cambio-precio/{idEstacion}/actualizar', Route::auth(['GestoriaCambioPrecioController', 'actualizarEstado']));

$r->addRoute('GET', '/calibracion-tanques/{idEstacion}', Route::auth(['GestoriaCalibracionTanqueController', 'index']));
$r->addRoute('GET', '/calibracion-tanques/{idEstacion}/data', Route::auth(['GestoriaCalibracionTanqueController', 'data']));
$r->addRoute('POST', '/calibracion-tanques/{idEstacion}/create', Route::auth(['GestoriaCalibracionTanqueController', 'create']));
$r->addRoute('POST', '/calibracion-tanques/{idEstacion}/delete/{id}', Route::auth(['GestoriaCalibracionTanqueController', 'delete']));
$r->addRoute('GET', '/calibracion-tanques/{idEstacion}/editar/{idCalibracion}', Route::auth(['GestoriaCalibracionTanqueController', 'editarIndex']));
$r->addRoute('GET', '/calibracion-tanques/{idEstacion}/editar/{idCalibracion}/data', Route::auth(['GestoriaCalibracionTanqueController', 'dataCalibracion']));
$r->addRoute('POST', '/calibracion-tanques/{idEstacion}/editar/{idCalibracion}/documentos/create', Route::auth(['GestoriaCalibracionTanqueController', 'guardarDocumento']));
$r->addRoute('POST', '/calibracion-tanques/{idEstacion}/editar/{idCalibracion}/documentos/eliminar/{idDetalle}', Route::auth(['GestoriaCalibracionTanqueController', 'eliminarDocumento']));
$r->addRoute('POST', '/calibracion-tanques/{idEstacion}/editar/{idCalibracion}/finalizar', Route::auth(['GestoriaCalibracionTanqueController', 'finalizar']));

$r->addRoute('GET', '/control-documental-sgm/{idEstacion}', Route::auth(['GestoriaDocumentosSgmController', 'index']));
$r->addRoute('GET', '/control-documental-sgm/{idEstacion}/data', Route::auth(['GestoriaDocumentosSgmController', 'data']));
$r->addRoute('POST', '/control-documental-sgm/{idEstacion}/documentos/{idDocumento}/guardar', Route::auth(['GestoriaDocumentosSgmController', 'guardarDocumento']));
$r->addRoute('POST', '/control-documental-sgm/{idEstacion}/archivos/{idArchivo}/eliminar', Route::auth(['GestoriaDocumentosSgmController', 'eliminarDocumento']));
});

$r->addGroup('/sala-juntas', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['SalaJuntasController', 'index']));
$r->addRoute('GET', '/calendario/data', Route::auth(['SalaJuntasController', 'dataCalendario']));
$r->addRoute('GET', '/calendario/dia', Route::auth(['SalaJuntasController', 'diaCalendario']));
$r->addRoute('GET', '/calendario/detalle/{id:\d+}', Route::auth(['SalaJuntasController', 'detalleCalendario']));

// Formulario de alta y edicion
$r->addRoute('GET', '/calendario/nuevo', Route::auth(['SalaJuntasController', 'nuevo']));
$r->addRoute('GET', '/calendario/horas', Route::auth(['SalaJuntasController', 'horas']));
$r->addRoute('GET', '/calendario/editable/{id:\d+}', Route::auth(['SalaJuntasController', 'editable']));

// Operaciones sobre juntas
$r->addRoute('POST', '/calendario/create', Route::auth(['SalaJuntasController', 'crear']));
$r->addRoute('POST', '/calendario/update/{id:\d+}', Route::auth(['SalaJuntasController', 'actualizar']));
$r->addRoute('POST', '/calendario/delete/{id:\d+}', Route::auth(['SalaJuntasController', 'eliminar']));

// Solicitud de uso de la sala de juntas
$r->addRoute('GET', '/calendario/solicitud/{id:\d+}', Route::auth(['SalaJuntasController', 'nuevoSolicitud']));
$r->addRoute('POST', '/calendario/solicitud/{id:\d+}', Route::auth(['SalaJuntasController', 'crearSolicitud']));
$r->addRoute('GET', '/calendario/solicitud-pendiente/{id:\d+}', Route::auth(['SalaJuntasController', 'verSolicitud']));
$r->addRoute('POST', '/calendario/responder-solicitud/{id:\d+}', Route::auth(['SalaJuntasController', 'responderSolicitud']));

// Comentarios
$r->addRoute('GET', '/calendario/{id:\d+}/comentarios', Route::auth(['SalaJuntasController', 'comentarios']));
$r->addRoute('POST', '/calendario/{id:\d+}/comentarios/create', Route::auth(['SalaJuntasController', 'crearComentario']));
});

//----------------------------------------------------------------
// ---------------- DEPARTAMENTO DE SISTEMAS ----------------
$r->addGroup('/sistemas', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['SistemasController', 'index']));
$r->addRoute('GET', '/aguinaldo', Route::auth(['SistemasController', 'aguinaldo']));
$r->addRoute('POST', '/aguinaldo/consultar', Route::auth(['SistemasController', 'consultarAguinaldo']));
$r->addRoute('POST', '/aguinaldo', Route::auth(['SistemasController', 'guardarAguinaldo']));
$r->addRoute('GET', '/cursos', Route::auth(['SistemasCursosController', 'apartados']));
$r->addRoute('GET', '/cursos/configuracion', Route::auth(['SistemasCursosController', 'index']));
$r->addRoute('POST', '/cursos/configuracion/tema/{id:\d+}', Route::auth(['SistemasCursosController', 'guardarConfiguracionTema']));
$r->addRoute('GET', '/cursos/programar', Route::auth(['SistemasCursosController', 'programarIndex']));
$r->addRoute('GET', '/cursos/programar/{year:\d{4}}', Route::auth(['SistemasCursosController', 'programarIndex']));
$r->addRoute('GET', '/cursos/programar/{year:\d{4}}/datos', Route::auth(['SistemasCursosController', 'resumenProgramacion']));
$r->addRoute('POST', '/cursos/programar/{year:\d{4}}', Route::auth(['SistemasCursosController', 'guardarProgramacion']));
$r->addRoute('GET', '/cursos/calificar', Route::auth(['SistemasCursosController', 'calificarIndex']));
$r->addRoute('GET', '/cursos/calificar/{year:\d{4}}', Route::auth(['SistemasCursosController', 'calificarIndex']));
$r->addRoute('GET', '/cursos/calificar/{year:\d{4}}/datos', Route::auth(['SistemasCursosController', 'datosCalificaciones']));
$r->addRoute('POST', '/cursos/calificar/{year:\d{4}}/lote', Route::auth(['SistemasCursosController', 'calificarLotePorPuntaje']));
$r->addRoute('POST', '/cursos/calificar/{year:\d{4}}/curso/{id:\d+}', Route::auth(['SistemasCursosController', 'guardarCalificacion']));
$r->addRoute('GET', '/cursos/habilitar', Route::auth(['SistemasCursosController', 'habilitarIndex']));
$r->addRoute('GET', '/cursos/habilitar/datos', Route::auth(['SistemasCursosController', 'datosPersonal']));
$r->addRoute('POST', '/cursos/habilitar/filtro-estacion', Route::auth(['SistemasCursosController', 'actualizarFiltroHabilitacion']));
$r->addRoute('GET', '/cursos/habilitar/{id:\\d+}/datos', Route::auth(['SistemasCursosController', 'datosCursosUsuario']));
$r->addRoute('GET', '/cursos/habilitar/{id:\\d+}', Route::auth(['SistemasCursosController', 'cursosUsuario']));
$r->addRoute('GET', '/cursos/habilitar/usuario/{id:\\d+}', Route::auth(['SistemasCursosController', 'redirigirCursosUsuario']));
$r->addRoute('POST', '/cursos/habilitar/{idUsuario:\\d+}/curso/{idCalendario:\\d+}', Route::auth(['SistemasCursosController', 'habilitarCurso']));
$r->addRoute('GET', '/novedades', Route::auth(['NovedadesController', 'sistemas']));
$r->addRoute('GET', '/novedades/datos', Route::auth(['NovedadesController', 'borradores']));
$r->addRoute('GET', '/novedades/{id:\d+}', Route::auth(['NovedadesController', 'publicacion']));
$r->addRoute('GET', '/novedades/{id:\d+}/detalle', Route::auth(['NovedadesController', 'detalleSistema']));
$r->addRoute('GET', '/novedades/{id:\d+}/modulo/{modulo:\d+}', Route::auth(['NovedadesController', 'irModuloSistema']));
$r->addRoute('POST', '/novedades/borrador', Route::auth(['NovedadesController', 'guardar']));
$r->addRoute('POST', '/novedades/{id:\d+}/eliminar', Route::auth(['NovedadesController', 'eliminar']));
$r->addRoute('POST', '/novedades/{id:\d+}/publicar', Route::auth(['NovedadesController', 'publicar']));
$r->addRoute('POST', '/novedades/{id:\d+}/secciones/{modulo:\d+}/editar', Route::auth(['NovedadesController', 'editarSeccion']));
$r->addRoute('POST', '/novedades/{id:\d+}/secciones/{modulo:\d+}/eliminar', Route::auth(['NovedadesController', 'eliminar']));
$r->addRoute('GET', '/soporte', Route::auth(['SoporteController', 'index']));
$r->addRoute('GET', '/soporte-formulario/{id:\d+}', Route::auth(['SoporteController', 'formulario']));
$r->addRoute('GET', '/soporte/data', Route::auth(['SoporteController', 'data']));
$r->addRoute('GET', '/soporte/show', Route::auth(['SoporteController', 'show']));
$r->addRoute('GET', '/soporte/comentarios', Route::auth(['SoporteController', 'comentarios']));
$r->addRoute('GET', '/soporte/actividades', Route::auth(['SoporteController', 'actividades']));
$r->addRoute('POST', '/soporte/nuevo-folio', Route::auth(['SoporteController', 'nuevoFolio']));
$r->addRoute('POST', '/soporte/editar-prioridad', Route::auth(['SoporteController', 'editarPrioridad']));
$r->addRoute('POST', '/soporte/editar-descripcion', Route::auth(['SoporteController', 'editarDescripcion']));
$r->addRoute('POST', '/soporte/agregar-actividad', Route::auth(['SoporteController', 'agregarActividad']));
$r->addRoute('POST', '/soporte/agregar-evidencia', Route::auth(['SoporteController', 'agregarEvidencia']));
$r->addRoute('POST', '/soporte/eliminar-actividad', Route::auth(['SoporteController', 'eliminarActividad']));
$r->addRoute('POST', '/soporte/eliminar-evidencia', Route::auth(['SoporteController', 'eliminarEvidencia']));
$r->addRoute('POST', '/soporte/editar-actividad', Route::auth(['SoporteController', 'editarActividad']));
$r->addRoute('POST', '/soporte/editar-registro', Route::auth(['SoporteController', 'editarRegistro']));
$r->addRoute('POST', '/soporte/finalizar-registro', Route::auth(['SoporteController', 'finalizarRegistro']));
$r->addRoute('POST', '/soporte/finalizar-soporte', Route::auth(['SoporteController', 'finalizarSoporte']));
$r->addRoute('POST', '/soporte/cancelar-ticket', Route::auth(['SoporteController', 'cancelarTicket']));
$r->addRoute('POST', '/soporte/guardar-comentario', Route::auth(['SoporteController', 'guardarComentario']));
$r->addRoute('POST', '/soporte/validar-solicitud', Route::auth(['SoporteController', 'validarSolicitud']));
$r->addRoute('POST', '/soporte/solicitar-revision', Route::auth(['SoporteController', 'solicitarRevision']));

// Actividades (Sistemas): actividades internas del area de Sistemas.
$r->addRoute('GET', '/actividades', Route::auth(['SoporteActividadesController', 'index']));
$r->addRoute('GET', '/actividades/nueva/{id:\d+}', Route::auth(['SoporteActividadesController', 'nueva']));
$r->addRoute('GET', '/actividades/seguimiento/{id:\d+}', Route::auth(['SoporteActividadesController', 'seguimiento']));
$r->addRoute('GET', '/actividades/data', Route::auth(['SoporteActividadesController', 'data']));
$r->addRoute('GET', '/actividades/show', Route::auth(['SoporteActividadesController', 'show']));
$r->addRoute('GET', '/actividades/actividades', Route::auth(['SoporteActividadesController', 'actividades']));
$r->addRoute('GET', '/actividades/comentarios', Route::auth(['SoporteActividadesController', 'comentarios']));
$r->addRoute('POST', '/actividades/nuevo-folio', Route::auth(['SoporteActividadesController', 'nuevoFolio']));
$r->addRoute('POST', '/actividades/editar-descripcion', Route::auth(['SoporteActividadesController', 'editarDescripcion']));
$r->addRoute('POST', '/actividades/editar-prioridad', Route::auth(['SoporteActividadesController', 'editarPrioridad']));
$r->addRoute('POST', '/actividades/asignar-responsable', Route::auth(['SoporteActividadesController', 'asignarResponsable']));
$r->addRoute('POST', '/actividades/agregar-actividad', Route::auth(['SoporteActividadesController', 'agregarActividad']));
$r->addRoute('POST', '/actividades/eliminar-actividad', Route::auth(['SoporteActividadesController', 'eliminarActividad']));
$r->addRoute('POST', '/actividades/finalizar-registro', Route::auth(['SoporteActividadesController', 'finalizarRegistro']));
$r->addRoute('POST', '/actividades/guardar-seguimiento', Route::auth(['SoporteActividadesController', 'guardarSeguimiento']));
$r->addRoute('POST', '/actividades/editar-actividad', Route::auth(['SoporteActividadesController', 'editarActividad']));
$r->addRoute('POST', '/actividades/finalizar-soporte', Route::auth(['SoporteActividadesController', 'finalizarSoporte']));
$r->addRoute('POST', '/actividades/solicitar-revision', Route::auth(['SoporteActividadesController', 'solicitarRevision']));
$r->addRoute('POST', '/actividades/guardar-comentario', Route::auth(['SoporteActividadesController', 'guardarComentario']));
$r->addRoute('POST', '/actividades/cancelar-ticket', Route::auth(['SoporteActividadesController', 'cancelarTicket']));

// Soporte (Estaciones): vista del area de Sistemas sobre los tickets
// de todas las estaciones y departamentos, con selector de contexto.
$r->addRoute('GET', '/estaciones', Route::auth(['SoporteEstacionesController', 'index']));
$r->addRoute('GET', '/estaciones/seguimiento/{id:\d+}', Route::auth(['SoporteEstacionesController', 'seguimiento']));
$r->addRoute('GET', '/estaciones/data', Route::auth(['SoporteEstacionesController', 'data']));
$r->addRoute('GET', '/estaciones/show', Route::auth(['SoporteEstacionesController', 'show']));
$r->addRoute('GET', '/estaciones/actividades', Route::auth(['SoporteEstacionesController', 'actividades']));
$r->addRoute('GET', '/estaciones/comentarios', Route::auth(['SoporteEstacionesController', 'comentarios']));
$r->addRoute('POST', '/estaciones/guardar-comentario', Route::auth(['SoporteEstacionesController', 'guardarComentario']));
$r->addRoute('POST', '/estaciones/asignar-responsable', Route::auth(['SoporteEstacionesController', 'asignarResponsable']));
$r->addRoute('POST', '/estaciones/editar-registro', Route::auth(['SoporteEstacionesController', 'editarRegistro']));
$r->addRoute('POST', '/estaciones/editar-actividad', Route::auth(['SoporteEstacionesController', 'editarActividad']));
$r->addRoute('POST', '/estaciones/guardar-seguimiento', Route::auth(['SoporteEstacionesController', 'guardarSeguimiento']));
$r->addRoute('POST', '/estaciones/finalizar-soporte', Route::auth(['SoporteEstacionesController', 'finalizarSoporte']));
$r->addRoute('POST', '/estaciones/cancelar-ticket', Route::auth(['SoporteEstacionesController', 'cancelarTicket']));
});

// ---------------- CONFIGURACION SISTEMAS ----------------
$r->addGroup('/configuracion-sistemas', function (RouteCollector $r) {

// Catalogo modulos
$r->addRoute('GET', '/catalogo-modulos', Route::auth(['CatalogoController', 'index']));
$r->addRoute('GET', '/catalogo-modulos/datatable', Route::auth(['CatalogoController', 'datatableCatalogos']));
$r->addRoute('POST', '/catalogo-modulos/create', Route::auth(['CatalogoController', 'createModuloCatalogo']));
$r->addRoute('POST', '/catalogo-modulos/update', Route::auth(['CatalogoController', 'updateModuloCatalogo']));
$r->addRoute('POST', '/catalogo-modulos/delete', Route::auth(['CatalogoController', 'deleteModuloCatalogo']));

// Puestos
$r->addRoute('GET', '/configuracion-modulos-puesto', Route::auth(['EstructuraPuestoController', 'index']));
$r->addRoute('GET', '/configuracion-modulos-puesto/{id:\d+}', Route::auth(['EstructuraPuestoController', 'indexEstructuraPuesto']));
$r->addRoute('POST', '/configuracion-modulos-puesto/modulos/create', Route::auth(['EstructuraPuestoController', 'createModuloPuesto']));
$r->addRoute('POST', '/configuracion-modulos-puesto/submodulos/create', Route::auth(['EstructuraPuestoController', 'createSubmoduloPuesto']));
$r->addRoute('POST', '/configuracion-modulos-puesto/submodulos/delete', Route::auth(['EstructuraPuestoController', 'deleteSubmoduloPuesto']));
$r->addRoute('GET', '/configuracion-modulos-puesto/{puesto:\d+}/permisos-modulos/{estructura:\d+}', Route::auth(['EstructuraPuestoController', 'detallePermisosPuesto']));
$r->addRoute('PUT', '/configuracion-modulos-puesto-permiso/{id:\d+}', Route::auth(['EstructuraPuestoController', 'updatePermisosModuloPuesto']));

// Usuarios
$r->addRoute('GET', '/configuracion-modulos-usuario', Route::auth(['EstructuraUsuarioController', 'index']));
$r->addRoute('GET', '/configuracion-modulos-usuario/{id:\d+}', Route::auth(['EstructuraUsuarioController', 'indexEstructuraUsuario']));
$r->addRoute('POST', '/configuracion-modulos-usuario/modulos/create', Route::auth(['EstructuraUsuarioController', 'createModuloUsuario']));
$r->addRoute('POST', '/configuracion-modulos-usuario/submodulos/create', Route::auth(['EstructuraUsuarioController', 'createSubmoduloUsuario']));
$r->addRoute('POST', '/configuracion-modulos-usuario/submodulos/delete', Route::auth(['EstructuraUsuarioController', 'deleteSubmoduloUsuario']));
$r->addRoute('GET', '/configuracion-modulos-usuario/{usuario:\d+}/permisos-modulos/{estructura:\d+}', Route::auth(['EstructuraUsuarioController', 'detallePermisosUsuario']));
$r->addRoute('PUT', '/configuracion-modulos-usuario-permiso/{id:\d+}', Route::auth(['EstructuraUsuarioController', 'updatePermisosModuloUsuario']));
});

// ---------------- Reportes ----------------
$r->addGroup('/reportes', function (RouteCollector $r) {

$r->addRoute('GET', '', Route::auth(['ReportesController', 'index']));
$r->addRoute('GET', '/data', Route::auth(['ReportesController', 'data']));
$r->addRoute('GET', '/autolavado/anual', Route::auth(['ReportesController', 'autolavadoAnual']));
$r->addRoute('GET', '/autolavado/diario', Route::auth(['ReportesController', 'autolavadoDiario']));
$r->addRoute('GET', '/resumen-aceites/pdf', Route::auth(['ReportesController', 'pdfResumenAceites']));
$r->addRoute('GET', '/resumen-aceites/excel', Route::auth(['ReportesController', 'excelResumenAceites']));
$r->addRoute('GET', '/concentrado-ventas/pdf', Route::auth(['ReportesController', 'pdfConcentradoVentas']));
$r->addRoute('GET', '/concentrado-ventas/excel', Route::auth(['ReportesController', 'excelConcentradoVentas']));
$r->addRoute('GET', '/solicitud-cheque/pdf', Route::auth(['ReportesController', 'pdfSolicitudCheque']));
$r->addRoute('GET', '/solicitud-cheque/excel', Route::auth(['ReportesController', 'excelSolicitudCheque']));
$r->addRoute('GET', '/solicitud-vales/pdf', Route::auth(['ReportesController', 'pdfSolicitudVales']));
$r->addRoute('GET', '/solicitud-vales/excel', Route::auth(['ReportesController', 'excelSolicitudVales']));
$r->addRoute('GET', '/recibo-nomina/pdf', Route::auth(['ReportesController', 'pdfReciboNomina']));
$r->addRoute('GET', '/recibo-nomina/excel', Route::auth(['ReportesController', 'excelReciboNomina']));
$r->addRoute('GET', '/tesoreria/pdf', Route::auth(['ReportesController', 'pdfTesoreria']));
});

//----------- Solicitud Vales
$r->addGroup('/solicitud-vales', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['SistemasSolicitudValesController', 'index']));
$r->addRoute('GET', '/datatable', Route::auth(['SistemasSolicitudValesController', 'datatableVales']));
$r->addRoute('POST', '/update-field', Route::auth(['SistemasSolicitudValesController', 'actualizarCampo']));
});

//----------- Solicitud Cheques
$r->addGroup('/solicitud-cheques', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['SistemasSolicitudChequeController', 'index']));
$r->addRoute('GET', '/datatable', Route::auth(['SistemasSolicitudChequeController', 'datatableCheques']));
$r->addRoute('POST', '/update-field', Route::auth(['SistemasSolicitudChequeController', 'actualizarCampo']));
$r->addRoute('POST', '/sign', Route::auth(['SistemasSolicitudChequeController', 'firmarCheque']));
});

//----------- Corte Diario
$r->addGroup('/corte-diario', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['SistemasCorteDiarioController', 'index']));
$r->addRoute('GET', '/datatable', Route::auth(['SistemasCorteDiarioController', 'datatable']));
$r->addRoute('POST', '/activate', Route::auth(['SistemasCorteDiarioController', 'activar']));
$r->addRoute('POST', '/finalize', Route::auth(['SistemasCorteDiarioController', 'finalizar']));
});

//----------- Cursos Admin
$r->addGroup('/cursos', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['SistemasCursosController', 'index']));
$r->addRoute('GET', '/datatable', Route::auth(['SistemasCursosController', 'datatable']));
$r->addRoute('POST', '/modulos/create', Route::auth(['SistemasCursosController', 'crearModulo']));
$r->addRoute('POST', '/modulos/update', Route::auth(['SistemasCursosController', 'editarModulo']));
$r->addRoute('POST', '/temas/create', Route::auth(['SistemasCursosController', 'crearTema']));
$r->addRoute('POST', '/temas/update', Route::auth(['SistemasCursosController', 'editarTema']));
$r->addRoute('GET', '/cuestionario/{idTema}', Route::auth(['SistemasCursosController', 'cuestionario']));
$r->addRoute('POST', '/preguntas/create', Route::auth(['SistemasCursosController', 'crearPregunta']));
$r->addRoute('POST', '/preguntas/update', Route::auth(['SistemasCursosController', 'editarPregunta']));
$r->addRoute('POST', '/respuestas/create', Route::auth(['SistemasCursosController', 'crearRespuesta']));
$r->addRoute('POST', '/respuestas/correcta', Route::auth(['SistemasCursosController', 'respuestaCorrecta']));
});

//--------------------- Perfil -----------------------------------------

$r->addGroup('/perfil', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['PerfilController', 'index']));
$r->addRoute('GET', '/avatar/{id}', Route::auth(['PerfilController', 'avatarComentario']));
$r->addRoute('POST', '/cambiar-password', Route::auth(['PerfilController', 'cambiarPassword']));
$r->addRoute('POST', '/2fa/preparar', Route::auth(['TwoFactorController', 'preparar']));
$r->addRoute('POST', '/2fa/activar', Route::auth(['TwoFactorController', 'activar']));
$r->addRoute('POST', '/2fa/desactivar', Route::auth(['TwoFactorController', 'desactivar']));
$r->addRoute('POST', '/correo-recuperacion/enviar', Route::auth(['RecoveryEmailController', 'send']));
$r->addRoute('POST', '/correo-recuperacion/verificar', Route::auth(['RecoveryEmailController', 'verify']));
$r->addRoute('POST', '/correo-recuperacion/revocar', Route::auth(['RecoveryEmailController', 'revoke']));
$r->addRoute('POST', '/actualizar-datos', Route::auth(['PerfilController', 'actualizarDatos']));
$r->addRoute('POST', '/actualizar-informacion-personal', Route::auth(['PerfilController', 'actualizarInformacionPersonal']));
$r->addRoute('POST', '/actualizar-firma', Route::auth(['PerfilController', 'actualizarFirma']));
$r->addRoute('POST', '/eliminar-firma', Route::auth(['PerfilController', 'eliminarFirma']));
$r->addRoute('POST', '/actualizar-foto', Route::auth(['PerfilController', 'actualizarFoto']));
$r->addRoute('POST', '/eliminar-foto', Route::auth(['PerfilController', 'eliminarFoto']));
});

// ---------------- TELEGRAM / NOTIFICACIONES GLOBAL ----------------
$r->addRoute('POST', '/telegram/webhook', ['TelegramWebhookController', 'handle']);
$r->addRoute('POST', '/telegram/webhook/demo', ['TelegramWebhookController', 'handleDemo']);
$r->addRoute('POST', '/telegram/webhook/dev', ['TelegramWebhookController', 'handleDev']);
$r->addRoute('GET', '/telegram/poll', Route::auth(['TelegramWebhookController', 'poll']));
$r->addRoute('POST', '/token-telegram/status', Route::auth(['TokenTelegramController', 'status']));
$r->addRoute('POST', '/token-telegram/generate', Route::auth(['TokenTelegramController', 'generate']));
$r->addRoute('POST', '/token-telegram/revoke', Route::auth(['TokenTelegramController', 'revoke']));
$r->addRoute('POST', '/token-telegram/test-notification', Route::auth(['TokenTelegramController', 'testNotification']));

// ---------------- CONSTANCIA DE SITUACION FISCAL ----------------
// El listado va por GET: el DataTable usa jQuery y el layout 'main' sólo
// inyecta el token CSRF en axios (http-security.js), igual que
// /solicitud-tarjetas y /solicitud-gafetes.
// El contexto de estación lo administra el selector compartido:
// ModuleStationService + POST /api/module-context/set
$r->addGroup('/constancia-situacion-fiscal', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['ConstanciaSituacionFiscalController', 'index']));
$r->addRoute('GET', '/data', Route::auth(['ConstanciaSituacionFiscalController', 'data']));
$r->addRoute('POST', '/store', Route::auth(['ConstanciaSituacionFiscalController', 'store']));
$r->addRoute('POST', '/delete', Route::auth(['ConstanciaSituacionFiscalController', 'destroy']));
});

// ---------------- INCIDENCIAS ----------------
$r->addGroup('/incidencias', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['IncidenciasController', 'index']));
$r->addRoute('GET', '/data', Route::auth(['IncidenciasController', 'data']));
$r->addRoute('GET', '/show', Route::auth(['IncidenciasController', 'show']));
$r->addRoute('POST', '/store', Route::auth(['IncidenciasController', 'store']));
$r->addRoute('POST', '/update', Route::auth(['IncidenciasController', 'update']));
$r->addRoute('POST', '/delete', Route::auth(['IncidenciasController', 'destroy']));
});

// ---------------- COMUNICADOS ----------------
// Módulo global del Departamento Operativo (tb_comunicados_do +
// tb_comunicados_grte). Independiente de /sasisopa/comunicados.
$r->addGroup('/comunicados', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['ComunicadosDoController', 'index']));
$r->addRoute('GET', '/data', Route::auth(['ComunicadosDoController', 'data']));
$r->addRoute('GET', '/show', Route::auth(['ComunicadosDoController', 'show']));
$r->addRoute('POST', '/store', Route::auth(['ComunicadosDoController', 'store']));
$r->addRoute('POST', '/update', Route::auth(['ComunicadosDoController', 'update']));
$r->addRoute('POST', '/delete', Route::auth(['ComunicadosDoController', 'destroy']));
$r->addRoute('POST', '/acuse', Route::auth(['ComunicadosDoController', 'acuse']));
});
// ---------------- ACUSES DE RECEPCION ----------------
// Módulo global del Departamento Operativo (op_acuse_recepcion +
// op_acuse_recepcion_documentos). Sin contexto de estación.
$r->addGroup('/acuses-recepcion', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['AcusesRecepcionController', 'index']));
$r->addRoute('GET', '/data', Route::auth(['AcusesRecepcionController', 'data']));
$r->addRoute('GET', '/show', Route::auth(['AcusesRecepcionController', 'show']));
$r->addRoute('GET', '/documentos', Route::auth(['AcusesRecepcionController', 'documentos']));
$r->addRoute('GET', '/empresas', Route::auth(['AcusesRecepcionController', 'empresas']));
$r->addRoute('POST', '/store', Route::auth(['AcusesRecepcionController', 'store']));
$r->addRoute('POST', '/empresa', Route::auth(['AcusesRecepcionController', 'guardarEmpresa']));
$r->addRoute('POST', '/documento', Route::auth(['AcusesRecepcionController', 'agregarDocumento']));
$r->addRoute('POST', '/documento/delete', Route::auth(['AcusesRecepcionController', 'eliminarDocumento']));
$r->addRoute('POST', '/finalizar', Route::auth(['AcusesRecepcionController', 'finalizar']));
$r->addRoute('POST', '/delete', Route::auth(['AcusesRecepcionController', 'destroy']));
});

// ---------------- MISELANEA 30, 31 ----------------
// Proceso de inspección del Anexo 30 y 31 de la RMF (op_miselanea_*).
// Módulo del Home con contexto de estación y ejercicio (desde 2022).
$r->addGroup('/miselanea-30-31', function (RouteCollector $r) {
$r->addRoute('GET', '', Route::auth(['MiselaneaController', 'redirect']));
$r->addRoute('GET', '/{slug:documental|certificacion}/{year:\d+}', Route::auth(['MiselaneaController', 'etapa']));
$r->addRoute('GET', '/{year:\d+}', Route::auth(['MiselaneaController', 'index']));
$r->addRoute('GET', '/data', Route::auth(['MiselaneaController', 'data']));
$r->addRoute('GET', '/documentos', Route::auth(['MiselaneaController', 'documentos']));
$r->addRoute('POST', '/agregar', Route::auth(['MiselaneaController', 'agregar']));
$r->addRoute('POST', '/eliminar', Route::auth(['MiselaneaController', 'eliminar']));
});

// ---------------- RUTA FINAL ----------------
//$r->addRoute('GET', '/{url:.+}', Route::auth(['ModuloController', 'RutasModulos']));
};   
