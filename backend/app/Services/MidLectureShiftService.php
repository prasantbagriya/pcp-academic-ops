<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Models\AuditTrail;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\FacultyDprTaskSegment;
use App\Models\FacultyLeave;
use App\Models\SlotShiftEvent;
use App\Models\User;
use App\Support\DateFilter;
use App\Support\RoomFloorResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Post-start / mid-lecture teacher shift & swap engine with mandatory overlap
 * displacement resolution, live exact minute calculation, and immutable audit history.
 */
final class MidLectureShiftService
{
    private const MAX_CHAIN_DEPTH = 4;

    private const NON_TEACHING_TYPES = ['LUNCH_BREAK', 'ROOM_BREAK', 'SELF_REPORTING'];

    public function __construct(
        private readonly ClashDetectionService $clashService,
        private readonly LeaveAndCoverageService $leaveService,
        private readonly DualNotificationService $notificationService,
    ) {}

    public function canManageTaskShift(User $actor, FacultyDprTask $task): bool
    {
        if ($actor->isSuperAdmin() || $actor->role === UserRole::ADMIN_HEAD) {
            return true;
        }
        if (! $actor->isAcademicHead()) {
            return false;
        }
        $wingIds = $actor->wingRestrictedCampusIds();

        return $wingIds !== null && in_array((int) $task->campus_id, $wingIds, true);
    }

    public static function canActorShiftTeachers(User $actor): bool
    {
        return $actor->isSuperAdmin() || $actor->role === UserRole::ADMIN_HEAD || $actor->isAcademicHead();
    }

    /**
     * List teachers sorted FREE first, then BUSY (with exact overlapping slots), then ON_LEAVE.
     *
     * @return list<array<string, mixed>>
     */
    public function availableTeachers(
        string $date,
        string $startTime,
        string $endTime,
        int $campusId,
        ?int $excludeTaskId,
        User $actor,
    ): array {
        $startMin = EffectiveSegmentResolver::toMinutes($startTime);
        $endMin = EffectiveSegmentResolver::toMinutes($endTime);
        $wingRestrictIds = $actor->wingRestrictedCampusIds();

        $facultyList = Faculty::query()
            ->with(['user:id,is_active', 'homeCampus:id,code', 'campusAssignments:id,faculty_id,campus_id'])
            ->where(function ($q): void {
                $q->whereDoesntHave('user')
                    ->orWhereHas('user', fn ($uq) => $uq->where('is_active', true));
            })
            ->orderBy('name')
            ->get()
            ->filter(static fn (Faculty $f): bool => $f->isVisibleInCampus($campusId))
            ->values();

        $dayTasks = $this->loadDayActiveTasks($date);
        $leaveMap = $this->leaveService->activeLeavesMapForDate($date);

        $busyByFaculty = [];
        foreach ($dayTasks as $t) {
            if ($excludeTaskId !== null && (int) $t->id === $excludeTaskId) {
                continue;
            }
            if (in_array(strtoupper((string) $t->task_type), self::NON_TEACHING_TYPES, true)) {
                continue;
            }
            foreach (EffectiveSegmentResolver::activeSegmentsForTask($t) as $seg) {
                $fid = $seg['assigned_faculty_id'];
                if ($fid === null || in_array($seg['segment_kind'], [
                    FacultyDprTaskSegment::KIND_SELF_STUDY_REMAINDER,
                    FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER,
                ], true)) {
                    continue;
                }
                $ov = max(0, min($seg['end_min'], $endMin) - max($seg['start_min'], $startMin));
                if ($ov <= 0) {
                    continue;
                }
                $isCrossWing = $wingRestrictIds !== null && ! in_array((int) $t->campus_id, $wingRestrictIds, true);
                $busyByFaculty[$fid][] = [
                    'dpr_task_id' => (int) $t->id,
                    'start_time' => EffectiveSegmentResolver::toHm($seg['start_time']),
                    'end_time' => EffectiveSegmentResolver::toHm($seg['end_time']),
                    'overlap_minutes' => $ov,
                    'campus_code' => $isCrossWing ? 'OTHER_WING' : ($t->campus?->code ?? '—'),
                    'building_code' => $isCrossWing ? null : ($t->building?->code ?? null),
                    'room_no' => $isCrossWing ? null : ($t->room?->room_no ?? null),
                    'batch_display' => $isCrossWing ? 'Class in another wing' : ($t->batch_display ?: 'Duty'),
                    'subject' => $isCrossWing ? null : $t->subject,
                    'task_type' => (string) $t->task_type,
                    'is_cross_wing' => $isCrossWing,
                ];
            }
        }

        $rows = [];
        foreach ($facultyList as $f) {
            $fid = (int) $f->id;
            $leave = $this->leaveService->matchLeaveFromMap($leaveMap, $fid, null, $date, EffectiveSegmentResolver::toHis($startMin), EffectiveSegmentResolver::toHis($endMin));
            $overlaps = $busyByFaculty[$fid] ?? [];
            $status = $leave !== null ? 'ON_LEAVE' : ($overlaps !== [] ? 'BUSY' : 'FREE');
            $rows[] = [
                'id' => $fid,
                'faculty_code' => $f->faculty_code,
                'name' => $f->name,
                'subject' => $f->subject,
                'home_campus_code' => $f->homeCampus?->code,
                'availability' => $status,
                'leave_label' => $leave ? "{$leave->leave_type} ({$leave->scopeLabel()})" : null,
                'overlapping_tasks' => $overlaps,
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            $rank = ['FREE' => 0, 'BUSY' => 1, 'ON_LEAVE' => 2];
            $cmp = ($rank[$a['availability']] ?? 9) <=> ($rank[$b['availability']] ?? 9);

            return $cmp !== 0 ? $cmp : strcmp((string) $a['name'], (string) $b['name']);
        });

        return $rows;
    }

    /**
     * Zero-write dry-run: computes exact segment splits, required overlap displacements,
     * validation errors, DSP warnings, and live per-teacher duty/credit minute changes.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function preview(array $input, User $actor): array
    {
        $primaryTaskId = (int) ($input['primary_dpr_task_id'] ?? 0);
        /** @var FacultyDprTask|null $primaryTask */
        $primaryTask = FacultyDprTask::query()
            ->with(['faculty', 'substituteFaculty', 'campus:id,code', 'creditCampus:id,code', 'building:id,code,campus_id', 'room:id,room_no,floor_label,building_id,campus_id', 'monitoringLog.substituteFaculty'])
            ->find($primaryTaskId);

        if ($primaryTask === null) {
            return $this->blockedPreview('Selected slot could not be found.');
        }

        if (! $this->canManageTaskShift($actor, $primaryTask)) {
            return $this->blockedPreview('Forbidden: you do not have permission to shift teachers on this slot.', 403);
        }

        $dateStr = $primaryTask->schedule_date->toDateString();
        $nowIst = now('Asia/Kolkata');
        $todayIst = $nowIst->toDateString();
        $nowMin = EffectiveSegmentResolver::toMinutes($nowIst->format('H:i'));
        $isSuperAdmin = $actor->isSuperAdmin();

        if ($primaryTask->status === ScheduleStatus::CANCELLED) {
            return $this->blockedPreview('Cannot shift a cancelled slot.');
        }
        if (in_array(strtoupper((string) $primaryTask->task_type), self::NON_TEACHING_TYPES, true)) {
            return $this->blockedPreview('Break / Self-Reporting slots cannot use Mid-Lecture Teacher Shift.');
        }
        $primaryStartMin = EffectiveSegmentResolver::toMinutes((string) $primaryTask->start_time);
        $primaryEndMin = EffectiveSegmentResolver::toMinutes((string) $primaryTask->end_time);
        if ($dateStr < $todayIst) {
            return $this->blockedPreview('Shift allowed only while the class is running. Past ended classes cannot be shifted.');
        }
        if ($dateStr > $todayIst) {
            return $this->blockedPreview('Shift allowed only while the class is running. Use Edit or Pre-Class Substitute before the class starts.');
        }
        if ($nowMin < $primaryStartMin) {
            return $this->blockedPreview(sprintf(
                'Shift allowed only while the class is running. This class starts at %s IST — use Edit or Pre-Class Substitute before start.',
                EffectiveSegmentResolver::toHm((string) $primaryTask->start_time),
            ));
        }
        if ($nowMin >= $primaryEndMin) {
            return $this->blockedPreview(sprintf(
                'Shift allowed only while the class is running. This class ended at %s IST.',
                EffectiveSegmentResolver::toHm((string) $primaryTask->end_time),
            ));
        }
        $holiday = app(AcademicCalendarService::class)->activeDayOnDate($dateStr, (int) $primaryTask->campus_id);
        if ($holiday !== null && $holiday->blocksOperations() && ! $isSuperAdmin) {
            return $this->blockedPreview("{$dateStr} is marked as {$holiday->day_type} ({$holiday->title}). Shifting is paused on holidays.");
        }

        $rawEff = trim((string) ($input['effective_time'] ?? ''));
        $effMin = preg_match('/^\d{2}:\d{2}/', $rawEff) === 1
            ? EffectiveSegmentResolver::toMinutes($rawEff)
            : max($primaryStartMin, min($primaryEndMin - 1, EffectiveSegmentResolver::toMinutes(now('Asia/Kolkata')->format('H:i'))));

        $blockingErrors = [];
        $warnings = [];
        if ($effMin < $primaryStartMin || $effMin >= $primaryEndMin) {
            $blockingErrors[] = sprintf(
                'Effective shift time must be between %s and %s (before slot ends).',
                EffectiveSegmentResolver::toHm((string) $primaryTask->start_time),
                EffectiveSegmentResolver::toHis($primaryEndMin - 1),
            );
        }

        $dayTasks = $this->loadDayActiveTasks($dateStr);
        $leaveMap = $this->leaveService->activeLeavesMapForDate($dateStr);
        $facultyCache = Faculty::query()
            ->with(['user:id,is_active', 'homeCampus:id,code', 'campusAssignments:id,faculty_id,campus_id'])
            ->get()
            ->keyBy('id');

