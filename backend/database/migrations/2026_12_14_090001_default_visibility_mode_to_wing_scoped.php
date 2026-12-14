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
        if (Schema::hasTable('faculty') && Schema::hasColumn('faculty', 'visibility_mode')) {
            Schema::table('faculty', function (Blueprint $table): void {
                $table->string('visibility_mode', 24)->default('WING_SCOPED')->change();
            });

            DB::table('faculty')
                ->whereNotNull('home_campus_id')
                ->where(function ($q): void {
                    $q->whereNull('visibility_mode')
                        ->orWhere('visibility_mode', '');
                })
                ->update(['visibility_mode' => 'WING_SCOPED']);

            $explicitGlobalFacultyIds = Schema::hasTable('audit_trails')
                ? DB::table('audit_trails')
                    ->where('entity_type', 'Faculty')
                    ->where('action', 'FACULTY_VISIBILITY_UPDATED')
                    ->where('new_values', 'like', '%GLOBAL%')
                    ->pluck('entity_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->unique()
                    ->all()
                : [];

            $multiCampusFacultyIds = Schema::hasTable('faculty_campus_assignments')
                ? DB::table('faculty_campus_assignments')
                    ->select('faculty_id')
                    ->groupBy('faculty_id')
                    ->havingRaw('COUNT(DISTINCT campus_id) > 1')
                    ->pluck('faculty_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all()
                : [];

            $keepGlobalIds = array_values(array_unique(array_merge($explicitGlobalFacultyIds, $multiCampusFacultyIds)));

            $facToScopeQuery = DB::table('faculty')
                ->whereNotNull('home_campus_id')
                ->whereRaw("UPPER(visibility_mode) = 'GLOBAL'");
            if ($keepGlobalIds !== []) {
                $facToScopeQuery->whereNotIn('id', $keepGlobalIds);
            }
            $facToScopeIds = $facToScopeQuery->pluck('id')->map(static fn ($id): int => (int) $id)->all();

            if ($facToScopeIds !== []) {
                DB::table('faculty')
                    ->whereIn('id', $facToScopeIds)
                    ->update(['visibility_mode' => 'WING_SCOPED']);
            }
        }

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'visibility_mode')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->string('visibility_mode', 20)->default('WING_SCOPED')->change();
            });

            DB::table('users')
                ->where('role', '!=', 'ADMIN_HEAD')
                ->where('role', '!=', 'PLATFORM_OWNER')
                ->where('is_super_admin', false)
                ->whereNotNull('campus_id')
                ->where(function ($q): void {
                    $q->whereNull('visibility_mode')
                        ->orWhere('visibility_mode', '');
                })
                ->update(['visibility_mode' => 'WING_SCOPED']);

            $teacherRows = DB::table('users')
                ->leftJoin('faculty', 'faculty.user_id', '=', 'users.id')
                ->where('users.role', 'TEACHER')
                ->where('users.is_super_admin', false)
                ->whereNotNull('users.campus_id')
                ->whereRaw("UPPER(users.visibility_mode) = 'GLOBAL'")
                ->where(function ($q): void {
                    $q->whereNull('faculty.id')
                        ->orWhereRaw("UPPER(COALESCE(faculty.visibility_mode, 'WING_SCOPED')) = 'WING_SCOPED'");
                })
                ->select(['users.id', 'users.campus_id'])
                ->get();

            foreach ($teacherRows as $tRow) {
                DB::table('users')
                    ->where('id', $tRow->id)
                    ->update([
                        'visibility_mode' => 'WING_SCOPED',
                        'visible_campus_ids' => json_encode([(int) $tRow->campus_id]),
                    ]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('faculty') && Schema::hasColumn('faculty', 'visibility_mode')) {
            Schema::table('faculty', function (Blueprint $table): void {
                $table->string('visibility_mode', 24)->default('GLOBAL')->change();
            });
        }

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'visibility_mode')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->string('visibility_mode', 20)->default('GLOBAL')->change();
            });
        }
    }
};
