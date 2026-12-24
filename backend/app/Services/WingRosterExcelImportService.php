<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyCampusAssignment;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use App\Support\RoomFloorResolver;
use DOMDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Purely additive importer for Wing Faculty Load Report (FLR) & Floor/Building Incharge Excel workbooks.
 * Never deletes or truncates existing schedules, users, faculty, buildings, or attendance logs.
 */
final class WingRosterExcelImportService
{
    /**
     * Campus code -> [name, sort_order] aligned with institute wing directory.
     *
     * @var array<string, array{name: string, sort: int}>
     */
    private const array DEFAULT_CAMPUSES = [
        'PARC' => ['name' => 'Palwas Road Campus', 'sort' => 1],
        'PIRC' => ['name' => 'Piprali Road Campus', 'sort' => 2],
        'PB' => ['name' => 'PCP Brainy Campus', 'sort' => 3],
        'JPR' => ['name' => 'Jaipur Gopalpura Bypass', 'sort' => 4],
        'OTHER' => ['name' => 'Other Programs (Olympiad / Floreto / LV)', 'sort' => 5],
    ];

    /**
     * Additive import of Building Incharge & Floor Incharges from a workbook or CSV
     * (e.g. "pti floger incharge.xlsx" for PB or "pcp_jaipur_incharge.csv" for JPR).
     *
     * @return array{
     *     campus_code: string,
     *     building_code: string,
     *     building_total_floors: int,
     *     rows_processed: int,
     *     users_created: int,
     *     users_updated: int,
     *     building_incharges: int,
     *     floor_incharges: int,
     *     staff: list<array<string, mixed>>
     * }
     */
    public function importFloorAndBuildingIncharges(
        string $xlsxPath,
        string $campusCode = 'PB',
        ?string $buildingCode = 'PB_MAIN',
        ?string $defaultPassword = null,
    ): array {
        $campus = $this->ensureCampus(strtoupper(trim($campusCode)));
        $cleanDefaultBuilding = $buildingCode !== null && trim($buildingCode) !== ''
            ? strtoupper(trim($buildingCode))
            : null;
        $defaultBuilding = $cleanDefaultBuilding !== null
            ? $this->ensureBuilding($campus, $cleanDefaultBuilding)
            : null;
        $buildingsByCode = $defaultBuilding !== null
            ? [$defaultBuilding->code => $defaultBuilding]
            : [];

        $sheets = $this->readInchargeSheets($xlsxPath);
        $passwordHash = $this->makePasswordHash($defaultPassword);

        $parsedStaff = [];
        $maxFloorByBuildingCode = [];

        foreach ($sheets as $rows) {
            $colMap = [];
            foreach ($rows as $cells) {
                $joinedLower = strtolower(implode(' ', $cells));
                if ($colMap === [] && (str_contains($joinedLower, 'name') && (str_contains($joinedLower, 'designation') || str_contains($joinedLower, 'floor')))) {
                    foreach ($cells as $col => $val) {
                        $colMap[$col] = strtolower($this->cleanText($val));
                    }

                    continue;
                }
                if ($colMap === []) {
                    continue;
                }

                $nameRaw = $this->extractByHeader($cells, $colMap, ['name']);
                if ($nameRaw === '' || str_starts_with(strtolower($nameRaw), 'total')) {
                    continue;
                }

                $dutyRaw = $this->extractByHeader($cells, $colMap, ['floor', 'duty']);
                $designationRaw = $this->extractByHeader($cells, $colMap, ['designation']);
                $phone = $this->cleanPhone($this->extractByHeader($cells, $colMap, ['mob', 'phone']));
                $empCode = $this->cleanEmpCode($this->extractByHeader($cells, $colMap, ['emp', 'e code']));
                if ($designationRaw === '' && $empCode === null) {
                    continue;
                }

                $desigLower = strtolower($designationRaw);
                $isBuildingIncharge = str_contains($desigLower, 'building') || str_contains($desigLower, 'supervisor');
                $role = $isBuildingIncharge ? UserRole::BUILDING_INCHARGE : UserRole::FLOOR_INCHARGE;

                $rowBuildingCode = $this->resolveRowBuildingCode($dutyRaw, $designationRaw) ?? $cleanDefaultBuilding;
                $targetBuilding = null;
                if ($rowBuildingCode !== null) {
                    $buildingsByCode[$rowBuildingCode] ??= $this->ensureBuilding($campus, $rowBuildingCode);
                    $targetBuilding = $buildingsByCode[$rowBuildingCode];
                }

                $floorInfo = $this->resolveInchargeFloorAndDesignation($dutyRaw, $designationRaw, $isBuildingIncharge);
                if ($targetBuilding !== null && $floorInfo['floor_number'] !== null) {
                    $maxFloorByBuildingCode[$targetBuilding->code] = max(
                        $maxFloorByBuildingCode[$targetBuilding->code] ?? 0,
                        $floorInfo['floor_number'],
                    );
                }

                $parsedStaff[] = [
                    'name' => $this->formatPersonName($nameRaw),
                    'role' => $role,
                    'building' => $targetBuilding,
                    'assigned_floor' => $floorInfo['assigned_floor'],
                    'designation' => $floorInfo['designation'],
                    'department' => $isBuildingIncharge ? 'Building Oversight' : 'Floor Monitoring',
                    'phone' => $phone,
                    'emp_code' => $empCode,
                ];
            }
        }

        $created = 0;
        $updated = 0;
        $buildingIncharges = 0;
        $floorIncharges = 0;
        $staffSummary = [];

        DB::transaction(function () use (
            $buildingsByCode,
            $maxFloorByBuildingCode,
            $parsedStaff,
            $campus,
            $passwordHash,
            &$created,
            &$updated,
            &$buildingIncharges,
            &$floorIncharges,
            &$staffSummary,
        ): void {
            foreach ($buildingsByCode as $bCode => $bld) {
                $roomMax = (int) (Room::query()
                    ->where('building_id', $bld->id)
                    ->where('floor_number', '<', 90)
                    ->max('floor_number') ?? 0);
                $effectiveMax = max($maxFloorByBuildingCode[$bCode] ?? 0, $roomMax);
                if ($effectiveMax > 0) {
                    $this->expandBuildingFloorsAdditively($bld, $effectiveMax);
                }
            }

            foreach ($parsedStaff as $row) {
                /** @var Building|null $targetBuilding */
                $targetBuilding = $row['building'];
                $user = $this->findExistingStaffUser($row['emp_code'], $row['phone'], $row['name']);
                $isNew = $user === null;
                $preferredEmail = $this->buildStaffEmail($row['name'], $row['emp_code'], $campus->code, $user);

                if ($user === null) {
                    $user = new User([
                        'name' => $row['name'],
                        'email' => $preferredEmail,
                        'phone' => $row['phone'],
                        'password' => $passwordHash,
                        'department' => $row['department'],
                    ]);
                    $user->role = $row['role'];
                    $user->is_active = true;
                    $created++;
                } else {
                    $user->name = $row['name'];
                    if ($row['phone'] !== null) {
                        $user->phone = $row['phone'];
                    }
                    $user->department = $row['department'];
                    // Never downgrade an ADMIN_HEAD, ACADEMIC_HEAD, or PLATFORM_OWNER account.
                    if (! in_array($user->role, [UserRole::ADMIN_HEAD, UserRole::ACADEMIC_HEAD, UserRole::PLATFORM_OWNER], true)) {
                        $user->role = $row['role'];
                    }
                    $updated++;
                }

                $user->campus_id = $campus->id;
                $user->assigned_building_id = $targetBuilding?->id;
                $user->assigned_floor = $row['assigned_floor'];
                $user->visibility_mode = 'WING_SCOPED';
                $user->visible_campus_ids = [$campus->id];
                if ($row['emp_code'] !== null) {
                    $user->employee_code = $row['emp_code'];
                }
                $user->designation = $row['designation'];
                $user->is_active = true;
                $user->save();

                if ($targetBuilding !== null) {
                    $user->assignedBuildings()->syncWithoutDetaching([$targetBuilding->id]);
                }

                if ($row['role'] === UserRole::BUILDING_INCHARGE) {
                    $buildingIncharges++;
                } else {
                    $floorIncharges++;
                }

                $staffSummary[] = [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role->value,
                    'emp_code' => $user->employee_code,
                    'building_code' => $targetBuilding?->code,
                    'assigned_floor' => $user->assigned_floor,
                    'designation' => $user->designation,
                    'is_new' => $isNew,
                ];
            }
        });

        $reportedBuildingCode = $defaultBuilding?->code
            ?? ($buildingsByCode !== [] ? implode(', ', array_keys($buildingsByCode)) : 'ALL');
        $reportedTotalFloors = $defaultBuilding !== null
            ? (int) ($defaultBuilding->fresh()->total_floors ?? 0)
            : (int) collect($buildingsByCode)->max(fn (Building $b): int => (int) ($b->fresh()->total_floors ?? 0));

        return [
            'campus_code' => $campus->code,
            'building_code' => $reportedBuildingCode,
            'building_total_floors' => $reportedTotalFloors,
            'rows_processed' => count($parsedStaff),
            'users_created' => $created,
            'users_updated' => $updated,
            'building_incharges' => $buildingIncharges,
            'floor_incharges' => $floorIncharges,
            'staff' => $staffSummary,
        ];
    }

