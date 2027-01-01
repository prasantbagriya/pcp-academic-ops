<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditTrail;
use App\Models\User;
use App\Models\UserPasskey;
use App\Services\AuthSecurityStateService;
use App\Services\WebAuthnService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class PasskeyController extends Controller
{
    private const MAX_ACTIVE_PER_USER = 10;

    public function __construct(
        private readonly WebAuthnService $webAuthn,
        private readonly AuthSecurityStateService $securityState,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! Schema::hasTable('user_passkeys')) {
            return response()->json([
                'success' => true,
                'data' => [
                    'enabled' => $this->webAuthn->isEnabled(),
                    'passkeys' => [],
                ],
            ]);
        }

        $passkeys = UserPasskey::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->get()
            ->map(static fn (UserPasskey $pk): array => [
                'id' => $pk->id,
                'device_name' => $pk->device_name,
                'algorithm' => $pk->cose_algorithm === WebAuthnService::ALG_ES256 ? 'ES256' : 'RS256',
                'transports' => $pk->transports ?? [],
                'last_used_at' => $pk->last_used_at?->toIso8601String(),
                'created_at' => $pk->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'data' => [
                'enabled' => $this->webAuthn->isEnabled(),
                'passkeys' => $passkeys,
            ],
        ]);
    }

    public function registerOptions(Request $request): JsonResponse
    {
        if (! $this->webAuthn->isEnabled()) {
            return response()->json([
                'success' => false,
                'message' => 'Passkey login is currently disabled.',
            ], 503);
        }

        if (! Schema::hasTable('user_passkeys')) {
            return response()->json([
                'success' => false,
                'message' => 'Passkey database table is not migrated yet.',
            ], 503);
        }

        $validated = $request->validate([
            'device_name' => ['nullable', 'string', 'max:120'],
            'current_password' => ['required', 'string', 'max:128'],
        ]);

        /** @var User $user */
        $user = $request->user();
        if (! Hash::check((string) $validated['current_password'], (string) $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Current password is incorrect. Confirm your password to register a passkey.',
            ], 422);
        }

        $activeCount = UserPasskey::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->count();

        if ($activeCount >= self::MAX_ACTIVE_PER_USER) {
            return response()->json([
                'success' => false,
                'message' => 'Maximum limit of 10 active passkeys reached. Remove an old device first.',
            ], 422);
        }

        $rpId = $this->webAuthn->resolveRpId($request);
        $challenge = $this->webAuthn->generateChallenge();
        $challengeId = Str::random(40);
        $ttl = $this->webAuthn->challengeTtlSeconds();

        Cache::put("webauthn_reg_{$challengeId}", [
            'user_id' => $user->id,
            'challenge' => $challenge,
            'rp_id' => $rpId,
            'device_name' => trim((string) ($validated['device_name'] ?? '')) ?: 'My Device',
        ], now()->addSeconds($ttl));

        $excludeCredentials = UserPasskey::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->get(['credential_id', 'transports'])
            ->map(static fn (UserPasskey $pk): array => array_filter([
                'type' => 'public-key',
                'id' => $pk->credential_id,
                'transports' => is_array($pk->transports) && $pk->transports !== [] ? $pk->transports : null,
            ], static fn (mixed $v): bool => $v !== null))
            ->values()
            ->all();

        $userName = trim((string) ($user->phone ?: $user->email ?: "user-{$user->id}"));

        return response()->json([
            'success' => true,
            'data' => [
                'challenge_id' => $challengeId,
                'options' => [
                    'rp' => [
                        'name' => $this->webAuthn->rpName(),
                        'id' => $rpId,
                    ],
                    'user' => [
                        'id' => WebAuthnService::b64uEncode((string) $user->id),
                        'name' => $userName,
                        'displayName' => $user->name,
                    ],
                    'challenge' => $challenge,
                    'pubKeyCredParams' => [
                        ['type' => 'public-key', 'alg' => WebAuthnService::ALG_ES256],
                        ['type' => 'public-key', 'alg' => WebAuthnService::ALG_RS256],
                    ],
                    'timeout' => $this->webAuthn->timeoutMs(),
                    'attestation' => 'none',
                    'excludeCredentials' => $excludeCredentials,
                    'authenticatorSelection' => [
                        'residentKey' => 'preferred',
                        'requireResidentKey' => false,
                        'userVerification' => 'required',
                    ],
                ],
            ],
        ]);
    }

    public function registerVerify(Request $request): JsonResponse
    {
        if (! $this->webAuthn->isEnabled() || ! Schema::hasTable('user_passkeys')) {
            return response()->json([
                'success' => false,
                'message' => 'Passkey registration is unavailable.',
            ], 503);
        }

        $validated = $request->validate([
            'challenge_id' => ['required', 'string', 'min:20', 'max:128'],
            'device_name' => ['nullable', 'string', 'max:120'],
            'credential' => ['required', 'array'],
            'credential.id' => ['required', 'string', 'max:2048'],
            'credential.rawId' => ['nullable', 'string', 'max:2048'],
            'credential.response' => ['required', 'array'],
            'credential.response.clientDataJSON' => ['required', 'string', 'max:8192'],
            'credential.response.attestationObject' => ['required', 'string', 'max:16384'],
            'credential.response.transports' => ['nullable', 'array'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $cacheKey = "webauthn_reg_{$validated['challenge_id']}";
        $state = Cache::lock("lock_{$cacheKey}", 5)->block(3, static fn () => Cache::pull($cacheKey));

        if (! is_array($state) || (int) ($state['user_id'] ?? 0) !== (int) $user->id || empty($state['challenge'])) {
            return response()->json([
                'success' => false,
                'message' => 'Passkey registration challenge expired or was already used. Please try again.',
            ], 422);
        }

        $verify = $this->webAuthn->verifyRegistration(
            credential: $validated['credential'],
            expectedChallengeB64u: (string) $state['challenge'],
            expectedRpId: (string) $state['rp_id'],
            allowedOrigins: $this->webAuthn->allowedOrigins($request),
        );

        if (! $verify['ok']) {
            return response()->json([
                'success' => false,
                'message' => $verify['error'] ?? 'Passkey verification failed.',
            ], 422);
        }

        $credHash = (string) $verify['credential_id_hash'];
        $deviceName = trim((string) ($validated['device_name'] ?? $state['device_name'] ?? '')) ?: 'My Device';

        try {
            $txResult = DB::transaction(function () use ($user, $credHash, $verify, $deviceName, $request): array {
                User::query()->whereKey($user->id)->lockForUpdate()->first();
                $activeCount = UserPasskey::query()
                    ->where('user_id', $user->id)
                    ->where('is_active', true)
                    ->count();
                if ($activeCount >= self::MAX_ACTIVE_PER_USER) {
                    return ['error' => response()->json([
                        'success' => false,
                        'message' => 'Maximum limit of 10 active passkeys reached. Remove an old device first.',
                    ], 422)];
                }

                if (UserPasskey::query()->where('credential_id_hash', $credHash)->exists()) {
                    return ['error' => response()->json([
                        'success' => false,
                        'message' => 'This passkey is already registered.',
                    ], 409)];
                }

                $created = UserPasskey::query()->create([
                    'user_id' => $user->id,
                    'credential_id' => (string) $verify['credential_id'],
                    'credential_id_hash' => $credHash,
                    'public_key_pem' => (string) $verify['public_key_pem'],
                    'cose_algorithm' => (int) $verify['cose_algorithm'],
                    'sign_count' => (int) $verify['sign_count'],
                    'aaguid' => $verify['aaguid'] ?? null,
                    'transports' => $verify['transports'] ?? [],
                    'device_name' => $deviceName,
                    'user_agent' => substr((string) $request->userAgent(), 0, 255),
                    'is_active' => true,
                ]);

                AuditTrail::query()->create([
                    'actor_user_id' => $user->id,
                    'entity_type' => 'UserPasskey',
                    'entity_id' => $created->id,
                    'action' => 'PASSKEY_REGISTERED',
                    'old_values' => null,
                    'new_values' => [
                        'device_name' => $created->device_name,
                        'algorithm' => $created->cose_algorithm === WebAuthnService::ALG_ES256 ? 'ES256' : 'RS256',
                    ],
                    'reason' => 'User registered a biometric/passkey credential',
                    'created_at' => now(),
                ]);

                return ['passkey' => $created];
            });
        } catch (UniqueConstraintViolationException) {
            return response()->json([
                'success' => false,
                'message' => 'This passkey is already registered.',
            ], 409);
        }

        if (isset($txResult['error'])) {
            return $txResult['error'];
        }
        /** @var UserPasskey $passkey */
        $passkey = $txResult['passkey'];

        return response()->json([
            'success' => true,
            'message' => "Passkey \"{$passkey->device_name}\" added successfully.",
            'data' => [
                'passkey' => [
                    'id' => $passkey->id,
                    'device_name' => $passkey->device_name,
                    'algorithm' => $passkey->cose_algorithm === WebAuthnService::ALG_ES256 ? 'ES256' : 'RS256',
                    'transports' => $passkey->transports ?? [],
                    'last_used_at' => null,
                    'created_at' => $passkey->created_at?->toIso8601String(),
                ],
            ],
        ], 201);
    }

    public function destroy(Request $request, int $passkey): JsonResponse
    {
        if (! Schema::hasTable('user_passkeys')) {
            return response()->json([
                'success' => false,
                'message' => 'Passkey database table is not migrated yet.',
            ], 503);
        }

        /** @var User $user */
        $user = $request->user();
        $row = UserPasskey::query()
            ->where('id', $passkey)
            ->where('user_id', $user->id)
            ->first();
        if ($row === null) {
            return response()->json([
                'success' => false,
                'message' => 'Passkey not found.',
            ], 404);
        }

        if ($row->is_active) {
            $row->update([
                'is_active' => false,
                'revoked_at' => now(),
                'revoked_reason' => 'USER_REVOKED',
            ]);

            AuditTrail::query()->create([
                'actor_user_id' => $user->id,
                'entity_type' => 'UserPasskey',
                'entity_id' => $row->id,
                'action' => 'PASSKEY_REVOKED',
                'old_values' => ['is_active' => true],
                'new_values' => ['is_active' => false, 'revoked_reason' => 'USER_REVOKED'],
                'reason' => "User removed passkey \"{$row->device_name}\"",
                'created_at' => now(),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Passkey removed.',
        ]);
    }

    /**
     * Public discoverable passkey login challenge (zero account enumeration).
     */
    public function loginOptions(Request $request): JsonResponse
    {
        if (! $this->webAuthn->isEnabled() || ! Schema::hasTable('user_passkeys')) {
            return response()->json([
                'success' => false,
                'message' => 'Passkey sign-in is currently unavailable.',
            ], 503);
        }

        $rpId = $this->webAuthn->resolveRpId($request);
        $challenge = $this->webAuthn->generateChallenge();
        $challengeId = Str::random(40);
        $ttl = $this->webAuthn->challengeTtlSeconds();

        Cache::put("webauthn_auth_{$challengeId}", [
            'challenge' => $challenge,
            'rp_id' => $rpId,
        ], now()->addSeconds($ttl));

        return response()->json([
            'success' => true,
            'data' => [
                'challenge_id' => $challengeId,
                'options' => [
                    'challenge' => $challenge,
                    'rpId' => $rpId,
                    'timeout' => $this->webAuthn->timeoutMs(),
                    'userVerification' => 'required',
                    'allowCredentials' => [],
                ],
            ],
        ]);
    }

    public function loginVerify(Request $request): JsonResponse
    {
        if (! $this->webAuthn->isEnabled() || ! Schema::hasTable('user_passkeys')) {
            return response()->json([
                'success' => false,
                'message' => 'Passkey sign-in is currently unavailable.',
            ], 503);
        }

        $validated = $request->validate([
            'challenge_id' => ['required', 'string', 'min:20', 'max:128'],
            'device_name' => ['nullable', 'string', 'max:80'],
            'remember_me' => ['nullable', 'boolean'],
            'credential' => ['required', 'array'],
            'credential.id' => ['required', 'string', 'max:2048'],
            'credential.rawId' => ['nullable', 'string', 'max:2048'],
            'credential.response' => ['required', 'array'],
            'credential.response.clientDataJSON' => ['required', 'string', 'max:8192'],
            'credential.response.authenticatorData' => ['required', 'string', 'max:8192'],
            'credential.response.signature' => ['required', 'string', 'max:4096'],
            'credential.response.userHandle' => ['nullable', 'string', 'max:512'],
        ]);

        $cacheKey = "webauthn_auth_{$validated['challenge_id']}";
        $state = Cache::lock("lock_{$cacheKey}", 5)->block(3, static fn () => Cache::pull($cacheKey));

        if (! is_array($state) || empty($state['challenge'])) {
            return response()->json([
                'success' => false,
                'message' => 'Passkey sign-in challenge expired or was already used. Please try again.',
            ], 422);
        }

        $rawIdInput = trim((string) ($validated['credential']['rawId'] ?? ''));
        $credIdStr = $rawIdInput !== '' ? $rawIdInput : (string) $validated['credential']['id'];
        $rawCredId = WebAuthnService::b64uDecode($credIdStr);
        if ($rawCredId === '') {
            return response()->json([
                'success' => false,
                'message' => 'Invalid passkey credential identifier.',
            ], 401);
        }

        $credHash = hash('sha256', $rawCredId);
        $hasSecurityCols = Schema::hasColumn('users', 'locked_until');

        $tx = DB::transaction(function () use ($credHash, $validated, $state, $request, $hasSecurityCols): array {
            $passkey = UserPasskey::query()
                ->with(['user.campus', 'user.faculty.homeCampus'])
                ->where('credential_id_hash', $credHash)
                ->where('is_active', true)
                ->whereNull('revoked_at')
                ->lockForUpdate()
                ->first();

            if ($passkey === null || $passkey->user === null) {
                return ['error' => response()->json([
                    'success' => false,
                    'message' => 'No active passkey found for this device. Please sign in with your password.',
                ], 401)];
            }

            $user = $passkey->user;

            // Verify cryptographic assertion FIRST before exposing account lock/deactivation state or mutating records.
            $verify = $this->webAuthn->verifyAssertion(
                passkey: $passkey,
                credential: $validated['credential'],
                expectedChallengeB64u: (string) $state['challenge'],
                expectedRpId: (string) $state['rp_id'],
                allowedOrigins: $this->webAuthn->allowedOrigins($request),
            );

            if (! $verify['ok']) {
                if (($verify['code'] ?? '') === 'CLONE_DETECTED') {
                    Log::warning('webauthn_clone_detected', [
                        'user_id' => $user->id,
                        'passkey_id' => $passkey->id,
                    ]);
                    $passkey->update([
                        'is_active' => false,
                        'revoked_at' => now(),
                        'revoked_reason' => 'CLONE_DETECTED',
                    ]);
                    AuditTrail::query()->create([
                        'actor_user_id' => $user->id,
                        'entity_type' => 'UserPasskey',
                        'entity_id' => $passkey->id,
                        'action' => 'PASSKEY_CLONE_DETECTED',
                        'old_values' => ['sign_count' => $passkey->sign_count],
                        'new_values' => ['is_active' => false],
                        'reason' => 'Signature counter rollback detected; passkey revoked automatically.',
                        'created_at' => now(),
                    ]);
                }

                return ['error' => response()->json([
                    'success' => false,
                    'message' => $verify['error'] ?? 'Passkey sign-in failed.',
                ], 401)];
            }

            $activeLockUntil = $this->securityState->activeLoginLockUntil($user, $request, $hasSecurityCols);
            if ($activeLockUntil !== null) {
                $minsLeft = max(1, (int) ceil(now()->diffInSeconds($activeLockUntil) / 60));

                return ['error' => response()->json([
                    'success' => false,
                    'code' => 'ACCOUNT_LOCKED',
                    'message' => "Account temporarily locked. Try again in {$minsLeft} minute(s) or reset your password.",
                    'data' => [
                        'locked_until' => $activeLockUntil->toIso8601String(),
                        'retry_after_minutes' => $minsLeft,
                    ],
                ], 423)];
            }

            if (! $user->is_active) {
                $user->tokens()->delete();
                UserPasskey::revokeAllForUser($user->id, 'ACCOUNT_DEACTIVATED');

                return ['error' => response()->json([
                    'success' => false,
                    'message' => 'This account is deactivated. Please contact Super Admin.',
                ], 403)];
            }

            $passkey->update([
                'sign_count' => (int) $verify['sign_count'],
                'last_used_at' => now(),
            ]);

            $this->securityState->clearLoginLockoutState($user, $request, $hasSecurityCols);

            AuditTrail::query()->create([
                'actor_user_id' => $user->id,
                'entity_type' => 'UserPasskey',
                'entity_id' => $passkey->id,
                'action' => 'PASSKEY_LOGIN',
                'old_values' => null,
                'new_values' => ['device_name' => $passkey->device_name],
                'reason' => 'Signed in via verified biometric/passkey assertion',
                'created_at' => now(),
            ]);

            return ['user' => $user];
        });

        if (isset($tx['error'])) {
            return $tx['error'];
        }

        $deviceName = (string) ($validated['device_name'] ?? 'pcp-passkey-client');
        $rememberMe = (bool) ($validated['remember_me'] ?? false);

        return app(AuthController::class)->completeLoginSession($request, $tx['user'], $deviceName, true, $rememberMe);
    }
}
