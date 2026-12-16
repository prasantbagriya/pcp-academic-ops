<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('custom_push_broadcasts')) {
            Schema::create('custom_push_broadcasts', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('campus_id')->nullable()->constrained('campuses')->nullOnDelete();
                $table->string('title', 120);
                $table->text('body');
                $table->string('category', 32)->default('ANNOUNCEMENT');
                $table->string('target_mode', 24)->default('ALL_WING');
                $table->json('target_roles')->nullable();
                $table->json('target_user_ids')->nullable();
                $table->string('target_url', 180)->default('/teacher');
                $table->string('dispatch_mode', 16)->default('NOW');
                $table->timestamp('scheduled_for')->nullable();
                $table->string('status', 20)->default('SCHEDULED');
                $table->timestamp('sent_at')->nullable();
                $table->unsignedInteger('recipients_count')->default(0);
                $table->unsignedInteger('push_attempted_count')->default(0);
                $table->unsignedInteger('push_delivered_count')->default(0);
                $table->boolean('fcm_configured')->default(false);
                $table->json('delivery_summary')->nullable();
                $table->timestamps();

                $table->index(['status', 'scheduled_for'], 'cpb_status_scheduled_idx');
                $table->index(['campus_id', 'created_at'], 'cpb_campus_created_idx');
            });
        }
    }

    public function down(): void
    {
        // Additive-only migration per Repository Database Protection Policy.
    }
};