    /**
     * Additive import of wing-grouped faculty sheets from "FLR ALL CAMPUS.xlsx".
     * Aligns each imported teacher's wing assignments strictly to the FLR workbook without deleting users, faculty, buildings, or schedules.
     *
     * @return array{
     *     sheets_parsed: list<string>,
     *     rows_parsed: int,
     *     unique_teachers: int,
     *     faculty_created: int,
     *     faculty_updated: int,
     *     users_created: int,
     *     users_updated: int,
     *     assignments_upserted: int,
     *     by_wing: array<string, int>,
     *     disambiguated_codes: list<string>
     * }
     */
    public function importAllCampusFlrWorkbook(
        string $flrWorkbookPath,
        bool $includeHiddenSheets = false,
        ?string $defaultPassword = null,
        bool $syncExactWings = true,
    ): array {
        $campusesByCode = [];
        foreach (array_keys(self::DEFAULT_CAMPUSES) as $code) {
            $campusesByCode[$code] = $this->ensureCampus($code);
        }
        RoomType::ensureDefaults();

        $sheets = $this->readWorkbookSheets($flrWorkbookPath, ! $includeHiddenSheets);
        $consolidated = [];
        $sheetsParsed = [];
        $rowsParsed = 0;

        foreach ($sheets as $sheetName => $rows) {
            if (strcasecmp($sheetName, 'Sheet1') === 0) {
                continue;
            }
            $sheetMeta = $this->resolveSheetSubjectMeta($sheetName, $rows);
            if ($sheetMeta === null) {
                continue;
            }
            $sheetsParsed[] = $sheetName;

            $currentCampus = null;
            $colMap = [];

            foreach ($rows as $cells) {
                $joined = $this->cleanText(implode(' ', $cells));
                if ($joined === '') {
                    continue;
                }

                $detectedCampus = $this->detectWingCampusCode($joined);
                if ($detectedCampus !== null) {
                    $currentCampus = $detectedCampus;

                    continue;
                }

                if ($this->isHeaderRow($cells)) {
                    $colMap = [];
                    foreach ($cells as $col => $val) {
                        $colMap[$col] = strtolower($this->cleanText($val));
                    }

                    continue;
                }

                if ($currentCampus === null || $colMap === []) {
                    continue;
                }

                $nameRaw = $this->extractByHeader($cells, $colMap, ['faculty name', 'name']);
                if ($nameRaw === '' || stripos($nameRaw, 'total') !== false) {
                    continue;
                }

                $facultyCode = strtoupper($this->cleanText($this->extractByHeader($cells, $colMap, ['faculty code', 'code'])));
                if ($facultyCode === '' || $facultyCode === '-') {
                    continue;
                }

                $empCode = $this->cleanEmpCode($this->extractByHeader($cells, $colMap, ['employee code', 'emp']));
                $phone = $this->cleanPhone($this->extractByHeader($cells, $colMap, ['mobile', 'mob', 'phone']));
                $rowDivision = strtoupper($this->cleanText($this->extractByHeader($cells, $colMap, ['division'])));
                $subjectPart = $this->normalizeSubjectPart($this->extractByHeader($cells, $colMap, ['subject part', 'part']));

                $isOnLeave = (bool) preg_match('/\((?:on\s+)?leave\)/i', $nameRaw);
                $division = $rowDivision !== '' ? $rowDivision : $sheetMeta['default_division'];
                $personKey = $empCode !== null ? 'emp:'.strtoupper($empCode) : 'code:'.$facultyCode.'|'.$currentCampus;

                $rowsParsed++;

                if (! isset($consolidated[$personKey])) {
                    $consolidated[$personKey] = [
                        'name' => $this->formatPersonName($nameRaw),
                        'faculty_code' => $facultyCode,
                        'emp_code' => $empCode,
                        'phone' => $phone,
                        'department' => $sheetMeta['department'],
                        'base_subject' => $sheetMeta['base_subject'],
                        'parts' => [],
                        'primary_campus' => $currentCampus,
                        'wings' => [],
                    ];
                }

                if ($subjectPart !== '' && ! in_array($subjectPart, $consolidated[$personKey]['parts'], true)) {
                    $consolidated[$personKey]['parts'][] = $subjectPart;
                }
                if ($consolidated[$personKey]['phone'] === null && $phone !== null) {
                    $consolidated[$personKey]['phone'] = $phone;
                }

                $existingWingDiv = $consolidated[$personKey]['wings'][$currentCampus]['division'] ?? null;
                $mergedDiv = $this->mergeDivisionLabels($existingWingDiv, $division);
                $consolidated[$personKey]['wings'][$currentCampus] = [
                    'division' => $mergedDiv,
                    'source_status' => $isOnLeave ? 'ON_LEAVE' : 'PRESENT',
                ];
            }
        }

        $passwordHash = $this->makePasswordHash($defaultPassword);
        $facultyCreated = 0;
        $facultyUpdated = 0;
        $usersCreated = 0;
        $usersUpdated = 0;
        $assignmentsUpserted = 0;
        $byWing = array_fill_keys(array_keys($campusesByCode), 0);
        $disambiguatedCodes = [];

        DB::transaction(function () use (
            $consolidated,
            $campusesByCode,
            $passwordHash,
            $syncExactWings,
            &$facultyCreated,
            &$facultyUpdated,
            &$usersCreated,
            &$usersUpdated,
            &$assignmentsUpserted,
            &$byWing,
            &$disambiguatedCodes,
        ): void {
            foreach ($consolidated as $person) {
                $primaryCampusCode = $person['primary_campus'];
                $primaryCampus = $campusesByCode[$primaryCampusCode];

                $subject = $person['parts'] !== []
                    ? Str::limit($person['base_subject'].' ('.implode(' / ', $person['parts']).')', 64, '')
                    : $person['base_subject'];

                $faculty = $this->locateExistingFaculty($person['emp_code'], $person['faculty_code'], $person['name']);
                $effectiveCode = $person['faculty_code'];

                if ($faculty === null) {
                    $resolved = $this->resolveUniqueFacultyCode($effectiveCode, $primaryCampusCode, $person['emp_code']);
                    if ($resolved !== $effectiveCode) {
                        $disambiguatedCodes[] = "{$effectiveCode} -> {$resolved} ({$person['name']})";
                    }
                    $effectiveCode = $resolved;
                } else {
                    $effectiveCode = $faculty->faculty_code;
                }

                $user = $this->locateExistingFacultyUser($faculty, $person['emp_code'], $effectiveCode, $person['phone'], $person['name']);
                if ($user === null) {
                    $email = $this->buildUniqueFacultyEmail($effectiveCode, $person['emp_code'], $primaryCampusCode);
                    $user = new User([
                        'name' => $person['name'],
                        'email' => $email,
                        'phone' => $person['phone'],
                        'password' => $passwordHash,
                        'department' => $person['department'],
                    ]);
                    $user->role = UserRole::TEACHER;
                    $user->campus_id = $primaryCampus->id;
                    $user->employee_code = $person['emp_code'];
                    $user->designation = 'Faculty ('.$subject.')';
                    $user->is_active = true;
                    $user->save();
                    $usersCreated++;
                } else {
                    $isProtectedRole = $user->role !== UserRole::TEACHER;
                    if (! $isProtectedRole) {
                        $user->name = $person['name'];
                        $user->campus_id = $primaryCampus->id;
                        $user->designation = 'Faculty ('.$subject.')';
                    }
                    if ($person['phone'] !== null && (! $isProtectedRole || $user->phone === null)) {
                        $user->phone = $person['phone'];
                    }
                    if ($person['emp_code'] !== null && ($user->employee_code === null || ! $isProtectedRole)) {
                        $user->employee_code = $person['emp_code'];
                    }
                    $user->department = $person['department'];
                    $user->save();
                    $usersUpdated++;
                }

                $facultyPayload = [
                    'user_id' => $user->id,
                    'emp_code' => $person['emp_code'],
                    'faculty_code' => $effectiveCode,
                    'name' => $person['name'],
                    'subject' => $subject,
                    'department' => $person['department'],
                    'phone' => $person['phone'],
                    'email' => $user->email,
                    'home_campus_id' => $primaryCampus->id,
                    'visibility_mode' => $faculty !== null && $faculty->isGlobalVisibility() ? $faculty->visibility_mode : 'WING_SCOPED',
                    'designation' => ($faculty !== null && ! in_array(strtoupper((string) $faculty->designation), ['', 'FACULTY'], true))
                        ? $faculty->designation
                        : 'FACULTY',
                ];

                if ($faculty === null) {
                    $faculty = Faculty::query()->create($facultyPayload + [
                        'min_daily_duty_minutes' => 480,
                        'monitoring_enabled' => true,
                        'include_in_low_duty_audit' => true,
                        'is_hod_excluded' => false,
                    ]);
                    $facultyCreated++;
                } else {
                    $faculty->update($facultyPayload);
                    $facultyUpdated++;
                }

                $assignedCampusIds = [];
                foreach ($person['wings'] as $wingCode => $wingMeta) {
                    $wingCampus = $campusesByCode[$wingCode] ?? null;
                    if ($wingCampus === null) {
                        continue;
                    }
                    $isPrimary = $wingCode === $primaryCampusCode;
                    $this->upsertCampusAssignment(
                        $faculty,
                        $wingCampus->id,
                        $wingMeta['division'],
                        $isPrimary,
                        $wingMeta['source_status'],
                    );
                    $assignedCampusIds[] = $wingCampus->id;
                    $assignmentsUpserted++;
                    $byWing[$wingCode] = ($byWing[$wingCode] ?? 0) + 1;
                }

                if ($syncExactWings && $assignedCampusIds !== []) {
                    FacultyCampusAssignment::query()
                        ->where('faculty_id', $faculty->id)
                        ->whereNotIn('campus_id', $assignedCampusIds)
                        ->delete();
                }
            }
        });

        return [
            'sheets_parsed' => $sheetsParsed,
            'rows_parsed' => $rowsParsed,
            'unique_teachers' => count($consolidated),
            'faculty_created' => $facultyCreated,
            'faculty_updated' => $facultyUpdated,
            'users_created' => $usersCreated,
            'users_updated' => $usersUpdated,
            'assignments_upserted' => $assignmentsUpserted,
            'by_wing' => array_filter($byWing, static fn (int $count): bool => $count > 0),
            'disambiguated_codes' => $disambiguatedCodes,
        ];
    }

