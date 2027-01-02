<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\DateFilter;
use App\Support\SchemaMemo;
use Carbon\Carbon;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;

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

    /**
     * Encrypt newly written VAPID private keys at rest while gracefully reading
     * any legacy plaintext PEM rows already stored in production databases.
     */
    protected function webPushVapidPrivateKey(): Attribute
    {
        return Attribute::make(
            get: static function (?string $value): ?string {
                if ($value === null || $value === '') {
                    return $value;
                }
                try {
                    return Crypt::decryptString($value);
                } catch (DecryptException) {
                    return $value;
                }
            },
            set: static function (?string $value): ?string {
                if ($value === null || $value === '') {
                    return $value;
                }
                try {
                    Crypt::decryptString($value);

                    return $value;
                } catch (DecryptException) {
                    return Crypt::encryptString($value);
                }
            },
        );
    }

    /**
     * Rule fields captured inside forward-only policy snapshots (excludes VAPID keys & metadata).
     *
     * @var list<string>
     */
    public const SNAPSHOT_RULE_FIELDS = [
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

    private const MEMO_KEY = 'pcp.memo.operational_policy';

    private const SNAPSHOT_MEMO_KEY = 'pcp.memo.operational_policy_snapshots';

    public static function clearSnapshotMemo(): void
    {
        if (app()->bound(self::SNAPSHOT_MEMO_KEY)) {
            app()->forgetInstance(self::SNAPSHOT_MEMO_KEY);
        }
    }

    protected static function booted(): void
    {
        $clearMemo = static function (): void {
            if (app()->bound(self::MEMO_KEY)) {
                app()->forgetInstance(self::MEMO_KEY);
            }
            if (app()->bound('pcp.memo.default_period_minutes')) {
                app()->forgetInstance('pcp.memo.default_period_minutes');
            }
            self::clearSnapshotMemo();
        };

        static::saved($clearMemo);
        static::deleted($clearMemo);
    }

    /**
     * Resolve the OperationalPolicy snapshot that was effective on a given IST calendar date (`YYYY-MM-DD`).
     * Falls back seamlessly to `self::current()` when no snapshot exists before/on that date.
     */
    public static function forDate(string $dateYmd): self
    {
        $normalized = preg_match('/^\d{4}-\d{2}-\d{2}/', trim($dateYmd), $m) === 1
            ? $m[0]
            : now('Asia/Kolkata')->toDateString();

        $base = self::current();
        $snapshot = self::resolveSnapshotRecordForDate($normalized);
        if ($snapshot === null || ! is_array($snapshot->policy_json)) {
            return $base;
        }

        $hydrated = clone $base;
        foreach (self::SNAPSHOT_RULE_FIELDS as $field) {
            if (array_key_exists($field, $snapshot->policy_json)) {
                $hydrated->setAttribute($field, $snapshot->policy_json[$field]);
            }
        }

        return $hydrated;
    }

    /**
     * Resolve the OperationalPolicy snapshot effective for a billing month (`YYYY-MM`).
     * Past months stay frozen at their month-end rule; current/future months use today IST (or month-end if scheduled later).
     */
    public static function forBillingMonth(string $billingMonth): self
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', trim($billingMonth)) !== 1) {
            return self::current();
        }
        $todayIst = now('Asia/Kolkata')->toDateString();
        $currentYm = substr($todayIst, 0, 7);
        if ($billingMonth < $currentYm) {
            $monthEnd = Carbon::createFromFormat('Y-m-d', "{$billingMonth}-01", 'Asia/Kolkata')
                ->endOfMonth()
                ->toDateString();

            return self::forDate($monthEnd);
        }

        return self::forDate($todayIst);
    }

    /**
     * Return per-wing Campus break/lunch/period override values effective on `$dateYmd`, if snapshotted.
     *
     * @return array<string, mixed>|null
     */
    public static function wingOverrideForDate(int $campusId, string $dateYmd): ?array
    {
        $normalized = preg_match('/^\d{4}-\d{2}-\d{2}/', trim($dateYmd), $m) === 1
            ? $m[0]
            : now('Asia/Kolkata')->toDateString();

        $snapshot = self::resolveSnapshotRecordForDate($normalized);
        if ($snapshot === null || ! is_array($snapshot->wing_policies_json)) {
            return null;
        }

        $entry = $snapshot->wing_policies_json[(string) $campusId] ?? null;

        return is_array($entry) ? $entry : null;
    }

    /**
     * Return the full wing_policies_json map effective on `$dateYmd`, if snapshotted.
     *
     * @return array<string, array<string, mixed>>|null
     */
    public static function wingPoliciesMapForDate(string $dateYmd): ?array
    {
        $normalized = preg_match('/^\d{4}-\d{2}-\d{2}/', trim($dateYmd), $m) === 1
            ? $m[0]
            : now('Asia/Kolkata')->toDateString();

        $snapshot = self::resolveSnapshotRecordForDate($normalized);
        if ($snapshot === null || ! is_array($snapshot->wing_policies_json)) {
            return null;
        }

        return $snapshot->wing_policies_json;
    }

    private static function resolveSnapshotRecordForDate(string $dateYmd): ?OperationalPolicySnapshot
    {
        if (! SchemaMemo::hasTable('operational_policy_snapshots')) {
            return null;
        }

        /** @var array<string, OperationalPolicySnapshot|null> $cache */
        $cache = app()->bound(self::SNAPSHOT_MEMO_KEY) ? app()->make(self::SNAPSHOT_MEMO_KEY) : [];
        if (array_key_exists($dateYmd, $cache)) {
            return $cache[$dateYmd];
        }

        $snapshot = OperationalPolicySnapshot::query()
            ->whereDate('effective_from', '<=', $dateYmd)
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();

        $cache[$dateYmd] = $snapshot;
        app()->instance(self::SNAPSHOT_MEMO_KEY, $cache);

        return $snapshot;
    }

    /**
     * @return array<string, mixed>
     */
    public function captureRuleSnapshot(): array
    {
        $data = [];
        foreach (self::SNAPSHOT_RULE_FIELDS as $field) {
            $data[$field] = $this->getAttribute($field);
        }

        return $data;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function captureCurrentWingPoliciesMap(): array
    {
        if (! SchemaMemo::hasTable('campuses')) {
            return [];
        }
        $hasPeriodCol = SchemaMemo::hasColumn('campuses', 'default_period_minutes');
        $cols = ['id', 'lunch_window_start', 'lunch_window_end', 'lunch_break_enabled', 'mid_break_max_minutes', 'cross_wing_transit_max_minutes', 'lunch_break_late_alert_minutes'];
        if ($hasPeriodCol) {
            $cols[] = 'default_period_minutes';
        }
        $map = [];
        foreach (Campus::query()->get($cols) as $c) {
            $map[(string) $c->id] = [
                'lunch_window_start' => $c->lunch_window_start,
                'lunch_window_end' => $c->lunch_window_end,
                'lunch_break_enabled' => $c->lunch_break_enabled === null ? null : (bool) $c->lunch_break_enabled,
                'mid_break_max_minutes' => $c->mid_break_max_minutes === null ? null : (int) $c->mid_break_max_minutes,
                'cross_wing_transit_max_minutes' => $c->cross_wing_transit_max_minutes === null ? null : (int) $c->cross_wing_transit_max_minutes,
                'lunch_break_late_alert_minutes' => $c->lunch_break_late_alert_minutes === null ? null : (int) $c->lunch_break_late_alert_minutes,
                'default_period_minutes' => $hasPeriodCol && $c->default_period_minutes !== null
                    ? (int) $c->default_period_minutes
                    : null,
            ];
        }

        return $map;
    }

    /**
     * Return PenaltyRule snapshot map effective on `$dateYmd`, if snapshotted.
     *
     * @return array<string, array<string, mixed>>|null
     */
    public static function penaltyRulesSnapshotForDate(string $dateYmd): ?array
    {
        $normalized = preg_match('/^\d{4}-\d{2}-\d{2}/', trim($dateYmd), $m) === 1
            ? $m[0]
            : now('Asia/Kolkata')->toDateString();

        $snapshot = self::resolveSnapshotRecordForDate($normalized);
        if ($snapshot === null || ! is_array($snapshot->penalty_rules_json) || $snapshot->penalty_rules_json === []) {
            return null;
        }

        return $snapshot->penalty_rules_json;
    }

    /**
     * Return TaskTypeOption snapshot map effective on `$dateYmd`, if snapshotted.
     *
     * @return array<string, array<string, mixed>>|null
     */
    public static function taskTypesSnapshotForDate(string $dateYmd): ?array
    {
        $normalized = preg_match('/^\d{4}-\d{2}-\d{2}/', trim($dateYmd), $m) === 1
            ? $m[0]
            : now('Asia/Kolkata')->toDateString();

        $snapshot = self::resolveSnapshotRecordForDate($normalized);
        if ($snapshot === null || ! is_array($snapshot->task_types_json) || $snapshot->task_types_json === []) {
            return null;
        }

        return $snapshot->task_types_json;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function captureCurrentPenaltyRulesMap(): array
    {
        if (! SchemaMemo::hasTable('penalty_rules')) {
            return [];
        }
        $hasRangeCols = SchemaMemo::hasColumn('penalty_rules', 'min_late_minutes')
            && SchemaMemo::hasColumn('penalty_rules', 'max_late_minutes');
        $map = [];
        foreach (PenaltyRule::query()->orderBy('sort_order')->orderBy('id')->get() as $r) {
            $map[(string) $r->code] = [
                'id' => (int) $r->id,
                'code' => (string) $r->code,
                'name' => (string) $r->name,
                'category' => (string) $r->category,
                'default_points' => (int) $r->default_points,
                'is_automated' => (bool) $r->is_automated,
                'min_late_minutes' => $hasRangeCols && $r->min_late_minutes !== null ? (int) $r->min_late_minutes : null,
                'max_late_minutes' => $hasRangeCols && $r->max_late_minutes !== null ? (int) $r->max_late_minutes : null,
                'is_active' => (bool) $r->is_active,
                'sort_order' => (int) ($r->sort_order ?? 50),
            ];
        }

        return $map;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function captureCurrentTaskTypesMap(): array
    {
        if (! SchemaMemo::hasTable('task_types')) {
            return [];
        }
        $map = [];
        foreach (TaskTypeOption::query()->orderBy('sort_order')->orderBy('id')->get() as $t) {
            $map[(string) $t->code] = [
                'code' => (string) $t->code,
                'name' => (string) $t->name,
                'counts_toward_duty_hours' => (bool) $t->counts_toward_duty_hours,
                'occupies_room' => (bool) $t->occupies_room,
                'is_batch_conflict_eligible' => (bool) $t->is_batch_conflict_eligible,
                'priority_rank' => (int) ($t->priority_rank ?? 70),
                'is_active' => (bool) $t->is_active,
            ];
        }

        return $map;
    }

    /**
     * Capture the pre-change policy row as the `2000-01-01` baseline before the first versioned edit
     * (ensuring prior dates stay frozen even on freshly migrated / test DBs).
     */
    public static function ensureBaselineSnapshot(?int $actorId = null): void
    {
        if (! SchemaMemo::hasTable('operational_policy_snapshots')) {
            return;
        }
        if (OperationalPolicySnapshot::query()->exists()) {
            return;
        }
        $current = self::current();
        $payload = [
            'effective_from' => '2000-01-01',
            'policy_json' => $current->captureRuleSnapshot(),
            'wing_policies_json' => self::captureCurrentWingPoliciesMap(),
            'created_by_user_id' => $actorId,
            'note' => 'Baseline policy snapshot preserved prior to forward-only change.',
        ];
        if (SchemaMemo::hasColumn('operational_policy_snapshots', 'penalty_rules_json')) {
            $payload['penalty_rules_json'] = self::captureCurrentPenaltyRulesMap();
        }
        if (SchemaMemo::hasColumn('operational_policy_snapshots', 'task_types_json')) {
            $payload['task_types_json'] = self::captureCurrentTaskTypesMap();
        }
        OperationalPolicySnapshot::query()->create($payload);
        app()->forgetInstance(self::SNAPSHOT_MEMO_KEY);
    }

    /**
     * @param  array<string, mixed>  $policyJson
     * @param  array<string, array<string, mixed>>  $wingMap
     * @param  array<string, array<string, mixed>>|null  $penaltyRulesJson
     * @param  array<string, array<string, mixed>>|null  $taskTypesJson
     */
    public static function recordSnapshot(
        string $effectiveFrom,
        array $policyJson,
        array $wingMap,
        ?int $actorId = null,
        ?string $note = null,
        ?array $penaltyRulesJson = null,
        ?array $taskTypesJson = null,
    ): ?OperationalPolicySnapshot {
        if (! SchemaMemo::hasTable('operational_policy_snapshots')) {
            return null;
        }

        $prior = self::resolveSnapshotRecordForDate($effectiveFrom);
        $prevPolicyBase = is_array($prior?->policy_json) ? $prior->policy_json : [];
        $prevWingBase = is_array($prior?->wing_policies_json) ? $prior->wing_policies_json : [];
        $prevPenaltyBase = is_array($prior?->penalty_rules_json) ? $prior->penalty_rules_json : [];
        $prevTaskTypesBase = is_array($prior?->task_types_json) ? $prior->task_types_json : [];

        $attrs = [
            'policy_json' => $policyJson,
            'wing_policies_json' => $wingMap,
            'created_by_user_id' => $actorId,
            'note' => $note,
        ];
        if (SchemaMemo::hasColumn('operational_policy_snapshots', 'penalty_rules_json')) {
            $attrs['penalty_rules_json'] = $penaltyRulesJson
                ?? ($prevPenaltyBase !== []
                    ? $prevPenaltyBase
                    : self::captureCurrentPenaltyRulesMap());
        }
        if (SchemaMemo::hasColumn('operational_policy_snapshots', 'task_types_json')) {
            $attrs['task_types_json'] = $taskTypesJson
                ?? ($prevTaskTypesBase !== []
                    ? $prevTaskTypesBase
                    : self::captureCurrentTaskTypesMap());
        }

        $existing = DateFilter::eq(OperationalPolicySnapshot::query(), 'effective_from', $effectiveFrom)->first();
        if ($existing !== null) {
            $prevPolicyBase = is_array($existing->policy_json) ? $existing->policy_json : $prevPolicyBase;
            $prevWingBase = is_array($existing->wing_policies_json) ? $existing->wing_policies_json : $prevWingBase;
            $prevPenaltyBase = is_array($existing->penalty_rules_json) ? $existing->penalty_rules_json : $prevPenaltyBase;
            $prevTaskTypesBase = is_array($existing->task_types_json) ? $existing->task_types_json : $prevTaskTypesBase;
            $existing->update($attrs);
            $saved = $existing->fresh();
        } else {
            $saved = OperationalPolicySnapshot::query()->create(array_merge(
                ['effective_from' => $effectiveFrom],
                $attrs,
            ));
        }

        // Propagate fields changed in this snapshot forward into queued future snapshots that did not
        // explicitly override those exact keys, so today's edits are never silently reverted later.
        $futureRows = OperationalPolicySnapshot::query()
            ->whereDate('effective_from', '>', $effectiveFrom)
            ->orderBy('effective_from')
            ->get();
        $hasPenaltyCol = SchemaMemo::hasColumn('operational_policy_snapshots', 'penalty_rules_json');
        $hasTaskCol = SchemaMemo::hasColumn('operational_policy_snapshots', 'task_types_json');
        $valuesEqual = static function (mixed $a, mixed $b): bool {
            if (is_numeric($a) && is_numeric($b)) {
                return abs((float) $a - (float) $b) < 0.00001;
            }

            return $a === $b;
        };
        foreach ($futureRows as $future) {
            $dirty = false;
            $fPol = is_array($future->policy_json) ? $future->policy_json : [];
            foreach ($policyJson as $k => $newVal) {
                $oldVal = $prevPolicyBase[$k] ?? null;
                if (! $valuesEqual($oldVal, $newVal) && (! array_key_exists($k, $fPol) || $valuesEqual($fPol[$k], $oldVal))) {
                    $fPol[$k] = $newVal;
                    $dirty = true;
                }
            }
            $fWing = is_array($future->wing_policies_json) ? $future->wing_policies_json : [];
            foreach ($wingMap as $cid => $newWingCfg) {
                $oldWingCfg = is_array($prevWingBase[$cid] ?? null) ? $prevWingBase[$cid] : [];
                $curWingCfg = is_array($fWing[$cid] ?? null) ? $fWing[$cid] : [];
                if (is_array($newWingCfg)) {
                    foreach ($newWingCfg as $wk => $nwv) {
                        $owv = $oldWingCfg[$wk] ?? null;
                        if (! $valuesEqual($owv, $nwv) && (! array_key_exists($wk, $curWingCfg) || $valuesEqual($curWingCfg[$wk], $owv))) {
                            $curWingCfg[$wk] = $nwv;
                            $dirty = true;
                        }
                    }
                    $fWing[$cid] = $curWingCfg;
                }
            }
            $updateCols = [];
            if ($dirty) {
                $updateCols['policy_json'] = $fPol;
                $updateCols['wing_policies_json'] = $fWing;
            }
            if ($hasPenaltyCol && $penaltyRulesJson !== null) {
                $fPen = is_array($future->penalty_rules_json) ? $future->penalty_rules_json : [];
                $penDirty = false;
                foreach ($penaltyRulesJson as $rc => $newRule) {
                    $oldRule = $prevPenaltyBase[$rc] ?? null;
                    if ($oldRule !== $newRule && (! array_key_exists($rc, $fPen) || $fPen[$rc] === $oldRule)) {
                        $fPen[$rc] = $newRule;
                        $penDirty = true;
                    }
                }
                if ($penDirty) {
                    $updateCols['penalty_rules_json'] = $fPen;
                }
            }
            if ($hasTaskCol && $taskTypesJson !== null) {
                $fTask = is_array($future->task_types_json) ? $future->task_types_json : [];
                $taskDirty = false;
                foreach ($taskTypesJson as $tc => $newType) {
                    $oldType = $prevTaskTypesBase[$tc] ?? null;
                    if ($oldType !== $newType && (! array_key_exists($tc, $fTask) || $fTask[$tc] === $oldType)) {
                        $fTask[$tc] = $newType;
                        $taskDirty = true;
                    }
                }
                if ($taskDirty) {
                    $updateCols['task_types_json'] = $fTask;
                }
            }
            if ($updateCols !== []) {
                $future->update($updateCols);
            }
        }

        app()->forgetInstance(self::SNAPSHOT_MEMO_KEY);

        return $saved;
    }

    /**
     * Record a snapshot capturing updated PenaltyRule catalog starting today IST without disturbing policy/wing fields.
     */
    public static function recordPenaltyRulesSnapshot(?int $actorId = null, ?string $note = null): ?OperationalPolicySnapshot
    {
        if (! SchemaMemo::hasTable('operational_policy_snapshots')) {
            return null;
        }
        $todayIst = now('Asia/Kolkata')->toDateString();
        $prior = self::resolveSnapshotRecordForDate($todayIst);

        return self::recordSnapshot(
            effectiveFrom: $todayIst,
            policyJson: self::forDate($todayIst)->captureRuleSnapshot(),
            wingMap: is_array($prior?->wing_policies_json) && $prior->wing_policies_json !== []
                ? $prior->wing_policies_json
                : self::captureCurrentWingPoliciesMap(),
            actorId: $actorId,
            note: $note ?: 'Penalty rule catalog updated forward-only.',
            penaltyRulesJson: self::captureCurrentPenaltyRulesMap(),
        );
    }

    /**
     * Record a snapshot capturing updated TaskTypeOption catalog starting today IST without disturbing policy/wing fields.
     */
    public static function recordTaskTypesSnapshot(?int $actorId = null, ?string $note = null): ?OperationalPolicySnapshot
    {
        if (! SchemaMemo::hasTable('operational_policy_snapshots')) {
            return null;
        }
        $todayIst = now('Asia/Kolkata')->toDateString();
        $prior = self::resolveSnapshotRecordForDate($todayIst);

        return self::recordSnapshot(
            effectiveFrom: $todayIst,
            policyJson: self::forDate($todayIst)->captureRuleSnapshot(),
            wingMap: is_array($prior?->wing_policies_json) && $prior->wing_policies_json !== []
                ? $prior->wing_policies_json
                : self::captureCurrentWingPoliciesMap(),
            actorId: $actorId,
            note: $note ?: 'Task type catalog updated forward-only.',
            taskTypesJson: self::captureCurrentTaskTypesMap(),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function upcomingScheduledSnapshots(): array
    {
        if (! SchemaMemo::hasTable('operational_policy_snapshots')) {
            return [];
        }
        $todayIst = now('Asia/Kolkata')->toDateString();

        return OperationalPolicySnapshot::query()
            ->with('createdBy:id,name')
            ->whereDate('effective_from', '>', $todayIst)
            ->orderBy('effective_from')
            ->limit(10)
            ->get()
            ->map(static fn (OperationalPolicySnapshot $s): array => [
                'id' => $s->id,
                'effective_from' => $s->effective_from?->toDateString(),
                'floor_submission_window_minutes' => $s->policy_json['floor_submission_window_minutes'] ?? null,
                'cl_deduction_enabled' => $s->policy_json['cl_deduction_enabled'] ?? null,
                'staff_cl_deduction_enabled' => $s->policy_json['staff_cl_deduction_enabled'] ?? null,
                'eod_on_time_cutoff' => $s->policy_json['eod_on_time_cutoff'] ?? null,
                'scheduler_submission_cutoff' => $s->policy_json['scheduler_submission_cutoff'] ?? null,
                'note' => $s->note,
                'created_by_name' => $s->createdBy?->name,
                'wing_overrides_count' => is_array($s->wing_policies_json) ? count($s->wing_policies_json) : 0,
            ])
            ->values()
            ->all();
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
