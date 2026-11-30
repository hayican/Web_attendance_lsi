<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\LeaveBalanceService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class AnnualLeaveMaintenanceCommand extends Command
{
    protected $signature = 'leave:annual-maintenance';

    protected $description = 'Initialize/reset annual leave balances and process 1-year anniversary prorations (idempotent)';

    public function handle(LeaveBalanceService $balanceService): int
    {
        $nowUtc = CarbonImmutable::now('UTC');
        $processed = 0;

        User::query()
            ->with('officeLocation')
            ->where('is_active', true)
            ->chunkById(100, function ($users) use ($balanceService, $nowUtc, &$processed): void {
                foreach ($users as $user) {
                    $timezone = $user->officeLocation->timezone ?? 'Asia/Jakarta';
                    $today = $nowUtc->setTimezone($timezone)->startOfDay();
                    $balanceService->ensureBalanceForYear($user, $today->year, $today);
                    $processed++;
                }
            });

        $this->info("Processed annual leave balances for {$processed} active users.");

        return self::SUCCESS;
    }
}