    private function upsertCampusAssignment(
        Faculty $faculty,
        int $campusId,
        string $division,
        bool $isPrimary,
        string $sourceStatus,
    ): void {
        $existing = FacultyCampusAssignment::query()
            ->where('faculty_id', $faculty->id)
            ->where('campus_id', $campusId)
            ->orderBy('id')
            ->first();

        if ($existing !== null) {
            $nextDiv = $existing->division === 'ALL' ? 'ALL' : $division;
            $existing->update([
                'division' => $nextDiv,
                'is_primary' => $isPrimary || (bool) $existing->is_primary,
                'source_status' => $sourceStatus,
            ]);

            return;
        }

        FacultyCampusAssignment::query()->create([
            'faculty_id' => $faculty->id,
            'campus_id' => $campusId,
            'division' => $division,
            'is_primary' => $isPrimary,
            'source_status' => $sourceStatus,
        ]);
    }

    private function locateExistingFaculty(?string $empCode, string $facultyCode, string $name): ?Faculty
    {
        if ($empCode !== null) {
            $byEmp = Faculty::query()->where('emp_code', $empCode)->first();
            if ($byEmp !== null) {
                return $byEmp;
            }
        }

        $byCode = Faculty::query()->where('faculty_code', $facultyCode)->first();
        if ($byCode === null) {
            return null;
        }

        // Only match by faculty_code when the stored emp_code matches or either is empty,
        // or when the human name clearly matches (prevents overwriting a different person sharing a short code).
        if ($empCode !== null && $byCode->emp_code !== null && strcasecmp($byCode->emp_code, $empCode) !== 0) {
            return $this->namesLookSame($byCode->name, $name) ? $byCode : null;
        }

        return $byCode;
    }

