<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class FloorMissedEscalation extends Model
{
    protected $fillable = [
        'dpr_task_id',
        'floor_user_id',
        'building_id',
        'miss_type',
        'floor_miss_reason',
        'proposed_payload',
        'status',
        'resolved_by_user_id',
        'resolved_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'proposed_payload' => 'array',
            'resolved_at' => 'datetime',
        ];
    }

    public function dprTask(): BelongsTo
    {
        return $this->belongsTo(FacultyDprTask::class, 'dpr_task_id');
    }

    public function floorUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'floor_user_id');
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by_user_id');
    }
}
