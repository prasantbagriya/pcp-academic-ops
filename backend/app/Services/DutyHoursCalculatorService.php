<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use Illuminate\Support\Collection;

final class DutyHoursCalculatorService
{
    public function __construct(private readonly ClashDetectionService $clashService) {}

    /**
     * Global human-level duty audit across ALL campuses (deduplicated by emp_code/faculty_id),
     * applying priority order (Class > Recording > DC > SMDP > Other), <= 15m gap credit,
     * and custom faculty norms (8h default, 3h JDP, 4h JPR Pre-Fdn).
     *
     * @return array<string, mixed>
     */
    public function buildDailyAnalytics(string $scheduleDate): array
    {
        /** @var Collection<int, FacultyDprTask> $allTasks */
        $allTasks = FacultyDprTask::query()
            ->with(['faculty.homeCampus', 'campus', 'creditCampus'])
            ->whereDate('schedule_date', $scheduleDate)
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->orderBy('start_time')
            ->get();

        /** @var Collection<int, Campus> $campuses */
        $campuses = Campus::query()->orderBy('sort_order')->get()->keyBy('id');

        $tasksByFaculty = $allTasks->groupBy('faculty_id');
        $facultyAudits = [];
        $lowDutyList = [];

        $taskBreakdownMinutes = [
            TaskType::OFFLINE_CLASS->value => 0,
            TaskType::DOUBT_CLEARING->value => 0,
            TaskType::SMDP->value => 0,
            TaskType::VIDEO_RECORDING->value => 0,
            TaskType::OTHER_DUTY->value => 0,
            TaskType::TRANSIT->value => 0,
            TaskType::SELF_REPORTING->value => 0,
        ];
        $totalGapMinutes = 0;

        /** @var Collection<int, Faculty> $allFaculty */
        $allFaculty = Faculty::query()->with('homeCampus')->get()->keyBy('id');

        foreach ($tasksByFaculty as $facId => $tasks) {
            /** @var Faculty|null $faculty */
            $faculty = $allFaculty->get($facId);
            if ($faculty === null) {
                continue;
            }

            $dutyTasks = $tasks->filter(fn (FacultyDprTask $t): bool => $t->task_type->countsTowardDutyHours());
            $effective = $this->calculateMergedDuty($dutyTasks);

            $campusCodes = $tasks->pluck('campus.code')->filter()->unique()->values()->all();
            $creditCampusCodes = $tasks->pluck('creditCampus.code')->filter()->unique()->values()->all();
            $hasClash = $tasks->contains(fn (FacultyDprTask $t): bool => $t->has_fac_clash || $t->has_room_clash);

            $auditedForNorm = $faculty->include_in_low_duty_audit && ! $faculty->is_hod_excluded;
            $deficitMinutes = $auditedForNorm
                ? max(0, $faculty->min_daily_duty_minutes - $effective['effective_minutes'])
                : 0;

            $category = null;
            if ($auditedForNorm && $deficitMinutes > 0) {
                if ($effective['effective_minutes'] < 420) {
                    $category = 'A';
                } elseif ($effective['effective_minutes'] < 465) {
                    $category = 'B';
                } else {
                    $category = 'C';
                }
            }

            if ($auditedForNorm) {
                foreach ($effective['by_type_minutes'] as $typeKey => $mins) {
                    if (array_key_exists($typeKey, $taskBreakdownMinutes)) {
                        $taskBreakdownMinutes[$typeKey] += $mins;
                    }
                }
                $totalGapMinutes += $effective['gap_credit_minutes'];
            }

            $row = [
                'faculty_id' => $faculty->id,
                'emp_code' => $faculty->emp_code,
                'faculty_code' => $faculty->faculty_code,
                'name' => $faculty->name,
                'subject' => $faculty->subject,
                'home_campus' => $faculty->homeCampus?->code,
                'scheduled_campuses' => $campusCodes,
                'credit_campuses' => $creditCampusCodes,
                'task_count' => $dutyTasks->count(),
                'raw_scheduled_minutes' => $effective['raw_minutes'],
                'overlap_deducted_minutes' => $effective['overlap_deducted_minutes'],
                'gap_credit_minutes' => $effective['gap_credit_minutes'],
                'effective_duty_minutes' => $effective['effective_minutes'],
                'effective_duty_hours' => round($effective['effective_minutes'] / 60, 2),
                'norm_minutes' => $faculty->min_daily_duty_minutes,
                'deficit_minutes' => $deficitMinutes,
                'deficit_hours' => round($deficitMinutes / 60, 2),
                'low_duty_category' => $category,
                'audited_for_norm' => $auditedForNorm,
                'is_hod_excluded' => $faculty->is_hod_excluded,
                'monitoring_enabled' => $faculty->monitoring_enabled,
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
                ->filter(fn (FacultyDprTask $t): bool => $t->task_type->countsTowardDutyHours());

            $campusSummary[] = [
                'campus_id' => $campus->id,
                'campus_code' => $campus->code,
                'campus_name' => $campus->name,
                'scheduled_tasks' => $scheduledTasks->count(),
                'offline_classes' => $scheduledTasks->where('task_type', TaskType::OFFLINE_CLASS)->count(),
                'video_recordings' => $creditedTasks->where('task_type', TaskType::VIDEO_RECORDING)->count(),
                'credit_hours' => round($creditedTasks->sum('duration_minutes') / 60, 2),
                'unique_faculty_count' => $creditedTasks->pluck('faculty_id')->unique()->count(),
                'faculty_clash_count' => $scheduledTasks->where('has_fac_clash', true)->count(),
                'room_clash_count' => $scheduledTasks->where('has_room_clash', true)->count(),
            ];
        }

        usort($lowDutyList, fn (array $a, array $b): int => $b['deficit_minutes'] <=> $a['deficit_minutes']);

        $auditedRows = array_values(array_filter($facultyAudits, fn (array $r): bool => $r['audited_for_norm']));
        $auditedCount = count($auditedRows);
        $totalAuditedMinutes = array_sum(array_column($auditedRows, 'effective_duty_minutes'));

        return [
            'schedule_date' => $scheduleDate,
            'headline' => [
                'unique_human_faculty_scheduled' => count($facultyAudits),
                'audited_faculty_count' => $auditedCount,
                'total_tasks' => $allTasks->count(),
                'total_offline_classes' => $allTasks->where('task_type', TaskType::OFFLINE_CLASS)->count(),
                'total_video_recordings' => $allTasks->where('task_type', TaskType::VIDEO_RECORDING)->count(),
                'average_duty_hours' => $auditedCount > 0 ? round(($totalAuditedMinutes / 60) / $auditedCount, 2) : 0,
                'total_audited_duty_hours' => round($totalAuditedMinutes / 60, 2),
                'low_duty_faculty_count' => count($lowDutyList),
                'faculty_clash_tasks' => $allTasks->where('has_fac_clash', true)->count(),
                'room_clash_tasks' => $allTasks->where('has_room_clash', true)->count(),
            ],
            'task_breakdown_hours' => array_merge(
                array_map(fn (int $m): float => round($m / 60, 2), $taskBreakdownMinutes),
                ['GAP_CREDIT_TRANSIT' => round($totalGapMinutes / 60, 2)],
            ),
            'campus_summary' => $campusSummary,
            'low_duty_defaulters' => $lowDutyList,
            'faculty_audits' => $facultyAudits,
        ];
    }

    /**
     * Sweep-line interval merger applying priority rank when intervals overlap and granting <= 15m gap credits.
     *
     * @param  Collection<int, FacultyDprTask>  $tasks
     * @return array{
     *   raw_minutes: int,
     *   overlap_deducted_minutes: int,
     *   gap_credit_minutes: int,
     *   effective_minutes: int,
     *   by_type_minutes: array<string, int>
     * }
     */
    private function calculateMergedDuty(Collection $tasks): array
    {
        if ($tasks->isEmpty()) {
            return [
                'raw_minutes' => 0,
                'overlap_deducted_minutes' => 0,
                'gap_credit_minutes' => 0,
                'effective_minutes' => 0,
                'by_type_minutes' => [],
            ];
        }

        $segments = [];
        $rawMinutes = 0;

        foreach ($tasks as $task) {
            $s = $this->clashService->toMinutes((string) $task->start_time);
            $e = $this->clashService->toMinutes((string) $task->end_time);
            if ($e <= $s) {
                continue;
            }
            $rawMinutes += ($e - $s);
            $segments[] = [
                'start' => $s,
                'end' => $e,
                'type' => $task->task_type->value,
                'priority' => $task->task_type->priorityRank(),
            ];
        }

        if ($segments === []) {
            return [
                'raw_minutes' => 0,
                'overlap_deducted_minutes' => 0,
                'gap_credit_minutes' => 0,
                'effective_minutes' => 0,
                'by_type_minutes' => [],
            ];
        }

        // Minute-by-minute priority attribution (exact for 1,440 minutes/day max)
        $minuteWinner = [];
        foreach ($segments as $seg) {
            for ($m = $seg['start']; $m < $seg['end']; $m++) {
                if (! isset($minuteWinner[$m]) || $seg['priority'] < $minuteWinner[$m]['priority']) {
                    $minuteWinner[$m] = ['type' => $seg['type'], 'priority' => $seg['priority']];
                }
            }
        }

        $byType = [];
        foreach ($minuteWinner as $winner) {
            $byType[$winner['type']] = ($byType[$winner['type']] ?? 0) + 1;
        }
        $uniqueTaskMinutes = count($minuteWinner);

        // Merge intervals to grant <= 15m gaps between active tasks
        usort($segments, fn (array $a, array $b): int => [$a['start'], $a['end']] <=> [$b['start'], $b['end']]);
        $merged = [];
        foreach ($segments as $seg) {
            if ($merged === []) {
                $merged[] = [$seg['start'], $seg['end']];

                continue;
            }
            $lastIdx = count($merged) - 1;
            if ($seg['start'] <= $merged[$lastIdx][1]) {
                $merged[$lastIdx][1] = max($merged[$lastIdx][1], $seg['end']);
            } else {
                $merged[] = [$seg['start'], $seg['end']];
            }
        }

        $gapCreditMinutes = 0;
        for ($i = 1; $i < count($merged); $i++) {
            $gap = $merged[$i][0] - $merged[$i - 1][1];
            if ($gap > 0 && $gap <= 15) {
                $gapCreditMinutes += $gap;
            }
        }

        return [
            'raw_minutes' => $rawMinutes,
            'overlap_deducted_minutes' => max(0, $rawMinutes - $uniqueTaskMinutes),
            'gap_credit_minutes' => $gapCreditMinutes,
            'effective_minutes' => $uniqueTaskMinutes + $gapCreditMinutes,
            'by_type_minutes' => $byType,
        ];
    }
}
