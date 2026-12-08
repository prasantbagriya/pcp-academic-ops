<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('punctuality_objections', function (Blueprint $table): void {
            $table->dropForeign(['monitoring_log_id']);
        });

        Schema::table('punctuality_objections', function (Blueprint $table): void {
            $table->unsignedBigInteger('monitoring_log_id')->nullable()->change();
            $table->foreignId('dpr_task_id')->nullable()->after('monitoring_log_id')->constrained('faculty_dpr_tasks')->nullOnDelete();
            $table->date('task_date')->nullable()->after('faculty_id');
            $table->string('resolution_type', 32)->default('SCHEDULE_ERROR')->after('week_start_date');
            $table->string('requested_status', 24)->nullable()->after('reason_text');
            $table->time('requested_in_time')->nullable()->after('requested_status');
            $table->time('requested_out_time')->nullable()->after('requested_in_time');
            $table->string('adjusted_status', 24)->nullable()->after('adjusted_out_time');
            $table->unsignedSmallInteger('adjusted_credit_minutes')->nullable()->after('adjusted_status');

            $table->index(['faculty_id', 'task_date'], 'idx_obj_fac_task_date');
            $table->foreign('monitoring_log_id')->references('id')->on('monitoring_logs')->nullOnDelete();
        });

        Schema::create('teacher_notices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('faculty_id')->constrained('faculty')->cascadeOnDelete();
            $table->foreignId('issued_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('related_objection_id')->nullable()->constrained('punctuality_objections')->nullOnDelete();
            $table->date('notice_date');
            $table->date('week_start_date');
            $table->string('category', 32)->default('NOTICE');
            $table->string('severity', 16)->default('INFO');
            $table->string('title', 200);
            $table->text('message');
            $table->string('email_status', 24)->default('PENDING');
            $table->text('email_error')->nullable();
            $table->string('push_status', 24)->default('IN_APP_READY');
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamps();

            $table->index(['faculty_id', 'notice_date'], 'idx_notice_fac_date');
            $table->index(['faculty_id', 'week_start_date'], 'idx_notice_fac_week');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_notices');

        Schema::table('punctuality_objections', function (Blueprint $table): void {
            $table->dropForeign(['dpr_task_id']);
            $table->dropIndex('idx_obj_fac_task_date');
            $table->dropColumn([
                'dpr_task_id',
                'task_date',
                'resolution_type',
                'requested_status',
                'requested_in_time',
                'requested_out_time',
                'adjusted_status',
                'adjusted_credit_minutes',
            ]);
        });
    }
};
