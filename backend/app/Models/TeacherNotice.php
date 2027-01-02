<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UserRole;
use App\Support\NoticeHtmlSanitizer;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class TeacherNotice extends Model
{
    protected $fillable = [
        'faculty_id',
        'campus_id',
        'issued_by_user_id',
        'related_objection_id',
        'template_id',
        'penalty_rule_id',
        'fault_rule_code',
        'fault_rule_name',
        'fault_points_per_unit',
        'fault_quantity',
        'fault_total_points',
        'notice_date',
        'week_start_date',
        'reference_no',
        'category',
        'custom_type_label',
        'severity',
        'title',
        'salutation',
        'message',
        'body_html',
        'structured_table_json',
        'action_required',
        'reply_due_date',
        'cc_line',
        'signatory_line',
        'signatory_designation',
        'contact_line',
        'ah_contact_name',
        'ah_contact_phone',
        'email_status',
        'email_error',
        'push_status',
        'include_daily_report_pdf',
        'acknowledged_at',
        'reply_status',
        'teacher_reply_text',
        'teacher_replied_at',
        'ah_reviewed_by_user_id',
        'ah_review_note',
        'ah_reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'campus_id' => 'integer',
            'penalty_rule_id' => 'integer',
            'fault_points_per_unit' => 'integer',
            'fault_quantity' => 'integer',
            'fault_total_points' => 'integer',
            'notice_date' => 'date',
            'week_start_date' => 'date',
            'reply_due_date' => 'date',
            'structured_table_json' => 'array',
            'include_daily_report_pdf' => 'boolean',
            'acknowledged_at' => 'datetime',
            'teacher_replied_at' => 'datetime',
            'ah_reviewed_at' => 'datetime',
        ];
    }

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class);
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_user_id');
    }

    public function ahReviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ah_reviewed_by_user_id');
    }

    public function effectiveCampus(): ?Campus
    {
        return $this->campus ?? $this->faculty?->homeCampus;
    }

    public function effectiveReplyDeadline(): string
    {
        if ($this->reply_due_date !== null) {
            return $this->reply_due_date->toDateString();
        }
        if ($this->notice_date !== null) {
            return $this->notice_date->copy()->addDays(2)->toDateString();
        }

        return now('Asia/Kolkata')->addDays(2)->toDateString();
    }

    /**
     * Resolve official reply timeline and final confirmation / objection state.
     *
     * @return array{
     *   effective_reply_deadline: string,
     *   effective_reply_deadline_slash: string,
     *   is_reply_window_open: bool,
     *   is_deadline_expired: bool,
     *   reply_status: string,
     *   final_validity_status: string,
     *   final_validity_label: string
     * }
     */
    public function timelineSummary(?string $todayIst = null): array
    {
        $today = $todayIst ?: now('Asia/Kolkata')->toDateString();
        $deadline = $this->effectiveReplyDeadline();
        $deadlineSlash = Carbon::canBeCreatedFromFormat($deadline, 'Y-m-d')
            ? Carbon::createFromFormat('Y-m-d', $deadline, 'Asia/Kolkata')->format('d/m/Y')
            : $deadline;

        $status = strtoupper(trim((string) ($this->reply_status ?: 'NONE')));
        if ($status === 'NONE' && $this->acknowledged_at !== null) {
            $status = 'ACKNOWLEDGED';
        }

        $isExpired = $today > $deadline;
        $isWindowOpen = $status === 'NONE' && ! $isExpired;

        [$validityStatus, $validityLabel] = match ($status) {
            'NOTICE_REJECTED', 'OBJECTION_APPROVED' => ['REJECTED_REMOVED', 'Rejected & Removed by Academic Head'],
            'NOTICE_APPROVED', 'OBJECTION_REJECTED' => ['APPROVED_BY_AH', 'Approved by Academic Head (Valid)'],
            'OBJECTION_PENDING' => ['OBJECTION_PENDING', 'Objection Raised (Pending AH Decision)'],
            'ACKNOWLEDGED' => ['APPROVED_ACKNOWLEDGED', 'Approved (Acknowledged by Teacher)'],
            default => $isExpired
                ? ['APPROVED_NO_OBJECTION', 'Approved (No Objection Within Timeline)']
                : ['OPEN_FOR_REPLY', "Open for Reply / Objection (Due {$deadlineSlash})"],
        };

        return [
            'effective_reply_deadline' => $deadline,
            'effective_reply_deadline_slash' => $deadlineSlash,
            'is_reply_window_open' => $isWindowOpen,
            'is_deadline_expired' => $isExpired,
            'reply_status' => $status,
            'final_validity_status' => $validityStatus,
            'final_validity_label' => $validityLabel,
        ];
    }

    /**
     * Unified serialization for Admin Notices Console, Teacher Portal, Profile, and Reply/Review endpoints.
     *
     * @return array<string, mixed>
     */
    public function serializeForApi(?string $todayIst = null): array
    {
        $timeline = $this->timelineSummary($todayIst);
        $wing = $this->effectiveCampus();
        $wingProfile = $wing?->effectiveNoticeProfile();
        $ahName = trim((string) ($this->ah_contact_name ?: ($wingProfile['academic_head_name'] ?? '')));
        $ahPhone = trim((string) ($this->ah_contact_phone ?: ($wingProfile['academic_head_phone'] ?? '')));

        $linkedEntry = null;
        if ($this->relationLoaded('penaltyEntries')) {
            $linkedEntry = $this->penaltyEntries->sortByDesc('id')->first();
        }

        return [
            'id' => $this->id,
            'faculty_id' => $this->faculty_id,
            'campus_id' => $this->campus_id ?? $wing?->id,
            'template_id' => $this->template_id,
            'penalty_rule_id' => $this->penalty_rule_id,
            'fault_rule_code' => $this->fault_rule_code,
            'fault_rule_name' => $this->fault_rule_name,
            'fault_points_per_unit' => (int) ($this->fault_points_per_unit ?? 0),
            'fault_quantity' => max(1, (int) ($this->fault_quantity ?? 1)),
            'fault_total_points' => (int) ($this->fault_total_points ?? 0),
            'linked_fault_entry_id' => $linkedEntry?->id,
            'linked_fault_status' => $linkedEntry?->status,
            'notice_date' => $this->notice_date?->toDateString() ?? now('Asia/Kolkata')->toDateString(),
            'week_start_date' => $this->week_start_date?->toDateString() ?? now('Asia/Kolkata')->toDateString(),
            'reference_no' => $this->reference_no,
            'category' => $this->category,
            'custom_type_label' => $this->custom_type_label,
            'severity' => $this->severity,
            'title' => $this->title,
            'salutation' => $this->salutation,
            'message' => $this->message,
            'body_html' => $this->effectiveBodyHtml(),
            'structured_table_json' => $this->structured_table_json,
            'action_required' => $this->action_required,
            'reply_due_date' => $this->reply_due_date?->toDateString() ?? $timeline['effective_reply_deadline'],
            'cc_line' => $this->cc_line,
            'signatory_line' => $this->signatory_line,
            'signatory_designation' => $this->signatory_designation,
            'contact_line' => $this->contact_line,
            'ah_contact_name' => $ahName !== '' ? $ahName : null,
            'ah_contact_phone' => $ahPhone !== '' ? $ahPhone : null,
            'email_status' => $this->email_status,
            'push_status' => $this->push_status,
            'include_daily_report_pdf' => (bool) $this->include_daily_report_pdf,
            'acknowledged_at' => $this->acknowledged_at?->toIso8601String(),
            'reply_status' => $timeline['reply_status'],
            'teacher_reply_text' => $this->teacher_reply_text,
            'teacher_replied_at' => $this->teacher_replied_at?->toIso8601String(),
            'ah_review_note' => $this->ah_review_note,
            'ah_reviewed_at' => $this->ah_reviewed_at?->toIso8601String(),
            'ah_reviewer_name' => $this->ahReviewer?->name,
            'effective_reply_deadline' => $timeline['effective_reply_deadline'],
            'effective_reply_deadline_slash' => $timeline['effective_reply_deadline_slash'],
            'is_reply_window_open' => $timeline['is_reply_window_open'],
            'is_deadline_expired' => $timeline['is_deadline_expired'],
            'final_validity_status' => $timeline['final_validity_status'],
            'final_validity_label' => $timeline['final_validity_label'],
            'issuer_name' => $this->issuer?->name ?? 'Academic Head',
            'related_objection_id' => $this->related_objection_id,
            'created_at' => $this->created_at?->toIso8601String(),
            'campus' => $wing ? [
                'id' => $wing->id,
                'code' => $wing->code,
                'name' => $wing->name,
                'wing_address' => $wingProfile['wing_address'] ?? null,
            ] : null,
            'faculty' => $this->relationLoaded('faculty') && $this->faculty ? [
                'id' => $this->faculty->id,
                'faculty_code' => $this->faculty->faculty_code,
                'name' => $this->faculty->name,
                'department' => $this->faculty->department,
                'subject' => $this->faculty->subject,
                'home_campus' => $this->faculty->homeCampus ? [
                    'id' => $this->faculty->homeCampus->id,
                    'code' => $this->faculty->homeCampus->code,
                    'name' => $this->faculty->homeCampus->name,
                ] : null,
            ] : null,
            'template' => $this->relationLoaded('template') && $this->template ? [
                'id' => $this->template->id,
                'name' => $this->template->name,
                'slug' => $this->template->slug,
            ] : null,
        ];
    }

    public function objection(): BelongsTo
    {
        return $this->belongsTo(PunctualityObjection::class, 'related_objection_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(NoticeTemplate::class, 'template_id');
    }

    public function penaltyRule(): BelongsTo
    {
        return $this->belongsTo(PenaltyRule::class, 'penalty_rule_id');
    }

    public function penaltyEntries(): HasMany
    {
        return $this->hasMany(FacultyPenaltyEntry::class, 'teacher_notice_id');
    }

    public function displayCategoryLabel(): string
    {
        $custom = trim((string) ($this->custom_type_label ?? ''));
        if ($custom !== '') {
            return $custom;
        }

        return match ($this->category) {
            'COMPLAINT' => 'Complaint',
            'COMPLIANCE_WARNING' => 'Compliance Warning',
            'RESOLUTION_UPDATE' => 'Resolution Update',
            'CL_DEDUCTION_NOTICE' => 'CL Deduction Notice',
            'CUSTOM' => 'Custom Notice',
            default => 'Official Notice',
        };
    }

    public function effectiveBodyHtml(): string
    {
        $rawHtml = trim((string) ($this->body_html ?? ''));
        if ($rawHtml !== '') {
            return NoticeHtmlSanitizer::sanitize($rawHtml);
        }

        return NoticeHtmlSanitizer::plainTextToHtml((string) ($this->message ?? ''));
    }

    /**
     * Exclude notices that were rejected/cancelled by Academic Head after teacher objection.
     */
    public function scopeActiveForProfileAndReports(Builder $query): Builder
    {
        return $query->where(static function (Builder $sub): void {
            $sub->whereNull('reply_status')
                ->orWhereNotIn('reply_status', ['NOTICE_REJECTED', 'OBJECTION_APPROVED']);
        });
    }

    /**
     * Scope notices to a single wing: prefer explicit notice campus_id, with fallback for legacy NULL-campus rows.
     */
    public function scopeVisibleInWing(Builder $query, int $wingCampusId): Builder
    {
        return $this->scopeVisibleInWings($query, [$wingCampusId]);
    }

    /**
     * Scope notices to one or more wings: prefer explicit notice campus_id, with fallback for legacy NULL-campus rows.
     *
     * @param  list<int>  $wingCampusIds
     */
    public function scopeVisibleInWings(Builder $query, array $wingCampusIds): Builder
    {
        $ids = array_values(array_unique(array_map('intval', $wingCampusIds)));
        if ($ids === []) {
            $ids = [-1];
        }

        return $query->where(function (Builder $sub) use ($ids): void {
            $sub->whereIn('campus_id', $ids)
                ->orWhere(function (Builder $legacy) use ($ids): void {
                    $legacy->whereNull('campus_id')
                        ->where(function (Builder $fallback) use ($ids): void {
                            $fallback->whereHas('issuer', static function (Builder $iq) use ($ids): void {
                                $iq->whereIn('campus_id', $ids)
                                    ->where('is_super_admin', false)
                                    ->where('role', '!=', UserRole::ADMIN_HEAD->value);
                            })->orWhere(function (Builder $hq) use ($ids): void {
                                $hq->whereDoesntHave('issuer', static function (Builder $iq): void {
                                    $iq->whereNotNull('campus_id')
                                        ->where('is_super_admin', false)
                                        ->where('role', '!=', UserRole::ADMIN_HEAD->value);
                                })->whereHas('faculty', static fn (Builder $fq) => $fq->whereIn('home_campus_id', $ids));
                            });
                        });
                });
        });
    }
}
