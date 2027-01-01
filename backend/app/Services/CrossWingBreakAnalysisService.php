<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\OperationalPolicy;
use App\Models\TaskTypeOption;
use Illuminate\Support\Collection;

final class CrossWingBreakAnalysisService
{
    public function __construct(private readonly ClashDetectionService $clashService) {}

    /**
     * Pick the controlling wing/campus for a faculty member's day tasks.
     * Prefers explicit lunch task's wing, else majority/latest active wing, else faculty home campus.
     *
     * @param  Collection<int, FacultyDprTask>  $dayTasks
     */
    public function resolveWingCampusForTasks(Collection $dayTasks): ?Campus
    {
        $explicitLunch = $dayTasks->first(fn (FacultyDprTask $t): bool => $t->task_type === 'LUNCH_BREAK');
        if ($explicitLunch !== null) {
            $explicitLunch->loadMissing('campus');
            if ($explicitLunch->campus !== null) {
                return $explicitLunch->campus;
            }
        }

        $resolvedDate = $dayTasks->first()?->schedule_date?->toDateString();
        $dutyTasks = $dayTasks
            ->filter(fn (FacultyDprTask $t): bool => TaskTypeOption::countsTowardDutyHoursFor($t->task_type, $resolvedDate))
            ->sortBy('start_time')
            ->values();

        if ($dutyTasks->isEmpty()) {
            $sample = $dayTasks->first();
            $sample?->loadMissing(['campus', 'faculty.homeCampus']);

            return $sample?->campus ?? $sample?->faculty?->homeCampus;
        }

        // Count wing occurrences; break ties by midday/afternoon wing where lunch falls
        $wingCounts = [];
        $wingModels = [];
        foreach ($dutyTasks as $task) {
            $task->loadMissing('campus');
            if ($task->campus === null) {
                continue;
            }
            $cid = (int) $task->campus->id;
            $wingCounts[$cid] = ($wingCounts[$cid] ?? 0) + 1;
            $wingModels[$cid] = $task->campus;
        }

        if ($wingModels === []) {
            $sample = $dutyTasks->first();
            $sample?->loadMissing('faculty.homeCampus');

            return $sample?->faculty?->homeCampus;
        }

        // If faculty moved wings across the day, prefer a wing whose override or midday activity governs lunch
        arsort($wingCounts);
        $topCampusId = (int) array_key_first($wingCounts);

        return $wingModels[$topCampusId] ?? null;
    }

    /**
     * Resolve effective break policy for the given day tasks using wing overrides if configured.
     *
     * @param  Collection<int, FacultyDprTask>  $dayTasks
     * @return array{
     *   lunch_window_start: string,
     *   lunch_window_end: string,
     *   mid_break_max_minutes: int,
     *   cross_wing_transit_max_minutes: int,
     *   lunch_break_late_alert_minutes: int,
     *   is_wing_override: bool
     * }
     */
    public function resolveEffectiveBreakPolicy(
        Collection $dayTasks,
        OperationalPolicy $globalPolicy,
        ?Campus $wingCampus = null,
        ?string $dateYmd = null,
    ): array {
        $resolvedDate = $dateYmd ?? $dayTasks->first()?->schedule_date?->toDateString();
        $campus = $wingCampus ?? $this->resolveWingCampusForTasks($dayTasks);
        if ($campus !== null) {
            return $campus->effectiveBreakPolicy($globalPolicy, $resolvedDate);
        }

        return [
            'lunch_window_start' => $globalPolicy->lunch_window_start,
            'lunch_window_end' => $globalPolicy->lunch_window_end,
            'lunch_break_enabled' => (bool) ($globalPolicy->lunch_break_enabled ?? true),
            'mid_break_max_minutes' => (int) $globalPolicy->mid_break_max_minutes,
            'cross_wing_transit_max_minutes' => (int) ($globalPolicy->cross_wing_transit_max_minutes ?? 20),
            'lunch_break_late_alert_minutes' => (int) $globalPolicy->lunch_break_late_alert_minutes,
            'is_wing_override' => false,
        ];
    }

