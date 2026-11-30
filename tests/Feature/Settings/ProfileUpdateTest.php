<?php

use App\Enums\UserRole;
use App\Models\Location;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

test('profile page is displayed', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get(route('profile.edit'));

    $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('office/Profil')
        ->where('office.name', $user->officeLocation->name)
        ->where('profilePhotoUrl', null)
    );
});

test('hr profile uses admin-specific page component', function () {
    $office = Location::factory()->create();
    $hr = User::factory()->create([
        'role' => UserRole::HR_ADMIN,
        'office_location_id' => $office->id,
    ]);

    $this->actingAs($hr)
        ->get(route('profile.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/Profil')
        );
});

test('profile information can be updated', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    $user->refresh();

    expect($user->name)->toBe('Test User');
    expect($user->email)->toBe('test@example.com');
    expect($user->email_verified_at)->toBeNull();
});

test('email verification status is unchanged when the email address is unchanged', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Test User',
            'email' => $user->email,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    expect($user->refresh()->email_verified_at)->not->toBeNull();
});

test('settings profile and appearance require password change and consent while security remains accessible', function () {
    $mustChangeUser = User::factory()->create([
        'must_change_password' => true,
        'consent_accepted_at' => null,
    ]);

    $this->actingAs($mustChangeUser)->get(route('profile.edit'))->assertRedirect('/settings/security');
    $this->actingAs($mustChangeUser)->get(route('appearance.edit'))->assertRedirect('/settings/security');
    $this->actingAs($mustChangeUser)->get('/settings/security')->assertOk();

    $unconsentedUser = User::factory()->create([
        'must_change_password' => false,
        'consent_accepted_at' => null,
    ]);

    $this->actingAs($unconsentedUser)->get(route('profile.edit'))->assertRedirect('/consent');
    $this->actingAs($unconsentedUser)->get(route('appearance.edit'))->assertRedirect('/consent');
    $this->actingAs($unconsentedUser)->get('/settings/security')->assertOk();
});
