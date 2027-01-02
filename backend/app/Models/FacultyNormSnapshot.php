<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\DateFilter;
use App\Support\SchemaMemo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

final class FacultyNormSnapshot extends Model
{
    protected $fillable = [
        'faculty_id',
        'effective_from',
        'min_daily_duty_minutes',
        'monitoring_enabled',
        'include_in_low_duty_audit',
        'is_hod_excluded',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'faculty_id' => 'integer',
            'effective_from' => 'date',
            'min_daily_duty_minutes' => 'integer',
            'monitoring_enabled' => 'boolean',
            'include_in_low_duty_audit' => 'boolean',
            'is_hod_excluded' => 'boolean',
            'created_by_user_id' => 'integer',
        ];
    }

    private const MEMO_KEY = 'pcp.memo.faculty_norm_snapshots';

    public static function clearMemo(): void
    {
        if (app()->bound(self::MEMO_KEY)) {
            app()->forgetInstance(self::MEMO_KEY);
        }
    }

    /**
     * Preload snapshots for a batch of faculty IDs to avoid N+1 queries in reports.
     *
     * @param  list<int>  $facultyIds
     */
    public static function preloadForFacultyIds(array $facultyIds): void
    {
        if ($facultyIds === [] || ! SchemaMemo::hasTable('faculty_norm_snapshots')) {
            return;
        }
        $clean = array_values(array_unique(array_filter(array_map('intval', $facultyIds), static fn (int $id): bool => $id > 0)));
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
            ->whereIn('faculty_id', $missing)
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->get();
        foreach ($rows as $row) {
            $cache[(int) $row->faculty_id][] = [
                'effective_from' => $row->effective_from?->toDateString() ?? '2000-01-01',
                'min_daily_duty_minutes' => (int) $row->min_daily_duty_minutes,
                'monitoring_enabled' => (bool) $row->monitoring_enabled,
                'include_in_low_duty_audit' => (bool) $row->include_in_low_duty_audit,
                'is_hod_excluded' => (bool) $row->is_hod_excluded,
            ];
        }
        app()->instance(self::MEMO_KEY, $cache);
    }

    /**
     * @return array{min_daily_duty_minutes: int, monitoring_enabled: bool, include_in_low_duty_audit: bool, is_hod_excluded: bool}
     */
    public static function effectiveForFacultyOnDate(Faculty $faculty, string $dateYmd): array
    {
        $normalized = preg_match('/^\d{4}-\d{2}-\d{2}/', trim($dateYmd), $m) === 1
            ? $m[0]
            : now('Asia/Kolkata')->toDateString();

        if (SchemaMemo::hasTable('faculty_norm_snapshots')) {
            self::preloadForFacultyIds([(int) $faculty->id]);
            /** @var array<int, list<array<string, mixed>>> $cache */
            $cache = app()->bound(self::MEMO_KEY) ? (array) app()->make(self::MEMO_KEY) : [];
            foreach ($cache[(int) $faculty->id] ?? [] as $snap) {
                if ((string) $snap['effective_from'] <= $normalized) {
                    return [
                        'min_daily_duty_minutes' => (int) $snap['min_daily_duty_minutes'],
                        'monitoring_enabled' => (bool) $snap['monitoring_enabled'],
                        'include_in_low_duty_audit' => (bool) $snap['include_in_low_duty_audit'],
                        'is_hod_excluded' => (bool) $snap['is_hod_excluded'],
                    ];
                }
            }
        }

        return [
            'min_daily_duty_minutes' => (int) ($faculty->min_daily_duty_minutes ?? 480),
            'monitoring_enabled' => (bool) ($faculty->monitoring_enabled ?? true),
            'include_in_low_duty_audit' => (bool) ($faculty->include_in_low_duty_audit ?? true),
            'is_hod_excluded' => (bool) ($faculty->is_hod_excluded ?? false),
        ];
    }

    /**
     * Capture the pre-change values as `2000-01-01` baseline before a faculty norm field is altered.
     */
    public static function ensureBaselineFromOriginal(Faculty $faculty, ?int $actorId = null): void
    {
        if (! $faculty->exists || ! SchemaMemo::hasTable('faculty_norm_snapshots')) {
            return;
        }
        if (self::query()->where('faculty_id', $faculty->id)->exists()) {
            return;
        }
        self::query()->create([
            'faculty_id' => $faculty->id,
            'effective_from' => '2000-01-01',
            'min_daily_duty_minutes' => (int) ($faculty->getOriginal('min_daily_duty_minutes') ?? 480),
            'monitoring_enabled' => (bool) ($faculty->getOriginal('monitoring_enabled') ?? true),
            'include_in_low_duty_audit' => (bool) ($faculty->getOriginal('include_in_low_duty_audit') ?? true),
            'is_hod_excluded' => (bool) ($faculty->getOriginal('is_hod_excluded') ?? false),
            'created_by_user_id' => $actorId,
        ]);
        self::clearMemo();
    }

    public static function recordForDate(Faculty $faculty, ?string $effectiveFrom = null, ?int $actorId = null): void
    {
        if (! $faculty->exists || ! SchemaMemo::hasTable('faculty_norm_snapshots')) {
            return;
        }
        $date = $effectiveFrom ?: now('Asia/Kolkata')->toDateString();
        $attrs = [
            'min_daily_duty_minutes' => (int) ($faculty->min_daily_duty_minutes ?? 480),
            'monitoring_enabled' => (bool) ($faculty->monitoring_enabled ?? true),
            'include_in_low_duty_audit' => (bool) ($faculty->include_in_low_duty_audit ?? true),
            'is_hod_excluded' => (bool) ($faculty->is_hod_excluded ?? false),
            'created_by_user_id' => $actorId,
        ];
        $existing = DateFilter::eq(self::query()->where('faculty_id', $faculty->id), 'effective_from', $date)->first();
        if ($existing !== null) {
            $existing->update($attrs);
        } else {
            self::query()->create(array_merge([
                'faculty_id' => $faculty->id,
                'effective_from' => $date,
            ], $attrs));
        }
        self::clearMemo();
    }
}
