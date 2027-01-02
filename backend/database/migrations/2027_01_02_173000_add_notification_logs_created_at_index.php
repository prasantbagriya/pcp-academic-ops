<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (
            Schema::hasTable('notification_logs')
            && ! Schema::hasIndex('notification_logs', 'idx_notif_created_user')
            && Schema::hasColumn('notification_logs', 'created_at')
            && Schema::hasColumn('notification_logs', 'user_id')
        ) {
            Schema::table('notification_logs', function (Blueprint $table): void {
                $table->index(['created_at', 'user_id'], 'idx_notif_created_user');
            });
        }
    }

    public function down(): void
    {
        // Additive safety policy: keep performance indexes intact.
    }
};
