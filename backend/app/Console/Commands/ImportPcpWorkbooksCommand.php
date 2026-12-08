<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\LegacyDprExcelImporter;
use Illuminate\Console\Command;

final class ImportPcpWorkbooksCommand extends Command
{
    protected $signature = 'pcp:import-resources {--date=2026-12-08 : Target schedule date (YYYY-MM-DD)} {--dir=e:\Apps\Software\Resourse : Directory containing DPR workbooks}';

    protected $description = 'Import all 5 legacy DPR cum TT Excel workbooks into the unified MariaDB/MySQL schema';

    public function handle(LegacyDprExcelImporter $importer): int
    {
        $dir = rtrim((string) $this->option('dir'), '\\/');
        $date = (string) $this->option('date');

        $workbooks = [
            [
                'path' => $dir.DIRECTORY_SEPARATOR.'DPR -08.12.2026 -PaRC (NEET).xlsm',
                'home_campus' => 'PARC',
                'division' => 'NEET',
                'label' => 'PaRC (NEET)',
            ],
            [
                'path' => $dir.DIRECTORY_SEPARATOR.'DPR cum TT - 08.12.2026 -PaRC (JEE) final.xlsm',
                'home_campus' => 'PARC',
                'division' => 'JEE',
                'label' => 'PaRC (JEE)',
            ],
            [
                'path' => $dir.DIRECTORY_SEPARATOR.'DPR cum TT - 08.12.2026-PiRC.xlsm',
                'home_campus' => 'PIRC',
                'division' => 'MIXED',
                'label' => 'PiRC',
            ],
            [
                'path' => $dir.DIRECTORY_SEPARATOR.'DPR cum TT  -08.12.2026 (2).xlsx',
                'home_campus' => 'PB',
                'division' => 'NEET',
                'label' => 'PB (NEET)',
            ],
            [
                'path' => $dir.DIRECTORY_SEPARATOR.'DPR cum TT -  08.12.2026 -JPR.xlsm',
                'home_campus' => 'JPR',
                'division' => 'MIXED',
                'label' => 'JPR',
            ],
        ];

        $this->info("Importing 5 DPR cum TT workbooks for {$date}...");
        $summary = $importer->importWorkbookSet($workbooks, $date);

        $this->table(
            ['Metric', 'Value'],
            [
                ['Target Date', $summary['target_date']],
                ['Sheets Processed', $summary['sheets_processed']],
                ['OCS Matrix Slots Created', $summary['ocs_slots_created']],
                ['Faculty DPR Tasks Created', $summary['dpr_tasks_created']],
                ['Faculty Clash Tasks Flagged', $summary['clashes']['fac_clash_tasks']],
                ['Room Clash Tasks Flagged', $summary['clashes']['room_clash_tasks']],
                ['Anomalies Audited', $summary['anomalies_count']],
            ],
        );

        return self::SUCCESS;
    }
}
