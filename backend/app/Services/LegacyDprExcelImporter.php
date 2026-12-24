<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\PublicationStage;
use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Batch;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyCampusAssignment;
use App\Models\FacultyDprTask;
use App\Models\ImportRun;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\SchedulePublication;
use App\Models\User;
use App\Support\DateFilter;
use App\Support\RoomFloorResolver;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

final class LegacyDprExcelImporter
{
    private const EXCLUDED_UTILITY_SHEETS = ['AHO', 'TIMING', 'Sheet1', 'AGC', '25.7.24'];

    private const HOD_EXCLUDED_CODES = ['AJ', 'NA', 'PS', 'RKR', 'AV', 'HLC'];

    private const SPECIAL_NORM_MINUTES = [
        'JDP' => 180,
        'RKB' => 240,
        'RYC' => 240,
        'RM' => 240,
        'SDP' => 240,
    ];

    /** @var array<string, Campus> */
    private array $campusCache = [];

    /** @var array<string, Building> */
    private array $buildingCache = [];

    /** @var array<string, Room> */
    private array $roomCache = [];

    /** @var array<string, OcsDivision> */
    private array $divisionCache = [];

    /** @var array<string, Batch> */
    private array $batchCache = [];

    /** @var array<string, Faculty> */
    private array $facultyByEmpCache = [];

    /** @var array<string, Faculty> */
    private array $facultyByCodeCache = [];

    private ?string $defaultPasswordHash = null;

    public function __construct(private readonly ClashDetectionService $clashService) {}

    public function ensureTopologyAndBaseAccounts(): void
    {
        $campuses = [
            ['code' => 'PARC', 'name' => 'Palwas Road Campus', 'short_name' => 'PaRC', 'sort_order' => 1],
            ['code' => 'PIRC', 'name' => 'Piprali Road Campus', 'short_name' => 'PiRC', 'sort_order' => 2],
            ['code' => 'PB', 'name' => 'PCP Brainy Campus', 'short_name' => 'PB', 'sort_order' => 3],
            ['code' => 'JPR', 'name' => 'Jaipur Gopalpura Bypass', 'short_name' => 'JPR', 'sort_order' => 4],
            ['code' => 'OTHER', 'name' => 'Other Programs (Olympiad / Floreto / LV)', 'short_name' => 'OTHER', 'sort_order' => 5],
        ];

        foreach ($campuses as $c) {
            $campus = Campus::query()->updateOrCreate(['code' => $c['code']], $c);
            $this->campusCache[$c['code']] = $campus;
        }

        $divisions = [
            ['campus' => 'PARC', 'code' => 'PARC_NEET', 'name' => 'PaRC — NEET Division', 'stream' => 'NEET', 'sort_order' => 1],
            ['campus' => 'PARC', 'code' => 'PARC_JEE', 'name' => 'PaRC — JEE Division', 'stream' => 'JEE', 'sort_order' => 2],
            ['campus' => 'PIRC', 'code' => 'PIRC_NEET', 'name' => 'PiRC — NEET Division', 'stream' => 'NEET', 'sort_order' => 3],
            ['campus' => 'PIRC', 'code' => 'PIRC_JEE', 'name' => 'PiRC — JEE Division', 'stream' => 'JEE', 'sort_order' => 4],
            ['campus' => 'PB', 'code' => 'PB_NEET', 'name' => 'PB — NEET Division', 'stream' => 'NEET', 'sort_order' => 5],
            ['campus' => 'JPR', 'code' => 'JPR_NEET', 'name' => 'JPR — NEET (Campus-2 & Pre-Fdn)', 'stream' => 'NEET', 'sort_order' => 6],
            ['campus' => 'JPR', 'code' => 'JPR_JEE', 'name' => 'JPR — JEE (Campus-1)', 'stream' => 'JEE', 'sort_order' => 7],
        ];

        foreach ($divisions as $d) {
            $campus = $this->campusCache[$d['campus']];
            $div = OcsDivision::query()->updateOrCreate(
                ['code' => $d['code']],
                [
                    'campus_id' => $campus->id,
                    'name' => $d['name'],
                    'stream' => $d['stream'],
                    'sort_order' => $d['sort_order'],
                ],
            );
            $this->divisionCache[$d['code']] = $div;
        }

        $buildings = [
            ['PARC', 'B4', 'Block-04 (PaRC)', 'NEET', 1],
            ['PARC', 'B5', 'Block-05 (PaRC)', 'JEE', 2],
            ['PARC', 'PRIME', 'PCP Prime (PaRC)', 'JEE', 3],
            ['PARC', 'OLD_PCP', 'Old PCP / SSM (PaRC)', 'ALL', 4],
            ['PARC', 'STUDIO', 'PaRC Recording Studios', 'ALL', 5],
            ['PARC', 'COMMON', 'PaRC Common Halls', 'ALL', 6],
            ['PIRC', 'EZH', 'Elanza Heights (PiRC)', 'ALL', 1],
            ['PIRC', 'WT', 'Wisdom Tower (PiRC)', 'ALL', 2],
            ['PIRC', 'AUX', 'PiRC Auxiliary (MSC/HPM)', 'ALL', 3],
            ['PIRC', 'COMMON', 'PiRC Common Halls', 'ALL', 4],
            ['PB', 'PB_MAIN', 'PCP Brainy Main Block', 'NEET', 1],
            ['PB', 'COMMON', 'PB Common Halls', 'ALL', 2],
            ['JPR', 'C1', 'Jaipur Campus-1 (JEE / Shared)', 'JEE', 1],
            ['JPR', 'C2', 'Jaipur Campus-2 (NEET)', 'NEET', 2],
            ['JPR', 'PRE_FDN', 'Jaipur Pre-Foundation (VIII-X)', 'ALL', 3],
            ['JPR', 'COMMON', 'JPR Common Halls', 'ALL', 4],
            ['OTHER', 'OLYMPIAD', 'Olympiad / Floreto / LV Programs', 'ALL', 1],
            ['OTHER', 'COMMON', 'Other Common Halls', 'ALL', 2],
        ];

        foreach ($buildings as [$cCode, $bCode, $bName, $stream, $sort]) {
            $campus = $this->campusCache[$cCode];
            $b = Building::query()->updateOrCreate(
                ['campus_id' => $campus->id, 'code' => $bCode],
                ['name' => $bName, 'stream' => $stream, 'sort_order' => $sort],
            );
            $this->buildingCache["{$cCode}:{$bCode}"] = $b;
        }

        RoomType::ensureDefaults();

        $configuredPass = trim((string) config('services.importer.default_password', ''));
        $rawDefaultPassword = $configuredPass !== '' ? $configuredPass : Str::password(24);
        $this->defaultPasswordHash ??= Hash::make($rawDefaultPassword);

        // Core Admin & Floor Incharge accounts
        $coreAccounts = [
            ['name' => 'Dr. Rakesh Kumar Rohilla (Academic Lead)', 'email' => 'rkr@pcp.edu', 'role' => UserRole::ADMIN_HEAD, 'campus' => 'PARC', 'phone' => '9800000001'],
            ['name' => 'Pandey Ji (OCS & DPR Admin)', 'email' => 'pandey@pcp.edu', 'role' => UserRole::ADMIN_HEAD, 'campus' => 'PARC', 'phone' => '9800000002'],
            ['name' => 'PaRC Floor Incharge', 'email' => 'floor.parc@pcp.edu', 'role' => UserRole::FLOOR_INCHARGE, 'campus' => 'PARC', 'phone' => '9800000101'],
            ['name' => 'PiRC Floor Incharge', 'email' => 'floor.pirc@pcp.edu', 'role' => UserRole::FLOOR_INCHARGE, 'campus' => 'PIRC', 'phone' => '9800000102'],
            ['name' => 'PB Floor Incharge', 'email' => 'floor.pb@pcp.edu', 'role' => UserRole::FLOOR_INCHARGE, 'campus' => 'PB', 'phone' => '9800000103'],
            ['name' => 'JPR Floor Incharge', 'email' => 'floor.jpr@pcp.edu', 'role' => UserRole::FLOOR_INCHARGE, 'campus' => 'JPR', 'phone' => '9800000104'],
        ];

        foreach ($coreAccounts as $acc) {
            $user = User::query()->where('email', $acc['email'])->first();
            if ($user === null) {
                $user = new User([
                    'name' => $acc['name'],
                    'email' => $acc['email'],
                    'phone' => $acc['phone'],
                    'password' => $this->defaultPasswordHash,
                ]);
                $user->role = $acc['role'];
                $campusModel = $this->campusCache[$acc['campus']];
                $user->campus_id = $campusModel->id;
                if (in_array($acc['role'], [UserRole::FLOOR_INCHARGE, UserRole::BUILDING_INCHARGE, UserRole::SCHEDULER], true)) {
                    $user->visibility_mode = 'WING_SCOPED';
                    $user->visible_campus_ids = [$campusModel->id];
                }
                $user->is_active = true;
                $user->save();
            }
        }
    }

