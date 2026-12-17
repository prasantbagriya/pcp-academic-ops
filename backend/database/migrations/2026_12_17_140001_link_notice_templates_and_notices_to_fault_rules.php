<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('notice_templates')) {
            Schema::table('notice_templates', function (Blueprint $table): void {
                if (! Schema::hasColumn('notice_templates', 'penalty_rule_id')) {
                    $table->foreignId('penalty_rule_id')
                        ->nullable()
                        ->after('severity')
                        ->constrained('penalty_rules')
                        ->nullOnDelete();
                }
                if (! Schema::hasColumn('notice_templates', 'apply_fault_points')) {
                    $table->boolean('apply_fault_points')->default(false)->after('penalty_rule_id');
                }
                if (! Schema::hasColumn('notice_templates', 'default_fault_quantity')) {
                    $table->unsignedSmallInteger('default_fault_quantity')->default(1)->after('apply_fault_points');
                }
            });
        }

        if (Schema::hasTable('teacher_notices')) {
            Schema::table('teacher_notices', function (Blueprint $table): void {
                if (! Schema::hasColumn('teacher_notices', 'penalty_rule_id')) {
                    $table->foreignId('penalty_rule_id')
                        ->nullable()
                        ->after('template_id')
                        ->constrained('penalty_rules')
                        ->nullOnDelete();
                }
                if (! Schema::hasColumn('teacher_notices', 'fault_rule_code')) {
                    $table->string('fault_rule_code', 48)->nullable()->after('penalty_rule_id');
                }
                if (! Schema::hasColumn('teacher_notices', 'fault_rule_name')) {
                    $table->string('fault_rule_name', 120)->nullable()->after('fault_rule_code');
                }
                if (! Schema::hasColumn('teacher_notices', 'fault_points_per_unit')) {
                    $table->unsignedSmallInteger('fault_points_per_unit')->default(0)->after('fault_rule_name');
                }
                if (! Schema::hasColumn('teacher_notices', 'fault_quantity')) {
                    $table->unsignedSmallInteger('fault_quantity')->default(1)->after('fault_points_per_unit');
                }
                if (! Schema::hasColumn('teacher_notices', 'fault_total_points')) {
                    $table->unsignedSmallInteger('fault_total_points')->default(0)->after('fault_quantity');
                }
            });
        }

        if (Schema::hasTable('faculty_penalty_entries')) {
            Schema::table('faculty_penalty_entries', function (Blueprint $table): void {
                if (! Schema::hasColumn('faculty_penalty_entries', 'teacher_notice_id')) {
                    $table->foreignId('teacher_notice_id')
                        ->nullable()
                        ->after('objection_id')
                        ->constrained('teacher_notices')
                        ->nullOnDelete();
                    $table->index(['teacher_notice_id', 'status'], 'idx_penalty_notice_status');
                }
            });
        }
    }

    public function down(): void
    {
        // Additive-only migration per Repository Database Protection Policy.
    }
};
