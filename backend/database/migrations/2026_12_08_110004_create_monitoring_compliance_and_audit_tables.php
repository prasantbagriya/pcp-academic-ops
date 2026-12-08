<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schedule_publications', function (Blueprint $table): void {
            $table->id();
            $table->date('schedule_date');
            $table->foreignId('campus_id')->nullable()->constrained('campuses')->nullOnDelete();
            $table->string('stage', 32);
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('slots_count')->default(0);
            $table->unsignedInteger('tasks_count')->default(0);
            $table->unsignedInteger('notified_teachers_count')->default(0);
            $table->text('notes')->nullable();
            $table->timestamp('published_at');
            $table->timestamps();

            $table->index(['schedule_date', 'campus_id', 'stage'], 'idx_pub_date_camp_stage');
        });

        Schema::create('push_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('endpoint');
            $table->string('endpoint_hash', 64)->unique();
            $table->text('public_key')->nullable();
            $table->text('auth_token')->nullable();
            $table->string('content_encoding', 32)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('notification_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('faculty_id')->nullable()->constrained('faculty')->nullOnDelete();
            $table->string('channel', 24);
            $table->string('event_type', 48);
            $table->date('schedule_date')->nullable();
            $table->string('recipient', 160);
            $table->string('title', 200);
            $table->text('body');
            $table->json('payload')->nullable();
            $table->string('status', 24)->default('QUEUED');
            $table->text('error_message')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['schedule_date', 'channel', 'status'], 'idx_notif_date_chan_stat');
        });

        Schema::create('monitoring_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('dpr_task_id')->unique()->constrained('faculty_dpr_tasks')->cascadeOnDelete();
            $table->foreignId('logged_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('status', 24)->default('HELD');
            $table->string('hui_activity', 32)->default('AS_SCHEDULED');
            $table->time('actual_in_time')->nullable();
            $table->time('actual_out_time')->nullable();
            $table->foreignId('substitute_faculty_id')->nullable()->constrained('faculty')->nullOnDelete();
            $table->foreignId('credit_faculty_id')->nullable()->constrained('faculty')->nullOnDelete();
            $table->unsignedSmallInteger('credit_minutes')->default(0);
            $table->unsignedSmallInteger('student_count')->nullable();
            $table->text('remark')->nullable();
            $table->timestamp('lock_at')->nullable();
            $table->boolean('is_locked')->default(false);
            $table->timestamps();

            $table->index(['status', 'is_locked'], 'idx_mon_status_locked');
        });

        Schema::create('eod_teaching_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('dpr_task_id')->unique()->constrained('faculty_dpr_tasks')->cascadeOnDelete();
            $table->foreignId('faculty_id')->constrained('faculty')->cascadeOnDelete();
            $table->string('topic_name', 255);
            $table->string('lecture_no', 64);
            $table->text('remarks')->nullable();
            $table->boolean('is_auto_accepted')->default(true);
            $table->timestamp('submitted_at');
            $table->timestamps();

            $table->index(['faculty_id', 'submitted_at'], 'idx_eod_fac_submitted');
        });

        Schema::create('office_compliance_scores', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('faculty_id')->constrained('faculty')->cascadeOnDelete();
            $table->date('score_date');
            $table->foreignId('evaluator_user_id')->constrained('users')->restrictOnDelete();
            $table->boolean('dpr_filed')->default(true);
            $table->boolean('paper_due_date_met')->default(true);
            $table->unsignedSmallInteger('corrections_count')->default(0);
            $table->boolean('dc_taken')->default(true);
            $table->boolean('uniform_ok')->default(true);
            $table->boolean('no_mobile_in_class')->default(true);
            $table->boolean('punctuality_ok')->default(true);
            $table->boolean('schedule_adherence_ok')->default(true);
            $table->smallInteger('credit_points')->default(0);
            $table->text('remarks')->nullable();
            $table->timestamps();

            $table->unique(['faculty_id', 'score_date'], 'uq_compliance_fac_date');
        });

        Schema::create('punctuality_objections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('monitoring_log_id')->constrained('monitoring_logs')->cascadeOnDelete();
            $table->foreignId('faculty_id')->constrained('faculty')->cascadeOnDelete();
            $table->date('week_start_date');
            $table->text('reason_text');
            $table->string('status', 32)->default('PENDING_AH');
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->time('adjusted_in_time')->nullable();
            $table->time('adjusted_out_time')->nullable();
            $table->text('ah_resolution_note')->nullable();
            $table->timestamp('auto_accept_deadline');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['faculty_id', 'week_start_date', 'status'], 'idx_obj_fac_week_stat');
        });

        Schema::create('audit_trails', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('entity_type', 64);
            $table->unsignedBigInteger('entity_id');
            $table->string('action', 48);
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->text('reason')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['entity_type', 'entity_id', 'created_at'], 'idx_audit_entity_time');
        });

        Schema::create('import_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('source_filename', 255);
            $table->date('target_date')->nullable();
            $table->string('campus_code', 32)->nullable();
            $table->foreignId('imported_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('faculty_sheets_count')->default(0);
            $table->unsignedInteger('tasks_imported_count')->default(0);
            $table->unsignedInteger('clashes_detected_count')->default(0);
            $table->json('anomalies')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_runs');
        Schema::dropIfExists('audit_trails');
        Schema::dropIfExists('punctuality_objections');
        Schema::dropIfExists('office_compliance_scores');
        Schema::dropIfExists('eod_teaching_logs');
        Schema::dropIfExists('monitoring_logs');
        Schema::dropIfExists('notification_logs');
        Schema::dropIfExists('push_subscriptions');
        Schema::dropIfExists('schedule_publications');
    }
};
