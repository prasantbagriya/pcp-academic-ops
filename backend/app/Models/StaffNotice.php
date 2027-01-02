<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UserRole;
use App\Support\NoticeHtmlSanitizer;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class StaffNotice extends Model
{
    protected $fillable = [
        'recipient_user_id',
        'recipient_role',
        'campus_id',
        'building_id',
        'issued_by_user_id',
        'template_id',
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
        'acknowledged_at',
        'reply_status',
        'recipient_reply_text',
        'recipient_replied_at',
        'ah_reviewed_by_user_id',
        'ah_review_note',
        'ah_reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'recipient_user_id' => 'integer',
            'campus_id' => 'integer',
            'building_id' => 'integer',
            'issued_by_user_id' => 'integer',
            'template_id' => 'integer',
            'notice_date' => 'date',
            'week_start_date' => 'date',
            'reply_due_date' => 'date',
            'structured_table_json' => 'array',
            'acknowledged_at' => 'datetime',
            'recipient_replied_at' => 'datetime',
            'ah_reviewed_at' => 'datetime',
        ];
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_user_id');
    }

    public function ahReviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ah_reviewed_by_user_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(NoticeTemplate::class, 'template_id');
    }

    public function effectiveCampus(): ?Campus
    {
        return $this->campus ?? $this->building?->campus ?? $this->recipient?->campus;
    }

    public function roleLabel(): string
    {
        $enum = UserRole::tryFrom((string) $this->recipient_role);

        return $enum?->label() ?? (string) $this->recipient_role;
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
            'ACKNOWLEDGED' => ['APPROVED_ACKNOWLEDGED', 'Approved (Acknowledged by Staff)'],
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
     * @return array<string, mixed>
     */
    public function serializeForApi(?string $todayIst = null): array
    {
        $timeline = $this->timelineSummary($todayIst);
        $wing = $this->effectiveCampus();
        $wingProfile = $wing?->effectiveNoticeProfile();
        $ahName = trim((string) ($this->ah_contact_name ?: ($wingProfile['academic_head_name'] ?? '')));
        $ahPhone = trim((string) ($this->ah_contact_phone ?: ($wingProfile['academic_head_phone'] ?? '')));

        return [
            'id' => $this->id,
            'notice_scope' => 'STAFF',
            'recipient_user_id' => $this->recipient_user_id,
            'recipient_role' => $this->recipient_role,
            'recipient_role_label' => $this->roleLabel(),
            'campus_id' => $this->campus_id ?? $wing?->id,
            'building_id' => $this->building_id,
            'template_id' => $this->template_id,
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
            'acknowledged_at' => $this->acknowledged_at?->toIso8601String(),
            'reply_status' => $timeline['reply_status'],
            'recipient_reply_text' => $this->recipient_reply_text,
            'recipient_replied_at' => $this->recipient_replied_at?->toIso8601String(),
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
            'created_at' => $this->created_at?->toIso8601String(),
            'campus' => $wing ? [
                'id' => $wing->id,
                'code' => $wing->code,
                'name' => $wing->name,
                'wing_address' => $wingProfile['wing_address'] ?? null,
            ] : null,
            'building' => $this->relationLoaded('building') && $this->building ? [
                'id' => $this->building->id,
                'code' => $this->building->code,
                'name' => $this->building->name,
            ] : null,
            'recipient' => $this->relationLoaded('recipient') && $this->recipient ? [
                'id' => $this->recipient->id,
                'name' => $this->recipient->name,
                'role' => $this->recipient->role?->value ?? (string) $this->recipient_role,
                'role_label' => $this->recipient->role?->label() ?? $this->roleLabel(),
                'assigned_floor' => $this->recipient->assigned_floor,
                'phone' => $this->recipient->phone,
                'email' => $this->recipient->email,
            ] : null,
            'template' => $this->relationLoaded('template') && $this->template ? [
                'id' => $this->template->id,
                'name' => $this->template->name,
                'slug' => $this->template->slug,
                'target_role' => $this->template->target_role ?? 'TEACHER',
            ] : null,
        ];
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

    public function scopeActiveForProfileAndReports(Builder $query): Builder
    {
        return $query->where(static function (Builder $sub): void {
            $sub->whereNull('reply_status')
                ->orWhereNotIn('reply_status', ['NOTICE_REJECTED', 'OBJECTION_APPROVED']);
        });
    }

    public function scopeVisibleInWing(Builder $query, ?int $wingCampusId): Builder
    {
        if ($wingCampusId === null) {
            return $query;
        }

        return $this->scopeVisibleInWings($query, [$wingCampusId]);
    }

    /**
     * @param  list<int>|null  $wingCampusIds
     */
    public function scopeVisibleInWings(Builder $query, ?array $wingCampusIds): Builder
    {
        if ($wingCampusIds === null) {
            return $query;
        }
        $ids = array_values(array_unique(array_map('intval', $wingCampusIds)));
        if ($ids === []) {
            $ids = [-1];
        }

        return $query->where(static function (Builder $sub) use ($ids): void {
            $sub->whereIn('campus_id', $ids)
                ->orWhere(static function (Builder $fallback) use ($ids): void {
                    $fallback->whereNull('campus_id')
                        ->whereHas('recipient', static function (Builder $uq) use ($ids): void {
                            $uq->whereIn('campus_id', $ids);
                        });
                });
        });
    }
}
