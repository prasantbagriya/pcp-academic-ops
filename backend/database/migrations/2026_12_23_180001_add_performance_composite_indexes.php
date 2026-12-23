<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Penalty ledger & approvals
        $this->addIndexIfMissing('faculty_penalty_entries', ['status', 'campus_id'], 'idx_penalty_status_campus');
        $this->addIndexIfMissing('faculty_penalty_entries', ['billing_month', 'status'], 'idx_penalty_month_status');

        // Formal notices & active reply-window counts
        $this->addIndexIfMissing('teacher_notices', ['notice_date', 'id'], 'idx_notices_date_id');
        $this->addIndexIfMissing('teacher_notices', ['faculty_id', 'reply_status'], 'idx_notices_fac_reply_status');

        // DPR tasks & OCS schedule matrices (hot substitute / wing / queue filters)
        $this->addIndexIfMissing('faculty_dpr_tasks', ['substitute_faculty_id', 'schedule_date'], 'idx_dpr_sub_fac_date');
        $this->addIndexIfMissing('faculty_dpr_tasks', ['campus_id', 'task_type', 'schedule_date'], 'idx_dpr_campus_type_date');
        $this->addIndexIfMissing('faculty_dpr_tasks', ['schedule_date', 'status', 'task_type'], 'idx_dpr_date_status_type');
        $this->addIndexIfMissing('ocs_slots', ['campus_id', 'schedule_date'], 'idx_ocs_campus_date');
        $this->addIndexIfMissing('ocs_slots', ['substitute_faculty_id', 'schedule_date'], 'idx_ocs_sub_fac_date');

        // Notification lookups & overdue QP deduplication
        $this->addIndexIfMissing('notification_logs', ['faculty_id', 'event_type', 'schedule_date'], 'idx_notif_fac_event_date');
        $this->addIndexIfMissing('notification_logs', ['user_id', 'schedule_date'], 'idx_notif_user_date');

        // DomainMail inbox & sync counts
        $this->addIndexIfMissing('mail_threads', ['mailbox_id', 'status'], 'idx_mt_mb_status');
        $this->addIndexIfMissing('mail_threads', ['mailbox_id', 'folder', 'unread_count'], 'idx_mt_mb_folder_unread');
        $this->addIndexIfMissing('mail_threads', ['mailbox_id', 'normalized_subject', 'counterparty_email'], 'idx_mt_mb_subj_cp');
        $this->addIndexIfMissing('mail_messages', ['thread_id', 'direction', 'is_read'], 'idx_mm_thread_dir_read');
        $this->addIndexIfMissing('mail_messages', ['thread_id', 'direction', 'sent_at'], 'idx_mm_thread_dir_sent');
    }

    public function down(): void
    {
        // Additive safety policy: keep performance indexes intact.
    }

    /**
     * @param  list<string>  $columns
     */
    private function addIndexIfMissing(string $tableName, array $columns, string $indexName): void
    {
        if (! Schema::hasTable($tableName) || Schema::hasIndex($tableName, $indexName)) {
            return;
        }

        foreach ($columns as $column) {
            if (! Schema::hasColumn($tableName, $column)) {
                return;
            }
        }

        Schema::table($tableName, function (Blueprint $table) use ($columns, $indexName): void {
            $table->index($columns, $indexName);
        });
    }
};