    public function resolveLunchWindow(Collection $dayTasks, OperationalPolicy $policy, ?Campus $wingCampus = null, ?string $dateYmd = null): array
    {
        $resolvedDate = $dateYmd ?? $dayTasks->first()?->schedule_date?->toDateString();
        $effective = $this->resolveEffectiveBreakPolicy($dayTasks, $policy, $wingCampus, $resolvedDate);
        $policyStart = $this->clashService->toMinutes($effective['lunch_window_start'].':00');
        $policyEnd = $this->clashService->toMinutes($effective['lunch_window_end'].':00');

        $lunchTasks = $dayTasks
            ->filter(fn (FacultyDprTask $t): bool => $t->task_type === 'LUNCH_BREAK')
            ->sortBy('start_time')
            ->values();

        $explicitLunch = null;
        $selectedLunchTaskId = null;
        $morningBreaks = [];

        if ($lunchTasks->isNotEmpty()) {
            // Priority:
            // (1) explicit "LUNCH" in label/batch/subject (any duration),
            // (2) slot near the wing/global lunch window,
            // (3) any custom break slot >= 25 min not labeled MORNING/TEA (so a 15m morning break does NOT hijack lunch).
            $chosen = $lunchTasks->first(function (FacultyDprTask $lt): bool {
                $labelText = strtoupper(trim((string) ($lt->batch_display.' '.$lt->short_class_label.' '.$lt->subject)));

                return str_contains($labelText, 'LUNCH');
            }) ?? $lunchTasks->first(function (FacultyDprTask $lt) use ($policyStart, $policyEnd): bool {
                $ls = $this->clashService->toMinutes((string) $lt->start_time);
                $le = $this->clashService->toMinutes((string) $lt->end_time);

                return $le > ($policyStart - 45) && $ls < ($policyEnd + 60);
            }) ?? $lunchTasks
                ->filter(function (FacultyDprTask $lt): bool {
                    $ls = $this->clashService->toMinutes((string) $lt->start_time);
                    $le = $this->clashService->toMinutes((string) $lt->end_time);
                    $dur = max(0, $le - $ls);
                    $labelText = strtoupper(trim((string) ($lt->batch_display.' '.$lt->short_class_label.' '.$lt->subject)));
                    if (str_contains($labelText, 'MORNING') || str_contains($labelText, 'TEA')) {
                        return false;
                    }

                    return $dur >= 25;
                })
                ->sortByDesc(function (FacultyDprTask $lt): int {
                    return max(0, $this->clashService->toMinutes((string) $lt->end_time) - $this->clashService->toMinutes((string) $lt->start_time));
                })
                ->first();

            if ($chosen !== null) {
                $selectedLunchTaskId = $chosen->id;
                $explicitLunch = [
                    $this->clashService->toMinutes((string) $chosen->start_time),
                    $this->clashService->toMinutes((string) $chosen->end_time),
                ];
            }
        }

        foreach ($lunchTasks as $lt) {
            if ($selectedLunchTaskId !== null && $lt->id === $selectedLunchTaskId) {
                continue;
            }
            $ls = $this->clashService->toMinutes((string) $lt->start_time);
            $le = $this->clashService->toMinutes((string) $lt->end_time);
            $refStart = $explicitLunch !== null ? $explicitLunch[0] : $policyStart;
            if ($ls < $refStart) {
                $morningBreaks[] = [
                    'start' => $ls,
                    'end' => $le,
                    'window' => $this->formatRange($ls, $le),
                    'label' => $lt->batch_display ?: 'Morning Break',
                ];
            }
        }

        if ($explicitLunch !== null) {
            return [
                'start' => $explicitLunch[0],
                'end' => $explicitLunch[1],
                'has_explicit_lunch' => true,
                'source' => 'TEACHER_SLOT',
                'morning_breaks' => $morningBreaks,
            ];
        }

        // Room/washroom breaks (RoomBreakSlot) are strictly system/room-level and NEVER override teacher lunch, wing OFF toggles, or cross-wing transfers.
        return [
            'start' => $policyStart,
            'end' => $policyEnd,
            'has_explicit_lunch' => false,
            'source' => 'WING_POLICY',
            'morning_breaks' => $morningBreaks,
        ];
    }

