<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\AuditTrail;
use App\Models\Batch;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\OperationalPolicy;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\TaskTypeOption;
use App\Models\User;
use App\Services\AdminActionOtpService;
use App\Support\DateFilter;
use App\Support\ListPagination;
use App\Support\RoomFloorResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class InfrastructureController extends Controller
{
    public function __construct(
        private readonly AdminActionOtpService $actionOtpService,
    ) {}

    public function campusesIndex(Request $request): JsonResponse
    {
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $search = strtolower(trim((string) $request->query('search', '')));

        $divisionCounts = OcsDivision::query()->selectRaw('campus_id, COUNT(*) as cnt')->groupBy('campus_id')->pluck('cnt', 'campus_id');
        $buildingCounts = Building::query()->selectRaw('campus_id, COUNT(*) as cnt')->groupBy('campus_id')->pluck('cnt', 'campus_id');
        $roomCounts = Room::query()->selectRaw('campus_id, COUNT(*) as cnt')->groupBy('campus_id')->pluck('cnt', 'campus_id');
        $batchCounts = Batch::query()->selectRaw('campus_id, COUNT(*) as cnt')->groupBy('campus_id')->pluck('cnt', 'campus_id');

        $wingManagers = User::query()
            ->where('is_active', true)
            ->whereIn('role', [UserRole::ACADEMIC_HEAD->value, UserRole::ADMIN_HEAD->value, UserRole::SCHEDULER->value])
            ->whereNotNull('campus_id')
            ->orderBy('id')
            ->get(['id', 'name', 'phone', 'email', 'role', 'campus_id']);

        $campuses = Campus::query()
            ->with('academicHeadUser:id,name,phone,email')
            ->when($wingCampusIds !== null, fn ($q) => $q->whereIn('id', $wingCampusIds))
            ->orderByDesc('is_active')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->filter(function (Campus $c) use ($search): bool {
                if ($search === '') {
                    return true;
                }

                return str_contains(
                    strtolower("{$c->code} {$c->name} {$c->short_name}"),
                    $search,
                );
            })
            ->map(function (Campus $c) use ($divisionCounts, $buildingCounts, $roomCounts, $batchCounts, $wingManagers): array {
                $noticeProfile = $c->effectiveNoticeProfile($wingManagers);

                return [
                    'id' => $c->id,
                    'code' => $c->code,
                    'name' => $c->name,
                    'short_name' => $c->short_name,
                    'is_active' => (bool) $c->is_active,
                    'sort_order' => (int) $c->sort_order,
                    'academic_head_user_id' => $c->academic_head_user_id,
                    'academic_head_name' => $c->academic_head_name,
                    'academic_head_phone' => $c->academic_head_phone,
                    'wing_address' => $c->wing_address,
                    'wing_contact_email' => $c->wing_contact_email,
                    'wing_website' => $c->wing_website,
                    'effective_academic_head_name' => $noticeProfile['academic_head_name'],
                    'effective_academic_head_phone' => $noticeProfile['academic_head_phone'],
                    'effective_wing_address' => $noticeProfile['wing_address'],
                    'effective_wing_contact_email' => $noticeProfile['wing_contact_email'],
                    'effective_wing_website' => $noticeProfile['wing_website'],
                    'lunch_window_start' => $c->lunch_window_start,
                    'lunch_window_end' => $c->lunch_window_end,
                    'mid_break_max_minutes' => $c->mid_break_max_minutes,
                    'lunch_break_late_alert_minutes' => $c->lunch_break_late_alert_minutes,
                    'divisions_count' => (int) ($divisionCounts[$c->id] ?? 0),
                    'buildings_count' => (int) ($buildingCounts[$c->id] ?? 0),
                    'rooms_count' => (int) ($roomCounts[$c->id] ?? 0),
                    'batches_count' => (int) ($batchCounts[$c->id] ?? 0),
                ];
            })
            ->values()
            ->all();

        $paginated = ListPagination::slice($campuses, $request, 20);

        return response()->json([
            'success' => true,
            'data' => [
                'campuses' => $paginated['items'],
                'meta' => $paginated['meta'],
            ],
        ]);
    }

    public function storeCampus(Request $request): JsonResponse
    {
        if ($request->user()->wingRestrictedCampusIds() !== null) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Super Admin can create new Campuses / Wings.',
            ], 403);
        }

        $request->merge(['code' => strtoupper(trim((string) $request->input('code', '')))]);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:16', Rule::unique('campuses', 'code')],
            'name' => ['required', 'string', 'max:120'],
            'short_name' => ['nullable', 'string', 'max:32'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
            'academic_head_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'academic_head_name' => ['nullable', 'string', 'max:120'],
            'academic_head_phone' => ['nullable', 'string', 'max:32'],
            'wing_address' => ['nullable', 'string', 'max:220'],
            'wing_contact_email' => ['nullable', 'string', 'max:120'],
            'wing_website' => ['nullable', 'string', 'max:120'],
        ]);

        $shortName = trim((string) ($validated['short_name'] ?? ''));
        if ($shortName === '') {
            $shortName = $validated['code'];
        }

        $campus = DB::transaction(function () use ($request, $validated, $shortName): Campus {
            $c = Campus::query()->create([
                'code' => $validated['code'],
                'name' => trim($validated['name']),
                'short_name' => $shortName,
                'is_active' => (bool) ($validated['is_active'] ?? true),
                'sort_order' => (int) ($validated['sort_order'] ?? 20),
                'academic_head_user_id' => $validated['academic_head_user_id'] ?? null,
                'academic_head_name' => isset($validated['academic_head_name']) && trim((string) $validated['academic_head_name']) !== '' ? trim((string) $validated['academic_head_name']) : null,
                'academic_head_phone' => isset($validated['academic_head_phone']) && trim((string) $validated['academic_head_phone']) !== '' ? trim((string) $validated['academic_head_phone']) : null,
                'wing_address' => isset($validated['wing_address']) && trim((string) $validated['wing_address']) !== '' ? trim((string) $validated['wing_address']) : null,
                'wing_contact_email' => isset($validated['wing_contact_email']) && trim((string) $validated['wing_contact_email']) !== '' ? trim((string) $validated['wing_contact_email']) : null,
                'wing_website' => isset($validated['wing_website']) && trim((string) $validated['wing_website']) !== '' ? trim((string) $validated['wing_website']) : null,
            ]);

            $this->recordAudit($request->user()->id, 'Campus', $c->id, 'CREATE_CAMPUS', null, $c->toArray());

            return $c;
        });

        return response()->json([
            'success' => true,
            'message' => "Campus '{$campus->code}' created.",
            'data' => ['campus' => $campus],
        ], 201);
    }

    public function updateCampus(Request $request, Campus $campus): JsonResponse
    {
        if ($request->user()->wingRestrictedCampusIds() !== null) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Super Admin can update Campuses / Wings.',
            ], 403);
        }

        if ($request->filled('code')) {
            $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);
        }

        $validated = $request->validate([
            'code' => ['sometimes', 'required', 'string', 'max:16', Rule::unique('campuses', 'code')->ignore($campus->id)],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'short_name' => ['sometimes', 'nullable', 'string', 'max:32'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999'],
            'academic_head_user_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'academic_head_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'academic_head_phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'wing_address' => ['sometimes', 'nullable', 'string', 'max:220'],
            'wing_contact_email' => ['sometimes', 'nullable', 'string', 'max:120'],
            'wing_website' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);

        if ((bool) $campus->is_active && array_key_exists('is_active', $validated) && ! (bool) $validated['is_active']) {
            $otpError = $this->actionOtpService->verifyRequest($request, $request->user(), 'DEACTIVATE', 'CAMPUS', $campus->id);
            if ($otpError !== null) {
                return $otpError;
            }
        }

        $oldValues = $campus->toArray();
        $nextCode = $validated['code'] ?? $campus->code;
        $nextShort = array_key_exists('short_name', $validated)
            ? (trim((string) ($validated['short_name'] ?? '')) ?: $nextCode)
            : $campus->short_name;

        $nullableStr = static fn (string $k, ?string $fallback) => array_key_exists($k, $validated)
            ? (trim((string) ($validated[$k] ?? '')) ?: null)
            : $fallback;

        $campus->update([
            'code' => $nextCode,
            'name' => isset($validated['name']) ? trim($validated['name']) : $campus->name,
            'short_name' => $nextShort,
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : $campus->is_active,
            'sort_order' => array_key_exists('sort_order', $validated) ? (int) ($validated['sort_order'] ?? $campus->sort_order) : $campus->sort_order,
            'academic_head_user_id' => array_key_exists('academic_head_user_id', $validated) ? $validated['academic_head_user_id'] : $campus->academic_head_user_id,
            'academic_head_name' => $nullableStr('academic_head_name', $campus->academic_head_name),
            'academic_head_phone' => $nullableStr('academic_head_phone', $campus->academic_head_phone),
            'wing_address' => $nullableStr('wing_address', $campus->wing_address),
            'wing_contact_email' => $nullableStr('wing_contact_email', $campus->wing_contact_email),
            'wing_website' => $nullableStr('wing_website', $campus->wing_website),
        ]);

        $this->recordAudit($request->user()->id, 'Campus', $campus->id, 'UPDATE_CAMPUS', $oldValues, $campus->fresh()->toArray());

        return response()->json([
            'success' => true,
            'message' => "Campus '{$campus->code}' updated.",
            'data' => ['campus' => $campus->fresh()],
        ]);
    }

    public function destroyCampus(Request $request, Campus $campus): JsonResponse
    {
        if ($request->user()->wingRestrictedCampusIds() !== null) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Super Admin can archive or delete Campuses / Wings.',
            ], 403);
        }

        $otpError = $this->actionOtpService->verifyRequest($request, $request->user(), 'DELETE', 'CAMPUS', $campus->id);
        if ($otpError !== null) {
            return $otpError;
        }

        $linked = Building::query()->where('campus_id', $campus->id)->count()
            + OcsDivision::query()->where('campus_id', $campus->id)->count()
            + Batch::query()->where('campus_id', $campus->id)->count()
            + User::query()->where('campus_id', $campus->id)->count()
            + Faculty::query()->where('home_campus_id', $campus->id)->count()
            + OcsSlot::query()->where(fn ($q) => $q->where('campus_id', $campus->id)->orWhere('execution_campus_id', $campus->id))->count()
            + FacultyDprTask::query()->where(fn ($q) => $q->where('campus_id', $campus->id)->orWhere('credit_campus_id', $campus->id))->count();

        if ($linked > 0) {
            $oldValues = $campus->toArray();
            $campus->update(['is_active' => false]);
            $this->recordAudit($request->user()->id, 'Campus', $campus->id, 'ARCHIVE_CAMPUS', $oldValues, ['is_active' => false]);

            return response()->json([
                'success' => true,
                'archived' => true,
                'message' => "Campus '{$campus->code}' has {$linked} linked record(s), so it was deactivated instead of deleted. All past data remains saved.",
            ]);
        }

        $oldValues = $campus->toArray();
        $code = $campus->code;
        $campusId = $campus->id;
        $campus->delete();

        $this->recordAudit($request->user()->id, 'Campus', $campusId, 'DELETE_CAMPUS', $oldValues, null);

        return response()->json([
            'success' => true,
            'archived' => false,
            'message' => "Campus '{$code}' removed.",
        ]);
    }

    public function divisionsIndex(Request $request): JsonResponse
    {
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;
        if ($wingCampusIds !== null && $requestedCampusId !== null && $requestedCampusId > 0 && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Wing Admin access is restricted to your assigned wing(s).'], 403);
        }
        $campusIds = ($requestedCampusId !== null && $requestedCampusId > 0) ? [$requestedCampusId] : $wingCampusIds;
        $search = strtolower(trim((string) $request->query('search', '')));

        $batchCounts = Batch::query()
            ->whereNotNull('ocs_division_id')
            ->when($campusIds !== null, fn ($q) => $q->whereIn('campus_id', $campusIds))
            ->selectRaw('ocs_division_id, COUNT(*) as cnt')
            ->groupBy('ocs_division_id')
            ->pluck('cnt', 'ocs_division_id');
        $slotCounts = OcsSlot::query()
            ->when($campusIds !== null, fn ($q) => $q->whereIn('campus_id', $campusIds))
            ->selectRaw('ocs_division_id, COUNT(*) as cnt')
            ->groupBy('ocs_division_id')
            ->pluck('cnt', 'ocs_division_id');

        $divisions = OcsDivision::query()
            ->with('campus:id,code,name')
            ->when($campusId !== null && $campusId > 0, fn ($q) => $q->where('campus_id', $campusId))
            ->orderByDesc('is_active')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->filter(function (OcsDivision $d) use ($search): bool {
                if ($search === '') {
                    return true;
                }

                return str_contains(
                    strtolower("{$d->code} {$d->name} {$d->stream} {$d->campus?->code} {$d->campus?->name}"),
                    $search,
                );
            })
            ->map(fn (OcsDivision $d): array => [
                'id' => $d->id,
                'campus_id' => $d->campus_id,
                'campus_code' => $d->campus?->code,
                'campus_name' => $d->campus?->name,
                'code' => $d->code,
                'name' => $d->name,
                'stream' => $d->stream,
                'is_active' => (bool) ($d->is_active ?? true),
                'sort_order' => (int) $d->sort_order,
                'batches_count' => (int) ($batchCounts[$d->id] ?? 0),
                'slots_count' => (int) ($slotCounts[$d->id] ?? 0),
            ])
            ->values()
            ->all();

        $paginated = ListPagination::slice($divisions, $request, 20);

        return response()->json([
            'success' => true,
            'data' => [
                'divisions' => $paginated['items'],
                'meta' => $paginated['meta'],
            ],
        ]);
    }

    public function storeDivision(Request $request): JsonResponse
    {
        if ($denied = $this->denyOutsideWing($request, $request->filled('campus_id') ? (int) $request->input('campus_id') : null)) {
            return $denied;
        }

        $request->merge([
            'code' => strtoupper(trim((string) $request->input('code', ''))),
            'stream' => strtoupper(trim((string) $request->input('stream', 'MIXED'))),
        ]);

        $validated = $request->validate([
            'campus_id' => ['required', 'integer', 'exists:campuses,id'],
            'code' => ['required', 'string', 'max:32', Rule::unique('ocs_divisions', 'code')],
            'name' => ['required', 'string', 'max:120'],
            'stream' => ['required', Rule::in(['NEET', 'JEE', 'PRE_FDN', 'MIXED', 'ALL'])],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $division = DB::transaction(function () use ($request, $validated): OcsDivision {
            $d = OcsDivision::query()->create([
                'campus_id' => (int) $validated['campus_id'],
                'code' => $validated['code'],
                'name' => trim($validated['name']),
                'stream' => $validated['stream'],
                'is_active' => (bool) ($validated['is_active'] ?? true),
                'sort_order' => (int) ($validated['sort_order'] ?? 20),
            ]);

            $this->recordAudit($request->user()->id, 'OcsDivision', $d->id, 'CREATE_DIVISION', null, $d->toArray());

            return $d;
        });

        return response()->json([
            'success' => true,
            'message' => "OCS Division '{$division->name}' created.",
            'data' => ['division' => $division->load('campus:id,code,name')],
        ], 201);
    }

    public function updateDivision(Request $request, OcsDivision $ocsDivision): JsonResponse
    {
        $nextCampusIdCheck = $request->filled('campus_id') ? (int) $request->input('campus_id') : $ocsDivision->campus_id;
        if (($denied = $this->denyOutsideWing($request, $ocsDivision->campus_id)) || ($denied = $this->denyOutsideWing($request, $nextCampusIdCheck))) {
            return $denied;
        }

        if ($request->filled('code')) {
            $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);
        }
        if ($request->filled('stream')) {
            $request->merge(['stream' => strtoupper(trim((string) $request->input('stream')))]);
        }

        $validated = $request->validate([
            'campus_id' => ['sometimes', 'required', 'integer', 'exists:campuses,id'],
            'code' => ['sometimes', 'required', 'string', 'max:32', Rule::unique('ocs_divisions', 'code')->ignore($ocsDivision->id)],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'stream' => ['sometimes', 'required', Rule::in(['NEET', 'JEE', 'PRE_FDN', 'MIXED', 'ALL'])],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999'],
        ]);

        if ((bool) ($ocsDivision->is_active ?? true) && array_key_exists('is_active', $validated) && ! (bool) $validated['is_active']) {
            $otpError = $this->actionOtpService->verifyRequest($request, $request->user(), 'DEACTIVATE', 'DIVISION', $ocsDivision->id);
            if ($otpError !== null) {
                return $otpError;
            }
        }

        $nextCampusId = isset($validated['campus_id']) ? (int) $validated['campus_id'] : $ocsDivision->campus_id;
        if ($nextCampusId !== $ocsDivision->campus_id) {
            $linkedCount = Batch::query()->where('ocs_division_id', $ocsDivision->id)->count()
                + OcsSlot::query()->where('ocs_division_id', $ocsDivision->id)->count();
            if ($linkedCount > 0) {
                return response()->json([
                    'success' => false,
                    'message' => "Cannot switch Campus while {$linkedCount} batch(es)/slot(s) already belong to '{$ocsDivision->code}'.",
                ], 422);
            }
        }

        $oldValues = $ocsDivision->toArray();
        $ocsDivision->update([
            'campus_id' => $nextCampusId,
            'code' => $validated['code'] ?? $ocsDivision->code,
            'name' => isset($validated['name']) ? trim($validated['name']) : $ocsDivision->name,
            'stream' => $validated['stream'] ?? $ocsDivision->stream,
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : ($ocsDivision->is_active ?? true),
            'sort_order' => array_key_exists('sort_order', $validated) ? (int) ($validated['sort_order'] ?? $ocsDivision->sort_order) : $ocsDivision->sort_order,
        ]);

        $this->recordAudit($request->user()->id, 'OcsDivision', $ocsDivision->id, 'UPDATE_DIVISION', $oldValues, $ocsDivision->fresh()->toArray());

        return response()->json([
            'success' => true,
            'message' => "OCS Division '{$ocsDivision->name}' updated.",
            'data' => ['division' => $ocsDivision->fresh('campus:id,code,name')],
        ]);
    }

    public function destroyDivision(Request $request, OcsDivision $ocsDivision): JsonResponse
    {
        if ($denied = $this->denyOutsideWing($request, $ocsDivision->campus_id)) {
            return $denied;
        }

        $otpError = $this->actionOtpService->verifyRequest($request, $request->user(), 'DELETE', 'DIVISION', $ocsDivision->id);
        if ($otpError !== null) {
            return $otpError;
        }

        $batchesCount = Batch::query()->where('ocs_division_id', $ocsDivision->id)->count();
        $slotsCount = OcsSlot::query()->where('ocs_division_id', $ocsDivision->id)->count();
        if (($batchesCount + $slotsCount) > 0) {
            $oldValues = $ocsDivision->toArray();
            $ocsDivision->update(['is_active' => false]);
            $this->recordAudit($request->user()->id, 'OcsDivision', $ocsDivision->id, 'ARCHIVE_DIVISION', $oldValues, ['is_active' => false]);

            return response()->json([
                'success' => true,
                'archived' => true,
                'message' => "OCS Division '{$ocsDivision->code}' has {$batchesCount} batch(es) and {$slotsCount} slot(s), so it was deactivated while keeping all past data saved.",
            ]);
        }

        $oldValues = $ocsDivision->toArray();
        $code = $ocsDivision->code;
        $divId = $ocsDivision->id;
        $ocsDivision->delete();

        $this->recordAudit($request->user()->id, 'OcsDivision', $divId, 'DELETE_DIVISION', $oldValues, null);

        return response()->json([
            'success' => true,
            'archived' => false,
            'message' => "OCS Division '{$code}' removed.",
        ]);
    }

    private function denyOutsideWing(Request $request, ?int $targetCampusId): ?JsonResponse
    {
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        if ($wingCampusIds === null) {
            return null;
        }
        if ($targetCampusId === null || ! in_array($targetCampusId, $wingCampusIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin access is restricted to your assigned wing(s).',
            ], 403);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    private function recordAudit(int $actorUserId, string $entityType, int $entityId, string $action, ?array $oldValues, ?array $newValues): void
    {
        AuditTrail::query()->create([
            'actor_user_id' => $actorUserId,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'action' => $action,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'created_at' => now(),
        ]);
    }

    public function buildingsIndex(Request $request): JsonResponse
    {
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;
        if ($wingCampusIds !== null && $requestedCampusId !== null && $requestedCampusId > 0 && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Wing Admin access is restricted to your assigned wing(s).'], 403);
        }
        $campusIds = ($requestedCampusId !== null && $requestedCampusId > 0) ? [$requestedCampusId] : $wingCampusIds;
        $search = strtolower(trim((string) $request->query('search', '')));

        $buildingStats = $this->buildingFloorRoomStats($wingCampusIds);
        $roomCounts = $buildingStats['room_counts'];
        $floorRoomCountsByBld = $buildingStats['floor_counts'];

        $buildings = Building::query()
            ->with('campus:id,code,name')
            ->when($campusIds !== null, fn ($q) => $q->whereIn('campus_id', $campusIds))
            ->orderByDesc('is_active')
            ->orderBy('campus_id')
            ->orderBy('sort_order')
            ->orderBy('code')
            ->get()
            ->filter(function (Building $b) use ($search): bool {
                if ($search === '') {
                    return true;
                }

                return str_contains(
                    strtolower("{$b->code} {$b->name} {$b->stream} {$b->campus?->code} {$b->campus?->name}"),
                    $search,
                );
            })
            ->map(function (Building $b) use ($roomCounts, $floorRoomCountsByBld): array {
                $floorCounts = $floorRoomCountsByBld[$b->id] ?? [];
                $floorOpts = $b->resolvedFloorOptions();
                foreach (array_keys($floorCounts) as $existingFloor) {
                    if (! in_array($existingFloor, $floorOpts, true)) {
                        $floorOpts[] = $existingFloor;
                    }
                }

                return [
                    'id' => $b->id,
                    'campus_id' => $b->campus_id,
                    'campus_code' => $b->campus?->code,
                    'campus_name' => $b->campus?->name,
                    'code' => $b->code,
                    'name' => $b->name,
                    'stream' => $b->stream,
                    'total_floors' => $b->total_floors,
                    'floor_labels' => $b->floor_labels,
                    'floor_options' => $floorOpts,
                    'floor_room_counts' => $floorCounts,
                    'is_active' => (bool) ($b->is_active ?? true),
                    'sort_order' => $b->sort_order,
                    'rooms_count' => (int) ($roomCounts[$b->id] ?? 0),
                ];
            })
            ->values()
            ->all();

        $paginated = ListPagination::slice($buildings, $request, 20);

        return response()->json([
            'success' => true,
            'data' => [
                'buildings' => $paginated['items'],
                'meta' => $paginated['meta'],
            ],
        ]);
    }

    public function storeBuilding(Request $request): JsonResponse
    {
        if ($denied = $this->denyOutsideWing($request, $request->filled('campus_id') ? (int) $request->input('campus_id') : null)) {
            return $denied;
        }

        $validated = $request->validate([
            'campus_id' => ['required', 'integer', 'exists:campuses,id'],
            'code' => [
                'required',
                'string',
                'max:32',
                Rule::unique('buildings', 'code')->where('campus_id', (int) $request->input('campus_id')),
            ],
            'name' => ['required', 'string', 'max:120'],
            'stream' => ['required', Rule::in(['NEET', 'JEE', 'MIXED', 'ALL'])],
            'total_floors' => ['nullable', 'integer', 'min:0', 'max:30'],
            'include_ground' => ['sometimes', 'boolean'],
            'include_basement' => ['sometimes', 'boolean'],
            'floor_labels' => ['nullable', 'array'],
            'floor_labels.*' => ['string', 'max:32'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $floorData = $this->resolveBuildingFloorPayload($validated);

        $building = DB::transaction(function () use ($request, $validated, $floorData): Building {
            $b = Building::query()->create([
                'campus_id' => (int) $validated['campus_id'],
                'code' => strtoupper(trim($validated['code'])),
                'name' => trim($validated['name']),
                'stream' => strtoupper(trim($validated['stream'])),
                'total_floors' => $floorData['total_floors'],
                'floor_labels' => $floorData['floor_labels'],
                'is_active' => (bool) ($validated['is_active'] ?? true),
                'sort_order' => (int) ($validated['sort_order'] ?? 50),
            ]);

            AuditTrail::query()->create([
                'actor_user_id' => $request->user()->id,
                'entity_type' => 'Building',
                'entity_id' => $b->id,
                'action' => 'CREATE_BUILDING',
                'new_values' => $b->toArray(),
                'created_at' => now(),
            ]);

            return $b;
        });

        $building->load('campus:id,code,name');

        return response()->json([
            'success' => true,
            'message' => "Building '{$building->code} — {$building->name}' created.",
            'data' => [
                'building' => array_merge($building->toArray(), [
                    'floor_options' => $building->resolvedFloorOptions(),
                ]),
            ],
        ], 201);
    }

    public function updateBuilding(Request $request, Building $building): JsonResponse
    {
        $nextCampusId = (int) ($request->input('campus_id', $building->campus_id));
        if (($denied = $this->denyOutsideWing($request, $building->campus_id)) || ($denied = $this->denyOutsideWing($request, $nextCampusId))) {
            return $denied;
        }

        $validated = $request->validate([
            'campus_id' => ['sometimes', 'required', 'integer', 'exists:campuses,id'],
            'code' => [
                'sometimes',
                'required',
                'string',
                'max:32',
                Rule::unique('buildings', 'code')->where('campus_id', $nextCampusId)->ignore($building->id),
            ],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'stream' => ['sometimes', 'required', Rule::in(['NEET', 'JEE', 'MIXED', 'ALL'])],
            'total_floors' => ['nullable', 'integer', 'min:0', 'max:30'],
            'include_ground' => ['sometimes', 'boolean'],
            'include_basement' => ['sometimes', 'boolean'],
            'floor_labels' => ['nullable', 'array'],
            'floor_labels.*' => ['string', 'max:32'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        if ((bool) ($building->is_active ?? true) && array_key_exists('is_active', $validated) && ! (bool) $validated['is_active']) {
            $otpError = $this->actionOtpService->verifyRequest($request, $request->user(), 'DEACTIVATE', 'BUILDING', $building->id);
            if ($otpError !== null) {
                return $otpError;
            }
        }

        $oldValues = $building->toArray();
        $floorData = $this->resolveBuildingFloorPayload($validated, $building);

        $building->update([
            'campus_id' => $nextCampusId,
            'code' => isset($validated['code']) ? strtoupper(trim($validated['code'])) : $building->code,
            'name' => isset($validated['name']) ? trim($validated['name']) : $building->name,
            'stream' => isset($validated['stream']) ? strtoupper(trim($validated['stream'])) : $building->stream,
            'total_floors' => $floorData['total_floors'],
            'floor_labels' => $floorData['floor_labels'],
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : ($building->is_active ?? true),
            'sort_order' => array_key_exists('sort_order', $validated) ? (int) ($validated['sort_order'] ?? 0) : $building->sort_order,
        ]);

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()->id,
            'entity_type' => 'Building',
            'entity_id' => $building->id,
            'action' => 'UPDATE_BUILDING',
            'old_values' => $oldValues,
            'new_values' => $building->fresh()->toArray(),
            'created_at' => now(),
        ]);

        $fresh = $building->fresh('campus:id,code,name');

        return response()->json([
            'success' => true,
            'message' => "Building '{$building->code}' updated.",
            'data' => [
                'building' => array_merge($fresh->toArray(), [
                    'floor_options' => $fresh->resolvedFloorOptions(),
                ]),
            ],
        ]);
    }

    public function destroyBuilding(Request $request, Building $building): JsonResponse
    {
        if ($denied = $this->denyOutsideWing($request, $building->campus_id)) {
            return $denied;
        }

        $otpError = $this->actionOtpService->verifyRequest($request, $request->user(), 'DELETE', 'BUILDING', $building->id);
        if ($otpError !== null) {
            return $otpError;
        }

        $linkedCount = Room::query()->where('building_id', $building->id)->count()
            + OcsSlot::query()->where('building_id', $building->id)->count()
            + FacultyDprTask::query()->where('building_id', $building->id)->count()
            + User::query()->where('assigned_building_id', $building->id)->count();

        if ($linkedCount > 0) {
            $oldValues = $building->toArray();
            $building->update(['is_active' => false]);
            $this->recordAudit($request->user()->id, 'Building', $building->id, 'ARCHIVE_BUILDING', $oldValues, ['is_active' => false]);

            return response()->json([
                'success' => true,
                'archived' => true,
                'message' => "Building '{$building->code}' has {$linkedCount} linked room(s)/record(s), so it was deactivated while keeping all past data saved.",
            ]);
        }

        $oldValues = $building->toArray();
        $code = $building->code;
        $buildingId = $building->id;
        $building->delete();

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()->id,
            'entity_type' => 'Building',
            'entity_id' => $buildingId,
            'action' => 'DELETE_BUILDING',
            'old_values' => $oldValues,
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'archived' => false,
            'message' => "Building '{$code}' removed.",
        ]);
    }

    public function roomsIndex(Request $request): JsonResponse
    {
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;
        if ($wingCampusIds !== null && $requestedCampusId !== null && $requestedCampusId > 0 && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Wing Admin access is restricted to your assigned wing(s).'], 403);
        }
        $campusIds = ($requestedCampusId !== null && $requestedCampusId > 0) ? [$requestedCampusId] : $wingCampusIds;
        $buildingId = $request->filled('building_id') ? (int) $request->query('building_id') : null;
        if ($wingCampusIds !== null && $buildingId !== null && $buildingId > 0) {
            $bldCampusId = Building::query()->whereKey($buildingId)->value('campus_id');
            if ($bldCampusId !== null && ! in_array((int) $bldCampusId, $wingCampusIds, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Admin can inspect rooms only within their assigned wing(s).',
                ], 403);
            }
        }
        $floorLabel = trim((string) $request->query('floor_label', ''));
        $search = strtolower(trim((string) $request->query('search', '')));

        $slotCounts = OcsSlot::query()
            ->whereNotNull('room_id')
            ->when($campusIds !== null, fn ($q) => $q->whereIn('campus_id', $campusIds))
            ->selectRaw('room_id, COUNT(*) as cnt')
            ->groupBy('room_id')
            ->pluck('cnt', 'room_id');

        $baseRooms = Room::query()
            ->with(['campus:id,code,name', 'building:id,code,name,campus_id,total_floors,floor_labels'])
            ->when($campusIds !== null, fn ($q) => $q->whereIn('campus_id', $campusIds))
            ->when($buildingId !== null && $buildingId > 0, fn ($q) => $q->where('building_id', $buildingId))
            ->orderByDesc('is_active')
            ->orderBy('campus_id')
            ->orderBy('building_id')
            ->orderBy('floor_number')
            ->orderBy('room_no')
            ->get();

        $floorRoomCounts = [];
        foreach ($baseRooms as $rm) {
            $fi = $rm->floor_label !== null
                ? ['floor_number' => (int) ($rm->floor_number ?? 99), 'floor_label' => $rm->floor_label]
                : RoomFloorResolver::resolve($rm->building?->code, $rm->room_no);
            $flKey = $fi['floor_label'];
            $floorRoomCounts[$flKey] = ($floorRoomCounts[$flKey] ?? 0) + 1;
        }

        $selectedBuilding = $buildingId !== null && $buildingId > 0
            ? Building::query()->find($buildingId)
            : null;
        $floorOptions = $selectedBuilding !== null
            ? $selectedBuilding->resolvedFloorOptions()
            : RoomFloorResolver::standardFloorOptions();
        foreach (array_keys($floorRoomCounts) as $presentFloor) {
            if (! in_array($presentFloor, $floorOptions, true)) {
                $floorOptions[] = $presentFloor;
            }
        }

        $rooms = $baseRooms
            ->filter(function (Room $r) use ($floorLabel, $search): bool {
                if ($floorLabel !== '' && strtoupper($floorLabel) !== 'ALL') {
                    $actualFloor = $r->floor_label ?: RoomFloorResolver::resolve($r->building?->code, $r->room_no)['floor_label'];
                    if (strcasecmp($actualFloor, $floorLabel) !== 0) {
                        return false;
                    }
                }
                if ($search === '') {
                    return true;
                }

                return str_contains(
                    strtolower("{$r->room_no} {$r->room_type} {$r->floor_label} {$r->building?->code} {$r->campus?->code}"),
                    $search,
                );
            })
            ->map(function (Room $r) use ($slotCounts): array {
                $floorInfo = $r->floor_label !== null
                    ? ['floor_number' => (int) ($r->floor_number ?? 99), 'floor_label' => $r->floor_label]
                    : RoomFloorResolver::resolve($r->building?->code, $r->room_no);

                return [
                    'id' => $r->id,
                    'campus_id' => $r->campus_id,
                    'campus_code' => $r->campus?->code,
                    'building_id' => $r->building_id,
                    'building_code' => $r->building?->code,
                    'building_name' => $r->building?->name,
                    'room_no' => $r->room_no,
                    'room_type' => $r->room_type,
                    'floor_number' => $floorInfo['floor_number'],
                    'floor_label' => $floorInfo['floor_label'],
                    'capacity' => $r->capacity,
                    'is_active' => (bool) $r->is_active,
                    'slots_count' => (int) ($slotCounts[$r->id] ?? 0),
                ];
            })
            ->values()
            ->all();

        $paginated = ListPagination::slice($rooms, $request, 20);
        RoomType::ensureDefaults();

        return response()->json([
            'success' => true,
            'data' => [
                'rooms' => $paginated['items'],
                'floor_options' => $floorOptions,
                'floor_room_counts' => $floorRoomCounts,
                'room_types' => RoomType::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get(),
                'meta' => $paginated['meta'],
            ],
        ]);
    }

    public function storeRoom(Request $request): JsonResponse
    {
        $allowedTypes = RoomType::activeCodes();
        if ($request->filled('room_type')) {
            $normType = strtoupper(trim((string) $request->input('room_type')));
            if ($normType === 'SMDP' && ! in_array('SMDP', $allowedTypes, true) && in_array('SMTP', $allowedTypes, true)) {
                $normType = 'SMTP';
            }
            $request->merge(['room_type' => $normType]);
        }

        $validated = $request->validate([
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'building_id' => ['required', 'integer', 'exists:buildings,id'],
            'room_no' => ['required', 'string', 'max:48'],
            'room_type' => ['required', Rule::in($allowedTypes)],
            'floor_label' => ['nullable', 'string', 'max:32'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $building = Building::query()->findOrFail((int) $validated['building_id']);
        $campusId = isset($validated['campus_id']) ? (int) $validated['campus_id'] : $building->campus_id;
        if (($denied = $this->denyOutsideWing($request, $building->campus_id)) || ($denied = $this->denyOutsideWing($request, $campusId))) {
            return $denied;
        }
        if ($building->campus_id !== $campusId) {
            return response()->json([
                'success' => false,
                'message' => 'Selected Building does not belong to the chosen Campus.',
            ], 422);
        }

        $roomNo = trim($validated['room_no']);
        $exists = Room::query()
            ->where('campus_id', $campusId)
            ->where('building_id', $building->id)
            ->whereRaw('UPPER(room_no) = ?', [strtoupper($roomNo)])
            ->exists();
        if ($exists) {
            return response()->json([
                'success' => false,
                'message' => "Room '{$roomNo}' already exists in {$building->code}.",
            ], 422);
        }

        $explicitFloor = isset($validated['floor_label']) && trim((string) $validated['floor_label']) !== ''
            ? trim((string) $validated['floor_label'])
            : null;
        $floorInfo = $explicitFloor !== null
            ? ['floor_label' => $explicitFloor, 'floor_number' => RoomFloorResolver::floorNumberForLabel($explicitFloor)]
            : RoomFloorResolver::resolve($building->code, $roomNo);

        $room = DB::transaction(function () use ($request, $campusId, $building, $roomNo, $validated, $floorInfo): Room {
            $r = Room::query()->create([
                'campus_id' => $campusId,
                'building_id' => $building->id,
                'room_no' => $roomNo,
                'room_type' => $validated['room_type'],
                'floor_number' => $floorInfo['floor_number'],
                'floor_label' => $floorInfo['floor_label'],
                'capacity' => $validated['capacity'] ?? null,
                'is_active' => (bool) ($validated['is_active'] ?? true),
            ]);

            AuditTrail::query()->create([
                'actor_user_id' => $request->user()->id,
                'entity_type' => 'Room',
                'entity_id' => $r->id,
                'action' => 'CREATE_ROOM',
                'new_values' => $r->toArray(),
                'created_at' => now(),
            ]);

            return $r;
        });

        return response()->json([
            'success' => true,
            'message' => "Room '{$room->room_no}' ({$floorInfo['floor_label']}) added under {$building->code}.",
            'data' => ['room' => $room->load(['campus:id,code', 'building:id,code,name'])],
        ], 201);
    }

    public function updateRoom(Request $request, Room $room): JsonResponse
    {
        $allowedTypes = array_values(array_unique(array_merge(RoomType::activeCodes(), [$room->room_type])));
        if ($request->filled('room_type')) {
            $normType = strtoupper(trim((string) $request->input('room_type')));
            if ($normType === 'SMDP' && ! in_array('SMDP', $allowedTypes, true) && in_array('SMTP', $allowedTypes, true)) {
                $normType = 'SMTP';
            }
            $request->merge(['room_type' => $normType]);
        }

        $validated = $request->validate([
            'building_id' => ['sometimes', 'required', 'integer', 'exists:buildings,id'],
            'room_no' => ['sometimes', 'required', 'string', 'max:48'],
            'room_type' => ['sometimes', 'required', Rule::in($allowedTypes)],
            'floor_label' => ['nullable', 'string', 'max:32'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $room->loadMissing('building');

        $nextBuilding = isset($validated['building_id'])
            ? Building::query()->findOrFail((int) $validated['building_id'])
            : $room->building;
        $nextCampusId = $nextBuilding?->campus_id ?? $room->campus_id;
        if (($denied = $this->denyOutsideWing($request, $room->campus_id)) || ($denied = $this->denyOutsideWing($request, $nextCampusId))) {
            return $denied;
        }

        if ((bool) $room->is_active && array_key_exists('is_active', $validated) && ! (bool) $validated['is_active']) {
            $otpError = $this->actionOtpService->verifyRequest($request, $request->user(), 'DEACTIVATE', 'ROOM', $room->id);
            if ($otpError !== null) {
                return $otpError;
            }
        }

        $nextRoomNo = isset($validated['room_no']) ? trim($validated['room_no']) : $room->room_no;

        $duplicate = Room::query()
            ->where('id', '!=', $room->id)
            ->where('campus_id', $nextCampusId)
            ->where('building_id', $nextBuilding?->id ?? $room->building_id)
            ->whereRaw('UPPER(room_no) = ?', [strtoupper($nextRoomNo)])
            ->exists();
        if ($duplicate) {
            return response()->json([
                'success' => false,
                'message' => "Another room named '{$nextRoomNo}' already exists in {$nextBuilding?->code}.",
            ], 422);
        }

        $oldValues = $room->toArray();

        $nextFloorLabel = array_key_exists('floor_label', $validated)
            ? (trim((string) ($validated['floor_label'] ?? '')) ?: null)
            : $room->floor_label;
        $floorInfo = $nextFloorLabel !== null
            ? ['floor_label' => $nextFloorLabel, 'floor_number' => RoomFloorResolver::floorNumberForLabel($nextFloorLabel)]
            : RoomFloorResolver::resolve($nextBuilding?->code, $nextRoomNo);

        $room->update([
            'campus_id' => $nextCampusId,
            'building_id' => $nextBuilding?->id ?? $room->building_id,
            'room_no' => $nextRoomNo,
            'room_type' => $validated['room_type'] ?? $room->room_type,
            'floor_number' => $floorInfo['floor_number'],
            'floor_label' => $floorInfo['floor_label'],
            'capacity' => array_key_exists('capacity', $validated) ? $validated['capacity'] : $room->capacity,
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : $room->is_active,
        ]);

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()->id,
            'entity_type' => 'Room',
            'entity_id' => $room->id,
            'action' => 'UPDATE_ROOM',
            'old_values' => $oldValues,
            'new_values' => $room->fresh()->toArray(),
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => "Room '{$room->room_no}' ({$floorInfo['floor_label']}) updated.",
            'data' => ['room' => $room->fresh(['campus:id,code', 'building:id,code,name'])],
        ]);
    }

    public function destroyRoom(Request $request, Room $room): JsonResponse
    {
        if ($denied = $this->denyOutsideWing($request, $room->campus_id)) {
            return $denied;
        }

        $otpError = $this->actionOtpService->verifyRequest($request, $request->user(), 'DELETE', 'ROOM', $room->id);
        if ($otpError !== null) {
            return $otpError;
        }

        $usedCount = OcsSlot::query()->where('room_id', $room->id)->count()
            + FacultyDprTask::query()->where('room_id', $room->id)->count();

        if ($usedCount > 0) {
            $oldValues = $room->toArray();
            $room->update(['is_active' => false]);
            $this->recordAudit($request->user()->id, 'Room', $room->id, 'ARCHIVE_ROOM', $oldValues, ['is_active' => false]);

            return response()->json([
                'success' => true,
                'archived' => true,
                'message' => "Room '{$room->room_no}' has {$usedCount} linked record(s), so it was archived.",
            ]);
        }

        $oldValues = $room->toArray();
        $roomNo = $room->room_no;
        $roomId = $room->id;
        $room->delete();

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()->id,
            'entity_type' => 'Room',
            'entity_id' => $roomId,
            'action' => 'DELETE_ROOM',
            'old_values' => $oldValues,
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'archived' => false,
            'message' => "Room '{$roomNo}' removed.",
        ]);
    }

    public function setupLookups(Request $request): JsonResponse
    {
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $campuses = Campus::query()
            ->when($wingCampusIds !== null, fn ($q) => $q->whereIn('id', $wingCampusIds))
            ->orderByDesc('is_active')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'short_name', 'is_active', 'sort_order'])
            ->map(fn (Campus $c): array => [
                'id' => $c->id,
                'code' => $c->code,
                'name' => $c->name,
                'short_name' => $c->short_name,
                'is_active' => (bool) $c->is_active,
                'sort_order' => (int) $c->sort_order,
                'divisions_count' => 0,
                'buildings_count' => 0,
                'rooms_count' => 0,
                'batches_count' => 0,
            ])
            ->values()
            ->all();

        $divisions = OcsDivision::query()
            ->with('campus:id,code,name')
            ->when($wingCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $wingCampusIds))
            ->orderByDesc('is_active')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (OcsDivision $d): array => [
                'id' => $d->id,
                'campus_id' => $d->campus_id,
                'campus_code' => $d->campus?->code,
                'campus_name' => $d->campus?->name,
                'code' => $d->code,
                'name' => $d->name,
                'stream' => $d->stream,
                'is_active' => (bool) ($d->is_active ?? true),
                'sort_order' => (int) $d->sort_order,
                'batches_count' => 0,
                'slots_count' => 0,
            ])
            ->values()
            ->all();

        $buildingStats = $this->buildingFloorRoomStats($wingCampusIds);

        $buildings = Building::query()
            ->with('campus:id,code,name')
            ->when($wingCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $wingCampusIds))
            ->orderByDesc('is_active')
            ->orderBy('campus_id')
            ->orderBy('sort_order')
            ->orderBy('code')
            ->get()
            ->map(function (Building $b) use ($buildingStats): array {
                $floorCounts = $buildingStats['floor_counts'][$b->id] ?? [];
                $floorOpts = $b->resolvedFloorOptions();
                foreach (array_keys($floorCounts) as $existingFloor) {
                    if (! in_array($existingFloor, $floorOpts, true)) {
                        $floorOpts[] = $existingFloor;
                    }
                }

                return [
                    'id' => $b->id,
                    'campus_id' => $b->campus_id,
                    'campus_code' => $b->campus?->code,
                    'campus_name' => $b->campus?->name,
                    'code' => $b->code,
                    'name' => $b->name,
                    'stream' => $b->stream,
                    'total_floors' => $b->total_floors,
                    'floor_labels' => $b->floor_labels,
                    'floor_options' => $floorOpts,
                    'floor_room_counts' => $floorCounts,
                    'is_active' => (bool) ($b->is_active ?? true),
                    'sort_order' => (int) $b->sort_order,
                    'rooms_count' => (int) ($buildingStats['room_counts'][$b->id] ?? 0),
                ];
            })
            ->values()
            ->all();

        RoomType::ensureDefaults();
        $roomTypeCounts = Room::query()
            ->when($wingCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $wingCampusIds))
            ->selectRaw('room_type, COUNT(*) as cnt')
            ->groupBy('room_type')
            ->pluck('cnt', 'room_type');
        $roomTypes = RoomType::query()
            ->orderByDesc('is_active')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (RoomType $rt): array => $this->serializeRoomType($rt, (int) ($roomTypeCounts[$rt->code] ?? 0)))
            ->values()
            ->all();

        TaskTypeOption::ensureDefaults();
        $slotTaskCounts = OcsSlot::query()
            ->when($wingCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $wingCampusIds))
            ->selectRaw('task_type, COUNT(*) as cnt')
            ->groupBy('task_type')
            ->pluck('cnt', 'task_type');
        $dprTaskCounts = FacultyDprTask::query()
            ->when($wingCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $wingCampusIds))
            ->selectRaw('task_type, COUNT(*) as cnt')
            ->groupBy('task_type')
            ->pluck('cnt', 'task_type');
        $taskTypes = TaskTypeOption::query()
            ->orderByDesc('is_active')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (TaskTypeOption $tt): array => $this->serializeTaskType(
                $tt,
                (int) ($slotTaskCounts[$tt->code] ?? 0),
                (int) ($dprTaskCounts[$tt->code] ?? 0),
            ))
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'data' => [
                'campuses' => $campuses,
                'divisions' => $divisions,
                'buildings' => $buildings,
                'room_types' => $roomTypes,
                'task_types' => $taskTypes,
                'floor_options' => RoomFloorResolver::standardFloorOptions(),
                'counts' => [
                    'campuses' => count($campuses),
                    'divisions' => count($divisions),
                    'buildings' => count($buildings),
                    'rooms' => Room::query()->when($wingCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $wingCampusIds))->count(),
                    'batches' => Batch::query()->when($wingCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $wingCampusIds))->count(),
                    'room_types' => count($roomTypes),
                    'task_types' => count($taskTypes),
                ],
            ],
        ]);
    }

    public function roomTypesIndex(Request $request): JsonResponse
    {
        RoomType::ensureDefaults();
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $search = strtolower(trim((string) $request->query('search', '')));
        $roomTypeCounts = Room::query()
            ->when($wingCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $wingCampusIds))
            ->selectRaw('room_type, COUNT(*) as cnt')
            ->groupBy('room_type')
            ->pluck('cnt', 'room_type');

        $roomTypes = RoomType::query()
            ->orderByDesc('is_active')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->filter(function (RoomType $rt) use ($search): bool {
                if ($search === '') {
                    return true;
                }

                return str_contains(
                    strtolower("{$rt->code} {$rt->name} {$rt->description}"),
                    $search,
                );
            })
            ->map(fn (RoomType $rt): array => $this->serializeRoomType($rt, (int) ($roomTypeCounts[$rt->code] ?? 0)))
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'data' => [
                'room_types' => $roomTypes,
            ],
        ]);
    }

    public function storeRoomType(Request $request): JsonResponse
    {
        if (! $request->user()->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Super Admin can create global Room Types.',
            ], 403);
        }

        RoomType::ensureDefaults();

        $rawCode = preg_replace('/[^A-Z0-9_]+/', '_', strtoupper(trim((string) $request->input('code', '')))) ?: '';
        $request->merge(['code' => trim($rawCode, '_')]);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:32', Rule::unique('room_types', 'code')],
            'name' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:255'],
            'is_exclusive' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $roomType = DB::transaction(function () use ($request, $validated): RoomType {
            $rt = RoomType::query()->create([
                'code' => $validated['code'],
                'name' => trim($validated['name']),
                'description' => isset($validated['description']) ? trim((string) $validated['description']) : null,
                'is_exclusive' => (bool) ($validated['is_exclusive'] ?? false),
                'is_system' => false,
                'is_active' => (bool) ($validated['is_active'] ?? true),
                'sort_order' => (int) ($validated['sort_order'] ?? 50),
            ]);

            AuditTrail::query()->create([
                'actor_user_id' => $request->user()->id,
                'entity_type' => 'RoomType',
                'entity_id' => $rt->id,
                'action' => 'CREATE_ROOM_TYPE',
                'new_values' => $rt->toArray(),
                'created_at' => now(),
            ]);

            return $rt;
        });

        return response()->json([
            'success' => true,
            'message' => "Room type '{$roomType->name}' ({$roomType->code}) created.",
            'data' => [
                'room_type' => $this->serializeRoomType($roomType, 0),
            ],
        ], 201);
    }

    public function updateRoomType(Request $request, RoomType $roomType): JsonResponse
    {
        if (! $request->user()->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Super Admin can update global Room Types.',
            ], 403);
        }

        RoomType::ensureDefaults();

        if ($request->filled('code')) {
            $rawCode = preg_replace('/[^A-Z0-9_]+/', '_', strtoupper(trim((string) $request->input('code')))) ?: '';
            $request->merge(['code' => trim($rawCode, '_')]);
        }

        $validated = $request->validate([
            'code' => ['sometimes', 'required', 'string', 'max:32', Rule::unique('room_types', 'code')->ignore($roomType->id)],
            'name' => ['sometimes', 'required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:255'],
            'is_exclusive' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        if ((bool) $roomType->is_active && array_key_exists('is_active', $validated) && ! (bool) $validated['is_active']) {
            $otpError = $this->actionOtpService->verifyRequest($request, $request->user(), 'DEACTIVATE', 'ROOM_TYPE', $roomType->id);
            if ($otpError !== null) {
                return $otpError;
            }
        }

        $oldValues = $roomType->toArray();
        $oldCode = strtoupper((string) $roomType->code);
        $nextCode = isset($validated['code']) && ! $roomType->is_system
            ? $validated['code']
            : $oldCode;

        DB::transaction(function () use ($request, $roomType, $validated, $oldValues, $oldCode, $nextCode): void {
            $roomType->update([
                'code' => $nextCode,
                'name' => isset($validated['name']) ? trim($validated['name']) : $roomType->name,
                'description' => array_key_exists('description', $validated)
                    ? (isset($validated['description']) ? trim((string) $validated['description']) : null)
                    : $roomType->description,
                'is_exclusive' => array_key_exists('is_exclusive', $validated)
                    ? (bool) $validated['is_exclusive']
                    : (bool) $roomType->is_exclusive,
                'is_active' => array_key_exists('is_active', $validated)
                    ? (bool) $validated['is_active']
                    : (bool) $roomType->is_active,
                'sort_order' => array_key_exists('sort_order', $validated)
                    ? (int) ($validated['sort_order'] ?? 0)
                    : (int) $roomType->sort_order,
            ]);

            if ($nextCode !== $oldCode) {
                Room::query()->where('room_type', $oldCode)->update(['room_type' => $nextCode]);
            }

            AuditTrail::query()->create([
                'actor_user_id' => $request->user()->id,
                'entity_type' => 'RoomType',
                'entity_id' => $roomType->id,
                'action' => 'UPDATE_ROOM_TYPE',
                'old_values' => $oldValues,
                'new_values' => $roomType->fresh()->toArray(),
                'created_at' => now(),
            ]);
        });

        $fresh = $roomType->fresh();
        $roomsCount = Room::query()->where('room_type', $fresh->code)->count();

        return response()->json([
            'success' => true,
            'message' => "Room type '{$fresh->name}' updated.",
            'data' => [
                'room_type' => $this->serializeRoomType($fresh, $roomsCount),
            ],
        ]);
    }

    public function destroyRoomType(Request $request, RoomType $roomType): JsonResponse
    {
        if (! $request->user()->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Super Admin can delete global Room Types.',
            ], 403);
        }

        if ($roomType->is_system) {
            return response()->json([
                'success' => false,
                'message' => "Core room type '{$roomType->name}' cannot be deleted. You can rename or change its exclusivity instead.",
            ], 422);
        }

        $otpError = $this->actionOtpService->verifyRequest($request, $request->user(), 'DELETE', 'ROOM_TYPE', $roomType->id);
        if ($otpError !== null) {
            return $otpError;
        }

        $roomsCount = Room::query()->where('room_type', $roomType->code)->count();
        $oldValues = $roomType->toArray();

        if ($roomsCount > 0) {
            $roomType->update(['is_active' => false]);
            AuditTrail::query()->create([
                'actor_user_id' => $request->user()->id,
                'entity_type' => 'RoomType',
                'entity_id' => $roomType->id,
                'action' => 'ARCHIVE_ROOM_TYPE',
                'old_values' => $oldValues,
                'new_values' => $roomType->fresh()->toArray(),
                'created_at' => now(),
            ]);

            return response()->json([
                'success' => true,
                'archived' => true,
                'message' => "Room type '{$roomType->name}' is linked to {$roomsCount} room(s) — archived.",
            ]);
        }

        $name = $roomType->name;
        $id = $roomType->id;
        $roomType->delete();

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()->id,
            'entity_type' => 'RoomType',
            'entity_id' => $id,
            'action' => 'DELETE_ROOM_TYPE',
            'old_values' => $oldValues,
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'archived' => false,
            'message' => "Room type '{$name}' removed.",
        ]);
    }

    public function taskTypesIndex(Request $request): JsonResponse
    {
        TaskTypeOption::ensureDefaults();
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $search = strtolower(trim((string) $request->query('search', '')));

        $slotCounts = OcsSlot::query()
            ->when($wingCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $wingCampusIds))
            ->selectRaw('task_type, COUNT(*) as cnt')
            ->groupBy('task_type')
            ->pluck('cnt', 'task_type');
        $dprCounts = FacultyDprTask::query()
            ->when($wingCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $wingCampusIds))
            ->selectRaw('task_type, COUNT(*) as cnt')
            ->groupBy('task_type')
            ->pluck('cnt', 'task_type');

        $taskTypes = TaskTypeOption::query()
            ->orderByDesc('is_active')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->filter(function (TaskTypeOption $tt) use ($search): bool {
                if ($search === '') {
                    return true;
                }

                return str_contains(
                    strtolower("{$tt->code} {$tt->name} {$tt->description} {$tt->scope}"),
                    $search,
                );
            })
            ->map(fn (TaskTypeOption $tt): array => $this->serializeTaskType(
                $tt,
                (int) ($slotCounts[$tt->code] ?? 0),
                (int) ($dprCounts[$tt->code] ?? 0),
            ))
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'data' => [
                'task_types' => $taskTypes,
            ],
        ]);
    }

    public function storeTaskType(Request $request): JsonResponse
    {
        if (! $request->user()->isAdminHead()) {
            return response()->json([
                'success' => false,
                'message' => 'Only Super Admin (Academic Head) can add or manage Task Types.',
            ], 403);
        }

        TaskTypeOption::ensureDefaults();

        $rawCode = preg_replace('/[^A-Z0-9_]+/', '_', strtoupper(trim((string) $request->input('code', '')))) ?: '';
        $request->merge(['code' => trim($rawCode, '_')]);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:32', Rule::unique('task_types', 'code')],
            'name' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:255'],
            'scope' => ['sometimes', Rule::in(['ALL', 'OCS', 'DPR'])],
            'color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'counts_toward_duty_hours' => ['sometimes', 'boolean'],
            'occupies_room' => ['sometimes', 'boolean'],
            'is_batch_conflict_eligible' => ['sometimes', 'boolean'],
            'priority_rank' => ['nullable', 'integer', 'min:0', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $taskType = DB::transaction(function () use ($request, $validated): TaskTypeOption {
            \App\Models\OperationalPolicy::ensureBaselineSnapshot($request->user()->id);
            $tt = TaskTypeOption::query()->create([
                'code' => $validated['code'],
                'name' => trim($validated['name']),
                'description' => isset($validated['description']) ? trim((string) $validated['description']) : null,
                'scope' => strtoupper((string) ($validated['scope'] ?? 'ALL')),
                'color' => TaskTypeOption::normalizeHexColor($validated['color'] ?? null)
                    ?? TaskTypeOption::defaultColorFor($validated['code']),
                'counts_toward_duty_hours' => (bool) ($validated['counts_toward_duty_hours'] ?? true),
                'occupies_room' => (bool) ($validated['occupies_room'] ?? true),
                'is_batch_conflict_eligible' => (bool) ($validated['is_batch_conflict_eligible'] ?? false),
                'priority_rank' => (int) ($validated['priority_rank'] ?? 70),
                'is_system' => false,
                'is_active' => (bool) ($validated['is_active'] ?? true),
                'sort_order' => (int) ($validated['sort_order'] ?? 50),
            ]);

            AuditTrail::query()->create([
                'actor_user_id' => $request->user()->id,
                'entity_type' => 'TaskType',
                'entity_id' => $tt->id,
                'action' => 'CREATE_TASK_TYPE',
                'new_values' => $tt->toArray(),
                'created_at' => now(),
            ]);

            \App\Models\OperationalPolicy::recordTaskTypesSnapshot(
                $request->user()->id,
                "Task type '{$tt->name}' ({$tt->code}) created forward-only.",
            );

            return $tt;
        });

        return response()->json([
            'success' => true,
            'message' => "Task type '{$taskType->name}' ({$taskType->code}) created.",
            'data' => [
                'task_type' => $this->serializeTaskType($taskType, 0, 0),
            ],
        ], 201);
    }

    public function updateTaskType(Request $request, TaskTypeOption $taskTypeOption): JsonResponse
    {
        if (! $request->user()->isAdminHead()) {
            return response()->json([
                'success' => false,
                'message' => 'Only Super Admin (Academic Head) can add or manage Task Types.',
            ], 403);
        }

        TaskTypeOption::ensureDefaults();

        if ($request->filled('code')) {
            $rawCode = preg_replace('/[^A-Z0-9_]+/', '_', strtoupper(trim((string) $request->input('code')))) ?: '';
            $request->merge(['code' => trim($rawCode, '_')]);
        }

        $validated = $request->validate([
            'code' => ['sometimes', 'required', 'string', 'max:32', Rule::unique('task_types', 'code')->ignore($taskTypeOption->id)],
            'name' => ['sometimes', 'required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:255'],
            'scope' => ['sometimes', Rule::in(['ALL', 'OCS', 'DPR'])],
            'color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'counts_toward_duty_hours' => ['sometimes', 'boolean'],
            'occupies_room' => ['sometimes', 'boolean'],
            'is_batch_conflict_eligible' => ['sometimes', 'boolean'],
            'priority_rank' => ['nullable', 'integer', 'min:0', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        if ((bool) $taskTypeOption->is_active && array_key_exists('is_active', $validated) && ! (bool) $validated['is_active']) {
            $otpError = $this->actionOtpService->verifyRequest($request, $request->user(), 'DEACTIVATE', 'TASK_TYPE', $taskTypeOption->id);
            if ($otpError !== null) {
                return $otpError;
            }
        }

        $oldValues = $taskTypeOption->toArray();
        $oldCode = strtoupper((string) $taskTypeOption->code);
        $nextCode = isset($validated['code']) && ! $taskTypeOption->is_system
            ? $validated['code']
            : $oldCode;

        OperationalPolicy::ensureBaselineSnapshot($request->user()->id);
        DB::transaction(function () use ($request, $taskTypeOption, $validated, $oldValues, $oldCode, $nextCode): void {
            $taskTypeOption->update([
                'code' => $nextCode,
                'name' => isset($validated['name']) ? trim($validated['name']) : $taskTypeOption->name,
                'description' => array_key_exists('description', $validated)
                    ? (isset($validated['description']) ? trim((string) $validated['description']) : null)
                    : $taskTypeOption->description,
                'scope' => array_key_exists('scope', $validated)
                    ? strtoupper((string) $validated['scope'])
                    : (string) ($taskTypeOption->scope ?: 'ALL'),
                'color' => array_key_exists('color', $validated)
                    ? (TaskTypeOption::normalizeHexColor($validated['color']) ?? TaskTypeOption::defaultColorFor($nextCode))
                    : ($taskTypeOption->color ?: TaskTypeOption::defaultColorFor($nextCode)),
                'counts_toward_duty_hours' => array_key_exists('counts_toward_duty_hours', $validated)
                    ? (bool) $validated['counts_toward_duty_hours']
                    : (bool) $taskTypeOption->counts_toward_duty_hours,
                'occupies_room' => array_key_exists('occupies_room', $validated)
                    ? (bool) $validated['occupies_room']
                    : (bool) $taskTypeOption->occupies_room,
                'is_batch_conflict_eligible' => array_key_exists('is_batch_conflict_eligible', $validated)
                    ? (bool) $validated['is_batch_conflict_eligible']
                    : (bool) $taskTypeOption->is_batch_conflict_eligible,
                'priority_rank' => array_key_exists('priority_rank', $validated)
                    ? (int) ($validated['priority_rank'] ?? 70)
                    : (int) $taskTypeOption->priority_rank,
                'is_active' => array_key_exists('is_active', $validated)
                    ? (bool) $validated['is_active']
                    : (bool) $taskTypeOption->is_active,
                'sort_order' => array_key_exists('sort_order', $validated)
                    ? (int) ($validated['sort_order'] ?? 0)
                    : (int) $taskTypeOption->sort_order,
            ]);

            if ($nextCode !== $oldCode) {
                $todayIst = now('Asia/Kolkata')->toDateString();
                DateFilter::gte(OcsSlot::query()->where('task_type', $oldCode), 'schedule_date', $todayIst)
                    ->update(['task_type' => $nextCode]);
                DateFilter::gte(FacultyDprTask::query()->where('task_type', $oldCode), 'schedule_date', $todayIst)
                    ->update(['task_type' => $nextCode]);
            }

            AuditTrail::query()->create([
                'actor_user_id' => $request->user()->id,
                'entity_type' => 'TaskType',
                'entity_id' => $taskTypeOption->id,
                'action' => 'UPDATE_TASK_TYPE',
                'old_values' => $oldValues,
                'new_values' => $taskTypeOption->fresh()->toArray(),
                'created_at' => now(),
            ]);
        });
        OperationalPolicy::recordTaskTypesSnapshot($request->user()->id, "Updated task type {$nextCode}");

        $fresh = $taskTypeOption->fresh();
        $slotsCount = OcsSlot::query()->where('task_type', $fresh->code)->count();
        $dprCount = FacultyDprTask::query()->where('task_type', $fresh->code)->count();

        return response()->json([
            'success' => true,
            'message' => "Task type '{$fresh->name}' updated.",
            'data' => [
                'task_type' => $this->serializeTaskType($fresh, $slotsCount, $dprCount),
            ],
        ]);
    }

    public function destroyTaskType(Request $request, TaskTypeOption $taskTypeOption): JsonResponse
    {
        if (! $request->user()->isAdminHead()) {
            return response()->json([
                'success' => false,
                'message' => 'Only Super Admin (Academic Head) can add or manage Task Types.',
            ], 403);
        }

        if ($taskTypeOption->is_system) {
            return response()->json([
                'success' => false,
                'message' => "Core task type '{$taskTypeOption->name}' cannot be deleted. You can rename or adjust its scope instead.",
            ], 422);
        }

        $otpError = $this->actionOtpService->verifyRequest($request, $request->user(), 'DELETE', 'TASK_TYPE', $taskTypeOption->id);
        if ($otpError !== null) {
            return $otpError;
        }

        $slotsCount = OcsSlot::query()->where('task_type', $taskTypeOption->code)->count();
        $dprCount = FacultyDprTask::query()->where('task_type', $taskTypeOption->code)->count();
        $usageCount = $slotsCount + $dprCount;
        $oldValues = $taskTypeOption->toArray();

        if ($usageCount > 0) {
            \App\Models\OperationalPolicy::ensureBaselineSnapshot($request->user()->id);
            $taskTypeOption->update(['is_active' => false]);
            \App\Models\OperationalPolicy::recordTaskTypesSnapshot(
                $request->user()->id,
                "Task type '{$taskTypeOption->name}' ({$taskTypeOption->code}) archived forward-only.",
            );
            AuditTrail::query()->create([
                'actor_user_id' => $request->user()->id,
                'entity_type' => 'TaskType',
                'entity_id' => $taskTypeOption->id,
                'action' => 'ARCHIVE_TASK_TYPE',
                'old_values' => $oldValues,
                'new_values' => $taskTypeOption->fresh()->toArray(),
                'created_at' => now(),
            ]);

            return response()->json([
                'success' => true,
                'archived' => true,
                'message' => "Task type '{$taskTypeOption->name}' is used in {$usageCount} schedule record(s) — archived.",
            ]);
        }

        $name = $taskTypeOption->name;
        $id = $taskTypeOption->id;
        $taskTypeOption->delete();

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()->id,
            'entity_type' => 'TaskType',
            'entity_id' => $id,
            'action' => 'DELETE_TASK_TYPE',
            'old_values' => $oldValues,
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'archived' => false,
            'message' => "Task type '{$name}' removed.",
        ]);
    }

    /**
     * @param  int|list<int>|null  $wingCampusIds
     * @return array{room_counts: Collection<int, int>, floor_counts: array<int, array<string, int>>}
     */
    private function buildingFloorRoomStats(int|array|null $wingCampusIds = null): array
    {
        $ids = is_array($wingCampusIds)
            ? array_values(array_unique(array_map('intval', $wingCampusIds)))
            : ($wingCampusIds !== null ? [$wingCampusIds] : null);
        $roomCounts = Room::query()
            ->when($ids !== null, fn ($q) => $q->whereIn('campus_id', $ids))
            ->selectRaw('building_id, COUNT(*) as cnt')
            ->groupBy('building_id')
            ->pluck('cnt', 'building_id');

        $floorCounts = [];
        foreach (Room::query()->when($ids !== null, fn ($q) => $q->whereIn('campus_id', $ids))->get(['building_id', 'floor_label', 'room_no']) as $rm) {
            $fl = $rm->floor_label ?: RoomFloorResolver::resolve(null, $rm->room_no)['floor_label'];
            $floorCounts[$rm->building_id][$fl] = ($floorCounts[$rm->building_id][$fl] ?? 0) + 1;
        }

        return [
            'room_counts' => $roomCounts,
            'floor_counts' => $floorCounts,
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{total_floors: ?int, floor_labels: ?list<string>}
     */
    private function resolveBuildingFloorPayload(array $validated, ?Building $existing = null): array
    {
        if (array_key_exists('floor_labels', $validated)) {
            $rawLabels = is_array($validated['floor_labels']) ? $validated['floor_labels'] : [];
            $cleanLabels = [];
            foreach ($rawLabels as $item) {
                $trimmed = trim((string) $item);
                if ($trimmed === '') {
                    continue;
                }
                $canonical = RoomFloorResolver::canonicalFloorLabel($trimmed) ?: $trimmed;
                if (! in_array($canonical, $cleanLabels, true)) {
                    $cleanLabels[] = $canonical;
                }
            }

            if ($cleanLabels !== []) {
                $positiveCount = count(array_filter(
                    $cleanLabels,
                    static fn (string $label): bool => ! in_array(strtolower($label), ['ground floor', 'basement'], true),
                ));

                return [
                    'total_floors' => array_key_exists('total_floors', $validated) && $validated['total_floors'] !== null
                        ? (int) $validated['total_floors']
                        : ($existing?->total_floors ?? $positiveCount),
                    'floor_labels' => $cleanLabels,
                ];
            }
        }

        if (array_key_exists('total_floors', $validated)) {
            if ($validated['total_floors'] === null) {
                return [
                    'total_floors' => null,
                    'floor_labels' => null,
                ];
            }

            $total = max(0, (int) $validated['total_floors']);
            $existingLabels = is_array($existing?->floor_labels) ? $existing->floor_labels : [];
            $includeGround = array_key_exists('include_ground', $validated)
                ? (bool) $validated['include_ground']
                : ($existingLabels === [] || in_array('Ground Floor', $existingLabels, true));
            $includeBasement = array_key_exists('include_basement', $validated)
                ? (bool) $validated['include_basement']
                : in_array('Basement', $existingLabels, true);

            return [
                'total_floors' => $total,
                'floor_labels' => RoomFloorResolver::buildFloorLabels($total, $includeGround, $includeBasement),
            ];
        }

        return [
            'total_floors' => $existing?->total_floors,
            'floor_labels' => $existing?->floor_labels,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeRoomType(RoomType $rt, int $roomsCount): array
    {
        return [
            'id' => $rt->id,
            'code' => $rt->code,
            'name' => $rt->name,
            'description' => $rt->description,
            'is_exclusive' => (bool) $rt->is_exclusive,
            'is_system' => (bool) $rt->is_system,
            'is_active' => (bool) $rt->is_active,
            'sort_order' => (int) $rt->sort_order,
            'rooms_count' => $roomsCount,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeTaskType(TaskTypeOption $tt, int $slotsCount, int $dprTasksCount): array
    {
        return [
            'id' => $tt->id,
            'code' => $tt->code,
            'name' => $tt->name,
            'description' => $tt->description,
            'scope' => strtoupper((string) ($tt->scope ?: 'ALL')),
            'color' => TaskTypeOption::normalizeHexColor($tt->color) ?? TaskTypeOption::defaultColorFor($tt->code),
            'counts_toward_duty_hours' => (bool) $tt->counts_toward_duty_hours,
            'occupies_room' => (bool) $tt->occupies_room,
            'is_batch_conflict_eligible' => (bool) $tt->is_batch_conflict_eligible,
            'priority_rank' => (int) $tt->priority_rank,
            'is_system' => (bool) $tt->is_system,
            'is_active' => (bool) $tt->is_active,
            'sort_order' => (int) $tt->sort_order,
            'slots_count' => $slotsCount,
            'dpr_tasks_count' => $dprTasksCount,
            'usage_count' => $slotsCount + $dprTasksCount,
        ];
    }
}
