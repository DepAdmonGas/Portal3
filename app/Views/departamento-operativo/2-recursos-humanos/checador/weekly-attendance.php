<?php
declare(strict_types=1);
$escape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$formatSeconds = static fn(int $seconds): string => intdiv($seconds, 3600) . ' h ' . str_pad((string) intdiv($seconds % 3600, 60), 2, '0', STR_PAD_LEFT) . ' min';
$labels = ['evaluated'=>'Evaluación disponible', 'incomplete'=>'Resultado provisional', 'day_off_recorded'=>'Descanso registrado', 'no_observed_event'=>'Sin marcación observada', 'classification_pending'=>'Pendiente de clasificación', 'pending_review'=>'Pendiente de revisión', 'review'=>'Requiere revisión', 'ambiguous'=>'Información por revisar', 'journey_unavailable'=>'Resultado no disponible', 'journey_not_evaluated'=>'Pendiente de evaluación', 'calculation_pending'=>'Evaluación pendiente'];
$start = $weekDates !== [] ? new DateTimeImmutable($weekStart, new DateTimeZone('UTC')) : null;
?>
<div class="mt-4 mb-5">
    <section class="card mb-3"><div class="card-body d-flex flex-wrap align-items-end justify-content-between gap-2">
        <h1 class="h4 mb-0">Asistencia semanal</h1>
        <form method="get" class="d-flex flex-wrap align-items-end gap-2">
            <div><label class="form-label" for="weekly-start">Semana desde el lunes</label><input class="form-control form-control-sm" type="date" id="weekly-start" name="week_start" value="<?= $escape($weekStart) ?>" required></div>
            <button class="btn btn-primary btn-sm" type="submit">Consultar</button>
        </form>
        <?php if ($start !== null): ?><nav class="d-flex gap-2" aria-label="Navegación semanal">
            <a class="btn btn-outline-primary btn-sm" href="?<?= $escape(http_build_query(['week_start'=>$start->modify('-7 days')->format('Y-m-d')])) ?>">Semana anterior</a>
            <a class="btn btn-outline-primary btn-sm" href="?<?= $escape(http_build_query(['week_start'=>$start->modify('+7 days')->format('Y-m-d')])) ?>">Semana siguiente</a>
        </nav><?php endif; ?>
    </div></section>
    <?php if ($stateMessage !== ''): ?><div class="alert alert-warning" role="status"><?= $escape($stateMessage) ?></div><?php endif; ?>
    <?php if ($weeklyRows !== []): ?>
    <div class="card"><div class="card-body"><div class="table-responsive">
        <table class="table table-striped table-bordered align-middle mb-0 w-100 portal-table" style="font-size: .82rem;" data-portal-table-selection="false">
            <caption class="visually-hidden">Asistencia persistida por colaborador y fecha laboral</caption>
            <thead><tr><th scope="col">Colaborador</th><?php foreach ($weekDates as $day): ?><th scope="col" class="text-center"><?= $escape($day['label']) ?><div class="small text-muted"><?= $escape($day['date']) ?></div></th><?php endforeach; ?><th scope="col">Total semanal</th></tr></thead>
            <tbody><?php foreach ($weeklyRows as $row): ?><tr><th scope="row"><?= $escape($row['name']) ?></th>
                <?php foreach ($weekDates as $day): $date=(string) $day['date']; $daily=$row['days'][$date] ?? null; $projected=$row['projection']['days'][$date] ?? []; ?>
                <td class="text-center">
                    <?php if (!is_array($daily)): ?><span class="text-muted">No confirmado</span>
                    <?php else: ?>
                        <?php $schedule = is_array($daily['schedule'] ?? null) ? $daily['schedule'] : []; ?>
                        <?php if (($schedule['estado_jornada'] ?? '') === 'DAY_OFF'): ?><div>Descanso</div>
                        <?php elseif (!empty($schedule['nombre'])): ?><div><?= $escape($schedule['nombre']) ?></div><?php endif; ?>
                        <?php if (($schedule['source'] ?? '') === 'persisted_coverage'): ?><span class="badge text-bg-info">Cobertura</span><?php endif; ?>
                        <?php $weeklyStatusLabel = is_string($daily['weekly_administrative_status_label'] ?? null) ? trim($daily['weekly_administrative_status_label']) : ''; ?>
                        <div><?= $escape($weeklyStatusLabel !== '' ? $weeklyStatusLabel : ($labels[(string) ($daily['status'] ?? '')] ?? 'Resultado no confirmado')) ?></div>
                        <?php foreach (is_array($daily['schedule_differences'] ?? null) ? $daily['schedule_differences'] : [] as $difference): ?><div class="small text-muted"><?= $escape($difference) ?></div><?php endforeach; ?>
                        <?php $evaluation = $daily['administrative_evaluation'] ?? null; if (is_array($evaluation)): ?>
                            <?php if (($evaluation['human_review_status'] ?? '') === 'PENDING_REVIEW' || ($evaluation['status'] ?? '') === 'REVIEW_REQUIRED'): ?><div class="small text-muted">Pendiente de revisión</div>
                            <?php elseif (($evaluation['status'] ?? '') === 'FALTA' && ($evaluation['human_review_status'] ?? '') !== 'REVIEWED_REJECTED' && $weeklyStatusLabel !== 'Falta registrada'): ?><div class="small text-muted">Falta registrada</div><?php endif; ?>
                        <?php endif; ?>
                        <?php if (is_int($projected['seconds'] ?? null)): ?><div class="fw-semibold"><?= $escape($formatSeconds($projected['seconds'])) ?></div><?php endif; ?>
                        <?php if (($daily['incidence_count'] ?? null) !== null && $daily['incidence_count'] > 0): ?><span class="badge text-bg-primary rounded-pill"><?= (int) $daily['incidence_count'] ?> incidencia<?= $daily['incidence_count'] === 1 ? '' : 's' ?></span><?php endif; ?>
                        <a class="d-block small" href="/departamento-operativo/recursos-humanos/checador/asistencia#<?= $escape(http_build_query(['detalle'=>$row['worker_id'],'fecha'=>$date,'centro'=>$selectedWorkplaceId])) ?>">Ver detalle</a>
                    <?php endif; ?>
                </td><?php endforeach; ?>
                <td><?php if (is_int($row['total_seconds'] ?? null)): ?><?= $escape($formatSeconds($row['total_seconds'])) ?><?php else: ?><span class="text-muted">No confirmado</span><?php if (is_int($row['projection']['partial_seconds'] ?? null)): ?><div class="small text-muted">Parcial: <?= $escape($formatSeconds($row['projection']['partial_seconds'])) ?></div><?php endif; ?><?php endif; ?></td>
            </tr><?php endforeach; ?></tbody>
        </table>
    </div><p class="small text-muted mt-2 mb-0">El total sólo se muestra cuando todos los días tienen resultados definitivos confirmados.</p></div></div>
    <?php elseif ($stateMessage === '' && $weekDates !== []): ?><p class="text-muted">No se encontraron colaboradores confirmados para esta semana.</p><?php endif; ?>
</div>
