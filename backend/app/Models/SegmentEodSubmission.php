<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SegmentEodSubmission extends Model
{
    protected $fillable = [
        'dpr_task_id',
        'segment_id',
        'faculty_id',
        'eod_status',
        'topic_taught',
        'remarks',
        'submitted_at',
        'submitted_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'submitted_at' => 'datetime',
        ];
    }

    public function dprTask(): BelongsTo
    {
        return $this->belongsTo(FacultyDprTask::class, 'dpr_task_id');
    }

    public function segment(): BelongsTo
    {
        return $this->belongsTo(FacultyDprTaskSegment::class, 'segment_id');
    }

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class, 'faculty_id');
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }
}
