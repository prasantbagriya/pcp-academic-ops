<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('operational_policies')) {
            return;
        }

        Schema::table('operational_policies', function (Blueprint $table): void {
            if (! Schema::hasColumn('operational_policies', 'auto_notice_on_late_approval')) {
                $table->boolean('auto_notice_on_late_approval')->default(false)->after('auto_send_ca_enabled');
            }
        });
    }

    public function down(): void
    {
        // Additive-only migration per Repository Database Protection Policy.
    }
};
