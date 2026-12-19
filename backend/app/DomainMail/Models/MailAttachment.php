<?php

declare(strict_types=1);

namespace App\DomainMail\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class MailAttachment extends Model
{
    protected $table = 'mail_attachments';

    protected $fillable = [
        'message_id',
        'mailbox_id',
        'original_name',
        'mime_type',
        'size_bytes',
        'storage_path',
        'sha256_hash',
    ];

    protected $hidden = [
        'storage_path',
    ];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
        ];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(MailMessage::class, 'message_id');
    }

    public function mailbox(): BelongsTo
    {
        return $this->belongsTo(StaffMailbox::class, 'mailbox_id');
    }
}
