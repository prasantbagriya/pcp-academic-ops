<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class WingTimeSlotReplacement extends Model
{
    protected $fillable = [
        'campus_id',
        'old_wing_time_slot_id',
        'new_wing_time_slot_id',
        'old_start_time',
        'old_end_time',
        'new_start_time',
        'new_end_time',
        'effective_from',
        'affected_ocs_slots_count',
        'affected_dpr_tasks_count',
        'reason',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'campus_id' => 'integer',
            'old_wing_time_slot_id' => 'integer',
            'new_wing_time_slot_id' => 'integer',
            'effective_from' => 'date',
            'affected_ocs_slots_count' => 'integer',
            'affected_dpr_tasks_count' => 'integer',
            'created_by_user_id' => 'integer',
        ];
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
