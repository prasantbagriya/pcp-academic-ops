<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Models\Faculty;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\AuthSecurityStateService;
use App\Services\BrevoEmailService;
use App\Services\DualNotificationService;
use App\Services\FcmNotificationService;
use App\Services\FirebasePhoneAuthService;
use App\Services\WebPushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

final class AuthController extends Controller
{
    public function __construct(
        private readonly BrevoEmailService $brevoEmailService,
        private readonly FirebasePhoneAuthService $firebasePhoneService,
        private readonly FcmNotificationService $fcmService,
        private readonly DualNotificationService $notificationService,
        private readonly WebPushService $webPushService,
        private readonly AuthSecurityStateService $securityState,
    ) {}

    public function clientConfig(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'firebase' => $this->publicFirebaseConfig(),
                'web_push_vapid_public_key' => $this->webPushService->getPublicKey() ?: null,
                'phone_auth_ready' => $this->fcmService->isPhoneAuthConfigured(),
                'fcm_v1_ready' => $this->fcmService->isFcmConfigured(),
                'web_push_ready' => $this->webPushService->isConfigured(),
                'email_otp_ready' => $this->brevoEmailService->isConfigured(),
                'webauthn_ready' => app(\App\Services\WebAuthnService::class)->isEnabled(),
                'support_captcha' => app(\App\SupportDesk\Services\SupportCaptchaService::class)->publicConfig(),
            ],
        ]);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        if ($captchaFail = $this->verifyAuthCaptchaIfEnabled($request, 'login')) {
            return $captchaFail;
        }

        $identifier = trim($request->validated('identifier'));
        $password = (string) $request->validated('password');
        $deviceName = (string) ($request->validated('device_name') ?: 'web-client');

        $user = $this->resolveLoginCandidate($identifier, $password);
        $hasSecurityCols = Schema::hasColumn('users', 'locked_until');

        if ($user !== null) {
            $activeLockUntil = $this->securityState->activeLoginLockUntil($user, $request, $hasSecurityCols);
            if ($activeLockUntil !== null) {
                $minsLeft = max(1, (int) ceil(now()->diffInSeconds($activeLockUntil) / 60));

                return response()->json([
                    'success' => false,
                    'code' => 'ACCOUNT_LOCKED',
                    'message' => "Account temporarily locked due to repeated failed sign-in attempts from this network. Try again in {$minsLeft} minute(s) or reset your password.",
                    'data' => [
                        'locked_until' => $activeLockUntil->toIso8601String(),
                        'retry_after_minutes' => $minsLeft,
                    ],
                ], 423);
            }
        }

        if ($user === null) {
            // Equalize timing against unknown identifiers while preserving locked-account 423 semantics.
            Hash::check($password, '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi');

            return response()->json([
                'success' => false,
                'message' => 'Invalid credentials or member not registered by Admin.',
            ], 401);
        }

        if (! Hash::check($password, (string) $user->password)) {
            $lockedUntil = $this->securityState->recordFailedLoginAttempt($user, $request);
            if ($lockedUntil !== null) {
                return response()->json([
                    'success' => false,
                    'code' => 'ACCOUNT_LOCKED',
                    'message' => 'Too many failed sign-in attempts from this network. Sign-in is locked for 15 minutes and administrators have been alerted.',
                    'data' => [
                        'locked_until' => $lockedUntil->toIso8601String(),
                        'retry_after_minutes' => 15,
                    ],
                ], 423);
            }

            return response()->json([
                'success' => false,
                'message' => 'Invalid credentials or member not registered by Admin.',
            ], 401);
        }

        if (! $user->is_active) {
            $user->tokens()->delete();

            return response()->json([
                'success' => false,
                'message' => 'This account is deactivated or not yet activated. All past records remain saved; please contact Super Admin to enable login.',
            ], 403);
        }

        $this->securityState->clearLoginLockoutState($user, $request, $hasSecurityCols);

        // Gradual non-blocking password upgrade: flag verified legacy passwords shorter than policy minimum.
        $minPasswordLen = max(8, (int) config('auth.min_password_length', 12));
        if (
            strlen($password) < $minPasswordLen
            && Schema::hasColumn('users', 'must_change_password')
            && ! (bool) ($user->must_change_password ?? false)
        ) {
            $user->forceFill(['must_change_password' => true])->save();
        }

        $adminRequiresMfa = (bool) config('auth.admin_require_mfa', false)
            && ($user->isSuperAdmin() || $user->role === UserRole::ACADEMIC_HEAD);
        $distributedStepUp = $this->securityState->requiresDistributedStepUp($user);
        $requiresOtp = ($hasSecurityCols && ((bool) ($user->two_factor_otp_enabled ?? false) || $adminRequiresMfa))
            || $distributedStepUp;

        $rememberMe = (bool) ($request->validated('remember_me') ?? false);

        if ($requiresOtp) {
            return $this->issueTwoFactorChallenge($user, $deviceName, $distributedStepUp, $rememberMe);
        }

        return $this->issueSessionOrTokenResponse($request, $user, $deviceName, $rememberMe);
    }

    private function issueTwoFactorChallenge(User $user, string $deviceName, bool $distributedStepUp, bool $rememberMe = false): JsonResponse
    {
        if (trim((string) $user->email) === '') {
            return response()->json([
                'success' => false,
                'code' => 'MFA_EMAIL_REQUIRED',
                'message' => 'Additional verification is required for this account, but no email address is registered. Please contact Super Admin.',
            ], 403);
        }

        if (! $this->consumeHourlyOtpQuota('auth_2fa_hourly_user_'.$user->id, 10)) {
            return response()->json([
                'success' => false,
                'message' => 'Too many verification codes were requested for this account. Please wait before trying again.',
            ], 429);
        }

        $active2faKey = "auth_2fa_active_user_{$user->id}";
        $prevChallenge = Cache::get($active2faKey);
        if (is_string($prevChallenge) && $prevChallenge !== '') {
            Cache::forget("auth_2fa_challenge_{$prevChallenge}");
        }

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $challengeToken = Str::random(48);
        $expiresAt = now()->addMinutes(10);
        Cache::put("auth_2fa_challenge_{$challengeToken}", [
            'user_id' => $user->id,
            'otp_hash' => Hash::make($otp),
            'device_name' => $deviceName,
            'remember_me' => $rememberMe,
            'attempts' => 0,
            'expires_at' => $expiresAt->getTimestamp(),
        ], $expiresAt);
        Cache::put($active2faKey, $challengeToken, $expiresAt);

        $sendResult = $this->brevoEmailService->sendVerificationOtp($user, $otp, 'TWO_FACTOR');
        if (! $sendResult['success']) {
            Cache::forget("auth_2fa_challenge_{$challengeToken}");
            Cache::forget($active2faKey);

            return response()->json([
                'success' => false,
                'message' => 'Two-factor verification code could not be delivered. Please try again shortly.',
            ], 502);
        }

        $challengeData = [
            'requires_2fa' => true,
            'challenge_token' => $challengeToken,
            'masked_email' => $this->maskEmail((string) $user->email),
            'debug_otp' => app()->environment(['local', 'testing']) ? $otp : null,
        ];
        if ($distributedStepUp) {
            $challengeData['step_up_reason'] = 'DISTRIBUTED_ATTACK';
        }

        return response()->json([
            'success' => true,
            'message' => 'Verification OTP sent to '.$this->maskEmail((string) $user->email).'.',
            'data' => $challengeData,
        ]);
    }

    public function verifyTwoFactorLoginOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'challenge_token' => ['required', 'string', 'min:20', 'max:128'],
            'otp' => ['required', 'string', 'digits:6'],
            'device_name' => ['nullable', 'string', 'max:80'],
            'remember_me' => ['nullable', 'boolean'],
        ]);

        $key = 'auth_2fa_challenge_'.trim((string) $validated['challenge_token']);
        $outcome = Cache::lock("lock_{$key}", 5)->block(3, static function () use ($key, $validated): array {
            $state = Cache::get($key);
            if (! is_array($state) || empty($state['user_id']) || empty($state['otp_hash'])) {
                return ['ok' => false, 'status' => 422, 'message' => 'Verification session expired. Please sign in again.'];
            }

            $expiresAtTs = (int) ($state['expires_at'] ?? 0);
            if ($expiresAtTs > 0 && $expiresAtTs <= now()->getTimestamp()) {
                Cache::forget($key);

                return ['ok' => false, 'status' => 422, 'message' => 'Verification session expired. Please sign in again.'];
            }
            $remainingExpiry = $expiresAtTs > 0 ? Carbon::createFromTimestamp($expiresAtTs) : now()->addMinutes(10);

            $attempts = (int) ($state['attempts'] ?? 0);
            if ($attempts >= 5) {
                Cache::forget($key);

                return ['ok' => false, 'status' => 429, 'message' => 'Too many incorrect verification codes. Please sign in again.'];
            }

            if (! Hash::check(trim((string) $validated['otp']), (string) $state['otp_hash'])) {
                $state['attempts'] = $attempts + 1;
                if ($state['attempts'] >= 5) {
                    Cache::forget($key);
                } else {
                    Cache::put($key, $state, $remainingExpiry);
                }

                return ['ok' => false, 'status' => 422, 'message' => 'Incorrect 6-digit verification code.'];
            }

            Cache::forget($key);

            return ['ok' => true, 'state' => $state];
        });

        if (! $outcome['ok']) {
            return response()->json([
                'success' => false,
                'message' => $outcome['message'],
            ], $outcome['status']);
        }

        $state = $outcome['state'];
        $user = User::query()->with(['campus', 'faculty.homeCampus'])->find((int) $state['user_id']);
        if ($user === null || ! $user->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'This account is inactive or unavailable.',
            ], 403);
        }

        $this->securityState->clearLoginLockoutState($user, $request, Schema::hasColumn('users', 'locked_until'));

        $deviceName = (string) ($validated['device_name'] ?? $state['device_name'] ?? 'web-client');
        $rememberMe = array_key_exists('remember_me', $validated) && $validated['remember_me'] !== null
            ? (bool) $validated['remember_me']
            : (bool) ($state['remember_me'] ?? false);

        return $this->issueSessionOrTokenResponse($request, $user, $deviceName, $rememberMe);
    }

    public function sendLoginOtp(Request $request): JsonResponse
    {
        if ($captchaFail = $this->verifyAuthCaptchaIfEnabled($request, 'login_otp')) {
            return $captchaFail;
        }

        $validated = $request->validate([
            'identifier' => ['required', 'string', 'max:160'],
            'captcha_token' => ['nullable', 'string', 'max:4096'],
        ]);

        $identifier = trim((string) $validated['identifier']);
        $cooldownKey = 'login_otp_id_cooldown_'.hash('sha256', strtolower($identifier));
        if (! Cache::add($cooldownKey, 1, now()->addSeconds(45))) {
            return response()->json([
                'success' => false,
                'message' => 'An OTP request was submitted recently. Please wait 45 seconds before requesting another.',
            ], 429);
        }

        $genericMessage = 'If an active account matches those details, a 6-digit sign-in OTP has been sent to its registered email address.';
        $user = $this->resolveUserByIdentifier($identifier);
        if (
            $user === null
            || ! $this->canUsePasswordlessEmailOtp($user, $request)
            || trim((string) $user->email) === ''
            || ! Cache::add("login_otp_cooldown_{$user->id}", 1, now()->addSeconds(45))
            || ! $this->consumeHourlyOtpQuota("login_otp_hourly_user_{$user->id}", 10)
        ) {
            return response()->json([
                'success' => true,
                'message' => $genericMessage,
                'data' => [
                    'debug_otp' => null,
                ],
            ]);
        }

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $otpKey = "auth_login_otp_user_{$user->id}";
        $expiresAt = now()->addMinutes(10);
        Cache::put($otpKey, [
            'otp_hash' => Hash::make($otp),
            'attempts' => 0,
            'expires_at' => $expiresAt->getTimestamp(),
        ], $expiresAt);
        Cache::forget("auth_login_otp_attempts_{$user->id}");

        $result = $this->brevoEmailService->sendVerificationOtp($user, $otp, 'LOGIN');
        if (! $result['success']) {
            Cache::forget($otpKey);
            Log::warning("Login OTP delivery failed for user #{$user->id}");

            return response()->json([
                'success' => true,
                'message' => $genericMessage,
                'data' => [
                    'debug_otp' => null,
                ],
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => $genericMessage,
            'data' => [
                'debug_otp' => app()->environment(['local', 'testing']) ? $otp : null,
            ],
        ]);
    }

    public function verifyLoginOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'identifier' => ['required', 'string', 'max:160'],
            'otp' => ['required', 'string', 'digits:6'],
            'device_name' => ['nullable', 'string', 'max:80'],
        ]);

        $user = $this->resolveUserByIdentifier(trim((string) $validated['identifier']));
        if ($user === null || ! $this->canUsePasswordlessEmailOtp($user, $request)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired sign-in OTP.',
            ], 422);
        }

        $cacheKey = "auth_login_otp_user_{$user->id}";
        $outcome = Cache::lock("lock_{$cacheKey}", 5)->block(3, static function () use ($cacheKey, $validated): array {
            $state = Cache::get($cacheKey);
            if (! is_array($state) || empty($state['otp_hash'])) {
                return ['ok' => false, 'status' => 422, 'message' => 'Invalid or expired sign-in OTP.'];
            }

            $expiresAtTs = (int) ($state['expires_at'] ?? 0);
            if ($expiresAtTs > 0 && $expiresAtTs <= now()->getTimestamp()) {
                Cache::forget($cacheKey);

                return ['ok' => false, 'status' => 422, 'message' => 'Invalid or expired sign-in OTP.'];
            }
            $remainingExpiry = $expiresAtTs > 0 ? Carbon::createFromTimestamp($expiresAtTs) : now()->addMinutes(10);

            $attempts = (int) ($state['attempts'] ?? 0);
            if ($attempts >= 5) {
                Cache::forget($cacheKey);

                return ['ok' => false, 'status' => 429, 'message' => 'Too many invalid OTP attempts. Please request a new code.'];
            }

            if (! Hash::check(trim((string) $validated['otp']), (string) $state['otp_hash'])) {
                $state['attempts'] = $attempts + 1;
                if ($state['attempts'] >= 5) {
                    Cache::forget($cacheKey);
                } else {
                    Cache::put($cacheKey, $state, $remainingExpiry);
                }

                return ['ok' => false, 'status' => 422, 'message' => 'Invalid or expired sign-in OTP.'];
            }

            Cache::forget($cacheKey);

            return ['ok' => true];
        });

        if (! $outcome['ok']) {
            return response()->json([
                'success' => false,
                'message' => $outcome['message'],
            ], $outcome['status']);
        }

        $this->securityState->clearLoginLockoutState($user, $request, Schema::hasColumn('users', 'locked_until'));

        $deviceName = (string) ($validated['device_name'] ?? 'web-client');

        return $this->issueSessionOrTokenResponse($request, $user, $deviceName);
    }

    public function changePassword(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $minPasswordLen = max(8, (int) config('auth.min_password_length', 12));
        $validated = $request->validate([
            'current_password' => ['required', 'string', 'max:128'],
            'password' => ['required', 'string', "min:{$minPasswordLen}", 'max:128', 'confirmed', 'different:current_password'],
        ]);

        if (! Hash::check((string) $validated['current_password'], (string) $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Current password is incorrect.',
            ], 422);
        }

        $updates = [
            'password' => Hash::make((string) $validated['password']),
        ];
        if (Schema::hasColumn('users', 'must_change_password')) {
            $updates['must_change_password'] = false;
        }
        if (Schema::hasColumn('users', 'locked_until')) {
            $updates['failed_login_attempts'] = 0;
            $updates['locked_until'] = null;
        }

        $user->forceFill($updates)->save();
        $this->securityState->clearLoginLockoutState($user, $request, false);

        // Revoke all other Sanctum device tokens and DB browser sessions while preserving the current session.
        $currentToken = $user->currentAccessToken();
        $currentTokenId = $currentToken instanceof PersonalAccessToken ? $currentToken->id : null;
        $user->tokens()
            ->when($currentTokenId !== null, fn ($q) => $q->where('id', '!=', $currentTokenId))
            ->delete();
        $currentSessionId = $request->hasSession() ? $request->session()->getId() : null;
        $this->securityState->revokeDatabaseSessionsForUser($user->id, $currentSessionId);
        // Rotate remember_token so previously remembered devices must sign in again after a password change.
        $user->setRememberToken(Str::random(60));
        $user->save();
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }
        $this->clearPendingAuthOtps($user->id);
        \App\Models\UserPasskey::revokeAllForUser($user->id, 'PASSWORD_CHANGED');

        return response()->json([
            'success' => true,
            'message' => 'Password updated. Other active sessions and passkeys have been revoked.',
            'data' => [
                'user' => $this->serializeUser($user->fresh(['campus', 'faculty.homeCampus'])),
            ],
        ]);
    }

    public function sendEmailResetOtp(Request $request): JsonResponse
    {
        if ($captchaFail = $this->verifyAuthCaptchaIfEnabled($request, 'forgot_password')) {
            return $captchaFail;
        }

        $validated = $request->validate([
            'identifier' => ['required', 'string', 'max:160'],
            'captcha_token' => ['nullable', 'string', 'max:4096'],
        ]);

        $identifier = trim((string) $validated['identifier']);
        $cooldownKey = 'pwd_reset_otp_id_cooldown_'.hash('sha256', strtolower($identifier));
        if (! Cache::add($cooldownKey, 1, now()->addSeconds(45))) {
            return response()->json([
                'success' => false,
                'message' => 'An OTP request was submitted recently. Please wait 45 seconds before requesting a new code.',
            ], 429);
        }

        $genericMessage = 'If an active account matches those details, a 6-digit password reset OTP has been sent to its registered email address.';
        $user = $this->resolveUserByIdentifier($identifier);

        if (
            $user === null
            || $user->isSupportOwner()
            || ! $user->is_active
            || trim((string) $user->email) === ''
            || ! Cache::add("pwd_reset_otp_cooldown_{$user->id}", 1, now()->addSeconds(45))
            || ! $this->consumeHourlyOtpQuota("pwd_reset_otp_hourly_user_{$user->id}", 10)
        ) {
            return response()->json([
                'success' => true,
                'message' => $genericMessage,
                'data' => [
                    'debug_otp' => null,
                ],
            ]);
        }

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $otpKey = $this->otpCacheKey($user->id);
        $expiresAt = now()->addMinutes(15);
        Cache::put($otpKey, [
            'otp_hash' => Hash::make($otp),
            'attempts' => 0,
            'expires_at' => $expiresAt->getTimestamp(),
        ], $expiresAt);
        Cache::forget($this->otpAttemptsKey($user->id));

        $result = $this->brevoEmailService->sendPasswordResetOtp($user, $otp);
        if (! $result['success']) {
            Cache::forget($otpKey);
            Log::warning("Password reset OTP delivery failed for user #{$user->id}");

            return response()->json([
                'success' => true,
                'message' => $genericMessage,
                'data' => [
                    'debug_otp' => null,
                ],
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => $genericMessage,
            'data' => [
                'debug_otp' => app()->environment(['local', 'testing']) ? $otp : null,
            ],
        ]);
    }

    public function verifyEmailResetOtp(Request $request): JsonResponse
    {
        $minPasswordLen = max(8, (int) config('auth.min_password_length', 12));
        $validated = $request->validate([
            'identifier' => ['required', 'string', 'max:160'],
            'otp' => ['required', 'string', 'digits:6'],
            'password' => ['required', 'string', "min:{$minPasswordLen}", 'max:128', 'confirmed'],
        ]);

        $user = $this->resolveUserByIdentifier(trim((string) $validated['identifier']));
        if ($user === null || ! $user->is_active || $user->isSupportOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired verification OTP.',
            ], 422);
        }

        $cacheKey = $this->otpCacheKey($user->id);
        $outcome = Cache::lock("lock_{$cacheKey}", 5)->block(3, static function () use ($cacheKey, $validated): array {
            $state = Cache::get($cacheKey);
            if (! is_array($state) || empty($state['otp_hash'])) {
                return ['ok' => false, 'status' => 422, 'message' => 'Invalid or expired verification OTP.'];
            }

            $expiresAtTs = (int) ($state['expires_at'] ?? 0);
            if ($expiresAtTs > 0 && $expiresAtTs <= now()->getTimestamp()) {
                Cache::forget($cacheKey);

                return ['ok' => false, 'status' => 422, 'message' => 'Invalid or expired verification OTP.'];
            }
            $remainingExpiry = $expiresAtTs > 0 ? Carbon::createFromTimestamp($expiresAtTs) : now()->addMinutes(15);

            $attempts = (int) ($state['attempts'] ?? 0);
            if ($attempts >= 5) {
                Cache::forget($cacheKey);

                return ['ok' => false, 'status' => 429, 'message' => 'Too many invalid OTP attempts. Please request a new code.'];
            }

            if (! Hash::check(trim((string) $validated['otp']), (string) $state['otp_hash'])) {
                $state['attempts'] = $attempts + 1;
                if ($state['attempts'] >= 5) {
                    Cache::forget($cacheKey);
                } else {
                    Cache::put($cacheKey, $state, $remainingExpiry);
                }

                return ['ok' => false, 'status' => 422, 'message' => 'Invalid or expired verification OTP.'];
            }

            Cache::forget($cacheKey);

            return ['ok' => true];
        });

        if (! $outcome['ok']) {
            return response()->json([
                'success' => false,
                'message' => $outcome['message'],
            ], $outcome['status']);
        }

        $user->update(['password' => Hash::make((string) $validated['password'])]);
        if (Schema::hasColumn('users', 'must_change_password')) {
            $user->forceFill(['must_change_password' => false])->save();
        }
        $this->securityState->clearLoginLockoutState($user, $request, Schema::hasColumn('users', 'locked_until'));
        $this->clearPendingAuthOtps($user->id);
        $user->tokens()->delete();
        \App\Models\UserPasskey::revokeAllForUser($user->id, 'PASSWORD_RESET_EMAIL');
        $this->securityState->revokeDatabaseSessionsForUser($user->id);
        $user->setRememberToken(Str::random(60));
        $user->save();
        $this->clearPendingAuthOtps($user->id);

        return response()->json([
            'success' => true,
            'message' => 'Password updated successfully. You can now sign in with your new password.',
        ]);
    }

    public function phoneLookup(Request $request): JsonResponse
    {
        if ($captchaFail = $this->verifyAuthCaptchaIfEnabled($request, 'phone_lookup')) {
            return $captchaFail;
        }

        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'captcha_token' => ['nullable', 'string', 'max:4096'],
        ]);

        $rawPhone = trim((string) $validated['phone']);
        $digits = preg_replace('/\D+/', '', $rawPhone) ?: '';
        if (strlen($digits) < 10) {
            return response()->json([
                'success' => false,
                'message' => 'Please enter your registered 10-digit mobile number to request an SMS OTP.',
            ], 422);
        }

        // Uniform per-E.164-phone-hash cooldown (applies identically to registered and
        // unregistered numbers; prevents prefix bypasses without cross-country collisions).
        $submittedE164 = $this->firebasePhoneService->normalizePhone($rawPhone);
        $allowedPrefixes = array_values(array_filter(array_map(
            static fn (mixed $p): string => trim((string) $p),
            (array) config('services.firebase.allowed_sms_prefixes', [])
        )));
        if ($allowedPrefixes !== []) {
            $prefixAllowed = false;
            foreach ($allowedPrefixes as $prefix) {
                $normalizedPrefix = str_starts_with($prefix, '+') ? $prefix : '+'.$prefix;
                if (str_starts_with($submittedE164, $normalizedPrefix)) {
                    $prefixAllowed = true;
                    break;
                }
            }
            if (! $prefixAllowed) {
                return response()->json([
                    'success' => false,
                    'message' => 'Mobile SMS verification is only enabled for supported country codes. Please use email OTP instead.',
                ], 422);
            }
        }

        $phoneHash = hash('sha256', $submittedE164);
        if (! Cache::add("phone_lookup_cooldown_{$phoneHash}", 1, now()->addSeconds(60))) {
            return response()->json([
                'success' => false,
                'message' => 'A mobile verification request was submitted recently. Please wait 60 seconds before trying again.',
            ], 429);
        }

        // Always return the same generic 200 shape using only the submitted phone
        // so callers cannot enumerate whether a mobile number is registered or active.
        return response()->json([
            'success' => true,
            'message' => 'If an active account is linked to this mobile number, mobile verification is ready.',
            'data' => [
                'masked_phone' => $this->maskPhone($submittedE164),
                'firebase_phone_ready' => $this->fcmService->isPhoneAuthConfigured(),
                'firebase' => $this->publicFirebaseConfig(),
            ],
        ]);
    }

    public function resetPasswordWithFirebasePhone(Request $request): JsonResponse
    {
        $minPasswordLen = max(8, (int) config('auth.min_password_length', 12));
        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'firebase_id_token' => ['required', 'string', 'min:20', 'max:4096'],
            'password' => ['required', 'string', "min:{$minPasswordLen}", 'max:128', 'confirmed'],
        ]);

        $rawPhone = trim((string) $validated['phone']);
        $digits = preg_replace('/\D+/', '', $rawPhone) ?: '';
        $phoneMatches = strlen($digits) >= 10
            ? $this->resolveUsersByPhone($rawPhone, excludeSupportOwner: true, activeOnly: true)
            : collect();
        if ($phoneMatches->count() > 1) {
            Log::warning('phone_reset_ambiguous_duplicate_phone', ['match_count' => $phoneMatches->count()]);

            return response()->json([
                'success' => false,
                'message' => 'Multiple active accounts share this mobile number. Please reset using email OTP or contact Super Admin.',
            ], 422);
        }
        $user = $phoneMatches->first();
        if ($user === null || ! $user->is_active || $user->isSupportOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'Unable to verify this mobile reset request. Please request a fresh SMS OTP.',
            ], 422);
        }

        $tokenHash = hash('sha256', trim((string) $validated['firebase_id_token']));
        $replayKey = "fb_phone_reset_used_{$tokenHash}";
        if (Cache::has($replayKey)) {
            return response()->json([
                'success' => false,
                'message' => 'This verification token has already been used. Please request a fresh SMS OTP.',
            ], 422);
        }

        $registeredPhone = trim((string) ($user->phone ?: $user->faculty?->phone ?: ''));
        $verified = $this->firebasePhoneService->verifyIdToken((string) $validated['firebase_id_token']);

        if (! $verified['valid'] || empty($verified['phone_number'])) {
            return response()->json([
                'success' => false,
                'message' => $verified['error'] ?? 'Firebase phone verification failed.',
            ], 422);
        }

        $expectedE164 = $this->firebasePhoneService->normalizePhone($registeredPhone);
        $submittedE164 = $this->firebasePhoneService->normalizePhone($rawPhone);
        $verifiedE164 = $this->firebasePhoneService->normalizePhone((string) $verified['phone_number']);

        if (
            $expectedE164 === ''
            || $submittedE164 === ''
            || $verifiedE164 === ''
            || ! hash_equals($expectedE164, $verifiedE164)
            || ! hash_equals($submittedE164, $verifiedE164)
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Verified Firebase mobile number does not match this account.',
            ], 422);
        }

        if (! Cache::add($replayKey, 1, now()->addHours(2))) {
            return response()->json([
                'success' => false,
                'message' => 'This verification token has already been used. Please request a fresh SMS OTP.',
            ], 422);
        }

        $user->update(['password' => Hash::make((string) $validated['password'])]);
        if (Schema::hasColumn('users', 'must_change_password')) {
            $user->forceFill(['must_change_password' => false])->save();
        }
        $this->securityState->clearLoginLockoutState($user, $request, Schema::hasColumn('users', 'locked_until'));
        $this->clearPendingAuthOtps($user->id);
        $user->tokens()->delete();
        \App\Models\UserPasskey::revokeAllForUser($user->id, 'PASSWORD_RESET_PHONE');
        $this->securityState->revokeDatabaseSessionsForUser($user->id);
        $user->setRememberToken(Str::random(60));
        $user->save();

        return response()->json([
            'success' => true,
            'message' => 'Password reset verified via Mobile SMS OTP. Please sign in.',
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user()->loadMissing(['campus', 'faculty.homeCampus']);

        return response()->json([
            'success' => true,
            'data' => [
                'user' => $this->serializeUser($user),
            ],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()?->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json([
            'success' => true,
            'message' => 'Logged out.',
        ]);
    }

    public function completeLoginSession(Request $request, User $user, string $deviceName, bool $enforceMfa = true, bool $rememberMe = false): JsonResponse
    {
        if ($enforceMfa) {
            $hasSecurityCols = Schema::hasColumn('users', 'locked_until');
            $adminRequiresMfa = (bool) config('auth.admin_require_mfa', false)
                && ($user->isSuperAdmin() || $user->role === UserRole::ACADEMIC_HEAD);
            $distributedStepUp = $this->securityState->requiresDistributedStepUp($user);
            $requiresOtp = ($hasSecurityCols && ((bool) ($user->two_factor_otp_enabled ?? false) || $adminRequiresMfa))
                || $distributedStepUp;

            if ($requiresOtp) {
                return $this->issueTwoFactorChallenge($user, $deviceName, $distributedStepUp, $rememberMe);
            }
        }

        return $this->issueSessionOrTokenResponse($request, $user, $deviceName, $rememberMe);
    }

    private function issueSessionOrTokenResponse(Request $request, User $user, string $deviceName, bool $rememberMe = false): JsonResponse
    {
        if ($request->hasSession()) {
            // Only allow persistent remember-me sessions for field/teaching roles (never executive/CA/owner/super-admin accounts).
            $allowRemember = $rememberMe && ! $user->isSuperAdmin() && in_array($user->role, [
                UserRole::TEACHER,
                UserRole::FLOOR_INCHARGE,
                UserRole::BUILDING_INCHARGE,
                UserRole::SCHEDULER,
            ], true);
            Auth::guard('web')->login($user, $allowRemember);
            $request->session()->regenerate();
            \App\SupportDesk\Services\SupportAnalyticsService::recordLoginEvent($request, $user, 'cookie');

            return response()->json([
                'success' => true,
                'data' => [
                    'auth_mode' => 'cookie',
                    'remembered' => $allowRemember,
                    'token' => null,
                    'user' => $this->serializeUser($user),
                ],
            ]);
        }

        $token = $user->createToken($deviceName, array_merge([$user->role->value], $user->resolvedPermissions()))->plainTextToken;
        \App\SupportDesk\Services\SupportAnalyticsService::recordLoginEvent($request, $user, 'bearer');

        return response()->json([
            'success' => true,
            'data' => [
                'auth_mode' => 'bearer',
                'token' => $token,
                'user' => $this->serializeUser($user),
            ],
        ]);
    }

    public function subscribePush(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => ['nullable', 'url', 'max:1000'],
            'fcm_token' => ['nullable', 'string', 'max:512'],
            'keys.p256dh' => ['nullable', 'string', 'max:512'],
            'keys.auth' => ['nullable', 'string', 'max:512'],
            'content_encoding' => ['nullable', 'string', 'max:32'],
        ]);

        $fcmToken = trim((string) ($validated['fcm_token'] ?? ''));
        $endpoint = trim((string) ($validated['endpoint'] ?? ''));

        if ($fcmToken !== '' && $endpoint === '') {
            $endpoint = 'https://fcm.googleapis.com/fcm/send/'.$fcmToken;
        }

        if ($endpoint === '') {
            return response()->json([
                'success' => false,
                'message' => 'Either Web Push endpoint or FCM device token is required.',
            ], 422);
        }

        if (! WebPushService::isAllowedPushEndpoint($endpoint, resolveDns: false)) {
            return response()->json([
                'success' => false,
                'message' => 'Push subscription endpoint must use HTTPS on a supported browser push service.',
            ], 422);
        }

        $userId = (int) $request->user()->id;
        $subscription = PushSubscription::query()->updateOrCreate(
            ['endpoint_hash' => hash('sha256', $userId.'|'.$endpoint)],
            [
                'user_id' => $userId,
                'endpoint' => $endpoint,
                'public_key' => $fcmToken !== '' ? $fcmToken : ($validated['keys']['p256dh'] ?? null),
                'auth_token' => $validated['keys']['auth'] ?? null,
                'content_encoding' => $fcmToken !== '' ? 'fcm' : ($validated['content_encoding'] ?? 'aes128gcm'),
                'user_agent' => substr((string) $request->userAgent(), 0, 255),
                'last_used_at' => now(),
            ],
        );

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $subscription->id,
                'mode' => $subscription->content_encoding,
            ],
        ], 201);
    }

    public function unsubscribePush(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => ['nullable', 'string', 'max:1000'],
            'fcm_token' => ['nullable', 'string', 'max:512'],
        ]);

        $userId = (int) $request->user()->id;
        $endpoint = trim((string) ($validated['endpoint'] ?? ''));
        $fcmToken = trim((string) ($validated['fcm_token'] ?? ''));
        if ($endpoint === '' && $fcmToken !== '') {
            $endpoint = "https://fcm.googleapis.com/fcm/send/{$fcmToken}";
        }

        if ($endpoint !== '') {
            PushSubscription::query()
                ->where('user_id', $userId)
                ->where('endpoint_hash', hash('sha256', $userId.'|'.$endpoint))
                ->delete();
        } else {
            $ua = substr((string) $request->userAgent(), 0, 255);
            PushSubscription::query()
                ->where('user_id', $userId)
                ->when($ua !== '', fn ($q) => $q->where('user_agent', $ua))
                ->delete();
        }

        return response()->json([
            'success' => true,
            'message' => 'Device push subscription cleared.',
        ]);
    }

    private function verifyAuthCaptchaIfEnabled(Request $request, string $action): ?JsonResponse
    {
        $captcha = app(\App\SupportDesk\Services\SupportCaptchaService::class);
        if (! $captcha->isAuthEnabled() || (! $captcha->isEnabled() && ! $captcha->isRequired())) {
            return null;
        }

        $token = is_string($request->input('captcha_token')) ? $request->input('captcha_token') : null;
        if (! $captcha->verifyForAction($token, $action, $request->ip())) {
            return response()->json([
                'success' => false,
                'code' => 'CAPTCHA_FAILED',
                'message' => 'Security verification failed. Please refresh the page and try again.',
            ], 422);
        }

        return null;
    }

    public function testPush(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user()->loadMissing(['faculty.user.pushSubscriptions', 'pushSubscriptions']);
        $today = now('Asia/Kolkata')->toDateString();
        $targetUrl = match (true) {
            $user->isTeacher() => '/teacher',
            $user->isFloorIncharge() || $user->isBuildingIncharge() => '/floor',
            $user->isCaAccounts() => '/ca',
            $user->hasPermission('audit_alerts') => '/analytics',
            $user->hasPermission('ocs_scheduler') => '/ocs',
            default => '/profile',
        };

        $result = $this->notificationService->notifyChange(
            faculty: $user->faculty,
            targetUser: $user,
            scheduleDate: $today,
            eventType: 'PUSH_TEST',
            eventLabel: 'Push Verification',
            title: 'PCP Device Alert Active',
            reason: 'Device push notification & change-audit channel verified',
            changes: [
                ['field' => 'Device Status', 'old' => 'Pending', 'new' => 'Subscribed (VAPID Web Push Ready)'],
                ['field' => 'Account', 'old' => '—', 'new' => $user->email],
            ],
            actor: $user,
            targetUrl: $targetUrl,
            sync: true,
        );

        $status = $result['delivery_status'] ?? 'IN_APP_READY';
        $message = match ($status) {
            'SENT' => 'Mobile Web Push alert delivered to your subscribed device(s).',
            'FAILED' => 'Device push delivery failed: '.($result['delivery_error'] ?? 're-enable Mobile Push on your device.'),
            default => 'Alert saved in your Notification Bell. Enable Mobile Push on this device for lock-screen alerts.',
        };

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => [
                'delivery_status' => $status,
                'delivery_error' => $result['delivery_error'] ?? null,
            ],
        ]);
    }

    private function resolveUserByIdentifier(string $identifier): ?User
    {
        if ($identifier === '') {
            return null;
        }

        $user = User::query()
            ->with(['campus', 'faculty.homeCampus'])
            ->whereRaw('LOWER(email) = ?', [strtolower($identifier)])
            ->first();

        if ($user !== null) {
            return $user;
        }

        $faculty = Faculty::query()
            ->with('user.campus')
            ->whereRaw('UPPER(faculty_code) = ?', [strtoupper($identifier)])
            ->first();

        if ($faculty?->user !== null) {
            return $faculty->user->loadMissing(['campus', 'faculty.homeCampus']);
        }

        return $this->resolveUserByPhone($identifier);
    }

    private function resolveLoginCandidate(string $identifier, string $password): ?User
    {
        if ($identifier === '') {
            return null;
        }

        $user = User::query()
            ->with(['campus', 'faculty.homeCampus'])
            ->whereRaw('LOWER(email) = ?', [strtolower($identifier)])
            ->first();

        if ($user !== null) {
            return $user;
        }

        $faculty = Faculty::query()
            ->with('user.campus')
            ->whereRaw('UPPER(faculty_code) = ?', [strtoupper($identifier)])
            ->first();

        if ($faculty?->user !== null) {
            return $faculty->user->loadMissing(['campus', 'faculty.homeCampus']);
        }

        $candidates = $this->resolveUsersByPhone($identifier);
        if ($candidates->isEmpty()) {
            return null;
        }
        if ($candidates->count() === 1) {
            return $candidates->first();
        }

        $activeMatch = $candidates->first(
            static fn (User $candidate): bool => $candidate->is_active && Hash::check($password, (string) $candidate->password)
        );
        if ($activeMatch !== null) {
            return $activeMatch;
        }

        $anyMatch = $candidates->first(
            static fn (User $candidate): bool => Hash::check($password, (string) $candidate->password)
        );

        return $anyMatch ?? $candidates->first();
    }

    private function resolveUserByPhoneOrCode(string $input): ?User
    {
        $byPhone = $this->resolveUserByPhone($input);
        if ($byPhone !== null) {
            return $byPhone;
        }

        $faculty = Faculty::query()
            ->with('user.campus')
            ->whereRaw('UPPER(faculty_code) = ?', [strtoupper($input)])
            ->first();

        return $faculty?->user?->loadMissing(['campus', 'faculty.homeCampus']);
    }

    private function resolveUserByPhone(
        string $raw,
        bool $excludeSupportOwner = false,
        bool $activeOnly = false,
    ): ?User {
        return $this->resolveUsersByPhone($raw, $excludeSupportOwner, $activeOnly)->first();
    }

    /**
     * @return Collection<int, User>
     */
    private function resolveUsersByPhone(
        string $raw,
        bool $excludeSupportOwner = false,
        bool $activeOnly = false,
    ): Collection {
        $targetE164 = $this->firebasePhoneService->normalizePhone($raw);
        $last10 = $this->firebasePhoneService->lastTenDigits($raw);
        if ($targetE164 === '' || strlen($last10) < 10) {
            return collect();
        }

        $candidates = [$targetE164, ltrim($targetE164, '+')];
        if (str_starts_with($targetE164, '+91')) {
            $candidates[] = $last10;
            $candidates[] = '0'.$last10;
        }
        $candidates = array_values(array_unique($candidates));

        $applyUserFilters = static function ($query) use ($excludeSupportOwner, $activeOnly): void {
            if ($activeOnly) {
                $query->where('is_active', true);
            }
            if ($excludeSupportOwner) {
                $query->where('role', '!=', UserRole::PLATFORM_OWNER->value);
            }
        };

        // Fast path: indexed exact candidate match first; fall back to normalized LIKE scan only if empty.
        $directQuery = User::query()
            ->with(['campus', 'faculty.homeCampus'])
            ->whereIn('phone', $candidates);
        $applyUserFilters($directQuery);
        $directUsers = $directQuery->get()->filter(
            fn (User $u): bool => $this->firebasePhoneService->normalizePhone((string) ($u->phone ?? '')) === $targetE164
        );

        if ($directUsers->isEmpty()) {
            $directFallback = User::query()
                ->with(['campus', 'faculty.homeCampus'])
                ->whereRaw("REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '(', ''), ')', '') LIKE ?", ['%'.$last10]);
            $applyUserFilters($directFallback);
            $directUsers = $directFallback->get()->filter(
                fn (User $u): bool => $this->firebasePhoneService->normalizePhone((string) ($u->phone ?? '')) === $targetE164
            );
        }

        $facultyQuery = Faculty::query()
            ->with('user.campus')
            ->whereIn('phone', $candidates)
            ->whereNotNull('user_id');
        if ($activeOnly || $excludeSupportOwner) {
            $facultyQuery->whereHas('user', $applyUserFilters);
        }
        $facultyUsers = $facultyQuery->get()
            ->filter(fn (Faculty $f): bool => $this->firebasePhoneService->normalizePhone((string) ($f->phone ?? '')) === $targetE164)
            ->map(static fn (Faculty $f): ?User => $f->user?->loadMissing(['campus', 'faculty.homeCampus']))
            ->filter();

        if ($facultyUsers->isEmpty()) {
            $facultyFallback = Faculty::query()
                ->with('user.campus')
                ->whereRaw("REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '(', ''), ')', '') LIKE ?", ['%'.$last10])
                ->whereNotNull('user_id');
            if ($activeOnly || $excludeSupportOwner) {
                $facultyFallback->whereHas('user', $applyUserFilters);
            }
            $facultyUsers = $facultyFallback->get()
                ->filter(fn (Faculty $f): bool => $this->firebasePhoneService->normalizePhone((string) ($f->phone ?? '')) === $targetE164)
                ->map(static fn (Faculty $f): ?User => $f->user?->loadMissing(['campus', 'faculty.homeCampus']))
                ->filter();
        }

        return $directUsers
            ->concat($facultyUsers)
            ->unique('id')
            ->sortBy(static fn (User $u): array => [
                $u->is_active ? 0 : 1,
                $u->role === UserRole::PLATFORM_OWNER ? 1 : 0,
                $u->id,
            ])
            ->values();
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
            'app_check_site_key' => config('services.firebase.app_check_site_key') ?: null,
            'app_check_provider' => (string) config('services.firebase.app_check_provider', 'recaptcha_v3'),
        ];
    }

    private function otpCacheKey(int $userId): string
    {
        return "pwd_reset_otp_user_{$userId}";
    }

    private function otpAttemptsKey(int $userId): string
    {
        return "pwd_reset_attempts_user_{$userId}";
    }

    private function consumeHourlyOtpQuota(string $key, int $maxPerHour): bool
    {
        return (bool) Cache::lock("lock_{$key}", 5)->block(3, function () use ($key, $maxPerHour): bool {
            $count = (int) Cache::get($key, 0);
            if ($count >= $maxPerHour) {
                return false;
            }
            if ($count === 0) {
                Cache::put($key, 1, now()->addHour());
            } else {
                Cache::increment($key);
            }

            return true;
        });
    }

    private function canUsePasswordlessEmailOtp(User $user, Request $request): bool
    {
        if (! $user->is_active || $user->isSupportOwner()) {
            return false;
        }
        // Prevent passwordless email OTP from bypassing password, 2FA, privileged MFA, or lockouts.
        if (
            $user->isSuperAdmin()
            || $user->role === UserRole::ADMIN_HEAD
            || $user->role === UserRole::ACADEMIC_HEAD
            || $user->hasPermission('user_access_management', 'mailbox_management', 'ca_payroll_approval')
        ) {
            return false;
        }
        $hasSecurityCols = Schema::hasColumn('users', 'locked_until');
        if ($hasSecurityCols && (bool) ($user->two_factor_otp_enabled ?? false)) {
            return false;
        }
        if ($this->securityState->requiresDistributedStepUp($user)) {
            return false;
        }
        if ($this->securityState->activeLoginLockUntil($user, $request, $hasSecurityCols) !== null) {
            return false;
        }

        return true;
    }

    private function clearPendingAuthOtps(int $userId): void
    {
        Cache::forget("auth_login_otp_user_{$userId}");
        Cache::forget("auth_login_otp_attempts_{$userId}");
        Cache::forget($this->otpCacheKey($userId));
        Cache::forget($this->otpAttemptsKey($userId));

        $active2faKey = "auth_2fa_active_user_{$userId}";
        $prevChallenge = Cache::get($active2faKey);
        if (is_string($prevChallenge) && $prevChallenge !== '') {
            Cache::forget("auth_2fa_challenge_{$prevChallenge}");
        }
        Cache::forget($active2faKey);
    }

    private function maskEmail(string $email): string
    {
        $parts = explode('@', $email);
        $name = $parts[0] ?? '';
        $domain = $parts[1] ?? '';
        if (strlen($name) <= 2) {
            return substr($name, 0, 1).'*@'.$domain;
        }

        return substr($name, 0, 1).str_repeat('*', max(1, strlen($name) - 2)).substr($name, -1).'@'.$domain;
    }

    private function maskPhone(string $phone): string
    {
        $trimmed = trim($phone);
        $digits = preg_replace('/[^0-9]/', '', $trimmed) ?? '';
        if (strlen($digits) < 4) {
            return '******';
        }
        $last4 = substr($digits, -4);
        if (str_starts_with($trimmed, '+91') || strlen($digits) === 10) {
            return '+91 ******'.$last4;
        }
        if (str_starts_with($trimmed, '+') && strlen($digits) > 10) {
            return '+'.substr($digits, 0, strlen($digits) - 10).' ******'.$last4;
        }

        return '+******'.$last4;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeUser(User $user): array
    {
        $user->loadMissing(['campus', 'assignedBuilding', 'assignedBuildings.campus', 'assignedRooms.building', 'faculty.homeCampus']);
        $assignedBuildings = $user->assignedBuildings->map(fn ($b): array => [
            'id' => $b->id,
            'campus_id' => $b->campus_id,
            'campus_code' => $b->campus?->code,
            'code' => $b->code,
            'name' => $b->name,
        ])->values()->all();
        if ($assignedBuildings === [] && $user->assignedBuilding !== null) {
            $assignedBuildings = [[
                'id' => $user->assignedBuilding->id,
                'campus_id' => $user->assignedBuilding->campus_id,
                'campus_code' => null,
                'code' => $user->assignedBuilding->code,
                'name' => $user->assignedBuilding->name,
            ]];
        }

        $dob = $user->date_of_birth ?? $user->faculty?->date_of_birth;
        $todayMd = now('Asia/Kolkata')->format('m-d');
        $wingIds = $user->wingRestrictedCampusIds();

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'avatar_url' => $user->avatar_data ?: null,
            'is_birthday_today' => $dob !== null && $dob->format('m-d') === $todayMd,
            'birth_day_label' => $dob?->format('d M'),
            'role' => $user->role->value,
            'role_label' => $user->role->label(),
            'is_super_admin' => $user->isSuperAdmin(),
            'must_change_password' => (bool) ($user->must_change_password ?? false),
            'two_factor_otp_enabled' => (bool) ($user->two_factor_otp_enabled ?? false),
            'visibility_mode' => $user->isGlobalVisibility() ? 'GLOBAL' : 'WING_SCOPED',
            'visible_campus_ids' => $user->visibleCampusIds(),
            'wing_restricted_campus_id' => ($wingIds !== null && count($wingIds) === 1) ? $wingIds[0] : null,
            'wing_restricted_campus_ids' => $wingIds,
            'permissions' => $user->resolvedPermissions(),
            'campus' => $user->campus ? [
                'id' => $user->campus->id,
                'code' => $user->campus->code,
                'name' => $user->campus->name,
            ] : null,
            'assigned_building' => $user->assignedBuilding ? [
                'id' => $user->assignedBuilding->id,
                'code' => $user->assignedBuilding->code,
                'name' => $user->assignedBuilding->name,
            ] : null,
            'assigned_buildings' => $assignedBuildings,
            'assigned_building_ids' => $user->assignedBuildingIds(),
            'assigned_floor' => $user->assigned_floor,
            'assigned_floors' => $user->assignedFloorLabels(),
            'assigned_room_ids' => $user->assignedRoomIds(),
            'assigned_rooms' => $user->relationLoaded('assignedRooms')
                ? $user->assignedRooms->map(fn ($r): array => [
                    'id' => $r->id,
                    'campus_id' => $r->campus_id,
                    'building_id' => $r->building_id,
                    'building_code' => $r->building?->code,
                    'room_no' => $r->room_no,
                    'room_type' => $r->room_type,
                    'floor_label' => $r->floor_label,
                ])->values()->all()
                : [],
            'faculty' => $user->faculty ? [
                'id' => $user->faculty->id,
                'emp_code' => $user->faculty->emp_code,
                'faculty_code' => $user->faculty->faculty_code,
                'name' => $user->faculty->name,
                'subject' => $user->faculty->subject,
                'home_campus_code' => $user->faculty->homeCampus?->code,
            ] : null,
        ];
    }
}