    /**
     * Analyze a single faculty member's single-day tasks across ALL wings/campuses.
     *
     * Rules (confirmed institutional travel & lunch model):
     * 1. Manual Teacher `LUNCH_BREAK` slot (Priority 1) overrides wing/global lunch window.
     *    (Priority 2: wing/global policy lunch when enabled.)
     * 2. Cross-wing transfer across lunch: the lunch break time itself IS the teacher's transfer time
     *    (`lunch_travel_minutes`, tagged "Lunch Break + Wing Transfer") — included in Total Duty Time.
     * 3. Cross-wing transfer outside lunch: the entire gap between Class 1 and Class 2 IS the
     *    teacher's transfer time (`direct_travel_minutes`, tagged "Wing Transfer") — included in Total Duty Time.
     * 4. Total Duty Time (`admin_effective_working_minutes`) = `active_unique_minutes + cross_wing_transit_minutes`.
     * 5. Room/washroom breaks are system/room-level ONLY (using the exact time selected per room) and are NOT part of teacher calculations.
     *
     * @param  Collection<int, FacultyDprTask>  $dayTasks
     * @return array<string, mixed>
     */
    public function analyzeDayTasks(Collection $dayTasks, ?OperationalPolicy $policy = null, ?string $dateYmd = null, ?int $viewerFacultyId = null): array
    {
        $resolvedDate = $dateYmd ?? $dayTasks->first()?->schedule_date?->toDateString();
        $policy ??= ($resolvedDate !== null ? OperationalPolicy::forDate($resolvedDate) : OperationalPolicy::current());

        $wingCampus = $this->resolveWingCampusForTasks($dayTasks);
        $effectivePolicy = $this->resolveEffectiveBreakPolicy($dayTasks, $policy, $wingCampus, $resolvedDate);
        $resolvedLunch = $this->resolveLunchWindow($dayTasks, $policy, $wingCampus, $resolvedDate);
        $lunchStart = $resolvedLunch['start'];
        $lunchEnd = $resolvedLunch['end'];
        $hasExplicitLunch = $resolvedLunch['has_explicit_lunch'];
        $lunchEnabled = $hasExplicitLunch || (bool) ($effectivePolicy['lunch_break_enabled'] ?? true);
        $dutyTasks = $dayTasks
            ->filter(fn (FacultyDprTask $t): bool => TaskTypeOption::countsTowardDutyHoursFor($t->task_type, $resolvedDate))
            ->sortBy('start_time')
            ->values();

        if ($dutyTasks->isEmpty()) {
            return [
                'raw_minutes' => 0,
                'overlap_deducted_minutes' => 0,
                'active_unique_minutes' => 0,
                'lunch_travel_minutes' => 0,
                'direct_travel_minutes' => 0,
                'cross_wing_transit_minutes' => 0,
                'room_break_minutes' => 0,
                'lunch_break_gap_minutes' => 0,
                'free_gap_minutes' => 0,
                'mid_break_working_minutes' => 0,
                'excluded_pre_lunch_minutes' => 0,
                'excess_uncredited_minutes' => 0,
                'admin_effective_working_minutes' => 0,
                'by_type_minutes' => [],
                'wings_covered' => [],
                'is_multi_wing' => false,
                'cross_wing_hops' => 0,
                'lunch_source' => $resolvedLunch['source'] ?? 'WING_POLICY',
                'lunch_window' => $lunchEnabled ? $this->formatRange($lunchStart, $lunchEnd) : 'Disabled',
                'lunch_break_enabled' => $lunchEnabled,
                'lunch_break_tracking' => $this->buildLunchBreakTracking(
                    dayTasks: $dayTasks,
                    dutyTasks: $dutyTasks,
                    lunchStart: $lunchStart,
                    lunchEnd: $lunchEnd,
                    hasExplicitLunch: $hasExplicitLunch,
                    lunchEnabled: $lunchEnabled,
                    lateAlertMins: (int) ($effectivePolicy['lunch_break_late_alert_minutes'] ?? 5),
                ),
                'morning_breaks' => $resolvedLunch['morning_breaks'],
                'gap_events' => [],
                'daily_pattern' => [
                    'first_start' => null,
                    'last_end' => null,
                    'blocks' => [],
                ],
            ];
        }

        $segments = [];
        $rawMinutes = 0;
        $wingsOrdered = [];

        foreach ($dutyTasks as $task) {
            if ((bool) ($task->has_mid_lecture_shift ?? false) && EffectiveSegmentResolver::hasSchema()) {
                $wingCode = $task->campus?->code ?? 'MAIN';
                foreach (EffectiveSegmentResolver::activeSegmentsForTask($task) as $seg) {
                    if ($seg['assigned_faculty_id'] === null || in_array($seg['segment_kind'], [
                        \App\Models\FacultyDprTaskSegment::KIND_SELF_STUDY_REMAINDER,
                        \App\Models\FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER,
                    ], true)) {
                        continue;
                    }
                    if ($viewerFacultyId !== null && (int) $seg['assigned_faculty_id'] !== $viewerFacultyId) {
                        continue;
                    }
                    if ($seg['end_min'] <= $seg['start_min']) {
                        continue;
                    }
                    $rawMinutes += ($seg['end_min'] - $seg['start_min']);
                    $segments[] = [
                        'start' => $seg['start_min'],
                        'end' => $seg['end_min'],
                        'type' => $task->task_type,
                        'priority' => TaskTypeOption::priorityRankFor($task->task_type, $resolvedDate),
                        'wing' => $wingCode,
                    ];
                    $wingsOrdered[] = $wingCode;
                }

                continue;
            }
            $s = $this->clashService->toMinutes((string) $task->start_time);
            $e = $this->clashService->toMinutes((string) $task->end_time);
            if ($e <= $s) {
                continue;
            }
            $wingCode = $task->campus?->code ?? 'MAIN';
            $rawMinutes += ($e - $s);
            $segments[] = [
                'start' => $s,
                'end' => $e,
                'type' => $task->task_type,
                'priority' => TaskTypeOption::priorityRankFor($task->task_type, $resolvedDate),
                'wing' => $wingCode,
            ];
            $wingsOrdered[] = $wingCode;
        }

        if ($segments === []) {
            return [
                'raw_minutes' => 0,
                'overlap_deducted_minutes' => 0,
                'active_unique_minutes' => 0,
                'lunch_travel_minutes' => 0,
                'direct_travel_minutes' => 0,
                'cross_wing_transit_minutes' => 0,
                'room_break_minutes' => 0,
                'lunch_break_gap_minutes' => 0,
                'free_gap_minutes' => 0,
                'mid_break_working_minutes' => 0,
                'excluded_pre_lunch_minutes' => 0,
                'excess_uncredited_minutes' => 0,
                'admin_effective_working_minutes' => 0,
                'by_type_minutes' => [],
                'wings_covered' => [],
                'is_multi_wing' => false,
                'cross_wing_hops' => 0,
                'lunch_source' => $resolvedLunch['source'] ?? 'WING_POLICY',
                'lunch_window' => $lunchEnabled ? $this->formatRange($lunchStart, $lunchEnd) : 'Disabled',
                'lunch_break_enabled' => $lunchEnabled,
                'lunch_break_tracking' => $this->buildLunchBreakTracking(
                    dayTasks: $dayTasks,
                    dutyTasks: $dutyTasks,
                    lunchStart: $lunchStart,
                    lunchEnd: $lunchEnd,
                    hasExplicitLunch: $hasExplicitLunch,
                    lunchEnabled: $lunchEnabled,
                    lateAlertMins: (int) ($effectivePolicy['lunch_break_late_alert_minutes'] ?? 5),
                ),
                'gap_events' => [],
            ];
        }

        $minuteWinner = [];
        foreach ($segments as $seg) {
            for ($m = $seg['start']; $m < $seg['end']; $m++) {
                // TaskTypeOption::priorityRankFor() uses higher-value = higher-priority (e.g. OFFLINE_CLASS=100, TRANSIT=50).
                if (! isset($minuteWinner[$m]) || $seg['priority'] > $minuteWinner[$m]['priority']) {
                    $minuteWinner[$m] = ['type' => $seg['type'], 'priority' => $seg['priority']];
                }
            }
        }

        $byType = [];
        foreach ($minuteWinner as $winner) {
            $byType[$winner['type']] = ($byType[$winner['type']] ?? 0) + 1;
        }
        $uniqueClassMinutes = count($minuteWinner);

        // Merge intervals while retaining start/end campus wings for cross-wing transition detection
        usort($segments, fn (array $a, array $b): int => [$a['start'], $a['end']] <=> [$b['start'], $b['end']]);
        $merged = [];
        $crossWingHops = 0;
        foreach ($segments as $seg) {
            if ($merged === []) {
                $merged[] = [
                    'start' => $seg['start'],
                    'end' => $seg['end'],
                    'start_wing' => $seg['wing'],
                    'end_wing' => $seg['wing'],
                ];

                continue;
            }
            $lastIdx = count($merged) - 1;
            if ($seg['start'] < $merged[$lastIdx]['end']) {
                if ($seg['end'] > $merged[$lastIdx]['end']) {
                    $merged[$lastIdx]['end'] = $seg['end'];
                    $merged[$lastIdx]['end_wing'] = $seg['wing'];
                }
            } elseif ($seg['start'] === $merged[$lastIdx]['end']) {
                if ($seg['wing'] !== $merged[$lastIdx]['end_wing']) {
                    $crossWingHops++;
                }
                $merged[$lastIdx]['end'] = $seg['end'];
                $merged[$lastIdx]['end_wing'] = $seg['wing'];
            } else {
                $merged[] = [
                    'start' => $seg['start'],
                    'end' => $seg['end'],
                    'start_wing' => $seg['wing'],
                    'end_wing' => $seg['wing'],
                ];
            }
        }

        $lunchTravelMinutes = 0;
        $directTravelMinutes = 0;
        $crossWingTransitMinutes = 0;
        $roomBreakMinutes = 0;
        $lunchBreakGapMinutes = 0;
        $freeGapMinutes = 0;
        $gapEvents = [];

        for ($i = 1; $i < count($merged); $i++) {
            $prev = $merged[$i - 1];
            $curr = $merged[$i];
            $isCrossWing = $prev['end_wing'] !== $curr['start_wing'];
            if ($isCrossWing) {
                $crossWingHops++;
            }

            $gStart = $prev['end'];
            $gEnd = $curr['start'];
            $gapTotal = $gEnd - $gStart;
            if ($gapTotal <= 0) {
                continue;
            }

            // Lunch overlap applies only when an active lunch window exists (manual teacher slot or enabled wing policy).
            $lunchOverlap = $lunchEnabled ? max(0, min($gEnd, $lunchEnd) - max($gStart, $lunchStart)) : 0;
            $outsideLunch = max(0, $gapTotal - $lunchOverlap);

            $lunchTravelHere = 0;
            $directTravelHere = 0;
            $transitHere = 0;
            $roomBreakHere = 0;
            $lunchGapHere = 0;
            $freeGapHere = 0;

            if ($isCrossWing) {
                // Rule 2 & 3: Cross-wing transfer (both across lunch and outside lunch) counts in Duty Time with explicit tag.
                $lunchTravelHere = $lunchOverlap;
                $directTravelHere = $outsideLunch;
                $transitHere = $gapTotal;
                $gapKind = match (true) {
                    $lunchTravelHere > 0 && $directTravelHere === 0 => 'LUNCH_AS_TRAVEL',
                    $lunchTravelHere > 0 => 'LUNCH_AND_WING_TRAVEL',
                    default => 'WING_TRAVEL',
                };
            } else {
                // Rule 5: Room/washroom break is system/room-level only (uses the exact time selected per room; NOT calculated on teachers).
                $lunchGapHere = $lunchOverlap;
                $roomBreakHere = 0;
                $freeGapHere = $outsideLunch;
                $gapKind = match (true) {
                    $lunchOverlap > 0 && $outsideLunch === 0 => 'LUNCH_WINDOW',
                    $lunchOverlap > 0 => 'LUNCH_AND_FREE_GAP',
                    default => 'FREE_GAP',
                };
            }

            $lunchTravelMinutes += $lunchTravelHere;
            $directTravelMinutes += $directTravelHere;
            $crossWingTransitMinutes += $transitHere;
            $roomBreakMinutes += $roomBreakHere;
            $lunchBreakGapMinutes += $lunchGapHere;
            $freeGapMinutes += $freeGapHere;

            $gapEvents[] = [
                'window' => $this->formatRange($gStart, $gEnd),
                'total_minutes' => $gapTotal,
                'from_wing' => $prev['end_wing'],
                'to_wing' => $curr['start_wing'],
                'cross_wing' => $isCrossWing,
                'gap_kind' => $gapKind,
                'lunch_travel_minutes' => $lunchTravelHere,
                'direct_travel_minutes' => $directTravelHere,
                'cross_wing_transit_credited_minutes' => $transitHere,
                'room_break_minutes' => $roomBreakHere,
                'lunch_break_gap_minutes' => $lunchGapHere,
                'free_gap_minutes' => $freeGapHere,
                'pre_lunch_excluded_minutes' => 0,
                'mid_break_credited_minutes' => 0,
                'excess_uncredited_minutes' => 0,
            ];
        }

        $wingsUnique = array_values(array_unique($wingsOrdered));
        $firstStartMin = $merged[0]['start'];
        $lastEndMin = $merged[count($merged) - 1]['end'];
        $patternBlocks = [];

        foreach ($dayTasks->sortBy('start_time') as $t) {
            $ts = $this->clashService->toMinutes((string) $t->start_time);
            $te = $this->clashService->toMinutes((string) $t->end_time);
            $kind = $t->task_type === 'LUNCH_BREAK'
                ? (($hasExplicitLunch && $ts === $lunchStart && $te === $lunchEnd) || ($ts >= ($lunchStart - 45) && $te <= ($lunchEnd + 60)) ? 'LUNCH_WINDOW' : 'MORNING_BREAK')
                : 'TASK';
            $patternBlocks[] = [
                'kind' => $kind,
                'start' => substr((string) $t->start_time, 0, 5),
                'end' => substr((string) $t->end_time, 0, 5),
                'minutes' => max(0, $te - $ts),
                'label' => $t->task_type === 'LUNCH_BREAK'
                    ? ($t->batch_display ?: ($kind === 'LUNCH_WINDOW' ? 'Lunch Window' : 'Short Break'))
                    : ($t->subject ?: $t->batch_display ?: TaskTypeOption::labelFor($t->task_type)),
                'campus_code' => $t->campus?->code,
            ];
        }

        foreach ($gapEvents as $gev) {
            [$gsStr, $geStr] = array_pad(explode('–', (string) $gev['window']), 2, '');
            if ($gsStr === '' || $geStr === '') {
                continue;
            }
            $kind = (string) ($gev['gap_kind'] ?? 'FREE_GAP');
            $patternBlocks[] = [
                'kind' => $kind,
                'start' => $gsStr,
                'end' => $geStr,
                'minutes' => (int) $gev['total_minutes'],
                'label' => match ($kind) {
                    'LUNCH_AS_TRAVEL' => 'Lunch Break + Wing Transfer',
                    'LUNCH_AND_WING_TRAVEL' => 'Lunch + Wing Transfer',
                    'WING_TRAVEL' => 'Wing Transfer',
                    'LUNCH_WINDOW' => 'Lunch Break',
                    'LUNCH_AND_FREE_GAP' => 'Lunch & Free Gap',
                    default => 'Free Gap',
                },
                'campus_code' => $gev['cross_wing'] ? "{$gev['from_wing']} -> {$gev['to_wing']}" : $gev['from_wing'],
            ];
        }

        usort($patternBlocks, fn (array $a, array $b): int => strcmp((string) $a['start'], (string) $b['start']));

        $fmt = static fn (int $m): string => sprintf('%02d:%02d', intdiv($m, 60), $m % 60);

        $lunchTracking = $this->buildLunchBreakTracking(
            dayTasks: $dayTasks,
            dutyTasks: $dutyTasks,
            lunchStart: $lunchStart,
            lunchEnd: $lunchEnd,
            hasExplicitLunch: $hasExplicitLunch,
            lunchEnabled: $lunchEnabled,
            lateAlertMins: (int) ($effectivePolicy['lunch_break_late_alert_minutes'] ?? 5),
        );

        return [
            'raw_minutes' => $rawMinutes,
            'overlap_deducted_minutes' => max(0, $rawMinutes - $uniqueClassMinutes),
            'active_unique_minutes' => $uniqueClassMinutes,
            'lunch_travel_minutes' => $lunchTravelMinutes,
            'direct_travel_minutes' => $directTravelMinutes,
            'cross_wing_transit_minutes' => $crossWingTransitMinutes,
            'room_break_minutes' => 0,
            'lunch_break_gap_minutes' => $lunchBreakGapMinutes,
            'free_gap_minutes' => $freeGapMinutes,
            'mid_break_working_minutes' => 0,
            'excluded_pre_lunch_minutes' => 0,
            'excess_uncredited_minutes' => 0,
            'admin_effective_working_minutes' => $uniqueClassMinutes + $crossWingTransitMinutes,
            'by_type_minutes' => $byType,
            'wings_covered' => $wingsUnique,
            'is_multi_wing' => count($wingsUnique) > 1,
            'cross_wing_hops' => $crossWingHops,
            'lunch_source' => $resolvedLunch['source'] ?? 'WING_POLICY',
            'lunch_window' => $lunchEnabled ? $this->formatRange($lunchStart, $lunchEnd) : 'Disabled',
            'lunch_break_enabled' => $lunchEnabled,
            'lunch_break_tracking' => $lunchTracking,
            'morning_breaks' => $resolvedLunch['morning_breaks'],
            'gap_events' => $gapEvents,
            'daily_pattern' => [
                'first_start' => $fmt($firstStartMin),
                'last_end' => $fmt($lastEndMin),
                'blocks' => $patternBlocks,
            ],
        ];
    }

