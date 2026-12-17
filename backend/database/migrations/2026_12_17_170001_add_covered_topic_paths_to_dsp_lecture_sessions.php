<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('dsp_lecture_sessions') || Schema::hasColumn('dsp_lecture_sessions', 'covered_topic_paths_json')) {
            return;
        }

        Schema::table('dsp_lecture_sessions', function (Blueprint $table): void {
            $table->json('covered_topic_paths_json')->nullable()->after('remaining_subtopic');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('dsp_lecture_sessions') && Schema::hasColumn('dsp_lecture_sessions', 'covered_topic_paths_json')) {
            Schema::table('dsp_lecture_sessions', function (Blueprint $table): void {
                $table->dropColumn('covered_topic_paths_json');
            });
        }
    }
};
