<?php

declare(strict_types=1);

namespace App\DomainMail\Models;

use App\Models\Campus;
use App\Models\Faculty;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class StaffMailbox extends Model
{
    protected $table = 'staff_mailboxes';

    protected $fillable = [
        'user_id',
        'faculty_id',
        'campus_id',
        'domain',
        'local_part',
        'email_address',
        'display_name',
        'mailbox_type',
        'provider',
        'provider_account_id',
        'quota_mb',
        'used_mb',
        'usage_pct',
        'used_bytes',
        'quota_bytes',
        'status',
        'suspended_login',
        'suspended_incoming',
        'suspended_outgoing',
        'forward_to_email',
        'encrypted_imap_password',
        'imap_connected_at',
        'signature_text',
        'notes',
        'is_active',
        'last_quota_alert_level',
        'last_quota_alert_at',
        'last_synced_at',
        'last_inbox_synced_at',
        'last_sync_error',
        'created_by_user_id',
    ];

    /**
     * Never expose stored IMAP credentials in any JSON response or array export.
     *
     * @var list<string>
     */
    protected $hidden = [
        'encrypted_imap_password',
    ];

    protected function casts(): array
    {
        return [
            'quota_mb' => 'integer',
            'used_mb' => 'float',
            'usage_pct' => 'float',
            'used_bytes' => 'integer',
            'quota_bytes' => 'integer',
            'suspended_login' => 'boolean',
            'suspended_incoming' => 'boolean',
            'suspended_outgoing' => 'boolean',
            'encrypted_imap_password' => 'encrypted',
            'imap_connected_at' => 'datetime',
            'is_active' => 'boolean',
            'last_quota_alert_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'last_inbox_synced_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class);
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(MailMailboxMember::class, 'mailbox_id');
    }

    public function threads(): HasMany
    {
        return $this->hasMany(MailThread::class, 'mailbox_id');
    }

    public function templates(): HasMany
    {
        return $this->hasMany(MailTemplate::class, 'mailbox_id');
    }

    public function hasInAppCredentials(): bool
    {
        $raw = $this->attributes['encrypted_imap_password'] ?? null;

        return is_string($raw) && $raw !== '';
    }

    public function isShared(): bool
    {
        return strtoupper((string) $this->mailbox_type) === 'SHARED';
    }
}
