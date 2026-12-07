<?php

namespace App\Http\Controllers\Admin\MasterData;

use App\Enums\AuditAction;
use App\Enums\LeaveStatus;
use App\Enums\LeaveType;
use App\Enums\LocationStatus;
use App\Enums\LocationType;
use App\Enums\ScheduleSource;
use App\Enums\UserRole;
use App\Enums\VisitStatus;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureSingleSession;
use App\Models\AttendanceLog;
use App\Models\LeaveRequest;
use App\Models\SalesVisit;
use App\Models\User;
use App\Models\UserShiftSchedule;
use App\Services\AuditLogger;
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

class UserAdminController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly LeaveBalanceService $balanceService,
        private readonly ShiftScheduleGeneratorService $scheduleGenerator,
        private readonly LoginThrottleService $loginThrottle,
        private readonly ImageEvidenceService $imageEvidence,
    ) {}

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
}
