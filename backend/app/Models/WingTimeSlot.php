<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class WingTimeSlot extends Model
{
    protected $fillable = [
        'campus_id',
        'label',
        'start_time',
        'end_time',
        'sort_order',
        'effective_from',
        'effective_to',
        'replaced_by_id',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'campus_id' => 'integer',
            'sort_order' => 'integer',
            'effective_from' => 'date',
            'effective_to' => 'date',
            'replaced_by_id' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function replacedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaced_by_id');
    }

    public function isEffectiveOnDate(string $ymd): bool
    {
        if ($this->effective_from !== null && $this->effective_from->toDateString() > $ymd) {
            return false;
        }
        if ($this->effective_to !== null && $this->effective_to->toDateString() < $ymd) {
            return false;
        }

        return true;
    }

    public function timeKey(): string
    {
        return "{$this->start_time}-{$this->end_time}";
    }
}
