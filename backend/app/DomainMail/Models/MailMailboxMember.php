<?php

declare(strict_types=1);

namespace App\DomainMail\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class MailMailboxMember extends Model
{
    protected $table = 'mail_mailbox_members';

    protected $fillable = [
        'mailbox_id',
        'user_id',
        'can_view',
        'can_reply',
        'can_assign',
        'can_manage',
        'added_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'can_view' => 'boolean',
            'can_reply' => 'boolean',
            'can_assign' => 'boolean',
            'can_manage' => 'boolean',
        ];
    }

    public function mailbox(): BelongsTo
    {
        return $this->belongsTo(StaffMailbox::class, 'mailbox_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
