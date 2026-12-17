<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

final class PenaltyRule extends Model
{
    protected $fillable = [
        'code',
        'name',
        'category',
        'default_points',
        'is_automated',
        'min_late_minutes',
        'max_late_minutes',
        'description',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'default_points' => 'integer',
            'is_automated' => 'boolean',
            'min_late_minutes' => 'integer',
            'max_late_minutes' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public static function hasMinuteRangeColumns(): bool
    {
        return Schema::hasColumn('penalty_rules', 'min_late_minutes')
            && Schema::hasColumn('penalty_rules', 'max_late_minutes');
    }

    public static function ensureDefaults(): void
    {
        if (! Schema::hasTable('penalty_rules')) {
            return;
        }

        $hasRanges = self::hasMinuteRangeColumns();
        $defaults = [
            ['code' => 'LATE_5M', 'name' => 'Late Arrival (5–9 min)', 'category' => 'PUNCTUALITY', 'default_points' => 2, 'is_automated' => true, 'min_late_minutes' => 5, 'max_late_minutes' => 9, 'description' => 'Auto-recorded when verified entry falls inside this late-minute range.', 'sort_order' => 10],
            ['code' => 'LATE_10M', 'name' => 'Late Arrival (10–19 min)', 'category' => 'PUNCTUALITY', 'default_points' => 3, 'is_automated' => true, 'min_late_minutes' => 10, 'max_late_minutes' => 19, 'description' => 'Auto-recorded when verified entry falls inside this late-minute range.', 'sort_order' => 20],
            ['code' => 'LATE_20M', 'name' => 'Late Arrival (20+ min)', 'category' => 'PUNCTUALITY', 'default_points' => 5, 'is_automated' => true, 'min_late_minutes' => 20, 'max_late_minutes' => null, 'description' => 'Auto-recorded when verified entry meets or exceeds min late minutes.', 'sort_order' => 30],
            ['code' => 'DC_LATE', 'name' => 'Late in Allotted Doubt Counter', 'category' => 'PUNCTUALITY', 'default_points' => 2, 'is_automated' => false, 'description' => 'Late arrival to assigned Doubt Counter duty.', 'sort_order' => 35],
            ['code' => 'UNIFORM_MISSING', 'name' => 'Uniform Not Worn', 'category' => 'DISCIPLINE', 'default_points' => 2, 'is_automated' => false, 'description' => 'Entered by Academic Head when dress code is missed.', 'sort_order' => 40],
            ['code' => 'ID_CARD_MISSING', 'name' => 'ID Card Not Worn', 'category' => 'DISCIPLINE', 'default_points' => 2, 'is_automated' => false, 'description' => 'Campus ID card not worn during duty hours.', 'sort_order' => 45],
            ['code' => 'PAPER_DELAY', 'name' => 'Paper Submission Delay', 'category' => 'ACADEMIC', 'default_points' => 2, 'is_automated' => false, 'description' => 'Entered by Academic Head on late paper/test submission.', 'sort_order' => 50],
            ['code' => 'PAPER_CORRECTION', 'name' => 'Paper / Content Correction (per error)', 'category' => 'ACADEMIC', 'default_points' => 2, 'is_automated' => false, 'description' => 'Multiplied by error count (1=2, 2=4, 3=6 pts).', 'sort_order' => 60],
            ['code' => 'DOUBT_COUNTER_MISS', 'name' => 'Doubt Counter Missed', 'category' => 'ACADEMIC', 'default_points' => 2, 'is_automated' => false, 'description' => 'Assigned doubt counter duty missed without cover.', 'sort_order' => 70],
            ['code' => 'CLASS_MISSED', 'name' => 'Missed Allotted Class', 'category' => 'ACADEMIC', 'default_points' => 2, 'is_automated' => false, 'description' => 'Scheduled morning or regular class missed without cover.', 'sort_order' => 75],
            ['code' => 'DPR_PENDING', 'name' => 'Daily Progress Report (DPR) Pending', 'category' => 'ACADEMIC', 'default_points' => 2, 'is_automated' => false, 'description' => 'Daily progress / EOD teaching report not submitted in time.', 'sort_order' => 80],
            ['code' => 'MOBILE_DC_USAGE', 'name' => 'Mobile Phone Usage at Doubt Counter', 'category' => 'DISCIPLINE', 'default_points' => 2, 'is_automated' => false, 'description' => 'Using mobile phone during active Doubt Counter duty.', 'sort_order' => 85],
        ];

        foreach ($defaults as $row) {
            $payload = $row;
            if (! $hasRanges) {
                unset($payload['min_late_minutes'], $payload['max_late_minutes']);
            }
            $existing = self::query()->firstOrCreate(['code' => $payload['code']], $payload);
            if ($hasRanges && $existing->is_automated && $existing->min_late_minutes === null && array_key_exists('min_late_minutes', $row)) {
                $existing->update([
                    'min_late_minutes' => $row['min_late_minutes'],
                    'max_late_minutes' => $row['max_late_minutes'],
                ]);
            }
        }
    }

    /**
     * Resolve the active automated late-arrival rule matching $lateMins using admin-configured ranges.
     */
    public static function resolveAutoLateRuleForMinutes(int $lateMins): ?self
    {
        if ($lateMins <= 0 || ! Schema::hasTable('penalty_rules')) {
            return null;
        }

        if (! self::hasMinuteRangeColumns()) {
            if ($lateMins < 5) {
                return null;
            }
            $fallbackCode = match (true) {
                $lateMins >= 20 => 'LATE_20M',
                $lateMins >= 10 => 'LATE_10M',
                default => 'LATE_5M',
            };
            $fallback = self::query()->where('code', $fallbackCode)->first();

            return ($fallback !== null && $fallback->is_active) ? $fallback : null;
        }

        $rules = self::query()
            ->where('is_automated', true)
            ->where('is_active', true)
            ->whereNotNull('min_late_minutes')
            ->orderByDesc('min_late_minutes')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        foreach ($rules as $rule) {
            $min = (int) $rule->min_late_minutes;
            $max = $rule->max_late_minutes !== null ? (int) $rule->max_late_minutes : null;
            if ($lateMins >= $min && ($max === null || $lateMins <= $max)) {
                return $rule;
            }
        }

        return null;
    }
}
