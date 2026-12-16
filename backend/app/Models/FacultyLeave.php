<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class FacultyLeave extends Model
{
    protected $fillable = [
        'user_id',
        'faculty_id',
        'leave_date',
        'leave_type',
        'leave_scope',
        'start_time',
        'end_time',
        'leave_group_uuid',
        'role_snapshot',
        'status',
        'source',
        'reason',
        'decision_note',
        'replacement_user_id',
        'approved_by_user_id',
        'requested_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'leave_date' => 'date',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class);
    }

    public function replacementUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'replacement_user_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    /**
     * Effective half-open [start, end) window in HH:MM:SS for this leave entry.
     *
     * @return array{0: string, 1: string}
     */
    public function effectiveTimeBounds(): array
    {
        $scope = strtoupper(trim((string) ($this->leave_scope ?: 'FULL_DAY')));
        if ($scope === 'FULL_DAY') {
            return ['00:00:00', '23:59:59'];
        }
        if ($scope === 'HALF_FIRST') {
            return [$this->normalizeHis($this->start_time, '00:00:00'), $this->normalizeHis($this->end_time, '13:00:00')];
        }
        if ($scope === 'HALF_SECOND') {
            return [$this->normalizeHis($this->start_time, '13:00:00'), $this->normalizeHis($this->end_time, '23:59:59')];
        }

        return [$this->normalizeHis($this->start_time, '00:00:00'), $this->normalizeHis($this->end_time, '23:59:59')];
    }

    public function overlapsTimeWindow(?string $slotStart, ?string $slotEnd): bool
    {
        $scope = strtoupper(trim((string) ($this->leave_scope ?: 'FULL_DAY')));
        if ($scope === 'FULL_DAY' || $slotStart === null || $slotEnd === null || trim($slotStart) === '' || trim($slotEnd) === '') {
            return true;
        }

        [$leaveStart, $leaveEnd] = $this->effectiveTimeBounds();
        $s = $this->normalizeHis($slotStart, '00:00:00');
        $e = $this->normalizeHis($slotEnd, '23:59:59');

        return $s < $leaveEnd && $e > $leaveStart;
    }

    public function dayWeight(): float
    {
        $scope = strtoupper(trim((string) ($this->leave_scope ?: 'FULL_DAY')));
        $type = strtoupper(trim((string) ($this->leave_type ?: 'CL')));
        if ($type === 'HALF_CL' || $scope === 'HALF_FIRST' || $scope === 'HALF_SECOND') {
            return 0.5;
        }
        if ($scope === 'CUSTOM_WINDOW') {
            [$ls, $le] = $this->effectiveTimeBounds();
            $mins = max(0, (int) ((strtotime("1970-01-01 {$le} UTC") - strtotime("1970-01-01 {$ls} UTC")) / 60));

            return $mins > 0 && $mins <= 300 ? 0.5 : 1.0;
        }

        return 1.0;
    }

    public function scopeLabel(): string
    {
        $scope = strtoupper(trim((string) ($this->leave_scope ?: 'FULL_DAY')));
        if ($scope === 'HALF_FIRST') {
            return 'Half Day (Morning)';
        }
        if ($scope === 'HALF_SECOND') {
            return 'Half Day (Afternoon)';
        }
        if ($scope === 'CUSTOM_WINDOW') {
            [$ls, $le] = $this->effectiveTimeBounds();

            return substr($ls, 0, 5).'–'.substr($le, 0, 5);
        }

        return $this->leave_type === 'HALF_CL' ? 'Half Day' : 'Full Day';
    }

    private function normalizeHis(?string $raw, string $fallback): string
    {
        $clean = trim((string) $raw);
        if ($clean === '') {
            return $fallback;
        }

        return strlen($clean) === 5 ? $clean.':00' : substr($clean, 0, 8);
    }
}
