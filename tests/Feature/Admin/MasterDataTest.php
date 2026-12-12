<?php

use App\Enums\AuditAction;
use App\Enums\HolidayType;
use App\Enums\LeaveDayStatus;
use App\Enums\LeaveStatus;
use App\Enums\LeaveType;
use App\Enums\LocationStatus;
use App\Enums\LocationType;
use App\Enums\ScheduleSource;
use App\Enums\UserRole;
use App\Http\Middleware\EnsureSingleSession;
use App\Models\ActivityCategory;
use App\Models\AuditLog;
use App\Models\Division;
use App\Models\ExportMapping;
use App\Models\Holiday;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestDay;
use App\Models\Location;
use App\Models\Shift;
use App\Models\ShiftPattern;
use App\Models\User;
use App\Models\UserShiftSchedule;
use App\Services\LeaveBalanceService;
use App\Services\LoginThrottleService;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

test('HR admin cannot manipulate self and system enforces minimum 2 active HR admins', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE]);
    $hr1 = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id, 'is_active' => true]);
    $hr2 = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id, 'is_active' => true]);
    $shift = Shift::query()->create([
        'code' => 'DEMO',
        'name' => 'Demote Shift',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
    ]);
    $pattern = ShiftPattern::query()->create([
        'name' => 'Demote Pattern',
        'mon_shift_id' => $shift->id,
        'tue_shift_id' => $shift->id,
        'wed_shift_id' => $shift->id,
        'thu_shift_id' => $shift->id,
        'fri_shift_id' => $shift->id,
    ]);

    // Self-manipulation blocked
    $this->actingAs($hr1)->patchJson("/admin/users/{$hr1->id}", ['is_active' => false])->assertForbidden();
    $this->actingAs($hr1)->patchJson("/admin/users/{$hr1->id}", ['office_location_id' => $office->id])->assertForbidden();
    $this->actingAs($hr1)->patchJson("/admin/users/{$hr1->id}", ['default_shift_pattern_id' => null])->assertForbidden();
    $this->actingAs($hr1)->postJson("/admin/users/{$hr1->id}/reset-password", ['new_password' => 'secret123'])->assertForbidden();
    // Resetting another HR admin needs the actor's own password (step-up); without it the request is invalid.
    $this->actingAs($hr1)->postJson("/admin/users/{$hr2->id}/reset-password", ['new_password' => 'secret123'])->assertUnprocessable();
    $this->actingAs($hr1)->postJson("/admin/users/{$hr1->id}/unlock")->assertForbidden();

    // Demoting hr2 when only 2 active HR_ADMINs exist must be blocked (422)
    $this->actingAs($hr1)->patchJson("/admin/users/{$hr2->id}", [
        'role' => UserRole::EMPLOYEE->value,
        'default_shift_pattern_id' => $pattern->id,
    ])->assertUnprocessable();

    // Adding a 3rd HR_ADMIN allows demoting hr2 + records audit_logs
    $hr3 = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id, 'is_active' => true]);

    $this->actingAs($hr1)->patchJson("/admin/users/{$hr2->id}", [
        'role' => UserRole::EMPLOYEE->value,
        'default_shift_pattern_id' => $pattern->id,
    ])->assertOk();

    expect(AuditLog::query()->where('entity', 'users')->where('record_id', $hr2->id)->where('action', AuditAction::UPDATE)->exists())->toBeTrue();
    expect($hr3->is_active)->toBeTrue();
});

test('HR can unlock user, import leave balances without formula injection, verify NOO, and create collective leave', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $emp = User::factory()->create(['nik' => 'EMP777', 'role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id, 'join_date' => '2024-01-01']);

    app(LoginThrottleService::class)->recordFailure('EMP777', '10.0.0.5', $emp->id);
    $this->actingAs($hr)->postJson("/admin/users/{$emp->id}/unlock")
        ->assertOk()
        ->assertJsonPath('lock_version', 1);

    // Formula injection blocked
    $this->actingAs($hr)->postJson('/admin/users/leave-balances/import', [
        'year' => 2026,
        'rows' => [['nik' => '=CMD()', 'adjustment_days' => 2]],
    ])->assertUnprocessable();

    $this->actingAs($hr)->postJson('/admin/users/leave-balances/import', [
        'year' => 2026,
        'rows' => [
            ['nik' => 'EMP777', 'adjustment_days' => 2.5],
            ['nik' => $hr->nik, 'adjustment_days' => 5], // self skipped
        ],
    ])->assertOk()->assertJsonPath('updated_count', 1);

    // NOO rejection requires reject_reason
    $noo = Location::factory()->create(['type' => LocationType::OUTLET, 'status' => LocationStatus::PENDING_VERIFICATION, 'code' => null]);
    $this->actingAs($hr)->postJson("/admin/locations/{$noo->id}/verify-noo", [
        'status' => LocationStatus::INACTIVE->value,
    ])->assertUnprocessable();

    $this->actingAs($hr)->postJson("/admin/locations/{$noo->id}/verify-noo", [
        'status' => LocationStatus::ACTIVE->value,
        'code' => 'OUT-001',
        'radius_m' => 120,
    ])->assertOk()->assertJsonPath('location.status', LocationStatus::ACTIVE->value);

    // Collective leave updates employee >= 1 year balance
    $this->actingAs($hr)->postJson('/admin/holidays', [
        'holiday_date' => '2026-03-20',
        'description' => 'Cuti Bersama Idul Fitri',
        'holiday_type' => HolidayType::COLLECTIVE_LEAVE->value,
    ])->assertCreated();

    expect((float) $emp->leaveBalances()->where('year', 2026)->value('collective_leave_deduction'))->toBe(1.0);
});

test('HR can CRUD shifts, shift patterns with 90-day generation, offices, outlets CSV, and activity categories', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'code' => 'JKT']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $staff = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);

    // Shift CRUD
    $shiftRes = $this->actingAs($hr)->postJson('/admin/shifts', [
        'code' => 'PGT',
        'name' => 'Pagi Tetap',
        'start_time' => '08:00',
        'end_time' => '16:00',
        'grace_period_minutes' => 10,
        'auto_close_hours' => 5,
    ])->assertCreated();
    $shiftId = $shiftRes->json('shift.id');

    $this->actingAs($hr)->patchJson("/admin/shifts/{$shiftId}", [
        'name' => 'Pagi Kantor',
        'grace_period_minutes' => 15,
    ])->assertOk()->assertJsonPath('shift.grace_period_minutes', 15);

    // Shift Pattern CRUD + 90-day auto-generate preserving MANUAL_OVERRIDE
    $patternRes = $this->actingAs($hr)->postJson('/admin/shift-patterns', [
        'name' => 'Pola 5 Hari',
        'mon_shift_id' => $shiftId,
        'tue_shift_id' => $shiftId,
        'wed_shift_id' => $shiftId,
        'thu_shift_id' => $shiftId,
        'fri_shift_id' => $shiftId,
        'sat_shift_id' => null,
        'sun_shift_id' => null,
    ])->assertCreated();
    $patternId = $patternRes->json('pattern.id');

    // Shift cannot be deactivated while used by active pattern
    $this->actingAs($hr)->postJson("/admin/shifts/{$shiftId}/deactivate")->assertUnprocessable();

    // Assign pattern to staff -> auto-generates 90-day schedules
    $this->actingAs($hr)->patchJson("/admin/users/{$staff->id}", [
        'default_shift_pattern_id' => $patternId,
    ])->assertOk();

    expect(UserShiftSchedule::query()->where('user_id', $staff->id)->count())->toBe(91);

    // Manual override tomorrow must survive pattern regeneration
    $tomorrow = now('Asia/Jakarta')->addDay()->toDateString();
    $this->actingAs($hr)->postJson("/admin/users/{$staff->id}/schedule-override", [
        'work_date' => $tomorrow,
        'shift_id' => null,
        'is_day_off' => true,
    ])->assertOk();

    $this->actingAs($hr)->patchJson("/admin/shift-patterns/{$patternId}", [
        'name' => 'Pola 5 Hari Updated',
    ])->assertOk();

    $overrideRow = UserShiftSchedule::query()->where('user_id', $staff->id)->whereDate('work_date', $tomorrow)->first();
    expect($overrideRow?->source)->toBe(ScheduleSource::MANUAL_OVERRIDE);
    expect($overrideRow?->is_day_off)->toBeTrue();

    // Pattern deactivation blocked while active employee uses it
    $this->actingAs($hr)->postJson("/admin/shift-patterns/{$patternId}/deactivate")->assertUnprocessable();

    $this->actingAs($hr)->patchJson("/admin/users/{$staff->id}", [
        'role' => UserRole::EMPLOYEE->value,
    ])->assertOk();

    // Office CRUD + deactivate blocked when active users exist
    $officeRes = $this->actingAs($hr)->postJson('/admin/locations', [
        'type' => LocationType::OFFICE->value,
        'code' => 'MLG',
        'name' => 'Kantor Malang',
        'address' => 'Jl. Ijen 1',
        'latitude' => -7.9666,
        'longitude' => 112.6326,
        'radius_m' => 100,
        'timezone' => 'Asia/Jakarta',
        'work_days' => [1, 2, 3, 4, 5],
    ])->assertCreated();
    $malangId = $officeRes->json('location.id');

    $this->actingAs($hr)->patchJson("/admin/locations/{$malangId}", [
        'radius_m' => 150,
    ])->assertOk()->assertJsonPath('location.radius_m', 150);

    $this->actingAs($hr)->postJson("/admin/locations/{$office->id}/deactivate")->assertUnprocessable();

    // Outlet CSV import blocks formula injection & commits atomically
    $this->actingAs($hr)->postJson('/admin/locations/outlets/import', [
        'rows' => [[
            'code' => '=HYPERLINK()',
            'name' => 'Toko A',
            'address' => 'Jl A',
            'latitude' => -7.25,
            'longitude' => 112.75,
        ]],
    ])->assertUnprocessable();

    $this->actingAs($hr)->postJson('/admin/locations/outlets/import', [
        'rows' => [[
            'code' => 'OUT-900',
            'name' => 'Toko Berkah',
            'address' => 'Jl Darmo 9',
            'latitude' => -7.28,
            'longitude' => 112.74,
            'radius_m' => 100,
            'timezone' => 'Asia/Jakarta',
        ]],
    ])->assertOk()->assertJsonPath('imported_count', 1);

    // Activity Category CRUD
    $catRes = $this->actingAs($hr)->postJson('/admin/activity-categories', [
        'name' => 'Display Produk',
        'exempt_short_duration' => false,
    ])->assertCreated();
    $catId = $catRes->json('category.id');

    $this->actingAs($hr)->patchJson("/admin/activity-categories/{$catId}", [
        'exempt_short_duration' => true,
    ])->assertOk()->assertJsonPath('category.exempt_short_duration', true);

    $this->actingAs($hr)->postJson("/admin/activity-categories/{$catId}/deactivate")
        ->assertOk()
        ->assertJsonPath('category.is_active', false);

    expect(ActivityCategory::query()->find($catId)?->is_active)->toBeFalse();
    expect(AuditLog::query()->where('entity', 'activity_categories')->where('record_id', $catId)->count())->toBe(3);
});

