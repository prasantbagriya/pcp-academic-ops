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
        if (! Schema::hasTable('task_types')) {
            return;
        }

        DB::table('task_types')
            ->where('code', 'SMDP')
            ->update([
                'is_batch_conflict_eligible' => false,
                'updated_at' => now(),
            ]);

        TaskTypeOption::flushCache();
    }

    public function down(): void
    {
        // Additive/safe configuration migration: preserve data safely.
    }
};
