<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Models\FacultyDprTask;
use App\Models\OperationalPolicy;
use App\Support\DateFilter;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

final class ResolutionWindowService
{
    private const TIMEZONE = 'Asia/Kolkata';

    private ?bool $hasPoliciesTable = null;

    private ?bool $hasEodCutoffCol = null;

    private ?bool $hasEodModeCol = null;

    private ?bool $hasEodGraceCol = null;

    private ?bool $hasDprTasksTable = null;

    /** @var array<string, OperationalPolicy|null> */
    private array $policyMemo = [];

    /**
     * Weekly cycle: Monday to Sunday.
     * Teacher resolution requests remain enabled until the following Monday 23:59:59 IST.
     * Once that next Monday passes, the entire week's data is finalized/locked.
     *
     * @return array{
     *   schedule_date: string,
     *   day_name: string,
     *   week_start: string,
     *   week_end: string,
     *   week_label: string,
     *   resolution_deadline: string,
     *   resolution_deadline_label: string,
     *   is_finalized: bool,
     *   can_submit_resolution: bool,
     *   deadline_carbon: Carbon
     * }
     */
    public function windowForDate(string $scheduleDate, ?Carbon $referenceNow = null): array
    {
        $date = Carbon::createFromFormat('Y-m-d', $scheduleDate, self::TIMEZONE)
            ?: Carbon::parse($scheduleDate, self::TIMEZONE);

        $weekStart = $date->copy()->startOfWeek(Carbon::MONDAY);
        $weekEnd = $weekStart->copy()->addDays(6)->endOfDay();
        $deadline = $weekStart->copy()->addDays(7)->endOfDay();

        $now = ($referenceNow ?? now(self::TIMEZONE))->copy()->setTimezone(self::TIMEZONE);
        $isFinalized = $now->greaterThan($deadline);

        return [
            'schedule_date' => $date->toDateString(),
            'day_name' => $date->format('l'),
            'week_start' => $weekStart->toDateString(),
            'week_end' => $weekEnd->toDateString(),
            'week_label' => $weekStart->format('d M').' – '.$weekEnd->format('d M Y'),
            'resolution_deadline' => $deadline->toIso8601String(),
            'resolution_deadline_label' => $deadline->format('D, d M Y (h:i A').' IST)',
            'is_finalized' => $isFinalized,
            'can_submit_resolution' => ! $isFinalized,
            'deadline_carbon' => $deadline,
        ];
    }

    /**
     * Teacher Daily DPR/EOD filing window.
     * Supports:
     *  - FIXED_CUTOFF: same calendar day until `operational_policies.eod_on_time_cutoff` (default 23:59 IST)
     *  - AFTER_LAST_CLASS: teacher's last active non-break class `end_time` + `eod_after_last_class_minutes`
     *    (falls back to `eod_on_time_cutoff` when the teacher has no active classes scheduled that day).
     *
     * @return array{
     *     schedule_date: string,
     *     is_same_day: bool,
     *     is_future_day: bool,
     *     is_late_window: bool,
     *     late_by_minutes: int,
     *     can_edit_eod: bool,
     *     is_locked: bool,
     *     deadline_mode: string,
     *     grace_after_last_class_minutes: int,
     *     last_class_end_time: ?string,
     *     cutoff_time: string,
     *     eod_deadline: string,
     *     eod_deadline_label: string,
     *     server_now: string,
     * }
     */
    public function eodWindowForDate(
        string $scheduleDate,
        ?Carbon $referenceNow = null,
        ?int $facultyId = null,
        ?string $precomputedLastClassEnd = null,
    ): array {
        $now = ($referenceNow ? $referenceNow->copy() : Carbon::now(self::TIMEZONE))
            ->setTimezone(self::TIMEZONE);
        $day = (Carbon::createFromFormat('Y-m-d', $scheduleDate, self::TIMEZONE)
            ?: Carbon::parse($scheduleDate, self::TIMEZONE))->startOfDay();
        $dateStr = $day->toDateString();

        $this->hasPoliciesTable ??= Schema::hasTable('operational_policies');
        $this->hasEodCutoffCol ??= $this->hasPoliciesTable && Schema::hasColumn('operational_policies', 'eod_on_time_cutoff');
        $this->hasEodModeCol ??= $this->hasPoliciesTable && Schema::hasColumn('operational_policies', 'eod_deadline_mode');
        $this->hasEodGraceCol ??= $this->hasPoliciesTable && Schema::hasColumn('operational_policies', 'eod_after_last_class_minutes');
        $this->hasDprTasksTable ??= Schema::hasTable('faculty_dpr_tasks');

        if ($this->hasPoliciesTable && ! array_key_exists($dateStr, $this->policyMemo)) {
            $this->policyMemo[$dateStr] = OperationalPolicy::forDate($dateStr);
        }
        $policy = $this->hasPoliciesTable ? ($this->policyMemo[$dateStr] ?? null) : null;
        $rawCutoff = ($policy !== null && $this->hasEodCutoffCol)
            ? (string) ($policy->eod_on_time_cutoff ?? '23:59')
            : '23:59';
        $cutoffTime = preg_match('/^\d{2}:\d{2}$/', $rawCutoff) === 1 ? $rawCutoff : '23:59';

        $deadlineMode = ($policy !== null && $this->hasEodModeCol)
            ? strtoupper(trim((string) ($policy->eod_deadline_mode ?: 'FIXED_CUTOFF')))
            : 'FIXED_CUTOFF';
        if (! in_array($deadlineMode, ['FIXED_CUTOFF', 'AFTER_LAST_CLASS'], true)) {
            $deadlineMode = 'FIXED_CUTOFF';
        }
        $graceMinutes = ($policy !== null && $this->hasEodGraceCol)
            ? max(5, min(720, (int) ($policy->eod_after_last_class_minutes ?? 60)))
            : 60;

        $lastClassEnd = null;
        if ($precomputedLastClassEnd !== null && preg_match('/^\d{2}:\d{2}/', $precomputedLastClassEnd) === 1) {
            $lastClassEnd = substr($precomputedLastClassEnd, 0, 5);
        } elseif ($deadlineMode === 'AFTER_LAST_CLASS' && $facultyId !== null && $facultyId > 0 && $this->hasDprTasksTable) {
            $lastClassEnd = $this->resolveLastClassEndTimeForFaculty($facultyId, $dateStr);
        }

        if ($deadlineMode === 'AFTER_LAST_CLASS' && $lastClassEnd !== null) {
            $lastEndCarbon = Carbon::createFromFormat('Y-m-d H:i:s', "{$dateStr} {$lastClassEnd}:00", self::TIMEZONE);
            $deadline = $lastEndCarbon->copy()->addMinutes($graceMinutes);
            $lastEndFormatted = $lastEndCarbon->format('h:i A');
            $deadlineLabel = $deadline->format('d M Y · h:i A')." IST ({$graceMinutes}m after last class {$lastEndFormatted})";
            $effectiveCutoffTime = $deadline->format('H:i');
        } else {
            $deadline = Carbon::createFromFormat('Y-m-d H:i:s', "{$dateStr} {$cutoffTime}:59", self::TIMEZONE);
            $deadlineLabel = $day->format('d M Y').' · '.$deadline->format('h:i A').' IST';
            $effectiveCutoffTime = $cutoffTime;
        }

        $isSameDay = $now->toDateString() === $dateStr;
        $isFutureDay = $dateStr > $now->toDateString();
        $isLateWindow = ! $isFutureDay && $now->greaterThan($deadline);
        $lateByMinutes = $isLateWindow ? max(1, (int) ceil($deadline->diffInSeconds($now) / 60)) : 0;
        // Teachers can still submit EOD after deadline; it is saved & flagged as LATE in reports.
        $canEdit = ! $isFutureDay;

        return [
            'schedule_date' => $dateStr,
            'is_same_day' => $isSameDay,
            'is_future_day' => $isFutureDay,
            'is_late_window' => $isLateWindow,
            'late_by_minutes' => $lateByMinutes,
            'can_edit_eod' => $canEdit,
            'is_locked' => ! $canEdit,
            'deadline_mode' => $deadlineMode,
            'grace_after_last_class_minutes' => $graceMinutes,
            'last_class_end_time' => $lastClassEnd,
            'cutoff_time' => $effectiveCutoffTime,
            'eod_deadline' => $deadline->toIso8601String(),
            'eod_deadline_label' => $deadlineLabel,
            'server_now' => $now->toIso8601String(),
        ];
    }

