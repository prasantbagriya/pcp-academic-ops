<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class QuestionPaperTask extends Model
{
    protected $fillable = [
        'campus_id',
        'faculty_id',
        'assigned_by_user_id',
        'title',
        'exam_type',
        'batch_label',
        'subject',
        'question_count',
        'instructions',
        'due_at',
        'status',
        'submitted_at',
        'submission_note',
        'submission_link',
        'late_by_minutes',
        'correction_count',
        'correction_note',
        'correction_logged_at',
        'verified_at',
        'verified_by_user_id',
        'delay_penalty_entry_id',
        'correction_penalty_entry_id',
        'linked_notice_id',
        'overdue_flagged_at',
    ];

    protected function casts(): array
    {
        return [
            'question_count' => 'integer',
            'due_at' => 'datetime',
            'submitted_at' => 'datetime',
            'late_by_minutes' => 'integer',
            'correction_count' => 'integer',
            'correction_logged_at' => 'datetime',
            'verified_at' => 'datetime',
            'overdue_flagged_at' => 'datetime',
        ];
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class);
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by_user_id');
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by_user_id');
    }

    public function delayPenaltyEntry(): BelongsTo
    {
        return $this->belongsTo(FacultyPenaltyEntry::class, 'delay_penalty_entry_id');
    }

    public function correctionPenaltyEntry(): BelongsTo
    {
        return $this->belongsTo(FacultyPenaltyEntry::class, 'correction_penalty_entry_id');
    }

    public function linkedNotice(): BelongsTo
    {
        return $this->belongsTo(TeacherNotice::class, 'linked_notice_id');
    }
}
