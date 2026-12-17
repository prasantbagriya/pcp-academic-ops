<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class NoticeTemplate extends Model
{
    protected $fillable = [
        'campus_id',
        'slug',
        'name',
        'category',
        'custom_type_label',
        'severity',
        'penalty_rule_id',
        'apply_fault_points',
        'default_fault_quantity',
        'reference_prefix',
        'default_subject',
        'default_salutation',
        'body_html',
        'structured_table_json',
        'default_action_note',
        'default_cc',
        'default_signatory',
        'default_designation',
        'default_contact_line',
        'is_system',
        'is_active',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'penalty_rule_id' => 'integer',
            'apply_fault_points' => 'boolean',
            'default_fault_quantity' => 'integer',
            'structured_table_json' => 'array',
            'is_system' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function penaltyRule(): BelongsTo
    {
        return $this->belongsTo(PenaltyRule::class, 'penalty_rule_id');
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function scopeVisibleToWing(Builder $query, ?int $wingCampusId): Builder
    {
        return $query
            ->where('is_active', true)
            ->when($wingCampusId !== null, static function (Builder $q) use ($wingCampusId): void {
                $q->where(static function (Builder $sub) use ($wingCampusId): void {
                    $sub->whereNull('campus_id')->orWhere('campus_id', $wingCampusId);
                });
            });
    }
}
