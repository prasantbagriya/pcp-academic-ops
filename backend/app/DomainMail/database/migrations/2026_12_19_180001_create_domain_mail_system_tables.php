<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('staff_mailboxes')) {
            Schema::create('staff_mailboxes', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('faculty_id')->nullable()->constrained('faculty')->nullOnDelete();
                $table->foreignId('campus_id')->nullable()->constrained('campuses')->nullOnDelete();
                $table->string('domain', 120)->index('sm_domain_idx');
                $table->string('local_part', 80);
                $table->string('email_address', 190)->unique('sm_email_unique');
                $table->string('display_name', 140);
                $table->string('mailbox_type', 20)->default('PERSONAL')->index('sm_type_idx'); // PERSONAL | SHARED
                $table->string('provider', 32)->default('CPANEL_UAPI'); // CPANEL_UAPI | SANDBOX | ZOHO | GOOGLE
                $table->string('provider_account_id', 190)->nullable();
                $table->unsignedInteger('quota_mb')->default(500); // 0 = unlimited
                $table->decimal('used_mb', 10, 2)->default(0);
                $table->decimal('usage_pct', 5, 2)->default(0);
                $table->unsignedBigInteger('used_bytes')->default(0);
                $table->unsignedBigInteger('quota_bytes')->default(0);
                $table->string('status', 32)->default('ACTIVE')->index('sm_status_idx'); // ACTIVE | LOGIN_SUSPENDED | INCOMING_SUSPENDED | ARCHIVED
                $table->boolean('suspended_login')->default(false);
                $table->boolean('suspended_incoming')->default(false);
                $table->boolean('suspended_outgoing')->default(false);
                $table->string('forward_to_email', 255)->nullable();
                $table->text('encrypted_imap_password')->nullable();
                $table->timestamp('imap_connected_at')->nullable();
                $table->string('signature_text', 1500)->nullable();
                $table->text('notes')->nullable();
                $table->boolean('is_active')->default(true)->index('sm_active_idx');
                $table->string('last_quota_alert_level', 16)->nullable(); // WARN | CRITICAL
                $table->timestamp('last_quota_alert_at')->nullable();
                $table->timestamp('last_synced_at')->nullable();
                $table->timestamp('last_inbox_synced_at')->nullable();
                $table->string('last_sync_error', 500)->nullable();
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['domain', 'local_part'], 'sm_domain_local_unique');
                $table->index(['user_id', 'is_active'], 'sm_user_active_idx');
                $table->index(['campus_id', 'mailbox_type'], 'sm_campus_type_idx');
            });
        }

        if (! Schema::hasTable('mail_mailbox_members')) {
            Schema::create('mail_mailbox_members', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('mailbox_id')->constrained('staff_mailboxes')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->boolean('can_view')->default(true);
                $table->boolean('can_reply')->default(true);
                $table->boolean('can_assign')->default(false);
                $table->boolean('can_manage')->default(false);
                $table->foreignId('added_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['mailbox_id', 'user_id'], 'mmm_mailbox_user_unique');
                $table->index(['user_id', 'can_view'], 'mmm_user_view_idx');
            });
        }

        if (! Schema::hasTable('mail_threads')) {
            Schema::create('mail_threads', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('mailbox_id')->constrained('staff_mailboxes')->cascadeOnDelete();
                $table->string('remote_folder', 100)->default('INBOX');
                $table->string('subject', 300)->default('(No Subject)');
                $table->string('normalized_subject', 300)->default('');
                $table->string('counterparty_email', 190)->nullable()->index('mt_counterparty_idx');
                $table->string('counterparty_name', 140)->nullable();
                $table->string('snippet', 360)->nullable();
                $table->string('status', 24)->default('OPEN')->index('mt_status_idx'); // OPEN | PENDING | RESOLVED | ARCHIVED
                $table->string('folder', 24)->default('INBOX')->index('mt_folder_idx'); // INBOX | SENT | ARCHIVED | TRASH
                $table->string('priority', 16)->default('NORMAL'); // LOW | NORMAL | HIGH | URGENT
                $table->foreignId('assigned_to_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->json('labels_json')->nullable();
                $table->unsignedInteger('unread_count')->default(0);
                $table->unsignedInteger('message_count')->default(0);
                $table->boolean('is_starred')->default(false)->index('mt_starred_idx');
                $table->string('linked_entity_type', 40)->nullable();
                $table->unsignedBigInteger('linked_entity_id')->nullable();
                $table->timestamp('last_message_at')->nullable()->index('mt_last_msg_idx');
                $table->timestamp('last_synced_at')->nullable();
                $table->timestamps();

                $table->index(['mailbox_id', 'folder', 'last_message_at'], 'mt_mb_folder_last_idx');
                $table->index(['mailbox_id', 'normalized_subject'], 'mt_mb_normsubj_idx');
                $table->index(['assigned_to_user_id', 'status'], 'mt_assignee_status_idx');
            });
        }

        if (! Schema::hasTable('mail_messages')) {
            Schema::create('mail_messages', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('thread_id')->constrained('mail_threads')->cascadeOnDelete();
                $table->foreignId('mailbox_id')->constrained('staff_mailboxes')->cascadeOnDelete();
                $table->string('remote_uid', 80)->nullable();
                $table->string('direction', 20)->default('IN'); // IN | OUT | INTERNAL_NOTE
                $table->string('message_id_header', 255)->nullable();
                $table->string('in_reply_to', 255)->nullable();
                $table->text('references_header')->nullable();
                $table->string('from_email', 190)->nullable();
                $table->string('from_name', 140)->nullable();
                $table->json('to_json')->nullable();
                $table->json('cc_json')->nullable();
                $table->json('bcc_json')->nullable();
                $table->string('subject', 300)->default('(No Subject)');
                $table->longText('body_text')->nullable();
                $table->longText('body_html_sanitized')->nullable();
                $table->boolean('has_remote_images')->default(false);
                $table->foreignId('sent_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('delivery_status', 24)->default('RECEIVED'); // RECEIVED | SENT | FAILED | INTERNAL
                $table->string('delivery_provider', 40)->nullable();
                $table->boolean('is_read')->default(false);
                $table->timestamp('sent_at')->nullable()->index('mm_sent_at_idx');
                $table->timestamps();

                $table->unique(['mailbox_id', 'message_id_header'], 'mm_mb_msgid_unique');
                $table->index(['mailbox_id', 'remote_uid'], 'mm_mb_uid_idx');
                $table->index(['thread_id', 'sent_at'], 'mm_thread_sent_idx');
            });
        }

        if (! Schema::hasTable('mail_attachments')) {
            Schema::create('mail_attachments', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('message_id')->constrained('mail_messages')->cascadeOnDelete();
                $table->foreignId('mailbox_id')->constrained('staff_mailboxes')->cascadeOnDelete();
                $table->string('original_name', 220);
                $table->string('mime_type', 120)->default('application/octet-stream');
                $table->unsignedBigInteger('size_bytes')->default(0);
                $table->string('storage_path', 320);
                $table->string('sha256_hash', 64)->nullable();
                $table->timestamps();

                $table->index(['message_id'], 'ma_msg_idx');
                $table->index(['mailbox_id'], 'ma_mb_idx');
            });
        }

        if (! Schema::hasTable('mail_templates')) {
            Schema::create('mail_templates', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('mailbox_id')->nullable()->constrained('staff_mailboxes')->nullOnDelete();
                $table->string('name', 120);
                $table->string('subject_prefix', 180)->nullable();
                $table->text('body_text');
                $table->boolean('is_active')->default(true)->index('mtpl_active_idx');
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('mail_sync_logs')) {
            Schema::create('mail_sync_logs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('mailbox_id')->nullable()->constrained('staff_mailboxes')->nullOnDelete();
                $table->string('action', 60)->index('msl_action_idx');
                $table->string('status', 24)->default('OK')->index('msl_status_idx'); // OK | WARN | ERROR
                $table->unsignedInteger('items_processed')->default(0);
                $table->string('error_message', 600)->nullable();
                $table->json('meta_json')->nullable();
                $table->foreignId('triggered_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['created_at'], 'msl_created_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_sync_logs');
        Schema::dropIfExists('mail_templates');
        Schema::dropIfExists('mail_attachments');
        Schema::dropIfExists('mail_messages');
        Schema::dropIfExists('mail_threads');
        Schema::dropIfExists('mail_mailbox_members');
        Schema::dropIfExists('staff_mailboxes');
    }
};
