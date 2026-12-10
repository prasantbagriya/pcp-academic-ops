<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\RoomFloorResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Building extends Model
{
    protected $fillable = [
        'campus_id',
        'code',
        'name',
        'stream',
        'total_floors',
        'floor_labels',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'total_floors' => 'integer',
            'floor_labels' => 'array',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * Ordered floor options configured on this building (or derived fallback).
     *
     * @return list<string>
     */
    public function resolvedFloorOptions(): array
    {
        if (is_array($this->floor_labels) && $this->floor_labels !== []) {
            return array_values(array_unique(array_filter(array_map(
                static fn (mixed $v): string => trim((string) $v),
                $this->floor_labels,
            ))));
        }

        if ($this->total_floors !== null) {
            return RoomFloorResolver::buildFloorLabels((int) $this->total_floors, true, false);
        }

        return RoomFloorResolver::standardFloorOptions();
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function rooms(): HasMany
    {
        return $this->hasMany(Room::class);
    }
}
