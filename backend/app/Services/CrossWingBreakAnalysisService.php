<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Campus;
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

        $dutyTasks = $dayTasks
            ->filter(fn (FacultyDprTask $t): bool => TaskTypeOption::countsTowardDutyHoursFor($t->task_type))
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
    ): array {
        $campus = $wingCampus ?? $this->resolveWingCampusForTasks($dayTasks);
        if ($campus !== null) {
            return $campus->effectiveBreakPolicy($globalPolicy);
        }

        return [
            'lunch_window_start' => $globalPolicy->lunch_window_start,
            'lunch_window_end' => $globalPolicy->lunch_window_end,
            'mid_break_max_minutes' => (int) $globalPolicy->mid_break_max_minutes,
            'cross_wing_transit_max_minutes' => (int) ($globalPolicy->cross_wing_transit_max_minutes ?? 20),
            'lunch_break_late_alert_minutes' => (int) $globalPolicy->lunch_break_late_alert_minutes,
            'is_wing_override' => false,
        ];
    }

    public function resolveLunchWindow(Collection $dayTasks, OperationalPolicy $policy, ?Campus $wingCampus = null): array
    {
        $effective = $this->resolveEffectiveBreakPolicy($dayTasks, $policy, $wingCampus);
        $policyStart = $this->clashService->toMinutes($effective['lunch_window_start'].':00');
        $policyEnd = $this->clashService->toMinutes($effective['lunch_window_end'].':00');

        $lunchTasks = $dayTasks
            ->filter(fn (FacultyDprTask $t): bool => $t->task_type === 'LUNCH_BREAK')
            ->sortBy('start_time')
            ->values();

        $explicitLunch = null;
        $morningBreaks = [];

        foreach ($lunchTasks as $lt) {
            $ls = $this->clashService->toMinutes((string) $lt->start_time);
            $le = $this->clashService->toMinutes((string) $lt->end_time);
            $labelText = strtoupper(trim((string) ($lt->batch_display.' '.$lt->short_class_label.' '.$lt->subject)));

            $isExplicitLunchLabel = str_contains($labelText, 'LUNCH');
            $nearPolicyWindow = $le > ($policyStart - 45) && $ls < ($policyEnd + 60);

            if ($explicitLunch === null && ($isExplicitLunchLabel || $nearPolicyWindow)) {
                $explicitLunch = [$ls, $le];

                continue;
            }

            if ($ls < $policyStart) {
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
                'morning_breaks' => $morningBreaks,
            ];
        }

        return [
            'start' => $policyStart,
            'end' => $policyEnd,
            'has_explicit_lunch' => false,
            'morning_breaks' => $morningBreaks,
        ];
    }

    /**
     * Analyze a single faculty member's single-day tasks across ALL wings/campuses.
     *
     * Rules (driven by Super Admin OperationalPolicy):
     * - Teacher View sees strictly `active_unique_minutes` (actual live class/duty hours only).
     * - Pre-lunch free gaps (`before lunch_window_start`) receive 0 break working credit.
     * - Mid-day / between-lectures gaps (up to `mid_break_max_minutes`, default 40m) count as
     *   Admin working time in the separate Admin Cross-Wing & Break Working Hours Report.
     *
     * @param  Collection<int, FacultyDprTask>  $dayTasks
     * @return array<string, mixed>
     */
    public function analyzeDayTasks(Collection $dayTasks, ?OperationalPolicy $policy = null): array
    {
        $policy ??= OperationalPolicy::current();

        $wingCampus = $this->resolveWingCampusForTasks($dayTasks);
        $effectivePolicy = $this->resolveEffectiveBreakPolicy($dayTasks, $policy, $wingCampus);
        $resolvedLunch = $this->resolveLunchWindow($dayTasks, $policy, $wingCampus);
        $lunchStart = $resolvedLunch['start'];
        $lunchEnd = $resolvedLunch['end'];
        $hasExplicitLunch = $resolvedLunch['has_explicit_lunch'];
        $dutyTasks = $dayTasks
            ->filter(fn (FacultyDprTask $t): bool => TaskTypeOption::countsTowardDutyHoursFor($t->task_type))
            ->sortBy('start_time')
            ->values();

        if ($dutyTasks->isEmpty()) {
            return [
                'raw_minutes' => 0,
                'overlap_deducted_minutes' => 0,
                'active_unique_minutes' => 0,
                'mid_break_working_minutes' => 0,
                'cross_wing_transit_minutes' => 0,
                'excluded_pre_lunch_minutes' => 0,
                'excess_uncredited_minutes' => 0,
                'admin_effective_working_minutes' => 0,
                'by_type_minutes' => [],
                'wings_covered' => [],
                'is_multi_wing' => false,
                'cross_wing_hops' => 0,
                'lunch_window' => $this->formatRange($lunchStart, $lunchEnd),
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
                'priority' => TaskTypeOption::priorityRankFor($task->task_type),
                'wing' => $wingCode,
            ];
            $wingsOrdered[] = $wingCode;
        }

        if ($segments === []) {
            return [
                'raw_minutes' => 0,
                'overlap_deducted_minutes' => 0,
                'active_unique_minutes' => 0,
                'mid_break_working_minutes' => 0,
                'cross_wing_transit_minutes' => 0,
                'excluded_pre_lunch_minutes' => 0,
                'excess_uncredited_minutes' => 0,
                'admin_effective_working_minutes' => 0,
                'by_type_minutes' => [],
                'wings_covered' => [],
                'is_multi_wing' => false,
                'cross_wing_hops' => 0,
                'lunch_window' => $this->formatRange($lunchStart, $lunchEnd),
                'gap_events' => [],
            ];
        }

        $minuteWinner = [];
        foreach ($segments as $seg) {
            for ($m = $seg['start']; $m < $seg['end']; $m++) {
                if (! isset($minuteWinner[$m]) || $seg['priority'] < $minuteWinner[$m]['priority']) {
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
            if ($seg['start'] <= $merged[$lastIdx]['end']) {
                if ($seg['end'] >= $merged[$lastIdx]['end']) {
                    $merged[$lastIdx]['end'] = $seg['end'];
                    $merged[$lastIdx]['end_wing'] = $seg['wing'];
                }
            } else {
                $merged[] = [
                    'start' => $seg['start'],
                    'end' => $seg['end'],
                    'start_wing' => $seg['wing'],
                    'end_wing' => $seg['wing'],
                ];
            }
        }

        $maxMidBreak = max(0, (int) $effectivePolicy['mid_break_max_minutes']);
        $transitMaxMinutes = max(0, (int) ($effectivePolicy['cross_wing_transit_max_minutes'] ?? $policy->cross_wing_transit_max_minutes ?? 20));
        $midBreakWorkingMinutes = 0;
        $crossWingTransitMinutes = 0;
        $excludedPreLunchMinutes = 0;
        $excessUncreditedMinutes = 0;
        $crossWingHops = 0;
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

            $preLunchSlice = $gStart < $lunchStart ? max(0, min($gEnd, $lunchStart) - $gStart) : 0;
            $postLunchStart = max($gStart, $lunchStart);
            $postLunchSlice = max(0, $gEnd - $postLunchStart);

            $creditedHere = 0;
            $creditedTransitHere = 0;
            $excludedPreHere = 0;
            $excessHere = 0;

            if ($isCrossWing) {
                if ($preLunchSlice > 0) {
                    $creditedTransitHere = min($preLunchSlice, $transitMaxMinutes);
                    $excludedPreHere = max(0, $preLunchSlice - $creditedTransitHere);
                    $creditedHere += $creditedTransitHere;
                }
                if ($postLunchSlice > 0) {
                    $touchesExplicitLunch = $hasExplicitLunch
                        && $postLunchStart < $lunchEnd
                        && $gEnd > $lunchStart;

                    if ($postLunchSlice <= $maxMidBreak) {
                        $creditedHere += $postLunchSlice;
                    } elseif ($touchesExplicitLunch && $postLunchSlice <= ($maxMidBreak + 15)) {
                        $creditedHere += $maxMidBreak;
                        $excessHere += $postLunchSlice - $maxMidBreak;
                    } else {
                        $excessHere += $postLunchSlice;
                    }
                }
            } else {
                if ($preLunchSlice > 0) {
                    $excludedPreHere = $preLunchSlice;
                }
                if ($postLunchSlice > 0) {
                    $touchesExplicitLunch = $hasExplicitLunch
                        && $postLunchStart < $lunchEnd
                        && $gEnd > $lunchStart;

                    if ($postLunchSlice <= $maxMidBreak) {
                        $creditedHere = $postLunchSlice;
                    } elseif ($touchesExplicitLunch && $postLunchSlice <= ($maxMidBreak + 15)) {
                        $creditedHere = $maxMidBreak;
                        $excessHere = $postLunchSlice - $maxMidBreak;
                    } else {
                        $excessHere = $postLunchSlice;
                    }
                }
            }

            $excludedPreLunchMinutes += $excludedPreHere;
            $midBreakWorkingMinutes += $creditedHere;
            $crossWingTransitMinutes += $creditedTransitHere;
            $excessUncreditedMinutes += $excessHere;

            $gapEvents[] = [
                'window' => $this->formatRange($gStart, $gEnd),
                'total_minutes' => $gapTotal,
                'from_wing' => $prev['end_wing'],
                'to_wing' => $curr['start_wing'],
                'cross_wing' => $isCrossWing,
                'pre_lunch_excluded_minutes' => $excludedPreHere,
                'mid_break_credited_minutes' => $creditedHere,
                'cross_wing_transit_credited_minutes' => $creditedTransitHere,
                'excess_uncredited_minutes' => $excessHere,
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
                ? ($ts >= ($lunchStart - 45) && $te <= ($lunchEnd + 60) ? 'LUNCH_WINDOW' : 'MORNING_BREAK')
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
            $kind = $gev['pre_lunch_excluded_minutes'] > 0 && $gev['mid_break_credited_minutes'] === 0
                ? 'PRE_LUNCH_GAP'
                : ($gev['mid_break_credited_minutes'] > 0 ? 'MID_BREAK_GAP' : 'EXCESS_GAP');
            $patternBlocks[] = [
                'kind' => $kind,
                'start' => $gsStr,
                'end' => $geStr,
                'minutes' => (int) $gev['total_minutes'],
                'label' => $kind === 'PRE_LUNCH_GAP'
                    ? 'Pre-Lunch Free Gap'
                    : ($kind === 'MID_BREAK_GAP' ? 'Mid-Day Break' : 'Extended Free Window'),
                'campus_code' => $gev['cross_wing'] ? "{$gev['from_wing']} -> {$gev['to_wing']}" : $gev['from_wing'],
            ];
        }

        usort($patternBlocks, fn (array $a, array $b): int => strcmp((string) $a['start'], (string) $b['start']));

        $fmt = static fn (int $m): string => sprintf('%02d:%02d', intdiv($m, 60), $m % 60);

        return [
            'raw_minutes' => $rawMinutes,
            'overlap_deducted_minutes' => max(0, $rawMinutes - $uniqueClassMinutes),
            'active_unique_minutes' => $uniqueClassMinutes,
            'mid_break_working_minutes' => $midBreakWorkingMinutes,
            'cross_wing_transit_minutes' => $crossWingTransitMinutes,
            'excluded_pre_lunch_minutes' => $excludedPreLunchMinutes,
            'excess_uncredited_minutes' => $excessUncreditedMinutes,
            'admin_effective_working_minutes' => $uniqueClassMinutes + $midBreakWorkingMinutes,
            'by_type_minutes' => $byType,
            'wings_covered' => $wingsUnique,
            'is_multi_wing' => count($wingsUnique) > 1,
            'cross_wing_hops' => $crossWingHops,
            'lunch_window' => $this->formatRange($lunchStart, $lunchEnd),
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
     * Build Admin-only multi-wing break & working hours breakdown across a date range.
     *
     * @param  Collection<int, FacultyDprTask>  $tasks
     * @return array<string, mixed>
     */
    public function buildPeriodReport(Collection $tasks, ?OperationalPolicy $policy = null): array
    {
        $policy ??= OperationalPolicy::current();

        $byFaculty = $tasks->groupBy('faculty_id');
        $rows = [];
        $summary = [
            'faculty_count' => 0,
            'multi_wing_faculty_count' => 0,
            'total_class_minutes' => 0,
            'total_mid_break_working_minutes' => 0,
            'total_cross_wing_transit_minutes' => 0,
            'total_pre_lunch_excluded_minutes' => 0,
            'total_excess_uncredited_minutes' => 0,
            'total_admin_working_minutes' => 0,
        ];

        foreach ($byFaculty as $facTasks) {
            /** @var FacultyDprTask|null $sample */
            $sample = $facTasks->first();
            $faculty = $sample?->faculty;
            if ($faculty === null) {
                continue;
            }

            $byDate = $facTasks->groupBy(fn (FacultyDprTask $t): string => $t->schedule_date->toDateString());
            $classMins = 0;
            $midBreakMins = 0;
            $transitMins = 0;
            $preLunchExcl = 0;
            $excessMins = 0;
            $hops = 0;
            $wingsSet = [];
            $allGaps = [];

            foreach ($byDate as $dStr => $dayTasks) {
                $dayRes = $this->analyzeDayTasks($dayTasks, $policy);
                $classMins += $dayRes['active_unique_minutes'];
                $midBreakMins += $dayRes['mid_break_working_minutes'];
                $transitMins += $dayRes['cross_wing_transit_minutes'] ?? 0;
                $preLunchExcl += $dayRes['excluded_pre_lunch_minutes'];
                $excessMins += $dayRes['excess_uncredited_minutes'];
                $hops += $dayRes['cross_wing_hops'];
                foreach ($dayRes['wings_covered'] as $w) {
                    $wingsSet[$w] = true;
                }
                foreach ($dayRes['gap_events'] as $gev) {
                    $allGaps[] = array_merge($gev, ['date' => $dStr]);
                }
            }

            if ($classMins === 0 && $midBreakMins === 0 && $preLunchExcl === 0) {
                continue;
            }

            $wingsCovered = array_keys($wingsSet);
            $isMultiWing = count($wingsCovered) > 1;
            $adminTotal = $classMins + $midBreakMins;

            $summary['faculty_count']++;
            if ($isMultiWing) {
                $summary['multi_wing_faculty_count']++;
            }
            $summary['total_class_minutes'] += $classMins;
            $summary['total_mid_break_working_minutes'] += $midBreakMins;
            $summary['total_cross_wing_transit_minutes'] += $transitMins;
            $summary['total_pre_lunch_excluded_minutes'] += $preLunchExcl;
            $summary['total_excess_uncredited_minutes'] += $excessMins;
            $summary['total_admin_working_minutes'] += $adminTotal;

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
                'mid_break_working_minutes' => $midBreakMins,
                'cross_wing_transit_minutes' => $transitMins,
                'excluded_pre_lunch_minutes' => $preLunchExcl,
                'excess_uncredited_minutes' => $excessMins,
                'admin_working_minutes' => $adminTotal,
                'gap_samples' => array_slice($allGaps, 0, 5),
            ];
        }

        usort($rows, fn (array $a, array $b): int => $b['mid_break_working_minutes'] <=> $a['mid_break_working_minutes']);

        $wingPolicies = Campus::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(function (Campus $c) use ($policy): array {
                $eff = $c->effectiveBreakPolicy($policy);

                return [
                    'campus_id' => $c->id,
                    'code' => $c->code,
                    'name' => $c->name,
                    'lunch_window' => "{$eff['lunch_window_start']}–{$eff['lunch_window_end']}",
                    'mid_break_max_minutes' => $eff['mid_break_max_minutes'],
                    'cross_wing_transit_max_minutes' => $eff['cross_wing_transit_max_minutes'],
                    'is_wing_override' => $eff['is_wing_override'],
                ];
            })
            ->values()
            ->all();

        return [
            'policy' => [
                'lunch_window' => "{$policy->lunch_window_start}–{$policy->lunch_window_end}",
                'mid_break_max_minutes' => $policy->mid_break_max_minutes,
                'cross_wing_transit_max_minutes' => (int) ($policy->cross_wing_transit_max_minutes ?? 20),
            ],
            'wing_policies' => $wingPolicies,
            'summary' => $summary,
            'rows' => $rows,
        ];
    }

    private function formatRange(int $startMin, int $endMin): string
    {
        $fmt = static fn (int $m): string => sprintf('%02d:%02d', intdiv($m, 60), $m % 60);

        return $fmt($startMin).'–'.$fmt($endMin);
    }
}
