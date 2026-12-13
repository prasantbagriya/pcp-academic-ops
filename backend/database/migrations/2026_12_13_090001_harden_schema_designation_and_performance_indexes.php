<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('faculty', 'designation')) {
            Schema::table('faculty', function (Blueprint $table): void {
                $table->string('designation', 64)->nullable()->change();
            });
        }

        $this->addIndexIfMissing('users', ['phone'], 'idx_users_phone');
        $this->addIndexIfMissing('users', ['campus_id'], 'idx_users_campus_id');
        $this->addIndexIfMissing('users', ['assigned_building_id'], 'idx_users_assigned_building');
        $this->addIndexIfMissing('faculty', ['phone'], 'idx_faculty_phone');
        $this->addIndexIfMissing('ocs_slots', ['schedule_date', 'batch_id'], 'idx_ocs_date_batch_id');
        $this->addIndexIfMissing('ocs_slots', ['faculty_id'], 'idx_ocs_fac_id');
        $this->addIndexIfMissing('ocs_slots', ['room_id'], 'idx_ocs_room_id');
        $this->addIndexIfMissing('ocs_slots', ['building_id'], 'idx_ocs_bld_id');
        $this->addIndexIfMissing('ocs_slots', ['campus_id'], 'idx_ocs_campus_id');
        $this->addIndexIfMissing('faculty_dpr_tasks', ['credit_campus_id'], 'idx_dpr_credit_campus');
        $this->addIndexIfMissing('faculty_dpr_tasks', ['building_id'], 'idx_dpr_bld_id');
        $this->addIndexIfMissing('faculty_dpr_tasks', ['room_id'], 'idx_dpr_room_id');
        $this->addIndexIfMissing('jobs', ['queue', 'reserved_at', 'available_at'], 'idx_jobs_queue_poll');
    }

    public function down(): void
    {
        // Additive safety policy: keep schema columns and performance indexes intact.
    }

    /**
     * @param  list<string>  $columns
     */
    private function addIndexIfMissing(string $tableName, array $columns, string $indexName): void
    {
        if (! Schema::hasTable($tableName) || Schema::hasIndex($tableName, $indexName)) {
            return;
        }

        foreach ($columns as $column) {
            if (! Schema::hasColumn($tableName, $column)) {
                return;
            }
        }

        Schema::table($tableName, function (Blueprint $table) use ($columns, $indexName): void {
            $table->index($columns, $indexName);
        });
    }
};
