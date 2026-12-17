<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\QuestionPaperTaskService;
use Illuminate\Console\Command;

final class FlagOverdueQuestionPapersCommand extends Command
{
    protected $signature = 'papers:flag-overdue';

    protected $description = 'Flag overdue standalone question paper tasks, queue PAPER_DELAY drafts for AH, and notify faculty';

    public function handle(QuestionPaperTaskService $paperService): int
    {
        $count = $paperService->flagOverdueTasks();
        $this->info("Flagged {$count} overdue question paper task(s).");

        return self::SUCCESS;
    }
}
