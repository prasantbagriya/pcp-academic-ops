<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\PunctualityObjection;
use App\Models\TeacherDailyEodReport;
use App\Models\TeacherNotice;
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
    public function buildReportData(Faculty $faculty, string $date): array
    {
        $faculty->loadMissing(['homeCampus']);
        $window = $this->windowService->windowForDate($date);

        $dailyTasks = FacultyDprTask::query()
            ->with(['campus', 'creditCampus', 'building', 'room', 'monitoringLog.substituteFaculty', 'eodTeachingLog'])
            ->where('faculty_id', $faculty->id)
            ->whereDate('schedule_date', $date)
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->orderBy('start_time')
            ->get();

        $dailyAnalytics = $this->dutyService->buildDailyAnalytics($date);
        $dailySummary = collect($dailyAnalytics['faculty_audits'])->firstWhere('faculty_id', $faculty->id);

        $weekTasks = FacultyDprTask::query()
            ->with(['monitoringLog', 'eodTeachingLog'])
            ->where('faculty_id', $faculty->id)
            ->whereDate('schedule_date', '>=', $window['week_start'])
            ->whereDate('schedule_date', '<=', $window['week_end'])
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->orderBy('schedule_date')
            ->orderBy('start_time')
            ->get();

        $weeklyDays = [];
        $cursor = Carbon::createFromFormat('Y-m-d', $window['week_start'], 'Asia/Kolkata');
        for ($i = 0; $i < 7; $i++) {
            $dayStr = $cursor->toDateString();
            $dayTasks = $weekTasks->filter(fn (FacultyDprTask $t): bool => $t->schedule_date->toDateString() === $dayStr);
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

        $dailyEodReport = TeacherDailyEodReport::query()
            ->with('submittedBy:id,name,role')
            ->where('faculty_id', $faculty->id)
            ->whereDate('schedule_date', $date)
            ->first();

        return [
            'generated_at' => now('Asia/Kolkata')->format('d M Y, h:i A').' IST',
            'faculty' => $faculty,
            'date' => $date,
            'window' => $window,
            'daily_summary' => $dailySummary,
            'daily_tasks' => $dailyTasks,
            'daily_eod_report' => $dailyEodReport,
            'weekly_days' => $weeklyDays,
            'objections' => $objections,
            'notices' => $notices,
        ];
    }

    public function renderPdfBinary(Faculty $faculty, string $date): string
    {
        $data = $this->buildReportData($faculty, $date);

        return Pdf::loadView('pdf.teacher_report', $data)
            ->setPaper('a4', 'portrait')
            ->output();
    }
}
