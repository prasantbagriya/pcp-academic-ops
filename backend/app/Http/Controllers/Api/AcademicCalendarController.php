<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicCalendarDay;
use App\Models\DspPlan;
use App\Services\AcademicCalendarService;
use App\Services\DspTrackingEngineService;
use App\Support\DateFilter;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class AcademicCalendarController extends Controller
{
    public function indexCalendarDays(Request $request): JsonResponse
    {
        if (! Schema::hasTable('academic_calendar_days')) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $calService = app(AcademicCalendarService::class);
        $hasExt = $calService->hasExtendedColumns();
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;
        if ($wingCampusIds !== null && $requestedCampusId !== null && $requestedCampusId > 0 && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Wing restriction active.'], 403);
        }
        $effectiveCampusIds = ($requestedCampusId !== null && $requestedCampusId > 0)
            ? [$requestedCampusId]
            : $wingCampusIds;
        $includeArchived = filter_var($request->query('include_archived', false), FILTER_VALIDATE_BOOLEAN);
        $dayType = strtoupper(trim((string) $request->query('day_type', '')));
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));
        $month = trim((string) $request->query('month', ''));

        if ($dateFrom === '' && $dateTo === '' && preg_match('/^\d{4}-\d{2}$/', $month) === 1) {
            $mc = Carbon::createFromFormat('Y-m', $month, 'Asia/Kolkata')->startOfMonth();
            $dateFrom = $mc->toDateString();
            $dateTo = $mc->copy()->endOfMonth()->toDateString();
        }

        $q = AcademicCalendarDay::query()
            ->with(['campus:id,code,name', 'createdBy:id,name'])
            ->when($effectiveCampusIds !== null, fn ($wq) => $wq->where(function ($sub) use ($effectiveCampusIds): void {
                $sub->whereNull('campus_id')->orWhereIn('campus_id', $effectiveCampusIds);
            }))
            ->when($hasExt && ! $includeArchived, fn ($wq) => $wq->where('is_active', true))
            ->when($dayType !== '' && in_array($dayType, AcademicCalendarDay::DAY_TYPES, true), fn ($wq) => $wq->where('day_type', $dayType))
            ->orderByDesc('calendar_date')
            ->orderByDesc('id');

        if ($dateFrom !== '' && $dateTo !== '') {
            DateFilter::range($q, 'calendar_date', $dateFrom, $dateTo);
        }

        $rows = $q->limit(400)->get();
        $countsMap = $calService->bulkPreservedCounts($rows);
        $days = $rows
            ->map(fn (AcademicCalendarDay $d): array => $calService->serializeDay($d, $countsMap['ocs'], $countsMap['dpr']))
            ->values()
            ->all();

        return response()->json(['success' => true, 'data' => $days]);
    }

    public function calendarSummary(Request $request): JsonResponse
    {
        $user = $request->user();
        $wingCampusIds = $user->wingRestrictedCampusIds();
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;
        if ($wingCampusIds !== null && $requestedCampusId !== null && $requestedCampusId > 0 && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Wing restriction active.'], 403);
        }

        $nowIst = now('Asia/Kolkata');
        $dateFrom = trim((string) $request->query('date_from', $nowIst->copy()->startOfMonth()->toDateString()));
        $dateTo = trim((string) $request->query('date_to', $nowIst->copy()->endOfMonth()->toDateString()));
        if (! Carbon::canBeCreatedFromFormat($dateFrom, 'Y-m-d')) {
            $dateFrom = $nowIst->copy()->startOfMonth()->toDateString();
        }
        if (! Carbon::canBeCreatedFromFormat($dateTo, 'Y-m-d')) {
            $dateTo = $nowIst->copy()->endOfMonth()->toDateString();
        }

        $facultyId = $request->filled('faculty_id') ? (int) $request->query('faculty_id') : null;
        $effectiveScope = 'ALL';
        if (! $user->isSuperAdmin() && ! $user->hasPermission('ocs_scheduler', 'reports_all_faculty', 'user_access_management', 'ca_payroll_approval')) {
            $effectiveScope = 'SELF';
            $facultyId = $user->faculty?->id;
        } elseif ($facultyId !== null && $facultyId > 0) {
            $effectiveScope = 'INDIVIDUAL';
        }

        $report = app(AcademicCalendarService::class)->buildHolidayAndLeaveReport(
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            campusId: ($requestedCampusId !== null && $requestedCampusId > 0) ? $requestedCampusId : $wingCampusIds,
            facultyId: $facultyId,
            viewer: $user,
            effectiveScope: $effectiveScope,
        );

        return response()->json(['success' => true, 'data' => $report]);
    }

    public function storeCalendarDay(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'calendar_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:calendar_date'],
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'day_type' => ['required', 'string', Rule::in(AcademicCalendarDay::DAY_TYPES)],
            'title' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:1000'],
            'applies_to' => ['nullable', 'string', Rule::in(AcademicCalendarDay::APPLIES_TO)],
            'is_half_day' => ['nullable', 'boolean'],
            'lock_schedule' => ['nullable', 'boolean'],
        ]);

        $wingCampusIds = $user->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && (! isset($data['campus_id']) || ! in_array((int) $data['campus_id'], $wingCampusIds, true))) {
            return response()->json(['success' => false, 'message' => 'Wing Admin can add calendar days only for their wing(s).'], 403);
        }

        $startCarbon = Carbon::createFromFormat('Y-m-d', $data['calendar_date'], 'Asia/Kolkata')->startOfDay();
        $endStr = ! empty($data['end_date']) ? $data['end_date'] : $data['calendar_date'];
        $endCarbon = Carbon::createFromFormat('Y-m-d', $endStr, 'Asia/Kolkata')->startOfDay();
        $spanDays = (int) $startCarbon->diffInDays($endCarbon) + 1;
        if ($spanDays > 90) {
            return response()->json(['success' => false, 'message' => 'Date range cannot exceed 90 days at once.'], 422);
        }

        $calService = app(AcademicCalendarService::class);
        $hasExt = $calService->hasExtendedColumns();
        $isHalfDay = (bool) ($data['is_half_day'] ?? false);
        $isHoliday = AcademicCalendarDay::isHolidayType($data['day_type']);
        $dayWeight = $isHoliday ? ($isHalfDay ? 0.5 : 1.0) : 0.0;
        $lockSchedule = array_key_exists('lock_schedule', $data)
            ? (bool) $data['lock_schedule']
            : ($isHoliday && ! $isHalfDay);
        $groupUuid = $spanDays > 1 ? (string) Str::uuid() : null;
        $campusId = isset($data['campus_id']) ? (int) $data['campus_id'] : null;

        $created = [];
        $preservedOcs = 0;
        $preservedDpr = 0;
        $cursor = $startCarbon->copy();
        while ($cursor->lessThanOrEqualTo($endCarbon)) {
            $dStr = $cursor->toDateString();
            $attrs = [
                'calendar_date' => $dStr,
                'campus_id' => $campusId,
                'day_type' => $data['day_type'],
                'title' => trim($data['title']),
                'created_by_user_id' => $user->id,
            ];
            if ($hasExt) {
                $attrs['end_date'] = $endStr;
                $attrs['group_uuid'] = $groupUuid;
                $attrs['description'] = isset($data['description']) && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null;
                $attrs['applies_to'] = $data['applies_to'] ?? 'ALL';
                $attrs['is_half_day'] = $isHalfDay;
                $attrs['day_weight'] = $dayWeight;
                $attrs['lock_schedule'] = $lockSchedule;
                $attrs['is_active'] = true;
            }
            $day = AcademicCalendarDay::query()->create($attrs);
            $counts = $calService->preservedScheduleCounts($dStr, $campusId);
            $preservedOcs += $counts['ocs_slots'];
            $preservedDpr += $counts['dpr_tasks'];
            $created[] = $day->load(['campus:id,code,name', 'createdBy:id,name']);
            $cursor->addDay();
        }

        // Recompute affected active DSP plans so timelines shift immediately (never deletes existing slots!)
        $this->recomputeAffectedDspPlans($campusId);

        $serialized = array_map(fn (AcademicCalendarDay $d): array => $calService->serializeDay($d), $created);
        $preserveNote = ($preservedOcs > 0 || $preservedDpr > 0)
            ? " ({$preservedOcs} OCS slot(s) & {$preservedDpr} DPR task(s) preserved untouched.)"
            : '';

        return response()->json([
            'success' => true,
            'message' => count($created) > 1
                ? "Added {$spanDays} calendar day(s) for '".trim($data['title'])."' & shifted active DSP timelines.{$preserveNote}"
                : "Calendar day '".trim($data['title'])."' saved & active DSP timelines adjusted.{$preserveNote}",
            'data' => $serialized[0] ?? null,
            'items' => $serialized,
            'preserved_ocs_slots' => $preservedOcs,
            'preserved_dpr_tasks' => $preservedDpr,
        ], 201);
    }

    public function updateCalendarDay(Request $request, AcademicCalendarDay $calendarDay): JsonResponse
    {
        $user = $request->user();
        $wingCampusIds = $user->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && ($calendarDay->campus_id === null || ! in_array((int) $calendarDay->campus_id, $wingCampusIds, true))) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Wing Admin cannot edit Global or other wing entries.'], 403);
        }

        $data = $request->validate([
            'calendar_date' => ['sometimes', 'date_format:Y-m-d'],
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'day_type' => ['sometimes', 'string', Rule::in(AcademicCalendarDay::DAY_TYPES)],
            'title' => ['sometimes', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:1000'],
            'applies_to' => ['nullable', 'string', Rule::in(AcademicCalendarDay::APPLIES_TO)],
            'is_half_day' => ['nullable', 'boolean'],
            'lock_schedule' => ['nullable', 'boolean'],
        ]);

        if ($wingCampusIds !== null && array_key_exists('campus_id', $data) && ! in_array((int) ($data['campus_id'] ?? 0), $wingCampusIds, true)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Wing Admin cannot move entries outside their wing(s).'], 403);
        }

        $calService = app(AcademicCalendarService::class);
        $hasExt = $calService->hasExtendedColumns();
        $nextType = $data['day_type'] ?? $calendarDay->day_type;
        $nextHalf = array_key_exists('is_half_day', $data) ? (bool) $data['is_half_day'] : (bool) ($calendarDay->is_half_day ?? false);
        $isHoliday = AcademicCalendarDay::isHolidayType($nextType);

        $update = [
            'calendar_date' => $data['calendar_date'] ?? $calendarDay->calendar_date->toDateString(),
            'day_type' => $nextType,
            'title' => isset($data['title']) ? trim($data['title']) : $calendarDay->title,
        ];
        if (array_key_exists('campus_id', $data)) {
            $update['campus_id'] = $data['campus_id'] !== null ? (int) $data['campus_id'] : null;
        }
        if ($hasExt) {
            if (array_key_exists('description', $data)) {
                $update['description'] = trim((string) ($data['description'] ?? '')) !== '' ? trim((string) $data['description']) : null;
            }
            if (array_key_exists('applies_to', $data)) {
                $update['applies_to'] = $data['applies_to'] ?: 'ALL';
            }
            $update['is_half_day'] = $nextHalf;
            $update['day_weight'] = $isHoliday ? ($nextHalf ? 0.5 : 1.0) : 0.0;
            if (array_key_exists('lock_schedule', $data)) {
                $update['lock_schedule'] = (bool) $data['lock_schedule'];
            }
        }

        $calendarDay->update($update);
        $this->recomputeAffectedDspPlans($calendarDay->campus_id);

        return response()->json([
            'success' => true,
            'message' => 'Calendar day updated (existing schedules preserved).',
            'data' => $calService->serializeDay($calendarDay->fresh(['campus:id,code,name', 'createdBy:id,name'])),
        ]);
    }

    public function archiveCalendarDay(Request $request, AcademicCalendarDay $calendarDay): JsonResponse
    {
        return $this->toggleCalendarDayArchive($request, $calendarDay, false);
    }

    public function restoreCalendarDay(Request $request, AcademicCalendarDay $calendarDay): JsonResponse
    {
        return $this->toggleCalendarDayArchive($request, $calendarDay, true);
    }

    public function loadFixedHolidays(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:2020', 'max:2099'],
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
        ]);

        $wingCampusIds = $user->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && (! isset($data['campus_id']) || ! in_array((int) $data['campus_id'], $wingCampusIds, true))) {
            return response()->json(['success' => false, 'message' => 'Wing Admin can load fixed holidays only for their assigned wing(s).'], 403);
        }
        $targetCampusId = isset($data['campus_id']) ? (int) $data['campus_id'] : null;

        $result = app(AcademicCalendarService::class)->seedFixedHolidays((int) $data['year'], $targetCampusId, $user);
        $this->recomputeAffectedDspPlans($targetCampusId);

        return response()->json([
            'success' => true,
            'message' => "Loaded {$result['created_count']} fixed holiday(s) for {$result['year']} ({$result['skipped_count']} already existed). Existing schedules remain untouched.",
            'data' => $result,
        ], 201);
    }

    public function destroyCalendarDay(Request $request, AcademicCalendarDay $calendarDay): JsonResponse
    {
        // Safe soft-archival instead of hard row deletion per Repository Database Protection Policy.
        return $this->toggleCalendarDayArchive($request, $calendarDay, false);
    }

    private function toggleCalendarDayArchive(Request $request, AcademicCalendarDay $calendarDay, bool $active): JsonResponse
    {
        $user = $request->user();
        $wingCampusIds = $user->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && ($calendarDay->campus_id === null || ! in_array((int) $calendarDay->campus_id, $wingCampusIds, true))) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        $calService = app(AcademicCalendarService::class);
        if ($calService->hasExtendedColumns()) {
            $calendarDay->update([
                'is_active' => $active,
                'archived_at' => $active ? null : now(),
                'archived_by_user_id' => $active ? null : $user->id,
            ]);
        }

        $this->recomputeAffectedDspPlans($calendarDay->campus_id);

        return response()->json([
            'success' => true,
            'message' => $active
                ? 'Calendar day restored & active DSP timelines updated.'
                : 'Calendar day archived safely (history & schedules preserved) & timelines updated.',
            'data' => $calService->serializeDay($calendarDay->fresh(['campus:id,code,name', 'createdBy:id,name'])),
        ]);
    }

    private function recomputeAffectedDspPlans(?int $campusId): void
    {
        $engine = app(DspTrackingEngineService::class);
        DspPlan::query()
            ->where('status', 'ACTIVE')
            ->when(Schema::hasColumn('dsp_plans', 'is_master_plan'), fn ($q) => $q->where('is_master_plan', false))
            ->when($campusId !== null, fn ($q) => $q->where('campus_id', $campusId))
            ->get()
            ->each(fn (DspPlan $p) => $engine->recomputePlanSchedule($p));
    }
}
