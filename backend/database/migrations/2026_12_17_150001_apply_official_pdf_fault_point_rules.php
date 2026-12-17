<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('penalty_rules')) {
            return;
        }

        $hasRanges = Schema::hasColumn('penalty_rules', 'min_late_minutes')
            && Schema::hasColumn('penalty_rules', 'max_late_minutes');
        $now = now();

        $officialRules = [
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

        foreach ($officialRules as $row) {
            $update = [
                'name' => $row['name'],
                'category' => $row['category'],
                'default_points' => $row['default_points'],
                'is_automated' => $row['is_automated'],
                'description' => $row['description'],
                'sort_order' => $row['sort_order'],
                'is_active' => true,
                'updated_at' => $now,
            ];
            if ($hasRanges && array_key_exists('min_late_minutes', $row)) {
                $update['min_late_minutes'] = $row['min_late_minutes'];
                $update['max_late_minutes'] = $row['max_late_minutes'];
            }

            $existing = DB::table('penalty_rules')->where('code', $row['code'])->first();
            if ($existing !== null) {
                DB::table('penalty_rules')->where('id', $existing->id)->update($update);
            } else {
                DB::table('penalty_rules')->insert([
                    'code' => $row['code'],
                    ...$update,
                    'created_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Additive & safe rule-update migration per Repository Database Protection Policy.
    }
};
