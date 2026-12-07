<?php

namespace App\Http\Controllers\Admin\MasterData;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Models\ActivityCategory;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ActivityCategoryController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function storeActivityCategory(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', 'unique:activity_categories,name'],
            'exempt_short_duration' => ['required', 'boolean'],
        ]);

        $category = ActivityCategory::query()->create([
            'name' => trim((string) $validated['name']),
            'exempt_short_duration' => (bool) $validated['exempt_short_duration'],
            'is_active' => true,
        ]);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'activity_categories',
            recordId: $category->id,
            action: AuditAction::CREATE,
            newValues: $category->only(['name', 'exempt_short_duration', 'is_active']),
        );

        return response()->json(['category' => $category], 201);
    }

    public function updateActivityCategory(Request $request, ActivityCategory $activityCategory): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:100', Rule::unique('activity_categories', 'name')->ignore($activityCategory->id)],
            'exempt_short_duration' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (isset($validated['name'])) {
            $validated['name'] = trim((string) $validated['name']);
        }

        $old = $activityCategory->only(['name', 'exempt_short_duration', 'is_active']);
        $activityCategory->update($validated);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'activity_categories',
            recordId: $activityCategory->id,
            action: AuditAction::UPDATE,
            oldValues: $old,
            newValues: $activityCategory->only(['name', 'exempt_short_duration', 'is_active']),
        );

        return response()->json(['category' => $activityCategory->fresh()]);
    }

    public function deactivateActivityCategory(Request $request, ActivityCategory $activityCategory): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $activityCategory->update(['is_active' => false]);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'activity_categories',
            recordId: $activityCategory->id,
            action: AuditAction::SOFT_DELETE,
            oldValues: ['is_active' => true],
            newValues: ['is_active' => false],
        );

        return response()->json(['category' => $activityCategory->fresh()]);
    }
}
