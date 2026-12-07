<?php

namespace App\Http\Controllers\Admin\MasterData;

use App\Enums\AuditAction;
use App\Enums\HolidayType;
use App\Enums\ScheduleSource;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Enums\VisitStatus;
use App\Http\Controllers\Controller;
use App\Models\AttendanceLog;
use App\Models\Holiday;
use App\Models\SalesVisit;
use App\Models\ShiftPattern;
use App\Models\User;
use App\Models\UserShiftSchedule;
use App\Services\AuditLogger;
use App\Services\LeaveBalanceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ScheduleOverrideController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly LeaveBalanceService $balanceService,
    ) {}

    public function overrideSchedule(Request $request, User $user): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($user->id === $actor->id) {
            abort(403, 'Dilarang mengubah jadwal milik sendiri.');
        }

        $validated = $request->validate([
            'work_date' => ['required', 'date'],
            'shift_id' => ['nullable', 'integer', Rule::exists('shifts', 'id')->where('is_active', true)],
            'is_day_off' => ['required', 'boolean'],
            'replacement_for_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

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

        if (! (bool) $validated['is_day_off']) {
            if ($user->role === UserRole::EMPLOYEE_SALES) {
                if (! empty($validated['shift_id'])) {
                    throw ValidationException::withMessages([
                        'shift_id' => ['Tim sales tidak memakai shift kantor; biarkan hari kerja mengikuti jadwal lapangan.'],
                    ]);
                }
            } elseif (empty($validated['shift_id'])) {
                throw ValidationException::withMessages([
                    'shift_id' => ['Shift wajib dipilih saat menetapkan hari kerja.'],
                ]);
            }
        }

        $schedule = DB::transaction(function () use ($user, $actor, $targetDate, $validated, $todayLocal, $timezone, $replacementDate, $notes): UserShiftSchedule {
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

                if (! in_array($user->role, [UserRole::EMPLOYEE_OFFICE, UserRole::EMPLOYEE_SALES], true)) {
                    throw ValidationException::withMessages([
                        'replacement_for_date' => ['Ganti hari hanya berlaku untuk Marketing dan Sales.'],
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

                $isSales = $user->role === UserRole::EMPLOYEE_SALES;

                $origin = $isSales
                    ? SalesVisit::query()
                        ->where('user_id', $user->id)
                        ->whereDate('visit_date', $replacementDate)
                        ->where('verification_status', VerificationStatus::APPROVED)
                        ->whereIn('visit_status', [VisitStatus::COMPLETED->value, VisitStatus::AUTO_CLOSED->value])
                        ->get()
                        ->first(fn (SalesVisit $visit): bool => in_array('OFF_DAY_ATTENDANCE', $visit->anomaly_flags ?? [], true))
                    : AttendanceLog::query()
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
                'compensation_source_type' => $replacementDate !== null ? ($user->role === UserRole::EMPLOYEE_SALES ? 'SALES_VISIT' : 'ATTENDANCE_LOG') : null,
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

        return response()->json(['schedule' => $schedule]);
    }

    public function cancelScheduleOverride(Request $request, User $user): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($user->id === $actor->id) {
            abort(403, 'Dilarang membatalkan jadwal milik sendiri.');
        }

        $validated = $request->validate([
            'work_date' => ['required', 'date'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $timezone = $user->officeLocation->timezone ?? 'Asia/Jakarta';
        $todayLocal = CarbonImmutable::now('UTC')->setTimezone($timezone)->toDateString();
        $targetDate = (string) $validated['work_date'];
        $reason = trim((string) ($validated['reason'] ?? ''));

        if ($targetDate < $todayLocal) {
            throw ValidationException::withMessages([
                'work_date' => ['Pembatalan override hanya diperbolehkan untuk tanggal >= hari ini.'],
            ]);
        }

        DB::transaction(function () use ($user, $actor, $targetDate, $timezone, $reason): void {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($this->hasActiveAttendanceOrVisit($user->id, $targetDate)) {
                throw ValidationException::withMessages([
                    'work_date' => ['Tidak dapat membatalkan jadwal karena karyawan sudah memiliki absensi atau kunjungan aktif pada tanggal tersebut.'],
                ]);
            }

            $existing = UserShiftSchedule::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', $targetDate)
                ->where('source', ScheduleSource::MANUAL_OVERRIDE)
                ->lockForUpdate()
                ->first();
            if ($existing === null) {
                throw ValidationException::withMessages([
                    'work_date' => ['Jadwal override manual pada tanggal tersebut tidak ditemukan.'],
                ]);
            }

            $snapshotKeys = ['shift_id', 'is_day_off', 'source', 'notes', 'compensation_source_type', 'compensation_source_id', 'compensation_source_date'];
            $old = $existing->only($snapshotKeys);
            $recordId = $existing->id;

            $pattern = $user->default_shift_pattern_id !== null
                ? ShiftPattern::query()->find($user->default_shift_pattern_id)
                : null;

            if ($pattern !== null) {
                $patternShiftId = $pattern->shiftIdForIsoDay(CarbonImmutable::parse($targetDate, $timezone)->dayOfWeekIso);

                $existing->update([
                    'shift_id' => $patternShiftId,
                    'is_day_off' => $patternShiftId === null,
                    'source' => ScheduleSource::PATTERN,
                    'compensation_source_type' => null,
                    'compensation_source_id' => null,
                    'compensation_source_date' => null,
                    'notes' => null,
                    'created_by' => null,
                ]);
                $newValues = $existing->refresh()->only($snapshotKeys);
            } else {
                $existing->delete();
                $newValues = null;
            }

            $this->balanceService->recalculateLeaveRequestDays($targetDate, $user->id);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'user_shift_schedules',
                recordId: $recordId,
                action: AuditAction::UPDATE,
                oldValues: $old,
                newValues: $newValues,
                reason: $reason !== '' ? $reason : 'Pembatalan override / ganti hari jadwal',
            );
        });

        return response()->json(['cancelled' => true]);
    }

    private function hasActiveAttendanceOrVisit(int $userId, string $date): bool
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

    private function gantiHariDeadline(string $sourceDate, string $timezone): string
    {
        $date = CarbonImmutable::parse($sourceDate, $timezone);

        return $date->day <= 24
            ? $date->setDay(25)->toDateString()
            : $date->addMonthNoOverflow()->setDay(25)->toDateString();
    }
}