    /**
     * Find the latest active non-break scheduled class/duty end_time (`HH:MM`) for a faculty member on a given date.
     */
    public function resolveLastClassEndTimeForFaculty(int $facultyId, string $scheduleDate): ?string
    {
        $hasShiftSchema = EffectiveSegmentResolver::hasSchema();
        $query = FacultyDprTask::query()
            ->where(static function ($q) use ($facultyId, $hasShiftSchema): void {
                $q->where('faculty_id', $facultyId)
                    ->orWhere('substitute_faculty_id', $facultyId)
                    ->orWhereHas('monitoringLog', static fn ($mq) => $mq->where('substitute_faculty_id', $facultyId));
                if ($hasShiftSchema) {
                    $q->orWhereHas('activeSegments', static fn ($sq) => $sq->where('assigned_faculty_id', $facultyId));
                }
            })
            ->where('status', ScheduleStatus::PUBLISHED->value);

        $tasks = DateFilter::eq($query, 'schedule_date', $scheduleDate)
            ->get(['id', 'end_time', 'task_type', 'start_time', ...($hasShiftSchema ? ['has_mid_lecture_shift'] : [])]);
        EffectiveSegmentResolver::preloadActiveSegments($tasks);

        $latest = null;
        foreach ($tasks as $task) {
            if (CrossWingBreakAnalysisService::isBreakSlot((string) $task->task_type)) {
                continue;
            }
            if ((bool) ($task->has_mid_lecture_shift ?? false) && $hasShiftSchema) {
                foreach (EffectiveSegmentResolver::activeSegmentsForTask($task) as $seg) {
                    if (
                        $seg['assigned_faculty_id'] === null
                        || (int) $seg['assigned_faculty_id'] !== $facultyId
                        || in_array($seg['segment_kind'], [
                            \App\Models\FacultyDprTaskSegment::KIND_SELF_STUDY_REMAINDER,
                            \App\Models\FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER,
                        ], true)
                    ) {
                        continue;
                    }
                    $end = substr($seg['end_time'], 0, 5);
                    if (preg_match('/^\d{2}:\d{2}$/', $end) === 1 && ($latest === null || strcmp($end, $latest) > 0)) {
                        $latest = $end;
                    }
                }

                continue;
            }
            $end = substr(trim((string) $task->end_time), 0, 5);
            if (preg_match('/^\d{2}:\d{2}$/', $end) !== 1) {
                continue;
            }
            if ($latest === null || strcmp($end, $latest) > 0) {
                $latest = $end;
            }
        }

        return $latest;
    }
}
