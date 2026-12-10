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
            if (! Schema::hasColumn('faculty_dpr_tasks', 'batch_id')) {
                $table->foreignId('batch_id')
                    ->nullable()
                    ->after('room_id')
                    ->constrained('batches')
                    ->nullOnDelete();
            }
            if (! Schema::hasColumn('faculty_dpr_tasks', 'has_batch_clash')) {
                $table->boolean('has_batch_clash')
                    ->default(false)
                    ->after('has_room_clash');
            }

            $table->index(['faculty_id', 'schedule_date'], 'idx_dpr_fac_date_rev');
            $table->index(['campus_id', 'schedule_date'], 'idx_dpr_campus_date');
            $table->index(['schedule_date', 'has_fac_clash'], 'idx_dpr_date_fac_clash');
            $table->index(['schedule_date', 'has_room_clash'], 'idx_dpr_date_room_clash');
            $table->index(['schedule_date', 'has_batch_clash'], 'idx_dpr_date_batch_clash');
            $table->index(['schedule_date', 'batch_id'], 'idx_dpr_date_batch_id');
        });

        Schema::table('ocs_slots', function (Blueprint $table): void {
            $table->index(['schedule_date', 'status', 'has_unpublished_changes'], 'idx_ocs_date_stat_unpub');
        });

        Schema::table('monitoring_logs', function (Blueprint $table): void {
            $table->index('logged_by_user_id', 'idx_mon_logged_by');
            $table->index('substitute_faculty_id', 'idx_mon_sub_fac');
            $table->index('credit_faculty_id', 'idx_mon_cred_fac');
            $table->index('floor_defaulted', 'idx_mon_floor_def');
        });

        Schema::table('notification_logs', function (Blueprint $table): void {
            $table->index(['faculty_id', 'sent_at'], 'idx_notif_fac_sent');
            $table->index(['user_id', 'sent_at'], 'idx_notif_user_sent');
        });

        Schema::table('audit_trails', function (Blueprint $table): void {
            $table->index('actor_user_id', 'idx_audit_actor');
        });

        Schema::table('punctuality_objections', function (Blueprint $table): void {
            $table->index(['status', 'id'], 'idx_obj_stat_id');
            $table->index('dpr_task_id', 'idx_obj_dpr_task');
        });
    }

    public function down(): void
    {
        Schema::table('punctuality_objections', function (Blueprint $table): void {
            $table->dropIndex('idx_obj_stat_id');
            $table->dropIndex('idx_obj_dpr_task');
        });

        Schema::table('audit_trails', function (Blueprint $table): void {
            $table->dropIndex('idx_audit_actor');
        });

        Schema::table('notification_logs', function (Blueprint $table): void {
            $table->dropIndex('idx_notif_fac_sent');
            $table->dropIndex('idx_notif_user_sent');
        });

        Schema::table('monitoring_logs', function (Blueprint $table): void {
            $table->dropIndex('idx_mon_logged_by');
            $table->dropIndex('idx_mon_sub_fac');
            $table->dropIndex('idx_mon_cred_fac');
            $table->dropIndex('idx_mon_floor_def');
        });

        Schema::table('ocs_slots', function (Blueprint $table): void {
            $table->dropIndex('idx_ocs_date_stat_unpub');
        });

        Schema::table('faculty_dpr_tasks', function (Blueprint $table): void {
            $table->dropIndex('idx_dpr_fac_date_rev');
            $table->dropIndex('idx_dpr_campus_date');
            $table->dropIndex('idx_dpr_date_fac_clash');
            $table->dropIndex('idx_dpr_date_room_clash');
            $table->dropIndex('idx_dpr_date_batch_clash');
            $table->dropIndex('idx_dpr_date_batch_id');
            if (Schema::hasColumn('faculty_dpr_tasks', 'has_batch_clash')) {
                $table->dropColumn('has_batch_clash');
            }
            if (Schema::hasColumn('faculty_dpr_tasks', 'batch_id')) {
                $table->dropConstrainedForeignId('batch_id');
            }
        });
    }
};
