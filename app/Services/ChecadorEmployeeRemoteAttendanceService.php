<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Operativo\RhPersonal;
use App\Models\Operativo\TokenTelegram;
use App\Models\Usuario;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Capsule\Manager as Capsule;
use Throwable;

/** Employee-scoped Portal capture UI, with API V2 remaining the only raw-punch writer. */
final class ChecadorEmployeeRemoteAttendanceService
{
    private const IDENTITY_TABLE = 'op_rh_v2_portal_worker_identity';
    private const AUTH_TABLE = 'op_rh_v2_portal_remote_attendance_authorizations';
    private const RAW_TABLE = 'op_rh_v2_marcaciones_crudas';

    public function __construct(private readonly ?ChecadorPortalCaptureClient $client = null)
    {
    }

    /** @return array<string,mixed> */
    public function homeCard(int $userId): array
    {
        $context = $this->context($userId, false);
        if (empty($context['ok'])) return ['eligible' => false];
        $schedule = $this->todaySchedule($context);
        $readiness = $this->captureReadiness($context, $schedule);
        $latest = $this->recentOwnMarks($context, 1);
        return [
            'eligible' => true,
            'workplace_id' => (int) $context['workplace_id'],
            'workplace_name' => (string) $context['workplace_name'],
            'telegram_state' => (string) $context['telegram_state'],
            'authorization_state' => (string) $context['authorization_state'],
            'schedule_state' => (string) ($schedule['status'] ?? 'unavailable'),
            'ready' => $readiness['ready'],
            'status_label' => $readiness['ready'] ? 'Elegible; la disponibilidad se verifica al iniciar' : 'Configuración pendiente',
            'pending_labels' => array_column($readiness['requirements'], 'label'),
            'latest_mark' => $latest['items'][0] ?? null,
        ];
    }

    /** @return array<string,mixed> */
    public function page(int $userId): array
    {
        $context = $this->context($userId, false);
        if (empty($context['ok'])) return $context;
        $schedule = $this->todaySchedule($context);
        $history = $this->recentOwnMarks($context);
        $readiness = $this->captureReadiness($context, $schedule);
        $captureEnabled = ChecadorPortalCaptureClient::enabled()
            && self::preproductionCaptureAllowedForUser($userId);
        $localDayPrefix = $context['now_utc']->setTimezone(new DateTimeZone((string) $context['timezone']))->format('d/m/Y');
        $todayMarks = array_values(array_filter($history['items'], static fn(array $item): bool =>
            str_starts_with((string) ($item['occurred_at_local'] ?? ''), $localDayPrefix . ' ')));
        return $context + [
            'ok' => true,
            'capture_enabled' => $captureEnabled,
            'can_capture' => $readiness['ready'],
            'ready_for_capture' => $readiness['ready'],
            'pending_requirements' => $readiness['requirements'],
            'authorization_state' => (string) $context['authorization_state'],
            'schedule' => $schedule,
            'local_datetime' => $context['now_utc']->setTimezone(new DateTimeZone((string) $context['timezone']))->format('Y-m-d H:i'),
            'server_now_utc' => $context['now_utc']->format('Y-m-d\\TH:i:s.u\\Z'),
            'latest_mark' => $history['items'][0] ?? null,
            'history' => $history['items'],
            'today_marks' => $todayMarks,
            'history_available' => $history['available'],
        ];
    }

    /** @return array{ok:bool,code:string,data?:array<string,mixed>} */
    public function createOperation(Usuario $user, string $idempotencyKey): array
    {
        $context = $this->context((int) $user->id, true);
        if (empty($context['ok'])) return self::failure((string) ($context['code'] ?? 'capture_not_authorized'));
        if (!self::preproductionCaptureAllowedForUser((int) $user->id)) return self::failure('capture_unavailable');
        $response = ($this->client ?? new ChecadorPortalCaptureClient())->createOperation($user, $idempotencyKey);
        if (empty($response['ok'])) return self::failure((string) ($response['code'] ?? 'capture_unavailable'));
        $payload = $response['payload'];
        $uuid = $payload['operation_uuid'] ?? null;
        if (!is_string($uuid) || !self::isUuid($uuid)) return self::failure('capture_unavailable');
        return ['ok' => true, 'code' => 'ok', 'data' => ['operation_uuid' => $uuid, 'status' => (string) ($payload['status'] ?? '')]];
    }

