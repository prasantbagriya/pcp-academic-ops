<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\AuditTrail;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyCampusAssignment;
use App\Models\FloorInchargeWarning;
use App\Models\FloorMissedEscalation;
use App\Models\ImportRun;
use App\Models\MonitoringLog;
use App\Models\OcsSlot;
use App\Models\OfficeComplianceScore;
use App\Models\OperationalPolicy;
use App\Models\PunctualityObjection;
use App\Models\Room;
use App\Models\SchedulePublication;
use App\Models\StaffNotice;
use App\Models\StaffScopeSnapshot;
use App\Models\TeacherDailyEodReport;
use App\Models\TeacherNotice;
use App\Models\TeacherPunctualityFlag;
use App\Models\User;
use App\Services\AdminActionOtpService;
use App\Services\AdminUserQueryService;
use App\Support\PermissionCatalog;
use App\Support\RoomFloorResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class AdminUserController extends Controller
{
    public function __construct(
        private readonly AdminActionOtpService $actionOtpService,
        private readonly AdminUserQueryService $userQueryService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        $actorWingIds = $actor->wingRestrictedCampusIds();
        $query = $this->userQueryService->buildScopedQuery($actor, $request);
        $paginated = $this->userQueryService->paginate(
            $query,
            $request,
            fn (User $u): array => $this->serializeManagedUser($u),
        );
        $includeLookups = $request->query('lookups', '1') !== '0';

        $data = [
            'users' => $paginated['items'],
            'meta' => $paginated['meta'],
        ];

        if ($includeLookups) {
            $manageableRoles = array_values(array_filter(
                UserRole::cases(),
                static function (UserRole $r) use ($actorWingIds): bool {
                    if ($r === UserRole::PLATFORM_OWNER) {
                        return false;
                    }
                    if ($actorWingIds !== null) {
                        return in_array($r, [
                            UserRole::SCHEDULER,
                            UserRole::QA_MANAGER,
                            UserRole::BUILDING_INCHARGE,
                            UserRole::FLOOR_INCHARGE,
                            UserRole::TEACHER,
                        ], true);
                    }

                    return true;
                },
            ));
            $roleDefaults = [];
            foreach ($manageableRoles as $roleCase) {
                $roleDefaults[$roleCase->value] = PermissionCatalog::defaultsForRole(
                    $roleCase,
                    $roleCase === UserRole::ADMIN_HEAD,
                );
            }

            $data['permission_catalog'] = PermissionCatalog::all();
            $data['role_defaults'] = $roleDefaults;
            $data['roles'] = array_map(fn (UserRole $r): array => [
                'value' => $r->value,
                'label' => $r->label(),
            ], $manageableRoles);
            $data['campuses'] = Campus::query()
                ->when($actorWingIds !== null, fn ($q) => $q->whereIn('id', $actorWingIds))
                ->orderBy('sort_order')
                ->get(['id', 'code', 'name', 'short_name']);
            $data['buildings'] = Building::query()
                ->with('campus:id,code')
                ->when($actorWingIds !== null, fn ($q) => $q->whereIn('campus_id', $actorWingIds))
                ->orderBy('sort_order')
                ->get(['id', 'campus_id', 'code', 'name'])
                ->map(fn (Building $b): array => [
                    'id' => $b->id,
                    'campus_id' => $b->campus_id,
                    'campus_code' => $b->campus?->code,
                    'code' => $b->code,
                    'name' => $b->name,
                ])
                ->values()
                ->all();
            $data['floor_options'] = RoomFloorResolver::standardFloorOptions();
            $data['rooms'] = Room::query()
                ->with(['campus:id,code', 'building:id,code,name'])
                ->where('is_active', true)
                ->when($actorWingIds !== null, fn ($q) => $q->whereIn('campus_id', $actorWingIds))
                ->orderBy('campus_id')
                ->orderBy('building_id')
                ->orderBy('floor_number')
                ->orderBy('room_no')
                ->get(['id', 'campus_id', 'building_id', 'room_no', 'room_type', 'floor_number', 'floor_label'])
                ->map(fn (Room $r): array => [
                    'id' => $r->id,
                    'campus_id' => $r->campus_id,
                    'campus_code' => $r->campus?->code,
                    'building_id' => $r->building_id,
                    'building_code' => $r->building?->code,
                    'building_name' => $r->building?->name,
                    'room_no' => $r->room_no,
                    'room_type' => $r->room_type,
                    'floor_number' => $r->floor_number,
                    'floor_label' => $r->floor_label,
                ])
                ->values()
                ->all();
            $data['unlinked_faculty'] = Faculty::query()
                ->whereNull('user_id')
                ->when($actorWingIds !== null, fn ($q) => $q->whereIn('home_campus_id', $actorWingIds))
                ->orderBy('faculty_code')
                ->get(['id', 'faculty_code', 'emp_code', 'name', 'subject', 'home_campus_id']);
        }

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $request->user();
        $validKeys = PermissionCatalog::keys();

        $minPasswordLen = max(8, (int) config('auth.min_password_length', 12));
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'email' => ['required', 'email', 'max:160', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:24'],
            'password' => ['required', 'string', "min:{$minPasswordLen}", 'max:128'],
            'role' => ['required', 'string', Rule::in(array_map(
                fn (UserRole $r) => $r->value,
                array_filter(UserRole::cases(), fn (UserRole $r): bool => $r !== UserRole::PLATFORM_OWNER),
            ))],
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'assigned_building_id' => ['nullable', 'integer', 'exists:buildings,id'],
            'assigned_building_ids' => ['nullable', 'array'],
            'assigned_building_ids.*' => ['integer', 'exists:buildings,id'],
            'assigned_floor' => ['nullable', 'string', 'max:32'],
            'assigned_floors' => ['nullable', 'array'],
            'assigned_floors.*' => ['string', 'max:32'],
            'assigned_room_ids' => ['nullable', 'array'],
            'assigned_room_ids.*' => ['integer', 'exists:rooms,id'],
            'employee_code' => ['nullable', 'string', 'max:32'],
            'department' => ['nullable', 'string', 'max:80'],
            'designation' => ['nullable', 'string', 'max:64'],
            'is_active' => ['sometimes', 'boolean'],
            'is_super_admin' => ['sometimes', 'boolean'],
            'must_change_password' => ['sometimes', 'boolean'],
            'two_factor_otp_enabled' => ['sometimes', 'boolean'],
            'use_role_defaults' => ['sometimes', 'boolean'],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', Rule::in($validKeys)],
            'faculty_id' => ['nullable', 'integer', 'exists:faculty,id'],
            'create_faculty_code' => ['nullable', 'string', 'max:32', 'unique:faculty,faculty_code'],
            'faculty_subject' => ['nullable', 'string', 'max:64'],
            'faculty_visibility_mode' => ['nullable', 'string', Rule::in(['GLOBAL', 'WING_SCOPED'])],
            'faculty_visible_campus_ids' => ['nullable', 'array'],
            'faculty_visible_campus_ids.*' => ['integer', 'exists:campuses,id'],
            'visibility_mode' => ['nullable', 'string', Rule::in(['GLOBAL', 'WING_SCOPED'])],
            'visible_campus_ids' => ['nullable', 'array'],
            'visible_campus_ids.*' => ['integer', 'exists:campuses,id'],
        ]);

        $role = UserRole::from($validated['role']);
        if ($role === UserRole::ADMIN_HEAD && array_key_exists('is_super_admin', $validated) && ! (bool) $validated['is_super_admin']) {
            return response()->json([
                'success' => false,
                'message' => 'Primary Role "Super Admin (All Wings)" always includes full Super Admin privileges. Choose Academic Head (Wing Head) or another role for scoped access.',
            ], 422);
        }
        if ($role === UserRole::ACADEMIC_HEAD && ! empty($validated['is_super_admin'])) {
            return response()->json([
                'success' => false,
                'message' => 'Academic Head is a wing-scoped post. Pick "Super Admin (All Wings)" if this user should manage all branches.',
            ], 422);
        }
        $isSuperAdmin = (bool) ($validated['is_super_admin'] ?? ($role === UserRole::ADMIN_HEAD));
        if (! $actor->isSuperAdmin() && ($isSuperAdmin || in_array($role, [UserRole::ADMIN_HEAD, UserRole::ACADEMIC_HEAD, UserRole::CA_ACCOUNTS], true))) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Super Admin can create Super Admin, Academic Head, or CA / Accounts roles.',
            ], 403);
        }
        $useDefaults = (bool) ($validated['use_role_defaults'] ?? true);

        $buildingIds = [];
        if (array_key_exists('assigned_building_ids', $validated) && is_array($validated['assigned_building_ids'])) {
            $buildingIds = array_values(array_unique(array_filter(array_map('intval', $validated['assigned_building_ids']), fn (int $id): bool => $id > 0)));
        }
        $assignedBuildingId = $buildingIds[0] ?? (isset($validated['assigned_building_id']) ? (int) $validated['assigned_building_id'] : null);
        if ($buildingIds === [] && $assignedBuildingId !== null) {
            $buildingIds = [$assignedBuildingId];
        }

        $campusId = isset($validated['campus_id']) ? (int) $validated['campus_id'] : null;
        if ($assignedBuildingId !== null) {
            $bld = Building::query()->find($assignedBuildingId);
            if (! in_array($role, [UserRole::BUILDING_INCHARGE, UserRole::FLOOR_INCHARGE], true) && count($buildingIds) === 1 && $campusId !== null && $bld !== null && $bld->campus_id !== $campusId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Assigned Building does not belong to the selected Campus.',
                ], 422);
            }
            if ($campusId === null && $bld !== null) {
                $campusId = $bld->campus_id;
            }
        }
        $actorWingIds = $actor->wingRestrictedCampusIds();
        if ($actorWingIds !== null && ($campusId === null || ! in_array($campusId, $actorWingIds, true))) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can only create accounts within their assigned wing(s).',
            ], 403);
        }
        if ($buildingIds !== []) {
            if ($actorWingIds !== null) {
                $foreignBuildingExists = Building::query()
                    ->whereIn('id', $buildingIds)
                    ->whereNotIn('campus_id', $actorWingIds)
                    ->exists();
                if ($foreignBuildingExists) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Forbidden: Wing Admin cannot assign buildings belonging to another wing.',
                    ], 403);
                }
            } elseif (! in_array($role, [UserRole::BUILDING_INCHARGE, UserRole::FLOOR_INCHARGE], true) && $campusId !== null) {
                $mismatchedBuildingExists = Building::query()
                    ->whereIn('id', $buildingIds)
                    ->where('campus_id', '!=', $campusId)
                    ->exists();
                if ($mismatchedBuildingExists) {
                    return response()->json([
                        'success' => false,
                        'message' => 'One or more assigned buildings do not belong to the selected Campus.',
                    ], 422);
                }
            }
        }
        $assignedFloor = isset($validated['assigned_floor']) && trim((string) $validated['assigned_floor']) !== ''
            ? trim((string) $validated['assigned_floor'])
            : null;
        $assignedFloors = [];
        if (array_key_exists('assigned_floors', $validated) && is_array($validated['assigned_floors'])) {
            $assignedFloors = array_values(array_unique(array_filter(
                array_map(static fn (mixed $f): string => trim((string) $f), $validated['assigned_floors']),
                static fn (string $f): bool => $f !== '' && strtoupper($f) !== 'ALL',
            )));
            $assignedFloor = count($assignedFloors) === 1 ? $assignedFloors[0] : null;
        } elseif ($assignedFloor !== null) {
            $assignedFloors = [$assignedFloor];
        }
        $roomIds = array_key_exists('assigned_room_ids', $validated) && is_array($validated['assigned_room_ids'])
            ? array_values(array_unique(array_filter(array_map('intval', $validated['assigned_room_ids']), static fn (int $id): bool => $id > 0)))
            : [];
        if ($roomIds !== []) {
            if ($actorWingIds !== null) {
                $foreignRoomExists = Room::query()
                    ->whereIn('id', $roomIds)
                    ->whereNotIn('campus_id', $actorWingIds)
                    ->exists();
                if ($foreignRoomExists) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Forbidden: Wing Admin cannot assign rooms belonging to another wing.',
                    ], 403);
                }
            }
            if ($campusId === null) {
                $firstRoomCampusId = Room::query()->whereKey($roomIds[0])->value('campus_id');
                if ($firstRoomCampusId !== null) {
                    $campusId = (int) $firstRoomCampusId;
                }
            }
        }
        $userVisibility = $this->resolveUserVisibilityScope(
            role: $role,
            isSuperAdmin: $isSuperAdmin,
            rawMode: $validated['visibility_mode'] ?? $validated['faculty_visibility_mode'] ?? null,
            rawCampusIds: $validated['visible_campus_ids'] ?? $validated['faculty_visible_campus_ids'] ?? [],
            fallbackCampusId: $campusId,
            buildingIds: $buildingIds,
        );
        if ($campusId === null && $userVisibility['mode'] === 'WING_SCOPED' && $userVisibility['campus_ids'] !== []) {
            $campusId = $userVisibility['campus_ids'][0];
        }
        if ($role === UserRole::ACADEMIC_HEAD && ($userVisibility['mode'] === 'GLOBAL' || $userVisibility['campus_ids'] === [])) {
            return response()->json([
                'success' => false,
                'message' => 'Academic Head manages a specific wing. Select at least one Wing / Campus (use Super Admin for all wings).',
            ], 422);
        }
        if ($actorWingIds !== null && ($userVisibility['mode'] === 'GLOBAL' || $campusId === null || ! in_array($campusId, $actorWingIds, true) || array_diff($userVisibility['campus_ids'], $actorWingIds) !== [])) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin accounts cannot grant Global or cross-wing access.',
            ], 403);
        }
        if ($actorWingIds !== null && ! $useDefaults) {
            $requestedPerms = array_values(array_unique(array_map('strval', $validated['permissions'] ?? [])));
            $restrictedPerms = array_intersect(
                ['user_access_management', 'mailbox_management', 'ca_payroll_approval'],
                $requestedPerms,
            );
            if ($restrictedPerms !== []) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: only Super Admin can delegate User Management, Domain Email Manager, or CA Payroll permissions.',
                ], 403);
            }
            $unauthorizedDelegations = array_diff($requestedPerms, $actor->resolvedPermissions());
            if ($unauthorizedDelegations !== []) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Admin cannot grant permissions they do not hold themselves.',
                ], 403);
            }
        }

        if ($actorWingIds !== null && ! empty($validated['faculty_id'])) {
            $preLinkedFac = Faculty::query()->with('campusAssignments')->find((int) $validated['faculty_id']);
            if ($preLinkedFac !== null && ! collect($actorWingIds)->contains(fn (int $cid): bool => $cid > 0 && $preLinkedFac->isVisibleInCampus($cid))) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Admin cannot link a faculty profile outside their assigned wing.',
                ], 403);
            }
        }

        $createdUser = DB::transaction(function () use (
            $actor,
            $validated,
            $role,
            $isSuperAdmin,
            $useDefaults,
            $campusId,
            $assignedBuildingId,
            $buildingIds,
            $assignedFloor,
            $assignedFloors,
            $roomIds,
            $userVisibility
        ): User {
            $user = new User([
                'name' => trim($validated['name']),
                'email' => strtolower(trim($validated['email'])),
                'phone' => isset($validated['phone']) && trim((string) $validated['phone']) !== '' ? trim((string) $validated['phone']) : null,
                'password' => $validated['password'],
                'department' => $validated['department'] ?? null,
            ]);
            $user->role = $role;
            $user->campus_id = $campusId;
            $user->assigned_building_id = $assignedBuildingId;
            $user->assigned_floor = $assignedFloor;
            $user->assigned_floors = $assignedFloors !== [] ? $assignedFloors : null;
            $user->visibility_mode = $userVisibility['mode'];
            $user->visible_campus_ids = $userVisibility['campus_ids'];
            $user->employee_code = $validated['employee_code'] ?? null;
            $user->designation = $validated['designation'] ?? $role->label();
            $user->is_active = (bool) ($validated['is_active'] ?? true);
            $user->is_super_admin = $isSuperAdmin;
            if (array_key_exists('must_change_password', $validated)) {
                $user->must_change_password = (bool) $validated['must_change_password'];
            }
            if (array_key_exists('two_factor_otp_enabled', $validated)) {
                $user->two_factor_otp_enabled = (bool) $validated['two_factor_otp_enabled'];
            }
            $user->permissions = ($isSuperAdmin || $useDefaults)
                ? null
                : array_values(array_unique($validated['permissions'] ?? []));
            $user->save();

            if ($buildingIds !== []) {
                $user->assignedBuildings()->sync($buildingIds);
            }
            if ($roomIds !== [] && Schema::hasTable('user_room_assignments')) {
                $user->assignedRooms()->sync($roomIds);
            }
            if (in_array($user->role, [UserRole::FLOOR_INCHARGE, UserRole::BUILDING_INCHARGE], true)) {
                StaffScopeSnapshot::recordForToday($user->fresh(['assignedBuildings', 'assignedRooms']), $actor->id);
            }

            if (! empty($validated['faculty_id'])) {
                $linkedFac = Faculty::query()
                    ->where('id', (int) $validated['faculty_id'])
                    ->whereNull('user_id')
                    ->first();
                if ($linkedFac !== null) {
                    $linkedFac->update([
                        'user_id' => $user->id,
                        'email' => $user->email,
                        'phone' => $user->phone ?: $linkedFac->phone,
                        'home_campus_id' => $user->campus_id ?? $linkedFac->home_campus_id,
                    ]);
                    $this->syncFacultyVisibility(
                        $linkedFac,
                        $validated['faculty_visibility_mode'] ?? null,
                        $validated['faculty_visible_campus_ids'] ?? [],
                        $user->campus_id ?? $linkedFac->home_campus_id,
                    );
                }
            } elseif (! empty($validated['create_faculty_code'])) {
                $defaultFacMode = $validated['faculty_visibility_mode']
                    ?? ($user->campus_id !== null ? 'WING_SCOPED' : 'GLOBAL');
                $createdFac = Faculty::query()->create([
                    'user_id' => $user->id,
                    'emp_code' => $validated['employee_code'] ?? null,
                    'faculty_code' => strtoupper(trim($validated['create_faculty_code'])),
                    'name' => $user->name,
                    'subject' => $validated['faculty_subject'] ?? null,
                    'department' => $validated['department'] ?? ($validated['faculty_subject'] ?? null),
                    'phone' => $user->phone,
                    'email' => $user->email,
                    'home_campus_id' => $user->campus_id,
                    'designation' => $user->designation ?? 'FACULTY',
                    'visibility_mode' => strtoupper((string) $defaultFacMode),
                ]);
                $this->syncFacultyVisibility(
                    $createdFac,
                    $defaultFacMode,
                    $validated['faculty_visible_campus_ids'] ?? [],
                    $user->campus_id,
                );
            }

            AuditTrail::query()->create([
                'actor_user_id' => $actor->id,
                'entity_type' => 'user',
                'entity_id' => $user->id,
                'action' => 'ADMIN_USER_CREATED',
                'old_values' => null,
                'new_values' => [
                    'email' => $user->email,
                    'role' => $user->role->value,
                    'is_super_admin' => $user->is_super_admin,
                    'assigned_building_ids' => $buildingIds,
                    'assigned_floors' => $assignedFloors,
                    'assigned_room_ids' => $roomIds,
                    'permissions' => $user->resolvedPermissions(),
                ],
                'reason' => 'Created by Super Admin in Access Control Manager',
                'created_at' => now(),
            ]);

            return $user;
        });

        return response()->json([
            'success' => true,
            'message' => "User {$createdUser->name} created successfully.",
            'data' => [
                'user' => $this->serializeManagedUser($createdUser->fresh(['campus', 'assignedBuilding', 'assignedBuildings.campus', 'assignedRooms.building', 'faculty.homeCampus', 'faculty.campusAssignments.campus'])),
            ],
        ], 201);
    }

    public function update(Request $request, User $targetUser): JsonResponse
    {
        if ($targetUser->isSupportOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: isolated owner account is outside institute user management.',
            ], 403);
        }

        $actor = $request->user();
        $validKeys = PermissionCatalog::keys();

        $minPasswordLen = max(8, (int) config('auth.min_password_length', 12));
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:160'],
            'email' => ['sometimes', 'required', 'email', 'max:160', Rule::unique('users', 'email')->ignore($targetUser->id)],
            'phone' => ['nullable', 'string', 'max:24'],
            'password' => ['nullable', 'string', "min:{$minPasswordLen}", 'max:128'],
            'role' => ['sometimes', 'required', 'string', Rule::in(array_map(
                fn (UserRole $r) => $r->value,
                array_filter(UserRole::cases(), fn (UserRole $r): bool => $r !== UserRole::PLATFORM_OWNER),
            ))],
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'assigned_building_id' => ['nullable', 'integer', 'exists:buildings,id'],
            'assigned_building_ids' => ['nullable', 'array'],
            'assigned_building_ids.*' => ['integer', 'exists:buildings,id'],
            'assigned_floor' => ['nullable', 'string', 'max:32'],
            'assigned_floors' => ['nullable', 'array'],
            'assigned_floors.*' => ['string', 'max:32'],
            'assigned_room_ids' => ['nullable', 'array'],
            'assigned_room_ids.*' => ['integer', 'exists:rooms,id'],
            'employee_code' => ['nullable', 'string', 'max:32'],
            'department' => ['nullable', 'string', 'max:80'],
            'designation' => ['nullable', 'string', 'max:64'],
            'is_active' => ['sometimes', 'boolean'],
            'is_super_admin' => ['sometimes', 'boolean'],
            'must_change_password' => ['sometimes', 'boolean'],
            'two_factor_otp_enabled' => ['sometimes', 'boolean'],
            'use_role_defaults' => ['sometimes', 'boolean'],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', Rule::in($validKeys)],
            'faculty_visibility_mode' => ['nullable', 'string', Rule::in(['GLOBAL', 'WING_SCOPED'])],
            'faculty_visible_campus_ids' => ['nullable', 'array'],
            'faculty_visible_campus_ids.*' => ['integer', 'exists:campuses,id'],
            'visibility_mode' => ['nullable', 'string', Rule::in(['GLOBAL', 'WING_SCOPED'])],
            'visible_campus_ids' => ['nullable', 'array'],
            'visible_campus_ids.*' => ['integer', 'exists:campuses,id'],
        ]);

        $nextRole = isset($validated['role']) ? UserRole::from($validated['role']) : $targetUser->role;
        $hasMultiBuildings = array_key_exists('assigned_building_ids', $validated);
        $nextBuildingIds = $hasMultiBuildings
            ? array_values(array_unique(array_filter(array_map('intval', $validated['assigned_building_ids'] ?? []), fn (int $id): bool => $id > 0)))
            : $targetUser->assignedBuildingIds();

        $nextBuildingId = $hasMultiBuildings
            ? ($nextBuildingIds[0] ?? null)
            : (array_key_exists('assigned_building_id', $validated)
                ? ($validated['assigned_building_id'] ? (int) $validated['assigned_building_id'] : null)
                : $targetUser->assigned_building_id);
        if (! $hasMultiBuildings && array_key_exists('assigned_building_id', $validated)) {
            $nextBuildingIds = $nextBuildingId !== null ? [$nextBuildingId] : [];
        }

        $nextCampusId = array_key_exists('campus_id', $validated)
            ? ($validated['campus_id'] ? (int) $validated['campus_id'] : null)
            : $targetUser->campus_id;
        if ($nextBuildingId !== null) {
            $bld = Building::query()->find($nextBuildingId);
            if (! in_array($nextRole, [UserRole::BUILDING_INCHARGE, UserRole::FLOOR_INCHARGE], true) && count($nextBuildingIds) === 1 && $nextCampusId !== null && $bld !== null && $bld->campus_id !== $nextCampusId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Assigned Building does not belong to the selected Campus.',
                ], 422);
            }
            if ($nextCampusId === null && $bld !== null) {
                $nextCampusId = $bld->campus_id;
            }
        }
        $hasMultiRooms = array_key_exists('assigned_room_ids', $validated);
        $nextRoomIds = $hasMultiRooms
            ? array_values(array_unique(array_filter(array_map('intval', $validated['assigned_room_ids'] ?? []), static fn (int $id): bool => $id > 0)))
            : $targetUser->assignedRoomIds();
        $hasMultiFloors = array_key_exists('assigned_floors', $validated);
        $nextFloors = $hasMultiFloors
            ? array_values(array_unique(array_filter(
                array_map(static fn (mixed $f): string => trim((string) $f), $validated['assigned_floors'] ?? []),
                static fn (string $f): bool => $f !== '' && strtoupper($f) !== 'ALL',
            )))
            : $targetUser->assignedFloorLabels();
        $actorWingIds = $request->user()->wingRestrictedCampusIds();
        if ($actorWingIds !== null && $nextRoomIds !== [] && $hasMultiRooms) {
            $foreignRoomExists = Room::query()
                ->whereIn('id', $nextRoomIds)
                ->whereNotIn('campus_id', $actorWingIds)
                ->exists();
            if ($foreignRoomExists) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Admin cannot assign rooms belonging to another wing.',
                ], 403);
            }
        }
        if ($nextCampusId === null && $nextRoomIds !== [] && $hasMultiRooms) {
            $firstRoomCampusId = Room::query()->whereKey($nextRoomIds[0])->value('campus_id');
            if ($firstRoomCampusId !== null) {
                $nextCampusId = (int) $firstRoomCampusId;
            }
        }
        if ($actorWingIds !== null && $nextBuildingIds !== []) {
            $foreignBuildingExists = Building::query()
                ->whereIn('id', $nextBuildingIds)
                ->whereNotIn('campus_id', $actorWingIds)
                ->exists();
            if ($foreignBuildingExists) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Admin cannot assign buildings belonging to another wing.',
                ], 403);
            }
        }

        $nextSuperAdmin = array_key_exists('is_super_admin', $validated)
            ? (bool) $validated['is_super_admin']
            : (bool) $targetUser->is_super_admin;
        if ($nextRole === UserRole::ADMIN_HEAD && array_key_exists('is_super_admin', $validated) && ! (bool) $validated['is_super_admin']) {
            return response()->json([
                'success' => false,
                'message' => 'Primary Role "Super Admin (All Wings)" always includes full Super Admin privileges. Choose Academic Head (Wing Head) or another role for scoped access.',
            ], 422);
        }
        if ($nextRole === UserRole::ACADEMIC_HEAD && $nextSuperAdmin) {
            return response()->json([
                'success' => false,
                'message' => 'Academic Head is a wing-scoped post. Pick "Super Admin (All Wings)" if this user should manage all branches.',
            ], 422);
        }
        $nextActive = array_key_exists('is_active', $validated)
            ? (bool) $validated['is_active']
            : (bool) $targetUser->is_active;

        $guardError = $this->ensureSafeAdminState(
            actor: $actor,
            targetUser: $targetUser,
            nextRole: $nextRole,
            nextSuperAdmin: $nextSuperAdmin,
            nextActive: $nextActive,
            isDeletion: false,
        );
        if ($guardError !== null) {
            return $guardError;
        }

        if ($nextRole === UserRole::ACADEMIC_HEAD) {
            $effVis = $this->resolveUserVisibilityScope(
                role: $nextRole,
                isSuperAdmin: false,
                rawMode: $validated['visibility_mode']
                    ?? $validated['faculty_visibility_mode']
                    ?? $targetUser->visibility_mode,
                rawCampusIds: $validated['visible_campus_ids']
                    ?? $validated['faculty_visible_campus_ids']
                    ?? (is_array($targetUser->visible_campus_ids) ? $targetUser->visible_campus_ids : []),
                fallbackCampusId: $nextCampusId,
                buildingIds: $nextBuildingIds,
            );
            if ($effVis['mode'] === 'GLOBAL' || $effVis['campus_ids'] === []) {
                return response()->json([
                    'success' => false,
                    'message' => 'Academic Head manages a specific wing. Select at least one Wing / Campus (use Super Admin for all wings).',
                ], 422);
            }
        }

        $actorWingIds = $actor->wingRestrictedCampusIds();
        if ($actorWingIds !== null) {
            if (! in_array($nextRole, [UserRole::SCHEDULER, UserRole::QA_MANAGER, UserRole::BUILDING_INCHARGE, UserRole::FLOOR_INCHARGE, UserRole::TEACHER], true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Academic Head can only assign Scheduler, Q & A Manager, Building Incharge, Floor Manager, or Teacher roles.',
                ], 403);
            }
            if ($nextCampusId === null || ! in_array($nextCampusId, $actorWingIds, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Admin cannot move a user to another campus or Global scope.',
                ], 403);
            }
            $requestedModes = [
                strtoupper((string) ($validated['visibility_mode'] ?? '')),
                strtoupper((string) ($validated['faculty_visibility_mode'] ?? '')),
            ];
            if (in_array('GLOBAL', $requestedModes, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: only Super Admin can grant Global cross-wing visibility.',
                ], 403);
            }
            $requestedCampusLists = array_merge(
                array_map('intval', $validated['visible_campus_ids'] ?? []),
                array_map('intval', $validated['faculty_visible_campus_ids'] ?? []),
            );
            $requestedCampusLists = array_filter($requestedCampusLists, static fn (int $cid): bool => $cid > 0);
            if (array_diff($requestedCampusLists, $actorWingIds) !== []) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Admin accounts cannot grant cross-wing campus visibility.',
                ], 403);
            }
            if (array_key_exists('permissions', $validated)) {
                $requestedPerms = array_values(array_unique(array_map('strval', $validated['permissions'] ?? [])));
                $actorPerms = $actor->resolvedPermissions();
                $targetExistingPerms = $targetUser->resolvedPermissions();
                foreach (['user_access_management', 'mailbox_management', 'ca_payroll_approval'] as $restrictedKey) {
                    if (in_array($restrictedKey, $requestedPerms, true) && ! $targetUser->hasPermission($restrictedKey)) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Forbidden: only Super Admin can delegate User Management, Domain Email Manager, or CA Payroll permissions.',
                        ], 403);
                    }
                }
                $newlyAddedPerms = array_diff($requestedPerms, $targetExistingPerms);
                $unauthorizedDelegations = array_diff($newlyAddedPerms, $actorPerms);
                if ($unauthorizedDelegations !== []) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Forbidden: Wing Admin cannot grant permissions they do not hold themselves.',
                    ], 403);
                }
            }
        }

        if ($targetUser->is_active && ! $nextActive) {
            $otpError = $this->actionOtpService->verifyRequest($request, $actor, 'DEACTIVATE', 'USER', $targetUser->id);
            if ($otpError !== null) {
                return $otpError;
            }
        }

        $oldSnapshot = [
            'role' => $targetUser->role->value,
            'is_active' => $targetUser->is_active,
            'is_super_admin' => $targetUser->is_super_admin,
            'campus_id' => $targetUser->campus_id,
            'visibility_mode' => strtoupper((string) ($targetUser->visibility_mode ?: 'WING_SCOPED')),
            'visible_campus_ids' => $targetUser->visibleCampusIds(),
            'permissions' => $targetUser->resolvedPermissions(),
        ];
        $leavingInchargeRole = in_array($targetUser->role, [UserRole::FLOOR_INCHARGE, UserRole::BUILDING_INCHARGE], true)
            && ! in_array($nextRole, [UserRole::FLOOR_INCHARGE, UserRole::BUILDING_INCHARGE], true);

        DB::transaction(function () use (
            $actor,
            $targetUser,
            $validated,
            $nextRole,
            $nextSuperAdmin,
            $nextActive,
            $nextCampusId,
            $nextBuildingId,
            $nextBuildingIds,
            $hasMultiBuildings,
            $nextRoomIds,
            $hasMultiRooms,
            $nextFloors,
            $hasMultiFloors,
            $oldSnapshot,
            $leavingInchargeRole
        ): void {
            // Capture pre-change scope snapshot BEFORE mutating any attribute on $targetUser.
            $scopeDirty = in_array($targetUser->role, [UserRole::FLOOR_INCHARGE, UserRole::BUILDING_INCHARGE], true)
                || in_array($nextRole, [UserRole::FLOOR_INCHARGE, UserRole::BUILDING_INCHARGE], true);
            if ($scopeDirty) {
                StaffScopeSnapshot::ensureBaseline($targetUser, $actor->id);
            }

            if (array_key_exists('name', $validated)) {
                $targetUser->name = trim($validated['name']);
            }
            if (array_key_exists('email', $validated)) {
                $targetUser->email = strtolower(trim($validated['email']));
            }
            if (array_key_exists('phone', $validated)) {
                $targetUser->phone = $validated['phone'] ?: null;
            }
            if (! empty($validated['password'])) {
                $targetUser->password = $validated['password'];
            }
            $targetUser->campus_id = $nextCampusId;
            if ($leavingInchargeRole && ! $hasMultiBuildings && ! array_key_exists('assigned_building_id', $validated)) {
                $targetUser->assigned_building_id = null;
            } elseif ($hasMultiBuildings || array_key_exists('assigned_building_id', $validated)) {
                $targetUser->assigned_building_id = $nextBuildingId;
            }
            if ($leavingInchargeRole && ! $hasMultiFloors && ! array_key_exists('assigned_floor', $validated)) {
                $targetUser->assigned_floor = null;
                $targetUser->assigned_floors = null;
            } elseif ($hasMultiFloors) {
                $targetUser->assigned_floors = $nextFloors !== [] ? $nextFloors : null;
                $targetUser->assigned_floor = count($nextFloors) === 1 ? $nextFloors[0] : null;
            } elseif (array_key_exists('assigned_floor', $validated)) {
                $singleFloor = ($validated['assigned_floor'] !== null && trim((string) $validated['assigned_floor']) !== '')
                    ? trim((string) $validated['assigned_floor'])
                    : null;
                $targetUser->assigned_floor = $singleFloor;
                $targetUser->assigned_floors = $singleFloor !== null ? [$singleFloor] : null;
            }
            if (array_key_exists('employee_code', $validated)) {
                $targetUser->employee_code = $validated['employee_code'] ?: null;
            }
            if (array_key_exists('department', $validated)) {
                $targetUser->department = $validated['department'] ?: null;
            }
            if (array_key_exists('designation', $validated)) {
                $targetUser->designation = $validated['designation'] ?: null;
            }

            $targetUser->role = $nextRole;
            $targetUser->is_super_admin = $nextSuperAdmin || $nextRole === UserRole::ADMIN_HEAD;
            $targetUser->is_active = $nextActive;
            if (array_key_exists('must_change_password', $validated)) {
                $targetUser->must_change_password = (bool) $validated['must_change_password'];
            }
            if (array_key_exists('two_factor_otp_enabled', $validated)) {
                $targetUser->two_factor_otp_enabled = (bool) $validated['two_factor_otp_enabled'];
            }
            if (! empty($validated['password'])) {
                $targetUser->failed_login_attempts = 0;
                $targetUser->locked_until = null;
            }

            $hasUserVisPayload = array_key_exists('visibility_mode', $validated)
                || array_key_exists('visible_campus_ids', $validated)
                || array_key_exists('faculty_visibility_mode', $validated)
                || array_key_exists('faculty_visible_campus_ids', $validated)
                || array_key_exists('campus_id', $validated)
                || $hasMultiBuildings;
            if ($hasUserVisPayload) {
                $resolvedVis = $this->resolveUserVisibilityScope(
                    role: $nextRole,
                    isSuperAdmin: $targetUser->is_super_admin,
                    rawMode: $validated['visibility_mode']
                        ?? $validated['faculty_visibility_mode']
                        ?? $targetUser->visibility_mode,
                    rawCampusIds: $validated['visible_campus_ids']
                        ?? $validated['faculty_visible_campus_ids']
                        ?? (is_array($targetUser->visible_campus_ids) ? $targetUser->visible_campus_ids : []),
                    fallbackCampusId: $nextCampusId,
                    buildingIds: $nextBuildingIds,
                );
                $targetUser->visibility_mode = $resolvedVis['mode'];
                $targetUser->visible_campus_ids = $resolvedVis['campus_ids'];
                if (
                    $resolvedVis['mode'] === 'WING_SCOPED'
                    && $resolvedVis['campus_ids'] !== []
                    && ($targetUser->campus_id === null || ! in_array((int) $targetUser->campus_id, $resolvedVis['campus_ids'], true))
                ) {
                    $targetUser->campus_id = $resolvedVis['campus_ids'][0];
                }
            }

            if ($targetUser->is_super_admin || (bool) ($validated['use_role_defaults'] ?? false)) {
                $targetUser->permissions = null;
            } elseif (array_key_exists('permissions', $validated)) {
                $targetUser->permissions = array_values(array_unique($validated['permissions'] ?? []));
            }

            $targetUser->save();

            if ($leavingInchargeRole && ! $hasMultiBuildings && ! array_key_exists('assigned_building_id', $validated)) {
                $targetUser->assignedBuildings()->sync([]);
            } elseif ($hasMultiBuildings || array_key_exists('assigned_building_id', $validated)) {
                $targetUser->assignedBuildings()->sync($nextBuildingIds);
            }
            if ($leavingInchargeRole && ! $hasMultiRooms && Schema::hasTable('user_room_assignments')) {
                $targetUser->assignedRooms()->sync([]);
            } elseif ($hasMultiRooms && Schema::hasTable('user_room_assignments')) {
                $targetUser->assignedRooms()->sync($nextRoomIds);
            }
            if ($scopeDirty) {
                StaffScopeSnapshot::recordForToday($targetUser->fresh(['assignedBuildings', 'assignedRooms']), $actor->id);
            }

            $linkedFaculty = Faculty::query()->where('user_id', $targetUser->id)->first();
            if ($linkedFaculty !== null) {
                $facUpdates = [];
                if (array_key_exists('name', $validated)) {
                    $facUpdates['name'] = $targetUser->name;
                }
                if (array_key_exists('email', $validated)) {
                    $facUpdates['email'] = $targetUser->email;
                }
                if (array_key_exists('phone', $validated)) {
                    $facUpdates['phone'] = $targetUser->phone;
                }
                if (array_key_exists('employee_code', $validated)) {
                    $facUpdates['emp_code'] = $targetUser->employee_code;
                }
                if (array_key_exists('department', $validated)) {
                    $facUpdates['department'] = $targetUser->department;
                }
                if (array_key_exists('designation', $validated)) {
                    $facUpdates['designation'] = $targetUser->designation;
                }
                if (array_key_exists('campus_id', $validated) && ($targetUser->campus_id !== null || ! $hasUserVisPayload)) {
                    $facUpdates['home_campus_id'] = $targetUser->campus_id;
                }
                if ($facUpdates !== []) {
                    $linkedFaculty->update($facUpdates);
                }
            }

            if ($hasUserVisPayload) {
                if ($linkedFaculty !== null && (
                    array_key_exists('faculty_visibility_mode', $validated)
                    || array_key_exists('faculty_visible_campus_ids', $validated)
                    || array_key_exists('visibility_mode', $validated)
                    || array_key_exists('visible_campus_ids', $validated)
                )) {
                    $this->syncFacultyVisibility(
                        $linkedFaculty,
                        $validated['faculty_visibility_mode']
                            ?? $validated['visibility_mode']
                            ?? $linkedFaculty->visibility_mode,
                        $validated['faculty_visible_campus_ids']
                            ?? $validated['visible_campus_ids']
                            ?? [],
                        $nextCampusId ?? $linkedFaculty->home_campus_id,
                    );
                }
            }

            $newResolvedPerms = $targetUser->resolvedPermissions();
            sort($newResolvedPerms);
            $oldResolvedPerms = $oldSnapshot['permissions'];
            sort($oldResolvedPerms);
            $newVisIds = $targetUser->visibleCampusIds();
            sort($newVisIds);
            $oldVisIds = $oldSnapshot['visible_campus_ids'];
            sort($oldVisIds);
            $securityScopeChanged = $oldSnapshot['role'] !== $targetUser->role->value
                || (bool) $oldSnapshot['is_super_admin'] !== (bool) $targetUser->is_super_admin
                || $oldSnapshot['campus_id'] !== $targetUser->campus_id
                || $oldSnapshot['visibility_mode'] !== strtoupper((string) ($targetUser->visibility_mode ?: 'WING_SCOPED'))
                || $oldVisIds !== $newVisIds
                || $oldResolvedPerms !== $newResolvedPerms;

            if (! $nextActive || ! empty($validated['password']) || $securityScopeChanged) {
                $targetUser->tokens()->delete();
                $targetUser->forceFill(['remember_token' => Str::random(60)])->save();
                if (! $nextActive) {
                    \App\Models\UserPasskey::revokeAllForUser($targetUser->id, 'ACCOUNT_DEACTIVATED');
                } elseif (! empty($validated['password'])) {
                    \App\Models\UserPasskey::revokeAllForUser($targetUser->id, 'ADMIN_PASSWORD_RESET');
                }
                if (config('session.driver') === 'database' && Schema::hasTable('sessions')) {
                    DB::table('sessions')->where('user_id', $targetUser->id)->delete();
                }
            }

            AuditTrail::query()->create([
                'actor_user_id' => $actor->id,
                'entity_type' => 'user',
                'entity_id' => $targetUser->id,
                'action' => ! $nextActive && $oldSnapshot['is_active']
                    ? 'ADMIN_USER_DEACTIVATED'
                    : ($nextActive && ! $oldSnapshot['is_active'] ? 'ADMIN_USER_ACTIVATED' : 'ADMIN_USER_UPDATED'),
                'old_values' => $oldSnapshot,
                'new_values' => [
                    'role' => $targetUser->role->value,
                    'is_active' => $targetUser->is_active,
                    'is_super_admin' => $targetUser->is_super_admin,
                    'assigned_building_ids' => $nextBuildingIds,
                    'assigned_floors' => $nextFloors,
                    'assigned_room_ids' => $nextRoomIds,
                    'permissions' => $targetUser->resolvedPermissions(),
                ],
                'reason' => ! $nextActive
                    ? 'Account deactivated (login blocked; past data preserved)'
                    : 'Updated by Super Admin in Access Control Manager',
                'created_at' => now(),
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => $nextActive
                ? "Access & account updated for {$targetUser->name}."
                : "Account deactivated for {$targetUser->name}. All past schedules, DPR & report records remain saved, and login/sessions are now blocked.",
            'data' => [
                'user' => $this->serializeManagedUser($targetUser->fresh(['campus', 'assignedBuilding', 'assignedBuildings.campus', 'assignedRooms.building', 'faculty.homeCampus', 'faculty.campusAssignments.campus'])),
            ],
        ]);
    }

    public function updateFacultyVisibility(Request $request, Faculty $faculty): JsonResponse
    {
        $actor = $request->user();
        $actorWingIds = $actor->wingRestrictedCampusIds();
        $isPrimaryBranchAdmin = $actorWingIds !== null
            && $faculty->home_campus_id !== null
            && in_array((int) $faculty->home_campus_id, $actorWingIds, true);

        if (! $actor->isSuperAdmin() && ! $isPrimaryBranchAdmin) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only the teacher\'s Primary Branch or Super Admin can assign/share this teacher to other wings.',
            ], 403);
        }

        $validated = $request->validate([
            'visibility_mode' => ['required', 'string', Rule::in(['GLOBAL', 'WING_SCOPED'])],
            'visible_campus_ids' => ['nullable', 'array'],
            'visible_campus_ids.*' => ['integer', 'exists:campuses,id'],
        ]);

        $mode = strtoupper(trim($validated['visibility_mode']));
        if ($actorWingIds !== null && $mode === 'GLOBAL') {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Primary Branch can only share a teacher with selected wings; only Super Admin can grant Global visibility.',
            ], 403);
        }

        $campusIds = array_values(array_unique(array_filter(
            array_map('intval', $validated['visible_campus_ids'] ?? []),
            static fn (int $id): bool => $id > 0,
        )));

        if ($actorWingIds !== null && $mode === 'WING_SCOPED') {
            $campusIds = array_values(array_unique([...array_filter($actorWingIds, static fn (int $id): bool => $id > 0), ...$campusIds]));
        }

        if ($mode === 'WING_SCOPED' && $campusIds === [] && $faculty->home_campus_id === null) {
            return response()->json([
                'success' => false,
                'message' => 'Select at least one wing/campus when scoping a teacher.',
            ], 422);
        }

        $oldSnapshot = [
            'visibility_mode' => $faculty->visibility_mode,
            'visible_campus_ids' => $faculty->visibleCampusIds(),
        ];

        DB::transaction(function () use ($request, $faculty, $mode, $campusIds, $oldSnapshot): void {
            $this->syncFacultyVisibility($faculty, $mode, $campusIds, $faculty->home_campus_id);

            AuditTrail::query()->create([
                'actor_user_id' => $request->user()->id,
                'entity_type' => 'faculty',
                'entity_id' => $faculty->id,
                'action' => 'FACULTY_VISIBILITY_UPDATED',
                'old_values' => $oldSnapshot,
                'new_values' => [
                    'visibility_mode' => $faculty->fresh()->visibility_mode,
                    'visible_campus_ids' => $faculty->fresh()->visibleCampusIds(),
                ],
                'created_at' => now(),
            ]);
        });

        $fresh = $faculty->fresh(['homeCampus', 'campusAssignments.campus']);

        return response()->json([
            'success' => true,
            'message' => $fresh->isGlobalVisibility()
                ? "{$fresh->name} ({$fresh->faculty_code}) is now Global across all wings."
                : "{$fresh->name} ({$fresh->faculty_code}) is now scoped to selected wing(s).",
            'data' => [
                'id' => $fresh->id,
                'faculty_code' => $fresh->faculty_code,
                'name' => $fresh->name,
                'visibility_mode' => strtoupper((string) ($fresh->visibility_mode ?: 'GLOBAL')),
                'visible_campus_ids' => $fresh->visibleCampusIds(),
                'assigned_campuses' => $fresh->campusAssignments->map(fn (FacultyCampusAssignment $a): array => [
                    'campus_id' => $a->campus_id,
                    'campus_code' => $a->campus?->code,
                    'campus_name' => $a->campus?->name,
                    'is_primary' => (bool) $a->is_primary,
                ])->values()->all(),
            ],
        ]);
    }

    public function toggleActive(Request $request, User $targetUser): JsonResponse
    {
        $actor = $request->user();
        $nextActive = $request->has('is_active')
            ? $request->boolean('is_active')
            : ! $targetUser->is_active;

        $guardError = $this->ensureSafeAdminState(
            actor: $actor,
            targetUser: $targetUser,
            nextRole: $targetUser->role,
            nextSuperAdmin: (bool) $targetUser->is_super_admin,
            nextActive: $nextActive,
            isDeletion: false,
        );
        if ($guardError !== null) {
            return $guardError;
        }

        if (! $nextActive) {
            $otpError = $this->actionOtpService->verifyRequest($request, $actor, 'DEACTIVATE', 'USER', $targetUser->id);
            if ($otpError !== null) {
                return $otpError;
            }
        }

        $oldActive = (bool) $targetUser->is_active;

        DB::transaction(function () use ($actor, $targetUser, $nextActive, $oldActive): void {
            if (in_array($targetUser->role, [UserRole::FLOOR_INCHARGE, UserRole::BUILDING_INCHARGE], true)) {
                StaffScopeSnapshot::ensureBaseline($targetUser, $actor->id);
            }
            $targetUser->is_active = $nextActive;
            $targetUser->save();
            if (in_array($targetUser->role, [UserRole::FLOOR_INCHARGE, UserRole::BUILDING_INCHARGE], true)) {
                StaffScopeSnapshot::recordForToday($targetUser->fresh(['assignedBuildings', 'assignedRooms']), $actor->id);
            }

            if (! $nextActive) {
                $targetUser->tokens()->delete();
                $targetUser->forceFill(['remember_token' => Str::random(60)])->save();
                \App\Models\UserPasskey::revokeAllForUser($targetUser->id, 'ACCOUNT_DEACTIVATED');
                if (config('session.driver') === 'database' && Schema::hasTable('sessions')) {
                    DB::table('sessions')->where('user_id', $targetUser->id)->delete();
                }
            }

            AuditTrail::query()->create([
                'actor_user_id' => $actor->id,
                'entity_type' => 'user',
                'entity_id' => $targetUser->id,
                'action' => $nextActive ? 'ADMIN_USER_ACTIVATED' : 'ADMIN_USER_DEACTIVATED',
                'old_values' => ['is_active' => $oldActive],
                'new_values' => ['is_active' => $nextActive],
                'reason' => $nextActive
                    ? 'Account activated by Super Admin'
                    : 'Account deactivated by Super Admin (past data preserved; login & active sessions blocked)',
                'created_at' => now(),
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => $nextActive
                ? "Account activated for {$targetUser->name}. Member can now sign in."
                : "Account deactivated for {$targetUser->name}. Past schedules, DPR & reports remain saved, and login is now blocked.",
            'data' => [
                'user' => $this->serializeManagedUser($targetUser->fresh(['campus', 'assignedBuilding', 'assignedBuildings.campus', 'faculty.homeCampus'])),
            ],
        ]);
    }

    public function destroy(Request $request, User $targetUser): JsonResponse
    {
        $actor = $request->user();
        $guardError = $this->ensureSafeAdminState(
            actor: $actor,
            targetUser: $targetUser,
            nextRole: $targetUser->role,
            nextSuperAdmin: false,
            nextActive: false,
            isDeletion: true,
        );
        if ($guardError !== null) {
            return $guardError;
        }

        $otpError = $this->actionOtpService->verifyRequest($request, $actor, 'DELETE', 'USER', $targetUser->id);
        if ($otpError !== null) {
            return $otpError;
        }

        return DB::transaction(function () use ($actor, $targetUser): JsonResponse {
            $lockedUser = User::query()->whereKey($targetUser->id)->lockForUpdate()->first();
            if ($lockedUser === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'User account no longer exists.',
                ], 404);
            }

            $freshGuardError = $this->ensureSafeAdminState(
                actor: $actor,
                targetUser: $lockedUser,
                nextRole: $lockedUser->role,
                nextSuperAdmin: false,
                nextActive: false,
                isDeletion: true,
            );
            if ($freshGuardError !== null) {
                return $freshGuardError;
            }

            $hasHistory = Faculty::query()->where('user_id', $lockedUser->id)->exists()
                || MonitoringLog::query()->where('logged_by_user_id', $lockedUser->id)->orWhere('corrected_by_user_id', $lockedUser->id)->exists()
                || PunctualityObjection::query()->where('reviewed_by_user_id', $lockedUser->id)->exists()
                || TeacherNotice::query()->where('issued_by_user_id', $lockedUser->id)->exists()
                || (Schema::hasTable('staff_notices') && StaffNotice::query()->where('recipient_user_id', $lockedUser->id)->orWhere('issued_by_user_id', $lockedUser->id)->orWhere('ah_reviewed_by_user_id', $lockedUser->id)->exists())
                || (Schema::hasTable('staff_penalty_entries') && \App\Models\StaffPenaltyEntry::query()->where('recipient_user_id', $lockedUser->id)->orWhere('recorded_by_user_id', $lockedUser->id)->exists())
                || (Schema::hasTable('staff_penalty_monthly_ledgers') && \App\Models\StaffPenaltyMonthlyLedger::query()->where('recipient_user_id', $lockedUser->id)->orWhere('generated_by_user_id', $lockedUser->id)->exists())
                || FloorInchargeWarning::query()->where('floor_user_id', $lockedUser->id)->orWhere('issued_by_user_id', $lockedUser->id)->exists()
                || FloorMissedEscalation::query()->where('floor_user_id', $lockedUser->id)->orWhere('resolved_by_user_id', $lockedUser->id)->exists()
                || OfficeComplianceScore::query()->where('evaluator_user_id', $lockedUser->id)->exists()
                || TeacherPunctualityFlag::query()->where('flagged_by_user_id', $lockedUser->id)->orWhere('resolved_by_user_id', $lockedUser->id)->exists()
                || TeacherDailyEodReport::query()->where('submitted_by_user_id', $lockedUser->id)->exists()
                || ImportRun::query()->where('imported_by_user_id', $lockedUser->id)->exists()
                || OperationalPolicy::query()->where('updated_by_user_id', $lockedUser->id)->exists()
                || OcsSlot::query()->where('published_by', $lockedUser->id)->exists()
                || SchedulePublication::query()->where('published_by', $lockedUser->id)->exists()
                || (Schema::hasTable('user_passkeys') && \App\Models\UserPasskey::query()->where('user_id', $lockedUser->id)->exists())
                || AuditTrail::query()->where('actor_user_id', $lockedUser->id)->exists();

            if ($hasHistory) {
                return response()->json([
                    'success' => false,
                    'message' => "Cannot delete {$lockedUser->name} because historical faculty/schedule/audit records exist. Use Deactivate instead to block login while keeping all past data saved.",
                ], 422);
            }

            $removedEmail = $lockedUser->email;
            $removedId = $lockedUser->id;

            $lockedUser->tokens()->delete();
            if (config('session.driver') === 'database' && Schema::hasTable('sessions')) {
                DB::table('sessions')->where('user_id', $lockedUser->id)->delete();
            }
            $lockedUser->delete();

            AuditTrail::query()->create([
                'actor_user_id' => $actor->id,
                'entity_type' => 'user',
                'entity_id' => $removedId,
                'action' => 'ADMIN_USER_REMOVED',
                'old_values' => ['email' => $removedEmail],
                'new_values' => null,
                'reason' => 'Removed unused account by Super Admin in Access Control Manager',
                'created_at' => now(),
            ]);

            return response()->json([
                'success' => true,
                'message' => "User account ({$removedEmail}) removed.",
            ]);
        });
    }

    private function ensureSafeAdminState(
        User $actor,
        User $targetUser,
        UserRole $nextRole,
        bool $nextSuperAdmin,
        bool $nextActive,
        bool $isDeletion,
    ): ?JsonResponse {
        if ($targetUser->isSupportOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: isolated owner account is outside institute user management.',
            ], 403);
        }

        if (! $actor->isSuperAdmin() && ($nextSuperAdmin || in_array($nextRole, [UserRole::ADMIN_HEAD, UserRole::ACADEMIC_HEAD, UserRole::CA_ACCOUNTS], true))) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Super Admin can grant Super Admin, Academic Head, or CA / Accounts privileges.',
            ], 403);
        }

        $actorWingIds = $actor->wingRestrictedCampusIds();
        if (
            $actorWingIds !== null
            && (
                $targetUser->isSuperAdmin()
                || in_array($targetUser->role, [UserRole::ACADEMIC_HEAD, UserRole::CA_ACCOUNTS], true)
                || $targetUser->isGlobalVisibility()
                || ! collect($actorWingIds)->contains(fn (int $cid): bool => $cid > 0 && $targetUser->isVisibleInCampus($cid))
            )
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Academic Head can only manage wing-scoped staff inside their assigned wing.',
            ], 403);
        }

        if ($actor->id === $targetUser->id && ($isDeletion || ! $nextActive)) {
            return response()->json([
                'success' => false,
                'message' => $isDeletion
                    ? 'You cannot remove your own currently signed-in account.'
                    : 'You cannot deactivate your own active Super Admin session.',
            ], 422);
        }

        $losingAdminRights = $isDeletion || ! $nextActive || (! $nextSuperAdmin && $nextRole !== UserRole::ADMIN_HEAD);
        if ($targetUser->isSuperAdmin() && $losingAdminRights) {
            $otherSuperAdmins = User::query()
                ->where('id', '!=', $targetUser->id)
                ->where('is_active', true)
                ->where(function ($q): void {
                    $q->where('is_super_admin', true)->orWhere('role', UserRole::ADMIN_HEAD->value);
                })
                ->count();

            if ($otherSuperAdmins === 0) {
                return response()->json([
                    'success' => false,
                    'message' => $isDeletion
                        ? 'Cannot remove the last active Super Admin account.'
                        : 'Cannot remove or deactivate the last active Super Admin account.',
                ], 422);
            }
        }

        return null;
    }

    /**
     * @param  array<int, mixed>  $rawCampusIds
     * @param  list<int>  $buildingIds
     * @return array{mode: string, campus_ids: list<int>}
     */
    private function resolveUserVisibilityScope(
        UserRole $role,
        bool $isSuperAdmin,
        ?string $rawMode,
        array $rawCampusIds,
        ?int $fallbackCampusId,
        array $buildingIds,
    ): array {
        if ($isSuperAdmin || $role === UserRole::ADMIN_HEAD || $role === UserRole::PLATFORM_OWNER || ($role === UserRole::CA_ACCOUNTS && $fallbackCampusId === null)) {
            return ['mode' => 'GLOBAL', 'campus_ids' => []];
        }

        $isWingDefaultRole = in_array($role, [
            UserRole::ACADEMIC_HEAD,
            UserRole::TEACHER,
            UserRole::FLOOR_INCHARGE,
            UserRole::BUILDING_INCHARGE,
            UserRole::SCHEDULER,
            UserRole::QA_MANAGER,
        ], true);

        $mode = strtoupper(trim((string) ($rawMode ?? '')));
        if (! in_array($mode, ['GLOBAL', 'WING_SCOPED'], true)) {
            $mode = ($isWingDefaultRole || $fallbackCampusId !== null || $buildingIds !== [])
                ? 'WING_SCOPED'
                : 'GLOBAL';
        }

        if ($mode === 'GLOBAL') {
            return ['mode' => 'GLOBAL', 'campus_ids' => []];
        }

        $cleanIds = array_values(array_unique(array_filter(
            array_map('intval', $rawCampusIds),
            static fn (int $id): bool => $id > 0,
        )));

        if ($cleanIds === [] && $buildingIds !== []) {
            $cleanIds = Building::query()
                ->whereIn('id', $buildingIds)
                ->pluck('campus_id')
                ->map(static fn ($id): int => (int) $id)
                ->filter(static fn (int $id): bool => $id > 0)
                ->unique()
                ->values()
                ->all();
        }

        if ($cleanIds === [] && $fallbackCampusId !== null && $fallbackCampusId > 0) {
            $cleanIds = [$fallbackCampusId];
        }

        return [
            'mode' => 'WING_SCOPED',
            'campus_ids' => $cleanIds,
        ];
    }

    /**
     * @param  array<int, mixed>  $campusIds
     */
    private function syncFacultyVisibility(
        Faculty $faculty,
        ?string $rawMode,
        array $campusIds,
        ?int $fallbackCampusId = null,
    ): void {
        $mode = strtoupper(trim((string) ($rawMode ?: $faculty->visibility_mode ?: 'WING_SCOPED')));
        if (! in_array($mode, ['GLOBAL', 'WING_SCOPED'], true)) {
            $mode = 'WING_SCOPED';
        }

        $cleanIds = array_values(array_unique(array_filter(
            array_map('intval', $campusIds),
            static fn (int $id): bool => $id > 0,
        )));

        if ($mode === 'WING_SCOPED' && $cleanIds === []) {
            $fallback = $faculty->home_campus_id ?: $fallbackCampusId;
            if ($fallback !== null && $fallback > 0) {
                $cleanIds = [(int) $fallback];
            }
        }

        if ($mode === 'WING_SCOPED' && $cleanIds !== []) {
            $nextHomeId = ($faculty->home_campus_id !== null && in_array((int) $faculty->home_campus_id, $cleanIds, true))
                ? (int) $faculty->home_campus_id
                : $cleanIds[0];
            $faculty->home_campus_id = $nextHomeId;
        } elseif ($faculty->home_campus_id === null && $fallbackCampusId !== null && $fallbackCampusId > 0) {
            $faculty->home_campus_id = $fallbackCampusId;
        }

        $faculty->visibility_mode = $mode;
        $faculty->save();

        if ($cleanIds !== []) {
            FacultyCampusAssignment::query()
                ->where('faculty_id', $faculty->id)
                ->whereNotIn('campus_id', $cleanIds)
                ->delete();

            $primaryId = $faculty->home_campus_id ?: $cleanIds[0];
            foreach ($cleanIds as $cid) {
                FacultyCampusAssignment::query()->updateOrCreate(
                    [
                        'faculty_id' => $faculty->id,
                        'campus_id' => $cid,
                        'division' => 'ALL',
                    ],
                    [
                        'is_primary' => $cid === (int) $primaryId,
                    ],
                );
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeManagedUser(User $u): array
    {
        $u->loadMissing(['campus', 'assignedBuilding', 'assignedBuildings.campus', 'assignedRooms.building', 'faculty.homeCampus', 'faculty.campusAssignments.campus']);
        $assignedBuildings = $u->assignedBuildings->map(fn (Building $b): array => [
            'id' => $b->id,
            'campus_id' => $b->campus_id,
            'campus_code' => $b->campus?->code,
            'code' => $b->code,
            'name' => $b->name,
        ])->values()->all();
        if ($assignedBuildings === [] && $u->assignedBuilding !== null) {
            $assignedBuildings = [[
                'id' => $u->assignedBuilding->id,
                'campus_id' => $u->assignedBuilding->campus_id,
                'campus_code' => null,
                'code' => $u->assignedBuilding->code,
                'name' => $u->assignedBuilding->name,
            ]];
        }
        $assignedRooms = $u->relationLoaded('assignedRooms')
            ? $u->assignedRooms->map(fn (Room $r): array => [
                'id' => $r->id,
                'campus_id' => $r->campus_id,
                'building_id' => $r->building_id,
                'building_code' => $r->building?->code,
                'room_no' => $r->room_no,
                'room_type' => $r->room_type,
                'floor_label' => $r->floor_label,
            ])->values()->all()
            : [];

        return [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'phone' => $u->phone,
            'employee_code' => $u->employee_code ?: $u->faculty?->emp_code,
            'department' => $u->department ?: $u->faculty?->department ?: $u->faculty?->subject,
            'designation' => $u->designation ?: $u->faculty?->designation ?: $u->role->label(),
            'role' => $u->role->value,
            'role_label' => $u->role->label(),
            'is_active' => (bool) $u->is_active,
            'is_super_admin' => $u->isSuperAdmin(),
            'must_change_password' => (bool) ($u->must_change_password ?? false),
            'two_factor_otp_enabled' => (bool) ($u->two_factor_otp_enabled ?? false),
            'locked_until' => $u->locked_until?->toIso8601String(),
            'custom_permissions_active' => is_array($u->permissions),
            'resolved_permissions' => $u->resolvedPermissions(),
            'campus' => $u->campus ? [
                'id' => $u->campus->id,
                'code' => $u->campus->code,
                'name' => $u->campus->name,
            ] : null,
            'assigned_building' => $u->assignedBuilding ? [
                'id' => $u->assignedBuilding->id,
                'code' => $u->assignedBuilding->code,
                'name' => $u->assignedBuilding->name,
            ] : null,
            'assigned_buildings' => $assignedBuildings,
            'assigned_building_ids' => $u->assignedBuildingIds(),
            'assigned_floor' => $u->assigned_floor,
            'assigned_floors' => $u->assignedFloorLabels(),
            'assigned_rooms' => $assignedRooms,
            'assigned_room_ids' => $u->assignedRoomIds(),
            'visibility_mode' => $u->isGlobalVisibility() ? 'GLOBAL' : 'WING_SCOPED',
            'visible_campus_ids' => $u->visibleCampusIds(),
            'faculty' => $u->faculty ? [
                'id' => $u->faculty->id,
                'faculty_code' => $u->faculty->faculty_code,
                'emp_code' => $u->faculty->emp_code,
                'name' => $u->faculty->name,
                'subject' => $u->faculty->subject,
                'visibility_mode' => strtoupper((string) ($u->faculty->visibility_mode ?: 'WING_SCOPED')),
                'visible_campus_ids' => $u->faculty->visibleCampusIds(),
            ] : null,
            'created_at' => $u->created_at?->toIso8601String(),
        ];
    }
}
