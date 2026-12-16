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
        'topic_name',
        'subtopic',
        'topic_planned_days',
        'planned_day_index',
        'planned_date',
    ];

    protected function casts(): array
    {
        return [
            'lecture_no' => 'integer',
            'topic_planned_days' => 'integer',
            'planned_day_index' => 'integer',
            'planned_date' => 'date',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(DspPlan::class, 'dsp_plan_id');
    }
}
