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
                if (! Schema::hasColumn('operational_policies', 'staff_cl_deduction_enabled')) {
                    $table->boolean('staff_cl_deduction_enabled')->default(false)->after('cl_deduction_enabled');
                }
                if (! Schema::hasColumn('operational_policies', 'staff_penalty_points_per_half_cl')) {
                    $table->unsignedSmallInteger('staff_penalty_points_per_half_cl')->default(9)->after('staff_cl_deduction_enabled');
                }
                if (! Schema::hasColumn('operational_policies', 'staff_penalty_cl_step')) {
                    $table->decimal('staff_penalty_cl_step', 4, 2)->default(0.50)->after('staff_penalty_points_per_half_cl');
                }
                if (! Schema::hasColumn('operational_policies', 'staff_penalty_carry_forward_enabled')) {
                    $table->boolean('staff_penalty_carry_forward_enabled')->default(true)->after('staff_penalty_cl_step');
                }
                if (! Schema::hasColumn('operational_policies', 'staff_penalty_cycle_day')) {
                    $table->unsignedTinyInteger('staff_penalty_cycle_day')->default(10)->after('staff_penalty_carry_forward_enabled');
                }
            });
        }

        if (! Schema::hasTable('staff_penalty_rules')) {
            Schema::create('staff_penalty_rules', function (Blueprint $table): void {
                $table->id();
                $table->string('code', 64)->unique();
                $table->string('name', 140);
                $table->string('target_role', 32)->default('ALL');
                $table->unsignedSmallInteger('default_points')->default(1);
                $table->text('description')->nullable();
                $table->boolean('is_active')->default(true);
                $table->unsignedSmallInteger('sort_order')->default(100);
                $table->timestamps();

                $table->index(['target_role', 'is_active'], 'idx_staff_pen_rule_role_active');
            });
        }

        if (! Schema::hasTable('staff_penalty_entries')) {
            Schema::create('staff_penalty_entries', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('recipient_user_id')->constrained('users')->cascadeOnDelete();
                $table->string('recipient_role', 32);
                $table->foreignId('campus_id')->nullable()->constrained('campuses')->nullOnDelete();
                $table->foreignId('building_id')->nullable()->constrained('buildings')->nullOnDelete();
                $table->foreignId('staff_penalty_rule_id')->nullable()->constrained('staff_penalty_rules')->nullOnDelete();
                $table->foreignId('staff_notice_id')->nullable()->constrained('staff_notices')->nullOnDelete();
                $table->string('rule_code', 64);
                $table->string('rule_name', 140);
                $table->date('entry_date');
                $table->string('billing_month', 7);
                $table->unsignedSmallInteger('quantity')->default(1);
                $table->unsignedSmallInteger('points')->default(1);
                $table->unsignedInteger('total_points')->default(1);
                $table->string('source', 32)->default('MANUAL');
                $table->string('status', 32)->default('ACTIVE');
                $table->text('reason')->nullable();
                $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->text('approval_note')->nullable();
                $table->foreignId('waived_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('waived_at')->nullable();
                $table->text('waived_reason')->nullable();
                $table->timestamps();

                $table->index(['recipient_user_id', 'billing_month', 'status'], 'idx_staff_pen_user_month_status');
                $table->index(['campus_id', 'billing_month'], 'idx_staff_pen_campus_month');
                $table->index(['staff_notice_id'], 'idx_staff_pen_notice');
            });
        }

        if (! Schema::hasTable('staff_penalty_monthly_ledgers')) {
            Schema::create('staff_penalty_monthly_ledgers', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('recipient_user_id')->constrained('users')->cascadeOnDelete();
                $table->string('recipient_role', 32);
                $table->string('billing_month', 7);
                $table->unsignedInteger('opening_carry_forward_points')->default(0);
                $table->unsignedInteger('month_fault_points')->default(0);
                $table->unsignedInteger('gross_points')->default(0);
                $table->unsignedSmallInteger('points_per_half_cl')->default(9);
                $table->unsignedInteger('half_cl_units')->default(0);
                $table->decimal('cl_deducted', 5, 2)->default(0.00);
                $table->unsignedInteger('closing_carry_forward_points')->default(0);
                $table->string('ca_status', 24)->default('DRAFT');
                $table->timestamp('sent_to_ca_at')->nullable();
                $table->foreignId('sent_to_ca_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('ca_reviewed_at')->nullable();
                $table->foreignId('ca_reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->text('ca_remarks')->nullable();
                $table->text('custom_ah_note')->nullable();
                $table->timestamp('notice_sent_at')->nullable();
                $table->foreignId('generated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['recipient_user_id', 'billing_month'], 'uq_staff_pen_ledger_user_month');
                $table->index(['billing_month', 'ca_status'], 'idx_staff_pen_ledger_month_ca');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('staff_penalty_monthly_ledgers')) {
            Schema::dropIfExists('staff_penalty_monthly_ledgers');
        }
        if (Schema::hasTable('staff_penalty_entries')) {
            Schema::dropIfExists('staff_penalty_entries');
        }
        if (Schema::hasTable('staff_penalty_rules')) {
            Schema::dropIfExists('staff_penalty_rules');
        }
        if (Schema::hasTable('operational_policies')) {
            Schema::table('operational_policies', function (Blueprint $table): void {
                foreach ([
                    'staff_penalty_cycle_day',
                    'staff_penalty_carry_forward_enabled',
                    'staff_penalty_cl_step',
                    'staff_penalty_points_per_half_cl',
                    'staff_cl_deduction_enabled',
                ] as $col) {
                    if (Schema::hasColumn('operational_policies', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
