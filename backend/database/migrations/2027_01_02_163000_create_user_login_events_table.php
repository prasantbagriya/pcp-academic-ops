<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_login_events')) {
            return;
        }

        Schema::create('user_login_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('campus_id')->nullable()->index();
            $table->string('user_role', 40)->index();
            $table->string('auth_mode', 16)->default('cookie');
            $table->string('device_type', 24)->default('DESKTOP_WEB');
            $table->string('device_label', 120)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->date('login_date_ist')->index();
            $table->timestamp('logged_in_at')->index();
            $table->timestamps();

            $table->index(['login_date_ist', 'campus_id'], 'idx_ule_date_campus');
            $table->index(['user_id', 'logged_in_at'], 'idx_ule_user_logged_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_login_events');
    }
};
