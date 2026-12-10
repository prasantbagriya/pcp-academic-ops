<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\OperationalPolicy;
use App\Models\RoomType;
use App\Models\User;
use App\SupportDesk\Services\SupportDeskService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class FreshStartResetCommand extends Command
{
    protected $signature = 'app:fresh-start-reset {--force : Execute the destructive fresh-start database reset}';

    protected $description = 'Delete all campuses, divisions, buildings, rooms, batches, teachers, staff, schedules, DPR and logs while preserving Super Admin login, OperationalPolicy and RoomTypes.';

    public function handle(SupportDeskService $supportDesk): int
    {
        if (! $this->option('force')) {
            $this->error('Aborted: pass --force to execute this destructive reset.');

            return self::FAILURE;
        }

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
            'batches',
            'rooms',
            'buildings',
            'ocs_divisions',
            'campuses',
            'faculty',
            'sessions',
            'jobs',
            'job_batches',
            'failed_jobs',
        ];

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

        // Reset RoomTypes cleanly to defaults & ensure OperationalPolicy + Support Owner exist
        if (Schema::hasTable('room_types')) {
            RoomType::query()->truncate();
            RoomType::ensureDefaults();
        }

        OperationalPolicy::current();
        $supportDesk->ensureOwnerAccount();

        $summary = [
            'kept_admin_users' => User::query()->get(['id', 'email', 'role', 'is_super_admin'])->toArray(),
            'campuses' => DB::table('campuses')->count(),
            'ocs_divisions' => DB::table('ocs_divisions')->count(),
            'buildings' => DB::table('buildings')->count(),
            'rooms' => DB::table('rooms')->count(),
            'batches' => DB::table('batches')->count(),
            'faculty' => DB::table('faculty')->count(),
            'ocs_slots' => DB::table('ocs_slots')->count(),
            'faculty_dpr_tasks' => DB::table('faculty_dpr_tasks')->count(),
            'room_types' => DB::table('room_types')->count(),
            'operational_policies' => DB::table('operational_policies')->count(),
        ];

        $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
