<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('operational_policy_snapshots')) {
            Schema::create('operational_policy_snapshots', function (Blueprint $table): void {
                $table->id();
                $table->date('effective_from')->index();
                $table->json('policy_json');
                $table->json('wing_policies_json')->nullable();
                $table->foreignId('created_by_user_id')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();
                $table->string('note', 255)->nullable();
                $table->timestamps();
            });
        }

        // Additive baseline seed from the existing live policy row (if present) so all prior
        // dates remain locked to pre-change rules when future edits are saved.
        if (
            Schema::hasTable('operational_policies')
            && DB::table('operational_policy_snapshots')->count() === 0
        ) {
            $existing = DB::table('operational_policies')->orderBy('id')->first();
            if ($existing !== null) {
                $ruleKeys = [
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
                ];
                $policyArr = [];
                foreach ($ruleKeys as $key) {
                    if (property_exists($existing, $key)) {
                        $policyArr[$key] = $existing->{$key};
                    }
                }

                $wingMap = [];
                if (Schema::hasTable('campuses')) {
                    $wingCols = ['id', 'lunch_window_start', 'lunch_window_end', 'lunch_break_enabled', 'mid_break_max_minutes', 'cross_wing_transit_max_minutes', 'lunch_break_late_alert_minutes'];
                    if (Schema::hasColumn('campuses', 'default_period_minutes')) {
                        $wingCols[] = 'default_period_minutes';
                    }
                    foreach (DB::table('campuses')->get($wingCols) as $c) {
                        $wingMap[(string) $c->id] = [
                            'lunch_window_start' => $c->lunch_window_start,
                            'lunch_window_end' => $c->lunch_window_end,
                            'lunch_break_enabled' => $c->lunch_break_enabled === null ? null : (bool) $c->lunch_break_enabled,
                            'mid_break_max_minutes' => $c->mid_break_max_minutes === null ? null : (int) $c->mid_break_max_minutes,
                            'cross_wing_transit_max_minutes' => $c->cross_wing_transit_max_minutes === null ? null : (int) $c->cross_wing_transit_max_minutes,
                            'lunch_break_late_alert_minutes' => $c->lunch_break_late_alert_minutes === null ? null : (int) $c->lunch_break_late_alert_minutes,
                            'default_period_minutes' => property_exists($c, 'default_period_minutes') && $c->default_period_minutes !== null
                                ? (int) $c->default_period_minutes
                                : null,
                        ];
                    }
                }

                DB::table('operational_policy_snapshots')->insert([
                    'effective_from' => '2000-01-01',
                    'policy_json' => json_encode($policyArr, JSON_UNESCAPED_SLASHES),
                    'wing_policies_json' => json_encode($wingMap, JSON_UNESCAPED_SLASHES),
                    'created_by_user_id' => $existing->updated_by_user_id ?? null,
                    'note' => 'Baseline snapshot captured prior to forward-only policy versioning.',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('operational_policy_snapshots');
    }
};
