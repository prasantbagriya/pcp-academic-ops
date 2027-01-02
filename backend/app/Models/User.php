<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UserRole;
use App\Support\PermissionCatalog;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\HasApiTokens;

final class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Intentionally omits 'role', 'campus_id', 'is_active' to prevent privilege-escalation mass assignment.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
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

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
        'is_super_admin' => false,
        'visibility_mode' => 'WING_SCOPED',
        'must_change_password' => false,
        'failed_login_attempts' => 0,
        'two_factor_otp_enabled' => false,
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'is_active' => 'boolean',
            'is_super_admin' => 'boolean',
            'permissions' => 'array',
            'visible_campus_ids' => 'array',
            'assigned_floors' => 'array',
            'experience_years' => 'integer',
            'date_of_birth' => 'date',
            'joining_date' => 'date',
            'notifications_seen_before_id' => 'integer',
            'notifications_cleared_before_id' => 'integer',
            'must_change_password' => 'boolean',
            'failed_login_attempts' => 'integer',
            'locked_until' => 'datetime',
            'two_factor_otp_enabled' => 'boolean',
        ];
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function assignedBuilding(): BelongsTo
    {
        return $this->belongsTo(Building::class, 'assigned_building_id');
    }

    public function assignedBuildings(): BelongsToMany
    {
        return $this->belongsToMany(Building::class, 'user_building_assignments')
            ->withTimestamps()
            ->orderBy('buildings.sort_order')
            ->orderBy('buildings.code');
    }

    public function assignedRooms(): BelongsToMany
    {
        return $this->belongsToMany(Room::class, 'user_room_assignments')
            ->withTimestamps()
            ->orderBy('rooms.building_id')
            ->orderBy('rooms.floor_number')
            ->orderBy('rooms.room_no');
    }

    /**
     * @return list<int>
     */
    public function assignedBuildingIds(): array
    {
        $ids = $this->relationLoaded('assignedBuildings')
            ? $this->assignedBuildings->pluck('id')->map(fn ($id): int => (int) $id)->all()
            : $this->assignedBuildings()->pluck('buildings.id')->map(fn ($id): int => (int) $id)->all();
        if ($this->assigned_building_id !== null) {
            $ids[] = (int) $this->assigned_building_id;
        }

        return array_values(array_unique(array_filter($ids, fn (int $id): bool => $id > 0)));
    }

    /**
     * @return list<int>
     */
    public function assignedRoomIds(): array
    {
        if ($this->relationLoaded('assignedRooms')) {
            return array_values(array_unique(array_filter(
                $this->assignedRooms->pluck('id')->map(fn ($id): int => (int) $id)->all(),
                static fn (int $id): bool => $id > 0,
            )));
        }

        if (! Schema::hasTable('user_room_assignments')) {
            return [];
        }

        return array_values(array_unique(array_filter(
            $this->assignedRooms()->pluck('rooms.id')->map(fn ($id): int => (int) $id)->all(),
            static fn (int $id): bool => $id > 0,
        )));
    }

    /**
     * Ordered list of unique assigned floor labels (empty means all floors).
     *
     * @return list<string>
     */
    public function assignedFloorLabels(): array
    {
        $floors = [];
        if (is_array($this->assigned_floors)) {
            foreach ($this->assigned_floors as $f) {
                $clean = trim((string) $f);
                if ($clean !== '' && strtoupper($clean) !== 'ALL') {
                    $floors[] = $clean;
                }
            }
        }

        if ($floors === [] && $this->assigned_floor !== null) {
            $single = trim((string) $this->assigned_floor);
            if ($single !== '' && strtoupper($single) !== 'ALL') {
                $floors[] = $single;
            }
        }

        return array_values(array_unique($floors));
    }

    /**
     * Building IDs covered directly via assigned buildings OR containing explicitly assigned rooms.
     *
     * @return list<int>
     */
    public function effectiveAccessibleBuildingIds(): array
    {
        $ids = $this->assignedBuildingIds();

        if ($this->relationLoaded('assignedRooms')) {
            foreach ($this->assignedRooms as $room) {
                if ((int) $room->building_id > 0) {
                    $ids[] = (int) $room->building_id;
                }
            }
        } elseif (Schema::hasTable('user_room_assignments')) {
            $roomBldIds = $this->assignedRooms()->pluck('rooms.building_id')->map(fn ($id): int => (int) $id)->all();
            $ids = array_merge($ids, $roomBldIds);
        }

        return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
    }

    /**
     * Authorize whether a specific room/task belongs to this user's assigned buildings, floors, or explicit rooms.
     *
     * Rules:
     * 1. Explicitly assigned room IDs (e.g. DOUBT_HALL rooms) are always permitted.
     * 2. Assigned buildings cover all rooms inside them (optionally narrowed by assignedFloorLabels()).
     * 3. When assigned buildings is empty and explicit rooms are set, access is strictly limited to those rooms.
     * 4. When both assigned buildings and explicit rooms are empty: BUILDING_INCHARGE fails closed;
     *    FLOOR_INCHARGE falls back to campus-wide access (optionally narrowed by assignedFloorLabels()).
     */
    public function matchesAssignedScope(?int $buildingId, ?string $floorLabel, ?int $roomId, ?int $campusId = null): bool
    {
        $explicitRoomIds = $this->assignedRoomIds();
        if ($roomId !== null && $roomId > 0 && in_array($roomId, $explicitRoomIds, true)) {
            return true;
        }

        $explicitBuildingIds = $this->assignedBuildingIds();
        $explicitFloorsLower = array_map('strtolower', $this->assignedFloorLabels());

        if ($explicitBuildingIds !== []) {
            if ($buildingId === null || ! in_array($buildingId, $explicitBuildingIds, true)) {
                return false;
            }
            if ($explicitFloorsLower !== []) {
                $cleanFloor = strtolower(trim((string) ($floorLabel ?? '')));

                return $cleanFloor !== '' && in_array($cleanFloor, $explicitFloorsLower, true);
            }

            return true;
        }

        if ($explicitRoomIds !== []) {
            return false;
        }

        if ($this->role === UserRole::BUILDING_INCHARGE) {
            return false;
        }

        if ($this->campus_id !== null && ($campusId === null || $campusId !== (int) $this->campus_id)) {
            return false;
        }

        if ($explicitFloorsLower !== []) {
            $cleanFloor = strtolower(trim((string) ($floorLabel ?? '')));

            return $cleanFloor !== '' && in_array($cleanFloor, $explicitFloorsLower, true);
        }

        return true;
    }

    /**
     * Formatted short label summarizing floor scope for badges & PDFs.
     */
    public function assignedFloorSummary(): string
    {
        $floors = $this->assignedFloorLabels();
        $roomCount = count($this->assignedRoomIds());
        $base = $floors !== []
            ? implode(', ', $floors)
            : ($this->isBuildingIncharge() ? 'All Floors in Assigned Building(s)' : 'All Floors');

        if ($roomCount > 0) {
            $bldCount = count($this->assignedBuildingIds());

            return $bldCount === 0
                ? "{$roomCount} Selected Room(s)"
                : "{$base} (+{$roomCount} Room".($roomCount === 1 ? '' : 's').')';
        }

        return $base;
    }

    public function faculty(): HasOne
    {
        return $this->hasOne(Faculty::class);
    }

    public function pushSubscriptions(): HasMany
    {
        return $this->hasMany(PushSubscription::class);
    }

    public function isAdminHead(): bool
    {
        return $this->role === UserRole::ADMIN_HEAD || (bool) $this->is_super_admin;
    }

    public function isSuperAdmin(): bool
    {
        return (bool) $this->is_super_admin || $this->role === UserRole::ADMIN_HEAD;
    }

    public function isAcademicHead(): bool
    {
        return $this->role === UserRole::ACADEMIC_HEAD;
    }

    public function isScheduler(): bool
    {
        return $this->role === UserRole::SCHEDULER;
    }

    public function isQaManager(): bool
    {
        return $this->role === UserRole::QA_MANAGER;
    }

    public function isCaAccounts(): bool
    {
        return $this->role === UserRole::CA_ACCOUNTS;
    }

    public function wingRestrictedCampusId(): ?int
    {
        $ids = $this->wingRestrictedCampusIds();
        if ($ids === null) {
            return null;
        }

        return $ids[0];
    }

    /**
     * Authoritative list of campus/wing IDs this user is restricted to.
     * - Returns null when unrestricted (Super Admin, Support Owner, Global Scheduler/QA Manager, CA without wing scope, pure Teacher).
     * - Returns list<int> (1 or more campus IDs) when WING_SCOPED (multi-wing users receive ALL assigned wing IDs).
     * - Returns [-1] to fail closed when a scoped/privileged user has zero wings assigned.
     *
     * @return list<int>|null
     */
    public function wingRestrictedCampusIds(): ?array
    {
        if ($this->isSuperAdmin() || $this->isSupportOwner()) {
            return null;
        }

        $isPureTeacher = $this->role === UserRole::TEACHER && ! $this->hasPermission(
            'ocs_scheduler',
            'reports_all_faculty',
            'audit_alerts',
            'user_access_management',
            'profile_directory',
            'resolutions_approval',
            'notices_dispatch',
            'faculty_dpr',
            'floor_manager',
            'building_incharge',
            'qa_paper_manager',
        );
        if ($isPureTeacher) {
            return null;
        }

        $explicitGlobal = strtoupper((string) ($this->visibility_mode ?: 'WING_SCOPED')) === 'GLOBAL';
        if (in_array($this->role, [UserRole::SCHEDULER, UserRole::QA_MANAGER], true) && $explicitGlobal) {
            return null;
        }

        $visibleIds = $this->visibleCampusIds();
        if ($visibleIds === [] && $this->campus_id !== null && (int) $this->campus_id > 0) {
            $visibleIds = [(int) $this->campus_id];
        }

        if ($visibleIds === []) {
            if ($this->role === UserRole::CA_ACCOUNTS) {
                return null;
            }

            if (
                $this->role === UserRole::ACADEMIC_HEAD
                || ($this->role === UserRole::SCHEDULER && ! $explicitGlobal)
                || ($this->role === UserRole::QA_MANAGER && ! $explicitGlobal)
                || $this->hasPermission(
                    'ocs_scheduler',
                    'reports_all_faculty',
                    'audit_alerts',
                    'user_access_management',
                    'profile_directory',
                    'qa_paper_manager',
                )
                || ! $explicitGlobal
            ) {
                return [-1];
            }

            return null;
        }

        if (
            ! $this->isGlobalVisibility()
            || in_array($this->role, [UserRole::SCHEDULER, UserRole::QA_MANAGER], true)
            || $this->hasPermission(
                'ocs_scheduler',
                'reports_all_faculty',
                'audit_alerts',
                'user_access_management',
                'profile_directory',
                'qa_paper_manager',
            )
        ) {
            return array_values(array_unique(array_map('intval', $visibleIds)));
        }

        return null;
    }

    public function hasWingAccess(?int $campusId): bool
    {
        $ids = $this->wingRestrictedCampusIds();
        if ($ids === null) {
            return true;
        }

        return $campusId !== null && $campusId > 0 && in_array((int) $campusId, $ids, true);
    }

    public function isGlobalVisibility(): bool
    {
        if ($this->isSuperAdmin() || $this->isSupportOwner()) {
            return true;
        }

        $userMode = strtoupper(trim((string) ($this->visibility_mode ?? '')));
        if ($this->role !== UserRole::TEACHER && $userMode !== '') {
            return $userMode === 'GLOBAL';
        }

        $faculty = $this->relationLoaded('faculty')
            ? $this->faculty
            : ($this->role === UserRole::TEACHER ? $this->faculty()->first() : null);

        if ($faculty !== null) {
            return $faculty->isGlobalVisibility();
        }

        return ($userMode !== '' ? $userMode : 'WING_SCOPED') === 'GLOBAL';
    }

    /**
     * Effective visible campus IDs when visibility_mode is WING_SCOPED.
     *
     * @return list<int>
     */
    public function visibleCampusIds(): array
    {
        $configured = is_array($this->visible_campus_ids)
            ? array_values(array_unique(array_filter(array_map('intval', $this->visible_campus_ids), static fn (int $id): bool => $id > 0)))
            : [];

        // Non-teacher staff roles (Scheduler, Academic Head, Q & A Manager, Building/Floor Incharge)
        // honor explicit users.visible_campus_ids even if linked to a faculty profile.
        if ($this->role !== UserRole::TEACHER && $configured !== []) {
            return $configured;
        }

        $faculty = $this->relationLoaded('faculty')
            ? $this->faculty
            : ($this->role === UserRole::TEACHER ? $this->faculty()->with('campusAssignments')->first() : null);

        if ($faculty !== null) {
            $facIds = $faculty->visibleCampusIds();
            if ($facIds !== [] || $this->role === UserRole::TEACHER) {
                return $facIds;
            }
        }

        if ($configured !== []) {
            return $configured;
        }

        $ids = [];
        if ($this->campus_id !== null && (int) $this->campus_id > 0) {
            $ids[] = (int) $this->campus_id;
        }

        if ($this->role === UserRole::BUILDING_INCHARGE) {
            $buildings = $this->relationLoaded('assignedBuildings')
                ? $this->assignedBuildings
                : $this->assignedBuildings()->get(['buildings.id', 'buildings.campus_id']);
            foreach ($buildings as $bld) {
                if ((int) $bld->campus_id > 0) {
                    $ids[] = (int) $bld->campus_id;
                }
            }
            $rooms = $this->relationLoaded('assignedRooms')
                ? $this->assignedRooms
                : (Schema::hasTable('user_room_assignments') ? $this->assignedRooms()->get(['rooms.id', 'rooms.campus_id']) : collect());
            foreach ($rooms as $rm) {
                if ((int) $rm->campus_id > 0) {
                    $ids[] = (int) $rm->campus_id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    public function isVisibleInCampus(?int $campusId): bool
    {
        if ($campusId === null || $campusId <= 0 || $this->isGlobalVisibility()) {
            return true;
        }

        return in_array($campusId, $this->visibleCampusIds(), true);
    }

    public function isBuildingIncharge(): bool
    {
        return $this->role === UserRole::BUILDING_INCHARGE;
    }

    public function isFloorIncharge(): bool
    {
        return $this->role === UserRole::FLOOR_INCHARGE;
    }

    public function isTeacher(): bool
    {
        return $this->role === UserRole::TEACHER;
    }

    public function isSupportOwner(): bool
    {
        return $this->role === UserRole::PLATFORM_OWNER;
    }

    /**
     * @return list<string>
     */
    public function resolvedPermissions(): array
    {
        if ($this->isSupportOwner()) {
            return ['support_owner_panel'];
        }

        if ($this->isSuperAdmin()) {
            return PermissionCatalog::keys();
        }

        if (is_array($this->permissions)) {
            $resolved = array_values(array_intersect(PermissionCatalog::keys(), $this->permissions));
        } else {
            $resolved = PermissionCatalog::defaultsForRole($this->role, false);
        }

        // Q & A Manager strictly reviews/approves submitted papers and flags errors; formal notices always go via Academic Head.
        if ($this->role === UserRole::QA_MANAGER) {
            return array_values(array_diff($resolved, ['notices_dispatch', 'notices_self']));
        }

        return $resolved;
    }

    public function hasPermission(string ...$requiredPermissions): bool
    {
        if (in_array('support_owner_panel', $requiredPermissions, true)) {
            return $this->isSupportOwner();
        }

        if ($this->isSupportOwner()) {
            return false;
        }

        if ($this->isSuperAdmin()) {
            return true;
        }

        $granted = $this->resolvedPermissions();
        foreach ($requiredPermissions as $perm) {
            if (in_array($perm, $granted, true)) {
                return true;
            }
        }

        return false;
    }
}