    /** Issue challenge and deliver its one-time secret only to the strictly verified existing Telegram chat. */
    public function issueChallenge(Usuario $user, string $operationUuid, string $idempotencyKey): array
    {
        $context = $this->context((int) $user->id, true);
        if (empty($context['ok'])) return self::failure((string) ($context['code'] ?? 'capture_not_authorized'));
        if (!self::isUuid($operationUuid)) return self::failure('invalid_request');
        $preproductionChatId = null;
        $preproductionBotToken = null;
        if (self::environmentProfile() === 'preproduction') {
            $preproductionChatId = self::preproductionTelegramTestChatId((int) $user->id);
            $preproductionBotToken = self::preproductionTelegramBotToken();
            if ($preproductionChatId === null || $preproductionBotToken === null) {
                return self::failure('telegram_preproduction_delivery_disabled');
            }
        }
        $response = ($this->client ?? new ChecadorPortalCaptureClient())->issueChallenge($user, $operationUuid, $idempotencyKey);
        if (empty($response['ok'])) return self::failure((string) ($response['code'] ?? 'capture_unavailable'));

        $payload = $response['payload'];
        $code = $payload['otp'] ?? null;
        if (!is_string($code) || preg_match('/\A[0-9]{8}\z/D', $code) !== 1) {
            // Idempotent challenge replays intentionally do not disclose the OTP again.
            if (($payload['otp_disclosed'] ?? null) === false) {
                return ['ok' => true, 'code' => 'challenge_already_issued', 'data' => ['status' => 'CHALLENGE_PENDING']];
            }
            return self::failure('capture_unavailable');
        }
        if ((int) ($payload['telegram_binding_version'] ?? 0) !== (int) $context['telegram_binding_id']) {
            return self::failure('telegram_binding_changed');
        }

        try {
            $connection = Capsule::connection('default');
            $delivered = $connection->transaction(function () use ($user, $context, $code, $preproductionChatId, $preproductionBotToken): bool {
                // Hold only the binding row while delivering. The API request has already committed,
                // avoiding a cross-connection lock cycle while preventing a local revoke from racing send.
                $binding = TokenTelegram::query()->where('id_usuario', (int) $user->id)
                    ->orderByDesc('id')->lockForUpdate()->first();
                $strict = TokenTelegram::verifiedBindingForUser((int) $user->id, true);
                if ($binding === null || $strict === null
                    || (int) $binding->id !== (int) $strict->id
                    || (int) $strict->id !== (int) $context['telegram_binding_id']
                    || (int) $strict->chat_id !== (int) $context['chat_id']) return false;

                $fresh = $this->context((int) $user->id, true);
                if (empty($fresh['ok'])
                    || (int) $fresh['telegram_binding_id'] !== (int) $context['telegram_binding_id']) return false;
                $message = "Portal3: tu código para registrar asistencia es <b>" . $code
                    . "</b>. Vence en 3 minutos. No lo compartas.";
                $targetChatId = $preproductionChatId ?? (int) $strict->chat_id;
                $telegram = $preproductionChatId === null
                    ? new TelegramService()
                    : new TelegramService((string) $preproductionBotToken);
                return $telegram->sendMessage($targetChatId, $message, 'HTML');
            }, 1);
        } catch (Throwable) {
            $delivered = false;
        }
        if (!$delivered) return self::failure('telegram_delivery_failed');
        return ['ok' => true, 'code' => 'ok', 'data' => ['status' => 'CHALLENGE_PENDING', 'expires_in_seconds' => 180]];
    }

