<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class FacultyPenaltyEntry extends Model
{
    protected $fillable = [
        'faculty_id',
        'campus_id',
        'penalty_rule_id',
        'dpr_task_id',
        'objection_id',
        'teacher_notice_id',
        'entry_date',
        'billing_month',
        'rule_code',
        'rule_name',
        'points',
        'quantity',
        'total_points',
        'source',
        'status',
        'reason',
        'waived_reason',
        'recorded_by_user_id',
        'approved_by_user_id',
        'approved_at',
        'approval_note',
        'waived_by_user_id',
        'waived_at',
    ];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date',
            'points' => 'integer',
            'quantity' => 'integer',
            'total_points' => 'integer',
            'approved_at' => 'datetime',
            'waived_at' => 'datetime',
        ];
    }

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class);
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(PenaltyRule::class, 'penalty_rule_id');
    }

    public function notice(): BelongsTo
    {
        return $this->belongsTo(TeacherNotice::class, 'teacher_notice_id');
    }

    public function dprTask(): BelongsTo
    {
        return $this->belongsTo(FacultyDprTask::class, 'dpr_task_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function waivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'waived_by_user_id');
    }
}
