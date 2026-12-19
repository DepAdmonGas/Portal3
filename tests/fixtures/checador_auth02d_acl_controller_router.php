<?php

declare(strict_types=1);

use App\Controllers\ConfiguracionController;
use Illuminate\Database\Capsule\Manager as Capsule;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (getenv('APP_ENV') !== 'test' || getenv('CHECADOR_AUTH02D_ISOLATED_MARIADB') !== '1') {
    http_response_code(404);
    exit;
}

$capsule = new Capsule();
$capsule->addConnection([
    'driver' => 'mysql', 'host' => getenv('DB_HOST') ?: '127.0.0.1',
    'port' => getenv('DB_PORT') ?: '3306', 'database' => getenv('DB_DATABASE') ?: '',
    'username' => getenv('DB_USERNAME') ?: 'root', 'password' => getenv('DB_PASSWORD') ?: '',
    'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '',
]);
$capsule->setAsGlobal();
$capsule->bootEloquent();

// This isolated endpoint exercises only the real controller writer methods.
$_SESSION = ['permisos' => ['configuracion' => [
    'crear' => true, 'editar' => true, 'eliminar' => true,
]]];

$controller = new ConfiguracionController();
$id = (int) ($_GET['id'] ?? 0);
switch ((string) ($_GET['action'] ?? '')) {
    case 'position-create': $controller->createModulosDptoOperativoPuestos(); break;
    case 'position-update': $controller->updateModulosDptoOperativoPuestos($id); break;
    case 'position-delete': $controller->deleteModulosDptoOperativoPuestos(); break;
    case 'user-create': $controller->createModulosDptoOperativoUsuarios(); break;
    case 'user-update': $controller->updateModulosDptoOperativoUsuarios($id); break;
    case 'user-delete': $controller->deleteModulosDptoOperativUsuarios(); break;
    case 'module-create': $controller->createModulosDptoOperativo(); break;
    case 'module-update': $controller->updateModulosDptoOperativo(); break;
    case 'module-delete': $controller->deleteModulosDptoOperativo(); break;
    case 'submodule-create': $controller->createSubmodulosDptoOperativo(); break;
    case 'submodule-update': $controller->updateSubmodulosDptoOperativo(); break;
    case 'submodule-delete': $controller->deleteSubmodulosDptoOperativo(); break;
    default:
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'unknown_test_action']);
}
