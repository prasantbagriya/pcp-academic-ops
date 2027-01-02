<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\ScheduleStatus;
use App\Http\Controllers\Controller;
use App\Models\AuditTrail;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\OcsSlot;
use App\Models\OperationalPolicy;
use App\Models\TeacherPunctualityFlag;
use App\Models\WingTimeSlot;
use App\Models\WingTimeSlotReplacement;
use App\Services\ClashDetectionService;
use App\Services\DualNotificationService;
use App\Services\PunctualityGovernanceService;
use App\Services\ResolutionWindowService;
use App\Support\DateFilter;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class SettingsAndGovernanceController extends Controller
{
    public function __construct(
        private readonly PunctualityGovernanceService $governanceService,
        private readonly ResolutionWindowService $windowService,
        private readonly DualNotificationService $notificationService,
    ) {}

    public function showSettings(Request $request): JsonResponse
    {
        if ($request->user()->isSupportOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Support Owner accounts cannot access institutional policy settings.',
            ], 403);
        }

        $policy = OperationalPolicy::current()->loadMissing('updatedBy:id,name');
        $effectiveToday = OperationalPolicy::forDate(now('Asia/Kolkata')->toDateString());
        $effectiveToday->setRelation('updatedBy', $policy->updatedBy);
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();

        $payload = $this->serializePolicyResponse($effectiveToday, $wingCampusIds);
        if (! $request->user()->isSuperAdmin()) {
            unset(
                $payload['updated_by'],
                $payload['scheduled_changes'],
                $payload['staff_cl_deduction_enabled'],
                $payload['staff_penalty_points_per_half_cl'],
                $payload['staff_penalty_cl_step'],
                $payload['staff_penalty_carry_forward_enabled'],
                $payload['staff_penalty_cycle_day'],
                $payload['ca_dispatch_day'],
                $payload['ca_dispatch_time'],
                $payload['auto_send_ca_enabled'],
                $payload['auto_notice_on_late_approval'],
                $payload['dsp_penalize_unexcused_lag'],
            );
        }

        return response()->json([
            'success' => true,
            'data' => $payload,
        ]);
    }

    public function showAdminSettings(Request $request): JsonResponse
    {
        if (! $request->user()->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Settings & Policies is restricted exclusively to Super Admin.',
            ], 403);
        }

        return $this->showSettings($request);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        if (! $request->user()->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Super Admin can modify institutional or wing policy thresholds.',
            ], 403);
        }

        $todayIst = now('Asia/Kolkata')->toDateString();
        $data = $request->validate([
            'effective_from' => ['nullable', 'date_format:Y-m-d', "after_or_equal:{$todayIst}"],
            'policy_change_note' => ['nullable', 'string', 'max:255'],
            'lunch_window_start' => ['required', 'date_format:H:i'],
            'lunch_window_end' => ['required', 'date_format:H:i', 'after:lunch_window_start'],
            'lunch_break_enabled' => ['sometimes', 'boolean'],
            'mid_break_max_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:180'],
            'cross_wing_transit_max_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:120'],
            'lunch_break_late_alert_minutes' => ['required', 'integer', 'min:1', 'max:60'],
            'single_class_late_flag_minutes' => ['required', 'integer', 'min:1', 'max:60'],
            'weekly_late_days_threshold' => ['required', 'integer', 'min:1', 'max:7'],
            'weekly_late_total_minutes_threshold' => ['required', 'integer', 'min:1', 'max:300'],
            'weekly_flag_require_both' => ['sometimes', 'boolean'],
            'floor_submission_window_minutes' => ['sometimes', 'integer', 'min:5', 'max:1440'],
            'daily_publish_time' => ['sometimes', 'date_format:H:i'],
            'scheduler_submission_cutoff' => ['sometimes', 'date_format:H:i'],
            'eod_on_time_cutoff' => ['sometimes', 'date_format:H:i'],
            'eod_deadline_mode' => ['sometimes', 'string', \Illuminate\Validation\Rule::in(['FIXED_CUTOFF', 'AFTER_LAST_CLASS'])],
            'eod_after_last_class_minutes' => ['sometimes', 'integer', 'min:5', 'max:720'],
            'auto_publish_enabled' => ['sometimes', 'boolean'],
            'cl_deduction_enabled' => ['sometimes', 'boolean'],
            'staff_cl_deduction_enabled' => ['sometimes', 'boolean'],
            'staff_penalty_points_per_half_cl' => ['sometimes', 'integer', 'min:0', 'max:50'],
            'staff_penalty_cl_step' => ['sometimes', 'numeric', 'min:0', 'max:5'],
            'staff_penalty_carry_forward_enabled' => ['sometimes', 'boolean'],
            'staff_penalty_cycle_day' => ['sometimes', 'integer', 'min:0', 'max:28'],
            'penalty_points_per_half_cl' => ['sometimes', 'integer', 'min:0', 'max:50'],
            'penalty_cl_step' => ['sometimes', 'numeric', 'min:0', 'max:5'],
            'penalty_carry_forward_enabled' => ['sometimes', 'boolean'],
            'penalty_cycle_day' => ['sometimes', 'integer', 'min:0', 'max:28'],
            'ca_dispatch_day' => ['sometimes', 'integer', 'min:0', 'max:28'],
            'ca_dispatch_time' => ['sometimes', 'date_format:H:i'],
            'auto_send_ca_enabled' => ['sometimes', 'boolean'],
            'auto_notice_on_late_approval' => ['sometimes', 'boolean'],
            'dsp_slip_alert_lectures' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'dsp_slip_alert_days' => ['sometimes', 'integer', 'min:1', 'max:30'],
            'default_period_minutes' => ['sometimes', 'integer', 'min:20', 'max:240'],
            'dsp_require_delay_reason' => ['sometimes', 'boolean'],
            'dsp_auto_shift_holiday' => ['sometimes', 'boolean'],
            'dsp_auto_shift_leave' => ['sometimes', 'boolean'],
            'dsp_penalize_unexcused_lag' => ['sometimes', 'boolean'],
            'show_emp_in_pdf' => ['sometimes', 'boolean'],
            'require_room_to_publish' => ['sometimes', 'boolean'],
            'wing_policies' => ['sometimes', 'array'],
            'wing_policies.*.campus_id' => ['required_with:wing_policies', 'integer', 'exists:campuses,id'],
            'wing_policies.*.lunch_window_start' => ['nullable', 'date_format:H:i'],
            'wing_policies.*.lunch_window_end' => ['nullable', 'date_format:H:i'],
            'wing_policies.*.lunch_break_enabled' => ['nullable', 'boolean'],
            'wing_policies.*.mid_break_max_minutes' => ['nullable', 'integer', 'min:0', 'max:180'],
            'wing_policies.*.cross_wing_transit_max_minutes' => ['nullable', 'integer', 'min:0', 'max:120'],
            'wing_policies.*.lunch_break_late_alert_minutes' => ['nullable', 'integer', 'min:1', 'max:60'],
            'wing_policies.*.default_period_minutes' => ['nullable', 'integer', 'min:20', 'max:240'],
        ]);

        $wingInputs = $data['wing_policies'] ?? [];
        foreach ($wingInputs as $wp) {
            $ws = $wp['lunch_window_start'] ?? null;
            $we = $wp['lunch_window_end'] ?? null;
            if (($ws !== null && $we === null) || ($ws === null && $we !== null)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Provide both Lunch Start and Lunch End (or clear both to inherit Global Policy) for every wing.',
                ], 422);
            }
            if ($ws !== null && $we !== null && $we <= $ws) {
                return response()->json([
                    'success' => false,
                    'message' => 'Wing Lunch End must be later than Wing Lunch Start.',
                ], 422);
            }
        }

        $effectiveFrom = ! empty($data['effective_from']) ? (string) $data['effective_from'] : $todayIst;
        $isFutureScheduled = $effectiveFrom > $todayIst;
        $changeNote = isset($data['policy_change_note']) && trim((string) $data['policy_change_note']) !== ''
            ? trim((string) $data['policy_change_note'])
            : ($isFutureScheduled ? "Scheduled policy change effective {$effectiveFrom}" : "Forward-only policy update effective {$effectiveFrom}");

        $policy = OperationalPolicy::current();
        $oldValues = $policy->toArray();

        $nextRuleAttrs = [
            'lunch_window_start' => $data['lunch_window_start'],
            'lunch_window_end' => $data['lunch_window_end'],
            'lunch_break_enabled' => array_key_exists('lunch_break_enabled', $data)
                ? filter_var($data['lunch_break_enabled'], FILTER_VALIDATE_BOOLEAN)
                : ($policy->lunch_break_enabled ?? true),
            'mid_break_max_minutes' => array_key_exists('mid_break_max_minutes', $data) && $data['mid_break_max_minutes'] !== null
                ? (int) $data['mid_break_max_minutes']
                : (int) ($policy->mid_break_max_minutes ?? 40),
            'cross_wing_transit_max_minutes' => array_key_exists('cross_wing_transit_max_minutes', $data) && $data['cross_wing_transit_max_minutes'] !== null
                ? (int) $data['cross_wing_transit_max_minutes']
                : (int) ($policy->cross_wing_transit_max_minutes ?? 20),
            'lunch_break_late_alert_minutes' => (int) $data['lunch_break_late_alert_minutes'],
            'single_class_late_flag_minutes' => (int) $data['single_class_late_flag_minutes'],
            'weekly_late_days_threshold' => (int) $data['weekly_late_days_threshold'],
            'weekly_late_total_minutes_threshold' => (int) $data['weekly_late_total_minutes_threshold'],
            'weekly_flag_require_both' => array_key_exists('weekly_flag_require_both', $data)
                ? filter_var($data['weekly_flag_require_both'], FILTER_VALIDATE_BOOLEAN)
                : $policy->weekly_flag_require_both,
            'floor_submission_window_minutes' => array_key_exists('floor_submission_window_minutes', $data)
                ? (int) $data['floor_submission_window_minutes']
                : ($policy->floor_submission_window_minutes ?? 30),
            'daily_publish_time' => array_key_exists('daily_publish_time', $data)
                ? (string) $data['daily_publish_time']
                : ($policy->daily_publish_time ?? '18:00'),
            'scheduler_submission_cutoff' => Schema::hasColumn('operational_policies', 'scheduler_submission_cutoff')
                ? (array_key_exists('scheduler_submission_cutoff', $data)
                    ? (string) $data['scheduler_submission_cutoff']
                    : ($policy->scheduler_submission_cutoff ?? '17:00'))
                : ($policy->scheduler_submission_cutoff ?? '17:00'),
            'eod_on_time_cutoff' => Schema::hasColumn('operational_policies', 'eod_on_time_cutoff')
                ? (array_key_exists('eod_on_time_cutoff', $data)
                    ? (string) $data['eod_on_time_cutoff']
                    : ($policy->eod_on_time_cutoff ?? '23:59'))
                : ($policy->eod_on_time_cutoff ?? '23:59'),
            'eod_deadline_mode' => Schema::hasColumn('operational_policies', 'eod_deadline_mode')
                ? (array_key_exists('eod_deadline_mode', $data)
                    ? strtoupper((string) $data['eod_deadline_mode'])
                    : ($policy->eod_deadline_mode ?? 'FIXED_CUTOFF'))
                : 'FIXED_CUTOFF',
            'eod_after_last_class_minutes' => Schema::hasColumn('operational_policies', 'eod_after_last_class_minutes')
                ? (array_key_exists('eod_after_last_class_minutes', $data)
                    ? (int) $data['eod_after_last_class_minutes']
                    : (int) ($policy->eod_after_last_class_minutes ?? 60))
                : 60,
            'auto_publish_enabled' => array_key_exists('auto_publish_enabled', $data)
                ? filter_var($data['auto_publish_enabled'], FILTER_VALIDATE_BOOLEAN)
                : ($policy->auto_publish_enabled ?? true),
            'cl_deduction_enabled' => Schema::hasColumn('operational_policies', 'cl_deduction_enabled')
                ? (array_key_exists('cl_deduction_enabled', $data)
                    ? filter_var($data['cl_deduction_enabled'], FILTER_VALIDATE_BOOLEAN)
                    : (bool) ($policy->cl_deduction_enabled ?? true))
                : true,
            'staff_cl_deduction_enabled' => Schema::hasColumn('operational_policies', 'staff_cl_deduction_enabled')
                ? (array_key_exists('staff_cl_deduction_enabled', $data)
                    ? filter_var($data['staff_cl_deduction_enabled'], FILTER_VALIDATE_BOOLEAN)
                    : (bool) ($policy->staff_cl_deduction_enabled ?? false))
                : false,
            'staff_penalty_points_per_half_cl' => Schema::hasColumn('operational_policies', 'staff_penalty_points_per_half_cl')
                ? (array_key_exists('staff_penalty_points_per_half_cl', $data)
                    ? max(1, (int) $data['staff_penalty_points_per_half_cl'] ?: (int) ($policy->staff_penalty_points_per_half_cl ?? 9))
                    : (int) ($policy->staff_penalty_points_per_half_cl ?? 9))
                : 9,
            'staff_penalty_cl_step' => Schema::hasColumn('operational_policies', 'staff_penalty_cl_step')
                ? (array_key_exists('staff_penalty_cl_step', $data)
                    ? ((float) $data['staff_penalty_cl_step'] >= 0.25
                        ? round((float) $data['staff_penalty_cl_step'], 2)
                        : (float) ($policy->staff_penalty_cl_step ?? 0.50))
                    : (float) ($policy->staff_penalty_cl_step ?? 0.50))
                : 0.50,
            'staff_penalty_carry_forward_enabled' => Schema::hasColumn('operational_policies', 'staff_penalty_carry_forward_enabled')
                ? (array_key_exists('staff_penalty_carry_forward_enabled', $data)
                    ? filter_var($data['staff_penalty_carry_forward_enabled'], FILTER_VALIDATE_BOOLEAN)
                    : (bool) ($policy->staff_penalty_carry_forward_enabled ?? true))
                : true,
            'staff_penalty_cycle_day' => Schema::hasColumn('operational_policies', 'staff_penalty_cycle_day')
                ? (array_key_exists('staff_penalty_cycle_day', $data)
                    ? max(1, (int) $data['staff_penalty_cycle_day'] ?: (int) ($policy->staff_penalty_cycle_day ?? 10))
                    : (int) ($policy->staff_penalty_cycle_day ?? 10))
                : 10,
            'penalty_points_per_half_cl' => array_key_exists('penalty_points_per_half_cl', $data)
                ? max(1, (int) $data['penalty_points_per_half_cl'] ?: (int) ($policy->penalty_points_per_half_cl ?? 9))
                : ($policy->penalty_points_per_half_cl ?? 9),
            'penalty_cl_step' => Schema::hasColumn('operational_policies', 'penalty_cl_step')
                ? (array_key_exists('penalty_cl_step', $data)
                    ? ((float) $data['penalty_cl_step'] >= 0.25
                        ? round((float) $data['penalty_cl_step'], 2)
                        : (float) ($policy->penalty_cl_step ?? 0.50))
                    : (float) ($policy->penalty_cl_step ?? 0.50))
                : 0.50,
            'penalty_carry_forward_enabled' => Schema::hasColumn('operational_policies', 'penalty_carry_forward_enabled')
                ? (array_key_exists('penalty_carry_forward_enabled', $data)
                    ? filter_var($data['penalty_carry_forward_enabled'], FILTER_VALIDATE_BOOLEAN)
                    : (bool) ($policy->penalty_carry_forward_enabled ?? true))
                : true,
            'penalty_cycle_day' => array_key_exists('penalty_cycle_day', $data)
                ? max(1, (int) $data['penalty_cycle_day'] ?: (int) ($policy->penalty_cycle_day ?? 10))
                : ($policy->penalty_cycle_day ?? 10),
            'ca_dispatch_day' => Schema::hasColumn('operational_policies', 'ca_dispatch_day')
                ? (array_key_exists('ca_dispatch_day', $data)
                    ? max(1, (int) $data['ca_dispatch_day'] ?: (int) ($policy->ca_dispatch_day ?? 1))
                    : (int) ($policy->ca_dispatch_day ?? 1))
                : 1,
            'ca_dispatch_time' => Schema::hasColumn('operational_policies', 'ca_dispatch_time')
                ? (array_key_exists('ca_dispatch_time', $data)
                    ? (string) $data['ca_dispatch_time']
                    : (string) ($policy->ca_dispatch_time ?? '09:00'))
                : '09:00',
            'auto_send_ca_enabled' => Schema::hasColumn('operational_policies', 'auto_send_ca_enabled')
                ? (array_key_exists('auto_send_ca_enabled', $data)
                    ? filter_var($data['auto_send_ca_enabled'], FILTER_VALIDATE_BOOLEAN)
                    : (bool) ($policy->auto_send_ca_enabled ?? true))
                : true,
            'auto_notice_on_late_approval' => Schema::hasColumn('operational_policies', 'auto_notice_on_late_approval')
                ? (array_key_exists('auto_notice_on_late_approval', $data)
                    ? filter_var($data['auto_notice_on_late_approval'], FILTER_VALIDATE_BOOLEAN)
                    : (bool) ($policy->auto_notice_on_late_approval ?? false))
                : false,
            'dsp_slip_alert_lectures' => Schema::hasColumn('operational_policies', 'dsp_slip_alert_lectures')
                ? (array_key_exists('dsp_slip_alert_lectures', $data)
                    ? (int) $data['dsp_slip_alert_lectures']
                    : (int) ($policy->dsp_slip_alert_lectures ?? 2))
                : 2,
            'dsp_slip_alert_days' => Schema::hasColumn('operational_policies', 'dsp_slip_alert_days')
                ? (array_key_exists('dsp_slip_alert_days', $data)
                    ? (int) $data['dsp_slip_alert_days']
                    : (int) ($policy->dsp_slip_alert_days ?? 2))
                : 2,
            'default_period_minutes' => Schema::hasColumn('operational_policies', 'default_period_minutes')
                ? (array_key_exists('default_period_minutes', $data)
                    ? (int) $data['default_period_minutes']
                    : (int) ($policy->default_period_minutes ?? 80))
                : 80,
            'dsp_require_delay_reason' => Schema::hasColumn('operational_policies', 'dsp_require_delay_reason')
                ? (array_key_exists('dsp_require_delay_reason', $data)
                    ? filter_var($data['dsp_require_delay_reason'], FILTER_VALIDATE_BOOLEAN)
                    : (bool) ($policy->dsp_require_delay_reason ?? true))
                : true,
            'dsp_auto_shift_holiday' => Schema::hasColumn('operational_policies', 'dsp_auto_shift_holiday')
                ? (array_key_exists('dsp_auto_shift_holiday', $data)
                    ? filter_var($data['dsp_auto_shift_holiday'], FILTER_VALIDATE_BOOLEAN)
                    : (bool) ($policy->dsp_auto_shift_holiday ?? true))
                : true,
            'dsp_auto_shift_leave' => Schema::hasColumn('operational_policies', 'dsp_auto_shift_leave')
                ? (array_key_exists('dsp_auto_shift_leave', $data)
                    ? filter_var($data['dsp_auto_shift_leave'], FILTER_VALIDATE_BOOLEAN)
                    : (bool) ($policy->dsp_auto_shift_leave ?? true))
                : true,
            'dsp_penalize_unexcused_lag' => Schema::hasColumn('operational_policies', 'dsp_penalize_unexcused_lag')
                ? (array_key_exists('dsp_penalize_unexcused_lag', $data)
                    ? filter_var($data['dsp_penalize_unexcused_lag'], FILTER_VALIDATE_BOOLEAN)
                    : (bool) ($policy->dsp_penalize_unexcused_lag ?? false))
                : false,
            'show_emp_in_pdf' => array_key_exists('show_emp_in_pdf', $data)
                ? filter_var($data['show_emp_in_pdf'], FILTER_VALIDATE_BOOLEAN)
                : (bool) ($policy->show_emp_in_pdf ?? false),
            'require_room_to_publish' => array_key_exists('require_room_to_publish', $data)
                ? filter_var($data['require_room_to_publish'], FILTER_VALIDATE_BOOLEAN)
                : (bool) ($policy->require_room_to_publish ?? true),
        ];

        DB::transaction(function () use ($request, $policy, $oldValues, $wingInputs, $nextRuleAttrs, $effectiveFrom, $isFutureScheduled, $changeNote): void {
            // Preserve pre-change state as the baseline snapshot before the very first versioned edit.
            OperationalPolicy::ensureBaselineSnapshot($request->user()->id);

            $nextWingMap = OperationalPolicy::wingPoliciesMapForDate($effectiveFrom)
                ?? OperationalPolicy::captureCurrentWingPoliciesMap();
            foreach ($wingInputs as $wp) {
                $cid = (string) ((int) $wp['campus_id']);
                $prevWing = is_array($nextWingMap[$cid] ?? null) ? $nextWingMap[$cid] : [];
                $nextWingMap[$cid] = [
                    'lunch_window_start' => array_key_exists('lunch_window_start', $wp)
                        ? ($wp['lunch_window_start'] ?: null)
                        : ($prevWing['lunch_window_start'] ?? null),
                    'lunch_window_end' => array_key_exists('lunch_window_end', $wp)
                        ? ($wp['lunch_window_end'] ?: null)
                        : ($prevWing['lunch_window_end'] ?? null),
                    'lunch_break_enabled' => array_key_exists('lunch_break_enabled', $wp)
                        ? ($wp['lunch_break_enabled'] === null ? null : filter_var($wp['lunch_break_enabled'], FILTER_VALIDATE_BOOLEAN))
                        : ($prevWing['lunch_break_enabled'] ?? null),
                    'mid_break_max_minutes' => array_key_exists('mid_break_max_minutes', $wp)
                        ? ($wp['mid_break_max_minutes'] !== null ? (int) $wp['mid_break_max_minutes'] : null)
                        : ($prevWing['mid_break_max_minutes'] ?? null),
                    'cross_wing_transit_max_minutes' => array_key_exists('cross_wing_transit_max_minutes', $wp)
                        ? ($wp['cross_wing_transit_max_minutes'] !== null ? (int) $wp['cross_wing_transit_max_minutes'] : null)
                        : ($prevWing['cross_wing_transit_max_minutes'] ?? null),
                    'lunch_break_late_alert_minutes' => array_key_exists('lunch_break_late_alert_minutes', $wp)
                        ? ($wp['lunch_break_late_alert_minutes'] !== null ? (int) $wp['lunch_break_late_alert_minutes'] : null)
                        : ($prevWing['lunch_break_late_alert_minutes'] ?? null),
                    'default_period_minutes' => array_key_exists('default_period_minutes', $wp) && $wp['default_period_minutes'] !== null
                        ? (int) $wp['default_period_minutes']
                        : ($prevWing['default_period_minutes'] ?? null),
                ];
            }

            OperationalPolicy::recordSnapshot(
                effectiveFrom: $effectiveFrom,
                policyJson: $nextRuleAttrs,
                wingMap: $nextWingMap,
                actorId: $request->user()->id,
                note: $changeNote,
            );

            // Apply immediately to live columns only when effective_from is today (future edits stay queued in snapshots).
            if (! $isFutureScheduled) {
                $policy->forceFill([
                    ...$nextRuleAttrs,
                    'updated_by_user_id' => $request->user()->id,
                ])->save();

                foreach ($wingInputs as $wp) {
                    $campus = Campus::query()->find((int) $wp['campus_id']);
                    if ($campus === null) {
                        continue;
                    }
                    $campusPatch = [];
                    if (array_key_exists('lunch_window_start', $wp)) {
                        $campusPatch['lunch_window_start'] = $wp['lunch_window_start'] ?: null;
                    }
                    if (array_key_exists('lunch_window_end', $wp)) {
                        $campusPatch['lunch_window_end'] = $wp['lunch_window_end'] ?: null;
                    }
                    if (array_key_exists('lunch_break_enabled', $wp)) {
                        $campusPatch['lunch_break_enabled'] = $wp['lunch_break_enabled'] === null
                            ? null
                            : filter_var($wp['lunch_break_enabled'], FILTER_VALIDATE_BOOLEAN);
                    }
                    if (array_key_exists('mid_break_max_minutes', $wp)) {
                        $campusPatch['mid_break_max_minutes'] = $wp['mid_break_max_minutes'] !== null
                            ? (int) $wp['mid_break_max_minutes']
                            : null;
                    }
                    if (array_key_exists('cross_wing_transit_max_minutes', $wp)) {
                        $campusPatch['cross_wing_transit_max_minutes'] = $wp['cross_wing_transit_max_minutes'] !== null
                            ? (int) $wp['cross_wing_transit_max_minutes']
                            : null;
                    }
                    if (array_key_exists('lunch_break_late_alert_minutes', $wp)) {
                        $campusPatch['lunch_break_late_alert_minutes'] = $wp['lunch_break_late_alert_minutes'] !== null
                            ? (int) $wp['lunch_break_late_alert_minutes']
                            : null;
                    }
                    if (Schema::hasColumn('campuses', 'default_period_minutes') && array_key_exists('default_period_minutes', $wp)) {
                        $campusPatch['default_period_minutes'] = $wp['default_period_minutes'] !== null
                            ? (int) $wp['default_period_minutes']
                            : null;
                    }
                    if ($campusPatch !== []) {
                        $campus->update($campusPatch);
                    }
                }
            }

            AuditTrail::query()->create([
                'actor_user_id' => $request->user()->id,
                'entity_type' => 'OperationalPolicy',
                'entity_id' => $policy->id,
                'action' => $isFutureScheduled ? 'SCHEDULE_OPERATIONAL_POLICY' : 'UPDATE_OPERATIONAL_POLICY',
                'old_values' => $oldValues,
                'new_values' => array_merge($nextRuleAttrs, [
                    'effective_from' => $effectiveFrom,
                    'wing_policies' => $wingInputs,
                ]),
                'reason' => $changeNote,
            ]);
        });

        $upcomingScheduled = OperationalPolicy::upcomingScheduledSnapshots();
        $futureHint = (! $isFutureScheduled && $upcomingScheduled !== [])
            ? ' Note: '.count($upcomingScheduled).' future scheduled change(s) remain queued starting '.$upcomingScheduled[0]['effective_from'].'.'
            : '';

        return response()->json([
            'success' => true,
            'message' => $isFutureScheduled
                ? "Policy change scheduled effective {$effectiveFrom}. Today & past dates stay unchanged."
                : "Policy & wing settings saved effective {$effectiveFrom}. Past dates stay locked to previous rules.{$futureHint}",
            'data' => $this->serializePolicyResponse($policy->fresh('updatedBy:id,name')),
        ]);
    }

    public function indexPunctualityFlags(Request $request): JsonResponse
    {
        $latestDate = FacultyDprTask::query()->max('schedule_date');
        $defaultTo = $latestDate ? Carbon::parse((string) $latestDate, 'Asia/Kolkata')->toDateString() : now('Asia/Kolkata')->toDateString();
        $rawTo = trim((string) ($request->query('date_to') ?? ''));
        $rawFrom = trim((string) ($request->query('date_from') ?? ''));
        if (($rawTo !== '' && ! Carbon::canBeCreatedFromFormat($rawTo, 'Y-m-d'))
            || ($rawFrom !== '' && ! Carbon::canBeCreatedFromFormat($rawFrom, 'Y-m-d'))) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid date format. Use YYYY-MM-DD.',
            ], 422);
        }
        $dateTo = $rawTo !== '' ? $rawTo : $defaultTo;
        $dateFrom = $rawFrom !== '' ? $rawFrom : Carbon::createFromFormat('Y-m-d', $dateTo, 'Asia/Kolkata')->subDays(6)->toDateString();
        if ($dateFrom > $dateTo) {
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }

        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $facultyId = $request->filled('faculty_id') ? (int) $request->query('faculty_id') : null;
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;

        if ($wingCampusIds !== null && $requestedCampusId !== null && $requestedCampusId > 0 && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin access is restricted to your assigned wing(s).',
            ], 403);
        }

        $campusIds = ($requestedCampusId !== null && $requestedCampusId > 0) ? [$requestedCampusId] : $wingCampusIds;

        $tasksQuery = FacultyDprTask::query()
            ->with(['faculty.homeCampus', 'campus', 'creditCampus', 'monitoringLog'])
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->when($facultyId !== null, fn ($q) => $q->where('faculty_id', $facultyId))
            ->when($campusIds !== null, fn ($q) => $q->whereIn('campus_id', $campusIds))
            ->orderByDesc('schedule_date')
            ->orderBy('start_time');
        $tasks = DateFilter::range($tasksQuery, 'schedule_date', $dateFrom, $dateTo)->get();

        $overview = $this->governanceService->evaluateOverviewFlags($tasks, $dateFrom, $dateTo, $facultyId, $campusIds);
        $overview['date_from'] = $dateFrom;
        $overview['date_to'] = $dateTo;

        return response()->json([
            'success' => true,
            'data' => $overview,
        ]);
    }

    public function storePunctualityFlag(Request $request): JsonResponse
    {
        $data = $request->validate([
            'faculty_id' => ['required', 'integer', 'exists:faculty,id'],
            'flag_scope' => ['required', 'in:SINGLE_LATE,WEEKLY_LATE,LUNCH_LATE,MANUAL'],
            'flag_date' => ['nullable', 'date_format:Y-m-d'],
            'late_days_count' => ['nullable', 'integer', 'min:0', 'max:7'],
            'late_minutes_total' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'trigger_reason' => ['required', 'string', 'min:3', 'max:255'],
            'notify_teacher' => ['sometimes', 'boolean'],
        ]);

        /** @var Faculty $faculty */
        $faculty = Faculty::query()->with(['user.pushSubscriptions', 'campusAssignments'])->findOrFail((int) $data['faculty_id']);
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $flagDate = (string) ($data['flag_date'] ?? now('Asia/Kolkata')->toDateString());
        $win = $this->windowService->windowForDate($flagDate);
        $scopeFrom = $data['flag_scope'] === 'WEEKLY_LATE' ? $win['week_start'] : $flagDate;
        $scopeTo = $data['flag_scope'] === 'WEEKLY_LATE' ? $win['week_end'] : $flagDate;
        if ($wingCampusIds !== null && ! $this->isFacultyOperableInWing($faculty, $wingCampusIds, $scopeFrom, $scopeTo)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can manage punctuality flags only for faculty stationed in or scheduled inside their assigned wing.',
            ], 403);
        }

        $uniqueKeys = $data['flag_scope'] === 'WEEKLY_LATE'
            ? [
                'faculty_id' => $faculty->id,
                'flag_scope' => 'WEEKLY_LATE',
                'week_start_date' => $win['week_start'],
            ]
            : [
                'faculty_id' => $faculty->id,
                'flag_scope' => $data['flag_scope'],
                'flag_date' => $flagDate,
            ];

        $flag = TeacherPunctualityFlag::query()->updateOrCreate(
            $uniqueKeys,
            [
                'trigger_mode' => 'ACADEMIC_HEAD_FLAGGED',
                'flag_date' => $flagDate,
                'week_start_date' => $win['week_start'],
                'late_days_count' => (int) ($data['late_days_count'] ?? 0),
                'late_minutes_total' => (int) ($data['late_minutes_total'] ?? 0),
                'trigger_reason' => trim((string) $data['trigger_reason']),
                'status' => 'OPEN',
                'flagged_by_user_id' => $request->user()->id,
                'resolved_by_user_id' => null,
                'resolved_at' => null,
            ],
        );

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()->id,
            'entity_type' => 'TeacherPunctualityFlag',
            'entity_id' => $flag->id,
            'action' => 'UPSERT_PUNCTUALITY_FLAG',
            'new_values' => $flag->toArray(),
            'reason' => $flag->trigger_reason,
            'created_at' => now(),
        ]);

        if (filter_var($data['notify_teacher'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $this->notificationService->notifyChange(
                faculty: $faculty,
                targetUser: $faculty->user,
                scheduleDate: $flagDate,
                eventType: 'ACADEMIC_HEAD_LATE_FLAG',
                eventLabel: 'Punctuality Flag Raised',
                title: "Academic Head Punctuality Flag ({$flagDate})",
                reason: $flag->trigger_reason,
                changes: [
                    ['field' => 'Flag Type', 'old' => 'Clear', 'new' => $flag->flag_scope],
                    ['field' => 'Late Count / Minutes', 'old' => '—', 'new' => "{$flag->late_days_count}d / {$flag->late_minutes_total}m"],
                ],
                actor: $request->user(),
                targetUrl: '/teacher?date='.$flagDate,
            );
        }

        return response()->json([
            'success' => true,
            'message' => "Punctuality flag recorded for {$faculty->faculty_code}.",
            'data' => $flag->load(['faculty.homeCampus', 'flaggedBy:id,name']),
        ], 201);
    }

    public function resolvePunctualityFlag(Request $request, TeacherPunctualityFlag $flag): JsonResponse
    {
        $flag->loadMissing('faculty.campusAssignments');
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $flagDate = $flag->flag_date?->toDateString() ?? now('Asia/Kolkata')->toDateString();
        $weekStart = $flag->week_start_date?->toDateString() ?? $flagDate;
        $scopeFrom = $flag->flag_scope === 'WEEKLY_LATE' ? $weekStart : $flagDate;
        $scopeTo = $flag->flag_scope === 'WEEKLY_LATE' ? Carbon::parse($weekStart, 'Asia/Kolkata')->addDays(6)->toDateString() : $flagDate;
        if ($wingCampusIds !== null && ($flag->faculty === null || ! $this->isFacultyOperableInWing($flag->faculty, $wingCampusIds, $scopeFrom, $scopeTo))) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can resolve flags only for faculty stationed in or scheduled inside their assigned wing.',
            ], 403);
        }

        $data = $request->validate([
            'status' => ['required', 'in:ACKNOWLEDGED,DISMISSED,OPEN'],
            'resolution_note' => ['nullable', 'string', 'max:500'],
        ]);

        $oldValues = $flag->toArray();
        $flag->forceFill([
            'status' => $data['status'],
            'resolution_note' => $data['resolution_note'] ?? null,
            'resolved_by_user_id' => $data['status'] === 'OPEN' ? null : $request->user()->id,
            'resolved_at' => $data['status'] === 'OPEN' ? null : now(),
        ])->save();

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()->id,
            'entity_type' => 'TeacherPunctualityFlag',
            'entity_id' => $flag->id,
            'action' => 'RESOLVE_PUNCTUALITY_FLAG',
            'old_values' => $oldValues,
            'new_values' => $flag->fresh()->toArray(),
            'reason' => $data['resolution_note'] ?? $data['status'],
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => "Flag updated to {$flag->status}.",
            'data' => $flag->fresh(['faculty.homeCampus', 'flaggedBy:id,name', 'resolvedBy:id,name']),
        ]);
    }

    /**
     * @param  int|list<int>|null  $wingCampusIds
     * @return array<string, mixed>
     */
    private function serializePolicyResponse(OperationalPolicy $policy, int|array|null $wingCampusIds = null): array
    {
        $ids = is_array($wingCampusIds)
            ? array_values(array_unique(array_map('intval', $wingCampusIds)))
            : ($wingCampusIds !== null && $wingCampusIds > 0 ? [$wingCampusIds] : null);
        $todayIst = now('Asia/Kolkata')->toDateString();
        $wingPolicies = Campus::query()
            ->where('is_active', true)
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(function (Campus $c) use ($policy, $todayIst): array {
                $eff = $c->effectiveBreakPolicy($policy, $todayIst);

                return [
                    'campus_id' => $c->id,
                    'code' => $c->code,
                    'name' => $c->name,
                    'lunch_window_start' => $c->lunch_window_start,
                    'lunch_window_end' => $c->lunch_window_end,
                    'lunch_break_enabled' => $c->lunch_break_enabled,
                    'mid_break_max_minutes' => $c->mid_break_max_minutes,
                    'cross_wing_transit_max_minutes' => $c->cross_wing_transit_max_minutes,
                    'lunch_break_late_alert_minutes' => $c->lunch_break_late_alert_minutes,
                    'default_period_minutes' => $c->default_period_minutes,
                    'effective_lunch_window_start' => $eff['lunch_window_start'],
                    'effective_lunch_window_end' => $eff['lunch_window_end'],
                    'effective_lunch_break_enabled' => $eff['lunch_break_enabled'],
                    'effective_mid_break_max_minutes' => $eff['mid_break_max_minutes'],
                    'effective_cross_wing_transit_max_minutes' => $eff['cross_wing_transit_max_minutes'],
                    'effective_lunch_break_late_alert_minutes' => $eff['lunch_break_late_alert_minutes'],
                    'effective_default_period_minutes' => $eff['default_period_minutes'],
                    'is_wing_override' => $eff['is_wing_override'],
                ];
            })
            ->values()
            ->all();

        return array_merge($policy->toArray(), [
            'scheduler_submission_cutoff' => $policy->scheduler_submission_cutoff ?? '17:00',
            'eod_on_time_cutoff' => $policy->eod_on_time_cutoff ?? '23:59',
            'eod_deadline_mode' => $policy->eod_deadline_mode ?? 'FIXED_CUTOFF',
            'eod_after_last_class_minutes' => max(5, min(720, (int) ($policy->eod_after_last_class_minutes ?? 60))),
            'cl_deduction_enabled' => Schema::hasColumn('operational_policies', 'cl_deduction_enabled')
                ? (bool) ($policy->cl_deduction_enabled ?? true)
                : true,
            'staff_cl_deduction_enabled' => Schema::hasColumn('operational_policies', 'staff_cl_deduction_enabled')
                ? (bool) ($policy->staff_cl_deduction_enabled ?? false)
                : false,
            'staff_penalty_points_per_half_cl' => Schema::hasColumn('operational_policies', 'staff_penalty_points_per_half_cl')
                ? (int) ($policy->staff_penalty_points_per_half_cl ?? 9)
                : 9,
            'staff_penalty_cl_step' => Schema::hasColumn('operational_policies', 'staff_penalty_cl_step')
                ? (float) ($policy->staff_penalty_cl_step ?? 0.50)
                : 0.50,
            'staff_penalty_carry_forward_enabled' => Schema::hasColumn('operational_policies', 'staff_penalty_carry_forward_enabled')
                ? (bool) ($policy->staff_penalty_carry_forward_enabled ?? true)
                : true,
            'staff_penalty_cycle_day' => Schema::hasColumn('operational_policies', 'staff_penalty_cycle_day')
                ? (int) ($policy->staff_penalty_cycle_day ?? 10)
                : 10,
            'penalty_cl_step' => (float) ($policy->penalty_cl_step ?? 0.50),
            'penalty_carry_forward_enabled' => (bool) ($policy->penalty_carry_forward_enabled ?? true),
            'ca_dispatch_day' => (int) ($policy->ca_dispatch_day ?? 1),
            'ca_dispatch_time' => (string) ($policy->ca_dispatch_time ?? '09:00'),
            'auto_send_ca_enabled' => (bool) ($policy->auto_send_ca_enabled ?? true),
            'auto_notice_on_late_approval' => (bool) ($policy->auto_notice_on_late_approval ?? false),
            'dsp_slip_alert_lectures' => (int) ($policy->dsp_slip_alert_lectures ?? 2),
            'dsp_slip_alert_days' => (int) ($policy->dsp_slip_alert_days ?? 2),
            'default_period_minutes' => max(20, min(240, (int) ($policy->default_period_minutes ?? 80))),
            'dsp_require_delay_reason' => (bool) ($policy->dsp_require_delay_reason ?? true),
            'dsp_auto_shift_holiday' => (bool) ($policy->dsp_auto_shift_holiday ?? true),
            'dsp_auto_shift_leave' => (bool) ($policy->dsp_auto_shift_leave ?? true),
            'dsp_penalize_unexcused_lag' => (bool) ($policy->dsp_penalize_unexcused_lag ?? false),
            'updated_by' => $policy->updatedBy ? [
                'id' => $policy->updatedBy->id,
                'name' => $policy->updatedBy->name,
            ] : null,
            'wing_policies' => $wingPolicies,
            'scheduled_changes' => OperationalPolicy::upcomingScheduledSnapshots(),
        ]);
    }

    public function wingConfig(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isSupportOwner()) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        $wingCampusIds = $user->wingRestrictedCampusIds();
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;
        if ($wingCampusIds !== null && $requestedCampusId !== null && $requestedCampusId > 0 && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can view configuration only for their assigned wing(s).',
            ], 403);
        }

        $effectiveCampusIds = ($requestedCampusId !== null && $requestedCampusId > 0) ? [$requestedCampusId] : $wingCampusIds;
        $requestedDate = trim((string) $request->query('date', ''));
        $policyDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $requestedDate) === 1
            ? $requestedDate
            : now('Asia/Kolkata')->toDateString();
        $globalPolicy = OperationalPolicy::forDate($policyDate);
        $hasSlotsTable = Schema::hasTable('wing_time_slots');
        $hasSlotEffCols = $hasSlotsTable && Schema::hasColumn('wing_time_slots', 'effective_from');
        $hasReplTable = Schema::hasTable('wing_time_slot_replacements');
        $includeHistory = filter_var($request->query('include_history', false), FILTER_VALIDATE_BOOLEAN);

        $replacementsByCampus = ($hasReplTable)
            ? WingTimeSlotReplacement::query()
                ->with('createdBy:id,name')
                ->when($effectiveCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $effectiveCampusIds))
                ->orderByDesc('id')
                ->limit(100)
                ->get()
                ->groupBy('campus_id')
            : collect();

        $todayIst = now('Asia/Kolkata')->toDateString();
        $campuses = Campus::query()
            ->where('is_active', true)
            ->when($effectiveCampusIds !== null, fn ($q) => $q->whereIn('id', $effectiveCampusIds))
            ->when($hasSlotsTable, fn ($q) => $q->with(['wingTimeSlots' => fn ($sq) => $includeHistory ? $sq : $sq->where('is_active', true)]))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(function (Campus $c) use ($globalPolicy, $hasSlotsTable, $hasSlotEffCols, $replacementsByCampus, $policyDate): array {
                $eff = $c->effectiveBreakPolicy($globalPolicy, $policyDate);
                $slots = $hasSlotsTable
                    ? $c->wingTimeSlots->map(function (WingTimeSlot $s) use ($hasSlotEffCols): array {
                        $start = substr((string) $s->start_time, 0, 5);
                        $end = substr((string) $s->end_time, 0, 5);
                        $sMins = (int) substr($start, 0, 2) * 60 + (int) substr($start, 3, 2);
                        $eMins = (int) substr($end, 0, 2) * 60 + (int) substr($end, 3, 2);

                        return [
                            'id' => $s->id,
                            'campus_id' => $s->campus_id,
                            'label' => $s->label,
                            'start_time' => $start,
                            'end_time' => $end,
                            'time_key' => "{$start}-{$end}",
                            'duration_minutes' => max(0, $eMins - $sMins),
                            'sort_order' => (int) $s->sort_order,
                            'effective_from' => $hasSlotEffCols ? $s->effective_from?->toDateString() : null,
                            'effective_to' => $hasSlotEffCols ? $s->effective_to?->toDateString() : null,
                            'replaced_by_id' => $hasSlotEffCols ? $s->replaced_by_id : null,
                            'is_active' => (bool) $s->is_active,
                        ];
                    })->values()->all()
                    : [];

                $replacements = ($replacementsByCampus->get($c->id) ?? collect())
                    ->take(20)
                    ->map(static fn (WingTimeSlotReplacement $r): array => [
                        'id' => $r->id,
                        'campus_id' => $r->campus_id,
                        'old_start_time' => $r->old_start_time,
                        'old_end_time' => $r->old_end_time,
                        'new_start_time' => $r->new_start_time,
                        'new_end_time' => $r->new_end_time,
                        'effective_from' => $r->effective_from?->toDateString(),
                        'affected_ocs_slots_count' => (int) $r->affected_ocs_slots_count,
                        'affected_dpr_tasks_count' => (int) $r->affected_dpr_tasks_count,
                        'reason' => $r->reason,
                        'created_by_name' => $r->createdBy?->name,
                        'created_at' => $r->created_at?->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').' IST',
                    ])
                    ->values()
                    ->all();

                return [
                    'campus_id' => $c->id,
                    'code' => $c->code,
                    'name' => $c->name,
                    'short_name' => $c->short_name ?: $c->code,
                    'lunch_window_start' => $c->lunch_window_start,
                    'lunch_window_end' => $c->lunch_window_end,
                    'lunch_break_enabled' => $c->lunch_break_enabled,
                    'default_period_minutes' => $c->default_period_minutes,
                    'effective_lunch_window_start' => $eff['lunch_window_start'],
                    'effective_lunch_window_end' => $eff['lunch_window_end'],
                    'effective_lunch_break_enabled' => $eff['lunch_break_enabled'],
                    'effective_default_period_minutes' => $eff['default_period_minutes'],
                    'global_lunch_window_start' => $globalPolicy->lunch_window_start,
                    'global_lunch_window_end' => $globalPolicy->lunch_window_end,
                    'global_lunch_break_enabled' => (bool) ($globalPolicy->lunch_break_enabled ?? true),
                    'global_default_period_minutes' => max(20, min(240, (int) ($globalPolicy->default_period_minutes ?? 80))),
                    'is_wing_override' => $eff['is_wing_override'],
                    'time_slots' => $slots,
                    'slot_replacements' => $replacements,
                ];
            })
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'data' => [
                'campuses' => $campuses,
            ],
        ]);
    }

    public function storeWingTimeSlot(Request $request): JsonResponse
    {
        $user = $request->user();
        $wingCampusIds = $user->wingRestrictedCampusIds();
        $todayIst = now('Asia/Kolkata')->toDateString();
        $validated = $request->validate([
            'campus_id' => ['required', 'integer', 'exists:campuses,id'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'label' => ['nullable', 'string', 'max:64'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
            'effective_from' => ['nullable', 'date_format:Y-m-d', "after_or_equal:{$todayIst}"],
        ]);

        $campusId = (int) $validated['campus_id'];
        if ($wingCampusIds !== null && ! in_array($campusId, $wingCampusIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can add slots only for their assigned wing(s).',
            ], 403);
        }

        $label = isset($validated['label']) && trim((string) $validated['label']) !== ''
            ? trim((string) $validated['label'])
            : null;

        $hasEffCols = Schema::hasColumn('wing_time_slots', 'effective_from');
        $existingSlot = WingTimeSlot::query()
            ->where('campus_id', $campusId)
            ->where('start_time', $validated['start_time'])
            ->where('end_time', $validated['end_time'])
            ->first();

        if ($existingSlot !== null) {
            $updateAttrs = [
                'label' => $label,
                'sort_order' => (int) ($validated['sort_order'] ?? $existingSlot->sort_order ?? 50),
                'is_active' => true,
            ];
            if ($hasEffCols && array_key_exists('effective_from', $validated) && ! empty($validated['effective_from'])) {
                // Only update effective_from forward when re-activating a non-historical slot or explicit new effective_from.
                $updateAttrs['effective_from'] = $validated['effective_from'];
                $updateAttrs['effective_to'] = null;
                $updateAttrs['replaced_by_id'] = null;
            } elseif ($hasEffCols && $existingSlot->effective_to !== null) {
                $updateAttrs['effective_to'] = null;
                $updateAttrs['replaced_by_id'] = null;
            }
            $existingSlot->update($updateAttrs);
            $slot = $existingSlot;
        } else {
            $createAttrs = [
                'campus_id' => $campusId,
                'start_time' => $validated['start_time'],
                'end_time' => $validated['end_time'],
                'label' => $label,
                'sort_order' => (int) ($validated['sort_order'] ?? 50),
                'is_active' => true,
            ];
            if ($hasEffCols) {
                $createAttrs['effective_from'] = $validated['effective_from'] ?? null;
                $createAttrs['effective_to'] = null;
                $createAttrs['replaced_by_id'] = null;
            }
            $slot = WingTimeSlot::query()->create($createAttrs);
        }

        AuditTrail::query()->create([
            'actor_user_id' => $user->id,
            'entity_type' => 'WingTimeSlot',
            'entity_id' => $slot->id,
            'action' => 'UPSERT_WING_TIME_SLOT',
            'new_values' => $slot->toArray(),
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => "Wing time slot {$slot->start_time}–{$slot->end_time} saved.",
            'data' => $slot,
        ], 201);
    }

    public function updateWingTimeSlot(Request $request, WingTimeSlot $wingTimeSlot): JsonResponse
    {
        $user = $request->user();
        $wingCampusIds = $user->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && ! in_array((int) $wingTimeSlot->campus_id, $wingCampusIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can edit slots only in their assigned wing.',
            ], 403);
        }

        $validated = $request->validate([
            'label' => ['nullable', 'string', 'max:64'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $oldValues = $wingTimeSlot->toArray();
        $wingTimeSlot->fill([
            'label' => array_key_exists('label', $validated)
                ? (trim((string) ($validated['label'] ?? '')) !== '' ? trim((string) $validated['label']) : null)
                : $wingTimeSlot->label,
            'sort_order' => array_key_exists('sort_order', $validated) ? (int) $validated['sort_order'] : $wingTimeSlot->sort_order,
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : $wingTimeSlot->is_active,
        ])->save();

        AuditTrail::query()->create([
            'actor_user_id' => $user->id,
            'entity_type' => 'WingTimeSlot',
            'entity_id' => $wingTimeSlot->id,
            'action' => 'UPDATE_WING_TIME_SLOT',
            'old_values' => $oldValues,
            'new_values' => $wingTimeSlot->toArray(),
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => "Wing time slot {$wingTimeSlot->start_time}–{$wingTimeSlot->end_time} updated.",
            'data' => $wingTimeSlot,
        ]);
    }

    public function replaceWingTimeSlot(Request $request, WingTimeSlot $wingTimeSlot): JsonResponse
    {
        $user = $request->user();
        $wingCampusIds = $user->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && ! in_array((int) $wingTimeSlot->campus_id, $wingCampusIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can replace slots only in their assigned wing.',
            ], 403);
        }

        $todayIst = now('Asia/Kolkata')->toDateString();
        $validated = $request->validate([
            'new_start_time' => ['required', 'date_format:H:i'],
            'new_end_time' => ['required', 'date_format:H:i', 'after:new_start_time'],
            'new_label' => ['nullable', 'string', 'max:64'],
            'effective_from' => ['required', 'date_format:Y-m-d', "after_or_equal:{$todayIst}"],
            'reason' => ['nullable', 'string', 'max:255'],
            'apply_to_existing_schedules' => ['sometimes', 'boolean'],
        ]);

        $oldStart = substr((string) $wingTimeSlot->start_time, 0, 5);
        $oldEnd = substr((string) $wingTimeSlot->end_time, 0, 5);
        $newStart = (string) $validated['new_start_time'];
        $newEnd = (string) $validated['new_end_time'];
        $effectiveFrom = (string) $validated['effective_from'];
        $applyExisting = array_key_exists('apply_to_existing_schedules', $validated)
            ? filter_var($validated['apply_to_existing_schedules'], FILTER_VALIDATE_BOOLEAN)
            : true;

        if ($oldStart === $newStart && $oldEnd === $newEnd) {
            return response()->json([
                'success' => false,
                'message' => 'New slot time must be different from the current time window.',
            ], 422);
        }

        $newStartMins = (int) substr($newStart, 0, 2) * 60 + (int) substr($newStart, 3, 2);
        $newEndMins = (int) substr($newEnd, 0, 2) * 60 + (int) substr($newEnd, 3, 2);
        $newDuration = max(1, $newEndMins - $newStartMins);
        $todayIst = now('Asia/Kolkata')->toDateString();
        $prevDay = Carbon::createFromFormat('Y-m-d', $effectiveFrom, 'Asia/Kolkata')->subDay()->toDateString();
        $newLabel = array_key_exists('new_label', $validated) && trim((string) ($validated['new_label'] ?? '')) !== ''
            ? trim((string) $validated['new_label'])
            : $wingTimeSlot->label;
        $reason = isset($validated['reason']) && trim((string) $validated['reason']) !== ''
            ? trim((string) $validated['reason'])
            : "Slot time replaced {$oldStart}–{$oldEnd} → {$newStart}–{$newEnd} effective {$effectiveFrom}";

        $oldStartVariants = [$oldStart, "{$oldStart}:00"];
        $oldEndVariants = [$oldEnd, "{$oldEnd}:00"];

        $result = DB::transaction(function () use (
            $wingTimeSlot,
            $user,
            $oldStart,
            $oldEnd,
            $newStart,
            $newEnd,
            $newLabel,
            $newDuration,
            $effectiveFrom,
            $prevDay,
            $todayIst,
            $applyExisting,
            $reason,
            $oldStartVariants,
            $oldEndVariants
        ): array {
            $hasEffCols = Schema::hasColumn('wing_time_slots', 'effective_from');
            $newAttrs = [
                'label' => $newLabel,
                'sort_order' => (int) $wingTimeSlot->sort_order,
                'is_active' => true,
            ];
            if ($hasEffCols) {
                $newAttrs['effective_from'] = $effectiveFrom;
                $newAttrs['effective_to'] = null;
                $newAttrs['replaced_by_id'] = null;
            }

            $newSlot = WingTimeSlot::query()->updateOrCreate(
                [
                    'campus_id' => $wingTimeSlot->campus_id,
                    'start_time' => $newStart,
                    'end_time' => $newEnd,
                ],
                $newAttrs,
            );

            $oldUpdates = [
                'is_active' => $effectiveFrom > $todayIst,
            ];
            if ($hasEffCols) {
                $oldUpdates['effective_to'] = $prevDay;
                $oldUpdates['replaced_by_id'] = $newSlot->id;
            }
            $wingTimeSlot->update($oldUpdates);

            $affectedOcsCount = 0;
            $affectedDprCount = 0;
            $affectedDates = [];

            if ($applyExisting) {
                $holidaySvc = app(\App\Services\AcademicCalendarService::class);
                $ocsQuery = OcsSlot::query()
                    ->with('dprTask')
                    ->where('campus_id', $wingTimeSlot->campus_id)
                    ->whereIn('start_time', $oldStartVariants)
                    ->whereIn('end_time', $oldEndVariants)
                    ->where('status', '!=', ScheduleStatus::CANCELLED->value);
                $ocsSlots = DateFilter::gte($ocsQuery, 'schedule_date', $effectiveFrom)->get();

                foreach ($ocsSlots as $slot) {
                    $slotDate = $slot->schedule_date->toDateString();
                    $calDay = $holidaySvc->activeDayOnDate($slotDate, (int) $slot->campus_id);
                    if ($slot->hasStartedInIst() || ($slot->dprTask !== null && $slot->dprTask->hasHistoricalRecords()) || ($calDay !== null && $calDay->blocksSchedule())) {
                        continue;
                    }
                    $affectedDates[$slotDate] = true;
                    $slot->start_time = $newStart;
                    $slot->end_time = $newEnd;
                    $slot->duration_minutes = $newDuration;
                    $slot->last_change_note = $reason;
                    if ($slot->published_at !== null) {
                        $slot->has_unpublished_changes = true;
                        $slot->last_published_changed_at = now();
                    }
                    $slot->save();
                    $affectedOcsCount++;
                }

                $dprQuery = FacultyDprTask::query()
                    ->where('campus_id', $wingTimeSlot->campus_id)
                    ->whereIn('start_time', $oldStartVariants)
                    ->whereIn('end_time', $oldEndVariants)
                    ->where('status', '!=', ScheduleStatus::CANCELLED->value);
                $dprTasks = DateFilter::gte($dprQuery, 'schedule_date', $effectiveFrom)->get();

                foreach ($dprTasks as $task) {
                    $taskDate = $task->schedule_date->toDateString();
                    $calDay = $holidaySvc->activeDayOnDate($taskDate, (int) $task->campus_id);
                    if ($task->hasStartedInIst() || $task->hasHistoricalRecords() || ($calDay !== null && $calDay->blocksSchedule())) {
                        continue;
                    }
                    $affectedDates[$taskDate] = true;
                    $task->start_time = $newStart;
                    $task->end_time = $newEnd;
                    $task->duration_minutes = $newDuration;
                    if ($task->published_at !== null) {
                        $task->last_published_changed_at = now();
                    }
                    $task->save();
                    $affectedDprCount++;
                }

                $clashService = app(ClashDetectionService::class);
                foreach (array_keys($affectedDates) as $d) {
                    $clashService->recomputeForDate($d);
                }
            }

            $replacement = null;
            if (Schema::hasTable('wing_time_slot_replacements')) {
                $replacement = WingTimeSlotReplacement::query()->create([
                    'campus_id' => $wingTimeSlot->campus_id,
                    'old_wing_time_slot_id' => $wingTimeSlot->id,
                    'new_wing_time_slot_id' => $newSlot->id,
                    'old_start_time' => $oldStart,
                    'old_end_time' => $oldEnd,
                    'new_start_time' => $newStart,
                    'new_end_time' => $newEnd,
                    'effective_from' => $effectiveFrom,
                    'affected_ocs_slots_count' => $affectedOcsCount,
                    'affected_dpr_tasks_count' => $affectedDprCount,
                    'reason' => $reason,
                    'created_by_user_id' => $user->id,
                ]);
            }

            AuditTrail::query()->create([
                'actor_user_id' => $user->id,
                'entity_type' => 'WingTimeSlot',
                'entity_id' => $newSlot->id,
                'action' => 'REPLACE_WING_TIME_SLOT',
                'old_values' => ['id' => $wingTimeSlot->id, 'start_time' => $oldStart, 'end_time' => $oldEnd],
                'new_values' => [
                    'id' => $newSlot->id,
                    'start_time' => $newStart,
                    'end_time' => $newEnd,
                    'effective_from' => $effectiveFrom,
                    'affected_ocs_slots_count' => $affectedOcsCount,
                    'affected_dpr_tasks_count' => $affectedDprCount,
                ],
                'reason' => $reason,
                'created_at' => now(),
            ]);

            return [
                'old_slot' => $wingTimeSlot->fresh(),
                'new_slot' => $newSlot->fresh(),
                'replacement' => $replacement,
                'effective_from' => $effectiveFrom,
                'affected_ocs_slots_count' => $affectedOcsCount,
                'affected_dpr_tasks_count' => $affectedDprCount,
                'affected_dates' => array_keys($affectedDates),
            ];
        });

        return response()->json([
            'success' => true,
            'message' => "Replaced {$oldStart}–{$oldEnd} with {$newStart}–{$newEnd} effective {$effectiveFrom}. Updated {$result['affected_ocs_slots_count']} OCS slot(s) and {$result['affected_dpr_tasks_count']} DPR task(s); earlier dates remain unchanged.",
            'data' => $result,
        ]);
    }

    public function destroyWingTimeSlot(Request $request, WingTimeSlot $wingTimeSlot): JsonResponse
    {
        $user = $request->user();
        $wingCampusIds = $user->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && ! in_array((int) $wingTimeSlot->campus_id, $wingCampusIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can remove slots only from their assigned wing.',
            ], 403);
        }

        $oldValues = $wingTimeSlot->toArray();
        $slotId = $wingTimeSlot->id;
        $windowText = "{$wingTimeSlot->start_time}–{$wingTimeSlot->end_time}";
        $todayIst = now('Asia/Kolkata')->toDateString();
        $yesterdayIst = Carbon::createFromFormat('Y-m-d', $todayIst, 'Asia/Kolkata')->subDay()->toDateString();
        $startVariants = [substr((string) $wingTimeSlot->start_time, 0, 5), substr((string) $wingTimeSlot->start_time, 0, 5).':00'];
        $endVariants = [substr((string) $wingTimeSlot->end_time, 0, 5), substr((string) $wingTimeSlot->end_time, 0, 5).':00'];
        $usedInPast = DateFilter::lte(
            OcsSlot::query()
                ->where('campus_id', $wingTimeSlot->campus_id)
                ->whereIn('start_time', $startVariants)
                ->whereIn('end_time', $endVariants),
            'schedule_date',
            $yesterdayIst,
        )->exists() || DateFilter::lte(
            FacultyDprTask::query()
                ->where('campus_id', $wingTimeSlot->campus_id)
                ->whereIn('start_time', $startVariants)
                ->whereIn('end_time', $endVariants),
            'schedule_date',
            $yesterdayIst,
        )->exists();

        if ($usedInPast) {
            $softUpdates = ['is_active' => false];
            if (Schema::hasColumn('wing_time_slots', 'effective_to')) {
                $softUpdates['effective_to'] = $yesterdayIst;
            }
            $wingTimeSlot->update($softUpdates);

            AuditTrail::query()->create([
                'actor_user_id' => $user->id,
                'entity_type' => 'WingTimeSlot',
                'entity_id' => $slotId,
                'action' => 'ARCHIVE_WING_TIME_SLOT',
                'old_values' => $oldValues,
                'new_values' => $wingTimeSlot->fresh()->toArray(),
                'reason' => 'Soft-closed because slot is referenced by past schedule/DPR records.',
                'created_at' => now(),
            ]);

            return response()->json([
                'success' => true,
                'message' => "Wing time slot {$windowText} closed from today (past records preserved).",
            ]);
        }

        $wingTimeSlot->delete();

        AuditTrail::query()->create([
            'actor_user_id' => $user->id,
            'entity_type' => 'WingTimeSlot',
            'entity_id' => $slotId,
            'action' => 'DELETE_WING_TIME_SLOT',
            'old_values' => $oldValues,
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => "Wing time slot {$windowText} removed.",
        ]);
    }

    public function updateWingLunch(Request $request): JsonResponse
    {
        $user = $request->user();
        $wingCampusIds = $user->wingRestrictedCampusIds();
        $todayIst = now('Asia/Kolkata')->toDateString();
        $validated = $request->validate([
            'campus_id' => ['required', 'integer', 'exists:campuses,id'],
            'effective_from' => ['nullable', 'date_format:Y-m-d', "after_or_equal:{$todayIst}"],
            'lunch_window_start' => ['nullable', 'date_format:H:i'],
            'lunch_window_end' => ['nullable', 'date_format:H:i'],
            'lunch_break_enabled' => ['nullable', 'boolean'],
            'default_period_minutes' => ['nullable', 'integer', 'min:20', 'max:240'],
        ]);

        $campusId = (int) $validated['campus_id'];
        if ($wingCampusIds !== null && ! in_array($campusId, $wingCampusIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can configure lunch break only for their assigned wing(s).',
            ], 403);
        }

        $ws = $validated['lunch_window_start'] ?? null;
        $we = $validated['lunch_window_end'] ?? null;
        if (($ws !== null && $we === null) || ($ws === null && $we !== null)) {
            return response()->json([
                'success' => false,
                'message' => 'Provide both Lunch Start and Lunch End (or clear both to inherit Global Policy).',
            ], 422);
        }
        if ($ws !== null && $we !== null && $we <= $ws) {
            return response()->json([
                'success' => false,
                'message' => 'Lunch End must be strictly after Lunch Start.',
            ], 422);
        }

        $effectiveFrom = ! empty($validated['effective_from']) ? (string) $validated['effective_from'] : $todayIst;
        $isFutureScheduled = $effectiveFrom > $todayIst;

        $campus = Campus::query()->findOrFail($campusId);
        $hasPeriodCol = Schema::hasColumn('campuses', 'default_period_minutes');
        $oldValues = $campus->only($hasPeriodCol ? ['lunch_window_start', 'lunch_window_end', 'lunch_break_enabled', 'default_period_minutes'] : ['lunch_window_start', 'lunch_window_end', 'lunch_break_enabled']);
        OperationalPolicy::ensureBaselineSnapshot($user->id);

        $wingMap = OperationalPolicy::wingPoliciesMapForDate($effectiveFrom)
            ?? OperationalPolicy::captureCurrentWingPoliciesMap();
        $cidKey = (string) $campus->id;
        $prevWingSnap = is_array($wingMap[$cidKey] ?? null) ? $wingMap[$cidKey] : [];
        $updates = [
            'lunch_break_enabled' => array_key_exists('lunch_break_enabled', $validated)
                ? ($validated['lunch_break_enabled'] === null ? null : filter_var($validated['lunch_break_enabled'], FILTER_VALIDATE_BOOLEAN))
                : (array_key_exists('lunch_break_enabled', $prevWingSnap) ? $prevWingSnap['lunch_break_enabled'] : $campus->lunch_break_enabled),
        ];
        if (array_key_exists('lunch_window_start', $validated) || array_key_exists('lunch_window_end', $validated)) {
            $updates['lunch_window_start'] = $ws ?: null;
            $updates['lunch_window_end'] = $we ?: null;
        }
        if ($hasPeriodCol && array_key_exists('default_period_minutes', $validated)) {
            $updates['default_period_minutes'] = $validated['default_period_minutes'] !== null
                ? (int) $validated['default_period_minutes']
                : null;
        }
        $wingMap[$cidKey] = array_merge($prevWingSnap, $updates);

        if (! $isFutureScheduled) {
            $campus->update($updates);
        }

        OperationalPolicy::recordSnapshot(
            effectiveFrom: $effectiveFrom,
            policyJson: OperationalPolicy::forDate($effectiveFrom)->captureRuleSnapshot(),
            wingMap: $wingMap,
            actorId: $user->id,
            note: ($isFutureScheduled ? 'Scheduled wing' : 'Wing')." lunch/period override updated for {$campus->code} effective {$effectiveFrom}",
        );

        AuditTrail::query()->create([
            'actor_user_id' => $user->id,
            'entity_type' => 'Campus',
            'entity_id' => $campus->id,
            'action' => $isFutureScheduled ? 'SCHEDULE_WING_LUNCH' : 'UPDATE_WING_LUNCH',
            'old_values' => $oldValues,
            'new_values' => array_merge($updates, ['effective_from' => $effectiveFrom]),
            'created_at' => now(),
        ]);

        $effToday = $campus->fresh()->effectiveBreakPolicy(OperationalPolicy::forDate($todayIst), $todayIst);
        $eff = $isFutureScheduled
            ? $campus->fresh()->effectiveBreakPolicy(OperationalPolicy::forDate($effectiveFrom), $effectiveFrom)
            : $effToday;

        return response()->json([
            'success' => true,
            'message' => $isFutureScheduled
                ? "{$campus->code} wing config scheduled effective {$effectiveFrom} (today & past dates unchanged)."
                : (! $eff['lunch_break_enabled']
                    ? "{$campus->code} automatic wing lunch banner turned OFF from {$effectiveFrom} (explicit LUNCH_BREAK slots still apply)."
                    : ($ws
                        ? "{$campus->code} wing config updated effective {$effectiveFrom} (lunch {$ws}–{$we}, period {$eff['default_period_minutes']} min)."
                        : "{$campus->code} wing config reset to Global Policy effective {$effectiveFrom} (lunch {$eff['lunch_window_start']}–{$eff['lunch_window_end']}, period {$eff['default_period_minutes']} min).")),
            'data' => [
                'campus_id' => $campus->id,
                'code' => $campus->code,
                'effective_from' => $effectiveFrom,
                'lunch_window_start' => $campus->fresh()->lunch_window_start,
                'lunch_window_end' => $campus->fresh()->lunch_window_end,
                'lunch_break_enabled' => $campus->fresh()->lunch_break_enabled,
                'default_period_minutes' => $campus->fresh()->default_period_minutes,
                'effective_lunch_window_start' => $effToday['lunch_window_start'],
                'effective_lunch_window_end' => $effToday['lunch_window_end'],
                'effective_lunch_break_enabled' => $effToday['lunch_break_enabled'],
                'effective_default_period_minutes' => $effToday['default_period_minutes'],
                'is_wing_override' => $effToday['is_wing_override'],
            ],
        ]);
    }

    /**
     * @param  int|list<int>  $wingCampusIds
     */
    private function isFacultyOperableInWing(Faculty $faculty, int|array $wingCampusIds, string $dateFrom, string $dateTo): bool
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', is_array($wingCampusIds) ? $wingCampusIds : [$wingCampusIds]), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return false;
        }
        if (in_array((int) $faculty->home_campus_id, $ids, true)) {
            return true;
        }

        if ($faculty->campusAssignments->contains(fn ($assignment): bool => in_array((int) $assignment->campus_id, $ids, true))) {
            return true;
        }

        $taskQuery = FacultyDprTask::query()
            ->where('faculty_id', $faculty->id)
            ->whereIn('campus_id', $ids);

        return DateFilter::range($taskQuery, 'schedule_date', $dateFrom, $dateTo)->exists();
    }
}