        $tasksById = $dayTasks->keyBy('id');
        if (! $tasksById->has($primaryTask->id)) {
            $tasksById->put($primaryTask->id, $primaryTask);
            $dayTasks->push($primaryTask);
        }

        // Snapshot current active segments per task (virtual when unshifted)
        $workingSegments = [];
        $originalSegments = [];
        foreach ($dayTasks as $t) {
            $segs = EffectiveSegmentResolver::activeSegmentsForTask($t);
            $workingSegments[(int) $t->id] = $segs;
            $originalSegments[(int) $t->id] = $segs;
        }

        // Determine outgoing teacher at $effMin on primary task
        $outgoingFacId = $this->ownerFacultyAtMinute($workingSegments[$primaryTask->id], $effMin);
        if ($outgoingFacId === null) {
            $blockingErrors[] = 'No active teacher is assigned to this slot at the selected shift time.';
        }

        $incomingFacId = isset($input['incoming_faculty_id']) && (int) $input['incoming_faculty_id'] > 0
            ? (int) $input['incoming_faculty_id']
            : null;
        /** @var Faculty|null $incomingFac */
        $incomingFac = $incomingFacId !== null ? $facultyCache->get($incomingFacId) : null;
        /** @var Faculty|null $outgoingFac */
        $outgoingFac = $outgoingFacId !== null ? $facultyCache->get($outgoingFacId) : null;

        if ($incomingFac === null) {
            $blockingErrors[] = 'Select an incoming teacher to shift into this slot.';
        } elseif ($outgoingFacId !== null && $incomingFac->id === $outgoingFacId) {
            $blockingErrors[] = 'Incoming teacher must be different from the currently assigned teacher at this time.';
        } elseif ($incomingFac->user !== null && ! $incomingFac->user->is_active) {
            $blockingErrors[] = "Selected teacher {$incomingFac->faculty_code} is deactivated.";
        } elseif (! $incomingFac->isVisibleInCampus((int) $primaryTask->campus_id)) {
            $blockingErrors[] = "Teacher {$incomingFac->faculty_code} is scoped outside {$primaryTask->campus?->code}.";
        } else {
            $inLeave = $this->leaveService->matchLeaveFromMap(
                $leaveMap,
                $incomingFac->id,
                null,
                $dateStr,
                EffectiveSegmentResolver::toHis($effMin),
                EffectiveSegmentResolver::toHis($primaryEndMin),
            );
            if ($inLeave !== null) {
                $blockingErrors[] = "Teacher {$incomingFac->faculty_code} is on approved leave ({$inLeave->leave_type} · {$inLeave->scopeLabel()}) during this shift window.";
            }
        }

        $reasonCode = strtoupper(trim((string) ($input['reason_code'] ?? 'ADMIN_REASSIGNMENT')));
        if (! in_array($reasonCode, SlotShiftEvent::REASON_CODES, true)) {
            $reasonCode = 'ADMIN_REASSIGNMENT';
        }
        $reasonNote = trim((string) ($input['reason_note'] ?? ''));

        $outgoingDisposition = strtoupper(trim((string) ($input['outgoing_disposition'] ?? 'RELEASED_FREE')));
        if (! in_array($outgoingDisposition, FacultyDprTaskSegment::DISPOSITIONS, true)) {
            $outgoingDisposition = 'RELEASED_FREE';
        }
        $outgoingTargetTaskId = isset($input['outgoing_target_dpr_task_id']) && (int) $input['outgoing_target_dpr_task_id'] > 0
            ? (int) $input['outgoing_target_dpr_task_id']
            : null;
        $outgoingNote = trim((string) ($input['outgoing_note'] ?? ''));

        $displacementsInput = [];
        foreach (($input['displacements'] ?? []) as $dItem) {
            if (is_array($dItem) && ! empty($dItem['dpr_task_id'])) {
                $displacementsInput[(int) $dItem['dpr_task_id']] = $dItem;
            }
        }

        $modifiedTaskIds = [];
        $unresolvedOverlaps = [];
        $plannedTaskMeta = [];
        $plannedExtensions = [];
        $swappedOutgoingIntoTaskId = null;

