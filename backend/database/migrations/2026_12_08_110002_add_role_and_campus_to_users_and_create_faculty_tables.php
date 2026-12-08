<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('role', 32)->default('TEACHER')->after('email');
            $table->foreignId('campus_id')->nullable()->after('role')->constrained('campuses')->nullOnDelete();
            $table->string('phone', 24)->nullable()->after('campus_id');
            $table->boolean('is_active')->default(true)->after('phone');

            $table->index(['role', 'campus_id'], 'idx_users_role_campus');
        });

        Schema::create('faculty', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();
            $table->string('emp_code', 32)->nullable()->unique();
            $table->string('faculty_code', 32)->unique();
            $table->string('name', 160);
            $table->string('subject', 64)->nullable();
            $table->string('phone', 24)->nullable();
            $table->string('email', 160)->nullable();
            $table->foreignId('home_campus_id')->nullable()->constrained('campuses')->nullOnDelete();
            $table->string('designation', 32)->default('FACULTY');
            $table->time('default_shift_start')->nullable();
            $table->time('default_shift_end')->nullable();
            $table->unsignedSmallInteger('min_daily_duty_minutes')->default(480);
            $table->boolean('monitoring_enabled')->default(true);
            $table->boolean('include_in_low_duty_audit')->default(true);
            $table->boolean('is_hod_excluded')->default(false);
            $table->json('legacy_name_variants')->nullable();
            $table->timestamps();

            $table->index(['home_campus_id', 'monitoring_enabled'], 'idx_faculty_campus_mon');
            $table->index(['include_in_low_duty_audit', 'is_hod_excluded'], 'idx_faculty_audit_flags');
        });

        Schema::create('faculty_campus_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('faculty_id')->constrained('faculty')->cascadeOnDelete();
            $table->foreignId('campus_id')->constrained('campuses')->cascadeOnDelete();
            $table->string('division', 32)->default('ALL');
            $table->boolean('is_primary')->default(false);
            $table->time('shift_opening')->nullable();
            $table->time('shift_closing')->nullable();
            $table->string('source_status', 32)->default('PRESENT');
            $table->string('timing_issue_flag', 160)->nullable();
            $table->timestamps();

            $table->unique(['faculty_id', 'campus_id', 'division'], 'uq_fac_camp_div');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('faculty_campus_assignments');
        Schema::dropIfExists('faculty');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropForeign(['campus_id']);
            $table->dropIndex('idx_users_role_campus');
            $table->dropColumn(['role', 'campus_id', 'phone', 'is_active']);
        });
    }
};
