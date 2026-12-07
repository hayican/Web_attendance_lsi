<?php

namespace App\Http\Controllers\Admin;

use App\Enums\HolidayType;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Enums\VisitStatus;
use App\Http\Controllers\Controller;
use App\Models\ActivityCategory;
use App\Models\AttendanceLog;
use App\Models\Holiday;
use App\Models\Location;
use App\Models\SalesVisit;
use App\Models\Shift;
use App\Models\ShiftPattern;
use App\Models\User;
use App\Models\UserShiftSchedule;
use App\Services\ImageEvidenceService;
use Carbon\CarbonImmutable;
use Inertia\Inertia;
use Inertia\Response;

class MasterDataController extends Controller
{
    public function __construct(
        private readonly ImageEvidenceService $imageEvidence,
    ) {}

    public function index(): Response
    {
        $nowUtc = CarbonImmutable::now('UTC');
        $nowJakarta = $nowUtc->setTimezone('Asia/Jakarta');
        $currentYear = (int) $nowJakarta->year;
        $activeHrCount = User::query()
            ->where('role', UserRole::HR_ADMIN)
            ->where('is_active', true)
            ->count();

        $userModels = User::query()
            ->with([
                'officeLocation:id,name,timezone',
                'defaultShiftPattern:id,name',
                'leaveBalances' => fn ($q) => $q->where('year', $currentYear),
            ])
            ->orderBy('name')
            ->get();

        $userMeta = [];
        $officeUserIds = [];
        $salesUserIds = [];
        foreach ($userModels as $u) {
            $userMeta[$u->id] = [
                'role' => $u->role,
                'timezone' => $u->officeLocation->timezone ?? 'Asia/Jakarta',
            ];
            if ($u->role === UserRole::EMPLOYEE_OFFICE) {
                $officeUserIds[] = $u->id;
            } elseif ($u->role === UserRole::EMPLOYEE_SALES) {
                $salesUserIds[] = $u->id;
            }
        }

        $users = $userModels->map(function (User $u): array {
            $arr = $u->toArray();
            $arr['join_date'] = $u->join_date->toDateString();
            $arr['reference_photo_signed_url'] = $u->reference_photo_url !== null
                ? $this->imageEvidence->signedUrl($u->reference_photo_url)
                : null;

            return $arr;
        });

        $windowStart = $nowJakarta->subDays(35)->toDateString();
        $collectiveDates = Holiday::query()
            ->where('holiday_type', HolidayType::COLLECTIVE_LEAVE)
            ->whereDate('holiday_date', '>=', $windowStart)
            ->get(['holiday_date'])
            ->mapWithKeys(fn (Holiday $h): array => [$h->holiday_date->toDateString() => true])
            ->all();

        $usedOrigins = UserShiftSchedule::query()
            ->whereNotNull('compensation_source_date')
            ->whereDate('compensation_source_date', '>=', $windowStart)
            ->get(['user_id', 'compensation_source_date'])
            ->mapWithKeys(fn (UserShiftSchedule $s): array => [
                $s->user_id.'|'.($s->compensation_source_date?->toDateString() ?? '') => true,
            ])
            ->all();

        $eligibleGantiHariOrigins = [];
        $seenOrigins = [];

        $appendOrigin = function (int $userId, string $sourceDate, string $sourceType, int $sourceId) use (
            $userMeta,
            $nowUtc,
            $collectiveDates,
            $usedOrigins,
            &$seenOrigins,
            &$eligibleGantiHariOrigins
        ): void {
            $key = $userId.'|'.$sourceDate;
            if (isset($seenOrigins[$key]) || isset($usedOrigins[$key]) || isset($collectiveDates[$sourceDate])) {
                return;
            }

            $tz = $userMeta[$userId]['timezone'] ?? 'Asia/Jakarta';
            $todayLocal = $nowUtc->setTimezone($tz)->toDateString();
            $deadline = $this->gantiHariDeadline($sourceDate, $tz);
            if ($sourceDate > $todayLocal || $deadline < $todayLocal) {
                return;
            }

            $seenOrigins[$key] = true;
            $eligibleGantiHariOrigins[] = [
                'user_id' => $userId,
                'source_date' => $sourceDate,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'deadline_date' => $deadline,
            ];
        };

        if ($officeUserIds !== []) {
            $offDayLogs = AttendanceLog::query()
                ->whereIn('user_id', $officeUserIds)
                ->whereDate('work_date', '>=', $windowStart)
                ->where('clock_in_status', VerificationStatus::APPROVED)
                ->where('clock_out_status', VerificationStatus::APPROVED)
                ->whereNotNull('clock_out_at')
                ->where('is_active_attempt', 1)
                ->orderByDesc('work_date')
                ->get(['id', 'user_id', 'work_date', 'clock_in_anomaly_flags']);

            foreach ($offDayLogs as $log) {
                if (! in_array('OFF_DAY_ATTENDANCE', $log->clock_in_anomaly_flags ?? [], true)) {
                    continue;
                }
                $appendOrigin($log->user_id, $log->work_date->toDateString(), 'ATTENDANCE_LOG', $log->id);
            }
        }

        if ($salesUserIds !== []) {
            $offDayVisits = SalesVisit::query()
                ->whereIn('user_id', $salesUserIds)
                ->whereDate('visit_date', '>=', $windowStart)
                ->where('verification_status', VerificationStatus::APPROVED)
                ->whereIn('visit_status', [VisitStatus::COMPLETED->value, VisitStatus::AUTO_CLOSED->value])
                ->orderByDesc('visit_date')
                ->get(['id', 'user_id', 'visit_date', 'anomaly_flags']);

            foreach ($offDayVisits as $visit) {
                if (! in_array('OFF_DAY_ATTENDANCE', $visit->anomaly_flags ?? [], true)) {
                    continue;
                }
                $appendOrigin($visit->user_id, $visit->visit_date->toDateString(), 'SALES_VISIT', $visit->id);
            }
        }

        $upcomingGantiHari = UserShiftSchedule::query()
            ->whereNotNull('compensation_source_date')
            ->whereDate('work_date', '>=', $nowJakarta->toDateString())
            ->orderBy('work_date')
            ->get(['id', 'user_id', 'work_date', 'compensation_source_date', 'notes'])
            ->filter(function (UserShiftSchedule $schedule) use ($userMeta, $nowUtc): bool {
                $tz = $userMeta[$schedule->user_id]['timezone'] ?? 'Asia/Jakarta';

                return $schedule->work_date->toDateString() >= $nowUtc->setTimezone($tz)->toDateString();
            })
            ->values()
            ->map(fn (UserShiftSchedule $schedule): array => [
                'id' => $schedule->id,
                'user_id' => $schedule->user_id,
                'work_date' => $schedule->work_date->toDateString(),
                'compensation_source_date' => $schedule->compensation_source_date?->toDateString() ?? '',
                'notes' => $schedule->notes,
            ])
            ->all();

        return Inertia::render('admin/MasterData', [
            'currentYear' => $currentYear,
            'activeHrCount' => $activeHrCount,
            'users' => $users,
            'locations' => Location::query()->orderBy('type')->orderBy('name')->get(),
            'shifts' => Shift::query()->orderBy('code')->get(),
            'patterns' => ShiftPattern::query()->orderBy('name')->get(),
            'holidays' => Holiday::query()->with('location:id,name')->orderByDesc('holiday_date')->get(),
            'categories' => ActivityCategory::query()->orderBy('name')->get(),
            'eligibleGantiHariOrigins' => $eligibleGantiHariOrigins,
            'upcomingGantiHari' => $upcomingGantiHari,
        ]);
    }

    private function gantiHariDeadline(string $sourceDate, string $timezone): string
    {
        $date = CarbonImmutable::parse($sourceDate, $timezone);

        return $date->day <= 24
            ? $date->setDay(25)->toDateString()
            : $date->addMonthNoOverflow()->setDay(25)->toDateString();
    }
}
