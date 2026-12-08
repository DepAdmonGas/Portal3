<?php

declare(strict_types=1);
// --------------------------------------------------------
// AUTOLOAD Y CONFIGURACIÓN INICIAL
// --------------------------------------------------------
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/Helpers/helpers.php';

use Dotenv\Dotenv;

use App\Core\Bootstrap;
use App\Core\ErrorHandler;
use App\Core\Database;
use App\Core\Router;
use App\Core\Session;
use App\Core\Container;
use App\Core\Route;

use App\Repositories\UsuarioRepository;
use App\Repositories\EstacionRepository;

use App\Services\AuthenticationService;
use App\Services\TokenService;
use App\Services\TwoFactorRecoveryService;

use App\Controllers\LoginController;

use App\Core\Kernel;

// ============================================================
// SECURITY: Headers HTTP esenciales (Vulnerabilidad #3)
// ============================================================

// Prevenir clickjacking; permitir iframe solo para la vista previa de contratos del mismo origen.
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$vistaPreviaContrato = $requestPath === '/download'
    && in_array($_GET['tipo'] ?? '', ['contratos', 'contratos-legado'], true)
    && isset($_GET['view']);
header('X-Frame-Options: ' . ($vistaPreviaContrato ? 'SAMEORIGIN' : 'DENY'));

// Prevenir MIME sniffing
header('X-Content-Type-Options: nosniff');

// Protección XSS del navegador
header('X-XSS-Protection: 1; mode=block');

// Content Security Policy - enforcement histórica preservada literalmente.
$enforcedCsp = "default-src 'self' 'unsafe-inline' 'unsafe-eval' https://cdn.jsdelivr.net https://unpkg.com https://cdn.ckeditor.com; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://cdn.ckeditor.com; img-src 'self' data: https: blob:; font-src 'self' https://cdn.jsdelivr.net data: https://cdn.ckeditor.com; connect-src 'self' https://cdn.jsdelivr.net https://unpkg.com https://cdn.ckeditor.com; frame-ancestors 'self';";
header('Content-Security-Policy: ' . $enforcedCsp);

// Report-Only: política candidata más estricta, sin cambiar enforcement.
$frameAncestorsReportOnly = $vistaPreviaContrato ? "'self'" : "'none'";
header("Content-Security-Policy-Report-Only: default-src 'self'; script-src 'self' https://cdn.jsdelivr.net https://unpkg.com https://cdn.ckeditor.com 'unsafe-eval'; style-src 'self' https://cdn.jsdelivr.net https://cdn.ckeditor.com 'unsafe-inline'; img-src 'self' data: blob: https:; font-src 'self' data: https://cdn.jsdelivr.net https://cdn.ckeditor.com; connect-src 'self' https://www.admongas.com.mx; object-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors {$frameAncestorsReportOnly};");

// HSTS (solo si HTTPS está configurado)
if (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains; preload');
}

// Prevenir Referer leak
header('Referrer-Policy: strict-origin-when-cross-origin');

// Control de permisos del navegador
header('Permissions-Policy: geolocation=(), microphone=(), camera=()');

// --------------------------------------------------------
// CARGAR VARIABLES DE ENTORNO (.env)
// --------------------------------------------------------
$dotenv = Dotenv::createImmutable(dirname(__DIR__));
$dotenv->safeLoad(); // Usa safeLoad() para evitar error si falta .env

// ============================================================
// INICIALIZACIÓN DE SESIÓN
// ============================================================
// Cookie flags depend on APP_ENV, so load environment before creating a session.
Session::init();
// --------------------------------------------------------
// CONFIGURAR ZONA HORARIA Y CODIFICACIÓN
// --------------------------------------------------------
Bootstrap::init();
mb_internal_encoding('UTF-8');

// --------------------------------------------------------
// REGISTRAR MANEJADOR GLOBAL DE ERRORES
// (Usa Whoops en modo dev, y Monolog + página genérica en prod)
// --------------------------------------------------------
ErrorHandler::register();
Database::initialize();


// ============================================================
// DEPENDENCY INJECTION
// ============================================================

$container = new Container();


$container->singleton(
    UsuarioRepository::class,
    fn() => new UsuarioRepository()
);


$container->singleton(
    EstacionRepository::class,
    fn() => new EstacionRepository()
);


$container->singleton(
    TokenService::class,
    function ($container) {

        return new TokenService(
            $container->get(
                UsuarioRepository::class
            )
        );
    }
);


$container->singleton(
    AuthenticationService::class,
    function ($container) {

        return new AuthenticationService(
            $container->get(
                UsuarioRepository::class
            ),
            $container->get(
                EstacionRepository::class
            ),
            $container->get(
                TokenService::class
            )
        );
    }
);


$container->singleton(
    LoginController::class,
    function ($container) {

        return new LoginController(
            $container->get(
                AuthenticationService::class
            ),
            $container->get(
                TokenService::class
            ),
            $container->get(
                TwoFactorRecoveryService::class
            )
        );
    }
);


// Registrar DI en Router y Kernel

Route::setContainer($container);

Kernel::setContainer($container);


// Ejecutar aplicación

$router = new Router($container);

$router->dispatch();
