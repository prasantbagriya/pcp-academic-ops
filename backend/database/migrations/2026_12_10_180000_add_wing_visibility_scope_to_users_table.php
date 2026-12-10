<?php

declare(strict_types=1);

use App\Enums\UserRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'visibility_mode') || ! Schema::hasColumn('users', 'visible_campus_ids')) {
            Schema::table('users', function (Blueprint $table): void {
                if (! Schema::hasColumn('users', 'visibility_mode')) {
                    $table->string('visibility_mode', 20)->default('GLOBAL')->after('assigned_floor');
                }
                if (! Schema::hasColumn('users', 'visible_campus_ids')) {
                    $table->json('visible_campus_ids')->nullable()->after('visibility_mode');
                }
            });
        }

        // Default existing campus-bound Floor Incharges, Building Incharges & Schedulers to WING_SCOPED (strictly their own wing).
        $scopedRoles = [
            UserRole::FLOOR_INCHARGE->value,
            UserRole::BUILDING_INCHARGE->value,
            UserRole::SCHEDULER->value,
        ];

        $staffRows = DB::table('users')
            ->whereIn('role', $scopedRoles)
            ->whereNotNull('campus_id')
            ->get(['id', 'campus_id', 'assigned_building_id']);

        foreach ($staffRows as $row) {
            $campusIds = [(int) $row->campus_id];
            $pivotCampusIds = DB::table('user_building_assignments as uba')
                ->join('buildings as b', 'b.id', '=', 'uba.building_id')
                ->where('uba.user_id', $row->id)
                ->pluck('b.campus_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            $mergedCampusIds = array_values(array_unique(array_filter(array_merge($campusIds, $pivotCampusIds), static fn (int $id): bool => $id > 0)));
            DB::table('users')
                ->where('id', $row->id)
                ->update([
                    'visibility_mode' => 'WING_SCOPED',
                    'visible_campus_ids' => json_encode($mergedCampusIds),
                ]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $cols = [];
            if (Schema::hasColumn('users', 'visible_campus_ids')) {
                $cols[] = 'visible_campus_ids';
            }
            if (Schema::hasColumn('users', 'visibility_mode')) {
                $cols[] = 'visibility_mode';
            }
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
