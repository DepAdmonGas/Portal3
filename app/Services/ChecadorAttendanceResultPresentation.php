<?php
declare(strict_types=1);

namespace App\Services;

/** Shared display mapping for the weekly attendance table and detail modal. */
final class ChecadorAttendanceResultPresentation
{
    /**
     * Maps persisted attendance state to existing Portal3 badge classes.
     * This method only presents supplied values; it does not calculate attendance.
     *
     * @return array{label:string,class:string,icon:string,journey_status:string,rest_day:bool,hours_confirmed:bool}|null
     */
    public static function classify(array $context): ?array
    {
        $status = (string) ($context['status'] ?? 'journey_unavailable');
        $automatic = is_array($context['automatic_lateness'] ?? null) ? $context['automatic_lateness'] : [];
        $authorized = ($context['authorized_lateness'] ?? null) === true;
        $confirmed = is_int($context['confirmed_seconds'] ?? null);
        $hasMarks = ($context['has_marks'] ?? null) === true;
        $isRest = ($context['is_rest'] ?? null) === true;
        $isFuture = ($context['is_future'] ?? null) === true;
        $isUnscheduled = ($context['is_unscheduled'] ?? null) === true;
        $scheduleUnavailable = ($context['schedule_unavailable'] ?? null) === true;
        $hasIncident = ($context['has_incident'] ?? null) === true;
        $missingSlotLabel = in_array($context['missing_slot_label'] ?? null, ['Entrada no confirmada', 'Salida no confirmada'], true)
            ? (string) $context['missing_slot_label'] : '';
        $unavailable = in_array($status, ['ambiguous', 'review', 'pending_review', 'journey_unavailable', 'punches_unavailable', 'calculation_unavailable'], true);
        $scheduleOnly = ($context['show_future_schedule_only'] ?? null) === true;

        $result = match (true) {
            $scheduleOnly => null,
            $isFuture && !$hasMarks && $isUnscheduled => ['Sin programación', 'bg-info-subtle border border-info-subtle text-body-emphasis', 'ti-calendar-off'],
            $isFuture && !$hasMarks && $scheduleUnavailable => ['Horario no confirmado', 'bg-body-secondary border text-body-emphasis', 'ti-clock'],
            $isFuture && !$hasMarks && !$isRest => ['Pendiente', 'bg-body-secondary border text-body-emphasis', 'ti-clock'],
            $scheduleUnavailable && !$hasMarks && !$isRest => ['Horario no confirmado', 'bg-body-secondary border text-body-emphasis', 'ti-clock'],
            ($context['has_daily'] ?? true) !== true => ['Pendiente', 'bg-body-secondary border text-body-emphasis', 'ti-clock'],
            $authorized => ['Retardo autorizado', 'bg-success-subtle border border-success-subtle text-body-emphasis', 'ti-circle-check'],
            $confirmed && strtoupper((string) ($automatic['status'] ?? '')) === 'RETARDO' => [
                ($automatic['justified'] ?? null) === true ? 'Retardo justificado' : 'Retardo',
                'bg-danger-subtle border border-danger-subtle text-body-emphasis', 'ti-alert-triangle',
            ],
            !$unavailable && strtoupper((string) ($automatic['status'] ?? '')) === 'PROVISIONAL'
                && strtoupper((string) ($automatic['provisional_indicator'] ?? '')) === 'POSIBLE_RETARDO'
                => ['Posible retardo', 'bg-info-subtle border border-info-subtle text-body-emphasis', 'ti-info-circle'],
            $missingSlotLabel !== '' => [$missingSlotLabel, 'bg-info-subtle border border-info-subtle text-body-emphasis', 'ti-clock'],
            $hasIncident => ['Incidencia', 'bg-warning-subtle border border-warning-subtle text-body-emphasis', 'ti-alert-triangle'],
            $isRest => ['Descanso', 'bg-primary-subtle border border-primary-subtle text-body-emphasis', 'ti-calendar-off'],
            $confirmed => ['Confirmado', 'bg-success-subtle border border-success-subtle text-body-emphasis', 'ti-circle-check'],
            $hasMarks && !$unavailable => ['Provisional', 'bg-info-subtle border border-info-subtle text-body-emphasis', 'ti-info-circle'],
            !$hasMarks && $status === 'no_observed_event' => ['Sin marcación', 'bg-body-secondary border text-body-emphasis', 'ti-minus'],
            default => ['No confirmado', 'bg-body-secondary border text-body-emphasis', 'ti-clock'],
        };

        if ($result === null) return null;
        [$label, $class, $icon] = $result;
        $restWithoutActivity = $label === 'Descanso' && $isRest && !$hasMarks;
        $provisional = $label === 'Posible retardo' || $label === 'Provisional'
            || $label === 'Entrada no confirmada' || $label === 'Salida no confirmada'
            || ($label === 'Retardo autorizado' && !$confirmed)
            || (!$confirmed && strtoupper((string) ($automatic['status'] ?? '')) === 'PROVISIONAL')
            || ($hasMarks && !$confirmed && in_array($status, ['incomplete', 'journey_not_evaluated', 'calculation_pending'], true));
        $journeyStatus = match (true) {
            $restWithoutActivity => '',
            $confirmed && $label !== 'Posible retardo' => 'Confirmada',
            $provisional => 'Provisional',
            in_array($status, ['review', 'pending_review', 'ambiguous'], true) => 'Pendiente de revisión',
            in_array($status, ['journey_unavailable', 'calculation_unavailable'], true) => 'No disponible',
            in_array($label, ['Pendiente', 'Sin programación', 'Pendiente de evaluación', 'Pendiente de clasificación'], true) => 'Pendiente',
            in_array($label, ['No confirmado', 'Sin marcación', 'Horario no confirmado'], true) => 'No confirmada',
            default => 'Pendiente',
        };

        return [
            'label' => $label,
            'class' => $class,
            'icon' => $icon,
            'journey_status' => $journeyStatus,
            'rest_day' => $restWithoutActivity,
            'hours_confirmed' => $confirmed && !$restWithoutActivity && !$provisional,
        ];
    }
}
