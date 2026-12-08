<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ocs_slots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ocs_division_id')->nullable()->constrained('ocs_divisions')->nullOnDelete();
            $table->date('schedule_date');
            $table->unsignedTinyInteger('weekday');
            $table->foreignId('campus_id')->constrained('campuses')->cascadeOnDelete();
            $table->foreignId('building_id')->constrained('buildings')->cascadeOnDelete();
            $table->foreignId('room_id')->nullable()->constrained('rooms')->nullOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('batches')->nullOnDelete();
            $table->string('batch_display', 128)->nullable();
            $table->string('short_class_label', 64)->nullable();
            $table->foreignId('faculty_id')->nullable()->constrained('faculty')->nullOnDelete();
            $table->string('subject', 64)->nullable();
            $table->string('task_type', 32)->default('OFFLINE_CLASS');
            $table->foreignId('execution_campus_id')->nullable()->constrained('campuses')->nullOnDelete();
            $table->time('start_time');
            $table->time('end_time');
            $table->unsignedSmallInteger('duration_minutes');
            $table->unsignedSmallInteger('slot_order')->default(0);
            $table->string('day_rule', 32)->default('DAILY');
            $table->string('status', 24)->default('DRAFT');
            $table->timestamp('published_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source', 32)->default('OCS_GRID');
            $table->string('raw_task_label', 128)->nullable();
            $table->boolean('is_clash_ignored')->default(false);
            $table->json('clash_summary')->nullable();
            $table->timestamps();

            $table->index(['schedule_date', 'ocs_division_id', 'start_time'], 'idx_ocs_date_div_time');
            $table->index(['schedule_date', 'faculty_id', 'start_time'], 'idx_ocs_date_fac_time');
            $table->index(['schedule_date', 'campus_id', 'building_id', 'room_id', 'start_time'], 'idx_ocs_date_room_time');
        });

        Schema::create('faculty_dpr_tasks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ocs_slot_id')->nullable()->unique()->constrained('ocs_slots')->cascadeOnDelete();
            $table->date('schedule_date');
            $table->foreignId('faculty_id')->constrained('faculty')->cascadeOnDelete();
            $table->foreignId('campus_id')->constrained('campuses')->cascadeOnDelete();
            $table->foreignId('credit_campus_id')->constrained('campuses')->cascadeOnDelete();
            $table->foreignId('building_id')->nullable()->constrained('buildings')->nullOnDelete();
            $table->foreignId('room_id')->nullable()->constrained('rooms')->nullOnDelete();
            $table->string('batch_display', 128)->nullable();
            $table->string('short_class_label', 64)->nullable();
            $table->string('subject', 64)->nullable();
            $table->string('task_type', 32);
            $table->time('start_time');
            $table->time('end_time');
            $table->unsignedSmallInteger('duration_minutes');
            $table->string('day_rule', 32)->default('DAILY');
            $table->string('status', 24)->default('DRAFT');
            $table->timestamp('published_at')->nullable();
            $table->string('publication_stage', 32)->nullable();
            $table->string('source', 32)->default('MANUAL_DPR');
            $table->string('raw_task_label', 128)->nullable();
            $table->boolean('has_fac_clash')->default(false);
            $table->boolean('has_room_clash')->default(false);
            $table->json('clash_details')->nullable();
            $table->timestamps();

            $table->index(['schedule_date', 'faculty_id', 'start_time'], 'idx_dpr_date_fac_time');
            $table->index(['schedule_date', 'credit_campus_id', 'task_type'], 'idx_dpr_date_credit_type');
            $table->index(['schedule_date', 'campus_id', 'building_id', 'room_id', 'start_time'], 'idx_dpr_date_room_time');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('faculty_dpr_tasks');
        Schema::dropIfExists('ocs_slots');
    }
};
