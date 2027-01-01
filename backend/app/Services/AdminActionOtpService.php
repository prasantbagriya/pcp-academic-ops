<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class AdminActionOtpService
{
    public const ACTION_TYPES = ['DEACTIVATE', 'DELETE'];

    public const ENTITY_TYPES = [
        'USER',
        'CAMPUS',
        'DIVISION',
        'BUILDING',
        'ROOM',
        'ROOM_TYPE',
        'TASK_TYPE',
        'BATCH',
    ];

    public function __construct(
        private readonly FirebasePhoneAuthService $firebasePhoneService,
        private readonly FcmNotificationService $fcmService,
        private readonly WebPushService $webPushService,
    ) {}

    /**
     * Issue an OTP verification challenge bound strictly to the authenticated operator's registered phone
     * and the specific sensitive Deactivate/Delete target.
     */
    public function issueChallenge(
        User $actor,
        string $actionType,
        string $entityType,
        int $entityId,
    ): JsonResponse {
        $normAction = strtoupper(trim($actionType));
        $normEntity = strtoupper(trim($entityType));

        if (! in_array($normAction, self::ACTION_TYPES, true) || ! in_array($normEntity, self::ENTITY_TYPES, true) || $entityId <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid sensitive action target for OTP challenge.',
            ], 422);
        }

        $actor->loadMissing('faculty');
        $rawPhone = trim((string) ($actor->phone ?: $actor->faculty?->phone ?: ''));
        $last10 = $this->firebasePhoneService->lastTenDigits($rawPhone);

        if (strlen($last10) < 10) {
            return response()->json([
                'success' => false,
                'code' => 'NO_REGISTERED_PHONE',
                'message' => 'Your Account & Admin profile does not have a valid 10-digit mobile number registered. Update your mobile number in Profile or Users & Access before deactivating or deleting records.',
            ], 422);
        }

        $e164Phone = $this->firebasePhoneService->normalizePhone($rawPhone);
        $maskedPhone = $this->maskPhone($e164Phone);

        // Atomic burst protection: up to 15 OTP challenges per minute per admin user
        $burstKey = "admin_action_otp_burst_{$actor->id}";
        $allowed = Cache::lock("lock_{$burstKey}", 5)->block(3, function () use ($burstKey): bool {
            $nowTs = now()->getTimestamp();
            $window = Cache::get($burstKey);
            if (! is_array($window) || (int) ($window['expires_at'] ?? 0) <= $nowTs) {
                Cache::put($burstKey, [
                    'count' => 1,
                    'expires_at' => $nowTs + 60,
                ], now()->addMinute());

                return true;
            }

            $count = (int) ($window['count'] ?? 0);
            if ($count >= 15) {
                return false;
            }

            $expiresAt = (int) $window['expires_at'];
            Cache::put($burstKey, [
                'count' => $count + 1,
                'expires_at' => $expiresAt,
            ], Carbon::createFromTimestamp($expiresAt));

            return true;
        });

        if (! $allowed) {
            return response()->json([
                'success' => false,
                'message' => 'Too many OTP requests in a short time. Please wait a minute and try again.',
            ], 429);
        }

        $challengeId = (string) Str::uuid();
        $cacheKey = $this->challengeCacheKey($challengeId);
        $expiresAtCarbon = now()->addMinutes(10);
        $expiresAtTs = $expiresAtCarbon->getTimestamp();

        if ($this->fcmService->isPhoneAuthConfigured()) {
            $this->storeActiveChallenge(
                actorId: $actor->id,
                actionType: $normAction,
                entityType: $normEntity,
                entityId: $entityId,
                challengeId: $challengeId,
                payload: [
                    'mode' => 'FIREBASE_PHONE',
                    'actor_user_id' => $actor->id,
                    'action_type' => $normAction,
                    'entity_type' => $normEntity,
                    'entity_id' => $entityId,
                    'phone_e164' => $e164Phone,
                    'attempts' => 0,
                    'expires_at' => $expiresAtTs,
                ],
                expiresAt: $expiresAtCarbon,
            );

            return response()->json([
                'success' => true,
                'message' => "Ready to send SMS OTP to {$maskedPhone}.",
                'data' => [
                    'challenge_id' => $challengeId,
                    'mode' => 'FIREBASE_PHONE',
                    'masked_phone' => $maskedPhone,
                    'phone_e164' => $e164Phone,
                    'firebase' => $this->publicFirebaseConfig(),
                ],
            ]);
        }

        $whatsappUrl = trim((string) config('services.whatsapp.api_url', ''));
        $whatsappToken = trim((string) config('services.whatsapp.token', ''));
        $hasWhatsappGateway = $whatsappUrl !== '' && $whatsappToken !== '';

        if (! $hasWhatsappGateway && ! app()->environment('testing')) {
            return response()->json([
                'success' => false,
                'code' => 'SMS_PROVIDER_UNCONFIGURED',
                'message' => 'Mobile SMS OTP provider is not configured on the server. Enable Firebase Phone Auth or WhatsApp SMS gateway.',
            ], 422);
        }

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        if ($hasWhatsappGateway && ! app()->environment('testing')) {
            try {
                $actionLabel = $normAction === 'DELETE' ? 'Delete / Archive' : 'Deactivate';
                $resp = Http::withToken($whatsappToken)
                    ->timeout(8)
                    ->post($whatsappUrl, [
                        'messaging_product' => 'whatsapp',
                        'to' => preg_replace('/[^0-9]/', '', $e164Phone) ?: $last10,
                        'type' => 'text',
                        'text' => [
                            'body' => "PCP Academic Ops Security OTP: {$otp}. Confirm {$actionLabel} on {$normEntity} #{$entityId}. Valid for 10 minutes. Do not share.",
                        ],
                    ]);
                if (! $resp->successful()) {
                    Log::warning("Admin action WhatsApp OTP failed for user #{$actor->id}: HTTP {$resp->status()}");

                    return response()->json([
                        'success' => false,
                        'message' => 'Failed to dispatch mobile OTP via gateway. Please try again.',
                    ], 502);
                }
            } catch (\Throwable $e) {
                Log::warning("Admin action WhatsApp OTP exception for user #{$actor->id}: ".$e::class);

                return response()->json([
                    'success' => false,
                    'message' => 'Unable to reach mobile OTP gateway right now.',
                ], 502);
            }
        }

        $this->storeActiveChallenge(
            actorId: $actor->id,
            actionType: $normAction,
            entityType: $normEntity,
            entityId: $entityId,
            challengeId: $challengeId,
            payload: [
                'mode' => 'SERVER_OTP',
                'actor_user_id' => $actor->id,
                'action_type' => $normAction,
                'entity_type' => $normEntity,
                'entity_id' => $entityId,
                'phone_last10' => $last10,
                'otp_hash' => Hash::make($otp),
                'attempts' => 0,
                'expires_at' => $expiresAtTs,
            ],
            expiresAt: $expiresAtCarbon,
        );

        return response()->json([
            'success' => true,
            'message' => "6-digit verification OTP sent to {$maskedPhone}.",
            'data' => [
                'challenge_id' => $challengeId,
                'mode' => 'SERVER_OTP',
                'masked_phone' => $maskedPhone,
                'debug_otp' => app()->environment('testing') ? $otp : null,
            ],
        ]);
    }

    /**
     * Enforce strict mobile OTP proof on a Deactivate or Delete request.
     * Returns null when verified; otherwise returns a 422/429 JsonResponse blocking the mutation.
     */
    public function verifyRequest(
        Request $request,
        User $actor,
        string $actionType,
        string $entityType,
        int $entityId,
    ): ?JsonResponse {
        $normAction = strtoupper(trim($actionType));
        $normEntity = strtoupper(trim($entityType));

        $challengeId = trim((string) ($request->input('otp_challenge_id') ?: $request->header('X-Action-Otp-Challenge', '')));
        $firebaseIdToken = trim((string) ($request->input('firebase_id_token') ?: $request->header('X-Action-Firebase-Token', '')));
        $actionOtp = trim((string) ($request->input('action_otp') ?: $request->header('X-Action-Otp', '')));

        $verbLabel = $normAction === 'DELETE' ? 'deleting or archiving' : 'deactivating';
        $entityLabel = strtolower(str_replace('_', ' ', $normEntity));

        if ($challengeId === '') {
            return response()->json([
                'success' => false,
                'code' => 'OTP_REQUIRED',
                'requires_otp' => true,
                'message' => "Mobile OTP verification required: send and verify the OTP on your registered number before {$verbLabel} this {$entityLabel}.",
            ], 422);
        }

        $cacheKey = $this->challengeCacheKey($challengeId);

        return Cache::lock("lock_{$cacheKey}", 5)->block(3, function () use (
            $cacheKey,
            $actor,
            $normAction,
            $normEntity,
            $entityId,
            $firebaseIdToken,
            $actionOtp,
        ): ?JsonResponse {
            $challenge = Cache::get($cacheKey);

            if (! is_array($challenge)) {
                return response()->json([
                    'success' => false,
                    'code' => 'OTP_INVALID',
                    'requires_otp' => true,
                    'message' => 'OTP verification challenge expired or invalid. Please request a fresh SMS OTP.',
                ], 422);
            }

            $expiresAtTs = (int) ($challenge['expires_at'] ?? 0);
            if ($expiresAtTs > 0 && $expiresAtTs <= now()->getTimestamp()) {
                Cache::forget($cacheKey);

                return response()->json([
                    'success' => false,
                    'code' => 'OTP_INVALID',
                    'requires_otp' => true,
                    'message' => 'OTP verification challenge expired. Please request a fresh SMS OTP.',
                ], 422);
            }
            $remainingExpiry = $expiresAtTs > 0 ? Carbon::createFromTimestamp($expiresAtTs) : now()->addMinutes(10);

            if (
                (int) ($challenge['actor_user_id'] ?? 0) !== $actor->id
                || (string) ($challenge['action_type'] ?? '') !== $normAction
                || (string) ($challenge['entity_type'] ?? '') !== $normEntity
                || (int) ($challenge['entity_id'] ?? 0) !== $entityId
            ) {
                return response()->json([
                    'success' => false,
                    'code' => 'OTP_INVALID',
                    'requires_otp' => true,
                    'message' => 'OTP challenge does not match this user session or target record. Request a new OTP.',
                ], 422);
            }

            $attempts = (int) ($challenge['attempts'] ?? 0);
            if ($attempts >= 5) {
                Cache::forget($cacheKey);
                $this->clearChallengePointer($actor->id, $normAction, $normEntity, $entityId);

                return response()->json([
                    'success' => false,
                    'code' => 'OTP_INVALID',
                    'requires_otp' => true,
                    'message' => 'Too many failed OTP attempts. Please request a new SMS OTP.',
                ], 429);
            }

            $mode = (string) ($challenge['mode'] ?? '');

            if ($mode === 'FIREBASE_PHONE') {
                if ($firebaseIdToken === '') {
                    return response()->json([
                        'success' => false,
                        'code' => 'OTP_REQUIRED',
                        'requires_otp' => true,
                        'message' => 'Complete SMS OTP verification on your registered mobile number to proceed.',
                    ], 422);
                }

                $tokenHash = hash('sha256', $firebaseIdToken);
                $replayKey = "admin_action_fb_used_{$tokenHash}";
                if (Cache::has($replayKey)) {
                    return response()->json([
                        'success' => false,
                        'code' => 'OTP_INVALID',
                        'requires_otp' => true,
                        'message' => 'This SMS OTP token has already been used. Please request a fresh SMS OTP.',
                    ], 422);
                }

                $verified = $this->firebasePhoneService->verifyIdToken($firebaseIdToken);
                if (! $verified['valid'] || empty($verified['phone_number'])) {
                    $challenge['attempts'] = $attempts + 1;
                    if ($challenge['attempts'] >= 5) {
                        Cache::forget($cacheKey);
                        $this->clearChallengePointer($actor->id, $normAction, $normEntity, $entityId);
                    } else {
                        Cache::put($cacheKey, $challenge, $remainingExpiry);
                    }

                    return response()->json([
                        'success' => false,
                        'code' => 'OTP_INVALID',
                        'requires_otp' => true,
                        'message' => $verified['error'] ?? 'Mobile SMS OTP verification failed.',
                    ], 422);
                }

                $verifiedE164 = $this->firebasePhoneService->normalizePhone((string) $verified['phone_number']);
                $expectedE164 = (string) ($challenge['phone_e164'] ?? '');

                if ($expectedE164 === '' || $verifiedE164 === '' || ! hash_equals($expectedE164, $verifiedE164)) {
                    $challenge['attempts'] = $attempts + 1;
                    if ($challenge['attempts'] >= 5) {
                        Cache::forget($cacheKey);
                        $this->clearChallengePointer($actor->id, $normAction, $normEntity, $entityId);
                    } else {
                        Cache::put($cacheKey, $challenge, $remainingExpiry);
                    }

                    return response()->json([
                        'success' => false,
                        'code' => 'OTP_INVALID',
                        'requires_otp' => true,
                        'message' => 'Verified mobile number does not match your Account & Admin registered phone number.',
                    ], 422);
                }

                if (! Cache::add($replayKey, 1, now()->addHours(2))) {
                    return response()->json([
                        'success' => false,
                        'code' => 'OTP_INVALID',
                        'requires_otp' => true,
                        'message' => 'This SMS OTP token has already been used. Please request a fresh SMS OTP.',
                    ], 422);
                }

                Cache::forget($cacheKey);
                $this->clearChallengePointer($actor->id, $normAction, $normEntity, $entityId);

                return null;
            }

            if ($mode === 'SERVER_OTP') {
                if (! preg_match('/^\d{6}$/', $actionOtp)) {
                    return response()->json([
                        'success' => false,
                        'code' => 'OTP_REQUIRED',
                        'requires_otp' => true,
                        'message' => 'Enter the 6-digit OTP sent to your registered mobile number to proceed.',
                    ], 422);
                }

                $hash = (string) ($challenge['otp_hash'] ?? '');
                if ($hash === '' || ! Hash::check($actionOtp, $hash)) {
                    $challenge['attempts'] = $attempts + 1;
                    if ($challenge['attempts'] >= 5) {
                        Cache::forget($cacheKey);
                        $this->clearChallengePointer($actor->id, $normAction, $normEntity, $entityId);
                    } else {
                        Cache::put($cacheKey, $challenge, $remainingExpiry);
                    }

                    return response()->json([
                        'success' => false,
                        'code' => 'OTP_INVALID',
                        'requires_otp' => true,
                        'message' => 'Incorrect 6-digit OTP code. Please check your mobile number and try again.',
                    ], 422);
                }

                Cache::forget($cacheKey);
                $this->clearChallengePointer($actor->id, $normAction, $normEntity, $entityId);

                return null;
            }

            return response()->json([
                'success' => false,
                'code' => 'OTP_INVALID',
                'requires_otp' => true,
                'message' => 'Invalid OTP challenge mode.',
            ], 422);
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function storeActiveChallenge(
        int $actorId,
        string $actionType,
        string $entityType,
        int $entityId,
        string $challengeId,
        array $payload,
        Carbon $expiresAt,
    ): void {
        $pointerKey = $this->challengePointerKey($actorId, $actionType, $entityType, $entityId);
        Cache::lock("lock_{$pointerKey}", 5)->block(3, function () use ($pointerKey, $challengeId, $payload, $expiresAt): void {
            $previousChallengeId = Cache::get($pointerKey);
            if (is_string($previousChallengeId) && $previousChallengeId !== '' && $previousChallengeId !== $challengeId) {
                Cache::forget($this->challengeCacheKey($previousChallengeId));
            }

            Cache::put($this->challengeCacheKey($challengeId), $payload, $expiresAt);
            Cache::put($pointerKey, $challengeId, $expiresAt);
        });
    }

    private function clearChallengePointer(int $actorId, string $actionType, string $entityType, int $entityId): void
    {
        Cache::forget($this->challengePointerKey($actorId, $actionType, $entityType, $entityId));
    }

    private function challengePointerKey(int $actorId, string $actionType, string $entityType, int $entityId): string
    {
        return "admin_action_otp_ptr_{$actorId}_{$actionType}_{$entityType}_{$entityId}";
    }

    private function challengeCacheKey(string $challengeId): string
    {
        return 'admin_action_otp_'.preg_replace('/[^a-zA-Z0-9\-]/', '', $challengeId);
    }

    private function maskPhone(string $phone): string
    {
        $digits = preg_replace('/[^0-9]/', '', $phone) ?? '';
        if (strlen($digits) < 4) {
            return '******';
        }
        $prefix = strlen($digits) > 10 ? '+'.substr($digits, 0, strlen($digits) - 10).' ' : '';

        return $prefix.'******'.substr($digits, -4);
    }

    /**
     * @return array<string, mixed>
     */
    private function publicFirebaseConfig(): array
    {
        $useFcmVapid = $this->fcmService->isFcmConfigured() && trim((string) config('services.firebase.vapid_public_key', '')) !== '';
        $vapidPublicKey = $useFcmVapid
            ? (string) config('services.firebase.vapid_public_key', '')
            : ($this->webPushService->getPublicKey() ?: (string) config('services.firebase.vapid_public_key', ''));

        return [
            'sender_id' => (string) config('services.firebase.sender_id', '1049460003770'),
            'vapid_public_key' => $vapidPublicKey,
            'api_key' => config('services.firebase.web_api_key') ?: null,
            'auth_domain' => config('services.firebase.auth_domain') ?: null,
            'project_id' => config('services.firebase.project_id') ?: null,
            'storage_bucket' => config('services.firebase.storage_bucket') ?: null,
            'app_id' => config('services.firebase.app_id') ?: null,
            'measurement_id' => config('services.firebase.measurement_id') ?: null,
        ];
    }
}
