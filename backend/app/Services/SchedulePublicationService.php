<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\PublicationStage;
use App\Enums\ScheduleStatus;
use App\Models\AuditTrail;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\OcsSlot;
use App\Models\OperationalPolicy;
use App\Models\SchedulePublication;
use App\Models\SchedulerComplianceLog;
use App\Models\TaskTypeOption;
use App\Models\User;
use App\Support\DateFilter;
use App\Support\DurationFormatter;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class SchedulePublicationService
{
    public function __construct(
        private readonly ClashDetectionService $clashService,
        private readonly DualNotificationService $notificationService,
    ) {}

    public function publishForDate(
        string $scheduleDate,
        ?PublicationStage $stage,
        int $actorUserId,
        ?int $campusId = null,
        ?string $notes = null,
        string $dispatchMode = 'AUTO',
        bool $isAutoDispatched = false,
    ): SchedulePublication {
        $dispatchJobs = [];
        $actor = null;
        $resolvedStage = null;
        $nowIst = now('Asia/Kolkata');
        $todayIst = $nowIst->toDateString();
        $policy = OperationalPolicy::forDate($todayIst);
        $dailyPublishTime = $policy->daily_publish_time ?: '18:00';
        $isPostDispatchDelta = false;
        $shouldQueueUntilCutoff = false;

        $publication = Cache::lock("ocs_slot_write_{$scheduleDate}", 10)->block(5, function () use (
            $scheduleDate,
            $stage,
            $actorUserId,
            $campusId,
            $notes,
            $dispatchMode,
            $isAutoDispatched,
            $policy,
            $dailyPublishTime,
            $nowIst,
            $todayIst,
            &$dispatchJobs,
            &$actor,
            &$resolvedStage,
            &$isPostDispatchDelta,
            &$shouldQueueUntilCutoff
        ): SchedulePublication {
            $this->clashService->recomputeForDate($scheduleDate);

            if (! $isAutoDispatched && ($policy->require_room_to_publish ?? true)) {
                $missingRooms = $this->slotsMissingRequiredRoom($scheduleDate, $campusId);
                if ($missingRooms !== []) {
                    $preview = implode(', ', array_slice($missingRooms, 0, 5));
                    $extra = count($missingRooms) > 5 ? ' and '.(count($missingRooms) - 5).' more' : '';
                    throw ValidationException::withMessages([
                        'room_id' => [
                            'Cannot publish schedule: room assignment is required for '.$preview.$extra.'. Assign rooms first or toggle off "Require Room to Publish" in Settings.',
                        ],
                    ]);
                }
            }

            $resolvedStage = $stage ?? (
                $isAutoDispatched
                    ? PublicationStage::SCHEDULED_RELEASE
                    : PublicationStage::MANUAL_UPDATE
            );

            $alreadyDispatchedForScope = $this->isInitialDispatchedFor($scheduleDate, $campusId);
            $isPostDispatchDelta = $resolvedStage === PublicationStage::MORNING_EMERGENCY || $alreadyDispatchedForScope;

            $normalizedMode = strtoupper(trim($dispatchMode));
            $shouldQueueUntilCutoff = ! $isAutoDispatched
                && ! $isPostDispatchDelta
                && $resolvedStage !== PublicationStage::MORNING_EMERGENCY
                && $normalizedMode !== 'IMMEDIATE'
                && (
                    $normalizedMode === 'AT_SCHEDULED_TIME'
                    || ($scheduleDate > $todayIst && $nowIst->format('H:i') < $dailyPublishTime)
                );

            return DB::transaction(function () use (
                $scheduleDate,
                $resolvedStage,
                $actorUserId,
                $campusId,
                $notes,
                $isAutoDispatched,
                $isPostDispatchDelta,
                $shouldQueueUntilCutoff,
                $dailyPublishTime,
                $todayIst,
                &$dispatchJobs,
                &$actor
            ): SchedulePublication {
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

                $changedSlots = (clone $slotQuery)
                    ->where(function ($q): void {
                        $q->where('has_unpublished_changes', true)
                            ->orWhere('status', ScheduleStatus::DRAFT->value);
                    })
                    ->get(['id', 'faculty_id', 'substitute_faculty_id', 'last_change_note', 'batch_display', 'start_time']);

                $changedDraftManualTasks = (clone $taskQuery)
                    ->whereNull('ocs_slot_id')
                    ->where('status', ScheduleStatus::DRAFT->value)
                    ->get(['id', 'faculty_id', 'substitute_faculty_id', 'batch_display', 'start_time']);

                $changedFacultyIdSet = [];
                $changeNotesByFaculty = [];
                foreach ($changedSlots as $changedSlot) {
                    $note = trim((string) ($changedSlot->last_change_note ?? ''));
                    $timeTag = substr((string) $changedSlot->start_time, 0, 5);
                    $label = $note !== ''
                        ? "{$timeTag} ({$changedSlot->batch_display}): {$note}"
                        : "{$timeTag} ({$changedSlot->batch_display}) updated";
                    foreach ([$changedSlot->faculty_id, $changedSlot->substitute_faculty_id] as $candFid) {
                        if ($candFid === null) {
                            continue;
                        }
                        $fid = (int) $candFid;
                        $changedFacultyIdSet[$fid] = true;
                        $changeNotesByFaculty[$fid][] = $label;
                    }
                }
                foreach ($changedDraftManualTasks as $manualTask) {
                    $timeTag = substr((string) $manualTask->start_time, 0, 5);
                    $label = "{$timeTag} ({$manualTask->batch_display}) added";
                    foreach ([$manualTask->faculty_id, $manualTask->substitute_faculty_id] as $candFid) {
                        if ($candFid === null) {
                            continue;
                        }
                        $fid = (int) $candFid;
                        $changedFacultyIdSet[$fid] = true;
                        $changeNotesByFaculty[$fid][] = $label;
                    }
                }

                if ($isPostDispatchDelta && Schema::hasTable('audit_trails')) {
                    $lastPubAt = DateFilter::eq(
                        SchedulePublication::query()
                            ->when($campusId !== null, fn ($q) => $q->where(fn ($w) => $w->where('campus_id', $campusId)->orWhereNull('campus_id'))),
                        'schedule_date',
                        $scheduleDate,
                    )->orderByDesc('published_at')->value('published_at');

                    $slotIds = $changedSlots->pluck('id')->all();
                    $manualIds = $changedDraftManualTasks->pluck('id')->all();
                    if ($lastPubAt !== null && ($slotIds !== [] || $manualIds !== [])) {
                        $recentAudits = AuditTrail::query()
                            ->where('created_at', '>=', $lastPubAt)
                            ->where(function ($aq) use ($slotIds, $manualIds): void {
                                if ($slotIds !== []) {
                                    $aq->orWhere(fn ($q) => $q->where('entity_type', 'OcsSlot')->whereIn('entity_id', $slotIds));
                                }
                                if ($manualIds !== []) {
                                    $aq->orWhere(fn ($q) => $q->where('entity_type', 'FacultyDprTask')->whereIn('entity_id', $manualIds));
                                }
                            })
                            ->get(['old_values', 'new_values']);
                        foreach ($recentAudits as $ra) {
                            $oldVals = is_array($ra->old_values) ? $ra->old_values : [];
                            $newVals = is_array($ra->new_values) ? $ra->new_values : [];
                            foreach (['faculty_id', 'substitute_faculty_id'] as $fk) {
                                $oldFid = isset($oldVals[$fk]) ? (int) $oldVals[$fk] : 0;
                                $newFid = isset($newVals[$fk]) ? (int) $newVals[$fk] : 0;
                                if ($oldFid > 0 && $oldFid !== $newFid) {
                                    $changedFacultyIdSet[$oldFid] = true;
                                    $changeNotesByFaculty[$oldFid][] = 'Slot reassigned or removed';
                                }
                            }
                        }
                    }
                }

                $changedFacultyIds = array_keys($changedFacultyIdSet);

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
                    'publication_stage' => $resolvedStage->value,
                ]);

                $actor = User::query()->find($actorUserId);

                if (! $shouldQueueUntilCutoff) {
                    $dispatchJobs = $this->collectDispatchJobsForScope(
                        scheduleDate: $scheduleDate,
                        campusId: $campusId,
                        stage: $resolvedStage,
                        dailyPublishTime: $dailyPublishTime,
                        targetedFacultyIds: $isPostDispatchDelta ? ($changedFacultyIds !== [] ? $changedFacultyIds : [-1]) : null,
                        changeNotesByFaculty: $changeNotesByFaculty,
                    );
                }

                $scheduledDispatchAt = null;
                if ($shouldQueueUntilCutoff) {
                    $targetDispatchDate = Carbon::createFromFormat('Y-m-d', $scheduleDate, 'Asia/Kolkata')
                        ->subDay()
                        ->toDateString();
                    $dispatchDate = $targetDispatchDate > $todayIst ? $targetDispatchDate : $todayIst;
                    $scheduledDispatchAt = Carbon::createFromFormat('Y-m-d H:i', "{$dispatchDate} {$dailyPublishTime}", 'Asia/Kolkata')
                        ->setTimezone((string) config('app.timezone', 'UTC'));
                }

                $publishKind = $isAutoDispatched
                    ? 'AUTO_CUTOFF'
                    : ($isPostDispatchDelta ? 'EDIT_DELTA' : 'INITIAL');

                $pubAttributes = [
                    'schedule_date' => $scheduleDate,
                    'campus_id' => $campusId,
                    'stage' => $resolvedStage->value,
                    'published_by' => $actorUserId,
                    'slots_count' => $slotsCount,
                    'tasks_count' => $tasksCount,
                    'notified_teachers_count' => count($dispatchJobs),
                    'notes' => $notes,
                    'published_at' => $now,
                ];

                if ($this->hasExtendedPublicationColumns()) {
                    $pubAttributes['publish_kind'] = $publishKind;
                    $pubAttributes['is_auto_dispatched'] = $isAutoDispatched;
                    $pubAttributes['notifications_dispatched'] = ! $shouldQueueUntilCutoff;
                    $pubAttributes['scheduled_dispatch_at'] = $scheduledDispatchAt;
                    $pubAttributes['notifications_dispatched_at'] = $shouldQueueUntilCutoff ? null : $now;
                }

                $pub = SchedulePublication::query()->create($pubAttributes);

                AuditTrail::query()->create([
                    'actor_user_id' => $actorUserId,
                    'entity_type' => 'SchedulePublication',
                    'entity_id' => $pub->id,
                    'action' => $isAutoDispatched ? 'AUTO_PUBLISH_SCHEDULE' : 'PUBLISH_SCHEDULE',
                    'new_values' => [
                        'schedule_date' => $scheduleDate,
                        'campus_id' => $campusId,
                        'stage' => $resolvedStage->value,
                        'publish_kind' => $publishKind,
                        'notifications_dispatched' => ! $shouldQueueUntilCutoff,
                        'slots_count' => $slotsCount,
                        'tasks_count' => $tasksCount,
                        'notified_teachers_count' => count($dispatchJobs),
                    ],
                    'reason' => $notes,
                    'created_at' => $now,
                ]);

                return $pub;
            });
        });

        foreach ($dispatchJobs as $job) {
            $this->notificationService->sendScheduleUpdatedAlert(
                faculty: $job['faculty'],
                scheduleDate: $scheduleDate,
                stage: $resolvedStage,
                taskCount: $job['taskCount'],
                totalMinutes: $job['totalMinutes'],
                actor: $actor,
                changes: $job['changes'],
            );
        }

        $datePolicy = OperationalPolicy::forDate($scheduleDate);
        $schedulerCutoff = (Schema::hasColumn('operational_policies', 'scheduler_submission_cutoff')
            ? (string) ($datePolicy->scheduler_submission_cutoff ?: '17:00')
            : '17:00');
        $schedulerCutoff = preg_match('/^\d{2}:\d{2}$/', $schedulerCutoff) === 1 ? $schedulerCutoff : '17:00';
        $targetDeadlineIst = Carbon::createFromFormat('Y-m-d', $scheduleDate, 'Asia/Kolkata')
            ->subDay()
            ->setTimeFromTimeString($schedulerCutoff.':00');
        $varianceMinutes = (int) round(($nowIst->timestamp - $targetDeadlineIst->timestamp) / 60);
        $submissionStatus = $isPostDispatchDelta
            ? 'POST_CUTOFF_EDIT'
            : ($isAutoDispatched
                ? 'LATE'
                : ($varianceMinutes < 0 ? 'EARLY' : ($varianceMinutes === 0 ? 'ON_TIME' : 'LATE')));
        $varianceDesc = $varianceMinutes < 0
            ? abs($varianceMinutes).'m early'
            : ($varianceMinutes === 0 ? 'on exact cutoff' : $varianceMinutes.'m late');

        $this->recordComplianceLog(
            scheduleDate: $scheduleDate,
            campusId: $campusId,
            cutoffTime: $schedulerCutoff,
            eventType: $isPostDispatchDelta
                ? 'POST_CUTOFF_EDIT'
                : ($submissionStatus === 'LATE' ? 'PUBLISHED_LATE' : 'PUBLISHED_ON_TIME'),
            actorUserId: $actorUserId,
            details: $isAutoDispatched
                ? "Auto-published after cutoff ({$dailyPublishTime} IST); {$publication->slots_count} slots ({$varianceDesc} vs {$schedulerCutoff} IST submission cutoff)."
                : ($isPostDispatchDelta
                    ? "Post-publish edit dispatched to {$publication->notified_teachers_count} teacher(s) ({$varianceDesc} vs {$schedulerCutoff} IST)."
                    : "Submitted {$publication->slots_count} slots ({$varianceDesc} vs {$schedulerCutoff} IST deadline; stage: {$resolvedStage->value})."),
            submissionStatus: $submissionStatus,
            varianceMinutes: $varianceMinutes,
            targetDeadlineAt: $targetDeadlineIst->copy()->setTimezone((string) config('app.timezone', 'UTC')),
            submittedAtIst: $nowIst->format('d M Y, h:i A').' IST',
        );

        return $publication;
    }

    /**
     * Flush pending queued publications whose scheduled dispatch time arrived, and auto-publish
     * any active wings for tomorrow once Super Admin's daily publish cutoff time passes.
     *
     * @return array{queued_wings_dispatched: int, auto_published_wings: int, teachers_notified: int}
     */
    public function dispatchDueSchedules(?Carbon $nowIst = null): array
    {
        $nowIst ??= now('Asia/Kolkata');
        $policy = OperationalPolicy::forDate($nowIst->toDateString());
        $dailyPublishTime = $policy->daily_publish_time ?: '18:00';
        $autoEnabled = (bool) ($policy->auto_publish_enabled ?? true);
        $nowApp = $nowIst->copy()->setTimezone((string) config('app.timezone', 'UTC'));
        $tomorrowIst = $nowIst->copy()->addDay()->toDateString();

        $queuedDispatched = 0;
        $autoPublished = 0;
        $teachersNotified = 0;

        $lock = Cache::lock('ocs_daily_publish_dispatch', 55);
        if (! $lock->get()) {
            return ['queued_wings_dispatched' => 0, 'auto_published_wings' => 0, 'teachers_notified' => 0];
        }

        try {
            $queuedDispatched += $this->flushQueuedPublications($nowApp, $dailyPublishTime, $teachersNotified);

            if ($autoEnabled && $nowIst->format('H:i') >= $dailyPublishTime) {
                $systemActorId = (int) (User::query()
                    ->where(fn ($q) => $q->where('is_super_admin', true)->orWhere('role', 'ADMIN_HEAD'))
                    ->where('is_active', true)
                    ->orderBy('id')
                    ->value('id')
                    ?? User::query()->orderBy('id')->value('id')
                    ?? 1);

                $campuses = Campus::query()->where('is_active', true)->get();
                $calendarService = app(AcademicCalendarService::class);
                foreach ($campuses as $campus) {
                    if ($this->isInitialDispatchedFor($tomorrowIst, $campus->id)) {
                        continue;
                    }

                    $holiday = $calendarService->activeDayOnDate($tomorrowIst, $campus->id);
                    if ($holiday !== null && $holiday->blocksOperations()) {
                        continue;
                    }

                    $hasSlots = DateFilter::eq(
                        OcsSlot::query()
                            ->where('campus_id', $campus->id)
                            ->where('status', '!=', ScheduleStatus::CANCELLED->value),
                        'schedule_date',
                        $tomorrowIst,
                    )->exists();

                    if (! $hasSlots) {
                        continue;
                    }

                    $this->recordComplianceLog(
                        scheduleDate: $tomorrowIst,
                        campusId: $campus->id,
                        cutoffTime: $dailyPublishTime,
                        eventType: 'MISSED_CUTOFF',
                        actorUserId: $systemActorId,
                        details: "Cutoff {$dailyPublishTime} IST passed without manual wing publish; auto-publish triggered.",
                    );

                    $pub = $this->publishForDate(
                        scheduleDate: $tomorrowIst,
                        stage: PublicationStage::SCHEDULED_RELEASE,
                        actorUserId: $systemActorId,
                        campusId: $campus->id,
                        notes: "Scheduled auto-publish at Super Admin cutoff ({$dailyPublishTime} IST)",
                        dispatchMode: 'IMMEDIATE',
                        isAutoDispatched: true,
                    );
                    $autoPublished++;
                    $teachersNotified += (int) $pub->notified_teachers_count;
                }
            }
        } finally {
            $lock->release();
        }

        return [
            'queued_wings_dispatched' => $queuedDispatched,
            'auto_published_wings' => $autoPublished,
            'teachers_notified' => $teachersNotified,
        ];
    }

    public function isInitialDispatchedFor(string $scheduleDate, ?int $campusId = null): bool
    {
        $q = DateFilter::eq(
            SchedulePublication::query()->when($campusId !== null, fn ($sub) => $sub->where(function ($w) use ($campusId): void {
                $w->where('campus_id', $campusId)->orWhereNull('campus_id');
            })),
            'schedule_date',
            $scheduleDate,
        );

        if ($this->hasExtendedPublicationColumns()) {
            $q->where('notifications_dispatched', true);
        }

        return $q->exists();
    }

    /**
     * Determine publish metadata, Super Admin configured dispatch time, and per-wing publish timestamps.
     *
     * @return array{
     *   recommended_stage: string,
     *   auto_stage_reason: string,
     *   is_evening_window: bool,
     *   daily_publish_time: string,
     *   auto_publish_enabled: bool,
     *   cutoff_passed: bool,
     *   initial_dispatched: bool,
     *   unpublished_changes_count: int,
     *   unpublished_by_division: array<string, int>,
     *   latest_publication: ?array<string, mixed>,
     *   wing_publications: list<array<string, mixed>>
     * }
     */
    public function recommendedStageForDate(string $scheduleDate, ?int $campusId = null): array
    {
        $nowIst = now('Asia/Kolkata');
        $policy = OperationalPolicy::forDate($nowIst->toDateString());
        $dailyTime = $policy->daily_publish_time ?: '18:00';
        $cutoffPassed = $nowIst->format('H:i') >= $dailyTime;
        $isEvening = $nowIst->hour > 17 || ($nowIst->hour === 17 && $nowIst->minute >= 30);

        $pubQuery = DateFilter::eq(
            SchedulePublication::query()->with(['publisher:id,name', 'campus:id,code,name']),
            'schedule_date',
            $scheduleDate,
        );
        if ($campusId !== null) {
            $pubQuery->where(function ($q) use ($campusId): void {
                $q->where('campus_id', $campusId)->orWhereNull('campus_id');
            });
        }
        $latestPub = $pubQuery->orderByDesc('id')->first();
        $initialDispatched = $this->isInitialDispatchedFor($scheduleDate, $campusId);

        $recommended = PublicationStage::TARGET_5PM;
        $reason = "Super Admin scheduled alert cutoff is {$dailyTime} IST. Publish wing schedule when ready; edited-only alerts dispatch after cutoff.";

        if ($latestPub !== null && $latestPub->stage === PublicationStage::FINAL_10PM->value && $scheduleDate === $nowIst->toDateString() && $nowIst->hour < 12) {
            $recommended = PublicationStage::MORNING_EMERGENCY;
            $reason = 'Post-release morning update — only teachers with modified slots will be notified.';
        } elseif ($initialDispatched) {
            $recommended = $isEvening ? PublicationStage::FINAL_10PM : PublicationStage::MANUAL_UPDATE;
            $reason = 'Initial schedule already dispatched — republishing will notify ONLY teachers whose slots were changed.';
        } elseif ($isEvening) {
            $recommended = PublicationStage::FINAL_10PM;
            $reason = "Evening schedule window active (Super Admin dispatch cutoff: {$dailyTime} IST).";
        } elseif ($scheduleDate > $nowIst->toDateString() && ! $cutoffPassed) {
            $reason = "Wing publish marks timetable ready immediately and queues alerts for Super Admin's {$dailyTime} IST cutoff.";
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
        )->get(['id', 'ocs_division_id', 'campus_id']);

        $byDiv = [];
        $byCampusDrafts = [];
        foreach ($changedSlots as $s) {
            $key = (string) ($s->ocs_division_id ?? 'UNASSIGNED');
            $byDiv[$key] = ($byDiv[$key] ?? 0) + 1;
            $cKey = (int) $s->campus_id;
            $byCampusDrafts[$cKey] = ($byCampusDrafts[$cKey] ?? 0) + 1;
        }

        $campuses = Campus::query()
            ->where('is_active', true)
            ->when($campusId !== null && $campusId > 0, fn ($q) => $q->where('id', $campusId))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'code', 'name']);

        $allDatePubs = DateFilter::eq(
            SchedulePublication::query()->with(['publisher:id,name']),
            'schedule_date',
            $scheduleDate,
        )->orderByDesc('id')->get();

        $slotCountsByCampus = DateFilter::eq(
            OcsSlot::query()->where('status', '!=', ScheduleStatus::CANCELLED->value),
            'schedule_date',
            $scheduleDate,
        )->selectRaw('campus_id, COUNT(*) as cnt')->groupBy('campus_id')->pluck('cnt', 'campus_id');

        $hasExtended = $this->hasExtendedPublicationColumns();
        $wingPublications = $campuses->map(function (Campus $c) use ($allDatePubs, $byCampusDrafts, $slotCountsByCampus, $dailyTime, $hasExtended): array {
            $wingPub = $allDatePubs->first(fn (SchedulePublication $p): bool => (int) ($p->campus_id ?? 0) === $c->id)
                ?? $allDatePubs->first(fn (SchedulePublication $p): bool => $p->campus_id === null);
            $dispatchedPub = $allDatePubs->first(
                fn (SchedulePublication $p): bool => ((int) ($p->campus_id ?? 0) === $c->id || $p->campus_id === null)
                    && (! $hasExtended || (bool) $p->notifications_dispatched)
            );
            $draftCount = (int) ($byCampusDrafts[$c->id] ?? 0);
            $totalSlots = (int) ($slotCountsByCampus[$c->id] ?? 0);

            $status = 'NO_SLOTS';
            if ($dispatchedPub !== null && $draftCount === 0) {
                $status = 'DISPATCHED';
            } elseif ($wingPub !== null && $hasExtended && ! $wingPub->notifications_dispatched) {
                $status = 'QUEUED_FOR_CUTOFF';
            } elseif ($totalSlots > 0) {
                $status = $dispatchedPub !== null ? 'EDITS_PENDING' : 'DRAFT_PENDING';
            }

            $pubAtIst = $wingPub?->published_at?->copy()->setTimezone('Asia/Kolkata');
            $dispAtIst = $dispatchedPub?->notifications_dispatched_at?->copy()->setTimezone('Asia/Kolkata')
                ?? ($dispatchedPub !== null ? $dispatchedPub->published_at?->copy()->setTimezone('Asia/Kolkata') : null);
            $schedAtIst = $wingPub?->scheduled_dispatch_at?->copy()->setTimezone('Asia/Kolkata');

            return [
                'campus_id' => $c->id,
                'campus_code' => $c->code,
                'campus_name' => $c->name,
                'status' => $status,
                'total_slots' => $totalSlots,
                'unpublished_changes_count' => $draftCount,
                'published_at' => $wingPub?->published_at?->toIso8601String(),
                'published_at_ist' => $pubAtIst ? $pubAtIst->format('h:i A').' IST' : null,
                'published_by_name' => $wingPub?->publisher?->name,
                'is_auto_dispatched' => (bool) ($wingPub?->is_auto_dispatched ?? false),
                'notifications_dispatched' => $dispatchedPub !== null,
                'notifications_dispatched_at_ist' => $dispAtIst ? $dispAtIst->format('h:i A').' IST' : null,
                'scheduled_dispatch_at_ist' => $schedAtIst ? $schedAtIst->format('h:i A').' IST' : "{$dailyTime} IST",
            ];
        })->values()->all();

        $pubIst = $latestPub?->published_at?->copy()->setTimezone('Asia/Kolkata');
        $dispIst = $latestPub?->notifications_dispatched_at?->copy()->setTimezone('Asia/Kolkata');

        return [
            'recommended_stage' => $recommended->value,
            'auto_stage_reason' => $reason,
            'is_evening_window' => $isEvening,
            'daily_publish_time' => $dailyTime,
            'auto_publish_enabled' => (bool) ($policy->auto_publish_enabled ?? true),
            'cutoff_passed' => $cutoffPassed,
            'initial_dispatched' => $initialDispatched,
            'unpublished_changes_count' => $changedSlots->count(),
            'unpublished_by_division' => $byDiv,
            'wing_publications' => $wingPublications,
            'latest_publication' => $latestPub ? [
                'id' => $latestPub->id,
                'campus_id' => $latestPub->campus_id,
                'campus_code' => $latestPub->campus?->code,
                'stage' => $latestPub->stage->value,
                'publish_kind' => $latestPub->publish_kind,
                'is_auto_dispatched' => (bool) ($latestPub->is_auto_dispatched ?? false),
                'notifications_dispatched' => (bool) ($latestPub->notifications_dispatched ?? true),
                'slots_count' => $latestPub->slots_count,
                'notified_teachers_count' => $latestPub->notified_teachers_count,
                'published_by_name' => $latestPub->publisher?->name,
                'published_at' => $latestPub->published_at?->toIso8601String(),
                'published_at_ist' => $pubIst ? $pubIst->format('h:i A').' IST' : null,
                'notifications_dispatched_at_ist' => $dispIst ? $dispIst->format('h:i A').' IST' : null,
            ] : null,
        ];
    }

    /**
     * Flush queued pre-cutoff publications once Super Admin scheduled dispatch time is reached.
     */
    private function flushQueuedPublications(Carbon $nowApp, string $dailyPublishTime, int &$teachersNotified): int
    {
        if (! $this->hasExtendedPublicationColumns()) {
            return 0;
        }

        $pending = SchedulePublication::query()
            ->where('notifications_dispatched', false)
            ->whereNotNull('scheduled_dispatch_at')
            ->where('scheduled_dispatch_at', '<=', $nowApp)
            ->orderBy('id')
            ->get();

        if ($pending->isEmpty()) {
            return 0;
        }

        $dispatchedGroups = 0;
        $grouped = $pending->groupBy(fn (SchedulePublication $p): string => $p->schedule_date->toDateString().'::'.($p->campus_id ?? 'ALL'));
        $calendarService = app(AcademicCalendarService::class);

        foreach ($grouped as $items) {
            /** @var SchedulePublication $latestItem */
            $latestItem = $items->last();
            $scheduleDate = $latestItem->schedule_date->toDateString();
            $campusId = $latestItem->campus_id;

            // Skip dispatching queued teacher alerts if the target date was subsequently locked as a full-day holiday.
            $holiday = $calendarService->activeDayOnDate($scheduleDate, $campusId);
            if ($holiday !== null && $holiday->blocksOperations()) {
                SchedulePublication::query()->whereIn('id', $items->pluck('id'))->update([
                    'notifications_dispatched' => true,
                    'notifications_dispatched_at' => now(),
                ]);

                continue;
            }

            // If already dispatched by an overlapping publication, log audit note before marking flushed
            $alreadyDone = $this->isInitialDispatchedFor($scheduleDate, $campusId);
            if ($alreadyDone) {
                SchedulePublication::query()->whereIn('id', $items->pluck('id'))->update([
                    'notifications_dispatched' => true,
                    'notifications_dispatched_at' => now(),
                ]);
                AuditTrail::query()->create([
                    'actor_user_id' => $latestItem->published_by,
                    'entity_type' => 'SchedulePublication',
                    'entity_id' => $latestItem->id,
                    'action' => 'QUEUED_PUBLISH_SKIPPED_ALREADY_DISPATCHED',
                    'new_values' => ['schedule_date' => $scheduleDate, 'campus_id' => $campusId, 'flushed_ids' => $items->pluck('id')->all()],
                    'reason' => 'Skipped redundant queued broadcast because scope was already dispatched.',
                    'created_at' => now(),
                ]);

                continue;
            }

            $dispatchJobs = $this->collectDispatchJobsForScope(
                scheduleDate: $scheduleDate,
                campusId: $campusId,
                stage: PublicationStage::SCHEDULED_RELEASE,
                dailyPublishTime: $dailyPublishTime,
                targetedFacultyIds: null,
                changeNotesByFaculty: [],
            );

            $actor = User::query()->find($latestItem->published_by);

            SchedulePublication::query()->whereIn('id', $items->pluck('id'))->update([
                'notifications_dispatched' => true,
                'notifications_dispatched_at' => now(),
            ]);
            $latestItem->update([
                'notified_teachers_count' => count($dispatchJobs),
            ]);

            foreach ($dispatchJobs as $job) {
                $this->notificationService->sendScheduleUpdatedAlert(
                    faculty: $job['faculty'],
                    scheduleDate: $scheduleDate,
                    stage: PublicationStage::SCHEDULED_RELEASE,
                    taskCount: $job['taskCount'],
                    totalMinutes: $job['totalMinutes'],
                    actor: $actor,
                    changes: $job['changes'],
                );
            }

            $dispatchedGroups++;
            $teachersNotified += count($dispatchJobs);
        }

        return $dispatchedGroups;
    }

    /**
     * @param  list<int>|null  $targetedFacultyIds
     * @param  array<int, list<string>>  $changeNotesByFaculty
     * @return list<array{faculty: Faculty, taskCount: int, totalMinutes: int, changes: list<array{field: string, old: string, new: string}>}>
     */
    private function collectDispatchJobsForScope(
        string $scheduleDate,
        ?int $campusId,
        PublicationStage $stage,
        string $dailyPublishTime,
        ?array $targetedFacultyIds,
        array $changeNotesByFaculty,
    ): array {
        $facultySummaryQuery = DateFilter::eq(
            FacultyDprTask::query()
                ->with(['campus:id,code', 'room:id,room_no'])
                ->where('status', ScheduleStatus::PUBLISHED->value)
                ->whereNotIn('task_type', ['LUNCH_BREAK', 'ROOM_BREAK'])
                ->orderBy('start_time'),
            'schedule_date',
            $scheduleDate,
        );

        if ($campusId !== null) {
            $facultySummaryQuery->where('campus_id', $campusId);
        }

        if ($targetedFacultyIds !== null) {
            $facultySummaryQuery->where(function ($fq) use ($targetedFacultyIds): void {
                $fq->whereIn('faculty_id', $targetedFacultyIds)
                    ->orWhereIn('substitute_faculty_id', $targetedFacultyIds);
                if (EffectiveSegmentResolver::hasSchema()) {
                    $fq->orWhereHas('activeSegments', fn ($sq) => $sq->whereIn('assigned_faculty_id', $targetedFacultyIds));
                }
            });
        }

        $allScopedTasks = $facultySummaryQuery->get();
        EffectiveSegmentResolver::preloadActiveSegments($allScopedTasks);
        $hasShiftSchema = EffectiveSegmentResolver::hasSchema();
        $targetedLookup = $targetedFacultyIds !== null ? array_flip($targetedFacultyIds) : null;

        $tasksByFaculty = collect();
        foreach ($allScopedTasks as $taskItem) {
            $itemFacIds = [];
            if ((bool) ($taskItem->has_mid_lecture_shift ?? false) && $hasShiftSchema) {
                foreach (EffectiveSegmentResolver::activeSegmentsForTask($taskItem) as $seg) {
                    if ($seg['assigned_faculty_id'] !== null && ! in_array($seg['segment_kind'], [
                        \App\Models\FacultyDprTaskSegment::KIND_SELF_STUDY_REMAINDER,
                        \App\Models\FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER,
                    ], true)) {
                        $itemFacIds[(int) $seg['assigned_faculty_id']] = true;
                    }
                }
            } else {
                if ($taskItem->faculty_id !== null) {
                    $itemFacIds[(int) $taskItem->faculty_id] = true;
                }
                if ($taskItem->substitute_faculty_id !== null) {
                    $itemFacIds[(int) $taskItem->substitute_faculty_id] = true;
                }
            }
            foreach (array_keys($itemFacIds) as $itemFid) {
                if ($targetedLookup !== null && ! isset($targetedLookup[$itemFid])) {
                    continue;
                }
                $bucket = $tasksByFaculty->get($itemFid, collect());
                $bucket->push($taskItem);
                $tasksByFaculty->put($itemFid, $bucket);
            }
        }
        $facultyIds = $tasksByFaculty->keys()->all();

        $faculties = Faculty::query()
            ->with('user.pushSubscriptions')
            ->whereIn('id', $facultyIds)
            ->get()
            ->keyBy('id');

        $stageLabel = match ($stage) {
            PublicationStage::TARGET_5PM => 'Scheduled Wing Publish',
            PublicationStage::FINAL_10PM => 'Updated Schedule Publish',
            PublicationStage::MORNING_EMERGENCY => 'Urgent Schedule Update',
            PublicationStage::SCHEDULED_RELEASE => "Scheduled Daily Release ({$dailyPublishTime} IST)",
            PublicationStage::MANUAL_UPDATE => 'Schedule Edit Alert',
            PublicationStage::DRAFT => 'Draft Update',
        };

        $dispatchJobs = [];
        foreach ($tasksByFaculty as $facId => $tasks) {
            $faculty = $faculties->get($facId);
            if ($faculty === null) {
                continue;
            }

            $totalMins = EffectiveSegmentResolver::scheduledMinutesForTasks($tasks, (int) $facId);
            $durationText = DurationFormatter::formatMinutes($totalMins);
            $clashCount = $tasks->filter(fn ($t): bool => $t->has_fac_clash || $t->has_room_clash || (bool) $t->has_batch_clash)->count();

            $dateObj = Carbon::canBeCreatedFromFormat($scheduleDate, 'Y-m-d')
                ? Carbon::createFromFormat('Y-m-d', $scheduleDate, 'Asia/Kolkata')
                : null;
            $dayTag = $dateObj ? "Day {$dateObj->dayOfWeekIso} ({$dateObj->format('D')})" : $scheduleDate;
            $isNextDayFinal = $scheduleDate === now('Asia/Kolkata')->addDay()->toDateString();

            $slotPreviewLines = [];
            foreach ($tasks->take(6) as $st) {
                $tRange = substr((string) $st->start_time, 0, 5).'–'.substr((string) $st->end_time, 0, 5);
                $tLabel = \App\Models\TaskTypeOption::labelFor($st->task_type);
                $loc = collect([$st->campus?->code, $st->room?->room_no])->filter()->implode(' ');
                $dNum = WeeklySlotFrequencyService::formatDayRuleAsNumbers($st->day_rule, $scheduleDate);
                $slotPreviewLines[] = trim("{$tRange} · {$tLabel}".($loc !== '' ? " · {$loc}" : '')." · Day {$dNum}");
            }
            if ($tasks->count() > 6) {
                $slotPreviewLines[] = '+'.($tasks->count() - 6).' more';
            }

            $changes = [
                ['field' => 'Release', 'old' => 'Previous / Draft', 'new' => $isNextDayFinal ? "Next Day Final Plan ({$dayTag})" : $stageLabel],
                ['field' => 'Day (1–7)', 'old' => '—', 'new' => $dayTag],
                ['field' => 'Total Schedule', 'old' => '—', 'new' => "{$tasks->count()} tasks ({$durationText})"],
            ];
            if ($slotPreviewLines !== []) {
                $changes[] = [
                    'field' => 'Plan (Time | Task | Room | Day)',
                    'old' => '—',
                    'new' => implode(' ; ', $slotPreviewLines),
                ];
            }
            $changes[] = [
                'field' => 'Teacher Note',
                'old' => '—',
                'new' => TeacherReportPdfService::SCHEDULE_CHANGE_NOTE,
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
        }

        return $dispatchJobs;
    }

    private function recordComplianceLog(
        string $scheduleDate,
        ?int $campusId,
        string $cutoffTime,
        string $eventType,
        ?int $actorUserId,
        string $details,
        ?string $submissionStatus = null,
        ?int $varianceMinutes = null,
        ?Carbon $targetDeadlineAt = null,
        ?string $submittedAtIst = null,
    ): void {
        if (! Schema::hasTable('scheduler_compliance_logs')) {
            return;
        }

        $hasExtended = Schema::hasColumn('scheduler_compliance_logs', 'submission_status');
        $campusIds = $campusId !== null
            ? [$campusId]
            : Campus::query()->where('is_active', true)->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        $now = now();
        foreach ($campusIds as $cid) {
            if ($eventType === 'MISSED_CUTOFF') {
                $exists = DateFilter::eq(
                    SchedulerComplianceLog::query()
                        ->where('campus_id', $cid)
                        ->where('event_type', 'MISSED_CUTOFF'),
                    'schedule_date',
                    $scheduleDate,
                )->exists();
                if ($exists) {
                    continue;
                }
            }

            $attrs = [
                'campus_id' => $cid,
                'schedule_date' => $scheduleDate,
                'cutoff_time' => substr($cutoffTime, 0, 5),
                'event_type' => $eventType,
                'actor_user_id' => $actorUserId,
                'details' => $details,
                'occurred_at' => $now,
            ];
            if ($hasExtended) {
                $attrs['submission_status'] = $submissionStatus;
                $attrs['variance_minutes'] = $varianceMinutes;
                $attrs['target_deadline_at'] = $targetDeadlineAt;
                $attrs['submitted_at_ist'] = $submittedAtIst;
            }
            SchedulerComplianceLog::query()->create($attrs);
        }
    }

    private function hasExtendedPublicationColumns(): bool
    {
        return Schema::hasTable('schedule_publications')
            && Schema::hasColumn('schedule_publications', 'notifications_dispatched');
    }

    /**
     * Find any active room-occupying OCS slots missing a room assignment on the given date/wing.
     *
     * @return list<string>
     */
    private function slotsMissingRequiredRoom(string $scheduleDate, ?int $campusId = null): array
    {
        $slots = DateFilter::eq(
            OcsSlot::query()
                ->with(['faculty:id,faculty_code', 'campus:id,code'])
                ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                ->whereNull('room_id')
                ->when($campusId !== null, fn ($q) => $q->where('campus_id', $campusId)),
            'schedule_date',
            $scheduleDate,
        )->orderBy('start_time')->get(['id', 'campus_id', 'faculty_id', 'task_type', 'start_time', 'end_time', 'batch_display']);

        $missing = [];
        foreach ($slots as $slot) {
            if (! TaskTypeOption::occupiesRoomFor($slot->task_type)) {
                continue;
            }
            $time = substr((string) $slot->start_time, 0, 5).'–'.substr((string) $slot->end_time, 0, 5);
            $who = $slot->faculty?->faculty_code ?: ($slot->batch_display ?: TaskTypeOption::labelFor($slot->task_type));
            $wing = $slot->campus?->code ?: '';
            $missing[] = trim("{$wing} {$time} ({$who})");
        }

        return $missing;
    }
}
