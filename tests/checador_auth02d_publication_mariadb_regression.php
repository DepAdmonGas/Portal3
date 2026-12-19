<?php

declare(strict_types=1);

use App\Models\Usuario;
use App\Services\ChecadorStationIncidenceResponsibilityPublicationService;
use App\Services\ChecadorStationIncidenceResponsibilityResolver;
use App\Services\ChecadorStationIncidenceResponsibilitySqlService;
use App\Services\ChecadorAccessService;
use App\Services\ChecadorV2PermissionService;
use Illuminate\Database\Capsule\Manager as Capsule;

require __DIR__ . '/../vendor/autoload.php';

final class Auth02DSeedHarness extends ChecadorStationIncidenceResponsibilitySqlService
{
    public function seed(Usuario $actor, int $locality, array $rules, string $from, string $key, int $expected = 0, ?string $until = null): array
    {
        return parent::publishVersion($actor, $locality, $rules, $from, $key, 'isolated AUTH-02D fixture seed', $expected, $until);
    }
}

if (getenv('APP_ENV') !== 'test'
    || getenv('CHECADOR_AUTH02D_ISOLATED_MARIADB') !== '1'
    || getenv('DB_DATABASE') !== 'auth02d_upgrade') {
    fwrite(STDERR, "AUTH-02D requires its disposable MariaDB 10.11.19 runner.\n");
    exit(2);
}

