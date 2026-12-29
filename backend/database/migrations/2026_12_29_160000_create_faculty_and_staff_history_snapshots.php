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
        if (! Schema::hasTable('faculty_norm_snapshots')) {
            Schema::create('faculty_norm_snapshots', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('faculty_id')->index();
                $table->date('effective_from')->index();
                $table->unsignedSmallInteger('min_daily_duty_minutes')->default(480);
                $table->boolean('monitoring_enabled')->default(true);
                $table->boolean('include_in_low_duty_audit')->default(true);
                $table->boolean('is_hod_excluded')->default(false);
                $table->unsignedBigInteger('created_by_user_id')->nullable();
                $table->timestamps();

                $table->unique(['faculty_id', 'effective_from'], 'fac_norm_snap_unique');
            });
        }

        if (! Schema::hasTable('staff_scope_snapshots')) {
            Schema::create('staff_scope_snapshots', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id')->index();
                $table->date('effective_from')->index();
                $table->unsignedBigInteger('campus_id')->nullable();
                $table->unsignedBigInteger('assigned_building_id')->nullable();
                $table->string('assigned_floor', 32)->nullable();
                $table->json('assigned_floors_json')->nullable();
                $table->json('building_ids_json')->nullable();
                $table->json('room_ids_json')->nullable();
                $table->boolean('is_active')->default(true);
                $table->unsignedBigInteger('created_by_user_id')->nullable();
                $table->timestamps();

                $table->unique(['user_id', 'effective_from'], 'staff_scope_snap_unique');
            });
        }

        if (Schema::hasTable('room_break_slots')) {
            Schema::table('room_break_slots', function (Blueprint $table): void {
                if (! Schema::hasColumn('room_break_slots', 'effective_from')) {
                    $table->date('effective_from')->nullable()->after('schedule_date')->index();
                }
                if (! Schema::hasColumn('room_break_slots', 'effective_to')) {
                    $table->date('effective_to')->nullable()->after('effective_from')->index();
                }
            });
        }

        // Additive baseline backfill on 2000-01-01 so all past dates stay frozen on existing records.
        if (Schema::hasTable('faculty') && Schema::hasTable('faculty_norm_snapshots')) {
            $now = now();
            $existingFacIds = DB::table('faculty_norm_snapshots')->pluck('faculty_id')->flip()->all();
            $rows = [];
            foreach (DB::table('faculty')->get([
                'id',
                'min_daily_duty_minutes',
                'monitoring_enabled',
                'include_in_low_duty_audit',
                'is_hod_excluded',
            ]) as $f) {
                if (isset($existingFacIds[$f->id])) {
                    continue;
                }
                $rows[] = [
                    'faculty_id' => (int) $f->id,
                    'effective_from' => '2000-01-01',
                    'min_daily_duty_minutes' => (int) ($f->min_daily_duty_minutes ?? 480),
                    'monitoring_enabled' => (bool) ($f->monitoring_enabled ?? true),
                    'include_in_low_duty_audit' => (bool) ($f->include_in_low_duty_audit ?? true),
                    'is_hod_excluded' => (bool) ($f->is_hod_excluded ?? false),
                    'created_by_user_id' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if (count($rows) >= 200) {
                    DB::table('faculty_norm_snapshots')->insertOrIgnore($rows);
                    $rows = [];
                }
            }
            if ($rows !== []) {
                DB::table('faculty_norm_snapshots')->insertOrIgnore($rows);
            }
        }

        if (Schema::hasTable('users') && Schema::hasTable('staff_scope_snapshots')) {
            $now = now();
            $existingUserIds = DB::table('staff_scope_snapshots')->pluck('user_id')->flip()->all();
            $hasBldPivot = Schema::hasTable('user_building_assignments');
            $hasRoomPivot = Schema::hasTable('user_room_assignments');
            $bldMap = $hasBldPivot
                ? DB::table('user_building_assignments')->get(['user_id', 'building_id'])->groupBy('user_id')
                : collect();
            $roomMap = $hasRoomPivot
                ? DB::table('user_room_assignments')->get(['user_id', 'room_id'])->groupBy('user_id')
                : collect();

            $staffRows = [];
            foreach (DB::table('users')
                ->whereIn('role', ['FLOOR_INCHARGE', 'BUILDING_INCHARGE'])
                ->get(['id', 'campus_id', 'assigned_building_id', 'assigned_floor', 'assigned_floors', 'is_active']) as $u) {
                if (isset($existingUserIds[$u->id])) {
                    continue;
                }
                $bIds = $bldMap->has($u->id)
                    ? $bldMap->get($u->id)->pluck('building_id')->map(static fn ($id): int => (int) $id)->unique()->values()->all()
                    : [];
                if ($u->assigned_building_id !== null && ! in_array((int) $u->assigned_building_id, $bIds, true)) {
                    array_unshift($bIds, (int) $u->assigned_building_id);
                }
                $rIds = $roomMap->has($u->id)
                    ? $roomMap->get($u->id)->pluck('room_id')->map(static fn ($id): int => (int) $id)->unique()->values()->all()
                    : [];
                $floorsDecoded = $u->assigned_floors ? json_decode((string) $u->assigned_floors, true) : null;
                $floorsArr = is_array($floorsDecoded) ? array_values(array_filter(array_map('strval', $floorsDecoded))) : [];
                if ($floorsArr === [] && $u->assigned_floor !== null && trim((string) $u->assigned_floor) !== '') {
                    $floorsArr = [trim((string) $u->assigned_floor)];
                }

                $staffRows[] = [
                    'user_id' => (int) $u->id,
                    'effective_from' => '2000-01-01',
                    'campus_id' => $u->campus_id !== null ? (int) $u->campus_id : null,
                    'assigned_building_id' => $u->assigned_building_id !== null ? (int) $u->assigned_building_id : null,
                    'assigned_floor' => $u->assigned_floor,
                    'assigned_floors_json' => json_encode($floorsArr),
                    'building_ids_json' => json_encode($bIds),
                    'room_ids_json' => json_encode($rIds),
                    'is_active' => (bool) ($u->is_active ?? true),
                    'created_by_user_id' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            if ($staffRows !== []) {
                DB::table('staff_scope_snapshots')->insertOrIgnore($staffRows);
            }
        }
    }

    public function down(): void
    {
        // Additive safety migration: no destructive table or column drops.
    }
};
