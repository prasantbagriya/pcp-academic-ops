<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notice_templates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campus_id')->nullable()->constrained('campuses')->nullOnDelete();
            $table->string('slug', 80)->nullable()->unique();
            $table->string('name', 140);
            $table->string('category', 40)->default('NOTICE');
            $table->string('custom_type_label', 80)->nullable();
            $table->string('severity', 16)->default('INFO');
            $table->string('reference_prefix', 48)->nullable();
            $table->string('default_subject', 200);
            $table->string('default_salutation', 160)->nullable();
            $table->longText('body_html');
            $table->json('structured_table_json')->nullable();
            $table->text('default_action_note')->nullable();
            $table->string('default_cc', 200)->nullable();
            $table->string('default_signatory', 160)->nullable();
            $table->string('default_designation', 160)->nullable();
            $table->string('default_contact_line', 220)->nullable();
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['campus_id', 'is_active'], 'idx_notice_tpl_campus_active');
        });

        Schema::table('teacher_notices', function (Blueprint $table): void {
            $table->foreignId('template_id')
                ->nullable()
                ->after('related_objection_id')
                ->constrained('notice_templates')
                ->nullOnDelete();
            $table->string('reference_no', 64)->nullable()->after('week_start_date');
            $table->string('custom_type_label', 80)->nullable()->after('category');
            $table->string('salutation', 160)->nullable()->after('title');
            $table->longText('body_html')->nullable()->after('message');
            $table->json('structured_table_json')->nullable()->after('body_html');
            $table->text('action_required')->nullable()->after('structured_table_json');
            $table->date('reply_due_date')->nullable()->after('action_required');
            $table->string('cc_line', 200)->nullable()->after('reply_due_date');
            $table->string('signatory_line', 160)->nullable()->after('cc_line');
            $table->string('signatory_designation', 160)->nullable()->after('signatory_line');
            $table->string('contact_line', 220)->nullable()->after('signatory_designation');
            $table->boolean('include_daily_report_pdf')->default(false)->after('push_status');

            $table->index(['reference_no'], 'idx_notice_ref_no');
        });
    }

    public function down(): void
    {
        Schema::table('teacher_notices', function (Blueprint $table): void {
            $table->dropIndex('idx_notice_ref_no');
            $table->dropForeign(['template_id']);
            $table->dropColumn([
                'template_id',
                'reference_no',
                'custom_type_label',
                'salutation',
                'body_html',
                'structured_table_json',
                'action_required',
                'reply_due_date',
                'cc_line',
                'signatory_line',
                'signatory_designation',
                'contact_line',
                'include_daily_report_pdf',
            ]);
        });

        Schema::dropIfExists('notice_templates');
    }
};
