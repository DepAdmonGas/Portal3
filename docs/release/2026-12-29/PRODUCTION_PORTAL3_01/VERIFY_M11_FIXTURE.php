<?php

declare(strict_types=1);

use App\Services\ChecadorAttendancePolicyStoreService as Policy;
use Illuminate\Database\Capsule\Manager as Capsule;

if (PHP_SAPI !== 'cli' || $argc !== 2 || !preg_match('#^/tmp/checador-prod-synthetic-[a-z0-9_]+/socket/db\.sock$#D', $argv[1])) {
    throw new RuntimeException('Se requiere el socket privado del runner.');
}
$marker = getenv('CHECADOR_SYNTHETIC_MARKER');
if (!is_string($marker) || !preg_match('/^[0-9a-f]{48}$/D', $marker)) {
    throw new RuntimeException('Falta la identidad efímera del runner.');
}
require dirname(__DIR__, 4) . '/vendor/autoload.php';

$db = new Capsule();
$db->addConnection([
    'driver' => 'mysql', 'unix_socket' => $argv[1], 'database' => 'admongas_portal',
    'username' => 'root', 'password' => '', 'charset' => 'utf8mb4',
]);
$db->setAsGlobal();
$db->bootEloquent();
$connection = $db::connection();
$server = $connection->selectOne(
    "SELECT @@hostname AS host, @@skip_networking AS offline, @@port AS port, VERSION() AS version"
);
$actualMarker = $connection->selectOne('SELECT marker FROM fixture_control.instance')->marker;
if ($server->host !== 'checador-prod-synthetic' || (int) $server->offline !== 1
    || (int) $server->port !== 0 || !str_starts_with($server->version, '10.11.19-MariaDB')
    || !hash_equals($marker, $actualMarker)) {
    throw new RuntimeException('Instancia sintética incorrecta.');
}

$check = static function (bool $passed, string $label): void {
    if (!$passed) {
        throw new RuntimeException($label);
    }
};
$_SESSION = []; // El servicio consulta la sesión al resolver la zona horaria.
$_ENV['CHECADOR_M11_API_WRITER_CUT_CONFIRMED'] = '1';
$_ENV['CHECADOR_M11_SQL_WRITER_ENABLED'] = '1';
$_ENV['CHECADOR_ADVANCED_DEMO_ENABLED'] = '0';
$connection->table('op_rh_v2_localidades_zonas_horarias')->insert([
    'id_localidad' => 1, 'timezone_iana' => 'America/Mexico_City', 'valido_desde' => '2026-01-01',
]);
$service = new Policy(static fn(): DateTimeImmutable => new DateTimeImmutable('2026-12-28T12:00:00Z'));
$rules = array_fill_keys(Policy::ACTIVE_RULE_TYPES, false);
$class = [
    'early_entry_allowed_minutes' => 5, 'duplicate_punch_window_minutes' => 2,
    'exit_priority_window_minutes' => 60,
];
$submit = static fn(?array $input, string $date = '2026-12-29'): array =>
    $service->createVersion(2, 1, $date, 10, 2, 60, $class, $input, 'fixture-first-policy');
$missing = $submit(null);
$check(($missing['error'] ?? '') === 'first_policy_rules_required', 'Reglas iniciales: ' . ($missing['error'] ?? 'sin error'));
$check(($submit($rules, '2026-12-28')['error'] ?? '') === 'policy_must_be_prospective', 'Vigencia incorrecta');
$check(($submit($rules + ['OFFICIAL_MISSION' => false])['error'] ?? '') === 'invalid_policy_input', 'Comisión histórica aceptada');
$created = $submit($rules);
$check(($created['created'] ?? false) === true, 'Primera política: ' . ($created['error'] ?? 'sin creación'));
$check(($submit($rules)['created'] ?? true) === false, 'Repetición M11');
$row = $connection->table('op_rh_v2_attendance_policy_versions')->sole();
$check((int) $row->policy_version === 1 && (int) $row->possible_absence_threshold_minutes === 60
    && json_decode($row->incidence_authorization_rules_json, true, flags: JSON_THROW_ON_ERROR) === $rules, 'Readback M11');
$check($connection->table('op_rh_v2_m11_configuration_audit')->where('action', 'INCIDENCE_RULES_VERSIONED')->count() === 1, 'Auditoría M11');
