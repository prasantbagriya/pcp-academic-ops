<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\PublicationStage;
use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Models\AuditTrail;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\OcsSlot;
use App\Models\SchedulePublication;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class SchedulePublicationService
{
    public function __construct(
        private readonly ClashDetectionService $clashService,
        private readonly DualNotificationService $notificationService,
    ) {}

    public function publishForDate(
        string $scheduleDate,
        PublicationStage $stage,
        int $actorUserId,
        ?int $campusId = null,
        ?string $notes = null,
    ): SchedulePublication {
        $this->clashService->recomputeForDate($scheduleDate);

        $publication = DB::transaction(function () use ($scheduleDate, $stage, $actorUserId, $campusId, $notes): SchedulePublication {
            $now = now();

            $slotQuery = OcsSlot::query()
                ->whereDate('schedule_date', $scheduleDate)
                ->where('status', '!=', ScheduleStatus::CANCELLED->value);

            $taskQuery = FacultyDprTask::query()
                ->whereDate('schedule_date', $scheduleDate)
                ->where('status', '!=', ScheduleStatus::CANCELLED->value);

            if ($campusId !== null) {
                $slotQuery->where('campus_id', $campusId);
                $taskQuery->where('campus_id', $campusId);
            }

            $slotsCount = $slotQuery->update([
                'status' => ScheduleStatus::PUBLISHED->value,
                'published_at' => $now,
                'published_by' => $actorUserId,
            ]);

            $tasksCount = $taskQuery->update([
                'status' => ScheduleStatus::PUBLISHED->value,
                'published_at' => $now,
                'publication_stage' => $stage->value,
            ]);

            $facultySummaryQuery = FacultyDprTask::query()
                ->whereDate('schedule_date', $scheduleDate)
                ->where('status', ScheduleStatus::PUBLISHED->value)
                ->where('task_type', '!=', TaskType::LUNCH_BREAK->value);

            if ($campusId !== null) {
                $facultySummaryQuery->where('campus_id', $campusId);
            }

            $tasksByFaculty = $facultySummaryQuery->get()->groupBy('faculty_id');
            $facultyIds = $tasksByFaculty->keys()->all();

            $faculties = Faculty::query()
                ->with('user.pushSubscriptions')
                ->whereIn('id', $facultyIds)
                ->get()
                ->keyBy('id');

            $actor = User::query()->find($actorUserId);
            $stageLabel = match ($stage) {
                PublicationStage::TARGET_5PM => '5:00 PM Target Release',
                PublicationStage::FINAL_10PM => '10:00 PM Final Cutoff',
                PublicationStage::MORNING_EMERGENCY => 'Morning Emergency Update',
                PublicationStage::DRAFT => 'Draft Update',
            };

            $notifiedCount = 0;
            foreach ($tasksByFaculty as $facId => $tasks) {
                $faculty = $faculties->get($facId);
                if ($faculty === null) {
                    continue;
                }

                $totalMins = $tasks->sum('duration_minutes');
                $hoursText = number_format($totalMins / 60, 2);
                $clashCount = $tasks->filter(fn ($t) => $t->has_fac_clash || $t->has_room_clash)->count();

                $changes = [
                    ['field' => 'Release Stage', 'old' => 'Previous / Draft', 'new' => $stageLabel],
                    ['field' => 'Total Schedule', 'old' => '—', 'new' => "{$tasks->count()} tasks ({$hoursText} hrs)"],
                ];
                if ($clashCount > 0) {
                    $changes[] = ['field' => 'Clashes Flagged', 'old' => '0', 'new' => "{$clashCount} conflict(s) require attention"];
                }

                $result = $this->notificationService->sendScheduleUpdatedAlert(
                    faculty: $faculty,
                    scheduleDate: $scheduleDate,
                    stage: $stage,
                    taskCount: $tasks->count(),
                    totalMinutes: $totalMins,
                    actor: $actor,
                    changes: $changes,
                );

                if ($result['web_push_logged'] > 0 || $result['whatsapp_logged'] > 0) {
                    $notifiedCount++;
                }
            }

            $pub = SchedulePublication::query()->create([
                'schedule_date' => $scheduleDate,
                'campus_id' => $campusId,
                'stage' => $stage->value,
                'published_by' => $actorUserId,
                'slots_count' => $slotsCount,
                'tasks_count' => $tasksCount,
                'notified_teachers_count' => $notifiedCount,
                'notes' => $notes,
                'published_at' => $now,
            ]);

            AuditTrail::query()->create([
                'actor_user_id' => $actorUserId,
                'entity_type' => 'SchedulePublication',
                'entity_id' => $pub->id,
                'action' => 'PUBLISH_SCHEDULE',
                'new_values' => [
                    'schedule_date' => $scheduleDate,
                    'campus_id' => $campusId,
                    'stage' => $stage->value,
                    'slots_count' => $slotsCount,
                    'tasks_count' => $tasksCount,
                    'notified_teachers_count' => $notifiedCount,
                ],
                'reason' => $notes,
                'created_at' => $now,
            ]);

            return $pub;
        });

        return $publication;
    }
}
