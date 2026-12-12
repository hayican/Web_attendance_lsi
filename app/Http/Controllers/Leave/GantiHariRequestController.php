<?php

namespace App\Http\Controllers\Leave;

use App\Enums\AuditAction;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\GantiHariRequest;
use App\Models\User;
use App\Notifications\StatusChangedNotification;
use App\Services\AuditLogger;
use App\Services\ScheduleOverrideService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Employee asks to swap a worked day off (source_date) for a day off on target_date; HR approves or rejects.
 * Approval applies the same schedule override rules as HR's direct "Atur Jadwal / Ganti Hari".
 */
class GantiHariRequestController extends Controller
{
    public function __construct(
        private readonly ScheduleOverrideService $overrides,
        private readonly AuditLogger $audit,
    ) {}

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless($user->role === UserRole::EMPLOYEE, 403, 'Pengajuan ganti hari hanya untuk karyawan.');

        $validated = $request->validate([
            'source_date' => ['required', 'date_format:Y-m-d'],
            'target_date' => ['required', 'date_format:Y-m-d', 'after:source_date'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ], [
            'source_date.required' => 'Pilih tanggal hari libur yang Anda kerjakan.',
            'source_date.date_format' => 'Format tanggal asal tidak valid.',
            'target_date.required' => 'Isi tanggal libur pengganti.',
            'target_date.date_format' => 'Format tanggal pengganti tidak valid.',
            'target_date.after' => 'Tanggal pengganti harus setelah tanggal asal.',
            'reason.required' => 'Alasan wajib diisi.',
            'reason.min' => 'Alasan minimal 3 karakter.',
        ]);

        $user->loadMissing('officeLocation');
        $todayLocal = CarbonImmutable::now('UTC')->setTimezone($user->officeLocation->timezone ?? 'Asia/Jakarta')->toDateString();
        if ((string) $validated['target_date'] <= $todayLocal) {
            throw ValidationException::withMessages([
                'target_date' => ['Tanggal pengganti harus setelah hari ini agar HR sempat memproses.'],
            ]);
        }

        $duplicate = $user->gantiHariRequests()
            ->whereDate('source_date', $validated['source_date'])
            ->where('status', 'PENDING')
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages([
                'source_date' => ['Pengajuan ganti hari untuk tanggal asal ini masih menunggu persetujuan HR.'],
            ]);
        }

        // Dry run: every ganti hari rule is checked now so the employee gets immediate feedback.
        $this->overrides->override($user, $user, $this->overridePayload($validated['source_date'], $validated['target_date'], $validated['reason']), dryRun: true);

        $created = $user->gantiHariRequests()->create([
            'source_date' => $validated['source_date'],
            'target_date' => $validated['target_date'],
            'reason' => trim((string) $validated['reason']),
            'status' => 'PENDING',
        ]);

        Notification::send(
            User::query()->where('role', UserRole::HR_ADMIN)->where('is_active', true)->get(),
            new StatusChangedNotification(
                title: 'Pengajuan Ganti Hari',
                message: "{$user->name} mengajukan ganti hari {$validated['source_date']} menjadi libur {$validated['target_date']}.",
                url: '/admin/leaves',
            ),
        );

        return response()->json(['request' => $created], 201);
    }

    public function cancel(Request $request, GantiHariRequest $gantiHariRequest): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless($gantiHariRequest->user_id === $user->id, 403);

        $updated = GantiHariRequest::query()
            ->whereKey($gantiHariRequest->id)
            ->where('status', 'PENDING')
            ->update(['status' => 'CANCELLED']);

        if ($updated === 0) {
            throw ValidationException::withMessages(['request' => ['Pengajuan ini sudah diproses.']]);
        }

        return response()->json(['cancelled' => true]);
    }

    public function approve(Request $request, GantiHariRequest $gantiHariRequest): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        abort_if($gantiHariRequest->user_id === $actor->id, 403, 'Dilarang menyetujui pengajuan milik sendiri.');

        $decided = DB::transaction(function () use ($gantiHariRequest, $actor): GantiHariRequest {
            $locked = GantiHariRequest::query()->whereKey($gantiHariRequest->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'PENDING') {
                throw ValidationException::withMessages(['request' => ['Pengajuan ini sudah diproses.']]);
            }

            $employee = User::query()->with('officeLocation')->findOrFail($locked->user_id);
            $this->overrides->override(
                $employee,
                $actor,
                $this->overridePayload($locked->source_date->toDateString(), $locked->target_date->toDateString(), $locked->reason),
            );

            $locked->update(['status' => 'APPROVED', 'reviewed_by' => $actor->id, 'reviewed_at' => now('UTC'), 'reject_reason' => null]);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'ganti_hari_requests',
                recordId: $locked->id,
                action: AuditAction::REVIEW_DECISION,
                newValues: ['decision' => 'APPROVED', 'source_date' => $locked->source_date->toDateString(), 'target_date' => $locked->target_date->toDateString()],
            );

            return $locked;
        });

        $decided->user->notify(new StatusChangedNotification(
            title: 'Ganti Hari Disetujui',
            message: "Ganti hari {$decided->source_date->toDateString()} disetujui. Libur pada {$decided->target_date->toDateString()}.",
            url: '/leave',
        ));

        return response()->json(['request' => $decided]);
    }

    public function reject(Request $request, GantiHariRequest $gantiHariRequest): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        abort_if($gantiHariRequest->user_id === $actor->id, 403, 'Dilarang menolak pengajuan milik sendiri.');

        $validated = $request->validate(['reject_reason' => ['required', 'string', 'min:3', 'max:500']]);
        $reason = trim((string) $validated['reject_reason']);

        $decided = DB::transaction(function () use ($gantiHariRequest, $actor, $reason): GantiHariRequest {
            $locked = GantiHariRequest::query()->whereKey($gantiHariRequest->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'PENDING') {
                throw ValidationException::withMessages(['request' => ['Pengajuan ini sudah diproses.']]);
            }

            $locked->update(['status' => 'REJECTED', 'reviewed_by' => $actor->id, 'reviewed_at' => now('UTC'), 'reject_reason' => $reason]);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'ganti_hari_requests',
                recordId: $locked->id,
                action: AuditAction::REVIEW_DECISION,
                newValues: ['decision' => 'REJECTED'],
                reason: $reason,
            );

            return $locked;
        });

        $decided->user->notify(new StatusChangedNotification(
            title: 'Ganti Hari Ditolak',
            message: "Ganti hari {$decided->source_date->toDateString()} ditolak HR: {$reason}",
            url: '/leave',
        ));

        return response()->json(['request' => $decided]);
    }

    /**
     * @return array{work_date: string, is_day_off: bool, shift_id: null, replacement_for_date: string, notes: string}
     */
    private function overridePayload(string $sourceDate, string $targetDate, string $reason): array
    {
        return [
            'work_date' => $targetDate,
            'is_day_off' => true,
            'shift_id' => null,
            'replacement_for_date' => $sourceDate,
            'notes' => trim($reason),
        ];
    }
}
