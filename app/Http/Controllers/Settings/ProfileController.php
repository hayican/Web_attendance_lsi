<?php

namespace App\Http\Controllers\Settings;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ImageEvidenceService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    public function __construct(private readonly ImageEvidenceService $imageEvidence) {}

    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $user->loadMissing('division:id,name');

        $component = match ($user->role) {
            UserRole::HR_ADMIN => 'admin/Profil',
            default => 'office/Profil',
        };

        return Inertia::render($component, [
            'status' => $request->session()->get('status'),
            'profilePhotoUrl' => $user->reference_photo_url !== null
                ? $this->imageEvidence->signedUrl($user->reference_photo_url)
                : null,
            'employeeProfile' => [
                'nik' => $user->nik,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'nik_ktp' => $user->nik_ktp,
                'birth_date' => $user->birth_date?->toDateString(),
                'marital_status' => $user->marital_status,
                'religion' => $user->religion,
                'ktp_address' => $user->ktp_address,
                'current_address' => $user->current_address,
                'join_date' => $user->join_date->toDateString(),
                'employment_status' => $user->employment_status,
                'contract_end_date' => $user->contract_end_date?->toDateString(),
                'bank_account_number' => $user->bank_account_number,
                'bank_name' => $user->bank_name,
                'organization' => $user->organization,
                'job_position' => $user->job_position,
                'division_id' => $user->division_id,
                'division_name' => $user->division?->name,
            ],
        ]);
    }
}