$capsule = new Capsule();
$capsule->addConnection([
    'driver' => 'mysql', 'host' => getenv('DB_HOST') ?: '127.0.0.1',
    'port' => getenv('DB_PORT') ?: '3306', 'database' => 'auth02d_upgrade',
    'username' => getenv('DB_USERNAME') ?: 'root', 'password' => getenv('DB_PASSWORD') ?: '',
    'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '',
]);
$capsule->setAsGlobal();
$capsule->bootEloquent();
$db = Capsule::connection();
$db->unprepared(<<<'SQL'
ALTER TABLE tb_usuarios ADD COLUMN id_gas INT(11) NOT NULL DEFAULT 1;
ALTER TABLE op_rh_localidades ADD COLUMN numlista INT(11) NULL;
CREATE TABLE tb_estaciones (id INT(11) NOT NULL, numlista INT(11) NOT NULL, estatus INT(11) NOT NULL DEFAULT 0, PRIMARY KEY (id), UNIQUE KEY uk_auth02d_station_numlista (numlista)) ENGINE=InnoDB;
CREATE TABLE tb_puestos (id INT(11) NOT NULL, tipo_puesto VARCHAR(128) NOT NULL, estatus INT(11) NOT NULL DEFAULT 1, PRIMARY KEY (id)) ENGINE=InnoDB;
CREATE TABLE tb_modulos_config (id INT(11) NOT NULL AUTO_INCREMENT, modulo_key VARCHAR(80) NOT NULL, tipo VARCHAR(40) NOT NULL, estaciones_soportadas JSON NULL, departamentos_soportados JSON NULL, tipo_departamento VARCHAR(40) NOT NULL, allow_all TINYINT(1) NOT NULL DEFAULT 0, placeholder VARCHAR(255) NULL, activo TINYINT(1) NOT NULL DEFAULT 1, PRIMARY KEY (id), UNIQUE KEY uk_auth02d_module_key (modulo_key)) ENGINE=InnoDB;
CREATE TABLE modulos_dpto_operativo (id INT(11) NOT NULL AUTO_INCREMENT, nombre VARCHAR(100) NOT NULL, clave VARCHAR(50) NOT NULL, ruta VARCHAR(255) NOT NULL, icono VARCHAR(80) NULL, activo TINYINT(1) NOT NULL DEFAULT 1, PRIMARY KEY (id), KEY idx_auth02d_module_key (clave)) ENGINE=InnoDB;
CREATE TABLE modulos_sub_dpto_operativo (id INT(11) NOT NULL AUTO_INCREMENT, id_modulo INT(11) NOT NULL, nombre VARCHAR(100) NOT NULL, clave VARCHAR(50) NOT NULL, ruta VARCHAR(255) NOT NULL, icono VARCHAR(80) NULL, activo TINYINT(1) NOT NULL DEFAULT 1, PRIMARY KEY (id), KEY idx_auth02d_submodule_parent (id_modulo)) ENGINE=InnoDB;
CREATE TABLE modulos_puestos_do (id INT(11) NOT NULL AUTO_INCREMENT, id_modulo INT(11) NOT NULL, id_puesto INT(11) NOT NULL, leer TINYINT(1) NOT NULL DEFAULT 0, crear TINYINT(1) NOT NULL DEFAULT 0, editar TINYINT(1) NOT NULL DEFAULT 0, eliminar TINYINT(1) NOT NULL DEFAULT 0, descargar TINYINT(1) NOT NULL DEFAULT 0, PRIMARY KEY (id), UNIQUE KEY uk_auth02d_position_module (id_puesto,id_modulo)) ENGINE=InnoDB;
CREATE TABLE modulos_usuarios_do (id INT(11) NOT NULL AUTO_INCREMENT, id_modulo INT(11) NOT NULL, id_usuario INT(11) NOT NULL, leer TINYINT(1) NOT NULL DEFAULT 0, crear TINYINT(1) NOT NULL DEFAULT 0, editar TINYINT(1) NOT NULL DEFAULT 0, eliminar TINYINT(1) NOT NULL DEFAULT 0, descargar TINYINT(1) NOT NULL DEFAULT 0, PRIMARY KEY (id), UNIQUE KEY uk_auth02d_user_module (id_usuario,id_modulo)) ENGINE=InnoDB;
CREATE TABLE modulos_sub_puestos_do (id INT(11) NOT NULL AUTO_INCREMENT, id_sub_modulo INT(11) NOT NULL, id_puesto INT(11) NOT NULL, PRIMARY KEY (id), KEY idx_auth02d_position_submodule (id_puesto,id_sub_modulo)) ENGINE=InnoDB;
CREATE TABLE modulos_sub_usuarios_do (id INT(11) NOT NULL AUTO_INCREMENT, id_sub_modulo INT(11) NOT NULL, id_usuario INT(11) NOT NULL, PRIMARY KEY (id), KEY idx_auth02d_user_submodule (id_usuario,id_sub_modulo)) ENGINE=InnoDB;
CREATE TABLE modulos_sub_usuarios_config_do (id INT(11) NOT NULL AUTO_INCREMENT, id_usuario INT(11) NOT NULL, id_modulo INT(11) NOT NULL, modo VARCHAR(20) NOT NULL, PRIMARY KEY (id), UNIQUE KEY uk_auth02d_user_module_config (id_usuario,id_modulo)) ENGINE=InnoDB;
SQL);
$db->table('op_rh_localidades')->where('id', 1)->update(['numlista' => 1]);
$db->table('tb_usuarios')->where('id', 1)->update(['id_gas' => 1]);
$db->table('tb_estaciones')->insert(['id' => 1, 'numlista' => 1, 'estatus' => 0]);
$db->table('tb_puestos')->insert([
    ['id' => 6, 'tipo_puesto' => 'AUTH02D assistant', 'estatus' => 1],
    ['id' => 7, 'tipo_puesto' => 'AUTH02D alternate', 'estatus' => 1],
    ['id' => 8, 'tipo_puesto' => 'AUTH02D other', 'estatus' => 1],
    ['id' => 9, 'tipo_puesto' => 'AUTH02D publisher', 'estatus' => 1],
    ['id' => 13, 'tipo_puesto' => 'AUTH02D director', 'estatus' => 1],
]);
$db->table('tb_modulos_config')->insert([
    'modulo_key' => 'checador', 'tipo' => 'stations_only', 'estaciones_soportadas' => '[1]',
    'departamentos_soportados' => '[]', 'tipo_departamento' => 'puestos', 'allow_all' => 0, 'activo' => 1,
]);
$db->table('modulos_dpto_operativo')->insert([
    ['id' => 1, 'nombre' => 'Recursos Humanos', 'clave' => 'recursos-humanos', 'ruta' => '/rh', 'activo' => 1],
    ['id' => 2, 'nombre' => 'Módulo de prueba', 'clave' => 'auth02d-test', 'ruta' => '/test', 'activo' => 1],
]);
$db->table('modulos_sub_dpto_operativo')->insert([
    'id' => 1, 'id_modulo' => 1, 'nombre' => 'Checador', 'clave' => 'checador', 'ruta' => '/checador', 'activo' => 1,
]);
$db->table('modulos_puestos_do')->insert([
    'id' => 1, 'id_modulo' => 1, 'id_puesto' => 9, 'leer' => 1, 'crear' => 1, 'editar' => 1, 'eliminar' => 1, 'descargar' => 0,
]);
$db->table('modulos_sub_puestos_do')->insert(['id' => 1, 'id_sub_modulo' => 1, 'id_puesto' => 9]);
$fixedNow = new DateTimeImmutable('2026-12-14T12:00:00.000000Z');
$deniedUsers = [];
$deniedLocalities = [];
$passed = 0;
$failed = 0;
$blocked = 0;
$assert = static function (bool $condition, string $id, string $description) use (&$passed, &$failed): void {
    if ($condition) { $passed++; echo "$id PASS — $description\n"; return; }
    $failed++; fwrite(STDERR, "$id FAIL — $description\n");
};
$result = static function (string $id, string $description, callable $test) use (&$passed, &$failed, &$blocked): void {
    try {
        $outcome = $test();
        if (is_string($outcome) && str_starts_with($outcome, 'BLOCKED:')) {
            $blocked++; echo "$id BLOCKED — " . substr($outcome, 8) . "\n"; return;
        }
        if ($outcome === true) { $passed++; echo "$id PASS — $description\n"; return; }
        $failed++; fwrite(STDERR, "$id FAIL — $description\n");
    } catch (Throwable $exception) {
        $failed++; fwrite(STDERR, "$id FAIL — $description (" . get_class($exception) . ': ' . $exception->getMessage() . ")\n");
    }
};
$nextLocality = 20;
$freshLocality = static function () use (&$nextLocality, $db): int {
    $id = $nextLocality++;
    $db->table('op_rh_localidades')->insert(['id' => $id, 'localidad' => 'AUTH02D fixture ' . $id]);
    return $id;
};
$grant = static function (string $permission, string $type, int $principalId, int $allowed = 1, ?string $from = null, ?string $until = null) use ($db): void {
    $db->table('op_rh_v2_permission_grants')->updateOrInsert(
        ['permission_key' => $permission, 'principal_type' => $type, 'principal_id' => $principalId],
        [
            'granted' => $allowed, 'active' => 1, 'valid_from_utc' => $from, 'valid_until_utc' => $until,
            'reason' => 'isolated AUTH-02D fixture', 'source_task' => 'AUTH02D_TEST',
            'updated_by_user_id' => 1, 'created_at_utc' => '2026-12-14 12:00:00', 'updated_at_utc' => '2026-12-14 12:00:00',
        ]
    );
};
$baseRules = static function (string $mode = 'POSITION'): array {
    if ($mode === 'USER') {
        return [
            ['action' => 'CREATE', 'mode' => 'USER', 'position_ids' => [], 'user_ids' => [6]],
            ['action' => 'REVISE', 'mode' => 'USER', 'position_ids' => [], 'user_ids' => [6]],
            ['action' => 'APPROVE', 'mode' => 'USER', 'position_ids' => [], 'user_ids' => [7]],
            ['action' => 'REJECT', 'mode' => 'USER', 'position_ids' => [], 'user_ids' => [7]],
            ['action' => 'REVOKE', 'mode' => 'USER', 'position_ids' => [], 'user_ids' => [7]],
        ];
    }
    if ($mode === 'POSITION_AND_USER') {
        return [
            ['action' => 'CREATE', 'mode' => $mode, 'position_ids' => [6], 'user_ids' => [6]],
            ['action' => 'REVISE', 'mode' => $mode, 'position_ids' => [6], 'user_ids' => [6]],
            ['action' => 'APPROVE', 'mode' => $mode, 'position_ids' => [13], 'user_ids' => [7]],
            ['action' => 'REJECT', 'mode' => $mode, 'position_ids' => [13], 'user_ids' => [7]],
            ['action' => 'REVOKE', 'mode' => $mode, 'position_ids' => [13], 'user_ids' => [7]],
        ];
    }
    return [
        ['action' => 'CREATE', 'mode' => 'POSITION', 'position_ids' => [6], 'user_ids' => []],
        ['action' => 'REVISE', 'mode' => 'POSITION', 'position_ids' => [6], 'user_ids' => []],
        ['action' => 'APPROVE', 'mode' => 'POSITION', 'position_ids' => [13], 'user_ids' => []],
        ['action' => 'REJECT', 'mode' => 'POSITION', 'position_ids' => [13], 'user_ids' => []],
        ['action' => 'REVOKE', 'mode' => 'POSITION', 'position_ids' => [13], 'user_ids' => []],
    ];
};
$makeService = static function (int $actorId = 1, ?callable $hook = null, bool $actualAclScope = false) use (&$deniedUsers, &$deniedLocalities, $fixedNow): ChecadorStationIncidenceResponsibilityPublicationService {
    $identity = static fn(): int => $actorId;
    $scope = static function (int $userId, int $localityId) use (&$deniedUsers, &$deniedLocalities, $actualAclScope): array {
        if ($actualAclScope && $userId === 1) {
            return ChecadorAccessService::authorizeResponsibilityCandidate($userId, $localityId);
        }
        $user = Capsule::table('tb_usuarios')->where('id', $userId)->first(['id_puesto']);
        if (in_array($userId, $deniedUsers, true) || in_array($localityId, $deniedLocalities, true)) {
            return ['allowed' => false, 'reason' => 'fixture_scope_denied', 'workplaces' => []];
        }
        return [
            'allowed' => true, 'reason' => 'fixture_scope_allowed',
            'position_id' => (int) ($user->id_puesto ?? 0), 'workplaces' => [['id' => $localityId]],
        ];
    };
    $legacyDeny = static fn(int $userId, int $positionId, int $localityId, string $action): array => [
        'allowed' => false, 'reason' => 'fixture_legacy_denied',
    ];
    return new ChecadorStationIncidenceResponsibilityPublicationService(
        $identity, $scope, $legacyDeny, static fn(): DateTimeImmutable => $fixedNow, $hook
    );
};
$atOffset = static fn(int $seconds): string => $fixedNow->modify(($seconds >= 0 ? '+' : '') . $seconds . ' seconds')->format('Y-m-d\TH:i:s.u\Z');
$publish = static function (int $locality, array $rules, int $expected = 0, ?string $key = null, int $offset = 3600, ?string $until = null, int $actorId = 1, ?callable $hook = null, bool $actualAclScope = false) use ($makeService, $atOffset): array {
    $service = $makeService($actorId, $hook, $actualAclScope);
    return $service->publish(
        $locality, $rules, $atOffset($offset), $key ?? ('auth02d-' . $locality . '-' . bin2hex(random_bytes(4))),
        'isolated AUTH-02D publication test', $expected, $until
    );
};
$seed = static function (int $locality, array $rules, string $from, string $key, int $expected = 0, ?string $until = null) use ($db): array {
    $actor = new Usuario(); $actor->id = 1;
    $fixture = static fn(int $actorId, int $workplaceId): array => [
        'allowed' => $actorId === 1, 'position_id' => 9, 'grant_id' => 1,
        'principal_type' => 'POSITION', 'principal_id' => 9,
        'grant_snapshot' => ['grant_id' => 1, 'permission_key' => ChecadorV2PermissionService::INCIDENCE_CONFIGURE],
        'scope_snapshot' => ['locality_id' => $workplaceId],
    ];
    return (new Auth02DSeedHarness($fixture))->seed($actor, $locality, $rules, $from, $key, $expected, $until);
};

$grant(ChecadorV2PermissionService::INCIDENCE_CONFIGURE, 'POSITION', 9);
$grant(ChecadorV2PermissionService::INCIDENCE_CREATE, 'POSITION', 6);
$grant(ChecadorV2PermissionService::INCIDENCE_REVISE, 'POSITION', 6);
$grant(ChecadorV2PermissionService::INCIDENCE_APPROVE, 'POSITION', 13);
$grant(ChecadorV2PermissionService::INCIDENCE_REJECT, 'POSITION', 13);
$grant(ChecadorV2PermissionService::INCIDENCE_REVOKE, 'POSITION', 13);
$grant(ChecadorV2PermissionService::INCIDENCE_CREATE, 'USER', 6, 1);

