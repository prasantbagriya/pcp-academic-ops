<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class DspLecture extends Model
{
    protected $fillable = [
        'dsp_plan_id',
        'lecture_no',
        'week_no',
        'lecture_name',
        'topic_name',
        'subtopic',
        'topics_json',
        'topic_planned_days',
        'planned_sessions',
        'planned_minutes',
        'planned_day_index',
        'planned_date',
        'planned_start_date',
        'planned_end_date',
        'status',
        'actual_start_date',
        'actual_end_date',
        'actual_sessions_count',
        'actual_minutes_spent',
        'completion_pct',
        'topic_progress_json',
        'delay_days',
        'delay_reason_code',
        'delay_note',
    ];

    protected function casts(): array
    {
        return [
            'lecture_no' => 'integer',
            'week_no' => 'integer',
            'topics_json' => 'array',
            'topic_planned_days' => 'integer',
            'planned_sessions' => 'integer',
            'planned_minutes' => 'integer',
            'planned_day_index' => 'integer',
            'planned_date' => 'date',
            'planned_start_date' => 'date',
            'planned_end_date' => 'date',
            'actual_start_date' => 'date',
            'actual_end_date' => 'date',
            'actual_sessions_count' => 'integer',
            'actual_minutes_spent' => 'integer',
            'completion_pct' => 'integer',
            'topic_progress_json' => 'array',
            'delay_days' => 'integer',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(DspPlan::class, 'dsp_plan_id');
    }

    public function sessions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(DspLectureSession::class, 'dsp_lecture_id')->orderBy('schedule_date');
    }
}
