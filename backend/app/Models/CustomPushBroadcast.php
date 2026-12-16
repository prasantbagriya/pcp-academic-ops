<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class CustomPushBroadcast extends Model
{
    protected $fillable = [
        'created_by_user_id',
        'campus_id',
        'title',
        'body',
        'category',
        'target_mode',
        'target_roles',
        'target_user_ids',
        'target_url',
        'dispatch_mode',
        'scheduled_for',
        'status',
        'sent_at',
        'recipients_count',
        'push_attempted_count',
        'push_delivered_count',
        'fcm_configured',
        'delivery_summary',
    ];

    protected function casts(): array
    {
        return [
            'target_roles' => 'array',
            'target_user_ids' => 'array',
            'scheduled_for' => 'datetime',
            'sent_at' => 'datetime',
            'recipients_count' => 'integer',
            'push_attempted_count' => 'integer',
            'push_delivered_count' => 'integer',
            'fcm_configured' => 'boolean',
            'delivery_summary' => 'array',
        ];
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
