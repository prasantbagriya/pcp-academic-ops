<?php

declare(strict_types=1);

use App\Models\RoomType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campuses', function (Blueprint $table): void {
            if (! Schema::hasColumn('campuses', 'lunch_window_start')) {
                $table->string('lunch_window_start', 5)->nullable()->after('sort_order');
            }
            if (! Schema::hasColumn('campuses', 'lunch_window_end')) {
                $table->string('lunch_window_end', 5)->nullable()->after('lunch_window_start');
            }
            if (! Schema::hasColumn('campuses', 'mid_break_max_minutes')) {
                $table->unsignedSmallInteger('mid_break_max_minutes')->nullable()->after('lunch_window_end');
            }
            if (! Schema::hasColumn('campuses', 'lunch_break_late_alert_minutes')) {
                $table->unsignedSmallInteger('lunch_break_late_alert_minutes')->nullable()->after('mid_break_max_minutes');
            }
        });

        Schema::table('buildings', function (Blueprint $table): void {
            if (! Schema::hasColumn('buildings', 'total_floors')) {
                $table->unsignedTinyInteger('total_floors')->nullable()->after('stream');
            }
            if (! Schema::hasColumn('buildings', 'floor_labels')) {
                $table->json('floor_labels')->nullable()->after('total_floors');
            }
        });

        Schema::table('faculty', function (Blueprint $table): void {
            if (! Schema::hasColumn('faculty', 'visibility_mode')) {
                $table->string('visibility_mode', 24)->default('GLOBAL')->after('home_campus_id');
            }
        });

        if (! Schema::hasTable('room_types')) {
            Schema::create('room_types', function (Blueprint $table): void {
                $table->id();
                $table->string('code', 32)->unique();
                $table->string('name', 80);
                $table->string('description', 255)->nullable();
                $table->boolean('is_exclusive')->default(false);
                $table->boolean('is_system')->default(false);
                $table->boolean('is_active')->default(true);
                $table->unsignedSmallInteger('sort_order')->default(50);
                $table->timestamps();
            });
        }

        RoomType::ensureDefaults();

        // Migrate legacy SMDP room_type tag on rooms to canonical SMTP while preserving task enums
        DB::table('rooms')
            ->whereRaw('UPPER(room_type) = ?', ['SMDP'])
            ->update(['room_type' => 'SMTP']);
    }

    public function down(): void
    {
        Schema::dropIfExists('room_types');

        Schema::table('faculty', function (Blueprint $table): void {
            if (Schema::hasColumn('faculty', 'visibility_mode')) {
                $table->dropColumn('visibility_mode');
            }
        });

        Schema::table('buildings', function (Blueprint $table): void {
            $dropCols = array_values(array_filter(['floor_labels', 'total_floors'], fn (string $c): bool => Schema::hasColumn('buildings', $c)));
            if ($dropCols !== []) {
                $table->dropColumn($dropCols);
            }
        });

        Schema::table('campuses', function (Blueprint $table): void {
            $dropCols = array_values(array_filter([
                'lunch_break_late_alert_minutes',
                'mid_break_max_minutes',
                'lunch_window_end',
                'lunch_window_start',
            ], fn (string $c): bool => Schema::hasColumn('campuses', $c)));
            if ($dropCols !== []) {
                $table->dropColumn($dropCols);
            }
        });
    }
};
