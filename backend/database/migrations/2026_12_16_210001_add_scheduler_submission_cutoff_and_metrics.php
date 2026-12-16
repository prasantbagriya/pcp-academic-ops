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
                if (! Schema::hasColumn('operational_policies', 'scheduler_submission_cutoff')) {
                    $table->string('scheduler_submission_cutoff', 5)->default('17:00')->after('daily_publish_time');
                }
            });
        }

        if (Schema::hasTable('scheduler_compliance_logs')) {
            Schema::table('scheduler_compliance_logs', function (Blueprint $table): void {
                if (! Schema::hasColumn('scheduler_compliance_logs', 'submission_status')) {
                    $table->string('submission_status', 24)->nullable()->after('event_type');
                }
                if (! Schema::hasColumn('scheduler_compliance_logs', 'variance_minutes')) {
                    $table->integer('variance_minutes')->nullable()->after('submission_status');
                }
                if (! Schema::hasColumn('scheduler_compliance_logs', 'target_deadline_at')) {
                    $table->timestamp('target_deadline_at')->nullable()->after('variance_minutes');
                }
                if (! Schema::hasColumn('scheduler_compliance_logs', 'submitted_at_ist')) {
                    $table->string('submitted_at_ist', 36)->nullable()->after('target_deadline_at');
                }
            });
        }
    }

    public function down(): void
    {
        // Additive-only migration per Repository Database Protection Policy.
    }
};