    /**
     * Import all 5 legacy DPR cum TT (.xlsm / .xlsx) workbooks for a target schedule_date.
     *
     * @param  list<array{path: string, home_campus: string, division: string, label: string}>  $workbookConfigs
     * @return array<string, mixed>
     */
    public function importWorkbookSet(array $workbookConfigs, string $targetDate, ?int $actorUserId = null, ?int $restrictCampusId = null): array
    {
        $this->ensureTopologyAndBaseAccounts();

        $dateObj = Carbon::createFromFormat('Y-m-d', $targetDate);
        $targetWeekday = $dateObj->dayOfWeekIso;
        $anomalies = [];
        $totalSheets = 0;
        $totalTasks = 0;
        $totalOcsSlots = 0;
        $boardCounter = 1;

        $scopedCampusIds = $restrictCampusId !== null
            ? [$restrictCampusId]
            : collect($workbookConfigs)
                ->map(fn (array $cfg): ?int => $this->campusCache[$cfg['home_campus']]?->id)
                ->filter()
                ->unique()
                ->values()
                ->all();

        DB::transaction(function () use (
            $workbookConfigs,
            $targetDate,
            $targetWeekday,
            $actorUserId,
            $scopedCampusIds,
            &$anomalies,
            &$totalSheets,
            &$totalTasks,
            &$totalOcsSlots,
            &$boardCounter,
        ): void {
            // Clear existing unlogged imported records only for the imported wing(s) on $targetDate
            DateFilter::eq(
                OcsSlot::query()
                    ->where('source', 'LEGACY_IMPORT')
                    ->whereDoesntHave('dprTask', static function ($q): void {
                        $q->whereHas('monitoringLog')
                            ->orWhereHas('eodTeachingLog')
                            ->orWhereHas('objections');
                    })
                    ->when($scopedCampusIds !== [], fn ($q) => $q->whereIn('campus_id', $scopedCampusIds)),
                'schedule_date',
                $targetDate,
            )->delete();

            DateFilter::eq(
                FacultyDprTask::query()
                    ->where('source', 'LEGACY_IMPORT')
                    ->whereDoesntHave('monitoringLog')
                    ->whereDoesntHave('eodTeachingLog')
                    ->whereDoesntHave('objections')
                    ->when($scopedCampusIds !== [], fn ($q) => $q->whereIn('campus_id', $scopedCampusIds)),
                'schedule_date',
                $targetDate,
            )->delete();

            foreach ($workbookConfigs as $wbConfig) {
                $path = $wbConfig['path'];
                if (! is_file($path)) {
                    throw new RuntimeException("Workbook not found: {$path}");
                }

                $homeCampusCode = $wbConfig['home_campus'];
                $homeCampus = $this->campusCache[$homeCampusCode];
                $divisionLabel = $wbConfig['division'];
                $workbookLabel = $wbConfig['label'];

                $sheets = $this->readWorkbookFast($path);
                $timingMap = $this->parseTimingSheet($sheets['TIMING'] ?? null, $workbookLabel, $anomalies);

                foreach ($sheets as $sheetName => $sheetData) {
                    $cleanSheetName = trim($sheetName);
                    if (in_array($cleanSheetName, self::EXCLUDED_UTILITY_SHEETS, true)) {
                        continue;
                    }
                    $totalSheets++;

                    $parsedHeader = $this->parseFacultyHeader($cleanSheetName, $sheetData['rows'], $workbookLabel, $anomalies);
                    $code = $parsedHeader['faculty_code'];
                    $rawStatus = $parsedHeader['status'];
                    $isBoardOrNoCode = false;

                    if ($code === '') {
                        if (strtoupper($homeCampusCode) === 'JPR' && stripos($cleanSheetName, 'Rajneekant') !== false) {
                            $code = 'BB-JPR-RAJNEKANT';
                        } else {
                            $code = sprintf('BB-%s-%02d', $homeCampusCode, $boardCounter++);
                        }
                        $isBoardOrNoCode = true;
                        $anomalies[] = [
                            'type' => 'NO_CODE_BOARD_SHEET',
                            'workbook' => $workbookLabel,
                            'sheet' => $sheetName,
                            'detail' => "Assigned internal tracking code {$code} (monitoring & low-duty audit OFF by default).",
                        ];
                    }

                    $timingEntry = $timingMap['by_sheet'][$cleanSheetName]
                        ?? $timingMap['by_sheet'][$code]
                        ?? null;
                    $empCode = $timingEntry['emp_code'] ?? null;

                    $isPartTime = ($homeCampusCode === 'JPR' && in_array($code, ['AS', 'TS'], true))
                        || ($empCode === null && ! in_array($code, self::HOD_EXCLUDED_CODES, true) && ! $isBoardOrNoCode && $homeCampusCode === 'JPR');

                    $faculty = $this->upsertFacultyIdentity(
                        empCode: $empCode,
                        facultyCode: $code,
                        name: $parsedHeader['name'] ?: ($timingEntry['name'] ?? $cleanSheetName),
                        subject: $parsedHeader['subject'],
                        homeCampus: $homeCampus,
                        isBoardBatch: $isBoardOrNoCode,
                        isPartTime: $isPartTime,
                        shiftOpen: $timingEntry['open'] ?? null,
                        shiftClose: $timingEntry['close'] ?? null,
                    );

                    FacultyCampusAssignment::query()->updateOrCreate(
                        [
                            'faculty_id' => $faculty->id,
                            'campus_id' => $homeCampus->id,
                            'division' => $divisionLabel,
                        ],
                        [
                            'is_primary' => $faculty->home_campus_id === $homeCampus->id,
                            'shift_opening' => $timingEntry['open'] ?? null,
                            'shift_closing' => $timingEntry['close'] ?? null,
                            'source_status' => $rawStatus !== '' ? $rawStatus : 'MISSING_STATUS',
                            'timing_issue_flag' => $timingEntry['issue'] ?? null,
                        ],
                    );

                    // Skip schedule row import if faculty is marked Absent / Leave
                    $upperStatus = strtoupper($rawStatus);
                    if (str_contains($upperStatus, 'ABSENT') || str_contains($upperStatus, 'LEAVE') || str_contains($upperStatus, 'CHHUTTI')) {
                        continue;
                    }

                    $importedFromSheet = $this->parseFacultyScheduleRows(
                        rows: $sheetData['rows'],
                        shiftCol: $parsedHeader['col_shift'],
                        faculty: $faculty,
                        homeCampus: $homeCampus,
                        divisionStream: $divisionLabel,
                        targetDate: $targetDate,
                        targetWeekday: $targetWeekday,
                        workbookLabel: $workbookLabel,
                        anomalies: $anomalies,
                    );

                    $totalTasks += $importedFromSheet['tasks'];
                    $totalOcsSlots += $importedFromSheet['ocs_slots'];
                }
            }

            // Record initial schedule publication so Teacher Portal immediately sees 08.12.2026
            SchedulePublication::query()->create([
                'schedule_date' => $targetDate,
                'campus_id' => null,
                'stage' => PublicationStage::FINAL_10PM->value,
                'published_by' => $actorUserId,
                'slots_count' => $totalOcsSlots,
                'tasks_count' => $totalTasks,
                'notified_teachers_count' => 0,
                'notes' => 'Imported from 5 legacy DPR cum TT Excel workbooks',
                'published_at' => now(),
            ]);
        });

        $clashSummary = $this->clashService->recomputeForDate($targetDate);

        ImportRun::query()->create([
            'source_filename' => count($workbookConfigs).' legacy workbooks (08.12.2026)',
            'target_date' => $targetDate,
            'campus_code' => 'ALL',
            'imported_by_user_id' => $actorUserId,
            'faculty_sheets_count' => $totalSheets,
            'tasks_imported_count' => $totalTasks,
            'clashes_detected_count' => $clashSummary['fac_clash_tasks'] + $clashSummary['room_clash_tasks'],
            'anomalies' => $anomalies,
        ]);

        return [
            'target_date' => $targetDate,
            'sheets_processed' => $totalSheets,
            'ocs_slots_created' => $totalOcsSlots,
            'dpr_tasks_created' => $totalTasks,
            'clashes' => $clashSummary,
            'anomalies_count' => count($anomalies),
            'anomalies' => $anomalies,
        ];
    }

