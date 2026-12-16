<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('operational_policies')) {
            Schema::table('operational_policies', function (Blueprint $table): void {
                if (! Schema::hasColumn('operational_policies', 'dsp_slip_alert_lectures')) {
                    $table->unsignedTinyInteger('dsp_slip_alert_lectures')->default(2)->after('auto_send_ca_enabled');
                }
                if (! Schema::hasColumn('operational_policies', 'dsp_slip_alert_days')) {
                    $table->unsignedTinyInteger('dsp_slip_alert_days')->default(2)->after('dsp_slip_alert_lectures');
                }
                if (! Schema::hasColumn('operational_policies', 'dsp_require_delay_reason')) {
                    $table->boolean('dsp_require_delay_reason')->default(true)->after('dsp_slip_alert_days');
                }
                if (! Schema::hasColumn('operational_policies', 'dsp_auto_shift_holiday')) {
                    $table->boolean('dsp_auto_shift_holiday')->default(true)->after('dsp_require_delay_reason');
                }
                if (! Schema::hasColumn('operational_policies', 'dsp_auto_shift_leave')) {
                    $table->boolean('dsp_auto_shift_leave')->default(true)->after('dsp_auto_shift_holiday');
                }
                if (! Schema::hasColumn('operational_policies', 'dsp_penalize_unexcused_lag')) {
                    $table->boolean('dsp_penalize_unexcused_lag')->default(false)->after('dsp_auto_shift_leave');
                }
            });
        }

        if (Schema::hasTable('dsp_plans')) {
            Schema::table('dsp_plans', function (Blueprint $table): void {
                if (! Schema::hasColumn('dsp_plans', 'target_end_date')) {
                    $table->date('target_end_date')->nullable()->after('start_date');
                }
                if (! Schema::hasColumn('dsp_plans', 'forecast_end_date')) {
                    $table->date('forecast_end_date')->nullable()->after('target_end_date');
                }
                if (! Schema::hasColumn('dsp_plans', 'plan_mode')) {
                    $table->string('plan_mode', 24)->default('SESSION_BASED')->after('forecast_end_date');
                }
                if (! Schema::hasColumn('dsp_plans', 'default_minutes_per_lecture')) {
                    $table->unsignedSmallInteger('default_minutes_per_lecture')->default(80)->after('plan_mode');
                }
                if (! Schema::hasColumn('dsp_plans', 'owner_faculty_id')) {
                    $table->foreignId('owner_faculty_id')->nullable()->after('default_minutes_per_lecture')->constrained('faculty')->nullOnDelete();
                }
                if (! Schema::hasColumn('dsp_plans', 'version_no')) {
                    $table->unsignedSmallInteger('version_no')->default(1)->after('owner_faculty_id');
                }
            });
        }

        if (Schema::hasTable('dsp_lectures')) {
            Schema::table('dsp_lectures', function (Blueprint $table): void {
                if (! Schema::hasColumn('dsp_lectures', 'week_no')) {
                    $table->unsignedSmallInteger('week_no')->nullable()->after('lecture_no');
                }
                if (! Schema::hasColumn('dsp_lectures', 'planned_sessions')) {
                    $table->unsignedTinyInteger('planned_sessions')->default(1)->after('topic_planned_days');
                }
                if (! Schema::hasColumn('dsp_lectures', 'planned_minutes')) {
                    $table->unsignedSmallInteger('planned_minutes')->default(80)->after('planned_sessions');
                }
                if (! Schema::hasColumn('dsp_lectures', 'planned_start_date')) {
                    $table->date('planned_start_date')->nullable()->after('planned_date');
                }
                if (! Schema::hasColumn('dsp_lectures', 'planned_end_date')) {
                    $table->date('planned_end_date')->nullable()->after('planned_start_date');
                }
                if (! Schema::hasColumn('dsp_lectures', 'status')) {
                    $table->string('status', 24)->default('PENDING')->after('planned_end_date');
                }
                if (! Schema::hasColumn('dsp_lectures', 'actual_start_date')) {
                    $table->date('actual_start_date')->nullable()->after('status');
                }
                if (! Schema::hasColumn('dsp_lectures', 'actual_end_date')) {
                    $table->date('actual_end_date')->nullable()->after('actual_start_date');
                }
                if (! Schema::hasColumn('dsp_lectures', 'actual_sessions_count')) {
                    $table->unsignedTinyInteger('actual_sessions_count')->default(0)->after('actual_end_date');
                }
                if (! Schema::hasColumn('dsp_lectures', 'actual_minutes_spent')) {
                    $table->unsignedInteger('actual_minutes_spent')->default(0)->after('actual_sessions_count');
                }
                if (! Schema::hasColumn('dsp_lectures', 'completion_pct')) {
                    $table->unsignedTinyInteger('completion_pct')->default(0)->after('actual_minutes_spent');
                }
                if (! Schema::hasColumn('dsp_lectures', 'delay_days')) {
                    $table->smallInteger('delay_days')->default(0)->after('completion_pct');
                }
                if (! Schema::hasColumn('dsp_lectures', 'delay_reason_code')) {
                    $table->string('delay_reason_code', 32)->nullable()->after('delay_days');
                }
                if (! Schema::hasColumn('dsp_lectures', 'delay_note')) {
                    $table->string('delay_note', 255)->nullable()->after('delay_reason_code');
                }
            });
        }

        if (! Schema::hasTable('dsp_lecture_sessions')) {
            Schema::create('dsp_lecture_sessions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('dsp_plan_id')->constrained('dsp_plans')->cascadeOnDelete();
                $table->foreignId('dsp_lecture_id')->constrained('dsp_lectures')->cascadeOnDelete();
                $table->foreignId('dpr_task_id')->constrained('faculty_dpr_tasks')->cascadeOnDelete();
                $table->foreignId('eod_teaching_log_id')->nullable()->constrained('eod_teaching_logs')->nullOnDelete();
                $table->date('schedule_date');
                $table->foreignId('taught_by_faculty_id')->nullable()->constrained('faculty')->nullOnDelete();
                $table->boolean('is_substitute_session')->default(false);
                $table->unsignedSmallInteger('planned_minutes')->default(80);
                $table->unsignedSmallInteger('actual_minutes')->default(0);
                $table->string('session_outcome', 24)->default('COMPLETED');
                $table->unsignedTinyInteger('progress_pct_delta')->default(100);
                $table->string('remaining_subtopic', 255)->nullable();
                $table->string('timeline_match_status', 24)->default('MATCHED');
                $table->string('dpr_status_snapshot', 24)->nullable();
                $table->boolean('mismatch_flag')->default(false);
                $table->string('delay_reason_code', 32)->nullable();
                $table->string('remarks', 255)->nullable();
                $table->timestamps();

                $table->unique(['dpr_task_id', 'dsp_lecture_id'], 'uq_dsp_sess_task_lec');
                $table->index(['dsp_plan_id', 'schedule_date'], 'idx_dsp_sess_plan_date');
                $table->index(['dsp_lecture_id', 'session_outcome'], 'idx_dsp_sess_lec_outcome');
                $table->index(['mismatch_flag', 'schedule_date'], 'idx_dsp_sess_mismatch_date');
            });
        }

        if (! Schema::hasTable('academic_calendar_days')) {
            Schema::create('academic_calendar_days', function (Blueprint $table): void {
                $table->id();
                $table->date('calendar_date');
                $table->foreignId('campus_id')->nullable()->constrained('campuses')->nullOnDelete();
                $table->string('day_type', 24)->default('HOLIDAY');
                $table->string('title', 160);
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['calendar_date', 'campus_id'], 'idx_acad_cal_date_campus');
            });
        }

        if (! Schema::hasTable('dsp_change_requests')) {
            Schema::create('dsp_change_requests', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('dsp_plan_id')->constrained('dsp_plans')->cascadeOnDelete();
                $table->foreignId('dsp_lecture_id')->nullable()->constrained('dsp_lectures')->nullOnDelete();
                $table->foreignId('requested_by_faculty_id')->constrained('faculty')->cascadeOnDelete();
                $table->string('request_type', 32)->default('EXTENSION');
                $table->unsignedTinyInteger('requested_extra_sessions')->default(1);
                $table->string('reason', 500);
                $table->string('status', 24)->default('PENDING');
                $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->string('review_note', 255)->nullable();
                $table->timestamps();

                $table->index(['dsp_plan_id', 'status'], 'idx_dsp_cr_plan_status');
                $table->index(['status', 'created_at'], 'idx_dsp_cr_status_created');
            });
        }
    }

    public function down(): void
    {
        // Additive-only migration policy: preserve DSP tracking, session, holiday, and change request records.
    }
};
