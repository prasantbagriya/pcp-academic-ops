<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class FloorInchargeWarning extends Model
{
    protected $fillable = [
        'floor_user_id',
        'issued_by_user_id',
        'building_id',
        'dpr_task_id',
        'warning_date',
        'week_start_date',
        'category',
        'reason',
        'status',
        'acknowledged_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'warning_date' => 'date',
            'week_start_date' => 'date',
            'acknowledged_at' => 'datetime',
        ];
    }

    public function floorUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'floor_user_id');
    }

    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_user_id');
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function dprTask(): BelongsTo
    {
        return $this->belongsTo(FacultyDprTask::class, 'dpr_task_id');
    }
}
