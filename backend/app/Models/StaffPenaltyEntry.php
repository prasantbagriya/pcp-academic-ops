<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class StaffPenaltyEntry extends Model
{
    protected $fillable = [
        'recipient_user_id',
        'recipient_role',
        'campus_id',
        'building_id',
        'staff_penalty_rule_id',
        'staff_notice_id',
        'rule_code',
        'rule_name',
        'entry_date',
        'billing_month',
        'quantity',
        'points',
        'total_points',
        'source',
        'status',
        'reason',
        'recorded_by_user_id',
        'approved_by_user_id',
        'approved_at',
        'approval_note',
        'waived_by_user_id',
        'waived_at',
        'waived_reason',
    ];

    protected function casts(): array
    {
        return [
            'recipient_user_id' => 'integer',
            'campus_id' => 'integer',
            'building_id' => 'integer',
            'staff_penalty_rule_id' => 'integer',
            'staff_notice_id' => 'integer',
            'entry_date' => 'date',
            'quantity' => 'integer',
            'points' => 'integer',
            'total_points' => 'integer',
            'approved_at' => 'datetime',
            'waived_at' => 'datetime',
        ];
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(StaffPenaltyRule::class, 'staff_penalty_rule_id');
    }

    public function staffNotice(): BelongsTo
    {
        return $this->belongsTo(StaffNotice::class, 'staff_notice_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function waivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'waived_by_user_id');
    }
}
