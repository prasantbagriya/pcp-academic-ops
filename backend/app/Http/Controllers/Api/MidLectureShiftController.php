<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FacultyDprTask;
use App\Models\SegmentEodSubmission;
use App\Models\SlotShiftEvent;
use App\Services\EffectiveSegmentResolver;
use App\Services\MidLectureShiftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

final class MidLectureShiftController extends Controller
{
    public function __construct(private readonly MidLectureShiftService $shiftService) {}

    public function index(Request $request): JsonResponse
    {
        $date = trim((string) $request->query('date', now('Asia/Kolkata')->toDateString()));
        if (! Carbon::canBeCreatedFromFormat($date, 'Y-m-d')) {
            $date = now('Asia/Kolkata')->toDateString();
        }
        $campusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;

        return response()->json([
            'success' => true,
            'data' => [
                'date' => $date,
                'events' => $this->shiftService->listForDate($date, $campusId, $request->user()),
            ],
        ]);
    }

    public function availableTeachers(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'campus_id' => ['required', 'integer', 'exists:campuses,id'],
            'exclude_task_id' => ['nullable', 'integer', 'exists:faculty_dpr_tasks,id'],
        ]);

        $user = $request->user();
        if (! MidLectureShiftService::canActorShiftTeachers($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Academic Head or Super Admin can shift teachers mid-lecture.',
            ], 403);
        }
        $wingIds = $user->wingRestrictedCampusIds();
        $campusId = (int) $validated['campus_id'];
        if ($wingIds !== null && ! in_array($campusId, $wingIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can inspect teacher availability only inside their assigned wing(s).',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'teachers' => $this->shiftService->availableTeachers(
                    date: (string) $validated['date'],
                    startTime: (string) $validated['start_time'],
                    endTime: (string) $validated['end_time'],
                    campusId: $campusId,
                    excludeTaskId: isset($validated['exclude_task_id']) ? (int) $validated['exclude_task_id'] : null,
                    actor: $user,
                ),
            ],
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        if (! MidLectureShiftService::canActorShiftTeachers($request->user())) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Academic Head or Super Admin can shift teachers mid-lecture.',
            ], 403);
        }
        $validated = $this->validateShiftPayload($request);
        $result = $this->shiftService->preview($validated, $request->user());
        if (! ($result['ok'] ?? false)) {
            return response()->json([
                'success' => false,
                'message' => $result['message'] ?? 'Unable to preview shift.',
            ], (int) ($result['status'] ?? 422));
        }

        unset($result['_internal'], $result['ok'], $result['status']);

        return response()->json([
            'success' => true,
            'data' => $result,
        ]);
    }

    public function execute(Request $request): JsonResponse
    {
        if (! MidLectureShiftService::canActorShiftTeachers($request->user())) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Academic Head or Super Admin can shift teachers mid-lecture.',
            ], 403);
        }
        $validated = $this->validateShiftPayload($request);
        $result = $this->shiftService->execute($validated, $request->user());
        if (! ($result['ok'] ?? false)) {
            return response()->json([
                'success' => false,
                'message' => $result['message'] ?? 'Unable to apply shift.',
                'data' => $result['data'] ?? null,
            ], (int) ($result['status'] ?? 422));
        }

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'data' => $result['data'],
        ], (int) ($result['status'] ?? 201));
    }

    public function reverse(Request $request, SlotShiftEvent $shiftEvent): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $result = $this->shiftService->reverse($shiftEvent, $request->user(), trim((string) $validated['reason']));
        if (! ($result['ok'] ?? false)) {
            return response()->json([
                'success' => false,
                'message' => $result['message'] ?? 'Unable to reverse shift.',
            ], (int) ($result['status'] ?? 422));
        }

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'data' => $result['data'],
        ]);
    }

    public function submitSegmentEod(Request $request, FacultyDprTask $task): JsonResponse
    {
        if (! EffectiveSegmentResolver::hasSchema() || ! Schema::hasTable('segment_eod_submissions')) {
            return response()->json(['success' => false, 'message' => 'Segment EOD table not available yet.'], 503);
        }

        $validated = $request->validate([
            'segment_id' => ['required', 'integer', 'exists:faculty_dpr_task_segments,id'],
            'eod_status' => ['required', 'string', Rule::in(['COMPLETED', 'IN_PROCESS', 'PENDING', 'NOT_COMPLETED', 'PARTIAL', 'HOLD', 'NOT_TAKEN'])],
            'topic_taught' => ['nullable', 'string', 'max:1000'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        $normalizedEodStatus = match ($validated['eod_status']) {
            'PARTIAL' => 'IN_PROCESS',
            'HOLD' => 'PENDING',
            'NOT_TAKEN' => 'NOT_COMPLETED',
            default => $validated['eod_status'],
        };

        $user = $request->user()->loadMissing('faculty');
        $segment = $task->activeSegments()->whereKey((int) $validated['segment_id'])->first();
        if ($segment === null) {
            return response()->json(['success' => false, 'message' => 'Active shift segment not found on this task.'], 404);
        }

        $isAdmin = $user->isSuperAdmin() || $user->isAdminHead();
        $isOwner = $user->faculty !== null && (int) $user->faculty->id === (int) $segment->assigned_faculty_id;
        if (! $isAdmin && ! $isOwner) {
            return response()->json(['success' => false, 'message' => 'Forbidden: only the assigned teacher for this segment can submit EOD progress.'], 403);
        }

        $facId = $segment->assigned_faculty_id ?? $user->faculty?->id;
        if ($facId === null) {
            return response()->json(['success' => false, 'message' => 'No faculty assigned to this segment.'], 422);
        }

        $sub = SegmentEodSubmission::query()->updateOrCreate(
            [
                'segment_id' => $segment->id,
                'faculty_id' => $facId,
            ],
            [
                'dpr_task_id' => $task->id,
                'eod_status' => $normalizedEodStatus,
                'topic_taught' => $validated['topic_taught'] ?? null,
                'remarks' => $validated['remarks'] ?? null,
                'submitted_at' => now(),
                'submitted_by_user_id' => $user->id,
            ],
        );

        return response()->json([
            'success' => true,
            'message' => 'Segment EOD progress saved.',
            'data' => $sub,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateShiftPayload(Request $request): array
    {
        return $request->validate([
            'primary_dpr_task_id' => ['required', 'integer', 'exists:faculty_dpr_tasks,id'],
            'effective_time' => ['nullable', 'date_format:H:i'],
            'incoming_faculty_id' => ['nullable', 'integer', 'exists:faculty,id'],
            'reason_code' => ['nullable', 'string', Rule::in(SlotShiftEvent::REASON_CODES)],
            'reason_note' => ['nullable', 'string', 'max:500'],
            'outgoing_disposition' => ['nullable', 'string', Rule::in(['RELEASED_FREE', 'SHIFTED_TO_TASK', 'ASSIGNED_NEW_DUTY', 'MARKED_LEAVE', 'EMERGENCY_EXIT', 'CANCELLED'])],
            'outgoing_target_dpr_task_id' => ['nullable', 'integer', 'exists:faculty_dpr_tasks,id'],
            'outgoing_note' => ['nullable', 'string', 'max:255'],
            'create_leave_entry' => ['sometimes', 'boolean'],
            'displacements' => ['sometimes', 'array', 'max:20'],
            'displacements.*.dpr_task_id' => ['required_with:displacements', 'integer', 'exists:faculty_dpr_tasks,id'],
            'displacements.*.handoff_mode' => ['nullable', 'string', Rule::in(['FULL_REMAINDER', 'OVERLAP_ONLY'])],
            'displacements.*.resolution' => ['nullable', 'string', Rule::in(['SWAP_WITH_OUTGOING', 'ASSIGN_TEACHER', 'SELF_STUDY', 'CANCEL_REMAINDER', 'MOVE_TO_SLOT', 'ADJUST_FORWARD'])],
            'displacements.*.replacement_faculty_id' => ['nullable', 'integer', 'exists:faculty,id'],
            'displacements.*.target_dpr_task_id' => ['nullable', 'integer', 'exists:faculty_dpr_tasks,id'],
            'displacements.*.extend_start_time' => ['nullable', 'date_format:H:i'],
            'displacements.*.extend_end_time' => ['nullable', 'date_format:H:i'],
            'displacements.*.note' => ['nullable', 'string', 'max:255'],
        ]);
    }
}
