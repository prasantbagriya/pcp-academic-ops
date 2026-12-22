<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('operational_policies')) {
            Schema::table('operational_policies', function (Blueprint $table): void {
                if (! Schema::hasColumn('operational_policies', 'eod_deadline_mode')) {
                    $table->string('eod_deadline_mode', 24)
                        ->default('FIXED_CUTOFF')
                        ->after('eod_on_time_cutoff');
                }
                if (! Schema::hasColumn('operational_policies', 'eod_after_last_class_minutes')) {
                    $table->unsignedSmallInteger('eod_after_last_class_minutes')
                        ->default(60)
                        ->after('eod_deadline_mode');
                }
            });
        }

        if (Schema::hasTable('wing_time_slots')) {
            Schema::table('wing_time_slots', function (Blueprint $table): void {
                if (! Schema::hasColumn('wing_time_slots', 'effective_from')) {
                    $table->date('effective_from')->nullable()->after('sort_order');
                }
                if (! Schema::hasColumn('wing_time_slots', 'effective_to')) {
                    $table->date('effective_to')->nullable()->after('effective_from');
                }
                if (! Schema::hasColumn('wing_time_slots', 'replaced_by_id')) {
                    $table->foreignId('replaced_by_id')
                        ->nullable()
                        ->after('effective_to')
                        ->constrained('wing_time_slots')
                        ->nullOnDelete();
                }
            });
        }

        if (! Schema::hasTable('wing_time_slot_replacements')) {
            Schema::create('wing_time_slot_replacements', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('campus_id')->constrained('campuses')->cascadeOnDelete();
                $table->foreignId('old_wing_time_slot_id')->nullable()->constrained('wing_time_slots')->nullOnDelete();
                $table->foreignId('new_wing_time_slot_id')->nullable()->constrained('wing_time_slots')->nullOnDelete();
                $table->string('old_start_time', 5);
                $table->string('old_end_time', 5);
                $table->string('new_start_time', 5);
                $table->string('new_end_time', 5);
                $table->date('effective_from');
                $table->unsignedInteger('affected_ocs_slots_count')->default(0);
                $table->unsignedInteger('affected_dpr_tasks_count')->default(0);
                $table->string('reason', 255)->nullable();
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['campus_id', 'effective_from'], 'idx_wts_repl_campus_date');
            });
        }

        if (Schema::hasTable('dsp_plans')) {
            Schema::table('dsp_plans', function (Blueprint $table): void {
                if (! Schema::hasColumn('dsp_plans', 'class_label')) {
                    $table->string('class_label', 64)->nullable()->after('batch_display');
                }
                if (! Schema::hasColumn('dsp_plans', 'is_master_plan')) {
                    $table->boolean('is_master_plan')->default(false)->after('version_no');
                    $table->index(['is_master_plan', 'subject', 'class_label'], 'idx_dsp_master_sub_class');
                }
                if (! Schema::hasColumn('dsp_plans', 'master_plan_id')) {
                    $table->foreignId('master_plan_id')
                        ->nullable()
                        ->after('is_master_plan')
                        ->constrained('dsp_plans')
                        ->nullOnDelete();
                    $table->index('master_plan_id', 'idx_dsp_master_plan_id');
                }
            });
        }
    }

    public function down(): void
    {
        // Additive-only migration policy: preserve historical tables and columns without dropping.
    }
};
