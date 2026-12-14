<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\SchedulePublicationService;
use Illuminate\Console\Command;

final class DispatchDailySchedulesCommand extends Command
{
    protected $signature = 'ocs:dispatch-daily-publish';

    protected $description = 'Dispatch queued wing schedule publications and auto-publish pending wings at Super Admin daily publish cutoff time (IST)';

    public function handle(SchedulePublicationService $publicationService): int
    {
        $summary = $publicationService->dispatchDueSchedules();
        $this->info(sprintf(
            'Dispatched queued wings: %d | Auto-published wings: %d | Teachers alerted: %d',
            $summary['queued_wings_dispatched'],
            $summary['auto_published_wings'],
            $summary['teachers_notified'],
        ));

        return self::SUCCESS;
    }
}