    /** @return array{ok:bool,code:string,data?:array<string,mixed>} */
    public function confirm(Usuario $user, string $operationUuid, string $code, string $idempotencyKey): array
    {
        if (!self::isUuid($operationUuid) || preg_match('/\A[0-9]{8}\z/D', $code) !== 1) return self::failure('invalid_request');
        $context = $this->context((int) $user->id, true);
        if (empty($context['ok'])) return self::failure((string) ($context['code'] ?? 'capture_not_authorized'));
        if (!self::preproductionCaptureAllowedForUser((int) $user->id)) return self::failure('capture_unavailable');
        $response = ($this->client ?? new ChecadorPortalCaptureClient())->confirm($user, $operationUuid, $code, $idempotencyKey);
        if (empty($response['ok'])) return self::failure((string) ($response['code'] ?? 'capture_unavailable'));
        $receipt = $response['payload']['receipt'] ?? null;
        if (!is_array($receipt) || ($receipt['result'] ?? '') !== 'PUNCH_RECORDED') return self::failure('capture_unavailable');
        $occurredAt = is_string($receipt['occurred_at_utc'] ?? null) ? self::parseUtc($receipt['occurred_at_utc']) : null;
        if ($occurredAt === null) return self::failure('capture_unavailable');
        $confirmed = ['status' => 'PUNCH_RECORDED', 'receipt' => $receipt,
            'server_confirmed_at_utc' => $occurredAt->format('Y-m-d\\TH:i:s.u\\Z'),
            'server_confirmed_at_local' => $occurredAt->setTimezone(new DateTimeZone((string) $context['timezone']))->format('d/m/Y H:i')];
        $freshPage = $this->page((int) $user->id);
        if (!empty($freshPage['ok'])) {
            $confirmed['history_available'] = !empty($freshPage['history_available']);
            $confirmed['history'] = is_array($freshPage['history'] ?? null) ? $freshPage['history'] : [];
            $confirmed['today_marks'] = is_array($freshPage['today_marks'] ?? null) ? $freshPage['today_marks'] : [];
            $confirmed['latest_mark'] = is_array($freshPage['latest_mark'] ?? null) ? $freshPage['latest_mark'] : null;
            $confirmed['local_datetime'] = (string) ($freshPage['local_datetime'] ?? '');
            $confirmed['server_now_utc'] = (string) ($freshPage['server_now_utc'] ?? '');
        }
        return ['ok' => true, 'code' => 'ok', 'data' => $confirmed];
    }

    /** @return array{ok:bool,code:string,data?:array<string,mixed>} */
    public function result(Usuario $user, string $operationUuid, string $idempotencyKey): array
    {
        $context = $this->context((int) $user->id, true);
        if (empty($context['ok'])) return self::failure((string) ($context['code'] ?? 'capture_not_authorized'));
        if (!self::preproductionCaptureAllowedForUser((int) $user->id)) return self::failure('capture_unavailable');
        if (!self::isUuid($operationUuid)) return self::failure('invalid_request');
        $response = ($this->client ?? new ChecadorPortalCaptureClient())->result($user, $operationUuid, $idempotencyKey);
        if (empty($response['ok'])) return self::failure((string) ($response['code'] ?? 'capture_unavailable'));
        $payload = $response['payload'];
        $data = ['status' => (string) ($payload['status'] ?? 'OPERATION_PENDING')];
        if (is_array($payload['receipt'] ?? null)) $data['receipt'] = $payload['receipt'];
        return ['ok' => true, 'code' => 'ok', 'data' => $data];
    }

