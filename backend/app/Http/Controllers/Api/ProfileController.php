<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountDeletionRequest;
use App\Models\AuditTrail;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\User;
use App\Services\ProfileDirectoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class ProfileController extends Controller
{
    private const MAX_AVATAR_BYTES = 20480;

    public function __construct(private readonly ProfileDirectoryService $profileService) {}

    public function uploadAvatar(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isSupportOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Support Owner accounts are isolated from institute profile actions.',
            ], 403);
        }
        $validated = $request->validate([
            'avatar_data' => ['required', 'string', 'max:36000'],
        ]);

        $normalized = $this->validateAndNormalizeAvatar($validated['avatar_data']);
        if ($normalized['error'] !== null) {
            return response()->json([
                'success' => false,
                'message' => $normalized['error'],
                'errors' => ['avatar_data' => [$normalized['error']]],
            ], 422);
        }

        $user->avatar_data = $normalized['data_uri'];
        $user->save();

        AuditTrail::query()->create([
            'actor_user_id' => $user->id,
            'entity_type' => 'user_profile',
            'entity_id' => $user->id,
            'action' => 'PROFILE_AVATAR_UPDATED',
            'old_values' => null,
            'new_values' => ['bytes' => $normalized['bytes']],
            'reason' => 'Compressed profile photo updated (< 20 KB)',
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => sprintf('Profile photo updated (%0.1f KB).', $normalized['bytes'] / 1024),
            'data' => [
                'avatar_url' => $user->avatar_data,
                'size_bytes' => $normalized['bytes'],
                'profile' => $this->profileService->serializeUserProfile($user->fresh(), $user, true),
            ],
        ]);
    }

    public function removeAvatar(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isSupportOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Support Owner accounts are isolated from institute profile actions.',
            ], 403);
        }
        $user->avatar_data = null;
        $user->save();

        AuditTrail::query()->create([
            'actor_user_id' => $user->id,
            'entity_type' => 'user_profile',
            'entity_id' => $user->id,
            'action' => 'PROFILE_AVATAR_REMOVED',
            'old_values' => null,
            'new_values' => ['removed' => true],
            'reason' => 'Profile photo removed',
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Profile photo removed.',
            'data' => [
                'avatar_url' => null,
                'profile' => $this->profileService->serializeUserProfile($user->fresh(), $user, true),
            ],
        ]);
    }

    public function myDeletionRequest(Request $request): JsonResponse
    {
        if (! Schema::hasTable('account_deletion_requests')) {
            return response()->json(['success' => true, 'data' => null]);
        }

        $latest = AccountDeletionRequest::query()
            ->where('user_id', $request->user()->id)
            ->orderByDesc('id')
            ->first();

        return response()->json([
            'success' => true,
            'data' => $latest ? $this->serializeDeletionRequest($latest) : null,
        ]);
    }

    public function storeDeletionRequest(Request $request): JsonResponse
    {
        if (! Schema::hasTable('account_deletion_requests')) {
            return response()->json([
                'success' => false,
                'message' => 'Account deletion request storage is not migrated yet.',
            ], 503);
        }

        $user = $request->user();
        if ($user->isSupportOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Support Owner accounts are isolated from institute profile actions.',
            ], 403);
        }
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
            'requested_via' => ['nullable', 'string', Rule::in(['IN_APP', 'WEB_PORTAL', 'MOBILE_APP'])],
        ]);

        $lock = \Illuminate\Support\Facades\Cache::lock("deletion_req_user_{$user->id}", 10);
        if (! $lock->get()) {
            return response()->json([
                'success' => false,
                'message' => 'A deletion request submission is already in progress. Please wait a moment.',
            ], 429);
        }

        try {
            $existingPending = AccountDeletionRequest::query()
                ->where('user_id', $user->id)
                ->where('status', 'PENDING')
                ->first();
            if ($existingPending !== null) {
                return response()->json([
                    'success' => false,
                    'message' => 'You already have a pending account deletion request awaiting Super Admin review.',
                    'data' => $this->serializeDeletionRequest($existingPending),
                ], 422);
            }

            $record = AccountDeletionRequest::query()->create([
                'user_id' => $user->id,
                'status' => 'PENDING',
                'reason' => isset($validated['reason']) && trim((string) $validated['reason']) !== ''
                    ? trim((string) $validated['reason'])
                    : null,
                'requested_via' => $validated['requested_via'] ?? 'IN_APP',
                'requested_at' => now(),
            ]);

            AuditTrail::query()->create([
                'actor_user_id' => $user->id,
                'entity_type' => 'account_deletion_request',
                'entity_id' => $record->id,
                'action' => 'ACCOUNT_DELETION_REQUESTED',
                'old_values' => null,
                'new_values' => [
                    'status' => 'PENDING',
                    'requested_via' => $record->requested_via,
                    'reason' => $record->reason,
                ],
                'reason' => 'Member requested account deletion / deactivation (audit records preserved safely).',
                'created_at' => now(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Your account deletion request has been logged for Super Admin review. Upon approval, sign-in access and push tokens will be revoked while mandatory institutional audit records remain safely preserved.',
                'data' => $this->serializeDeletionRequest($record),
            ], 201);
        } finally {
            $lock->release();
        }
    }

    public function indexDeletionRequests(Request $request): JsonResponse
    {
        if (! $request->user()?->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Super Admin can review account deletion requests.',
            ], 403);
        }

        if (! Schema::hasTable('account_deletion_requests')) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $rows = AccountDeletionRequest::query()
            ->with(['user:id,name,email,phone,role', 'reviewedBy:id,name'])
            ->orderByRaw("CASE status WHEN 'PENDING' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (AccountDeletionRequest $r): array => [
                ...$this->serializeDeletionRequest($r),
                'user_name' => $r->user?->name,
                'user_email' => $r->user?->email,
                'user_phone' => $r->user?->phone,
                'user_role' => $r->user?->role?->value,
                'reviewed_by_name' => $r->reviewedBy?->name,
            ])
            ->values()
            ->all();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function reviewDeletionRequest(Request $request, AccountDeletionRequest $deletionRequest): JsonResponse
    {
        $actor = $request->user();
        if (! $actor?->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Super Admin can review account deletion requests.',
            ], 403);
        }

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['APPROVED', 'REJECTED'])],
            'review_note' => ['nullable', 'string', 'max:1000'],
        ]);

        $decision = (string) $validated['decision'];
        $reviewNote = isset($validated['review_note']) && trim((string) $validated['review_note']) !== ''
            ? trim((string) $validated['review_note'])
            : null;

        $result = \Illuminate\Support\Facades\DB::transaction(function () use ($actor, $deletionRequest, $decision, $reviewNote): array {
            /** @var AccountDeletionRequest $locked */
            $locked = AccountDeletionRequest::query()->lockForUpdate()->findOrFail($deletionRequest->id);
            if ($locked->status !== 'PENDING') {
                return ['ok' => false, 'status' => 422, 'message' => 'This deletion request has already been reviewed.'];
            }

            $target = \App\Models\User::query()->lockForUpdate()->find($locked->user_id);
            if ($decision === 'APPROVED' && $target !== null && $target->id === $actor->id) {
                return ['ok' => false, 'status' => 422, 'message' => 'You cannot approve deletion of your own active Super Admin account.'];
            }

            $locked->forceFill([
                'status' => $decision,
                'reviewed_by_user_id' => $actor->id,
                'reviewed_at' => now(),
                'review_note' => $reviewNote,
            ])->save();

            // Safe archival deactivation only — zero hard deletion of institutional records (AGENTS.md policy).
            if ($decision === 'APPROVED' && $target !== null) {
                $target->forceFill([
                    'is_active' => false,
                    'remember_token' => Str::random(60),
                ])->save();
                $target->tokens()->delete();
                \App\Models\UserPasskey::revokeAllForUser($target->id, 'ACCOUNT_DEACTIVATED');
                if (Schema::hasTable('sessions')) {
                    \Illuminate\Support\Facades\DB::table('sessions')->where('user_id', $target->id)->delete();
                }
                if (Schema::hasTable('push_subscriptions')) {
                    \Illuminate\Support\Facades\DB::table('push_subscriptions')->where('user_id', $target->id)->delete();
                }
            }

            AuditTrail::query()->create([
                'actor_user_id' => $actor->id,
                'entity_type' => 'account_deletion_request',
                'entity_id' => $locked->id,
                'action' => $decision === 'APPROVED' ? 'ACCOUNT_DELETION_APPROVED' : 'ACCOUNT_DELETION_REJECTED',
                'old_values' => ['status' => 'PENDING'],
                'new_values' => [
                    'status' => $decision,
                    'review_note' => $reviewNote,
                    'target_user_id' => $locked->user_id,
                    'deactivated' => $decision === 'APPROVED' && $target !== null,
                ],
                'reason' => $reviewNote ?? "Super Admin {$decision} account deletion request (safe archival).",
                'created_at' => now(),
            ]);

            return ['ok' => true, 'record' => $locked->fresh()];
        });

        if (! $result['ok']) {
            return response()->json(['success' => false, 'message' => $result['message']], $result['status']);
        }

        return response()->json([
            'success' => true,
            'message' => $decision === 'APPROVED'
                ? 'Request approved: account deactivated and all active sessions/push tokens revoked (audit history preserved).'
                : 'Request rejected: account remains active.',
            'data' => $this->serializeDeletionRequest($result['record']),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeDeletionRequest(AccountDeletionRequest $r): array
    {
        return [
            'id' => (int) $r->id,
            'user_id' => (int) $r->user_id,
            'status' => (string) $r->status,
            'reason' => $r->reason,
            'requested_via' => (string) $r->requested_via,
            'requested_at' => $r->requested_at?->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').($r->requested_at ? ' IST' : ''),
            'reviewed_at' => $r->reviewed_at?->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').($r->reviewed_at ? ' IST' : ''),
            'review_note' => $r->review_note,
        ];
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $visibleIds = $user->isGlobalVisibility() ? [] : $user->visibleCampusIds();
        $wingCampusIds = $user->wingRestrictedCampusIds();
        $campuses = $user->isSupportOwner()
            ? collect()
            : Campus::query()
                ->where('is_active', true)
                ->when($wingCampusIds !== null, fn ($q) => $q->whereIn('id', $wingCampusIds))
                ->when($wingCampusIds === null && $visibleIds !== [], fn ($q) => $q->whereIn('id', $visibleIds))
                ->orderBy('sort_order')
                ->get(['id', 'code', 'name', 'short_name']);

        return response()->json([
            'success' => true,
            'data' => [
                'profile' => $this->profileService->serializeUserProfile($user, $user, true),
                'campuses' => $campuses,
            ],
        ]);
    }

    public function directory(Request $request): JsonResponse
    {
        $user = $request->user();
        $isFullDirectory = $user->hasPermission('profile_directory');
        $isBuildingInchargeViewer = $user->isBuildingIncharge();

        if (! $isFullDirectory && ! $isBuildingInchargeViewer) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: staff directory access is restricted.',
            ], 403);
        }

        $wingCampusIds = $user->wingRestrictedCampusIds();
        $payload = $this->profileService->buildDirectoryPayload($user, [
            'role_group' => $isBuildingInchargeViewer && ! $isFullDirectory
                ? 'FLOOR_INCHARGE'
                : $request->query('role_group', 'ALL'),
            'campus_id' => $request->query('campus_id'),
            'search' => $request->query('search', ''),
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'directory_mode' => $isFullDirectory ? 'FULL_DIRECTORY' : 'BUILDING_FLOOR_TEAM',
                'profiles' => $payload['profiles'],
                'counts' => $payload['counts'],
                'campuses' => Campus::query()
                    ->where('is_active', true)
                    ->when($wingCampusIds !== null, fn ($q) => $q->whereIn('id', $wingCampusIds))
                    ->orderBy('sort_order')
                    ->get(['id', 'code', 'name', 'short_name']),
            ],
        ]);
    }

    public function show(Request $request, string $kind, int $id): JsonResponse
    {
        $viewer = $request->user()->loadMissing(['faculty', 'assignedBuilding', 'assignedBuildings']);
        $canBrowseDirectory = $viewer->hasPermission('profile_directory');
        $wingCampusIds = $viewer->wingRestrictedCampusIds();

        if ($kind === 'user') {
            $target = User::query()->with(['assignedBuilding', 'assignedBuildings', 'faculty.campusAssignments'])->findOrFail($id);
            if ($target->isSupportOwner() && ! $viewer->isSupportOwner()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Support Owner account is outside institute profile access.',
                ], 403);
            }

            $canBuildingInchargeInspect = $viewer->isBuildingIncharge()
                && $this->profileService->isFloorInchargeUnderBuildingIncharge($target, $viewer);

            if (! $canBrowseDirectory && $viewer->id !== $id && ! $canBuildingInchargeInspect) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: you can only view your own profile or assigned Floor Incharges.',
                ], 403);
            }

            if (
                $wingCampusIds !== null
                && $viewer->id !== $id
                && ($target->isSuperAdmin() || ! collect($wingCampusIds)->contains(fn (int $cid): bool => $cid > 0 && $target->isVisibleInCampus($cid)))
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Admin cannot view staff profiles from another wing.',
                ], 403);
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'profile' => $this->profileService->serializeUserProfile($target, $viewer, true),
                ],
            ]);
        }

        if ($kind === 'faculty') {
            if (! $canBrowseDirectory && $viewer->faculty?->id !== $id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: you can only view your own faculty profile.',
                ], 403);
            }

            $faculty = Faculty::query()->with(['campusAssignments', 'user'])->findOrFail($id);
            if ($faculty->user?->isSupportOwner() && ! $viewer->isSupportOwner()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Support Owner account is outside institute profile access.',
                ], 403);
            }
            if (
                $wingCampusIds !== null
                && $viewer->faculty?->id !== $id
                && (($faculty->user !== null && $faculty->user->isSuperAdmin()) || ! collect($wingCampusIds)->contains(fn (int $cid): bool => $cid > 0 && $faculty->isVisibleInCampus($cid)))
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Admin cannot view Super Admin or out-of-wing faculty profiles.',
                ], 403);
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'profile' => $this->profileService->serializeFacultyProfile($faculty, $viewer, true),
                ],
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Invalid profile kind.',
        ], 422);
    }

    public function updateMe(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing('faculty');
        $validated = $request->validate($this->bioValidationRules($user->isAdminHead()));

        if (! empty($validated['avatar_data'])) {
            $normalized = $this->validateAndNormalizeAvatar((string) $validated['avatar_data']);
            if ($normalized['error'] !== null) {
                return response()->json([
                    'success' => false,
                    'message' => $normalized['error'],
                    'errors' => ['avatar_data' => [$normalized['error']]],
                ], 422);
            }
            $validated['avatar_data'] = $normalized['data_uri'];
        }

        $this->persistProfileFields(
            actor: $user,
            targetUser: $user,
            targetFaculty: $user->faculty,
            data: $validated,
            allowInstitutionalFields: $user->isAdminHead(),
        );

        return response()->json([
            'success' => true,
            'message' => 'Profile & bio-data updated successfully.',
            'data' => [
                'profile' => $this->profileService->serializeUserProfile($user->fresh(), $user, true),
            ],
        ]);
    }

    public function updateTarget(Request $request, string $kind, int $id): JsonResponse
    {
        $actor = $request->user()->loadMissing('faculty');
        if (! $actor->hasPermission('profile_directory') && ! $actor->hasPermission('user_access_management')) {
            return response()->json([
                'success' => false,
                'message' => 'Only permitted administrators can update another member\'s profile.',
            ], 403);
        }

        $targetUser = null;
        $targetFaculty = null;

        if ($kind === 'user') {
            $targetUser = User::query()->with('faculty')->findOrFail($id);
            if ($targetUser->isSupportOwner() && ! $actor->isSupportOwner()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Support Owner account is outside institute user management.',
                ], 403);
            }
            if ($targetUser->isSuperAdmin() && ! $actor->isSuperAdmin() && $actor->id !== $targetUser->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: only Super Admin can modify a Super Admin profile.',
                ], 403);
            }
            $wingCampusIds = $actor->wingRestrictedCampusIds();
            if (
                $wingCampusIds !== null
                && $actor->id !== $targetUser->id
                && (! collect($wingCampusIds)->contains(fn (int $cid): bool => $cid > 0 && $targetUser->isVisibleInCampus($cid)) || $targetUser->isGlobalVisibility())
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Admin cannot update staff profiles from another wing or Global directory.',
                ], 403);
            }
            $targetFaculty = $targetUser->faculty;
        } elseif ($kind === 'faculty') {
            $targetFaculty = Faculty::query()->with(['user', 'campusAssignments'])->findOrFail($id);
            $targetUser = $targetFaculty->user;
            if ($targetUser?->isSupportOwner() && ! $actor->isSupportOwner()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Support Owner account is outside institute user management.',
                ], 403);
            }
            if ($targetUser !== null && $targetUser->isSuperAdmin() && ! $actor->isSuperAdmin() && $actor->id !== $targetUser->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: only Super Admin can modify a Super Admin profile.',
                ], 403);
            }
            $wingCampusIds = $actor->wingRestrictedCampusIds();
            if (
                $wingCampusIds !== null
                && $actor->faculty?->id !== $targetFaculty->id
                && (
                    ! collect($wingCampusIds)->contains(fn (int $cid): bool => $cid > 0 && $targetFaculty->isVisibleInCampus($cid))
                    || $targetFaculty->isGlobalVisibility()
                    || ($targetUser !== null && $targetUser->isGlobalVisibility())
                )
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Admin cannot update faculty profiles scoped outside their assigned wing or Global directory.',
                ], 403);
            }
        } else {
            return response()->json([
                'success' => false,
                'message' => 'Invalid profile kind.',
            ], 422);
        }

        $validated = $request->validate($this->bioValidationRules(true));

        if (! empty($validated['avatar_data'])) {
            $normalized = $this->validateAndNormalizeAvatar((string) $validated['avatar_data']);
            if ($normalized['error'] !== null) {
                return response()->json([
                    'success' => false,
                    'message' => $normalized['error'],
                    'errors' => ['avatar_data' => [$normalized['error']]],
                ], 422);
            }
            $validated['avatar_data'] = $normalized['data_uri'];
        }

        $this->persistProfileFields(
            actor: $actor,
            targetUser: $targetUser,
            targetFaculty: $targetFaculty,
            data: $validated,
            allowInstitutionalFields: $actor->isSuperAdmin(),
        );

        $freshProfile = $targetUser !== null
            ? $this->profileService->serializeUserProfile($targetUser->fresh(), $actor, true)
            : $this->profileService->serializeFacultyProfile($targetFaculty->fresh(), $actor, true);

        return response()->json([
            'success' => true,
            'message' => 'Member bio-data saved.',
            'data' => [
                'profile' => $freshProfile,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function bioValidationRules(bool $allowInstitutionalFields): array
    {
        $rules = [
            'name' => ['sometimes', 'required', 'string', 'max:160'],
            'phone' => ['nullable', 'string', 'max:24'],
            'department' => ['nullable', 'string', 'max:80'],
            'qualification' => ['nullable', 'string', 'max:160'],
            'experience_years' => ['nullable', 'integer', 'min:0', 'max:65'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'gender' => ['nullable', 'string', Rule::in(['Male', 'Female', 'Other', 'Prefer not to say', ''])],
            'blood_group' => ['nullable', 'string', 'max:12'],
            'emergency_contact_name' => ['nullable', 'string', 'max:120'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:24'],
            'address' => ['nullable', 'string', 'max:320'],
            'city' => ['nullable', 'string', 'max:80'],
            'bio_notes' => ['nullable', 'string', 'max:2000'],
            'avatar_data' => ['nullable', 'string', 'max:36000'],
            'remove_avatar' => ['sometimes', 'boolean'],
        ];

        if ($allowInstitutionalFields) {
            $rules['designation'] = ['nullable', 'string', 'max:64'];
            $rules['subject'] = ['nullable', 'string', 'max:64'];
            $rules['employee_code'] = ['nullable', 'string', 'max:32'];
            $rules['joining_date'] = ['nullable', 'date'];
            $rules['default_shift_start'] = ['nullable', 'date_format:H:i'];
            $rules['default_shift_end'] = ['nullable', 'date_format:H:i'];
            $rules['min_daily_duty_minutes'] = ['nullable', 'integer', 'min:60', 'max:960'];
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function persistProfileFields(
        User $actor,
        ?User $targetUser,
        ?Faculty $targetFaculty,
        array $data,
        bool $allowInstitutionalFields,
    ): void {
        $sharedKeys = [
            'name',
            'phone',
            'department',
            'qualification',
            'experience_years',
            'date_of_birth',
            'gender',
            'blood_group',
            'emergency_contact_name',
            'emergency_contact_phone',
            'address',
            'city',
            'bio_notes',
        ];

        DB::transaction(function () use (
            $actor,
            $targetUser,
            $targetFaculty,
            $data,
            $allowInstitutionalFields,
            $sharedKeys
        ): void {
            if ($targetUser !== null) {
                foreach ($sharedKeys as $key) {
                    if (array_key_exists($key, $data)) {
                        $targetUser->{$key} = $data[$key] === '' ? null : $data[$key];
                    }
                }
                if (! empty($data['remove_avatar'])) {
                    $targetUser->avatar_data = null;
                } elseif (array_key_exists('avatar_data', $data) && $data['avatar_data'] !== null && $data['avatar_data'] !== '') {
                    $targetUser->avatar_data = $data['avatar_data'];
                }
                if ($allowInstitutionalFields) {
                    if (array_key_exists('designation', $data)) {
                        $targetUser->designation = $data['designation'] ?: null;
                    }
                    if (array_key_exists('employee_code', $data)) {
                        $targetUser->employee_code = $data['employee_code'] ?: null;
                    }
                    if (array_key_exists('joining_date', $data)) {
                        $targetUser->joining_date = $data['joining_date'] ?: null;
                    }
                }
                $targetUser->save();
            }

            if ($targetFaculty !== null) {
                foreach ($sharedKeys as $key) {
                    if (array_key_exists($key, $data)) {
                        $targetFaculty->{$key} = $data[$key] === '' ? null : $data[$key];
                    }
                }
                if ($allowInstitutionalFields) {
                    if (array_key_exists('designation', $data) && $data['designation'] !== null) {
                        $targetFaculty->designation = $data['designation'];
                    }
                    if (array_key_exists('subject', $data)) {
                        $targetFaculty->subject = $data['subject'] ?: null;
                    }
                    if (array_key_exists('employee_code', $data)) {
                        $targetFaculty->emp_code = $data['employee_code'] ?: null;
                    }
                    if (array_key_exists('joining_date', $data)) {
                        $targetFaculty->joining_date = $data['joining_date'] ?: null;
                    }
                    if (array_key_exists('default_shift_start', $data)) {
                        $targetFaculty->default_shift_start = $data['default_shift_start'] ? $data['default_shift_start'].':00' : null;
                    }
                    if (array_key_exists('default_shift_end', $data)) {
                        $targetFaculty->default_shift_end = $data['default_shift_end'] ? $data['default_shift_end'].':00' : null;
                    }
                    if (array_key_exists('min_daily_duty_minutes', $data) && $data['min_daily_duty_minutes'] !== null) {
                        $targetFaculty->min_daily_duty_minutes = (int) $data['min_daily_duty_minutes'];
                    }
                }
                $targetFaculty->save();
            }

            AuditTrail::query()->create([
                'actor_user_id' => $actor->id,
                'entity_type' => $targetUser !== null ? 'user_profile' : 'faculty_profile',
                'entity_id' => $targetUser?->id ?? $targetFaculty?->id ?? 0,
                'action' => 'PROFILE_BIODATA_UPDATED',
                'old_values' => null,
                'new_values' => ['updated_fields' => array_keys($data)],
                'reason' => 'Profile & bio-data updated',
                'created_at' => now(),
            ]);
        });
    }

    /**
     * @return array{data_uri: string|null, bytes: int, error: string|null}
     */
    private function validateAndNormalizeAvatar(string $dataUri): array
    {
        if (! preg_match('/^data:image\/(jpeg|jpg|png|webp);base64,([A-Za-z0-9+\/=]+)$/i', trim($dataUri), $matches)) {
            return [
                'data_uri' => null,
                'bytes' => 0,
                'error' => 'Only compressed JPEG, PNG, or WebP images are supported for profile photos.',
            ];
        }

        $binary = base64_decode($matches[2], true);
        if ($binary === false || $binary === '') {
            return [
                'data_uri' => null,
                'bytes' => 0,
                'error' => 'Invalid encoded profile image.',
            ];
        }

        $bytes = strlen($binary);
        if ($bytes > self::MAX_AVATAR_BYTES) {
            return [
                'data_uri' => null,
                'bytes' => $bytes,
                'error' => sprintf('Profile photo must be under 20 KB (received %.1f KB). Please upload a smaller or compressed photo.', $bytes / 1024),
            ];
        }

        $imgInfo = @getimagesizefromstring($binary);
        $mime = is_array($imgInfo) ? ($imgInfo['mime'] ?? '') : '';
        if (! is_array($imgInfo) || ($imgInfo[0] ?? 0) <= 0 || ($imgInfo[1] ?? 0) <= 0 || ! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            return [
                'data_uri' => null,
                'bytes' => $bytes,
                'error' => 'Profile photo could not be decoded as a valid JPEG/PNG/WebP raster image.',
            ];
        }

        return [
            'data_uri' => 'data:'.$mime.';base64,'.base64_encode($binary),
            'bytes' => $bytes,
            'error' => null,
        ];
    }
}
