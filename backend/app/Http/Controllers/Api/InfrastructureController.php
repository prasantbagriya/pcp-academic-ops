<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditTrail;
use App\Models\Batch;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\Room;
use App\Models\User;
use App\Support\ListPagination;
use App\Support\RoomFloorResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class InfrastructureController extends Controller
{
    public function campusesIndex(Request $request): JsonResponse
    {
        $search = strtolower(trim((string) $request->query('search', '')));

        $divisionCounts = OcsDivision::query()->selectRaw('campus_id, COUNT(*) as cnt')->groupBy('campus_id')->pluck('cnt', 'campus_id');
        $buildingCounts = Building::query()->selectRaw('campus_id, COUNT(*) as cnt')->groupBy('campus_id')->pluck('cnt', 'campus_id');
        $roomCounts = Room::query()->selectRaw('campus_id, COUNT(*) as cnt')->groupBy('campus_id')->pluck('cnt', 'campus_id');
        $batchCounts = Batch::query()->selectRaw('campus_id, COUNT(*) as cnt')->groupBy('campus_id')->pluck('cnt', 'campus_id');

        $campuses = Campus::query()
            ->orderByDesc('is_active')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->filter(function (Campus $c) use ($search): bool {
                if ($search === '') {
                    return true;
                }

                return str_contains(
                    strtolower("{$c->code} {$c->name} {$c->short_name}"),
                    $search,
                );
            })
            ->map(fn (Campus $c): array => [
                'id' => $c->id,
                'code' => $c->code,
                'name' => $c->name,
                'short_name' => $c->short_name,
                'is_active' => (bool) $c->is_active,
                'sort_order' => (int) $c->sort_order,
                'divisions_count' => (int) ($divisionCounts[$c->id] ?? 0),
                'buildings_count' => (int) ($buildingCounts[$c->id] ?? 0),
                'rooms_count' => (int) ($roomCounts[$c->id] ?? 0),
                'batches_count' => (int) ($batchCounts[$c->id] ?? 0),
            ])
            ->values()
            ->all();

        $paginated = ListPagination::slice($campuses, $request, 20);

        return response()->json([
            'success' => true,
            'data' => [
                'campuses' => $paginated['items'],
                'meta' => $paginated['meta'],
            ],
        ]);
    }

    public function storeCampus(Request $request): JsonResponse
    {
        $request->merge(['code' => strtoupper(trim((string) $request->input('code', '')))]);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:16', Rule::unique('campuses', 'code')],
            'name' => ['required', 'string', 'max:120'],
            'short_name' => ['nullable', 'string', 'max:32'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $shortName = trim((string) ($validated['short_name'] ?? ''));
        if ($shortName === '') {
            $shortName = $validated['code'];
        }

        $campus = DB::transaction(function () use ($request, $validated, $shortName): Campus {
            $c = Campus::query()->create([
                'code' => $validated['code'],
                'name' => trim($validated['name']),
                'short_name' => $shortName,
                'is_active' => (bool) ($validated['is_active'] ?? true),
                'sort_order' => (int) ($validated['sort_order'] ?? 20),
            ]);

            $this->recordAudit($request->user()->id, 'Campus', $c->id, 'CREATE_CAMPUS', null, $c->toArray());

            return $c;
        });

        return response()->json([
            'success' => true,
            'message' => "Campus '{$campus->code}' created cleanly.",
            'data' => ['campus' => $campus],
        ], 201);
    }

    public function updateCampus(Request $request, Campus $campus): JsonResponse
    {
        if ($request->filled('code')) {
            $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);
        }

        $validated = $request->validate([
            'code' => ['sometimes', 'required', 'string', 'max:16', Rule::unique('campuses', 'code')->ignore($campus->id)],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'short_name' => ['sometimes', 'nullable', 'string', 'max:32'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $oldValues = $campus->toArray();
        $nextCode = $validated['code'] ?? $campus->code;
        $nextShort = array_key_exists('short_name', $validated)
            ? (trim((string) ($validated['short_name'] ?? '')) ?: $nextCode)
            : $campus->short_name;

        $campus->update([
            'code' => $nextCode,
            'name' => isset($validated['name']) ? trim($validated['name']) : $campus->name,
            'short_name' => $nextShort,
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : $campus->is_active,
            'sort_order' => array_key_exists('sort_order', $validated) ? (int) ($validated['sort_order'] ?? $campus->sort_order) : $campus->sort_order,
        ]);

        $this->recordAudit($request->user()->id, 'Campus', $campus->id, 'UPDATE_CAMPUS', $oldValues, $campus->fresh()->toArray());

        return response()->json([
            'success' => true,
            'message' => "Campus '{$campus->code}' updated.",
            'data' => ['campus' => $campus->fresh()],
        ]);
    }

    public function destroyCampus(Request $request, Campus $campus): JsonResponse
    {
        $linked = Building::query()->where('campus_id', $campus->id)->count()
            + OcsDivision::query()->where('campus_id', $campus->id)->count()
            + Batch::query()->where('campus_id', $campus->id)->count()
            + User::query()->where('campus_id', $campus->id)->count()
            + Faculty::query()->where('home_campus_id', $campus->id)->count()
            + OcsSlot::query()->where(fn ($q) => $q->where('campus_id', $campus->id)->orWhere('execution_campus_id', $campus->id))->count()
            + FacultyDprTask::query()->where(fn ($q) => $q->where('campus_id', $campus->id)->orWhere('execution_campus_id', $campus->id))->count();

        if ($linked > 0) {
            $oldValues = $campus->toArray();
            $campus->update(['is_active' => false]);
            $this->recordAudit($request->user()->id, 'Campus', $campus->id, 'ARCHIVE_CAMPUS', $oldValues, ['is_active' => false]);

            return response()->json([
                'success' => true,
                'archived' => true,
                'message' => "Campus '{$campus->code}' has {$linked} linked record(s), so it was deactivated instead of deleted. All past data remains saved.",
            ]);
        }

        $oldValues = $campus->toArray();
        $code = $campus->code;
        $campusId = $campus->id;
        $campus->delete();

        $this->recordAudit($request->user()->id, 'Campus', $campusId, 'DELETE_CAMPUS', $oldValues, null);

        return response()->json([
            'success' => true,
            'archived' => false,
            'message' => "Campus '{$code}' removed cleanly.",
        ]);
    }

    public function divisionsIndex(Request $request): JsonResponse
    {
        $campusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;
        $search = strtolower(trim((string) $request->query('search', '')));

        $batchCounts = Batch::query()->whereNotNull('ocs_division_id')->selectRaw('ocs_division_id, COUNT(*) as cnt')->groupBy('ocs_division_id')->pluck('cnt', 'ocs_division_id');
        $slotCounts = OcsSlot::query()->selectRaw('ocs_division_id, COUNT(*) as cnt')->groupBy('ocs_division_id')->pluck('cnt', 'ocs_division_id');

        $divisions = OcsDivision::query()
            ->with('campus:id,code,name')
            ->when($campusId !== null && $campusId > 0, fn ($q) => $q->where('campus_id', $campusId))
            ->orderByDesc('is_active')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->filter(function (OcsDivision $d) use ($search): bool {
                if ($search === '') {
                    return true;
                }

                return str_contains(
                    strtolower("{$d->code} {$d->name} {$d->stream} {$d->campus?->code} {$d->campus?->name}"),
                    $search,
                );
            })
            ->map(fn (OcsDivision $d): array => [
                'id' => $d->id,
                'campus_id' => $d->campus_id,
                'campus_code' => $d->campus?->code,
                'campus_name' => $d->campus?->name,
                'code' => $d->code,
                'name' => $d->name,
                'stream' => $d->stream,
                'is_active' => (bool) ($d->is_active ?? true),
                'sort_order' => (int) $d->sort_order,
                'batches_count' => (int) ($batchCounts[$d->id] ?? 0),
                'slots_count' => (int) ($slotCounts[$d->id] ?? 0),
            ])
            ->values()
            ->all();

        $paginated = ListPagination::slice($divisions, $request, 20);

        return response()->json([
            'success' => true,
            'data' => [
                'divisions' => $paginated['items'],
                'meta' => $paginated['meta'],
            ],
        ]);
    }

    public function storeDivision(Request $request): JsonResponse
    {
        $request->merge([
            'code' => strtoupper(trim((string) $request->input('code', ''))),
            'stream' => strtoupper(trim((string) $request->input('stream', 'MIXED'))),
        ]);

        $validated = $request->validate([
            'campus_id' => ['required', 'integer', 'exists:campuses,id'],
            'code' => ['required', 'string', 'max:32', Rule::unique('ocs_divisions', 'code')],
            'name' => ['required', 'string', 'max:120'],
            'stream' => ['required', Rule::in(['NEET', 'JEE', 'PRE_FDN', 'MIXED', 'ALL'])],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $division = DB::transaction(function () use ($request, $validated): OcsDivision {
            $d = OcsDivision::query()->create([
                'campus_id' => (int) $validated['campus_id'],
                'code' => $validated['code'],
                'name' => trim($validated['name']),
                'stream' => $validated['stream'],
                'is_active' => (bool) ($validated['is_active'] ?? true),
                'sort_order' => (int) ($validated['sort_order'] ?? 20),
            ]);

            $this->recordAudit($request->user()->id, 'OcsDivision', $d->id, 'CREATE_DIVISION', null, $d->toArray());

            return $d;
        });

        return response()->json([
            'success' => true,
            'message' => "OCS Division '{$division->name}' created cleanly.",
            'data' => ['division' => $division->load('campus:id,code,name')],
        ], 201);
    }

    public function updateDivision(Request $request, OcsDivision $ocsDivision): JsonResponse
    {
        if ($request->filled('code')) {
            $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);
        }
        if ($request->filled('stream')) {
            $request->merge(['stream' => strtoupper(trim((string) $request->input('stream')))]);
        }

        $validated = $request->validate([
            'campus_id' => ['sometimes', 'required', 'integer', 'exists:campuses,id'],
            'code' => ['sometimes', 'required', 'string', 'max:32', Rule::unique('ocs_divisions', 'code')->ignore($ocsDivision->id)],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'stream' => ['sometimes', 'required', Rule::in(['NEET', 'JEE', 'PRE_FDN', 'MIXED', 'ALL'])],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $nextCampusId = isset($validated['campus_id']) ? (int) $validated['campus_id'] : $ocsDivision->campus_id;
        if ($nextCampusId !== $ocsDivision->campus_id) {
            $linkedCount = Batch::query()->where('ocs_division_id', $ocsDivision->id)->count()
                + OcsSlot::query()->where('ocs_division_id', $ocsDivision->id)->count();
            if ($linkedCount > 0) {
                return response()->json([
                    'success' => false,
                    'message' => "Cannot switch Campus while {$linkedCount} batch(es)/slot(s) already belong to '{$ocsDivision->code}'.",
                ], 422);
            }
        }

        $oldValues = $ocsDivision->toArray();
        $ocsDivision->update([
            'campus_id' => $nextCampusId,
            'code' => $validated['code'] ?? $ocsDivision->code,
            'name' => isset($validated['name']) ? trim($validated['name']) : $ocsDivision->name,
            'stream' => $validated['stream'] ?? $ocsDivision->stream,
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : ($ocsDivision->is_active ?? true),
            'sort_order' => array_key_exists('sort_order', $validated) ? (int) ($validated['sort_order'] ?? $ocsDivision->sort_order) : $ocsDivision->sort_order,
        ]);

        $this->recordAudit($request->user()->id, 'OcsDivision', $ocsDivision->id, 'UPDATE_DIVISION', $oldValues, $ocsDivision->fresh()->toArray());

        return response()->json([
            'success' => true,
            'message' => "OCS Division '{$ocsDivision->name}' updated.",
            'data' => ['division' => $ocsDivision->fresh('campus:id,code,name')],
        ]);
    }

    public function destroyDivision(Request $request, OcsDivision $ocsDivision): JsonResponse
    {
        $batchesCount = Batch::query()->where('ocs_division_id', $ocsDivision->id)->count();
        $slotsCount = OcsSlot::query()->where('ocs_division_id', $ocsDivision->id)->count();
        if (($batchesCount + $slotsCount) > 0) {
            $oldValues = $ocsDivision->toArray();
            $ocsDivision->update(['is_active' => false]);
            $this->recordAudit($request->user()->id, 'OcsDivision', $ocsDivision->id, 'ARCHIVE_DIVISION', $oldValues, ['is_active' => false]);

            return response()->json([
                'success' => true,
                'archived' => true,
                'message' => "OCS Division '{$ocsDivision->code}' has {$batchesCount} batch(es) and {$slotsCount} slot(s), so it was deactivated while keeping all past data saved.",
            ]);
        }

        $oldValues = $ocsDivision->toArray();
        $code = $ocsDivision->code;
        $divId = $ocsDivision->id;
        $ocsDivision->delete();

        $this->recordAudit($request->user()->id, 'OcsDivision', $divId, 'DELETE_DIVISION', $oldValues, null);

        return response()->json([
            'success' => true,
            'archived' => false,
            'message' => "OCS Division '{$code}' removed cleanly.",
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    private function recordAudit(int $actorUserId, string $entityType, int $entityId, string $action, ?array $oldValues, ?array $newValues): void
    {
        AuditTrail::query()->create([
            'actor_user_id' => $actorUserId,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'action' => $action,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'created_at' => now(),
        ]);
    }

    public function buildingsIndex(Request $request): JsonResponse
    {
        $campusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;
        $search = strtolower(trim((string) $request->query('search', '')));

        $roomCounts = Room::query()
            ->selectRaw('building_id, COUNT(*) as cnt')
            ->groupBy('building_id')
            ->pluck('cnt', 'building_id');

        $buildings = Building::query()
            ->with('campus:id,code,name')
            ->when($campusId !== null && $campusId > 0, fn ($q) => $q->where('campus_id', $campusId))
            ->orderByDesc('is_active')
            ->orderBy('campus_id')
            ->orderBy('sort_order')
            ->orderBy('code')
            ->get()
            ->filter(function (Building $b) use ($search): bool {
                if ($search === '') {
                    return true;
                }

                return str_contains(
                    strtolower("{$b->code} {$b->name} {$b->stream} {$b->campus?->code} {$b->campus?->name}"),
                    $search,
                );
            })
            ->map(fn (Building $b): array => [
                'id' => $b->id,
                'campus_id' => $b->campus_id,
                'campus_code' => $b->campus?->code,
                'campus_name' => $b->campus?->name,
                'code' => $b->code,
                'name' => $b->name,
                'stream' => $b->stream,
                'is_active' => (bool) ($b->is_active ?? true),
                'sort_order' => $b->sort_order,
                'rooms_count' => (int) ($roomCounts[$b->id] ?? 0),
            ])
            ->values()
            ->all();

        $paginated = ListPagination::slice($buildings, $request, 20);

        return response()->json([
            'success' => true,
            'data' => [
                'buildings' => $paginated['items'],
                'meta' => $paginated['meta'],
            ],
        ]);
    }

    public function storeBuilding(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'campus_id' => ['required', 'integer', 'exists:campuses,id'],
            'code' => [
                'required',
                'string',
                'max:32',
                Rule::unique('buildings', 'code')->where('campus_id', (int) $request->input('campus_id')),
            ],
            'name' => ['required', 'string', 'max:120'],
            'stream' => ['required', Rule::in(['NEET', 'JEE', 'MIXED', 'ALL'])],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $building = DB::transaction(function () use ($request, $validated): Building {
            $b = Building::query()->create([
                'campus_id' => (int) $validated['campus_id'],
                'code' => strtoupper(trim($validated['code'])),
                'name' => trim($validated['name']),
                'stream' => strtoupper(trim($validated['stream'])),
                'is_active' => (bool) ($validated['is_active'] ?? true),
                'sort_order' => (int) ($validated['sort_order'] ?? 50),
            ]);

            AuditTrail::query()->create([
                'actor_user_id' => $request->user()->id,
                'entity_type' => 'Building',
                'entity_id' => $b->id,
                'action' => 'CREATE_BUILDING',
                'new_values' => $b->toArray(),
                'created_at' => now(),
            ]);

            return $b;
        });

        return response()->json([
            'success' => true,
            'message' => "Building '{$building->code} — {$building->name}' created cleanly.",
            'data' => ['building' => $building->load('campus:id,code,name')],
        ], 201);
    }

    public function updateBuilding(Request $request, Building $building): JsonResponse
    {
        $nextCampusId = (int) ($request->input('campus_id', $building->campus_id));

        $validated = $request->validate([
            'campus_id' => ['sometimes', 'required', 'integer', 'exists:campuses,id'],
            'code' => [
                'sometimes',
                'required',
                'string',
                'max:32',
                Rule::unique('buildings', 'code')->where('campus_id', $nextCampusId)->ignore($building->id),
            ],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'stream' => ['sometimes', 'required', Rule::in(['NEET', 'JEE', 'MIXED', 'ALL'])],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $oldValues = $building->toArray();

        $building->update([
            'campus_id' => $nextCampusId,
            'code' => isset($validated['code']) ? strtoupper(trim($validated['code'])) : $building->code,
            'name' => isset($validated['name']) ? trim($validated['name']) : $building->name,
            'stream' => isset($validated['stream']) ? strtoupper(trim($validated['stream'])) : $building->stream,
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : ($building->is_active ?? true),
            'sort_order' => array_key_exists('sort_order', $validated) ? (int) ($validated['sort_order'] ?? 0) : $building->sort_order,
        ]);

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()->id,
            'entity_type' => 'Building',
            'entity_id' => $building->id,
            'action' => 'UPDATE_BUILDING',
            'old_values' => $oldValues,
            'new_values' => $building->fresh()->toArray(),
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => "Building '{$building->code}' updated.",
            'data' => ['building' => $building->fresh('campus:id,code,name')],
        ]);
    }

    public function destroyBuilding(Request $request, Building $building): JsonResponse
    {
        $linkedCount = Room::query()->where('building_id', $building->id)->count()
            + OcsSlot::query()->where('building_id', $building->id)->count()
            + FacultyDprTask::query()->where('building_id', $building->id)->count()
            + User::query()->where('assigned_building_id', $building->id)->count();

        if ($linkedCount > 0) {
            $oldValues = $building->toArray();
            $building->update(['is_active' => false]);
            $this->recordAudit($request->user()->id, 'Building', $building->id, 'ARCHIVE_BUILDING', $oldValues, ['is_active' => false]);

            return response()->json([
                'success' => true,
                'archived' => true,
                'message' => "Building '{$building->code}' has {$linkedCount} linked room(s)/record(s), so it was deactivated while keeping all past data saved.",
            ]);
        }

        $oldValues = $building->toArray();
        $code = $building->code;
        $buildingId = $building->id;
        $building->delete();

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()->id,
            'entity_type' => 'Building',
            'entity_id' => $buildingId,
            'action' => 'DELETE_BUILDING',
            'old_values' => $oldValues,
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'archived' => false,
            'message' => "Building '{$code}' removed cleanly.",
        ]);
    }

    public function roomsIndex(Request $request): JsonResponse
    {
        $campusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;
        $buildingId = $request->filled('building_id') ? (int) $request->query('building_id') : null;
        $floorLabel = trim((string) $request->query('floor_label', ''));
        $search = strtolower(trim((string) $request->query('search', '')));

        $slotCounts = OcsSlot::query()
            ->whereNotNull('room_id')
            ->selectRaw('room_id, COUNT(*) as cnt')
            ->groupBy('room_id')
            ->pluck('cnt', 'room_id');

        $rooms = Room::query()
            ->with(['campus:id,code,name', 'building:id,code,name,campus_id'])
            ->when($campusId !== null && $campusId > 0, fn ($q) => $q->where('campus_id', $campusId))
            ->when($buildingId !== null && $buildingId > 0, fn ($q) => $q->where('building_id', $buildingId))
            ->when($floorLabel !== '' && strtoupper($floorLabel) !== 'ALL', fn ($q) => $q->where('floor_label', $floorLabel))
            ->orderByDesc('is_active')
            ->orderBy('campus_id')
            ->orderBy('building_id')
            ->orderBy('floor_number')
            ->orderBy('room_no')
            ->get()
            ->filter(function (Room $r) use ($search): bool {
                if ($search === '') {
                    return true;
                }

                return str_contains(
                    strtolower("{$r->room_no} {$r->room_type} {$r->floor_label} {$r->building?->code} {$r->campus?->code}"),
                    $search,
                );
            })
            ->map(function (Room $r) use ($slotCounts): array {
                $floorInfo = $r->floor_label !== null
                    ? ['floor_number' => (int) ($r->floor_number ?? 99), 'floor_label' => $r->floor_label]
                    : RoomFloorResolver::resolve($r->building?->code, $r->room_no);

                return [
                    'id' => $r->id,
                    'campus_id' => $r->campus_id,
                    'campus_code' => $r->campus?->code,
                    'building_id' => $r->building_id,
                    'building_code' => $r->building?->code,
                    'building_name' => $r->building?->name,
                    'room_no' => $r->room_no,
                    'room_type' => $r->room_type,
                    'floor_number' => $floorInfo['floor_number'],
                    'floor_label' => $floorInfo['floor_label'],
                    'capacity' => $r->capacity,
                    'is_active' => (bool) $r->is_active,
                    'slots_count' => (int) ($slotCounts[$r->id] ?? 0),
                ];
            })
            ->values()
            ->all();

        $paginated = ListPagination::slice($rooms, $request, 20);

        return response()->json([
            'success' => true,
            'data' => [
                'rooms' => $paginated['items'],
                'floor_options' => RoomFloorResolver::standardFloorOptions(),
                'meta' => $paginated['meta'],
            ],
        ]);
    }

    public function storeRoom(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'building_id' => ['required', 'integer', 'exists:buildings,id'],
            'room_no' => ['required', 'string', 'max:48'],
            'room_type' => ['required', Rule::in(['CLASSROOM', 'STUDIO', 'DOUBT_HALL', 'SMDP', 'COMMON'])],
            'floor_label' => ['nullable', 'string', 'max:32'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $building = Building::query()->findOrFail((int) $validated['building_id']);
        $campusId = isset($validated['campus_id']) ? (int) $validated['campus_id'] : $building->campus_id;
        if ($building->campus_id !== $campusId) {
            return response()->json([
                'success' => false,
                'message' => 'Selected Building does not belong to the chosen Campus.',
            ], 422);
        }

        $roomNo = trim($validated['room_no']);
        $exists = Room::query()
            ->where('campus_id', $campusId)
            ->where('building_id', $building->id)
            ->whereRaw('UPPER(room_no) = ?', [strtoupper($roomNo)])
            ->exists();
        if ($exists) {
            return response()->json([
                'success' => false,
                'message' => "Room '{$roomNo}' already exists in {$building->code}.",
            ], 422);
        }

        $explicitFloor = isset($validated['floor_label']) && trim((string) $validated['floor_label']) !== ''
            ? trim((string) $validated['floor_label'])
            : null;
        $floorInfo = $explicitFloor !== null
            ? ['floor_label' => $explicitFloor, 'floor_number' => RoomFloorResolver::floorNumberForLabel($explicitFloor)]
            : RoomFloorResolver::resolve($building->code, $roomNo);

        $room = DB::transaction(function () use ($request, $campusId, $building, $roomNo, $validated, $floorInfo): Room {
            $r = Room::query()->create([
                'campus_id' => $campusId,
                'building_id' => $building->id,
                'room_no' => $roomNo,
                'room_type' => $validated['room_type'],
                'floor_number' => $floorInfo['floor_number'],
                'floor_label' => $floorInfo['floor_label'],
                'capacity' => $validated['capacity'] ?? null,
                'is_active' => (bool) ($validated['is_active'] ?? true),
            ]);

            AuditTrail::query()->create([
                'actor_user_id' => $request->user()->id,
                'entity_type' => 'Room',
                'entity_id' => $r->id,
                'action' => 'CREATE_ROOM',
                'new_values' => $r->toArray(),
                'created_at' => now(),
            ]);

            return $r;
        });

        return response()->json([
            'success' => true,
            'message' => "Room '{$room->room_no}' ({$floorInfo['floor_label']}) added under {$building->code}.",
            'data' => ['room' => $room->load(['campus:id,code', 'building:id,code,name'])],
        ], 201);
    }

    public function updateRoom(Request $request, Room $room): JsonResponse
    {
        $validated = $request->validate([
            'building_id' => ['sometimes', 'required', 'integer', 'exists:buildings,id'],
            'room_no' => ['sometimes', 'required', 'string', 'max:48'],
            'room_type' => ['sometimes', 'required', Rule::in(['CLASSROOM', 'STUDIO', 'DOUBT_HALL', 'SMDP', 'COMMON'])],
            'floor_label' => ['nullable', 'string', 'max:32'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $nextBuilding = isset($validated['building_id'])
            ? Building::query()->findOrFail((int) $validated['building_id'])
            : $room->building;
        $nextCampusId = $nextBuilding?->campus_id ?? $room->campus_id;
        $nextRoomNo = isset($validated['room_no']) ? trim($validated['room_no']) : $room->room_no;

        $duplicate = Room::query()
            ->where('id', '!=', $room->id)
            ->where('campus_id', $nextCampusId)
            ->where('building_id', $nextBuilding?->id ?? $room->building_id)
            ->whereRaw('UPPER(room_no) = ?', [strtoupper($nextRoomNo)])
            ->exists();
        if ($duplicate) {
            return response()->json([
                'success' => false,
                'message' => "Another room named '{$nextRoomNo}' already exists in {$nextBuilding?->code}.",
            ], 422);
        }

        $oldValues = $room->toArray();

        $nextFloorLabel = array_key_exists('floor_label', $validated)
            ? (trim((string) ($validated['floor_label'] ?? '')) ?: null)
            : $room->floor_label;
        $floorInfo = $nextFloorLabel !== null
            ? ['floor_label' => $nextFloorLabel, 'floor_number' => RoomFloorResolver::floorNumberForLabel($nextFloorLabel)]
            : RoomFloorResolver::resolve($nextBuilding?->code, $nextRoomNo);

        $room->update([
            'campus_id' => $nextCampusId,
            'building_id' => $nextBuilding?->id ?? $room->building_id,
            'room_no' => $nextRoomNo,
            'room_type' => $validated['room_type'] ?? $room->room_type,
            'floor_number' => $floorInfo['floor_number'],
            'floor_label' => $floorInfo['floor_label'],
            'capacity' => array_key_exists('capacity', $validated) ? $validated['capacity'] : $room->capacity,
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : $room->is_active,
        ]);

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()->id,
            'entity_type' => 'Room',
            'entity_id' => $room->id,
            'action' => 'UPDATE_ROOM',
            'old_values' => $oldValues,
            'new_values' => $room->fresh()->toArray(),
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => "Room '{$room->room_no}' ({$floorInfo['floor_label']}) updated cleanly.",
            'data' => ['room' => $room->fresh(['campus:id,code', 'building:id,code,name'])],
        ]);
    }

    public function destroyRoom(Request $request, Room $room): JsonResponse
    {
        $usedCount = OcsSlot::query()->where('room_id', $room->id)->count()
            + FacultyDprTask::query()->where('room_id', $room->id)->count();

        if ($usedCount > 0) {
            $oldValues = $room->toArray();
            $room->update(['is_active' => false]);
            $this->recordAudit($request->user()->id, 'Room', $room->id, 'ARCHIVE_ROOM', $oldValues, ['is_active' => false]);

            return response()->json([
                'success' => true,
                'archived' => true,
                'message' => "Room '{$room->room_no}' has {$usedCount} linked record(s), so it was archived cleanly.",
            ]);
        }

        $oldValues = $room->toArray();
        $roomNo = $room->room_no;
        $roomId = $room->id;
        $room->delete();

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()->id,
            'entity_type' => 'Room',
            'entity_id' => $roomId,
            'action' => 'DELETE_ROOM',
            'old_values' => $oldValues,
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'archived' => false,
            'message' => "Room '{$roomNo}' removed cleanly.",
        ]);
    }

    public function setupLookups(): JsonResponse
    {
        $campuses = Campus::query()
            ->orderByDesc('is_active')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'short_name', 'is_active', 'sort_order'])
            ->map(fn (Campus $c): array => [
                'id' => $c->id,
                'code' => $c->code,
                'name' => $c->name,
                'short_name' => $c->short_name,
                'is_active' => (bool) $c->is_active,
                'sort_order' => (int) $c->sort_order,
                'divisions_count' => 0,
                'buildings_count' => 0,
                'rooms_count' => 0,
                'batches_count' => 0,
            ])
            ->values()
            ->all();

        $divisions = OcsDivision::query()
            ->with('campus:id,code,name')
            ->orderByDesc('is_active')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (OcsDivision $d): array => [
                'id' => $d->id,
                'campus_id' => $d->campus_id,
                'campus_code' => $d->campus?->code,
                'campus_name' => $d->campus?->name,
                'code' => $d->code,
                'name' => $d->name,
                'stream' => $d->stream,
                'is_active' => (bool) ($d->is_active ?? true),
                'sort_order' => (int) $d->sort_order,
                'batches_count' => 0,
                'slots_count' => 0,
            ])
            ->values()
            ->all();

        $buildings = Building::query()
            ->with('campus:id,code,name')
            ->orderByDesc('is_active')
            ->orderBy('campus_id')
            ->orderBy('sort_order')
            ->orderBy('code')
            ->get()
            ->map(fn (Building $b): array => [
                'id' => $b->id,
                'campus_id' => $b->campus_id,
                'campus_code' => $b->campus?->code,
                'campus_name' => $b->campus?->name,
                'code' => $b->code,
                'name' => $b->name,
                'stream' => $b->stream,
                'is_active' => (bool) ($b->is_active ?? true),
                'sort_order' => (int) $b->sort_order,
                'rooms_count' => 0,
            ])
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'data' => [
                'campuses' => $campuses,
                'divisions' => $divisions,
                'buildings' => $buildings,
                'floor_options' => RoomFloorResolver::standardFloorOptions(),
                'counts' => [
                    'campuses' => count($campuses),
                    'divisions' => count($divisions),
                    'buildings' => count($buildings),
                    'rooms' => Room::query()->count(),
                    'batches' => Batch::query()->count(),
                ],
            ],
        ]);
    }
}
