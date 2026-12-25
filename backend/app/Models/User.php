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

    public function isCaAccounts(): bool
    {
        return $this->role === UserRole::CA_ACCOUNTS;
    }

    public function wingRestrictedCampusId(): ?int
    {
        if ($this->isSuperAdmin() || $this->isSupportOwner()) {
            return null;
        }

        $effectiveCampusId = $this->campus_id !== null
            ? (int) $this->campus_id
            : ($this->visibleCampusIds()[0] ?? null);

        if ($effectiveCampusId === null) {
            // Centralized CA/Accounts and pure Teacher accounts operate without a fixed campus assignment.
            if ($this->role === UserRole::CA_ACCOUNTS) {
                return null;
            }

            // Fail closed when a non-super scoped/privileged user has no campus assigned.
            if (
                $this->role === UserRole::ACADEMIC_HEAD
                || ($this->role === UserRole::SCHEDULER && strtoupper((string) ($this->visibility_mode ?: 'WING_SCOPED')) !== 'GLOBAL')
                || $this->hasPermission(
                    'ocs_scheduler',
                    'reports_all_faculty',
                    'audit_alerts',
                    'user_access_management',
                    'profile_directory',
                )
                || strtoupper((string) ($this->visibility_mode ?: 'WING_SCOPED')) !== 'GLOBAL'
            ) {
                if ($this->role === UserRole::TEACHER && ! $this->hasPermission(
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
                )) {
                    return null;
                }

                return -1;
            }

            return null;
        }

        if (
            $this->role === UserRole::TEACHER
            && ! $this->hasPermission(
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
            )
        ) {
            return null;
        }

        if (
            ! $this->isGlobalVisibility()
            || $this->role === UserRole::SCHEDULER
            || $this->hasPermission(
                'ocs_scheduler',
                'reports_all_faculty',
                'audit_alerts',
                'user_access_management',
                'profile_directory',
            )
        ) {
            return $effectiveCampusId;
        }

        return null;
    }

    public function isGlobalVisibility(): bool
    {
        if ($this->isSuperAdmin() || $this->isSupportOwner()) {
            return true;
        }

        $faculty = $this->relationLoaded('faculty')
            ? $this->faculty
            : ($this->role === UserRole::TEACHER ? $this->faculty()->first() : null);

        if ($faculty !== null) {
            return $faculty->isGlobalVisibility();
        }

        return strtoupper((string) ($this->visibility_mode ?: 'WING_SCOPED')) === 'GLOBAL';
    }

    /**
     * Effective visible campus IDs when visibility_mode is WING_SCOPED.
     *
     * @return list<int>
     */
    public function visibleCampusIds(): array
    {
        $faculty = $this->relationLoaded('faculty')
            ? $this->faculty
            : ($this->role === UserRole::TEACHER ? $this->faculty()->with('campusAssignments')->first() : null);

        if ($faculty !== null) {
            return $faculty->visibleCampusIds();
        }

        $configured = is_array($this->visible_campus_ids)
            ? array_values(array_unique(array_filter(array_map('intval', $this->visible_campus_ids), static fn (int $id): bool => $id > 0)))
            : [];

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
            return array_values(array_intersect(PermissionCatalog::keys(), $this->permissions));
        }

        return PermissionCatalog::defaultsForRole($this->role, false);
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
