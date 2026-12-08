<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\ScheduleStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreEodLogRequest;
use App\Models\EodTeachingLog;
use App\Models\FacultyDprTask;
use App\Models\NotificationLog;
use App\Services\DualNotificationService;
use App\Services\DutyHoursCalculatorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TeacherPortalController extends Controller
{
    public function __construct(
        private readonly DutyHoursCalculatorService $dutyService,
        private readonly DualNotificationService $notificationService,
    ) {}

    public function schedule(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing(['faculty.homeCampus', 'faculty.campusAssignments.campus']);
        $faculty = $user->faculty;

        if ($faculty === null) {
            return response()->json([
                'success' => false,
                'message' => 'No faculty profile linked to this account.',
            ], 404);
        }

        $date = (string) $request->query('date', '2026-12-08');

        $tasks = FacultyDprTask::query()
            ->with(['campus', 'creditCampus', 'building', 'room', 'monitoringLog', 'eodTeachingLog'])
            ->where('faculty_id', $faculty->id)
            ->whereDate('schedule_date', $date)
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->orderBy('start_time')
            ->get();

        $analytics = $this->dutyService->buildDailyAnalytics($date);
        $summary = collect($analytics['faculty_audits'])->firstWhere('faculty_id', $faculty->id);

        $alerts = NotificationLog::query()
            ->where('faculty_id', $faculty->id)
            ->orderByDesc('sent_at')
            ->limit(10)
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'schedule_date' => $date,
                'faculty' => $faculty,
                'summary' => $summary,
                'tasks' => $tasks->map(fn (FacultyDprTask $t): array => [
                    'id' => $t->id,
                    'campus_code' => $t->campus?->code,
                    'credit_campus_code' => $t->creditCampus?->code,
                    'building_code' => $t->building?->code,
                    'room_no' => $t->room?->room_no,
                    'batch_display' => $t->batch_display,
                    'short_class_label' => $t->short_class_label,
                    'subject' => $t->subject,
                    'task_type' => $t->task_type->value,
                    'task_label' => $t->task_type->label(),
                    'start_time' => substr((string) $t->start_time, 0, 5),
                    'end_time' => substr((string) $t->end_time, 0, 5),
                    'duration_minutes' => $t->duration_minutes,
                    'status' => $t->status->value,
                    'published_at' => $t->published_at?->toIso8601String(),
                    'has_fac_clash' => $t->has_fac_clash,
                    'has_room_clash' => $t->has_room_clash,
                    'clash_details' => $t->clash_details,
                    'monitoring_log' => $t->monitoringLog,
                    'eod_teaching_log' => $t->eodTeachingLog,
                ])->values()->all(),
                'alerts' => $alerts,
            ],
        ]);
    }

    public function submitEod(StoreEodLogRequest $request, FacultyDprTask $task): JsonResponse
    {
        $user = $request->user();
        if ($user->isTeacher()) {
            $user->loadMissing('faculty');
            if ($user->faculty?->id !== $task->faculty_id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: you can submit EOD topic logs only for your own classes.',
                ], 403);
            }
        }

        $data = $request->validated();
        $task->loadMissing(['faculty.user.pushSubscriptions', 'eodTeachingLog']);
        $oldEod = $task->eodTeachingLog;

        $eodLog = EodTeachingLog::query()->updateOrCreate(
            ['dpr_task_id' => $task->id],
            [
                'faculty_id' => $task->faculty_id,
                'topic_name' => $data['topic_name'],
                'lecture_no' => $data['lecture_no'],
                'remarks' => $data['remarks'] ?? null,
                'is_auto_accepted' => true,
                'submitted_at' => now(),
            ],
        );

        $dateStr = $task->schedule_date->toDateString();
        $this->notificationService->notifyChange(
            faculty: $task->faculty,
            targetUser: $task->faculty?->user,
            scheduleDate: $dateStr,
            eventType: 'EOD_SUBMITTED',
            eventLabel: 'EOD Logged',
            title: "EOD Topic Saved ({$dateStr})",
            reason: 'Teacher submitted EOD topic & lecture count (Auto-Accepted)',
            changes: [
                ['field' => 'Topic Covered', 'old' => $oldEod?->topic_name ?? 'Pending', 'new' => $data['topic_name']],
                ['field' => 'Lecture No.', 'old' => $oldEod?->lecture_no ?? '—', 'new' => $data['lecture_no']],
            ],
            actor: $user,
            targetUrl: '/analytics',
        );

        return response()->json([
            'success' => true,
            'data' => $eodLog,
        ]);
    }
}
