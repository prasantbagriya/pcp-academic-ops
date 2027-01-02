<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditTrail;
use App\Models\Batch;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Services\AdminActionOtpService;
use App\Support\ListPagination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class BatchController extends Controller
{
    public function __construct(
        private readonly AdminActionOtpService $actionOtpService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;
        if ($wingCampusIds !== null && $requestedCampusId !== null && $requestedCampusId > 0 && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin access is restricted to your assigned wing(s).',
            ], 403);
        }
        $campusIdsFilter = ($requestedCampusId !== null && $requestedCampusId > 0) ? [$requestedCampusId] : $wingCampusIds;
        $divisionId = $request->filled('ocs_division_id') ? (int) $request->query('ocs_division_id') : null;
        $search = strtolower(trim((string) $request->query('search', '')));

        $batches = Batch::query()
            ->with(['campus:id,code,name', 'ocsDivision:id,campus_id,code,name,stream'])
            ->when($campusIdsFilter !== null, fn ($q) => $q->whereIn('campus_id', $campusIdsFilter))
            ->when($divisionId !== null && $divisionId > 0, fn ($q) => $q->where('ocs_division_id', $divisionId))
            ->orderByDesc('is_active')
            ->orderBy('short_class_label')
            ->orderBy('name')
            ->get()
            ->filter(function (Batch $b) use ($search): bool {
                if ($search === '') {
                    return true;
                }
                $haystack = strtolower(implode(' ', array_filter([
                    $b->name,
                    $b->code,
                    $b->short_class_label,
                    $b->campus?->code ?? '',
                    $b->ocsDivision?->name ?? '',
                ])));

                return str_contains($haystack, $search);
            })
            ->values();

        $slotCounts = OcsSlot::query()
            ->whereNotNull('batch_id')
            ->selectRaw('batch_id, COUNT(*) as cnt')
            ->groupBy('batch_id')
            ->pluck('cnt', 'batch_id');

        $serialized = $batches->map(fn (Batch $b): array => [
            'id' => $b->id,
            'campus_id' => $b->campus_id,
            'campus_code' => $b->campus?->code,
            'campus_name' => $b->campus?->name,
            'ocs_division_id' => $b->ocs_division_id,
            'ocs_division_code' => $b->ocsDivision?->code,
            'ocs_division_name' => $b->ocsDivision?->name,
            'code' => $b->code,
            'name' => $b->name,
            'short_class_label' => $b->short_class_label,
            'coordinator_name' => $b->coordinator_name,
            'coordinator_phone' => $b->coordinator_phone,
            'is_active' => (bool) $b->is_active,
            'slots_count' => (int) ($slotCounts[$b->id] ?? 0),
        ])->values()->all();

        $paginated = ListPagination::slice($serialized, $request, 20);

        return response()->json([
            'success' => true,
            'data' => [
                'batches' => $paginated['items'],
                'meta' => $paginated['meta'],
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'ocs_division_id' => ['required', 'integer', 'exists:ocs_divisions,id'],
            'name' => ['required', 'string', 'max:128'],
            'short_class_label' => ['required', 'string', 'max:64'],
            'coordinator_name' => ['nullable', 'string', 'max:120'],
            'coordinator_phone' => ['nullable', 'string', 'max:32'],
            'code' => ['nullable', 'string', 'max:64'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $division = OcsDivision::query()->findOrFail((int) $validated['ocs_division_id']);
        $campusId = isset($validated['campus_id']) ? (int) $validated['campus_id'] : $division->campus_id;
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && (! in_array($campusId, $wingCampusIds, true) || ! in_array((int) $division->campus_id, $wingCampusIds, true))) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can manage batches only for their assigned wing(s).',
            ], 403);
        }
        if ($division->campus_id !== $campusId) {
            return response()->json([
                'success' => false,
                'message' => 'Selected OCS Division does not belong to the chosen Campus.',
            ], 422);
        }

        $name = trim($validated['name']);
        $shortLabel = trim($validated['short_class_label']);
        $code = $this->generateUniqueCode(
            $campusId,
            isset($validated['code']) && trim($validated['code']) !== '' ? $validated['code'] : $name,
        );

        $batch = DB::transaction(function () use ($request, $campusId, $division, $code, $name, $shortLabel, $validated): Batch {
            $batch = Batch::query()->create([
                'campus_id' => $campusId,
                'ocs_division_id' => $division->id,
                'code' => $code,
                'name' => $name,
                'short_class_label' => $shortLabel,
                'coordinator_name' => isset($validated['coordinator_name']) && trim((string) $validated['coordinator_name']) !== '' ? trim((string) $validated['coordinator_name']) : null,
                'coordinator_phone' => isset($validated['coordinator_phone']) && trim((string) $validated['coordinator_phone']) !== '' ? trim((string) $validated['coordinator_phone']) : null,
                'is_active' => (bool) ($validated['is_active'] ?? true),
            ]);

            AuditTrail::query()->create([
                'actor_user_id' => $request->user()->id,
                'entity_type' => 'Batch',
                'entity_id' => $batch->id,
                'action' => 'CREATE_BATCH',
                'new_values' => $batch->toArray(),
                'created_at' => now(),
            ]);

            return $batch;
        });

        return response()->json([
            'success' => true,
            'message' => "Batch '{$batch->name}' created under {$division->name}.",
            'data' => [
                'batch' => $batch->load(['campus:id,code,name', 'ocsDivision:id,campus_id,code,name,stream']),
            ],
        ], 201);
    }

    public function update(Request $request, Batch $batch): JsonResponse
    {
        $validated = $request->validate([
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'ocs_division_id' => ['sometimes', 'required', 'integer', 'exists:ocs_divisions,id'],
            'name' => ['sometimes', 'required', 'string', 'max:128'],
            'short_class_label' => ['sometimes', 'required', 'string', 'max:64'],
            'coordinator_name' => ['nullable', 'string', 'max:120'],
            'coordinator_phone' => ['nullable', 'string', 'max:32'],
            'code' => [
                'sometimes',
                'required',
                'string',
                'max:64',
                Rule::unique('batches', 'code')
                    ->where('campus_id', $request->filled('campus_id') ? (int) $request->input('campus_id') : $batch->campus_id)
                    ->ignore($batch->id),
            ],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $divisionId = isset($validated['ocs_division_id'])
            ? (int) $validated['ocs_division_id']
            : $batch->ocs_division_id;
        $division = $divisionId ? OcsDivision::query()->findOrFail($divisionId) : null;
        $campusId = isset($validated['campus_id'])
            ? (int) $validated['campus_id']
            : ($division?->campus_id ?? $batch->campus_id);

        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && (! in_array((int) $batch->campus_id, $wingCampusIds, true) || ! in_array($campusId, $wingCampusIds, true))) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can modify batches only within their assigned wing(s).',
            ], 403);
        }

        if ($division !== null && $division->campus_id !== $campusId) {
            return response()->json([
                'success' => false,
                'message' => 'Selected OCS Division does not belong to the chosen Campus.',
            ], 422);
        }

        if ((bool) $batch->is_active && array_key_exists('is_active', $validated) && ! (bool) $validated['is_active']) {
            $otpError = $this->actionOtpService->verifyRequest($request, $request->user(), 'DEACTIVATE', 'BATCH', $batch->id);
            if ($otpError !== null) {
                return $otpError;
            }
        }

        $oldValues = $batch->toArray();

        DB::transaction(function () use ($request, $batch, $validated, $campusId, $divisionId, $oldValues): void {
            $batch->update([
                'campus_id' => $campusId,
                'ocs_division_id' => $divisionId,
                'code' => isset($validated['code']) ? strtoupper(trim($validated['code'])) : $batch->code,
                'name' => isset($validated['name']) ? trim($validated['name']) : $batch->name,
                'short_class_label' => isset($validated['short_class_label']) ? trim($validated['short_class_label']) : $batch->short_class_label,
                'coordinator_name' => array_key_exists('coordinator_name', $validated)
                    ? (trim((string) ($validated['coordinator_name'] ?? '')) !== '' ? trim((string) $validated['coordinator_name']) : null)
                    : $batch->coordinator_name,
                'coordinator_phone' => array_key_exists('coordinator_phone', $validated)
                    ? (trim((string) ($validated['coordinator_phone'] ?? '')) !== '' ? trim((string) $validated['coordinator_phone']) : null)
                    : $batch->coordinator_phone,
                'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : $batch->is_active,
            ]);

            // Propagate batch label updates to active slots and DPR tasks tied to this batch
            OcsSlot::query()
                ->where('batch_id', $batch->id)
                ->update([
                    'batch_display' => $batch->name,
                    'short_class_label' => $batch->short_class_label,
                ]);
            \App\Models\FacultyDprTask::query()
                ->where('batch_id', $batch->id)
                ->update([
                    'batch_display' => $batch->name,
                    'short_class_label' => $batch->short_class_label,
                ]);

            AuditTrail::query()->create([
                'actor_user_id' => $request->user()->id,
                'entity_type' => 'Batch',
                'entity_id' => $batch->id,
                'action' => 'UPDATE_BATCH',
                'old_values' => $oldValues,
                'new_values' => $batch->fresh()->toArray(),
                'created_at' => now(),
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => "Batch '{$batch->name}' updated.",
            'data' => [
                'batch' => $batch->fresh(['campus:id,code,name', 'ocsDivision:id,campus_id,code,name,stream']),
            ],
        ]);
    }

    public function destroy(Request $request, Batch $batch): JsonResponse
    {
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && ! in_array((int) $batch->campus_id, $wingCampusIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can remove batches only within their assigned wing(s).',
            ], 403);
        }

        $otpError = $this->actionOtpService->verifyRequest($request, $request->user(), 'DELETE', 'BATCH', $batch->id);
        if ($otpError !== null) {
            return $otpError;
        }

        $usedCount = OcsSlot::query()->where('batch_id', $batch->id)->count()
            + \App\Models\FacultyDprTask::query()->where('batch_id', $batch->id)->count()
            + (\Illuminate\Support\Facades\Schema::hasTable('dsp_plans') && \Illuminate\Support\Facades\Schema::hasColumn('dsp_plans', 'batch_id')
                ? \App\Models\DspPlan::query()->where('batch_id', $batch->id)->count()
                : 0);
        if ($usedCount > 0) {
            $oldValues = $batch->toArray();
            $batch->update(['is_active' => false]);

            AuditTrail::query()->create([
                'actor_user_id' => $request->user()->id,
                'entity_type' => 'Batch',
                'entity_id' => $batch->id,
                'action' => 'ARCHIVE_BATCH',
                'old_values' => $oldValues,
                'new_values' => ['is_active' => false],
                'created_at' => now(),
            ]);

            return response()->json([
                'success' => true,
                'archived' => true,
                'message' => "Batch '{$batch->name}' is linked to {$usedCount} slot(s), so it was archived instead of deleted.",
            ]);
        }

        $oldValues = $batch->toArray();
        $batchId = $batch->id;
        $batchName = $batch->name;
        $batch->delete();

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()->id,
            'entity_type' => 'Batch',
            'entity_id' => $batchId,
            'action' => 'DELETE_BATCH',
            'old_values' => $oldValues,
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'archived' => false,
            'message' => "Batch '{$batchName}' deleted.",
        ]);
    }

    private function generateUniqueCode(int $campusId, string $seed): string
    {
        $base = strtoupper(substr(preg_replace('/[^A-Za-z0-9\-]+/', '_', trim($seed)) ?: 'BATCH', 0, 56));
        $candidate = $base;
        $suffix = 1;
        while (Batch::query()->where('campus_id', $campusId)->where('code', $candidate)->exists()) {
            $candidate = substr($base, 0, 52)."_{$suffix}";
            $suffix++;
        }

        return $candidate;
    }
}
