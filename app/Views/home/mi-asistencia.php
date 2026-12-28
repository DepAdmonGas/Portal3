<?php

declare(strict_types=1);

$esc = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$localDate = (string) ($localDate ?? '');
$workplaceName = (string) ($workplaceName ?? '');
$timezone = (string) ($timezone ?? '');
$localDateTime = (string) ($localDateTime ?? '');
$telegramState = (string) ($telegramState ?? 'UNAVAILABLE');
$authorizationState = (string) ($authorizationState ?? 'NONE');
$authorizationValidFromLocal = trim((string) ($authorizationValidFromLocal ?? $authorization_valid_from_local ?? ''));
$pendingRequirements = is_array($pendingRequirements ?? null) ? $pendingRequirements : [];
$captureEnabled = !empty($captureEnabled);
$canCapture = !empty($canCapture);
$schedule = is_array($schedule ?? null) ? $schedule : [];
$weekSchedule = is_array($weekSchedule ?? ($week_schedule ?? ($schedule['week_schedule'] ?? null)))
    ? ($weekSchedule ?? $week_schedule ?? $schedule['week_schedule'])
    : [];
$nextScheduleStartDate = trim((string) ($nextScheduleStartDate ?? $next_schedule_start_date ?? ($schedule['next_schedule_start_date'] ?? '')));
$latestMark = is_array($latestMark ?? null) ? $latestMark : null;
$history = is_array($history ?? null) ? $history : [];
$todayMarks = is_array($todayMarks ?? null) ? $todayMarks : [];
$historyAvailable = !empty($historyAvailable);
$workerName = trim((string) ($workerName ?? ''));
$serverNowUtc = (string) ($serverNowUtc ?? '');
$csrfToken = (string) ($csrfToken ?? '');
$baseUrl = (string) ($baseUrl ?? '/mi-asistencia');
$scheduleStatus = (string) ($schedule['status'] ?? '');
$methodLabel = static fn(mixed $method): string => \App\Services\ChecadorPresentationFormatter::captureMethodLabel($method);

// Iniciales discretas del empleado (sin codificar nombres)
$workerInitials = 'EM';
if ($workerName !== '') {
    $parts = preg_split('/\s+/u', $workerName, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (count($parts) >= 2) {
        $workerInitials = mb_strtoupper(mb_substr($parts[0], 0, 1, 'UTF-8') . mb_substr($parts[1], 0, 1, 'UTF-8'), 'UTF-8');
    } elseif (count($parts) === 1) {
        $workerInitials = mb_strtoupper(mb_substr($parts[0], 0, 2, 'UTF-8'), 'UTF-8');
    }
}

// Formateo natural de fechas en español de México
$formatSpanishDate = static function (string $isoDate, bool $includeYear = true): string {
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', trim($isoDate), $m) !== 1) {
        return trim($isoDate);
    }
    try {
        $dt = new DateTimeImmutable($m[1] . '-' . $m[2] . '-' . $m[3]);
    } catch (Throwable) {
        return trim($isoDate);
    }
    $days = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];
    $months = [
        1 => 'enero', 2 => 'febrero', 3 => 'marzo', 4 => 'abril',
        5 => 'mayo', 6 => 'junio', 7 => 'julio', 8 => 'agosto',
        9 => 'septiembre', 10 => 'octubre', 11 => 'noviembre', 12 => 'diciembre',
    ];
    $dayName = $days[(int) $dt->format('w')] ?? '';
    $monthName = $months[(int) $dt->format('n')] ?? '';
    $dayNum = (int) $dt->format('j');
    return $includeYear
        ? sprintf('%s, %d de %s de %s', $dayName, $dayNum, $monthName, $dt->format('Y'))
        : sprintf('%s %d de %s', mb_strtolower($dayName, 'UTF-8'), $dayNum, $monthName);
};

$formatTime12h = static function (string $hhmm): string {
    $clean = substr(trim($hhmm), 0, 5);
    if (preg_match('/^(\d{2}):(\d{2})$/', $clean, $m) !== 1) {
        return $clean;
    }
    $hour = (int) $m[1];
    $minute = $m[2];
    $period = $hour >= 12 ? 'PM' : 'AM';
    $hour12 = $hour % 12;
    if ($hour12 === 0) {
        $hour12 = 12;
    }
    return sprintf('%02d:%s %s', $hour12, $minute, $period);
};

$timeToMinutes = static function (string $hhmm): ?int {
    $clean = substr(trim($hhmm), 0, 5);
    if (preg_match('/^(\d{2}):(\d{2})$/', $clean, $m) !== 1) {
        return null;
    }
    return ((int) $m[1]) * 60 + (int) $m[2];
};

$formatDurationCompact = static function (int $minutes): string {
    if ($minutes <= 0) {
        return '';
    }
    $h = intdiv($minutes, 60);
    $m = $minutes % 60;
    if ($h > 0 && $m > 0) {
        return $h . ' h ' . $m . ' min';
    }
    return $h > 0 ? ($h . ' h') : ($m . ' min');
};

$initialDateFull = $localDate !== '' ? $formatSpanishDate($localDate, true) : '';
$initialClockHM = strlen($localDateTime) >= 16 ? substr($localDateTime, 11, 5) : '--:--';
$initialClockFallback = strlen($localDateTime) >= 16
    ? substr($localDateTime, 8, 2) . '/' . substr($localDateTime, 5, 2) . '/' . substr($localDateTime, 0, 4) . ' · ' . substr($localDateTime, 11, 5)
    : '';