    /**
     * Compute scheduled vs actual lunch break received for a teacher on a given day.
     *
     * @param  Collection<int, FacultyDprTask>  $dayTasks
     * @param  Collection<int, FacultyDprTask>  $dutyTasks
     * @return array<string, mixed>
     */
    private function buildLunchBreakTracking(
        Collection $dayTasks,
        Collection $dutyTasks,
        int $lunchStart,
        int $lunchEnd,
        bool $hasExplicitLunch,
        bool $lunchEnabled,
        int $lateAlertMins,
    ): array {
        $scheduledMinutes = max(0, $lunchEnd - $lunchStart);
        $fmt = static fn (int $m): string => sprintf('%02d:%02d', intdiv($m, 60), $m % 60);

        if (! $lunchEnabled) {
            return [
                'mode' => 'DISABLED',
                'enabled' => false,
                'scheduled_start' => null,
                'scheduled_end' => null,
                'scheduled_window' => 'Disabled',
                'scheduled_minutes' => 0,
                'actual_start' => null,
                'actual_end' => null,
                'actual_received_minutes' => null,
                'shortfall_minutes' => 0,
                'overrun_minutes' => 0,
                'is_estimated' => false,
                'status' => 'DISABLED',
            ];
        }

        $mode = $hasExplicitLunch ? 'SLOT' : 'WING_POLICY';
        $scheduledWindow = $this->formatRange($lunchStart, $lunchEnd);

        // Identify last duty ending before/near lunch and first duty starting after/near lunch
        $preTask = null;
        $postTask = null;
        foreach ($dutyTasks as $t) {
            $ts = $this->clashService->toMinutes((string) $t->start_time);
            $te = $this->clashService->toMinutes((string) $t->end_time);
            if ($te <= $lunchStart + 30) {
                $preTask = $t;
            } elseif ($postTask === null && $ts >= $lunchEnd - 30) {
                $postTask = $t;
            }
        }

        if ($preTask === null && $postTask === null) {
            return [
                'mode' => $mode,
                'enabled' => true,
                'scheduled_start' => $fmt($lunchStart),
                'scheduled_end' => $fmt($lunchEnd),
                'scheduled_window' => $scheduledWindow,
                'scheduled_minutes' => $scheduledMinutes,
                'actual_start' => null,
                'actual_end' => null,
                'actual_received_minutes' => null,
                'shortfall_minutes' => 0,
                'overrun_minutes' => 0,
                'is_estimated' => false,
                'status' => 'SCHEDULED',
            ];
        }

        $preTask?->loadMissing('monitoringLog');
        $postTask?->loadMissing('monitoringLog');
        $preLog = $preTask?->monitoringLog;
        $postLog = $postTask?->monitoringLog;
        $hasActualTimes = $preLog?->actual_out_time !== null && $postLog?->actual_in_time !== null;

        if ($preTask !== null && $postTask !== null) {
            $postEffectiveIn = $postLog?->effectiveTeacherInTime((string) $postTask->start_time);
            $actualStart = $hasActualTimes
                ? $this->clashService->toMinutes((string) $preLog->actual_out_time)
                : $this->clashService->toMinutes((string) $preTask->end_time);
            $actualEnd = ($hasActualTimes && $postEffectiveIn !== null)
                ? $this->clashService->toMinutes($postEffectiveIn)
                : $this->clashService->toMinutes((string) $postTask->start_time);
            $received = max(0, $actualEnd - $actualStart);
            $shortfall = max(0, $scheduledMinutes - $received);
            $overrun = max(0, $received - $scheduledMinutes);
            $status = match (true) {
                $received <= 0 => 'MISSED',
                $shortfall > 2 => 'SHORT_LUNCH',
                $overrun > $lateAlertMins => 'OVERRUN',
                default => 'RECEIVED_FULL',
            };

            return [
                'mode' => $mode,
                'enabled' => true,
                'scheduled_start' => $fmt($lunchStart),
                'scheduled_end' => $fmt($lunchEnd),
                'scheduled_window' => $scheduledWindow,
                'scheduled_minutes' => $scheduledMinutes,
                'actual_start' => $fmt($actualStart),
                'actual_end' => $fmt($actualEnd),
                'actual_received_minutes' => $received,
                'shortfall_minutes' => $shortfall,
                'overrun_minutes' => $overrun,
                'is_estimated' => ! $hasActualTimes,
                'status' => $status,
            ];
        }

        return [
            'mode' => $mode,
            'enabled' => true,
            'scheduled_start' => $fmt($lunchStart),
            'scheduled_end' => $fmt($lunchEnd),
            'scheduled_window' => $scheduledWindow,
            'scheduled_minutes' => $scheduledMinutes,
            'actual_start' => $fmt($lunchStart),
            'actual_end' => $fmt($lunchEnd),
            'actual_received_minutes' => $scheduledMinutes,
            'shortfall_minutes' => 0,
            'overrun_minutes' => 0,
            'is_estimated' => true,
            'status' => 'SCHEDULED',
        ];
    }