    /** Resolve only the dedicated synthetic destination for an explicitly allowlisted preproduction account. */
    public static function preproductionTelegramTestChatId(int $userId): ?int
    {
        if ($userId < 1 || self::environmentProfile() !== 'preproduction'
            || self::environmentValue('CHECADOR_REMOTE_ATTENDANCE_TELEGRAM_PREPROD_ENABLED') !== '1'
            || self::preproductionTelegramBotToken() === null) return null;

        $allowlist = self::environmentValue('CHECADOR_REMOTE_ATTENDANCE_TELEGRAM_PREPROD_TEST_USER_IDS');
        if ($allowlist === '' || preg_match('/\A[1-9][0-9]{0,11}(?:,[1-9][0-9]{0,11})*\z/D', $allowlist) !== 1) return null;
        if (!in_array($userId, array_map('intval', explode(',', $allowlist)), true)) return null;

        $chatIdText = self::environmentValue('CHECADOR_REMOTE_ATTENDANCE_TELEGRAM_PREPROD_TEST_CHAT_ID');
        if (preg_match('/\A[1-9][0-9]{0,18}\z/D', $chatIdText) !== 1) return null;
        $chatId = filter_var($chatIdText, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return is_int($chatId) ? $chatId : null;
    }

    private static function preproductionCaptureAllowedForUser(int $userId): bool
    {
        return self::environmentProfile() !== 'preproduction'
            || self::preproductionTelegramTestChatId($userId) !== null;
    }

    private static function preproductionTelegramBotToken(): ?string
    {
        if (self::environmentProfile() !== 'preproduction'
            || self::environmentValue('CHECADOR_REMOTE_ATTENDANCE_TELEGRAM_PREPROD_ENABLED') !== '1') return null;
        $token = self::environmentValue('CHECADOR_REMOTE_ATTENDANCE_TELEGRAM_PREPROD_BOT_TOKEN');
        return preg_match('/\A[0-9]{5,12}:[A-Za-z0-9_-]{20,100}\z/D', $token) === 1 ? $token : null;
    }

    private static function environmentProfile(): ?string
    {
        $environment = strtolower(trim((string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: '')));
        return match ($environment) {
            'local', 'dev', 'development', 'testing', 'test' => 'local',
            'preprod', 'preproduction', 'staging' => 'preproduction',
            'prod', 'production' => 'production',
            default => null,
        };
    }

    private static function environmentValue(string $key): string
    {
        $value = $_ENV[$key] ?? getenv($key);
        return is_string($value) ? trim($value) : '';
    }

    /** @return array<string,mixed> */
    private function context(int $userId, bool $requireCapture): array
    {
        if ($userId < 1 || !\App\Core\Auth::check() || (int) (\App\Core\Auth::id() ?? 0) !== $userId) {
            return self::failure('permission_denied');
        }
        try {
            $connection = Capsule::connection('default');
            $nowRow = $connection->selectOne('SELECT UTC_TIMESTAMP(6) AS now_utc');
            $now = is_object($nowRow) ? (string) ($nowRow->now_utc ?? '') : '';
            $nowDate = self::parseUtc($now);
            if ($nowDate === null) return self::failure('context_unavailable');

            $user = Usuario::query()->where('id', $userId)->where('estatus', 0)->first();
            if ($user === null) return self::failure('permission_denied');
            $identityRows = $connection->table(self::IDENTITY_TABLE)->where('id_usuario', $userId)->where('estado', 'ACTIVE')
                ->where('valido_desde_utc', '<=', $now)
                ->where(static function ($query) use ($now): void {
                    $query->whereNull('valido_hasta_utc')->orWhere('valido_hasta_utc', '>', $now);
                })->orderBy('id')->get();
            if ($identityRows->count() !== 1) return self::failure('identity_unavailable');
            $identity = $identityRows->first();
            $workerId = (int) ($identity->id_personal ?? 0);
            $worker = RhPersonal::query()->where('id', $workerId)->where('estado', 1)
                ->first(['id', 'nombre_completo']);
            if ($workerId < 1 || $worker === null) {
                return self::failure('worker_unavailable');
            }
            // The canonical resolver accepts RFC3339 instants only. SQL's
            // UTC_TIMESTAMP is a DATETIME without an explicit offset, so keep
            // the parsed UTC instant and pass its unambiguous representation.
            $nowInstant = $nowDate->format('Y-m-d\\TH:i:s.u\\Z');
            $membership = (new WorkerWorkplaceAssignmentResolver())->resolveAssignments($workerId, $nowInstant);
            if (($membership['status'] ?? '') !== 'RESOLVED_SINGLE' || count($membership['assignments'] ?? []) !== 1) {
                return self::failure('workplace_unavailable');
            }
            $workplaceId = (int) ($membership['assignments'][0]['workplace_id'] ?? 0);
            if ($workplaceId < 1) return self::failure('workplace_unavailable');

            $timezone = self::resolveTimezone($workplaceId, $nowDate);
            if ($timezone === null) return self::failure('timezone_unavailable');
            $localDate = $nowDate->setTimezone(new DateTimeZone($timezone))->format('Y-m-d');
            $authorizationState = $this->remoteAuthorizationState((int) $identity->id, $workplaceId, $now);
            $telegram = TokenTelegram::verifiedBindingForUser($userId);
            $telegramState = $this->telegramState($userId, $telegram);
            $physicalStationId = ChecadorAccessService::resolveActiveStationIdForLocality($workplaceId);
            $workplace = $connection->table('op_rh_localidades')->where('id', $workplaceId)->first(['id', 'localidad']);
            if ($workplace === null) return self::failure('workplace_unavailable');

            $result = [
                'ok' => true, 'code' => 'ok', 'user' => $user, 'worker_name' => trim((string) ($worker->nombre_completo ?? '')),
                'identity_id' => (int) $identity->id,
                'worker_id' => $workerId, 'workplace_id' => $workplaceId, 'workplace_name' => (string) $workplace->localidad,
                'physical_station_id' => $physicalStationId, 'timezone' => $timezone, 'local_date' => $localDate,
                'now_utc' => $nowDate,
                'telegram_state' => $telegramState, 'authorization_state' => $authorizationState,
                'telegram_binding_id' => $telegram === null ? 0 : (int) $telegram->id,
                'chat_id' => $telegram === null ? 0 : (int) $telegram->chat_id,
            ];
            if ($requireCapture) {
                if (!ChecadorPortalCaptureClient::enabled()) return self::failure('capture_unavailable');
                if ($authorizationState !== 'CURRENT') return self::failure('remote_authorization_unavailable');
                if ($telegram === null || (int) $telegram->chat_id < 1) {
                    return self::failure($telegramState === 'AMBIGUOUS' ? 'telegram_ambiguous' : 'telegram_unavailable');
                }
                if ($physicalStationId === null) return self::failure('workplace_unavailable');
                if (($this->todaySchedule($result)['status'] ?? '') !== 'assigned') return self::failure('schedule_unavailable');
            }
            return $result;
        } catch (Throwable) {
            return self::failure('context_unavailable');
        }
    }

    /** @return array{status:string,label:string,segments?:array} */
    private function todaySchedule(array $context): array
    {
        $monday = ChecadorWeeklyScheduleService::monday((string) $context['local_date']);
        if ($monday === null) return ['status' => 'unavailable', 'label' => 'Horario no disponible'];
        $localDate = (string) $context['local_date'];
        $instant = (new DateTimeImmutable($localDate . ' 12:00:00', new DateTimeZone((string) $context['timezone'])))
            ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.u\\Z');
        $membership = (new WorkerWorkplaceAssignmentResolver())->resolveAssignmentsForInstants(
            (int) $context['worker_id'], [$instant]
        );
        $result = $membership[0] ?? [];
        $assignment = $result['assignments'][0] ?? null;
        if (($result['status'] ?? '') !== 'RESOLVED_SINGLE' || !is_array($assignment)
            || (int) ($assignment['workplace_id'] ?? 0) !== (int) $context['workplace_id']) {
            return ['status' => 'unverified', 'label' => 'Adscripción no confirmada'];
        }
        $verifiedDates = [$localDate];
        $worker = [['worker_id' => (int) $context['worker_id'], 'verified_dates' => $verifiedDates, 'schedule_read_status' => 'available']];
        $read = new ChecadorWeeklyScheduleSqlReadService(static fn(Usuario $user, int $workplaceId): bool =>
            (int) $user->id === (int) ($context['user']->id ?? 0) && $workplaceId === (int) $context['workplace_id']);
        $result = $read->readWeek($context['user'], (int) $context['workplace_id'], $monday, $worker);
        if (empty($result['ok'])) return ['status' => 'unavailable', 'label' => 'Horario no disponible'];
        $templates = $result['data']['templates_by_id'] ?? [];
        $matrix = ChecadorWeeklyScheduleService::matrix($worker, $result['data']['assignments_by_worker'] ?? [], $templates, $monday);
        $cell = $matrix['workers'][0]['cells'][(string) $context['local_date']] ?? null;
        if (!is_array($cell)) return ['status' => 'unavailable', 'label' => 'Horario no disponible'];
        $status = (string) ($cell['status'] ?? 'unavailable');
        if ($status === 'assigned') {
            $segments = $cell['template']['segmentos'] ?? [];
            $description = is_array($segments) ? implode(' · ', array_map(static function (array $segment): string {
                $start = substr((string) ($segment['hora_inicio_local'] ?? ''), 0, 5);
                $end = substr((string) ($segment['hora_fin_local'] ?? ''), 0, 5);
                if ($start === '' || $end === '') return '';
                return strtoupper((string) ($segment['tipo_segmento'] ?? '')) === 'BREAK'
                    ? 'Pausa ' . $start . '–' . $end
                    : $start . '–' . $end;
            }, $segments)) : '';
            $templateId = (int) ($cell['template']['id'] ?? 0);
            $meal = $templateId > 0 ? $this->verifiedMealBreak($templateId, (int) $context['workplace_id'], $segments) : null;
            if ($meal !== null) {
                $description = implode(' · ', array_map(static function (array $segment) use ($meal): string {
                    $start = substr((string) ($segment['hora_inicio_local'] ?? ''), 0, 5);
                    $end = substr((string) ($segment['hora_fin_local'] ?? ''), 0, 5);
                    if ($start === '' || $end === '') return '';
                    return (int) ($segment['ordinal'] ?? 0) === $meal['ordinal']
                        ? 'Comida ' . $start . '–' . $end
                        : $start . '–' . $end;
                }, $segments));
            }
            $workSegments = array_values(array_filter($segments, static fn(array $segment): bool =>
                strtoupper((string) ($segment['tipo_segmento'] ?? '')) === 'WORK'));
            $start = substr((string) ($workSegments[0]['hora_inicio_local'] ?? ''), 0, 5);
            $end = substr((string) ($workSegments[array_key_last($workSegments)]['hora_fin_local'] ?? ''), 0, 5);
            $label = $start !== '' && $end !== '' ? $start . '–' . $end : (string) ($cell['template']['nombre'] ?? 'Horario asignado');
            return ['status' => 'assigned', 'label' => $label, 'description' => $description, 'segments' => $segments, 'meal' => $meal];
        }
        return ['status' => $status, 'label' => (string) ($cell['label'] ?? 'Horario no confirmado')];
    }

    /** Read only the authenticated employee's own resolved raw events; API V2 remains the only writer. */
    private function recentOwnMarks(array $context, int $limit = 100): array
    {
        try {
            $connection = Capsule::connection('default');
            $cutoff = $context['now_utc']->modify('-30 days')->format('Y-m-d H:i:s');
            $hasEventTimezone = Capsule::schema()->hasColumn(self::RAW_TABLE, 'effective_timezone');
            $columns = ['ocurrido_at_utc', 'metodo_captura', 'processing_status', 'effective_timezone'];
            if (!$hasEventTimezone) $columns = array_values(array_diff($columns, ['effective_timezone']));
            $rows = $connection->table(self::RAW_TABLE)
                ->where('id_personal_resuelto', (int) $context['worker_id'])
                ->whereNotNull('ocurrido_at_utc')->where('ocurrido_at_utc', '>=', $cutoff)
                ->orderByDesc('ocurrido_at_utc')->orderByDesc('id')->limit(max(1, min(100, $limit)))->get($columns);
            $items = [];
            foreach ($rows as $row) {
                $utc = self::parseUtc((string) ($row->ocurrido_at_utc ?? ''));
                $zoneName = $hasEventTimezone ? (string) ($row->effective_timezone ?? '') : '';
                $localTime = null;
                if ($utc !== null && ChecadorOperationalPeriod::isIanaTimezone($zoneName)) {
                    $localTime = $utc->setTimezone(new DateTimeZone($zoneName))->format('d/m/Y H:i');
                }
                $items[] = [
                    'occurred_at_local' => $localTime,
                    'method' => ChecadorPresentationFormatter::captureMethodLabel((string) ($row->metodo_captura ?? '')),
                    'processing_status' => ChecadorPresentationFormatter::processingStatusLabel($row->processing_status ?? null),
                ];
            }
            return ['available' => true, 'items' => $items];
        } catch (Throwable) {
            return ['available' => false, 'items' => []];
        }
    }

    /** Check preparation independently from the strict capture command gate. */
    private function captureReadiness(array $context, array $schedule): array
    {
        $requirements = [];
        if (($context['authorization_state'] ?? '') !== 'CURRENT') {
            $requirements[] = ['code' => 'authorization', 'label' => match ((string) ($context['authorization_state'] ?? '')) {
                'SCHEDULED' => 'La autorización aún no entra en vigor.',
                'EXPIRED' => 'La autorización venció.',
                'REVOKED' => 'La autorización fue revocada.',
                default => 'Falta una autorización remota vigente.',
            }];
        }
        if (($schedule['status'] ?? '') !== 'assigned') {
            $requirements[] = ['code' => 'schedule', 'label' => match ((string) ($schedule['status'] ?? '')) {
                'rest' => 'Hoy está programado como descanso; la captura no está habilitada.',
                'unverified' => 'La adscripción del horario requiere verificación.',
                default => 'Falta un horario laboral M03 vigente para hoy.',
            }];
        }
        if (($context['telegram_state'] ?? '') !== 'VERIFIED') {
            $requirements[] = ['code' => 'telegram', 'label' => match ((string) ($context['telegram_state'] ?? '')) {
                'NOT_LINKED' => 'Vincula y verifica Telegram desde Perfil.',
                'AMBIGUOUS' => 'La vinculación de Telegram está compartida; Perfil debe quedar asociado a un solo usuario.',
                'UNAVAILABLE' => 'No se pudo verificar Telegram.',
                default => 'Verifica la vinculación de Telegram desde Perfil.',
            }];
        }
        if (!ChecadorPortalCaptureClient::enabled()) {
            $requirements[] = ['code' => 'environment', 'label' => 'La captura remota no está disponible en este entorno.'];
        }
        if (($context['physical_station_id'] ?? null) === null) {
            $requirements[] = ['code' => 'station', 'label' => 'La localidad no tiene una estación de captura activa confirmada.'];
        }
        return ['ready' => $requirements === [], 'requirements' => $requirements];
    }

    private function remoteAuthorizationState(int $identityId, int $workplaceId, string $now): string
    {
        try {
            $rows = Capsule::connection('default')->table(self::AUTH_TABLE)
                ->where('identity_id', $identityId)->where('workplace_id', $workplaceId)
                ->where('permission_key', ChecadorV2PermissionService::REMOTE_ATTENDANCE_MANAGE)
                ->orderByDesc('id')->limit(20)->get(['estado', 'valido_desde_utc', 'valido_hasta_utc']);
            $current = $rows->filter(static fn(object $row): bool =>
                (string) $row->estado === 'ACTIVE'
                && (string) $row->valido_desde_utc <= $now
                && ($row->valido_hasta_utc === null || (string) $row->valido_hasta_utc > $now));
            if ($current->count() === 1) return 'CURRENT';
            if ($current->count() > 1) return 'AMBIGUOUS';
            $latest = $rows->first();
            if ($latest === null) return 'NONE';
            if ((string) $latest->estado === 'REVOKED') return 'REVOKED';
            if ((string) $latest->estado === 'ACTIVE' && (string) $latest->valido_desde_utc > $now) return 'SCHEDULED';
            if ((string) $latest->estado === 'ACTIVE' && $latest->valido_hasta_utc !== null
                && (string) $latest->valido_hasta_utc <= $now) return 'EXPIRED';
            return 'NONE';
        } catch (Throwable) {
            return 'UNAVAILABLE';
        }
    }

    private function telegramState(int $userId, ?TokenTelegram $verified): string
    {
        if ($verified !== null) return 'VERIFIED';
        try {
            $latest = TokenTelegram::query()->where('id_usuario', $userId)->orderByDesc('id')->first(['estatus', 'chat_id']);
            if ($latest === null) return 'NOT_LINKED';
            if ((int) $latest->estatus !== 1 || (int) $latest->chat_id < 1) return 'UNVERIFIED';
            $shared = TokenTelegram::query()->verified()->where('chat_id', (int) $latest->chat_id)->count();
            return $shared > 1 ? 'AMBIGUOUS' : 'UNVERIFIED';
        } catch (Throwable) {
            return 'UNAVAILABLE';
        }
    }

    /** Food breaks are labelled as meal only when immutable M04 audit metadata confirms that meaning. */
    private function verifiedMealBreak(int $templateId, int $workplaceId, array $segments): ?array
    {
        if ($templateId < 1 || $workplaceId < 1) return null;
        $breaks = array_values(array_filter($segments, static fn(array $segment): bool =>
            strtoupper((string) ($segment['tipo_segmento'] ?? '')) === 'BREAK'));
        if (count($breaks) !== 1) return null;
        try {
            $audit = Capsule::connection('default')->table('op_rh_v2_turnos_audit_log')
                ->where('entity_type', 'TEMPLATE')->where('entity_id', $templateId)->where('id_estacion', $workplaceId)
                ->orderByDesc('id')->first(['detalle_json']);
            $detail = is_object($audit) ? json_decode((string) ($audit->detalle_json ?? ''), true) : null;
            $metadata = is_array($detail) ? ($detail['source_metadata'] ?? null) : null;
            $break = $breaks[0];
            if (!is_array($metadata) || ($metadata['purpose'] ?? '') !== 'REMOTE_ATTENDANCE_SCHEDULE'
                || (int) ($metadata['meal_segment_ordinal'] ?? 0) !== (int) ($break['ordinal'] ?? -1)) return null;
            return ['ordinal' => (int) $break['ordinal'], 'start' => substr((string) ($break['hora_inicio_local'] ?? ''), 0, 5),
                'end' => substr((string) ($break['hora_fin_local'] ?? ''), 0, 5)];
        } catch (Throwable) {
            return null;
        }
    }

    private static function resolveTimezone(int $workplaceId, DateTimeImmutable $nowUtc): ?string
    {
        try {
            $rows = Capsule::connection('default')->table('op_rh_v2_localidades_zonas_horarias')
                ->where('id_localidad', $workplaceId)->get(['timezone_iana', 'valido_desde', 'valido_hasta']);
            $matches = [];
            $read = new ChecadorWeeklyScheduleSqlReadService();
            foreach ($rows as $row) {
                $zone = (string) ($row->timezone_iana ?? '');
                if (!ChecadorOperationalPeriod::isIanaTimezone($zone)) continue;
                $date = $nowUtc->setTimezone(new DateTimeZone($zone))->format('Y-m-d');
                if ((string) $row->valido_desde > $date || ($row->valido_hasta !== null && $date >= (string) $row->valido_hasta)) continue;
                if ($read->timezoneForDate($workplaceId, $date) === $zone) $matches[$zone] = true;
            }
            return count($matches) === 1 ? (string) array_key_first($matches) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function parseUtc(string $value): ?DateTimeImmutable
    {
        if (preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?\z/D', $value) !== 1) return null;
        try { return new DateTimeImmutable($value, new DateTimeZone('UTC')); } catch (Throwable) { return null; }
    }

    private static function isUuid(string $value): bool
    {
        return preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/iD', $value) === 1;
    }

    private static function failure(string $code): array
    {
        return ['ok' => false, 'code' => $code];
    }
}
