<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\PublicationStage;
use App\Enums\ScheduleStatus;
use App\Models\AuditTrail;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\OcsSlot;
use App\Models\SchedulePublication;
use App\Models\User;
use App\Support\DateFilter;
use App\Support\DurationFormatter;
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

        $dispatchJobs = [];
        $actor = null;

        $publication = DB::transaction(function () use ($scheduleDate, $stage, $actorUserId, $campusId, $notes, &$dispatchJobs, &$actor): SchedulePublication {
            $now = now();

            $slotQuery = DateFilter::eq(
                OcsSlot::query()->where('status', '!=', ScheduleStatus::CANCELLED->value),
                'schedule_date',
                $scheduleDate,
            );

            $taskQuery = DateFilter::eq(
                FacultyDprTask::query()->where('status', '!=', ScheduleStatus::CANCELLED->value),
                'schedule_date',
                $scheduleDate,
            );

            if ($campusId !== null) {
                $slotQuery->where('campus_id', $campusId);
                $taskQuery->where('campus_id', $campusId);
            }

            $priorPubExists = DateFilter::eq(
                SchedulePublication::query()->when($campusId !== null, fn ($q) => $q->where(function ($sub) use ($campusId): void {
                    $sub->where('campus_id', $campusId)->orWhereNull('campus_id');
                })),
                'schedule_date',
                $scheduleDate,
            )->exists();

            $changedSlots = (clone $slotQuery)
                ->where(function ($q): void {
                    $q->where('has_unpublished_changes', true)
                        ->orWhere('status', ScheduleStatus::DRAFT->value);
                })
                ->get(['faculty_id', 'last_change_note', 'batch_display', 'start_time']);

            $changedFacultyIds = $changedSlots
                ->pluck('faculty_id')
                ->filter()
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();

            $changeNotesByFaculty = [];
            foreach ($changedSlots as $changedSlot) {
                if ($changedSlot->faculty_id === null) {
                    continue;
                }
                $fid = (int) $changedSlot->faculty_id;
                $note = trim((string) ($changedSlot->last_change_note ?? ''));
                $timeTag = substr((string) $changedSlot->start_time, 0, 5);
                $label = $note !== ''
                    ? "{$timeTag} ({$changedSlot->batch_display}): {$note}"
                    : "{$timeTag} ({$changedSlot->batch_display}) updated";
                $changeNotesByFaculty[$fid][] = $label;
            }

            $isTargetedAlert = $stage === PublicationStage::MORNING_EMERGENCY
                || ($priorPubExists && $changedFacultyIds !== []);

            $slotsCount = $slotQuery->update([
                'status' => ScheduleStatus::PUBLISHED->value,
                'has_unpublished_changes' => false,
                'last_change_note' => null,
                'published_at' => $now,
                'published_by' => $actorUserId,
            ]);

            $tasksCount = $taskQuery->update([
                'status' => ScheduleStatus::PUBLISHED->value,
                'published_at' => $now,
                'publication_stage' => $stage->value,
            ]);

            $facultySummaryQuery = DateFilter::eq(
                FacultyDprTask::query()
                    ->where('status', ScheduleStatus::PUBLISHED->value)
                    ->where('task_type', '!=', 'LUNCH_BREAK'),
                'schedule_date',
                $scheduleDate,
            );

            if ($campusId !== null) {
                $facultySummaryQuery->where('campus_id', $campusId);
            }

            if ($isTargetedAlert) {
                $facultySummaryQuery->whereIn(
                    'faculty_id',
                    $changedFacultyIds !== [] ? $changedFacultyIds : [-1],
                );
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
                $durationText = DurationFormatter::formatMinutes($totalMins);
                $clashCount = $tasks->filter(fn ($t) => $t->has_fac_clash || $t->has_room_clash)->count();

                $changes = [
                    ['field' => 'Release Stage', 'old' => 'Previous / Draft', 'new' => $stageLabel],
                    ['field' => 'Total Schedule', 'old' => '—', 'new' => "{$tasks->count()} tasks ({$durationText})"],
                ];
                if (! empty($changeNotesByFaculty[(int) $facId])) {
                    $changes[] = [
                        'field' => 'Updated Slots',
                        'old' => 'Modified',
                        'new' => implode('; ', array_slice(array_values(array_unique($changeNotesByFaculty[(int) $facId])), 0, 4)),
                    ];
                }
                if ($clashCount > 0) {
                    $changes[] = ['field' => 'Clashes Flagged', 'old' => '0', 'new' => "{$clashCount} conflict(s) require attention"];
                }

                $dispatchJobs[] = [
                    'faculty' => $faculty,
                    'taskCount' => $tasks->count(),
                    'totalMinutes' => (int) $totalMins,
                    'changes' => $changes,
                ];
                $notifiedCount++;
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

        foreach ($dispatchJobs as $job) {
            $this->notificationService->sendScheduleUpdatedAlert(
                faculty: $job['faculty'],
                scheduleDate: $scheduleDate,
                stage: $stage,
                taskCount: $job['taskCount'],
                totalMinutes: $job['totalMinutes'],
                actor: $actor,
                changes: $job['changes'],
            );
        }

        return $publication;
    }

    /**
     * Determine the recommended Publish Stage based on IST clock & previous releases for that date.
     * In the evening (>= 17:30 IST) or after 5 PM release, auto-selects FINAL_10PM without auto-publishing.
     *
     * @return array{
     *   recommended_stage: string,
     *   auto_stage_reason: string,
     *   is_evening_window: bool,
     *   unpublished_changes_count: int,
     *   unpublished_by_division: array<string, int>,
     *   latest_publication: ?array<string, mixed>
     * }
     */
    public function recommendedStageForDate(string $scheduleDate, ?int $campusId = null): array
    {
        $nowIst = now('Asia/Kolkata');
        $isEvening = $nowIst->hour > 17 || ($nowIst->hour === 17 && $nowIst->minute >= 30);

        $pubQuery = DateFilter::eq(
            SchedulePublication::query()->with('publisher:id,name'),
            'schedule_date',
            $scheduleDate,
        );
        if ($campusId !== null) {
            $pubQuery->where(function ($q) use ($campusId): void {
                $q->where('campus_id', $campusId)->orWhereNull('campus_id');
            });
        }
        $latestPub = $pubQuery->orderByDesc('id')->first();

        $recommended = PublicationStage::TARGET_5PM;
        $reason = 'Daytime scheduling window (5:00 PM Target Publish). Click Publish & Alert when ready.';

        if ($latestPub !== null && $latestPub->stage === PublicationStage::FINAL_10PM->value && $scheduleDate === $nowIst->toDateString() && $nowIst->hour < 12) {
            $recommended = PublicationStage::MORNING_EMERGENCY;
            $reason = 'Final cutoff already released — switched to Morning Emergency Update (manual publish).';
        } elseif ($isEvening || ($latestPub !== null && in_array($latestPub->stage, [PublicationStage::TARGET_5PM->value, PublicationStage::FINAL_10PM->value], true))) {
            $recommended = PublicationStage::FINAL_10PM;
            $reason = $isEvening
                ? 'Evening Auto Stage: 10:00 PM Final Cutoff selected (publishes only when you click Publish).'
                : '5:00 PM Target already published — Evening 10:00 PM Final Cutoff ready.';
        }

        $changedSlots = DateFilter::eq(
            OcsSlot::query()
                ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                ->where(function ($q): void {
                    $q->where('has_unpublished_changes', true)
                        ->orWhere('status', ScheduleStatus::DRAFT->value);
                })
                ->when($campusId !== null, fn ($q) => $q->where('campus_id', $campusId)),
            'schedule_date',
            $scheduleDate,
        )->get(['id', 'ocs_division_id']);

        $byDiv = [];
        foreach ($changedSlots as $s) {
            $key = (string) ($s->ocs_division_id ?? 'UNASSIGNED');
            $byDiv[$key] = ($byDiv[$key] ?? 0) + 1;
        }

        return [
            'recommended_stage' => $recommended->value,
            'auto_stage_reason' => $reason,
            'is_evening_window' => $isEvening,
            'unpublished_changes_count' => $changedSlots->count(),
            'unpublished_by_division' => $byDiv,
            'latest_publication' => $latestPub ? [
                'id' => $latestPub->id,
                'stage' => $latestPub->stage,
                'slots_count' => $latestPub->slots_count,
                'notified_teachers_count' => $latestPub->notified_teachers_count,
                'published_by_name' => $latestPub->publisher?->name,
                'published_at' => $latestPub->published_at?->toIso8601String(),
            ] : null,
        ];
    }
}