    /**
     * Build Admin-only multi-wing break & working hours breakdown across a date range.
     *
     * @param  Collection<int, FacultyDprTask>  $tasks
     * @return array<string, mixed>
     */
    public function buildPeriodReport(Collection $tasks, ?OperationalPolicy $policy = null, ?string $dateYmd = null): array
    {
        $headerDate = $dateYmd ?? $tasks->max(static fn (FacultyDprTask $t): ?string => $t->schedule_date?->toDateString());
        $headerPolicy = $policy ?? ($headerDate !== null ? OperationalPolicy::forDate($headerDate) : OperationalPolicy::current());

        EffectiveSegmentResolver::preloadActiveSegments($tasks);
        $hasShiftSchema = EffectiveSegmentResolver::hasSchema();
        $tasksByFacId = collect();
        $facultyLookup = [];
        foreach ($tasks as $t) {
            if ($t->faculty !== null) {
                $facultyLookup[(int) $t->faculty->id] = $t->faculty;
            }
            if ((bool) ($t->has_mid_lecture_shift ?? false) && $hasShiftSchema) {
                $seenSegFacs = [];
                foreach (EffectiveSegmentResolver::activeSegmentsForTask($t) as $seg) {
                    $sfid = $seg['assigned_faculty_id'];
                    if ($sfid === null || isset($seenSegFacs[(int) $sfid])) {
                        continue;
                    }
                    if (in_array($seg['segment_kind'], [
                        \App\Models\FacultyDprTaskSegment::KIND_SELF_STUDY_REMAINDER,
                        \App\Models\FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER,
                    ], true)) {
                        continue;
                    }
                    $seenSegFacs[(int) $sfid] = true;
                    $bucket = $tasksByFacId->get((int) $sfid, collect());
                    $bucket->push($t);
                    $tasksByFacId->put((int) $sfid, $bucket);
                }
                continue;
            }
            $ownerFid = (int) ($t->faculty_id ?? 0);
            if ($ownerFid <= 0) {
                continue;
            }
            $bucket = $tasksByFacId->get($ownerFid, collect());
            $bucket->push($t);
            $tasksByFacId->put($ownerFid, $bucket);
        }

        $missingFacIds = array_values(array_diff(
            $tasksByFacId->keys()->map(static fn ($id): int => (int) $id)->all(),
            array_keys($facultyLookup),
        ));
        if ($missingFacIds !== []) {
            foreach (Faculty::query()->with('homeCampus')->whereIn('id', $missingFacIds)->get() as $mf) {
                $facultyLookup[(int) $mf->id] = $mf;
            }
        }

        $rows = [];
        $summary = [
            'faculty_count' => 0,
            'multi_wing_faculty_count' => 0,
            'total_class_minutes' => 0,
            'total_lunch_travel_minutes' => 0,
            'total_direct_travel_minutes' => 0,
            'total_cross_wing_transit_minutes' => 0,
            'total_room_break_minutes' => 0,
            'total_free_gap_minutes' => 0,
            'total_mid_break_working_minutes' => 0,
            'total_pre_lunch_excluded_minutes' => 0,
            'total_excess_uncredited_minutes' => 0,
            'total_admin_working_minutes' => 0,
        ];

        foreach ($tasksByFacId as $facId => $facTasks) {
            $faculty = $facultyLookup[(int) $facId] ?? null;
            if ($faculty === null) {
                continue;
            }

            $byDate = $facTasks->groupBy(fn (FacultyDprTask $t): string => $t->schedule_date->toDateString());
            $classMins = 0;
            $lunchTravelMins = 0;
            $directTravelMins = 0;
            $transitMins = 0;
            $roomBreakMins = 0;
            $lunchGapMins = 0;
            $freeGapMins = 0;
            $hops = 0;
            $wingsSet = [];
            $allGaps = [];

            foreach ($byDate as $dStr => $dayTasks) {
                $dayPolicy = $policy ?? OperationalPolicy::forDate((string) $dStr);
                $dayRes = $this->analyzeDayTasks($dayTasks, $dayPolicy, (string) $dStr, (int) $facId);
                $classMins += $dayRes['active_unique_minutes'];
                $lunchTravelMins += $dayRes['lunch_travel_minutes'] ?? 0;
                $directTravelMins += $dayRes['direct_travel_minutes'] ?? 0;
                $transitMins += $dayRes['cross_wing_transit_minutes'] ?? 0;
                $roomBreakMins += $dayRes['room_break_minutes'] ?? 0;
                $lunchGapMins += $dayRes['lunch_break_gap_minutes'] ?? 0;
                $freeGapMins += $dayRes['free_gap_minutes'] ?? 0;
                $hops += $dayRes['cross_wing_hops'];
                foreach ($dayRes['wings_covered'] as $w) {
                    $wingsSet[$w] = true;
                }
                foreach ($dayRes['gap_events'] as $gev) {
                    $allGaps[] = array_merge($gev, ['date' => $dStr]);
                }
            }

            if ($classMins === 0 && $transitMins === 0 && $roomBreakMins === 0 && $freeGapMins === 0) {
                continue;
            }

            $wingsCovered = array_keys($wingsSet);
            $isMultiWing = count($wingsCovered) > 1;

            $totalDutyMins = $classMins + $transitMins;
            $summary['faculty_count']++;
            if ($isMultiWing) {
                $summary['multi_wing_faculty_count']++;
            }
            $summary['total_class_minutes'] += $classMins;
            $summary['total_lunch_travel_minutes'] += $lunchTravelMins;
            $summary['total_direct_travel_minutes'] += $directTravelMins;
            $summary['total_cross_wing_transit_minutes'] += $transitMins;
            $summary['total_room_break_minutes'] += 0;
            $summary['total_free_gap_minutes'] += $freeGapMins;
            $summary['total_admin_working_minutes'] += $totalDutyMins;

            $rows[] = [
                'faculty_id' => $faculty->id,
                'faculty_code' => $faculty->faculty_code,
                'faculty_name' => $faculty->name,
                'home_campus_code' => $faculty->homeCampus?->code ?? 'NA',
                'wings_covered' => implode(', ', $wingsCovered),
                'is_multi_wing' => $isMultiWing,
                'cross_wing_hops' => $hops,
                'days_count' => $byDate->count(),
                'pure_class_minutes' => $classMins,
                'lunch_travel_minutes' => $lunchTravelMins,
                'direct_travel_minutes' => $directTravelMins,
                'cross_wing_transit_minutes' => $transitMins,
                'room_break_minutes' => 0,
                'lunch_break_gap_minutes' => $lunchGapMins,
                'free_gap_minutes' => $freeGapMins,
                'mid_break_working_minutes' => 0,
                'excluded_pre_lunch_minutes' => 0,
                'excess_uncredited_minutes' => 0,
                'admin_working_minutes' => $totalDutyMins,
                'gap_samples' => array_slice($allGaps, 0, 5),
            ];
        }

        usort(
            $rows,
            fn (array $a, array $b): int => [$b['cross_wing_transit_minutes'], $b['pure_class_minutes']]
                <=> [$a['cross_wing_transit_minutes'], $a['pure_class_minutes']]
        );

        $wingPolicies = Campus::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(function (Campus $c) use ($headerPolicy, $headerDate): array {
                $eff = $c->effectiveBreakPolicy($headerPolicy, $headerDate);

                return [
                    'campus_id' => $c->id,
                    'code' => $c->code,
                    'name' => $c->name,
                    'lunch_break_enabled' => $eff['lunch_break_enabled'],
                    'lunch_window' => $eff['lunch_break_enabled'] ? "{$eff['lunch_window_start']}–{$eff['lunch_window_end']}" : 'Off',
                    'mid_break_max_minutes' => $eff['mid_break_max_minutes'],
                    'cross_wing_transit_max_minutes' => $eff['cross_wing_transit_max_minutes'],
                    'is_wing_override' => $eff['is_wing_override'],
                ];
            })
            ->values()
            ->all();

        $headerLunchEnabled = (bool) ($headerPolicy->lunch_break_enabled ?? true);

        return [
            'policy' => [
                'lunch_break_enabled' => $headerLunchEnabled,
                'lunch_window' => $headerLunchEnabled ? "{$headerPolicy->lunch_window_start}–{$headerPolicy->lunch_window_end}" : 'Off',
                'mid_break_max_minutes' => 0,
                'cross_wing_transit_max_minutes' => 0,
            ],
            'wing_policies' => $wingPolicies,
            'summary' => $summary,
            'rows' => $rows,
        ];
    }

