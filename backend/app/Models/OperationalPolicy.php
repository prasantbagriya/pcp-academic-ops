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
        'scheduler_submission_cutoff',
        'eod_on_time_cutoff',
        'eod_deadline_mode',
        'eod_after_last_class_minutes',
        'auto_publish_enabled',
        'cl_deduction_enabled',
        'staff_cl_deduction_enabled',
        'staff_penalty_points_per_half_cl',
        'staff_penalty_cl_step',
        'staff_penalty_carry_forward_enabled',
        'staff_penalty_cycle_day',
        'penalty_points_per_half_cl',
        'penalty_cl_step',
        'penalty_carry_forward_enabled',
        'penalty_cycle_day',
        'ca_dispatch_day',
        'ca_dispatch_time',
        'auto_send_ca_enabled',
        'auto_notice_on_late_approval',
        'dsp_slip_alert_lectures',
        'dsp_slip_alert_days',
        'default_period_minutes',
        'dsp_require_delay_reason',
        'dsp_auto_shift_holiday',
        'dsp_auto_shift_leave',
        'dsp_penalize_unexcused_lag',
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
            'eod_after_last_class_minutes' => 'integer',
            'auto_publish_enabled' => 'boolean',
            'cl_deduction_enabled' => 'boolean',
            'staff_cl_deduction_enabled' => 'boolean',
            'staff_penalty_points_per_half_cl' => 'integer',
            'staff_penalty_cl_step' => 'float',
            'staff_penalty_carry_forward_enabled' => 'boolean',
            'staff_penalty_cycle_day' => 'integer',
            'penalty_points_per_half_cl' => 'integer',
            'penalty_cl_step' => 'float',
            'penalty_carry_forward_enabled' => 'boolean',
            'penalty_cycle_day' => 'integer',
            'ca_dispatch_day' => 'integer',
            'auto_send_ca_enabled' => 'boolean',
            'auto_notice_on_late_approval' => 'boolean',
            'dsp_slip_alert_lectures' => 'integer',
            'dsp_slip_alert_days' => 'integer',
            'default_period_minutes' => 'integer',
            'dsp_require_delay_reason' => 'boolean',
            'dsp_auto_shift_holiday' => 'boolean',
            'dsp_auto_shift_leave' => 'boolean',
            'dsp_penalize_unexcused_lag' => 'boolean',
            'show_emp_in_pdf' => 'boolean',
            'require_room_to_publish' => 'boolean',
        ];
    }

    private const MEMO_KEY = 'pcp.memo.operational_policy';

    protected static function booted(): void
    {
        $clearMemo = static function (): void {
            if (app()->bound(self::MEMO_KEY)) {
                app()->forgetInstance(self::MEMO_KEY);
            }
            if (app()->bound('pcp.memo.default_period_minutes')) {
                app()->forgetInstance('pcp.memo.default_period_minutes');
            }
        };

        static::saved($clearMemo);
        static::deleted($clearMemo);
    }

    public static function current(): self
    {
        if (app()->bound(self::MEMO_KEY)) {
            /** @var self $cached */
            $cached = app()->make(self::MEMO_KEY);
            if ($cached->exists) {
                return $cached;
            }
        }

        $existing = self::query()->orderBy('id')->first();
        if ($existing !== null) {
            app()->instance(self::MEMO_KEY, $existing);

            return $existing;
        }

        $created = self::query()->create([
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
            'scheduler_submission_cutoff' => '17:00',
            'eod_on_time_cutoff' => '23:59',
            'eod_deadline_mode' => 'FIXED_CUTOFF',
            'eod_after_last_class_minutes' => 60,
            'auto_publish_enabled' => true,
            'cl_deduction_enabled' => true,
            'staff_cl_deduction_enabled' => false,
            'staff_penalty_points_per_half_cl' => 9,
            'staff_penalty_cl_step' => 0.50,
            'staff_penalty_carry_forward_enabled' => true,
            'staff_penalty_cycle_day' => 10,
            'penalty_points_per_half_cl' => 9,
            'penalty_cl_step' => 0.50,
            'penalty_carry_forward_enabled' => true,
            'penalty_cycle_day' => 10,
            'ca_dispatch_day' => 1,
            'ca_dispatch_time' => '09:00',
            'auto_send_ca_enabled' => true,
            'dsp_slip_alert_lectures' => 2,
            'dsp_slip_alert_days' => 2,
            'default_period_minutes' => 80,
            'dsp_require_delay_reason' => true,
            'dsp_auto_shift_holiday' => true,
            'dsp_auto_shift_leave' => true,
            'dsp_penalize_unexcused_lag' => false,
            'show_emp_in_pdf' => false,
            'require_room_to_publish' => true,
        ]);

        app()->instance(self::MEMO_KEY, $created);

        return $created;
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }
}
