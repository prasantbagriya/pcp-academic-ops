<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\EodTeachingLog;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\PunctualityObjection;
use App\Models\StaffNotice;
use App\Models\TeacherNotice;
use App\Models\User;
use Carbon\Carbon;

final class ProfileDirectoryService
{
    /**
     * @param  array<int, int>|null  $buildingCampusMap
     */
    public function isFloorInchargeUnderBuildingIncharge(
        User $floorUser,
        User $buildingIncharge,
        ?array $buildingCampusMap = null,
    ): bool {
        if ($floorUser->role !== UserRole::FLOOR_INCHARGE || ! $floorUser->is_active) {
            return false;
        }

        $buildingIncharge->loadMissing(['assignedBuilding', 'assignedBuildings', 'assignedRooms']);
        $floorUser->loadMissing(['assignedBuilding', 'assignedBuildings', 'assignedRooms']);

        $biBuildingIds = $buildingIncharge->effectiveAccessibleBuildingIds();
        if ($biBuildingIds === []) {
            return false;
        }

        $fiBuildingIds = $floorUser->effectiveAccessibleBuildingIds();
        if ($fiBuildingIds !== []) {
            return array_intersect($biBuildingIds, $fiBuildingIds) !== [];
        }

        $biCampusIds = $buildingCampusMap !== null
            ? array_values(array_unique(array_filter(array_map(fn (int $bid): ?int => $buildingCampusMap[$bid] ?? null, $biBuildingIds))))
            : Building::query()
                ->whereIn('id', $biBuildingIds)
                ->pluck('campus_id')
                ->unique()
                ->all();

        return $floorUser->campus_id !== null && in_array($floorUser->campus_id, $biCampusIds, true);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function buildDirectoryPayload(User $viewer, array $filters = []): array
    {
        $roleGroup = strtoupper(trim((string) ($filters['role_group'] ?? 'ALL')));
        $campusId = isset($filters['campus_id']) && (int) $filters['campus_id'] > 0 ? (int) $filters['campus_id'] : null;
        $search = strtolower(trim((string) ($filters['search'] ?? '')));

        $isFullDirectory = $viewer->hasPermission('profile_directory');
        $isBuildingTeamOnly = ! $isFullDirectory && $viewer->isBuildingIncharge();

        $users = User::query()
            ->select([
                'id', 'name', 'email', 'phone', 'role', 'campus_id', 'assigned_building_id',
                'assigned_floor', 'assigned_floors', 'visibility_mode', 'visible_campus_ids',
                'employee_code', 'department', 'designation', 'qualification', 'experience_years',
                'date_of_birth', 'joining_date', 'gender', 'blood_group',
                'emergency_contact_name', 'emergency_contact_phone', 'address', 'city', 'bio_notes',
                'avatar_data', 'is_active', 'is_super_admin',
            ])
            ->with(['campus', 'assignedBuilding', 'assignedBuildings.campus', 'assignedRooms', 'faculty.homeCampus', 'faculty.campusAssignments.campus'])
            ->where('is_active', true)
            ->where('role', '!=', UserRole::PLATFORM_OWNER->value)
            ->when($isBuildingTeamOnly, fn ($q) => $q->where('role', UserRole::FLOOR_INCHARGE->value))
            ->orderByRaw("CASE role WHEN 'ADMIN_HEAD' THEN 0 WHEN 'ACADEMIC_HEAD' THEN 1 WHEN 'SCHEDULER' THEN 2 WHEN 'QA_MANAGER' THEN 3 WHEN 'BUILDING_INCHARGE' THEN 4 WHEN 'FLOOR_INCHARGE' THEN 5 ELSE 6 END")
            ->orderBy('name')
            ->get();

        if ($isBuildingTeamOnly) {
            $buildingCampusMap = Building::query()->pluck('campus_id', 'id')->all();
            $users = $users
                ->filter(fn (User $u): bool => $this->isFloorInchargeUnderBuildingIncharge($u, $viewer, $buildingCampusMap))
                ->values();
        }

        $linkedFacultyIds = $users->pluck('faculty.id')->filter()->values()->all();

        $standaloneFaculty = $isBuildingTeamOnly
            ? collect()
            : Faculty::query()
                ->excludeAdminAccounts()
                ->with(['homeCampus', 'campusAssignments.campus'])
                ->where(function ($q): void {
                    $q->whereNull('user_id')
                        ->orWhereHas('user', fn ($uq) => $uq->where('is_active', true));
                })
                ->when(
                    count($linkedFacultyIds) > 0,
                    fn ($q) => $q->whereNotIn('id', $linkedFacultyIds)
                )
                ->orderBy('faculty_code')
                ->get();

        $viewerWingCampusIds = $viewer->wingRestrictedCampusIds();
        if ($viewerWingCampusIds !== null) {
            $users = $users
                ->filter(fn (User $u): bool => collect($viewerWingCampusIds)->contains(fn (int $cid): bool => $cid > 0 && $u->isVisibleInCampus($cid)))
                ->values();

            $standaloneFaculty = $standaloneFaculty
                ->filter(fn (Faculty $f): bool => collect($viewerWingCampusIds)->contains(fn (int $cid): bool => $cid > 0 && $f->isVisibleInCampus($cid)))
                ->values();
        }

        $allProfiles = collect();

        foreach ($users as $u) {
            $allProfiles->push($this->serializeUserProfile($u, $viewer));
        }

        foreach ($standaloneFaculty as $f) {
            $allProfiles->push($this->serializeFacultyProfile($f, $viewer));
        }

        $counts = [
            'ALL' => $allProfiles->count(),
            'ADMIN_HEAD' => $allProfiles->where('role', UserRole::ADMIN_HEAD->value)->count(),
            'ACADEMIC_HEAD' => $allProfiles->where('role', UserRole::ACADEMIC_HEAD->value)->count(),
            'SCHEDULER' => $allProfiles->where('role', UserRole::SCHEDULER->value)->count(),
            'QA_MANAGER' => $allProfiles->where('role', UserRole::QA_MANAGER->value)->count(),
            'BUILDING_INCHARGE' => $allProfiles->where('role', UserRole::BUILDING_INCHARGE->value)->count(),
            'FLOOR_INCHARGE' => $allProfiles->where('role', UserRole::FLOOR_INCHARGE->value)->count(),
            'TEACHER' => $allProfiles->where('role', UserRole::TEACHER->value)->count(),
        ];

        $filtered = $allProfiles->filter(function (array $p) use ($roleGroup, $campusId, $search): bool {
            if ($roleGroup !== 'ALL' && $p['role'] !== $roleGroup) {
                return false;
            }

            if ($campusId !== null) {
                $isScopedStaffGlobal = in_array($p['role'], [
                    UserRole::TEACHER->value,
                    UserRole::FLOOR_INCHARGE->value,
                    UserRole::BUILDING_INCHARGE->value,
                    UserRole::SCHEDULER->value,
                    UserRole::QA_MANAGER->value,
                    UserRole::ACADEMIC_HEAD->value,
                ], true) && strtoupper((string) ($p['visibility_mode'] ?? 'WING_SCOPED')) === 'GLOBAL';
                $visibleIds = array_map('intval', $p['visible_campus_ids'] ?? []);
                $homeMatch = ($p['home_campus']['id'] ?? null) === $campusId;
                $assignedMatch = collect($p['assigned_campuses'] ?? [])
                    ->contains(fn (array $c): bool => ($c['campus_id'] ?? null) === $campusId);
                if (! $isScopedStaffGlobal && ! in_array($campusId, $visibleIds, true) && ! $homeMatch && ! $assignedMatch) {
                    return false;
                }
            }

            if ($search !== '') {
                $haystack = strtolower(implode(' ', array_filter([
                    $p['name'] ?? '',
                    $p['faculty_code'] ?? '',
                    $p['emp_code'] ?? '',
                    $p['employee_code'] ?? '',
                    $p['subject'] ?? '',
                    $p['department'] ?? '',
                    $p['designation'] ?? '',
                    $p['qualification'] ?? '',
                    $p['city'] ?? '',
                    $p['email'] ?? '',
                    $p['home_campus']['code'] ?? '',
                ])));

                return str_contains($haystack, $search);
            }

            return true;
        })->values()->all();

        return [
            'profiles' => $filtered,
            'counts' => $counts,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeUserProfile(User $user, User $viewer, bool $includeStats = false): array
    {
        $user->loadMissing([
            'campus',
            'assignedBuilding',
            'assignedBuildings.campus',
            'faculty.homeCampus',
            'faculty.campusAssignments.campus',
        ]);

        $isOwnProfile = $viewer->id === $user->id;
        $canViewPrivate = $isOwnProfile || $viewer->isAdminHead();
        $canViewWorkPhone = $canViewPrivate || $viewer->isFloorIncharge() || $viewer->isBuildingIncharge();

        $faculty = $user->faculty;
        $homeCampus = $faculty?->homeCampus ?? $user->campus;

        $assignedCampuses = $this->serializeAssignedCampuses($faculty, $user->campus, $user);
        $rawPhone = $faculty?->phone ?: $user->phone;

        $payload = [
            'profile_key' => "user:{$user->id}",
            'kind' => 'user',
            'target_id' => $user->id,
            'user_id' => $user->id,
            'faculty_id' => $faculty?->id,
            'name' => $faculty?->name ?: $user->name,
            'role' => $user->role->value,
            'role_label' => $user->role->label(),
            'employee_code' => $user->employee_code ?: $faculty?->emp_code,
            'emp_code' => $faculty?->emp_code ?: $user->employee_code,
            'faculty_code' => $faculty?->faculty_code,
            'email' => $faculty?->email ?: $user->email,
            'phone' => $this->scopePhone($rawPhone, $canViewWorkPhone),
            'avatar_url' => $user->avatar_data ?: null,
            'subject' => $faculty?->subject,
            'department' => $faculty?->department
                ?: $user->department
                ?: ($faculty?->subject ?: match ($user->role) {
                    UserRole::ADMIN_HEAD => 'Super Admin (All Wings)',
                    UserRole::ACADEMIC_HEAD => 'Wing Academic Head',
                    UserRole::SCHEDULER => 'Timetable & Scheduling',
                    UserRole::QA_MANAGER => 'Question Paper & Q & A',
                    UserRole::BUILDING_INCHARGE => 'Building & Campus Oversight',
                    UserRole::FLOOR_INCHARGE => 'Floor & Campus Operations',
                    UserRole::TEACHER => 'Academic Teaching',
                    UserRole::PLATFORM_OWNER => 'Technical Support Desk',
                    default => 'Academic Operations',
                }),
            'designation' => $faculty?->designation ?: $user->designation ?: $user->role->label(),
            'qualification' => $faculty?->qualification ?: $user->qualification,
            'experience_years' => $faculty?->experience_years ?? $user->experience_years,
            'date_of_birth' => $canViewPrivate ? ($faculty?->date_of_birth?->toDateString() ?: $user->date_of_birth?->toDateString()) : null,
            'joining_date' => $faculty?->joining_date?->toDateString() ?: $user->joining_date?->toDateString(),
            'gender' => $faculty?->gender ?: $user->gender,
            'blood_group' => $canViewPrivate ? ($faculty?->blood_group ?: $user->blood_group) : null,
            'emergency_contact_name' => $canViewPrivate ? ($faculty?->emergency_contact_name ?: $user->emergency_contact_name) : null,
            'emergency_contact_phone' => $canViewPrivate ? ($faculty?->emergency_contact_phone ?: $user->emergency_contact_phone) : null,
            'address' => $canViewPrivate ? ($faculty?->address ?: $user->address) : null,
            'city' => $faculty?->city ?: $user->city ?: ($homeCampus?->code === 'JPR' ? 'Jaipur' : 'Sikar'),
            'bio_notes' => $faculty?->bio_notes ?: $user->bio_notes,
            'home_campus' => $homeCampus ? [
                'id' => $homeCampus->id,
                'code' => $homeCampus->code,
                'name' => $homeCampus->name,
            ] : null,
            'assigned_building' => $user->assignedBuilding ? [
                'id' => $user->assignedBuilding->id,
                'code' => $user->assignedBuilding->code,
                'name' => $user->assignedBuilding->name,
            ] : null,
            'assigned_buildings' => $user->assignedBuildings->map(fn ($b): array => [
                'id' => $b->id,
                'code' => $b->code,
                'name' => $b->name,
                'campus_id' => $b->campus_id,
                'campus_code' => $b->campus?->code,
            ])->values()->all(),
            'assigned_building_ids' => $user->assignedBuildingIds(),
            'assigned_floor' => $user->assigned_floor,
            'assigned_floors' => $user->assignedFloorLabels(),
            'assigned_room_ids' => $user->assignedRoomIds(),
            'assigned_rooms' => $user->relationLoaded('assignedRooms')
                ? $user->assignedRooms->map(fn ($r): array => [
                    'id' => $r->id,
                    'campus_id' => $r->campus_id,
                    'building_id' => $r->building_id,
                    'room_no' => $r->room_no,
                    'room_type' => $r->room_type,
                    'floor_label' => $r->floor_label,
                ])->values()->all()
                : [],
            'visibility_mode' => $user->isGlobalVisibility() ? 'GLOBAL' : 'WING_SCOPED',
            'visible_campus_ids' => $user->visibleCampusIds(),
            'assigned_campuses' => $assignedCampuses,
            'default_shift_start' => $faculty?->default_shift_start ? substr((string) $faculty->default_shift_start, 0, 5) : null,
            'default_shift_end' => $faculty?->default_shift_end ? substr((string) $faculty->default_shift_end, 0, 5) : null,
            'min_daily_duty_minutes' => $faculty?->min_daily_duty_minutes,
            'monitoring_enabled' => $faculty?->monitoring_enabled,
            'include_in_low_duty_audit' => $faculty?->include_in_low_duty_audit,
            'is_hod_excluded' => $faculty?->is_hod_excluded ?? false,
            'legacy_name_variants' => $faculty?->legacy_name_variants ?? [],
            'is_own_profile' => $isOwnProfile,
            'can_edit' => $isOwnProfile || $viewer->isAdminHead(),
            'can_view_private' => $canViewPrivate,
        ];

        if ($includeStats) {
            $onlyPublished = ! $viewer->isAdminHead() && ! $viewer->hasPermission('ocs_scheduler', 'reports_all_faculty');
            $payload['stats'] = $this->buildProfileStats($user, $faculty, $viewer->wingRestrictedCampusIds(), $onlyPublished);
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeFacultyProfile(Faculty $faculty, User $viewer, bool $includeStats = false): array
    {
        $faculty->loadMissing(['homeCampus', 'campusAssignments.campus', 'user']);

        if ($faculty->user !== null) {
            return $this->serializeUserProfile($faculty->user, $viewer, $includeStats);
        }

        $canViewPrivate = $viewer->isAdminHead();
        $canViewWorkPhone = $canViewPrivate || $viewer->isFloorIncharge();
        $homeCampus = $faculty->homeCampus;

        $payload = [
            'profile_key' => "faculty:{$faculty->id}",
            'kind' => 'faculty',
            'target_id' => $faculty->id,
            'user_id' => null,
            'faculty_id' => $faculty->id,
            'name' => $faculty->name,
            'role' => UserRole::TEACHER->value,
            'role_label' => 'Faculty / Teacher',
            'employee_code' => $faculty->emp_code,
            'emp_code' => $faculty->emp_code,
            'faculty_code' => $faculty->faculty_code,
            'email' => $faculty->email,
            'phone' => $this->scopePhone($faculty->phone, $canViewWorkPhone),
            'avatar_url' => null,
            'subject' => $faculty->subject,
            'department' => $faculty->department ?: ($faculty->subject ?: 'Academic Teaching'),
            'designation' => $faculty->designation ?: 'FACULTY',
            'qualification' => $faculty->qualification,
            'experience_years' => $faculty->experience_years,
            'date_of_birth' => $canViewPrivate ? $faculty->date_of_birth?->toDateString() : null,
            'joining_date' => $faculty->joining_date?->toDateString(),
            'gender' => $faculty->gender,
            'blood_group' => $canViewPrivate ? $faculty->blood_group : null,
            'emergency_contact_name' => $canViewPrivate ? $faculty->emergency_contact_name : null,
            'emergency_contact_phone' => $canViewPrivate ? $faculty->emergency_contact_phone : null,
            'address' => $canViewPrivate ? $faculty->address : null,
            'city' => $faculty->city ?: ($homeCampus?->code === 'JPR' ? 'Jaipur' : 'Sikar'),
            'bio_notes' => $faculty->bio_notes,
            'home_campus' => $homeCampus ? [
                'id' => $homeCampus->id,
                'code' => $homeCampus->code,
                'name' => $homeCampus->name,
            ] : null,
            'visibility_mode' => strtoupper((string) ($faculty->visibility_mode ?: 'WING_SCOPED')),
            'visible_campus_ids' => $faculty->visibleCampusIds(),
            'assigned_campuses' => $this->serializeAssignedCampuses($faculty, $homeCampus),
            'default_shift_start' => $faculty->default_shift_start ? substr((string) $faculty->default_shift_start, 0, 5) : null,
            'default_shift_end' => $faculty->default_shift_end ? substr((string) $faculty->default_shift_end, 0, 5) : null,
            'min_daily_duty_minutes' => $faculty->min_daily_duty_minutes,
            'monitoring_enabled' => $faculty->monitoring_enabled,
            'include_in_low_duty_audit' => $faculty->include_in_low_duty_audit,
            'is_hod_excluded' => $faculty->is_hod_excluded,
            'legacy_name_variants' => $faculty->legacy_name_variants ?? [],
            'is_own_profile' => false,
            'can_edit' => $viewer->isAdminHead(),
            'can_view_private' => $canViewPrivate,
        ];

        if ($includeStats) {
            $onlyPublished = ! $viewer->isAdminHead() && ! $viewer->hasPermission('ocs_scheduler', 'reports_all_faculty');
            $payload['stats'] = $this->buildProfileStats(null, $faculty, $viewer->wingRestrictedCampusIds(), $onlyPublished);
        }

        return $payload;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serializeAssignedCampuses(?Faculty $faculty, mixed $fallbackCampus, ?User $user = null): array
    {
        if ($faculty !== null && $faculty->campusAssignments->isNotEmpty()) {
            return $faculty->campusAssignments->map(fn ($a): array => [
                'campus_id' => $a->campus_id,
                'campus_code' => $a->campus?->code,
                'campus_name' => $a->campus?->name,
                'division' => $a->division,
                'is_primary' => (bool) $a->is_primary,
                'shift_opening' => $a->shift_opening ? substr((string) $a->shift_opening, 0, 5) : null,
                'shift_closing' => $a->shift_closing ? substr((string) $a->shift_closing, 0, 5) : null,
            ])->values()->all();
        }

        if ($user !== null && ! $user->isGlobalVisibility()) {
            $visibleIds = $user->visibleCampusIds();
            if ($visibleIds !== []) {
                $campusesById = Campus::query()->whereIn('id', $visibleIds)->orderBy('sort_order')->get()->keyBy('id');
                $out = [];
                foreach ($visibleIds as $cid) {
                    $c = $campusesById->get($cid);
                    if ($c === null) {
                        continue;
                    }
                    $out[] = [
                        'campus_id' => $c->id,
                        'campus_code' => $c->code,
                        'campus_name' => $c->name,
                        'division' => 'ALL',
                        'is_primary' => $user->campus_id === $c->id,
                        'shift_opening' => null,
                        'shift_closing' => null,
                    ];
                }
                if ($out !== []) {
                    return $out;
                }
            }
        }

        if ($fallbackCampus !== null) {
            return [[
                'campus_id' => $fallbackCampus->id,
                'campus_code' => $fallbackCampus->code,
                'campus_name' => $fallbackCampus->name,
                'division' => 'ALL',
                'is_primary' => true,
                'shift_opening' => null,
                'shift_closing' => null,
            ]];
        }

        return [];
    }

    /**
     * @param  int|list<int>|null  $viewerWingCampusIds
     * @return array<string, int>
     */
    private function buildProfileStats(?User $user, ?Faculty $faculty, int|array|null $viewerWingCampusIds = null, bool $onlyPublished = false): array
    {
        $wingIds = is_array($viewerWingCampusIds)
            ? array_values(array_unique(array_map('intval', $viewerWingCampusIds)))
            : ($viewerWingCampusIds !== null ? [$viewerWingCampusIds] : null);

        if ($faculty === null) {
            $staffNoticesCount = ($user !== null && \Illuminate\Support\Facades\Schema::hasTable('staff_notices'))
                ? StaffNotice::query()
                    ->activeForProfileAndReports()
                    ->where('recipient_user_id', $user->id)
                    ->when($wingIds !== null, fn ($q) => $q->visibleInWings($wingIds))
                    ->count()
                : 0;

            $stats = [
                'total_scheduled_tasks' => 0,
                'eod_submitted_count' => 0,
                'open_resolutions_count' => 0,
                'notices_count' => $staffNoticesCount,
            ];

            if (
                $user !== null
                && ($user->role === UserRole::QA_MANAGER || $user->hasPermission('qa_paper_manager'))
                && \Illuminate\Support\Facades\Schema::hasTable('question_paper_tasks')
            ) {
                $scopeCampusIds = $wingIds ?? $user->wingRestrictedCampusIds();
                $qaBase = \App\Models\QuestionPaperTask::query()
                    ->where('status', '!=', 'CANCELLED')
                    ->when($scopeCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $scopeCampusIds));
                $stats['qa_total_managed'] = (clone $qaBase)->count();
                $stats['qa_pending_review_count'] = (clone $qaBase)->whereIn('status', ['SUBMITTED_ON_TIME', 'SUBMITTED_LATE'])->count();
                $stats['qa_changes_requested_count'] = (clone $qaBase)->where('status', 'CHANGES_REQUESTED')->count();
                $stats['qa_approved_final_count'] = (clone $qaBase)->where('status', 'VERIFIED')->count();
                $stats['qa_overdue_count'] = (clone $qaBase)
                    ->where('status', 'ASSIGNED')
                    ->where('due_at', '<', QuestionPaperTaskService::toStorageTz(Carbon::now(QuestionPaperTaskService::TZ)))
                    ->count();
            }

            return $stats;
        }

        $tasksCount = FacultyDprTask::query()
            ->where('faculty_id', $faculty->id)
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->when($onlyPublished, fn ($q) => $q->where('status', ScheduleStatus::PUBLISHED->value))
            ->when($wingIds !== null, fn ($q) => $q->whereIn('campus_id', $wingIds))
            ->count();

        $eodCount = EodTeachingLog::query()
            ->where('faculty_id', $faculty->id)
            ->when($wingIds !== null, fn ($q) => $q->whereHas('dprTask', fn ($tq) => $tq->whereIn('campus_id', $wingIds)))
            ->count();

        $openResolutions = PunctualityObjection::query()
            ->where('faculty_id', $faculty->id)
            ->where('status', 'PENDING_AH')
            ->when($wingIds !== null, function ($q) use ($wingIds): void {
                $q->where(function ($sub) use ($wingIds): void {
                    $sub->whereHas('dprTask', fn ($tq) => $tq->whereIn('campus_id', $wingIds))
                        ->orWhere(function ($oq) use ($wingIds): void {
                            $oq->whereNull('dpr_task_id')
                                ->whereHas('faculty', fn ($fq) => $fq->whereIn('home_campus_id', $wingIds));
                        });
                });
            })
            ->count();

        $noticesCount = TeacherNotice::query()
            ->activeForProfileAndReports()
            ->where('faculty_id', $faculty->id)
            ->when($wingIds !== null, fn ($q) => $q->visibleInWings($wingIds))
            ->count();

        $qpTotal = 0;
        $qpPending = 0;
        $qpOverdue = 0;
        $qpAwaitingQa = 0;
        $qpChangesRequested = 0;
        $qpFinalized = 0;
        if (\Illuminate\Support\Facades\Schema::hasTable('question_paper_tasks')) {
            $qpBase = \App\Models\QuestionPaperTask::query()
                ->where('faculty_id', $faculty->id)
                ->where('status', '!=', 'CANCELLED')
                ->when($wingIds !== null, fn ($q) => $q->whereIn('campus_id', $wingIds));
            $qpTotal = (clone $qpBase)->count();
            $qpPending = (clone $qpBase)->whereIn('status', ['ASSIGNED', 'CHANGES_REQUESTED'])->count();
            $qpOverdue = (clone $qpBase)
                ->where('status', 'ASSIGNED')
                ->where('due_at', '<', QuestionPaperTaskService::toStorageTz(Carbon::now(QuestionPaperTaskService::TZ)))
                ->count();
            $qpAwaitingQa = (clone $qpBase)->whereIn('status', ['SUBMITTED_ON_TIME', 'SUBMITTED_LATE'])->count();
            $qpChangesRequested = (clone $qpBase)->where('status', 'CHANGES_REQUESTED')->count();
            $qpFinalized = (clone $qpBase)->where('status', 'VERIFIED')->count();
        }

        return [
            'total_scheduled_tasks' => $tasksCount,
            'eod_submitted_count' => $eodCount,
            'open_resolutions_count' => $openResolutions,
            'notices_count' => $noticesCount,
            'question_papers_total' => $qpTotal,
            'question_papers_pending' => $qpPending,
            'question_papers_overdue' => $qpOverdue,
            'question_papers_awaiting_qa' => $qpAwaitingQa,
            'question_papers_changes_requested' => $qpChangesRequested,
            'question_papers_finalized' => $qpFinalized,
        ];
    }

    private function scopePhone(?string $phone, bool $canViewFull): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }

        if ($canViewFull) {
            return $phone;
        }

        $digits = preg_replace('/[^0-9]/', '', $phone) ?? '';
        if (strlen($digits) < 4) {
            return '******';
        }

        return '+91 ******'.substr($digits, -4);
    }
}
