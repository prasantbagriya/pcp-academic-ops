<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('operational_policies') && ! Schema::hasColumn('operational_policies', 'cl_deduction_enabled')) {
            Schema::table('operational_policies', function (Blueprint $table): void {
                $table->boolean('cl_deduction_enabled')
                    ->default(true)
                    ->after('auto_publish_enabled');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('operational_policies') && Schema::hasColumn('operational_policies', 'cl_deduction_enabled')) {
            Schema::table('operational_policies', function (Blueprint $table): void {
                $table->dropColumn('cl_deduction_enabled');
            });
        }
    }
};
