<?php
declare(strict_types=1);

// Isolate the station, roster and schedule inputs. Keep the production controller,
// period resolver, review SQL service, database exception handling and PHP view.
namespace App\Services {
    final class ChecadorAccessService {
        public const MODULE_KEY = 'checador';
        public static int $station = 1;
        public static function authorize(?int $id): array {
            return ['allowed' => $id === null || $id === self::$station,
                'workplaces' => [['id' => self::$station, 'nombre' => 'Estación de prueba']]];
        }
        public static function authorizeScheduling(int $id, string $action): array {
            return ['allowed' => $id === self::$station && $action === 'leer'];
        }
    }
    final class ModuleStationService {
        public static function getContext(string $key): array { return []; }
        public static function setChecadorWorkplaceContext(int $id): bool { return $id === ChecadorAccessService::$station; }
    }
    final class ChecadorWeeklyScheduleSqlReadService {
        public function authorizeReadContext($actor, int $id): array { return ChecadorAccessService::authorizeScheduling($id, 'leer'); }
        public function timezoneForDate(int $id, string $date): string { return 'America/Mexico_City'; }
        public function readWeek($actor, int $id, string $monday, array $workers): array { return ['ok' => true, 'data' => []]; }
    }
    final class ChecadorAttendanceRosterService {
        public function workersForScheduleWeek(int $id, string $monday, string $tz, bool $demo): array {
            return ['status' => 'ready', 'workers' => []];
        }
    }
    final class ChecadorDailyAttendanceSqlReadService {
        public function resolveCurrentLocalDay(int $id, array $ids): array {
            return ['ok' => true, 'data' => ['local_date' => '2026-12-11']];
        }
    }
}
namespace App\Core {
    final class View {
        public static array $data = [];
        public static function render(string $view, array $data, string $layout): void {
            if (!str_ends_with($view, '/schedule-week')) throw new \RuntimeException('Unexpected view: ' . $view);
            self::$data = $data;
            extract($data, EXTR_SKIP);
            require dirname(__DIR__) . '/app/Views/' . $view . '.php';
        }
    }
}
namespace {
    require dirname(__DIR__) . '/vendor/autoload.php';
    use App\Controllers\ChecadorController;
    use App\Core\View;
    use App\Services\ChecadorAccessService;
    use Illuminate\Database\Capsule\Manager as Capsule;

    set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
        throw new ErrorException($message, 0, $severity, $file, $line);
    }, E_WARNING | E_NOTICE);
    $_ENV['LOG_PATH'] = '/dev/null';
    $_SESSION = ['usuario' => ['id' => 101]];
    $_GET = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $db = new Capsule();
    $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
    $db->setAsGlobal();
    $db->bootEloquent();
    Capsule::statement('CREATE TABLE tb_usuarios (id INTEGER PRIMARY KEY, id_puesto INTEGER, estatus INTEGER, nombre TEXT)');
    Capsule::statement("INSERT INTO tb_usuarios VALUES (101,6,0,'Encargado de prueba')");
    foreach ([1 => 'week', 6 => 'fortnight'] as $station => $expectedType) {
        ChecadorAccessService::$station = $station;
        ob_start();
        (new ChecadorController())->scheduleWeek();
        $html = ob_get_clean();
        $data = View::$data;
        $review = $data['roleReviewSummary'] ?? [];
        if (($data['period']['type'] ?? null) !== $expectedType
            || ($data['periodConfiguration']['source'] ?? null) !== 'legacy_compatibility'
            || ($review['reason'] ?? null) !== 'storage_unavailable'
            || ($review['available'] ?? null) !== false || ($review['can_confirm'] ?? null) !== false
            || !str_contains($html, 'rol07-calendar-shell')) {
            throw new RuntimeException('Calendar, legacy cadence or unavailable confirmation mismatch: ' . $expectedType);
        }
        echo "PASS scheduleWeek GET / $expectedType / missing ROL05 and PER02B\n";
    }
}
