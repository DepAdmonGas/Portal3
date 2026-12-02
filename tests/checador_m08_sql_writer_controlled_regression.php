<?php

declare(strict_types=1);

namespace App\Models { class Usuario { public int $id = 7; } }
namespace App\Core { class Auth { public static ?\App\Models\Usuario $current = null; public static function user(): ?\App\Models\Usuario { return self::$current; } } }
namespace App\Services {
    function random_int(int $min, int $max): int { return 42; }
    class ChecadorAccessService {
        public static bool $allowed = true;
        public static bool $mapped = true;
        public static function authorizeTemporaryAccess(?int $locality, string $action): array { return ['allowed'=>self::$allowed && $locality === 1 && $action === 'editar']; }
        public static function temporaryAccessRequestBelongsToLocality(?int $station, ?int $locality): bool { return self::$mapped && $station === 2 && $locality === 1; }
    }
}
namespace Illuminate\Database\Capsule { class Manager { public static $db; public static function connection($name = null) { if ($name !== 'default') throw new \RuntimeException('unexpected connection'); return self::$db; } } }
namespace {
    require __DIR__ . '/../app/Services/ChecadorTemporaryAccessSqlService.php';
    class FakeCollection extends \ArrayObject { }
    class FakeM08ConditionGroup {
        private array $groups = [[]];
        public function where($key, mixed $operatorOrValue = null, mixed $value = null): self { if (is_callable($key)) { $nested = new self(); $key($nested); $this->groups[array_key_last($this->groups)][] = $nested; } else $this->groups[array_key_last($this->groups)][] = [$key, func_num_args() >= 3 ? $operatorOrValue : '=', func_num_args() >= 3 ? $value : $operatorOrValue]; return $this; }
        public function whereRaw(string $sql): self { $this->groups[array_key_last($this->groups)][] = ['__raw', $sql]; return $this; }
        public function orWhere(callable $callback): self { $this->groups[] = []; $callback($this); return $this; }
        public function matches(array $row): bool {
            foreach ($this->groups as $conditions) {
                $matched = true;
                foreach ($conditions as $condition) {
                    if ($condition instanceof self) { if (!$condition->matches($row)) { $matched = false; break; } }
                    elseif ($condition[0] === '__raw') {
                        if (!self::matchesRaw($row, $condition[1])) { $matched = false; break; }
                    } else { $actual=$row[$condition[0]]??null; $expected=$condition[2]; $ok=match($condition[1]) {'='=>$actual==$expected,'>'=>$actual>$expected,'<'=>$actual<$expected,'>='=>$actual>=$expected,'<='=>$actual<=$expected,default=>false}; if(!$ok){$matched=false;break;} }
                }
                if ($matched) return true;
            }
            return false;
        }
        public static function matchesRaw(array $row, string $sql): bool {
            if (preg_match('/([a-z_]+)\\s+IS NULL\\s+OR/i', $sql, $nullMatch) && ($row[$nullMatch[1]] ?? null) === null) return true;
            if (!preg_match('/([a-z_]+)\\s*(<=|>|=)\\s*UTC_TIMESTAMP(?:\\(\\d+\\))?(?:\\s*-\\s*INTERVAL\\s+(\\d+)\\s+SECOND)?/i', $sql, $m)) return true;
            $value = (string)($row[$m[1]] ?? '');
            $now = '2026-11-26 12:00:00';
            if (($m[3] ?? '') !== '') $now = date('Y-m-d H:i:s', strtotime($now.' - '.$m[3].' seconds'));
            return match ($m[2]) { '<=' => $value !== '' && $value <= $now, '>' => $value !== '' && $value > $now, '=' => $value === $now, default => false };
        }
    }
    class FakeM08Query {
        private array $conditions = [];
        public function __construct(private FakeM08Db $db, private string $table) {}
        public function where($key, $operatorOrValue = null, $value = null): self {
            if (is_callable($key)) { $group = new FakeM08ConditionGroup(); $key($group); $this->conditions[] = $group; }
            else $this->conditions[] = [$key, func_num_args() >= 3 ? $operatorOrValue : '=', func_num_args() >= 3 ? $value : $operatorOrValue];
            return $this;
        }
        public function whereRaw(string $sql): self { $this->conditions[] = ['__raw', $sql]; return $this; }
        public function whereNull(string $key): self { $this->conditions[] = [$key, 'NULL', null]; return $this; }
        public function whereNotNull(string $key): self { $this->conditions[] = [$key, 'NOTNULL', null]; return $this; }
        public function lockForUpdate(): self { $this->db->locks[] = $this->table; return $this; }
        public function orderBy(string $key, string $direction = 'asc'): self { return $this; }
        public function limit(int $limit): self { return $this; }
        private function matches(array $row): bool {
            foreach ($this->conditions as $condition) {
                if ($condition instanceof FakeM08ConditionGroup) { if (!$condition->matches($row)) return false; continue; }
                if ($condition[0] === '__raw') { if (!FakeM08ConditionGroup::matchesRaw($row, $condition[1])) return false; continue; }
                [$key, $operator, $value] = $condition; $actual = $row[$key] ?? null;
                if ($operator === '=' && $actual != $value) return false;
                if ($operator === '>' && !($actual > $value)) return false;
                if ($operator === '<' && !($actual < $value)) return false;
                if ($operator === '>=' && !($actual >= $value)) return false;
                if ($operator === '<=' && !($actual <= $value)) return false;
                if ($operator === 'NULL' && $actual !== null) return false;
                if ($operator === 'NOTNULL' && $actual === null) return false;
            }
            return true;
        }
        private function rows(): array {
            $rows = $this->db->rows[$this->table] ?? [];
            if (!is_array($rows)) $rows = [$rows];
            if (array_is_list($rows)) return array_values(array_filter($rows, fn($row) => is_array($row) && $this->matches($row)));
            return $this->matches($rows) ? [$rows] : [];
        }
        public function first($columns = ['*']): ?object {
            $rows = $this->rows(); if ($rows === []) return null; $row = $rows[0];
            if ($this->table === 'op_rh_v2_solicitudes_acceso_temporal' && in_array('pin_hash', $columns, true) && $this->db->badReadback && ($row['status'] ?? '') === 'AUTHORIZED') $row['status'] = 'BROKEN';
            $out = []; foreach ($columns as $column) $out[$column] = $row[$column] ?? null;
            return (object)$out;
        }
        public function get($columns = ['*']): FakeCollection {
            $out=[]; foreach ($this->rows() as $row) { $selected=[]; foreach($columns as $column) $selected[$column]=$row[$column]??null; $out[]=(object)$selected; }
            return new FakeCollection($out);
        }
        public function count(): int { return count($this->rows()); }
        public function update(array $values): int {
            $rows=$this->rows(); if ($rows===[]) return 0; $this->db->updates++; if ($this->db->conflict) return 0;
            if (array_is_list($this->db->rows[$this->table] ?? null)) {
                foreach ($this->db->rows[$this->table] as &$row) if ($this->matches($row)) $row=array_replace($row,$values); unset($row);
            } else $this->db->rows[$this->table]=array_replace($this->db->rows[$this->table],$values);
            return 1;
        }
        public function insert(array $values): bool { $this->db->rows[$this->table][]=$values; return true; }
    }
    class FakeM08Db {
        public array $rows; public array $locks = []; public int $updates = 0; public int $transactions = 0; public bool $conflict = false; public bool $badReadback = false; public bool $committed = false; public bool $rolledBack = false; private int $level=0; private array $before=[];
        public function __construct() {
            $this->rows = [
                'op_rh_v2_dispositivos'=>['id'=>2,'id_estacion'=>2,'estado'=>1],
                'op_rh_v2_solicitudes_acceso_temporal'=>['id'=>10,'request_uuid'=>'12345678-1234-4234-8234-123456789abc','id_dispositivo'=>2,'id_estacion'=>2,'id_personal_resuelto'=>3,'referencia_externa_personal'=>'REF','request_origin'=>'LECTOR_REQUEST','status'=>'PENDING','request_expires_at_utc'=>'2026-11-26 12:30:00','pin_expires_at_utc'=>null,'successful_validation_uuid'=>null,'punch_binding_state'=>'LEGACY_REVIEW','linked_punch_event_uuid'=>null],
                'tb_estaciones'=>['id'=>2,'estatus'=>0], 'op_rh_personal'=>['id'=>3,'estado'=>1,'id_estacion'=>2],
                'op_rh_v2_dispositivo_identidad_personal'=>['id_dispositivo'=>2,'referencia_externa_personal'=>'REF','es_activo'=>1,'id_personal'=>3,'valido_desde'=>'2020-01-01 00:00:00','valido_hasta'=>null],
                'op_rh_v2_temporary_access_device_rate_events'=>[],
            ];
        }
        public function getDriverName(): string { return 'mysql'; }
        public function transactionLevel(): int { return $this->level; }
        public function table(string $name): FakeM08Query { return new FakeM08Query($this,$name); }
        public function selectOne(string $sql): object { return (object)['isolation_level'=>'READ-COMMITTED','now_utc'=>'2026-11-26 12:00:00','pin_expiry'=>'2026-11-26 12:15:00']; }
        public function statement(string $sql): bool { return true; }
        public function beginTransaction(): bool { $this->before=$this->rows; $this->transactions++; $this->level=1; return true; }
        public function commit(): bool { $this->committed=true; $this->level=0; return true; }
        public function rollBack(): bool { $this->rows=$this->before; $this->rolledBack=true; $this->level=0; return true; }
        public function raw(string $sql): string { return '2026-11-26 12:00:00.000000'; }
    }
    $assert = static function(bool $ok,string $label): void { if (!$ok) throw new \RuntimeException($label); echo "PASS $label\n"; };
    $uuid = '12345678-1234-4234-8234-123456789abc'; $actor = new \App\Models\Usuario(); \App\Core\Auth::$current=$actor;
    $_ENV['CHECADOR_M08_HUMAN_WRITER']='PORTAL3'; $service = new \App\Services\ChecadorTemporaryAccessSqlService();
    $fresh = static function(): FakeM08Db { $db=new FakeM08Db(); \Illuminate\Database\Capsule\Manager::$db=$db; \App\Services\ChecadorAccessService::$allowed=true; \App\Services\ChecadorAccessService::$mapped=true; return $db; };
    $db=$fresh(); $out=$service->action($actor,1,$uuid,'authorize'); $row=$db->rows['op_rh_v2_solicitudes_acceso_temporal'];
    $assert(($out['ok'] ?? false) && $db->committed && ($out['data']['temporary_pin'] ?? '') === '000042' && $row['status'] === 'AUTHORIZED' && password_verify('000042',$row['pin_hash']) && $row['authorized_by_user_id']===7 && $row['pin_expires_at_utc']==='2026-11-26 12:15:00', 'authorize commits six-digit PIN, bcrypt, actor and 15-minute expiry');
    $assert(array_slice($db->locks,0,2) === ['op_rh_v2_dispositivos','op_rh_v2_solicitudes_acceso_temporal'], 'device lock precedes request lock');
    $assert(!str_contains(json_encode($out),$row['pin_hash']), 'authorization response excludes the stored hash');
    $again=$service->action($actor,1,$uuid,'authorize'); $assert(($again['error']['kind'] ?? '') === 'invalid_state' && $db->rows['op_rh_v2_solicitudes_acceso_temporal']['pin_hash']===$row['pin_hash'], 'double authorization does not issue another PIN');
    foreach (['reject'=>'REJECTED','cancel'=>'CANCELLED'] as $action=>$state) { $db=$fresh(); $out=$service->action($actor,1,$uuid,$action); $assert(($out['ok'] ?? false) && $db->rows['op_rh_v2_solicitudes_acceso_temporal']['status']===$state && !isset($out['data']['temporary_pin']), $action.' commits its transition without PIN'); }
    $db=$fresh(); $db->rows['op_rh_v2_solicitudes_acceso_temporal']['status']='AUTHORIZED'; $db->rows['op_rh_v2_solicitudes_acceso_temporal']['pin_expires_at_utc']='2026-11-26 12:15:00'; $out=$service->action($actor,1,$uuid,'cancel'); $assert(($out['ok'] ?? false) && $db->rows['op_rh_v2_solicitudes_acceso_temporal']['status']==='CANCELLED', 'unexpired authorized PIN can be cancelled');
    $db=$fresh(); $db->rows['op_rh_v2_solicitudes_acceso_temporal']['request_expires_at_utc']='2026-11-26 12:00:00'; $expired=$service->action($actor,1,$uuid,'authorize'); $assert(($expired['error']['kind'] ?? '')==='invalid_state' && $db->committed && $db->rows['op_rh_v2_solicitudes_acceso_temporal']['status']==='EXPIRED', 'expired request persists its terminal state and refuses authorization');
    $db=$fresh(); $db->rows['op_rh_v2_solicitudes_acceso_temporal']['status']='USED'; $assert(($service->action($actor,1,$uuid,'cancel')['error']['kind'] ?? '')==='invalid_state' && $db->rows['op_rh_v2_solicitudes_acceso_temporal']['status']==='USED', 'consumed PIN cannot be cancelled');
    $db=$fresh(); $db->conflict=true; $assert(($service->action($actor,1,$uuid,'reject')['error']['kind'] ?? '')==='conflict' && $db->rolledBack && $db->rows['op_rh_v2_solicitudes_acceso_temporal']['status']==='PENDING', 'conditional update conflict rolls back');
    $db=$fresh(); $db->badReadback=true; $assert(($service->action($actor,1,$uuid,'authorize')['error']['kind'] ?? '')==='readback' && $db->rolledBack && !isset($db->rows['op_rh_v2_solicitudes_acceso_temporal']['pin_hash']), 'failed readback rolls back the hash and transition');
    $db=$fresh(); $db->rows['op_rh_personal']['id_estacion']=9; $assert(($service->action($actor,1,$uuid,'authorize')['error']['kind'] ?? '')==='scope' && $db->updates===0, 'foreign worker is denied');
    $db=$fresh(); $db->rows['op_rh_v2_dispositivos']['id_estacion']=9; $assert(($service->action($actor,1,$uuid,'reject')['error']['kind'] ?? '')==='scope' && $db->updates===0, 'foreign device is denied');
    $db=$fresh(); \App\Services\ChecadorAccessService::$mapped=false; $assert(($service->action($actor,1,$uuid,'cancel')['error']['kind'] ?? '')==='scope' && $db->updates===0, 'unmapped locality is denied');
    $db=$fresh(); \App\Services\ChecadorAccessService::$allowed=false; $assert(($service->action($actor,1,$uuid,'authorize')['error']['kind'] ?? '')==='permission_denied' && $db->transactions===0, 'missing permission is denied before transaction');
    $db=$fresh(); $_ENV['CHECADOR_M08_HUMAN_WRITER']='API'; $assert(($service->action($actor,1,$uuid,'authorize')['error']['kind'] ?? '')==='writer_disabled' && $db->transactions===0, 'API mode blocks SQL writer before transaction');
    unset($_ENV['CHECADOR_M08_HUMAN_WRITER']); echo "RESULT: 16 PASS / 0 FAIL\n";
}
