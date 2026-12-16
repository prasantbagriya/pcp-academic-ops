<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SchedulerComplianceLog extends Model
{
    protected $fillable = [
        'campus_id',
        'schedule_date',
        'cutoff_time',
        'event_type',
        'actor_user_id',
        'details',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'schedule_date' => 'date',
            'occurred_at' => 'datetime',
        ];
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
