<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Faculty;
use App\Models\FacultyLeave;
use App\Models\FloorCoverageOverride;
use App\Models\FloorInchargeWarning;
use App\Models\OcsSlot;
use App\Models\User;
use App\Support\DateFilter;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

final class LeaveAndCoverageService
{
    public function __construct(
        private readonly DualNotificationService $notificationService,
    ) {}

    public function activeFacultyLeave(int $facultyId, string $date): ?FacultyLeave
    {
        if (! Schema::hasTable('faculty_leaves')) {
            return null;
        }

        return DateFilter::eq(
            FacultyLeave::query()
                ->where('faculty_id', $facultyId)
                ->where('status', 'APPROVED'),
            'leave_date',
            $date,
        )->first();
    }

    /**
     * @return Collection<int, OcsSlot>
     */
    public function affectedSlotsForFacultyLeave(int $facultyId, string $date): Collection
    {
        return DateFilter::eq(
            OcsSlot::query()
                ->with(['campus:id,code', 'building:id,code', 'room:id,room_no'])
                ->where('faculty_id', $facultyId)
                ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                ->orderBy('start_time'),
            'schedule_date',
            $date,
        )->get();
    }

    public function assignFloorReplacement(
        string $coverageDate,
        Building $building,
        string $floorLabel,
        User $originalFloorUser,
        User $replacementFloorUser,
        User $assignedBy,
        ?string $reason = null,
    ): FloorCoverageOverride {
        $override = FloorCoverageOverride::query()->updateOrCreate(
            [
                'coverage_date' => $coverageDate,
                'building_id' => $building->id,
                'floor_label' => trim($floorLabel) ?: 'ALL',
                'original_floor_user_id' => $originalFloorUser->id,
            ],
            [
                'campus_id' => $building->campus_id,
                'replacement_floor_user_id' => $replacementFloorUser->id,
                'assigned_by_user_id' => $assignedBy->id,
                'reason' => $reason ? trim($reason) : "Covering {$originalFloorUser->name} on leave",
            ],
        );

        FacultyLeave::query()
            ->where('user_id', $originalFloorUser->id)
            ->tap(fn ($q) => DateFilter::eq($q, 'leave_date', $coverageDate))
            ->update(['replacement_user_id' => $replacementFloorUser->id]);

        $this->notificationService->notifyChange(
            faculty: null,
            targetUser: $replacementFloorUser,
            scheduleDate: $coverageDate,
            eventType: 'FLOOR_COVERAGE_ASSIGNED',
            eventLabel: 'Floor Replacement Duty',
            title: "Floor Coverage: {$building->code} ({$override->floor_label})",
            reason: "Assigned to cover {$originalFloorUser->name} on {$coverageDate}.",
            changes: [
                ['field' => 'Building / Floor', 'old' => '—', 'new' => "{$building->code} · {$override->floor_label}"],
                ['field' => 'Covering For', 'old' => $originalFloorUser->name, 'new' => $replacementFloorUser->name],
            ],
            actor: $assignedBy,
            targetUrl: '/floor',
        );

        return $override->fresh(['campus:id,code', 'building:id,code', 'originalFloorUser:id,name', 'replacementFloorUser:id,name', 'assignedBy:id,name']);
    }

    /**
     * Find Floor Incharges on approved leave who lack a mandatory replacement assignment for $date.
     *
     * @return list<array<string, mixed>>
     */
    public function uncoveredFloorLeaves(string $date, ?int $campusId = null): array
    {
        if (! Schema::hasTable('faculty_leaves') || ! Schema::hasTable('floor_coverage_overrides')) {
            return [];
        }

        $leaves = DateFilter::eq(
            FacultyLeave::query()
                ->with(['user.campus', 'user.assignedBuilding'])
                ->where('status', 'APPROVED')
                ->whereNotNull('user_id')
                ->whereHas('user', fn ($q) => $q->where('role', UserRole::FLOOR_INCHARGE->value)),
            'leave_date',
            $date,
        )->get();

        $uncovered = [];
        foreach ($leaves as $leave) {
            $fi = $leave->user;
            if ($fi === null) {
                continue;
            }
            if ($campusId !== null && $campusId > 0 && (int) $fi->campus_id !== $campusId) {
                continue;
            }
            $hasOverride = DateFilter::eq(
                FloorCoverageOverride::query()->where('original_floor_user_id', $fi->id),
                'coverage_date',
                $date,
            )->exists();
            if ($hasOverride) {
                continue;
            }
            $uncovered[] = [
                'leave_id' => $leave->id,
                'leave_date' => $date,
                'floor_user_id' => $fi->id,
                'floor_user_name' => $fi->name,
                'campus_id' => $fi->campus_id,
                'campus_code' => $fi->campus?->code,
                'building_id' => $fi->assigned_building_id,
                'building_code' => $fi->assignedBuilding?->code,
                'assigned_floor' => $fi->assigned_floor ?: 'ALL',
            ];
        }

        return $uncovered;
    }

    /**
     * Notify Building Incharges when a Floor Incharge leave remains uncovered without replacement.
     */
    public function flagUncoveredFloorsForBuildingIncharge(string $date, User $actor): int
    {
        $uncovered = $this->uncoveredFloorLeaves($date);
        $flagged = 0;

        foreach ($uncovered as $item) {
            if (! $item['building_id']) {
                continue;
            }
            $biUsers = User::query()
                ->where('role', UserRole::BUILDING_INCHARGE->value)
                ->where('is_active', true)
                ->get()
                ->filter(fn (User $bi): bool => in_array((int) $item['building_id'], $bi->assignedBuildingIds(), true));

            foreach ($biUsers as $bi) {
                FloorInchargeWarning::query()->firstOrCreate(
                    [
                        'floor_user_id' => $bi->id,
                        'building_id' => (int) $item['building_id'],
                        'warning_date' => $date,
                        'category' => 'UNCOVERED_FLOOR',
                    ],
                    [
                        'issued_by_user_id' => $actor->id,
                        'week_start_date' => Carbon::parse($date, 'Asia/Kolkata')->startOfWeek(Carbon::MONDAY)->toDateString(),
                        'reason' => "Floor Incharge {$item['floor_user_name']} is on leave without a mandatory replacement assigned for {$item['building_code']} ({$item['assigned_floor']}).",
                    ],
                );

                $this->notificationService->notifyChange(
                    faculty: null,
                    targetUser: $bi,
                    scheduleDate: $date,
                    eventType: 'UNCOVERED_FLOOR_ALERT',
                    eventLabel: 'Mandatory Floor Replacement Missing',
                    title: "Action Required: Assign Replacement for {$item['building_code']} ({$item['assigned_floor']})",
                    reason: "{$item['floor_user_name']} is on approved leave on {$date}. Assign a replacement Floor Incharge immediately.",
                    changes: [],
                    actor: $actor,
                    targetUrl: '/governance',
                );
                $flagged++;
            }
        }

        return $flagged;
    }

    public function canMarkFacultyLeave(User $user, Faculty $faculty): bool
    {
        if ($user->isSuperAdmin() || $user->role === UserRole::ADMIN_HEAD) {
            return true;
        }
        $wingId = $user->wingRestrictedCampusId();

        return $wingId !== null && $user->hasPermission('ocs_scheduler') && $faculty->isVisibleInCampus($wingId);
    }
}
