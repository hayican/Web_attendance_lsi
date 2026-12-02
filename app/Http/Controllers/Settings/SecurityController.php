<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureSingleSession;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class SecurityController extends Controller
{
    /**
     * Show the user's security settings page.
     */
    public function edit(Request $request): Response
    {
        $props = [
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'mustChangePassword' => (bool) $request->user()?->must_change_password,
        ];

        return Inertia::render('settings/Security', $props);
    }

    /**
     * Update the user's password.
     */
    public function update(PasswordUpdateRequest $request): RedirectResponse
    {
        $user = $request->user();
        $wasForced = (bool) $user?->must_change_password;

        $user?->update([
            'password' => $request->password,
            'must_change_password' => false,
        ]);

        $request->session()->regenerate();

        if ($user !== null) {
            Cache::put(
                EnsureSingleSession::key((int) $user->id),
                $request->session()->getId(),
                now()->addMinutes((int) config('session.lifetime', 120)),
            );
        }

        if ($wasForced) {
            return redirect()->to('/dashboard');
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Password updated.')]);

        return back();
    }
}
