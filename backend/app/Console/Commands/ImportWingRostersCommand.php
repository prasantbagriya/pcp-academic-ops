<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\WingRosterExcelImportService;
use Illuminate\Console\Command;

final class ImportWingRostersCommand extends Command
{
    protected $signature = 'pcp:import-wing-rosters
        {--flr= : Path to FLR ALL CAMPUS.xlsx}
        {--brainy= : Optional path to FLR Brainy teache data.xlsx for multi-wing tags}
        {--incharge= : Optional path to PTI Floor & Building Incharge .xlsx}
        {--campus=PB : Campus code for --incharge import (default: PB)}
        {--building=PB_MAIN : Building code for --incharge import (default: PB_MAIN)}
        {--include-hidden : Also parse hidden sheets in the FLR workbook}
        {--password= : Initial password for newly created accounts only (existing users keep their password)}';

    protected $description = 'Additively import Wing FLR faculty rosters and Floor/Building Incharges without deleting or truncating any existing records.';

    public function handle(WingRosterExcelImportService $importer): int
    {
        $flrPath = trim((string) ($this->option('flr') ?? ''));
        $brainyPath = trim((string) ($this->option('brainy') ?? ''));
        $inchargePath = trim((string) ($this->option('incharge') ?? ''));
        $password = trim((string) ($this->option('password') ?? '')) ?: null;

        if ($flrPath === '' && $inchargePath === '') {
            $this->error('Provide at least --flr=<path> or --incharge=<path>.');

            return self::FAILURE;
        }

        if ($inchargePath !== '') {
            $res = $importer->importFloorAndBuildingIncharges(
                $inchargePath,
                (string) $this->option('campus'),
                (string) $this->option('building'),
                $password,
            );

            $this->info("Imported {$res['rows_processed']} incharge staff into {$res['campus_code']} / {$res['building_code']} (floors={$res['building_total_floors']}): created={$res['users_created']}, updated={$res['users_updated']} (Building Incharge={$res['building_incharges']}, Floor Incharge={$res['floor_incharges']}).");
        }

        if ($flrPath !== '') {
            $res = $importer->importAllCampusFlrWorkbook(
                $flrPath,
                $brainyPath !== '' ? $brainyPath : null,
                (bool) $this->option('include-hidden'),
                $password,
            );

            $this->info('Imported FLR sheets ['.implode(', ', $res['sheets_parsed'])."] => {$res['unique_teachers']} unique teachers ({$res['rows_parsed']} sheet rows): faculty created={$res['faculty_created']}, updated={$res['faculty_updated']}; users created={$res['users_created']}, updated={$res['users_updated']}; wing assignments={$res['assignments_upserted']}.");
            $this->line('By Wing: '.json_encode($res['by_wing']));
            if ($res['disambiguated_codes'] !== []) {
                $this->warn('Disambiguated duplicate faculty codes: '.implode('; ', $res['disambiguated_codes']));
            }
        }

        return self::SUCCESS;
    }
}
