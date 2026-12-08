<?php

namespace App\Http\Controllers\Admin\MasterData;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\CsvSanitizer;
use App\Services\LeaveBalanceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LeaveBalanceAdminController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly LeaveBalanceService $balanceService,
        private readonly CsvSanitizer $csvSanitizer,
    ) {}

    public function adjustLeaveBalance(Request $request, User $user): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($user->id === $actor->id) {
            abort(403, 'Dilarang menyesuaikan saldo cuti akun sendiri.');
        }

        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:2024', 'max:2100'],
            'adjustment_days' => ['required', 'numeric', 'between:-30,30', 'multiple_of:0.5'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $year = (int) $validated['year'];
        $today = CarbonImmutable::now('Asia/Jakarta');
        $asOf = $year <= $today->year ? $today : null;

        $balance = $this->balanceService->ensureBalanceForYear($user, $year, $asOf);
        $oldAdjustment = (float) $balance->adjustment_days;

        $balance->update(['adjustment_days' => (float) $validated['adjustment_days']]);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'leave_balances',
            recordId: $balance->id,
            action: AuditAction::UPDATE,
            oldValues: ['adjustment_days' => $oldAdjustment],
            newValues: ['adjustment_days' => (float) $balance->adjustment_days],
            reason: trim((string) $validated['reason']),
        );

        return response()->json(['leave_balance' => $balance->fresh()]);
    }

    public function importLeaveBalancesCsv(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2024', 'max:2100'],
            'rows' => ['required', 'array', 'min:1', 'max:500'],
            'rows.*.nik' => ['required', 'string'],
            'rows.*.year' => ['nullable', 'integer', 'min:2024', 'max:2100'],
            'rows.*.adjustment_days' => ['required', 'numeric', 'between:-30,30', 'multiple_of:0.5'],
            'rows.*.notes' => ['nullable', 'string', 'max:255'],
        ]);

        $defaultYear = isset($validated['year']) ? (int) $validated['year'] : null;
        $today = CarbonImmutable::now('Asia/Jakarta');
        $updated = 0;

        DB::transaction(function () use ($validated, $actor, $defaultYear, $today, &$updated): void {
            $seenKeys = [];
            $normalizedNiks = [];
            foreach ($validated['rows'] as $row) {
                $normalizedNiks[] = strtoupper(trim((string) $row['nik']));
            }
            $usersByNik = User::query()
                ->whereIn('nik', array_values(array_unique($normalizedNiks)))
                ->get()
                ->keyBy(fn (User $u): string => strtoupper($u->nik));

            foreach ($validated['rows'] as $idx => $row) {
                $nikRaw = (string) $row['nik'];
                if ($this->csvSanitizer->hasFormulaPrefix($nikRaw)) {
                    throw ValidationException::withMessages([
                        'rows' => ["Karakter formula berbahaya terdeteksi pada NIK: {$nikRaw}"],
                    ]);
                }

                $notesRaw = isset($row['notes']) ? (string) $row['notes'] : '';
                if ($notesRaw !== '' && $this->csvSanitizer->hasFormulaPrefix($notesRaw)) {
                    throw ValidationException::withMessages([
                        'rows' => ['Karakter formula berbahaya terdeteksi pada catatan baris '.($idx + 1).'.'],
                    ]);
                }

                $rowYear = isset($row['year']) ? (int) $row['year'] : $defaultYear;
                if ($rowYear === null) {
                    throw ValidationException::withMessages([
                        'rows' => ['Tahun wajib diisi pada baris '.($idx + 1).' atau pada parameter year.'],
                    ]);
                }

                $nik = strtoupper(trim($nikRaw));
                $dedupeKey = $nik.'|'.$rowYear;
                if (isset($seenKeys[$dedupeKey])) {
                    throw ValidationException::withMessages([
                        'rows' => ['NIK duplikat untuk tahun yang sama pada baris '.($idx + 1).": {$nik} ({$rowYear})"],
                    ]);
                }
                $seenKeys[$dedupeKey] = true;

                /** @var User|null $target */
                $target = $usersByNik->get($nik);
                if ($target === null) {
                    throw ValidationException::withMessages([
                        'rows' => ['NIK tidak ditemukan pada baris '.($idx + 1).": {$nik}"],
                    ]);
                }
                if ($target->id === $actor->id) {
                    continue;
                }

                $evalDate = $rowYear < $today->year
                    ? CarbonImmutable::create($rowYear, 12, 31, 0, 0, 0, 'Asia/Jakarta')
                    : ($rowYear === $today->year
                        ? $today
                        : CarbonImmutable::create($rowYear, 12, 31, 0, 0, 0, 'Asia/Jakarta'));
                $adjustmentDays = (float) $row['adjustment_days'];

                if ($adjustmentDays > 0.0 && ! $this->balanceService->isEligibleForAnnualLeave($target, $evalDate)) {
                    throw ValidationException::withMessages([
                        'rows' => ['Karyawan dengan masa kerja < 1 tahun tidak boleh diberi saldo positif pada baris '.($idx + 1).": {$nik}"],
                    ]);
                }

                $asOf = $rowYear === $today->year ? $today : null;
                $bal = $this->balanceService->ensureBalanceForYear($target, $rowYear, $asOf);
                $oldAdjustment = (float) $bal->adjustment_days;

                $bal->update(['adjustment_days' => $adjustmentDays]);

                $rowNotes = trim($notesRaw);
                $this->audit->log(
                    actorId: $actor->id,
                    entity: 'leave_balances',
                    recordId: $bal->id,
                    action: AuditAction::BULK_IMPORT,
                    oldValues: ['adjustment_days' => $oldAdjustment],
                    newValues: ['adjustment_days' => (float) $bal->adjustment_days],
                    reason: $rowNotes !== '' ? $rowNotes : 'Bulk import saldo awal cuti',
                );
                $updated++;
            }
        });

        return response()->json(['updated_count' => $updated]);
    }
}