        // Track BFS queue of assignments to resolve cascading overlaps: [taskId, fromMin, toMin, assignedFacId, outgoingFacId, kind, sourceTaskId, depth]
        if ($blockingErrors === [] && $incomingFac !== null && $outgoingFacId !== null) {
            $primarySubjectMismatch = $this->isSubjectMismatch($primaryTask->subject, $incomingFac->subject);
            if ($primarySubjectMismatch) {
                $warnings[] = "Subject mismatch: {$incomingFac->faculty_code} ({$incomingFac->subject}) is shifting into {$primaryTask->subject}. Duty time will be credited, and DSP completion should be held/deferred.";
            }

            $this->applyIntervalReplacement(
                $workingSegments[$primaryTask->id],
                $effMin,
                $primaryEndMin,
                $incomingFac->id,
                $incomingFac->faculty_code,
                $incomingFac->name,
                $primaryTask,
                FacultyDprTaskSegment::KIND_SHIFTED_IN,
                $outgoingDisposition,
                $outgoingTargetTaskId,
                null,
                $reasonNote !== '' ? $reasonNote : $reasonCode,
                $primarySubjectMismatch,
            );
            $modifiedTaskIds[$primaryTask->id] = true;
            $plannedTaskMeta[$primaryTask->id] = [
                'role' => 'PRIMARY_SHIFT',
                'shift_start_min' => $effMin,
                'shift_end_min' => $primaryEndMin,
            ];

            $queue = [[
                'faculty_id' => $incomingFac->id,
                'window_start' => $effMin,
                'window_end' => $primaryEndMin,
                'exclude_task_id' => $primaryTask->id,
                'source_task_id' => $primaryTask->id,
                'depth' => 1,
                'trigger_label' => "{$incomingFac->faculty_code} shifted to ".($primaryTask->room?->room_no ?: $primaryTask->batch_display ?: 'Slot'),
            ]];

            $processedEdge = [];
            while ($queue !== []) {
                $job = array_shift($queue);
                if ($job['depth'] > self::MAX_CHAIN_DEPTH) {
                    $blockingErrors[] = 'Displacement chain exceeded max depth (4). Choose a free teacher, Self-Study, or Cancel Remainder.';
                    break;
                }

                $overlaps = $this->findOverlappingSegmentsForFaculty(
                    $workingSegments,
                    $tasksById,
                    (int) $job['faculty_id'],
                    (int) $job['window_start'],
                    (int) $job['window_end'],
                    (int) $job['exclude_task_id'],
                );

                foreach ($overlaps as $ov) {
                    $ovTaskId = (int) $ov['dpr_task_id'];
                    /** @var FacultyDprTask $ovTask */
                    $ovTask = $tasksById->get($ovTaskId);
                    $edgeKey = "{$ovTaskId}|{$job['faculty_id']}|{$ov['overlap_start']}|{$ov['overlap_end']}";
                    if (isset($processedEdge[$edgeKey])) {
                        continue;
                    }
                    $processedEdge[$edgeKey] = true;

                    $wingRestrictIds = $actor->wingRestrictedCampusIds();
                    $isCrossWing = $wingRestrictIds !== null && ! in_array((int) $ovTask->campus_id, $wingRestrictIds, true);
                    $dChoice = $displacementsInput[$ovTaskId] ?? null;

                    $ovTaskEndMin = EffectiveSegmentResolver::toMinutes((string) $ovTask->end_time);
                    $handoffMode = strtoupper(trim((string) ($dChoice['handoff_mode'] ?? 'FULL_REMAINDER')));
                    if (! in_array($handoffMode, ['FULL_REMAINDER', 'OVERLAP_ONLY'], true)) {
                        $handoffMode = 'FULL_REMAINDER';
                    }
                    $displaceStart = (int) $ov['overlap_start'];
                    $displaceEnd = $handoffMode === 'OVERLAP_ONLY' ? (int) $ov['overlap_end'] : $ovTaskEndMin;
                    $defaultExtStartMin = $ovTaskEndMin;
                    $defaultExtEndMin = min(1439, $ovTaskEndMin + max(0, $displaceEnd - $displaceStart));

                    // Show same-room co-teachers for shared DC / SMDP duties so AH knows room stays covered.
                    $coTeachers = [];
                    if (! $isCrossWing && in_array(strtoupper((string) $ovTask->task_type), ['DOUBT_CLEARING', 'SMDP'], true) && $ovTask->room_id !== null) {
                        $seenCo = [];
                        foreach ($tasksById as $candTask) {
                            if ((int) $candTask->id === $ovTaskId || (int) $candTask->room_id !== (int) $ovTask->room_id) {
                                continue;
                            }
                            if (strtoupper((string) $candTask->task_type) !== strtoupper((string) $ovTask->task_type)) {
                                continue;
                            }
                            foreach ($workingSegments[$candTask->id] ?? [] as $cSeg) {
                                $cfid = $cSeg['assigned_faculty_id'];
                                if ($cfid === null || $cfid === (int) $job['faculty_id'] || isset($seenCo[$cfid])) {
                                    continue;
                                }
                                if (max(0, min($cSeg['end_min'], $displaceEnd) - max($cSeg['start_min'], $displaceStart)) > 0) {
                                    $seenCo[$cfid] = true;
                                    $coTeachers[] = [
                                        'faculty_id' => $cfid,
                                        'faculty_code' => $cSeg['assigned_faculty_code'],
                                        'name' => $cSeg['assigned_faculty_name'],
                                    ];
                                }
                            }
                        }
                    }

                    $ovInfo = [
                        'dpr_task_id' => $ovTaskId,
                        'depth' => $job['depth'],
                        'displaced_faculty_id' => (int) $job['faculty_id'],
                        'displaced_faculty_code' => $facultyCache->get((int) $job['faculty_id'])?->faculty_code,
                        'displaced_faculty_name' => $facultyCache->get((int) $job['faculty_id'])?->name,
                        'campus_code' => $isCrossWing ? 'OTHER_WING' : ($ovTask->campus?->code ?? '—'),
                        'building_code' => $isCrossWing ? null : ($ovTask->building?->code ?? null),
                        'room_no' => $isCrossWing ? null : ($ovTask->room?->room_no ?? null),
                        'batch_display' => $isCrossWing ? 'Class in another wing' : ($ovTask->batch_display ?: 'Duty'),
                        'subject' => $isCrossWing ? null : $ovTask->subject,
                        'task_type' => (string) $ovTask->task_type,
                        'slot_start_time' => EffectiveSegmentResolver::toHm((string) $ovTask->start_time),
                        'slot_end_time' => EffectiveSegmentResolver::toHm((string) $ovTask->end_time),
                        'overlap_start_time' => EffectiveSegmentResolver::toHm(EffectiveSegmentResolver::toHis($ov['overlap_start'])),
                        'overlap_end_time' => EffectiveSegmentResolver::toHm(EffectiveSegmentResolver::toHis($ov['overlap_end'])),
                        'handoff_mode' => $handoffMode,
                        'displace_start_time' => EffectiveSegmentResolver::toHm(EffectiveSegmentResolver::toHis($displaceStart)),
                        'displace_end_time' => EffectiveSegmentResolver::toHm(EffectiveSegmentResolver::toHis($displaceEnd)),
                        'displace_minutes' => max(0, $displaceEnd - $displaceStart),
                        'can_offer_return' => $ovTaskEndMin > (int) $ov['overlap_end'],
                        'is_cross_wing' => $isCrossWing,
                        'default_extend_start_time' => EffectiveSegmentResolver::toHm(EffectiveSegmentResolver::toHis($defaultExtStartMin)),
                        'default_extend_end_time' => EffectiveSegmentResolver::toHm(EffectiveSegmentResolver::toHis($defaultExtEndMin)),
                        'co_teachers' => $coTeachers,
                        'trigger_label' => $job['trigger_label'],
                        'resolution' => $dChoice['resolution'] ?? null,
                        'replacement_faculty_id' => isset($dChoice['replacement_faculty_id']) ? (int) $dChoice['replacement_faculty_id'] : null,
                        'target_dpr_task_id' => isset($dChoice['target_dpr_task_id']) ? (int) $dChoice['target_dpr_task_id'] : null,
                        'extend_start_time' => trim((string) ($dChoice['extend_start_time'] ?? '')),
                        'extend_end_time' => trim((string) ($dChoice['extend_end_time'] ?? '')),
                        'note' => trim((string) ($dChoice['note'] ?? '')),
                    ];

                    $unresolvedOverlaps[] = $ovInfo;

                    if ($dChoice === null || empty($dChoice['resolution'])) {
                        continue;
                    }

                    $resolution = strtoupper(trim((string) $dChoice['resolution']));
                    $dNote = trim((string) ($dChoice['note'] ?? ''));

                    if ($resolution === 'SWAP_WITH_OUTGOING') {
                        if ($outgoingFac === null) {
                            $blockingErrors[] = "Cannot 2-way swap slot #{$ovTaskId} because outgoing teacher is missing.";
                            continue;
                        }
                        if (! $outgoingFac->isVisibleInCampus((int) $ovTask->campus_id)) {
                            $blockingErrors[] = "Outgoing teacher {$outgoingFac->faculty_code} is not shared with {$ovTask->campus?->code} for 2-way swap.";
                            continue;
                        }
                        $outLeave = $this->leaveService->matchLeaveFromMap(
                            $leaveMap,
                            $outgoingFac->id,
                            null,
                            $dateStr,
                            EffectiveSegmentResolver::toHis($displaceStart),
                            EffectiveSegmentResolver::toHis($displaceEnd),
                        );
                        if ($outLeave !== null) {
                            $blockingErrors[] = "Outgoing teacher {$outgoingFac->faculty_code} is on approved leave ({$outLeave->leave_type}) during displaced slot {$ovInfo['displace_start_time']}–{$ovInfo['displace_end_time']}.";
                            continue;
                        }
                        $swapMismatch = $this->isSubjectMismatch($ovTask->subject, $outgoingFac->subject);
                        if ($swapMismatch) {
                            $warnings[] = "Subject mismatch on 2-way swap: {$outgoingFac->faculty_code} ({$outgoingFac->subject}) covering {$ovTask->subject} in {$ovInfo['batch_display']}.";
                        }
                        $this->applyIntervalReplacement(
                            $workingSegments[$ovTaskId],
                            $displaceStart,
                            $displaceEnd,
                            $outgoingFac->id,
                            $outgoingFac->faculty_code,
                            $outgoingFac->name,
                            $ovTask,
                            FacultyDprTaskSegment::KIND_SWAPPED_IN,
                            'SHIFTED_TO_TASK',
                            $job['source_task_id'],
                            $job['source_task_id'],
                            $dNote !== '' ? $dNote : "2-way swap with {$primaryTask->batch_display}",
                            $swapMismatch,
                        );
                        $modifiedTaskIds[$ovTaskId] = true;
                        $swappedOutgoingIntoTaskId = $ovTaskId;
                        $plannedTaskMeta[$ovTaskId] = ['role' => 'TWO_WAY_SWAP', 'resolution' => $resolution];

                        $queue[] = [
                            'faculty_id' => $outgoingFac->id,
                            'window_start' => $displaceStart,
                            'window_end' => $displaceEnd,
                            'exclude_task_id' => $ovTaskId,
                            'source_task_id' => $ovTaskId,
                            'depth' => $job['depth'] + 1,
                            'trigger_label' => "{$outgoingFac->faculty_code} swapped into {$ovInfo['batch_display']}",
                        ];
                    } elseif ($resolution === 'ASSIGN_TEACHER') {
                        $repId = (int) ($dChoice['replacement_faculty_id'] ?? 0);
                        /** @var Faculty|null $repFac */
                        $repFac = $repId > 0 ? $facultyCache->get($repId) : null;
                        if ($repFac === null) {
                            $blockingErrors[] = "Select a replacement teacher for overlapping slot {$ovInfo['batch_display']} ({$ovInfo['displace_start_time']}–{$ovInfo['displace_end_time']}).";
                            continue;
                        }
                        if ($repFac->id === (int) $job['faculty_id']) {
                            $blockingErrors[] = "Replacement teacher for {$ovInfo['batch_display']} cannot be the displaced teacher ({$repFac->faculty_code}).";
                            continue;
                        }
                        if ($repFac->user !== null && ! $repFac->user->is_active) {
                            $blockingErrors[] = "Replacement teacher {$repFac->faculty_code} is deactivated.";
                            continue;
                        }
                        if (! $repFac->isVisibleInCampus((int) $ovTask->campus_id)) {
                            $blockingErrors[] = "Replacement teacher {$repFac->faculty_code} is not shared with {$ovTask->campus?->code}.";
                            continue;
                        }
                        $repLeave = $this->leaveService->matchLeaveFromMap(
                            $leaveMap,
                            $repFac->id,
                            null,
                            $dateStr,
                            EffectiveSegmentResolver::toHis($displaceStart),
                            EffectiveSegmentResolver::toHis($displaceEnd),
                        );
                        if ($repLeave !== null) {
                            $blockingErrors[] = "Replacement teacher {$repFac->faculty_code} is on approved leave ({$repLeave->leave_type}) during {$ovInfo['displace_start_time']}–{$ovInfo['displace_end_time']}.";
                            continue;
                        }
                        $repMismatch = $this->isSubjectMismatch($ovTask->subject, $repFac->subject);
                        if ($repMismatch) {
                            $warnings[] = "Subject mismatch: {$repFac->faculty_code} ({$repFac->subject}) covering {$ovTask->subject} in {$ovInfo['batch_display']}.";
                        }
                        $this->applyIntervalReplacement(
                            $workingSegments[$ovTaskId],
                            $displaceStart,
                            $displaceEnd,
                            $repFac->id,
                            $repFac->faculty_code,
                            $repFac->name,
                            $ovTask,
                            FacultyDprTaskSegment::KIND_COVERED_DISPLACED,
                            'SHIFTED_TO_TASK',
                            $job['source_task_id'],
                            $job['source_task_id'],
                            $dNote !== '' ? $dNote : "Covering displaced slot for {$ovInfo['displaced_faculty_code']}",
                            $repMismatch,
                        );
                        $modifiedTaskIds[$ovTaskId] = true;
                        $plannedTaskMeta[$ovTaskId] = ['role' => 'COVERED_DISPLACED', 'resolution' => $resolution];

                        $queue[] = [
                            'faculty_id' => $repFac->id,
                            'window_start' => $displaceStart,
                            'window_end' => $displaceEnd,
                            'exclude_task_id' => $ovTaskId,
                            'source_task_id' => $ovTaskId,
                            'depth' => $job['depth'] + 1,
                            'trigger_label' => "{$repFac->faculty_code} assigned to {$ovInfo['batch_display']}",
                        ];
                    } elseif ($resolution === 'SELF_STUDY') {
                        $this->applyIntervalReplacement(
                            $workingSegments[$ovTaskId],
                            $displaceStart,
                            $displaceEnd,
                            null,
                            null,
                            null,
                            $ovTask,
                            FacultyDprTaskSegment::KIND_SELF_STUDY_REMAINDER,
                            'SHIFTED_TO_TASK',
                            $job['source_task_id'],
                            $job['source_task_id'],
                            $dNote !== '' ? $dNote : 'Converted to supervised Self-Study after teacher shift',
                            false,
                        );
                        $modifiedTaskIds[$ovTaskId] = true;
                        $plannedTaskMeta[$ovTaskId] = ['role' => 'SELF_STUDY', 'resolution' => $resolution];
                    } elseif ($resolution === 'CANCEL_REMAINDER') {
                        if ($dNote === '') {
                            $blockingErrors[] = "Provide a mandatory reason for cancelling remaining time on {$ovInfo['batch_display']}.";
                            continue;
                        }
                        $this->applyIntervalReplacement(
                            $workingSegments[$ovTaskId],
                            $displaceStart,
                            $displaceEnd,
                            null,
                            null,
                            null,
                            $ovTask,
                            FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER,
                            'CANCELLED',
                            $job['source_task_id'],
                            $job['source_task_id'],
                            $dNote,
                            false,
                        );
                        $modifiedTaskIds[$ovTaskId] = true;
                        $plannedTaskMeta[$ovTaskId] = ['role' => 'CANCELLED_REMAINDER', 'resolution' => $resolution];
                    } elseif ($resolution === 'MOVE_TO_SLOT') {
                        $targetSlotId = (int) ($dChoice['target_dpr_task_id'] ?? 0);
                        if ($targetSlotId <= 0 && $dNote === '') {
                            $blockingErrors[] = "Select the destination slot/room or add a note describing where {$ovInfo['batch_display']} was moved.";
                            continue;
                        }
                        $this->applyIntervalReplacement(
                            $workingSegments[$ovTaskId],
                            $displaceStart,
                            $displaceEnd,
                            null,
                            null,
                            null,
                            $ovTask,
                            FacultyDprTaskSegment::KIND_SELF_STUDY_REMAINDER,
                            'SHIFTED_TO_TASK',
                            $targetSlotId > 0 ? $targetSlotId : null,
                            $job['source_task_id'],
                            'Moved/Merged: '.($dNote !== '' ? $dNote : "Slot #{$targetSlotId}"),
                            false,
                        );
                        $modifiedTaskIds[$ovTaskId] = true;
                        $plannedTaskMeta[$ovTaskId] = ['role' => 'MOVED_OR_MERGED', 'resolution' => $resolution];
                    } elseif ($resolution === 'ADJUST_FORWARD') {
                        $extStartStr = trim((string) ($dChoice['extend_start_time'] ?? ''));
                        $extEndStr = trim((string) ($dChoice['extend_end_time'] ?? ''));
                        $extStartMin = $extStartStr !== '' ? EffectiveSegmentResolver::toMinutes($extStartStr) : $defaultExtStartMin;
                        $extEndMin = $extEndStr !== '' ? EffectiveSegmentResolver::toMinutes($extEndStr) : ($extStartMin + max(0, $displaceEnd - $displaceStart));
                        if ($extStartMin < $ovTaskEndMin || $extEndMin <= $extStartMin || $extEndMin > 1439) {
                            $blockingErrors[] = "Forward extension window for {$ovInfo['batch_display']} must start at or after {$ovInfo['slot_end_time']} and end before 23:59.";
                            continue;
                        }
                        $extConflicts = $this->findOverlappingSegmentsForFaculty(
                            $workingSegments,
                            $tasksById,
                            (int) $job['faculty_id'],
                            $extStartMin,
                            $extEndMin,
                            $ovTaskId,
                        );
                        if ($extConflicts !== []) {
                            $firstConf = $tasksById->get((int) $extConflicts[0]['dpr_task_id']);
                            $cLabel = $firstConf ? ($firstConf->batch_display ?: $firstConf->task_type).' ('.EffectiveSegmentResolver::toHm((string) $firstConf->start_time).'–'.EffectiveSegmentResolver::toHm((string) $firstConf->end_time).')' : 'another duty';
                            $extStartHm = EffectiveSegmentResolver::toHm(EffectiveSegmentResolver::toHis($extStartMin));
                            $extEndHm = EffectiveSegmentResolver::toHm(EffectiveSegmentResolver::toHis($extEndMin));
                            $blockingErrors[] = "{$ovInfo['displaced_faculty_code']} already has {$cLabel} during {$extStartHm}–{$extEndHm}. Pick a free forward window or choose Cancel Remainder.";
                            continue;
                        }
                        $extStartHm = EffectiveSegmentResolver::toHm(EffectiveSegmentResolver::toHis($extStartMin));
                        $extEndHm = EffectiveSegmentResolver::toHm(EffectiveSegmentResolver::toHis($extEndMin));
                        $extLeave = $this->leaveService->matchLeaveFromMap(
                            $leaveMap,
                            (int) $job['faculty_id'],
                            null,
                            $dateStr,
                            EffectiveSegmentResolver::toHis($extStartMin),
                            EffectiveSegmentResolver::toHis($extEndMin),
                        );
                        if ($extLeave !== null) {
                            $blockingErrors[] = "{$ovInfo['displaced_faculty_code']} is on approved leave ({$extLeave->leave_type}) during forward window {$extStartHm}–{$extEndHm}.";
                            continue;
                        }
                        $extSpaceClash = $this->clashService->detectForCandidate(
                            scheduleDate: $dateStr,
                            facultyId: null,
                            campusId: (int) $ovTask->campus_id,
                            buildingId: $ovTask->building_id !== null ? (int) $ovTask->building_id : null,
                            roomId: $ovTask->room_id !== null ? (int) $ovTask->room_id : null,
                            startTime: EffectiveSegmentResolver::toHis($extStartMin),
                            endTime: EffectiveSegmentResolver::toHis($extEndMin),
                            taskType: $ovTask->task_type,
                            ignoreDprTaskId: $ovTaskId,
                            batchId: $ovTask->batch_id !== null ? (int) $ovTask->batch_id : null,
                            batchDisplay: $ovTask->batch_display,
                        );
                        if (! empty($extSpaceClash['room_clashes'])) {
                            $rc = $extSpaceClash['room_clashes'][0];
                            $blockingErrors[] = "Room {$ovInfo['room_no']} is already occupied during {$extStartHm}–{$extEndHm} by ".($rc['faculty_code'] ?: 'another class')." ({$rc['start_time']}–{$rc['end_time']}). Pick a free forward window or another resolution.";
                            continue;
                        }
                        if (! empty($extSpaceClash['batch_clashes'])) {
                            $bc = $extSpaceClash['batch_clashes'][0];
                            $blockingErrors[] = "Batch {$ovInfo['batch_display']} already has ".($bc['faculty_code'] ?: 'another class')." during {$extStartHm}–{$extEndHm} ({$bc['start_time']}–{$bc['end_time']}). Pick a free forward window or another resolution.";
                            continue;
                        }
                        $this->applyIntervalReplacement(
                            $workingSegments[$ovTaskId],
                            $displaceStart,
                            $displaceEnd,
                            null,
                            null,
                            null,
                            $ovTask,
                            FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER,
                            'SHIFTED_TO_TASK',
                            null,
                            $job['source_task_id'],
                            "Adjusted forward to {$extStartHm}–{$extEndHm}".($dNote !== '' ? " · {$dNote}" : ''),
                            false,
                        );
                        $modifiedTaskIds[$ovTaskId] = true;
                        $plannedTaskMeta[$ovTaskId] = ['role' => 'ADJUSTED_FORWARD', 'resolution' => $resolution];

                        $plannedExtensions[] = [
                            'source_dpr_task_id' => $ovTaskId,
                            'faculty_id' => (int) $job['faculty_id'],
                            'faculty_code' => $ovInfo['displaced_faculty_code'],
                            'faculty_name' => $ovInfo['displaced_faculty_name'],
                            'campus_id' => (int) $ovTask->campus_id,
                            'campus_code' => $ovInfo['campus_code'],
                            'credit_campus_id' => (int) ($ovTask->credit_campus_id ?? $ovTask->campus_id),
                            'building_id' => $ovTask->building_id !== null ? (int) $ovTask->building_id : null,
                            'room_id' => $ovTask->room_id !== null ? (int) $ovTask->room_id : null,
                            'room_no' => $ovInfo['room_no'],
                            'batch_id' => $ovTask->batch_id !== null ? (int) $ovTask->batch_id : null,
                            'batch_display' => $ovTask->batch_display,
                            'short_class_label' => $ovTask->short_class_label,
                            'subject' => $ovTask->subject,
                            'task_type' => (string) $ovTask->task_type,
                            'day_rule' => $ovTask->day_rule ?: 'DAILY',
                            'start_min' => $extStartMin,
                            'end_min' => $extEndMin,
                            'start_time' => $extStartHm,
                            'end_time' => $extEndHm,
                            'duration_minutes' => $extEndMin - $extStartMin,
                            'note' => $dNote !== '' ? $dNote : "Forward make-up for {$ovInfo['displace_start_time']}–{$ovInfo['displace_end_time']} overlap",
                        ];
                    } else {
                        $blockingErrors[] = "Unsupported overlap resolution '{$resolution}' for slot #{$ovTaskId}.";
                    }
                }
            }

            // If 2-way swap was selected on an overlapping slot, keep outgoing target pointer synced automatically.
            if ($swappedOutgoingIntoTaskId !== null) {
                $outgoingDisposition = 'SHIFTED_TO_TASK';
                $outgoingTargetTaskId = $swappedOutgoingIntoTaskId;
                foreach ($workingSegments[$primaryTask->id] as &$pSeg) {
                    if ($pSeg['start_min'] === $effMin && $pSeg['end_min'] === $primaryEndMin) {
                        $pSeg['outgoing_disposition'] = 'SHIFTED_TO_TASK';
                        $pSeg['target_dpr_task_id'] = $swappedOutgoingIntoTaskId;
                    }
                }
                unset($pSeg);
            }
        }