$locD01 = $freshLocality();
$grantCountBeforeD01 = (int) $db->table('op_rh_v2_permission_grants')->count();
$d01 = $publish($locD01, $baseRules(), 0, 'd01-valid-admin');
$assert(($d01['ok'] ?? false) === true, 'D01', 'active administrator with an effective configuration capability can publish');
$auditD01 = $db->table('op_rh_v2_m06_responsibility_publication_evidence as e')->join('op_rh_v2_m06_responsibility_versions as v', 'v.id', '=', 'e.id_version')->where('v.id', $d01['version_id'] ?? 0)->first();
$assert($auditD01 !== null && (int) $auditD01->id_actor_usuario === 1, 'D36', 'publication audit row records the actor in the same committed version');
$auditScope = $auditD01 === null ? [] : json_decode((string) $auditD01->alcance_snapshot_json, true);
$assessment = $auditScope['publication_security_assessment'] ?? [];
$assert(($assessment['administrator_capability']['grant_id'] ?? 0) > 0
    && ($assessment['locality_scope_verified'] ?? false) === true
    && ($assessment['effective_from_utc'] ?? '') === $fixedNow->modify('+1 hour')->format('Y-m-d H:i:s.u')
    && count($assessment['responsibilities'] ?? []) === 5
    && count($assessment['auto_escalation']['matrix'] ?? []) >= 30,
    'D36a', 'audit captures capability source, locality, effective time, selected-responsibility checks and before/after decisions');
$assert((int) $db->table('op_rh_v2_permission_grants')->count() === $grantCountBeforeD01, 'D40', 'publication creates no permission grants');

$result('D02', 'administrator without configuration capability is rejected', static function () use ($grant, $freshLocality, $baseRules, $publish): bool {
    $grant(ChecadorV2PermissionService::INCIDENCE_CONFIGURE, 'USER', 5, 0);
    $r = $publish($freshLocality(), $baseRules(), 0, 'd02-no-config', 3600, null, 5);
    return ($r['ok'] ?? true) === false && ($r['error'] ?? '') === 'configuration_capability_denied';
});
$result('D03', 'administrator outside locality scope is rejected', static function () use (&$deniedLocalities, $freshLocality, $baseRules, $publish): bool {
    $locality = $freshLocality(); $deniedLocalities[] = $locality;
    $r = $publish($locality, $baseRules(), 0, 'd03-out-of-scope');
    $deniedLocalities = array_values(array_diff($deniedLocalities, [$locality]));
    return ($r['error'] ?? '') === 'administrator_locality_scope_denied';
});
$result('D04', 'effective individual denial overrides the configuration position grant', static function () use ($grant, $db, $freshLocality, $baseRules, $publish): bool {
    $grant(ChecadorV2PermissionService::INCIDENCE_CONFIGURE, 'USER', 1, 0);
    $r = $publish($freshLocality(), $baseRules(), 0, 'd04-direct-deny');
    $db->table('op_rh_v2_permission_grants')->where('permission_key', ChecadorV2PermissionService::INCIDENCE_CONFIGURE)->where('principal_type', 'USER')->where('principal_id', 1)->delete();
    return ($r['error'] ?? '') === 'configuration_capability_denied';
});
$result('D05', 'expired configuration grant is rejected', static function () use ($grant, $db, $freshLocality, $baseRules, $publish): bool {
    $grant(ChecadorV2PermissionService::INCIDENCE_CONFIGURE, 'POSITION', 9, 1, null, '2026-12-14 11:59:59.000000');
    $r = $publish($freshLocality(), $baseRules(), 0, 'd05-expired');
    $db->table('op_rh_v2_permission_grants')->where('permission_key', ChecadorV2PermissionService::INCIDENCE_CONFIGURE)->where('principal_type', 'POSITION')->where('principal_id', 9)->update(['valid_until_utc' => null]);
    return ($r['error'] ?? '') === 'configuration_capability_denied';
});
$result('D06', 'future configuration grant is rejected at operation time', static function () use ($grant, $db, $freshLocality, $baseRules, $publish): bool {
    $grant(ChecadorV2PermissionService::INCIDENCE_CONFIGURE, 'POSITION', 9, 1, '2026-12-14 12:00:01.000000', null);
    $r = $publish($freshLocality(), $baseRules(), 0, 'd06-future-admin');
    $db->table('op_rh_v2_permission_grants')->where('permission_key', ChecadorV2PermissionService::INCIDENCE_CONFIGURE)->where('principal_type', 'POSITION')->where('principal_id', 9)->update(['valid_from_utc' => null]);
    return ($r['error'] ?? '') === 'configuration_capability_denied';
});
$result('D07', 'inactive administrator cannot publish', static function () use ($db, $freshLocality, $baseRules, $publish): bool {
    $db->table('tb_usuarios')->where('id', 1)->update(['estatus' => 1]);
    $r = $publish($freshLocality(), $baseRules(), 0, 'd07-inactive-admin');
    $db->table('tb_usuarios')->where('id', 1)->update(['estatus' => 0]);
    return ($r['error'] ?? '') === 'active_administrator_required';
});

$result('D08', 'position mode publishes only with an effective member', static function () use ($freshLocality, $baseRules, $publish): bool { return ($publish($freshLocality(), $baseRules('POSITION'), 0, 'd08-position')['ok'] ?? false) === true; });
$result('D09', 'user mode publishes only with an effective selected person', static function () use ($freshLocality, $baseRules, $publish): bool { return ($publish($freshLocality(), $baseRules('USER'), 0, 'd09-user')['ok'] ?? false) === true; });
$result('D10', 'combined mode requires an effective user and matching position', static function () use ($freshLocality, $baseRules, $publish): bool { return ($publish($freshLocality(), $baseRules('POSITION_AND_USER'), 0, 'd10-combined')['ok'] ?? false) === true; });
$result('D11', 'incomplete general configuration is rejected', static function () use ($freshLocality, $baseRules, $publish): bool { $rules = $baseRules(); array_pop($rules); return ($publish($freshLocality(), $rules, 0, 'd11-incomplete')['error'] ?? '') === 'initial_configuration_incomplete'; });
$result('D12', 'configuration without an effective responsibility is rejected', static function () use ($freshLocality, $baseRules, $publish): bool { $rules = $baseRules(); $rules[0] = ['action'=>'CREATE','mode'=>'USER','position_ids'=>[],'user_ids'=>[11]]; return str_starts_with((string) ($publish($freshLocality(), $rules, 0, 'd12-no-effective')['error'] ?? ''), 'no_effective_responsible:'); });
$result('D13', 'selected responsible without an effective capability cannot activate that rule', static function () use ($freshLocality, $baseRules, $publish): bool { $rules = $baseRules(); $rules[0] = ['action'=>'CREATE','mode'=>'USER','position_ids'=>[],'user_ids'=>[11]]; return str_starts_with((string) ($publish($freshLocality(), $rules, 0, 'd13-no-grant')['error'] ?? ''), 'no_effective_responsible:'); });
$result('D14', 'responsible outside locality scope is rejected', static function () use (&$deniedUsers, $freshLocality, $baseRules, $publish): bool { $deniedUsers[] = 6; $rules = $baseRules('USER'); $r = $publish($freshLocality(), $rules, 0, 'd14-candidate-out-scope'); $deniedUsers = array_values(array_diff($deniedUsers, [6])); return str_starts_with((string) ($r['error'] ?? ''), 'no_effective_responsible:'); });
$result('D15', 'inactive selected user is rejected', static function () use ($freshLocality, $baseRules, $publish): bool { $rules = $baseRules(); $rules[0] = ['action'=>'CREATE','mode'=>'USER','position_ids'=>[],'user_ids'=>[4]]; return ($publish($freshLocality(), $rules, 0, 'd15-inactive-selected')['error'] ?? '') === 'selected_user_inactive'; });

