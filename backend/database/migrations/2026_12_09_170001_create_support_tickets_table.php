<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_tickets', function (Blueprint $table): void {
            $table->id();
            $table->string('ticket_code', 32)->unique();
            $table->string('source_type', 32)->default('RUNTIME_BUG')->index();
            $table->unsignedBigInteger('reporter_user_id')->nullable()->index();
            $table->string('reporter_name', 160)->nullable();
            $table->string('reporter_email', 160)->nullable();
            $table->string('reporter_phone', 32)->nullable();
            $table->string('reporter_role', 48)->nullable();
            $table->string('page_url', 255)->nullable();
            $table->string('error_title', 255);
            $table->text('user_message')->nullable();
            $table->text('error_details')->nullable();
            $table->json('technical_context')->nullable();
            $table->string('screenshot_path', 255)->nullable();
            $table->string('screenshot_mime', 64)->nullable();
            $table->string('status', 24)->default('OPEN')->index();
            $table->text('owner_notes')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_tickets');
    }
};
