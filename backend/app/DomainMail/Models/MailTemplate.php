<?php

declare(strict_types=1);

namespace App\DomainMail\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class MailTemplate extends Model
{
    protected $table = 'mail_templates';

    protected $fillable = [
        'mailbox_id',
        'name',
        'subject_prefix',
        'body_text',
        'is_active',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function mailbox(): BelongsTo
    {
        return $this->belongsTo(StaffMailbox::class, 'mailbox_id');
    }
}
