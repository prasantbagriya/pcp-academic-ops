<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

final class UserPasskey extends Model
{
    protected $fillable = [
        'user_id',
        'credential_id',
        'credential_id_hash',
        'public_key_pem',
        'cose_algorithm',
        'sign_count',
        'aaguid',
        'transports',
        'device_name',
        'user_agent',
        'is_active',
        'last_used_at',
        'revoked_at',
        'revoked_reason',
    ];

    protected $hidden = [
        'public_key_pem',
        'credential_id_hash',
    ];

    protected function casts(): array
    {
        return [
            'cose_algorithm' => 'integer',
            'sign_count' => 'integer',
            'transports' => 'array',
            'is_active' => 'boolean',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Soft-revoke all active passkeys for a user (preserves audit history; zero hard deletes).
     */
    public static function revokeAllForUser(int $userId, string $reason): int
    {
        if (! Schema::hasTable('user_passkeys')) {
            return 0;
        }

        return self::query()
            ->where('user_id', $userId)
            ->where('is_active', true)
            ->update([
                'is_active' => false,
                'revoked_at' => now(),
                'revoked_reason' => substr($reason, 0, 160),
                'updated_at' => now(),
            ]);
    }
}