$authValidFromFormatted = $authorizationValidFromLocal !== '' ? $formatSpanishDate($authorizationValidFromLocal, false) : '';
$nextScheduleFormatted = $nextScheduleStartDate !== '' ? $formatSpanishDate($nextScheduleStartDate, false) : '';

$telegramPending = in_array($telegramState, ['NOT_LINKED', 'UNVERIFIED', 'AMBIGUOUS'], true);

// Estado único unificado (sin acumular múltiples badges amarillos)
if ($canCapture) {
    $heroStatusTone = 'ready';
    $heroStatusText = 'Elegible; la disponibilidad se verifica al iniciar';
} elseif ($scheduleStatus === 'rest' && $authorizationState === 'CURRENT' && $telegramState === 'VERIFIED') {
    $heroStatusTone = 'rest';
    $heroStatusText = 'Día de descanso programado';
} elseif (!$captureEnabled) {
    $heroStatusTone = 'muted';
    $heroStatusText = 'Servicio temporalmente no disponible';
} elseif ($authorizationState === 'REVOKED') {
    $heroStatusTone = 'danger';
    $heroStatusText = 'Autorización revocada';
} elseif ($authorizationState === 'EXPIRED') {
    $heroStatusTone = 'muted';
    $heroStatusText = 'Autorización vencida';
} elseif ($authorizationState === 'SCHEDULED') {
    $heroStatusTone = 'pending';
    $heroStatusText = $authValidFromFormatted !== ''
        ? 'Disponible a partir del ' . $authValidFromFormatted
        : 'Autorización programada';
} else {
    $heroStatusTone = 'pending';
    $heroStatusText = 'Configuración pendiente';
}

// Traducción natural de requisitos pendientes (sin jerga técnica como M03/OTP/HMAC)
$displayRequirements = [];
if (!$canCapture) {
    if ($workplaceName !== '') {
        $displayRequirements[] = [
            'done' => true,
            'icon' => 'ti-circle-check',
            'tone' => 'bg-success-subtle text-success',
            'text' => 'Cuenta laboral vinculada en ' . $workplaceName . '.',
            'action_label' => null,
            'action_href' => null,
        ];
    }

    $seenCodes = [];
    foreach ($pendingRequirements as $req) {
        if (!is_array($req)) {
            continue;
        }
        $code = (string) ($req['code'] ?? '');
        $seenCodes[$code] = true;
        if ($code === 'telegram') {
            $text = match ($telegramState) {
                'AMBIGUOUS' => 'Tu cuenta de Telegram aparece asociada a más de un usuario. Revísala en Perfil.',
                'UNAVAILABLE' => 'No fue posible validar tu cuenta de Telegram en este momento.',
                default => 'Verifica tu Telegram en Perfil para recibir los códigos de asistencia.',
            };
            $displayRequirements[] = [
                'done' => false,
                'icon' => 'ti-brand-telegram',
                'tone' => 'bg-warning-subtle text-warning',
                'text' => $text,
                'action_label' => null,
                'action_href' => null,
            ];
        } elseif ($code === 'authorization') {
            $text = match ($authorizationState) {
                'SCHEDULED' => $authValidFromFormatted !== ''
                    ? 'Podrás registrar tu asistencia a partir del ' . $authValidFromFormatted . '.'
                    : 'Tu autorización está programada y aún no entra en vigor.',
                'EXPIRED' => 'Tu autorización de asistencia remota venció.',
                'REVOKED' => 'Tu autorización de asistencia remota fue revocada.',
                default => 'Tu autorización de asistencia remota está pendiente de habilitar.',
            };
            $displayRequirements[] = [
                'done' => false,
                'icon' => $authorizationState === 'SCHEDULED' ? 'ti-calendar-event' : 'ti-shield-exclamation',
                'tone' => $authorizationState === 'SCHEDULED' ? 'bg-primary-subtle text-primary' : 'bg-warning-subtle text-warning',
                'text' => $text,
                'action_label' => null,
                'action_href' => null,
            ];
        } elseif ($code === 'schedule') {
            $text = match ($scheduleStatus) {
                'rest' => 'Hoy es tu día de descanso programado.',
                'unverified' => 'Tu adscripción laboral para hoy requiere verificación.',
                default => $nextScheduleFormatted !== ''
                    ? 'Tu horario comienza el ' . $nextScheduleFormatted . '.'
                    : 'Tu horario para hoy todavía no está asignado o aún no entra en vigor.',
            };
            $displayRequirements[] = [
                'done' => false,
                'icon' => $scheduleStatus === 'rest' ? 'ti-sun-high' : 'ti-calendar-clock',
                'tone' => $scheduleStatus === 'rest' ? 'bg-info-subtle text-info' : 'bg-primary-subtle text-primary',
                'text' => $text,
                'action_label' => null,
                'action_href' => null,
            ];
        } elseif ($code === 'environment') {
            $displayRequirements[] = [
                'done' => false,
                'icon' => 'ti-cloud-off',
                'tone' => 'bg-secondary-subtle text-secondary',
                'text' => 'El registro de asistencia remota no está habilitado en este entorno por el momento.',
                'action_label' => null,
                'action_href' => null,
            ];
        } elseif ($code === 'station') {
            $displayRequirements[] = [
                'done' => false,
                'icon' => 'ti-map-pin-off',
                'tone' => 'bg-warning-subtle text-warning',
                'text' => 'Tu localidad todavía no cuenta con un punto de captura activo confirmado.',
                'action_label' => null,
                'action_href' => null,
            ];
        }
    }

    if ($telegramState === 'VERIFIED' && empty($seenCodes['telegram'])) {
        $displayRequirements[] = [
            'done' => true,
            'icon' => 'ti-brand-telegram',
            'tone' => 'bg-success-subtle text-success',
            'text' => 'Telegram verificado y listo para recibir códigos.',
            'action_label' => null,
            'action_href' => null,
        ];
    }
}

