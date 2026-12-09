<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditTrail;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\OperationalPolicy;
use App\Models\TeacherPunctualityFlag;
use App\Services\DualNotificationService;
use App\Services\PunctualityGovernanceService;
use App\Services\ResolutionWindowService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SettingsAndGovernanceController extends Controller
{
    public function __construct(
        private readonly PunctualityGovernanceService $governanceService,
        private readonly ResolutionWindowService $windowService,
        private readonly DualNotificationService $notificationService,
    ) {}

    public function showSettings(): JsonResponse
    {
        $policy = OperationalPolicy::current()->loadMissing('updatedBy:id,name');

        return response()->json([
            'success' => true,
            'data' => $policy,
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lunch_window_start' => ['required', 'date_format:H:i'],
            'lunch_window_end' => ['required', 'date_format:H:i', 'after:lunch_window_start'],
            'mid_break_max_minutes' => ['required', 'integer', 'min:0', 'max:180'],
            'lunch_break_late_alert_minutes' => ['required', 'integer', 'min:1', 'max:60'],
            'single_class_late_flag_minutes' => ['required', 'integer', 'min:1', 'max:60'],
            'weekly_late_days_threshold' => ['required', 'integer', 'min:1', 'max:7'],
            'weekly_late_total_minutes_threshold' => ['required', 'integer', 'min:1', 'max:300'],
            'weekly_flag_require_both' => ['sometimes', 'boolean'],
            'floor_submission_window_minutes' => ['sometimes', 'integer', 'min:5', 'max:120'],
        ]);

        $policy = OperationalPolicy::current();
        $oldValues = $policy->toArray();

        $policy->forceFill([
            'lunch_window_start' => $data['lunch_window_start'],
            'lunch_window_end' => $data['lunch_window_end'],
            'mid_break_max_minutes' => (int) $data['mid_break_max_minutes'],
            'lunch_break_late_alert_minutes' => (int) $data['lunch_break_late_alert_minutes'],
            'single_class_late_flag_minutes' => (int) $data['single_class_late_flag_minutes'],
            'weekly_late_days_threshold' => (int) $data['weekly_late_days_threshold'],
            'weekly_late_total_minutes_threshold' => (int) $data['weekly_late_total_minutes_threshold'],
            'weekly_flag_require_both' => array_key_exists('weekly_flag_require_both', $data)
                ? filter_var($data['weekly_flag_require_both'], FILTER_VALIDATE_BOOLEAN)
                : $policy->weekly_flag_require_both,
            'floor_submission_window_minutes' => array_key_exists('floor_submission_window_minutes', $data)
                ? (int) $data['floor_submission_window_minutes']
                : ($policy->floor_submission_window_minutes ?? 30),
            'updated_by_user_id' => $request->user()->id,
        ])->save();

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()->id,
            'entity_type' => 'OperationalPolicy',
            'entity_id' => $policy->id,
            'action' => 'UPDATE_OPERATIONAL_POLICY',
            'old_values' => $oldValues,
            'new_values' => $policy->fresh()->toArray(),
            'reason' => 'Super Admin updated operational thresholds',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Policy & threshold settings saved cleanly.',
            'data' => $policy->fresh('updatedBy:id,name'),
        ]);
    }

    public function indexPunctualityFlags(Request $request): JsonResponse
    {
        $latestDate = FacultyDprTask::query()->max('schedule_date');
        $defaultTo = $latestDate ? Carbon::parse((string) $latestDate, 'Asia/Kolkata')->toDateString() : now('Asia/Kolkata')->toDateString();
        $dateTo = (string) ($request->query('date_to') ?: $defaultTo);
        $dateFrom = (string) ($request->query('date_from') ?: Carbon::parse($dateTo, 'Asia/Kolkata')->subDays(6)->toDateString());
        if ($dateFrom > $dateTo) {
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }

        $wingCampusId = $request->user()->wingRestrictedCampusId();
        $facultyId = $request->filled('faculty_id') ? (int) $request->query('faculty_id') : null;
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;

        if ($wingCampusId !== null && $requestedCampusId !== null && $requestedCampusId !== $wingCampusId) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin access is restricted to your assigned wing.',
            ], 403);
        }

        $campusId = $wingCampusId ?? $requestedCampusId;

        $tasks = FacultyDprTask::query()
            ->with(['faculty.homeCampus', 'campus', 'monitoringLog'])
            ->whereDate('schedule_date', '>=', $dateFrom)
            ->whereDate('schedule_date', '<=', $dateTo)
            ->when($facultyId !== null, fn ($q) => $q->where('faculty_id', $facultyId))
            ->when($campusId !== null, fn ($q) => $q->where('campus_id', $campusId))
            ->orderByDesc('schedule_date')
            ->orderBy('start_time')
            ->get();

        $overview = $this->governanceService->evaluateOverviewFlags($tasks, $dateFrom, $dateTo, $facultyId, $campusId);
        $overview['date_from'] = $dateFrom;
        $overview['date_to'] = $dateTo;

        return response()->json([
            'success' => true,
            'data' => $overview,
        ]);
    }

    public function storePunctualityFlag(Request $request): JsonResponse
    {
        $data = $request->validate([
            'faculty_id' => ['required', 'integer', 'exists:faculty,id'],
            'flag_scope' => ['required', 'in:SINGLE_LATE,WEEKLY_LATE,LUNCH_LATE,MANUAL'],
            'flag_date' => ['nullable', 'date_format:Y-m-d'],
            'late_days_count' => ['nullable', 'integer', 'min:0', 'max:7'],
            'late_minutes_total' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'trigger_reason' => ['required', 'string', 'min:3', 'max:255'],
            'notify_teacher' => ['sometimes', 'boolean'],
        ]);

        /** @var Faculty $faculty */
        $faculty = Faculty::query()->with('user.pushSubscriptions')->findOrFail((int) $data['faculty_id']);
        $wingCampusId = $request->user()->wingRestrictedCampusId();
        $flagDate = (string) ($data['flag_date'] ?? now('Asia/Kolkata')->toDateString());
        if ($wingCampusId !== null && (int) $faculty->home_campus_id !== $wingCampusId) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can manage punctuality flags only for faculty in their assigned wing.',
            ], 403);
        }
        $win = $this->windowService->windowForDate($flagDate);

        $flag = TeacherPunctualityFlag::query()->create([
            'faculty_id' => $faculty->id,
            'flag_scope' => $data['flag_scope'],
            'trigger_mode' => 'ACADEMIC_HEAD_FLAGGED',
            'flag_date' => $flagDate,
            'week_start_date' => $win['week_start'],
            'late_days_count' => (int) ($data['late_days_count'] ?? 0),
            'late_minutes_total' => (int) ($data['late_minutes_total'] ?? 0),
            'trigger_reason' => trim((string) $data['trigger_reason']),
            'status' => 'OPEN',
            'flagged_by_user_id' => $request->user()->id,
        ]);

        if (filter_var($data['notify_teacher'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $this->notificationService->notifyChange(
                faculty: $faculty,
                targetUser: $faculty->user,
                scheduleDate: $flagDate,
                eventType: 'ACADEMIC_HEAD_LATE_FLAG',
                eventLabel: 'Punctuality Flag Raised',
                title: "Academic Head Punctuality Flag ({$flagDate})",
                reason: $flag->trigger_reason,
                changes: [
                    ['field' => 'Flag Type', 'old' => 'Clear', 'new' => $flag->flag_scope],
                    ['field' => 'Late Count / Minutes', 'old' => '—', 'new' => "{$flag->late_days_count}d / {$flag->late_minutes_total}m"],
                ],
                actor: $request->user(),
                targetUrl: '/teacher?date='.$flagDate,
            );
        }

        return response()->json([
            'success' => true,
            'message' => "Punctuality flag recorded for {$faculty->faculty_code}.",
            'data' => $flag->load(['faculty.homeCampus', 'flaggedBy:id,name']),
        ], 201);
    }

    public function resolvePunctualityFlag(Request $request, TeacherPunctualityFlag $flag): JsonResponse
    {
        $flag->loadMissing('faculty');
        $wingCampusId = $request->user()->wingRestrictedCampusId();
        if ($wingCampusId !== null && (int) $flag->faculty?->home_campus_id !== $wingCampusId) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can resolve flags only for faculty in their assigned wing.',
            ], 403);
        }

        $data = $request->validate([
            'status' => ['required', 'in:ACKNOWLEDGED,DISMISSED,OPEN'],
            'resolution_note' => ['nullable', 'string', 'max:500'],
        ]);

        $flag->forceFill([
            'status' => $data['status'],
            'resolution_note' => $data['resolution_note'] ?? null,
            'resolved_by_user_id' => $data['status'] === 'OPEN' ? null : $request->user()->id,
            'resolved_at' => $data['status'] === 'OPEN' ? null : now(),
        ])->save();

        return response()->json([
            'success' => true,
            'message' => "Flag updated to {$flag->status}.",
            'data' => $flag->fresh(['faculty.homeCampus', 'flaggedBy:id,name', 'resolvedBy:id,name']),
        ]);
    }
}
