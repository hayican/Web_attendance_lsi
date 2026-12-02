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

        $component = match ($user->role) {
            UserRole::EMPLOYEE_SALES => 'sales/Profil',
            UserRole::HR_ADMIN => 'admin/Profil',
            default => 'office/Profil',
        };

        return Inertia::render($component, [
            'status' => $request->session()->get('status'),
            'profilePhotoUrl' => $user->reference_photo_url !== null
                ? $this->imageEvidence->signedUrl($user->reference_photo_url)
                : null,
        ]);
    }
}
