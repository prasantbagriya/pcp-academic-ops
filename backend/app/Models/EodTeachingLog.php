<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class EodTeachingLog extends Model
{
    protected $fillable = [
        'dpr_task_id',
        'faculty_id',
        'eod_status',
        'topic_name',
        'lecture_no',
        'test_name',
        'students_count',
        'remarks',
        'is_auto_accepted',
        'submitted_at',
    ];

    protected function casts(): array
    {
        return [
            'students_count' => 'integer',
            'is_auto_accepted' => 'boolean',
            'submitted_at' => 'datetime',
        ];
    }

    public function dprTask(): BelongsTo
    {
        return $this->belongsTo(FacultyDprTask::class, 'dpr_task_id');
    }

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class);
    }
}
