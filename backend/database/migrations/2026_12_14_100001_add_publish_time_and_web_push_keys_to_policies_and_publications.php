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
                if (! Schema::hasColumn('operational_policies', 'daily_publish_time')) {
                    $table->string('daily_publish_time', 5)->default('18:00')->after('floor_submission_window_minutes');
                }
                if (! Schema::hasColumn('operational_policies', 'auto_publish_enabled')) {
                    $table->boolean('auto_publish_enabled')->default(true)->after('daily_publish_time');
                }
                if (! Schema::hasColumn('operational_policies', 'web_push_vapid_public_key')) {
                    $table->text('web_push_vapid_public_key')->nullable()->after('auto_publish_enabled');
                }
                if (! Schema::hasColumn('operational_policies', 'web_push_vapid_private_key')) {
                    $table->text('web_push_vapid_private_key')->nullable()->after('web_push_vapid_public_key');
                }
            });
        }

        if (Schema::hasTable('schedule_publications')) {
            Schema::table('schedule_publications', function (Blueprint $table): void {
                if (! Schema::hasColumn('schedule_publications', 'publish_kind')) {
                    $table->string('publish_kind', 32)->nullable()->after('stage');
                }
                if (! Schema::hasColumn('schedule_publications', 'is_auto_dispatched')) {
                    $table->boolean('is_auto_dispatched')->default(false)->after('publish_kind');
                }
                if (! Schema::hasColumn('schedule_publications', 'notifications_dispatched')) {
                    $table->boolean('notifications_dispatched')->default(true)->after('is_auto_dispatched');
                }
                if (! Schema::hasColumn('schedule_publications', 'scheduled_dispatch_at')) {
                    $table->timestamp('scheduled_dispatch_at')->nullable()->after('notifications_dispatched');
                }
                if (! Schema::hasColumn('schedule_publications', 'notifications_dispatched_at')) {
                    $table->timestamp('notifications_dispatched_at')->nullable()->after('scheduled_dispatch_at');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('schedule_publications')) {
            Schema::table('schedule_publications', function (Blueprint $table): void {
                $cols = array_values(array_filter([
                    'notifications_dispatched_at',
                    'scheduled_dispatch_at',
                    'notifications_dispatched',
                    'is_auto_dispatched',
                    'publish_kind',
                ], static fn (string $c): bool => Schema::hasColumn('schedule_publications', $c)));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('operational_policies')) {
            Schema::table('operational_policies', function (Blueprint $table): void {
                $cols = array_values(array_filter([
                    'web_push_vapid_private_key',
                    'web_push_vapid_public_key',
                    'auto_publish_enabled',
                    'daily_publish_time',
                ], static fn (string $c): bool => Schema::hasColumn('operational_policies', $c)));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
