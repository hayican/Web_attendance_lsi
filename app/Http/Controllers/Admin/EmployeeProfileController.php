<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Location;
use App\Models\ShiftPattern;
use App\Models\User;
use App\Services\ImageEvidenceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class EmployeeProfileController extends Controller
{
    public function __construct(private readonly ImageEvidenceService $imageEvidence) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'office_location_id' => ['nullable', 'integer'],
            'employment_status' => ['nullable', 'in:KONTRAK,TETAP'],
            'is_active' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $today = CarbonImmutable::now('Asia/Jakarta')->startOfDay();
        $soon = $today->addDays(30);

        $users = User::query()
            ->with(['officeLocation:id,name', 'defaultShiftPattern:id,name'])
            ->when(isset($filters['office_location_id']), fn ($q) => $q->where('office_location_id', (int) $filters['office_location_id']))
            ->when(isset($filters['employment_status']), fn ($q) => $q->where('employment_status', $filters['employment_status']))
            ->when(array_key_exists('is_active', $filters), fn ($q) => $q->where('is_active', (bool) $filters['is_active']))
            ->when(isset($filters['search']), function ($q) use ($filters): void {
                $term = trim((string) $filters['search']);
                $q->where(function ($inner) use ($term): void {
                    $inner->where('name', 'like', "%{$term}%")
                        ->orWhere('nik', 'like', "%{$term}%")
                        ->orWhere('email', 'like', "%{$term}%");
                });
            })
            ->orderBy('name')
            ->get()
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'nik' => $user->nik,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'nik_ktp_masked' => $this->maskNikKtp($user->nik_ktp),
                'bank_account_number_masked' => $this->maskBank($user->bank_account_number),
                'bank_name' => $user->bank_name,
                'role' => $user->role->value,
                'office_location_id' => $user->office_location_id,
                'office_location_name' => $user->officeLocation?->name,
                'default_shift_pattern_id' => $user->default_shift_pattern_id,
                'default_shift_pattern_name' => $user->defaultShiftPattern?->name,
                'employment_status' => $user->employment_status,
                'is_active' => $user->is_active,
                'join_date' => $user->join_date->toDateString(),
                'contract_end_date' => $user->contract_end_date?->toDateString(),
                'contract_alert' => $this->contractAlert($user->contract_end_date, $today, $soon),
            ]);

        return Inertia::render('admin/EmployeeProfiles', [
            'users' => $users,
            'offices' => Location::query()->where('type', 'OFFICE')->orderBy('name')->get(['id', 'name']),
            'shiftPatterns' => ShiftPattern::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'filters' => $filters,
            'options' => [
                'employment_status' => ['KONTRAK', 'TETAP'],
                'marital_status' => ['BELUM_MENIKAH', 'MENIKAH', 'CERAI_HIDUP', 'CERAI_MATI'],
                'religion' => ['ISLAM', 'KRISTEN_PROTESTAN', 'KATOLIK', 'HINDU', 'BUDDHA', 'KHONGHUCU'],
            ],
        ]);
    }

    public function show(User $user): JsonResponse
    {
        $user->loadMissing(['officeLocation:id,name', 'defaultShiftPattern:id,name']);

        return response()->json([
            'id' => $user->id,
            'nik' => $user->nik,
            'email' => $user->email,
            'name' => $user->name,
            'phone' => $user->phone,
            'nik_ktp' => $user->nik_ktp,
            'birth_date' => $user->birth_date?->toDateString(),
            'marital_status' => $user->marital_status,
            'religion' => $user->religion,
            'ktp_address' => $user->ktp_address,
            'current_address' => $user->current_address,
            'role' => $user->role->value,
            'office_location_id' => $user->office_location_id,
            'office_location_name' => $user->officeLocation?->name,
            'default_shift_pattern_id' => $user->default_shift_pattern_id,
            'default_shift_pattern_name' => $user->defaultShiftPattern?->name,
            'join_date' => $user->join_date->toDateString(),
            'employment_status' => $user->employment_status,
            'contract_end_date' => $user->contract_end_date?->toDateString(),
            'organization' => $user->organization,
            'job_position' => $user->job_position,
            'job_level' => $user->job_level,
            'bank_account_number' => $user->bank_account_number,
            'bank_name' => $user->bank_name,
            'is_active' => $user->is_active,
            'reference_photo_url' => $user->reference_photo_url !== null
                ? $this->imageEvidence->signedUrl($user->reference_photo_url)
                : null,
        ]);
    }

    private function maskNikKtp(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return str_repeat('*', max(0, strlen($value) - 4)).substr($value, -4);
    }

    private function maskBank(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return str_repeat('*', max(0, strlen($value) - 4)).substr($value, -4);
    }

    private function contractAlert(?\DateTimeInterface $end, CarbonImmutable $today, CarbonImmutable $soon): ?string
    {
        if ($end === null) {
            return null;
        }

        $end = CarbonImmutable::instance($end);

        if ($end->lt($today)) {
            return 'EXPIRED';
        }

        return $end->lte($soon) ? 'EXPIRING_SOON' : null;
    }
}
