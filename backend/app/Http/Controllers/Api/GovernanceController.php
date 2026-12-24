<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\AcademicCalendarDay;
use App\Models\Building;
use App\Models\Campus;
use App\Models\DspPlan;
use App\Models\Faculty;
use App\Models\FacultyLeave;
use App\Models\FacultyPenaltyEntry;
use App\Models\FacultyPenaltyMonthlyLedger;
use App\Models\FloorCoverageOverride;
use App\Models\OperationalPolicy;
use App\Models\PenaltyRule;
use App\Models\SchedulerComplianceLog;
use App\Models\StaffCoverageOverride;
use App\Models\TeacherNotice;
use App\Models\User;
use App\Services\AcademicCalendarService;
use App\Services\DspService;
use App\Services\DspTrackingEngineService;
use App\Services\DualNotificationService;
use App\Services\LeaveAndCoverageService;
use App\Services\PenaltyLedgerService;
use App\Support\DateFilter;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class GovernanceController extends Controller
{
    public function __construct(
        private readonly DspService $dspService,
        private readonly PenaltyLedgerService $penaltyService,
        private readonly LeaveAndCoverageService $leaveService,
        private readonly DualNotificationService $notificationService,
    ) {}

    // -------------------------------------------------------------------------
    // DSP (Detailed Study Plan)
    // -------------------------------------------------------------------------

    public function indexDsp(Request $request): JsonResponse
    {
        if (! Schema::hasTable('dsp_plans')) {
            return response()->json(['success' => true, 'data' => ['plans' => [], 'adherence' => []]]);
        }

        $user = $request->user();
        $wingCampusId = $user->wingRestrictedCampusId();
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;

        if ($wingCampusId !== null && $requestedCampusId !== null && $requestedCampusId !== $wingCampusId) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin access is restricted to your assigned wing.',
            ], 403);
        }

        $effectiveCampusId = $wingCampusId ?? $requestedCampusId;
        $ownerFacultyId = $request->filled('owner_faculty_id') ? (int) $request->query('owner_faculty_id') : null;
        if ($ownerFacultyId !== null && $ownerFacultyId > 0 && $wingCampusId !== null) {
            $targetFac = Faculty::query()->with('campusAssignments')->find($ownerFacultyId);
            if ($targetFac !== null && ! $targetFac->isVisibleInCampus($wingCampusId)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: this teacher is scoped outside your assigned wing.',
                ], 403);
            }
        }
        $statusFilter = strtoupper(trim((string) $request->query('status', 'ALL')));

        $hasDspApprovalCols = Schema::hasColumn('dsp_plans', 'submitted_by_faculty_id');
        $hasDspPlanCols = Schema::hasColumn('dsp_plans', 'owner_faculty_id');
        $hasDspMasterCols = Schema::hasColumn('dsp_plans', 'is_master_plan');
        $hasDspLecCols = Schema::hasColumn('dsp_lectures', 'planned_sessions');
        $hasLecTopicProgCol = Schema::hasColumn('dsp_lectures', 'topic_progress_json');
        $hasSessTable = Schema::hasTable('dsp_lecture_sessions');
        $hasSessCoveredCol = $hasSessTable && Schema::hasColumn('dsp_lecture_sessions', 'covered_topic_paths_json');
        $plans = DspPlan::query()
            ->with([
                'campus:id,code,name',
                'uploadedBy:id,name',
                'lectures',
                ...($hasSessTable ? ['sessions.taughtByFaculty:id,faculty_code,name'] : []),
                ...($hasDspMasterCols ? ['masterPlan:id,title,class_label,subject'] : []),
                ...($hasDspPlanCols ? ['ownerFaculty:id,faculty_code,name'] : []),
                ...($hasDspApprovalCols ? ['submittedByFaculty:id,faculty_code,name', 'approvedBy:id,name'] : []),
            ])
            ->when($effectiveCampusId !== null && $effectiveCampusId > 0, fn ($q) => $q->where('campus_id', $effectiveCampusId))
            ->when($ownerFacultyId !== null && $ownerFacultyId > 0 && $hasDspPlanCols, fn ($q) => $q->where('owner_faculty_id', $ownerFacultyId))
            ->when(in_array($statusFilter, ['ACTIVE', 'ARCHIVED', 'PENDING_APPROVAL'], true), fn ($q) => $q->where('status', $statusFilter))
            ->orderByRaw("CASE status WHEN 'PENDING_APPROVAL' THEN 0 WHEN 'ACTIVE' THEN 1 ELSE 2 END")
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        $serializePlan = static function (DspPlan $p) use ($hasDspPlanCols, $hasDspMasterCols, $hasDspLecCols, $hasDspApprovalCols, $hasLecTopicProgCol, $hasSessCoveredCol, $hasSessTable): array {
            $sessByLec = $p->relationLoaded('sessions') ? $p->sessions->groupBy('dsp_lecture_id') : collect();
            $totalLecCount = max(1, $p->lectures->count());
            $overallPct = $hasDspLecCols && $p->lectures->isNotEmpty()
                ? (int) round($p->lectures->sum(static fn ($l): int => (int) ($l->completion_pct ?? 0)) / $totalLecCount)
                : 0;
            $runningLecCount = $hasDspLecCols
                ? $p->lectures->filter(static fn ($l): bool => (string) ($l->status ?: 'PENDING') !== 'COMPLETED' && ((string) ($l->status ?: '') === 'IN_PROGRESS' || (int) ($l->completion_pct ?? 0) > 0))->count()
                : 0;

            $planDefaultMins = ($hasDspPlanCols && (int) ($p->default_minutes_per_lecture ?? 0) > 0)
                ? (int) $p->default_minutes_per_lecture
                : DspTrackingEngineService::defaultPeriodMinutesForCampus($p->campus_id ? (int) $p->campus_id : null);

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

            return [
                'id' => $p->id,
                'campus_id' => $p->campus_id,
                'campus_code' => $p->campus?->code,
                'campus_name' => $p->campus?->name,
                'batch_id' => $p->batch_id,
                'batch_display' => $p->batch_display,
                'class_label' => $hasDspMasterCols ? $p->class_label : null,
                'is_master_plan' => $hasDspMasterCols ? (bool) $p->is_master_plan : false,
                'master_plan_id' => $hasDspMasterCols ? $p->master_plan_id : null,
                'master_plan_title' => ($hasDspMasterCols && $p->relationLoaded('masterPlan')) ? $p->masterPlan?->title : null,
                'subject' => $p->subject,
                'title' => $p->title,
                'owner_faculty_id' => $hasDspPlanCols ? $p->owner_faculty_id : null,
                'owner_faculty_code' => $hasDspPlanCols ? $p->ownerFaculty?->faculty_code : null,
                'owner_faculty_name' => $hasDspPlanCols ? $p->ownerFaculty?->name : null,
                'teachers_taught' => array_values($teacherCounts),
                'default_minutes_per_lecture' => $planDefaultMins,
                'start_date' => $p->start_date->toDateString(),
                'target_end_date' => $hasDspPlanCols ? $p->target_end_date?->toDateString() : null,
                'forecast_end_date' => $hasDspPlanCols ? $p->forecast_end_date?->toDateString() : null,
                'total_lectures' => $p->total_lectures,
                'total_planned_days' => $p->total_planned_days,
                'completed_lectures' => $hasDspLecCols ? $p->lectures->where('status', 'COMPLETED')->count() : 0,
                'running_lectures' => $runningLecCount,
                'all_lectures_completed' => $hasDspLecCols && $p->lectures->isNotEmpty() && $p->lectures->where('status', 'COMPLETED')->count() === $p->lectures->count(),
                'overall_completion_pct' => $overallPct,
                'planned_minutes' => $hasDspLecCols ? (int) $p->lectures->sum('planned_minutes') : ((int) $p->total_planned_days * $planDefaultMins),
                'actual_minutes' => $hasDspLecCols ? (int) $p->lectures->sum('actual_minutes_spent') : 0,
                'flagged_lectures' => $hasDspLecCols ? $p->lectures->filter(static fn ($l): bool => ((int) $l->actual_minutes_spent > (int) $l->planned_minutes && (int) $l->planned_minutes > 0) || (int) $l->delay_days > 0)->count() : 0,
                'status' => $p->status,
                'uploaded_by_name' => $p->uploadedBy?->name,
                'submitted_by_faculty_code' => $hasDspApprovalCols ? $p->submittedByFaculty?->faculty_code : null,
                'submitted_by_faculty_name' => $hasDspApprovalCols ? $p->submittedByFaculty?->name : null,
                'approved_by_name' => $hasDspApprovalCols ? $p->approvedBy?->name : null,
                'approved_at' => $hasDspApprovalCols ? $p->approved_at?->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').($p->approved_at ? ' IST' : '') : null,
                'approval_note' => $hasDspApprovalCols ? $p->approval_note : null,
                'lectures' => $p->lectures->map(static function ($l) use ($hasDspLecCols, $hasLecTopicProgCol, $hasSessCoveredCol, $sessByLec, $planDefaultMins): array {
                    $lecSess = $sessByLec->get($l->id, collect());
                    $coveredPaths = [];
                    $lecPrefix = "L{$l->id}::";
                    if ($hasSessCoveredCol) {
                        foreach ($lecSess as $ls) {
                            if ((bool) $ls->mismatch_flag && $ls->dpr_status_snapshot !== 'HELD') {
                                continue;
                            }
                            $rawCovered = is_array($ls->covered_topic_paths_json ?? null) ? $ls->covered_topic_paths_json : [];
                            foreach ($rawCovered as $cp) {
                                $trimmed = trim((string) $cp);
                                if ($trimmed !== '') {
                                    $coveredPaths[] = str_starts_with($trimmed, $lecPrefix) ? substr($trimmed, strlen($lecPrefix)) : $trimmed;
                                }
                            }
                        }
                    }
                    $status = $hasDspLecCols ? (string) ($l->status ?: 'PENDING') : 'PENDING';
                    $latestRem = $lecSess->sortByDesc('id')->first(static fn ($ls): bool => trim((string) ($ls->remaining_subtopic ?? '')) !== '');
                    $remainingSub = $status === 'COMPLETED'
                        ? null
                        : ($latestRem?->remaining_subtopic ?: ($hasDspLecCols ? ($l->delay_note ?: null) : null));

                    $lecPlannedMins = $hasDspLecCols ? (int) ($l->planned_minutes ?: $planDefaultMins) : $planDefaultMins;

                    return [
                        'id' => $l->id,
                        'lecture_no' => $l->lecture_no,
                        'week_no' => $hasDspLecCols ? (int) ($l->week_no ?: 1) : 1,
                        'lecture_name' => $l->lecture_name ?? null,
                        'topic_name' => $l->topic_name,
                        'subtopic' => $l->subtopic,
                        'topics' => is_array($l->topics_json ?? null) ? $l->topics_json : [],
                        'topic_progress' => $hasLecTopicProgCol && is_array($l->topic_progress_json ?? null) ? $l->topic_progress_json : [],
                        'covered_topic_paths' => array_values(array_unique($coveredPaths)),
                        'session_history' => DspTrackingEngineService::buildSessionHistory($lecSess, null, $lecPlannedMins),
                        'remaining_subtopic' => $remainingSub,
                        'topic_planned_days' => $l->topic_planned_days,
                        'planned_sessions' => $hasDspLecCols ? max(1, (int) ($l->planned_sessions ?: $l->topic_planned_days ?: 1)) : max(1, (int) ($l->topic_planned_days ?: 1)),
                        'planned_minutes' => $lecPlannedMins,
                        'actual_sessions_count' => $hasDspLecCols ? (int) ($l->actual_sessions_count ?? 0) : 0,
                        'actual_minutes_spent' => $hasDspLecCols ? (int) ($l->actual_minutes_spent ?? 0) : 0,
                        'completion_pct' => $hasDspLecCols ? (int) ($l->completion_pct ?? 0) : 0,
                        'delay_days' => $hasDspLecCols ? (int) ($l->delay_days ?? 0) : 0,
                        'status' => $status,
                        'planned_day_index' => $l->planned_day_index,
                        'planned_start_date' => $hasDspLecCols ? $l->planned_start_date?->toDateString() : $l->planned_date?->toDateString(),
                        'planned_end_date' => $hasDspLecCols ? $l->planned_end_date?->toDateString() : $l->planned_date?->toDateString(),
                        'planned_date' => $l->planned_date?->toDateString(),
                        'actual_start_date' => $hasDspLecCols ? $l->actual_start_date?->toDateString() : null,
                        'actual_end_date' => $hasDspLecCols ? $l->actual_end_date?->toDateString() : null,
                    ];
                })->values()->all(),
            ];
        };

        $masterPlansRaw = $hasDspMasterCols
            ? $plans->filter(static fn (DspPlan $p): bool => (bool) $p->is_master_plan)->values()
            : collect();
        $executionPlansRaw = $hasDspMasterCols
            ? $plans->reject(static fn (DspPlan $p): bool => (bool) $p->is_master_plan)->values()
            : $plans;

        $linkedCountsByMaster = [];
        $teacherSetsByMaster = [];
        if ($hasDspMasterCols) {
            foreach ($executionPlansRaw as $ep) {
                if ($ep->master_plan_id === null || $ep->status !== 'ACTIVE') {
                    continue;
                }
                $mid = (int) $ep->master_plan_id;
                $linkedCountsByMaster[$mid] = ($linkedCountsByMaster[$mid] ?? 0) + 1;
                if ($ep->owner_faculty_id) {
                    $teacherSetsByMaster[$mid][(int) $ep->owner_faculty_id] = true;
                }
                if ($hasSessTable && $ep->relationLoaded('sessions')) {
                    foreach ($ep->sessions as $s) {
                        if ($s->taught_by_faculty_id) {
                            $teacherSetsByMaster[$mid][(int) $s->taught_by_faculty_id] = true;
                        }
                    }
                }
            }
        }

        $masterPlans = $masterPlansRaw->map(static function (DspPlan $m) use ($serializePlan, $linkedCountsByMaster, $teacherSetsByMaster): array {
            $base = $serializePlan($m);
            $base['linked_batches_count'] = $linkedCountsByMaster[$m->id] ?? 0;
            $base['distinct_teachers_count'] = count($teacherSetsByMaster[$m->id] ?? []);

            return $base;
        })->values()->all();

        $executionPlans = $executionPlansRaw->map($serializePlan)->values()->all();
        $adherence = $this->dspService->buildAdherenceOverview($effectiveCampusId)->values()->all();
        $subjectComparison = app(DspTrackingEngineService::class)->buildMasterSubjectComparisonReport($effectiveCampusId);

        $subjectOptions = $this->collectDspSubjectOptions($effectiveCampusId);
        $classLabelOptions = $this->collectDspClassLabelOptions($effectiveCampusId);

        return response()->json([
            'success' => true,
            'data' => [
                'master_plans' => $masterPlans,
                'plans' => $executionPlans,
                'adherence' => $adherence,
                'subject_comparison' => $subjectComparison,
                'subject_options' => $subjectOptions,
                'class_label_options' => $classLabelOptions,
            ],
        ]);
    }

    public function dspSubjectComparison(Request $request): JsonResponse
    {
        $user = $request->user();
        $wingCampusId = $user->wingRestrictedCampusId();
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;
        if ($wingCampusId !== null && $requestedCampusId !== null && $requestedCampusId !== $wingCampusId) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Wing restriction active.'], 403);
        }

        $report = app(DspTrackingEngineService::class)->buildMasterSubjectComparisonReport(
            campusId: $wingCampusId ?? $requestedCampusId,
            subject: $request->filled('subject') ? trim((string) $request->query('subject')) : null,
            classLabel: $request->filled('class_label') ? trim((string) $request->query('class_label')) : null,
        );

        return response()->json(['success' => true, 'data' => $report]);
    }

    /**
     * @return list<string>
     */
    private function collectDspSubjectOptions(?int $campusId): array
    {
        $set = [];
        $push = static function (?string $raw) use (&$set): void {
            $trimmed = trim((string) $raw);
            if ($trimmed === '') {
                return;
            }
            $key = strtolower($trimmed);
            if (! isset($set[$key])) {
                $set[$key] = $trimmed;
            }
        };

        foreach (['Physics', 'Chemistry', 'Mathematics', 'Biology', 'Botany', 'Zoology', 'English', 'Hindi', 'Mental Ability'] as $preset) {
            $push($preset);
        }
        if (Schema::hasTable('faculty')) {
            Faculty::query()
                ->excludeAdminAccounts()
                ->whereNotNull('subject')
                ->where(static function ($q): void {
                    $q->whereNull('user_id')
                        ->orWhereHas('user', static fn ($uq) => $uq->where('is_active', true));
                })
                ->when($campusId !== null && $campusId > 0, fn ($q) => $q->where('home_campus_id', $campusId))
                ->distinct()
                ->pluck('subject')
                ->each(static fn ($s) => $push($s));
        }
        if (Schema::hasTable('dsp_plans')) {
            DspPlan::query()
                ->when($campusId !== null && $campusId > 0, fn ($q) => $q->where('campus_id', $campusId))
                ->distinct()
                ->pluck('subject')
                ->each(static fn ($s) => $push($s));
        }
        if (Schema::hasTable('ocs_slots')) {
            \App\Models\OcsSlot::query()
                ->when($campusId !== null && $campusId > 0, fn ($q) => $q->where('campus_id', $campusId))
                ->whereNotNull('subject')
                ->distinct()
                ->limit(100)
                ->pluck('subject')
                ->each(static fn ($s) => $push($s));
        }

        $values = array_values($set);
        sort($values, SORT_NATURAL | SORT_FLAG_CASE);

        return $values;
    }

    /**
     * @return list<string>
     */
    private function collectDspClassLabelOptions(?int $campusId): array
    {
        $set = [];
        $push = static function (?string $raw) use (&$set): void {
            $trimmed = trim((string) $raw);
            if ($trimmed === '') {
                return;
            }
            $key = strtolower($trimmed);
            if (! isset($set[$key])) {
                $set[$key] = $trimmed;
            }
        };

        foreach (['11th NEET', '12th NEET', '11th JEE', '12th JEE', 'Target', 'Foundation'] as $preset) {
            $push($preset);
        }
        if (Schema::hasTable('batches')) {
            \App\Models\Batch::query()
                ->where('is_active', true)
                ->when($campusId !== null && $campusId > 0, fn ($q) => $q->where('campus_id', $campusId))
                ->whereNotNull('short_class_label')
                ->distinct()
                ->pluck('short_class_label')
                ->each(static fn ($s) => $push($s));
        }
        if (Schema::hasTable('dsp_plans') && Schema::hasColumn('dsp_plans', 'class_label')) {
            DspPlan::query()
                ->when($campusId !== null && $campusId > 0, fn ($q) => $q->where('campus_id', $campusId))
                ->whereNotNull('class_label')
                ->distinct()
                ->pluck('class_label')
                ->each(static fn ($s) => $push($s));
        }

        $values = array_values($set);
        sort($values, SORT_NATURAL | SORT_FLAG_CASE);

        return $values;
    }

    public function storeDsp(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'campus_id' => ['required', 'integer', 'exists:campuses,id'],
            'batch_id' => ['nullable', 'integer', 'exists:batches,id'],
            'batch_display' => ['nullable', 'string', 'max:120'],
            'class_label' => ['nullable', 'string', 'max:64'],
            'is_master_plan' => ['sometimes', 'boolean'],
            'master_plan_id' => ['nullable', 'integer', 'exists:dsp_plans,id'],
            'subject' => ['required', 'string', 'max:80'],
            'title' => ['required', 'string', 'max:160'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'target_end_date' => ['nullable', 'date_format:Y-m-d'],
            'default_minutes_per_lecture' => ['nullable', 'integer', 'min:20', 'max:240'],
            'owner_faculty_id' => ['nullable', 'integer', 'exists:faculty,id'],
            'raw_text' => ['nullable', 'string', 'max:50000'],
            'lectures' => ['nullable', 'array'],
            'lectures.*.lecture_no' => ['required_with:lectures', 'integer', 'min:1', 'max:2000'],
            'lectures.*.week_no' => ['nullable', 'integer', 'min:1', 'max:104'],
            'lectures.*.lecture_name' => ['nullable', 'string', 'max:180'],
            'lectures.*.topic_name' => ['nullable', 'string', 'max:160'],
            'lectures.*.subtopic' => ['nullable', 'string', 'max:255'],
            'lectures.*.topics' => ['nullable', 'array', 'max:50'],
            'lectures.*.topics.*.topic' => ['nullable', 'string', 'max:160'],
            'lectures.*.topics.*.subtopics' => ['nullable', 'array', 'max:50'],
            'lectures.*.topics.*.subtopics.*' => ['nullable', 'string', 'max:160'],
            'lectures.*.topics.*.children' => ['nullable', 'array', 'max:50'],
            'lectures.*.topic_planned_days' => ['nullable', 'integer', 'min:1', 'max:30'],
            'lectures.*.planned_sessions' => ['nullable', 'integer', 'min:1', 'max:30'],
            'lectures.*.planned_minutes' => ['nullable', 'integer', 'min:20', 'max:600'],
        ]);

        $wingCampusId = $user->wingRestrictedCampusId();
        if ($wingCampusId !== null && (int) $data['campus_id'] !== $wingCampusId) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can create DSP plans only for their assigned wing.',
            ], 403);
        }

        $isMasterPlan = (bool) ($data['is_master_plan'] ?? false);
        $classLabel = isset($data['class_label']) && trim((string) $data['class_label']) !== ''
            ? trim((string) $data['class_label'])
            : null;
        $batchDisplay = trim((string) ($data['batch_display'] ?? ''));

        if ($isMasterPlan) {
            if ($batchDisplay === '') {
                $batchDisplay = substr(trim(($classLabel ? "{$classLabel} · " : '').trim($data['subject']).' (Master)'), 0, 120);
            }
            if (Schema::hasColumn('dsp_plans', 'is_master_plan')) {
                $dupMaster = DspPlan::query()
                    ->where('campus_id', (int) $data['campus_id'])
                    ->where('is_master_plan', true)
                    ->where('status', 'ACTIVE')
                    ->whereRaw('LOWER(subject) = ?', [strtolower(trim($data['subject']))])
                    ->whereRaw("LOWER(COALESCE(class_label, '')) = ?", [strtolower((string) ($classLabel ?? ''))])
                    ->first();
                if ($dupMaster !== null) {
                    $labelDesc = $classLabel ? "{$classLabel} {$data['subject']}" : $data['subject'];

                    return response()->json([
                        'success' => false,
                        'message' => "An active Master Lecture Plan for {$labelDesc} already exists ('{$dupMaster->title}', #{$dupMaster->id}). Add lectures or assign batches to that Master Plan instead.",
                    ], 422);
                }
            }
        } elseif ($batchDisplay === '') {
            return response()->json([
                'success' => false,
                'message' => 'Batch name is required for a Batch Execution Plan.',
            ], 422);
        }

        if ($wingCampusId !== null && ! empty($data['owner_faculty_id'])) {
            $ownerFaculty = Faculty::query()->with('campusAssignments')->find((int) $data['owner_faculty_id']);
            if ($ownerFaculty === null) {
                return response()->json(['success' => false, 'message' => 'Assigned teacher not found.'], 422);
            }
            $visibleInWing = (int) $ownerFaculty->home_campus_id === $wingCampusId
                || ($ownerFaculty->visibility_mode ?? 'WING_SCOPED') === 'GLOBAL'
                || $ownerFaculty->campusAssignments->contains(static fn ($a): bool => (int) $a->campus_id === $wingCampusId);
            if (! $visibleInWing) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Admin can assign only teachers belonging to or shared with their assigned wing.',
                ], 403);
            }
        }

        $lectures = ! empty($data['lectures'])
            ? $data['lectures']
            : $this->dspService->parseLines((string) ($data['raw_text'] ?? ''));

        $masterPlanId = (! $isMasterPlan && isset($data['master_plan_id']) && (int) $data['master_plan_id'] > 0)
            ? (int) $data['master_plan_id']
            : null;
        if ($masterPlanId !== null && $lectures === []) {
            $masterPlan = DspPlan::query()->with('lectures')->find($masterPlanId);
            if ($masterPlan === null || ! ($masterPlan->is_master_plan ?? false) || (int) $masterPlan->campus_id !== (int) $data['campus_id']) {
                return response()->json(['success' => false, 'message' => 'Selected Master Lecture Plan does not belong to this wing.'], 422);
            }
            try {
                $plan = $this->dspService->assignMasterPlanToBatch(
                    masterPlan: $masterPlan,
                    batchId: isset($data['batch_id']) ? (int) $data['batch_id'] : null,
                    batchDisplay: $batchDisplay,
                    ownerFacultyId: isset($data['owner_faculty_id']) ? (int) $data['owner_faculty_id'] : null,
                    startDate: $data['start_date'],
                    actorUserId: $user->id,
                    defaultMinutesPerLecture: isset($data['default_minutes_per_lecture']) ? (int) $data['default_minutes_per_lecture'] : null,
                    targetEndDate: $data['target_end_date'] ?? null,
                    classLabel: $classLabel,
                );
            } catch (\InvalidArgumentException $e) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }

            return response()->json([
                'success' => true,
                'message' => "Assigned Master Plan '{$masterPlan->title}' to {$plan->batch_display} with {$plan->total_lectures} lecture(s).",
                'data' => $plan->load(['campus:id,code,name', 'lectures']),
            ], 201);
        }

        if ($lectures === []) {
            return response()->json([
                'success' => false,
                'message' => 'Provide at least one valid lecture line (`1 | Topic | Subtopic | 1`) or structured lecture row.',
            ], 422);
        }

        $resolvedBatchId = (! $isMasterPlan && isset($data['batch_id']) && (int) $data['batch_id'] > 0) ? (int) $data['batch_id'] : null;
        if (! $isMasterPlan && $resolvedBatchId === null) {
            $normTarget = DspTrackingEngineService::normalizeBatchKey($batchDisplay);
            if ($normTarget !== '') {
                $matchedBatch = \App\Models\Batch::query()
                    ->where('campus_id', (int) $data['campus_id'])
                    ->where('is_active', true)
                    ->get(['id', 'name'])
                    ->first(static fn ($b): bool => DspTrackingEngineService::normalizeBatchKey($b->name) === $normTarget);
                $resolvedBatchId = $matchedBatch?->id;
            }
        }

        $plan = $this->dspService->createPlan(
            campusId: (int) $data['campus_id'],
            batchId: $resolvedBatchId,
            batchDisplay: $batchDisplay,
            subject: $data['subject'],
            title: $data['title'],
            startDate: $data['start_date'],
            lectures: $lectures,
            actorUserId: $user->id,
            status: 'ACTIVE',
            submittedByFacultyId: null,
            ownerFacultyId: $isMasterPlan ? null : (isset($data['owner_faculty_id']) ? (int) $data['owner_faculty_id'] : null),
            defaultMinutesPerLecture: isset($data['default_minutes_per_lecture']) ? (int) $data['default_minutes_per_lecture'] : null,
            targetEndDate: $data['target_end_date'] ?? null,
            classLabel: $classLabel,
            isMasterPlan: $isMasterPlan,
            masterPlanId: $masterPlanId,
        );

        return response()->json([
            'success' => true,
            'message' => $isMasterPlan
                ? "Master Lecture Plan created for ".($classLabel ? "{$classLabel} · " : '')."{$plan->subject} ({$plan->total_lectures} lecture(s)). Now assign batches & teachers."
                : "DSP plan created with {$plan->total_lectures} lecture(s).",
            'data' => $plan->load(['campus:id,code,name', 'lectures']),
        ], 201);
    }

    public function assignMasterDspToBatch(Request $request, DspPlan $plan): JsonResponse
    {
        $user = $request->user();
        $wingCampusId = $user->wingRestrictedCampusId();
        if ($wingCampusId !== null && (int) $plan->campus_id !== $wingCampusId) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Wing Admin can assign plans only inside their assigned wing.'], 403);
        }
        if (! Schema::hasColumn('dsp_plans', 'is_master_plan') || ! $plan->is_master_plan) {
            return response()->json(['success' => false, 'message' => 'Only a Subject + Class Master Lecture Plan can be assigned to batches.'], 422);
        }

        $data = $request->validate([
            'assignments' => ['nullable', 'array', 'min:1', 'max:30'],
            'assignments.*.batch_id' => ['nullable', 'integer', 'exists:batches,id'],
            'assignments.*.batch_display' => ['required_with:assignments', 'string', 'max:120'],
            'assignments.*.owner_faculty_id' => ['nullable', 'integer', 'exists:faculty,id'],
            'assignments.*.start_date' => ['required_with:assignments', 'date_format:Y-m-d'],
            'assignments.*.target_end_date' => ['nullable', 'date_format:Y-m-d'],
            'assignments.*.default_minutes_per_lecture' => ['nullable', 'integer', 'min:20', 'max:240'],
            'assignments.*.class_label' => ['nullable', 'string', 'max:64'],
            'batch_id' => ['nullable', 'integer', 'exists:batches,id'],
            'batch_display' => ['nullable', 'string', 'max:120'],
            'owner_faculty_id' => ['nullable', 'integer', 'exists:faculty,id'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'target_end_date' => ['nullable', 'date_format:Y-m-d'],
            'default_minutes_per_lecture' => ['nullable', 'integer', 'min:20', 'max:240'],
            'class_label' => ['nullable', 'string', 'max:64'],
        ]);

        $items = ! empty($data['assignments'])
            ? $data['assignments']
            : [[
                'batch_id' => $data['batch_id'] ?? null,
                'batch_display' => trim((string) ($data['batch_display'] ?? '')),
                'owner_faculty_id' => $data['owner_faculty_id'] ?? null,
                'start_date' => (string) ($data['start_date'] ?? now('Asia/Kolkata')->toDateString()),
                'target_end_date' => $data['target_end_date'] ?? null,
                'default_minutes_per_lecture' => $data['default_minutes_per_lecture'] ?? null,
                'class_label' => $data['class_label'] ?? null,
            ]];

        $created = [];
        $errors = [];
        foreach ($items as $item) {
            $bName = trim((string) ($item['batch_display'] ?? ''));
            if ($bName === '') {
                $errors[] = 'Batch name is required.';
                continue;
            }
            $ownerFid = isset($item['owner_faculty_id']) && (int) $item['owner_faculty_id'] > 0 ? (int) $item['owner_faculty_id'] : null;
            if ($wingCampusId !== null && $ownerFid !== null) {
                $fac = Faculty::query()->with('campusAssignments')->find($ownerFid);
                if ($fac === null || ! $fac->isVisibleInCampus($wingCampusId)) {
                    $errors[] = "Teacher #{$ownerFid} is outside your assigned wing.";
                    continue;
                }
            }
            try {
                $created[] = $this->dspService->assignMasterPlanToBatch(
                    masterPlan: $plan,
                    batchId: isset($item['batch_id']) ? (int) $item['batch_id'] : null,
                    batchDisplay: $bName,
                    ownerFacultyId: $ownerFid,
                    startDate: (string) $item['start_date'],
                    actorUserId: $user->id,
                    defaultMinutesPerLecture: isset($item['default_minutes_per_lecture']) ? (int) $item['default_minutes_per_lecture'] : null,
                    targetEndDate: $item['target_end_date'] ?? null,
                    classLabel: $item['class_label'] ?? null,
                );
            } catch (\InvalidArgumentException $e) {
                $errors[] = $e->getMessage();
            }
        }

        if ($created === []) {
            return response()->json([
                'success' => false,
                'message' => implode(' ', $errors) ?: 'No batch plans were assigned.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => count($created).' batch plan(s) assigned from Master Plan'.($errors !== [] ? ' ('.implode(' ', $errors).')' : '.'),
            'data' => array_map(static fn (DspPlan $p) => $p->load(['campus:id,code,name', 'ownerFaculty:id,faculty_code,name']), $created),
            'warnings' => $errors,
        ], 201);
    }

    public function syncMasterDspToLinked(Request $request, DspPlan $plan): JsonResponse
    {
        $wingCampusId = $request->user()->wingRestrictedCampusId();
        if ($wingCampusId !== null && (int) $plan->campus_id !== $wingCampusId) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }
        if (! Schema::hasColumn('dsp_plans', 'is_master_plan') || ! $plan->is_master_plan) {
            return response()->json(['success' => false, 'message' => 'Only a Master Lecture Plan can sync to linked batches.'], 422);
        }

        $added = $this->dspService->syncMasterPlanToLinkedBatches($plan);

        return response()->json([
            'success' => true,
            'message' => $added > 0
                ? "Synced {$added} new lecture(s) to linked active batch plans (existing teacher progress preserved)."
                : 'All linked batch plans are already up to date with this Master Plan.',
            'data' => ['added_lectures_count' => $added],
        ]);
    }

    public function appendDspLecture(Request $request, DspPlan $plan): JsonResponse
    {
        $wingCampusId = $request->user()->wingRestrictedCampusId();
        if ($wingCampusId !== null && (int) $plan->campus_id !== $wingCampusId) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        $data = $request->validate([
            'lecture_no' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'week_no' => ['nullable', 'integer', 'min:1', 'max:104'],
            'lecture_name' => ['nullable', 'string', 'max:180'],
            'topic_name' => ['required', 'string', 'max:160'],
            'subtopic' => ['nullable', 'string', 'max:255'],
            'topic_planned_days' => ['nullable', 'integer', 'min:1', 'max:30'],
            'planned_sessions' => ['nullable', 'integer', 'min:1', 'max:30'],
            'planned_minutes' => ['nullable', 'integer', 'min:20', 'max:600'],
            'topics' => ['nullable', 'array', 'max:50'],
            'auto_sync_linked' => ['sometimes', 'boolean'],
        ]);

        try {
            $result = $this->dspService->appendLectureToPlan(
                plan: $plan,
                lec: $data,
                autoSyncLinked: (bool) ($data['auto_sync_linked'] ?? true),
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $syncNote = $result['synced_count'] > 0 ? " & synced to {$result['synced_count']} linked lecture row(s)" : '';

        return response()->json([
            'success' => true,
            'message' => "Added Lecture #{$result['lecture']->lecture_no} to '{$plan->title}'{$syncNote}.",
            'data' => $result,
        ], 201);
    }

    public function approveDsp(Request $request, DspPlan $plan): JsonResponse
    {
        $user = $request->user();
        $wingCampusId = $user->wingRestrictedCampusId();
        if ($wingCampusId !== null && (int) $plan->campus_id !== $wingCampusId) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can approve DSP plans only for their assigned wing.',
            ], 403);
        }

        $data = $request->validate([
            'approval_note' => ['nullable', 'string', 'max:255'],
        ]);

        $updates = ['status' => 'ACTIVE'];
        if (Schema::hasColumn('dsp_plans', 'approved_by_user_id')) {
            $updates['approved_by_user_id'] = $user->id;
            $updates['approved_at'] = now();
            $updates['approval_note'] = isset($data['approval_note']) ? trim((string) $data['approval_note']) : null;
        }
        $plan->update($updates);

        if (Schema::hasColumn('dsp_plans', 'submitted_by_faculty_id') && $plan->submitted_by_faculty_id) {
            $subFac = Faculty::query()->with('user')->find($plan->submitted_by_faculty_id);
            if ($subFac !== null) {
                $this->notificationService->notifyChange(
                    faculty: $subFac,
                    targetUser: $subFac->user,
                    scheduleDate: $plan->start_date->toDateString(),
                    eventType: 'DSP_PLAN_APPROVED',
                    eventLabel: 'DSP Approved',
                    title: "Lecture Plan Approved: {$plan->batch_display} · {$plan->subject}",
                    reason: $plan->approval_note ?: "Your submitted DSP '{$plan->title}' is now ACTIVE.",
                    changes: [
                        ['field' => 'Status', 'old' => 'PENDING_APPROVAL', 'new' => 'ACTIVE'],
                        ['field' => 'Lectures', 'old' => '—', 'new' => "{$plan->total_lectures} lectures"],
                    ],
                    actor: $user,
                    targetUrl: '/teacher',
                );
            }
        }

        return response()->json([
            'success' => true,
            'message' => "DSP plan '{$plan->title}' approved & activated.",
            'data' => $plan->fresh(['campus:id,code,name', 'lectures']),
        ]);
    }

    public function sendMonthlyToCa(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! PenaltyLedgerService::canManagePenalties($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Academic Head or Super Admin can send monthly CL statements to CA.',
            ], 403);
        }

        $data = $request->validate([
            'billing_month' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'dispatch_notices' => ['sometimes', 'boolean'],
            'custom_ah_note' => ['nullable', 'string', 'max:500'],
        ]);

        $wingCampusId = $user->wingRestrictedCampusId();
        $campusId = $wingCampusId ?? (isset($data['campus_id']) ? (int) $data['campus_id'] : null);

        $result = $this->penaltyService->dispatchMonthToCa(
            billingMonth: $data['billing_month'],
            actor: $user,
            campusId: $campusId,
            dispatchNotices: (bool) ($data['dispatch_notices'] ?? true),
            customAhNote: $data['custom_ah_note'] ?? null,
        );

        return response()->json([
            'success' => true,
            'message' => "Sent {$result['dispatched_count']} CL deduction statement(s) & {$result['notices_count']} official notice(s) for {$result['billing_month']} to CA / Accounts ({$result['ca_users_notified']} CA user(s) notified).",
            'data' => $result,
        ]);
    }

    public function archiveDsp(Request $request, DspPlan $plan): JsonResponse
    {
        $wingCampusId = $request->user()->wingRestrictedCampusId();
        if ($wingCampusId !== null && (int) $plan->campus_id !== $wingCampusId) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can archive DSP plans only for their assigned wing.',
            ], 403);
        }

        $plan->update(['status' => 'ARCHIVED']);

        return response()->json([
            'success' => true,
            'message' => 'DSP plan archived safely (historical logs preserved).',
            'data' => $plan->fresh(),
        ]);
    }

    public function dspSchedulePreview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'campus_id' => ['required', 'integer', 'exists:campuses,id'],
            'faculty_id' => ['nullable', 'integer', 'exists:faculty,id'],
            'batch_display' => ['nullable', 'string', 'max:120'],
            'subject' => ['nullable', 'string', 'max:80'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $wingCampusId = $request->user()->wingRestrictedCampusId();
        if ($wingCampusId !== null && (int) $data['campus_id'] !== $wingCampusId) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Wing restriction active.'], 403);
        }

        return response()->json([
            'success' => true,
            'data' => app(\App\Services\DspTrackingEngineService::class)->previewWeeklyOcsSchedule(
                campusId: (int) $data['campus_id'],
                facultyId: isset($data['faculty_id']) ? (int) $data['faculty_id'] : null,
                batchDisplay: $data['batch_display'] ?? null,
                subject: $data['subject'] ?? null,
                startDate: $data['start_date'] ?? null,
            ),
        ]);
    }

    public function dspBatchOverview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'campus_id' => ['required', 'integer', 'exists:campuses,id'],
            'batch_display' => ['required', 'string', 'max:120'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $wingCampusId = $request->user()->wingRestrictedCampusId();
        if ($wingCampusId !== null && (int) $data['campus_id'] !== $wingCampusId) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Wing restriction active.'], 403);
        }

        return response()->json([
            'success' => true,
            'data' => app(\App\Services\DspTrackingEngineService::class)->resolveBatchClassesOverview(
                campusId: (int) $data['campus_id'],
                batchDisplay: trim((string) $data['batch_display']),
                baseDateStr: $data['date'] ?? now('Asia/Kolkata')->toDateString(),
            ),
        ]);
    }

    public function recomputeDsp(Request $request, DspPlan $plan): JsonResponse
    {
        $wingCampusId = $request->user()->wingRestrictedCampusId();
        if ($wingCampusId !== null && (int) $plan->campus_id !== $wingCampusId) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        $fresh = app(\App\Services\DspTrackingEngineService::class)->recomputePlanSchedule($plan);

        return response()->json([
            'success' => true,
            'message' => "Recomputed timeline for '{$fresh->title}' using live OCS sessions & holidays.",
            'data' => $fresh,
        ]);
    }

    public function indexCalendarDays(Request $request): JsonResponse
    {
        if (! Schema::hasTable('academic_calendar_days')) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $calService = app(AcademicCalendarService::class);
        $hasExt = $calService->hasExtendedColumns();
        $wingCampusId = $request->user()->wingRestrictedCampusId();
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;
        if ($wingCampusId !== null && $requestedCampusId !== null && $requestedCampusId !== $wingCampusId) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Wing restriction active.'], 403);
        }
        $effectiveCampusId = $wingCampusId ?? $requestedCampusId;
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
            ->when($effectiveCampusId !== null && $effectiveCampusId > 0, fn ($wq) => $wq->where(function ($sub) use ($effectiveCampusId): void {
                $sub->whereNull('campus_id')->orWhere('campus_id', $effectiveCampusId);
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
        $wingCampusId = $user->wingRestrictedCampusId();
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;
        if ($wingCampusId !== null && $requestedCampusId !== null && $requestedCampusId !== $wingCampusId) {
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
        if (! $user->isSuperAdmin() && ! $user->hasPermission('ocs_scheduler', 'reports_all_faculty', 'user_access_management', 'ca_accounts')) {
            $effectiveScope = 'SELF';
            $facultyId = $user->faculty?->id;
        } elseif ($facultyId !== null && $facultyId > 0) {
            $effectiveScope = 'INDIVIDUAL';
        }

        $report = app(AcademicCalendarService::class)->buildHolidayAndLeaveReport(
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            campusId: $wingCampusId ?? $requestedCampusId,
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

        $wingCampusId = $user->wingRestrictedCampusId();
        if ($wingCampusId !== null && (! isset($data['campus_id']) || (int) $data['campus_id'] !== $wingCampusId)) {
            return response()->json(['success' => false, 'message' => 'Wing Admin can add calendar days only for their wing.'], 403);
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
        $engine = app(DspTrackingEngineService::class);
        DspPlan::query()
            ->where('status', 'ACTIVE')
            ->when(Schema::hasColumn('dsp_plans', 'is_master_plan'), fn ($q) => $q->where('is_master_plan', false))
            ->when($campusId !== null, fn ($q) => $q->where('campus_id', $campusId))
            ->get()
            ->each(fn (DspPlan $p) => $engine->recomputePlanSchedule($p));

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
        $wingCampusId = $user->wingRestrictedCampusId();
        if ($wingCampusId !== null && (int) $calendarDay->campus_id !== $wingCampusId) {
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

        if ($wingCampusId !== null && array_key_exists('campus_id', $data) && (int) ($data['campus_id'] ?? 0) !== $wingCampusId) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Wing Admin cannot move entries outside their wing.'], 403);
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

        $engine = app(DspTrackingEngineService::class);
        $affectedCid = $calendarDay->campus_id;
        DspPlan::query()
            ->where('status', 'ACTIVE')
            ->when(Schema::hasColumn('dsp_plans', 'is_master_plan'), fn ($q) => $q->where('is_master_plan', false))
            ->when($affectedCid !== null, fn ($q) => $q->where('campus_id', $affectedCid))
            ->get()
            ->each(fn (DspPlan $p) => $engine->recomputePlanSchedule($p));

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

        $wingCampusId = $user->wingRestrictedCampusId();
        $targetCampusId = $wingCampusId ?? (isset($data['campus_id']) ? (int) $data['campus_id'] : null);
        if ($wingCampusId !== null && (! isset($data['campus_id']) || (int) $data['campus_id'] !== $wingCampusId)) {
            return response()->json(['success' => false, 'message' => 'Wing Admin can load fixed holidays only for their assigned wing.'], 403);
        }

        $result = app(AcademicCalendarService::class)->seedFixedHolidays((int) $data['year'], $targetCampusId, $user);

        $engine = app(DspTrackingEngineService::class);
        DspPlan::query()
            ->where('status', 'ACTIVE')
            ->when(Schema::hasColumn('dsp_plans', 'is_master_plan'), fn ($q) => $q->where('is_master_plan', false))
            ->when($targetCampusId !== null, fn ($q) => $q->where('campus_id', $targetCampusId))
            ->get()
            ->each(fn (DspPlan $p) => $engine->recomputePlanSchedule($p));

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
        $wingCampusId = $user->wingRestrictedCampusId();
        if ($wingCampusId !== null && (int) $calendarDay->campus_id !== $wingCampusId) {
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

        $cid = $calendarDay->campus_id;
        $engine = app(DspTrackingEngineService::class);
        DspPlan::query()
            ->where('status', 'ACTIVE')
            ->when(Schema::hasColumn('dsp_plans', 'is_master_plan'), fn ($q) => $q->where('is_master_plan', false))
            ->when($cid !== null, fn ($q) => $q->where('campus_id', $cid))
            ->get()
            ->each(fn (DspPlan $p) => $engine->recomputePlanSchedule($p));

        return response()->json([
            'success' => true,
            'message' => $active
                ? 'Calendar day restored & active DSP timelines updated.'
                : 'Calendar day archived safely (history & schedules preserved) & timelines updated.',
            'data' => $calService->serializeDay($calendarDay->fresh(['campus:id,code,name', 'createdBy:id,name'])),
        ]);
    }

    public function indexDspChangeRequests(Request $request): JsonResponse
    {
        if (! Schema::hasTable('dsp_change_requests')) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $wingCampusId = $request->user()->wingRestrictedCampusId();
        $rows = \App\Models\DspChangeRequest::query()
            ->with(['plan.campus:id,code', 'lecture:id,lecture_no,topic_name', 'requestedByFaculty:id,faculty_code,name', 'reviewedBy:id,name'])
            ->when($wingCampusId !== null, fn ($q) => $q->whereHas('plan', fn ($pq) => $pq->where('campus_id', $wingCampusId)))
            ->orderByRaw("CASE status WHEN 'PENDING' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(static fn ($cr): array => [
                'id' => $cr->id,
                'dsp_plan_id' => $cr->dsp_plan_id,
                'campus_code' => $cr->plan?->campus?->code,
                'batch_display' => $cr->plan?->batch_display,
                'subject' => $cr->plan?->subject,
                'plan_title' => $cr->plan?->title,
                'lecture_label' => $cr->lecture ? "L{$cr->lecture->lecture_no} · {$cr->lecture->topic_name}" : null,
                'faculty_code' => $cr->requestedByFaculty?->faculty_code,
                'faculty_name' => $cr->requestedByFaculty?->name,
                'request_type' => $cr->request_type,
                'requested_extra_sessions' => $cr->requested_extra_sessions,
                'reason' => $cr->reason,
                'status' => $cr->status,
                'reviewed_by_name' => $cr->reviewedBy?->name,
                'review_note' => $cr->review_note,
                'created_at' => $cr->created_at?->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').' IST',
            ])->values()->all();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function reviewDspChangeRequest(Request $request, \App\Models\DspChangeRequest $changeRequest): JsonResponse
    {
        $user = $request->user();
        $changeRequest->loadMissing(['plan', 'lecture']);
        $wingCampusId = $user->wingRestrictedCampusId();
        if ($wingCampusId !== null && (int) ($changeRequest->plan?->campus_id ?? 0) !== $wingCampusId) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        $data = $request->validate([
            'decision' => ['required', 'string', Rule::in(['APPROVED', 'REJECTED'])],
            'review_note' => ['nullable', 'string', 'max:255'],
        ]);

        $updated = DB::transaction(function () use ($changeRequest, $data, $user) {
            $locked = \App\Models\DspChangeRequest::query()
                ->with(['plan', 'lecture'])
                ->whereKey($changeRequest->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null || (string) $locked->status !== 'PENDING') {
                return null;
            }

            $locked->update([
                'status' => $data['decision'],
                'reviewed_by_user_id' => $user->id,
                'reviewed_at' => now(),
                'review_note' => $data['review_note'] ?? null,
            ]);

            if ($data['decision'] === 'APPROVED' && $locked->request_type === 'EXTENSION' && $locked->lecture !== null) {
                $extra = max(1, (int) $locked->requested_extra_sessions);
                $nextSess = max(1, (int) ($locked->lecture->planned_sessions ?: $locked->lecture->topic_planned_days ?: 1)) + $extra;
                $locked->lecture->update([
                    'planned_sessions' => $nextSess,
                    'topic_planned_days' => $nextSess,
                ]);
                if ($locked->plan !== null) {
                    app(\App\Services\DspTrackingEngineService::class)->recomputePlanSchedule($locked->plan);
                }
            }

            return $locked->fresh();
        });

        if ($updated === null) {
            return response()->json([
                'success' => false,
                'message' => 'This revision request has already been reviewed.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $data['decision'] === 'APPROVED'
                ? 'Revision request approved & Master Plan timeline updated.'
                : 'Revision request rejected.',
            'data' => $updated,
        ]);
    }

    // -------------------------------------------------------------------------
    // Negative-Only Penalty / Fault Credit Points & Half-CL Carry-Forward
    // -------------------------------------------------------------------------

    public function penaltyRules(Request $request): JsonResponse
    {
        if (! PenaltyLedgerService::canManagePenalties($request->user())) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Academic Head or Super Admin can manage the penalty fault catalog.',
            ], 403);
        }

        PenaltyRule::ensureDefaults();

        return response()->json([
            'success' => true,
            'data' => PenaltyRule::query()->orderBy('sort_order')->orderBy('id')->get(),
        ]);
    }

    public function storePenaltyRule(Request $request): JsonResponse
    {
        if (! PenaltyLedgerService::canManagePenalties($request->user())) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Academic Head or Super Admin can create penalty rules.',
            ], 403);
        }

        $data = $request->validate([
            'code' => ['required', 'string', 'max:48', 'alpha_dash', Rule::unique('penalty_rules', 'code')],
            'name' => ['required', 'string', 'max:120'],
            'category' => ['required', 'string', Rule::in(['PUNCTUALITY', 'DISCIPLINE', 'ACADEMIC', 'DUTY', 'OTHER'])],
            'default_points' => ['required', 'integer', 'min:1', 'max:50'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        $rule = PenaltyRule::query()->create([
            'code' => strtoupper(trim($data['code'])),
            'name' => trim($data['name']),
            'category' => $data['category'],
            'default_points' => (int) $data['default_points'],
            'is_automated' => false,
            'description' => $data['description'] ?? null,
            'is_active' => true,
            'sort_order' => 50,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Penalty fault rule added.',
            'data' => $rule,
        ], 201);
    }

    public function updatePenaltyRule(Request $request, PenaltyRule $penaltyRule): JsonResponse
    {
        if (! PenaltyLedgerService::canManagePenalties($request->user())) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Academic Head or Super Admin can update penalty rules.',
            ], 403);
        }

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'category' => ['sometimes', 'string', Rule::in(['PUNCTUALITY', 'DISCIPLINE', 'ACADEMIC', 'DUTY', 'OTHER'])],
            'default_points' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'min_late_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:180'],
            'max_late_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:240'],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if ($penaltyRule->is_automated && PenaltyRule::hasMinuteRangeColumns()) {
            $nextMin = array_key_exists('min_late_minutes', $data)
                ? $data['min_late_minutes']
                : $penaltyRule->min_late_minutes;
            $nextMax = array_key_exists('max_late_minutes', $data)
                ? $data['max_late_minutes']
                : $penaltyRule->max_late_minutes;
            if ($nextMin !== null && $nextMax !== null && (int) $nextMax < (int) $nextMin) {
                return response()->json([
                    'success' => false,
                    'message' => 'Max late minutes must be greater than or equal to Min late minutes.',
                ], 422);
            }
        } else {
            unset($data['min_late_minutes'], $data['max_late_minutes']);
        }

        $penaltyRule->fill($data)->save();

        return response()->json([
            'success' => true,
            'message' => 'Penalty rule updated.',
            'data' => $penaltyRule->fresh(),
        ]);
    }

    public function indexPenalties(Request $request): JsonResponse
    {
        if (! PenaltyLedgerService::canManagePenalties($request->user())) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Penalty ledger management is restricted to Academic Head / Super Admin.',
            ], 403);
        }

        PenaltyRule::ensureDefaults();
        $month = trim((string) $request->query('billing_month', now('Asia/Kolkata')->format('Y-m')));
        if (! preg_match('/^\d{4}-\d{2}$/', $month)) {
            $month = now('Asia/Kolkata')->format('Y-m');
        }
        $facultyId = $request->filled('faculty_id') ? (int) $request->query('faculty_id') : null;
        $campusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;

        $this->penaltyService->activateExpiredNoticeLinkedEntries($facultyId, $campusId);

        $hasApprovalCols = Schema::hasColumn('faculty_penalty_entries', 'approved_by_user_id');
        $hasNoticeCol = Schema::hasColumn('faculty_penalty_entries', 'teacher_notice_id');
        $withRels = ['faculty:id,faculty_code,name,home_campus_id', 'faculty.homeCampus:id,code', 'recordedBy:id,name', 'waivedBy:id,name'];
        if ($hasApprovalCols) {
            $withRels[] = 'approvedBy:id,name';
        }
        if ($hasNoticeCol) {
            $withRels[] = 'notice:id,reference_no,reply_status,title';
        }

        $entries = FacultyPenaltyEntry::query()
            ->with($withRels)
            ->where('billing_month', $month)
            ->when($facultyId !== null && $facultyId > 0, fn ($q) => $q->where('faculty_id', $facultyId))
            ->when($campusId !== null && $campusId > 0, fn ($q) => $q->where('campus_id', $campusId))
            ->orderByRaw("CASE status WHEN 'PENDING_APPROVAL' THEN 0 WHEN 'ACTIVE' THEN 1 ELSE 2 END")
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->limit(250)
            ->get();

        $pendingCount = FacultyPenaltyEntry::query()
            ->where('status', 'PENDING_APPROVAL')
            ->when($campusId !== null && $campusId > 0, fn ($q) => $q->where('campus_id', $campusId))
            ->count();

        $ledgers = FacultyPenaltyMonthlyLedger::query()
            ->with(['faculty:id,faculty_code,name,home_campus_id', 'faculty.homeCampus:id,code'])
            ->where('billing_month', $month)
            ->when($facultyId !== null && $facultyId > 0, fn ($q) => $q->where('faculty_id', $facultyId))
            ->when($campusId !== null && $campusId > 0, fn ($q) => $q->whereHas('faculty', fn ($fq) => $fq->where('home_campus_id', $campusId)))
            ->orderByDesc('gross_points')
            ->get();

        $ledgerByFaculty = $ledgers->keyBy('faculty_id');
        $hasCaStatusCol = Schema::hasColumn('faculty_penalty_monthly_ledgers', 'ca_status');

        return response()->json([
            'success' => true,
            'data' => [
                'billing_month' => $month,
                'pending_count' => $pendingCount,
                'rules' => PenaltyRule::query()->orderBy('sort_order')->get(),
                'entries' => $entries->map(function (FacultyPenaltyEntry $e) use ($hasApprovalCols, $hasNoticeCol, $ledgerByFaculty, $hasCaStatusCol): array {
                    $ledger = $ledgerByFaculty->get($e->faculty_id);
                    $caStatus = ($ledger !== null && $hasCaStatusCol) ? strtoupper((string) ($ledger->ca_status ?: 'DRAFT')) : '';
                    $waiveLockReason = $this->penaltyService->waiveLockReasonForMonth(
                        (int) $e->faculty_id,
                        (string) $e->billing_month,
                        $caStatus !== '' ? $caStatus : null,
                    );

                    return [
                        'id' => $e->id,
                        'faculty_id' => $e->faculty_id,
                        'faculty_code' => $e->faculty?->faculty_code,
                        'faculty_name' => $e->faculty?->name,
                        'campus_code' => $e->faculty?->homeCampus?->code,
                        'entry_date' => $e->entry_date->toDateString(),
                        'billing_month' => $e->billing_month,
                        'rule_code' => $e->rule_code,
                        'rule_name' => $e->rule_name,
                        'points' => $e->points,
                        'quantity' => $e->quantity,
                        'total_points' => $e->total_points,
                        'source' => $e->source,
                        'status' => $e->status,
                        'reason' => $e->reason,
                        'waived_reason' => $e->waived_reason,
                        'teacher_notice_id' => $hasNoticeCol ? $e->teacher_notice_id : null,
                        'notice_reference_no' => $hasNoticeCol ? $e->notice?->reference_no : null,
                        'notice_reply_status' => $hasNoticeCol ? $e->notice?->reply_status : null,
                        'recorded_by_name' => $e->recordedBy?->name,
                        'approved_by_name' => $hasApprovalCols ? $e->approvedBy?->name : null,
                        'approved_at' => $hasApprovalCols ? $e->approved_at?->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').($e->approved_at ? ' IST' : '') : null,
                        'approval_note' => $hasApprovalCols ? $e->approval_note : null,
                        'waived_by_name' => $e->waivedBy?->name,
                        'waive_locked' => $waiveLockReason !== null,
                        'waive_lock_reason' => $waiveLockReason,
                    ];
                })->values()->all(),
                'monthly_ledgers' => $ledgers->map(static fn (FacultyPenaltyMonthlyLedger $l): array => [
                    'id' => $l->id,
                    'faculty_id' => $l->faculty_id,
                    'faculty_code' => $l->faculty?->faculty_code,
                    'faculty_name' => $l->faculty?->name,
                    'campus_code' => $l->faculty?->homeCampus?->code,
                    'billing_month' => $l->billing_month,
                    'opening_carry_forward_points' => $l->opening_carry_forward_points,
                    'month_fault_points' => $l->month_fault_points,
                    'gross_points' => $l->gross_points,
                    'points_per_half_cl' => $l->points_per_half_cl,
                    'half_cl_units' => $l->half_cl_units,
                    'cl_deducted' => (float) $l->cl_deducted,
                    'closing_carry_forward_points' => $l->closing_carry_forward_points,
                    'cc_accounts' => (bool) $l->cc_accounts,
                    'ca_status' => $hasCaStatusCol ? strtoupper((string) ($l->ca_status ?: 'DRAFT')) : 'DRAFT',
                    'notice_sent_at' => $l->notice_sent_at?->toIso8601String(),
                ])->values()->all(),
            ],
        ]);
    }

    public function selectablePenaltyRules(): JsonResponse
    {
        PenaltyRule::ensureDefaults();

        return response()->json([
            'success' => true,
            'data' => PenaltyRule::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get(['id', 'code', 'name', 'category', 'default_points', 'is_automated', 'description']),
        ]);
    }

    public function storePenalty(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! PenaltyLedgerService::canManagePenalties($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Academic Head or Super Admin can record direct fault points.',
            ], 403);
        }

        return $this->handlePenaltySubmission($request, $user, 'MANUAL_AH');
    }

    public function submitPenaltyFromDpr(Request $request): JsonResponse
    {
        $user = $request->user();
        $source = PenaltyLedgerService::canManagePenalties($user) ? 'MANUAL_AH' : 'SCHEDULER_DPR';

        return $this->handlePenaltySubmission($request, $user, $source);
    }

    private function handlePenaltySubmission(Request $request, User $user, string $source): JsonResponse
    {
        $data = $request->validate([
            'faculty_id' => ['required', 'integer', 'exists:faculty,id'],
            'penalty_rule_id' => ['nullable', 'integer', 'exists:penalty_rules,id'],
            'custom_rule_name' => ['nullable', 'string', 'max:120'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:100'],
            'points_override' => ['nullable', 'integer', 'min:1', 'max:50'],
            'entry_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        if (empty($data['penalty_rule_id']) && empty(trim((string) ($data['custom_rule_name'] ?? '')))) {
            return response()->json([
                'success' => false,
                'message' => 'Select a catalog rule or enter a custom discipline fault name.',
            ], 422);
        }

        $faculty = Faculty::query()->with(['user.pushSubscriptions', 'campusAssignments'])->findOrFail((int) $data['faculty_id']);
        $wingCampusId = $user->wingRestrictedCampusId();
        if ($wingCampusId !== null && ! $faculty->isVisibleInCampus($wingCampusId)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: you can submit fault points only for faculty visible in your assigned wing.',
            ], 403);
        }

        if ($lockErr = $this->penaltyMonthLockError((int) $faculty->id, substr((string) $data['entry_date'], 0, 7))) {
            return $lockErr;
        }

        $rule = ! empty($data['penalty_rule_id'])
            ? PenaltyRule::query()->findOrFail((int) $data['penalty_rule_id'])
            : null;

        $entry = $this->penaltyService->recordManualFault(
            faculty: $faculty,
            rule: $rule,
            quantity: (int) ($data['quantity'] ?? 1),
            entryDate: $data['entry_date'],
            reason: $data['reason'] ?? null,
            actor: $user,
            pointsOverride: isset($data['points_override']) ? (int) $data['points_override'] : null,
            customRuleName: isset($data['custom_rule_name']) ? (string) $data['custom_rule_name'] : null,
            sourceOverride: $source,
        );

        $isPending = $entry->status === 'PENDING_APPROVAL';

        return response()->json([
            'success' => true,
            'message' => $isPending
                ? "Submitted +{$entry->total_points} fault point(s) for {$faculty->faculty_code} to Academic Head for approval."
                : "Recorded +{$entry->total_points} approved fault point(s) for {$faculty->faculty_code}.",
            'data' => $entry,
        ], 201);
    }

    public function approvePenalty(Request $request, FacultyPenaltyEntry $entry): JsonResponse
    {
        $user = $request->user();
        if (! PenaltyLedgerService::canManagePenalties($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Academic Head or Super Admin can approve fault points.',
            ], 403);
        }
        $entry->loadMissing('faculty.campusAssignments');
        $wingCampusId = $user->wingRestrictedCampusId();
        if ($wingCampusId !== null && ($entry->faculty === null || ! $entry->faculty->isVisibleInCampus($wingCampusId))) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: fault entry belongs to another wing.',
            ], 403);
        }
        if ($entry->status !== 'PENDING_APPROVAL') {
            return response()->json([
                'success' => false,
                'message' => 'Only pending fault points can be approved.',
            ], 422);
        }
        if ($lockErr = $this->penaltyMonthLockError((int) $entry->faculty_id, (string) $entry->billing_month)) {
            return $lockErr;
        }

        if (Schema::hasColumn('faculty_penalty_entries', 'teacher_notice_id') && $entry->teacher_notice_id !== null) {
            $linkedNotice = TeacherNotice::query()->find($entry->teacher_notice_id);
            if ($linkedNotice !== null) {
                $rStatus = strtoupper((string) ($linkedNotice->reply_status ?: 'NONE'));
                if ($rStatus === 'OBJECTION_PENDING') {
                    return response()->json([
                        'success' => false,
                        'message' => 'Teacher raised an objection on this notice ('
                            .($linkedNotice->reference_no ?: "#{$linkedNotice->id}")
                            .'). Please decide Approve/Reject Notice in Notices & Objections so notice and fault points stay in sync.',
                    ], 422);
                }
                if (in_array($rStatus, ['NOTICE_REJECTED', 'OBJECTION_APPROVED'], true)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Cannot approve fault points for a notice that was already rejected & removed.',
                    ], 422);
                }
            }
        }

        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
            'issue_notice' => ['nullable', 'boolean'],
            'send_email' => ['nullable', 'boolean'],
            'send_push' => ['nullable', 'boolean'],
        ]);

        $fresh = $this->penaltyService->approveEntry($entry, $user, $data['note'] ?? null);

        $policyAutoNotice = Schema::hasColumn('operational_policies', 'auto_notice_on_late_approval')
            && (bool) (OperationalPolicy::current()->auto_notice_on_late_approval ?? false);
        $wantsNotice = array_key_exists('issue_notice', $data)
            ? (bool) $data['issue_notice']
            : ($policyAutoNotice && $fresh->source === 'AUTO_LATE');

        $issuedNotice = null;
        if ($wantsNotice && Schema::hasColumn('faculty_penalty_entries', 'teacher_notice_id') && $fresh->teacher_notice_id === null) {
            $issuedNotice = $this->penaltyService->issueLinkedNoticeForEntry(
                entry: $fresh,
                actor: $user,
                sendEmail: (bool) ($data['send_email'] ?? true),
                sendPush: (bool) ($data['send_push'] ?? true),
            );
            $fresh = $fresh->fresh(['faculty', 'notice:id,reference_no,reply_status,title']);
        }

        $noticeSuffix = $issuedNotice !== null
            ? " & Official Notice {$issuedNotice->reference_no} issued (no duplicate points)."
            : ' — now linked to Teacher Ledger & CL.';

        return response()->json([
            'success' => true,
            'message' => "Approved +{$fresh->total_points} pt for {$fresh->faculty?->faculty_code}{$noticeSuffix}",
            'data' => $fresh,
            'notice' => $issuedNotice?->serializeForApi(),
        ]);
    }

    public function issueNoticeForPenalty(Request $request, FacultyPenaltyEntry $entry): JsonResponse
    {
        $user = $request->user();
        if (! PenaltyLedgerService::canManagePenalties($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Academic Head or Super Admin can generate official notices from fault entries.',
            ], 403);
        }
        if ($entry->status !== 'ACTIVE') {
            return response()->json([
                'success' => false,
                'message' => 'Only APPROVED / ACTIVE fault entries can generate a standalone notice. Use Approve + Send Notice for pending entries.',
            ], 422);
        }
        if (Schema::hasColumn('faculty_penalty_entries', 'teacher_notice_id') && $entry->teacher_notice_id !== null) {
            return response()->json([
                'success' => false,
                'message' => 'A formal notice is already linked to this fault entry.',
            ], 409);
        }

        $data = $request->validate([
            'send_email' => ['nullable', 'boolean'],
            'send_push' => ['nullable', 'boolean'],
        ]);

        $notice = $this->penaltyService->issueLinkedNoticeForEntry(
            entry: $entry,
            actor: $user,
            sendEmail: (bool) ($data['send_email'] ?? true),
            sendPush: (bool) ($data['send_push'] ?? true),
        );

        return response()->json([
            'success' => true,
            'message' => "Official Notice {$notice->reference_no} generated & linked to fault entry (zero duplicate points).",
            'data' => $notice->serializeForApi(),
        ], 201);
    }

    public function rejectPenalty(Request $request, FacultyPenaltyEntry $entry): JsonResponse
    {
        $user = $request->user();
        if (! PenaltyLedgerService::canManagePenalties($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Academic Head or Super Admin can reject pending fault points.',
            ], 403);
        }
        $entry->loadMissing('faculty.campusAssignments');
        $wingCampusId = $user->wingRestrictedCampusId();
        if ($wingCampusId !== null && ($entry->faculty === null || ! $entry->faculty->isVisibleInCampus($wingCampusId))) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: fault entry belongs to another wing.',
            ], 403);
        }
        if ($entry->status !== 'PENDING_APPROVAL') {
            return response()->json([
                'success' => false,
                'message' => 'Only pending fault points can be rejected.',
            ], 422);
        }
        if ($lockErr = $this->penaltyMonthLockError((int) $entry->faculty_id, (string) $entry->billing_month)) {
            return $lockErr;
        }

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $fresh = $this->penaltyService->rejectEntry($entry, $data['reason'], $user);

        if (Schema::hasColumn('faculty_penalty_entries', 'teacher_notice_id') && $entry->teacher_notice_id !== null) {
            $linkedNotice = TeacherNotice::query()->find($entry->teacher_notice_id);
            if ($linkedNotice !== null && ! in_array((string) $linkedNotice->reply_status, ['NOTICE_REJECTED', 'OBJECTION_APPROVED'], true)) {
                $linkedNotice->update([
                    'reply_status' => 'NOTICE_REJECTED',
                    'ah_reviewed_by_user_id' => $user->id,
                    'ah_review_note' => trim((string) $data['reason']),
                    'ah_reviewed_at' => now(),
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'message' => $entry->teacher_notice_id !== null
                ? 'Pending fault point rejected and linked notice removed from teacher profile & reports.'
                : 'Pending fault point rejected and kept in audit trail.',
            'data' => $fresh,
        ]);
    }

    public function waivePenalty(Request $request, FacultyPenaltyEntry $entry): JsonResponse
    {
        $user = $request->user();
        if (! PenaltyLedgerService::canManagePenalties($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Academic Head or Super Admin can waive fault points.',
            ], 403);
        }

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        if ($entry->status !== 'ACTIVE') {
            return response()->json([
                'success' => false,
                'message' => "Only ACTIVE fault entries can be waived (current status: {$entry->status}).",
            ], 422);
        }

        if ($lockErr = $this->penaltyMonthLockError((int) $entry->faculty_id, (string) $entry->billing_month)) {
            return $lockErr;
        }

        $waived = $this->penaltyService->waiveEntry($entry, $data['reason'], $user);

        return response()->json([
            'success' => true,
            'message' => 'Fault entry waived safely (audit trail retained).',
            'data' => $waived,
        ]);
    }

    private function penaltyMonthLockError(int $facultyId, string $billingMonth): ?JsonResponse
    {
        $lockReason = $this->penaltyService->waiveLockReasonForMonth($facultyId, $billingMonth);
        if ($lockReason !== null) {
            return response()->json([
                'success' => false,
                'message' => $lockReason,
            ], 422);
        }

        return null;
    }

    public function generateMonthlyPenalties(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! PenaltyLedgerService::canManagePenalties($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Academic Head or Super Admin can run monthly CL deduction ledgers.',
            ], 403);
        }

        $data = $request->validate([
            'billing_month' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'dispatch_notices' => ['sometimes', 'boolean'],
        ]);

        $results = $this->penaltyService->generateMonthlyLedgers(
            billingMonth: $data['billing_month'],
            actor: $user,
            campusId: isset($data['campus_id']) ? (int) $data['campus_id'] : null,
            dispatchNotices: filter_var($data['dispatch_notices'] ?? false, FILTER_VALIDATE_BOOLEAN),
        );

        return response()->json([
            'success' => true,
            'message' => 'Generated monthly CL deduction & carry-forward ledger for '.count($results).' faculty.',
            'data' => $results,
        ]);
    }

    public function teacherPenalties(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing('faculty');
        $month = trim((string) $request->query('billing_month', now('Asia/Kolkata')->format('Y-m')));
        if (! preg_match('/^\d{4}-\d{2}$/', $month)) {
            $month = now('Asia/Kolkata')->format('Y-m');
        }

        $facultyId = null;
        if ($request->filled('faculty_id') && PenaltyLedgerService::canManagePenalties($user)) {
            $facultyId = (int) $request->query('faculty_id');
        } elseif ($user->faculty !== null) {
            $facultyId = $user->faculty->id;
        }

        if ($facultyId === null) {
            return response()->json([
                'success' => false,
                'message' => 'No faculty profile linked to this account.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $this->penaltyService->summaryForFaculty($facultyId, $month),
        ]);
    }

    // -------------------------------------------------------------------------
    // Teacher & Floor Incharge Leaves + Mandatory BI Replacement
    // -------------------------------------------------------------------------

    public function indexLeaves(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing('assignedBuildings');
        $date = trim((string) $request->query('date', now('Asia/Kolkata')->toDateString()));
        if (! Carbon::canBeCreatedFromFormat($date, 'Y-m-d')) {
            $date = now('Asia/Kolkata')->toDateString();
        }
        $wingCampusId = $user->wingRestrictedCampusId();
        $isBuildingViewer = $user->isBuildingIncharge() && ! $user->isAdminHead() && ! $user->isSuperAdmin();
        $allowedBuildingIds = $isBuildingViewer ? $user->assignedBuildingIds() : [];

        $query = FacultyLeave::query()
            ->with([
                'faculty:id,faculty_code,name,home_campus_id',
                'faculty.homeCampus:id,code',
                'user:id,name,role,campus_id,assigned_building_id,assigned_floor',
                'user.campus:id,code',
                'user.assignedBuilding:id,code',
                'replacementUser:id,name',
                'approvedBy:id,name',
                'requestedBy:id,name',
            ])
            ->where(function ($q): void {
                $q->whereNull('user_id')
                    ->orWhereHas('user', fn ($uq) => $uq->where('role', '!=', UserRole::PLATFORM_OWNER->value));
            })
            ->orderByDesc('leave_date')
            ->orderByDesc('id');

        if ($request->filled('date')) {
            DateFilter::eq($query, 'leave_date', $date);
        }

        if ($wingCampusId !== null && ! $isBuildingViewer) {
            $query->where(function ($wq) use ($wingCampusId): void {
                $wq->whereHas('faculty', fn ($fq) => $fq->where('home_campus_id', $wingCampusId))
                    ->orWhereHas('user', fn ($uq) => $uq->where('campus_id', $wingCampusId));
            });
        } elseif ($isBuildingViewer) {
            $query->whereHas('user', fn ($uq) => $uq->whereIn('assigned_building_id', $allowedBuildingIds !== [] ? $allowedBuildingIds : [-1]));
        }

        $leaves = $query->limit(150)->get();
        $uncovered = $this->leaveService->uncoveredFloorLeaves($date, $wingCampusId);
        if ($isBuildingViewer) {
            $uncovered = array_values(array_filter(
                $uncovered,
                static fn (array $item): bool => in_array((int) ($item['building_id'] ?? -1), $allowedBuildingIds, true),
            ));
        }

        $uncoveredStaff = $isBuildingViewer
            ? []
            : $this->leaveService->uncoveredStaffLeaves($date, $wingCampusId);

        $teacherSlotSummary = $this->leaveService->uncoveredSlotsOnDate($date, $wingCampusId);
        $slotsByFacultyId = collect(array_merge(
            $teacherSlotSummary['uncovered_slots'],
            $teacherSlotSummary['covered_slots'],
        ))->groupBy('faculty_id');

        $staffUsersQuery = User::query()
            ->with(['campus:id,code', 'assignedBuilding:id,code'])
            ->whereIn('role', [
                UserRole::FLOOR_INCHARGE->value,
                UserRole::SCHEDULER->value,
                UserRole::BUILDING_INCHARGE->value,
            ])
            ->where('is_active', true)
            ->orderBy('role')
            ->orderBy('name');
        if ($wingCampusId !== null && ! $isBuildingViewer) {
            $staffUsersQuery->where('campus_id', $wingCampusId);
        } elseif ($isBuildingViewer) {
            $staffUsersQuery->whereIn('assigned_building_id', $allowedBuildingIds !== [] ? $allowedBuildingIds : [-1]);
        }

        $staffUsers = $staffUsersQuery->get(['id', 'name', 'role', 'campus_id', 'assigned_building_id', 'assigned_floor'])
            ->map(static fn (User $u): array => [
                'id' => $u->id,
                'name' => $u->name,
                'role' => $u->role->value,
                'role_label' => $u->role->label(),
                'campus_id' => $u->campus_id,
                'campus_code' => $u->campus?->code,
                'building_id' => $u->assigned_building_id,
                'building_code' => $u->assignedBuilding?->code,
                'assigned_floor' => $u->assigned_floor ?: 'ALL',
            ])->values()->all();

        $staffOverrides = Schema::hasTable('staff_coverage_overrides')
            ? DateFilter::eq(
                StaffCoverageOverride::query()
                    ->with(['campus:id,code', 'building:id,code', 'originalUser:id,name,role', 'replacementUser:id,name,role', 'assignedBy:id,name'])
                    ->where('is_active', true)
                    ->when($wingCampusId !== null && ! $isBuildingViewer, fn ($q) => $q->where('campus_id', $wingCampusId))
                    ->when($isBuildingViewer, fn ($q) => $q->whereIn('building_id', $allowedBuildingIds !== [] ? $allowedBuildingIds : [-1]))
                    ->orderByDesc('id'),
                'coverage_date',
                $date,
            )->get()->map(static fn (StaffCoverageOverride $ov): array => [
                'id' => $ov->id,
                'coverage_date' => $ov->coverage_date->toDateString(),
                'role_type' => $ov->role_type,
                'campus_id' => $ov->campus_id,
                'campus_code' => $ov->campus?->code,
                'building_id' => $ov->building_id,
                'building_code' => $ov->building?->code,
                'original_user_id' => $ov->original_user_id,
                'original_user_name' => $ov->originalUser?->name,
                'original_user_role' => $ov->originalUser?->role?->value,
                'replacement_user_id' => $ov->replacement_user_id,
                'replacement_user_name' => $ov->replacementUser?->name,
                'assigned_by_name' => $ov->assignedBy?->name,
                'reason' => $ov->reason,
            ])->values()->all()
            : [];

        return response()->json([
            'success' => true,
            'data' => [
                'date' => $date,
                'leaves' => $leaves->map(function (FacultyLeave $l) use ($slotsByFacultyId): array {
                    $facSlots = $l->faculty_id !== null ? $slotsByFacultyId->get($l->faculty_id, collect()) : collect();
                    $uncoveredFacSlots = $facSlots->where('needs_substitute', true)->count();

                    return [
                        'id' => $l->id,
                        'leave_date' => $l->leave_date->toDateString(),
                        'leave_type' => $l->leave_type,
                        'leave_scope' => $l->leave_scope ?: 'FULL_DAY',
                        'scope_label' => $l->scopeLabel(),
                        'start_time' => $l->start_time ? substr((string) $l->start_time, 0, 5) : null,
                        'end_time' => $l->end_time ? substr((string) $l->end_time, 0, 5) : null,
                        'leave_group_uuid' => $l->leave_group_uuid,
                        'role_snapshot' => $l->role_snapshot ?: ($l->user?->role?->value ?? ($l->faculty_id ? UserRole::TEACHER->value : null)),
                        'status' => $l->status,
                        'source' => $l->source,
                        'reason' => $l->reason,
                        'decision_note' => $l->decision_note,
                        'faculty_id' => $l->faculty_id,
                        'faculty_code' => $l->faculty?->faculty_code,
                        'faculty_name' => $l->faculty?->name,
                        'user_id' => $l->user_id,
                        'user_name' => $l->user?->name,
                        'user_role' => $l->user?->role?->value,
                        'campus_code' => $l->faculty?->homeCampus?->code ?? $l->user?->campus?->code,
                        'building_id' => $l->user?->assigned_building_id,
                        'building_code' => $l->user?->assignedBuilding?->code,
                        'assigned_floor' => $l->user?->assigned_floor,
                        'replacement_user_id' => $l->replacement_user_id,
                        'replacement_user_name' => $l->replacementUser?->name,
                        'approved_by_name' => $l->approvedBy?->name,
                        'requested_by_name' => $l->requestedBy?->name,
                        'affected_slots_count' => $facSlots->count(),
                        'uncovered_slots_count' => $uncoveredFacSlots,
                    ];
                })->values()->all(),
                'uncovered_floor_leaves' => $uncovered,
                'uncovered_staff_leaves' => $uncoveredStaff,
                'uncovered_teacher_slots' => $teacherSlotSummary['uncovered_slots'],
                'covered_teacher_slots' => $teacherSlotSummary['covered_slots'],
                'staff_overrides' => $staffOverrides,
                'staff_users' => $staffUsers,
            ],
        ]);
    }

    public function storeLeave(Request $request): JsonResponse
    {
        $actor = $request->user()->loadMissing('assignedBuildings');
        $data = $request->validate([
            'faculty_id' => ['nullable', 'integer', 'exists:faculty,id'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'leave_date' => ['required_without:from_date', 'nullable', 'date_format:Y-m-d'],
            'from_date' => ['required_without:leave_date', 'nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d'],
            'leave_type' => ['required', 'string', Rule::in(['CL', 'SL', 'EL', 'LWP', 'HALF_CL', 'OTHER'])],
            'leave_scope' => ['sometimes', 'string', Rule::in(['FULL_DAY', 'HALF_FIRST', 'HALF_SECOND', 'CUSTOM_WINDOW'])],
            'start_time' => ['nullable', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i', 'after:start_time'],
            'status' => ['sometimes', 'string', Rule::in(['APPROVED', 'PENDING', 'CANCELLED'])],
            'source' => ['sometimes', 'string', Rule::in(['MANUAL', 'HRMS_API', 'SELF_REQUEST'])],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        if (empty($data['faculty_id']) && empty($data['user_id'])) {
            return response()->json([
                'success' => false,
                'message' => 'Select a Faculty member or a Staff account (Floor Incharge, Scheduler, or Building Incharge).',
            ], 422);
        }

        $faculty = ! empty($data['faculty_id']) ? Faculty::query()->with('user')->findOrFail((int) $data['faculty_id']) : null;
        $targetUser = ! empty($data['user_id']) ? User::query()->findOrFail((int) $data['user_id']) : $faculty?->user;

        if ($targetUser?->role === UserRole::PLATFORM_OWNER) {
            return response()->json(['success' => false, 'message' => 'Invalid target user.'], 422);
        }

        if ($faculty === null && $targetUser !== null && $targetUser->role === UserRole::TEACHER) {
            $faculty = $targetUser->faculty;
        }

        $isAdmin = $actor->isSuperAdmin() || $actor->role === UserRole::ADMIN_HEAD;
        if (! $isAdmin) {
            if ($faculty !== null && ! $this->leaveService->canMarkFacultyLeave($actor, $faculty)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Admin can mark leave only for faculty inside their assigned wing.',
                ], 403);
            }
            if ($faculty === null && $targetUser !== null && ! $this->leaveService->canManageUserLeave($actor, $targetUser)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: you do not have scope to mark leave for this staff member.',
                ], 403);
            }
        }

        $fromDate = (string) ($data['from_date'] ?? $data['leave_date']);
        $toDate = (string) ($data['to_date'] ?? $fromDate);

        $createdLeaves = $this->leaveService->createLeavesForRange(
            faculty: $faculty,
            targetUser: $targetUser,
            fromDate: $fromDate,
            toDate: $toDate,
            actor: $actor,
            attrs: [
                'leave_type' => $data['leave_type'],
                'leave_scope' => $data['leave_scope'] ?? (($data['leave_type'] === 'HALF_CL') ? 'HALF_FIRST' : 'FULL_DAY'),
                'start_time' => $data['start_time'] ?? null,
                'end_time' => $data['end_time'] ?? null,
                'status' => $data['status'] ?? 'APPROVED',
                'source' => $data['source'] ?? 'MANUAL',
                'reason' => $data['reason'] ?? null,
            ],
        );

        /** @var FacultyLeave $primaryLeave */
        $primaryLeave = $createdLeaves->first();

        $affectedSlots = [];
        if ($faculty !== null) {
            foreach ($createdLeaves as $lv) {
                foreach ($this->leaveService->affectedSlotsForFacultyLeave($faculty->id, $lv->leave_date->toDateString(), $lv) as $s) {
                    $affectedSlots[] = [
                        'id' => $s->id,
                        'schedule_date' => $s->schedule_date->toDateString(),
                        'time' => substr((string) $s->start_time, 0, 5).'–'.substr((string) $s->end_time, 0, 5),
                        'campus_code' => $s->campus?->code,
                        'building_code' => $s->building?->code,
                        'room_no' => $s->room?->room_no,
                        'batch_display' => $s->batch_display,
                        'substitute_faculty_id' => $s->substitute_faculty_id,
                        'substitute_faculty_code' => $s->substituteFaculty?->faculty_code,
                    ];
                }
            }
        }

        $requiresFloorReplacement = $targetUser?->role === UserRole::FLOOR_INCHARGE && $primaryLeave->status === 'APPROVED';
        $requiresStaffReplacement = in_array($targetUser?->role, [UserRole::SCHEDULER, UserRole::BUILDING_INCHARGE], true)
            && $primaryLeave->status === 'APPROVED';

        return response()->json([
            'success' => true,
            'message' => $requiresFloorReplacement
                ? 'Floor Incharge leave recorded. Building Incharge MUST assign a replacement.'
                : ($requiresStaffReplacement
                    ? ($targetUser?->role === UserRole::SCHEDULER ? 'Scheduler' : 'Building Incharge').' leave recorded. Assign a covering backup user.'
                    : ($affectedSlots !== []
                        ? 'Teacher leave recorded across '.$createdLeaves->count().' day(s). '.count($affectedSlots).' scheduled slot(s) need substitute assignment.'
                        : 'Leave recorded cleanly across '.$createdLeaves->count().' day(s). OCS assignment blocked & DSP dates auto-shift.')),
            'data' => [
                'leave' => $primaryLeave->load(['faculty:id,faculty_code,name', 'user:id,name,role,assigned_building_id,assigned_floor']),
                'leaves' => $createdLeaves->values(),
                'affected_slots' => $affectedSlots,
                'requires_floor_replacement' => $requiresFloorReplacement,
                'requires_staff_replacement' => $requiresStaffReplacement,
            ],
        ], 201);
    }

    public function updateLeaveStatus(Request $request, FacultyLeave $leave): JsonResponse
    {
        $actor = $request->user()->loadMissing('assignedBuildings');
        $leave->loadMissing(['faculty', 'user']);
        $isAdmin = $actor->isSuperAdmin() || $actor->role === UserRole::ADMIN_HEAD;
        if (! $isAdmin) {
            $wingId = $actor->wingRestrictedCampusId();
            $leaveDateStr = $leave->leave_date->toDateString();
            $isPureBi = $actor->isBuildingIncharge() && ! $actor->hasPermission('ocs_scheduler', 'reports_all_faculty');
            $allowedBiBuildings = $actor->isBuildingIncharge()
                ? array_values(array_unique(array_merge(
                    $actor->assignedBuildingIds(),
                    $this->leaveService->coveringBuildingIdsForIncharge($actor, $leaveDateStr),
                )))
                : [];
            $matchesWing = ! $isPureBi
                && (
                    ($leave->faculty !== null && $wingId !== null && $leave->faculty->isVisibleInCampus($wingId))
                    || ($leave->user !== null && $wingId !== null && (int) $leave->user->campus_id === $wingId)
                );
            $matchesBi = $actor->isBuildingIncharge()
                && $leave->user?->assigned_building_id !== null
                && in_array((int) $leave->user->assigned_building_id, $allowedBiBuildings, true);
            $isOwnCancel = (int) $leave->user_id === $actor->id && strtoupper((string) $request->input('status')) === 'CANCELLED';
            if (! $matchesWing && ! $matchesBi && ! $isOwnCancel) {
                return response()->json(['success' => false, 'message' => 'Forbidden: outside your assigned scope.'], 403);
            }
        }

        $data = $request->validate([
            'status' => ['required', 'string', Rule::in(['APPROVED', 'PENDING', 'REJECTED', 'CANCELLED'])],
            'decision_note' => ['nullable', 'string', 'max:255'],
        ]);

        $outcome = DB::transaction(function () use ($leave, $data, $actor): array {
            $lockedLeave = FacultyLeave::query()->whereKey($leave->id)->lockForUpdate()->firstOrFail();
            $oldStatus = strtoupper((string) ($lockedLeave->status ?: 'PENDING'));
            $statusChanged = $oldStatus !== $data['status'];

            $lockedLeave->update([
                'status' => $data['status'],
                'decision_note' => $data['decision_note'] ?? $lockedLeave->decision_note,
                'approved_by_user_id' => in_array($data['status'], ['APPROVED', 'REJECTED'], true) ? $actor->id : $lockedLeave->approved_by_user_id,
            ]);

            return [
                'fresh' => $lockedLeave->fresh(['faculty', 'user', 'requestedBy']),
                'old_status' => $oldStatus,
                'status_changed' => $statusChanged,
            ];
        });

        $fresh = $outcome['fresh'];
        $oldStatus = $outcome['old_status'];
        $statusChanged = $outcome['status_changed'];
        if ($fresh !== null && $statusChanged) {
            if ($data['status'] === 'APPROVED') {
                $this->leaveService->notifyOnLeaveImpact($fresh, $actor);
            }
            $requester = $fresh->user ?? $fresh->requestedBy;
            if ($requester !== null && $requester->id !== $actor->id && in_array($data['status'], ['APPROVED', 'REJECTED'], true)) {
                $this->notificationService->notifyChange(
                    faculty: $fresh->faculty,
                    targetUser: $requester,
                    scheduleDate: $fresh->leave_date->toDateString(),
                    eventType: 'LEAVE_STATUS_UPDATED',
                    eventLabel: 'Leave '.$data['status'],
                    title: "Leave {$data['status']} ({$fresh->leave_date->toDateString()})",
                    reason: $data['decision_note'] ?? "Your {$fresh->leave_type} leave was marked {$data['status']} by {$actor->name}.",
                    changes: [['field' => 'Leave Status', 'old' => $oldStatus, 'new' => $data['status']]],
                    actor: $actor,
                    targetUrl: $requester->role === UserRole::TEACHER
                        ? '/teacher'
                        : (in_array($requester->role, [UserRole::FLOOR_INCHARGE, UserRole::BUILDING_INCHARGE], true)
                            ? '/floor'
                            : '/profile'),
                );
            }
        }

        return response()->json([
            'success' => true,
            'message' => "Leave status updated to {$data['status']}.",
            'data' => $fresh,
        ]);
    }

    public function indexFloorCoverage(Request $request): JsonResponse
    {
        $actor = $request->user()->loadMissing('assignedBuildings');
        $date = trim((string) $request->query('date', now('Asia/Kolkata')->toDateString()));
        if (! Carbon::canBeCreatedFromFormat($date, 'Y-m-d')) {
            $date = now('Asia/Kolkata')->toDateString();
        }
        $wingCampusId = $actor->wingRestrictedCampusId();
        $isBuildingViewer = $actor->isBuildingIncharge() && ! $actor->isAdminHead() && ! $actor->isSuperAdmin();
        $allowedBuildingIds = $isBuildingViewer
            ? array_values(array_unique(array_merge(
                $actor->assignedBuildingIds(),
                $this->leaveService->coveringBuildingIdsForIncharge($actor, $date),
            )))
            : [];

        $overrides = DateFilter::eq(
            FloorCoverageOverride::query()
                ->with(['campus:id,code', 'building:id,code,name', 'originalFloorUser:id,name', 'replacementFloorUser:id,name', 'assignedBy:id,name'])
                ->when($wingCampusId !== null && ! $isBuildingViewer, fn ($q) => $q->where('campus_id', $wingCampusId))
                ->when($isBuildingViewer, fn ($q) => $q->whereIn('building_id', $allowedBuildingIds !== [] ? $allowedBuildingIds : [-1]))
                ->orderByDesc('id'),
            'coverage_date',
            $date,
        )->get();

        $uncovered = $this->leaveService->uncoveredFloorLeaves($date, $wingCampusId);
        if ($isBuildingViewer) {
            $uncovered = array_values(array_filter(
                $uncovered,
                static fn (array $u): bool => in_array((int) ($u['building_id'] ?? -1), $allowedBuildingIds, true),
            ));
        }

        $allowedBuildingCampusIds = $isBuildingViewer && $allowedBuildingIds !== []
            ? Building::query()->whereIn('id', $allowedBuildingIds)->pluck('campus_id')->unique()->values()->all()
            : [];

        $floorUsers = User::query()
            ->with(['campus:id,code', 'assignedBuilding:id,code'])
            ->where('role', UserRole::FLOOR_INCHARGE->value)
            ->where('is_active', true)
            ->when($wingCampusId !== null && ! $isBuildingViewer, fn ($q) => $q->where('campus_id', $wingCampusId))
            ->when($isBuildingViewer, function ($q) use ($allowedBuildingIds, $allowedBuildingCampusIds): void {
                // Allow same-building first and same-wing peers (strictly wing-isolated) so a single-FI building still has backup options.
                $q->where(function ($sq) use ($allowedBuildingIds, $allowedBuildingCampusIds): void {
                    $sq->whereIn('assigned_building_id', $allowedBuildingIds !== [] ? $allowedBuildingIds : [-1]);
                    if ($allowedBuildingCampusIds !== []) {
                        $sq->orWhereIn('campus_id', $allowedBuildingCampusIds);
                    }
                });
            })
            ->orderBy('name')
            ->get(['id', 'name', 'campus_id', 'assigned_building_id', 'assigned_floor']);

        $pendingFloorLeaves = Schema::hasTable('faculty_leaves')
            ? DateFilter::eq(
                FacultyLeave::query()
                    ->with(['user.campus:id,code', 'user.assignedBuilding:id,code'])
                    ->where('status', 'PENDING')
                    ->whereNotNull('user_id')
                    ->whereHas('user', function ($q) use ($wingCampusId, $isBuildingViewer, $allowedBuildingIds): void {
                        $q->where('role', UserRole::FLOOR_INCHARGE->value);
                        if ($isBuildingViewer) {
                            $q->whereIn('assigned_building_id', $allowedBuildingIds !== [] ? $allowedBuildingIds : [-1]);
                        } elseif ($wingCampusId !== null) {
                            $q->where('campus_id', $wingCampusId);
                        }
                    }),
                'leave_date',
                $date,
            )->orderBy('id')->get()->map(static fn (FacultyLeave $lv): array => [
                'id' => $lv->id,
                'leave_date' => $lv->leave_date->toDateString(),
                'leave_type' => $lv->leave_type,
                'leave_scope' => $lv->leave_scope,
                'scope_label' => $lv->scopeLabel(),
                'start_time' => $lv->start_time ? substr((string) $lv->start_time, 0, 5) : null,
                'end_time' => $lv->end_time ? substr((string) $lv->end_time, 0, 5) : null,
                'reason' => $lv->reason,
                'user_id' => $lv->user_id,
                'user_name' => $lv->user?->name ?? 'Floor Incharge',
                'campus_code' => $lv->user?->campus?->code,
                'building_id' => $lv->user?->assigned_building_id,
                'building_code' => $lv->user?->assignedBuilding?->code,
                'assigned_floor' => $lv->user?->assigned_floor ?: 'ALL',
            ])->values()->all()
            : [];

        return response()->json([
            'success' => true,
            'data' => [
                'date' => $date,
                'overrides' => $overrides->map(static fn (FloorCoverageOverride $ov): array => [
                    'id' => $ov->id,
                    'coverage_date' => $ov->coverage_date->toDateString(),
                    'campus_code' => $ov->campus?->code,
                    'building_id' => $ov->building_id,
                    'building_code' => $ov->building?->code,
                    'floor_label' => $ov->floor_label,
                    'original_floor_user_id' => $ov->original_floor_user_id,
                    'original_floor_user_name' => $ov->originalFloorUser?->name,
                    'replacement_floor_user_id' => $ov->replacement_floor_user_id,
                    'replacement_floor_user_name' => $ov->replacementFloorUser?->name,
                    'assigned_by_name' => $ov->assignedBy?->name,
                    'reason' => $ov->reason,
                ])->values()->all(),
                'pending_floor_leaves' => $pendingFloorLeaves,
                'uncovered_floor_leaves' => $uncovered,
                'floor_incharges' => $floorUsers->map(static fn (User $u): array => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'campus_id' => $u->campus_id,
                    'campus_code' => $u->campus?->code,
                    'building_id' => $u->assigned_building_id,
                    'building_code' => $u->assignedBuilding?->code,
                    'assigned_floor' => $u->assigned_floor ?: 'ALL',
                ])->values()->all(),
            ],
        ]);
    }

    public function storeFloorCoverage(Request $request): JsonResponse
    {
        $actor = $request->user()->loadMissing('assignedBuildings');
        $data = $request->validate([
            'coverage_date' => ['required', 'date_format:Y-m-d'],
            'building_id' => ['required', 'integer', 'exists:buildings,id'],
            'floor_label' => ['required', 'string', 'max:64'],
            'original_floor_user_id' => ['required', 'integer', 'exists:users,id'],
            'replacement_floor_user_id' => ['required', 'integer', 'different:original_floor_user_id', 'exists:users,id'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $building = Building::query()->findOrFail((int) $data['building_id']);
        $isAdmin = $actor->isSuperAdmin() || $actor->role === UserRole::ADMIN_HEAD;
        if (! $isAdmin) {
            $wingId = $actor->wingRestrictedCampusId();
            $allowedBiBuildings = $actor->isBuildingIncharge()
                ? array_values(array_unique(array_merge(
                    $actor->assignedBuildingIds(),
                    $this->leaveService->coveringBuildingIdsForIncharge($actor, $data['coverage_date']),
                )))
                : [];
            $isBi = $actor->isBuildingIncharge() && in_array($building->id, $allowedBiBuildings, true);
            $isWingAdmin = $wingId !== null && (int) $building->campus_id === $wingId && $actor->hasPermission('ocs_scheduler');
            if (! $isBi && ! $isWingAdmin) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: only the assigned Building Incharge, Wing Admin, or Super Admin can assign floor replacements.',
                ], 403);
            }
        }

        $origUser = User::query()->with('assignedBuilding')->findOrFail((int) $data['original_floor_user_id']);
        $replUser = User::query()->with(['assignedBuilding', 'pushSubscriptions'])->findOrFail((int) $data['replacement_floor_user_id']);

        if ($origUser->role !== UserRole::FLOOR_INCHARGE || $replUser->role !== UserRole::FLOOR_INCHARGE) {
            return response()->json([
                'success' => false,
                'message' => 'Both original and replacement users must be Floor Incharge accounts.',
            ], 422);
        }

        if (! $isAdmin) {
            $origCampusId = $origUser->campus_id ?? $origUser->assignedBuilding?->campus_id;
            $replCampusId = $replUser->campus_id ?? $replUser->assignedBuilding?->campus_id;
            if (
                $origCampusId === null
                || (int) $origCampusId !== (int) $building->campus_id
                || $replCampusId === null
                || (int) $replCampusId !== (int) $building->campus_id
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: original and replacement Floor Incharges must belong to the same wing/campus.',
                ], 403);
            }
        }

        $override = $this->leaveService->assignFloorReplacement(
            coverageDate: $data['coverage_date'],
            building: $building,
            floorLabel: $data['floor_label'],
            originalFloorUser: $origUser,
            replacementFloorUser: $replUser,
            assignedBy: $actor,
            reason: $data['reason'] ?? null,
        );

        return response()->json([
            'success' => true,
            'message' => "{$replUser->name} assigned to cover {$building->code} ({$override->floor_label}) on {$data['coverage_date']}.",
            'data' => $override,
        ], 201);
    }

    public function flagUncoveredFloors(Request $request): JsonResponse
    {
        $actor = $request->user()->loadMissing('assignedBuildings');
        if (! $actor->isSuperAdmin() && $actor->role !== UserRole::ADMIN_HEAD && ! $actor->isBuildingIncharge()) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        $date = (string) $request->input('date', now('Asia/Kolkata')->toDateString());
        if (! Carbon::canBeCreatedFromFormat($date, 'Y-m-d')) {
            $date = now('Asia/Kolkata')->toDateString();
        }

        $isAdmin = $actor->isSuperAdmin() || $actor->role === UserRole::ADMIN_HEAD;
        $onlyBuildingIds = (! $isAdmin && $actor->isBuildingIncharge()) ? $actor->assignedBuildingIds() : null;
        $onlyCampusId = ! $isAdmin ? $actor->wingRestrictedCampusId() : null;

        $flagged = $this->leaveService->flagUncoveredFloorsForBuildingIncharge(
            date: $date,
            actor: $actor,
            onlyBuildingIds: $onlyBuildingIds,
            onlyCampusId: $onlyCampusId,
        );

        return response()->json([
            'success' => true,
            'message' => $flagged > 0
                ? "Issued {$flagged} alert(s) to Building Incharge(s) for uncovered floor leave(s)."
                : 'All Floor Incharges on leave already have replacement coverage.',
            'data' => ['flagged_count' => $flagged],
        ]);
    }

    public function storeStaffCoverage(Request $request): JsonResponse
    {
        $actor = $request->user();
        $data = $request->validate([
            'coverage_date' => ['required', 'date_format:Y-m-d'],
            'role_type' => ['required', 'string', Rule::in(['OCS_SCHEDULER', 'BUILDING_INCHARGE'])],
            'campus_id' => ['required', 'integer', 'exists:campuses,id'],
            'building_id' => ['nullable', 'integer', 'exists:buildings,id'],
            'original_user_id' => ['required', 'integer', 'exists:users,id'],
            'replacement_user_id' => ['required', 'integer', 'different:original_user_id', 'exists:users,id'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $isAdmin = $actor->isSuperAdmin() || $actor->role === UserRole::ADMIN_HEAD;
        $wingId = $actor->wingRestrictedCampusId();
        if (! $isAdmin && ($wingId === null || $wingId !== (int) $data['campus_id'])) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Super Admin, Academic Head, or assigned Wing Admin can delegate scheduler/building cover.',
            ], 403);
        }

        $campus = Campus::query()->findOrFail((int) $data['campus_id']);
        $building = ! empty($data['building_id']) ? Building::query()->findOrFail((int) $data['building_id']) : null;
        if ($building !== null && (int) $building->campus_id !== (int) $campus->id) {
            return response()->json([
                'success' => false,
                'message' => 'Selected Building does not belong to the specified Campus.',
            ], 422);
        }

        $origUser = User::query()->findOrFail((int) $data['original_user_id']);
        $replUser = User::query()->with('pushSubscriptions')->findOrFail((int) $data['replacement_user_id']);

        if ($origUser->role === UserRole::PLATFORM_OWNER || $origUser->role === UserRole::TEACHER) {
            return response()->json([
                'success' => false,
                'message' => 'Select a Scheduler, Building Incharge, or Admin account as the original staff member.',
            ], 422);
        }

        if (! $replUser->is_active || $replUser->role === UserRole::TEACHER || $replUser->role === UserRole::PLATFORM_OWNER) {
            return response()->json([
                'success' => false,
                'message' => 'Select an active Scheduler, Building Incharge, or Admin user as covering backup.',
            ], 422);
        }

        if (! $isAdmin) {
            if (
                $origUser->isSuperAdmin()
                || ! $origUser->isVisibleInCampus((int) $campus->id)
                || $replUser->isSuperAdmin()
                || ! $replUser->isVisibleInCampus((int) $campus->id)
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Admin can delegate coverage only between non-Super-Admin staff visible in their assigned wing.',
                ], 403);
            }
        }

        $override = $this->leaveService->assignStaffReplacement(
            coverageDate: $data['coverage_date'],
            roleType: $data['role_type'],
            campus: $campus,
            building: $building,
            originalUser: $origUser,
            replacementUser: $replUser,
            assignedBy: $actor,
            reason: $data['reason'] ?? null,
        );

        return response()->json([
            'success' => true,
            'message' => "{$replUser->name} assigned to cover {$origUser->name} ({$campus->code}) on {$data['coverage_date']}.",
            'data' => $override,
        ], 201);
    }

    public function deactivateStaffCoverage(Request $request, StaffCoverageOverride $override): JsonResponse
    {
        $actor = $request->user();
        $isAdmin = $actor->isSuperAdmin() || $actor->role === UserRole::ADMIN_HEAD;
        $wingId = $actor->wingRestrictedCampusId();
        if (! $isAdmin && ($wingId === null || $wingId !== (int) $override->campus_id)) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        $override->update(['is_active' => false]);

        return response()->json([
            'success' => true,
            'message' => 'Staff coverage delegation deactivated (audit history retained).',
        ]);
    }

    public function myLeaves(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing('faculty');
        if ($user->isSupportOwner()) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        $leaves = FacultyLeave::query()
            ->with(['approvedBy:id,name', 'replacementUser:id,name'])
            ->where(function ($q) use ($user): void {
                $q->where('user_id', $user->id)
                    ->when($user->faculty !== null, fn ($fq) => $fq->orWhere('faculty_id', $user->faculty->id));
            })
            ->orderByDesc('leave_date')
            ->orderByDesc('id')
            ->limit(60)
            ->get();

        $today = now('Asia/Kolkata')->toDateString();
        $coveringWings = Schema::hasTable('staff_coverage_overrides')
            ? StaffCoverageOverride::query()
                ->with(['campus:id,code,name', 'originalUser:id,name'])
                ->where('replacement_user_id', $user->id)
                ->where('is_active', true)
                ->tap(fn ($q) => DateFilter::gte($q, 'coverage_date', $today))
                ->orderBy('coverage_date')
                ->get()
            : collect();

        return response()->json([
            'success' => true,
            'data' => [
                'leaves' => $leaves->map(fn (FacultyLeave $l): array => [
                    'id' => $l->id,
                    'leave_date' => $l->leave_date->toDateString(),
                    'leave_type' => $l->leave_type,
                    'leave_scope' => $l->leave_scope ?: 'FULL_DAY',
                    'scope_label' => $l->scopeLabel(),
                    'start_time' => $l->start_time ? substr((string) $l->start_time, 0, 5) : null,
                    'end_time' => $l->end_time ? substr((string) $l->end_time, 0, 5) : null,
                    'status' => $l->status,
                    'source' => $l->source,
                    'reason' => $l->reason,
                    'decision_note' => $l->decision_note,
                    'replacement_user_name' => $l->replacementUser?->name,
                    'approved_by_name' => $l->approvedBy?->name,
                ])->values()->all(),
                'covering_assignments' => $coveringWings->map(static fn (StaffCoverageOverride $ov): array => [
                    'id' => $ov->id,
                    'coverage_date' => $ov->coverage_date->toDateString(),
                    'role_type' => $ov->role_type,
                    'campus_id' => $ov->campus_id,
                    'campus_code' => $ov->campus?->code,
                    'campus_name' => $ov->campus?->name,
                    'original_user_name' => $ov->originalUser?->name,
                ])->values()->all(),
            ],
        ]);
    }

    public function storeMyLeave(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing('faculty');
        if ($user->isSupportOwner()) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        $data = $request->validate([
            'from_date' => ['required_without:leave_date', 'nullable', 'date_format:Y-m-d'],
            'leave_date' => ['required_without:from_date', 'nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d'],
            'leave_type' => ['required', 'string', Rule::in(['CL', 'SL', 'EL', 'LWP', 'HALF_CL', 'OTHER'])],
            'leave_scope' => ['sometimes', 'string', Rule::in(['FULL_DAY', 'HALF_FIRST', 'HALF_SECOND', 'CUSTOM_WINDOW'])],
            'start_time' => ['nullable', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i', 'after:start_time'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $fromDate = (string) ($data['from_date'] ?? $data['leave_date']);
        $toDate = (string) ($data['to_date'] ?? $fromDate);
        $autoApprove = $user->isSuperAdmin() || $user->role === UserRole::ADMIN_HEAD;

        $created = $this->leaveService->createLeavesForRange(
            faculty: $user->faculty,
            targetUser: $user,
            fromDate: $fromDate,
            toDate: $toDate,
            actor: $user,
            attrs: [
                'leave_type' => $data['leave_type'],
                'leave_scope' => $data['leave_scope'] ?? (($data['leave_type'] === 'HALF_CL') ? 'HALF_FIRST' : 'FULL_DAY'),
                'start_time' => $data['start_time'] ?? null,
                'end_time' => $data['end_time'] ?? null,
                'status' => $autoApprove ? 'APPROVED' : 'PENDING',
                'source' => 'SELF_REQUEST',
                'reason' => $data['reason'],
                'requested_by_user_id' => $user->id,
            ],
        );

        return response()->json([
            'success' => true,
            'message' => $autoApprove
                ? 'Leave recorded across '.$created->count().' day(s).'
                : 'Leave request submitted across '.$created->count().' day(s) for Academic Head / Wing review.',
            'data' => [
                'leaves' => $created->values(),
            ],
        ], 201);
    }

    // -------------------------------------------------------------------------
    // Scheduler Publish Compliance & Post-Cutoff Audit Logs
    // -------------------------------------------------------------------------

    public function schedulerCompliance(Request $request): JsonResponse
    {
        if (! Schema::hasTable('scheduler_compliance_logs')) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $wingCampusId = $request->user()->wingRestrictedCampusId();
        $campusId = $wingCampusId ?? ($request->filled('campus_id') ? (int) $request->query('campus_id') : null);
        $dateFrom = $request->filled('date_from') ? (string) $request->query('date_from') : now('Asia/Kolkata')->subDays(14)->toDateString();
        $dateTo = $request->filled('date_to') ? (string) $request->query('date_to') : now('Asia/Kolkata')->addDays(1)->toDateString();

        $logs = SchedulerComplianceLog::query()
            ->with(['campus:id,code,name', 'actor:id,name'])
            ->when($campusId !== null && $campusId > 0, fn ($q) => $q->where('campus_id', $campusId))
            ->tap(fn ($q) => DateFilter::range($q, 'schedule_date', $dateFrom, $dateTo))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        $report = app(\App\Services\SchedulerSubmissionReportService::class)->buildReport(
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            campusId: $campusId,
            viewer: $request->user(),
        );

        return response()->json([
            'success' => true,
            'report' => $report,
            'data' => $logs->map(static fn (SchedulerComplianceLog $log): array => [
                'id' => $log->id,
                'campus_id' => $log->campus_id,
                'campus_code' => $log->campus?->code,
                'campus_name' => $log->campus?->name,
                'schedule_date' => $log->schedule_date->toDateString(),
                'cutoff_time' => $log->cutoff_time,
                'event_type' => $log->event_type,
                'submission_status' => $log->submission_status,
                'variance_minutes' => $log->variance_minutes,
                'submitted_at_ist' => $log->submitted_at_ist,
                'actor_name' => $log->actor?->name,
                'details' => $log->details,
                'occurred_at' => $log->occurred_at?->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').' IST',
            ])->values()->all(),
        ]);
    }

    // -------------------------------------------------------------------------
    // Birthdays Roster (Today + Next 7 Days)
    // -------------------------------------------------------------------------

    public function birthdays(Request $request): JsonResponse
    {
        $wingCampusId = $request->user()->wingRestrictedCampusId();
        $today = now('Asia/Kolkata')->startOfDay();
        $upcomingMap = [];
        for ($i = 0; $i <= 7; $i++) {
            $d = $today->copy()->addDays($i);
            $upcomingMap[$d->format('m-d')] = $i;
        }

        $items = [];
        $seenKeys = [];

        $faculties = Faculty::query()
            ->excludeAdminAccounts()
            ->with('homeCampus:id,code')
            ->whereNotNull('date_of_birth')
            ->when($wingCampusId !== null, fn ($q) => $q->where('home_campus_id', $wingCampusId))
            ->get(['id', 'user_id', 'faculty_code', 'name', 'home_campus_id', 'date_of_birth']);

        foreach ($faculties as $fac) {
            if ($fac->date_of_birth === null) {
                continue;
            }
            $md = $fac->date_of_birth->format('m-d');
            if (! array_key_exists($md, $upcomingMap)) {
                continue;
            }
            $key = $fac->user_id ? "u:{$fac->user_id}" : "f:{$fac->id}";
            $seenKeys[$key] = true;
            $items[] = [
                'id' => $key,
                'kind' => 'FACULTY',
                'name' => $fac->name,
                'code' => $fac->faculty_code,
                'role' => 'TEACHER',
                'campus_code' => $fac->homeCampus?->code,
                'birth_day_label' => $fac->date_of_birth->format('d M'),
                'days_away' => $upcomingMap[$md],
                'is_today' => $upcomingMap[$md] === 0,
            ];
        }

        $users = User::query()
            ->with('campus:id,code')
            ->where('is_active', true)
            ->where('role', '!=', UserRole::PLATFORM_OWNER->value)
            ->whereNotNull('date_of_birth')
            ->when($wingCampusId !== null, fn ($q) => $q->where('campus_id', $wingCampusId))
            ->get(['id', 'name', 'role', 'campus_id', 'date_of_birth']);

        foreach ($users as $u) {
            if ($u->date_of_birth === null || isset($seenKeys["u:{$u->id}"])) {
                continue;
            }
            $md = $u->date_of_birth->format('m-d');
            if (! array_key_exists($md, $upcomingMap)) {
                continue;
            }
            $items[] = [
                'id' => "u:{$u->id}",
                'kind' => 'STAFF',
                'name' => $u->name,
                'code' => null,
                'role' => $u->role->value,
                'campus_code' => $u->campus?->code,
                'birth_day_label' => $u->date_of_birth->format('d M'),
                'days_away' => $upcomingMap[$md],
                'is_today' => $upcomingMap[$md] === 0,
            ];
        }

        usort($items, static fn (array $a, array $b): int => [$a['days_away'], $a['name']] <=> [$b['days_away'], $b['name']]);

        return response()->json([
            'success' => true,
            'data' => [
                'today_date' => $today->toDateString(),
                'today_count' => count(array_filter($items, static fn (array $x): bool => $x['is_today'])),
                'items' => $items,
            ],
        ]);
    }
}
