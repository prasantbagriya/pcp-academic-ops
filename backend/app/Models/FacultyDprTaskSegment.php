<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class FacultyDprTaskSegment extends Model
{
    public const KIND_PRIMARY = 'PRIMARY';

    public const KIND_SHIFTED_IN = 'SHIFTED_IN';

    public const KIND_SWAPPED_IN = 'SWAPPED_IN';

    public const KIND_COVERED_DISPLACED = 'COVERED_DISPLACED';

    public const KIND_SELF_STUDY_REMAINDER = 'SELF_STUDY_REMAINDER';

    public const KIND_CANCELLED_REMAINDER = 'CANCELLED_REMAINDER';

    public const DISPOSITIONS = [
        'RELEASED_FREE',
        'SHIFTED_TO_TASK',
        'ASSIGNED_NEW_DUTY',
        'MARKED_LEAVE',
        'EMERGENCY_EXIT',
        'CANCELLED',
    ];

    protected $fillable = [
        'dpr_task_id',
        'shift_event_id',
        'segment_order',
        'start_time',
        'end_time',
        'duration_minutes',
        'assigned_faculty_id',
        'original_faculty_id',
        'campus_id',
        'credit_campus_id',
        'building_id',
        'room_id',
        'segment_kind',
        'outgoing_disposition',
        'target_dpr_task_id',
        'source_dpr_task_id',
        'handover_note',
        'is_active',
        'dsp_subject_mismatch',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'segment_order' => 'integer',
            'duration_minutes' => 'integer',
            'is_active' => 'boolean',
            'dsp_subject_mismatch' => 'boolean',
        ];
    }

    public function dprTask(): BelongsTo
    {
        return $this->belongsTo(FacultyDprTask::class, 'dpr_task_id');
    }

    public function shiftEvent(): BelongsTo
    {
        return $this->belongsTo(SlotShiftEvent::class, 'shift_event_id');
    }

    public function assignedFaculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class, 'assigned_faculty_id');
    }

    public function originalFaculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class, 'original_faculty_id');
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function creditCampus(): BelongsTo
    {
        return $this->belongsTo(Campus::class, 'credit_campus_id');
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function targetTask(): BelongsTo
    {
        return $this->belongsTo(FacultyDprTask::class, 'target_dpr_task_id');
    }

    public function sourceTask(): BelongsTo
    {
        return $this->belongsTo(FacultyDprTask::class, 'source_dpr_task_id');
    }

    public function eodSubmissions(): HasMany
    {
        return $this->hasMany(SegmentEodSubmission::class, 'segment_id');
    }
}
