<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyCampusAssignment;
use App\Models\OperationalPolicy;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use App\SupportDesk\Services\SupportDeskService;
use DOMDocument;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

final class ResetKeepTopologyImportBrainyCommand extends Command
{
    protected $signature = 'app:reset-keep-topology-import-brainy
        {--file= : Path to FLR Brainy teache data.xlsx}
        {--force : Execute the reset and Brainy faculty import}';

    protected $description = 'Preserve campuses, divisions, buildings, rooms, batches, room types, policy & core Super Admins; wipe schedules/logs/old teachers and import Brainy (PB) faculty from Excel.';

    public function handle(SupportDeskService $supportDesk): int
    {
        if (! $this->option('force')) {
            $this->error('Aborted: pass --force to execute this command.');

            return self::FAILURE;
        }

        $file = trim((string) $this->option('file'));
        if ($file === '' || ! is_file($file)) {
            $this->error("Excel file not found: '{$file}'");

            return self::FAILURE;
        }

        $pbCampus = Campus::query()->where('code', 'PB')->first();
        if ($pbCampus === null) {
            $this->error('Brainy Campus (PB) does not exist in campuses table. Restore topology first.');

            return self::FAILURE;
        }

        $otherCampus = Campus::query()->where('code', 'OTHER')->first();
        $jprCampus = Campus::query()->where('code', 'JPR')->first();

        $parsedFaculty = $this->parseBrainyWorkbook($file);
        if ($parsedFaculty === []) {
            $this->error('No faculty rows were parsed from workbook.');

            return self::FAILURE;
        }

        $keptUserIds = User::query()
            ->with('faculty:id,user_id')
            ->get()
            ->filter(function (User $u): bool {
                $emailLower = strtolower(trim((string) $u->email));
                if ($u->role === UserRole::PLATFORM_OWNER || in_array($emailLower, ['rkr@pcp.edu', 'pandey@pcp.edu'], true)) {
                    return true;
                }

                return $u->faculty === null && ($u->is_super_admin || $u->role === UserRole::ADMIN_HEAD);
            })
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $tablesToTruncate = [
            'audit_trails',
            'notification_logs',
            'push_subscriptions',
            'personal_access_tokens',
            'password_reset_tokens',
            'support_tickets',
            'floor_missed_escalations',
            'floor_incharge_warnings',
            'teacher_punctuality_flags',
            'teacher_notices',
            'punctuality_objections',
            'eod_teaching_logs',
            'teacher_daily_eod_reports',
            'monitoring_logs',
            'office_compliance_scores',
            'faculty_dpr_tasks',
            'ocs_slots',
            'schedule_publications',
            'import_runs',
            'faculty_campus_assignments',
            'user_building_assignments',
            'faculty',
            'sessions',
            'jobs',
            'job_batches',
            'failed_jobs',
        ];

        Schema::disableForeignKeyConstraints();

        try {
            if ($keptUserIds !== []) {
                User::query()->whereNotIn('id', $keptUserIds)->delete();
            } else {
                User::query()->delete();
            }

            User::query()->update([
                'campus_id' => null,
                'assigned_building_id' => null,
                'assigned_floor' => null,
            ]);

            foreach ($tablesToTruncate as $table) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->truncate();
                }
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        RoomType::ensureDefaults();
        if (Schema::hasTable('rooms')) {
            Room::query()->where('room_type', 'SMDP')->update(['room_type' => 'SMTP']);
        }
        OperationalPolicy::current();
        $supportDesk->ensureOwnerAccount();

        $rawPassword = trim((string) config('services.importer.default_password', ''));
        $passwordHash = Hash::make($rawPassword !== '' ? $rawPassword : Str::password(24));

        $imported = [];
        DB::transaction(function () use (
            $parsedFaculty,
            $pbCampus,
            $otherCampus,
            $jprCampus,
            $passwordHash,
            &$imported
        ): void {
            foreach ($parsedFaculty as $row) {
                $baseEmail = strtolower($row['faculty_code']).'@pcp.edu';
                $email = User::query()->where('email', $baseEmail)->exists()
                    ? strtolower($row['faculty_code'].'.'.($row['emp_code'] ?: 'pb')).'@pcp.edu'
                    : $baseEmail;

                $user = new User([
                    'name' => $row['name'],
                    'email' => $email,
                    'phone' => $row['phone'],
                    'password' => $passwordHash,
                    'department' => $row['department'],
                ]);
                $user->role = UserRole::TEACHER;
                $user->campus_id = $pbCampus->id;
                $user->employee_code = $row['emp_code'];
                $user->designation = 'FACULTY';
                $user->is_active = true;
                $user->is_super_admin = false;
                $user->save();

                $faculty = Faculty::query()->create([
                    'user_id' => $user->id,
                    'emp_code' => $row['emp_code'],
                    'faculty_code' => $row['faculty_code'],
                    'name' => $row['name'],
                    'subject' => $row['department'],
                    'department' => $row['department'],
                    'phone' => $row['phone'],
                    'email' => $email,
                    'home_campus_id' => $pbCampus->id,
                    'designation' => 'FACULTY',
                    'visibility_mode' => 'WING_SCOPED',
                    'min_daily_duty_minutes' => 480,
                    'monitoring_enabled' => true,
                    'include_in_low_duty_audit' => true,
                    'is_hod_excluded' => false,
                    'legacy_name_variants' => [$row['name']],
                ]);

                $assignedCampusIds = [$pbCampus->id];
                $tag = strtoupper($row['campus_tag']);
                if ($otherCampus !== null && (str_contains($tag, 'FL') || str_contains($tag, 'FLORETO'))) {
                    $assignedCampusIds[] = $otherCampus->id;
                }
                if ($jprCampus !== null && (str_contains($tag, 'PRE') || str_contains($tag, 'FDN') || str_contains($tag, 'JRS'))) {
                    $assignedCampusIds[] = $jprCampus->id;
                }
                $assignedCampusIds = array_values(array_unique($assignedCampusIds));

                foreach ($assignedCampusIds as $cid) {
                    FacultyCampusAssignment::query()->create([
                        'faculty_id' => $faculty->id,
                        'campus_id' => $cid,
                        'division' => 'ALL',
                        'is_primary' => $cid === $pbCampus->id,
                    ]);
                }

                $imported[] = [
                    'code' => $faculty->faculty_code,
                    'name' => $faculty->name,
                    'department' => $faculty->department,
                    'email' => $user->email,
                    'campus_ids' => $assignedCampusIds,
                ];
            }
        });

        $summary = [
            'preserved_topology' => [
                'campuses' => DB::table('campuses')->count(),
                'ocs_divisions' => DB::table('ocs_divisions')->count(),
                'buildings' => DB::table('buildings')->count(),
                'rooms' => DB::table('rooms')->count(),
                'batches' => DB::table('batches')->count(),
                'room_types' => DB::table('room_types')->count(),
                'operational_policies' => DB::table('operational_policies')->count(),
            ],
            'cleared_operational' => [
                'ocs_slots' => DB::table('ocs_slots')->count(),
                'faculty_dpr_tasks' => DB::table('faculty_dpr_tasks')->count(),
                'monitoring_logs' => DB::table('monitoring_logs')->count(),
            ],
            'kept_admins_count' => count($keptUserIds),
            'brainy_faculty_imported' => count($imported),
            'multi_wing_brainy' => array_values(array_filter(
                $imported,
                static fn (array $r): bool => count($r['campus_ids']) > 1,
            )),
        ];

        $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }

