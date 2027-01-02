<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Batch;
use App\Models\DspLecture;
use App\Models\DspLectureSession;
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
            $minsRaw = $isNumericFirst ? ($parts[4] ?? null) : ($parts[3] ?? null);
            $weekRaw = $isNumericFirst ? ($parts[5] ?? null) : ($parts[4] ?? null);
            $days = max(1, (int) preg_replace('/\D+/', '', (string) $daysRaw) ?: 1);
            $parsedMins = ($minsRaw !== null && trim((string) $minsRaw) !== '')
                ? max(20, min(600, (int) preg_replace('/\D+/', '', (string) $minsRaw) ?: 0))
                : null;
            $parsedWeek = ($weekRaw !== null && trim((string) $weekRaw) !== '')
                ? max(1, min(104, (int) preg_replace('/\D+/', '', (string) $weekRaw) ?: 0))
                : null;

            if ($topic === '') {
                continue;
            }
            $row = [
                'lecture_no' => $lecNo,
                'topic_name' => substr($topic, 0, 160),
                'subtopic' => ($subtopic !== null && $subtopic !== '') ? substr($subtopic, 0, 255) : null,
                'topic_planned_days' => $days,
                'planned_sessions' => $days,
            ];
            if ($parsedMins !== null && $parsedMins > 0) {
                $row['planned_minutes'] = $parsedMins;
            }
            if ($parsedWeek !== null && $parsedWeek > 0) {
                $row['week_no'] = $parsedWeek;
            }
            $rows[] = $row;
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
        string $status = 'ACTIVE',
        ?int $submittedByFacultyId = null,
        ?int $ownerFacultyId = null,
        ?int $defaultMinutesPerLecture = null,
        ?string $targetEndDate = null,
        ?string $classLabel = null,
        bool $isMasterPlan = false,
        ?int $masterPlanId = null,
    ): DspPlan {
        $resolvedDefaultMins = $defaultMinutesPerLecture !== null && $defaultMinutesPerLecture > 0
            ? max(20, min(240, $defaultMinutesPerLecture))
            : DspTrackingEngineService::defaultPeriodMinutesForCampus($campusId);
        $hasPlanCols = Schema::hasColumn('dsp_plans', 'default_minutes_per_lecture');
        $hasMasterCols = Schema::hasColumn('dsp_plans', 'is_master_plan');
        $hasLecCols = Schema::hasColumn('dsp_lectures', 'planned_sessions');
        $hasRichLecCols = Schema::hasColumn('dsp_lectures', 'topics_json') && Schema::hasColumn('dsp_lectures', 'lecture_name');

        $resolvedClassLabel = $classLabel !== null && trim($classLabel) !== '' ? trim($classLabel) : null;
        if ($resolvedClassLabel === null && $batchId !== null) {
            $batchRow = Batch::query()->find($batchId, ['id', 'short_class_label']);
            if ($batchRow !== null && trim((string) $batchRow->short_class_label) !== '') {
                $resolvedClassLabel = trim((string) $batchRow->short_class_label);
            }
        }

        $plan = DB::transaction(function () use (
            $campusId,
            $batchId,
            $batchDisplay,
            $subject,
            $title,
            $startDate,
            $lectures,
            $actorUserId,
            $status,
            $submittedByFacultyId,
            $ownerFacultyId,
            $resolvedDefaultMins,
            $targetEndDate,
            $resolvedClassLabel,
            $isMasterPlan,
            $masterPlanId,
            $hasPlanCols,
            $hasMasterCols,
            $hasLecCols,
            $hasRichLecCols
        ): DspPlan {
            $defaultMinutesPerLecture = $resolvedDefaultMins;
            $payload = [
                'campus_id' => $campusId,
                'batch_id' => $isMasterPlan ? null : $batchId,
                'batch_display' => trim($batchDisplay),
                'subject' => trim($subject),
                'title' => trim($title),
                'start_date' => $startDate,
                'total_lectures' => count($lectures),
                'total_planned_days' => count($lectures),
                'status' => $status,
                'uploaded_by_user_id' => $actorUserId,
            ];
            if ($submittedByFacultyId !== null && Schema::hasColumn('dsp_plans', 'submitted_by_faculty_id')) {
                $payload['submitted_by_faculty_id'] = $submittedByFacultyId;
            }
            if ($hasPlanCols) {
                $payload['owner_faculty_id'] = $isMasterPlan ? null : $ownerFacultyId;
                $payload['default_minutes_per_lecture'] = max(20, min(240, $defaultMinutesPerLecture));
                $payload['target_end_date'] = $targetEndDate;
            }
            if ($hasMasterCols) {
                $payload['class_label'] = $resolvedClassLabel;
                $payload['is_master_plan'] = $isMasterPlan;
                $payload['master_plan_id'] = $isMasterPlan ? null : $masterPlanId;
            }
            $plan = DspPlan::query()->create($payload);

            $cursor = Carbon::parse($startDate, 'Asia/Kolkata');
            $dayIndex = 1;
            usort($lectures, static fn (array $a, array $b): int => $a['lecture_no'] <=> $b['lecture_no']);

            foreach ($lectures as $lec) {
                $plannedSess = max(1, (int) ($lec['planned_sessions'] ?? $lec['topic_planned_days'] ?? 1));
                $plannedDays = max(1, (int) ($lec['topic_planned_days'] ?? $plannedSess));
                if ($dayIndex > 1) {
                    $cursor->addDay();
                    if ($cursor->isSunday()) {
                        $cursor->addDay();
                    }
                }
                $lecStart = $cursor->toDateString();
                for ($s = 1; $s < $plannedDays; $s++) {
                    $cursor->addDay();
                    if ($cursor->isSunday()) {
                        $cursor->addDay();
                    }
                }
                $nodeBudget = 250;
                $normalizedTopics = is_array($lec['topics'] ?? null)
                    ? $this->normalizeTopicNodes($lec['topics'], 0, $nodeBudget)
                    : [];
                $lecNameRaw = isset($lec['lecture_name']) ? trim((string) $lec['lecture_name']) : '';
                $derivedTopicName = $normalizedTopics !== []
                    ? implode(', ', array_map(static fn (array $x): string => $x['topic'], $normalizedTopics))
                    : (trim((string) ($lec['topic_name'] ?? '')) !== '' ? trim((string) $lec['topic_name']) : $lecNameRaw);
                $flatDescendants = $this->collectDescendantNames($normalizedTopics);
                $derivedSubtopic = $flatDescendants !== []
                    ? implode(', ', $flatDescendants)
                    : (isset($lec['subtopic']) ? trim((string) $lec['subtopic']) : '');
                if ($normalizedTopics === [] && $derivedTopicName !== '') {
                    $normalizedTopics = [[
                        'topic' => substr($derivedTopicName, 0, 160),
                        'subtopics' => $derivedSubtopic !== '' ? array_values(array_filter(array_map('trim', explode(',', $derivedSubtopic)))) : [],
                        'children' => [],
                    ]];
                }
                if ($derivedTopicName === '') {
                    $derivedTopicName = 'Lecture '.(int) $lec['lecture_no'];
                }

                $lecData = [
                    'dsp_plan_id' => $plan->id,
                    'lecture_no' => (int) $lec['lecture_no'],
                    'topic_name' => substr($derivedTopicName, 0, 160),
                    'subtopic' => $derivedSubtopic !== '' ? substr($derivedSubtopic, 0, 255) : null,
                    'topic_planned_days' => $plannedDays,
                    'planned_day_index' => $dayIndex,
                    'planned_date' => $cursor->toDateString(),
                ];
                if ($hasRichLecCols) {
                    $lecData['lecture_name'] = $lecNameRaw !== '' ? substr($lecNameRaw, 0, 180) : null;
                    $lecData['topics_json'] = $normalizedTopics;
                }
                if ($hasLecCols) {
                    $lecData['planned_sessions'] = $plannedSess;
                    $lecData['planned_minutes'] = max(20, (int) ($lec['planned_minutes'] ?? ($plannedSess * max(20, $defaultMinutesPerLecture))));
                    $lecData['week_no'] = isset($lec['week_no']) && $lec['week_no'] !== null ? max(1, (int) $lec['week_no']) : null;
                    $lecData['planned_start_date'] = $lecStart;
                    $lecData['planned_end_date'] = $cursor->toDateString();
                }
                DspLecture::query()->create($lecData);
                $dayIndex += $plannedDays;
            }

            return $plan->fresh('lectures');
        });

        if ($isMasterPlan) {
            return $plan;
        }

        return app(DspTrackingEngineService::class)->recomputePlanSchedule($plan);
    }

    /**
     * Clone a canonical Subject + Class Master Lecture Plan into a linked batch execution plan.
     */
    public function assignMasterPlanToBatch(
        DspPlan $masterPlan,
        ?int $batchId,
        string $batchDisplay,
        ?int $ownerFacultyId,
        string $startDate,
        int $actorUserId,
        ?int $defaultMinutesPerLecture = null,
        ?string $targetEndDate = null,
        ?string $classLabel = null,
    ): DspPlan {
        if (! Schema::hasColumn('dsp_plans', 'is_master_plan') || ! $masterPlan->is_master_plan) {
            throw new \InvalidArgumentException('Selected plan is not a Subject + Class Master Lecture Plan.');
        }

        $masterPlan->loadMissing('lectures');
        if ($masterPlan->lectures->isEmpty()) {
            throw new \InvalidArgumentException('Master Lecture Plan has no lectures to assign.');
        }

        $trimmedBatch = trim($batchDisplay);
        $normTarget = DspTrackingEngineService::normalizeBatchKey($trimmedBatch);
        if ($normTarget === '') {
            throw new \InvalidArgumentException('Batch name is required to assign a Master Lecture Plan.');
        }

        $duplicate = DspPlan::query()
            ->where('campus_id', $masterPlan->campus_id)
            ->where('master_plan_id', $masterPlan->id)
            ->where('status', 'ACTIVE')
            ->get(['id', 'batch_display'])
            ->first(static fn (DspPlan $p): bool => DspTrackingEngineService::normalizeBatchKey($p->batch_display) === $normTarget);
        if ($duplicate !== null) {
            throw new \InvalidArgumentException("Batch '{$trimmedBatch}' is already linked to this Master Plan (Plan #{$duplicate->id}).");
        }

        $resolvedBatchId = $batchId !== null && $batchId > 0 ? $batchId : null;
        if ($resolvedBatchId === null) {
            $matchedBatch = Batch::query()
                ->where('campus_id', $masterPlan->campus_id)
                ->where('is_active', true)
                ->get(['id', 'name', 'short_class_label'])
                ->first(static fn (Batch $b): bool => DspTrackingEngineService::normalizeBatchKey($b->name) === $normTarget);
            $resolvedBatchId = $matchedBatch?->id;
            if ($classLabel === null && $matchedBatch !== null && trim((string) $matchedBatch->short_class_label) !== '') {
                $classLabel = trim((string) $matchedBatch->short_class_label);
            }
        }

        $resolvedClassLabel = ($classLabel !== null && trim($classLabel) !== '')
            ? trim($classLabel)
            : ($masterPlan->class_label ?: null);

        $lecturesPayload = $masterPlan->lectures
            ->sortBy('lecture_no')
            ->map(static function (DspLecture $l): array {
                return [
                    'lecture_no' => (int) $l->lecture_no,
                    'week_no' => $l->week_no !== null ? (int) $l->week_no : null,
                    'lecture_name' => $l->lecture_name,
                    'topic_name' => (string) $l->topic_name,
                    'subtopic' => $l->subtopic,
                    'topics' => is_array($l->topics_json ?? null) ? $l->topics_json : [],
                    'topic_planned_days' => max(1, (int) ($l->topic_planned_days ?: 1)),
                    'planned_sessions' => max(1, (int) ($l->planned_sessions ?: $l->topic_planned_days ?: 1)),
                    'planned_minutes' => $l->planned_minutes !== null && (int) $l->planned_minutes > 0 ? (int) $l->planned_minutes : null,
                ];
            })
            ->values()
            ->all();

        $title = "{$masterPlan->title} — {$trimmedBatch}";

        return $this->createPlan(
            campusId: (int) $masterPlan->campus_id,
            batchId: $resolvedBatchId,
            batchDisplay: $trimmedBatch,
            subject: (string) $masterPlan->subject,
            title: substr($title, 0, 160),
            startDate: $startDate,
            lectures: $lecturesPayload,
            actorUserId: $actorUserId,
            status: 'ACTIVE',
            submittedByFacultyId: null,
            ownerFacultyId: $ownerFacultyId,
            defaultMinutesPerLecture: $defaultMinutesPerLecture ?? ((int) ($masterPlan->default_minutes_per_lecture ?? 0) ?: null),
            targetEndDate: $targetEndDate,
            classLabel: $resolvedClassLabel,
            isMasterPlan: false,
            masterPlanId: (int) $masterPlan->id,
        );
    }

    /**
     * Non-destructively copy any new lecture numbers added to a Master Plan into its linked active batch plans.
     * Existing completed or in-progress lectures are never overwritten.
     */
    public function syncMasterPlanToLinkedBatches(DspPlan $masterPlan): int
    {
        if (! Schema::hasColumn('dsp_plans', 'is_master_plan') || ! $masterPlan->is_master_plan) {
            return 0;
        }

        $masterPlan->loadMissing('lectures');
        $masterLectures = $masterPlan->lectures->sortBy('lecture_no')->values();
        if ($masterLectures->isEmpty()) {
            return 0;
        }

        $hasLecCols = Schema::hasColumn('dsp_lectures', 'planned_sessions');
        $hasRichLecCols = Schema::hasColumn('dsp_lectures', 'topics_json') && Schema::hasColumn('dsp_lectures', 'lecture_name');
        $linkedPlans = DspPlan::query()
            ->with('lectures')
            ->where('master_plan_id', $masterPlan->id)
            ->where('status', 'ACTIVE')
            ->get();

        $addedTotal = 0;
        $engine = app(DspTrackingEngineService::class);

        foreach ($linkedPlans as $linked) {
            $existingNos = $linked->lectures
                ->pluck('lecture_no')
                ->map(static fn ($n): int => (int) $n)
                ->all();
            $existingMap = array_flip($existingNos);
            $addedForPlan = 0;
            $planDefaultMins = (int) ($linked->default_minutes_per_lecture ?: $masterPlan->default_minutes_per_lecture ?: DspTrackingEngineService::defaultPeriodMinutesForCampus((int) $linked->campus_id));
            $nextDayIndex = (int) ($linked->lectures->max('planned_day_index') ?? 0) + 1;
            $lastDate = $linked->lectures->max('planned_date');
            $cursor = $lastDate ? Carbon::parse((string) $lastDate, 'Asia/Kolkata') : $linked->start_date->copy();

            foreach ($masterLectures as $mLec) {
                $lecNo = (int) $mLec->lecture_no;
                if (isset($existingMap[$lecNo])) {
                    continue;
                }
                $plannedDays = max(1, (int) ($mLec->topic_planned_days ?: 1));
                $plannedSess = max(1, (int) ($mLec->planned_sessions ?: $plannedDays));
                $cursor->addDay();
                if ($cursor->isSunday()) {
                    $cursor->addDay();
                }
                $lecStart = $cursor->toDateString();
                for ($s = 1; $s < $plannedDays; $s++) {
                    $cursor->addDay();
                    if ($cursor->isSunday()) {
                        $cursor->addDay();
                    }
                }
                $lecData = [
                    'dsp_plan_id' => $linked->id,
                    'lecture_no' => $lecNo,
                    'topic_name' => (string) $mLec->topic_name,
                    'subtopic' => $mLec->subtopic,
                    'topic_planned_days' => $plannedDays,
                    'planned_day_index' => $nextDayIndex,
                    'planned_date' => $cursor->toDateString(),
                ];
                if ($hasRichLecCols) {
                    $lecData['lecture_name'] = $mLec->lecture_name;
                    $lecData['topics_json'] = is_array($mLec->topics_json ?? null) ? $mLec->topics_json : [];
                }
                if ($hasLecCols) {
                    $lecData['planned_sessions'] = $plannedSess;
                    $lecData['planned_minutes'] = max(20, (int) ($mLec->planned_minutes ?: ($plannedSess * max(20, $planDefaultMins))));
                    $lecData['week_no'] = $mLec->week_no !== null ? (int) $mLec->week_no : null;
                    $lecData['planned_start_date'] = $lecStart;
                    $lecData['planned_end_date'] = $cursor->toDateString();
                }
                DspLecture::query()->create($lecData);
                $nextDayIndex += $plannedDays;
                $addedForPlan++;
                $addedTotal++;
            }

            if ($addedForPlan > 0) {
                $engine->recomputePlanSchedule($linked->fresh('lectures'));
            }
        }

        return $addedTotal;
    }

    /**
     * Append a single new lecture to a Master or Batch plan and optionally sync to linked batch plans.
     *
     * @param  array<string, mixed>  $lec
     * @return array{lecture: DspLecture, synced_count: int}
     */
    public function appendLectureToPlan(DspPlan $plan, array $lec, bool $autoSyncLinked = true): array
    {
        $plan->loadMissing('lectures');
        $nextNo = isset($lec['lecture_no']) && (int) $lec['lecture_no'] > 0
            ? (int) $lec['lecture_no']
            : ((int) ($plan->lectures->max('lecture_no') ?? 0) + 1);

        if ($plan->lectures->contains(static fn (DspLecture $l): bool => (int) $l->lecture_no === $nextNo)) {
            throw new \InvalidArgumentException("Lecture #{$nextNo} already exists in this plan.");
        }

        $plannedSess = max(1, (int) ($lec['planned_sessions'] ?? $lec['topic_planned_days'] ?? 1));
        $plannedDays = max(1, (int) ($lec['topic_planned_days'] ?? $plannedSess));
        $defaultMins = (int) ($plan->default_minutes_per_lecture ?: DspTrackingEngineService::defaultPeriodMinutesForCampus((int) $plan->campus_id));
        $hasLecCols = Schema::hasColumn('dsp_lectures', 'planned_sessions');
        $hasRichLecCols = Schema::hasColumn('dsp_lectures', 'topics_json') && Schema::hasColumn('dsp_lectures', 'lecture_name');

        $nodeBudget = 250;
        $normalizedTopics = is_array($lec['topics'] ?? null)
            ? $this->normalizeTopicNodes($lec['topics'], 0, $nodeBudget)
            : [];
        $lecNameRaw = isset($lec['lecture_name']) ? trim((string) $lec['lecture_name']) : '';
        $derivedTopicName = $normalizedTopics !== []
            ? implode(', ', array_map(static fn (array $x): string => $x['topic'], $normalizedTopics))
            : (trim((string) ($lec['topic_name'] ?? '')) !== '' ? trim((string) ($lec['topic_name'] ?? '')) : $lecNameRaw);
        $flatDescendants = $this->collectDescendantNames($normalizedTopics);
        $derivedSubtopic = $flatDescendants !== []
            ? implode(', ', $flatDescendants)
            : (isset($lec['subtopic']) ? trim((string) $lec['subtopic']) : '');
        if ($normalizedTopics === [] && $derivedTopicName !== '') {
            $normalizedTopics = [[
                'topic' => substr($derivedTopicName, 0, 160),
                'subtopics' => $derivedSubtopic !== '' ? array_values(array_filter(array_map('trim', explode(',', $derivedSubtopic)))) : [],
                'children' => [],
            ]];
        }
        if ($derivedTopicName === '') {
            $derivedTopicName = 'Lecture '.$nextNo;
        }

        $nextDayIndex = (int) ($plan->lectures->max('planned_day_index') ?? 0) + 1;
        $lastDate = $plan->lectures->max('planned_date');
        $cursor = $lastDate ? Carbon::parse((string) $lastDate, 'Asia/Kolkata')->addDay() : $plan->start_date->copy();
        if ($cursor->isSunday()) {
            $cursor->addDay();
        }
        $lecStart = $cursor->toDateString();
        for ($s = 1; $s < $plannedDays; $s++) {
            $cursor->addDay();
            if ($cursor->isSunday()) {
                $cursor->addDay();
            }
        }

        $lecData = [
            'dsp_plan_id' => $plan->id,
            'lecture_no' => $nextNo,
            'topic_name' => substr($derivedTopicName, 0, 160),
            'subtopic' => $derivedSubtopic !== '' ? substr($derivedSubtopic, 0, 255) : null,
            'topic_planned_days' => $plannedDays,
            'planned_day_index' => $nextDayIndex,
            'planned_date' => $cursor->toDateString(),
        ];
        if ($hasRichLecCols) {
            $lecData['lecture_name'] = $lecNameRaw !== '' ? substr($lecNameRaw, 0, 180) : null;
            $lecData['topics_json'] = $normalizedTopics;
        }
        if ($hasLecCols) {
            $lecData['planned_sessions'] = $plannedSess;
            $lecData['planned_minutes'] = max(20, (int) ($lec['planned_minutes'] ?? ($plannedSess * max(20, $defaultMins))));
            $lecData['week_no'] = isset($lec['week_no']) && $lec['week_no'] !== null ? max(1, (int) $lec['week_no']) : null;
            $lecData['planned_start_date'] = $lecStart;
            $lecData['planned_end_date'] = $cursor->toDateString();
        }

        $created = DspLecture::query()->create($lecData);
        $freshPlan = $plan->fresh('lectures');
        $freshPlan->update([
            'total_lectures' => $freshPlan->lectures->count(),
            'total_planned_days' => (int) $freshPlan->lectures->sum(static fn (DspLecture $l): int => max(1, (int) ($l->topic_planned_days ?: 1))),
        ]);

        $syncedCount = 0;
        if (Schema::hasColumn('dsp_plans', 'is_master_plan') && $freshPlan->is_master_plan && $autoSyncLinked) {
            $syncedCount = $this->syncMasterPlanToLinkedBatches($freshPlan);
        } elseif (! ($freshPlan->is_master_plan ?? false)) {
            app(DspTrackingEngineService::class)->recomputePlanSchedule($freshPlan);
        }

        return [
            'lecture' => $created,
            'synced_count' => $syncedCount,
        ];
    }

    /**
     * Resolve the auto-fed DSP target lecture & leave-shifted deadline for a FacultyDprTask.
     *
     * @return array<string, mixed>|null
     */
    /**
     * @param  array<string, mixed>|null  $memo  Optional per-request memo array to avoid N+1 loads in loops.
     */
    public function resolveTargetForTask(FacultyDprTask $task, ?array &$memo = null): ?array
    {
        if ($memo !== null) {
            $memo['schema']['has_dsp_tables'] ??= Schema::hasTable('dsp_plans') && Schema::hasTable('dsp_lectures');
            if (! $memo['schema']['has_dsp_tables']) {
                return null;
            }
            $memo['schema']['has_leaves_table'] ??= Schema::hasTable('faculty_leaves');
            $memo['schema']['has_new_lec_cols'] ??= Schema::hasColumn('dsp_lectures', 'status');
            $memo['schema']['has_planned_lec_col'] ??= Schema::hasColumn('faculty_dpr_tasks', 'planned_dsp_lecture_id');
            $memo['schema']['has_sess_table'] ??= Schema::hasTable('dsp_lecture_sessions');
            $memo['schema']['has_covered_paths_col'] ??= $memo['schema']['has_sess_table'] && Schema::hasColumn('dsp_lecture_sessions', 'covered_topic_paths_json');
            $memo['schema']['has_sess_topic_prog_col'] ??= $memo['schema']['has_sess_table'] && Schema::hasColumn('dsp_lecture_sessions', 'topic_progress_json');
            $memo['schema']['has_lec_topic_prog_col'] ??= Schema::hasColumn('dsp_lectures', 'topic_progress_json');
            $memo['schema']['has_default_mins_col'] ??= Schema::hasColumn('dsp_plans', 'default_minutes_per_lecture');
            $hasLeavesTable = (bool) $memo['schema']['has_leaves_table'];
            $hasNewLecCols = (bool) $memo['schema']['has_new_lec_cols'];
            $hasPlannedLecCol = (bool) $memo['schema']['has_planned_lec_col'];
            $hasSessTable = (bool) $memo['schema']['has_sess_table'];
            $hasCoveredPathsCol = (bool) $memo['schema']['has_covered_paths_col'];
            $hasSessTopicProgCol = (bool) $memo['schema']['has_sess_topic_prog_col'];
            $hasLecTopicProgCol = (bool) $memo['schema']['has_lec_topic_prog_col'];
            $hasDefaultMinsCol = (bool) $memo['schema']['has_default_mins_col'];
        } else {
            if (! Schema::hasTable('dsp_plans') || ! Schema::hasTable('dsp_lectures')) {
                return null;
            }
            $hasLeavesTable = Schema::hasTable('faculty_leaves');
            $hasNewLecCols = Schema::hasColumn('dsp_lectures', 'status');
            $hasPlannedLecCol = Schema::hasColumn('faculty_dpr_tasks', 'planned_dsp_lecture_id');
            $hasSessTable = Schema::hasTable('dsp_lecture_sessions');
            $hasCoveredPathsCol = $hasSessTable && Schema::hasColumn('dsp_lecture_sessions', 'covered_topic_paths_json');
            $hasSessTopicProgCol = $hasSessTable && Schema::hasColumn('dsp_lecture_sessions', 'topic_progress_json');
            $hasLecTopicProgCol = Schema::hasColumn('dsp_lectures', 'topic_progress_json');
            $hasDefaultMinsCol = Schema::hasColumn('dsp_plans', 'default_minutes_per_lecture');
        }

        $plan = app(DspTrackingEngineService::class)->findActivePlanForTask($task, $memo);
        if ($plan === null || $plan->lectures->isEmpty()) {
            return null;
        }

        $taskDateStr = $task->schedule_date->toDateString();
        $planStart = $plan->start_date->copy();

        $approvedLeaveDays = 0;
        if ($task->faculty_id !== null && $hasLeavesTable) {
            $leaveKey = "{$task->faculty_id}|{$planStart->toDateString()}|{$taskDateStr}";
            if ($memo !== null && array_key_exists($leaveKey, $memo['leave_counts'] ?? [])) {
                $approvedLeaveDays = (int) $memo['leave_counts'][$leaveKey];
            } else {
                $approvedLeaveDays = FacultyLeave::query()
                    ->where('faculty_id', $task->faculty_id)
                    ->where('status', 'APPROVED')
                    ->tap(fn ($q) => DateFilter::range($q, 'leave_date', $planStart->toDateString(), $taskDateStr))
                    ->count();
                if ($memo !== null) {
                    $memo['leave_counts'][$leaveKey] = $approvedLeaveDays;
                }
            }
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
        $orderedLectures = $plan->lectures->sortBy([['week_no', 'asc'], ['lecture_no', 'asc']])->values();
        $inProgressLecture = $hasNewLecCols
            ? $orderedLectures->first(static fn (DspLecture $l): bool => (string) ($l->status ?: 'PENDING') === 'IN_PROGRESS')
            : null;
        $firstIncompleteLecture = $hasNewLecCols
            ? $orderedLectures->first(static fn (DspLecture $l): bool => (string) ($l->status ?: 'PENDING') !== 'COMPLETED')
            : null;
        $calendarTarget = $orderedLectures->firstWhere('planned_day_index', $effectiveDayIndex)
            ?? $orderedLectures->last();
        $allLecturesCompleted = $hasNewLecCols
            && $orderedLectures->isNotEmpty()
            && $firstIncompleteLecture === null;
        // 1) If a lecture is actively IN_PROGRESS across multiple days (e.g. 30%), stay on it until 100%.
        // 2) Else keep the leave-shifted calendar target if still PENDING (preserves leave auto-shift).
        // 3) Else if that calendar target is already COMPLETED, auto-advance to the next incomplete lecture.
        $explicitPlannedLecture = (
            $hasPlannedLecCol
            && $task->planned_dsp_lecture_id !== null
        )
            ? $orderedLectures->firstWhere('id', (int) $task->planned_dsp_lecture_id)
            : null;
        $targetLecture = $explicitPlannedLecture
            ?? $inProgressLecture
            ?? ($calendarTarget !== null && (! $hasNewLecCols || (string) ($calendarTarget->status ?: 'PENDING') !== 'COMPLETED')
                ? $calendarTarget
                : ($firstIncompleteLecture ?? $calendarTarget));

        if ($memo !== null && array_key_exists((int) $plan->id, $memo['completed_max'] ?? [])) {
            $completedLectureNo = (int) $memo['completed_max'][(int) $plan->id];
        } else {
            $completedLectureNo = (int) (EodTeachingLog::query()
                ->where('dsp_plan_id', $plan->id)
                ->where('eod_status', 'COMPLETED')
                ->max('dsp_completed_lecture_no') ?? 0);
            if ($memo !== null) {
                $memo['completed_max'][(int) $plan->id] = $completedLectureNo;
            }
        }

        $lastPlannedDate = $plan->lectures->last()?->planned_date?->copy() ?? $planStart->copy()->addDays($plan->total_lectures);
        $revisedEndDate = $lastPlannedDate->copy();
        for ($i = 0; $i < $approvedLeaveDays; $i++) {
            $revisedEndDate->addDay();
            if ($revisedEndDate->isSunday()) {
                $revisedEndDate->addDay();
            }
        }

        $completedFromSessions = $hasNewLecCols
            ? $plan->lectures->where('status', 'COMPLETED')->count()
            : 0;
        $effectiveCompletedCount = $hasNewLecCols ? max($completedLectureNo, $completedFromSessions) : $completedLectureNo;
        $targetNo = (int) ($targetLecture?->lecture_no ?? 1);
        $lag = $allLecturesCompleted ? 0 : ($targetNo - $effectiveCompletedCount);
        $adherenceStatus = match (true) {
            $allLecturesCompleted || $completedLectureNo >= $maxLectureNo => 'COMPLETED',
            $lag <= 0 => 'ON_TRACK',
            $lag === 1 => 'SLIGHT_LAG',
            default => 'BEHIND',
        };

        $task->loadMissing('monitoringLog');
        $dprStatus = $task->monitoringLog?->status?->value ?? 'PENDING';
        $dprTimeInfo = DspTrackingEngineService::resolveTaskActualMinutesInfo($task, 'PARTIAL', $dprStatus);

        if ($hasSessTable) {
            if ($memo !== null && array_key_exists((int) $plan->id, $memo['sessions_by_plan'] ?? [])) {
                $allPlanSessions = $memo['sessions_by_plan'][(int) $plan->id];
            } else {
                $allPlanSessions = DspLectureSession::query()->where('dsp_plan_id', $plan->id)->orderBy('schedule_date')->orderBy('id')->get();
                if ($memo !== null) {
                    $memo['sessions_by_plan'][(int) $plan->id] = $allPlanSessions;
                }
            }
        } else {
            $allPlanSessions = collect();
        }
        $currentTaskLecIds = $allPlanSessions
            ->where('dpr_task_id', $task->id)
            ->pluck('dsp_lecture_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->all();

        $selectableLectures = $orderedLectures
            ->reject(static fn (DspLecture $l): bool => $hasNewLecCols
                && ($l->status ?? 'PENDING') === 'COMPLETED'
                && ! in_array((int) $l->id, $currentTaskLecIds, true))
            ->take(35)
            ->values();
        if ($selectableLectures->isEmpty()) {
            $selectableLectures = $plan->lectures->sortByDesc('lecture_no')->take(5)->values();
        }

        $ownerFac = ($hasNewLecCols && $plan->owner_faculty_id)
            ? $plan->loadMissing('ownerFaculty:id,faculty_code,name')->ownerFaculty
            : null;

        $planDefaultMins = $hasDefaultMinsCol
            ? (int) ($plan->default_minutes_per_lecture ?: DspTrackingEngineService::defaultPeriodMinutesForCampus($plan->campus_id ? (int) $plan->campus_id : null))
            : DspTrackingEngineService::defaultPeriodMinutesForCampus($plan->campus_id ? (int) $plan->campus_id : null);

        return [
            'dsp_plan_id' => $plan->id,
            'title' => $plan->title,
            'batch_display' => $plan->batch_display,
            'subject' => $plan->subject,
            'owner_faculty_id' => $ownerFac?->id,
            'owner_faculty_code' => $ownerFac?->faculty_code,
            'owner_faculty_name' => $ownerFac?->name,
            'default_minutes_per_lecture' => $planDefaultMins,
            'total_lectures' => $plan->total_lectures,
            'target_lecture_id' => $targetLecture?->id,
            'target_lecture_no' => $targetNo,
            'target_topic' => $targetLecture?->topic_name,
            'target_subtopic' => $targetLecture?->subtopic,
            'completed_lecture_no' => $effectiveCompletedCount,
            'completed_lectures_count' => $hasNewLecCols ? $completedFromSessions : $completedLectureNo,
            'all_lectures_completed' => $allLecturesCompleted,
            'dpr_status' => $dprStatus,
            'dpr_actual_minutes' => $dprTimeInfo['minutes'],
            'dpr_time_source' => $dprTimeInfo['source'],
            'lag_lectures' => max(0, $lag),
            'ahead_lectures' => max(0, -$lag),
            'leaves_shifted_days' => $approvedLeaveDays,
            'revised_end_date' => $revisedEndDate->toDateString(),
            'adherence_status' => $adherenceStatus,
            'selectable_lectures' => $selectableLectures->map(static function (DspLecture $l) use ($hasNewLecCols, $allPlanSessions, $task, $taskDateStr, $hasCoveredPathsCol, $hasSessTopicProgCol, $hasLecTopicProgCol, $planDefaultMins): array {
                $lecAllSessions = $allPlanSessions->where('dsp_lecture_id', $l->id)->values();
                $currentTaskMinId = $lecAllSessions->where('dpr_task_id', $task->id)->min('id');
                // Strictly chronological PRIOR sessions only so editing Day 1 never pulls Day 2 backward
                // and re-editing Day 2 never double-counts Day 2 minutes/progress!
                $otherSessions = $lecAllSessions->filter(static function (DspLectureSession $s) use ($task, $taskDateStr, $currentTaskMinId): bool {
                    if ((int) $s->dpr_task_id === (int) $task->id) {
                        return false;
                    }
                    $sDate = $s->schedule_date->toDateString();
                    if ($sDate < $taskDateStr) {
                        return true;
                    }
                    if ($sDate === $taskDateStr) {
                        return $currentTaskMinId === null || (int) $s->id < (int) $currentTaskMinId;
                    }

                    return false;
                })->values();
                $validOther = $otherSessions->reject(static fn (DspLectureSession $s): bool => (bool) $s->mismatch_flag && $s->dpr_status_snapshot !== 'HELD');
                $prevMinutesSpent = (int) $validOther->sum('actual_minutes');
                $prevSessionsCount = $validOther->whereIn('session_outcome', ['COMPLETED', 'PARTIAL', 'CONTINUED'])->count();
                $lecPlannedMins = $hasNewLecCols ? (int) ($l->planned_minutes ?: $planDefaultMins) : $planDefaultMins;
                $lecPrefix = "L{$l->id}::";
                $prevPaths = [];
                $prevNodeSums = [];
                $hasPrevTree = false;
                $hasPlainCompletedAfterTree = false;

                foreach ($validOther as $os) {
                    $sessTree = ($hasSessTopicProgCol && is_array($os->topic_progress_json ?? null))
                        ? $os->topic_progress_json
                        : [];
                    if ($sessTree !== []) {
                        $hasPrevTree = true;
                        $hasPlainCompletedAfterTree = false;
                        foreach ($sessTree as $rawP => $rawV) {
                            $cleanP = str_starts_with((string) $rawP, $lecPrefix)
                                ? substr((string) $rawP, strlen($lecPrefix))
                                : trim((string) $rawP);
                            if ($cleanP !== '') {
                                $prevNodeSums[$cleanP] = ($prevNodeSums[$cleanP] ?? 0) + max(0, min(100, (int) $rawV));
                            }
                        }
                    } elseif ($os->session_outcome === 'COMPLETED' && $hasPrevTree) {
                        $hasPlainCompletedAfterTree = true;
                    }

                    if ($hasCoveredPathsCol) {
                        $raw = is_array($os->covered_topic_paths_json ?? null) ? $os->covered_topic_paths_json : [];
                        foreach ($raw as $p) {
                            $trimmed = trim((string) $p);
                            if ($trimmed === '') {
                                continue;
                            }
                            $cleanP = str_starts_with($trimmed, $lecPrefix) ? substr($trimmed, strlen($lecPrefix)) : $trimmed;
                            $prevPaths[] = $cleanP;
                            if (! array_key_exists($cleanP, $sessTree)) {
                                $prevNodeSums[$cleanP] = ($prevNodeSums[$cleanP] ?? 0) + 100;
                            }
                        }
                    }
                }

                $topicsArr = is_array($l->topics_json ?? null) ? $l->topics_json : [];
                $prevTopicProgress = [];
                if ($hasPrevTree && ! $hasPlainCompletedAfterTree && $topicsArr !== []) {
                    $prevStats = DspTrackingEngineService::computeTreeProgressFromSums($topicsArr, $prevNodeSums);
                    $prevPct = $prevStats['root_avg'];
                    $prevTopicProgress = $prevStats['map'];
                } else {
                    $prevPct = $validOther->where('session_outcome', 'COMPLETED')->isNotEmpty()
                        ? 100
                        : min(95, (int) $validOther->sum('progress_pct_delta'));
                    if ($topicsArr !== [] && $prevPct >= 100) {
                        $prevTopicProgress = DspTrackingEngineService::computeTreeProgressFromSums($topicsArr, [], '', true)['map'];
                    } elseif ($topicsArr !== [] && $prevNodeSums !== []) {
                        $prevTopicProgress = DspTrackingEngineService::computeTreeProgressFromSums($topicsArr, $prevNodeSums)['map'];
                    } else {
                        $prevTopicProgress = array_map(static fn (int $v): int => max(0, min(100, $v)), $prevNodeSums);
                    }
                }
                $latestOtherRem = $otherSessions->sortByDesc('id')->first(static fn (DspLectureSession $s): bool => trim((string) ($s->remaining_subtopic ?? '')) !== '');
                $remSub = $latestOtherRem?->remaining_subtopic ?: ($hasNewLecCols ? ($l->delay_note ?: null) : null);

                return [
                    'id' => $l->id,
                    'lecture_no' => (int) $l->lecture_no,
                    'week_no' => $hasNewLecCols ? (int) ($l->week_no ?: 1) : 1,
                    'lecture_name' => $l->lecture_name ?? null,
                    'topic_name' => $l->topic_name,
                    'subtopic' => $l->subtopic,
                    'topics' => $topicsArr,
                    'planned_days' => max(1, (int) ($l->topic_planned_days ?: 1)),
                    'planned_sessions' => $hasNewLecCols ? max(1, (int) ($l->planned_sessions ?: $l->topic_planned_days ?: 1)) : max(1, (int) ($l->topic_planned_days ?: 1)),
                    'planned_minutes' => $lecPlannedMins,
                    'actual_sessions_count' => $hasNewLecCols ? (int) ($l->actual_sessions_count ?? 0) : 0,
                    'actual_minutes_spent' => $hasNewLecCols ? (int) ($l->actual_minutes_spent ?? 0) : 0,
                    'prev_sessions_count' => $prevSessionsCount,
                    'prev_minutes_spent' => $prevMinutesSpent,
                    'delay_days' => $hasNewLecCols ? (int) ($l->delay_days ?? 0) : 0,
                    'completion_pct' => $hasNewLecCols ? (int) ($l->completion_pct ?? 0) : 0,
                    'prev_completion_pct' => $prevPct,
                    'already_covered_paths' => array_values(array_unique($prevPaths)),
                    'prev_topic_progress' => $prevTopicProgress,
                    'topic_progress' => $hasLecTopicProgCol && is_array($l->topic_progress_json ?? null) ? $l->topic_progress_json : [],
                    'session_history' => DspTrackingEngineService::buildSessionHistory($lecAllSessions, (int) $task->id, $lecPlannedMins),
                    'remaining_subtopic' => $remSub,
                    'status' => $hasNewLecCols ? (string) ($l->status ?: 'PENDING') : 'PENDING',
                    'planned_start_date' => $hasNewLecCols ? $l->planned_start_date?->toDateString() : $l->planned_date?->toDateString(),
                    'planned_end_date' => $hasNewLecCols ? $l->planned_end_date?->toDateString() : $l->planned_date?->toDateString(),
                ];
            })->all(),
            'delay_reasons' => DspTrackingEngineService::DELAY_REASONS,
        ];
    }

    /**
     * Build Admin adherence summary across active DSP plans.
     *
    /**
     * @param  int|list<int>|null  $campusId
     * @return Collection<int, array<string, mixed>>
     */
    public function buildAdherenceOverview(int|array|null $campusId = null): Collection
    {
        if (! Schema::hasTable('dsp_plans')) {
            return collect();
        }

        $campusIds = is_array($campusId)
            ? array_values(array_unique(array_filter(array_map('intval', $campusId), static fn (int $id): bool => $id > 0)))
            : ($campusId !== null && $campusId > 0 ? [$campusId] : null);
        if (is_array($campusId) && $campusIds === []) {
            $campusIds = [-1];
        }

        $todayStr = now('Asia/Kolkata')->toDateString();

        $hasMasterCol = Schema::hasColumn('dsp_plans', 'is_master_plan');
        $hasLecStatusCol = Schema::hasColumn('dsp_lectures', 'completion_pct');
        $hasLeavesTable = Schema::hasTable('faculty_leaves');

        $plans = DspPlan::query()
            ->with(['campus:id,code,name', 'lectures'])
            ->where('status', 'ACTIVE')
            ->when($hasMasterCol, fn ($q) => $q->where('is_master_plan', false))
            ->when($campusIds !== null, fn ($q) => $q->whereIn('campus_id', $campusIds))
            ->orderByDesc('id')
            ->get();

        if ($plans->isEmpty()) {
            return collect();
        }

        $planIds = $plans->pluck('id')->all();
        $eodAggByPlan = EodTeachingLog::query()
            ->whereIn('dsp_plan_id', $planIds)
            ->selectRaw("
                dsp_plan_id,
                COALESCE(MAX(CASE WHEN eod_status = 'COMPLETED' THEN dsp_completed_lecture_no ELSE NULL END), 0) AS max_completed_no,
                COALESCE(SUM(CASE WHEN eod_status != 'COMPLETED' THEN 1 ELSE 0 END), 0) AS running_count
            ")
            ->groupBy('dsp_plan_id')
            ->get()
            ->keyBy('dsp_plan_id');

        $campusIds = $plans->pluck('campus_id')->filter()->unique()->values()->all();
        $neededPlanKeys = [];
        $lowerBatches = [];
        $lowerSubjects = [];
        foreach ($plans as $plan) {
            if ($plan->campus_id === null || $plan->batch_display === null || $plan->subject === null) {
                continue;
            }
            $b = strtolower((string) $plan->batch_display);
            $s = strtolower((string) $plan->subject);
            $neededPlanKeys[((int) $plan->campus_id).'|'.$b.'|'.$s] = true;
            $lowerBatches[$b] = $b;
            $lowerSubjects[$s] = $s;
        }

        $facultyByPlanKey = [];
        if ($campusIds !== [] && $neededPlanKeys !== []) {
            $minStartDate = $plans->map(static fn (DspPlan $p): string => $p->start_date->toDateString())->min();
            $tasksQuery = FacultyDprTask::query()
                ->whereIn('campus_id', $campusIds)
                ->whereNotNull('faculty_id')
                ->whereNotNull('batch_display')
                ->whereNotNull('subject');
            if ($minStartDate !== null) {
                DateFilter::gte($tasksQuery, 'schedule_date', $minStartDate);
            }

            if (count($lowerBatches) <= 400 && count($lowerSubjects) <= 400) {
                $batchValues = array_values($lowerBatches);
                $subjectValues = array_values($lowerSubjects);
                $batchPlaceholders = implode(',', array_fill(0, count($batchValues), '?'));
                $subjectPlaceholders = implode(',', array_fill(0, count($subjectValues), '?'));
                $tasksQuery
                    ->whereRaw("LOWER(batch_display) IN ({$batchPlaceholders})", $batchValues)
                    ->whereRaw("LOWER(subject) IN ({$subjectPlaceholders})", $subjectValues);
            }

            $neededCount = count($neededPlanKeys);
            $tasksQuery
                ->orderByDesc('schedule_date')
                ->orderByDesc('id')
                ->select(['campus_id', 'batch_display', 'subject', 'faculty_id']);

            foreach ($tasksQuery->cursor() as $t) {
                $key = ((int) $t->campus_id).'|'.strtolower((string) $t->batch_display).'|'.strtolower((string) $t->subject);
                if (isset($neededPlanKeys[$key]) && ! isset($facultyByPlanKey[$key])) {
                    $facultyByPlanKey[$key] = (int) $t->faculty_id;
                    if (count($facultyByPlanKey) >= $neededCount) {
                        break;
                    }
                }
            }
        }

        $leaveDatesByFaculty = [];
        if ($hasLeavesTable && $facultyByPlanKey !== []) {
            $minStartDate = $plans->map(static fn (DspPlan $p): string => $p->start_date->toDateString())->min();
            $facIds = array_values(array_unique(array_values($facultyByPlanKey)));
            $leaves = FacultyLeave::query()
                ->whereIn('faculty_id', $facIds)
                ->where('status', 'APPROVED')
                ->tap(fn ($q) => DateFilter::range($q, 'leave_date', $minStartDate ?: $todayStr, $todayStr))
                ->get(['faculty_id', 'leave_date']);

            foreach ($leaves as $lv) {
                $fid = (int) $lv->faculty_id;
                $leaveDatesByFaculty[$fid][] = $lv->leave_date->toDateString();
            }
        }

        $todayCarbon = Carbon::parse($todayStr, 'Asia/Kolkata');

        return $plans->map(function (DspPlan $plan) use ($todayStr, $todayCarbon, $hasLecStatusCol, $eodAggByPlan, $facultyByPlanKey, $leaveDatesByFaculty): array {
                $eodAgg = $eodAggByPlan->get($plan->id);
                $completed = (int) ($eodAgg->max_completed_no ?? 0);
                $running = (int) ($eodAgg->running_count ?? 0);

                $planKey = ((int) $plan->campus_id).'|'.strtolower($plan->batch_display).'|'.strtolower($plan->subject);
                $facId = $facultyByPlanKey[$planKey] ?? null;
                $startStr = $plan->start_date->toDateString();

                $leaveDays = 0;
                if ($facId !== null && isset($leaveDatesByFaculty[$facId])) {
                    foreach ($leaveDatesByFaculty[$facId] as $lvDate) {
                        if ($lvDate >= $startStr && $lvDate <= $todayStr) {
                            $leaveDays++;
                        }
                    }
                }

                $workingDays = 0;
                $cursor = $plan->start_date->copy();
                while ($cursor->lessThanOrEqualTo($todayCarbon)) {
                    if (! $cursor->isSunday()) {
                        $workingDays++;
                    }
                    $cursor->addDay();
                }
                $expectedNo = min($plan->total_lectures, max(0, $workingDays - $leaveDays));
                $lag = max(0, $expectedNo - $completed);
                $completedCount = $hasLecStatusCol
                    ? $plan->lectures->where('status', 'COMPLETED')->count()
                    : $completed;
                $runningCount = $hasLecStatusCol
                    ? $plan->lectures->filter(static fn ($l): bool => (string) ($l->status ?: 'PENDING') !== 'COMPLETED' && ((string) ($l->status ?: '') === 'IN_PROGRESS' || (int) ($l->completion_pct ?? 0) > 0))->count()
                    : $running;
                $overallPct = $hasLecStatusCol && $plan->lectures->isNotEmpty()
                    ? (int) round($plan->lectures->sum(static fn ($l): int => (int) ($l->completion_pct ?? 0)) / max(1, $plan->lectures->count()))
                    : ($plan->total_lectures > 0 ? (int) round(($completed / $plan->total_lectures) * 100) : 0);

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
                    'completed_lecture_no' => max($completed, $completedCount),
                    'completed_lectures_count' => $completedCount,
                    'running_lectures_count' => $runningCount,
                    'overall_completion_pct' => $overallPct,
                    'running_logs_count' => $running,
                    'leave_shifted_days' => $leaveDays,
                    'lag_lectures' => max(0, $expectedNo - max($completed, $completedCount)),
                    'status' => $completedCount >= $plan->total_lectures && $plan->total_lectures > 0
                        ? 'COMPLETED'
                        : ($expectedNo - max($completed, $completedCount) <= 0 ? 'ON_TRACK' : 'BEHIND'),
                ];
            });
    }

    /**
     * Recursively sanitize nested topic/subtopic trees (`children` or legacy `subtopics`),
     * bounded to depth 8 and $budget total nodes for safe JSON storage.
     *
     * @param  array<int, mixed>  $nodes
     * @return list<array{topic: string, subtopics: list<string>, children: list<array<string, mixed>>}>
     */
    private function normalizeTopicNodes(array $nodes, int $depth, int &$budget): array
    {
        if ($depth > 8 || $budget <= 0) {
            return [];
        }

        $result = [];
        foreach ($nodes as $node) {
            if ($budget <= 0 || ! is_array($node)) {
                continue;
            }
            $name = substr(trim((string) ($node['topic'] ?? '')), 0, 160);
            $rawChildren = [];
            if (is_array($node['children'] ?? null) && $node['children'] !== []) {
                $rawChildren = $node['children'];
            } elseif (is_array($node['subtopics'] ?? null) && $node['subtopics'] !== []) {
                $rawChildren = array_map(
                    static fn ($s): array => is_array($s) ? $s : ['topic' => (string) $s, 'children' => []],
                    $node['subtopics'],
                );
            }

            $budget--;
            $children = $this->normalizeTopicNodes($rawChildren, $depth + 1, $budget);
            if ($name === '' && $children === []) {
                continue;
            }
            $result[] = [
                'topic' => $name !== '' ? $name : ($children[0]['topic'] ?? 'Subtopic'),
                'subtopics' => array_values(array_map(static fn (array $c): string => (string) $c['topic'], $children)),
                'children' => $children,
            ];
        }

        return $result;
    }

    /**
     * Flatten all descendant topic names (depth >= 1) for backwards-compatible `subtopic` summary.
     *
     * @param  list<array<string, mixed>>  $nodes
     * @return list<string>
     */
    private function collectDescendantNames(array $nodes, bool $isRoot = true): array
    {
        $names = [];
        foreach ($nodes as $node) {
            if (! $isRoot && ! empty($node['topic'])) {
                $names[] = (string) $node['topic'];
            }
            if (! empty($node['children']) && is_array($node['children'])) {
                array_push($names, ...$this->collectDescendantNames($node['children'], false));
            }
        }

        return $names;
    }
}
