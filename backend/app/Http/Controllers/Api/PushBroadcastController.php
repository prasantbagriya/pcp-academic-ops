<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomPushBroadcast;
use App\Models\User;
use App\Services\CustomBroadcastService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

final class PushBroadcastController extends Controller
{
    public function __construct(
        private readonly CustomBroadcastService $service,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $wingCampusIds = $user->wingRestrictedCampusIds();
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;

        if ($wingCampusIds !== null && $requestedCampusId !== null && $requestedCampusId > 0 && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Wing restriction active.'], 403);
        }

        $effectiveCampusId = ($requestedCampusId !== null && $requestedCampusId > 0)
            ? $requestedCampusId
            : ($wingCampusIds !== null && count($wingCampusIds) === 1 ? $wingCampusIds[0] : null);
        $filterCampusIds = ($requestedCampusId !== null && $requestedCampusId > 0)
            ? [$requestedCampusId]
            : $wingCampusIds;
        if (! Schema::hasTable('custom_push_broadcasts')) {
            return response()->json([
                'success' => true,
                'data' => [
                    'items' => [],
                    'summary' => ['sent_count' => 0, 'scheduled_count' => 0, 'total_recipients' => 0, 'total_delivered' => 0],
                    'firebase_health' => $this->service->firebaseHealth($effectiveCampusId),
                ],
            ]);
        }

        $statusFilter = strtoupper(trim((string) $request->query('status', 'ALL')));
        $applyCampusScope = static function ($q) use ($filterCampusIds, $wingCampusIds): void {
            if ($filterCampusIds === null) {
                return;
            }
            if ($wingCampusIds !== null) {
                $q->whereIn('campus_id', $filterCampusIds);
            } else {
                $q->where(function ($sub) use ($filterCampusIds): void {
                    $sub->whereIn('campus_id', $filterCampusIds)->orWhereNull('campus_id');
                });
            }
        };

        $items = CustomPushBroadcast::query()
            ->with(['campus:id,code,name', 'createdBy:id,name'])
            ->tap($applyCampusScope)
            ->when(in_array($statusFilter, ['SENT', 'SCHEDULED', 'CANCELLED', 'FAILED'], true), fn ($q) => $q->where('status', $statusFilter))
            ->orderByRaw("CASE status WHEN 'SCHEDULED' THEN 0 WHEN 'SENT' THEN 1 ELSE 2 END")
            ->orderByDesc('id')
            ->limit(150)
            ->get();

        $stats = CustomPushBroadcast::query()
            ->tap($applyCampusScope)
            ->selectRaw("
                COALESCE(SUM(CASE WHEN status = 'SENT' THEN 1 ELSE 0 END), 0) AS sent_count,
                COALESCE(SUM(CASE WHEN status = 'SCHEDULED' THEN 1 ELSE 0 END), 0) AS scheduled_count,
                COALESCE(SUM(recipients_count), 0) AS total_recipients,
                COALESCE(SUM(push_delivered_count), 0) AS total_delivered
            ")
            ->first();

        return response()->json([
            'success' => true,
            'data' => [
                'items' => $items->map(fn (CustomPushBroadcast $b): array => $this->serializeBroadcast($b))->values()->all(),
                'summary' => [
                    'sent_count' => (int) ($stats->sent_count ?? 0),
                    'scheduled_count' => (int) ($stats->scheduled_count ?? 0),
                    'total_recipients' => (int) ($stats->total_recipients ?? 0),
                    'total_delivered' => (int) ($stats->total_delivered ?? 0),
                ],
                'firebase_health' => $this->service->firebaseHealth($effectiveCampusId),
            ],
        ]);
    }

    public function audience(Request $request): JsonResponse
    {
        $user = $request->user();
        $wingCampusIds = $user->wingRestrictedCampusIds();
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;

        if ($wingCampusIds !== null && $requestedCampusId !== null && $requestedCampusId > 0 && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Wing restriction active.'], 403);
        }

        $filterCampusIds = ($requestedCampusId !== null && $requestedCampusId > 0) ? [$requestedCampusId] : $wingCampusIds;
        $users = User::query()
            ->with(['campus:id,code', 'faculty:id,user_id,faculty_code,home_campus_id', 'pushSubscriptions'])
            ->where('is_active', true)
            ->where('role', '!=', 'PLATFORM_OWNER')
            ->when($filterCampusIds !== null, function ($q) use ($filterCampusIds): void {
                $q->where(function ($wq) use ($filterCampusIds): void {
                    $wq->whereIn('campus_id', $filterCampusIds)
                        ->orWhereHas('faculty', fn ($fq) => $fq->whereIn('home_campus_id', $filterCampusIds));
                });
            })
            ->orderBy('name')
            ->limit(400)
            ->get()
            ->map(static fn (User $u): array => [
                'id' => $u->id,
                'name' => $u->name,
                'role' => $u->role instanceof \BackedEnum ? $u->role->value : (string) $u->role,
                'campus_id' => $u->campus_id ?? $u->faculty?->home_campus_id,
                'campus_code' => $u->campus?->code,
                'faculty_code' => $u->faculty?->faculty_code,
                'devices_count' => $u->pushSubscriptions->count(),
                'has_fcm' => $u->pushSubscriptions->where('content_encoding', 'fcm')->isNotEmpty(),
            ])
            ->values()
            ->all();

        return response()->json(['success' => true, 'data' => $users]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $wingCampusIds = $user->wingRestrictedCampusIds();

        $data = $request->validate([
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'title' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string', 'max:1000'],
            'category' => ['required', 'string', Rule::in(['ANNOUNCEMENT', 'URGENT', 'SCHEDULE', 'REMINDER', 'MEETING', 'POLICY'])],
            'target_mode' => ['required', 'string', Rule::in(['ALL_WING', 'ROLES', 'SELECTED_USERS'])],
            'target_roles' => ['nullable', 'array'],
            'target_roles.*' => ['string', Rule::in(['TEACHER', 'FLOOR_INCHARGE', 'BUILDING_INCHARGE', 'SCHEDULER', 'QA_MANAGER', 'ACADEMIC_HEAD', 'ADMIN_HEAD', 'CA_ACCOUNTS'])],
            'target_user_ids' => ['nullable', 'array'],
            'target_user_ids.*' => ['integer', 'exists:users,id'],
            'target_url' => ['nullable', 'string', Rule::in(CustomBroadcastService::ALLOWED_TARGET_URLS)],
            'dispatch_mode' => ['required', 'string', Rule::in(['NOW', 'SCHEDULED'])],
            'scheduled_date' => ['nullable', 'required_if:dispatch_mode,SCHEDULED', 'date_format:Y-m-d'],
            'scheduled_time' => ['nullable', 'required_if:dispatch_mode,SCHEDULED', 'date_format:H:i'],
        ]);

        if ($wingCampusIds !== null && isset($data['campus_id']) && ! in_array((int) $data['campus_id'], $wingCampusIds, true)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Wing Admin can broadcast only to their assigned wing(s).'], 403);
        }
        $targetCampusId = isset($data['campus_id'])
            ? (int) $data['campus_id']
            : ($wingCampusIds !== null && count($wingCampusIds) === 1 ? $wingCampusIds[0] : null);
        if ($wingCampusIds !== null && $targetCampusId === null) {
            return response()->json(['success' => false, 'message' => 'Select one of your assigned wings before creating a broadcast.'], 422);
        }

        if ($data['target_mode'] === 'ROLES' && empty($data['target_roles'])) {
            return response()->json(['success' => false, 'message' => 'Select at least one role.'], 422);
        }

        if ($data['target_mode'] === 'SELECTED_USERS') {
            if (empty($data['target_user_ids'])) {
                return response()->json(['success' => false, 'message' => 'Select at least one recipient user.'], 422);
            }
            if ($wingCampusIds !== null) {
                $outOfWing = User::query()
                    ->whereIn('id', $data['target_user_ids'])
                    ->where(function ($q) use ($wingCampusIds): void {
                        $q->where(function ($sub) use ($wingCampusIds): void {
                            $sub->whereNull('campus_id')->orWhereNotIn('campus_id', $wingCampusIds);
                        })->whereDoesntHave('faculty', fn ($fq) => $fq->whereIn('home_campus_id', $wingCampusIds));
                    })
                    ->exists();
                if ($outOfWing) {
                    return response()->json(['success' => false, 'message' => 'Forbidden: Selected users include members outside your assigned wing(s).'], 403);
                }
            }
        }

        $scheduledFor = null;
        if ($data['dispatch_mode'] === 'SCHEDULED') {
            $scheduledFor = Carbon::createFromFormat(
                'Y-m-d H:i',
                "{$data['scheduled_date']} {$data['scheduled_time']}",
                'Asia/Kolkata'
            )->setTimezone((string) config('app.timezone', 'UTC'));
        }

        $targetUrl = trim((string) ($data['target_url'] ?? 'AUTO'));
        if (! in_array($targetUrl, CustomBroadcastService::ALLOWED_TARGET_URLS, true)) {
            $targetUrl = 'AUTO';
        }

        $broadcast = CustomPushBroadcast::query()->create([
            'created_by_user_id' => $user->id,
            'campus_id' => $targetCampusId,
            'title' => trim($data['title']),
            'body' => trim($data['body']),
            'category' => $data['category'],
            'target_mode' => $data['target_mode'],
            'target_roles' => $data['target_mode'] === 'ROLES' ? array_values($data['target_roles'] ?? []) : null,
            'target_user_ids' => $data['target_mode'] === 'SELECTED_USERS' ? array_values(array_map('intval', $data['target_user_ids'] ?? [])) : null,
            'target_url' => $targetUrl,
            'dispatch_mode' => $data['dispatch_mode'],
            'scheduled_for' => $scheduledFor,
            'status' => 'SCHEDULED',
        ]);

        if ($data['dispatch_mode'] === 'NOW' || ($scheduledFor !== null && $scheduledFor->lessThanOrEqualTo(now()))) {
            $claimed = CustomPushBroadcast::query()
                ->whereKey($broadcast->id)
                ->where('status', 'SCHEDULED')
                ->update(['status' => 'PROCESSING']);
            if ($claimed === 1) {
                $broadcast->status = 'PROCESSING';
                $broadcast = $this->service->dispatchBroadcast($broadcast->load('createdBy:id,name'));
                $msg = "Sent to {$broadcast->recipients_count} user(s) ({$broadcast->push_delivered_count} push device(s) delivered).";
            } else {
                $broadcast->refresh()->load(['campus:id,code,name', 'createdBy:id,name']);
                $msg = 'Notification dispatch is already in progress or completed.';
            }
        } else {
            $broadcast->load(['campus:id,code,name', 'createdBy:id,name']);
            $msg = 'Notification scheduled for '.$broadcast->scheduled_for?->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').' IST.';
        }

        return response()->json([
            'success' => true,
            'message' => $msg,
            'data' => $this->serializeBroadcast($broadcast),
        ], 201);
    }

    public function sendNow(Request $request, CustomPushBroadcast $broadcast): JsonResponse
    {
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && ! in_array((int) ($broadcast->campus_id ?? 0), $wingCampusIds, true)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Wing restriction active.'], 403);
        }
        if ($broadcast->status === 'SENT') {
            return response()->json(['success' => false, 'message' => 'This broadcast was already sent.'], 422);
        }
        if ($broadcast->status === 'CANCELLED') {
            return response()->json(['success' => false, 'message' => 'Cancelled broadcasts cannot be dispatched.'], 422);
        }

        $claimed = CustomPushBroadcast::query()
            ->whereKey($broadcast->id)
            ->whereIn('status', ['SCHEDULED', 'FAILED'])
            ->update(['status' => 'PROCESSING']);
        if ($claimed !== 1) {
            return response()->json(['success' => false, 'message' => 'This broadcast is already being sent or was completed.'], 409);
        }

        $broadcast->status = 'PROCESSING';
        $broadcast = $this->service->dispatchBroadcast($broadcast->load('createdBy:id,name'));

        return response()->json([
            'success' => true,
            'message' => "Dispatched now to {$broadcast->recipients_count} user(s) ({$broadcast->push_delivered_count} delivered).",
            'data' => $this->serializeBroadcast($broadcast),
        ]);
    }

    public function cancel(Request $request, CustomPushBroadcast $broadcast): JsonResponse
    {
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && ! in_array((int) ($broadcast->campus_id ?? 0), $wingCampusIds, true)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Wing restriction active.'], 403);
        }
        if ($broadcast->status !== 'SCHEDULED') {
            return response()->json(['success' => false, 'message' => 'Only scheduled broadcasts can be cancelled.'], 422);
        }

        $broadcast->update(['status' => 'CANCELLED']);

        return response()->json([
            'success' => true,
            'message' => 'Scheduled notification cancelled.',
            'data' => $this->serializeBroadcast($broadcast->fresh(['campus:id,code,name', 'createdBy:id,name'])),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeBroadcast(CustomPushBroadcast $b): array
    {
        return [
            'id' => $b->id,
            'campus_id' => $b->campus_id,
            'campus_code' => $b->campus?->code ?? 'ALL',
            'campus_name' => $b->campus?->name ?? 'All Wings',
            'title' => $b->title,
            'body' => $b->body,
            'category' => $b->category,
            'target_mode' => $b->target_mode,
            'target_roles' => $b->target_roles ?? [],
            'target_user_ids' => $b->target_user_ids ?? [],
            'target_url' => $b->target_url,
            'dispatch_mode' => $b->dispatch_mode,
            'status' => $b->status,
            'scheduled_for_ist' => $b->scheduled_for?->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').($b->scheduled_for ? ' IST' : ''),
            'sent_at_ist' => $b->sent_at?->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').($b->sent_at ? ' IST' : ''),
            'created_at_ist' => $b->created_at?->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').($b->created_at ? ' IST' : ''),
            'created_by_name' => $b->createdBy?->name ?? 'Academy Head',
            'recipients_count' => $b->recipients_count,
            'push_attempted_count' => $b->push_attempted_count,
            'push_delivered_count' => $b->push_delivered_count,
            'fcm_configured' => $b->fcm_configured,
            'delivery_summary' => $b->delivery_summary,
        ];
    }
}
