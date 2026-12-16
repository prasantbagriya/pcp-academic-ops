<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class AcademicCalendarDay extends Model
{
    protected $fillable = [
        'calendar_date',
        'campus_id',
        'day_type',
        'title',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'calendar_date' => 'date',
        ];
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
