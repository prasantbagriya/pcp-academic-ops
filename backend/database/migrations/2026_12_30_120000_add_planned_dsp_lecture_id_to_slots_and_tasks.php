<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ocs_slots') && ! Schema::hasColumn('ocs_slots', 'planned_dsp_lecture_id')) {
            Schema::table('ocs_slots', function (Blueprint $table): void {
                $table->foreignId('planned_dsp_lecture_id')
                    ->nullable()
                    ->after('topic_name')
                    ->constrained('dsp_lectures')
                    ->nullOnDelete();
                $table->index('planned_dsp_lecture_id', 'idx_ocs_slots_planned_dsp_lec');
            });
        }

        if (Schema::hasTable('faculty_dpr_tasks') && ! Schema::hasColumn('faculty_dpr_tasks', 'planned_dsp_lecture_id')) {
            Schema::table('faculty_dpr_tasks', function (Blueprint $table): void {
                $table->foreignId('planned_dsp_lecture_id')
                    ->nullable()
                    ->after('topic_name')
                    ->constrained('dsp_lectures')
                    ->nullOnDelete();
                $table->index('planned_dsp_lecture_id', 'idx_dpr_tasks_planned_dsp_lec');
            });
        }
    }

    public function down(): void
    {
        // Additive safety policy: never drop populated columns outside automated testing.
        if (! app()->environment('testing')) {
            return;
        }

        if (Schema::hasTable('ocs_slots') && Schema::hasColumn('ocs_slots', 'planned_dsp_lecture_id')) {
            Schema::table('ocs_slots', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('planned_dsp_lecture_id');
            });
        }

        if (Schema::hasTable('faculty_dpr_tasks') && Schema::hasColumn('faculty_dpr_tasks', 'planned_dsp_lecture_id')) {
            Schema::table('faculty_dpr_tasks', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('planned_dsp_lecture_id');
            });
        }
    }
};
