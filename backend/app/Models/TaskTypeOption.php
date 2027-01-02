<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TaskType;
use Illuminate\Database\Eloquent\Model;
use App\Support\SchemaMemo;
use Illuminate\Support\Facades\Schema;

final class TaskTypeOption extends Model
{
    protected $table = 'task_types';

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $cachedCatalog = null;

    protected $fillable = [
        'code',
        'name',
        'description',
        'scope',
        'color',
        'counts_toward_duty_hours',
        'occupies_room',
        'is_batch_conflict_eligible',
        'priority_rank',
        'is_system',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'counts_toward_duty_hours' => 'boolean',
            'occupies_room' => 'boolean',
            'is_batch_conflict_eligible' => 'boolean',
            'priority_rank' => 'integer',
            'is_system' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        self::saved(static function (): void {
            self::flushCache();
        });
        self::deleted(static function (): void {
            self::flushCache();
        });
    }

    public static function flushCache(): void
    {
        self::$cachedCatalog = null;
    }

    /**
     * Canonical institutional task types (Class, Recording, SMTP, AJC, TPF + DPR duty types).
     * Super Admin can add or customize additional task types anytime.
     *
     * @return list<array{
     *   code: string,
     *   name: string,
     *   description: string,
     *   scope: string,
     *   color: string,
     *   counts_toward_duty_hours: bool,
     *   occupies_room: bool,
     *   is_batch_conflict_eligible: bool,
     *   priority_rank: int,
     *   is_system: bool,
     *   sort_order: int
     * }>
     */
    public static function defaultRows(): array
    {
        return [
            [
                'code' => 'OFFLINE_CLASS',
                'name' => 'Class',
                'description' => 'Offline classroom lecture in OCS Grid and Faculty DPR.',
                'scope' => 'OCS',
                'color' => '#E0E7FF',
                'counts_toward_duty_hours' => true,
                'occupies_room' => true,
                'is_batch_conflict_eligible' => true,
                'priority_rank' => 100,
                'is_system' => true,
                'sort_order' => 1,
            ],
            [
                'code' => 'VIDEO_RECORDING',
                'name' => 'Recording',
                'description' => 'Studio video lecture recording; duty credit flows to execution wing.',
                'scope' => 'ALL',
                'color' => '#ECF2C8',
                'counts_toward_duty_hours' => true,
                'occupies_room' => true,
                'is_batch_conflict_eligible' => false,
                'priority_rank' => 90,
                'is_system' => true,
                'sort_order' => 2,
            ],
            [
                'code' => 'SMTP',
                'name' => 'SMTP',
                'description' => 'Study Material / Test Preparation session.',
                'scope' => 'ALL',
                'color' => '#DDF4FF',
                'counts_toward_duty_hours' => true,
                'occupies_room' => true,
                'is_batch_conflict_eligible' => false,
                'priority_rank' => 85,
                'is_system' => false,
                'sort_order' => 3,
            ],
            [
                'code' => 'AJC',
                'name' => 'AJC',
                'description' => 'Academic Job Card / Academic Coordination duty.',
                'scope' => 'ALL',
                'color' => '#EFE4FF',
                'counts_toward_duty_hours' => true,
                'occupies_room' => true,
                'is_batch_conflict_eligible' => false,
                'priority_rank' => 82,
                'is_system' => false,
                'sort_order' => 4,
            ],
            [
                'code' => 'TPF',
                'name' => 'TPF',
                'description' => 'Test Paper Factory / paper preparation duty.',
                'scope' => 'ALL',
                'color' => '#DCFCE7',
                'counts_toward_duty_hours' => true,
                'occupies_room' => true,
                'is_batch_conflict_eligible' => false,
                'priority_rank' => 78,
                'is_system' => false,
                'sort_order' => 5,
            ],
            [
                'code' => 'DOUBT_CLEARING',
                'name' => 'Doubt Clearing (DC)',
                'description' => 'Student doubt counter / clearing duty (multi-teacher room allowed).',
                'scope' => 'ALL',
                'color' => '#CCFBF1',
                'counts_toward_duty_hours' => true,
                'occupies_room' => true,
                'is_batch_conflict_eligible' => false,
                'priority_rank' => 80,
                'is_system' => true,
                'sort_order' => 6,
            ],
            [
                'code' => 'SMDP',
                'name' => 'SMDP',
                'description' => 'Study Material Development Program / test supervision duty (multi-teacher room allowed).',
                'scope' => 'ALL',
                'color' => '#E2E8F0',
                'counts_toward_duty_hours' => true,
                'occupies_room' => true,
                'is_batch_conflict_eligible' => false,
                'priority_rank' => 75,
                'is_system' => true,
                'sort_order' => 7,
            ],
            [
                'code' => 'OTHER_DUTY',
                'name' => 'Other Duty (SSM)',
                'description' => 'Self-study monitoring and general academic support duty.',
                'scope' => 'ALL',
                'color' => '#E8EEF7',
                'counts_toward_duty_hours' => true,
                'occupies_room' => true,
                'is_batch_conflict_eligible' => false,
                'priority_rank' => 70,
                'is_system' => true,
                'sort_order' => 8,
            ],
            [
                'code' => 'SELF_REPORTING',
                'name' => 'Biometric SR',
                'description' => 'Biometric self reporting punch / check-in.',
                'scope' => 'DPR',
                'color' => '#E0F2FE',
                'counts_toward_duty_hours' => true,
                'occupies_room' => false,
                'is_batch_conflict_eligible' => false,
                'priority_rank' => 60,
                'is_system' => true,
                'sort_order' => 9,
            ],
            [
                'code' => 'TRANSIT',
                'name' => 'Transit',
                'description' => 'Inter-wing travel / transit window (no room lock).',
                'scope' => 'DPR',
                'color' => '#ECEFF3',
                'counts_toward_duty_hours' => true,
                'occupies_room' => false,
                'is_batch_conflict_eligible' => false,
                'priority_rank' => 50,
                'is_system' => true,
                'sort_order' => 10,
            ],
            [
                'code' => 'LUNCH_BREAK',
                'name' => 'Lunch / Break',
                'description' => 'Scheduled lunch / break slot (replaces global lunch for the assigned teacher; excluded from duty hours).',
                'scope' => 'ALL',
                'color' => '#FEF3C7',
                'counts_toward_duty_hours' => false,
                'occupies_room' => false,
                'is_batch_conflict_eligible' => false,
                'priority_rank' => 0,
                'is_system' => true,
                'sort_order' => 11,
            ],
            [
                'code' => 'ROOM_BREAK',
                'name' => 'Room / Class Break',
                'description' => 'Classroom-specific recess or short break window (excluded from duty hours and room locks).',
                'scope' => 'OCS',
                'color' => '#FDE68A',
                'counts_toward_duty_hours' => false,
                'occupies_room' => false,
                'is_batch_conflict_eligible' => false,
                'priority_rank' => 0,
                'is_system' => true,
                'sort_order' => 12,
            ],
        ];
    }

