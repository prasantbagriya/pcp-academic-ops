<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('account_deletion_requests')) {
            Schema::create('account_deletion_requests', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('status', 24)->default('PENDING');
                $table->string('reason', 1000)->nullable();
                $table->string('requested_via', 32)->default('IN_APP');
                $table->timestamp('requested_at')->useCurrent();
                $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->string('review_note', 500)->nullable();
                $table->timestamps();

                $table->index(['user_id', 'status'], 'idx_acct_del_user_status');
                $table->index(['status', 'requested_at'], 'idx_acct_del_status_date');
            });
        }
    }

    public function down(): void
    {
        // Additive-only migration per repository database protection policy.
    }
};
