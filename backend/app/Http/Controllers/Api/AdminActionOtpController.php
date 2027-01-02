<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Batch;
use App\Models\Building;
use App\Models\Campus;
use App\Models\OcsDivision;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\TaskTypeOption;
use App\Models\User;
use App\Services\AdminActionOtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class AdminActionOtpController extends Controller
{
    public function __construct(
        private readonly AdminActionOtpService $actionOtpService,
    ) {}

    public function challenge(Request $request): JsonResponse
    {
        if ($request->filled('action_type')) {
            $request->merge(['action_type' => strtoupper(trim((string) $request->input('action_type')))]);
        }
        if ($request->filled('entity_type')) {
            $request->merge(['entity_type' => strtoupper(trim((string) $request->input('entity_type')))]);
        }

        $validated = $request->validate([
            'action_type' => ['required', 'string', Rule::in(AdminActionOtpService::ACTION_TYPES)],
            'entity_type' => ['required', 'string', Rule::in(AdminActionOtpService::ENTITY_TYPES)],
            'entity_id' => ['required', 'integer', 'min:1'],
        ]);

        /** @var User $actor */
        $actor = $request->user();
        $entityType = (string) $validated['entity_type'];
        $entityId = (int) $validated['entity_id'];

        if ($denied = $this->authorizeChallengeTarget($actor, $entityType, $entityId)) {
            return $denied;
        }

        return $this->actionOtpService->issueChallenge(
            actor: $actor,
            actionType: (string) $validated['action_type'],
            entityType: $entityType,
            entityId: $entityId,
        );
    }

    private function authorizeChallengeTarget(User $actor, string $entityType, int $entityId): ?JsonResponse
    {
        $wingCampusIds = $actor->wingRestrictedCampusIds();
        $canAccessWing = static fn (int $cid): bool => $wingCampusIds === null || in_array($cid, $wingCampusIds, true);

        switch ($entityType) {
            case 'USER':
                $target = User::query()->with('faculty.campusAssignments')->find($entityId);
                if ($target === null) {
                    return response()->json(['success' => false, 'message' => 'Target user not found.'], 404);
                }
                if ($target->isSupportOwner()) {
                    return response()->json(['success' => false, 'message' => 'Forbidden: cannot target this account.'], 403);
                }
                if ($wingCampusIds !== null && ($target->isSuperAdmin() || ! collect($wingCampusIds)->contains(fn (int $cid): bool => $cid > 0 && $target->isVisibleInCampus($cid)))) {
                    return response()->json(['success' => false, 'message' => 'Forbidden: target user is outside your assigned wing.'], 403);
                }
                break;

            case 'CAMPUS':
                $campus = Campus::query()->find($entityId);
                if ($campus === null) {
                    return response()->json(['success' => false, 'message' => 'Target campus not found.'], 404);
                }
                if (! $canAccessWing((int) $campus->id)) {
                    return response()->json(['success' => false, 'message' => 'Forbidden: target campus is outside your assigned wing.'], 403);
                }
                break;

            case 'DIVISION':
                $division = OcsDivision::query()->find($entityId);
                if ($division === null) {
                    return response()->json(['success' => false, 'message' => 'Target division not found.'], 404);
                }
                if (! $canAccessWing((int) $division->campus_id)) {
                    return response()->json(['success' => false, 'message' => 'Forbidden: target division is outside your assigned wing.'], 403);
                }
                break;

            case 'BUILDING':
                $building = Building::query()->find($entityId);
                if ($building === null) {
                    return response()->json(['success' => false, 'message' => 'Target building not found.'], 404);
                }
                if (! $canAccessWing((int) $building->campus_id)) {
                    return response()->json(['success' => false, 'message' => 'Forbidden: target building is outside your assigned wing.'], 403);
                }
                break;

            case 'ROOM':
                $room = Room::query()->find($entityId);
                if ($room === null) {
                    return response()->json(['success' => false, 'message' => 'Target room not found.'], 404);
                }
                if (! $canAccessWing((int) $room->campus_id)) {
                    return response()->json(['success' => false, 'message' => 'Forbidden: target room is outside your assigned wing.'], 403);
                }
                break;

            case 'BATCH':
                $batch = Batch::query()->find($entityId);
                if ($batch === null) {
                    return response()->json(['success' => false, 'message' => 'Target batch not found.'], 404);
                }
                if (! $canAccessWing((int) $batch->campus_id)) {
                    return response()->json(['success' => false, 'message' => 'Forbidden: target batch is outside your assigned wing.'], 403);
                }
                break;

            case 'ROOM_TYPE':
                if (! RoomType::query()->whereKey($entityId)->exists()) {
                    return response()->json(['success' => false, 'message' => 'Target room type not found.'], 404);
                }
                break;

            case 'TASK_TYPE':
                if (! TaskTypeOption::query()->whereKey($entityId)->exists()) {
                    return response()->json(['success' => false, 'message' => 'Target task type not found.'], 404);
                }
                break;
        }

        return null;
    }
}