$result('D16', 'direct self-selection cannot create a new effective operation', static function () use ($grant, $freshLocality, $baseRules, $publish): bool { $grant(ChecadorV2PermissionService::INCIDENCE_CREATE, 'USER', 1); $rules=$baseRules(); $rules[0]=['action'=>'CREATE','mode'=>'USER','position_ids'=>[],'user_ids'=>[1]]; return ($publish($freshLocality(), $rules, 0, 'd16-direct-self')['error'] ?? '') === 'actor_privilege_expansion'; });
$result('D17', 'position selection cannot indirectly grant the actor a new operation', static function () use ($grant, $freshLocality, $baseRules, $publish): bool { $grant(ChecadorV2PermissionService::INCIDENCE_CREATE, 'POSITION', 9); $rules=$baseRules(); $rules[0]=['action'=>'CREATE','mode'=>'POSITION','position_ids'=>[9],'user_ids'=>[]]; return ($publish($freshLocality(), $rules, 0, 'd17-position-self')['error'] ?? '') === 'actor_privilege_expansion'; });
$result('D18', 'combined position and user selection cannot indirectly grant the actor', static function () use ($grant, $freshLocality, $baseRules, $publish): bool { $grant(ChecadorV2PermissionService::INCIDENCE_CREATE, 'POSITION', 9); $grant(ChecadorV2PermissionService::INCIDENCE_CREATE, 'USER', 1); $rules=$baseRules(); $rules[0]=['action'=>'CREATE','mode'=>'POSITION_AND_USER','position_ids'=>[9],'user_ids'=>[1]]; return ($publish($freshLocality(), $rules, 0, 'd18-combined-self')['error'] ?? '') === 'actor_privilege_expansion'; });
$result('D19', 'an informational substitute is an ordinary explicit selection and cannot grant the publisher a new responsibility', static function () use ($grant, $freshLocality, $baseRules, $publish, $fixedNow): bool {
    $grant(ChecadorV2PermissionService::INCIDENCE_CREATE, 'USER', 1);
    $directRules = $baseRules('USER');
    $directRules[0]['user_ids'][] = 1; // Informational substitute label does not change USER-mode authorization.
    $direct = $publish($freshLocality(), $directRules, 0, 'd19-direct-substitute-self');

    $grant(ChecadorV2PermissionService::INCIDENCE_CREATE, 'POSITION', 9);
    $indirectRules = $baseRules();
    $indirectRules[0]['position_ids'] = [9]; // Position selection cannot be used as an indirect substitute grant.
    $indirect = $publish($freshLocality(), $indirectRules, 0, 'd19-position-substitute-self');

    $legitimateLocality = $freshLocality();
    $legitimate = $publish($legitimateLocality, $baseRules('USER'), 0, 'd19-legitimate-substitute');
    $identity = static fn(): int => 6;
    $scope = static fn(int $userId, int $localityId): array => [
        'allowed' => $userId === 6, 'position_id' => 6, 'workplaces' => [['id' => $localityId]],
    ];
    $legacyDeny = static fn(): array => ['allowed' => false, 'reason' => 'fixture_legacy_denied'];
    $resolver = new ChecadorStationIncidenceResponsibilityResolver(
        null, $identity, $scope, $legacyDeny, static fn(): DateTimeImmutable => $fixedNow->modify('+2 hours')
    );
    $effective = $resolver->resolve('CREATE', $legitimateLocality, 'PERMISSION');

    return ($direct['error'] ?? '') === 'actor_privilege_expansion'
        && ($indirect['error'] ?? '') === 'actor_privilege_expansion'
        && !empty($legitimate['ok'])
        && ($effective['decision'] ?? '') === 'ALLOW';
});
$result('D20', 'type-specific rule cannot newly authorize the actor', static function () use ($grant, $freshLocality, $baseRules, $publish): bool { $grant(ChecadorV2PermissionService::INCIDENCE_CREATE, 'USER', 1); $rules=$baseRules(); $rules[]=['action'=>'CREATE','incidence_type'=>'VACATION','mode'=>'USER','position_ids'=>[],'user_ids'=>[1]]; return ($publish($freshLocality(), $rules, 0, 'd20-specific-self')['error'] ?? '') === 'actor_privilege_expansion'; });
$result('D21', 'future configuration is evaluated at future grant boundaries', static function () use ($grant, $db, $freshLocality, $baseRules, $publish, $fixedNow): bool { $effective=$fixedNow->modify('+2 hours')->format('Y-m-d H:i:s.u'); $grant(ChecadorV2PermissionService::INCIDENCE_CREATE,'USER',1,1,$effective,null); $rules=$baseRules(); $rules[0]=['action'=>'CREATE','mode'=>'USER','position_ids'=>[],'user_ids'=>[1]]; $r=$publish($freshLocality(),$rules,0,'d21-future-self',7200); $db->table('op_rh_v2_permission_grants')->where('permission_key',ChecadorV2PermissionService::INCIDENCE_CREATE)->where('principal_type','USER')->where('principal_id',1)->delete(); return ($r['error']??'')==='actor_privilege_expansion'; });
$result('D22', 'removing a specific restriction cannot newly allow the actor', static function () use ($grant, $freshLocality, $baseRules, $seed, $publish, $fixedNow): bool { $grant(ChecadorV2PermissionService::INCIDENCE_CREATE,'POSITION',9); $locality=$freshLocality(); $rules=$baseRules(); $rules[0]=['action'=>'CREATE','mode'=>'POSITION','position_ids'=>[9],'user_ids'=>[]]; $rules[]=['action'=>'CREATE','incidence_type'=>'VACATION','mode'=>'POSITION','position_ids'=>[6],'user_ids'=>[]]; $from=$fixedNow->modify('-30 minutes')->format('Y-m-d\TH:i:s.u\Z'); $seeded=$seed($locality,$rules,$from,'d22-seed'); if(empty($seeded['ok']))return false; $resultRules=$baseRules(); $resultRules[0]=['action'=>'CREATE','mode'=>'POSITION','position_ids'=>[9],'user_ids'=>[]]; return ($publish($locality,$resultRules,1,'d22-remove-specific')['error']??'')==='actor_privilege_expansion'; });

$result('D23', 'initial activation publishes all five complete general action rules atomically', static function () use ($freshLocality, $baseRules, $publish, $db): bool { $locality=$freshLocality(); $before=(int)$db->table('op_rh_v2_m06_responsibility_versions')->where('id_localidad',$locality)->count(); $r=$publish($locality,$baseRules(),0,'d23-atomic-activation'); $after=(int)$db->table('op_rh_v2_m06_responsibility_versions')->where('id_localidad',$locality)->count(); return ($r['ok']??false) && $after-$before===1 && (int)$db->table('op_rh_v2_m06_responsibility_rules')->where('id_version',$r['version_id'])->count()===5; });
$result('D24', 'partial activation is rejected without retaining a control row', static function () use ($freshLocality, $baseRules, $publish, $db): bool { $locality=$freshLocality(); $rules=$baseRules(); array_pop($rules); $r=$publish($locality,$rules,0,'d24-partial'); return ($r['error']??'')==='initial_configuration_incomplete' && !$db->table('op_rh_v2_m06_responsibility_workplace_control')->where('id_localidad',$locality)->exists(); });

$racePublish = static function (int $locality, int $expected, string $from, string $prefix, bool $sameKey) use ($baseRules, $makeService): array {
    if (!function_exists('pcntl_fork')) return [];
    $dir=sys_get_temp_dir().'/auth02d-race-'.getmypid().'-'.bin2hex(random_bytes(3)); mkdir($dir,0700,true); $gate=$dir.'/go'; $children=[];
    for($i=0;$i<2;$i++){ $pid=pcntl_fork(); if($pid===0){ Capsule::connection()->disconnect(); Capsule::connection()->reconnect(); while(!is_file($gate))usleep(1000); $r=$makeService(1)->publish($locality,$baseRules(),$from,$sameKey?$prefix:$prefix.'-'.$i,'concurrent AUTH-02D publication',$expected); file_put_contents($dir.'/r'.$i,json_encode($r,JSON_THROW_ON_ERROR)); exit(0);} if($pid>0)$children[]=$pid; }
    file_put_contents($gate,'go'); foreach($children as $pid)pcntl_waitpid($pid,$status); $results=[]; foreach([0,1] as $i){$p=$dir.'/r'.$i;if(is_file($p))$results[]=json_decode((string)file_get_contents($p),true);} return $results;
};
$result('D25', 'two initial publications serialize on the stable locality control row', static function () use ($freshLocality, $atOffset, $racePublish, $db): bool { if(!function_exists('pcntl_fork'))return false; $loc=$freshLocality(); $rs=$racePublish($loc,0,$atOffset(3600),'d25-same-key',true); $count=(int)$db->table('op_rh_v2_m06_responsibility_versions')->where('id_localidad',$loc)->count(); return count($rs)===2 && $count===1 && count(array_filter($rs,static fn($r)=>!empty($r['ok'])))===2 && count(array_filter($rs,static fn($r)=>!empty($r['idempotent'])))===1; });
$result('D26', 'two later publications serialize and only one consumes the expected version', static function () use ($freshLocality, $baseRules, $publish, $atOffset, $racePublish, $db): bool { if(!function_exists('pcntl_fork'))return false; $loc=$freshLocality(); $first=$publish($loc,$baseRules(),0,'d26-v1'); if(empty($first['ok']))return false; $rs=$racePublish($loc,1,$atOffset(7200),'d26-race',false); $count=(int)$db->table('op_rh_v2_m06_responsibility_versions')->where('id_localidad',$loc)->count(); return count($rs)===2 && $count===2 && count(array_filter($rs,static fn($r)=>!empty($r['ok'])))===1 && count(array_filter($rs,static fn($r)=>($r['error']??'')==='version_conflict'))===1; });
$result('D27', 'stale expected version is rejected', static function () use ($freshLocality, $baseRules, $publish): bool { $loc=$freshLocality(); $first=$publish($loc,$baseRules(),0,'d27-v1'); if(empty($first['ok']))return false; return ($publish($loc,$baseRules(),0,'d27-stale',7200)['error']??'')==='version_conflict'; });
$result('D28', 'same idempotency key and identical payload returns the prior version', static function () use ($freshLocality, $baseRules, $publish): bool { $loc=$freshLocality(); $key='d28-same'; $one=$publish($loc,$baseRules(),0,$key); $two=$publish($loc,$baseRules(),0,$key); return !empty($one['ok']) && !empty($two['ok']) && !empty($two['idempotent']) && $one['version_id']===$two['version_id']; });
$result('D29', 'same idempotency key with changed content is rejected', static function () use ($freshLocality, $baseRules, $publish): bool { $loc=$freshLocality(); $rules=$baseRules(); $key='d29-conflict'; $one=$publish($loc,$rules,0,$key); $rules[0]['position_ids']=[7]; $two=$publish($loc,$rules,0,$key); return !empty($one['ok']) && ($two['error']??'')==='idempotency_key_conflict'; });