        // Check every unresolved overlap got an explicit resolution
        $missingResolutionCount = 0;
        foreach ($unresolvedOverlaps as $ov) {
            if (empty($ov['resolution'])) {
                $missingResolutionCount++;
            }
        }
        if ($missingResolutionCount > 0) {
            $blockingErrors[] = "Assign a resolution for {$missingResolutionCount} overlapping duty slot(s) before confirming.";
        }

        // Compute instant minute-level before/after impact for all affected teachers
        $impactedFacultyIds = [];
        if ($outgoingFacId !== null) {
            $impactedFacultyIds[$outgoingFacId] = true;
        }
        if ($incomingFacId !== null) {
            $impactedFacultyIds[$incomingFacId] = true;
        }
        foreach (array_keys($modifiedTaskIds) as $tid) {
            foreach ($originalSegments[$tid] ?? [] as $s) {
                if ($s['assigned_faculty_id'] !== null) {
                    $impactedFacultyIds[(int) $s['assigned_faculty_id']] = true;
                }
            }
            foreach ($workingSegments[$tid] ?? [] as $s) {
                if ($s['assigned_faculty_id'] !== null) {
                    $impactedFacultyIds[(int) $s['assigned_faculty_id']] = true;
                }
            }
        }

        $teacherImpacts = [];
        $workingWithExtensions = $workingSegments;
        $extTasksById = clone $tasksById;
        $virtualExtIdx = -1;
        foreach ($plannedExtensions as $ext) {
            $vid = $virtualExtIdx--;
            $workingWithExtensions[$vid] = [[
                'start_time' => EffectiveSegmentResolver::toHis($ext['start_min']),
                'end_time' => EffectiveSegmentResolver::toHis($ext['end_min']),
                'start_min' => $ext['start_min'],
                'end_min' => $ext['end_min'],
                'duration_minutes' => $ext['duration_minutes'],
                'assigned_faculty_id' => $ext['faculty_id'],
                'campus_id' => $ext['campus_id'],
                'segment_kind' => FacultyDprTaskSegment::KIND_PRIMARY,
            ]];
            $srcTask = $tasksById->get($ext['source_dpr_task_id']);
            if ($srcTask !== null) {
                $extTasksById->put($vid, $srcTask);
            }
        }
        foreach (array_keys($impactedFacultyIds) as $fid) {
            $fac = $facultyCache->get($fid);
            if ($fac === null) {
                continue;
            }
            $before = $this->summarizeFacultyMinutes($originalSegments, $tasksById, $fid);
            $after = $this->summarizeFacultyMinutes($workingWithExtensions, $extTasksById, $fid);
            $teacherImpacts[] = [
                'faculty_id' => $fid,
                'faculty_code' => $fac->faculty_code,
                'name' => $fac->name,
                'subject' => $fac->subject,
                'before_scheduled_minutes' => $before['unique_minutes'],
                'after_scheduled_minutes' => $after['unique_minutes'],
                'delta_minutes' => $after['unique_minutes'] - $before['unique_minutes'],
                'before_transit_minutes' => $before['transit_minutes'],
                'after_transit_minutes' => $after['transit_minutes'],
                'before_segments' => $before['ranges'],
                'after_segments' => $after['ranges'],
                'after_wings' => $after['wings'],
                'has_cross_wing_hop' => count($after['wings']) > 1,
                'role_in_shift' => $fid === $outgoingFacId
                    ? 'OUTGOING'
                    : ($fid === $incomingFacId ? 'INCOMING' : 'DISPLACEMENT_COVER'),
            ];
        }

