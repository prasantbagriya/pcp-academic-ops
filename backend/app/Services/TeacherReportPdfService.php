<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\OperationalPolicy;
use App\Models\PunctualityObjection;
use App\Models\TaskTypeOption;
use App\Models\TeacherDailyEodReport;
use App\Models\TeacherNotice;
use App\Support\DateFilter;
use App\Support\RoomFloorResolver;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Collection;

final class TeacherReportPdfService
{
    public function __construct(
        private readonly ResolutionWindowService $windowService,
        private readonly DutyHoursCalculatorService $dutyService,
        private readonly CrossWingBreakAnalysisService $breakService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function buildReportData(
        Faculty $faculty,
        string $date,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        bool $teacherSelfView = false,
        string $layout = 'full',
        ?int $restrictCampusId = null,
    ): array {
        $faculty->loadMissing(['homeCampus']);

        $nowIst = now('Asia/Kolkata');
        $todayIst = $nowIst->toDateString();
        $tomorrowIst = $nowIst->copy()->addDay()->toDateString();
        $anchorDate = Carbon::canBeCreatedFromFormat($date, 'Y-m-d') ? $date : $todayIst;
        $resolvedTo = $dateTo !== null && Carbon::canBeCreatedFromFormat($dateTo, 'Y-m-d') ? $dateTo : $anchorDate;
        $resolvedFrom = $dateFrom !== null && Carbon::canBeCreatedFromFormat($dateFrom, 'Y-m-d') ? $dateFrom : $resolvedTo;
        if ($resolvedFrom > $resolvedTo) {
            [$resolvedFrom, $resolvedTo] = [$resolvedTo, $resolvedFrom];
        }

        $window = $this->windowService->windowForDate($resolvedTo);

        $dailyQuery = FacultyDprTask::query()
            ->with(['campus', 'creditCampus', 'building', 'room', 'monitoringLog.substituteFaculty', 'eodTeachingLog'])
            ->where('faculty_id', $faculty->id)
            ->when($restrictCampusId !== null, fn ($q) => $q->where('campus_id', $restrictCampusId))
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->when($teacherSelfView && $resolvedTo > $todayIst, fn ($q) => $q->where('status', ScheduleStatus::PUBLISHED->value))
            ->orderBy('start_time');
        $dailyTasks = DateFilter::eq($dailyQuery, 'schedule_date', $resolvedTo)->get();

        $periodQuery = FacultyDprTask::query()
            ->with(['campus', 'creditCampus', 'building', 'room', 'monitoringLog.substituteFaculty', 'eodTeachingLog'])
            ->where('faculty_id', $faculty->id)
            ->when($restrictCampusId !== null, fn ($q) => $q->where('campus_id', $restrictCampusId))
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->orderBy('schedule_date')
            ->orderBy('start_time');
        $periodTasks = DateFilter::range($periodQuery, 'schedule_date', $resolvedFrom, $resolvedTo)
            ->get()
            ->filter(function (FacultyDprTask $t) use ($teacherSelfView, $todayIst, $tomorrowIst): bool {
                if (! $teacherSelfView) {
                    return true;
                }
                $dStr = $t->schedule_date->toDateString();
                if ($dStr > $tomorrowIst) {
                    return false;
                }

                return $dStr <= $todayIst || $t->status === ScheduleStatus::PUBLISHED;
            })
            ->values();

        $reportablePeriodTasks = $periodTasks->filter(fn (FacultyDprTask $t): bool => $t->task_type !== 'LUNCH_BREAK');
        $periodSummary = [
            'tasks_count' => $reportablePeriodTasks->count(),
            'held_count' => $reportablePeriodTasks->filter(fn (FacultyDprTask $t): bool => $t->monitoringLog?->status?->value === 'HELD')->count(),
            'eod_count' => $reportablePeriodTasks->filter(fn (FacultyDprTask $t): bool => $t->eodTeachingLog !== null)->count(),
            'scheduled_hours' => round(((int) $reportablePeriodTasks->sum('duration_minutes')) / 60, 2),
            'credited_hours' => round(((int) $reportablePeriodTasks->sum(function (FacultyDprTask $t) use ($faculty): int {
                $log = $t->monitoringLog;
                if ($log === null) {
                    return 0;
                }
                if ($log->credit_faculty_id !== null && (int) $log->credit_faculty_id !== $faculty->id) {
                    return 0;
                }

                return (int) $log->credit_minutes;
            })) / 60, 2),
        ];

        $dailyAnalytics = $this->dutyService->buildDailyAnalytics($resolvedTo, $restrictCampusId, $faculty->id);
        $dailySummary = collect($dailyAnalytics['faculty_audits'])->firstWhere('faculty_id', $faculty->id);
        if ($teacherSelfView && is_array($dailySummary)) {
            $pureMins = $resolvedTo > $todayIst
                ? (int) $dailyTasks->filter(fn (FacultyDprTask $t): bool => TaskTypeOption::countsTowardDutyHoursFor($t->task_type))->sum('duration_minutes')
                : (int) ($dailySummary['pure_class_minutes'] ?? $dailySummary['effective_duty_minutes'] ?? 0);
            $dailySummary['effective_duty_minutes'] = $pureMins;
            $dailySummary['effective_duty_hours'] = round($pureMins / 60, 2);
            $dailySummary['gap_credit_minutes'] = 0;
            $auditedNorm = (bool) ($dailySummary['audited_for_norm'] ?? false);
            $normMins = (int) ($dailySummary['norm_minutes'] ?? 0);
            $defMin = $auditedNorm ? max(0, $normMins - $pureMins) : 0;
            $dailySummary['deficit_minutes'] = $defMin;
            $dailySummary['deficit_hours'] = round($defMin / 60, 2);
        }

        $weekTasksQuery = FacultyDprTask::query()
            ->with(['campus', 'creditCampus', 'building', 'room', 'monitoringLog', 'eodTeachingLog'])
            ->where('faculty_id', $faculty->id)
            ->when($restrictCampusId !== null, fn ($q) => $q->where('campus_id', $restrictCampusId))
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->orderBy('schedule_date')
            ->orderBy('start_time');
        $weekTasks = DateFilter::range($weekTasksQuery, 'schedule_date', $window['week_start'], $window['week_end'])
            ->get()
            ->filter(function (FacultyDprTask $t) use ($teacherSelfView, $todayIst, $tomorrowIst): bool {
                if (! $teacherSelfView) {
                    return true;
                }
                $dStr = $t->schedule_date->toDateString();
                if ($dStr > $tomorrowIst) {
                    return false;
                }

                return $dStr <= $todayIst || $t->status === ScheduleStatus::PUBLISHED;
            })
            ->values();

        $weeklyDays = [];
        $cursor = Carbon::createFromFormat('Y-m-d', $window['week_start'], 'Asia/Kolkata');
        for ($i = 0; $i < 7; $i++) {
            $dayStr = $cursor->toDateString();
            $dayTasks = $weekTasks->filter(fn (FacultyDprTask $t): bool => $t->schedule_date->toDateString() === $dayStr && $t->task_type !== 'LUNCH_BREAK');
            $heldCount = $dayTasks->filter(fn (FacultyDprTask $t): bool => $t->monitoringLog?->status?->value === 'HELD')->count();
            $creditMins = $dayTasks->sum(function (FacultyDprTask $t) use ($faculty): int {
                $log = $t->monitoringLog;
                if ($log === null) {
                    return 0;
                }
                if ($log->credit_faculty_id !== null && (int) $log->credit_faculty_id !== $faculty->id) {
                    return 0;
                }

                return (int) $log->credit_minutes;
            });
            $scheduledMins = $dayTasks->sum('duration_minutes');

            $weeklyDays[] = [
                'date' => $dayStr,
                'day' => $cursor->format('D, d M'),
                'short_day' => $cursor->format('D'),
                'tasks_count' => $dayTasks->count(),
                'held_count' => $heldCount,
                'scheduled_hours' => round($scheduledMins / 60, 2),
                'credited_hours' => round($creditMins / 60, 2),
            ];
            $cursor->addDay();
        }

        $policy = OperationalPolicy::current();
        $dayAnalysis = $this->breakService->analyzeDayTasks($dailyTasks, $policy);
        $teacherPattern = [
            'first_start' => $dayAnalysis['daily_pattern']['first_start'] ?? null,
            'last_end' => $dayAnalysis['daily_pattern']['last_end'] ?? null,
            'class_slots_count' => $dailyTasks->filter(fn (FacultyDprTask $t): bool => $t->task_type !== 'LUNCH_BREAK')->count(),
            'pure_class_minutes' => (int) ($dailySummary['effective_duty_minutes'] ?? $dayAnalysis['active_unique_minutes']),
            'lunch_window' => $dayAnalysis['lunch_window'],
            'campuses' => $dayAnalysis['wings_covered'] ?? [],
        ];

        $dailyTimelineItems = $this->buildDailyTimelineItems($dailyTasks, $dayAnalysis['lunch_window']);
        $weeklyRectGrid = $this->buildWeeklyRectangularGrid($faculty, $weekTasks, $weeklyDays, $policy);

        $periodStartFilter = $resolvedFrom !== $resolvedTo ? $resolvedFrom : $window['week_start'];
        $periodEndFilter = $resolvedFrom !== $resolvedTo ? $resolvedTo : $window['week_end'];

        $objections = PunctualityObjection::query()
            ->with(['dprTask', 'monitoringLog', 'reviewer'])
            ->where('faculty_id', $faculty->id)
            ->where(function ($q) use ($periodStartFilter, $periodEndFilter): void {
                $q->whereBetween('task_date', [$periodStartFilter, $periodEndFilter])
                    ->orWhereBetween('week_start_date', [$periodStartFilter, $periodEndFilter]);
            })
            ->when($restrictCampusId !== null, function ($q) use ($restrictCampusId): void {
                $q->where(function ($sub) use ($restrictCampusId): void {
                    $sub->whereHas('dprTask', fn ($tq) => $tq->where('campus_id', $restrictCampusId))
                        ->orWhere(function ($hq) use ($restrictCampusId): void {
                            $hq->whereNull('dpr_task_id')
                                ->whereHas('faculty', fn ($fq) => $fq->where('home_campus_id', $restrictCampusId));
                        });
                });
            })
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $notices = TeacherNotice::query()
            ->with(['issuer'])
            ->where('faculty_id', $faculty->id)
            ->when($restrictCampusId !== null, fn ($q) => $q->visibleInWing($restrictCampusId))
            ->tap(fn ($q) => DateFilter::range($q, 'notice_date', $periodStartFilter, $periodEndFilter))
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $dailyEodQuery = TeacherDailyEodReport::query()
            ->with('submittedBy:id,name,role')
            ->where('faculty_id', $faculty->id);
        $dailyEodReport = DateFilter::eq($dailyEodQuery, 'schedule_date', $resolvedTo)->first();

        return [
            'layout' => $layout,
            'generated_at' => now('Asia/Kolkata')->format('d M Y, h:i A').' IST',
            'faculty' => $faculty,
            'date' => $resolvedTo,
            'date_from' => $resolvedFrom,
            'date_to' => $resolvedTo,
            'window' => $window,
            'daily_summary' => $dailySummary,
            'daily_pattern' => $teacherPattern,
            'daily_timeline_items' => $dailyTimelineItems,
            'weekly_rect_grid' => $weeklyRectGrid,
            'period_summary' => $periodSummary,
            'daily_tasks' => $dailyTasks,
            'period_tasks' => $periodTasks,
            'daily_eod_report' => $dailyEodReport,
            'weekly_days' => $weeklyDays,
            'objections' => $objections,
            'notices' => $notices,
        ];
    }

    public function renderPdfBinary(
        Faculty $faculty,
        string $date,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        bool $teacherSelfView = false,
        string $layout = 'full',
        ?int $restrictCampusId = null,
    ): string {
        $resolvedLayout = in_array($layout, ['full', 'timetable_daily', 'timetable_weekly'], true)
            ? $layout
            : 'full';
        $data = $this->buildReportData($faculty, $date, $dateFrom, $dateTo, $teacherSelfView, $resolvedLayout, $restrictCampusId);

        if ($resolvedLayout !== 'full') {
            return Pdf::loadView('pdf.teacher_timetable_rect', $data)
                ->setPaper('a4', 'landscape')
                ->output();
        }

        return Pdf::loadView('pdf.teacher_report', $data)
            ->setPaper('a4', 'portrait')
            ->output();
    }

    /**
     * Build chronological rectangular daily timetable entries with the Wing Lunch Break banner inserted cleanly.
     *
     * @param  Collection<int, FacultyDprTask>  $dailyTasks
     * @return list<array<string, mixed>>
     */
    private function buildDailyTimelineItems(Collection $dailyTasks, string $lunchWindow): array
    {
        $items = [];
        $hasExplicitLunchTask = $dailyTasks->contains(fn (FacultyDprTask $t): bool => $t->task_type === 'LUNCH_BREAK');

        foreach ($dailyTasks as $t) {
            $floorLabel = $t->room?->floor_label
                ?? ($t->room ? RoomFloorResolver::resolve($t->building?->code, $t->room->room_no)['floor_label'] : null);

            if ($t->task_type === 'LUNCH_BREAK') {
                $items[] = [
                    'kind' => 'LUNCH_BREAK',
                    'start_time' => substr((string) $t->start_time, 0, 5),
                    'end_time' => substr((string) $t->end_time, 0, 5),
                    'duration_minutes' => (int) $t->duration_minutes,
                    'label' => ($t->batch_display ?: 'Wing Lunch Break').($t->campus?->code ? " · {$t->campus->code}" : ''),
                ];

                continue;
            }

            $items[] = [
                'kind' => 'TASK',
                'start_time' => substr((string) $t->start_time, 0, 5),
                'end_time' => substr((string) $t->end_time, 0, 5),
                'duration_minutes' => (int) $t->duration_minutes,
                'campus_code' => $t->campus?->code,
                'credit_campus_code' => $t->creditCampus?->code,
                'building_code' => $t->building?->code,
                'room_no' => $t->room?->room_no,
                'floor_label' => $floorLabel,
                'batch_display' => $t->batch_display,
                'short_class_label' => $t->short_class_label,
                'subject' => $t->subject,
                'task_type' => $t->task_type,
                'task_label' => TaskTypeOption::labelFor($t->task_type),
                'task_color' => TaskTypeOption::colorFor($t->task_type),
                'schedule_status' => $t->status->value,
                'has_clash' => (bool) ($t->has_fac_clash || $t->has_room_clash || $t->has_batch_clash),
                'monitoring_status' => $t->monitoringLog?->status?->value,
                'credit_minutes' => $t->monitoringLog?->credit_minutes,
                'actual_in_time' => $t->monitoringLog?->effectiveTeacherInTime((string) $t->start_time),
                'actual_out_time' => $t->monitoringLog?->actual_out_time ? substr((string) $t->monitoringLog->actual_out_time, 0, 5) : null,
            ];
        }

        if (! $hasExplicitLunchTask && str_contains($lunchWindow, '–')) {
            [$lStart, $lEnd] = array_pad(explode('–', $lunchWindow), 2, '');
            if ($lStart !== '' && $lEnd !== '' && $dailyTasks->isNotEmpty()) {
                $lStartMin = $this->toMinutes($lStart);
                $lEndMin = $this->toMinutes($lEnd);
                $wingLabel = $dailyTasks->pluck('campus.code')->filter()->unique()->implode(' / ') ?: 'Wing Default';
                $items[] = [
                    'kind' => 'LUNCH_BREAK',
                    'start_time' => trim($lStart),
                    'end_time' => trim($lEnd),
                    'duration_minutes' => max(0, $lEndMin - $lStartMin),
                    'label' => "{$wingLabel} Scheduled Lunch Window",
                ];
            }
        }

        usort($items, fn (array $a, array $b): int => [
            (string) $a['start_time'],
            $a['kind'] === 'LUNCH_BREAK' ? 1 : 0,
        ] <=> [
            (string) $b['start_time'],
            $b['kind'] === 'LUNCH_BREAK' ? 1 : 0,
        ]);

        return $items;
    }

    /**
     * Build A4-Landscape Weekly Rectangular Timetable Grid (Time Slots × Mon–Sat/Sun + Wing Lunch Break Banner).
     *
     * @param  Collection<int, FacultyDprTask>  $weekTasks
     * @param  list<array<string, mixed>>  $weeklyDays
     * @return array<string, mixed>
     */
    private function buildWeeklyRectangularGrid(
        Faculty $faculty,
        Collection $weekTasks,
        array $weeklyDays,
        OperationalPolicy $policy,
    ): array {
        $sundayStr = end($weeklyDays)['date'] ?? null;
        $hasSundayTasks = $sundayStr !== null && $weekTasks->contains(
            fn (FacultyDprTask $t): bool => $t->schedule_date->toDateString() === $sundayStr && $t->task_type !== 'LUNCH_BREAK'
        );
        $gridDays = $hasSundayTasks ? $weeklyDays : array_slice($weeklyDays, 0, 6);

        $dutyWeekTasks = $weekTasks->filter(fn (FacultyDprTask $t): bool => $t->task_type !== 'LUNCH_BREAK')->values();
        $weekLunch = $this->breakService->resolveLunchWindow($weekTasks, $policy, $faculty->homeCampus);
        $fmt = static fn (int $m): string => sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
        $lunchStartStr = $fmt((int) $weekLunch['start']);
        $lunchEndStr = $fmt((int) $weekLunch['end']);
        $lunchWindowStr = "{$lunchStartStr}–{$lunchEndStr}";

        $timeSlots = $dutyWeekTasks
            ->map(fn (FacultyDprTask $t): string => substr((string) $t->start_time, 0, 5).'-'.substr((string) $t->end_time, 0, 5))
            ->unique()
            ->sort()
            ->values()
            ->all();

        $cellsByTime = [];
        foreach ($dutyWeekTasks as $t) {
            $tk = substr((string) $t->start_time, 0, 5).'-'.substr((string) $t->end_time, 0, 5);
            $dStr = $t->schedule_date->toDateString();
            $floorLabel = $t->room?->floor_label
                ?? ($t->room ? RoomFloorResolver::resolve($t->building?->code, $t->room->room_no)['floor_label'] : null);

            $cellsByTime[$tk][$dStr][] = [
                'id' => $t->id,
                'campus_code' => $t->campus?->code,
                'building_code' => $t->building?->code,
                'room_no' => $t->room?->room_no,
                'floor_label' => $floorLabel,
                'batch_display' => $t->batch_display,
                'short_class_label' => $t->short_class_label,
                'subject' => $t->subject,
                'task_type' => $t->task_type,
                'task_label' => TaskTypeOption::labelFor($t->task_type),
                'task_color' => TaskTypeOption::colorFor($t->task_type),
            ];
        }

        $rows = [];
        $lunchInserted = false;
        foreach ($timeSlots as $tk) {
            [$tStart] = explode('-', $tk);
            if (! $lunchInserted && $tStart >= $lunchStartStr) {
                $wingsLabel = $dutyWeekTasks->pluck('campus.code')->filter()->unique()->implode(' / ') ?: ($faculty->homeCampus?->code ?: 'Wing');
                $rows[] = [
                    'row_type' => 'LUNCH_BREAK',
                    'time_key' => "{$lunchStartStr}-{$lunchEndStr}",
                    'label' => "LUNCH BREAK · {$lunchWindowStr} ({$wingsLabel})",
                ];
                $lunchInserted = true;
            }
            $rows[] = [
                'row_type' => 'SLOT',
                'time_key' => $tk,
                'cells' => $cellsByTime[$tk] ?? [],
            ];
        }
        if ($rows !== [] && ! $lunchInserted) {
            $wingsLabel = $dutyWeekTasks->pluck('campus.code')->filter()->unique()->implode(' / ') ?: ($faculty->homeCampus?->code ?: 'Wing');
            $rows[] = [
                'row_type' => 'LUNCH_BREAK',
                'time_key' => "{$lunchStartStr}-{$lunchEndStr}",
                'label' => "LUNCH BREAK · {$lunchWindowStr} ({$wingsLabel})",
            ];
        }

        return [
            'days' => $gridDays,
            'rows' => $rows,
            'lunch_window' => $lunchWindowStr,
            'wings' => $dutyWeekTasks->pluck('campus.code')->filter()->unique()->values()->all(),
            'total_tasks' => $dutyWeekTasks->count(),
            'total_scheduled_hours' => round(((int) $dutyWeekTasks->sum('duration_minutes')) / 60, 2),
        ];
    }

    private function toMinutes(string $hhmm): int
    {
        $parts = explode(':', substr(trim($hhmm), 0, 5));

        return ((int) ($parts[0] ?? 0)) * 60 + ((int) ($parts[1] ?? 0));
    }
}
