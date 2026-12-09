<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\HuiActivity;
use App\Enums\MonitoringStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class MonitoringLog extends Model
{
    protected $fillable = [
        'dpr_task_id',
        'logged_by_user_id',
        'status',
        'hui_activity',
        'actual_in_time',
        'actual_out_time',
        'substitute_faculty_id',
        'credit_faculty_id',
        'credit_minutes',
        'student_count',
        'remark',
        'entry_submitted_at',
        'exit_submitted_at',
        'missed_before_next_class',
        'lock_at',
        'is_locked',
    ];

    protected function casts(): array
    {
        return [
            'status' => MonitoringStatus::class,
            'hui_activity' => HuiActivity::class,
            'credit_minutes' => 'integer',
            'student_count' => 'integer',
            'entry_submitted_at' => 'datetime',
            'exit_submitted_at' => 'datetime',
            'missed_before_next_class' => 'boolean',
            'lock_at' => 'datetime',
            'is_locked' => 'boolean',
        ];
    }

    public function dprTask(): BelongsTo
    {
        return $this->belongsTo(FacultyDprTask::class, 'dpr_task_id');
    }

    public function logger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'logged_by_user_id');
    }

    public function substituteFaculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class, 'substitute_faculty_id');
    }

    public function creditFaculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class, 'credit_faculty_id');
    }
}