        $plannedSplits = [];
        foreach (array_keys($modifiedTaskIds) as $tid) {
            $t = $tasksById->get($tid);
            if ($t === null) {
                continue;
            }
            $plannedSplits[] = [
                'dpr_task_id' => $tid,
                'campus_code' => $t->campus?->code,
                'building_code' => $t->building?->code,
                'room_no' => $t->room?->room_no,
                'batch_display' => $t->batch_display,
                'subject' => $t->subject,
                'task_type' => $t->task_type,
                'start_time' => EffectiveSegmentResolver::toHm((string) $t->start_time),
                'end_time' => EffectiveSegmentResolver::toHm((string) $t->end_time),
                'role' => $plannedTaskMeta[$tid]['role'] ?? 'SPLIT',
                'segments' => array_map(static fn (array $s): array => [
                    'start_time' => EffectiveSegmentResolver::toHm($s['start_time']),
                    'end_time' => EffectiveSegmentResolver::toHm($s['end_time']),
                    'duration_minutes' => $s['duration_minutes'],
                    'assigned_faculty_id' => $s['assigned_faculty_id'],
                    'assigned_faculty_code' => $s['assigned_faculty_code'],
                    'assigned_faculty_name' => $s['assigned_faculty_name'],
                    'segment_kind' => $s['segment_kind'],
                    'outgoing_disposition' => $s['outgoing_disposition'],
                    'target_dpr_task_id' => $s['target_dpr_task_id'],
                    'handover_note' => $s['handover_note'],
                    'dsp_subject_mismatch' => $s['dsp_subject_mismatch'],
                ], $workingSegments[$tid]),
            ];
        }

        $blockingErrors = array_values(array_unique(array_filter($blockingErrors)));
        $warnings = array_values(array_unique(array_filter($warnings)));

