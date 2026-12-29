<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

final class Campus extends Model
{
    protected $fillable = [
        'code',
        'name',
        'short_name',
        'is_active',
        'sort_order',
        'academic_head_user_id',
        'academic_head_name',
        'academic_head_phone',
        'wing_address',
        'wing_contact_email',
        'wing_website',
        'lunch_window_start',
        'lunch_window_end',
        'lunch_break_enabled',
        'mid_break_max_minutes',
        'cross_wing_transit_max_minutes',
        'lunch_break_late_alert_minutes',
        'default_period_minutes',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'academic_head_user_id' => 'integer',
            'lunch_break_enabled' => 'boolean',
            'mid_break_max_minutes' => 'integer',
            'cross_wing_transit_max_minutes' => 'integer',
            'lunch_break_late_alert_minutes' => 'integer',
            'default_period_minutes' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        $clearMemo = static function (): void {
            if (app()->bound('pcp.memo.default_period_minutes')) {
                app()->forgetInstance('pcp.memo.default_period_minutes');
            }
        };

        static::saved($clearMemo);
        static::deleted($clearMemo);
    }

    public function academicHeadUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'academic_head_user_id');
    }

    /**
     * Resolve effective letterhead header/footer & Academic Head contact details for this Wing.
     *
     * @param  Collection<int, User>|null  $wingManagers  Optional preloaded active wing ADMIN_HEAD/SCHEDULER users
     * @return array{
     *   wing_code: string,
     *   wing_name: string,
     *   wing_address: string,
     *   academic_head_user_id: int|null,
     *   academic_head_name: string,
     *   academic_head_phone: string|null,
     *   wing_contact_email: string,
     *   wing_website: string
     * }
     */
    public function effectiveNoticeProfile(?Collection $wingManagers = null): array
    {
        $managers = $wingManagers;
        if ($managers === null) {
            $managers = User::query()
                ->where('campus_id', $this->id)
                ->where('is_active', true)
                ->whereIn('role', [UserRole::ACADEMIC_HEAD->value, UserRole::ADMIN_HEAD->value, UserRole::SCHEDULER->value])
                ->orderBy('id')
                ->get(['id', 'name', 'phone', 'email', 'role', 'campus_id']);
        } else {
            $managers = $managers->where('campus_id', $this->id)->values();
        }

        $linkedAh = $this->academic_head_user_id !== null
            ? ($this->relationLoaded('academicHeadUser') ? $this->academicHeadUser : User::query()->find($this->academic_head_user_id))
            : null;

        // Prefer dedicated wing ACADEMIC_HEAD, then wing ADMIN_HEAD, with a real non-placeholder phone over legacy seed accounts (9800000001/02)
        $fallbackAh = $managers
            ->filter(static fn (User $u): bool => in_array($u->role, [UserRole::ACADEMIC_HEAD, UserRole::ADMIN_HEAD], true))
            ->sortBy(static function (User $u): array {
                $phone = trim((string) ($u->phone ?? ''));
                $roleRank = $u->role === UserRole::ACADEMIC_HEAD ? 0 : 1;
                $phoneRank = ($phone !== '' && ! str_starts_with($phone, '980000000'))
                    ? 0
                    : ($phone !== '' ? 1 : 2);

                return [$roleRank, $phoneRank];
            })
            ->first()
            ?? $managers->first(static fn (User $u): bool => trim((string) ($u->phone ?? '')) !== '');

        $resolvedAhUser = $linkedAh ?? $fallbackAh;
        $ahName = trim((string) ($this->academic_head_name ?: ($resolvedAhUser?->name ?? 'Academic Head')));
        $ahPhoneRaw = trim((string) ($this->academic_head_phone ?: ($resolvedAhUser?->phone ?? '')));
        $defaultAddress = str_contains(strtolower((string) $this->name), 'jaipur')
            ? 'Gopalpura Bypass, Jaipur (Rajasthan)'
            : 'Prince Eduhub, Sikar (Rajasthan)';

        return [
            'wing_code' => (string) $this->code,
            'wing_name' => (string) $this->name,
            'wing_address' => trim((string) ($this->wing_address ?: $defaultAddress)),
            'academic_head_user_id' => $resolvedAhUser?->id,
            'academic_head_name' => $ahName !== '' ? $ahName : 'Academic Head',
            'academic_head_phone' => $ahPhoneRaw !== '' ? $ahPhoneRaw : null,
            'wing_contact_email' => trim((string) ($this->wing_contact_email ?: 'pcpsikar@gmail.com')),
            'wing_website' => trim((string) ($this->wing_website ?: 'www.pcpsikar.com')),
        ];
    }

    /**
     * Resolve effective default period/lecture duration in minutes for this wing.
     */
    public function effectiveDefaultPeriodMinutes(?OperationalPolicy $globalPolicy = null, ?string $dateYmd = null): int
    {
        $globalPolicy ??= ($dateYmd !== null ? OperationalPolicy::forDate($dateYmd) : OperationalPolicy::current());
        $globalDefault = (int) ($globalPolicy->default_period_minutes ?? 80);
        $globalBounded = max(20, min(240, $globalDefault > 0 ? $globalDefault : 80));

        $snapOverride = $dateYmd !== null ? OperationalPolicy::wingOverrideForDate((int) $this->id, $dateYmd) : null;
        $rawWingPeriod = $snapOverride !== null
            ? ($snapOverride['default_period_minutes'] ?? null)
            : $this->default_period_minutes;

        if ($rawWingPeriod !== null && (int) $rawWingPeriod > 0) {
            return max(20, min(240, (int) $rawWingPeriod));
        }

        return $globalBounded;
    }

    /**
     * Resolve effective break / lunch thresholds for this wing (falling back to global OperationalPolicy).
     *
     * @return array{
     *   lunch_window_start: string,
     *   lunch_window_end: string,
     *   lunch_break_enabled: bool,
     *   mid_break_max_minutes: int,
     *   cross_wing_transit_max_minutes: int,
     *   lunch_break_late_alert_minutes: int,
     *   default_period_minutes: int,
     *   is_wing_override: bool
     * }
     */
    public function effectiveBreakPolicy(?OperationalPolicy $globalPolicy = null, ?string $dateYmd = null): array
    {
        $globalPolicy ??= ($dateYmd !== null ? OperationalPolicy::forDate($dateYmd) : OperationalPolicy::current());
        $snapOverride = $dateYmd !== null ? OperationalPolicy::wingOverrideForDate((int) $this->id, $dateYmd) : null;

        $lunchStart = $snapOverride !== null ? ($snapOverride['lunch_window_start'] ?? null) : $this->lunch_window_start;
        $lunchEnd = $snapOverride !== null ? ($snapOverride['lunch_window_end'] ?? null) : $this->lunch_window_end;
        $lunchEnabled = $snapOverride !== null ? ($snapOverride['lunch_break_enabled'] ?? null) : $this->lunch_break_enabled;
        $midMax = $snapOverride !== null ? ($snapOverride['mid_break_max_minutes'] ?? null) : $this->mid_break_max_minutes;
        $transitMax = $snapOverride !== null ? ($snapOverride['cross_wing_transit_max_minutes'] ?? null) : $this->cross_wing_transit_max_minutes;
        $lateAlert = $snapOverride !== null ? ($snapOverride['lunch_break_late_alert_minutes'] ?? null) : $this->lunch_break_late_alert_minutes;
        $periodMins = $snapOverride !== null ? ($snapOverride['default_period_minutes'] ?? null) : $this->default_period_minutes;

        $hasOverride = ($lunchStart !== null && $lunchStart !== '')
            || ($lunchEnd !== null && $lunchEnd !== '')
            || $lunchEnabled !== null
            || $midMax !== null
            || $transitMax !== null
            || $lateAlert !== null
            || $periodMins !== null;

        return [
            'lunch_window_start' => ($lunchStart !== null && $lunchStart !== '')
                ? (string) $lunchStart
                : $globalPolicy->lunch_window_start,
            'lunch_window_end' => ($lunchEnd !== null && $lunchEnd !== '')
                ? (string) $lunchEnd
                : $globalPolicy->lunch_window_end,
            'lunch_break_enabled' => $lunchEnabled !== null
                ? (bool) $lunchEnabled
                : (bool) ($globalPolicy->lunch_break_enabled ?? true),
            'mid_break_max_minutes' => $midMax !== null
                ? (int) $midMax
                : (int) $globalPolicy->mid_break_max_minutes,
            'cross_wing_transit_max_minutes' => $transitMax !== null
                ? (int) $transitMax
                : (int) ($globalPolicy->cross_wing_transit_max_minutes ?? 20),
            'lunch_break_late_alert_minutes' => $lateAlert !== null
                ? (int) $lateAlert
                : (int) $globalPolicy->lunch_break_late_alert_minutes,
            'default_period_minutes' => $this->effectiveDefaultPeriodMinutes($globalPolicy, $dateYmd),
            'is_wing_override' => $hasOverride,
        ];
    }

    public function buildings(): HasMany
    {
        return $this->hasMany(Building::class)->orderBy('sort_order');
    }

    public function rooms(): HasMany
    {
        return $this->hasMany(Room::class);
    }

    public function ocsDivisions(): HasMany
    {
        return $this->hasMany(OcsDivision::class)->orderBy('sort_order');
    }

    public function batches(): HasMany
    {
        return $this->hasMany(Batch::class);
    }

    public function wingTimeSlots(): HasMany
    {
        return $this->hasMany(WingTimeSlot::class)
            ->orderBy('sort_order')
            ->orderBy('start_time')
            ->orderBy('end_time');
    }
}
