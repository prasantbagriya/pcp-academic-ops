<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\PublicationStage;
use App\Enums\ScheduleStatus;
use App\Models\AuditTrail;
use App\Models\Batch;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\Room;
use App\Models\RoomBreakSlot;
use App\Models\TaskTypeOption;
use App\Support\DateFilter;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class ScheduleTextSetService
{
    public function __construct(
        private readonly ClashDetectionService $clashService,
        private readonly OcsToDprSyncService $syncService,
        private readonly SchedulePublicationService $publicationService,
    ) {}

    /**
     * Export the active OCS schedule set as clean editable text for clipboard backup or external text editor.
     *
     * @return array{
     *   schedule_date: string,
     *   scope_label: string,
     *   slots_count: int,
     *   filename: string,
     *   text: string
     * }
     */
    public function exportAsText(
        string $scheduleDate,
        ?int $divisionId = null,
        ?int $campusId = null,
        ?string $buildingCode = null,
    ): array {
        $slots = $this->scopeQuery($scheduleDate, $divisionId, $campusId, $buildingCode)
            ->orderBy('start_time')
            ->orderBy('campus_id')
            ->orderBy('building_id')
            ->orderBy('room_id')
            ->orderBy('slot_order')
            ->orderBy('id')
            ->get();

        $scopeLabel = $this->resolveScopeLabel($divisionId, $campusId, $buildingCode);
        $slugScope = $divisionId
            ? strtolower((string) (OcsDivision::query()->find($divisionId)?->code ?? "div{$divisionId}"))
            : ($campusId ? strtolower((string) (Campus::query()->find($campusId)?->code ?? "campus{$campusId}")) : 'all');

        $lines = [
            '# PCP ACADEMIC OPS — SCHEDULE SET',
            "# Date: {$scheduleDate} | Scope: {$scopeLabel} | Slots: {$slots->count()}",
            '# Format: TIME | DIVISION | BUILDING | ROOM | FACULTY | TASK | BATCH | LABEL | SUBJECT | EXEC_CAMPUS | SLOT_REF',
            '# Edit lines in any Text Editor, paste back into Schedule Text Editor, save Draft changes, and Publish. Omit #SLOT_REF to add a new slot.',
        ];

        foreach ($slots as $slot) {
            $time = substr((string) $slot->start_time, 0, 5).'-'.substr((string) $slot->end_time, 0, 5);
            $div = $slot->ocsDivision?->code ?: ($slot->campus?->code ?: '-');
            $bld = $slot->building?->code ?: '-';
            $room = $slot->room?->room_no ?: '-';
            $fac = $slot->faculty?->faculty_code ?: 'UNASSIGNED';
            $task = TaskTypeOption::normalizeCode($slot->task_type);
            $batch = $this->sanitizeCell($slot->batch_display);
            $label = $this->sanitizeCell($slot->short_class_label);
            $subject = $this->sanitizeCell($slot->subject);
            $execCampus = $slot->executionCampus?->code ?: ($slot->campus?->code ?: '-');
            $ref = '#'.$slot->id;

            $lines[] = implode(' | ', [
                $time,
                $div,
                $bld,
                $room,
                $fac,
                $task,
                $batch,
                $label,
                $subject,
                $execCampus,
                $ref,
            ]);
        }

        return [
            'schedule_date' => $scheduleDate,
            'scope_label' => $scopeLabel,
            'slots_count' => $slots->count(),
            'filename' => "pcp-ocs-set-{$scheduleDate}-{$slugScope}.txt",
            'text' => implode("\n", $lines),
        ];
    }

    /**
     * Clone a source date's schedule set onto a target date as editable DRAFT slots.
     *
     * @return array<string, mixed>
     */
    public function cloneSet(
        string $sourceDate,
        string $targetDate,
        int $actorUserId,
        ?int $divisionId = null,
        ?int $campusId = null,
        ?string $buildingCode = null,
        string $mode = 'REPLACE_SCOPE',
        bool $forceReplaceLogged = false,
    ): array {
        $todayIst = now('Asia/Kolkata')->toDateString();
        if ($targetDate < $todayIst) {
            throw ValidationException::withMessages([
                'target_date' => ["Cannot clone schedule into past date {$targetDate}. Choose {$todayIst} or later."],
            ]);
        }

        $sourceSlots = $this->scopeQuery($sourceDate, $divisionId, $campusId, $buildingCode)
            ->orderBy('start_time')
            ->orderBy('slot_order')
            ->orderBy('id')
            ->get();

        if ($sourceSlots->isEmpty()) {
            throw ValidationException::withMessages([
                'source_date' => ["No OCS schedule slots found on {$sourceDate} for the selected scope."],
            ]);
        }

        return \Illuminate\Support\Facades\Cache::lock("ocs_slot_write_{$targetDate}", 10)->block(5, function () use (
            $sourceSlots,
            $sourceDate,
            $targetDate,
            $actorUserId,
            $divisionId,
            $campusId,
            $buildingCode,
            $mode,
            $forceReplaceLogged,
        ): array {
            $targetQuery = $this->scopeQuery($targetDate, $divisionId, $campusId, $buildingCode);
            /** @var Collection<int, OcsSlot> $existingTargetSlots */
            $existingTargetSlots = $targetQuery->get();

            if ($mode === 'REPLACE_SCOPE') {
                $this->assertNoStartedSlots($existingTargetSlots, 'Replace target date draft');
            }

            if ($mode === 'REPLACE_SCOPE' && ! $forceReplaceLogged) {
                $this->assertNoLoggedTasks($existingTargetSlots, 'Replace target date draft');
            }

            $this->assertTargetDateNotLocked(
                $targetDate,
                $divisionId,
                $campusId,
                $buildingCode,
                $sourceSlots->pluck('campus_id')->map(fn ($id): int => (int) $id)->all(),
            );

            $targetCarbon = Carbon::createFromFormat('Y-m-d', $targetDate);
            $weekday = $targetCarbon ? $targetCarbon->dayOfWeekIso : 1;

            return DB::transaction(function () use (
                $sourceSlots,
                $existingTargetSlots,
                $targetDate,
                $weekday,
                $mode,
                $actorUserId,
                $sourceDate,
                $divisionId,
                $campusId,
                $buildingCode,
                $forceReplaceLogged,
            ): array {
                $removed = 0;
                $existingKeys = [];

                if ($mode === 'REPLACE_SCOPE') {
                    foreach ($existingTargetSlots as $oldSlot) {
                        $this->syncService->deleteSlotWithoutRecompute($oldSlot);
                        $removed++;
                    }
            } else {
                foreach ($existingTargetSlots as $existing) {
                    $existingKeys[$this->slotSignature(
                        $existing->ocs_division_id,
                        $existing->building_id,
                        $existing->room_id,
                        $existing->faculty_id,
                        (string) $existing->start_time,
                        (string) $existing->end_time,
                        TaskTypeOption::normalizeCode($existing->task_type),
                    )] = true;
                }
            }

            $created = 0;
            $skipped = 0;

            foreach ($sourceSlots as $src) {
                if ($mode === 'APPEND_ONLY') {
                    $sig = $this->slotSignature(
                        $src->ocs_division_id,
                        $src->building_id,
                        $src->room_id,
                        $src->faculty_id,
                        (string) $src->start_time,
                        (string) $src->end_time,
                        TaskTypeOption::normalizeCode($src->task_type),
                    );
                    if (isset($existingKeys[$sig])) {
                        $skipped++;

                        continue;
                    }
                    $existingKeys[$sig] = true;
                }

                $cloned = OcsSlot::query()->create([
                    'ocs_division_id' => $src->ocs_division_id,
                    'schedule_date' => $targetDate,
                    'weekday' => $weekday,
                    'campus_id' => $src->campus_id,
                    'building_id' => $src->building_id,
                    'room_id' => $src->room_id,
                    'batch_id' => $src->batch_id,
                    'batch_display' => $src->batch_display,
                    'short_class_label' => $src->short_class_label,
                    'faculty_id' => $src->faculty_id,
                    'subject' => $src->subject,
                    'task_type' => TaskTypeOption::normalizeCode($src->task_type),
                    'is_self_study' => (bool) $src->is_self_study,
                    'execution_campus_id' => $src->execution_campus_id ?? $src->campus_id,
                    'start_time' => $src->start_time,
                    'end_time' => $src->end_time,
                    'duration_minutes' => $src->duration_minutes,
                    'slot_order' => $src->slot_order,
                    'day_rule' => $src->day_rule,
                    'status' => ScheduleStatus::DRAFT->value,
                    'has_unpublished_changes' => true,
                    'last_change_note' => "Cloned from {$sourceDate}",
                    'published_at' => null,
                    'published_by' => null,
                    'source' => 'CLONED_SET',
                    'raw_task_label' => $src->raw_task_label,
                    'is_clash_ignored' => false,
                    'clash_summary' => null,
                ]);

                $dpr = $this->syncService->syncSlotWithoutRecompute($cloned);
                if ($dpr !== null) {
                    $dpr->update(['publication_stage' => PublicationStage::DRAFT->value]);
                }
                $created++;
            }

            $roomBreaksCopied = $this->copyDateRoomBreaks(
                sourceDate: $sourceDate,
                targetDate: $targetDate,
                sourceSlots: $sourceSlots,
                existingTargetSlots: $existingTargetSlots,
                divisionId: $divisionId,
                campusId: $campusId,
                buildingCode: $buildingCode,
                mode: $mode,
                actorUserId: $actorUserId,
            );

            $clashSummary = $this->clashService->recomputeForDate($targetDate);

            AuditTrail::query()->create([
                'actor_user_id' => $actorUserId,
                'entity_type' => 'OcsScheduleSet',
                'entity_id' => 0,
                'action' => 'CLONE_SET',
                'new_values' => [
                    'source_date' => $sourceDate,
                    'target_date' => $targetDate,
                    'division_id' => $divisionId,
                    'campus_id' => $campusId,
                    'building_code' => $buildingCode,
                    'mode' => $mode,
                    'force_replace_logged' => $forceReplaceLogged,
                    'created_count' => $created,
                    'skipped_count' => $skipped,
                    'removed_count' => $removed,
                    'room_breaks_copied' => $roomBreaksCopied,
                ],
                'created_at' => now(),
            ]);

            return [
                'source_date' => $sourceDate,
                'target_date' => $targetDate,
                'scope_label' => $this->resolveScopeLabel($divisionId, $campusId, $buildingCode),
                'mode' => $mode,
                'created_count' => $created,
                'skipped_count' => $skipped,
                'removed_count' => $removed,
                'room_breaks_copied' => $roomBreaksCopied,
                'clash_summary' => $clashSummary,
            ];
            });
        });
    }

    /**
     * Clone an entire week (Mon–Sat or Mon–Sun) from a source week start date into a target week start date.
     * Reuses cloneSet() per day, cleanly skipping empty source days and locked target holidays.
     *
     * @return array<string, mixed>
     */
    public function cloneWeek(
        string $sourceWeekStart,
        string $targetWeekStart,
        int $actorUserId,
        ?int $divisionId = null,
        ?int $campusId = null,
        ?string $buildingCode = null,
        string $mode = 'REPLACE_SCOPE',
        bool $forceReplaceLogged = false,
        int $days = 7,
    ): array {
        $dayCount = max(1, min(7, $days));
        $srcBase = Carbon::createFromFormat('Y-m-d', $sourceWeekStart);
        $tgtBase = Carbon::createFromFormat('Y-m-d', $targetWeekStart);
        if (! $srcBase || ! $tgtBase) {
            throw ValidationException::withMessages([
                'source_week_start' => ['Invalid week start date format. Use YYYY-MM-DD.'],
            ]);
        }
        if ((int) abs($srcBase->diffInDays($tgtBase, false)) < $dayCount) {
            throw ValidationException::withMessages([
                'target_week_start' => ['Source and target week ranges cannot overlap. Choose a non-overlapping target week.'],
            ]);
        }

        $totalCreated = 0;
        $totalSkipped = 0;
        $totalRemoved = 0;
        $totalRoomBreaks = 0;
        $dayResults = [];
        $calendarService = app(AcademicCalendarService::class);
        $todayIst = now('Asia/Kolkata')->toDateString();

        for ($offset = 0; $offset < $dayCount; $offset++) {
            $sDate = $srcBase->copy()->addDays($offset)->toDateString();
            $tDate = $tgtBase->copy()->addDays($offset)->toDateString();
            $dayLabel = $srcBase->copy()->addDays($offset)->format('D');

            $sourceSlots = $this->scopeQuery($sDate, $divisionId, $campusId, $buildingCode)->get(['id', 'campus_id']);
            if ($sourceSlots->isEmpty()) {
                $dayResults[] = [
                    'day' => $dayLabel,
                    'source_date' => $sDate,
                    'target_date' => $tDate,
                    'status' => 'SKIPPED_EMPTY',
                    'reason' => 'No source slots on this day.',
                    'created_count' => 0,
                    'skipped_count' => 0,
                ];

                continue;
            }

            if ($tDate < $todayIst) {
                $dayResults[] = [
                    'day' => $dayLabel,
                    'source_date' => $sDate,
                    'target_date' => $tDate,
                    'status' => 'SKIPPED_PAST',
                    'reason' => 'Past target date skipped (mid-week clone only fills today or upcoming dates).',
                    'created_count' => 0,
                    'skipped_count' => $sourceSlots->count(),
                ];
                $totalSkipped += $sourceSlots->count();

                continue;
            }

            $checkCampusIds = $campusId !== null
                ? [$campusId]
                : $sourceSlots->pluck('campus_id')->filter()->map(static fn ($id): int => (int) $id)->unique()->values()->all();
            $lockedHoliday = null;
            foreach ($checkCampusIds as $cid) {
                $h = $calendarService->activeDayOnDate($tDate, $cid);
                if ($h !== null && $h->blocksSchedule()) {
                    $lockedHoliday = $h;
                    break;
                }
            }
            if ($lockedHoliday !== null) {
                $dayResults[] = [
                    'day' => $dayLabel,
                    'source_date' => $sDate,
                    'target_date' => $tDate,
                    'status' => 'SKIPPED_HOLIDAY',
                    'reason' => "{$lockedHoliday->day_type}: {$lockedHoliday->title}",
                    'created_count' => 0,
                    'skipped_count' => $sourceSlots->count(),
                ];
                $totalSkipped += $sourceSlots->count();

                continue;
            }

            try {
                $res = $this->cloneSet(
                    sourceDate: $sDate,
                    targetDate: $tDate,
                    actorUserId: $actorUserId,
                    divisionId: $divisionId,
                    campusId: $campusId,
                    buildingCode: $buildingCode,
                    mode: $mode,
                    forceReplaceLogged: $forceReplaceLogged,
                );
                $totalCreated += (int) $res['created_count'];
                $totalSkipped += (int) $res['skipped_count'];
                $totalRemoved += (int) $res['removed_count'];
                $totalRoomBreaks += (int) ($res['room_breaks_copied'] ?? 0);
                $dayResults[] = [
                    'day' => $dayLabel,
                    'source_date' => $sDate,
                    'target_date' => $tDate,
                    'status' => 'CLONED',
                    'reason' => null,
                    'created_count' => (int) $res['created_count'],
                    'skipped_count' => (int) $res['skipped_count'],
                    'removed_count' => (int) $res['removed_count'],
                    'room_breaks_copied' => (int) ($res['room_breaks_copied'] ?? 0),
                ];
            } catch (ValidationException $e) {
                $firstMsg = collect($e->errors())->flatten()->first() ?: 'Skipped due to validation lock.';
                $dayResults[] = [
                    'day' => $dayLabel,
                    'source_date' => $sDate,
                    'target_date' => $tDate,
                    'status' => 'SKIPPED_CONFLICT',
                    'reason' => (string) $firstMsg,
                    'created_count' => 0,
                    'skipped_count' => $sourceSlots->count(),
                ];
                $totalSkipped += $sourceSlots->count();
            }
        }

        AuditTrail::query()->create([
            'actor_user_id' => $actorUserId,
            'entity_type' => 'OcsScheduleSet',
            'entity_id' => 0,
            'action' => 'CLONE_WEEK',
            'new_values' => [
                'source_week_start' => $sourceWeekStart,
                'target_week_start' => $targetWeekStart,
                'days' => $dayCount,
                'division_id' => $divisionId,
                'campus_id' => $campusId,
                'building_code' => $buildingCode,
                'mode' => $mode,
                'force_replace_logged' => $forceReplaceLogged,
                'created_count' => $totalCreated,
                'skipped_count' => $totalSkipped,
                'removed_count' => $totalRemoved,
                'room_breaks_copied' => $totalRoomBreaks,
            ],
            'created_at' => now(),
        ]);

        return [
            'source_week_start' => $sourceWeekStart,
            'target_week_start' => $targetWeekStart,
            'days_requested' => $dayCount,
            'scope_label' => $this->resolveScopeLabel($divisionId, $campusId, $buildingCode),
            'mode' => $mode,
            'created_count' => $totalCreated,
            'skipped_count' => $totalSkipped,
            'removed_count' => $totalRemoved,
            'room_breaks_copied' => $totalRoomBreaks,
            'day_results' => $dayResults,
        ];
    }

    /**
     * Copy date-specific RoomBreakSlot rows from `$sourceDate` to `$targetDate` for the cloned scope.
     * Editing or deleting a copied room break on `$targetDate` never impacts `$sourceDate` or past dates.
     *
     * @param  Collection<int, OcsSlot>  $sourceSlots
     * @param  Collection<int, OcsSlot>  $existingTargetSlots
     */
    private function copyDateRoomBreaks(
        string $sourceDate,
        string $targetDate,
        Collection $sourceSlots,
        Collection $existingTargetSlots,
        ?int $divisionId,
        ?int $campusId,
        ?string $buildingCode,
        string $mode,
        int $actorUserId,
    ): int {
        if (! Schema::hasTable('room_break_slots')) {
            return 0;
        }

        $roomIdSet = $sourceSlots->pluck('room_id')
            ->concat($existingTargetSlots->pluck('room_id'))
            ->filter()
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $extraRoomIds = [];
        if ($buildingCode !== null && trim($buildingCode) !== '') {
            $bQuery = Building::query()->whereRaw('UPPER(code) = ?', [strtoupper(trim($buildingCode))]);
            if ($campusId !== null && $campusId > 0) {
                $bQuery->where('campus_id', $campusId);
            }
            $bIds = $bQuery->pluck('id')->all();
            if ($bIds !== []) {
                $extraRoomIds = Room::query()->whereIn('building_id', $bIds)->pluck('id')->map(static fn ($id): int => (int) $id)->all();
            }
        } elseif ($campusId !== null && $campusId > 0 && ($divisionId === null || $divisionId <= 0)) {
            $extraRoomIds = Room::query()->where('campus_id', $campusId)->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        }

        $scopedRoomIds = array_values(array_unique(array_merge($roomIdSet, $extraRoomIds)));
        if ($scopedRoomIds === []) {
            return 0;
        }

        $sourceBreaks = DateFilter::eq(
            RoomBreakSlot::query()
                ->where('is_active', true)
                ->whereIn('room_id', $scopedRoomIds),
            'schedule_date',
            $sourceDate,
        )->orderBy('start_time')->get();

        // Only clear target-date room breaks in REPLACE_SCOPE when cloning a full campus or full building
        // (or when source actually defines breaks for the target rooms) so single-division clones never wipe
        // another division's room breaks on shared rooms.
        $isDivisionOnlyClone = $divisionId !== null && $divisionId > 0 && ($buildingCode === null || trim($buildingCode) === '');
        if ($mode === 'REPLACE_SCOPE' && ! $isDivisionOnlyClone) {
            DateFilter::eq(
                RoomBreakSlot::query()
                    ->where('is_active', true)
                    ->whereIn('room_id', $scopedRoomIds),
                'schedule_date',
                $targetDate,
            )->update(['is_active' => false]);
        }

        if ($sourceBreaks->isEmpty()) {
            return 0;
        }

        $existingTargetSigs = [];
        if ($mode !== 'REPLACE_SCOPE') {
            $targetExisting = DateFilter::eq(
                RoomBreakSlot::query()
                    ->where('is_active', true)
                    ->whereIn('room_id', $scopedRoomIds),
                'schedule_date',
                $targetDate,
            )->get();
            foreach ($targetExisting as $tb) {
                $existingTargetSigs[sprintf(
                    '%d|%s|%s|%s',
                    (int) $tb->room_id,
                    strtoupper((string) $tb->break_kind),
                    substr((string) $tb->start_time, 0, 5),
                    substr((string) $tb->end_time, 0, 5),
                )] = true;
            }
        }

        $copied = 0;
        foreach ($sourceBreaks as $sb) {
            $start = substr((string) $sb->start_time, 0, 5);
            $end = substr((string) $sb->end_time, 0, 5);
            $sig = sprintf('%d|%s|%s|%s', (int) $sb->room_id, strtoupper((string) $sb->break_kind), $start, $end);
            if (isset($existingTargetSigs[$sig])) {
                continue;
            }
            $existingTargetSigs[$sig] = true;

            $match = DateFilter::eq(
                RoomBreakSlot::query()
                    ->where('room_id', $sb->room_id)
                    ->where('break_kind', $sb->break_kind)
                    ->where('start_time', $start)
                    ->where('end_time', $end),
                'schedule_date',
                $targetDate,
            )->first();

            $attrs = [
                'campus_id' => $sb->campus_id,
                'building_id' => $sb->building_id,
                'label' => $sb->label,
                'duration_minutes' => (int) $sb->duration_minutes,
                'is_active' => true,
                'created_by_user_id' => $actorUserId,
            ];

            if ($match !== null) {
                $match->update($attrs);
            } else {
                RoomBreakSlot::query()->create(array_merge([
                    'room_id' => $sb->room_id,
                    'schedule_date' => $targetDate,
                    'break_kind' => strtoupper((string) $sb->break_kind),
                    'start_time' => $start,
                    'end_time' => $end,
                ], $attrs));
            }
            $copied++;
        }

        return $copied;
    }

    /**
     * Parse an edited schedule text set, validate every row cleanly, preview diff (dry_run) or apply to DRAFT,
     * optionally triggering SchedulePublicationService immediately when publish_stage is requested by Admin.
     *
     * @return array<string, mixed>
     */
    public function applyTextSet(
        string $targetDate,
        string $rawText,
        int $actorUserId,
        ?int $divisionId = null,
        ?int $campusId = null,
        ?string $buildingCode = null,
        string $mode = 'REPLACE_SCOPE',
        bool $dryRun = false,
        bool $forceReplaceLogged = false,
        ?PublicationStage $publishStage = null,
    ): array {
        $parsed = $this->parseLines(
            rawText: $rawText,
            divisionId: $divisionId,
            campusId: $campusId,
            buildingCode: $buildingCode,
        );

        if ($parsed['errors'] !== []) {
            throw ValidationException::withMessages([
                'raw_text' => array_map(
                    fn (array $e): string => "Line {$e['line']}: {$e['message']}",
                    $parsed['errors'],
                ),
            ]);
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $parsed['rows'];
        if ($rows === []) {
            throw ValidationException::withMessages([
                'raw_text' => ['No valid schedule rows found in the provided text.'],
            ]);
        }

        /** @var Collection<int, OcsSlot> $existingSlots */
        $existingSlots = $this->scopeQuery($targetDate, $divisionId, $campusId, $buildingCode)
            ->get()
            ->keyBy('id');

        $seenRefIds = [];
        $matchedExistingIds = [];
        $plannedCreates = 0;
        $plannedUpdates = 0;

        foreach ($rows as $row) {
            $refId = $row['ref_id'];
            if ($refId !== null) {
                if (isset($seenRefIds[$refId])) {
                    throw ValidationException::withMessages([
                        'raw_text' => ["Duplicate slot reference #{$refId} found on line {$row['line']}."],
                    ]);
                }
                $seenRefIds[$refId] = true;
            }

            if ($refId !== null && $existingSlots->has($refId)) {
                $matchedExistingIds[$refId] = true;
                $plannedUpdates++;
            } else {
                $plannedCreates++;
            }
        }

        $nowIst = now('Asia/Kolkata');
        $modifiedStartedSlots = collect();
        foreach ($rows as $row) {
            $refId = $row['ref_id'];
            if ($refId === null || ! $existingSlots->has($refId)) {
                continue;
            }
            /** @var OcsSlot $existing */
            $existing = $existingSlots->get($refId);
            if (! $existing->hasStartedInIst($nowIst)) {
                continue;
            }
            $fieldChanged = (int) $existing->ocs_division_id !== (int) $row['ocs_division_id']
                || (int) $existing->campus_id !== (int) $row['campus_id']
                || (int) $existing->building_id !== (int) $row['building_id']
                || (int) ($existing->room_id ?? 0) !== (int) ($row['room_id'] ?? 0)
                || (int) ($existing->faculty_id ?? 0) !== (int) ($row['faculty_id'] ?? 0)
                || (int) ($existing->execution_campus_id ?? $existing->campus_id) !== (int) ($row['execution_campus_id'] ?? $row['campus_id'])
                || trim((string) ($existing->batch_display ?? '')) !== trim((string) ($row['batch_display'] ?? ''))
                || trim((string) ($existing->short_class_label ?? '')) !== trim((string) ($row['short_class_label'] ?? ''))
                || trim((string) ($existing->subject ?? '')) !== trim((string) ($row['subject'] ?? ''))
                || TaskTypeOption::normalizeCode($existing->task_type) !== TaskTypeOption::normalizeCode($row['task_type'])
                || substr((string) $existing->start_time, 0, 5) !== substr((string) $row['start_time'], 0, 5)
                || substr((string) $existing->end_time, 0, 5) !== substr((string) $row['end_time'], 0, 5);
            if ($fieldChanged) {
                $modifiedStartedSlots->push($existing);
            }
        }
        $this->assertNoStartedSlots($modifiedStartedSlots, 'Update target date slots');

        $todayIst = $nowIst->toDateString();
        if (! $dryRun && $targetDate < $todayIst) {
            throw ValidationException::withMessages([
                'target_date' => ['Cannot bulk-apply schedule changes to a past date.'],
            ]);
        }

        if ($targetDate === $todayIst) {
            foreach ($rows as $row) {
                $refId = $row['ref_id'];
                if ($refId !== null && $existingSlots->has($refId)) {
                    continue;
                }
                $rowStart = substr((string) $row['start_time'], 0, 5);
                if (preg_match('/^\d{2}:\d{2}$/', $rowStart) === 1 && $rowStart <= $nowIst->format('H:i')) {
                    throw ValidationException::withMessages([
                        'raw_text' => ["Cannot add a new slot starting at {$rowStart} on today's date because that time has already passed (IST)."],
                    ]);
                }
            }
        }

        $unmatchedExisting = $mode === 'REPLACE_SCOPE'
            ? $existingSlots->reject(fn (OcsSlot $slot): bool => isset($matchedExistingIds[$slot->id]))
            : collect();

        if ($mode === 'REPLACE_SCOPE') {
            $this->assertNoStartedSlots($unmatchedExisting, 'Remove unmatched slots on target date');
        }

        if ($mode === 'REPLACE_SCOPE' && ! $forceReplaceLogged) {
            $this->assertNoLoggedTasks($unmatchedExisting, 'Remove unmatched slots on target date');
        }

        $replacedSlotIds = $mode === 'REPLACE_SCOPE'
            ? $existingSlots->keys()->map(fn ($id): int => (int) $id)->values()->all()
            : array_keys($matchedExistingIds);

        if ($dryRun) {
            return [
                'dry_run' => true,
                'target_date' => $targetDate,
                'scope_label' => $this->resolveScopeLabel($divisionId, $campusId, $buildingCode),
                'mode' => $mode,
                'parsed_lines' => count($rows),
                'to_create' => $plannedCreates,
                'to_update' => $plannedUpdates,
                'to_remove' => $unmatchedExisting->count(),
                'clash_summary' => $this->clashService->predictDryRunOverlaps($targetDate, $rows, $replacedSlotIds),
                'errors' => [],
            ];
        }

        $applyClash = $this->clashService->predictDryRunOverlaps($targetDate, $rows, $replacedSlotIds);
        if ((int) ($applyClash['planned_fac_clash_tasks'] ?? 0) > 0) {
            $sample = implode(' | ', array_slice($applyClash['planned_fac_preview'] ?? [], 0, 3));
            throw ValidationException::withMessages([
                'raw_text' => [
                    'Teacher time overlap blocked: a faculty member cannot be assigned to two places at the same time.'
                    .($sample !== '' ? " ({$sample})" : ''),
                ],
            ]);
        }

        $this->assertTargetDateNotLocked(
            $targetDate,
            $divisionId,
            $campusId,
            $buildingCode,
            array_map(static fn (array $r): int => (int) ($r['campus_id'] ?? 0), $rows),
        );

        $targetCarbon = Carbon::createFromFormat('Y-m-d', $targetDate);
        $weekday = $targetCarbon ? $targetCarbon->dayOfWeekIso : 1;

        $result = \Illuminate\Support\Facades\Cache::lock("ocs_slot_write_{$targetDate}", 10)->block(5, fn (): array => DB::transaction(function () use (
            $rows,
            $existingSlots,
            $unmatchedExisting,
            $targetDate,
            $weekday,
            $mode,
            $actorUserId,
            $divisionId,
            $campusId,
            $buildingCode,
        ): array {
            $created = 0;
            $updated = 0;
            $removed = 0;

            foreach ($rows as $row) {
                $startTime = $row['start_time'];
                $endTime = $row['end_time'];
                $duration = $this->clashService->toMinutes($endTime) - $this->clashService->toMinutes($startTime);
                $refId = $row['ref_id'];

                $payload = [
                    'ocs_division_id' => $row['ocs_division_id'],
                    'schedule_date' => $targetDate,
                    'weekday' => $weekday,
                    'campus_id' => $row['campus_id'],
                    'building_id' => $row['building_id'],
                    'room_id' => $row['room_id'],
                    'faculty_id' => $row['faculty_id'],
                    'batch_id' => $row['batch_id'] ?? null,
                    'batch_display' => $row['batch_display'],
                    'short_class_label' => $row['short_class_label'],
                    'subject' => $row['subject'] ?? $row['faculty_subject'],
                    'task_type' => $row['task_type'],
                    'execution_campus_id' => $row['execution_campus_id'],
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                    'duration_minutes' => $duration,
                    'status' => ScheduleStatus::DRAFT->value,
                    'has_unpublished_changes' => true,
                    'last_change_note' => 'Updated via Text Set',
                    'published_at' => null,
                    'published_by' => null,
                    'source' => 'TEXT_EDITOR',
                ];

                if ($refId !== null && $existingSlots->has($refId)) {
                    /** @var OcsSlot $slot */
                    $slot = $existingSlots->get($refId);
                    if ($slot->faculty_id !== $row['faculty_id']) {
                        $prevFacSubj = (string) ($slot->faculty?->subject ?? '');
                        $prevSlotSubj = (string) ($slot->subject ?? '');
                        $submitted = (string) ($row['subject'] ?? '');
                        if (
                            $submitted === ''
                            || strcasecmp($submitted, $prevSlotSubj) === 0
                            || strcasecmp($submitted, $prevFacSubj) === 0
                        ) {
                            $payload['subject'] = $row['faculty_subject'];
                        }
                    }
                    if ((int) $slot->campus_id !== (int) $row['campus_id']) {
                        $payload['planned_dsp_lecture_id'] = null;
                        $payload['topic_name'] = null;
                    }
                    $slotChanged = (int) $slot->ocs_division_id !== (int) $payload['ocs_division_id']
                        || (int) $slot->campus_id !== (int) $payload['campus_id']
                        || (int) $slot->building_id !== (int) $payload['building_id']
                        || (int) ($slot->room_id ?? 0) !== (int) ($payload['room_id'] ?? 0)
                        || (int) ($slot->faculty_id ?? 0) !== (int) ($payload['faculty_id'] ?? 0)
                        || (int) ($slot->execution_campus_id ?? $slot->campus_id) !== (int) ($payload['execution_campus_id'] ?? $payload['campus_id'])
                        || trim((string) ($slot->batch_display ?? '')) !== trim((string) ($payload['batch_display'] ?? ''))
                        || trim((string) ($slot->short_class_label ?? '')) !== trim((string) ($payload['short_class_label'] ?? ''))
                        || trim((string) ($slot->subject ?? '')) !== trim((string) ($payload['subject'] ?? ''))
                        || TaskTypeOption::normalizeCode($slot->task_type) !== TaskTypeOption::normalizeCode($payload['task_type'])
                        || substr((string) $slot->start_time, 0, 5) !== substr((string) $payload['start_time'], 0, 5)
                        || substr((string) $slot->end_time, 0, 5) !== substr((string) $payload['end_time'], 0, 5);
                    if (! $slotChanged) {
                        $updated++;
                        continue;
                    }
                    $slot->update($payload);
                    $updated++;
                } else {
                    $slot = OcsSlot::query()->create(array_merge($payload, [
                        'day_rule' => 'DAILY',
                        'is_clash_ignored' => false,
                        'clash_summary' => null,
                    ]));
                    $created++;
                }

                $dpr = $this->syncService->syncSlotWithoutRecompute($slot->fresh());
                if ($dpr !== null) {
                    $dpr->update(['publication_stage' => PublicationStage::DRAFT->value]);
                }
            }

            if ($mode === 'REPLACE_SCOPE') {
                foreach ($unmatchedExisting as $staleSlot) {
                    $this->syncService->deleteSlotWithoutRecompute($staleSlot);
                    $removed++;
                }
            }

            $clashSummary = $this->clashService->recomputeForDate($targetDate);

            AuditTrail::query()->create([
                'actor_user_id' => $actorUserId,
                'entity_type' => 'OcsScheduleSet',
                'entity_id' => 0,
                'action' => 'APPLY_TEXT_SET',
                'new_values' => [
                    'target_date' => $targetDate,
                    'division_id' => $divisionId,
                    'campus_id' => $campusId,
                    'building_code' => $buildingCode,
                    'mode' => $mode,
                    'created_count' => $created,
                    'updated_count' => $updated,
                    'removed_count' => $removed,
                ],
                'created_at' => now(),
            ]);

            return [
                'dry_run' => false,
                'target_date' => $targetDate,
                'scope_label' => $this->resolveScopeLabel($divisionId, $campusId, $buildingCode),
                'mode' => $mode,
                'parsed_lines' => count($rows),
                'created_count' => $created,
                'updated_count' => $updated,
                'removed_count' => $removed,
                'clash_summary' => $clashSummary,
            ];
        }));

        if ($publishStage !== null) {
            $pubCampusId = $campusId;
            if ($pubCampusId === null && $divisionId !== null && $divisionId > 0) {
                $pubCampusId = OcsDivision::query()->find($divisionId)?->campus_id;
            }
            $publication = $this->publicationService->publishForDate(
                scheduleDate: $targetDate,
                stage: $publishStage,
                actorUserId: $actorUserId,
                campusId: $pubCampusId,
                notes: 'Published directly after Schedule Text Set edit',
            );
            $result['publication'] = [
                'id' => $publication->id,
                'stage' => $publication->stage,
                'publish_kind' => $publication->publish_kind,
                'notifications_dispatched' => (bool) ($publication->notifications_dispatched ?? true),
                'scheduled_dispatch_at_ist' => $publication->scheduled_dispatch_at?->copy()->setTimezone('Asia/Kolkata')?->format('h:i A').' IST',
                'slots_count' => $publication->slots_count,
                'tasks_count' => $publication->tasks_count,
                'notified_teachers_count' => $publication->notified_teachers_count,
            ];
        }

        return $result;
    }

    /**
     * @return Builder<OcsSlot>
     */
    private function scopeQuery(
        string $scheduleDate,
        ?int $divisionId,
        ?int $campusId,
        ?string $buildingCode,
    ): Builder {
        $buildingFilter = strtoupper(trim((string) $buildingCode));

        $query = OcsSlot::query()
            ->with(['ocsDivision', 'campus', 'building', 'room', 'faculty', 'executionCampus'])
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->when($divisionId !== null && $divisionId > 0, fn (Builder $q) => $q->where('ocs_division_id', $divisionId))
            ->when($campusId !== null && $campusId > 0, fn (Builder $q) => $q->where('campus_id', $campusId))
            ->when($buildingFilter !== '' && $buildingFilter !== 'ALL', function (Builder $q) use ($buildingFilter): void {
                $q->whereHas('building', fn (Builder $bq) => $bq->whereRaw('UPPER(code) = ?', [$buildingFilter]));
            });

        return DateFilter::eq($query, 'schedule_date', $scheduleDate);
    }

    private function resolveScopeLabel(?int $divisionId, ?int $campusId, ?string $buildingCode): string
    {
        $parts = [];
        if ($divisionId !== null && $divisionId > 0) {
            $div = OcsDivision::query()->find($divisionId);
            $parts[] = $div ? $div->name : "Division #{$divisionId}";
        } elseif ($campusId !== null && $campusId > 0) {
            $campus = Campus::query()->find($campusId);
            $parts[] = $campus ? "{$campus->code} (All Divisions)" : "Campus #{$campusId}";
        } else {
            $parts[] = 'All Divisions';
        }

        $bld = strtoupper(trim((string) $buildingCode));
        if ($bld !== '' && $bld !== 'ALL') {
            $parts[] = "Block {$bld}";
        }

        return implode(' · ', $parts);
    }

    /**
     * @param  Collection<int, OcsSlot>  $slots
     */
    private function assertNoStartedSlots(Collection $slots, string $operationLabel): void
    {
        if ($slots->isEmpty()) {
            return;
        }

        $nowIst = now('Asia/Kolkata');
        $startedCount = $slots->filter(
            static fn (OcsSlot $slot): bool => $slot->hasStartedInIst($nowIst)
        )->count();

        if ($startedCount > 0) {
            throw ValidationException::withMessages([
                'mode' => [
                    "{$operationLabel} aborted because {$startedCount} slot(s) have already started (IST). Slots can only be edited or deleted before the class starts.",
                ],
            ]);
        }
    }

    private function assertNoLoggedTasks(Collection $slots, string $operationLabel): void
    {
        if ($slots->isEmpty()) {
            return;
        }

        $slotIds = $slots->pluck('id')->all();
        $hasShiftSchema = EffectiveSegmentResolver::hasSchema();
        $protectedCount = OcsSlot::query()
            ->whereIn('id', $slotIds)
            ->whereHas('dprTask', function (Builder $q) use ($hasShiftSchema): void {
                $q->whereHas('monitoringLog')
                    ->orWhereHas('eodTeachingLog')
                    ->orWhereHas('objections')
                    ->orWhereHas('dspSessions');
                if ($hasShiftSchema) {
                    $q->orWhere('has_mid_lecture_shift', true)
                        ->orWhereHas('segments')
                        ->orWhereHas('shiftEvents')
                        ->orWhereHas('segmentEodSubmissions');
                }
            })
            ->count();

        if ($protectedCount > 0) {
            throw ValidationException::withMessages([
                'mode' => [
                    "{$operationLabel} aborted because {$protectedCount} slot(s) already contain Floor Monitoring, Evening EOD, Syllabus Tracking, Resolution, or Mid-Lecture Shift history logs. Edit individual #ID lines using MERGE_LINES mode or confirm force override.",
                ],
            ]);
        }
    }

    /**
     * @param  list<int>  $candidateCampusIds
     */
    private function assertTargetDateNotLocked(
        string $targetDate,
        ?int $divisionId,
        ?int $campusId,
        ?string $buildingCode,
        array $candidateCampusIds = [],
    ): void {
        $calendarService = app(AcademicCalendarService::class);
        $ids = [];
        if ($campusId !== null && $campusId > 0) {
            $ids[] = $campusId;
        } elseif ($divisionId !== null && $divisionId > 0) {
            $divCampusId = OcsDivision::query()->whereKey($divisionId)->value('campus_id');
            if ($divCampusId !== null) {
                $ids[] = (int) $divCampusId;
            }
        } elseif ($buildingCode !== null && trim($buildingCode) !== '' && strtoupper(trim($buildingCode)) !== 'ALL') {
            $bldCampusId = Building::query()
                ->whereRaw('UPPER(code) = ?', [strtoupper(trim($buildingCode))])
                ->value('campus_id');
            if ($bldCampusId !== null) {
                $ids[] = (int) $bldCampusId;
            }
        }
        foreach ($candidateCampusIds as $cid) {
            if ($cid > 0) {
                $ids[] = $cid;
            }
        }

        $uniqueIds = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($uniqueIds === []) {
            $uniqueIds = [null];
        }

        foreach ($uniqueIds as $cid) {
            $holiday = $calendarService->activeDayOnDate($targetDate, $cid);
            if ($holiday !== null && $holiday->blocksSchedule()) {
                throw ValidationException::withMessages([
                    'target_date' => [
                        "{$targetDate} is marked as {$holiday->day_type} ({$holiday->title}). Bulk clone/text-set changes on locked holidays are blocked.",
                    ],
                ]);
            }
        }
    }

    /**
     * @return array{
     *   rows: list<array<string, mixed>>,
     *   errors: list<array{line: int, message: string}>
     * }
     */
    private function parseLines(
        string $rawText,
        ?int $divisionId,
        ?int $campusId,
        ?string $buildingCode,
    ): array {
        $campuses = Campus::query()->get();
        $campusByCode = $campuses->keyBy(fn (Campus $c): string => strtoupper($c->code));

        $divisions = OcsDivision::query()->get();
        $divByCode = $divisions->keyBy(fn (OcsDivision $d): string => strtoupper($d->code));
        $divByName = $divisions->keyBy(fn (OcsDivision $d): string => strtoupper(trim($d->name)));
        $scopedDiv = ($divisionId !== null && $divisionId > 0) ? $divisions->firstWhere('id', $divisionId) : null;

        $buildings = Building::query()->get();
        $buildingsByCampus = [];
        foreach ($buildings as $b) {
            $buildingsByCampus[$b->campus_id][strtoupper(trim($b->code))] = $b;
        }

        $rooms = Room::query()->get();
        $roomsByBldExact = [];
        $roomsByBldCompact = [];
        foreach ($rooms as $r) {
            $key = strtoupper(trim($r->room_no));
            $compact = preg_replace('/[\s\-]+/', '', $key) ?: $key;
            $roomsByBldExact[$r->building_id][$key] = $r;
            $roomsByBldCompact[$r->building_id][$compact] = $r;
        }

        $faculties = Faculty::query()->excludeAdminAccounts()->with(['user:id,is_active', 'campusAssignments'])->get();
        $facByCode = $faculties->keyBy(fn (Faculty $f): string => strtoupper(trim($f->faculty_code)));
        $facByEmp = $faculties->filter(fn (Faculty $f): bool => $f->emp_code !== null && trim($f->emp_code) !== '')
            ->keyBy(fn (Faculty $f): string => strtoupper(trim((string) $f->emp_code)));

        $batchesByCampusAndKey = [];
        foreach (Batch::query()->where('is_active', true)->get() as $b) {
            foreach ([$b->name, $b->code] as $candidate) {
                $norm = preg_replace('/\s+/', ' ', strtolower(trim((string) $candidate))) ?: '';
                if ($norm !== '') {
                    $batchesByCampusAndKey[$b->campus_id][$norm] = $b;
                }
            }
        }

        $rawLines = preg_split('/\r\n|\r|\n/', $rawText) ?: [];
        $rows = [];
        $errors = [];

        $bldFilterUpper = strtoupper(trim((string) $buildingCode));

        foreach ($rawLines as $idx => $rawLine) {
            $lineNo = $idx + 1;
            $trimmed = trim($rawLine);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || str_starts_with($trimmed, '//')) {
                continue;
            }

            $parts = str_contains($trimmed, '|')
                ? array_map('trim', explode('|', $trimmed))
                : array_map('trim', explode("\t", $trimmed));

            if (strtoupper($parts[0] ?? '') === 'TIME') {
                continue;
            }

            if (count($parts) < 6) {
                $errors[] = [
                    'line' => $lineNo,
                    'message' => 'Expected at least 6 columns: TIME | DIVISION | BUILDING | ROOM | FACULTY | TASK.',
                ];

                continue;
            }

            $timeParsed = $this->parseTimeRange($parts[0]);
            if ($timeParsed === null) {
                $errors[] = [
                    'line' => $lineNo,
                    'message' => "Invalid TIME '{$parts[0]}'. Use HH:MM-HH:MM with end time after start time.",
                ];

                continue;
            }
            [$startTime, $endTime] = $timeParsed;

            $rawDivToken = strtoupper(trim($parts[1]));
            $slotDivision = null;
            $slotCampusId = null;

            if ($rawDivToken === '' || $rawDivToken === '-') {
                if ($scopedDiv !== null) {
                    $slotDivision = $scopedDiv;
                    $slotCampusId = $scopedDiv->campus_id;
                } elseif ($campusId !== null && $campusId > 0) {
                    $slotCampusId = $campusId;
                }
            } elseif ($divByCode->has($rawDivToken)) {
                $slotDivision = $divByCode->get($rawDivToken);
                $slotCampusId = $slotDivision->campus_id;
            } elseif ($divByName->has($rawDivToken)) {
                $slotDivision = $divByName->get($rawDivToken);
                $slotCampusId = $slotDivision->campus_id;
            } elseif ($campusByCode->has($rawDivToken)) {
                $slotCampusId = $campusByCode->get($rawDivToken)->id;
            }

            if ($slotCampusId === null) {
                $errors[] = [
                    'line' => $lineNo,
                    'message' => "Unknown DIVISION '{$parts[1]}'. Use e.g. PARC_NEET, PARC_JEE, PIRC_NEET, PB_NEET, JPR_NEET.",
                ];

                continue;
            }

            if ($divisionId !== null && $divisionId > 0 && ($slotDivision?->id ?? 0) !== $divisionId) {
                $errors[] = [
                    'line' => $lineNo,
                    'message' => "Division '{$parts[1]}' is outside the selected division scope. Switch to All Divisions to apply cross-division sets.",
                ];

                continue;
            }

            if ($campusId !== null && $campusId > 0 && $slotCampusId !== $campusId) {
                $errors[] = [
                    'line' => $lineNo,
                    'message' => "Campus for '{$parts[1]}' does not match the selected campus filter.",
                ];

                continue;
            }

            $rawBldToken = strtoupper(trim($parts[2]));
            $building = $buildingsByCampus[$slotCampusId][$rawBldToken] ?? null;
            if ($building === null) {
                $errors[] = [
                    'line' => $lineNo,
                    'message' => "Unknown BUILDING '{$parts[2]}' for this campus.",
                ];

                continue;
            }

            if ($bldFilterUpper !== '' && $bldFilterUpper !== 'ALL' && strtoupper($building->code) !== $bldFilterUpper) {
                $errors[] = [
                    'line' => $lineNo,
                    'message' => "Building '{$parts[2]}' is outside selected Block '{$bldFilterUpper}' scope.",
                ];

                continue;
            }

            $rawRoomToken = trim($parts[3]);
            $roomId = null;
            if ($rawRoomToken !== '' && $rawRoomToken !== '-' && strtoupper($rawRoomToken) !== 'NONE') {
                $roomUpper = strtoupper($rawRoomToken);
                $roomCompact = preg_replace('/[\s\-]+/', '', $roomUpper) ?: $roomUpper;
                $roomObj = $roomsByBldExact[$building->id][$roomUpper]
                    ?? $roomsByBldCompact[$building->id][$roomCompact]
                    ?? null;

                if ($roomObj === null) {
                    $errors[] = [
                        'line' => $lineNo,
                        'message' => "Unknown ROOM '{$rawRoomToken}' in building {$building->code}.",
                    ];

                    continue;
                }
                $roomId = $roomObj->id;
            }

            $rawFacToken = trim($parts[4]);
            $facultyId = null;
            $facultySubject = null;
            $facObj = null;
            if ($rawFacToken !== '' && $rawFacToken !== '-' && ! in_array(strtoupper($rawFacToken), ['UNASSIGNED', 'NONE'], true)) {
                $facUpper = strtoupper($rawFacToken);
                $facObj = $facByCode->get($facUpper) ?? $facByEmp->get($facUpper);
                if ($facObj === null) {
                    $errors[] = [
                        'line' => $lineNo,
                        'message' => "Unknown FACULTY code '{$rawFacToken}'.",
                    ];

                    continue;
                }
                if ($facObj->user !== null && ! $facObj->user->is_active) {
                    $errors[] = [
                        'line' => $lineNo,
                        'message' => "Faculty '{$rawFacToken}' is deactivated and cannot be scheduled.",
                    ];

                    continue;
                }
                $facultyId = $facObj->id;
                $facultySubject = $facObj->subject ? trim($facObj->subject) : null;
            }

            $taskType = $this->parseTaskType($parts[5]);
            if ($taskType === null) {
                $errors[] = [
                    'line' => $lineNo,
                    'message' => "Invalid TASK '{$parts[5]}'. Use an active Task Type code (e.g. OFFLINE_CLASS, VIDEO_RECORDING, SMTP, AJC, TPF).",
                ];

                continue;
            }

            $batchDisplay = $this->nullIfDash($parts[6] ?? null);
            $shortLabel = $this->nullIfDash($parts[7] ?? null);
            $subject = $this->nullIfDash($parts[8] ?? null);

            $execCampusToken = strtoupper(trim((string) ($parts[9] ?? '')));
            $execCampusId = $slotCampusId;
            if ($execCampusToken !== '' && $execCampusToken !== '-') {
                if (! $campusByCode->has($execCampusToken)) {
                    $errors[] = [
                        'line' => $lineNo,
                        'message' => "Unknown EXEC_CAMPUS '{$parts[9]}'. Use e.g. PARC, PIRC, PB, JPR.",
                    ];

                    continue;
                }
                $execCampusId = $campusByCode->get($execCampusToken)->id;
            }

            if ($facObj !== null && (! $facObj->isVisibleInCampus($slotCampusId) || ! $facObj->isVisibleInCampus($execCampusId))) {
                $errors[] = [
                    'line' => $lineNo,
                    'message' => "Faculty '{$facObj->faculty_code}' is wing-scoped and not enabled for this campus.",
                ];

                continue;
            }

            $refId = null;
            $rawRef = trim((string) ($parts[10] ?? ''));
            if ($rawRef !== '' && $rawRef !== '-' && strtoupper($rawRef) !== '#NEW' && strtoupper($rawRef) !== 'NEW') {
                $stripped = ltrim($rawRef, '#');
                if (! ctype_digit($stripped) || (int) $stripped <= 0) {
                    $errors[] = [
                        'line' => $lineNo,
                        'message' => "Invalid SLOT_REF '{$rawRef}'. Use #ID or omit for new lines.",
                    ];

                    continue;
                }
                $refId = (int) $stripped;
            }

            $batchNorm = $batchDisplay ? (preg_replace('/\s+/', ' ', strtolower(trim($batchDisplay))) ?: '') : '';
            $matchedBatch = $batchNorm !== '' ? ($batchesByCampusAndKey[$slotCampusId][$batchNorm] ?? null) : null;

            $rows[] = [
                'line' => $lineNo,
                'ref_id' => $refId,
                'ocs_division_id' => $slotDivision?->id,
                'campus_id' => $slotCampusId,
                'building_id' => $building->id,
                'room_id' => $roomId,
                'faculty_id' => $facultyId,
                'faculty_subject' => $facultySubject,
                'task_type' => $taskType,
                'batch_id' => $matchedBatch?->id,
                'batch_display' => $matchedBatch ? $matchedBatch->name : ($batchDisplay ? mb_substr($batchDisplay, 0, 128) : null),
                'short_class_label' => ($shortLabel ?: $matchedBatch?->short_class_label) ? mb_substr((string) ($shortLabel ?: $matchedBatch?->short_class_label), 0, 64) : null,
                'subject' => $subject ? mb_substr($subject, 0, 64) : null,
                'execution_campus_id' => $execCampusId,
                'start_time' => $startTime,
                'end_time' => $endTime,
            ];
        }

        return [
            'rows' => $rows,
            'errors' => $errors,
        ];
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function parseTimeRange(string $token): ?array
    {
        $normalized = str_replace(['–', '—', ' to ', ' TO '], '-', trim($token));
        $parts = array_map('trim', explode('-', $normalized));
        if (count($parts) !== 2) {
            return null;
        }

        $s = $this->normalizeTime($parts[0]);
        $e = $this->normalizeTime($parts[1]);
        if ($s === null || $e === null || $s >= $e) {
            return null;
        }

        return [$s, $e];
    }

    private function normalizeTime(string $raw): ?string
    {
        if (! preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', trim($raw), $m)) {
            return null;
        }
        $h = (int) $m[1];
        $min = (int) $m[2];
        if ($h < 0 || $h > 23 || $min < 0 || $min > 59) {
            return null;
        }

        return sprintf('%02d:%02d:00', $h, $min);
    }

    private function parseTaskType(string $raw): ?string
    {
        TaskTypeOption::ensureDefaults();
        $upper = strtoupper(trim($raw));
        if ($upper === '') {
            return null;
        }

        $catalog = TaskTypeOption::catalog();
        $normalizedKey = trim(preg_replace('/[^A-Z0-9_]+/', '_', $upper) ?: '', '_');

        if ($normalizedKey !== '' && isset($catalog[$normalizedKey]) && $catalog[$normalizedKey]['is_active']) {
            return $normalizedKey;
        }

        foreach ($catalog as $code => $entry) {
            if (! $entry['is_active']) {
                continue;
            }
            if (strtoupper(trim((string) $entry['name'])) === $upper) {
                return $code;
            }
        }

        $alias = match ($upper) {
            'CLASS', 'OFFLINE', 'OFFLINE CLASS' => 'OFFLINE_CLASS',
            'REC', 'RECORDING', 'VIDEO', 'VIDEO RECORDING', 'STUDIO' => 'VIDEO_RECORDING',
            'DC', 'DOUBT', 'DOUBT CLEARING' => 'DOUBT_CLEARING',
            'SMTP' => 'SMTP',
            'AJC' => 'AJC',
            'TPF' => 'TPF',
            'SMDP' => 'SMDP',
            'OTHER', 'OTHER DUTY' => 'OTHER_DUTY',
            default => null,
        };

        if ($alias !== null && ($catalog[$alias]['is_active'] ?? true)) {
            return $alias;
        }

        return null;
    }

    private function sanitizeCell(?string $val): string
    {
        $clean = trim(str_replace(["\r", "\n", '|'], [' ', ' ', '/'], (string) $val));

        return $clean !== '' ? $clean : '-';
    }

    private function nullIfDash(?string $val): ?string
    {
        $trimmed = trim((string) $val);

        return ($trimmed === '' || $trimmed === '-') ? null : $trimmed;
    }

    private function slotSignature(
        ?int $divisionId,
        int $buildingId,
        ?int $roomId,
        ?int $facultyId,
        string $startTime,
        string $endTime,
        string $taskType,
    ): string {
        return implode(':', [
            (string) ($divisionId ?? 0),
            (string) $buildingId,
            (string) ($roomId ?? 0),
            (string) ($facultyId ?? 0),
            substr($startTime, 0, 5),
            substr($endTime, 0, 5),
            $taskType,
        ]);
    }
}