        return [
            'ok' => true,
            'status' => 200,
            'ready_to_execute' => $blockingErrors === [] && $incomingFac !== null && $outgoingFacId !== null,
            'schedule_date' => $dateStr,
            'effective_time' => EffectiveSegmentResolver::toHm(EffectiveSegmentResolver::toHis($effMin)),
            'reason_code' => $reasonCode,
            'reason_note' => $reasonNote,
            'outgoing_faculty' => $outgoingFac ? [
                'id' => $outgoingFac->id,
                'faculty_code' => $outgoingFac->faculty_code,
                'name' => $outgoingFac->name,
                'subject' => $outgoingFac->subject,
            ] : null,
            'outgoing_disposition' => $outgoingDisposition,
            'outgoing_target_dpr_task_id' => $outgoingTargetTaskId,
            'outgoing_note' => $outgoingNote,
            'incoming_faculty' => $incomingFac ? [
                'id' => $incomingFac->id,
                'faculty_code' => $incomingFac->faculty_code,
                'name' => $incomingFac->name,
                'subject' => $incomingFac->subject,
            ] : null,
            'primary_task' => [
                'id' => $primaryTask->id,
                'campus_id' => $primaryTask->campus_id,
                'campus_code' => $primaryTask->campus?->code,
                'building_code' => $primaryTask->building?->code,
                'room_no' => $primaryTask->room?->room_no,
                'batch_display' => $primaryTask->batch_display,
                'subject' => $primaryTask->subject,
                'task_type' => $primaryTask->task_type,
                'start_time' => EffectiveSegmentResolver::toHm((string) $primaryTask->start_time),
                'end_time' => EffectiveSegmentResolver::toHm((string) $primaryTask->end_time),
                'duration_minutes' => max(0, $primaryEndMin - $primaryStartMin),
            ],
            'blocking_errors' => $blockingErrors,
            'warnings' => $warnings,
            'unresolved_overlaps' => $unresolvedOverlaps,
            'planned_splits' => $plannedSplits,
            'planned_extensions' => $plannedExtensions,
            'teacher_impacts' => $teacherImpacts,
            '_internal' => [
                'modified_task_ids' => array_keys($modifiedTaskIds),
                'working_segments' => $workingSegments,
                'planned_extensions' => $plannedExtensions,
                'eff_his' => EffectiveSegmentResolver::toHis($effMin),
                'primary_end_his' => EffectiveSegmentResolver::toHis($primaryEndMin),
            ],
        ];
    }

    /**
     * Atomically execute a validated mid-lecture teacher shift/swap chain under Cache::lock + DB::transaction.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function execute(array $input, User $actor): array
    {
        if (! EffectiveSegmentResolver::hasSchema()) {
            return ['ok' => false, 'status' => 503, 'message' => 'Shift tables are not migrated yet.'];
        }

        $primaryTaskId = (int) ($input['primary_dpr_task_id'] ?? 0);
        $primaryTask = FacultyDprTask::query()->find($primaryTaskId);
        if ($primaryTask === null) {
            return ['ok' => false, 'status' => 404, 'message' => 'Selected slot could not be found.'];
        }
        $dateStr = $primaryTask->schedule_date->toDateString();

        $txResult = Cache::lock("ocs_slot_write_{$dateStr}", 15)->block(5, function () use ($input, $actor, $primaryTask, $dateStr): array {
            return DB::transaction(function () use ($input, $actor, $primaryTask, $dateStr): array {
                $preview = $this->preview($input, $actor);
                if (! ($preview['ok'] ?? false)) {
                    return $preview;
                }
                if (! ($preview['ready_to_execute'] ?? false)) {
                    return [
                        'ok' => false,
                        'status' => 422,
                        'message' => implode(' ', $preview['blocking_errors'] ?? ['Shift validation failed.']),
                        'data' => $this->stripInternal($preview),
                    ];
                }

                $internal = $preview['_internal'];
                $modifiedTaskIds = $internal['modified_task_ids'];
                $workingSegments = $internal['working_segments'];

                // Verify golden invariant before persisting
                foreach ($modifiedTaskIds as $tid) {
                    $t = FacultyDprTask::query()->whereKey($tid)->lockForUpdate()->first();
                    if ($t === null) {
                        continue;
                    }
                    $this->assertExactPartition($t, $workingSegments[$tid]);
                }

                $groupUuid = (string) Str::uuid();
                $event = SlotShiftEvent::query()->create([
                    'shift_group_uuid' => $groupUuid,
                    'schedule_date' => $dateStr,
                    'effective_time' => $internal['eff_his'],
                    'reason_code' => $preview['reason_code'],
                    'reason_note' => $preview['reason_note'] !== '' ? $preview['reason_note'] : null,
                    'primary_dpr_task_id' => $primaryTask->id,
                    'campus_id' => $primaryTask->campus_id,
                    'initiated_by_user_id' => $actor->id,
                    'approved_by_user_id' => $actor->id,
                    'status' => 'ACTIVE',
                    'impact_summary_json' => [
                        'outgoing_faculty' => $preview['outgoing_faculty'],
                        'incoming_faculty' => $preview['incoming_faculty'],
                        'outgoing_disposition' => $preview['outgoing_disposition'],
                        'teacher_impacts' => $preview['teacher_impacts'],
                        'overlaps_resolved' => count($preview['unresolved_overlaps']),
                    ],
                ]);

                foreach ($modifiedTaskIds as $tid) {
                    $t = FacultyDprTask::query()->findOrFail($tid);
                    FacultyDprTaskSegment::query()
                        ->where('dpr_task_id', $tid)
                        ->where('is_active', true)
                        ->update(['is_active' => false]);

                    $ord = 1;
                    foreach ($workingSegments[$tid] as $seg) {
                        FacultyDprTaskSegment::query()->create([
                            'dpr_task_id' => $tid,
                            'shift_event_id' => $event->id,
                            'segment_order' => $ord++,
                            'start_time' => $seg['start_time'],
                            'end_time' => $seg['end_time'],
                            'duration_minutes' => $seg['duration_minutes'],
                            'assigned_faculty_id' => $seg['assigned_faculty_id'],
                            'original_faculty_id' => $seg['original_faculty_id'] ?? $t->faculty_id,
                            'campus_id' => $seg['campus_id'],
                            'credit_campus_id' => $seg['credit_campus_id'],
                            'building_id' => $seg['building_id'],
                            'room_id' => $seg['room_id'],
                            'segment_kind' => $seg['segment_kind'],
                            'outgoing_disposition' => $seg['outgoing_disposition'],
                            'target_dpr_task_id' => $seg['target_dpr_task_id'],
                            'source_dpr_task_id' => $seg['source_dpr_task_id'],
                            'handover_note' => $seg['handover_note'],
                            'is_active' => true,
                            'dsp_subject_mismatch' => (bool) $seg['dsp_subject_mismatch'],
                            'created_by_user_id' => $actor->id,
                        ]);
                    }

                    $t->forceFill([
                        'has_mid_lecture_shift' => true,
                        'active_shift_event_id' => $event->id,
                    ])->save();
                }

                // Optional custom-window leave entry for outgoing teacher on emergency/health exit
                $createdLeaveId = null;
                $wantsLeave = filter_var($input['create_leave_entry'] ?? false, FILTER_VALIDATE_BOOLEAN);
                if (
                    $wantsLeave
                    && in_array($preview['outgoing_disposition'], ['MARKED_LEAVE', 'EMERGENCY_EXIT'], true)
                    && ! empty($preview['outgoing_faculty']['id'])
                    && Schema::hasTable('faculty_leaves')
                ) {
                    $outFac = Faculty::query()->with('user')->find((int) $preview['outgoing_faculty']['id']);
                    if ($outFac !== null) {
                        $isExec = $actor->isSuperAdmin() || $actor->role === UserRole::ADMIN_HEAD;
                        $created = $this->leaveService->createLeavesForRange(
                            faculty: $outFac,
                            targetUser: $outFac->user,
                            fromDate: $dateStr,
                            toDate: $dateStr,
                            actor: $actor,
                            attrs: [
                                'leave_type' => $preview['reason_code'] === 'HEALTH_ISSUE' ? 'SL' : 'CL',
                                'leave_scope' => 'CUSTOM_WINDOW',
                                'start_time' => EffectiveSegmentResolver::toHm($internal['eff_his']),
                                'end_time' => EffectiveSegmentResolver::toHm($internal['primary_end_his']),
                                'status' => $isExec ? 'APPROVED' : 'PENDING',
                                'source' => 'MANUAL',
                                'reason' => "Auto-created from mid-lecture shift #{$event->id}: ".($preview['reason_note'] ?: $preview['reason_code']),
                            ],
                        );
                        $createdLeaveId = $created->first()?->id;
                    }
                }

                $createdExtensionTaskIds = [];
                foreach ($internal['planned_extensions'] ?? [] as $ext) {
                    $extTask = FacultyDprTask::query()->create([
                        'ocs_slot_id' => null,
                        'schedule_date' => $dateStr,
                        'faculty_id' => $ext['faculty_id'],
                        'campus_id' => $ext['campus_id'],
                        'credit_campus_id' => $ext['credit_campus_id'],
                        'building_id' => $ext['building_id'],
                        'room_id' => $ext['room_id'],
                        'batch_id' => $ext['batch_id'],
                        'batch_display' => $ext['batch_display'],
                        'short_class_label' => $ext['short_class_label'],
                        'subject' => $ext['subject'],
                        'task_type' => $ext['task_type'],
                        'start_time' => EffectiveSegmentResolver::toHis($ext['start_min']),
                        'end_time' => EffectiveSegmentResolver::toHis($ext['end_min']),
                        'duration_minutes' => $ext['duration_minutes'],
                        'day_rule' => $ext['day_rule'],
                        'status' => ScheduleStatus::PUBLISHED->value,
                        'published_at' => now(),
                        'source' => 'SHIFT_EXTENSION',
                        'raw_task_label' => "Shift Extension from Task #{$ext['source_dpr_task_id']} (Event #{$event->id}): {$ext['note']}",
                    ]);
                    $createdExtensionTaskIds[] = $extTask->id;

                    // Link the trimmed segment on the source task to the newly created make-up task.
                    FacultyDprTaskSegment::query()
                        ->where('shift_event_id', $event->id)
                        ->where('dpr_task_id', $ext['source_dpr_task_id'])
                        ->where('segment_kind', FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER)
                        ->where('outgoing_disposition', 'SHIFTED_TO_TASK')
                        ->whereNull('target_dpr_task_id')
                        ->update(['target_dpr_task_id' => $extTask->id]);
                }

                if ($createdExtensionTaskIds !== []) {
                    $summaryJson = is_array($event->impact_summary_json) ? $event->impact_summary_json : [];
                    $summaryJson['created_extension_task_ids'] = $createdExtensionTaskIds;
                    $event->forceFill(['impact_summary_json' => $summaryJson])->save();
                }

                AuditTrail::query()->create([
                    'actor_user_id' => $actor->id,
                    'entity_type' => 'SlotShiftEvent',
                    'entity_id' => $event->id,
                    'action' => 'MID_LECTURE_TEACHER_SHIFT',
                    'old_values' => null,
                    'new_values' => [
                        'shift_group_uuid' => $groupUuid,
                        'primary_dpr_task_id' => $primaryTask->id,
                        'effective_time' => $preview['effective_time'],
                        'reason_code' => $preview['reason_code'],
                        'modified_task_ids' => $modifiedTaskIds,
                        'created_extension_task_ids' => $createdExtensionTaskIds,
                        'teacher_impacts' => $preview['teacher_impacts'],
                        'leave_id' => $createdLeaveId,
                    ],
                    'reason' => $preview['reason_note'] ?: $preview['reason_code'],
                    'created_at' => now(),
                ]);

                $this->clashService->recomputeForDate($dateStr);

                return [
                    'ok' => true,
                    'status' => 201,
                    'event' => $event->fresh(['campus:id,code', 'initiator:id,name', 'primaryTask:id,batch_display,start_time,end_time']),
                    'preview' => $this->stripInternal($preview),
                    'created_leave_id' => $createdLeaveId,
                ];
            }, 3);
        });

        if (! ($txResult['ok'] ?? false)) {
            return $txResult;
        }

        // Dispatch instant notifications outside transaction
        $this->notifyImpactedTeachers($txResult['event'], $txResult['preview'], $actor);

        return [
            'ok' => true,
            'status' => 201,
            'message' => 'Mid-lecture teacher shift applied and duty timings recalculated.',
            'data' => [
                'event' => $this->serializeEvent($txResult['event']),
                'created_leave_id' => $txResult['created_leave_id'],
                'preview' => $txResult['preview'],
            ],
        ];
    }

    /**
     * Safe compensating reversal (never deletes historical shift event or old segments).
     *
     * @return array<string, mixed>
     */
    public function reverse(SlotShiftEvent $event, User $actor, string $reason): array
    {
        if (! self::canActorShiftTeachers($actor)) {
            return ['ok' => false, 'status' => 403, 'message' => 'Forbidden: only Academic Head, Admin Head, or Super Admin can reverse a shift event.'];
        }
        $wingIds = $actor->wingRestrictedCampusIds();
        if ($wingIds !== null && ! in_array((int) $event->campus_id, $wingIds, true)) {
            return ['ok' => false, 'status' => 403, 'message' => 'Forbidden: Wing Academic Head can reverse shifts only inside their assigned wing(s).'];
        }
        if ($event->status === 'REVERSED') {
            return ['ok' => false, 'status' => 422, 'message' => 'This shift event has already been reversed.'];
        }

        $dateStr = $event->schedule_date->toDateString();

        $txResult = Cache::lock("ocs_slot_write_{$dateStr}", 15)->block(5, function () use ($event, $actor, $reason, $dateStr): array {
            return DB::transaction(function () use ($event, $actor, $reason, $dateStr): array {
                $locked = SlotShiftEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
                if ($locked->status === 'REVERSED') {
                    return ['ok' => false, 'status' => 422, 'message' => 'This shift event has already been reversed.'];
                }

                $impactedFacIds = FacultyDprTaskSegment::query()
                    ->where('shift_event_id', $locked->id)
                    ->pluck('assigned_faculty_id')
                    ->merge(FacultyDprTaskSegment::query()->where('shift_event_id', $locked->id)->pluck('original_faculty_id'))
                    ->filter()
                    ->map(static fn ($id): int => (int) $id)
                    ->unique()
                    ->values()
                    ->all();

                $taskIds = FacultyDprTaskSegment::query()
                    ->where('shift_event_id', $locked->id)
                    ->pluck('dpr_task_id')
                    ->unique()
                    ->values()
                    ->all();

                $extIds = is_array($locked->impact_summary_json['created_extension_task_ids'] ?? null)
                    ? array_filter(array_map('intval', $locked->impact_summary_json['created_extension_task_ids']))
                    : [];
                if ($extIds !== []) {
                    $extTasks = FacultyDprTask::query()->whereIn('id', $extIds)->get();
                    foreach ($extTasks as $et) {
                        $hasProtectedSubmission = $et->eodTeachingLog()->exists()
                            || $et->objections()->exists()
                            || (Schema::hasTable('dsp_lecture_sessions') && $et->dspSessions()->exists())
                            || (Schema::hasTable('segment_eod_submissions') && $et->segmentEodSubmissions()->exists());
                        if ($hasProtectedSubmission) {
                            return [
                                'ok' => false,
                                'status' => 422,
                                'message' => "Cannot reverse Shift #{$locked->id}: make-up slot #{$et->id} already has submitted EOD, syllabus, or resolution records.",
                            ];
                        }
                    }
                    // Never delete rows — archive auto-created make-up slots as CANCELLED.
                    FacultyDprTask::query()
                        ->whereIn('id', $extIds)
                        ->update(['status' => ScheduleStatus::CANCELLED->value]);
                }

                $revEvent = SlotShiftEvent::query()->create([
                    'shift_group_uuid' => (string) Str::uuid(),
                    'schedule_date' => $dateStr,
                    'effective_time' => $locked->effective_time,
                    'reason_code' => 'ADMIN_REASSIGNMENT',
                    'reason_note' => "Reversed Shift #{$locked->id}: {$reason}",
                    'primary_dpr_task_id' => $locked->primary_dpr_task_id,
                    'campus_id' => $locked->campus_id,
                    'initiated_by_user_id' => $actor->id,
                    'approved_by_user_id' => $actor->id,
                    'status' => 'ACTIVE',
                ]);

                foreach ($taskIds as $tid) {
                    $task = FacultyDprTask::query()->whereKey($tid)->lockForUpdate()->first();
                    if ($task === null) {
                        continue;
                    }
                    // Deactivate segments belonging to the reversed event
                    FacultyDprTaskSegment::query()
                        ->where('dpr_task_id', $tid)
                        ->where('shift_event_id', $locked->id)
                        ->update(['is_active' => false]);

                    // Find the latest remaining historical shift event on this task (if any)
                    $prevEventId = FacultyDprTaskSegment::query()
                        ->where('dpr_task_id', $tid)
                        ->where('shift_event_id', '!=', $locked->id)
                        ->whereNotNull('shift_event_id')
                        ->whereHas('shiftEvent', fn ($q) => $q->where('status', 'ACTIVE'))
                        ->orderByDesc('id')
                        ->value('shift_event_id');

                    if ($prevEventId !== null) {
                        FacultyDprTaskSegment::query()
                            ->where('dpr_task_id', $tid)
                            ->where('shift_event_id', $prevEventId)
                            ->update(['is_active' => true]);
                        $task->forceFill([
                            'has_mid_lecture_shift' => true,
                            'active_shift_event_id' => (int) $prevEventId,
                        ])->save();
                    } else {
                        $task->forceFill([
                            'has_mid_lecture_shift' => false,
                            'active_shift_event_id' => null,
                        ])->save();
                    }
                }

                $locked->forceFill([
                    'status' => 'REVERSED',
                    'reversed_by_event_id' => $revEvent->id,
                ])->save();

                AuditTrail::query()->create([
                    'actor_user_id' => $actor->id,
                    'entity_type' => 'SlotShiftEvent',
                    'entity_id' => $locked->id,
                    'action' => 'REVERSE_MID_LECTURE_SHIFT',
                    'old_values' => ['status' => 'ACTIVE'],
                    'new_values' => ['status' => 'REVERSED', 'reversed_by_event_id' => $revEvent->id],
                    'reason' => $reason,
                    'created_at' => now(),
                ]);

                $this->clashService->recomputeForDate($dateStr);

                $govService = app(PunctualityGovernanceService::class);
                foreach ($taskIds as $tid) {
                    $reloadedTask = FacultyDprTask::query()->with('monitoringLog')->find($tid);
                    if ($reloadedTask?->monitoringLog !== null) {
                        $govService->syncAndAlertForMonitoringLog($reloadedTask, $reloadedTask->monitoringLog, $actor);
                    }
                }

                return [
                    'ok' => true,
                    'status' => 200,
                    'message' => "Shift event #{$locked->id} reversed and previous schedule ownership restored.",
                    'impacted_faculty_ids' => $impactedFacIds,
                    'data' => ['event' => $this->serializeEvent($locked->fresh(['campus:id,code', 'initiator:id,name']))],
                ];
            }, 3);
        });

        if (($txResult['ok'] ?? false) && ! empty($txResult['impacted_faculty_ids'])) {
            $facs = Faculty::query()->with('user.pushSubscriptions')->whereIn('id', $txResult['impacted_faculty_ids'])->get();
            $effTime = EffectiveSegmentResolver::toHm((string) $event->effective_time);
            foreach ($facs as $fac) {
                $this->notificationService->notifyChange(
                    faculty: $fac,
                    targetUser: $fac->user,
                    scheduleDate: $dateStr,
                    eventType: 'MID_LECTURE_SHIFT_REVERSED',
                    eventLabel: 'Mid-Lecture Shift Reversed',
                    title: "Shift #{$event->id} Reversed ({$dateStr} @ {$effTime} IST)",
                    reason: $reason,
                    changes: [
                        ['field' => 'Shift Event', 'old' => 'ACTIVE', 'new' => 'REVERSED'],
                        ['field' => 'Timeline', 'old' => 'Shifted segments', 'new' => 'Restored to previous schedule'],
                    ],
                    actor: $actor,
                    targetUrl: '/teacher?date='.$dateStr,
                );
            }
            unset($txResult['impacted_faculty_ids']);
        }

        return $txResult;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listForDate(string $date, ?int $campusId, User $actor): array
    {
        if (! EffectiveSegmentResolver::hasSchema()) {
            return [];
        }
        $wingRestrictIds = $actor->wingRestrictedCampusIds();
        $effCampusIds = $campusId !== null && $campusId > 0
            ? ($wingRestrictIds !== null && ! in_array($campusId, $wingRestrictIds, true) ? [-1] : [$campusId])
            : $wingRestrictIds;

        return SlotShiftEvent::query()
            ->with([
                'campus:id,code',
                'initiator:id,name',
                'primaryTask:id,batch_display,subject,start_time,end_time,campus_id,room_id',
                'primaryTask.room:id,room_no',
                'segments.assignedFaculty:id,faculty_code,name',
                'segments.dprTask:id,batch_display,room_id,start_time,end_time',
                'segments.dprTask.room:id,room_no',
            ])
            ->tap(fn ($q) => DateFilter::eq($q, 'schedule_date', $date))
            ->when($effCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $effCampusIds))
            ->orderByDesc('id')
            ->limit(150)
            ->get()
            ->map(fn (SlotShiftEvent $e): array => $this->serializeEvent($e))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeEvent(SlotShiftEvent $e): array
    {
        return [
            'id' => $e->id,
            'shift_group_uuid' => $e->shift_group_uuid,
            'schedule_date' => $e->schedule_date?->toDateString(),
            'effective_time' => EffectiveSegmentResolver::toHm((string) $e->effective_time),
            'reason_code' => $e->reason_code,
            'reason_note' => $e->reason_note,
            'status' => $e->status,
            'reversed_by_event_id' => $e->reversed_by_event_id,
            'primary_dpr_task_id' => $e->primary_dpr_task_id,
            'campus_id' => $e->campus_id,
            'campus_code' => $e->relationLoaded('campus') ? $e->campus?->code : null,
            'initiated_by_name' => $e->relationLoaded('initiator') ? $e->initiator?->name : null,
            'impact_summary' => $e->impact_summary_json,
            'created_at' => $e->created_at?->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').' IST',
        ];
    }

    /**
     * @return Collection<int, FacultyDprTask>
     */
    private function loadDayActiveTasks(string $dateStr): Collection
    {
        $tasks = FacultyDprTask::query()
            ->with([
                'campus:id,code',
                'creditCampus:id,code',
                'building:id,code,campus_id',
                'room:id,room_no,floor_label,building_id,campus_id',
                'faculty:id,faculty_code,name,subject',
                'substituteFaculty:id,faculty_code,name,subject',
                'monitoringLog.substituteFaculty:id,faculty_code,name,subject',
            ])
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->tap(fn ($q) => DateFilter::eq($q, 'schedule_date', $dateStr))
            ->orderBy('start_time')
            ->get();

        EffectiveSegmentResolver::preloadActiveSegments($tasks);

        return $tasks;
    }

    /**
     * @param  list<array<string, mixed>>  $segments
     */
    private function ownerFacultyAtMinute(array $segments, int $minute): ?int
    {
        foreach ($segments as $seg) {
            if ($minute >= $seg['start_min'] && $minute < $seg['end_min']) {
                return $seg['assigned_faculty_id'] !== null ? (int) $seg['assigned_faculty_id'] : null;
            }
        }

        return null;
    }

    /**
     * Split/replace [fromMin, toMin) inside $segments while keeping exact contiguous partition.
     *
     * @param  list<array<string, mixed>>  $segments
     */
    private function applyIntervalReplacement(
        array &$segments,
        int $fromMin,
        int $toMin,
        ?int $newFacId,
        ?string $newFacCode,
        ?string $newFacName,
        FacultyDprTask $task,
        string $kind,
        ?string $outgoingDisposition,
        ?int $targetTaskId,
        ?int $sourceTaskId,
        ?string $note,
        bool $dspMismatch,
    ): void {
        $next = [];
        $inserted = false;

        foreach ($segments as $seg) {
            if ($seg['end_min'] <= $fromMin || $seg['start_min'] >= $toMin) {
                $next[] = $seg;

                continue;
            }
            // Left kept portion
            if ($seg['start_min'] < $fromMin) {
                $left = $seg;
                $left['end_min'] = $fromMin;
                $left['end_time'] = EffectiveSegmentResolver::toHis($fromMin);
                $left['duration_minutes'] = $fromMin - $seg['start_min'];
                $next[] = $left;
            }
            // Replacement inserted once
            if (! $inserted) {
                $next[] = [
                    'id' => null,
                    'segment_order' => 0,
                    'start_time' => EffectiveSegmentResolver::toHis($fromMin),
                    'end_time' => EffectiveSegmentResolver::toHis($toMin),
                    'start_min' => $fromMin,
                    'end_min' => $toMin,
                    'duration_minutes' => $toMin - $fromMin,
                    'assigned_faculty_id' => $newFacId,
                    'assigned_faculty_code' => $newFacCode,
                    'assigned_faculty_name' => $newFacName,
                    'original_faculty_id' => $task->faculty_id !== null ? (int) $task->faculty_id : null,
                    'campus_id' => (int) $task->campus_id,
                    'credit_campus_id' => (int) ($task->credit_campus_id ?? $task->campus_id),
                    'building_id' => $task->building_id !== null ? (int) $task->building_id : null,
                    'room_id' => $task->room_id !== null ? (int) $task->room_id : null,
                    'segment_kind' => $kind,
                    'outgoing_disposition' => $outgoingDisposition,
                    'target_dpr_task_id' => $targetTaskId,
                    'source_dpr_task_id' => $sourceTaskId,
                    'handover_note' => $note !== null && $note !== '' ? mb_substr($note, 0, 255) : null,
                    'dsp_subject_mismatch' => $dspMismatch,
                    'is_virtual' => false,
                ];
                $inserted = true;
            }
            // Right kept portion
            if ($seg['end_min'] > $toMin) {
                $right = $seg;
                $right['start_min'] = $toMin;
                $right['start_time'] = EffectiveSegmentResolver::toHis($toMin);
                $right['duration_minutes'] = $seg['end_min'] - $toMin;
                $next[] = $right;
            }
        }

        usort($next, static fn (array $a, array $b): int => $a['start_min'] <=> $b['start_min']);
        foreach ($next as $idx => &$segRef) {
            $segRef['segment_order'] = $idx + 1;
        }
        unset($segRef);

        $segments = $next;
    }

    /**
     * @param  array<int, list<array<string, mixed>>>  $workingSegments
     * @param  Collection<int, FacultyDprTask>  $tasksById
     * @return list<array{dpr_task_id: int, overlap_start: int, overlap_end: int}>
     */
    private function findOverlappingSegmentsForFaculty(
        array $workingSegments,
        Collection $tasksById,
        int $facultyId,
        int $winStart,
        int $winEnd,
        int $excludeTaskId,
    ): array {
        $found = [];
        foreach ($workingSegments as $tid => $segs) {
            if ($tid === $excludeTaskId) {
                continue;
            }
            $t = $tasksById->get($tid);
            if ($t === null || in_array(strtoupper((string) $t->task_type), self::NON_TEACHING_TYPES, true)) {
                continue;
            }
            foreach ($segs as $seg) {
                if ((int) ($seg['assigned_faculty_id'] ?? 0) !== $facultyId) {
                    continue;
                }
                if (in_array($seg['segment_kind'], [
                    FacultyDprTaskSegment::KIND_SELF_STUDY_REMAINDER,
                    FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER,
                ], true)) {
                    continue;
                }
                $ovS = max($winStart, $seg['start_min']);
                $ovE = min($winEnd, $seg['end_min']);
                if ($ovE > $ovS) {
                    $found[] = [
                        'dpr_task_id' => $tid,
                        'overlap_start' => $ovS,
                        'overlap_end' => $ovE,
                    ];
                }
            }
        }

        return $found;
    }

    /**
     * @param  array<int, list<array<string, mixed>>>  $segmentsByTask
     * @param  Collection<int, FacultyDprTask>  $tasksById
     * @return array{unique_minutes: int, transit_minutes: int, wings: list<string>, ranges: list<array<string, mixed>>}
     */
    private function summarizeFacultyMinutes(array $segmentsByTask, Collection $tasksById, int $facultyId): array
    {
        $intervals = [];
        foreach ($segmentsByTask as $tid => $segs) {
            $t = $tasksById->get($tid);
            if ($t === null || in_array(strtoupper((string) $t->task_type), self::NON_TEACHING_TYPES, true)) {
                continue;
            }
            $wingCode = $t->campus?->code ?? 'MAIN';
            foreach ($segs as $seg) {
                if ((int) ($seg['assigned_faculty_id'] ?? 0) !== $facultyId) {
                    continue;
                }
                if (in_array($seg['segment_kind'], [
                    FacultyDprTaskSegment::KIND_SELF_STUDY_REMAINDER,
                    FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER,
                ], true)) {
                    continue;
                }
                $intervals[] = [
                    'start' => $seg['start_min'],
                    'end' => $seg['end_min'],
                    'wing' => $wingCode,
                    'dpr_task_id' => $tid,
                    'room_no' => $t->room?->room_no,
                    'batch_display' => $t->batch_display,
                    'segment_kind' => $seg['segment_kind'],
                ];
            }
        }

        usort($intervals, static fn (array $a, array $b): int => [$a['start'], $a['end']] <=> [$b['start'], $b['end']]);
        $minuteSeen = [];
        $transit = 0;
        $wings = [];
        $ranges = [];

        $prev = null;
        foreach ($intervals as $it) {
            for ($m = $it['start']; $m < $it['end']; $m++) {
                $minuteSeen[$m] = true;
            }
            $wings[$it['wing']] = true;
            if ($prev !== null && $prev['wing'] !== $it['wing'] && $it['start'] >= $prev['end']) {
                $transit += ($it['start'] - $prev['end']);
            }
            $ranges[] = [
                'dpr_task_id' => $it['dpr_task_id'],
                'window' => EffectiveSegmentResolver::toHm(EffectiveSegmentResolver::toHis($it['start'])).'–'.EffectiveSegmentResolver::toHm(EffectiveSegmentResolver::toHis($it['end'])),
                'minutes' => $it['end'] - $it['start'],
                'wing' => $it['wing'],
                'room_no' => $it['room_no'],
                'batch_display' => $it['batch_display'],
                'segment_kind' => $it['segment_kind'],
            ];
            $prev = $it;
        }

        return [
            'unique_minutes' => count($minuteSeen),
            'transit_minutes' => $transit,
            'wings' => array_keys($wings),
            'ranges' => $ranges,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $segments
     */
    private function assertExactPartition(FacultyDprTask $task, array $segments): void
    {
        $tStart = EffectiveSegmentResolver::toMinutes((string) $task->start_time);
        $tEnd = EffectiveSegmentResolver::toMinutes((string) $task->end_time);
        if ($segments === []) {
            throw new \RuntimeException("Task #{$task->id} shift produced zero segments.");
        }
        $cursor = $tStart;
        foreach ($segments as $seg) {
            if ($seg['start_min'] !== $cursor || $seg['end_min'] <= $seg['start_min']) {
                throw new \RuntimeException("Task #{$task->id} segment partition mismatch at minute {$cursor}.");
            }
            $cursor = $seg['end_min'];
        }
        if ($cursor !== $tEnd) {
            throw new \RuntimeException("Task #{$task->id} segment partition ended at {$cursor} instead of {$tEnd}.");
        }
    }

    private function isSubjectMismatch(?string $slotSubject, ?string $facultySubject): bool
    {
        $a = strtolower(trim((string) $slotSubject));
        $b = strtolower(trim((string) $facultySubject));
        if ($a === '' || $b === '') {
            return false;
        }

        return $a !== $b && ! str_contains($a, $b) && ! str_contains($b, $a);
    }

    /**
     * @param  array<string, mixed>  $preview
     */
    private function notifyImpactedTeachers(SlotShiftEvent $event, array $preview, User $actor): void
    {
        $impacts = $preview['teacher_impacts'] ?? [];
        $facIds = array_values(array_filter(array_map(static fn (array $r): int => (int) ($r['faculty_id'] ?? 0), $impacts)));
        if ($facIds === []) {
            return;
        }
        $faculties = Faculty::query()->with('user.pushSubscriptions')->whereIn('id', $facIds)->get()->keyBy('id');
        $dateStr = $event->schedule_date->toDateString();
        $effTime = EffectiveSegmentResolver::toHm((string) $event->effective_time);
        $primary = $preview['primary_task'] ?? [];
        $batch = (string) ($primary['batch_display'] ?? 'Class');
        $room = (string) ($primary['room_no'] ?? '');

        foreach ($impacts as $imp) {
            $fid = (int) ($imp['faculty_id'] ?? 0);
            $fac = $faculties->get($fid);
            if ($fac === null) {
                continue;
            }
            $rangesText = collect($imp['after_segments'] ?? [])
                ->map(static fn (array $r): string => "{$r['window']} {$r['wing']}".($r['room_no'] ? " {$r['room_no']}" : '')." ({$r['minutes']}m)")
                ->implode(' | ');
            $this->notificationService->notifyChange(
                faculty: $fac,
                targetUser: $fac->user,
                scheduleDate: $dateStr,
                eventType: 'MID_LECTURE_SHIFT',
                eventLabel: 'Mid-Lecture Duty Shift',
                title: "Shift Update @ {$effTime} IST — {$batch}".($room !== '' ? " ({$room})" : ''),
                reason: (string) ($preview['reason_note'] ?: $preview['reason_code']),
                changes: [
                    ['field' => 'Effective Time', 'old' => 'Original Schedule', 'new' => "{$effTime} IST"],
                    ['field' => 'Role', 'old' => '—', 'new' => (string) ($imp['role_in_shift'] ?? 'UPDATED')],
                    ['field' => 'Duty Minutes', 'old' => ($imp['before_scheduled_minutes'] ?? 0).'m', 'new' => ($imp['after_scheduled_minutes'] ?? 0).'m'],
                    ['field' => 'Updated Timeline', 'old' => '—', 'new' => $rangesText !== '' ? $rangesText : 'Released / Leave'],
                ],
                actor: $actor,
                targetUrl: '/teacher',
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function blockedPreview(string $message, int $status = 422): array
    {
        return [
            'ok' => false,
            'status' => $status,
            'message' => $message,
        ];
    }

    /**
     * @param  array<string, mixed>  $preview
     * @return array<string, mixed>
     */
    private function stripInternal(array $preview): array
    {
        unset($preview['_internal'], $preview['ok'], $preview['status']);

        return $preview;
    }
}
