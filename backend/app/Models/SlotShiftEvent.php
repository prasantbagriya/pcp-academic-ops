<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class SlotShiftEvent extends Model
{
    public const REASON_CODES = [
        'EMERGENCY_LEAVE',
        'HEALTH_ISSUE',
        'SWAP_REQUEST',
        'CROSS_WING_URGENT',
        'ADMIN_REASSIGNMENT',
        'LATE_ARRIVAL',
        'OTHER',
    ];

    protected $fillable = [
        'shift_group_uuid',
        'schedule_date',
        'effective_time',
        'reason_code',
        'reason_note',
        'primary_dpr_task_id',
        'campus_id',
        'initiated_by_user_id',
        'approved_by_user_id',
        'status',
        'reversed_by_event_id',
        'impact_summary_json',
    ];

    protected function casts(): array
    {
        return [
            'schedule_date' => 'date',
            'impact_summary_json' => 'array',
        ];
    }

    public function primaryTask(): BelongsTo
    {
        return $this->belongsTo(FacultyDprTask::class, 'primary_dpr_task_id');
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function initiator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by_user_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function segments(): HasMany
    {
        return $this->hasMany(FacultyDprTaskSegment::class, 'shift_event_id')->orderBy('dpr_task_id')->orderBy('segment_order');
    }
}
