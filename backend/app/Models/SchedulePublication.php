<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PublicationStage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SchedulePublication extends Model
{
    protected $fillable = [
        'schedule_date',
        'campus_id',
        'stage',
        'publish_kind',
        'is_auto_dispatched',
        'notifications_dispatched',
        'scheduled_dispatch_at',
        'notifications_dispatched_at',
        'published_by',
        'slots_count',
        'tasks_count',
        'notified_teachers_count',
        'notes',
        'published_at',
    ];

    protected function casts(): array
    {
        return [
            'schedule_date' => 'date',
            'stage' => PublicationStage::class,
            'is_auto_dispatched' => 'boolean',
            'notifications_dispatched' => 'boolean',
            'scheduled_dispatch_at' => 'datetime',
            'notifications_dispatched_at' => 'datetime',
            'slots_count' => 'integer',
            'tasks_count' => 'integer',
            'notified_teachers_count' => 'integer',
            'published_at' => 'datetime',
        ];
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }
}
