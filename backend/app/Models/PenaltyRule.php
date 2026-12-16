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
        'description',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'default_points' => 'integer',
            'is_automated' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public static function ensureDefaults(): void
    {
        if (! Schema::hasTable('penalty_rules')) {
            return;
        }

        $defaults = [
            ['code' => 'LATE_5M', 'name' => 'Late Arrival (5–9 min)', 'category' => 'PUNCTUALITY', 'default_points' => 2, 'is_automated' => true, 'description' => 'Auto-recorded when verified entry is 5–9 min late.', 'sort_order' => 10],
            ['code' => 'LATE_10M', 'name' => 'Late Arrival (10–19 min)', 'category' => 'PUNCTUALITY', 'default_points' => 3, 'is_automated' => true, 'description' => 'Auto-recorded when verified entry is 10–19 min late.', 'sort_order' => 20],
            ['code' => 'LATE_20M', 'name' => 'Late Arrival (20+ min)', 'category' => 'PUNCTUALITY', 'default_points' => 5, 'is_automated' => true, 'description' => 'Auto-recorded when verified entry is 20+ min late.', 'sort_order' => 30],
            ['code' => 'UNIFORM_MISSING', 'name' => 'Uniform Not Worn', 'category' => 'DISCIPLINE', 'default_points' => 2, 'is_automated' => false, 'description' => 'Entered by Academic Head when dress code is missed.', 'sort_order' => 40],
            ['code' => 'PAPER_DELAY', 'name' => 'Paper Submission Delay', 'category' => 'ACADEMIC', 'default_points' => 2, 'is_automated' => false, 'description' => 'Entered by Academic Head on late paper/test submission.', 'sort_order' => 50],
            ['code' => 'PAPER_CORRECTION', 'name' => 'Paper / Content Correction (per error)', 'category' => 'ACADEMIC', 'default_points' => 2, 'is_automated' => false, 'description' => 'Multiplied by error count (1=2, 2=4, 3=6 pts).', 'sort_order' => 60],
            ['code' => 'DOUBT_COUNTER_MISS', 'name' => 'Doubt Counter Missed', 'category' => 'ACADEMIC', 'default_points' => 2, 'is_automated' => false, 'description' => 'Assigned doubt counter duty missed without cover.', 'sort_order' => 70],
        ];

        foreach ($defaults as $row) {
            self::query()->firstOrCreate(['code' => $row['code']], $row);
        }
    }
}
