<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\PunctualityObjection;
use App\Models\TaskTypeOption;
use App\Models\TeacherDailyEodReport;
use App\Models\TeacherNotice;
use App\Support\DateFilter;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;

final class TeacherReportPdfService
{
    public function __construct(
        private readonly ResolutionWindowService $windowService,
        private readonly DutyHoursCalculatorService $dutyService,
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
    ): array {
        $faculty->loadMissing(['homeCampus']);

        $todayIst = now('Asia/Kolkata')->toDateString();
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
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->when($teacherSelfView && $resolvedTo > $todayIst, fn ($q) => $q->where('status', ScheduleStatus::PUBLISHED->value))
            ->orderBy('start_time');
        $dailyTasks = DateFilter::eq($dailyQuery, 'schedule_date', $resolvedTo)->get();

        $periodQuery = FacultyDprTask::query()
            ->with(['campus', 'creditCampus', 'building', 'room', 'monitoringLog.substituteFaculty', 'eodTeachingLog'])
            ->where('faculty_id', $faculty->id)
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->orderBy('schedule_date')
            ->orderBy('start_time');
        $periodTasks = DateFilter::range($periodQuery, 'schedule_date', $resolvedFrom, $resolvedTo)
            ->get()
            ->filter(fn (FacultyDprTask $t): bool => ! $teacherSelfView || $t->schedule_date->toDateString() <= $todayIst || $t->status === ScheduleStatus::PUBLISHED)
            ->values();

        $reportablePeriodTasks = $periodTasks->filter(fn (FacultyDprTask $t): bool => $t->task_type !== 'LUNCH_BREAK');
        $periodSummary = [
            'tasks_count' => $reportablePeriodTasks->count(),
            'held_count' => $reportablePeriodTasks->filter(fn (FacultyDprTask $t): bool => $t->monitoringLog?->status?->value === 'HELD')->count(),
            'eod_count' => $reportablePeriodTasks->filter(fn (FacultyDprTask $t): bool => $t->eodTeachingLog !== null)->count(),
            'scheduled_hours' => round(((int) $reportablePeriodTasks->sum('duration_minutes')) / 60, 2),
            'credited_hours' => round(((int) $reportablePeriodTasks->sum(fn (FacultyDprTask $t): int => (int) ($t->monitoringLog?->credit_minutes ?? 0))) / 60, 2),
        ];

        $dailyAnalytics = $this->dutyService->buildDailyAnalytics($resolvedTo, null, $faculty->id);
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
            ->with(['monitoringLog', 'eodTeachingLog'])
            ->where('faculty_id', $faculty->id)
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->orderBy('schedule_date')
            ->orderBy('start_time');
        $weekTasks = DateFilter::range($weekTasksQuery, 'schedule_date', $window['week_start'], $window['week_end'])
            ->get()
            ->filter(fn (FacultyDprTask $t): bool => ! $teacherSelfView || $t->schedule_date->toDateString() <= $todayIst || $t->status === ScheduleStatus::PUBLISHED)
            ->values();

        $weeklyDays = [];
        $cursor = Carbon::createFromFormat('Y-m-d', $window['week_start'], 'Asia/Kolkata');
        for ($i = 0; $i < 7; $i++) {
            $dayStr = $cursor->toDateString();
            $dayTasks = $weekTasks->filter(fn (FacultyDprTask $t): bool => $t->schedule_date->toDateString() === $dayStr && $t->task_type !== 'LUNCH_BREAK');
            $heldCount = $dayTasks->filter(fn (FacultyDprTask $t): bool => $t->monitoringLog?->status?->value === 'HELD')->count();
            $creditMins = $dayTasks->sum(fn (FacultyDprTask $t): int => (int) ($t->monitoringLog?->credit_minutes ?? 0));
            $scheduledMins = $dayTasks->sum('duration_minutes');

            $weeklyDays[] = [
                'date' => $dayStr,
                'day' => $cursor->format('D, d M'),
                'tasks_count' => $dayTasks->count(),
                'held_count' => $heldCount,
                'scheduled_hours' => round($scheduledMins / 60, 2),
                'credited_hours' => round($creditMins / 60, 2),
            ];
            $cursor->addDay();
        }

        $objections = PunctualityObjection::query()
            ->with(['dprTask', 'monitoringLog', 'reviewer'])
            ->where('faculty_id', $faculty->id)
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $notices = TeacherNotice::query()
            ->with(['issuer'])
            ->where('faculty_id', $faculty->id)
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $dailyEodQuery = TeacherDailyEodReport::query()
            ->with('submittedBy:id,name,role')
            ->where('faculty_id', $faculty->id);
        $dailyEodReport = DateFilter::eq($dailyEodQuery, 'schedule_date', $resolvedTo)->first();

        return [
            'generated_at' => now('Asia/Kolkata')->format('d M Y, h:i A').' IST',
            'faculty' => $faculty,
            'date' => $resolvedTo,
            'date_from' => $resolvedFrom,
            'date_to' => $resolvedTo,
            'window' => $window,
            'daily_summary' => $dailySummary,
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
    ): string {
        $data = $this->buildReportData($faculty, $date, $dateFrom, $dateTo, $teacherSelfView);

        return Pdf::loadView('pdf.teacher_report', $data)
            ->setPaper('a4', 'portrait')
            ->output();
    }
}