    /**
     * @return array<string, array{hidden: bool, rows: array<int, array{hidden: bool, cells: array<string, array{0: string, 1: string}>}>}>
     */
    private function readWorkbookFast(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException("Unable to open ZIP archive: {$path}");
        }

        $result = [];
        try {
            $maxEntries = 500;
            $maxXmlBytes = 50 * 1024 * 1024;
            $maxTotalUncompressed = 100 * 1024 * 1024;
            $archiveBytes = max(1, (int) (@filesize($path) ?: 1));
            if ($zip->numFiles > $maxEntries) {
                throw new RuntimeException('Excel archive exceeds maximum allowed entry count (500).');
            }
            $totalUncompressed = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entryStat = $zip->statIndex($i);
                if (is_array($entryStat)) {
                    $totalUncompressed += max(0, (int) ($entryStat['size'] ?? 0));
                    if ($totalUncompressed > $maxTotalUncompressed) {
                        throw new RuntimeException('Excel archive uncompressed size exceeds 100 MB safety limit.');
                    }
                }
            }
            if ($archiveBytes > 1024 && $totalUncompressed > ($archiveBytes * 100)) {
                throw new RuntimeException('Excel archive rejected due to excessive compression ratio.');
            }

            $readZipEntry = static function (ZipArchive $archive, string $entryName) use ($maxXmlBytes): ?string {
                $stat = $archive->statName($entryName);
                if ($stat === false || ($stat['size'] ?? 0) > $maxXmlBytes) {
                    return null;
                }
                $raw = $archive->getFromName($entryName);
                if (! is_string($raw) || preg_match('/<!\s*(DOCTYPE|ENTITY)\b/i', $raw) === 1) {
                    return null;
                }

                return $raw;
            };

            $sharedStrings = [];
            $sstRaw = $readZipEntry($zip, 'xl/sharedStrings.xml');
            if ($sstRaw !== null) {
                $sst = @simplexml_load_string($sstRaw, SimpleXMLElement::class, LIBXML_NONET);
                if ($sst instanceof SimpleXMLElement) {
                    foreach ($sst->si as $si) {
                        $txt = '';
                        $dom = dom_import_simplexml($si);
                        foreach ($dom->getElementsByTagName('t') as $tNode) {
                            $txt .= $tNode->textContent;
                        }
                        $sharedStrings[] = $txt;
                    }
                }
            }

            $wbRaw = $readZipEntry($zip, 'xl/workbook.xml');
            $relsRaw = $readZipEntry($zip, 'xl/_rels/workbook.xml.rels');
            $wbXml = $wbRaw !== null ? @simplexml_load_string($wbRaw, SimpleXMLElement::class, LIBXML_NONET) : false;
            $relsXml = $relsRaw !== null ? @simplexml_load_string($relsRaw, SimpleXMLElement::class, LIBXML_NONET) : false;
            if (! $wbXml instanceof SimpleXMLElement || ! $relsXml instanceof SimpleXMLElement) {
                throw new RuntimeException('Invalid or corrupt Excel workbook XML structure.');
            }

            $relMap = [];
            foreach ($relsXml->Relationship as $rel) {
                $relMap[(string) $rel['Id']] = ltrim((string) $rel['Target'], '/');
            }

