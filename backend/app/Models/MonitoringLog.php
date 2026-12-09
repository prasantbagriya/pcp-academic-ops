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
        'floor_defaulted',
        'floor_default_type',
        'floor_miss_reason',
        'corrected_by_user_id',
        'corrected_at',
        'teacher_arrived_on_time',
        'teacher_arrived_at',
        'delay_reason',
        'late_room_join_minutes',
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
            'floor_defaulted' => 'boolean',
            'corrected_at' => 'datetime',
            'teacher_arrived_on_time' => 'boolean',
            'late_room_join_minutes' => 'integer',
            'lock_at' => 'datetime',
            'is_locked' => 'boolean',
        ];
    }

    /**
     * Join time reported on Teacher portals & Teacher punctuality reports.
     * When the teacher arrived on time but waited outside because the room/previous class
     * ran late, preserve the teacher's on-time start rather than blaming them for room delay.
     */
    public function effectiveTeacherInTime(?string $scheduledStartTime = null): ?string
    {
        if ($this->teacher_arrived_on_time) {
            $sched = ($scheduledStartTime !== null && $scheduledStartTime !== '')
                ? substr($scheduledStartTime, 0, 5)
                : null;
            if ($this->teacher_arrived_at !== null) {
                $arrived = substr((string) $this->teacher_arrived_at, 0, 5);

                return ($sched !== null && $arrived > $sched) ? $sched : $arrived;
            }
            if ($sched !== null) {
                return $sched;
            }
        }

        return $this->actual_in_time ? substr((string) $this->actual_in_time, 0, 5) : null;
    }

    public function dprTask(): BelongsTo
    {
        return $this->belongsTo(FacultyDprTask::class, 'dpr_task_id');
    }

    public function corrector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'corrected_by_user_id');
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
