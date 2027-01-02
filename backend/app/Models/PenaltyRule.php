<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Support\SchemaMemo;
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

    private const DEFAULTS_MEMO_KEY = 'pcp.memo.penalty_rules_defaults_ready';

    protected static function booted(): void
    {
        $clearMemo = static function (): void {
            if (app()->bound(self::DEFAULTS_MEMO_KEY)) {
                app()->forgetInstance(self::DEFAULTS_MEMO_KEY);
            }
        };

        static::saved($clearMemo);
        static::deleted($clearMemo);
    }

    public static function hasMinuteRangeColumns(): bool
    {
        return SchemaMemo::hasColumn('penalty_rules', 'min_late_minutes')
            && SchemaMemo::hasColumn('penalty_rules', 'max_late_minutes');
    }

    public static function ensureDefaults(): void
    {
        if (app()->bound(self::DEFAULTS_MEMO_KEY)) {
            return;
        }

        if (! SchemaMemo::hasTable('penalty_rules')) {
            return;
        }

        $hasRanges = self::hasMinuteRangeColumns();
        $defaults = [
            ['code' => 'LATE_5M', 'name' => 'Late Entry to Class - Tier A (05–10 min)', 'category' => 'PUNCTUALITY', 'default_points' => 3, 'is_automated' => true, 'min_late_minutes' => 5, 'max_late_minutes' => 10, 'description' => 'Faculty enters class 1–10 minutes after scheduled start. Small disruption, recoverable.', 'sort_order' => 10],
            ['code' => 'LATE_10M', 'name' => 'Late Entry to Class - Tier B (11–30 min)', 'category' => 'PUNCTUALITY', 'default_points' => 4, 'is_automated' => true, 'min_late_minutes' => 11, 'max_late_minutes' => 30, 'description' => 'Faculty enters class 11–30 minutes late. Meaningful loss of teaching time.', 'sort_order' => 20],
            ['code' => 'LATE_20M', 'name' => 'Late Entry to Class - Tier C (>30 min / class missed)', 'category' => 'PUNCTUALITY', 'default_points' => 5, 'is_automated' => true, 'min_late_minutes' => 31, 'max_late_minutes' => null, 'description' => 'Faculty over 30 min late or class effectively missed. Direct academic loss to students.', 'sort_order' => 30],
            ['code' => 'DC_LATE', 'name' => 'Late in Allotted Doubt Counter', 'category' => 'PUNCTUALITY', 'default_points' => 3, 'is_automated' => false, 'description' => 'Late arrival to assigned Doubt Counter duty (Tier A punctuality).', 'sort_order' => 35],
            ['code' => 'PAPER_CORRECTION', 'name' => 'Error/Correction in Question Paper (1 Correction)', 'category' => 'ACADEMIC', 'default_points' => 2, 'is_automated' => false, 'description' => '1 factual/typo/answer-key error needing correction. Tiered: 1→2, 2→3, 3→4, 4→5, 5+→10 pts.', 'sort_order' => 40],
            ['code' => 'PAPER_CORRECTION_2', 'name' => 'Error/Correction in Question Paper (2 Corrections)', 'category' => 'ACADEMIC', 'default_points' => 3, 'is_automated' => false, 'description' => '2 errors in printed/circulated paper needing correction. Affects exam validity and student trust.', 'sort_order' => 42],
            ['code' => 'PAPER_CORRECTION_3', 'name' => 'Error/Correction in Question Paper (3 Corrections)', 'category' => 'ACADEMIC', 'default_points' => 4, 'is_automated' => false, 'description' => '3 errors in printed/circulated paper needing correction. Affects exam validity and student trust.', 'sort_order' => 44],
            ['code' => 'PAPER_CORRECTION_4', 'name' => 'Error/Correction in Question Paper (4 Corrections)', 'category' => 'ACADEMIC', 'default_points' => 5, 'is_automated' => false, 'description' => '4 errors in printed/circulated paper needing correction. Affects exam validity and student trust.', 'sort_order' => 46],
            ['code' => 'PAPER_CORRECTION_5_PLUS', 'name' => 'Error/Correction in Question Paper (5 or more Corrections)', 'category' => 'ACADEMIC', 'default_points' => 10, 'is_automated' => false, 'description' => '5 or more errors in printed/circulated paper needing correction. Affects exam validity and student trust.', 'sort_order' => 48],
            ['code' => 'DPR_PENDING', 'name' => 'DPR Not Filled', 'category' => 'ACADEMIC', 'default_points' => 1, 'is_automated' => false, 'description' => 'Daily Progress Report not filled for the day/class. Admin/tracking lapse.', 'sort_order' => 50],
            ['code' => 'DOUBT_COUNTER_MISS', 'name' => 'Absent at Doubt Counter (DC) without prior approval', 'category' => 'ACADEMIC', 'default_points' => 3, 'is_automated' => false, 'description' => 'Faculty does not report for assigned Doubt Counter duty, no leave taken.', 'sort_order' => 55],
            ['code' => 'CLASS_MISSED', 'name' => 'Missed Allotted Class (>30 min / class missed)', 'category' => 'ACADEMIC', 'default_points' => 5, 'is_automated' => false, 'description' => 'Scheduled class missed without prior approval. Direct academic loss to students.', 'sort_order' => 60],
            ['code' => 'PAPER_DELAY', 'name' => 'Paper Submission Delay - Tier A (under 1 day late)', 'category' => 'ACADEMIC', 'default_points' => 1, 'is_automated' => false, 'description' => 'Question paper / evaluation submitted up to 1 day after deadline.', 'sort_order' => 65],
            ['code' => 'PAPER_DELAY_OVER_1D', 'name' => 'Paper Submission Delay - Tier B (over 1 day late)', 'category' => 'ACADEMIC', 'default_points' => 3, 'is_automated' => false, 'description' => 'Question paper / evaluation submitted more than 1 day after deadline.', 'sort_order' => 68],
            ['code' => 'MOBILE_DC_USAGE', 'name' => 'Mobile Phone Use in Class / Doubt Counter', 'category' => 'DISCIPLINE', 'default_points' => 1, 'is_automated' => false, 'description' => 'Personal phone used while teaching or during DC duty.', 'sort_order' => 75],
            ['code' => 'UNIFORM_MISSING', 'name' => 'Uniform / Dress Code / I-Card Violation', 'category' => 'DISCIPLINE', 'default_points' => 1, 'is_automated' => false, 'description' => 'Faculty not in prescribed institute dress code.', 'sort_order' => 80],
            ['code' => 'ID_CARD_MISSING', 'name' => 'ID Card Not Worn (Dress Code Violation)', 'category' => 'DISCIPLINE', 'default_points' => 1, 'is_automated' => false, 'description' => 'Campus ID card not worn during duty hours.', 'sort_order' => 82],
            ['code' => 'OTHER_DISCRETION', 'name' => 'Other (Academic Head discretion, 1–10 pts)', 'category' => 'OTHER', 'default_points' => 1, 'is_automated' => false, 'description' => 'Any offense not listed above — points assigned manually (1–10 range) by Academic Head.', 'sort_order' => 95],
        ];

        $existingByCode = self::query()->get()->keyBy('code');

        foreach ($defaults as $row) {
            $payload = $row;
            if (! $hasRanges) {
                unset($payload['min_late_minutes'], $payload['max_late_minutes']);
            }
            $existing = $existingByCode->get($payload['code']);
            if ($existing === null) {
                self::query()->firstOrCreate(['code' => $payload['code']], $payload);
                continue;
            }
            if ($hasRanges && $existing->is_automated && $existing->min_late_minutes === null && array_key_exists('min_late_minutes', $row)) {
                $existing->update([
                    'min_late_minutes' => $row['min_late_minutes'],
                    'max_late_minutes' => $row['max_late_minutes'],
                ]);
            }
        }

        app()->instance(self::DEFAULTS_MEMO_KEY, true);
    }

    /**
     * Resolve the exact PDF tiered Question Paper Correction rule for $correctionCount (1→2, 2→3, 3→4, 4→5, 5+→10).
     */
    public static function resolvePaperCorrectionTier(int $correctionCount): ?self
    {
        if (! SchemaMemo::hasTable('penalty_rules')) {
            return null;
        }
        self::ensureDefaults();

        $code = match (true) {
            $correctionCount >= 5 => 'PAPER_CORRECTION_5_PLUS',
            $correctionCount === 4 => 'PAPER_CORRECTION_4',
            $correctionCount === 3 => 'PAPER_CORRECTION_3',
            $correctionCount === 2 => 'PAPER_CORRECTION_2',
            default => 'PAPER_CORRECTION',
        };

        return self::query()->where('code', $code)->first();
    }

    public static function isPaperCorrectionTierCode(?string $code): bool
    {
        return is_string($code) && str_starts_with(strtoupper(trim($code)), 'PAPER_CORRECTION');
    }

    /**
     * Resolve the active automated late-arrival rule matching $lateMins using admin-configured ranges.
     * When `$dateYmd` is provided, resolves against the forward-only rule snapshot effective on that date.
     */
    public static function resolveAutoLateRuleForMinutes(int $lateMins, ?string $dateYmd = null): ?self
    {
        if ($lateMins <= 0 || ! SchemaMemo::hasTable('penalty_rules')) {
            return null;
        }

        if ($dateYmd !== null) {
            $snap = OperationalPolicy::penaltyRulesSnapshotForDate($dateYmd);
            if ($snap !== null) {
                $candidates = array_values(array_filter(
                    $snap,
                    static fn (array $r): bool => (bool) ($r['is_automated'] ?? false)
                        && (bool) ($r['is_active'] ?? false)
                        && isset($r['min_late_minutes']) && $r['min_late_minutes'] !== null,
                ));
                usort($candidates, static function (array $a, array $b): int {
                    $cmp = ((int) $b['min_late_minutes']) <=> ((int) $a['min_late_minutes']);
                    if ($cmp !== 0) {
                        return $cmp;
                    }

                    return ((int) ($a['sort_order'] ?? 50)) <=> ((int) ($b['sort_order'] ?? 50));
                });

                foreach ($candidates as $r) {
                    $min = (int) $r['min_late_minutes'];
                    $max = array_key_exists('max_late_minutes', $r) && $r['max_late_minutes'] !== null
                        ? (int) $r['max_late_minutes']
                        : null;
                    if ($lateMins >= $min && ($max === null || $lateMins <= $max)) {
                        $model = self::query()->find((int) ($r['id'] ?? 0))
                            ?? self::query()->where('code', (string) ($r['code'] ?? ''))->first()
                            ?? new self();
                        $model->forceFill([
                            'code' => (string) ($r['code'] ?? $model->code),
                            'name' => (string) ($r['name'] ?? $model->name),
                            'category' => (string) ($r['category'] ?? $model->category ?? 'PUNCTUALITY'),
                            'default_points' => (int) ($r['default_points'] ?? $model->default_points ?? 1),
                            'is_automated' => true,
                            'min_late_minutes' => $min,
                            'max_late_minutes' => $max,
                            'is_active' => true,
                        ]);

                        return $model;
                    }
                }

                return null;
            }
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