$pendingCount = count(array_filter($displayRequirements, static fn(array $r): bool => empty($r['done'])));
$showRequirementsCard = !$canCapture
    && !($scheduleStatus === 'rest' && $authorizationState === 'CURRENT' && $telegramState === 'VERIFIED' && $captureEnabled);

// Construcción visual real de segmentos del horario laboral de hoy
$segments = is_array($schedule['segments'] ?? null) ? $schedule['segments'] : [];
$mealInfo = is_array($schedule['meal'] ?? null) ? $schedule['meal'] : null;
$visualSegments = [];
$milestones = [];
$totalWorkMinutes = 0;
$totalBreakMinutes = 0;
$firstStartLabel = '';
$lastEndLabel = '';

if ($scheduleStatus === 'assigned' && $segments !== []) {
    $workSegments = array_values(array_filter($segments, static fn(array $seg): bool =>
        strtoupper((string) ($seg['tipo_segmento'] ?? '')) === 'WORK'));
    if ($workSegments !== []) {
        $firstStartLabel = $formatTime12h((string) ($workSegments[0]['hora_inicio_local'] ?? ''));
        $lastEndLabel = $formatTime12h((string) ($workSegments[array_key_last($workSegments)]['hora_fin_local'] ?? ''));
    }

    foreach ($segments as $seg) {
        $segStart = substr((string) ($seg['hora_inicio_local'] ?? ''), 0, 5);
        $segEnd = substr((string) ($seg['hora_fin_local'] ?? ''), 0, 5);
        $startMin = $timeToMinutes($segStart);
        $endMin = $timeToMinutes($segEnd);
        if ($startMin === null || $endMin === null) {
            continue;
        }
        $duration = $endMin >= $startMin ? ($endMin - $startMin) : ((1440 - $startMin) + $endMin);
        if ($duration <= 0) {
            $duration = 60;
        }
        $isBreak = strtoupper((string) ($seg['tipo_segmento'] ?? '')) === 'BREAK';
        $isMeal = $isBreak && $mealInfo !== null && (int) ($seg['ordinal'] ?? 0) === (int) ($mealInfo['ordinal'] ?? -1);
        if ($isBreak) {
            $totalBreakMinutes += $duration;
        } else {
            $totalWorkMinutes += $duration;
        }
        $visualSegments[] = [
            'is_break' => $isBreak,
            'is_meal' => $isMeal,
            'duration' => $duration,
            'start' => $formatTime12h($segStart),
            'end' => $formatTime12h($segEnd),
        ];
    }

    if ($firstStartLabel !== '') {
        $milestones[] = ['label' => 'Entrada', 'time' => $firstStartLabel, 'meal' => false];
    }
    foreach ($visualSegments as $vseg) {
        if ($vseg['is_break']) {
            $milestones[] = [
                'label' => $vseg['is_meal'] ? 'Salida a comer' : 'Inicio pausa',
                'time' => $vseg['start'],
                'meal' => true,
            ];
            $milestones[] = [
                'label' => $vseg['is_meal'] ? 'Regreso comida' : 'Fin pausa',
                'time' => $vseg['end'],
                'meal' => true,
            ];
        }
    }
    if ($lastEndLabel !== '') {
        $milestones[] = ['label' => 'Salida', 'time' => $lastEndLabel, 'meal' => false];
    }
}

$scheduleHeaderBadgeText = 'Pendiente';
$scheduleHeaderBadgeTone = 'bg-secondary text-white';
if ($scheduleStatus === 'assigned') {
    $parts = [];
    if ($totalWorkMinutes > 0) {
        $parts[] = $formatDurationCompact($totalWorkMinutes) . ' laborales';
    }
    if ($totalBreakMinutes > 0) {
        $parts[] = $formatDurationCompact($totalBreakMinutes) . ($mealInfo !== null ? ' comida' : ' pausa');
    }
    $scheduleHeaderBadgeText = $parts !== [] ? implode(' · ', $parts) : (string) ($schedule['label'] ?? 'Asignado');
    $scheduleHeaderBadgeTone = 'bg-primary text-white';
} elseif ($scheduleStatus === 'rest') {
    $scheduleHeaderBadgeText = 'Descanso';
    $scheduleHeaderBadgeTone = 'bg-info text-white';
} elseif ($nextScheduleFormatted !== '') {
    $scheduleHeaderBadgeText = 'Próximo horario';
    $scheduleHeaderBadgeTone = 'bg-info text-white';
} elseif ($scheduleStatus === 'unassigned') {
    $scheduleHeaderBadgeText = 'Sin vigencia hoy';
    $scheduleHeaderBadgeTone = 'bg-warning text-dark';
}

$statusBadgeTone = static function (mixed $statusLabel): string {
    $norm = mb_strtolower(trim((string) $statusLabel), 'UTF-8');
    if (str_contains($norm, 'procesad') || str_contains($norm, 'confirmad') || str_contains($norm, 'aplicad')) {
        return 'bg-success text-white';
    }
    if (str_contains($norm, 'rechaz') || str_contains($norm, 'error')) {
        return 'bg-danger text-white';
    }
    return 'bg-info text-white';
};
?>

