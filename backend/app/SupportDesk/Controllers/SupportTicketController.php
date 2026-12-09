<?php

declare(strict_types=1);

namespace App\SupportDesk\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\SupportDesk\Models\SupportTicket;
use App\SupportDesk\Services\SupportDeskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class SupportTicketController extends Controller
{
    public function __construct(private readonly SupportDeskService $service) {}

    public function store(Request $request): JsonResponse
    {
        return $this->handleStore($request, $request->user());
    }

    public function storePublic(Request $request): JsonResponse
    {
        return $this->handleStore($request, null);
    }

    public function ownerIndex(Request $request): JsonResponse
    {
        if (! $request->user()?->isSupportOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: isolated owner credentials required.',
            ], 403);
        }

        $status = strtoupper(trim((string) $request->query('status', 'ALL')));
        $sourceType = strtoupper(trim((string) $request->query('source_type', 'ALL')));
        $search = strtolower(trim((string) $request->query('search', '')));

        $all = SupportTicket::query()->orderByDesc('id')->get();
        $counts = [
            'ALL' => $all->count(),
            'OPEN' => $all->where('status', 'OPEN')->count(),
            'IN_PROGRESS' => $all->where('status', 'IN_PROGRESS')->count(),
            'RESOLVED' => $all->where('status', 'RESOLVED')->count(),
            'CLOSED' => $all->where('status', 'CLOSED')->count(),
        ];

        $filtered = $all->filter(function (SupportTicket $t) use ($status, $sourceType, $search): bool {
            if ($status !== 'ALL' && $t->status !== $status) {
                return false;
            }
            if ($sourceType !== 'ALL' && $t->source_type !== $sourceType) {
                return false;
            }
            if ($search !== '') {
                $haystack = strtolower(implode(' ', array_filter([
                    $t->ticket_code,
                    $t->reporter_name ?? '',
                    $t->reporter_email ?? '',
                    $t->reporter_phone ?? '',
                    $t->error_title,
                    $t->user_message ?? '',
                    $t->page_url ?? '',
                ])));
                if (! str_contains($haystack, $search)) {
                    return false;
                }
            }

            return true;
        })->map(fn (SupportTicket $t): array => $this->service->serializeTicket($t))->values()->all();

        return response()->json([
            'success' => true,
            'data' => [
                'counts' => $counts,
                'tickets' => $filtered,
            ],
        ]);
    }

    public function ownerUpdate(Request $request, SupportTicket $ticket): JsonResponse
    {
        if (! $request->user()?->isSupportOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: isolated owner credentials required.',
            ], 403);
        }

        $validated = $request->validate([
            'status' => ['sometimes', Rule::in(['OPEN', 'IN_PROGRESS', 'RESOLVED', 'CLOSED'])],
            'owner_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if (isset($validated['status'])) {
            $ticket->status = $validated['status'];
            if (in_array($validated['status'], ['RESOLVED', 'CLOSED'], true) && $ticket->resolved_at === null) {
                $ticket->resolved_at = now();
            } elseif (in_array($validated['status'], ['OPEN', 'IN_PROGRESS'], true)) {
                $ticket->resolved_at = null;
            }
        }
        if (array_key_exists('owner_notes', $validated)) {
            $ticket->owner_notes = $validated['owner_notes'];
        }
        $ticket->save();

        return response()->json([
            'success' => true,
            'message' => "Ticket {$ticket->ticket_code} updated.",
            'data' => $this->service->serializeTicket($ticket),
        ]);
    }

    public function ownerScreenshot(Request $request, SupportTicket $ticket): JsonResponse
    {
        if (! $request->user()?->isSupportOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: isolated owner credentials required.',
            ], 403);
        }

        $dataUrl = $this->service->readScreenshotDataUrl($ticket);
        if ($dataUrl === null) {
            return response()->json([
                'success' => false,
                'message' => 'No screenshot image attached to this ticket.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => ['data_url' => $dataUrl],
        ]);
    }

    public function ownerDestroy(Request $request, SupportTicket $ticket): JsonResponse
    {
        if (! $request->user()?->isSupportOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: isolated owner credentials required.',
            ], 403);
        }

        $code = $ticket->ticket_code;
        $this->service->deleteTicket($ticket);

        return response()->json([
            'success' => true,
            'message' => "Ticket {$code} removed.",
        ]);
    }

    private function handleStore(Request $request, ?User $reporter): JsonResponse
    {
        $validated = $request->validate([
            'source_type' => ['sometimes', Rule::in(['RUNTIME_BUG', 'PROFILE_ENQUIRY'])],
            'error_title' => ['required', 'string', 'max:255'],
            'user_message' => ['nullable', 'string', 'max:3000'],
            'error_details' => ['nullable', 'string', 'max:5000'],
            'page_url' => ['nullable', 'string', 'max:255'],
            'technical_context' => ['nullable', 'max:16384'],
            'reporter_name' => ['nullable', 'string', 'max:160'],
            'reporter_email' => ['nullable', 'email', 'max:160'],
            'reporter_phone' => ['nullable', 'string', 'max:32'],
            'screenshot' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:5120'],
            'screenshot_data_url' => ['nullable', 'string', 'max:7200000'],
        ]);

        $ticket = $this->service->createTicket($request, $validated, $reporter);

        return response()->json([
            'success' => true,
            'message' => "Ticket {$ticket->ticket_code} submitted directly to Technical Support.",
            'data' => [
                'ticket' => $this->service->serializeTicket($ticket),
                'owner_contact' => $this->service->ownerContactCard(),
            ],
        ], 201);
    }
}