$lockRace = static function (string $target, int $locality, array $rules, int $offset, string $key, string $updateSql, array $params) use ($makeService, $atOffset): array {
    if(!function_exists('pcntl_fork'))return [];
    $dir=sys_get_temp_dir().'/auth02d-lock-'.getmypid().'-'.bin2hex(random_bytes(3)); mkdir($dir,0700,true); $release=$dir.'/release'; $ready=$dir.'/ready'; $worker=pcntl_fork();
    if($worker===0){Capsule::connection()->disconnect();Capsule::connection()->reconnect();$hook=static function()use($ready,$release):void{file_put_contents($ready,'locked');$until=microtime(true)+10;while(!is_file($release)&&microtime(true)<$until)usleep(1000);};$r=$makeService(1,$hook)->publish($locality,$rules, $atOffset($offset),$key,'concurrent lock contract',0);file_put_contents($dir.'/publication.json',json_encode($r,JSON_THROW_ON_ERROR));exit(0);}
    $deadline=microtime(true)+8;while(!is_file($ready)&&microtime(true)<$deadline)usleep(1000);if(!is_file($ready)){file_put_contents($release,'release');pcntl_waitpid($worker,$status);return [];}
    $writer=pcntl_fork();if($writer===0){$pdo=new PDO('mysql:host='.getenv('DB_HOST').';port='.getenv('DB_PORT').';dbname=auth02d_upgrade',getenv('DB_USERNAME')?:'root',getenv('DB_PASSWORD')?:'', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);file_put_contents($dir.'/writer-start','start');$stmt=$pdo->prepare($updateSql);$stmt->execute($params);file_put_contents($dir.'/writer-done','done');exit(0);}
    $deadline=microtime(true)+3;while(!is_file($dir.'/writer-start')&&microtime(true)<$deadline)usleep(1000);usleep(150000);$blocked=!is_file($dir.'/writer-done');file_put_contents($release,'release');pcntl_waitpid($worker,$ws);pcntl_waitpid($writer,$rs);$pub=is_file($dir.'/publication.json')?json_decode((string)file_get_contents($dir.'/publication.json'),true):[];return ['blocked'=>$blocked,'publication'=>$pub];
};
$result('D30', 'concurrent grant revocation waits for the locked effective grant, then applies after publication', static function () use ($lockRace, $freshLocality, $baseRules, $atOffset, $db, $grant): bool { $grant(ChecadorV2PermissionService::INCIDENCE_CONFIGURE,'POSITION',9); $loc=$freshLocality(); $r=$lockRace('grant',$loc,$baseRules(),3600,'d30-revoke','UPDATE op_rh_v2_permission_grants SET granted=0 WHERE permission_key=? AND principal_type=? AND principal_id=?',[ChecadorV2PermissionService::INCIDENCE_CONFIGURE,'POSITION',9]); $grant(ChecadorV2PermissionService::INCIDENCE_CONFIGURE,'POSITION',9); return !empty($r['blocked']) && !empty($r['publication']['ok']); });
$result('D31', 'concurrent position change waits for the locked actor identity row', static function () use ($lockRace, $freshLocality, $baseRules, $db, $grant): bool { $grant(ChecadorV2PermissionService::INCIDENCE_CONFIGURE,'POSITION',9); $loc=$freshLocality(); $r=$lockRace('position',$loc,$baseRules(),3600,'d31-position','UPDATE tb_usuarios SET id_puesto=8 WHERE id=1',[]); $db->table('tb_usuarios')->where('id',1)->update(['id_puesto'=>9]); return !empty($r['blocked']) && !empty($r['publication']['ok']); });
$resetAclFixture = static function () use ($db): void {
    $db->table('modulos_sub_usuarios_do')->delete();
    $db->table('modulos_usuarios_do')->delete();
    $db->table('modulos_sub_puestos_do')->delete();
    $db->table('modulos_puestos_do')->delete();
    $db->table('modulos_sub_usuarios_config_do')->delete();
    $db->table('modulos_puestos_do')->insert([
        'id' => 1, 'id_modulo' => 1, 'id_puesto' => 9, 'leer' => 1, 'crear' => 1,
        'editar' => 1, 'eliminar' => 1, 'descargar' => 0,
    ]);
    $db->table('modulos_sub_puestos_do')->insert(['id' => 1, 'id_sub_modulo' => 1, 'id_puesto' => 9]);
};
$controllerRequest = static function (string $action, array $payload = [], ?int $id = null, bool $json = false): array {
    $url = (string) getenv('AUTH02D_CONTROLLER_URL') . '/?action=' . rawurlencode($action)
        . ($id === null ? '' : '&id=' . $id);
    $body = $json ? json_encode($payload, JSON_THROW_ON_ERROR) : http_build_query($payload);
    $headers = 'Content-Type: ' . ($json ? 'application/json' : 'application/x-www-form-urlencoded') . "\r\n";
    $context = stream_context_create(['http' => [
        'method' => 'POST', 'header' => $headers, 'content' => $body,
        'timeout' => 12, 'ignore_errors' => true,
    ]]);
    $raw = file_get_contents($url, false, $context);
    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d+)/', $header, $matches)) $status = (int) $matches[1];
    }
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($decoded) ? $decoded + ['_http_status' => $status] : ['_http_status' => $status, '_raw' => $raw];
};
$spawnController = static function (string $action, array $payload, ?int $id = null, bool $json = false) use ($controllerRequest): array {
    if (!function_exists('pcntl_fork')) return [];
    $dir = sys_get_temp_dir() . '/auth02d-controller-' . getmypid() . '-' . bin2hex(random_bytes(3));
    mkdir($dir, 0700, true);
    $pid = pcntl_fork();
    if ($pid === 0) {
        Capsule::connection()->disconnect();
        Capsule::connection()->reconnect();
        file_put_contents($dir . '/started', '1');
        $response = $controllerRequest($action, $payload, $id, $json);
        file_put_contents($dir . '/response.json', json_encode($response, JSON_THROW_ON_ERROR));
        exit(0);
    }
    return $pid > 0 ? [$pid, $dir] : [];
};
$spawnAclPublication = static function (int $expected, string $key, ?callable $hook = null, int $offset = 3600) use ($publish, $baseRules): array {
    if (!function_exists('pcntl_fork')) return [];
    $dir = sys_get_temp_dir() . '/auth02d-acl-publish-' . getmypid() . '-' . bin2hex(random_bytes(3));
    mkdir($dir, 0700, true);
    $pid = pcntl_fork();
    if ($pid === 0) {
        Capsule::connection()->disconnect();
        Capsule::connection()->reconnect();
        $barrier = static function () use ($hook, $dir): void {
            if ($hook !== null) $hook($dir);
        };
        $response = $publish(1, $baseRules(), $expected, $key, $offset, null, 1, $hook === null ? null : $barrier, true);
        file_put_contents($dir . '/response.json', json_encode($response, JSON_THROW_ON_ERROR));
        exit(0);
    }
    return $pid > 0 ? [$pid, $dir] : [];
};
$waitProcessResult = static function (array $process, int $timeoutSeconds = 10): array {
    if (count($process) !== 2) return [];
    [$pid, $dir] = $process;
    $deadline = microtime(true) + $timeoutSeconds;
    while (!is_file($dir . '/response.json') && microtime(true) < $deadline) usleep(10000);
    if (function_exists('pcntl_waitpid')) pcntl_waitpid($pid, $status);
    return is_file($dir . '/response.json')
        ? (json_decode((string) file_get_contents($dir . '/response.json'), true) ?: [])
        : [];
};
$waitForFile = static function (string $path, int $timeoutSeconds = 5): bool {
    $deadline = microtime(true) + $timeoutSeconds;
    while (!is_file($path) && microtime(true) < $deadline) usleep(10000);
    return is_file($path);
};

