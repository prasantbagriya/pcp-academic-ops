<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('faculty_leaves')) {
            Schema::table('faculty_leaves', function (Blueprint $table): void {
                if (! Schema::hasColumn('faculty_leaves', 'leave_scope')) {
                    $table->string('leave_scope', 24)->default('FULL_DAY')->after('leave_type');
                }
                if (! Schema::hasColumn('faculty_leaves', 'start_time')) {
                    $table->time('start_time')->nullable()->after('leave_scope');
                }
                if (! Schema::hasColumn('faculty_leaves', 'end_time')) {
                    $table->time('end_time')->nullable()->after('start_time');
                }
                if (! Schema::hasColumn('faculty_leaves', 'leave_group_uuid')) {
                    $table->string('leave_group_uuid', 36)->nullable()->after('end_time');
                    $table->index('leave_group_uuid', 'idx_fac_leaves_group_uuid');
                }
                if (! Schema::hasColumn('faculty_leaves', 'role_snapshot')) {
                    $table->string('role_snapshot', 32)->nullable()->after('leave_group_uuid');
                    $table->index(['role_snapshot', 'leave_date', 'status'], 'idx_fac_leaves_role_date');
                }
                if (! Schema::hasColumn('faculty_leaves', 'requested_by_user_id')) {
                    $table->foreignId('requested_by_user_id')->nullable()->after('approved_by_user_id')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('faculty_leaves', 'decision_note')) {
                    $table->string('decision_note', 255)->nullable()->after('reason');
                }
            });
        }

        if (! Schema::hasTable('staff_coverage_overrides')) {
            Schema::create('staff_coverage_overrides', function (Blueprint $table): void {
                $table->id();
                $table->date('coverage_date');
                $table->string('role_type', 32)->default('OCS_SCHEDULER');
                $table->foreignId('campus_id')->constrained('campuses')->cascadeOnDelete();
                $table->foreignId('building_id')->nullable()->constrained('buildings')->nullOnDelete();
                $table->foreignId('original_user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('replacement_user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('assigned_by_user_id')->constrained('users')->cascadeOnDelete();
                $table->string('reason', 255)->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['coverage_date', 'role_type', 'campus_id'], 'idx_staff_cov_date_role_camp');
                $table->index(['replacement_user_id', 'coverage_date', 'is_active'], 'idx_staff_cov_repl_date');
                $table->index(['original_user_id', 'coverage_date'], 'idx_staff_cov_orig_date');
            });
        }
    }

    public function down(): void
    {
        // Additive-only migration policy: leave & coverage records stay preserved.
    }
};
