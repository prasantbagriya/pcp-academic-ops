<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'notifications_seen_before_id')) {
                $table->unsignedBigInteger('notifications_seen_before_id')->nullable()->after('remember_token');
            }
            if (! Schema::hasColumn('users', 'notifications_cleared_before_id')) {
                $table->unsignedBigInteger('notifications_cleared_before_id')->nullable()->after('notifications_seen_before_id');
            }
        });

        if (! Schema::hasTable('notification_dismissals')) {
            Schema::create('notification_dismissals', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('notification_log_id')->constrained('notification_logs')->cascadeOnDelete();
                $table->timestamp('created_at')->nullable();
                $table->unique(['user_id', 'notification_log_id'], 'notif_dismiss_user_log_unique');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('notification_dismissals')) {
            Schema::drop('notification_dismissals');
        }

        Schema::table('users', function (Blueprint $table): void {
            if (Schema::hasColumn('users', 'notifications_cleared_before_id')) {
                $table->dropColumn('notifications_cleared_before_id');
            }
            if (Schema::hasColumn('users', 'notifications_seen_before_id')) {
                $table->dropColumn('notifications_seen_before_id');
            }
        });
    }
};
