<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Operativo\AttendancePolicyVersion;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Database\Capsule\Manager as Capsule;
use Throwable;

/** Read-only SQL boundary for the append-only M11 policy store used by M06. */
final class ChecadorAttendancePolicyStoreService
{
    /** @var callable():DateTimeImmutable */
    private $clock;

    public function __construct(?callable $clock = null)
    {
        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /** @return array{ok:bool,data?:array<string,mixed>,error?:string} */
    public function readCurrent(int $workplaceId): array
    {
        if ($workplaceId < 1) return ['ok' => false, 'error' => 'invalid_workplace'];
        try {
            $now = ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
            $candidateDate = $now->format('Y-m-d');
            $timezone = '';
            for ($attempt = 0; $attempt < 4; $attempt++) {
                $timezone = $this->timezoneForDate($workplaceId, $candidateDate);
                $localDate = $now->setTimezone(new DateTimeZone($timezone))->format('Y-m-d');
                if ($localDate === $candidateDate) break;
                $candidateDate = $localDate;
            }
            $timezone = $this->timezoneForDate($workplaceId, $candidateDate);
            $verifiedLocalDate = $now->setTimezone(new DateTimeZone($timezone))->format('Y-m-d');
            if ($verifiedLocalDate !== $candidateDate) return ['ok' => false, 'error' => 'workplace_timezone_unresolved'];
            return $this->readForEffectiveDate($workplaceId, $candidateDate, $timezone, $candidateDate);
        } catch (Throwable) {
            return ['ok' => false, 'error' => 'attendance_policy_read_failed'];
        }
    }

    /** @return array{ok:bool,data?:array<string,mixed>,error?:string} */
    public function readForEffectiveDate(int $workplaceId, string $effectiveDate, ?string $timezone = null, ?string $currentLocalDate = null): array
    {
        if ($workplaceId < 1 || !self::isCivilDate($effectiveDate)) return ['ok' => false, 'error' => 'invalid_request'];
        try {
            $timezone ??= $this->timezoneForDate($workplaceId, $effectiveDate);
            if (!self::isIanaTimezone($timezone)) return ['ok' => false, 'error' => 'workplace_timezone_unresolved'];
            $now = ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
            $currentLocalDate ??= $now->setTimezone(new DateTimeZone($timezone))->format('Y-m-d');
            $effective = AttendancePolicyVersion::query()
                ->where('workplace_id', $workplaceId)
                ->where('effective_from_local_date', '<=', $effectiveDate)
                ->orderByDesc('effective_from_local_date')->orderByDesc('policy_version')->first();
            $next = AttendancePolicyVersion::query()
                ->where('workplace_id', $workplaceId)
                ->where('effective_from_local_date', '>', $currentLocalDate)
                ->orderBy('effective_from_local_date')->orderBy('policy_version')->first();
            $latest = AttendancePolicyVersion::query()->where('workplace_id', $workplaceId)
                ->orderByDesc('policy_version')->first();

            return ['ok' => true, 'data' => [
                'workplace_id' => $workplaceId,
                'effective_date' => $effectiveDate,
                'timezone_id' => $timezone,
                'current_local_date' => $currentLocalDate,
                'status' => $effective === null ? 'LEGACY_UNVERSIONED' : 'VERSIONED',
                'policy' => $effective?->toPolicyArray(),
                'next_scheduled_policy' => $next?->toPolicyArray(),
                'latest_scheduled_policy' => $latest?->toPolicyArray(),
                'history' => AttendancePolicyVersion::query()->where('workplace_id', $workplaceId)->orderByDesc('policy_version')->limit(200)->get()->map(static fn($row): array => $row->toPolicyArray())->all(),
            ]];
        } catch (Throwable) {
            return ['ok' => false, 'error' => 'attendance_policy_read_failed'];
        }
    }

    private function timezoneForDate(int $workplaceId, string $date): string
    {
        $rows = Capsule::table('op_rh_v2_localidades_zonas_horarias')
            ->where('id_localidad', $workplaceId)
            ->where('valido_desde', '<=', $date)
            ->where(static function ($query) use ($date): void {
                $query->whereNull('valido_hasta')->orWhere('valido_hasta', '>', $date);
            })->orderBy('valido_desde')->get(['timezone_iana']);
        if ($rows->count() !== 1) throw new DomainException('workplace_timezone_unresolved');
        $timezone = (string) $rows[0]->timezone_iana;
        if (!self::isIanaTimezone($timezone)) throw new DomainException('workplace_timezone_unresolved');
        return $timezone;
    }

    private static function isCivilDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private static function isIanaTimezone(string $value): bool
    {
        return $value !== '' && $value === trim($value) && in_array($value, DateTimeZone::listIdentifiers(), true);
    }
}
