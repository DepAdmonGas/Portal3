<?php
declare(strict_types=1);

$readPairs = static function (string $path, int $keyParts): array {
    $items = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $parts = explode('|', $line, $keyParts + 1);
        if (count($parts) !== $keyParts + 1) throw new RuntimeException('Fixture AS01 incompleto.');
        $items[implode('|', array_slice($parts, 0, $keyParts))] = json_decode($parts[$keyParts], true, 512, JSON_THROW_ON_ERROR);
    }
    return $items;
};

$weeks = $readPairs($argv[1], 1);
$periods = [];
$periodOrder = [];
foreach ($weeks as $payload) {
    $html = $payload['html'] ?? '';
    if (!is_string($html) || !preg_match('/data-period-year="(\d+)"\s+data-period-number="(\d+)"/', $html, $match)) {
        throw new RuntimeException('La respuesta PHP no contiene el contexto institucional del periodo.');
    }
    $key = $match[1] . '|' . $match[2];
    $periods[$key] = $payload;
    if (!in_array($key, $periodOrder, true)) $periodOrder[] = $key;
}
$details = $readPairs($argv[2], 2);
$initial = $weeks['2026-11-30']['html'] ?? null;
if (!is_string($initial) || $initial === '') throw new RuntimeException('Falta la respuesta HTML generada por el controlador PHP.');
$root = dirname(__DIR__);
$domScript = file_get_contents($argv[3] ?? dirname(__DIR__) . '/tests/checador_weekly_attendance_dom_regression.js');
if (!is_string($domScript)) throw new RuntimeException('No se pudo leer el test DOM de AS01.');
$port = (int) ($argv[4] ?? 18763);
$fixtures = json_encode(['periods' => $periods, 'periodOrder' => $periodOrder, 'details' => $details], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
$asset = static fn(string $path): string => 'http://127.0.0.1:' . $port . '/assets/' . ltrim(str_replace($root . '/public/assets/', '', $path), '/');
?>
<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="csrf-token" content="as01-runtime-token"><title>AS01 runtime DOM regression</title>
<script src="<?= htmlspecialchars($asset($root . '/public/assets/js/vendor.min.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars($asset($root . '/public/assets/libs/datatables.net/js/jquery.dataTables.min.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars($asset($root . '/public/assets/libs/bootstrap/dist/js/bootstrap.bundle.min.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars($asset($root . '/public/assets/js/core/module-station-selector.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<link rel="stylesheet" href="<?= htmlspecialchars($asset($root . '/public/assets/libs/bootstrap/dist/css/bootstrap.min.css'), ENT_QUOTES, 'UTF-8') ?>">
<script>window.AS01_DOM_FIXTURES = <?= $fixtures ?>;
window.__as01Requests = []; window.__as01Errors = []; window.__as01HistoryChanges = [];
window.addEventListener('error', event => window.__as01Errors.push(event.message || 'error'));
window.addEventListener('unhandledrejection', event => window.__as01Errors.push(String(event.reason || 'unhandled rejection')));
const originalPushState = history.pushState.bind(history); history.pushState = (...args) => { window.__as01HistoryChanges.push('pushState'); return originalPushState(...args); };
const originalReplaceState = history.replaceState.bind(history); history.replaceState = (...args) => { window.__as01HistoryChanges.push('replaceState'); return originalReplaceState(...args); };
window.__as01DeferredWeeks = false; window.__as01FailNextWeek = false; window.__as01DetailScenario = 'none'; window.__as01PositionId = 6;
window.axios = { post(url, payload, config = {}) {
    const request = { url, payload, signal: config.signal };
    window.__as01Requests.push(request);
    if (url === '/api/module-context/set') return Promise.resolve({ data: { success: true } });
    if (url.endsWith('/detalle')) {
        const envelope = window.AS01_DOM_FIXTURES.details[window.__as01DetailScenario + '|' + window.__as01PositionId];
        return envelope ? Promise.resolve({ data: envelope }) : Promise.reject(new Error('No detail fixture'));
    }
    if (window.__as01FailNextWeek) { window.__as01FailNextWeek = false; return Promise.reject({ response: { status: 503, data: { message: 'Consulta temporalmente no disponible.' } } }); }
    if (Number(payload.workplace_id) !== 1) return Promise.reject({ response: { status: 403, data: { message: 'Localidad no autorizada.' } } });
    const order = window.AS01_DOM_FIXTURES.periodOrder;
    const currentKey = String(payload.period_year) + '|' + String(payload.period_number);
    const currentIndex = order.indexOf(currentKey);
    const targetIndex = payload.direction === 'next' ? currentIndex + 1
        : payload.direction === 'previous' ? currentIndex - 1 : currentIndex;
    const targetKey = order[targetIndex];
    const envelope = window.AS01_DOM_FIXTURES.periods[targetKey];
    if (!envelope) return Promise.reject(new Error('No period fixture for ' + currentKey + ' (' + payload.direction + ')'));
    if (window.__as01DeferredWeeks) return new Promise(resolve => { request.resolve = resolve; });
    return Promise.resolve({ data: envelope });
} };
</script>
<script src="<?= htmlspecialchars($asset($root . '/public/assets/js/departamento-operativo/2-recursos-humanos/checador.weekly-attendance.init.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<script defer src="<?= htmlspecialchars($asset($root . '/public/assets/libs/alpinejs/dist/alpinejs.min.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
</head><body>
<select id="module-station-selector-checador" data-module-key="checador"><option value="estacion_1" selected>Localidad de prueba</option><option value="estacion_2">Localidad fuera de alcance</option></select>
<?= $initial ?>
<pre id="as01-test-result" aria-live="polite">RUNNING</pre>
<script><?= $domScript ?></script>
</body></html>
