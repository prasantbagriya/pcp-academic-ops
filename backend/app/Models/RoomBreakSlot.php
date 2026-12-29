<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class RoomBreakSlot extends Model
{
    protected $fillable = [
        'campus_id',
        'building_id',
        'room_id',
        'schedule_date',
        'effective_from',
        'effective_to',
        'break_kind',
        'label',
        'start_time',
        'end_time',
        'duration_minutes',
        'is_active',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'schedule_date' => 'date',
            'effective_from' => 'date',
            'effective_to' => 'date',
            'duration_minutes' => 'integer',
            'is_active' => 'boolean',
        ];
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

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function isLunchKind(): bool
    {
        return strtoupper(trim((string) $this->break_kind)) === 'LUNCH_BREAK';
    }

    public function windowLabel(): string
    {
        return substr((string) $this->start_time, 0, 5).'–'.substr((string) $this->end_time, 0, 5);
    }
}
