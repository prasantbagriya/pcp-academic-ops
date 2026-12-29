<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

final class StaffPenaltyRule extends Model
{
    protected $fillable = [
        'code',
        'name',
        'target_role',
        'default_points',
        'description',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'default_points' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * Idempotently seed editable starter fault rules for Floor Incharge, Building Incharge & OCS Scheduler.
     * Kept strictly separate from Teacher's penalty_rules table.
     */
    public static function ensureDefaults(): void
    {
        if (! Schema::hasTable('staff_penalty_rules')) {
            return;
        }

        $defaults = [
            [
                'code' => 'FI_MISSED_WINDOW',
                'name' => 'Missed Floor Entry / Exit Window',
                'target_role' => 'FLOOR_INCHARGE',
                'default_points' => 1,
                'description' => 'Floor entry or exit not submitted within configured floor window.',
                'sort_order' => 10,
            ],
            [
                'code' => 'FI_UNMARKED_SLOT',
                'name' => 'Unmarked / Incomplete Monitoring Slot',
                'target_role' => 'FLOOR_INCHARGE',
                'default_points' => 2,
                'description' => 'Assigned class slot left completely unmarked or exit pending.',
                'sort_order' => 20,
            ],
            [
                'code' => 'FI_DUTY_PRESENCE',
                'name' => 'Floor Presence / Discipline Non-Compliance',
                'target_role' => 'FLOOR_INCHARGE',
                'default_points' => 2,
                'description' => 'Absent from assigned floor during active batch transitions.',
                'sort_order' => 30,
            ],
            [
                'code' => 'FI_DATA_ACCURACY',
                'name' => 'Inaccurate Entry / Exit Timing Log',
                'target_role' => 'FLOOR_INCHARGE',
                'default_points' => 1,
                'description' => 'Repeated verified timing or status errors flagged in resolutions.',
                'sort_order' => 40,
            ],
            [
                'code' => 'BI_UNCOVERED_FLOOR',
                'name' => 'Uncovered Floor Leave Without Replacement',
                'target_role' => 'BUILDING_INCHARGE',
                'default_points' => 3,
                'description' => 'Approved Floor Incharge leave left without replacement assignment.',
                'sort_order' => 50,
            ],
            [
                'code' => 'BI_OVERSIGHT_DELAY',
                'name' => 'Delayed Oversight Review of Floor Defaults',
                'target_role' => 'BUILDING_INCHARGE',
                'default_points' => 2,
                'description' => 'Open building defaults/alerts not reviewed or followed up timely.',
                'sort_order' => 60,
            ],
            [
                'code' => 'BI_COMPLIANCE_GAP',
                'name' => 'Weekly Building Compliance Gap',
                'target_role' => 'BUILDING_INCHARGE',
                'default_points' => 3,
                'description' => 'Repeated unaddressed compliance gaps in building weekly report.',
                'sort_order' => 70,
            ],
            [
                'code' => 'OCS_LATE_PUBLISH',
                'name' => 'Delayed OCS Timetable Publication',
                'target_role' => 'SCHEDULER',
                'default_points' => 2,
                'description' => 'Daily or weekly OCS schedule published past cutoff time.',
                'sort_order' => 80,
            ],
            [
                'code' => 'OCS_SCHEDULE_CLASH',
                'name' => 'Published Faculty / Room / Batch Clash',
                'target_role' => 'SCHEDULER',
                'default_points' => 3,
                'description' => 'Overlapping clash published live in timetable.',
                'sort_order' => 90,
            ],
            [
                'code' => 'OCS_ROOM_MAPPING',
                'name' => 'Wrong / Unmapped Room-Floor Assignment',
                'target_role' => 'SCHEDULER',
                'default_points' => 1,
                'description' => 'Active class scheduled in unmapped or incorrect physical floor.',
                'sort_order' => 100,
            ],
            [
                'code' => 'OCS_UNCOMMUNICATED_CHANGE',
                'name' => 'Uncommunicated Last-Minute Schedule Change',
                'target_role' => 'SCHEDULER',
                'default_points' => 2,
                'description' => 'Last-minute timetable edit without prior approval or alert.',
                'sort_order' => 110,
            ],
        ];

        foreach ($defaults as $row) {
            self::query()->firstOrCreate(
                ['code' => $row['code']],
                [
                    'name' => $row['name'],
                    'target_role' => $row['target_role'],
                    'default_points' => $row['default_points'],
                    'description' => $row['description'],
                    'is_active' => true,
                    'sort_order' => $row['sort_order'],
                ],
            );
        }
    }
}