    private function resolveUniqueFacultyCode(string $rawCode, string $campusCode, ?string $empCode): string
    {
        $candidate = Str::limit($rawCode, 32, '');
        if (! Faculty::query()->where('faculty_code', $candidate)->exists()) {
            return $candidate;
        }

        $withCampus = Str::limit($rawCode.'_'.$campusCode, 32, '');
        if (! Faculty::query()->where('faculty_code', $withCampus)->exists()) {
            return $withCampus;
        }

        $suffix = $empCode !== null ? preg_replace('/[^A-Z0-9]+/i', '', $empCode) : Str::upper(Str::random(4));

        return Str::limit($rawCode.'_'.$suffix, 32, '');
    }

    private function locateExistingFacultyUser(
        ?Faculty $faculty,
        ?string $empCode,
        string $facultyCode,
        ?string $phone,
        string $name,
    ): ?User {
        if ($faculty?->user !== null) {
            return $faculty->user;
        }

        if ($empCode !== null) {
            $byEmp = User::query()->where('employee_code', $empCode)->first();
            if ($byEmp !== null) {
                return $byEmp;
            }
        }

        $preferredEmail = strtolower($facultyCode).'@pcp.edu';
        $byEmail = User::query()->where('email', $preferredEmail)->first();
        if ($byEmail !== null) {
            $empCompatible = $empCode === null
                || $byEmail->employee_code === null
                || strcasecmp((string) $byEmail->employee_code, $empCode) === 0;
            if ($this->namesLookSame($byEmail->name, $name) && $empCompatible) {
                return $byEmail;
            }
            if ($byEmail->role === UserRole::TEACHER && $empCompatible && ($byEmail->employee_code === null)) {
                return $byEmail;
            }
        }

        if ($phone !== null) {
            $byPhone = User::query()->where('phone', $phone)->first();
            if ($byPhone !== null && $this->namesLookSame($byPhone->name, $name)) {
                $empCompatible = $empCode === null
                    || $byPhone->employee_code === null
                    || strcasecmp((string) $byPhone->employee_code, $empCode) === 0;
                if ($empCompatible) {
                    return $byPhone;
                }
            }
        }

        return null;
    }

