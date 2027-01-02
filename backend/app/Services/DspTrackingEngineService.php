<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Models\AcademicCalendarDay;
use App\Models\Campus;
use App\Models\DspChangeRequest;
use App\Models\DspLecture;
use App\Models\DspLectureSession;
use App\Models\DspPlan;
use App\Models\EodTeachingLog;
use App\Models\FacultyDprTask;
use App\Models\FacultyLeave;
use App\Models\OcsSlot;
use App\Models\OperationalPolicy;
use App\Models\User;
use App\Support\DateFilter;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class DspTrackingEngineService
{
    public const DELAY_REASONS = [
        'SLOW_PACE' => 'Topic took longer than planned',
        'DOUBT_TIME' => 'Extra student doubts / revision',
        'TEST_PREP' => 'Test discussion / exam preparation',
        'TEACHER_LEAVE' => 'Teacher approved leave',
        'NO_SUBSTITUTE' => 'No substitute arranged',
        'HOLIDAY_SHIFT' => 'Holiday / exam day shift',
        'CLASS_CANCELLED' => 'Class cancelled / admin event',
        'UNSPECIFIED_PENDING_REASON' => 'Delay reason pending (required by policy)',
        'OTHER' => 'Other operational reason',
    ];

    public function __construct(
        private readonly DualNotificationService $notificationService,
    ) {}

    /**
     * Resolve configured default period/lecture duration (minutes) for a wing,
     * falling back to Global OperationalPolicy (`default_period_minutes`) then 80.
     */
    public static function defaultPeriodMinutesForCampus(?int $campusId = null, ?string $dateYmd = null): int
    {
        $dateKey = $dateYmd !== null ? substr(trim($dateYmd), 0, 10) : 'current';
        $bucket = ($campusId !== null && $campusId > 0 ? (string) $campusId : 'global').'|'.$dateKey;
        $cache = app()->bound('pcp.memo.default_period_minutes')
            ? (array) app()->make('pcp.memo.default_period_minutes')
            : [];
        if (array_key_exists($bucket, $cache)) {
            return (int) $cache[$bucket];
        }

        $globalDefault = 80;
        $policy = null;
        if (Schema::hasTable('operational_policies')) {
            $policy = $dateYmd !== null
                ? OperationalPolicy::forDate($dateKey)
                : OperationalPolicy::current();
            if (Schema::hasColumn('operational_policies', 'default_period_minutes')) {
                $rawGlobal = (int) ($policy->default_period_minutes ?? 80);
                $globalDefault = max(20, min(240, $rawGlobal > 0 ? $rawGlobal : 80));
            }
        }

        $resolved = $globalDefault;
        if ($campusId !== null && $campusId > 0 && Schema::hasTable('campuses') && Schema::hasColumn('campuses', 'default_period_minutes')) {
            $campus = Campus::query()->find($campusId);
            if ($campus !== null) {
                $resolved = $campus->effectiveDefaultPeriodMinutes($policy, $dateYmd !== null ? $dateKey : null);
            }
        }

        $cache[$bucket] = $resolved;
        app()->instance('pcp.memo.default_period_minutes', $cache);

        return $resolved;
    }

    /**
     * Recompute planned dates, weekly milestones, and forecast end date using real OFFLINE_CLASS slots,
     * academic calendar holidays, and multi-session topic durations.
     */
    public function recomputePlanSchedule(DspPlan $plan): DspPlan
    {
        if (! Schema::hasTable('dsp_lectures')) {
            return $plan;
        }

        $plan->loadMissing('lectures');
        if ($plan->lectures->isEmpty()) {
            return $plan;
        }

        $startDateStr = $plan->start_date?->toDateString() ?? now('Asia/Kolkata')->toDateString();
        $policy = Schema::hasTable('operational_policies') ? OperationalPolicy::forDate($startDateStr) : null;
        $shiftHolidays = (bool) ($policy?->dsp_auto_shift_holiday ?? true);
        $shiftLeaves = (bool) ($policy?->dsp_auto_shift_leave ?? true);
        $hasNewCols = Schema::hasColumn('dsp_lectures', 'planned_sessions');
        $hasPlanCols = Schema::hasColumn('dsp_plans', 'forecast_end_date');

        $holidayDates = [];
        if ($shiftHolidays && Schema::hasTable('academic_calendar_days')) {
            $holidayDates = app(AcademicCalendarService::class)
                ->holidayWeightsMap(null, null, $plan->campus_id ? (int) $plan->campus_id : null, true);
        }

        // Skip owner teacher's full-day approved leaves when policy toggle `dsp_auto_shift_leave` is ON
        $ownerLeaveDates = [];
        if ($shiftLeaves && $hasPlanCols && $plan->owner_faculty_id && Schema::hasTable('faculty_leaves')) {
            $ownerLeaveDates = FacultyLeave::query()
                ->where('faculty_id', $plan->owner_faculty_id)
                ->where('status', 'APPROVED')
                ->tap(fn ($q) => DateFilter::gte($q, 'leave_date', $startDateStr))
                ->where(function ($q): void {
                    $q->whereNull('leave_scope')->orWhere('leave_scope', 'FULL_DAY');
                })
                ->get(['leave_date'])
                ->map(static fn ($lv): string => $lv->leave_date->toDateString())
                ->flip()
                ->all();
        }
        $skipDates = $holidayDates + $ownerLeaveDates;

        $startStr = $plan->start_date->toDateString();
        $isMasterTemplate = Schema::hasColumn('dsp_plans', 'is_master_plan') && (bool) $plan->is_master_plan;
        $normPlanBatch = self::normalizeBatchKey((string) $plan->batch_display);
        $actualSlotDates = [];
        if (! $isMasterTemplate) {
            $slotQuery = FacultyDprTask::query()
                ->where('campus_id', $plan->campus_id)
                ->where('task_type', 'OFFLINE_CLASS')
                ->where('status', ScheduleStatus::PUBLISHED->value)
                ->tap(fn ($q) => DateFilter::gte($q, 'schedule_date', $startStr))
                ->orderBy('schedule_date')
                ->orderBy('start_time')
                ->select(['schedule_date', 'batch_display', 'subject']);
            foreach ($slotQuery->cursor() as $t) {
                if (
                    self::normalizeBatchKey((string) $t->batch_display) !== $normPlanBatch
                    || ! self::subjectsMatch((string) $t->subject, (string) $plan->subject)
                ) {
                    continue;
                }
                $dStr = $t->schedule_date->toDateString();
                if (! isset($skipDates[$dStr])) {
                    $actualSlotDates[] = $dStr;
                }
            }
        }

        // Build expanded ordered session dates: actual published OCS dates first, then project Mon–Sat skipping holidays
        $totalSessionsNeeded = 0;
        foreach ($plan->lectures as $lec) {
            $sess = $hasNewCols
                ? max(1, (int) ($lec->planned_sessions ?: $lec->topic_planned_days ?: 1))
                : max(1, (int) ($lec->topic_planned_days ?: 1));
            $totalSessionsNeeded += $sess;
        }

        $sessionDates = $actualSlotDates;
        $cursor = $sessionDates !== []
            ? Carbon::parse(end($sessionDates), 'Asia/Kolkata')->addDay()
            : Carbon::parse($startStr, 'Asia/Kolkata');

        $guard = 0;
        while (count($sessionDates) < max(1, $totalSessionsNeeded) && $guard < 730) {
            $dStr = $cursor->toDateString();
            if (! $cursor->isSunday() && ! isset($skipDates[$dStr])) {
                $sessionDates[] = $dStr;
            }
            $cursor->addDay();
            $guard++;
        }

        $wingDefaultMins = self::defaultPeriodMinutesForCampus($plan->campus_id ? (int) $plan->campus_id : null);
        $defaultMins = $hasPlanCols ? max(20, (int) ($plan->default_minutes_per_lecture ?: $wingDefaultMins)) : $wingDefaultMins;
        $sessionIdx = 0;
        $planStartCarbon = Carbon::parse($startStr, 'Asia/Kolkata');
        $lastPlannedDateStr = $startStr;
        $uncompletedExtraSessions = 0;

        DB::transaction(function () use (
            $plan,
            $hasNewCols,
            $hasPlanCols,
            $sessionDates,
            $defaultMins,
            $planStartCarbon,
            &$sessionIdx,
            &$lastPlannedDateStr,
            &$uncompletedExtraSessions
        ): void {
            foreach ($plan->lectures->sortBy('lecture_no') as $lec) {
                $sessCount = $hasNewCols
                    ? max(1, (int) ($lec->planned_sessions ?: $lec->topic_planned_days ?: 1))
                    : max(1, (int) ($lec->topic_planned_days ?: 1));
                $plannedDaysCount = max(1, (int) ($lec->topic_planned_days ?: $sessCount));

                $firstDate = $sessionDates[$sessionIdx] ?? $lastPlannedDateStr;
                $endIdx = min(count($sessionDates) - 1, $sessionIdx + $plannedDaysCount - 1);
                $endDate = $sessionDates[$endIdx] ?? $firstDate;

                $weekNo = $hasNewCols && $lec->week_no !== null
                    ? max(1, (int) $lec->week_no)
                    : (int) max(1, floor($planStartCarbon->diffInDays(Carbon::parse($firstDate, 'Asia/Kolkata'), false) / 7) + 1);

                $updates = [
                    'topic_planned_days' => $plannedDaysCount,
                    'planned_day_index' => $sessionIdx + 1,
                    'planned_date' => $endDate,
                ];
                if ($hasNewCols) {
                    $updates['planned_sessions'] = $sessCount;
                    $updates['planned_minutes'] = $lec->planned_minutes > 0 ? (int) $lec->planned_minutes : ($sessCount * $defaultMins);
                    $updates['planned_start_date'] = $firstDate;
                    $updates['planned_end_date'] = $endDate;
                    $updates['week_no'] = $weekNo;
                    if (($lec->status ?? 'PENDING') !== 'COMPLETED') {
                        $remainingFactor = max(0.0, (100 - (int) ($lec->completion_pct ?? 0)) / 100);
                        $uncompletedExtraSessions += (int) ceil($sessCount * $remainingFactor);
                    }
                }
                $lec->update($updates);

                $lastPlannedDateStr = $endDate;
                $sessionIdx += $plannedDaysCount;
            }

            $planUpdates = [
                'total_lectures' => $plan->lectures->count(),
                'total_planned_days' => $sessionIdx,
            ];
            if ($hasPlanCols) {
                $forecast = $lastPlannedDateStr;
                $extraDelaySessions = 0;
                foreach ($plan->lectures as $l) {
                    if ((int) ($l->delay_days ?? 0) > 0 && ($l->status ?? '') !== 'COMPLETED') {
                        $extraDelaySessions += 1;
                    }
                }
                if ($extraDelaySessions > 0) {
                    $fc = Carbon::parse($lastPlannedDateStr, 'Asia/Kolkata');
                    for ($i = 0; $i < $extraDelaySessions; $i++) {
                        $fc->addDay();
                        if ($fc->isSunday()) {
                            $fc->addDay();
                        }
                    }
                    $forecast = $fc->toDateString();
                }
                $planUpdates['forecast_end_date'] = $forecast;
                if ($plan->target_end_date === null) {
                    $planUpdates['target_end_date'] = $lastPlannedDateStr;
                }
            }
            $plan->update($planUpdates);
        });

        return $plan->fresh('lectures');
    }

    /**
     * Auto-calculate weekly class count & avg minutes per class directly from real OCS-synced OFFLINE_CLASS tasks.
     *
     * @return array<string, mixed>
     */
    public function previewWeeklyOcsSchedule(
        int $campusId,
        ?int $facultyId = null,
        ?string $batchDisplay = null,
        ?string $subject = null,
        ?string $startDate = null,
    ): array {
        $baseDate = $startDate ? Carbon::parse($startDate, 'Asia/Kolkata') : now('Asia/Kolkata');
        $weekStart = $baseDate->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
        $weekEnd = $baseDate->copy()->startOfWeek(Carbon::MONDAY)->addDays(5)->toDateString();

        $buildTaskQuery = function (string $from, string $to) use ($campusId, $facultyId, $batchDisplay, $subject) {
            return FacultyDprTask::query()
                ->where('campus_id', $campusId)
                ->where('task_type', 'OFFLINE_CLASS')
                ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                ->tap(fn ($q) => DateFilter::range($q, 'schedule_date', $from, $to))
                ->when($facultyId !== null && $facultyId > 0, fn ($q) => $q->where('faculty_id', $facultyId))
                ->when($batchDisplay !== null && trim($batchDisplay) !== '', fn ($q) => $q->whereRaw('LOWER(batch_display) = ?', [strtolower(trim($batchDisplay))]))
                ->when($subject !== null && trim($subject) !== '', fn ($q) => $q->whereRaw('LOWER(subject) = ?', [strtolower(trim($subject))]))
                ->orderBy('schedule_date')
                ->orderBy('start_time');
        };

        $buildOcsSlotQuery = function (string $from, string $to, bool $matchBatchAndSubject = true) use ($campusId, $facultyId, $batchDisplay, $subject) {
            return OcsSlot::query()
                ->where('campus_id', $campusId)
                ->where('task_type', 'OFFLINE_CLASS')
                ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                ->tap(fn ($q) => DateFilter::range($q, 'schedule_date', $from, $to))
                ->when($facultyId !== null && $facultyId > 0, fn ($q) => $q->where('faculty_id', $facultyId))
                ->when($matchBatchAndSubject && $batchDisplay !== null && trim($batchDisplay) !== '', fn ($q) => $q->whereRaw('LOWER(batch_display) = ?', [strtolower(trim($batchDisplay))]))
                ->when($matchBatchAndSubject && $subject !== null && trim($subject) !== '', fn ($q) => $q->whereRaw('LOWER(subject) = ?', [strtolower(trim($subject))]))
                ->orderBy('schedule_date')
                ->orderBy('start_time');
        };

        $globalDefaultMins = self::defaultPeriodMinutesForCampus(null);
        $campusObj = (Schema::hasTable('campuses') && Schema::hasColumn('campuses', 'default_period_minutes'))
            ? Campus::query()->find($campusId)
            : null;
        $isWingPeriodOverride = $campusObj !== null && $campusObj->default_period_minutes !== null && (int) $campusObj->default_period_minutes > 0;
        $configuredDefaultMins = $campusObj !== null
            ? $campusObj->effectiveDefaultPeriodMinutes(null)
            : $globalDefaultMins;

        $computeSlotMins = static function ($row) use ($configuredDefaultMins): int {
            $stored = (int) ($row->duration_minutes ?? 0);
            if ($stored >= 15 && $stored <= 240) {
                return $stored;
            }
            $stRaw = substr((string) ($row->start_time ?? ''), 0, 5);
            $enRaw = substr((string) ($row->end_time ?? ''), 0, 5);
            if ($stRaw !== '' && $enRaw !== '') {
                $st = Carbon::parse($stRaw, 'Asia/Kolkata');
                $en = Carbon::parse($enRaw, 'Asia/Kolkata');
                $diff = (int) $st->diffInMinutes($en, false);
                if ($diff >= 15 && $diff <= 240) {
                    return $diff;
                }
            }

            return $configuredDefaultMins;
        };

        $hasOcsSlots = Schema::hasTable('ocs_slots');
        $tasks = $buildTaskQuery($weekStart, $weekEnd)->get(['schedule_date', 'start_time', 'end_time', 'duration_minutes']);
        $source = 'OCS_WEEK';

        if ($tasks->isEmpty() && $hasOcsSlots) {
            // Check draft/unpublished OCS slots in the same week before falling back to historical data.
            $tasks = $buildOcsSlotQuery($weekStart, $weekEnd, true)->get(['schedule_date', 'start_time', 'end_time', 'duration_minutes']);
            if ($tasks->isNotEmpty()) {
                $source = 'OCS_SLOTS_WEEK';
            }
        }

        if ($tasks->isEmpty()) {
            // Fallback 1: look ±14 days for recent real batch/teacher class duration
            $histFrom = $baseDate->copy()->subDays(14)->toDateString();
            $histTo = $baseDate->copy()->addDays(14)->toDateString();
            $tasks = $buildTaskQuery($histFrom, $histTo)->get(['schedule_date', 'start_time', 'end_time', 'duration_minutes']);
            if ($tasks->isEmpty() && $hasOcsSlots) {
                $tasks = $buildOcsSlotQuery($histFrom, $histTo, true)->get(['schedule_date', 'start_time', 'end_time', 'duration_minutes']);
            }
            $source = $tasks->isNotEmpty() ? 'OCS_RECENT' : 'DEFAULT_FALLBACK';
        }

        if ($tasks->isEmpty() && $facultyId !== null && $facultyId > 0) {
            // Fallback 2: check this teacher's wing class duration in ±14 days
            $histFrom = $baseDate->copy()->subDays(14)->toDateString();
            $histTo = $baseDate->copy()->addDays(14)->toDateString();
            $tasks = FacultyDprTask::query()
                ->where('campus_id', $campusId)
                ->where('faculty_id', $facultyId)
                ->where('task_type', 'OFFLINE_CLASS')
                ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                ->tap(fn ($q) => DateFilter::range($q, 'schedule_date', $histFrom, $histTo))
                ->orderBy('schedule_date')
                ->orderBy('start_time')
                ->get(['schedule_date', 'start_time', 'end_time', 'duration_minutes']);
            if ($tasks->isEmpty() && $hasOcsSlots) {
                $tasks = $buildOcsSlotQuery($histFrom, $histTo, false)->get(['schedule_date', 'start_time', 'end_time', 'duration_minutes']);
            }
            $source = $tasks->isNotEmpty() ? 'OCS_TEACHER_RECENT' : 'DEFAULT_FALLBACK';
        }

        $classCount = $tasks->count();
        $totalMinutes = (int) $tasks->sum($computeSlotMins);
        $avgMinutes = $classCount > 0 ? max(20, (int) round($totalMinutes / $classCount)) : $configuredDefaultMins;

        if ($classCount === 0) {
            if ($isWingPeriodOverride) {
                $avgMinutes = $configuredDefaultMins;
                $source = 'WING_POLICY_DEFAULT';
            } elseif (Schema::hasTable('wing_time_slots')) {
                $wingSlots = \App\Models\WingTimeSlot::query()
                    ->where('campus_id', $campusId)
                    ->where('is_active', true)
                    ->get(['start_time', 'end_time']);
                $slotDurations = $wingSlots->map(static function ($ws): int {
                    $st = Carbon::parse(substr((string) $ws->start_time, 0, 5), 'Asia/Kolkata');
                    $en = Carbon::parse(substr((string) $ws->end_time, 0, 5), 'Asia/Kolkata');
                    $d = $st->diffInMinutes($en, false);

                    return ($d >= 20 && $d <= 240) ? (int) $d : 0;
                })->filter(static fn (int $d): bool => $d > 0);
                if ($slotDurations->isNotEmpty()) {
                    $avgMinutes = (int) round($slotDurations->avg());
                    $source = 'WING_SLOT_DEFAULT';
                } else {
                    $source = 'GLOBAL_POLICY_DEFAULT';
                }
            } else {
                $source = 'GLOBAL_POLICY_DEFAULT';
            }
        }

        // When using recent 28-day window, report weekly normalized estimate as well
        $isWeeklySource = in_array($source, ['OCS_WEEK', 'OCS_SLOTS_WEEK'], true);
        $weeklyClasses = $isWeeklySource ? $classCount : min(12, max(1, (int) round($classCount / max(1, $tasks->pluck('schedule_date')->map(static fn ($d) => $d->toDateString())->unique()->count() >= 7 ? 2 : 1))));

        $batchOverview = ($batchDisplay !== null && trim($batchDisplay) !== '')
            ? $this->resolveBatchClassesOverview($campusId, trim($batchDisplay), $baseDate->toDateString())
            : null;

        return [
            'week_start' => $weekStart,
            'week_end' => $weekEnd,
            'classes_found' => $classCount,
            'classes_in_week' => $isWeeklySource ? $classCount : ($classCount > 0 ? $weeklyClasses : 0),
            'total_minutes_in_week' => $isWeeklySource ? $totalMinutes : ($classCount > 0 ? $weeklyClasses * $avgMinutes : 0),
            'avg_minutes_per_class' => $avgMinutes,
            'configured_default_minutes' => $configuredDefaultMins,
            'global_default_minutes' => $globalDefaultMins,
            'is_wing_period_override' => $isWingPeriodOverride,
            'source' => $source,
            'sample_dates' => $tasks->take(6)->map(static fn ($t): array => [
                'date' => $t->schedule_date->toDateString(),
                'time' => substr((string) $t->start_time, 0, 5).'–'.substr((string) $t->end_time, 0, 5),
                'minutes' => $computeSlotMins($t),
            ])->values()->all(),
            'batch_overview' => $batchOverview,
        ];
    }

    /**
     * Full Batch -> Running Classes (by Subject & Teacher) -> Assigned Lecture Plan overview.
     *
     * @return array<string, mixed>
     */
    public function resolveBatchClassesOverview(int $campusId, string $batchDisplay, string $baseDateStr): array
    {
        $baseDate = Carbon::parse($baseDateStr, 'Asia/Kolkata');
        $weekStart = $baseDate->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
        $weekEnd = $baseDate->copy()->startOfWeek(Carbon::MONDAY)->addDays(5)->toDateString();
        $normTarget = self::normalizeBatchKey($batchDisplay);

        $campusDefaultMins = self::defaultPeriodMinutesForCampus($campusId);
        $computeMins = static function ($row) use ($campusDefaultMins): int {
            $stored = (int) ($row->duration_minutes ?? 0);
            if ($stored >= 15 && $stored <= 240) {
                return $stored;
            }
            $stRaw = substr((string) ($row->start_time ?? ''), 0, 5);
            $enRaw = substr((string) ($row->end_time ?? ''), 0, 5);
            if ($stRaw !== '' && $enRaw !== '') {
                $diff = (int) Carbon::parse($stRaw, 'Asia/Kolkata')->diffInMinutes(Carbon::parse($enRaw, 'Asia/Kolkata'), false);
                if ($diff >= 15 && $diff <= 240) {
                    return $diff;
                }
            }

            return $campusDefaultMins;
        };

        $matchBatch = static fn ($row): bool => $normTarget !== '' && self::normalizeBatchKey((string) ($row->batch_display ?? '')) === $normTarget;

        $slots = FacultyDprTask::query()
            ->with(['faculty:id,faculty_code,name', 'room:id,room_no'])
            ->where('campus_id', $campusId)
            ->where('task_type', 'OFFLINE_CLASS')
            ->where('status', ScheduleStatus::PUBLISHED->value)
            ->tap(fn ($q) => DateFilter::range($q, 'schedule_date', $weekStart, $weekEnd))
            ->orderBy('schedule_date')
            ->orderBy('start_time')
            ->get()
            ->filter($matchBatch)
            ->values();
        $scheduleSource = 'DPR_WEEK';

        if ($slots->isEmpty() && Schema::hasTable('ocs_slots')) {
            $slots = OcsSlot::query()
                ->with(['faculty:id,faculty_code,name', 'room:id,room_no'])
                ->where('campus_id', $campusId)
                ->where('task_type', 'OFFLINE_CLASS')
                ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                ->tap(fn ($q) => DateFilter::range($q, 'schedule_date', $weekStart, $weekEnd))
                ->orderBy('schedule_date')
                ->orderBy('start_time')
                ->get()
                ->filter($matchBatch)
                ->values();
            if ($slots->isNotEmpty()) {
                $scheduleSource = 'OCS_WEEK';
            }
        }

        if ($slots->isEmpty()) {
            $histFrom = $baseDate->copy()->subDays(14)->toDateString();
            $histTo = $baseDate->copy()->addDays(14)->toDateString();
            $slots = FacultyDprTask::query()
                ->with(['faculty:id,faculty_code,name', 'room:id,room_no'])
                ->where('campus_id', $campusId)
                ->where('task_type', 'OFFLINE_CLASS')
                ->where('status', ScheduleStatus::PUBLISHED->value)
                ->tap(fn ($q) => DateFilter::range($q, 'schedule_date', $histFrom, $histTo))
                ->orderBy('schedule_date')
                ->orderBy('start_time')
                ->get()
                ->filter($matchBatch)
                ->values();
            if ($slots->isNotEmpty()) {
                $scheduleSource = 'DPR_RECENT';
            }
        }

        $hasPlansTable = Schema::hasTable('dsp_plans') && Schema::hasTable('dsp_lectures');
        $hasOwnerCol = $hasPlansTable && Schema::hasColumn('dsp_plans', 'owner_faculty_id');
        $hasMasterCol = $hasPlansTable && Schema::hasColumn('dsp_plans', 'is_master_plan');
        $batchPlans = collect();
        if ($hasPlansTable && $normTarget !== '') {
            // Load lightweight plan headers first so we only eager-load lectures for matching batch plans.
            $matchedPlanIds = DspPlan::query()
                ->where('campus_id', $campusId)
                ->where('status', 'ACTIVE')
                ->when($hasMasterCol, fn ($q) => $q->where('is_master_plan', false))
                ->orderByDesc('id')
                ->get(['id', 'batch_display'])
                ->filter(static fn (DspPlan $p): bool => self::normalizeBatchKey($p->batch_display) === $normTarget)
                ->pluck('id')
                ->all();

            if ($matchedPlanIds !== []) {
                $batchPlans = DspPlan::query()
                    ->with(['lectures', ...($hasOwnerCol ? ['ownerFaculty:id,faculty_code,name'] : [])])
                    ->whereIn('id', $matchedPlanIds)
                    ->orderByDesc('id')
                    ->get();
            }
        }

        $serializePlan = static function (DspPlan $p) use ($hasOwnerCol, $campusDefaultMins): array {
            $ordered = $p->lectures->sortBy([['week_no', 'asc'], ['lecture_no', 'asc']])->values();
            $activeLec = $ordered->first(static fn (DspLecture $l): bool => (string) ($l->status ?: 'PENDING') === 'IN_PROGRESS')
                ?? $ordered->first(static fn (DspLecture $l): bool => (string) ($l->status ?: 'PENDING') !== 'COMPLETED')
                ?? $ordered->last();
            $completedCount = $ordered->where('status', 'COMPLETED')->count();
            $overallPct = $ordered->isNotEmpty()
                ? (int) round($ordered->sum(static fn (DspLecture $l): int => (int) ($l->completion_pct ?? 0)) / $ordered->count())
                : 0;
            $owner = $hasOwnerCol ? $p->ownerFaculty : null;
            $planDefault = (int) ($p->default_minutes_per_lecture ?: $campusDefaultMins);

            return [
                'id' => (int) $p->id,
                'title' => $p->title,
                'subject' => $p->subject,
                'owner_faculty_id' => $owner?->id,
                'owner_faculty_code' => $owner?->faculty_code,
                'owner_faculty_name' => $owner?->name,
                'default_minutes_per_lecture' => $planDefault,
                'total_lectures' => $ordered->count(),
                'completed_lectures' => $completedCount,
                'overall_completion_pct' => $overallPct,
                'total_planned_minutes' => (int) $ordered->sum(static fn (DspLecture $l): int => (int) ($l->planned_minutes ?: $planDefault)),
                'total_actual_minutes' => (int) $ordered->sum(static fn (DspLecture $l): int => (int) ($l->actual_minutes_spent ?? 0)),
                'forecast_end_date' => $p->forecast_end_date?->toDateString(),
                'active_lecture' => $activeLec ? [
                    'id' => (int) $activeLec->id,
                    'week_no' => (int) ($activeLec->week_no ?: 1),
                    'lecture_no' => (int) $activeLec->lecture_no,
                    'lecture_name' => $activeLec->lecture_name ?: $activeLec->topic_name,
                    'status' => (string) ($activeLec->status ?: 'PENDING'),
                    'completion_pct' => (int) ($activeLec->completion_pct ?? 0),
                    'planned_sessions' => max(1, (int) ($activeLec->planned_sessions ?: $activeLec->topic_planned_days ?: 1)),
                    'planned_minutes' => (int) ($activeLec->planned_minutes ?: $planDefault),
                    'actual_minutes_spent' => (int) ($activeLec->actual_minutes_spent ?? 0),
                ] : null,
            ];
        };

        $streamsMap = [];
        $matchedPlanIds = [];
        foreach ($slots as $slot) {
            $sub = trim((string) ($slot->subject ?: 'General'));
            $fid = $slot->faculty_id ? (int) $slot->faculty_id : 0;
            $key = strtolower($sub).'|'.$fid;
            $mins = $computeMins($slot);
            if (! isset($streamsMap[$key])) {
                $matchedPlan = $batchPlans->first(static function (DspPlan $p) use ($sub, $fid, $hasOwnerCol): bool {
                    $subOk = self::subjectsMatch($sub, $p->subject);
                    if (! $subOk) {
                        return false;
                    }
                    if ($hasOwnerCol && $p->owner_faculty_id !== null && $fid > 0) {
                        return (int) $p->owner_faculty_id === $fid;
                    }

                    return true;
                }) ?? $batchPlans->first(static fn (DspPlan $p): bool => self::subjectsMatch($sub, $p->subject));

                if ($matchedPlan !== null) {
                    $matchedPlanIds[(int) $matchedPlan->id] = true;
                }

                $streamsMap[$key] = [
                    'subject' => $sub,
                    'faculty_id' => $fid > 0 ? $fid : null,
                    'faculty_code' => $slot->faculty?->faculty_code,
                    'faculty_name' => $slot->faculty?->name,
                    'classes_count' => 0,
                    'total_minutes' => 0,
                    'avg_minutes_per_class' => $mins,
                    'slot_samples' => [],
                    'assigned_plan' => $matchedPlan ? $serializePlan($matchedPlan) : null,
                ];
            }
            $streamsMap[$key]['classes_count']++;
            $streamsMap[$key]['total_minutes'] += $mins;
            if (count($streamsMap[$key]['slot_samples']) < 4) {
                $streamsMap[$key]['slot_samples'][] = [
                    'date' => $slot->schedule_date->toDateString(),
                    'time' => substr((string) $slot->start_time, 0, 5).'–'.substr((string) $slot->end_time, 0, 5),
                    'room_no' => $slot->room?->room_no ?: '—',
                    'minutes' => $mins,
                ];
            }
        }

        // Also include active plans that exist for this batch even if no OCS slot was found in this week
        foreach ($batchPlans as $p) {
            if (isset($matchedPlanIds[(int) $p->id])) {
                continue;
            }
            $owner = $hasOwnerCol ? $p->ownerFaculty : null;
            $streamsMap['plan-only-'.$p->id] = [
                'subject' => $p->subject,
                'faculty_id' => $owner?->id,
                'faculty_code' => $owner?->faculty_code,
                'faculty_name' => $owner?->name,
                'classes_count' => 0,
                'total_minutes' => 0,
                'avg_minutes_per_class' => (int) ($p->default_minutes_per_lecture ?: $campusDefaultMins),
                'slot_samples' => [],
                'assigned_plan' => $serializePlan($p),
            ];
        }

        $streams = array_values(array_map(static function (array $st): array {
            if ($st['classes_count'] > 0) {
                $st['avg_minutes_per_class'] = (int) round($st['total_minutes'] / $st['classes_count']);
            }

            return $st;
        }, $streamsMap));

        $totalClasses = (int) $slots->count();
        $totalMins = (int) $slots->sum($computeMins);
        $plannedStreams = count(array_filter($streams, static fn (array $st): bool => $st['assigned_plan'] !== null));
        $unplannedStreams = count(array_filter($streams, static fn (array $st): bool => $st['classes_count'] > 0 && $st['assigned_plan'] === null));

        return [
            'batch_display' => $batchDisplay,
            'week_start' => $weekStart,
            'week_end' => $weekEnd,
            'schedule_source' => $scheduleSource,
            'total_classes' => $totalClasses,
            'total_minutes' => $totalMins,
            'streams_count' => count($streams),
            'plans_assigned_count' => $plannedStreams,
            'unplanned_streams_count' => $unplannedStreams,
            'streams' => $streams,
        ];
    }

    /**
     * Bulk-resolve the currently active DSP lecture summary for any collection of FacultyDprTask rows (zero N+1).
     *
     * @param  Collection<int, FacultyDprTask>  $tasks
     * @return array<int, array<string, mixed>>
     */
    public static function resolveActiveLectureMapForTasks(Collection $tasks): array
    {
        if ($tasks->isEmpty() || ! Schema::hasTable('dsp_plans') || ! Schema::hasTable('dsp_lectures')) {
            return [];
        }

        $campusIds = $tasks->pluck('campus_id')->filter()->map(static fn ($id): int => (int) $id)->unique()->values()->all();
        if ($campusIds === []) {
            return [];
        }

        $hasOwnerCol = Schema::hasColumn('dsp_plans', 'owner_faculty_id');
        $hasMasterCol = Schema::hasColumn('dsp_plans', 'is_master_plan');
        $hasLecStatusCol = Schema::hasColumn('dsp_lectures', 'status');
        $hasPlannedLecCol = Schema::hasColumn('faculty_dpr_tasks', 'planned_dsp_lecture_id');

        $explicitLectureIds = $hasPlannedLecCol
            ? $tasks->pluck('planned_dsp_lecture_id')->filter()->map(static fn ($id): int => (int) $id)->unique()->values()->all()
            : [];
        $explicitLecturesById = [];
        if ($explicitLectureIds !== []) {
            $explicitLectures = \App\Models\DspLecture::query()
                ->with(['plan' => function ($q) use ($hasOwnerCol): void {
                    $q->with($hasOwnerCol ? ['lectures:id,dsp_plan_id,status', 'ownerFaculty:id,faculty_code,name'] : ['lectures:id,dsp_plan_id']);
                }])
                ->whereIn('id', $explicitLectureIds)
                ->get();
            foreach ($explicitLectures as $el) {
                if (
                    $el->plan !== null
                    && (string) ($el->plan->status ?? 'ACTIVE') === 'ACTIVE'
                    && (! $hasMasterCol || ! $el->plan->is_master_plan)
                ) {
                    $explicitLecturesById[(int) $el->id] = $el;
                }
            }
        }

        // Match lightweight plan headers against the tasks' batches first so unrelated lecture JSON trees are never loaded.
        $neededBatchKeysByCampus = [];
        $neededBatchIdsByCampus = [];
        foreach ($tasks as $t) {
            if ($t->task_type !== 'OFFLINE_CLASS') {
                continue;
            }
            if ($hasPlannedLecCol && $t->planned_dsp_lecture_id !== null && isset($explicitLecturesById[(int) $t->planned_dsp_lecture_id])) {
                continue;
            }
            $cid = (int) $t->campus_id;
            $nb = self::normalizeBatchKey((string) ($t->batch_display ?? ''));
            if ($nb !== '') {
                $neededBatchKeysByCampus[$cid][$nb] = true;
            }
            if ($t->batch_id !== null) {
                $neededBatchIdsByCampus[$cid][(int) $t->batch_id] = true;
            }
        }

        $matchedPlanIds = [];
        if ($neededBatchKeysByCampus !== [] || $neededBatchIdsByCampus !== []) {
            $planHeaders = DspPlan::query()
                ->whereIn('campus_id', $campusIds)
                ->where('status', 'ACTIVE')
                ->when($hasMasterCol, fn ($q) => $q->where('is_master_plan', false))
                ->orderByDesc('id')
                ->get(['id', 'campus_id', 'batch_id', 'batch_display']);
            foreach ($planHeaders as $ph) {
                $cid = (int) $ph->campus_id;
                $nb = self::normalizeBatchKey((string) $ph->batch_display);
                $idMatch = $ph->batch_id !== null && isset($neededBatchIdsByCampus[$cid][(int) $ph->batch_id]);
                $keyMatch = $nb !== '' && isset($neededBatchKeysByCampus[$cid][$nb]);
                if ($idMatch || $keyMatch) {
                    $matchedPlanIds[] = (int) $ph->id;
                }
            }
        }

        $plans = $matchedPlanIds !== []
            ? DspPlan::query()
                ->with(['lectures', ...($hasOwnerCol ? ['ownerFaculty:id,faculty_code,name'] : [])])
                ->whereIn('id', $matchedPlanIds)
                ->orderByDesc('id')
                ->get()
                ->filter(static fn (DspPlan $p): bool => $p->lectures->isNotEmpty())
                ->values()
            : collect();

        // Group plans by campus_id + normalized batch key for fast lookup
        $plansByCampusBatch = [];
        foreach ($plans as $p) {
            $nb = self::normalizeBatchKey($p->batch_display);
            if ($nb !== '') {
                $plansByCampusBatch[(int) $p->campus_id][$nb][] = $p;
            }
            if ($p->batch_id !== null) {
                $plansByCampusBatch[(int) $p->campus_id]['#id:'.(int) $p->batch_id][] = $p;
            }
        }

        $out = [];
        foreach ($tasks as $task) {
            if ($hasPlannedLecCol && $task->planned_dsp_lecture_id !== null) {
                $explicitLec = $explicitLecturesById[(int) $task->planned_dsp_lecture_id] ?? null;
                if ($explicitLec !== null && $explicitLec->plan !== null) {
                    $ePlan = $explicitLec->plan;
                    $eOwner = $hasOwnerCol ? $ePlan->ownerFaculty : null;
                    $eDefaultMins = (int) ($ePlan->default_minutes_per_lecture ?: self::defaultPeriodMinutesForCampus($ePlan->campus_id ? (int) $ePlan->campus_id : null));
                    $out[(int) $task->id] = [
                        'plan_id' => (int) $ePlan->id,
                        'plan_title' => $ePlan->title,
                        'lecture_id' => (int) $explicitLec->id,
                        'is_explicitly_planned' => true,
                        'owner_faculty_code' => $eOwner?->faculty_code,
                        'owner_faculty_name' => $eOwner?->name,
                        'total_lectures' => $ePlan->lectures->count(),
                        'completed_lectures' => $hasLecStatusCol ? $ePlan->lectures->where('status', 'COMPLETED')->count() : 0,
                        'default_minutes_per_lecture' => $eDefaultMins,
                        'week_no' => $hasLecStatusCol ? (int) ($explicitLec->week_no ?: 1) : 1,
                        'lecture_no' => (int) $explicitLec->lecture_no,
                        'lecture_name' => $explicitLec->lecture_name ?: $explicitLec->topic_name,
                        'status' => $hasLecStatusCol ? (string) ($explicitLec->status ?: 'PENDING') : 'PENDING',
                        'completion_pct' => $hasLecStatusCol ? (int) ($explicitLec->completion_pct ?? 0) : 0,
                        'planned_sessions' => $hasLecStatusCol ? max(1, (int) ($explicitLec->planned_sessions ?: $explicitLec->topic_planned_days ?: 1)) : max(1, (int) ($explicitLec->topic_planned_days ?: 1)),
                        'planned_minutes' => $hasLecStatusCol ? (int) ($explicitLec->planned_minutes ?: $eDefaultMins) : $eDefaultMins,
                        'actual_minutes_spent' => $hasLecStatusCol ? (int) ($explicitLec->actual_minutes_spent ?? 0) : 0,
                    ];

                    continue;
                }
            }

            if ($plans->isEmpty() || $task->task_type !== 'OFFLINE_CLASS') {
                continue;
            }
            $cid = (int) $task->campus_id;
            $nb = self::normalizeBatchKey((string) ($task->batch_display ?? ''));
            $candidates = [];
            if ($task->batch_id !== null && isset($plansByCampusBatch[$cid]['#id:'.(int) $task->batch_id])) {
                foreach ($plansByCampusBatch[$cid]['#id:'.(int) $task->batch_id] as $p) {
                    $candidates[$p->id] = $p;
                }
            }
            if ($nb !== '' && isset($plansByCampusBatch[$cid][$nb])) {
                foreach ($plansByCampusBatch[$cid][$nb] as $p) {
                    $candidates[$p->id] = $p;
                }
            }
            if ($candidates === []) {
                continue;
            }

            $taskSub = trim((string) ($task->subject ?? ''));
            $scored = [];
            foreach ($candidates as $plan) {
                $isOwner = $hasOwnerCol && $plan->owner_faculty_id !== null && (int) $plan->owner_faculty_id === (int) $task->faculty_id;
                $exactSub = $taskSub !== '' && strcasecmp($taskSub, trim((string) ($plan->subject ?? ''))) === 0;
                $compatSub = $taskSub !== '' && self::subjectsMatch($taskSub, $plan->subject);
                $blankOwnerSub = $taskSub === '' && $isOwner;
                if (! $exactSub && ! $compatSub && ! $blankOwnerSub) {
                    continue;
                }
                $sameBatchId = $task->batch_id !== null && $plan->batch_id !== null && (int) $task->batch_id === (int) $plan->batch_id;
                $score = ($isOwner ? 100 : 0) + ($exactSub ? 40 : ($compatSub ? 20 : 10)) + ($sameBatchId ? 15 : 5);
                $scored[] = ['score' => $score, 'id' => (int) $plan->id, 'plan' => $plan];
            }
            if ($scored === []) {
                continue;
            }
            usort($scored, static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: ($b['id'] <=> $a['id']));
            /** @var DspPlan $matched */
            $matched = $scored[0]['plan'];

            $ordered = $matched->lectures->sortBy([['week_no', 'asc'], ['lecture_no', 'asc']])->values();
            $activeLec = ($hasLecStatusCol
                ? ($ordered->first(static fn (DspLecture $l): bool => (string) ($l->status ?: 'PENDING') === 'IN_PROGRESS')
                    ?? $ordered->first(static fn (DspLecture $l): bool => (string) ($l->status ?: 'PENDING') !== 'COMPLETED'))
                : null) ?? $ordered->first();
            if ($activeLec === null) {
                continue;
            }
            $owner = $hasOwnerCol ? $matched->ownerFaculty : null;
            $matchedDefaultMins = (int) ($matched->default_minutes_per_lecture ?: self::defaultPeriodMinutesForCampus($matched->campus_id ? (int) $matched->campus_id : null));
            $out[(int) $task->id] = [
                'plan_id' => (int) $matched->id,
                'plan_title' => $matched->title,
                'owner_faculty_code' => $owner?->faculty_code,
                'owner_faculty_name' => $owner?->name,
                'total_lectures' => $ordered->count(),
                'completed_lectures' => $hasLecStatusCol ? $ordered->where('status', 'COMPLETED')->count() : 0,
                'default_minutes_per_lecture' => $matchedDefaultMins,
                'week_no' => $hasLecStatusCol ? (int) ($activeLec->week_no ?: 1) : 1,
                'lecture_no' => (int) $activeLec->lecture_no,
                'lecture_name' => $activeLec->lecture_name ?: $activeLec->topic_name,
                'status' => $hasLecStatusCol ? (string) ($activeLec->status ?: 'PENDING') : 'PENDING',
                'completion_pct' => $hasLecStatusCol ? (int) ($activeLec->completion_pct ?? 0) : 0,
                'planned_sessions' => $hasLecStatusCol ? max(1, (int) ($activeLec->planned_sessions ?: $activeLec->topic_planned_days ?: 1)) : max(1, (int) ($activeLec->topic_planned_days ?: 1)),
                'planned_minutes' => $hasLecStatusCol ? (int) ($activeLec->planned_minutes ?: $matchedDefaultMins) : $matchedDefaultMins,
                'actual_minutes_spent' => $hasLecStatusCol ? (int) ($activeLec->actual_minutes_spent ?? 0) : 0,
            ];
        }

        return $out;
    }

    public static function normalizeBatchKey(?string $value): string
    {
        return preg_replace('/[^a-z0-9]+/', '', strtolower(trim((string) $value))) ?? '';
    }

    public static function subjectsMatch(?string $taskSubject, ?string $planSubject): bool
    {
        $tSub = strtolower(trim((string) $taskSubject));
        $pSub = strtolower(trim((string) $planSubject));
        if ($tSub === '' || $pSub === '') {
            return false;
        }
        if ($tSub === $pSub) {
            return true;
        }

        // Match specialization strings like "Chemistry" <-> "Chemistry (Physical)" cleanly without false cross-subject matches.
        $base = static fn (string $s): string => trim((string) preg_replace('/\([^)]*\)/', '', $s));
        $tBase = $base($tSub);
        $pBase = $base($pSub);

        if ($tBase !== '' && $tBase === $pBase) {
            return str_starts_with($tSub, $pBase) || str_starts_with($pSub, $tBase);
        }

        return false;
    }

    /**
     * Find matching active DSP plan for a FacultyDprTask (strictly scoped to the task's campus & batch).
     *
     * @param  array<string, mixed>|null  $memo  Optional per-request memo array to avoid N+1 loads in loops.
     */
    public function findActivePlanForTask(FacultyDprTask $task, ?array &$memo = null): ?DspPlan
    {
        if ($memo !== null) {
            $memo['schema']['has_dsp_tables'] ??= Schema::hasTable('dsp_plans') && Schema::hasTable('dsp_lectures');
            if (! $memo['schema']['has_dsp_tables']) {
                return null;
            }
            $memo['schema']['has_master_col'] ??= Schema::hasColumn('dsp_plans', 'is_master_plan');
            $memo['schema']['has_planned_lec_col'] ??= Schema::hasColumn('faculty_dpr_tasks', 'planned_dsp_lecture_id');
            $memo['schema']['has_owner_col'] ??= Schema::hasColumn('dsp_plans', 'owner_faculty_id');
            $hasMasterCol = (bool) $memo['schema']['has_master_col'];
            $hasPlannedLecCol = (bool) $memo['schema']['has_planned_lec_col'];
            $hasOwnerCol = (bool) $memo['schema']['has_owner_col'];
        } else {
            if (! Schema::hasTable('dsp_plans') || ! Schema::hasTable('dsp_lectures')) {
                return null;
            }
            $hasMasterCol = Schema::hasColumn('dsp_plans', 'is_master_plan');
            $hasPlannedLecCol = Schema::hasColumn('faculty_dpr_tasks', 'planned_dsp_lecture_id');
            $hasOwnerCol = Schema::hasColumn('dsp_plans', 'owner_faculty_id');
        }

        if ($hasPlannedLecCol && $task->planned_dsp_lecture_id !== null) {
            $lecId = (int) $task->planned_dsp_lecture_id;
            if ($memo !== null && array_key_exists($lecId, $memo['explicit_lec'] ?? [])) {
                $explicitLec = $memo['explicit_lec'][$lecId];
            } else {
                $explicitLec = \App\Models\DspLecture::query()
                    ->with('plan.lectures')
                    ->find($lecId);
                if ($memo !== null) {
                    $memo['explicit_lec'][$lecId] = $explicitLec;
                }
            }
            if (
                $explicitLec?->plan !== null
                && (int) $explicitLec->plan->campus_id === (int) $task->campus_id
                && (string) ($explicitLec->plan->status ?? 'ACTIVE') === 'ACTIVE'
                && (! $hasMasterCol || ! $explicitLec->plan->is_master_plan)
                && $explicitLec->plan->lectures->isNotEmpty()
            ) {
                return $explicitLec->plan;
            }
        }

        $batch = trim((string) ($task->batch_display ?? ''));
        $normBatch = self::normalizeBatchKey($batch);
        $taskBatchId = $task->batch_id !== null ? (int) $task->batch_id : null;
        if ($normBatch === '' && $taskBatchId === null) {
            return null;
        }

        $campusId = (int) $task->campus_id;
        if ($memo !== null && array_key_exists($campusId, $memo['plans_by_campus'] ?? [])) {
            $candidates = $memo['plans_by_campus'][$campusId];
        } else {
            $candidates = DspPlan::query()
                ->with('lectures')
                ->where('campus_id', $task->campus_id)
                ->where('status', 'ACTIVE')
                ->when($hasMasterCol, fn ($q) => $q->where('is_master_plan', false))
                ->orderByDesc('id')
                ->get();
            if ($memo !== null) {
                $memo['plans_by_campus'][$campusId] = $candidates;
            }
        }

        if ($candidates->isEmpty()) {
            return null;
        }

        $taskSub = trim((string) ($task->subject ?? ''));
        $scored = [];

        foreach ($candidates as $plan) {
            if ($plan->lectures->isEmpty()) {
                continue;
            }

            $planBatch = trim((string) ($plan->batch_display ?? ''));
            $planNormBatch = self::normalizeBatchKey($planBatch);
            $sameBatchId = $taskBatchId !== null && $plan->batch_id !== null && $taskBatchId === (int) $plan->batch_id;
            $exactBatch = $batch !== '' && $planBatch !== '' && strcasecmp($batch, $planBatch) === 0;
            $normBatchMatch = $normBatch !== '' && $planNormBatch !== '' && $normBatch === $planNormBatch;

            if (! $sameBatchId && ! $exactBatch && ! $normBatchMatch) {
                continue;
            }

            $isOwner = $hasOwnerCol && $plan->owner_faculty_id !== null && (int) $plan->owner_faculty_id === (int) $task->faculty_id;
            $exactSub = $taskSub !== '' && strcasecmp($taskSub, trim((string) ($plan->subject ?? ''))) === 0;
            $compatSub = $taskSub !== '' && self::subjectsMatch($taskSub, $plan->subject);
            $blankOwnerSub = $taskSub === '' && $isOwner;

            if (! $exactSub && ! $compatSub && ! $blankOwnerSub) {
                continue;
            }

            $score = ($isOwner ? 100 : 0)
                + ($exactSub ? 40 : ($compatSub ? 20 : 10))
                + ($sameBatchId ? 15 : ($exactBatch ? 10 : 5));
            $scored[] = ['score' => $score, 'id' => (int) $plan->id, 'plan' => $plan];
        }

        if ($scored === []) {
            return null;
        }

        usort($scored, static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: ($b['id'] <=> $a['id']));

        return $scored[0]['plan'];
    }

    /**
     * Record & reconcile structured EOD check-in sessions against planned DSP lectures and Floor DPR status.
     *
     * @param  array<string, mixed>  $checkin
     * @return list<DspLectureSession>
     */
    public function syncSessionsFromEod(
        FacultyDprTask $task,
        EodTeachingLog $eodLog,
        array $checkin,
        ?User $actor = null,
    ): array {
        if (! Schema::hasTable('dsp_lecture_sessions') || ! Schema::hasTable('dsp_plans')) {
            return [];
        }

        $plan = $this->findActivePlanForTask($task);
        if ($plan === null || $plan->lectures->isEmpty()) {
            return [];
        }

        $task->loadMissing(['monitoringLog', 'faculty']);
        $lecById = $plan->lectures->keyBy('id');

        $selectedIds = array_values(array_unique(array_filter(array_map(
            static fn ($id): int => (int) $id,
            is_array($checkin['dsp_lecture_ids'] ?? null) ? $checkin['dsp_lecture_ids'] : [],
        ), static fn (int $id): bool => isset($lecById[$id]))));

        if ($selectedIds === []) {
            if (
                Schema::hasColumn('faculty_dpr_tasks', 'planned_dsp_lecture_id')
                && $task->planned_dsp_lecture_id !== null
                && isset($lecById[(int) $task->planned_dsp_lecture_id])
            ) {
                $selectedIds = [(int) $task->planned_dsp_lecture_id];
            }
        }
        if ($selectedIds === []) {
            $fallbackNo = $checkin['dsp_completed_lecture_no'] ?? $eodLog->dsp_completed_lecture_no ?? $eodLog->dsp_target_lecture_no;
            if ($fallbackNo !== null) {
                $found = $plan->lectures->firstWhere('lecture_no', (int) $fallbackNo);
                if ($found !== null) {
                    $selectedIds = [(int) $found->id];
                }
            }
        }

        if ($selectedIds === []) {
            return [];
        }

        $eodStatus = strtoupper((string) ($eodLog->eod_status ?: 'PENDING'));
        $rawOutcome = strtoupper(trim((string) ($checkin['session_outcome'] ?? '')));
        $outcome = in_array($rawOutcome, ['COMPLETED', 'PARTIAL', 'CONTINUED', 'NOT_TAKEN', 'CANCELLED'], true)
            ? $rawOutcome
            : match ($eodStatus) {
                'COMPLETED' => 'COMPLETED',
                'IN_PROCESS' => 'PARTIAL',
                'NOT_COMPLETED' => 'NOT_TAKEN',
                default => 'CONTINUED',
            };

        $dprStatus = $task->monitoringLog?->status?->value ?? 'PENDING';
        $subFacId = $task->monitoringLog?->substitute_faculty_id ?? $task->substitute_faculty_id;
        $taughtById = $subFacId !== null ? (int) $subFacId : ($task->faculty_id !== null ? (int) $task->faculty_id : null);
        $isSubSession = $subFacId !== null && (int) $subFacId !== (int) $task->faculty_id;

        $teacherActualMinutes = isset($checkin['actual_minutes']) && $checkin['actual_minutes'] !== null && is_numeric($checkin['actual_minutes'])
            ? max(0, min(600, (int) $checkin['actual_minutes']))
            : null;
        $actualMinutes = $teacherActualMinutes !== null && ! in_array($outcome, ['NOT_TAKEN', 'CANCELLED'], true)
            ? $teacherActualMinutes
            : $this->resolveActualMinutes($task, $outcome, $dprStatus);
        $perLecActualMinutes = (int) round($actualMinutes / max(1, count($selectedIds)));
        $taskDateStr = $task->schedule_date->toDateString();

        $ownerOnUnsortedLeave = $this->isOwnerOnUnsubstitutedLeave($task, $subFacId);
        $mismatch = in_array($dprStatus, ['NAHI_HUA', 'CHHUTTI'], true)
            && in_array($outcome, ['COMPLETED', 'PARTIAL', 'CONTINUED'], true);

        $pctDelta = isset($checkin['progress_pct_delta']) && $checkin['progress_pct_delta'] !== null
            ? max(0, min(100, (int) $checkin['progress_pct_delta']))
            : ($outcome === 'COMPLETED' ? 100 : ($outcome === 'PARTIAL' ? 50 : ($outcome === 'CONTINUED' ? 25 : 0)));

        $delayReasonCode = isset($checkin['delay_reason_code']) && trim((string) $checkin['delay_reason_code']) !== ''
            ? strtoupper(trim((string) $checkin['delay_reason_code']))
            : null;
        $policy = Schema::hasTable('operational_policies') ? OperationalPolicy::forDate($taskDateStr) : null;
        $requireReason = (bool) ($policy?->dsp_require_delay_reason ?? true);
        if ($requireReason && $delayReasonCode === null && in_array($outcome, ['PARTIAL', 'CONTINUED', 'NOT_TAKEN'], true)) {
            $delayReasonCode = 'UNSPECIFIED_PENDING_REASON';
        }
        $remainingSubtopic = isset($checkin['remaining_subtopic']) && trim((string) $checkin['remaining_subtopic']) !== ''
            ? substr(trim((string) $checkin['remaining_subtopic']), 0, 255)
            : null;
        $hasCoveredPathsCol = Schema::hasColumn('dsp_lecture_sessions', 'covered_topic_paths_json');
        $hasTopicProgressCol = Schema::hasColumn('dsp_lecture_sessions', 'topic_progress_json');
        $coveredTopicPathsProvided = array_key_exists('covered_topic_paths', $checkin) && is_array($checkin['covered_topic_paths']);
        $coveredTopicPaths = $coveredTopicPathsProvided
            ? array_values(array_unique(array_filter(array_map(
                static fn ($p): string => mb_substr(trim((string) $p), 0, 255),
                $checkin['covered_topic_paths'],
            ), static fn (string $p): bool => $p !== '')))
            : null;
        $topicProgressProvided = array_key_exists('topic_progress', $checkin) && is_array($checkin['topic_progress']);
        $rawTopicProgress = $topicProgressProvided ? $checkin['topic_progress'] : [];

        $targetNo = (int) ($eodLog->dsp_target_lecture_no ?? $plan->lectures->first()->lecture_no);
        $savedSessions = [];

        DB::transaction(function () use (
            $plan,
            $task,
            $eodLog,
            $lecById,
            $selectedIds,
            $taskDateStr,
            $taughtById,
            $isSubSession,
            $perLecActualMinutes,
            $outcome,
            $pctDelta,
            $remainingSubtopic,
            $hasCoveredPathsCol,
            $hasTopicProgressCol,
            $coveredTopicPaths,
            $topicProgressProvided,
            $rawTopicProgress,
            $dprStatus,
            $mismatch,
            $ownerOnUnsortedLeave,
            $delayReasonCode,
            $targetNo,
            &$savedSessions
        ): void {
            $isNonOwnerShiftedSubmit = $eodLog->id === null && (bool) ($task->has_mid_lecture_shift ?? false);

            // Remove stale lecture links from this same task if teacher changed their selection, and re-aggregate removed lectures too.
            $removedLectureIds = DspLectureSession::query()
                ->where('dpr_task_id', $task->id)
                ->whereNotIn('dsp_lecture_id', $selectedIds)
                ->when($isNonOwnerShiftedSubmit, fn ($q) => $q->where('taught_by_faculty_id', $taughtById))
                ->pluck('dsp_lecture_id')
                ->map(static fn ($id): int => (int) $id)
                ->filter()
                ->unique()
                ->values()
                ->all();
            if ($removedLectureIds !== []) {
                DspLectureSession::query()
                    ->where('dpr_task_id', $task->id)
                    ->whereIn('dsp_lecture_id', $removedLectureIds)
                    ->when($isNonOwnerShiftedSubmit, fn ($q) => $q->where('taught_by_faculty_id', $taughtById))
                    ->delete();
            }

            foreach ($selectedIds as $lecId) {
                /** @var DspLecture $lec */
                $lec = $lecById->get($lecId);
                $plannedEnd = ($lec->planned_end_date ?? $lec->planned_date)?->toDateString() ?? $taskDateStr;

                $lecPlannedMins = max(20, (int) ($lec->planned_minutes ?: $task->duration_minutes ?: self::defaultPeriodMinutesForCampus($task->campus_id ? (int) $task->campus_id : null)));
                $existingOtherMins = (int) DspLectureSession::query()
                    ->where('dsp_lecture_id', $lecId)
                    ->where('dpr_task_id', '!=', $task->id)
                    ->sum('actual_minutes');
                $cumulativeActualMins = $existingOtherMins + $perLecActualMinutes;
                $isTimeOverrun = ! in_array($outcome, ['NOT_TAKEN', 'CANCELLED'], true)
                    && $cumulativeActualMins > $lecPlannedMins;
                $isDateLate = $taskDateStr > $plannedEnd && ! $ownerOnUnsortedLeave;

                $matchStatus = match (true) {
                    $mismatch => 'DPR_MISMATCH',
                    $ownerOnUnsortedLeave && $outcome === 'NOT_TAKEN' => 'EXCUSED_LEAVE',
                    $isTimeOverrun => 'TIME_OVERRUN',
                    $outcome === 'COMPLETED' && ($lec->lecture_no > $targetNo || $taskDateStr < $plannedEnd) => 'AHEAD',
                    $isDateLate => 'BEHIND',
                    $outcome === 'COMPLETED' && $taskDateStr <= $plannedEnd => 'MATCHED',
                    $outcome === 'PARTIAL' && $taskDateStr <= $plannedEnd => 'MATCHED',
                    $outcome === 'CONTINUED' && $taskDateStr <= $plannedEnd => 'MATCHED',
                    default => 'BEHIND',
                };

                $sessionPayload = [
                    'dsp_plan_id' => $plan->id,
                    'schedule_date' => $taskDateStr,
                    'taught_by_faculty_id' => $taughtById,
                    'is_substitute_session' => $isSubSession,
                    'planned_minutes' => $lecPlannedMins,
                    'actual_minutes' => $perLecActualMinutes,
                    'session_outcome' => $outcome,
                    'progress_pct_delta' => $pctDelta,
                    'remaining_subtopic' => $remainingSubtopic,
                    'timeline_match_status' => $matchStatus,
                    'dpr_status_snapshot' => $dprStatus,
                    'mismatch_flag' => $mismatch,
                    'delay_reason_code' => $delayReasonCode,
                    'remarks' => $eodLog->remarks ? substr((string) $eodLog->remarks, 0, 255) : null,
                ];
                if ($eodLog->id !== null) {
                    $sessionPayload['eod_teaching_log_id'] = $eodLog->id;
                }
                $scopedTopicProgress = $topicProgressProvided
                    ? $this->normalizeTopicProgressForLecture($rawTopicProgress, (int) $lecId)
                    : [];
                if ($hasTopicProgressCol && $topicProgressProvided) {
                    $sessionPayload['topic_progress_json'] = $scopedTopicProgress;
                }
                if ($hasCoveredPathsCol && ($coveredTopicPaths !== null || ($topicProgressProvided && $scopedTopicProgress !== []))) {
                    $lecPrefix = "L{$lecId}::";
                    $scopedPaths = $coveredTopicPaths !== null
                        ? array_values(array_map(
                            static fn (string $p): string => str_starts_with($p, $lecPrefix) ? substr($p, strlen($lecPrefix)) : $p,
                            array_filter(
                                $coveredTopicPaths,
                                static fn (string $p): bool => ! preg_match('/^L\d+::/', $p) || str_starts_with($p, $lecPrefix),
                            ),
                        ))
                        : [];
                    foreach ($scopedTopicProgress as $tPath => $tPct) {
                        if ($tPct >= 100) {
                            $scopedPaths[] = $tPath;
                        }
                    }
                    $sessionPayload['covered_topic_paths_json'] = array_values(array_unique(array_filter($scopedPaths)));
                }

                if ($isNonOwnerShiftedSubmit) {
                    $existingSession = DspLectureSession::query()
                        ->where('dpr_task_id', $task->id)
                        ->where('dsp_lecture_id', $lecId)
                        ->first();
                    if (
                        $existingSession !== null
                        && $existingSession->taught_by_faculty_id !== null
                        && (int) $existingSession->taught_by_faculty_id !== (int) $taughtById
                    ) {
                        continue;
                    }
                }

                $sess = DspLectureSession::query()->updateOrCreate(
                    [
                        'dpr_task_id' => $task->id,
                        'dsp_lecture_id' => $lecId,
                    ],
                    $sessionPayload,
                );
                $savedSessions[] = $sess;
            }

            $affectedLectureIds = array_values(array_unique(array_merge($selectedIds, $removedLectureIds)));
            $this->reaggregateLectures($plan->id, $affectedLectureIds);
        });

        $this->recomputePlanSchedule($plan->fresh('lectures'));

        if ($mismatch) {
            $this->notifyAdminsOfMismatch($task, $plan, $dprStatus, $outcome, $actor);
        }

        return $savedSessions;
    }

    /**
     * Keep linked DSP lecture sessions synced whenever Floor Manager logs HELD / NAHI_HUA / CHHUTTI / substitute / out-time.
     */
    public function syncFromMonitoringLog(FacultyDprTask $task): void
    {
        if (! Schema::hasTable('dsp_lecture_sessions')) {
            return;
        }

        $sessions = DspLectureSession::query()->where('dpr_task_id', $task->id)->get();
        if ($sessions->isEmpty()) {
            return;
        }

        $task->loadMissing('monitoringLog');
        $dprStatus = $task->monitoringLog?->status?->value ?? 'PENDING';
        $subFacId = $task->monitoringLog?->substitute_faculty_id ?? $task->substitute_faculty_id;
        $taughtById = $subFacId !== null ? (int) $subFacId : ($task->faculty_id !== null ? (int) $task->faculty_id : null);
        $isSubSession = $subFacId !== null && (int) $subFacId !== (int) $task->faculty_id;

        $perLecMinutes = (int) round(
            $this->resolveActualMinutes($task, $sessions->first()->session_outcome, $dprStatus) / max(1, $sessions->count())
        );

        $affectedByPlan = [];
        $newlyMismatchedPlans = [];
        $sessionCount = max(1, $sessions->count());
        foreach ($sessions as $s) {
            $wasMismatch = (bool) $s->mismatch_flag;
            $mismatch = in_array($dprStatus, ['NAHI_HUA', 'CHHUTTI', 'CANCELLED'], true)
                && in_array($s->session_outcome, ['COMPLETED', 'PARTIAL', 'CONTINUED'], true);
            $otherMins = (int) DspLectureSession::query()
                ->where('dsp_lecture_id', $s->dsp_lecture_id)
                ->where('id', '!=', $s->id)
                ->where(static fn ($q) => $q->where('mismatch_flag', false)->orWhere('dpr_status_snapshot', 'HELD'))
                ->sum('actual_minutes');
            $cumActualMins = $otherMins + $perLecMinutes;
            $lecPlanned = max(20, (int) ($s->planned_minutes ?: 80));
            $isOverrun = ! $mismatch
                && ! in_array($s->session_outcome, ['NOT_TAKEN', 'CANCELLED'], true)
                && $cumActualMins > $lecPlanned;
            $nextMatch = match (true) {
                $mismatch => 'DPR_MISMATCH',
                $isOverrun => 'TIME_OVERRUN',
                in_array($s->timeline_match_status, ['DPR_MISMATCH', 'TIME_OVERRUN'], true) => 'MATCHED',
                default => $s->timeline_match_status,
            };

            $s->update([
                'dpr_status_snapshot' => $dprStatus,
                'taught_by_faculty_id' => $taughtById,
                'is_substitute_session' => $isSubSession,
                'actual_minutes' => $perLecMinutes,
                'mismatch_flag' => $mismatch,
                'timeline_match_status' => $nextMatch,
            ]);
            if ($mismatch && ! $wasMismatch) {
                $newlyMismatchedPlans[(int) $s->dsp_plan_id] = (string) $s->session_outcome;
            }
            $affectedByPlan[(int) $s->dsp_plan_id][] = (int) $s->dsp_lecture_id;
        }

        foreach ($affectedByPlan as $planId => $lecIds) {
            $this->reaggregateLectures($planId, array_values(array_unique($lecIds)));
            $plan = DspPlan::query()->find($planId);
            if ($plan !== null) {
                $this->recomputePlanSchedule($plan);
                if (isset($newlyMismatchedPlans[$planId])) {
                    $this->notifyAdminsOfMismatch($task, $plan, $dprStatus, $newlyMismatchedPlans[$planId], null);
                }
            }
        }
    }

    /**
     * Re-aggregate actual start/end dates, sessions, minutes, completion %, and delay_days on DspLecture rows.
     *
     * @param  list<int>  $lectureIds
     */
    public function reaggregateLectures(int $planId, array $lectureIds): void
    {
        if (! Schema::hasColumn('dsp_lectures', 'actual_sessions_count')) {
            return;
        }

        $todayStr = now('Asia/Kolkata')->toDateString();
        $hasLecTopicProgCol = Schema::hasColumn('dsp_lectures', 'topic_progress_json');
        $hasSessTopicProgCol = Schema::hasColumn('dsp_lecture_sessions', 'topic_progress_json');
        $hasSessCoveredCol = Schema::hasColumn('dsp_lecture_sessions', 'covered_topic_paths_json');

        $lectures = DspLecture::query()
            ->where('dsp_plan_id', $planId)
            ->whereIn('id', $lectureIds)
            ->get();

        $sessionsByLectureId = DspLectureSession::query()
            ->whereIn('dsp_lecture_id', $lectures->pluck('id')->all())
            ->orderBy('schedule_date')
            ->orderBy('id')
            ->get()
            ->groupBy('dsp_lecture_id');

        foreach ($lectures as $lec) {
            $sess = $sessionsByLectureId->get($lec->id, collect());

            if ($sess->isEmpty()) {
                $emptyUpdate = [
                    'status' => 'PENDING',
                    'actual_start_date' => null,
                    'actual_end_date' => null,
                    'actual_sessions_count' => 0,
                    'actual_minutes_spent' => 0,
                    'completion_pct' => 0,
                    'delay_days' => 0,
                ];
                if ($hasLecTopicProgCol) {
                    $emptyUpdate['topic_progress_json'] = null;
                }
                $lec->update($emptyUpdate);
                continue;
            }

            $validSessions = $sess->reject(static fn (DspLectureSession $s): bool => $s->mismatch_flag && $s->dpr_status_snapshot !== 'HELD');
            $actualStart = $sess->min(static fn (DspLectureSession $s): string => $s->schedule_date->toDateString());
            $completedSess = $validSessions->where('session_outcome', 'COMPLETED');

            $hasExplicitTopicProgress = false;
            $hasPlainCompletedAfterTree = false;
            $accumulatedNodeSums = [];
            $lecPrefix = "L{$lec->id}::";
            foreach ($validSessions as $s) {
                $sessTree = ($hasSessTopicProgCol && is_array($s->topic_progress_json ?? null))
                    ? $s->topic_progress_json
                    : [];
                if ($sessTree !== []) {
                    $hasExplicitTopicProgress = true;
                    $hasPlainCompletedAfterTree = false;
                    foreach ($sessTree as $rawPath => $rawPct) {
                        $cleanPath = str_starts_with((string) $rawPath, $lecPrefix)
                            ? substr((string) $rawPath, strlen($lecPrefix))
                            : (string) $rawPath;
                        if ($cleanPath !== '') {
                            $accumulatedNodeSums[$cleanPath] = ($accumulatedNodeSums[$cleanPath] ?? 0) + max(0, min(100, (int) $rawPct));
                        }
                    }
                } elseif ($s->session_outcome === 'COMPLETED' && $hasExplicitTopicProgress) {
                    $hasPlainCompletedAfterTree = true;
                }

                if ($hasSessCoveredCol && is_array($s->covered_topic_paths_json ?? null)) {
                    foreach ($s->covered_topic_paths_json as $cp) {
                        $cleanCp = str_starts_with((string) $cp, $lecPrefix)
                            ? substr((string) $cp, strlen($lecPrefix))
                            : trim((string) $cp);
                        if ($cleanCp !== '' && ! array_key_exists($cleanCp, $sessTree)) {
                            $accumulatedNodeSums[$cleanCp] = ($accumulatedNodeSums[$cleanCp] ?? 0) + 100;
                        }
                    }
                }
            }

            $topicsArr = is_array($lec->topics_json ?? null) ? $lec->topics_json : [];
            $lecTopicProgressMap = null;
            $autoRemainingNote = null;

            if ($hasExplicitTopicProgress && ! $hasPlainCompletedAfterTree && $topicsArr !== []) {
                $treeStats = $this->computeHierarchicalTopicProgress($topicsArr, $accumulatedNodeSums);
                $totalPct = $treeStats['root_avg'];
                $isCompleted = $totalPct >= 100;
                $lecTopicProgressMap = $treeStats['map'];
                if (! $isCompleted && $treeStats['remaining'] !== []) {
                    $autoRemainingNote = mb_substr(implode(', ', array_slice($treeStats['remaining'], 0, 5)), 0, 255);
                }
            } else {
                $isCompleted = $completedSess->isNotEmpty() || (int) $validSessions->sum('progress_pct_delta') >= 100;
                $totalPct = $isCompleted ? 100 : min(95, (int) $validSessions->sum('progress_pct_delta'));
                if ($topicsArr !== []) {
                    if ($isCompleted) {
                        $lecTopicProgressMap = $this->computeHierarchicalTopicProgress($topicsArr, [], '', true)['map'];
                    } elseif ($accumulatedNodeSums !== []) {
                        $lecTopicProgressMap = $this->computeHierarchicalTopicProgress($topicsArr, $accumulatedNodeSums)['map'];
                    } else {
                        $lecTopicProgressMap = [];
                    }
                } elseif ($hasExplicitTopicProgress) {
                    $lecTopicProgressMap = array_map(static fn (int $v): int => max(0, min(100, $v)), $accumulatedNodeSums);
                }
            }

            $actualEnd = $isCompleted
                ? ($completedSess->max(static fn (DspLectureSession $s): string => $s->schedule_date->toDateString())
                    ?? $sess->max(static fn (DspLectureSession $s): string => $s->schedule_date->toDateString()))
                : null;

            $actualSessCount = $validSessions->whereIn('session_outcome', ['COMPLETED', 'PARTIAL', 'CONTINUED'])->count();
            $actualMinutes = (int) $validSessions->sum('actual_minutes');

            $plannedEndStr = ($lec->planned_end_date ?? $lec->planned_date)?->toDateString();
            $delayDays = 0;
            if ($plannedEndStr !== null) {
                $compareDate = $actualEnd ?? $todayStr;
                $delayDays = (int) Carbon::parse($plannedEndStr, 'Asia/Kolkata')
                    ->diffInDays(Carbon::parse($compareDate, 'Asia/Kolkata'), false);
                if (! $isCompleted && $delayDays < 0) {
                    $delayDays = 0;
                }
            }

            $latestWithReason = $sess->sortByDesc('id')->first(static fn (DspLectureSession $s): bool => ! empty($s->delay_reason_code));
            $latestWithRemaining = $sess->sortByDesc('id')->first(static fn (DspLectureSession $s): bool => trim((string) ($s->remaining_subtopic ?? '')) !== '');

            $updatePayload = [
                'status' => $isCompleted ? 'COMPLETED' : ($actualSessCount > 0 ? 'IN_PROGRESS' : 'PENDING'),
                'actual_start_date' => $actualStart,
                'actual_end_date' => $actualEnd,
                'actual_sessions_count' => $actualSessCount,
                'actual_minutes_spent' => $actualMinutes,
                'completion_pct' => $totalPct,
                'delay_days' => $delayDays,
                'delay_reason_code' => $latestWithReason?->delay_reason_code,
                'delay_note' => $isCompleted
                    ? $latestWithReason?->remarks
                    : ($latestWithRemaining?->remaining_subtopic ?? $autoRemainingNote ?? $latestWithReason?->remarks),
            ];
            if ($hasLecTopicProgCol) {
                $updatePayload['topic_progress_json'] = $lecTopicProgressMap;
            }
            $lec->update($updatePayload);
        }
    }

    /**
     * Build comprehensive Daily / Weekly Pace / Topic Drift / Mismatch tracking report for /reports & /governance.
     *
     * @return array<string, mixed>
     */
    /**
     * @param  int|list<int>|null  $campusId
     */
    public function buildTrackingReport(
        int|array|null $campusId = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?string $batchDisplay = null,
        ?int $facultyId = null,
    ): array {
        if (! Schema::hasTable('dsp_plans') || ! Schema::hasTable('dsp_lectures')) {
            return [
                'summary' => [
                    'active_plans_count' => 0,
                    'on_track_count' => 0,
                    'behind_count' => 0,
                    'completed_count' => 0,
                    'total_planned_lectures' => 0,
                    'total_completed_lectures' => 0,
                    'total_planned_minutes' => 0,
                    'total_actual_minutes' => 0,
                    'time_variance_minutes' => 0,
                    'mismatch_count' => 0,
                    'flagged_count' => 0,
                    'pending_change_requests_count' => 0,
                ],
                'plans' => [],
                'weekly_pace' => [],
                'topics' => [],
                'teacher_summary' => [],
                'mismatches' => [],
                'batches_list' => [],
                'delay_reasons' => self::DELAY_REASONS,
            ];
        }

        $reportDateStr = $dateTo ?: ($dateFrom ?: now('Asia/Kolkata')->toDateString());
        $policy = Schema::hasTable('operational_policies') ? OperationalPolicy::forDate($reportDateStr) : null;
        $slipAlertLecs = max(1, (int) ($policy?->dsp_slip_alert_lectures ?? 2));
        $slipAlertDays = max(1, (int) ($policy?->dsp_slip_alert_days ?? 2));
        $requireDelayReason = (bool) ($policy?->dsp_require_delay_reason ?? true);
        $autoShiftHoliday = (bool) ($policy?->dsp_auto_shift_holiday ?? true);
        $autoShiftLeave = (bool) ($policy?->dsp_auto_shift_leave ?? true);
        $penalizeUnexcusedLag = (bool) ($policy?->dsp_penalize_unexcused_lag ?? false);

        $hasSessTable = Schema::hasTable('dsp_lecture_sessions');
        $hasNewCols = Schema::hasColumn('dsp_lectures', 'planned_sessions');
        $hasLecTopicProgCol = Schema::hasColumn('dsp_lectures', 'topic_progress_json');
        $hasPlanCols = Schema::hasColumn('dsp_plans', 'forecast_end_date');
        $hasMasterCol = Schema::hasColumn('dsp_plans', 'is_master_plan');

        $campusIdsFilter = is_array($campusId)
            ? array_values(array_unique(array_filter(array_map('intval', $campusId), static fn (int $id): bool => $id > 0)))
            : ($campusId !== null && $campusId > 0 ? [$campusId] : null);
        if (is_array($campusId) && $campusIdsFilter === []) {
            $campusIdsFilter = [-1];
        }

        $plans = DspPlan::query()
            ->with([
                'campus:id,code,name',
                'lectures',
                ...($hasPlanCols ? ['ownerFaculty:id,faculty_code,name'] : []),
                ...($hasSessTable ? ['sessions.taughtByFaculty:id,faculty_code,name'] : []),
            ])
            ->where('status', 'ACTIVE')
            ->when($hasMasterCol, fn ($q) => $q->where('is_master_plan', false))
            ->when($campusIdsFilter !== null, fn ($q) => $q->whereIn('campus_id', $campusIdsFilter))
            ->when($batchDisplay !== null && $batchDisplay !== '' && $batchDisplay !== 'ALL', fn ($q) => $q->whereRaw('LOWER(batch_display) = ?', [strtolower($batchDisplay)]))
            ->when($facultyId !== null && $facultyId > 0 && $hasPlanCols, function ($q) use ($facultyId): void {
                $q->where(function ($fq) use ($facultyId): void {
                    $fq->where('owner_faculty_id', $facultyId)
                        ->orWhereHas('sessions', fn ($sq) => $sq->where('taught_by_faculty_id', $facultyId));
                });
            })
            ->orderByDesc('id')
            ->get();

        $todayStr = now('Asia/Kolkata')->toDateString();
        $planCards = [];
        $weeklyBuckets = [];
        $topicsRows = [];
        $mismatchRows = [];
        $teacherBuckets = [];
        $batchesSet = [];

        // Bulk-load published OFFLINE_CLASS schedule dates once across all active plans (eliminates per-plan N+1 scan).
        $ocsDatesByPlanKey = [];
        if ($plans->isNotEmpty()) {
            $planCampusIds = $plans->pluck('campus_id')->filter()->map(static fn ($id): int => (int) $id)->unique()->values()->all();
            $minPlanStart = $plans->map(static fn (DspPlan $p): string => $p->start_date->toDateString())->min();
            $neededPlanKeys = [];
            $lowerBatches = [];
            $lowerSubjects = [];
            foreach ($plans as $pl) {
                $b = strtolower(trim((string) $pl->batch_display));
                $s = strtolower(trim((string) $pl->subject));
                $neededPlanKeys[((int) $pl->campus_id).'|'.$b.'|'.$s] = true;
                $lowerBatches[$b] = $b;
                $lowerSubjects[$s] = $s;
            }
            if ($planCampusIds !== [] && $minPlanStart !== null) {
                $batchVals = array_values($lowerBatches);
                $subVals = array_values($lowerSubjects);
                $ocsQuery = FacultyDprTask::query()
                    ->whereIn('campus_id', $planCampusIds)
                    ->where('task_type', 'OFFLINE_CLASS')
                    ->where('status', ScheduleStatus::PUBLISHED->value)
                    ->tap(fn ($q) => DateFilter::gte($q, 'schedule_date', $minPlanStart));
                if (count($batchVals) <= 300 && count($subVals) <= 300) {
                    $bPh = implode(',', array_fill(0, count($batchVals), '?'));
                    $sPh = implode(',', array_fill(0, count($subVals), '?'));
                    $ocsQuery->whereRaw("LOWER(TRIM(COALESCE(batch_display, ''))) IN ({$bPh})", $batchVals)
                        ->whereRaw("LOWER(TRIM(COALESCE(subject, ''))) IN ({$sPh})", $subVals);
                }
                foreach ($ocsQuery->get(['campus_id', 'batch_display', 'subject', 'schedule_date']) as $ot) {
                    $ok = ((int) $ot->campus_id).'|'.strtolower(trim((string) $ot->batch_display)).'|'.strtolower(trim((string) $ot->subject));
                    if (isset($neededPlanKeys[$ok])) {
                        $ocsDatesByPlanKey[$ok][] = $ot->schedule_date->toDateString();
                    }
                }
            }
        }

        foreach ($plans as $plan) {
            $batchesSet[$plan->batch_display] = true;
            $planPlannedMins = 0;
            $planActualMins = 0;
            $planCompleted = 0;
            $planDueCount = 0;
            $planMaxDelay = 0;

            $sessByLec = $hasSessTable ? $plan->sessions->groupBy('dsp_lecture_id') : collect();
            $planKey = ((int) $plan->campus_id).'|'.strtolower(trim((string) $plan->batch_display)).'|'.strtolower(trim((string) $plan->subject));
            $planStartStr = $plan->start_date->toDateString();
            $planOcsDates = collect($ocsDatesByPlanKey[$planKey] ?? [])
                ->filter(static fn (string $d): bool => $d >= $planStartStr)
                ->values();

            $planDefaultMins = (int) (($hasNewCols ? $plan->default_minutes_per_lecture : 0) ?: self::defaultPeriodMinutesForCampus($plan->campus_id ? (int) $plan->campus_id : null));
            foreach ($plan->lectures as $lec) {
                $pStart = ($lec->planned_start_date ?? $lec->planned_date)?->toDateString();
                $pEnd = ($lec->planned_end_date ?? $lec->planned_date)?->toDateString();
                $plannedDays = max(1, (int) ($lec->topic_planned_days ?: 1));
                $plannedSess = $hasNewCols ? max(1, (int) ($lec->planned_sessions ?: $plannedDays)) : $plannedDays;
                $plannedMins = $hasNewCols ? (int) ($lec->planned_minutes ?: ($plannedSess * $planDefaultMins)) : ($plannedSess * $planDefaultMins);
                $lecSessions = $sessByLec->get($lec->id, collect());
                $actualSess = $hasNewCols ? (int) $lec->actual_sessions_count : $lecSessions->count();
                $actualMins = $hasNewCols ? (int) $lec->actual_minutes_spent : (int) $lecSessions->sum('actual_minutes');
                $status = $hasNewCols ? (string) ($lec->status ?: 'PENDING') : 'PENDING';
                $delayDays = $hasNewCols ? (int) $lec->delay_days : 0;
                $lecMismatches = $lecSessions->where('mismatch_flag', true);

                $ocsClassesInWindow = ($pStart !== null && $pEnd !== null)
                    ? $planOcsDates->filter(static fn (string $d): bool => $d >= $pStart && $d <= $pEnd)->count()
                    : 0;

                $aStartStr = $hasNewCols ? $lec->actual_start_date?->toDateString() : null;
                $aEndStr = $hasNewCols ? $lec->actual_end_date?->toDateString() : null;
                $actualDays = 0;
                if ($aStartStr !== null) {
                    $cCur = Carbon::parse($aStartStr, 'Asia/Kolkata');
                    $cEnd = Carbon::parse($aEndStr ?? $todayStr, 'Asia/Kolkata');
                    $guardD = 0;
                    while ($cCur->lessThanOrEqualTo($cEnd) && $guardD < 365) {
                        if (! $cCur->isSunday()) {
                            $actualDays++;
                        }
                        $cCur->addDay();
                        $guardD++;
                    }
                }
                $daysVariance = $actualDays > 0 ? ($actualDays - $plannedDays) : 0;
                $classesVariance = $actualSess > 0 ? ($actualSess - $plannedSess) : 0;

                if ($pEnd !== null && $pEnd <= $todayStr) {
                    $planDueCount++;
                }
                if ($status === 'COMPLETED') {
                    $planCompleted++;
                }
                $planPlannedMins += $plannedMins;
                $planActualMins += $actualMins;
                if ($delayDays > $planMaxDelay) {
                    $planMaxDelay = $delayDays;
                }

                $taughtCodes = $lecSessions
                    ->map(static fn ($s): ?string => $s->taughtByFaculty?->faculty_code
                        ? ($s->is_substitute_session ? $s->taughtByFaculty->faculty_code.' (Sub)' : $s->taughtByFaculty->faculty_code)
                        : null)
                    ->filter()
                    ->unique()
                    ->implode(', ');

                $timeVariance = $actualMins > 0 ? ($actualMins - $plannedMins) : 0;
                $isOverTime = $plannedMins > 0 && $actualMins > $plannedMins;
                $isExtraDays = $actualDays > $plannedDays;
                $isExtraClasses = $actualSess > $plannedSess;
                $isEarly = $status === 'COMPLETED' && ! $isOverTime && ! $isExtraDays && ! $isExtraClasses && ($actualMins < $plannedMins || ($actualDays > 0 && $actualDays < $plannedDays) || ($actualSess > 0 && $actualSess < $plannedSess) || $delayDays < 0);

                $paceVerdict = match (true) {
                    $lecMismatches->isNotEmpty() => 'DPR_MISMATCH',
                    $isOverTime || $isExtraDays || $isExtraClasses || $delayDays > 0 => 'EXTRA_TIME',
                    $isEarly => 'EARLY',
                    $status === 'COMPLETED' => 'ON_TIME',
                    $actualSess > 0 || $actualMins > 0 => 'IN_PROGRESS',
                    default => 'PENDING',
                };

                $flagParts = [];
                if ($lecMismatches->isNotEmpty()) {
                    $flagParts[] = 'DPR Mismatch ('.$lecMismatches->first()->dpr_status_snapshot.')';
                }
                if ($isOverTime) {
                    $flagParts[] = 'Extra Time (+'.($actualMins - $plannedMins).'m)';
                }
                if ($isExtraDays) {
                    $flagParts[] = 'Extra Days (+'.$daysVariance.'d)';
                }
                if ($isExtraClasses) {
                    $flagParts[] = 'Extra Classes (+'.$classesVariance.')';
                }
                if ($delayDays > 0 && ! $isExtraDays) {
                    $flagParts[] = "Delayed (+{$delayDays}d)";
                }
                $verifyStatus = match (true) {
                    $flagParts !== [] => 'FLAGGED',
                    $paceVerdict === 'EARLY' => 'EARLY',
                    $status === 'PENDING' && $actualMins === 0 => 'PENDING',
                    default => 'MATCHED',
                };
                $flagReason = $flagParts !== [] ? implode(' · ', $flagParts) : null;
                $ownerCode = $hasPlanCols ? $plan->ownerFaculty?->faculty_code : null;
                $ownerName = $hasPlanCols ? $plan->ownerFaculty?->name : null;

                $topicsRows[] = [
                    'dsp_plan_id' => $plan->id,
                    'dsp_lecture_id' => $lec->id,
                    'campus_code' => $plan->campus?->code ?? 'NA',
                    'batch_display' => $plan->batch_display,
                    'subject' => $plan->subject,
                    'plan_title' => $plan->title,
                    'owner_faculty_code' => $ownerCode,
                    'owner_faculty_name' => $ownerName,
                    'week_no' => $hasNewCols ? (int) ($lec->week_no ?: 1) : 1,
                    'lecture_no' => (int) $lec->lecture_no,
                    'lecture_name' => $lec->lecture_name ?? null,
                    'topic_name' => $lec->topic_name,
                    'subtopic' => $lec->subtopic,
                    'topics' => is_array($lec->topics_json ?? null) ? $lec->topics_json : [],
                    'topic_progress' => ($hasLecTopicProgCol && is_array($lec->topic_progress_json ?? null))
                        ? $lec->topic_progress_json
                        : [],
                    'planned_days' => $plannedDays,
                    'actual_days' => $actualDays,
                    'days_variance' => $daysVariance,
                    'planned_sessions' => $plannedSess,
                    'ocs_scheduled_classes' => $ocsClassesInWindow,
                    'actual_sessions' => $actualSess,
                    'classes_variance' => $classesVariance,
                    'planned_minutes' => $plannedMins,
                    'actual_minutes' => $actualMins,
                    'time_variance_minutes' => $timeVariance,
                    'planned_start_date' => $pStart,
                    'planned_end_date' => $pEnd,
                    'actual_start_date' => $aStartStr,
                    'actual_end_date' => $aEndStr,
                    'completion_pct' => $hasNewCols ? (int) $lec->completion_pct : 0,
                    'delay_days' => $delayDays,
                    'status' => $status,
                    'pace_verdict' => $paceVerdict,
                    'verify_status' => $verifyStatus,
                    'flag_reason' => $flagReason,
                    'delay_reason_code' => $hasNewCols ? $lec->delay_reason_code : null,
                    'delay_reason_label' => ($hasNewCols && $lec->delay_reason_code) ? (self::DELAY_REASONS[$lec->delay_reason_code] ?? $lec->delay_reason_code) : null,
                    'delay_note' => $hasNewCols ? $lec->delay_note : null,
                    'mismatch_count' => $lecMismatches->count(),
                    'taught_by' => $taughtCodes !== '' ? $taughtCodes : ($ownerCode ?: '—'),
                ];

                $tKey = ($ownerCode ?: 'UNASSIGNED').'|'.$plan->batch_display.'|'.$plan->subject;
                if (! isset($teacherBuckets[$tKey])) {
                    $teacherBuckets[$tKey] = [
                        'key' => $tKey,
                        'campus_code' => $plan->campus?->code ?? 'NA',
                        'teacher_code' => $ownerCode ?: '—',
                        'teacher_name' => $ownerName ?: 'Unassigned',
                        'batch_display' => $plan->batch_display,
                        'subject' => $plan->subject,
                        'total_lectures' => 0,
                        'early_count' => 0,
                        'on_time_count' => 0,
                        'extra_time_count' => 0,
                        'in_progress_count' => 0,
                        'days_variance' => 0,
                        'classes_variance' => 0,
                        'time_variance_minutes' => 0,
                        'mismatch_count' => 0,
                        'extra_topics' => [],
                    ];
                }
                $teacherBuckets[$tKey]['total_lectures']++;
                if ($paceVerdict === 'EARLY') {
                    $teacherBuckets[$tKey]['early_count']++;
                } elseif ($paceVerdict === 'ON_TIME') {
                    $teacherBuckets[$tKey]['on_time_count']++;
                } elseif ($paceVerdict === 'EXTRA_TIME') {
                    $teacherBuckets[$tKey]['extra_time_count']++;
                    $teacherBuckets[$tKey]['extra_topics'][] = 'L'.$lec->lecture_no.' '.($lec->lecture_name ?: $lec->topic_name);
                } elseif ($paceVerdict === 'IN_PROGRESS') {
                    $teacherBuckets[$tKey]['in_progress_count']++;
                }
                $teacherBuckets[$tKey]['days_variance'] += $daysVariance;
                $teacherBuckets[$tKey]['classes_variance'] += $classesVariance;
                $teacherBuckets[$tKey]['time_variance_minutes'] += $timeVariance;
                $teacherBuckets[$tKey]['mismatch_count'] += $lecMismatches->count();

                // Weekly Pace aggregation
                if ($pStart !== null) {
                    $wkStart = Carbon::parse($pStart, 'Asia/Kolkata')->startOfWeek(Carbon::MONDAY);
                    $wkEnd = $wkStart->copy()->addDays(5);
                    $wkKey = "{$plan->id}|{$wkStart->toDateString()}";
                    if (! isset($weeklyBuckets[$wkKey])) {
                        $weeklyBuckets[$wkKey] = [
                            'week_key' => $wkKey,
                            'week_start' => $wkStart->toDateString(),
                            'week_end' => $wkEnd->toDateString(),
                            'week_label' => $wkStart->format('d M').' – '.$wkEnd->format('d M Y'),
                            'campus_code' => $plan->campus?->code ?? 'NA',
                            'batch_display' => $plan->batch_display,
                            'subject' => $plan->subject,
                            'plan_title' => $plan->title,
                            'owner_faculty_code' => $ownerCode,
                            'owner_faculty_name' => $ownerName,
                            'planned_lectures' => 0,
                            'completed_lectures' => 0,
                            'planned_sessions' => 0,
                            'actual_sessions' => 0,
                            'planned_minutes' => 0,
                            'actual_minutes' => 0,
                            'delay_days_max' => 0,
                            'behind_count' => 0,
                            'mismatch_count' => 0,
                            'flagged_count' => 0,
                        ];
                    }
                    $weeklyBuckets[$wkKey]['planned_lectures']++;
                    if ($status === 'COMPLETED') {
                        $weeklyBuckets[$wkKey]['completed_lectures']++;
                    }
                    $weeklyBuckets[$wkKey]['planned_sessions'] += $plannedSess;
                    $weeklyBuckets[$wkKey]['actual_sessions'] += $actualSess;
                    $weeklyBuckets[$wkKey]['planned_minutes'] += $plannedMins;
                    $weeklyBuckets[$wkKey]['actual_minutes'] += $actualMins;
                    $weeklyBuckets[$wkKey]['delay_days_max'] = max($weeklyBuckets[$wkKey]['delay_days_max'], $delayDays);
                    if ($delayDays > 0 || ($pEnd !== null && $pEnd < $todayStr && $status !== 'COMPLETED')) {
                        $weeklyBuckets[$wkKey]['behind_count']++;
                    }
                    $weeklyBuckets[$wkKey]['mismatch_count'] += $lecMismatches->count();
                    if ($verifyStatus === 'FLAGGED') {
                        $weeklyBuckets[$wkKey]['flagged_count']++;
                    }
                }

                foreach ($lecMismatches as $mm) {
                    $mismatchRows[] = [
                        'session_id' => $mm->id,
                        'flag_type' => 'DPR_MISMATCH',
                        'date' => $mm->schedule_date->toDateString(),
                        'campus_code' => $plan->campus?->code ?? 'NA',
                        'batch_display' => $plan->batch_display,
                        'subject' => $plan->subject,
                        'lecture_label' => "W".($hasNewCols ? (int) ($lec->week_no ?: 1) : 1)." · L{$lec->lecture_no} · {$lec->topic_name}",
                        'teacher_claim' => $mm->session_outcome,
                        'dpr_status' => $mm->dpr_status_snapshot,
                        'planned_minutes' => $plannedMins,
                        'actual_minutes' => $actualMins,
                        'time_variance_minutes' => $timeVariance,
                        'taught_by' => $mm->taughtByFaculty?->faculty_code ?? ($ownerCode ?: '—'),
                        'remarks' => $mm->remarks ?: 'Teacher EOD conflicts with Floor DPR.',
                    ];
                }
                if ($lecMismatches->isEmpty() && ($isOverTime || $delayDays > 0)) {
                    $mismatchRows[] = [
                        'session_id' => -1 * (int) $lec->id,
                        'flag_type' => $isOverTime ? 'TIME_OVERRUN' : 'DELAYED',
                        'date' => ($hasNewCols ? ($lec->actual_end_date?->toDateString() ?? $lec->actual_start_date?->toDateString()) : null) ?? ($pEnd ?? $todayStr),
                        'campus_code' => $plan->campus?->code ?? 'NA',
                        'batch_display' => $plan->batch_display,
                        'subject' => $plan->subject,
                        'lecture_label' => "W".($hasNewCols ? (int) ($lec->week_no ?: 1) : 1)." · L{$lec->lecture_no} · {$lec->topic_name}",
                        'teacher_claim' => $isOverTime ? "Taken {$actualMins}m vs {$plannedMins}m" : "Delayed +{$delayDays}d",
                        'dpr_status' => $status,
                        'planned_minutes' => $plannedMins,
                        'actual_minutes' => $actualMins,
                        'time_variance_minutes' => $timeVariance,
                        'taught_by' => $taughtCodes !== '' ? $taughtCodes : ($ownerCode ?: '—'),
                        'remarks' => $flagReason,
                    ];
                }
            }

            $totalLecs = $plan->lectures->count();
            $lagLecs = max(0, $planDueCount - $planCompleted);
            $alertTriggered = ($lagLecs >= $slipAlertLecs) || ($planMaxDelay >= $slipAlertDays);
            $excusedReasons = ['TEACHER_LEAVE', 'HOLIDAY_SHIFT', 'CLASS_CANCELLED', 'TEST_PREP'];
            $hasUnexcusedLag = $penalizeUnexcusedLag && $alertTriggered && $plan->lectures->contains(
                static fn ($l): bool => $l->delay_reason_code === null || ! in_array($l->delay_reason_code, $excusedReasons, true)
            );
            $planStatus = $planCompleted >= $totalLecs && $totalLecs > 0
                ? 'COMPLETED'
                : ($lagLecs === 0 && $planMaxDelay <= 0 ? 'ON_TRACK' : 'BEHIND');

            $planCards[] = [
                'id' => $plan->id,
                'campus_code' => $plan->campus?->code ?? 'NA',
                'batch_display' => $plan->batch_display,
                'subject' => $plan->subject,
                'title' => $plan->title,
                'owner_faculty_name' => $hasPlanCols ? $plan->ownerFaculty?->name : null,
                'start_date' => $plan->start_date->toDateString(),
                'target_end_date' => $hasPlanCols ? $plan->target_end_date?->toDateString() : null,
                'forecast_end_date' => $hasPlanCols ? $plan->forecast_end_date?->toDateString() : null,
                'total_lectures' => $totalLecs,
                'due_lectures' => $planDueCount,
                'completed_lectures' => $planCompleted,
                'completion_pct' => $totalLecs > 0 ? round(($planCompleted / $totalLecs) * 100, 1) : 0.0,
                'lag_lectures' => $lagLecs,
                'max_delay_days' => $planMaxDelay,
                'alert_triggered' => $alertTriggered,
                'unexcused_lag_flag' => $hasUnexcusedLag,
                'planned_minutes' => $planPlannedMins,
                'actual_minutes' => $planActualMins,
                'status' => $planStatus,
            ];
        }

        $weeklyRows = array_values(array_map(static function (array $w): array {
            $status = $w['mismatch_count'] > 0
                ? 'MISMATCH'
                : (($w['flagged_count'] ?? 0) > 0
                    ? 'FLAGGED'
                    : ($w['completed_lectures'] >= $w['planned_lectures'] && $w['planned_lectures'] > 0
                        ? 'COMPLETED'
                        : ($w['behind_count'] > 0 ? 'BEHIND' : 'ON_TRACK')));

            return array_merge($w, [
                'time_variance_minutes' => $w['actual_minutes'] - $w['planned_minutes'],
                'week_status' => $status,
            ]);
        }, $weeklyBuckets));

        usort($weeklyRows, static fn (array $a, array $b): int => strcmp($b['week_start'], $a['week_start']));
        $batchesList = array_keys($batchesSet);
        sort($batchesList, SORT_NATURAL | SORT_FLAG_CASE);

        $pendingCr = Schema::hasTable('dsp_change_requests')
            ? DspChangeRequest::query()
                ->where('status', 'PENDING')
                ->when($campusIdsFilter !== null, fn ($q) => $q->whereHas('plan', fn ($pq) => $pq->whereIn('campus_id', $campusIdsFilter)))
                ->count()
            : 0;

        $colPlans = collect($planCards);
        $totPlannedMin = (int) $colPlans->sum('planned_minutes');
        $totActualMin = (int) $colPlans->sum('actual_minutes');

        return [
            'summary' => [
                'active_plans_count' => count($planCards),
                'on_track_count' => $colPlans->where('status', 'ON_TRACK')->count(),
                'behind_count' => $colPlans->where('status', 'BEHIND')->count(),
                'completed_count' => $colPlans->where('status', 'COMPLETED')->count(),
                'total_planned_lectures' => (int) $colPlans->sum('total_lectures'),
                'total_completed_lectures' => (int) $colPlans->sum('completed_lectures'),
                'total_planned_minutes' => $totPlannedMin,
                'total_actual_minutes' => $totActualMin,
                'time_variance_minutes' => $totActualMin - $totPlannedMin,
                'mismatch_count' => count(array_filter($mismatchRows, static fn (array $r): bool => ($r['flag_type'] ?? 'DPR_MISMATCH') === 'DPR_MISMATCH')),
                'flagged_count' => count($mismatchRows),
                'alert_plans_count' => $colPlans->where('alert_triggered', true)->count(),
                'unexcused_lag_plans_count' => $colPlans->where('unexcused_lag_flag', true)->count(),
                'pending_change_requests_count' => $pendingCr,
            ],
            'policy' => [
                'dsp_slip_alert_lectures' => $slipAlertLecs,
                'dsp_slip_alert_days' => $slipAlertDays,
                'dsp_require_delay_reason' => $requireDelayReason,
                'dsp_auto_shift_holiday' => $autoShiftHoliday,
                'dsp_auto_shift_leave' => $autoShiftLeave,
                'dsp_penalize_unexcused_lag' => $penalizeUnexcusedLag,
            ],
            'plans' => $planCards,
            'weekly_pace' => $weeklyRows,
            'topics' => $topicsRows,
            'teacher_summary' => array_values($teacherBuckets),
            'mismatches' => $mismatchRows,
            'batches_list' => $batchesList,
            'delay_reasons' => self::DELAY_REASONS,
        ];
    }

    /**
     * Resolve actual class minutes directly from Floor DPR clock timings first,
     * falling back to Floor DPR credit_minutes, then scheduled slot duration.
     *
     * @return array{minutes: int, source: string}
     */
    public static function resolveTaskActualMinutesInfo(
        FacultyDprTask $task,
        string $outcome = 'PARTIAL',
        string $dprStatus = 'PENDING',
    ): array {
        if (in_array($dprStatus, ['NAHI_HUA', 'CHHUTTI'], true) || in_array($outcome, ['NOT_TAKEN', 'CANCELLED'], true)) {
            return ['minutes' => 0, 'source' => 'NOT_TAKEN'];
        }
        $log = $task->relationLoaded('monitoringLog') ? $task->monitoringLog : $task->monitoringLog()->first();
        if ($log !== null && $log->actual_in_time !== null && $log->actual_out_time !== null) {
            $in = Carbon::parse(substr((string) $log->actual_in_time, 0, 5), 'Asia/Kolkata');
            $out = Carbon::parse(substr((string) $log->actual_out_time, 0, 5), 'Asia/Kolkata');
            $diff = $in->diffInMinutes($out, false);
            if ($diff > 0 && $diff <= 360) {
                return ['minutes' => (int) $diff, 'source' => 'FLOOR_DPR_CLOCK'];
            }
        }
        if ($log !== null && (int) ($log->credit_minutes ?? 0) > 0 && (int) $log->credit_minutes <= 360 && in_array($dprStatus, ['HELD'], true)) {
            return ['minutes' => (int) $log->credit_minutes, 'source' => 'FLOOR_DPR_CREDIT'];
        }

        return ['minutes' => max(0, (int) ($task->duration_minutes ?: self::defaultPeriodMinutesForCampus($task->campus_id ? (int) $task->campus_id : null))), 'source' => 'SLOT_DURATION'];
    }

    /**
     * Build ordered chronological day-by-day session history with running cumulative % for a lecture.
     *
     * @param  Collection<int, DspLectureSession>  $sessions
     * @return list<array<string, mixed>>
     */
    public static function buildSessionHistory(
        Collection $sessions,
        ?int $currentTaskId = null,
        int $plannedMinutes = 80,
    ): array {
        $sorted = $sessions
            ->sortBy([
                static fn (DspLectureSession $s): string => $s->schedule_date->toDateString(),
                static fn (DspLectureSession $s): int => (int) $s->id,
            ])
            ->values();

        $cumPct = 0;
        $cumMins = 0;
        $rows = [];
        foreach ($sorted as $s) {
            $isInvalid = (bool) $s->mismatch_flag && $s->dpr_status_snapshot !== 'HELD';
            $delta = $isInvalid ? 0 : max(0, min(100, (int) ($s->progress_pct_delta ?? 0)));
            $mins = max(0, (int) ($s->actual_minutes ?? 0));
            if (! $isInvalid) {
                $cumPct = $s->session_outcome === 'COMPLETED' ? 100 : min(100, $cumPct + $delta);
            }
            $cumMins += $mins;

            $rows[] = [
                'session_id' => (int) $s->id,
                'dpr_task_id' => (int) $s->dpr_task_id,
                'date' => $s->schedule_date->toDateString(),
                'date_label' => $s->schedule_date->format('d M'),
                'session_outcome' => (string) ($s->session_outcome ?: 'PARTIAL'),
                'progress_pct_delta' => $delta,
                'cumulative_pct' => $cumPct,
                'actual_minutes' => $mins,
                'cumulative_minutes' => $cumMins,
                'extra_minutes' => max(0, $cumMins - max(1, $plannedMinutes)),
                'dpr_status' => (string) ($s->dpr_status_snapshot ?: 'PENDING'),
                'mismatch_flag' => (bool) $s->mismatch_flag,
                'remaining_subtopic' => $s->remaining_subtopic,
                'is_current_task' => $currentTaskId !== null && (int) $s->dpr_task_id === $currentTaskId,
            ];
        }

        return $rows;
    }

    private function resolveActualMinutes(FacultyDprTask $task, string $outcome, string $dprStatus): int
    {
        return self::resolveTaskActualMinutesInfo($task, $outcome, $dprStatus)['minutes'];
    }

    private function isOwnerOnUnsubstitutedLeave(FacultyDprTask $task, ?int $subFacId): bool
    {
        if ($subFacId !== null || $task->faculty_id === null || ! Schema::hasTable('faculty_leaves')) {
            return false;
        }
        $dStr = $task->schedule_date->toDateString();

        return FacultyLeave::query()
            ->where('faculty_id', $task->faculty_id)
            ->where('status', 'APPROVED')
            ->tap(fn ($q) => DateFilter::range($q, 'leave_date', $dStr, $dStr))
            ->get()
            ->contains(fn (FacultyLeave $lv): bool => $lv->overlapsTimeWindow((string) $task->start_time, (string) $task->end_time));
    }

    /**
     * Normalize and lecture-scope per-node topic progress input (delta 0..100).
     *
     * @param  array<mixed, mixed>  $rawTopicProgress
     * @return array<string, int>
     */
    private function normalizeTopicProgressForLecture(array $rawTopicProgress, int $lecId): array
    {
        $lecPrefix = "L{$lecId}::";
        $normalized = [];

        foreach ($rawTopicProgress as $rawKey => $rawVal) {
            if (is_int($rawKey) && is_array($rawVal)) {
                $path = trim((string) ($rawVal['path'] ?? $rawVal['key'] ?? ''));
                $pctRaw = $rawVal['pct_delta'] ?? $rawVal['pct'] ?? 0;
            } else {
                $path = trim((string) $rawKey);
                $pctRaw = $rawVal;
            }

            if ($path === '' || ! is_numeric($pctRaw)) {
                continue;
            }

            if (preg_match('/^L(\d+)::/', $path, $matches) === 1) {
                if ((int) $matches[1] !== $lecId) {
                    continue;
                }
                $path = substr($path, strlen($lecPrefix));
            }

            $cleanPath = mb_substr(trim($path), 0, 255);
            if ($cleanPath === '') {
                continue;
            }

            $pct = max(0, min(100, (int) round((float) $pctRaw)));
            if ($pct > 0) {
                $normalized[$cleanPath] = $pct;
            }
        }

        return $normalized;
    }

    /**
     * Compute independent per-node progress (0..100) across every Topic / Sub-topic node.
     * Marking one node (parent OR child) NEVER auto-completes or cascades into any other node!
     *
     * @param  array<int, array<string, mixed>>  $nodes
     * @param  array<string, int>  $accumulatedSums
     * @return array{map: array<string, int>, root_avg: int, direct_avg: int, has_any_child_sum: bool, remaining: list<string>}
     */
    public static function computeTreeProgressFromSums(
        array $nodes,
        array $accumulatedSums,
        string $prefix = '',
        bool $forceComplete = false,
    ): array {
        $map = [];
        $allPcts = [];
        $remaining = [];
        $hasAnySum = false;

        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            $label = trim((string) ($node['topic'] ?? $node['label'] ?? ''));
            if ($label === '') {
                continue;
            }
            $path = $prefix === '' ? $label : "{$prefix} → {$label}";
            $ownAccum = max(0, min(100, (int) ($accumulatedSums[$path] ?? 0)));
            if ($ownAccum > 0) {
                $hasAnySum = true;
            }

            $pct = $forceComplete ? 100 : $ownAccum;
            $map[$path] = $pct;
            $allPcts[] = $pct;
            if ($pct < 100) {
                $remaining[] = $pct > 0 ? "{$path} ({$pct}%)" : $path;
            }

            $rawKids = (is_array($node['children'] ?? null) && $node['children'] !== [])
                ? $node['children']
                : (is_array($node['subtopics'] ?? null) ? array_map(
                    static fn ($s): array => is_array($s) ? $s : ['topic' => (string) $s],
                    array_filter($node['subtopics'], static fn ($s): bool => is_array($s) || trim((string) $s) !== ''),
                ) : []);
            $children = array_values($rawKids);
            if ($children !== []) {
                $childStats = self::computeTreeProgressFromSums($children, $accumulatedSums, $path, $forceComplete);
                if ($childStats['has_any_child_sum']) {
                    $hasAnySum = true;
                }
                foreach ($childStats['map'] as $cPath => $cPct) {
                    $map[$cPath] = $cPct;
                    $allPcts[] = $cPct;
                }
                array_push($remaining, ...$childStats['remaining']);
            }
        }

        $avg = $allPcts !== []
            ? max(0, min(100, (int) round(array_sum($allPcts) / count($allPcts))))
            : 0;

        return [
            'map' => $map,
            'root_avg' => $avg,
            'direct_avg' => $avg,
            'has_any_child_sum' => $hasAnySum,
            'remaining' => $remaining,
        ];
    }

    /**
     * Instance proxy to compute hierarchical topic progress.
     *
     * @param  array<int, array<string, mixed>>  $nodes
     * @param  array<string, int>  $accumulatedSums
     * @return array{map: array<string, int>, root_avg: int, direct_avg: int, has_any_child_sum: bool, remaining: list<string>}
     */
    private function computeHierarchicalTopicProgress(
        array $nodes,
        array $accumulatedSums,
        string $prefix = '',
        bool $forceComplete = false,
    ): array {
        return self::computeTreeProgressFromSums($nodes, $accumulatedSums, $prefix, $forceComplete);
    }

    /**
     * Compare progress across classes, batches, and teachers under each canonical Subject + Class Master Lecture Plan.
     *
     * @return array<string, mixed>
     */
    /**
     * @param  int|list<int>|null  $campusId
     */
    public function buildMasterSubjectComparisonReport(
        int|array|null $campusId = null,
        ?string $subject = null,
        ?string $classLabel = null,
    ): array {
        if (! Schema::hasTable('dsp_plans') || ! Schema::hasTable('dsp_lectures')) {
            return ['groups' => [], 'summary' => ['master_plans_count' => 0, 'linked_batches_count' => 0, 'standalone_batches_count' => 0]];
        }

        $campusIdsFilter = is_array($campusId)
            ? array_values(array_unique(array_filter(array_map('intval', $campusId), static fn (int $id): bool => $id > 0)))
            : ($campusId !== null && $campusId > 0 ? [$campusId] : null);
        if (is_array($campusId) && $campusIdsFilter === []) {
            $campusIdsFilter = [-1];
        }

        $hasMasterCol = Schema::hasColumn('dsp_plans', 'is_master_plan');
        $hasPlanCols = Schema::hasColumn('dsp_plans', 'forecast_end_date');
        $hasLecCols = Schema::hasColumn('dsp_lectures', 'planned_sessions');
        $hasSessTable = Schema::hasTable('dsp_lecture_sessions');
        $todayStr = now('Asia/Kolkata')->toDateString();

        $normSub = $subject !== null && trim($subject) !== '' && strtoupper(trim($subject)) !== 'ALL'
            ? strtolower(trim($subject))
            : null;
        $normClass = $classLabel !== null && trim($classLabel) !== '' && strtoupper(trim($classLabel)) !== 'ALL'
            ? strtolower(trim($classLabel))
            : null;

        $masters = $hasMasterCol
            ? DspPlan::query()
                ->with(['campus:id,code,name', 'lectures'])
                ->where('status', 'ACTIVE')
                ->where('is_master_plan', true)
                ->when($campusIdsFilter !== null, fn ($q) => $q->whereIn('campus_id', $campusIdsFilter))
                ->when($normSub !== null, fn ($q) => $q->whereRaw('LOWER(subject) = ?', [$normSub]))
                ->when($normClass !== null, fn ($q) => $q->whereRaw("LOWER(COALESCE(class_label, '')) = ?", [$normClass]))
                ->orderBy('subject')
                ->orderBy('class_label')
                ->orderByDesc('id')
                ->get()
            : collect();

        $executionPlans = DspPlan::query()
            ->with([
                'campus:id,code,name',
                'lectures',
                ...($hasPlanCols ? ['ownerFaculty:id,faculty_code,name'] : []),
                ...($hasSessTable ? ['sessions.taughtByFaculty:id,faculty_code,name'] : []),
            ])
            ->where('status', 'ACTIVE')
            ->when($hasMasterCol, fn ($q) => $q->where('is_master_plan', false))
            ->when($campusIdsFilter !== null, fn ($q) => $q->whereIn('campus_id', $campusIdsFilter))
            ->when($normSub !== null, fn ($q) => $q->whereRaw('LOWER(subject) = ?', [$normSub]))
            ->when($normClass !== null && $hasMasterCol, fn ($q) => $q->whereRaw("LOWER(COALESCE(class_label, '')) = ?", [$normClass]))
            ->orderBy('batch_display')
            ->orderByDesc('id')
            ->get();

        $serializeBatchRow = static function (DspPlan $p) use ($hasPlanCols, $hasLecCols, $hasSessTable, $todayStr): array {
            $lectures = $p->lectures;
            $totalLec = $lectures->count();
            $completedLec = $hasLecCols ? $lectures->where('status', 'COMPLETED')->count() : 0;
            $runningLec = $hasLecCols
                ? $lectures->filter(static fn (DspLecture $l): bool => (string) ($l->status ?: 'PENDING') !== 'COMPLETED' && ((string) ($l->status ?: '') === 'IN_PROGRESS' || (int) ($l->completion_pct ?? 0) > 0))->count()
                : 0;
            $overallPct = $hasLecCols && $totalLec > 0
                ? (int) round($lectures->sum(static fn (DspLecture $l): int => (int) ($l->completion_pct ?? 0)) / $totalLec)
                : 0;
            $planDefaultMins = (int) (($hasPlanCols ? $p->default_minutes_per_lecture : 0) ?: self::defaultPeriodMinutesForCampus((int) $p->campus_id));
            $plannedMins = $hasLecCols ? (int) $lectures->sum('planned_minutes') : ($totalLec * $planDefaultMins);
            $actualMins = $hasLecCols ? (int) $lectures->sum('actual_minutes_spent') : 0;

            $dueCount = $hasLecCols
                ? $lectures->filter(static fn (DspLecture $l): bool => ($l->planned_end_date ?? $l->planned_date)?->toDateString() <= $todayStr)->count()
                : 0;
            $lagLectures = max(0, $dueCount - $completedLec);

            $teacherCounts = [];
            if ($hasSessTable && $p->relationLoaded('sessions')) {
                foreach ($p->sessions as $sess) {
                    $tf = $sess->taughtByFaculty;
                    if ($tf === null) {
                        continue;
                    }
                    if (! isset($teacherCounts[$tf->id])) {
                        $teacherCounts[$tf->id] = [
                            'id' => (int) $tf->id,
                            'faculty_code' => $tf->faculty_code,
                            'name' => $tf->name,
                            'sessions_count' => 0,
                        ];
                    }
                    $teacherCounts[$tf->id]['sessions_count']++;
                }
            }
            $owner = $hasPlanCols ? $p->ownerFaculty : null;
            if ($owner !== null && ! isset($teacherCounts[$owner->id])) {
                $teacherCounts[$owner->id] = [
                    'id' => (int) $owner->id,
                    'faculty_code' => $owner->faculty_code,
                    'name' => $owner->name,
                    'sessions_count' => 0,
                ];
            }

            $status = match (true) {
                $totalLec > 0 && $completedLec >= $totalLec => 'COMPLETED',
                $lagLectures <= 0 => 'ON_TRACK',
                $lagLectures === 1 => 'SLIGHT_LAG',
                default => 'BEHIND',
            };

            return [
                'plan_id' => (int) $p->id,
                'campus_id' => (int) $p->campus_id,
                'campus_code' => $p->campus?->code,
                'class_label' => $p->class_label ?? null,
                'batch_display' => $p->batch_display,
                'subject' => $p->subject,
                'title' => $p->title,
                'master_plan_id' => $p->master_plan_id ?? null,
                'owner_faculty_id' => $owner?->id,
                'owner_faculty_code' => $owner?->faculty_code,
                'owner_faculty_name' => $owner?->name,
                'teachers_taught' => array_values($teacherCounts),
                'total_lectures' => $totalLec,
                'completed_lectures' => $completedLec,
                'running_lectures' => $runningLec,
                'overall_completion_pct' => $overallPct,
                'planned_minutes' => $plannedMins,
                'actual_minutes' => $actualMins,
                'due_lectures' => $dueCount,
                'lag_lectures' => $lagLectures,
                'start_date' => $p->start_date->toDateString(),
                'target_end_date' => $hasPlanCols ? $p->target_end_date?->toDateString() : null,
                'forecast_end_date' => $hasPlanCols ? $p->forecast_end_date?->toDateString() : null,
                'status' => $status,
            ];
        };

        $groups = [];
        $linkedPlanIds = [];
        $byMasterId = $hasMasterCol ? $executionPlans->whereNotNull('master_plan_id')->groupBy('master_plan_id') : collect();

        foreach ($masters as $m) {
            $linked = $byMasterId->get($m->id, collect());
            $rows = $linked->map(static function (DspPlan $p) use ($serializeBatchRow, &$linkedPlanIds): array {
                $linkedPlanIds[(int) $p->id] = true;

                return $serializeBatchRow($p);
            })->values()->all();

            $pcts = array_column($rows, 'overall_completion_pct');
            $teacherIdSet = [];
            foreach ($rows as $r) {
                foreach ($r['teachers_taught'] as $tt) {
                    $teacherIdSet[(int) $tt['id']] = true;
                }
            }

            $groups[] = [
                'group_key' => 'master-'.$m->id,
                'master_plan_id' => (int) $m->id,
                'is_linked_to_master' => true,
                'campus_id' => (int) $m->campus_id,
                'campus_code' => $m->campus?->code,
                'subject' => $m->subject,
                'class_label' => $m->class_label ?: 'General',
                'title' => $m->title,
                'total_lectures' => $m->lectures->count(),
                'assigned_batches_count' => count($rows),
                'distinct_teachers_count' => count($teacherIdSet),
                'avg_completion_pct' => $pcts !== [] ? (int) round(array_sum($pcts) / count($pcts)) : 0,
                'best_completion_pct' => $pcts !== [] ? max($pcts) : 0,
                'lowest_completion_pct' => $pcts !== [] ? min($pcts) : 0,
                'spread_pct' => $pcts !== [] ? (max($pcts) - min($pcts)) : 0,
                'batches' => $rows,
            ];
        }

        // Also group standalone non-master plans by (campus_id, subject, class_label) so reports never miss legacy plans
        $standalone = $executionPlans->reject(static fn (DspPlan $p): bool => isset($linkedPlanIds[(int) $p->id]));
        $standaloneGrouped = $standalone->groupBy(static fn (DspPlan $p): string => implode('|', [
            (int) $p->campus_id,
            strtolower(trim((string) $p->subject)),
            strtolower(trim((string) ($p->class_label ?: 'Unassigned Class'))),
        ]));

        $standaloneBatchesCount = 0;
        foreach ($standaloneGrouped as $key => $items) {
            /** @var DspPlan $first */
            $first = $items->first();
            $rows = $items->map($serializeBatchRow)->values()->all();
            $standaloneBatchesCount += count($rows);
            $pcts = array_column($rows, 'overall_completion_pct');
            $teacherIdSet = [];
            foreach ($rows as $r) {
                foreach ($r['teachers_taught'] as $tt) {
                    $teacherIdSet[(int) $tt['id']] = true;
                }
            }

            $groups[] = [
                'group_key' => 'standalone-'.$key,
                'master_plan_id' => null,
                'is_linked_to_master' => false,
                'campus_id' => (int) $first->campus_id,
                'campus_code' => $first->campus?->code,
                'subject' => $first->subject,
                'class_label' => $first->class_label ?: 'Standalone Batches',
                'title' => "{$first->subject} — Standalone Batch Plans",
                'total_lectures' => (int) $items->max(static fn (DspPlan $p): int => $p->lectures->count()),
                'assigned_batches_count' => count($rows),
                'distinct_teachers_count' => count($teacherIdSet),
                'avg_completion_pct' => $pcts !== [] ? (int) round(array_sum($pcts) / count($pcts)) : 0,
                'best_completion_pct' => $pcts !== [] ? max($pcts) : 0,
                'lowest_completion_pct' => $pcts !== [] ? min($pcts) : 0,
                'spread_pct' => $pcts !== [] ? (max($pcts) - min($pcts)) : 0,
                'batches' => $rows,
            ];
        }

        return [
            'groups' => $groups,
            'summary' => [
                'master_plans_count' => $masters->count(),
                'linked_batches_count' => count($linkedPlanIds),
                'standalone_batches_count' => $standaloneBatchesCount,
                'groups_count' => count($groups),
            ],
        ];
    }

    private function notifyAdminsOfMismatch(
        FacultyDprTask $task,
        DspPlan $plan,
        string $dprStatus,
        string $outcome,
        ?User $actor,
    ): void {
        $admins = User::query()
            ->where('is_active', true)
            ->where(function ($q) use ($plan): void {
                $q->where('role', UserRole::ADMIN_HEAD->value)
                    ->orWhere('is_super_admin', true)
                    ->orWhere(function ($wq) use ($plan): void {
                        $wq->where('role', UserRole::SCHEDULER->value)->where('campus_id', $plan->campus_id);
                    });
            })
            ->get();

        foreach ($admins as $admin) {
            $this->notificationService->notifyChange(
                faculty: $task->faculty,
                targetUser: $admin,
                scheduleDate: $task->schedule_date->toDateString(),
                eventType: 'DSP_DPR_MISMATCH',
                eventLabel: 'DSP / DPR Mismatch',
                title: "Mismatch: {$plan->batch_display} · {$plan->subject}",
                reason: "Teacher EOD reported {$outcome}, while Floor DPR recorded {$dprStatus}.",
                changes: [
                    ['field' => 'Floor DPR', 'old' => '—', 'new' => $dprStatus],
                    ['field' => 'Teacher EOD', 'old' => '—', 'new' => $outcome],
                ],
                actor: $actor,
                targetUrl: '/reports',
            );
        }
    }
}
