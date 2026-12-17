<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('question_paper_tasks')) {
            return;
        }

        Schema::create('question_paper_tasks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campus_id')->nullable()->constrained('campuses')->nullOnDelete();
            $table->foreignId('faculty_id')->constrained('faculty')->cascadeOnDelete();
            $table->foreignId('assigned_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 180);
            $table->string('exam_type', 60)->default('Minor Test');
            $table->string('batch_label', 120)->nullable();
            $table->string('subject', 80)->nullable();
            $table->unsignedSmallInteger('question_count')->nullable();
            $table->text('instructions')->nullable();
            $table->timestamp('due_at');
            $table->string('status', 32)->default('ASSIGNED');
            $table->timestamp('submitted_at')->nullable();
            $table->text('submission_note')->nullable();
            $table->string('submission_link', 500)->nullable();
            $table->unsignedInteger('late_by_minutes')->default(0);
            $table->unsignedSmallInteger('correction_count')->default(0);
            $table->text('correction_note')->nullable();
            $table->timestamp('correction_logged_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('verified_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('delay_penalty_entry_id')->nullable()->constrained('faculty_penalty_entries')->nullOnDelete();
            $table->foreignId('correction_penalty_entry_id')->nullable()->constrained('faculty_penalty_entries')->nullOnDelete();
            $table->foreignId('linked_notice_id')->nullable()->constrained('teacher_notices')->nullOnDelete();
            $table->timestamp('overdue_flagged_at')->nullable();
            $table->timestamps();

            $table->index(['faculty_id', 'status'], 'qpt_faculty_status_idx');
            $table->index(['campus_id', 'due_at'], 'qpt_campus_due_idx');
            $table->index(['status', 'due_at'], 'qpt_status_due_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('question_paper_tasks')) {
            Schema::dropIfExists('question_paper_tasks');
        }
    }
};