            foreach ($wbXml->sheets->sheet as $sheetEl) {
                $name = (string) $sheetEl['name'];
                $state = (string) ($sheetEl['state'] ?? 'visible');
                if ($state === 'hidden' || $state === 'veryHidden') {
                    continue;
                }

                $nsR = $sheetEl->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                $rid = (string) $nsR['id'];
                $target = $relMap[$rid] ?? '';
                if ($target === '') {
                    continue;
                }
                if (! str_starts_with($target, 'xl/')) {
                    $target = 'xl/'.$target;
                }

                $sheetRaw = $readZipEntry($zip, $target);
                if ($sheetRaw === null) {
                    continue;
                }

                $sheetXml = @simplexml_load_string($sheetRaw, SimpleXMLElement::class, LIBXML_NONET);
                if (! $sheetXml instanceof SimpleXMLElement || ! isset($sheetXml->sheetData->row)) {
                    continue;
                }

                $rows = [];
                foreach ($sheetXml->sheetData->row as $rowEl) {
                    $rIdx = (int) $rowEl['r'];
                    $hidden = ((string) $rowEl['hidden']) === '1';
                    $cells = [];

                    foreach ($rowEl->c as $cEl) {
                        $ref = (string) $cEl['r'];
                        if (! preg_match('/^([A-Z]+)/', $ref, $m)) {
                            continue;
                        }
                        $col = $m[1];
                        $type = (string) $cEl['t'];
                        $val = isset($cEl->v) ? (string) $cEl->v : '';

                        if ($type === 's' && $val !== '') {
                            $val = $sharedStrings[(int) $val] ?? '';
                        } elseif ($type === 'inlineStr' && isset($cEl->is)) {
                            $val = '';
                            $dom = dom_import_simplexml($cEl->is);
                            foreach ($dom->getElementsByTagName('t') as $tNode) {
                                $val .= $tNode->textContent;
                            }
                        }

                        $formula = isset($cEl->f) ? (string) $cEl->f : '';
                        if ($val !== '' || $formula !== '') {
                            $cells[$col] = [$val, $formula];
                        }
                    }

                    if ($cells !== []) {
                        $rows[$rIdx] = ['hidden' => $hidden, 'cells' => $cells];
                    }
                }

                $result[$name] = ['hidden' => false, 'rows' => $rows];
            }
        } finally {
            $zip->close();
        }

        return $result;
    }

    /**
     * Parse TIMING sheet mapping sheet codes + emp_codes while capturing broken #REF! / Start > End bugs.
     *
     * @param  array<string, mixed>|null  $sheetData
     * @param  list<array<string, mixed>>  $anomalies
     * @return array{by_sheet: array<string, array<string, mixed>>}
     */
    private function parseTimingSheet(?array $sheetData, string $workbookLabel, array &$anomalies): array
    {
        $bySheet = [];
        if ($sheetData === null) {
            return ['by_sheet' => []];
        }

        foreach ($sheetData['rows'] as $rowIdx => $rowInfo) {
            if ($rowIdx <= 1) {
                continue;
            }
            $c = $rowInfo['cells'];
            $empCode = trim((string) ($c['A'][0] ?? ''));
            $empName = trim((string) ($c['B'][0] ?? ''));
            if ($empCode === '' && $empName === '') {
                continue;
            }

            // Detect linked faculty sheet code from formulas like =NKD!$B$7 or ='MLC '!$B$7 or =NKD!#REF!
            $sheetHint = '';
            $issueFlags = [];
            foreach (['C', 'D', 'E', 'F'] as $col) {
                [$val, $formula] = $c[$col] ?? ['', ''];
                if ($sheetHint === '' && preg_match('/=?\'?(?:\[\d+\])?([A-Za-z0-9_ ]+?)\'?!(\$?[A-Z]+\$?\d+|#REF!)/', $formula, $m)) {
                    $sheetHint = trim($m[1]);
                }
                if (str_contains($formula, '#REF!') || str_contains((string) $val, '#REF!')) {
                    $issueFlags[] = "Col {$col}: #REF! link";
                }
                if (preg_match('/\[\d+\]/', $formula)) {
                    $issueFlags[] = "Col {$col}: broken external workbook link";
                }
            }

            $firstOpen = $this->parseExcelScalarTime($c['C'][0] ?? null);
            $firstClose = $this->parseExcelScalarTime($c['D'][0] ?? null);
            $secOpen = $this->parseExcelScalarTime($c['E'][0] ?? null);
            $secClose = $this->parseExcelScalarTime($c['F'][0] ?? null);

            if ($firstOpen !== null && $firstClose !== null && $firstOpen > $firstClose) {
                $issueFlags[] = "First half Open ({$firstOpen}) > Close ({$firstClose})";
            }
            if ($secOpen !== null && $secClose !== null && $secOpen > $secClose) {
                $issueFlags[] = "Second half Open ({$secOpen}) > Close ({$secClose})";
            }

            $shiftOpen = $firstOpen ?? $secOpen;
            $shiftClose = $secClose ?? $firstClose;

            $issueStr = $issueFlags !== [] ? implode('; ', array_unique($issueFlags)) : null;
            if ($issueStr !== null) {
                $anomalies[] = [
                    'type' => 'TIMING_SHEET_DEFECT',
                    'workbook' => $workbookLabel,
                    'row' => $rowIdx,
                    'emp_code' => $empCode,
                    'name' => $empName,
                    'detail' => $issueStr,
                ];
            }

            $entry = [
                'emp_code' => $empCode !== '' ? $empCode : null,
                'name' => $empName,
                'open' => $shiftOpen,
                'close' => $shiftClose,
                'issue' => $issueStr,
            ];

            if ($sheetHint !== '') {
                $bySheet[$sheetHint] = $entry;
            }
        }

        return ['by_sheet' => $bySheet];
    }

    /**
     * Anchor-based header detector supporting shifted columns (e.g., PB SKC shifted +1 right).
     *
     * @param  array<int, array{hidden: bool, cells: array<string, array{0: string, 1: string}>}>  $rows
     * @param  list<array<string, mixed>>  $anomalies
     * @return array{faculty_code: string, name: string, subject: string, status: string, col_shift: int}
     */
    private function parseFacultyHeader(string $sheetName, array $rows, string $workbookLabel, array &$anomalies): array
    {
        $colShift = 0;

        // Detect +1 column shift (SKC pattern: D3 empty, E3 has faculty code, E5 empty, F5 has Status)
        $r3 = $rows[3]['cells'] ?? [];
        $r5 = $rows[5]['cells'] ?? [];
        if (trim((string) ($r3['D'][0] ?? '')) === '' && trim((string) ($r3['E'][0] ?? '')) !== '') {
            $colShift = 1;
            $anomalies[] = [
                'type' => 'SHIFTED_COLUMN_SCHEMA',
                'workbook' => $workbookLabel,
                'sheet' => $sheetName,
                'detail' => 'Detected +1 right column shift (SKC schema drift) — imported via anchor detection.',
            ];
        }

        $colMap = fn (string $baseCol): string => chr(ord($baseCol) + $colShift);

        $code = trim((string) ($rows[3]['cells'][$colMap('D')][0] ?? ''));
        $name = trim((string) ($rows[5]['cells'][$colMap('B')][0] ?? ''));
        $deptRaw = trim((string) ($rows[2]['cells'][$colMap('F')][0] ?? ''));
        $statusRaw = trim((string) ($rows[5]['cells'][$colMap('E')][0] ?? ''));

        $subject = trim(str_ireplace('Department of', '', $deptRaw));
        $status = trim(preg_replace('/^Status\s*=?\s*/i', '', $statusRaw) ?? '');

        if ($status === '' && $code !== '') {
            $anomalies[] = [
                'type' => 'MISSING_STATUS_CELL',
                'workbook' => $workbookLabel,
                'sheet' => $sheetName,
                'detail' => "Faculty {$code} has blank E5 status cell.",
            ];
        } elseif ($statusRaw !== '' && ! str_contains($statusRaw, 'Present') && str_contains(strtoupper($statusRaw), 'PRESENT')) {
            $anomalies[] = [
                'type' => 'STATUS_CASE_DRIFT',
                'workbook' => $workbookLabel,
                'sheet' => $sheetName,
                'detail' => "Normalized casing anomaly: '{$statusRaw}'.",
            ];
        }

        return [
            'faculty_code' => $code,
            'name' => $name,
            'subject' => $subject,
            'status' => $status,
            'col_shift' => $colShift,
        ];
    }

    private function upsertFacultyIdentity(
        ?string $empCode,
        string $facultyCode,
        string $name,
        string $subject,
        Campus $homeCampus,
        bool $isBoardBatch,
        bool $isPartTime,
        ?string $shiftOpen,
        ?string $shiftClose,
    ): Faculty {
        $existing = null;
        if ($empCode !== null && $empCode !== '') {
            $existing = $this->facultyByEmpCache[$empCode]
                ?? Faculty::query()->where('emp_code', $empCode)->first();
        }
        if ($existing === null) {
            $existing = $this->facultyByCodeCache[$facultyCode]
                ?? Faculty::query()->where('faculty_code', $facultyCode)->first();
        }

        $isHod = in_array($facultyCode, self::HOD_EXCLUDED_CODES, true);
        $minNorm = self::SPECIAL_NORM_MINUTES[$facultyCode] ?? 480;
        $designation = match (true) {
            $isHod => 'HOD',
            $isBoardBatch => 'BOARD_BATCH',
            $isPartTime => 'PART_TIME',
            default => 'FACULTY',
        };

        $monitoringEnabled = ! $isBoardBatch && ! $isPartTime;
        $lowDutyAudit = ! $isBoardBatch && ! $isPartTime && ! $isHod;

        if ($existing !== null) {
            $variants = $existing->legacy_name_variants ?? [];
            if ($name !== '' && ! in_array($name, $variants, true)) {
                $variants[] = $name;
                $existing->legacy_name_variants = $variants;
            }
            if ($existing->emp_code === null && $empCode !== null && $empCode !== '') {
                $existing->emp_code = $empCode;
            }
            if ($existing->subject === '' && $subject !== '') {
                $existing->subject = $subject;
            }
            $existing->save();

            if ($existing->emp_code) {
                $this->facultyByEmpCache[$existing->emp_code] = $existing;
            }
            $this->facultyByCodeCache[$existing->faculty_code] = $existing;

            return $existing;
        }

        $faculty = Faculty::query()->create([
            'user_id' => null,
            'emp_code' => ($empCode !== null && $empCode !== '') ? $empCode : null,
            'faculty_code' => $facultyCode,
            'name' => $name !== '' ? $name : $facultyCode,
            'subject' => $subject !== '' ? $subject : null,
            'phone' => null,
            'email' => null,
            'home_campus_id' => $homeCampus->id,
            'designation' => $designation,
            'default_shift_start' => $shiftOpen ? $shiftOpen.':00' : null,
            'default_shift_end' => $shiftClose ? $shiftClose.':00' : null,
            'min_daily_duty_minutes' => $minNorm,
            'monitoring_enabled' => $monitoringEnabled,
            'include_in_low_duty_audit' => $lowDutyAudit,
            'is_hod_excluded' => $isHod,
            'legacy_name_variants' => $name !== '' ? [$name] : [],
        ]);

        if ($faculty->emp_code) {
            $this->facultyByEmpCache[$faculty->emp_code] = $faculty;
        }
        $this->facultyByCodeCache[$faculty->faculty_code] = $faculty;

        return $faculty;
    }

    /**
     * @param  array<int, array{hidden: bool, cells: array<string, array{0: string, 1: string}>}>  $rows
     * @param  list<array<string, mixed>>  $anomalies
     * @return array{tasks: int, ocs_slots: int}
     */
    private function parseFacultyScheduleRows(
        array $rows,
        int $shiftCol,
        Faculty $faculty,
        Campus $homeCampus,
        string $divisionStream,
        string $targetDate,
        int $targetWeekday,
        string $workbookLabel,
        array &$anomalies,
    ): array {
        $col = fn (string $baseCol): string => chr(ord($baseCol) + $shiftCol);

        $tasksCreated = 0;
        $ocsSlotsCreated = 0;
        $lastRawTime = '';
        $prevMinuteCursor = 300; // 05:00 AM earliest realistic chronological cursor
        $slotOrder = 1;

        ksort($rows);
        foreach ($rows as $rIdx => $rowInfo) {
            if ($rIdx < 7 || $rowInfo['hidden']) {
                continue;
            }

            $cells = $rowInfo['cells'];
            $rawTime = trim((string) ($cells[$col('B')][0] ?? ''));
            $rawTask = trim((string) ($cells[$col('C')][0] ?? ''));
            $rawCampus = trim((string) ($cells[$col('D')][0] ?? ''));
            $rawRoom = trim((string) ($cells[$col('E')][0] ?? ''));
            $rawDay = trim((string) ($cells[$col('F')][0] ?? ''));
            $rawBatch = trim((string) ($cells[$col('G')][0] ?? ''));

            if (preg_match('/Remarks\s+by\s+Faculty|For\s+Office\s+Use|Credit\s+Points|EZH\s+PiRC|Sign\.|Date$/i', $rawTime.' '.$rawTask)) {
                break;
            }

            // Inherit time from preceding row BEFORE weekday filtering (fixes alternating 1,2,3 / 4,5,6 blocks!)
            if ($rawTime !== '') {
                $lastRawTime = $rawTime;
            } else {
                $rawTime = $lastRawTime;
            }

            if ($rawTask === '' && $rawCampus === '' && $rawBatch === '') {
                continue;
            }

            // Lunch cells sometimes have "Lunch" in Col D when Col C is empty
            if ($rawTask === '' && stripos($rawCampus, 'Lunch') !== false) {
                $rawTask = $rawCampus;
            }

            $taskType = TaskType::fromLegacy($rawTask, $rawBatch, $rawRoom);

            if ($rawDay !== '' && ! $this->matchesWeekday($rawDay, $targetWeekday)) {
                continue;
            }

            $parsedRange = $this->parseTimeRange($rawTime, $prevMinuteCursor, $taskType);
            if ($parsedRange === null) {
                $anomalies[] = [
                    'type' => 'UNPARSEABLE_TIME_RANGE',
                    'workbook' => $workbookLabel,
                    'faculty_code' => $faculty->faculty_code,
                    'row' => $rIdx,
                    'raw_time' => $rawTime,
                    'raw_task' => $rawTask,
                ];

                continue;
            }

            [$startMin, $endMin] = $parsedRange;
            $prevMinuteCursor = $endMin;

            $startTimeStr = sprintf('%02d:%02d:00', intdiv($startMin, 60), $startMin % 60);
            $endTimeStr = sprintf('%02d:%02d:00', intdiv($endMin, 60), $endMin % 60);
            $duration = $endMin - $startMin;

            $loc = $this->resolveLocation($rawCampus, $rawRoom, $rawBatch, $homeCampus, $divisionStream, $taskType);
            $batchClean = trim(preg_replace('/\s+/', ' ', $rawBatch) ?? '');
            $shortClassLabel = $batchClean !== '' ? $this->inferShortClassLabel($batchClean, $loc['campus']->code, $divisionStream) : null;

            $batchModel = null;
            if ($taskType === TaskType::OFFLINE_CLASS && $batchClean !== '') {
                $batchModel = $this->upsertBatch($loc['campus'], $loc['ocs_division'], $batchClean, $shortClassLabel ?? $divisionStream);
            }

            // Credit campus rule: Video Recording credits execution campus ($loc['campus']), else scheduled campus
            $creditCampus = $taskType === TaskType::VIDEO_RECORDING
                ? $loc['campus']
                : $loc['campus'];

            $ocsSlot = null;
            if ($taskType->isOcsGridTask() && $loc['ocs_division'] !== null) {
                $ocsSlot = OcsSlot::query()->create([
                    'ocs_division_id' => $loc['ocs_division']->id,
                    'schedule_date' => $targetDate,
                    'weekday' => $targetWeekday,
                    'campus_id' => $loc['campus']->id,
                    'building_id' => $loc['building']->id,
                    'room_id' => $loc['room']?->id,
                    'batch_id' => $batchModel?->id,
                    'batch_display' => $batchClean !== '' ? $batchClean : $rawTask,
                    'short_class_label' => $shortClassLabel,
                    'faculty_id' => $faculty->id,
                    'subject' => $faculty->subject,
                    'task_type' => $taskType->value,
                    'execution_campus_id' => $loc['campus']->id,
                    'start_time' => $startTimeStr,
                    'end_time' => $endTimeStr,
                    'duration_minutes' => $duration,
                    'slot_order' => $slotOrder++,
                    'day_rule' => $rawDay !== '' ? $rawDay : 'Daily',
                    'status' => ScheduleStatus::PUBLISHED->value,
                    'published_at' => now(),
                    'source' => 'LEGACY_IMPORT',
                    'raw_task_label' => $rawTask,
                ]);
                $ocsSlotsCreated++;
            }

            FacultyDprTask::query()->create([
                'ocs_slot_id' => $ocsSlot?->id,
                'schedule_date' => $targetDate,
                'faculty_id' => $faculty->id,
                'campus_id' => $loc['campus']->id,
                'credit_campus_id' => $creditCampus->id,
                'building_id' => $loc['building']->id,
                'room_id' => $loc['room']?->id,
                'batch_display' => $batchClean !== '' ? $batchClean : ($rawTask ?: $taskType->label()),
                'short_class_label' => $shortClassLabel,
                'subject' => $faculty->subject,
                'task_type' => $taskType->value,
                'start_time' => $startTimeStr,
                'end_time' => $endTimeStr,
                'duration_minutes' => $duration,
                'day_rule' => $rawDay !== '' ? $rawDay : 'Daily',
                'status' => ScheduleStatus::PUBLISHED->value,
                'published_at' => now(),
                'publication_stage' => PublicationStage::FINAL_10PM->value,
                'source' => 'LEGACY_IMPORT',
                'raw_task_label' => $rawTask,
            ]);
            $tasksCreated++;
        }

        return ['tasks' => $tasksCreated, 'ocs_slots' => $ocsSlotsCreated];
    }

    private function parseExcelScalarTime(mixed $val): ?string
    {
        if ($val === null || $val === '') {
            return null;
        }
        $str = trim((string) $val);
        if (str_starts_with($str, '=') || str_contains($str, '#REF!')) {
            return null;
        }
        if (is_numeric($str)) {
            $num = (float) $str;
            if ($num >= 0 && $num < 1.5) {
                $mins = (int) round(fmod($num, 1.0) * 1440);

                return sprintf('%02d:%02d', intdiv($mins, 60) % 24, $mins % 60);
            }
        }
        if (preg_match('/^(\d{1,2})[.:](\d{2})\s*(AM|PM)?$/i', $str, $m)) {
            $h = (int) $m[1];
            $min = (int) $m[2];
            $ampm = strtoupper($m[3] ?? '');
            if ($ampm === 'PM' && $h < 12) {
                $h += 12;
            } elseif ($ampm === 'AM' && $h === 12) {
                $h = 0;
            }

            return sprintf('%02d:%02d', $h % 24, $min);
        }

        return null;
    }

    /**
     * Parses messy Indian school time strings & serial floats into chronological [startMin, endMin].
     * Handles typos like "9.40 - 10.30 PM" (meaning AM) and "11:30:12:15 PM" (colon separator).
     *
     * @return array{0: int, 1: int}|null
     */
    private function parseTimeRange(string $rawTime, int $prevEndMin, TaskType $taskType): ?array
    {
        $rawTime = trim(preg_replace('/\s+/', ' ', $rawTime) ?? '');
        if ($rawTime === '') {
            return null;
        }

        // Excel fractional timestamp (e.g. SR biometric row 0.479166 -> 11:30 instant milestone)
        if (is_numeric($rawTime)) {
            $mins = (int) round(fmod((float) $rawTime, 1.0) * 1440);

            return $taskType === TaskType::SELF_REPORTING
                ? [$mins, $mins]
                : [$mins, min(1439, $mins + 15)];
        }

        // Single milestone time like "7.55 AM" or "3.45 AM"
        if (preg_match('/^(\d{1,2})[._:]\s*(\d{2})\s*(AM|PM)?$/i', $rawTime, $m)) {
            $h = (int) $m[1];
            $min = (int) $m[2];
            $ampm = strtoupper($m[3] ?? '');
            $cand = $this->applyMeridiemHeuristic($h, $min, $ampm, $prevEndMin, $taskType);

            return $taskType === TaskType::SELF_REPORTING
                ? [$cand, $cand]
                : [$cand, min(1439, $cand + 15)];
        }

        // Handle "11:30:12:15 PM", "01_00-01:30 PM", "03.40 - 4. 30 PM"
        $normalized = preg_replace('/(\d{1,2}[._:]\d{2}):(\d{1,2}[._:]\d{2})/', '$1 - $2', $rawTime) ?? $rawTime;
        if (! preg_match('/(\d{1,2})[._:]\s*(\d{2})\s*(AM|PM)?\s*(?:-|to|–)\s*(\d{1,2})[._:]\s*(\d{2})\s*(AM|PM)?/i', $normalized, $m)) {
            return null;
        }

        $sH = (int) $m[1];
        $sM = (int) $m[2];
        $sAmPm = strtoupper($m[3] ?? '');
        $eH = (int) $m[4];
        $eM = (int) $m[5];
        $eAmPm = strtoupper($m[6] ?? '');

        if ($sAmPm === '' && $eAmPm !== '') {
            $sAmPm = ($sH > $eH && $sH <= 11 && $eAmPm === 'PM') ? 'AM' : $eAmPm;
        }

        $startMin = $this->applyMeridiemHeuristic($sH, $sM, $sAmPm, $prevEndMin, $taskType);
        $endMin = $this->applyMeridiemHeuristic($eH, $eM, $eAmPm, $startMin, $taskType);

        // Correct known Excel typos (e.g. ALP "9.40 - 10.30 PM" sitting between 09:30 AM and 11:20 AM)
        if ($endMin <= $startMin && $eAmPm === 'PM' && $sH >= 7 && $sH <= 11 && ($startMin - 720) >= 420) {
            $startMin -= 720;
            $endMin = $this->to12hMinutes($eH, $eM, false);
        }
        if ($endMin <= $startMin && $endMin + 720 <= 1380) {
            $endMin += 720;
        }
        // If someone wrote "9.40 - 10.30 PM" when start became 21:40 right after 09:30 and before 11:20
        if ($sAmPm === '' && $eAmPm === 'PM' && $sH >= 8 && $sH <= 11 && $eH >= 8 && $eH <= 11 && $startMin > $prevEndMin + 360) {
            $startMin -= 720;
            $endMin -= 720;
        }

        if ($endMin <= $startMin && $taskType !== TaskType::SELF_REPORTING) {
            return null;
        }

        return [$startMin, max($startMin, $endMin)];
    }

    private function applyMeridiemHeuristic(int $h, int $min, string $ampm, int $prevMin, TaskType $taskType): int
    {
        if ($ampm === 'PM') {
            $pm = $this->to12hMinutes($h, $min, true);
            $am = $this->to12hMinutes($h, $min, false);
            // Fix single-digit late morning typo like PB ALP "9.40 - 10.30 PM" right after 09:30 AM
            if ($h >= 8 && $h <= 11 && $prevMin >= 420 && $prevMin <= 690 && ($am + 15) >= $prevMin) {
                return $am;
            }

            return $pm;
        }

        if ($ampm === 'AM') {
            $am = $this->to12hMinutes($h, $min, false);
            $pm = $this->to12hMinutes($h, $min, true);
            // Fix PB JDP "3.45 AM" typo when followed by / within afternoon 3-7 PM block
            if ($taskType === TaskType::SELF_REPORTING && $h >= 1 && $h <= 5 && $prevMin <= 360) {
                return $am;
            }
            if ($h >= 1 && $h <= 5 && $prevMin >= 720) {
                return $pm;
            }

            return $am;
        }

        // Unmarked meridiem: typical coaching hours are 06:00 AM - 09:30 PM
        $am = $this->to12hMinutes($h, $min, false);
        $pm = $this->to12hMinutes($h, $min, true);
        if ($h >= 1 && $h <= 6) {
            return $pm;
        }
        if ($am >= $prevMin - 30) {
            return $am;
        }

        return ($pm > $am && $pm <= 1320) ? $pm : $am;
    }

    private function to12hMinutes(int $h, int $min, bool $isPm): int
    {
        if ($isPm && $h < 12) {
            $h += 12;
        } elseif (! $isPm && $h === 12) {
            $h = 0;
        }

        return $h * 60 + $min;
    }

    private function matchesWeekday(string $rawDay, int $targetWeekday): bool
    {
        $clean = strtoupper(trim($rawDay));
        if ($clean === '' || str_contains($clean, 'DAILY') || str_contains($clean, 'ALL')) {
            return true;
        }

        // Match individual weekday digits (e.g., "1,2,3", "123", "(2,3,5)")
        if (preg_match_all('/[1-7]/', $clean, $matches)) {
            return in_array((string) $targetWeekday, $matches[0], true);
        }

        $dayNames = [
            1 => 'MON',
            2 => 'TUE',
            3 => 'WED',
            4 => 'THU',
            5 => 'FRI',
            6 => 'SAT',
            7 => 'SUN',
        ];

        return str_contains($clean, $dayNames[$targetWeekday] ?? 'TUE');
    }

    /**
     * @return array{campus: Campus, building: Building, room: ?Room, ocs_division: ?OcsDivision}
     */
    private function resolveLocation(
        string $rawCampus,
        string $rawRoom,
        string $rawBatch,
        Campus $homeCampus,
        string $divisionStream,
        TaskType $taskType,
    ): array {
        $campTxt = strtoupper(trim(preg_replace('/\s+/', ' ', $rawCampus) ?? ''));
        $roomTxt = strtoupper(trim(preg_replace('/\s+/', ' ', $rawRoom) ?? ''));
        $batchUpper = strtoupper($rawBatch);
        $combined = $campTxt.' '.$roomTxt.' '.$batchUpper;

        // Detect cross-campus "OTHER" programs (Olympiad / Floreto / LV)
        if (str_contains($combined, 'OLYMPIAD') || str_contains($combined, 'FLORETO') || str_contains($combined, 'LV ') || str_contains($combined, 'IOQM')) {
            $campus = $this->campusCache['OTHER'];
            $building = $this->buildingCache['OTHER:OLYMPIAD'];
            $otherRoomNo = $roomTxt !== '' ? $roomTxt : 'OTHER-COMMON';
            $otherRoomType = in_array($otherRoomNo, ['LV PARC', 'LV PIRC', 'LV', 'FL', 'FLORETO', 'JRS', 'OLYMPIAD', 'PARC', 'PIRC', 'PB', 'OTHER-COMMON'], true)
                ? 'COMMON'
                : 'CLASSROOM';
            $room = $this->upsertRoom($campus, $building, $otherRoomNo, $otherRoomType);

            return ['campus' => $campus, 'building' => $building, 'room' => $room, 'ocs_division' => null];
        }

        // Explicit campus detection
        $campus = $homeCampus;
        if (str_contains($campTxt, 'PARC') || str_contains($campTxt, 'PALWAS') || str_contains($campTxt, 'PRIME') || str_contains($roomTxt, 'STUDIO')) {
            $campus = $this->campusCache['PARC'];
        } elseif (str_contains($campTxt, 'PIRC') || str_contains($campTxt, 'EZH') || str_contains($campTxt, 'WT')) {
            $campus = $this->campusCache['PIRC'];
        } elseif (str_contains($campTxt, 'PB') || str_contains($campTxt, 'BRAINY')) {
            $campus = $this->campusCache['PB'];
        } elseif (str_contains($campTxt, 'JPR') || str_contains($campTxt, 'CAMPUS-1') || str_contains($campTxt, 'CAMPUS-2')) {
            $campus = $this->campusCache['JPR'];
        }

        $bCode = 'COMMON';
        if ($campus->code === 'PARC') {
            if (str_contains($roomTxt, 'STUDIO') || $taskType === TaskType::VIDEO_RECORDING) {
                $bCode = 'STUDIO';
            } elseif (preg_match('/\bB-?4\b|BLOCK.?4/i', $combined)) {
                $bCode = 'B4';
            } elseif (preg_match('/\bB-?5\b|BLOCK.?5/i', $combined)) {
                $bCode = 'B5';
            } elseif (str_contains($combined, 'PRIME') || str_contains($roomTxt, 'NP') || str_contains($roomTxt, 'PRIME')) {
                $bCode = 'PRIME';
            } elseif (str_contains($combined, 'OLD') || str_contains($combined, 'SSM')) {
                $bCode = 'OLD_PCP';
            }
        } elseif ($campus->code === 'PIRC') {
            if ($roomTxt === 'AUX' || str_contains($combined, 'AUXILIARY') || str_contains($campTxt, 'WT')) {
                $bCode = str_contains($campTxt, 'WT') ? 'WT' : (str_contains($combined, 'EZH') ? 'EZH' : 'AUX');
            } elseif (str_contains($combined, 'EZH') || str_contains($roomTxt, 'EZ')) {
                $bCode = 'EZH';
            } elseif (str_contains($combined, 'WT')) {
                $bCode = 'WT';
            }
        } elseif ($campus->code === 'PB') {
            $bCode = $taskType->isOcsGridTask() ? 'PB_MAIN' : 'COMMON';
        } elseif ($campus->code === 'JPR') {
            if (str_contains($campTxt, 'CAMPUS-1') || str_contains($roomTxt, 'C1')) {
                $bCode = 'C1';
            } elseif (str_contains($campTxt, 'CAMPUS-2') || str_contains($roomTxt, 'C2')) {
                $bCode = 'C2';
            } elseif (str_contains($combined, 'PRE') || str_contains($combined, 'VIII') || str_contains($combined, 'IX') || str_contains($combined, 'X ')) {
                $bCode = 'PRE_FDN';
            } elseif ($taskType->isOcsGridTask()) {
                $bCode = $divisionStream === 'JEE' ? 'C1' : 'C2';
            }
        }

        $building = $this->buildingCache["{$campus->code}:{$bCode}"]
            ?? $this->buildingCache["{$campus->code}:COMMON"];

        $roomNo = $roomTxt !== '' && ! in_array($roomTxt, ['PARC', 'PIRC', 'PB', 'JPR', 'EZH PIRC', 'WT PIRC', 'CAMPUS-1', 'CAMPUS-2'], true)
            ? $roomTxt
            : 'COMMON';

        $roomType = match (true) {
            str_contains($roomNo, 'STUDIO') => 'STUDIO',
            in_array($roomNo, ['COMMON', 'PCP PRIME', 'OLD PCP', 'PB-5F', '5TH FLOOR', 'AUX', 'EZH', 'WT'], true) => 'COMMON',
            $taskType === TaskType::DOUBT_CLEARING => 'DOUBT_HALL',
            $taskType === TaskType::SMDP => 'SMTP',
            default => 'CLASSROOM',
        };

        $room = $this->upsertRoom($campus, $building, $roomNo, $roomType);

        // Map OCS division cleanly when class/recording belongs on one of the 7 master OCS grids
        $stream = str_contains($batchUpper, 'J-') || str_contains($batchUpper, 'JEE')
            ? 'JEE'
            : (str_contains($batchUpper, 'N-') || str_contains($batchUpper, 'NEET') ? 'NEET' : $divisionStream);

        $divCode = match ($campus->code) {
            'PARC' => $stream === 'JEE' ? 'PARC_JEE' : 'PARC_NEET',
            'PIRC' => $stream === 'JEE' ? 'PIRC_JEE' : 'PIRC_NEET',
            'PB' => 'PB_NEET',
            'JPR' => ($bCode === 'C1' || $stream === 'JEE') ? 'JPR_JEE' : 'JPR_NEET',
            default => null,
        };

        return [
            'campus' => $campus,
            'building' => $building,
            'room' => $room,
            'ocs_division' => $divCode ? ($this->divisionCache[$divCode] ?? null) : null,
        ];
    }

    private function upsertRoom(Campus $campus, Building $building, string $roomNo, string $roomType): Room
    {
        $cleanRoom = substr(trim($roomNo), 0, 48);
        $cacheKey = "{$campus->id}:{$building->id}:{$cleanRoom}";
        if (isset($this->roomCache[$cacheKey])) {
            return $this->roomCache[$cacheKey];
        }

        $floorInfo = RoomFloorResolver::resolve($building->code, $cleanRoom);

        $room = Room::query()->firstOrCreate(
            [
                'campus_id' => $campus->id,
                'building_id' => $building->id,
                'room_no' => $cleanRoom,
            ],
            [
                'room_type' => $roomType,
                'floor_number' => $floorInfo['floor_number'],
                'floor_label' => $floorInfo['floor_label'],
                'is_active' => true,
            ],
        );

        if ($room->floor_label === null || $room->floor_number === null) {
            $room->update([
                'floor_number' => $floorInfo['floor_number'],
                'floor_label' => $floorInfo['floor_label'],
            ]);
        }

        if ($roomType === 'COMMON' && $room->room_type !== 'COMMON') {
            $room->update(['room_type' => 'COMMON']);
        }

        $this->roomCache[$cacheKey] = $room;

        return $room;
    }

    private function upsertBatch(Campus $campus, ?OcsDivision $division, string $batchDisplay, string $shortClassLabel): Batch
    {
        $code = strtoupper(substr(preg_replace('/[^A-Za-z0-9\-]+/', '_', $batchDisplay) ?: 'BATCH', 0, 64));
        $cacheKey = "{$campus->id}:{$code}";
        if (isset($this->batchCache[$cacheKey])) {
            return $this->batchCache[$cacheKey];
        }

        $batch = Batch::query()->firstOrCreate(
            ['campus_id' => $campus->id, 'code' => $code],
            [
                'ocs_division_id' => $division?->id,
                'name' => substr($batchDisplay, 0, 128),
                'short_class_label' => substr($shortClassLabel, 0, 64),
                'is_active' => true,
            ],
        );

        $this->batchCache[$cacheKey] = $batch;

        return $batch;
    }

    private function inferShortClassLabel(string $batchDisplay, string $campusCode, string $stream): string
    {
        $u = strtoupper($batchDisplay);
        $isJee = $stream === 'JEE' || str_contains($u, 'J-') || str_contains($u, 'JEE') || str_contains($u, 'TITAN') || str_contains($u, 'ZENITH') || str_contains($u, 'APEX');

        if (str_contains($u, 'IGNITER') || str_contains($u, 'TITAN')) {
            return $isJee ? '11th JEE' : '11th NEET';
        }
        if (str_contains($u, 'EXPONENT') || str_contains($u, 'VENTURE') || str_contains($u, 'OPTIMUS') || str_contains($u, 'SPARTAN') || str_contains($u, '360') || str_contains($u, 'ZENITH') || str_contains($u, 'APEX')) {
            return $isJee ? '12th JEE' : '12th NEET';
        }
        if (str_contains($u, 'STRIKER') || str_contains($u, 'REVOLTER') || str_contains($u, 'VEN')) {
            return $isJee ? 'Target JEE' : 'Target NEET';
        }
        if (str_contains($u, 'VIII') || str_contains($u, '8TH')) {
            return '8th Pre-Fdn';
        }
        if (str_contains($u, 'IX') || str_contains($u, '9TH')) {
            return '9th Pre-Fdn';
        }
        if (str_contains($u, 'AUXILIARY')) {
            return "Aux {$stream}";
        }
        if (str_contains($u, 'RECORDING')) {
            return 'Online Rec';
        }

        return trim($campusCode.' '.$stream);
    }
}
