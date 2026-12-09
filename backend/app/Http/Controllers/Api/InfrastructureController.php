<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditTrail;
use App\Models\Building;
use App\Models\FacultyDprTask;
use App\Models\OcsSlot;
use App\Models\Room;
use App\Support\RoomFloorResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class InfrastructureController extends Controller
{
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
                'sort_order' => $b->sort_order,
                'rooms_count' => (int) ($roomCounts[$b->id] ?? 0),
            ])
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'data' => [
                'buildings' => $buildings,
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
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $building = DB::transaction(function () use ($request, $validated): Building {
            $b = Building::query()->create([
                'campus_id' => (int) $validated['campus_id'],
                'code' => strtoupper(trim($validated['code'])),
                'name' => trim($validated['name']),
                'stream' => strtoupper(trim($validated['stream'])),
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
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $oldValues = $building->toArray();

        $building->update([
            'campus_id' => $nextCampusId,
            'code' => isset($validated['code']) ? strtoupper(trim($validated['code'])) : $building->code,
            'name' => isset($validated['name']) ? trim($validated['name']) : $building->name,
            'stream' => isset($validated['stream']) ? strtoupper(trim($validated['stream'])) : $building->stream,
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
        $roomsCount = Room::query()->where('building_id', $building->id)->count();
        if ($roomsCount > 0) {
            return response()->json([
                'success' => false,
                'message' => "Cannot remove building '{$building->code}' while {$roomsCount} room(s) belong to it.",
            ], 422);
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

        return response()->json([
            'success' => true,
            'data' => [
                'rooms' => $rooms,
                'floor_options' => RoomFloorResolver::standardFloorOptions(),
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
            $room->update(['is_active' => false]);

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
}
