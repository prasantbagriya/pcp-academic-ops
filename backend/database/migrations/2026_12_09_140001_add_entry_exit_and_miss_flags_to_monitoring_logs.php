<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('monitoring_logs', function (Blueprint $table): void {
            $table->timestamp('entry_submitted_at')->nullable()->after('remark');
            $table->timestamp('exit_submitted_at')->nullable()->after('entry_submitted_at');
            $table->boolean('missed_before_next_class')->default(false)->after('exit_submitted_at');
        });
    }

    public function down(): void
    {
        Schema::table('monitoring_logs', function (Blueprint $table): void {
            $table->dropColumn([
                'entry_submitted_at',
                'exit_submitted_at',
                'missed_before_next_class',
            ]);
        });
    }
};
