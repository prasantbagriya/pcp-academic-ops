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
        'faculty_id',
        'week_start_date',
        'reason_text',
        'status',
        'reviewed_by_user_id',
        'adjusted_in_time',
        'adjusted_out_time',
        'ah_resolution_note',
        'auto_accept_deadline',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'week_start_date' => 'date',
            'status' => ObjectionStatus::class,
            'auto_accept_deadline' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function monitoringLog(): BelongsTo
    {
        return $this->belongsTo(MonitoringLog::class);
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
