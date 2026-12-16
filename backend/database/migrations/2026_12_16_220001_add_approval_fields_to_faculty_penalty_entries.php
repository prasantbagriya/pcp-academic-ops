<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('faculty_penalty_entries')) {
            return;
        }

        Schema::table('faculty_penalty_entries', function (Blueprint $table): void {
            if (! Schema::hasColumn('faculty_penalty_entries', 'approved_by_user_id')) {
                $table->foreignId('approved_by_user_id')->nullable()->after('recorded_by_user_id')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('faculty_penalty_entries', 'approved_at')) {
                $table->timestamp('approved_at')->nullable()->after('approved_by_user_id');
            }
            if (! Schema::hasColumn('faculty_penalty_entries', 'approval_note')) {
                $table->text('approval_note')->nullable()->after('approved_at');
            }
        });
    }

    public function down(): void
    {
        // Additive-only migration per Repository Database Protection Policy.
    }
};
