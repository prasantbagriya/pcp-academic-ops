<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UserRole;
use App\Support\PermissionCatalog;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
            'experience_years' => 'integer',
            'date_of_birth' => 'date',
            'joining_date' => 'date',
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

    public function isScheduler(): bool
    {
        return $this->role === UserRole::SCHEDULER;
    }

    public function isFloorIncharge(): bool
    {
        return $this->role === UserRole::FLOOR_INCHARGE;
    }

    public function isTeacher(): bool
    {
        return $this->role === UserRole::TEACHER;
    }

    /**
     * @return list<string>
     */
    public function resolvedPermissions(): array
    {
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
