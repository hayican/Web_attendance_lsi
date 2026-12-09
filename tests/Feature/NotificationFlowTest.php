<?php

use App\Enums\AttendanceSource;
use App\Enums\LeaveType;
use App\Enums\LocationType;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Http\Middleware\EnsureDeviceCookie;
use App\Models\AttendanceLog;
use App\Models\Location;
use App\Models\Shift;
use App\Models\ShiftPattern;
use App\Models\User;
use App\Notifications\StatusChangedNotification;
use App\Services\ShiftScheduleGeneratorService;
use App\Services\TokenGuardService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

function notifSetup(): array
{
    $office = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'latitude' => -6.2000000,
        'longitude' => 106.8166667,
        'radius_m' => 50,
        'timezone' => 'Asia/Jakarta',
        'work_days' => [1, 2, 3, 4, 5],
    ]);

    $shift = Shift::query()->create([
        'code' => 'NTF-'.Str::random(4),
        'name' => 'Office',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
        'grace_period_minutes' => 10,
        'auto_close_hours' => 5,
        'is_active' => true,
    ]);

    $pattern = ShiftPattern::query()->create([
        'name' => 'Pat-'.Str::random(4),
        'mon_shift_id' => $shift->id,
        'tue_shift_id' => $shift->id,
        'wed_shift_id' => $shift->id,
        'thu_shift_id' => $shift->id,
        'fri_shift_id' => $shift->id,
        'sat_shift_id' => $shift->id,
        'sun_shift_id' => $shift->id,
        'is_active' => true,
    ]);

    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => $pattern->id,
        'join_date' => '2025-01-01',
    ]);

    $hr = User::factory()->create([
        'role' => UserRole::HR_ADMIN,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => $pattern->id,
        'join_date' => '2025-01-01',
    ]);

    $inactiveHr = User::factory()->create([
        'role' => UserRole::HR_ADMIN,
        'is_active' => false,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => $pattern->id,
        'join_date' => '2025-01-01',
    ]);

    return [$employee, $hr, $inactiveHr, $office, $shift];
}

test('inertia shares up to 20 notifications and single read + read-all + isolation work', function () {
    [$employee, $hr] = notifSetup();

    for ($i = 1; $i <= 25; $i++) {
        $employee->notify(new StatusChangedNotification("Judul {$i}", "Pesan {$i}", '/attendance/history'));
    }

    $this->actingAs($employee)
        ->get('/leave')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('notifications', 20)
            ->where('unreadNotifications', 25)
        );

    $firstNotif = $employee->notifications()->latest()->firstOrFail();

    // Isolation: another user cannot mark employee's notification as read
    $this->actingAs($hr)
        ->postJson("/notifications/{$firstNotif->id}/read")
        ->assertNotFound();

    // Mark single notification as read (JSON)
    $this->actingAs($employee)
        ->postJson("/notifications/{$firstNotif->id}/read")
        ->assertOk()
        ->assertJson(['ok' => true]);

    expect($firstNotif->fresh()->read_at)->not->toBeNull()
        ->and($employee->unreadNotifications()->count())->toBe(24);

    // Mark single notification as read (non-JSON redirects back)
    $secondNotif = $employee->unreadNotifications()->firstOrFail();
    $this->actingAs($employee)
        ->from('/dashboard')
        ->post("/notifications/{$secondNotif->id}/read")
        ->assertRedirect('/dashboard');

    expect($secondNotif->fresh()->read_at)->not->toBeNull()
        ->and($employee->unreadNotifications()->count())->toBe(23);

    // Mark all as read (JSON)
    $this->actingAs($employee)
        ->postJson('/notifications/read-all')
        ->assertOk()
        ->assertJson(['ok' => true]);

    expect($employee->unreadNotifications()->count())->toBe(0);

    // Mark all as read (non-JSON redirects back)
    $employee->notify(new StatusChangedNotification('Baru', 'Pesan baru', '/attendance/history'));
    $this->actingAs($employee)
        ->from('/dashboard')
        ->post('/notifications/read-all')
        ->assertRedirect('/dashboard');

    expect($employee->unreadNotifications()->count())->toBe(0);
});

