<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use FastRoute\DataGenerator\GroupCountBased;
use FastRoute\RouteCollector;
use FastRoute\RouteParser\Std;

$collector = new RouteCollector(new Std(), new GroupCountBased());
$register = require dirname(__DIR__) . '/routes/web.php';
$register($collector);
$data = $collector->getData();
$routes = [];
foreach ($data[0] as $method => $items) {
    foreach ($items as $path => $handler) $routes[] = [$method, $path, $handler];
}
foreach ($data[1] as $method => $chunks) {
    foreach ($chunks as $chunk) {
        foreach ($chunk['routeMap'] as $entry) {
            $routes[] = [$method, null, $entry[0]];
        }
    }
}
$checked = 0;
$rotation = [];
$errors = [];
foreach ($routes as [$method, $path, $handler]) {
    if (!$handler instanceof Closure) continue;
    $vars = (new ReflectionFunction($handler))->getStaticVariables();
    $target = $vars['handler'] ?? null;
    if (!is_array($target) || count($target) !== 2 || !str_starts_with((string) $target[0], 'Checador')) continue;
    [$controller, $action] = $target;
    $class = 'App\\Controllers\\' . $controller;
    $checked++;
    if (!class_exists($class) || !method_exists($class, $action) || !(new ReflectionMethod($class, $action))->isPublic()) {
        $errors[] = "$method " . ($path ?? '[ruta con parámetros]') . " $class::$action";
        continue;
    }
    if (in_array($action, ['scheduleRotationPreview', 'scheduleRotationConfirm'], true)) {
        $rotation[$action] = [$method, $path, $vars['middlewares'] ?? []];
    }
}
foreach (['scheduleRotationPreview' => '/departamento-operativo/recursos-humanos/checador/programacion-semanal/rotacion/preview',
          'scheduleRotationConfirm' => '/departamento-operativo/recursos-humanos/checador/programacion-semanal/rotacion/confirmar'] as $action => $path) {
    if (($rotation[$action] ?? null) !== ['POST', $path, ['auth', 'csrf', 'dpto-operativo-activo']]) $errors[] = "Contrato HTTP inválido: $action";
}
if ($checked < 50) $errors[] = "Número insuficiente de rutas inspeccionadas: $checked";
if ($errors !== []) {
    fwrite(STDERR, implode(PHP_EOL, $errors) . PHP_EOL);
    exit(1);
}
echo "CHECADOR_ROUTE_INTEGRITY: $checked destinos públicos válidos; contratos de rotación POST protegidos.\n";
