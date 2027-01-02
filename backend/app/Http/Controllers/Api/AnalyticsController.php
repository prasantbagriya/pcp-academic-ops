<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\ScheduleStatus;
use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\ImportRun;
use App\Models\NotificationLog;
use App\Models\SchedulePublication;
use App\Models\User;
use App\Services\CrossWingBreakAnalysisService;
use App\Services\DutyHoursCalculatorService;
use App\Services\FloorAccountabilityReportService;
use App\Services\LegacyDprExcelImporter;
use App\Services\ReportBuilderService;
use App\Services\SchedulePublicationService;
use App\Support\DateFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AnalyticsController extends Controller
{
    public function __construct(
        private readonly DutyHoursCalculatorService $dutyService,
        private readonly LegacyDprExcelImporter $importer,
        private readonly SchedulePublicationService $publicationService,
        private readonly ReportBuilderService $reportBuilder,
        private readonly FloorAccountabilityReportService $floorReportService,
    ) {}

    public function daily(Request $request): JsonResponse
    {
        $user = $request->user();
        $wingCampusIds = $user->wingRestrictedCampusIds();
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;

        if ($wingCampusIds !== null && $requestedCampusId !== null && $requestedCampusId > 0 && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin access is restricted to your assigned wing(s).',
            ], 403);
        }

        $effectiveCampusIds = ($requestedCampusId !== null && $requestedCampusId > 0)
            ? [$requestedCampusId]
            : $wingCampusIds;
        $date = trim((string) $request->query('date', now('Asia/Kolkata')->toDateString()));
        if (! \Illuminate\Support\Carbon::canBeCreatedFromFormat($date, 'Y-m-d')) {
            $date = now('Asia/Kolkata')->toDateString();
        }
        $analytics = $this->dutyService->buildDailyAnalytics($date, $effectiveCampusIds);

        $clashesQuery = FacultyDprTask::query()
            ->with([
                'faculty',
                'substituteFaculty:id,faculty_code,name',
                'campus',
                'building',
                'room',
                'monitoringLog.substituteFaculty:id,faculty_code,name',
                'monitoringLog.logger:id,name',
            ])
            ->when($effectiveCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $effectiveCampusIds))
            ->where(function ($q): void {
                $q->where('has_fac_clash', true)
                    ->orWhere('has_room_clash', true)
                    ->orWhere('has_batch_clash', true);
            })
            ->orderBy('start_time');
        $clashTasks = DateFilter::eq($clashesQuery, 'schedule_date', $date)->get();

        $peerTaskIds = [];
        $peerOcsIds = [];
        foreach ($clashTasks as $ct) {
            $details = is_array($ct->clash_details) ? $ct->clash_details : [];
            foreach (['faculty_clashes', 'room_clashes', 'batch_clashes'] as $bucket) {
                foreach (($details[$bucket] ?? []) as $item) {
                    $pid = isset($item['with_task_id']) ? (int) $item['with_task_id'] : 0;
                    if ($pid <= 0) {
                        continue;
                    }
                    if (($item['with_kind'] ?? 'dpr') === 'ocs') {
                        $peerOcsIds[$pid] = $pid;
                    } else {
                        $peerTaskIds[$pid] = $pid;
                    }
                }
            }
        }

        $peerTasks = $peerTaskIds !== []
            ? FacultyDprTask::query()
                ->with([
                    'faculty:id,faculty_code,name',
                    'substituteFaculty:id,faculty_code,name',
                    'campus:id,code',
                    'room:id,room_no',
                    'monitoringLog.substituteFaculty:id,faculty_code,name',
                    'monitoringLog.logger:id,name',
                ])
                ->whereIn('id', array_values($peerTaskIds))
                ->get()
                ->keyBy('id')
            : collect();

        $peerOcsSlots = $peerOcsIds !== []
            ? \App\Models\OcsSlot::query()
                ->with(['faculty:id,faculty_code,name', 'substituteFaculty:id,faculty_code,name', 'campus:id,code', 'room:id,room_no'])
                ->whereIn('id', array_values($peerOcsIds))
                ->get()
                ->keyBy('id')
            : collect();

        $clashes = $clashTasks
            ->map(function (FacultyDprTask $t) use ($peerTasks, $peerOcsSlots, $wingCampusIds): array {
                $details = is_array($t->clash_details) ? $t->clash_details : [];
                $sanitizedDetails = [];
                $reasons = [];
                $ownCode = $t->faculty?->faculty_code ?: 'Faculty';
                $ownLogSub = $t->monitoringLog?->substituteFaculty;
                $ownSub = $ownLogSub ?? $t->substituteFaculty;
                $ownSubFromLog = $ownLogSub !== null;
                $ownLoggedBy = $t->monitoringLog?->logger?->name;

                foreach (($details['faculty_clashes'] ?? []) as $item) {
                    $isOcsPeer = ($item['with_kind'] ?? 'dpr') === 'ocs';
                    $pid = isset($item['with_task_id']) ? (int) $item['with_task_id'] : 0;
                    $peer = $isOcsPeer ? $peerOcsSlots->get($pid) : $peerTasks->get($pid);
                    $peerLogSubId = $isOcsPeer ? null : $peer?->monitoringLog?->substitute_faculty_id;
                    $peerSubObj = $isOcsPeer
                        ? $peer?->substituteFaculty
                        : ($peer?->monitoringLog?->substituteFaculty ?? $peer?->substituteFaculty);
                    $peerSubId = (int) ($peerLogSubId ?? $peer?->substitute_faculty_id ?? 0);
                    $ov = (int) ($item['overlap_minutes'] ?? 0);
                    $ovText = $ov > 0 ? " ({$ov}m overlap)" : '';
                    $peerTime = (string) ($item['time'] ?? ($peer ? substr((string) $peer->start_time, 0, 5).'-'.substr((string) $peer->end_time, 0, 5) : ''));
                    $peerType = (string) ($item['task_type'] ?? $peer?->task_type ?? 'slot');
                    $isCrossWing = $wingCampusIds !== null && (($peer !== null && ! in_array((int) $peer->campus_id, $wingCampusIds, true)) || ! empty($item['cross_campus']));
                    $peerLoc = $isCrossWing
                        ? 'other wing'
                        : collect([$peer?->campus?->code ?? ($item['campus_code'] ?? null), $peer?->room?->room_no])->filter()->implode(' ');
                    $locText = $peerLoc !== '' ? " @ {$peerLoc}" : '';

                    if ($peer !== null && $ownSub !== null && $peerSubId > 0 && $peerSubId === (int) $ownSub->id) {
                        $byText = ($ownSubFromLog && $ownLoggedBy) ? " (logged by {$ownLoggedBy})" : '';
                        $peerFac = $peer->faculty?->faculty_code ?: 'another teacher';
                        $reasons[] = "Substitute {$ownSub->faculty_code} ({$ownSub->name}){$byText} double-booked with {$peerFac}'s {$peerType} {$peerTime}{$locText}{$ovText}";
                    } elseif ($peer !== null && $ownSub !== null && (int) $peer->faculty_id === (int) $ownSub->id) {
                        $byText = ($ownSubFromLog && $ownLoggedBy) ? " (logged by {$ownLoggedBy})" : '';
                        $reasons[] = "Substitute {$ownSub->faculty_code} ({$ownSub->name}){$byText} already has {$peerType} {$peerTime}{$locText}{$ovText}";
                    } elseif ($peer !== null && $peerSubId === (int) $t->faculty_id) {
                        $peerSubBy = $isOcsPeer ? null : $peer->monitoringLog?->logger?->name;
                        $byText = $peerSubBy ? " by {$peerSubBy}" : '';
                        $peerFac = $peer->faculty?->faculty_code ?: 'another teacher';
                        $reasons[] = "{$ownCode} marked as substitute for {$peerFac}'s {$peerType} {$peerTime}{$locText}{$byText}{$ovText}";
                    } else {
                        $reasons[] = "{$ownCode} overlaps with {$peerType} {$peerTime}{$locText}{$ovText}";
                    }

                    $cleanItem = $item;
                    if ($isCrossWing) {
                        $cleanItem['campus_code'] = 'OTHER_WING';
                    }
                    $sanitizedDetails['faculty_clashes'][] = $cleanItem;
                }

                foreach (($details['room_clashes'] ?? []) as $item) {
                    $isOcsPeer = ($item['with_kind'] ?? 'dpr') === 'ocs';
                    $pid = isset($item['with_task_id']) ? (int) $item['with_task_id'] : 0;
                    $peer = $isOcsPeer ? $peerOcsSlots->get($pid) : $peerTasks->get($pid);
                    $ov = (int) ($item['overlap_minutes'] ?? 0);
                    $ovText = $ov > 0 ? " ({$ov}m overlap)" : '';
                    $peerTime = (string) ($item['time'] ?? ($peer ? substr((string) $peer->start_time, 0, 5).'-'.substr((string) $peer->end_time, 0, 5) : ''));
                    $peerFac = $peer?->faculty?->faculty_code ?: ($item['with_faculty'] ?? 'another teacher');
                    $peerType = (string) ($item['task_type'] ?? $peer?->task_type ?? 'slot');
                    $roomLbl = $t->room?->room_no ?: 'Room';
                    $reasons[] = "{$roomLbl} overlaps with {$peerFac} ({$peerType}, {$peerTime}){$ovText}";
                    $sanitizedDetails['room_clashes'][] = $item;
                }

                foreach (($details['batch_clashes'] ?? []) as $item) {
                    $isOcsPeer = ($item['with_kind'] ?? 'dpr') === 'ocs';
                    $pid = isset($item['with_task_id']) ? (int) $item['with_task_id'] : 0;
                    $peer = $isOcsPeer ? $peerOcsSlots->get($pid) : $peerTasks->get($pid);
                    $ov = (int) ($item['overlap_minutes'] ?? 0);
                    $ovText = $ov > 0 ? " ({$ov}m overlap)" : '';
                    $peerTime = (string) ($item['time'] ?? ($peer ? substr((string) $peer->start_time, 0, 5).'-'.substr((string) $peer->end_time, 0, 5) : ''));
                    $peerFac = $peer?->faculty?->faculty_code ?: ($item['with_faculty'] ?? 'another teacher');
                    $batchLbl = $t->batch_display ?: 'Batch';
                    $reasons[] = "{$batchLbl} overlaps with {$peerFac} ({$peerTime}){$ovText}";
                    $sanitizedDetails['batch_clashes'][] = $item;
                }

                $reasons = array_values(array_unique(array_filter($reasons)));
                $reasonText = $reasons !== [] ? implode(' · ', $reasons) : 'Time overlap detected';

                return [
                    'task_id' => $t->id,
                    'faculty_code' => $t->faculty?->faculty_code,
                    'faculty_name' => $t->faculty?->name,
                    'emp_code' => $t->faculty?->emp_code,
                    'campus_code' => $t->campus?->code,
                    'building_code' => $t->building?->code,
                    'room_no' => $t->room?->room_no,
                    'batch_display' => $t->batch_display,
                    'task_type' => $t->task_type,
                    'time' => substr((string) $t->start_time, 0, 5).'-'.substr((string) $t->end_time, 0, 5),
                    'has_fac_clash' => $t->has_fac_clash,
                    'has_room_clash' => $t->has_room_clash,
                    'has_batch_clash' => (bool) $t->has_batch_clash,
                    'clash_details' => $sanitizedDetails,
                    'clash_reason' => $reasonText,
                    'clash_reasons' => $reasons,
                ];
            })
            ->values()
            ->all();

        $analytics['clashes'] = $clashes;

        return response()->json([
            'success' => true,
            'data' => $analytics,
        ]);
    }

    public function notifications(Request $request): JsonResponse
    {
        if (! app()->runningUnitTests() && \Illuminate\Support\Facades\Cache::add('ocs_daily_dispatch_web_pulse', 1, 50)) {
            try {
                $this->publicationService->dispatchDueSchedules();
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('inline_dispatch_due_schedules_failed', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $user = $request->user();
        if ($user->isSupportOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Support Owner operates isolated from institutional notifications.',
            ], 403);
        }

        $rawDate = $request->query('date');
        $date = is_string($rawDate) && $rawDate !== '' ? $rawDate : null;
        $excludeDismissed = $request->boolean('exclude_dismissed');

        $pubQuery = SchedulePublication::query()->with(['campus', 'publisher'])->orderByDesc('published_at');
        $logQuery = $this->scopedNotificationLogQuery($user, $date)
            ->with(['faculty', 'user'])
            ->orderByDesc('sent_at')
            ->orderByDesc('id');

        if ($date !== null) {
            DateFilter::eq($pubQuery, 'schedule_date', $date);
        }

        if (! $user->hasPermission('audit_alerts') && ! $user->hasPermission('floor_manager')) {
            if ($user->campus_id === null) {
                $pubQuery->whereRaw('1 = 0');
            } else {
                $pubQuery->where('campus_id', $user->campus_id);
            }
        } elseif ($user->isFloorIncharge() && $user->campus_id !== null && ! $user->hasPermission('audit_alerts')) {
            $pubQuery->where(function ($q) use ($user): void {
                $q->whereNull('campus_id')->orWhere('campus_id', $user->campus_id);
            });
        } elseif ($user->wingRestrictedCampusIds() !== null) {
            $pubQuery->whereIn('campus_id', $user->wingRestrictedCampusIds());
        }

        $state = $this->resolveUserNotificationState($user);
        $unreadCount = $this->countUnreadNotifications($user, $state);

        if ($excludeDismissed) {
            if ($state['cleared_before_id'] > 0) {
                $logQuery->where('id', '>', $state['cleared_before_id']);
            }
            $this->applyNotDismissedFilter($logQuery, $user, $state['has_dismissal_table']);
        }

        $statusDate = $date ?? now('Asia/Kolkata')->toDateString();

        $wingCampusIds = $user->wingRestrictedCampusIds();
        $singleWingId = ($wingCampusIds !== null && count($wingCampusIds) === 1) ? $wingCampusIds[0] : null;
        $publicationStatus = $user->hasPermission('ocs_scheduler', 'audit_alerts')
            ? $this->publicationService->recommendedStageForDate($statusDate, $singleWingId)
            : null;

        return response()->json([
            'success' => true,
            'data' => [
                'publication_status' => $publicationStatus,
                'publications' => $pubQuery->limit(25)->get(),
                'notification_logs' => $logQuery->limit(100)->get(),
                'unread_count' => $unreadCount,
                'seen_before_id' => $state['seen_before_id'],
                'cleared_before_id' => $state['cleared_before_id'],
            ],
        ]);
    }

    public function markNotificationsSeen(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isSupportOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Support Owner operates isolated from institutional notifications.',
            ], 403);
        }

        $validated = $request->validate([
            'up_to_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $state = $this->resolveUserNotificationState($user);
        if ($state['has_state_columns']) {
            $maxScopedId = (int) ($this->scopedNotificationLogQuery($user)->max('id') ?? 0);
            $targetId = isset($validated['up_to_id'])
                ? min((int) $validated['up_to_id'], $maxScopedId)
                : $maxScopedId;

            if ($targetId > $state['seen_before_id']) {
                $user->notifications_seen_before_id = $targetId;
                $user->save();
                $state['seen_before_id'] = $targetId;
            }
        }

        return response()->json([
            'success' => true,
            'data' => [
                'unread_count' => $this->countUnreadNotifications($user, $state),
                'seen_before_id' => $state['seen_before_id'],
                'cleared_before_id' => $state['cleared_before_id'],
            ],
        ]);
    }

    public function dismissNotifications(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isSupportOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Support Owner operates isolated from institutional notifications.',
            ], 403);
        }

        $validated = $request->validate([
            'clear_all' => ['sometimes', 'boolean'],
            'notification_id' => ['sometimes', 'integer', 'min:1'],
            'up_to_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $state = $this->resolveUserNotificationState($user);

        if (! empty($validated['clear_all'])) {
            if ($state['has_state_columns']) {
                $maxScopedId = (int) ($this->scopedNotificationLogQuery($user)->max('id') ?? 0);
                $targetId = isset($validated['up_to_id'])
                    ? min((int) $validated['up_to_id'], $maxScopedId)
                    : $maxScopedId;

                $dirty = false;
                if ($targetId > $state['cleared_before_id']) {
                    $user->notifications_cleared_before_id = $targetId;
                    $state['cleared_before_id'] = $targetId;
                    $dirty = true;
                }
                if ($targetId > $state['seen_before_id']) {
                    $user->notifications_seen_before_id = $targetId;
                    $state['seen_before_id'] = $targetId;
                    $dirty = true;
                }
                if ($dirty) {
                    $user->save();
                }
            }
        } elseif (isset($validated['notification_id'])) {
            $nid = (int) $validated['notification_id'];
            if ($state['has_dismissal_table']) {
                $isAccessible = $this->scopedNotificationLogQuery($user)->where('id', $nid)->exists();
                if ($isAccessible) {
                    DB::table('notification_dismissals')->insertOrIgnore([
                        'user_id' => $user->id,
                        'notification_log_id' => $nid,
                        'created_at' => now(),
                    ]);
                }
            }
        }

        return response()->json([
            'success' => true,
            'data' => [
                'unread_count' => $this->countUnreadNotifications($user, $state),
                'seen_before_id' => $state['seen_before_id'],
                'cleared_before_id' => $state['cleared_before_id'],
            ],
        ]);
    }

    /**
     * @return Builder<NotificationLog>
     */
    private function scopedNotificationLogQuery(User $user, ?string $date = null): Builder
    {
        $logQuery = NotificationLog::query();

        if ($date !== null) {
            DateFilter::eq($logQuery, 'schedule_date', $date);
        }

        if (! $user->hasPermission('audit_alerts') && ! $user->hasPermission('floor_manager')) {
            $user->loadMissing('faculty');
            $facultyId = $user->faculty?->id;
            $tomorrowIst = now('Asia/Kolkata')->addDay()->toDateString();
            $logQuery->where(function ($q) use ($user, $facultyId): void {
                $q->where('user_id', $user->id);
                if ($facultyId !== null) {
                    $q->orWhere('faculty_id', $facultyId);
                }
            });
            if ($user->isTeacher()) {
                $logQuery->where(function ($q) use ($tomorrowIst): void {
                    $q->whereNull('schedule_date')
                        ->orWhere(fn ($sq) => DateFilter::lte($sq, 'schedule_date', $tomorrowIst));
                });
            }
        } elseif (($user->isFloorIncharge() || $user->isBuildingIncharge()) && ! $user->hasPermission('audit_alerts')) {
            $logQuery->where('user_id', $user->id);
        } elseif ($user->wingRestrictedCampusIds() !== null) {
            $wingCampusIds = $user->wingRestrictedCampusIds();
            $logQuery->where(function ($q) use ($user, $wingCampusIds): void {
                $q->where('user_id', $user->id)
                    ->orWhereHas('faculty', fn ($fq) => $fq->whereIn('home_campus_id', $wingCampusIds));
            });
        }

        return $logQuery;
    }

    /**
     * @return array{has_state_columns: bool, has_dismissal_table: bool, seen_before_id: int, cleared_before_id: int}
     */
    private function resolveUserNotificationState(User $user): array
    {
        $hasStateCols = Schema::hasColumn('users', 'notifications_cleared_before_id')
            && Schema::hasColumn('users', 'notifications_seen_before_id');
        $hasDismissTable = Schema::hasTable('notification_dismissals');

        $clearedBeforeId = $hasStateCols ? (int) ($user->notifications_cleared_before_id ?? 0) : 0;
        $seenBeforeId = $hasStateCols
            ? max($clearedBeforeId, (int) ($user->notifications_seen_before_id ?? 0))
            : 0;

        return [
            'has_state_columns' => $hasStateCols,
            'has_dismissal_table' => $hasDismissTable,
            'seen_before_id' => $seenBeforeId,
            'cleared_before_id' => $clearedBeforeId,
        ];
    }

    /**
     * @param  Builder<NotificationLog>  $query
     */
    private function applyNotDismissedFilter(Builder $query, User $user, bool $hasDismissalTable): void
    {
        if (! $hasDismissalTable) {
            return;
        }

        $query->whereNotExists(function ($sub) use ($user): void {
            $sub->select(DB::raw(1))
                ->from('notification_dismissals')
                ->whereColumn('notification_dismissals.notification_log_id', 'notification_logs.id')
                ->where('notification_dismissals.user_id', $user->id);
        });
    }

    /**
     * @param  array{has_dismissal_table: bool, seen_before_id: int, cleared_before_id: int}  $state
     */
    private function countUnreadNotifications(User $user, array $state): int
    {
        $floorId = max($state['seen_before_id'], $state['cleared_before_id']);
        $q = $this->scopedNotificationLogQuery($user);
        if ($floorId > 0) {
            $q->where('id', '>', $floorId);
        }
        $this->applyNotDismissedFilter($q, $user, $state['has_dismissal_table']);

        return $q->count();
    }

    public function imports(Request $request): JsonResponse
    {
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $wingCodes = $wingCampusIds !== null
            ? Campus::query()->whereIn('id', $wingCampusIds)->pluck('code')->map(static fn ($c): string => strtoupper((string) $c))->filter()->values()->all()
            : [];

        $runs = ImportRun::query()
            ->when($wingCampusIds !== null, function ($q) use ($wingCodes): void {
                if ($wingCodes !== []) {
                    $placeholders = implode(',', array_fill(0, count($wingCodes), '?'));
                    $q->whereRaw("UPPER(COALESCE(campus_code, '')) IN ({$placeholders})", $wingCodes);
                } else {
                    $q->whereRaw('1 = 0');
                }
            })
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $runs,
        ]);
    }

    public function uploadLegacyWorkbook(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xlsm', 'max:20480'],
            'home_campus' => ['required', 'in:PARC,PIRC,PB,JPR'],
            'division' => ['required', 'in:NEET,JEE,MIXED'],
            'schedule_date' => ['required', 'date_format:Y-m-d'],
        ]);

        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $targetCampusId = Campus::query()->where('code', $validated['home_campus'])->value('id');
        if ($wingCampusIds !== null && ($targetCampusId === null || ! in_array((int) $targetCampusId, $wingCampusIds, true))) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can only import legacy workbooks for their assigned wing(s).',
            ], 403);
        }

        $file = $validated['file'];
        $tempPath = $file->getRealPath();

        $summary = $this->importer->importWorkbookSet([
            [
                'path' => $tempPath,
                'home_campus' => $validated['home_campus'],
                'division' => $validated['division'],
                'label' => $file->getClientOriginalName(),
            ],
        ], $validated['schedule_date'], $request->user()->id, $targetCampusId !== null ? (int) $targetCampusId : null);

        return response()->json([
            'success' => true,
            'data' => $summary,
        ], 201);
    }

    public function exportDailyExcel(Request $request): StreamedResponse|JsonResponse
    {
        $user = $request->user();
        $wingCampusIds = $user->wingRestrictedCampusIds();
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;
        if ($wingCampusIds !== null && $requestedCampusId !== null && $requestedCampusId > 0 && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin access is restricted to your assigned wing(s).',
            ], 403);
        }

        $effectiveCampusId = ($requestedCampusId !== null && $requestedCampusId > 0)
            ? $requestedCampusId
            : ($wingCampusIds !== null && count($wingCampusIds) === 1 ? $wingCampusIds[0] : null);
        $effectiveCampusIds = ($requestedCampusId !== null && $requestedCampusId > 0)
            ? [$requestedCampusId]
            : $wingCampusIds;
        $facultyFilterId = $request->filled('faculty_id') ? (int) $request->query('faculty_id') : null;
        $buildingFilterId = $request->filled('building_id') ? (int) $request->query('building_id') : null;
        $buildingInchargeUserId = $request->filled('building_incharge_user_id') ? (int) $request->query('building_incharge_user_id') : null;
        if ($wingCampusIds !== null && $buildingInchargeUserId !== null) {
            $biUser = User::query()->with(['assignedBuildings', 'assignedRooms'])->find($buildingInchargeUserId);
            if ($biUser !== null && ! collect($wingCampusIds)->contains(fn (int $cid): bool => $cid > 0 && $biUser->isVisibleInCampus($cid))) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: selected Building Incharge is outside your assigned wing(s).',
                ], 403);
            }
        }
        if ($wingCampusIds !== null && $buildingFilterId !== null) {
            $bldCampusId = Building::query()->whereKey($buildingFilterId)->value('campus_id');
            if ($bldCampusId !== null && ! in_array((int) $bldCampusId, $wingCampusIds, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Admin access is restricted to buildings within your assigned wing(s).',
                ], 403);
            }
        }
        if ($wingCampusIds !== null && $facultyFilterId !== null) {
            $fac = Faculty::query()->with('campusAssignments')->find($facultyFilterId);
            if ($fac !== null && ! collect($wingCampusIds)->contains(fn (int $cid): bool => $cid > 0 && $fac->isVisibleInCampus($cid))) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: selected teacher is outside your assigned wing.',
                ], 403);
            }
        }
        $date = (string) ($request->query('date') ?? $request->query('date_to') ?? now('Asia/Kolkata')->toDateString());
        $from = (string) ($request->query('date_from') ?? $date);
        $to = (string) ($request->query('date_to') ?? $date);
        if (
            ! \Carbon\CarbonImmutable::hasFormat($from, 'Y-m-d')
            || ! \Carbon\CarbonImmutable::hasFormat($to, 'Y-m-d')
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid date format. Use YYYY-MM-DD.',
            ], 422);
        }
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $spanDays = \Carbon\CarbonImmutable::createFromFormat('Y-m-d', $from)
            ->diffInDays(\Carbon\CarbonImmutable::createFromFormat('Y-m-d', $to)) + 1;
        if ($spanDays > 92) {
            return response()->json([
                'success' => false,
                'message' => 'Date range cannot exceed 92 days per Excel export.',
            ], 422);
        }

        $overview = $this->reportBuilder->buildOverview($user, [
            'scope' => $request->query('scope', $facultyFilterId ? 'INDIVIDUAL' : 'ALL'),
            'faculty_id' => $facultyFilterId,
            'campus_id' => $effectiveCampusId,
            'date_from' => $from,
            'date_to' => $to,
        ]);

        $analytics = $from === $to
            ? $this->dutyService->buildDailyAnalytics($to, $effectiveCampusIds, $facultyFilterId)
            : null;
        $dailyByFac = $analytics !== null
            ? collect($analytics['faculty_audits'])->keyBy('faculty_id')
            : collect();
        unset($analytics);

        $sanitizeFormula = static function (mixed $v): mixed {
            if (! is_string($v)) {
                return $v;
            }
            $trimmed = ltrim($v, " \t\r\n");
            if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@'], true)) {
                return "'".$v;
            }
            if ($v !== '' && in_array($v[0], ["\t", "\r", "\n"], true)) {
                return "'".$v;
            }

            return $v;
        };

        $spreadsheet = new Spreadsheet;
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle('FACULTY_AUDIT');
        $sheet1->fromArray(
            [['Emp Code', 'Code', 'Name', 'Home Campus', 'Days', 'Tasks', 'Held', 'Sched Hrs', 'Credited Hrs', 'Norm Hrs', 'Clashes', 'Status']],
            null,
            'A1',
        );
        $r = 2;
        foreach ($overview['tables']['all_faculty_summary'] as $row) {
            $dayRow = $dailyByFac->get($row['faculty_id']);
            $sheet1->fromArray([[
                $sanitizeFormula($row['emp_code'] ?? ''),
                $sanitizeFormula($row['faculty_code']),
                $sanitizeFormula($row['name']),
                $sanitizeFormula($row['home_campus_code'] ?? ''),
                $row['active_days'] ?? 1,
                $row['tasks_count'],
                $row['held_count'],
                $row['scheduled_hours'],
                $row['credited_hours'],
                $row['norm_hours'],
                $row['clash_count'],
                $sanitizeFormula($dayRow['low_duty_category'] ?? $row['compliance_status']),
            ]], null, "A{$r}");
            $r++;
        }
        unset($overview, $dailyByFac);

        $tasksQuery = FacultyDprTask::query()
            ->with(['faculty:id,faculty_code,name', 'campus:id,code', 'creditCampus:id,code', 'building:id,code', 'room:id,room_no'])
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->when($effectiveCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $effectiveCampusIds))
            ->when($facultyFilterId !== null, fn ($q) => $q->where('faculty_id', $facultyFilterId))
            ->orderBy('schedule_date')
            ->orderBy('campus_id')
            ->orderBy('start_time');
        $tasks = DateFilter::range($tasksQuery, 'schedule_date', $from, $to)->get();

        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle('ALL_TASKS');
        $sheet2->fromArray(
            [['ID', 'Date', 'Campus', 'Credit Campus', 'Building', 'Room', 'Task Type', 'Start', 'End', 'Min', 'Faculty Code', 'Faculty Name', 'Batch', 'FAC Clash', 'Room Clash', 'Batch Clash']],
            null,
            'A1',
        );
        $r = 2;
        foreach ($tasks as $t) {
            $sheet2->fromArray([[
                $t->id,
                $t->schedule_date->toDateString(),
                $sanitizeFormula($t->campus?->code),
                $sanitizeFormula($t->creditCampus?->code),
                $sanitizeFormula($t->building?->code),
                $sanitizeFormula($t->room?->room_no),
                $sanitizeFormula($t->task_type),
                substr((string) $t->start_time, 0, 5),
                substr((string) $t->end_time, 0, 5),
                CrossWingBreakAnalysisService::taskDurationMinutes($t),
                $sanitizeFormula($t->faculty?->faculty_code),
                $sanitizeFormula($t->faculty?->name),
                $sanitizeFormula($t->batch_display),
                $t->has_fac_clash ? 'CLASH' : '',
                $t->has_room_clash ? 'CLASH' : '',
                $t->has_batch_clash ? 'CLASH' : '',
            ]], null, "A{$r}");
            $r++;
        }
        unset($tasks);

        $oversight = $this->floorReportService->buildWeeklyReport(
            viewer: $user,
            dateFrom: $from,
            dateTo: $to,
            buildingFilterId: $buildingFilterId,
            campusFilterId: $effectiveCampusId,
            buildingInchargeUserId: $buildingInchargeUserId,
            fullLedger: true,
        );

        if (! empty($oversight['floor_incharges_comparison'])) {
            $sheet3 = $spreadsheet->createSheet();
            $sheet3->setTitle('FLOOR_MANAGERS');
            $sheet3->fromArray(
                [['Floor Manager', 'Campus', 'Building', 'Floor Scope', 'Assigned Slots', 'Completed', 'Not Submitted', 'Out Pending', 'Floor Defaults', 'Warnings Issued', 'Resolutions', 'Wrong Time', 'Compliance %', 'Accuracy %']],
                null,
                'A1',
            );
            $r = 2;
            foreach ($oversight['floor_incharges_comparison'] as $fi) {
                $sheet3->fromArray([[
                    $sanitizeFormula($fi['incharge']['name'] ?? ''),
                    $sanitizeFormula($fi['incharge']['campus_code'] ?? ''),
                    $sanitizeFormula($fi['incharge']['building_code'] ?? ''),
                    $sanitizeFormula($fi['incharge']['floor_label'] ?? ''),
                    $fi['kpis']['total_assigned_slots'] ?? 0,
                    $fi['kpis']['completed_submissions_count'] ?? 0,
                    $fi['kpis']['not_submitted_count'] ?? 0,
                    $fi['kpis']['missing_exit_count'] ?? 0,
                    $fi['kpis']['floor_defaults_count'] ?? 0,
                    $fi['kpis']['warnings_issued_count'] ?? 0,
                    $fi['kpis']['resolutions_raised_count'] ?? 0,
                    $fi['kpis']['timing_objections_count'] ?? 0,
                    $fi['kpis']['compliance_rate_pct'] ?? 100,
                    $fi['kpis']['accuracy_rate_pct'] ?? 100,
                ]], null, "A{$r}");
                $r++;
            }
        }

        if (! empty($oversight['building_incharges_comparison'])) {
            $sheet4 = $spreadsheet->createSheet();
            $sheet4->setTitle('BUILDING_MANAGERS');
            $sheet4->fromArray(
                [['Building Manager', 'Assigned Buildings', 'Floor Team', 'Assigned Slots', 'Completed', 'Not Submitted', 'Out Pending', 'Floor Defaults', 'Warnings Issued', 'Building Warnings', 'Resolutions', 'Compliance %', 'Accuracy %']],
                null,
                'A1',
            );
            $r = 2;
            foreach ($oversight['building_incharges_comparison'] as $bi) {
                $sheet4->fromArray([[
                    $sanitizeFormula($bi['incharge']['name'] ?? ''),
                    $sanitizeFormula(implode(', ', array_column($bi['assigned_buildings'] ?? [], 'code'))),
                    $bi['floor_incharges_count'] ?? 0,
                    $bi['kpis']['total_assigned_slots'] ?? 0,
                    $bi['kpis']['completed_submissions_count'] ?? 0,
                    $bi['kpis']['not_submitted_count'] ?? 0,
                    $bi['kpis']['missing_exit_count'] ?? 0,
                    $bi['kpis']['floor_defaults_count'] ?? 0,
                    $bi['kpis']['warnings_issued_count'] ?? 0,
                    $bi['warnings_received_count'] ?? 0,
                    $bi['kpis']['resolutions_raised_count'] ?? 0,
                    $bi['kpis']['compliance_rate_pct'] ?? 100,
                    $bi['kpis']['accuracy_rate_pct'] ?? 100,
                ]], null, "A{$r}");
                $r++;
            }
        }

        if (! empty($oversight['building_summary'])) {
            $sheet5 = $spreadsheet->createSheet();
            $sheet5->setTitle('BUILDING_SUMMARY');
            $sheet5->fromArray(
                [['Campus', 'Building Code', 'Building Name', 'Floor Managers', 'Assigned Slots', 'Completed', 'Not Submitted', 'Out Pending', 'Floor Defaults', 'Warnings', 'Resolutions', 'Compliance %', 'Accuracy %']],
                null,
                'A1',
            );
            $r = 2;
            foreach ($oversight['building_summary'] as $b) {
                $sheet5->fromArray([[
                    $sanitizeFormula($b['campus_code'] ?? ''),
                    $sanitizeFormula($b['building_code'] ?? ''),
                    $sanitizeFormula($b['building_name'] ?? ''),
                    $b['floor_incharges_count'] ?? 0,
                    $b['kpis']['total_assigned_slots'] ?? 0,
                    $b['kpis']['completed_submissions_count'] ?? 0,
                    $b['kpis']['not_submitted_count'] ?? 0,
                    $b['kpis']['missing_exit_count'] ?? 0,
                    $b['kpis']['floor_defaults_count'] ?? 0,
                    $b['kpis']['warnings_issued_count'] ?? 0,
                    $b['kpis']['resolutions_raised_count'] ?? 0,
                    $b['kpis']['compliance_rate_pct'] ?? 100,
                    $b['kpis']['accuracy_rate_pct'] ?? 100,
                ]], null, "A{$r}");
                $r++;
            }
        }

        unset($oversight);

        $rangeTag = $from !== $to ? "{$from}_to_{$to}" : $to;

        return response()->streamDownload(function () use ($spreadsheet): void {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, "PCP_Unified_Audit_{$rangeTag}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
