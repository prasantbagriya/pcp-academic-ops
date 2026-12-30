<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_passkeys')) {
            return;
        }

        Schema::create('user_passkeys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('credential_id');
            $table->char('credential_id_hash', 64)->unique();
            $table->text('public_key_pem');
            $table->smallInteger('cose_algorithm');
            $table->unsignedBigInteger('sign_count')->default(0);
            $table->string('aaguid', 36)->nullable();
            $table->json('transports')->nullable();
            $table->string('device_name', 120);
            $table->string('user_agent', 255)->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_reason', 160)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'is_active'], 'idx_user_passkeys_user_active');
        });
    }

    public function down(): void
    {
        // Additive safety policy: never drop populated auth tables in production.
        if (app()->environment('testing')) {
            Schema::dropIfExists('user_passkeys');
        }
    }
};
