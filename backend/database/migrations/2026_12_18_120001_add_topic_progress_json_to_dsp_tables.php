<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('dsp_lecture_sessions') && ! Schema::hasColumn('dsp_lecture_sessions', 'topic_progress_json')) {
            Schema::table('dsp_lecture_sessions', function (Blueprint $table): void {
                $table->json('topic_progress_json')->nullable()->after('covered_topic_paths_json');
            });
        }

        if (Schema::hasTable('dsp_lectures') && ! Schema::hasColumn('dsp_lectures', 'topic_progress_json')) {
            Schema::table('dsp_lectures', function (Blueprint $table): void {
                $table->json('topic_progress_json')->nullable()->after('completion_pct');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('dsp_lecture_sessions') && Schema::hasColumn('dsp_lecture_sessions', 'topic_progress_json')) {
            Schema::table('dsp_lecture_sessions', function (Blueprint $table): void {
                $table->dropColumn('topic_progress_json');
            });
        }

        if (Schema::hasTable('dsp_lectures') && Schema::hasColumn('dsp_lectures', 'topic_progress_json')) {
            Schema::table('dsp_lectures', function (Blueprint $table): void {
                $table->dropColumn('topic_progress_json');
            });
        }
    }
};
