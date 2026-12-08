<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class OfficeComplianceScore extends Model
{
    protected $fillable = [
        'faculty_id',
        'score_date',
        'evaluator_user_id',
        'dpr_filed',
        'paper_due_date_met',
        'corrections_count',
        'dc_taken',
        'uniform_ok',
        'no_mobile_in_class',
        'punctuality_ok',
        'schedule_adherence_ok',
        'credit_points',
        'remarks',
    ];

    protected function casts(): array
    {
        return [
            'score_date' => 'date',
            'dpr_filed' => 'boolean',
            'paper_due_date_met' => 'boolean',
            'corrections_count' => 'integer',
            'dc_taken' => 'boolean',
            'uniform_ok' => 'boolean',
            'no_mobile_in_class' => 'boolean',
            'punctuality_ok' => 'boolean',
            'schedule_adherence_ok' => 'boolean',
            'credit_points' => 'integer',
        ];
    }

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class);
    }

    public function evaluator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'evaluator_user_id');
    }
}