test('holiday create update and delete trigger recalculateLeaveRequestDays and tenure-based collective leave deduction', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-03-01 09:00:00', 'Asia/Jakarta'));

    $jkt = Location::factory()->create(['type' => LocationType::OFFICE, 'code' => 'JKT', 'work_days' => [1, 2, 3, 4, 5]]);
    $bali = Location::factory()->create(['type' => LocationType::OFFICE, 'code' => 'BLI', 'timezone' => 'Asia/Makassar', 'work_days' => [1, 2, 3, 4, 5]]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $jkt->id, 'join_date' => '2023-01-01']);

    $senior = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $jkt->id, 'join_date' => '2024-01-01']);
    $junior = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $jkt->id, 'join_date' => '2025-06-01']);
    $baliEmp = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $bali->id, 'join_date' => '2024-01-01']);

    // Senior has PENDING CUTI covering 2026-03-23..2026-03-25 (Mon-Wed = 3 workdays)
    LeaveBalance::query()->create([
        'user_id' => $senior->id,
        'year' => 2026,
        'base_quota' => 12,
        'prorated_deduction' => 0,
        'collective_leave_deduction' => 0,
        'used_days' => 0,
        'pending_days' => 3,
        'adjustment_days' => 0,
    ]);
    $leave = LeaveRequest::query()->create([
        'user_id' => $senior->id,
        'type' => LeaveType::CUTI,
        'start_date' => '2026-03-23',
        'end_date' => '2026-03-25',
        'total_days' => 3,
        'reason' => 'Cuti Maret',
        'status' => LeaveStatus::PENDING,
    ]);
    foreach (['2026-03-23', '2026-03-24', '2026-03-25'] as $d) {
        LeaveRequestDay::query()->create([
            'leave_request_id' => $leave->id,
            'user_id' => $senior->id,
            'leave_date' => $d,
            'day_value' => 1.0,
            'status' => LeaveDayStatus::PENDING,
        ]);
    }

    // Add COLLECTIVE_LEAVE on 2026-03-24:
    // - senior (>= 1 yr) gets collective_leave_deduction = 1, pending_days 3 -> 2, leave total_days 3 -> 2
    // - junior (< 1 yr on 2026-03-24) gets base_quota = 0 and collective_leave_deduction = 0
    $res = $this->actingAs($hr)->postJson('/admin/holidays', [
        'holiday_date' => '2026-03-24',
        'description' => 'Cuti Bersama Idul Fitri',
        'holiday_type' => HolidayType::COLLECTIVE_LEAVE->value,
    ])->assertCreated();
    $holidayId = $res->json('holiday.id');

    expect((float) $leave->fresh()->total_days)->toBe(2.0);
    expect((float) $senior->leaveBalances()->where('year', 2026)->value('pending_days'))->toBe(2.0);
    expect((float) $senior->leaveBalances()->where('year', 2026)->value('collective_leave_deduction'))->toBe(1.0);
    expect((float) $junior->leaveBalances()->where('year', 2026)->value('collective_leave_deduction'))->toBe(0.0);
    expect((float) $junior->leaveBalances()->where('year', 2026)->value('base_quota'))->toBe(0.0);
    expect(AuditLog::query()->where('entity', 'leave_balances')->where('action', AuditAction::UPDATE)->exists())->toBeTrue();
    expect(AuditLog::query()->where('entity', 'leave_requests')->where('action', AuditAction::UPDATE)->exists())->toBeTrue();

    // Move holiday from 2026-03-24 to 2026-03-25 and switch type to LOCAL (Bali only)
    // Senior (Jakarta) gets 2026-03-24 restored -> total_days 3, pending_days 3, collective_leave_deduction 0
    $this->actingAs($hr)->patchJson("/admin/holidays/{$holidayId}", [
        'holiday_date' => '2026-03-25',
        'location_id' => $bali->id,
        'description' => 'Nyepi Lokal Bali',
        'holiday_type' => HolidayType::LOCAL->value,
    ])->assertOk();

    expect((float) $leave->fresh()->total_days)->toBe(3.0);
    expect((float) $senior->leaveBalances()->where('year', 2026)->value('pending_days'))->toBe(3.0);
    expect((float) $senior->leaveBalances()->where('year', 2026)->value('collective_leave_deduction'))->toBe(0.0);
    expect((float) $baliEmp->leaveBalances()->where('year', 2026)->value('collective_leave_deduction'))->toBe(0.0);

    // Add NATIONAL holiday on 2026-03-23 then delete it -> restores leave back to 3.0
    $natRes = $this->actingAs($hr)->postJson('/admin/holidays', [
        'holiday_date' => '2026-03-23',
        'description' => 'Libur Nasional',
        'holiday_type' => HolidayType::NATIONAL->value,
    ])->assertCreated();
    expect((float) $leave->fresh()->total_days)->toBe(2.0);

    $this->actingAs($hr)->deleteJson('/admin/holidays/'.$natRes->json('holiday.id'))->assertOk();
    expect((float) $leave->fresh()->total_days)->toBe(3.0);
    expect((float) $senior->leaveBalances()->where('year', 2026)->value('pending_days'))->toBe(3.0);

    CarbonImmutable::setTestNow();
});