    /**
     * @return list<array{faculty_code: string, emp_code: ?string, name: string, department: string, phone: ?string, campus_tag: string}>
     */
    private function parseBrainyWorkbook(string $filePath): array
    {
        $zip = new ZipArchive;
        if ($zip->open($filePath) !== true) {
            throw new RuntimeException("Unable to open Excel workbook: {$filePath}");
        }

        try {
            $strings = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                $dom = new DOMDocument;
                $dom->loadXML((string) $zip->getFromName('xl/sharedStrings.xml'));
                foreach ($dom->getElementsByTagName('si') as $si) {
                    $text = '';
                    foreach ($si->getElementsByTagName('t') as $t) {
                        $text .= $t->nodeValue;
                    }
                    $strings[] = $text;
                }
            }

            $domWb = new DOMDocument;
            $domWb->loadXML((string) $zip->getFromName('xl/workbook.xml'));
            $domRels = new DOMDocument;
            $domRels->loadXML((string) $zip->getFromName('xl/_rels/workbook.xml.rels'));

            $relMap = [];
            foreach ($domRels->getElementsByTagName('Relationship') as $rel) {
                $relMap[$rel->getAttribute('Id')] = $rel->getAttribute('Target');
            }

            $firstSheet = $domWb->getElementsByTagName('sheet')->item(0);
            $rid = $firstSheet?->getAttribute('r:id') ?? '';
            $target = ltrim($relMap[$rid] ?? 'worksheets/sheet1.xml', '/');
            if (! str_starts_with($target, 'xl/')) {
                $target = 'xl/'.$target;
            }

            $domSh = new DOMDocument;
            $domSh->loadXML((string) $zip->getFromName($target));

            $rowsOut = [];
            $currentDepartment = 'Academic';

            foreach ($domSh->getElementsByTagName('row') as $row) {
                $cols = [];
                foreach ($row->getElementsByTagName('c') as $c) {
                    $ref = $c->getAttribute('r');
                    $type = $c->getAttribute('t');
                    $vNode = $c->getElementsByTagName('v')->item(0);
                    $v = $vNode ? $vNode->nodeValue : '';
                    if ($type === 's' && $v !== '') {
                        $v = $strings[(int) $v] ?? $v;
                    } elseif ($type === 'inlineStr') {
                        $isNode = $c->getElementsByTagName('t')->item(0);
                        $v = $isNode ? $isNode->nodeValue : $v;
                    }
                    $colLetter = preg_replace('/\d+/', '', $ref) ?: '';
                    if ($colLetter !== '') {
                        $cols[$colLetter] = trim($v);
                    }
                }

                $colB = trim((string) ($cols['B'] ?? ''));
                if ($colB !== '' && preg_match('/^Department\s+of\s+(.+)$/i', $colB, $dm)) {
                    $currentDepartment = trim($dm[1]);

                    continue;
                }

                if ($colB === '' || ! ctype_digit($colB)) {
                    continue;
                }

                $name = preg_replace('/\s+/', ' ', trim((string) ($cols['C'] ?? ''))) ?: '';
                $facCode = strtoupper(trim((string) ($cols['D'] ?? '')));
                if ($name === '' || $facCode === '') {
                    continue;
                }

                $rawEmp = trim((string) ($cols['E'] ?? ''));
                $empCode = $rawEmp !== '' ? $rawEmp : null;

                $digits = preg_replace('/\D+/', '', (string) ($cols['G'] ?? '')) ?: '';
                if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
                    $digits = substr($digits, 2);
                }
                $phone = strlen($digits) >= 10 ? substr($digits, -10) : null;

                $rowsOut[] = [
                    'faculty_code' => $facCode,
                    'emp_code' => $empCode,
                    'name' => $name,
                    'department' => $currentDepartment,
                    'phone' => $phone,
                    'campus_tag' => trim((string) ($cols['K'] ?? 'PB')) ?: 'PB',
                ];
            }

            return $rowsOut;
        } finally {
            $zip->close();
        }
    }
}
