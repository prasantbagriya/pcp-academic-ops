<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ObjectionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class PunctualityObjection extends Model
{
    protected $fillable = [
        'monitoring_log_id',
        'dpr_task_id',
        'faculty_id',
        'task_date',
        'week_start_date',
        'resolution_type',
        'reason_text',
        'requested_status',
        'requested_in_time',
        'requested_out_time',
        'status',
        'reviewed_by_user_id',
        'adjusted_in_time',
        'adjusted_out_time',
        'adjusted_status',
        'adjusted_credit_minutes',
        'ah_resolution_note',
        'auto_accept_deadline',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'task_date' => 'date',
            'week_start_date' => 'date',
            'status' => ObjectionStatus::class,
            'adjusted_credit_minutes' => 'integer',
            'auto_accept_deadline' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function monitoringLog(): BelongsTo
    {
        return $this->belongsTo(MonitoringLog::class);
    }

    public function dprTask(): BelongsTo
    {
        return $this->belongsTo(FacultyDprTask::class, 'dpr_task_id');
    }

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }
}
