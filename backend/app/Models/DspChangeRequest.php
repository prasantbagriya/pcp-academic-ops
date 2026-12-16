<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class DspChangeRequest extends Model
{
    protected $fillable = [
        'dsp_plan_id',
        'dsp_lecture_id',
        'requested_by_faculty_id',
        'request_type',
        'requested_extra_sessions',
        'reason',
        'status',
        'reviewed_by_user_id',
        'reviewed_at',
        'review_note',
    ];

    protected function casts(): array
    {
        return [
            'requested_extra_sessions' => 'integer',
            'reviewed_at' => 'datetime',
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

    public function requestedByFaculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class, 'requested_by_faculty_id');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }
}
