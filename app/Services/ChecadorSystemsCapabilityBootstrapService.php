<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use RuntimeException;
use Throwable;

/**
 * One-time, CLI-only bootstrap for the initial Systems ACL entry.
 * It does not grant any Checador operational capability and is not routed over HTTP.
 */
final class ChecadorSystemsCapabilityBootstrapService
{
    public const MODULE_KEY = 'configuracion-checador-capacidades';
    public const MODULE_NAME = 'Permisos y capacidades';
    public const MODULE_ROUTE = '/configuracion/checador/permisos-capacidades';
    public const TARGET_POSITION_ID = 25;
    public const TARGET_POSITION_NAME = 'Departamento Sistemas';
    public const LOCK_NAME = 'portal3:config04c:systems-position25';
    public const OPERATION_KEY = 'CONFIG-04C:systems-capability-admin:position-25';
    public const AUTHORIZATION_REFERENCE = 'CONFIG-04C';
    public const REASON = 'Habilitación institucional inicial de Sistemas para administrar capacidades del Checador; no concede permisos operativos.';
    private const AUDIT_TABLE = 'portal3_acl_bootstrap_audit';

    /**
     * Execute the fixed one-time local bootstrap. The operator is the real local
     * OS principal executing PHP; the MariaDB principal is retained separately.
     *
     * @return array{ok:bool,already_applied:bool,module_id:int,position_id:int,active_members_verified:int,actor_identifier:string,audit_id:int}
     */
    public function bootstrap(): array
    {
        if (PHP_SAPI !== 'cli') {
            throw new RuntimeException('systems_acl_bootstrap_cli_only');
        }

        $connection = Capsule::connection('default');
        if ($connection->getDriverName() !== 'mysql') {
            throw new RuntimeException('systems_acl_bootstrap_mysql_required');
        }

        $identity = $connection->selectOne(
            'SELECT DATABASE() AS database_name, @@hostname AS server_name, VERSION() AS server_version, CURRENT_USER() AS actor_identifier'
        );
        $osActor = $this->localOsActor();
        if ($identity === null
            || (string) $identity->database_name !== 'bd_admongas'
            || (string) $identity->server_name !== 'fedora'
            || !str_starts_with((string) $identity->server_version, '11.8.8-MariaDB')) {
            throw new RuntimeException('systems_acl_bootstrap_local_target_mismatch');
        }

        $this->assertAuditSchema($connection);
        $lock = $connection->selectOne('SELECT GET_LOCK(?, 12) AS acquired', [self::LOCK_NAME]);
        if ((int) ($lock->acquired ?? 0) !== 1) {
            throw new RuntimeException('systems_acl_bootstrap_lock_unavailable');
        }

        try {
            return $connection->transaction(function () use ($connection, $identity, $osActor): array {
                $position = $connection->table('tb_puestos')
                    ->where('id', self::TARGET_POSITION_ID)
                    ->where('tipo_puesto', self::TARGET_POSITION_NAME)
                    ->where('estatus', 0)
                    ->lockForUpdate()
                    ->first(['id', 'tipo_puesto', 'estatus']);
                if ($position === null) {
                    throw new RuntimeException('systems_acl_bootstrap_target_position_unavailable');
                }

                $existingAudit = $connection->table(self::AUDIT_TABLE)
                    ->where('operation_key', self::OPERATION_KEY)
                    ->lockForUpdate()
                    ->first();

                if ($existingAudit !== null) {
                    return $this->verifyAlreadyApplied($connection, $existingAudit, (string) $identity->actor_identifier);
                }

                $moduleRows = $connection->table('modulos')
                    ->where('clave', self::MODULE_KEY)
                    ->lockForUpdate()
                    ->get(['id', 'nombre', 'clave', 'ruta', 'icono', 'activo']);
                if ($moduleRows->isNotEmpty()) {
                    throw new RuntimeException('systems_acl_bootstrap_untracked_module_conflict');
                }

                $before = [
                    'module' => ['exists' => false],
                    'position_acl' => ['exists' => false, 'position_id' => self::TARGET_POSITION_ID],
                ];
                $moduleId = (int) $connection->table('modulos')->insertGetId([
                    'nombre' => self::MODULE_NAME,
                    'clave' => self::MODULE_KEY,
                    'ruta' => self::MODULE_ROUTE,
                    'icono' => 'ti ti-shield-lock',
                    'activo' => 1,
                ]);

                $directRows = (int) $connection->table('usuarios_modulos')->where('modulo_id', $moduleId)->count();
                if ($directRows !== 0) {
                    throw new RuntimeException('systems_acl_bootstrap_unexpected_user_override');
                }

                $grantId = (int) $connection->table('roles_modulos')->insertGetId([
                    'puesto_id' => self::TARGET_POSITION_ID,
                    'modulo_id' => $moduleId,
                    'leer' => 1,
                    'crear' => 0,
                    'editar' => 1,
                    'eliminar' => 0,
                    'descargar' => 0,
                ]);

                $module = $connection->table('modulos')->where('id', $moduleId)->first([
                    'id', 'nombre', 'clave', 'ruta', 'icono', 'activo',
                ]);
                $grant = $connection->table('roles_modulos')->where('id', $grantId)->first([
                    'id', 'puesto_id', 'modulo_id', 'leer', 'crear', 'editar', 'eliminar', 'descargar',
                ]);
                if ($module === null || $grant === null || !$this->moduleMatches($module) || !$this->grantMatches($grant)) {
                    throw new RuntimeException('systems_acl_bootstrap_readback_mismatch');
                }

                $effectiveMembers = $this->verifyActiveMembersInherit($connection, $moduleId);
                $after = [
                    'module' => (array) $module,
                    'position_acl' => (array) $grant,
                    'user_overrides' => 0,
                    'active_members_verified' => $effectiveMembers,
                ];
                $beforeJson = self::canonicalJson($before);
                $afterJson = self::canonicalJson($after);
                $createdAt = (string) $connection->selectOne('SELECT UTC_TIMESTAMP(6) AS created_at_utc')->created_at_utc;

                $auditId = (int) $connection->table(self::AUDIT_TABLE)->insertGetId([
                    'operation_key' => self::OPERATION_KEY,
                    'event_type' => 'SYSTEMS_MODULE_ACL_BOOTSTRAP',
                    'module_key' => self::MODULE_KEY,
                    'module_id' => $moduleId,
                    'target_position_id' => self::TARGET_POSITION_ID,
                    'actor_type' => 'LOCAL_OS_USER',
                    'actor_identifier' => $osActor['name'],
                    'actor_os_uid' => $osActor['uid'],
                    'database_principal' => (string) $identity->actor_identifier,
                    'authorization_reference' => self::AUTHORIZATION_REFERENCE,
                    'reason' => self::REASON,
                    'before_json' => $beforeJson,
                    'after_json' => $afterJson,
                    'created_at_utc' => $createdAt,
                ]);
                $audit = $connection->table(self::AUDIT_TABLE)->where('id', $auditId)->first([
                    'operation_key', 'event_type', 'module_key', 'module_id', 'target_position_id',
                    'actor_type', 'actor_identifier', 'actor_os_uid', 'database_principal', 'authorization_reference', 'reason',
                    'before_json', 'after_json', 'created_at_utc',
                ]);
                if ($audit === null
                    || (string) $audit->operation_key !== self::OPERATION_KEY
                    || (string) $audit->event_type !== 'SYSTEMS_MODULE_ACL_BOOTSTRAP'
                    || (string) $audit->actor_type !== 'LOCAL_OS_USER'
                    || (string) $audit->actor_identifier !== $osActor['name']
                    || (int) $audit->actor_os_uid !== $osActor['uid']
                    || (string) $audit->database_principal !== (string) $identity->actor_identifier
                    || (string) $audit->authorization_reference !== self::AUTHORIZATION_REFERENCE
                    || (string) $audit->reason !== self::REASON
                    || (int) $audit->module_id !== $moduleId
                    || (int) $audit->target_position_id !== self::TARGET_POSITION_ID
                    || json_decode((string) $audit->before_json, true) !== $before
                    || json_decode((string) $audit->after_json, true) !== $after
                    || (string) $audit->created_at_utc !== $createdAt) {
                    throw new RuntimeException('systems_acl_bootstrap_audit_readback_mismatch');
                }

                return [
                    'ok' => true,
                    'already_applied' => false,
                    'module_id' => $moduleId,
                    'position_id' => self::TARGET_POSITION_ID,
                    'active_members_verified' => $effectiveMembers,
                    'actor_identifier' => $osActor['name'],
                    'database_principal' => (string) $identity->actor_identifier,
                    'audit_id' => $auditId,
                ];
            }, 1);
        } catch (Throwable $exception) {
            throw $exception;
        } finally {
            $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [self::LOCK_NAME]);
        }
    }

    private function assertAuditSchema(Connection $connection): void
    {
        $schema = $connection->getSchemaBuilder();
        if (!$schema->hasTable(self::AUDIT_TABLE)) {
            throw new RuntimeException('systems_acl_bootstrap_audit_schema_missing');
        }
        $required = [
            'id', 'operation_key', 'event_type', 'module_key', 'module_id', 'target_position_id',
            'actor_type', 'actor_identifier', 'actor_os_uid', 'database_principal', 'authorization_reference', 'reason', 'before_json', 'after_json', 'created_at_utc',
        ];
        if (array_diff($required, $schema->getColumnListing(self::AUDIT_TABLE)) !== []) {
            throw new RuntimeException('systems_acl_bootstrap_audit_schema_incompatible');
        }
        $indexes = $connection->select(
            "SELECT INDEX_NAME, NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS columns_list
               FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
              GROUP BY INDEX_NAME, NON_UNIQUE",
            [self::AUDIT_TABLE]
        );
        $operationUnique = false;
        foreach ($indexes as $index) {
            if ((string) $index->INDEX_NAME === 'uq_portal3_acl_bootstrap_operation'
                && (int) $index->NON_UNIQUE === 0
                && (string) $index->columns_list === 'operation_key') {
                $operationUnique = true;
            }
        }
        if (!$operationUnique) {
            throw new RuntimeException('systems_acl_bootstrap_operation_key_not_unique');
        }
        $table = $connection->selectOne(
            'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [self::AUDIT_TABLE]
        );
        if (strtoupper((string) ($table->ENGINE ?? '')) !== 'INNODB') {
            throw new RuntimeException('systems_acl_bootstrap_audit_not_transactional');
        }
    }

    private function verifyAlreadyApplied(Connection $connection, object $audit, string $actorIdentifier): array
    {
        $modules = $connection->table('modulos')->where('clave', self::MODULE_KEY)->get([
            'id', 'nombre', 'clave', 'ruta', 'icono', 'activo',
        ]);
        if ($modules->count() !== 1) {
            throw new RuntimeException('systems_acl_bootstrap_audit_state_mismatch');
        }
        $module = $modules->first();
        $moduleId = (int) $module->id;
        $grants = $connection->table('roles_modulos')->where('modulo_id', $moduleId)->get([
            'id', 'puesto_id', 'modulo_id', 'leer', 'crear', 'editar', 'eliminar', 'descargar',
        ]);
        if ($grants->count() !== 1 || !$this->moduleMatches($module) || !$this->grantMatches($grants->first())
            || (int) $audit->module_id !== $moduleId
            || (int) $audit->target_position_id !== self::TARGET_POSITION_ID
            || (string) $audit->operation_key !== self::OPERATION_KEY
            || (string) $audit->authorization_reference !== self::AUTHORIZATION_REFERENCE
            || (string) $audit->actor_type !== 'LOCAL_OS_USER'
            || (int) $audit->actor_os_uid < 0
            || trim((string) $audit->actor_identifier) === ''
            || trim((string) $audit->database_principal) === '') {
            throw new RuntimeException('systems_acl_bootstrap_audit_state_mismatch');
        }
        $effectiveMembers = $this->verifyActiveMembersInherit($connection, $moduleId);
        return [
            'ok' => true,
            'already_applied' => true,
            'module_id' => $moduleId,
            'position_id' => self::TARGET_POSITION_ID,
            'active_members_verified' => $effectiveMembers,
            'actor_identifier' => (string) $audit->actor_identifier,
            'audit_id' => (int) $audit->id,
        ];
    }

    private function verifyActiveMembersInherit(Connection $connection, int $moduleId): int
    {
        $members = $connection->table('tb_usuarios')->where('id_puesto', self::TARGET_POSITION_ID)
            ->where('estatus', 0)->get(['id']);
        if ($members->isEmpty()) {
            throw new RuntimeException('systems_acl_bootstrap_no_active_members');
        }
        $direct = (int) $connection->table('usuarios_modulos')->where('modulo_id', $moduleId)->count();
        if ($direct !== 0) {
            throw new RuntimeException('systems_acl_bootstrap_user_override_detected');
        }
        foreach ($members as $member) {
            $effective = ModuloService::getPermiso((int) $member->id, self::MODULE_KEY);
            if ((int) ($effective['leer'] ?? 0) !== 1
                || (int) ($effective['editar'] ?? 0) !== 1
                || (int) ($effective['crear'] ?? 0) !== 0
                || (int) ($effective['eliminar'] ?? 0) !== 0
                || (int) ($effective['descargar'] ?? 0) !== 0) {
                throw new RuntimeException('systems_acl_bootstrap_effective_permission_mismatch');
            }
        }
        return $members->count();
    }

    /** @return array{uid:int,name:string} */
    private function localOsActor(): array
    {
        if (!function_exists('posix_geteuid') || !function_exists('posix_getpwuid')) {
            throw new RuntimeException('systems_acl_bootstrap_os_actor_unavailable');
        }
        $uid = posix_geteuid();
        $account = posix_getpwuid($uid);
        $name = trim((string) ($account['name'] ?? ''));
        if ($uid < 0 || $name === '') {
            throw new RuntimeException('systems_acl_bootstrap_os_actor_unavailable');
        }
        return ['uid' => $uid, 'name' => $name];
    }

    private function moduleMatches(object $module): bool
    {
        return (string) $module->nombre === self::MODULE_NAME
            && (string) $module->clave === self::MODULE_KEY
            && (string) $module->ruta === self::MODULE_ROUTE
            && (string) $module->icono === 'ti ti-shield-lock'
            && (int) $module->activo === 1;
    }

    private function grantMatches(object $grant): bool
    {
        return (int) $grant->puesto_id === self::TARGET_POSITION_ID
            && (int) $grant->leer === 1
            && (int) $grant->crear === 0
            && (int) $grant->editar === 1
            && (int) $grant->eliminar === 0
            && (int) $grant->descargar === 0;
    }

    private static function canonicalJson(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
