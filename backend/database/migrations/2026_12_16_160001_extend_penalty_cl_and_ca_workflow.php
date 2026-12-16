<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('operational_policies')) {
            Schema::table('operational_policies', function (Blueprint $table): void {
                if (! Schema::hasColumn('operational_policies', 'penalty_cl_step')) {
                    $table->decimal('penalty_cl_step', 4, 2)->default(0.50)->after('penalty_points_per_half_cl');
                }
                if (! Schema::hasColumn('operational_policies', 'penalty_carry_forward_enabled')) {
                    $table->boolean('penalty_carry_forward_enabled')->default(true)->after('penalty_cl_step');
                }
                if (! Schema::hasColumn('operational_policies', 'ca_dispatch_day')) {
                    $table->unsignedTinyInteger('ca_dispatch_day')->default(1)->after('penalty_cycle_day');
                }
                if (! Schema::hasColumn('operational_policies', 'ca_dispatch_time')) {
                    $table->string('ca_dispatch_time', 5)->default('09:00')->after('ca_dispatch_day');
                }
                if (! Schema::hasColumn('operational_policies', 'auto_send_ca_enabled')) {
                    $table->boolean('auto_send_ca_enabled')->default(true)->after('ca_dispatch_time');
                }
            });
        }

        if (Schema::hasTable('faculty_penalty_monthly_ledgers')) {
            Schema::table('faculty_penalty_monthly_ledgers', function (Blueprint $table): void {
                if (! Schema::hasColumn('faculty_penalty_monthly_ledgers', 'ca_status')) {
                    $table->string('ca_status', 24)->default('DRAFT')->after('cc_accounts');
                    $table->index(['billing_month', 'ca_status'], 'idx_pen_ledger_month_ca_status');
                }
                if (! Schema::hasColumn('faculty_penalty_monthly_ledgers', 'sent_to_ca_at')) {
                    $table->timestamp('sent_to_ca_at')->nullable()->after('ca_status');
                }
                if (! Schema::hasColumn('faculty_penalty_monthly_ledgers', 'sent_to_ca_by_user_id')) {
                    $table->foreignId('sent_to_ca_by_user_id')->nullable()->after('sent_to_ca_at')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('faculty_penalty_monthly_ledgers', 'ca_reviewed_by_user_id')) {
                    $table->foreignId('ca_reviewed_by_user_id')->nullable()->after('sent_to_ca_by_user_id')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('faculty_penalty_monthly_ledgers', 'ca_reviewed_at')) {
                    $table->timestamp('ca_reviewed_at')->nullable()->after('ca_reviewed_by_user_id');
                }
                if (! Schema::hasColumn('faculty_penalty_monthly_ledgers', 'ca_remarks')) {
                    $table->string('ca_remarks', 500)->nullable()->after('ca_reviewed_at');
                }
                if (! Schema::hasColumn('faculty_penalty_monthly_ledgers', 'custom_ah_note')) {
                    $table->string('custom_ah_note', 500)->nullable()->after('ca_remarks');
                }
            });
        }

        if (Schema::hasTable('dsp_plans')) {
            Schema::table('dsp_plans', function (Blueprint $table): void {
                if (! Schema::hasColumn('dsp_plans', 'submitted_by_faculty_id')) {
                    $table->foreignId('submitted_by_faculty_id')->nullable()->after('uploaded_by_user_id')->constrained('faculty')->nullOnDelete();
                }
                if (! Schema::hasColumn('dsp_plans', 'approved_by_user_id')) {
                    $table->foreignId('approved_by_user_id')->nullable()->after('submitted_by_faculty_id')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('dsp_plans', 'approved_at')) {
                    $table->timestamp('approved_at')->nullable()->after('approved_by_user_id');
                }
                if (! Schema::hasColumn('dsp_plans', 'approval_note')) {
                    $table->string('approval_note', 255)->nullable()->after('approved_at');
                }
            });
        }
    }

    public function down(): void
    {
        // Additive-only migration policy: preserve payroll, CA approval, penalty, and DSP records.
    }
};
