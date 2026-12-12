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
        if (! Schema::hasTable('task_types')) {
            Schema::create('task_types', function (Blueprint $table): void {
                $table->id();
                $table->string('code', 32)->unique();
                $table->string('name', 80);
                $table->string('description', 255)->nullable();
                $table->string('scope', 16)->default('ALL');
                $table->boolean('counts_toward_duty_hours')->default(true);
                $table->boolean('occupies_room')->default(true);
                $table->boolean('is_batch_conflict_eligible')->default(false);
                $table->unsignedSmallInteger('priority_rank')->default(70);
                $table->boolean('is_system')->default(false);
                $table->boolean('is_active')->default(true);
                $table->unsignedSmallInteger('sort_order')->default(50);
                $table->timestamps();
            });
        }

        if (DB::table('task_types')->count() === 0) {
            $now = now();
            DB::table('task_types')->insert([
                [
                    'code' => 'OFFLINE_CLASS',
                    'name' => 'Class',
                    'description' => 'Offline classroom lecture in OCS Grid and Faculty DPR.',
                    'scope' => 'ALL',
                    'counts_toward_duty_hours' => true,
                    'occupies_room' => true,
                    'is_batch_conflict_eligible' => true,
                    'priority_rank' => 100,
                    'is_system' => true,
                    'is_active' => true,
                    'sort_order' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'code' => 'VIDEO_RECORDING',
                    'name' => 'Recording',
                    'description' => 'Studio video lecture recording; duty credit flows to execution wing.',
                    'scope' => 'ALL',
                    'counts_toward_duty_hours' => true,
                    'occupies_room' => true,
                    'is_batch_conflict_eligible' => false,
                    'priority_rank' => 90,
                    'is_system' => true,
                    'is_active' => true,
                    'sort_order' => 2,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'code' => 'SMTP',
                    'name' => 'SMTP',
                    'description' => 'Study Material / Test Preparation session.',
                    'scope' => 'ALL',
                    'counts_toward_duty_hours' => true,
                    'occupies_room' => true,
                    'is_batch_conflict_eligible' => false,
                    'priority_rank' => 85,
                    'is_system' => false,
                    'is_active' => true,
                    'sort_order' => 3,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'code' => 'AJC',
                    'name' => 'AJC',
                    'description' => 'Academic Job Card / Academic Coordination duty.',
                    'scope' => 'ALL',
                    'counts_toward_duty_hours' => true,
                    'occupies_room' => true,
                    'is_batch_conflict_eligible' => false,
                    'priority_rank' => 82,
                    'is_system' => false,
                    'is_active' => true,
                    'sort_order' => 4,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'code' => 'TPF',
                    'name' => 'TPF',
                    'description' => 'Test Paper Factory / paper preparation duty.',
                    'scope' => 'ALL',
                    'counts_toward_duty_hours' => true,
                    'occupies_room' => true,
                    'is_batch_conflict_eligible' => false,
                    'priority_rank' => 78,
                    'is_system' => false,
                    'is_active' => true,
                    'sort_order' => 5,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'code' => 'DOUBT_CLEARING',
                    'name' => 'Doubt Clearing (DC)',
                    'description' => 'Student doubt counter / clearing duty.',
                    'scope' => 'DPR',
                    'counts_toward_duty_hours' => true,
                    'occupies_room' => true,
                    'is_batch_conflict_eligible' => true,
                    'priority_rank' => 80,
                    'is_system' => true,
                    'is_active' => true,
                    'sort_order' => 6,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'code' => 'SMDP',
                    'name' => 'SMDP',
                    'description' => 'Study Material Development Program / test supervision duty.',
                    'scope' => 'DPR',
                    'counts_toward_duty_hours' => true,
                    'occupies_room' => true,
                    'is_batch_conflict_eligible' => true,
                    'priority_rank' => 75,
                    'is_system' => true,
                    'is_active' => true,
                    'sort_order' => 7,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'code' => 'OTHER_DUTY',
                    'name' => 'Other Duty (SSM)',
                    'description' => 'Self-study monitoring and general academic support duty.',
                    'scope' => 'DPR',
                    'counts_toward_duty_hours' => true,
                    'occupies_room' => true,
                    'is_batch_conflict_eligible' => false,
                    'priority_rank' => 70,
                    'is_system' => true,
                    'is_active' => true,
                    'sort_order' => 8,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'code' => 'SELF_REPORTING',
                    'name' => 'Biometric SR',
                    'description' => 'Biometric self reporting punch / check-in.',
                    'scope' => 'DPR',
                    'counts_toward_duty_hours' => true,
                    'occupies_room' => false,
                    'is_batch_conflict_eligible' => false,
                    'priority_rank' => 60,
                    'is_system' => true,
                    'is_active' => true,
                    'sort_order' => 9,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'code' => 'TRANSIT',
                    'name' => 'Transit',
                    'description' => 'Inter-wing travel / transit window (no room lock).',
                    'scope' => 'DPR',
                    'counts_toward_duty_hours' => true,
                    'occupies_room' => false,
                    'is_batch_conflict_eligible' => false,
                    'priority_rank' => 50,
                    'is_system' => true,
                    'is_active' => true,
                    'sort_order' => 10,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'code' => 'LUNCH_BREAK',
                    'name' => 'Lunch / Break',
                    'description' => 'Scheduled lunch / break slot (excluded from duty hours).',
                    'scope' => 'DPR',
                    'counts_toward_duty_hours' => false,
                    'occupies_room' => false,
                    'is_batch_conflict_eligible' => false,
                    'priority_rank' => 0,
                    'is_system' => true,
                    'is_active' => true,
                    'sort_order' => 11,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ]);
        }
    }

    public function down(): void
    {
        // Additive-only schema policy (AGENTS.md): task_types table retained intentionally.
    }
};
