<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class DspPlan extends Model
{
    protected $fillable = [
        'campus_id',
        'batch_id',
        'batch_display',
        'class_label',
        'subject',
        'title',
        'start_date',
        'target_end_date',
        'forecast_end_date',
        'plan_mode',
        'default_minutes_per_lecture',
        'owner_faculty_id',
        'version_no',
        'is_master_plan',
        'master_plan_id',
        'total_lectures',
        'total_planned_days',
        'status',
        'uploaded_by_user_id',
        'submitted_by_faculty_id',
        'approved_by_user_id',
        'approved_at',
        'approval_note',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'target_end_date' => 'date',
            'forecast_end_date' => 'date',
            'default_minutes_per_lecture' => 'integer',
            'version_no' => 'integer',
            'is_master_plan' => 'boolean',
            'master_plan_id' => 'integer',
            'total_lectures' => 'integer',
            'total_planned_days' => 'integer',
            'approved_at' => 'datetime',
        ];
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }

    public function lectures(): HasMany
    {
        return $this->hasMany(DspLecture::class)->orderBy('lecture_no');
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    public function submittedByFaculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class, 'submitted_by_faculty_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function ownerFaculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class, 'owner_faculty_id');
    }

    public function masterPlan(): BelongsTo
    {
        return $this->belongsTo(self::class, 'master_plan_id');
    }

    public function assignedPlans(): HasMany
    {
        return $this->hasMany(self::class, 'master_plan_id')->orderBy('batch_display');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(DspLectureSession::class, 'dsp_plan_id')->orderBy('schedule_date');
    }

    public function changeRequests(): HasMany
    {
        return $this->hasMany(DspChangeRequest::class, 'dsp_plan_id')->orderByDesc('id');
    }
}