test('manual balance adjustment and atomic CSV import preserve used/pending days and block invalid rows', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-03-01 09:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id, 'join_date' => '2024-01-01']);
    $emp = User::factory()->create(['nik' => 'EMP888', 'role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id, 'join_date' => '2024-01-01']);
    $newHire = User::factory()->create(['nik' => 'EMP889', 'role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id, 'join_date' => '2025-07-10']);

    LeaveBalance::query()->create([
        'user_id' => $emp->id,
        'year' => 2026,
        'base_quota' => 12,
        'prorated_deduction' => 0,
        'collective_leave_deduction' => 0,
        'used_days' => 2,
        'pending_days' => 1,
        'adjustment_days' => 0,
    ]);

    // Self-adjustment forbidden
    $this->actingAs($hr)->postJson("/admin/users/{$hr->id}/leave-balance", [
        'year' => 2026,
        'adjustment_days' => 5,
        'reason' => 'Self test',
    ])->assertForbidden();

    // Manual adjustment updates only adjustment_days and logs audit
    $this->actingAs($hr)->postJson("/admin/users/{$emp->id}/leave-balance", [
        'year' => 2026,
        'adjustment_days' => 3.5,
        'reason' => 'Tambahan cuti penghargaan',
    ])->assertOk()->assertJsonPath('leave_balance.adjustment_days', '3.5');

    $empBal = $emp->leaveBalances()->where('year', 2026)->firstOrFail();
    expect((float) $empBal->used_days)->toBe(2.0)->and((float) $empBal->pending_days)->toBe(1.0);

    // Non-half-day adjustment rejected on both endpoints
    $this->actingAs($hr)->postJson("/admin/users/{$emp->id}/leave-balance", [
        'year' => 2026,
        'adjustment_days' => 1.2,
        'reason' => 'Bukan kelipatan setengah hari',
    ])->assertUnprocessable();

    $this->actingAs($hr)->postJson('/admin/users/leave-balances/import', [
        'year' => 2026,
        'rows' => [['nik' => 'EMP888', 'adjustment_days' => 0.25]],
    ])->assertUnprocessable();

    // Tab-prefixed formula in NIK rejected
    $this->actingAs($hr)->postJson('/admin/users/leave-balances/import', [
        'year' => 2026,
        'rows' => [['nik' => "\t=CMD()", 'adjustment_days' => 1.0]],
    ])->assertUnprocessable();

    // Duplicate NIK rejected atomically
    $this->actingAs($hr)->postJson('/admin/users/leave-balances/import', [
        'year' => 2026,
        'rows' => [
            ['nik' => 'EMP888', 'adjustment_days' => 0.5],
            ['nik' => 'emp888', 'adjustment_days' => 1.0],
        ],
    ])->assertUnprocessable();

    expect((float) $empBal->fresh()->adjustment_days)->toBe(3.5);

    // Atomic all-or-nothing: second row unknown NIK rolls back EMP888 change
    $this->actingAs($hr)->postJson('/admin/users/leave-balances/import', [
        'year' => 2026,
        'rows' => [
            ['nik' => 'EMP888', 'adjustment_days' => 1.0],
            ['nik' => 'NO_SUCH_NIK', 'adjustment_days' => 2.0],
        ],
    ])->assertUnprocessable();

    expect((float) $empBal->fresh()->adjustment_days)->toBe(3.5);

    // Atomic block: employee < 1 year cannot receive positive adjustment_days (rolls back entire batch)
    $this->actingAs($hr)->postJson('/admin/users/leave-balances/import', [
        'year' => 2026,
        'rows' => [
            ['nik' => 'EMP888', 'adjustment_days' => -1.5, 'notes' => 'Seharusnya rollback'],
            ['nik' => 'EMP889', 'adjustment_days' => 1.0, 'notes' => 'Saldo positif ilegal'],
        ],
    ])->assertUnprocessable();

    expect((float) $empBal->fresh()->adjustment_days)->toBe(3.5)
        ->and($newHire->leaveBalances()->where('year', 2026)->exists())->toBeFalse();

    // Formula injection in notes rejected atomically
    $this->actingAs($hr)->postJson('/admin/users/leave-balances/import', [
        'rows' => [
            ['nik' => 'EMP888', 'year' => 2026, 'adjustment_days' => -1.0, 'notes' => '=HYPERLINK("http://evil")'],
        ],
    ])->assertUnprocessable();

    // Official header format (nik,year,adjustment_days,notes) preserves used/pending, allows <= 0 for < 1 yr, logs notes to audit reason
    $this->actingAs($hr)->postJson('/admin/users/leave-balances/import', [
        'rows' => [
            ['nik' => 'EMP888', 'year' => 2026, 'adjustment_days' => -1.5, 'notes' => 'Migrasi saldo Q1'],
            ['nik' => 'EMP889', 'year' => 2026, 'adjustment_days' => 0.0, 'notes' => 'Inisialisasi karyawan baru'],
        ],
    ])->assertOk()->assertJsonPath('updated_count', 2);

    $empBal->refresh();
    $newBal = $newHire->leaveBalances()->where('year', 2026)->firstOrFail();
    expect((float) $empBal->adjustment_days)->toBe(-1.5)
        ->and((float) $empBal->used_days)->toBe(2.0)
        ->and((float) $empBal->pending_days)->toBe(1.0)
        ->and((float) $newBal->base_quota)->toBe(0.0)
        ->and((float) $newBal->adjustment_days)->toBe(0.0);

    expect(AuditLog::query()
        ->where('entity', 'leave_balances')
        ->where('record_id', $empBal->id)
        ->where('action', AuditAction::BULK_IMPORT)
        ->where('reason', 'Migrasi saldo Q1')
        ->exists())->toBeTrue();

    // Scheduler owns base_quota/prorated_deduction: CSV values are ignored, adjustment_days remains the only lever
    $this->actingAs($hr)->postJson('/admin/users/leave-balances/import', [
        'rows' => [['nik' => 'EMP889', 'year' => 2026, 'adjustment_days' => -0.5, 'base_quota' => 12, 'prorated_deduction' => 6]],
    ])->assertOk();

    $newBal->refresh();
    expect((float) $newBal->base_quota)->toBe(0.0)
        ->and((float) $newBal->prorated_deduction)->toBe(0.0)
        ->and((float) $newBal->adjustment_days)->toBe(-0.5);
    CarbonImmutable::setTestNow();
});

test('HR can view all 8 export mappings, update code and boolean options with validation and audit logging', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    // Visiting /admin/export-mapping auto-seeds all 8 canonical PRD keys
    $this->actingAs($hr)->get('/admin/export-mapping')->assertOk();
    expect(ExportMapping::query()->count())->toBe(8);

    $present = ExportMapping::query()->where('mapping_key', 'attendance_present')->firstOrFail();
    $overtimeOpt = ExportMapping::query()->where('mapping_key', 'export_offday_overtime_to_export')->firstOrFail();

    // Formula prefix blocked on text mapping
    $this->actingAs($hr)->patchJson("/admin/export-mapping/{$present->id}", [
        'mapping_value' => '=CMD()',
    ])->assertUnprocessable();

    // Invalid boolean value blocked on option key
    $this->actingAs($hr)->patchJson("/admin/export-mapping/{$overtimeOpt->id}", [
        'mapping_value' => 'yes',
    ])->assertUnprocessable();

    $this->actingAs($hr)->patchJson("/admin/export-mapping/{$present->id}", [
        'mapping_value' => 'PRS',
        'description' => 'Hadir Kantor',
    ])->assertOk()->assertJsonPath('mapping.mapping_value', 'PRS');

    $this->actingAs($hr)->patchJson("/admin/export-mapping/{$overtimeOpt->id}", [
        'mapping_value' => 'true',
    ])->assertOk()->assertJsonPath('mapping.mapping_value', 'true');

    expect(AuditLog::query()->where('entity', 'export_mappings')->where('record_id', $present->id)->exists())->toBeTrue();
    expect(AuditLog::query()->where('entity', 'export_mappings')->where('record_id', $overtimeOpt->id)->exists())->toBeTrue();
});

test('HR-created user has non-null email_verified_at, can access security settings, and password reset revokes active session', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'status' => LocationStatus::ACTIVE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    $shift = Shift::query()->create([
        'code' => 'NEWVS',
        'name' => 'Verified Shift',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
    ]);
    $pattern = ShiftPattern::query()->create([
        'name' => 'Verified Pattern',
        'mon_shift_id' => $shift->id,
        'tue_shift_id' => $shift->id,
        'wed_shift_id' => $shift->id,
        'thu_shift_id' => $shift->id,
        'fri_shift_id' => $shift->id,
    ]);

    $createRes = $this->actingAs($hr)->postJson('/admin/users', [
        'nik' => 'NEWVER01',
        'name' => 'Verified Employee',
        'email' => 'verified.emp@lsi.co.id',
        'password' => 'TempPass123!',
        'password_confirmation' => 'TempPass123!',
        'role' => UserRole::EMPLOYEE->value,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => $pattern->id,
        'join_date' => '2026-01-10',
        'phone' => '081234567890',
        'nik_ktp' => '1234567890123456',
        'birth_date' => '2000-01-01',
        'marital_status' => 'BELUM_MENIKAH',
        'religion' => 'ISLAM',
        'ktp_address' => 'Jl. KTP No. 1',
        'current_address' => 'Jl. Domisili No. 2',
        'employment_status' => 'TETAP',
        'bank_account_number' => '1234567890',
        'bank_name' => 'BCA',
    ])->assertCreated();

    $createdUser = User::query()->findOrFail($createRes->json('user.id'));
    expect($createdUser->email_verified_at)->not->toBeNull();

    $this->actingAs($createdUser)
        ->get('/settings/security')
        ->assertOk();

    $oldRememberToken = $createdUser->remember_token;
    Cache::put(EnsureSingleSession::key($createdUser->id), 'active-sess-123', now()->addMinutes(30));

    $this->actingAs($hr)->postJson("/admin/users/{$createdUser->id}/reset-password", [
        'new_password' => 'ResetPass456!',
    ])->assertOk();

    $createdUser->refresh();
    expect($createdUser->must_change_password)->toBeTrue()
        ->and($createdUser->remember_token)->not->toBe($oldRememberToken)
        ->and((string) Cache::get(EnsureSingleSession::key($createdUser->id)))->toStartWith('revoked:');
});

