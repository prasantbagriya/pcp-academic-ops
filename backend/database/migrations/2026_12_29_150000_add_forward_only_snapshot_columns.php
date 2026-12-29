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
        if (Schema::hasTable('operational_policy_snapshots')) {
            Schema::table('operational_policy_snapshots', function (Blueprint $table): void {
                if (! Schema::hasColumn('operational_policy_snapshots', 'penalty_rules_json')) {
                    $table->json('penalty_rules_json')->nullable()->after('wing_policies_json');
                }
                if (! Schema::hasColumn('operational_policy_snapshots', 'task_types_json')) {
                    $table->json('task_types_json')->nullable()->after('penalty_rules_json');
                }
            });
        }

        if (Schema::hasTable('faculty_penalty_monthly_ledgers')) {
            Schema::table('faculty_penalty_monthly_ledgers', function (Blueprint $table): void {
                if (! Schema::hasColumn('faculty_penalty_monthly_ledgers', 'cl_deduction_enabled')) {
                    $table->boolean('cl_deduction_enabled')->nullable()->after('points_per_half_cl');
                }
                if (! Schema::hasColumn('faculty_penalty_monthly_ledgers', 'cl_step')) {
                    $table->decimal('cl_step', 5, 2)->nullable()->after('cl_deduction_enabled');
                }
                if (! Schema::hasColumn('faculty_penalty_monthly_ledgers', 'carry_forward_enabled')) {
                    $table->boolean('carry_forward_enabled')->nullable()->after('cl_step');
                }
            });
        }

        if (Schema::hasTable('staff_penalty_monthly_ledgers')) {
            Schema::table('staff_penalty_monthly_ledgers', function (Blueprint $table): void {
                if (! Schema::hasColumn('staff_penalty_monthly_ledgers', 'cl_deduction_enabled')) {
                    $table->boolean('cl_deduction_enabled')->nullable()->after('points_per_half_cl');
                }
                if (! Schema::hasColumn('staff_penalty_monthly_ledgers', 'cl_step')) {
                    $table->decimal('cl_step', 5, 2)->nullable()->after('cl_deduction_enabled');
                }
                if (! Schema::hasColumn('staff_penalty_monthly_ledgers', 'carry_forward_enabled')) {
                    $table->boolean('carry_forward_enabled')->nullable()->after('cl_step');
                }
            });
        }

        // Additive backfill for existing snapshot rows & existing monthly ledgers (zero deletions).
        if (Schema::hasTable('operational_policy_snapshots')) {
            $penaltyRulesMap = null;
            if (Schema::hasTable('penalty_rules')) {
                $penaltyRulesMap = [];
                $hasRangeCols = Schema::hasColumn('penalty_rules', 'min_late_minutes')
                    && Schema::hasColumn('penalty_rules', 'max_late_minutes');
                foreach (DB::table('penalty_rules')->orderBy('sort_order')->orderBy('id')->get() as $r) {
                    $penaltyRulesMap[(string) $r->code] = [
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
            }

            $taskTypesMap = null;
            if (Schema::hasTable('task_types')) {
                $taskTypesMap = [];
                foreach (DB::table('task_types')->orderBy('sort_order')->orderBy('id')->get() as $t) {
                    $taskTypesMap[(string) $t->code] = [
                        'code' => (string) $t->code,
                        'name' => (string) $t->name,
                        'counts_toward_duty_hours' => (bool) $t->counts_toward_duty_hours,
                        'occupies_room' => (bool) $t->occupies_room,
                        'is_batch_conflict_eligible' => (bool) $t->is_batch_conflict_eligible,
                        'priority_rank' => (int) ($t->priority_rank ?? 70),
                        'is_active' => (bool) $t->is_active,
                    ];
                }
            }

            $existingSnapshots = DB::table('operational_policy_snapshots')->get(['id', 'penalty_rules_json', 'task_types_json']);
            foreach ($existingSnapshots as $snap) {
                $updates = [];
                if ($snap->penalty_rules_json === null && $penaltyRulesMap !== null) {
                    $updates['penalty_rules_json'] = json_encode($penaltyRulesMap);
                }
                if ($snap->task_types_json === null && $taskTypesMap !== null) {
                    $updates['task_types_json'] = json_encode($taskTypesMap);
                }
                if ($updates !== []) {
                    DB::table('operational_policy_snapshots')->where('id', $snap->id)->update($updates);
                }
            }
        }

        if (Schema::hasTable('operational_policies')) {
            $pol = DB::table('operational_policies')->orderBy('id')->first();
            if ($pol !== null) {
                if (Schema::hasTable('faculty_penalty_monthly_ledgers')) {
                    $tEnabled = property_exists($pol, 'cl_deduction_enabled') ? (bool) ($pol->cl_deduction_enabled ?? true) : true;
                    $tStep = property_exists($pol, 'penalty_cl_step') ? (float) ($pol->penalty_cl_step ?? 0.50) : 0.50;
                    $tCarry = $tEnabled && (property_exists($pol, 'penalty_carry_forward_enabled') ? (bool) ($pol->penalty_carry_forward_enabled ?? true) : true);
                    DB::table('faculty_penalty_monthly_ledgers')
                        ->whereNull('cl_step')
                        ->update([
                            'cl_deduction_enabled' => $tEnabled,
                            'cl_step' => $tStep,
                            'carry_forward_enabled' => $tCarry,
                        ]);
                }

                if (Schema::hasTable('staff_penalty_monthly_ledgers')) {
                    $sEnabled = property_exists($pol, 'staff_cl_deduction_enabled') ? (bool) ($pol->staff_cl_deduction_enabled ?? false) : false;
                    $sStep = property_exists($pol, 'staff_penalty_cl_step') ? (float) ($pol->staff_penalty_cl_step ?? 0.50) : 0.50;
                    $sCarry = $sEnabled && (property_exists($pol, 'staff_penalty_carry_forward_enabled') ? (bool) ($pol->staff_penalty_carry_forward_enabled ?? true) : true);
                    DB::table('staff_penalty_monthly_ledgers')
                        ->whereNull('cl_step')
                        ->update([
                            'cl_deduction_enabled' => $sEnabled,
                            'cl_step' => $sStep,
                            'carry_forward_enabled' => $sCarry,
                        ]);
                }
            }
        }
    }

    public function down(): void
    {
        // Additive safety migration: no destructive column drops in production/down rollbacks.
    }
};
