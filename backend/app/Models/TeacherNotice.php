<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UserRole;
use App\Support\NoticeHtmlSanitizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class TeacherNotice extends Model
{
    protected $fillable = [
        'faculty_id',
        'issued_by_user_id',
        'related_objection_id',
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
        'email_status',
        'email_error',
        'push_status',
        'include_daily_report_pdf',
        'acknowledged_at',
    ];

    protected function casts(): array
    {
        return [
            'notice_date' => 'date',
            'week_start_date' => 'date',
            'reply_due_date' => 'date',
            'structured_table_json' => 'array',
            'include_daily_report_pdf' => 'boolean',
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

    public function template(): BelongsTo
    {
        return $this->belongsTo(NoticeTemplate::class, 'template_id');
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
