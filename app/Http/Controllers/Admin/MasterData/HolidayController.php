<?php

namespace App\Http\Controllers\Admin\MasterData;

use App\Enums\AuditAction;
use App\Enums\HolidayType;
use App\Enums\LocationStatus;
use App\Enums\LocationType;
use App\Http\Controllers\Controller;
use App\Models\Holiday;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\LeaveBalanceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class HolidayController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly LeaveBalanceService $balanceService,
    ) {}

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
}
