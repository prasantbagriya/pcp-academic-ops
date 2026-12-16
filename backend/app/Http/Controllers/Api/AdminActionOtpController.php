<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AdminActionOtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class AdminActionOtpController extends Controller
{
    public function __construct(
        private readonly AdminActionOtpService $actionOtpService,
    ) {}

    public function challenge(Request $request): JsonResponse
    {
        if ($request->filled('action_type')) {
            $request->merge(['action_type' => strtoupper(trim((string) $request->input('action_type')))]);
        }
        if ($request->filled('entity_type')) {
            $request->merge(['entity_type' => strtoupper(trim((string) $request->input('entity_type')))]);
        }

        $validated = $request->validate([
            'action_type' => ['required', 'string', Rule::in(AdminActionOtpService::ACTION_TYPES)],
            'entity_type' => ['required', 'string', Rule::in(AdminActionOtpService::ENTITY_TYPES)],
            'entity_id' => ['required', 'integer', 'min:1'],
        ]);

        return $this->actionOtpService->issueChallenge(
            actor: $request->user(),
            actionType: (string) $validated['action_type'],
            entityType: (string) $validated['entity_type'],
            entityId: (int) $validated['entity_id'],
        );
    }
}
