<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditTrail;
use App\Models\Room;
use App\Models\RoomBreakSlot;
use App\Services\RoomBreakSlotService;
use App\Support\DateFilter;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class RoomBreakSlotController extends Controller
{
    public function __construct(private readonly RoomBreakSlotService $breakService) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $wingCampusId = $user->wingRestrictedCampusId();
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;
        if ($wingCampusId !== null && $requestedCampusId !== null && $requestedCampusId !== $wingCampusId) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin access is restricted to your assigned wing.',
            ], 403);
        }

        $campusId = $wingCampusId ?? $requestedCampusId;
        $buildingId = $request->filled('building_id') ? (int) $request->query('building_id') : null;
        $roomId = $request->filled('room_id') ? (int) $request->query('room_id') : null;
        $date = trim((string) $request->query('date', ''));
        if ($date !== '' && ! Carbon::canBeCreatedFromFormat($date, 'Y-m-d')) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid date format. Use YYYY-MM-DD.',
            ], 422);
        }

        $query = RoomBreakSlot::query()
            ->with(['campus:id,code', 'building:id,code', 'room:id,room_no,floor_label'])
            ->where('is_active', true)
            ->when($campusId !== null && $campusId > 0, fn ($q) => $q->where('campus_id', $campusId))
            ->when($buildingId !== null && $buildingId > 0, fn ($q) => $q->where('building_id', $buildingId))
            ->when($roomId !== null && $roomId > 0, fn ($q) => $q->where('room_id', $roomId));

        if ($date !== '') {
            $query->where(function ($q) use ($date): void {
                $q->whereNull('schedule_date')
                    ->orWhere(fn ($sub) => DateFilter::eq($sub, 'schedule_date', $date));
            });
        }

        $items = $query
            ->orderBy('campus_id')
            ->orderBy('building_id')
            ->orderBy('room_id')
            ->orderBy('start_time')
            ->get()
            ->map(fn (RoomBreakSlot $slot): array => $this->breakService->serialize($slot))
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'data' => [
                'room_breaks' => $items,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'room_id' => ['nullable', 'integer', 'exists:rooms,id'],
            'room_ids' => ['nullable', 'array', 'min:1'],
            'room_ids.*' => ['integer', 'exists:rooms,id'],
            'schedule_date' => ['nullable', 'date_format:Y-m-d'],
            'break_kind' => ['required', 'string', Rule::in(['LUNCH_BREAK', 'CLASS_BREAK', 'SHORT_BREAK'])],
            'label' => ['nullable', 'string', 'max:80'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $targetRoomIds = [];
        if (! empty($validated['room_ids']) && is_array($validated['room_ids'])) {
            $targetRoomIds = array_values(array_unique(array_map('intval', $validated['room_ids'])));
        } elseif (! empty($validated['room_id'])) {
            $targetRoomIds = [(int) $validated['room_id']];
        }

        if ($targetRoomIds === []) {
            return response()->json([
                'success' => false,
                'message' => 'Select at least one classroom/room.',
            ], 422);
        }

        $rooms = Room::query()->with(['campus:id,code', 'building:id,code'])->whereIn('id', $targetRoomIds)->get();
        if ($rooms->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Selected room(s) could not be found.',
            ], 404);
        }

        $wingCampusId = $request->user()->wingRestrictedCampusId();
        foreach ($rooms as $room) {
            if ($wingCampusId !== null && (int) $room->campus_id !== $wingCampusId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Admin can configure room breaks only for rooms in their assigned wing.',
                ], 403);
            }
        }

        $startTime = (string) $validated['start_time'];
        $endTime = (string) $validated['end_time'];
        $duration = $this->breakService->toMinutes($endTime) - $this->breakService->toMinutes($startTime);
        $breakKind = strtoupper((string) $validated['break_kind']);
        $label = isset($validated['label']) && trim((string) $validated['label']) !== ''
            ? trim((string) $validated['label'])
            : $this->breakService->defaultLabel($breakKind);
        $scheduleDate = ! empty($validated['schedule_date']) ? (string) $validated['schedule_date'] : null;
        $isActive = array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true;

        $created = [];
        DB::transaction(function () use ($rooms, $scheduleDate, $breakKind, $label, $startTime, $endTime, $duration, $isActive, $request, &$created): void {
            foreach ($rooms as $room) {
                $slot = RoomBreakSlot::query()->updateOrCreate(
                    [
                        'room_id' => $room->id,
                        'schedule_date' => $scheduleDate,
                        'break_kind' => $breakKind,
                        'start_time' => $startTime,
                        'end_time' => $endTime,
                    ],
                    [
                        'campus_id' => $room->campus_id,
                        'building_id' => $room->building_id,
                        'label' => $label,
                        'duration_minutes' => $duration,
                        'is_active' => $isActive,
                        'created_by_user_id' => $request->user()->id,
                    ],
                );
                $created[] = $slot->load(['campus:id,code', 'building:id,code', 'room:id,room_no,floor_label']);

                AuditTrail::query()->create([
                    'actor_user_id' => $request->user()->id,
                    'entity_type' => 'RoomBreakSlot',
                    'entity_id' => $slot->id,
                    'action' => 'UPSERT_ROOM_BREAK',
                    'new_values' => $slot->toArray(),
                    'created_at' => now(),
                ]);
            }
        });

        $serialized = array_map(fn (RoomBreakSlot $s): array => $this->breakService->serialize($s), $created);
        $count = count($serialized);

        return response()->json([
            'success' => true,
            'message' => $count === 1
                ? "{$serialized[0]['room_no']} {$label} ({$startTime}–{$endTime}) saved."
                : "{$label} ({$startTime}–{$endTime}) saved for {$count} rooms.",
            'data' => [
                'room_breaks' => $serialized,
                'room_break' => $serialized[0] ?? null,
            ],
        ], 201);
    }

    public function update(Request $request, RoomBreakSlot $roomBreakSlot): JsonResponse
    {
        $wingCampusId = $request->user()->wingRestrictedCampusId();
        if ($wingCampusId !== null && (int) $roomBreakSlot->campus_id !== $wingCampusId) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can update breaks only inside their assigned wing.',
            ], 403);
        }

        $validated = $request->validate([
            'schedule_date' => ['nullable', 'date_format:Y-m-d'],
            'break_kind' => ['sometimes', 'string', Rule::in(['LUNCH_BREAK', 'CLASS_BREAK', 'SHORT_BREAK'])],
            'label' => ['nullable', 'string', 'max:80'],
            'start_time' => ['sometimes', 'date_format:H:i'],
            'end_time' => ['sometimes', 'date_format:H:i'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $nextStart = (string) ($validated['start_time'] ?? substr((string) $roomBreakSlot->start_time, 0, 5));
        $nextEnd = (string) ($validated['end_time'] ?? substr((string) $roomBreakSlot->end_time, 0, 5));
        if ($nextEnd <= $nextStart) {
            return response()->json([
                'success' => false,
                'message' => 'End time must be strictly after Start time.',
            ], 422);
        }

        $old = $roomBreakSlot->toArray();
        $nextKind = strtoupper((string) ($validated['break_kind'] ?? $roomBreakSlot->break_kind));
        $roomBreakSlot->update([
            'schedule_date' => array_key_exists('schedule_date', $validated) ? ($validated['schedule_date'] ?: null) : $roomBreakSlot->schedule_date,
            'break_kind' => $nextKind,
            'label' => array_key_exists('label', $validated)
                ? (trim((string) ($validated['label'] ?? '')) !== '' ? trim((string) $validated['label']) : $this->breakService->defaultLabel($nextKind))
                : $roomBreakSlot->label,
            'start_time' => $nextStart,
            'end_time' => $nextEnd,
            'duration_minutes' => $this->breakService->toMinutes($nextEnd) - $this->breakService->toMinutes($nextStart),
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : $roomBreakSlot->is_active,
        ]);

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()->id,
            'entity_type' => 'RoomBreakSlot',
            'entity_id' => $roomBreakSlot->id,
            'action' => 'UPDATE_ROOM_BREAK',
            'old_values' => $old,
            'new_values' => $roomBreakSlot->fresh()->toArray(),
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Room break updated cleanly.',
            'data' => [
                'room_break' => $this->breakService->serialize($roomBreakSlot->fresh(['campus:id,code', 'building:id,code', 'room:id,room_no,floor_label'])),
            ],
        ]);
    }

    public function destroy(Request $request, RoomBreakSlot $roomBreakSlot): JsonResponse
    {
        $wingCampusId = $request->user()->wingRestrictedCampusId();
        if ($wingCampusId !== null && (int) $roomBreakSlot->campus_id !== $wingCampusId) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can remove breaks only inside their assigned wing.',
            ], 403);
        }

        $old = $roomBreakSlot->toArray();
        $id = $roomBreakSlot->id;
        $roomBreakSlot->delete();

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()->id,
            'entity_type' => 'RoomBreakSlot',
            'entity_id' => $id,
            'action' => 'DELETE_ROOM_BREAK',
            'old_values' => $old,
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Room break slot removed cleanly.',
        ]);
    }
}