test('leave, attendance request, and NOO store notify active HR admins excluding actor', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    [$employee, $hr, $inactiveHr] = notifSetup();
    app(ShiftScheduleGeneratorService::class)->generateForUser($employee, CarbonImmutable::parse('2026-11-20', 'Asia/Jakarta'), 95);

    // 1. LeaveController::store()
    $this->actingAs($employee)->postJson('/leave', [
        'type' => LeaveType::IZIN->value,
        'start_date' => '2026-11-23',
        'end_date' => '2026-11-23',
        'reason' => 'Keperluan keluarga',
    ])->assertCreated();

    $leaveNotif = $hr->notifications()->latest()->first();
    expect($leaveNotif)->not->toBeNull()
        ->and($leaveNotif->data['title'])->toBe('Pengajuan Baru')
        ->and($leaveNotif->data['url'])->toBe('/admin/leaves')
        ->and($inactiveHr->notifications()->count())->toBe(0);

    $hr->notifications()->delete();

    // 2. AttendanceRequestController::store()
    $this->actingAs($employee)->post('/attendance-requests', [
        'work_date' => '2026-11-20',
        'request_type' => 'CLOCK_IN',
        'clock_in_time' => '08:00',
        'reason' => 'Lupa absen masuk',
        'attachment' => UploadedFile::fake()->image('bukti.jpg', 300, 300),
    ])->assertCreated();

    $attReqNotif = $hr->notifications()->latest()->first();
    expect($attReqNotif->data['title'])->toBe('Pengajuan Absensi Baru')
        ->and($attReqNotif->data['url'])->toBe('/admin/leaves?tab=absensi')
        ->and($attReqNotif->data['message'])->toContain('2026-11-20');

    $hr->notifications()->delete();

    // 3. SalesVisitController::storeNoo()
    $this->actingAs($employee)->postJson('/attendance/sales/noo', [
        'name' => 'Toko Berkah Jaya',
        'address' => 'Jl. Sudirman No. 1',
        'lat' => -6.2000000,
        'lng' => 106.8166667,
        'accuracy_m' => 10,
    ])->assertCreated();

    $nooNotif = $hr->notifications()->latest()->first();
    expect($nooNotif->data['title'])->toBe('Pengajuan Toko Baru (NOO)')
        ->and($nooNotif->data['url'])->toBe('/admin/master-data?tab=outlets')
        ->and($nooNotif->data['message'])->toContain('Toko Berkah Jaya');

    // Self-submission by HR_ADMIN excludes actor
    $hr->notifications()->delete();
    app(ShiftScheduleGeneratorService::class)->generateForUser($hr, CarbonImmutable::parse('2026-11-20', 'Asia/Jakarta'), 95);
    $this->actingAs($hr)->post('/attendance-requests', [
        'work_date' => '2026-11-20',
        'request_type' => 'CLOCK_IN',
        'clock_in_time' => '08:00',
        'reason' => 'Lupa absen masuk',
        'attachment' => UploadedFile::fake()->image('bukti-hr.jpg', 300, 300),
    ])->assertCreated();

    expect($hr->notifications()->count())->toBe(0);

    CarbonImmutable::setTestNow();
});

test('office clockIn and clockOut notify HR admins on PENDING_REVIEW and skip replay', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 08:05:00', 'Asia/Jakarta'));

    [$employee, $hr] = notifSetup();
    $tokens = app(TokenGuardService::class);
    $deviceId = (string) Str::uuid();

    $gpsIn = $tokens->issueGpsSessionToken($employee->id);
    $camIn = $tokens->issueCameraToken($employee->id);
    $inKey = (string) Str::uuid();

    $this->actingAs($employee)
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, $deviceId)
        ->postJson('/attendance/office/clock-in', [
            'idempotency_key' => $inKey,
            'lat' => -6.2003500,
            'lng' => 106.8166667,
            'accuracy_m' => 80,
            'gps_session_token' => $gpsIn['token'],
            'camera_token' => $camIn['token'],
            'photo' => UploadedFile::fake()->image('in.jpg', 320, 240),
            'notes' => 'Sinyal dalam gedung',
        ])
        ->assertCreated()
        ->assertJsonPath('attendance.clock_in_status', VerificationStatus::PENDING_REVIEW->value);

    expect($hr->notifications()->count())->toBe(1);
    $inNotif = $hr->notifications()->latest()->first();
    expect($inNotif->data['title'])->toBe('Absensi Perlu Tinjauan')
        ->and($inNotif->data['url'])->toBe('/admin/dashboard');

    // Replay does not send duplicate notification
    $this->actingAs($employee)
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, $deviceId)
        ->postJson('/attendance/office/clock-in', [
            'idempotency_key' => $inKey,
            'lat' => -6.2003500,
            'lng' => 106.8166667,
            'accuracy_m' => 80,
            'gps_session_token' => $gpsIn['token'],
            'camera_token' => $camIn['token'],
            'photo' => UploadedFile::fake()->image('in-replay.jpg', 320, 240),
            'notes' => 'Sinyal dalam gedung',
        ])
        ->assertOk()
        ->assertJsonPath('idempotent_replay', true);

    expect($hr->notifications()->count())->toBe(1);

    // Clock-Out PENDING_REVIEW
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 16:05:00', 'Asia/Jakarta'));
    $gpsOut = $tokens->issueGpsSessionToken($employee->id);
    $camOut = $tokens->issueCameraToken($employee->id);
    $outKey = (string) Str::uuid();

    $this->actingAs($employee)
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, $deviceId)
        ->postJson('/attendance/office/clock-out', [
            'idempotency_key' => $outKey,
            'lat' => -6.2003500,
            'lng' => 106.8166667,
            'accuracy_m' => 80,
            'gps_session_token' => $gpsOut['token'],
            'camera_token' => $camOut['token'],
            'photo' => UploadedFile::fake()->image('out.jpg', 320, 240),
            'notes' => 'Sinyal lemah',
        ])
        ->assertOk()
        ->assertJsonPath('attendance.clock_out_status', VerificationStatus::PENDING_REVIEW->value);

    expect($hr->notifications()->count())->toBe(2);

    CarbonImmutable::setTestNow();
});