    public static function isBreakSlot(\App\Enums\TaskType|string|null $taskType): bool
    {
        return in_array(TaskTypeOption::normalizeCode($taskType), ['LUNCH_BREAK', 'ROOM_BREAK'], true);
    }

    public static function timeToMinutes(?string $raw): ?int
    {
        $clean = trim((string) $raw);
        if ($clean === '' || ! str_contains($clean, ':')) {
            return null;
        }
        $parts = explode(':', substr($clean, 0, 5));
        if (count($parts) < 2 || ! is_numeric($parts[0]) || ! is_numeric($parts[1])) {
            return null;
        }

        return ((int) $parts[0]) * 60 + ((int) $parts[1]);
    }

    /**
     * Derive canonical duration in minutes from start_time/end_time (falling back to stored duration_minutes).
     */
    public static function taskDurationMinutes(FacultyDprTask $task): int
    {
        $start = self::timeToMinutes((string) $task->start_time);
        $end = self::timeToMinutes((string) $task->end_time);
        if ($start !== null && $end !== null && $end > $start) {
            return $end - $start;
        }

        return max(0, (int) $task->duration_minutes);
    }

    /**
     * Sum deduplicated active duty minutes per (faculty, date) using merged [start_time, end_time) intervals.
     * Excludes break slots and any task type where counts_toward_duty_hours is false.
     *
     * @param  Collection<int, FacultyDprTask>  $tasks
     */
    public static function uniqueDutyMinutesForTasks(Collection $tasks): int
    {
        $buckets = [];
        $fallbackTotal = 0;

        foreach ($tasks as $task) {
            if (! $task instanceof FacultyDprTask) {
                continue;
            }
            $tDate = $task->schedule_date?->toDateString();
            if (self::isBreakSlot($task->task_type) || ! TaskTypeOption::countsTowardDutyHoursFor($task->task_type, $tDate)) {
                continue;
            }

            $dateKey = $task->schedule_date instanceof \DateTimeInterface
                ? $task->schedule_date->format('Y-m-d')
                : substr((string) $task->schedule_date, 0, 10);
            $facKey = $task->faculty_id !== null ? 'fac-'.$task->faculty_id : 'slot-'.$task->id;
            $key = $facKey.'|'.$dateKey;

            $start = self::timeToMinutes((string) $task->start_time);
            $end = self::timeToMinutes((string) $task->end_time);
            if ($start === null || $end === null || $end <= $start) {
                $fallbackTotal += max(0, (int) $task->duration_minutes);

                continue;
            }

            $buckets[$key][] = [$start, $end];
        }

        $total = $fallbackTotal;
        foreach ($buckets as $intervals) {
            usort($intervals, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
            $curStart = $intervals[0][0];
            $curEnd = $intervals[0][1];
            for ($i = 1, $n = count($intervals); $i < $n; $i++) {
                [$s, $e] = $intervals[$i];
                if ($s <= $curEnd) {
                    if ($e > $curEnd) {
                        $curEnd = $e;
                    }
                } else {
                    $total += $curEnd - $curStart;
                    $curStart = $s;
                    $curEnd = $e;
                }
            }
            $total += $curEnd - $curStart;
        }

        return $total;
    }

    /**
     * Resolve credited minutes for a task; when $facultyId is given, zero out minutes credited to a substitute.
     */
    public static function creditMinutesForFacultyTask(FacultyDprTask $task, ?int $facultyId = null): int
    {
        if ((bool) ($task->has_mid_lecture_shift ?? false)) {
            return EffectiveSegmentResolver::creditMinutesForFacultyTask($task, $facultyId);
        }

        $log = $task->monitoringLog;
        if ($log === null) {
            return 0;
        }
        if ($facultyId !== null && $log->credit_faculty_id !== null && (int) $log->credit_faculty_id !== $facultyId) {
            return 0;
        }

        return max(0, (int) $log->credit_minutes);
    }

    private function formatRange(int $startMin, int $endMin): string
    {
        $fmt = static fn (int $m): string => sprintf('%02d:%02d', intdiv($m, 60), $m % 60);

        return $fmt($startMin).'–'.$fmt($endMin);
    }
}
