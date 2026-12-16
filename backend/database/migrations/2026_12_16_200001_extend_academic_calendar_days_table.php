<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('academic_calendar_days')) {
            return;
        }

        Schema::table('academic_calendar_days', function (Blueprint $table): void {
            if (! Schema::hasColumn('academic_calendar_days', 'end_date')) {
                $table->date('end_date')->nullable()->after('calendar_date');
            }
            if (! Schema::hasColumn('academic_calendar_days', 'group_uuid')) {
                $table->string('group_uuid', 36)->nullable()->after('end_date');
                $table->index('group_uuid', 'acd_group_uuid_idx');
            }
            if (! Schema::hasColumn('academic_calendar_days', 'description')) {
                $table->text('description')->nullable()->after('title');
            }
            if (! Schema::hasColumn('academic_calendar_days', 'applies_to')) {
                $table->string('applies_to', 24)->default('ALL')->after('description');
            }
            if (! Schema::hasColumn('academic_calendar_days', 'is_half_day')) {
                $table->boolean('is_half_day')->default(false)->after('applies_to');
            }
            if (! Schema::hasColumn('academic_calendar_days', 'day_weight')) {
                $table->decimal('day_weight', 3, 2)->default(1.00)->after('is_half_day');
            }
            if (! Schema::hasColumn('academic_calendar_days', 'lock_schedule')) {
                $table->boolean('lock_schedule')->default(true)->after('day_weight');
            }
            if (! Schema::hasColumn('academic_calendar_days', 'is_active')) {
                $table->boolean('is_active')->default(true)->after('lock_schedule');
                $table->index(['is_active', 'calendar_date'], 'acd_active_date_idx');
            }
            if (! Schema::hasColumn('academic_calendar_days', 'archived_at')) {
                $table->timestamp('archived_at')->nullable()->after('is_active');
            }
            if (! Schema::hasColumn('academic_calendar_days', 'archived_by_user_id')) {
                $table->foreignId('archived_by_user_id')->nullable()->after('archived_at')->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        // Additive-only migration per Repository Database Protection Policy.
    }
};
