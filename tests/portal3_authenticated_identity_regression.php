<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\View;
use App\Models\Usuario;

$passed = 0;
$failed = 0;
$assert = static function (bool $condition, string $label) use (&$passed, &$failed): void {
    if ($condition) {
        echo "PASS {$label}\n";
        $passed++;
    } else {
        echo "FAIL {$label}\n";
        $failed++;
    }
};

$viewSource = (string) file_get_contents(__DIR__ . '/../app/Core/View.php');
$authSource = (string) file_get_contents(__DIR__ . '/../app/Core/Auth.php');
$middlewareSource = (string) file_get_contents(__DIR__ . '/../app/Middleware/AuthMiddleware.php');
$capabilityView = (string) file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/configuration-capabilities.php');
$checadorController = (string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php');
$chequesController = (string) file_get_contents(__DIR__ . '/../app/Controllers/SolicitudChequeController.php');
$cardsController = (string) file_get_contents(__DIR__ . '/../app/Controllers/TarjetasController.php');
$sasisopaController = (string) file_get_contents(__DIR__ . '/../app/Controllers/SasisopaController.php');
$sgmController = (string) file_get_contents(__DIR__ . '/../app/Controllers/SgmController.php');

$identityMethod = new ReflectionMethod(View::class, 'identityFor');
$identityMethod->setAccessible(true);
$authenticatedUser = new Usuario();
$authenticatedUser->setRawAttributes([
    'id' => 90210,
    'nombre' => 'Carmen Hernández Rojas',
    'email' => 'authenticated@example.test',
    'id_puesto' => 13,
]);
$authenticatedUser->setRelation('puesto', (object) ['tipo_puesto' => 'Dirección de Operaciones']);
$identity = $identityMethod->invoke(null, $authenticatedUser, '/assets/profile-authenticated.png');

$assert($identity['id'] === 90210
    && $identity['full_name'] === 'Carmen Hernández Rojas'
    && $identity['position_name'] === 'Dirección de Operaciones'
    && $identity['email'] === 'authenticated@example.test'
    && $identity['avatar_url'] === '/assets/profile-authenticated.png'
    && $identity['state'] === 'authenticated',
    'canonical identity projection takes name, position, email, and avatar from one authenticated Usuario');

$missingIdentity = $identityMethod->invoke(null, null, '/assets/profile-placeholder.png');
$assert($missingIdentity['state'] === 'unavailable'
    && $missingIdentity['id'] === null
    && $missingIdentity['full_name'] === ''
    && $missingIdentity['position_name'] === ''
    && $missingIdentity['email'] === '',
    'missing authentication data stays explicitly empty instead of impersonating a user');

$temporaryTemplate = tempnam(sys_get_temp_dir(), 'portal3-identity-view-');
if ($temporaryTemplate === false) {
    $assert(false, 'isolated template fixture created');
} else {
    try {
        file_put_contents($temporaryTemplate, <<<'PHP'
<?php foreach ($users as $user): ?><?= htmlspecialchars($user['name'], ENT_QUOTES, 'UTF-8') ?><?php endforeach; ?>|<?= $moduleStationSelector ?>
PHP);
        $renderMethod = new ReflectionMethod(View::class, 'renderTemplateContent');
        $renderMethod->setAccessible(true);
        $rendered = $renderMethod->invoke(null, $temporaryTemplate, [
            'users' => [['name' => 'Directorio de prueba']],
            'moduleStationSelector' => 'no debe reemplazar el selector calculado',
        ], 'Selector institucional');
        $assert(str_contains($rendered, 'Directorio de prueba|Selector institucional')
            && $authenticatedUser->id === 90210,
            'page-local $user loop renders normally without changing the authenticated layout identity');
    } finally {
        @unlink($temporaryTemplate);
    }
}

$assert(str_contains($capabilityView, 'foreach ($users as $user)')
    && str_contains($viewSource, 'renderTemplateContent($viewPath, $viewData, $moduleStationSelector)'),
    'the real capability directory collision is isolated by the production view renderer');
$assert(str_contains($viewSource, '$authenticatedUser = Auth::user()')
    && str_contains($viewSource, 'PerfilFotoService::url($authenticatedUser)')
    && !str_contains($viewSource, '$_GET')
    && !str_contains($viewSource, 'Request::input'),
    'the shared identity and avatar originate from Auth::user(), not request parameters');
$assert(str_contains($authSource, "Session::get('usuario')")
    && str_contains($authSource, 'Usuario::find($id)')
    && str_contains($middlewareSource, "Session::get('usuario')['id']")
    && str_contains($middlewareSource, '$payload->sub'),
    'authenticated model lookup is tied to the validated session and token subject');
$layoutDataMethod = new ReflectionMethod(View::class, 'layoutData');
$layoutDataMethod->setAccessible(true);
$targetUser = new Usuario();
$targetUser->setRawAttributes([
    'id' => 90211,
    'nombre' => 'Usuario administrado de prueba',
    'email' => 'target@example.test',
    'id_puesto' => 6,
]);
$targetIdentity = ['id' => 90211, 'full_name' => 'Usuario administrado de prueba'];
$layoutData = $layoutDataMethod->invoke(null, [
    'user' => $authenticatedUser,
    'portalIdentity' => $identity,
    'foto_perfil_url' => '/assets/profile-authenticated.png',
], [
    'user' => $targetUser,
    'portalIdentity' => $targetIdentity,
    'foto_perfil_url' => '/assets/profile-target.png',
    'title' => 'Prueba de página',
], 'Selector institucional');
$assert($layoutData['user'] === $authenticatedUser
    && $layoutData['portalIdentity'] === $identity
    && $layoutData['foto_perfil_url'] === '/assets/profile-authenticated.png'
    && $layoutData['title'] === 'Prueba de página'
    && $layoutData['moduleStationSelector'] === 'Selector institucional',
    'controller-supplied target user cannot replace authenticated layout identity or avatar');
$assert(str_contains($checadorController, "'departamento-operativo/2-recursos-humanos/checador/configuration'")
    && str_contains($checadorController, "'departamento-operativo/2-recursos-humanos/checador/configuration-capabilities'")
    && str_contains($checadorController, "'daily-attendance' => 'daily-attendance'")
    && str_contains($checadorController, "'journeys' => 'workspace-journeys'"),
    'Checador configuration, capability admin, daily attendance, and journeys use the central view renderer');
$assert(str_contains($chequesController, "View::render('departamento-operativo/1-corporativo/solicitud-cheque/index'")
    && str_contains($cardsController, 'View::render(\'tarjetas/index\', $data, \'main\')')
    && str_contains($sasisopaController, 'View::render(\'sasisopa/index\', $data, \'sasisopa\')')
    && str_contains($sgmController, 'View::render(\'sgm/index\', $data, \'sgm\')'),
    'Cheques, Tarjetas, SASISOPA, and SGM also share the protected Portal3 renderer');

$layouts = ['main', 'configuracion', 'departamento-operativo', 'sasisopa', 'sgm'];
foreach ($layouts as $layoutName) {
    $layout = (string) file_get_contents(__DIR__ . '/../app/Views/layouts/' . $layoutName . '.php');
    $assert(str_contains($layout, '$portalIdentity[\'full_name\']')
        && str_contains($layout, '$portalIdentity[\'position_name\']')
        && str_contains($layout, '$portalIdentity[\'email\']')
        && str_contains($layout, '$portalIdentity[\'avatar_url\']')
        && str_contains($layout, 'htmlspecialchars($profileNameDisplay')
        && str_contains($layout, 'htmlspecialchars($profilePositionDisplay')
        && str_contains($layout, 'htmlspecialchars($profileEmailDisplay'),
        "{$layoutName} layout uses the shared escaped authenticated identity in sidebar and profile");
}

echo 'IDENTITY_REGRESSION ' . json_encode(['passed' => $passed, 'failed' => $failed], JSON_UNESCAPED_SLASHES) . PHP_EOL;
exit($failed === 0 ? 0 : 1);
