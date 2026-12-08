<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('eod_teaching_logs', function (Blueprint $table) {
            if (! Schema::hasColumn('eod_teaching_logs', 'eod_status')) {
                $table->string('eod_status', 32)->default('COMPLETED')->after('faculty_id');
            }
            $table->string('topic_name', 255)->nullable()->change();
            $table->string('lecture_no', 100)->nullable()->change();
            if (! Schema::hasColumn('eod_teaching_logs', 'test_name')) {
                $table->string('test_name', 180)->nullable()->after('lecture_no');
            }
            if (! Schema::hasColumn('eod_teaching_logs', 'students_count')) {
                $table->unsignedSmallInteger('students_count')->nullable()->after('test_name');
            }
        });

        if (! Schema::hasTable('teacher_daily_eod_reports')) {
            Schema::create('teacher_daily_eod_reports', function (Blueprint $table) {
                $table->id();
                $table->foreignId('faculty_id')->constrained('faculty')->cascadeOnDelete();
                $table->date('schedule_date');
                $table->text('remarks_by_faculty')->nullable();
                $table->string('faculty_signature', 120)->nullable();
                $table->foreignId('submitted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->boolean('is_auto_accepted')->default(true);
                $table->timestamp('submitted_at');
                $table->timestamp('last_edited_at')->nullable();
                $table->timestamps();

                $table->unique(['faculty_id', 'schedule_date'], 'uniq_teacher_daily_eod_date');
                $table->index('schedule_date');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_daily_eod_reports');

        Schema::table('eod_teaching_logs', function (Blueprint $table) {
            $dropCols = array_values(array_filter(
                ['eod_status', 'test_name', 'students_count'],
                fn (string $col): bool => Schema::hasColumn('eod_teaching_logs', $col),
            ));
            if ($dropCols !== []) {
                $table->dropColumn($dropCols);
            }
            $table->string('topic_name', 255)->nullable(false)->change();
            $table->string('lecture_no', 100)->nullable(false)->change();
        });
    }
};
