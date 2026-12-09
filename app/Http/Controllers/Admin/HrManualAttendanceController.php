<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AttendanceSource;
use App\Enums\AuditAction;
use App\Enums\VerificationStatus;
use App\Http\Controllers\Controller;
use App\Models\AttendanceLog;
use App\Models\Shift;
use App\Models\User;
use App\Services\AttendanceHelperService;
use App\Services\AuditLogger;
use App\Services\LeaveBalanceService;
use App\Services\ScheduleResolverService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class HrManualAttendanceController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ScheduleResolverService $scheduleResolver,
        private readonly AttendanceHelperService $helper,
        private readonly LeaveBalanceService $balanceService,
    ) {}

    public function storeManualAttendance(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $baseValidated = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'work_date' => ['required', 'date'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);

        $targetUserId = (int) $baseValidated['user_id'];
        if ($targetUserId === $actor->id) {
            abort(403, 'Dilarang menginput absen manual untuk diri sendiri.');
        }

        $workDate = (string) $baseValidated['work_date'];
        $reason = trim((string) $baseValidated['reason']);

        /** @var User $targetUser */
        $targetUser = User::query()->with('officeLocation')->findOrFail($targetUserId);
        $tz = $targetUser->officeLocation->timezone;
        $todayLocal = CarbonImmutable::now('UTC')->setTimezone($tz)->toDateString();
        $minManualDate = CarbonImmutable::now('UTC')->setTimezone($tz)->subDays(6)->toDateString();

        if ($workDate < $targetUser->join_date->toDateString()) {
            throw ValidationException::withMessages([
                'work_date' => ['Tanggal kerja tidak boleh sebelum tanggal masuk karyawan.'],
            ]);
        }

        if ($workDate < $minManualDate || $workDate > $todayLocal) {
            throw ValidationException::withMessages([
                'work_date' => ['Input manual HR hanya untuk 7 hari terakhir (termasuk hari ini).'],
            ]);
        }

        $validated = $request->validate([
            'shift_id' => ['nullable', 'integer', Rule::exists('shifts', 'id')->where('is_active', true)],
            'clock_in_time' => ['required', 'date_format:H:i'],
            'clock_out_time' => ['nullable', 'date_format:H:i'],
        ]);

        $clockInAt = CarbonImmutable::parse("{$workDate} {$validated['clock_in_time']}:00", $tz)->utc();
        $clockOutAt = ! empty($validated['clock_out_time'])
            ? CarbonImmutable::parse("{$workDate} {$validated['clock_out_time']}:00", $tz)->utc()
            : null;

        if ($clockOutAt !== null && $clockOutAt->lessThanOrEqualTo($clockInAt)) {
            throw ValidationException::withMessages([
                'clock_out_time' => ['Jam pulang harus setelah jam masuk.'],
            ]);
        }

        $log = DB::transaction(function () use ($targetUser, $actor, $workDate, $validated, $clockInAt, $clockOutAt, $reason, $tz): AttendanceLog {
            User::query()->whereKey($targetUser->id)->lockForUpdate()->firstOrFail();

            $hasActive = AttendanceLog::query()
                ->where('user_id', $targetUser->id)
                ->whereDate('work_date', $workDate)
                ->where('is_active_attempt', 1)
                ->lockForUpdate()
                ->exists();

            if ($hasActive || $this->scheduleResolver->hasApprovedTimeOff($targetUser->id, $workDate)) {
                throw ValidationException::withMessages([
                    'work_date' => ['Sudah ada absensi aktif atau pengajuan Cuti/Izin/Sakit APPROVED pada tanggal tersebut.'],
                ]);
            }

            $nextAttempt = ((int) AttendanceLog::query()
                ->where('user_id', $targetUser->id)
                ->whereDate('work_date', $workDate)
                ->lockForUpdate()
                ->max('attempt_no')) + 1;

            $this->helper->cancelPendingLeaveDayOnPresence($targetUser->id, $workDate);

            $resolvedShift = ! empty($validated['shift_id'])
                ? Shift::query()->find((int) $validated['shift_id'])
                : null;

            if ($resolvedShift === null) {
                $resolvedShift = $this->scheduleResolver->findSchedule($targetUser, $workDate)?->shift;
            }

            if ($resolvedShift === null && $targetUser->defaultShiftPattern !== null) {
                $patternShiftId = $targetUser->defaultShiftPattern
                    ->shiftIdForIsoDay(CarbonImmutable::parse($workDate)->dayOfWeekIso);
                $resolvedShift = $patternShiftId !== null ? Shift::query()->find($patternShiftId) : null;
            }

            $office = $targetUser->officeLocation;
            $isEffective = $this->balanceService->isEffectiveWorkDayReadOnly($targetUser, $workDate);
            $lateMinutes = 0;
            $earlyLeaveMinutes = 0;

            if ($isEffective && $resolvedShift !== null) {
                $shiftStart = CarbonImmutable::parse("{$workDate} {$resolvedShift->start_time}", $tz);
                $shiftEnd = CarbonImmutable::parse("{$workDate} {$resolvedShift->end_time}", $tz);
                $localIn = $clockInAt->setTimezone($tz);
                $lateLimit = $shiftStart->addMinutes((int) $resolvedShift->grace_period_minutes);

                if ($localIn->greaterThan($lateLimit)) {
                    $lateMinutes = max(1, (int) ceil($shiftStart->diffInSeconds($localIn) / 60) - (int) $resolvedShift->grace_period_minutes);
                }

                if ($clockOutAt !== null) {
                    $localOut = $clockOutAt->setTimezone($tz);
                    if ($localOut->lessThan($shiftEnd)) {
                        $earlyLeaveMinutes = (int) ceil($localOut->diffInSeconds($shiftEnd) / 60);
                    }
                }
            }

            $created = AttendanceLog::query()->create([
                'user_id' => $targetUser->id,
                'location_id' => $targetUser->office_location_id,
                'shift_id' => $resolvedShift?->id,
                'schedule_start_time' => $resolvedShift?->start_time,
                'schedule_end_time' => $resolvedShift?->end_time,
                'grace_period_minutes' => $resolvedShift?->grace_period_minutes,
                'auto_close_hours' => $resolvedShift?->auto_close_hours,
                'office_lat' => $office->latitude,
                'office_lng' => $office->longitude,
                'office_radius_m' => $office->radius_m,
                'late_minutes' => $lateMinutes,
                'early_leave_minutes' => $earlyLeaveMinutes,
                'source' => AttendanceSource::MANUAL_HR,
                'work_date' => $workDate,
                'attempt_no' => $nextAttempt,
                'is_active_attempt' => 1,
                'clock_in_at' => $clockInAt,
                'clock_in_notes' => $reason,
                'clock_in_status' => VerificationStatus::APPROVED,
                'clock_in_reviewed_by' => $actor->id,
                'clock_in_reviewed_at' => now('UTC'),
                'clock_out_at' => $clockOutAt,
                'clock_out_status' => $clockOutAt !== null ? VerificationStatus::APPROVED : null,
                'clock_out_reviewed_by' => $clockOutAt !== null ? $actor->id : null,
                'clock_out_reviewed_at' => $clockOutAt !== null ? now('UTC') : null,
            ]);
            $this->syncCollectiveLeaveFor($targetUser, $workDate);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'attendance_logs',
                recordId: $created->id,
                action: AuditAction::MANUAL_ATTENDANCE,
                newValues: ['user_id' => $targetUser->id, 'work_date' => $workDate, 'source' => AttendanceSource::MANUAL_HR->value],
                reason: $reason,
            );

            return $created;
        });

        return response()->json(['attendance' => $log], 201);
    }

    private function syncCollectiveLeaveFor(User $user, string $date): void
    {
        $this->balanceService->syncCollectiveLeaveForYear(CarbonImmutable::parse($date)->year, $user);
    }
}
