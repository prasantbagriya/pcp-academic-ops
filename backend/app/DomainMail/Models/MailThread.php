<?php

declare(strict_types=1);

namespace App\DomainMail\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class MailThread extends Model
{
    protected $table = 'mail_threads';

    protected $fillable = [
        'mailbox_id',
        'remote_folder',
        'subject',
        'normalized_subject',
        'counterparty_email',
        'counterparty_name',
        'snippet',
        'status',
        'folder',
        'priority',
        'assigned_to_user_id',
        'labels_json',
        'unread_count',
        'message_count',
        'is_starred',
        'linked_entity_type',
        'linked_entity_id',
        'last_message_at',
        'last_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'labels_json' => 'array',
            'unread_count' => 'integer',
            'message_count' => 'integer',
            'is_starred' => 'boolean',
            'linked_entity_id' => 'integer',
            'last_message_at' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }

    public function mailbox(): BelongsTo
    {
        return $this->belongsTo(StaffMailbox::class, 'mailbox_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(MailMessage::class, 'thread_id')->orderBy('sent_at')->orderBy('id');
    }
}
