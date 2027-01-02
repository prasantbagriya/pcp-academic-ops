<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditTrail;
use App\Models\FacultyDprTask;
use App\Models\OcsSlot;
use App\Models\Room;
use App\Models\RoomBreakSlot;
use App\Services\RoomBreakSlotService;
use App\Support\DateFilter;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

final class RoomBreakSlotController extends Controller
{
    public function __construct(private readonly RoomBreakSlotService $breakService) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $wingCampusIds = $user->wingRestrictedCampusIds();
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;
        if ($wingCampusIds !== null && $requestedCampusId !== null && $requestedCampusId > 0 && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin access is restricted to your assigned wing(s).',
            ], 403);
        }

        $campusIdsFilter = ($requestedCampusId !== null && $requestedCampusId > 0) ? [$requestedCampusId] : $wingCampusIds;
        $buildingId = $request->filled('building_id') ? (int) $request->query('building_id') : null;
        $roomId = $request->filled('room_id') ? (int) $request->query('room_id') : null;
        $date = trim((string) $request->query('date', ''));
        if ($date !== '' && ! Carbon::canBeCreatedFromFormat($date, 'Y-m-d')) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid date format. Use YYYY-MM-DD.',
            ], 422);
        }

        $hasEffCols = Schema::hasColumn('room_break_slots', 'effective_from');
        $query = RoomBreakSlot::query()
            ->with(['campus:id,code', 'building:id,code', 'room:id,room_no,floor_label'])
            ->when($campusIdsFilter !== null, fn ($q) => $q->whereIn('campus_id', $campusIdsFilter))
            ->when($buildingId !== null && $buildingId > 0, fn ($q) => $q->where('building_id', $buildingId))
            ->when($roomId !== null && $roomId > 0, fn ($q) => $q->where('room_id', $roomId));

        if ($date !== '') {
            $query->where(function ($q) use ($date, $hasEffCols): void {
                $q->where(function ($rec) use ($date, $hasEffCols): void {
                    $rec->whereNull('schedule_date');
                    if ($hasEffCols) {
                        $rec->where(function ($ef) use ($date): void {
                            $ef->whereNull('effective_from')->orWhereDate('effective_from', '<=', $date);
                        })->where(function ($et) use ($date): void {
                            $et->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date);
                        });
                    } else {
                        $rec->where('is_active', true);
                    }
                })->orWhere(function ($sub) use ($date): void {
                    $sub->where('is_active', true);
                    DateFilter::eq($sub, 'schedule_date', $date);
                });
            });
        } else {
            $query->where('is_active', true);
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
            'effective_from' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.now('Asia/Kolkata')->toDateString()],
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

        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        foreach ($rooms as $room) {
            if ($wingCampusIds !== null && ! in_array((int) $room->campus_id, $wingCampusIds, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Admin can configure room breaks only for rooms in their assigned wing(s).',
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
        $todayIst = now('Asia/Kolkata')->toDateString();
        $scheduleDate = ! empty($validated['schedule_date']) ? (string) $validated['schedule_date'] : null;
        if ($scheduleDate !== null && $scheduleDate < $todayIst) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot create or overwrite room breaks on past dates.',
            ], 422);
        }
        $hasEffCols = Schema::hasColumn('room_break_slots', 'effective_from');
        $effectiveFrom = ($scheduleDate === null && $hasEffCols)
            ? (! empty($validated['effective_from']) ? (string) $validated['effective_from'] : now('Asia/Kolkata')->toDateString())
            : null;
        $isActive = array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true;

        $created = [];
        DB::transaction(function () use ($rooms, $scheduleDate, $effectiveFrom, $hasEffCols, $breakKind, $label, $startTime, $endTime, $duration, $isActive, $request, &$created): void {
            foreach ($rooms as $room) {
                $slotAttrs = [
                    'campus_id' => $room->campus_id,
                    'building_id' => $room->building_id,
                    'label' => $label,
                    'duration_minutes' => $duration,
                    'is_active' => $isActive,
                    'created_by_user_id' => $request->user()->id,
                ];
                if ($hasEffCols && $scheduleDate === null) {
                    $slotAttrs['effective_from'] = $effectiveFrom;
                    $slotAttrs['effective_to'] = null;
                }
                $matchQuery = RoomBreakSlot::query()
                    ->where('room_id', $room->id)
                    ->where('break_kind', $breakKind)
                    ->where('start_time', $startTime)
                    ->where('end_time', $endTime);
                if ($scheduleDate === null) {
                    $matchQuery->whereNull('schedule_date')->where('is_active', true);
                    if ($hasEffCols) {
                        $matchQuery->whereNull('effective_to');
                    }
                } else {
                    DateFilter::eq($matchQuery, 'schedule_date', $scheduleDate);
                }
                $existingSlot = $matchQuery->first();
                if ($existingSlot !== null && $hasEffCols && $scheduleDate === null) {
                    $oldEff = $existingSlot->effective_from?->toDateString();
                    if ($oldEff !== null && $effectiveFrom !== null && $oldEff < $effectiveFrom) {
                        $dayBefore = \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $effectiveFrom, 'Asia/Kolkata')
                            ->subDay()
                            ->toDateString();
                        $existingSlot->update([
                            'effective_to' => $dayBefore,
                            'is_active' => false,
                        ]);
                        $slot = RoomBreakSlot::query()->create(array_merge([
                            'room_id' => $room->id,
                            'schedule_date' => null,
                            'break_kind' => $breakKind,
                            'start_time' => $startTime,
                            'end_time' => $endTime,
                        ], $slotAttrs));
                    } else {
                        $existingSlot->update($slotAttrs);
                        $slot = $existingSlot;
                    }
                } elseif ($existingSlot !== null) {
                    $existingSlot->update($slotAttrs);
                    $slot = $existingSlot;
                } else {
                    $slot = RoomBreakSlot::query()->create(array_merge([
                        'room_id' => $room->id,
                        'schedule_date' => $scheduleDate,
                        'break_kind' => $breakKind,
                        'start_time' => $startTime,
                        'end_time' => $endTime,
                    ], $slotAttrs));
                }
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
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && ! in_array((int) $roomBreakSlot->campus_id, $wingCampusIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can update breaks only inside their assigned wing(s).',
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

        $todayIst = now('Asia/Kolkata')->toDateString();
        if ($roomBreakSlot->schedule_date !== null && $roomBreakSlot->schedule_date->toDateString() < $todayIst) {
            return response()->json([
                'success' => false,
                'message' => 'Past-date room breaks are locked to protect historical schedules.',
            ], 422);
        }
        if (! empty($validated['schedule_date']) && (string) $validated['schedule_date'] < $todayIst) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot move a room break to a past date.',
            ], 422);
        }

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
        $nextScheduleDate = array_key_exists('schedule_date', $validated) ? ($validated['schedule_date'] ?: null) : $roomBreakSlot->schedule_date?->toDateString();
        $nextLabel = array_key_exists('label', $validated)
            ? (trim((string) ($validated['label'] ?? '')) !== '' ? trim((string) $validated['label']) : $this->breakService->defaultLabel($nextKind))
            : $roomBreakSlot->label;
        $nextDuration = $this->breakService->toMinutes($nextEnd) - $this->breakService->toMinutes($nextStart);
        $nextActive = array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : (bool) $roomBreakSlot->is_active;

        $todayIst = now('Asia/Kolkata')->toDateString();
        $yesterdayIst = Carbon::createFromFormat('Y-m-d', $todayIst, 'Asia/Kolkata')->subDay()->toDateString();
        $hasEffCols = Schema::hasColumn('room_break_slots', 'effective_from');
        $isRecurringWithPast = $hasEffCols
            && $roomBreakSlot->schedule_date === null
            && ($roomBreakSlot->effective_from === null || $roomBreakSlot->effective_from->toDateString() < $todayIst)
            && $this->roomHasPastHistory((int) $roomBreakSlot->room_id, $yesterdayIst);

        $activeResult = $roomBreakSlot;
        if ($isRecurringWithPast) {
            DB::transaction(function () use ($roomBreakSlot, $yesterdayIst, $todayIst, $nextScheduleDate, $nextKind, $nextLabel, $nextStart, $nextEnd, $nextDuration, $nextActive, $request, &$activeResult): void {
                $roomBreakSlot->update([
                    'is_active' => false,
                    'effective_to' => $yesterdayIst,
                ]);
                $activeResult = RoomBreakSlot::query()->create([
                    'campus_id' => $roomBreakSlot->campus_id,
                    'building_id' => $roomBreakSlot->building_id,
                    'room_id' => $roomBreakSlot->room_id,
                    'schedule_date' => $nextScheduleDate,
                    'effective_from' => $nextScheduleDate === null ? $todayIst : null,
                    'effective_to' => null,
                    'break_kind' => $nextKind,
                    'label' => $nextLabel,
                    'start_time' => $nextStart,
                    'end_time' => $nextEnd,
                    'duration_minutes' => $nextDuration,
                    'is_active' => $nextActive,
                    'created_by_user_id' => $request->user()->id,
                ]);
            });
        } else {
            $roomBreakSlot->update([
                'schedule_date' => $nextScheduleDate,
                'break_kind' => $nextKind,
                'label' => $nextLabel,
                'start_time' => $nextStart,
                'end_time' => $nextEnd,
                'duration_minutes' => $nextDuration,
                'is_active' => $nextActive,
            ]);
        }

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()->id,
            'entity_type' => 'RoomBreakSlot',
            'entity_id' => $activeResult->id,
            'action' => $isRecurringWithPast ? 'VERSION_ROOM_BREAK' : 'UPDATE_ROOM_BREAK',
            'old_values' => $old,
            'new_values' => $activeResult->fresh()->toArray(),
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => $isRecurringWithPast ? 'Room break updated forward-only (past dates preserved).' : 'Room break updated.',
            'data' => [
                'room_break' => $this->breakService->serialize($activeResult->fresh(['campus:id,code', 'building:id,code', 'room:id,room_no,floor_label'])),
            ],
        ]);
    }

    public function destroy(Request $request, RoomBreakSlot $roomBreakSlot): JsonResponse
    {
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && ! in_array((int) $roomBreakSlot->campus_id, $wingCampusIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can remove breaks only inside their assigned wing(s).',
            ], 403);
        }

        $old = $roomBreakSlot->toArray();
        $id = $roomBreakSlot->id;
        $todayIst = now('Asia/Kolkata')->toDateString();
        if ($roomBreakSlot->schedule_date !== null && $roomBreakSlot->schedule_date->toDateString() < $todayIst) {
            return response()->json([
                'success' => false,
                'message' => 'Past-date room breaks are locked to protect historical schedules.',
            ], 422);
        }
        $yesterdayIst = Carbon::createFromFormat('Y-m-d', $todayIst, 'Asia/Kolkata')->subDay()->toDateString();
        $hasEffCols = Schema::hasColumn('room_break_slots', 'effective_from');

        if (
            $hasEffCols
            && $roomBreakSlot->schedule_date === null
            && ($roomBreakSlot->effective_from === null || $roomBreakSlot->effective_from->toDateString() < $todayIst)
            && $this->roomHasPastHistory((int) $roomBreakSlot->room_id, $yesterdayIst)
        ) {
            $roomBreakSlot->update([
                'is_active' => false,
                'effective_to' => $yesterdayIst,
            ]);
            AuditTrail::query()->create([
                'actor_user_id' => $request->user()->id,
                'entity_type' => 'RoomBreakSlot',
                'entity_id' => $id,
                'action' => 'ARCHIVE_ROOM_BREAK',
                'old_values' => $old,
                'new_values' => $roomBreakSlot->fresh()->toArray(),
                'reason' => 'Soft-closed from today so past dates remain unchanged.',
                'created_at' => now(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Room break closed from today (past dates preserved).',
            ]);
        }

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
            'message' => 'Room break slot removed.',
        ]);
    }

    private function roomHasPastHistory(int $roomId, string $yesterdayIst): bool
    {
        if ($roomId <= 0) {
            return false;
        }

        return DateFilter::lte(FacultyDprTask::query()->where('room_id', $roomId), 'schedule_date', $yesterdayIst)->exists()
            || DateFilter::lte(OcsSlot::query()->where('room_id', $roomId), 'schedule_date', $yesterdayIst)->exists();
    }
}
