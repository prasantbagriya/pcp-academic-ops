<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ocs_slots', function (Blueprint $table): void {
            $table->index(['schedule_date', 'ocs_division_id'], 'idx_ocs_date_division');
            $table->index(['schedule_date', 'faculty_id'], 'idx_ocs_date_faculty');
            $table->index(['schedule_date', 'building_id', 'room_id'], 'idx_ocs_date_room');
        });

        Schema::table('faculty_dpr_tasks', function (Blueprint $table): void {
            $table->index(['schedule_date', 'faculty_id'], 'idx_dpr_date_faculty');
            $table->index(['schedule_date', 'building_id', 'room_id'], 'idx_dpr_date_room');
        });
    }

    public function down(): void
    {
        Schema::table('ocs_slots', function (Blueprint $table): void {
            $table->dropIndex('idx_ocs_date_division');
            $table->dropIndex('idx_ocs_date_faculty');
            $table->dropIndex('idx_ocs_date_room');
        });

        Schema::table('faculty_dpr_tasks', function (Blueprint $table): void {
            $table->dropIndex('idx_dpr_date_faculty');
            $table->dropIndex('idx_dpr_date_room');
        });
    }
};
