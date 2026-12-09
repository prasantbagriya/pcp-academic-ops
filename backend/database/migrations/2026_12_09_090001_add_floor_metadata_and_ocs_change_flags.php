<?php

declare(strict_types=1);

use App\Support\RoomFloorResolver;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rooms', function (Blueprint $table): void {
            if (! Schema::hasColumn('rooms', 'floor_number')) {
                $table->smallInteger('floor_number')->nullable()->after('room_type');
            }
            if (! Schema::hasColumn('rooms', 'floor_label')) {
                $table->string('floor_label', 32)->nullable()->after('floor_number');
            }
        });

        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'assigned_building_id')) {
                $table->foreignId('assigned_building_id')
                    ->nullable()
                    ->after('campus_id')
                    ->constrained('buildings')
                    ->nullOnDelete();
            }
            if (! Schema::hasColumn('users', 'assigned_floor')) {
                $table->string('assigned_floor', 32)->nullable()->after('assigned_building_id');
            }
        });

        Schema::table('ocs_slots', function (Blueprint $table): void {
            if (! Schema::hasColumn('ocs_slots', 'has_unpublished_changes')) {
                $table->boolean('has_unpublished_changes')->default(false)->after('status');
            }
            if (! Schema::hasColumn('ocs_slots', 'last_change_note')) {
                $table->string('last_change_note', 180)->nullable()->after('has_unpublished_changes');
            }
        });

        // Backfill floor_number & floor_label for all seeded/existing rooms
        $buildings = DB::table('buildings')->pluck('code', 'id');
        $rooms = DB::table('rooms')->select('id', 'building_id', 'room_no')->get();
        foreach ($rooms as $room) {
            $bCode = (string) ($buildings[$room->building_id] ?? '');
            $resolved = RoomFloorResolver::resolve($bCode, (string) $room->room_no);
            DB::table('rooms')
                ->where('id', $room->id)
                ->update([
                    'floor_number' => $resolved['floor_number'],
                    'floor_label' => $resolved['floor_label'],
                ]);
        }
    }

    public function down(): void
    {
        Schema::table('ocs_slots', function (Blueprint $table): void {
            $drops = array_values(array_filter(
                ['has_unpublished_changes', 'last_change_note'],
                fn (string $col): bool => Schema::hasColumn('ocs_slots', $col),
            ));
            if ($drops !== []) {
                $table->dropColumn($drops);
            }
        });

        Schema::table('users', function (Blueprint $table): void {
            if (Schema::hasColumn('users', 'assigned_building_id')) {
                $table->dropForeign(['assigned_building_id']);
                $table->dropColumn('assigned_building_id');
            }
            if (Schema::hasColumn('users', 'assigned_floor')) {
                $table->dropColumn('assigned_floor');
            }
        });

        Schema::table('rooms', function (Blueprint $table): void {
            $drops = array_values(array_filter(
                ['floor_number', 'floor_label'],
                fn (string $col): bool => Schema::hasColumn('rooms', $col),
            ));
            if ($drops !== []) {
                $table->dropColumn($drops);
            }
        });
    }
};
