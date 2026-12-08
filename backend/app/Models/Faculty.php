<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Faculty extends Model
{
    protected $table = 'faculty';

    protected $fillable = [
        'user_id',
        'emp_code',
        'faculty_code',
        'name',
        'subject',
        'phone',
        'email',
        'home_campus_id',
        'designation',
        'default_shift_start',
        'default_shift_end',
        'min_daily_duty_minutes',
        'monitoring_enabled',
        'include_in_low_duty_audit',
        'is_hod_excluded',
        'legacy_name_variants',
    ];

    protected function casts(): array
    {
        return [
            'min_daily_duty_minutes' => 'integer',
            'monitoring_enabled' => 'boolean',
            'include_in_low_duty_audit' => 'boolean',
            'is_hod_excluded' => 'boolean',
            'legacy_name_variants' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function homeCampus(): BelongsTo
    {
        return $this->belongsTo(Campus::class, 'home_campus_id');
    }

    public function campusAssignments(): HasMany
    {
        return $this->hasMany(FacultyCampusAssignment::class);
    }

    public function ocsSlots(): HasMany
    {
        return $this->hasMany(OcsSlot::class);
    }

    public function dprTasks(): HasMany
    {
        return $this->hasMany(FacultyDprTask::class)->orderBy('start_time');
    }

    public function objections(): HasMany
    {
        return $this->hasMany(PunctualityObjection::class)->orderByDesc('id');
    }

    public function notices(): HasMany
    {
        return $this->hasMany(TeacherNotice::class)->orderByDesc('id');
    }
}
