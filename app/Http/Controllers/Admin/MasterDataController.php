<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AuditAction;
use App\Enums\HolidayType;
use App\Enums\LeaveStatus;
use App\Enums\LeaveType;
use App\Enums\LocationStatus;
use App\Enums\LocationType;
use App\Enums\ScheduleSource;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Enums\VisitStatus;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureSingleSession;
use App\Models\ActivityCategory;
use App\Models\AttendanceLog;
use App\Models\AuditLog;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\Location;
use App\Models\SalesVisit;
use App\Models\Shift;
use App\Models\ShiftPattern;
use App\Models\TalentaMapping;
use App\Models\User;
use App\Models\UserShiftSchedule;
use App\Notifications\StatusChangedNotification;
use App\Services\AuditLogger;
use App\Services\CsvSanitizer;
use App\Services\ImageEvidenceService;
use App\Services\LeaveBalanceService;
use App\Services\LoginThrottleService;
use App\Services\ShiftScheduleGeneratorService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class MasterDataController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly LeaveBalanceService $balanceService,
        private readonly ShiftScheduleGeneratorService $scheduleGenerator,
        private readonly LoginThrottleService $loginThrottle,
        private readonly CsvSanitizer $csvSanitizer,
        private readonly ImageEvidenceService $imageEvidence,
    ) {}

    public function index(): Response
    {
        $nowUtc = CarbonImmutable::now('UTC');
        $nowJakarta = $nowUtc->setTimezone('Asia/Jakarta');
        $currentYear = (int) $nowJakarta->year;
        $activeHrCount = User::query()
            ->where('role', UserRole::HR_ADMIN)
            ->where('is_active', true)
            ->count();

        $userModels = User::query()
            ->with([
                'officeLocation:id,name,timezone',
                'defaultShiftPattern:id,name',
                'leaveBalances' => fn ($q) => $q->where('year', $currentYear),
            ])
            ->orderBy('name')
            ->get();

        $userMeta = [];
        $officeUserIds = [];
        $salesUserIds = [];
        foreach ($userModels as $u) {
            $userMeta[$u->id] = [
                'role' => $u->role,
                'timezone' => $u->officeLocation->timezone ?? 'Asia/Jakarta',
            ];
            if ($u->role === UserRole::EMPLOYEE_OFFICE) {
                $officeUserIds[] = $u->id;
            } elseif ($u->role === UserRole::EMPLOYEE_SALES) {
                $salesUserIds[] = $u->id;
            }
        }

        $users = $userModels->map(function (User $u): array {
            $arr = $u->toArray();
            $arr['join_date'] = $u->join_date->toDateString();
            $arr['reference_photo_signed_url'] = $u->reference_photo_url !== null
                ? $this->imageEvidence->signedUrl($u->reference_photo_url)
                : null;

            return $arr;
        });

        $windowStart = $nowJakarta->subDays(35)->toDateString();
        $collectiveDates = Holiday::query()
            ->where('holiday_type', HolidayType::COLLECTIVE_LEAVE)
            ->whereDate('holiday_date', '>=', $windowStart)
            ->get(['holiday_date'])
            ->mapWithKeys(fn (Holiday $h): array => [$h->holiday_date->toDateString() => true])
            ->all();

        $usedOrigins = UserShiftSchedule::query()
            ->whereNotNull('compensation_source_date')
            ->whereDate('compensation_source_date', '>=', $windowStart)
            ->get(['user_id', 'compensation_source_date'])
            ->mapWithKeys(fn (UserShiftSchedule $s): array => [
                $s->user_id.'|'.($s->compensation_source_date?->toDateString() ?? '') => true,
            ])
            ->all();

        $eligibleGantiHariOrigins = [];
        $seenOrigins = [];

        $appendOrigin = function (int $userId, string $sourceDate, string $sourceType, int $sourceId) use (
            $userMeta,
            $nowUtc,
            $collectiveDates,
            $usedOrigins,
            &$seenOrigins,
            &$eligibleGantiHariOrigins
        ): void {
            $key = $userId.'|'.$sourceDate;
            if (isset($seenOrigins[$key]) || isset($usedOrigins[$key]) || isset($collectiveDates[$sourceDate])) {
                return;
            }

            $tz = $userMeta[$userId]['timezone'] ?? 'Asia/Jakarta';
            $todayLocal = $nowUtc->setTimezone($tz)->toDateString();
            $deadline = $this->gantiHariDeadline($sourceDate, $tz);
            if ($sourceDate > $todayLocal || $deadline < $todayLocal) {
                return;
            }

            $seenOrigins[$key] = true;
            $eligibleGantiHariOrigins[] = [
                'user_id' => $userId,
                'source_date' => $sourceDate,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'deadline_date' => $deadline,
            ];
        };

        if ($officeUserIds !== []) {
            $offDayLogs = AttendanceLog::query()
                ->whereIn('user_id', $officeUserIds)
                ->whereDate('work_date', '>=', $windowStart)
                ->where('clock_in_status', VerificationStatus::APPROVED)
                ->where('clock_out_status', VerificationStatus::APPROVED)
                ->whereNotNull('clock_out_at')
                ->where('is_active_attempt', 1)
                ->orderByDesc('work_date')
                ->get(['id', 'user_id', 'work_date', 'clock_in_anomaly_flags']);

            foreach ($offDayLogs as $log) {
                if (! in_array('OFF_DAY_ATTENDANCE', $log->clock_in_anomaly_flags ?? [], true)) {
                    continue;
                }
                $appendOrigin($log->user_id, $log->work_date->toDateString(), 'ATTENDANCE_LOG', $log->id);
            }
        }

        if ($salesUserIds !== []) {
            $offDayVisits = SalesVisit::query()
                ->whereIn('user_id', $salesUserIds)
                ->whereDate('visit_date', '>=', $windowStart)
                ->where('verification_status', VerificationStatus::APPROVED)
                ->whereIn('visit_status', [VisitStatus::COMPLETED->value, VisitStatus::AUTO_CLOSED->value])
                ->orderByDesc('visit_date')
                ->get(['id', 'user_id', 'visit_date', 'anomaly_flags']);

            foreach ($offDayVisits as $visit) {
                if (! in_array('OFF_DAY_ATTENDANCE', $visit->anomaly_flags ?? [], true)) {
                    continue;
                }
                $appendOrigin($visit->user_id, $visit->visit_date->toDateString(), 'SALES_VISIT', $visit->id);
            }
        }

        $upcomingGantiHari = UserShiftSchedule::query()
            ->whereNotNull('compensation_source_date')
            ->whereDate('work_date', '>=', $nowJakarta->toDateString())
            ->orderBy('work_date')
            ->get(['id', 'user_id', 'work_date', 'compensation_source_date', 'notes'])
            ->filter(function (UserShiftSchedule $schedule) use ($userMeta, $nowUtc): bool {
                $tz = $userMeta[$schedule->user_id]['timezone'] ?? 'Asia/Jakarta';

                return $schedule->work_date->toDateString() >= $nowUtc->setTimezone($tz)->toDateString();
            })
            ->values()
            ->map(fn (UserShiftSchedule $schedule): array => [
                'id' => $schedule->id,
                'user_id' => $schedule->user_id,
                'work_date' => $schedule->work_date->toDateString(),
                'compensation_source_date' => $schedule->compensation_source_date?->toDateString() ?? '',
                'notes' => $schedule->notes,
            ])
            ->all();

        return Inertia::render('admin/MasterData', [
            'currentYear' => $currentYear,
            'activeHrCount' => $activeHrCount,
            'users' => $users,
            'locations' => Location::query()->orderBy('type')->orderBy('name')->get(),
            'shifts' => Shift::query()->orderBy('code')->get(),
            'patterns' => ShiftPattern::query()->orderBy('name')->get(),
            'holidays' => Holiday::query()->with('location:id,name')->orderByDesc('holiday_date')->get(),
            'categories' => ActivityCategory::query()->orderBy('name')->get(),
            'eligibleGantiHariOrigins' => $eligibleGantiHariOrigins,
            'upcomingGantiHari' => $upcomingGantiHari,
        ]);
    }

    public function talentaMappingIndex(): Response
    {
        TalentaMapping::ensureDefaults();

        return Inertia::render('admin/TalentaMapping', [
            'mappings' => TalentaMapping::query()
                ->with('updater:id,nik,name')
                ->orderBy('mapping_key')
                ->get(),
        ]);
    }

    public function updateTalentaMapping(Request $request, TalentaMapping $talentaMapping): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $isBooleanOption = in_array($talentaMapping->mapping_key, TalentaMapping::BOOLEAN_KEYS, true);

        $validated = $request->validate([
            'mapping_value' => $isBooleanOption
                ? ['required', 'string', Rule::in(['true', 'false'])]
                : ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        $newValue = trim((string) $validated['mapping_value']);
        if (! $isBooleanOption && $this->csvSanitizer->hasFormulaPrefix($newValue)) {
            throw ValidationException::withMessages([
                'mapping_value' => ['Kode mapping tidak boleh diawali karakter formula (=, +, -, @).'],
            ]);
        }

        $old = ['mapping_value' => $talentaMapping->mapping_value, 'description' => $talentaMapping->description];
        $talentaMapping->update([
            'mapping_value' => $newValue,
            'description' => array_key_exists('description', $validated) && $validated['description'] !== null
                ? trim((string) $validated['description'])
                : $talentaMapping->description,
            'updated_by' => $actor->id,
        ]);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'talenta_mappings',
            recordId: $talentaMapping->id,
            action: AuditAction::UPDATE,
            oldValues: $old,
            newValues: ['mapping_value' => $talentaMapping->mapping_value, 'description' => $talentaMapping->description],
        );

        return response()->json(['mapping' => $talentaMapping->fresh('updater:id,nik,name')]);
    }

    public function auditLogsIndex(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->role !== UserRole::HR_ADMIN && ! $user->can_view_audit_logs) {
            abort(403, 'Anda tidak berwenang melihat riwayat audit.');
        }

        $entity = trim((string) $request->query('entity', ''));
        $action = trim((string) $request->query('action', ''));
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));
        $isFiltered = $entity !== '' || $action !== '' || $dateFrom !== '' || $dateTo !== '';

        $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $query = AuditLog::query()
            ->with('actor:id,nik,name')
            ->latest('id');

        if ($entity !== '') {
            $query->where('entity', $entity);
        }
        if ($action !== '') {
            $query->where('action', $action);
        }
        if ($dateFrom !== '') {
            $query->whereDate('created_at', '>=', $dateFrom);
        }
        if ($dateTo !== '') {
            $query->whereDate('created_at', '<=', $dateTo);
        }

        $records = $query->limit(201)->get();

        $previousHashes = [];

        if ($isFiltered && $records->isNotEmpty()) {
            $visibleIds = $records->take(200)->pluck('id')->all();
            $previousHashes = AuditLog::query()
                ->from('audit_logs as a')
                ->whereIn('a.id', $visibleIds)
                ->selectRaw('a.id, (SELECT p.row_hash FROM audit_logs p WHERE p.id < a.id ORDER BY p.id DESC LIMIT 1) AS previous_hash')
                ->get()
                ->mapWithKeys(fn (AuditLog $row): array => [
                    (int) $row->id => $row->getAttribute('previous_hash'),
                ])
                ->all();
        }

        $logs = [];

        foreach ($records as $index => $log) {
            if ($index >= 200) {
                break;
            }

            $olderHash = null;

            if ($isFiltered) {
                $olderHash = $previousHashes[$log->id] ?? null;
            } else {
                $olderHash = $records->get($index + 1)?->row_hash;
            }

            $hasHash = $log->row_hash !== null;

            if (! $hasHash) {
                $chainValid = true;
            } elseif ($log->prev_hash === null) {
                $chainValid = $olderHash === null;
            } else {
                $chainValid = $olderHash !== null && hash_equals((string) $olderHash, $log->prev_hash);
            }

            $logs[] = [
                'id' => $log->id,
                'actor' => $log->actor !== null
                    ? ['nik' => $log->actor->nik, 'name' => $log->actor->name]
                    : null,
                'entity' => $log->entity,
                'record_id' => $log->record_id,
                'action' => $log->action->value,
                'reason' => $log->reason,
                'old_values' => $log->old_values,
                'new_values' => $log->new_values,
                'prev_hash' => $log->prev_hash,
                'row_hash' => $log->row_hash,
                'has_hash' => $hasHash,
                'hash_valid' => $this->audit->verifyHash($log),
                'chain_valid' => $chainValid,
                'created_at' => $log->created_at->toIso8601String(),
            ];
        }

        return Inertia::render('admin/AuditLogs', [
            'logs' => $logs,
            'filters' => [
                'entity' => $entity,
                'action' => $action,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
            'availableEntities' => AuditLog::query()->distinct()->orderBy('entity')->pluck('entity')->values(),
            'availableActions' => array_map(fn (AuditAction $a): string => $a->value, AuditAction::cases()),
        ]);
    }

    public function storeUser(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'nik' => ['required', 'string', 'max:50', 'unique:users,nik'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', app()->isProduction() ? Password::defaults() : 'min:8'],
            'role' => ['required', Rule::enum(UserRole::class)],
            'office_location_id' => [
                'required',
                'integer',
                Rule::exists('locations', 'id')
                    ->where('type', LocationType::OFFICE->value)
                    ->where('status', LocationStatus::ACTIVE->value),
            ],
            'default_shift_pattern_id' => [
                'nullable',
                'integer',
                Rule::exists('shift_patterns', 'id')->where('is_active', true),
            ],
            'join_date' => ['required', 'date'],
            'organization' => ['nullable', 'string', 'max:150'],
            'job_position' => ['nullable', 'string', 'max:150'],
            'job_level' => ['nullable', 'string', 'max:100'],
            'employment_status' => ['nullable', 'string', 'max:50'],
            'reference_photo' => ['nullable', 'file', 'max:2048'],
        ]);

        $role = UserRole::from((string) $validated['role']);
        $patternId = $role === UserRole::EMPLOYEE_SALES
            ? null
            : (isset($validated['default_shift_pattern_id']) ? (int) $validated['default_shift_pattern_id'] : null);

        if ($role !== UserRole::EMPLOYEE_SALES && $patternId === null) {
            throw ValidationException::withMessages([
                'default_shift_pattern_id' => ['Pola jadwal kerja wajib dipilih untuk role kantor/HR.'],
            ]);
        }

        $user = DB::transaction(function () use ($request, $validated, $actor, $role, $patternId): User {
            $created = User::query()->create([
                'nik' => strtoupper(trim((string) $validated['nik'])),
                'email' => mb_strtolower(trim((string) $validated['email'])),
                'name' => trim((string) $validated['name']),
                'password' => Hash::make((string) $validated['password']),
                'must_change_password' => true,
                'role' => $role,
                'office_location_id' => (int) $validated['office_location_id'],
                'default_shift_pattern_id' => $patternId,
                'join_date' => (string) $validated['join_date'],
                'organization' => $validated['organization'] ?? null,
                'job_position' => $validated['job_position'] ?? null,
                'job_level' => $validated['job_level'] ?? null,
                'employment_status' => $validated['employment_status'] ?? null,
                'is_active' => true,
            ]);

            $created->forceFill(['email_verified_at' => now('UTC')])->save();

            if ($request->hasFile('reference_photo')) {
                $photoPath = $this->imageEvidence->storeReferencePhoto($request->file('reference_photo'), $created->id);
                $created->update(['reference_photo_url' => $photoPath]);
            }

            $nowJakarta = CarbonImmutable::now('Asia/Jakarta');
            $this->balanceService->ensureBalanceForYear($created, $nowJakarta->year, $nowJakarta);
            $this->scheduleGenerator->generateForUser($created);
            $this->audit->log(
                actorId: $actor->id,
                entity: 'users',
                recordId: $created->id,
                action: AuditAction::CREATE,
                newValues: ['nik' => $created->nik, 'role' => $created->role->value, 'office_location_id' => $created->office_location_id],
            );

            return $created;
        });

        return response()->json(['user' => $user->fresh()], 201);
    }

    public function updateUser(Request $request, User $user): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'role' => ['sometimes', Rule::enum(UserRole::class)],
            'office_location_id' => [
                'sometimes',
                'integer',
                Rule::exists('locations', 'id')
                    ->where('type', LocationType::OFFICE->value)
                    ->where('status', LocationStatus::ACTIVE->value),
            ],
            'default_shift_pattern_id' => [
                'nullable',
                'integer',
                Rule::exists('shift_patterns', 'id')->where('is_active', true),
            ],
            'join_date' => ['sometimes', 'date'],
            'is_active' => ['sometimes', 'boolean'],
            'organization' => ['nullable', 'string', 'max:150'],
            'job_position' => ['nullable', 'string', 'max:150'],
            'job_level' => ['nullable', 'string', 'max:100'],
            'employment_status' => ['nullable', 'string', 'max:50'],
            'reference_photo' => ['nullable', 'file', 'max:2048'],
        ]);

        $isSelf = $user->id === $actor->id;
        $touchesProtected = isset($validated['role'])
            || isset($validated['join_date'])
            || array_key_exists('is_active', $validated)
            || isset($validated['office_location_id'])
            || array_key_exists('default_shift_pattern_id', $validated)
            || $request->hasFile('reference_photo');

        if ($isSelf && $touchesProtected) {
            abort(403, 'Dilarang mengubah role, lokasi kantor, pola shift, tanggal masuk, foto referensi, atau status aktif akun sendiri.');
        }

        $finalRole = isset($validated['role'])
            ? UserRole::from((string) $validated['role'])
            : $user->role;

        if (isset($validated['role'])) {
            $finalPattern = array_key_exists('default_shift_pattern_id', $validated)
                ? $validated['default_shift_pattern_id']
                : $user->default_shift_pattern_id;

            if ($finalRole !== UserRole::EMPLOYEE_SALES && $finalPattern === null) {
                throw ValidationException::withMessages([
                    'default_shift_pattern_id' => ['Pola jadwal kerja wajib dipilih untuk role kantor/HR.'],
                ]);
            }
        }

        $deactivatedUser = false;

        DB::transaction(function () use ($request, $user, $validated, $actor, &$deactivatedUser): void {
            $lockedUser = User::query()
                ->with('officeLocation')
                ->whereKey($user->id)
                ->lockForUpdate()
                ->firstOrFail();

            $oldRole = $lockedUser->role;
            $newRole = isset($validated['role']) ? UserRole::from((string) $validated['role']) : $lockedUser->role;
            $newActive = array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : $lockedUser->is_active;

            $finalPatternId = array_key_exists('default_shift_pattern_id', $validated)
                ? ($validated['default_shift_pattern_id'] !== null ? (int) $validated['default_shift_pattern_id'] : null)
                : $lockedUser->default_shift_pattern_id;

            if ($newRole !== UserRole::EMPLOYEE_SALES
                && $oldRole === UserRole::EMPLOYEE_SALES
                && $finalPatternId === null) {
                throw ValidationException::withMessages([
                    'default_shift_pattern_id' => ['Pola jadwal kerja wajib dipilih untuk role kantor/HR.'],
                ]);
            }

            // Protect minimum 2 active HR_ADMINs atomically under row locks
            if ($lockedUser->role === UserRole::HR_ADMIN && ($newRole !== UserRole::HR_ADMIN || ! $newActive)) {
                $remainingHrIds = User::query()
                    ->where('role', UserRole::HR_ADMIN)
                    ->where('is_active', true)
                    ->where('id', '!=', $lockedUser->id)
                    ->lockForUpdate()
                    ->pluck('id')
                    ->all();

                if (count($remainingHrIds) < 2) {
                    throw ValidationException::withMessages([
                        'role' => ['Gagal mengubah status akun. Sistem mewajibkan minimal 2 HR Admin aktif agar proses saling verifikasi (peer review) tetap berjalan. Silakan tunjuk atau aktifkan HR Admin pengganti terlebih dahulu.'],
                    ]);
                }
            }

            $timezone = $lockedUser->officeLocation->timezone ?? 'Asia/Jakarta';
            $todayLocal = CarbonImmutable::now('UTC')->setTimezone($timezone)->toDateString();

            // Prevent role change while active today's session or future DINAS_LUAR (when moving to SALES) exists
            if ($newRole !== $oldRole) {
                $hasOpenVisit = SalesVisit::query()
                    ->where('user_id', $lockedUser->id)
                    ->where('visit_status', VisitStatus::IN_PROGRESS)
                    ->lockForUpdate()
                    ->exists();

                $hasOpenAttendance = AttendanceLog::query()
                    ->where('user_id', $lockedUser->id)
                    ->where('is_active_attempt', 1)
                    ->whereNull('clock_out_at')
                    ->lockForUpdate()
                    ->exists();

                if ($hasOpenVisit || $hasOpenAttendance) {
                    throw ValidationException::withMessages([
                        'role' => ['Tidak dapat mengubah role saat karyawan masih memiliki sesi absensi atau kunjungan berjalan.'],
                    ]);
                }

                if ($newRole === UserRole::EMPLOYEE_SALES) {
                    $hasFutureDinas = LeaveRequest::query()
                        ->where('user_id', $lockedUser->id)
                        ->where('type', LeaveType::DINAS_LUAR)
                        ->whereIn('status', [LeaveStatus::PENDING, LeaveStatus::APPROVED])
                        ->whereDate('end_date', '>=', $todayLocal)
                        ->lockForUpdate()
                        ->exists();

                    $hasFutureApprovedLeaveInPartial = LeaveRequest::query()
                        ->where('user_id', $lockedUser->id)
                        ->where('type', LeaveType::DINAS_LUAR)
                        ->where('status', LeaveStatus::PARTIALLY_CANCELLED)
                        ->whereHas('days', fn ($query) => $query
                            ->where('status', 'APPROVED')
                            ->whereDate('leave_date', '>=', $todayLocal))
                        ->lockForUpdate()
                        ->exists();

                    if ($hasFutureDinas || $hasFutureApprovedLeaveInPartial) {
                        throw ValidationException::withMessages([
                            'role' => ['Tidak dapat mengubah role menjadi Sales karena masih ada DINAS_LUAR PENDING/APPROVED atau hari cuti APPROVED pada pengajuan PARTIALLY_CANCELLED untuk tanggal >= hari ini. Batalkan terlebih dahulu.'],
                        ]);
                    }
                }
            }

            $oldValues = [
                'role' => $lockedUser->role->value,
                'office_location_id' => $lockedUser->office_location_id,
                'default_shift_pattern_id' => $lockedUser->default_shift_pattern_id,
                'join_date' => $lockedUser->join_date->toDateString(),
                'is_active' => $lockedUser->is_active,
            ];

            $attributes = collect($validated)->except('reference_photo')->all();
            if ($newRole === UserRole::EMPLOYEE_SALES) {
                $attributes['default_shift_pattern_id'] = null;
            }

            $patternChanged = array_key_exists('default_shift_pattern_id', $attributes)
                && (int) ($attributes['default_shift_pattern_id'] ?? 0) !== (int) ($lockedUser->default_shift_pattern_id ?? 0);
            $officeChanged = array_key_exists('office_location_id', $attributes)
                && (int) $attributes['office_location_id'] !== (int) $lockedUser->office_location_id;
            $joinDateChanged = isset($attributes['join_date'])
                && $attributes['join_date'] !== $lockedUser->join_date->toDateString();

            if (array_key_exists('is_active', $attributes)) {
                $attributes['deactivated_at'] = $newActive
                    ? null
                    : ($lockedUser->deactivated_at ?? now('UTC'));
            }

            $lockedUser->update($attributes);

            if ($request->hasFile('reference_photo')) {
                $photoPath = $this->imageEvidence->storeReferencePhoto($request->file('reference_photo'), $lockedUser->id);
                $lockedUser->update(['reference_photo_url' => $photoPath]);
            }

            if ($joinDateChanged) {
                $nowJakarta = CarbonImmutable::now('Asia/Jakarta');
                $this->balanceService->ensureBalanceForYear($lockedUser->fresh(), $nowJakarta->year, $nowJakarta);
            }

            if ($newRole === UserRole::EMPLOYEE_SALES && $oldRole !== UserRole::EMPLOYEE_SALES) {
                UserShiftSchedule::query()
                    ->where('user_id', $lockedUser->id)
                    ->whereDate('work_date', '>=', $todayLocal)
                    ->where(fn ($query) => $query
                        ->where('source', ScheduleSource::PATTERN)
                        ->orWhere(fn ($sub) => $sub
                            ->where('source', ScheduleSource::MANUAL_OVERRIDE)
                            ->whereNull('compensation_source_date')))
                    ->delete();
            } elseif ($patternChanged || ($oldRole === UserRole::EMPLOYEE_SALES && $newRole !== UserRole::EMPLOYEE_SALES)) {
                $this->scheduleGenerator->generateForUser($lockedUser->fresh());
            }

            if ($newRole !== $oldRole || $patternChanged || $officeChanged) {
                $this->balanceService->recalculateLeaveRequestDays($todayLocal, $lockedUser->id);
            }

            if (! $newActive) {
                $lockedUser->forceFill(['remember_token' => Str::random(60)])->save();
                if (config('session.driver') === 'database') {
                    DB::table((string) config('session.table', 'sessions'))
                        ->where('user_id', $lockedUser->id)
                        ->delete();
                }
                $deactivatedUser = true;
            }

            $this->audit->log(
                actorId: $actor->id,
                entity: 'users',
                recordId: $lockedUser->id,
                action: $newActive ? AuditAction::UPDATE : AuditAction::SOFT_DELETE,
                oldValues: $oldValues,
                newValues: [
                    'role' => $lockedUser->role->value,
                    'office_location_id' => $lockedUser->office_location_id,
                    'default_shift_pattern_id' => $lockedUser->default_shift_pattern_id,
                    'join_date' => $lockedUser->join_date->toDateString(),
                    'is_active' => $lockedUser->is_active,
                ],
            );
        });

        if ($deactivatedUser) {
            Cache::put(
                EnsureSingleSession::key($user->id),
                'revoked:'.Str::uuid(),
                now()->addMinutes((int) config('session.lifetime', 120)),
            );
        }

        return response()->json(['user' => $user->fresh()]);
    }

    public function resetPassword(Request $request, User $user): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($user->id === $actor->id) {
            abort(403, 'Dilarang mereset password akun sendiri lewat panel admin.');
        }

        $validated = $request->validate([
            'new_password' => ['required', 'string', app()->isProduction() ? Password::defaults() : 'min:8'],
        ]);

        $user->forceFill([
            'password' => Hash::make((string) $validated['new_password']),
            'must_change_password' => true,
            'remember_token' => Str::random(60),
        ])->save();

        if (config('session.driver') === 'database') {
            DB::table((string) config('session.table', 'sessions'))
                ->where('user_id', $user->id)
                ->delete();
        }

        Cache::put(
            EnsureSingleSession::key($user->id),
            'revoked:'.Str::uuid(),
            now()->addMinutes((int) config('session.lifetime', 120)),
        );
        $this->audit->log(
            actorId: $actor->id,
            entity: 'users',
            recordId: $user->id,
            action: AuditAction::RESET_PASSWORD,
            newValues: ['must_change_password' => true],
        );

        return response()->json(['message' => 'Password direset. Karyawan wajib mengganti password saat login berikutnya.']);
    }

    public function unlockUser(Request $request, User $user): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($user->id === $actor->id) {
            abort(403, 'Dilarang membuka kunci akun sendiri.');
        }

        $newVersion = $this->loginThrottle->unlockUser($user->id);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'users',
            recordId: $user->id,
            action: AuditAction::UNLOCK_ACCOUNT,
            newValues: ['user_lock_version' => $newVersion],
        );

        return response()->json(['lock_version' => $newVersion]);
    }

    public function adjustLeaveBalance(Request $request, User $user): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($user->id === $actor->id) {
            abort(403, 'Dilarang menyesuaikan saldo cuti akun sendiri.');
        }

        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:2024', 'max:2100'],
            'adjustment_days' => ['required', 'numeric', 'between:-30,30', 'multiple_of:0.5'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $year = (int) $validated['year'];
        $today = CarbonImmutable::now('Asia/Jakarta');
        $asOf = $year <= $today->year ? $today : null;

        $balance = $this->balanceService->ensureBalanceForYear($user, $year, $asOf);
        $oldAdjustment = (float) $balance->adjustment_days;

        $balance->update(['adjustment_days' => (float) $validated['adjustment_days']]);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'leave_balances',
            recordId: $balance->id,
            action: AuditAction::UPDATE,
            oldValues: ['adjustment_days' => $oldAdjustment],
            newValues: ['adjustment_days' => (float) $balance->adjustment_days],
            reason: trim((string) $validated['reason']),
        );

        return response()->json(['leave_balance' => $balance->fresh()]);
    }

    public function importLeaveBalancesCsv(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2024', 'max:2100'],
            'rows' => ['required', 'array', 'min:1', 'max:500'],
            'rows.*.nik' => ['required', 'string'],
            'rows.*.year' => ['nullable', 'integer', 'min:2024', 'max:2100'],
            'rows.*.adjustment_days' => ['required', 'numeric', 'between:-30,30', 'multiple_of:0.5'],
            'rows.*.notes' => ['nullable', 'string', 'max:255'],
        ]);

        $defaultYear = isset($validated['year']) ? (int) $validated['year'] : null;
        $today = CarbonImmutable::now('Asia/Jakarta');
        $updated = 0;

        DB::transaction(function () use ($validated, $actor, $defaultYear, $today, &$updated): void {
            $seenKeys = [];
            $normalizedNiks = [];
            foreach ($validated['rows'] as $row) {
                $normalizedNiks[] = strtoupper(trim((string) $row['nik']));
            }
            $usersByNik = User::query()
                ->whereIn('nik', array_values(array_unique($normalizedNiks)))
                ->get()
                ->keyBy(fn (User $u): string => strtoupper($u->nik));

            foreach ($validated['rows'] as $idx => $row) {
                $nikRaw = (string) $row['nik'];
                if ($this->csvSanitizer->hasFormulaPrefix($nikRaw)) {
                    throw ValidationException::withMessages([
                        'rows' => ["Karakter formula berbahaya terdeteksi pada NIK: {$nikRaw}"],
                    ]);
                }

                $notesRaw = isset($row['notes']) ? (string) $row['notes'] : '';
                if ($notesRaw !== '' && $this->csvSanitizer->hasFormulaPrefix($notesRaw)) {
                    throw ValidationException::withMessages([
                        'rows' => ['Karakter formula berbahaya terdeteksi pada catatan baris '.($idx + 1).'.'],
                    ]);
                }

                $rowYear = isset($row['year']) ? (int) $row['year'] : $defaultYear;
                if ($rowYear === null) {
                    throw ValidationException::withMessages([
                        'rows' => ['Tahun wajib diisi pada baris '.($idx + 1).' atau pada parameter year.'],
                    ]);
                }

                $nik = strtoupper(trim($nikRaw));
                $dedupeKey = $nik.'|'.$rowYear;
                if (isset($seenKeys[$dedupeKey])) {
                    throw ValidationException::withMessages([
                        'rows' => ['NIK duplikat untuk tahun yang sama pada baris '.($idx + 1).": {$nik} ({$rowYear})"],
                    ]);
                }
                $seenKeys[$dedupeKey] = true;

                /** @var User|null $target */
                $target = $usersByNik->get($nik);
                if ($target === null) {
                    throw ValidationException::withMessages([
                        'rows' => ['NIK tidak ditemukan pada baris '.($idx + 1).": {$nik}"],
                    ]);
                }
                if ($target->id === $actor->id) {
                    continue;
                }

                $evalDate = $rowYear < $today->year
                    ? CarbonImmutable::create($rowYear, 12, 31, 0, 0, 0, 'Asia/Jakarta')
                    : ($rowYear === $today->year
                        ? $today
                        : CarbonImmutable::create($rowYear, 12, 31, 0, 0, 0, 'Asia/Jakarta'));
                $adjustmentDays = (float) $row['adjustment_days'];

                if ($adjustmentDays > 0.0 && ! $this->balanceService->isEligibleForAnnualLeave($target, $evalDate)) {
                    throw ValidationException::withMessages([
                        'rows' => ['Karyawan dengan masa kerja < 1 tahun tidak boleh diberi saldo positif pada baris '.($idx + 1).": {$nik}"],
                    ]);
                }

                $asOf = $rowYear === $today->year ? $today : null;
                $bal = $this->balanceService->ensureBalanceForYear($target, $rowYear, $asOf);
                $oldAdjustment = (float) $bal->adjustment_days;

                $bal->update(['adjustment_days' => $adjustmentDays]);

                $rowNotes = trim($notesRaw);
                $this->audit->log(
                    actorId: $actor->id,
                    entity: 'leave_balances',
                    recordId: $bal->id,
                    action: AuditAction::BULK_IMPORT,
                    oldValues: ['adjustment_days' => $oldAdjustment],
                    newValues: ['adjustment_days' => (float) $bal->adjustment_days],
                    reason: $rowNotes !== '' ? $rowNotes : 'Bulk import saldo awal cuti Talenta',
                );
                $updated++;
            }
        });

        return response()->json(['updated_count' => $updated]);
    }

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

    private function gantiHariDeadline(string $sourceDate, string $timezone): string
    {
        $date = CarbonImmutable::parse($sourceDate, $timezone);

        return $date->day <= 24
            ? $date->setDay(25)->toDateString()
            : $date->addMonthNoOverflow()->setDay(25)->toDateString();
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

    public function storeHoliday(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        [$holidayDate, $locationId, $description, $type] = $this->validateHolidayPayload($request);

        $recalculatedIds = [];
        $holiday = DB::transaction(function () use ($holidayDate, $locationId, $description, $type, $actor, &$recalculatedIds): Holiday {
            $created = Holiday::query()->create([
                'holiday_date' => $holidayDate,
                'location_id' => $locationId,
                'description' => $description,
                'holiday_type' => $type,
            ]);

            $recalculatedIds = $this->syncHolidayEffects(
                dates: [$created->holiday_date->toDateString()],
                collectiveYears: $type === HolidayType::COLLECTIVE_LEAVE ? [(int) $created->holiday_date->year] : [],
                actor: $actor,
            );

            $this->audit->log(
                actorId: $actor->id,
                entity: 'holidays',
                recordId: $created->id,
                action: AuditAction::CREATE,
                newValues: $created->only(['holiday_date', 'location_id', 'description', 'holiday_type']),
            );

            return $created;
        });

        return response()->json([
            'holiday' => $holiday,
            'recalculated_leave_request_ids' => $recalculatedIds,
        ], 201);
    }

    public function updateHoliday(Request $request, Holiday $holiday): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        [$holidayDate, $locationId, $description, $type] = $this->validateHolidayPayload($request, $holiday->id);

        $recalculatedIds = [];
        DB::transaction(function () use ($holiday, $holidayDate, $locationId, $description, $type, $actor, &$recalculatedIds): void {
            $oldDate = $holiday->holiday_date->toDateString();
            $oldYear = (int) $holiday->holiday_date->year;
            $oldType = $holiday->holiday_type;
            $oldValues = $holiday->only(['holiday_date', 'location_id', 'description', 'holiday_type']);

            $holiday->update([
                'holiday_date' => $holidayDate,
                'location_id' => $locationId,
                'description' => $description,
                'holiday_type' => $type,
            ]);

            $newYear = (int) $holiday->holiday_date->year;
            $collectiveYears = [];
            if ($oldType === HolidayType::COLLECTIVE_LEAVE || $type === HolidayType::COLLECTIVE_LEAVE) {
                $collectiveYears = array_values(array_unique([$oldYear, $newYear]));
            }

            $recalculatedIds = $this->syncHolidayEffects(
                dates: [$oldDate, $holiday->holiday_date->toDateString()],
                collectiveYears: $collectiveYears,
                actor: $actor,
            );

            $this->audit->log(
                actorId: $actor->id,
                entity: 'holidays',
                recordId: $holiday->id,
                action: AuditAction::UPDATE,
                oldValues: $oldValues,
                newValues: $holiday->only(['holiday_date', 'location_id', 'description', 'holiday_type']),
            );
        });

        return response()->json([
            'holiday' => $holiday->fresh(),
            'recalculated_leave_request_ids' => $recalculatedIds,
        ]);
    }

    public function destroyHoliday(Request $request, Holiday $holiday): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $recalculatedIds = [];
        DB::transaction(function () use ($holiday, $actor, &$recalculatedIds): void {
            $oldDate = $holiday->holiday_date->toDateString();
            $oldYear = (int) $holiday->holiday_date->year;
            $oldType = $holiday->holiday_type;
            $oldValues = $holiday->only(['holiday_date', 'location_id', 'description', 'holiday_type']);
            $recordId = $holiday->id;

            $holiday->delete();

            $recalculatedIds = $this->syncHolidayEffects(
                dates: [$oldDate],
                collectiveYears: $oldType === HolidayType::COLLECTIVE_LEAVE ? [$oldYear] : [],
                actor: $actor,
            );

            $this->audit->log(
                actorId: $actor->id,
                entity: 'holidays',
                recordId: $recordId,
                action: AuditAction::SOFT_DELETE,
                oldValues: $oldValues,
                reason: 'Hapus tanggal libur / cuti bersama',
            );
        });

        return response()->json([
            'deleted' => true,
            'recalculated_leave_request_ids' => $recalculatedIds,
        ]);
    }

    /**
     * @return array{0: string, 1: int|null, 2: string, 3: HolidayType}
     */
    private function validateHolidayPayload(Request $request, ?int $ignoreId = null): array
    {
        $validated = $request->validate([
            'holiday_date' => ['required', 'date'],
            'location_id' => [
                'nullable',
                'integer',
                Rule::exists('locations', 'id')
                    ->where('type', LocationType::OFFICE->value)
                    ->where('status', LocationStatus::ACTIVE->value),
            ],
            'description' => ['required', 'string', 'max:255'],
            'holiday_type' => ['required', Rule::enum(HolidayType::class)],
        ]);

        $type = HolidayType::from((string) $validated['holiday_type']);
        $locationId = $type === HolidayType::LOCAL ? (isset($validated['location_id']) ? (int) $validated['location_id'] : null) : null;

        if ($type === HolidayType::LOCAL && $locationId === null) {
            throw ValidationException::withMessages([
                'location_id' => ['Libur lokal wajib memilih cabang tertentu.'],
            ]);
        }

        $duplicate = Holiday::query()
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->whereDate('holiday_date', (string) $validated['holiday_date'])
            ->when(
                $locationId === null,
                fn ($q) => $q->whereNull('location_id'),
                fn ($q) => $q->where('location_id', $locationId)
            )
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'holiday_date' => ['Tanggal libur untuk cakupan lokasi tersebut sudah terdaftar.'],
            ]);
        }

        return [
            (string) $validated['holiday_date'],
            $locationId,
            trim((string) $validated['description']),
            $type,
        ];
    }

    /**
     * @param  list<string>  $dates
     * @param  list<int>  $collectiveYears
     * @return list<int>
     */
    private function syncHolidayEffects(array $dates, array $collectiveYears, User $actor): array
    {
        $todayStr = CarbonImmutable::now('Asia/Jakarta')->toDateString();
        $futureDates = array_values(array_filter($dates, fn (string $d): bool => $d >= $todayStr));

        $recalculatedIds = [];
        if ($futureDates !== []) {
            $recalculatedIds = $this->balanceService->recalculateLeaveRequestDays(min($futureDates));

            if ($recalculatedIds !== []) {
                $this->audit->log(
                    actorId: $actor->id,
                    entity: 'leave_requests',
                    recordId: 0,
                    action: AuditAction::UPDATE,
                    newValues: ['recalculated_leave_request_ids' => $recalculatedIds],
                    reason: 'Rekalkulasi otomatis akibat perubahan hari libur',
                );
            }
        }

        foreach (array_values(array_unique($collectiveYears)) as $year) {
            $changes = $this->balanceService->syncCollectiveLeaveForYear($year);
            foreach ($changes as $change) {
                $this->audit->log(
                    actorId: $actor->id,
                    entity: 'leave_balances',
                    recordId: $change['balance']->id,
                    action: AuditAction::UPDATE,
                    oldValues: ['collective_leave_deduction' => $change['old']],
                    newValues: ['collective_leave_deduction' => $change['new']],
                    reason: 'Sinkronisasi Cuti Bersama',
                );
            }
        }

        return $recalculatedIds;
    }

    public function storeLocation(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'type' => ['required', Rule::enum(LocationType::class)],
            'code' => ['nullable', 'string', 'max:50', 'unique:locations,code'],
            'name' => ['required', 'string', 'max:150'],
            'address' => ['required', 'string', 'max:1000'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'radius_m' => ['required', 'integer', 'min:10', 'max:2000'],
            'timezone' => ['required', 'string', Rule::in(['Asia/Jakarta', 'Asia/Makassar'])],
            'work_days' => ['required', 'array', 'min:1'],
            'work_days.*' => ['integer', 'between:1,7'],
        ]);

        $type = LocationType::from((string) $validated['type']);
        $code = isset($validated['code']) && trim((string) $validated['code']) !== ''
            ? strtoupper(trim((string) $validated['code']))
            : null;

        if ($type === LocationType::OFFICE && $code === null) {
            throw ValidationException::withMessages([
                'code' => ['Kode kantor wajib diisi.'],
            ]);
        }

        $location = Location::query()->create([
            'code' => $code,
            'name' => trim((string) $validated['name']),
            'type' => $type,
            'address' => trim((string) $validated['address']),
            'latitude' => (float) $validated['latitude'],
            'longitude' => (float) $validated['longitude'],
            'radius_m' => (int) $validated['radius_m'],
            'timezone' => (string) $validated['timezone'],
            'work_days' => array_values(array_unique(array_map('intval', $validated['work_days']))),
            'status' => LocationStatus::ACTIVE,
            'created_by' => $actor->id,
        ]);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'locations',
            recordId: $location->id,
            action: AuditAction::CREATE,
            newValues: $location->only(['code', 'name', 'type', 'radius_m', 'timezone', 'status']),
        );

        return response()->json(['location' => $location], 201);
    }

    public function updateLocation(Request $request, Location $location): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'code' => ['nullable', 'string', 'max:50', Rule::unique('locations', 'code')->ignore($location->id)],
            'name' => ['sometimes', 'string', 'max:150'],
            'address' => ['sometimes', 'string', 'max:1000'],
            'latitude' => ['sometimes', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'numeric', 'between:-180,180'],
            'radius_m' => ['sometimes', 'integer', 'min:10', 'max:2000'],
            'timezone' => ['sometimes', 'string', Rule::in(['Asia/Jakarta', 'Asia/Makassar'])],
            'work_days' => ['sometimes', 'array', 'min:1'],
            'work_days.*' => ['integer', 'between:1,7'],
            'status' => ['sometimes', Rule::enum(LocationStatus::class)],
        ]);

        $location = DB::transaction(function () use ($location, $validated, $actor): Location {
            $locked = Location::query()->whereKey($location->id)->lockForUpdate()->firstOrFail();

            if (isset($validated['status']) && $validated['status'] === LocationStatus::INACTIVE->value && $locked->type === LocationType::OFFICE) {
                $hasActiveUsers = User::query()
                    ->where('office_location_id', $locked->id)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->count() > 0;

                if ($hasActiveUsers) {
                    throw ValidationException::withMessages([
                        'status' => ['Tidak dapat menonaktifkan kantor yang masih memiliki karyawan aktif.'],
                    ]);
                }
            }

            $old = $locked->only(['code', 'name', 'latitude', 'longitude', 'radius_m', 'timezone', 'status']);
            if (array_key_exists('code', $validated)) {
                $trimmedCode = trim((string) ($validated['code'] ?? ''));
                if ($locked->type === LocationType::OFFICE && $trimmedCode === '') {
                    throw ValidationException::withMessages(['code' => ['Kode kantor wajib diisi.']]);
                }
                $validated['code'] = $trimmedCode !== '' ? strtoupper($trimmedCode) : null;
            }
            if (isset($validated['work_days'])) {
                $validated['work_days'] = array_values(array_unique(array_map('intval', $validated['work_days'])));
            }

            $locked->update($validated);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'locations',
                recordId: $locked->id,
                action: AuditAction::UPDATE,
                oldValues: $old,
                newValues: $locked->only(['code', 'name', 'latitude', 'longitude', 'radius_m', 'timezone', 'status']),
            );

            return $locked;
        });

        return response()->json(['location' => $location->fresh()]);
    }

    public function importOutletsCsv(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:500'],
            'rows.*.code' => ['required', 'string', 'max:50'],
            'rows.*.name' => ['required', 'string', 'max:150'],
            'rows.*.address' => ['required', 'string', 'max:1000'],
            'rows.*.latitude' => ['required', 'numeric', 'between:-90,90'],
            'rows.*.longitude' => ['required', 'numeric', 'between:-180,180'],
            'rows.*.radius_m' => ['nullable', 'integer', 'min:10', 'max:2000'],
            'rows.*.timezone' => ['required', 'string', Rule::in(['Asia/Jakarta', 'Asia/Makassar'])],
        ]);

        foreach ($validated['rows'] as $idx => $row) {
            foreach (['code', 'name', 'address'] as $field) {
                $val = (string) $row[$field];
                if ($this->csvSanitizer->hasFormulaPrefix($val)) {
                    throw ValidationException::withMessages([
                        'rows' => ['Karakter formula berbahaya terdeteksi pada baris '.($idx + 1)." ({$field}): {$val}"],
                    ]);
                }
            }
        }

        $imported = 0;

        DB::transaction(function () use ($validated, $actor, &$imported): void {
            $normalizedCodes = [];
            foreach ($validated['rows'] as $row) {
                $normalizedCodes[] = strtoupper(trim((string) $row['code']));
            }

            $duplicates = array_keys(array_filter(
                array_count_values($normalizedCodes),
                fn (int $count): bool => $count > 1,
            ));

            if ($duplicates !== []) {
                throw ValidationException::withMessages([
                    'rows' => ['Kode outlet duplikat dalam satu batch: '.implode(', ', $duplicates).'.'],
                ]);
            }

            $locationsByCode = Location::query()
                ->whereIn('code', array_values(array_unique($normalizedCodes)))
                ->get()
                ->keyBy(fn (Location $loc): string => strtoupper((string) $loc->code));

            foreach ($validated['rows'] as $row) {
                $code = strtoupper(trim((string) $row['code']));
                /** @var Location|null $existing */
                $existing = $locationsByCode->get($code);

                if ($existing !== null && $existing->type !== LocationType::OUTLET) {
                    throw ValidationException::withMessages([
                        'rows' => ["Kode {$code} sudah dipakai oleh lokasi kantor."],
                    ]);
                }

                $payload = [
                    'name' => trim((string) $row['name']),
                    'type' => LocationType::OUTLET,
                    'address' => trim((string) $row['address']),
                    'latitude' => (float) $row['latitude'],
                    'longitude' => (float) $row['longitude'],
                    'radius_m' => (int) ($row['radius_m'] ?? 100),
                    'timezone' => (string) ($row['timezone'] ?? 'Asia/Jakarta'),
                    'work_days' => [1, 2, 3, 4, 5, 6],
                    'status' => LocationStatus::ACTIVE,
                ];

                if ($existing !== null) {
                    $existing->update($payload);
                    $recordId = $existing->id;
                } else {
                    $created = Location::query()->create(array_merge($payload, [
                        'code' => $code,
                        'created_by' => $actor->id,
                    ]));
                    $locationsByCode->put($code, $created);
                    $recordId = $created->id;
                }
                $this->audit->log(
                    actorId: $actor->id,
                    entity: 'locations',
                    recordId: $recordId,
                    action: AuditAction::BULK_IMPORT,
                    newValues: ['code' => $code, 'name' => $payload['name'], 'type' => LocationType::OUTLET->value],
                    reason: 'Impor CSV Daftar Outlet',
                );
                $imported++;
            }
        });

        return response()->json(['imported_count' => $imported]);
    }

    public function verifyNooOutlet(Request $request, Location $location): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($location->type !== LocationType::OUTLET) {
            abort(422, 'Lokasi bukan tipe OUTLET.');
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in([LocationStatus::ACTIVE->value, LocationStatus::INACTIVE->value])],
            'code' => ['nullable', 'string', 'max:50', Rule::unique('locations', 'code')->ignore($location->id)],
            'radius_m' => ['nullable', 'integer', 'min:10', 'max:2000'],
            'timezone' => ['nullable', 'string', Rule::in(['Asia/Jakarta', 'Asia/Makassar', 'Asia/Jayapura'])],
            'reject_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $newStatus = LocationStatus::from((string) $validated['status']);
        $rejectReason = trim((string) ($validated['reject_reason'] ?? ''));
        if ($newStatus === LocationStatus::INACTIVE && $rejectReason === '') {
            throw ValidationException::withMessages([
                'reject_reason' => ['Alasan penolakan wajib diisi saat menolak toko NOO.'],
            ]);
        }

        $codeInput = isset($validated['code']) && trim((string) $validated['code']) !== ''
            ? strtoupper(trim((string) $validated['code']))
            : null;

        $updatedLocation = DB::transaction(function () use ($location, $actor, $newStatus, $rejectReason, $codeInput, $validated): Location {
            $locked = Location::query()
                ->with('creator')
                ->whereKey($location->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== LocationStatus::PENDING_VERIFICATION) {
                throw ValidationException::withMessages([
                    'location' => ['Hanya toko NOO berstatus PENDING_VERIFICATION yang dapat diverifikasi.'],
                ]);
            }

            $old = ['status' => $locked->status->value, 'code' => $locked->code];

            $resolvedCode = $codeInput ?? $locked->code;
            if ($newStatus === LocationStatus::ACTIVE && $resolvedCode === null) {
                do {
                    $candidate = 'OUT-'.strtoupper(Str::random(5));
                } while (Location::query()->where('code', $candidate)->exists());
                $resolvedCode = $candidate;
            }

            $locked->update([
                'status' => $newStatus,
                'code' => $resolvedCode,
                'radius_m' => (int) ($validated['radius_m'] ?? $locked->radius_m),
                'timezone' => (string) ($validated['timezone'] ?? $locked->timezone),
                'reject_reason' => $newStatus === LocationStatus::INACTIVE ? $rejectReason : null,
            ]);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'locations',
                recordId: $locked->id,
                action: AuditAction::UPDATE,
                oldValues: $old,
                newValues: ['status' => $locked->status->value, 'code' => $locked->code, 'timezone' => $locked->timezone],
                reason: $locked->reject_reason,
            );

            return $locked->fresh('creator');
        });

        $updatedLocation->creator?->notify(new StatusChangedNotification(
            title: $newStatus === LocationStatus::ACTIVE ? 'Toko NOO disetujui' : 'Toko NOO ditolak',
            message: $newStatus === LocationStatus::ACTIVE
                ? "Pengajuan toko {$updatedLocation->name} kini ACTIVE dan bisa dikunjungi."
                : "Pengajuan toko {$updatedLocation->name} ditolak: ".trim((string) $updatedLocation->reject_reason),
            url: '/attendance/sales',
        ));

        return response()->json(['location' => $updatedLocation->unsetRelation('creator')]);
    }

    public function deactivateLocation(Request $request, Location $location): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $location = DB::transaction(function () use ($location, $actor): Location {
            $locked = Location::query()->whereKey($location->id)->lockForUpdate()->firstOrFail();

            if ($locked->type === LocationType::OFFICE) {
                $hasActiveUsers = User::query()
                    ->where('office_location_id', $locked->id)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->count() > 0;

                if ($hasActiveUsers) {
                    throw ValidationException::withMessages([
                        'location' => ['Tidak dapat menonaktifkan kantor yang masih memiliki karyawan aktif.'],
                    ]);
                }
            }

            $old = ['status' => $locked->status->value];
            $locked->update(['status' => LocationStatus::INACTIVE]);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'locations',
                recordId: $locked->id,
                action: AuditAction::SOFT_DELETE,
                oldValues: $old,
                newValues: ['status' => LocationStatus::INACTIVE->value],
            );

            return $locked;
        });

        return response()->json(['location' => $location->fresh()]);
    }

    public function storeShift(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:30', 'unique:shifts,code'],
            'name' => ['required', 'string', 'max:100'],
            'start_time' => ['required', 'string', 'date_format:H:i,H:i:s'],
            'end_time' => ['required', 'string', 'date_format:H:i,H:i:s'],
            'grace_period_minutes' => ['required', 'integer', 'min:0', 'max:120'],
            'auto_close_hours' => ['required', 'integer', 'min:1', 'max:24'],
        ]);

        $startTime = $this->normalizeTime((string) $validated['start_time']);
        $endTime = $this->normalizeTime((string) $validated['end_time']);
        if ($endTime <= $startTime) {
            throw ValidationException::withMessages([
                'end_time' => ['Jam pulang shift harus lebih besar dari jam masuk.'],
            ]);
        }

        $shift = Shift::query()->create([
            'code' => strtoupper(trim((string) $validated['code'])),
            'name' => trim((string) $validated['name']),
            'start_time' => $startTime,
            'end_time' => $endTime,
            'grace_period_minutes' => (int) $validated['grace_period_minutes'],
            'auto_close_hours' => (int) $validated['auto_close_hours'],
            'is_active' => true,
        ]);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'shifts',
            recordId: $shift->id,
            action: AuditAction::CREATE,
            newValues: $shift->only(['code', 'name', 'start_time', 'end_time', 'grace_period_minutes', 'auto_close_hours']),
        );

        return response()->json(['shift' => $shift], 201);
    }

    public function updateShift(Request $request, Shift $shift): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'code' => ['sometimes', 'string', 'max:30', Rule::unique('shifts', 'code')->ignore($shift->id)],
            'name' => ['sometimes', 'string', 'max:100'],
            'start_time' => ['sometimes', 'string', 'date_format:H:i,H:i:s'],
            'end_time' => ['sometimes', 'string', 'date_format:H:i,H:i:s'],
            'grace_period_minutes' => ['sometimes', 'integer', 'min:0', 'max:120'],
            'auto_close_hours' => ['sometimes', 'integer', 'min:1', 'max:24'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $shift = DB::transaction(function () use ($shift, $validated, $actor): Shift {
            $locked = Shift::query()->whereKey($shift->id)->lockForUpdate()->firstOrFail();

            if (array_key_exists('is_active', $validated) && ! (bool) $validated['is_active'] && $locked->is_active) {
                $this->assertShiftUnused($locked);
            }

            $startTime = isset($validated['start_time']) ? $this->normalizeTime((string) $validated['start_time']) : $locked->start_time;
            $endTime = isset($validated['end_time']) ? $this->normalizeTime((string) $validated['end_time']) : $locked->end_time;
            if ($endTime <= $startTime) {
                throw ValidationException::withMessages([
                    'end_time' => ['Jam pulang shift harus lebih besar dari jam masuk.'],
                ]);
            }

            if (isset($validated['code'])) {
                $validated['code'] = strtoupper(trim((string) $validated['code']));
            }
            if (isset($validated['start_time'])) {
                $validated['start_time'] = $startTime;
            }
            if (isset($validated['end_time'])) {
                $validated['end_time'] = $endTime;
            }

            $old = $locked->only(['code', 'name', 'start_time', 'end_time', 'grace_period_minutes', 'auto_close_hours', 'is_active']);
            $locked->update($validated);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'shifts',
                recordId: $locked->id,
                action: AuditAction::UPDATE,
                oldValues: $old,
                newValues: $locked->only(['code', 'name', 'start_time', 'end_time', 'grace_period_minutes', 'auto_close_hours', 'is_active']),
            );

            return $locked;
        });

        return response()->json(['shift' => $shift->fresh()]);
    }

    public function deactivateShift(Request $request, Shift $shift): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $shift = DB::transaction(function () use ($shift, $actor): Shift {
            $locked = Shift::query()->whereKey($shift->id)->lockForUpdate()->firstOrFail();
            $this->assertShiftUnused($locked);
            $locked->update(['is_active' => false]);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'shifts',
                recordId: $locked->id,
                action: AuditAction::SOFT_DELETE,
                oldValues: ['is_active' => true],
                newValues: ['is_active' => false],
            );

            return $locked;
        });

        return response()->json(['shift' => $shift->fresh()]);
    }

    public function storeShiftPattern(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $this->validateShiftPattern($request);

        $pattern = ShiftPattern::query()->create([
            'name' => trim((string) $validated['name']),
            'mon_shift_id' => $validated['mon_shift_id'] ?? null,
            'tue_shift_id' => $validated['tue_shift_id'] ?? null,
            'wed_shift_id' => $validated['wed_shift_id'] ?? null,
            'thu_shift_id' => $validated['thu_shift_id'] ?? null,
            'fri_shift_id' => $validated['fri_shift_id'] ?? null,
            'sat_shift_id' => $validated['sat_shift_id'] ?? null,
            'sun_shift_id' => $validated['sun_shift_id'] ?? null,
            'is_active' => true,
        ]);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'shift_patterns',
            recordId: $pattern->id,
            action: AuditAction::CREATE,
            newValues: $pattern->only(['name', 'mon_shift_id', 'tue_shift_id', 'wed_shift_id', 'thu_shift_id', 'fri_shift_id', 'sat_shift_id', 'sun_shift_id']),
        );

        return response()->json(['pattern' => $pattern], 201);
    }

    public function updateShiftPattern(Request $request, ShiftPattern $shiftPattern): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $this->validateShiftPattern($request, true);

        $generatedRows = 0;
        $shiftPattern = DB::transaction(function () use ($shiftPattern, $validated, $actor, &$generatedRows): ShiftPattern {
            $lockedPattern = ShiftPattern::query()->whereKey($shiftPattern->id)->lockForUpdate()->firstOrFail();
            $old = $lockedPattern->only(['name', 'mon_shift_id', 'tue_shift_id', 'wed_shift_id', 'thu_shift_id', 'fri_shift_id', 'sat_shift_id', 'sun_shift_id', 'is_active']);

            if (array_key_exists('is_active', $validated) && ! (bool) $validated['is_active'] && $lockedPattern->is_active) {
                $hasUsers = User::query()
                    ->where('default_shift_pattern_id', $lockedPattern->id)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->count() > 0;

                if ($hasUsers) {
                    throw ValidationException::withMessages([
                        'is_active' => ['Pola jadwal masih dipakai oleh karyawan aktif. Alihkan terlebih dahulu sebelum menonaktifkan.'],
                    ]);
                }
            }

            $lockedPattern->update($validated);

            if ($lockedPattern->is_active) {
                $users = User::query()
                    ->with('officeLocation')
                    ->where('default_shift_pattern_id', $lockedPattern->id)
                    ->where('is_active', true)
                    ->get();

                foreach ($users as $u) {
                    $generatedRows += $this->scheduleGenerator->generateForUser($u);
                    $todayLocal = CarbonImmutable::now('UTC')
                        ->setTimezone($u->officeLocation->timezone ?? 'Asia/Jakarta')
                        ->toDateString();
                    $this->balanceService->recalculateLeaveRequestDays($todayLocal, $u->id);
                }
            }

            $this->audit->log(
                actorId: $actor->id,
                entity: 'shift_patterns',
                recordId: $lockedPattern->id,
                action: AuditAction::UPDATE,
                oldValues: $old,
                newValues: $lockedPattern->only(['name', 'mon_shift_id', 'tue_shift_id', 'wed_shift_id', 'thu_shift_id', 'fri_shift_id', 'sat_shift_id', 'sun_shift_id', 'is_active']),
            );

            return $lockedPattern;
        });

        return response()->json([
            'pattern' => $shiftPattern->fresh(),
            'generated_rows' => $generatedRows,
        ]);
    }

    public function deactivateShiftPattern(Request $request, ShiftPattern $shiftPattern): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $shiftPattern = DB::transaction(function () use ($shiftPattern, $actor): ShiftPattern {
            $locked = ShiftPattern::query()->whereKey($shiftPattern->id)->lockForUpdate()->firstOrFail();

            $hasUsers = User::query()
                ->where('default_shift_pattern_id', $locked->id)
                ->where('is_active', true)
                ->lockForUpdate()
                ->count() > 0;

            if ($hasUsers) {
                throw ValidationException::withMessages([
                    'pattern' => ['Pola jadwal masih dipakai oleh karyawan aktif. Alihkan terlebih dahulu sebelum menonaktifkan.'],
                ]);
            }

            $locked->update(['is_active' => false]);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'shift_patterns',
                recordId: $locked->id,
                action: AuditAction::SOFT_DELETE,
                oldValues: ['is_active' => true],
                newValues: ['is_active' => false],
            );

            return $locked;
        });

        return response()->json(['pattern' => $shiftPattern->fresh()]);
    }

    public function storeActivityCategory(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', 'unique:activity_categories,name'],
            'exempt_short_duration' => ['required', 'boolean'],
        ]);

        $category = ActivityCategory::query()->create([
            'name' => trim((string) $validated['name']),
            'exempt_short_duration' => (bool) $validated['exempt_short_duration'],
            'is_active' => true,
        ]);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'activity_categories',
            recordId: $category->id,
            action: AuditAction::CREATE,
            newValues: $category->only(['name', 'exempt_short_duration', 'is_active']),
        );

        return response()->json(['category' => $category], 201);
    }

    public function updateActivityCategory(Request $request, ActivityCategory $activityCategory): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:100', Rule::unique('activity_categories', 'name')->ignore($activityCategory->id)],
            'exempt_short_duration' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (isset($validated['name'])) {
            $validated['name'] = trim((string) $validated['name']);
        }

        $old = $activityCategory->only(['name', 'exempt_short_duration', 'is_active']);
        $activityCategory->update($validated);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'activity_categories',
            recordId: $activityCategory->id,
            action: AuditAction::UPDATE,
            oldValues: $old,
            newValues: $activityCategory->only(['name', 'exempt_short_duration', 'is_active']),
        );

        return response()->json(['category' => $activityCategory->fresh()]);
    }

    public function deactivateActivityCategory(Request $request, ActivityCategory $activityCategory): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $activityCategory->update(['is_active' => false]);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'activity_categories',
            recordId: $activityCategory->id,
            action: AuditAction::SOFT_DELETE,
            oldValues: ['is_active' => true],
            newValues: ['is_active' => false],
        );

        return response()->json(['category' => $activityCategory->fresh()]);
    }

    private function assertShiftUnused(Shift $shift): void
    {
        $usedInPattern = ShiftPattern::query()
            ->where('is_active', true)
            ->where(function ($q) use ($shift): void {
                $q->where('mon_shift_id', $shift->id)
                    ->orWhere('tue_shift_id', $shift->id)
                    ->orWhere('wed_shift_id', $shift->id)
                    ->orWhere('thu_shift_id', $shift->id)
                    ->orWhere('fri_shift_id', $shift->id)
                    ->orWhere('sat_shift_id', $shift->id)
                    ->orWhere('sun_shift_id', $shift->id);
            })
            ->lockForUpdate()
            ->count() > 0;

        $usedInFutureSchedule = UserShiftSchedule::query()
            ->where('shift_id', $shift->id)
            ->whereDate('work_date', '>=', CarbonImmutable::now('Asia/Jakarta')->toDateString())
            ->lockForUpdate()
            ->count() > 0;

        if ($usedInPattern || $usedInFutureSchedule) {
            throw ValidationException::withMessages([
                'shift' => ['Shift masih dipakai di pola aktif atau jadwal mendatang. Alihkan terlebih dahulu sebelum menonaktifkan.'],
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validateShiftPattern(Request $request, bool $isUpdate = false): array
    {
        $dayRule = ['nullable', 'integer', Rule::exists('shifts', 'id')->where('is_active', true)];

        return $request->validate([
            'name' => [$isUpdate ? 'sometimes' : 'required', 'string', 'max:100'],
            'mon_shift_id' => $dayRule,
            'tue_shift_id' => $dayRule,
            'wed_shift_id' => $dayRule,
            'thu_shift_id' => $dayRule,
            'fri_shift_id' => $dayRule,
            'sat_shift_id' => $dayRule,
            'sun_shift_id' => $dayRule,
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    private function normalizeTime(string $time): string
    {
        return strlen($time) === 5 ? $time.':00' : $time;
    }
}
