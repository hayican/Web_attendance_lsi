<?php

namespace App\Http\Controllers\Admin\MasterData;

use App\Enums\AuditAction;
use App\Enums\LocationStatus;
use App\Enums\LocationType;
use App\Enums\UserRole;
use App\Enums\VisitStatus;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureSingleSession;
use App\Models\AttendanceLog;
use App\Models\Division;
use App\Models\LeaveRequest;
use App\Models\Location;
use App\Models\SalesVisit;
use App\Models\ShiftPattern;
use App\Models\User;
use App\Notifications\StatusChangedNotification;
use App\Services\AuditLogger;
use App\Services\ImageEvidenceService;
use App\Services\LeaveBalanceService;
use App\Services\LoginThrottleService;
use App\Services\ShiftScheduleGeneratorService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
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

    public function requestConsent(Request $request): JsonResponse|RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'scope' => ['required', Rule::in(['all', 'user'])],
            'user_id' => ['required_if:scope,user', 'integer', Rule::exists('users', 'id')],
        ]);

        $scope = (string) $validated['scope'];

        if ($scope === 'user') {
            /** @var User $target */
            $target = User::query()->findOrFail((int) $validated['user_id']);

            if ($target->id === $actor->id) {
                abort(403, 'Tidak dapat mengirim permintaan perizinan ke akun sendiri.');
            }

            if (! $target->is_active) {
                throw ValidationException::withMessages([
                    'user_id' => ['Karyawan nonaktif tidak dapat dikirimi permintaan perizinan.'],
                ]);
            }

            $targets = collect([$target]);
        } else {
            $targets = User::query()
                ->where('is_active', true)
                ->where('id', '!=', $actor->id)
                ->get();
        }

        $targetIds = $targets->pluck('id')->all();
        $affectedCount = $targets->count();
        $subjectId = $scope === 'user' ? (int) $validated['user_id'] : null;

        DB::transaction(function () use ($targetIds, $actor, $scope, $affectedCount, $subjectId): void {
            User::query()->whereIn('id', $targetIds)->update(['consent_accepted_at' => null]);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'users',
                recordId: $subjectId ?? 0,
                action: AuditAction::UPDATE,
                oldValues: null,
                newValues: [
                    'action' => 'request_consent',
                    'scope' => $scope,
                    'affected_count' => $affectedCount,
                    'subject_type' => 'User',
                    'subject_id' => $subjectId,
                ],
                reason: 'Minta persetujuan ulang data pribadi',
            );
        });

        foreach ($targets as $targetUser) {
            $targetUser->notify(new StatusChangedNotification(
                title: 'Permintaan Persetujuan Data Pribadi',
                message: 'HR meminta Anda meninjau dan menyetujui ulang kebijakan persetujuan data pribadi.',
                url: route('consent.show'),
            ));
        }

        $message = 'Permintaan perizinan berhasil dikirim ke '.$affectedCount.' karyawan aktif.';

        return $request->expectsJson()
            ? response()->json(['ok' => true, 'affected_count' => $affectedCount, 'message' => $message])
            : back()->with('success', $message);
    }

    public function storeUser(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $this->normalizePhoneAndBank($request);

        $validated = $request->validate([
            'nik' => ['required', 'string', 'max:50', 'unique:users,nik'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'regex:/^08[0-9]{8,11}$/'],
            'nik_ktp' => ['required', 'digits:16', 'unique:users,nik_ktp'],
            'birth_date' => ['required', 'date', 'before:today'],
            'marital_status' => ['required', Rule::in(['BELUM_MENIKAH', 'MENIKAH', 'CERAI_HIDUP', 'CERAI_MATI'])],
            'religion' => ['required', Rule::in(['ISLAM', 'KRISTEN_PROTESTAN', 'KATOLIK', 'HINDU', 'BUDDHA', 'KHONGHUCU'])],
            'ktp_address' => ['required', 'string', 'max:1000'],
            'current_address' => ['required', 'string', 'max:1000'],
            'password' => ['required', 'confirmed', 'string', app()->isProduction() ? Password::defaults() : 'min:8'],
            'role' => ['required', Rule::in(array_column(UserRole::cases(), 'value'))],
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
            'employment_status' => ['required', Rule::in(['KONTRAK', 'TETAP'])],
            'contract_end_date' => ['nullable', 'date', 'required_if:employment_status,KONTRAK', 'after_or_equal:join_date'],
            'bank_account_number' => ['required', 'string', 'digits_between:8,20'],
            'bank_name' => ['nullable', 'string', 'max:100', Rule::in(config('banks.list'))],
            'organization' => ['nullable', 'string', 'max:150'],
            'job_position' => ['nullable', 'string', 'max:150'],
            'division_id' => ['nullable', 'integer', Rule::exists('divisions', 'id')->where('is_active', true)],
            'reference_photo' => ['nullable', 'file', 'max:2048'],
        ], $this->userValidationMessages(), $this->userValidationAttributes());

        $role = UserRole::from((string) $validated['role']);
        $office = Location::query()->findOrFail((int) $validated['office_location_id']);
        $patternId = isset($validated['default_shift_pattern_id'])
            ? (int) $validated['default_shift_pattern_id']
            : ($office->default_shift_pattern_id ?? ShiftPattern::query()->where('is_active', true)->orderBy('id')->value('id'));

        if ($patternId === null) {
            throw ValidationException::withMessages([
                'default_shift_pattern_id' => ['Pola jadwal kerja wajib dipilih atau diatur pada kantor cabang.'],
            ]);
        }

        $division = isset($validated['division_id'])
            ? Division::query()->where('is_active', true)->findOrFail((int) $validated['division_id'])
            : null;

        $user = DB::transaction(function () use ($request, $validated, $actor, $role, $patternId, $division): User {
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
                'phone' => (string) $validated['phone'],
                'nik_ktp' => (string) $validated['nik_ktp'],
                'birth_date' => (string) $validated['birth_date'],
                'marital_status' => (string) $validated['marital_status'],
                'religion' => (string) $validated['religion'],
                'ktp_address' => (string) $validated['ktp_address'],
                'current_address' => (string) $validated['current_address'],
                'employment_status' => (string) $validated['employment_status'],
                'contract_end_date' => $validated['employment_status'] === 'KONTRAK' ? (string) $validated['contract_end_date'] : null,
                'bank_account_number' => (string) $validated['bank_account_number'],
                'bank_name' => $validated['bank_name'] ?? null,
                'organization' => $division !== null ? $division->name : ($validated['organization'] ?? null),
                'job_position' => $validated['job_position'] ?? null,
                'division_id' => $division !== null ? $division->id : null,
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

        $this->normalizePhoneAndBank($request);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'regex:/^08[0-9]{8,11}$/'],
            'nik_ktp' => ['sometimes', 'nullable', 'digits:16', Rule::unique('users', 'nik_ktp')->ignore($user->id)],
            'birth_date' => ['sometimes', 'nullable', 'date', 'before:today'],
            'marital_status' => ['sometimes', 'nullable', Rule::in(['BELUM_MENIKAH', 'MENIKAH', 'CERAI_HIDUP', 'CERAI_MATI'])],
            'religion' => ['sometimes', 'nullable', Rule::in(['ISLAM', 'KRISTEN_PROTESTAN', 'KATOLIK', 'HINDU', 'BUDDHA', 'KHONGHUCU'])],
            'ktp_address' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'current_address' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'role' => ['sometimes', Rule::in(array_column(UserRole::cases(), 'value'))],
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
            'employment_status' => ['sometimes', 'nullable', Rule::in(['KONTRAK', 'TETAP'])],
            'contract_end_date' => ['sometimes', 'nullable', 'date'],
            'bank_account_number' => ['sometimes', 'nullable', 'string', 'digits_between:8,20'],
            'bank_name' => ['sometimes', 'nullable', 'string', 'max:100', Rule::in(array_values(array_unique([...config('banks.list'), $user->bank_name])))],
            'organization' => ['nullable', 'string', 'max:150'],
            'job_position' => ['nullable', 'string', 'max:150'],
            'division_id' => ['sometimes', 'nullable', 'integer', Rule::exists('divisions', 'id')->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $user->division_id))],
            'reference_photo' => ['nullable', 'file', 'max:2048'],
        ], $this->userValidationMessages(), $this->userValidationAttributes());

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

        $finalEmployment = array_key_exists('employment_status', $validated)
            ? $validated['employment_status']
            : $user->employment_status;
        $finalJoinDate = isset($validated['join_date']) ? (string) $validated['join_date'] : $user->join_date->toDateString();

        if ($finalEmployment === 'TETAP') {
            $validated['contract_end_date'] = null;
        } elseif ($finalEmployment === 'KONTRAK') {
            $contractEnd = array_key_exists('contract_end_date', $validated)
                ? $validated['contract_end_date']
                : $user->contract_end_date?->toDateString();

            if ($contractEnd === null) {
                throw ValidationException::withMessages([
                    'contract_end_date' => ['Tanggal berakhir kontrak wajib diisi untuk status KONTRAK.'],
                ]);
            }

            if ($contractEnd < $finalJoinDate) {
                throw ValidationException::withMessages([
                    'contract_end_date' => ['Tanggal berakhir kontrak tidak boleh sebelum tanggal masuk.'],
                ]);
            }

            $validated['contract_end_date'] = $contractEnd;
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

            if (isset($validated['office_location_id'])
                && (int) $validated['office_location_id'] !== (int) $lockedUser->office_location_id
                && ! array_key_exists('default_shift_pattern_id', $validated)) {
                $newOffice = Location::query()->findOrFail((int) $validated['office_location_id']);
                $resolvedPattern = $newOffice->default_shift_pattern_id
                    ?? ShiftPattern::query()->where('is_active', true)->orderBy('id')->value('id');

                if ($resolvedPattern !== null) {
                    $validated['default_shift_pattern_id'] = $resolvedPattern;
                }
            }

            if (array_key_exists('division_id', $validated)) {
                $divisionId = $validated['division_id'] !== null ? (int) $validated['division_id'] : null;
                $division = $divisionId === null
                    ? null
                    : ($divisionId === $lockedUser->division_id
                        ? Division::query()->find($divisionId)
                        : Division::query()->where('is_active', true)->findOrFail($divisionId));
                if ($division !== null) {
                    $validated['organization'] = $division->name;
                } elseif ($lockedUser->division_id !== null) {
                    $validated['organization'] = null;
                }
            }

            $finalPatternId = array_key_exists('default_shift_pattern_id', $validated)
                ? ($validated['default_shift_pattern_id'] !== null ? (int) $validated['default_shift_pattern_id'] : null)
                : $lockedUser->default_shift_pattern_id;

            if ($finalPatternId === null
                && (array_key_exists('default_shift_pattern_id', $validated) || $newRole !== $oldRole)) {
                throw ValidationException::withMessages([
                    'default_shift_pattern_id' => ['Pola jadwal kerja wajib dipilih untuk semua role.'],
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

            // Prevent role change while an active session exists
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

                if ($newRole === UserRole::EMPLOYEE) {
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
                $nowLocal = CarbonImmutable::now('UTC')->setTimezone($timezone);
                $joinYear = CarbonImmutable::parse((string) $attributes['join_date'])->year;
                $this->balanceService->ensureBalanceForYear($lockedUser->fresh(), $joinYear, $nowLocal);
                $this->balanceService->recalculateLeaveRequestDays($todayLocal, $lockedUser->id);
            }

            if ($patternChanged) {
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

    public function destroyUser(Request $request, User $user): JsonResponse|RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($user->id === $actor->id) {
            abort(403, 'Dilarang menghapus akun sendiri.');
        }

        $validated = $request->validate([
            'force' => ['sometimes', 'boolean'],
            'confirmation' => ['nullable', 'string', 'max:255'],
        ]);
        $force = (bool) ($validated['force'] ?? false);
        $confirmation = $validated['confirmation'] ?? null;

        try {
            DB::transaction(function () use ($user, $actor, $force, $confirmation): void {
                $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

                if ($force) {
                    if ($confirmation !== 'HAPUS') {
                        throw ValidationException::withMessages([
                            'confirmation' => ['Ketik HAPUS untuk mengonfirmasi penghapusan permanen.'],
                        ]);
                    }

                    if ($lockedUser->role !== UserRole::EMPLOYEE) {
                        throw ValidationException::withMessages([
                            'user' => ['Akun HR Admin tidak dapat dihapus paksa beserta riwayat. Gunakan Nonaktifkan.'],
                        ]);
                    }

                    if ($lockedUser->is_active) {
                        throw ValidationException::withMessages([
                            'user' => ['Nonaktifkan (Resign) karyawan terlebih dahulu sebelum menghapus permanen beserta riwayat.'],
                        ]);
                    }
                } else {
                    if ($lockedUser->role === UserRole::HR_ADMIN && $lockedUser->is_active) {
                        $remainingHrIds = User::query()
                            ->where('role', UserRole::HR_ADMIN)
                            ->where('is_active', true)
                            ->where('id', '!=', $lockedUser->id)
                            ->lockForUpdate()
                            ->pluck('id')
                            ->all();

                        if (count($remainingHrIds) < 2) {
                            throw ValidationException::withMessages([
                                'user' => ['Gagal menghapus akun. Sistem mewajibkan minimal 2 HR Admin aktif agar proses saling verifikasi (peer review) tetap berjalan. Silakan tunjuk atau aktifkan HR Admin pengganti terlebih dahulu.'],
                            ]);
                        }
                    }

                    $hasHistory = AttendanceLog::query()
                        ->where('user_id', $lockedUser->id)
                        ->lockForUpdate()
                        ->exists()
                        || SalesVisit::query()
                            ->where('user_id', $lockedUser->id)
                            ->lockForUpdate()
                            ->exists()
                        || LeaveRequest::query()
                            ->where('user_id', $lockedUser->id)
                            ->lockForUpdate()
                            ->exists()
                        || DB::table('attendance_requests')
                            ->where('user_id', $lockedUser->id)
                            ->lockForUpdate()
                            ->exists();

                    if ($hasHistory) {
                        throw ValidationException::withMessages([
                            'user' => ['Karyawan sudah memiliki riwayat absensi, cuti, atau kunjungan. Gunakan Nonaktifkan (Resign) agar data historis tetap terjaga.'],
                        ]);
                    }
                }

                if ($this->hasRestrictedUserReferences($lockedUser)) {
                    throw ValidationException::withMessages([
                        'user' => ['Karyawan masih menjadi referensi data audit, jadwal, cuti, atau kunjungan. Gunakan Nonaktifkan (Resign) agar data historis tetap terjaga.'],
                    ]);
                }

                if ($force) {
                    $filePaths = $this->collectUserFilePaths($lockedUser);

                    $deletedCounts = [
                        'attendance_logs' => DB::table('attendance_logs')->where('user_id', $lockedUser->id)->delete(),
                        'leave_request_days' => DB::table('leave_request_days')->where('user_id', $lockedUser->id)->delete(),
                        'leave_requests' => DB::table('leave_requests')->where('user_id', $lockedUser->id)->delete(),
                        'attendance_requests' => DB::table('attendance_requests')->where('user_id', $lockedUser->id)->delete(),
                        'sales_visits' => DB::table('sales_visits')->where('user_id', $lockedUser->id)->delete(),
                        'leave_balances' => DB::table('leave_balances')->where('user_id', $lockedUser->id)->delete(),
                        'user_shift_schedules' => DB::table('user_shift_schedules')->where('user_id', $lockedUser->id)->delete(),
                        'notifications' => DB::table('notifications')
                            ->where('notifiable_type', $lockedUser->getMorphClass())
                            ->where('notifiable_id', $lockedUser->id)
                            ->delete(),
                        'sessions' => DB::table((string) config('session.table', 'sessions'))
                            ->where('user_id', $lockedUser->id)
                            ->delete(),
                        'password_reset_tokens' => DB::table('password_reset_tokens')
                            ->where('email', $lockedUser->email)
                            ->delete(),
                    ];

                    $this->audit->log(
                        actorId: $actor->id,
                        entity: 'users',
                        recordId: $lockedUser->id,
                        action: AuditAction::DELETE,
                        oldValues: $lockedUser->only(['nik', 'email', 'name', 'role', 'office_location_id', 'is_active']),
                        newValues: ['force' => true, 'deleted_records' => $deletedCounts],
                        reason: 'Hapus permanen karyawan resign beserta riwayat',
                    );

                    $lockedUser->delete();

                    $this->deleteUserFiles($filePaths);
                } else {
                    DB::table('leave_balances')->where('user_id', $lockedUser->id)->delete();
                    DB::table('user_shift_schedules')->where('user_id', $lockedUser->id)->delete();
                    DB::table('notifications')
                        ->where('notifiable_type', $lockedUser->getMorphClass())
                        ->where('notifiable_id', $lockedUser->id)
                        ->delete();

                    DB::table((string) config('session.table', 'sessions'))
                        ->where('user_id', $lockedUser->id)
                        ->delete();
                    DB::table('password_reset_tokens')
                        ->where('email', $lockedUser->email)
                        ->delete();

                    $photoPath = $lockedUser->reference_photo_url;
                    if ($photoPath !== null) {
                        DB::afterCommit(fn () => $this->imageEvidence->delete($photoPath));
                    }

                    $this->audit->log(
                        actorId: $actor->id,
                        entity: 'users',
                        recordId: $lockedUser->id,
                        action: AuditAction::DELETE,
                        oldValues: $lockedUser->only(['nik', 'email', 'name', 'role', 'office_location_id', 'is_active']),
                        reason: 'Hapus akun karyawan tanpa riwayat',
                    );

                    $lockedUser->delete();
                }
            });
        } catch (QueryException $exception) {
            report($exception);

            throw ValidationException::withMessages([
                'user' => ['Akun karyawan gagal dihapus karena masih terkait data lain. Gunakan Nonaktifkan (Resign) agar data historis tetap terjaga.'],
            ]);
        }

        $message = $force
            ? 'Akun karyawan beserta riwayat berhasil dihapus permanen.'
            : 'Akun karyawan berhasil dihapus.';

        return $request->expectsJson()
            ? response()->json(['message' => $message])
            : back()->with('success', $message);
    }

    /**
     * Generic per-rule Indonesian messages; attribute-specific keys win over
     * generic rule keys, so every employee field reports in Bahasa Indonesia
     * even when APP_LOCALE=en.
     *
     * @return array<string, string>
     */
    private function userValidationMessages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'string' => ':attribute harus berupa teks yang valid.',
            'integer' => ':attribute harus berupa angka bulat.',
            'numeric' => ':attribute harus berupa angka.',
            'boolean' => ':attribute harus bernilai benar atau salah.',
            'email' => ':attribute harus berupa alamat email yang valid.',
            'digits' => ':attribute harus terdiri dari :digits digit angka.',
            'digits_between' => ':attribute harus terdiri dari :min sampai :max digit angka.',
            'date' => ':attribute harus berupa tanggal yang valid.',
            'before' => ':attribute harus sebelum tanggal :date.',
            'after_or_equal' => ':attribute harus setelah atau sama dengan tanggal :date.',
            'in' => ':attribute yang dipilih tidak valid.',
            'enum' => ':attribute yang dipilih tidak valid.',
            'exists' => ':attribute yang dipilih tidak valid.',
            'unique' => ':attribute sudah digunakan.',
            'confirmed' => 'Konfirmasi :attribute tidak cocok.',
            'min' => ':attribute minimal :min karakter.',
            'max' => ':attribute maksimal :max karakter.',
            'file' => ':attribute harus berupa file yang valid.',
            'regex' => ':attribute formatnya tidak valid.',
            'required_if' => ':attribute wajib diisi.',
            'birth_date.before' => 'Tanggal lahir harus sebelum hari ini.',
            'phone.required' => 'Nomor HP wajib diisi.',
            'phone.regex' => 'Nomor HP harus diawali 08 dan terdiri dari 10–13 digit angka.',
            'bank_account_number.required' => 'Nomor rekening bank wajib diisi.',
            'bank_account_number.digits_between' => 'Nomor rekening bank harus terdiri dari 8–20 digit angka.',
            'reference_photo.max' => 'Ukuran foto referensi maksimal 2 MB.',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function userValidationAttributes(): array
    {
        return [
            'nik' => 'NIK',
            'email' => 'Email',
            'name' => 'Nama',
            'phone' => 'Nomor HP',
            'nik_ktp' => 'NIK KTP',
            'birth_date' => 'Tanggal lahir',
            'marital_status' => 'Status perkawinan',
            'religion' => 'Agama',
            'ktp_address' => 'Alamat KTP',
            'current_address' => 'Alamat domisili',
            'password' => 'Kata sandi',
            'password_confirmation' => 'Konfirmasi kata sandi',
            'role' => 'Role',
            'office_location_id' => 'Kantor cabang',
            'default_shift_pattern_id' => 'Pola jadwal shift',
            'join_date' => 'Tanggal masuk',
            'employment_status' => 'Status kepegawaian',
            'contract_end_date' => 'Tanggal akhir kontrak',
            'bank_account_number' => 'Nomor rekening bank',
            'bank_name' => 'Nama bank',
            'organization' => 'Organisasi',
            'job_position' => 'Jabatan',
            'division_id' => 'Divisi',
            'reference_photo' => 'Foto referensi',
            'is_active' => 'Status aktif',
        ];
    }

    private function normalizePhoneAndBank(Request $request): void
    {
        if ($request->filled('phone')) {
            $request->merge(['phone' => $this->normalizePhoneNumber((string) $request->input('phone'))]);
        }

        if ($request->filled('bank_account_number')) {
            $request->merge(['bank_account_number' => trim((string) $request->input('bank_account_number'))]);
        }
    }

    private function normalizePhoneNumber(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (str_starts_with($digits, '62')) {
            $digits = '0'.substr($digits, 2);
        }

        return $digits;
    }

    private function hasRestrictedUserReferences(User $user): bool
    {
        return DB::table('audit_logs')
            ->where('actor_id', $user->id)
            ->lockForUpdate()
            ->exists()
            || DB::table('user_shift_schedules')
                ->where('created_by', $user->id)
                ->lockForUpdate()
                ->exists()
            || DB::table('leave_requests')
                ->where('reviewed_by', $user->id)
                ->lockForUpdate()
                ->exists()
            || DB::table('leave_request_days')
                ->where('cancelled_by', $user->id)
                ->lockForUpdate()
                ->exists()
            || DB::table('attendance_logs')
                ->where(fn ($query) => $query
                    ->where('clock_in_reviewed_by', $user->id)
                    ->orWhere('clock_out_reviewed_by', $user->id))
                ->lockForUpdate()
                ->exists()
            || DB::table('sales_visits')
                ->where('reviewed_by', $user->id)
                ->lockForUpdate()
                ->exists()
            || DB::table('export_mappings')
                ->where('updated_by', $user->id)
                ->lockForUpdate()
                ->exists();
    }

    /**
     * @return list<string>
     */
    private function collectUserFilePaths(User $user): array
    {
        /** @var array<string, true> $paths */
        $paths = [];

        $add = static function (mixed $path) use (&$paths): void {
            if (is_string($path) && $path !== '') {
                $paths[$path] = true;
            }
        };

        $add($user->reference_photo_url);

        foreach (DB::table('attendance_logs')->where('user_id', $user->id)->get(['clock_in_photo_url', 'clock_out_photo_url']) as $row) {
            $add($row->clock_in_photo_url);
            $add($row->clock_out_photo_url);
        }

        foreach (DB::table('sales_visits')->where('user_id', $user->id)->get(['visit_in_photo_url']) as $row) {
            $add($row->visit_in_photo_url);
        }

        foreach (['leave_requests', 'attendance_requests'] as $table) {
            foreach (DB::table($table)->where('user_id', $user->id)->get(['attachment_path', 'attachment_paths']) as $row) {
                $add($row->attachment_path);

                $decoded = json_decode((string) $row->attachment_paths, true);
                foreach (is_array($decoded) ? $decoded : [] as $path) {
                    $add($path);
                }
            }
        }

        return array_keys($paths);
    }

    /**
     * @param  list<string>  $paths
     */
    private function deleteUserFiles(array $paths): void
    {
        $delete = function () use ($paths): void {
            foreach ($paths as $path) {
                $this->imageEvidence->delete($path);
            }
        };

        // RefreshDatabase keeps the test transaction open, so afterCommit never fires there.
        if (app()->runningUnitTests()) {
            $delete();

            return;
        }

        DB::afterCommit($delete);
    }

    public const int HR_RESET_PENDING_MINUTES = 30;

    public static function hrResetPendingKey(int $userId): string
    {
        return "hr_password_reset_pending:{$userId}";
    }

    /**
     * Resetting another HR_ADMIN is two-step: the requester re-enters their own password, then a
     * different HR admin approves. With no other HR admin available only the first step applies.
     */
    public function resetPassword(Request $request, User $user): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($user->id === $actor->id) {
            abort(403, 'Dilarang mereset password akun sendiri lewat panel admin.');
        }

        $isHrTarget = $user->role === UserRole::HR_ADMIN;

        $validated = $request->validate([
            'new_password' => ['required', 'string', app()->isProduction() ? Password::defaults() : 'min:8'],
            'actor_password' => [Rule::requiredIf($isHrTarget), 'nullable', 'string'],
        ]);

        if (! $isHrTarget) {
            $this->applyPasswordReset($user, Hash::make((string) $validated['new_password']), $actor);

            return response()->json(['message' => 'Password direset. Karyawan wajib mengganti password saat login berikutnya.']);
        }

        $this->assertActorPassword($actor, (string) $validated['actor_password']);

        $hasSecondApprover = User::query()
            ->where('role', UserRole::HR_ADMIN)
            ->where('is_active', true)
            ->whereNotIn('id', [$actor->id, $user->id])
            ->exists();

        if (! $hasSecondApprover) {
            $this->applyPasswordReset($user, Hash::make((string) $validated['new_password']), $actor, ['approval' => 'step_up_only']);

            return response()->json(['message' => 'Password HR Admin direset. Wajib diganti saat login berikutnya.']);
        }

        Cache::put(self::hrResetPendingKey($user->id), [
            'requested_by' => $actor->id,
            'password_hash' => Hash::make((string) $validated['new_password']),
        ], now()->addMinutes(self::HR_RESET_PENDING_MINUTES));

        $this->audit->log(
            actorId: $actor->id,
            entity: 'users',
            recordId: $user->id,
            action: AuditAction::RESET_PASSWORD,
            newValues: ['status' => 'REQUESTED'],
        );

        return response()->json([
            'pending' => true,
            'message' => 'Permintaan reset dikirim. HR Admin lain harus menyetujui dalam '.self::HR_RESET_PENDING_MINUTES.' menit.',
        ], 202);
    }

    public function approveHrPasswordReset(Request $request, User $user): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($user->role !== UserRole::HR_ADMIN) {
            abort(422, 'Persetujuan hanya untuk reset password HR Admin.');
        }
        if ($user->id === $actor->id) {
            abort(403, 'Dilarang menyetujui reset password akun sendiri.');
        }

        $validated = $request->validate(['actor_password' => ['required', 'string']]);
        $this->assertActorPassword($actor, (string) $validated['actor_password']);

        /** @var array{requested_by: int, password_hash: string}|null $pending */
        $pending = Cache::get(self::hrResetPendingKey($user->id));
        if ($pending === null) {
            abort(404, 'Tidak ada permintaan reset yang menunggu, atau sudah kedaluwarsa.');
        }
        if ($pending['requested_by'] === $actor->id) {
            abort(403, 'Permintaan harus disetujui HR Admin lain, bukan pemohon.');
        }

        Cache::forget(self::hrResetPendingKey($user->id));
        $this->applyPasswordReset($user, $pending['password_hash'], $actor, ['requested_by' => $pending['requested_by'], 'approval' => 'second_admin']);

        return response()->json(['message' => 'Reset password HR Admin disetujui. Wajib diganti saat login berikutnya.']);
    }

    private function assertActorPassword(User $actor, string $password): void
    {
        if (! Hash::check($password, (string) $actor->password)) {
            throw ValidationException::withMessages(['actor_password' => ['Password Anda salah.']]);
        }
    }

    /**
     * @param  array<string, mixed>  $auditExtra
     */
    private function applyPasswordReset(User $user, string $passwordHash, User $actor, array $auditExtra = []): void
    {
        $user->forceFill([
            'password' => $passwordHash,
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
            newValues: ['must_change_password' => true, ...$auditExtra],
        );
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
