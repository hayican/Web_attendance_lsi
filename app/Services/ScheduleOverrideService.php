<?php

namespace App\Services;

use App\Enums\AuditAction;
use App\Enums\HolidayType;
use App\Enums\ScheduleSource;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Enums\VisitStatus;
use App\Models\AttendanceLog;
use App\Models\Holiday;
use App\Models\SalesVisit;
use App\Models\User;
use App\Models\UserShiftSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Manual schedule overrides, including "ganti hari" (swap of a worked day off for another day off).
 * Shared by HR's direct override and the approval of an employee's ganti hari request.
 */
class ScheduleOverrideService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly LeaveBalanceService $balanceService,
    ) {}

    /**
     * @param  array{work_date: string, is_day_off: bool|int|string, shift_id?: int|string|null, replacement_for_date?: string|null, notes?: string|null}  $validated
     * @param  bool  $dryRun  validate every rule but write nothing (returns null)
     */
    public function override(User $user, User $actor, array $validated, bool $dryRun = false): ?UserShiftSchedule
    {
        $timezone = $user->officeLocation->timezone ?? 'Asia/Jakarta';
        $todayLocal = CarbonImmutable::now('UTC')->setTimezone($timezone)->toDateString();
        $targetDate = (string) $validated['work_date'];
        $replacementDate = isset($validated['replacement_for_date'])
            ? (string) $validated['replacement_for_date']
            : null;
        $notes = trim((string) ($validated['notes'] ?? ''));

        if ($targetDate < $todayLocal) {
            throw ValidationException::withMessages([
                'work_date' => ['Override jadwal hanya diperbolehkan untuk tanggal >= hari ini.'],
            ]);
        }

        if (! (bool) $validated['is_day_off'] && empty($validated['shift_id'])) {
            throw ValidationException::withMessages([
                'shift_id' => ['Shift wajib dipilih saat menetapkan hari kerja.'],
            ]);
        }

        return DB::transaction(function () use ($user, $actor, $targetDate, $validated, $todayLocal, $timezone, $replacementDate, $notes, $dryRun): ?UserShiftSchedule {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($targetDate === $todayLocal && $this->hasActiveAttendanceOrVisit($user->id, $targetDate)) {
                throw ValidationException::withMessages([
                    'work_date' => ['Tidak dapat override jadwal hari ini karena karyawan sudah memiliki absensi atau kunjungan aktif.'],
                ]);
            }

            $existing = UserShiftSchedule::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', $targetDate)
                ->lockForUpdate()
                ->first();

            $origin = null;
            if ($replacementDate !== null) {
                if (! (bool) $validated['is_day_off']) {
                    throw ValidationException::withMessages([
                        'replacement_for_date' => ['Ganti hari wajib menetapkan tanggal pengganti sebagai hari libur.'],
                    ]);
                }

                if (! in_array($user->role, [UserRole::EMPLOYEE], true)) {
                    throw ValidationException::withMessages([
                        'replacement_for_date' => ['Ganti hari hanya berlaku untuk karyawan.'],
                    ]);
                }

                if ($replacementDate >= $targetDate || $replacementDate > $todayLocal) {
                    throw ValidationException::withMessages([
                        'replacement_for_date' => ['Tanggal asal ganti hari harus sebelum tanggal pengganti dan tidak melewati hari ini.'],
                    ]);
                }

                $deadline25 = $this->gantiHariDeadline($replacementDate, $timezone);
                if ($targetDate > $deadline25 || $todayLocal > $deadline25) {
                    throw ValidationException::withMessages([
                        'replacement_for_date' => ["Hak ganti hari untuk tanggal {$replacementDate} melewati batas tanggal 25 ({$deadline25})."],
                    ]);
                }

                $isCollectiveLeave = Holiday::query()
                    ->whereDate('holiday_date', $replacementDate)
                    ->where('holiday_type', HolidayType::COLLECTIVE_LEAVE)
                    ->exists();
                if ($isCollectiveLeave) {
                    throw ValidationException::withMessages([
                        'replacement_for_date' => ['Tanggal cuti bersama tidak dapat dijadikan asal ganti hari.'],
                    ]);
                }

                if (! $this->balanceService->isEffectiveWorkDay($user, $targetDate)) {
                    throw ValidationException::withMessages([
                        'work_date' => ['Tanggal pengganti harus hari kerja efektif saat ini.'],
                    ]);
                }

                if ($notes === '') {
                    throw ValidationException::withMessages([
                        'notes' => ['Catatan/alasan ganti hari wajib diisi.'],
                    ]);
                }

                $originUsed = UserShiftSchedule::query()
                    ->where('user_id', $user->id)
                    ->whereDate('compensation_source_date', $replacementDate)
                    ->when($existing !== null, fn ($query) => $query->where('id', '!=', $existing->id))
                    ->lockForUpdate()
                    ->exists();
                if ($originUsed) {
                    throw ValidationException::withMessages([
                        'replacement_for_date' => ['Tanggal asal tersebut sudah pernah ditukar menjadi ganti hari.'],
                    ]);
                }

                $origin = AttendanceLog::query()
                    ->where('user_id', $user->id)
                    ->whereDate('work_date', $replacementDate)
                    ->where('clock_in_status', VerificationStatus::APPROVED)
                    ->where('clock_out_status', VerificationStatus::APPROVED)
                    ->whereNotNull('clock_out_at')
                    ->where('is_active_attempt', 1)
                    ->get()
                    ->first(fn (AttendanceLog $log): bool => in_array('OFF_DAY_ATTENDANCE', $log->clock_in_anomaly_flags ?? [], true));
                if ($origin === null) {
                    throw ValidationException::withMessages([
                        'replacement_for_date' => ['Tanggal asal tidak memiliki kehadiran libur 2 fase yang sah dan berstatus APPROVED.'],
                    ]);
                }
            }

            if ($dryRun) {
                return null;
            }
            // Validation may have materialised the pattern row for this date; reuse it instead of inserting a duplicate.
            $existing ??= UserShiftSchedule::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', $targetDate)
                ->lockForUpdate()
                ->first();

            $snapshotKeys = ['shift_id', 'is_day_off', 'source', 'notes', 'compensation_source_type', 'compensation_source_id', 'compensation_source_date'];
            $old = $existing?->only($snapshotKeys);

            $attributes = [
                'shift_id' => (bool) $validated['is_day_off'] ? null : ($validated['shift_id'] ?? null),
                'is_day_off' => (bool) $validated['is_day_off'],
                'source' => ScheduleSource::MANUAL_OVERRIDE,
                'notes' => $notes !== '' ? $notes : null,
                'compensation_source_type' => $replacementDate !== null ? 'ATTENDANCE_LOG' : null,
                'compensation_source_id' => $origin?->id,
                'compensation_source_date' => $replacementDate,
                'created_by' => $actor->id,
            ];

            if ($existing !== null) {
                $existing->update($attributes);
                $saved = $existing->refresh();
            } else {
                $saved = UserShiftSchedule::query()->create(array_merge(
                    ['user_id' => $user->id, 'work_date' => $targetDate],
                    $attributes
                ));
            }

            $this->balanceService->recalculateLeaveRequestDays($targetDate, $user->id);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'user_shift_schedules',
                recordId: $saved->id,
                action: $existing !== null ? AuditAction::UPDATE : AuditAction::CREATE,
                oldValues: $old,
                newValues: $saved->only($snapshotKeys),
            );

            return $saved;
        });
    }

    /**
     * Worked days off the employee can still swap: approved 2-phase off-day attendance, not yet used,
     * not collective leave, and still within the 25th-of-month deadline.
     *
     * @return list<array{source_date: string, deadline_date: string}>
     */
    public function eligibleOrigins(User $user): array
    {
        $timezone = $user->officeLocation->timezone ?? 'Asia/Jakarta';
        $todayLocal = CarbonImmutable::now('UTC')->setTimezone($timezone);
        $windowStart = $todayLocal->subDays(35)->toDateString();

        $collective = Holiday::query()
            ->where('holiday_type', HolidayType::COLLECTIVE_LEAVE)
            ->whereDate('holiday_date', '>=', $windowStart)
            ->get(['holiday_date'])
            ->map(fn (Holiday $h): string => $h->holiday_date->toDateString())
            ->all();

        $used = UserShiftSchedule::query()
            ->where('user_id', $user->id)
            ->whereNotNull('compensation_source_date')
            ->get(['compensation_source_date'])
            ->map(fn (UserShiftSchedule $s): string => (string) $s->compensation_source_date?->toDateString())
            ->all();

        $pending = $user->gantiHariRequests()
            ->where('status', 'PENDING')
            ->get(['source_date'])
            ->map(fn ($r): string => $r->source_date->toDateString())
            ->all();

        $origins = [];
        $logs = AttendanceLog::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', '>=', $windowStart)
            ->where('clock_in_status', VerificationStatus::APPROVED)
            ->where('clock_out_status', VerificationStatus::APPROVED)
            ->whereNotNull('clock_out_at')
            ->where('is_active_attempt', 1)
            ->orderByDesc('work_date')
            ->get(['work_date', 'clock_in_anomaly_flags']);

        foreach ($logs as $log) {
            $date = $log->work_date->toDateString();
            $deadline = $this->gantiHariDeadline($date, $timezone);
            if (! in_array('OFF_DAY_ATTENDANCE', $log->clock_in_anomaly_flags ?? [], true)
                || in_array($date, [...$collective, ...$used, ...$pending], true)
                || $date > $todayLocal->toDateString()
                || $deadline < $todayLocal->toDateString()) {
                continue;
            }

            $origins[$date] = ['source_date' => $date, 'deadline_date' => $deadline];
        }

        return array_values($origins);
    }

    public function hasActiveAttendanceOrVisit(int $userId, string $date): bool
    {
        $hasActiveAttendance = AttendanceLog::query()
            ->where('user_id', $userId)
            ->whereDate('work_date', $date)
            ->where('is_active_attempt', 1)
            ->exists();

        if ($hasActiveAttendance) {
            return true;
        }

        return SalesVisit::query()
            ->where('user_id', $userId)
            ->whereDate('visit_date', $date)
            ->where('visit_status', '!=', VisitStatus::CANCELLED)
            ->where('verification_status', '!=', VerificationStatus::REJECTED)
            ->exists();
    }

    public function gantiHariDeadline(string $sourceDate, string $timezone): string
    {
        $date = CarbonImmutable::parse($sourceDate, $timezone);

        return $date->day <= 24
            ? $date->setDay(25)->toDateString()
            : $date->addMonthNoOverflow()->setDay(25)->toDateString();
    }
}
