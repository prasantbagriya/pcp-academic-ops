<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class NoticeTemplate extends Model
{
    public const TARGET_ROLES = [
        'TEACHER',
        'FLOOR_INCHARGE',
        'BUILDING_INCHARGE',
        'SCHEDULER',
        'QA_MANAGER',
    ];

    public const STAFF_TARGET_ROLES = [
        'FLOOR_INCHARGE',
        'BUILDING_INCHARGE',
        'SCHEDULER',
        'QA_MANAGER',
    ];

    protected $fillable = [
        'campus_id',
        'target_role',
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

    public function scopeForTargetRole(Builder $query, ?string $targetRole): Builder
    {
        $role = strtoupper(trim((string) $targetRole));
        if ($role === '' || $role === 'ALL') {
            return $query;
        }

        return $query->where('target_role', $role);
    }
}