    private function buildUniqueFacultyEmail(string $facultyCode, ?string $empCode, string $campusCode): string
    {
        $base = strtolower(preg_replace('/[^a-z0-9_]+/i', '', $facultyCode) ?: 'faculty');
        $candidate = "{$base}@pcp.edu";
        if (! User::query()->where('email', $candidate)->exists()) {
            return $candidate;
        }

        $empPart = $empCode !== null ? strtolower(preg_replace('/[^a-z0-9]+/i', '', $empCode) ?: '') : '';
        if ($empPart !== '') {
            $withEmp = "{$base}.{$empPart}@pcp.edu";
            if (! User::query()->where('email', $withEmp)->exists()) {
                return $withEmp;
            }
        }

        $campusPart = strtolower($campusCode);
        $withCampus = "{$base}.{$campusPart}@pcp.edu";
        if (! User::query()->where('email', $withCampus)->exists()) {
            return $withCampus;
        }

        return $base.'.'.Str::lower(Str::random(5)).'@pcp.edu';
    }

    /**
     * @param  array<int, array<string, string>>  $rows
     * @return array{department: string, base_subject: string, default_division: string}|null
     */
    private function resolveSheetSubjectMeta(string $sheetName, array $rows): ?array
    {
        $upper = strtoupper(trim($sheetName));
        if (str_contains($upper, 'CHEM')) {
            return [
                'department' => 'Chemistry',
                'base_subject' => 'Chemistry',
                'default_division' => str_contains($upper, 'JEE') ? 'JEE' : (str_contains($upper, 'NEET') ? 'NEET' : 'ALL'),
            ];
        }
        if (str_contains($upper, 'PHYS')) {
            return [
                'department' => 'Physics',
                'base_subject' => 'Physics',
                'default_division' => str_contains($upper, 'JEE') ? 'JEE' : (str_contains($upper, 'NEET') ? 'NEET' : 'ALL'),
            ];
        }
        if (str_contains($upper, 'MATH')) {
            return [
                'department' => 'Mathematics',
                'base_subject' => 'Mathematics',
                'default_division' => 'ALL',
            ];
        }
        if (str_contains($upper, 'ZOO')) {
            return [
                'department' => 'Biology',
                'base_subject' => 'Zoology',
                'default_division' => 'ALL',
            ];
        }
        if (str_contains($upper, 'BOT')) {
            return [
                'department' => 'Biology',
                'base_subject' => 'Botany',
                'default_division' => 'ALL',
            ];
        }

        // Inspect top 5 rows for Department heading fallback.
        foreach (array_slice($rows, 0, 5) as $cells) {
            $line = strtoupper($this->cleanText(implode(' ', $cells)));
            if (str_contains($line, 'DEPARTMENT OF CHEMISTRY')) {
                return ['department' => 'Chemistry', 'base_subject' => 'Chemistry', 'default_division' => 'ALL'];
            }
            if (str_contains($line, 'DEPARTMENT OF PHYSICS')) {
                return ['department' => 'Physics', 'base_subject' => 'Physics', 'default_division' => 'ALL'];
            }
            if (str_contains($line, 'DEPARTMENT OF MATHEMATICS')) {
                return ['department' => 'Mathematics', 'base_subject' => 'Mathematics', 'default_division' => 'ALL'];
            }
            if (str_contains($line, 'ZOOLOGY')) {
                return ['department' => 'Biology', 'base_subject' => 'Zoology', 'default_division' => 'ALL'];
            }
            if (str_contains($line, 'BOTANY')) {
                return ['department' => 'Biology', 'base_subject' => 'Botany', 'default_division' => 'ALL'];
            }
        }

        return null;
    }

    private function detectWingCampusCode(string $bannerText): ?string
    {
        if (preg_match('/\(\s*PiRC\s*\)|Piprali\s+Road/i', $bannerText)) {
            return 'PIRC';
        }
        if (preg_match('/\(\s*PaRC\s*\)|Palwas\s+Road/i', $bannerText)) {
            return 'PARC';
        }
        if (preg_match('/\(\s*PB\s*\)|Brainy\s+Campus/i', $bannerText)) {
            return 'PB';
        }
        if (preg_match('/\(\s*JPR\s*\)|Jaipur\s+Campus/i', $bannerText)) {
            return 'JPR';
        }

        return null;
    }

