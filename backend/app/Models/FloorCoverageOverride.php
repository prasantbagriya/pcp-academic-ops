<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class FloorCoverageOverride extends Model
{
    protected $fillable = [
        'coverage_date',
        'campus_id',
        'building_id',
        'floor_label',
        'original_floor_user_id',
        'replacement_floor_user_id',
        'assigned_by_user_id',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'coverage_date' => 'date',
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

    public function originalFloorUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'original_floor_user_id');
    }

    public function replacementFloorUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'replacement_floor_user_id');
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by_user_id');
    }
}
