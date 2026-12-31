<?php

declare(strict_types=1);

use App\Models\TaskTypeOption;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('task_types')) {
            DB::table('task_types')
                ->whereIn('code', ['SMDP', 'DOUBT_CLEARING'])
                ->update([
                    'is_batch_conflict_eligible' => false,
                    'updated_at' => now(),
                ]);

            TaskTypeOption::flushCache();
        }

        if (Schema::hasTable('room_types')) {
            DB::table('room_types')
                ->whereIn('code', ['DOUBT_HALL', 'SMTP'])
                ->update([
                    'is_exclusive' => false,
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        // Additive/safe configuration migration: preserve data safely.
    }
};