test('two LOCAL holidays on the same date for different offices succeed with location_scope_id populated', function () {
    $officeA = Location::factory()->create(['type' => LocationType::OFFICE, 'status' => LocationStatus::ACTIVE]);
    $officeB = Location::factory()->create(['type' => LocationType::OFFICE, 'status' => LocationStatus::ACTIVE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $officeA->id]);

    $this->actingAs($hr)->postJson('/admin/holidays', [
        'holiday_date' => '2026-12-10',
        'holiday_type' => HolidayType::LOCAL->value,
        'location_id' => $officeA->id,
        'description' => 'Libur Cabang A',
    ])->assertCreated();

    $this->actingAs($hr)->postJson('/admin/holidays', [
        'holiday_date' => '2026-12-10',
        'holiday_type' => HolidayType::LOCAL->value,
        'location_id' => $officeB->id,
        'description' => 'Libur Cabang B',
    ])->assertCreated();

    $this->actingAs($hr)->postJson('/admin/holidays', [
        'holiday_date' => '2026-12-11',
        'holiday_type' => HolidayType::NATIONAL->value,
        'description' => 'Libur Nasional',
    ])->assertCreated();

    $holidays = Holiday::query()->orderBy('holiday_date')->orderBy('location_scope_id')->get();
    expect($holidays)->toHaveCount(3)
        ->and($holidays[0]->location_scope_id)->toBe($officeA->id)
        ->and($holidays[1]->location_scope_id)->toBe($officeB->id)
        ->and($holidays[2]->location_scope_id)->toBe(0);
});

test('shift creation rejects invalid clock times and NOO verification enforces PENDING_VERIFICATION state', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'status' => LocationStatus::ACTIVE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    $this->actingAs($hr)->postJson('/admin/shifts', [
        'code' => 'BADTIME',
        'name' => 'Bad Shift',
        'start_time' => '25:70',
        'end_time' => '26:99',
        'grace_period_minutes' => 10,
        'auto_close_hours' => 5,
    ])->assertUnprocessable()->assertJsonValidationErrors(['start_time', 'end_time']);

    $noo = Location::factory()->create([
        'code' => null,
        'type' => LocationType::OUTLET,
        'status' => LocationStatus::PENDING_VERIFICATION,
    ]);

    // Rejecting NOO keeps code null and sets INACTIVE
    $this->actingAs($hr)->postJson("/admin/locations/{$noo->id}/verify-noo", [
        'status' => LocationStatus::INACTIVE->value,
        'reject_reason' => 'Lokasi duplikat',
    ])->assertOk()->assertJsonPath('location.code', null);

    // Re-verifying an already verified/rejected outlet fails with 422
    $this->actingAs($hr)->postJson("/admin/locations/{$noo->id}/verify-noo", [
        'status' => LocationStatus::ACTIVE->value,
    ])->assertUnprocessable();
});

test('active outlet created without code gets generated OUT code and NOO verification reuses it', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    $response = $this->actingAs($hr)->postJson('/admin/locations', [
        'type' => LocationType::OUTLET->value,
        'name' => 'Toko Tanpa Kode',
        'address' => 'Jl. Merdeka 10',
        'latitude' => -7.2500,
        'longitude' => 112.7500,
        'radius_m' => 100,
        'timezone' => 'Asia/Jakarta',
        'work_days' => [1, 2, 3, 4, 5, 6],
    ])->assertCreated();

    $code = (string) $response->json('location.code');
    expect($code)->toMatch('/^OUT-[A-Z0-9]{5}$/')
        ->and(Location::query()
            ->where('code', $code)
            ->where('status', LocationStatus::ACTIVE->value)
            ->exists())->toBeTrue();

    $noo = Location::factory()->create([
        'type' => LocationType::OUTLET,
        'status' => LocationStatus::PENDING_VERIFICATION,
        'code' => null,
    ]);

    $verified = $this->actingAs($hr)->postJson("/admin/locations/{$noo->id}/verify-noo", [
        'status' => LocationStatus::ACTIVE->value,
    ])->assertOk();

    expect((string) $verified->json('location.code'))->toMatch('/^OUT-[A-Z0-9]{5}$/');
});

test('outlet code backfill migration fills active outlets without code only', function () {
    $activeOutlet = Location::factory()->create([
        'type' => LocationType::OUTLET,
        'status' => LocationStatus::ACTIVE,
        'code' => null,
    ]);
    $inactiveOutlet = Location::factory()->create([
        'type' => LocationType::OUTLET,
        'status' => LocationStatus::INACTIVE,
        'code' => null,
    ]);
    $pendingOutlet = Location::factory()->create([
        'type' => LocationType::OUTLET,
        'status' => LocationStatus::PENDING_VERIFICATION,
        'code' => null,
    ]);
    $office = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'status' => LocationStatus::ACTIVE,
        'code' => null,
    ]);

    $migration = require database_path('migrations/2026_12_14_000002_backfill_outlet_location_codes.php');
    $migration->up();

    expect($activeOutlet->fresh()->code)->toMatch('/^OUT-[A-Z0-9]{5}$/')
        ->and($inactiveOutlet->fresh()->code)->toBeNull()
        ->and($pendingOutlet->fresh()->code)->toBeNull()
        ->and($office->fresh()->code)->toBeNull();
});

test('DatabaseSeeder sets email_verified_at on seeded accounts', function () {
    $this->seed(DatabaseSeeder::class);

    $seededEmails = ['hr1@lsi.co.id', 'hr2@lsi.co.id', 'office@lsi.co.id', 'sales@lsi.co.id'];
    foreach ($seededEmails as $email) {
        $user = User::query()->where('email', $email)->first();
        expect($user)->not->toBeNull()
            ->and($user?->email_verified_at)->not->toBeNull();
    }
});

test('schedule override and historical balance import enforce PRD v10 guards', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $officeEmployee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);
    $sales = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);
    $shift = Shift::query()->create([
        'code' => 'OVR',
        'name' => 'Override Shift',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
        'grace_period_minutes' => 10,
        'auto_close_hours' => 5,
        'is_active' => true,
    ]);

    $this->actingAs($hr)
        ->postJson("/admin/users/{$officeEmployee->id}/schedule-override", [
            'work_date' => '2026-11-24',
            'is_day_off' => false,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('shift_id');

    $this->actingAs($hr)
        ->postJson("/admin/users/{$officeEmployee->id}/schedule-override", [
            'work_date' => '2026-11-24',
            'is_day_off' => false,
            'shift_id' => $shift->id,
        ])
        ->assertOk();

    $this->actingAs($hr)
        ->postJson("/admin/users/{$sales->id}/schedule-override", [
            'work_date' => '2026-11-24',
            'is_day_off' => false,
            'shift_id' => $shift->id,
        ])
        ->assertOk();

    $historical = User::factory()->create([
        'nik' => 'HIST01',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'join_date' => '2024-06-01',
    ]);

    $this->actingAs($hr)
        ->postJson('/admin/users/leave-balances/import', [
            'rows' => [[
                'nik' => $historical->nik,
                'year' => 2024,
                'adjustment_days' => 1.0,
            ]],
        ])
        ->assertUnprocessable();

    CarbonImmutable::setTestNow();
});

test('changing office location recalculates affected leave request days', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $oldOffice = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'timezone' => 'Asia/Jakarta',
        'work_days' => [1, 2, 3, 4, 5],
    ]);
    $newOffice = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'timezone' => 'Asia/Jakarta',
        'work_days' => [2, 3, 4, 5, 6],
    ]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $oldOffice->id]);
    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $oldOffice->id,
        'default_shift_pattern_id' => null,
        'join_date' => '2024-01-01',
    ]);

    $leave = LeaveRequest::query()->create([
        'user_id' => $employee->id,
        'type' => LeaveType::IZIN,
        'start_date' => '2026-11-23',
        'end_date' => '2026-11-23',
        'total_days' => 1.0,
        'reason' => 'Izin hari Senin',
        'status' => LeaveStatus::PENDING,
    ]);
    $day = LeaveRequestDay::query()->create([
        'leave_request_id' => $leave->id,
        'user_id' => $employee->id,
        'leave_date' => '2026-11-23',
        'day_value' => 1.0,
        'status' => LeaveDayStatus::PENDING,
    ]);

    $this->actingAs($hr)
        ->patchJson("/admin/users/{$employee->id}", ['office_location_id' => $newOffice->id])
        ->assertOk();

    expect((float) $day->fresh()->day_value)->toBe(0.0)
        ->and($day->fresh()->status)->toBe(LeaveDayStatus::CANCELLED)
        ->and((float) $leave->fresh()->total_days)->toBe(0.0)
        ->and($leave->fresh()->status)->toBe(LeaveStatus::CANCELLED);

    CarbonImmutable::setTestNow();
});

