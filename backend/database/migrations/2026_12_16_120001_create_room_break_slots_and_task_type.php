<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('room_break_slots')) {
            Schema::create('room_break_slots', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('campus_id')->constrained('campuses')->cascadeOnDelete();
                $table->foreignId('building_id')->constrained('buildings')->cascadeOnDelete();
                $table->foreignId('room_id')->constrained('rooms')->cascadeOnDelete();
                $table->date('schedule_date')->nullable();
                $table->string('break_kind', 24)->default('LUNCH_BREAK');
                $table->string('label', 80)->nullable();
                $table->string('start_time', 8);
                $table->string('end_time', 8);
                $table->unsignedSmallInteger('duration_minutes')->default(0);
                $table->boolean('is_active')->default(true);
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['room_id', 'schedule_date', 'is_active'], 'idx_room_breaks_room_date');
                $table->index(['campus_id', 'is_active'], 'idx_room_breaks_campus');
                $table->index(['building_id', 'is_active'], 'idx_room_breaks_building');
            });
        }

        if (Schema::hasTable('task_types')) {
            $exists = DB::table('task_types')->where('code', 'ROOM_BREAK')->exists();
            if (! $exists) {
                $row = [
                    'code' => 'ROOM_BREAK',
                    'name' => 'Room / Class Break',
                    'description' => 'Classroom-specific recess or short break window (excluded from duty hours and room locks).',
                    'scope' => 'OCS',
                    'counts_toward_duty_hours' => false,
                    'occupies_room' => false,
                    'is_batch_conflict_eligible' => false,
                    'priority_rank' => 0,
                    'is_system' => true,
                    'is_active' => true,
                    'sort_order' => 12,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
                if (Schema::hasColumn('task_types', 'color')) {
                    $row['color'] = '#FDE68A';
                }
                DB::table('task_types')->insert($row);
            }
        }
    }

    public function down(): void
    {
        // Additive migration: preserve tables and historical break records safely.
    }
};
