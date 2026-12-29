<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\RoomBreakSlot;
use App\Support\DateFilter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

final class RoomBreakSlotService
{
    /**
     * Load effective active break slots for a set of room IDs on a specific schedule_date.
     * Date-specific overrides replace recurring defaults of the same break_kind for that room.
     *
     * @param  list<int>  $roomIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function effectiveBreaksByRoomIds(array $roomIds, string $scheduleDate): array
    {
        if ($roomIds === [] || ! Schema::hasTable('room_break_slots')) {
            return [];
        }

        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $roomIds), static fn (int $id): bool => $id > 0)));
        if ($cleanIds === []) {
            return [];
        }

        $todayIst = now('Asia/Kolkata')->toDateString();
        $hasEffCols = Schema::hasColumn('room_break_slots', 'effective_from')
            && Schema::hasColumn('room_break_slots', 'effective_to');

        $query = RoomBreakSlot::query()
            ->with(['campus:id,code', 'building:id,code', 'room:id,room_no,floor_label'])
            ->whereIn('room_id', $cleanIds);

        if ($hasEffCols) {
            $query->where(function ($q) use ($scheduleDate, $todayIst): void {
                // Past dates also retain soft-closed recurring breaks whose [effective_from, effective_to] covers $scheduleDate.
                $q->where(function ($sub) use ($scheduleDate): void {
                    $sub->whereNotNull('schedule_date')
                        ->where('is_active', true)
                        ->tap(fn ($dq) => DateFilter::eq($dq, 'schedule_date', $scheduleDate));
                })->orWhere(function ($sub) use ($scheduleDate, $todayIst): void {
                    $sub->whereNull('schedule_date')
                        ->where(function ($ef) use ($scheduleDate): void {
                            $ef->whereNull('effective_from')
                                ->orWhere(fn ($d) => DateFilter::lte($d, 'effective_from', $scheduleDate));
                        })
                        ->where(function ($et) use ($scheduleDate): void {
                            $et->whereNull('effective_to')
                                ->orWhere(fn ($d) => DateFilter::gte($d, 'effective_to', $scheduleDate));
                        });
                    if ($scheduleDate >= $todayIst) {
                        $sub->where('is_active', true);
                    } else {
                        // Exclude soft-closed rows that never had an effective_to boundary.
                        $sub->where(function ($act): void {
                            $act->where('is_active', true)->orWhereNotNull('effective_to');
                        });
                    }
                });
            });
        } else {
            $query->where('is_active', true)
                ->where(function ($q) use ($scheduleDate): void {
                    $q->whereNull('schedule_date')
                        ->orWhere(fn ($sub) => DateFilter::eq($sub, 'schedule_date', $scheduleDate));
                });
        }

        $rows = $query->orderBy('start_time')->get();

        return $this->resolveEffectiveFromCollection($rows);
    }

    /**
     * Find configured breaks for a single room on a date that overlap [startTime, endTime).
     *
     * @return list<array<string, mixed>>
     */
    public function overlappingBreaksForRoom(int $roomId, string $scheduleDate, string $startHis, string $endHis): array
    {
        if ($roomId <= 0 || ! Schema::hasTable('room_break_slots')) {
            return [];
        }

        $startMin = $this->toMinutes($startHis);
        $endMin = $this->toMinutes($endHis);
        if ($endMin <= $startMin) {
            return [];
        }

        $effective = $this->effectiveBreaksByRoomIds([$roomId], $scheduleDate)[$roomId] ?? [];
        $overlaps = [];
        foreach ($effective as $brk) {
            $bs = $this->toMinutes((string) $brk['start_time']);
            $be = $this->toMinutes((string) $brk['end_time']);
            $ov = max(0, min($endMin, $be) - max($startMin, $bs));
            if ($ov > 0) {
                $overlaps[] = array_merge($brk, ['overlap_minutes' => $ov]);
            }
        }

        return $overlaps;
    }

    /**
     * Serialize a RoomBreakSlot model cleanly.
     *
     * @return array<string, mixed>
     */
    public function serialize(RoomBreakSlot $slot): array
    {
        $start = substr((string) $slot->start_time, 0, 5);
        $end = substr((string) $slot->end_time, 0, 5);

        return [
            'id' => $slot->id,
            'campus_id' => $slot->campus_id,
            'campus_code' => $slot->campus?->code,
            'building_id' => $slot->building_id,
            'building_code' => $slot->building?->code,
            'room_id' => $slot->room_id,
            'room_no' => $slot->room?->room_no,
            'floor_label' => $slot->room?->floor_label,
            'schedule_date' => $slot->schedule_date?->toDateString(),
            'scope' => $slot->schedule_date !== null ? 'DATE' : 'RECURRING',
            'break_kind' => strtoupper((string) $slot->break_kind),
            'label' => $slot->label ?: $this->defaultLabel((string) $slot->break_kind),
            'start_time' => $start,
            'end_time' => $end,
            'window' => "{$start}–{$end}",
            'duration_minutes' => (int) $slot->duration_minutes,
            'is_active' => (bool) $slot->is_active,
        ];
    }

    /**
     * @param  Collection<int, RoomBreakSlot>  $rows
     * @return array<int, list<array<string, mixed>>>
     */
    private function resolveEffectiveFromCollection(Collection $rows): array
    {
        $grouped = $rows->groupBy('room_id');
        $out = [];

        foreach ($grouped as $roomId => $roomRows) {
            $hasDateLunch = $roomRows->contains(
                fn (RoomBreakSlot $r): bool => $r->schedule_date !== null && strtoupper((string) $r->break_kind) === 'LUNCH_BREAK'
            );
            $hasDateClassBreak = $roomRows->contains(
                fn (RoomBreakSlot $r): bool => $r->schedule_date !== null && strtoupper((string) $r->break_kind) !== 'LUNCH_BREAK'
            );

            $effective = $roomRows->filter(function (RoomBreakSlot $r) use ($hasDateLunch, $hasDateClassBreak): bool {
                if ($r->schedule_date !== null) {
                    return true;
                }
                if (strtoupper((string) $r->break_kind) === 'LUNCH_BREAK' && $hasDateLunch) {
                    return false;
                }
                if (strtoupper((string) $r->break_kind) !== 'LUNCH_BREAK' && $hasDateClassBreak) {
                    return false;
                }

                return true;
            })->sortBy('start_time')->values();

            $out[(int) $roomId] = $effective->map(fn (RoomBreakSlot $r): array => $this->serialize($r))->all();
        }

        return $out;
    }

    public function defaultLabel(string $breakKind): string
    {
        return match (strtoupper(trim($breakKind))) {
            'LUNCH_BREAK' => 'Lunch Break',
            'SHORT_BREAK' => 'Short / Tea Break',
            default => 'Class Break',
        };
    }

    public function toMinutes(string $hhmm): int
    {
        $parts = explode(':', substr(trim($hhmm), 0, 5));

        return ((int) ($parts[0] ?? 0)) * 60 + ((int) ($parts[1] ?? 0));
    }
}
