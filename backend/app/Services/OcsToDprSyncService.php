<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\FacultyDprTask;
use App\Models\OcsSlot;
use App\Models\TaskTypeOption;
use Illuminate\Support\Facades\DB;

final class OcsToDprSyncService
{
    public function __construct(private readonly ClashDetectionService $clashService) {}

    /**
     * Sync an OCS Matrix cell into its corresponding FacultyDprTask row and recompute date clashes.
     * Enforces execution-campus credit attribution for Video Recording slots.
     */
    public function syncSlot(OcsSlot $slot): ?FacultyDprTask
    {
        return DB::transaction(function () use ($slot): ?FacultyDprTask {
            $dprTask = $this->syncSlotWithoutRecompute($slot);
            $this->clashService->recomputeForDate($slot->schedule_date->toDateString());

            return $dprTask?->fresh();
        });
    }

    public function syncSlotWithoutRecompute(OcsSlot $slot): ?FacultyDprTask
    {
        $existingTask = FacultyDprTask::query()->where('ocs_slot_id', $slot->id)->first();
        if ($slot->faculty_id === null) {
            if ($existingTask !== null && $existingTask->hasHistoricalRecords()) {
                return $existingTask;
            }
            if ($existingTask !== null) {
                $existingTask->delete();
            }

            return null;
        }

        $taskCode = TaskTypeOption::normalizeCode($slot->task_type);
        $creditCampusId = $taskCode === 'VIDEO_RECORDING'
            ? ($slot->execution_campus_id ?? $slot->campus_id)
            : $slot->campus_id;

        $payload = [
            'schedule_date' => $slot->schedule_date->toDateString(),
            'faculty_id' => $slot->faculty_id,
            'substitute_faculty_id' => $slot->substitute_faculty_id,
            'campus_id' => $slot->campus_id,
            'credit_campus_id' => $creditCampusId,
            'building_id' => $slot->building_id,
            'room_id' => $slot->room_id,
            'batch_id' => $slot->batch_id,
            'batch_display' => $slot->batch_display,
            'short_class_label' => $slot->short_class_label,
            'subject' => $slot->subject,
            'topic_name' => $slot->topic_name,
            'planned_dsp_lecture_id' => $slot->planned_dsp_lecture_id,
            'task_type' => $taskCode,
            'is_self_study' => (bool) $slot->is_self_study,
            'start_time' => $slot->start_time,
            'end_time' => $slot->end_time,
            'duration_minutes' => $slot->duration_minutes,
            'day_rule' => $slot->day_rule,
            'status' => $slot->status->value,
            'published_at' => $slot->published_at,
            'last_published_changed_at' => $slot->last_published_changed_at,
            'source' => $slot->source,
            'raw_task_label' => $slot->raw_task_label,
        ];

        // Preserve immutable ownership & window boundaries on mid-lecture-shifted tasks.
        if ($existingTask !== null && (bool) ($existingTask->has_mid_lecture_shift ?? false)) {
            unset(
                $payload['faculty_id'],
                $payload['substitute_faculty_id'],
                $payload['start_time'],
                $payload['end_time'],
                $payload['duration_minutes'],
            );
        }

        $dprTask = FacultyDprTask::query()->updateOrCreate(
            ['ocs_slot_id' => $slot->id],
            $payload,
        );

        return $dprTask->fresh();
    }

    public function deleteSlotWithoutRecompute(OcsSlot $slot): void
    {
        $slot->delete();
    }

    public function deleteSlotAndResync(OcsSlot $slot): void
    {
        $scheduleDate = $slot->schedule_date->toDateString();

        DB::transaction(function () use ($slot, $scheduleDate): void {
            $slot->delete();
            $this->clashService->recomputeForDate($scheduleDate);
        });
    }
}
