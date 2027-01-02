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
        if (! Schema::hasTable('question_paper_tasks')) {
            return;
        }

        Schema::table('question_paper_tasks', function (Blueprint $table): void {
            if (! Schema::hasColumn('question_paper_tasks', 'qa_review_status')) {
                $table->string('qa_review_status', 32)->default('PENDING_SUBMISSION')->after('status');
            }
            if (! Schema::hasColumn('question_paper_tasks', 'qa_decision')) {
                $table->string('qa_decision', 32)->nullable()->after('qa_review_status');
            }
            if (! Schema::hasColumn('question_paper_tasks', 'qa_review_note')) {
                $table->text('qa_review_note')->nullable()->after('qa_decision');
            }
            if (! Schema::hasColumn('question_paper_tasks', 'qa_reviewed_at')) {
                $table->timestamp('qa_reviewed_at')->nullable()->after('qa_review_note');
            }
            if (! Schema::hasColumn('question_paper_tasks', 'qa_reviewed_by_user_id')) {
                $table->foreignId('qa_reviewed_by_user_id')->nullable()->after('qa_reviewed_at')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('question_paper_tasks', 'revision_count')) {
                $table->unsignedSmallInteger('revision_count')->default(0)->after('correction_logged_at');
            }
            if (! Schema::hasColumn('question_paper_tasks', 'last_submitted_at')) {
                $table->timestamp('last_submitted_at')->nullable()->after('submitted_at');
            }
            if (! Schema::hasColumn('question_paper_tasks', 'finalized_at')) {
                $table->timestamp('finalized_at')->nullable()->after('verified_at');
            }
            if (! Schema::hasColumn('question_paper_tasks', 'qa_review_history_json')) {
                $table->json('qa_review_history_json')->nullable()->after('overdue_flagged_at');
            }
        });

        try {
            Schema::table('question_paper_tasks', function (Blueprint $table): void {
                $table->index(['campus_id', 'qa_review_status'], 'qpt_campus_qa_status_idx');
                $table->index(['qa_review_status', 'due_at'], 'qpt_qa_status_due_idx');
            });
        } catch (\Throwable) {
            // Indexes may already exist on re-run.
        }

        // Safely backfill existing rows without modifying historical timestamps or deleting data.
        DB::table('question_paper_tasks')
            ->where('status', 'VERIFIED')
            ->where('qa_review_status', 'PENDING_SUBMISSION')
            ->update([
                'qa_review_status' => 'APPROVED_FINAL',
                'qa_decision' => 'APPROVED',
                'qa_reviewed_at' => DB::raw('COALESCE(verified_at, updated_at)'),
                'qa_reviewed_by_user_id' => DB::raw('verified_by_user_id'),
                'finalized_at' => DB::raw('COALESCE(verified_at, updated_at)'),
                'last_submitted_at' => DB::raw('submitted_at'),
            ]);

        DB::table('question_paper_tasks')
            ->whereIn('status', ['SUBMITTED_ON_TIME', 'SUBMITTED_LATE'])
            ->where('qa_review_status', 'PENDING_SUBMISSION')
            ->update([
                'qa_review_status' => 'PENDING_QA_REVIEW',
                'last_submitted_at' => DB::raw('submitted_at'),
            ]);

        DB::table('question_paper_tasks')
            ->where('status', 'CANCELLED')
            ->where('qa_review_status', 'PENDING_SUBMISSION')
            ->update([
                'qa_review_status' => 'CANCELLED',
            ]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('question_paper_tasks')) {
            return;
        }

        try {
            Schema::table('question_paper_tasks', function (Blueprint $table): void {
                $table->dropIndex('qpt_campus_qa_status_idx');
                $table->dropIndex('qpt_qa_status_due_idx');
            });
        } catch (\Throwable) {
            // ignore missing index on rollback
        }

        Schema::table('question_paper_tasks', function (Blueprint $table): void {
            if (Schema::hasColumn('question_paper_tasks', 'qa_reviewed_by_user_id')) {
                $table->dropConstrainedForeignId('qa_reviewed_by_user_id');
            }
            $dropCols = array_values(array_filter([
                Schema::hasColumn('question_paper_tasks', 'qa_review_status') ? 'qa_review_status' : null,
                Schema::hasColumn('question_paper_tasks', 'qa_decision') ? 'qa_decision' : null,
                Schema::hasColumn('question_paper_tasks', 'qa_review_note') ? 'qa_review_note' : null,
                Schema::hasColumn('question_paper_tasks', 'qa_reviewed_at') ? 'qa_reviewed_at' : null,
                Schema::hasColumn('question_paper_tasks', 'revision_count') ? 'revision_count' : null,
                Schema::hasColumn('question_paper_tasks', 'last_submitted_at') ? 'last_submitted_at' : null,
                Schema::hasColumn('question_paper_tasks', 'finalized_at') ? 'finalized_at' : null,
                Schema::hasColumn('question_paper_tasks', 'qa_review_history_json') ? 'qa_review_history_json' : null,
            ]));
            if ($dropCols !== []) {
                $table->dropColumn($dropCols);
            }
        });
    }
};
