<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class TeacherDailyEodReport extends Model
{
    protected $fillable = [
        'faculty_id',
        'schedule_date',
        'remarks_by_faculty',
        'faculty_signature',
        'submitted_by_user_id',
        'is_auto_accepted',
        'is_late_submission',
        'late_by_minutes',
        'submitted_at',
        'last_edited_at',
    ];

    protected function casts(): array
    {
        return [
            'schedule_date' => 'date',
            'is_auto_accepted' => 'boolean',
            'is_late_submission' => 'boolean',
            'late_by_minutes' => 'integer',
            'submitted_at' => 'datetime',
            'last_edited_at' => 'datetime',
        ];
    }

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class);
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }
}
