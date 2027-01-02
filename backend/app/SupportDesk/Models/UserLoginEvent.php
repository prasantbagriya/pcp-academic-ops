<?php

declare(strict_types=1);

namespace App\SupportDesk\Models;

use App\Models\Campus;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class UserLoginEvent extends Model
{
    protected $fillable = [
        'user_id',
        'campus_id',
        'user_role',
        'auth_mode',
        'device_type',
        'device_label',
        'ip_address',
        'user_agent',
        'login_date_ist',
        'logged_in_at',
    ];

    protected function casts(): array
    {
        return [
            'login_date_ist' => 'date',
            'logged_in_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }
}
