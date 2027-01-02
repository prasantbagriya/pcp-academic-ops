<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\DateFilter;
use Illuminate\Database\Eloquent\Model;
use App\Support\SchemaMemo;
use Illuminate\Support\Facades\Schema;

final class StaffScopeSnapshot extends Model
{
    protected $fillable = [
        'user_id',
        'effective_from',
        'campus_id',
        'assigned_building_id',
        'assigned_floor',
        'assigned_floors_json',
        'building_ids_json',
        'room_ids_json',
        'is_active',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'effective_from' => 'date',
            'campus_id' => 'integer',
            'assigned_building_id' => 'integer',
            'assigned_floors_json' => 'array',
            'building_ids_json' => 'array',
            'room_ids_json' => 'array',
            'is_active' => 'boolean',
            'created_by_user_id' => 'integer',
        ];
    }

    private const MEMO_KEY = 'pcp.memo.staff_scope_snapshots';

    public static function clearMemo(): void
    {
        if (app()->bound(self::MEMO_KEY)) {
            app()->forgetInstance(self::MEMO_KEY);
        }
    }

    /**
     * @param  list<int>  $userIds
     */
    public static function preloadForUserIds(array $userIds): void
    {
        if ($userIds === [] || ! SchemaMemo::hasTable('staff_scope_snapshots')) {
            return;
        }
        $clean = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $id): bool => $id > 0)));
        if ($clean === []) {
            return;
        }
        /** @var array<int, list<array<string, mixed>>> $cache */
        $cache = app()->bound(self::MEMO_KEY) ? (array) app()->make(self::MEMO_KEY) : [];
        $missing = array_values(array_filter($clean, static fn (int $id): bool => ! array_key_exists($id, $cache)));
        if ($missing === []) {
            return;
        }
        foreach ($missing as $id) {
            $cache[$id] = [];
        }
        $rows = self::query()
            ->whereIn('user_id', $missing)
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->get();
        foreach ($rows as $row) {
            $cache[(int) $row->user_id][] = [
                'effective_from' => $row->effective_from?->toDateString() ?? '2000-01-01',
                'campus_id' => $row->campus_id !== null ? (int) $row->campus_id : null,
                'assigned_building_id' => $row->assigned_building_id !== null ? (int) $row->assigned_building_id : null,
                'assigned_floor' => $row->assigned_floor,
                'assigned_floors' => is_array($row->assigned_floors_json) ? array_values($row->assigned_floors_json) : [],
                'building_ids' => is_array($row->building_ids_json) ? array_values(array_map('intval', $row->building_ids_json)) : [],
                'room_ids' => is_array($row->room_ids_json) ? array_values(array_map('intval', $row->room_ids_json)) : [],
                'is_active' => (bool) $row->is_active,
            ];
        }
        app()->instance(self::MEMO_KEY, $cache);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function effectiveForUserOnDate(User $user, string $dateYmd): ?array
    {
        if (! SchemaMemo::hasTable('staff_scope_snapshots')) {
            return null;
        }
        $normalized = preg_match('/^\d{4}-\d{2}-\d{2}/', trim($dateYmd), $m) === 1
            ? $m[0]
            : now('Asia/Kolkata')->toDateString();

        self::preloadForUserIds([(int) $user->id]);
        /** @var array<int, list<array<string, mixed>>> $cache */
        $cache = app()->bound(self::MEMO_KEY) ? (array) app()->make(self::MEMO_KEY) : [];
        foreach ($cache[(int) $user->id] ?? [] as $snap) {
            if ((string) $snap['effective_from'] <= $normalized) {
                return $snap;
            }
        }

        return null;
    }

    /**
     * Historical scope matcher using `staff_scope_snapshots` effective on `$dateYmd`
     * (falling back to live `User::matchesAssignedScope()` when no snapshot exists).
     */
    public static function matchesScopeOnDate(
        User $user,
        string $dateYmd,
        ?int $buildingId,
        ?string $floorLabel,
        ?int $roomId = null,
        ?int $campusId = null,
    ): bool {
        $snap = self::effectiveForUserOnDate($user, $dateYmd);
        if ($snap === null) {
            return $user->matchesAssignedScope($buildingId, $floorLabel, $roomId, $campusId);
        }

        $explicitRoomIds = $snap['room_ids'] ?? [];
        if ($roomId !== null && $explicitRoomIds !== [] && in_array((int) $roomId, $explicitRoomIds, true)) {
            return true;
        }

        $explicitBuildingIds = $snap['building_ids'] ?? [];
        $explicitFloorsLower = array_values(array_unique(array_filter(
            array_map(static fn (mixed $f): string => strtolower(trim((string) $f)), $snap['assigned_floors'] ?? []),
            static fn (string $f): bool => $f !== '' && $f !== 'all',
        )));

        if ($explicitBuildingIds !== []) {
            if ($buildingId === null || ! in_array((int) $buildingId, $explicitBuildingIds, true)) {
                return false;
            }
            if ($explicitFloorsLower !== []) {
                $cleanFloor = strtolower(trim((string) ($floorLabel ?? '')));

                return $cleanFloor !== '' && in_array($cleanFloor, $explicitFloorsLower, true);
            }

            return true;
        }

        if ($explicitRoomIds !== []) {
            return false;
        }

        if ($user->role?->value === 'BUILDING_INCHARGE') {
            return false;
        }

        if ($snap['campus_id'] !== null && ($campusId === null || (int) $campusId !== (int) $snap['campus_id'])) {
            return false;
        }

        if ($explicitFloorsLower !== []) {
            $cleanFloor = strtolower(trim((string) ($floorLabel ?? '')));

            return $cleanFloor !== '' && in_array($cleanFloor, $explicitFloorsLower, true);
        }

        return true;
    }

    /**
     * @return list<int>
     */
    public static function buildingIdsForUserOnDate(User $user, string $dateYmd): array
    {
        $snap = self::effectiveForUserOnDate($user, $dateYmd);
        if ($snap === null) {
            return $user->effectiveAccessibleBuildingIds();
        }
        $bIds = $snap['building_ids'] ?? [];
        if ($bIds !== []) {
            return array_values(array_unique(array_map('intval', $bIds)));
        }
        $rIds = $snap['room_ids'] ?? [];
        if ($rIds !== []) {
            return Room::query()->whereIn('id', $rIds)->whereNotNull('building_id')->pluck('building_id')->map(static fn ($id): int => (int) $id)->unique()->values()->all();
        }

        return [];
    }

    public static function ensureBaseline(User $user, ?int $actorId = null): void
    {
        if (! $user->exists || ! SchemaMemo::hasTable('staff_scope_snapshots')) {
            return;
        }
        if (self::query()->where('user_id', $user->id)->exists()) {
            return;
        }
        self::writeSnapshot($user, '2000-01-01', $actorId);
    }

    public static function recordForToday(User $user, ?int $actorId = null): void
    {
        if (! $user->exists || ! SchemaMemo::hasTable('staff_scope_snapshots')) {
            return;
        }
        self::writeSnapshot($user, now('Asia/Kolkata')->toDateString(), $actorId);
    }

    private static function writeSnapshot(User $user, string $effectiveFrom, ?int $actorId = null): void
    {
        $bIds = $user->assignedBuildingIds();
        $rIds = $user->assignedRoomIds();
        $floors = $user->assignedFloorLabels();

        $attrs = [
            'campus_id' => $user->campus_id !== null ? (int) $user->campus_id : null,
            'assigned_building_id' => $user->assigned_building_id !== null ? (int) $user->assigned_building_id : null,
            'assigned_floor' => $user->assigned_floor,
            'assigned_floors_json' => $floors,
            'building_ids_json' => $bIds,
            'room_ids_json' => $rIds,
            'is_active' => (bool) ($user->is_active ?? true),
            'created_by_user_id' => $actorId,
        ];
        $existing = DateFilter::eq(self::query()->where('user_id', $user->id), 'effective_from', $effectiveFrom)->first();
        if ($existing !== null) {
            $existing->update($attrs);
        } else {
            self::query()->create(array_merge([
                'user_id' => $user->id,
                'effective_from' => $effectiveFrom,
            ], $attrs));
        }
        self::clearMemo();
    }
}
