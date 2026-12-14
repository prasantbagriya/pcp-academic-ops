<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class TeacherNotice extends Model
{
    protected $fillable = [
        'faculty_id',
        'issued_by_user_id',
        'related_objection_id',
        'notice_date',
        'week_start_date',
        'category',
        'severity',
        'title',
        'message',
        'email_status',
        'email_error',
        'push_status',
        'acknowledged_at',
    ];

    protected function casts(): array
    {
        return [
            'notice_date' => 'date',
            'week_start_date' => 'date',
            'acknowledged_at' => 'datetime',
        ];
    }

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class);
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_user_id');
    }

    public function objection(): BelongsTo
    {
        return $this->belongsTo(PunctualityObjection::class, 'related_objection_id');
    }

    /**
     * Scope notices to a single wing without attributing Super Admin / Global notices to the admin's profile campus_id.
     */
    public function scopeVisibleInWing(Builder $query, int $wingCampusId): Builder
    {
        return $query->where(function (Builder $sub) use ($wingCampusId): void {
            $sub->whereHas('issuer', static function (Builder $iq) use ($wingCampusId): void {
                $iq->where('campus_id', $wingCampusId)
                    ->where('is_super_admin', false)
                    ->where('role', '!=', UserRole::ADMIN_HEAD->value);
            })->orWhere(function (Builder $hq) use ($wingCampusId): void {
                $hq->whereDoesntHave('issuer', static function (Builder $iq): void {
                    $iq->whereNotNull('campus_id')
                        ->where('is_super_admin', false)
                        ->where('role', '!=', UserRole::ADMIN_HEAD->value);
                })->whereHas('faculty', static fn (Builder $fq) => $fq->where('home_campus_id', $wingCampusId));
            });
        });
    }
}
