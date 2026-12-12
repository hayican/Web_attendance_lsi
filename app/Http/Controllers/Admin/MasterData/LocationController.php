<?php

namespace App\Http\Controllers\Admin\MasterData;

use App\Enums\AuditAction;
use App\Enums\LocationStatus;
use App\Enums\LocationType;
use App\Http\Controllers\Controller;
use App\Models\AttendanceLog;
use App\Models\Holiday;
use App\Models\Location;
use App\Models\SalesVisit;
use App\Models\User;
use App\Notifications\StatusChangedNotification;
use App\Services\AuditLogger;
use App\Services\CsvSanitizer;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LocationController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly CsvSanitizer $csvSanitizer,
    ) {}

    public function storeLocation(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'type' => ['required', Rule::enum(LocationType::class)],
            'code' => ['nullable', 'string', 'max:50', 'unique:locations,code'],
            'name' => ['required', 'string', 'max:150'],
            'address' => ['required', 'string', 'max:1000'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'radius_m' => ['required', 'integer', 'min:10', 'max:2000'],
            'timezone' => ['required', 'string', Rule::in(['Asia/Jakarta', 'Asia/Makassar'])],
            'work_days' => ['required', 'array', 'min:1'],
            'work_days.*' => ['integer', 'between:1,7'],
            'default_shift_pattern_id' => ['nullable', 'integer', Rule::exists('shift_patterns', 'id')->where('is_active', true)],
        ]);

        $type = LocationType::from((string) $validated['type']);
        $code = isset($validated['code']) && trim((string) $validated['code']) !== ''
            ? strtoupper(trim((string) $validated['code']))
            : null;

        if ($type === LocationType::OFFICE && $code === null) {
            throw ValidationException::withMessages([
                'code' => ['Kode kantor wajib diisi.'],
            ]);
        }

        if ($type === LocationType::OUTLET && $code === null) {
            $code = $this->generateOutletCode();
        }

        $location = Location::query()->create([
            'code' => $code,
            'name' => trim((string) $validated['name']),
            'type' => $type,
            'address' => trim((string) $validated['address']),
            'latitude' => (float) $validated['latitude'],
            'longitude' => (float) $validated['longitude'],
            'radius_m' => (int) $validated['radius_m'],
            'timezone' => (string) $validated['timezone'],
            'work_days' => array_values(array_unique(array_map('intval', $validated['work_days']))),
            'default_shift_pattern_id' => $type === LocationType::OFFICE ? ($validated['default_shift_pattern_id'] ?? null) : null,
            'status' => LocationStatus::ACTIVE,
            'created_by' => $actor->id,
        ]);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'locations',
            recordId: $location->id,
            action: AuditAction::CREATE,
            newValues: $location->only(['code', 'name', 'type', 'radius_m', 'timezone', 'status']),
        );

        return response()->json(['location' => $location], 201);
    }

    public function updateLocation(Request $request, Location $location): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'code' => ['nullable', 'string', 'max:50', Rule::unique('locations', 'code')->ignore($location->id)],
            'name' => ['sometimes', 'string', 'max:150'],
            'address' => ['sometimes', 'string', 'max:1000'],
            'latitude' => ['sometimes', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'numeric', 'between:-180,180'],
            'radius_m' => ['sometimes', 'integer', 'min:10', 'max:2000'],
            'timezone' => ['sometimes', 'string', Rule::in(['Asia/Jakarta', 'Asia/Makassar'])],
            'work_days' => ['sometimes', 'array', 'min:1'],
            'work_days.*' => ['integer', 'between:1,7'],
            'status' => ['sometimes', Rule::enum(LocationStatus::class)],
            'default_shift_pattern_id' => ['sometimes', 'nullable', 'integer', Rule::exists('shift_patterns', 'id')->where('is_active', true)],
        ]);

        $location = DB::transaction(function () use ($location, $validated, $actor): Location {
            $locked = Location::query()->whereKey($location->id)->lockForUpdate()->firstOrFail();

            if (isset($validated['status']) && $validated['status'] === LocationStatus::INACTIVE->value && $locked->type === LocationType::OFFICE) {
                $hasActiveUsers = User::query()
                    ->where('office_location_id', $locked->id)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->count() > 0;

                if ($hasActiveUsers) {
                    throw ValidationException::withMessages([
                        'status' => ['Tidak dapat menonaktifkan kantor yang masih memiliki karyawan aktif.'],
                    ]);
                }
            }

            $old = $locked->only(['code', 'name', 'latitude', 'longitude', 'radius_m', 'timezone', 'status', 'default_shift_pattern_id']);
            if (array_key_exists('code', $validated)) {
                $trimmedCode = trim((string) ($validated['code'] ?? ''));
                if ($locked->type === LocationType::OFFICE && $trimmedCode === '') {
                    throw ValidationException::withMessages(['code' => ['Kode kantor wajib diisi.']]);
                }
                $validated['code'] = $trimmedCode !== '' ? strtoupper($trimmedCode) : null;
            }
            $prospectiveStatus = $validated['status'] ?? $locked->status->value;
            if ($locked->type === LocationType::OUTLET && $prospectiveStatus === LocationStatus::ACTIVE->value) {
                if (array_key_exists('code', $validated) && $validated['code'] === null) {
                    $validated['code'] = $locked->code ?? $this->generateOutletCode();
                } elseif (! array_key_exists('code', $validated) && $locked->code === null) {
                    $validated['code'] = $this->generateOutletCode();
                }
            }
            if (isset($validated['work_days'])) {
                $validated['work_days'] = array_values(array_unique(array_map('intval', $validated['work_days'])));
            }

            $locked->update($validated);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'locations',
                recordId: $locked->id,
                action: AuditAction::UPDATE,
                oldValues: $old,
                newValues: $locked->only(['code', 'name', 'latitude', 'longitude', 'radius_m', 'timezone', 'status']),
            );

            return $locked;
        });

        return response()->json(['location' => $location->fresh()]);
    }

    public function importOutletsCsv(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:500'],
            'rows.*.code' => ['required', 'string', 'max:50'],
            'rows.*.name' => ['required', 'string', 'max:150'],
            'rows.*.address' => ['required', 'string', 'max:1000'],
            'rows.*.latitude' => ['required', 'numeric', 'between:-90,90'],
            'rows.*.longitude' => ['required', 'numeric', 'between:-180,180'],
            'rows.*.radius_m' => ['nullable', 'integer', 'min:10', 'max:2000'],
            'rows.*.timezone' => ['required', 'string', Rule::in(['Asia/Jakarta', 'Asia/Makassar'])],
        ]);

        foreach ($validated['rows'] as $idx => $row) {
            foreach (['code', 'name', 'address'] as $field) {
                $val = (string) $row[$field];
                if ($this->csvSanitizer->hasFormulaPrefix($val)) {
                    throw ValidationException::withMessages([
                        'rows' => ['Karakter formula berbahaya terdeteksi pada baris '.($idx + 1)." ({$field}): {$val}"],
                    ]);
                }
            }
        }

        $imported = 0;

        DB::transaction(function () use ($validated, $actor, &$imported): void {
            $normalizedCodes = [];
            foreach ($validated['rows'] as $row) {
                $normalizedCodes[] = strtoupper(trim((string) $row['code']));
            }

            $duplicates = array_keys(array_filter(
                array_count_values($normalizedCodes),
                fn (int $count): bool => $count > 1,
            ));

            if ($duplicates !== []) {
                throw ValidationException::withMessages([
                    'rows' => ['Kode outlet duplikat dalam satu batch: '.implode(', ', $duplicates).'.'],
                ]);
            }

            $locationsByCode = Location::query()
                ->whereIn('code', array_values(array_unique($normalizedCodes)))
                ->get()
                ->keyBy(fn (Location $loc): string => strtoupper((string) $loc->code));

            foreach ($validated['rows'] as $row) {
                $code = strtoupper(trim((string) $row['code']));
                /** @var Location|null $existing */
                $existing = $locationsByCode->get($code);

                if ($existing !== null && $existing->type !== LocationType::OUTLET) {
                    throw ValidationException::withMessages([
                        'rows' => ["Kode {$code} sudah dipakai oleh lokasi kantor."],
                    ]);
                }

                $payload = [
                    'name' => trim((string) $row['name']),
                    'type' => LocationType::OUTLET,
                    'address' => trim((string) $row['address']),
                    'latitude' => (float) $row['latitude'],
                    'longitude' => (float) $row['longitude'],
                    'radius_m' => (int) ($row['radius_m'] ?? 100),
                    'timezone' => (string) ($row['timezone'] ?? 'Asia/Jakarta'),
                    'work_days' => [1, 2, 3, 4, 5, 6],
                    'status' => LocationStatus::ACTIVE,
                ];

                if ($existing !== null) {
                    $existing->update($payload);
                    $recordId = $existing->id;
                } else {
                    $created = Location::query()->create(array_merge($payload, [
                        'code' => $code,
                        'created_by' => $actor->id,
                    ]));
                    $locationsByCode->put($code, $created);
                    $recordId = $created->id;
                }
                $this->audit->log(
                    actorId: $actor->id,
                    entity: 'locations',
                    recordId: $recordId,
                    action: AuditAction::BULK_IMPORT,
                    newValues: ['code' => $code, 'name' => $payload['name'], 'type' => LocationType::OUTLET->value],
                    reason: 'Impor CSV Daftar Outlet',
                );
                $imported++;
            }
        });

        return response()->json(['imported_count' => $imported]);
    }

    public function verifyNooOutlet(Request $request, Location $location): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($location->created_by !== null && $location->created_by === $actor->id) {
            abort(403, 'Dilarang memverifikasi Toko Baru yang Anda ajukan sendiri.');
        }

        if ($location->type !== LocationType::OUTLET) {
            abort(422, 'Lokasi bukan tipe OUTLET.');
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in([LocationStatus::ACTIVE->value, LocationStatus::INACTIVE->value])],
            'code' => ['nullable', 'string', 'max:50', Rule::unique('locations', 'code')->ignore($location->id)],
            'radius_m' => ['nullable', 'integer', 'min:10', 'max:2000'],
            'timezone' => ['nullable', 'string', Rule::in(['Asia/Jakarta', 'Asia/Makassar', 'Asia/Jayapura'])],
            'reject_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $newStatus = LocationStatus::from((string) $validated['status']);
        $rejectReason = trim((string) ($validated['reject_reason'] ?? ''));
        if ($newStatus === LocationStatus::INACTIVE && $rejectReason === '') {
            throw ValidationException::withMessages([
                'reject_reason' => ['Alasan penolakan wajib diisi saat menolak Toko Baru.'],
            ]);
        }

        $codeInput = isset($validated['code']) && trim((string) $validated['code']) !== ''
            ? strtoupper(trim((string) $validated['code']))
            : null;

        $updatedLocation = DB::transaction(function () use ($location, $actor, $newStatus, $rejectReason, $codeInput, $validated): Location {
            $locked = Location::query()
                ->with('creator')
                ->whereKey($location->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== LocationStatus::PENDING_VERIFICATION) {
                throw ValidationException::withMessages([
                    'location' => ['Hanya Toko Baru berstatus PENDING_VERIFICATION yang dapat diverifikasi.'],
                ]);
            }

            $old = ['status' => $locked->status->value, 'code' => $locked->code];

            $resolvedCode = $codeInput ?? $locked->code;
            if ($newStatus === LocationStatus::ACTIVE && $resolvedCode === null) {
                $resolvedCode = $this->generateOutletCode();
            }

            $locked->update([
                'status' => $newStatus,
                'code' => $resolvedCode,
                'radius_m' => (int) ($validated['radius_m'] ?? $locked->radius_m),
                'timezone' => (string) ($validated['timezone'] ?? $locked->timezone),
                'reject_reason' => $newStatus === LocationStatus::INACTIVE ? $rejectReason : null,
            ]);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'locations',
                recordId: $locked->id,
                action: AuditAction::UPDATE,
                oldValues: $old,
                newValues: ['status' => $locked->status->value, 'code' => $locked->code, 'timezone' => $locked->timezone],
                reason: $locked->reject_reason,
            );

            return $locked->fresh('creator');
        });

        if ($updatedLocation->creator !== null && $updatedLocation->creator->id !== $actor->id) {
            $updatedLocation->creator->notify(new StatusChangedNotification(
                title: $newStatus === LocationStatus::ACTIVE ? 'Toko Baru disetujui' : 'Toko Baru ditolak',
                message: $newStatus === LocationStatus::ACTIVE
                    ? "Pengajuan toko {$updatedLocation->name} kini ACTIVE dan bisa dikunjungi."
                    : "Pengajuan toko {$updatedLocation->name} ditolak: ".trim((string) $updatedLocation->reject_reason),
                url: '/attendance/sales',
            ));
        }

        return response()->json(['location' => $updatedLocation->unsetRelation('creator')]);
    }

    private function generateOutletCode(): string
    {
        do {
            $candidate = 'OUT-'.strtoupper(Str::random(5));
        } while (Location::query()->where('code', $candidate)->exists());

        return $candidate;
    }

    public function deactivateLocation(Request $request, Location $location): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $location = DB::transaction(function () use ($location, $actor): Location {
            $locked = Location::query()->whereKey($location->id)->lockForUpdate()->firstOrFail();

            if ($locked->type === LocationType::OFFICE) {
                $hasActiveUsers = User::query()
                    ->where('office_location_id', $locked->id)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->count() > 0;

                if ($hasActiveUsers) {
                    throw ValidationException::withMessages([
                        'location' => ['Tidak dapat menonaktifkan kantor yang masih memiliki karyawan aktif.'],
                    ]);
                }
            }

            $old = ['status' => $locked->status->value];
            $locked->update(['status' => LocationStatus::INACTIVE]);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'locations',
                recordId: $locked->id,
                action: AuditAction::SOFT_DELETE,
                oldValues: $old,
                newValues: ['status' => LocationStatus::INACTIVE->value],
            );

            return $locked;
        });

        return response()->json(['location' => $location->fresh()]);
    }

    public function destroyLocation(Request $request, Location $location): JsonResponse|RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        try {
            DB::transaction(function () use ($location, $actor): void {
                $locked = Location::query()->whereKey($location->id)->lockForUpdate()->firstOrFail();

                if ($locked->status === LocationStatus::ACTIVE) {
                    throw ValidationException::withMessages([
                        'location' => ['Nonaktifkan data terlebih dahulu sebelum menghapus permanen.'],
                    ]);
                }

                $inUse = SalesVisit::query()
                    ->where('outlet_location_id', $locked->id)
                    ->lockForUpdate()
                    ->exists()
                    || User::query()
                        ->where('office_location_id', $locked->id)
                        ->lockForUpdate()
                        ->exists()
                    || Holiday::query()
                        ->where('location_id', $locked->id)
                        ->lockForUpdate()
                        ->exists()
                    || AttendanceLog::query()
                        ->where('location_id', $locked->id)
                        ->lockForUpdate()
                        ->exists()
                    || AttendanceLog::query()
                        ->where('clock_out_location_id', $locked->id)
                        ->lockForUpdate()
                        ->exists();

                if ($inUse) {
                    throw ValidationException::withMessages([
                        'location' => ['Lokasi/toko sudah memiliki data kunjungan atau relasi terkait. Gunakan Nonaktifkan agar riwayat tetap terjaga.'],
                    ]);
                }

                $this->audit->log(
                    actorId: $actor->id,
                    entity: 'locations',
                    recordId: $locked->id,
                    action: AuditAction::DELETE,
                    oldValues: $locked->only(['code', 'name', 'type', 'status']),
                    reason: 'Hapus lokasi/toko tanpa relasi',
                );

                $locked->delete();
            });
        } catch (QueryException $exception) {
            report($exception);

            throw ValidationException::withMessages([
                'location' => ['Lokasi/toko gagal dihapus karena masih terkait data lain. Gunakan Nonaktifkan agar riwayat tetap terjaga.'],
            ]);
        }

        $message = 'Lokasi berhasil dihapus.';

        return $request->expectsJson()
            ? response()->json(['message' => $message])
            : back()->with('success', $message);
    }
}
