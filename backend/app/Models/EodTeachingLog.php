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
        'dsp_plan_id',
        'eod_status',
        'topic_name',
        'lecture_no',
        'dsp_target_lecture_no',
        'dsp_completed_lecture_no',
        'dsp_progress_status',
        'test_name',
        'students_count',
        'remarks',
        'is_auto_accepted',
        'is_late_submission',
        'late_by_minutes',
        'submitted_at',
    ];

    protected function casts(): array
    {
        return [
            'students_count' => 'integer',
            'dsp_target_lecture_no' => 'integer',
            'dsp_completed_lecture_no' => 'integer',
            'is_auto_accepted' => 'boolean',
            'is_late_submission' => 'boolean',
            'late_by_minutes' => 'integer',
            'submitted_at' => 'datetime',
        ];
    }

    public function dspPlan(): BelongsTo
    {
        return $this->belongsTo(DspPlan::class, 'dsp_plan_id');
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