<div id="employee-remote-attendance" class="mt-2 mb-5"
     data-base-url="<?= $esc($baseUrl) ?>"
     data-csrf-token="<?= $esc($csrfToken) ?>"
     data-server-now-utc="<?= $esc($serverNowUtc) ?>"
     data-timezone="<?= $esc($timezone) ?>"
     data-can-capture="<?= $canCapture ? '1' : '0' ?>">

    <!-- 1. TARJETA PROTAGONISTA: RELOJ CHECADOR + ACCIÓN PRINCIPAL -->
    <section class="ma-hero-card mb-3" aria-label="Reloj checador y registro de asistencia">
        <div class="ma-hero-main p-3 p-md-4">
            <div class="ma-identity-bar">
                <div class="d-flex align-items-center gap-2">
                    <span class="ma-avatar-initials" aria-hidden="true"><?= $esc($workerInitials) ?></span>
                    <div>
                        <div class="fw-semibold text-body-emphasis lh-sm">
                            <?= $esc($workerName !== '' ? $workerName : 'Colaborador') ?>
                        </div>
                        <div class="small text-muted d-flex align-items-center gap-1">
                            <i class="ti ti-map-pin" aria-hidden="true"></i>
                            <span><?= $esc($workplaceName !== '' ? $workplaceName : 'Localidad asignada') ?></span>
                        </div>
                    </div>
                </div>

                <div class="d-flex flex-wrap align-items-center gap-2">
                    <?php if ($telegramState === 'VERIFIED'): ?>
                        <span class="ma-telegram-chip ma-telegram-chip--verified">
                            <i class="ti ti-brand-telegram fs-5" aria-hidden="true"></i>Telegram verificado
                        </span>
                    <?php elseif ($telegramPending): ?>
                        <span class="ma-telegram-chip ma-telegram-chip--pending">
                            <i class="ti ti-brand-telegram fs-5" aria-hidden="true"></i>Telegram sin verificar
                        </span>
                    <?php else: ?>
                        <span class="ma-telegram-chip">
                            <i class="ti ti-brand-telegram fs-5" aria-hidden="true"></i>Telegram no disponible
                        </span>
                    <?php endif; ?>
                </div>
            </div>

            <div class="row g-3 g-lg-4 align-items-center">
                <div class="col-12 col-lg-7">
                    <div class="mb-2">
                        <span class="ma-status-pill ma-status-pill--<?= $esc($heroStatusTone) ?>">
                            <span class="ma-status-dot" aria-hidden="true"></span>
                            <span><?= $esc($heroStatusText) ?></span>
                        </span>
                    </div>

                    <div class="ma-clock-readout" aria-live="off">
                        <span id="employee-local-clock-hm"><?= $esc($initialClockHM) ?></span><span class="ma-clock-seconds" id="employee-local-clock-sec">:00</span>
                    </div>
                    <span id="employee-local-clock" class="visually-hidden"><?= $esc($initialClockFallback) ?></span>

                    <?php if ($initialDateFull !== ''): ?>
                        <div class="ma-clock-date mt-1" id="ma-local-date-full"><?= $esc($initialDateFull) ?></div>
                    <?php endif; ?>
                    <div class="ma-clock-tz mt-1 d-flex align-items-center gap-1">
                        <i class="ti ti-world" aria-hidden="true"></i>
                        <span>Hora local de la localidad · Reloj informativo</span>
                    </div>
                </div>

                <div class="col-12 col-lg-5">
                    <div class="ma-cta-panel">
                        <?php if ($canCapture): ?>
                            <div class="d-grid">
                                <button type="button"
                                        class="btn btn-primary btn-lg ma-primary-cta d-inline-flex align-items-center justify-content-center gap-2"
                                        id="employee-capture-start">
                                    <i class="ti ti-clock-check fs-6" aria-hidden="true"></i>
                                    <span>Registrar asistencia</span>
                                </button>
                            </div>
                            <div class="small text-muted text-center mt-2 mb-0">
                                <i class="ti ti-brand-telegram text-primary me-1" aria-hidden="true"></i>Recibirás un código de 8 dígitos en tu Telegram vinculado.
                            </div>
                        <?php elseif ($telegramPending): ?>
                            <div class="d-grid gap-2">
                                <a href="/perfil"
                                   class="btn btn-primary btn-lg ma-primary-cta d-inline-flex align-items-center justify-content-center gap-2">
                                    <i class="ti ti-brand-telegram fs-6" aria-hidden="true"></i>
                                    <span>Revisar Telegram en Perfil</span>
                                </a>
                                <button type="button" class="btn btn-light btn-sm text-muted" disabled>
                                    <i class="ti ti-lock me-1" aria-hidden="true"></i>
                                    <?= $authorizationState === 'SCHEDULED' && $authValidFromFormatted !== ''
                                        ? 'Registrar asistencia · Disponible el ' . $esc($authValidFromFormatted)
                                        : 'Registrar asistencia · Pendiente de habilitar' ?>
                                </button>
                            </div>
                            <div class="small text-muted text-center mt-2 mb-0">
                                Completa la verificación de Telegram en tu Perfil para recibir códigos de confirmación.
                            </div>
                        <?php elseif ($scheduleStatus === 'rest'): ?>
                            <div class="d-flex align-items-center gap-3">
                                <span class="ma-empty-icon bg-info-subtle text-info" aria-hidden="true">
                                    <i class="ti ti-sun-high"></i>
                                </span>
                                <div>
                                    <div class="fw-semibold text-body-emphasis">Hoy es tu día de descanso</div>
                                    <div class="small text-muted">
                                        <?= $nextScheduleFormatted !== ''
                                            ? 'Tu siguiente jornada programada comienza el ' . $esc($nextScheduleFormatted) . '.'
                                            : 'Hoy no corresponde registrar asistencia.' ?>
                                    </div>
                                </div>
                            </div>
                        <?php elseif ($authorizationState === 'SCHEDULED'): ?>
                            <div class="d-flex align-items-center gap-3">
                                <span class="ma-empty-icon" aria-hidden="true">
                                    <i class="ti ti-calendar-event"></i>
                                </span>
                                <div>
                                    <div class="fw-semibold text-body-emphasis">Autorización programada</div>
                                    <div class="small text-muted">
                                        <?= $authValidFromFormatted !== ''
                                            ? 'Podrás registrar tu asistencia a partir del ' . $esc($authValidFromFormatted) . '.'
                                            : 'Tu autorización remota aún no entra en vigor.' ?>
                                    </div>
                                </div>
                            </div>
                        <?php else: ?>
                            <div class="d-grid gap-2">
                                <button type="button" class="btn btn-secondary btn-lg ma-primary-cta" disabled>
                                    <i class="ti ti-lock me-1" aria-hidden="true"></i>Registrar asistencia
                                </button>
                            </div>
                            <div class="small text-muted text-center mt-2 mb-0">
                                El botón se habilitará automáticamente cuando se completen los requisitos vigentes.
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Franja integrada de última marcación -->
        <div class="ma-hero-footer d-flex flex-wrap align-items-center justify-content-between gap-2" id="employee-latest-mark">
            <?php if ($latestMark !== null): ?>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span class="text-muted">
                        <i class="ti ti-history me-1 text-primary" aria-hidden="true"></i>Última marcación:
                    </span>
                    <span class="fw-semibold text-body-emphasis"><?= $esc($latestMark['occurred_at_local'] ?? 'Hora local no disponible') ?></span>
                    <span class="text-muted">· <?= $esc($methodLabel($latestMark['method'] ?? '')) ?></span>
                </div>
                <span class="badge rounded-pill <?= $esc($statusBadgeTone($latestMark['processing_status'] ?? '')) ?>">
                    <?= $esc($latestMark['processing_status'] ?? 'Estado no disponible') ?>
                </span>
            <?php else: ?>
                <div class="d-flex align-items-center gap-2 text-muted">
                    <i class="ti ti-clock-off text-primary" aria-hidden="true"></i>
                    <span>Última marcación: aún no tienes registros recientes.</span>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- 2. REQUISITOS PENDIENTES COMPACTOS (Solo cuando aplica) -->
    <?php if ($showRequirementsCard): ?>
        <section class="ma-requirements-card p-3 mb-3" role="status" aria-live="polite" aria-label="Requisitos para registrar asistencia">
            <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                <div class="fw-semibold small text-body-emphasis">Configuración pendiente para registrar asistencia</div>
                <?php if ($pendingCount > 0): ?>
                    <span class="badge rounded-pill bg-warning text-dark">
                        <?= $pendingCount ?> <?= $pendingCount === 1 ? 'pendiente' : 'pendientes' ?>
                    </span>
                <?php endif; ?>
            </div>
            <?php if ($displayRequirements !== []): ?>
                <div>
                    <?php foreach ($displayRequirements as $item): ?>
                        <div class="ma-req-item">
                            <span class="ma-req-icon <?= $esc($item['tone']) ?>" aria-hidden="true">
                                <i class="ti <?= $esc($item['icon']) ?>"></i>
                            </span>
                            <span class="small flex-grow-1 <?= !empty($item['done']) ? 'text-muted' : 'fw-medium text-body-emphasis' ?>">
                                <?= $esc($item['text']) ?>
                            </span>
                            <?php if (!empty($item['action_label']) && !empty($item['action_href'])): ?>
                                <a href="<?= $esc($item['action_href']) ?>" class="btn btn-sm btn-outline-primary flex-shrink-0">
                                    <?= $esc($item['action_label']) ?>
                                </a>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p class="small text-muted mb-0">No fue posible confirmar el estado actual. Actualiza la página o consulta con Sistemas.</p>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <!-- Mensajes dinámicos del flujo de captura -->
    <div id="employee-capture-message" class="alert d-none text-body mb-3" role="status" aria-live="polite"></div>

    <!-- 3. WORKSPACE EQUILIBRADO: HORARIO LABORAL + MARCACIONES DE HOY -->
    <div class="row g-3 mb-3">
        <!-- Horario laboral -->
        <div class="col-12 col-lg-7 d-flex align-items-stretch">
            <div class="card w-100 mb-0">
                <div class="card-body p-3 p-md-4 d-flex flex-column">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                        <div>
                            <h5 class="card-title fw-semibold mb-0">Horario laboral de hoy</h5>
                            <p class="small text-muted mb-0">
                                <?= $scheduleStatus === 'assigned'
                                    ? 'Jornada programada (referencial)'
                                    : ($scheduleStatus === 'rest' ? 'Descanso semanal' : 'Disponibilidad de turno') ?>
                            </p>
                        </div>
                        <span class="badge rounded-pill <?= $esc($scheduleHeaderBadgeTone) ?>">
                            <?= $esc($scheduleHeaderBadgeText) ?>
                        </span>
                    </div>

                    <div class="mb-2">
                        <?php if ($scheduleStatus === 'assigned' && $visualSegments !== []): ?>
                            <div class="d-flex justify-content-between small text-muted mb-1">
                                <span><?= $esc($firstStartLabel) ?></span>
                                <?php if ($totalBreakMinutes > 0): ?>
                                    <span><?= $mealInfo !== null ? 'Comida' : 'Pausa' ?> · <?= $esc($formatDurationCompact($totalBreakMinutes)) ?></span>
                                <?php endif; ?>
                                <span><?= $esc($lastEndLabel) ?></span>
                            </div>
                            <div class="ma-shift-track" role="img" aria-label="<?= $esc((string) ($schedule['description'] ?? ($schedule['label'] ?? 'Horario programado'))) ?>">
                                <?php foreach ($visualSegments as $vseg): ?>
                                    <div class="ma-shift-seg <?= $vseg['is_break'] ? 'ma-shift-seg--meal' : 'ma-shift-seg--work' ?>"
                                         style="flex: <?= (int) $vseg['duration'] ?>;"></div>
                                <?php endforeach; ?>
                            </div>
                            <?php if ($milestones !== []): ?>
                                <div class="ma-shift-milestones">
                                    <?php foreach ($milestones as $ms): ?>
                                        <div class="ma-milestone <?= !empty($ms['meal']) ? 'ma-milestone--meal' : '' ?>">
                                            <div class="ma-milestone-label"><?= $esc($ms['label']) ?></div>
                                            <div class="ma-milestone-time"><?= $esc($ms['time']) ?></div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        <?php elseif ($scheduleStatus === 'assigned'): ?>
                            <div class="ma-empty-compact">
                                <span class="ma-empty-icon" aria-hidden="true"><i class="ti ti-clock"></i></span>
                                <div>
                                    <div class="fw-semibold text-body-emphasis"><?= $esc($schedule['label'] ?? 'Horario asignado') ?></div>
                                    <?php if (!empty($schedule['description'])): ?>
                                        <div class="small text-muted mt-1"><?= $esc($schedule['description']) ?></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php elseif ($scheduleStatus === 'rest'): ?>
                            <div class="ma-rest-panel">
                                <span class="ma-empty-icon bg-info text-white" aria-hidden="true">
                                    <i class="ti ti-calendar-smile"></i>
                                </span>
                                <div>
                                    <div class="fw-semibold text-body-emphasis">Hoy es tu día de descanso</div>
                                    <div class="small text-muted mt-1">
                                        <?= $nextScheduleFormatted !== ''
                                            ? 'Tu próxima jornada programada inicia el ' . $esc($nextScheduleFormatted) . '.'
                                            : 'Disfruta tu descanso semanal.' ?>
                                    </div>
                                </div>
                            </div>
                        <?php else: ?>
                            <div class="ma-empty-compact">
                                <span class="ma-empty-icon" aria-hidden="true"><i class="ti ti-calendar-clock"></i></span>
                                <div>
                                    <div class="fw-semibold text-body-emphasis">
                                        <?= $nextScheduleFormatted !== ''
                                            ? 'Tu horario comienza el ' . $esc($nextScheduleFormatted) . '.'
                                            : ($scheduleStatus === 'unverified'
                                                ? 'Tu adscripción laboral para hoy requiere verificación.'
                                                : 'Tu horario para hoy aún no entra en vigor o está pendiente de asignación.') ?>
                                    </div>
                                    <?php if ($authorizationState === 'SCHEDULED' && $authValidFromFormatted !== ''): ?>
                                        <div class="small text-muted mt-1">
                                            Autorización vigente a partir del <?= $esc($authValidFromFormatted) ?>.
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php if ($weekSchedule !== []): ?>
                        <div class="mt-auto pt-3 border-top">
                            <div class="d-flex align-items-center justify-content-between mb-2">
                                <span class="small fw-semibold text-body-emphasis">Semana actual</span>
                            </div>
                            <div class="ma-week-grid">
                                <?php foreach ($weekSchedule as $day): ?>
                                    <?php
                                    if (!is_array($day)) {
                                        continue;
                                    }
                                    $isToday = !empty($day['is_today']) || (($day['date'] ?? '') === $localDate);
                                    $isRest = ($day['status'] ?? '') === 'rest';
                                    $dayLabel = (string) ($day['short_label'] ?? $day['label'] ?? '');
                                    $dayHours = $isRest ? 'Descanso' : (string) ($day['compact_label'] ?? $day['label_hours'] ?? ($day['status'] === 'assigned' ? 'Laboral' : '—'));
                                    ?>
                                    <div class="ma-week-day <?= $isToday ? 'ma-week-day--today' : ($isRest ? 'ma-week-day--rest' : '') ?>">
                                        <div class="ma-week-day-name"><?= $esc($dayLabel) ?></div>
                                        <div class="ma-week-day-hours"><?= $esc($dayHours) ?></div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php elseif ($timezone !== ''): ?>
                        <div class="mt-auto pt-3 border-top small text-muted d-flex align-items-center gap-1">
                            <i class="ti ti-clock" aria-hidden="true"></i>
                            <span>Los horarios corresponden a la hora local de tu localidad.</span>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Marcaciones de hoy -->
        <div class="col-12 col-lg-5 d-flex align-items-stretch">
            <div class="card w-100 mb-0">
                <div class="card-body p-3 p-md-4 d-flex flex-column">
                    <div class="d-flex align-items-center justify-content-between gap-2 mb-3">
                        <div>
                            <h5 class="card-title fw-semibold mb-0">Marcaciones de hoy</h5>
                            <p class="small text-muted mb-0">Registros confirmados del día</p>
                        </div>
                        <span id="employee-today-mark-count" class="badge rounded-pill bg-primary text-white">
                            <?= count($todayMarks) ?>
                        </span>
                    </div>

                    <div id="employee-today-marks" class="flex-grow-1 d-flex flex-column justify-content-center">
                        <?php if ($todayMarks === []): ?>
                            <div class="ma-empty-centered">
                                <span class="ma-empty-icon mx-auto mb-2" aria-hidden="true"><i class="ti ti-clock-pause"></i></span>
                                <div class="fw-semibold small text-body-emphasis">Sin marcaciones hoy</div>
                                <div class="small text-muted mt-1">
                                    <?= $canCapture
                                        ? 'Presiona «Registrar asistencia» cuando corresponda.'
                                        : 'Tus registros del día aparecerán aquí.' ?>
                                </div>
                            </div>
                        <?php else: ?>
                            <ul class="timeline-widget ma-marks-timeline position-relative">
                                <?php foreach ($todayMarks as $mark): ?>
                                    <?php
                                    $rawLocal = (string) ($mark['occurred_at_local'] ?? '');
                                    $timeOnly = preg_match('/(\d{2}:\d{2})/', $rawLocal, $tm) === 1 ? $tm[1] : ($rawLocal !== '' ? $rawLocal : '--:--');
                                    $statusText = (string) ($mark['processing_status'] ?? 'Estado no disponible');
                                    $tone = $statusBadgeTone($statusText);
                                    $dotBorder = str_contains($tone, 'bg-success') ? 'border-success' : (str_contains($tone, 'bg-danger') ? 'border-danger' : 'border-primary');
                                    ?>
                                    <li class="timeline-item d-flex position-relative overflow-hidden">
                                        <div class="timeline-time text-body-emphasis flex-shrink-0 text-end"><?= $esc($timeOnly) ?></div>
                                        <div class="timeline-badge-wrap d-flex flex-column align-items-center">
                                            <span class="timeline-badge border-2 border <?= $esc($dotBorder) ?> flex-shrink-0 my-8"></span>
                                            <span class="timeline-badge-border d-block flex-shrink-0"></span>
                                        </div>
                                        <div class="timeline-desc">
                                            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                                                <span class="fw-semibold small text-body-emphasis">Marcación registrada</span>
                                                <span class="badge rounded-pill <?= $esc($tone) ?>"><?= $esc($statusText) ?></span>
                                            </div>
                                            <div class="small text-muted mt-1">
                                                <i class="ti ti-device-mobile-message me-1 text-primary" aria-hidden="true"></i><?= $esc($methodLabel($mark['method'] ?? '')) ?>
                                            </div>
                                        </div>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- 4. MI HISTORIAL DE MARCACIONES (Colapsable · Tabla institucional Portal3) -->
    <section class="card mb-0" aria-label="Mi historial de marcaciones">
        <div class="card-header bg-transparent py-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div class="d-flex align-items-center gap-2">
                <h5 class="card-title fw-semibold mb-0">Mi historial de marcaciones</h5>
                <?php if ($historyAvailable): ?>
                    <span id="employee-history-count" class="badge rounded-pill bg-primary text-white">
                        <?= count($history) ?>
                    </span>
                <?php endif; ?>
            </div>
            <div class="d-flex align-items-center gap-2">
                <span class="small text-muted d-none d-sm-inline">Últimos 30 días · 10 por página</span>
                <button class="btn btn-sm bg-primary-subtle text-primary d-inline-flex align-items-center gap-1"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#ma-history-collapse"
                        aria-expanded="<?= $history !== [] ? 'true' : 'false' ?>"
                        aria-controls="ma-history-collapse"
                        id="ma-history-toggle">
                    <i class="ti <?= $history !== [] ? 'ti-chevron-up' : 'ti-chevron-down' ?>" aria-hidden="true"></i>
                    <span><?= $history !== [] ? 'Ocultar' : 'Ver historial' ?></span>
                </button>
            </div>
        </div>

        <div class="collapse <?= $history !== [] || !$historyAvailable ? 'show' : '' ?>" id="ma-history-collapse">
            <div id="employee-history-content" class="card-body <?= $history === [] || !$historyAvailable ? 'py-3' : 'p-0' ?>">
                <?php if (!$historyAvailable): ?>
                    <div class="alert alert-warning text-body mb-0" role="status">
                        No fue posible consultar tu historial en este momento. Actualiza la página o informa a Sistemas si el problema continúa.
                    </div>
                <?php elseif ($history === []): ?>
                    <div class="ma-empty-compact">
                        <span class="ma-empty-icon" aria-hidden="true"><i class="ti ti-history"></i></span>
                        <div>
                            <div class="fw-semibold small text-body-emphasis">Sin registros en los últimos 30 días</div>
                            <div class="small text-muted">Cuando confirmes tus asistencias, aparecerán aquí ordenadas de la más reciente a la anterior.</div>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-striped table-bordered align-middle mb-0 portal-table" data-portal-table-selection="false">
                            <thead>
                                <tr>
                                    <th>Fecha y hora local</th>
                                    <th>Origen</th>
                                    <th class="text-center" style="width: 150px;">Estado</th>
                                </tr>
                            </thead>
                            <tbody id="employee-history-rows">
                                <?php foreach ($history as $mark): ?>
                                    <?php $hStatus = (string) ($mark['processing_status'] ?? 'Estado no disponible'); ?>
                                    <tr>
                                        <td class="fw-semibold text-nowrap"><?= $esc($mark['occurred_at_local'] ?? 'Hora local no disponible') ?></td>
                                        <td>
                                            <i class="ti ti-device-mobile-message text-primary me-1" aria-hidden="true"></i><?= $esc($methodLabel($mark['method'] ?? '')) ?>
                                        </td>
                                        <td class="text-center">
                                            <span class="badge rounded-pill <?= $esc($statusBadgeTone($hStatus)) ?>"><?= $esc($hStatus) ?></span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
            <div class="card-footer bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2 py-2 px-3">
                <span id="employee-history-page-info" class="small text-muted" aria-live="polite"></span>
                <nav class="d-flex gap-2" aria-label="Paginación de mi historial">
                    <button type="button" id="employee-history-previous" class="btn btn-sm btn-outline-primary">Anterior</button>
                    <button type="button" id="employee-history-next" class="btn btn-sm btn-outline-primary">Siguiente</button>
                </nav>
            </div>
        </div>
    </section>
