<?php

declare(strict_types=1);

namespace App\DomainMail\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class MailSyncLog extends Model
{
    protected $table = 'mail_sync_logs';

    protected $fillable = [
        'mailbox_id',
        'action',
        'status',
        'items_processed',
        'error_message',
        'meta_json',
        'triggered_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'items_processed' => 'integer',
            'meta_json' => 'array',
        ];
    }

    public function mailbox(): BelongsTo
    {
        return $this->belongsTo(StaffMailbox::class, 'mailbox_id');
    }

    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by_user_id');
    }
}