    /**
     * @param  array<string, string>  $cells
     */
    private function isHeaderRow(array $cells): bool
    {
        $joined = strtolower(implode(' ', $cells));

        return str_contains($joined, 'faculty name') && str_contains($joined, 'faculty code');
    }

    /**
     * @param  array<string, string>  $cells
     * @param  array<string, string>  $colMap
     * @param  list<string>  $needles
     */
    private function extractByHeader(array $cells, array $colMap, array $needles): string
    {
        foreach ($needles as $needle) {
            foreach ($colMap as $col => $headerName) {
                if (str_contains($headerName, $needle)) {
                    return $this->cleanText($cells[$col] ?? '');
                }
            }
        }

        return '';
    }

    /**
     * @return array{floor_number: int|null, assigned_floor: string|null, designation: string}
     */
    private function resolveInchargeFloorAndDesignation(string $dutyRaw, string $designationRaw, bool $isBuildingIncharge): array
    {
        $cleanDuty = $this->cleanText($dutyRaw);
        $cleanDesig = $this->cleanText($designationRaw);

        if ($isBuildingIncharge) {
            $suffix = $cleanDuty !== '' ? " ({$cleanDuty})" : '';

            return [
                'floor_number' => null,
                'assigned_floor' => null,
                'designation' => ($cleanDesig !== '' ? $cleanDesig : 'Building Incharge').$suffix,
            ];
        }

        if (preg_match('/\b(\d{1,2})\b/', $cleanDuty, $m)) {
            $floorNo = (int) $m[1];
            $floorLabel = RoomFloorResolver::ordinalFloorLabel($floorNo);
            $hasExtraDuty = str_contains(strtolower($cleanDuty), 'cctv');

            return [
                'floor_number' => $floorNo,
                'assigned_floor' => $floorLabel,
                'designation' => $hasExtraDuty
                    ? ($cleanDesig !== '' ? "{$cleanDesig} ({$floorLabel} / CCTV Room)" : "P.T.I. ({$floorLabel} / CCTV Room)")
                    : ($cleanDesig !== '' ? $cleanDesig : 'P.T.I.'),
            ];
        }

        return [
            'floor_number' => null,
            'assigned_floor' => $cleanDuty !== '' ? Str::limit($cleanDuty, 32, '') : null,
            'designation' => $cleanDesig !== '' ? $cleanDesig : 'P.T.I.',
        ];
    }

    private function resolveRowBuildingCode(string $dutyRaw, string $designationRaw): ?string
    {
        $combined = $dutyRaw.' '.$designationRaw;
        if (preg_match('/\bcampus[\s\-]*1\b|\bc[\-\s]?1\b/i', $combined)) {
            return 'C1';
        }
        if (preg_match('/\bcampus[\s\-]*2\b|\bc[\-\s]?2\b/i', $combined)) {
            return 'C2';
        }
        if (preg_match('/\bpre[\s\-]*(?:fdn|foundation)\b/i', $combined)) {
            return 'PRE_FDN';
        }

        return null;
    }

    private function expandBuildingFloorsAdditively(Building $building, int $minFloors): void
    {
        $targetFloors = max((int) ($building->total_floors ?? 0), $minFloors);
        $generatedLabels = RoomFloorResolver::buildFloorLabels($targetFloors, true, false);
        $existingLabels = is_array($building->floor_labels) ? $building->floor_labels : [];

        $merged = [];
        foreach (array_merge($generatedLabels, $existingLabels) as $lbl) {
            $clean = trim((string) $lbl);
            if ($clean !== '' && ! in_array($clean, $merged, true)) {
                $merged[] = $clean;
            }
        }

        $building->update([
            'total_floors' => $targetFloors,
            'floor_labels' => $merged,
        ]);
    }

    private function findExistingStaffUser(?string $empCode, ?string $phone, string $name): ?User
    {
        if ($empCode !== null) {
            $byEmp = User::query()->where('employee_code', $empCode)->first();
            if ($byEmp !== null) {
                return $byEmp;
            }
        }

        if ($phone !== null) {
            $byPhone = User::query()->where('phone', $phone)->first();
            if ($byPhone !== null && $this->namesLookSame($byPhone->name, $name)) {
                $empCompatible = $empCode === null
                    || $byPhone->employee_code === null
                    || strcasecmp((string) $byPhone->employee_code, $empCode) === 0;
                if ($empCompatible) {
                    return $byPhone;
                }
            }
        }

        $slug = Str::slug($name, '.');
        if ($slug !== '') {
            $bySlugEmail = User::query()->where('email', "{$slug}@pcp.edu")->first();
            if ($bySlugEmail !== null && $this->namesLookSame($bySlugEmail->name, $name)) {
                return $bySlugEmail;
            }
        }

        return null;
    }

    private function buildStaffEmail(string $name, ?string $empCode, string $campusCode, ?User $existingUser): string
    {
        if ($existingUser !== null && trim((string) $existingUser->email) !== '') {
            return $existingUser->email;
        }

        $slug = Str::slug($name, '.') ?: 'incharge';
        $empSuffix = $empCode !== null ? '.'.strtolower(preg_replace('/[^a-z0-9]+/i', '', $empCode) ?: '') : '';
        $candidate = "{$slug}{$empSuffix}@pcp.edu";
        if (! User::query()->where('email', $candidate)->exists()) {
            return $candidate;
        }

        return "{$slug}.".strtolower($campusCode).'.'.Str::lower(Str::random(4)).'@pcp.edu';
    }

