<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class FacultyCampusAssignment extends Model
{
    protected $fillable = [
        'faculty_id',
        'campus_id',
        'division',
        'is_primary',
        'shift_opening',
        'shift_closing',
        'source_status',
        'timing_issue_flag',
    ];

    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
        ];
    }

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class);
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }
}
