<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('penalty_rules')) {
            return;
        }

        Schema::table('penalty_rules', function (Blueprint $table): void {
            if (! Schema::hasColumn('penalty_rules', 'min_late_minutes')) {
                $table->unsignedSmallInteger('min_late_minutes')->nullable()->after('is_automated');
            }
            if (! Schema::hasColumn('penalty_rules', 'max_late_minutes')) {
                $table->unsignedSmallInteger('max_late_minutes')->nullable()->after('min_late_minutes');
            }
        });

        // Backfill default minute ranges only for rows that do not yet have custom thresholds.
        $defaults = [
            'LATE_5M' => ['min_late_minutes' => 5, 'max_late_minutes' => 9],
            'LATE_10M' => ['min_late_minutes' => 10, 'max_late_minutes' => 19],
            'LATE_20M' => ['min_late_minutes' => 20, 'max_late_minutes' => null],
        ];
        foreach ($defaults as $code => $range) {
            DB::table('penalty_rules')
                ->where('code', $code)
                ->whereNull('min_late_minutes')
                ->update($range);
        }
    }

    public function down(): void
    {
        // Additive-only migration per Repository Database Protection Policy.
    }
};
