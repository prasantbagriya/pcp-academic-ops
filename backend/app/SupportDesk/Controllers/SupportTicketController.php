<?php

declare(strict_types=1);

namespace App\SupportDesk\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\SupportDesk\Models\SupportTicket;
use App\SupportDesk\Services\SupportCaptchaService;
use App\SupportDesk\Services\SupportDeskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class SupportTicketController extends Controller
{
    public function __construct(
        private readonly SupportDeskService $service,
        private readonly SupportCaptchaService $captcha,
    ) {}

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
        $search = trim((string) $request->query('search', ''));
        $limit = min(200, max(20, (int) $request->query('limit', 100)));

        $rawCounts = SupportTicket::query()
            ->selectRaw('status, COUNT(*) as cnt')
            ->groupBy('status')
            ->pluck('cnt', 'status');

        $counts = [
            'ALL' => (int) $rawCounts->sum(),
            'OPEN' => (int) ($rawCounts['OPEN'] ?? 0),
            'IN_PROGRESS' => (int) ($rawCounts['IN_PROGRESS'] ?? 0),
            'RESOLVED' => (int) ($rawCounts['RESOLVED'] ?? 0),
            'CLOSED' => (int) ($rawCounts['CLOSED'] ?? 0),
        ];

        $query = SupportTicket::query()->orderByDesc('id');
        if ($status !== '' && $status !== 'ALL') {
            $query->where('status', $status);
        }
        if ($sourceType !== '' && $sourceType !== 'ALL') {
            $query->where('source_type', $sourceType);
        }
        if ($search !== '') {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], strtolower($search));
            $like = '%'.$escaped.'%';
            $query->where(function ($sub) use ($like): void {
                $sub->whereRaw('LOWER(ticket_code) LIKE ? ESCAPE \'!\'', [$like])
                    ->orWhereRaw('LOWER(COALESCE(reporter_name, \'\')) LIKE ? ESCAPE \'!\'', [$like])
                    ->orWhereRaw('LOWER(COALESCE(reporter_email, \'\')) LIKE ? ESCAPE \'!\'', [$like])
                    ->orWhereRaw('LOWER(COALESCE(reporter_phone, \'\')) LIKE ? ESCAPE \'!\'', [$like])
                    ->orWhereRaw('LOWER(error_title) LIKE ? ESCAPE \'!\'', [$like])
                    ->orWhereRaw('LOWER(COALESCE(user_message, \'\')) LIKE ? ESCAPE \'!\'', [$like])
                    ->orWhereRaw('LOWER(COALESCE(page_url, \'\')) LIKE ? ESCAPE \'!\'', [$like]);
            });
        }

        $filtered = $query->limit($limit)
            ->get()
            ->map(fn (SupportTicket $t): array => $this->service->serializeTicket($t))
            ->values()
            ->all();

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
        if ($reporter === null) {
            // Silently reject bots that fill the hidden honeypot field.
            $honeypot = trim((string) $request->input('website', ''));
            if ($honeypot !== '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Unable to submit ticket.',
                ], 422);
            }

            if (($this->captcha->isEnabled() || $this->captcha->isRequired()) && ! $this->captcha->verify(
                is_string($request->input('captcha_token')) ? $request->input('captcha_token') : null,
                $request->ip(),
            )) {
                return response()->json([
                    'success' => false,
                    'code' => 'CAPTCHA_FAILED',
                    'message' => 'Please complete the bot verification check and try again.',
                ], 422);
            }
        }

        $restrictedReporter = $reporter === null || (bool) ($reporter->must_change_password ?? false);
        $maxFileKb = $restrictedReporter ? 2048 : 5120;
        $maxDataUrlLen = $restrictedReporter ? 2850000 : 7200000;

        $validated = $request->validate([
            'website' => ['nullable', 'string', 'max:255'],
            'captcha_token' => ['nullable', 'string', 'max:4096'],
            'source_type' => ['sometimes', Rule::in(['RUNTIME_BUG', 'PROFILE_ENQUIRY'])],
            'error_title' => ['required', 'string', 'max:255'],
            'user_message' => ['nullable', 'string', 'max:3000'],
            'error_details' => ['nullable', 'string', 'max:5000'],
            'page_url' => ['nullable', 'string', 'max:255'],
            'technical_context' => [
                'nullable',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $encoded = is_string($value) ? $value : json_encode($value);
                    if (! is_string($encoded) || strlen($encoded) > 32768) {
                        $fail('Technical context payload must not exceed 32 KB.');
                    }
                },
            ],
            'reporter_name' => ['nullable', 'string', 'max:160'],
            'reporter_email' => ['nullable', 'email', 'max:160'],
            'reporter_phone' => ['nullable', 'string', 'max:32'],
            'screenshot' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', "max:{$maxFileKb}"],
            'screenshot_data_url' => ['nullable', 'string', "max:{$maxDataUrlLen}"],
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
