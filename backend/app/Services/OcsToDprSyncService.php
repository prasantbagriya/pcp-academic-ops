<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MonitoringStatus;
use App\Enums\ScheduleStatus;
use App\Models\AuditTrail;
use App\Models\FacultyDprTask;
use App\Models\FacultyPenaltyEntry;
use App\Models\MonitoringLog;
use App\Models\OcsSlot;
use App\Models\TaskTypeOption;
use App\Models\TeacherPunctualityFlag;
use App\Models\User;
use App\Support\DateFilter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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

    /**
     * Reconcile MonitoringLog, credit attribution, late flags, penalties, and DSP sessions
     * after an Admin/Academic Head edits a started class slot.
     */
    public function reconcileAfterStartedEdit(
        FacultyDprTask $task,
        ?int $oldFacultyId,
        string $reason,
        User $actor,
    ): void {
        if ((bool) ($task->has_mid_lecture_shift ?? false)) {
            return;
        }

        $task->load(['monitoringLog', 'eodTeachingLog']);
        $log = $task->monitoringLog;
        $taskDate = $task->schedule_date->toDateString();
        $newFacultyId = $task->faculty_id !== null ? (int) $task->faculty_id : null;

        if ($log !== null) {
            $schedStart = $this->clashService->toMinutes((string) $task->start_time);
            $schedEnd = $this->clashService->toMinutes((string) $task->end_time);
            $maxDuration = max(0, $schedEnd - $schedStart);

            $creditMins = (int) $log->credit_minutes;
            $lateRoomJoin = (int) $log->late_room_join_minutes;
            $creditFacultyId = $log->credit_faculty_id;

            if (in_array($log->status, [MonitoringStatus::NAHI_HUA, MonitoringStatus::CHHUTTI, MonitoringStatus::CANCELLED], true)) {
                $creditMins = 0;
                $creditFacultyId = null;
                $lateRoomJoin = 0;
            } elseif ($log->status === MonitoringStatus::HELD) {
                $actualIn = $log->actual_in_time ? $this->clashService->toMinutes((string) $log->actual_in_time) : null;
                $actualOut = $log->actual_out_time ? $this->clashService->toMinutes((string) $log->actual_out_time) : null;
                if ($actualIn !== null && $actualOut !== null && $actualOut > $actualIn) {
                    $clampedStart = max($actualIn, $schedStart);
                    $clampedEnd = min($actualOut, $schedEnd);
                    $creditMins = max(0, $clampedEnd - $clampedStart);
                } elseif ($maxDuration > 0 && $creditMins > $maxDuration) {
                    $creditMins = $maxDuration;
                }
                $lateRoomJoin = $actualIn !== null ? max(0, $actualIn - $schedStart) : 0;
                $effectiveCreditOwner = $log->substitute_faculty_id ?? $task->substitute_faculty_id ?? $newFacultyId;
                $creditFacultyId = $creditMins > 0 ? $effectiveCreditOwner : null;
                $effectiveArrival = $log->teacher_arrived_at
                    ? $this->clashService->toMinutes((string) $log->teacher_arrived_at)
                    : $actualIn;
                $arrivedOnTime = $effectiveArrival !== null
                    ? $effectiveArrival <= $schedStart
                    : (bool) $log->teacher_arrived_on_time;
            }

            $existingRemark = trim((string) ($log->remark ?? ''));
            $editTag = 'Admin Edit: '.mb_substr($reason, 0, 140);
            $nextRemark = str_contains($existingRemark, $editTag)
                ? $existingRemark
                : mb_substr(ltrim($existingRemark !== '' ? "{$existingRemark} | {$editTag}" : $editTag, ' |'), 0, 500);

            $logUpdate = [
                'credit_faculty_id' => $creditFacultyId,
                'credit_minutes' => $creditMins,
                'late_room_join_minutes' => $lateRoomJoin,
                'remark' => $nextRemark,
            ];
            if (isset($arrivedOnTime)) {
                $logUpdate['teacher_arrived_on_time'] = $arrivedOnTime;
            }
            $log->update($logUpdate);

            if ($oldFacultyId !== null && $oldFacultyId !== $newFacultyId && $log->substitute_faculty_id === null) {
                $this->clearTeacherAutoLateArtifacts(
                    facultyId: $oldFacultyId,
                    taskId: (int) $task->id,
                    taskDate: $taskDate,
                    reason: "Auto-cleared after Admin reassigned started class: {$reason}",
                    actor: $actor,
                );
            }

            app(PunctualityGovernanceService::class)->syncAndAlertForMonitoringLog($task->fresh(), $log->fresh(), $actor);
        } elseif ($oldFacultyId !== null && $oldFacultyId !== $newFacultyId) {
            $this->clearTeacherAutoLateArtifacts(
                facultyId: $oldFacultyId,
                taskId: (int) $task->id,
                taskDate: $taskDate,
                reason: "Auto-cleared after Admin reassigned started class: {$reason}",
                actor: $actor,
            );
        }

        app(DspTrackingEngineService::class)->syncFromMonitoringLog($task->fresh());
    }

    /**
     * Reconcile MonitoringLog, auto-late penalties, punctuality flags, and DSP sessions
     * after an Admin/Academic Head cancels (soft-archives) a started class slot.
     */
    public function reconcileAfterStartedCancel(
        FacultyDprTask $task,
        string $reason,
        User $actor,
    ): void {
        $task->load(['monitoringLog']);
        $log = $task->monitoringLog;
        $taskDate = $task->schedule_date->toDateString();

        if ($log !== null) {
            $existingRemark = trim((string) ($log->remark ?? ''));
            $cancelTag = 'Cancelled by Admin: '.mb_substr($reason, 0, 140);
            $nextRemark = str_contains($existingRemark, $cancelTag)
                ? $existingRemark
                : mb_substr(ltrim($existingRemark !== '' ? "{$existingRemark} | {$cancelTag}" : $cancelTag, ' |'), 0, 500);

            $log->update([
                'status' => MonitoringStatus::CANCELLED->value,
                'credit_faculty_id' => null,
                'credit_minutes' => 0,
                'late_room_join_minutes' => 0,
                'is_locked' => true,
                'remark' => $nextRemark,
            ]);

            app(PunctualityGovernanceService::class)->syncAndAlertForMonitoringLog($task->fresh(), $log->fresh(), $actor);
        }

        // Defense-in-depth: waive any AUTO_LATE penalty on this task even if monitoringLog was absent or reassigned.
        $this->waiveTaskAutoLatePenalties(
            taskId: (int) $task->id,
            facultyId: null,
            reason: "Auto-waived after Admin cancelled started class: {$reason}",
            actor: $actor,
        );
        $effectiveFacultyId = $log?->substitute_faculty_id ?? $task->substitute_faculty_id ?? $task->faculty_id;
        if ($effectiveFacultyId !== null) {
            $this->dismissAutoLateFlagsIfNoOtherLateClass(
                facultyId: (int) $effectiveFacultyId,
                excludedTaskId: (int) $task->id,
                taskDate: $taskDate,
                reason: "Auto-dismissed after Admin cancelled class: {$reason}",
                actor: $actor,
            );
        }

        app(DspTrackingEngineService::class)->syncFromMonitoringLog($task->fresh());
    }

    private function clearTeacherAutoLateArtifacts(
        int $facultyId,
        int $taskId,
        string $taskDate,
        string $reason,
        User $actor,
    ): void {
        $this->waiveTaskAutoLatePenalties($taskId, $facultyId, $reason, $actor);

        $this->dismissAutoLateFlagsIfNoOtherLateClass(
            facultyId: $facultyId,
            excludedTaskId: $taskId,
            taskDate: $taskDate,
            reason: $reason,
            actor: $actor,
        );
    }

    private function dismissAutoLateFlagsIfNoOtherLateClass(
        int $facultyId,
        int $excludedTaskId,
        string $taskDate,
        string $reason,
        User $actor,
    ): void {
        if (! Schema::hasTable('teacher_punctuality_flags')) {
            return;
        }

        // Preserve open day-level late flags if this teacher still has another non-cancelled late class today.
        $hasOtherLateClass = MonitoringLog::query()
            ->where('status', MonitoringStatus::HELD->value)
            ->where('late_room_join_minutes', '>', 0)
            ->where('dpr_task_id', '!=', $excludedTaskId)
            ->whereHas('dprTask', function ($q) use ($taskDate, $facultyId): void {
                $q->where('status', '!=', ScheduleStatus::CANCELLED->value)
                    ->tap(fn ($dq) => DateFilter::eq($dq, 'schedule_date', $taskDate))
                    ->where(function ($fq) use ($facultyId): void {
                        $fq->where('faculty_id', $facultyId)
                            ->orWhere('substitute_faculty_id', $facultyId);
                    });
            })
            ->where(function ($q) use ($facultyId): void {
                $q->where('credit_faculty_id', $facultyId)
                    ->orWhere('substitute_faculty_id', $facultyId)
                    ->orWhere(function ($oq) use ($facultyId): void {
                        $oq->whereNull('substitute_faculty_id')
                            ->whereHas('dprTask', fn ($tq) => $tq->where('faculty_id', $facultyId));
                    });
            })
            ->exists();

        if ($hasOtherLateClass) {
            return;
        }

        TeacherPunctualityFlag::query()
            ->where('faculty_id', $facultyId)
            ->whereIn('flag_scope', ['SINGLE_LATE', 'LUNCH_LATE'])
            ->where('trigger_mode', 'AUTO_DETECTED')
            ->where('status', 'OPEN')
            ->tap(fn ($q) => DateFilter::eq($q, 'flag_date', $taskDate))
            ->update([
                'status' => 'DISMISSED',
                'resolution_note' => mb_substr($reason, 0, 250),
                'resolved_by_user_id' => $actor->id,
                'resolved_at' => now(),
            ]);
    }

    private function waiveTaskAutoLatePenalties(
        int $taskId,
        ?int $facultyId,
        string $reason,
        User $actor,
    ): void {
        if (! Schema::hasTable('faculty_penalty_entries')) {
            return;
        }
        $entries = FacultyPenaltyEntry::query()
            ->where('dpr_task_id', $taskId)
            ->where('source', 'AUTO_LATE')
            ->whereIn('status', ['ACTIVE', 'PENDING_APPROVAL'])
            ->when($facultyId !== null, fn ($q) => $q->where('faculty_id', $facultyId))
            ->get();

        foreach ($entries as $entry) {
            $oldVals = $entry->toArray();
            $entry->update([
                'status' => 'WAIVED',
                'waived_reason' => mb_substr($reason, 0, 500),
                'waived_by_user_id' => $actor->id,
                'waived_at' => now(),
            ]);
            AuditTrail::query()->create([
                'actor_user_id' => $actor->id,
                'entity_type' => 'FacultyPenaltyEntry',
                'entity_id' => $entry->id,
                'action' => 'AUTO_WAIVE_LATE_PENALTY',
                'old_values' => $oldVals,
                'new_values' => $entry->fresh()?->toArray(),
                'reason' => mb_substr($reason, 0, 500),
                'created_at' => now(),
            ]);
        }
    }
}
