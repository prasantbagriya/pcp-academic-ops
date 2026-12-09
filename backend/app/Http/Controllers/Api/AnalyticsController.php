<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\FacultyDprTask;
use App\Models\ImportRun;
use App\Models\NotificationLog;
use App\Models\SchedulePublication;
use App\Services\DutyHoursCalculatorService;
use App\Services\LegacyDprExcelImporter;
use App\Services\SchedulePublicationService;
use App\Support\DateFilter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AnalyticsController extends Controller
{
    public function __construct(
        private readonly DutyHoursCalculatorService $dutyService,
        private readonly LegacyDprExcelImporter $importer,
        private readonly SchedulePublicationService $publicationService,
    ) {}

    public function daily(Request $request): JsonResponse
    {
        $user = $request->user();
        $wingCampusId = $user->wingRestrictedCampusId();
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;

        if ($wingCampusId !== null && $requestedCampusId !== null && $requestedCampusId !== $wingCampusId) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin access is restricted to your assigned wing.',
            ], 403);
        }

        $effectiveCampusId = $wingCampusId ?? $requestedCampusId;
        $date = (string) $request->query('date', now('Asia/Kolkata')->toDateString());
        $analytics = $this->dutyService->buildDailyAnalytics($date, $effectiveCampusId);

        $clashesQuery = FacultyDprTask::query()
            ->with(['faculty', 'campus', 'building', 'room'])
            ->when($effectiveCampusId !== null, fn ($q) => $q->where('campus_id', $effectiveCampusId))
            ->where(function ($q): void {
                $q->where('has_fac_clash', true)->orWhere('has_room_clash', true);
            })
            ->orderBy('start_time');
        $clashes = DateFilter::eq($clashesQuery, 'schedule_date', $date)
            ->get()
            ->map(fn (FacultyDprTask $t): array => [
                'task_id' => $t->id,
                'faculty_code' => $t->faculty?->faculty_code,
                'faculty_name' => $t->faculty?->name,
                'emp_code' => $t->faculty?->emp_code,
                'campus_code' => $t->campus?->code,
                'building_code' => $t->building?->code,
                'room_no' => $t->room?->room_no,
                'task_type' => $t->task_type->value,
                'time' => substr((string) $t->start_time, 0, 5).'-'.substr((string) $t->end_time, 0, 5),
                'has_fac_clash' => $t->has_fac_clash,
                'has_room_clash' => $t->has_room_clash,
                'clash_details' => $t->clash_details,
            ])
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
        $user = $request->user();
        if ($user->isSupportOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Support Owner operates isolated from institutional notifications.',
            ], 403);
        }

        $date = $request->query('date');

        $pubQuery = SchedulePublication::query()->with(['campus', 'publisher'])->orderByDesc('published_at');
        $logQuery = NotificationLog::query()->with(['faculty', 'user'])->orderByDesc('sent_at')->orderByDesc('id');

        if (is_string($date) && $date !== '') {
            DateFilter::eq($pubQuery, 'schedule_date', $date);
            DateFilter::eq($logQuery, 'schedule_date', $date);
        }

        if (! $user->hasPermission('audit_alerts') && ! $user->hasPermission('floor_manager')) {
            $user->loadMissing('faculty');
            $facultyId = $user->faculty?->id;
            $logQuery->where(function ($q) use ($user, $facultyId): void {
                $q->where('user_id', $user->id);
                if ($facultyId !== null) {
                    $q->orWhere('faculty_id', $facultyId);
                }
            });
            if ($user->campus_id === null) {
                $pubQuery->whereRaw('1 = 0');
            } else {
                $pubQuery->where('campus_id', $user->campus_id);
            }
        } elseif ($user->isFloorIncharge() && $user->campus_id !== null && ! $user->hasPermission('audit_alerts')) {
            $pubQuery->where(function ($q) use ($user): void {
                $q->whereNull('campus_id')->orWhere('campus_id', $user->campus_id);
            });
            $logQuery->where(function ($q) use ($user): void {
                $q->where('user_id', $user->id)
                    ->orWhereHas('faculty', fn ($fq) => $fq->where('home_campus_id', $user->campus_id));
            });
        } elseif ($user->wingRestrictedCampusId() !== null) {
            $wingCampusId = $user->wingRestrictedCampusId();
            $pubQuery->where('campus_id', $wingCampusId);
            $logQuery->where(function ($q) use ($user, $wingCampusId): void {
                $q->where('user_id', $user->id)
                    ->orWhereHas('faculty', fn ($fq) => $fq->where('home_campus_id', $wingCampusId));
            });
        }

        $statusDate = (is_string($date) && $date !== '')
            ? $date
            : now('Asia/Kolkata')->toDateString();

        $wingCampusId = $user->wingRestrictedCampusId();
        $publicationStatus = $user->hasPermission('ocs_scheduler', 'audit_alerts')
            ? $this->publicationService->recommendedStageForDate($statusDate, $wingCampusId)
            : null;

        return response()->json([
            'success' => true,
            'data' => [
                'publication_status' => $publicationStatus,
                'publications' => $pubQuery->limit(25)->get(),
                'notification_logs' => $logQuery->limit(100)->get(),
            ],
        ]);
    }

    public function imports(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => ImportRun::query()->orderByDesc('id')->limit(25)->get(),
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

        $wingCampusId = $request->user()->wingRestrictedCampusId();
        if ($wingCampusId !== null) {
            $targetCampusId = Campus::query()->where('code', $validated['home_campus'])->value('id');
            if ($targetCampusId === null || (int) $targetCampusId !== $wingCampusId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Admin can only import legacy workbooks for their assigned wing.',
                ], 403);
            }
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
        ], $validated['schedule_date'], $request->user()->id, $wingCampusId);

        return response()->json([
            'success' => true,
            'data' => $summary,
        ], 201);
    }

    public function exportDailyExcel(Request $request): StreamedResponse|JsonResponse
    {
        $user = $request->user();
        $wingCampusId = $user->wingRestrictedCampusId();
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;
        if ($wingCampusId !== null && $requestedCampusId !== null && $requestedCampusId !== $wingCampusId) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin access is restricted to your assigned wing.',
            ], 403);
        }

        $effectiveCampusId = $wingCampusId ?? $requestedCampusId;
        $date = (string) ($request->query('date') ?? $request->query('date_to') ?? now('Asia/Kolkata')->toDateString());
        $from = (string) ($request->query('date_from') ?? $date);
        $to = (string) ($request->query('date_to') ?? $date);
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $analytics = $this->dutyService->buildDailyAnalytics($to, $effectiveCampusId);

        $tasksQuery = FacultyDprTask::query()
            ->with(['faculty', 'campus', 'creditCampus', 'building', 'room'])
            ->when($effectiveCampusId !== null, fn ($q) => $q->where('campus_id', $effectiveCampusId))
            ->orderBy('schedule_date')
            ->orderBy('campus_id')
            ->orderBy('start_time');
        $tasks = DateFilter::range($tasksQuery, 'schedule_date', $from, $to)->get();

        $sanitizeFormula = static function (mixed $v): mixed {
            if (! is_string($v)) {
                return $v;
            }
            if ($v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                return "'".$v;
            }

            return $v;
        };

        $spreadsheet = new Spreadsheet;
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle('FACULTY_AUDIT');
        $sheet1->fromArray(
            [['Emp Code', 'Code', 'Name', 'Home Campus', 'Credit Campuses', 'Tasks', 'Effective Hrs', 'Norm Mins', 'Deficit Mins', 'Category', 'Clash?']],
            null,
            'A1',
        );
        $r = 2;
        foreach ($analytics['faculty_audits'] as $row) {
            $sheet1->fromArray([[
                $sanitizeFormula($row['emp_code'] ?? ''),
                $sanitizeFormula($row['faculty_code']),
                $sanitizeFormula($row['name']),
                $sanitizeFormula($row['home_campus'] ?? ''),
                $sanitizeFormula(implode(', ', $row['credit_campuses'])),
                $row['task_count'],
                $row['effective_duty_hours'],
                $row['norm_minutes'],
                $row['deficit_minutes'],
                $sanitizeFormula($row['low_duty_category'] ?? 'OK'),
                $row['has_clash'] ? 'YES' : 'NO',
            ]], null, "A{$r}");
            $r++;
        }

        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle('ALL_TASKS');
        $sheet2->fromArray(
            [['ID', 'Date', 'Campus', 'Credit Campus', 'Building', 'Room', 'Task Type', 'Start', 'End', 'Min', 'Faculty Code', 'Faculty Name', 'Batch', 'FAC Clash', 'Room Clash']],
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
                $t->task_type->value,
                substr((string) $t->start_time, 0, 5),
                substr((string) $t->end_time, 0, 5),
                $t->duration_minutes,
                $sanitizeFormula($t->faculty?->faculty_code),
                $sanitizeFormula($t->faculty?->name),
                $sanitizeFormula($t->batch_display),
                $t->has_fac_clash ? 'CLASH' : '',
                $t->has_room_clash ? 'CLASH' : '',
            ]], null, "A{$r}");
            $r++;
        }

        $rangeTag = $from !== $to ? "{$from}_to_{$to}" : $to;

        return response()->streamDownload(function () use ($spreadsheet): void {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, "PCP_Unified_Audit_{$rangeTag}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
