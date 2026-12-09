<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('buildings', 'is_active')) {
            Schema::table('buildings', function (Blueprint $table): void {
                $table->boolean('is_active')->default(true)->after('stream');
            });
        }

        if (! Schema::hasColumn('ocs_divisions', 'is_active')) {
            Schema::table('ocs_divisions', function (Blueprint $table): void {
                $table->boolean('is_active')->default(true)->after('stream');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('ocs_divisions', 'is_active')) {
            Schema::table('ocs_divisions', function (Blueprint $table): void {
                $table->dropColumn('is_active');
            });
        }

        if (Schema::hasColumn('buildings', 'is_active')) {
            Schema::table('buildings', function (Blueprint $table): void {
                $table->dropColumn('is_active');
            });
        }
    }
};