    public static function ensureDefaults(): void
    {
        if (! SchemaMemo::hasTable('task_types')) {
            return;
        }

        if (self::query()->exists()) {
            return;
        }

        $hasColor = SchemaMemo::hasColumn('task_types', 'color');
        $now = now();
        foreach (self::defaultRows() as $row) {
            $attrs = [
                'name' => $row['name'],
                'description' => $row['description'],
                'scope' => $row['scope'],
                'counts_toward_duty_hours' => $row['counts_toward_duty_hours'],
                'occupies_room' => $row['occupies_room'],
                'is_batch_conflict_eligible' => $row['is_batch_conflict_eligible'],
                'priority_rank' => $row['priority_rank'],
                'is_system' => $row['is_system'],
                'is_active' => true,
                'sort_order' => $row['sort_order'],
                'created_at' => $now,
                'updated_at' => $now,
            ];
            if ($hasColor) {
                $attrs['color'] = $row['color'];
            }
            self::query()->updateOrCreate(['code' => $row['code']], $attrs);
        }

        self::flushCache();
    }

    public static function normalizeCode(TaskType|string|null $type): string
    {
        if ($type instanceof TaskType) {
            return $type->value;
        }

        $clean = strtoupper(trim((string) $type));

        return $clean !== '' ? $clean : TaskType::OFFLINE_CLASS->value;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function catalog(): array
    {
        if (self::$cachedCatalog !== null) {
            return self::$cachedCatalog;
        }

        if (! SchemaMemo::hasTable('task_types')) {
            $fallback = [];
            foreach (self::defaultRows() as $row) {
                $fallback[$row['code']] = array_merge($row, ['is_active' => true]);
            }

            return $fallback;
        }

        self::ensureDefaults();

        $map = [];
        $rows = self::query()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        foreach ($rows as $row) {
            $code = strtoupper(trim((string) $row->code));
            $map[$code] = [
                'id' => $row->id,
                'code' => $code,
                'name' => $row->name,
                'description' => $row->description,
                'scope' => strtoupper(trim((string) ($row->scope ?: 'ALL'))),
                'color' => self::normalizeHexColor($row->color) ?? self::defaultColorFor($code),
                'counts_toward_duty_hours' => (bool) $row->counts_toward_duty_hours,
                'occupies_room' => (bool) $row->occupies_room,
                'is_batch_conflict_eligible' => (bool) $row->is_batch_conflict_eligible,
                'priority_rank' => (int) $row->priority_rank,
                'is_system' => (bool) $row->is_system,
                'is_active' => (bool) $row->is_active,
                'sort_order' => (int) $row->sort_order,
            ];
        }

        self::$cachedCatalog = $map;

        return $map;
    }

    public static function labelFor(TaskType|string|null $type): string
    {
        $code = self::normalizeCode($type);
        $entry = self::catalog()[$code] ?? null;
        if ($entry !== null && trim((string) $entry['name']) !== '') {
            return (string) $entry['name'];
        }

        $enum = TaskType::tryFrom($code);
        if ($enum !== null) {
            return $enum->label();
        }

        return ucwords(strtolower(str_replace('_', ' ', $code)));
    }

    public static function normalizeHexColor(?string $raw): ?string
    {
        $clean = strtoupper(trim((string) $raw));
        if ($clean === '') {
            return null;
        }
        if (preg_match('/^#[0-9A-F]{6}$/', $clean)) {
            return $clean;
        }

        return null;
    }

    public static function defaultColorFor(string $code): string
    {
        $upper = strtoupper(trim($code));
        foreach (self::defaultRows() as $row) {
            if ($row['code'] === $upper) {
                return $row['color'];
            }
        }

        $palette = ['#E0E7FF', '#DDF4FF', '#EFE4FF', '#DCFCE7', '#CCFBF1', '#E8EEF7', '#EDE9FE', '#D1FAE5'];
        $idx = abs(crc32($upper)) % count($palette);

        return $palette[$idx];
    }

    public static function colorFor(TaskType|string|null $type): string
    {
        $code = self::normalizeCode($type);
        $entry = self::catalog()[$code] ?? null;
        if ($entry !== null && is_string($entry['color'] ?? null)) {
            return $entry['color'];
        }

        return self::defaultColorFor($code);
    }

    public static function countsTowardDutyHoursFor(TaskType|string|null $type, ?string $dateYmd = null): bool
    {
        $code = self::normalizeCode($type);
        if ($dateYmd !== null) {
            $snapEntry = OperationalPolicy::taskTypesSnapshotForDate($dateYmd)[$code] ?? null;
            if ($snapEntry !== null && array_key_exists('counts_toward_duty_hours', $snapEntry)) {
                return (bool) $snapEntry['counts_toward_duty_hours'];
            }
        }
        $entry = self::catalog()[$code] ?? null;
        if ($entry !== null) {
            return (bool) $entry['counts_toward_duty_hours'];
        }

        return TaskType::tryFrom($code)?->countsTowardDutyHours() ?? ! in_array($code, ['LUNCH_BREAK', 'ROOM_BREAK'], true);
    }

    public static function occupiesRoomFor(TaskType|string|null $type): bool
    {
        $code = self::normalizeCode($type);
        $entry = self::catalog()[$code] ?? null;
        if ($entry !== null) {
            return (bool) $entry['occupies_room'];
        }

        return ! in_array($code, ['LUNCH_BREAK', 'ROOM_BREAK', 'SELF_REPORTING', 'TRANSIT'], true);
    }

    public static function isBatchConflictEligibleFor(TaskType|string|null $type): bool
    {
        $code = self::normalizeCode($type);
        $entry = self::catalog()[$code] ?? null;
        if ($entry !== null) {
            return (bool) $entry['is_batch_conflict_eligible'];
        }

        return in_array($code, ['OFFLINE_CLASS'], true);
    }

    public static function priorityRankFor(TaskType|string|null $type, ?string $dateYmd = null): int
    {
        $code = self::normalizeCode($type);
        if ($dateYmd !== null) {
            $snapEntry = OperationalPolicy::taskTypesSnapshotForDate($dateYmd)[$code] ?? null;
            if ($snapEntry !== null && array_key_exists('priority_rank', $snapEntry)) {
                return (int) $snapEntry['priority_rank'];
            }
        }
        $entry = self::catalog()[$code] ?? null;
        if ($entry !== null) {
            return (int) $entry['priority_rank'];
        }

        return match (TaskType::tryFrom($code)) {
            TaskType::OFFLINE_CLASS => 100,
            TaskType::VIDEO_RECORDING => 90,
            TaskType::DOUBT_CLEARING => 80,
            TaskType::SMDP => 75,
            TaskType::OTHER_DUTY => 70,
            TaskType::SELF_REPORTING => 60,
            TaskType::TRANSIT => 50,
            TaskType::LUNCH_BREAK => 0,
            default => 70,
        };
    }

    /**
     * @return list<string>
     */
    public static function activeCodes(?string $scope = null): array
    {
        $normScope = $scope !== null ? strtoupper(trim($scope)) : null;
        $out = [];
        foreach (self::catalog() as $code => $entry) {
            if (! $entry['is_active']) {
                continue;
            }
            if ($normScope !== null && ! in_array($entry['scope'], ['ALL', $normScope], true)) {
                continue;
            }
            $out[] = $code;
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    public static function nonOccupyingCodes(): array
    {
        $codes = ['LUNCH_BREAK', 'ROOM_BREAK', 'SELF_REPORTING', 'TRANSIT'];
        foreach (self::catalog() as $code => $entry) {
            if (! $entry['occupies_room'] && ! in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * @return list<string>
     */
    public static function batchConflictEligibleCodes(): array
    {
        $codes = [];
        foreach (self::catalog() as $code => $entry) {
            if ($entry['is_batch_conflict_eligible']) {
                $codes[] = $code;
            }
        }

        return $codes !== [] ? $codes : ['OFFLINE_CLASS'];
    }

    /**
     * @return list<string>
     */
    public static function dutyHourCountingCodes(?string $dateYmd = null): array
    {
        if ($dateYmd !== null) {
            $snap = OperationalPolicy::taskTypesSnapshotForDate($dateYmd);
            if ($snap !== null) {
                $codes = [];
                foreach ($snap as $code => $entry) {
                    if ((bool) ($entry['counts_toward_duty_hours'] ?? false)) {
                        $codes[] = (string) $code;
                    }
                }

                return $codes;
            }
        }
        $codes = [];
        foreach (self::catalog() as $code => $entry) {
            if ($entry['counts_toward_duty_hours']) {
                $codes[] = $code;
            }
        }

        return $codes;
    }
}