test('HrReviewController notifies log owners on reviewAttendance, correctAttendanceStatus, and bulkApprove', function () {
    Mail::fake();
    [$employee, $hr, , $office] = notifSetup();
    $secondHr = User::factory()->create([
        'role' => UserRole::HR_ADMIN,
        'office_location_id' => $office->id,
        'join_date' => '2025-01-01',
    ]);

    $log = AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-20',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-20 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::PENDING_REVIEW,
        'clock_out_at' => CarbonImmutable::parse('2026-11-20 16:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    // 1a. reviewAttendance APPROVED (clock_in)
    $this->actingAs($hr)->postJson("/admin/attendance/{$log->id}/review", [
        'phase' => 'clock_in',
        'decision' => VerificationStatus::APPROVED->value,
    ])->assertOk();

    $notif1 = $employee->notifications()->latest()->first();
    expect($notif1->data['title'])->toBe('Absensi Disetujui')
        ->and($notif1->data['url'])->toBe('/attendance/history');

    // 1b. reviewAttendance REJECTED (clock_out)
    $this->actingAs($hr)->postJson("/admin/attendance/{$log->id}/review", [
        'phase' => 'clock_out',
        'decision' => VerificationStatus::REJECTED->value,
        'reject_reason' => 'Foto buram',
    ])->assertOk();

    $notif2 = $employee->notifications()->where('id', '!=', $notif1->id)->first();
    expect($notif2->data['title'])->toBe('Absensi Ditolak')
        ->and($notif2->data['url'])->toBe('/attendance/history');

    // 1c. reviewAttendance REJECTED for HR_ADMIN owner routes to /admin/absen-saya
    $hrLog = AttendanceLog::query()->create([
        'user_id' => $secondHr->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-20',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-20 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    $this->actingAs($hr)->postJson("/admin/attendance/{$hrLog->id}/review", [
        'phase' => 'clock_in',
        'decision' => VerificationStatus::REJECTED->value,
        'reject_reason' => 'Lokasi tidak sesuai',
    ])->assertOk();

    $hrNotif = $secondHr->notifications()->latest()->first();
    expect($hrNotif->data['title'])->toBe('Absensi Ditolak')
        ->and($hrNotif->data['url'])->toBe('/admin/absen-saya');

    // 2. correctAttendanceStatus
    $this->actingAs($hr)->postJson("/admin/attendance/{$log->id}/correct", [
        'phase' => 'clock_out',
        'reason' => 'Verifikasi ulang valid',
    ])->assertOk();

    $notif3 = $employee->notifications()->whereNotIn('id', [$notif1->id, $notif2->id])->first();
    expect($notif3->data['title'])->toBe('Status Absensi Dikoreksi')
        ->and($notif3->data['url'])->toBe('/attendance/history');

    // 3. bulkApprove
    $bulkLog = AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-21',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-21 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    $this->actingAs($hr)->postJson('/admin/reviews/bulk-approve', [
        'items' => [
            ['kind' => 'attendance', 'id' => $bulkLog->id, 'phase' => 'clock_in'],
        ],
    ])->assertOk()->assertJson(['approved_count' => 1]);

    $notif4 = $employee->notifications()->whereNotIn('id', [$notif1->id, $notif2->id, $notif3->id])->first();
    expect($employee->notifications()->count())->toBe(4)
        ->and($notif4->data['title'])->toBe('Absensi Disetujui')
        ->and($notif4->data['url'])->toBe('/attendance/history');
});
