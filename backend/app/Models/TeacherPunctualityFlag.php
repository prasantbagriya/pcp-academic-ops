<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class TeacherPunctualityFlag extends Model
{
    protected $fillable = [
        'faculty_id',
        'flag_scope',
        'trigger_mode',
        'flag_date',
        'week_start_date',
        'late_days_count',
        'late_minutes_total',
        'trigger_reason',
        'status',
        'flagged_by_user_id',
        'resolved_by_user_id',
        'resolution_note',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'flag_date' => 'date',
            'week_start_date' => 'date',
            'late_days_count' => 'integer',
            'late_minutes_total' => 'integer',
            'resolved_at' => 'datetime',
        ];
    }

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class);
    }

    public function flaggedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'flagged_by_user_id');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by_user_id');
    }
}
