<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class TeacherNotice extends Model
{
    protected $fillable = [
        'faculty_id',
        'issued_by_user_id',
        'related_objection_id',
        'notice_date',
        'week_start_date',
        'category',
        'severity',
        'title',
        'message',
        'email_status',
        'email_error',
        'push_status',
        'acknowledged_at',
    ];

    protected function casts(): array
    {
        return [
            'notice_date' => 'date',
            'week_start_date' => 'date',
            'acknowledged_at' => 'datetime',
        ];
    }

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class);
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_user_id');
    }

    public function objection(): BelongsTo
    {
        return $this->belongsTo(PunctualityObjection::class, 'related_objection_id');
    }
}
