<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MonitoringStatus;
use App\Enums\ObjectionStatus;
use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\FacultyDprTask;
use App\Models\PunctualityObjection;
use App\Models\User;
use App\Support\RoomFloorResolver;
use Carbon\Carbon;
use Illuminate\Support\Collection;

final class FloorAccountabilityReportService
{
    private const TIMEZONE = 'Asia/Kolkata';

    /**
     * Build a weekly accountability report for a Floor / House Incharge (or all Floor Incharges for Head/Admin).
     *
     * Strictly strips all teacher identities (faculty names, codes, reason text) for FLOOR_INCHARGE viewers.
     *
     * @return array<string, mixed>
     */
    public function buildWeeklyReport(
        User $viewer,
        ?string $referenceDate = null,
        ?int $targetFloorUserId = null,
    ): array {
        $viewer->loadMissing(['campus', 'assignedBuilding']);
        $nowIst = now(self::TIMEZONE);
        $anchorDate = $referenceDate ?: $nowIst->toDateString();

        $anchorCarbon = Carbon::createFromFormat('Y-m-d', $anchorDate, self::TIMEZONE)
            ?: Carbon::parse($anchorDate, self::TIMEZONE);
        $weekStart = $anchorCarbon->copy()->startOfWeek(Carbon::MONDAY);
        $weekEnd = $weekStart->copy()->addDays(6);

        $isFloorViewer = $viewer->isFloorIncharge() && ! $viewer->isSuperAdmin() && ! $viewer->hasPermission('reports_all_faculty', 'audit_alerts');

        $floorUsers = User::query()
            ->with(['campus', 'assignedBuilding'])
            ->where('role', UserRole::FLOOR_INCHARGE->value)
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();

        $weekTasks = FacultyDprTask::query()
            ->with(['building', 'room', 'monitoringLog'])
            ->whereDate('schedule_date', '>=', $weekStart->toDateString())
            ->whereDate('schedule_date', '<=', $weekEnd->toDateString())
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->where('task_type', '!=', TaskType::LUNCH_BREAK->value)
            ->whereHas('faculty', fn ($q) => $q->where('monitoring_enabled', true))
            ->orderBy('schedule_date')
            ->orderBy('start_time')
            ->get();

        $taskIds = $weekTasks->pluck('id')->all();
        $objectionsByTaskId = $taskIds === []
            ? collect()
            : PunctualityObjection::query()
                ->whereIn('dpr_task_id', $taskIds)
                ->get()
                ->groupBy('dpr_task_id');

        if ($isFloorViewer) {
            $summary = $this->summarizeForFloorUser(
                floorUser: $viewer,
                weekStart: $weekStart,
                weekEnd: $weekEnd,
                weekTasks: $weekTasks,
                objectionsByTaskId: $objectionsByTaskId,
                nowIst: $nowIst,
            );

            return [
                'viewer_mode' => 'FLOOR_INCHARGE_ANONYMOUS',
                'teacher_identities_redacted' => true,
                'week_start' => $weekStart->toDateString(),
                'week_end' => $weekEnd->toDateString(),
                'week_label' => $weekStart->format('d M').' – '.$weekEnd->format('d M Y'),
                'selected_incharge' => $summary['incharge'],
                'kpis' => $summary['kpis'],
                'daily_rows' => $summary['daily_rows'],
                'floor_incharges_comparison' => [],
            ];
        }

        $comparison = $floorUsers->map(function (User $fi) use ($weekStart, $weekEnd, $weekTasks, $objectionsByTaskId, $nowIst): array {
            $res = $this->summarizeForFloorUser($fi, $weekStart, $weekEnd, $weekTasks, $objectionsByTaskId, $nowIst);

            return [
                'incharge' => $res['incharge'],
                'kpis' => $res['kpis'],
            ];
        })->values()->all();

        $selectedUser = $targetFloorUserId !== null
            ? $floorUsers->firstWhere('id', $targetFloorUserId)
            : $floorUsers->first();

        if ($selectedUser === null) {
            return [
                'viewer_mode' => 'ADMIN_ALL_FLOORS',
                'teacher_identities_redacted' => true,
                'week_start' => $weekStart->toDateString(),
                'week_end' => $weekEnd->toDateString(),
                'week_label' => $weekStart->format('d M').' – '.$weekEnd->format('d M Y'),
                'selected_incharge' => null,
                'kpis' => $this->emptyKpis(),
                'daily_rows' => [],
                'floor_incharges_comparison' => [],
            ];
        }

        $selectedSummary = $this->summarizeForFloorUser(
            floorUser: $selectedUser,
            weekStart: $weekStart,
            weekEnd: $weekEnd,
            weekTasks: $weekTasks,
            objectionsByTaskId: $objectionsByTaskId,
            nowIst: $nowIst,
        );

        return [
            'viewer_mode' => 'ADMIN_ALL_FLOORS',
            'teacher_identities_redacted' => true,
            'week_start' => $weekStart->toDateString(),
            'week_end' => $weekEnd->toDateString(),
            'week_label' => $weekStart->format('d M').' – '.$weekEnd->format('d M Y'),
            'selected_incharge' => $selectedSummary['incharge'],
            'kpis' => $selectedSummary['kpis'],
            'daily_rows' => $selectedSummary['daily_rows'],
            'floor_incharges_comparison' => $comparison,
        ];
    }

