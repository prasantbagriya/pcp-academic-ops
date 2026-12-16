<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ocs_slots')) {
            Schema::table('ocs_slots', function (Blueprint $table): void {
                if (! Schema::hasColumn('ocs_slots', 'topic_name')) {
                    $table->string('topic_name', 200)->nullable()->after('subject');
                }
                if (! Schema::hasColumn('ocs_slots', 'substitute_faculty_id')) {
                    $table->foreignId('substitute_faculty_id')->nullable()->after('faculty_id')->constrained('faculty')->nullOnDelete();
                }
                if (! Schema::hasColumn('ocs_slots', 'is_self_study')) {
                    $table->boolean('is_self_study')->default(false)->after('task_type');
                }
                if (! Schema::hasColumn('ocs_slots', 'last_published_changed_at')) {
                    $table->timestamp('last_published_changed_at')->nullable()->after('last_change_note');
                }
            });
        }

        if (Schema::hasTable('faculty_dpr_tasks')) {
            Schema::table('faculty_dpr_tasks', function (Blueprint $table): void {
                if (! Schema::hasColumn('faculty_dpr_tasks', 'topic_name')) {
                    $table->string('topic_name', 200)->nullable()->after('subject');
                }
                if (! Schema::hasColumn('faculty_dpr_tasks', 'substitute_faculty_id')) {
                    $table->foreignId('substitute_faculty_id')->nullable()->after('faculty_id')->constrained('faculty')->nullOnDelete();
                }
                if (! Schema::hasColumn('faculty_dpr_tasks', 'is_self_study')) {
                    $table->boolean('is_self_study')->default(false)->after('task_type');
                }
                if (! Schema::hasColumn('faculty_dpr_tasks', 'last_published_changed_at')) {
                    $table->timestamp('last_published_changed_at')->nullable()->after('publication_stage');
                }
            });
        }

        if (Schema::hasTable('batches')) {
            Schema::table('batches', function (Blueprint $table): void {
                if (! Schema::hasColumn('batches', 'coordinator_name')) {
                    $table->string('coordinator_name', 120)->nullable()->after('short_class_label');
                }
                if (! Schema::hasColumn('batches', 'coordinator_phone')) {
                    $table->string('coordinator_phone', 32)->nullable()->after('coordinator_name');
                }
            });
        }

        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table): void {
                if (! Schema::hasColumn('users', 'must_change_password')) {
                    $table->boolean('must_change_password')->default(false)->after('is_active');
                }
                if (! Schema::hasColumn('users', 'failed_login_attempts')) {
                    $table->unsignedSmallInteger('failed_login_attempts')->default(0)->after('must_change_password');
                }
                if (! Schema::hasColumn('users', 'locked_until')) {
                    $table->timestamp('locked_until')->nullable()->after('failed_login_attempts');
                }
                if (! Schema::hasColumn('users', 'two_factor_otp_enabled')) {
                    $table->boolean('two_factor_otp_enabled')->default(false)->after('locked_until');
                }
            });
        }

        if (Schema::hasTable('operational_policies')) {
            Schema::table('operational_policies', function (Blueprint $table): void {
                if (! Schema::hasColumn('operational_policies', 'show_emp_in_pdf')) {
                    $table->boolean('show_emp_in_pdf')->default(false)->after('penalty_cycle_day');
                }
                if (! Schema::hasColumn('operational_policies', 'require_room_to_publish')) {
                    $table->boolean('require_room_to_publish')->default(true)->after('show_emp_in_pdf');
                }
            });
        }

        if (Schema::hasTable('task_types')) {
            DB::table('task_types')->where('code', 'OFFLINE_CLASS')->update([
                'scope' => 'OCS',
                'updated_at' => now(),
            ]);

            DB::table('task_types')
                ->whereIn('code', ['OTHER_DUTY', 'DOUBT_CLEARING', 'SMDP'])
                ->update([
                    'scope' => 'ALL',
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        // Additive migration: preserve columns and historical data safely.
    }
};
