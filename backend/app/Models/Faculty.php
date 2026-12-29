<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Faculty extends Model
{
    protected $table = 'faculty';

    protected $fillable = [
        'user_id',
        'emp_code',
        'faculty_code',
        'name',
        'subject',
        'department',
        'phone',
        'email',
        'home_campus_id',
        'visibility_mode',
        'designation',
        'qualification',
        'experience_years',
        'date_of_birth',
        'joining_date',
        'gender',
        'blood_group',
        'emergency_contact_name',
        'emergency_contact_phone',
        'address',
        'city',
        'bio_notes',
        'default_shift_start',
        'default_shift_end',
        'min_daily_duty_minutes',
        'monitoring_enabled',
        'include_in_low_duty_audit',
        'is_hod_excluded',
        'legacy_name_variants',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'visibility_mode' => 'WING_SCOPED',
    ];

    protected static function booted(): void
    {
        static::updating(static function (self $faculty): void {
            if ($faculty->isDirty([
                'min_daily_duty_minutes',
                'monitoring_enabled',
                'include_in_low_duty_audit',
                'is_hod_excluded',
            ])) {
                FacultyNormSnapshot::ensureBaselineFromOriginal($faculty, auth()->id());
            }
        });

        static::updated(static function (self $faculty): void {
            if ($faculty->wasChanged([
                'min_daily_duty_minutes',
                'monitoring_enabled',
                'include_in_low_duty_audit',
                'is_hod_excluded',
            ])) {
                FacultyNormSnapshot::recordForDate($faculty, null, auth()->id());
            }
        });
    }

    protected function casts(): array
    {
        return [
            'experience_years' => 'integer',
            'date_of_birth' => 'date',
            'joining_date' => 'date',
            'min_daily_duty_minutes' => 'integer',
            'monitoring_enabled' => 'boolean',
            'include_in_low_duty_audit' => 'boolean',
            'is_hod_excluded' => 'boolean',
            'legacy_name_variants' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Exclude faculty rows linked to Super Admin / Platform Owner accounts so
     * administrative accounts never appear inside teacher pickers, rosters, or audits.
     */
    public function scopeExcludeAdminAccounts(Builder $query): Builder
    {
        return $query->whereDoesntHave('user', static function (Builder $uq): void {
            $uq->whereIn('role', [
                UserRole::ADMIN_HEAD->value,
                UserRole::PLATFORM_OWNER->value,
            ])->orWhere('is_super_admin', true);
        });
    }

    public function homeCampus(): BelongsTo
    {
        return $this->belongsTo(Campus::class, 'home_campus_id');
    }

    public function campusAssignments(): HasMany
    {
        return $this->hasMany(FacultyCampusAssignment::class);
    }

    public function isGlobalVisibility(): bool
    {
        return strtoupper((string) ($this->visibility_mode ?: 'WING_SCOPED')) === 'GLOBAL';
    }

    /**
     * Effective visible campus IDs when visibility_mode is WING_SCOPED.
     *
     * @return list<int>
     */
    public function visibleCampusIds(): array
    {
        $ids = $this->relationLoaded('campusAssignments')
            ? $this->campusAssignments->pluck('campus_id')->map(static fn ($id): int => (int) $id)->all()
            : $this->campusAssignments()->pluck('campus_id')->map(static fn ($id): int => (int) $id)->all();

        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));

        if ($ids === [] && $this->home_campus_id !== null && (int) $this->home_campus_id > 0) {
            $ids[] = (int) $this->home_campus_id;
        }

        return $ids;
    }

    public function isVisibleInCampus(?int $campusId): bool
    {
        if ($campusId === null || $campusId <= 0 || $this->isGlobalVisibility()) {
            return true;
        }

        return in_array($campusId, $this->visibleCampusIds(), true);
    }

    public function ocsSlots(): HasMany
    {
        return $this->hasMany(OcsSlot::class);
    }

    public function dprTasks(): HasMany
    {
        return $this->hasMany(FacultyDprTask::class)->orderBy('start_time');
    }

    public function objections(): HasMany
    {
        return $this->hasMany(PunctualityObjection::class)->orderByDesc('id');
    }

    public function notices(): HasMany
    {
        return $this->hasMany(TeacherNotice::class)->orderByDesc('id');
    }

    public function dailyEodReports(): HasMany
    {
        return $this->hasMany(TeacherDailyEodReport::class)->orderByDesc('schedule_date');
    }
}