test('historical leave balance import uses the historical-year quota reference', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create([
        'nik' => 'HIST02',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'join_date' => '2024-06-01',
    ]);

    $this->actingAs($hr)
        ->postJson('/admin/users/leave-balances/import', [
            'rows' => [[
                'nik' => $employee->nik,
                'year' => 2024,
                'adjustment_days' => 0,
            ]],
        ])
        ->assertOk();

    $balance = LeaveBalance::query()
        ->where('user_id', $employee->id)
        ->where('year', 2024)
        ->firstOrFail();

    expect((float) $balance->base_quota)->toBe(0.0)
        ->and((float) $balance->prorated_deduction)->toBe(0.0);
});

test('updateUser recalculates leave days only when role, pattern, or office changes', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $oldOffice = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $newOffice = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $oldOffice->id]);
    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $oldOffice->id,
        'default_shift_pattern_id' => null,
        'join_date' => '2024-01-01',
    ]);

    $spy = Mockery::mock(LeaveBalanceService::class)->makePartial();
    $spy->shouldReceive('recalculateLeaveRequestDays')
        ->once()
        ->withArgs(fn (string $date, ?int $userId): bool => $date === '2026-11-23' && $userId === $employee->id)
        ->andReturn([]);
    $this->app->instance(LeaveBalanceService::class, $spy);

    $this->actingAs($hr)
        ->patchJson("/admin/users/{$employee->id}", ['name' => 'Nama Tetap Sama'])
        ->assertOk();

    $this->actingAs($hr)
        ->patchJson("/admin/users/{$employee->id}", ['office_location_id' => $newOffice->id])
        ->assertOk();

    CarbonImmutable::setTestNow();
});

test('updateShiftPattern recalculates only active users on that pattern', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $pattern = ShiftPattern::query()->create(['name' => 'Pola Terdampak', 'is_active' => true]);
    $otherPattern = ShiftPattern::query()->create(['name' => 'Pola Lain', 'is_active' => true]);

    $affected = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => $pattern->id,
    ]);
    $unaffected = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => $otherPattern->id,
    ]);
    $inactive = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => $pattern->id,
        'is_active' => false,
    ]);

    $spy = Mockery::mock(LeaveBalanceService::class)->makePartial();
    $spy->shouldReceive('recalculateLeaveRequestDays')
        ->once()
        ->withArgs(fn (string $date, ?int $userId): bool => $date === '2026-11-23' && $userId === $affected->id)
        ->andReturn([]);
    $spy->shouldReceive('recalculateLeaveRequestDays')
        ->never()
        ->withArgs(fn (string $date, ?int $userId): bool => in_array($userId, [$unaffected->id, $inactive->id], true));
    $this->app->instance(LeaveBalanceService::class, $spy);

    $this->actingAs($hr)
        ->patchJson("/admin/shift-patterns/{$pattern->id}", ['name' => 'Pola Terdampak Baru'])
        ->assertOk();

    CarbonImmutable::setTestNow();
});

test('HR can delete a user without history and is blocked for self or users with history', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    $clean = User::factory()->create(['office_location_id' => $office->id]);
    DB::table('sessions')->insert([
        'id' => 'session-'.$clean->id,
        'user_id' => $clean->id,
        'payload' => 'test',
        'last_activity' => now('UTC')->timestamp,
    ]);
    DB::table('password_reset_tokens')->insert([
        'email' => $clean->email,
        'token' => 'test-token',
        'created_at' => now('UTC'),
    ]);

    $this->actingAs($hr)
        ->deleteJson("/admin/users/{$clean->id}")
        ->assertOk()
        ->assertJsonPath('message', 'Akun karyawan berhasil dihapus.');

    expect(User::query()->whereKey($clean->id)->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('user_id', $clean->id)->exists())->toBeFalse()
        ->and(DB::table('password_reset_tokens')->where('email', $clean->email)->exists())->toBeFalse()
        ->and(AuditLog::query()
            ->where('entity', 'users')
            ->where('record_id', $clean->id)
            ->where('action', AuditAction::DELETE)
            ->exists())->toBeTrue();

    $this->actingAs($hr)
        ->deleteJson("/admin/users/{$hr->id}")
        ->assertForbidden();

    $withHistory = User::factory()->create(['office_location_id' => $office->id]);
    DB::table('attendance_logs')->insert([
        'user_id' => $withHistory->id,
        'location_id' => $office->id,
        'work_date' => '2026-01-02',
        'clock_in_status' => 'ON_TIME',
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);

    $this->actingAs($hr)
        ->deleteJson("/admin/users/{$withHistory->id}")
        ->assertUnprocessable()
        ->assertJsonPath(
            'errors.user.0',
            'Karyawan sudah memiliki riwayat absensi, cuti, atau kunjungan. Gunakan Nonaktifkan (Resign) agar data historis tetap terjaga.',
        );

    expect(User::query()->whereKey($withHistory->id)->exists())->toBeTrue();
});

test('HR can delete a location without relations and is blocked when visits exist', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    $clean = Location::factory()->create(['type' => LocationType::OUTLET, 'status' => LocationStatus::INACTIVE]);
    $this->actingAs($hr)
        ->deleteJson("/admin/locations/{$clean->id}")
        ->assertOk()
        ->assertJsonPath('message', 'Lokasi berhasil dihapus.');

    expect(Location::query()->whereKey($clean->id)->exists())->toBeFalse()
        ->and(AuditLog::query()
            ->where('entity', 'locations')
            ->where('record_id', $clean->id)
            ->where('action', AuditAction::DELETE)
            ->exists())->toBeTrue();

    $used = Location::factory()->create(['type' => LocationType::OUTLET, 'status' => LocationStatus::INACTIVE]);
    DB::table('sales_visits')->insert([
        'user_id' => $hr->id,
        'outlet_location_id' => $used->id,
        'visit_date' => '2026-01-02',
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);

    $this->actingAs($hr)
        ->deleteJson("/admin/locations/{$used->id}")
        ->assertUnprocessable()
        ->assertJsonPath(
            'errors.location.0',
            'Lokasi/toko sudah memiliki data kunjungan atau relasi terkait. Gunakan Nonaktifkan agar riwayat tetap terjaga.',
        );

    expect(Location::query()->whereKey($used->id)->exists())->toBeTrue();
});

