<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Batch;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\OcsDivision;
use App\Models\OperationalPolicy;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\StaffCoverageOverride;
use App\Models\TaskTypeOption;
use App\Models\User;
use App\Models\WingTimeSlot;
use App\Support\DateFilter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

final class MetaController extends Controller
{
    public function bootstrap(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing(['faculty', 'campus']);
        if ($user->isSupportOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Support Owner operates isolated from academic schedules.',
            ], 403);
        }
        $canViewDirectoryData = $user->hasPermission(
            'ocs_scheduler',
            'faculty_dpr',
            'floor_manager',
            'building_incharge',
            'reports_all_faculty',
            'notices_dispatch',
            'resolutions_approval',
            'audit_alerts',
            'user_access_management',
            'profile_directory',
            'qa_paper_manager',
        );
        $canViewTopology = $user->hasPermission('ocs_scheduler', 'floor_manager', 'faculty_dpr');
        $canViewBatches = $canViewTopology || $user->hasPermission('qa_paper_manager');
        $wingCampusIds = $user->wingRestrictedCampusIds();
        $todayIst = now('Asia/Kolkata')->toDateString();
        $coveringCampusIds = ($wingCampusIds !== null && Schema::hasTable('staff_coverage_overrides'))
            ? DateFilter::gte(
                StaffCoverageOverride::query()
                    ->where('replacement_user_id', $user->id)
                    ->where('role_type', 'OCS_SCHEDULER')
                    ->where('is_active', true),
                'coverage_date',
                $todayIst,
            )->pluck('campus_id')->map(static fn ($id): int => (int) $id)->unique()->values()->all()
            : [];
        $allowedMetaCampusIds = $wingCampusIds !== null
            ? array_values(array_unique(array_merge(
                array_filter($wingCampusIds, static fn (int $id): bool => $id > 0),
                $coveringCampusIds,
            )))
            : null;
        if ($allowedMetaCampusIds !== null && $allowedMetaCampusIds === []) {
            $allowedMetaCampusIds = [-1];
        }

        $globalPolicy = OperationalPolicy::forDate($todayIst);
        $visibleCampusIds = (! $user->isSuperAdmin() && ! $user->isSupportOwner() && ! $user->isGlobalVisibility())
            ? array_values(array_unique(array_merge($user->visibleCampusIds(), $coveringCampusIds)))
            : [];
        $wingManagers = User::query()
            ->where('is_active', true)
            ->whereIn('role', [UserRole::ACADEMIC_HEAD->value, UserRole::ADMIN_HEAD->value, UserRole::SCHEDULER->value])
            ->whereNotNull('campus_id')
            ->when($allowedMetaCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $allowedMetaCampusIds))
            ->when($allowedMetaCampusIds === null && $visibleCampusIds !== [], fn ($q) => $q->whereIn('campus_id', $visibleCampusIds))
            ->orderBy('id')
            ->get(['id', 'name', 'phone', 'email', 'role', 'campus_id']);

        $campuses = Campus::query()
            ->with('academicHeadUser:id,name,phone,email')
            ->where('is_active', true)
            ->when($allowedMetaCampusIds !== null, fn ($q) => $q->whereIn('id', $allowedMetaCampusIds))
            ->when($allowedMetaCampusIds === null && $visibleCampusIds !== [], fn ($q) => $q->whereIn('id', $visibleCampusIds))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(function (Campus $c) use ($globalPolicy, $wingManagers, $todayIst): array {
                $eff = $c->effectiveBreakPolicy($globalPolicy, $todayIst);
                $noticeProfile = $c->effectiveNoticeProfile($wingManagers);

                return array_merge($c->toArray(), [
                    'academic_head_user_id' => $noticeProfile['academic_head_user_id'],
                    'academic_head_name' => $noticeProfile['academic_head_name'],
                    'academic_head_phone' => $noticeProfile['academic_head_phone'],
                    'wing_address' => $noticeProfile['wing_address'],
                    'wing_contact_email' => $noticeProfile['wing_contact_email'],
                    'wing_website' => $noticeProfile['wing_website'],
                    'effective_lunch_window_start' => $eff['lunch_window_start'],
                    'effective_lunch_window_end' => $eff['lunch_window_end'],
                    'effective_lunch_break_enabled' => $eff['lunch_break_enabled'],
                    'effective_mid_break_max_minutes' => $eff['mid_break_max_minutes'],
                    'effective_cross_wing_transit_max_minutes' => $eff['cross_wing_transit_max_minutes'],
                    'effective_lunch_break_late_alert_minutes' => $eff['lunch_break_late_alert_minutes'],
                    'default_period_minutes' => $c->default_period_minutes,
                    'effective_default_period_minutes' => $eff['default_period_minutes'],
                    'is_wing_policy_override' => $eff['is_wing_override'],
                ]);
            })
            ->values();
        $buildings = $canViewTopology
            ? Building::query()
                ->with('campus')
                ->where('is_active', true)
                ->when($allowedMetaCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $allowedMetaCampusIds))
                ->orderBy('sort_order')
                ->get()
                ->map(fn (Building $b): array => array_merge($b->toArray(), [
                    'floor_options' => $b->resolvedFloorOptions(),
                ]))
                ->values()
            : [];
        $rooms = $canViewTopology
            ? Room::query()
                ->with(['campus', 'building'])
                ->where('is_active', true)
                ->when($allowedMetaCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $allowedMetaCampusIds))
                ->orderBy('room_no')
                ->get()
            : [];
        $divisions = $canViewTopology
            ? OcsDivision::query()
                ->with('campus')
                ->where('is_active', true)
                ->when($allowedMetaCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $allowedMetaCampusIds))
                ->orderBy('sort_order')
                ->get()
            : [];
        RoomType::ensureDefaults();
        $roomTypes = RoomType::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'description', 'is_exclusive']);
        TaskTypeOption::ensureDefaults();
        $taskTypes = TaskTypeOption::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get([
                'id',
                'code',
                'name',
                'description',
                'scope',
                'color',
                'counts_toward_duty_hours',
                'occupies_room',
                'is_batch_conflict_eligible',
                'priority_rank',
                'sort_order',
            ])
            ->map(fn (TaskTypeOption $tt): array => [
                'id' => $tt->id,
                'code' => $tt->code,
                'name' => $tt->name,
                'description' => $tt->description,
                'scope' => strtoupper((string) ($tt->scope ?: 'ALL')),
                'color' => TaskTypeOption::normalizeHexColor($tt->color) ?? TaskTypeOption::defaultColorFor($tt->code),
                'counts_toward_duty_hours' => (bool) $tt->counts_toward_duty_hours,
                'occupies_room' => (bool) $tt->occupies_room,
                'is_batch_conflict_eligible' => (bool) $tt->is_batch_conflict_eligible,
                'priority_rank' => (int) $tt->priority_rank,
                'sort_order' => (int) $tt->sort_order,
            ])
            ->values();
        // Batches and Teachers remain centralized across all wings for cross-wing scheduling,
        // while teachers marked WING_SCOPED stay restricted to their allowed wings for wing viewers.
        $batches = $canViewBatches
            ? Batch::query()
                ->with(['campus:id,code', 'ocsDivision:id,code,name'])
                ->where('is_active', true)
                ->when($allowedMetaCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $allowedMetaCampusIds))
                ->orderBy('short_class_label')
                ->orderBy('name')
                ->get()
            : [];
        $todayMd = now('Asia/Kolkata')->format('m-d');
        $faculty = $canViewDirectoryData
            ? Faculty::query()
                ->excludeAdminAccounts()
                ->with(['user:id,is_active,date_of_birth,campus_id', 'user.campus:id,code,name', 'homeCampus', 'campusAssignments.campus'])
                ->orderBy('faculty_code')
                ->get()
                ->filter(fn (Faculty $f): bool => $allowedMetaCampusIds === null || collect($allowedMetaCampusIds)->contains(fn (int $cid): bool => $f->isVisibleInCampus($cid)))
                ->map(function (Faculty $f) use ($todayMd): array {
                    $dob = $f->date_of_birth ?? $f->user?->date_of_birth;
                    $resolvedHome = $f->homeCampus
                        ?? $f->campusAssignments->firstWhere('is_primary', true)?->campus
                        ?? $f->campusAssignments->first()?->campus
                        ?? $f->user?->campus;

                    return [
                    'id' => $f->id,
                    'emp_code' => $f->emp_code,
                    'faculty_code' => $f->faculty_code,
                    'name' => $f->name,
                    'subject' => $f->subject,
                    'home_campus_id' => $f->home_campus_id ?? $resolvedHome?->id,
                    'home_campus_code' => $resolvedHome?->code,
                    'visibility_mode' => $f->isGlobalVisibility() ? 'GLOBAL' : 'WING_SCOPED',
                    'visible_campus_ids' => $f->isGlobalVisibility() ? [] : $f->visibleCampusIds(),
                    'designation' => $f->designation,
                    'min_daily_duty_minutes' => $f->min_daily_duty_minutes,
                    'monitoring_enabled' => $f->monitoring_enabled,
                    'include_in_low_duty_audit' => $f->include_in_low_duty_audit,
                    'is_hod_excluded' => $f->is_hod_excluded,
                    'is_active' => $f->user === null ? true : (bool) $f->user->is_active,
                    'is_birthday_today' => $dob !== null && $dob->format('m-d') === $todayMd,
                    'birth_day_label' => $dob?->format('d M'),
                    'campuses' => $f->campusAssignments->map(fn ($a): array => [
                        'campus_id' => $a->campus_id,
                        'campus_code' => $a->campus?->code,
                        'division' => $a->division,
                        'is_primary' => $a->is_primary,
                    ])->values()->all(),
                    ];
                })
                ->values()
            : [];

        $datesQuery = FacultyDprTask::query()
            ->when($allowedMetaCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $allowedMetaCampusIds))
            ->select('schedule_date');
        if (! $user->hasPermission('ocs_scheduler')) {
            $datesQuery->where('status', ScheduleStatus::PUBLISHED->value);
            DateFilter::lte($datesQuery, 'schedule_date', $todayIst);
        }
        $availableDates = $datesQuery
            ->distinct()
            ->orderByDesc('schedule_date')
            ->limit(30)
            ->pluck('schedule_date')
            ->map(static fn ($d): string => substr((string) $d, 0, 10))
            ->unique()
            ->values()
            ->all();

        $shareableCampuses = ($user->isSuperAdmin() || $user->hasPermission('ocs_scheduler', 'faculty_dpr'))
            ? Campus::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'code', 'name', 'short_name'])
            : [];

        $wingTimeSlots = ($canViewTopology && Schema::hasTable('wing_time_slots'))
            ? WingTimeSlot::query()
                ->where('is_active', true)
                ->when($allowedMetaCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $allowedMetaCampusIds))
                ->orderBy('sort_order')
                ->orderBy('start_time')
                ->orderBy('end_time')
                ->get()
                ->map(static function (WingTimeSlot $wts): array {
                    $start = substr((string) $wts->start_time, 0, 5);
                    $end = substr((string) $wts->end_time, 0, 5);
                    $sMins = (int) substr($start, 0, 2) * 60 + (int) substr($start, 3, 2);
                    $eMins = (int) substr($end, 0, 2) * 60 + (int) substr($end, 3, 2);

                    return [
                        'id' => $wts->id,
                        'campus_id' => $wts->campus_id,
                        'label' => $wts->label,
                        'start_time' => $start,
                        'end_time' => $end,
                        'time_key' => "{$start}-{$end}",
                        'duration_minutes' => max(0, $eMins - $sMins),
                        'sort_order' => (int) $wts->sort_order,
                        'effective_from' => Schema::hasColumn('wing_time_slots', 'effective_from') ? $wts->effective_from?->toDateString() : null,
                        'effective_to' => Schema::hasColumn('wing_time_slots', 'effective_to') ? $wts->effective_to?->toDateString() : null,
                        'is_active' => (bool) $wts->is_active,
                    ];
                })
                ->values()
                ->all()
            : [];

        $hasDspMasterCol = Schema::hasTable('dsp_plans') && Schema::hasColumn('dsp_plans', 'is_master_plan');
        $activeDspPlans = ($canViewDirectoryData && Schema::hasTable('dsp_plans'))
            ? \App\Models\DspPlan::query()
                ->where('status', 'ACTIVE')
                ->when($hasDspMasterCol, static fn ($q) => $q->where('is_master_plan', false))
                ->when($allowedMetaCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $allowedMetaCampusIds))
                ->orderByDesc('id')
                ->limit(250)
                ->get(['id', 'campus_id', 'owner_faculty_id', 'batch_id', 'batch_display', 'subject', 'title', 'total_lectures'])
                ->map(static fn ($p): array => [
                    'id' => (int) $p->id,
                    'campus_id' => (int) $p->campus_id,
                    'owner_faculty_id' => $p->owner_faculty_id ? (int) $p->owner_faculty_id : null,
                    'batch_id' => $p->batch_id ? (int) $p->batch_id : null,
                    'batch_display' => $p->batch_display,
                    'subject' => $p->subject,
                    'title' => $p->title,
                    'total_lectures' => (int) $p->total_lectures,
                ])
                ->values()
                ->all()
            : [];

        return response()->json([
            'success' => true,
            'data' => [
                'campuses' => $campuses,
                'covering_campus_ids' => $coveringCampusIds,
                'shareable_campuses' => $shareableCampuses,
                'wing_time_slots' => $wingTimeSlots,
                'buildings' => $buildings,
                'rooms' => $rooms,
                'room_types' => $roomTypes,
                'task_types' => $taskTypes,
                'ocs_divisions' => $divisions,
                'batches' => $batches,
                'faculty' => $faculty,
                'active_dsp_plans' => $activeDspPlans,
                'default_period_minutes' => max(20, min(240, (int) ($globalPolicy->default_period_minutes ?? 80))),
                'available_dates' => $availableDates,
            ],
        ]);
    }
}
