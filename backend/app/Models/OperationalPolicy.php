<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class OperationalPolicy extends Model
{
    protected $fillable = [
        'lunch_window_start',
        'lunch_window_end',
        'lunch_break_enabled',
        'mid_break_max_minutes',
        'cross_wing_transit_max_minutes',
        'lunch_break_late_alert_minutes',
        'single_class_late_flag_minutes',
        'weekly_late_days_threshold',
        'weekly_late_total_minutes_threshold',
        'weekly_flag_require_both',
        'floor_submission_window_minutes',
        'daily_publish_time',
        'auto_publish_enabled',
        'penalty_points_per_half_cl',
        'penalty_cycle_day',
        'show_emp_in_pdf',
        'require_room_to_publish',
        'updated_by_user_id',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'web_push_vapid_private_key',
        'web_push_vapid_public_key',
    ];

    protected function casts(): array
    {
        return [
            'lunch_break_enabled' => 'boolean',
            'mid_break_max_minutes' => 'integer',
            'cross_wing_transit_max_minutes' => 'integer',
            'lunch_break_late_alert_minutes' => 'integer',
            'single_class_late_flag_minutes' => 'integer',
            'weekly_late_days_threshold' => 'integer',
            'weekly_late_total_minutes_threshold' => 'integer',
            'weekly_flag_require_both' => 'boolean',
            'floor_submission_window_minutes' => 'integer',
            'auto_publish_enabled' => 'boolean',
            'penalty_points_per_half_cl' => 'integer',
            'penalty_cycle_day' => 'integer',
            'show_emp_in_pdf' => 'boolean',
            'require_room_to_publish' => 'boolean',
        ];
    }

    public static function current(): self
    {
        $existing = self::query()->orderBy('id')->first();
        if ($existing !== null) {
            return $existing;
        }

        return self::query()->create([
            'lunch_window_start' => '13:00',
            'lunch_window_end' => '13:40',
            'lunch_break_enabled' => true,
            'mid_break_max_minutes' => 40,
            'cross_wing_transit_max_minutes' => 20,
            'lunch_break_late_alert_minutes' => 5,
            'single_class_late_flag_minutes' => 5,
            'weekly_late_days_threshold' => 3,
            'weekly_late_total_minutes_threshold' => 8,
            'weekly_flag_require_both' => false,
            'floor_submission_window_minutes' => 30,
            'daily_publish_time' => '18:00',
            'auto_publish_enabled' => true,
            'penalty_points_per_half_cl' => 9,
            'penalty_cycle_day' => 10,
            'show_emp_in_pdf' => false,
            'require_room_to_publish' => true,
        ]);
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }
}
