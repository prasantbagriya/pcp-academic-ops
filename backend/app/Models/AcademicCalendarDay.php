<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class AcademicCalendarDay extends Model
{
    public const DAY_TYPES = [
        'HOLIDAY',
        'VACATION',
        'EXAM_DAY',
        'EVENT',
        'WORKING_OVERRIDE',
    ];

    public const APPLIES_TO = [
        'ALL',
        'STUDENTS_ONLY',
        'TEACHERS',
        'ALL_STAFF',
    ];

    protected $fillable = [
        'calendar_date',
        'end_date',
        'group_uuid',
        'campus_id',
        'day_type',
        'title',
        'description',
        'applies_to',
        'is_half_day',
        'day_weight',
        'lock_schedule',
        'is_active',
        'archived_at',
        'archived_by_user_id',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'calendar_date' => 'date',
            'end_date' => 'date',
            'is_half_day' => 'boolean',
            'day_weight' => 'float',
            'lock_schedule' => 'boolean',
            'is_active' => 'boolean',
            'archived_at' => 'datetime',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function archivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archived_by_user_id');
    }

    public static function isHolidayType(string $dayType): bool
    {
        return in_array(strtoupper(trim($dayType)), ['HOLIDAY', 'VACATION'], true);
    }

    public function effectiveWeight(): float
    {
        $type = strtoupper(trim((string) $this->day_type));
        if (! self::isHolidayType($type)) {
            return 0.0;
        }
        if ($this->is_half_day) {
            return 0.5;
        }
        $w = (float) ($this->day_weight ?? 1.0);

        return $w > 0 ? min(1.0, $w) : 1.0;
    }

    public function blocksSchedule(): bool
    {
        return (bool) ($this->is_active ?? true)
            && self::isHolidayType((string) $this->day_type)
            && (bool) ($this->lock_schedule ?? true)
            && ! (bool) ($this->is_half_day ?? false);
    }

    /**
     * Full-day locked holiday affecting Teachers, Floor/Building Incharges, and Schedules.
     * Automatically clears the next working day without deleting or altering any records.
     */
    public function blocksOperations(): bool
    {
        return $this->blocksSchedule()
            && $this->effectiveWeight() >= 1.0
            && strtoupper((string) ($this->applies_to ?? 'ALL')) !== 'STUDENTS_ONLY';
    }
}
