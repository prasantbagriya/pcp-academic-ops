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
        if (Schema::hasTable('operational_policies')) {
            Schema::table('operational_policies', function (Blueprint $table): void {
                if (! Schema::hasColumn('operational_policies', 'lunch_break_enabled')) {
                    $table->boolean('lunch_break_enabled')->default(true)->after('lunch_window_end');
                }
                if (! Schema::hasColumn('operational_policies', 'penalty_points_per_half_cl')) {
                    $table->unsignedSmallInteger('penalty_points_per_half_cl')->default(9)->after('auto_publish_enabled');
                }
                if (! Schema::hasColumn('operational_policies', 'penalty_cycle_day')) {
                    $table->unsignedTinyInteger('penalty_cycle_day')->default(10)->after('penalty_points_per_half_cl');
                }
            });
        }

        if (Schema::hasTable('campuses')) {
            Schema::table('campuses', function (Blueprint $table): void {
                if (! Schema::hasColumn('campuses', 'lunch_break_enabled')) {
                    $table->boolean('lunch_break_enabled')->nullable()->after('lunch_window_end');
                }
            });
        }

        if (! Schema::hasTable('faculty_leaves')) {
            Schema::create('faculty_leaves', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('faculty_id')->nullable()->constrained('faculty')->nullOnDelete();
                $table->date('leave_date');
                $table->string('leave_type', 24)->default('CL');
                $table->string('status', 24)->default('APPROVED');
                $table->string('source', 24)->default('MANUAL');
                $table->text('reason')->nullable();
                $table->foreignId('replacement_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['faculty_id', 'leave_date', 'status'], 'idx_fac_leaves_fac_date');
                $table->index(['user_id', 'leave_date', 'status'], 'idx_fac_leaves_user_date');
                $table->index(['leave_date', 'status'], 'idx_fac_leaves_date_status');
            });
        }

        if (! Schema::hasTable('floor_coverage_overrides')) {
            Schema::create('floor_coverage_overrides', function (Blueprint $table): void {
                $table->id();
                $table->date('coverage_date');
                $table->foreignId('campus_id')->constrained('campuses')->cascadeOnDelete();
                $table->foreignId('building_id')->constrained('buildings')->cascadeOnDelete();
                $table->string('floor_label', 64)->default('ALL');
                $table->foreignId('original_floor_user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('replacement_floor_user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('assigned_by_user_id')->constrained('users')->cascadeOnDelete();
                $table->string('reason', 255)->nullable();
                $table->timestamps();

                $table->index(['coverage_date', 'building_id', 'floor_label'], 'idx_floor_cov_date_bld');
                $table->index(['original_floor_user_id', 'coverage_date'], 'idx_floor_cov_orig');
                $table->index(['replacement_floor_user_id', 'coverage_date'], 'idx_floor_cov_repl');
            });
        }

        if (! Schema::hasTable('penalty_rules')) {
            Schema::create('penalty_rules', function (Blueprint $table): void {
                $table->id();
                $table->string('code', 48)->unique();
                $table->string('name', 120);
                $table->string('category', 32)->default('DISCIPLINE');
                $table->unsignedSmallInteger('default_points')->default(2);
                $table->boolean('is_automated')->default(false);
                $table->string('description', 255)->nullable();
                $table->boolean('is_active')->default(true);
                $table->unsignedSmallInteger('sort_order')->default(100);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('faculty_penalty_entries')) {
            Schema::create('faculty_penalty_entries', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('faculty_id')->constrained('faculty')->cascadeOnDelete();
                $table->foreignId('campus_id')->nullable()->constrained('campuses')->nullOnDelete();
                $table->foreignId('penalty_rule_id')->nullable()->constrained('penalty_rules')->nullOnDelete();
                $table->foreignId('dpr_task_id')->nullable()->constrained('faculty_dpr_tasks')->nullOnDelete();
                $table->foreignId('objection_id')->nullable()->constrained('punctuality_objections')->nullOnDelete();
                $table->date('entry_date');
                $table->string('billing_month', 7);
                $table->string('rule_code', 48);
                $table->string('rule_name', 120);
                $table->unsignedSmallInteger('points');
                $table->unsignedSmallInteger('quantity')->default(1);
                $table->unsignedSmallInteger('total_points');
                $table->string('source', 24)->default('MANUAL_AH');
                $table->string('status', 24)->default('ACTIVE');
                $table->text('reason')->nullable();
                $table->text('waived_reason')->nullable();
                $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('waived_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('waived_at')->nullable();
                $table->timestamps();

                $table->index(['faculty_id', 'billing_month', 'status'], 'idx_penalty_fac_month');
                $table->index(['dpr_task_id', 'source', 'status'], 'idx_penalty_task_src');
            });
        }

        if (! Schema::hasTable('faculty_penalty_monthly_ledgers')) {
            Schema::create('faculty_penalty_monthly_ledgers', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('faculty_id')->constrained('faculty')->cascadeOnDelete();
                $table->string('billing_month', 7);
                $table->unsignedInteger('opening_carry_forward_points')->default(0);
                $table->unsignedInteger('month_fault_points')->default(0);
                $table->unsignedInteger('gross_points')->default(0);
                $table->unsignedSmallInteger('points_per_half_cl')->default(9);
                $table->unsignedInteger('half_cl_units')->default(0);
                $table->decimal('cl_deducted', 5, 2)->default(0);
                $table->unsignedInteger('closing_carry_forward_points')->default(0);
                $table->boolean('cc_accounts')->default(true);
                $table->timestamp('notice_sent_at')->nullable();
                $table->foreignId('generated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['faculty_id', 'billing_month'], 'uniq_penalty_ledger_fac_month');
            });
        }

        if (! Schema::hasTable('dsp_plans')) {
            Schema::create('dsp_plans', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('campus_id')->constrained('campuses')->cascadeOnDelete();
                $table->foreignId('batch_id')->nullable()->constrained('batches')->nullOnDelete();
                $table->string('batch_display', 120);
                $table->string('subject', 80);
                $table->string('title', 160);
                $table->date('start_date');
                $table->unsignedSmallInteger('total_lectures')->default(0);
                $table->unsignedSmallInteger('total_planned_days')->default(0);
                $table->string('status', 24)->default('ACTIVE');
                $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['campus_id', 'batch_display', 'subject', 'status'], 'idx_dsp_plans_lookup');
            });
        }

        if (! Schema::hasTable('dsp_lectures')) {
            Schema::create('dsp_lectures', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('dsp_plan_id')->constrained('dsp_plans')->cascadeOnDelete();
                $table->unsignedSmallInteger('lecture_no');
                $table->string('topic_name', 160);
                $table->string('subtopic', 255)->nullable();
                $table->unsignedSmallInteger('topic_planned_days')->default(1);
                $table->unsignedSmallInteger('planned_day_index');
                $table->date('planned_date')->nullable();
                $table->timestamps();

                $table->unique(['dsp_plan_id', 'lecture_no'], 'uniq_dsp_plan_lec_no');
            });
        }

        if (Schema::hasTable('eod_teaching_logs')) {
            Schema::table('eod_teaching_logs', function (Blueprint $table): void {
                if (! Schema::hasColumn('eod_teaching_logs', 'dsp_plan_id')) {
                    $table->foreignId('dsp_plan_id')->nullable()->after('faculty_id')->constrained('dsp_plans')->nullOnDelete();
                }
                if (! Schema::hasColumn('eod_teaching_logs', 'dsp_target_lecture_no')) {
                    $table->unsignedSmallInteger('dsp_target_lecture_no')->nullable()->after('lecture_no');
                }
                if (! Schema::hasColumn('eod_teaching_logs', 'dsp_completed_lecture_no')) {
                    $table->unsignedSmallInteger('dsp_completed_lecture_no')->nullable()->after('dsp_target_lecture_no');
                }
                if (! Schema::hasColumn('eod_teaching_logs', 'dsp_progress_status')) {
                    $table->string('dsp_progress_status', 24)->nullable()->after('dsp_completed_lecture_no');
                }
            });
        }

        if (Schema::hasTable('task_types')) {
            DB::table('task_types')
                ->where('code', 'LUNCH_BREAK')
                ->where('scope', 'DPR')
                ->update(['scope' => 'ALL']);
        }

        if (! Schema::hasTable('scheduler_compliance_logs')) {
            Schema::create('scheduler_compliance_logs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('campus_id')->constrained('campuses')->cascadeOnDelete();
                $table->date('schedule_date');
                $table->string('cutoff_time', 5)->default('18:00');
                $table->string('event_type', 32);
                $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->text('details')->nullable();
                $table->timestamp('occurred_at');
                $table->timestamps();

                $table->index(['campus_id', 'schedule_date', 'event_type'], 'idx_sched_comp_campus_date');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('eod_teaching_logs')) {
            Schema::table('eod_teaching_logs', function (Blueprint $table): void {
                if (Schema::hasColumn('eod_teaching_logs', 'dsp_plan_id')) {
                    $table->dropConstrainedForeignId('dsp_plan_id');
                }
                $cols = array_values(array_filter([
                    'dsp_progress_status',
                    'dsp_completed_lecture_no',
                    'dsp_target_lecture_no',
                ], static fn (string $c): bool => Schema::hasColumn('eod_teaching_logs', $c)));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        Schema::dropIfExists('scheduler_compliance_logs');
        Schema::dropIfExists('dsp_lectures');
        Schema::dropIfExists('dsp_plans');
        Schema::dropIfExists('faculty_penalty_monthly_ledgers');
        Schema::dropIfExists('faculty_penalty_entries');
        Schema::dropIfExists('penalty_rules');
        Schema::dropIfExists('floor_coverage_overrides');
        Schema::dropIfExists('faculty_leaves');

        if (Schema::hasTable('campuses') && Schema::hasColumn('campuses', 'lunch_break_enabled')) {
            Schema::table('campuses', function (Blueprint $table): void {
                $table->dropColumn('lunch_break_enabled');
            });
        }

        if (Schema::hasTable('operational_policies')) {
            Schema::table('operational_policies', function (Blueprint $table): void {
                $cols = array_values(array_filter([
                    'penalty_cycle_day',
                    'penalty_points_per_half_cl',
                    'lunch_break_enabled',
                ], static fn (string $c): bool => Schema::hasColumn('operational_policies', $c)));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
