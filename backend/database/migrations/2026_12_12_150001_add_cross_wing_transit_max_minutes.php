<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operational_policies', function (Blueprint $table): void {
            if (! Schema::hasColumn('operational_policies', 'cross_wing_transit_max_minutes')) {
                $table->unsignedSmallInteger('cross_wing_transit_max_minutes')
                    ->default(20)
                    ->after('mid_break_max_minutes');
            }
        });

        Schema::table('campuses', function (Blueprint $table): void {
            if (! Schema::hasColumn('campuses', 'cross_wing_transit_max_minutes')) {
                $table->unsignedSmallInteger('cross_wing_transit_max_minutes')
                    ->nullable()
                    ->after('mid_break_max_minutes');
            }
        });
    }

    public function down(): void
    {
        Schema::table('campuses', function (Blueprint $table): void {
            if (Schema::hasColumn('campuses', 'cross_wing_transit_max_minutes')) {
                $table->dropColumn('cross_wing_transit_max_minutes');
            }
        });

        Schema::table('operational_policies', function (Blueprint $table): void {
            if (Schema::hasColumn('operational_policies', 'cross_wing_transit_max_minutes')) {
                $table->dropColumn('cross_wing_transit_max_minutes');
            }
        });
    }
};
