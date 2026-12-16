<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\DspLecture;
use App\Models\DspPlan;
use App\Models\EodTeachingLog;
use App\Models\FacultyDprTask;
use App\Models\FacultyLeave;
use App\Support\DateFilter;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class DspService
{
    /**
     * Parse text/CSV lines (`lecture_no | topic_name | subtopic | topic_planned_days`) into ordered lectures.
     *
     * @return list<array{lecture_no: int, topic_name: string, subtopic: ?string, topic_planned_days: int}>
     */
    public function parseLines(string $rawText): array
    {
        $rows = [];
        $autoNo = 1;
        foreach (preg_split('/\r\n|\r|\n/', $rawText) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $delim = str_contains($trimmed, '|') ? '|' : ',';
            $parts = array_map('trim', explode($delim, $trimmed));
            if (count($parts) < 2) {
                continue;
            }
            $isNumericFirst = ctype_digit($parts[0]);
            $lecNo = $isNumericFirst ? (int) $parts[0] : $autoNo;
            $topic = $isNumericFirst ? (string) ($parts[1] ?? '') : $parts[0];
            $subtopic = $isNumericFirst ? ($parts[2] ?? null) : ($parts[1] ?? null);
            $daysRaw = $isNumericFirst ? ($parts[3] ?? '1') : ($parts[2] ?? '1');
            $days = max(1, (int) preg_replace('/\D+/', '', (string) $daysRaw) ?: 1);

            if ($topic === '') {
                continue;
            }
            $rows[] = [
                'lecture_no' => $lecNo,
                'topic_name' => substr($topic, 0, 160),
                'subtopic' => ($subtopic !== null && $subtopic !== '') ? substr($subtopic, 0, 255) : null,
                'topic_planned_days' => $days,
            ];
            $autoNo = max($autoNo + 1, $lecNo + 1);
        }

        return $rows;
    }

    /**
     * Create a Detailed Study Plan with ordered lectures linked to a Batch + Subject.
     *
     * @param  list<array{lecture_no: int, topic_name: string, subtopic?: ?string, topic_planned_days?: int}>  $lectures
     */
    public function createPlan(
        int $campusId,
        ?int $batchId,
        string $batchDisplay,
        string $subject,
        string $title,
        string $startDate,
        array $lectures,
        int $actorUserId,
    ): DspPlan {
        return DB::transaction(function () use ($campusId, $batchId, $batchDisplay, $subject, $title, $startDate, $lectures, $actorUserId): DspPlan {
            $plan = DspPlan::query()->create([
                'campus_id' => $campusId,
                'batch_id' => $batchId,
                'batch_display' => trim($batchDisplay),
                'subject' => trim($subject),
                'title' => trim($title),
                'start_date' => $startDate,
                'total_lectures' => count($lectures),
                'total_planned_days' => count($lectures),
                'status' => 'ACTIVE',
                'uploaded_by_user_id' => $actorUserId,
            ]);

            $cursor = Carbon::parse($startDate, 'Asia/Kolkata');
            $dayIndex = 1;
            usort($lectures, static fn (array $a, array $b): int => $a['lecture_no'] <=> $b['lecture_no']);

            foreach ($lectures as $lec) {
                if ($dayIndex > 1) {
                    $cursor->addDay();
                    if ($cursor->isSunday()) {
                        $cursor->addDay();
                    }
                }
                DspLecture::query()->create([
                    'dsp_plan_id' => $plan->id,
                    'lecture_no' => (int) $lec['lecture_no'],
                    'topic_name' => trim($lec['topic_name']),
                    'subtopic' => isset($lec['subtopic']) && trim((string) $lec['subtopic']) !== '' ? trim((string) $lec['subtopic']) : null,
                    'topic_planned_days' => max(1, (int) ($lec['topic_planned_days'] ?? 1)),
                    'planned_day_index' => $dayIndex,
                    'planned_date' => $cursor->toDateString(),
                ]);
                $dayIndex++;
            }

            return $plan->fresh('lectures');
        });
    }

    /**
     * Resolve the auto-fed DSP target lecture & leave-shifted deadline for a FacultyDprTask.
     *
     * @return array<string, mixed>|null
     */
    public function resolveTargetForTask(FacultyDprTask $task): ?array
    {
        if (! Schema::hasTable('dsp_plans') || ! Schema::hasTable('dsp_lectures')) {
            return null;
        }
        $batchDisplay = trim((string) ($task->batch_display ?? ''));
        $subject = trim((string) ($task->subject ?? ''));
        if ($batchDisplay === '' || $subject === '') {
            return null;
        }

        $plan = DspPlan::query()
            ->with('lectures')
            ->where('campus_id', $task->campus_id)
            ->where('status', 'ACTIVE')
            ->whereRaw('LOWER(batch_display) = ?', [strtolower($batchDisplay)])
            ->whereRaw('LOWER(subject) = ?', [strtolower($subject)])
            ->orderByDesc('id')
            ->first();

        if ($plan === null || $plan->lectures->isEmpty()) {
            return null;
        }

        $taskDateStr = $task->schedule_date->toDateString();
        $planStart = $plan->start_date->copy();

        $approvedLeaveDays = 0;
        if ($task->faculty_id !== null && Schema::hasTable('faculty_leaves')) {
            $approvedLeaveDays = FacultyLeave::query()
                ->where('faculty_id', $task->faculty_id)
                ->where('status', 'APPROVED')
                ->tap(fn ($q) => DateFilter::range($q, 'leave_date', $planStart->toDateString(), $taskDateStr))
                ->count();
        }

        // Count working days (Mon–Sat) from start_date through taskDateStr inclusive
        $workingDaysElapsed = 0;
        $cursor = $planStart->copy();
        $targetCarbon = Carbon::parse($taskDateStr, 'Asia/Kolkata');
        while ($cursor->lessThanOrEqualTo($targetCarbon)) {
            if (! $cursor->isSunday()) {
                $workingDaysElapsed++;
            }
            $cursor->addDay();
        }

        $effectiveDayIndex = max(1, $workingDaysElapsed - $approvedLeaveDays);
        $maxLectureNo = (int) $plan->lectures->max('lecture_no');
        $targetLecture = $plan->lectures->firstWhere('planned_day_index', $effectiveDayIndex)
            ?? $plan->lectures->last();

        $completedLectureNo = (int) (EodTeachingLog::query()
            ->where('dsp_plan_id', $plan->id)
            ->where('eod_status', 'COMPLETED')
            ->max('dsp_completed_lecture_no') ?? 0);

        $lastPlannedDate = $plan->lectures->last()?->planned_date?->copy() ?? $planStart->copy()->addDays($plan->total_lectures);
        $revisedEndDate = $lastPlannedDate->copy();
        for ($i = 0; $i < $approvedLeaveDays; $i++) {
            $revisedEndDate->addDay();
            if ($revisedEndDate->isSunday()) {
                $revisedEndDate->addDay();
            }
        }

        $targetNo = (int) ($targetLecture?->lecture_no ?? 1);
        $lag = $targetNo - $completedLectureNo;
        $adherenceStatus = match (true) {
            $completedLectureNo >= $maxLectureNo => 'COMPLETED',
            $lag <= 0 => 'ON_TRACK',
            $lag === 1 => 'SLIGHT_LAG',
            default => 'BEHIND',
        };

        return [
            'dsp_plan_id' => $plan->id,
            'title' => $plan->title,
            'batch_display' => $plan->batch_display,
            'subject' => $plan->subject,
            'total_lectures' => $plan->total_lectures,
            'target_lecture_no' => $targetNo,
            'target_topic' => $targetLecture?->topic_name,
            'target_subtopic' => $targetLecture?->subtopic,
            'completed_lecture_no' => $completedLectureNo,
            'lag_lectures' => max(0, $lag),
            'ahead_lectures' => max(0, -$lag),
            'leaves_shifted_days' => $approvedLeaveDays,
            'revised_end_date' => $revisedEndDate->toDateString(),
            'adherence_status' => $adherenceStatus,
        ];
    }

    /**
     * Build Admin adherence summary across active DSP plans.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function buildAdherenceOverview(?int $campusId = null): Collection
    {
        if (! Schema::hasTable('dsp_plans')) {
            return collect();
        }

        $todayStr = now('Asia/Kolkata')->toDateString();

        return DspPlan::query()
            ->with(['campus:id,code,name', 'lectures'])
            ->where('status', 'ACTIVE')
            ->when($campusId !== null && $campusId > 0, fn ($q) => $q->where('campus_id', $campusId))
            ->orderByDesc('id')
            ->get()
            ->map(function (DspPlan $plan) use ($todayStr): array {
                $completed = (int) (EodTeachingLog::query()
                    ->where('dsp_plan_id', $plan->id)
                    ->where('eod_status', 'COMPLETED')
                    ->max('dsp_completed_lecture_no') ?? 0);

                $running = (int) EodTeachingLog::query()
                    ->where('dsp_plan_id', $plan->id)
                    ->where('eod_status', '!=', 'COMPLETED')
                    ->count();

                $sampleTask = FacultyDprTask::query()
                    ->where('campus_id', $plan->campus_id)
                    ->whereRaw('LOWER(batch_display) = ?', [strtolower($plan->batch_display)])
                    ->whereRaw('LOWER(subject) = ?', [strtolower($plan->subject)])
                    ->orderByDesc('schedule_date')
                    ->first();

                $leaveDays = 0;
                if ($sampleTask?->faculty_id !== null && Schema::hasTable('faculty_leaves')) {
                    $leaveDays = FacultyLeave::query()
                        ->where('faculty_id', $sampleTask->faculty_id)
                        ->where('status', 'APPROVED')
                        ->tap(fn ($q) => DateFilter::range($q, 'leave_date', $plan->start_date->toDateString(), $todayStr))
                        ->count();
                }

                $workingDays = 0;
                $cursor = $plan->start_date->copy();
                $todayCarbon = Carbon::parse($todayStr, 'Asia/Kolkata');
                while ($cursor->lessThanOrEqualTo($todayCarbon)) {
                    if (! $cursor->isSunday()) {
                        $workingDays++;
                    }
                    $cursor->addDay();
                }
                $expectedNo = min($plan->total_lectures, max(0, $workingDays - $leaveDays));
                $lag = max(0, $expectedNo - $completed);

                return [
                    'id' => $plan->id,
                    'campus_id' => $plan->campus_id,
                    'campus_code' => $plan->campus?->code,
                    'batch_display' => $plan->batch_display,
                    'subject' => $plan->subject,
                    'title' => $plan->title,
                    'start_date' => $plan->start_date->toDateString(),
                    'total_lectures' => $plan->total_lectures,
                    'expected_lecture_no' => $expectedNo,
                    'completed_lecture_no' => $completed,
                    'running_logs_count' => $running,
                    'leave_shifted_days' => $leaveDays,
                    'lag_lectures' => $lag,
                    'status' => $completed >= $plan->total_lectures && $plan->total_lectures > 0
                        ? 'COMPLETED'
                        : ($lag === 0 ? 'ON_TRACK' : 'BEHIND'),
                ];
            });
    }
}
