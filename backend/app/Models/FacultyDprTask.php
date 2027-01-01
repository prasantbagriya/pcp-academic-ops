<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PublicationStage;
use App\Enums\ScheduleStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Schema;

final class FacultyDprTask extends Model
{
    protected $fillable = [
        'ocs_slot_id',
        'schedule_date',
        'faculty_id',
        'substitute_faculty_id',
        'campus_id',
        'credit_campus_id',
        'building_id',
        'room_id',
        'batch_id',
        'batch_display',
        'short_class_label',
        'subject',
        'topic_name',
        'planned_dsp_lecture_id',
        'task_type',
        'is_self_study',
        'start_time',
        'end_time',
        'duration_minutes',
        'day_rule',
        'status',
        'published_at',
        'publication_stage',
        'last_published_changed_at',
        'source',
        'raw_task_label',
        'has_fac_clash',
        'has_room_clash',
        'has_batch_clash',
        'has_mid_lecture_shift',
        'active_shift_event_id',
        'clash_details',
        'waiting_arrived_at',
        'waiting_reason',
        'waiting_marked_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'schedule_date' => 'date',
            'task_type' => 'string',
            'duration_minutes' => 'integer',
            'planned_dsp_lecture_id' => 'integer',
            'status' => ScheduleStatus::class,
            'published_at' => 'datetime',
            'last_published_changed_at' => 'datetime',
            'is_self_study' => 'boolean',
            'publication_stage' => PublicationStage::class,
            'has_fac_clash' => 'boolean',
            'has_room_clash' => 'boolean',
            'has_batch_clash' => 'boolean',
            'has_mid_lecture_shift' => 'boolean',
            'active_shift_event_id' => 'integer',
            'clash_details' => 'array',
        ];
    }

    public function substituteFaculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class, 'substitute_faculty_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }

    public function ocsSlot(): BelongsTo
    {
        return $this->belongsTo(OcsSlot::class);
    }

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class);
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function creditCampus(): BelongsTo
    {
        return $this->belongsTo(Campus::class, 'credit_campus_id');
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function monitoringLog(): HasOne
    {
        return $this->hasOne(MonitoringLog::class, 'dpr_task_id');
    }

    public function missedEscalation(): HasOne
    {
        return $this->hasOne(FloorMissedEscalation::class, 'dpr_task_id');
    }

    public function eodTeachingLog(): HasOne
    {
        return $this->hasOne(EodTeachingLog::class, 'dpr_task_id');
    }

    public function objections(): HasMany
    {
        return $this->hasMany(PunctualityObjection::class, 'dpr_task_id')->orderByDesc('id');
    }

    public function dspSessions(): HasMany
    {
        return $this->hasMany(DspLectureSession::class, 'dpr_task_id');
    }

    public function segments(): HasMany
    {
        return $this->hasMany(FacultyDprTaskSegment::class, 'dpr_task_id')->orderBy('segment_order');
    }

    public function activeSegments(): HasMany
    {
        return $this->hasMany(FacultyDprTaskSegment::class, 'dpr_task_id')
            ->where('is_active', true)
            ->orderBy('segment_order');
    }

    public function activeShiftEvent(): BelongsTo
    {
        return $this->belongsTo(SlotShiftEvent::class, 'active_shift_event_id');
    }

    public function shiftEvents(): HasMany
    {
        return $this->hasMany(SlotShiftEvent::class, 'primary_dpr_task_id')->orderByDesc('id');
    }

    public function segmentEodSubmissions(): HasMany
    {
        return $this->hasMany(SegmentEodSubmission::class, 'dpr_task_id');
    }

    public function startAtIst(): ?Carbon
    {
        if ($this->schedule_date === null || empty($this->start_time)) {
            return null;
        }

        $dateStr = $this->schedule_date instanceof \DateTimeInterface
            ? $this->schedule_date->format('Y-m-d')
            : substr((string) $this->schedule_date, 0, 10);
        $timeStr = substr((string) $this->start_time, 0, 5);

        if (! Carbon::canBeCreatedFromFormat($dateStr.' '.$timeStr, 'Y-m-d H:i')) {
            return null;
        }

        return Carbon::createFromFormat('Y-m-d H:i', $dateStr.' '.$timeStr, 'Asia/Kolkata');
    }

    public function hasStartedInIst(?Carbon $nowIst = null): bool
    {
        $start = $this->startAtIst();
        if ($start === null) {
            return false;
        }

        $now = ($nowIst ?? now('Asia/Kolkata'))->copy()->setTimezone('Asia/Kolkata');

        return $now->greaterThanOrEqualTo($start);
    }

    /**
     * Returns true when the task is referenced by monitoring, EOD, resolution, syllabus session, or shift logs.
     */
    public function hasHistoricalRecords(): bool
    {
        return $this->monitoringLog()->exists()
            || $this->eodTeachingLog()->exists()
            || $this->objections()->exists()
            || (Schema::hasTable('dsp_lecture_sessions') && $this->dspSessions()->exists())
            || (bool) ($this->has_mid_lecture_shift ?? false)
            || (Schema::hasTable('slot_shift_events') && $this->shiftEvents()->exists())
            || (Schema::hasTable('faculty_dpr_task_segments') && $this->segments()->exists())
            || (Schema::hasTable('segment_eod_submissions') && $this->segmentEodSubmissions()->exists());
    }

    protected function taskType(): Attribute
    {
        return Attribute::make(
            get: static fn (mixed $value): string => TaskTypeOption::normalizeCode(is_string($value) ? $value : null),
            set: static fn (mixed $value): string => TaskTypeOption::normalizeCode($value),
        );
    }
}
