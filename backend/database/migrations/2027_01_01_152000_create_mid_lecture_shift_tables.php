<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('slot_shift_events')) {
            Schema::create('slot_shift_events', function (Blueprint $table): void {
                $table->id();
                $table->string('shift_group_uuid', 36)->index();
                $table->date('schedule_date')->index();
                $table->time('effective_time');
                $table->string('reason_code', 32)->default('ADMIN_REASSIGNMENT');
                $table->string('reason_note', 500)->nullable();
                $table->foreignId('primary_dpr_task_id')->constrained('faculty_dpr_tasks')->cascadeOnDelete();
                $table->foreignId('campus_id')->constrained('campuses')->cascadeOnDelete();
                $table->foreignId('initiated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('status', 16)->default('ACTIVE');
                $table->unsignedBigInteger('reversed_by_event_id')->nullable()->index();
                $table->json('impact_summary_json')->nullable();
                $table->timestamps();

                $table->index(['schedule_date', 'campus_id', 'status'], 'idx_shift_date_camp_stat');
            });
        }

        if (! Schema::hasTable('faculty_dpr_task_segments')) {
            Schema::create('faculty_dpr_task_segments', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('dpr_task_id')->constrained('faculty_dpr_tasks')->cascadeOnDelete();
                $table->foreignId('shift_event_id')->nullable()->constrained('slot_shift_events')->nullOnDelete();
                $table->unsignedTinyInteger('segment_order')->default(1);
                $table->time('start_time');
                $table->time('end_time');
                $table->unsignedSmallInteger('duration_minutes');
                $table->foreignId('assigned_faculty_id')->nullable()->constrained('faculty')->nullOnDelete();
                $table->foreignId('original_faculty_id')->nullable()->constrained('faculty')->nullOnDelete();
                $table->foreignId('campus_id')->constrained('campuses')->cascadeOnDelete();
                $table->foreignId('credit_campus_id')->constrained('campuses')->cascadeOnDelete();
                $table->foreignId('building_id')->nullable()->constrained('buildings')->nullOnDelete();
                $table->foreignId('room_id')->nullable()->constrained('rooms')->nullOnDelete();
                $table->string('segment_kind', 32)->default('PRIMARY');
                $table->string('outgoing_disposition', 32)->nullable();
                $table->foreignId('target_dpr_task_id')->nullable()->constrained('faculty_dpr_tasks')->nullOnDelete();
                $table->foreignId('source_dpr_task_id')->nullable()->constrained('faculty_dpr_tasks')->nullOnDelete();
                $table->string('handover_note', 255)->nullable();
                $table->boolean('is_active')->default(true);
                $table->boolean('dsp_subject_mismatch')->default(false);
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['dpr_task_id', 'is_active', 'segment_order'], 'idx_seg_task_active_ord');
                $table->index(['assigned_faculty_id', 'is_active', 'start_time', 'end_time'], 'idx_seg_fac_active_time');
            });
        }

        if (! Schema::hasTable('segment_eod_submissions')) {
            Schema::create('segment_eod_submissions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('dpr_task_id')->constrained('faculty_dpr_tasks')->cascadeOnDelete();
                $table->foreignId('segment_id')->constrained('faculty_dpr_task_segments')->cascadeOnDelete();
                $table->foreignId('faculty_id')->constrained('faculty')->cascadeOnDelete();
                $table->string('eod_status', 24)->default('COMPLETED');
                $table->text('topic_taught')->nullable();
                $table->text('remarks')->nullable();
                $table->timestamp('submitted_at')->nullable();
                $table->foreignId('submitted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['segment_id', 'faculty_id'], 'uniq_seg_eod_fac');
            });
        }

        if (Schema::hasTable('faculty_dpr_tasks')) {
            Schema::table('faculty_dpr_tasks', function (Blueprint $table): void {
                if (! Schema::hasColumn('faculty_dpr_tasks', 'has_mid_lecture_shift')) {
                    $table->boolean('has_mid_lecture_shift')->default(false)->after('has_batch_clash');
                }
                if (! Schema::hasColumn('faculty_dpr_tasks', 'active_shift_event_id')) {
                    $table->unsignedBigInteger('active_shift_event_id')->nullable()->after('has_mid_lecture_shift')->index();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('faculty_dpr_tasks')) {
            Schema::table('faculty_dpr_tasks', function (Blueprint $table): void {
                if (Schema::hasColumn('faculty_dpr_tasks', 'active_shift_event_id')) {
                    $table->dropColumn('active_shift_event_id');
                }
                if (Schema::hasColumn('faculty_dpr_tasks', 'has_mid_lecture_shift')) {
                    $table->dropColumn('has_mid_lecture_shift');
                }
            });
        }
        Schema::dropIfExists('segment_eod_submissions');
        Schema::dropIfExists('faculty_dpr_task_segments');
        Schema::dropIfExists('slot_shift_events');
    }
};
