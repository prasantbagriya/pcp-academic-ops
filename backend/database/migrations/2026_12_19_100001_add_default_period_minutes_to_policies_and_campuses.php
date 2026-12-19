<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('operational_policies') && ! Schema::hasColumn('operational_policies', 'default_period_minutes')) {
            Schema::table('operational_policies', function (Blueprint $table): void {
                $table->unsignedSmallInteger('default_period_minutes')
                    ->default(80)
                    ->after('dsp_slip_alert_days');
            });
        }

        if (Schema::hasTable('campuses') && ! Schema::hasColumn('campuses', 'default_period_minutes')) {
            Schema::table('campuses', function (Blueprint $table): void {
                $table->unsignedSmallInteger('default_period_minutes')
                    ->nullable()
                    ->after('lunch_break_late_alert_minutes');
            });
        }
    }

    public function down(): void
    {
        // Additive-only migration policy: keep historical columns intact without dropping.
    }
};
