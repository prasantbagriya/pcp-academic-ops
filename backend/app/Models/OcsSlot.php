<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ScheduleStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class OcsSlot extends Model
{
    protected $fillable = [
        'ocs_division_id',
        'schedule_date',
        'weekday',
        'campus_id',
        'building_id',
        'room_id',
        'batch_id',
        'batch_display',
        'short_class_label',
        'faculty_id',
        'substitute_faculty_id',
        'subject',
        'topic_name',
        'planned_dsp_lecture_id',
        'task_type',
        'is_self_study',
        'execution_campus_id',
        'start_time',
        'end_time',
        'duration_minutes',
        'slot_order',
        'day_rule',
        'status',
        'has_unpublished_changes',
        'last_change_note',
        'last_published_changed_at',
        'published_at',
        'published_by',
        'source',
        'raw_task_label',
        'is_clash_ignored',
        'clash_summary',
    ];

    protected function casts(): array
    {
        return [
            'schedule_date' => 'date',
            'weekday' => 'integer',
            'task_type' => 'string',
            'duration_minutes' => 'integer',
            'slot_order' => 'integer',
            'planned_dsp_lecture_id' => 'integer',
            'status' => ScheduleStatus::class,
            'has_unpublished_changes' => 'boolean',
            'last_published_changed_at' => 'datetime',
            'is_self_study' => 'boolean',
            'published_at' => 'datetime',
            'is_clash_ignored' => 'boolean',
            'clash_summary' => 'array',
        ];
    }

    public function substituteFaculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class, 'substitute_faculty_id');
    }

    public function ocsDivision(): BelongsTo
    {
        return $this->belongsTo(OcsDivision::class);
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class);
    }

    public function executionCampus(): BelongsTo
    {
        return $this->belongsTo(Campus::class, 'execution_campus_id');
    }

    public function dprTask(): HasOne
    {
        return $this->hasOne(FacultyDprTask::class, 'ocs_slot_id');
    }

    public function startAtIst(): ?Carbon
    {
        if ($this->schedule_date === null || empty($this->start_time)) {
            return null;
        }

        $dateStr = $this->schedule_date instanceof \DateTimeInterface
            ? $this->schedule_date->format('Y-m-d')
            : substr((string) $this->schedule_date, 0, 10);
        $timeStr = substr((string) $this->start_time, 0, 5);

        if (! Carbon::canBeCreatedFromFormat($dateStr.' '.$timeStr, 'Y-m-d H:i')) {
            return null;
        }

        return Carbon::createFromFormat('Y-m-d H:i', $dateStr.' '.$timeStr, 'Asia/Kolkata');
    }

    public function hasStartedInIst(?Carbon $nowIst = null): bool
    {
        $start = $this->startAtIst();
        if ($start === null) {
            return false;
        }

        $now = ($nowIst ?? now('Asia/Kolkata'))->copy()->setTimezone('Asia/Kolkata');

        return $now->greaterThanOrEqualTo($start);
    }

    protected function taskType(): Attribute
    {
        return Attribute::make(
            get: static fn (mixed $value): string => TaskTypeOption::normalizeCode(is_string($value) ? $value : null),
            set: static fn (mixed $value): string => TaskTypeOption::normalizeCode($value),
        );
    }
}
