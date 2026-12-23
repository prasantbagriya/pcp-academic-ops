<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Models\Faculty;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\BrevoEmailService;
use App\Services\DualNotificationService;
use App\Services\FcmNotificationService;
use App\Services\FirebasePhoneAuthService;
use App\Services\WebPushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class AuthController extends Controller
{
    public function __construct(
        private readonly BrevoEmailService $brevoEmailService,
        private readonly FirebasePhoneAuthService $firebasePhoneService,
        private readonly FcmNotificationService $fcmService,
        private readonly DualNotificationService $notificationService,
        private readonly WebPushService $webPushService,
    ) {}

    public function clientConfig(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'firebase' => $this->publicFirebaseConfig(),
                'phone_auth_ready' => $this->fcmService->isPhoneAuthConfigured(),
                'fcm_v1_ready' => $this->fcmService->isFcmConfigured(),
                'web_push_ready' => $this->webPushService->isConfigured(),
                'email_otp_ready' => $this->brevoEmailService->isConfigured(),
            ],
        ]);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $identifier = trim($request->validated('identifier'));
        $password = (string) $request->validated('password');
        $deviceName = (string) ($request->validated('device_name') ?: 'web-client');

        $user = $this->resolveLoginCandidate($identifier, $password);
        $hasSecurityCols = Schema::hasColumn('users', 'locked_until');

        if ($user !== null && $hasSecurityCols && $user->locked_until !== null && $user->locked_until->isFuture()) {
            $minsLeft = max(1, (int) ceil(now()->diffInSeconds($user->locked_until) / 60));

            return response()->json([
                'success' => false,
                'code' => 'ACCOUNT_LOCKED',
                'message' => "Account temporarily locked due to repeated failed sign-in attempts. Try again in {$minsLeft} minute(s) or reset your password.",
                'data' => [
                    'locked_until' => $user->locked_until->toIso8601String(),
                    'retry_after_minutes' => $minsLeft,
                ],
            ], 423);
        }

        if ($user === null || ! Hash::check($password, (string) $user->password)) {
            if ($user !== null && $hasSecurityCols) {
                $attempts = (int) ($user->failed_login_attempts ?? 0) + 1;
                if ($attempts >= 5) {
                    $lockedUntil = now()->addMinutes(15);
                    $user->forceFill([
                        'failed_login_attempts' => 0,
                        'locked_until' => $lockedUntil,
                    ])->save();
                    $this->notifyOwnerOfLockout($user, $request);

                    return response()->json([
                        'success' => false,
                        'code' => 'ACCOUNT_LOCKED',
                        'message' => 'Account locked for 15 minutes after 5 failed sign-in attempts. Administrators have been alerted.',
                        'data' => [
                            'locked_until' => $lockedUntil->toIso8601String(),
                            'retry_after_minutes' => 15,
                        ],
                    ], 423);
                }

                $user->forceFill(['failed_login_attempts' => $attempts])->save();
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

        if ($hasSecurityCols && ((int) ($user->failed_login_attempts ?? 0) > 0 || $user->locked_until !== null)) {
            $user->forceFill([
                'failed_login_attempts' => 0,
                'locked_until' => null,
            ])->save();
        }

        if (
            $hasSecurityCols
            && (bool) ($user->two_factor_otp_enabled ?? false)
            && trim((string) $user->email) !== ''
        ) {
            $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $challengeToken = Str::random(48);
            Cache::put("auth_2fa_challenge_{$challengeToken}", [
                'user_id' => $user->id,
                'otp' => $otp,
                'device_name' => $deviceName,
                'attempts' => 0,
            ], now()->addMinutes(10));

            $sendResult = $this->brevoEmailService->sendVerificationOtp($user, $otp, 'TWO_FACTOR');
            if (! $sendResult['success']) {
                Cache::forget("auth_2fa_challenge_{$challengeToken}");

                return response()->json([
                    'success' => false,
                    'message' => 'Two-factor verification code could not be delivered. Please try again shortly.',
                ], 502);
            }

            return response()->json([
                'success' => true,
                'message' => 'Verification OTP sent to '.$this->maskEmail((string) $user->email).'.',
                'data' => [
                    'requires_2fa' => true,
                    'challenge_token' => $challengeToken,
                    'masked_email' => $this->maskEmail((string) $user->email),
                    'debug_otp' => app()->environment(['local', 'testing']) ? $otp : null,
                ],
            ]);
        }

        $token = $user->createToken($deviceName, array_merge([$user->role->value], $user->resolvedPermissions()))->plainTextToken;

        return response()->json([
            'success' => true,
            'data' => [
                'token' => $token,
                'user' => $this->serializeUser($user),
            ],
        ]);
    }

    public function verifyTwoFactorLoginOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'challenge_token' => ['required', 'string', 'min:20', 'max:128'],
            'otp' => ['required', 'string', 'digits:6'],
            'device_name' => ['nullable', 'string', 'max:80'],
        ]);

        $key = 'auth_2fa_challenge_'.trim((string) $validated['challenge_token']);
        $state = Cache::get($key);
        if (! is_array($state) || empty($state['user_id']) || empty($state['otp'])) {
            return response()->json([
                'success' => false,
                'message' => 'Verification session expired. Please sign in again.',
            ], 422);
        }

        $attempts = (int) ($state['attempts'] ?? 0);
        if ($attempts >= 5) {
            Cache::forget($key);

            return response()->json([
                'success' => false,
                'message' => 'Too many incorrect verification codes. Please sign in again.',
            ], 429);
        }

        if (! hash_equals((string) $state['otp'], trim((string) $validated['otp']))) {
            $state['attempts'] = $attempts + 1;
            Cache::put($key, $state, now()->addMinutes(10));

            return response()->json([
                'success' => false,
                'message' => 'Incorrect 6-digit verification code.',
            ], 422);
        }

        Cache::forget($key);
        $user = User::query()->with(['campus', 'faculty.homeCampus'])->find((int) $state['user_id']);
        if ($user === null || ! $user->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'This account is inactive or unavailable.',
            ], 403);
        }

        if (Schema::hasColumn('users', 'locked_until')) {
            $user->forceFill([
                'failed_login_attempts' => 0,
                'locked_until' => null,
            ])->save();
        }

        $deviceName = (string) ($validated['device_name'] ?? $state['device_name'] ?? 'web-client');
        $token = $user->createToken($deviceName, array_merge([$user->role->value], $user->resolvedPermissions()))->plainTextToken;

        return response()->json([
            'success' => true,
            'data' => [
                'token' => $token,
                'user' => $this->serializeUser($user),
            ],
        ]);
    }

    public function sendLoginOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'identifier' => ['required', 'string', 'max:160'],
        ]);

        $user = $this->resolveUserByIdentifier(trim((string) $validated['identifier']));
        if ($user === null || $user->isSupportOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'No active account found with that email, faculty code, or mobile number.',
            ], 404);
        }

        if (! $user->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'This account is inactive. Please contact Academic Head.',
            ], 403);
        }

        if (trim((string) $user->email) === '') {
            return response()->json([
                'success' => false,
                'message' => 'No email address is registered for this account. Please sign in with your password.',
            ], 422);
        }

        $cooldownKey = "login_otp_cooldown_{$user->id}";
        if (! Cache::add($cooldownKey, 1, now()->addSeconds(45))) {
            return response()->json([
                'success' => false,
                'message' => 'An OTP was already sent recently. Please wait 45 seconds before requesting another.',
            ], 429);
        }

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        Cache::put("auth_login_otp_user_{$user->id}", $otp, now()->addMinutes(10));
        Cache::put("auth_login_otp_attempts_{$user->id}", 0, now()->addMinutes(10));

        $result = $this->brevoEmailService->sendVerificationOtp($user, $otp, 'LOGIN');
        if (! $result['success']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
            ], 502);
        }

        return response()->json([
            'success' => true,
            'message' => '6-digit sign-in OTP sent to '.$this->maskEmail((string) $user->email).'.',
            'data' => [
                'masked_email' => $this->maskEmail((string) $user->email),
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
        if ($user === null || ! $user->is_active || $user->isSupportOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'No active account found for that identifier.',
            ], 404);
        }

        $cacheKey = "auth_login_otp_user_{$user->id}";
        $attemptsKey = "auth_login_otp_attempts_{$user->id}";
        $storedOtp = Cache::get($cacheKey);
        $attempts = (int) Cache::get($attemptsKey, 0);

        if (! is_string($storedOtp) || $storedOtp === '') {
            return response()->json([
                'success' => false,
                'message' => 'Sign-in OTP has expired or was not requested. Please request a new code.',
            ], 422);
        }

        if ($attempts >= 5) {
            Cache::forget($cacheKey);

            return response()->json([
                'success' => false,
                'message' => 'Too many invalid OTP attempts. Please request a new code.',
            ], 429);
        }

        if (! hash_equals($storedOtp, trim((string) $validated['otp']))) {
            Cache::put($attemptsKey, $attempts + 1, now()->addMinutes(10));

            return response()->json([
                'success' => false,
                'message' => 'Incorrect 6-digit OTP code.',
            ], 422);
        }

        Cache::forget($cacheKey);
        Cache::forget($attemptsKey);

        if (Schema::hasColumn('users', 'locked_until')) {
            $user->forceFill([
                'failed_login_attempts' => 0,
                'locked_until' => null,
            ])->save();
        }

        $deviceName = (string) ($validated['device_name'] ?? 'web-client');
        $token = $user->createToken($deviceName, array_merge([$user->role->value], $user->resolvedPermissions()))->plainTextToken;

        return response()->json([
            'success' => true,
            'data' => [
                'token' => $token,
                'user' => $this->serializeUser($user),
            ],
        ]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'current_password' => ['required', 'string', 'max:128'],
            'password' => ['required', 'string', 'min:8', 'max:128', 'confirmed', 'different:current_password'],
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

        return response()->json([
            'success' => true,
            'message' => 'Password updated.',
            'data' => [
                'user' => $this->serializeUser($user->fresh(['campus', 'faculty.homeCampus'])),
            ],
        ]);
    }

    public function sendEmailResetOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'identifier' => ['required', 'string', 'max:160'],
        ]);

        $identifier = trim((string) $validated['identifier']);
        $user = $this->resolveUserByIdentifier($identifier);

        if ($user === null || $user->isSupportOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'No active account found with that email, faculty code, or mobile number.',
            ], 404);
        }

        if (! $user->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'This account is inactive. Please contact Academic Head.',
            ], 403);
        }

        if (trim((string) $user->email) === '') {
            return response()->json([
                'success' => false,
                'message' => 'No email address is registered for this account. Try Mobile OTP reset.',
            ], 422);
        }

        $cooldownKey = "pwd_reset_otp_cooldown_{$user->id}";
        if (! Cache::add($cooldownKey, 1, now()->addSeconds(45))) {
            return response()->json([
                'success' => false,
                'message' => 'An OTP was already sent recently. Please wait 45 seconds before requesting a new code.',
            ], 429);
        }

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        Cache::put($this->otpCacheKey($user->id), $otp, now()->addMinutes(15));
        Cache::put($this->otpAttemptsKey($user->id), 0, now()->addMinutes(15));

        $result = $this->brevoEmailService->sendPasswordResetOtp($user, $otp);
        if (! $result['success']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
            ], 502);
        }

        return response()->json([
            'success' => true,
            'message' => '6-digit verification OTP sent to '.$this->maskEmail((string) $user->email).'.',
            'data' => [
                'masked_email' => $this->maskEmail((string) $user->email),
                'delivery_provider' => $result['provider'],
                'debug_otp' => app()->environment(['local', 'testing']) ? $otp : null,
            ],
        ]);
    }

    public function verifyEmailResetOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'identifier' => ['required', 'string', 'max:160'],
            'otp' => ['required', 'string', 'digits:6'],
            'password' => ['required', 'string', 'min:8', 'max:128', 'confirmed'],
        ]);

        $user = $this->resolveUserByIdentifier(trim((string) $validated['identifier']));
        if ($user === null || ! $user->is_active || $user->isSupportOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'No active account found for that identifier.',
            ], 404);
        }

        $cacheKey = $this->otpCacheKey($user->id);
        $attemptsKey = $this->otpAttemptsKey($user->id);
        $storedOtp = Cache::get($cacheKey);
        $attempts = (int) Cache::get($attemptsKey, 0);

        if (! is_string($storedOtp) || $storedOtp === '') {
            return response()->json([
                'success' => false,
                'message' => 'OTP has expired or was not requested. Please request a new code.',
            ], 422);
        }

        if ($attempts >= 5) {
            Cache::forget($cacheKey);

            return response()->json([
                'success' => false,
                'message' => 'Too many invalid OTP attempts. Please request a new code.',
            ], 429);
        }

        if (! hash_equals($storedOtp, trim((string) $validated['otp']))) {
            Cache::put($attemptsKey, $attempts + 1, now()->addMinutes(15));

            return response()->json([
                'success' => false,
                'message' => 'Incorrect 6-digit OTP code.',
            ], 422);
        }

        $user->update(['password' => Hash::make((string) $validated['password'])]);
        if (Schema::hasColumn('users', 'locked_until')) {
            $user->forceFill([
                'must_change_password' => false,
                'failed_login_attempts' => 0,
                'locked_until' => null,
            ])->save();
        }
        $user->tokens()->delete();
        Cache::forget($cacheKey);
        Cache::forget($attemptsKey);

        return response()->json([
            'success' => true,
            'message' => 'Password updated successfully. You can now sign in with your new password.',
        ]);
    }

    public function phoneLookup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
        ]);

        $rawPhone = trim((string) $validated['phone']);
        $digits = preg_replace('/\D+/', '', $rawPhone) ?: '';
        if (strlen($digits) < 10) {
            return response()->json([
                'success' => false,
                'message' => 'Please enter your registered 10-digit mobile number to request an SMS OTP.',
            ], 422);
        }

        $user = $this->resolveUserByPhone($rawPhone, excludeSupportOwner: true, activeOnly: true);

        if ($user === null || ! $user->is_active || $user->isSupportOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'No active account is linked to that mobile number.',
            ], 404);
        }

        $registeredPhone = trim((string) ($user->phone ?: $user->faculty?->phone ?: ''));
        if ($registeredPhone === '') {
            return response()->json([
                'success' => false,
                'message' => 'No mobile number is registered on this account. Try Email OTP reset.',
            ], 422);
        }

        $e164Phone = $this->firebasePhoneService->normalizePhone($registeredPhone);

        return response()->json([
            'success' => true,
            'message' => 'Registered mobile confirmed. Ready for Mobile SMS OTP.',
            'data' => [
                'masked_phone' => $this->maskPhone($e164Phone),
                'firebase_phone_ready' => $this->fcmService->isPhoneAuthConfigured(),
                'firebase' => $this->publicFirebaseConfig(),
            ],
        ]);
    }

    public function resetPasswordWithFirebasePhone(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'firebase_id_token' => ['required', 'string', 'min:20', 'max:4096'],
            'password' => ['required', 'string', 'min:8', 'max:128', 'confirmed'],
        ]);

        $rawPhone = trim((string) $validated['phone']);
        $digits = preg_replace('/\D+/', '', $rawPhone) ?: '';
        $user = strlen($digits) >= 10 ? $this->resolveUserByPhone($rawPhone, excludeSupportOwner: true, activeOnly: true) : null;
        if ($user === null || ! $user->is_active || $user->isSupportOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'No active account found for that mobile number.',
            ], 404);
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

        $expectedLast10 = $this->firebasePhoneService->lastTenDigits($registeredPhone);
        $verifiedLast10 = $this->firebasePhoneService->lastTenDigits((string) $verified['phone_number']);

        if ($expectedLast10 === '' || $expectedLast10 !== $verifiedLast10) {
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
        if (Schema::hasColumn('users', 'locked_until')) {
            $user->forceFill([
                'must_change_password' => false,
                'failed_login_attempts' => 0,
                'locked_until' => null,
            ])->save();
        }
        $user->tokens()->delete();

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
        $request->user()?->currentAccessToken()?->delete();

        return response()->json([
            'success' => true,
            'message' => 'Logged out.',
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

        if ($fcmToken === '' && ! WebPushService::isAllowedPushEndpoint($endpoint, resolveDns: false)) {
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

    public function testPush(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user()->loadMissing(['faculty.user.pushSubscriptions', 'pushSubscriptions']);
        $today = now()->toDateString();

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
            targetUrl: $user->isTeacher() ? '/teacher' : ($user->isFloorIncharge() ? '/floor' : '/analytics'),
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
        $last10 = $this->firebasePhoneService->lastTenDigits($raw);
        if (strlen($last10) < 10) {
            return collect();
        }

        $candidates = [$last10, '+91'.$last10, '91'.$last10, '0'.$last10];

        $applyUserFilters = static function ($query) use ($excludeSupportOwner, $activeOnly): void {
            if ($activeOnly) {
                $query->where('is_active', true);
            }
            if ($excludeSupportOwner) {
                $query->where('role', '!=', UserRole::PLATFORM_OWNER->value);
            }
        };

        $directQuery = User::query()
            ->with(['campus', 'faculty.homeCampus'])
            ->where(static function ($q) use ($candidates, $last10): void {
                $q->whereIn('phone', $candidates)
                    ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '(', ''), ')', '') LIKE ?", ['%'.$last10]);
            });
        $applyUserFilters($directQuery);
        $directUsers = $directQuery->get();

        $facultyQuery = Faculty::query()
            ->with('user.campus')
            ->where(static function ($q) use ($candidates, $last10): void {
                $q->whereIn('phone', $candidates)
                    ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '(', ''), ')', '') LIKE ?", ['%'.$last10]);
            })
            ->whereNotNull('user_id');
        if ($activeOnly || $excludeSupportOwner) {
            $facultyQuery->whereHas('user', $applyUserFilters);
        }
        $facultyUsers = $facultyQuery->get()
            ->map(static fn (Faculty $f): ?User => $f->user?->loadMissing(['campus', 'faculty.homeCampus']))
            ->filter();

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
        $digits = preg_replace('/[^0-9]/', '', $phone) ?? '';
        if (strlen($digits) < 4) {
            return '******';
        }

        return '+91 ******'.substr($digits, -4);
    }

    private function notifyOwnerOfLockout(User $lockedUser, Request $request): void
    {
        $owners = User::query()
            ->where('is_active', true)
            ->where('id', '!=', $lockedUser->id)
            ->where(function ($q): void {
                $q->where('role', 'ADMIN_HEAD')
                    ->orWhere('is_super_admin', true)
                    ->orWhere('role', 'PLATFORM_OWNER');
            })
            ->limit(5)
            ->get();

        $today = now('Asia/Kolkata')->toDateString();
        $ip = (string) ($request->ip() ?? 'unknown');
        foreach ($owners as $owner) {
            $this->notificationService->notifyChange(
                faculty: null,
                targetUser: $owner,
                scheduleDate: $today,
                eventType: 'SECURITY_ACCOUNT_LOCKOUT',
                eventLabel: 'Security Lockout Alert',
                title: "Account Locked: {$lockedUser->email}",
                reason: '5 consecutive failed password attempts triggered a 15-minute lockout.',
                changes: [
                    ['field' => 'Account', 'old' => 'Active', 'new' => "Locked 15m ({$lockedUser->email})"],
                    ['field' => 'Source IP', 'old' => '—', 'new' => $ip],
                ],
                actor: $lockedUser,
                targetUrl: '/setup',
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeUser(User $user): array
    {
        $user->loadMissing(['campus', 'assignedBuilding', 'assignedBuildings.campus', 'faculty.homeCampus']);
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
            'wing_restricted_campus_id' => $user->wingRestrictedCampusId(),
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
