<?php

declare(strict_types=1);

use App\Models\TaskTypeOption;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('task_types') && ! Schema::hasColumn('task_types', 'color')) {
            Schema::table('task_types', function (Blueprint $table): void {
                $table->string('color', 24)->nullable()->after('scope');
            });
        }

        if (Schema::hasTable('task_types') && Schema::hasColumn('task_types', 'color')) {
            foreach (TaskTypeOption::defaultRows() as $row) {
                DB::table('task_types')
                    ->where('code', $row['code'])
                    ->whereNull('color')
                    ->update(['color' => $row['color']]);
            }
        }
    }

    public function down(): void
    {
        // Additive-only schema policy (AGENTS.md): color column retained intentionally.
    }
};
