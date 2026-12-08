<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Services\LegacyDprExcelImporter;
use Illuminate\Database\Seeder;

final class PcpAcademicOpsSeeder extends Seeder
{
    public function run(LegacyDprExcelImporter $importer): void
    {
        $importer->ensureTopologyAndBaseAccounts();
    }
}