    /**
     * @param  Collection<int, FacultyDprTask>  $weekTasks
     * @param  Collection<int, Collection<int, PunctualityObjection>>  $objectionsByTaskId
     * @return array{incharge: array<string, mixed>, kpis: array<string, mixed>, daily_rows: list<array<string, mixed>>}
     */
    private function summarizeForFloorUser(
        User $floorUser,
        Carbon $weekStart,
        Carbon $weekEnd,
        Collection $weekTasks,
        Collection $objectionsByTaskId,
        Carbon $nowIst,
    ): array {
        $scopedTasks = $weekTasks->filter(function (FacultyDprTask $t) use ($floorUser): bool {
            $log = $t->monitoringLog;
            if ($log !== null && $log->logged_by_user_id === $floorUser->id) {
                return true;
            }
            if ($floorUser->campus_id !== null && $t->campus_id !== $floorUser->campus_id) {
                return false;
            }
            if ($floorUser->assigned_building_id !== null && $t->building_id !== $floorUser->assigned_building_id) {
                return false;
            }
            if ($floorUser->assigned_floor !== null && trim($floorUser->assigned_floor) !== '') {
                $taskFloor = $t->room?->floor_label
                    ?? RoomFloorResolver::resolve($t->building?->code, $t->room?->room_no)['floor_label'];

                return $taskFloor === trim($floorUser->assigned_floor);
            }

            return true;
        })->values();

        $totalAssigned = 0;
        $elapsedCount = 0;
        $submittedComplete = 0;
        $notSubmitted = 0;
        $missingExit = 0;
        $missedBeforeNextClass = 0;
        $resolutionsTotal = 0;
        $timingObjections = 0;
        $statusObjections = 0;
        $scheduleObjections = 0;
        $creditDisputes = 0;
        $approvedCorrections = 0;
        $pendingObjections = 0;
        $rejectedObjections = 0;

        $tasksByDate = $scopedTasks->groupBy(fn (FacultyDprTask $t): string => $t->schedule_date->toDateString());
        $dailyRows = [];

        $cursor = $weekStart->copy();
        while ($cursor->lessThanOrEqualTo($weekEnd)) {
            $dStr = $cursor->toDateString();
            /** @var Collection<int, FacultyDprTask> $dayTasks */
            $dayTasks = $tasksByDate->get($dStr, collect());

            $dayAssigned = $dayTasks->count();
            $daySubmittedComplete = 0;
            $dayNotSubmitted = 0;
            $dayMissingExit = 0;
            $dayMissedBeforeNext = 0;
            $dayResolutions = 0;
            $dayTimingObj = 0;

            $latestScheduledStartOnDay = $dayTasks->max('start_time');

            foreach ($dayTasks as $t) {
                $totalAssigned++;
                $taskEndAt = Carbon::createFromFormat('Y-m-d H:i:s', $dStr.' '.substr((string) $t->end_time, 0, 8), self::TIMEZONE);
                $hasEnded = $taskEndAt !== false && $nowIst->greaterThan($taskEndAt);
                if ($hasEnded) {
                    $elapsedCount++;
                }

                $log = $t->monitoringLog;
                if ($log === null) {
                    if ($hasEnded) {
                        $notSubmitted++;
                        $dayNotSubmitted++;
                        if ($latestScheduledStartOnDay !== null && $t->end_time <= $latestScheduledStartOnDay) {
                            $nextTaskStarted = $dayTasks->contains(function (FacultyDprTask $other) use ($t, $dStr, $nowIst): bool {
                                if ($other->start_time < $t->end_time || $other->id === $t->id) {
                                    return false;
                                }
                                $otherStartAt = Carbon::createFromFormat('Y-m-d H:i:s', $dStr.' '.substr((string) $other->start_time, 0, 8), self::TIMEZONE);

                                return $otherStartAt !== false && $nowIst->greaterThanOrEqualTo($otherStartAt);
                            });
                            if ($nextTaskStarted) {
                                $missedBeforeNextClass++;
                                $dayMissedBeforeNext++;
                            }
                        }
                    }
                } else {
                    $isExitMissing = $log->status === MonitoringStatus::HELD && $log->actual_out_time === null;
                    if ($isExitMissing) {
                        if ($hasEnded) {
                            $missingExit++;
                            $dayMissingExit++;
                        }
                    } else {
                        $submittedComplete++;
                        $daySubmittedComplete++;
                    }

                    if ($log->missed_before_next_class) {
                        $missedBeforeNextClass++;
                        $dayMissedBeforeNext++;
                    } elseif ($isExitMissing && $hasEnded) {
                        $nextTaskStarted = $dayTasks->contains(function (FacultyDprTask $other) use ($t, $dStr, $nowIst): bool {
                            if ($other->start_time < $t->end_time || $other->id === $t->id) {
                                return false;
                            }
                            $otherStartAt = Carbon::createFromFormat('Y-m-d H:i:s', $dStr.' '.substr((string) $other->start_time, 0, 8), self::TIMEZONE);

                            return $otherStartAt !== false && $nowIst->greaterThanOrEqualTo($otherStartAt);
                        });
                        if ($nextTaskStarted) {
                            $missedBeforeNextClass++;
                            $dayMissedBeforeNext++;
                        }
                    }
                }

                /** @var Collection<int, PunctualityObjection> $taskObjs */
                $taskObjs = $objectionsByTaskId->get($t->id, collect());
                foreach ($taskObjs as $obj) {
                    $resolutionsTotal++;
                    $dayResolutions++;
                    if ($obj->resolution_type === 'TIMING_ERROR') {
                        $timingObjections++;
                        $dayTimingObj++;
                    } elseif ($obj->resolution_type === 'STATUS_ERROR') {
                        $statusObjections++;
                    } elseif ($obj->resolution_type === 'SCHEDULE_ERROR') {
                        $scheduleObjections++;
                    } elseif ($obj->resolution_type === 'CREDIT_DISPUTE') {
                        $creditDisputes++;
                    }

                    if ($obj->status === ObjectionStatus::CCTV_VERIFIED_APPROVED) {
                        $approvedCorrections++;
                    } elseif ($obj->status === ObjectionStatus::CCTV_VERIFIED_REJECTED) {
                        $rejectedObjections++;
                    } else {
                        $pendingObjections++;
                    }
                }
            }

            $dailyRows[] = [
                'date' => $dStr,
                'day_name' => $cursor->format('D'),
                'assigned_slots' => $dayAssigned,
                'submitted_complete' => $daySubmittedComplete,
                'not_submitted' => $dayNotSubmitted,
                'missing_exit' => $dayMissingExit,
                'missed_before_next_class' => $dayMissedBeforeNext,
                'resolutions_count' => $dayResolutions,
                'timing_objections_count' => $dayTimingObj,
            ];

            $cursor->addDay();
        }

        $missedDenominator = max(1, $elapsedCount);
        $compliancePct = $elapsedCount > 0
            ? round((max(0, $elapsedCount - ($notSubmitted + $missingExit)) / $missedDenominator) * 100, 1)
            : 100.0;

        $loggedDenominator = max(1, $submittedComplete + $missingExit);
        $accuracyPct = ($submittedComplete + $missingExit) > 0
            ? round((max(0, ($submittedComplete + $missingExit) - $approvedCorrections) / $loggedDenominator) * 100, 1)
            : 100.0;

        return [
            'incharge' => [
                'id' => $floorUser->id,
                'name' => $floorUser->name,
                'campus_code' => $floorUser->campus?->code,
                'building_code' => $floorUser->assignedBuilding?->code,
                'floor_label' => $floorUser->assigned_floor ?: 'All Floors',
                'is_active' => (bool) $floorUser->is_active,
            ],
            'kpis' => [
                'total_assigned_slots' => $totalAssigned,
                'elapsed_slots' => $elapsedCount,
                'completed_submissions_count' => $submittedComplete,
                'not_submitted_count' => $notSubmitted,
                'missing_exit_count' => $missingExit,
                'missed_before_next_class_count' => $missedBeforeNextClass,
                'resolutions_raised_count' => $resolutionsTotal,
                'timing_objections_count' => $timingObjections,
                'status_objections_count' => $statusObjections,
                'schedule_objections_count' => $scheduleObjections,
                'credit_disputes_count' => $creditDisputes,
                'approved_corrections_count' => $approvedCorrections,
                'pending_objections_count' => $pendingObjections,
                'rejected_objections_count' => $rejectedObjections,
                'compliance_rate_pct' => $compliancePct,
                'accuracy_rate_pct' => $accuracyPct,
            ],
            'daily_rows' => $dailyRows,
        ];
    }

    /**
     * @return array<string, int|float>
     */
    private function emptyKpis(): array
    {
        return [
            'total_assigned_slots' => 0,
            'elapsed_slots' => 0,
            'completed_submissions_count' => 0,
            'not_submitted_count' => 0,
            'missing_exit_count' => 0,
            'missed_before_next_class_count' => 0,
            'resolutions_raised_count' => 0,
            'timing_objections_count' => 0,
            'status_objections_count' => 0,
            'schedule_objections_count' => 0,
            'credit_disputes_count' => 0,
            'approved_corrections_count' => 0,
            'pending_objections_count' => 0,
            'rejected_objections_count' => 0,
            'compliance_rate_pct' => 100.0,
            'accuracy_rate_pct' => 100.0,
        ];
    }
}
