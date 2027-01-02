<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Models\Campus;
use App\Models\OcsSlot;
use App\Models\OperationalPolicy;
use App\Models\SchedulePublication;
use App\Models\User;
use App\Support\DateFilter;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

final class SchedulerSubmissionReportService
{
    public function __construct(
        private readonly AcademicCalendarService $calendarService,
    ) {}

    /**
     * Build Academic Head's All-Wings Scheduler Submission Early / On-Time / Late Report.
     * Note: Submission cutoff NEVER blocks schedulers ("no cap") — it strictly tracks timeliness.
     *
     * @return array<string, mixed>
     */
    /**
     * @param  int|list<int>|null  $campusId
     */
    public function buildReport(
        string $dateFrom,
        string $dateTo,
        int|array|null $campusId,
        User $viewer,
    ): array {
        $policy = Schema::hasTable('operational_policies') ? OperationalPolicy::forDate($dateTo) : null;
        $rawCutoff = Schema::hasColumn('operational_policies', 'scheduler_submission_cutoff')
            ? (string) ($policy?->scheduler_submission_cutoff ?: '17:00')
            : '17:00';
        $cutoffTime = preg_match('/^\d{2}:\d{2}$/', $rawCutoff) === 1 ? $rawCutoff : '17:00';
        $cutoffLabel = Carbon::createFromFormat('H:i', $cutoffTime, 'Asia/Kolkata')->format('h:i A').' IST (Prev Day)';

        $wingCampusIds = $viewer->wingRestrictedCampusIds();
        $requestedIds = is_array($campusId)
            ? array_values(array_unique(array_filter(array_map('intval', $campusId), static fn (int $id): bool => $id > 0)))
            : ($campusId !== null && $campusId > 0 ? [$campusId] : null);
        $effectiveCampusIds = $wingCampusIds !== null
            ? ($requestedIds !== null ? array_values(array_intersect($wingCampusIds, $requestedIds)) : $wingCampusIds)
            : $requestedIds;
        if ($effectiveCampusIds !== null && $effectiveCampusIds === []) {
            $effectiveCampusIds = [-1];
        }

        $campuses = Campus::query()
            ->where('is_active', true)
            ->when($effectiveCampusIds !== null, fn ($q) => $q->whereIn('id', $effectiveCampusIds))
            ->orderBy('sort_order')
            ->get(['id', 'code', 'name']);

        if ($campuses->isEmpty()) {
            return $this->emptyPayload($dateFrom, $dateTo, $cutoffTime, $cutoffLabel);
        }

        $start = Carbon::parse($dateFrom, 'Asia/Kolkata')->startOfDay();
        $end = Carbon::parse($dateTo, 'Asia/Kolkata')->startOfDay();
        if ($end->lessThan($start)) {
            [$start, $end] = [$end, $start];
            $dateFrom = $start->toDateString();
            $dateTo = $end->toDateString();
        }
        // Guard extremely large ranges to keep response snappy
        if ($start->diffInDays($end) > 120) {
            $start = $end->copy()->subDays(120);
            $dateFrom = $start->toDateString();
        }

        $campusIds = $campuses->pluck('id')->all();

        // Holiday map per wing
        $holidayByCampus = [];
        foreach ($campuses as $c) {
            $holidayByCampus[$c->id] = $this->calendarService->holidayWeightsMap($dateFrom, $dateTo, $c->id, false);
        }

        // OCS slot counts per date|campus
        $slotCounts = [];
        if (Schema::hasTable('ocs_slots')) {
            $sq = OcsSlot::query()
                ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                ->whereIn('campus_id', $campusIds)
                ->select(['schedule_date', 'campus_id']);
            DateFilter::range($sq, 'schedule_date', $dateFrom, $dateTo);
            foreach ($sq->get() as $sl) {
                $k = "{$sl->schedule_date->toDateString()}|{$sl->campus_id}";
                $slotCounts[$k] = ($slotCounts[$k] ?? 0) + 1;
            }
        }

        // SchedulePublication rows per date|campus
        $hasExtended = Schema::hasTable('schedule_publications')
            && Schema::hasColumn('schedule_publications', 'publish_kind');
        $pubsByKey = [];
        $globalPubsByDate = [];
        if (Schema::hasTable('schedule_publications')) {
            $pq = SchedulePublication::query()
                ->with('publisher:id,name')
                ->orderBy('published_at')
                ->orderBy('id');
            DateFilter::range($pq, 'schedule_date', $dateFrom, $dateTo);
            foreach ($pq->get() as $pub) {
                $ds = $pub->schedule_date->toDateString();
                if ($pub->campus_id === null) {
                    $globalPubsByDate[$ds][] = $pub;
                } else {
                    $pubsByKey["{$ds}|{$pub->campus_id}"][] = $pub;
                }
            }
        }

        $dailyRows = [];
        $wingStats = [];
        $schedulerStats = [];
        $totals = [
            'total_expected' => 0,
            'early_count' => 0,
            'on_time_count' => 0,
            'late_count' => 0,
            'auto_only_count' => 0,
            'not_submitted_count' => 0,
            'holiday_exempt_count' => 0,
            'post_cutoff_edits_count' => 0,
        ];
        $allVariances = [];

        foreach ($campuses as $c) {
            $wingStats[$c->id] = [
                'campus_id' => $c->id,
                'campus_code' => $c->code,
                'campus_name' => $c->name,
                'expected' => 0,
                'early_count' => 0,
                'on_time_count' => 0,
                'late_count' => 0,
                'auto_only_count' => 0,
                'not_submitted_count' => 0,
                'holiday_exempt_count' => 0,
                'post_cutoff_edits' => 0,
                '_variances' => [],
            ];
        }

        $cursor = $start->copy();
        while ($cursor->lessThanOrEqualTo($end)) {
            $dStr = $cursor->toDateString();
            $dayPolicy = Schema::hasTable('operational_policies') ? OperationalPolicy::forDate($dStr) : null;
            $rawDayCutoff = Schema::hasColumn('operational_policies', 'scheduler_submission_cutoff')
                ? (string) ($dayPolicy?->scheduler_submission_cutoff ?: $cutoffTime)
                : $cutoffTime;
            $dayCutoffTime = preg_match('/^\d{2}:\d{2}$/', $rawDayCutoff) === 1 ? $rawDayCutoff : $cutoffTime;
            $deadlineIst = $cursor->copy()->subDay()->setTimeFromTimeString($dayCutoffTime.':00');
            $deadlineLabel = $deadlineIst->format('d M, h:i A').' IST';

            foreach ($campuses as $c) {
                $key = "{$dStr}|{$c->id}";
                $isHoliday = ($holidayByCampus[$c->id][$dStr] ?? 0.0) >= 1.0;
                $slotsCount = $slotCounts[$key] ?? 0;

                $wingPubs = array_merge($pubsByKey[$key] ?? [], $globalPubsByDate[$dStr] ?? []);
                usort($wingPubs, static fn (SchedulePublication $a, SchedulePublication $b): int => ($a->published_at?->timestamp ?? 0) <=> ($b->published_at?->timestamp ?? 0));

                $manualInitial = null;
                $autoPub = null;
                $deltaEdits = 0;

                foreach ($wingPubs as $p) {
                    $kind = $hasExtended ? strtoupper((string) ($p->publish_kind ?? 'INITIAL')) : 'INITIAL';
                    $isAuto = $hasExtended ? (bool) ($p->is_auto_dispatched ?? false) : false;
                    if ($kind === 'EDIT_DELTA') {
                        $deltaEdits++;

                        continue;
                    }
                    if ($isAuto || $kind === 'AUTO_CUTOFF') {
                        $autoPub ??= $p;
                    } else {
                        $manualInitial ??= $p;
                    }
                }

                if ($isHoliday) {
                    $totals['holiday_exempt_count']++;
                    $wingStats[$c->id]['holiday_exempt_count']++;
                    $dailyRows[] = [
                        'schedule_date' => $dStr,
                        'campus_id' => $c->id,
                        'campus_code' => $c->code,
                        'campus_name' => $c->name,
                        'deadline_ist' => $deadlineLabel,
                        'submitted_at_ist' => '—',
                        'scheduler_name' => '—',
                        'slots_count' => $slotsCount,
                        'status' => 'HOLIDAY_EXEMPT',
                        'variance_minutes' => null,
                        'variance_label' => 'Holiday Exempt',
                        'post_cutoff_edits_count' => $deltaEdits,
                    ];

                    continue;
                }

                if ($manualInitial === null && $autoPub === null && $slotsCount === 0) {
                    // Empty day with no schedule — do not distort compliance denominator.
                    continue;
                }

                $totals['total_expected']++;
                $totals['post_cutoff_edits_count'] += $deltaEdits;
                $wingStats[$c->id]['expected']++;
                $wingStats[$c->id]['post_cutoff_edits'] += $deltaEdits;

                if ($manualInitial !== null && $manualInitial->published_at !== null) {
                    $pubIst = $manualInitial->published_at->copy()->setTimezone('Asia/Kolkata');
                    $varianceMin = (int) round(($pubIst->timestamp - $deadlineIst->timestamp) / 60);
                    $status = $varianceMin < 0 ? 'EARLY' : ($varianceMin === 0 ? 'ON_TIME' : 'LATE');
                    $varLabel = $varianceMin < 0
                        ? $this->formatMinutesLabel(abs($varianceMin)).' Early'
                        : ($varianceMin === 0 ? 'On Exact Time' : $this->formatMinutesLabel($varianceMin).' Late');
                    $schedulerName = $manualInitial->publisher?->name ?: 'Scheduler';
                    $schedulerKey = (string) ($manualInitial->published_by ?: $schedulerName);

                    $allVariances[] = $varianceMin;
                    $wingStats[$c->id]['_variances'][] = $varianceMin;
                    if ($status === 'EARLY') {
                        $totals['early_count']++;
                        $wingStats[$c->id]['early_count']++;
                    } elseif ($status === 'ON_TIME') {
                        $totals['on_time_count']++;
                        $wingStats[$c->id]['on_time_count']++;
                    } else {
                        $totals['late_count']++;
                        $wingStats[$c->id]['late_count']++;
                    }

                    if (! isset($schedulerStats[$schedulerKey])) {
                        $schedulerStats[$schedulerKey] = [
                            'scheduler_name' => $schedulerName,
                            'wings' => [],
                            'total_submissions' => 0,
                            'early_count' => 0,
                            'on_time_count' => 0,
                            'late_count' => 0,
                            'max_late_minutes' => 0,
                            'earliest_minutes' => 0,
                            '_variances' => [],
                        ];
                    }
                    $schedulerStats[$schedulerKey]['wings'][$c->code] = true;
                    $schedulerStats[$schedulerKey]['total_submissions']++;
                    $schedulerStats[$schedulerKey]['_variances'][] = $varianceMin;
                    if ($status === 'EARLY') {
                        $schedulerStats[$schedulerKey]['early_count']++;
                        $schedulerStats[$schedulerKey]['earliest_minutes'] = max(
                            $schedulerStats[$schedulerKey]['earliest_minutes'],
                            abs($varianceMin)
                        );
                    } elseif ($status === 'ON_TIME') {
                        $schedulerStats[$schedulerKey]['on_time_count']++;
                    } else {
                        $schedulerStats[$schedulerKey]['late_count']++;
                        $schedulerStats[$schedulerKey]['max_late_minutes'] = max(
                            $schedulerStats[$schedulerKey]['max_late_minutes'],
                            $varianceMin
                        );
                    }

                    $dailyRows[] = [
                        'schedule_date' => $dStr,
                        'campus_id' => $c->id,
                        'campus_code' => $c->code,
                        'campus_name' => $c->name,
                        'deadline_ist' => $deadlineLabel,
                        'submitted_at_ist' => $pubIst->format('d M, h:i A').' IST',
                        'scheduler_name' => $schedulerName,
                        'slots_count' => max($slotsCount, (int) $manualInitial->slots_count),
                        'status' => $status,
                        'variance_minutes' => $varianceMin,
                        'variance_label' => $varLabel,
                        'post_cutoff_edits_count' => $deltaEdits,
                    ];
                } elseif ($autoPub !== null) {
                    $totals['auto_only_count']++;
                    $wingStats[$c->id]['auto_only_count']++;
                    $pubIst = $autoPub->published_at?->copy()->setTimezone('Asia/Kolkata');
                    $dailyRows[] = [
                        'schedule_date' => $dStr,
                        'campus_id' => $c->id,
                        'campus_code' => $c->code,
                        'campus_name' => $c->name,
                        'deadline_ist' => $deadlineLabel,
                        'submitted_at_ist' => $pubIst ? $pubIst->format('d M, h:i A').' IST (Auto)' : 'Auto-Published',
                        'scheduler_name' => 'Auto-Cutoff System',
                        'slots_count' => max($slotsCount, (int) $autoPub->slots_count),
                        'status' => 'AUTO_ONLY',
                        'variance_minutes' => null,
                        'variance_label' => 'Missed — Auto-Published',
                        'post_cutoff_edits_count' => $deltaEdits,
                    ];
                } else {
                    $totals['not_submitted_count']++;
                    $wingStats[$c->id]['not_submitted_count']++;
                    $dailyRows[] = [
                        'schedule_date' => $dStr,
                        'campus_id' => $c->id,
                        'campus_code' => $c->code,
                        'campus_name' => $c->name,
                        'deadline_ist' => $deadlineLabel,
                        'submitted_at_ist' => 'Not Submitted',
                        'scheduler_name' => '—',
                        'slots_count' => $slotsCount,
                        'status' => 'NOT_SUBMITTED',
                        'variance_minutes' => null,
                        'variance_label' => 'Pending Submission',
                        'post_cutoff_edits_count' => $deltaEdits,
                    ];
                }
            }

            $cursor->addDay();
        }

        // Finalize wing summaries
        $wingSummary = [];
        foreach ($wingStats as $ws) {
            $vars = $ws['_variances'];
            unset($ws['_variances']);
            $onTimeGood = $ws['early_count'] + $ws['on_time_count'];
            $ws['avg_variance_minutes'] = $vars !== [] ? (int) round(array_sum($vars) / count($vars)) : 0;
            $ws['on_time_rate_pct'] = $ws['expected'] > 0 ? round(($onTimeGood / $ws['expected']) * 100, 1) : 0.0;
            $wingSummary[] = $ws;
        }

        // Finalize scheduler summaries
        $schedulerSummary = [];
        foreach ($schedulerStats as $ss) {
            $vars = $ss['_variances'];
            unset($ss['_variances']);
            $ss['wings'] = implode(', ', array_keys($ss['wings']));
            $ss['avg_variance_minutes'] = $vars !== [] ? (int) round(array_sum($vars) / count($vars)) : 0;
            $onTimeGood = $ss['early_count'] + $ss['on_time_count'];
            $ss['on_time_rate_pct'] = $ss['total_submissions'] > 0 ? round(($onTimeGood / $ss['total_submissions']) * 100, 1) : 0.0;
            $schedulerSummary[] = $ss;
        }
        usort($schedulerSummary, static fn (array $a, array $b): int => $b['late_count'] <=> $a['late_count'] ?: strcmp($a['scheduler_name'], $b['scheduler_name']));

        usort($dailyRows, static fn (array $a, array $b): int => strcmp($b['schedule_date'], $a['schedule_date']) ?: strcmp($a['campus_code'], $b['campus_code']));

        $onTimeTotal = $totals['early_count'] + $totals['on_time_count'];

        return [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'cutoff_time' => $cutoffTime,
            'cutoff_label' => $cutoffLabel,
            'no_cap_note' => 'Fixed reference deadline only — late submissions are NEVER blocked.',
            'summary' => array_merge($totals, [
                'avg_variance_minutes' => $allVariances !== [] ? (int) round(array_sum($allVariances) / count($allVariances)) : 0,
                'on_time_rate_pct' => $totals['total_expected'] > 0 ? round(($onTimeTotal / $totals['total_expected']) * 100, 1) : 0.0,
            ]),
            'wing_summary' => $wingSummary,
            'scheduler_summary' => $schedulerSummary,
            'daily_rows' => $dailyRows,
        ];
    }

    private function formatMinutesLabel(int $minutes): string
    {
        if ($minutes < 60) {
            return "{$minutes}m";
        }
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        return $m > 0 ? "{$h}h {$m}m" : "{$h}h";
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyPayload(string $dateFrom, string $dateTo, string $cutoffTime, string $cutoffLabel): array
    {
        return [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'cutoff_time' => $cutoffTime,
            'cutoff_label' => $cutoffLabel,
            'no_cap_note' => 'Fixed reference deadline only — late submissions are NEVER blocked.',
            'summary' => [
                'total_expected' => 0,
                'early_count' => 0,
                'on_time_count' => 0,
                'late_count' => 0,
                'auto_only_count' => 0,
                'not_submitted_count' => 0,
                'holiday_exempt_count' => 0,
                'post_cutoff_edits_count' => 0,
                'avg_variance_minutes' => 0,
                'on_time_rate_pct' => 0.0,
            ],
            'wing_summary' => [],
            'scheduler_summary' => [],
            'daily_rows' => [],
        ];
    }
}
