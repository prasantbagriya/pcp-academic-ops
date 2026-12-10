<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Batch;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\OcsDivision;
use App\Models\Room;
use App\Support\DateFilter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MetaController extends Controller
{
    public function bootstrap(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing(['faculty', 'campus']);
        if ($user->isSupportOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Support Owner operates isolated from academic schedules.',
            ], 403);
        }
        $canViewDirectoryData = $user->hasPermission(
            'ocs_scheduler',
            'faculty_dpr',
            'reports_all_faculty',
            'notices_dispatch',
            'resolutions_approval',
            'audit_alerts',
            'user_access_management',
            'profile_directory',
        );
        $canViewTopology = $user->hasPermission('ocs_scheduler', 'floor_manager', 'faculty_dpr');
        $wingCampusId = $user->wingRestrictedCampusId();

        $campuses = Campus::query()
            ->where('is_active', true)
            ->when($wingCampusId !== null, fn ($q) => $q->where('id', $wingCampusId))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
        $buildings = $canViewTopology
            ? Building::query()
                ->with('campus')
                ->where('is_active', true)
                ->when($wingCampusId !== null, fn ($q) => $q->where('campus_id', $wingCampusId))
                ->orderBy('sort_order')
                ->get()
            : [];
        $rooms = $canViewTopology
            ? Room::query()
                ->with(['campus', 'building'])
                ->where('is_active', true)
                ->when($wingCampusId !== null, fn ($q) => $q->where('campus_id', $wingCampusId))
                ->orderBy('room_no')
                ->get()
            : [];
        $divisions = $canViewTopology
            ? OcsDivision::query()
                ->with('campus')
                ->where('is_active', true)
                ->when($wingCampusId !== null, fn ($q) => $q->where('campus_id', $wingCampusId))
                ->orderBy('sort_order')
                ->get()
            : [];
        // Batches and Teachers remain centralized across all wings for cross-wing scheduling.
        $batches = $canViewTopology
            ? Batch::query()
                ->with(['campus:id,code', 'ocsDivision:id,code,name'])
                ->where('is_active', true)
                ->orderBy('short_class_label')
                ->orderBy('name')
                ->get()
            : [];
        $faculty = $canViewDirectoryData
            ? Faculty::query()
                ->with(['user:id,is_active', 'homeCampus', 'campusAssignments.campus'])
                ->orderBy('faculty_code')
                ->get()
                ->map(fn (Faculty $f): array => [
                    'id' => $f->id,
                    'emp_code' => $f->emp_code,
                    'faculty_code' => $f->faculty_code,
                    'name' => $f->name,
                    'subject' => $f->subject,
                    'home_campus_id' => $f->home_campus_id,
                    'home_campus_code' => $f->homeCampus?->code,
                    'designation' => $f->designation,
                    'min_daily_duty_minutes' => $f->min_daily_duty_minutes,
                    'monitoring_enabled' => $f->monitoring_enabled,
                    'include_in_low_duty_audit' => $f->include_in_low_duty_audit,
                    'is_hod_excluded' => $f->is_hod_excluded,
                    'is_active' => $f->user === null ? true : (bool) $f->user->is_active,
                    'campuses' => $f->campusAssignments->map(fn ($a): array => [
                        'campus_id' => $a->campus_id,
                        'campus_code' => $a->campus?->code,
                        'division' => $a->division,
                        'is_primary' => $a->is_primary,
                    ])->values()->all(),
                ])
            : [];

        $todayIst = now('Asia/Kolkata')->toDateString();
        $datesQuery = FacultyDprTask::query()
            ->select('schedule_date');
        if (! $user->hasPermission('ocs_scheduler')) {
            DateFilter::lte($datesQuery, 'schedule_date', $todayIst);
        }
        $availableDates = $datesQuery
            ->distinct()
            ->orderByDesc('schedule_date')
            ->limit(30)
            ->pluck('schedule_date')
            ->map(static fn ($d): string => substr((string) $d, 0, 10))
            ->unique()
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'data' => [
                'campuses' => $campuses,
                'buildings' => $buildings,
                'rooms' => $rooms,
                'ocs_divisions' => $divisions,
                'batches' => $batches,
                'faculty' => $faculty,
                'available_dates' => $availableDates,
            ],
        ]);
    }
}
