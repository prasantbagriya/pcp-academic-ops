<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class FacultyPenaltyMonthlyLedger extends Model
{
    protected $fillable = [
        'faculty_id',
        'billing_month',
        'opening_carry_forward_points',
        'month_fault_points',
        'gross_points',
        'points_per_half_cl',
        'cl_deduction_enabled',
        'cl_step',
        'carry_forward_enabled',
        'half_cl_units',
        'cl_deducted',
        'closing_carry_forward_points',
        'cc_accounts',
        'ca_status',
        'sent_to_ca_at',
        'sent_to_ca_by_user_id',
        'ca_reviewed_by_user_id',
        'ca_reviewed_at',
        'ca_remarks',
        'custom_ah_note',
        'notice_sent_at',
        'generated_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'opening_carry_forward_points' => 'integer',
            'month_fault_points' => 'integer',
            'gross_points' => 'integer',
            'points_per_half_cl' => 'integer',
            'cl_deduction_enabled' => 'boolean',
            'cl_step' => 'float',
            'carry_forward_enabled' => 'boolean',
            'half_cl_units' => 'integer',
            'cl_deducted' => 'float',
            'closing_carry_forward_points' => 'integer',
            'cc_accounts' => 'boolean',
            'sent_to_ca_at' => 'datetime',
            'ca_reviewed_at' => 'datetime',
            'notice_sent_at' => 'datetime',
        ];
    }

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class);
    }

    public function generatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by_user_id');
    }

    public function sentToCaBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_to_ca_by_user_id');
    }

    public function caReviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ca_reviewed_by_user_id');
    }
}