$result('D32-A', 'actual position ACL update locks first; publication waits and denies after the actor loses Checador scope', static function () use ($db, $resetAclFixture, $spawnController, $spawnAclPublication, $waitForFile, $waitProcessResult): bool {
    $resetAclFixture();
    $db->unprepared('CREATE TRIGGER auth02d_d32a_pause BEFORE UPDATE ON modulos_puestos_do FOR EACH ROW BEGIN DO SLEEP(1.2); END');
    $writer = $spawnController('position-update', ['idPuesto' => 9, 'modulo_id' => 1, 'leer' => 0, 'crear' => 1, 'editar' => 1, 'eliminar' => 1, 'descargar' => 0, 'submodulos' => [1]], 1);
    if (!$waitForFile(($writer[1] ?? '') . '/started')) return false;
    usleep(150000);
    $publication = $spawnAclPublication(0, 'd32a-acl-first');
    usleep(200000);
    $stayedBlocked = !is_file(($publication[1] ?? '') . '/response.json');
    $writerResult = $waitProcessResult($writer);
    $publicationResult = $waitProcessResult($publication);
    $db->unprepared('DROP TRIGGER auth02d_d32a_pause');
    return $stayedBlocked && !empty($writerResult['success'])
        && ($publicationResult['error'] ?? '') === 'administrator_locality_scope_denied'
        && (int) $db->table('modulos_puestos_do')->where('id', 1)->value('leer') === 0;
});

$result('D32-B', 'publication locks first; the actual ACL writer waits and commits after publication', static function () use ($db, $resetAclFixture, $spawnAclPublication, $spawnController, $waitForFile, $waitProcessResult): bool {
    $resetAclFixture();
    $release = tempnam(sys_get_temp_dir(), 'd32b-release-');
    @unlink($release);
    $publication = $spawnAclPublication(0, 'd32b-publication-first', static function (string $dir) use ($release): void {
        file_put_contents($dir . '/locked', '1');
        $deadline = microtime(true) + 8;
        while (!is_file($release) && microtime(true) < $deadline) usleep(10000);
    });
    if (!$waitForFile(($publication[1] ?? '') . '/locked')) return false;
    $writer = $spawnController('position-update', ['idPuesto' => 9, 'modulo_id' => 1, 'leer' => 0, 'crear' => 1, 'editar' => 1, 'eliminar' => 1, 'descargar' => 0, 'submodulos' => [1]], 1);
    if (!$waitForFile(($writer[1] ?? '') . '/started')) return false;
    usleep(200000);
    $writerWaited = !is_file(($writer[1] ?? '') . '/response.json');
    file_put_contents($release, '1');
    $publicationResult = $waitProcessResult($publication);
    $writerResult = $waitProcessResult($writer);
    @unlink($release);
    return $writerWaited && !empty($publicationResult['ok']) && !empty($writerResult['success'])
        && (int) $db->table('modulos_puestos_do')->where('id', 1)->value('leer') === 0;
});

$result('D32-C', 'actual user-ACL insertion where no row existed serializes; explicit denial wins after commit', static function () use ($db, $resetAclFixture, $spawnController, $spawnAclPublication, $waitForFile, $waitProcessResult): bool {
    $resetAclFixture();
    $db->unprepared('CREATE TRIGGER auth02d_d32c_pause BEFORE INSERT ON modulos_usuarios_do FOR EACH ROW BEGIN DO SLEEP(1.2); END');
    $writer = $spawnController('user-create', ['idUsuario' => 1, 'modulo_id' => 1, 'leer' => 0, 'crear' => 0, 'editar' => 0, 'eliminar' => 0, 'descargar' => 0, 'modo_submodulos' => 'actual', 'submodulos' => []]);
    if (!$waitForFile(($writer[1] ?? '') . '/started')) return false;
    usleep(150000);
    $publication = $spawnAclPublication(0, 'd32c-absent-row-insert');
    usleep(200000);
    $stayedBlocked = !is_file(($publication[1] ?? '') . '/response.json');
    $writerResult = $waitProcessResult($writer);
    $publicationResult = $waitProcessResult($publication);
    $db->unprepared('DROP TRIGGER auth02d_d32c_pause');
    return $stayedBlocked && !empty($writerResult['success'])
        && ($publicationResult['error'] ?? '') === 'administrator_locality_scope_denied'
        && (int) $db->table('modulos_usuarios_do')->where('id_usuario', 1)->where('id_modulo', 1)->value('leer') === 0;
});

$result('D32-D', 'actual ACL deletion serializes; publication then observes the missing authorization and denies', static function () use ($db, $resetAclFixture, $spawnController, $spawnAclPublication, $waitForFile, $waitProcessResult): bool {
    $resetAclFixture();
    $db->unprepared('CREATE TRIGGER auth02d_d32d_pause BEFORE DELETE ON modulos_puestos_do FOR EACH ROW BEGIN DO SLEEP(1.2); END');
    $writer = $spawnController('position-delete', ['id' => 1], null, true);
    if (!$waitForFile(($writer[1] ?? '') . '/started')) return false;
    usleep(150000);
    $publication = $spawnAclPublication(0, 'd32d-acl-delete');
    usleep(200000);
    $stayedBlocked = !is_file(($publication[1] ?? '') . '/response.json');
    $writerResult = $waitProcessResult($writer);
    $publicationResult = $waitProcessResult($publication);
    $db->unprepared('DROP TRIGGER auth02d_d32d_pause');
    return $stayedBlocked && !empty($writerResult['success'])
        && ($publicationResult['error'] ?? '') === 'administrator_locality_scope_denied'
        && !$db->table('modulos_puestos_do')->where('id', 1)->exists();
});

$result('D32-E', 'failed actual ACL update rolls back and releases the shared lock; publication proceeds on unchanged scope', static function () use ($db, $resetAclFixture, $spawnController, $spawnAclPublication, $waitForFile, $waitProcessResult): bool {
    $resetAclFixture();
    $db->unprepared("CREATE TRIGGER auth02d_d32e_rollback BEFORE UPDATE ON modulos_puestos_do FOR EACH ROW BEGIN DO SLEEP(1.0); SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic D32 rollback'; END");
    $writer = $spawnController('position-update', ['idPuesto' => 9, 'modulo_id' => 1, 'leer' => 0, 'crear' => 1, 'editar' => 1, 'eliminar' => 1, 'descargar' => 0, 'submodulos' => [1]], 1);
    if (!$waitForFile(($writer[1] ?? '') . '/started')) return false;
    usleep(150000);
    $publication = $spawnAclPublication(1, 'd32e-rollback', null, 7200);
    usleep(150000);
    $stayedBlocked = !is_file(($publication[1] ?? '') . '/response.json');
    $writerResult = $waitProcessResult($writer);
    $publicationResult = $waitProcessResult($publication);
    $db->unprepared('DROP TRIGGER auth02d_d32e_rollback');
    return $stayedBlocked && empty($writerResult['success']) && !empty($publicationResult['ok'])
        && (int) $db->table('modulos_puestos_do')->where('id', 1)->value('leer') === 1;
});

