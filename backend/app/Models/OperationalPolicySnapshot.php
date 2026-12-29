<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class OperationalPolicySnapshot extends Model
{
    protected $fillable = [
        'effective_from',
        'policy_json',
        'wing_policies_json',
        'penalty_rules_json',
        'task_types_json',
        'created_by_user_id',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'policy_json' => 'array',
            'wing_policies_json' => 'array',
            'penalty_rules_json' => 'array',
            'task_types_json' => 'array',
        ];
    }

    protected static function booted(): void
    {
        $clear = static function (): void {
            OperationalPolicy::clearSnapshotMemo();
        };
        static::saved($clear);
        static::deleted($clear);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
