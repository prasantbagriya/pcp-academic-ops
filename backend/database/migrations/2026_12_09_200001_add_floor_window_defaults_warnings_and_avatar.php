<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operational_policies', function (Blueprint $table): void {
            $table->unsignedSmallInteger('floor_submission_window_minutes')
                ->default(30)
                ->after('weekly_flag_require_both');
        });

        Schema::table('monitoring_logs', function (Blueprint $table): void {
            $table->boolean('floor_defaulted')->default(false)->after('missed_before_next_class');
            $table->string('floor_default_type', 32)->nullable()->after('floor_defaulted');
            $table->string('floor_miss_reason', 500)->nullable()->after('floor_default_type');
            $table->foreignId('corrected_by_user_id')
                ->nullable()
                ->after('floor_miss_reason')
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('corrected_at')->nullable()->after('corrected_by_user_id');
        });

        Schema::create('floor_missed_escalations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('dpr_task_id')->unique()->constrained('faculty_dpr_tasks')->cascadeOnDelete();
            $table->foreignId('floor_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('building_id')->nullable()->constrained('buildings')->nullOnDelete();
            $table->string('miss_type', 32)->default('MISSED_ENTRY');
            $table->string('floor_miss_reason', 500);
            $table->json('proposed_payload')->nullable();
            $table->string('status', 24)->default('PENDING');
            $table->foreignId('resolved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'building_id']);
            $table->index(['floor_user_id', 'status']);
        });

        Schema::create('floor_incharge_warnings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('floor_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('issued_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('building_id')->nullable()->constrained('buildings')->nullOnDelete();
            $table->foreignId('dpr_task_id')->nullable()->constrained('faculty_dpr_tasks')->nullOnDelete();
            $table->date('warning_date');
            $table->date('week_start_date');
            $table->string('category', 32)->default('MISSED_WINDOW');
            $table->string('reason', 500);
            $table->string('status', 24)->default('OPEN');
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamps();

            $table->index(['floor_user_id', 'status', 'warning_date'], 'fi_warn_user_status_date_idx');
            $table->index(['building_id', 'warning_date'], 'fi_warn_bld_date_idx');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->mediumText('avatar_data')->nullable()->after('bio_notes');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('avatar_data');
        });

        Schema::dropIfExists('floor_incharge_warnings');
        Schema::dropIfExists('floor_missed_escalations');

        Schema::table('monitoring_logs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('corrected_by_user_id');
            $table->dropColumn([
                'floor_defaulted',
                'floor_default_type',
                'floor_miss_reason',
                'corrected_at',
            ]);
        });

        Schema::table('operational_policies', function (Blueprint $table): void {
            $table->dropColumn('floor_submission_window_minutes');
        });
    }
};