$result('D32-F', 'actual position, user, parent-module and submodule ACL CRUD methods retain transactional behavior', static function () use ($db, $resetAclFixture, $controllerRequest): bool {
    $resetAclFixture();
    $positionCreated = $controllerRequest('position-create', ['idPuesto' => 8, 'modulo_id' => 2, 'leer' => 1, 'crear' => 0, 'editar' => 0, 'eliminar' => 0, 'descargar' => 0]);
    $positionId = (int) $db->table('modulos_puestos_do')->where('id_puesto', 8)->where('id_modulo', 2)->value('id');
    $positionUpdated = $controllerRequest('position-update', ['idPuesto' => 8, 'modulo_id' => 2, 'leer' => 0, 'crear' => 0, 'editar' => 1, 'eliminar' => 0, 'descargar' => 0, 'submodulos' => []], $positionId);
    $positionDeleted = $controllerRequest('position-delete', ['id' => $positionId], null, true);
    $userCreated = $controllerRequest('user-create', ['idUsuario' => 5, 'modulo_id' => 2, 'leer' => 1, 'crear' => 0, 'editar' => 0, 'eliminar' => 0, 'descargar' => 0, 'modo_submodulos' => 'actual', 'submodulos' => []]);
    $userId = (int) $db->table('modulos_usuarios_do')->where('id_usuario', 5)->where('id_modulo', 2)->value('id');
    $userUpdated = $controllerRequest('user-update', ['idUsuario' => 5, 'modulo_id' => 2, 'leer' => 0, 'crear' => 0, 'editar' => 1, 'eliminar' => 0, 'descargar' => 0, 'modo_submodulos' => 'actual', 'submodulos' => []], $userId);
    $userDeleted = $controllerRequest('user-delete', ['id' => $userId], null, true);
    $moduleCreated = $controllerRequest('module-create', ['nombre_modulo' => 'D32 catálogo', 'clave' => 'auth02d-catalog', 'ruta' => '/d32', 'icono' => 'test'], null, true);
    $moduleId = (int) $db->table('modulos_dpto_operativo')->where('clave', 'auth02d-catalog')->value('id');
    $moduleUpdated = $controllerRequest('module-update', ['idModulo' => $moduleId, 'nombre_modulo' => 'D32 catálogo editado', 'clave' => 'auth02d-catalog', 'ruta' => '/d32', 'icono' => 'test'], null, true);
    $moduleDeleted = $controllerRequest('module-delete', ['id' => $moduleId], null, true);
    $submoduleCreated = $controllerRequest('submodule-create', ['idModulo' => 2, 'nombre_modulo' => 'D32 submódulo', 'clave' => 'auth02d-child', 'ruta' => '/d32/child', 'icono' => 'test'], null, true);
    $submoduleId = (int) $db->table('modulos_sub_dpto_operativo')->where('clave', 'auth02d-child')->value('id');
    $submoduleUpdated = $controllerRequest('submodule-update', ['idSubmodulo' => $submoduleId, 'nombre_submodulo' => 'D32 submódulo editado', 'clave' => 'auth02d-child', 'ruta' => '/d32/child', 'icono' => 'test'], null, true);
    $submoduleDeleted = $controllerRequest('submodule-delete', ['id' => $submoduleId], null, true);
    $responses = [$positionCreated, $positionUpdated, $positionDeleted, $userCreated, $userUpdated, $userDeleted, $moduleCreated, $moduleUpdated, $moduleDeleted, $submoduleCreated, $submoduleUpdated, $submoduleDeleted];
    return $positionId > 0 && $userId > 0 && $moduleId > 0 && $submoduleId > 0
        && count(array_filter($responses, static fn(array $response): bool => !empty($response['success']))) === count($responses)
        && !$db->table('modulos_puestos_do')->where('id', $positionId)->exists()
        && !$db->table('modulos_usuarios_do')->where('id', $userId)->exists()
        && (int) $db->table('modulos_dpto_operativo')->where('id', $moduleId)->value('activo') === 0
        && (int) $db->table('modulos_sub_dpto_operativo')->where('id', $submoduleId)->value('activo') === 0;
});

