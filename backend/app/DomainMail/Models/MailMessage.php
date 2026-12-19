<?php

declare(strict_types=1);

namespace App\DomainMail\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class MailMessage extends Model
{
    protected $table = 'mail_messages';

    protected $fillable = [
        'thread_id',
        'mailbox_id',
        'remote_uid',
        'direction',
        'message_id_header',
        'in_reply_to',
        'references_header',
        'from_email',
        'from_name',
        'to_json',
        'cc_json',
        'bcc_json',
        'subject',
        'body_text',
        'body_html_sanitized',
        'has_remote_images',
        'sent_by_user_id',
        'delivery_status',
        'delivery_provider',
        'is_read',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'to_json' => 'array',
            'cc_json' => 'array',
            'bcc_json' => 'array',
            'has_remote_images' => 'boolean',
            'is_read' => 'boolean',
            'sent_at' => 'datetime',
        ];
    }

    public function thread(): BelongsTo
    {
        return $this->belongsTo(MailThread::class, 'thread_id');
    }

    public function mailbox(): BelongsTo
    {
        return $this->belongsTo(StaffMailbox::class, 'mailbox_id');
    }

    public function sentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by_user_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(MailAttachment::class, 'message_id');
    }
}
