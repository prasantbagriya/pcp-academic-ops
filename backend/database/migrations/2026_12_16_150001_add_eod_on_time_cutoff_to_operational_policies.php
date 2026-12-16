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
                if (! Schema::hasColumn('operational_policies', 'eod_on_time_cutoff')) {
                    $table->string('eod_on_time_cutoff', 5)->default('23:59')->after('daily_publish_time');
                }
            });
        }
    }

    public function down(): void
    {
        // Additive-only migration policy: preserve operational policy settings.
    }
};
