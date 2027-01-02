<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\FacultyNormSnapshot;
use App\Models\OperationalPolicy;
use App\Models\TaskTypeOption;
use App\Support\DateFilter;
use Illuminate\Support\Collection;

final class DutyHoursCalculatorService
{
    public function __construct(
        private readonly CrossWingBreakAnalysisService $breakService,
        private readonly LeaveAndCoverageService $leaveService,
    ) {}

    /**
     * Global human-level duty audit across ALL campuses (deduplicated by emp_code/faculty_id),
     * applying priority order (Class > Recording > DC > SMDP > Other), <= 15m gap credit,
     * and custom faculty norms (8h default, 3h JDP, 4h JPR Pre-Fdn).
     *
     * @return array<string, mixed>
     */
    public function buildDailyAnalytics(
        string $scheduleDate,
        int|array|null $campusId = null,
        ?int $facultyId = null,
        bool $publishedOnly = false,
    ): array {
        $policy = OperationalPolicy::forDate($scheduleDate);
        $campusIdsFilter = is_array($campusId)
            ? array_values(array_unique(array_map('intval', $campusId)))
            : ($campusId !== null ? [(int) $campusId] : null);

        /** @var Collection<int, FacultyDprTask> $allTasks */
        $tasksQuery = FacultyDprTask::query()
            ->with(['faculty.homeCampus', 'substituteFaculty.homeCampus', 'monitoringLog.substituteFaculty.homeCampus', 'campus', 'creditCampus'])
            ->when($campusIdsFilter !== null, fn ($q) => $q->whereIn('campus_id', $campusIdsFilter !== [] ? $campusIdsFilter : [-1]))
            ->when($facultyId !== null, function ($q) use ($facultyId): void {
                $q->where(function ($sub) use ($facultyId): void {
                    $sub->where('faculty_id', $facultyId);
                    if (EffectiveSegmentResolver::hasSchema()) {
                        $sub->orWhereHas('activeSegments', fn ($sq) => $sq->where('assigned_faculty_id', $facultyId));
                    }
                });
            })
            ->when(
                $publishedOnly,
                fn ($q) => $q->where('status', ScheduleStatus::PUBLISHED->value),
                fn ($q) => $q->where('status', '!=', ScheduleStatus::CANCELLED->value),
            )
            ->orderBy('start_time');
        $allTasks = DateFilter::eq($tasksQuery, 'schedule_date', $scheduleDate)->get();
        EffectiveSegmentResolver::preloadActiveSegments($allTasks);

        /** @var Collection<int, Campus> $campuses */
        $campuses = Campus::query()
            ->when($campusIdsFilter !== null, fn ($q) => $q->whereIn('id', $campusIdsFilter !== [] ? $campusIdsFilter : [-1]))
            ->orderBy('sort_order')
            ->get()
            ->keyBy('id');

        // Also include shifted-in faculty (when task.faculty_id != assigned segment faculty_id).
        $tasksByFaculty = collect();
        $hasShiftSchema = EffectiveSegmentResolver::hasSchema();
        foreach ($allTasks as $t) {
            if ((bool) ($t->has_mid_lecture_shift ?? false) && $hasShiftSchema) {
                $segFacIds = [];
                foreach (EffectiveSegmentResolver::activeSegmentsForTask($t) as $seg) {
                    if ($seg['assigned_faculty_id'] !== null && ! in_array($seg['segment_kind'], [
                        \App\Models\FacultyDprTaskSegment::KIND_SELF_STUDY_REMAINDER,
                        \App\Models\FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER,
                    ], true)) {
                        $segFacIds[(int) $seg['assigned_faculty_id']] = true;
                    }
                }
                if ($facultyId !== null) {
                    if (isset($segFacIds[$facultyId])) {
                        $bucket = $tasksByFaculty->get($facultyId, collect());
                        $bucket->push($t);
                        $tasksByFaculty->put($facultyId, $bucket);
                    }
                } else {
                    foreach (array_keys($segFacIds) as $sfid) {
                        $bucket = $tasksByFaculty->get($sfid, collect());
                        $bucket->push($t);
                        $tasksByFaculty->put($sfid, $bucket);
                    }
                }
                continue;
            }
            $ownerFid = (int) $t->faculty_id;
            if ($ownerFid <= 0) {
                continue;
            }
            if ($facultyId !== null && $ownerFid !== $facultyId) {
                continue;
            }
            $bucket = $tasksByFaculty->get($ownerFid, collect());
            $bucket->push($t);
            $tasksByFaculty->put($ownerFid, $bucket);
        }
        $facultyAudits = [];
        $lowDutyList = [];

        $taskBreakdownMinutes = [];
        foreach (TaskTypeOption::dutyHourCountingCodes($scheduleDate) as $code) {
            $taskBreakdownMinutes[$code] = 0;
        }
        $totalCrossWingTransitMinutes = 0;

        /** @var Collection<int, Faculty> $allFaculty */
        $allFaculty = Faculty::query()
            ->excludeAdminAccounts()
            ->with('homeCampus')
            ->when($facultyId !== null, fn ($q) => $q->where('id', $facultyId))
            ->get()
            ->keyBy('id');

        $leaveMap = $this->leaveService->activeLeavesMapForDate($scheduleDate);
        FacultyNormSnapshot::preloadForFacultyIds($allFaculty->keys()->map(static fn ($id): int => (int) $id)->all());

        foreach ($tasksByFaculty as $facId => $tasks) {
            /** @var Faculty|null $faculty */
            $faculty = $allFaculty->get($facId);
            if ($faculty === null) {
                continue;
            }

            $dutyTasks = $tasks->filter(fn (FacultyDprTask $t): bool => TaskTypeOption::countsTowardDutyHoursFor($t->task_type, $scheduleDate));
            $effective = $this->breakService->analyzeDayTasks($tasks, $policy, $scheduleDate, (int) $facId);

            $campusCodes = $tasks->pluck('campus.code')->filter()->unique()->values()->all();
            $creditCampusCodes = $tasks->pluck('creditCampus.code')->filter()->unique()->values()->all();
            $hasClash = $tasks->contains(fn (FacultyDprTask $t): bool => $t->has_fac_clash || $t->has_room_clash || (bool) $t->has_batch_clash);

            $facLeave = $this->leaveService->matchLeaveFromMap($leaveMap, (int) $facId, null, $scheduleDate);
            $leaveWeight = $facLeave?->dayWeight() ?? 0.0;
            $normSnap = FacultyNormSnapshot::effectiveForFacultyOnDate($faculty, $scheduleDate);
            $effectiveNormMin = $normSnap['is_hod_excluded']
                ? 0
                : max(0, (int) round($normSnap['min_daily_duty_minutes'] * max(0.0, 1.0 - $leaveWeight)));

            $auditedForNorm = $normSnap['include_in_low_duty_audit'] && ! $normSnap['is_hod_excluded'] && $effectiveNormMin > 0;
            $deficitMinutes = $auditedForNorm
                ? max(0, $effectiveNormMin - $effective['admin_effective_working_minutes'])
                : 0;

            $category = null;
            if ($auditedForNorm && $deficitMinutes > 0) {
                $ratioThresholdA = max(1, (int) round($effectiveNormMin * 0.125));
                $ratioThresholdB = max(1, (int) round($effectiveNormMin * 0.03125));
                if ($deficitMinutes > $ratioThresholdA) {
                    $category = 'A';
                } elseif ($deficitMinutes > $ratioThresholdB) {
                    $category = 'B';
                } else {
                    $category = 'C';
                }
            }

            if ($auditedForNorm) {
                foreach ($effective['by_type_minutes'] as $typeKey => $mins) {
                    $taskBreakdownMinutes[$typeKey] = ($taskBreakdownMinutes[$typeKey] ?? 0) + $mins;
                }
                $totalCrossWingTransitMinutes += (int) ($effective['cross_wing_transit_minutes'] ?? 0);
            }

            $totalDutyMinutes = $effective['active_unique_minutes'] + (int) ($effective['cross_wing_transit_minutes'] ?? 0);

            $row = [
                'faculty_id' => $faculty->id,
                'emp_code' => $faculty->emp_code,
                'faculty_code' => $faculty->faculty_code,
                'name' => $faculty->name,
                'subject' => $faculty->subject,
                'home_campus' => $faculty->homeCampus?->code,
                'scheduled_campuses' => $campusCodes,
                'credit_campuses' => $creditCampusCodes,
                'is_multi_wing' => $effective['is_multi_wing'],
                'cross_wing_hops' => $effective['cross_wing_hops'],
                'task_count' => $dutyTasks->count(),
                'raw_scheduled_minutes' => $effective['raw_minutes'],
                'pure_class_minutes' => $effective['active_unique_minutes'],
                'overlap_deducted_minutes' => $effective['overlap_deducted_minutes'],
                'gap_credit_minutes' => 0,
                'lunch_travel_minutes' => (int) ($effective['lunch_travel_minutes'] ?? 0),
                'direct_travel_minutes' => (int) ($effective['direct_travel_minutes'] ?? 0),
                'cross_wing_transit_minutes' => (int) ($effective['cross_wing_transit_minutes'] ?? 0),
                'room_break_minutes' => 0,
                'free_gap_minutes' => (int) ($effective['free_gap_minutes'] ?? 0),
                'excluded_pre_lunch_minutes' => 0,
                'excess_uncredited_minutes' => 0,
                'effective_duty_minutes' => $totalDutyMinutes,
                'effective_duty_hours' => round($totalDutyMinutes / 60, 2),
                'norm_minutes' => $effectiveNormMin,
                'base_norm_minutes' => $normSnap['min_daily_duty_minutes'],
                'on_leave' => $facLeave !== null,
                'leave_type' => $facLeave?->leave_type,
                'leave_scope' => $facLeave?->leave_scope,
                'leave_scope_label' => $facLeave?->scopeLabel(),
                'deficit_minutes' => $deficitMinutes,
                'deficit_hours' => round($deficitMinutes / 60, 2),
                'low_duty_category' => $category,
                'audited_for_norm' => $auditedForNorm,
                'is_hod_excluded' => $normSnap['is_hod_excluded'],
                'monitoring_enabled' => $normSnap['monitoring_enabled'],
                'has_clash' => $hasClash,
            ];

            $facultyAudits[] = $row;
            if ($category !== null) {
                $lowDutyList[] = $row;
            }
        }

        // Campus-wise breakdown using explicit credit_campus_id (execution campus for recordings)
        $campusSummary = [];
        foreach ($campuses as $campus) {
            $scheduledTasks = $allTasks->where('campus_id', $campus->id);
            $creditedTasks = $allTasks->where('credit_campus_id', $campus->id)
                ->filter(fn (FacultyDprTask $t): bool => TaskTypeOption::countsTowardDutyHoursFor($t->task_type, $scheduleDate));

            $campusUniqueFacIds = [];
            foreach ($creditedTasks as $ct) {
                if ((bool) ($ct->has_mid_lecture_shift ?? false) && $hasShiftSchema) {
                    foreach (EffectiveSegmentResolver::activeSegmentsForTask($ct) as $seg) {
                        if ($seg['assigned_faculty_id'] !== null && ! in_array($seg['segment_kind'], [
                            \App\Models\FacultyDprTaskSegment::KIND_SELF_STUDY_REMAINDER,
                            \App\Models\FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER,
                        ], true)) {
                            $campusUniqueFacIds[(int) $seg['assigned_faculty_id']] = true;
                        }
                    }
                } else {
                    $effId = (int) ($ct->monitoringLog?->substitute_faculty_id ?? $ct->substitute_faculty_id ?? $ct->faculty_id ?? 0);
                    if ($effId > 0) {
                        $campusUniqueFacIds[$effId] = true;
                    }
                }
            }

            $campusSummary[] = [
                'campus_id' => $campus->id,
                'campus_code' => $campus->code,
                'campus_name' => $campus->name,
                'scheduled_tasks' => $scheduledTasks->count(),
                'offline_classes' => $scheduledTasks->where('task_type', 'OFFLINE_CLASS')->count(),
                'video_recordings' => $creditedTasks->where('task_type', 'VIDEO_RECORDING')->count(),
                'credit_hours' => round(EffectiveSegmentResolver::scheduledMinutesForTasks($creditedTasks) / 60, 2),
                'unique_faculty_count' => count($campusUniqueFacIds),
                'faculty_clash_count' => $scheduledTasks->where('has_fac_clash', true)->count(),
                'room_clash_count' => $scheduledTasks->where('has_room_clash', true)->count(),
                'batch_clash_count' => $scheduledTasks->where('has_batch_clash', true)->count(),
            ];
        }

        usort($lowDutyList, fn (array $a, array $b): int => $b['deficit_minutes'] <=> $a['deficit_minutes']);

        $auditedRows = array_values(array_filter($facultyAudits, fn (array $r): bool => $r['audited_for_norm']));
        $auditedCount = count($auditedRows);
        $totalAuditedMinutes = array_sum(array_column($auditedRows, 'effective_duty_minutes'));

        return [
            'schedule_date' => $scheduleDate,
            'wing_break_analysis' => $this->breakService->buildPeriodReport($allTasks, $policy, $scheduleDate),
            'headline' => [
                'unique_human_faculty_scheduled' => count($facultyAudits),
                'audited_faculty_count' => $auditedCount,
                'total_tasks' => $allTasks->count(),
                'total_offline_classes' => $allTasks->where('task_type', 'OFFLINE_CLASS')->count(),
                'total_video_recordings' => $allTasks->where('task_type', 'VIDEO_RECORDING')->count(),
                'average_duty_hours' => $auditedCount > 0 ? round(($totalAuditedMinutes / 60) / $auditedCount, 2) : 0,
                'total_audited_duty_hours' => round($totalAuditedMinutes / 60, 2),
                'low_duty_faculty_count' => count($lowDutyList),
                'faculty_clash_tasks' => $allTasks->where('has_fac_clash', true)->count(),
                'room_clash_tasks' => $allTasks->where('has_room_clash', true)->count(),
                'batch_clash_tasks' => $allTasks->where('has_batch_clash', true)->count(),
            ],
            'task_breakdown_hours' => array_merge(
                array_map(fn (int $m): float => round($m / 60, 2), $taskBreakdownMinutes),
                [
                    'CROSS_WING_TRANSFER' => round($totalCrossWingTransitMinutes / 60, 2),
                ],
            ),
            'campus_summary' => $campusSummary,
            'low_duty_defaulters' => $lowDutyList,
            'faculty_audits' => $facultyAudits,
        ];
    }
}
