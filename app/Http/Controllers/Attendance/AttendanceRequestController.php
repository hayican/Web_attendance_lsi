<?php

namespace App\Http\Controllers\Attendance;

use App\Enums\AttendanceSource;
use App\Enums\AuditAction;
use App\Enums\HolidayType;
use App\Enums\LeaveStatus;
use App\Enums\LeaveType;
use App\Enums\VerificationStatus;
use App\Http\Controllers\Controller;
use App\Models\AttendanceLog;
use App\Models\AttendanceRequest;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestDay;
use App\Models\Shift;
use App\Models\User;
use App\Notifications\StatusChangedNotification;
use App\Services\AuditLogger;
use App\Services\ImageEvidenceService;
use App\Services\LeaveBalanceService;
use App\Services\ScheduleResolverService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AttendanceRequestController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ImageEvidenceService $imageEvidence,
        private readonly ScheduleResolverService $scheduleResolver,
        private readonly LeaveBalanceService $balanceService,
    ) {}

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->loadMissing('officeLocation');
        $timezone = $user->officeLocation->timezone;
        $today = CarbonImmutable::now('UTC')->setTimezone($timezone)->startOfDay();

        $validated = $request->validate([
            'work_date' => ['required', 'date_format:Y-m-d'],
            'request_type' => ['required', Rule::in(['CLOCK_IN', 'CLOCK_OUT', 'BOTH'])],
            'clock_in_time' => ['nullable', 'date_format:H:i'],
            'clock_out_time' => ['nullable', 'date_format:H:i'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'attachments' => ['nullable', 'array', 'max:10'],
            'attachments.*' => ['file', 'mimes:jpg,jpeg,png,pdf', 'max:2048'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:2048'],
        ]);

        $files = array_values(array_filter([
            ...($request->file('attachments') ?? []),
            $request->file('attachment'),
        ]));

        if ($files === []) {
            throw ValidationException::withMessages(['attachments' => ['Minimal 1 lampiran wajib diunggah.']]);
        }

        if (count($files) > 10) {
            throw ValidationException::withMessages(['attachments' => ['Maksimal 10 lampiran per pengajuan.']]);
        }

        $workDate = CarbonImmutable::parse((string) $validated['work_date'], $timezone)->startOfDay();

        if ($workDate->lt($today->subDays(7)) || $workDate->gt($today)) {
            throw ValidationException::withMessages([
                'work_date' => ['Tanggal pengajuan harus dalam 7 hari terakhir sampai hari ini.'],
            ]);
        }

        $type = (string) $validated['request_type'];
        $this->assertTimes($type, $validated);

        $dateStr = $workDate->toDateString();
        $this->assertNoConflicts($user, $dateStr, $type);

        $activeLog = $this->activeLog($user->id, $dateStr);

        if ($type === 'CLOCK_OUT') {
            if ($activeLog === null || $activeLog->clock_in_at === null) {
                throw ValidationException::withMessages(['request_type' => ['Belum ada Clock-In aktif untuk tanggal ini.']]);
            }

            if (in_array($activeLog->clock_out_status, [VerificationStatus::AUTO_APPROVED, VerificationStatus::APPROVED], true)) {
                throw ValidationException::withMessages(['request_type' => ['Clock-Out sudah sah dan tidak dapat diajukan ulang.']]);
            }

            $clockInLocal = $activeLog->clock_in_at->setTimezone($timezone);
            $requestedOut = CarbonImmutable::parse($dateStr.' '.(string) $validated['clock_out_time'], $timezone);

            if ($requestedOut->lte($clockInLocal)) {
                throw ValidationException::withMessages(['clock_out_time' => ['Jam Clock-Out harus setelah Clock-In.']]);
            }
        }

        $schedule = $this->scheduleResolver->resolveOrCreateSchedule($user, $dateStr);
        $shift = ($schedule !== null && ! $schedule->is_day_off) ? $schedule->shift : null;

        if ($shift !== null) {
            $shiftStart = substr((string) $shift->start_time, 0, 5);
            $shiftEnd = substr((string) $shift->end_time, 0, 5);

            if (isset($validated['clock_in_time']) && ((string) $validated['clock_in_time'] < $shiftStart || (string) $validated['clock_in_time'] > $shiftEnd)) {
                throw ValidationException::withMessages([
                    'clock_in_time' => ["Jam Clock-In harus dalam rentang shift {$shiftStart}–{$shiftEnd}."],
                ]);
            }

            if (isset($validated['clock_out_time']) && ((string) $validated['clock_out_time'] < $shiftStart || (string) $validated['clock_out_time'] > $shiftEnd)) {
                throw ValidationException::withMessages([
                    'clock_out_time' => ["Jam Clock-Out harus dalam rentang shift {$shiftStart}–{$shiftEnd}."],
                ]);
            }
        }

        $paths = [];
        foreach ($files as $file) {
            $path = $file->storeAs(
                'attendance-requests/'.$user->id,
                uniqid('req_', true).'.'.$file->getClientOriginalExtension(),
                'local',
            );

            if ($path === false) {
                throw ValidationException::withMessages(['attachments' => ['Gagal menyimpan lampiran.']]);
            }

            $paths[] = $path;
        }

        $created = AttendanceRequest::query()->create([
            'user_id' => $user->id,
            'work_date' => $dateStr,
            'request_type' => $type,
            'clock_in_time' => $validated['clock_in_time'] ?? null,
            'clock_out_time' => $validated['clock_out_time'] ?? null,
            'reason' => trim((string) ($validated['reason'] ?? '')),
            'attachment_path' => $paths[0],
            'attachment_paths' => $paths,
            'status' => 'PENDING',
            'attendance_log_id' => $type === 'CLOCK_OUT' ? $activeLog?->id : null,
        ]);

        return response()->json([
            'attendance_request' => $this->serialize($created),
            'attachment_url' => $this->imageEvidence->signedUrl($paths[0]),
            'attachment_urls' => array_map(fn (string $path): string => $this->imageEvidence->signedUrl($path), $paths),
        ], 201);
    }

    public function cancel(Request $request, AttendanceRequest $attendanceRequest): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($attendanceRequest->user_id !== $user->id) {
            abort(403);
        }

        if ($attendanceRequest->status !== 'PENDING') {
            throw ValidationException::withMessages(['status' => ['Hanya pengajuan PENDING yang dapat dibatalkan.']]);
        }

        $attendanceRequest->update(['status' => 'CANCELLED']);

        return response()->json(['attendance_request' => $this->serialize($attendanceRequest->fresh())]);
    }

    public function approve(Request $request, AttendanceRequest $attendanceRequest): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($attendanceRequest->user_id === $actor->id) {
            abort(403, 'Dilarang menyetujui pengajuan milik sendiri.');
        }

        $updated = DB::transaction(function () use ($attendanceRequest, $actor): AttendanceRequest {
            $locked = AttendanceRequest::query()->whereKey($attendanceRequest->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'PENDING') {
                throw ValidationException::withMessages(['status' => ['Pengajuan sudah diproses.']]);
            }

            $user = User::query()->with('officeLocation')->findOrFail($locked->user_id);
            $timezone = $user->officeLocation->timezone;
            $dateStr = $locked->work_date->toDateString();

            $this->assertNoConflicts($user, $dateStr, $locked->request_type, $locked->id);
            $log = $this->applyAttendance($user, $locked, $timezone);

            LeaveRequestDay::query()
                ->where('user_id', $user->id)
                ->whereDate('leave_date', $dateStr)
                ->where('status', 'PENDING')
                ->update([
                    'status' => 'CANCELLED',
                    'cancelled_by' => $actor->id,
                    'cancelled_at' => now('UTC'),
                    'cancel_reason' => 'Disetujui HR melalui pengajuan absensi.',
                    'updated_at' => now('UTC'),
                ]);

            $isCollective = Holiday::query()
                ->whereDate('holiday_date', $dateStr)
                ->where('holiday_type', HolidayType::COLLECTIVE_LEAVE)
                ->where(fn ($query) => $query->whereNull('location_id')->orWhere('location_id', $user->office_location_id))
                ->exists();

            if ($isCollective) {
                $this->balanceService->recalculateLeaveRequestDays($dateStr, $user->id);
            }

            $locked->update([
                'status' => 'APPROVED',
                'reviewed_by' => $actor->id,
                'reviewed_at' => now('UTC'),
                'attendance_log_id' => $log->id,
            ]);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'attendance_requests',
                recordId: $locked->id,
                action: AuditAction::CORRECT_STATUS,
                oldValues: ['status' => 'PENDING'],
                newValues: ['status' => 'APPROVED', 'attendance_log_id' => $log->id],
                reason: $locked->reason,
            );

            $user->notify(new StatusChangedNotification(
                title: 'Pengajuan absensi disetujui',
                message: 'Pengajuan absensi Anda untuk '.$dateStr.' telah disetujui HR.',
                url: route('leave.index', absolute: false),
            ));

            return $locked->fresh(['user', 'reviewer', 'attendanceLog']);
        });

        return response()->json(['attendance_request' => $this->serialize($updated)]);
    }

    public function reject(Request $request, AttendanceRequest $attendanceRequest): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($attendanceRequest->user_id === $actor->id) {
            abort(403, 'Dilarang menolak pengajuan milik sendiri.');
        }

        $validated = $request->validate([
            'reject_reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        if ($attendanceRequest->status !== 'PENDING') {
            throw ValidationException::withMessages(['status' => ['Pengajuan sudah diproses.']]);
        }

        $attendanceRequest->update([
            'status' => 'REJECTED',
            'reject_reason' => trim((string) $validated['reject_reason']),
            'reviewed_by' => $actor->id,
            'reviewed_at' => now('UTC'),
        ]);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'attendance_requests',
            recordId: $attendanceRequest->id,
            action: AuditAction::UPDATE,
            oldValues: ['status' => 'PENDING'],
            newValues: ['status' => 'REJECTED', 'reject_reason' => $validated['reject_reason']],
        );

        $attendanceRequest->user->notify(new StatusChangedNotification(
            title: 'Pengajuan absensi ditolak',
            message: 'Pengajuan absensi Anda ditolak: '.trim((string) $validated['reject_reason']),
            url: route('leave.index', absolute: false),
        ));

        return response()->json(['attendance_request' => $this->serialize($attendanceRequest->fresh(['user', 'reviewer']))]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function assertTimes(string $type, array $validated): void
    {
        if (in_array($type, ['CLOCK_IN', 'BOTH'], true) && empty($validated['clock_in_time'])) {
            throw ValidationException::withMessages(['clock_in_time' => ['Jam Clock-In wajib diisi.']]);
        }

        if (in_array($type, ['CLOCK_OUT', 'BOTH'], true) && empty($validated['clock_out_time'])) {
            throw ValidationException::withMessages(['clock_out_time' => ['Jam Clock-Out wajib diisi.']]);
        }

        if ($type === 'BOTH' && (string) $validated['clock_out_time'] <= (string) $validated['clock_in_time']) {
            throw ValidationException::withMessages(['clock_out_time' => ['Jam Clock-Out harus setelah Clock-In.']]);
        }
    }

    private function assertNoConflicts(User $user, string $date, string $type, ?int $ignoreRequestId = null): void
    {
        $hasLeave = LeaveRequest::query()
            ->where('user_id', $user->id)
            ->where('status', LeaveStatus::APPROVED)
            ->whereIn('type', [LeaveType::CUTI, LeaveType::IZIN, LeaveType::SAKIT])
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date)
            ->exists();

        if ($hasLeave) {
            throw ValidationException::withMessages(['work_date' => ['Tanggal ini sudah memiliki Cuti/Izin/Sakit yang disetujui.']]);
        }

        $hasPending = AttendanceRequest::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $date)
            ->where('status', 'PENDING')
            ->when($ignoreRequestId !== null, fn ($query) => $query->whereKeyNot($ignoreRequestId))
            ->exists();

        if ($hasPending) {
            throw ValidationException::withMessages(['work_date' => ['Sudah ada pengajuan absensi PENDING di tanggal ini.']]);
        }

        $activeLog = $this->activeLog($user->id, $date);

        if (in_array($type, ['CLOCK_IN', 'BOTH'], true) && $activeLog !== null) {
            throw ValidationException::withMessages(['request_type' => ['Sudah ada absensi aktif di tanggal ini.']]);
        }
    }

    private function activeLog(int $userId, string $date): ?AttendanceLog
    {
        return AttendanceLog::query()
            ->where('user_id', $userId)
            ->whereDate('work_date', $date)
            ->where('is_active_attempt', 1)
            ->latest('attempt_no')
            ->first();
    }

    private function applyAttendance(User $user, AttendanceRequest $request, string $timezone): AttendanceLog
    {
        $date = $request->work_date->toDateString();
        $shift = $this->resolveShift($user, $date);
        $effectiveStart = $this->scheduleResolver->effectiveStartTime($date, $timezone, $shift);
        $effectiveEnd = $this->scheduleResolver->effectiveEndTime($date, $timezone, $shift);
        $log = $request->request_type === 'CLOCK_OUT'
            ? AttendanceLog::query()->whereKey($request->attendance_log_id)->lockForUpdate()->first()
            : null;

        if ($request->request_type === 'CLOCK_OUT' && $log === null) {
            throw ValidationException::withMessages(['request_type' => ['Clock-In aktif tidak ditemukan.']]);
        }

        if ($log === null) {
            $clockIn = CarbonImmutable::parse($date.' '.(string) $request->clock_in_time, $timezone);
            $lateMinutes = 0;
            if ($effectiveStart !== null && $clockIn->greaterThan($effectiveStart->addMinutes($shift->grace_period_minutes ?? 10))) {
                $lateMinutes = max(1, (int) ceil($clockIn->diffInMinutes($effectiveStart->addMinutes($shift->grace_period_minutes ?? 10))));
            }

            $log = AttendanceLog::query()->create([
                'user_id' => $user->id,
                'location_id' => $user->office_location_id,
                'shift_id' => $shift?->id,
                'source' => AttendanceSource::MANUAL_HR,
                'work_date' => $date,
                'attempt_no' => (int) AttendanceLog::query()->where('user_id', $user->id)->whereDate('work_date', $date)->max('attempt_no') + 1,
                'is_active_attempt' => 1,
                'clock_in_at' => $clockIn->utc(),
                'clock_in_status' => VerificationStatus::APPROVED,
                'clock_in_notes' => $request->reason,
                'schedule_start_time' => $effectiveStart?->format('H:i:s'),
                'schedule_end_time' => $effectiveEnd?->format('H:i:s'),
                'late_minutes' => $lateMinutes,
            ]);
        }

        if (in_array($request->request_type, ['CLOCK_OUT', 'BOTH'], true)) {
            $clockOut = CarbonImmutable::parse($date.' '.(string) $request->clock_out_time, $timezone);
            $earlyLeave = 0;
            if ($effectiveEnd !== null && $clockOut->lessThan($effectiveEnd)) {
                $earlyLeave = max(1, (int) ceil($clockOut->diffInMinutes($effectiveEnd)));
            }

            $flags = array_values(array_filter(
                $log->clock_out_anomaly_flags ?? [],
                fn (string $flag): bool => $flag !== 'MISSED_CLOCK_OUT',
            ));

            $log->update([
                'clock_out_at' => $clockOut->utc(),
                'clock_out_status' => VerificationStatus::APPROVED,
                'clock_out_notes' => $request->reason,
                'early_leave_minutes' => $earlyLeave,
                'clock_out_anomaly_flags' => $flags !== [] ? $flags : null,
            ]);
        }

        return $log->fresh();
    }

    private function resolveShift(User $user, string $date): ?Shift
    {
        $schedule = $user->shiftSchedules()->with('shift')->whereDate('work_date', $date)->first();

        if ($schedule?->shift !== null) {
            return $schedule->shift;
        }

        $pattern = $user->defaultShiftPattern;
        $isoDay = CarbonImmutable::parse($date)->dayOfWeekIso;
        $shiftId = $pattern?->shiftIdForIsoDay($isoDay);

        return $shiftId !== null ? Shift::query()->find($shiftId) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(AttendanceRequest $request): array
    {
        $arr = $request->toArray();
        $paths = is_array($request->attachment_paths) ? $request->attachment_paths : ($request->attachment_path !== null ? [$request->attachment_path] : []);
        $arr['attachment_url'] = $paths !== [] ? $this->imageEvidence->signedUrl($paths[0]) : null;
        $arr['attachment_urls'] = array_map(fn (string $path): string => $this->imageEvidence->signedUrl($path), $paths);

        return $arr;
    }
}
