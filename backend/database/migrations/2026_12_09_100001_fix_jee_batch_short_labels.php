<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Repair legacy imported JEE batches/slots that previously matched "IGNITER" -> "11th NEET"
        foreach (['batches', 'ocs_slots', 'faculty_dpr_tasks'] as $table) {
            $col = $table === 'batches' ? 'name' : 'batch_display';
            DB::table($table)
                ->where($col, 'like', '%J-Igniters%')
                ->where('short_class_label', 'like', '%NEET%')
                ->update(['short_class_label' => '11th JEE']);

            DB::table($table)
                ->where(function ($q) use ($col): void {
                    $q->where($col, 'like', '%J-Ventures%')
                        ->orWhere($col, 'like', '%J-Exponents%')
                        ->orWhere($col, 'like', '%J-Optimus%')
                        ->orWhere($col, 'like', '%J-Spartan%')
                        ->orWhere($col, 'like', '%J-360%');
                })
                ->where('short_class_label', 'like', '%NEET%')
                ->update(['short_class_label' => '12th JEE']);
        }
    }

    public function down(): void
    {
        // Data repair migration; no destructive rollback
    }
};
