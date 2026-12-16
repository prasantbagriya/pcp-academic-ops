<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('dsp_lectures')) {
            Schema::table('dsp_lectures', function (Blueprint $table): void {
                if (! Schema::hasColumn('dsp_lectures', 'lecture_name')) {
                    $table->string('lecture_name', 180)->nullable()->after('week_no');
                }
                if (! Schema::hasColumn('dsp_lectures', 'topics_json')) {
                    $table->json('topics_json')->nullable()->after('subtopic');
                }
            });
        }
    }

    public function down(): void
    {
        // Additive-only migration per Repository Database Protection Policy.
    }
};
