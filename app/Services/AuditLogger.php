<?php

namespace App\Services;

use App\Enums\AuditAction;
use App\Models\AuditLog;
use Illuminate\Support\Facades\DB;

class AuditLogger
{
    /**
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    public function log(
        ?int $actorId,
        string $entity,
        int $recordId,
        AuditAction $action,
        ?array $oldValues = null,
        ?array $newValues = null,
        ?string $reason = null,
    ): AuditLog {
        $oldValues = $this->canonicalize(AuditLog::sanitizeValues($oldValues));
        $newValues = $this->canonicalize(AuditLog::sanitizeValues($newValues));
        $createdAt = now('UTC');
        $createdAtString = $createdAt->format('Y-m-d H:i:s');

        /** @var AuditLog $log */
        $log = DB::transaction(function () use ($actorId, $entity, $recordId, $action, $oldValues, $newValues, $reason, $createdAt, $createdAtString): AuditLog {
            // PRD Lampiran 1: the singleton row serialises prev_hash reads and inserts.
            // Its lock is held until the caller's business transaction commits.
            DB::table('audit_chain_state')->insertOrIgnore(['id' => 1, 'last_hash' => null]);
            $state = DB::table('audit_chain_state')->where('id', 1)->lockForUpdate()->first();
            $prevHash = $state?->last_hash !== null ? (string) $state->last_hash : null;

            if ($prevHash === null) {
                $prevHash = AuditLog::query()->latest('id')->value('row_hash');

                if ($prevHash !== null) {
                    DB::table('audit_chain_state')->where('id', 1)->update(['last_hash' => $prevHash]);
                }
            }

            $rowHash = $this->hashFor($actorId, $entity, $recordId, $action, $oldValues, $newValues, $reason, $createdAtString, $prevHash);

            $created = AuditLog::query()->create([
                'actor_id' => $actorId,
                'entity' => $entity,
                'record_id' => $recordId,
                'action' => $action,
                'old_values' => $oldValues,
                'new_values' => $newValues,
                'reason' => $reason,
                'prev_hash' => $prevHash,
                'row_hash' => $rowHash,
                'created_at' => $createdAt,
            ]);

            DB::table('audit_chain_state')->where('id', 1)->update(['last_hash' => $rowHash]);

            return $created;
        });

        return $log;
    }

    public function verifyHash(AuditLog $log): bool
    {
        if ($log->row_hash === null) {
            return false;
        }

        $expected = $this->hashFor(
            actorId: $log->actor_id,
            entity: $log->entity,
            recordId: $log->record_id,
            action: $log->action,
            oldValues: $this->canonicalize($log->old_values),
            newValues: $this->canonicalize($log->new_values),
            reason: $log->reason,
            createdAt: $log->created_at->format('Y-m-d H:i:s'),
            prevHash: $log->prev_hash,
        );

        return hash_equals($log->row_hash, $expected);
    }

    /**
     * Recursively sort associative arrays so MySQL JSON normalization and SQLite
     * decode produce byte-identical hashes.
     *
     * @param  array<int|string, mixed>|null  $values
     * @return array<int|string, mixed>|null
     */
    private function canonicalize(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }

        $canonical = [];

        foreach ($values as $key => $value) {
            $canonical[$key] = is_array($value)
                ? $this->canonicalize($value)
                : $value;
        }

        if (! array_is_list($canonical)) {
            ksort($canonical, SORT_STRING);
        }

        return $canonical;
    }

    /**
     * @param  array<int|string, mixed>|null  $oldValues
     * @param  array<int|string, mixed>|null  $newValues
     */
    private function hashFor(
        ?int $actorId,
        string $entity,
        int $recordId,
        AuditAction $action,
        ?array $oldValues,
        ?array $newValues,
        ?string $reason,
        string $createdAt,
        ?string $prevHash,
    ): string {
        return hash('sha256', json_encode([
            'actor_id' => $actorId,
            'entity' => $entity,
            'record_id' => $recordId,
            'action' => $action->value,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'reason' => $reason,
            'created_at' => $createdAt,
            'prev_hash' => $prevHash,
        ], JSON_THROW_ON_ERROR));
    }
}
