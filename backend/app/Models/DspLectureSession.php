<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class DspLectureSession extends Model
{
    protected $fillable = [
        'dsp_plan_id',
        'dsp_lecture_id',
        'dpr_task_id',
        'eod_teaching_log_id',
        'schedule_date',
        'taught_by_faculty_id',
        'is_substitute_session',
        'planned_minutes',
        'actual_minutes',
        'session_outcome',
        'progress_pct_delta',
        'remaining_subtopic',
        'covered_topic_paths_json',
        'topic_progress_json',
        'timeline_match_status',
        'dpr_status_snapshot',
        'mismatch_flag',
        'delay_reason_code',
        'remarks',
    ];

    protected function casts(): array
    {
        return [
            'schedule_date' => 'date',
            'is_substitute_session' => 'boolean',
            'planned_minutes' => 'integer',
            'actual_minutes' => 'integer',
            'progress_pct_delta' => 'integer',
            'covered_topic_paths_json' => 'array',
            'topic_progress_json' => 'array',
            'mismatch_flag' => 'boolean',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(DspPlan::class, 'dsp_plan_id');
    }

    public function lecture(): BelongsTo
    {
        return $this->belongsTo(DspLecture::class, 'dsp_lecture_id');
    }

    public function dprTask(): BelongsTo
    {
        return $this->belongsTo(FacultyDprTask::class, 'dpr_task_id');
    }

    public function eodTeachingLog(): BelongsTo
    {
        return $this->belongsTo(EodTeachingLog::class, 'eod_teaching_log_id');
    }

    public function taughtByFaculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class, 'taught_by_faculty_id');
    }
}
