<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('faculty_dpr_tasks', function (Blueprint $table): void {
            $table->time('waiting_arrived_at')->nullable()->after('clash_details');
            $table->string('waiting_reason', 255)->nullable()->after('waiting_arrived_at');
            $table->foreignId('waiting_marked_by_user_id')
                ->nullable()
                ->after('waiting_reason')
                ->constrained('users')
                ->nullOnDelete();
        });

        Schema::table('monitoring_logs', function (Blueprint $table): void {
            $table->boolean('teacher_arrived_on_time')->default(false)->after('missed_before_next_class');
            $table->time('teacher_arrived_at')->nullable()->after('teacher_arrived_on_time');
            $table->string('delay_reason', 255)->nullable()->after('teacher_arrived_at');
            $table->unsignedSmallInteger('late_room_join_minutes')->default(0)->after('delay_reason');
        });
    }

    public function down(): void
    {
        Schema::table('monitoring_logs', function (Blueprint $table): void {
            $table->dropColumn([
                'teacher_arrived_on_time',
                'teacher_arrived_at',
                'delay_reason',
                'late_room_join_minutes',
            ]);
        });

        Schema::table('faculty_dpr_tasks', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('waiting_marked_by_user_id');
            $table->dropColumn([
                'waiting_arrived_at',
                'waiting_reason',
            ]);
        });
    }
};
