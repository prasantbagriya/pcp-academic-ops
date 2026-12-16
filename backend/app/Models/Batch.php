<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class Batch extends Model
{
    protected $fillable = [
        'campus_id',
        'ocs_division_id',
        'code',
        'name',
        'short_class_label',
        'coordinator_name',
        'coordinator_phone',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function ocsDivision(): BelongsTo
    {
        return $this->belongsTo(OcsDivision::class);
    }
}
