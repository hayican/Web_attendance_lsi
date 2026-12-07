<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AuditAction;
use App\Enums\LeaveStatus;
use App\Enums\LeaveType;
use App\Enums\VerificationStatus;
use App\Enums\VisitStatus;
use App\Http\Controllers\Controller;
use App\Mail\AttendanceRejectedMail;
use App\Models\AttendanceLog;
use App\Models\LeaveRequest;
use App\Models\SalesVisit;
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
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class HrReviewController extends Controller
{
    private const array BULK_EXCLUDED_FLAGS = [
        'MISSED_CLOCK_OUT',
        'MISSED_VISIT_OUT',
        'SHARED_DEVICE',
        'IMPOSSIBLE_TRAVEL',
        'REPEATED_COORDS',
        'CONSTANT_ACCURACY',
        'STALE_TIMESTAMP',
        'UNVERIFIED_OUTLET',
        'OFFSITE_DUTY',
        'OFF_DAY_ATTENDANCE',
    ];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ScheduleResolverService $scheduleResolver,
        private readonly AttendanceHelperService $helper,
        private readonly LeaveBalanceService $balanceService,
    ) {}

    public function reviewAttendance(Request $request, AttendanceLog $attendanceLog): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($attendanceLog->user_id === $actor->id) {
            abort(403, 'Dilarang memverifikasi absensi milik sendiri.');
        }

        $validated = $request->validate([
            'phase' => ['required', 'in:clock_in,clock_out'],
            'decision' => ['required', 'in:APPROVED,REJECTED'],
            'reject_reason' => ['nullable', 'string', 'max:500'],
            'clock_out_at' => ['nullable', 'date'],
        ]);

        $phase = (string) $validated['phase'];
        $decision = VerificationStatus::from((string) $validated['decision']);
        $rejectReason = trim((string) ($validated['reject_reason'] ?? ''));

        if ($decision === VerificationStatus::REJECTED && $rejectReason === '') {
            throw ValidationException::withMessages([
                'reject_reason' => ['Alasan penolakan wajib diisi.'],
            ]);
        }

        $updatedLog = DB::transaction(function () use ($attendanceLog, $actor, $phase, $decision, $rejectReason, $validated): AttendanceLog {
            $locked = AttendanceLog::query()
                ->with(['location', 'shift', 'leaveRequest', 'user'])
                ->whereKey($attendanceLog->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($this->linkedDinasIsPending($locked)) {
                throw ValidationException::withMessages([
                    'attendance' => ['Tunggu persetujuan Dinas Luar sebelum memverifikasi absensi ini.'],
                ]);
            }

            $nowUtc = now('UTC');

            if ($phase === 'clock_in') {
                if ($locked->clock_in_status !== VerificationStatus::PENDING_REVIEW) {
                    throw ValidationException::withMessages([
                        'attendance' => ['Status clock-in tidak lagi PENDING_REVIEW.'],
                    ]);
                }

                $updates = [
                    'clock_in_status' => $decision,
                    'clock_in_reviewed_by' => $actor->id,
                    'clock_in_reviewed_at' => $nowUtc,
                    'clock_in_reject_reason' => $decision === VerificationStatus::REJECTED ? $rejectReason : null,
                ];

                if ($decision === VerificationStatus::REJECTED) {
                    $updates['is_active_attempt'] = null;
                    if ($locked->clock_out_status !== null || $locked->clock_out_at !== null) {
                        $updates['clock_out_status'] = VerificationStatus::REJECTED;
                        $updates['clock_out_reviewed_by'] = $actor->id;
                        $updates['clock_out_reviewed_at'] = $nowUtc;
                        $updates['clock_out_reject_reason'] = $rejectReason;
                    }
                }
            } else {
                if ($locked->clock_out_status !== VerificationStatus::PENDING_REVIEW) {
                    throw ValidationException::withMessages([
                        'attendance' => ['Status clock-out tidak lagi PENDING_REVIEW.'],
                    ]);
                }

                $updates = [
                    'clock_out_status' => $decision,
                    'clock_out_reviewed_by' => $actor->id,
                    'clock_out_reviewed_at' => $nowUtc,
                    'clock_out_reject_reason' => $decision === VerificationStatus::REJECTED ? $rejectReason : null,
                ];

                if ($decision === VerificationStatus::APPROVED && $locked->clock_out_at === null) {
                    $tz = $locked->location->timezone;
                    $outAt = null;
                    $manualOut = false;

                    if (! empty($validated['clock_out_at'])) {
                        $outAt = CarbonImmutable::parse((string) $validated['clock_out_at'], $locked->location->timezone)->utc();
                        $manualOut = true;
                    } else {
                        // PRD: snapshot schedule_end_time + DINAS_LUAR factor.
                        $effectiveEnd = $this->effectiveEndForLog(
                            $locked,
                            $locked->work_date->toDateString(),
                            $tz,
                        );

                        if ($effectiveEnd !== null) {
                            $outAt = $effectiveEnd->utc();
                        }
                    }

                    if ($outAt === null) {
                        throw ValidationException::withMessages([
                            'clock_out_at' => ['Jam pulang wajib diisi untuk menyetujui absensi tanpa jam pulang.'],
                        ]);
                    }

                    if ($locked->clock_in_at !== null && $outAt->lessThanOrEqualTo($locked->clock_in_at)) {
                        throw ValidationException::withMessages([
                            'clock_out_at' => ['Jam pulang harus setelah jam masuk.'],
                        ]);
                    }
                    $updates['clock_out_at'] = $outAt;

                    if ($manualOut) {
                        $updates['early_leave_minutes'] = $this->earlyLeaveMinutesFor($locked, $outAt, $tz);
                    }
                }
            }

            $locked->update($updates);
            $this->syncCollectiveLeaveFor($locked->user, $locked->work_date->toDateString());

            return $locked->fresh();
        });

        if ($decision === VerificationStatus::REJECTED) {
            $owner = $attendanceLog->user;
            Mail::to($owner->email)->queue(new AttendanceRejectedMail(
                employeeName: $owner->name,
                dateLabel: $attendanceLog->work_date->toDateString(),
                phaseLabel: $phase === 'clock_in' ? 'Clock-In' : 'Clock-Out',
                rejectReason: $rejectReason,
            ));
        }

        return response()->json(['attendance' => $updatedLog]);
    }

    public function correctAttendanceStatus(Request $request, AttendanceLog $attendanceLog): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($attendanceLog->user_id === $actor->id) {
            abort(403, 'Dilarang mengoreksi status absensi milik sendiri.');
        }

        $validated = $request->validate([
            'phase' => ['required', 'in:clock_in,clock_out'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'clock_in_time' => ['nullable', 'date_format:H:i'],
            'clock_out_time' => ['nullable', 'date_format:H:i'],
        ]);

        $phase = (string) $validated['phase'];
        $reason = trim((string) $validated['reason']);

        $result = DB::transaction(function () use ($attendanceLog, $actor, $phase, $reason, $validated): array {
            User::query()->whereKey($attendanceLog->user_id)->lockForUpdate()->firstOrFail();

            $locked = AttendanceLog::query()
                ->with(['location', 'shift', 'leaveRequest', 'user'])
                ->whereKey($attendanceLog->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($phase === 'clock_out'
                && ((int) $locked->is_active_attempt !== 1 || $locked->clock_in_status === VerificationStatus::REJECTED)) {
                throw ValidationException::withMessages([
                    'attendance' => ['Koreksi Clock-Out ditolak: baris absensi tidak aktif atau Clock-In sudah REJECTED.'],
                ]);
            }

            $currentStatus = $phase === 'clock_in' ? $locked->clock_in_status : $locked->clock_out_status;
            if ($currentStatus !== VerificationStatus::REJECTED) {
                throw ValidationException::withMessages([
                    'attendance' => ['Hanya status REJECTED yang dapat dikoreksi.'],
                ]);
            }

            $workDate = $locked->work_date->toDateString();
            $tz = $locked->location->timezone;

            $newClockInAt = ! empty($validated['clock_in_time'])
                ? CarbonImmutable::parse("{$workDate} {$validated['clock_in_time']}:00", $tz)->utc()
                : $locked->clock_in_at;
            $newClockOutAt = ! empty($validated['clock_out_time'])
                ? CarbonImmutable::parse("{$workDate} {$validated['clock_out_time']}:00", $tz)->utc()
                : ($locked->clock_out_at !== null ? $locked->clock_out_at->toImmutable() : null);

            if ($newClockInAt !== null && $newClockOutAt !== null && $newClockOutAt->lessThanOrEqualTo($newClockInAt)) {
                throw ValidationException::withMessages([
                    'clock_out_time' => ['Jam pulang harus setelah jam masuk.'],
                ]);
            }

            $timeUpdates = [];
            $oldValues = [$phase => VerificationStatus::REJECTED->value];
            $newValues = [$phase => VerificationStatus::APPROVED->value];

            if (! empty($validated['clock_in_time']) && $newClockInAt !== null) {
                $oldValues['clock_in_at'] = $locked->clock_in_at?->toIso8601String();
                $newValues['clock_in_at'] = $newClockInAt->toIso8601String();
                $timeUpdates['clock_in_at'] = $newClockInAt;

                $isNonEffective = in_array('OFF_DAY_ATTENDANCE', $locked->clock_in_anomaly_flags ?? [], true);
                $isDinas = $locked->leaveRequest?->type === LeaveType::DINAS_LUAR
                    && $locked->leaveRequest->scheduled_start_time !== null;

                $effectiveStart = $isDinas
                    ? CarbonImmutable::parse("{$workDate} {$locked->leaveRequest->scheduled_start_time}", $tz)
                    : ($locked->schedule_start_time !== null
                        ? CarbonImmutable::parse("{$workDate} {$locked->schedule_start_time}", $tz)
                        : $this->scheduleResolver->effectiveStartTime($workDate, $tz, $locked->shift, $locked->leaveRequest));

                if ($isNonEffective && ! $isDinas) {
                    $timeUpdates['late_minutes'] = 0;
                    $oldValues['late_minutes'] = $locked->late_minutes;
                    $newValues['late_minutes'] = 0;
                } elseif ($effectiveStart !== null) {
                    $shift = $locked->getRelationValue('shift');
                    $grace = $locked->grace_period_minutes ?? ($shift instanceof Shift ? $shift->grace_period_minutes : 10);
                    $localIn = $newClockInAt->setTimezone($tz);
                    $lateLimit = $effectiveStart->addMinutes($grace);
                    $timeUpdates['late_minutes'] = $localIn->greaterThan($lateLimit)
                        ? max(1, (int) ceil(($effectiveStart->diffInSeconds($localIn) - (int) $grace * 60) / 60))
                        : 0;
                    $oldValues['late_minutes'] = $locked->late_minutes;
                    $newValues['late_minutes'] = $timeUpdates['late_minutes'];
                }
            }

            if (! empty($validated['clock_out_time']) && $newClockOutAt !== null) {
                $oldValues['clock_out_at'] = $locked->clock_out_at?->toIso8601String();
                $newValues['clock_out_at'] = $newClockOutAt->toIso8601String();
                $timeUpdates['clock_out_at'] = $newClockOutAt;

                $timeUpdates['early_leave_minutes'] = $this->earlyLeaveMinutesFor($locked, $newClockOutAt, $tz);
                $oldValues['early_leave_minutes'] = $locked->early_leave_minutes;
                $newValues['early_leave_minutes'] = $timeUpdates['early_leave_minutes'];
            }

            if ($phase === 'clock_in') {
                $newerExists = AttendanceLog::query()
                    ->where('user_id', $locked->user_id)
                    ->whereDate('work_date', $workDate)
                    ->where('attempt_no', '>', $locked->attempt_no)
                    ->lockForUpdate()
                    ->exists();

                $activeOtherExists = AttendanceLog::query()
                    ->where('user_id', $locked->user_id)
                    ->whereDate('work_date', $workDate)
                    ->where('is_active_attempt', 1)
                    ->where('id', '!=', $locked->id)
                    ->lockForUpdate()
                    ->exists();

                if ($newerExists || $activeOtherExists || $this->scheduleResolver->hasApprovedTimeOff($locked->user_id, $workDate)) {
                    return ['conflict' => true, 'attendance' => null];
                }

                $this->helper->cancelPendingLeaveDayOnPresence($locked->user_id, $workDate);
                $locked->update(array_merge([
                    'clock_in_status' => VerificationStatus::APPROVED,
                    'clock_in_reject_reason' => null,
                    'is_active_attempt' => 1,
                    'clock_in_reviewed_by' => $actor->id,
                    'clock_in_reviewed_at' => now('UTC'),
                ], $timeUpdates));
            } else {
                $locked->update(array_merge([
                    'clock_out_status' => VerificationStatus::APPROVED,
                    'clock_out_reject_reason' => null,
                    'clock_out_reviewed_by' => $actor->id,
                    'clock_out_reviewed_at' => now('UTC'),
                ], $timeUpdates));
            }

            $this->syncCollectiveLeaveFor($locked->user, $workDate);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'attendance_logs',
                recordId: $locked->id,
                action: AuditAction::CORRECT_STATUS,
                oldValues: $oldValues,
                newValues: $newValues,
                reason: $reason,
            );

            return ['conflict' => false, 'attendance' => $locked->fresh()];
        });

        if ($result['conflict']) {
            return response()->json([
                'message' => 'Koreksi ditolak karena sudah ada percobaan lebih baru, baris aktif lain, atau cuti/izin/sakit APPROVED.',
            ], 409);
        }

        return response()->json(['attendance' => $result['attendance']]);
    }

    public function correctVisitStatus(Request $request, SalesVisit $salesVisit): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($salesVisit->user_id === $actor->id) {
            abort(403, 'Dilarang mengoreksi status kunjungan milik sendiri.');
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $reason = trim((string) $validated['reason']);

        $result = DB::transaction(function () use ($salesVisit, $actor, $reason): array {
            $locked = SalesVisit::query()
                ->with('user')
                ->whereKey($salesVisit->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->verification_status !== VerificationStatus::REJECTED) {
                throw ValidationException::withMessages([
                    'visit' => ['Hanya kunjungan berstatus REJECTED yang dapat dikoreksi.'],
                ]);
            }

            $visitDate = $locked->visit_date->toDateString();
            if ($this->scheduleResolver->hasApprovedTimeOff($locked->user_id, $visitDate)) {
                return ['conflict' => true, 'visit' => null];
            }

            $locked->update([
                'verification_status' => VerificationStatus::APPROVED,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now('UTC'),
                'reject_reason' => null,
            ]);

            $this->helper->cancelPendingLeaveDayOnPresence($locked->user_id, $visitDate);
            $this->syncCollectiveLeaveFor($locked->user, $visitDate);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'sales_visits',
                recordId: $locked->id,
                action: AuditAction::CORRECT_STATUS,
                oldValues: ['verification_status' => VerificationStatus::REJECTED->value],
                newValues: ['verification_status' => VerificationStatus::APPROVED->value],
                reason: $reason,
            );

            return ['conflict' => false, 'visit' => $locked->fresh()];
        });

        if ($result['conflict']) {
            return response()->json([
                'message' => 'Koreksi ditolak karena terdapat Cuti/Izin/Sakit APPROVED pada tanggal tersebut.',
            ], 409);
        }

        return response()->json(['visit' => $result['visit']]);
    }

    public function reviewVisit(Request $request, SalesVisit $salesVisit): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($salesVisit->user_id === $actor->id) {
            abort(403, 'Dilarang memverifikasi kunjungan milik sendiri.');
        }

        $validated = $request->validate([
            'decision' => ['required', 'in:APPROVED,REJECTED'],
            'reject_reason' => ['nullable', 'string', 'max:500'],
            'visit_out_at' => ['nullable', 'date'],
        ]);

        $decision = VerificationStatus::from((string) $validated['decision']);
        $rejectReason = trim((string) ($validated['reject_reason'] ?? ''));
        if ($decision === VerificationStatus::REJECTED && $rejectReason === '') {
            throw ValidationException::withMessages([
                'reject_reason' => ['Alasan penolakan wajib diisi.'],
            ]);
        }

        $updatedVisit = DB::transaction(function () use ($salesVisit, $actor, $decision, $rejectReason, $validated): SalesVisit {
            $locked = SalesVisit::query()
                ->with(['user', 'outletLocation'])
                ->whereKey($salesVisit->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->visit_status === VisitStatus::IN_PROGRESS) {
                throw ValidationException::withMessages([
                    'visit' => ['Kunjungan masih berjalan. Tunggu Visit Out sebelum meninjau.'],
                ]);
            }

            if ($locked->visit_status === VisitStatus::CANCELLED) {
                throw ValidationException::withMessages([
                    'visit' => ['Kunjungan yang sudah dibatalkan tidak dapat diverifikasi.'],
                ]);
            }

            if ($locked->verification_status !== VerificationStatus::PENDING_REVIEW) {
                throw ValidationException::withMessages([
                    'visit' => ['Status kunjungan tidak lagi PENDING_REVIEW.'],
                ]);
            }

            $updates = [
                'verification_status' => $decision,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now('UTC'),
                'reject_reason' => $decision === VerificationStatus::REJECTED ? $rejectReason : null,
            ];

            if ($decision === VerificationStatus::APPROVED && $locked->visit_out_at === null && ! empty($validated['visit_out_at'])) {
                $outAt = CarbonImmutable::parse((string) $validated['visit_out_at'], $locked->outletLocation->timezone)->utc();
                if ($locked->visit_in_at !== null && $outAt->lessThanOrEqualTo($locked->visit_in_at)) {
                    throw ValidationException::withMessages([
                        'visit_out_at' => ['Jam selesai kunjungan harus setelah jam mulai.'],
                    ]);
                }
                $updates['visit_out_at'] = $outAt;
                $updates['duration_minutes'] = $locked->visit_in_at !== null
                    ? (int) $locked->visit_in_at->diffInMinutes($outAt)
                    : null;
            }

            $locked->update($updates);
            $this->syncCollectiveLeaveFor($locked->user, $locked->visit_date->toDateString());

            return $locked->fresh();
        });

        if ($decision === VerificationStatus::REJECTED) {
            $owner = $salesVisit->user;
            Mail::to($owner->email)->queue(new AttendanceRejectedMail(
                employeeName: $owner->name,
                dateLabel: $salesVisit->visit_date->toDateString(),
                phaseLabel: 'Kunjungan Sales',
                rejectReason: $rejectReason,
            ));
        }

        return response()->json(['visit' => $updatedVisit]);
    }

    public function bulkApprove(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.kind' => ['required', 'in:attendance,visit'],
            'items.*.id' => ['required', 'integer'],
            'items.*.phase' => ['nullable', 'in:clock_in,clock_out'],
        ]);

        $approved = 0;

        DB::transaction(function () use ($validated, $actor, &$approved): void {
            foreach ($validated['items'] as $item) {
                if ($item['kind'] === 'attendance') {
                    $log = AttendanceLog::query()->lockForUpdate()->find((int) $item['id']);
                    if ($log === null || $log->user_id === $actor->id || $this->linkedDinasIsPending($log)) {
                        continue;
                    }
                    $phase = (string) ($item['phase'] ?? 'clock_in');
                    $flags = $phase === 'clock_in' ? ($log->clock_in_anomaly_flags ?? []) : ($log->clock_out_anomaly_flags ?? []);
                    if (array_intersect($flags, self::BULK_EXCLUDED_FLAGS) !== []) {
                        continue;
                    }
                    if ($phase === 'clock_in' && $log->clock_in_status === VerificationStatus::PENDING_REVIEW) {
                        $log->update([
                            'clock_in_status' => VerificationStatus::APPROVED,
                            'clock_in_reviewed_by' => $actor->id,
                            'clock_in_reviewed_at' => now('UTC'),
                        ]);
                        $this->syncCollectiveLeaveFor($log->user, $log->work_date->toDateString());
                        $approved++;
                    } elseif ($phase === 'clock_out' && $log->clock_out_status === VerificationStatus::PENDING_REVIEW) {
                        $log->update([
                            'clock_out_status' => VerificationStatus::APPROVED,
                            'clock_out_reviewed_by' => $actor->id,
                            'clock_out_reviewed_at' => now('UTC'),
                        ]);
                        $this->syncCollectiveLeaveFor($log->user, $log->work_date->toDateString());
                        $approved++;
                    }
                } else {
                    $visit = SalesVisit::query()->lockForUpdate()->find((int) $item['id']);
                    if ($visit === null
                        || $visit->user_id === $actor->id
                        || in_array($visit->visit_status, [VisitStatus::IN_PROGRESS, VisitStatus::CANCELLED], true)) {
                        continue;
                    }
                    if (array_intersect($visit->anomaly_flags ?? [], self::BULK_EXCLUDED_FLAGS) !== []) {
                        continue;
                    }
                    if ($visit->verification_status === VerificationStatus::PENDING_REVIEW) {
                        $visit->update([
                            'verification_status' => VerificationStatus::APPROVED,
                            'reviewed_by' => $actor->id,
                            'reviewed_at' => now('UTC'),
                        ]);
                        $this->syncCollectiveLeaveFor($visit->user, $visit->visit_date->toDateString());
                        $approved++;
                    }
                }
            }
        });

        return response()->json(['approved_count' => $approved]);
    }

    private function linkedDinasIsPending(AttendanceLog $log): bool
    {
        if ($log->leave_request_id === null) {
            return false;
        }

        return LeaveRequest::query()
            ->whereKey($log->leave_request_id)
            ->first()?->status === LeaveStatus::PENDING;
    }

    /**
     * Non-effective days (COLLECTIVE_LEAVE / OFF_DAY_ATTENDANCE) never carry
     * EARLY_LEAVE unless a DINAS_LUAR agenda extends the effective window.
     */
    private function earlyLeaveMinutesFor(AttendanceLog $log, CarbonImmutable $clockOutUtc, string $timezone): int
    {
        $flags = [
            ...($log->clock_in_anomaly_flags ?? []),
            ...($log->clock_out_anomaly_flags ?? []),
        ];
        $isNonEffective = in_array('OFF_DAY_ATTENDANCE', $flags, true);
        $isDinas = $log->leaveRequest?->type === LeaveType::DINAS_LUAR
            && $log->leaveRequest->scheduled_start_time !== null;

        if ($isNonEffective && ! $isDinas) {
            return 0;
        }

        $effectiveEnd = $this->effectiveEndForLog($log, $log->work_date->toDateString(), $timezone);

        if ($effectiveEnd === null) {
            return 0;
        }

        $localOut = $clockOutUtc->setTimezone($timezone);

        return $localOut->lessThan($effectiveEnd)
            ? (int) ceil($localOut->diffInSeconds($effectiveEnd) / 60)
            : 0;
    }

    /**
     * Snapshot-aware effective end time: schedule_end_time wins, then a DINAS_LUAR
     * scheduled start + shift duration can extend it (PRD US-008).
     */
    private function effectiveEndForLog(AttendanceLog $log, string $date, string $timezone): ?CarbonImmutable
    {
        $snapshotEnd = $log->schedule_end_time !== null
            ? CarbonImmutable::parse("{$date} {$log->schedule_end_time}", $timezone)
            : null;

        $effectiveEnd = $snapshotEnd
            ?? $this->scheduleResolver->effectiveEndTime($date, $timezone, $log->shift, $log->leaveRequest);

        $dinas = $log->leaveRequest;

        if ($dinas === null || $dinas->type !== LeaveType::DINAS_LUAR || $dinas->scheduled_start_time === null) {
            return $effectiveEnd;
        }

        $dinasStart = CarbonImmutable::parse("{$date} {$dinas->scheduled_start_time}", $timezone);
        $durationSeconds = 8 * 3600;

        if ($log->schedule_start_time !== null && $log->schedule_end_time !== null) {
            $snapshotStart = CarbonImmutable::parse("{$date} {$log->schedule_start_time}", $timezone);
            $durationSeconds = max(3600, (int) $snapshotStart->diffInSeconds(CarbonImmutable::parse("{$date} {$log->schedule_end_time}", $timezone)));
        }

        $dinasEnd = $dinasStart->addSeconds($durationSeconds);

        return $effectiveEnd === null || $dinasEnd->greaterThan($effectiveEnd)
            ? $dinasEnd
            : $effectiveEnd;
    }

    /** PRD US-008: any HR decision touching a COLLECTIVE_LEAVE date refreshes the yearly deduction. */
    private function syncCollectiveLeaveFor(User $user, string $date): void
    {
        $this->balanceService->syncCollectiveLeaveForYear(CarbonImmutable::parse($date)->year, $user);
    }
}
