<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class DspPlan extends Model
{
    protected $fillable = [
        'campus_id',
        'batch_id',
        'batch_display',
        'subject',
        'title',
        'start_date',
        'total_lectures',
        'total_planned_days',
        'status',
        'uploaded_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'total_lectures' => 'integer',
            'total_planned_days' => 'integer',
        ];
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }

    public function lectures(): HasMany
    {
        return $this->hasMany(DspLecture::class)->orderBy('lecture_no');
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }
}