test('destroyLocation blocks a location used as clock-out location', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE]);
    $outlet = Location::factory()->create(['type' => LocationType::OUTLET, 'status' => LocationStatus::INACTIVE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create(['office_location_id' => $office->id]);

    DB::table('attendance_logs')->insert([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'clock_out_location_id' => $outlet->id,
        'work_date' => '2026-03-02',
        'clock_in_status' => 'APPROVED',
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);

    $this->actingAs($hr)
        ->deleteJson("/admin/locations/{$outlet->id}")
        ->assertUnprocessable()
        ->assertJsonPath(
            'errors.location.0',
            'Lokasi/toko sudah memiliki data kunjungan atau relasi terkait. Gunakan Nonaktifkan agar riwayat tetap terjaga.',
        );

    expect(Location::query()->whereKey($outlet->id)->exists())->toBeTrue();
});

test('destroyUser blocks users referenced by restrict-on-delete foreign keys', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $other = User::factory()->create(['office_location_id' => $office->id]);
    $outlet = Location::factory()->create(['type' => LocationType::OUTLET]);

    $references = [
        'audit_logs.actor_id' => function (User $target): void {
            DB::table('audit_logs')->insert([
                'actor_id' => $target->id,
                'entity' => 'users',
                'record_id' => $target->id,
                'action' => 'CREATE',
                'created_at' => now('UTC'),
            ]);
        },
        'user_shift_schedules.created_by' => function (User $target) use ($other): void {
            DB::table('user_shift_schedules')->insert([
                'user_id' => $other->id,
                'work_date' => '2026-02-02',
                'is_day_off' => true,
                'source' => 'PATTERN',
                'created_by' => $target->id,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
        },
        'leave_requests.reviewed_by' => function (User $target) use ($other): void {
            DB::table('leave_requests')->insert([
                'user_id' => $other->id,
                'type' => 'ANNUAL',
                'start_date' => '2026-02-02',
                'end_date' => '2026-02-02',
                'total_days' => 1,
                'reason' => 'Regression',
                'status' => 'APPROVED',
                'reviewed_by' => $target->id,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
        },
        'leave_request_days.cancelled_by' => function (User $target) use ($other): void {
            $leaveRequestId = DB::table('leave_requests')->insertGetId([
                'user_id' => $other->id,
                'type' => 'ANNUAL',
                'start_date' => '2026-02-03',
                'end_date' => '2026-02-03',
                'total_days' => 1,
                'reason' => 'Regression',
                'status' => 'CANCELLED',
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);

            DB::table('leave_request_days')->insert([
                'leave_request_id' => $leaveRequestId,
                'user_id' => $other->id,
                'leave_date' => '2026-02-03',
                'day_value' => 1,
                'status' => 'CANCELLED',
                'cancelled_by' => $target->id,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
        },
        'attendance_logs.clock_in_reviewed_by' => function (User $target) use ($other, $office): void {
            DB::table('attendance_logs')->insert([
                'user_id' => $other->id,
                'location_id' => $office->id,
                'work_date' => '2026-02-04',
                'clock_in_status' => 'APPROVED',
                'clock_in_reviewed_by' => $target->id,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
        },
        'attendance_logs.clock_out_reviewed_by' => function (User $target) use ($other, $office): void {
            DB::table('attendance_logs')->insert([
                'user_id' => $other->id,
                'location_id' => $office->id,
                'work_date' => '2026-02-05',
                'clock_in_status' => 'APPROVED',
                'clock_out_reviewed_by' => $target->id,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
        },
        'sales_visits.reviewed_by' => function (User $target) use ($other, $outlet): void {
            DB::table('sales_visits')->insert([
                'user_id' => $other->id,
                'outlet_location_id' => $outlet->id,
                'visit_date' => '2026-02-06',
                'reviewed_by' => $target->id,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
        },
        'export_mappings.updated_by' => function (User $target): void {
            DB::table('export_mappings')->insert([
                'mapping_key' => 'regression-'.$target->id,
                'mapping_value' => 'x',
                'updated_by' => $target->id,
            ]);
        },
    ];

    foreach ($references as $label => $seed) {
        $target = User::factory()->create(['office_location_id' => $office->id]);
        $seed($target);

        $this->actingAs($hr)
            ->deleteJson("/admin/users/{$target->id}")
            ->assertUnprocessable()
            ->assertJsonPath(
                'errors.user.0',
                'Karyawan masih menjadi referensi data audit, jadwal, cuti, atau kunjungan. Gunakan Nonaktifkan (Resign) agar data historis tetap terjaga.',
            );

        expect(User::query()->whereKey($target->id)->exists())
            ->toBeTrue("Failed asserting reference guard for {$label}.");
    }
});

test('destroyUser keeps at least two active HR admins', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE]);
    $hr1 = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $hr2 = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    $this->actingAs($hr1)
        ->deleteJson("/admin/users/{$hr2->id}")
        ->assertUnprocessable()
        ->assertJsonPath(
            'errors.user.0',
            'Gagal menghapus akun. Sistem mewajibkan minimal 2 HR Admin aktif agar proses saling verifikasi (peer review) tetap berjalan. Silakan tunjuk atau aktifkan HR Admin pengganti terlebih dahulu.',
        );

    expect(User::query()->whereKey($hr2->id)->exists())->toBeTrue();

    User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    $this->actingAs($hr1)
        ->deleteJson("/admin/users/{$hr2->id}")
        ->assertOk();

    expect(User::query()->whereKey($hr2->id)->exists())->toBeFalse();
});

test('force delete removes inactive employee history and files while keeping audit logs', function () {
    Storage::fake('local');

    $office = Location::factory()->create(['type' => LocationType::OFFICE]);
    $outlet = Location::factory()->create(['type' => LocationType::OUTLET]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'is_active' => false,
        'reference_photo_url' => 'users/ref.jpg',
    ]);

    $files = [
        'users/ref.jpg',
        'attendance/in.jpg',
        'attendance/out.jpg',
        'visits/in.jpg',
        'leave/att.pdf',
        'leave/att2.pdf',
        'requests/att.pdf',
        'requests/att2.pdf',
    ];
    foreach ($files as $path) {
        Storage::disk('local')->put($path, 'evidence');
    }

    $attendanceLogId = DB::table('attendance_logs')->insertGetId([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'work_date' => '2026-04-01',
        'clock_in_status' => 'APPROVED',
        'clock_in_photo_url' => 'attendance/in.jpg',
        'clock_out_photo_url' => 'attendance/out.jpg',
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);

    $leaveRequestId = DB::table('leave_requests')->insertGetId([
        'user_id' => $employee->id,
        'type' => 'ANNUAL',
        'start_date' => '2026-04-02',
        'end_date' => '2026-04-02',
        'total_days' => 1,
        'reason' => 'Cuti tahunan',
        'status' => 'APPROVED',
        'attachment_path' => 'leave/att.pdf',
        'attachment_paths' => json_encode(['leave/att2.pdf']),
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);
    DB::table('leave_request_days')->insert([
        'leave_request_id' => $leaveRequestId,
        'user_id' => $employee->id,
        'leave_date' => '2026-04-02',
        'day_value' => 1,
        'status' => 'APPROVED',
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);

    DB::table('sales_visits')->insert([
        'user_id' => $employee->id,
        'outlet_location_id' => $outlet->id,
        'visit_date' => '2026-04-03',
        'visit_in_photo_url' => 'visits/in.jpg',
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);

    DB::table('attendance_requests')->insert([
        'user_id' => $employee->id,
        'work_date' => '2026-04-04',
        'request_type' => 'CLOCK_IN',
        'reason' => 'Lupa absen',
        'status' => 'APPROVED',
        'attachment_path' => 'requests/att.pdf',
        'attachment_paths' => json_encode(['requests/att2.pdf']),
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);

    DB::table('audit_logs')->insert([
        'actor_id' => $hr->id,
        'entity' => 'attendance_logs',
        'record_id' => $attendanceLogId,
        'action' => 'UPDATE',
        'created_at' => now('UTC'),
    ]);

    $this->actingAs($hr)
        ->deleteJson("/admin/users/{$employee->id}", [
            'force' => true,
            'confirmation' => 'HAPUS',
        ])
        ->assertOk()
        ->assertJsonPath('message', 'Akun karyawan beserta riwayat berhasil dihapus permanen.');

    expect(User::query()->whereKey($employee->id)->exists())->toBeFalse()
        ->and(DB::table('attendance_logs')->where('user_id', $employee->id)->exists())->toBeFalse()
        ->and(DB::table('leave_requests')->where('user_id', $employee->id)->exists())->toBeFalse()
        ->and(DB::table('leave_request_days')->where('user_id', $employee->id)->exists())->toBeFalse()
        ->and(DB::table('sales_visits')->where('user_id', $employee->id)->exists())->toBeFalse()
        ->and(DB::table('attendance_requests')->where('user_id', $employee->id)->exists())->toBeFalse();

    foreach ($files as $path) {
        Storage::disk('local')->assertMissing($path);
    }

    $audit = AuditLog::query()
        ->where('entity', 'users')
        ->where('record_id', $employee->id)
        ->where('action', AuditAction::DELETE)
        ->latest('id')
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->new_values['force'])->toBeTrue()
        ->and($audit->new_values['deleted_records']['attendance_logs'])->toBe(1)
        ->and($audit->new_values['deleted_records']['leave_requests'])->toBe(1)
        ->and($audit->new_values['deleted_records']['leave_request_days'])->toBe(1)
        ->and($audit->new_values['deleted_records']['sales_visits'])->toBe(1)
        ->and($audit->new_values['deleted_records']['attendance_requests'])->toBe(1)
        ->and(AuditLog::query()
            ->where('entity', 'attendance_logs')
            ->where('record_id', $attendanceLogId)
            ->exists())->toBeTrue();
});

test('force delete requires confirmation, inactive employee, and non-HR role', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $inactive = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'is_active' => false,
    ]);
    $active = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'is_active' => true,
    ]);
    $hrTarget = User::factory()->create([
        'role' => UserRole::HR_ADMIN,
        'office_location_id' => $office->id,
        'is_active' => false,
    ]);

    $this->actingAs($hr)
        ->deleteJson("/admin/users/{$inactive->id}", [
            'force' => true,
            'confirmation' => 'SALAH',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.confirmation.0', 'Ketik HAPUS untuk mengonfirmasi penghapusan permanen.');

    $this->actingAs($hr)
        ->deleteJson("/admin/users/{$active->id}", [
            'force' => true,
            'confirmation' => 'HAPUS',
        ])
        ->assertUnprocessable()
        ->assertJsonPath(
            'errors.user.0',
            'Nonaktifkan (Resign) karyawan terlebih dahulu sebelum menghapus permanen beserta riwayat.',
        );

    $this->actingAs($hr)
        ->deleteJson("/admin/users/{$hrTarget->id}", [
            'force' => true,
            'confirmation' => 'HAPUS',
        ])
        ->assertUnprocessable()
        ->assertJsonPath(
            'errors.user.0',
            'Akun HR Admin tidak dapat dihapus paksa beserta riwayat. Gunakan Nonaktifkan.',
        );

    expect(User::query()->whereKey($inactive->id)->exists())->toBeTrue()
        ->and(User::query()->whereKey($active->id)->exists())->toBeTrue()
        ->and(User::query()->whereKey($hrTarget->id)->exists())->toBeTrue();
});

test('strict delete blocks active master data records', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    $division = Division::query()->create(['name' => 'Divisi Aktif', 'is_active' => true]);
    $shift = Shift::query()->create([
        'code' => 'SA',
        'name' => 'Shift Aktif',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
        'is_active' => true,
    ]);
    $pattern = ShiftPattern::query()->create(['name' => 'Pola Aktif', 'is_active' => true]);
    $category = ActivityCategory::query()->create([
        'name' => 'Kategori Aktif',
        'exempt_short_duration' => false,
        'is_active' => true,
    ]);
    $location = Location::factory()->create(['type' => LocationType::OUTLET, 'status' => LocationStatus::ACTIVE]);

    $cases = [
        ["/admin/divisions/{$division->id}", 'division'],
        ["/admin/shifts/{$shift->id}", 'shift'],
        ["/admin/shift-patterns/{$pattern->id}", 'pattern'],
        ["/admin/activity-categories/{$category->id}", 'category'],
        ["/admin/locations/{$location->id}", 'location'],
    ];

    foreach ($cases as [$url, $key]) {
        $this->actingAs($hr)
            ->deleteJson($url)
            ->assertUnprocessable()
            ->assertJsonPath(
                "errors.{$key}.0",
                'Nonaktifkan data terlebih dahulu sebelum menghapus permanen.',
            );
    }

    expect(Division::query()->whereKey($division->id)->exists())->toBeTrue()
        ->and(Shift::query()->whereKey($shift->id)->exists())->toBeTrue()
        ->and(ShiftPattern::query()->whereKey($pattern->id)->exists())->toBeTrue()
        ->and(ActivityCategory::query()->whereKey($category->id)->exists())->toBeTrue()
        ->and(Location::query()->whereKey($location->id)->exists())->toBeTrue();
});

test('strict delete blocks referenced master data records', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create(['office_location_id' => $office->id]);
    $outlet = Location::factory()->create(['type' => LocationType::OUTLET]);

    $division = Division::query()->create(['name' => 'Divisi Dipakai', 'is_active' => false]);
    User::factory()->create(['office_location_id' => $office->id, 'division_id' => $division->id]);

    $shift = Shift::query()->create([
        'code' => 'SU',
        'name' => 'Shift Dipakai',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
        'is_active' => false,
    ]);
    ShiftPattern::query()->create(['name' => 'Pola Pemakai Shift', 'mon_shift_id' => $shift->id, 'is_active' => false]);

    $pattern = ShiftPattern::query()->create(['name' => 'Pola Dipakai User', 'is_active' => false]);
    User::factory()->create(['office_location_id' => $office->id, 'default_shift_pattern_id' => $pattern->id]);

    $category = ActivityCategory::query()->create([
        'name' => 'Kategori Dipakai FK',
        'exempt_short_duration' => false,
        'is_active' => false,
    ]);
    DB::table('sales_visits')->insert([
        'user_id' => $employee->id,
        'outlet_location_id' => $outlet->id,
        'visit_date' => '2026-05-01',
        'activity_category_id' => $category->id,
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);

    $jsonCategory = ActivityCategory::query()->create([
        'name' => 'Kategori Dipakai JSON',
        'exempt_short_duration' => false,
        'is_active' => false,
    ]);
    DB::table('sales_visits')->insert([
        'user_id' => $employee->id,
        'outlet_location_id' => $outlet->id,
        'visit_date' => '2026-05-02',
        'activity_category_ids' => json_encode([$jsonCategory->id]),
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);

    $location = Location::factory()->create(['type' => LocationType::OUTLET, 'status' => LocationStatus::INACTIVE]);
    DB::table('sales_visits')->insert([
        'user_id' => $employee->id,
        'outlet_location_id' => $location->id,
        'visit_date' => '2026-05-03',
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);

    $cases = [
        ["/admin/divisions/{$division->id}", 'division', 'Divisi masih dipakai oleh data karyawan. Alihkan karyawan terlebih dahulu sebelum menghapus permanen.'],
        ["/admin/shifts/{$shift->id}", 'shift', 'Shift masih dipakai di pola jadwal, jadwal karyawan, atau riwayat absensi. Alihkan atau hapus data terkait terlebih dahulu sebelum menghapus permanen.'],
        ["/admin/shift-patterns/{$pattern->id}", 'pattern', 'Pola jadwal masih dipakai oleh karyawan atau lokasi. Alihkan terlebih dahulu sebelum menghapus permanen.'],
        ["/admin/activity-categories/{$category->id}", 'category', 'Kategori aktivitas masih dipakai pada data kunjungan sales. Alihkan atau hapus data kunjungan terlebih dahulu sebelum menghapus permanen.'],
        ["/admin/activity-categories/{$jsonCategory->id}", 'category', 'Kategori aktivitas masih dipakai pada data kunjungan sales. Alihkan atau hapus data kunjungan terlebih dahulu sebelum menghapus permanen.'],
        ["/admin/locations/{$location->id}", 'location', 'Lokasi/toko sudah memiliki data kunjungan atau relasi terkait. Gunakan Nonaktifkan agar riwayat tetap terjaga.'],
    ];

    foreach ($cases as [$url, $key, $message]) {
        $this->actingAs($hr)
            ->deleteJson($url)
            ->assertUnprocessable()
            ->assertJsonPath("errors.{$key}.0", $message);
    }
});

test('strict delete removes inactive unreferenced master data records', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    $division = Division::query()->create(['name' => 'Divisi Bersih', 'is_active' => false]);
    $shift = Shift::query()->create([
        'code' => 'SC',
        'name' => 'Shift Bersih',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
        'is_active' => false,
    ]);
    $pattern = ShiftPattern::query()->create(['name' => 'Pola Bersih', 'is_active' => false]);
    $category = ActivityCategory::query()->create([
        'name' => 'Kategori Bersih',
        'exempt_short_duration' => false,
        'is_active' => false,
    ]);
    $location = Location::factory()->create(['type' => LocationType::OUTLET, 'status' => LocationStatus::INACTIVE]);

    $cases = [
        ["/admin/divisions/{$division->id}", 'Divisi berhasil dihapus.', Division::class, $division->id],
        ["/admin/shifts/{$shift->id}", 'Shift berhasil dihapus.', Shift::class, $shift->id],
        ["/admin/shift-patterns/{$pattern->id}", 'Pola jadwal berhasil dihapus.', ShiftPattern::class, $pattern->id],
        ["/admin/activity-categories/{$category->id}", 'Kategori aktivitas berhasil dihapus.', ActivityCategory::class, $category->id],
        ["/admin/locations/{$location->id}", 'Lokasi berhasil dihapus.', Location::class, $location->id],
    ];

    foreach ($cases as [$url, $message, $model, $id]) {
        $this->actingAs($hr)
            ->deleteJson($url)
            ->assertOk()
            ->assertJsonPath('message', $message);

        expect($model::query()->whereKey($id)->exists())->toBeFalse();
    }

    expect(AuditLog::query()
        ->where('entity', 'locations')
        ->where('record_id', $location->id)
        ->where('action', AuditAction::DELETE)
        ->exists())->toBeTrue();
});

test('HR can request consent from all active users without resetting self', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $activeA = User::factory()->create(['office_location_id' => $office->id]);
    $activeB = User::factory()->create(['office_location_id' => $office->id]);
    $inactive = User::factory()->create(['office_location_id' => $office->id, 'is_active' => false]);

    $this->actingAs($hr)
        ->postJson('/admin/consent/request', ['scope' => 'all'])
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('affected_count', 2)
        ->assertJsonPath('message', 'Permintaan perizinan berhasil dikirim ke 2 karyawan aktif.');

    expect($activeA->fresh()?->consent_accepted_at)->toBeNull()
        ->and($activeB->fresh()?->consent_accepted_at)->toBeNull()
        ->and($inactive->fresh()?->consent_accepted_at)->not->toBeNull()
        ->and($hr->fresh()?->consent_accepted_at)->not->toBeNull();

    foreach ([$activeA, $activeB] as $target) {
        expect($target->notifications()->count())->toBe(1)
            ->and($target->notifications()->first()->data['title'])->toBe('Permintaan Persetujuan Data Pribadi')
            ->and($target->notifications()->first()->data['message'])->toBe('HR meminta Anda meninjau dan menyetujui ulang kebijakan persetujuan data pribadi.')
            ->and($target->notifications()->first()->data['url'])->toBe(route('consent.show'));
    }

    expect($inactive->notifications()->count())->toBe(0)
        ->and($hr->notifications()->count())->toBe(0);

    $audit = AuditLog::query()->latest('id')->firstOrFail();
    expect($audit->new_values['action'])->toBe('request_consent')
        ->and($audit->new_values['scope'])->toBe('all')
        ->and($audit->new_values['affected_count'])->toBe(2)
        ->and($audit->new_values['subject_id'])->toBeNull();
});

test('HR can request consent from one user and blocks self or inactive target', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $target = User::factory()->create(['office_location_id' => $office->id]);
    $other = User::factory()->create(['office_location_id' => $office->id]);

    $this->actingAs($hr)
        ->postJson('/admin/consent/request', ['scope' => 'user', 'user_id' => $target->id])
        ->assertOk()
        ->assertJsonPath('affected_count', 1)
        ->assertJsonPath('message', 'Permintaan perizinan berhasil dikirim ke 1 karyawan aktif.');

    expect($target->fresh()?->consent_accepted_at)->toBeNull()
        ->and($other->fresh()?->consent_accepted_at)->not->toBeNull()
        ->and($target->notifications()->count())->toBe(1)
        ->and($target->notifications()->first()->data['title'])->toBe('Permintaan Persetujuan Data Pribadi')
        ->and($other->notifications()->count())->toBe(0);

    $this->actingAs($target->fresh())
        ->get('/attendance/office')
        ->assertRedirect('/consent');

    $this->actingAs($hr)
        ->postJson('/admin/consent/request', ['scope' => 'user', 'user_id' => $hr->id])
        ->assertForbidden();

    $inactive = User::factory()->create(['office_location_id' => $office->id, 'is_active' => false]);

    $this->actingAs($hr)
        ->postJson('/admin/consent/request', ['scope' => 'user', 'user_id' => $inactive->id])
        ->assertUnprocessable()
        ->assertJsonPath('errors.user_id.0', 'Karyawan nonaktif tidak dapat dikirimi permintaan perizinan.');

    expect($inactive->fresh()?->consent_accepted_at)->not->toBeNull();
});

test('storeUser normalizes +62 phone and validates phone and bank account formats', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'status' => LocationStatus::ACTIVE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $phoneShift = Shift::query()->create(['code' => 'PHVS1', 'name' => 'Phone Shift', 'start_time' => '08:00:00', 'end_time' => '16:00:00']);
    $pattern = ShiftPattern::query()->create([
        'name' => 'Phone Pattern',
        'mon_shift_id' => $phoneShift->id,
        'tue_shift_id' => $phoneShift->id,
        'wed_shift_id' => $phoneShift->id,
        'thu_shift_id' => $phoneShift->id,
        'fri_shift_id' => $phoneShift->id,
        'sat_shift_id' => $phoneShift->id,
        'sun_shift_id' => $phoneShift->id,
    ]);

    $payload = function (string $suffix, array $overrides = []) use ($office, $pattern): array {
        return array_merge([
            'nik' => 'PHV'.$suffix,
            'name' => 'Phone Validasi',
            'email' => 'phv'.$suffix.'@lsi.co.id',
            'password' => 'TempPass123!',
            'password_confirmation' => 'TempPass123!',
            'role' => UserRole::EMPLOYEE->value,
            'office_location_id' => $office->id,
            'default_shift_pattern_id' => $pattern->id,
            'join_date' => '2026-01-10',
            'phone' => '081234567890',
            'nik_ktp' => '12345678901234'.$suffix,
            'birth_date' => '2000-01-01',
            'marital_status' => 'BELUM_MENIKAH',
            'religion' => 'ISLAM',
            'ktp_address' => 'Jl. KTP',
            'current_address' => 'Jl. Domisili',
            'employment_status' => 'TETAP',
            'bank_account_number' => '1234567890',
            'bank_name' => 'BCA',
        ], $overrides);
    };

    $created = $this->actingAs($hr)
        ->postJson('/admin/users', $payload('01', ['phone' => '+62812-3456-7890']))
        ->assertCreated();

    expect($created->json('user.phone'))->toBe('081234567890');

    $this->actingAs($hr)
        ->postJson('/admin/users', $payload('02', ['phone' => '0812345678']))
        ->assertCreated();

    foreach (['08123', '071234567890', '08123456789012'] as $invalidPhone) {
        $this->actingAs($hr)
            ->postJson('/admin/users', $payload('03', ['phone' => $invalidPhone]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.phone.0', 'Nomor HP harus diawali 08 dan terdiri dari 10–13 digit angka.');
    }

    foreach (['1234567', '123456789012345678901', '1234ABCD90'] as $invalidBank) {
        $this->actingAs($hr)
            ->postJson('/admin/users', $payload('04', ['bank_account_number' => $invalidBank]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.bank_account_number.0', 'Nomor rekening bank harus terdiri dari 8–20 digit angka.');
    }
});

test('updateUser validates phone and bank formats and allows null', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'status' => LocationStatus::ACTIVE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create([
        'office_location_id' => $office->id,
        'phone' => '081200000000',
        'bank_account_number' => '1234567890',
    ]);

    $this->actingAs($hr)
        ->patchJson("/admin/users/{$employee->id}", ['phone' => '+62813-4567-8901'])
        ->assertOk();

    expect($employee->fresh()->phone)->toBe('081345678901');

    $this->actingAs($hr)
        ->patchJson("/admin/users/{$employee->id}", ['phone' => '08123'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.phone.0', 'Nomor HP harus diawali 08 dan terdiri dari 10–13 digit angka.');

    $this->actingAs($hr)
        ->patchJson("/admin/users/{$employee->id}", ['bank_account_number' => '1234567'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.bank_account_number.0', 'Nomor rekening bank harus terdiri dari 8–20 digit angka.');

    $this->actingAs($hr)
        ->patchJson("/admin/users/{$employee->id}", [
            'phone' => null,
            'bank_account_number' => null,
        ])
        ->assertOk();

    expect($employee->fresh()->phone)->toBeNull()
        ->and($employee->fresh()->bank_account_number)->toBeNull();
});

test('storeUser validation errors are Indonesian for all employee fields', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'status' => LocationStatus::ACTIVE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $existing = User::factory()->create(['nik' => 'I18NEXIST']);

    $empty = $this->actingAs($hr)->postJson('/admin/users', [])->assertUnprocessable();

    expect($empty->getContent())->not->toContain('field is required')
        ->and($empty->json('errors.nik.0'))->toBe('NIK wajib diisi.')
        ->and($empty->json('errors.email.0'))->toBe('Email wajib diisi.')
        ->and($empty->json('errors.name.0'))->toBe('Nama wajib diisi.')
        ->and($empty->json('errors.nik_ktp.0'))->toBe('NIK KTP wajib diisi.')
        ->and($empty->json('errors.password.0'))->toBe('Kata sandi wajib diisi.')
        ->and($empty->json('errors.role.0'))->toBe('Role wajib diisi.')
        ->and($empty->json('errors.office_location_id.0'))->toBe('Kantor cabang wajib diisi.')
        ->and($empty->json('errors.bank_account_number.0'))->toBe('Nomor rekening bank wajib diisi.');

    $invalid = $this->actingAs($hr)->postJson('/admin/users', [
        'nik' => $existing->nik,
        'email' => 'bukan-email',
        'name' => 'Tes',
        'phone' => '081234567890',
        'nik_ktp' => '123',
        'birth_date' => '2999-01-01',
        'marital_status' => 'LAINNYA',
        'religion' => 'ISLAM',
        'ktp_address' => 'Jl. KTP',
        'current_address' => 'Jl. Domisili',
        'password' => 'short',
        'password_confirmation' => 'beda',
        'role' => 'SUPERUSER',
        'office_location_id' => 999999,
        'join_date' => 'bukan-tanggal',
        'employment_status' => 'KONTRAK',
        'bank_account_number' => '1234567890',
    ])->assertUnprocessable();

    expect($invalid->getContent())->not->toContain('field is required')
        ->and($invalid->json('errors.nik.0'))->toBe('NIK sudah digunakan.')
        ->and($invalid->json('errors.email.0'))->toBe('Email harus berupa alamat email yang valid.')
        ->and($invalid->json('errors.nik_ktp.0'))->toBe('NIK KTP harus terdiri dari 16 digit angka.')
        ->and($invalid->json('errors.birth_date.0'))->toBe('Tanggal lahir harus sebelum hari ini.')
        ->and($invalid->json('errors.marital_status.0'))->toBe('Status perkawinan yang dipilih tidak valid.')
        ->and($invalid->json('errors.role.0'))->toBe('Role yang dipilih tidak valid.')
        ->and($invalid->json('errors.office_location_id.0'))->toBe('Kantor cabang yang dipilih tidak valid.')
        ->and($invalid->json('errors.join_date.0'))->toBe('Tanggal masuk harus berupa tanggal yang valid.');

    $passwordErrors = collect($invalid->json('errors.password'))
        ->merge(collect($invalid->json('errors.password_confirmation')));

    expect($passwordErrors->contains('Konfirmasi Kata sandi tidak cocok.'))->toBeTrue();
});
