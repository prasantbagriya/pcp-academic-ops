<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('eod_teaching_logs')) {
            Schema::table('eod_teaching_logs', function (Blueprint $table): void {
                if (! Schema::hasColumn('eod_teaching_logs', 'is_late_submission')) {
                    $table->boolean('is_late_submission')->default(false)->after('is_auto_accepted');
                }
                if (! Schema::hasColumn('eod_teaching_logs', 'late_by_minutes')) {
                    $table->unsignedInteger('late_by_minutes')->default(0)->after('is_late_submission');
                }
            });
        }

        if (Schema::hasTable('teacher_daily_eod_reports')) {
            Schema::table('teacher_daily_eod_reports', function (Blueprint $table): void {
                if (! Schema::hasColumn('teacher_daily_eod_reports', 'is_late_submission')) {
                    $table->boolean('is_late_submission')->default(false)->after('is_auto_accepted');
                }
                if (! Schema::hasColumn('teacher_daily_eod_reports', 'late_by_minutes')) {
                    $table->unsignedInteger('late_by_minutes')->default(0)->after('is_late_submission');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('eod_teaching_logs')) {
            Schema::table('eod_teaching_logs', function (Blueprint $table): void {
                $cols = array_filter(
                    ['is_late_submission', 'late_by_minutes'],
                    static fn (string $c): bool => Schema::hasColumn('eod_teaching_logs', $c)
                );
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('teacher_daily_eod_reports')) {
            Schema::table('teacher_daily_eod_reports', function (Blueprint $table): void {
                $cols = array_filter(
                    ['is_late_submission', 'late_by_minutes'],
                    static fn (string $c): bool => Schema::hasColumn('teacher_daily_eod_reports', $c)
                );
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
