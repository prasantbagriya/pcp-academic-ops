<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operational_policies', function (Blueprint $table): void {
            $table->id();
            $table->string('lunch_window_start', 5)->default('13:00');
            $table->string('lunch_window_end', 5)->default('13:40');
            $table->unsignedSmallInteger('mid_break_max_minutes')->default(40);
            $table->unsignedSmallInteger('lunch_break_late_alert_minutes')->default(5);
            $table->unsignedSmallInteger('single_class_late_flag_minutes')->default(5);
            $table->unsignedSmallInteger('weekly_late_days_threshold')->default(3);
            $table->unsignedSmallInteger('weekly_late_total_minutes_threshold')->default(8);
            $table->boolean('weekly_flag_require_both')->default(false);
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('teacher_punctuality_flags', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('faculty_id')->constrained('faculty')->cascadeOnDelete();
            $table->string('flag_scope', 32);
            $table->string('trigger_mode', 32)->default('AUTO_DETECTED');
            $table->date('flag_date');
            $table->date('week_start_date');
            $table->unsignedSmallInteger('late_days_count')->default(0);
            $table->unsignedSmallInteger('late_minutes_total')->default(0);
            $table->string('trigger_reason', 255);
            $table->string('status', 24)->default('OPEN');
            $table->foreignId('flagged_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('resolved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('resolution_note')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['week_start_date', 'flag_scope', 'status'], 'idx_tpf_week_scope_stat');
            $table->index(['faculty_id', 'flag_date'], 'idx_tpf_fac_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_punctuality_flags');
        Schema::dropIfExists('operational_policies');
    }
};
