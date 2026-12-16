<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Campus extends Model
{
    protected $fillable = [
        'code',
        'name',
        'short_name',
        'is_active',
        'sort_order',
        'lunch_window_start',
        'lunch_window_end',
        'lunch_break_enabled',
        'mid_break_max_minutes',
        'cross_wing_transit_max_minutes',
        'lunch_break_late_alert_minutes',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'lunch_break_enabled' => 'boolean',
            'mid_break_max_minutes' => 'integer',
            'cross_wing_transit_max_minutes' => 'integer',
            'lunch_break_late_alert_minutes' => 'integer',
        ];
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
     *   is_wing_override: bool
     * }
     */
    public function effectiveBreakPolicy(?OperationalPolicy $globalPolicy = null): array
    {
        $globalPolicy ??= OperationalPolicy::current();

        $hasOverride = ($this->lunch_window_start !== null && $this->lunch_window_start !== '')
            || ($this->lunch_window_end !== null && $this->lunch_window_end !== '')
            || $this->lunch_break_enabled !== null
            || $this->mid_break_max_minutes !== null
            || $this->cross_wing_transit_max_minutes !== null
            || $this->lunch_break_late_alert_minutes !== null;

        return [
            'lunch_window_start' => ($this->lunch_window_start !== null && $this->lunch_window_start !== '')
                ? $this->lunch_window_start
                : $globalPolicy->lunch_window_start,
            'lunch_window_end' => ($this->lunch_window_end !== null && $this->lunch_window_end !== '')
                ? $this->lunch_window_end
                : $globalPolicy->lunch_window_end,
            'lunch_break_enabled' => $this->lunch_break_enabled !== null
                ? (bool) $this->lunch_break_enabled
                : (bool) ($globalPolicy->lunch_break_enabled ?? true),
            'mid_break_max_minutes' => $this->mid_break_max_minutes !== null
                ? (int) $this->mid_break_max_minutes
                : (int) $globalPolicy->mid_break_max_minutes,
            'cross_wing_transit_max_minutes' => $this->cross_wing_transit_max_minutes !== null
                ? (int) $this->cross_wing_transit_max_minutes
                : (int) ($globalPolicy->cross_wing_transit_max_minutes ?? 20),
            'lunch_break_late_alert_minutes' => $this->lunch_break_late_alert_minutes !== null
                ? (int) $this->lunch_break_late_alert_minutes
                : (int) $globalPolicy->lunch_break_late_alert_minutes,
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
