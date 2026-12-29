<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('notice_templates') && ! Schema::hasColumn('notice_templates', 'target_role')) {
            Schema::table('notice_templates', function (Blueprint $table): void {
                $table->string('target_role', 32)->default('TEACHER')->after('campus_id');
                $table->index(['target_role', 'is_active'], 'idx_notice_tpl_role_active');
            });
        }

        if (! Schema::hasTable('staff_notices')) {
            Schema::create('staff_notices', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('recipient_user_id')->constrained('users')->cascadeOnDelete();
                $table->string('recipient_role', 32);
                $table->foreignId('campus_id')->nullable()->constrained('campuses')->nullOnDelete();
                $table->foreignId('building_id')->nullable()->constrained('buildings')->nullOnDelete();
                $table->foreignId('issued_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('template_id')->nullable()->constrained('notice_templates')->nullOnDelete();
                $table->date('notice_date');
                $table->date('week_start_date');
                $table->string('reference_no', 64)->nullable();
                $table->string('category', 32)->default('NOTICE');
                $table->string('custom_type_label', 80)->nullable();
                $table->string('severity', 16)->default('INFO');
                $table->string('title', 200);
                $table->string('salutation', 160)->nullable();
                $table->text('message');
                $table->longText('body_html')->nullable();
                $table->json('structured_table_json')->nullable();
                $table->text('action_required')->nullable();
                $table->date('reply_due_date')->nullable();
                $table->string('cc_line', 200)->nullable();
                $table->string('signatory_line', 160)->nullable();
                $table->string('signatory_designation', 160)->nullable();
                $table->string('contact_line', 220)->nullable();
                $table->string('ah_contact_name', 120)->nullable();
                $table->string('ah_contact_phone', 32)->nullable();
                $table->string('email_status', 24)->default('PENDING');
                $table->text('email_error')->nullable();
                $table->string('push_status', 24)->default('IN_APP_READY');
                $table->timestamp('acknowledged_at')->nullable();
                $table->string('reply_status', 32)->default('NONE');
                $table->text('recipient_reply_text')->nullable();
                $table->timestamp('recipient_replied_at')->nullable();
                $table->foreignId('ah_reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->text('ah_review_note')->nullable();
                $table->timestamp('ah_reviewed_at')->nullable();
                $table->timestamps();

                $table->index(['recipient_user_id', 'notice_date'], 'idx_staff_notice_user_date');
                $table->index(['recipient_role', 'notice_date'], 'idx_staff_notice_role_date');
                $table->index(['campus_id', 'notice_date'], 'idx_staff_notice_campus_date');
                $table->index(['reply_status'], 'idx_staff_notice_reply_status');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('staff_notices')) {
            Schema::dropIfExists('staff_notices');
        }
        if (Schema::hasTable('notice_templates') && Schema::hasColumn('notice_templates', 'target_role')) {
            Schema::table('notice_templates', function (Blueprint $table): void {
                $table->dropIndex('idx_notice_tpl_role_active');
                $table->dropColumn('target_role');
            });
        }
    }
};