    private function ensureCampus(string $code): Campus
    {
        $meta = self::DEFAULT_CAMPUSES[$code] ?? ['name' => $code, 'sort' => 99];

        return Campus::query()->firstOrCreate(
            ['code' => $code],
            ['name' => $meta['name'], 'sort_order' => $meta['sort']],
        );
    }

    private function ensureBuilding(Campus $campus, string $buildingCode): Building
    {
        return Building::query()->firstOrCreate(
            ['campus_id' => $campus->id, 'code' => $buildingCode],
            ['name' => "{$campus->code} {$buildingCode}", 'stream' => 'ALL', 'sort_order' => 1, 'is_active' => true],
        );
    }

    private function makePasswordHash(?string $overridePassword): string
    {
        $raw = trim((string) ($overridePassword ?? ''));
        if ($raw === '') {
            $raw = trim((string) config('services.importer.default_password', ''));
        }
        if ($raw === '') {
            $raw = Str::password(24);
        }

        return Hash::make($raw);
    }

    private function normalizeSubjectPart(string $raw): string
    {
        $clean = $this->cleanText($raw);
        if ($clean === '' || $clean === '-') {
            return '';
        }

        return preg_replace('/\bOraganic\b/i', 'Organic', $clean) ?? $clean;
    }

    private function mergeDivisionLabels(?string $existing, string $incoming): string
    {
        $inc = strtoupper(trim($incoming)) ?: 'ALL';
        if ($existing === null || $existing === '') {
            return $inc;
        }
        if ($existing === $inc) {
            return $existing;
        }

        return 'ALL';
    }

    private function namesLookSame(string $a, string $b): bool
    {
        $norm = static function (string $value): string {
            $stripped = preg_replace('/\([^)]*\)/', ' ', $value) ?? $value;
            $stripped = preg_replace('/^(mr|mrs|ms|dr)\.?\s+/i', '', trim($stripped)) ?? $stripped;

            return strtolower((string) preg_replace('/[^a-z0-9]+/i', '', $stripped));
        };

        $na = $norm($a);
        $nb = $norm($b);
        if ($na === '' || $nb === '') {
            return false;
        }
        if ($na === $nb || str_contains($na, $nb) || str_contains($nb, $na)) {
            return true;
        }

        similar_text($na, $nb, $percent);

        return $percent >= 78.0;
    }

    private function formatPersonName(string $raw): string
    {
        $clean = $this->cleanText($raw);
        $clean = preg_replace('/\b(Mr|Mrs|Ms|Dr)\s*\.\s*/i', '$1. ', $clean) ?? $clean;
        $clean = preg_replace('/^([A-Za-z]+)\.([^\s])/', '$1. $2', $clean) ?? $clean;
        $clean = trim((string) preg_replace('/\s+/', ' ', $clean));

        $parts = explode(' ', $clean);
        foreach ($parts as $i => $token) {
            // Normalize words that are entirely UPPERCASE (length >= 3) or entirely lowercase (length >= 4), keeping initials/tags intact.
            if (preg_match('/^[A-Z]{3,}$/', $token) || preg_match('/^[a-z]{4,}$/', $token)) {
                $parts[$i] = ucfirst(strtolower($token));
            }
        }

        return implode(' ', $parts);
    }

    private function cleanPhone(string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if ($digits === '') {
            return null;
        }
        if (strlen($digits) > 10 && str_starts_with($digits, '91')) {
            $digits = substr($digits, -10);
        }

        return Str::limit($digits, 24, '');
    }

    private function cleanEmpCode(string $raw): ?string
    {
        $clean = $this->cleanText($raw);
        if ($clean === '' || $clean === '-' || $clean === '--') {
            return null;
        }

        return Str::limit($clean, 32, '');
    }

    private function cleanText(?string $raw): string
    {
        if ($raw === null) {
            return '';
        }
        // Remove zero-width & directional markers (e.g., LRM U+200E, BOM U+FEFF) and NBSP.
        $stripped = preg_replace('/[\x{200B}-\x{200F}\x{FEFF}\x{00A0}]+/u', ' ', $raw) ?? $raw;

        return trim((string) preg_replace('/\s+/u', ' ', $stripped));
    }

    /**
     * Read either CSV or XLSX incharge sheet rows using lettered columns ('A', 'B', ...).
     *
     * @return array<string, array<int, array<string, string>>>
     */
    private function readInchargeSheets(string $path): array
    {
        if (strtolower((string) pathinfo($path, PATHINFO_EXTENSION)) === 'csv') {
            if (! is_file($path)) {
                throw new \InvalidArgumentException("CSV file not found: {$path}");
            }
            $handle = fopen($path, 'rb');
            if ($handle === false) {
                throw new \RuntimeException("Unable to open CSV file: {$path}");
            }

            try {
                $rows = [];
                $rowNum = 0;
                while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                    $rowNum++;
                    $cells = [];
                    foreach ($row as $idx => $val) {
                        $clean = $this->cleanText((string) $val);
                        if ($clean === '') {
                            continue;
                        }
                        $col = '';
                        $n = ((int) $idx) + 1;
                        while ($n > 0) {
                            $rem = ($n - 1) % 26;
                            $col = chr(65 + $rem).$col;
                            $n = intdiv($n - 1, 26);
                        }
                        $cells[$col] = $clean;
                    }
                    if ($cells !== []) {
                        $rows[$rowNum] = $cells;
                    }
                }

                return ['CSV' => $rows];
            } finally {
                fclose($handle);
            }
        }