</div>

<!-- MODAL DE VERIFICACIÓN POR TELEGRAM -->
<div class="modal fade" id="employee-capture-modal" tabindex="-1" data-bs-backdrop="static" aria-labelledby="employee-capture-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title text-white d-flex align-items-center gap-2" id="employee-capture-title">
                    <i class="ti ti-brand-telegram fs-5" aria-hidden="true"></i>
                    <span>Confirmar asistencia</span>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>

            <div class="modal-body p-4">
                <!-- Vista A: Ingreso de código -->
                <div id="ma-modal-view-input">
                    <div class="d-flex align-items-start gap-3 mb-3">
                        <div class="ma-otp-header-badge flex-shrink-0" aria-hidden="true">
                            <i class="ti ti-brand-telegram"></i>
                        </div>
                        <div>
                            <div class="fw-semibold text-body-emphasis mb-1">Revisa tu Telegram</div>
                            <p class="small text-muted mb-0">Te enviamos un código de 8 dígitos para confirmar tu asistencia. Puedes pegarlo completo.</p>
                        </div>
                    </div>

                    <div class="mb-3">
                        <div class="d-flex align-items-center justify-content-between small mb-1">
                            <span id="employee-capture-countdown" class="fw-semibold text-primary" role="status" aria-live="polite">El código vence en tres minutos.</span>
                            <span class="text-muted">Hasta 5 intentos</span>
                        </div>
                        <div class="ma-countdown-bar">
                            <div class="ma-countdown-fill" id="ma-countdown-fill" style="width: 100%;"></div>
                        </div>
                    </div>

                    <div class="mb-2">
                        <label for="employee-capture-code" class="form-label fw-semibold small mb-1">Código de verificación</label>
                        <input id="employee-capture-code"
                               class="form-control form-control-lg text-center ma-otp-input"
                               type="text"
                               inputmode="numeric"
                               autocomplete="one-time-code"
                               maxlength="8"
                               pattern="[0-9]{8}"
                               placeholder="00000000"
                               aria-describedby="employee-capture-code-help">
                        <div id="employee-capture-code-help" class="form-text">Ingresa los 8 dígitos sin espacios.</div>
                    </div>

                    <div id="employee-capture-modal-message" class="alert d-none text-body mt-3 mb-0 small" role="status" aria-live="polite"></div>
                </div>

                <!-- Vista B: Confirmación exitosa real del servidor -->
                <div id="ma-modal-view-success" class="text-center py-2 d-none">
                    <div class="ma-modal-state-icon bg-success-subtle text-success mx-auto mb-3" aria-hidden="true">
                        <i class="ti ti-circle-check"></i>
                    </div>
                    <h5 class="fw-semibold text-body-emphasis mb-1">Asistencia registrada</h5>
                    <p class="text-muted small mb-3" id="ma-modal-success-time"></p>
                    <div class="bg-body-tertiary border rounded-2 p-3 text-start text-body small mb-0">
                        <i class="ti ti-info-circle text-primary me-1" aria-hidden="true"></i>
                        Tu marcación fue recibida correctamente. El procesamiento de tu jornada se actualiza por separado.
                    </div>
                </div>

                <!-- Vista C: Código vencido -->
                <div id="ma-modal-view-error" class="text-center py-2 d-none">
                    <div class="ma-modal-state-icon bg-danger-subtle text-danger mx-auto mb-3" aria-hidden="true">
                        <i class="ti ti-clock-exclamation"></i>
                    </div>
                    <h5 class="fw-semibold text-body-emphasis mb-1" id="ma-modal-error-title">El código venció</h5>
                    <p class="text-muted small mb-0" id="ma-modal-error-desc">Transcurrió el tiempo de vigencia sin confirmar. Solicita un nuevo código para continuar.</p>
                </div>
            </div>

            <div class="modal-footer flex-column flex-sm-row align-items-stretch align-items-sm-center gap-2" id="ma-modal-footer-input">
                <button type="button" id="employee-capture-resend" class="btn btn-outline-primary order-3 order-sm-1 me-sm-auto">
                    <i class="ti ti-refresh me-1" aria-hidden="true"></i>Enviar otro código
                </button>
                <button type="button" class="btn bg-danger-subtle text-danger order-2" data-bs-dismiss="modal">Cancelar</button>
                <button type="button" id="employee-capture-confirm" class="btn btn-primary px-4 order-1 order-sm-3">Registrar asistencia</button>
            </div>

            <div class="modal-footer justify-content-center d-none" id="ma-modal-footer-success">
                <button type="button" class="btn btn-primary px-4" data-bs-dismiss="modal">Listo</button>
            </div>

            <div class="modal-footer justify-content-between d-none" id="ma-modal-footer-error">
                <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal">Cerrar</button>
                <button type="button" class="btn btn-primary" id="ma-modal-retry-btn">
                    <i class="ti ti-refresh me-1" aria-hidden="true"></i>Solicitar nuevo código
                </button>
            </div>
        </div>
    </div>
</div>
