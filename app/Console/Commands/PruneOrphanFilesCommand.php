<?php

namespace App\Console\Commands;

use App\Models\AttendanceLog;
use App\Models\AttendanceRequest;
use App\Models\LeaveRequest;
use App\Models\SalesVisit;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToRetrieveMetadata;

class PruneOrphanFilesCommand extends Command
{
    protected $signature = 'evidence:prune-orphans {--dry-run : List orphans without deleting them}';

    protected $description = 'Delete evidence files on private storage that no database row references any more (Sec 7A)';

    public function handle(): int
    {
        $disk = Storage::disk('local');

        $referenced = [];
        foreach (
            AttendanceLog::query()
                ->where(function ($q): void {
                    $q->whereNotNull('clock_in_photo_url')
                        ->orWhereNotNull('clock_out_photo_url');
                })
                ->select(['clock_in_photo_url', 'clock_out_photo_url'])
                ->cursor() as $log
        ) {
            foreach ([$log->clock_in_photo_url, $log->clock_out_photo_url] as $path) {
                if ($path !== null) {
                    $referenced[$path] = true;
                }
            }
        }
        foreach (SalesVisit::query()->whereNotNull('visit_in_photo_url')->select(['visit_in_photo_url'])->cursor() as $visit) {
            if ($visit->visit_in_photo_url !== null) {
                $referenced[$visit->visit_in_photo_url] = true;
            }
        }
        foreach (LeaveRequest::query()
            ->where(fn ($query) => $query->whereNotNull('attachment_path')->orWhereNotNull('attachment_paths'))
            ->select(['attachment_path', 'attachment_paths'])
            ->cursor() as $leave) {
            $paths = is_array($leave->attachment_paths) && $leave->attachment_paths !== []
                ? $leave->attachment_paths
                : ($leave->attachment_path !== null ? [$leave->attachment_path] : []);

            foreach ($paths as $path) {
                $referenced[$path] = true;
            }
        }
        foreach (AttendanceRequest::query()
            ->where(fn ($query) => $query->whereNotNull('attachment_path')->orWhereNotNull('attachment_paths'))
            ->select(['attachment_path', 'attachment_paths'])
            ->cursor() as $request) {
            $paths = is_array($request->attachment_paths) && $request->attachment_paths !== []
                ? $request->attachment_paths
                : ($request->attachment_path !== null ? [$request->attachment_path] : []);

            foreach ($paths as $path) {
                $referenced[$path] = true;
            }
        }
        foreach (User::query()->whereNotNull('reference_photo_url')->select(['reference_photo_url'])->cursor() as $user) {
            if ($user->reference_photo_url !== null) {
                $referenced[$user->reference_photo_url] = true;
            }
        }

        $dryRun = (bool) $this->option('dry-run');
        $cutoff = now('UTC')->subHour()->getTimestamp();
        $orphans = 0;

        foreach ([...$disk->allFiles('evidence'), ...$disk->allFiles('leave-attachments'), ...$disk->allFiles('attendance-requests')] as $path) {
            if (isset($referenced[$path])) {
                continue;
            }

            // Skip fresh uploads: the row is written after the file, so a same-minute sweep could race.
            try {
                $lastModified = $disk->lastModified($path);
            } catch (UnableToRetrieveMetadata) {
                continue;
            }

            if ($lastModified > $cutoff) {
                continue;
            }

            $orphans++;

            if (! $dryRun) {
                $disk->delete($path);
            }
        }

        $this->info(($dryRun ? 'Would delete ' : 'Deleted ')."{$orphans} orphan evidence file(s).");

        return self::SUCCESS;
    }
}
