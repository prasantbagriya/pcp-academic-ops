<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ImportRun extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'source_filename',
        'target_date',
        'campus_code',
        'imported_by_user_id',
        'faculty_sheets_count',
        'tasks_imported_count',
        'clashes_detected_count',
        'anomalies',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'target_date' => 'date',
            'faculty_sheets_count' => 'integer',
            'tasks_imported_count' => 'integer',
            'clashes_detected_count' => 'integer',
            'anomalies' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function importer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by_user_id');
    }
}