        return $this->readWorkbookSheets($path, false);
    }

    /**
     * Memory-safe XLSX reader using ZipArchive + DOMDocument so workbooks with multi-MB embedded images never OOM PHP.
     *
     * @return array<string, array<int, array<string, string>>>
     */
    private function readWorkbookSheets(string $path, bool $visibleOnly): array
    {
        if (! is_file($path)) {
            throw new \InvalidArgumentException("Workbook file not found: {$path}");
        }

        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new \RuntimeException("Unable to open XLSX archive: {$path}");
        }

        try {
            $maxEntries = 500;
            $maxXmlBytes = 50 * 1024 * 1024;
            $maxTotalUncompressed = 100 * 1024 * 1024;
            $archiveBytes = max(1, (int) (@filesize($path) ?: 1));
            if ($zip->numFiles > $maxEntries) {
                throw new \RuntimeException('XLSX archive exceeds maximum allowed entry count (500).');
            }
            $totalUncompressed = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entryStat = $zip->statIndex($i);
                if (is_array($entryStat)) {
                    $totalUncompressed += max(0, (int) ($entryStat['size'] ?? 0));
                    if ($totalUncompressed > $maxTotalUncompressed) {
                        throw new \RuntimeException('XLSX archive uncompressed size exceeds 100 MB safety limit.');
                    }
                }
            }
            if ($archiveBytes > 1024 && $totalUncompressed > ($archiveBytes * 100)) {
                throw new \RuntimeException('XLSX archive rejected due to excessive compression ratio.');
            }

            $readSafeXml = static function (ZipArchive $archive, string $entryName) use ($maxXmlBytes): ?string {
                $stat = $archive->statName($entryName);
                if ($stat === false || ($stat['size'] ?? 0) > $maxXmlBytes) {
                    return null;
                }
                $raw = $archive->getFromName($entryName);
                if (! is_string($raw) || trim($raw) === '' || preg_match('/<!\s*(DOCTYPE|ENTITY)\b/i', $raw) === 1) {
                    return null;
                }

                return $raw;
            };

            $strings = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                $sstRaw = $readSafeXml($zip, 'xl/sharedStrings.xml');
                if ($sstRaw !== null) {
                    $domStrings = new DOMDocument;
                    if (@$domStrings->loadXML($sstRaw, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                        foreach ($domStrings->getElementsByTagName('si') as $si) {
                            $text = '';
                            foreach ($si->getElementsByTagName('t') as $t) {
                                $text .= $t->nodeValue;
                            }
                            $strings[] = $text;
                        }
                    }
                }
            }

            $wbRaw = $readSafeXml($zip, 'xl/workbook.xml');
            $relsRaw = $readSafeXml($zip, 'xl/_rels/workbook.xml.rels');
            if ($wbRaw === null || $relsRaw === null) {
                throw new \RuntimeException('Invalid or incomplete XLSX workbook XML structure.');
            }

            $domWb = new DOMDocument;
            $domRels = new DOMDocument;
            if (! @$domWb->loadXML($wbRaw, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)
                || ! @$domRels->loadXML($relsRaw, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new \RuntimeException('Unable to parse XLSX workbook metadata XML.');
            }

            $relMap = [];
            foreach ($domRels->getElementsByTagName('Relationship') as $rel) {
                $relMap[$rel->getAttribute('Id')] = $rel->getAttribute('Target');
            }

            $sheetsOut = [];
            foreach ($domWb->getElementsByTagName('sheet') as $sh) {
                $name = $sh->getAttribute('name');
                $state = $sh->getAttribute('state') ?: 'visible';
                if ($visibleOnly && $state !== 'visible') {
                    continue;
                }

                $rid = $sh->getAttribute('r:id');
                $target = ltrim($relMap[$rid] ?? '', '/');
                if ($target === '') {
                    continue;
                }
                if (! str_starts_with($target, 'xl/')) {
                    $target = 'xl/'.$target;
                }

                $rawXml = $readSafeXml($zip, $target);
                if ($rawXml === null) {
                    continue;
                }

                $domSheet = new DOMDocument;
                if (! @$domSheet->loadXML($rawXml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                    continue;
                }

                $rows = [];
                foreach ($domSheet->getElementsByTagName('row') as $rowNode) {
                    $rNum = (int) $rowNode->getAttribute('r');
                    $rowCells = [];
                    foreach ($rowNode->getElementsByTagName('c') as $cellNode) {
                        $ref = $cellNode->getAttribute('r');
                        $col = (string) preg_replace('/\d+/', '', $ref);
                        $type = $cellNode->getAttribute('t');
                        $vNode = $cellNode->getElementsByTagName('v')->item(0);
                        $v = $vNode ? $vNode->nodeValue : '';
                        if ($type === 's' && $v !== '') {
                            $v = $strings[(int) $v] ?? $v;
                        } elseif ($type === 'inlineStr') {
                            $isNode = $cellNode->getElementsByTagName('t')->item(0);
                            $v = $isNode ? $isNode->nodeValue : $v;
                        }
                        $clean = $this->cleanText($v);
                        if ($clean !== '') {
                            $rowCells[$col] = $clean;
                        }
                    }
                    if ($rowCells !== []) {
                        $rows[$rNum] = $rowCells;
                    }
                }
                $sheetsOut[$name] = $rows;
            }

            return $sheetsOut;
        } finally {
            $zip->close();
        }
    }
}