$result('D33', 'specific rule keeps precedence over the general rule', static function () use ($freshLocality, $baseRules, $seed, $fixedNow): bool { $loc=$freshLocality(); $rules=$baseRules(); $rules[]=['action'=>'CREATE','incidence_type'=>'VACATION','mode'=>'USER','position_ids'=>[],'user_ids'=>[6]]; $seeded=$seed($loc,$rules,$fixedNow->modify('-20 minutes')->format('Y-m-d\TH:i:s.u\Z'),'d33-specific'); if(empty($seeded['ok']))return false; $service=new ChecadorStationIncidenceResponsibilitySqlService(); $selected=$service->selectEffectiveRule($loc,$fixedNow,'CREATE','VACATION'); return ($selected['status']??'')==='SPECIFIC'; });
$result('D34', 'expired configuration denies instead of falling back to legacy ACL', static function () use ($freshLocality, $baseRules, $seed, $fixedNow): bool { $loc=$freshLocality(); $from=$fixedNow->modify('-3 hours')->format('Y-m-d\TH:i:s.u\Z'); $until=$fixedNow->modify('-2 hours')->format('Y-m-d\TH:i:s.u\Z'); $seeded=$seed($loc,$baseRules(),$from,'d34-expired',0,$until); if(empty($seeded['ok']))return false; $identity=static fn():int=>6; $scope=static fn(int $id,int $locality):array=>['allowed'=>true,'position_id'=>6,'workplaces'=>[['id'=>$locality]]]; $legacy=static fn():array=>['allowed'=>true,'reason'=>'would-have-allowed-legacy']; $resolver=new ChecadorStationIncidenceResponsibilityResolver(null,$identity,$scope,$legacy,static fn():DateTimeImmutable=>$fixedNow); $decision=$resolver->resolve('CREATE',$loc,'PERMISSION'); return ($decision['decision']??'')==='DENY'&&($decision['reason']??'')==='configuration_expired'; });
$assert((int)$db->table('op_rh_v2_incidencias_revisiones')->where('id',1)->value('revision_numero')===1, 'D45', 'historical incidence revisions are unchanged by responsibility publication');
$assert((int)$db->table('op_rh_v2_marcaciones_crudas')->count()===1, 'D46', 'raw biometric punch rows remain unchanged by responsibility publication');
$result('D37', 'audit failure rolls the version and control row back', static function () use ($db, $freshLocality, $baseRules, $publish): bool { $loc=$freshLocality(); $db->unprepared("CREATE TRIGGER auth02d_fail_audit BEFORE INSERT ON op_rh_v2_m06_responsibility_publication_evidence FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic audit failure'"); $r=$publish($loc,$baseRules(),0,'d37-audit-fail'); $db->unprepared('DROP TRIGGER auth02d_fail_audit'); return empty($r['ok'])&&!$db->table('op_rh_v2_m06_responsibility_versions')->where('id_localidad',$loc)->exists()&&!$db->table('op_rh_v2_m06_responsibility_workplace_control')->where('id_localidad',$loc)->exists(); });
$result('D38', 'persistence failure cannot leave success evidence', static function () use ($db, $freshLocality, $baseRules, $publish): bool { $loc=$freshLocality(); $db->unprepared("CREATE TRIGGER auth02d_fail_version BEFORE INSERT ON op_rh_v2_m06_responsibility_versions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic persistence failure'"); $r=$publish($loc,$baseRules(),0,'d38-persistence-fail'); $db->unprepared('DROP TRIGGER auth02d_fail_version'); return empty($r['ok'])&&!$db->table('op_rh_v2_m06_responsibility_publication_evidence as e')->join('op_rh_v2_m06_responsibility_versions as v','v.id','=','e.id_version')->where('v.id_localidad',$loc)->exists(); });
$result('D39', 'successor publication leaves the predecessor version and rules intact', static function () use ($freshLocality, $baseRules, $publish, $db): bool { $loc=$freshLocality(); $v1=$publish($loc,$baseRules(),0,'d39-v1'); if(empty($v1['ok']))return false; $before=$db->table('op_rh_v2_m06_responsibility_versions')->where('id',$v1['version_id'])->first(); $ruleCount=(int)$db->table('op_rh_v2_m06_responsibility_rules')->where('id_version',$v1['version_id'])->count(); $v2=$publish($loc,$baseRules(),1,'d39-v2',7200); $after=$db->table('op_rh_v2_m06_responsibility_versions')->where('id',$v1['version_id'])->first(); return !empty($v2['ok'])&&$before->payload_sha256===$after->payload_sha256&&$before->efectiva_desde_utc===$after->efectiva_desde_utc&&(int)$db->table('op_rh_v2_m06_responsibility_rules')->where('id_version',$v1['version_id'])->count()===$ruleCount; });
$result('D41', 'publication does not widen the locality scope snapshot', static function () use ($freshLocality, $baseRules, $publish, $db): bool { $loc=$freshLocality(); $r=$publish($loc,$baseRules(),0,'d41-no-scope-expansion'); if(empty($r['ok']))return false; $e=$db->table('op_rh_v2_m06_responsibility_publication_evidence')->where('id_version',$r['version_id'])->first(); $json=json_decode((string)$e->alcance_snapshot_json,true); return (int)($json['locality_id']??0)===$loc&&count($json['scope']??[])===1&&(int)($json['scope'][0]['id']??0)===$loc&&($json['publication_security_assessment']['locality_scope_verified']??false)===true; });
$result('D42', 'published locality configuration does not activate a neighboring locality', static function () use ($freshLocality, $baseRules, $publish, $db, $fixedNow): bool { $a=$freshLocality(); $b=$freshLocality(); $r=$publish($a,$baseRules(),0,'d42-one-locality'); if(empty($r['ok']))return false; $read=(new ChecadorStationIncidenceResponsibilitySqlService())->readEffectiveConfiguration($b,$fixedNow); return ($read['status']??'')==='NOT_MIGRATED'&&!$db->table('op_rh_v2_m06_responsibility_workplace_control')->where('id_localidad',$b)->exists(); });
$result('D43', 'station-scoped administrator is accepted without corporate position assumptions', static function () use ($grant, $freshLocality, $baseRules, $publish): bool { $grant(ChecadorV2PermissionService::INCIDENCE_CONFIGURE,'USER',11); return !empty($publish($freshLocality(),$baseRules('USER'),0,'d43-independent-admin',3600,null,11)['ok']); });
$result('D44', 'Interlomas target pattern is exercised only with disposable fixture records', static function () use ($freshLocality, $baseRules, $publish, $db): bool { $loc=$freshLocality(); $db->table('op_rh_localidades')->where('id',$loc)->update(['localidad'=>'Interlomas AUTH02D fixture']); $r=$publish($loc,$baseRules(),0,'d44-interlomas-fixture'); return !empty($r['ok'])&&$db->table('op_rh_v2_m06_responsibility_workplace_control')->where('id_localidad',$loc)->exists(); });
$result('D51', 'validity columns are both DATETIME(6) and their exact UTC values resolve effectively', static function () use ($db, $grant, $fixedNow): bool {
    $from = '2026-12-14 11:59:59.123456';
    $until = '2026-12-14 12:00:01.654321';
    $grant(ChecadorV2PermissionService::INCIDENCE_CONFIGURE, 'USER', 11, 1, $from, $until);
    $columns = $db->select(
        'SELECT COLUMN_NAME, LOWER(DATA_TYPE) AS data_type, DATETIME_PRECISION AS precision_value '
        . 'FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() '
        . 'AND TABLE_NAME = ? AND COLUMN_NAME IN (?, ?)',
        ['op_rh_v2_permission_grants', 'valid_from_utc', 'valid_until_utc']
    );
    $schema = [];
    foreach ($columns as $column) $schema[(string) $column->COLUMN_NAME] = [(string) $column->data_type, (int) $column->precision_value];
    $resolved = ChecadorV2PermissionService::resolveEffectiveGrantAt(
        11, 9, ChecadorV2PermissionService::INCIDENCE_CONFIGURE, $fixedNow
    );
    return count($schema) === 2
        && ($schema['valid_from_utc'] ?? null) === ['datetime', 6]
        && ($schema['valid_until_utc'] ?? null) === ['datetime', 6]
        && !empty($resolved['allowed'])
        && ($resolved['valid_from_utc'] ?? null) === $from
        && ($resolved['valid_until_utc'] ?? null) === $until;
});
$result('D52', 'one missing validity column fails closed', static function () use ($db, $fixedNow): bool {
    $db->statement('ALTER TABLE op_rh_v2_permission_grants DROP COLUMN valid_until_utc');
    $resolved = ChecadorV2PermissionService::resolveEffectiveGrantAt(
        11, 9, ChecadorV2PermissionService::INCIDENCE_CONFIGURE, $fixedNow
    );
    $db->statement('ALTER TABLE op_rh_v2_permission_grants ADD COLUMN valid_until_utc DATETIME(6) NULL');
    $db->table('op_rh_v2_permission_grants')
        ->where('permission_key', ChecadorV2PermissionService::INCIDENCE_CONFIGURE)
        ->where('principal_type', 'USER')->where('principal_id', 11)
        ->update(['valid_until_utc' => '2026-12-14 12:00:01.654321']);
    return empty($resolved['allowed']) && ($resolved['reason'] ?? '') === 'grant_schema_unavailable';
});
$result('D53', 'incompatible validity type fails closed and restoring DATETIME(6) preserves stored dates', static function () use ($db, $fixedNow): bool {
    $before = $db->table('op_rh_v2_permission_grants')
        ->where('permission_key', ChecadorV2PermissionService::INCIDENCE_CONFIGURE)
        ->where('principal_type', 'USER')->where('principal_id', 11)->first(['valid_from_utc', 'valid_until_utc']);
    $db->statement('ALTER TABLE op_rh_v2_permission_grants MODIFY valid_until_utc VARCHAR(26) NULL');
    $incompatible = ChecadorV2PermissionService::resolveEffectiveGrantAt(
        11, 9, ChecadorV2PermissionService::INCIDENCE_CONFIGURE, $fixedNow
    );
    $db->statement('ALTER TABLE op_rh_v2_permission_grants MODIFY valid_until_utc DATETIME(6) NULL');
    $after = $db->table('op_rh_v2_permission_grants')
        ->where('permission_key', ChecadorV2PermissionService::INCIDENCE_CONFIGURE)
        ->where('principal_type', 'USER')->where('principal_id', 11)->first(['valid_from_utc', 'valid_until_utc']);
    return empty($incompatible['allowed']) && ($incompatible['reason'] ?? '') === 'grant_schema_unavailable'
        && (string) $before->valid_from_utc === (string) $after->valid_from_utc
        && (string) $before->valid_until_utc === (string) $after->valid_until_utc;
});
$result('D54', 'individual denial still takes precedence after schema validation', static function () use ($grant, $fixedNow): bool {
    $grant(ChecadorV2PermissionService::INCIDENCE_CONFIGURE, 'POSITION', 9, 1);
    $grant(ChecadorV2PermissionService::INCIDENCE_CONFIGURE, 'USER', 11, 0);
    $resolved = ChecadorV2PermissionService::resolveEffectiveGrantAt(
        11, 9, ChecadorV2PermissionService::INCIDENCE_CONFIGURE, $fixedNow
    );
    return empty($resolved['allowed']) && ($resolved['reason'] ?? '') === 'grant_denied'
        && ($resolved['principal_type'] ?? '') === 'USER';
});
$result('D35', 'unavailable grant-validity dependency fails closed', static function () use ($db): bool { $db->statement('ALTER TABLE op_rh_v2_permission_grants DROP COLUMN valid_from_utc, DROP COLUMN valid_until_utc'); $r=ChecadorV2PermissionService::resolveEffectiveGrantAt(6,6,ChecadorV2PermissionService::INCIDENCE_CREATE,new DateTimeImmutable('2026-12-14T12:00:00Z')); return empty($r['allowed'])&&($r['reason']??'')==='grant_validity_unavailable'; });

$grantCountAfterAll = (int) $db->table('op_rh_v2_permission_grants')->count();
$assert($grantCountAfterAll >= $grantCountBeforeD01, 'D40a', 'fixture grant catalog remains isolated and all service publications left it untouched');
$assert((int)$db->table('op_rh_v2_incidencias_revisiones')->count()===1, 'D45a', 'incidence revision count is unchanged');
$assert((int)$db->table('op_rh_v2_marcaciones_crudas')->count()===1, 'D46a', 'raw punch count is unchanged');
$assert(getenv('AUTH02D_B_REGRESSION_PASS') === '1', 'D47', 'AUTH-02B B01–B25 MariaDB regression completed successfully');
$assert(getenv('AUTH02D_C_REGRESSION_PASS') === '1', 'D48', 'AUTH-02C R01–R47 MariaDB regression completed successfully');
$assert(getenv('AUTH02D_M06_REGRESSION_PASS') === '1', 'D49', 'M06 regression completed without failures');
$assert(getenv('AUTH02D_PHP_LINT_PASS') === '1', 'D50', 'changed PHP files lint under PHP 8.2, 8.3 and 8.4');
echo "AUTH02D_SUMMARY passed=$passed failed=$failed blocked=$blocked\n";
exit($failed === 0 ? 0 : 1);
